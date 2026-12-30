<?php
/**
 * Systemhinweise für den Fußbereich der Admin-Seitenleiste (nur Administratoren).
 *
 * Prüft: letzter Cron-Lauf fehlgeschlagen, letztes Backup älter als 24 Stunden (oder keins),
 * verfügbare Core- bzw. Plugin-Updates. Das Gesamtergebnis wird 5 Minuten gecacht, die teure
 * Plugin-Update-Prüfung (Remote-Abfragen) zusätzlich 1 Stunde.
 *
 * Der Cache ist für alle Konten gleich. Hinweise, die nur Konten mit einer bestimmten Berechtigung sehen dürfen, tragen
 * diese Berechtigung (`registerCheck(..., $capability)` bzw. `makeNotice(..., $capability)`); `getNotices()` filtert sie
 * erst bei der Ausgabe für das anfragende Konto (4.3.5, Audit 4.3). Prüfungen selbst fragen keine Berechtigungen ab.
 *
 * @package 365CMS
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\CacheManager;
use CMS\Logger;
use CMS\PluginManager;
use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

final class AdminNoticeService
{
    /** v2 (4.3.5): Einträge können eine Berechtigung tragen, gefiltert wird bei der Ausgabe. */
    public const CACHE_KEY = 'admin_system_notices_v2';
    public const CACHE_TTL = 300;
    /** Cache der Plugin-Update-Prüfung (auch vom Update-Badge im Admin-Menü gelesen). */
    public const PLUGIN_UPDATES_CACHE_KEY = 'admin_system_notices_plugin_updates_v1';
    private const PLUGIN_UPDATES_CACHE_TTL = 3600;
    private const BACKUP_MAX_AGE = 86400;

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /** @var array<string, callable(): ?array> zusätzliche Prüfungen der Funktionsbereiche */
    private static array $registeredChecks = [];
    /** @var array<string, string> Berechtigung, die ein Konto für die Hinweise einer Prüfung braucht (Name → Capability) */
    private static array $checkCapabilities = [];

    private function __construct()
    {
    }

    /**
     * Registriert eine zusätzliche Prüfung für die Systemhinweise im Sidebar-Footer.
     * Die Prüfung liefert `null` oder ein Array aus `AdminNoticeService::makeNotice()`. Sie läuft für alle Konten gemeinsam
     * (Ergebnis 5 Minuten im Cache) und darf deshalb nicht selbst nach Berechtigungen des angemeldeten Kontos entscheiden.
     * Mit `$capability` sehen ihren Hinweis nur Konten mit dieser Berechtigung (seit 4.3.5).
     *
     * @param callable(): ?array $check
     */
    public static function registerCheck(string $name, callable $check, string $capability = ''): void
    {
        self::$registeredChecks[$name] = $check;
        if ($capability !== '') {
            self::$checkCapabilities[$name] = $capability;
        } else {
            unset(self::$checkCapabilities[$name]);
        }
    }

    /**
     * @param 'info'|'warning'|'danger' $severity
     * @param string $capability Berechtigung, ohne die das Konto den Hinweis nicht sieht ('' = alle, die Hinweise sehen)
     * @return array{id:string,severity:string,title:string,text:string,url:string,link_label:string,capability?:string}
     */
    public static function makeNotice(string $id, string $severity, string $title, string $text, string $url, string $linkLabel, string $capability = ''): array
    {
        $notice = [
            'id' => $id,
            'severity' => in_array($severity, ['info', 'warning', 'danger'], true) ? $severity : 'info',
            'title' => $title,
            'text' => $text,
            'url' => $url,
            'link_label' => $linkLabel,
        ];
        if ($capability !== '') {
            $notice['capability'] = $capability;
        }

        return $notice;
    }

    /**
     * Hinweise für ein Konto: Einträge mit Berechtigung nur, wenn `$can` sie bejaht; das Feld `capability` entfällt.
     *
     * @param array{notices:list<array<string, mixed>>,generated_at:int} $payload
     * @param callable(string): bool $can
     * @return array{notices:list<array{id:string,severity:string,title:string,text:string,url:string,link_label:string}>,generated_at:int}
     */
    public static function forViewer(array $payload, callable $can): array
    {
        $visible = [];
        foreach ($payload['notices'] as $notice) {
            if (!is_array($notice)) {
                continue;
            }
            $capability = is_string($notice['capability'] ?? null) ? $notice['capability'] : '';
            if ($capability !== '' && !$can($capability)) {
                continue;
            }
            unset($notice['capability']);
            $visible[] = $notice;
        }
        $payload['notices'] = $visible;

        return $payload;
    }

    /**
     * Hinweise für das angemeldete Konto (`$can` = null: `Auth::hasCapability()`), aus dem gemeinsamen Cache.
     *
     * @param (callable(string): bool)|null $can
     * @return array{notices:list<array{id:string,severity:string,title:string,text:string,url:string,link_label:string}>,generated_at:int}
     */
    public function getNotices(bool $forceRefresh = false, ?callable $can = null): array
    {
        $can ??= static fn (string $capability): bool => \CMS\Auth::instance()->hasCapability($capability);

        return self::forViewer($this->collectNotices($forceRefresh), $can);
    }

    /**
     * Alle Hinweise unabhängig vom Konto (Cache-Inhalt), Einträge mit Berechtigung im Feld `capability`.
     *
     * @return array{notices:list<array<string, mixed>>,generated_at:int}
     */
    private function collectNotices(bool $forceRefresh): array
    {
        $cache = CacheManager::instance();
        if (!$forceRefresh) {
            $cached = $cache->get(self::CACHE_KEY);
            if (is_array($cached) && isset($cached['notices']) && is_array($cached['notices'])) {
                return $cached;
            }
        }

        $notices = [];
        $checkFailed = false;
        foreach ([
            'Cron-Status' => $this->cronNotice(...),
            'Backup-Status' => $this->backupNotice(...),
            'Core-Updates' => $this->coreUpdateNotice(...),
            'Plugin-Updates' => $this->pluginUpdateNotice(...),
        ] + self::$registeredChecks as $checkName => $check) {
            try {
                $notice = $check();
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('admin.ui')->warning('Systemstatus-Prüfung fehlgeschlagen.', [
                    'check' => $checkName,
                    'exception_class' => get_debug_type($e),
                    'exception' => $e->getMessage(),
                ]);
                $checkFailed = true;
                $notice = null;
            }
            if ($notice !== null) {
                if (isset(self::$checkCapabilities[$checkName])) {
                    $notice['capability'] = self::$checkCapabilities[$checkName];
                }
                $notices[] = $notice;
            }
        }
        if ($checkFailed) {
            $notices[] = $this->notice(
                'check_failed',
                'warning',
                'Systemstatus nicht vollständig geprüft',
                'Mindestens eine Systemprüfung ist fehlgeschlagen. Öffnen Sie die Diagnose.',
                '/admin/diagnose',
                'Diagnose öffnen'
            );
        }

        $payload = ['notices' => $notices, 'generated_at' => time()];
        $cache->set(self::CACHE_KEY, $payload, self::CACHE_TTL);

        return $payload;
    }

    public function clearCache(): void
    {
        $cache = CacheManager::instance();
        $cache->delete(self::CACHE_KEY);
        $cache->delete(self::PLUGIN_UPDATES_CACHE_KEY);
    }

    /**
     * @return array{id:string,severity:string,title:string,text:string,url:string,link_label:string}|null
     */
    private function cronNotice(): ?array
    {
        $settings = SettingsService::getInstance();
        if ($settings->getString('cron', 'last_run_status', '') !== 'failed') {
            return null;
        }

        $lastRunAt = (int) $settings->getString('cron', 'last_run_at', '0');
        $task = $settings->getString('cron', 'last_run_task', '');
        $text = $lastRunAt > 0
            ? sprintf('Der Cron-Lauf am %s Uhr%s ist fehlgeschlagen.', date('d.m.Y H:i', $lastRunAt), $task !== '' ? ' (Aufgabe „' . $task . '“)' : '')
            : 'Der letzte Cron-Lauf ist fehlgeschlagen.';
        if (CronRunnerService::lastRootRunAt() >= $lastRunAt && $lastRunAt > 0) {
            $text .= ' Er wurde als root gestartet und abgewiesen. Den Cron in der Crontab des Webserver-Benutzers eintragen.';
        }

        return $this->notice('cron_failed', 'danger', 'Cron-Lauf fehlgeschlagen', $text, '/admin/monitor-cron-status', 'Cron-Status öffnen');
    }

    /**
     * @return array{id:string,severity:string,title:string,text:string,url:string,link_label:string}|null
     */
    private function backupNotice(): ?array
    {
        $overview = BackupService::getInstance()->getBackupOverview();
        $latest = is_array($overview['latest'] ?? null) ? $overview['latest'] : null;
        $timestamp = (int) ($latest['timestamp'] ?? 0);

        if ($timestamp <= 0) {
            return $this->notice('backup_missing', 'warning', 'Kein Backup vorhanden', 'Es wurde noch kein vollständiges Backup gefunden.', '/admin/backups', 'Backups öffnen');
        }

        // 4.4.0: Mit Zeitplan zählt, ob der jüngste Termin erfüllt ist, nicht das Alter.
        $plans = Backup\BackupScheduleService::getInstance()->health();
        if ($plans !== []) {
            return in_array(true, array_column($plans, 'overdue'), true)
                ? $this->notice('backup_outdated', 'warning', 'Geplante Sicherung fehlt', sprintf('Das letzte Backup stammt vom %s Uhr.', date('d.m.Y H:i', $timestamp)), '/admin/backup-settings', 'Zeitplan öffnen')
                : null;
        }

        if ((time() - $timestamp) <= self::BACKUP_MAX_AGE) {
            return null;
        }

        return $this->notice(
            'backup_outdated',
            'warning',
            'Backup älter als 24 Stunden',
            sprintf('Das letzte Backup stammt vom %s Uhr.', date('d.m.Y H:i', $timestamp)),
            '/admin/backups',
            'Backups öffnen'
        );
    }

    /**
     * @return array{id:string,severity:string,title:string,text:string,url:string,link_label:string}|null
     */
    private function coreUpdateNotice(): ?array
    {
        $result = UpdateService::getInstance()->checkCoreUpdates();
        $latest = (string) ($result['latest_version'] ?? '');
        $current = defined('CMS_VERSION') ? (string) CMS_VERSION : Version::CURRENT;
        if ($latest === '' || !version_compare($latest, $current, '>')) {
            return null;
        }

        return $this->notice(
            'core_update',
            'info',
            'Core-Update verfügbar',
            sprintf('365CMS %s ist verfügbar (installiert: %s).', $latest, $current),
            '/admin/updates',
            'Updates öffnen'
        );
    }

    /**
     * @return array{id:string,severity:string,title:string,text:string,url:string,link_label:string}|null
     */
    private function pluginUpdateNotice(): ?array
    {
        $cache = CacheManager::instance();
        $known = $cache->get(self::PLUGIN_UPDATES_CACHE_KEY);
        if (!is_array($known)) {
            $known = [];
            foreach (UpdateService::getInstance()->checkPluginUpdates() as $folder => $update) {
                $known[(string) $folder] = [
                    'name' => (string) ($update['name'] ?? $folder),
                    'new_version' => (string) ($update['new_version'] ?? ''),
                ];
            }
            $cache->set(self::PLUGIN_UPDATES_CACHE_KEY, $known, self::PLUGIN_UPDATES_CACHE_TTL);
        }

        $pending = self::pendingPluginUpdates($known, PluginManager::instance()->getAvailablePlugins());

        if ($pending === []) {
            return null;
        }

        $count = count($pending);
        $names = implode(', ', array_slice($pending, 0, 3)) . ($count > 3 ? ' …' : '');

        return $this->notice(
            'plugin_updates',
            'info',
            $count === 1 ? '1 Plugin-Update verfügbar' : $count . ' Plugin-Updates verfügbar',
            $names,
            '/admin/updates',
            'Updates öffnen'
        );
    }

    /**
     * Noch nicht installierte Plugin-Updates aus dem Update-Cache, ohne erneute Remote-Abfrage.
     * Bereits installierte Updates fallen sofort heraus.
     *
     * @param array<array-key, mixed> $known Cache-Inhalt {Ordner: {name, new_version}}
     * @param array<array-key, mixed> $installed PluginManager::getAvailablePlugins()
     * @return list<string> Plugin-Namen
     */
    public static function pendingPluginUpdates(array $known, array $installed): array
    {
        $pending = [];
        foreach ($known as $folder => $update) {
            if (!is_array($update)) {
                continue;
            }
            $current = (string) ($installed[$folder]['version'] ?? '');
            $newVersion = (string) ($update['new_version'] ?? '');
            if ($current !== '' && $newVersion !== '' && version_compare($newVersion, $current, '>')) {
                $pending[] = (string) ($update['name'] ?? $folder);
            }
        }

        return $pending;
    }

    /**
     * @return array{id:string,severity:string,title:string,text:string,url:string,link_label:string}
     */
    private function notice(string $id, string $severity, string $title, string $text, string $url, string $linkLabel): array
    {
        return [
            'id' => $id,
            'severity' => $severity,
            'title' => $title,
            'text' => $text,
            'url' => $url,
            'link_label' => $linkLabel,
        ];
    }
}
