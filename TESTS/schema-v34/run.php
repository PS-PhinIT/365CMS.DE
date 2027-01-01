<?php
/**
 * Schema v34 (Release 4.5.3; T453-01 bis T453-03): Tabellen für Screenshots und GitHub-Verbindungen, Spalten für Bildtexte und Kategoriebilder,
 * Einstellungen, Zugangsschlüssel, Aufbewahrung, Auskunft, Löschung eines Kontos und Sicherung. Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER:
 * Neuinstallation und Update eines v33-Stands ergeben dieselbe Struktur, ein zweiter Lauf ändert nichts, ohne die Tabellen und Spalten läuft
 * die Website wie in 4.5.2.
 *
 * Aufruf: php TESTS/schema-v34/run.php [-v]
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
use CMS\Services\Downloads\DownloadSettings;
use CMS\Services\Downloads\Github\GithubToken;
use CMS\Services\Schema\SchemaV34;
use CMS\Services\SiteTimeZone;

T::$verbose = in_array('-v', $argv ?? [], true);
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
const V34_TABLES = ['downloads_images', 'downloads_sources', 'downloads_source_items', 'downloads_source_releases', 'downloads_source_runs'];
const V34_COLUMNS = ['downloads_items' => ['cover_texts_json', 'cover_source_url'], 'downloads_terms' => ['image_media']];

T::run('Definitionen', static function () use ($queries): void {
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '34', '>='), 'Marke ist mindestens v34');
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
    T::same(V34_TABLES, SchemaManager::FEATURE_TABLES_V34, 'fünf neue Tabellen');
    T::same(V34_TABLES, array_slice(array_keys($queries), 144, 5), 'Definitionen stehen hinter den 144 Tabellen bis v33');
    T::check(count($queries) >= 149, 'mindestens 149 Tabellen', (string) count($queries));
    foreach (V34_TABLES as $table) {
        $sql = $queries[$table];
        preg_match_all('/^\s+([a-z0-9_]+) [A-Z]/m', $sql, $names);
        T::same(SchemaManager::REQUIRED_COLUMNS[$table], $names[1], "{$table}: Integritätsprüfung kennt alle Spalten");
        T::check(str_contains($sql, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4') && !preg_match('/CONSTRAINT|\bJSON\b(?!_)|ENUM/i', $sql), "{$table}: InnoDB, utf8mb4, Fremdschlüssel ohne festen Namen, ohne JSON- und ENUM-Spalten");
        preg_match_all('/^\s+KEY ([a-z_]+) \(([^)]+)\)/m', $sql, $keys);
        T::same(array_combine($keys[1], array_map(static fn (string $list): array => explode(', ', $list), $keys[2])), SchemaManager::REQUIRED_INDEXES[$table] ?? [], "{$table}: Integritätsprüfung kennt alle gewöhnlichen Indizes");
        preg_match_all('/^\s+([a-z_]+) (?:DATETIME|TIMESTAMP)\b/m', $sql, $times);
        $local = SiteTimeZone::LOCAL_COLUMNS[$table] ?? [];
        sort($times[1]);
        T::same($times[1], $local, "{$table}: alle Zeitspalten in SiteTimeZone::LOCAL_COLUMNS");
    }
    T::same(V34_COLUMNS, array_map(array_keys(...), SchemaV34::COLUMNS), 'neue Spalten an Downloads und Kategorien');
    foreach (SchemaV34::COLUMNS as $table => $columns) {
        preg_match_all('/^\s+([a-z0-9_]+) ([A-Z].*?),?$/m', $queries[$table], $found);
        T::same($columns, array_slice(array_combine($found[1], $found[2]), -count($columns)), "{$table}: dieselbe Definition am Ende der CREATE-Anweisung");
        T::same([], array_values(array_diff(array_keys($columns), SchemaManager::REQUIRED_COLUMNS[$table])), "{$table}: Integritätsprüfung kennt sie");
    }
});

T::run('T453-01 Einstellungen ab Werk', static function (): void {
    $values = DownloadSettings::normalize([]);
    T::same([false, 90], [$values['show_card_images'], $values['source_run_retention_days']], 'Bilder auf Karten aus, Berichte 90 Tage');
    T::same([0, 3650, 90], array_map(static fn (mixed $days): int => DownloadSettings::normalize(['source_run_retention_days' => $days])['source_run_retention_days'], [0, 99999, 'viel']), '0 heißt unbegrenzt, Unsinn bleibt ohne Wirkung');
    T::same([true, false], [DownloadSettings::normalize(['show_card_images' => '1'])['show_card_images'], DownloadSettings::normalize(['show_card_images' => '0'])['show_card_images']], 'Schalter');
    T::same([true, true, false, false, false], array_map(GithubToken::isValid(...), ['ghp_' . str_repeat('a1', 18), str_repeat('0f', 20), 'kurz', str_repeat('a', 30) . "\n", str_repeat('a', 20) . ' b']), 'Zugangsschlüssel: nur Zeichen, die in eine Kopfzeile dürfen');
});

T::run('Dokumentation', static function () use ($repo, $queries): void {
    $doc = (string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)'), 'DATABASE-SCHEMA.md nennt die Tabellenzahl');
    T::check(str_contains($doc, '#### Schema v34 (4.5.3)'), 'Schema-Verlauf nennt v34');
    foreach (V34_TABLES as $table) {
        preg_match('/^\| `' . $table . '` \|(.*)\|$/m', $doc, $row);
        $cells = array_map('trim', explode('|', $row[1] ?? ''));
        T::same([implode(', ', SchemaManager::REQUIRED_COLUMNS[$table]), 'v34'], [$cells[0] ?? null, $cells[2] ?? null], "Tabellenzeile {$table}");
        preg_match_all('/^\s+FOREIGN KEY \((\w+)\) REFERENCES cms_(\w+)\(id\) ON DELETE (CASCADE|SET NULL)/m', $queries[$table], $keys, PREG_SET_ORDER);
        foreach ($keys as [, $column, $target, $rule]) {
            T::check(str_contains($doc, "| `{$table}.{$column}` | `{$target}.id` | " . ($rule === 'CASCADE' ? 'mitlöschen' : 'auf NULL setzen') . ' |'), "Verweis {$table}.{$column}");
        }
    }
});
if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('schemav34');
$pdo = $site->pdo();
$all = static fn (string $sql): array => $pdo->query($sql)->fetchAll(\PDO::FETCH_NUM);
$one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php';\n" . $code);
    $data = json_decode($output, true);
    T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 800));

    return $data;
};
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

    $keys = $pdo->prepare('SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS k, REFERENCED_TABLE_NAME AS r, DELETE_RULE AS d FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? ORDER BY 1, 2');
    $keys->execute([$site->dbName]);

    return [array_column($columns->fetchAll(), null, 'name'), $indexes->fetchAll(), $tables->fetchAll(), $keys->fetchAll()];
};
$clearCache = static function () use ($site): void {
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
};
$marker = static fn (string $version): int|false => $pdo->exec("UPDATE cms_settings SET option_value = '{$version}' WHERE option_name = 'db_schema_version'");
$stored = static fn (): mixed => $one("SELECT option_value FROM cms_settings WHERE option_name = 'db_schema_version'");

/** Stand vor dem Datenbank-Update: ohne die Tabellen und Spalten von v34. */
$drop = static function () use ($pdo): void {
    foreach (array_reverse(V34_TABLES) as $table) {
        $pdo->exec("DROP TABLE IF EXISTS cms_{$table}");
    }
    foreach (V34_COLUMNS as $table => $columns) {
        $pdo->exec("ALTER TABLE cms_{$table} DROP COLUMN " . implode(', DROP COLUMN ', $columns));
    }
};
$insert = static function (string $table, array $values) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$term = $insert('downloads_terms', ['term_type' => 'category', 'name' => 'Skripte', 'slug' => 'skripte']);
$download = static function (string $slug) use ($insert, $term): array {
    $id = $insert('downloads_items', ['title' => 'Titel ' . $slug, 'slug' => $slug, 'summary' => 'Kurztext', 'category_id' => $term, 'status' => 'published', 'access_level' => 'public', 'cover_media' => '/uploads/' . $slug . '.png', 'published_at' => '2026-03-01 08:00:00']);

    return [$id, $insert('downloads_versions', ['download_id' => $id, 'version' => '1.0', 'status' => 'current', 'current_flag' => 1, 'external_url' => 'https://example.com/a.zip', 'file_name' => 'a.zip'])];
};
[$item, $version] = $download('eins');
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);

T::run('T453-01 Neuinstallation und Update von v33', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored, $run, $one, $drop): void {
    $site->request('/');
    $fresh = $structure();
    T::same(SchemaManager::SCHEMA_VERSION, $stored(), 'Neuinstallation: aktuelle Marke');
    T::same([], array_values(array_diff(array_map(static fn (string $table): string => 'cms_' . $table, array_keys(SchemaManager::getSchemaQueries('cms_', 'utf8mb4'))), array_column($fresh[2], 't'))), 'alle Tabellen vorhanden');
    $defaults = 'use CMS\Services\Downloads\DownloadSettings; $s = DownloadSettings::getInstance(); echo json_encode([$s->bool("show_card_images"), $s->int("source_run_retention_days")]);';
    T::same([false, 90], $run($defaults), 'Neuinstallation: Bilder auf Karten aus (D45-83)');

    $drop();
    $marker('v33');
    $clearCache();
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die ersten Aufrufe nach dem Update laden');
    T::same($fresh, $structure(), 'Struktur nach dem Update wie bei der Neuinstallation, auch Reihenfolge, Schlüssel und Verweise');
    T::same([SchemaManager::SCHEMA_VERSION, 'Titel eins', '/uploads/eins.png', ''], [$stored(), $one('SELECT title FROM cms_downloads_items'), $one('SELECT cover_media FROM cms_downloads_items'), $one('SELECT cover_source_url FROM cms_downloads_items')], 'Marke gehoben, Downloads unverändert');
    T::same([false, 90], $run($defaults), 'nach dem Update: Bilder auf Karten aus');

    $again = '$db = CMS\Database::instance(); $runs = [CMS\Services\Schema\SchemaV34::migrate($db, false), CMS\Services\Schema\SchemaV34::migrate($db, true)];
        $runner = new CMS\DatabaseUpdateRunner($db); $missing = $runner->missingSchemaElements(); $result = $runner->run(); $status = $runner->getStatus();
        echo json_encode([$runs, $missing, $result["success"], $status["schema_update_required"], $status["schema_missing"]]);';
    T::same([[[], []], [], true, false, []], $run($again), 'zweiter Lauf ändert nichts');
    T::same($fresh, $structure(), 'Struktur unverändert');

    // Unvollständige Tabellen: eine Spalte am Anfang, in der Mitte und am Ende fehlt.
    $pdo->exec('ALTER TABLE cms_downloads_source_runs DROP COLUMN finished_at, DROP COLUMN counts_json');
    $pdo->exec('ALTER TABLE cms_downloads_images DROP COLUMN texts_json');
    $pdo->exec('ALTER TABLE cms_downloads_terms DROP COLUMN image_media');
    $pdo->exec('ALTER TABLE cms_downloads_sources DROP INDEX idx_downloads_source_due');
    $missing = $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->missingSchemaElements());');
    sort($missing);
    T::same(['column:downloads_images.texts_json', 'column:downloads_source_runs.counts_json', 'column:downloads_source_runs.finished_at', 'column:downloads_terms.image_media', 'index:downloads_sources.idx_downloads_source_due'], $missing, 'Integritätsprüfung nennt genau, was fehlt');
    T::same(true, $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);'), 'Datenbank-Update ohne Fehler');
    T::same($fresh, $structure(), 'danach vollständig, Spalten an ihrer Stelle');
});

T::run('Große Tabelle: Spalten erst im Datenbank-Update', static function () use ($pdo, $run): void {
    $pdo->exec('ALTER TABLE cms_downloads_items DROP COLUMN cover_texts_json, DROP COLUMN cover_source_url');
    $limit = CMS\Services\Schema\SchemaV29::REQUEST_ROW_LIMIT;
    $digits = '(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
    $pdo->exec("INSERT INTO cms_downloads_items (title, slug) SELECT 'Füllung', CONCAT('fuellung-', a.n, b.n, c.n, d.n) FROM {$digits} a, {$digits} b, {$digits} c, {$digits} d LIMIT " . ($limit + 1));
    $pdo->query('ANALYZE TABLE cms_downloads_items')->fetchAll();
    $result = $run('$db = CMS\Database::instance(); echo json_encode([CMS\Services\Schema\SchemaV34::migrate($db, false), CMS\Services\Schema\SchemaV34::migrate($db, true)]);');
    T::same([array_fill_keys(['downloads_items.cover_texts_json', 'downloads_items.cover_source_url'], 'deferred'), array_fill_keys(['downloads_items.cover_texts_json', 'downloads_items.cover_source_url'], 'done')], $result, 'im Aufruf der Website aufgeschoben, im Update ergänzt');
    $pdo->exec("DELETE FROM cms_downloads_items WHERE slug LIKE 'fuellung-%'");
});

T::run('Zweite Installation mit anderem Präfix in derselben Datenbank', static function () use ($pdo, $all): void {
    $keys = static fn (string $prefix): array => $all("SELECT SUBSTRING(TABLE_NAME, " . (strlen($prefix) + 1) . "), COLUMN_NAME, SUBSTRING(REFERENCED_TABLE_NAME, " . (strlen($prefix) + 1) . ") FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL AND LEFT(TABLE_NAME, " . strlen($prefix) . ") = '{$prefix}' ORDER BY 1, 2");
    $names = static fn (): array => $all("SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, 4) = 'cms_' ORDER BY 1, 2");
    $before = $names();
    $failed = [];
    foreach (SchemaManager::getSchemaQueries('zwei_', 'utf8mb4') as $table => $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            $failed[] = $table . ': ' . $e->getMessage();
        }
    }
    T::same([], $failed, 'alle Tabellen entstehen');
    T::same($keys('cms_'), $keys('zwei_'), 'mit denselben Verweisen');
    T::same([$before, 11], [$names(), count(array_filter($before, static fn (array $row): bool => str_starts_with($row[1], 'fk_')))], 'die erste Installation behält ihre Namen');
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (array_keys(SchemaManager::getSchemaQueries('zwei_', 'utf8mb4')) as $table) {
        $pdo->exec("DROP TABLE IF EXISTS zwei_{$table}");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
});

T::run('T453-02 Tabellen oder Spalten fehlen', static function () use ($site, $pdo, $run, $drop, $structure, $admin): void {
    $pages = static fn (): array => array_map(static fn (array $call): array => [$call[0], $site->request(...$call)['status']], [
        ['/'], ['/downloads'], ['/downloads/eins'], ['/en/downloads/eins'], ['/downloads?q=Titel'], ['/download/eins'], ['/sitemap.xml'],
        ['/admin/downloads', $admin], ['/admin/downloads?tab=categories', $admin], ['/admin/downloads?tab=settings', $admin], ['/admin/data-retention', $admin],
    ]);
    $before = $pages();
    // Einige Tabellen entstehen erst mit dem ersten Tageslauf; der Vergleich soll nur das Update sehen.
    $run('CMS\Services\FeatureHooks\Registry::register(); CMS\Hooks::doAction("cms_cron_daily"); echo json_encode(true);');
    $fresh = $structure();
    $drop();
    T::same($before, $pages(), 'Website und Verwaltung antworten wie mit den Tabellen');
    T::same([], array_values(array_filter($before, static fn (array $page): bool => $page[1] >= 400 && $page[0] !== '/en/downloads/eins')), 'und zwar ohne Fehler');
    $result = $run('$db = CMS\Database::instance(); $pdo = $db->getPdo();
        $rule = CMS\Services\Downloads\Github\SourceRunRetention::rule();
        $out = [$rule->countDue(), $rule->prune(), array_values(array_filter(array_keys(CMS\Services\UserDataExporter::collect($pdo, "cms_", 1)), static fn (string $name): bool => str_starts_with($name, "download_") && $name !== "download_versions"))];
        CMS\Services\UserDataEraser::erase($pdo, "cms_", 99999); CMS\Services\UserDataEraser::eraseRemovedAccounts($pdo, "cms_");
        CMS\Services\FeatureHooks\Registry::register(); CMS\Hooks::doAction("cms_cron_daily"); $out[] = CMS\Services\Downloads\DownloadRepository::getInstance()->isAvailable();
        $out[] = (new CMS\DatabaseUpdateRunner($db))->missingSchemaElements(); echo json_encode($out);');
    T::same([0, 0, [], true], array_slice($result, 0, 4), 'Aufbewahrung, Auskunft, Löschen und Tageslauf laufen weiter, Downloads bleiben nutzbar');
    $expected = [...array_map(static fn (string $table): string => 'table:' . $table, V34_TABLES), 'column:downloads_items.cover_texts_json', 'column:downloads_items.cover_source_url', 'column:downloads_terms.image_media'];
    T::same([], [...array_diff($expected, $result[4]), ...array_diff($result[4], $expected)], 'Integritätsprüfung meldet Tabellen und Spalten', implode(', ', $result[4]));
    T::same(true, $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);'), 'Datenbank-Update legt sie an');
    T::same($fresh, $structure(), 'wieder dieselbe Struktur');
});

$source = static fn (string $target, array $more = []): int => $insert('downloads_sources', $more + ['category_id' => $term, 'repo_id' => 123456789012, 'owner' => 'beispiel', 'repo' => 'skripte', 'ref_name' => 'main', 'target_hash' => hash('sha256', $target)]);

T::run('Verweise: Löschen behält, was der Abgleich noch braucht', static function () use ($pdo, $one, $all, $insert, $source, $download, $item, $version, $term): void {
    $refused = static function (\Closure $run): bool {
        try {
            $run();

            return false;
        } catch (\PDOException $e) {
            return (int) ($e->errorInfo[1] ?? 0) === 1062;
        }
    };
    [$other, $otherVersion] = $download('zwei');
    $connection = $source('a');
    T::same([true, false], [$refused(static fn () => $source('a')), $refused(static fn () => $source('b'))], 'je Kategorie ein Ziel nur einmal');
    $entry = static fn (string $path, ?int $download, ?int $version = null): int => $insert('downloads_source_items', ['source_id' => $connection, 'download_id' => $download, 'version_id' => $version, 'repo_id' => 1, 'path' => $path, 'target_hash' => hash('sha256', $path)]);
    $first = $entry('Ordner', $item, $version);
    $entry('ordner', null);
    T::same([true, true], [$refused(static fn () => $entry('Ordner', null)), $refused(static fn () => $entry('x', $item))], 'ein Ziel je Verbindung und ein Ziel je Download');
    $second = $entry('Projekt', $other);
    $release = $insert('downloads_source_releases', ['item_id' => $second, 'release_id' => 987654321098, 'tag' => 'v1.0', 'version_id' => $otherVersion]);
    T::same(true, $refused(static fn () => $insert('downloads_source_releases', ['item_id' => $second, 'release_id' => 987654321098])), 'ein Release je Eintrag nur einmal');
    $insert('downloads_images', ['download_id' => $other, 'path' => '/uploads/bild.png']);
    $insert('downloads_source_runs', ['source_id' => $connection, 'started_at' => '2026-12-01 10:00:00', 'details_json' => str_repeat('x', 100000)]);

    $pdo->exec("DELETE FROM cms_downloads_versions WHERE id = {$otherVersion}");
    T::same([['linked', null]], $all("SELECT state, version_id FROM cms_downloads_source_releases WHERE id = {$release}"), 'Version gelöscht: Das Release bleibt bekannt');
    $pdo->exec("DELETE FROM cms_downloads_items WHERE id = {$other}");
    T::same([null, 0, 1], [$one("SELECT download_id FROM cms_downloads_source_items WHERE id = {$second}"), (int) $one('SELECT COUNT(*) FROM cms_downloads_images'), (int) $one('SELECT COUNT(*) FROM cms_downloads_source_releases')], 'Download gelöscht: Bilder weg, Ziel und Release bleiben bekannt');
    $pdo->exec("UPDATE cms_downloads_items SET category_id = NULL");
    $pdo->exec("DELETE FROM cms_downloads_terms WHERE id = {$term}");
    T::same([2, 0], [(int) $one('SELECT COUNT(*) FROM cms_downloads_sources WHERE category_id IS NULL'), (int) $one('SELECT COUNT(*) FROM cms_downloads_sources WHERE category_id IS NOT NULL')], 'Kategorie gelöscht: Verbindungen bleiben');
    $pdo->exec("DELETE FROM cms_downloads_sources WHERE id = {$connection}");
    T::same([[$first, null, $item]], array_map(static fn (array $row): array => [(int) $row[0], $row[1], (int) $row[2]], $all("SELECT id, source_id, download_id FROM cms_downloads_source_items WHERE id = {$first}")), 'Verbindung gelöscht: Der Download behält seine Herkunft');
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_downloads_source_runs'), 'ihre Berichte sind weg');
    $pdo->exec('DELETE FROM cms_downloads_sources');
    $pdo->exec('DELETE FROM cms_downloads_source_items');
    $pdo->exec('UPDATE cms_downloads_items SET category_id = NULL');
});

T::run('T453-03 Aufbewahrung der Berichte', static function () use ($insert, $source, $run, $one, $pdo): void {
    $connection = $source('r', ['category_id' => null]);
    foreach (['-91 days', '-400 days', '-89 days', 'now'] as $age) {
        $insert('downloads_source_runs', ['source_id' => $connection, 'started_at' => date('Y-m-d H:i:s', (int) strtotime($age))]);
    }
    $rule = '(static function (): CMS\Services\Retention\RetentionRule { CMS\Services\FeatureHooks\DownloadHooks::register(); return CMS\Services\DataRetentionService::getInstance()->getRules()["downloads.source_runs"]; })()';
    $days = static fn (int $days): mixed => $run('CMS\Services\Downloads\DownloadSettings::getInstance()->save(["source_run_retention_days" => ' . $days . ']); $rule = ' . $rule . '; echo json_encode([$rule->label, $rule->days(), $rule->countDue()]);');
    T::same(['Berichte der GitHub-Abgleiche', 0, 0], $days(0), '0: Berichte bleiben unbegrenzt');
    T::same(['Berichte der GitHub-Abgleiche', 90, 2], $days(90), 'Trockenlauf zählt die alten');
    T::same([2, 0], $run('$rule = ' . $rule . '; echo json_encode([$rule->prune(), $rule->countDue()]);'), 'gelöscht');
    T::same([2, 1], [(int) $one('SELECT COUNT(*) FROM cms_downloads_source_runs'), (int) $one('SELECT COUNT(*) FROM cms_downloads_sources')], 'neue Berichte und die Verbindung bleiben');
    $pdo->exec('DELETE FROM cms_downloads_sources');
});

T::run('T453-03 Auskunft und Löschung des Kontos', static function () use ($site, $insert, $source, $item, $run, $all, $one, $pdo): void {
    $mia = $site->createUser('v34-mia', 'Passwort-123!');
    $ben = $site->createUser('v34-ben', 'Passwort-123!');
    $insert('downloads_images', ['download_id' => $item, 'path' => '/uploads/mia.png', 'created_by' => $mia]);
    $insert('downloads_images', ['download_id' => $item, 'path' => '/uploads/ben.png', 'created_by' => $ben]);
    $own = $source('m', ['category_id' => null, 'sub_path' => 'tools', 'created_by' => $mia, 'settings_json' => '{"new_folders":"publish"}', 'updated_at' => '2026-05-01 10:00:00']);
    $confirmed = $source('n', ['category_id' => null, 'repo' => 'zweites', 'created_by' => $ben, 'publish_confirmed_by' => $mia]);
    $source('o', ['category_id' => null, 'repo' => 'fremdes', 'created_by' => $ben]);
    $insert('downloads_source_runs', ['source_id' => $own, 'user_id' => $mia, 'result' => 'ok', 'started_at' => '2026-12-30 10:00:00']);
    $insert('downloads_source_runs', ['source_id' => $own, 'user_id' => $ben, 'result' => 'fremd', 'started_at' => '2026-12-30 11:00:00']);
    $export = $run('$db = CMS\Database::instance(); echo json_encode(CMS\Services\UserDataExporter::collect($db->getPdo(), "cms_", ' . $mia . '));');
    T::same([[$item], ['zweites', 'skripte'], ['tools'], ['ok']], [array_map(intval(...), array_column($export['download_images'] ?? [], 'download_id')), array_column($export['download_sources'] ?? [], 'repo'), array_values(array_filter(array_column($export['download_sources'] ?? [], 'sub_path'))), array_column($export['download_source_runs'] ?? [], 'result')], 'eigene Bilder, Verbindungen und Abgleiche, keine fremden');
    T::check(!str_contains((string) json_encode($export), 'publish_confirmed') && !isset($export['download_sources'][0]['settings_json']), 'ohne Einstellungen der Verbindung');

    $run('$db = CMS\Database::instance(); CMS\Services\UserDataEraser::erase($db->getPdo(), "cms_", ' . $mia . '); echo json_encode(true);');
    T::same([[null], [$ben]], array_map(static fn (array $row): array => [$row[0] === null ? null : (int) $row[0]], $all('SELECT created_by FROM cms_downloads_images ORDER BY id')), 'Bilder bleiben, ohne das Konto');
    T::same([null, null, '2026-05-01 10:00:00', '{"new_folders":"publish"}'], $all("SELECT created_by, publish_confirmed_by, updated_at, settings_json FROM cms_downloads_sources WHERE id = {$own}")[0], 'Verbindung bleibt, ohne das Konto');
    T::same([(string) $ben, null], array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $all("SELECT created_by, publish_confirmed_by FROM cms_downloads_sources WHERE id = {$confirmed}")[0]), 'ohne bestätigendes Konto entstehen neue Ordner nur als Entwurf');
    T::same([null, (string) $ben], array_map(static fn (array $row): ?string => $row[0] === null ? null : (string) $row[0], $all('SELECT user_id FROM cms_downloads_source_runs ORDER BY id')), 'Berichte ohne das Konto');

    $pdo->exec("UPDATE cms_downloads_sources SET publish_confirmed_by = 999999 WHERE id = {$confirmed}");
    T::same([[999999], null], [$run('$db = CMS\Database::instance(); echo json_encode(CMS\Services\UserDataEraser::eraseRemovedAccounts($db->getPdo(), "cms_"));'), $one("SELECT publish_confirmed_by FROM cms_downloads_sources WHERE id = {$confirmed}")], 'Tageslauf räumt Reste gelöschter Konten weg');
});

T::run('Zugangsschlüssel für GitHub', static function () use ($run, $one, $pdo): void {
    $token = 'github_pat_' . str_repeat('Ab9', 20);
    $state = 'use CMS\Services\Downloads\Github\GithubToken; ';
    T::same(['none', '', false, 'none'], $run($state . 'echo json_encode([GithubToken::state(), GithubToken::get(), GithubToken::save("mit leerzeichen und mehr text"), GithubToken::state()]);'), 'ab Werk keiner, ungültige Form abgelehnt');
    T::same([true, 'ready', $token], $run($state . 'echo json_encode([GithubToken::save(" ' . $token . ' "), GithubToken::state(), GithubToken::get()]);'), 'gespeichert und lesbar');
    $raw = (string) $one("SELECT option_value FROM cms_settings WHERE option_name = 'downloads_github.token'");
    T::same([true, false, '0'], [str_starts_with($raw, 'enc:'), str_contains($raw, $token), (string) $one("SELECT autoload FROM cms_settings WHERE option_name = 'downloads_github.token'")], 'verschlüsselt und nicht bei jedem Aufruf geladen');
    $pdo->prepare("UPDATE cms_settings SET option_value = ? WHERE option_name = 'downloads_github.token'")->execute([substr($raw, 0, -8) . 'AAAAAAA=']);
    T::same(['unreadable', ''], $run($state . 'ini_set("error_log", "/dev/null"); echo json_encode([GithubToken::state(), GithubToken::get()]);'), 'nicht lesbar ist nicht dasselbe wie nicht hinterlegt');
    T::same([true, 'none'], $run($state . 'echo json_encode([GithubToken::delete(), GithubToken::state()]);'), 'entfernt');
});

T::run('Sicherung', static function () use ($run): void {
    $areas = $run('mkdir(CMS\Services\PrivateStorageService::getInstance()->root() . "download-sources"); $db = CMS\Database::instance();
        echo json_encode([CMS\Services\Backup\PrivateBackupAreas::all($db), CMS\Services\Backup\PrivateBackupAreas::filter(["download-sources", "download-sources/alt", "forms/uploads", "downloads"])]);');
    T::same([true, false], [in_array('downloads', $areas[0], true), in_array('download-sources', $areas[0], true)], 'Zwischenspeicher der Verbindungen gehört nicht in die Sicherung');
    T::same(['forms/uploads', 'downloads'], $areas[1], 'auch nicht über ein Manifest; andere Unterordner wie bisher');
});

T::run('Ältere Sicherung eingespielt: nichts verweist auf fremde Downloads', static function () use ($site, $pdo, $all, $one, $insert, $source, $download, $item, $term, $clearCache, $marker): void {
    $insert('downloads_terms', ['id' => $term, 'term_type' => 'category', 'name' => 'Skripte', 'slug' => 'skripte']);
    $pdo->exec('DELETE FROM cms_downloads_images');
    $pdo->exec('DELETE FROM cms_downloads_sources');
    $category = $insert('downloads_terms', ['term_type' => 'category', 'name' => 'Später', 'slug' => 'spaeter']);
    [$later, $laterVersion] = $download('spaeter');
    $connection = $source('s', ['category_id' => $category, 'sync_interval' => 'daily', 'next_run_at' => '2026-12-31 10:00:00']);
    $target = static fn (string $path, int $download, ?int $version): int => $insert('downloads_source_items', ['source_id' => $connection, 'download_id' => $download, 'version_id' => $version, 'repo_id' => 1, 'path' => $path, 'target_hash' => hash('sha256', $path), 'state' => 'linked']);
    $gone = $target('spaeter', $later, $laterVersion);
    $kept = $target('eins', $item, $laterVersion);
    $insert('downloads_images', ['download_id' => $later, 'path' => '/uploads/spaeter.png']);
    $insert('downloads_images', ['download_id' => $item, 'path' => '/uploads/eins.png']);
    // Wie beim Einspielen: ohne Prüfung der Fremdschlüssel. Die Tabellen von v34 stehen nicht in der Sicherung und bleiben.
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['downloads_items', 'downloads_versions', 'downloads_terms'] as $nr => $table) {
        $pdo->exec("CREATE TABLE cms_kopie LIKE cms_{$table}");
        $pdo->exec("INSERT INTO cms_kopie SELECT * FROM cms_{$table} WHERE " . ['id', 'download_id', 'id'][$nr] . ' <> ' . [$later, $later, $category][$nr]);
        $create = (string) $all("SHOW CREATE TABLE cms_{$table}")[0][1];
        $pdo->exec("DROP TABLE cms_{$table}");
        $pdo->exec($create);
        $pdo->exec("INSERT INTO cms_{$table} SELECT * FROM cms_kopie");
        $pdo->exec('DROP TABLE cms_kopie');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $pdo->exec("DELETE FROM cms_settings WHERE option_name IN ('downloads_sources_used', 'downloads_images_used')");
    $marker('v33');
    $clearCache();
    T::same(200, $site->request('/')['status'], 'die Website lädt');
    T::same([[null, null, 'removed'], [(string) $item, null, 'linked']], array_map(static fn (array $row): array => [$row[0] === null ? null : (string) $row[0], $row[1], $row[2]], $all("SELECT download_id, version_id, state FROM cms_downloads_source_items WHERE id IN ({$gone}, {$kept}) ORDER BY id")), 'Zuordnung ohne Download ist gelöst, die andere bleibt');
    T::same([[(string) $item, '/uploads/eins.png']], array_map(static fn (array $row): array => array_map(strval(...), $row), $all('SELECT download_id, path FROM cms_downloads_images')), 'Screenshots nur an vorhandenen Downloads');
    T::same([null, 'paused', 'category', null], $all("SELECT category_id, status, status_reason, next_run_at FROM cms_downloads_sources WHERE id = {$connection}")[0], 'Verbindung ohne Kategorie pausiert');
    T::same(['1', '1'], [(string) $one("SELECT option_value FROM cms_settings WHERE option_name = 'downloads_sources_used'"), (string) $one("SELECT option_value FROM cms_settings WHERE option_name = 'downloads_images_used'")], 'Merker für Bilder und Verbindungen stimmen wieder');
});

T::run('Update von v25: alle Tabellen in einem Lauf', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored, $drop): void {
    $fresh = $structure();
    $drop();
    foreach ([...SchemaManager::FEATURE_TABLES_V33, ...SchemaManager::FEATURE_TABLES_V32, ...SchemaManager::FEATURE_TABLES_V31, ...SchemaManager::FEATURE_TABLES_V30] as $table) {
        $pdo->exec("DROP TABLE IF EXISTS cms_{$table}");
    }
    $marker('v25');
    $clearCache();
    T::same(200, $site->request('/')['status'], 'die Website lädt');
    T::same([$fresh, SchemaManager::SCHEMA_VERSION], [$structure(), $stored()], 'vollständige Struktur und aktuelle Marke');
});

$site->stop();
T::finish('schema-v34');
