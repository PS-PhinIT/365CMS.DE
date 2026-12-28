<?php
/**
 * Einzelschritt für TESTS/schema-v29 (eigener PHP-Prozess je Aufruf, weil Database ein Singleton ist). Startet eine Installation
 * wie TESTS/schema-upgrade/harness.php (gleiche Konstanten, insbesondere AUTH_KEY/SECURE_AUTH_KEY), legt aber nichts an: Die
 * Schema-Flags werden vorher gesetzt, damit der Konstruktor von Database weder migriert noch repariert.
 *
 * php probe.php <cmsRoot> <dbName> <modus> [argument]
 *   antispam      AntispamService::evaluate() für einen anonymen Kommentar (Inhalt = argument, Standard „Hallo Welt“)
 *   monitor       SystemInfoModule::loadLatestResponseTimeSnapshot() und MonitoringTrendService::buildResponseTimeTrendData()
 *   visitor_key   VisitorKey::fromSessionId(argument)
 *   refresh_sort  SchemaV29::refreshTagSortAt(argument)
 *
 * Ausgabe: eine JSON-Zeile mit `result` und `errors` (Zeilen des PHP-Fehlerprotokolls dieses Aufrufs).
 */

declare(strict_types=1);

[$root, $dbName, $mode] = [rtrim((string) ($argv[1] ?? ''), '/') . '/', (string) ($argv[2] ?? ''), (string) ($argv[3] ?? '')];
$argument = (string) ($argv[4] ?? '');
$host = (string) getenv('CMS_TEST_DB_HOST');
date_default_timezone_set('Europe/Berlin');

define('ABSPATH', $root);
define('CORE_PATH', $root . 'core/');
foreach ([
    'DB_HOST' => $host, 'DB_NAME' => $dbName, 'DB_USER' => (string) getenv('CMS_TEST_DB_USER'), 'DB_PASS' => (string) getenv('CMS_TEST_DB_PASS'),
    'DB_PREFIX' => 'cms_', 'DB_CHARSET' => 'utf8mb4',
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
$errorLog = $root . 'logs/schema-v29-probe.log';
@unlink($errorLog);
ini_set('error_log', $errorLog);
require_once $root . 'core/autoload.php';
foreach (glob($root . 'includes/functions/*.php') ?: [] as $file) {
    require_once $file;
}

// Nur lesen: Flags setzen (wie harness.php status), damit Database::instance() nichts anlegt oder repariert.
$version = \CMS\SchemaManager::SCHEMA_VERSION;
file_put_contents($root . 'cache/db_schema_' . $version . '.flag', 'probe');
file_put_contents($root . 'cache/db_runtime_schema_' . $version . '_' . hash_file('crc32b', $root . 'core/SchemaManager.php') . '.flag', 'probe');

$db = \CMS\Database::instance();
$out = ['mode' => $mode];
if ($mode === 'antispam') {
    $verdict = \CMS\Services\AntispamService::getInstance()->evaluate([
        'source' => 'comment',
        'content' => $argument !== '' ? $argument : 'Hallo Welt',
        'email' => 'gast@example.test',
        'author_name' => 'Gast',
        'ip_address' => '203.0.113.5',
        'started_at' => time() - 60,
        'user_agent' => 'Mozilla/5.0 (Probe)',
        'honeypot_value' => '',
    ]);
    $out['result'] = ['rejected' => $verdict['rejected'], 'reason' => $verdict['reason']];
} elseif ($mode === 'monitor') {
    require_once $root . 'admin/modules/system/SystemInfoModule.php';
    $module = (new ReflectionClass(SystemInfoModule::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(SystemInfoModule::class, 'loadLatestResponseTimeSnapshot');
    $snapshot = $method->invoke($module, 'https://cms.example.test/');
    $trend = \CMS\Services\MonitoringTrendService::getInstance()->buildResponseTimeTrendData(['duration_ms' => 120]);
    $out['result'] = ['snapshot' => $snapshot === null ? null : (int) ($snapshot['duration_ms'] ?? 0), 'trend' => is_array($trend)];
} elseif ($mode === 'visitor_key') {
    $out['result'] = \CMS\Services\VisitorKey::fromSessionId($argument);
} elseif ($mode === 'refresh_sort') {
    \CMS\Services\Schema\SchemaV29::refreshTagSortAt($db, (int) $argument);
    $out['result'] = true;
}

$log = (string) @file_get_contents($errorLog);
$out['errors'] = array_values(array_filter(explode("\n", $log), static fn (string $line): bool => trim($line) !== ''));
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
