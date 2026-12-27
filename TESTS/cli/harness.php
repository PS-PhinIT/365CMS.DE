<?php
/**
 * Kindprozess der Suite `cli`: Testinstallation `<root>` gegen die Datenbank `<db>`, dann entweder Schema anlegen
 * (`install`) oder die Konsole mit den Core-Befehlen ausführen (übrige Argumente). Ausgabe wie `cli.php`.
 *
 *   php TESTS/cli/harness.php <root> <db> install
 *   php TESTS/cli/harness.php <root> <db> status --json
 *   php TESTS/cli/harness.php <root> <db> admin-preflight   (Update-Vorprüfung der Admin-Seite als JSON, W2.2)
 *   php TESTS/cli/harness.php <root> <db> demo:ping --json   (Plugin-Befehl aus <root>/plugins/cli-test.php, W2.5)
 *
 * Steuerdateien in `<root>/plugins/`: `cli-hooks.php` (bei jedem Befehl eingebunden), `cli-test.php` (Plugin-Befehle),
 * `cli-clock.json` (Testuhr für search:reindex, `{"tick": Sekunden je Abfrage}`).
 *
 * `install` schreibt zusätzlich `<root>/config/app.php` mit denselben Konstanten, damit `update.php` (Kopie im
 * Testverzeichnis) als eigener Prozess läuft.
 */

declare(strict_types=1);

[$root, $dbName] = [rtrim((string) ($argv[1] ?? ''), '/') . '/', (string) ($argv[2] ?? '')];
$args = array_slice($argv, 3);
date_default_timezone_set('Europe/Berlin');

define('ABSPATH', $root);
define('CORE_PATH', $root . 'core/');
$constants = [
    'DB_HOST' => (string) getenv('CMS_TEST_DB_HOST'), 'DB_NAME' => $dbName, 'DB_USER' => (string) getenv('CMS_TEST_DB_USER'),
    'DB_PASS' => (string) getenv('CMS_TEST_DB_PASS'), 'DB_PREFIX' => 'cms_', 'DB_CHARSET' => 'utf8mb4',
    'SITE_URL' => 'https://cms.example.test', 'SITE_URL_PATH' => '', 'SITE_NAME' => 'Konsolen-Test', 'ADMIN_EMAIL' => 'admin@example.test',
    'AUTH_KEY' => str_repeat('a', 64), 'SECURE_AUTH_KEY' => str_repeat('b', 64), 'NONCE_KEY' => str_repeat('c', 64), 'JWT_SECRET' => str_repeat('d', 64),
    'CMS_DEBUG' => false, 'LOG_LEVEL' => 'warning', 'LOG_PATH' => $root . 'logs/', 'THEME_PATH' => $root . 'themes/', 'PLUGIN_PATH' => $root . 'plugins/',
    'UPLOAD_PATH' => $root . 'uploads/', 'UPLOAD_URL' => '/uploads', 'ASSETS_PATH' => $root . 'assets/', 'ASSETS_URL' => '/assets',
    'DEFAULT_THEME' => 'cms-default', 'CMS_ENCRYPTION_KEY' => str_repeat('e', 64), 'CMS_BACKUP_PATH' => $root . 'backups/',
];
foreach ($constants as $constant => $value) {
    define($constant, $value);
}
require_once $root . 'core/Version.php';
define('CMS_VERSION', \CMS\Version::CURRENT);
ini_set('log_errors', '1');
ini_set('error_log', $root . 'logs/harness.log');
require_once $root . 'core/autoload.php';
// Wie Bootstrap::loadDependencies() im Modus cli: globale Hilfsfunktionen und Vendor-Autoloader.
// assets/ ist im Test-Root ein echtes Verzeichnis, daher der Autoloader aus dem Repository.
require_once $root . 'includes/functions.php';
require_once dirname(__DIR__, 2) . '/CMS/assets/autoload.php';

if ($args === ['install']) {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . $dbName . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach (\CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4') as $sql) {
        $pdo->exec($sql);
    }
    $statement = $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)');
    foreach (['db_schema_version' => \CMS\SchemaManager::SCHEMA_VERSION, 'installed_cms_version' => \CMS\Version::CURRENT] as $option => $value) {
        $statement->execute([$option, $value]);
    }
    @mkdir($root . 'config', 0775, true);
    $config = "<?php\ndeclare(strict_types=1);\ndate_default_timezone_set('Europe/Berlin');\ndefine('CORE_PATH', ABSPATH . 'core/');\n";
    foreach ($constants as $constant => $value) {
        $config .= 'define(' . var_export($constant, true) . ', ' . var_export($value, true) . ");\n";
    }
    file_put_contents($root . 'config/app.php', $config . "require_once ABSPATH . 'core/Version.php';\ndefine('CMS_VERSION', \\CMS\\Version::CURRENT);\n");
    echo "installiert\n";
    exit(0);
}

if ($args === ['admin-preflight']) {
    require_once $root . 'admin/modules/system/UpdatesModule.php';
    $method = new ReflectionMethod(UpdatesModule::class, 'getPreflightData');
    $data = $method->invoke(new UpdatesModule());
    echo json_encode(['global' => $data['global'], 'core' => $data['core']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

// Wie Application::create(), aber ohne Bootstrap (keine Plugins, keine Session) und ohne root-Sperre (der Container läuft als root).
// Die Core-Funktionsbereiche meldet Bootstrap::initializeCore() auch im Modus cli an (Inhaltstypen der Suche, Aufbewahrungsregeln).
\CMS\Services\FeatureHooks\Registry::register();
// Plugin-Befehle (W2.5): `<root>/plugins/cli-test.php` steht für ein Plugin, das PluginManager beim Laden einbindet;
// eingebunden wird es nur, wenn die Konsole Plugins verlangt (wie Bootstrap ohne --no-plugins).
// Hooks eines Plugins, das Bootstrap bei jedem Befehl lädt (Audit 4.3 CLI-01: Beobachter für backup:restore).
if (is_file($root . 'plugins/cli-hooks.php')) {
    require_once $root . 'plugins/cli-hooks.php';
}
$plugins = static function (array $core) use ($root): mixed {
    if (is_file($root . 'plugins/cli-test.php')) {
        require_once $root . 'plugins/cli-test.php';
    }

    return \CMS\Hooks::applyFilters(\CMS\Cli\PluginCommands::FILTER, [], $core);
};
$core = \CMS\Cli\Application::coreCommands();
// Testuhr für search:reindex (Audit 4.3 TEST-reindex-resume): <root>/plugins/cli-clock.json = {"tick": Sekunden je Abfrage}.
if (is_file($root . 'plugins/cli-clock.json')) {
    $tick = (float) (json_decode((string) file_get_contents($root . 'plugins/cli-clock.json'), true)['tick'] ?? 1);
    $now = 0.0;
    $core['search:reindex'] = new \CMS\Cli\Commands\SearchReindexCommand(null, static function () use (&$now, $tick): float {
        return $now += $tick;
    });
}
$app = new \CMS\Cli\Application($core, null, null, static fn (): bool => false, static fn (): ?bool => null, null, $plugins);
exit($app->run(array_merge(['cli.php'], $args)));
