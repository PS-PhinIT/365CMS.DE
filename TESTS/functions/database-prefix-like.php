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
    ];
    foreach ($cases as $sql => $expected) {
        T::same($expected, $foreign($sql), str_replace("\n", ' ', $sql));
    }
});
