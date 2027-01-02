<?php
/**
 * Schema v28 (Release 4.3.0, W3.0): Tabelle `alert_state`, einmaliger Update-Schritt `capabilities_v28` (Recht
 * `manage_alerts`, Übernahme von `security_alerts.last_sent`), Integritätsvertrag, Rechte-Katalog, Konto-Löschung und
 * Aufbewahrung (DOC_PLAN/v4/4.3-DATA-MODEL.md).
 *
 * Ohne Datenbank: Definition gegen die Spezifikation, Einbindung in MigrationManager/ensureFeatureSchema/DatabaseUpdateRunner,
 * AlertSchema gegen eine SQLite-Attrappe. Neuinstallation, Upgrade v25/v26/v27 → v28, Idempotenz und Reparatur gegen
 * MariaDB/MySQL prüft TESTS/schema-upgrade (optional, CMS_TEST_DB_HOST).
 *
 * Aufruf: php TESTS/schema-v28/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/schema-v27/lib.php';
T::$verbose = in_array('-v', $argv ?? [], true);

$root = dirname(__DIR__, 2) . '/CMS/';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root);
}
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = $root . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

use CMS\Database;
use CMS\SchemaManager;
use CMS\Services\Alerts\AlertSchema;

require_once $root . 'includes/functions/roles.php';

$src = static fn (string $file): string => str_replace("\r\n", "\n", (string) file_get_contents($root . $file));
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');

/** SQLite-Attrappe von Database (wie TESTS/schema-v27): settings, role_permissions und auf Wunsch alert_state. */
function v28Database(bool $withAlertState = true): Database
{
    return new class ($withAlertState) extends Database {
        public PDO $sqlite;

        public function __construct(bool $withAlertState)
        {
            $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->sqlite->exec('CREATE TABLE cms_settings (id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT UNIQUE, option_value TEXT, autoload INTEGER DEFAULT 1)');
            $this->sqlite->exec('CREATE TABLE cms_role_permissions (id INTEGER PRIMARY KEY AUTOINCREMENT, role TEXT, capability TEXT, granted INTEGER DEFAULT 0, UNIQUE (role, capability))');
            if ($withAlertState) {
                $this->sqlite->exec('CREATE TABLE cms_alert_state (alert_key TEXT PRIMARY KEY, source TEXT, severity TEXT, title TEXT, message TEXT, context_json TEXT,
                    first_raised_at TEXT NOT NULL, last_raised_at TEXT NOT NULL, last_sent_at TEXT, last_channels TEXT, occurrences INTEGER, suppressed_count INTEGER,
                    acknowledged_at TEXT, acknowledged_by INTEGER, resolved_at TEXT)');
            }
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            $sql = str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql);
            $sql = str_replace('ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', 'ON CONFLICT(option_name) DO UPDATE SET option_value = excluded.option_value', $sql);
            $stmt = $this->sqlite->prepare($sql);
            $stmt->execute(array_values($params));

            return $stmt;
        }

        public function get_var(string $query, array $params = []): mixed
        {
            $value = $this->execute($query, $params)->fetchColumn();

            return $value === false ? null : $value;
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }

        public function tableExists(string $table): bool
        {
            return (int) $this->sqlite->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = " . $this->sqlite->quote($table))->fetchColumn() > 0;
        }
    };
}

T::run('Versionsstand', static function (): void {
    // Seit 4.3.6 (Schema v29) steht die Marke höher; v28 bleibt Teil des Schemas (nur hinzufügende Schritte danach).
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '28', '>='), 'SchemaManager::SCHEMA_VERSION ist mindestens v28', SchemaManager::SCHEMA_VERSION);
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
});

T::run('Tabelle alert_state', static function () use ($queries): void {
    T::same(['alert_state'], SchemaManager::FEATURE_TABLES_V28, 'FEATURE_TABLES_V28 enthält genau alert_state');
    // Spätere Schema-Versionen hängen ihre Tabellen an (FEATURE_TABLES_V29 bis FEATURE_TABLES_V38); alert_state steht direkt vor ihnen.
    $later = [];
    foreach (['V29', 'V30', 'V31', 'V32', 'V33', 'V34', 'V35', 'V37', 'V38'] as $version) {
        $constant = SchemaManager::class . '::FEATURE_TABLES_' . $version;
        $later = [...$later, ...(defined($constant) ? constant($constant) : [])];
    }
    T::same(119 + count($later), count($queries), '119 Tabellendefinitionen bis v28 (118 bis v27 + 1), dazu die späterer Versionen');
    T::same(['alert_state', ...$later], array_slice(array_keys($queries), 118), 'Definition steht nach den 118 Tabellen bis v27, vor denen späterer Versionen');
    $sql = (string) ($queries['alert_state'] ?? '');
    T::check(str_contains($sql, 'CREATE TABLE IF NOT EXISTS cms_alert_state ('), 'idempotentes CREATE mit Präfix');
    T::check(str_contains($sql, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'), 'InnoDB, utf8mb4, feste Kollation');
    T::check(!preg_match('/FOREIGN\s+KEY|REFERENCES\s/i', $sql), 'keine Fremdschlüssel (acknowledged_by ohne Bezug, DATA-MODEL)');
    T::check(!preg_match('/\bJSON\b(?!_)/i', $sql), 'kein Spaltentyp JSON (context_json ist LONGTEXT)');

    $parsed = v27ParseCreate($sql);
    // Spezifikation DOC_PLAN/v4/4.3-DATA-MODEL.md: Name, Typ, NULL erlaubt, Default.
    $expected = [
        ['alert_key', 'varchar(120)', 'NO', null],
        ['source', 'varchar(40)', 'NO', 'system'],
        ['severity', 'varchar(10)', 'NO', 'warning'],
        ['title', 'varchar(150)', 'NO', ''],
        ['message', 'text', 'YES', null],
        ['context_json', 'longtext', 'YES', null],
        ['first_raised_at', 'datetime', 'NO', null],
        ['last_raised_at', 'datetime', 'NO', null],
        ['last_sent_at', 'datetime', 'YES', null],
        ['last_channels', 'varchar(60)', 'YES', null],
        ['occurrences', 'int unsigned', 'NO', '1'],
        ['suppressed_count', 'int unsigned', 'NO', '0'],
        ['acknowledged_at', 'datetime', 'YES', null],
        ['acknowledged_by', 'int unsigned', 'YES', null],
        ['resolved_at', 'datetime', 'YES', null],
    ];
    T::same($expected, array_map(static fn (array $c): array => [$c[0], $c[1], $c[2], $c[3]], $parsed['columns']), 'Spalten, Typen, NULL und Defaults wie DATA-MODEL.md');
    T::same(['alert_key'], $parsed['primary'], 'Primärschlüssel alert_key');
    T::same(['idx_open' => ['unique' => false, 'columns' => ['resolved_at', 'severity', 'last_raised_at']], 'idx_source' => ['unique' => false, 'columns' => ['source', 'last_raised_at']]], $parsed['indexes'], 'Indizes idx_open und idx_source');
    T::same([], $parsed['unclassified'], 'keine weiteren Zeilen im Rumpf');
});

T::run('Integritätsvertrag', static function () use ($queries, $src): void {
    $parsed = v27ParseCreate((string) $queries['alert_state']);
    T::same(array_column($parsed['columns'], 0), SchemaManager::REQUIRED_COLUMNS['alert_state'] ?? null, 'REQUIRED_COLUMNS nennt alle Spalten von alert_state');
    T::same(['idx_open' => ['resolved_at', 'severity', 'last_raised_at'], 'idx_source' => ['source', 'last_raised_at']], SchemaManager::REQUIRED_INDEXES['alert_state'] ?? null, 'REQUIRED_INDEXES nennt beide Indizes');
    T::check(!isset(SchemaManager::REQUIRED_COLUMN_DEFINITIONS['alert_state']), 'keine Kommentar-/Kollationsvorgabe (nur notifications)');

    $migration = $src('core/MigrationManager.php');
    $schema = $src('core/SchemaManager.php');
    $runner = $src('core/DatabaseUpdateRunner.php');
    // Spätere Versionen hängen ihre Liste an (v29: `, SchemaManager::FEATURE_TABLES_V29`).
    T::check(preg_match('/SchemaManager::FEATURE_TABLES_V27, SchemaManager::FEATURE_TABLES_V28(?:, SchemaManager::FEATURE_TABLES_V\d+)*\) as \$featureTable/', $migration) === 1, 'Update legt alert_state über dieselbe Definition an');
    T::check(preg_match('/self::FEATURE_TABLES_V27, self::FEATURE_TABLES_V28(?:, self::FEATURE_TABLES_V\d+)*\) as \$table\b/', $schema) === 1, 'Laufzeitprüfung legt alert_state über dieselbe Definition an');
    T::check(preg_match('/SchemaManager::FEATURE_TABLES_V28(?:, SchemaManager::FEATURE_TABLES_V\d+)*, array_keys\(SchemaManager::REQUIRED_COLUMNS\)/', $runner) === 1, 'Datenbank-Update prüft die Tabelle');
    T::check(str_contains($runner, "'option:' . \\CMS\\Services\\Alerts\\AlertSchema::MARKER"), 'Datenbank-Update meldet einen fehlenden Marker capabilities_v28');
    T::check(str_contains($migration, '\\CMS\\Services\\Alerts\\AlertSchema::migrate($this->db);') && str_contains($schema, '\\CMS\\Services\\Alerts\\AlertSchema::migrate($this->db);'), 'MigrationManager und ensureFeatureSchema führen capabilities_v28 aus');
    T::check(strpos($migration, 'AlertSchema::migrate') > strpos($migration, 'CommunityCapabilities::migrate') && strpos($migration, 'AlertSchema::migrate') < strpos($migration, '$this->saveVersion(self::SCHEMA_VERSION);'), 'MigrationManager: nach capabilities_v27, vor dem Schreiben der Marke');
    T::check(strpos($migration, 'AlertSchema::migrate') > strpos($migration, 'foreach ($migrations as $sql)'), 'MigrationManager: erst nach dem Anlegen der Tabellen');
    T::check(str_contains($migration, "error_log('MigrationManager: capabilities_v28: '"), 'MigrationManager protokolliert Fehler des Schritts');
    $alertSchema = $src('core/Services/Alerts/AlertSchema.php');
    T::check(!str_contains($alertSchema, 'Database::instance()'), 'AlertSchema nutzt nur die übergebene Verbindung (DB-410-02)');
    T::check(strpos($alertSchema, 'takeOverSecurityLastSent($db') < strpos($alertSchema, '[self::MARKER, gmdate'), 'der Marker wird erst nach Vergabe und Übernahme geschrieben');
});

T::run('capabilities_v28: Vergabe, Übernahme, Marker, Idempotenz (SQLite)', static function (): void {
    $db = v28Database();
    $db->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('security_alerts.last_sent', ?, 0)", ['json:' . json_encode([
        'bruteforce' => ['sent_at' => '2026-12-01 10:15:00', 'count' => 40, 'queued' => true],
        'firewall' => ['sent_at' => '2026-02-30 10:00:00', 'count' => 3],
        'antispam' => 'kaputt',
        'unbekannt' => ['sent_at' => '2026-12-01 10:15:00'],
    ])]);
    $db->execute("INSERT INTO cms_role_permissions (role, capability, granted) VALUES ('editor', 'manage_alerts', 0)");
    $result = AlertSchema::migrate($db, 'Europe/Berlin');
    T::same(['granted' => [['admin', 'manage_alerts']], 'taken_over' => ['security.bruteforce']], $result, 'admin erhält manage_alerts; übernommen nur der gültige Eintrag einer bekannten Art');
    T::same('2026-12-01 09:15:00', $db->get_var("SELECT last_sent_at FROM cms_alert_state WHERE alert_key = 'security.bruteforce'"), 'Zeitpunkt in UTC');
    T::same('2026-12-01 09:15:00', $db->get_var("SELECT resolved_at FROM cms_alert_state WHERE alert_key = 'security.bruteforce'"), 'entwarnt (kein offener Alarm nach dem Update)');
    T::same('0', (string) $db->get_var("SELECT granted FROM cms_role_permissions WHERE role = 'editor' AND capability = 'manage_alerts'"), 'vorhandener Entzug bleibt');
    T::same(1, (int) $db->get_var("SELECT COUNT(*) FROM cms_settings WHERE option_name = 'capabilities_v28'"), 'Marker gesetzt');
    $db->execute("DELETE FROM cms_role_permissions WHERE role = 'admin' AND capability = 'manage_alerts'");
    $db->execute("DELETE FROM cms_alert_state WHERE alert_key = 'security.bruteforce'");
    T::same(['granted' => [], 'taken_over' => []], AlertSchema::migrate($db, 'Europe/Berlin'), 'zweiter Lauf: nichts (Marker)');
    T::same(0, (int) $db->get_var("SELECT COUNT(*) FROM cms_role_permissions WHERE role = 'admin' AND capability = 'manage_alerts'"), 'mit Marker: entfernte Zeile des Rechts kommt nicht zurück');
    T::same(0, (int) $db->get_var("SELECT COUNT(*) FROM cms_alert_state"), 'mit Marker: gelöschte Übernahme (etwa durch die Aufbewahrung) kommt nicht zurück');
    $db->execute("INSERT INTO cms_role_permissions (role, capability, granted) VALUES ('admin', 'manage_alerts', 1)");
    AlertSchema::takeOverSecurityLastSent($db, 'Europe/Berlin');

    $db->execute("DELETE FROM cms_settings WHERE option_name = 'capabilities_v28'");
    $db->execute("UPDATE cms_alert_state SET occurrences = 9 WHERE alert_key = 'security.bruteforce'");
    T::same(['granted' => [], 'taken_over' => []], AlertSchema::migrate($db, 'Europe/Berlin'), 'ohne Marker: Recht und Zeile schon vorhanden, nichts Neues');
    T::same('9', (string) $db->get_var("SELECT occurrences FROM cms_alert_state WHERE alert_key = 'security.bruteforce'"), 'vorhandene Zeile wird nicht überschrieben');

    $plain = v28Database();
    $plain->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('security_alerts.last_sent', ?, 0)", [json_encode(['firewall' => ['sent_at' => '2026-07-01 08:00:00']])]);
    T::same(['security.firewall'], AlertSchema::migrate($plain, 'UTC')['taken_over'], 'Wert ohne json:-Präfix wird ebenfalls gelesen');
    T::same('2026-07-01 08:00:00', $plain->get_var("SELECT last_sent_at FROM cms_alert_state WHERE alert_key = 'security.firewall'"), 'Zeitzone UTC: unverändert');

    $none = v28Database();
    T::same(['granted' => [['admin', 'manage_alerts']], 'taken_over' => []], AlertSchema::migrate($none, 'Europe/Berlin'), 'ohne Einstellung aus 4.2: nur das Recht');
    $badZone = v28Database();
    $badZone->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('security_alerts.last_sent', ?, 0)", ['json:' . json_encode(['bruteforce' => ['sent_at' => '2026-12-01 10:15:00']])]);
    T::same([], AlertSchema::migrate($badZone, 'Mars/Olympus')['taken_over'], 'unbekannte Zeitzone: keine Übernahme, kein Abbruch');

    $missing = v28Database(false);
    $threw = false;
    try {
        AlertSchema::migrate($missing, 'UTC');
    } catch (RuntimeException) {
        $threw = true;
    }
    T::check($threw, 'fehlende Tabelle alert_state: Ausnahme (der Aufrufer protokolliert)');
    T::same(0, (int) $missing->get_var("SELECT COUNT(*) FROM cms_settings WHERE option_name = 'capabilities_v28'"), 'ohne Tabelle bleibt der Marker offen');
    T::same(0, (int) $missing->get_var('SELECT COUNT(*) FROM cms_role_permissions'), 'ohne Tabelle wird auch das Recht nicht vergeben (nächster Lauf macht alles)');
});

T::run('Recht manage_alerts im Rollen-Katalog', static function () use ($src): void {
    T::same('manage_alerts', AlertSchema::CAPABILITY, 'Name folgt den Core-Rechten (manage_*)');
    T::same(['admin' => ['manage_alerts']], AlertSchema::DEFAULT_GRANTS, 'Standard: nur admin (D43-05)');
    T::check(str_contains($src('admin/modules/users/RolesModule.php'), "'manage_settings', 'manage_system', 'manage_alerts'],"), 'Rollenverwaltung: Gruppe Einstellungen');
    $definitions = cms_get_default_role_definitions();
    T::same(true, $definitions['admin']['capabilities']['manage_alerts'] ?? null, 'Standardrolle admin hat manage_alerts');
    foreach (['editor', 'author', 'member', 'moderator'] as $role) {
        T::check(empty($definitions[$role]['capabilities']['manage_alerts']), "{$role}: kein manage_alerts");
    }
    T::check(preg_match("/REGISTRATION_BLOCKED_CAPABILITIES = \\[[^\\]]*'manage_alerts'/s", $src('core/Services/UserService.php')) === 1, 'manage_alerts ist bei der Registrierung gesperrt');
});

T::run('Konto-Löschung und Aufbewahrung', static function (): void {
    // Seit 4.3.6 (PRIV-05) leert NULLIFY auch den Kontobezug von Statistikzeilen (Suite privacy-data); hier zählt der Eintrag für alert_state.
    T::same('acknowledged_by', \CMS\Services\UserDataEraser::NULLIFY['alert_state'] ?? null, 'UserDataEraser: acknowledged_by wird geleert, nicht gelöscht');
    T::check(!in_array('alert_state', \CMS\Services\UserDataEraser::TABLES, true), 'alert_state ist keine Lösch-Tabelle');
    if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE cms_alert_state (alert_key TEXT PRIMARY KEY, acknowledged_by INTEGER NULL, acknowledged_at TEXT NULL)');
        $pdo->exec("INSERT INTO cms_alert_state VALUES ('a.one', 7, '2026-12-01 10:00:00'), ('a.two', 8, '2026-12-01 10:00:00'), ('a.three', NULL, NULL)");
        $result = \CMS\Services\UserDataEraser::erase($pdo, 'cms_', 7);
        T::same(1, $result['alert_state'] ?? null, 'eine Zeile geändert');
        T::same([['a.one', null, '2026-12-01 10:00:00'], ['a.three', null, null], ['a.two', 8, '2026-12-01 10:00:00']], array_map(static fn (array $r): array => [$r[0], $r[1] === null ? null : (int) $r[1], $r[2]], $pdo->query('SELECT alert_key, acknowledged_by, acknowledged_at FROM cms_alert_state ORDER BY alert_key')->fetchAll(PDO::FETCH_NUM)), 'Konto 7: Bezug entfernt, Zeile und Zeitpunkt bleiben; Konto 8 unverändert');
        T::check(!array_key_exists('alert_state', \CMS\Services\UserDataEraser::erase(new PDO('sqlite::memory:'), 'cms_', 7)), 'fehlende Tabelle (vor v28): kein Abbruch, fehlt im Ergebnis');
    } else {
        T::info('pdo_sqlite fehlt: Löschprüfung übersprungen');
    }

    T::same(90, \CMS\Services\DataRetentionService::DEFAULT_RETENTION_DAYS['alert_state'] ?? null, 'Aufbewahrung: entwarnte Alarme 90 Tage');
    $columns = (new ReflectionClass(\CMS\Services\DataRetentionService::class))->getConstant('TABLE_DATE_COLUMNS');
    T::same('resolved_at', $columns['alert_state'] ?? null, 'Datumsspalte resolved_at (offene Alarme mit NULL bleiben)');
});

T::run('Doku', static function () use ($root, $queries): void {
    $doc = (string) file_get_contents(dirname($root) . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)'), 'DATABASE-SCHEMA.md nennt die Tabellenzahl (119 bis v28, seit v29 mehr)');
    T::check(str_contains($doc, '`capabilities_v28`') && str_contains($doc, '`manage_alerts`') && str_contains($doc, '`security_alerts.last_sent`'), 'DATABASE-SCHEMA.md nennt Marker, Recht und Übernahme');
    $row = '';
    foreach (explode("\n", $doc) as $line) {
        if (str_starts_with($line, '| `alert_state` |')) {
            $row = $line;
        }
    }
    $cells = array_map('trim', explode('|', $row));
    T::same(implode(', ', SchemaManager::REQUIRED_COLUMNS['alert_state']), $cells[2] ?? null, 'Tabellenzeile alert_state nennt alle Spalten in Reihenfolge');
    T::same('v28', $cells[4] ?? null, 'Tabellenzeile alert_state: Schema v28');
    T::check(str_contains((string) file_get_contents(dirname($root) . '/DOC/admin/users-groups/RBAC.md'), '`manage_alerts`'), 'RBAC.md nennt manage_alerts');
});

T::finish();
