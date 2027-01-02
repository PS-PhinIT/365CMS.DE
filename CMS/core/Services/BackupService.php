<?php
/**
 * Backup Service
 * 
 * Datensicherung (Datenbank + Dateien) mit Manifest, SHA-256-Prüfsummen, Validierung und Restore.
 * Speicherort: CMS_BACKUP_PATH (config/app.php, empfohlen außerhalb des Webroots), sonst CMS/backups/.
 * Option „backup_encryption“: Teile werden mit CryptoService (XChaCha20-Poly1305) als *.enc gespeichert.
 * uploadToS3() existiert, ist aber an keine Oberfläche und keinen Cron angebunden; emailDatabaseBackup() ist seit 4.2.12 entfernt.
 * 
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;
use CMS\Http\Client as HttpClient;
use CMS\Json;
use CMS\Logger;
use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use CMS\Services\Backup\PrivateBackupAreas;
use CMS\Services\Backup\RestoreJournal;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists(BackupService::class, false)) {

class BackupService
{
    private static ?self $instance = null;
    private Database $db;
    private HttpClient $httpClient;
    private ?string $backupRootPath = null;

    /** Option: neue Backups mit dem CryptoService-Schlüssel verschlüsseln ('1' = aktiv). */
    public const OPTION_ENCRYPTION = 'backup_encryption';
    /** Standard-Root ohne CMS_BACKUP_PATH (relativ zu ABSPATH, nur per .htaccess geschützt). */
    private const DEFAULT_BACKUP_DIRECTORY = 'backups';
    private const ENCRYPTED_FILE_SUFFIX = '.enc';
    private const ENCRYPTION_FORMAT = 'cmsenc2';
    /** Erste Zeile und letzte Anweisung jedes Dumps dieses Dienstes; fehlt die letzte, ist die Datei gekürzt. */
    private const DUMP_HEADER = '-- CMS Database Backup';
    private const DUMP_FOOTER = 'SET FOREIGN_KEY_CHECKS=1';
    /** Punkt-Präfix: collectBackupCandidates() listet Arbeitsverzeichnisse nicht als Backups. */
    private const DECRYPT_WORKSPACE_PREFIX = '.decrypt-';
    private const DECRYPT_WORKSPACE_MAX_AGE_SECONDS = 21600;
    /**
     * Audit 4.3 F7-4 (AP-433-04): Arbeitsverzeichnisse der Datei-Wiederherstellung im CMS-Verzeichnis (rename() verlangt
     * dasselbe Dateisystem wie uploads/, themes/, plugins/). Punkt-Präfix: auch das dokumentierte nginx-Beispiel (`/\.`)
     * sperrt die Arbeitsverzeichnisse; dazu 0700, `.htaccess` und `index.html` ab dem Anlegen.
     */
    private const RESTORE_STAGE_PREFIX = '.365cms_restore_stage_';
    private const RESTORE_ROLLBACK_PREFIX = '.365cms_restore_rollback_';
    /** Erkennt auch Reste aus 4.3.2 und älter (ohne Punkt); fremde Namen wie `365cms_restore_notes` nie. */
    private const RESTORE_WORKDIR_PATTERN = '/^\.?365cms_restore_(stage|rollback)_[a-f0-9]{16}$/';
    /** Über der Sperrdauer `backup` (7200 s): ein laufender Restore verliert sein Staging nie. */
    private const RESTORE_WORKDIR_MAX_AGE_SECONDS = 21600;
    private const MANIFEST_MAX_BYTES = 262144;
    private const DEFAULT_BACKUP_LIST_LIMIT = 25;

    /**
     * Codes der `RuntimeException` aus `restoreBackup()` (4.3.0, W2.4). 0 = abgebrochen, bevor sich am Bestand etwas
     * geändert hat (unbekannt, unvollständig, Prüfsumme, Entschlüsselung, kein Rollback-Snapshot). 75/76 auch, wenn die
     * Sperre `schema` belegt bzw. nicht anlegbar ist (Audit 4.3 F7-1, seit 4.3.3: Datenbank-Update läuft).
     */
    public const RESTORE_LOCK_ACTIVE = 75;
    public const RESTORE_LOCK_UNAVAILABLE = 76;
    /** Datenbank-Import gescheitert, der Rollback-Snapshot wurde zurückgespielt: Stand wie vorher. */
    public const RESTORE_ROLLED_BACK = 77;
    /** Datenbank-Import und automatischer Rückfall gescheitert: Bestand unklar. */
    public const RESTORE_ROLLBACK_FAILED = 78;
    /** Datenbank wiederhergestellt, das Datei-Archiv nicht: Bestand halb eingespielt. */
    public const RESTORE_FILES_FAILED = 79;
    private const MAX_BACKUP_LIST_LIMIT = 100;
    private const MAX_S3_REST_UPLOAD_BYTES = 26214400;
    private const BACKUP_NAME_PATTERN = '/^[a-z0-9][a-z0-9._-]{2,120}$/i';
    private const LEGACY_DATABASE_BACKUP_PATTERN = '/^database_[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}\.sql(?:\.gz)?$/i';
    /** Von diesem Service angelegte Backup-Verzeichnisse (inkl. Zähler-Suffix bei Namenskollision). */
    private const OWN_BACKUP_DIRECTORY_PATTERN = '/^(?:full|database)_backup_[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}(?:-[0-9]{1,2})?$/';
    private const MAX_BACKUP_NAME_ATTEMPTS = 50;
    private const MAX_HISTORY_ENTRIES = 200;
    /** Ein Backup-Verzeichnis ohne Manifest gilt erst nach dieser Zeit als abgebrochen statt „läuft noch“. */
    private const INCOMPLETE_BACKUP_GRACE_SECONDS = 3600;
    private const LEGACY_HTACCESS_CONTENT = 'deny from all';
    private const BACKUP_HTACCESS_CONTENT = "# Verweigert jeden direkten HTTP-Zugriff auf Backups.\n"
        . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n";
    private const S3_BUCKET_PATTERN = '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/';
    private const S3_ENDPOINT_PATTERN = '/^[a-z0-9.-]+$/i';
    private const S3_REGION_PATTERN = '/^[a-z0-9-]{2,40}$/i';
    /**
     * Gesicherte Inhalte. assets/ gehört zum Core-Release (gebündelte PHP-/JS-Bibliotheken) und wird
     * bei jedem Update ersetzt – ein Restore darf keine veralteten Bibliotheken zurückspielen.
     */
    private const FILE_BACKUP_DIRECTORIES = ['uploads', 'themes', 'plugins'];
    /** Ältere Vollbackups enthalten noch assets/; diese Einträge werden beim Restore übersprungen. */
    private const RESTORE_SKIPPED_LEGACY_DIRECTORIES = ['assets'];
    /** Update-Sperre, die `index.php`, `cron.php` und `cli.php` vor jedem Datenbankzugriff auswerten (Audit 4.3 CLI-01). */
    private const RESTORE_UPDATE_LOCK = 'cache/.update.lock';
    private const ALLOWED_DOWNLOAD_PARTS = ['database', 'files', 'private'];
    private const BACKUP_HASH_ALGORITHM = 'sha256';
    private const VALIDATION_CRITICAL_TABLE_SUFFIXES = ['users', 'settings', 'pages', 'posts'];
    private const VALIDATION_MAX_CRITICAL_TABLES = 6;
    // Plausibilitätsgrenzen gegen manipulierte Archive; realistisch genug für gewachsene Medienbibliotheken.
    private const RESTORE_MAX_ARCHIVE_ENTRIES = 250000;
    private const RESTORE_MAX_ARCHIVE_FILE_BYTES = 4294967296;
    private const RESTORE_MAX_ARCHIVE_UNCOMPRESSED_BYTES = 34359738368;
    private const RESTORE_FREE_SPACE_FACTOR = 1.1;
    /** So viele ausgelassene Links nennt das Manifest mit Pfad (Größengrenze MANIFEST_MAX_BYTES), der Rest zählt nur. */
    private const MAX_LISTED_LINKS = 20;

    /** @var array<string, array{case: bool, unicode: bool}> Ergebnis von nameFolding() je Verzeichnis */
    private array $nameFolding = [];
    
    /**
     * Singleton instance
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Private constructor
     */
    private function __construct()
    {
        $this->db = Database::instance();
        $this->httpClient = HttpClient::getInstance();
        $this->ensureBackupDir();
    }
    
    /**
     * Ensure backup directory exists
     */
    private function ensureBackupDir(): void
    {
        $backupRoot = $this->backupRoot();

        // Vor dem Anlegen prüfen, damit ein unzulässiger CMS_BACKUP_PATH kein Verzeichnis hinterlässt.
        $this->assertSafeBackupRoot($backupRoot);

        if (!is_dir($backupRoot) && !mkdir($backupRoot, 0750, true) && !is_dir($backupRoot)) {
            throw new \RuntimeException('Backup-Verzeichnis konnte nicht erstellt werden (CMS_BACKUP_PATH prüfen).');
        }

        $this->assertSafeBackupRoot($backupRoot);

        $htaccessPath = $backupRoot . '.htaccess';
        if (!is_file($htaccessPath)) {
            if (file_put_contents($htaccessPath, self::BACKUP_HTACCESS_CONTENT, LOCK_EX) === false) {
                throw new \RuntimeException('Backup-Schutzdatei konnte nicht geschrieben werden.');
            }
        } elseif (filesize($htaccessPath) <= 64) {
            // Alte Apache-2.2-Kurzform durch die 2.2/2.4-kompatible Variante ersetzen (fail-soft).
            $existing = file_get_contents($htaccessPath);
            if (is_string($existing) && strcasecmp(trim($existing), self::LEGACY_HTACCESS_CONTENT) === 0 && is_writable($htaccessPath)) {
                file_put_contents($htaccessPath, self::BACKUP_HTACCESS_CONTENT, LOCK_EX);
            }
        }

        $indexPath = $backupRoot . 'index.html';
        if (!is_file($indexPath) && file_put_contents($indexPath, '', LOCK_EX) === false) {
            throw new \RuntimeException('Backup-Indexdatei konnte nicht geschrieben werden.');
        }
    }
    
    /**
     * Create full backup (database + files)
     *
     * Seit 4.3.0 unter der Sperre `backup`: Belegt liefert `success=false` mit `error_code=lock_active`, ein nicht
     * anlegbares Sperrverzeichnis `lock_unavailable`.
     */
    public function createFullBackup(): array
    {
        self::runWithoutTimeLimit();

        return $this->reportBackupFailure('full', $this->withBackupLock('create-full', fn (): array => $this->buildFullBackup()));
    }

    /** 4.4.6: Ein kurzes Zeitlimit oder ein geschlossener Browser beendete Sicherung bzw. Import mittendrin. */
    private static function runWithoutTimeLimit(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
    }

    /**
     * Vollbackup ohne eigene Sperre (Aufrufer hält `backup`, z. B. die Rückfallsicherung der Wiederherstellung).
     *
     * Audit 4.3 CLI-09: Mit `$rollbackFor` (Name der einzuspielenden Sicherung) entsteht der Rollback-Snapshot einer
     * Wiederherstellung; kein `cms_backup_created` (keine Offsite-Kopie, keine Aufbewahrung, keine Entwarnung),
     * Manifest-Feld `rollback_for`.
     */
    private function buildFullBackup(string $rollbackFor = '', string $origin = ''): array
    {
        $backupPath = null;

        try {
            $encryption = $this->resolveEncryptionForNewBackup();
            $timestamp = date('Y-m-d_H-i-s');
            ['name' => $backupName, 'path' => $backupPath] = $this->createBackupDirectory("full_backup_{$timestamp}");
            
            // 1. Database backup
            $dbFile = $this->createDatabaseBackup($backupPath);
            
            // 2. Files backup
            $skippedLinks = [];
            $filesZip = $this->createFilesBackup($backupPath, $skippedLinks);
            // 4.4.6: privater Speicher als eigener Teil. Als weiterer Ordner im Datei-Archiv lehnten ältere Versionen die
            // ganze Sicherung ab.
            $privateAreas = [];
            $privateZip = $this->createPrivateBackup($backupPath, $skippedLinks, $privateAreas);
            $warnings = $this->describeArchiveProblems($backupPath, $filesZip, $privateZip, $privateAreas);
            $uncovered = PrivateBackupAreas::uncovered($this->db);
            if ($uncovered !== []) {
                $warnings[] = 'Geschützte Downloads nicht gesichert: Der Speicherordner ' . implode(', ', $uncovered)
                    . ' ist für Arbeitsdateien reserviert. Bitte in den Download-Einstellungen einen anderen Speicherordner wählen und diese Dateien getrennt sichern.';
            }
            if ($skippedLinks !== []) {
                $warnings[] = $this->describeSkippedLinks(['count' => count($skippedLinks), 'paths' => $skippedLinks]);
            }

            // 3. Optional verschlüsseln; Prüfsummen beziehen sich auf die gespeicherten (verschlüsselten) Dateien.
            if ($encryption !== null) {
                $dbFile = $this->encryptBackupPart($backupPath, $dbFile);
                $filesZip = $this->encryptBackupPart($backupPath, $filesZip);
                $privateZip = $this->encryptBackupPart($backupPath, $privateZip);
            }
            
            // 4. Create manifest
            $manifest = [
                'timestamp' => time(),
                'date' => $timestamp,
                'type' => 'full',
                'database' => $dbFile,
                'files' => $filesZip,
                'private' => $privateZip,
                'private_areas' => $privateAreas,
                'size' => $this->getDirectorySize($backupPath),
                'cms_version' => $this->getCmsVersion(),
                'checksums' => $this->buildBackupChecksums($backupPath, $dbFile, $filesZip, $privateZip),
            ];
            if ($skippedLinks !== []) {
                $manifest['skipped_links'] = [
                    'count' => count($skippedLinks),
                    'paths' => array_map(static fn (string $path): string => mb_substr(mb_scrub($path, 'UTF-8'), 0, 200), array_slice($skippedLinks, 0, self::MAX_LISTED_LINKS)),
                ];
            }
            if ($rollbackFor !== '') {
                $manifest['rollback_for'] = $rollbackFor;
            }
            if ($origin !== '') {
                $manifest['origin'] = $origin;
            }
            if ($encryption !== null) {
                $manifest['encryption'] = $encryption;
            }
            
            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if (!is_string($manifestJson) || file_put_contents($backupPath . 'manifest.json', $manifestJson, LOCK_EX) === false) {
                throw new \RuntimeException('Manifest konnte nicht geschrieben werden.');
            }
            
            // Log backup
            $this->logBackup('full', $backupName, $manifest['size']);
            if ($warnings !== []) {
                Logger::instance()->withChannel('backup')->warning('Vollsicherung mit Hinweisen erstellt.', ['backup' => $backupName, 'warnings' => $warnings]);
            }
            if ($rollbackFor === '') {
                $this->notifyBackupCreated($backupName, 'full');
            }
            
            return [
                'success' => true,
                'path' => $backupPath,
                'name' => $backupName,
                'manifest' => $manifest,
                'warnings' => $warnings,
            ];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->error('Full backup could not be created.', [
                'exception' => $e,
            ]);
            $this->discardIncompleteBackup($backupPath);
            return [
                'success' => false,
                'error' => $this->buildServiceErrorMessage('Vollständiges Backup konnte nicht erstellt werden.', $e),
            ];
        }
    }
    
    /**
     * Create database backup only
     */
    public function createDatabaseBackup(?string $targetDir = null): string
    {
        $targetDir = $this->resolveTargetDirectory($targetDir);
        $timestamp = date('Y-m-d_H-i-s');
        $baseFilename = "database_{$timestamp}.sql";
        $useCompression = extension_loaded('zlib');
        $filename = $useCompression ? $baseFilename . '.gz' : $baseFilename;
        $filepath = $targetDir . $filename;
        
        try {
            $this->writeDatabaseBackupFile($filepath, $useCompression);

            $size = @filesize($filepath);
            if (!is_int($size) || $size < 1) {
                throw new \RuntimeException('Die erzeugte SQL-Backupdatei ist leer oder nicht lesbar.');
            }
            
            return basename($filepath);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->error('Database backup file could not be created.', [
                'target_dir' => $targetDir,
                'exception' => $e,
            ]);
            throw $e;
        }
    }

    /**
     * Create standalone database backup with manifest container (seit 4.3.0 unter der Sperre `backup`)
     */
    public function createStandaloneDatabaseBackup(): array
    {
        return $this->reportBackupFailure('database', $this->withBackupLock('create-database', fn (): array => $this->buildStandaloneDatabaseBackup()));
    }

    /**
     * Wie `createFullBackup()` (`full`) bzw. `createStandaloneDatabaseBackup()` (`database`), mit Herkunft im Manifest-Feld
     * `origin` (4.4.0; `schedule` = Zeitplan).
     */
    public function createBackupWithOrigin(string $type, string $origin): array
    {
        return $type === 'full'
            ? $this->reportBackupFailure('full', $this->withBackupLock('schedule-full', fn (): array => $this->buildFullBackup('', $origin)))
            : $this->reportBackupFailure('database', $this->withBackupLock('schedule-database', fn (): array => $this->buildStandaloneDatabaseBackup($origin)));
    }

    private function buildStandaloneDatabaseBackup(string $origin = ''): array
    {
        $backupPath = null;

        try {
            $encryption = $this->resolveEncryptionForNewBackup();
            $timestamp = date('Y-m-d_H-i-s');
            ['name' => $backupName, 'path' => $backupPath] = $this->createBackupDirectory("database_backup_{$timestamp}");
            $dbFile = $this->createDatabaseBackup($backupPath);
            if ($encryption !== null) {
                $dbFile = $this->encryptBackupPart($backupPath, $dbFile);
            }

            $manifest = [
                'timestamp' => time(),
                'date' => $timestamp,
                'type' => 'database',
                'database' => $dbFile,
                'files' => '',
                'size' => $this->getDirectorySize($backupPath),
                'cms_version' => $this->getCmsVersion(),
                'checksums' => $this->buildBackupChecksums($backupPath, $dbFile),
            ];
            if ($origin !== '') {
                $manifest['origin'] = $origin;
            }
            if ($encryption !== null) {
                $manifest['encryption'] = $encryption;
            }

            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if (!is_string($manifestJson) || file_put_contents($backupPath . 'manifest.json', $manifestJson, LOCK_EX) === false) {
                throw new \RuntimeException('Manifest konnte nicht geschrieben werden.');
            }

            $this->logBackup('database', $backupName, (int) $manifest['size']);
            $this->notifyBackupCreated($backupName, 'database');

            return [
                'success' => true,
                'path' => $backupPath,
                'name' => $backupName,
                'manifest' => $manifest,
            ];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->error('Standalone database backup could not be created.', [
                'exception' => $e,
            ]);
            $this->discardIncompleteBackup($backupPath);

            return [
                'success' => false,
                'error' => $this->buildServiceErrorMessage('Datenbank-Backup konnte nicht erstellt werden.', $e),
            ];
        }
    }
    

    private function writeDatabaseBackupFile(string $filepath, bool $compress): void
    {
        $handle = $compress ? gzopen($filepath, 'wb9') : fopen($filepath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Backup-Datei konnte nicht geöffnet werden.');
        }

        try {
            $this->writeDatabaseDumpToWriter(function (string $chunk) use ($handle, $compress): void {
                $written = $compress ? gzwrite($handle, $chunk) : fwrite($handle, $chunk);
                if ($written === false || $written < strlen($chunk)) {
                    throw new \RuntimeException('SQL-Backup konnte nicht vollständig geschrieben werden.');
                }
            });
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                $compress ? gzclose($handle) : fclose($handle);
            }

            if (is_file($filepath)) {
                @unlink($filepath);
            }

            throw $e;
        }

        $compress ? gzclose($handle) : fclose($handle);
    }

    /**
     * @param callable(string): void $writer
     */
    private function writeDatabaseDumpToWriter(callable $writer): void
    {
        // Audit 4.2.0 AP-18.4: TIMESTAMP-Spalten in UTC lesen und den Dump in UTC einspielen. Die Sitzungszone folgt sonst
        // date('P') (Database::connect()); nach Zeitumstellung oder Umzug verschob die Wiederherstellung alle Zeitstempel.
        $restoreSession = $this->preserveSessionState($this->db->getPdo());
        try {
            $this->db->getPdo()->exec("SET time_zone = '+00:00'");
            $this->writeDatabaseDumpBody($writer);
        } finally {
            $restoreSession();
        }
    }

    /**
     * @param callable(string): void $writer
     */
    private function writeDatabaseDumpBody(callable $writer): void
    {
        $writer(self::DUMP_HEADER . "\n");
        $writer("-- Generated: " . date('Y-m-d H:i:s') . "\n");
        $writer("-- Database: " . DB_NAME . "\n\n");
        $writer("SET FOREIGN_KEY_CHECKS=0;\n");
        $writer("SET SQL_MODE=\"NO_AUTO_VALUE_ON_ZERO\";\n");
        $writer("SET time_zone = '+00:00';\n\n");

        $stmt = $this->db->query('SHOW TABLES');
        $tables = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        // 4.3.6 (INJECT-01): nur Tabellen dieser Installation (Präfix DB_PREFIX). Bis 4.3.5 sicherte der Dump jede Tabelle der
        // Datenbank samt `DROP TABLE`; Daten fremder Anwendungen gelangten so in Sicherungen und Offsite-Ziele, und eine
        // Wiederherstellung setzte deren Tabellen auf den alten Stand zurück. Exakter Vergleich in PHP (kein LIKE-Platzhalter).
        $prefix = $this->db->getPrefix();
        $tables = array_values(array_filter($tables, static fn (mixed $table): bool => is_string($table) && Database::hasTablePrefix($table, $prefix)));

        foreach ($tables as $table) {
            // Jeder Tabellenname wird gequotet; bis 4.2.17 fehlten Tabellen mit z. B. Bindestrich stillschweigend im Backup.
            if (!is_string($table) || $table === '') {
                continue;
            }

            $quotedTable = $this->quoteSqlIdentifier($table);
            $createStmt = $this->db->query("SHOW CREATE TABLE {$quotedTable}");
            $create = $createStmt->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($create) || !isset($create['Create Table'])) {
                continue;
            }

            $writer('-- Table: ' . str_replace(["\r", "\n"], ' ', $quotedTable) . "\n");
            $writer("DROP TABLE IF EXISTS {$quotedTable};\n");
            $writer($create['Create Table'] . ";\n\n");

            // Generierte Spalten (z. B. posts.has_locale_*) berechnet die Datenbank selbst;
            // Werte dafür lehnt MySQL beim Restore ab.
            // Release-Prüfung 4.1.0 (PERF, batch:3): vor der Datenabfrage ermitteln, denn solange das ungepufferte
            // Ergebnis offen ist, darf auf derselben Verbindung keine weitere Abfrage laufen.
            $generatedColumns = array_flip($this->getGeneratedColumns($table));
            $wroteRows = false;

            // Release-Prüfung 4.1.0 (PERF, batch:3): Zeilen ungepuffert streamen, statt die ganze Tabelle im
            // PHP-Speicher zu puffern (mysqlnd zählt den Puffer zum memory_limit). Das Dump-Format bleibt gleich;
            // PDO::quote() in createSqlValueLiteral() arbeitet clientseitig und ist dabei erlaubt.
            $restoreBuffering = $this->disableBufferedQueries();
            $dataStmt = null;
            try {
                $dataStmt = $this->db->query("SELECT * FROM {$quotedTable}");
                while ($row = $dataStmt->fetch(\PDO::FETCH_ASSOC)) {
                    if ($generatedColumns !== []) {
                        $row = array_diff_key($row, $generatedColumns);
                    }
                    $columns = implode(', ', array_map(fn (string $column): string => $this->quoteSqlIdentifier($column), array_keys($row)));
                    $values = array_map(fn ($value) => $this->createSqlValueLiteral($value), array_values($row));
                    $writer("INSERT INTO {$quotedTable} ({$columns}) VALUES (" . implode(', ', $values) . ");\n");
                    $wroteRows = true;
                }
            } finally {
                // Offenes Ergebnis immer schließen (auch wenn der Writer wirft), danach Pufferung wiederherstellen.
                if ($dataStmt instanceof \PDOStatement) {
                    $dataStmt->closeCursor();
                }
                $restoreBuffering();
            }

            if ($wroteRows) {
                $writer("\n");
            }
        }

        $writer(self::DUMP_FOOTER . ";\n");
    }

    /**
     * Sichert Zeitzone, sql_mode und Fremdschlüsselprüfung der Sitzung (MySQL/MariaDB) und liefert die Wiederherstellung.
     * Dump und Wiederherstellung setzen diese Werte; der Rest des Requests muss danach mit den alten weiterlaufen.
     *
     * @return \Closure(): void
     */
    private function preserveSessionState(\PDO $pdo): \Closure
    {
        try {
            if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return static function (): void {
                };
            }

            $state = $pdo->query('SELECT @@SESSION.time_zone, @@SESSION.sql_mode, @@SESSION.foreign_key_checks')->fetch(\PDO::FETCH_NUM);
        } catch (\Throwable) {
            return static function (): void {
            };
        }

        return static function () use ($pdo, $state): void {
            if (!is_array($state) || count($state) !== 3) {
                return;
            }

            try {
                // foreign_key_checks nimmt keinen gebundenen Wert an (MariaDB 1231), daher als Literal 0/1.
                $statement = $pdo->prepare('SET SESSION time_zone = ?, SESSION sql_mode = ?, SESSION foreign_key_checks = ' . ((int) $state[2] === 0 ? '0' : '1'));
                $statement->execute([(string) $state[0], (string) $state[1]]);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('backup')->warning('Sitzungswerte konnten nicht zurückgesetzt werden.', ['exception' => $e->getMessage()]);
            }
        };
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:3): Schaltet auf MySQL/MariaDB ungepufferte Abfragen ein und liefert eine
     * Funktion, die den vorherigen Zustand wiederherstellt. Andere Treiber (z. B. SQLite in Tests) bleiben unverändert.
     *
     * @return \Closure(): void
     */
    private function disableBufferedQueries(): \Closure
    {
        try {
            $pdo = $this->db->getPdo();
            if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return static function (): void {
                };
            }

            $attribute = \CMS\Database::mysqlAttribute('ATTR_USE_BUFFERED_QUERY');
            $previous = (bool) $pdo->getAttribute($attribute);
            $pdo->setAttribute($attribute, false);

            return static function () use ($pdo, $attribute, $previous): void {
                try {
                    $pdo->setAttribute($attribute, $previous);
                } catch (\Throwable) {
                    // Wiederherstellen darf das Backup nicht abbrechen.
                }
            };
        } catch (\Throwable) {
            return static function (): void {
            };
        }
    }

    /**
     * Berechnete Spalten (VIRTUAL/STORED bzw. PERSISTENT bei MariaDB). Nicht `%GENERATED%`: MySQL 8.0 markiert jede Spalte
     * mit `DEFAULT CURRENT_TIMESTAMP` als `DEFAULT_GENERATED`; bis 4.2.18 fehlten dadurch unter MySQL 8.0 alle solchen
     * Zeitstempel im Dump, und die Wiederherstellung setzte sie auf den Zeitpunkt des Einspielens.
     *
     * @return list<string>
     */
    private function getGeneratedColumns(string $table): array
    {
        try {
            $rows = $this->db->get_results(
                "SELECT COLUMN_NAME AS column_name
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = ?
                   AND (EXTRA LIKE '%VIRTUAL%' OR EXTRA LIKE '%STORED%' OR EXTRA LIKE '%PERSISTENT%')",
                [$table]
            ) ?: [];
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_map(static fn (object $row): string => (string) $row->column_name, $rows));
    }

    private function createSqlValueLiteral(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $quoted = $this->db->getPdo()->quote((string) $value);
        if (!is_string($quoted)) {
            throw new \RuntimeException('SQL value could not be quoted for backup export.');
        }

        return $quoted;
    }

    private function quoteSqlIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
    
    /**
     * Create files backup (uploads, themes, plugins)
     *
     * @param list<string> $skippedLinks wird um ausgelassene symbolische Links ergänzt
     */
    private function createFilesBackup(string $targetDir, array &$skippedLinks = []): string
    {
        $timestamp = date('Y-m-d_H-i-s');
        $filename = "files_{$timestamp}.zip";
        $filepath = $targetDir . $filename;
        
        if (!extension_loaded('zip')) {
            throw new \Exception('ZIP extension not loaded');
        }
        
        $zip = new \ZipArchive();
        
        if ($zip->open($filepath, \ZipArchive::CREATE) !== true) {
            throw new \Exception('Cannot create ZIP file');
        }
        
        // Add directories to backup
        foreach (self::FILE_BACKUP_DIRECTORIES as $dir) {
            $fullPath = ABSPATH . $dir;
            if (is_dir($fullPath)) {
                $this->addDirectoryToZip($zip, $fullPath, $dir, $skippedLinks);
            }
        }
        
        // Leere Archive legt libzip beim Schließen nicht an – Platzhalter-Verzeichnis sichert ein gültiges ZIP.
        if ($zip->numFiles === 0) {
            $zip->addEmptyDir(self::FILE_BACKUP_DIRECTORIES[0]);
        }

        // ZipArchive schreibt erst beim Schließen – ein Fehler hier (z. B. Speicherplatz) darf kein „erfolgreiches“ Backup ergeben.
        if (!$zip->close() || !is_file($filepath)) {
            throw new \RuntimeException('Datei-Archiv konnte nicht vollständig geschrieben werden.');
        }
        
        return basename($filepath);
    }
    
    /**
     * Archiv der Nutzdaten im privaten Speicher (4.4.6): geschützte Downloads, Anhänge aus Forum und Formularen, Rechnungen,
     * Medien-Papierkorb. Leere Zeichenkette, wenn es keinen dieser Bereiche gibt.
     *
     * @param list<string> $skippedLinks
     * @param list<string> $areas enthaltene Bereiche
     */
    private function createPrivateBackup(string $targetDir, array &$skippedLinks, array &$areas): string
    {
        $root = PrivateStorageService::getInstance()->root();
        $areas = array_values(array_filter(PrivateBackupAreas::all($this->db), static fn (string $area): bool => is_dir($root . $area)));
        if ($areas === []) {
            return '';
        }

        $filename = 'private_' . date('Y-m-d_H-i-s') . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($targetDir . $filename, \ZipArchive::CREATE) !== true) {
            throw new \RuntimeException('Archiv der privaten Dateien konnte nicht angelegt werden.');
        }
        foreach ($areas as $area) {
            // Der Ordnereintrag hält auch einen leeren Bereich fest: Die Wiederherstellung stellt ihn dann leer wieder her.
            $zip->addEmptyDir($area);
            $this->addDirectoryToZip($zip, $root . $area, $area, $skippedLinks, PrivateBackupAreas::EXCLUDED_CHILDREN);
        }
        if (!$zip->close() || !is_file($targetDir . $filename)) {
            throw new \RuntimeException('Archiv der privaten Dateien konnte nicht vollständig geschrieben werden.');
        }

        return $filename;
    }

    /**
     * Prüft die frisch geschriebenen Archive wie vor einer Wiederherstellung (4.4.6): Der Betreiber erfährt sofort, dass eine
     * Sicherung hier nicht einspielbar wäre, nicht erst im Notfall.
     *
     * @param list<string> $privateAreas
     * @return list<string>
     */
    private function describeArchiveProblems(string $backupPath, string $filesZip, string $privateZip, array $privateAreas): array
    {
        $warnings = [];
        foreach ([['Datei-Archiv', $filesZip, null], ['Private Dateien', $privateZip, $privateAreas]] as [$label, $file, $areas]) {
            if ($file === '') {
                continue;
            }
            $zip = new \ZipArchive();
            if ($zip->open($backupPath . $file) !== true) {
                throw new \RuntimeException($label . ': Archiv ist nach dem Schreiben nicht lesbar.');
            }
            $inspection = $this->inspectRestoreArchive($zip, $areas);
            $zip->close();
            if (!$inspection['valid']) {
                $warnings[] = $label . ': auf diesem Server so nicht wiederherstellbar. ' . $inspection['reason'];
            }
        }

        return $warnings;
    }

    /** @param array{count?: mixed, paths?: mixed} $links */
    private function describeSkippedLinks(array $links): string
    {
        $count = (int) ($links['count'] ?? 0);
        $paths = array_slice(array_values(array_filter((array) ($links['paths'] ?? []), 'is_string')), 0, 10);

        return $count . ' symbolische(r) Link(s) nicht gesichert, der Inhalt dahinter fehlt: ' . implode(', ', $paths) . ($count > count($paths) ? ', …' : '')
            . '. Die Linkziele bitte getrennt sichern.';
    }

    /**
     * Add directory to ZIP recursively
     *
     * @param list<string> $skippedLinks wird um die Archivpfade ausgelassener symbolischer Links ergänzt
     * @param list<string> $excludedChildren Einträge direkt unter `$path`, die nicht ins Archiv gehören
     */
    private function addDirectoryToZip(\ZipArchive $zip, string $path, string $basePath, array &$skippedLinks = [], array $excludedChildren = []): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        
        foreach ($files as $file) {
            if ($excludedChildren !== [] && in_array(explode('/', str_replace('\\', '/', $files->getSubPathname()), 2)[0], $excludedChildren, true)) {
                continue;
            }
            if ($file->isLink()) {
                $skippedLinks[] = $basePath . '/' . str_replace('\\', '/', $files->getSubPathname());
                continue;
            }
            if (!$file->isFile()) {
                continue;
            }

            // Relativen Pfad aus dem Iterator ableiten: realpath() würde bei symbolisch verlinkten
            // Basisverzeichnissen (z. B. uploads/ auf separatem Storage) falsche Archivpfade erzeugen.
            $subPath = str_replace('\\', '/', $files->getSubPathname());
            // 4.3.6 (FILES-02): Arbeitsverzeichnisse einer Wiederherstellung im Linkziel gehören nicht in die Sicherung.
            if (str_starts_with($subPath, self::RESTORE_STAGE_PREFIX) || str_starts_with($subPath, self::RESTORE_ROLLBACK_PREFIX)) {
                continue;
            }
            $relativePath = $basePath . '/' . $subPath;
            $zip->addFile($file->getPathname(), $relativePath);
        }
    }
    
    // AP-12 INFO-17 (entschieden 13.12.2026): emailDatabaseBackup() entfernt. Ein Datenbank-Dump per E-Mail legt Passwort-Hashes
    // und personenbezogene Daten unverschlüsselt in ein fremdes Postfach, scheitert an üblichen Anhanggrenzen und verlor bei aktiver
    // Mail-Warteschlange die Sicherung vor dem Versand (Datei gelöscht, Versand später „Anhang ist nicht lesbar“). Offsite-Kopien
    // laufen verschlüsselt über Backup\OffsiteBackupService.

    /**
     * Upload backup to S3 (AWS, DigitalOcean Spaces, etc.)
     */
    public function uploadToS3(string $backupPath, array $s3Config): bool
    {
        try {
            // Validate S3 config
            $required = ['endpoint', 'bucket', 'access_key', 'secret_key', 'region'];
            foreach ($required as $key) {
                if (!isset($s3Config[$key])) {
                    throw new \Exception("Missing S3 config: {$key}");
                }
            }
            
            // Upload über die signierte REST-API (SigV4). Ein SDK-Pfad war referenziert,
            // aber nie implementiert und führte bei installiertem AWS-SDK zu einem Fatal Error.
            return $this->uploadToS3WithREST($backupPath, $s3Config);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->error('Backup upload to S3 failed.', [
                'backup_path' => $backupPath,
                'exception' => $e,
            ]);
            return false;
        }
    }
    
    /**
     * Upload to S3 using REST API (without SDK)
     */
    private function uploadToS3WithREST(string $filePath, array $config): bool
    {
        if (!$this->isWithinBackupRoot($filePath) || !is_file($filePath) || !is_readable($filePath)) {
            return false;
        }

        if (!$this->isValidS3RestConfig($config)) {
            return false;
        }

        $bucket = strtolower(trim((string) $config['bucket']));
        $endpoint = strtolower(trim((string) $config['endpoint']));
        $region = strtolower(trim((string) ($config['region'] ?? 'us-east-1')));
        $accessKey = trim((string) $config['access_key']);
        $secretKey = (string) $config['secret_key'];

        $objectKey = basename($filePath);
        $encodedObjectKey = str_replace('%2F', '/', rawurlencode($objectKey));
        $host = $bucket . '.' . $endpoint;
        $url = 'https://' . $host . '/' . $encodedObjectKey;

        $fileSize = filesize($filePath);
        if ($fileSize === false || $fileSize < 1 || $fileSize > self::MAX_S3_REST_UPLOAD_BYTES) {
            return false;
        }

        $fileContent = file_get_contents($filePath);
        if (!is_string($fileContent) || $fileContent === '') {
            return false;
        }

        $contentType = $this->getMimeType($filePath);
        $payloadHash = hash('sha256', $fileContent);
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');

        $canonicalHeaders = 'content-type:' . $contentType . "\n"
            . 'host:' . $host . "\n"
            . 'x-amz-content-sha256:' . $payloadHash . "\n"
            . 'x-amz-date:' . $amzDate . "\n";
        $signedHeaders = 'content-type;host;x-amz-content-sha256;x-amz-date';
        $canonicalRequest = "PUT\n/{$encodedObjectKey}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
        $credentialScope = $dateStamp . '/' . $region . '/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);
        $signingKey = $this->getS3SignatureV4Key($secretKey, $dateStamp, $region);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $authorization = 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $credentialScope
            . ', SignedHeaders=' . $signedHeaders
            . ', Signature=' . $signature;
        
        try {
            $result = $this->httpClient->put($url, $fileContent, [
                'timeout' => 120,
                'connectTimeout' => 10,
                'headers' => [
                    'Content-Type: ' . $contentType,
                    'Content-Length: ' . $fileSize,
                    'Host: ' . $host,
                    'X-Amz-Content-Sha256: ' . $payloadHash,
                    'X-Amz-Date: ' . $amzDate,
                    'Authorization: ' . $authorization,
                ],
                'userAgent' => '365CMS-BackupService/1.0',
                'maxBytes' => 1048576,
            ]);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->error('Backup upload via S3 REST failed.', [
                'backup_path' => $filePath,
                'bucket' => (string) ($config['bucket'] ?? ''),
                'endpoint' => (string) ($config['endpoint'] ?? ''),
                'exception' => $e,
            ]);
            $result = ['success' => false];
        }
        
        return !empty($result['success']);
    }
    
    /**
     * Get backup history
     */
    public function getBackupHistory(int $limit = 20): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT * FROM {$this->db->getPrefix()}settings
                WHERE option_name LIKE 'backup_log_%'
                ORDER BY option_name DESC
                LIMIT ?
            ");
            
            if (!$stmt) {
                return [];
            }
            
            $stmt->execute([$limit]);
            
            $history = [];
            while ($row = $stmt->fetch(\PDO::FETCH_OBJ)) {
                $data = Json::decode($row->option_value ?? null, true, null);
                if (is_array($data)) {
                    $history[] = $data;
                }
            }
            
            return $history;
        } catch (\Exception $e) {
            Logger::instance()->withChannel('backup')->warning('Backup history could not be loaded.', [
                'limit' => $limit,
                'exception' => $e,
            ]);
            return [];
        }
    }

    private function getS3SignatureV4Key(string $secretKey, string $dateStamp, string $region): string
    {
        $dateKey = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $dateRegionKey = hash_hmac('sha256', $region, $dateKey, true);
        $dateRegionServiceKey = hash_hmac('sha256', 's3', $dateRegionKey, true);

        return hash_hmac('sha256', 'aws4_request', $dateRegionServiceKey, true);
    }
    
    /**
     * List available backups
     *
     * Liefert vollständige Backups (Manifest bzw. Legacy-SQL-Datei) sowie unvollständige, von diesem
     * Service angelegte Backup-Verzeichnisse (status = incomplete|pending), neueste zuerst.
     */
    public function listBackups(int $limit = self::DEFAULT_BACKUP_LIST_LIMIT): array
    {
        $limit = max(1, min(self::MAX_BACKUP_LIST_LIMIT, $limit));
        $backups = [];

        // Kandidaten (Verzeichnisse und Legacy-Dateien) gemeinsam nach Änderungszeit sortieren,
        // damit alte Einzel-Dumps neuere Verzeichnis-Backups nicht aus dem Limit verdrängen.
        foreach (array_keys($this->collectBackupCandidates()) as $item) {
            if (count($backups) >= $limit) {
                break;
            }

            $record = $this->readBackupRecord((string) $item);
            if ($record !== null) {
                $backups[] = $record;
            }
        }

        usort($backups, static fn (array $a, array $b): int => [(int) ($b['timestamp'] ?? 0), (string) ($b['name'] ?? '')]
            <=> [(int) ($a['timestamp'] ?? 0), (string) ($a['name'] ?? '')]);

        return $backups;
    }

    /**
     * Kompakter Backup-Status (z. B. für das Sicherheits-Audit): zählt nur vollständige Backups.
     *
     * @return array{count:int, incomplete:int, latest:array{name:string, type:string, timestamp:int}|null}
     */
    public function getBackupOverview(): array
    {
        $overview = ['count' => 0, 'incomplete' => 0, 'latest' => null];

        foreach (array_keys($this->collectBackupCandidates()) as $item) {
            $record = $this->readBackupRecord((string) $item);
            if ($record === null) {
                continue;
            }

            $status = (string) ($record['status'] ?? 'ok');
            if ($status === 'incomplete') {
                $overview['incomplete']++;
                continue;
            }

            if ($status !== 'ok') {
                continue;
            }

            $overview['count']++;
            $timestamp = (int) ($record['timestamp'] ?? 0);
            if ($overview['latest'] === null || $timestamp > $overview['latest']['timestamp']) {
                $overview['latest'] = [
                    'name' => (string) ($record['name'] ?? ''),
                    'type' => (string) ($record['type'] ?? 'database'),
                    'timestamp' => $timestamp,
                ];
            }
        }

        return $overview;
    }

    /**
     * Vollständige Sicherungen einer Art mit dem Herkunftskennzeichen `$origin` (4.4.0, Aufbewahrung des Zeitplans).
     *
     * @return array<string, int> Name => Zeitpunkt
     */
    public function backupsByOrigin(string $origin, string $type): array
    {
        $names = [];
        foreach ($this->completeRecords() as $record) {
            if ($origin !== '' && ($record['origin'] ?? '') === $origin && ($record['type'] ?? '') === $type) {
                $names[(string) $record['name']] = (int) $record['timestamp'];
            }
        }

        return $names;
    }

    /**
     * Zeitpunkt der jüngsten vollständigen Sicherung je Art, 0 = keine; ohne Rollback-Snapshots einer Wiederherstellung.
     *
     * @return array{full: int, database: int}
     */
    public function latestByType(): array
    {
        $latest = ['full' => 0, 'database' => 0];
        foreach ($this->completeRecords() as $record) {
            $type = (string) ($record['type'] ?? '');
            if (isset($latest[$type]) && empty($record['rollback_for'])) {
                $latest[$type] = max($latest[$type], (int) $record['timestamp']);
            }
        }

        return $latest;
    }

    /** @return iterable<array<string, mixed>> */
    private function completeRecords(): iterable
    {
        foreach (array_keys($this->collectBackupCandidates()) as $item) {
            $record = $this->readBackupRecord((string) $item);
            if ($record !== null && ($record['status'] ?? '') === 'ok') {
                yield $record;
            }
        }
    }

    /**
     * @return array<string, int> Backup-Name => Änderungszeit, neueste zuerst
     */
    private function collectBackupCandidates(): array
    {
        $backupRoot = $this->backupRoot();
        if (!is_dir($backupRoot)) {
            return [];
        }

        $items = scandir($backupRoot);
        if ($items === false) {
            return [];
        }

        $candidates = [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item === '.htaccess' || $item === 'index.html') {
                continue;
            }

            $path = $backupRoot . $item;
            if ((is_dir($path) && $this->isAllowedBackupName($item))
                || (is_file($path) && $this->isLegacyDatabaseBackupFile($item))
            ) {
                $candidates[$item] = (int) (@filemtime($path) ?: 0);
            }
        }

        arsort($candidates, SORT_NUMERIC);

        return $candidates;
    }

    /**
     * Liest ein einzelnes Backup (Verzeichnis mit Manifest, unvollständiges eigenes Verzeichnis oder Legacy-Dump).
     *
     * @return array<string, mixed>|null
     */
    private function readBackupRecord(string $item): ?array
    {
        $item = trim(basename($item));
        if ($item === '' || $item === '.htaccess' || $item === 'index.html') {
            return null;
        }

        $path = $this->backupRoot() . $item;

        if ($this->isLegacyDatabaseBackupFile($item)) {
            if (!is_file($path) || is_link($path) || !$this->isWithinBackupRoot($path)) {
                return null;
            }

            $timestamp = (int) (@filemtime($path) ?: 0);

            return [
                'name' => $item,
                'path' => $path,
                'timestamp' => $timestamp,
                'date' => $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : '-',
                'type' => 'database',
                'database' => $item,
                'files' => '',
                'size' => (int) (@filesize($path) ?: 0),
                'database_available' => true,
                'files_available' => false,
                'status' => 'ok',
                'error' => '',
            ];
        }

        if (!$this->isAllowedBackupName($item) || !is_dir($path) || is_link($path) || !$this->isWithinBackupRoot($path)) {
            return null;
        }

        $manifestFile = $path . DIRECTORY_SEPARATOR . 'manifest.json';
        $manifest = $this->readBackupManifest($manifestFile);

        if ($manifest === null) {
            // Fremde Verzeichnisse (z. B. performance-rollbacks/) sind keine Backups dieses Services.
            if (preg_match(self::OWN_BACKUP_DIRECTORY_PATTERN, $item) !== 1) {
                return null;
            }

            $modifiedAt = (int) (@filemtime($path) ?: 0);
            $inProgress = $modifiedAt > 0 && (time() - $modifiedAt) < self::INCOMPLETE_BACKUP_GRACE_SECONDS;

            return [
                'name' => $item,
                'path' => $path,
                'timestamp' => $modifiedAt,
                'date' => $modifiedAt > 0 ? date('Y-m-d H:i:s', $modifiedAt) : '-',
                'type' => str_starts_with($item, 'full_backup_') ? 'full' : 'database',
                'database' => '',
                'files' => '',
                'size' => $this->getDirectorySize($path),
                'database_available' => false,
                'files_available' => false,
                'status' => $inProgress ? 'pending' : 'incomplete',
                'error' => $inProgress
                    ? 'Backup wird gerade erstellt oder wurde soeben abgebrochen (noch kein Manifest).'
                    : 'Backup ist unvollständig: manifest.json fehlt oder ist beschädigt (z. B. Abbruch durch Zeitlimit, Speicherplatz oder Fehler).',
            ];
        }

        $timestamp = (int) ($manifest['timestamp'] ?? 0);
        if ($timestamp <= 0) {
            $timestamp = (int) (@filemtime($manifestFile) ?: 0);
        }

        $issues = [];
        $databaseFile = trim(basename((string) ($manifest['database'] ?? '')));
        $filesArchive = trim(basename((string) ($manifest['files'] ?? '')));
        // Audit 4.3 CLI-02: Ein Teil, der ein symbolischer Link ist (oder außerhalb des Roots liegt), macht die Sicherung
        // unvollständig. Sonst prüfte erst der Import den Root, nach Snapshot und ggf. eingespieltem Dump.
        $databaseLinked = $databaseFile !== '' && $this->isLinkedBackupPart($path . DIRECTORY_SEPARATOR . $databaseFile);
        $filesLinked = $filesArchive !== '' && $this->isLinkedBackupPart($path . DIRECTORY_SEPARATOR . $filesArchive);
        $databaseAvailable = $databaseFile !== '' && !$databaseLinked && is_file($path . DIRECTORY_SEPARATOR . $databaseFile);
        $filesAvailable = $filesArchive !== '' && !$filesLinked && is_file($path . DIRECTORY_SEPARATOR . $filesArchive);
        $privateArchive = trim(basename(is_string($manifest['private'] ?? null) ? $manifest['private'] : ''));
        $privatePath = $path . DIRECTORY_SEPARATOR . $privateArchive;
        $privateLinked = $privateArchive !== '' && $this->isLinkedBackupPart($privatePath);
        $privateAvailable = $privateArchive !== '' && !$privateLinked && is_file($privatePath);
        if ($databaseFile === '' && $filesArchive === '') {
            $issues[] = 'Manifest verweist auf keine Sicherungsdateien';
        }
        if ($databaseLinked) {
            $issues[] = 'Datenbank-Dump ist ein symbolischer Link (' . $databaseFile . ')';
        } elseif ($databaseFile !== '' && !$databaseAvailable) {
            $issues[] = 'Datenbank-Dump fehlt (' . $databaseFile . ')';
        }
        if ($filesLinked) {
            $issues[] = 'Datei-Archiv ist ein symbolischer Link (' . $filesArchive . ')';
        } elseif ($filesArchive !== '' && !$filesAvailable) {
            $issues[] = 'Datei-Archiv fehlt (' . $filesArchive . ')';
        }
        if ($privateArchive !== '' && !$privateAvailable) {
            $issues[] = ($privateLinked ? 'Archiv der privaten Dateien ist ein symbolischer Link (' : 'Archiv der privaten Dateien fehlt (') . $privateArchive . ')';
        }

        $manifest['name'] = $item;
        $manifest['path'] = $path;
        $manifest['timestamp'] = $timestamp;
        $manifest['database_available'] = $databaseAvailable;
        $manifest['files_available'] = $filesAvailable;
        $manifest['private_available'] = $privateAvailable;
        $manifest['status'] = $issues === [] ? 'ok' : 'incomplete';
        $manifest['error'] = $issues === [] ? '' : 'Backup ist unvollständig: ' . implode('; ', $issues) . '.';

        return $manifest;
    }

    /** Audit 4.3 CLI-02: Teil einer Sicherung, der kein eigener Eintrag im Backup-Verzeichnis ist (symbolischer Link oder Ziel außerhalb). */
    private function isLinkedBackupPart(string $path): bool
    {
        return is_link($path) || (file_exists($path) && !$this->isWithinBackupRoot($path));
    }

    /** @return array<string, mixed>|null */
    private function readBackupManifest(string $manifestFile): ?array
    {
        if (!is_file($manifestFile) || is_link($manifestFile)) {
            return null;
        }

        $manifestSize = @filesize($manifestFile);
        if ($manifestSize === false || $manifestSize < 2 || $manifestSize > self::MANIFEST_MAX_BYTES) {
            return null;
        }

        $manifestContents = @file_get_contents($manifestFile);
        if (!is_string($manifestContents) || $manifestContents === '') {
            return null;
        }

        $manifest = Json::decodeArray($manifestContents, []);

        return $manifest === [] ? null : $manifest;
    }

    /**
     * Liefert eine herunterladbare Backup-Datei (DB oder Dateien) für den Admin-Download.
     *
     * @return array{path:string,filename:string,content_type:string}|null
     */
    public function resolveDownloadableBackupFile(string $backupName, string $part = 'database'): ?array
    {
        $record = $this->findBackupRecord($backupName);
        if ($record === null) {
            return null;
        }

        $part = $this->normalizeDownloadPart($part);
        $path = match ($part) {
            'files' => $this->resolveBackupFilesArchivePath($record),
            'private' => $this->resolveBackupFilesArchivePath($record, 'private'),
            default => $this->resolveBackupDatabasePath($record),
        };

        if ($path === '' || !is_file($path) || !is_readable($path) || !$this->isWithinBackupRoot($path)) {
            return null;
        }

        return [
            'path' => $path,
            'filename' => basename($path),
            'content_type' => $this->getMimeType($path),
        ];
    }

    /**
     * Stellt ein Datenbank- oder Vollbackup wieder her.
     *
     * Seit 4.3.0 unter der Sperre `backup`: Wiederherstellung und Erstellen schließen sich aus. Belegt oder nicht
     * anlegbar wirft eine `RuntimeException` wie die übrigen Abbruchgründe; ihr Code sagt, wie weit der Lauf kam
     * (`RESTORE_*`, sonst 0).
     *
     * @return array{success:bool, restored_database:bool, restored_files:bool, rollback_backup:string, restored_private?:bool, skipped_tables?:list<string>, warnings?:list<string>}
     */
    public function restoreBackup(string $backupName): array
    {
        self::runWithoutTimeLimit();
        $lock = $this->acquireBackupLock('restore');
        if (!$lock instanceof JobLock) {
            throw new \RuntimeException((string) $lock['error'], ($lock['error_code'] ?? '') === 'lock_active' ? self::RESTORE_LOCK_ACTIVE : self::RESTORE_LOCK_UNAVAILABLE);
        }

        try {
            // Audit 4.3 F7-1 (4.3.3): Sperre `schema` für die ganze Wiederherstellung (Prüfung, Snapshot, Import, Rückfall),
            // damit kein Datenbank-Update gleichzeitig läuft. Reihenfolge immer backup → schema, beide ohne Warten.
            $schemaLock = $this->acquireRestoreSchemaLock();
            try {
                // Audit 4.3 F7-4: Reste abgebrochener Datei-Wiederherstellungen unter der Sperre aufräumen (auch freier Speicher).
                $this->cleanupAllRestoreDirectories();

                return $this->restoreBackupLocked($backupName);
            } finally {
                $schemaLock->release();
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Sperre `schema` für die Wiederherstellung (Audit 4.3 F7-1). Belegt: Code RESTORE_LOCK_ACTIVE (75), nicht
     * anlegbar: RESTORE_LOCK_UNAVAILABLE (76); in beiden Fällen ist nichts geändert.
     */
    private function acquireRestoreSchemaLock(): JobLock
    {
        try {
            $lock = JobLock::acquire('schema', 7200, 'backup:restore');
        } catch (JobLockException $e) {
            Logger::instance()->withChannel('backup')->error('Schema lock could not be opened for restore.', ['path' => $e->path(), 'reason' => $e->reason()]);

            throw new \RuntimeException('Die Sperrdatei für das Datenbank-Update konnte nicht angelegt werden; nichts wiederhergestellt. ' . $e->advice(), self::RESTORE_LOCK_UNAVAILABLE, $e);
        }
        if ($lock === null) {
            throw new \RuntimeException(JobLock::busyMessage('schema', 'Ein Datenbank-Update') . ' Die Wiederherstellung wurde nicht gestartet; nach dessen Ende erneut versuchen.', self::RESTORE_LOCK_ACTIVE);
        }

        return $lock;
    }

    /** Wartungsmodus laut Tabelle `settings` (ohne Zwischenspeicher: der Import ersetzt die Tabelle). */
    private function storedMaintenanceMode(): bool
    {
        try {
            return (string) $this->db->get_var(
                "SELECT option_value FROM {$this->db->getPrefix()}settings WHERE option_name = 'maintenance_mode' LIMIT 1"
            ) === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    private function storeMaintenanceMode(bool $active): void
    {
        try {
            $this->db->execute(
                "INSERT INTO {$this->db->getPrefix()}settings (option_name, option_value) VALUES ('maintenance_mode', ?)
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                [$active ? '1' : '0']
            );
            \CMS\Services\OptionStore::getInstance()->flush();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->error('Wartungsmodus nach dem Datenbank-Import nicht wiederhergestellt.', ['exception' => $e->getMessage()]);
        }
    }

    /**
     * Legt `cache/.update.lock` (Ablaufzeit 60 Minuten, wie beim Core-Update) für die Dauer des Datenbank-Imports an. Eine
     * schon aktive Sperre bleibt unangetastet; entfernt wird nur die eigene. Nicht anlegbar: ohne Sperre weiter (wie vor 4.3.1).
     * Seit 4.3.3 schließt die Sperre `schema` (ganze Wiederherstellung) das Datenbank-Update aus (Audit 4.3 F7-1); diese
     * Datei hält während des Imports nur Website, Cron und neu startende Prozesse fern.
     *
     * @param bool $takeOver Sperre eines abgebrochenen Laufs ersetzen; sonst bliebe die Website nach dem Erfolg bis zu deren Ablauf gesperrt
     * @return \Closure(): void gibt die Sperre frei
     */
    private function holdRestoreUpdateLock(bool $takeOver = false): \Closure
    {
        $path = ABSPATH . self::RESTORE_UPDATE_LOCK;
        $mtime = is_file($path) ? (int) @filemtime($path) : 0;
        if ($mtime > 0 && !$takeOver) {
            // Gleiche Auswertung wie in index.php: Ablaufzeit aus dem Inhalt, höchstens 60 Minuten ab Änderungszeit.
            $until = (int) trim((string) @file_get_contents($path, false, null, 0, 32));
            $until = $until > 0 ? min($until, $mtime + 3600) : $mtime + 3600;
            if ($until > time()) {
                return static function (): void {
                };
            }
        }
        $content = (string) (time() + 3600);
        if (!is_dir(dirname($path)) || @file_put_contents($path, $content, LOCK_EX) === false) {
            Logger::instance()->withChannel('backup')->warning('Update-Sperre für den Datenbank-Import nicht anlegbar; Website bleibt währenddessen erreichbar.', ['path' => self::RESTORE_UPDATE_LOCK]);

            return static function (): void {
            };
        }

        return static function () use ($path, $content): void {
            if (is_file($path) && trim((string) @file_get_contents($path, false, null, 0, 32)) === $content) {
                @unlink($path);
            }
        };
    }

    /** @return array{success:bool, restored_database:bool, restored_files:bool, rollback_backup:string, restored_private:bool, skipped_tables:list<string>, warnings:list<string>} */
    private function restoreBackupLocked(string $backupName): array
    {
        $record = $this->findBackupRecord($backupName);
        if ($record === null) {
            throw new \RuntimeException('Backup wurde nicht gefunden.');
        }

        if ((string) ($record['status'] ?? 'ok') !== 'ok') {
            throw new \RuntimeException((string) ($record['error'] ?? '') !== ''
                ? (string) $record['error'] . ' Wiederherstellung abgebrochen.'
                : 'Backup ist unvollständig; Wiederherstellung abgebrochen.');
        }

        $databasePath = $this->resolveBackupDatabasePath($record);
        $filesPath = $this->resolveBackupFilesArchivePath($record);
        $privatePath = $this->resolveBackupFilesArchivePath($record, 'private');
        $privateAreas = PrivateBackupAreas::filter((array) ($record['private_areas'] ?? []));

        if ($databasePath === '' && $filesPath === '') {
            throw new \RuntimeException('Backup enthält keine wiederherstellbaren Bestandteile.');
        }

        // Integrität und Archivstruktur vor dem (teuren) Rollback-Snapshot prüfen: beschädigte oder
        // veränderte Backups dürfen den Live-Bestand nicht überschreiben.
        $this->assertBackupPartIntegrity('Datenbank-Dump', $databasePath, (string) ($record['checksums']['database']['value'] ?? ''));
        $this->assertBackupPartIntegrity('Datei-Archiv', $filesPath, (string) ($record['checksums']['files']['value'] ?? ''));
        $this->assertBackupPartIntegrity('Private Dateien', $privatePath, (string) ($record['checksums']['private']['value'] ?? ''));

        $workspace = null;
        $restoredDatabase = false;
        $restoredFiles = false;
        $restoredPrivate = false;
        $warnings = [];
        $skippedTables = [];

        try {
            // Verschlüsselte Teile vorab vollständig entschlüsseln (authentifiziert); ein fehlender
            // Schlüssel oder eine manipulierte Datei bricht vor jeder Änderung am Live-Bestand ab.
            $databaseSource = $this->resolveReadableBackupPart('Datenbank-Dump', $record, $databasePath, $workspace)['path'];
            $filesSource = $this->resolveReadableBackupPart('Datei-Archiv', $record, $filesPath, $workspace)['path'];

            if ($filesSource !== '') {
                $this->assertRestorableFilesArchive($filesSource);
            }
            $privateSource = $this->resolveReadableBackupPart('Private Dateien', $record, $privatePath, $workspace)['path'];
            if ($privateSource !== '') {
                $this->assertRestorablePrivateArchive($privateSource, $privateAreas);
            }

            // 4.4.6: Nach einem abgebrochenen Import ist die Datenbank unvollständig; ein neuer Snapshot sicherte nur diesen
            // Stand. Der Snapshot des ersten Laufs bleibt der Rückfall.
            $interrupted = RestoreJournal::read();
            $rollbackName = $interrupted !== null ? $this->usableRollbackSnapshot($interrupted['rollback_backup']) : '';
            if ($rollbackName === '') {
                $rollbackBackup = $this->buildFullBackup($backupName);
                if (empty($rollbackBackup['success']) || empty($rollbackBackup['name'])) {
                    throw new \RuntimeException('Vor der Wiederherstellung konnte kein Sicherungs-Snapshot erstellt werden.');
                }
                $rollbackName = (string) $rollbackBackup['name'];
            }

            if ($databaseSource !== '') {
                // Audit 4.3 CLI-01: Der Dump legt `settings` neu an und damit meist `maintenance_mode = 0`. Während des
                // Imports sperrt `cache/.update.lock` Website, Cron und Konsole (vor jedem Datenbankzugriff, der Bestand ist
                // unvollständig); danach gilt der Wartungsmodus von vorher wieder, bevor die Dateien folgen.
                $maintenanceBefore = $this->storedMaintenanceMode();
                RestoreJournal::begin($backupName, $rollbackName);
                $releaseUpdateLock = $this->holdRestoreUpdateLock($interrupted !== null);
                try {
                    try {
                        $skippedTables = $this->restoreDatabaseDump($databaseSource);
                    } catch (\Throwable $e) {
                        // Audit 4.2.0 AP-18.4: Ein Dump, der mittendrin scheitert, hinterließ einen Teil-Restore.
                        throw $this->rollbackFailedDatabaseRestore($rollbackName, $e);
                    }
                    $restoredDatabase = true;
                    RestoreJournal::finish();
                    if ($skippedTables !== []) {
                        // 4.3.6 (INJECT-01): Sicherung bis 4.3.5 mit Tabellen anderer Anwendungen; diese bleiben unverändert.
                        Logger::instance()->withChannel('backup')->warning('Wiederherstellung: Tabellen ohne das Präfix dieser Installation bzw. fremde Anweisungen übersprungen.', [
                            'backup' => $backupName,
                            'tables' => array_slice($skippedTables, 0, 50),
                            'count' => count($skippedTables),
                        ]);
                    }
                    // 4.3.4 (NEW-07-2): Die eingespielten Daten können Geheimnisse mit einem früheren Schlüssel enthalten (Sicherung
                    // von vor einem Schlüsselwechsel). Das Flag des aktuellen Schlüsselrings vergessen, damit der nächste Request
                    // Einstellungen, TOTP und Webhook-Geheimnisse wieder auf den aktuellen Schlüssel bringt.
                    $this->db->forgetSchemaOnce('stored_secrets');
                    if ($maintenanceBefore) {
                        $this->storeMaintenanceMode(true);
                    }
                } finally {
                    $releaseUpdateLock();
                }
                // 4.6.1: Der gespeicherte Feed zeigte sonst bis zu fünf Minuten Texte, die nach der Sicherung gesperrt sind.
                FeedService::invalidatePublicFeedCache();
                \CMS\Hooks::doAction('cms_backup_database_restored', $backupName, $filesSource !== '');
            }

            if ($filesSource !== '') {
                try {
                    $this->restoreFilesArchive($filesSource, $warnings);
                } catch (\Throwable $e) {
                    if (!$restoredDatabase) {
                        throw $e;
                    }
                    throw new \RuntimeException('Datenbank wiederhergestellt, das Datei-Archiv nicht: '
                        . $this->sanitizeValidationMessage($e->getMessage()) . ' Rollback-Snapshot: ' . $rollbackName, self::RESTORE_FILES_FAILED, $e);
                }
                $restoredFiles = true;
            }

            if ($privateSource !== '') {
                try {
                    $this->restorePrivateArchive($privateSource, $privateAreas, $warnings);
                } catch (\Throwable $e) {
                    if (!$restoredDatabase && !$restoredFiles) {
                        throw $e;
                    }
                    throw new \RuntimeException('Datenbank und Datei-Archiv wiederhergestellt, die privaten Dateien nicht: '
                        . $this->sanitizeValidationMessage($e->getMessage()) . ' Rollback-Snapshot: ' . $rollbackName, self::RESTORE_FILES_FAILED, $e);
                }
                $restoredPrivate = true;
            } elseif ((string) ($record['type'] ?? '') === 'full' && !array_key_exists('private', $record)) {
                $warnings[] = $this->missingPrivatePartMessage() . ' Der private Speicher dieser Installation blieb unverändert.';
            }
        } finally {
            $this->removeDecryptWorkspace($workspace);
        }

        return [
            'success' => true,
            'restored_database' => $restoredDatabase,
            'restored_files' => $restoredFiles,
            'rollback_backup' => $rollbackName,
            // 4.3.6 (INJECT-01): Tabellen anderer Installationen aus dem Dump, die nicht eingespielt wurden.
            'skipped_tables' => $skippedTables,
            'restored_private' => $restoredPrivate,
            'warnings' => $warnings,
        ];
    }

    private function missingPrivatePartMessage(): string
    {
        return 'Diese Sicherung stammt aus einer Version vor 4.4.6 und enthält die Dateien des privaten Speichers nicht'
            . ' (geschützte Downloads, Rechnungen, Anhänge aus Formularen und Forum, Medien-Papierkorb).';
    }

    /** Snapshot eines abgebrochenen Laufs, sofern er noch vollständig vorhanden ist; sonst leer. */
    private function usableRollbackSnapshot(string $name): string
    {
        $record = $name !== '' ? $this->findBackupRecord($name) : null;

        return $record !== null && ($record['status'] ?? '') === 'ok' && $this->resolveBackupDatabasePath($record) !== '' ? $name : '';
    }

    /**
     * Spielt nach einer gescheiterten Datenbank-Wiederherstellung den Rollback-Snapshot ein (Stand unmittelbar davor) und
     * liefert die Ausnahme für den Aufrufer. Tabellen, die nur das gescheiterte Backup kannte, bleiben bestehen.
     */
    private function rollbackFailedDatabaseRestore(string $rollbackName, \Throwable $cause): \RuntimeException
    {
        $workspace = null;
        $reason = $this->sanitizeValidationMessage($cause->getMessage());

        try {
            $record = $this->findBackupRecord($rollbackName);
            $path = $record !== null ? $this->resolveBackupDatabasePath($record) : '';
            if ($record === null || $path === '') {
                throw new \RuntimeException('Rollback-Snapshot enthält keinen Datenbank-Dump.');
            }

            $this->assertBackupPartIntegrity('Rollback-Snapshot', $path, (string) ($record['checksums']['database']['value'] ?? ''));
            $this->restoreDatabaseDump($this->resolveReadableBackupPart('Rollback-Snapshot', $record, $path, $workspace)['path']);
            RestoreJournal::finish();
            Logger::instance()->withChannel('backup')->error('Database restore failed; rollback snapshot was restored.', [
                'rollback_backup' => $rollbackName,
                'exception' => $cause,
            ]);

            return new \RuntimeException('Datenbank-Wiederherstellung fehlgeschlagen; der vorherige Stand wurde aus dem Rollback-Snapshot '
                . $rollbackName . ' zurückgespielt. Ursache: ' . $reason, self::RESTORE_ROLLED_BACK, $cause);
        } catch (\Throwable $rollbackError) {
            Logger::instance()->withChannel('backup')->critical('Database restore and automatic rollback failed.', [
                'rollback_backup' => $rollbackName,
                'exception' => $cause,
                'rollback_exception' => $rollbackError->getMessage(),
            ]);

            return new \RuntimeException('Datenbank-Wiederherstellung fehlgeschlagen, automatischer Rückfall ebenfalls – Rollback-Snapshot '
                . $rollbackName . ' manuell wiederherstellen. Ursache: ' . $reason, self::RESTORE_ROLLBACK_FAILED, $cause);
        } finally {
            $this->removeDecryptWorkspace($workspace);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function validateBackup(string $backupName, bool $includeRestoreDryRun = false): array
    {
        $record = $this->findBackupRecord($backupName);
        if ($record === null) {
            throw new \RuntimeException('Backup wurde nicht gefunden.');
        }

        $databasePath = $this->resolveBackupDatabasePath($record);
        $filesPath = $this->resolveBackupFilesArchivePath($record);
        $criticalTables = $this->getCriticalTablesForValidation();

        $checks = [];
        $tableProbes = [];
        $restoreDryRun = [
            'requested' => $includeRestoreDryRun,
            'performed' => false,
            'status' => 'skipped',
            'message' => $includeRestoreDryRun
                ? 'Restore-Dry-Run wurde noch nicht ausgeführt.'
                : 'Restore-Dry-Run wurde nicht angefordert.',
            'tables' => [],
        ];

        $checks[] = $this->buildManifestValidationCheck($record);
        $workspace = null;

        try {
            if ($databasePath !== '') {
                [$databaseHashCheck, $resolvedDatabaseHash] = $this->buildFileHashValidationCheck(
                    'Datenbank-Dump SHA-256',
                    $databasePath,
                    (string) ($record['checksums']['database']['value'] ?? '')
                );
                $checks[] = $databaseHashCheck;
                [$readableDatabasePath, $decryptionCheck] = $this->buildDecryptionValidationCheck('Datenbank-Dump', $record, $databasePath, $workspace);
                if ($decryptionCheck !== null) {
                    $checks[] = $decryptionCheck;
                }

                if ($readableDatabasePath !== '') {
                    $tableProbes = $this->probeBackupTables($readableDatabasePath, $criticalTables);

                    if ($includeRestoreDryRun) {
                        $restoreDryRun = $this->runTemporaryDatabaseRestoreCheck($readableDatabasePath, $criticalTables, $resolvedDatabaseHash);
                    }
                } elseif ($includeRestoreDryRun) {
                    $restoreDryRun = [
                        'requested' => true,
                        'performed' => false,
                        'status' => 'blocked',
                        'message' => 'Restore-Dry-Run nicht möglich, da der Datenbank-Dump nicht entschlüsselt werden konnte.',
                        'tables' => [],
                    ];
                }
            } else {
                $checks[] = [
                    'label' => 'Datenbank-Dump',
                    'status' => 'blocked',
                    'current' => 'Fehlt',
                    'expected' => 'Lesbar',
                    'detail' => 'Dieses Backup enthält keinen lesbaren Datenbank-Dump.',
                ];

                if ($includeRestoreDryRun) {
                    $restoreDryRun = [
                        'requested' => true,
                        'performed' => false,
                        'status' => 'blocked',
                        'message' => 'Restore-Dry-Run nicht möglich, da kein Datenbank-Dump im Backup enthalten ist.',
                        'tables' => [],
                    ];
                }
            }

            if ($filesPath !== '') {
                [$filesHashCheck] = $this->buildFileHashValidationCheck(
                    'Datei-Archiv SHA-256',
                    $filesPath,
                    (string) ($record['checksums']['files']['value'] ?? '')
                );
                $checks[] = $filesHashCheck;
                [$readableFilesPath, $decryptionCheck] = $this->buildDecryptionValidationCheck('Datei-Archiv', $record, $filesPath, $workspace);
                if ($decryptionCheck !== null) {
                    $checks[] = $decryptionCheck;
                }
                if ($readableFilesPath !== '') {
                    $checks[] = $this->buildFilesArchiveValidationCheck($readableFilesPath);
                }
            }
            array_push($checks, ...$this->buildPrivateValidationChecks($record, $workspace));
        } finally {
            $this->removeDecryptWorkspace($workspace);
        }

        return [
            'backup' => [
                'name' => (string) ($record['name'] ?? $backupName),
                'type' => (string) ($record['type'] ?? 'backup'),
                'date' => (string) ($record['date'] ?? ''),
                'size_formatted' => isset($record['size']) ? $this->formatBytes((int) $record['size']) : '-',
                'cms_version' => (string) ($record['cms_version'] ?? 'unknown'),
                'database' => basename((string) ($record['database'] ?? '')),
                'files' => basename((string) ($record['files'] ?? '')),
                'private' => basename(is_string($record['private'] ?? null) ? $record['private'] : ''),
                'encrypted' => $this->getRecordEncryption($record) !== null,
            ],
            'summary' => $this->summarizeValidationStatuses($checks, $tableProbes, $restoreDryRun),
            'checks' => $checks,
            'table_probes' => $tableProbes,
            'restore_dry_run' => $restoreDryRun,
        ];
    }
    
    /**
     * Delete backup
     */
    public function deleteBackup(string $backupName): bool
    {
        try {
            $normalizedName = trim(basename($backupName));
            if ($normalizedName === '') {
                return false;
            }

            $backupPath = $this->backupRoot() . $normalizedName;

            if ($this->isLegacyDatabaseBackupFile($normalizedName) && is_file($backupPath) && $this->isWithinBackupRoot($backupPath)) {
                return unlink($backupPath);
            }

            $normalizedName = $this->normalizeBackupName($normalizedName);
            $backupPath = $this->backupRoot() . $normalizedName;

            if (!is_dir($backupPath) || !$this->isWithinBackupRoot($backupPath)) {
                return false;
            }

            // Nur erkannte Backups löschen – CMS_BACKUP_PATH kann auf ein gemeinsam genutztes Verzeichnis zeigen.
            if ($this->readBackupRecord($normalizedName) === null) {
                return false;
            }

            return $this->deleteDirectory($backupPath);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->warning('Backup could not be deleted.', [
                'backup_name' => $backupName,
                'exception' => $e,
            ]);
            return false;
        }
    }
    
    /**
     * Delete directory recursively
     */
    private function deleteDirectory(string $dir): bool
    {
        $normalizedDir = rtrim($dir, '\\/');

        if (!is_dir($normalizedDir) || !$this->isWithinBackupRoot($normalizedDir)) {
            return false;
        }
        
        $files = scandir($normalizedDir);
        if ($files === false) {
            return false;
        }
        
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $path = $normalizedDir . DIRECTORY_SEPARATOR . $file;
            if (is_link($path) || is_file($path)) {
                if (!unlink($path)) {
                    return false;
                }

                continue;
            }

            if (is_dir($path) && !$this->deleteDirectory($path)) {
                return false;
            }
        }
        
        return rmdir($normalizedDir);
    }

    /**
     * Manifest einer Sicherung (4.3.0, Konsole `backup:restore`), auch jenseits des Listen-Limits; null = unbekannt.
     *
     * @return array<string, mixed>|null
     */
    public function getBackupRecord(string $backupName): ?array
    {
        return $this->findBackupRecord($backupName);
    }

    /** @return array<string, mixed>|null */
    private function findBackupRecord(string $backupName): ?array
    {
        $normalizedName = trim(basename($backupName));
        if ($normalizedName === '') {
            return null;
        }

        // Direkt lesen statt über listBackups(): auch Backups jenseits des Listen-Limits bleiben erreichbar.
        return $this->readBackupRecord($normalizedName);
    }

    private function normalizeDownloadPart(string $part): string
    {
        $part = strtolower(trim($part));

        return in_array($part, self::ALLOWED_DOWNLOAD_PARTS, true) ? $part : 'database';
    }

    /** @param array<string, mixed> $record */
    private function resolveBackupDatabasePath(array $record): string
    {
        // Audit 4.3 CLI-02: keine Symlink-Teile lesen (Prüfung, Entschlüsselung, Dry-Run, Download).
        $name = trim(basename((string) ($record['name'] ?? '')));
        if ($name !== '' && $this->isLegacyDatabaseBackupFile($name)) {
            $path = $this->backupRoot() . $name;

            return is_file($path) && !$this->isLinkedBackupPart($path) ? $path : '';
        }

        $databaseFile = trim(basename((string) ($record['database'] ?? '')));
        if ($name === '' || $databaseFile === '') {
            return '';
        }

        $path = $this->backupRoot() . $name . DIRECTORY_SEPARATOR . $databaseFile;

        return is_file($path) && !$this->isLinkedBackupPart($path) ? $path : '';
    }

    /** @param array<string, mixed> $record */
    private function resolveBackupFilesArchivePath(array $record, string $part = 'files'): string
    {
        $name = trim(basename((string) ($record['name'] ?? '')));
        $filesArchive = trim(basename(is_string($record[$part] ?? null) ? $record[$part] : ''));
        if ($name === '' || $filesArchive === '') {
            return '';
        }

        $path = $this->backupRoot() . $name . DIRECTORY_SEPARATOR . $filesArchive;

        return is_file($path) && !$this->isLinkedBackupPart($path) ? $path : '';
    }

    /**
     * @return list<string> übersprungene Tabellen anderer Installationen (4.3.6, INJECT-01)
     */
    private function restoreDatabaseDump(string $filePath): array
    {
        if (!$this->isWithinBackupRoot($filePath) || !is_file($filePath) || !is_readable($filePath)) {
            throw new \RuntimeException('Backup-Dump ist nicht lesbar.');
        }

        // Der Dump setzt sql_mode, time_zone und foreign_key_checks; danach gelten wieder die Werte der Sitzung.
        $restoreSession = $this->preserveSessionState($this->db->getPdo());
        try {
            return $this->executeSqlBackupFileOnConnection($this->db->getPdo(), $filePath);
        } finally {
            $restoreSession();
            // Audit 4.3.6 (PERF-08): Der Dump ersetzt Tabellen samt Spalten. Existenzprüfungen (auch der Cache der
            // Web-Requests unter cache/, z. B. nach `backup:restore` auf der Konsole) danach neu aus der Datenbank lesen.
            $this->db->flushSchemaCache();
        }
    }

    /** @param list<string> $warnings wird um Hinweise zu symbolischen Links ergänzt */
    private function restoreFilesArchive(string $archivePath, array &$warnings = []): void
    {
        if (!$this->isWithinBackupRoot($archivePath) || !is_file($archivePath) || !is_readable($archivePath)) {
            throw new \RuntimeException('Backup-Archiv ist nicht lesbar.');
        }

        if (!extension_loaded('zip')) {
            throw new \RuntimeException('ZIP-Unterstützung ist für die Dateiwiederherstellung nicht verfügbar.');
        }

        $zip = new \ZipArchive();
        $zipResult = $zip->open($archivePath);
        if ($zipResult !== true) {
            throw new \RuntimeException('Backup-Archiv konnte nicht geöffnet werden.');
        }

        $inspection = $this->inspectRestoreArchive($zip);
        if (!$inspection['valid']) {
            $zip->close();
            throw new \RuntimeException('Backup-Archiv kann nicht wiederhergestellt werden: ' . $inspection['reason']);
        }

        $freeSpaceError = $this->checkRestoreFreeSpace($inspection['uncompressed_bytes']);
        if ($freeSpaceError !== '') {
            $zip->close();
            throw new \RuntimeException($freeSpaceError);
        }

        // Audit 4.3 F7-4: Arbeitsverzeichnisse gesperrt anlegen; entpackt wird in den Unterordner `archive`, damit die
        // Schutzdateien nicht im Wurzelverzeichnis des Archivs liegen. Scheitert etwas vor dem Verschieben, bleibt nichts liegen.
        $stagingRoot = '';
        $rollbackRoot = '';
        $extractRoot = '';
        try {
            $stagingRoot = $this->createProtectedRestoreDirectory(ABSPATH, self::RESTORE_STAGE_PREFIX);
            $rollbackRoot = $this->createProtectedRestoreDirectory(ABSPATH, self::RESTORE_ROLLBACK_PREFIX);
            $extractRoot = $stagingRoot . DIRECTORY_SEPARATOR . 'archive';
            if (!@mkdir($extractRoot, 0700) && !is_dir($extractRoot)) {
                throw new \RuntimeException('Temporäres Restore-Verzeichnis konnte nicht erstellt werden.');
            }
            if (!$zip->extractTo($extractRoot)) {
                throw new \RuntimeException('Backup-Archiv konnte nicht in das Staging-Verzeichnis entpackt werden.');
            }
            $this->assertExtractedRestoreEntries($zip, $extractRoot);
        } catch (\Throwable $e) {
            if ($stagingRoot !== '') {
                $this->removeDirectory($stagingRoot);
            }
            if ($rollbackRoot !== '') {
                $this->removeDirectory($rollbackRoot);
            }
            throw $e;
        } finally {
            $zip->close();
        }

        $sourceRoot = $this->resolveSafeRestoreArchiveRoot($extractRoot, $this->resolveRestoreArchiveRoot($extractRoot));
        if ($sourceRoot === '') {
            $this->removeDirectory($stagingRoot);
            $this->removeDirectory($rollbackRoot);
            throw new \RuntimeException('Backup-Archiv enthält keine sichere Restore-Struktur.');
        }

        $entries = $this->listDirectoryEntries($sourceRoot);
        if ($entries === []) {
            $this->removeDirectory($stagingRoot);
            $this->removeDirectory($rollbackRoot);
            throw new \RuntimeException('Backup-Archiv enthält keine wiederherstellbaren Dateien.');
        }

        // 4.3.6 (FILES-02): Ist ein Zielverzeichnis ein symbolischer Link (uploads/ auf separatem Speicher), bleibt der Link
        // bestehen und der Inhalt im Linkziel wird getauscht. Bis 4.3.5 wanderte der Link in das Rückfall-Verzeichnis, an seine
        // Stelle trat ein lokaler Ordner, und der externe Speicher hing nicht mehr am CMS. Alle Linkziele vor jeder Änderung prüfen.
        $linkedTargets = [];
        try {
            foreach ($entries as $entry) {
                $targetPath = rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . $entry;
                if (!in_array($entry, self::FILE_BACKUP_DIRECTORIES, true) || !is_link($targetPath)) {
                    continue;
                }
                $linkedTargets[$entry] = $this->resolveLinkedRestoreTarget($entry, $targetPath, (int) ($inspection['directory_bytes'][$entry] ?? 0));
            }
        } catch (\Throwable $e) {
            $this->removeDirectory($stagingRoot);
            $this->removeDirectory($rollbackRoot);
            throw $e;
        }

        $liveLinks = [];
        foreach (array_intersect($entries, self::FILE_BACKUP_DIRECTORIES) as $entry) {
            $liveLinks[$entry] = $this->collectLinks(rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . $entry);
        }

        $backedUpTargets = [];
        $restoredTargets = [];
        /** @var list<array{entry: string, target: string, stage: string, rollback: string, moved_out: list<string>, moved_in: list<string>}> $linkedSwaps */
        $linkedSwaps = [];

        try {
            foreach ($entries as $entry) {
                if (in_array($entry, self::RESTORE_SKIPPED_LEGACY_DIRECTORIES, true)) {
                    continue;
                }

                if (!in_array($entry, self::FILE_BACKUP_DIRECTORIES, true)) {
                    throw new \RuntimeException('Backup-Archiv enthält nicht erlaubte Zielpfade.');
                }

                $sourcePath = $sourceRoot . DIRECTORY_SEPARATOR . $entry;
                if (!is_dir($sourcePath)) {
                    throw new \RuntimeException('Backup-Archiv enthält einen ungültigen Verzeichniseintrag.');
                }

                if (isset($linkedTargets[$entry])) {
                    $linkedSwaps[] = $this->swapLinkedDirectoryContents($entry, $sourcePath, $linkedTargets[$entry]);
                    continue;
                }

                $targetPath = rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . $entry;
                $rollbackPath = $rollbackRoot . DIRECTORY_SEPARATOR . $entry;

                if (file_exists($targetPath) || is_link($targetPath)) {
                    if (!rename($targetPath, $rollbackPath)) {
                        throw new \RuntimeException('Bestehendes Zielverzeichnis konnte nicht in das Rollback verschoben werden: ' . $entry);
                    }

                    $backedUpTargets[] = $entry;
                }

                if (!rename($sourcePath, $targetPath)) {
                    throw new \RuntimeException('Backup-Dateien konnten nicht in das Ziel verschoben werden: ' . $entry);
                }

                $restoredTargets[] = $entry;
            }
        } catch (\Throwable $e) {
            $strandedLinked = [];
            foreach (array_reverse($linkedSwaps) as $swap) {
                if (!$this->rollbackLinkedDirectorySwap($swap)) {
                    $strandedLinked[] = $swap['entry'] . ' (' . basename($swap['rollback']) . ' in ' . $swap['target'] . ')';
                }
            }

            foreach (array_reverse($restoredTargets) as $entry) {
                $targetPath = rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . $entry;
                $stagingPath = $sourceRoot . DIRECTORY_SEPARATOR . $entry;

                if (file_exists($targetPath)) {
                    @rename($targetPath, $stagingPath);
                }
            }

            foreach (array_reverse($backedUpTargets) as $entry) {
                $targetPath = rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . $entry;
                $rollbackPath = $rollbackRoot . DIRECTORY_SEPARATOR . $entry;

                if (file_exists($rollbackPath) || is_link($rollbackPath)) {
                    @rename($rollbackPath, $targetPath);
                }
            }

            $this->removeDirectory($stagingRoot);
            // Audit 4.3 F7-4: Liegt nach dem Zurückverschieben noch ein Live-Verzeichnis im Rückfall-Verzeichnis, ist es dessen
            // einzige Kopie: nicht löschen (es bleibt gesperrt), sondern melden.
            $stranded = array_values(array_filter($backedUpTargets, static fn (string $entry): bool => file_exists($rollbackRoot . DIRECTORY_SEPARATOR . $entry)));
            if ($stranded === []) {
                $this->removeDirectory($rollbackRoot);
                if ($strandedLinked === []) {
                    throw $e;
                }
            }
            Logger::instance()->withChannel('backup')->error('Rückfall-Verzeichnis nach gescheitertem Zurückverschieben behalten.', [
                'directory' => basename($rollbackRoot),
                'entries' => $stranded,
                'linked' => $strandedLinked,
            ]);
            $details = array_merge(
                $stranded !== [] ? ['Rückfall-Verzeichnis ' . basename($rollbackRoot) . ' enthält noch Live-Daten (' . implode(', ', $stranded) . ')'] : [],
                $strandedLinked !== [] ? ['Linkziele mit verbliebenem Rückfall-Verzeichnis: ' . implode(', ', $strandedLinked)] : []
            );
            throw new \RuntimeException($e->getMessage() . ' ' . implode('; ', $details) . '; nicht gelöscht, bitte zurückverschieben.', (int) $e->getCode(), $e);
        }

        foreach ($linkedSwaps as $swap) {
            $this->removeDirectory($swap['stage']);
            $this->removeDirectory($swap['rollback']);
        }
        $this->removeDirectory($stagingRoot);
        $this->removeDirectory($rollbackRoot);
        foreach ($liveLinks as $entry => $links) {
            array_push($warnings, ...$this->recreateLinks(rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . $entry, $entry, $links));
        }
    }

    /**
     * 4.4.6: Private Dateien einspielen. Getauscht wird der Inhalt je Bereich im Ziel selbst (wie bei symbolisch verlinkten
     * Ordnern), weil CMS_PRIVATE_PATH auf einem anderen Dateisystem liegen darf. Bereiche, die das Archiv nicht enthält, und die
     * Ausnahmen aus PrivateBackupAreas bleiben unberührt.
     *
     * @param list<string> $areas
     * @param list<string> $warnings
     */
    private function restorePrivateArchive(string $archivePath, array $areas, array &$warnings): void
    {
        $storage = PrivateStorageService::getInstance();
        $zip = new \ZipArchive();
        if (!$this->isWithinBackupRoot($archivePath) || $zip->open($archivePath) !== true) {
            throw new \RuntimeException('Archiv der privaten Dateien ist nicht lesbar.');
        }

        $stagingRoot = '';
        $swaps = [];
        $links = [];
        try {
            $inspection = $this->inspectRestoreArchive($zip, $areas);
            if (!$inspection['valid']) {
                throw new \RuntimeException('Archiv der privaten Dateien kann nicht wiederhergestellt werden: ' . $inspection['reason']);
            }
            $stagingRoot = $this->createProtectedRestoreDirectory($storage->root(), self::RESTORE_STAGE_PREFIX);
            $extractRoot = $stagingRoot . DIRECTORY_SEPARATOR . 'archive';
            if (!@mkdir($extractRoot, 0700) || !$zip->extractTo($extractRoot)) {
                throw new \RuntimeException('Private Dateien konnten nicht entpackt werden.');
            }
            $this->assertExtractedRestoreEntries($zip, $extractRoot);
            if (!$this->isDirectoryTreeInsideRootAndLinkFree($extractRoot, (string) realpath($extractRoot))) {
                throw new \RuntimeException('Archiv der privaten Dateien enthält keine sichere Struktur.');
            }
            foreach ((array) ($inspection['directories'] ?? []) as $area) {
                $target = $this->resolveLinkedRestoreTarget($area, $storage->path($area), (int) ($inspection['directory_bytes'][$area] ?? 0));
                $links[$area] = $this->collectLinks($target);
                $swaps[] = $this->swapLinkedDirectoryContents($area, $extractRoot . DIRECTORY_SEPARATOR . $area, $target, PrivateBackupAreas::EXCLUDED_CHILDREN);
            }
        } catch (\Throwable $e) {
            $stranded = [];
            foreach (array_reverse($swaps) as $swap) {
                if (!$this->rollbackLinkedDirectorySwap($swap)) {
                    $stranded[] = $swap['entry'] . ' (' . basename($swap['rollback']) . ')';
                }
            }
            if ($stranded !== []) {
                throw new \RuntimeException($e->getMessage() . ' Rückfall-Verzeichnisse mit Live-Daten: ' . implode(', ', $stranded) . '; nicht gelöscht, bitte zurückverschieben.', 0, $e);
            }
            throw $e;
        } finally {
            $zip->close();
            if ($stagingRoot !== '') {
                $this->removeDirectory($stagingRoot);
            }
        }

        foreach ($swaps as $swap) {
            $this->removeDirectory($swap['stage']);
            $this->removeDirectory($swap['rollback']);
            $storage->path($swap['entry']); // Zugriffssperre (.htaccess) ergänzen, falls sie im Archiv fehlte
            array_push($warnings, ...$this->recreateLinks($swap['target'], $swap['entry'], $links[$swap['entry']] ?? []));
        }
    }

    /**
     * Symbolische Links unter einem Verzeichnis (4.4.6). Sicherungen enthalten sie nicht; ohne Merken wären eingebundene Ordner
     * nach einer Wiederherstellung weg.
     *
     * @return array<string, string> relativer Pfad → Linkziel
     */
    private function collectLinks(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $links = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($iterator as $item) {
            $subPath = $iterator->getSubPathname();
            if ($item->isLink() && !str_starts_with($subPath, self::RESTORE_STAGE_PREFIX) && !str_starts_with($subPath, self::RESTORE_ROLLBACK_PREFIX)) {
                $links[$subPath] = (string) @readlink($item->getPathname());
            }
        }

        return $links;
    }

    /**
     * Legt Links wieder an, an deren Stelle das Archiv nichts enthielt; liefert Hinweise zu allen übrigen.
     *
     * @param array<string, string> $links
     * @return list<string>
     */
    private function recreateLinks(string $directory, string $label, array $links): array
    {
        $lost = [];
        foreach ($links as $subPath => $target) {
            $path = $directory . DIRECTORY_SEPARATOR . $subPath;
            if (is_link($path) && @readlink($path) === $target) {
                continue;
            }
            if ($target === '' || file_exists($path) || (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0755, true)) || !@symlink($target, $path)) {
                $lost[] = $label . '/' . $subPath;
            }
        }

        return $lost === [] ? [] : [count($lost) . ' symbolische(r) Link(s) nicht wieder angelegt: ' . implode(', ', array_slice($lost, 0, 10)) . (count($lost) > 10 ? ', …' : '')
            . '. Die Dateien am Linkziel sind unverändert.'];
    }

    /**
     * 4.3.6 (FILES-02): Linkziel eines symlinkten Zielverzeichnisses: muss ein beschreibbares Verzeichnis sein und Platz für das
     * 1,1-Fache des entpackten Inhalts haben (`$contentBytes`, aus der Archivprüfung). Die Vorprüfung vor Snapshot und Datenbank
     * (assertRestorableFilesArchive) und der Datei-Restore rufen sie auf; sonst wird vor jeder Änderung abgelehnt.
     */
    private function resolveLinkedRestoreTarget(string $entry, string $targetPath, int $contentBytes): string
    {
        $real = realpath($targetPath);
        if ($real !== false && is_dir($real) && !is_link($targetPath) && !is_writable($real)) {
            throw new \RuntimeException('Zielverzeichnis ' . $entry . ' ist nicht beschreibbar; Wiederherstellung abgebrochen.');
        }
        if ($real === false || !is_dir($real)) {
            throw new \RuntimeException('Zielverzeichnis ' . $entry . ' ist ein symbolischer Link ohne gültiges Verzeichnis als Ziel; Wiederherstellung abgebrochen.');
        }
        if (!is_writable($real)) {
            throw new \RuntimeException('Zielverzeichnis ' . $entry . ' ist ein symbolischer Link auf ein nicht beschreibbares Verzeichnis; Wiederherstellung abgebrochen.');
        }
        if ($contentBytes > 0) {
            $free = @disk_free_space($real);
            $needed = (int) ceil($contentBytes * self::RESTORE_FREE_SPACE_FACTOR);
            if (is_float($free) && $free < $needed) {
                throw new \RuntimeException('Nicht genug freier Speicherplatz im ' . (is_link($targetPath) ? 'Linkziel von ' : 'Zielverzeichnis ') . $entry . ' (benötigt ca. ' . $this->formatBytes($needed)
                    . ', frei: ' . $this->formatBytes((int) $free) . '); Wiederherstellung abgebrochen.');
            }
        }

        return $real;
    }

    /**
     * 4.3.6 (FILES-02): Tauscht den Inhalt des Linkziels gegen den entpackten Stand. Arbeits- und Rückfall-Verzeichnis liegen im
     * Linkziel selbst (gesperrt, Präfix wie im CMS-Verzeichnis), damit jedes Verschieben auf demselben Dateisystem bleibt; der
     * entpackte Stand wird dorthin kopiert, wenn er auf einem anderen Dateisystem liegt. Scheitert ein Schritt, gilt wieder
     * der vorherige Inhalt.
     *
     * @param list<string> $keep Einträge direkt im Ziel, die liegen bleiben (4.4.6, privater Speicher)
     * @return array{entry: string, target: string, stage: string, rollback: string, moved_out: list<string>, moved_in: list<string>}
     */
    private function swapLinkedDirectoryContents(string $entry, string $sourcePath, string $realTarget, array $keep = []): array
    {
        $swap = ['entry' => $entry, 'target' => $realTarget, 'stage' => '', 'rollback' => '', 'moved_out' => [], 'moved_in' => []];
        try {
            $swap['stage'] = $this->createProtectedRestoreDirectory($realTarget, self::RESTORE_STAGE_PREFIX);
            $swap['rollback'] = $this->createProtectedRestoreDirectory($realTarget, self::RESTORE_ROLLBACK_PREFIX);
            $stageContent = $swap['stage'] . DIRECTORY_SEPARATOR . 'content';
            $rollbackContent = $swap['rollback'] . DIRECTORY_SEPARATOR . 'content';
            if (!@mkdir($rollbackContent, 0700)) {
                throw new \RuntimeException('Rückfall-Verzeichnis im Linkziel von ' . $entry . ' konnte nicht angelegt werden.');
            }
            if (!@rename($sourcePath, $stageContent)) {
                $this->copyDirectoryTree($sourcePath, $stageContent);
            }

            // Arbeits- und Rückfall-Verzeichnisse bleiben liegen: die dieses Laufs und Reste früherer Läufe. Ein älteres
            // Rückfall-Verzeichnis kann die einzige Kopie eines früheren Stands sein; im neuen Rückfall-Verzeichnis würde es nach
            // einer erfolgreichen Wiederherstellung mitgelöscht. Sicherungen lassen diese Namen ebenso aus (addDirectoryToZip).
            foreach ($this->listDirectoryEntries($realTarget) as $child) {
                if (str_starts_with($child, self::RESTORE_STAGE_PREFIX) || str_starts_with($child, self::RESTORE_ROLLBACK_PREFIX) || in_array($child, $keep, true)) {
                    continue;
                }
                if (!@rename($realTarget . DIRECTORY_SEPARATOR . $child, $rollbackContent . DIRECTORY_SEPARATOR . $child)) {
                    throw new \RuntimeException('Bestehender Inhalt im Linkziel von ' . $entry . ' konnte nicht in das Rollback verschoben werden.');
                }
                $swap['moved_out'][] = $child;
            }
            foreach (array_diff($this->listDirectoryEntries($stageContent), $keep) as $child) {
                if (!@rename($stageContent . DIRECTORY_SEPARATOR . $child, $realTarget . DIRECTORY_SEPARATOR . $child)) {
                    throw new \RuntimeException('Backup-Dateien konnten nicht in das Linkziel von ' . $entry . ' verschoben werden.');
                }
                $swap['moved_in'][] = $child;
            }
        } catch (\Throwable $e) {
            if (!$this->rollbackLinkedDirectorySwap($swap)) {
                throw new \RuntimeException($e->getMessage() . ' Rückfall-Verzeichnis ' . basename($swap['rollback']) . ' im Linkziel ' . $realTarget
                    . ' enthält noch Live-Daten; nicht gelöscht, bitte zurückverschieben.', (int) $e->getCode(), $e);
            }
            throw $e;
        }

        return $swap;
    }

    /**
     * 4.3.6 (FILES-02): Macht einen Inhaltstausch im Linkziel rückgängig. false = ein Teil des vorherigen Inhalts liegt noch im
     * Rückfall-Verzeichnis (bleibt gesperrt liegen und wird gemeldet).
     *
     * @param array{entry: string, target: string, stage: string, rollback: string, moved_out: list<string>, moved_in: list<string>} $swap
     */
    private function rollbackLinkedDirectorySwap(array $swap): bool
    {
        $target = $swap['target'];
        foreach (array_reverse($swap['moved_in']) as $child) {
            $path = $target . DIRECTORY_SEPARATOR . $child;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        $complete = true;
        $rollbackContent = $swap['rollback'] !== '' ? $swap['rollback'] . DIRECTORY_SEPARATOR . 'content' : '';
        foreach (array_reverse($swap['moved_out']) as $child) {
            if (!@rename($rollbackContent . DIRECTORY_SEPARATOR . $child, $target . DIRECTORY_SEPARATOR . $child)) {
                $complete = false;
            }
        }

        if ($swap['stage'] !== '') {
            $this->removeDirectory($swap['stage']);
        }
        if ($complete && $swap['rollback'] !== '') {
            $this->removeDirectory($swap['rollback']);
        }

        return $complete;
    }

    /** 4.3.6 (FILES-02): Kopiert einen entpackten Stand (ohne Links, geprüft) auf ein anderes Dateisystem. */
    private function copyDirectoryTree(string $source, string $destination): void
    {
        if (!@mkdir($destination, 0755) && !is_dir($destination)) {
            throw new \RuntimeException('Arbeitsverzeichnis im Linkziel konnte nicht angelegt werden.');
        }
        foreach ($this->listDirectoryEntries($source) as $child) {
            $from = $source . DIRECTORY_SEPARATOR . $child;
            $to = $destination . DIRECTORY_SEPARATOR . $child;
            if (is_link($from)) {
                throw new \RuntimeException('Entpackter Stand enthält einen symbolischen Link.');
            }
            if (is_dir($from)) {
                $this->copyDirectoryTree($from, $to);
                continue;
            }
            if (!@copy($from, $to)) {
                throw new \RuntimeException('Datei konnte nicht in das Linkziel kopiert werden (Speicherplatz prüfen).');
            }
        }
    }


    /**
     * @param array<string, string> $criticalTables
     * @return array<string, mixed>
     */
    private function runTemporaryDatabaseRestoreCheck(string $databasePath, array $criticalTables, string $databaseHash): array
    {
        $serverPdo = null;
        $restorePdo = null;
        $temporaryDatabase = '';
        $importing = false;

        try {
            $serverPdo = $this->createServerLevelPdoConnection();
            $temporaryDatabase = $this->generateTemporaryDatabaseName();
            $charset = preg_replace('/[^a-z0-9_]/i', '', defined('DB_CHARSET') ? (string) DB_CHARSET : 'utf8mb4') ?: 'utf8mb4';
            $collationValue = defined('DB_COLLATE') ? trim((string) DB_COLLATE) : '';
            $collation = $collationValue !== ''
                ? ' COLLATE ' . (preg_replace('/[^a-z0-9_]/i', '', $collationValue) ?: '')
                : '';

            $serverPdo->exec('CREATE DATABASE `' . $temporaryDatabase . '` CHARACTER SET ' . $charset . $collation);
            $restorePdo = $this->createDatabaseLevelPdoConnection($temporaryDatabase);

            $importing = true;
            $skippedTables = $this->executeSqlBackupFileOnConnection($restorePdo, $databasePath);
            $importing = false;
            $comparison = $this->buildTemporaryRestoreComparison($restorePdo, $criticalTables);
            $status = $comparison['status'];
            $message = 'Temporärer Restore-Dry-Run erfolgreich durchgeführt.' . ($databaseHash !== '' ? ' Prüfbasis: ' . substr($databaseHash, 0, 16) . '…' : '');
            if ($skippedTables !== []) {
                // 4.3.6 (INJECT-01): ältere Sicherung mit Tabellen anderer Anwendungen; die Wiederherstellung lässt sie aus.
                $status = $status === 'ok' ? 'warning' : $status;
                $message .= ' ' . count($skippedTables) . ' Tabelle(n) ohne das Präfix dieser Installation bzw. fremde Anweisung(en) werden nicht eingespielt: '
                    . implode(', ', array_slice($skippedTables, 0, 10)) . (count($skippedTables) > 10 ? ', …' : '') . '.';
            }

            return [
                'requested' => true,
                'performed' => true,
                'status' => $status,
                'message' => $message,
                'tables' => $comparison['tables'],
                'skipped_tables' => $skippedTables,
            ];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->warning('Temporärer Restore-Dry-Run konnte nicht abgeschlossen werden.', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            // Audit 4.2.0 AP-18.4: Scheitert der Dump selbst (nicht Rechte oder Verbindung), ist das Backup nicht einspielbar.
            return [
                'requested' => true,
                'performed' => false,
                'status' => $importing ? 'blocked' : 'warning',
                'message' => ($importing ? 'Restore-Dry-Run fehlgeschlagen, der Dump lässt sich nicht einspielen: ' : 'Restore-Dry-Run konnte nicht vollständig durchgeführt werden: ')
                    . $this->sanitizeValidationMessage($e->getMessage()),
                'tables' => [],
            ];
        } finally {
            $restorePdo = null;

            if ($serverPdo instanceof \PDO && $temporaryDatabase !== '') {
                try {
                    $serverPdo->exec('DROP DATABASE IF EXISTS `' . $temporaryDatabase . '`');
                } catch (\Throwable $cleanupException) {
                    Logger::instance()->withChannel('backup')->warning('Temporäre Restore-Datenbank konnte nicht bereinigt werden.', [
                        'database' => $temporaryDatabase,
                        'exception' => $cleanupException::class,
                    ]);
                }
            }
        }
    }


    /**
     * Spielt einen Dump ein. Dumps dieses Dienstes (Kopfzeile DUMP_HEADER) müssen mit DUMP_FOOTER enden; sonst ist die
     * Datei gekürzt (z. B. Altformat ohne Prüfsumme, abgebrochene Übertragung) und der Aufrufer muss den Stand zurücksetzen.
     */
    /**
     * @return list<string> übersprungene Tabellen anderer Installationen (4.3.6, INJECT-01)
     */
    private function executeSqlBackupFileOnConnection(\PDO $pdo, string $filePath): array
    {
        $result = $this->executeSqlStreamOnConnection($pdo, $this->createBackupLineReader($filePath));

        if (str_starts_with($result['first'], self::DUMP_HEADER)
            && ($result['unterminated'] || strcasecmp($result['last'], self::DUMP_FOOTER) !== 0)
        ) {
            throw new \RuntimeException('Datenbank-Dump ist unvollständig (Abschlusszeile fehlt) – Datei gekürzt oder beim Schreiben abgebrochen.');
        }

        return $result['skipped'];
    }

    /**
     * Zerlegt SQL an Semikolons außerhalb von Zeichenketten und `Bezeichnern` und führt jede Anweisung aus.
     *
     * 4.3.6 (INJECT-01): Anweisungen auf Tabellen ohne das Präfix dieser Installation (DROP/CREATE/INSERT/… auf `fremd_daten`,
     * `cms2_posts`) und Anweisungen außerhalb der Freigabeliste von foreignTablesOfStatement() (USE, CREATE/DROP DATABASE,
     * Trigger, LOAD DATA, …) werden nicht ausgeführt, sondern gemeldet. Sicherungen bis 4.3.5 enthalten jede Tabelle der
     * Datenbank; sie bleiben wiederherstellbar, fremde Tabellen bleiben dabei unverändert.
     *
     * @param iterable<mixed> $chunks
     * @return array{first: string, last: string, unterminated: bool, skipped: list<string>} erste und letzte Anweisung,
     *         übersprungene fremde Tabellen und Anweisungen
     */
    private function executeSqlStreamOnConnection(\PDO $pdo, iterable $chunks): array
    {
        // Ohne Präfix (leeres DB_PREFIX, Werkzeuge ohne Datenbank) gehört jede Tabelle dazu; Namen mit Datenbank davor und
        // Anweisungen außerhalb der Freigabeliste werden trotzdem übersprungen.
        $prefix = isset($this->db) ? $this->db->getPrefix() : (defined('DB_PREFIX') ? (string) DB_PREFIX : '');
        $skipped = [];
        $run = function (string $sql) use ($pdo, $prefix, &$skipped): void {
            $foreign = $this->foreignTablesOfStatement($sql, $prefix);
            if ($foreign === []) {
                $pdo->exec($sql);

                return;
            }
            foreach ($foreign as $table) {
                $skipped[$table] = true;
            }
        };
        $statement = '';
        $first = null;
        $last = '';
        $inSingleQuote = false;
        $inDoubleQuote = false;
        // Audit 4.2.0 AP-18.4: Anführungszeichen und Semikolons in `Bezeichnern` (z. B. Spalte `it's`) beenden nichts.
        $inBacktick = false;
        $isEscaped = false;

        foreach ($chunks as $chunk) {
            if (!is_string($chunk) || $chunk === '') {
                continue;
            }

            $length = strlen($chunk);

            for ($i = 0; $i < $length; $i++) {
                $char = $chunk[$i];

                if ($isEscaped) {
                    $statement .= $char;
                    $isEscaped = false;
                    continue;
                }

                if ($char === '`' && !$inSingleQuote && !$inDoubleQuote) {
                    $inBacktick = !$inBacktick;
                    $statement .= $char;
                    continue;
                }

                if ($inBacktick) {
                    $statement .= $char;
                    continue;
                }

                if (($inSingleQuote || $inDoubleQuote) && $char === '\\') {
                    $statement .= $char;
                    $isEscaped = true;
                    continue;
                }

                if ($char === "'" && !$inDoubleQuote) {
                    $inSingleQuote = !$inSingleQuote;
                    $statement .= $char;
                    continue;
                }

                if ($char === '"' && !$inSingleQuote) {
                    $inDoubleQuote = !$inDoubleQuote;
                    $statement .= $char;
                    continue;
                }

                if ($char === ';' && !$inSingleQuote && !$inDoubleQuote) {
                    $trimmed = trim($statement);
                    if ($trimmed !== '') {
                        $run($trimmed);
                        $first ??= $trimmed;
                        $last = $trimmed;
                    }

                    $statement = '';
                    continue;
                }

                $statement .= $char;
            }
        }

        $unterminated = $inSingleQuote || $inDoubleQuote || $inBacktick || $isEscaped;
        $trimmed = trim($statement);
        if ($trimmed !== '') {
            $run($trimmed);
            $first ??= $trimmed;
            $last = $trimmed;
        }

        return ['first' => (string) $first, 'last' => $last, 'unterminated' => $unterminated, 'skipped' => array_map('strval', array_keys($skipped))];
    }

    /**
     * 4.3.6 (INJECT-01): Tabellen bzw. Anweisungen einer Dump-Anweisung, die nicht zu dieser Installation gehören (leer = ausführen).
     *
     * Freigabeliste statt Sperrliste: Ausgeführt werden nur die Anweisungsformen, die Dumps dieses CMS und übliche
     * mysqldump-/mariadb-dump-Dumps schreiben, und nur, wenn jede betroffene Tabelle das Präfix dieser Installation trägt:
     * DROP/CREATE TABLE und VIEW, INSERT, REPLACE, ALTER TABLE (auch RENAME TO, EXCHANGE PARTITION … WITH TABLE), TRUNCATE,
     * RENAME TABLE, LOCK TABLES, UPDATE und DELETE (jede Tabelle der Tabellenliste, auch hinter JOIN und in Mehrtabellenformen),
     * dazu SET (ohne GLOBAL/PERSIST/PASSWORD/ROLE/STATEMENT), UNLOCK TABLES und Transaktionsbefehle. Alles andere
     * (USE, CREATE/DROP/ALTER DATABASE, Trigger, Routinen, LOAD DATA, …) wird übersprungen und gemeldet. Kommentare werden überall
     * entfernt, der Inhalt bedingter Kommentare (`/*!40000 …` von mysqldump) zählt wie normaler Text. Ein Name mit Datenbank davor
     * (`andere_db`.`tabelle`) gilt immer als fremd.
     *
     * @return list<string> fremde Tabellen; übersprungene Anweisungen ohne eigene Tabelle als `USE x`, `DROP DATABASE x`,
     *         `CREATE TRIGGER` usw.
     */
    private function foreignTablesOfStatement(string $sql, string $prefix): array
    {
        $tokens = $this->tokenizeDumpStatement($sql);
        if ($tokens === []) {
            return [];
        }

        $count = count($tokens);
        $word = static fn (int $i): string => ($tokens[$i][0] ?? '') === 'w' ? strtoupper($tokens[$i][1]) : '';
        $punct = static fn (int $i): string => ($tokens[$i][0] ?? '') === 'p' ? $tokens[$i][1] : '';
        $isIdentifier = static fn (int $i): bool => in_array($tokens[$i][0] ?? '', ['w', 'q'], true);
        // Name an Position $i (`tabelle`, `db`.`tabelle`, `t`.* bei DELETE): [Anzeigename, Datenbank angegeben, nächste Position] oder null.
        $name = static function (int $i) use ($tokens, $isIdentifier, $punct): ?array {
            if (!$isIdentifier($i)) {
                return null;
            }
            if ($punct($i + 1) === '.' && $isIdentifier($i + 2)) {
                return [$tokens[$i][1] . '.' . $tokens[$i + 2][1], true, $i + 3];
            }
            if ($punct($i + 1) === '.' && $punct($i + 2) === '*') {
                return [$tokens[$i][1], false, $i + 3];
            }

            return [$tokens[$i][1], false, $i + 1];
        };
        $skip = static function (int $i, array $words) use ($word): int {
            while ($word($i) !== '' && in_array($word($i), $words, true)) {
                $i++;
            }

            return $i;
        };
        // Meldename einer übersprungenen Anweisung ohne Tabelle: `DROP DATABASE x`, `CREATE TRIGGER` …
        $object = static function (string $verb, int $i) use ($tokens, $word, $isIdentifier): string {
            if (!in_array($word($i), ['DATABASE', 'SCHEMA'], true)) {
                return trim($verb . ' ' . $word($i));
            }
            $j = $i + 1;
            while (in_array($word($j), ['IF', 'NOT', 'EXISTS'], true)) {
                $j++;
            }

            return $verb . ' DATABASE' . ($isIdentifier($j) ? ' ' . $tokens[$j][1] : '');
        };

        $first = $word(0);
        $tables = [];
        $label = '';
        $collect = static function (?array $found) use (&$tables): bool {
            if ($found === null) {
                return false;
            }
            $tables[] = $found;

            return true;
        };

        switch ($first) {
            case 'SET':
                // Server- und Kontoeinstellungen betreffen alle Installationen: SET GLOBAL/PERSIST (auch `@@GLOBAL.x` und nach
                // einem Komma), SET PASSWORD, SET [DEFAULT] ROLE; SET STATEMENT … FOR enthält eine weitere Anweisung.
                if (in_array($word(1), ['PASSWORD', 'ROLE', 'DEFAULT', 'STATEMENT'], true)) {
                    return ['SET ' . $word(1)];
                }
                for ($j = 1; $j < $count; $j++) {
                    $atAt = $punct($j - 1) === '@' && $punct($j - 2) === '@';
                    if (in_array($word($j), ['GLOBAL', 'PERSIST', 'PERSIST_ONLY'], true) && ($j === 1 || $punct($j - 1) === ',' || $atAt)) {
                        return ['SET ' . $word($j)];
                    }
                }

                return [];
            case 'START':
            case 'COMMIT':
            case 'ROLLBACK':
            case 'SAVEPOINT':
            case 'RELEASE':
                return [];
            case 'BEGIN':
                return $count === 1 || ($count === 2 && $word(1) === 'WORK') ? [] : ['BEGIN …'];
            case 'UNLOCK':
                return $count === 2 && in_array($word(1), ['TABLE', 'TABLES'], true) ? [] : ['UNLOCK'];
            case 'USE':
                return ['USE ' . (string) ($tokens[1][1] ?? '')];
            case 'DROP':
                $i = $skip(1, ['TEMPORARY']);
                if (in_array($word($i), ['TABLE', 'TABLES', 'VIEW'], true)) {
                    $i = $word($i + 1) === 'IF' && $word($i + 2) === 'EXISTS' ? $i + 3 : $i + 1;
                    do {
                        $found = $name($i);
                        if (!$collect($found)) {
                            $label = 'DROP ' . $word(1);
                            break;
                        }
                        $i = $found[2] + 1;
                    } while ($punct($i - 1) === ',');
                    break;
                }
                $label = $object('DROP', $i);
                break;
            case 'CREATE':
                // Vorspann: OR REPLACE, ALGORITHM = x, DEFINER = konto@host, SQL SECURITY x, TEMPORARY.
                $i = 1;
                while ($i < $count) {
                    if ($word($i) === 'OR' && $word($i + 1) === 'REPLACE') {
                        $i += 2;
                    } elseif (in_array($word($i), ['ALGORITHM', 'DEFINER'], true) && $punct($i + 1) === '=') {
                        $i += 3;
                        while ($punct($i) === '@' || $punct($i - 1) === '@' || $punct($i) === '(' || $punct($i) === ')') {
                            $i++;
                        }
                    } elseif ($word($i) === 'SQL' && $word($i + 1) === 'SECURITY') {
                        $i += 3;
                    } elseif ($word($i) === 'TEMPORARY') {
                        $i++;
                    } else {
                        break;
                    }
                }
                if (in_array($word($i), ['TABLE', 'VIEW'], true)) {
                    $kind = $word($i);
                    $i = $word($i + 1) === 'IF' && $word($i + 2) === 'NOT' && $word($i + 3) === 'EXISTS' ? $i + 4 : $i + 1;
                    if (!$collect($name($i))) {
                        $label = 'CREATE ' . $kind;
                    }
                    break;
                }
                $label = $object('CREATE', $i);
                break;
            case 'INSERT':
            case 'REPLACE':
                $i = $skip(1, ['LOW_PRIORITY', 'DELAYED', 'HIGH_PRIORITY', 'IGNORE']);
                $i = $word($i) === 'INTO' ? $i + 1 : $i;
                if (!$collect($name($i))) {
                    $label = $first;
                }
                break;
            case 'ALTER':
                $i = $skip(1, ['ONLINE', 'IGNORE']);
                if (in_array($word($i), ['TABLE', 'VIEW'], true)) {
                    $i = $word($i + 1) === 'IF' && $word($i + 2) === 'EXISTS' ? $i + 3 : $i + 1;
                    if (!$collect($name($i))) {
                        $label = 'ALTER TABLE';
                        break;
                    }
                    // Zweiter Tabellenname: RENAME [TO|AS] neu (nicht RENAME COLUMN/INDEX/KEY), EXCHANGE PARTITION p WITH TABLE t.
                    for ($j = $i + 1; $j < $count; $j++) {
                        if ($word($j) === 'RENAME' && !in_array($word($j + 1), ['COLUMN', 'INDEX', 'KEY', 'CONSTRAINT'], true)) {
                            $k = in_array($word($j + 1), ['TO', 'AS'], true) ? $j + 2 : $j + 1;
                            if (!$collect($name($k))) {
                                $label = 'ALTER TABLE … RENAME';
                            }
                        } elseif ($word($j) === 'WITH' && $word($j + 1) === 'TABLE') {
                            if (!$collect($name($j + 2))) {
                                $label = 'ALTER TABLE … EXCHANGE PARTITION';
                            }
                        }
                    }
                    break;
                }
                $label = $object('ALTER', $i);
                break;
            case 'TRUNCATE':
                if (!$collect($name($word(1) === 'TABLE' ? 2 : 1))) {
                    $label = 'TRUNCATE';
                }
                break;
            case 'RENAME':
                if (!in_array($word(1), ['TABLE', 'TABLES'], true)) {
                    $label = 'RENAME ' . $word(1);
                    break;
                }
                $i = 2;
                do {
                    $found = $name($i);
                    if (!$collect($found)) {
                        $label = 'RENAME TABLE';
                        break;
                    }
                    $i = $found[2] + 1;
                } while (in_array($punct($i - 1), [','], true) || $word($i - 1) === 'TO');
                break;
            case 'LOCK':
                if (!in_array($word(1), ['TABLE', 'TABLES'], true)) {
                    $label = 'LOCK ' . $word(1);
                    break;
                }
                // Tabellen am Anfang und nach jedem Komma (Alias und Sperrart dazwischen gehören nicht dazu).
                $i = 2;
                $depth = 0;
                if (!$collect($name($i))) {
                    $label = 'LOCK TABLES';
                    break;
                }
                for ($j = $i + 1; $j < $count; $j++) {
                    $depth += $punct($j) === '(' ? 1 : ($punct($j) === ')' ? -1 : 0);
                    if ($depth === 0 && $punct($j) === ',' && !$collect($name($j + 1))) {
                        $label = 'LOCK TABLES';
                    }
                }
                break;
            case 'UPDATE':
            case 'DELETE':
                // Jede Tabelle der Tabellenliste zählt: am Anfang, nach Komma, FROM, USING und JOIN, bis SET (UPDATE) bzw.
                // WHERE/ORDER/LIMIT/RETURNING (DELETE) auf oberster Ebene. Aliase (`fremd AS f`, `cms_a a`) zählen nicht.
                $i = $skip(1, ['LOW_PRIORITY', 'QUICK', 'IGNORE']);
                $stop = $first === 'UPDATE' ? ['SET'] : ['WHERE', 'ORDER', 'LIMIT', 'RETURNING'];
                $aliases = [];
                $expectTable = true;
                $depth = 0;
                $notAlias = ['AS', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'CROSS', 'NATURAL', 'STRAIGHT_JOIN', 'OUTER', 'ON', 'USING', 'FROM',
                    'WHERE', 'SET', 'PARTITION', 'USE', 'FORCE', 'IGNORE', 'ORDER', 'LIMIT', 'RETURNING'];
                for ($j = $i; $j < $count; $j++) {
                    if ($punct($j) === '(' && in_array($word($j + 1), ['SELECT', 'WITH'], true)) {
                        // abgeleitete Tabelle (Unterabfrage): wird nur gelesen; bis zur passenden Klammer überspringen.
                        for ($level = 0; $j < $count; $j++) {
                            $level += $punct($j) === '(' ? 1 : ($punct($j) === ')' ? -1 : 0);
                            if ($level === 0) {
                                break;
                            }
                        }
                        $expectTable = false;
                        continue;
                    }
                    if ($punct($j) === '(') {
                        $depth++;
                        continue;
                    }
                    if ($punct($j) === ')') {
                        $depth = max(0, $depth - 1);
                        continue;
                    }
                    if ($depth === 0 && in_array($word($j), $stop, true)) {
                        break;
                    }
                    if ($punct($j) === ',' || in_array($word($j), ['FROM', 'USING', 'JOIN', 'STRAIGHT_JOIN'], true)) {
                        $expectTable = true;
                        continue;
                    }
                    if ($expectTable) {
                        $found = $name($j);
                        if ($found !== null) {
                            $collect($found);
                            $j = $found[2];
                            if ($word($j) === 'AS' && $isIdentifier($j + 1)) {
                                $aliases[strtolower($tokens[$j + 1][1])] = true;
                                $j++;
                            } elseif ($isIdentifier($j) && !in_array($word($j), $notAlias, true)) {
                                $aliases[strtolower($tokens[$j][1])] = true;
                            } else {
                                $j--;
                            }
                        }
                        $expectTable = false;
                    }
                }
                $tables = array_values(array_filter($tables, static fn (array $t): bool => $t[1] || !isset($aliases[strtolower($t[0])])));
                if ($tables === []) {
                    $label = $first;
                }
                break;
            default:
                $label = $first === '' ? 'unbekannte Anweisung' : (in_array($first, ['LOAD', 'GRANT', 'REVOKE', 'FLUSH'], true) ? trim($first . ' ' . $word(1)) : $first);
        }

        if ($label !== '') {
            return [$label];
        }

        $foreign = [];
        foreach ($tables as [$table, $qualified]) {
            // `datenbank`.`tabelle`: nie in eine andere Datenbank schreiben.
            if ($qualified || !Database::hasTablePrefix($table, $prefix)) {
                $foreign[] = $table;
            }
        }

        return array_values(array_unique($foreign));
    }

    /**
     * 4.3.6 (INJECT-01): Zerlegt eine Dump-Anweisung für foreignTablesOfStatement() in Wörter (`w`), `gequotete` Bezeichner
     * (`q`), Zeichenketten (`s`) und Satzzeichen (`p`). Kommentare (`-- `, `#`, `/* … *\/`) entfallen überall; bei bedingten
     * Kommentaren (`/*!40000 …*\/`, `/*M!100100 …*\/`) entfallen nur Anfang und Ende, der Inhalt zählt. Kommentare mit einer
     * Versionsnummer, die kein Server erreicht (`/*M!999999\- enable the sandbox mode *\/` von mariadb-dump), bleiben Kommentare.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function tokenizeDumpStatement(string $sql): array
    {
        $tokens = [];
        $length = strlen($sql);
        $conditional = 0;
        for ($i = 0; $i < $length;) {
            $char = $sql[$i];
            if (ctype_space($char)) {
                $i++;
                continue;
            }
            if ($char === '#' || ($char === '-' && ($sql[$i + 1] ?? '') === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2]) || ctype_cntrl($sql[$i + 2])))) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            if ($char === '/' && ($sql[$i + 1] ?? '') === '*') {
                if (preg_match('~\G/\*M?!(\d*)~A', $sql, $match, 0, $i) === 1 && ($match[1] === '' || (int) $match[1] < 500000)) {
                    $conditional++;
                    $i += strlen($match[0]);
                    continue;
                }
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;
                continue;
            }
            if ($char === '*' && ($sql[$i + 1] ?? '') === '/' && $conditional > 0) {
                $conditional--;
                $i += 2;
                continue;
            }
            if ($char === "'" || $char === '"') {
                for ($j = $i + 1; $j < $length; $j++) {
                    if ($sql[$j] === '\\') {
                        $j++;
                    } elseif ($sql[$j] === $char) {
                        if (($sql[$j + 1] ?? '') !== $char) {
                            break;
                        }
                        $j++;
                    }
                }
                $tokens[] = ['s', ''];
                $i = $j + 1;
                continue;
            }
            if ($char === '`') {
                $value = '';
                for ($j = $i + 1; $j < $length; $j++) {
                    if ($sql[$j] === '`') {
                        if (($sql[$j + 1] ?? '') !== '`') {
                            break;
                        }
                        $j++;
                    }
                    $value .= $sql[$j];
                }
                $tokens[] = ['q', $value];
                $i = $j + 1;
                continue;
            }
            if (preg_match('~\G[A-Za-z0-9_$\x80-\xFF]+~A', $sql, $match, 0, $i) === 1) {
                $tokens[] = ['w', $match[0]];
                $i += strlen($match[0]);
                continue;
            }
            $tokens[] = ['p', $char];
            $i++;
        }

        return $tokens;
    }

    private function createServerLevelPdoConnection(): \PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;charset=%s',
            DB_HOST,
            defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4'
        );

        return new \PDO($dsn, DB_USER, DB_PASS, $this->buildPdoOptions());
    }

    private function createDatabaseLevelPdoConnection(string $databaseName): \PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            DB_HOST,
            $databaseName,
            defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4'
        );

        return new \PDO($dsn, DB_USER, DB_PASS, $this->buildPdoOptions());
    }

    /** @return array<int, mixed> */
    private function buildPdoOptions(): array
    {
        return [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \CMS\Database::mysqlAttribute('ATTR_INIT_COMMAND') => 'SET NAMES ' . (defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4'),
        ];
    }

    private function generateTemporaryDatabaseName(): string
    {
        return 'cms_restore_check_' . date('YmdHis') . '_' . bin2hex(random_bytes(3));
    }

    /**
     * @param array<string, string> $criticalTables
     * @return array<string, mixed>
     */
    private function buildTemporaryRestoreComparison(\PDO $restorePdo, array $criticalTables): array
    {
        $rows = [];
        $status = 'ok';

        foreach ($criticalTables as $tableName => $label) {
            $restoredRows = $this->countRowsInConnection($restorePdo, $tableName);
            $liveRows = $this->countRowsInConnection($this->db->getPdo(), $tableName);

            if ($restoredRows === null) {
                $status = 'warning';
                $rows[] = [
                    'table' => $tableName,
                    'label' => $label,
                    'status' => 'warning',
                    'live_rows' => $liveRows,
                    'restored_rows' => null,
                    'detail' => 'Tabelle wurde im temporären Restore nicht gefunden oder konnte nicht gezählt werden.',
                ];
                continue;
            }

            $rowStatus = ($liveRows !== null && $liveRows === $restoredRows) ? 'ok' : 'warning';
            if ($rowStatus === 'warning' && $status !== 'blocked') {
                $status = 'warning';
            }

            $rows[] = [
                'table' => $tableName,
                'label' => $label,
                'status' => $rowStatus,
                'live_rows' => $liveRows,
                'restored_rows' => $restoredRows,
                'detail' => $liveRows === null
                    ? 'Aktueller Live-Zähler ist nicht verfügbar; der Dry-Run-Restore konnte die Tabelle aber erfolgreich lesen.'
                    : ($liveRows === $restoredRows
                        ? 'Live- und Dry-Run-Zähler stimmen überein.'
                        : 'Live- und Dry-Run-Zähler weichen ab; das ist bei älteren Sicherungen möglich und dient als Vergleichshinweis.'),
            ];
        }

        return [
            'status' => $status,
            'tables' => $rows,
        ];
    }

    private function countRowsInConnection(\PDO $pdo, string $tableName): ?int
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $tableName) !== 1) {
            return null;
        }

        try {
            $result = $pdo->query('SELECT COUNT(*) FROM ' . $this->quoteSqlIdentifier($tableName));
            $count = $result !== false ? $result->fetchColumn() : false;

            return $count !== false ? (int) $count : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Prüft ein Datei-Archiv vor dem Entpacken (Pfade, Symlinks, Größen, Zielverzeichnisse).
     *
     * @param list<string>|null $areas nur diese Bereiche des privaten Speichers sind erlaubt; null = Datei-Archiv
     * @param array{case: bool, unicode: bool}|null $folding welche Unterschiede in Namen zusammenfallen; null = beide annehmen und
     *        bei einem Treffer die Zielverzeichnisse befragen
     * @return array{valid:bool, reason:string, entries:int, uncompressed_bytes:int, skipped_directories:list<string>, directories?: list<string>, directory_bytes?: array<string, int>}
     */
    private function inspectRestoreArchive(\ZipArchive $zip, ?array $areas = null, ?array $folding = null): array
    {
        $entryCount = $zip->numFiles;
        $invalid = static fn (string $reason, int $bytes = 0): array => [
            'valid' => false,
            'reason' => $reason,
            'entries' => $entryCount,
            'uncompressed_bytes' => $bytes,
            'skipped_directories' => [],
        ];

        if ($entryCount <= 0) {
            return $invalid('Das Archiv enthält keine Einträge.');
        }

        if ($entryCount > self::RESTORE_MAX_ARCHIVE_ENTRIES) {
            return $invalid(sprintf('Das Archiv enthält %d Einträge (Grenze: %d).', $entryCount, self::RESTORE_MAX_ARCHIVE_ENTRIES));
        }

        $totalUncompressedSize = 0;
        $firstSegments = [];
        $secondSegments = [];
        // 4.3.6 (FILES-02): entpackte Größe je Zielverzeichnis (direkt und unter einem Wrapper-Ordner) für die Platzprüfung
        // symlinkter Ziele vor Snapshot und Datenbank.
        $bytesByFirst = [];
        $bytesBySecond = [];
        $seenFiles = [];
        $seenFolders = [];
        $bytesByArea = [];
        // 4.4.6: „Foto.png“ und „foto.png“ sind auf den meisten Servern zwei Dateien; das CMS sichert beide. Abgelehnt wird nur,
        // was in den Zielverzeichnissen wirklich zusammenfällt.
        $duplicateResult = function (string $reason) use ($zip, $areas, $folding, $invalid): array {
            $actual = $folding ?? $this->restoreTargetFolding($areas !== null);

            return $folding === null && ($actual['case'] === false || $actual['unicode'] === false)
                ? $this->inspectRestoreArchive($zip, $areas, $actual)
                : $invalid($reason);
        };

        for ($index = 0; $index < $entryCount; $index++) {
            $entryName = $zip->getNameIndex($index);
            if (!is_string($entryName) || $entryName === '') {
                return $invalid('Das Archiv enthält einen unlesbaren Eintrag.');
            }

            $normalized = str_replace('\\', '/', $entryName);
            $normalized = ltrim($normalized, '/');
            $parts = array_values(array_filter(explode('/', $normalized), static fn (string $part): bool => $part !== ''));

            if ($normalized === ''
                || $normalized !== $entryName
                || str_contains($normalized, '../')
                || str_contains($normalized, '..\\')
                || in_array('..', $parts, true)
                || in_array('.', $parts, true)
                || preg_match('~^[A-Za-z]:/~', $normalized) === 1
                || preg_match('/[\x00-\x1F\x7F]/', $normalized) === 1
            ) {
                return $invalid('Das Archiv enthält ungültige oder unsichere Pfade.');
            }

            // 4.3.5: doppelte Einträge und Datei/Ordner-Kollisionen (in jeder Reihenfolge) ablehnen; welcher Eintrag gewinnt, hinge
            // sonst von der ZIP-Bibliothek ab, und extractTo() scheiterte mitten im Entpacken an einer Datei auf einem Ordnernamen.
            // 4.3.6 (FILES-07): Schlüssel ohne Groß-/Kleinschreibung und in Unicode-Form NFC. Auf Dateisystemen, die beides nicht
            // unterscheiden (APFS, NTFS, casefold-ext4), überschrieb `uploads/A.txt` sonst still `uploads/a.txt` (oder NFD `ä`
            // das NFC `ä`), und das Ergebnis wich ohne Meldung vom Archiv ab.
            $entryPath = $this->restoreArchiveEntryKey(implode('/', $parts), $folding); // leere Segmente (a//b) zählen nicht: gleicher Schlüssel wie beim Entpacken
            $isFolderEntry = str_ends_with($normalized, '/');
            $duplicate = 'Das Archiv enthält doppelte Einträge oder eine Datei und einen Ordner gleichen Namens'
                . ' (Groß-/Kleinschreibung und Unicode-Schreibweise zählen nicht als Unterschied).';
            if (isset($seenFiles[$entryPath]) || (!$isFolderEntry && isset($seenFolders[$entryPath]))) {
                return $duplicateResult($duplicate);
            }
            for ($folder = dirname($entryPath); $folder !== '.' && $folder !== '' && $folder !== '/'; $folder = dirname($folder)) {
                if (isset($seenFiles[$folder])) {
                    return $duplicateResult($duplicate);
                }
                $seenFolders[$folder] = true;
            }
            if ($isFolderEntry) {
                $seenFolders[$entryPath] = true;
            } else {
                $seenFiles[$entryPath] = true;
            }

            $area = null;
            foreach ($areas ?? [] as $candidate) {
                if (str_starts_with(implode('/', $parts) . '/', $candidate . '/')) {
                    $area = $candidate;
                    break;
                }
            }
            if ($areas !== null && ($area === null || (!$isFolderEntry && implode('/', $parts) === $area))) {
                return $invalid('Das Archiv enthält Pfade außerhalb der gesicherten Bereiche des privaten Speichers.');
            }

            $stat = $zip->statIndex($index);
            if (is_array($stat)) {
                $size = max(0, (int) ($stat['size'] ?? 0));
                if ($size > self::RESTORE_MAX_ARCHIVE_FILE_BYTES) {
                    return $invalid('Eine Datei im Archiv überschreitet die Restore-Grenze von ' . $this->formatBytes(self::RESTORE_MAX_ARCHIVE_FILE_BYTES) . '.');
                }

                $totalUncompressedSize += $size;
                if ($area !== null) {
                    $bytesByArea[$area] = ($bytesByArea[$area] ?? 0) + $size;
                }
                $bytesByFirst[$parts[0]] = ($bytesByFirst[$parts[0]] ?? 0) + $size;
                if (count($parts) > 2) {
                    $bytesBySecond[$parts[0]][$parts[1]] = ($bytesBySecond[$parts[0]][$parts[1]] ?? 0) + $size;
                }
                if ($totalUncompressedSize > self::RESTORE_MAX_ARCHIVE_UNCOMPRESSED_BYTES) {
                    return $invalid('Das Archiv überschreitet entpackt die Restore-Grenze von ' . $this->formatBytes(self::RESTORE_MAX_ARCHIVE_UNCOMPRESSED_BYTES) . '.');
                }
            }

            $opsys = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($index, $opsys, $attributes) && $opsys === \ZipArchive::OPSYS_UNIX) {
                $mode = ($attributes >> 16) & 0xF000;
                if ($mode === 0xA000) {
                    return $invalid('Das Archiv enthält symbolische Links.');
                }
            }

            $isDirectoryEntry = str_ends_with($normalized, '/');
            $firstSegments[$parts[0]] = true;
            if (count($parts) > 1 || $isDirectoryEntry) {
                $secondSegments[$parts[0]][$parts[1] ?? ''] = true;
            } else {
                $secondSegments[$parts[0]]['/file'] = true;
            }
        }

        if ($areas !== null) {
            return [
                'valid' => true,
                'reason' => '',
                'entries' => $entryCount,
                'uncompressed_bytes' => $totalUncompressedSize,
                'skipped_directories' => [],
                'directories' => array_map('strval', array_keys($bytesByArea)),
                'directory_bytes' => $bytesByArea,
            ];
        }

        // Erlaubt sind nur die Backup-Verzeichnisse – direkt oder unter genau einem Wrapper-Ordner.
        $allowedEntries = $this->getRestoreArchiveTopLevelDirectories();
        $topLevel = array_map('strval', array_keys($firstSegments));
        $directoryBytes = $bytesByFirst;
        if (count(array_diff($topLevel, $allowedEntries)) > 0) {
            $wrapped = count($topLevel) === 1
                ? array_values(array_filter(array_map('strval', array_keys($secondSegments[$topLevel[0]] ?? [])), static fn (string $segment): bool => $segment !== ''))
                : [];
            if ($wrapped === [] || count(array_diff($wrapped, $allowedEntries)) > 0) {
                return $invalid('Das Archiv enthält nicht erlaubte Zielpfade (erlaubt: ' . implode(', ', self::FILE_BACKUP_DIRECTORIES) . ').', $totalUncompressedSize);
            }

            $directoryBytes = $bytesBySecond[$topLevel[0]] ?? [];
            $topLevel = $wrapped;
        }

        return [
            'valid' => true,
            'reason' => '',
            'entries' => $entryCount,
            'uncompressed_bytes' => $totalUncompressedSize,
            'skipped_directories' => array_values(array_intersect($topLevel, self::RESTORE_SKIPPED_LEGACY_DIRECTORIES)),
            'directories' => array_values(array_intersect($topLevel, self::FILE_BACKUP_DIRECTORIES)),
            'directory_bytes' => array_map('intval', array_intersect_key($directoryBytes, array_flip(self::FILE_BACKUP_DIRECTORIES))),
        ];
    }

    /**
     * 4.3.6 (FILES-07): Vergleichsschlüssel eines Archivpfads: Unicode-Form NFC und Kleinbuchstaben (ohne intl bzw. mbstring
     * nur die verfügbare Stufe). `$folding` (4.4.6) schaltet Stufen ab, die das Dateisystem unterscheidet.
     *
     * @param array{case: bool, unicode: bool}|null $folding
     */
    private function restoreArchiveEntryKey(string $path, ?array $folding = null): string
    {
        if (($folding['unicode'] ?? true) && class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($path, \Normalizer::FORM_C);
            if (is_string($normalized)) {
                $path = $normalized;
            }
        }

        if (($folding['case'] ?? true) === false) {
            return $path;
        }

        return function_exists('mb_strtolower') ? mb_strtolower($path, 'UTF-8') : strtolower($path);
    }

    /**
     * 4.4.6: Fallen Namen in einem der Verzeichnisse zusammen, die eine Wiederherstellung beschreibt (Arbeitsverzeichnis und die
     * Ziele symbolisch verlinkter Ordner)?
     *
     * @return array{case: bool, unicode: bool}
     */
    private function restoreTargetFolding(bool $private): array
    {
        $directories = [rtrim((string) ABSPATH, '/\\')];
        $links = array_map(static fn (string $entry): string => ABSPATH . $entry, self::FILE_BACKUP_DIRECTORIES);
        if ($private) {
            $root = PrivateStorageService::getInstance()->root();
            $directories = [rtrim($root, '/\\')];
            $links = array_map(static fn (string $area): string => $root . $area, PrivateBackupAreas::all($this->db));
        }
        foreach ($links as $link) {
            $real = is_link($link) ? realpath($link) : false;
            if ($real !== false && is_dir($real)) {
                $directories[] = $real;
            }
        }

        $result = ['case' => false, 'unicode' => false];
        foreach (array_unique($directories) as $directory) {
            $folding = $this->nameFolding($directory);
            $result = ['case' => $result['case'] || $folding['case'], 'unicode' => $result['unicode'] || $folding['unicode']];
        }

        return $result;
    }

    /**
     * Fragt ein Dateisystem mit zwei Probedateien. Ohne Schreibrecht gilt „fällt zusammen“: lieber vorher ablehnen als beim
     * Entpacken eine Datei überschreiben.
     *
     * @return array{case: bool, unicode: bool}
     */
    private function nameFolding(string $directory): array
    {
        if (isset($this->nameFolding[$directory])) {
            return $this->nameFolding[$directory];
        }

        $result = ['case' => true, 'unicode' => true];
        $probe = '';
        try {
            $probe = $this->createProtectedRestoreDirectory($directory, self::RESTORE_STAGE_PREFIX);
            if (@file_put_contents($probe . '/probe', '') !== false && @file_put_contents($probe . "/prob\u{E4}", '') !== false) {
                clearstatcache();
                $result = ['case' => file_exists($probe . '/PROBE'), 'unicode' => file_exists($probe . "/proba\u{308}")];
            }
        } catch (\Throwable) {
        } finally {
            if ($probe !== '') {
                $this->removeDirectory($probe);
            }
        }

        return $this->nameFolding[$directory] = $result;
    }

    /**
     * 4.3.6 (FILES-07): Nach dem Entpacken jeden Eintrag nachprüfen (wie UpdateService beim Core-Update): Ordner vorhanden,
     * Datei vorhanden, kein Link, Größe und CRC32 wie im Archiv. Eine stille Abweichung (Dateisystem ohne Unterscheidung von
     * Groß-/Kleinschreibung, volle Platte, abgebrochenes Schreiben) bricht vor jeder Änderung an den Live-Verzeichnissen ab.
     */
    private function assertExtractedRestoreEntries(\ZipArchive $zip, string $extractRoot): void
    {
        $root = rtrim($extractRoot, '/\\') . DIRECTORY_SEPARATOR;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if (!is_array($stat) || !is_string($stat['name'] ?? null) || $stat['name'] === '') {
                throw new \RuntimeException('Backup-Archiv wurde nicht vollständig entpackt (Eintrag ' . $index . ' nicht lesbar).');
            }

            $name = $stat['name'];
            $path = $root . str_replace('/', DIRECTORY_SEPARATOR, rtrim($name, '/'));
            clearstatcache(true, $path);
            if (str_ends_with($name, '/')) {
                if (!is_dir($path) || is_link($path)) {
                    throw new \RuntimeException('Backup-Archiv wurde nicht vollständig entpackt: ' . $this->sanitizeValidationMessage($name));
                }
                continue;
            }

            if (!is_file($path) || is_link($path) || filesize($path) !== (int) ($stat['size'] ?? -1)) {
                throw new \RuntimeException('Backup-Archiv wurde nicht vollständig entpackt: ' . $this->sanitizeValidationMessage($name));
            }

            $expectedCrc = sprintf('%08x', ((int) ($stat['crc'] ?? 0)) & 0xFFFFFFFF);
            if (!hash_equals($expectedCrc, (string) hash_file('crc32b', $path))) {
                throw new \RuntimeException('Entpackte Datei weicht vom Backup-Archiv ab (CRC32): ' . $this->sanitizeValidationMessage($name));
            }
        }
    }

    /** @return list<string> */
    private function getRestoreArchiveTopLevelDirectories(): array
    {
        return array_values(array_merge(self::FILE_BACKUP_DIRECTORIES, self::RESTORE_SKIPPED_LEGACY_DIRECTORIES));
    }

    private function checkRestoreFreeSpace(int $requiredBytes): string
    {
        $freeBytes = @disk_free_space(rtrim((string) ABSPATH, '/\\'));
        if (!is_float($freeBytes) || $requiredBytes <= 0) {
            return '';
        }

        $neededBytes = (int) ceil($requiredBytes * self::RESTORE_FREE_SPACE_FACTOR);
        if ($freeBytes >= $neededBytes) {
            return '';
        }

        return 'Nicht genug freier Speicherplatz für die Wiederherstellung (benötigt ca. ' . $this->formatBytes($neededBytes)
            . ', frei: ' . $this->formatBytes((int) $freeBytes) . ').';
    }

    private function assertBackupPartIntegrity(string $label, string $path, string $expectedHash): void
    {
        if ($path === '' || $expectedHash === '') {
            return;
        }

        $currentHash = $this->calculateFileHash($path);
        if ($currentHash === '' || !hash_equals(strtolower($expectedHash), strtolower($currentHash))) {
            throw new \RuntimeException($label . ': SHA-256 weicht vom Backup-Manifest ab – Datei ist beschädigt oder wurde verändert. Wiederherstellung abgebrochen.');
        }
    }

    private function assertRestorableFilesArchive(string $archivePath): void
    {
        if (!extension_loaded('zip')) {
            throw new \RuntimeException('ZIP-Unterstützung ist für die Dateiwiederherstellung nicht verfügbar.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw new \RuntimeException('Backup-Archiv konnte nicht geöffnet werden.');
        }

        try {
            $inspection = $this->inspectRestoreArchive($zip);
        } finally {
            $zip->close();
        }

        if (!$inspection['valid']) {
            throw new \RuntimeException('Backup-Archiv kann nicht wiederhergestellt werden: ' . $inspection['reason']);
        }

        $freeSpaceError = $this->checkRestoreFreeSpace($inspection['uncompressed_bytes']);
        if ($freeSpaceError !== '') {
            throw new \RuntimeException($freeSpaceError);
        }

        // 4.3.6 (FILES-02): symlinkte Zielverzeichnisse schon vor Snapshot und Datenbank prüfen: Ziel vorhanden, beschreibbar und
        // mit Platz für den entpackten Inhalt (liegt das Linkziel auf einem eigenen, kleineren Speicher, endete die
        // Wiederherstellung sonst nach dem Einspielen der Datenbank mit einem halben Stand).
        foreach ((array) ($inspection['directories'] ?? []) as $entry) {
            $targetPath = rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . $entry;
            if (is_link($targetPath)) {
                $this->resolveLinkedRestoreTarget((string) $entry, $targetPath, (int) ($inspection['directory_bytes'][$entry] ?? 0));
            }
        }
    }

    /** @param list<string> $areas */
    private function assertRestorablePrivateArchive(string $archivePath, array $areas): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw new \RuntimeException('Archiv der privaten Dateien konnte nicht geöffnet werden.');
        }
        try {
            $inspection = $this->inspectRestoreArchive($zip, $areas);
        } finally {
            $zip->close();
        }
        if (!$inspection['valid']) {
            throw new \RuntimeException('Archiv der privaten Dateien kann nicht wiederhergestellt werden: ' . $inspection['reason']);
        }
        $storage = PrivateStorageService::getInstance();
        $this->resolveLinkedRestoreTarget('private', $storage->root(), $inspection['uncompressed_bytes']);
        foreach ((array) ($inspection['directories'] ?? []) as $area) {
            $this->resolveLinkedRestoreTarget($area, $storage->path($area), (int) ($inspection['directory_bytes'][$area] ?? 0));
        }
    }

    private function resolveRestoreArchiveRoot(string $stagingRoot): string
    {
        $entries = $this->listDirectoryEntries($stagingRoot);
        if ($entries === []) {
            return $stagingRoot;
        }

        $allowedEntries = $this->getRestoreArchiveTopLevelDirectories();
        $allAllowed = array_reduce($entries, fn (bool $carry, string $entry): bool => $carry && in_array($entry, $allowedEntries, true), true);
        if ($allAllowed) {
            return $stagingRoot;
        }

        if (count($entries) === 1) {
            $candidate = $stagingRoot . DIRECTORY_SEPARATOR . $entries[0];
            if (is_dir($candidate)) {
                $candidateEntries = $this->listDirectoryEntries($candidate);
                $candidateAllowed = $candidateEntries !== []
                    && array_reduce($candidateEntries, fn (bool $carry, string $entry): bool => $carry && in_array($entry, $allowedEntries, true), true);

                if ($candidateAllowed) {
                    return $candidate;
                }
            }
        }

        return $stagingRoot;
    }

    private function resolveSafeRestoreArchiveRoot(string $stagingRoot, string $candidate): string
    {
        $realStagingRoot = realpath($stagingRoot);
        $realCandidate = realpath($candidate);

        if ($realStagingRoot === false || $realCandidate === false || !is_dir($realCandidate) || is_link($realCandidate)) {
            return '';
        }

        $normalizedRoot = rtrim(str_replace('\\', '/', $realStagingRoot), '/') . '/';
        $normalizedCandidate = rtrim(str_replace('\\', '/', $realCandidate), '/') . '/';
        if (!str_starts_with($normalizedCandidate, $normalizedRoot)) {
            return '';
        }

        return $this->isDirectoryTreeInsideRootAndLinkFree($realCandidate, $realStagingRoot) ? $realCandidate : '';
    }

    private function isDirectoryTreeInsideRootAndLinkFree(string $directory, string $root): bool
    {
        $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
        } catch (\UnexpectedValueException) {
            return false;
        }

        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                return false;
            }

            if ($item->isLink()) {
                return false;
            }

            $realPath = realpath($item->getPathname());
            if ($realPath === false) {
                return false;
            }

            if (!str_starts_with(str_replace('\\', '/', $realPath), $normalizedRoot)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Audit 4.3 F7-4: Arbeitsverzeichnis der Datei-Wiederherstellung, 0700 und ab dem Anlegen mit `.htaccess` (jeder Zugriff
     * verweigert) und leerer `index.html`. Lässt sich der Schutz nicht schreiben, wird es wieder entfernt.
     */
    private function createProtectedRestoreDirectory(string $parentDir, string $prefix): string
    {
        $path = $this->buildManagedTemporaryPath($parentDir, $prefix);
        if (!@mkdir($path, 0700) && !is_dir($path)) {
            throw new \RuntimeException('Temporäres Restore-Verzeichnis konnte nicht erstellt werden.');
        }
        @chmod($path, 0700);
        if (!$this->writeRestoreDirectoryProtection($path)) {
            $this->removeDirectory($path);
            throw new \RuntimeException('Restore-Verzeichnis konnte nicht gegen Webzugriff geschützt werden (Schreibrechte im CMS-Verzeichnis prüfen).');
        }

        return $path;
    }

    private function writeRestoreDirectoryProtection(string $path): bool
    {
        $htaccess = $path . DIRECTORY_SEPARATOR . '.htaccess';
        $index = $path . DIRECTORY_SEPARATOR . 'index.html';
        $ok = (is_file($htaccess) && (string) @file_get_contents($htaccess) === self::BACKUP_HTACCESS_CONTENT)
            || @file_put_contents($htaccess, self::BACKUP_HTACCESS_CONTENT, LOCK_EX) !== false;

        return (is_file($index) || @file_put_contents($index, '', LOCK_EX) !== false) && $ok;
    }

    /**
     * Audit 4.3 F7-4: Reste abgebrochener Datei-Wiederherstellungen (Zeitlimit, beendeter Prozess) im CMS-Verzeichnis.
     * Staging-Verzeichnisse ab 6 Stunden werden gelöscht (Inhalt stammt aus dem Archiv). Rückfall-Verzeichnisse mit
     * uploads/, themes/ oder plugins/ nie: sie können die einzige Kopie enthalten; sie werden gesperrt und gemeldet. Leere
     * Rückfall-Verzeichnisse ab 6 Stunden werden gelöscht. Symbolische Links und fremde Namen bleiben unberührt. Nur unter
     * der Sperre `backup` aufrufen; Fehler werden protokolliert, nie geworfen.
     *
     * @return array{removed: list<string>, rollback: list<string>}
     */
    private function cleanupStaleRestoreDirectories(string $parentDir): array
    {
        $result = ['removed' => [], 'rollback' => []];
        $parentDir = rtrim($parentDir, '/\\');
        // Fehler je Eintrag abfangen: Ein Verzeichnis, das dieser Benutzer nicht lesen oder löschen kann (etwa von einer
        // Wiederherstellung unter einem anderen Betriebssystem-Benutzer), beendet nicht das Aufräumen der übrigen.
        foreach ($this->listDirectoryEntries($parentDir) as $entry) {
            try {
                $kind = $this->restoreWorkdirKind($parentDir, $entry);
                if ($kind === null) {
                    continue;
                }
                $path = $parentDir . DIRECTORY_SEPARATOR . $entry;
                $old = $this->isStaleRestoreWorkdir($path);
                if ($kind === 'stage' || !$this->restoreWorkdirHoldsLiveData($path)) {
                    if ($old) {
                        $this->removeDirectory($path);
                        $result['removed'][] = $entry;
                    }
                    continue;
                }
                $this->writeRestoreDirectoryProtection($path);
                @chmod($path, 0700);
                Logger::instance()->withChannel('backup')->warning(
                    'Rückfall-Verzeichnis einer abgebrochenen Datei-Wiederherstellung gefunden; Inhalt prüfen und danach löschen.',
                    ['directory' => $entry]
                );
                $result['rollback'][] = $entry;
            } catch (\Throwable $e) {
                try {
                    Logger::instance()->withChannel('backup')->warning('Aufräumen eines Restore-Arbeitsverzeichnisses fehlgeschlagen.', ['directory' => $entry, 'exception_class' => $e::class]);
                } catch (\Throwable) {
                }
            }
        }

        return $result;
    }

    private function cleanupAllRestoreDirectories(): void
    {
        foreach ($this->restoreWorkParents() as $parent) {
            $this->cleanupStaleRestoreDirectories($parent);
        }
    }

    /**
     * Verzeichnisse, in denen eine Wiederherstellung Arbeitsordner anlegt: CMS-Verzeichnis, seit 4.4.6 auch der private Speicher
     * mit seinen Bereichen.
     *
     * @return list<string>
     */
    private function restoreWorkParents(): array
    {
        $parents = [(string) ABSPATH];
        try {
            $root = PrivateStorageService::getInstance()->root();
            $parents[] = $root;
            foreach (PrivateBackupAreas::all($this->db) as $area) {
                if (is_dir($root . $area)) {
                    $parents[] = $root . $area;
                }
            }
        } catch (\Throwable) {
        }

        return $parents;
    }

    /** Audit 4.3 F7-4: Reste für Admin-Ansicht und Sicherheits-Audit (alte Staging- und Rückfall-Verzeichnisse mit Inhalt). */
    private function countRestoreLeftovers(string $parentDir): int
    {
        $count = 0;
        $parentDir = rtrim($parentDir, '/\\');
        foreach ($this->listDirectoryEntries($parentDir) as $entry) {
            $kind = $this->restoreWorkdirKind($parentDir, $entry);
            $path = $parentDir . DIRECTORY_SEPARATOR . $entry;
            if (($kind === 'stage' && $this->isStaleRestoreWorkdir($path)) || ($kind === 'rollback' && $this->restoreWorkdirHoldsLiveData($path))) {
                $count++;
            }
        }

        return $count;
    }

    /** `stage`, `rollback` oder null (fremder Name, kein Verzeichnis, symbolischer Link). */
    private function restoreWorkdirKind(string $parentDir, string $entry): ?string
    {
        if (preg_match(self::RESTORE_WORKDIR_PATTERN, $entry, $match) !== 1) {
            return null;
        }
        $path = $parentDir . DIRECTORY_SEPARATOR . $entry;

        return is_dir($path) && !is_link($path) ? $match[1] : null;
    }

    private function isStaleRestoreWorkdir(string $path): bool
    {
        $modifiedAt = (int) (@filemtime($path) ?: 0);

        return $modifiedAt <= 0 || (time() - $modifiedAt) >= self::RESTORE_WORKDIR_MAX_AGE_SECONDS;
    }

    private function restoreWorkdirHoldsLiveData(string $path): bool
    {
        // Ein Rückfall-Verzeichnis, das dieser Benutzer nicht lesen kann, gilt nie als leer: Es kann die einzige Kopie
        // der Live-Daten enthalten (Wiederherstellung unter einem anderen Benutzer abgebrochen).
        if (!is_readable($path) || @scandir($path) === false) {
            return true;
        }

        // `content` ist der Inhalt eines Bereichs im privaten Speicher (swapLinkedDirectoryContents()).
        return array_intersect($this->listDirectoryEntries($path), self::FILE_BACKUP_DIRECTORIES) !== []
            || $this->listDirectoryEntries($path . DIRECTORY_SEPARATOR . 'content') !== [];
    }

    private function buildManagedTemporaryPath(string $parentDir, string $prefix): string
    {
        $parentDir = rtrim($parentDir, '/\\');

        do {
            $path = $parentDir . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
        } while (file_exists($path));

        return $path;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function buildBackupChecksums(string $backupPath, string $databaseFile, string $filesFile = '', string $privateFile = ''): array
    {
        $checksums = [];

        $databaseHash = $this->calculateFileHash($backupPath . $databaseFile);
        if ($databaseHash !== '') {
            $checksums['database'] = [
                'algorithm' => self::BACKUP_HASH_ALGORITHM,
                'value' => $databaseHash,
            ];
        }

        if ($filesFile !== '') {
            $filesHash = $this->calculateFileHash($backupPath . $filesFile);
            if ($filesHash !== '') {
                $checksums['files'] = [
                    'algorithm' => self::BACKUP_HASH_ALGORITHM,
                    'value' => $filesHash,
                ];
            }
        }

        $privateHash = $privateFile !== '' ? $this->calculateFileHash($backupPath . $privateFile) : '';
        if ($privateHash !== '') {
            $checksums['private'] = ['algorithm' => self::BACKUP_HASH_ALGORITHM, 'value' => $privateHash];
        }

        return $checksums;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, string>
     */
    private function buildManifestValidationCheck(array $record): array
    {
        $type = (string) ($record['type'] ?? 'backup');
        $hasManifestChecksums = !empty($record['checksums']);

        if ((string) ($record['status'] ?? 'ok') !== 'ok') {
            return [
                'label' => 'Backup-Vollständigkeit',
                'status' => 'blocked',
                'current' => (string) ($record['status'] ?? '') === 'pending' ? 'In Arbeit' : 'Unvollständig',
                'expected' => 'Manifest und alle Sicherungsdateien vorhanden',
                'detail' => (string) ($record['error'] ?? '') !== '' ? (string) $record['error'] : 'Backup ist unvollständig.',
            ];
        }

        if ($type === 'database' && !str_contains((string) ($record['name'] ?? ''), 'backup_')) {
            return [
                'label' => 'Backup-Manifest',
                'status' => 'warning',
                'current' => 'Legacy-Backup',
                'expected' => 'Manifest mit Prüfsummen',
                'detail' => 'Dieses ältere Einzel-Dump-Backup besitzt kein Manifest. Die aktuelle Dateiprüfung läuft trotzdem fail-soft weiter.',
            ];
        }

        return [
            'label' => 'Backup-Manifest',
            'status' => $hasManifestChecksums ? 'ok' : 'warning',
            'current' => $hasManifestChecksums ? 'Mit Prüfsummen' : 'Ohne Prüfsummen',
            'expected' => 'Manifest mit Prüfsummen',
            'detail' => $hasManifestChecksums
                ? 'Das Backup enthält Referenz-Hashes für die Integritätsprüfung.'
                : 'Das Backup-Manifest enthält noch keine Referenz-Hashes; die aktuelle SHA-256 wird nur informativ berechnet.',
        ];
    }

    /**
     * @return array{0: array<string, string>, 1: string}
     */
    private function buildFileHashValidationCheck(string $label, string $path, string $expectedHash = ''): array
    {
        if (!is_file($path) || !is_readable($path) || !$this->isWithinBackupRoot($path)) {
            return [[
                'label' => $label,
                'status' => 'blocked',
                'current' => 'Nicht lesbar',
                'expected' => 'Lesbar',
                'detail' => 'Die Backup-Datei fehlt oder ist nicht lesbar.',
            ], ''];
        }

        $currentHash = $this->calculateFileHash($path);
        if ($currentHash === '') {
            return [[
                'label' => $label,
                'status' => 'blocked',
                'current' => 'Hash fehlgeschlagen',
                'expected' => self::BACKUP_HASH_ALGORITHM,
                'detail' => 'Die SHA-256-Prüfsumme konnte für diese Backup-Datei nicht berechnet werden.',
            ], ''];
        }

        if ($expectedHash !== '') {
            $isValid = hash_equals(strtolower($expectedHash), strtolower($currentHash));

            return [[
                'label' => $label,
                'status' => $isValid ? 'ok' : 'blocked',
                'current' => substr($currentHash, 0, 16) . '…',
                'expected' => substr($expectedHash, 0, 16) . '…',
                'detail' => $isValid
                    ? 'Die berechnete SHA-256 stimmt mit der im Manifest gespeicherten Referenz überein.'
                    : 'Die berechnete SHA-256 weicht von der im Manifest gespeicherten Referenz ab.',
            ], $currentHash];
        }

        return [[
            'label' => $label,
            'status' => 'warning',
            'current' => substr($currentHash, 0, 16) . '…',
            'expected' => 'Keine Referenz',
            'detail' => 'Es ist keine gespeicherte Referenz-Prüfsumme vorhanden. Die aktuelle SHA-256 wurde nur informativ berechnet.',
        ], $currentHash];
    }

    /**
     * @param list<string>|null $areas Bereiche des privaten Teils, null = Datei-Archiv
     * @return array<string, string>
     */
    private function buildFilesArchiveValidationCheck(string $archivePath, string $label = 'Datei-Archiv Struktur', ?array $areas = null): array
    {
        if (!extension_loaded('zip')) {
            return [
                'label' => $label,
                'status' => 'warning',
                'current' => 'ZIP nicht verfügbar',
                'expected' => 'Archiv lesbar',
                'detail' => 'Die ZIP-Erweiterung fehlt; die Struktur des Datei-Archivs konnte daher nicht geprüft werden.',
            ];
        }

        $zip = new \ZipArchive();
        $openResult = $zip->open($archivePath);
        if ($openResult !== true) {
            return [
                'label' => $label,
                'status' => 'blocked',
                'current' => 'Nicht lesbar',
                'expected' => 'Archiv lesbar',
                'detail' => 'Das Datei-Archiv konnte nicht geöffnet werden.',
            ];
        }

        try {
            $inspection = $this->inspectRestoreArchive($zip, $areas);
        } finally {
            $zip->close();
        }

        $detail = $inspection['valid']
            ? 'Das Archiv lässt sich öffnen und enthält nur erlaubte Restore-Pfade (' . $this->formatBytes($inspection['uncompressed_bytes']) . ' entpackt).'
            : $inspection['reason'];
        if ($inspection['valid'] && $inspection['skipped_directories'] !== []) {
            $detail .= ' Enthaltene Core-Verzeichnisse (' . implode(', ', $inspection['skipped_directories']) . ') werden beim Restore übersprungen.';
        }

        return [
            'label' => $label,
            'status' => $inspection['valid'] ? 'ok' : 'blocked',
            'current' => $inspection['entries'] . ' Einträge',
            'expected' => 'Nur erlaubte Restore-Pfade',
            'detail' => $detail,
        ];
    }

    /**
     * 4.4.6: privater Teil und ausgelassene Links einer Vollsicherung. Fehlt der Teil (Sicherung einer älteren Version), ist das
     * ein Hinweis und keine Sperre: Datenbank und Dateien bleiben einspielbar.
     *
     * @param array<string, mixed> $record
     * @return list<array<string, string>>
     */
    private function buildPrivateValidationChecks(array $record, ?string &$workspace): array
    {
        if ((string) ($record['type'] ?? '') !== 'full') {
            return [];
        }

        $checks = [];
        $path = $this->resolveBackupFilesArchivePath($record, 'private');
        if (!array_key_exists('private', $record)) {
            $checks[] = ['label' => 'Private Dateien', 'status' => 'warning', 'current' => 'Nicht enthalten', 'expected' => 'Eigener Archivteil',
                'detail' => $this->missingPrivatePartMessage()];
        } elseif ($record['private'] === '') {
            $checks[] = ['label' => 'Private Dateien', 'status' => 'ok', 'current' => 'Keine vorhanden', 'expected' => 'Eigener Archivteil',
                'detail' => 'Zum Zeitpunkt der Sicherung gab es keine Dateien im privaten Speicher.'];
        } elseif ($path !== '') {
            [$checks[]] = $this->buildFileHashValidationCheck('Private Dateien SHA-256', $path, (string) ($record['checksums']['private']['value'] ?? ''));
            [$readablePath, $decryptionCheck] = $this->buildDecryptionValidationCheck('Private Dateien', $record, $path, $workspace);
            if ($decryptionCheck !== null) {
                $checks[] = $decryptionCheck;
            }
            if ($readablePath !== '') {
                $checks[] = $this->buildFilesArchiveValidationCheck($readablePath, 'Private Dateien Struktur', PrivateBackupAreas::filter((array) ($record['private_areas'] ?? [])));
            }
        }

        $links = is_array($record['skipped_links'] ?? null) ? $record['skipped_links'] : [];
        if ((int) ($links['count'] ?? 0) > 0) {
            $checks[] = ['label' => 'Symbolische Links', 'status' => 'warning', 'current' => (int) $links['count'] . ' ausgelassen', 'expected' => 'Keine',
                'detail' => $this->describeSkippedLinks($links)];
        }

        return $checks;
    }

    /**
     * @param array<string, string> $criticalTables
     * @return array<int, array<string, mixed>>
     */
    private function probeBackupTables(string $databasePath, array $criticalTables): array
    {
        if ($criticalTables === []) {
            return [];
        }

        $states = [];
        foreach ($criticalTables as $tableName => $label) {
            $states[$tableName] = [
                'table' => $tableName,
                'label' => $label,
                'structure_found' => false,
                'insert_statements' => 0,
            ];
        }

        foreach ($this->createBackupLineReader($databasePath) as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '') {
                continue;
            }

            foreach ($states as $tableName => &$state) {
                if (!$state['structure_found'] && str_starts_with($trimmed, 'CREATE TABLE `' . $tableName . '`')) {
                    $state['structure_found'] = true;
                    continue;
                }

                if (str_starts_with($trimmed, 'INSERT INTO `' . $tableName . '`')) {
                    $state['insert_statements']++;
                }
            }
            unset($state);
        }

        $report = [];
        foreach ($states as $state) {
            $structureFound = !empty($state['structure_found']);
            $insertStatements = (int) ($state['insert_statements'] ?? 0);
            $report[] = [
                'table' => (string) $state['table'],
                'label' => (string) $state['label'],
                'status' => $structureFound ? 'ok' : 'blocked',
                'current' => $structureFound ? 'Struktur gefunden' : 'Struktur fehlt',
                'expected' => 'CREATE TABLE lesbar',
                'detail' => $structureFound
                    ? 'Probe-Lesen erfolgreich; erkannte INSERT-Statements: ' . $insertStatements . '.'
                    : 'Die Tabellenstruktur wurde im SQL-Dump nicht gefunden.',
            ];
        }

        return $report;
    }

    /**
     * @return array<string, string>
     */
    private function getCriticalTablesForValidation(): array
    {
        $tables = [];
        $prefix = $this->db->getPrefix();
        // 4.3.6 (INJECT-01): auch der Rückfall auf „irgendwelche Tabellen“ bleibt bei Tabellen dieser Installation.
        $allTables = array_values(array_filter(
            $this->db->get_col('SHOW TABLES'),
            static fn (mixed $table): bool => is_string($table) && Database::hasTablePrefix($table, $prefix)
        ));
        $labels = [
            'users' => 'Benutzer',
            'settings' => 'Einstellungen',
            'pages' => 'Seiten',
            'posts' => 'Beiträge',
        ];

        foreach (self::VALIDATION_CRITICAL_TABLE_SUFFIXES as $suffix) {
            $tableName = $prefix . $suffix;
            if (in_array($tableName, $allTables, true)) {
                $tables[$tableName] = $labels[$suffix] ?? $tableName;
            }
        }

        if ($tables !== []) {
            return $tables;
        }

        foreach ($allTables as $tableName) {
            if (!is_string($tableName) || $tableName === '') {
                continue;
            }

            $tables[$tableName] = $tableName;
            if (count($tables) >= self::VALIDATION_MAX_CRITICAL_TABLES) {
                break;
            }
        }

        return $tables;
    }

    /**
     * @return \Generator<int, string>
     */
    private function createBackupLineReader(string $filePath): \Generator
    {
        $extension = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));

        if ($extension === 'gz') {
            $handle = gzopen($filePath, 'rb');
            if ($handle === false) {
                throw new \RuntimeException('Komprimierter Backup-Dump konnte nicht zeilenweise gelesen werden.');
            }

            try {
                while (!gzeof($handle)) {
                    $line = gzgets($handle);
                    if ($line === false) {
                        break;
                    }

                    yield $line;
                }
            } finally {
                gzclose($handle);
            }

            return;
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Backup-Dump konnte nicht zeilenweise gelesen werden.');
        }

        try {
            while (($line = fgets($handle)) !== false) {
                yield $line;
            }
        } finally {
            fclose($handle);
        }
    }

    private function calculateFileHash(string $path): string
    {
        if (!is_file($path) || !is_readable($path)) {
            return '';
        }

        $hash = hash_file(self::BACKUP_HASH_ALGORITHM, $path);

        return is_string($hash) ? strtolower($hash) : '';
    }

    /** @return list<string> */
    private function listDirectoryEntries(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return [];
        }

        return array_values(array_filter($entries, static fn (string $entry): bool => $entry !== '.' && $entry !== '..'));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $pathname = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($pathname);
                continue;
            }

            @unlink($pathname);
        }

        @rmdir($directory);
    }

    /**
     * @param array<int, array<string, mixed>> $checks
     * @param array<int, array<string, mixed>> $tableProbes
     * @param array<string, mixed> $restoreDryRun
     * @return array<string, int|string>
     */
    private function summarizeValidationStatuses(array $checks, array $tableProbes, array $restoreDryRun): array
    {
        $statuses = [];

        foreach ($checks as $check) {
            $statuses[] = (string) ($check['status'] ?? 'warning');
        }

        foreach ($tableProbes as $probe) {
            $statuses[] = (string) ($probe['status'] ?? 'warning');
        }

        if (($restoreDryRun['requested'] ?? false) === true) {
            $statuses[] = (string) ($restoreDryRun['status'] ?? 'warning');
        }

        $blockedCount = count(array_filter($statuses, static fn (string $status): bool => $status === 'blocked'));
        $warningCount = count(array_filter($statuses, static fn (string $status): bool => $status === 'warning'));
        $okCount = count(array_filter($statuses, static fn (string $status): bool => $status === 'ok'));

        return [
            'status' => $blockedCount > 0 ? 'blocked' : ($warningCount > 0 ? 'warning' : 'ok'),
            'blocked_count' => $blockedCount,
            'warning_count' => $warningCount,
            'ok_count' => $okCount,
        ];
    }

    private function sanitizeValidationMessage(string $message): string
    {
        $message = trim(strip_tags($message));

        return function_exists('mb_substr')
            ? mb_substr($message, 0, 180)
            : substr($message, 0, 180);
    }

    private function buildServiceErrorMessage(string $prefix, \Throwable $e): string
    {
        $detail = $this->sanitizeValidationMessage($e->getMessage());

        return $detail !== '' ? $prefix . ' ' . $detail : $prefix;
    }
    
    /**
     * Get directory size
     */
    private function getDirectorySize(string $dir): int
    {
        $size = 0;
        
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isLink()) {
                continue;
            }

            $size += $file->getSize();
        }
        
        return $size;
    }
    
    /**
     * Format bytes to human readable
     */
    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) max(0, $bytes);
        $i = 0;

        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }

        return number_format($size, $i === 0 ? 0 : 2, ',', '.') . ' ' . $units[$i];
    }
    
    /**
     * Get MIME type
     */
    private function getMimeType(string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        
        $mimeTypes = [
            'sql' => 'application/sql',
            'gz' => 'application/gzip',
            'zip' => 'application/zip',
            'json' => 'application/json',
        ];
        
        return $mimeTypes[$ext] ?? 'application/octet-stream';
    }
    
    /**
     * Log backup
     */
    private function logBackup(string $type, string $name, int $size): bool
    {
        $logEntry = [
            'type' => $type,
            'name' => $name,
            'size' => $size,
            'size_formatted' => $this->formatBytes($size),
            'timestamp' => date('Y-m-d H:i:s'),
            'user' => $_SESSION['user_id'] ?? 'System',
            'success' => true,
        ];
        
        // Zufalls-Suffix verhindert Kollisionen (UNIQUE option_name) bei zwei Backups in derselben Sekunde;
        // die Sortierung nach option_name bleibt chronologisch.
        $optionName = 'backup_log_' . time() . '_' . bin2hex(random_bytes(3));
        
        try {
            $stored = $this->db->insert('settings', [
                'option_name' => $optionName,
                'option_value' => json_encode($logEntry),
                'autoload' => 0,
            ]) !== false;
            // 4.4.0: Mit Zeitplan wächst die Historie täglich; die neuesten Einträge genügen (die Übersicht zeigt 15).
            $table = $this->db->getPrefix() . 'settings';
            $oldest = (string) $this->db->get_var("SELECT option_name FROM {$table} WHERE option_name LIKE 'backup\\_log\\_%' ORDER BY option_name DESC LIMIT 1 OFFSET " . self::MAX_HISTORY_ENTRIES);
            if ($oldest !== '') {
                $this->db->execute("DELETE FROM {$table} WHERE option_name LIKE 'backup\\_log\\_%' AND option_name <= ?", [$oldest]);
            }

            return $stored;
        } catch (\Exception $e) {
            Logger::instance()->withChannel('backup')->warning('Backup metadata could not be persisted.', [
                'type' => $type,
                'name' => $name,
                'size' => $size,
                'exception' => $e,
            ]);
            return false;
        }
    }

    private function backupRoot(): string
    {
        return $this->backupRootPath ??= self::resolveConfiguredBackupRoot();
    }

    /**
     * Backup-Root aus CMS_BACKUP_PATH (config/app.php): absoluter Pfad oder relativ zu ABSPATH
     * (z. B. '../365cms-backups'); leer = ABSPATH/backups/. Liefert immer einen abschließenden Separator.
     */
    public static function resolveConfiguredBackupRoot(): string
    {
        $configured = self::configuredBackupPath();

        if ($configured === '') {
            $path = rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . self::DEFAULT_BACKUP_DIRECTORY;
        } elseif (preg_match('#^(?:[/\\\\]|[A-Za-z]:[/\\\\])#', $configured) === 1) {
            $path = $configured;
        } else {
            $path = rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . $configured;
        }

        return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    private static function configuredBackupPath(): string
    {
        if (!defined('CMS_BACKUP_PATH')) {
            return '';
        }

        $value = constant('CMS_BACKUP_PATH');

        return is_string($value) ? trim($value) : '';
    }

    public function getBackupRoot(): string
    {
        $realRoot = $this->normalizeManagedPath($this->backupRoot(), true);

        return $realRoot !== '' ? $realRoot : $this->backupRoot();
    }

    /**
     * true, wenn der Backup-Root unterhalb des CMS-Verzeichnisses oder des DocumentRoot liegt und damit
     * nur durch .htaccess (Apache) bzw. eine passende Server-Regel vor direktem Abruf geschützt ist.
     */
    public function isBackupRootInsideWebroot(): bool
    {
        $root = $this->comparablePath($this->getBackupRoot());
        $webroots = [(string) ABSPATH];
        $documentRoot = trim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if ($documentRoot !== '') {
            $webroots[] = $documentRoot;
        }

        foreach ($webroots as $webroot) {
            $realWebroot = realpath($webroot);
            if ($realWebroot === false) {
                continue;
            }

            if (str_starts_with($root, $this->comparablePath(rtrim($realWebroot, '/\\') . DIRECTORY_SEPARATOR))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hook `cms_backup_created` (seit 4.1.0): Offsite-Kopie, Webhooks, Alerting. Fehler der Empfänger brechen das
     * Backup nicht ab.
     */
    /**
     * @param callable(): array<string, mixed> $work
     * @return array<string, mixed>
     */
    private function withBackupLock(string $source, callable $work): array
    {
        $lock = $this->acquireBackupLock($source);
        if (!$lock instanceof JobLock) {
            return $lock;
        }

        try {
            // Audit 4.3 F7-4: Reste abgebrochener Datei-Wiederherstellungen bei jedem Lauf unter der Sperre aufräumen.
            $this->cleanupAllRestoreDirectories();

            return $work();
        } finally {
            $lock->release();
        }
    }

    /** @return JobLock|array{success:false, error:string, error_code:string} */
    private function acquireBackupLock(string $source): JobLock|array
    {
        try {
            $lock = JobLock::acquire('backup', 7200, $source);
        } catch (JobLockException $e) {
            Logger::instance()->withChannel('backup')->error('Backup lock could not be opened.', ['path' => $e->path(), 'reason' => $e->reason()]);

            return [
                'success' => false,
                // Audit 4.3 OPS-01 (4.3.3): Hinweis nennt die Ursache (auch „für alle beschreibbar“).
                'error' => 'Die Sperrdatei für Backups konnte nicht angelegt werden. ' . $e->advice(),
                'error_code' => 'lock_unavailable',
            ];
        }

        return $lock ?? [
            'success' => false,
            'error' => JobLock::busyMessage('backup', 'Ein Backup oder eine Wiederherstellung'),
            'error_code' => 'lock_active',
        ];
    }

    /**
     * 4.3.0 (W1.5): Hook `cms_backup_failed` (Typ `full`|`database`, Fehlercode) für den Alarm `backup.failed:<typ>`.
     * Eine belegte Sperre ist kein Fehler und löst nichts aus.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function reportBackupFailure(string $type, array $result): array
    {
        if (!empty($result['success']) || ($result['error_code'] ?? '') === 'lock_active') {
            return $result;
        }

        try {
            \CMS\Hooks::doAction('cms_backup_failed', $type, (string) ($result['error_code'] ?? 'failed'));
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->warning('Folgeaktion nach gescheitertem Backup fehlgeschlagen.', ['type' => $type, 'exception' => $e::class]);
        }

        return $result;
    }

    /** 4.3.0 (W3.3): zweites Argument Typ (`full`|`database`); entwarnt `backup.failed:<typ>`. */
    private function notifyBackupCreated(string $backupName, string $type): void
    {
        try {
            \CMS\Hooks::doAction('cms_backup_created', $backupName, $type);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->warning('Folgeaktion nach Backup fehlgeschlagen.', ['backup' => $backupName, 'exception' => $e->getMessage()]);
        }
    }

    public function isEncryptionEnabled(): bool
    {
        return OptionStore::getInstance()->get(self::OPTION_ENCRYPTION, '0') === '1';
    }

    public function setEncryptionEnabled(bool $enabled): void
    {
        if ($enabled && !CryptoService::getInstance()->canEncryptFiles()) {
            throw new \RuntimeException('Backup-Verschlüsselung benötigt die PHP-Erweiterung sodium (libsodium secretstream).');
        }

        $this->db->execute(
            "INSERT INTO {$this->db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            [self::OPTION_ENCRYPTION, $enabled ? '1' : '0']
        );
        OptionStore::getInstance()->flush();
    }

    /**
     * Speicherort und Verschlüsselungsstatus für Admin-Ansicht und Sicherheits-Audit.
     *
     * @return array{path:string, custom_path:bool, inside_webroot:bool, writable:bool, encryption_enabled:bool, encryption_available:bool, dedicated_key:bool, weak_key:bool, key_id:string, unencrypted_backups:int, legacy_webroot_backups:int, restore_leftovers:int}
     */
    public function getStorageStatus(): array
    {
        $crypto = CryptoService::getInstance();
        $root = $this->backupRoot();

        return [
            'path' => $this->getBackupRoot(),
            'custom_path' => self::configuredBackupPath() !== '',
            'inside_webroot' => $this->isBackupRootInsideWebroot(),
            'writable' => is_dir($root) && is_writable($root),
            'encryption_enabled' => $this->isEncryptionEnabled(),
            'encryption_available' => $crypto->canEncryptFiles(),
            'dedicated_key' => $crypto->usesDedicatedKey(),
            'weak_key' => $crypto->hasWeakKey(),
            'key_id' => $crypto->currentKeyId(),
            'unencrypted_backups' => $this->countUnencryptedBackups(),
            'legacy_webroot_backups' => $this->countLegacyWebrootBackups(),
            // Audit 4.3 F7-4: Arbeitsverzeichnisse abgebrochener Datei-Wiederherstellungen im CMS-Verzeichnis.
            'restore_leftovers' => array_sum(array_map(fn (string $parent): int => $this->countRestoreLeftovers($parent), $this->restoreWorkParents())),
        ];
    }

    /**
     * Zählt Backups im aktuellen Backup-Root mit unverschlüsselten Sicherungsdateien.
     */
    private function countUnencryptedBackups(): int
    {
        $count = 0;
        foreach (array_keys($this->collectBackupCandidates()) as $item) {
            $record = $this->readBackupRecord((string) $item);
            if ($record === null || (empty($record['database_available']) && empty($record['files_available']) && empty($record['private_available']))) {
                continue;
            }

            if ($this->getRecordEncryption($record) === null) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Zählt Backups, die nach dem Umzug per CMS_BACKUP_PATH noch im alten Verzeichnis ABSPATH/backups/ liegen.
     */
    private function countLegacyWebrootBackups(): int
    {
        $legacyRoot = rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . self::DEFAULT_BACKUP_DIRECTORY;
        $realLegacyRoot = realpath($legacyRoot);
        if ($realLegacyRoot === false || !is_dir($realLegacyRoot)) {
            return 0;
        }

        if ($this->comparablePath(rtrim($realLegacyRoot, '/\\') . DIRECTORY_SEPARATOR) === $this->comparablePath($this->getBackupRoot())) {
            return 0;
        }

        $count = 0;
        foreach ($this->listDirectoryEntries($realLegacyRoot) as $entry) {
            $path = $realLegacyRoot . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path)) {
                continue;
            }

            if ((is_dir($path) && (preg_match(self::OWN_BACKUP_DIRECTORY_PATTERN, $entry) === 1 || is_file($path . DIRECTORY_SEPARATOR . 'manifest.json')))
                || (is_file($path) && $this->isLegacyDatabaseBackupFile($entry))
            ) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Lehnt Backup-Roots ab, bei denen „Backup löschen“ oder Restore-Arbeitsverzeichnisse fremde Daten
     * treffen könnten: Dateisystem-Wurzel, das CMS-Verzeichnis selbst oder eines seiner Elternverzeichnisse.
     */
    private function assertSafeBackupRoot(string $backupRoot): void
    {
        $realRoot = $this->prospectiveRealPath($backupRoot);
        if ($realRoot === null) {
            throw new \RuntimeException('Backup-Verzeichnis ist nicht erreichbar (CMS_BACKUP_PATH prüfen).');
        }

        $root = $this->comparablePath(rtrim($realRoot, '/\\') . DIRECTORY_SEPARATOR);
        $realAbspath = realpath((string) ABSPATH);
        $cmsRoot = $realAbspath !== false ? $this->comparablePath(rtrim($realAbspath, '/\\') . DIRECTORY_SEPARATOR) : '';

        if (dirname($realRoot) === $realRoot || ($cmsRoot !== '' && str_starts_with($cmsRoot, $root))) {
            throw new \RuntimeException('CMS_BACKUP_PATH darf weder die Dateisystem-Wurzel noch das CMS-Verzeichnis oder ein übergeordnetes Verzeichnis sein.');
        }

        // uploads/, themes/, plugins/ ersetzt der Datei-Restore, Core-Verzeichnisse das Update.
        if ($cmsRoot !== '' && str_starts_with($root, $cmsRoot) && !str_starts_with($root, $cmsRoot . self::DEFAULT_BACKUP_DIRECTORY . '/')) {
            throw new \RuntimeException('CMS_BACKUP_PATH innerhalb des CMS-Verzeichnisses ist nur unterhalb von backups/ zulässig – andere Verzeichnisse überschreiben Restore und Updates.');
        }
    }

    /**
     * Realer Pfad eines evtl. noch nicht vorhandenen Verzeichnisses: nächster vorhandener Vorfahre per
     * realpath() plus die fehlenden Segmente. null, wenn ein fehlendes Segment „..“ ist oder nichts auflösbar ist.
     */
    private function prospectiveRealPath(string $path): ?string
    {
        $current = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
        $missing = [];

        while ($current !== '' && !is_dir($current)) {
            $segment = basename($current);
            if ($segment === '..') {
                return null;
            }
            if ($segment !== '' && $segment !== '.') {
                array_unshift($missing, $segment);
            }

            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
        }

        $real = realpath($current === '' ? DIRECTORY_SEPARATOR : $current);
        if ($real === false) {
            return null;
        }

        return $missing === [] ? $real : rtrim($real, '/\\') . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $missing);
    }

    private function comparablePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    /**
     * Verschlüsselungs-Metadaten für ein neues Backup oder null, wenn die Verschlüsselung aus ist.
     * Bei aktivierter Option ohne libsodium wird abgebrochen statt unverschlüsselt zu sichern.
     *
     * @return array{format:string, cipher:string, key_id:string}|null
     */
    private function resolveEncryptionForNewBackup(): ?array
    {
        if (!$this->isEncryptionEnabled()) {
            return null;
        }

        $crypto = CryptoService::getInstance();
        if (!$crypto->canEncryptFiles()) {
            throw new \RuntimeException('Backup-Verschlüsselung ist aktiviert, aber libsodium (secretstream) fehlt – es wurde kein unverschlüsseltes Backup erstellt.');
        }

        return [
            'format' => self::ENCRYPTION_FORMAT,
            'cipher' => 'XChaCha20-Poly1305 (libsodium secretstream)',
            'key_id' => $crypto->currentKeyId(),
        ];
    }

    /**
     * Verschlüsselt eine Backup-Datei nach <datei>.enc und entfernt anschließend den Klartext.
     */
    private function encryptBackupPart(string $backupPath, string $fileName): string
    {
        if ($fileName === '') {
            return '';
        }

        $source = $backupPath . $fileName;
        $target = $source . self::ENCRYPTED_FILE_SUFFIX;

        try {
            CryptoService::getInstance()->encryptFile($source, $target, CryptoService::CONTEXT_BACKUP);
        } catch (\Throwable $e) {
            @unlink($target);
            throw new \RuntimeException('Backup-Datei konnte nicht verschlüsselt werden: ' . $e->getMessage(), 0, $e);
        }

        $size = @filesize($target);
        if (!is_int($size) || $size < 1) {
            @unlink($target);
            throw new \RuntimeException('Verschlüsselte Backup-Datei ist leer oder nicht lesbar.');
        }

        if (!@unlink($source) && is_file($source)) {
            throw new \RuntimeException('Unverschlüsselte Backup-Datei konnte nach dem Verschlüsseln nicht entfernt werden.');
        }

        return basename($target);
    }

    /**
     * @param array<string, mixed> $record
     * @return array{format:string, key_id:string}|null
     */
    private function getRecordEncryption(array $record): ?array
    {
        $encryption = $record['encryption'] ?? null;
        if (!is_array($encryption)) {
            return null;
        }

        return [
            'format' => (string) ($encryption['format'] ?? ''),
            'key_id' => (string) ($encryption['key_id'] ?? ''),
        ];
    }

    /**
     * Liefert einen lesbaren Pfad für einen Backup-Teil. Verschlüsselte Dateien (Magic-Bytes bzw. Manifest)
     * werden vollständig und authentifiziert in ein Arbeitsverzeichnis im Backup-Root entschlüsselt.
     *
     * @param array<string, mixed> $record
     * @return array{path:string, decrypted:bool, key_id:string}
     */
    private function resolveReadableBackupPart(string $label, array $record, string $path, ?string &$workspace): array
    {
        if ($path === '') {
            return ['path' => '', 'decrypted' => false, 'key_id' => ''];
        }
        // Audit 4.3 CLI-02: Die Entschlüsselung schreibt ins Arbeitsverzeichnis im Root; die Quelle muss selbst dort liegen.
        if ($this->isLinkedBackupPart($path) || !is_file($path)) {
            throw new \RuntimeException($label . ': Datei ist ein symbolischer Link oder liegt außerhalb des Backup-Verzeichnisses.');
        }

        $crypto = CryptoService::getInstance();
        $fileKeyId = $crypto->fileKeyId($path);
        $manifestEncryption = $this->getRecordEncryption($record);

        if ($fileKeyId === null) {
            if ($manifestEncryption !== null) {
                throw new \RuntimeException($label . ': Das Manifest weist das Backup als verschlüsselt aus, die Datei ist es aber nicht – Datei wurde ersetzt oder ist beschädigt.');
            }

            return ['path' => $path, 'decrypted' => false, 'key_id' => ''];
        }

        if (!$crypto->hasKey($fileKeyId)) {
            throw new \RuntimeException($label . ': Schlüssel ' . $fileKeyId . ' fehlt – CMS_ENCRYPTION_KEY bzw. CMS_ENCRYPTION_KEYS_PREVIOUS der sichernden Installation in config/app.php eintragen.');
        }

        $workspace ??= $this->createDecryptWorkspace();
        // Name ohne .enc behalten, damit .sql.gz/.zip beim Lesen erkannt werden (eigenes Verzeichnis, keine Kollision).
        $fileName = basename($path);
        $plainName = str_ends_with(strtolower($fileName), self::ENCRYPTED_FILE_SUFFIX)
            ? substr($fileName, 0, -strlen(self::ENCRYPTED_FILE_SUFFIX))
            : $fileName;
        if ($plainName === '') {
            $plainName = 'backup-part.bin';
        }
        $target = $workspace . DIRECTORY_SEPARATOR . $plainName;

        try {
            $crypto->decryptFile($path, $target, CryptoService::CONTEXT_BACKUP);
        } catch (\Throwable $e) {
            throw new \RuntimeException($label . ' konnte nicht entschlüsselt werden: ' . $e->getMessage(), 0, $e);
        }

        return ['path' => $target, 'decrypted' => true, 'key_id' => $fileKeyId];
    }

    /**
     * @param array<string, mixed> $record
     * @return array{0: string, 1: array<string, string>|null} lesbarer Pfad ('' bei Fehler) und optionaler Check
     */
    private function buildDecryptionValidationCheck(string $label, array $record, string $path, ?string &$workspace): array
    {
        try {
            $readable = $this->resolveReadableBackupPart($label, $record, $path, $workspace);
        } catch (\Throwable $e) {
            return ['', [
                'label' => $label . ' Entschlüsselung',
                'status' => 'blocked',
                'current' => 'Fehlgeschlagen',
                'expected' => 'Entschlüsselt und authentifiziert',
                'detail' => $this->sanitizeValidationMessage($e->getMessage()),
            ]];
        }

        if (!$readable['decrypted']) {
            return [$readable['path'], null];
        }

        return [$readable['path'], [
            'label' => $label . ' Entschlüsselung',
            'status' => 'ok',
            'current' => 'Schlüssel ' . $readable['key_id'],
            'expected' => 'Entschlüsselt und authentifiziert',
            'detail' => 'XChaCha20-Poly1305: alle Blöcke authentifiziert, Datei vollständig. Die entschlüsselte Kopie wurde nach der Prüfung gelöscht.',
        ]];
    }

    private function createDecryptWorkspace(): string
    {
        $this->cleanupStaleDecryptWorkspaces();

        $path = $this->buildManagedTemporaryPath($this->backupRoot(), self::DECRYPT_WORKSPACE_PREFIX);
        if (!@mkdir($path, 0700) && !is_dir($path)) {
            throw new \RuntimeException('Arbeitsverzeichnis zum Entschlüsseln konnte nicht erstellt werden.');
        }

        return $path;
    }

    private function removeDecryptWorkspace(?string $workspace): void
    {
        if ($workspace === null || $workspace === '' || !str_starts_with(basename($workspace), self::DECRYPT_WORKSPACE_PREFIX)) {
            return;
        }

        $this->removeDirectory($workspace);
    }

    /**
     * Entfernt Entschlüsselungs-Arbeitsverzeichnisse abgebrochener Läufe (z. B. Zeitlimit).
     */
    private function cleanupStaleDecryptWorkspaces(): void
    {
        $backupRoot = $this->backupRoot();
        foreach ($this->listDirectoryEntries($backupRoot) as $entry) {
            if (!str_starts_with($entry, self::DECRYPT_WORKSPACE_PREFIX)) {
                continue;
            }

            $path = $backupRoot . $entry;
            if (!is_dir($path) || is_link($path)) {
                continue;
            }

            $modifiedAt = (int) (@filemtime($path) ?: 0);
            if ($modifiedAt > 0 && (time() - $modifiedAt) < self::DECRYPT_WORKSPACE_MAX_AGE_SECONDS) {
                continue;
            }

            $this->removeDirectory($path);
        }
    }

    private function resolveTargetDirectory(?string $targetDir): string
    {
        if ($targetDir === null || trim($targetDir) === '') {
            return $this->backupRoot();
        }

        $normalizedDir = $this->normalizeManagedPath($targetDir, false);
        if (!$this->isWithinBackupRoot($normalizedDir)) {
            throw new \RuntimeException('Ungültiges Backup-Zielverzeichnis.');
        }

        if (!is_dir($normalizedDir) && !mkdir($normalizedDir, 0755, true) && !is_dir($normalizedDir)) {
            throw new \RuntimeException('Backup-Zielverzeichnis konnte nicht erstellt werden.');
        }

        return $normalizedDir;
    }

    /**
     * Legt ein neues Backup-Unterverzeichnis exklusiv an. Existiert der Name bereits (zwei Backups in
     * derselben Sekunde, z. B. Doppelklick oder Rollback-Snapshot), wird ein Zähler-Suffix angehängt,
     * statt das vorhandene Backup zu überschreiben.
     *
     * @return array{name:string, path:string}
     */
    private function createBackupDirectory(string $backupName): array
    {
        $baseName = $this->normalizeBackupName($backupName);
        $backupRoot = $this->backupRoot();

        for ($attempt = 1; $attempt <= self::MAX_BACKUP_NAME_ATTEMPTS; $attempt++) {
            $name = $attempt === 1 ? $baseName : $this->normalizeBackupName($baseName . '-' . $attempt);
            $backupPath = $backupRoot . $name . DIRECTORY_SEPARATOR;
            if (!$this->isWithinBackupRoot($backupPath)) {
                throw new \RuntimeException('Backup-Unterverzeichnis liegt außerhalb des Backup-Roots.');
            }

            if (file_exists($backupPath)) {
                continue;
            }

            if (@mkdir($backupPath, 0755)) {
                return ['name' => $name, 'path' => $backupPath];
            }

            if (!file_exists($backupPath)) {
                throw new \RuntimeException('Backup-Unterverzeichnis konnte nicht erstellt werden.');
            }
        }

        throw new \RuntimeException('Für das Backup konnte kein freier Verzeichnisname reserviert werden.');
    }

    /**
     * Entfernt das Verzeichnis eines fehlgeschlagenen Backups, damit keine unvollständigen Reste liegen bleiben.
     */
    private function discardIncompleteBackup(?string $backupPath): void
    {
        if ($backupPath === null || $backupPath === '' || !is_dir($backupPath) || !$this->isWithinBackupRoot($backupPath)) {
            return;
        }

        if (rtrim($this->normalizeManagedPath($backupPath, true), '\\/') === rtrim($this->normalizeManagedPath($this->backupRoot(), true), '\\/')) {
            return;
        }

        if (!$this->deleteDirectory($backupPath)) {
            Logger::instance()->withChannel('backup')->warning('Incomplete backup directory could not be removed.', [
                'backup_name' => basename(rtrim($backupPath, '\\/')),
            ]);
        }
    }

    private function getCmsVersion(): string
    {
        return \CMS\Version::CURRENT;
    }

    private function normalizeBackupName(string $name): string
    {
        $name = trim($name);
        if (!$this->isAllowedBackupName($name)) {
            throw new \RuntimeException('Ungültiger Backup-Name.');
        }

        return $name;
    }

    private function isAllowedBackupName(string $name): bool
    {
        return preg_match(self::BACKUP_NAME_PATTERN, $name) === 1;
    }

    private function isLegacyDatabaseBackupFile(string $name): bool
    {
        return preg_match(self::LEGACY_DATABASE_BACKUP_PATTERN, trim(basename($name))) === 1;
    }

    private function isWithinBackupRoot(string $path): bool
    {
        $backupRoot = $this->normalizeManagedPath($this->backupRoot(), true);
        $normalizedPath = $this->normalizeManagedPath($path, file_exists($path));

        if ($backupRoot === '' || $normalizedPath === '') {
            return false;
        }

        return $normalizedPath === $backupRoot
            || str_starts_with($normalizedPath, $backupRoot);
    }

    private function normalizeManagedPath(string $path, bool $mustExist): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        $resolved = realpath($path);
        if (is_string($resolved)) {
            return rtrim($resolved, '\\/') . DIRECTORY_SEPARATOR;
        }

        if ($mustExist) {
            return '';
        }

        $parent = dirname($path);
        $resolvedParent = realpath($parent);
        if (!is_string($resolvedParent) || $resolvedParent === '') {
            return '';
        }

        return rtrim($resolvedParent, '\\/') . DIRECTORY_SEPARATOR . basename($path) . DIRECTORY_SEPARATOR;
    }

    /** @param array<string, mixed> $config */
    private function isValidS3RestConfig(array $config): bool
    {
        $bucket = strtolower(trim((string) ($config['bucket'] ?? '')));
        $endpoint = strtolower(trim((string) ($config['endpoint'] ?? '')));

        if ($bucket === '' || preg_match(self::S3_BUCKET_PATTERN, $bucket) !== 1) {
            return false;
        }

        if ($endpoint === '' || preg_match(self::S3_ENDPOINT_PATTERN, $endpoint) !== 1) {
            return false;
        }

        if (str_contains($endpoint, '/') || str_contains($endpoint, '@') || str_contains($endpoint, ':')) {
            return false;
        }

        $region = strtolower(trim((string) ($config['region'] ?? '')));
        if ($region === '' || preg_match(self::S3_REGION_PATTERN, $region) !== 1) {
            return false;
        }

        foreach (['access_key', 'secret_key'] as $key) {
            if (trim((string) ($config[$key] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }
}

}
