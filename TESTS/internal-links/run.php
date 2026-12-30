<?php
/**
 * Interne Links (4.4.2, V50-39): Vorschläge aus dem Text und Inhalte ohne eingehenden Link.
 *
 * Teil 1 ohne Datenbank: Absätze und Abgleich der Wortstämme.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation, Adminseite, Rechte und JSON-Antwort. Mit node und
 * Playwright zusätzlich im Browser: Der Klick auf „Link setzen“ muss nach dem Speichern im Beitrag stehen.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/internal-links/run.php [-v]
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

use CMS\Services\Links\LinkSuggestionMatcher;

$blocks = static fn (array ...$blocks): string => (string) json_encode(['time' => 1, 'version' => '2', 'blocks' => array_map(static fn (array $block): array => ['type' => $block[0], 'data' => $block[1]], $blocks)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$paragraph = static fn (string $html): string => $blocks(['paragraph', ['text' => $html]]);

T::run('Absätze', static function () use ($blocks): void {
    T::same(['Ein fetter Text.', 'Punkt & Komma'], LinkSuggestionMatcher::segments($blocks(
        ['header', ['text' => 'Überschrift', 'level' => 2]],
        ['paragraph', ['text' => 'Ein <b>fetter</b>&nbsp;Text.']],
        ['code', ['code' => 'Get-Mailbox']],
        ['list', ['style' => 'unordered', 'items' => [['content' => 'Punkt &amp; Komma', 'items' => []]]]]
    )), 'ohne Überschrift und Code');
    T::same(['Vor', 'nach.', 'Zweiter Absatz'], LinkSuggestionMatcher::segments('<h2>Titel</h2><p>Vor <a href="/x">Link <b>x</b></a> nach.</p><p>Zweiter Absatz</p>'), 'Links trennen den Text');
    T::same([], LinkSuggestionMatcher::segments(''), 'leer');
    T::same([], LinkSuggestionMatcher::segments('{"blocks":"kaputt"}'), 'kaputter Inhalt');
});

T::run('Abgleich', static function (): void {
    $match = static function (array $candidates, string $text, string $locale = 'de'): array {
        return array_map(static fn (array $hit): array => [$hit['id'], $hit['anchor']], (new LinkSuggestionMatcher($locale, $candidates))->match([$text]));
    };
    $titles = static fn (string ...$titles): array => array_map(static fn (string $title): array => ['title' => $title], $titles);
    T::same([[0, 'Postfächer umziehen']], $match($titles('Postfach umziehen: So geht es'), 'Wer Postfächer umziehen will, plant vorher.'), 'andere Wortform, Titel bis zum Doppelpunkt');
    T::same([[0, 'Datensicherungen mit Veeam']], $match([['title' => 'Backup', 'phrase' => 'Datensicherung mit Veeam']], 'Es gibt Datensicherungen mit Veeam.'), 'Fokus-Keyphrase');
    T::same([[0, 'DKIM in Exchange Online']], $match($titles('DKIM für Exchange Online einrichten'), 'Prüfe vorher DKIM in Exchange Online und SPF.'), 'Teil der Titelwörter');
    T::same([], $match($titles('Die besten Tipps für die Arbeit'), 'Die Arbeit ist für die Katz.'), 'ein gemeinsames Wort reicht nicht');
    T::same([], $match($titles('Und für den'), 'Und für den Fall.'), 'nur Stoppwörter');
    T::same([], $match($titles('PC'), 'Der PC steht hier.'), 'ein kurzes Wort träfe überall');
    T::same([[0, 'Impressum']], $match($titles('Impressum'), 'Siehe Impressum.'), 'ein langes Wort');
    T::same([[0, 'mailboxes']], $match($titles('Mailbox'), 'Moving mailboxes is easy.', 'en'), 'Englisch');
    T::same([[0, 'Reservation tarieven']], $match($titles('Reservation tarieven'), 'De Reservation tarieven zijn hier.', 'nl'), 'Sprache ohne Wortstämme: genaue Wörter');
    T::same([[1, 'Teams Räume'], [0, 'Teams']], $match($titles('Teams', 'Teams Räume'), 'Mit Teams Räume buchen.'), 'gleich gut: längerer Linktext zuerst');
    $far = 'Exchange ' . str_repeat('ganz viel anderer Text dazwischen ', 5) . 'Migration vorbereiten';
    T::same([[0, 'Migration vorbereiten']], $match($titles('Exchange Migration vorbereiten'), $far), 'Linktext bleibt kurz');

    $many = [];
    for ($i = 0; $i < 5000; $i++) {
        $many[] = ['title' => 'Anleitung ' . md5((string) $i) . ' für Server ' . substr(md5('x' . $i), 0, 5)];
    }
    $start = microtime(true);
    (new LinkSuggestionMatcher('de', $many))->match(array_fill(0, 300, 'Eine Anleitung für den Server mit vielen Wörtern, die nichts mit dem Thema zu tun haben.'));
    T::check(microtime(true) - $start < 3.0, '5000 Titel und 300 Absätze', round(microtime(true) - $start, 2) . ' s');
});

if (!LiveSite::configured()) {
    echo '  Teil 2 ' . LiveSite::skipNotice() . PHP_EOL;
    T::finish('internal-links');
}

$site = LiveSite::start('internallinks');
$pdo = $site->pdo();
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$author = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'admin'")->fetchColumn();
$base = ['status' => 'published', 'author_id' => $author, 'published_at' => '2026-01-02 10:00:00'];
$post = static fn (string $title, string $slug, string $html, array $extra = []): int => $insert('posts', $extra + $base + ['title' => $title, 'slug' => $slug, 'content' => $paragraph($html), 'created_at' => '2026-01-02 10:00:00']);
$page = static fn (string $title, string $slug, string $html, array $extra = []): int => $insert('pages', $extra + $base + ['title' => $title, 'slug' => $slug, 'content' => $paragraph($html)]);
$pdo->exec('DELETE FROM cms_posts');
$pdo->exec('DELETE FROM cms_pages');

$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$url = '/admin/seo-internal-links';
T::run('Frische Installation', static function () use ($site, $admin, $url): void {
    $site->runPhp('\CMS\Bootstrap::instance(); \CMS\Services\Links\LinkCheckService::getInstance()->continueRound(60.0);');
    T::check(str_contains($site->request($url, $admin)['body'], 'noch nichts veröffentlicht'), 'Seite geht auch ohne die Tabellen für Weiterleitungen und SEO-Angaben');
    $site->runPhp('\CMS\Bootstrap::instance(); (new \CMS\Services\SEO\SeoMetaRepository(\CMS\Database::instance(), \CMS\Database::instance()->getPrefix()))->getContentMeta("post", 1); \CMS\Services\RedirectService::getInstance();');
    $site->pdo()->exec("DELETE FROM cms_settings WHERE option_name LIKE '%seo_broken_links%state%'");
});

$source = $post('Umzug planen', 'umzug-planen', 'Wer Postfächer umziehen will, liest zuerst <b>DKIM in Exchange</b> Online. Zur <a href="/alte-hilfe">Hilfe</a>.');
$move = $post('Postfach umziehen', 'postfach-umziehen', 'Text', ['title_en' => 'Moving mailboxes', 'slug_en' => 'moving', 'content_en' => $paragraph('Text')]);
$dkim = $page('DKIM für Exchange Online einrichten', 'dkim', 'Text <a href="/dkim">selbst</a>');
$help = $page('Hilfe', 'hilfe', 'Text');
$insert('redirect_rules', ['source_path' => '/alte-hilfe', 'target_url' => '/hilfe', 'redirect_type' => 301, 'is_active' => 1]);
$post('Entwurf umziehen', 'entwurf', 'Siehe <a href="/blog/postfach-umziehen">hier</a>', ['status' => 'draft']);
$post('Geplant', 'geplant', 'Text', ['published_at' => '2036-01-02 10:00:00']);
$thanks = $page('Danke Seite', 'danke', 'Text');
$insert('seo_meta', ['content_type' => 'page', 'content_id' => $thanks, 'robots_index' => 0]);
$imprint = $page('Impressum', 'impressum', 'Text');
$pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['imprint_page_id', (string) $imprint]);
$listed = static function (string $html): array {
    preg_match_all('/find=([a-z_]+(?:%3A|:)\d+)/', $html, $found);

    return array_map('rawurldecode', $found[1]);
};

T::run('Adminseite: Inhalte ohne eingehenden Link', static function () use ($site, $admin, $url, $listed, $source, $move, $dkim, $help, $pdo, $paragraph): void {
    T::same(302, $site->request($url)['status'], 'Anonyme werden umgeleitet');
    T::check(str_contains($site->request($url, $admin)['body'], 'noch keinen vollständigen Durchgang'), 'vor der ersten Prüfung nur ein Hinweis');
    $index = static fn (): string => $site->runPhp('\CMS\Bootstrap::instance(); \CMS\Services\Links\LinkCheckService::getInstance()->continueRound(60.0);');
    $index();
    $html = $site->request($url, $admin)['body'];
    T::same(["page:{$dkim}", "post:{$source}", "post:{$move}"], (static function (array $keys): array { sort($keys); return $keys; })($listed($html)), 'Entwürfe, Selbstverweise zählen nicht; Weiterleitung zählt; noindex und Impressum fehlen');
    T::same(["post:{$move}"], $listed($site->request($url . '?locale=en', $admin)['body']), 'Englisch getrennt');
    T::same(3, count(array_filter($listed($site->request($url . "?locale=xx&page=99&find=user:1", $admin)["body"]), static fn (string $key): bool => $key !== "user:1")), 'fremde Werte fallen auf den Standard zurück');

    $detail = $site->request($url . '?find=post:' . $move, $admin)['body'];
    T::check(str_contains($detail, '<mark>Postfächer umziehen</mark>') && str_contains($detail, 'action=edit&amp;id=' . $source), 'passende Stelle im anderen Beitrag');
    $detail = $site->request($url . '?find=post:' . $source, $admin)['body'];
    T::check(str_contains($detail, 'Kein anderer Text erwähnt dieses Thema'), 'nichts gefunden');

    $pdo->prepare('UPDATE cms_posts SET content = ? WHERE id = ?')->execute([$paragraph('Postfächer umziehen: <a href="' . $site->base . '/blog/postfach-umziehen?x=1#a">hier</a>'), $source]);
    $index();
    T::check(!in_array("post:{$move}", $listed($site->request($url, $admin)['body']), true), 'nach dem Verlinken nicht mehr gelistet');
    T::check(str_contains($site->request($url . '?find=post:' . $move, $admin)['body'], 'Kein anderer Text erwähnt'), 'schon verlinkter Text wird nicht vorgeschlagen');
});

T::run('Vorschläge im Editor', static function () use ($site, $admin, $source, $move, $pdo): void {
    $html = $site->request('/admin/posts?action=edit&id=' . $source, $admin)['body'];
    preg_match('/data-link-suggestions\b[^>]*data-token="([^"]+)"/s', $html, $token);
    T::check(($token[1] ?? '') !== '' && str_contains($html, 'admin-link-suggestions'), 'Karte im Beitragseditor');
    $ask = static fn (array $data, ?string $jar): array => $site->request('/admin/link-suggestions', $jar, $data + ['csrf_token' => $token[1] ?? '', 'content_type' => 'post', 'content_id' => (string) $source, 'locale' => 'de', 'links' => '[]', 'segments' => json_encode(['Postfächer umziehen und Entwurf umziehen, dazu DKIM in Exchange Online. Umzug planen.'])]);
    $titles = static fn (array $response): array => array_column(json_decode($response['body'], true)['suggestions'] ?? [], 'title');
    $response = $ask([], $admin);
    T::same(['Postfach umziehen', 'DKIM für Exchange Online einrichten'], $titles($response), 'nur Veröffentlichtes, nicht der Beitrag selbst', $response['body']);
    T::same('/blog/postfach-umziehen', json_decode($response['body'], true)['suggestions'][0]['path'] ?? '', 'Pfad');
    T::same(['DKIM für Exchange Online einrichten'], $titles($ask(['links' => json_encode(['/blog/postfach-umziehen/'])], $admin)), 'schon verlinkt');
    T::same(['Moving mailboxes'], $titles($ask(['locale' => 'en', 'segments' => json_encode(['Before moving mailbox data'])], $admin)), 'englische Fassung');
    T::same(422, $ask(['segments' => 'kein JSON'], $admin)['status'], 'kaputte Anfrage');
    T::same(422, $ask(['locale' => 'xx'], $admin)['status'], 'unbekannte Sprache');
    T::same(200, $ask(['segments' => json_encode([['x'], 5, "\0", '<script>alert(1)</script>'])], $admin)['status'], 'fremde Werte');
    T::same(403, $ask(['csrf_token' => 'falsch'], $admin)['status'], 'falsches Token');
    T::same(403, $ask(['content_type' => 'user'], $admin)['status'], 'fremde Art');
    T::check($ask([], null)['status'] !== 200, 'ohne Anmeldung');
    $site->createUser('leser', 'Leser-Passwort-123!');
    T::check($ask([], (string) $site->login('leser', 'Leser-Passwort-123!'))['status'] !== 200, 'Mitglied');
    T::same(403, $site->request('/admin/link-suggestions', $admin)['status'], 'GET ohne Angaben');
});

$node = trim((string) @shell_exec('command -v node 2>/dev/null'));
$probe = $node !== '' ? trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) : '';
if ($probe !== 'ok') {
    echo "  Hinweis: Browser-Prüfung übersprungen (node und Playwright mit Chromium nötig).\n";
} else {
    T::run('Browser: Link setzen und speichern', static function () use ($site, $pdo, $source, $dkim, $node, $paragraph): void {
        $before = $paragraph('Wer Postfächer umziehen will, liest zuerst <b>DKIM in Exchange</b> Online. Ende.');
        $pdo->prepare('UPDATE cms_posts SET content = ? WHERE id = ?')->execute([$before, $source]);
        $pdo->prepare('UPDATE cms_pages SET content = ? WHERE id = ?')->execute(['<p>Wer Postfächer umziehen will.</p>', $dkim]);
        exec(implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, (string) $source, (string) $dkim])) . ' 2>&1', $lines, $code);
        T::same('0: ', $code . ': ' . implode(' ', $lines), 'Ablauf im Browser');
        $data = json_decode((string) $pdo->query("SELECT content FROM cms_posts WHERE id = {$source}")->fetchColumn(), true);
        $text = (string) ($data['blocks'][0]['data']['text'] ?? '');
        T::same('Wer <a href="/blog/postfach-umziehen">Postfächer umziehen</a> will, liest zuerst <a href="/dkim"><b>DKIM in Exchange</b> Online</a>. Ende.', $text, 'Beitrag: beide Links, auch über eine Fettung hinweg');
        T::check(str_contains((string) $pdo->query("SELECT content FROM cms_pages WHERE id = {$dkim}")->fetchColumn(), 'postfach-umziehen'), 'Seite');
    });
}

$log = array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/PHP (Fatal|Parse|Warning|Notice|Deprecated)|Interne Links konnten nicht/', $line) === 1);
T::same([], array_values($log), 'keine Fehler im Protokoll');
$site->stop();
T::finish('internal-links');
