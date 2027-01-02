<?php
declare(strict_types=1);

namespace CMS\Ops;

use CMS\Database;
use CMS\DatabaseUpdateRunner;
use CMS\Logger;
use CMS\Services\Backup\RestoreJournal;
use CMS\Services\BackupService;
use CMS\Services\CronRunnerService;
use CMS\Services\OptionStore;
use CMS\Services\UpdateService;
use CMS\Services\Security\UpdateSignatureVerifier;
use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Gemeinsame Vorprüfung für Admin, Konsole und Cron (4.3.0, W1.3).
 *
 * `Preflight::run($profil)` liefert einen {@see PreflightReport} mit Zeilen im Format der Admin-Seite „Updates“
 * (`label`, `current`, `required`, `status`, `instruction`, `path`) plus `key` und `code`. Status: `ok`, `info`
 * (sichtbar, ohne Hinweis in der Warnzentrale), `warning` oder `blocked`.
 *
 * Die Prüfungen stammen aus `UpdatesModule::getPreflightData()` und `UpdateService::getSystemRequirements()` (4.2);
 * beide nutzen jetzt diese Klasse, damit Admin-Seite und Konsole dasselbe Ergebnis zeigen.
 *
 * 4.3.2 (Audit 4.3 OPS-07): Das Profil `general` (`cli.php check`) prüft zusätzlich das Sperrverzeichnis (`locks`,
 * `lock_running`), dessen Dateisystem (`lock_fs`) und meldet die Besitzer der Datenverzeichnisse (`owners`).
 * 4.3.3: Ein für alle beschreibbares Sperrverzeichnis blockiert (`lock_dir_insecure`, OPS-01); überfällige Sperren
 * meldet zusätzlich der Alarm `ops.lock_overdue:<name>` (OPS-07).
 */
final class Preflight
{
    public const PROFILES = ['status', 'general', 'update', 'schema', 'backup'];

    public const MIN_FREE_BYTES = 1073741824;   // 1 GB: darunter blockiert
    public const WARN_FREE_BYTES = 2147483648;  // 2 GB: darunter Hinweis
    public const MIN_MYSQL_VERSION = '5.7.0';
    public const BACKUP_MAX_AGE_SECONDS = 86400;
    /** Höchstens so viele Sperrdateien prüft `check` (nach Name sortiert). */
    public const MAX_LOCK_FILES = 200;
    /** Dateisysteme, auf denen `flock` unzuverlässig ist. */
    public const NETWORK_FILESYSTEMS = ['nfs', 'nfs4', 'cifs', 'smb3', 'smbfs'];

    /** Prüfungen je Profil, in Anzeigereihenfolge. */
    private const PROFILE_CHECKS = [
        'status' => ['php', 'paths'],
        // Audit 4.3 OPS-07: Sperrverzeichnis, laufende Sperren, Dateisystem und Besitzer nur in `general` (`check`).
        // 4.3.4 (Audit 4.2 AP-09.3 INFO-4): `update_swap` = Tauschjournal eines abgebrochenen Core-Updates, alte Reste.
        // Audit 4.3.6: `htaccess_backup` = vom Core-Update gesicherte, angepasste .htaccess (UPD-01, auch Warnzentrale),
        // `cron_user` = letzter Cron-Lauf als root (UPD-04).
        'general' => ['php', 'database', 'extensions', 'paths', 'locks', 'lock_fs', 'owners', 'schema', 'update_lock', 'update_swap', 'htaccess_backup', 'cron_user'],
        'update' => ['php', 'database', 'extensions', 'disk', 'paths', 'update_lock', 'update_swap', 'htaccess_backup', 'maintenance', 'signature', 'scheduled_pages'],
        'schema' => ['php', 'database', 'extensions', 'disk', 'paths', 'update_lock', 'update_swap', 'backup', 'scheduled_pages'],
        'backup' => ['php', 'database', 'disk', 'paths', 'schema', 'update_lock'],
    ];

    /** Schreibbare Laufzeitverzeichnisse je Profil. */
    private const PROFILE_PATHS = [
        'status' => ['cache', 'logs'],
        'general' => ['cache', 'backups', 'logs', 'assets'],
        'update' => ['cache', 'backups', 'logs', 'assets'],
        'schema' => ['cache', 'logs'],
        'backup' => ['cache', 'backups', 'logs'],
    ];

    public static function run(string $profile): PreflightReport
    {
        if (!isset(self::PROFILE_CHECKS[$profile])) {
            throw new \InvalidArgumentException('Unbekanntes Preflight-Profil: ' . $profile);
        }

        $rows = [];
        foreach (self::PROFILE_CHECKS[$profile] as $check) {
            try {
                $rows = [...$rows, ...match ($check) {
                    'php' => [self::phpRow()],
                    'database' => [self::databaseRow()],
                    'extensions' => self::extensionRows(self::extensionRequirements()),
                    'disk' => [self::diskRow(self::diskRequirement($profile === 'backup'
                        ? BackupService::resolveConfiguredBackupRoot()
                        : (string) ABSPATH))],
                    'paths' => self::pathRows(self::runtimePathRequirements(self::PROFILE_PATHS[$profile])),
                    'schema' => [self::schemaRow()],
                    'update_lock' => [self::updateLockRow(
                        // 4.4.6: Sperre eines abgebrochenen Datenbank-Imports; die Wiederherstellung löst sie auf und darf starten.
                        $profile === 'backup' && RestoreJournal::interrupted() ? 0 : self::updateLockUntil()
                    )],
                    'update_swap' => [self::updateSwapRow(is_file(UpdateService::swapJournalPath()), UpdateService::findUpdateWorkdirs())],
                    'htaccess_backup' => [self::htaccessBackupRow(UpdateService::findHtaccessBackups())],
                    'cron_user' => [self::cronUserRow(self::lastCronRootRunAt())],
                    'locks' => [self::lockDirectoryRow(), self::lockRunningRow()],
                    'lock_fs' => [self::lockFilesystemRow()],
                    'owners' => [self::ownerRow(self::ownerRequirements())],
                    'maintenance' => [self::maintenanceRow()],
                    'backup' => [self::backupRow()],
                    'signature' => [self::signatureRow(UpdateSignatureVerifier::fromEnvironment())],
                    'scheduled_pages' => self::scheduledPagesRows(),
                }];
            } catch (\Throwable $e) {
                self::logCheckFailure($profile, $check, $e);
                $rows[] = self::row($check, 'Prüfung ' . $check, 'nicht ermittelbar', '—', 'warning',
                    'Prüfung fehlgeschlagen; Fehlerprotokoll prüfen (Log-Kanal preflight).', 'check_failed');
            }
        }

        return new PreflightReport($profile, $rows);
    }

    /**
     * Paketbezogene Vorprüfung für ein Core-, Plugin- oder Theme-Update. `$targetChecks` = null ermittelt die Zielpfade
     * selbst; Tests übergeben `[]`.
     *
     * @param array<string, mixed> $payload Update-Eintrag (`update_available`, `latest_version`, `sha256`, `signatures`,
     *                                      `requires_php`, `requires_cms`)
     * @param list<string> $blockingMessages Sperrgründe der globalen Prüfung
     * @param list<array<string, mixed>>|null $targetChecks
     * @return array{ready: bool, checks: list<array<string, mixed>>, blocking_messages: list<string>}
     */
    public static function component(
        string $component,
        array $payload,
        array $blockingMessages = [],
        ?UpdateSignatureVerifier $verifier = null,
        ?array $targetChecks = null,
        ?int $latestBackupAt = null
    ): array {
        $checks = [];
        $updateAvailable = !empty($payload['update_available']);

        if ($component === 'core' && $updateAvailable) {
            $signatureCheck = self::coreSignatureRow($verifier ?? UpdateSignatureVerifier::fromEnvironment(), $payload);
            $checks[] = $signatureCheck;
            if ($signatureCheck['status'] === 'blocked') {
                $blockingMessages[] = 'Paketsignatur: ' . $signatureCheck['instruction'];
            }
        }

        foreach ($targetChecks ?? self::targetRequirementsFor($component) as $target) {
            if (!is_array($target)) {
                continue;
            }
            $row = self::pathRow($target);
            $checks[] = $row;
            if ($row['status'] === 'blocked') {
                $blockingMessages[] = $row['label'] . ': ' . $row['instruction'];
            }
        }

        $requiresPhp = trim((string) ($payload['requires_php'] ?? ''));
        if ($requiresPhp !== '') {
            $phpMet = version_compare(PHP_VERSION, $requiresPhp, '>=');
            $checks[] = self::row('requires_php', 'Paketanforderung: PHP', PHP_VERSION, $requiresPhp, $phpMet ? 'ok' : 'blocked',
                'PHP auf mindestens ' . $requiresPhp . ' aktualisieren, bevor dieses Update installiert wird.', $phpMet ? '' : 'php_version');
            if (!$phpMet) {
                $blockingMessages[] = 'Paketanforderung PHP: mindestens ' . $requiresPhp . ' erforderlich.';
            }
        }

        $requiresCms = trim((string) ($payload['requires_cms'] ?? ''));
        if ($requiresCms !== '') {
            $current = defined('CMS_VERSION') ? (string) CMS_VERSION : Version::CURRENT;
            $cmsMet = version_compare($current, $requiresCms, '>=');
            $checks[] = self::row('requires_cms', 'Paketanforderung: 365CMS', $current, $requiresCms, $cmsMet ? 'ok' : 'blocked',
                'Zuerst den Core auf mindestens ' . $requiresCms . ' anheben oder ein passendes Paket verwenden.', $cmsMet ? '' : 'cms_version');
            if (!$cmsMet) {
                $blockingMessages[] = 'Paketanforderung 365CMS: mindestens ' . $requiresCms . ' erforderlich.';
            }
        }

        // AP-09.3 (INFO-3): Vor einem Core-Update auf eine frische Sicherung hinweisen; sperrt nicht.
        if ($component === 'core' && $updateAvailable) {
            $checks[] = self::backupRow($latestBackupAt);
        }

        $blockingMessages = array_values(array_unique($blockingMessages));

        return [
            'ready' => $blockingMessages === [],
            'checks' => array_map(static function (array $row): array {
                unset($row['path']);
                return $row;
            }, $checks),
            'blocking_messages' => $blockingMessages,
        ];
    }

    // ---------------------------------------------------------------- Einzelprüfungen

    /** @return array<string, string> */
    public static function phpRow(string $current = PHP_VERSION): array
    {
        $required = Version::minimumPhp();
        $met = version_compare($current, $required, '>=');

        return self::row('php', 'PHP-Version', $current, $required, $met ? 'ok' : 'blocked',
            'PHP auf mindestens ' . $required . ' anheben.', $met ? '' : 'php_version');
    }

    /** @return array<string, string> */
    public static function databaseRow(): array
    {
        try {
            $raw = trim((string) Database::instance()->get_var('SELECT VERSION()'));
        } catch (\Throwable) {
            return self::row('database', 'MySQL / MariaDB', 'Keine Verbindung', self::MIN_MYSQL_VERSION, 'blocked',
                'Datenbankverbindung (Zugangsdaten in config.php, Server erreichbar) prüfen.', 'database_unavailable');
        }

        if (preg_match('/^\d+\.\d+\.\d+/', $raw, $match) !== 1) {
            return self::row('database', 'MySQL / MariaDB', $raw !== '' ? $raw : 'Unbekannt', self::MIN_MYSQL_VERSION, 'info',
                'Version nicht erkannt; im Diagnosebereich prüfen.');
        }

        $met = version_compare($match[0], self::MIN_MYSQL_VERSION, '>=');

        return self::row('database', 'MySQL / MariaDB', $match[0], self::MIN_MYSQL_VERSION, $met ? 'ok' : 'blocked',
            'MySQL/MariaDB auf eine unterstützte Version aktualisieren.', $met ? '' : 'database_version');
    }

    /**
     * Pflicht- und empfohlene PHP-Erweiterungen (bis 4.2 in `UpdateService`).
     *
     * @return array<string, array{label: string, required: bool, loaded: bool, instruction: string}>
     */
    public static function extensionRequirements(): array
    {
        $definitions = [
            'pdo' => ['PDO', true, 'PHP-Erweiterung PDO aktivieren.'],
            'pdo_mysql' => ['PDO MySQL', true, 'PHP-Erweiterung pdo_mysql aktivieren.'],
            'mbstring' => ['mbstring', true, 'PHP-Erweiterung mbstring aktivieren.'],
            'json' => ['json', true, 'PHP-Erweiterung json aktivieren.'],
            'zip' => ['zip', true, 'PHP-Erweiterung zip für Update-Pakete aktivieren.'],
            'curl' => ['curl', true, 'PHP-Erweiterung curl für Update-Checks und Downloads aktivieren.'],
            'gd' => ['GD', false, 'PHP-Erweiterung GD für Bild- und Medienfunktionen aktivieren.'],
            'sodium' => ['sodium', false, 'PHP-Erweiterung sodium aktivieren (Prüfung signierter Core-Updates, verschlüsselte Backups).'],
        ];

        $extensions = [];
        foreach ($definitions as $key => [$label, $required, $instruction]) {
            $extensions[$key] = ['label' => $label, 'required' => $required, 'loaded' => extension_loaded($key), 'instruction' => $instruction];
        }

        return $extensions;
    }

    /**
     * @param array<string, array<string, mixed>> $extensions Ergebnis von {@see extensionRequirements()}
     * @return list<array<string, string>>
     */
    public static function extensionRows(array $extensions): array
    {
        $rows = [];
        foreach ($extensions as $key => $extension) {
            $required = !empty($extension['required']);
            $loaded = !empty($extension['loaded']);
            $rows[] = self::row('extension:' . $key, 'PHP-Erweiterung: ' . (string) ($extension['label'] ?? $key),
                $loaded ? 'Aktiv' : 'Fehlt', $required ? 'Erforderlich' : 'Empfohlen',
                $loaded ? 'ok' : ($required ? 'blocked' : 'warning'), (string) ($extension['instruction'] ?? ''),
                $loaded ? '' : ($required ? 'extension_missing' : 'extension_recommended'));
        }

        return $rows;
    }

    /**
     * Freier Speicher. `$freeBytes` = null misst, `false` steht für „nicht ermittelbar“ (Tests übergeben Werte).
     *
     * @return array<string, mixed>
     */
    public static function diskRequirement(string $path, int|false|null $freeBytes = null): array
    {
        $totalBytes = null;
        if ($freeBytes === null) {
            $free = @disk_free_space($path);
            $total = @disk_total_space($path);
            $freeBytes = ($free === false || $total === false) ? false : (int) $free;
            $totalBytes = $total === false ? null : (int) $total;
        }
        $detected = $freeBytes !== false;

        return [
            'path' => rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR),
            'detected' => $detected,
            'free_bytes' => $detected ? $freeBytes : null,
            'total_bytes' => $detected ? $totalBytes : null,
            'required_free_bytes' => self::MIN_FREE_BYTES,
            'recommended_free_bytes' => self::WARN_FREE_BYTES,
            'met' => $detected ? $freeBytes >= self::MIN_FREE_BYTES : null,
            'warning' => !$detected || $freeBytes < self::WARN_FREE_BYTES,
            'instruction' => 'Freien Speicher des Volumes erhöhen; für Staging, Download, Rollback und Backups sollte mindestens 1 GB frei sein.',
        ];
    }

    /**
     * @param array<string, mixed> $disk Ergebnis von {@see diskRequirement()}
     * @return array<string, string>
     */
    public static function diskRow(array $disk): array
    {
        $status = match (true) {
            ($disk['met'] ?? null) === false => 'blocked',
            ($disk['met'] ?? null) === true && empty($disk['warning']) => 'ok',
            default => 'warning',
        };

        return self::row('disk', 'Freier Speicher', self::formatBytes($disk['free_bytes'] ?? null),
            'mind. ' . self::formatBytes($disk['required_free_bytes'] ?? self::MIN_FREE_BYTES), $status,
            (string) ($disk['instruction'] ?? ''), match ($status) {
                'blocked' => 'disk_low',
                'warning' => 'disk_warning',
                default => '',
            }, (string) ($disk['path'] ?? ''));
    }

    /**
     * Laufzeitverzeichnisse (bis 4.2 in `UpdateService`); `$only` begrenzt auf die genannten Schlüssel.
     *
     * @param list<string>|null $only
     * @return array<string, array<string, mixed>>
     */
    public static function runtimePathRequirements(?array $only = null): array
    {
        $definitions = [
            'cache' => ['Cache', static fn (): string => ABSPATH . 'cache', 'Schreibrechte für `cache/` vergeben oder das Verzeichnis anlegen.'],
            'backups' => ['Backups', static fn (): string => BackupService::resolveConfiguredBackupRoot(), 'Schreibrechte für das Backup-Verzeichnis (`backups/` bzw. `CMS_BACKUP_PATH`) vergeben oder das Verzeichnis anlegen.'],
            'logs' => ['Logs', static fn (): string => ABSPATH . 'logs', 'Schreibrechte für `logs/` vergeben oder das Verzeichnis anlegen.'],
            'assets' => ['Assets', static fn (): string => ABSPATH . 'assets', 'Schreibrechte für `assets/` vergeben oder das Verzeichnis anlegen.'],
        ];

        $paths = [];
        foreach ($definitions as $key => [$label, $path, $instruction]) {
            if ($only === null || in_array($key, $only, true)) {
                $paths[$key] = self::pathRequirement($label, $path(), $instruction);
            }
        }

        return $paths;
    }

    /**
     * Zielpfade der Installation (bis 4.2 in `UpdateService`).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function installTargetRequirements(): array
    {
        $coreRoot = rtrim((string) ABSPATH, '/\\');

        return [
            'core_root' => self::pathRequirement('CMS-Root', $coreRoot, 'Das CMS-Root muss für Core-Updates schreibbar sein.'),
            'core_parent' => self::pathRequirement('Core-Staging-Parent', dirname($coreRoot), 'Das Verzeichnis oberhalb des CMS-Roots muss für Staging/Rollback schreibbar sein.'),
            'plugins_root' => self::pathRequirement('Plugin-Verzeichnis', defined('PLUGIN_PATH') ? (string) PLUGIN_PATH : ABSPATH . 'plugins', 'Das Plugin-Verzeichnis muss für automatische Plugin-Updates schreibbar sein.'),
            'themes_root' => self::pathRequirement('Theme-Verzeichnis', defined('THEME_PATH') ? (string) THEME_PATH : ABSPATH . 'themes', 'Das Theme-Verzeichnis muss für automatische Theme-Updates schreibbar sein.'),
        ];
    }

    /** @return array{label: string, path: string, exists: bool, writable: bool, met: bool, instruction: string} */
    public static function pathRequirement(string $label, string $path, string $instruction): array
    {
        $normalized = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
        $exists = $normalized !== '' && (is_dir($normalized) || is_file($normalized));
        $writable = $exists && is_writable($normalized);

        return ['label' => $label, 'path' => $normalized, 'exists' => $exists, 'writable' => $writable, 'met' => $exists && $writable, 'instruction' => $instruction];
    }

    /**
     * Gültigkeit der Wartungssperre `cache/.update.lock` wie in `index.php`/`cron.php`: Inhalt = Ablaufzeit, leere Datei
     * gilt 60 Minuten, höchstens 60 Minuten ab Änderungszeit. Liefert die Ablaufzeit oder 0, wenn keine Sperre gilt.
     */
    public static function updateLockUntil(?string $file = null, ?int $now = null): int
    {
        $file ??= ABSPATH . 'cache/.update.lock';
        $now ??= time();
        clearstatcache(true, $file);
        $mtime = is_file($file) ? (int) @filemtime($file) : 0;
        if ($mtime <= 0) {
            return 0;
        }
        $until = (int) trim((string) @file_get_contents($file, false, null, 0, 32));
        $until = $until > 0 ? min($until, $mtime + 3600) : $mtime + 3600;

        return $until > $now ? $until : 0;
    }

    /** @return array<string, string> */
    public static function updateLockRow(int $until): array
    {
        return $until > 0
            ? self::row('update_lock', 'Update-Sperre', 'aktiv bis ' . date('H:i', $until), 'frei', 'blocked',
                'Ein Core-Update tauscht gerade Dateien aus; nach dessen Ende erneut versuchen.', 'update_in_progress')
            : self::row('update_lock', 'Update-Sperre', 'frei', 'frei', 'ok', '');
    }

    /**
     * 4.3.4 (Audit 4.2 AP-09.3 INFO-4, NEW-UM-02): Tauschjournal eines mitten im Tausch abgebrochenen Core-Updates
     * (`blocked`, `update_interrupted`) und Arbeitsverzeichnisse abgebrochener Updates, die älter als 6 Stunden sind
     * (`warning`, `update_leftovers`; das nächste Update räumt sie unter der Sperre update-install auf).
     *
     * @param list<array{path: string, kind: string, age: int, has_files: bool}> $leftovers
     * @return array<string, string>
     */
    public static function updateSwapRow(bool $journalPending, array $leftovers = []): array
    {
        if ($journalPending) {
            return self::row('update_swap', 'Core-Tausch', 'unterbrochen', 'abgeschlossen', 'blocked',
                'Ein Core-Update wurde mitten im Tausch abgebrochen. Auf der Konsole `php CMS/update-recover.php` ausführen (Status, dann --rollback oder --forward).',
                'update_interrupted', UpdateService::UPDATE_SWAP_JOURNAL);
        }
        if ($leftovers !== []) {
            $names = array_map(static fn (array $item): string => basename(dirname($item['path'])) . '/' . basename($item['path']), $leftovers);

            return self::row('update_swap', 'Core-Tausch', count($leftovers) . ' Rest(e) abgebrochener Updates', 'keine', 'warning',
                'Arbeitsverzeichnisse abgebrochener Updates: ' . implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ' …' : '')
                . '. Das nächste Update räumt Staging-Reste auf und schiebt fehlende Plugins oder Themes zurück; Rollback-Verzeichnisse mit Inhalt prüfen und danach löschen.',
                'update_leftovers');
        }

        return self::row('update_swap', 'Core-Tausch', 'abgeschlossen', 'abgeschlossen', 'ok', '');
    }

    /** @return array<string, string> */
    public static function schemaRow(): array
    {
        $status = (new DatabaseUpdateRunner(Database::instance()))->getStatus();
        $current = (string) ($status['installed_schema_version'] ?? '') ?: '—';
        $target = (string) ($status['target_schema_version'] ?? '') ?: '—';

        return match (true) {
            !empty($status['downgrade_detected']) => self::row('schema', 'Datenbankschema', $current, $target, 'warning',
                'Die Datenbank ist neuer als der Code; Core auf die passende Version bringen.', 'schema_downgrade'),
            !empty($status['schema_update_required']) || !empty($status['version_update_required']) => self::row('schema', 'Datenbankschema',
                $current, $target, 'warning', 'Datenbank-Update ausführen (Updates → Datenbank-Update).', 'schema_update_pending'),
            default => self::row('schema', 'Datenbankschema', $current, $target, 'ok', ''),
        };
    }

    /**
     * 4.6.1 (B46-05): Bis 4.6.0 erschienen Seiten mit einem Termin in der Zukunft sofort. Vor und nach dem Datenbank-Update auf v37 nennt
     * die Prüfung ihre Zahl und einzeln die Seiten, die als Rechtstext, Anmelde- oder Kontaktseite dienen. Wartet keine davon mehr auf
     * ihren Termin, entfällt die Zeile.
     *
     * @param array{count: int, pages: list<array{title: string, published_at: string}>, assigned: list<array{role: string, title: string, published_at: string}>}|null $pages
     *        null ermittelt den Stand; Tests übergeben ihn
     * @return list<array<string, string>>
     */
    public static function scheduledPagesRows(?array $pages = null): array
    {
        $pages ??= ScheduledPages::isNoticeDue(Database::instance()) ? ScheduledPages::report(Database::instance()) : null;
        if ($pages === null || $pages['count'] === 0) {
            return [];
        }
        $when = static fn (array $page): string => '„' . $page['title'] . '“ (' . date('d.m.Y H:i', (int) strtotime($page['published_at'])) . ')';
        $text = 'Diese Seiten sind veröffentlicht, ihr Termin liegt aber in der Zukunft. Ab 4.6.1 erscheinen sie erst dann.';
        if ($pages['assigned'] !== []) {
            $text .= ' Darunter zugeordnete Seiten: ' . implode(', ', array_map(static fn (array $page): string => $page['role'] . ' ' . $when($page), $pages['assigned'])) . '.';
        }
        $text .= ' Alle: ' . implode(', ', array_map($when, $pages['pages'])) . ($pages['count'] > count($pages['pages']) ? ' …' : '') . '.'
            . ' Soll eine Seite sofort erscheinen, setze sie auf Entwurf und veröffentliche sie erneut.';

        return [self::row('scheduled_pages', 'Seiten mit Termin in der Zukunft', (string) $pages['count'], 'geprüft',
            $pages['assigned'] !== [] ? 'warning' : 'info', $text, 'scheduled_pages')];
    }

    /**
     * Wartungsmodus vor einem Update empfohlen. Nur `info`: Die Warnzentrale soll keinen Dauerhinweis zeigen.
     *
     * @return array<string, string>
     */
    public static function maintenanceRow(?bool $enabled = null): array
    {
        $enabled ??= OptionStore::getInstance()->get('maintenance_mode', '0') === '1';

        return self::row('maintenance', 'Wartungsmodus', $enabled ? 'an' : 'aus', 'an (empfohlen)', $enabled ? 'ok' : 'info',
            $enabled ? '' : 'Für Core- und Datenbank-Update den Wartungsmodus einschalten, damit Besucher keine halb aktualisierte Seite sehen.',
            $enabled ? '' : 'maintenance_off');
    }

    /**
     * Letzte vollständige Sicherung. `$latestAt` = null liest `BackupService::getBackupOverview()`; 0 = keine.
     *
     * @return array<string, string>
     */
    public static function backupRow(?int $latestAt = null, ?int $now = null): array
    {
        $latestAt ??= (int) (BackupService::getInstance()->getBackupOverview()['latest']['timestamp'] ?? 0);
        $now ??= time();
        $instruction = 'Vorher ein Backup erstellen (Werkzeuge → Backups).';

        if ($latestAt <= 0) {
            return self::row('backup', 'Letzte Sicherung', 'keine', 'jünger als 24 h', 'warning', $instruction, 'backup_missing');
        }

        $stale = $now - $latestAt > self::BACKUP_MAX_AGE_SECONDS;

        return self::row('backup', 'Letzte Sicherung', date('d.m.Y H:i', $latestAt), 'jünger als 24 h', $stale ? 'warning' : 'ok',
            $stale ? $instruction : '', $stale ? 'backup_stale' : '');
    }

    /**
     * Zustand der Signaturprüfung von Core-Paketen (42X-06). Sperrt nie global: `ok`, `info` oder `warning`.
     *
     * @return array<string, string>
     */
    public static function signatureRow(UpdateSignatureVerifier $verifier): array
    {
        $state = $verifier->describe();
        $invalidMode = $state['configured_mode_valid'] ? '' : ' Unbekannter Wert in CMS_UPDATE_SIGNATURE_MODE wird ignoriert.';

        [$current, $status, $instruction] = match ($state['mode']) {
            UpdateSignatureVerifier::MODE_UNCONFIGURED => [
                'Kein Vertrauensanker hinterlegt',
                'info',
                'Core-Updates werden wie bisher nur über die SHA-256-Prüfsumme des Manifests geprüft. Die Signaturprüfung wird mit dem ersten öffentlichen Release-Schlüssel des Herausgebers automatisch erzwungen.',
            ],
            UpdateSignatureVerifier::MODE_OFF => [
                'Abgeschaltet (CMS_UPDATE_SIGNATURE_MODE = off)',
                'warning',
                'Signaturen von Core-Paketen werden nicht geprüft. Nur vorübergehend nutzen und den Eintrag in config/app.php danach entfernen.',
            ],
            UpdateSignatureVerifier::MODE_WARN => [
                'Nur Warnung (CMS_UPDATE_SIGNATURE_MODE = warn)',
                'warning',
                'Ungültig signierte oder unsignierte Core-Pakete werden installiert und nur protokolliert. Für vollen Schutz den Eintrag in config/app.php entfernen.',
            ],
            default => $state['anchors_usable'] > 0 && $state['sodium']
                ? ['Erzwungen (' . $state['anchors_usable'] . ' gültige Schlüssel)', 'ok', 'Nur Core-Pakete mit gültiger Signatur eines hinterlegten Schlüssels werden installiert.']
                : [
                    $state['sodium'] ? 'Erzwungen, aber kein gültiger Schlüssel' : 'Erzwungen, aber sodium fehlt',
                    'warning',
                    $state['sodium']
                        ? 'Alle hinterlegten Schlüssel sind abgelaufen, widerrufen oder fehlerhaft; automatische Core-Updates sind gesperrt. Core manuell mit dem Vollpaket aktualisieren (Signatur vorher mit RELEASE/tools/sign-update.php verify aus dem Repository prüfen, ohne Signatur die SHA-256 mit full_package_sha256 aus dem Update-Feed vergleichen); Schlüsselwechsel siehe DOC/core/SECURITY.md, Abschnitt 8a.'
                        : 'PHP-Erweiterung sodium aktivieren; ohne sie sind automatische Core-Updates gesperrt.',
                ],
        };

        return self::row('signature', 'Signaturprüfung Core-Updates', $current, 'Erzwungen', $status, $instruction . $invalidMode,
            $status === 'warning' ? 'signature_weak' : '');
    }

    public static function formatBytes(mixed $bytes): string
    {
        if (!is_numeric($bytes) || (float) $bytes < 0) {
            return '—';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            ++$unit;
        }

        return number_format($value, $unit === 0 ? 0 : 1, ',', '.') . ' ' . $units[$unit];
    }

    // ---------------------------------------------------------------- intern

    /**
     * Signatur des angebotenen Core-Pakets gegen das Manifest (Version, SHA-256). Maßgeblich bleibt die Prüfung der
     * heruntergeladenen Datei in `UpdateService`; diese Zeile zeigt das Ergebnis vor dem Klick.
     *
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private static function coreSignatureRow(UpdateSignatureVerifier $verifier, array $payload): array
    {
        $verdict = $verifier->evaluate(
            UpdateSignatureVerifier::CORE_PACKAGE,
            UpdateSignatureVerifier::TYPE_UPDATE,
            (string) ($payload['latest_version'] ?? ''),
            strtolower((string) ($payload['sha256'] ?? '')),
            array_values(array_filter((array) ($payload['signatures'] ?? []), 'is_array'))
        );

        $status = match (true) {
            !$verdict['accepted'] => 'blocked',
            $verdict['verified'] => 'ok',
            $verdict['mode'] === UpdateSignatureVerifier::MODE_UNCONFIGURED => 'info',
            default => 'warning',
        };

        return self::row('package_signature', 'Paketsignatur',
            $verdict['verified'] ? 'Gültig (Schlüssel ' . $verdict['key_id'] . ')' : $verdict['message'],
            $verdict['mode'] === UpdateSignatureVerifier::MODE_ENFORCE ? 'Gültige Signatur' : 'Gültige Signatur (nicht erzwungen)',
            $status, $verdict['message'], $status === 'blocked' ? 'signature_rejected' : '');
    }

    /** @return list<array<string, mixed>> */
    private static function targetRequirementsFor(string $component): array
    {
        $targets = self::installTargetRequirements();

        return match ($component) {
            'core' => [$targets['core_root'], $targets['core_parent']],
            'theme' => [$targets['themes_root']],
            'plugin' => [$targets['plugins_root']],
            default => [],
        };
    }

    /**
     * @param array<string, array<string, mixed>> $paths
     * @return list<array<string, string>>
     */
    private static function pathRows(array $paths): array
    {
        return array_values(array_map(self::pathRow(...), $paths));
    }

    /**
     * @param array<string, mixed> $path Ergebnis von {@see pathRequirement()}
     * @return array<string, string>
     */
    private static function pathRow(array $path): array
    {
        $exists = !empty($path['exists']);
        $writable = !empty($path['writable']);
        $met = !empty($path['met']);

        return self::row('path:' . strtolower((string) ($path['label'] ?? 'pfad')), (string) ($path['label'] ?? 'Verzeichnis'),
            $writable ? 'Beschreibbar' : ($exists ? 'Nicht beschreibbar' : 'Fehlt'), 'Beschreibbar', $met ? 'ok' : 'blocked',
            (string) ($path['instruction'] ?? ''), $met ? '' : 'path_not_writable', (string) ($path['path'] ?? ''));
    }

    /** @return array{key: string, label: string, current: string, required: string, status: string, instruction: string, code: string, path: string} */
    private static function row(string $key, string $label, string $current, string $required, string $status, string $instruction, string $code = '', string $path = ''): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'current' => $current,
            'required' => $required,
            'status' => $status,
            'instruction' => $instruction,
            'code' => $code,
            'path' => $path,
        ];
    }

    /**
     * Audit 4.3.6 UPD-01: Sicherungen einer angepassten .htaccess, die ein Core-Update im CMS-Root abgelegt hat
     * (`.htaccess.bak-<Version>`, Hinweis `htaccess_customized`). Eigene Anpassungen in die neue .htaccess übernehmen
     * und die Sicherung danach löschen.
     *
     * @param list<string> $backups Dateinamen, neueste zuerst
     * @return array<string, string>
     */
    public static function htaccessBackupRow(array $backups): array
    {
        if ($backups === []) {
            return self::row('htaccess_backup', '.htaccess nach Update', 'keine Sicherung', 'keine Sicherung', 'ok', '');
        }

        return self::row('htaccess_backup', '.htaccess nach Update', implode(', ', array_slice($backups, 0, 3)) . (count($backups) > 3 ? ' …' : ''), 'keine Sicherung', 'warning',
            'Das Core-Update hat eine angepasste .htaccess ersetzt und die alte Fassung als ' . $backups[0] . ' im CMS-Root gesichert. '
            . 'Eigene Anpassungen (RewriteBase, Weiterleitungen, PHP-Werte) in die neue .htaccess übernehmen und die Sicherung danach löschen.',
            'htaccess_customized', $backups[0]);
    }

    /** Ohne Datenbank 0: deren Ausfall melden schon die Zeilen `database` und `schema`, nicht noch einmal diese Zeile. */
    private static function lastCronRootRunAt(): int
    {
        try {
            return CronRunnerService::lastRootRunAt();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Audit 4.3.6 UPD-04: letzter Cron-Lauf als root (Hinweis `cron_as_root`). Seit 4.4.0 weist `cron.php`
     * den Aufruf als root ab (Ausnahme: Konstante `CMS_CRON_ALLOW_ROOT`).
     *
     * @param int $lastRootRunAt Unix-Zeit, 0 = letzter Lauf nicht als root
     * @return array<string, string>
     */
    public static function cronUserRow(int $lastRootRunAt): array
    {
        if ($lastRootRunAt <= 0) {
            return self::row('cron_user', 'Cron-Benutzer', 'nicht root', 'nicht root', 'ok', '');
        }

        return self::row('cron_user', 'Cron-Benutzer', 'root (zuletzt ' . date('Y-m-d H:i', $lastRootRunAt) . ')', 'Webserver-Benutzer', 'warning',
            'Der Cron wurde als root gestartet; neue Dateien gehören dann root und sind für PHP im Webserver nicht mehr schreibbar. '
            . 'Den Cron in der Crontab des Webserver-Benutzers eintragen (crontab -u <Webserver-Benutzer> -e) und root-eigene Dateien zurückgeben. '
            . 'Seit 4.4.0 weist cron.php den Aufruf als root ab, es laufen dann keine Aufgaben (Ausnahme: Konstante CMS_CRON_ALLOW_ROOT).',
            'cron_as_root');
    }

    /**
     * Sperrverzeichnis (Audit 4.3 OPS-07): anlegbar bzw. beschreibbar (sonst `lock_dir_unusable`, blockiert), Verzeichnis
     * mit Gruppenschreibrecht, Sperrdateien gruppenbeschreibbar (0660), in der Gruppe des Verzeichnisses und beschreibbar
     * (sonst Hinweis `lock_permissions`). Rechte und Gruppe nicht unter Windows. Audit 4.3 OPS-01 (4.3.3): Für alle
     * beschreibbar (auch mit Sticky-Bit) blockiert mit `lock_dir_insecure`, weil acquire() es ablehnt; mit
     * `CMS_LOCK_ALLOW_WORLD_WRITABLE` bleibt es ein Hinweis `lock_permissions`. `check` ändert nichts auf der Platte.
     *
     * @param bool|null $allowWorldWritable Ausnahme (Test); null = {@see JobLock::worldWritableAllowed()}
     * @return array<string, string>
     */
    public static function lockDirectoryRow(?string $directory = null, ?bool $allowWorldWritable = null): array
    {
        $dir = rtrim($directory ?? JobLock::directory(), '/\\');
        $label = 'Sperrverzeichnis';
        $required = 'beschreibbar, Verzeichnis 0775, Dateien 0660 (mindestens Gruppe rw), nie für alle beschreibbar';
        $allow = $allowWorldWritable ?? JobLock::worldWritableAllowed();
        clearstatcache();
        // Audit 4.3 OPS-13: Ein eigenes CMS_LOCK_PATH soll nur 365CMS nutzen (gleichnamige Sperren kollidieren; die Löschfrist
        // lock_files räumt dort seit 4.3.3 nur erkennbare 365CMS-Sperrdateien auf).
        $unusable = 'Sperrverzeichnis anlegen bzw. beschreibbar machen (0775, Gruppe des Webservers) oder CMS_LOCK_PATH auf ein lokales Verzeichnis setzen, das nur 365CMS nutzt (nicht /run/lock, /var/lock oder /tmp; gleichnamige Sperren anderer Software kollidieren, und die Löschfrist lock_files entfernt dort alte freie Sperrdateien von 365CMS); ohne Sperrverzeichnis laufen Cron, Mail-Warteschlange, Sicherung und Datenbank-Update nicht.';
        if (!is_dir($dir)) {
            $ancestor = self::nearestExisting($dir);
            if (!file_exists($dir) && $ancestor !== null && is_dir($ancestor) && is_writable($ancestor)) {
                return self::row('locks', $label, 'wird beim ersten Lauf angelegt', $required, 'ok', '', '', $dir);
            }

            return self::row('locks', $label, 'Fehlt', $required, 'blocked', $unusable, 'lock_dir_unusable', $dir);
        }
        if (!is_writable($dir)) {
            return self::row('locks', $label, 'Nicht beschreibbar', $required, 'blocked', $unusable, 'lock_dir_unusable', $dir);
        }

        $posix = PHP_OS_FAMILY !== 'Windows';
        $findings = [];
        $dirPerms = (int) @fileperms($dir) & 07777;
        if ($posix && ($dirPerms & 0070) !== 0070) {
            $findings[] = sprintf('Verzeichnis %04o', $dirPerms);
        }
        $open = JobLock::directoryProblem($dir);
        if ($open !== null && !$allow) {
            // Audit 4.3 OPS-01 (4.3.3): acquire() lehnt das Verzeichnis ab; check zeigt nur, ändert nichts.
            return self::row('locks', $label, $open, $required, 'blocked',
                'Schreibrecht für alle entziehen: chmod o-w <Verzeichnis> (0775, mit setgid 2775, Gruppe des Webservers). Sonst können andere lokale Benutzer Sperrdateien vorab anlegen oder austauschen und Cron, Mail-Warteschlange, Sicherung und Datenbank-Update blockieren; seit 4.3.3 verweigern diese Läufe deshalb die Sperre (lock_unavailable). Gehört das Verzeichnis dem ausführenden Prozess und hat es kein Sticky-Bit, entzieht 365CMS das Recht beim nächsten Lauf selbst. Nur wenn Webserver und Konsole keine gemeinsame Gruppe haben (Shared Hosting): in config/app.php define(\'CMS_LOCK_ALLOW_WORLD_WRITABLE\', true). Verzeichnisse mit Sticky-Bit wie /tmp oder /run/lock nie als CMS_LOCK_PATH verwenden.',
                'lock_dir_insecure', $dir);
        }
        if ($open !== null) {
            $findings[] = $open . ' (erlaubt über CMS_LOCK_ALLOW_WORLD_WRITABLE)';
        }
        [$files, $total] = self::lockFiles($dir);
        $lists = ['ohne Gruppenschreibrecht' => [], 'andere Gruppe' => [], 'nicht beschreibbar' => []];
        $dirGroup = @filegroup($dir);
        foreach ($files as $file) {
            $name = basename($file);
            if ($posix && ((int) @fileperms($file) & 0060) !== 0060) {
                $lists['ohne Gruppenschreibrecht'][] = $name;
            }
            if ($posix && $dirGroup !== false && @filegroup($file) !== $dirGroup) {
                $lists['andere Gruppe'][] = $name;
            }
            if (!is_writable($file)) {
                $lists['nicht beschreibbar'][] = $name;
            }
        }
        foreach ($lists as $what => $names) {
            if ($names !== []) {
                $findings[] = $what . ': ' . implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ', …' : '');
            }
        }
        if ($findings !== []) {
            return self::row('locks', $label, implode('; ', $findings), $required, 'warning',
                'Konsole und PHP-FPM müssen dieselben Sperrdateien öffnen können: Verzeichnis auf 0775 setzen (mit setgid 2775 erben neue Dateien die Gruppe, nie für alle beschreibbar), Sperrdateien auf 0660, beide der Gruppe des Webservers zuordnen (z. B. chgrp -R www-data <Verzeichnis>) und die Konsole als Benutzer des Webservers starten.',
                'lock_permissions', $dir);
        }
        $current = sprintf('%04o, %d Sperrdateien', $dirPerms, $total)
            . ($total > count($files) ? sprintf(' (erste %d von %d geprüft)', count($files), $total) : '');

        return self::row('locks', $label, $current, $required, 'ok', '', '', $dir);
    }

    /**
     * Laufende Sperren (Audit 4.3 OPS-07): Hält ein Lauf seine Sperre länger als sein `ttl_seconds`, Hinweis
     * `lock_overdue`. Sperren werden nie nach Zeit gebrochen; seit 4.3.3 zusätzlich Alarm `ops.lock_overdue:<name>`
     * (Alerts\Sources\LockOverdueCheck, Schwelle `alerts.lock_overdue_percent`).
     *
     * @return array<string, string>
     */
    public static function lockRunningRow(): array
    {
        $dir = JobLock::directory();
        $overdue = [];
        $held = [];
        foreach (self::lockFiles($dir)[0] as $file) {
            $name = basename($file, '.lock');
            if (!JobLock::isValidName($name)) {
                continue;
            }
            $holder = JobLock::holder($name);
            if ($holder === null) {
                continue;
            }
            $since = (int) $holder['started_at'] > 0 ? ' seit ' . date('d.m.Y H:i', (int) $holder['started_at']) : '';
            if ($holder['overdue']) {
                $overdue[] = $name . $since . ' (PID ' . (int) $holder['pid'] . ($holder['host'] !== '' ? ', Host ' . $holder['host'] : '') . ')';
            } else {
                $held[] = $name . $since;
            }
        }
        if ($overdue !== []) {
            return self::row('lock_running', 'Laufende Sperren', implode('; ', array_slice($overdue, 0, 5)), 'nicht überfällig', 'warning',
                'Ein Lauf hält seine Sperre länger als vorgesehen. Prozess prüfen und bei einem Hänger beenden; die Sperre wird mit dem Prozessende frei. Sperren werden nie nach Zeit gebrochen.',
                'lock_overdue', $dir);
        }

        return self::row('lock_running', 'Laufende Sperren', $held === [] ? 'keine' : implode('; ', array_slice($held, 0, 5)), 'nicht überfällig', 'ok', '', '', $dir);
    }

    /**
     * Dateisystem des wirksamen Sperrverzeichnisses laut `/proc/mounts` (Audit 4.3 OPS-07). `flock` ist auf NFS/SMB
     * unzuverlässig: Hinweis `lock_on_network_fs`. Ohne `/proc/mounts` (BSD, macOS, Windows) nur `info`.
     *
     * @param string|false|null $mounts Inhalt von /proc/mounts (Test); null = lesen
     * @return array<string, string>
     */
    public static function lockFilesystemRow(?string $directory = null, string|false|null $mounts = null): array
    {
        $dir = rtrim($directory ?? JobLock::directory(), '/\\');
        $label = 'Dateisystem der Sperren';
        $required = 'lokales Dateisystem';
        $mounts ??= is_readable('/proc/mounts') ? @file_get_contents('/proc/mounts') : false;
        $path = self::resolveExisting($dir);
        $best = null;
        if (is_string($mounts) && $mounts !== '' && $path !== '') {
            foreach (preg_split('/\R/', $mounts) ?: [] as $line) {
                $fields = preg_split('/\s+/', trim($line)) ?: [];
                if (count($fields) < 3) {
                    continue;
                }
                $point = (string) preg_replace_callback('/\\\\([0-7]{3})/', static fn (array $m): string => chr((int) octdec($m[1])), $fields[1]);
                $point = $point === '/' ? '/' : rtrim($point, '/');
                $matches = $point === '/' || $path === $point || str_starts_with($path, $point . '/');
                // Längster Mountpunkt gewinnt; bei gleicher Länge die spätere Zeile (darübergelegter Mount).
                if ($matches && ($best === null || strlen($point) >= strlen($best[0]))) {
                    $best = [$point, $fields[2]];
                }
            }
        }
        if ($best === null) {
            return self::row('lock_fs', $label, 'nicht ermittelbar', $required, 'info',
                'Sperrverzeichnis auf lokalem Speicher halten; flock ist auf NFS unzuverlässig.', '', $dir);
        }
        if (in_array(strtolower($best[1]), self::NETWORK_FILESYSTEMS, true)) {
            // Audit 4.3 OPS-13: Hinweis nennt, dass das neue Verzeichnis nur 365CMS gehören darf (Löschfrist lock_files).
            return self::row('lock_fs', $label, $best[1] . ' (' . $best[0] . ')', $required, 'warning',
                'flock ist auf Netzwerk-Dateisystemen unzuverlässig; zwei Prozesse könnten denselben Lauf gleichzeitig starten. In config/app.php CMS_LOCK_PATH auf ein lokales Verzeichnis setzen, das Webserver und Konsole gemeinsam nutzen und das nur 365CMS gehört (nicht /run/lock, /var/lock oder /tmp; gleichnamige Sperren anderer Software kollidieren, und die Löschfrist lock_files entfernt dort alte freie Sperrdateien von 365CMS).',
                'lock_on_network_fs', $dir);
        }

        return self::row('lock_fs', $label, $best[1], $required, 'ok', '', '', $dir);
    }

    /**
     * Besitzer von cache/, uploads/ und Sicherungsverzeichnis (Audit 4.3 OPS-07, SECURITY-PRIVACY C3). Unter Windows leer.
     *
     * @return array<string, array{path: string, uid: int|null, name: string}>
     */
    public static function ownerRequirements(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return [];
        }
        $paths = [
            'cache' => ABSPATH . 'cache',
            'uploads' => defined('UPLOAD_PATH') ? (string) constant('UPLOAD_PATH') : ABSPATH . 'uploads',
            'backups' => BackupService::resolveConfiguredBackupRoot(),
        ];
        $owners = [];
        foreach ($paths as $key => $path) {
            $path = rtrim($path, '/\\');
            $uid = file_exists($path) ? @fileowner($path) : false;
            $uid = is_int($uid) ? $uid : null;
            $name = '';
            if ($uid !== null) {
                $entry = function_exists('posix_getpwuid') ? @posix_getpwuid($uid) : false;
                $name = is_array($entry) && isset($entry['name']) ? (string) $entry['name'] : '#' . $uid;
            }
            $owners[$key] = ['path' => $path, 'uid' => $uid, 'name' => $name];
        }

        return $owners;
    }

    /**
     * Meldet die Besitzer nur (keine Warnung): root:www-data mit Gruppenschreibrecht ist eine gültige Einrichtung, und
     * nicht beschreibbare Verzeichnisse bzw. Sperrdateien melden schon `paths` und `locks`.
     *
     * @param array<string, array{path: string, uid: int|null, name: string}> $owners
     * @return array<string, string>
     */
    public static function ownerRow(array $owners, ?int $processUid = null): array
    {
        $label = 'Besitzer der Datenverzeichnisse';
        $required = 'Benutzer bzw. Gruppe des Webservers';
        if ($owners === []) {
            return self::row('owners', $label, 'nicht ermittelbar', $required, 'info', '');
        }
        $parts = [];
        $rootPath = '';
        foreach ($owners as $key => $owner) {
            $parts[] = $key . ': ' . ($owner['uid'] === null ? 'fehlt' : $owner['name']);
            if ($owner['uid'] === 0 && $rootPath === '') {
                $rootPath = $owner['path'];
            }
        }
        $processUid ??= OpsContext::effectiveUid();
        if ($rootPath !== '' && $processUid !== 0) {
            return self::row('owners', $label, implode(', ', $parts), $required, 'info',
                'Ein Verzeichnis gehört root. Das ist nur in Ordnung, wenn die Gruppe des Webservers schreiben darf (etwa root:www-data mit 2775); sonst den Besitzer auf den Benutzer des Webservers setzen und die Konsole als dieser Benutzer starten.',
                '', $rootPath);
        }

        return self::row('owners', $label, implode(', ', $parts), $required, 'ok', '');
    }

    /**
     * Sperrdateien des Verzeichnisses, nach Name sortiert, höchstens MAX_LOCK_FILES.
     *
     * @return array{0: list<string>, 1: int}
     */
    private static function lockFiles(string $dir): array
    {
        $entries = is_dir($dir) ? @scandir($dir) : false;
        $files = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (str_ends_with($entry, '.lock') && $entry[0] !== '.' && is_file($path) && !is_link($path)) {
                $files[] = $path;
            }
        }
        sort($files);

        return [array_slice($files, 0, self::MAX_LOCK_FILES), count($files)];
    }

    /** Nächster existierender Pfad auf dem Weg nach oben; null, wenn keiner existiert. */
    private static function nearestExisting(string $path): ?string
    {
        $current = $path;
        while (!file_exists($current)) {
            $parent = dirname($current);
            if ($parent === $current) {
                return null;
            }
            $current = $parent;
        }

        return $current;
    }

    /** realpath des nächsten existierenden Vorfahren plus der noch fehlende Rest (Symlinks wie cache → /mnt/nfs). */
    private static function resolveExisting(string $path): string
    {
        $existing = self::nearestExisting($path);
        if ($existing === null) {
            return $path;
        }
        $real = realpath($existing);
        if ($real === false) {
            return $path;
        }

        return rtrim($real, '/\\') . substr($path, strlen(rtrim($existing, '/\\')));
    }

    /**
     * Gescheiterte Einzelprüfung protokollieren. Audit 4.3 OPS-08: Die Zeile meldet nur „Fehlerprotokoll prüfen“; hier
     * steht die Ursache (Klasse, Meldung, Fundstelle). Ein Fehler beim Protokollieren ändert das Ergebnis nicht.
     */
    private static function logCheckFailure(string $profile, string $check, \Throwable $e): void
    {
        try {
            Logger::instance()->withChannel('preflight')->warning('Vorprüfung: Prüfung {check} im Profil {profile} fehlgeschlagen.', [
                'profile' => $profile,
                'check' => $check,
                'exception' => $e,
            ]);
        } catch (\Throwable) {
            // Die Protokollierung darf das Ergebnis der Vorprüfung nicht verändern.
        }
    }
}
