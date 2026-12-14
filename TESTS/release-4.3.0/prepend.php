<?php
/**
 * Vorlauf (`auto_prepend_file`) der Suite `release-4.3.0` (4.3.0, W5.2) für `cli.php`, `cron.php` und den eingebauten
 * PHP-Server: Testumgebung mit PHP unter der Mindestversion des Releases setzt die Versionsschranke auf die laufende Version.
 * Ab PHP 8.4.1 (CI) ohne Wirkung.
 */

declare(strict_types=1);

if (version_compare(PHP_VERSION, '8.4.1', '<') && !defined('CMS_MIN_PHP_VERSION')) {
    define('CMS_MIN_PHP_VERSION', PHP_VERSION);
}
