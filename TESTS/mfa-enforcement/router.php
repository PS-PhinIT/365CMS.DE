<?php
/**
 * Router des eingebauten PHP-Servers für den HTTP-Teil der Suite `mfa-enforcement` (Audit 4.3.6, AP-436-01).
 *
 * Die Testinstallation liegt in `CMS_MFA_TEST_SITE`. Statische Dateien liefert der Server selbst aus, alles andere geht an
 * `index.php` der Installation. Testumgebung mit PHP unter der Mindestversion des Releases: Die Versionsschranke wird auf die
 * laufende Version gesetzt (wie in `ldap-login`).
 */

declare(strict_types=1);

$site = rtrim((string) getenv('CMS_MFA_TEST_SITE'), '/');
if ($site === '') {
    http_response_code(500);
    echo 'CMS_MFA_TEST_SITE fehlt';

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
