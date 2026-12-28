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
 *   schema-cache-file Pfad des Existenz-Caches der Web-Requests (Database, Audit 4.3.6 PERF-08)
 *   preflight         CMS\Ops\Preflight::run() für general, backup, schema und update (je Zeile `key=status`, dazu die Codes)
 *   offsite <name> <bucket>  OffsiteBackupService::uploadBackup() an ein S3-Ziel, das ein lokales Verzeichnis nachbildet
 *   seed-secrets      Audit 4.2 AP-07: SMTP-Passwort (verschlüsselte Einstellung), TOTP-Secret (Konto 7) und Webhook-Geheimnis anlegen
 *   boot              Start-Migration wie beim Request: Bootstrap::migrateStoredSecrets() (über Reflection, echter Code)
 *   inspect-secrets   Schlüssel-ID und Klartext der drei Geheimnisse, Flag-Dateien `stored_secrets`, Audit-Prüfung
 *                     (`StoredSecretKeyReport`)
 *
 * `-` als Backup-Root: CMS_BACKUP_PATH bleibt undefiniert (Standard `<cmsRoot>/backups/`). Umgebung: CMS_TEST_DB_HOST,
 * CMS_TEST_DB_USER, CMS_TEST_DB_PASS; optional BR_ENCRYPTION_KEY (anderer Schlüssel = andere Installation),
 * BR_PREVIOUS_KEYS (CMS_ENCRYPTION_KEYS_PREVIOUS) und BR_KEEP_SCHEMA_FLAGS=1 (Schema-Flags nicht verwerfen, für den
 * Nachweis der einmaligen Start-Migration). Die Zeitzone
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
if ((string) getenv('BR_PREVIOUS_KEYS') !== '') {
    define('CMS_ENCRYPTION_KEYS_PREVIOUS', (string) getenv('BR_PREVIOUS_KEYS'));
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
if ((string) getenv('BR_KEEP_SCHEMA_FLAGS') !== '1') {
    foreach (glob($root . 'cache/db_*.flag') ?: [] as $flag) {
        @unlink($flag);
    }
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
        case 'schema-cache-file':
            // Audit 4.3.6 (PERF-08): Pfad des Existenz-Caches der Web-Requests (cache/db_runtime_exists_*.flag) dieser Datenbank.
            $out['file'] = (string) (new \ReflectionMethod(\CMS\Database::class, 'persistentSchemaCacheFile'))->invoke($db);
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
        case 'seed-secrets':
            $crypto = \CMS\Services\CryptoService::getInstance();
            \CMS\Services\SettingsService::getInstance()->set('mail', 'smtp_password', 'smtp-geheim-1', true);
            $db->execute("INSERT INTO cms_users (id, username, email, password, display_name, role, status) VALUES (7, 'rot7', 'rot7@example.test', 'x', 'Rot', 'admin', 'active')");
            $db->execute("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (7, 'mfa_secret', ?)", [$crypto->encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', \CMS\Services\CryptoService::CONTEXT_MFA, '7:mfa_secret')]);
            $db->execute("INSERT INTO cms_webhook_endpoints (id, name, url, events_json, secret_encrypted, is_active, created_by, created_at, updated_at) VALUES (3, 'Empfänger', 'https://hooks.example.com/in', '[\"order.paid\"]', '', 1, 7, NOW(), NOW())");
            $db->execute('UPDATE cms_webhook_endpoints SET secret_encrypted = ? WHERE id = 3', [$crypto->encrypt('webhook-geheim-3', 'settings', 'webhook:3')]);
            $out['current_key'] = $crypto->currentKeyId();
            break;
        case 'boot':
            $bootstrap = (new \ReflectionClass(\CMS\Bootstrap::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty($bootstrap, 'db'))->setValue($bootstrap, $db);
            (new \ReflectionMethod($bootstrap, 'migrateStoredSecrets'))->invoke($bootstrap);
            $out['flags'] = array_map('basename', glob($root . 'cache/db_runtime_stored_secrets_*.flag') ?: []);
            break;
        case 'inspect-secrets':
            $crypto = \CMS\Services\CryptoService::getInstance();
            $out['current_key'] = $crypto->currentKeyId();
            $read = static function (callable $decrypt): string {
                try {
                    return (string) $decrypt();
                } catch (\Throwable $e) {
                    return 'FEHLER ' . $e->getMessage();
                }
            };
            $setting = (string) $db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'mail.smtp_password'");
            $totp = (string) $db->get_var("SELECT meta_value FROM cms_user_meta WHERE user_id = 7 AND meta_key = 'mfa_secret'");
            $webhook = (string) $db->get_var('SELECT secret_encrypted FROM cms_webhook_endpoints WHERE id = 3');
            $out['key_ids'] = ['settings' => $crypto->keyIdOf($setting), 'mfa' => $crypto->keyIdOf($totp), 'webhooks' => $crypto->keyIdOf($webhook)];
            $out['plain'] = [
                'settings' => $read(static fn (): string => $crypto->decrypt($setting, \CMS\Services\CryptoService::CONTEXT_SETTINGS, 'mail.smtp_password')),
                'mfa' => $read(static fn (): string => $crypto->decrypt($totp, \CMS\Services\CryptoService::CONTEXT_MFA, '7:mfa_secret')),
                'webhooks' => $read(static fn (): string => $crypto->decrypt($webhook, 'settings', 'webhook:3')),
            ];
            $report = (new \CMS\Services\Security\StoredSecretKeyReport($db, $crypto))->collect();
            $out['report'] = $report;
            $out['audit'] = \CMS\Services\Security\StoredSecretKeyReport::summarize($report);
            $out['flags'] = array_map('basename', glob($root . 'cache/db_runtime_stored_secrets_*.flag') ?: []);
            break;
        default:
            throw new \InvalidArgumentException('Unbekannte Aktion: ' . $action);
    }
    $out['session_after'] = $session();
} catch (\Throwable $e) {
    $out['exception'] = $e::class . ': ' . $e->getMessage();
}

echo "\n", json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
