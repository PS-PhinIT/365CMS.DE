<?php
/**
 * Live-Vorschau im Editor (Release 4.4.0, V44-03). Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: gleiche Ausgabe wie der Vorschau-Link,
 * keine Änderung an der Datenbank, Rechte, Grenzen und Richtlinie des iframes über HTTP.
 *
 * Aufruf: php TESTS/live-preview/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$repo = dirname(__DIR__, 2);
define('ABSPATH', $repo . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Content\LivePreviewService;

T::$verbose = in_array('-v', $argv ?? [], true);
$source = static fn (string $file): string => (string) file_get_contents(ABSPATH . $file);

T::run('Dokument für das iframe', static function (): void {
    $html = LivePreviewService::prepareDocument('<!DOCTYPE html><html><head lang="de"><script nonce="x">a("</b>")</script><link rel="preload" as="script" href="/a.js"><link rel="modulepreload" href="/b.js"><link rel="stylesheet" href="/c.css"></head><body><p>Text</p><script src="/d.js"></script></body></html>');
    T::check(!str_contains($html, '<script') && !str_contains($html, 'a.js') && !str_contains($html, 'b.js'), 'ohne Skripte und ihre Vorabrufe');
    T::check(str_contains($html, 'href="/c.css"') && str_contains($html, '<p>Text</p>'), 'Stylesheets und Inhalt bleiben');
    T::check(str_contains($html, '<head lang="de"><meta name="cms-live-preview" content="ok"><base target="_blank">'), 'Kennzeichen und Linkziel im Kopf');
    T::check(str_contains(LivePreviewService::prepareDocument('<p>x</p>'), 'content="ok"'), 'Theme ohne Seitenkopf');
});

T::run('Verträge', static function () use ($source): void {
    $js = $source('assets/js/post-editor/live-preview.js');
    T::check(str_contains($js, "setAttribute('sandbox', 'allow-same-origin')") && !preg_match('/allow-(scripts|forms|popups|top-navigation)/', $js), 'Sandbox ohne Skripte, Formulare, Popups und Navigation');
    T::check(!preg_match('/srcdoc|innerHTML|document\.write/', $js), 'der Editor schreibt kein HTML in die Vorschau');
    preg_match('/DEBOUNCE_MS = (\d+)/', $js, $debounce);
    T::check((int) ($debounce[1] ?? 0) >= 300 && (int) ($debounce[1] ?? 0) <= 600, 'Wartezeit 300 bis 600 ms');
    foreach (['posts', 'pages'] as $kind) {
        $view = $source("admin/views/{$kind}/edit.php");
        T::check(preg_match('/id="livePreviewToggle"[^>]*aria-expanded="false"[^>]*aria-controls="livePreview"[^>]* hidden>/', $view) === 1, "{$kind}: Schalter ohne JavaScript verborgen");
    }
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('livepreview');
$pdo = $site->pdo();
$site->request('/');
$admin = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$site->createUser('mitglied', 'Pruef-Kennwort-2!');
$member = $site->login('mitglied', 'Pruef-Kennwort-2!');
$adminId = (int) $pdo->query("SELECT id FROM cms_users WHERE username = '" . LiveSite::ADMIN_USER . "'")->fetchColumn();
T::check($admin !== null && $member !== null, 'angemeldet');

$document = static fn (array $blocks): string => (string) json_encode(['time' => 1, 'version' => '2.30', 'blocks' => $blocks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$block = static fn (string $type, array $data): array => ['id' => substr(md5($type . json_encode($data)), 0, 10), 'type' => $type, 'data' => $data];
$content = static fn (string $lead): string => $document([
    $block('paragraph', ['text' => $lead . ' mit <b>Auszeichnung</b> und <a href="https://extern.example/x">Link</a>']),
    $block('header', ['text' => 'Erster Abschnitt', 'level' => 2]),
    $block('list', ['style' => 'unordered', 'items' => [['content' => 'Punkt eins', 'items' => []], ['content' => 'Punkt zwei', 'items' => []]]]),
    $block('header', ['text' => 'Zweiter Abschnitt', 'level' => 2]),
    $block('quote', ['text' => 'Ein Zitat', 'caption' => 'Quelle']),
    $block('code', ['code' => "if (a < b) {\n    c();\n}"]),
    $block('table', ['withHeadings' => true, 'content' => [['Spalte A', 'Spalte B'], ['1', '2']]]),
    $block('checklist', ['items' => [['text' => 'Erledigt', 'checked' => true]]]),
    $block('warning', ['title' => 'Hinweis', 'message' => 'Achtung']),
    $block('delimiter', []),
    $block('image', ['file' => ['url' => '/uploads/bild.jpg'], 'caption' => 'Bild', 'withBorder' => false]),
    $block('embed', ['service' => 'youtube', 'source' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'embed' => 'https://www.youtube.com/embed/aqz-KE-bpKQ', 'width' => 580, 'height' => 320, 'caption' => 'Film']),
    $block('raw', ['html' => '<p onclick="x()">Roh</p><script>alert(1)</script><img src="https://extern.example/pixel.png" alt="">']),
]);

$pdo->exec("INSERT INTO cms_post_categories (name, slug, slug_en) VALUES ('Technik', 'technik', 'technology')");
$categoryId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO cms_post_tags (name, slug, slug_en) VALUES ('Vorhanden', 'vorhanden', 'existing')");
$pdo->prepare("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, title_en, slug_en, content_en, excerpt_en) VALUES ('Alt', 'alt', ?, '', 'draft', ?, 'Old', 'old', ?, '')")->execute([$content('Alter Text'), $adminId, $content('Old text')]);
$postId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO cms_pages (title, slug, content, status, author_id, title_en, slug_en, content_en) VALUES ('Alt', 'alte-seite', ?, 'draft', ?, 'Old', 'old-page', ?)")->execute([$content('Alter Text'), $adminId, $content('Old text')]);
$pageId = (int) $pdo->lastInsertId();

$open = static function (string $kind, int $id, string $lang) use ($site, $admin): array {
    $body = $site->request("/admin/{$kind}?action=edit" . ($id > 0 ? "&id={$id}" : '') . ($lang === 'en' ? '&lang=en' : ''), $admin)['body'];
    $form = (string) (explode('</form>', explode('id="' . ($kind === 'posts' ? 'postForm' : 'pageForm') . '"', $body, 2)[1] ?? '', 2)[0]);
    $fields = [];
    foreach (['csrf_token', 'edit_base_version', 'edit_session'] as $name) {
        preg_match('/name="' . $name . '" value="([^"]*)"/', $form, $match);
        $fields[$name] = html_entity_decode($match[1] ?? '', ENT_QUOTES);
    }
    preg_match('/data-api-token="([^"]+)"/', $body, $match);
    preg_match('/data-preview-url="([^"]+)"/', $body, $url);

    return ['html' => $body, 'fields' => $fields + ['id' => (string) $id, 'editor_locale' => $lang], 'api' => $match[1] ?? '', 'url' => $url[1] ?? ''];
};
$preview = static function (array $opened, string $type, array $input, ?string $jar) use ($site): array {
    return $site->request($opened['url'], $jar, $input + ['content_type' => $type, 'id' => $opened['fields']['id'], 'editor_locale' => $opened['fields']['editor_locale'], 'csrf_token' => $opened['api']]);
};
/** Prüfsummen aller Tabellen; die Vorschau darf keine ändern. */
$snapshot = static function () use ($pdo): array {
    $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
    $sums = [];
    foreach ($pdo->query('CHECKSUM TABLE `' . implode('`, `', $tables) . '`')->fetchAll(\PDO::FETCH_NUM) as $row) {
        $sums[(string) $row[0]] = (string) $row[1];
    }

    return $sums;
};
/** Was sich zwischen zwei Aufrufen derselben Seite unterscheiden darf: Nonce, Token, Startzeit des Kommentarformulars und der Vorschau-Schlüssel in der Adresse. */
$normalize = static fn (string $html): string => trim((string) preg_replace(
    ['/nonce="[^"]*"/', '/\b\d{10}\.[a-f0-9]{32}\b/', '/[a-f0-9]{64}/', '~/preview/[a-zA-Z0-9]+~', '/\s+/'],
    ['nonce', 'zeitstempel', 'token', '/preview/x', ' '],
    LivePreviewService::prepareDocument(str_replace('<meta name="' . LivePreviewService::META_NAME . '" content="ok"><base target="_blank">', '', $html))
));

foreach ([['posts', 'post', $postId, 'de'], ['posts', 'post', $postId, 'en'], ['pages', 'page', $pageId, 'de'], ['pages', 'page', $pageId, 'en']] as [$kind, $type, $id, $lang]) {
    T::run("{$kind} {$lang}: gleiche Ausgabe wie der Vorschau-Link, nichts gespeichert", static function () use ($kind, $type, $id, $lang, $open, $preview, $snapshot, $normalize, $content, $site, $admin, $pdo, $categoryId): void {
        $suffix = $lang === 'en' ? '_en' : '';
        $lead = $lang === 'en' ? 'Fresh paragraph' : 'Frischer Absatz';
        $input = ['title' . $suffix => $lang === 'en' ? 'New title' : 'Neuer Titel & mehr', 'slug' . $suffix => "neu-{$type}-{$lang}", 'content' . $suffix => $content($lead), 'status' => 'draft', 'category_id' => (string) $categoryId, 'show_title_toc' => '1'];
        if ($type === 'post') {
            $input += ['excerpt' . $suffix => 'Kurztext', 'tags' => 'Zusatz, Vorhanden', 'author_display_name' => 'Gastautor', 'publish_date' => '2026-05-04', 'publish_time' => '10:30', 'sponsored_present' => '1', 'sponsored' => '1', 'sponsor_name' => 'Muster GmbH'];
        }
        $opened = $open($kind, $id, $lang);
        $before = $snapshot();
        $live = $preview($opened, $type, $input, $admin);
        $changed = array_keys(array_diff_assoc($snapshot(), $before));
        T::same(200, $live['status'], 'Vorschau antwortet');
        T::same([], $changed, 'keine Tabelle geändert');
        T::check(str_contains($live['body'], $lead) && str_contains($live['body'], 'content="ok"'), 'zeigt den ungespeicherten Text');
        T::check(!str_contains($live['body'], 'Alter Text') && !str_contains($live['body'], '<script') && !str_contains($live['body'], 'onclick='), 'ohne alten Text und Skripte');

        $saved = $site->request("/admin/{$kind}", $admin, $input + $opened['fields'] + ['_action' => 'save']);
        T::check(in_array($saved['status'], [302, 303], true), 'derselbe Stand wird gespeichert');
        $link = json_decode($site->runPhp("echo json_encode(\\CMS\\Services\\Content\\ContentWorkflow::instance()->createPreviewLink('{$type}', {$id}, 1));"), true) ?: [];
        $token = basename((string) parse_url((string) ($link['url'] ?? ''), PHP_URL_PATH));
        $full = $site->request(($lang === 'en' ? '/en' : '') . '/preview/' . $token, $admin);
        T::same(200, $full['status'], 'Vorschau-Link antwortet');
        $a = $normalize($full['body']);
        $b = $normalize($live['body']);
        $at = strspn($a ^ $b, "\0");
        T::check($a === $b, 'Voll- und Live-Vorschau sind gleich' . ($a === $b ? '' : ' – ab: ' . substr($a, max(0, $at - 60), 160) . ' ≠ ' . substr($b, max(0, $at - 60), 160)));
    });
}

T::run('Neuer Inhalt ohne ID', static function () use ($open, $preview, $snapshot, $content, $admin): void {
    foreach (['posts' => 'post', 'pages' => 'page'] as $kind => $type) {
        $opened = $open($kind, 0, 'de');
        $before = $snapshot();
        $live = $preview($opened, $type, ['title' => 'Noch nie gespeichert', 'content' => $content('Entwurfstext')], $admin);
        T::check($live['status'] === 200 && str_contains($live['body'], 'Noch nie gespeichert') && str_contains($live['body'], 'Entwurfstext'), "{$type}: Vorschau vor dem ersten Speichern");
        T::same([], array_keys(array_diff_assoc($snapshot(), $before)), "{$type}: nichts angelegt");
        T::same(200, $preview($opened, $type, [], $admin)['status'], "{$type}: leeres Formular");
    }
});

T::run('Richtlinie der Antwort', static function () use ($open, $preview, $content, $admin, $postId): void {
    $live = $preview($open('posts', $postId, 'de'), 'post', ['title' => 'T', 'content' => $content('x')], $admin);
    $headers = array_change_key_case($live['headers']);
    $header = static fn (string $name): string => implode(' ', (array) ($headers[$name] ?? ''));
    $csp = $header('content-security-policy');
    foreach (["default-src 'none'", "script-src 'none'", "form-action 'none'", "frame-src 'none'", "frame-ancestors 'self'"] as $directive) {
        T::check(str_contains($csp, $directive), $directive);
    }
    T::check(preg_match("/img-src 'self' data:(;| http:\/\/127)/", $csp) === 1 && !str_contains($csp, 'youtube'), 'Bilder nur von der eigenen Website');
    T::same('', $header('content-security-policy-report-only'), 'auch im Debug-Modus verbindlich');
    T::same('SAMEORIGIN', $header('x-frame-options'), 'nur in der eigenen Website einbettbar');
    T::check(str_contains($header('cache-control'), 'no-store') && str_contains($header('x-robots-tag'), 'noindex'), 'kein Cache, kein Index');
});

T::run('Rechte und Grenzen', static function () use ($open, $preview, $content, $admin, $member, $site, $postId, $pageId, $pdo): void {
    $opened = $open('posts', $postId, 'de');
    $error = static fn (array $response, int $status): bool => $response['status'] === $status && str_contains($response['body'], 'content="error"') && !str_contains($response['body'], 'Frischer');
    T::check($error($preview($opened, 'post', ['title' => 'x'], null), 403), 'ohne Anmeldung');
    T::check($error($preview($opened, 'post', ['title' => 'x'], $member), 403), 'Mitglied ohne Recht');
    $csrf = $preview(['api' => 'falsch'] + $opened, 'post', ['title' => 'x'], $admin);
    T::check($error($csrf, 403) && str_contains($csrf['body'], 'data-code="csrf"'), 'falsches Token');
    T::check($error($preview($opened, 'user', ['title' => 'x'], $admin), 400), 'unbekannter Typ');
    T::check($error($preview(['fields' => ['id' => '99999', 'editor_locale' => 'de']] + $opened, 'post', ['title' => 'x'], $admin), 404), 'fehlender Beitrag');
    T::check($error($preview($opened, 'post', ['title' => ['x']], $admin), 422), 'unerwartete Eingabe');
    T::check($error($preview($opened, 'post', ['content' => str_repeat('a', LivePreviewService::MAX_CONTENT_BYTES + 1)], $admin), 413), 'zu großer Text');
    $many = (string) json_encode(['blocks' => array_fill(0, LivePreviewService::MAX_BLOCKS + 1, ['type' => 'paragraph', 'data' => ['text' => 'a']])]);
    T::check($error($preview($opened, 'post', ['content' => $many], $admin), 413), 'zu viele Blöcke');
    $pdo->exec("UPDATE cms_pages SET status = 'trash' WHERE id = {$pageId}");
    T::check($error($preview($open('posts', $postId, 'de'), 'page', ['title' => 'x', 'id' => (string) $pageId], $admin), 422), 'Papierkorb');
    T::same(404, $site->request('/preview/live', $admin)['status'], 'Aufruf ohne Formular ist kein Vorschau-Link');
    T::same(200, $site->request("/admin/posts?action=edit&id={$postId}", $admin)['status'], 'Anmeldung bleibt bestehen');
});

T::run('Fehlerprotokoll', static function () use ($site): void {
    T::check(preg_match('/(PHP )?(Warning|Notice|Deprecated|Fatal error):/', $site->logs()) !== 1, 'keine PHP-Meldungen');
});

$site->stop();
T::finish();
