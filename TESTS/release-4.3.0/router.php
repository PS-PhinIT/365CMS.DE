<?php
/**
 * Router des eingebauten PHP-Servers für die Suite `release-4.3.0` (4.3.0, W5.2): statische Dateien direkt, alles
 * andere über `index.php` der Testinstallation (`CMS_RELEASE_TEST_SITE`).
 */

declare(strict_types=1);

$site = rtrim((string) getenv('CMS_RELEASE_TEST_SITE'), '/');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = realpath($site . $path);
if ($file !== false && is_file($file) && !str_ends_with($file, '.php')) {
    return false;
}

require __DIR__ . '/prepend.php';
chdir($site);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $site . '/index.php';

require $site . '/index.php';
