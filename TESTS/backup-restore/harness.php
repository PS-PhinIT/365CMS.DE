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
 *   maintenance       4.3.6 (INJECT-02/03): Tabellenwartung über SystemService (optimizeTables, repairTables, Tabellenzahl),
 *                     StatusService (repairDatabase, cleanupOverhead) und die Kennzahlen des Performance-Moduls
 *   db-layer          4.3.6 (CORE-06, INJECT-04): affected_rows() nach execute()/query()/delete(), LandingRepository,
 *                     StatusService::cleanupOrphans(), LIKE unter NO_BACKSLASH_ESCAPES
 *   verify-extract    4.3.6 (FILES-07): Nachprüfung entpackter Archiv-Einträge (Größe und CRC32) über Reflection
 *   linked-space      4.3.6 (FILES-02): entpackte Größe je Zielverzeichnis aus der Archivprüfung und Platzprüfung eines Linkziels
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

    if (getenv('BR_FOLDING') === '1') {
        // Dateisystem ohne Unterscheidung von Schreibweise und Unicode-Form: Ergebnis der Probe vorgeben.
        (new \ReflectionProperty($service, 'nameFolding'))->setValue($service, [rtrim(ABSPATH, '/') => ['case' => true, 'unicode' => true]]);
    }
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
        case 'maintenance':
            // Zuerst die Kennzahlen und StatusService (OPTIMIZE von SystemService leert data_free der MyISAM-Tabellen).
            require_once dirname(__DIR__, 2) . '/CMS/admin/modules/seo/PerformanceModule.php';
            $metrics = (new \ReflectionMethod(\PerformanceModule::class, 'getDatabaseMetrics'))->invoke(new \PerformanceModule());
            $status = \CMS\Services\StatusService::getInstance();
            // Systemstatus: Overhead und Größe nur über eigene Tabellen; Vergleichswerte direkt aus information_schema.
            $checks = $status->checkDatabase();
            $out['status_check'] = ['overhead' => $checks['overhead']['raw'] ?? null, 'overhead_action' => $checks['overhead']['action'] ?? '', 'size' => $checks['size']['raw'] ?? null];
            $reference = ['own_overhead' => 0, 'all_overhead' => 0, 'own_size' => 0, 'all_size' => 0];
            foreach ($db->get_results("SELECT TABLE_NAME AS n, TABLE_TYPE AS t, DATA_FREE AS f, DATA_LENGTH AS d, INDEX_LENGTH AS i FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()") as $row) {
                $own = str_starts_with(strtolower((string) $row->n), 'cms_');
                $free = $row->t === 'BASE TABLE' ? (int) $row->f : 0;
                $bytes = (int) $row->d + (int) $row->i;
                $reference['all_overhead'] += $free;
                $reference['all_size'] += $bytes;
                $reference['own_overhead'] += $own ? $free : 0;
                $reference['own_size'] += $own ? $bytes : 0;
            }
            $out['status_reference'] = $reference;
            foreach (['status_repair' => 'repairDatabase', 'status_overhead' => 'cleanupOverhead'] as $key => $method) {
                $result = $status->{$method}();
                $out[$key] = $result instanceof \CMS\WP_Error ? ['error' => $result->get_error_message()] : $result;
            }
            $system = \CMS\Services\SystemService::instance();
            $out['optimize'] = array_map('strval', array_keys($system->optimizeTables()));
            $out['repair'] = array_map('strval', array_keys($system->repairTables()));
            $out['cms_tables'] = $system->getDatabaseStatus()['cms_tables'] ?? null;
            $out['performance'] = ['table_count' => $metrics['table_count'] ?? null, 'names' => array_column((array) ($metrics['maintenance_plan'] ?? []), 'name')];
            break;
        case 'db-layer':
            require_once dirname(__DIR__, 2) . '/CMS/includes/functions/options-runtime.php';
            $p = $db->getPrefix();
            $db->execute("DELETE FROM {$p}landing_sections WHERE type IN ('feature', 'br-test')");
            $first = (int) $db->insert('landing_sections', ['type' => 'br-test', 'data' => '{}', 'sort_order' => 1]);
            $second = (int) $db->insert('landing_sections', ['type' => 'br-test', 'data' => '{}', 'sort_order' => 2]);
            $rows = [];
            $db->update('landing_sections', ['sort_order' => 7], ['type' => 'br-test']);
            $rows['update_two'] = $db->affected_rows();
            $db->delete('landing_sections', ['id' => $first]);
            $rows['delete_existing'] = $db->affected_rows();
            $db->delete('landing_sections', ['id' => $first]);
            $rows['delete_missing'] = $db->affected_rows();
            $db->execute("UPDATE {$p}landing_sections SET sort_order = 9 WHERE id = ?", [$second]);
            $rows['execute_update'] = $db->affected_rows();
            $db->get_var("SELECT COUNT(*) FROM {$p}landing_sections");
            $rows['after_select'] = $db->affected_rows();
            $db->query("DELETE FROM {$p}landing_sections WHERE id = " . $second);
            $rows['query_delete'] = $db->affected_rows();
            $db->execute("DELETE FROM {$p}landing_sections WHERE id = ?", [$second]);
            $rows['execute_delete_missing'] = $db->affected_rows();
            // Dokumentiertes Verhalten: ein SELECT über execute() setzt den Wert auf dessen rowCount() (hier 3 Zeilen).
            $db->update('landing_sections', ['sort_order' => 4], ['id' => 999999]);
            $db->execute('SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3')->fetchAll();
            $rows['execute_select'] = $db->affected_rows();
            $out['affected'] = $rows;

            $repository = new \CMS\Services\Landing\LandingRepository($db);
            $feature = $repository->saveFeature(null, ['title' => 'Test', 'description' => 'Beschreibung', 'icon' => '⭐'], 1);
            $db->update('landing_sections', ['sort_order' => 3], ['id' => 999999]);
            $out['landing'] = [
                'created' => $feature > 0,
                'delete_existing' => $repository->deleteFeature($feature),
                'delete_missing' => $repository->deleteFeature($feature),
                'left' => (int) $db->get_var("SELECT COUNT(*) FROM {$p}landing_sections WHERE id = ?", [$feature]),
            ];

            $db->execute("INSERT INTO {$p}login_attempts (username, ip_address, attempted_at) VALUES ('alt1', '192.0.2.1', DATE_SUB(NOW(), INTERVAL 100 DAY)), ('alt2', '192.0.2.2', DATE_SUB(NOW(), INTERVAL 120 DAY))");
            $db->update('landing_sections', ['sort_order' => 3], ['type' => 'nichts']);
            $out['orphans'] = \CMS\Services\StatusService::getInstance()->cleanupOrphans()['deleted'] ?? null;

            $out['session_nbe'] = str_contains((string) $db->get_var('SELECT @@SESSION.sql_mode'), 'NO_BACKSLASH_ESCAPES');
            $raw = new \PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $like = static function (string $sql, string $pattern) use ($raw): array {
                $statement = $raw->prepare($sql);
                $result = [];
                foreach (['a%b', 'axb', 'a\\%b'] as $value) {
                    $statement->execute([$value, $pattern]);
                    $result[] = (int) $statement->fetchColumn();
                }

                return $result;
            };
            $raw->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_BACKSLASH_ESCAPES')");
            $out['nbe_before'] = $like('SELECT ? LIKE ?', 'a' . \cms_escape_like('%') . 'b');
            $out['nbe_escape_bang'] = $like("SELECT ? LIKE ? ESCAPE '!'", 'a' . \cms_escape_like('%', '!') . 'b');
            $out['nbe_database_escape'] = $like("SELECT ? LIKE ? ESCAPE '!'", 'a' . \CMS\Database::escapeLike('%') . 'b');
            $raw->exec(\CMS\Database::sessionInitCommand('utf8mb4'));
            $out['nbe_after_init'] = [
                'mode' => str_contains((string) $raw->query('SELECT @@SESSION.sql_mode')->fetchColumn(), 'NO_BACKSLASH_ESCAPES'),
                'like' => $like('SELECT ? LIKE ?', 'a' . \cms_escape_like('%') . 'b'),
            ];
            break;
        case 'verify-extract':
            // Arbeitsverzeichnis auch bei einer Ausnahme entfernen (finally), sonst blieben br-extract-* im Temp-Verzeichnis liegen.
            $work = sys_get_temp_dir() . '/br-extract-' . getmypid() . '-' . bin2hex(random_bytes(3));
            $out['work'] = $work;
            $zip = new \ZipArchive();
            try {
                mkdir($work . '/x', 0700, true);
                $zip->open($work . '/a.zip', \ZipArchive::CREATE);
                $zip->addEmptyDir('uploads/leer/');
                $zip->addFromString('uploads/a.txt', 'Inhalt A');
                $zip->addFromString('uploads/sub/b.txt', 'Inhalt B');
                $zip->close();
                $zip->open($work . '/a.zip');
                $zip->extractTo($work . '/x');
                $verify = new \ReflectionMethod($service, 'assertExtractedRestoreEntries');
                $check = static function () use ($verify, $service, $zip, $work): string {
                    try {
                        $verify->invoke($service, $zip, $work . '/x');

                        return 'ok';
                    } catch (\Throwable $e) {
                        return $e->getMessage();
                    }
                };
                $out['intact'] = $check();
                file_put_contents($work . '/x/uploads/a.txt', 'Inhalt X');
                $out['crc'] = $check();
                file_put_contents($work . '/x/uploads/a.txt', 'Inhalt A');
                file_put_contents($work . '/x/uploads/sub/b.txt', 'kürzer');
                $out['size'] = $check();
                file_put_contents($work . '/x/uploads/sub/b.txt', 'Inhalt B');
                unlink($work . '/x/uploads/a.txt');
                $out['missing'] = $check();
                if ($name === 'throw') {
                    throw new \RuntimeException('absichtlicher Abbruch nach dem Anlegen des Arbeitsverzeichnisses');
                }
            } finally {
                try {
                    $zip->close();
                } catch (\Throwable) {
                    // nicht (mehr) geöffnet
                }
                exec('rm -rf ' . escapeshellarg($work));
            }
            break;
        case 'linked-space':
            $work = sys_get_temp_dir() . '/br-space-' . getmypid() . '-' . bin2hex(random_bytes(3));
            try {
                mkdir($work . '/ziel', 0700, true);
                symlink($work . '/ziel', $work . '/uploads');
                $inspect = new \ReflectionMethod($service, 'inspectRestoreArchive');
                $bytes = static function (array $entries) use ($inspect, $service, $work): mixed {
                    $zip = new \ZipArchive();
                    $zip->open($work . '/b.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
                    foreach ($entries as $entry => $content) {
                        str_ends_with($entry, '/') ? $zip->addEmptyDir($entry) : $zip->addFromString($entry, $content);
                    }
                    $zip->close();
                    $zip->open($work . '/b.zip');
                    try {
                        return $inspect->invoke($service, $zip)['directory_bytes'] ?? null;
                    } finally {
                        $zip->close();
                    }
                };
                $out['bytes_plain'] = $bytes(['uploads/' => '', 'uploads/a.txt' => '12345', 'uploads/s/b.txt' => '123456', 'themes/t/style.css' => '12345']);
                $out['bytes_wrapped'] = $bytes(['site/uploads/a.txt' => '12345678901', 'site/plugins/p/p.php' => '123']);
                $resolve = new \ReflectionMethod($service, 'resolveLinkedRestoreTarget');
                $free = (int) disk_free_space($work . '/ziel');
                foreach (['too_big' => $free + 1, 'fits' => 1024] as $key => $contentBytes) {
                    try {
                        $resolve->invoke($service, 'uploads', $work . '/uploads', $contentBytes);
                        $out[$key] = 'ok';
                    } catch (\Throwable $e) {
                        $out[$key] = $e->getMessage();
                    }
                }
                // Die Vorprüfung vor Snapshot und Datenbank muss die Größe aus der Archivprüfung übergeben (bis zur Nachprüfung: '').
                $source = (string) file_get_contents((new \ReflectionClass($service))->getFileName());
                $precheck = (string) strstr((string) strstr($source, 'private function assertRestorableFilesArchive('), 'private function resolveRestoreArchiveRoot(', true);
                $out['precheck_passes_size'] = str_contains($precheck, "\$this->resolveLinkedRestoreTarget((string) \$entry, \$targetPath, (int) (\$inspection['directory_bytes'][\$entry] ?? 0))");
            } finally {
                exec('rm -rf ' . escapeshellarg($work));
            }
            break;
        default:
            throw new \InvalidArgumentException('Unbekannte Aktion: ' . $action);
    }
    $out['session_after'] = $session();
} catch (\Throwable $e) {
    $out['exception'] = $e::class . ': ' . $e->getMessage();
}

echo "\n", json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
