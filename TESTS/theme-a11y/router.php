<?php
/**
 * Router des eingebauten PHP-Servers für die Suite `theme-a11y`: leitet jede Anfrage an `index.php` der Testinstallation
 * (`CMS_A11Y_SITE`) weiter; vorhandene Dateien außer PHP liefert der Server selbst aus.
 *
 * Testumgebung mit PHP unter der Mindestversion des Releases: Die Versionsschranke wird für diesen Server auf die laufende
 * Version gesetzt (die Suite prüft das ausgelieferte HTML, nicht die Plattform).
 */

declare(strict_types=1);

$site = rtrim((string) getenv('CMS_A11Y_SITE'), '/');
if ($site === '') {
    http_response_code(500);
    echo 'CMS_A11Y_SITE fehlt';

    return true;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = realpath($site . $path);
if ($file !== false && is_file($file) && !str_ends_with($file, '.php')) {
    return false;
}

define('ABSPATH', $site . '/');
if (version_compare(PHP_VERSION, '8.4.1', '<')) {
    define('CMS_MIN_PHP_VERSION', PHP_VERSION);
}
chdir($site);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $site . '/index.php';

require $site . '/index.php';
