<?php
/**
 * Audit 4.2.0 (AP-18, Punkt 18.4; AP-06.7): Einspielen von Datenbank-Dumps in `BackupService` ohne Datenbank.
 * Die Zerlegung an Semikolons beachtet `Bezeichner` (Spalte `it's` ließ die Wiederherstellung mittendrin scheitern),
 * ein Dump dieses Dienstes ohne Abschlusszeile gilt als gekürzt. Den praktischen Durchlauf gegen MariaDB (Teil-Restore,
 * automatischer Rückfall, Zeitzone) prüft `TESTS/backup-restore`. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-18 / 18.4: Dump-Zerlegung mit Sonderzeichen in Bezeichnern, gekürzte Dumps', static function (): void {
    if (!extension_loaded('pdo_sqlite')) {
        T::info('übersprungen: pdo_sqlite fehlt');

        return;
    }

    $pdo = new class () extends \PDO {
        /** @var list<string> */
        public array $log = [];

        public function __construct()
        {
            parent::__construct('sqlite::memory:');
        }

        public function exec(string $statement): int|false
        {
            $this->log[] = $statement;

            return 0;
        }
    };
    $service = (new \ReflectionClass(\CMS\Services\BackupService::class))->newInstanceWithoutConstructor();
    $call = static fn (string $method, mixed ...$arguments): mixed => (new \ReflectionMethod($service, $method))->invoke($service, ...$arguments);

    $sql = "CREATE TABLE `cms_x` (`it's` INT, `semi;colon` INT, `dq\"uote` INT, `back``tick` INT, `back\\slash` INT) COMMENT 'a''b';\n"
        . "INSERT INTO `cms_x` (`it's`, `semi;colon`) VALUES ('x;y', 'O\\'Brien \\\\');\n"
        . "INSERT INTO `cms-bindestrich` VALUES (\"d;q\");\n";
    $result = $call('executeSqlStreamOnConnection', $pdo, [$sql]);
    T::same(3, count($pdo->log), 'drei Anweisungen trotz Anführungszeichen, Semikolon und Backslash in `Bezeichnern`');
    T::check(str_starts_with($pdo->log[1] ?? '', 'INSERT INTO `cms_x`') && str_ends_with($pdo->log[1] ?? '', "'O\\'Brien \\\\')"), 'zweite Anweisung vollständig');
    T::same(false, $result['unterminated'] ?? null, 'Zerlegung endet außerhalb von Zeichenketten');

    $directory = sys_get_temp_dir() . '/cms-backup-sql-' . bin2hex(random_bytes(4));
    mkdir($directory, 0700);
    $dump = "-- CMS Database Backup\n-- Database: x\n\nSET FOREIGN_KEY_CHECKS=0;\nSET time_zone = '+00:00';\n\n" . $sql . "\nSET FOREIGN_KEY_CHECKS=1;\n";
    $import = static function (string $content, string $name = 'dump.sql') use ($call, $pdo, $directory): string {
        file_put_contents($directory . '/' . $name, $content);
        $pdo->log = [];
        try {
            $call('executeSqlBackupFileOnConnection', $pdo, $directory . '/' . $name);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return '';
    };

    try {
        T::same('', $import($dump), 'vollständiger Dump wird eingespielt');
        T::same('SET FOREIGN_KEY_CHECKS=1', end($pdo->log), 'letzte Anweisung ist die Abschlusszeile');
        T::check(str_contains($import(substr($dump, 0, (int) strpos($dump, 'INSERT INTO `cms-bindestrich`'))), 'unvollständig'), 'an einer Anweisungsgrenze gekürzt: abgelehnt');
        T::check(str_contains($import(substr($dump, 0, (int) strpos($dump, 'x;y') + 2)), 'unvollständig'), 'in einer Zeichenkette gekürzt: abgelehnt');
        T::same('', $import("CREATE TABLE a (b INT);\nINSERT INTO a VALUES (1);\n"), 'fremdes SQL ohne Kopfzeile: keine Abschlusspflicht');
        T::same('', $import((string) gzencode($dump), 'dump.sql.gz'), 'gzip-Dump');
    } finally {
        array_map('unlink', glob($directory . '/*') ?: []);
        rmdir($directory);
    }

    $restore = $call('preserveSessionState', $pdo);
    $restore();
    T::same([], array_values(array_filter($pdo->log, static fn (string $s): bool => str_starts_with($s, 'SET SESSION'))), 'andere Treiber als MySQL: Sitzung unberührt');
});

T::run('AP-18 / 18.4: Dump übernimmt Zeitstempel mit DEFAULT CURRENT_TIMESTAMP (MySQL 8.0: DEFAULT_GENERATED)', static function (): void {
    // MySQL 8.0 meldet in information_schema.COLUMNS.EXTRA `DEFAULT_GENERATED` für jede Spalte mit DEFAULT CURRENT_TIMESTAMP.
    // Der Dump ließ diese Spalten als „berechnet“ aus; die Wiederherstellung setzte created_at/updated_at auf „jetzt“.
    $method = new \ReflectionMethod(\CMS\Services\BackupService::class, 'getGeneratedColumns');
    $lines = file((string) $method->getFileName()) ?: [];
    $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    $db = (object) ['sql' => $source];
    preg_match_all("/EXTRA\\s+LIKE\\s+'([^']+)'/i", $db->sql, $patterns);
    T::check($patterns[1] !== [], 'Abfrage auf EXTRA gefunden', $db->sql);
    $isGenerated = static function (string $extra) use ($patterns): bool {
        foreach ($patterns[1] as $like) {
            $regex = '/^' . str_replace(['%', '_'], ['.*', '.'], preg_quote($like, '/')) . '$/i';
            $regex = str_replace(['\\.\\*', '\\.'], ['.*', '.'], $regex);
            if (preg_match($regex, $extra) === 1) {
                return true;
            }
        }

        return false;
    };
    foreach (['VIRTUAL GENERATED', 'STORED GENERATED', 'PERSISTENT GENERATED'] as $extra) {
        T::check($isGenerated($extra), 'berechnete Spalte wird ausgelassen: ' . $extra);
    }
    foreach (['DEFAULT_GENERATED', 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP', 'on update current_timestamp()', 'auto_increment', ''] as $extra) {
        T::check(!$isGenerated($extra), 'Spalte bleibt im Dump: ' . ($extra === '' ? '(leer)' : $extra));
    }
});

T::run('AP-12 INFO-17: keine Datenbanksicherung per E-Mail (Methode entfernt)', static function (): void {
    // Vorher: emailDatabaseBackup() reihte die Mail bei aktiver Warteschlange mit dem Pfad einer temporären Datei ein und löschte
    // die Datei sofort; der Versand scheiterte später („Anhang ist nicht lesbar“). Entschieden 13.12.2026: entfernt, nicht angebunden.
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/BackupService.php');
    T::check(!str_contains($source, 'function emailDatabaseBackup(') && !str_contains($source, 'function sendEmailWithAttachment('), 'BackupService: kein Versand der Sicherung per E-Mail');
    T::check(!str_contains($source, 'queueWithAttachment(') && !str_contains($source, 'sendWithAttachment('), 'BackupService: keine Mail mit Anhang (weder direkt noch über die Warteschlange)');
});

