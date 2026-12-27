<?php
/**
 * Installer Schritt 5 (InstallerController, Formular „Installieren“) in einem eigenen Prozess, für TESTS/schema-upgrade
 * (4.3.4, NEW-UM-03): Sitzung und Formular wie nach Schritt 1 bis 4, dann `handle()` wie `install.php`.
 *
 * php installer-step5.php <cmsRoot> <dbName> <adminName> <adminEmail>
 *
 * Verbindung über CMS_TEST_DB_HOST, CMS_TEST_DB_USER, CMS_TEST_DB_PASS. Letzte Ausgabezeile: JSON mit `success`
 * (Weiterleitung auf Schritt 6) und `errors` (Fehlerliste der Seite, falls der Schritt sie wieder anzeigt).
 */

declare(strict_types=1);

[$root, $dbName, $adminName, $adminEmail] = [rtrim((string) ($argv[1] ?? ''), '/'), (string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''), (string) ($argv[4] ?? '')];
define('ABSPATH', $root . '/');
define('CMS_INSTALLER_RUNNING', true);
date_default_timezone_set('Europe/Berlin');
ini_set('error_log', $root . '/logs/installer-step5.log');

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_HOST'] = 'cms.example.test';
$_GET = [];
$_SESSION = [
    'installer_csrf_token' => 'test-token',
    'db_config' => ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'],
    'site_config' => ['site_name' => 'Installtest', 'site_url' => 'https://cms.example.test', 'admin_email' => $adminEmail, 'debug_mode' => 'false', 'core_modules' => [], 'admin_menu_profile' => 'classic'],
];
$_POST = [
    'step' => '5', 'install' => '1', 'csrf_token' => 'test-token', 'admin_username' => $adminName, 'admin_email' => $adminEmail,
    'admin_password' => 'Owner-Pass-2026!x', 'admin_password_confirm' => 'Owner-Pass-2026!x',
];

ob_start();
register_shutdown_function(static function (): void {
    $html = (string) ob_get_clean();
    $box = preg_match('/<div class="error-box">(.*?)<\/div>/s', $html, $match) === 1 ? $match[1] : '';
    $errors = array_values(array_filter(array_map(static fn (string $item): string => trim(html_entity_decode(strip_tags($item), ENT_QUOTES, 'UTF-8')), explode('<br>', $box)), static fn (string $item): bool => $item !== ''));
    echo json_encode(['success' => isset($_SESSION['install_success']), 'errors' => $errors], JSON_UNESCAPED_UNICODE), "\n";
});

require_once $root . '/install/InstallerService.php';
require_once $root . '/install/InstallerController.php';
(new \CMS\Install\InstallerController(new \CMS\Install\InstallerService($root)))->handle();
