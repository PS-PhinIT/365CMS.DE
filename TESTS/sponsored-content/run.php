<?php
/**
 * Kennzeichnung „Anzeige“ – Oberfläche, Rechte, Nebenwege und Ausgabe (4.3.5, S-02 … S-12, D435-13/14/18; Q-04).
 *
 * Teil 1 (immer, SQLite im Speicher wie `link-rel`):
 * - S-03/D435-14: Entfernen bei veröffentlichten Beiträgen nur mit Veröffentlichungsrecht, Meldung, Audit nach dem Speichern.
 * - S-04: Mitglieder-Entwürfe und Vorlagenfelder mit `_` können `_cms` nicht setzen; Import normalisiert `_cms`,
 *   entfernt beim Überschreiben keine Kennzeichnung und protokolliert Änderungen (`source = import`).
 * - S-12: `content_updated_at` im Inhaltsaustausch.
 * - D435-18: sichtbarer Werbehinweis hinter Werbelinks (Einstellung, Standard aus), idempotent, sonst byte-gleich.
 * - Hinweis im Editor (Werbelink ohne Kennzeichnung), Theme-Stellen, Sprachschlüssel, Einstellungen, API-Feld.
 *
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation mit eingebautem PHP-Server wie
 * `core-performance`; Speichern über das Admin-Formular, Einzelansicht (Badge, Hinweiskasten, `rel`, JSON-LD
 * `sponsor`), Blogliste, RSS (Titelpräfix, `<category>`), `news.xml` (Ausschluss per Einstellung), Werbehinweis.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/sponsored-content/run.php [-v]
 */

declare(strict_types=1);

if (($argv[1] ?? '') === '--install') {
    sponsoredInstallSite((string) $argv[2], (string) $argv[3]);
    exit(0);
}

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://example.test');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';
require_once ABSPATH . 'includes/functions/translation.php';
require_once ABSPATH . 'includes/functions/sponsored-content.php';
require_once ABSPATH . 'admin/modules/posts/PostsModule.php';
require_once ABSPATH . 'admin/modules/seo/SeoSuiteModule.php';

use CMS\Services\Content\LinkContext;
use CMS\Services\Content\SponsoredContentService;
use CMS\Services\Content\SponsoredLinkPolicy;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\Exchange\ContentRowExchangeProvider;
use CMS\Services\FeatureHooks\SponsoredContentHooks;
use CMS\Services\PostPublishChecklistService;

T::$verbose = in_array('-v', $argv ?? [], true);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    T::info('pdo_sqlite fehlt: Suite übersprungen');
    T::finish();
}

final class SponsoredTestDatabase extends \CMS\Database
{
    public PDO $sqlite;

    public function __construct()
    {
        $this->prefix = 'cms_';
        $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
        $this->sqlite->exec("CREATE TABLE cms_posts (id INTEGER PRIMARY KEY, title TEXT, status TEXT DEFAULT 'draft', author_id INTEGER DEFAULT 1, post_meta_json TEXT)");
        $this->sqlite->exec('CREATE TABLE cms_settings (option_name TEXT, option_value TEXT, autoload INTEGER)');
        $this->sqlite->exec('CREATE TABLE cms_audit_log (id INTEGER PRIMARY KEY, user_id INTEGER, category TEXT, action TEXT, entity_type TEXT, entity_id INTEGER, description TEXT, ip_address TEXT, user_agent TEXT, metadata TEXT, severity TEXT, created_at TEXT)');
    }

    public function prepare(string $sql): \PDOStatement|false
    {
        // Der SEO-Dienst legt seine Tabelle beim ersten Zugriff in MySQL-Syntax an; SQLite genügen die Spaltennamen.
        if (preg_match('/^\s*CREATE TABLE IF NOT EXISTS (\w+) \((.+)\) ENGINE=/s', $sql, $table) === 1) {
            preg_match_all('/^\s*(?!INDEX|KEY|UNIQUE|PRIMARY)(\w+) /m', $table[2], $columns);
            $sql = "CREATE TABLE IF NOT EXISTS {$table[1]} (" . implode(', ', array_map(static fn (string $column): string => $column === 'id' ? 'id INTEGER PRIMARY KEY' : $column, $columns[1])) . ')';
        }

        return $this->sqlite->prepare(str_replace('NOW()', "datetime('now')", $sql));
    }

    /** SQLite kennt kein information_schema; Versionen fragen seit Schema v31 nach der Spalte `source`. */
    public function columnExists(string $table, string $column): bool
    {
        return in_array($column, $this->sqlite->query("SELECT name FROM pragma_table_info('{$table}')")->fetchAll(PDO::FETCH_COLUMN), true);
    }

    public function execute(string $sql, array $params = []): \PDOStatement
    {
        // Inhaltsaustausch fragt die Spalten per MySQL-Syntax ab.
        if (preg_match("/^SHOW COLUMNS FROM (\\w+)(?: LIKE '(\\w+)')?$/", $sql, $match) === 1) {
            return $this->sqlite->query("SELECT name AS Field FROM pragma_table_info('{$match[1]}')" . (isset($match[2]) ? " WHERE name = '{$match[2]}'" : ''));
        }
        $stmt = $this->prepare($sql);
        $stmt->execute(array_values($params));

        return $stmt;
    }
}

$db = new SponsoredTestDatabase();
(new ReflectionProperty(\CMS\Database::class, 'instance'))->setValue(null, $db);

function sponsoredSetOption(string $name, ?string $value): void
{
    $store = \CMS\Services\OptionStore::getInstance();
    $reflection = new ReflectionObject($store);
    $values = $reflection->getProperty('values');
    $current = $values->getValue($store);
    $current[$name] = $value;
    $values->setValue($store, $current);
    $reflection->getProperty('autoloaded')->setValue($store, true);
    $reflection->getProperty('complete')->setValue($store, true);
}

function sponsoredJson(array $extra = [], array $template = []): string
{
    return (string) json_encode($template + ['_cms' => ['sponsored' => ['v' => 1, 'enabled' => true] + $extra]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function sponsoredAuditRows(SponsoredTestDatabase $db): array
{
    return $db->sqlite->query("SELECT * FROM cms_audit_log WHERE action = 'post.sponsored_changed' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
}

sponsoredSetOption(SponsoredLinkPolicy::SETTING_ADD_NOFOLLOW, null);
sponsoredSetOption(SponsoredLinkPolicy::SETTING_LINK_MARKER, null);

// ───────────────────────────── S-03: Rechte und Audit ─────────────────────────────

T::run('S-03/D435-14: Entfernen bei veröffentlichten Beiträgen nur mit Veröffentlichungsrecht', static function () use ($db): void {
    $db->sqlite->exec('DELETE FROM cms_posts');
    $stmt = $db->sqlite->prepare('INSERT INTO cms_posts (id, title, status, author_id, post_meta_json) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([20, 'Live', 'published', 7, sponsoredJson(['label' => 'werbung', 'sponsor_name' => 'Firma', 'set_by' => 3, 'set_at' => '2026-01-01T00:00:00+00:00'], ['subtitle' => 'x'])]);
    $stmt->execute([21, 'Entwurf', 'draft', 7, sponsoredJson(['label' => 'werbung'])]);
    $off = ['sponsored_present' => '1'];
    $payload = ['post_meta_json' => '{"subtitle":"x"}'];

    SponsoredContentHooks::setCapabilityResolver(static fn (string $capability): bool => false);
    $kept = SponsoredContentHooks::filterSavePayload($payload, $off, 20, 7);
    T::same('werbung', json_decode((string) $kept['post_meta_json'], true)['_cms']['sponsored']['label'] ?? null, 'ohne Recht: Kennzeichnung bleibt (Autor ohne posts.publish)');
    T::same(true, SponsoredContentHooks::lastDecision()['denied'] ?? null, 'Entscheidung „abgelehnt“ abrufbar');
    T::same(null, SponsoredContentHooks::consumeNotice(99), 'Meldung nur für den betroffenen Beitrag');
    $notice = SponsoredContentHooks::consumeNotice(20);
    T::check(is_string($notice) && str_contains($notice, 'Anzeige'), 'Meldung für die Oberfläche', (string) $notice);
    T::same(null, SponsoredContentHooks::consumeNotice(20), 'Meldung wird nur einmal abgeholt');

    $draft = SponsoredContentHooks::filterSavePayload($payload, $off, 21, 7);
    T::same('{"subtitle":"x"}', $draft['post_meta_json'], 'Entwurf: Autor darf die Kennzeichnung entfernen');

    SponsoredContentHooks::setCapabilityResolver(static fn (string $capability): bool => $capability === 'posts.publish');
    $removed = SponsoredContentHooks::filterSavePayload($payload, $off, 20, 9);
    T::same('{"subtitle":"x"}', $removed['post_meta_json'], 'mit posts.publish: Entfernen erlaubt');
    T::same(false, SponsoredContentHooks::lastDecision()['denied'] ?? null, 'nicht abgelehnt');
    T::same(false, SponsoredContentHooks::mayRemove(0, 7), 'ohne Konto nie');

    SponsoredContentHooks::setCapabilityResolver(static fn (string $capability): bool => false);
    $set = SponsoredContentHooks::filterSavePayload($payload, ['sponsored_present' => '1', 'sponsored_enabled' => '1', 'sponsored_label' => 'gesponsert'], 20, 7);
    T::same('gesponsert', json_decode((string) $set['post_meta_json'], true)['_cms']['sponsored']['label'] ?? null, 'Setzen und Ändern braucht kein Zusatzrecht (Bearbeitungsrecht genügt)');
    SponsoredContentHooks::setCapabilityResolver(null);
});

T::run('S-03: Audit-Eintrag post.sponsored_changed nach erfolgreichem Speichern', static function () use ($db): void {
    $db->sqlite->exec('DELETE FROM cms_posts');
    $db->sqlite->exec('DELETE FROM cms_audit_log');
    $db->sqlite->prepare('INSERT INTO cms_posts (id, title, status, author_id, post_meta_json) VALUES (?, ?, ?, ?, ?)')
        ->execute([30, 'Audit', 'published', 4, null]);
    SponsoredContentHooks::setCapabilityResolver(static fn (string $capability): bool => true);

    $payload = SponsoredContentHooks::filterSavePayload(['post_meta_json' => null], ['sponsored_present' => '1', 'sponsored_enabled' => '1', 'sponsor_name' => 'Neu AG'], 30, 4);
    T::same([], sponsoredAuditRows($db), 'vor dem Speichern noch kein Eintrag');
    SponsoredContentHooks::auditAfterSave(31, $payload);
    T::same([], sponsoredAuditRows($db), 'anderer Beitrag: kein Eintrag');
    SponsoredContentHooks::auditAfterSave(30, $payload);
    $rows = sponsoredAuditRows($db);
    T::same(1, count($rows), 'ein Eintrag');
    $meta = json_decode((string) ($rows[0]['metadata'] ?? ''), true);
    T::same(['content', 'post', 30, 'info', 'enabled', 'Neu AG'], [$rows[0]['category'] ?? null, $rows[0]['entity_type'] ?? null, (int) ($rows[0]['entity_id'] ?? 0), $rows[0]['severity'] ?? null, $meta['change'] ?? null, $meta['new']['sponsor_name'] ?? null], 'Kategorie, Typ, ID, Schwere, Änderung, neue Angaben');
    SponsoredContentHooks::auditAfterSave(30, $payload);
    T::same(1, count(sponsoredAuditRows($db)), 'nur einmal je Speichervorgang');

    $db->sqlite->exec("UPDATE cms_posts SET post_meta_json = " . $db->sqlite->quote((string) $payload['post_meta_json']) . ' WHERE id = 30');
    $same = SponsoredContentHooks::filterSavePayload(['post_meta_json' => null], ['sponsored_present' => '1', 'sponsored_enabled' => '1', 'sponsor_name' => 'Neu AG'], 30, 4);
    SponsoredContentHooks::auditAfterSave(30, $same);
    T::same(1, count(sponsoredAuditRows($db)), 'unveränderte Angaben: kein weiterer Eintrag');

    $removed = SponsoredContentHooks::filterSavePayload(['post_meta_json' => null], ['sponsored_present' => '1'], 30, 4);
    SponsoredContentHooks::auditAfterSave(30, ['status' => 'draft']);
    T::same(1, count(sponsoredAuditRows($db)), 'Sammelaktion ohne post_meta_json: kein Eintrag');
    SponsoredContentHooks::filterSavePayload(['post_meta_json' => null], ['sponsored_present' => '1'], 30, 4);
    SponsoredContentHooks::auditAfterSave(30, $removed);
    $rows = sponsoredAuditRows($db);
    T::same(['warning', 'removed'], [$rows[1]['severity'] ?? null, json_decode((string) ($rows[1]['metadata'] ?? ''), true)['change'] ?? null], 'Entfernen mit Schwere warning');
    SponsoredContentHooks::setCapabilityResolver(null);

    $source = (string) file_get_contents(ABSPATH . 'core/Services/FeatureHooks/SponsoredContentHooks.php');
    T::check(str_contains($source, "Hooks::addAction('cms_after_post_save', [self::class, 'auditAfterSave']"), 'Audit hängt an cms_after_post_save');
});

// ───────────────────────────── S-02: Admin-Oberfläche ─────────────────────────────

T::run('S-02: Bedienelemente im Editor, Liste und Speichern', static function (): void {
    $edit = (string) file_get_contents(ABSPATH . 'admin/views/posts/edit.php');
    foreach (['id="postSponsoredGroup"', 'id="sponsoredEnabled"', 'id="sponsoredLabel"', 'id="sponsorName"', 'type="url" class="form-control" id="sponsorUrl"', 'id="sponsoredDisclosure"', 'data-sponsored-warning', 'id="postSponsoredLinkHint"', 'data-sponsored-jump'] as $needle) {
        T::check(str_contains($edit, $needle), 'Editor: ' . $needle);
    }
    foreach (['FIELD_PRESENT', 'FIELD_ENABLED', 'FIELD_LABEL', 'FIELD_SPONSOR_NAME', 'FIELD_SPONSOR_URL', 'FIELD_DISCLOSURE', 'MAX_SPONSOR_NAME', 'MAX_SPONSOR_URL', 'MAX_DISCLOSURE'] as $constant) {
        T::check(str_contains($edit, 'SponsoredContentService::' . $constant), 'Feldnamen und Längen aus dem Dienst: ' . $constant);
    }
    T::check(strpos($edit, 'id="postSponsoredGroup"') > strpos($edit, 'id="postPanelPublication"'), 'Gruppe im Bereich „Veröffentlichung“ beim Aktualisierungsdatum');

    $js = (string) file_get_contents(ABSPATH . 'assets/js/post-editor/sponsored.js');
    T::check(str_contains($js, 'export function initSponsored'), 'sponsored.js exportiert initSponsored');
    T::check(str_contains($js, 'a[rel~="sponsored" i]') && str_contains($js, 'MutationObserver'), 'Hinweis folgt dem Editorinhalt');
    T::check(!str_contains($js, 'innerHTML'), 'sponsored.js setzt kein innerHTML (Trusted Types)');
    // Integration 4.3.5: Linkbeziehung von Button (Kontrollkästchen) und Link-Karte (`data-cms-block-rel`) zählt wie ein Inline-Link.
    T::check(str_contains($js, 'input[data-block-rel="sponsored"]:checked') && str_contains($js, '[data-cms-block-rel~="sponsored"]'), 'Hinweis erkennt sponsored an Button und Link-Karte');
    T::check(str_contains($js, "'data-cms-block-rel'") && str_contains($js, "addEventListener('change', scheduleLinkHint)"), 'Hinweis folgt Kontrollkästchen und Block-Menü');
    $editorInit = (string) file_get_contents(ABSPATH . 'assets/js/editor-init.js');
    T::check(str_contains($editorInit, "setAttribute('data-cms-block-rel'") && str_contains($editorInit, 'self.syncCmsRelAttribute();'), 'Link-Karte spiegelt data.rel als data-cms-block-rel');
    $editor = (string) file_get_contents(ABSPATH . 'assets/js/post-editor/editor.js');
    T::check(str_contains($editor, "from 'cms-editor/sponsored.js'") && str_contains($editor, 'initSponsored(form'), 'editor.js bindet das Modul ein');

    $list = (string) file_get_contents(ABSPATH . 'admin/views/posts/list.php');
    T::check(str_contains($list, 'id="sponsoredFilter"') && str_contains($list, "posts.sponsored.list_badge"), 'Liste: Filter und Badge');
    $module = (string) file_get_contents(ABSPATH . 'admin/modules/posts/PostsModule.php');
    T::check(str_contains($module, "'sponsoredFilter'") && str_contains($module, 'is_sponsored'), 'Listendaten: Filter und Merkmal');
    T::check(str_contains($module, 'SponsoredContentService::getInstance()->normalizeInput($post)') && str_contains($module, 'appendSponsoredNotice('), 'Speichern: URL-Fehler und Meldung');
});

T::run('S-04: Mitglieder-Entwurf und Vorlagenfelder können _cms nicht setzen', static function (): void {
    $reflection = new ReflectionClass(\PostsModule::class);
    $module = $reflection->newInstanceWithoutConstructor();
    $sanitize = $reflection->getMethod('sanitizeTemplateFieldKey');
    T::same('', $sanitize->invoke($module, '_cms'), 'Vorlagenfeld _cms abgewiesen');
    T::same('', $sanitize->invoke($module, '_x'), 'Vorlagenfelder mit _ am Anfang abgewiesen');
    T::same('subtitle', $sanitize->invoke($module, 'subtitle'), 'normale Felder bleiben');

    $source = (string) file_get_contents(ABSPATH . 'admin/modules/posts/PostsModule.php');
    $start = strpos($source, 'function saveMemberDraft(');
    $body = $start !== false ? substr($source, $start, 4000) : '';
    T::check(str_contains($body, 'SponsoredContentService::FIELD_PRESENT') && str_contains($body, 'SponsoredContentService::FIELD_ENABLED'), 'Mitglieder-Entwurf entfernt die Formularfelder');
    // Den Bestand liest saveMemberDraft() seit 4.5.0 über rowFields(), die Vorlagenfelder dort über templateValues().
    T::check(str_contains($body, '$this->rowFields(') && str_contains($source, "'post_meta' => ContentFormFields::templateValues("), 'Mitglieder-Entwurf liest Vorlagenfelder über templateValues()');
    T::same(['subtitle' => 'x', 'liste' => "a\nb"], \CMS\Services\Content\ContentFormFields::templateValues('{"_cms":{"sponsored":{"enabled":true}},"subtitle":"x","liste":["a","b"]}'), 'Mitglieder-Entwurf verwirft _cms aus dem Bestand');
});

T::run('S-04/S-12: Inhaltsaustausch normalisiert _cms und trägt content_updated_at', static function (): void {
    $columns = (new ReflectionClassConstant(ContentRowExchangeProvider::class, 'COLUMNS'))->getValue();
    T::check(in_array('content_updated_at', $columns['post'] ?? [], true) && in_array('content_updated_at', $columns['page'] ?? [], true), 'content_updated_at in Beiträgen und Seiten');

    $provider = new ContentRowExchangeProvider('post');
    $metaJson = new ReflectionMethod($provider, 'metaJson');
    $context = new ImportContext(ImportContext::STRATEGY_SKIP, 12);
    $import = sponsoredJson(['label' => 'werbung', 'sponsor_name' => 'Import <b>AG</b>', 'sponsor_url' => 'javascript:alert(1)', 'set_by' => 999, 'set_at' => '2025-05-05T05:05:05+00:00', 'evil' => 'x'], ['subtitle' => 'S']) ;
    $decoded = json_decode((string) $metaJson->invoke($provider, $import, $context), true);
    $value = $decoded['_cms']['sponsored'] ?? [];
    T::same('S', $decoded['subtitle'] ?? null, 'Vorlagenfelder bleiben');
    T::same(['werbung', '', 12, '2025-05-05T05:05:05+00:00'], [$value['label'] ?? null, $value['sponsor_url'] ?? null, $value['set_by'] ?? null, $value['set_at'] ?? null], 'Label übernommen, URL verworfen, set_by = importierendes Konto, set_at bleibt');
    T::check(!isset($value['evil']) && !str_contains((string) ($value['sponsor_name'] ?? ''), '<'), 'unbekannte Schlüssel und HTML fallen weg');
    T::same('{"subtitle":"S"}', $metaJson->invoke($provider, '{"subtitle":"S","_cms":{"sponsored":"kaputt","other":1}}', $context), 'ungültiger _cms-Block fällt ganz weg');
    T::same(null, $metaJson->invoke($provider, '{kaputt', $context), 'ungültiges JSON → null');
    T::same('{"a":1}', $metaJson->invoke($provider, '{"a":1}', $context), 'ohne _cms unverändert');
    $page = new ContentRowExchangeProvider('page');
    T::same('{"a":1}', (new ReflectionMethod($page, 'metaJson'))->invoke($page, '{"a":1,"_cms":{"sponsored":{"enabled":true}}}', $context), 'Seiten: _cms wird nicht übernommen');
});

T::run('S-03/S-04: Import mit Überschreiben entfernt die Kennzeichnung nur mit Recht und protokolliert Änderungen', static function () use ($db): void {
    SponsoredContentHooks::setCapabilityResolver(static fn (string $capability): bool => false);
    $db->sqlite->exec('DROP TABLE IF EXISTS cms_posts');
    $db->sqlite->exec("CREATE TABLE cms_posts (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, slug_en TEXT, status TEXT DEFAULT 'draft', author_id INTEGER DEFAULT 1, post_meta_json TEXT, created_at TEXT, updated_at TEXT)");
    // Seit 4.4.6 sichert das Überschreiben den bisherigen Stand als Revision; dafür die übrigen Spalten und Tabellen.
    $columns = 'title_en, content, content_en, excerpt, excerpt_en, category_id, featured_image, tags, meta_title, meta_description, author_display_name, author_display_url, published_at, content_updated_at, custom_fields_json';
    foreach (explode(', ', $columns) as $column) {
        $db->sqlite->exec("ALTER TABLE cms_posts ADD COLUMN {$column} TEXT");
    }
    $db->sqlite->exec("CREATE TABLE IF NOT EXISTS cms_post_revisions (id INTEGER PRIMARY KEY, post_id, revision_type, title, slug, slug_en, status, category_name, author_id, created_by, fingerprint, source TEXT, created_at, {$columns})");
    $db->sqlite->exec('CREATE TABLE IF NOT EXISTS cms_post_categories (id INTEGER PRIMARY KEY, name TEXT, slug TEXT)');
    $db->sqlite->exec('CREATE TABLE IF NOT EXISTS cms_post_tags (id INTEGER PRIMARY KEY, name TEXT, slug TEXT)');
    $db->sqlite->exec('CREATE TABLE IF NOT EXISTS cms_post_category_rel (post_id INTEGER, category_id INTEGER)');
    $db->sqlite->exec('CREATE TABLE IF NOT EXISTS cms_post_tag_rel (post_id INTEGER, tag_id INTEGER)');
    $db->sqlite->exec('DELETE FROM cms_audit_log');
    (new ReflectionProperty(\CMS\Database::class, 'pdo'))->setValue($db, $db->sqlite);
    $live = sponsoredJson(['label' => 'werbung', 'sponsor_name' => 'Firma', 'set_by' => 3, 'set_at' => '2026-01-01T00:00:00+00:00'], ['subtitle' => 'alt']);
    $insert = $db->sqlite->prepare('INSERT INTO cms_posts (id, title, slug, status, author_id, post_meta_json) VALUES (?, ?, ?, ?, ?, ?)');
    $insert->execute([40, 'Live', 'live-anzeige', 'published', 7, $live]);
    $insert->execute([41, 'Ohne Meta', 'ohne-meta', 'published', 7, $live]);
    $insert->execute([42, 'Gleich', 'gleich', 'published', 7, $live]);
    $insert->execute([43, 'Normal', 'normal', 'published', 7, '{"subtitle":"n"}']);
    $stored = static fn (int $id): ?array => json_decode((string) $db->sqlite->query('SELECT post_meta_json FROM cms_posts WHERE id = ' . $id)->fetchColumn(), true);
    $provider = new ContentRowExchangeProvider('post');
    $context = new ImportContext(ImportContext::STRATEGY_OVERWRITE, 12);

    // Älterer Export ohne _cms: Vorlagenfelder aus dem Import, Kennzeichnung des Bestands bleibt samt set_by/set_at.
    $result = $provider->import(['id' => 900, 'title' => 'Live', 'slug' => 'live-anzeige', 'status' => 'published', 'post_meta_json' => '{"subtitle":"importiert"}'], $context);
    T::same([\CMS\Services\ContentTypes\ImportResult::UPDATED, 40], [$result->status, $result->newId], 'Überschreiben trifft den vorhandenen Beitrag');
    $meta = $stored(40);
    T::same('importiert', $meta['subtitle'] ?? null, 'Vorlagenfelder kommen aus dem Import');
    T::same(['werbung', 'Firma', 3, '2026-01-01T00:00:00+00:00'], [$meta['_cms']['sponsored']['label'] ?? null, $meta['_cms']['sponsored']['sponsor_name'] ?? null, $meta['_cms']['sponsored']['set_by'] ?? null, $meta['_cms']['sponsored']['set_at'] ?? null], 'Kennzeichnung „Anzeige“ bleibt beim Import ohne _cms erhalten');
    T::same([], sponsoredAuditRows($db), 'keine Änderung → kein Audit-Eintrag');

    // Ungültiges Meta-JSON im Import: Kennzeichnung bleibt trotzdem.
    $provider->import(['id' => 901, 'title' => 'Ohne Meta', 'slug' => 'ohne-meta', 'status' => 'published', 'post_meta_json' => '{kaputt'], $context);
    T::same('werbung', $stored(41)['_cms']['sponsored']['label'] ?? null, 'ungültiges Meta-JSON im Import entfernt die Kennzeichnung nicht');

    // Gleiche sichtbare Angaben: Bestand behält set_by/set_at, kein Eintrag.
    $provider->import(['id' => 902, 'title' => 'Gleich', 'slug' => 'gleich', 'status' => 'published', 'post_meta_json' => sponsoredJson(['label' => 'werbung', 'sponsor_name' => 'Firma', 'set_by' => 999, 'set_at' => '2025-05-05T05:05:05+00:00'])], $context);
    T::same([3, '2026-01-01T00:00:00+00:00'], [$stored(42)['_cms']['sponsored']['set_by'] ?? null, $stored(42)['_cms']['sponsored']['set_at'] ?? null], 'unveränderte Kennzeichnung: set_by/set_at des Bestands');
    T::same([], sponsoredAuditRows($db), 'unveränderte Kennzeichnung: kein Audit-Eintrag');

    // Geänderte Angaben: übernommen, Eintrag „changed“ mit Quelle import.
    $provider->import(['id' => 903, 'title' => 'Live', 'slug' => 'live-anzeige', 'status' => 'published', 'post_meta_json' => sponsoredJson(['label' => 'gesponsert', 'sponsor_name' => 'Neu AG'])], $context);
    T::same(['gesponsert', 12], [$stored(40)['_cms']['sponsored']['label'] ?? null, $stored(40)['_cms']['sponsored']['set_by'] ?? null], 'geänderte Kennzeichnung übernommen, set_by = importierendes Konto');
    $rows = sponsoredAuditRows($db);
    $metaRow = json_decode((string) ($rows[0]['metadata'] ?? ''), true);
    T::same([1, 40, 'changed', 'import', 'werbung', 'gesponsert', 12], [count($rows), (int) ($rows[0]['entity_id'] ?? 0), $metaRow['change'] ?? null, $metaRow['source'] ?? null, $metaRow['old']['label'] ?? null, $metaRow['new']['label'] ?? null, $metaRow['user_id'] ?? null], 'Audit post.sponsored_changed: changed, source=import, alt/neu');

    // Neu gekennzeichnet per Import: Eintrag „enabled“.
    $provider->import(['id' => 904, 'title' => 'Normal', 'slug' => 'normal', 'status' => 'published', 'post_meta_json' => sponsoredJson(['label' => 'anzeige'], ['subtitle' => 'n'])], $context);
    $rows = sponsoredAuditRows($db);
    T::same([2, 43, 'enabled', 'import'], [count($rows), (int) ($rows[1]['entity_id'] ?? 0), json_decode((string) ($rows[1]['metadata'] ?? ''), true)['change'] ?? null, json_decode((string) ($rows[1]['metadata'] ?? ''), true)['source'] ?? null], 'Kennzeichnung per Import gesetzt: Audit „enabled“');

    // Neuer Beitrag mit Kennzeichnung: ebenfalls protokolliert; Datensatz ohne post_meta_json lässt die Spalte unberührt.
    $created = $provider->import(['id' => 905, 'title' => 'Neu', 'slug' => 'neu-anzeige', 'status' => 'draft', 'post_meta_json' => sponsoredJson(['label' => 'werbung'])], $context);
    $rows = sponsoredAuditRows($db);
    T::same([\CMS\Services\ContentTypes\ImportResult::CREATED, 3, (int) $created->newId], [$created->status, count($rows), (int) ($rows[2]['entity_id'] ?? 0)], 'neuer gekennzeichneter Beitrag: Audit „enabled“ mit neuer ID');
    $provider->import(['id' => 906, 'title' => 'Live', 'slug' => 'live-anzeige', 'status' => 'published'], $context);
    T::same('gesponsert', $stored(40)['_cms']['sponsored']['label'] ?? null, 'Datensatz ohne post_meta_json: Kennzeichnung unverändert');
    T::same(3, count(sponsoredAuditRows($db)), 'Datensatz ohne post_meta_json: kein Eintrag');

    // Entfernen per Import (Entscheidung 27.12.2026): wie im Editor nur mit Veröffentlichungsrecht bei veröffentlichten Beiträgen.
    $provider->import(['id' => 907, 'title' => 'Live', 'slug' => 'live-anzeige', 'status' => 'published', 'post_meta_json' => '{"subtitle":"ohne"}'], $context);
    T::same('gesponsert', $stored(40)['_cms']['sponsored']['label'] ?? null, 'ohne Veröffentlichungsrecht: Kennzeichnung bleibt');
    T::same(3, count(sponsoredAuditRows($db)), 'ohne Veröffentlichungsrecht: kein Eintrag');
    SponsoredContentHooks::setCapabilityResolver(static fn (string $capability): bool => $capability === 'posts.publish');
    $provider->import(['id' => 908, 'title' => 'Ohne Meta', 'slug' => 'ohne-meta', 'status' => 'published', 'post_meta_json' => '{kaputt'], $context);
    T::same('werbung', $stored(41)['_cms']['sponsored']['label'] ?? null, 'mit Recht, aber ungültiges Meta-JSON: Kennzeichnung bleibt');
    $provider->import(['id' => 909, 'title' => 'Live', 'slug' => 'live-anzeige', 'status' => 'published', 'post_meta_json' => '{"subtitle":"ohne"}'], $context);
    $meta = $stored(40);
    T::same([null, 'ohne'], [$meta['_cms']['sponsored'] ?? null, $meta['subtitle'] ?? null], 'mit Veröffentlichungsrecht: Import ohne Kennzeichnung entfernt sie');
    $rows = sponsoredAuditRows($db);
    $metaRow = json_decode((string) ($rows[3]['metadata'] ?? ''), true);
    T::same([4, 40, 'removed', 'import', 12], [count($rows), (int) ($rows[3]['entity_id'] ?? 0), $metaRow['change'] ?? null, $metaRow['source'] ?? null, $metaRow['user_id'] ?? null], 'Entfernen per Import: Audit „removed“, source=import');
    T::same(null, \CMS\Services\Content\SponsoredContentService::getInstance()->forContent('post', 40), 'Entfernen per Import: Cache geleert, keine Kennzeichnung mehr');
    SponsoredContentHooks::setCapabilityResolver(static fn (string $capability): bool => false);
    $db->sqlite->exec("UPDATE cms_posts SET status = 'draft' WHERE id = 42");
    $provider->import(['id' => 910, 'title' => 'Gleich', 'slug' => 'gleich', 'status' => 'draft', 'post_meta_json' => '{"subtitle":"entwurf"}'], $context);
    T::same(null, $stored(42)['_cms']['sponsored'] ?? null, 'Entwurf: Import ohne Kennzeichnung entfernt sie wie im Editor auch ohne Veröffentlichungsrecht');
    T::same(5, count(sponsoredAuditRows($db)), 'Entwurf: Entfernen protokolliert');
    SponsoredContentHooks::setCapabilityResolver(null);

    $db->sqlite->exec('DROP TABLE cms_posts');
    $db->sqlite->exec("CREATE TABLE cms_posts (id INTEGER PRIMARY KEY, title TEXT, status TEXT DEFAULT 'draft', author_id INTEGER DEFAULT 1, post_meta_json TEXT)");
    $db->sqlite->exec('DELETE FROM cms_audit_log');
});

// ───────────────────────────── D435-18: sichtbarer Werbehinweis ─────────────────────────────

T::run('D435-18: Werbehinweis hinter Werbelinks (Einstellung, Standard aus)', static function (): void {
    $html = '<p>Text <a href="https://shop.example/x" rel="sponsored noopener">Shop</a> und <a href="https://ext.example/">Ext</a>.</p>';
    $plain = LinkContext::fromRow('post', ['id' => 1, 'post_meta_json' => null]);
    $sponsored = LinkContext::fromRow('post', ['id' => 2, 'post_meta_json' => sponsoredJson()]);

    sponsoredSetOption(SponsoredLinkPolicy::SETTING_LINK_MARKER, null);
    T::same($html, SponsoredLinkPolicy::markSponsoredLinks($html, $plain, 'de'), 'ohne Einstellung byte-gleich');
    sponsoredSetOption(SponsoredLinkPolicy::SETTING_LINK_MARKER, '1');
    $marked = SponsoredLinkPolicy::markSponsoredLinks($html, $plain, 'de');
    T::check(str_contains($marked, '<a href="https://shop.example/x" rel="sponsored noopener">Shop</a> <span class="cms-ad-marker">(Werbung)</span>'), 'Hinweis hinter dem Werbelink', $marked);
    T::same(1, substr_count($marked, 'cms-ad-marker'), 'normaler externer Link ohne Hinweis');
    T::same($marked, SponsoredLinkPolicy::markSponsoredLinks($marked, $plain, 'de'), 'idempotent');
    T::check(str_contains(SponsoredLinkPolicy::markSponsoredLinks($html, $plain, 'en'), '(Advertising)'), 'englischer Hinweis');
    T::same($html, SponsoredLinkPolicy::markSponsoredLinks($html, $sponsored, 'de'), 'gekennzeichneter Beitrag: kein zusätzlicher Hinweis');
    $noSponsored = '<p><a href="https://ext.example/" rel="nofollow">x</a></p>';
    T::same($noSponsored, SponsoredLinkPolicy::markSponsoredLinks($noSponsored, $plain, 'de'), 'ohne Werbelink byte-gleich');
    T::check(str_contains(SponsoredLinkPolicy::markSponsoredLinks('<p><a href="/x" rel="SPONSORED">a</a></p>', $plain, 'de'), '<span class="cms-ad-marker">(Werbung)</span>'), 'rel ohne Rücksicht auf Groß-/Kleinschreibung, Hinweis als Text');
    sponsoredSetOption(SponsoredLinkPolicy::SETTING_LINK_MARKER, null);

    $router = (string) file_get_contents(ABSPATH . 'core/Router.php');
    T::check(str_contains($router, 'SponsoredLinkPolicy::markSponsoredLinks('), 'Router setzt den Hinweis beim Ausgeben');
    $seo = (new ReflectionClassConstant(\SeoSuiteModule::class, 'TECHNICAL_DEFAULTS'))->getValue();
    T::same('0', $seo['seo_sponsored_link_marker'] ?? null, 'Einstellung Standard aus');
    T::check(str_contains((string) file_get_contents(ABSPATH . 'admin/views/seo/technical.php'), 'name="sponsored_link_marker"'), 'Schalter unter SEO → Technisch');
    T::check(str_contains((string) file_get_contents(ABSPATH . 'themes/cms-default/style.css'), '.cms-ad-marker'), 'Theme gestaltet den Hinweis');
});

T::run('Editor-Hinweis: Werbelink im Inhalt ohne Kennzeichnung', static function (): void {
    $service = PostPublishChecklistService::getInstance();
    $withRel = json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'a <a href="https://x.example" rel="nofollow sponsored">x</a>']]]]);
    $button = json_encode(['blocks' => [['type' => 'button', 'data' => ['url' => 'https://x.example', 'rel' => 'Sponsored']]]]);
    $plain = json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'gesponsert von <a href="https://x.example" rel="nofollow">x</a> sponsored']]]]);
    T::same(true, $service->containsSponsoredLinks($withRel), 'Inline-Link mit sponsored');
    T::same(true, $service->containsSponsoredLinks('', $button), 'Block-Feld rel (englischer Inhalt)');
    T::same(false, $service->containsSponsoredLinks($plain), 'das Wort im Text zählt nicht');
    T::same(false, $service->containsSponsoredLinks('', null, '{kaputt'), 'leer/ungültig');
});

// ───────────────────────────── S-07 … S-11: Ausgabe ─────────────────────────────

T::run('S-07: Badge an allen Stellen des Update-Badges und in der Einzelansicht (cms-default)', static function (): void {
    $theme = ABSPATH . 'themes/cms-default/';
    $places = [
        'partials/blog-list-cards.php' => 1,
        'partials/blog-grid-cards.php' => 1,
        'partials/home-landing.php' => 1,
        'home.php' => 4,
    ];
    $total = 0;
    foreach ($places as $file => $expected) {
        $source = (string) file_get_contents($theme . $file);
        $updates = substr_count($source, 'meridian_post_update_badge(');
        $pairs = preg_match_all('/meridian_post_sponsored_badge\((\$[a-zA-Z]+)\), meridian_post_update_badge\(\1\)/', $source);
        T::same($expected, $pairs, $file . ': Badge vor jedem Update-Badge');
        T::same($updates, $pairs, $file . ': keine Stelle ausgelassen');
        $total += $pairs;
    }
    T::same(7, $total, 'sieben Stellen wie beim Update-Badge');

    $single = (string) file_get_contents($theme . 'blog-single.php');
    T::check(str_contains($single, "meridian_post_sponsored_badge(\$post, 'single')"), 'Einzelansicht: Badge über dem Titel');
    T::check(preg_match("/meridian_post_sponsored_badge\(\\\$post, 'notice'\).{0,40}<div class=\"post-body/s", $single) === 1, 'Einzelansicht: Hinweiskasten vor dem Inhalt');
    T::check(str_contains((string) file_get_contents($theme . 'partials/sidebar.php'), "meridian_post_sponsored_badge("), 'Seitenleiste: Badge bei neuen Beiträgen');

    $functions = (string) file_get_contents($theme . 'functions.php');
    T::check(str_contains($functions, 'function meridian_post_sponsored_badge(') && str_contains($functions, 'cms_post_sponsored_badge('), 'Theme nutzt den Kernhelfer');
    T::check(str_contains($functions, 'meridian-sponsored-badge') && str_contains($functions, 'function meridian_post_sponsored_class('), 'eigene Klassen für Badge und Teaser');
    $css = (string) file_get_contents($theme . 'style.css');
    foreach (['.meridian-sponsored-badge {', '.meridian-sponsored-notice {', '.meridian-sponsored-teaser {'] as $rule) {
        T::check(str_contains($css, $rule), 'style.css: ' . $rule);
    }
    T::check(preg_match('/\.meridian-sponsored-badge \{[^}]*background: #9a3412; color: #fff;[^}]*font-size: \.72rem;/', $css) === 1, 'Badge: eigene, kontrastreiche Gestaltung (≥ 0,7 rem)');
});

T::run('S-08/S-09/S-11: JSON-LD, RSS, News-Sitemap, API', static function (): void {
    $schema = (string) file_get_contents(ABSPATH . 'core/Services/SEO/SeoSchemaRenderer.php');
    T::check(str_contains($schema, "\$props['sponsor'] = \$sponsor;") && str_contains($schema, "type: 'Organization'"), 'JSON-LD: sponsor als Organization');
    $feed = (string) file_get_contents(ABSPATH . 'core/Services/FeedService.php');
    T::check(str_contains($feed, "\$title = \$sponsoredLabel . ': ' . \$title;"), 'RSS: Label als Titelpräfix');
    T::check(str_contains($feed, "'    <category>' . \$this->escapeXml(\$sponsoredLabel)"), 'RSS: Label als <category>');
    $sitemap = (string) file_get_contents(ABSPATH . 'core/Services/SEO/SeoSitemapService.php');
    T::check(str_contains($sitemap, "getSetting('sitemap_news_exclude_sponsored', '1')"), 'news.xml: Ausschluss per Einstellung (Standard an)');
    $defaults = (new ReflectionClassConstant(\SeoSuiteModule::class, 'SITEMAP_EXTRA_DEFAULTS'))->getValue();
    T::same('1', $defaults['seo_sitemap_news_exclude_sponsored'] ?? null, 'Einstellung Standard an');
    T::check(str_contains((string) file_get_contents(ABSPATH . 'admin/views/seo/sitemap.php'), 'name="news_exclude_sponsored"'), 'Schalter unter SEO → Sitemap');
    $api = (string) file_get_contents(ABSPATH . 'core/Routing/ApiRouter.php');
    T::check(str_contains($api, '$row->sponsored = $sponsorship !== null;') && str_contains($api, '$row->sponsored_label') && str_contains($api, 'unset($row->post_meta_json);'), 'API: sponsored und sponsored_label, Meta-JSON bleibt intern');
});

T::run('Sprachschlüssel DE/EN', static function (): void {
    $keys = ['posts.sponsored.legend', 'posts.sponsored.enabled', 'posts.sponsored.label', 'posts.sponsored.label_anzeige', 'posts.sponsored.label_werbung', 'posts.sponsored.label_gesponsert', 'posts.sponsored.label_warning', 'posts.sponsored.sponsor_name', 'posts.sponsored.sponsor_url', 'posts.sponsored.disclosure', 'posts.sponsored.revision_hint', 'posts.sponsored.legal_hint', 'posts.sponsored.removal_denied', 'posts.sponsored.list_badge', 'posts.sponsored.list_filter', 'posts.sponsored.link_hint', 'posts.sponsored.link_hint_action', 'theme.post.sponsored.link_marker'];
    foreach (['de', 'en'] as $locale) {
        $text = (string) file_get_contents(ABSPATH . 'lang/' . $locale . '.yaml');
        foreach ($keys as $key) {
            T::check(str_contains($text, '  "' . $key . '": '), $locale . '.yaml: ' . $key);
        }
    }
});

// ───────────────────────────── Teil 2: Wegwerf-Installation ─────────────────────────────

$host = (string) getenv('CMS_TEST_DB_HOST');
if ($host === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl')) {
    T::info('Teil 2 übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)');
    T::finish();
}

$dbName = TestDatabasePrefix::resolve('spons_') . 'sc' . getmypid() . '_' . bin2hex(random_bytes(3));
$siteDir = sys_get_temp_dir() . '/cms-sponsored-' . $dbName;
$server = null;
register_shutdown_function(static function () use (&$server, $dbName, $siteDir): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (getenv('CMS_TEST_SPONSORED_KEEP') === '1') {
        echo '  Testinstallation bleibt stehen: ' . $siteDir . ' (Datenbank ' . $dbName . ')' . PHP_EOL;

        return;
    }
    try {
        sponsoredAdminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (\Throwable) {
    }
    sponsoredRemoveTree($siteDir);
});

sponsoredBuildSite($siteDir);
sponsoredAdminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --install ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($dbName), $code);
if ($code !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)');
    T::finish();
}
$pdo = sponsoredSitePdo($dbName);
[$server, $base] = sponsoredStartServer($siteDir);
define('SPONSORED_SITE_DIR', $siteDir);

$content = static fn (string $html): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => $html]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$sponsoredBody = 'Testbericht mit <a href="https://shop.example/produkt">Shop-Link</a> und <a href="/kontakt">internem Link</a>.';
$plainBody = 'Neutral mit <a href="https://partner.example/deal" rel="sponsored">Partnerlink</a> und <a href="https://wiki.example/">Quelle</a>.';
$state = [];

T::run('E2E S-02: Speichern über das Admin-Formular setzt _cms.sponsored', static function () use ($base, $pdo, $content, $sponsoredBody, &$state): void {
    $jar = sponsoredLogin($base, 'admin', 'Admin-Spons-2026!x');
    T::check($jar !== null, 'Anmeldung als Administrator');
    if ($jar === null) {
        return;
    }
    $state['jar'] = $jar;
    $form = sponsoredRequest($base, '/admin/posts?action=edit', $jar);
    T::same(200, $form['status'], 'Editor „Neuer Beitrag“ lädt');
    T::check(str_contains($form['body'], 'id="postSponsoredGroup"') && str_contains($form['body'], 'name="sponsored_present"'), 'Gruppe „Anzeige“ im Editor');
    T::check(str_contains($form['body'], 'cms-editor/sponsored.js'), 'ES-Modul in der Importmap');
    preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m);
    $result = sponsoredRequest($base, '/admin/posts?action=edit', $jar, [
        'csrf_token' => $m[1] ?? '',
        '_action' => 'save',
        'editor_locale' => 'de',
        'title' => 'Gesponserter Testbericht',
        'slug' => 'gesponserter-testbericht',
        'content' => $content($sponsoredBody),
        'excerpt' => 'Kurzfassung',
        // Als Entwurf: die Veröffentlichungs-Checkliste (Beitragsbild, SEO) ist nicht Gegenstand dieser Suite.
        'status' => 'draft',
        'sponsored_present' => '1',
        'sponsored_enabled' => '1',
        'sponsored_label' => 'anzeige',
        'sponsor_name' => 'Beispiel GmbH',
        'sponsor_url' => 'https://beispiel.example/',
        'sponsored_disclosure' => '',
    ]);
    T::check(in_array($result['status'], [200, 302, 303], true), 'Speichern ohne Fehler', (string) $result['status'] . ' ' . substr(strip_tags($result['body']), 0, 300));
    $row = $pdo->query("SELECT id, status, post_meta_json FROM cms_posts WHERE slug = 'gesponserter-testbericht'")->fetch(PDO::FETCH_ASSOC) ?: [];
    $meta = json_decode((string) ($row['post_meta_json'] ?? ''), true);
    $value = $meta['_cms']['sponsored'] ?? [];
    T::same(['anzeige', 'Beispiel GmbH', 'https://beispiel.example/', 1], [$value['label'] ?? null, $value['sponsor_name'] ?? null, $value['sponsor_url'] ?? null, $value['set_by'] ?? null], 'gespeicherte Kennzeichnung mit set_by vom Server', (string) ($row['post_meta_json'] ?? ''));
    $state['sponsored_id'] = (int) ($row['id'] ?? 0);
    $audit = (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'post.sponsored_changed' AND entity_id = " . (int) ($row['id'] ?? 0))->fetchColumn();
    T::same(1, $audit, 'Audit-Eintrag geschrieben');

    $bad = sponsoredRequest($base, '/admin/posts?action=edit&id=' . (int) ($row['id'] ?? 0), $jar, [
        'csrf_token' => $m[1] ?? '', '_action' => 'save', 'editor_locale' => 'de', 'id' => (string) ($row['id'] ?? 0),
        'title' => 'Gesponserter Testbericht', 'slug' => 'gesponserter-testbericht', 'content' => $content($sponsoredBody), 'status' => 'draft',
        'sponsored_present' => '1', 'sponsored_enabled' => '1', 'sponsor_name' => 'Beispiel GmbH', 'sponsor_url' => 'javascript:alert(1)',
    ]);
    $after = (string) $pdo->query("SELECT post_meta_json FROM cms_posts WHERE id = " . (int) ($row['id'] ?? 0))->fetchColumn();
    T::check(str_contains($after, 'https://beispiel.example/'), 'ungültige Sponsor-URL: nichts überschrieben');
    T::check(!str_contains($bad['body'], 'href="javascript:alert(1)"'), 'ungültige URL nie als Link ausgegeben');

    $pdo->exec("UPDATE cms_posts SET status = 'published', published_at = NOW() - INTERVAL 30 MINUTE WHERE id = " . (int) ($row['id'] ?? 0));
    $list = sponsoredRequest($base, '/admin/posts?sponsored=1', $jar);
    T::check(str_contains($list['body'], 'Gesponserter Testbericht') && str_contains($list['body'], 'bg-orange-lt'), 'Liste: Filter „nur Anzeigen“ und Badge');
});

$pdo->prepare("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, published_at, created_at, updated_at) VALUES (?, ?, ?, ?, 'published', 1, NOW() - INTERVAL 1 HOUR, NOW(), NOW())")
    ->execute(['Neutraler Beitrag', 'neutraler-beitrag', $content($plainBody), 'Kurz']);

T::run('E2E S-06/S-07/S-08: Einzelansicht mit Badge, Hinweis, rel und JSON-LD sponsor', static function () use ($base, $pdo, &$state): void {
    $blog = sponsoredRequest($base, '/blog', null);
    T::same(200, $blog['status'], 'Blogliste lädt');
    T::check(str_contains($blog['body'], 'meridian-sponsored-badge') && str_contains($blog['body'], 'meridian-sponsored-teaser'), 'Blogliste: Badge und abgesetzter Teaser');
    T::same(1, substr_count($blog['body'], 'meridian-sponsored-teaser'), 'nur der gekennzeichnete Beitrag ist abgesetzt');
    preg_match('#href="([^"]*gesponserter-testbericht[^"]*)"#', $blog['body'], $m);
    $url = (string) ($m[1] ?? '');
    $state['url'] = $url;
    T::check($url !== '', 'Link zum Beitrag gefunden');
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    $page = sponsoredRequest($base, $path, null);
    T::same(200, $page['status'], 'Einzelansicht lädt');
    T::check(preg_match('#<span class="meridian-sponsored-badge cms-sponsored-badge cms-sponsored-badge--single">Anzeige</span>#', $page['body']) === 1, 'Badge „Anzeige“ über dem Titel');
    T::check(str_contains($page['body'], 'meridian-sponsored-notice') && str_contains($page['body'], 'Beispiel GmbH'), 'Hinweiskasten mit Auftraggeber');
    $rel = static fn (string $html): array => preg_match('#<a href="https://shop\.example/produkt"[^>]*rel="([^"]*)"#', $html, $m) === 1 ? array_values(array_intersect(['sponsored', 'nofollow'], explode(' ', $m[1]))) : [];
    T::same(['sponsored'], $rel($page['body']), 'Neuinstallation (4.5.0): externer Link nur mit sponsored');
    // Bestehende Website, Schalter nie gespeichert: wie bisher zusätzlich nofollow.
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'seo_sponsored_add_nofollow'");
    sponsoredClearCache();
    T::same(['sponsored', 'nofollow'], $rel(sponsoredRequest($base, $path, null)['body']), 'ohne gespeicherten Schalter: sponsored und nofollow');
    T::check(preg_match('#<a href="/kontakt"(?![^>]*sponsored)[^>]*>#', $page['body']) === 1, 'interner Link unverändert');
    preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $page['body'], $scripts);
    $sponsor = null;
    foreach ($scripts[1] ?? [] as $json) {
        if (is_array(json_decode($json, true)) && str_contains($json, '"sponsor"')) {
            $sponsor = $json;
        }
    }
    T::check($sponsor !== null && str_contains($sponsor, '"Beispiel GmbH"') && str_contains($sponsor, '"Organization"'), 'JSON-LD mit sponsor (Organization)');
    T::check(!str_contains($page['body'], 'cms-ad-marker'), 'kein zusätzlicher Werbehinweis im gekennzeichneten Beitrag');
});

T::run('E2E D435-18: Werbehinweis nur mit Einstellung, nur bei nicht gekennzeichneten Beiträgen', static function () use ($base, $pdo): void {
    $blog = sponsoredRequest($base, '/blog', null);
    preg_match('#href="([^"]*neutraler-beitrag[^"]*)"#', $blog['body'], $m);
    $path = (string) (parse_url((string) ($m[1] ?? ''), PHP_URL_PATH) ?? '');
    $before = sponsoredRequest($base, $path, null);
    T::check(str_contains($before['body'], 'Partnerlink') && !str_contains($before['body'], 'cms-ad-marker'), 'Standard: kein Hinweis');
    T::check(!str_contains($before['body'], 'cms-sponsored-badge--single') && !str_contains($before['body'], 'meridian-sponsored-notice'), 'nicht gekennzeichnet: kein Badge über dem Titel, kein Hinweiskasten');
    T::check(str_contains($before['body'], 'cms-sponsored-badge--compact'), 'Seitenleiste/Verwandte: der gekennzeichnete Beitrag trägt sein Badge');
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'seo_sponsored_link_marker'");
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('seo_sponsored_link_marker', '1', 1)");
    sponsoredClearCache();
    $after = sponsoredRequest($base, $path, null);
    T::check(preg_match('#Partnerlink</a> <span class="cms-ad-marker">\(Werbung\)</span>#', $after['body']) === 1, 'mit Einstellung: „(Werbung)“ hinter dem Werbelink');
    T::same(1, substr_count($after['body'], 'cms-ad-marker">'), 'nur hinter dem Werbelink');
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'seo_sponsored_link_marker'");
    sponsoredClearCache();
});

T::run('E2E S-09: RSS-Titelpräfix und Kategorie, news.xml ohne Werbebeiträge', static function () use ($base, $pdo): void {
    $feed = sponsoredRequest($base, '/feed', null);
    T::same(200, $feed['status'], 'Feed lädt');
    T::check(str_contains($feed['body'], '<title>Anzeige: Gesponserter Testbericht</title>'), 'Titelpräfix „Anzeige:“');
    T::check(str_contains($feed['body'], '<category>Anzeige</category>'), '<category>Anzeige</category>');
    T::check(str_contains($feed['body'], '<title>Neutraler Beitrag</title>'), 'andere Beiträge ohne Präfix');

    $pdo->exec("DELETE FROM cms_settings WHERE option_name IN ('seo_sitemap_news_enabled', 'seo_sitemap_news_exclude_sponsored')");
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('seo_sitemap_news_enabled', '1', 1)");
    sponsoredClearCache();
    $news = sponsoredRequest($base, '/news.xml', null);
    T::check(str_contains($news['body'], 'neutraler-beitrag') && !str_contains($news['body'], 'gesponserter-testbericht'), 'news.xml: Standard schließt Werbebeiträge aus', substr($news['body'], 0, 400));
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('seo_sitemap_news_exclude_sponsored', '0', 1)");
    sponsoredClearCache();
    $all = sponsoredRequest($base, '/news.xml', null);
    T::check(str_contains($all['body'], 'gesponserter-testbericht'), 'news.xml: Ausschluss abschaltbar');
    $main = sponsoredRequest($base, '/posts.xml', null);
    T::check(str_contains($main['body'], 'gesponserter-testbericht'), 'Hauptsitemap enthält den Beitrag weiter');
});

T::finish();

// ── Hilfsfunktionen ─────────────────────────────────────────────────────────────────────────────────────────────

function sponsoredAdminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function sponsoredSitePdo(string $dbName): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/** Wie `core-performance`: Code als symbolische Verknüpfung, eigene `cache/`, `logs/`, `uploads/`, `config/`. */
function sponsoredBuildSite(string $siteDir): void
{
    $source = dirname(__DIR__, 2) . '/CMS';
    sponsoredRemoveTree($siteDir);
    mkdir($siteDir, 0755, true);
    foreach (scandir($source) ?: [] as $entry) {
        if (in_array($entry, ['.', '..', 'cache', 'logs', 'uploads', 'config', 'backups', 'private', 'index.php', 'config.php', 'install.lock'], true)) {
            continue;
        }
        symlink($source . '/' . $entry, $siteDir . '/' . $entry);
    }
    copy($source . '/index.php', $siteDir . '/index.php');
    copy($source . '/config.php', $siteDir . '/config.php');
    foreach (['cache', 'logs', 'uploads', 'config', 'backups', 'private', 'perf-stats'] as $dir) {
        mkdir($siteDir . '/' . $dir, 0755, true);
    }
    $minPhp = preg_match("/MIN_PHP = '([0-9.]+)'/", (string) file_get_contents($source . '/core/Version.php'), $m) === 1 ? $m[1] : '8.4.1';
    if (version_compare(PHP_VERSION, $minPhp, '<')) {
        $signature = PHP_VERSION . '|' . $minPhp;
        foreach (['mailer', 'mime', 'translation', 'yaml', 'clock', 'egulias-email-validator'] as $package) {
            $manifest = $siteDir . '/assets/' . $package . '/composer.json';
            $signature .= '|' . (is_file($manifest) ? (string) filemtime($manifest) : '-');
        }
        file_put_contents($siteDir . '/cache/platform_ok_' . hash('crc32b', $signature) . '.flag', '');
    }
}

function sponsoredInstallSite(string $siteDir, string $dbName): void
{
    define('ABSPATH', $siteDir . '/');
    define('CMS_INSTALLER_RUNNING', true);
    require $siteDir . '/install/InstallerService.php';
    $installer = new \CMS\Install\InstallerService($siteDir);
    $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
    $site = ['site_name' => 'Anzeigentest', 'site_url' => 'http://127.0.0.1', 'admin_email' => 'admin@example.test'];
    $modules = $installer->getDefaultInstallableCoreModuleStates();
    $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
    $pdo = sponsoredSitePdo($dbName);
    $installer->createDatabaseTables($pdo, 'cms_');
    $ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', 'Admin-Spons-2026!x', 'cms_') === true;
    $ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $modules, 'classic');
    $installer->initializeLandingPageData($pdo, 'cms_');
    $installer->clearSchemaManagerFlagFile();
    $installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
    exit($ok ? 0 : 1);
}

/** @return array{0: resource, 1: string} */
function sponsoredStartServer(string $siteDir): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    fclose($probe);
    $env = array_merge(getenv(), ['CMS_PERF_SITE' => $siteDir, 'CMS_PERF_STATS' => $siteDir . '/perf-stats', 'PHP_CLI_SERVER_WORKERS' => '4']);
    $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $siteDir, dirname(__DIR__) . '/core-performance/router.php'];
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $siteDir . '/logs/server.log', 'a'], 2 => ['file', $siteDir . '/logs/server.log', 'a']], $pipes, $siteDir, $env);
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(50000);
    }

    return [$process, 'http://127.0.0.1:' . $port];
}

/** @return array{status: int, body: string} */
function sponsoredRequest(string $base, string $path, ?string $jar, array $post = []): array
{
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) sponsored-content'], CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false]);
    if ($jar !== null) {
        curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
    }
    if ($post !== []) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

    return ['status' => $status, 'body' => $body];
}

function sponsoredLogin(string $base, string $user, string $password): ?string
{
    $jar = (string) tempnam(sys_get_temp_dir(), 'cms-spons-jar');
    $form = sponsoredRequest($base, '/cms-login', $jar);
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m) !== 1) {
        return null;
    }
    $result = sponsoredRequest($base, '/cms-login', $jar, ['csrf_token' => $m[1], 'redirect' => '/member', 'username' => $user, 'password' => $password]);

    return $result['status'] === 302 && !str_contains((string) file_get_contents($jar), 'login_error') ? $jar : null;
}

/** Einstellungs- und Seitencaches der Testinstallation leeren (Änderungen direkt in der Datenbank). */
function sponsoredClearCache(): void
{
    $siteDir = defined('SPONSORED_SITE_DIR') ? (string) SPONSORED_SITE_DIR : '';
    if ($siteDir === '' || !is_dir($siteDir . '/cache')) {
        return;
    }
    // Gespeicherte Sitemaps im Wurzelverzeichnis (die Admin-Seite verwirft sie beim Speichern der Einstellungen).
    foreach (glob($siteDir . '/*.xml') ?: [] as $file) {
        if (is_file($file) && !is_link($file)) {
            @unlink($file);
        }
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($siteDir . '/cache', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isFile() && !str_starts_with($file->getFilename(), 'platform_ok_')) {
            @unlink($file->getPathname());
        }
    }
}

function sponsoredRemoveTree(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        } else {
            sponsoredRemoveTree($path);
        }
    }
    @rmdir($dir);
}
