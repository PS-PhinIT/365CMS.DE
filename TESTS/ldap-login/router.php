<?php
/**
 * Router des eingebauten PHP-Servers für die Suite `ldap-login` (4.3.0, W4.5).
 *
 * Setzt vor `config/app.php` die LDAP-Konstanten aus der Umgebung des Serverprozesses (`CMS_LDAP_TEST_*`); app.php definiert
 * sie nur, wenn sie fehlen. So laufen mehrere Server auf derselben Testinstallation mit unterschiedlichem Verzeichnis:
 * echter OpenLDAP, ohne LDAP, ein Server, der nicht antwortet, und ein geschlossener Port.
 *
 * Testumgebung mit PHP unter der Mindestversion des Releases: Die Versionsschranke wird auf die laufende Version gesetzt.
 */

declare(strict_types=1);

$site = rtrim((string) getenv('CMS_LDAP_TEST_SITE'), '/');
if ($site === '') {
    http_response_code(500);
    echo 'CMS_LDAP_TEST_SITE fehlt';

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

$host = (string) getenv('CMS_LDAP_TEST_HOST');
if ($host !== '') {
    define('LDAP_HOST', $host);
    define('LDAP_PORT', (int) getenv('CMS_LDAP_TEST_PORT'));
    define('LDAP_BASE_DN', (string) getenv('CMS_LDAP_TEST_BASE_DN'));
    define('LDAP_USERNAME', (string) getenv('CMS_LDAP_TEST_BIND_DN'));
    define('LDAP_PASSWORD', (string) getenv('CMS_LDAP_TEST_BIND_PASS'));
    define('LDAP_USE_SSL', false);
    define('LDAP_USE_TLS', false);
    define('LDAP_TIMEOUT', (int) (getenv('CMS_LDAP_TEST_TIMEOUT') ?: 5));
    define('LDAP_DEFAULT_ROLE', 'member');
}

chdir($site);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $site . '/index.php';

require $site . '/index.php';
