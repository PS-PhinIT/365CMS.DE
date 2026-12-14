<?php
/**
 * Kindprozess der Suite `cli`: Testinstallation `<root>` gegen die Datenbank `<db>`, dann entweder Schema anlegen
 * (`install`) oder die Konsole mit den Core-Befehlen ausführen (übrige Argumente). Ausgabe wie `cli.php`.
 *
 *   php TESTS/cli/harness.php <root> <db> install
 *   php TESTS/cli/harness.php <root> <db> status --json
 */

declare(strict_types=1);

[$root, $dbName] = [rtrim((string) ($argv[1] ?? ''), '/') . '/', (string) ($argv[2] ?? '')];
$args = array_slice($argv, 3);
date_default_timezone_set('Europe/Berlin');

define('ABSPATH', $root);
define('CORE_PATH', $root . 'core/');
foreach ([
    'DB_HOST' => (string) getenv('CMS_TEST_DB_HOST'), 'DB_NAME' => $dbName, 'DB_USER' => (string) getenv('CMS_TEST_DB_USER'),
    'DB_PASS' => (string) getenv('CMS_TEST_DB_PASS'), 'DB_PREFIX' => 'cms_', 'DB_CHARSET' => 'utf8mb4',
    'SITE_URL' => 'https://cms.example.test', 'SITE_URL_PATH' => '', 'SITE_NAME' => 'Konsolen-Test', 'ADMIN_EMAIL' => 'admin@example.test',
    'AUTH_KEY' => str_repeat('a', 64), 'SECURE_AUTH_KEY' => str_repeat('b', 64), 'NONCE_KEY' => str_repeat('c', 64), 'JWT_SECRET' => str_repeat('d', 64),
    'CMS_DEBUG' => false, 'LOG_LEVEL' => 'warning', 'LOG_PATH' => $root . 'logs/', 'THEME_PATH' => $root . 'themes/', 'PLUGIN_PATH' => $root . 'plugins/',
    'UPLOAD_PATH' => $root . 'uploads/', 'UPLOAD_URL' => '/uploads', 'ASSETS_PATH' => $root . 'assets/', 'ASSETS_URL' => '/assets',
    'DEFAULT_THEME' => 'cms-default', 'CMS_ENCRYPTION_KEY' => str_repeat('e', 64), 'CMS_BACKUP_PATH' => $root . 'backups/',
] as $constant => $value) {
    define($constant, $value);
}
require_once $root . 'core/Version.php';
define('CMS_VERSION', \CMS\Version::CURRENT);
ini_set('log_errors', '1');
ini_set('error_log', $root . 'logs/harness.log');
require_once $root . 'core/autoload.php';

if ($args === ['install']) {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . $dbName . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach (\CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4') as $sql) {
        $pdo->exec($sql);
    }
    $statement = $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)');
    foreach (['db_schema_version' => \CMS\SchemaManager::SCHEMA_VERSION, 'installed_cms_version' => \CMS\Version::CURRENT] as $option => $value) {
        $statement->execute([$option, $value]);
    }
    echo "installiert\n";
    exit(0);
}

// Wie Application::create(), aber ohne Bootstrap (keine Plugins, keine Session) und ohne root-Sperre (der Container läuft als root).
$app = new \CMS\Cli\Application(\CMS\Cli\Application::coreCommands(), null, null, static fn (): bool => false, static fn (): ?bool => null);
exit($app->run(array_merge(['cli.php'], $args)));
