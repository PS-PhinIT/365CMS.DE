<?php
/**
 * Audit 4.2.0 (AP-09, Punkt 09.3, TMP-AP09-4): Ein gescheiterter Migrationsschritt bleibt sichtbar. MigrationManager::run()
 * sammelt unerwartete Fehler (failures()), schreibt sie in die Option `db_migration_failures` und löscht sie nach einem
 * fehlerfreien Lauf; DatabaseUpdateRunner::missingSchemaElements() meldet sie, das Datenbank-Update gilt damit als
 * ausstehend. Erwartete Meldungen idempotenter Schritte (Spalte existiert bereits) zählen nicht. Bisher schrieb der Lauf die
 * Zielmarke, und ein Schritt ohne Eintrag in den Integritätslisten fiel nicht mehr auf.
 * Läuft gegen SQLite im Speicher (MySQL-Upsert übersetzt), ohne MariaDB. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-09 / 09.3: gescheiterter Migrationsschritt bleibt als ausstehendes Datenbank-Update sichtbar', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    $pdo = new class ('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {
        public string $failOn = '';
        /** @var list<string> */
        public array $executed = [];

        private static function sqlite(string $sql): string
        {
            return (string) preg_replace('/ON DUPLICATE KEY UPDATE .*$/s', 'ON CONFLICT(option_name) DO UPDATE SET option_value = excluded.option_value', $sql);
        }

        public function exec(string $statement): int|false
        {
            if (str_contains($statement, 'cms_settings') && preg_match('/^\s*(INSERT|UPDATE|DELETE|SELECT|CREATE TABLE cms_settings \()/i', $statement) === 1) {
                return parent::exec(self::sqlite($statement));
            }
            $this->executed[] = $statement;
            if ($this->failOn !== '' && str_contains($statement, $this->failOn)) {
                throw new PDOException("SQLSTATE[42000]: Syntax error or access violation: 1067 Invalid default value for 'lab'");
            }
            if (str_contains($statement, 'ADD COLUMN')) {
                // Erwartete Meldung eines idempotenten Schritts: darf nicht als Fehler zählen.
                throw new PDOException("SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'x'");
            }

            return 0;
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return parent::prepare(self::sqlite($query), $options);
        }
    };
    $pdo->exec('CREATE TABLE cms_settings (option_name TEXT PRIMARY KEY, option_value TEXT, autoload INTEGER)');
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('db_schema_version', 'v26', 0)");

    $db = new class ($pdo) extends \CMS\Database {
        public function __construct(private PDO $sqlite)
        {
        }

        public function getPdo(): PDO
        {
            return $this->sqlite;
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }

        public function tableExists(string $table): bool
        {
            return $table === 'cms_settings';
        }

        public function get_col(string $query, array $params = []): array
        {
            return ['cms_settings'];
        }

        public function get_results(string $query, array $params = []): array
        {
            return [];
        }

        public function get_var(string $query, array $params = []): mixed
        {
            $stmt = $this->sqlite->prepare($query);
            $stmt->execute(array_values($params));

            return $stmt->fetchColumn();
        }
    };
    $option = static fn (string $name): string => (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = '{$name}'")->fetchColumn();
    $previousLog = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

    try {
        $manager = new \CMS\MigrationManager($db);
        T::check(method_exists($manager, 'failures'), 'MigrationManager::failures() vorhanden');
        $pdo->failOn = 'CREATE TABLE IF NOT EXISTS `cms_passkey_credentials`';
        $manager->run();
        $failures = method_exists($manager, 'failures') ? $manager->failures() : [];
        T::same(1, count($failures), 'genau der gescheiterte Schritt wird gemeldet (erwartete „Duplicate column“ zählen nicht)');
        T::check(str_contains((string) ($failures[0] ?? ''), '1067 Invalid default value'), 'Fehlertext des Schritts übernommen', (string) ($failures[0] ?? ''));
        T::same(\CMS\MigrationManager::SCHEMA_VERSION, $option('db_schema_version'), 'Schema-Marke wird geschrieben (kein erneuter Durchlauf je Request)');
        $stored = json_decode($option('db_migration_failures'), true);
        T::check(is_array($stored) && count((array) ($stored['failures'] ?? [])) === 1, 'Fehler in der Option db_migration_failures festgehalten', $option('db_migration_failures'));

        $missing = (new \CMS\DatabaseUpdateRunner($db))->missingSchemaElements();
        T::check(in_array('migration:1 Schritt(e) fehlgeschlagen', $missing, true), 'Integritätsprüfung meldet den gescheiterten Schritt', implode(', ', array_slice($missing, -3)));

        $before = count($pdo->executed);
        $manager->run();
        T::same($before, count($pdo->executed), 'gewöhnlicher Request (run() ohne force) führt die Migrationen nicht erneut aus');

        $pdo->failOn = '';
        $manager->run(true);
        T::same([], method_exists($manager, 'failures') ? $manager->failures() : ['?'], 'erzwungener Lauf ohne Fehler (Reparatur, Datenbank-Update)');
        T::same('', $option('db_migration_failures'), 'Option nach fehlerfreiem Lauf gelöscht');
        T::check(!in_array('migration:1 Schritt(e) fehlgeschlagen', (new \CMS\DatabaseUpdateRunner($db))->missingSchemaElements(), true), 'Integritätsprüfung danach ohne Eintrag');
    } finally {
        ini_set('error_log', (string) $previousLog);
    }
});
