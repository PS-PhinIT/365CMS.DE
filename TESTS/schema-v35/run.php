<?php
/**
 * Schema v35 (Release 4.5.4; T454-01, T454-02): Tabellen für Listenansichten, den Prüfer für Barrierefreiheit und das Protokoll der fremden
 * Ansicht, Rechte, Aufbewahrung, Auskunft und Löschung eines Kontos, Sicherung. Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: Neuinstallation und
 * Update eines v34-Stands ergeben dieselbe Struktur, ein zweiter Lauf ändert nichts, ohne die Tabellen läuft die Website wie in 4.5.3.
 *
 * Aufruf: php TESTS/schema-v35/run.php [-v]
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
use CMS\Services\DataRetentionService;
use CMS\Services\SiteTimeZone;
use CMS\Services\UserDataEraser;
use CMS\Services\UserDataExporter;

T::$verbose = in_array('-v', $argv ?? [], true);
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
const V35_TABLES = ['admin_list_views', 'accessibility_checks', 'accessibility_findings', 'view_as_sessions', 'view_as_requests'];
const V35_RIGHTS = ['lists.share', 'users.view_as'];

T::run('Definitionen', static function () use ($queries): void {
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '35', '>='), 'Marke ist mindestens v35');
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
    T::same(V35_TABLES, SchemaManager::FEATURE_TABLES_V35, 'fünf neue Tabellen');
    T::same(V35_TABLES, array_slice(array_keys($queries), 149, 5), 'Definitionen stehen hinter den 149 Tabellen bis v34');
    T::check(count($queries) >= 154, 'mindestens 154 Tabellen', (string) count($queries));
    $labels = (string) file_get_contents(ABSPATH . 'core/Services/SystemService.php');
    $ignored = (new ReflectionClass(CMS\Services\Media\MediaReferenceRewriter::class))->getConstant('IGNORED_TABLES');
    foreach (V35_TABLES as $table) {
        $sql = $queries[$table];
        preg_match_all('/^\s+([a-z0-9_]+) [A-Z]/m', $sql, $names);
        T::same(SchemaManager::REQUIRED_COLUMNS[$table], $names[1], "{$table}: Integritätsprüfung kennt alle Spalten");
        T::check(str_contains($sql, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4') && !preg_match('/CONSTRAINT|\bJSON\b(?!_)|ENUM/i', $sql), "{$table}: InnoDB, utf8mb4, Fremdschlüssel ohne festen Namen, ohne JSON- und ENUM-Spalten");
        preg_match_all('/^\s+KEY ([a-z_]+) \(([^)]+)\)/m', $sql, $keys);
        T::same(array_combine($keys[1], array_map(static fn (string $list): array => explode(', ', $list), $keys[2])), SchemaManager::REQUIRED_INDEXES[$table] ?? [], "{$table}: Integritätsprüfung kennt alle gewöhnlichen Indizes");
        preg_match_all('/^\s+([a-z_]+) (?:DATETIME|TIMESTAMP)\b/m', $sql, $times);
        sort($times[1]);
        T::same($times[1], SiteTimeZone::LOCAL_COLUMNS[$table] ?? [], "{$table}: alle Zeitspalten in SiteTimeZone::LOCAL_COLUMNS");
        T::check(str_contains($labels, "'{$table}' => '") && in_array($table, $ignored, true), "{$table}: Bezeichnung in der Diagnose, hält keine Bilder fest");
    }
});

T::run('Dokumentation', static function () use ($repo, $queries): void {
    $doc = (string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)'), 'DATABASE-SCHEMA.md nennt die Tabellenzahl');
    T::check(str_contains($doc, '#### Schema v35 (4.5.4)'), 'Schema-Verlauf nennt v35');
    foreach (V35_TABLES as $table) {
        preg_match('/^\| `' . $table . '` \|(.*)\|$/m', $doc, $row);
        $cells = array_map('trim', explode('|', $row[1] ?? ''));
        T::same([implode(', ', SchemaManager::REQUIRED_COLUMNS[$table]), 'v35'], [$cells[0] ?? null, $cells[2] ?? null], "Tabellenzeile {$table}");
        preg_match_all('/^\s+FOREIGN KEY \((\w+)\) REFERENCES cms_(\w+)\(id\) ON DELETE CASCADE/m', $queries[$table], $keys, PREG_SET_ORDER);
        foreach ($keys as [, $column, $target]) {
            T::check(str_contains($doc, "| `{$table}.{$column}` | `{$target}.id` | mitlöschen |"), "Verweis {$table}.{$column}");
        }
    }
});

T::run('Auskunft und Löschung: Verträge', static function (): void {
    T::same([180, 'data_retention_view_as_days'], [DataRetentionService::DEFAULT_RETENTION_DAYS['view_as_sessions'] ?? null, DataRetentionService::OPTION_KEYS['view_as_sessions'] ?? null], 'Protokoll: 180 Tage, einstellbar');
    T::same(['started_at', 'ended_at'], UserDataExporter::SECTIONS['view_as_started'][1] ?? null, 'Auskunft des Admins: nur Zeiten, nicht Grund und Ziel');
    T::same('ignored_by', UserDataEraser::NULLIFY['accessibility_findings'] ?? null, 'ausgeblendete Funde verlieren das Konto');
    T::same([[], []], [UserDataEraser::eraseViews(new PDO('sqlite::memory:'), 'cms_', 0), UserDataEraser::eraseViews(new PDO('sqlite::memory:'), "x'; --", 7)], 'Konto 0 und unzulässiges Präfix: nichts');
});
if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('schemav35');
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

/** Stand vor dem Datenbank-Update: ohne die Tabellen von v35. */
$drop = static function () use ($pdo): void {
    foreach (array_reverse(V35_TABLES) as $table) {
        $pdo->exec("DROP TABLE IF EXISTS cms_{$table}");
    }
};
$insert = static function (string $table, array $values) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$view = static fn (array $values): int => $insert('admin_list_views', $values + ['list_key' => 'posts', 'state_json' => '{"status":"draft"}', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
$viewAs = static fn (array $values): int => $insert('view_as_sessions', $values + ['admin_name' => 'Anna Admin', 'reason' => 'Meldung zu einer Seite', 'started_at' => '2026-12-01 10:00:00', 'expires_at' => '2026-12-01 10:15:00']);
$request = static fn (int $session, string $path, string $result = 'allowed'): int => $insert('view_as_requests', ['view_id' => $session, 'requested_at' => '2026-12-01 10:01:00', 'path' => $path, 'result' => $result]);
$check = static fn (string $type, int $id, string $locale = ''): int => $insert('accessibility_checks', ['source_type' => $type, 'source_id' => $id, 'locale' => $locale, 'checked_at' => '2026-12-01 10:00:00', 'seen_at' => '2026-12-01 10:00:00']);
$finding = static fn (int $check, string $mark, array $more = []): int => $insert('accessibility_findings', $more + ['check_id' => $check, 'rule_key' => 'link-empty', 'severity' => 'error', 'fingerprint' => sha1($mark), 'first_seen_at' => '2026-12-01 10:00:00']);
$refused = static function (\Closure $run): bool {
    try {
        $run();

        return false;
    } catch (\PDOException $e) {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
};
$text = static fn (array $rows): array => array_map(static fn (array $row): array => array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $row), $rows);
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);

T::run('T454-01 Neuinstallation und Update von v34', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored, $run, $one, $drop): void {
    $site->request('/');
    $fresh = $structure();
    T::same(SchemaManager::SCHEMA_VERSION, $stored(), 'Neuinstallation: aktuelle Marke');
    T::same([], array_values(array_diff(array_map(static fn (string $table): string => 'cms_' . $table, array_keys(SchemaManager::getSchemaQueries('cms_', 'utf8mb4'))), array_column($fresh[2], 't'))), 'alle Tabellen vorhanden');

    $settings = $one('SELECT COUNT(*) FROM cms_settings');
    $drop();
    $marker('v34');
    $clearCache();
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die ersten Aufrufe nach dem Update laden');
    T::same($fresh, $structure(), 'Struktur nach dem Update wie bei der Neuinstallation, auch Reihenfolge, Schlüssel und Verweise');
    T::same(SchemaManager::SCHEMA_VERSION, $stored(), 'Marke gehoben');
    T::same([$settings, 0], [$one('SELECT COUNT(*) FROM cms_settings'), (int) $one("SELECT COUNT(*) FROM cms_settings WHERE option_name IN ('view_as_enabled', 'accessibility_check_enabled', 'data_retention_view_as_days')")], 'keine neuen Einstellungen in der Datenbank, es gelten die Vorgaben');

    $again = '$db = CMS\Database::instance(); $runs = [CMS\Services\Schema\SchemaV35::migrate($db, false), CMS\Services\Schema\SchemaV35::migrate($db, true)];
        $runner = new CMS\DatabaseUpdateRunner($db); $missing = $runner->missingSchemaElements(); $result = $runner->run(); $status = $runner->getStatus();
        echo json_encode([$runs, $missing, $result["success"], $status["schema_update_required"], $status["schema_missing"]]);';
    T::same([[[], []], [], true, false, []], $run($again), 'zweiter Lauf ändert nichts');
    T::same($fresh, $structure(), 'Struktur unverändert');

    // Unvollständige Tabellen: eine Spalte am Anfang, in der Mitte und am Ende fehlt.
    $pdo->exec('ALTER TABLE cms_view_as_requests DROP COLUMN result, DROP COLUMN method');
    $pdo->exec('ALTER TABLE cms_accessibility_findings DROP COLUMN block_index');
    $pdo->exec('ALTER TABLE cms_view_as_sessions DROP INDEX idx_view_as_session_target');
    $missing = $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->missingSchemaElements());');
    sort($missing);
    T::same(['column:accessibility_findings.block_index', 'column:view_as_requests.method', 'column:view_as_requests.result', 'index:view_as_sessions.idx_view_as_session_target'], $missing, 'Integritätsprüfung nennt genau, was fehlt');
    T::same(true, $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);'), 'Datenbank-Update ohne Fehler');
    T::same($fresh, $structure(), 'danach vollständig, Spalten an ihrer Stelle');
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

T::run('T454-01 Tabellen fehlen: Website wie in 4.5.3', static function () use ($site, $run, $drop, $structure, $admin): void {
    $pages = static fn (): array => array_map(static fn (array $call): array => [$call[0], $site->request(...$call)['status']], [
        ['/'], ['/en/'], ['/blog'], ['/login'], ['/sitemap.xml'], ['/member/privacy', $admin],
        ['/admin', $admin], ['/admin/posts', $admin], ['/admin/pages', $admin], ['/admin/users', $admin], ['/admin/roles', $admin], ['/admin/comments', $admin], ['/admin/orders', $admin], ['/admin/invoices', $admin],
        ['/admin/posts?action=edit', $admin], ['/admin/data-retention', $admin], ['/admin/security-audit', $admin], ['/admin/diagnose', $admin],
    ]);
    $before = $pages();
    // Einige Tabellen entstehen erst mit dem ersten Tageslauf; der Vergleich soll nur das Update sehen.
    $run('CMS\Services\FeatureHooks\Registry::register(); CMS\Hooks::doAction("cms_cron_daily"); CMS\Hooks::doAction("cms_cron_hourly"); echo json_encode(true);');
    $fresh = $structure();
    $drop();
    T::same($before, $pages(), 'Website und Verwaltung antworten wie mit den Tabellen');
    T::same([], array_values(array_filter($before, static fn (array $page): bool => $page[1] >= 400 && $page[0] !== '/blog')), 'und zwar ohne Fehler');
    $result = $run('ini_set("error_log", "/dev/null"); $db = CMS\Database::instance(); $pdo = $db->getPdo();
        $out = [CMS\Services\DataRetentionService::getInstance()->dryRun()["view_as_sessions"] ?? null, CMS\Services\DataRetentionService::getInstance()->runRule("view_as_sessions")["count"] ?? null,
            array_values(array_filter(array_keys(CMS\Services\UserDataExporter::collect($pdo, "cms_", 1)), static fn (string $name): bool => str_starts_with($name, "view_as_") || $name === "admin_list_views"))];
        CMS\Services\UserDataEraser::erase($pdo, "cms_", 99999); CMS\Services\UserDataEraser::eraseRemovedAccounts($pdo, "cms_"); $out[] = CMS\Services\UserDataEraser::eraseViews($pdo, "cms_", null);
        CMS\Services\FeatureHooks\Registry::register(); CMS\Hooks::doAction("cms_cron_daily"); CMS\Hooks::doAction("cms_cron_hourly");
        $out[] = (new CMS\DatabaseUpdateRunner($db))->missingSchemaElements(); echo json_encode($out);');
    T::same([0, 0, [], []], array_slice($result, 0, 4), 'Aufbewahrung, Auskunft, Löschen und Cron laufen weiter');
    T::same(array_map(static fn (string $table): string => 'table:' . $table, V35_TABLES), array_values(array_unique($result[4])), 'Integritätsprüfung meldet genau die fehlenden Tabellen');
    T::same(true, $run('echo json_encode((new CMS\DatabaseUpdateRunner(CMS\Database::instance()))->run()["success"]);'), 'Datenbank-Update legt sie an');
    T::same($fresh, $structure(), 'wieder dieselbe Struktur');
});

T::run('Eindeutige Schlüssel und Verweise', static function () use ($pdo, $one, $view, $viewAs, $request, $check, $finding, $refused): void {
    $view(['user_id' => 1, 'name' => 'Entwürfe']);
    T::same([true, false, false, false], [$refused(static fn () => $view(['user_id' => 1, 'name' => 'Entwürfe'])), $refused(static fn () => $view(['user_id' => 2, 'name' => 'Entwürfe'])),
        $refused(static fn () => $view(['user_id' => 1, 'name' => 'Entwürfe', 'list_key' => 'pages'])), $refused(static fn () => $view(['user_id' => null, 'name' => 'Entwürfe', 'is_shared' => 1]))], 'Name je Konto und Liste nur einmal');
    $view(['user_id' => null, 'name' => 'Entwürfe', 'is_shared' => 1]);
    T::same(2, (int) $one('SELECT COUNT(*) FROM cms_admin_list_views WHERE user_id IS NULL'), 'geteilte Ansichten gelöschter Konten dürfen gleich heißen');
    $first = $check('post', 1);
    T::same([true, false], [$refused(static fn () => $check('post', 1)), $refused(static fn () => $check('post', 1, 'en'))], 'eine Prüfung je Inhalt und Sprache');
    $finding($first, 'a');
    T::same([true, false], [$refused(static fn () => $finding($first, 'a')), $refused(static fn () => $finding($first, 'b'))], 'ein Fund je Fingerabdruck');
    $pdo->exec("DELETE FROM cms_accessibility_checks WHERE id = {$first}");
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_accessibility_findings'), 'mit der Prüfung gehen ihre Funde');
    $session = $viewAs(['admin_id' => 1, 'target_id' => 2]);
    $request($session, '/member/dashboard');
    $pdo->exec("DELETE FROM cms_view_as_sessions WHERE id = {$session}");
    T::same(0, (int) $one('SELECT COUNT(*) FROM cms_view_as_requests'), 'mit der Ansicht gehen ihre Aufrufe');
    $pdo->exec('DELETE FROM cms_admin_list_views');
    $pdo->exec('DELETE FROM cms_accessibility_checks');
});

T::run('Aufbewahrung des Protokolls: 180 Tage, mindestens 90, 0 unbegrenzt', static function () use ($site, $admin, $pdo, $run, $one, $viewAs, $request): void {
    foreach (['-181 days', '-400 days', '-100 days', 'now'] as $age) {
        $request($viewAs(['admin_id' => 1, 'target_id' => 2, 'started_at' => date('Y-m-d H:i:s', (int) strtotime($age))]), '/');
    }
    $state = '$rule = CMS\Services\DataRetentionService::getInstance()->getRules()["view_as_sessions"]; echo json_encode([$rule->label, $rule->days(), $rule->countDue(), $rule->settingsUrl]);';
    T::same(['Protokoll „Als Benutzer ansehen“', 180, 2, '/admin/security-audit'], $run($state), 'ohne Einstellung 180 Tage, Trockenlauf zählt die alten');
    $page = $site->request('/admin/security-audit', $admin);
    T::check($page['status'] === 200 && preg_match('/name="view_as_days"[^>]* value="180"/', $page['body']) === 1, 'Feld im Formular der Protokollfristen zeigt die Vorgabe');
    preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $token);
    $save = static function (array $fields) use ($site, $admin, &$token): array {
        $site->request('/admin/security-audit', $admin, $fields + ['csrf_token' => $token[1] ?? '', 'action' => 'save_log_retention', 'activity_log_days' => '0', 'audit_log_days' => '0']);
        $page = $site->request('/admin/security-audit', $admin);
        preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $token);

        return $page;
    };
    $save(['view_as_days' => '30']);
    T::same(['90', 90, 3], [(string) $one("SELECT option_value FROM cms_settings WHERE option_name = 'data_retention_view_as_days'"), ...array_slice($run($state), 1, 2)], 'weniger als 90 Tage wird auf 90 angehoben');
    $save([]);
    T::same(90, $run($state)[1], 'ein Formular ohne das Feld ändert die Frist nicht');
    $run('echo json_encode(CMS\Services\DataRetentionService::getInstance()->saveLogRetentionDays(["activity_log" => 0, "audit_log" => 0]));');
    T::same(90, $run($state)[1], 'ein Aufruf mit den beiden bisherigen Fristen auch nicht');
    $save(['view_as_days' => '0']);
    T::same([0, 0], array_slice($run($state), 1, 2), '0: unbegrenzt');
    $save(['view_as_days' => '180']);
    T::same(['count' => 2, 'error' => false], $run('echo json_encode(CMS\Services\DataRetentionService::getInstance()->runRule("view_as_sessions"));'), 'gelöscht');
    T::same([2, 2], [(int) $one('SELECT COUNT(*) FROM cms_view_as_sessions'), (int) $one('SELECT COUNT(*) FROM cms_view_as_requests')], 'neue Ansichten bleiben samt Aufrufen');
    T::check(array_key_exists('view_as_sessions', $run('CMS\Services\FeatureHooks\Registry::register(); echo json_encode(CMS\Services\DataRetentionService::getInstance()->run());')), 'der Tageslauf führt die Regel aus');
    $pdo->exec('DELETE FROM cms_view_as_sessions');
});

T::run('T454-02 Auskunft und Löschung des Kontos', static function () use ($site, $pdo, $run, $all, $one, $text, $view, $viewAs, $request, $check, $finding): void {
    $mia = $site->createUser('v35-mia', 'Passwort-123!');
    $ben = $site->createUser('v35-ben', 'Passwort-123!', 'admin');
    $view(['user_id' => $mia, 'name' => 'Meine']);
    $view(['user_id' => $mia, 'name' => 'Für alle', 'is_shared' => 1]);
    $view(['user_id' => $ben, 'name' => 'Fremd']);
    $seen = $viewAs(['admin_id' => $ben, 'admin_name' => 'Ben Beispiel', 'target_id' => $mia, 'ended_at' => '2026-12-01 10:05:00', 'end_reason' => 'button']);
    $request($seen, '/member/dashboard');
    $request($seen, '/member/…', 'blocked');
    $own = $viewAs(['admin_id' => $mia, 'admin_name' => 'Mia Muster', 'target_id' => 1, 'reason' => 'Grund zu einer anderen Person']);
    $request($own, '/member/favorites');
    $other = $viewAs(['admin_id' => $ben, 'target_id' => 1, 'reason' => 'Fremde Ansicht']);
    $content = $check('post', 1);
    $hidden = $finding($content, 'x', ['ignored_at' => '2026-12-01 10:00:00', 'ignored_by' => $mia, 'ignore_reason' => 'false-positive']);

    $export = $run('$db = CMS\Database::instance(); echo json_encode(CMS\Services\UserDataExporter::collect($db->getPdo(), "cms_", ' . $mia . '));');
    T::same(['Für alle', 'Meine'], array_column($export['admin_list_views'] ?? [], 'name'), 'eigene Listenansichten');
    T::same([['viewed_by' => 'Administrator', 'started_at' => '2026-12-01 10:00:00', 'ended_at' => '2026-12-01 10:05:00', 'reason' => 'Meldung zu einer Seite', 'requests' => [
        ['requested_at' => '2026-12-01 10:01:00', 'path' => '/member/…', 'result' => 'blocked'], ['requested_at' => '2026-12-01 10:01:00', 'path' => '/member/dashboard', 'result' => 'allowed']]]],
        $export['view_as_sessions'] ?? null, 'Ansichten des eigenen Kontos mit Zeit, Grund und Wegen');
    T::same([['started_at' => '2026-12-01 10:00:00', 'ended_at' => null]], $export['view_as_started'] ?? null, 'selbst gestartete Ansicht nur mit Zeit');
    T::check(!preg_match('/Ben Beispiel|Grund zu einer anderen|Fremde Ansicht|Fremd"/u', (string) json_encode($export, JSON_UNESCAPED_UNICODE)), 'kein Name des Admins und nichts über andere Konten');
    $limited = $run('$db = CMS\Database::instance(); echo json_encode(CMS\Services\UserDataExporter::collect($db->getPdo(), "cms_", ' . $mia . ', "", 1));');
    T::same([1, true], [count($limited['view_as_sessions'][0]['requests'] ?? []), in_array('view_as_sessions', $limited['_truncated'] ?? [], true)], 'Zeilengrenze gilt auch hier und wird genannt');

    // Der Löschschritt für die Ansichten scheitert: Die Tabellen sind in diesem Augenblick nicht erreichbar.
    $pdo->exec('RENAME TABLE cms_admin_list_views TO cms_weg_a, cms_view_as_sessions TO cms_weg_b');
    $pdo->exec("DELETE FROM cms_users WHERE id = {$mia}");
    $result = $run('$db = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS); echo json_encode(CMS\Services\UserDataEraser::erase($db, "cms_", ' . $mia . '));');
    $pdo->exec('RENAME TABLE cms_weg_a TO cms_admin_list_views, cms_weg_b TO cms_view_as_sessions');
    T::same([1, false, false], [$result['accessibility_findings'] ?? null, isset($result['admin_list_views']), isset($result['view_as_sessions'])], 'die übrigen Schritte laufen weiter');
    T::same([null, '2026-12-01 10:00:00', 'false-positive'], $text($all("SELECT ignored_by, ignored_at, ignore_reason FROM cms_accessibility_findings WHERE id = {$hidden}"))[0], 'Fund bleibt ausgeblendet, ohne das Konto');
    T::same(2, (int) $one("SELECT COUNT(*) FROM cms_admin_list_views WHERE user_id = {$mia}"), 'Ansichten stehen noch da');

    $run('CMS\Services\FeatureHooks\Registry::register(); CMS\Hooks::doAction("cms_cron_daily"); echo json_encode(true);');
    T::same([[null, 'Für alle', '1'], [(string) $ben, 'Fremd', '0']], $text($all('SELECT user_id, name, is_shared FROM cms_admin_list_views ORDER BY id')), 'Tageslauf: private Ansicht gelöscht, geteilte ohne Konto behalten');
    T::same([[(string) $ben, 'Ben Beispiel', null, ''], [null, 'Gelöschtes Konto', '1', 'Grund zu einer anderen Person'], [(string) $ben, 'Anna Admin', '1', 'Fremde Ansicht']],
        $text($all('SELECT admin_id, admin_name, target_id, reason FROM cms_view_as_sessions ORDER BY id')), 'Protokoll: beim angesehenen Konto entfallen Bezug und Grund, beim Admin Bezug und Name');
    T::same(3, (int) $one('SELECT COUNT(*) FROM cms_view_as_requests'), 'die Aufrufe bleiben');

    $erased = $run('$db = CMS\Database::instance(); echo json_encode([CMS\Services\UserDataEraser::erase($db->getPdo(), "cms_", ' . $ben . '), CMS\Services\UserDataEraser::eraseRemovedAccounts($db->getPdo(), "cms_")]);');
    T::same([1, 2, []], [$erased[0]['admin_list_views'] ?? null, $erased[0]['view_as_sessions'] ?? null, $erased[1]], 'ohne Störung löscht schon der erste Schritt, für den Tageslauf bleibt nichts');
    $pdo->exec('DELETE FROM cms_view_as_sessions');
    $pdo->exec('DELETE FROM cms_admin_list_views');
    $pdo->exec('DELETE FROM cms_accessibility_checks');
});

T::run('Sicherung enthält die neuen Tabellen', static function () use ($run, $view): void {
    $view(['user_id' => 1, 'name' => 'Aus der Sicherung']);
    $dump = $run('ob_start(); CMS\Services\BackupService::getInstance()->createDatabaseBackup(); ob_end_clean();
        $text = ""; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH . "backups", FilesystemIterator::SKIP_DOTS)) as $file) { if (str_contains($file->getFilename(), ".sql")) { $text .= str_ends_with($file->getFilename(), ".gz") ? implode("", gzfile($file->getPathname())) : file_get_contents($file->getPathname()); } }
        echo json_encode([array_values(array_filter(CMS\SchemaManager::FEATURE_TABLES_V35, static fn (string $table): bool => !str_contains($text, "cms_" . $table))), str_contains($text, "Aus der Sicherung")]);');
    T::same([[], true], $dump, 'Struktur und Zeilen');
});

T::run('Ältere Sicherung eingespielt: nichts gehört einem fremden Konto oder Inhalt', static function () use ($site, $pdo, $all, $one, $text, $insert, $view, $viewAs, $request, $check, $finding, $clearCache, $marker): void {
    $pdo->exec('DELETE FROM cms_admin_list_views');
    $later = $site->createUser('v35-spaeter', 'Passwort-123!');
    $post = static fn (string $slug): int => $insert('posts', ['title' => $slug, 'slug' => $slug, 'content' => 'Text', 'status' => 'published', 'author_id' => 1]);
    [$old, $new] = [$post('alt'), $post('neu')];
    $view(['user_id' => $later, 'name' => 'Privat']);
    $view(['user_id' => $later, 'name' => 'Geteilt', 'is_shared' => 1]);
    $view(['user_id' => 1, 'name' => 'Bleibt']);
    $request($viewAs(['admin_id' => 1, 'target_id' => $later]), '/member/dashboard');
    $finding($kept = $check('post', $old), 'a', ['ignored_at' => '2026-12-01 10:00:00', 'ignored_by' => $later]);
    $finding($check('post', $new), 'b');
    $finding($check('eigene-art', 99), 'c');
    // Die Sicherung kennt Konto und Beitrag noch nicht; die Tabellen von v35 stehen nicht darin und bleiben.
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec("DELETE FROM cms_users WHERE id = {$later}");
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$new}");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $marker('v34');
    $clearCache();
    T::same(200, $site->request('/')['status'], 'die Website lädt');
    T::same([[null, 'Geteilt'], ['1', 'Bleibt']], $text($all('SELECT user_id, name FROM cms_admin_list_views ORDER BY id')), 'private Ansicht ohne Konto weg, geteilte ohne Konto behalten');
    T::same([['1', null, '']], $text($all('SELECT admin_id, target_id, reason FROM cms_view_as_sessions')), 'Protokoll nennt kein Konto, das es nicht gibt');
    T::same([['post', (string) $old, null], ['eigene-art', '99', null]], $text($all('SELECT c.source_type, c.source_id, f.ignored_by FROM cms_accessibility_checks c INNER JOIN cms_accessibility_findings f ON f.check_id = c.id ORDER BY c.id')), 'Prüfstand nur für vorhandene Inhalte; unbekannte Arten bleiben');
    T::same($kept, (int) $one("SELECT id FROM cms_accessibility_checks WHERE source_type = 'post'"), 'und zwar derselbe');
});

T::run('Rechte: Vorgaben, Rollenverwaltung, Registrierung', static function () use ($site, $run, $admin): void {
    $rights = var_export(V35_RIGHTS, true);
    $granted = $run('$out = []; foreach (cms_get_default_role_definitions() as $role => $definition) { $out[$role] = array_values(array_filter(' . $rights . ', static fn (string $right): bool => !empty($definition["capabilities"][$right]))); } echo json_encode(array_filter($out));');
    T::same(['admin' => V35_RIGHTS], $granted, 'nur die Rolle Admin');
    $site->grant('editor', 'pages.view');
    T::same([false, false], $run('$rights = cms_load_role_capabilities("editor"); echo json_encode(array_map(static fn (string $right): bool => !empty($rights[$right]), ' . $rights . '));'), 'gespeicherte Matrix nach einem Update: keine andere Rolle bekommt sie');
    $blocked = $run('$class = new ReflectionClass(CMS\Services\UserService::class); echo json_encode([in_array("lists.share", $class->getConstant("REGISTRATION_BLOCKED_CAPABILITIES"), true), in_array("users.", $class->getConstant("REGISTRATION_BLOCKED_PREFIXES"), true)]);');
    T::same([true, true], $blocked, 'Rollen mit diesen Rechten sind für die Registrierung gesperrt');
    $page = $site->request('/admin/roles', $admin);
    $missing = array_values(array_filter([...V35_RIGHTS, 'Listenansichten teilen', 'Als Benutzer ansehen', 'Wirkt nur bei der Rolle Administrator'], static fn (string $label): bool => !str_contains($page['body'], $label)));
    T::same([200, []], [$page['status'], $missing], 'Rollenverwaltung zeigt Rechte mit Bezeichnung und Erläuterung');
});

T::run('Update von v25: alle Tabellen in einem Lauf', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored, $drop): void {
    $fresh = $structure();
    $drop();
    foreach ([...array_reverse(SchemaManager::FEATURE_TABLES_V34), ...SchemaManager::FEATURE_TABLES_V33, ...SchemaManager::FEATURE_TABLES_V32, ...SchemaManager::FEATURE_TABLES_V31, ...SchemaManager::FEATURE_TABLES_V30] as $table) {
        $pdo->exec("DROP TABLE IF EXISTS cms_{$table}");
    }
    $marker('v25');
    $clearCache();
    T::same(200, $site->request('/')['status'], 'die Website lädt');
    T::same([$fresh, SchemaManager::SCHEMA_VERSION], [$structure(), $stored()], 'vollständige Struktur und aktuelle Marke');
});

$site->stop();
T::finish('schema-v35');
