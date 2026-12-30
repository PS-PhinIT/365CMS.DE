<?php
/**
 * Szenarien des Vergleichstests (4.5.0): läuft über `LiveSite::runPhp()` in der Testinstallation und gibt je Fall aus, was
 * danach feststeht: Antwort, Zeile, Revisionen, Weiterleitungen und Reihenfolge der Hooks. Zeitpunkte von heute stehen als
 * „<jetzt>“ in der Ausgabe.
 */

declare(strict_types=1);

require_once ABSPATH . 'includes/functions.php';
require_once ABSPATH . 'assets/htmlpurifier/HTMLPurifier.auto.php';
require_once ABSPATH . 'admin/modules/knowledgebase/KnowledgebaseModule.php';

use CMS\Auth;
use CMS\Database;
use CMS\Hooks;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeRepository;

$_SESSION = [];
$db = Database::instance();
$pdo = $db->getPdo();
\CMS\Services\RedirectService::getInstance(); // legt die Tabelle der Weiterleitungen an
$log = [];
$calls = [];

foreach (['cms_after_content_entry_save', 'cms_after_translation_save', 'cms_knowledgebase_entry_saved', 'cms_content_status_changed', 'cms_content_submitted', 'cms_content_approved', 'cms_content_returned', 'cms_content_withdrawn'] as $hook) {
    Hooks::addAction($hook, static function (mixed ...$args) use ($hook, &$calls): void {
        $calls[] = [$hook, ...$args];
    }, 5);
}
$filter = null;
Hooks::addFilter('cms_prepare_content_entry_save_payload', static function (mixed $values, mixed ...$args) use (&$filter, &$calls): mixed {
    $calls[] = ['cms_prepare_content_entry_save_payload', $values, ...$args];

    return $filter !== null ? $filter($values) : $values;
}, 10);

/** Angemeldetes Konto setzen, ohne den Weg über Sitzung und Cookies. */
$login = static function (?string $name) use ($pdo): int {
    $user = null;
    if ($name !== null) {
        $statement = $pdo->prepare('SELECT id, username, email, display_name, role, status FROM cms_users WHERE username = ?');
        $statement->execute([$name]);
        $user = $statement->fetch(PDO::FETCH_OBJ);
    }
    (new ReflectionProperty(Auth::class, 'currentUser'))->setValue(Auth::instance(), $user ?: null);

    return (int) ($user->id ?? 0);
};
$rows = static fn (string $sql, array $params = []): array => $db->execute($sql, $params)->fetchAll(PDO::FETCH_ASSOC) ?: [];
/**
 * Spalten ohne Wert weglassen: Der Vergleich bleibt lesbar, und neue Spalten mit leerer Vorgabe stören nicht. Die Quelle einer
 * Version gibt es erst seit Schema v31, sie prüft die Suite change-source.
 */
$compact = static fn (array $row): array => array_filter(array_diff_key($row, ['created_at' => 1, 'updated_at' => 1, 'source' => 1]), static fn (mixed $value): bool => $value !== null);
$observe = static function (string $case, string $table, Closure $work) use (&$log, &$calls, $rows, $compact, $db): array {
    static $before = [];
    $calls = [];
    $db->execute("UPDATE cms_{$table} SET updated_at = '2020-01-01 00:00:00'");
    $result = $work();
    // Sprachfassungen ohne ihre Nummer: Jedes Angleichen des Spiegels verbraucht eine.
    $key = $table === 'content_translations' ? "CONCAT(entity_type, ':', entity_id, ':', locale)" : 'id';
    $row = array_map(static fn (array $one): array => $table === 'content_translations' ? array_diff_key($one, ['id' => 1]) : $one, $rows("SELECT {$key} AS schluessel, t.* FROM cms_{$table} t ORDER BY {$key}"));
    $after = array_column(array_map($compact, $row), null, 'schluessel');
    $log[$case] = [
        'antwort' => $result,
        'zeilen' => array_filter($after, static fn (array $one): bool => $one !== ($before[$table][$one['schluessel']] ?? null)),
        'anzahl' => count($after),
        'geaendert' => array_column(array_filter($row, static fn (array $one): bool => $one['updated_at'] !== '2020-01-01 00:00:00'), 'schluessel'),
        'hooks' => $calls,
        'weiterleitungen' => array_column($rows('SELECT source_path, target_url FROM cms_redirect_rules WHERE is_active = 1 ORDER BY source_path'), 'target_url', 'source_path'),
    ];
    $before[$table] = $after;

    return $result;
};

$doc = static fn (string $text, string $id = 'block-0001'): string => (string) json_encode(['time' => 1, 'blocks' => [
    ['id' => $id, 'type' => 'paragraph', 'data' => ['text' => $text]],
    ['type' => 'list', 'data' => ['style' => 'unordered', 'items' => ['eins', 'zwei <script>x</script>']]],
], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE);

// ── Eigene Einträge ─────────────────────────────────────────────────────────────────────────────────────────────────

$flags = ['content' => '1', 'excerpt' => '1', 'image' => '1', 'archive' => '1', 'is_active' => '1'];
$types = ContentTypeRepository::getInstance();
$types->save(0, ['label' => 'Referenzen', 'singular' => 'Referenz', 'key' => 'referenz', 'route_prefix' => 'referenzen'] + $flags);
$types->save(0, ['label' => 'Termine', 'key' => 'termin', 'route_prefix' => 'termine', 'is_active' => '1']);
$referenz = $types->byKey('referenz');
$termin = $types->byKey('termin');
(new ReflectionMethod(\CMS\Services\FeatureHooks\ContentTypeHooks::class, 'registerWorkflow'))->invoke(null, $referenz);
$pdo->exec("INSERT INTO cms_custom_field_groups (name, slug, target_types_json, is_active) VALUES ('Angaben', 'angaben', '[\"referenz\",\"kb_entry\"]', 1)");
$pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type, rules_json) VALUES (" . (int) $pdo->lastInsertId() . ", 'Kunde', 'kunde', 'text', '{\"required\":true}')");
$pdo->exec("INSERT INTO cms_redirect_rules (source_path, target_url, redirect_type, is_active, notes) VALUES ('/referenzen/umgeleitet', '/ziel', 301, 1, 'von Hand'), ('/fr/kb/redirige', '/ziel', 301, 1, 'von Hand')");
$pdo->exec("INSERT INTO cms_role_permissions (role, capability, granted) VALUES ('author', 'edit_content_referenz', 1) ON DUPLICATE KEY UPDATE granted = 1");

$entry = static function (string $case, int $id, array $post, string $as = 'admin', $type = null) use ($observe, $login, $referenz): int {
    $user = $login($as !== '' ? $as : null);
    $result = $observe('eintrag/' . $case, 'content_entries', static fn (): array => ContentEntryService::getInstance()->save($type ?? $referenz, $id, $post, $user));

    return (int) ($result['id'] ?? 0);
};
$full = ['title' => 'Erster <b>Eintrag</b>', 'title_en' => 'First', 'slug' => '', 'slug_en' => 'first', 'content' => $doc('Text'), 'content_en' => $doc('English'),
    'excerpt' => " Kurz\r\nzweite Zeile ", 'excerpt_en' => 'Short', 'featured_image' => '/uploads/a.jpg', 'status' => 'draft', 'published_date' => '', 'published_time' => ''];
$entry('ohne Titel', 0, ['title' => '  ', 'title_en' => ''] + $full);
$entry('ohne Recht', 0, $full, '');
$first = $entry('neu', 0, $full);
$entry('unverändert', $first, $full);
$entry('nur Teile gesendet', $first, ['title' => 'Erster Eintrag', 'title_en' => 'First', 'slug' => 'erster-eintrag', 'slug_en' => 'first', 'status' => 'draft']);
$second = $entry('automatischer Slug weicht aus', 0, ['title_en' => '', 'slug_en' => ''] + $full);
$entry('Slug vergeben', $second, ['slug' => 'erster-eintrag'] + $full);
$entry('englischer Slug vergeben', $second, ['slug' => 'zweiter'] + $full);
$entry('Weiterleitung von Hand', $second, ['slug' => 'umgeleitet', 'slug_en' => ''] + $full);
$entry('Slug ohne Zeichen', 0, ['title' => '???', 'title_en' => '', 'slug_en' => ''] + $full);
$entry('Datum ungültig', $first, ['published_date' => '2031-02-31'] + $full);
$entry('Uhrzeit ohne Datum', $first, ['published_time' => '10:00'] + $full);
$entry('Pflichtfeld fehlt', $first, ['status' => 'published', 'custom_fields_present' => '1', 'custom_fields' => ['kunde' => '']] + $full);
$entry('Pflichtfeld im Entwurf leer', $first, ['custom_fields_present' => '1', 'custom_fields' => ['kunde' => '']] + $full);
$entry('veröffentlicht', $first, ['slug' => 'erster', 'status' => 'published', 'custom_fields_present' => '1', 'custom_fields' => ['kunde' => 'ACME']] + $full);
$entry('Slug veröffentlicht geändert', $first, ['slug' => 'umbenannt', 'slug_en' => 'renamed', 'status' => 'published', 'published_date' => '2031-05-06', 'published_time' => '07:08'] + $full);
$entry('unbekannter Status', $first, ['slug' => 'umbenannt', 'status' => 'trash'] + $full);
$entry('Inhalt geleert', $first, ['slug' => 'umbenannt', 'status' => 'published', 'content' => '{"blocks":[]}', 'content_en' => '', 'excerpt' => '', 'featured_image' => 'javascript:x'] + $full);
$entry('Inhalt als HTML', $first, ['slug' => 'umbenannt', 'status' => 'private', 'content' => '<h2>Alt</h2><p>Text <a href="javascript:x">Link</a></p>'] + $full);
$entry('Bereiche abgeschaltet', 0, $full, 'admin', $termin);
$entry('fremder Eintrag', $second, $full, 'autorin');
$own = $entry('Autorin: veröffentlichen wird Prüfung', 0, ['title' => 'Eigener', 'slug_en' => 'own', 'status' => 'published', 'featured_image_temp_path' => 'pages/temp/x.png'] + $full, 'autorin');
$entry('Autorin: zurückziehen', $own, ['title' => 'Eigener', 'slug_en' => 'own', 'status' => 'draft'] + $full, 'autorin');
$entry('Autorin: einreichen', $own, ['title' => 'Eigener', 'slug_en' => 'own', 'status' => 'draft', 'publish_intent' => 'submit', 'workflow_comment' => 'Bitte lesen'] + $full, 'autorin');
$entry('Prüfung: veröffentlicht', $own, ['title' => 'Eigener', 'slug_en' => 'own', 'status' => 'published'] + $full);
$entry('Autorin: ändert Veröffentlichtes', $own, ['title' => 'Eigener 2', 'slug' => 'eigener', 'slug_en' => 'own', 'status' => 'published', 'content' => $doc('neu')] + $full, 'autorin');
$entry('gibt es nicht', 99999, $full);
$filter = static fn (array $values): array => ['title' => 'Vom Filter', 'status' => 'published', 'fremd' => 1] + $values;
$entry('Filter ändert Titel und Status', $own, ['title' => 'Eigener', 'slug_en' => 'own', 'status' => 'draft'] + $full, 'autorin');
$filter = static fn (array $values): string => 'kaputt';
$entry('Filter ohne Liste', $second, ['slug_en' => '', 'slug' => 'zweiter'] + $full);
$filter = static function (array $values) use ($pdo, $second): array {
    $pdo->exec("UPDATE cms_content_entries SET status = 'trash' WHERE id = {$second}");

    return $values;
};
$entry('gleichzeitig in den Papierkorb', $second, ['slug_en' => '', 'slug' => 'zweiter', 'title' => 'Verspätet'] + $full);
$filter = null;
$entry('im Papierkorb', $second, $full);
// Hochgeladene Medien: nur Administratoren nehmen Dateien aus pages/temp mit.
@mkdir(ABSPATH . 'uploads/pages/temp', 0755, true);
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
foreach (['bild', 'titel', 'fremd'] as $name) {
    file_put_contents(ABSPATH . "uploads/pages/temp/{$name}.png", $png);
}
$image = static fn (string $name): string => (string) json_encode(['blocks' => [['type' => 'image', 'data' => ['file' => ['url' => "/uploads/pages/temp/{$name}.png"], 'caption' => 'B']]]]);
$entry('Medien verschoben', 0, ['title' => 'Medien', 'slug_en' => '', 'content' => $image('bild'), 'featured_image' => '/uploads/pages/temp/titel.png', 'featured_image_temp_path' => 'pages/temp/titel.png'] + $full);
$entry('Medien ohne Recht', 0, ['title' => 'Medien 2', 'slug_en' => '', 'content' => $image('fremd'), 'featured_image' => '/uploads/pages/temp/fremd.png', 'featured_image_temp_path' => 'pages/temp/fremd.png'] + $full, 'autorin');
$log['eintrag/Dateien'] = array_map(static fn (string $path): string => substr($path, strlen(ABSPATH)), [...(glob(ABSPATH . 'uploads/pages/*/*.png') ?: [])]);
// Bildadressen enthalten den Port der Testinstallation, der Fingerabdruck dann auch.
$log['eintrag/Revisionen'] = array_map(static fn (array $row): array => array_diff_key($compact($row), str_starts_with((string) $row['featured_image'], 'http') ? ['fingerprint' => 1] : []), $rows('SELECT * FROM cms_content_entry_revisions ORDER BY id'));
$log['eintrag/Verlauf'] = array_map($compact, $rows('SELECT * FROM cms_content_workflow_events ORDER BY id'));

// ── Wissensdatenbank ────────────────────────────────────────────────────────────────────────────────────────────────

$persist = new ReflectionMethod(KnowledgebaseModule::class, 'persistEntry');
$login('admin');
$pdo->exec("INSERT INTO cms_kb_categories (name, slug) VALUES ('Netz', 'netz')");
$kb = static function (string $case, int $id, array $post) use ($observe, $persist): int {
    $result = $observe('kb/' . $case, 'kb_entries', static fn (): array => $persist->invoke(new KnowledgebaseModule(), ['entry_id' => (string) $id] + $post));

    return (int) ($result['id'] ?? 0);
};
$pdo->exec('DELETE FROM cms_kb_entries');
$term = ['title' => 'DNS <b>x</b>', 'keyword' => 'DNS', 'slug' => '', 'excerpt' => 'Kurz', 'tooltip_text' => 'Tipp', 'synonyms' => "Namensdienst\nnameserver", 'category' => 'Netz', 'priority' => '5',
    'is_active' => '1', 'is_whole_word' => '1', 'is_case_sensitive' => '0', 'max_links_per_page' => '3', 'content' => $doc('Übersicht'), 'expires_date' => '', 'expires_time' => '', 'review_due_date' => ''];
$kb('ohne Titel', 0, ['title' => ''] + $term);
$kb('Kategorie fehlt', 0, ['category' => 'Gibt es nicht'] + $term);
$kb('Ablauf ungültig', 0, ['expires_date' => '2031-13-01'] + $term);
$kb('aktiv, aber abgelaufen', 0, ['expires_date' => '2020-01-01'] + $term);
$kbId = $kb('neu', 0, $term);
$kb('unverändert', $kbId, $term);
$kb('gleicher Slug weicht aus', 0, $term);
$kb('Termine', $kbId, ['expires_date' => '2031-01-02', 'expires_time' => '03:04', 'review_due_date' => '2031-02-03'] + $term);
$kb('ohne Terminfelder', $kbId, ['title' => 'DNS 2'] + array_diff_key($term, ['expires_date' => 1, 'expires_time' => 1, 'review_due_date' => 1]));
$kb('gespeichertes Ablaufdatum gilt', $kbId, array_diff_key($term, ['expires_date' => 1]));
$kb('Pflichtfeld fehlt', $kbId, ['custom_fields_present' => '1', 'custom_fields' => ['kunde' => '']] + $term);
$kb('eigene Felder', $kbId, ['custom_fields_present' => '1', 'custom_fields' => ['kunde' => 'ACME'], 'custom_fields_json' => '{"böse":1}'] + $term);
$kb('Feldwert aus der Anfrage zählt nicht', $kbId, ['custom_fields_json' => '{"böse":1}'] + $term);
$kb('inaktiv und abgelaufen', $kbId, ['is_active' => '0', 'expires_date' => '2020-01-01'] + $term);
$kb('gibt es nicht', 99999, $term);

// ── Sprachfassungen ─────────────────────────────────────────────────────────────────────────────────────────────────

$pdo->prepare("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, published_at, title_en, slug_en, content_en) VALUES ('Kaffee', 'kaffee', ?, 'Kurz', 'published', 1, '2024-01-01 00:00:00', 'Coffee', 'coffee', ?)")->execute([$doc('Deutsch'), $doc('English')]);
$post = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO cms_posts (title, slug, content, status, author_id) VALUES ('Tee', 'tee', ?, 'draft', 1)")->execute([$doc('Nur deutsch')]);
$tea = (int) $pdo->lastInsertId();
\CMS\Services\Content\Translation\TranslationMirror::getInstance()->sync('post', $tea);
$pdo->exec("INSERT INTO cms_downloads_items (title, slug, summary, description, status, created_by, seo_title) VALUES ('Werkzeug', 'werkzeug', 'Kurz', 'Lang', 'published', 1, 'SEO')");
$download = (int) $pdo->lastInsertId();
$editor = TranslationEditorService::getInstance();
$translate = static function (string $case, string $type, int $id, string $locale, array $input, string $as = 'admin', ?Closure $work = null) use ($observe, $login, $editor): void {
    $user = $login($as !== '' ? $as : null);
    $observe('sprache/' . $case, 'content_translations', $work ?? static fn (): array => $editor->save($type, $id, $locale, $input, $user));
};
$french = ['title' => 'Le <i>café</i>', 'slug' => '', 'excerpt' => 'Bref', 'content' => $doc('Français'), 'status' => 'published', 'meta' => ['meta_title' => 'Café', 'canonical_url' => '/fr/x', 'fremd' => 'x']];
$translate('gibt es nicht', 'post', 99999, 'fr', $french);
$translate('Sprache aus', 'post', $post, 'es', $french);
$translate('ohne Titel', 'post', $post, 'fr', ['title' => ''] + $french);
$translate('Adresse ungültig', 'post', $post, 'fr', ['meta' => ['canonical_url' => 'kaputt']] + $french);
$translate('ohne Inhalt veröffentlichen', 'post', $post, 'fr', ['content' => ''] + $french);
$translate('ohne Freigaberecht', 'post', $post, 'fr', ['title' => 'Brouillon'] + $french, 'autorin');
$translate('Slug ohne Zeichen', 'post', $post, 'fr', ['slug' => '???'] + $french);
$translate('Slug vergeben', 'post', $post, 'fr', ['slug' => 'tee'] + $french);
$translate('veröffentlicht', 'post', $post, 'fr', $french);
$translate('veröffentlicht ohne Freigaberecht', 'post', $post, 'fr', ['title' => 'Piraté'] + $french, 'autorin');
$translate('neue Adresse', 'post', $post, 'fr', ['title' => 'Le café 2', 'slug' => 'nouveau'] + $french);
$translate('zurück auf Entwurf', 'post', $post, 'fr', ['title' => 'Le café 3', 'slug' => 'nouveau', 'status' => 'draft', 'meta' => []] + $french);
$translate('Inhalt als HTML', 'post', $tea, 'fr', ['title' => 'Thé', 'content' => '<p>Un <b>thé</b></p>'] + $french);
$translate('Kopie aus dem Deutschen', 'post', $tea, 'it', [], 'admin', static fn (): array => $editor->createFromSource('post', $tea, 'it', 1));
$revision = (int) $db->get_var('SELECT MIN(id) FROM cms_content_translation_revisions');
$translate('Version zurück', 'post', $post, 'fr', [], 'admin', static fn (): array => $editor->restoreRevision('post', $post, 'fr', $revision, 1));
$translate('Englisch: nur SEO', 'post', $post, 'en', ['meta' => ['meta_title' => 'Coffee', 'meta_description' => 'Hot']]);
$translate('Englisch ohne Freigaberecht', 'post', $post, 'en', ['meta' => ['meta_title' => 'X']], 'autorin');
$translate('Englisch fehlt', 'post', $tea, 'en', ['meta' => ['meta_title' => 'X']]);
$translate('Download', 'download', $download, 'en', ['title' => 'Tool', 'content' => $doc('Long'), 'slug' => 'tool', 'status' => 'published', 'excerpt' => 'S', 'meta' => ['meta_title' => 'T', 'og_title' => 'weg']]);
$translate('Download, Slug belegt durch das CMS', 'download', $download, 'fr', ['title' => 'Outil', 'slug' => 'file'] + $french);
$translate('Wissensdatenbank', 'kb_entry', $kbId, 'fr', ['title' => 'DNS', 'content' => $doc('Aperçu'), 'meta' => ['tooltip_text' => 'Aide']] + $french);
$translate('Wissensdatenbank: Weiterleitung von Hand', 'kb_entry', $kbId, 'fr', ['title' => 'DNS', 'slug' => 'redirige'] + $french);
$translate('Eintrag', 'content_entry', $first, 'fr', ['title' => 'Référence'] + $french);
$translate('Eintrag, neue Adresse', 'content_entry', $first, 'fr', ['title' => 'Référence', 'slug' => 'nouvelle'] + $french);
$log['sprache/Versionen'] = array_map($compact, $rows('SELECT * FROM cms_content_translation_revisions ORDER BY id'));
$log['audit'] = $rows("SELECT action, entity_type, entity_id FROM cms_audit_log WHERE action LIKE 'translations.%' ORDER BY id");

$lines = [];
foreach ($log as $case => $result) {
    $lines[] = json_encode((string) $case, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ': ' . json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}
echo "\n===\n" . preg_replace_callback('/20\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', static fn (array $m): string => abs(time() - (int) strtotime($m[0])) < 600 ? '<jetzt>' : $m[0], "{\n" . implode(",\n", $lines) . "\n}");
