<?php
/**
 * 4.3.6 (AP-436-06): Präfixfilter und LIKE-Maskierung der Datenbankschicht ohne Datenbank. INJECT-01/02: Muster und exakte
 * Präfixprüfung für Tabellen dieser Installation, Erkennung fremder Tabellen in Dump-Anweisungen; INJECT-04: `cms_escape_like()`
 * mit eigenem Escape-Zeichen und der Init-Befehl der Verbindung ohne NO_BACKSLASH_ESCAPES. Das Verhalten gegen eine echte
 * Datenbank (beide Server, auch unter NO_BACKSLASH_ESCAPES) prüft die Suite `backup-restore`.
 * Wird von TESTS/functions/run.php eingebunden.
 */

declare(strict_types=1);

T::run('4.3.6 INJECT-04: cms_escape_like() mit wählbarem Escape-Zeichen', static function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/includes/functions/options-runtime.php');
    T::check(preg_match('/^function cms_escape_like\(.*?^\}$/ms', $source, $match) === 1, 'Funktion im Quelltext gefunden');
    // Unter eigenem Namen laden: andere Teile dieser Suite dürfen die echte Funktion selbst einbinden.
    if (!function_exists('cms436_escape_like')) {
        eval(str_replace('function cms_escape_like(', 'function cms436_escape_like(', $match[0] ?? 'function cms436_escape_like() {}'));
    }
    T::same('a\\%b\\_c\\\\d!e', cms436_escape_like('a%b_c\\d!e'), 'Standard: Backslash wie bisher (Aufrufer ohne ESCAPE-Klausel)');
    T::same('a!%b!_c\\d!!e', cms436_escape_like('a%b_c\\d!e', '!'), "mit '!': %, _ und ! maskiert, Backslash bleibt Literal");
    foreach (['', 'ab', '%', '_', "'"] as $invalid) {
        T::same('a\\%', cms436_escape_like('a%', $invalid), 'ungültiges Escape-Zeichen ' . json_encode($invalid) . ' → Backslash');
    }
});

T::run('4.3.6 INJECT-02/04: Präfixmuster, Präfixprüfung und Init-Befehl der Verbindung', static function (): void {
    T::same('cms!_%', \CMS\Database::prefixLikePattern('cms_'), "`_` im Präfix maskiert (für ESCAPE '!')");
    T::same('a!!b!%c!_%', \CMS\Database::prefixLikePattern('a!b%c_'), 'Escape-Zeichen und % im Präfix maskiert');
    T::same('%', \CMS\Database::prefixLikePattern(''), 'ohne Präfix: alle Tabellen');
    foreach (['cms_posts' => true, 'CMS_posts' => true, 'cms_' => true, 'cms2_posts' => false, 'cmsx_test' => false, 'cmsxposts' => false, 'fremd_daten' => false, '' => false] as $table => $expected) {
        T::same($expected, \CMS\Database::hasTablePrefix($table, 'cms_'), 'hasTablePrefix(' . json_encode($table) . ", 'cms_')");
    }
    T::same(true, \CMS\Database::hasTablePrefix('beliebig', ''), 'ohne Präfix gehört jede Tabelle dazu');

    $init = \CMS\Database::sessionInitCommand('utf8mb4');
    T::check(str_starts_with($init, 'SET NAMES utf8mb4, @@SESSION.sql_mode = ') && str_contains($init, "',NO_BACKSLASH_ESCAPES,'"), 'Init-Befehl: Zeichensatz und sql_mode ohne NO_BACKSLASH_ESCAPES', $init);
    T::check(str_starts_with(\CMS\Database::sessionInitCommand("utf8mb4'; DROP"), 'SET NAMES utf8mb4DROP,'), 'Zeichensatz im Init-Befehl auf Buchstaben, Ziffern und _ begrenzt');
    $database = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Database.php');
    T::check(str_contains($database, "self::mysqlAttribute('ATTR_INIT_COMMAND') => self::sessionInitCommand((string) DB_CHARSET)"), 'Database::connect() setzt den Init-Befehl für jede Verbindung');
});

T::run('4.3.6 INJECT-01: fremde Tabellen in Dump-Anweisungen erkennen', static function (): void {
    $service = (new ReflectionClass(\CMS\Services\BackupService::class))->newInstanceWithoutConstructor();
    $foreign = static fn (string $sql): array => (new ReflectionMethod($service, 'foreignTablesOfStatement'))->invoke($service, $sql, 'cms_');
    $cases = [
        "-- Table: `fremd_daten`\nDROP TABLE IF EXISTS `fremd_daten`" => ['fremd_daten'],
        'DROP TABLE IF EXISTS `cms_posts`' => [],
        'CREATE TABLE `cms2_posts` (id INT)' => ['cms2_posts'],
        'INSERT INTO `cms_br-extra` (`a`) VALUES (1)' => [],
        'INSERT INTO fremd VALUES (1)' => ['fremd'],
        'REPLACE INTO `cmsxposts` VALUES (1)' => ['cmsxposts'],
        '/*!40000 ALTER TABLE `fremd` DISABLE KEYS */' => ['fremd'],
        'LOCK TABLES `fremd` WRITE' => ['fremd'],
        'TRUNCATE TABLE `cmsx_test`' => ['cmsx_test'],
        'DROP TABLE `cms_a`, `x_b`' => ['x_b'],
        'RENAME TABLE `cms_a` TO `x_b`' => ['x_b'],
        'INSERT INTO `andere`.`cms_a` VALUES (1)' => ['andere.cms_a'],
        'CREATE TABLE `cms_a``b` (x INT)' => [],
        'UPDATE `cms_settings` SET a = 1' => [],
        'DELETE FROM fremd WHERE 1' => ['fremd'],
        '/*!50001 CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`%` SQL SECURITY DEFINER VIEW `v1` AS select 1 AS `1` */' => ['v1'],
        "-- 365CMS Database Backup\n-- Generated: x\n\nSET FOREIGN_KEY_CHECKS=0" => [],
        'SET time_zone = \'+00:00\'' => [],
        // Nachprüfung AP-436-06: Dumps anderer Werkzeuge und von Hand bearbeitete Dumps. Freigabeliste statt Sperrliste.
        'USE `fremd_db`' => ['USE fremd_db'],
        'DROP DATABASE fremd_db' => ['DROP DATABASE fremd_db'],
        'DROP SCHEMA IF EXISTS `x`' => ['DROP DATABASE x'],
        'CREATE DATABASE /*!32312 IF NOT EXISTS*/ `fremd_db` /*!40100 DEFAULT CHARACTER SET utf8mb4 */' => ['CREATE DATABASE fremd_db'],
        'ALTER DATABASE x CHARACTER SET utf8mb4' => ['ALTER DATABASE x'],
        'UPDATE `cms_a` JOIN `fremd` ON 1 SET `fremd`.x = 1' => ['fremd'],
        'UPDATE `cms_a` a, `fremd` f SET f.x = 1' => ['fremd'],
        'UPDATE cms_a JOIN (SELECT * FROM fremd) x ON x.id = cms_a.id SET cms_a.v = x.v' => [],
        'DELETE `fremd` FROM `fremd`' => ['fremd'],
        'DELETE FROM `cms_a`, `fremd` USING `cms_a`, `fremd`' => ['fremd'],
        'DELETE f FROM fremd AS f JOIN cms_a ON 1' => ['fremd'],
        'DELETE a FROM cms_x AS a' => [],
        'DELETE FROM cms_a WHERE id IN (SELECT id FROM fremd)' => [],
        'ALTER TABLE `cms_a` RENAME TO `fremd`' => ['fremd'],
        'ALTER TABLE `cms_a` RENAME `fremd`' => ['fremd'],
        'ALTER TABLE `cms_a` RENAME COLUMN a TO b' => [],
        'ALTER TABLE cms_a EXCHANGE PARTITION p WITH TABLE fremd' => ['fremd'],
        'INSERT /* c */ INTO fremd VALUES (1)' => ['fremd'],
        'INSERT INTO/**/fremd VALUES (1)' => ['fremd'],
        "INSERT INTO `cms_a` VALUES ('x; DROP TABLE fremd; -- ', '/* */')" => [],
        'DROP /*!32312 TEMPORARY*/ TABLE fremd' => ['fremd'],
        'DROP /*!32312 TEMPORARY*/ TABLE cms_a' => [],
        '/* x */ /*!40101 DROP TABLE fremd */' => ['fremd'],
        'LOCK TABLES `cms_a` WRITE, `fremd` READ' => ['fremd'],
        'UNLOCK TABLES' => [],
        'CREATE TRIGGER t AFTER INSERT ON fremd FOR EACH ROW SET @x = 1' => ['CREATE TRIGGER'],
        '/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`%`*/ /*!50003 TRIGGER t BEFORE INSERT ON `cms_a` FOR EACH ROW SET NEW.x = 1 */' => ['CREATE TRIGGER'],
        'LOAD DATA INFILE "x" INTO TABLE fremd' => ['LOAD DATA'],
        'INSERT INTO "fremd" VALUES (1)' => ['INSERT'],
        'SET @@GLOBAL.GTID_PURGED = \'x\'' => ['SET GLOBAL'],
        'SET a = 1, GLOBAL b = 2' => ['SET GLOBAL'],
        'SET STATEMENT max_statement_time = 1 FOR DROP TABLE fremd' => ['SET STATEMENT'],
        '/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */' => [],
        "/*M!999999\\- enable the sandbox mode */\n/*!40101 SET NAMES utf8mb4 */" => [],
        '/*!50001 CREATE ALGORITHM=UNDEFINED */ /*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */ /*!50001 VIEW `cms_v` AS select 1 AS `1` */' => [],
        'CREATE TABLE `cms_x` LIKE `fremd`' => [],
        'START TRANSACTION' => [],
        'BEGIN NOT ATOMIC DROP TABLE fremd' => ['BEGIN …'],
        'HANDLER fremd OPEN' => ['HANDLER'],
    ];
    foreach ($cases as $sql => $expected) {
        T::same($expected, $foreign($sql), str_replace("\n", ' ', $sql));
    }
});

T::run('4.3.6 INJECT-02: Tabellenprüfungen ohne `SHOW TABLES LIKE <Name>`', static function (): void {
    // `_` ist in LIKE ein Platzhalter: `SHOW TABLES LIKE 'cms_media'` trifft auch `cmsxmedia` einer anderen Anwendung, die
    // Prüfung meldete die eigene Tabelle dann als vorhanden. Erlaubt ist das Muster nur mit maskiertem Präfix und exakter
    // Nachprüfung (InstallerService::cleanDatabase); sonst Database::tableExists() (exakter Vergleich in information_schema).
    $root = dirname(__DIR__, 2) . '/CMS';
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if ($file->getExtension() !== 'php' || str_starts_with($path, 'assets/') || str_starts_with($path, 'vendor/')) {
            continue;
        }
        foreach (preg_split('/\R/', (string) file_get_contents($file->getPathname())) ?: [] as $number => $line) {
            if (preg_match('/[\'"]SHOW TABLES LIKE /i', $line) === 1 && !str_contains($line, 'likePrefixPattern(')) {
                $found[] = $path . ':' . ($number + 1);
            }
        }
    }
    T::same([], $found, 'keine Tabellenprüfung mit unmaskiertem Namen in `SHOW TABLES LIKE`');
    foreach (['admin/modules/media/MediaModule.php' => "tableExists(\$this->prefix . 'media')", 'core/Services/SeoTrendService.php' => "tableExists(\$this->prefix . 'seo_dashboard_trends')",
        'admin/modules/settings/SettingsModule.php' => 'tableExists($this->prefix . $table)', 'core/Auth/Passkey/WebAuthnAdapter.php' => 'tableExists($table)'] as $file => $call) {
        T::check(str_contains((string) file_get_contents($root . '/' . $file), $call), $file . ': ' . $call);
    }
});
