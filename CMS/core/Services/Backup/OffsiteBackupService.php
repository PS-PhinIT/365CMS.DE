<?php
/**
 * Offsite-Kopien der Backups auf ein S3-kompatibles Ziel (4.1.0, Bereich 4a).
 *
 * - Nur **verschlüsselte** Backups (Manifest mit `encryption`, jede Datei beginnt mit `CMSENC2\0`) werden kopiert;
 *   Klartext-Backups lehnt der Dienst mit „Verschlüsselung aktivieren“ ab.
 * - Objektschlüssel: `{prefix}{backupName}/{datei}`; vor `manifest.json` werden die Größen verglichen (4.4.6), danach HEAD-Prüfung.
 * - Status je Backup in `backup_offsite_uploads` (pending | uploaded | failed | deleted, Versuche, letzter Fehler).
 * - Aufbewahrung offsite: „letzte N“ und/oder „nicht älter als D Tage“, gemessen an der Zeit im Backup-Namen (sonst
 *   an der Änderungszeit der Objekte); das zuletzt hochgeladene und das neueste vollständige Backup werden nie gelöscht.
 *   Gezählt werden nur vollständige Kopien (manifest.json vorhanden, 4.4.6).
 * - Auslöser: Hook `cms_backup_created` (nach jedem erfolgreichen Backup) und Cron `daily` (Nachholen, höchstens
 *   3 Versuche). Ereignisse: `cms_backup_offsite_uploaded`, `cms_backup_offsite_failed`.
 *
 * Einstellungen in der Gruppe `backup_offsite` (geheimer Schlüssel verschlüsselt über `SettingsService`).
 * Datenbank, Backup-Verzeichnis, Einstellungen, S3-Client und Uhr sind für Tests ersetzbar.
 *
 * @package CMSv2\Core\Services\Backup
 */

declare(strict_types=1);

namespace CMS\Services\Backup;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;

if (!defined('ABSPATH')) {
    exit;
}

final class OffsiteBackupService
{
    public const SETTINGS_GROUP = 'backup_offsite';
    public const TARGET = 's3';
    public const MAX_ATTEMPTS = 3;
    /** (4.4.6) So lange ohne Änderung gilt ein ausstehender Upload mit verbrauchten Versuchen als abgebrochen. */
    private const ABANDONED_DAYS = 7;
    private const NAME_PATTERN = '/^[a-z0-9][a-z0-9._-]{2,120}$/i';
    private const FILE_MAGIC = "CMSENC2\0";
    private const SETTING_KEYS = [
        'enabled', 'endpoint', 'region', 'bucket', 'prefix', 'access_key', 'path_style', 'part_size_mb', 'storage_class',
        'allow_private_host', 'insecure_http', 'keep_last', 'keep_days',
    ];

    private static ?self $instance = null;

    private Database $db;
    private string $prefix;
    private string $backupRoot;
    /** @var \Closure(): array<string, mixed> */
    private \Closure $settingsLoader;
    /** @var \Closure(S3Config): S3Client */
    private \Closure $clientFactory;
    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(
        ?Database $db = null,
        ?string $backupRoot = null,
        ?\Closure $settingsLoader = null,
        ?\Closure $clientFactory = null,
        ?\Closure $clock = null
    ) {
        $this->db = $db ?? Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->backupRoot = rtrim($backupRoot ?? \CMS\Services\BackupService::getInstance()->getBackupRoot(), '/\\') . '/';
        $this->settingsLoader = $settingsLoader ?? \Closure::fromCallable([self::class, 'loadStoredSettings']);
        $this->clientFactory = $clientFactory ?? static fn (S3Config $config): S3Client => new S3Client($config);
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    // ── Einstellungen ───────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $values = ($this->settingsLoader)();

        return [
            'enabled' => !empty($values['enabled']),
            'keep_last' => max(0, min(365, (int) ($values['keep_last'] ?? 7))),
            'keep_days' => max(0, min(3650, (int) ($values['keep_days'] ?? 30))),
        ] + $values;
    }

    public function config(): S3Config
    {
        return S3Config::fromArray($this->settings());
    }

    public function isConfigured(): bool
    {
        return $this->config()->validate() === [];
    }

    /**
     * Speichert die Einstellungen; ein leeres Feld „geheimer Schlüssel“ behält den gespeicherten Wert.
     *
     * @param array<string, mixed> $input
     * @return array{success: bool, error?: string, message?: string, details?: list<string>}
     */
    public static function saveSettings(array $input): array
    {
        $current = self::loadStoredSettings();
        $text = static fn (string $key): string => trim(is_scalar($input[$key] ?? null) ? (string) $input[$key] : '');
        $secret = $text('secret_key') !== '' ? $text('secret_key') : (string) ($current['secret_key'] ?? '');
        $rejected = new \CMS\Http\RejectedInput();
        // Leeres Feld behält den bisherigen Wert: 0 hieße hier „alle Sicherungen behalten“ (4.4.6).
        $number = static fn (string $key, string $label, int $min, int $max, int $default): string => (string) $rejected->number(
            $label,
            $input[$key] ?? null,
            $min,
            $max,
            is_numeric($current[$key] ?? null) ? (int) $current[$key] : $default
        );
        $values = [
            'enabled' => !empty($input['enabled']) ? '1' : '0',
            'endpoint' => $text('endpoint'),
            'region' => $text('region'),
            'bucket' => $text('bucket'),
            'prefix' => $text('prefix'),
            'access_key' => $text('access_key'),
            'path_style' => !empty($input['path_style']) ? '1' : '0',
            'part_size_mb' => $number('part_size_mb', 'Teilgröße', S3Config::MIN_PART_MB, S3Config::MAX_PART_MB, 16),
            'storage_class' => strtoupper($text('storage_class')),
            'allow_private_host' => !empty($input['allow_private_host']) ? '1' : '0',
            'insecure_http' => !empty($input['insecure_http']) ? '1' : '0',
            'keep_last' => $number('keep_last', 'Anzahl aufbewahren', 0, 365, 7),
            'keep_days' => $number('keep_days', 'Tage aufbewahren', 0, 3650, 30),
        ];
        if ($text('prefix') !== '' && S3Config::normalizePrefix($text('prefix')) === '') {
            return ['success' => false, 'error' => 'Präfix: nur Buchstaben, Ziffern, Punkt, Unterstrich, Bindestrich und „/“, ohne „..“.'];
        }
        $config = S3Config::fromArray($values + ['secret_key' => $secret]);
        $errors = $values['enabled'] === '1' ? $config->validate() : [];
        if ($errors !== []) {
            return ['success' => false, 'error' => 'Offsite-Ziel unvollständig.', 'details' => $errors];
        }
        $settings = \CMS\Services\SettingsService::getInstance();
        foreach ($values as $key => $value) {
            $settings->set(self::SETTINGS_GROUP, $key, $value);
        }
        if ($text('secret_key') !== '') {
            $settings->set(self::SETTINGS_GROUP, 'secret_key', $secret, true);
        }

        return $rejected->result('Offsite-Einstellungen gespeichert.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadStoredSettings(): array
    {
        $settings = \CMS\Services\SettingsService::getInstance();
        $values = [];
        foreach (array_merge(self::SETTING_KEYS, ['secret_key']) as $key) {
            $values[$key] = $settings->get(self::SETTINGS_GROUP, $key, '');
        }

        return $values;
    }

    // ── Hochladen ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Dateien eines lokalen Backups (validierter Name, innerhalb des Backup-Verzeichnisses), manifest.json zuletzt.
     *
     * @return array{files: list<string>, error?: string, attempts?: int} attempts: So viele der {@see MAX_ATTEMPTS} Versuche zählt der Fehler (4.4.6)
     */
    public function backupFiles(string $backupName): array
    {
        if (preg_match(self::NAME_PATTERN, $backupName) !== 1 || str_contains($backupName, '..')) {
            return ['files' => [], 'error' => 'Ungültiger Backup-Name.'];
        }
        $dir = $this->backupRoot . $backupName . '/';
        $realRoot = realpath($this->backupRoot);
        if ($realRoot === false || @scandir($realRoot) === false) {
            return ['files' => [], 'error' => 'Backup-Verzeichnis nicht erreichbar.', 'attempts' => 0];
        }
        $realDir = realpath($dir);
        if ($realDir === false || !str_starts_with($realDir . '/', rtrim($realRoot, '/') . '/') || !is_file($dir . 'manifest.json')) {
            // Gar kein Backup mehr da: vielleicht ist nur das Laufwerk nicht eingehängt, deshalb nicht sofort aufgeben.
            return ['files' => [], 'error' => 'Backup nicht gefunden.', 'attempts' => (glob($this->backupRoot . '*/manifest.json') ?: []) === [] ? 1 : self::MAX_ATTEMPTS];
        }
        $json = @file_get_contents($dir . 'manifest.json');
        if ($json === false) {
            return ['files' => [], 'error' => 'manifest.json ist nicht lesbar.', 'attempts' => 1];
        }
        $manifest = json_decode($json, true);
        if (!is_array($manifest) || empty($manifest['encryption'])) {
            return ['files' => [], 'error' => 'Nur verschlüsselte Backups werden offsite kopiert – bitte unter Backup-Einstellungen die Verschlüsselung aktivieren.'];
        }
        $files = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === 'manifest.json' || !is_file($dir . $entry) || is_link($dir . $entry)) {
                continue;
            }
            $handle = @fopen($dir . $entry, 'rb');
            $magic = $handle !== false ? @fread($handle, strlen(self::FILE_MAGIC)) : false;
            if ($handle !== false) {
                fclose($handle);
            }
            if ($magic === false) {
                // Vielleicht nur vorübergehend, etwa auf einem Netzlaufwerk: zählt als ein Versuch.
                return ['files' => [], 'error' => sprintf('Datei „%s“ ist nicht lesbar.', $entry), 'attempts' => 1];
            }
            if ($magic !== self::FILE_MAGIC) {
                return ['files' => [], 'error' => sprintf('Datei „%s“ ist nicht verschlüsselt – bitte die Verschlüsselung aktivieren und ein neues Backup erstellen.', $entry)];
            }
            $files[] = $entry;
        }
        sort($files);
        $files[] = 'manifest.json';

        return ['files' => $files];
    }

    /**
     * @return array{success: bool, error?: string, bytes?: int, files?: int}
     */
    public function uploadBackup(string $backupName): array
    {
        $config = $this->config();
        $errors = $config->validate();
        if ($errors !== []) {
            return $this->fail($backupName, 'Offsite-Ziel unvollständig: ' . implode(' ', $errors), false);
        }
        $list = $this->backupFiles($backupName);
        if (isset($list['error'])) {
            return $this->fail($backupName, $list['error'], true, $list['attempts'] ?? self::MAX_ATTEMPTS);
        }
        // FUN-410-24: große Uploads nicht am max_execution_time scheitern lassen (auch aus der Oberfläche).
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        @ignore_user_abort(true);
        $this->markPending($backupName, $config->prefix);
        $client = ($this->clientFactory)($config);
        $bytes = 0;
        foreach ($list['files'] as $file) {
            // (4.4.6) Vor dem Manifest prüfen: Mit ihm gilt eine Kopie als vollständig.
            $damage = $file === 'manifest.json' ? $this->sizeMismatch($client, $config->prefix, $backupName, $list['files']) : null;
            if ($damage !== null) {
                // Das Manifest einer früheren Kopie wiese die beschädigte weiter als vollständig aus.
                $client->deleteObject($config->prefix . $backupName . '/manifest.json');

                return $this->fail($backupName, $damage);
            }
            $path = $this->backupRoot . $backupName . '/' . $file;
            $result = $client->uploadFile($config->prefix . $backupName . '/' . $file, $path, $file === 'manifest.json' ? 'application/json' : 'application/octet-stream');
            if (!$result['success']) {
                return $this->fail($backupName, sprintf('%s: %s', $file, $result['error'] ?? 'Upload fehlgeschlagen.'));
            }
            $bytes += (int) @filesize($path);
        }
        $check = $client->headObject($config->prefix . $backupName . '/manifest.json');
        if (!$check['exists']) {
            return $this->fail($backupName, 'Prüfung nach dem Upload fehlgeschlagen: ' . ($check['error'] ?? 'manifest.json fehlt.'));
        }
        $now = $this->now();
        $this->db->execute(
            "UPDATE {$this->prefix}backup_offsite_uploads SET status = 'uploaded', bytes = ?, files = ?, last_error = NULL, uploaded_at = ?, updated_at = ?
             WHERE backup_name = ? AND target = ?",
            [$bytes, count($list['files']), $now, $now, $backupName, self::TARGET]
        );
        $this->fire('cms_backup_offsite_uploaded', $backupName, $bytes);

        return ['success' => true, 'bytes' => $bytes, 'files' => count($list['files'])];
    }

    /**
     * Vergleicht die Größen der hochgeladenen Dateien mit den lokalen (4.4.6). Kennt der Speicher eine Größe nicht oder darf der
     * Schlüssel nicht auflisten, gilt die Datei als in Ordnung.
     *
     * @param list<string> $files
     */
    private function sizeMismatch(S3Client $client, string $prefix, string $backupName, array $files): ?string
    {
        $folder = $prefix . $backupName . '/';
        $listing = $client->listAll($folder);
        if (!$listing['success']) {
            return null;
        }
        $sizes = array_column($listing['keys'], 'size', 'key');
        foreach ($files as $file) {
            if ($file === 'manifest.json') {
                continue;
            }
            $size = $sizes[$folder . $file] ?? null;
            // Nur ein klares „nicht gefunden“ zählt: Nach einer Netzstörung fiele sonst das Manifest einer guten Kopie weg.
            if ($size === null && ($client->headObject($folder . $file)['status'] ?? 0) === 404) {
                return sprintf('%s: fehlt nach dem Upload im Speicher.', $file);
            }
            $expected = @filesize($this->backupRoot . $backupName . '/' . $file);
            if ($size !== null && $size >= 0 && is_int($expected) && $size !== $expected) {
                return sprintf('%s: unvollständig gespeichert (%d von %d Byte).', $file, $size, $expected);
            }
        }

        return null;
    }

    /**
     * Nach einem neuen Backup: hochladen (falls aktiviert) und Aufbewahrung anwenden.
     *
     * @return array{success: bool, skipped?: bool, error?: string}
     */
    public function handleBackupCreated(string $backupName): array
    {
        if (empty($this->settings()['enabled'])) {
            return ['success' => true, 'skipped' => true];
        }
        $result = $this->uploadBackup($backupName);
        if (!empty($result['success'])) {
            $this->applyRetention();
        }

        return $result;
    }

    /**
     * Cron `daily`: fehlgeschlagene/ausstehende Uploads nachholen (höchstens 3 Versuche), danach Aufbewahrung.
     *
     * Seit 4.3.0 unter der Sperre `backup`: Läuft gerade ein Backup oder eine Wiederherstellung, wird der Durchlauf
     * übersprungen (`skipped`) und beim nächsten Cron nachgeholt.
     *
     * @return array{retried: int, uploaded: int, skipped?: string}
     */
    public function retryPending(): array
    {
        if (empty($this->settings()['enabled'])) {
            return ['retried' => 0, 'uploaded' => 0];
        }

        try {
            $lock = JobLock::acquire('backup', 7200, 'offsite-retry');
        } catch (JobLockException $e) {
            Logger::instance()->withChannel('backup')->error('Offsite retry: backup lock could not be opened.', ['path' => $e->path(), 'reason' => $e->reason()]);

            // Audit 4.3 OPS-01 (4.3.3): `advice` nennt die Ursache für die Konsole.
            return ['retried' => 0, 'uploaded' => 0, 'skipped' => 'lock_unavailable', 'advice' => $e->advice()];
        }
        if ($lock === null) {
            return ['retried' => 0, 'uploaded' => 0, 'skipped' => 'lock_active'];
        }

        try {
            return $this->retryPendingLocked();
        } finally {
            $lock->release();
        }
    }

    /** @return array{retried: int, uploaded: int} */
    private function retryPendingLocked(): array
    {
        $rows = $this->db->get_results(
            "SELECT backup_name FROM {$this->prefix}backup_offsite_uploads WHERE target = ? AND status IN ('pending', 'failed') AND attempts < ? ORDER BY updated_at ASC LIMIT 10",
            [self::TARGET, self::MAX_ATTEMPTS]
        ) ?: [];
        $names = array_map(static fn (object $row): string => (string) $row->backup_name, $rows);
        // FUN-410-26: Backups, die bei unvollständiger Konfiguration entstanden (ohne Statuszeile), nachholen – die
        // drei neuesten lokalen Backups ohne Eintrag.
        foreach ($this->untrackedLocalBackups(3) as $name) {
            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        $uploaded = 0;
        foreach ($names as $name) {
            if (!empty($this->uploadBackup($name)['success'])) {
                $uploaded++;
            }
        }
        $this->applyRetention();

        return ['retried' => count($names), 'uploaded' => $uploaded];
    }

    /**
     * Neueste lokale Backups (Verzeichnis mit manifest.json), für die es noch keine Statuszeile gibt.
     *
     * Rollback-Snapshots einer Wiederherstellung (`rollback_for` im Manifest) holt der Cron nicht nach; „Jetzt offsite
     * kopieren“ bleibt möglich.
     *
     * @return list<string>
     */
    private function untrackedLocalBackups(int $limit): array
    {
        $candidates = [];
        foreach (glob($this->backupRoot . '*/manifest.json') ?: [] as $manifest) {
            $name = basename(dirname($manifest));
            if (preg_match(self::NAME_PATTERN, $name) === 1) {
                $candidates[$name] = (int) (filemtime($manifest) ?: 0);
            }
        }
        if ($candidates === []) {
            return [];
        }
        arsort($candidates);
        // Audit 4.3 CLI-09: Der Snapshot vor einer Wiederherstellung ist oft der fehlerhafte Stand; nachgeholt und in die
        // Aufbewahrung gezählt, verdrängte er ein gutes Offsite-Backup.
        $names = [];
        foreach (array_keys($candidates) as $name) {
            $manifest = json_decode((string) @file_get_contents($this->backupRoot . $name . '/manifest.json'), true);
            if (is_array($manifest) && !empty($manifest['rollback_for'])) {
                continue;
            }
            $names[] = (string) $name;
            if (count($names) >= max(1, $limit)) {
                break;
            }
        }
        if ($names === []) {
            return [];
        }
        $known = $this->db->get_col(
            "SELECT backup_name FROM {$this->prefix}backup_offsite_uploads WHERE target = ? AND backup_name IN (" . implode(',', array_fill(0, count($names), '?')) . ')',
            array_merge([self::TARGET], $names)
        ) ?: [];

        return array_values(array_diff($names, array_map('strval', $known)));
    }

    // ── Aufbewahrung ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Welche Backups (Namen) sollen offsite gelöscht werden? Rein: neuestes zuerst sortiert, $protected nie (seit 4.4.6 mehrere).
     *
     * @param array<string, int> $backups Name → Zeitstempel (neueste Änderung)
     * @return list<string>
     */
    public static function retentionVictims(array $backups, int $keepLast, int $keepDays, int $now, string ...$protected): array
    {
        arsort($backups);
        $victims = [];
        $index = 0;
        foreach ($backups as $name => $timestamp) {
            $index++;
            if (in_array((string) $name, $protected, true)) {
                continue;
            }
            $tooMany = $keepLast > 0 && $index > $keepLast;
            $tooOld = $keepDays > 0 && $timestamp < $now - $keepDays * 86400;
            if ($tooMany || $tooOld) {
                $victims[] = (string) $name;
            }
        }

        return $victims;
    }

    /**
     * Erstellzeit aus dem Backup-Namen (`…_JJJJ-MM-TT_HH-MM-SS`, Ortszeit wie `BackupService`), sonst null.
     */
    public static function nameTimestamp(string $backupName): ?int
    {
        if (preg_match('/_(\d{4})-(\d{2})-(\d{2})_(\d{2})-(\d{2})-(\d{2})$/', $backupName, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            return null;
        }
        $timestamp = mktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);

        return $timestamp === false ? null : $timestamp;
    }

    /**
     * @return array{success: bool, deleted: list<string>, error?: string}
     */
    public function applyRetention(): array
    {
        $settings = $this->settings();
        if ((int) $settings['keep_last'] === 0 && (int) $settings['keep_days'] === 0) {
            return ['success' => true, 'deleted' => []];
        }
        $config = $this->config();
        if ($config->validate() !== []) {
            return ['success' => false, 'deleted' => [], 'error' => 'Offsite-Ziel unvollständig.'];
        }
        $client = ($this->clientFactory)($config);
        $listing = $client->listAll($config->prefix);
        if (!$listing['success']) {
            return ['success' => false, 'deleted' => [], 'error' => $listing['error'] ?? 'Auflisten fehlgeschlagen.'];
        }
        // SEC-410-07: Nur Backups löschen, die diese Installation selbst hochgeladen hat (Statustabelle). Unter einem
        // leeren oder geteilten Präfix lägen sonst fremde Objekte, die zufällig wie ein Backup-Name aussehen.
        $known = [];
        $abandoned = date('Y-m-d H:i:s', ($this->clock)() - self::ABANDONED_DAYS * 86400);
        foreach ($this->db->get_results(
            "SELECT backup_name, status, attempts, updated_at FROM {$this->prefix}backup_offsite_uploads WHERE target = ? AND status IN ('uploaded', 'failed', 'pending')",
            [self::TARGET]
        ) ?: [] as $row) {
            $known[(string) $row->backup_name] = (int) $row->attempts >= self::MAX_ATTEMPTS
                && ((string) $row->status === 'failed' || ((string) $row->status === 'pending' && (string) $row->updated_at < $abandoned));
        }
        $groups = [];
        $keysByBackup = [];
        foreach ($listing['keys'] as $object) {
            $relative = substr($object['key'], strlen($config->prefix));
            $name = (string) strtok($relative, '/');
            if ($name === '' || preg_match(self::NAME_PATTERN, $name) !== 1 || !isset($known[$name]) || !str_contains($relative, '/')) {
                continue;
            }
            // Audit 4.2.0 (AP-06.7/AP-18.4, TMP-AP06-3): maßgeblich ist der Zeitpunkt im Backup-Namen, nicht der Upload.
            // Holt der Cron ein älteres Backup nach dem neuesten nach, war es sonst das „jüngste“ Objekt und das
            // neueste Backup fiel unter „letzte N“.
            $timestamp = self::nameTimestamp($name) ?? (strtotime($object['modified']) ?: 0);
            $groups[$name] = max($groups[$name] ?? 0, $timestamp);
            $keysByBackup[$name][] = $object['key'];
        }
        // (4.4.6) Nur Kopien mit Manifest zählen; sonst verdrängen Reste gescheiterter Uploads gute Sicherungen. Der Status taugt
        // dafür nicht: Scheitert ein erneuter Upload, liegt die frühere vollständige Kopie noch im Speicher.
        $complete = array_filter($groups, static fn (string|int $name): bool => in_array($config->prefix . $name . '/manifest.json', $keysByBackup[$name], true), ARRAY_FILTER_USE_KEY);
        $dated = array_filter(array_map(static fn (string|int $name): ?int => self::nameTimestamp((string) $name), array_combine(array_keys($complete), array_keys($complete))));
        arsort($dated);
        $newest = (string) array_key_first($dated);
        $protected = (string) ($this->db->get_var(
            "SELECT backup_name FROM {$this->prefix}backup_offsite_uploads WHERE target = ? AND status = 'uploaded' ORDER BY uploaded_at DESC LIMIT 1",
            [self::TARGET]
        ) ?? '');
        $victims = self::retentionVictims($complete, (int) $settings['keep_last'], (int) $settings['keep_days'], ($this->clock)(), $protected, $newest);
        // Reste erst löschen, wenn kein Versuch mehr folgt; ein ausstehender Upload läuft vielleicht noch, nach Tagen aber nicht mehr.
        $remains = array_map('strval', array_keys(array_filter(array_diff_key($groups, $complete), static fn (string|int $name): bool => $known[$name], ARRAY_FILTER_USE_KEY)));
        $deleted = [];
        foreach ([...$victims, ...$remains] as $name) {
            $ok = true;
            // Das Manifest zuletzt und nur, wenn alles andere weg ist: Sonst gälte der Rest nicht mehr als Kopie und bliebe für immer liegen.
            $manifest = $config->prefix . $name . '/manifest.json';
            foreach (array_diff($keysByBackup[$name] ?? [], [$manifest]) as $key) {
                $ok = $client->deleteObject($key) && $ok;
            }
            if ($ok && isset($complete[$name])) {
                $ok = $client->deleteObject($manifest);
            }
            if ($ok) {
                $deleted[] = $name;
            }
            // Bei Resten bleiben „fehlgeschlagen“ und der Grund stehen.
            if ($ok && isset($complete[$name])) {
                $this->db->execute(
                    "UPDATE {$this->prefix}backup_offsite_uploads SET status = 'deleted', updated_at = ? WHERE backup_name = ? AND target = ?",
                    [$this->now(), $name, self::TARGET]
                );
            }
        }

        return ['success' => true, 'deleted' => $deleted];
    }

    // ── Prüfen, Status ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Schreibt, liest (HEAD) und löscht ein Testobjekt.
     *
     * @return array{success: bool, message?: string, error?: string}
     */
    public function testConnection(): array
    {
        $config = $this->config();
        $errors = $config->validate();
        if ($errors !== []) {
            return ['success' => false, 'error' => implode(' ', $errors)];
        }
        $client = ($this->clientFactory)($config);
        $key = $config->prefix . '.365cms-verbindungstest-' . bin2hex(random_bytes(4)) . '.txt';
        $temp = tempnam(sys_get_temp_dir(), 'cms-s3-');
        if ($temp === false) {
            return ['success' => false, 'error' => 'Temporäre Datei konnte nicht angelegt werden.'];
        }
        try {
            file_put_contents($temp, '365CMS Verbindungstest ' . $this->now());
            $put = $client->putObject($key, $temp, 'text/plain');
            if (!$put['success']) {
                return ['success' => false, 'error' => 'Schreiben fehlgeschlagen: ' . ($put['error'] ?? '')];
            }
            $head = $client->headObject($key);
            $deleted = $client->deleteObject($key);
            if (!$head['exists']) {
                return ['success' => false, 'error' => 'Lesen fehlgeschlagen: ' . ($head['error'] ?? '')];
            }

            return $deleted
                ? ['success' => true, 'message' => 'Verbindung in Ordnung: Testobjekt geschrieben, gelesen und gelöscht.']
                : ['success' => false, 'error' => 'Schreiben und Lesen klappen, Löschen nicht – für die Aufbewahrung ist das Löschrecht nötig.'];
        } finally {
            @unlink($temp);
        }
    }

    /**
     * Status je Backup-Name.
     *
     * @return array<string, array{status: string, bytes: int, attempts: int, last_error: string, uploaded_at: string}>
     */
    public function statusMap(): array
    {
        try {
            $rows = $this->db->get_results(
                "SELECT backup_name, status, bytes, attempts, last_error, uploaded_at FROM {$this->prefix}backup_offsite_uploads WHERE target = ? ORDER BY updated_at DESC LIMIT 200",
                [self::TARGET]
            ) ?: [];
        } catch (\Throwable) {
            return [];
        }
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row->backup_name] = [
                'status' => (string) $row->status,
                'bytes' => (int) $row->bytes,
                'attempts' => (int) $row->attempts,
                'last_error' => (string) ($row->last_error ?? ''),
                'uploaded_at' => (string) ($row->uploaded_at ?? ''),
            ];
        }

        return $map;
    }

    // ── Intern ──────────────────────────────────────────────────────────────────────────────────────────────────

    private function markPending(string $backupName, string $objectPrefix): void
    {
        $now = $this->now();
        $exists = (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}backup_offsite_uploads WHERE backup_name = ? AND target = ?",
            [$backupName, self::TARGET]
        );
        if ($exists > 0) {
            $this->db->execute(
                "UPDATE {$this->prefix}backup_offsite_uploads SET status = 'pending', attempts = attempts + 1, object_prefix = ?, updated_at = ? WHERE backup_name = ? AND target = ?",
                [$objectPrefix . $backupName . '/', $now, $backupName, self::TARGET]
            );

            return;
        }
        $this->db->execute(
            "INSERT INTO {$this->prefix}backup_offsite_uploads (backup_name, target, object_prefix, status, bytes, files, attempts, created_at, updated_at)
             VALUES (?, ?, ?, 'pending', 0, 0, 1, ?, ?)",
            [$backupName, self::TARGET, $objectPrefix . $backupName . '/', $now, $now]
        );
    }

    /**
     * @param int $attempts zusätzlich gezählte Versuche (4.4.6): Fehler vor dem Upload zählten nie, der Cron meldete sie täglich ohne Ende
     * @return array{success: false, error: string}
     */
    private function fail(string $backupName, string $error, bool $record = true, int $attempts = 0): array
    {
        $error = mb_substr($error, 0, 500);
        if ($record && preg_match(self::NAME_PATTERN, $backupName) === 1) {
            try {
                $now = $this->now();
                $counted = $this->db->get_var(
                    "SELECT attempts FROM {$this->prefix}backup_offsite_uploads WHERE backup_name = ? AND target = ?",
                    [$backupName, self::TARGET]
                );
                $total = max((int) $counted, min(self::MAX_ATTEMPTS, (int) $counted + $attempts));
                if ($counted !== null) {
                    $this->db->execute(
                        "UPDATE {$this->prefix}backup_offsite_uploads SET status = 'failed', last_error = ?, attempts = ?, updated_at = ? WHERE backup_name = ? AND target = ?",
                        [$error, $total, $now, $backupName, self::TARGET]
                    );
                } else {
                    $this->db->execute(
                        "INSERT INTO {$this->prefix}backup_offsite_uploads (backup_name, target, object_prefix, status, bytes, files, attempts, last_error, created_at, updated_at)
                         VALUES (?, ?, '', 'failed', 0, 0, ?, ?, ?, ?)",
                        [$backupName, self::TARGET, $total, $error, $now, $now]
                    );
                }
            } catch (\Throwable) {
            }
        }
        $this->fire('cms_backup_offsite_failed', $backupName, $error);
        try {
            Logger::instance()->withChannel('backup.offsite')->warning('Offsite-Upload fehlgeschlagen.', ['backup' => $backupName, 'error' => $error]);
        } catch (\Throwable) {
        }

        return ['success' => false, 'error' => $error];
    }

    private function fire(string $hook, mixed ...$args): void
    {
        try {
            Hooks::doAction($hook, ...$args);
        } catch (\Throwable) {
        }
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s', ($this->clock)());
    }
}
