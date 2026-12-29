<?php
/**
 * Übersetzungsdienst (4.4.0, V44-11.4/.5): Anfragen an DeepL und Google Translate, Textauswahl aus Editor-Blöcken, Zustimmung,
 * Monatslimit, Entwürfe, Stapel und Vorschläge.
 *
 * Teil 1 (immer): Anbieter mit nachgestelltem HTTP-Client, ohne Netz.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation (`lib/LiveSite`) mit einem Anbieter aus einem Plugin.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/translation-service/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Content\Translation\EditorJsTextMap;
use CMS\Services\Content\Translation\Provider\DeepLProvider;
use CMS\Services\Content\Translation\Provider\GoogleTranslateProvider;
use CMS\Services\Content\Translation\Provider\TranslationProviderException;

T::$verbose = in_array('-v', $argv ?? [], true);

/** @param list<array{0: int, 1: mixed}> $answers Status, Antwort */
function tsPost(array $answers, array &$requests): \Closure
{
    return static function (string $url, string $body, array $options) use (&$answers, &$requests): array {
        $requests[] = [$url, json_decode($body, true), $options['headers']];
        [$status, $data] = array_shift($answers) ?? [0, ''];

        return ['success' => $status === 200, 'status' => $status, 'body' => is_string($data) ? $data : json_encode($data), 'headers' => [], 'contentType' => 'application/json'];
    };
}

/** @return array{0: string, 1: bool} Meldung, vielleicht berechnet */
function tsError(callable $call): array
{
    try {
        $call();
    } catch (TranslationProviderException $e) {
        return [$e->getMessage(), $e->billed];
    }

    return ['', false];
}

T::run('DeepL', static function (): void {
    $requests = [];
    $deepl = new DeepLProvider(tsPost([[200, ['translations' => [['text' => 'Bonjour'], ['text' => '<b>Monde</b>']]]], [200, ['translations' => [['text' => 'x']]]]], $requests), 0);
    T::same(['Bonjour', '<b>Monde</b>'], $deepl->translate(['Hallo', '<b>Welt</b>'], 'de', 'fr', 'abc:fx'), 'Reihenfolge');
    T::same(['https://api-free.deepl.com/v2/translate', ['text' => ['Hallo', '<b>Welt</b>'], 'source_lang' => 'DE', 'target_lang' => 'FR', 'tag_handling' => 'html']], [$requests[0][0], $requests[0][1]], 'kostenloser Tarif');
    T::check(in_array('Authorization: DeepL-Auth-Key abc:fx', $requests[0][2], true), 'Schlüssel im Kopf');
    $deepl->translate(['x'], 'de', 'pt-br', 'abc');
    T::same(['https://api.deepl.com/v2/translate', 'PT-BR'], [$requests[1][0], $requests[1][1]['target_lang']], 'Pro-Tarif und Region');
    foreach ([403 => 'API-Schlüssel', 456 => 'Zeichenkontingent', 413 => 'zu lang', 500 => 'gestört', 400 => 'Status 400'] as $status => $needle) {
        $error = tsError(static fn () => (new DeepLProvider(tsPost([[$status, ['message' => 'geheim abc']]], $requests), 0))->translate(['x'], 'de', 'fr', 'abc'));
        T::check(str_contains($error[0], $needle) && !str_contains($error[0], 'abc') && !$error[1], 'Status ' . $status . ': ' . $error[0]);
    }
    $requests = [];
    T::same(['ok'], (new DeepLProvider(tsPost([[429, ''], [503, ''], [200, ['translations' => [['text' => 'ok']]]]], $requests), 0))->translate(['x'], 'de', 'fr', 'k'), 'Überlast: zweimal wiederholt');
    T::same(3, count($requests), 'drei Anfragen');
    T::same(['DeepL ist nicht erreichbar.', true], tsError(static fn () => (new DeepLProvider(tsPost([[0, '']], $requests), 0))->translate(['x'], 'de', 'fr', 'k')), 'ohne Antwort zählt zum Limit');
    T::same(['DeepL hat unvollständig geantwortet.', true], tsError(static fn () => (new DeepLProvider(tsPost([[200, ['translations' => []]]], $requests), 0))->translate(['x'], 'de', 'fr', 'k')), 'unvollständig');
});

T::run('Google Translate', static function (): void {
    $requests = [];
    $google = new GoogleTranslateProvider(tsPost([[200, ['data' => ['translations' => [['translatedText' => 'Hei']]]]]], $requests), 0);
    T::same(['Hei'], $google->translate(['Hallo'], 'de', 'nb', 'geheim'), 'Antwort');
    T::same(['https://translation.googleapis.com/language/translate/v2', ['q' => ['Hallo'], 'source' => 'de', 'target' => 'no', 'format' => 'html']], [$requests[0][0], $requests[0][1]], 'Schlüssel nicht in der Adresse');
    T::check(in_array('X-Goog-Api-Key: geheim', $requests[0][2], true), 'Schlüssel im Kopf');
    $invalid = ['error' => ['code' => 400, 'details' => [['reason' => 'API_KEY_INVALID']]]];
    T::same(['Google Translate lehnt den API-Schlüssel ab.', false], tsError(static fn () => (new GoogleTranslateProvider(tsPost([[400, $invalid]], $requests), 0))->translate(['x'], 'de', 'fr', 'k')), 'ungültiger Schlüssel');
    $quota = ['error' => ['code' => 403, 'errors' => [['reason' => 'dailyLimitExceeded']]]];
    T::check(str_contains(tsError(static fn () => (new GoogleTranslateProvider(tsPost([[403, $quota]], $requests), 0))->translate(['x'], 'de', 'fr', 'k'))[0], 'Kontingent'), 'Kontingent');
});

T::run('Texte aus Editor-Blöcken', static function (): void {
    $document = ['time' => 1, 'blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'A <b>b</b>', 'alignment' => 'left']],
        ['type' => 'code', 'data' => ['code' => 'echo 1;']],
        ['type' => 'list', 'data' => ['style' => 'ordered', 'items' => [['content' => 'L1', 'items' => [['content' => 'L2', 'items' => []]]], 'L3']]],
        ['type' => 'table', 'data' => ['content' => [['T1', ''], ['T2', 'T3']]]],
        ['type' => 'image', 'data' => ['file' => ['url' => '/x.jpg'], 'caption' => 'Bild']],
        ['type' => 'columns', 'data' => ['cols' => [['blocks' => [['type' => 'header', 'data' => ['text' => 'S1', 'level' => 2]]]]]]],
        ['type' => 'mediaText', 'data' => ['heading' => 'M', 'text' => '<p>N</p>', 'imageWidth' => '40']],
        ['type' => 'unbekannt', 'data' => ['text' => 'bleibt']],
        'kaputt',
    ]];
    $seen = [];
    $mapped = EditorJsTextMap::map($document, static function (string $text, bool $html) use (&$seen): string {
        $seen[] = $text . ($html ? '' : '=');

        return strtolower($text);
    });
    T::same(['A <b>b</b>', 'L1', 'L2', 'L3', 'T1', 'T2', 'T3', 'Bild', 'S1', 'M=', '<p>N</p>'], $seen, 'alle Texte, kein Code, keine Einstellung');
    T::same(['a <b>b</b>', 'echo 1;', 'l2', 't3', '/x.jpg', 's1', 'bleibt'], [
        $mapped['blocks'][0]['data']['text'], $mapped['blocks'][1]['data']['code'], $mapped['blocks'][2]['data']['items'][0]['items'][0]['content'], $mapped['blocks'][3]['data']['content'][1][1],
        $mapped['blocks'][4]['data']['file']['url'], $mapped['blocks'][5]['data']['cols'][0]['blocks'][0]['data']['text'], $mapped['blocks'][7]['data']['text'],
    ], 'Struktur bleibt');
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('translation-service');
}

$site = LiveSite::start('translationservice');
$pdo = $site->pdo();
// `LiveSite` verlinkt `plugins/` auf das Repository; das Test-Plugin gehört nur in die Wegwerf-Installation.
if (is_link($site->dir . '/plugins')) {
    unlink($site->dir . '/plugins');
}
$plugin = $site->dir . '/plugins/test-uebersetzer';
mkdir($plugin, 0777, true);
file_put_contents($plugin . '/test-uebersetzer.php', <<<'PHP'
<?php
/**
 * Plugin Name: Test-Übersetzer
 * Version: 1.0.0
 */
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }
\CMS\Hooks::addFilter('cms_translation_providers', static function (array $providers): array {
    $providers[] = new class implements \CMS\Services\Content\Translation\Provider\TranslationProviderInterface {
        public function slug(): string { return 'test'; }
        public function label(): string { return 'Testdienst'; }
        public function translate(array $texts, string $source, string $target, string $apiKey): array {
            file_put_contents(__DIR__ . '/calls.log', json_encode([$texts, $source, $target, $apiKey], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
            if (str_contains(implode(' ', $texts), 'STÖRUNG')) { throw new \CMS\Services\Content\Translation\Provider\TranslationProviderException('Testdienst ist gestört.'); }
            return array_map(static fn (string $t): string => str_replace(['Kaffee', 'kochen', 'Küche', 'Portal', 'Get-Mailbox'], ['Café', 'préparer', 'Cuisine', 'Portail', 'KAPUTT'], $t) . '<script></script>', $texts);
        }
    };
    return $providers;
});
PHP);
$pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('active_plugins', '[\"test-uebersetzer\"]', 1)");
$calls = static fn (): array => array_map(static fn (string $line): array => (array) json_decode($line, true), is_file($plugin . '/calls.log') ? file($plugin . '/calls.log', FILE_IGNORE_NEW_LINES) : []);
$site->createUser('chef', 'Chef-Passwort-123!', 'admin');
$chef = (string) $site->login('chef', 'Chef-Passwort-123!');
$action = static function (array $post, bool $follow = true) use ($site, $chef): string {
    $token = LiveSite::csrfToken($site->request('/admin/translations', $chef)['body'], 'action="/admin/translations"');
    $response = $site->request('/admin/translations', $chef, ['csrf_token' => $token] + $post);
    if ($follow && $response['location'] !== '') {
        $response = $site->request((string) preg_replace('#^https?://[^/]+#', '', $response['location']), $chef);
    }

    return html_entity_decode($response['body']);
};
$json = static fn (string ...$texts): string => (string) json_encode(['blocks' => array_map(static fn (string $text, int $i): array => ['id' => 'b' . $i, 'type' => 'paragraph', 'data' => ['text' => $text]], $texts, array_keys($texts))], JSON_UNESCAPED_UNICODE);
$insert = static function (string $title, string $content) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, published_at) VALUES (?, ?, ?, ?, 'published', 1, '2026-01-02 10:00:00')")
        ->execute([$title, strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $title)), $content, "Kaffee & Kuchen\nzweite Zeile"]);

    return (int) $pdo->lastInsertId();
};
$row = static fn (int $id, string $locale = 'fr'): array => $pdo->query("SELECT * FROM cms_content_translations WHERE entity_type = 'post' AND entity_id = {$id} AND locale = '{$locale}'")->fetch(PDO::FETCH_ASSOC) ?: [];
$used = static fn (): int => (int) $pdo->query("SELECT COALESCE(SUM(character_count), 0) FROM cms_ai_quota_usage WHERE scope_name = 'translation_monthly' AND provider_id = 'test'")->fetchColumn();
$action(['action' => 'save_locales', 'locales' => ['fr', 'it']]);
$post = $insert('Kaffee kochen', $json('Kaffee <strong>kochen</strong> mit <code>Get-Mailbox</code>', '12 : 34', 'Kaffee <strong>kochen</strong> mit <code>Get-Mailbox</code>'));

T::run('Ab Werk aus', static function () use ($site, $chef, $action, $row, $post, $calls): void {
    $page = $site->request('/admin/translations', $chef)['body'];
    T::check(str_contains($page, 'Übersetzungsdienst: aus') && str_contains($page, 'DeepL') && str_contains($page, 'Google Translate') && str_contains($page, 'Testdienst'), 'Karte mit allen Anbietern');
    T::check(!str_contains($page, 'value="translate"'), 'keine Schaltfläche');
    T::check(str_contains($action(['action' => 'translate', 'type' => 'post', 'id' => $post, 'locale' => 'fr']), 'nicht eingerichtet'), 'Aufruf abgelehnt');
    $action(['action' => 'save_service', 'provider' => 'test', 'keys' => ['test' => 'schluessel-123'], 'limit' => '1000']);
    T::check(str_contains($action(['action' => 'translate', 'type' => 'post', 'id' => $post, 'locale' => 'fr']), 'nicht eingerichtet'), 'ohne Zustimmung abgelehnt');
    T::same([[], []], [$calls(), $row($post)], 'nichts gesendet, nichts gespeichert');
});

T::run('Einrichten', static function () use ($site, $chef, $action, $pdo): void {
    T::check(str_contains($action(['action' => 'save_service', 'provider' => 'gibtsnicht', 'limit' => '10']), 'gibt es nicht'), 'unbekannter Dienst');
    T::check(str_contains($action(['action' => 'save_service', 'provider' => 'test', 'limit' => '0']), 'Monatslimit'), 'Limit ist Pflicht');
    T::check(str_contains($action(['action' => 'save_service', 'provider' => 'deepl', 'limit' => '1000', 'allow_external' => '1']), 'fehlt noch der API-Schlüssel'), 'Hinweis auf fehlenden Schlüssel');
    $page = $action(['action' => 'save_service', 'provider' => 'test', 'limit' => '1000', 'allow_external' => '1']);
    T::check(str_contains($page, 'Übersetzungsdienst: Testdienst') && str_contains($page, '0 von 1.000 Zeichen'), 'einsatzbereit, Schlüssel blieb');
    T::check(!str_contains($page, 'schluessel-123'), 'Schlüssel erscheint nicht');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_settings WHERE option_value LIKE '%schluessel-123%'")->fetchColumn(), 'verschlüsselt gespeichert');
});

T::run('Einzeln übersetzen', static function () use ($site, $action, $row, $post, $calls, $used): void {
    $page = $action(['action' => 'translate', 'type' => 'post', 'id' => $post, 'locale' => 'fr']);
    T::check(str_contains($page, 'Entwurf übersetzt'), 'Meldung');
    $fr = $row($post);
    T::same(['Café préparer', 'draft', 'machine', 'cafe-preparer'], [$fr['title'] ?? '', $fr['status'] ?? '', $fr['method'] ?? '', $fr['slug'] ?? ''], 'Entwurf');
    T::same("Café & Kuchen\nzweite Zeile", $fr['excerpt'] ?? '', 'Kurztext mit Zeilenumbruch und Sonderzeichen');
    $blocks = json_decode((string) ($fr['content_json'] ?? ''), true)['blocks'] ?? [];
    T::same('Café <strong>préparer</strong> mit <code>Get-Mailbox</code>', $blocks[0]['data']['text'] ?? '', 'Code unverändert, kein Skript');
    T::same('12 : 34', $blocks[1]['data']['text'] ?? '', 'Zahlen bleiben');
    [$texts, $source, $target, $key] = $calls()[0];
    T::same([3, 'de', 'fr', 'schluessel-123'], [count($texts), $source, $target, $key], 'gleicher Text nur einmal, Zahlen gar nicht');
    T::same(array_sum(array_map(mb_strlen(...), $texts)), $used(), 'Zeichen gezählt');
    T::same(404, $site->request('/fr/blog/cafe-preparer')['status'], 'Entwurf nicht öffentlich');
    T::check(str_contains($action(['action' => 'translate', 'type' => 'post', 'id' => $post, 'locale' => 'fr']), 'gibt es schon'), 'vorhandene Fassung bleibt');
    T::same([1, $fr], [count($calls()), $row($post)], 'ohne Anfrage');
});

T::run('Vorschläge ohne Speichern', static function () use ($action, $row, $post, $pdo): void {
    $before = $row($post);
    $page = $action(['action' => 'suggest', 'type' => 'post', 'id' => $post, 'locale' => 'fr', 'title' => 'Eigener Titel', 'slug' => 'mein-slug', 'status' => 'draft', 'content' => '']);
    T::check(str_contains($page, 'noch nicht gespeichert') && str_contains($page, 'value="Café préparer"') && str_contains($page, 'value="mein-slug"'), 'Vorschlag im Formular');
    T::same($before, $row($post), 'nichts gespeichert');
    $pdo->exec("INSERT INTO cms_post_categories (name, slug, description) VALUES ('Küche', 'kueche', 'Kaffee')");
    $category = (int) $pdo->lastInsertId();
    $page = $action(['action' => 'suggest_terms', 'type' => 'category', 'locale' => 'fr', 'terms' => [$category => ['name' => '', 'slug' => '', 'description' => 'Von Hand']]]);
    T::check(str_contains($page, 'value="Cuisine"') && str_contains($page, 'Von Hand</textarea>'), 'nur leere Felder');
    $pdo->prepare("INSERT INTO cms_site_tables (table_name, table_slug, columns_json, rows_json, settings_json) VALUES ('P', 'p', '[]', '[]', ?)")->execute([json_encode(['content_mode' => 'hub', 'hub_slug' => 'p', 'hub_hero_title' => 'Portal'])]);
    $page = $action(['action' => 'suggest_hub', 'id' => (int) $pdo->lastInsertId(), 'locale' => 'fr']);
    T::check(str_contains($page, 'value="Portail"'), 'Hub-Site');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_content_translations WHERE entity_type IN ('category', 'hub_site')")->fetchColumn(), 'nichts gespeichert');
});

T::run('Störung und Monatslimit', static function () use ($action, $insert, $json, $row, $used, $calls): void {
    $broken = $insert('STÖRUNG', $json('x'));
    $before = $used();
    T::check(str_contains($action(['action' => 'translate', 'type' => 'post', 'id' => $broken, 'locale' => 'fr']), 'Testdienst ist gestört.'), 'Meldung des Anbieters');
    T::same([$before, []], [$used(), $row($broken)], 'nicht gezählt, nichts gespeichert');
    $long = $insert('Lang', $json(str_repeat('Kaffee ', 200)));
    $count = count($calls());
    T::check(str_contains($action(['action' => 'translate', 'type' => 'post', 'id' => $long, 'locale' => 'fr']), 'Das Monatslimit von 1.000 Zeichen reicht'), 'Limit erreicht');
    T::same([$count, $before, []], [count($calls()), $used(), $row($long)], 'nichts gesendet');
});

T::run('Stapel', static function () use ($action, $pdo, $insert, $json): void {
    $pdo->exec("DELETE FROM cms_posts WHERE title IN ('STÖRUNG', 'Lang')");
    for ($i = 1; $i <= 11; $i++) {
        $insert('Kaffee Nummer ' . $i, $json('Kaffee ' . $i));
    }
    $action(['action' => 'save_service', 'provider' => 'test', 'limit' => '100000', 'allow_external' => '1']);
    $total = (int) $pdo->query('SELECT COUNT(*) FROM cms_posts WHERE trashed_at IS NULL')->fetchColumn();
    $page = $action(['action' => 'translate_batch', 'type' => 'post', 'locale' => 'it']);
    T::check(str_contains($page, '10 Entwürfe angelegt. Es fehlen noch ' . ($total - 10) . '.'), 'erste zehn');
    $action(['action' => 'translate_batch', 'type' => 'post', 'locale' => 'it']);
    T::same([$total, 0], [(int) $pdo->query("SELECT COUNT(*) FROM cms_content_translations WHERE entity_type = 'post' AND locale = 'it'")->fetchColumn(), (int) $pdo->query("SELECT COUNT(*) FROM cms_content_translations WHERE locale = 'it' AND status <> 'draft'")->fetchColumn()], 'alle da, alle Entwurf');
    T::check(str_contains($action(['action' => 'translate_batch', 'type' => 'post', 'locale' => 'it']), 'Es fehlt keine Fassung.'), 'fertig');
});

T::run('Englisch im Editor', static function () use ($site, $chef, $post, $json, $pdo): void {
    $editor = html_entity_decode($site->request("/admin/posts?action=edit&id={$post}&lang=en", $chef)['body']);
    T::check(str_contains($editor, 'Mit Testdienst nach EN übersetzen') && preg_match('/"serviceTranslation":\{[^}]*"csrfToken":"([^"]+)"/', $editor, $match) === 1, 'Schaltfläche in der EN-Ansicht');
    $request = static fn (array $data, ?string $jar): array => $site->request('/admin/translation-service', $jar, $data + ['csrf_token' => $match[1] ?? '', 'content_type' => 'post', 'target_locale' => 'en', 'title' => '', 'excerpt' => '', 'editor_data' => '{"blocks":[]}']);
    $answer = json_decode($request(['title' => 'Kaffee kochen', 'editor_data' => $json('Kaffee')], $chef)['body'], true);
    T::same([true, true, 'Café préparer', 'cafe-preparer'], [$answer['success'] ?? null, $answer['preview_required'] ?? null, $answer['translation']['title'] ?? '', $answer['translation']['slug'] ?? ''], 'Vorschau');
    T::same('', (string) $pdo->query("SELECT COALESCE(title_en, '') FROM cms_posts WHERE id = {$post}")->fetchColumn(), 'nichts gespeichert');
    T::same(403, $request(['csrf_token' => 'falsch', 'title' => 'Kaffee'], $chef)['status'], 'ohne Token abgelehnt');
    T::check($request(['title' => 'Kaffee'], null)['status'] !== 200, 'ohne Anmeldung abgelehnt');
    T::check(!str_contains($site->request("/admin/posts?action=edit&id={$post}", $chef)['body'], 'Mit Testdienst'), 'nicht in der deutschen Ansicht');
});

T::run('Rechte', static function () use ($site, $pdo, $calls, $post): void {
    $site->createUser('redaktion', 'Redaktion-Passwort-123!', 'editor');
    $site->grant('editor', 'manage_translations', false);
    $jar = (string) $site->login('redaktion', 'Redaktion-Passwort-123!');
    $token = LiveSite::csrfToken($site->request('/member', $jar)['body']);
    $count = count($calls());
    $before = $pdo->query("SELECT option_value FROM cms_settings WHERE option_name LIKE '%monthly_limit%'")->fetchColumn();
    foreach ([['action' => 'save_service', 'provider' => '', 'limit' => '5'], ['action' => 'translate_batch', 'type' => 'post', 'locale' => 'fr']] as $data) {
        $site->request('/admin/translations', $jar, ['csrf_token' => $token] + $data);
    }
    $site->request('/admin/translation-service', $jar, ['csrf_token' => $token, 'content_type' => 'post', 'title' => 'Kaffee', 'editor_data' => '{"blocks":[]}']);
    T::same([$count, $before], [count($calls()), $pdo->query("SELECT option_value FROM cms_settings WHERE option_name LIKE '%monthly_limit%'")->fetchColumn()], 'ohne Recht keine Anfrage und keine Änderung');
});

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|\[ERROR\]|schluessel-123).*$/mi', $site->logs(), $lines);
T::same([], $lines[0], 'keine Fehler und kein Schlüssel im Protokoll');
$site->stop();
T::finish('translation-service');
