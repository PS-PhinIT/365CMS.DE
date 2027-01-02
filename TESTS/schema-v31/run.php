<?php
/**
 * Schema v31 (Release 4.5.0): Tabelle `content_drafts`, Spalte `source` an den vier Revisionstabellen, `draft` und `locale` an
 * den Vorschau-Links. Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: Neuinstallation und Update eines v30-Stands ergeben dieselbe
 * Struktur (auch Reihenfolge, Schlüssel und Kommentare), ein zweiter Lauf ändert nichts, große Tabellen warten auf das
 * Datenbank-Update, und bis dahin speichert die Website wie zuvor.
 *
 * Aufruf: php TESTS/schema-v31/run.php [-v]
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
use CMS\Services\Schema\SchemaV31;

T::$verbose = in_array('-v', $argv ?? [], true);
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');

T::run('Definitionen', static function () use ($queries): void {
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '31', '>='), 'Marke ist mindestens v31');
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
    // Seit 4.5.1 (v32) folgen sieben Tabellen (Suite schema-v32).
    $after = count(SchemaManager::FEATURE_TABLES_V32) + count(SchemaManager::FEATURE_TABLES_V33) + count(SchemaManager::FEATURE_TABLES_V34) + count(SchemaManager::FEATURE_TABLES_V35) + count(SchemaManager::FEATURE_TABLES_V37) + count(SchemaManager::FEATURE_TABLES_V38);
    T::same(['content_drafts'], SchemaManager::FEATURE_TABLES_V31, 'eine neue Tabelle');
    T::same(134 + $after, count($queries), '134 Tabellendefinitionen bis v31 (133 bis v30 + 1), dazu die späterer Versionen');
    T::same('content_drafts', array_keys($queries)[133], 'Definition steht hinter v30 und vor v32');
    foreach (SchemaV31::COLUMNS as $table => $columns) {
        foreach ($columns as $column => $definition) {
            T::check(str_contains($queries[$table], "{$column} {$definition},"), "{$table}.{$column}: Neuinstallation und Update mit derselben Definition");
            T::check(in_array($column, SchemaManager::REQUIRED_COLUMNS[$table] ?? [], true), "{$table}.{$column}: Integritätsprüfung kennt die Spalte");
        }
    }
    preg_match_all('/^\s+([a-z_]+) [A-Z]/m', $queries['content_drafts'], $names);
    T::same(SchemaManager::REQUIRED_COLUMNS['content_drafts'], array_values(array_diff($names[1], ['uq_content_draft'])), 'content_drafts: Integritätsprüfung kennt alle Spalten');
});

T::run('Dokumentation', static function () use ($repo, $queries): void {
    $doc = (string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)'), 'DATABASE-SCHEMA.md nennt die Tabellenzahl');
    T::check(str_contains($doc, '#### Schema v31 (4.5.0)'), 'Schema-Verlauf nennt v31');
    preg_match('/^\| `content_drafts` \|(.*)\|$/m', $doc, $row);
    $cells = array_map('trim', explode('|', $row[1] ?? ''));
    T::same([implode(', ', SchemaManager::REQUIRED_COLUMNS['content_drafts']), 'v31'], [$cells[0] ?? null, $cells[2] ?? null], 'Tabellenzeile content_drafts');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('schemav31');
$pdo = $site->pdo();
$version = static fn (): mixed => $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'db_schema_version'")->fetchColumn();
/** Struktur der ganzen Datenbank, damit auch ungewollte Änderungen an anderen Tabellen auffallen. */
$structure = static function () use ($pdo, $site): array {
    $columns = $pdo->prepare('SELECT CONCAT(TABLE_NAME, ".", COLUMN_NAME) AS name, ORDINAL_POSITION AS pos, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA, COLUMN_COMMENT
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION');
    $columns->execute([$site->dbName]);
    $indexes = $pdo->prepare('SELECT TABLE_NAME AS t, INDEX_NAME AS i, NON_UNIQUE AS n, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE ORDER BY 1, 2');
    $indexes->execute([$site->dbName]);
    $tables = $pdo->prepare('SELECT TABLE_NAME AS t, ENGINE AS e, TABLE_COLLATION AS c, TABLE_COMMENT AS k FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY 1');
    $tables->execute([$site->dbName]);

    return [array_column($columns->fetchAll(), null, 'name'), $indexes->fetchAll(), $tables->fetchAll()];
};
/** Stand v30 mit Daten: Tabelle und Spalten weg, Marke und Cache zurück. */
$backToV30 = static function () use ($pdo, $site): void {
    $pdo->exec('DROP TABLE IF EXISTS cms_content_drafts');
    foreach (SchemaV31::COLUMNS as $table => $columns) {
        $present = $pdo->query("SHOW COLUMNS FROM cms_{$table}")->fetchAll(\PDO::FETCH_COLUMN);
        foreach (array_intersect(array_keys($columns), $present) as $column) {
            $pdo->exec("ALTER TABLE cms_{$table} DROP COLUMN {$column}");
        }
    }
    $pdo->exec("UPDATE cms_settings SET option_value = 'v30' WHERE option_name = 'db_schema_version'");
};
$clearCache = static function () use ($site): void {
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
};
$fill = static function (int $rows) use ($pdo): void {
    $pdo->exec("INSERT INTO cms_posts (id, title, slug, content, status, author_id, created_at) VALUES (900, 'Bestand', 'bestand', '{}', 'draft', 1, '2026-01-01 10:00:00')");
    foreach (array_chunk(range(1, $rows), 1000) as $chunk) {
        $pdo->exec("INSERT INTO cms_post_revisions (post_id, title, content, revision_type) VALUES " . implode(', ', array_fill(0, count($chunk), "(900, 'Alt', '{}', 'manual')")));
    }
};

$fresh = [];
T::run('Neuinstallation und Update von v30', static function () use ($site, $pdo, $structure, $version, $backToV30, $clearCache, $fill, &$fresh): void {
    $site->request('/');
    $fresh = $structure();
    T::same(SchemaManager::SCHEMA_VERSION, $version(), 'Neuinstallation: aktuelle Marke');
    T::check(isset($fresh[0]['cms_content_drafts.editors_json'], $fresh[0]['cms_post_revisions.source'], $fresh[0]['cms_content_preview_links.locale']), 'Neuinstallation: Tabelle und Spalten vorhanden');

    $backToV30();
    $fill(3);
    $before = $pdo->query('SELECT * FROM cms_post_revisions ORDER BY id')->fetchAll();
    $clearCache();
    T::same(200, $site->request('/')['status'], 'erster Aufruf nach dem Update lädt');
    T::same($fresh, $structure(), 'Struktur nach dem Update wie bei der Neuinstallation, auch Reihenfolge und Schlüssel');
    T::same(SchemaManager::SCHEMA_VERSION, $version(), 'Marke auf den aktuellen Stand gehoben');
    $after = $pdo->query('SELECT * FROM cms_post_revisions ORDER BY id')->fetchAll();
    T::same([null, null, null], array_column($after, 'source'), 'alte Versionen ohne Quelle');
    T::same($before, array_map(static fn (array $row): array => array_diff_key($row, ['source' => 1]), $after), 'alte Versionen sonst unverändert');

    $second = $site->runPhp('$db = CMS\Database::instance();
        $runs = [CMS\Services\Schema\SchemaV31::migrate($db, false), CMS\Services\Schema\SchemaV31::migrate($db, true)];
        $runner = new CMS\DatabaseUpdateRunner($db); $result = $runner->run(); $status = $runner->getStatus();
        echo json_encode([$runs, $result["success"], $status["schema_update_required"], $status["schema_missing"]]);');
    T::same([[[], []], true, false, []], json_decode($second, true), 'zweiter Lauf ändert nichts');
    T::same($fresh, $structure(), 'Struktur unverändert');
});

T::run('Große Revisionstabellen warten auf das Datenbank-Update', static function () use ($site, $pdo, $structure, $backToV30, $clearCache, $fill, &$fresh): void {
    $pdo->exec('DELETE FROM cms_posts WHERE id = 900');
    $pdo->exec('DELETE FROM cms_post_revisions');
    $backToV30();
    $fill(5200);
    foreach ([
        'page_revisions' => "(page_id, title, content) VALUES (900, 'Alt', '{}')",
        'content_entry_revisions' => "(entry_id, revision_type, title, status) VALUES (900, 'manual', 'Alt', 'draft')",
        'content_translation_revisions' => "(entity_type, entity_id, locale, snapshot_json, created_at) VALUES ('post', 900, 'fr', '{}', NOW())",
    ] as $table => $row) {
        [$names, $values] = explode(' VALUES ', $row);
        $pdo->exec("INSERT INTO cms_{$table} {$names} VALUES " . implode(', ', array_fill(0, 5200, $values)));
    }
    foreach (['post_revisions', 'page_revisions', 'content_entry_revisions', 'content_translation_revisions'] as $table) {
        $pdo->query("ANALYZE TABLE cms_{$table}")->fetchAll();
    }
    $clearCache();
    T::same(200, $site->request('/')['status'], 'die Website lädt');
    $columns = $structure()[0];
    T::same([], array_filter(array_keys($columns), static fn (string $name): bool => str_ends_with($name, '_revisions.source')), 'im Request kein Umbau der großen Tabellen');
    T::check(isset($columns['cms_content_preview_links.draft'], $columns['cms_content_drafts.id']), 'der Rest ist schon umgestellt');

    // Bis dahin speichert die Website wie zuvor (eigene Inhalte, denn das Speichern kürzt deren Versionen).
    $pdo->exec("INSERT INTO cms_posts (id, title, slug, content, status, author_id, created_at) VALUES (901, 'Neu', 'neu', '{}', 'draft', 1, '2026-01-01 10:00:00')");
    $pdo->exec("INSERT INTO cms_pages (id, title, slug, content, status, author_id) VALUES (901, 'Neu', 'neu', '{}', 'draft', 1)");
    $saved = $site->runPhp('$posts = CMS\Services\PostRevisionService::getInstance(); $pages = CMS\PageManager::instance();
        $entries = new CMS\Services\Content\Types\ContentEntryRevisions(); $languages = CMS\Services\Content\Translation\TranslationRepository::getInstance();
        $out = CMS\Services\Content\ChangeSource::during("import", static function () use ($posts, $pages, $entries, $languages): array {
            $languages->addRevision("post", 901, "fr", ["title" => "Neu"], 1);
            return [$posts->record(901, "manual", 1)["stored"], $pages->updatePage(901, ["title" => "Geändert"]), $entries->record(["id" => 901, "title" => "Neu", "status" => "draft"], "manual", 1)];
        });
        $page = $pages->getRevisions(901);
        echo json_encode([$out, array_column($posts->listRevisions(901), "source_label"), [count($page), $page[0]["source"] ?? null],
            array_column($entries->list(901), "source_label"), array_column($languages->revisions("post", 901, "fr"), "source_label")]);');
    T::same([[true, true, true], [''], [1, null], [''], ['']], json_decode($saved, true), 'ohne Spalte: Versionen aller vier Arten entstehen und werden gelistet, ohne Quelle');

    $pending = json_decode($site->runPhp('$db = CMS\Database::instance(); $web = CMS\Services\Schema\SchemaV31::migrate($db, false); $runner = new CMS\DatabaseUpdateRunner($db);
        $missing = $runner->missingSchemaElements(); $result = $runner->run(); echo json_encode([$web, $missing, $result["success"]]);'), true);
    $waiting = ['post_revisions.source', 'page_revisions.source', 'content_entry_revisions.source', 'content_translation_revisions.source'];
    T::same(array_fill_keys($waiting, 'deferred'), $pending[0] ?? null, 'Request: aufgeschoben');
    T::same(array_map(static fn (string $column): string => 'column:' . $column, $waiting), $pending[1] ?? null, 'die Integritätsprüfung meldet genau diese Spalten');
    T::same(true, $pending[2] ?? null, 'Datenbank-Update ohne Fehler');
    T::same($fresh, $structure(), 'danach dieselbe Struktur wie bei der Neuinstallation');
});

T::finish();
