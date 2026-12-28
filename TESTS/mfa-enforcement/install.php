<?php
/**
 * Testinstallation für den HTTP-Teil der Suite `mfa-enforcement` (Installer wie `install.php`, Schritt 5), in einem eigenen
 * Prozess, weil der Installer Konstanten setzt.
 *
 *   php TESTS/mfa-enforcement/install.php <Verzeichnis> <Datenbank> <Website-URL> <Admin-Passwort>
 */

declare(strict_types=1);

[, $siteDir, $dbName, $siteUrl, $adminPassword] = $argv + [null, '', '', '', ''];
define('ABSPATH', $siteDir . '/');
define('CMS_INSTALLER_RUNNING', true);
require $siteDir . '/install/InstallerService.php';

$installer = new \CMS\Install\InstallerService($siteDir);
$db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
$site = ['site_name' => 'MFA-Test', 'site_url' => $siteUrl, 'admin_email' => 'admin@example.test'];
$modules = $installer->getDefaultInstallableCoreModuleStates();
$ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
$pdo = new \PDO('mysql:host=' . $db['db_host'] . ';dbname=' . $dbName . ';charset=utf8mb4', $db['db_user'], $db['db_pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$installer->createDatabaseTables($pdo, 'cms_');
$ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', $adminPassword, 'cms_') === true;
$ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $modules, 'classic');
$installer->initializeLandingPageData($pdo, 'cms_');
$installer->clearSchemaManagerFlagFile();
$installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
exit($ok ? 0 : 1);
