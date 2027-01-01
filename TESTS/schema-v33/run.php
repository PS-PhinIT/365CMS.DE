<?php
/**
 * Schema v33 (Release 4.5.2; T452-01): Tabellen der Upload-Seite und ihre Rechte. Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: Neuinstallation und Update
 * eines v32-Stands ergeben dieselbe Struktur, ein zweiter Lauf ändert nichts, fehlende Spalten werden gemeldet und ergänzt. Was die Tabellen
 * enthalten, prüft public-upload.
 *
 * Aufruf: php TESTS/schema-v33/run.php [-v]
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
use CMS\Services\SiteTimeZone;

T::$verbose = in_array('-v', $argv ?? [], true);
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
const V33_TABLES = ['upload_invitations', 'upload_submissions', 'upload_files'];
const V33_RIGHTS = ['uploads.inbox', 'uploads.invite', 'uploads.settings'];

T::run('Definitionen', static function () use ($queries): void {
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '33', '>='), 'Marke ist mindestens v33');
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
    T::same(V33_TABLES, SchemaManager::FEATURE_TABLES_V33, 'drei neue Tabellen');
    T::same(V33_TABLES, array_slice(array_keys($queries), 141, 3), 'Definitionen stehen hinter den 141 Tabellen bis v32');
    T::check(count($queries) >= 144, 'mindestens 144 Tabellen', (string) count($queries));
    foreach (V33_TABLES as $table) {
        $sql = $queries[$table];
        preg_match_all('/^\s+([a-z0-9_]+) [A-Z]/m', $sql, $names);
        T::same(SchemaManager::REQUIRED_COLUMNS[$table], $names[1], "{$table}: Integritätsprüfung kennt alle Spalten");
        T::check(str_contains($sql, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4') && !preg_match('/FOREIGN\s+KEY|\bJSON\b(?!_)|ENUM/i', $sql), "{$table}: InnoDB, utf8mb4, ohne Fremdschlüssel, JSON- und ENUM-Spalten");
        preg_match_all('/^\s+KEY ([a-z_]+) \(([^)]+)\)/m', $sql, $keys);
        T::same(array_combine($keys[1], array_map(static fn (string $list): array => explode(', ', $list), $keys[2])), SchemaManager::REQUIRED_INDEXES[$table] ?? [], "{$table}: Integritätsprüfung kennt alle gewöhnlichen Indizes");
        preg_match_all('/^\s+([a-z_]+) (?:DATETIME|TIMESTAMP)\b/m', $sql, $times);
        $local = SiteTimeZone::LOCAL_COLUMNS[$table] ?? [];
        sort($times[1]);
        T::same($times[1], $local, "{$table}: alle Zeitspalten in SiteTimeZone::LOCAL_COLUMNS");
    }
});

T::run('Dokumentation', static function () use ($repo, $queries): void {
    $doc = (string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)'), 'DATABASE-SCHEMA.md nennt die Tabellenzahl');
    T::check(str_contains($doc, '#### Schema v33 (4.5.2)'), 'Schema-Verlauf nennt v33');
    foreach (V33_TABLES as $table) {
        preg_match('/^\| `' . $table . '` \|(.*)\|$/m', $doc, $row);
        $cells = array_map('trim', explode('|', $row[1] ?? ''));
        T::same([implode(', ', SchemaManager::REQUIRED_COLUMNS[$table]), 'v33'], [$cells[0] ?? null, $cells[2] ?? null], "Tabellenzeile {$table}");
    }
    $rbac = (string) file_get_contents($repo . '/DOC/admin/users-groups/RBAC.md');
    T::same([], array_values(array_filter(V33_RIGHTS, static fn (string $right): bool => !str_contains($rbac, '`' . $right . '`'))), 'RBAC.md nennt die drei Rechte');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('schemav33');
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

    return [array_column($columns->fetchAll(), null, 'name'), $indexes->fetchAll(), $tables->fetchAll()];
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

T::run('T452-01 Neuinstallation und Update von v32', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored, $run): void {
    $site->request('/');
    $fresh = $structure();
    T::same(SchemaManager::SCHEMA_VERSION, $stored(), 'Neuinstallation: aktuelle Marke');
    T::same([], array_values(array_diff(array_map(static fn (string $table): string => 'cms_' . $table, array_keys(SchemaManager::getSchemaQueries('cms_', 'utf8mb4'))), array_column($fresh[2], 't'))), 'alle Tabellen vorhanden');

    foreach (V33_TABLES as $table) {
        $pdo->exec("DROP TABLE cms_{$table}");
    }
    $marker('v32');
    $clearCache();
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die ersten Aufrufe nach dem Update laden');
    T::same($fresh, $structure(), 'Struktur nach dem Update wie bei der Neuinstallation, auch Reihenfolge und Schlüssel');
    T::same(SchemaManager::SCHEMA_VERSION, $stored(), 'Marke gehoben');

    $again = '$db = CMS\Database::instance(); $runs = [CMS\Services\Schema\SchemaV33::migrate($db, false), CMS\Services\Schema\SchemaV33::migrate($db, true)];
        $runner = new CMS\DatabaseUpdateRunner($db); $missing = $runner->missingSchemaElements(); $result = $runner->run(); $status = $runner->getStatus();
        echo json_encode([$runs, $missing, $result["success"], $status["schema_update_required"], $status["schema_missing"]]);';
    T::same([[[], []], [], true, false, []], $run($again), 'zweiter Lauf ändert nichts');
    T::same($fresh, $structure(), 'Struktur unverändert');

    // Datenbank-Update steht noch aus: Schon das Verbinden legt fehlende Tabellen an, deshalb fehlen sie hier erst danach.
    $clearCache();
    $before = $run('$db = CMS\Database::instance(); CMS\Services\SettingsService::getInstance()->setMany("public_uploads", ["enabled" => "1", "access_open" => "1"]);
        foreach (CMS\SchemaManager::FEATURE_TABLES_V33 as $table) { $db->getPdo()->exec("DROP TABLE cms_{$table}"); }
        (new ReflectionProperty($db, "schemaExistsCache"))->setValue($db, []); foreach (glob(ABSPATH . "cache/*") as $file) { if (is_file($file) && !str_starts_with(basename($file), "platform_ok_")) { unlink($file); } }
        $repository = CMS\Services\PublicUpload\UploadRepository::getInstance();
        $out = [CMS\Services\PublicUpload\PublicUploadSettings::getInstance()->isEnabled(), CMS\Services\PublicUpload\UploadAccess::getInstance()->grant(), $repository->erasePerson(1, "a@example.com"), $repository->eraseRemovedAccounts(),
            $repository->countDue(90), $repository->prune(90), $repository->cleanupOrphans(),
            array_filter(array_keys(CMS\Services\UserDataExporter::collect($db->getPdo(), $db->getPrefix(), 1, "a@example.com")), static fn (string $name): bool => str_starts_with($name, "upload_"))];
        CMS\Services\UserDataEraser::erase($db->getPdo(), $db->getPrefix(), 99999);
        $out[] = (new CMS\DatabaseUpdateRunner($db))->missingSchemaElements(); CMS\Services\SettingsService::getInstance()->setMany("public_uploads", ["enabled" => "0", "access_open" => "0"]); echo json_encode($out);');
    T::same([false, null, 0, 0, 0, 0, 0, []], array_slice($before, 0, 8), 'ohne Tabellen: Seite bleibt aus, Löschen, Tageslauf und Auskunft laufen weiter');
    T::same(V33_TABLES, array_values(array_unique(array_filter(array_map(static fn (string $element): string => explode('.', explode(':', $element)[1] ?? '')[0], $before[8])))), 'Integritätsprüfung meldet genau die fehlenden Tabellen');

    T::same(true, $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);'), 'Datenbank-Update legt sie an');
    T::same($fresh, $structure(), 'wieder dieselbe Struktur');

    // Unvollständige Tabellen: eine Spalte am Anfang, in der Mitte und am Ende fehlt.
    $pdo->exec('ALTER TABLE cms_upload_files DROP COLUMN target_ref');
    $pdo->exec('ALTER TABLE cms_upload_invitations DROP COLUMN site_id, DROP COLUMN limits_json');
    $pdo->exec('ALTER TABLE cms_upload_submissions DROP INDEX idx_upload_submission_email');
    $missing = $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->missingSchemaElements());');
    T::same([], array_values(array_diff(['column:upload_files.target_ref', 'column:upload_invitations.site_id', 'column:upload_invitations.limits_json'], $missing)), 'fehlende Spalten werden gemeldet', implode(', ', $missing));
    T::same(4, count($missing), 'dazu der fehlende Index, sonst nichts', implode(', ', $missing));
    T::same(true, $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);'), 'Datenbank-Update ohne Fehler');
    T::same($fresh, $structure(), 'danach vollständig, Spalten an ihrer Stelle');
});

T::run('Update von v25: alle Tabellen in einem Lauf', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored): void {
    $fresh = $structure();
    foreach ([...V33_TABLES, ...SchemaManager::FEATURE_TABLES_V32, ...SchemaManager::FEATURE_TABLES_V31, ...SchemaManager::FEATURE_TABLES_V30] as $table) {
        $pdo->exec("DROP TABLE IF EXISTS cms_{$table}");
    }
    $marker('v25');
    $clearCache();
    T::same(200, $site->request('/')['status'], 'die Website lädt');
    T::same([$fresh, SchemaManager::SCHEMA_VERSION], [$structure(), $stored()], 'vollständige Struktur und aktuelle Marke');
});

T::run('Eindeutige Schlüssel der Datenbank', static function () use ($pdo): void {
    $refused = static function (string $sql) use ($pdo): bool {
        try {
            $pdo->exec($sql);

            return false;
        } catch (\PDOException $e) {
            return (int) ($e->errorInfo[1] ?? 0) === 1062;
        }
    };
    $invitation = "INSERT INTO cms_upload_invitations (label, token_hash, expires_at, created_at, updated_at) VALUES ('A', REPEAT('a', 64), NOW(), NOW(), NOW())";
    $submission = "INSERT INTO cms_upload_submissions (reference, access_mode, created_at, updated_at) VALUES ('ABCDEFGHJKLM', 'open', NOW(), NOW())";
    T::same([false, true, false, true], [$refused($invitation), $refused($invitation), $refused($submission), $refused($submission)], 'Link und Vorgangsnummer gibt es nur einmal');
    $pdo->exec('TRUNCATE TABLE cms_upload_invitations');
    $pdo->exec('TRUNCATE TABLE cms_upload_submissions');
});

T::run('Rechte: Vorgaben, Rollenverwaltung, Registrierung', static function () use ($site, $run): void {
    $rights = var_export(V33_RIGHTS, true);
    $granted = $run('$out = []; foreach (cms_get_default_role_definitions() as $role => $definition) { $out[$role] = array_values(array_filter(' . $rights . ', static fn (string $right): bool => !empty($definition["capabilities"][$right]))); } echo json_encode(array_filter($out));');
    T::same(['admin' => V33_RIGHTS], $granted, 'nur die Rolle Admin');
    $site->grant('editor', 'pages.view');
    $loaded = $run('$rights = cms_load_role_capabilities("editor"); echo json_encode(array_map(static fn (string $right): bool => !empty($rights[$right]), ' . $rights . '));');
    T::same([false, false, false], $loaded, 'gespeicherte Matrix nach einem Update: keine andere Rolle bekommt sie');
    $blocked = $run('echo json_encode(array_values(array_intersect(' . $rights . ', (new ReflectionClass(CMS\Services\UserService::class))->getConstant("REGISTRATION_BLOCKED_CAPABILITIES"))));');
    T::same(V33_RIGHTS, $blocked, 'Rollen mit diesen Rechten sind für die Registrierung gesperrt');
    $site->createUser('v33-admin', 'Passwort-123!', 'admin');
    $page = $site->request('/admin/roles', $site->login('v33-admin', 'Passwort-123!'));
    $missing = array_values(array_filter([...V33_RIGHTS, 'Eingegangene Dateien bearbeiten', 'Einladungen verwalten', 'Upload-Seite einstellen', 'Zum Übernehmen braucht das Konto zusätzlich'], static fn (string $text): bool => !str_contains($page['body'], $text)));
    T::same([200, []], [$page['status'], $missing], 'Rollenverwaltung zeigt Rechte mit Bezeichnung und Erläuterung');
});

$site->stop();
T::finish('schema-v33');
