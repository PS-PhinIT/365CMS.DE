<?php
/**
 * Einzelschritt für TESTS/schema-upgrade (eigener PHP-Prozess je Schritt, weil Database ein Singleton ist).
 *
 * php harness.php <cmsRoot> <dbName> <install|boot|update|status>
 *   install = wie install.php: getSchemaQueries() + Schema-Version, danach erster Request
 *   boot    = erster Request nach dem Core-Tausch (Database::instance() → automatische Migration)
 *   update  = boot + DatabaseUpdateRunner::run() (Admin → Updates → Datenbank-Update)
 *   status  = Request mit vorhandenen Flags (Database::instance() legt nichts an) + DatabaseUpdateRunner::missingSchemaElements()
 *             und `schema_update_required` aus getStatus() (bietet die Updates-Seite das Datenbank-Update an?)
 *   Mit Suffix `_nofn` (z. B. update_nofn) bleibt includes/functions ungeladen, wie bei CMS/update.php (Updater ohne Funktionsdateien).
 *
 * Parallele Läufe (4.3.4, AP-09 und createDefaultAdmin()): optional `<startAt>` als viertes Argument (Unix-Zeit mit Bruchteil);
 * der Prozess wartet bis dahin (Startbarriere) und schreibt sein Fehlerprotokoll nach logs/schema-upgrade-<pid>.log, damit
 * gleichzeitige Prozesse sich das gemeinsame Protokoll nicht gegenseitig löschen. CMS_TEST_LOCK_PATH setzt CMS_LOCK_PATH
 * (eigenes Sperrverzeichnis = zweiter Knoten mit gemeinsamer Datenbank).
 *
 * Verbindung über CMS_TEST_DB_HOST, CMS_TEST_DB_USER, CMS_TEST_DB_PASS. Ausgabe: eine JSON-Zeile.
 */

declare(strict_types=1);

[$root, $dbName, $mode] = [rtrim((string) ($argv[1] ?? ''), '/') . '/', (string) ($argv[2] ?? ''), (string) ($argv[3] ?? '')];
$startAt = (float) ($argv[4] ?? 0);
$withoutFunctions = str_ends_with($mode, '_nofn');
$mode = (string) preg_replace('/_nofn$/', '', $mode);
$host = (string) getenv('CMS_TEST_DB_HOST');
$user = (string) getenv('CMS_TEST_DB_USER');
$pass = (string) getenv('CMS_TEST_DB_PASS');
// Wie config.php einer Installation: feste Zeitzone (4.3.0, Übernahme von security_alerts.last_sent rechnet sie in UTC um).
date_default_timezone_set('Europe/Berlin');

define('ABSPATH', $root);
define('CORE_PATH', $root . 'core/');
define('CMS_INSTALLER_RUNNING', true);
if ((string) getenv('CMS_TEST_LOCK_PATH') !== '') {
    define('CMS_LOCK_PATH', (string) getenv('CMS_TEST_LOCK_PATH'));
}
foreach ([
    'DB_HOST' => $host, 'DB_NAME' => $dbName, 'DB_USER' => $user, 'DB_PASS' => $pass, 'DB_PREFIX' => 'cms_', 'DB_CHARSET' => 'utf8mb4',
    'SITE_URL' => 'https://cms.example.test', 'SITE_URL_PATH' => '', 'SITE_NAME' => 'Schema-Test', 'ADMIN_EMAIL' => 'admin@example.test',
    'AUTH_KEY' => str_repeat('a', 64), 'SECURE_AUTH_KEY' => str_repeat('b', 64), 'NONCE_KEY' => str_repeat('c', 64), 'JWT_SECRET' => str_repeat('d', 64),
    'CMS_DEBUG' => false, 'LOG_PATH' => $root . 'logs/', 'THEME_PATH' => $root . 'themes/', 'PLUGIN_PATH' => $root . 'plugins/',
    'UPLOAD_PATH' => $root . 'uploads/', 'UPLOAD_URL' => '/uploads', 'ASSETS_PATH' => $root . 'assets/', 'ASSETS_URL' => '/assets',
    'DEFAULT_THEME' => 'cms-default', 'CMS_ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
] as $name => $value) {
    define($name, $value);
}
require_once $root . 'core/Version.php';
define('CMS_VERSION', \CMS\Version::CURRENT);
@mkdir($root . 'cache', 0755, true);
@mkdir($root . 'logs', 0755, true);
$errorLog = $root . ($startAt > 0 ? 'logs/schema-upgrade-' . getmypid() . '.log' : 'logs/schema-upgrade.log');
@unlink($errorLog);
ini_set('error_log', $errorLog);
require_once $root . 'core/autoload.php';
foreach ($withoutFunctions ? [] : (glob($root . 'includes/functions/*.php') ?: []) as $file) {
    require_once $file;
}

$out = ['mode' => $mode];
if ($mode === 'install') {
    $pdo = new PDO('mysql:host=' . $host . ';dbname=' . $dbName . ';charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $out['install_errors'] = [];
    foreach (\CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4') as $name => $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            $out['install_errors'][] = $name . ': ' . $e->getMessage();
        }
    }
    $version = \CMS\SchemaManager::SCHEMA_VERSION;
    $stmt = $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)');
    foreach (['db_schema_version' => $version, 'installed_cms_schema_version' => $version, 'installed_cms_version' => \CMS\Version::CURRENT] as $key => $value) {
        $stmt->execute([$key, $value]);
    }
    $pdo = null;
}
if ($startAt > 0) {
    // Startbarriere: Flags hat der Aufrufer schon entfernt (sonst löschte ein später Prozess die Flags eines früheren).
    while (microtime(true) < $startAt) {
        usleep(500);
    }
} else {
    foreach (glob($root . 'cache/db_*.flag') ?: [] as $flag) {
        @unlink($flag);
    }
}
if ($mode === 'status') {
    // Nur lesen: Flags setzen, damit der Konstruktor von Database nichts anlegt oder repariert.
    $version = \CMS\SchemaManager::SCHEMA_VERSION;
    file_put_contents($root . 'cache/db_schema_' . $version . '.flag', 'test');
    file_put_contents($root . 'cache/db_runtime_schema_' . $version . '_' . hash_file('crc32b', $root . 'core/SchemaManager.php') . '.flag', 'test');
}

$db = \CMS\Database::instance();
if ($mode === 'update') {
    $result = (new \CMS\DatabaseUpdateRunner($db))->run();
    $out['success'] = (bool) $result['success'];
    $out['message'] = (string) $result['message'];
    $out['error_code'] = (string) ($result['error_code'] ?? '');
}
if ($mode === 'status' && method_exists(\CMS\DatabaseUpdateRunner::class, 'missingSchemaElements')) {
    $out['missing'] = (new \CMS\DatabaseUpdateRunner($db))->missingSchemaElements();
    $out['update_required'] = (bool) ((new \CMS\DatabaseUpdateRunner($db))->getStatus()['schema_update_required'] ?? false);
}
$out['schema'] = (string) $db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'db_schema_version'");
$out['pid'] = getmypid();
$log = (string) @file_get_contents($errorLog);
if ($startAt > 0) {
    @unlink($errorLog);
}
// Hinweis beim Anlegen des Standard-Admins ist kein Fehler.
$out['errors'] = array_values(array_filter(explode("\n", $log), static fn (string $line): bool => trim($line) !== '' && !str_contains($line, 'Default admin created')));
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
