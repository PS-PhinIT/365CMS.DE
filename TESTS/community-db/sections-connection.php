<?php
/**
 * Abschnitte zur Verbindung von `CMS\Database` (Audit AP-10, Nachtrag 13.12.2026): langlaufende Prozesse wie Cron und
 * Warteschlange. Jeder Fall läuft in einem eigenen PHP-Prozess mit `Database::connect()` (ohne Schema), damit Zeitzone und
 * Verbindung frisch sind.
 *
 *  conn-timezone   INFO-4: Ändert sich der PHP-Versatz während der Laufzeit (Zeitumstellung, nachgestellt mit `Etc/GMT-1` →
 *                  `Etc/GMT-2`), setzt die nächste Anweisung die Sitzungszone neu; NOW() bleibt die PHP-Ortszeit. Eine von
 *                  anderer Stelle gesetzte Zone (Datenbank-Sicherung: `+00:00`) bleibt unangetastet.
 *                  INFO-5: Zonen über +13:00 (Pacific/Kiritimati +14:00, Pacific/Chatham +13:45 im Südsommer): MySQL nimmt den
 *                  Versatz, MariaDB die benannte Zone (mit Zeitzonentabellen) oder den nächsten zulässigen Versatz +13:00 mit
 *                  ausgewiesener Abweichung (`sessionTimeZoneDeviation()`) und einem Eintrag im Fehlerprotokoll.
 *  conn-reconnect  10.8: `wait_timeout` überschritten (5 s mit 6 s Pause: Prüfung nach Leerlauf; 2 s mit 3 s Pause: Fehler
 *                  der Anweisung, einmal neu) und Verbindung per `KILL` getrennt:
 *                  die nächste Anweisung baut außerhalb einer Transaktion eine neue Verbindung auf (ohne PHP-Warnung bei der
 *                  Prüfung nach Leerlauf); in einer Transaktion bleibt der Fehler sichtbar (kein stilles Weiterschreiben).
 *
 * Geladen von `run.php` (nutzt `cdbSection()`).
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

/** Führt `$body` (PHP-Code mit `$db` = verbundene `CMS\Database`, `$out` = Ergebnis-Array) in einem eigenen Prozess aus. */
function cdbConnectionProbe(string $databaseName, string $zone, string $body): array
{
    $script = sys_get_temp_dir() . '/cms-conn-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '.php';
    $log = $script . '.log';
    $root = dirname(__DIR__, 2);
    file_put_contents($script, <<<PHP
        <?php
        declare(strict_types=1);
        define('ABSPATH', '{$root}/CMS/');
        define('CMS_DEBUG', false);
        define('DB_HOST', (string) getenv('CMS_TEST_DB_HOST'));
        define('DB_USER', (string) getenv('CMS_TEST_DB_USER'));
        define('DB_PASS', (string) getenv('CMS_TEST_DB_PASS'));
        define('DB_NAME', '{$databaseName}');
        define('DB_CHARSET', 'utf8mb4');
        define('DB_PREFIX', 'cms_');
        ini_set('error_log', '{$log}');
        date_default_timezone_set('{$zone}');
        spl_autoload_register(static function (string \$class): void {
            if (str_starts_with(\$class, 'CMS\\\\')) {
                \$file = '{$root}/CMS/core/' . str_replace('\\\\', '/', substr(\$class, 4)) . '.php';
                if (is_file(\$file)) {
                    require \$file;
                }
            }
        });
        \$warnings = [];
        set_error_handler(static function (int \$no, string \$message) use (&\$warnings): bool {
            if ((error_reporting() & \$no) !== 0) {
                \$warnings[] = \$message;
            }

            return true;
        });
        \$reflection = new ReflectionClass(CMS\\Database::class);
        \$db = \$reflection->newInstanceWithoutConstructor();
        \$reflection->getMethod('connect')->invoke(\$db);
        \$admin = static fn (): PDO => new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        \$zoneNow = static fn (): array => [(string) \$db->get_var('SELECT @@session.time_zone'), (int) \$db->get_var('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())'), intdiv((int) date('Z'), 60)];
        \$out = [];
        {$body}
        \$out['warnings'] = \$warnings;
        echo json_encode(\$out);
        PHP);
    try {
        $lines = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $lines);
        $result = json_decode((string) end($lines), true);
        $result = is_array($result) ? $result : ['raw' => implode("\n", $lines)];
        $result['log'] = is_file($log) ? (string) file_get_contents($log) : '';

        return $result;
    } finally {
        @unlink($script);
        @unlink($log);
    }
}

cdbSection('conn-timezone', 'conn-timezone: Sitzungszone folgt dem PHP-Versatz über eine Zeitumstellung (INFO-4) und Zonen über +13:00 (INFO-5)', static function (): void {
    $db = MariaDbTestDatabase::create();
    try {
        $r = cdbConnectionProbe($db->databaseName, 'Etc/GMT-1', <<<'PHP'
            $out['start'] = $zoneNow();
            date_default_timezone_set('Etc/GMT-2');
            $out['after_switch'] = $zoneNow();
            $db->getPdo()->exec("SET time_zone = '+00:00'");
            date_default_timezone_set('Etc/GMT-3');
            $out['foreign_zone_kept'] = $zoneNow();
            PHP);
        T::same(['+01:00', 60, 60], $r['start'] ?? $r, 'Start: Sitzungszone = date(\'P\') = +01:00');
        T::same(['+02:00', 120, 120], $r['after_switch'] ?? $r, 'nach der Umstellung (PHP +02:00): nächste Anweisung setzt +02:00, NOW() = PHP-Ortszeit');
        T::same(['+00:00', 0, 180], $r['foreign_zone_kept'] ?? $r, 'eine von anderer Stelle gesetzte Zone (Sicherung: +00:00) bleibt bei der nächsten Umstellung');
        T::same([], $r['warnings'] ?? ['?'], 'keine PHP-Warnung');

        $mariadb = str_contains((string) $db->getPdo()->query('SELECT VERSION()')->fetchColumn(), 'MariaDB');
        $named = true;
        try {
            $db->connection()->exec("SET time_zone = 'Pacific/Kiritimati'");
        } catch (\PDOException) {
            $named = false;
        }
        foreach (['Pacific/Kiritimati', 'Pacific/Chatham'] as $zone) {
            $r = cdbConnectionProbe($db->databaseName, $zone, <<<'PHP'
                $out['zone'] = $zoneNow();
                $out['deviation'] = $db->sessionTimeZoneDeviation();
                $out['offset'] = date('P');
                PHP);
            [$sessionZone, $diff, $php] = $r['zone'] ?? ['', 0, 0];
            $over = $php > 780;
            if (!$mariadb || !$over) {
                T::same([$r['offset'] ?? '', $php, 0], [$sessionZone, $diff, $r['deviation'] ?? -1], "{$zone} ({$r['offset']}): Versatz vom Server angenommen, keine Abweichung");
            } elseif ($named) {
                T::same([$zone, $php, 0], [$sessionZone, $diff, $r['deviation'] ?? -1], "{$zone} ({$r['offset']}, MariaDB mit Zeitzonentabellen): benannte Zone, NOW() = PHP-Ortszeit");
            } else {
                T::same(['+13:00', 780, $php - 780], [$sessionZone, $diff, $r['deviation'] ?? -1], "{$zone} ({$r['offset']}, MariaDB ohne Zeitzonentabellen): nächster zulässiger Versatz +13:00, Abweichung ausgewiesen");
                T::check(str_contains((string) $r['log'], 'vom Server abgelehnt, +13:00 gesetzt'), "{$zone}: Abweichung steht im Fehlerprotokoll", (string) $r['log']);
                T::info("{$zone}: MariaDB ohne Zeitzonentabellen, NOW() weicht " . ($php - 780) . ' Minuten ab (vorher: Zone des Servers, ' . $php . ' Minuten bei UTC)');
            }
            T::same([], $r['warnings'] ?? ['?'], "{$zone}: keine PHP-Warnung");
        }
        if ($mariadb) {
            T::info('MariaDB ' . ($named ? 'mit' : 'ohne') . ' Zeitzonentabellen geprüft');
        }
    } finally {
        $db->dispose();
    }
});

cdbSection('conn-reconnect', 'conn-reconnect: wait_timeout und KILL außerhalb einer Transaktion → neue Verbindung, in einer Transaktion → Fehler bleibt (10.8)', static function (): void {
    $db = MariaDbTestDatabase::create();
    $db->getPdo()->exec('CREATE TABLE cdb_conn (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, v INT NOT NULL) ENGINE=InnoDB');
    try {
        $r = cdbConnectionProbe($db->databaseName, 'Europe/Berlin', <<<'PHP'
            // Leerlauf über der Prüfschwelle (5 s): Prüfung vor der Anweisung, neue Verbindung ohne Fehler und ohne Warnung.
            $first = (int) $db->get_var('SELECT CONNECTION_ID()');
            $db->getPdo()->exec('SET SESSION wait_timeout = 5');
            sleep(6);
            try {
                $second = (int) $db->get_var('SELECT CONNECTION_ID()');
                $out['idle'] = [$second !== $first && $second > 0, $zoneNow()[0] === date('P')];
            } catch (Throwable $e) {
                $out['idle'] = $e->getMessage();
            }
            $warningsAfterIdle = $warnings;
            // Leerlauf unter der Prüfschwelle, Server trennt schon nach 2 s: die Anweisung scheitert und läuft einmal neu.
            $first = (int) $db->get_var('SELECT CONNECTION_ID()');
            $db->getPdo()->exec('SET SESSION wait_timeout = 2');
            sleep(3);
            try {
                $second = (int) $db->get_var('SELECT CONNECTION_ID()');
                $out['short'] = [$second !== $first && $second > 0, $zoneNow()[0] === date('P')];
            } catch (Throwable $e) {
                $out['short'] = $e->getMessage();
            }
            $id = (int) $db->get_var('SELECT CONNECTION_ID()');
            $admin()->exec('KILL ' . $id);
            usleep(200000);
            try {
                $db->execute('INSERT INTO cdb_conn (v) VALUES (1)');
                $out['kill'] = [(int) $db->get_var('SELECT CONNECTION_ID()') !== $id, (int) $db->get_var('SELECT COUNT(*) FROM cdb_conn')];
            } catch (Throwable $e) {
                $out['kill'] = $e->getMessage();
            }
            $id = (int) $db->get_var('SELECT CONNECTION_ID()');
            $db->getPdo()->beginTransaction();
            $db->execute('INSERT INTO cdb_conn (v) VALUES (2)');
            $admin()->exec('KILL ' . $id);
            usleep(200000);
            try {
                $db->execute('INSERT INTO cdb_conn (v) VALUES (3)');
                $out['kill_in_tx'] = 'kein Fehler';
            } catch (Throwable $e) {
                $out['kill_in_tx'] = CMS\Database::isConnectionLost($e);
            }
            $out['rows_after_tx'] = (int) $admin()->query('SELECT COUNT(*) FROM cdb_conn')->fetchColumn();
            $out['warnings_idle'] = $warningsAfterIdle;
            PHP);
        T::same([true, true], $r['idle'] ?? $r, 'wait_timeout überschritten (6 s Leerlauf): Prüfung vor der Anweisung, neue Verbindung, Sitzungszone wieder gesetzt');
        T::same([], $r['warnings_idle'] ?? ['?'], 'Prüfung nach Leerlauf ohne PHP-Warnung („Packets out of order“ auf MySQL 8)');
        T::same([true, true], $r['short'] ?? $r, 'Server trennt vor der Prüfschwelle (2 s): Anweisung läuft einmal auf neuer Verbindung');
        T::same([true, 1], $r['kill'] ?? $r, 'Verbindung per KILL getrennt: Anweisung läuft auf neuer Verbindung, genau einmal geschrieben');
        T::same(true, $r['kill_in_tx'] ?? $r, 'in einer Transaktion: Verbindungsfehler wird geworfen (kein stiller Neuaufbau)');
        T::same(1, $r['rows_after_tx'] ?? -1, 'die abgebrochene Transaktion hinterlässt nichts (Zeilen 2 und 3 fehlen)');
    } finally {
        $db->dispose();
    }
});
