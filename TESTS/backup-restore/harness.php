<?php
/**
 * Einzelschritt für TESTS/backup-restore (eigener PHP-Prozess je Schritt: Database, OptionStore, CryptoService und
 * BackupService sind Singletons; ein neuer Prozess entspricht einem neuen Request bzw. einer neu aufgesetzten Instanz).
 *
 * php harness.php <cmsRoot> <dbName> <backupRoot|-> <zeitzone> <aktion> [name] [bucket]
 *   install           Schema wie install.php (SchemaManager::getSchemaQueries() + Schema-Version), danach erster Request
 *   encrypt-on|off    Option backup_encryption setzen (BackupService::setEncryptionEnabled())
 *   backup-db         BackupService::createStandaloneDatabaseBackup()
 *   backup-full       BackupService::createFullBackup()
 *   validate <name>   BackupService::validateBackup(<name>, true) (mit Restore-Dry-Run in einer temporären Datenbank)
 *   restore <name>    BackupService::restoreBackup(<name>)
 *   delete <name>     BackupService::deleteBackup(<name>)
 *   list              BackupService::listBackups() und getStorageStatus()
 *   preflight         CMS\Ops\Preflight::run() für general, backup, schema und update (je Zeile `key=status`, dazu die Codes)
 *   offsite <name> <bucket>  OffsiteBackupService::uploadBackup() an ein S3-Ziel, das ein lokales Verzeichnis nachbildet
 *
 * `-` als Backup-Root: CMS_BACKUP_PATH bleibt undefiniert (Standard `<cmsRoot>/backups/`). Umgebung: CMS_TEST_DB_HOST,
 * CMS_TEST_DB_USER, CMS_TEST_DB_PASS; optional BR_ENCRYPTION_KEY (anderer Schlüssel = andere Installation). Die Zeitzone
 * bestimmt wie im CMS die Sitzungszone der Datenbank (`Database::connect()`). Ausgabe: eine JSON-Zeile (letzte Zeile).
 */

declare(strict_types=1);

[$root, $dbName, $backupRoot, $timeZone, $action, $name, $bucket] = [
    rtrim((string) ($argv[1] ?? ''), '/') . '/',
    (string) ($argv[2] ?? ''),
    (string) ($argv[3] ?? '-'),
    (string) ($argv[4] ?? 'Europe/Berlin'),
    (string) ($argv[5] ?? ''),
    (string) ($argv[6] ?? ''),
    (string) ($argv[7] ?? ''),
];
date_default_timezone_set($timeZone);
$encryptionKey = (string) getenv('BR_ENCRYPTION_KEY');

define('ABSPATH', $root);
define('CORE_PATH', $root . 'core/');
foreach ([
    'DB_HOST' => (string) getenv('CMS_TEST_DB_HOST'), 'DB_NAME' => $dbName, 'DB_USER' => (string) getenv('CMS_TEST_DB_USER'),
    'DB_PASS' => (string) getenv('CMS_TEST_DB_PASS'), 'DB_PREFIX' => 'cms_', 'DB_CHARSET' => 'utf8mb4',
    'SITE_URL' => 'https://cms.example.test', 'SITE_URL_PATH' => '', 'SITE_NAME' => 'Backup-Test', 'ADMIN_EMAIL' => 'admin@example.test',
    'AUTH_KEY' => str_repeat('a', 64), 'SECURE_AUTH_KEY' => str_repeat('b', 64), 'NONCE_KEY' => str_repeat('c', 64), 'JWT_SECRET' => str_repeat('d', 64),
    'CMS_DEBUG' => false, 'LOG_LEVEL' => 'warning', 'LOG_PATH' => $root . 'logs/', 'THEME_PATH' => $root . 'themes/', 'PLUGIN_PATH' => $root . 'plugins/',
    'UPLOAD_PATH' => $root . 'uploads/', 'UPLOAD_URL' => '/uploads', 'ASSETS_PATH' => $root . 'assets/', 'ASSETS_URL' => '/assets',
    'DEFAULT_THEME' => 'cms-default', 'CMS_ENCRYPTION_KEY' => $encryptionKey !== '' ? $encryptionKey : str_repeat('e', 64),
] as $constant => $value) {
    define($constant, $value);
}
if ($backupRoot !== '-') {
    define('CMS_BACKUP_PATH', rtrim($backupRoot, '/') . '/');
}
require_once $root . 'core/Version.php';
define('CMS_VERSION', \CMS\Version::CURRENT);
@mkdir($root . 'cache', 0755, true);
@mkdir($root . 'logs', 0755, true);
ini_set('log_errors', '1');
ini_set('error_log', $root . 'logs/harness.log');
require_once $root . 'core/autoload.php';
// Mehrere Datenbanken teilen sich die Testinstallation: Schema-Flags gelten je Datenbank, also vor jedem Schritt verwerfen.
foreach (glob($root . 'cache/db_*.flag') ?: [] as $flag) {
    @unlink($flag);
}

$out = ['action' => $action];
try {
    if ($action === 'install') {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . $dbName . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $out['install_errors'] = [];
        foreach (\CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4') as $query => $sql) {
            try {
                $pdo->exec($sql);
            } catch (PDOException $e) {
                $out['install_errors'][] = $query . ': ' . $e->getMessage();
            }
        }
        $statement = $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)');
        foreach (['db_schema_version' => \CMS\SchemaManager::SCHEMA_VERSION, 'installed_cms_version' => \CMS\Version::CURRENT] as $option => $value) {
            $statement->execute([$option, $value]);
        }
        $pdo = null;
    }

    $db = \CMS\Database::instance();
    $service = \CMS\Services\BackupService::getInstance();
    $session = static fn (): array => (array) $db->get_row('SELECT @@session.time_zone AS time_zone, @@session.sql_mode AS sql_mode');
    $out['session_before'] = $session();

    switch ($action) {
        case 'install':
            break;
        case 'encrypt-on':
        case 'encrypt-off':
            $service->setEncryptionEnabled($action === 'encrypt-on');
            $out['enabled'] = $service->isEncryptionEnabled();
            break;
        case 'backup-db':
            $out['result'] = $service->createStandaloneDatabaseBackup();
            break;
        case 'backup-full':
            $out['result'] = $service->createFullBackup();
            break;
        case 'validate':
            $out['result'] = $service->validateBackup($name, true);
            break;
        case 'restore':
            $out['result'] = $service->restoreBackup($name);
            break;
        case 'delete':
            $out['result'] = $service->deleteBackup($name);
            break;
        case 'preflight':
            foreach (['general', 'backup', 'schema', 'update'] as $profile) {
                $report = \CMS\Ops\Preflight::run($profile);
                $out['result'][$profile] = array_map(static fn (array $row): string => $row['key'] . '=' . $row['status'], $report->checks);
                $out['codes'][$profile] = $report->codes();
            }
            break;
        case 'list':
            $out['result'] = $service->listBackups(100);
            $out['storage'] = $service->getStorageStatus();
            break;
        case 'offsite':
            // S3-kompatibles Ziel ohne Netz: PUT legt das Objekt als Datei unter <bucket>/<Pfad> ab, HEAD prüft sie.
            $transport = static function (string $method, string $url, array $headers, ?string $body) use ($bucket): array {
                $path = $bucket . '/' . ltrim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/');
                if ($method === 'PUT' && !str_contains($path, '..')) {
                    @mkdir(dirname($path), 0700, true);
                    file_put_contents($path, (string) $body);

                    return ['success' => true, 'status' => 200, 'headers' => ['etag' => '"' . md5((string) $body) . '"'], 'body' => ''];
                }
                if ($method === 'HEAD' && is_file($path)) {
                    return ['success' => true, 'status' => 200, 'headers' => ['content-length' => (string) filesize($path)], 'body' => ''];
                }

                return ['success' => false, 'status' => 404, 'headers' => [], 'body' => '<Error><Code>NoSuchKey</Code></Error>'];
            };
            $offsite = new \CMS\Services\Backup\OffsiteBackupService(
                $db,
                $service->getBackupRoot(),
                static fn (): array => ['enabled' => '1', 'endpoint' => 's3.example.test', 'region' => 'eu-central-1', 'bucket' => 'backups',
                    'prefix' => 'site-a', 'access_key' => 'AKID', 'secret_key' => 'secret', 'path_style' => '1', 'keep_last' => '0', 'keep_days' => '0'],
                static fn (\CMS\Services\Backup\S3Config $config): \CMS\Services\Backup\S3Client => new \CMS\Services\Backup\S3Client($config, $transport)
            );
            $out['result'] = $offsite->uploadBackup($name);
            break;
        default:
            throw new \InvalidArgumentException('Unbekannte Aktion: ' . $action);
    }
    $out['session_after'] = $session();
} catch (\Throwable $e) {
    $out['exception'] = $e::class . ': ' . $e->getMessage();
}

echo "\n", json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
