<?php
/**
 * Hilfsprozess der Suite `content-visibility` (HTTP-Teil, `http.php`): arbeitet in der Testinstallation mit deren `ABSPATH`
 * und Konfiguration, darum als eigener PHP-Prozess.
 *
 *   php site-helper.php install <siteDir> <dbName>            Installer wie install.php (Schritt 5)
 *   php site-helper.php redirect <siteDir> <quelle> <ziel>   RedirectService::createAutomaticRedirect() (wie bei einer Slug-Änderung)
 *
 * Ausgabe: JSON des Ergebnisses; Exit 0 bei Erfolg.
 */

declare(strict_types=1);

$command = (string) ($argv[1] ?? '');
$siteDir = rtrim((string) ($argv[2] ?? ''), '/');
if ($siteDir === '' || !is_dir($siteDir)) {
    fwrite(STDERR, "Testinstallation fehlt\n");
    exit(2);
}

define('ABSPATH', $siteDir . '/');

if ($command === 'install') {
    $dbName = (string) ($argv[3] ?? '');
    define('CMS_INSTALLER_RUNNING', true);
    require $siteDir . '/install/InstallerService.php';
    $installer = new \CMS\Install\InstallerService($siteDir);
    $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
    $site = ['site_name' => 'Sichtbarkeitstest', 'site_url' => 'http://127.0.0.1', 'admin_email' => 'admin@example.test'];
    $modules = $installer->getDefaultInstallableCoreModuleStates();
    $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
    $pdo = new \PDO('mysql:host=' . $db['db_host'] . ';dbname=' . $dbName . ';charset=utf8mb4', $db['db_user'], $db['db_pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $installer->createDatabaseTables($pdo, 'cms_');
    $ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', 'Admin-Sicht-2026!x', 'cms_') === true;
    $ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $modules, 'classic');
    $installer->initializeLandingPageData($pdo, 'cms_');
    $installer->clearSchemaManagerFlagFile();
    $installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
    echo json_encode(['success' => $ok]), PHP_EOL;
    exit($ok ? 0 : 1);
}

if ($command === 'redirect') {
    if (version_compare(PHP_VERSION, '8.4.1', '<')) {
        define('CMS_MIN_PHP_VERSION', PHP_VERSION);
    }
    require_once $siteDir . '/config.php';
    require_once $siteDir . '/core/autoload.php';
    $result = \CMS\Services\RedirectService::getInstance()->createAutomaticRedirect((string) ($argv[3] ?? ''), (string) ($argv[4] ?? ''));
    echo json_encode($result, JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(!empty($result['success']) ? 0 : 1);
}

fwrite(STDERR, "Unbekannter Befehl\n");
exit(2);
