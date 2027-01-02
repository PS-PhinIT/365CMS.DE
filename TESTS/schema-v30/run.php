<?php
/**
 * Schema v30 (Release 4.4.0, V44-01): Tabellen `custom_field_groups` und `custom_fields`, Spalte `custom_fields_json` an
 * Beiträgen, Seiten und ihren Revisionen. Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: Neuinstallation und Update eines v29-Stands
 * durch den ersten Aufruf der Website, ohne Verlust und mit gleicher Struktur.
 *
 * Aufruf: php TESTS/schema-v30/run.php [-v]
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

use CMS\SchemaManager;

T::$verbose = in_array('-v', $argv ?? [], true);
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
$source = static fn (string $file): string => (string) file_get_contents(ABSPATH . $file);

T::run('Definitionen', static function () use ($queries, $source): void {
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '30', '>='), 'Marke ist mindestens v30');
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
    // Seit 4.5.0 (v31) folgt content_drafts (Suite schema-v31), seit 4.5.1 (v32) sieben Tabellen (Suite schema-v32).
    $after = count(SchemaManager::FEATURE_TABLES_V31) + count(SchemaManager::FEATURE_TABLES_V32) + count(SchemaManager::FEATURE_TABLES_V33) + count(SchemaManager::FEATURE_TABLES_V34) + count(SchemaManager::FEATURE_TABLES_V35) + count(SchemaManager::FEATURE_TABLES_V37) + count(SchemaManager::FEATURE_TABLES_V38);
    T::same(['custom_field_groups', 'custom_fields', 'content_types', 'content_entries', 'content_entry_revisions', 'content_translations', 'content_translation_revisions', 'link_targets', 'link_usages', 'content_edit_locks', 'api_clients', 'api_client_usage'], SchemaManager::FEATURE_TABLES_V30, 'zwölf neue Tabellen');
    T::same(133 + $after, count($queries), '133 Tabellendefinitionen bis v30 (121 bis v29 + 12), dazu die späterer Versionen');
    T::same(SchemaManager::FEATURE_TABLES_V30, array_slice(array_keys($queries), -12 - $after, 12), 'Definitionen stehen hinter v29 und vor v31');
    foreach (SchemaManager::CUSTOM_FIELD_VALUE_TABLES as $table) {
        T::check(str_contains($queries[$table], 'custom_fields_json LONGTEXT DEFAULT NULL'), "{$table}.custom_fields_json in der Neuinstallation");
        T::check(in_array('custom_fields_json', SchemaManager::REQUIRED_COLUMNS[$table] ?? [], true), "{$table}: Integritätsprüfung kennt die Spalte");
    }
    foreach (['core/MigrationManager.php' => 'SchemaManager::', 'core/SchemaManager.php' => 'self::', 'core/DatabaseUpdateRunner.php' => 'SchemaManager::'] as $file => $prefix) {
        T::check(str_contains($source($file), $prefix . 'FEATURE_TABLES_V30'), "{$file} bezieht die v30-Tabellen ein");
    }
});

T::run('Dokumentation', static function () use ($repo, $queries): void {
    $doc = (string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)'), 'DATABASE-SCHEMA.md nennt die Tabellenzahl');
    T::check(str_contains($doc, '#### Schema v30 (4.4.0)'), 'Schema-Verlauf nennt v30');
    foreach (SchemaManager::FEATURE_TABLES_V30 as $table) {
        preg_match('/^\| `' . $table . '` \|(.*)\|$/m', $doc, $row);
        $cells = array_map('trim', explode('|', $row[1] ?? ''));
        T::same([implode(', ', SchemaManager::REQUIRED_COLUMNS[$table]), 'v30'], [$cells[0] ?? null, $cells[2] ?? null], "Tabellenzeile {$table}");
    }
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('schemav30');
$pdo = $site->pdo();
$structure = static function () use ($pdo, $site): array {
    $stmt = $pdo->prepare("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) AS name, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = ? AND ((TABLE_NAME LIKE 'cms\\_custom\\_field%' OR TABLE_NAME LIKE 'cms\\_content\\_types' OR TABLE_NAME LIKE 'cms\\_content\\_entr%' OR TABLE_NAME LIKE 'cms\\_content\\_transl%' OR TABLE_NAME LIKE 'cms\\_link\\_%' OR TABLE_NAME = 'cms_content_edit_locks' OR TABLE_NAME LIKE 'cms\\_api\\_client%') OR COLUMN_NAME = 'custom_fields_json') ORDER BY TABLE_NAME, COLUMN_NAME");
    $stmt->execute([$site->dbName]);
    $columns = $stmt->fetchAll();
    $stmt = $pdo->prepare("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = ? AND (TABLE_NAME LIKE 'cms\\_custom\\_field%' OR TABLE_NAME LIKE 'cms\\_content\\_types' OR TABLE_NAME LIKE 'cms\\_content\\_entr%' OR TABLE_NAME LIKE 'cms\\_content\\_transl%' OR TABLE_NAME LIKE 'cms\\_link\\_%' OR TABLE_NAME = 'cms_content_edit_locks' OR TABLE_NAME LIKE 'cms\\_api\\_client%') GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE ORDER BY 1, 2");
    $stmt->execute([$site->dbName]);

    return [$columns, $stmt->fetchAll()];
};

T::run('Neuinstallation und Update von v29', static function () use ($site, $pdo, $structure): void {
    $site->request('/');
    $fresh = $structure();
    T::same(8, count(array_filter($fresh[0], static fn (array $column): bool => str_ends_with($column['name'], '.custom_fields_json'))), 'Neuinstallation: Wertespalte an acht Tabellen');
    $version = static fn (): mixed => $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'db_schema_version'")->fetchColumn();
    T::same(SchemaManager::SCHEMA_VERSION, $version(), 'Marke gespeichert');

    // Stand v29 herstellen: neue Tabellen und Spalten entfernen, Marke zurücksetzen, Bestand anlegen.
    $pdo->exec('DROP TABLE cms_api_client_usage, cms_api_clients, cms_content_edit_locks, cms_link_usages, cms_link_targets, cms_content_translation_revisions, cms_content_translations, cms_custom_fields, cms_custom_field_groups, cms_content_entry_revisions, cms_content_entries, cms_content_types');
    foreach (SchemaManager::CUSTOM_FIELD_VALUE_TABLES as $table) {
        $pdo->exec("ALTER TABLE cms_{$table} DROP COLUMN custom_fields_json");
    }
    $pdo->exec("UPDATE cms_settings SET option_value = 'v29' WHERE option_name = 'db_schema_version'");
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, status, author_id, created_at, updated_at) VALUES ('Bestand', 'bestand', '{}', 'draft', 1, '2026-01-01 10:00:00', '2026-01-02 10:00:00')");
    $before = $pdo->query("SELECT * FROM cms_posts WHERE slug = 'bestand'")->fetch();
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
    $page = $site->request('/');
    T::same(200, $page['status'], 'erster Aufruf nach dem Update lädt');
    T::same($fresh, $structure(), 'Struktur nach dem Update wie bei der Neuinstallation');
    T::same(SchemaManager::SCHEMA_VERSION, $version(), 'Marke auf den aktuellen Stand gehoben');
    $after = $pdo->query("SELECT * FROM cms_posts WHERE slug = 'bestand'")->fetch();
    T::same(null, $after['custom_fields_json'] ?? null, 'Bestand ohne Werte');
    T::same($before, array_diff_key($after, ['custom_fields_json' => 1]), 'Bestand sonst unverändert (auch updated_at)');
});

T::finish();
