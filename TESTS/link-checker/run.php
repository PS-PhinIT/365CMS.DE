<?php
/**
 * Broken Link Checker (4.4.0, V44-15): Links finden und ersetzen, eigene und fremde Ziele, Adminseite.
 *
 * Teil 1 ohne Datenbank: Zerlegung der Adressen, Suche in Editor.js/HTML/Einstellungen, Abruf mit nachgestellten Antworten,
 * Regel „drei Fehlschläge in mindestens 24 Stunden“.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation. Kern ist der Vergleich mit der Wirklichkeit:
 * Für jede verlinkte Adresse muss der Befund zur HTTP-Antwort für anonyme Besucher passen.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/link-checker/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://www.example.test');
define('SITE_URL_PATH', '/');
T::$verbose = in_array('-v', $argv ?? [], true);

spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Links\ExternalLinkProbe;
use CMS\Services\Links\LinkCheckService;
use CMS\Services\Links\LinkTarget;
use CMS\Services\Links\LinkWalker;

/** @return list<string> */
function found(string $value, string $mode = LinkWalker::CONTENT): array
{
    $urls = [];
    LinkWalker::walk($value, static function (string $url) use (&$urls): ?string {
        $urls[] = $url;

        return null;
    }, $mode);

    return $urls;
}

T::run('Adressen zerlegen', static function (): void {
    foreach ([
        '/blog/a/' => ['internal', '/blog/a'],
        '/blog/a?x=1#teil' => ['internal', '/blog/a'],
        'https://example.test/blog/a' => ['internal', '/blog/a'],
        'http://www.example.test:80/' => ['internal', '/'],
        '//www.example.test/x' => ['internal', '/x'],
        '/uploads/2026/Bild%20eins.jpg' => ['file', '/uploads/2026/Bild eins.jpg'],
        '/media-file?path=2026%2Fa.pdf&v=1' => ['file', '/uploads/2026/a.pdf'],
        'https://www.example.test/media-file?path=uploads/a.pdf' => ['file', '/uploads/a.pdf'],
        'https://fremd.example/a?b=1#c' => ['external', 'https://fremd.example/a?b=1'],
        'https://example.test:8443/a' => ['external', 'https://example.test:8443/a'],
        'https://hub.example/x' => ['internal', '/x'],
    ] as $raw => [$kind, $url]) {
        $target = LinkTarget::parse($raw, static fn (string $host): bool => $host === 'hub.example');
        T::same([$kind, $url], [$target?->kind, $target?->url], $raw);
    }
    foreach (['', '#oben', 'mailto:a@example.test', 'tel:+49', 'javascript:alert(1)', 'data:text/html,x', '[kontakt]', 'https://', '/{{slug}}', '/' . str_repeat('a', 2001)] as $raw) {
        T::same(null, LinkTarget::parse($raw), 'kein Ziel: ' . substr($raw, 0, 30));
    }
    T::check(LinkTarget::parse('https://a.example/x#1')?->hash() === LinkTarget::parse('https://a.example/x#2')?->hash(), 'Anker trennt keine Ziele');
});

T::run('Links finden', static function (): void {
    $json = (string) json_encode(['time' => 1, 'blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'Siehe <a href="/blog/alt">alt</a> und <a href="https://fremd.example/x">fremd</a>']],
        ['type' => 'list', 'data' => ['items' => [['content' => 'Punkt <a href="/seite-1/">eins</a>', 'items' => []]]]],
        ['type' => 'linkTool', 'data' => ['link' => '/blog/karte', 'meta' => ['title' => 'Karte', 'image' => ['url' => '/media/thumb/5']]]],
        ['type' => 'button', 'data' => ['url' => '/kontakt', 'text' => 'Kontakt']],
        ['type' => 'image', 'data' => ['file' => ['url' => '/uploads/a.jpg'], 'caption' => '']],
        ['type' => 'image', 'data' => ['url' => 'https://fremd.example/bild.jpg', 'caption' => '']],
        ['type' => 'video', 'data' => ['url' => 'https://video.example/1', 'file' => '/uploads/v.mp4', 'poster' => '/uploads/p.jpg']],
        ['type' => 'columns', 'data' => ['cols' => [['blocks' => [['type' => 'raw', 'data' => ['html' => '<P><A HREF="/raw-link">Roh</A></P>']]]]]]],
    ]]);
    T::same(['/blog/alt', 'https://fremd.example/x', '/seite-1/', '/blog/karte', '/kontakt', '/uploads/a.jpg', '/uploads/v.mp4', '/uploads/p.jpg', '/raw-link'], found($json), 'Editor.js: Links, Karten, Schaltflächen und eigene Dateien, keine fremden Bilder und Videos');
    T::same(['/a?x=1&y=2', '/uploads/b.png'], found('<p><a class="x>y" href=\'/a?x=1&amp;y=2\'>A</a><a name="z">ohne</a><a data-href="/nein">x</a><img alt="" src="/uploads/b.png"><img src="https://fremd.example/b.png"></p>'), 'HTML');
    T::same([], found('{kein json'), 'ungültiges JSON');
    T::same([], found('{"blocks":[{"type":"paragraph","data":{"text":"nur /etc/hosts und /blog/a"}}]}'), 'Pfade im Text sind keine Links');
    T::same(['/cta', '/karte', '/uploads/k.jpg', '/kurz'], found((string) json_encode(['hub_cta_url' => '/cta', 'cards' => [['title' => 'K', 'url' => '/karte', 'image_url' => '/uploads/k.jpg']], 'hub_links_json' => '[{"label":"L","url":"/kurz"}]']), LinkWalker::SETTINGS), 'Hub-Site: auch verschachteltes JSON');
    $texts = [];
    LinkWalker::walk('<a href="/a"><strong>Mein</strong>  Text</a>', static function (string $url, string $text) use (&$texts): ?string {
        $texts[] = $text;

        return null;
    });
    T::same(['Mein Text'], $texts, 'Linktext');
});

T::run('Links ersetzen', static function (): void {
    $swap = static fn (string $url): ?string => $url === '/alt' ? '/neu?a=1&b=2' : null;
    $raw = '{"time": 1.0, "leer": {}, "liste": [], "blocks":[{"type":"paragraph","data":{"text":"Ä <a href=\"/b\">x<\/a>"}}]}';
    T::same($raw, LinkWalker::walk($raw, $swap), 'ohne Treffer bleibt der Text Byte für Byte gleich');
    T::same('{"time":1.0,"leer":{},"liste":[],"blocks":[{"type":"paragraph","data":{"text":"Ä <a class=\"k\" href=\"/neu?a=1&amp;b=2\" target=\"_blank\">x</a>"}},{"type":"button","data":{"url":"/neu?a=1&b=2"}}]}',
        LinkWalker::walk('{"time":1.0,"leer":{},"liste":[],"blocks":[{"type":"paragraph","data":{"text":"Ä <a class=\"k\" href=\"/alt\" target=\"_blank\">x</a>"}},{"type":"button","data":{"url":"/alt"}}]}', $swap), 'nur die Adresse ändert sich, `{}` bleibt `{}`');
    T::same("<a href='/neu?a=1&amp;b=2'>a</a> <a href=\"/b\">/alt</a>", LinkWalker::walk("<a href='/alt'>a</a> <a href=\"/b\">/alt</a>", $swap), 'HTML');
});

T::run('Fremde Adressen abrufen', static function (): void {
    $calls = [];
    $probe = static function (array $answers) use (&$calls): ExternalLinkProbe {
        $calls = [];

        return new ExternalLinkProbe(static function (string $method, string $url) use ($answers, &$calls): array {
            $calls[] = $method . ' ' . $url;
            $answer = $answers[$method . ' ' . $url] ?? $answers[$url] ?? ['status' => 500];

            return is_int($answer) ? ['status' => $answer] : $answer;
        });
    };
    $u = 'https://a.example/x';
    T::same(['result' => 'ok', 'http' => 200, 'reason' => '', 'final' => '', 'moved' => false], $probe([$u => 200])->check($u), 'erreichbar');
    T::same(['HEAD ' . $u], $calls, 'nur HEAD');
    T::same('ok', $probe(['HEAD ' . $u => 405, 'GET ' . $u => 200])->check($u)['result'], 'HEAD abgelehnt, GET geht');
    T::same('ok', $probe(['HEAD ' . $u => 404, 'GET ' . $u => 206])->check($u)['result'], 'HEAD falsch mit 404');
    T::same(['failed', 404, 'Seite nicht gefunden'], array_values(array_intersect_key($probe([$u => 404])->check($u), ['result' => 1, 'http' => 1, 'reason' => 1])), '404');
    foreach ([401, 403, 429, 451, 999] as $status) {
        T::same('unverifiable', $probe([$u => $status])->check($u)['result'], $status . ' = nicht prüfbar');
    }
    $moved = $probe([$u => ['status' => 301, 'headers' => ['location' => '/y']], 'https://a.example/y' => ['status' => 308, 'headers' => ['location' => 'https://b.example/']], 'https://b.example/' => 200])->check($u);
    T::same(['ok', 'https://b.example/', true], [$moved['result'], $moved['final'], $moved['moved']], 'dauerhaft umgezogen');
    T::same(false, $probe([$u => ['status' => 302, 'headers' => ['location' => 'y']], 'https://a.example/y' => 200])->check($u)['moved'], '302 ist kein Umzug');
    T::same(['failed', 'Zu viele Weiterleitungen'], array_values(array_intersect_key($probe([$u => ['status' => 302, 'headers' => ['location' => $u]]])->check($u), ['result' => 1, 'reason' => 1])), 'Schleife');
    T::same(6, count($calls), 'höchstens fünf Sprünge');
    T::same('failed', $probe([$u => ['status' => 301, 'headers' => ['location' => '/weg']], 'https://a.example/weg' => 404])->check($u)['result'], 'Weiterleitung ins Leere');
    foreach (['Host konnte nicht aufgelöst werden: DNS' => 'failed', 'Ziel durch SSRF-Schutz blockiert' => 'unverifiable', 'Operation timed out after 8000 ms' => 'failed'] as $error => $result) {
        T::same($result, $probe([$u => ['status' => 0, 'error' => $error]])->check($u)['result'], $error);
    }
    $blocked = (new ExternalLinkProbe())->check('http://127.0.0.1/');
    T::same('unverifiable', $blocked['result'], 'echter Client: interne Adresse wird nicht abgerufen', $blocked);
});

T::run('Defekt erst nach drei Fehlschlägen in 24 Stunden', static function (): void {
    $fail = ['result' => 'failed', 'http' => 404, 'reason' => 'Seite nicht gefunden', 'final' => '', 'moved' => false];
    $ok = ['result' => 'ok', 'http' => 200, 'reason' => '', 'final' => '', 'moved' => false];
    $start = 1_800_000_000;
    $row = LinkCheckService::externalState([], $fail, $start);
    T::same(['suspect', 1], [$row['status'], $row['fail_count']], 'erster Fehlschlag');
    T::same(12 * 3600, strtotime($row['next_check_at']) - $start, 'nächster Versuch nach 12 Stunden');
    $quick = LinkCheckService::externalState(LinkCheckService::externalState($row, $fail, $start + 60), $fail, $start + 120);
    T::same(['suspect', 3], [$quick['status'], $quick['fail_count']], 'drei Fehlschläge in zwei Minuten reichen nicht');
    $second = LinkCheckService::externalState($row, $fail, $start + 12 * 3600);
    T::same('suspect', $second['status'], 'zwei Fehlschläge reichen nicht');
    T::same('broken', LinkCheckService::externalState($second, $fail, $start + 24 * 3600)['status'], 'dritter nach 24 Stunden');
    $healed = LinkCheckService::externalState($second, $ok, $start + 24 * 3600);
    T::same(['ok', 0, null], [$healed['status'], $healed['fail_count'], $healed['first_failed_at']], 'Erfolg setzt die Zählung zurück');
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('link-checker');
}

$site = LiveSite::start('linkchecker');
$pdo = $site->pdo();
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$setOption = static fn (string $name, string $value) => $pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute([$name, $value]);
$paragraph = static fn (string $html): string => (string) json_encode(['time' => 1, 'blocks' => [['type' => 'paragraph', 'data' => ['text' => $html]]], 'version' => '2'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$text = $paragraph('Inhalt');
$author = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'admin'")->fetchColumn();
$post = static fn (string $slug, array $extra = []): int => $insert('posts', $extra + ['title' => 'Beitrag ' . $slug, 'slug' => $slug, 'content' => $text, 'status' => 'published', 'author_id' => $author, 'published_at' => '2026-01-02 10:00:00', 'created_at' => '2026-01-02 10:00:00']);
$page = static fn (string $slug, array $extra = []): int => $insert('pages', $extra + ['title' => 'Seite ' . $slug, 'slug' => $slug, 'content' => $text, 'status' => 'published', 'author_id' => $author, 'published_at' => '2026-01-02 10:00:00']);
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$url = '/admin/seo-broken-links';
$send = static function (string $action, array $fields = []) use ($site, $admin, $url): string {
    $token = LiveSite::csrfToken($site->request($url, $admin)['body'], 'admin-section-toolbar__actions');
    $response = $site->request($url, $admin, ['csrf_token' => $token, 'action' => $action] + $fields);

    return $response['location'] !== '' ? $site->request((string) preg_replace('#^https?://[^/]+#', '', $response['location']), $admin)['body'] : $response['body'];
};
$target = static function (string $path) use ($pdo): array {
    $statement = $pdo->prepare('SELECT * FROM cms_link_targets WHERE url = ?');
    $statement->execute([$path]);

    return $statement->fetch(\PDO::FETCH_ASSOC) ?: [];
};

$category = $insert('post_categories', ['name' => 'Technik', 'slug' => 'technik']);
$insert('post_categories', ['name' => 'Leer', 'slug' => 'leer']);
$insert('post_tags', ['name' => 'Leer', 'slug' => 'leeres']);
// Diese Tabelle legt erst der Menü-Editor an.
$site->request('/admin/menu-editor', $admin);
$tag = $insert('post_tags', ['name' => 'PHP', 'slug' => 'php']);
$tagged = $post('beitrag-da', ['category_id' => $category]);
$insert('post_tag_rel', ['post_id' => $tagged, 'tag_id' => $tag]);
$post('beitrag-entwurf', ['status' => 'draft']);
$post('beitrag-geplant', ['published_at' => '2036-01-02 10:00:00']);
$post('beitrag-papierkorb', ['status' => 'trash']);
$post('beitrag-privat', ['status' => 'private']);
$post('zweisprachig', ['title_en' => 'Both', 'slug_en' => 'bilingual', 'content_en' => $text]);
$page('seite-da');
$page('seite-entwurf', ['status' => 'draft']);
$page('seite-privat', ['status' => 'private']);
$page('seite-zwei', ['title_en' => 'Two', 'slug_en' => 'page-two', 'content_en' => $text]);
$insert('kb_entries', ['title' => 'Begriff', 'keyword' => 'Begriff', 'slug' => 'begriff', 'content' => '<p>Text</p>', 'is_active' => 1]);
$insert('kb_entries', ['title' => 'Aus', 'keyword' => 'Aus', 'slug' => 'begriff-aus', 'content' => '<p>Text</p>', 'is_active' => 0]);
$insert('redirect_rules', ['source_path' => '/umzug', 'target_url' => '/seite-da', 'redirect_type' => 301, 'is_active' => 1]);
if (!is_dir($site->dir . '/uploads/2026')) {
    mkdir($site->dir . '/uploads/2026', 0755, true);
}
file_put_contents($site->dir . '/uploads/2026/Datei eins.txt', 'x');

/** Alle Adressen, deren Befund zur HTTP-Antwort passen muss. */
$paths = [
    // Core-Seiten
    '/', '/blog', '/en', '/en/blog', '/kontakt', '/contact', '/en/contact', '/feed', '/sitemap', '/sitemap.xml', '/robots.txt', '/llms.txt', '/search', '/autoren', '/authors',
    '/cms-login', '/cms-register', '/cms-password-forgot', '/login', '/register', '/cookies', '/en/cookies', '/cookie-einstellungen', '/en/cookie-settings', '/kb', '/en/kb', '/glossar', '/downloads',
    // Inhalte
    '/blog/beitrag-da', '/blog/beitrag-entwurf', '/blog/beitrag-geplant', '/blog/beitrag-papierkorb', '/blog/beitrag-privat', '/blog/gibt-es-nicht', '/en/blog/bilingual', '/en/blog/beitrag-da',
    '/blog/zweisprachig', '/blog/bilingual', '/seite-da', '/seite-entwurf', '/seite-privat', '/seite-fehlt', '/en/page-two', '/en/seite-da', '/seite-da/tiefer', '/umzug', '/kb/begriff', '/kb/begriff-aus', '/kb/fehlt',
    '/kategorie/technik', '/category/technik', '/kategorie/leer', '/kategorie/fehlt', '/en/category/technik', '/tag/leeres', '/categories', '/tags', '/kategorien/technik', '/tag/php', '/tag/fehlt', '/downloads/fehlt', '/download/fehlt', '/gibt/es/nicht', '/en/fehlt',
];
$html = implode(' ', array_map(static fn (string $path): string => '<a href="' . $path . '">' . $path . '</a>', $paths));
$linksPost = $post('linkliste', ['content' => $paragraph($html . ' <a href="/uploads/2026/Datei%20eins.txt">da</a> <a href="/uploads/2026/weg.pdf">weg</a> <a href="https://fremd.example/x">fremd</a>')]);

T::run('Ohne Berechtigung und vor der ersten Prüfung', static function () use ($site, $url, $admin, $send, $pdo): void {
    T::check($site->request($url)['status'] === 302, 'Anonyme werden umgeleitet');
    $site->createUser('leser', 'Leser-Passwort-123!');
    $jar = (string) $site->login('leser', 'Leser-Passwort-123!');
    T::check($site->request($url, $jar)['status'] !== 200, 'Mitglieder sehen die Seite nicht');
    $response = $site->request($url, $admin, ['action' => 'run_link_check', 'csrf_token' => 'falsch']);
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_link_usages WHERE source_type <> 'menu_item'")->fetchColumn(), 'falsches Token startet nichts', $response['status']);
    T::check(str_contains($site->request($url, $admin)['body'], 'Noch keine vollständige Prüfung'), 'Hinweis vor der ersten Prüfung');
    T::check(str_contains($send('delete_everything'), 'unzulässige Aktion'), 'fremde Aktion abgelehnt');
});

$site->runPhp("\\CMS\\Services\\SettingsService::getInstance()->set('seo_broken_links', 'ignored_paths', [['path' => '/tag/fehlt', 'added_at' => '2026-01-01']]);");

T::run('Befund = Wirklichkeit', static function () use ($site, $send, $paths, $target): void {
    $result = $send('run_link_check');
    T::check(str_contains($result, 'Alle Inhalte sind geprüft'), 'Durchgang abgeschlossen');
    foreach ($paths as $path) {
        $http = $site->request($path)['status'];
        $row = $target($path);
        T::same(['/umzug' => 'redirect', '/cookie-einstellungen' => 'redirect', '/en/cookie-settings' => 'redirect', '/category/technik' => 'mismatch', '/blog/bilingual' => 'mismatch'][$path] ?? ($http < 400 ? 'ok' : 'broken'), $row['status'] ?? 'fehlt', $path . ' (HTTP ' . $http . ')', $row['reason'] ?? null);
    }
    T::same('Ist noch ein Entwurf', $target('/blog/beitrag-entwurf')['reason'] ?? '', 'Grund: Entwurf');
    T::same('Erst zu einem späteren Termin veröffentlicht', $target('/blog/beitrag-geplant')['reason'] ?? '', 'Grund: geplant');
    T::same('Liegt im Papierkorb', $target('/blog/beitrag-papierkorb')['reason'] ?? '', 'Grund: Papierkorb');
    T::same('ok', $target('/uploads/2026/Datei eins.txt')['status'] ?? '', 'Datei vorhanden');
    T::same(['broken', 'Datei fehlt in der Mediathek'], [$target('/uploads/2026/weg.pdf')['status'] ?? '', $target('/uploads/2026/weg.pdf')['reason'] ?? ''], 'Datei fehlt');
    T::same('new', $target('https://fremd.example/x')['status'] ?? '', 'fremde Adresse bleibt ungeprüft');
    T::check(($target('/tag/fehlt')['ignored_at'] ?? null) !== null, 'alte Ignorierliste übernommen');
});

T::run('Ausgelieferte Installation: keine Fehlalarme', static function () use ($pdo, $linksPost, $site): void {
    // Ab Werk verweist das Menü auf Impressum und Datenschutz, die der Betreiber erst anlegt: Diese Befunde stimmen.
    foreach ($pdo->query("SELECT DISTINCT t.url, t.status FROM cms_link_targets t JOIN cms_link_usages u ON u.target_id = t.id WHERE t.kind <> 'external' AND NOT (u.source_type = 'post' AND u.source_id = {$linksPost})")->fetchAll(\PDO::FETCH_KEY_PAIR) as $path => $status) {
        T::same($site->request($path)['status'] < 400 ? 'ok' : 'broken', $status, 'ab Werk verlinkt: ' . $path);
    }
    T::check((int) $pdo->query("SELECT COUNT(*) FROM cms_link_usages WHERE source_type IN ('menu_item', 'landing_section')")->fetchColumn() > 0, 'Menüs oder Startseite wurden gelesen');
});

T::run('Cron-Prozess kommt zum selben Ergebnis', static function () use ($site, $pdo): void {
    $before = $pdo->query('SELECT url, status, reason FROM cms_link_targets ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    $output = $site->runPhp("\\CMS\\Bootstrap::instance(); echo '@@', \\CMS\\Services\\Links\\LinkCheckService::getInstance()->runManually()['message'];");
    T::check(str_contains($output, '@@Alle Inhalte'), 'Durchgang ohne Webanfrage', $output);
    T::same($before, $pdo->query('SELECT url, status, reason FROM cms_link_targets ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC), 'gleiche Befunde');
});

T::run('Weitere Quellen', static function () use ($insert, $pdo, $send, $paragraph, $post, $page): void {
    $dead = static fn (string $name): string => '/fehlt-' . $name;
    $insert('site_tables', ['table_name' => 'T', 'table_slug' => 't', 'columns_json' => '[{"label":"A","type":"text"},{"label":"L","type":"link"}]', 'rows_json' => (string) json_encode([['A' => '<a href="' . $dead('zelle') . '">x</a> /kein-link', 'L' => $dead('spalte') . ' | Text']]), 'settings_json' => '{}']);
    $insert('site_tables', ['table_name' => 'H', 'table_slug' => 'h', 'columns_json' => '[]', 'rows_json' => (string) json_encode([['title' => 'K', 'url' => $dead('karte')]]), 'settings_json' => (string) json_encode(['content_mode' => 'hub', 'hub_slug' => 'hub-da', 'hub_cta_url' => $dead('cta')])]);
    $menu = 1;
    $insert('menu_items', ['menu_id' => $menu, 'title' => 'M', 'url' => $dead('menue'), 'i18n_json' => (string) json_encode(['en' => ['url' => $dead('menue-en')]])]);
    $insert('kb_entries', ['title' => 'Q', 'keyword' => 'Q', 'slug' => 'quelle', 'content_links' => '<a href="' . $dead('kb') . '">x</a>', 'is_active' => 1]);
    $insert('redirect_rules', ['source_path' => '/von', 'target_url' => $dead('weiterleitung'), 'redirect_type' => 301, 'is_active' => 1]);
    $insert('reusable_blocks', ['title' => 'V', 'content' => $paragraph('<a href="' . $dead('vorlage') . '">x</a>'), 'status' => 'active', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
    $post('q-en', ['content_en' => $paragraph('<a href="' . $dead('en') . '">x</a>')]);
    $fr = $page('q-fr');
    $insert('content_translations', ['site_id' => 1, 'entity_type' => 'page', 'entity_id' => $fr, 'scope_id' => 0, 'locale' => 'fr', 'slug' => 'q-fr', 'title' => 'F', 'content_json' => $paragraph('<a href="' . $dead('fr') . '">x</a>'), 'status' => 'published', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
    $post('q-papierkorb', ['status' => 'trash', 'content' => $paragraph('<a href="' . $dead('papierkorb') . '">x</a>')]);
    $send('run_link_check');
    $rows = $pdo->query("SELECT SUBSTRING(t.url, 8), CONCAT(u.source_type, ' ', u.locale, ' ', t.status) FROM cms_link_targets t JOIN cms_link_usages u ON u.target_id = t.id WHERE t.url LIKE '/fehlt-%' ORDER BY 1")->fetchAll(\PDO::FETCH_KEY_PAIR);
    ksort($rows);
    T::same(['cta' => 'hub_site  broken', 'en' => 'post en broken', 'fr' => 'page fr broken', 'karte' => 'hub_site  broken', 'kb' => 'kb_entry  broken', 'menue' => 'menu_item  broken', 'menue-en' => 'menu_item en broken', 'spalte' => 'site_table  broken', 'vorlage' => 'reusable_block de broken', 'weiterleitung' => 'redirect  broken', 'zelle' => 'site_table  broken'], $rows, 'alle Quellen, kein Papierkorb');
});

T::run('Sprachfassungen nennen ihren Status (4.5.0)', static function () use ($insert, $page, $paragraph, $site): void {
    $id = $page('q-status', ['content' => $paragraph('Text')]);
    foreach (['fr' => 'draft', 'it' => 'published'] as $locale => $status) {
        $insert('content_translations', ['site_id' => 1, 'entity_type' => 'page', 'entity_id' => $id, 'scope_id' => 0, 'locale' => $locale, 'slug' => 'q-status-' . $locale, 'title' => $locale, 'content_json' => $paragraph('Text'), 'status' => $status, 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
    }
    $output = $site->runPhp("echo json_encode((new CMS\\Services\\Links\\LinkSources())->load('page', {$id})['parts']);");
    $parts = json_decode($output, true);
    T::same(['fr' => 'draft', 'it' => 'published'], array_column(array_filter((array) $parts, static fn (array $part): bool => isset($part['status'])), 'status', 'locale'), 'Entwurf und veröffentlicht unterscheidbar', $output);
    T::same(['de'], array_values(array_unique(array_column(array_filter((array) $parts, static fn (array $part): bool => !isset($part['status'])), 'locale'))), 'die Seite selbst ohne diese Angabe');
});

T::run('Ersetzen mit Vorschau und Revision', static function () use ($site, $pdo, $send, $target, $url, $admin, $paragraph, $post, $page, $insert): void {
    $a = $post('ersetzen-a', ['content' => $paragraph('Ä <a href="/alte-seite#teil">eins</a> <a href="https://127.0.0.1/alte-seite">fremd</a> <a href="/alte-seite/">zwei</a>'), 'content_en' => $paragraph('<a href="/alte-seite">en</a>')]);
    $b = $page('ersetzen-b', ['content' => '<p><a href="/alte-seite">HTML</a></p>']);
    $insert('content_translations', ['site_id' => 1, 'entity_type' => 'page', 'entity_id' => $b, 'scope_id' => 0, 'locale' => 'fr', 'slug' => 'remplacer', 'title' => 'F', 'content_json' => $paragraph('<a href="/alte-seite">fr</a>'), 'meta_json' => '{"meta_title":"Bleibt"}', 'status' => 'published', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01', 'published_at' => '2026-01-01 00:00:00']);
    $menu = $insert('menu_items', ['menu_id' => 1, 'title' => 'Alt', 'url' => '/alte-seite']);
    $send('run_link_check');
    $id = (int) $target('/alte-seite')['id'];
    $content = $pdo->query("SELECT content FROM cms_posts WHERE id = {$a}")->fetchColumn();

    $bad = $site->request($url . '?link=' . $id . '&new_url=' . rawurlencode('javascript:alert(1)'), $admin)['body'];
    T::check(str_contains($bad, 'Bitte eine vollständige Adresse') && !str_contains($bad, 'value="replace_link"'), 'ungültige Adresse: keine Vorschau');
    T::check(str_contains($site->request($url . '?link=' . $id . '&new_url=/auch-weg', $admin)['body'], 'Auch die neue Adresse ist nicht erreichbar'), 'Warnung bei totem Ziel');
    $preview = $site->request($url . '?link=' . $id . '&new_url=/seite-da', $admin)['body'];
    T::check(str_contains($preview, '5 Links ersetzen') && str_contains($preview, 'Stattdessen Weiterleitung anlegen'), 'Vorschau zählt alle Fassungen');
    T::check(str_contains($preview, 'Bitte im Editor ändern') && str_contains($preview, '/admin/menu-editor?menu='), 'Menüpunkt bleibt Handarbeit');
    T::same($content, $pdo->query("SELECT content FROM cms_posts WHERE id = {$a}")->fetchColumn(), 'Vorschau ändert nichts');

    T::check(str_contains($send('replace_link', ['target_id' => $id, 'new_url' => 'javascript:alert(1)']), 'Bitte eine vollständige Adresse'), 'Skript-Adresse abgelehnt');
    $result = $send('replace_link', ['target_id' => $id, 'new_url' => '/seite-da']);
    T::check(str_contains($result, '5 Links in 2 Inhalten ersetzt'), 'Meldung');
    $row = $pdo->query("SELECT content, content_en FROM cms_posts WHERE id = {$a}")->fetch(\PDO::FETCH_NUM);
    T::same([str_replace(['"/alte-seite#teil\\', '"/alte-seite/\\'], ['"/seite-da#teil\\', '"/seite-da\\'], (string) $content), $paragraph('<a href="/seite-da">en</a>')], $row, 'Beitrag: Anker bleibt, andere Hosts bleiben');
    T::same('<p><a href="/seite-da">HTML</a></p>', $pdo->query("SELECT content FROM cms_pages WHERE id = {$b}")->fetchColumn(), 'Seite in HTML');
    $fr = $pdo->query("SELECT content_json, slug, status, published_at, meta_json FROM cms_content_translations WHERE entity_type = 'page' AND entity_id = {$b} AND locale = 'fr'")->fetch(\PDO::FETCH_NUM);
    T::same([$paragraph('<a href="/seite-da">fr</a>'), 'remplacer', 'published', '2026-01-01 00:00:00', '{"meta_title":"Bleibt"}'], $fr, 'Übersetzung: nur der Link');
    $revisions = $pdo->query("SELECT content FROM cms_post_revisions WHERE post_id = {$a} ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    T::same([$content, $row[0]], $revisions, 'Beitrag: vorherige und neue Fassung in den Revisionen');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_page_revisions WHERE page_id = {$b}")->fetchColumn(), 'Seite: Revision');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_content_translation_revisions WHERE entity_id = {$b} AND locale = 'fr'")->fetchColumn(), 'Übersetzung: Revision');
    T::same([['menu_item', (string) $menu]], array_map(static fn (array $usage): array => array_map('strval', $usage), $pdo->query("SELECT source_type, source_id FROM cms_link_usages WHERE target_id = {$id}")->fetchAll(\PDO::FETCH_NUM)), 'nur der Menüpunkt bleibt als Fundstelle');

    T::check(str_contains($send('redirect_link', ['target_id' => $id, 'new_url' => '/seite-da']), 'alert-success'), 'Weiterleitung angelegt');
    T::same('redirect', $target('/alte-seite')['status'], 'mit Weiterleitung erreichbar, aber veraltet');
    T::same(301, $site->request('/alte-seite')['status'], 'Weiterleitung wirkt');
    T::check(str_contains($send('redirect_link', ['target_id' => (int) $target('/uploads/2026/weg.pdf')['id'], 'new_url' => '/seite-da']), 'nur von einer Seite'), 'keine Weiterleitung für Dateien');
});

T::run('Ignorieren, erneut prüfen, Speichern im Editor', static function () use ($site, $pdo, $send, $target, $url, $admin, $page): void {
    $id = (int) $target('/seite-fehlt')['id'];
    $send('ignore_link', ['target_id' => $id]);
    T::check(!str_contains($site->request($url, $admin)['body'], '>/seite-fehlt</a>'), 'ignoriert: nicht mehr gemeldet');
    T::check(str_contains($site->request($url . '?status=ignored', $admin)['body'], '>/seite-fehlt</a>'), 'steht unter „Ignoriert“');
    $send('unignore_link', ['target_id' => $id]);
    $page('seite-fehlt');
    T::check(str_contains($send('recheck_link', ['target_id' => $id]), 'Das Ziel ist erreichbar.'), 'Seite angelegt: sofort in Ordnung');
    T::check(str_contains($send('recheck_link', ['target_id' => (int) $target('https://fremd.example/x')['id']]), 'ist ausgeschaltet'), 'fremde Adresse nur nach Freigabe');
    T::check(str_contains($send('ignore_link', ['target_id' => 999999]), 'gibt es nicht mehr'), 'unbekannte Kennung');
    $pdo->exec("UPDATE cms_posts SET content = '<a href=\"/neu-und-tot\">x</a>' WHERE slug = 'beitrag-da'");
    $post = (int) $pdo->query("SELECT id FROM cms_posts WHERE slug = 'beitrag-da'")->fetchColumn();
    $site->runPhp("\\CMS\\Bootstrap::instance(); \\CMS\\Hooks::doAction('cms_after_post_save', {$post}, [], []);");
    T::same('broken', $target('/neu-und-tot')['status'] ?? '', 'nach dem Speichern sofort erfasst und geprüft');
    $pdo->exec("UPDATE cms_posts SET status = 'trash' WHERE id = {$post}");
    $site->runPhp("\\CMS\\Bootstrap::instance(); \\CMS\\Hooks::doAction('cms_after_post_save', {$post}, [], []);");
    T::check(!str_contains($site->request($url, $admin)['body'], '/neu-und-tot'), 'Papierkorb: Befund verschwindet');
});

T::run('Fremde Adressen im Cron', static function () use ($site, $pdo, $target, $post, $send, $paragraph): void {
    $run = static fn (string $body): string => $site->runPhp("\\CMS\\Bootstrap::instance(); \$calls = []; \$probe = new \\CMS\\Services\\Links\\ExternalLinkProbe(function (string \$m, string \$u) use (&\$calls): array { \$calls[] = \$m . ' ' . \$u; return ['status' => str_contains(\$u, 'pause') ? 429 : (str_contains(\$u, 'tot') ? 404 : 200)]; }); \$service = new \\CMS\\Services\\Links\\LinkCheckService(null, \$probe); " . $body . " echo '@@' . json_encode(\$calls, JSON_UNESCAPED_SLASHES) . '@@';");
    $calls = static fn (string $output): array => (array) json_decode(explode('@@', $output)[1] ?? '', true);
    $pdo->exec("UPDATE cms_link_targets SET next_check_at = '2099-01-01' WHERE kind = 'external' AND host NOT LIKE '%.example'");
    $post('fremd', ['content' => $paragraph('<a href="https://pause.example/1">1</a> <a href="https://pause.example/2">2</a> <a href="https://tot.example/">t</a> <a href="https://gut.example/">g</a>')]);
    $send('run_link_check');
    T::same([], $calls($run('$service->runScheduled();')), 'ab Werk kein Abruf');
    T::check(str_contains($send('save_link_check_settings', ['enabled' => '1', 'external' => '1']), 'gespeichert'), 'eingeschaltet');
    $first = $calls($run('$service->checkExternal(40, 8.0);'));
    $requests = array_count_values(array_map(static fn (string $call): string => (string) parse_url(substr($call, (int) strpos($call, ' ') + 1), PHP_URL_HOST), $first));
    T::same(['fremd.example' => 1, 'pause.example' => 2, 'tot.example' => 2, 'gut.example' => 1], $requests, 'eine Anfrage je Adresse (HEAD, bei Fehler GET); nach 429 Pause für den Server', $first);
    T::same(['unverifiable', 'suspect', 'ok'], [$target('https://pause.example/1')['status'], $target('https://tot.example/')['status'], $target('https://gut.example/')['status']], 'Stand');
    T::same([], $calls($run('$service->checkExternal(40, 4.0);')), 'nichts ist wieder fällig');
    $pdo->exec("UPDATE cms_link_targets SET fail_count = 2, first_failed_at = '2026-01-01 00:00:00', next_check_at = '2026-01-02 00:00:00' WHERE url = 'https://tot.example/'");
    $run('$service->runScheduled();');
    T::same('broken', $target('https://tot.example/')['status'], 'dritter Fehlschlag: defekt');
});

T::run('Abgeschaltet und abgebrochen', static function () use ($site, $pdo, $send, $post, $target, $paragraph): void {
    $post('spaeter', ['content' => $paragraph('<a href="/spaeter-tot">x</a>')]);
    $pdo->exec("DELETE FROM cms_settings WHERE option_name LIKE '%seo_broken_links%state%'");
    $send('save_link_check_settings', []);
    $site->runPhp("\\CMS\\Bootstrap::instance(); \\CMS\\Services\\Links\\LinkCheckService::getInstance()->runScheduled();");
    T::same([], $target('/spaeter-tot'), 'Schalter aus: der Cron prüft nichts');
    $output = $site->runPhp("\\CMS\\Bootstrap::instance(); \$s = \\CMS\\Services\\Links\\LinkCheckService::getInstance(); \$n = 0; while (!\$s->continueRound(0.0) && \$n < 500) { \$n++; } echo '@@' . \$n . '@@' . \$s->counts()['broken'];");
    T::check((int) (explode('@@', $output)[1] ?? 0) > 10 && ($target('/spaeter-tot')['status'] ?? '') === 'broken', 'in vielen kleinen Schritten vollständig', $output);
});

$log = array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/Link-Prüfung übersprungen|konnte nicht geprüft|Fatal|Uncaught|Services.Links/', $line) === 1);
T::same([], array_values($log), 'keine Fehler im Protokoll');
$site->stop();
T::finish('link-checker');
