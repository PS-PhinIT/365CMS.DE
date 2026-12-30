<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Database;
use CMS\DatabaseUpdateRunner;
use CMS\Ops\OpcacheResetRequest;
use CMS\Ops\Preflight;
use CMS\Ops\RunResult;
use CMS\Services\AdminToolbarService;
use CMS\Services\Backup\OffsiteBackupService;
use CMS\Services\Backup\RestoreJournal;
use CMS\Services\BackupService;
use CMS\Services\Community\Support\CommunityModule;
use CMS\Services\Community\Support\RecountHint;
use CMS\Services\CronRunnerService;
use CMS\Services\MailQueueService;
use CMS\Services\SettingsService;
use CMS\Services\UpdateService;
use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

/** `status`: Zustand der Installation auf einen Blick; Befunde als Warnungen, mit `--exit-on` als Ampel (4.3.0). */
final class StatusCommand extends AbstractCommand
{
    private const CRON_STALE_SECONDS = 7200;
    private const QUEUE_STALE_SECONDS = 3600;

    /** @var list<string> */
    private array $errors = [];
    /** @var list<string> */
    private array $warnings = [];

    public function description(): string
    {
        return 'Zustand: Version, Schema, Wartung, Update-Sperre, Update-Reste, Cron, Warteschlange, Sicherung, Speicher, Community-Zähler';
    }

    public function options(): array
    {
        return self::EXIT_ON;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $this->errors = [];
        $this->warnings = [];
        $data = ['version' => Version::CURRENT];
        $data['schema'] = $this->section(fn (): array => $this->schema());
        $data['maintenance'] = AdminToolbarService::maintenanceActive();
        if ($data['maintenance']) {
            $this->warnings[] = 'Der Wartungsmodus ist an.';
        }
        $data['update_lock'] = Preflight::updateLockUntil() > time();
        $data['restore_interrupted'] = RestoreJournal::read();
        if ($data['restore_interrupted'] !== null) {
            $this->errors[] = RestoreJournal::describe();
        } elseif ($data['update_lock']) {
            $this->errors[] = 'Ein Core-Update läuft.';
        }
        $data['update_leftovers'] = $this->section(fn (): array => $this->updateLeftovers());
        $data['cron'] = $this->section(fn (): array => $this->cron());
        $data['queue'] = $this->section(fn (): array => $this->queue());
        $data['backup'] = $this->section(fn (): array => $this->backup());
        $data['community_recount'] = $this->section(fn (): array => $this->communityRecount());
        $data['disk_free_bytes'] = $this->disk();
        $data['opcache_reset_pending'] = OpcacheResetRequest::pending();
        // Audit 4.3 OPS-06: Ergebnis des letzten Resets im Webserver. Warnung nur bei „abgelehnt“ (OPcache aktiv, Reset
        // verweigert); ohne OPcache gibt es nichts zu leeren. Bei offener neuer Marke zählt deren Ergebnis.
        $last = OpcacheResetRequest::lastResult();
        $data['opcache_reset_last'] = $last === null ? null : [
            'at' => date('Y-m-d H:i:s', $last['at']),
            'ok' => $last['ok'],
            'reason' => $last['reason'],
            'sapi' => $last['sapi'],
        ];
        if ($last !== null && $last['reason'] === 'refused' && !$data['opcache_reset_pending']) {
            $this->warnings[] = 'Der letzte OPcache-Reset im Webserver ist fehlgeschlagen: ' . OpcacheResetRequest::reasonText($last['reason']) . '.';
        }
        $data['level'] = $this->errors !== [] ? 'error' : ($this->warnings !== [] ? 'warning' : 'ok');

        $message = $this->errors === [] && $this->warnings === []
            ? 'Alles in Ordnung.'
            : count($this->errors) . ' Fehler, ' . count($this->warnings) . ' Warnung(en).';
        $result = RunResult::ok($message, $data, array_merge(
            array_map(static fn (string $text): string => 'Fehler: ' . $text, $this->errors),
            $this->warnings
        ));

        return self::trafficLight($result, $input, count($this->warnings), count($this->errors));
    }

    /** @param \Closure(): array<string, mixed> $read */
    private function section(\Closure $read): array
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            $this->warnings[] = 'Nicht lesbar (' . $e::class . ').';

            return [];
        }
    }

    private function schema(): array
    {
        $status = (new DatabaseUpdateRunner(Database::instance()))->getStatus();
        // Audit 4.3 CLI-06: Gleiche Bewertung wie `schema:status` (auch offener Versionsstand, Core-Downgrade bei gleichem
        // Schema); bei `status` ist ein ausstehendes Update aber ein Fehler der Ampel, nicht nur eine Warnung.
        [$message, $warnings, $errors] = SchemaStatusCommand::describe($status);
        if ($errors > 0 || $warnings !== []) {
            $this->errors[] = $message;
        }
        $downgrade = !empty($status['downgrade_detected']);

        return [
            'installed' => (string) $status['installed_schema_version'],
            'target' => (string) $status['target_schema_version'],
            'update_required' => !$downgrade && (!empty($status['schema_update_required']) || !empty($status['version_update_required'])),
            'downgrade' => $downgrade,
        ];
    }

    /**
     * 4.3.5 (Audit 4.2 AP-09.3 INFO-4): Arbeitsverzeichnisse abgebrochener Updates (`365cms_upd_*`), älter als 6 Stunden und
     * ohne Tauschjournal. Ein offenes Tauschjournal meldet die Konsole schon vor jedem Befehl (Exit 75, `update_interrupted`).
     *
     * @return list<array{name: string, kind: string, age_hours: int, has_files: bool}>
     */
    private function updateLeftovers(): array
    {
        $found = array_map(static fn (array $item): array => [
            'name' => basename(dirname($item['path'])) . '/' . basename($item['path']),
            'kind' => $item['kind'],
            'age_hours' => intdiv($item['age'], 3600),
            'has_files' => $item['has_files'],
        ], UpdateService::findUpdateWorkdirs());
        if ($found !== []) {
            $names = array_column($found, 'name');
            $this->warnings[] = count($found) . ' Arbeitsverzeichnis(se) abgebrochener Updates: ' . implode(', ', array_slice($names, 0, 5))
                . (count($names) > 5 ? ' …' : '') . '. Das nächste Update räumt Staging-Reste auf; Rollback-Verzeichnisse mit Inhalt prüfen und danach löschen.';
        }

        return $found;
    }

    private function cron(): array
    {
        $settings = SettingsService::getInstance();
        $lastRunAt = (int) $settings->getString('cron', 'last_run_at', '0');
        $status = $settings->getString('cron', 'last_run_status', '');
        $hourly = strtotime($settings->getString('cron', 'hourly_last_run', '')) ?: 0;
        if ($status === 'failed') {
            $this->warnings[] = 'Der letzte Cron-Lauf ist fehlgeschlagen (' . $settings->getString('cron', 'last_run_task', '') . ').';
        }
        if ($hourly === 0 || time() - $hourly > self::CRON_STALE_SECONDS) {
            $this->warnings[] = 'Der stündliche Cron-Lauf ist seit über zwei Stunden nicht gelaufen.';
        }
        // Audit 4.3.6 UPD-04: Lauf als root (Sperre seit 4.4.0, Ausnahme CMS_CRON_ALLOW_ROOT).
        $rootRunAt = CronRunnerService::lastRootRunAt();
        if ($rootRunAt > 0) {
            $this->warnings[] = 'Der Cron wurde als root gestartet (' . date('Y-m-d H:i', $rootRunAt) . '); in der Crontab des Webserver-Benutzers eintragen. Seit 4.4.0 weist cron.php den Aufruf als root ab, es laufen dann keine Aufgaben (Ausnahme: CMS_CRON_ALLOW_ROOT).';
        }

        return [
            'last_run_at' => $lastRunAt > 0 ? date('Y-m-d H:i:s', $lastRunAt) : '',
            'last_run_status' => $status,
            'hourly_last_run' => $hourly > 0 ? date('Y-m-d H:i:s', $hourly) : '',
            'last_root_run_at' => $rootRunAt > 0 ? date('Y-m-d H:i:s', $rootRunAt) : '',
        ];
    }

    private function queue(): array
    {
        $queue = MailQueueService::getInstance();
        $stats = $queue->getStats();
        $health = $queue->getHealth();
        $oldest = $health['oldest_pending_at'] !== null ? (strtotime($health['oldest_pending_at']) ?: 0) : 0;
        if ($oldest > 0 && time() - $oldest > self::QUEUE_STALE_SECONDS) {
            $this->warnings[] = 'Der älteste offene Eintrag der Mail-Warteschlange wartet seit über einer Stunde.';
        }
        if ($health['poisoned'] > 0) {
            $this->warnings[] = $health['poisoned'] . ' Mail(s) wegen wiederholt abgebrochenem Versand endgültig fehlgeschlagen.';
        }

        return $stats + $health;
    }

    private function backup(): array
    {
        $overview = BackupService::getInstance()->getBackupOverview();
        $latest = $overview['latest'];
        $plans = \CMS\Services\Backup\BackupScheduleService::getInstance()->health();
        if ($latest === null) {
            $this->warnings[] = 'Es gibt keine vollständige Sicherung.';
        } elseif ($plans !== []) {
            if (in_array(true, array_column($plans, 'overdue'), true)) {
                $this->warnings[] = 'Eine geplante Sicherung fehlt.';
            }
        } elseif (time() - $latest['timestamp'] > Preflight::BACKUP_MAX_AGE_SECONDS) {
            $this->warnings[] = 'Die letzte Sicherung ist älter als 24 Stunden.';
        }
        $offsite = array_count_values(array_column(OffsiteBackupService::getInstance()->statusMap(), 'status'));
        if (($offsite['failed'] ?? 0) > 0) {
            $this->warnings[] = $offsite['failed'] . ' Offsite-Kopie(n) fehlgeschlagen.';
        }

        return [
            'count' => $overview['count'],
            'latest' => $latest['name'] ?? '',
            'latest_at' => $latest !== null ? date('Y-m-d H:i:s', $latest['timestamp']) : '',
            'offsite' => $offsite,
        ];
    }

    /** Audit 4.3 F7-8: Hinweis „Community-Zähler neu berechnen“ (nur mit eingeschaltetem Modul). */
    private function communityRecount(): array
    {
        $db = Database::instance();
        $hint = CommunityModule::isEnabled() && RecountHint::pending($db);
        if ($hint) {
            $this->warnings[] = RecountHint::TEXT;
        }

        return ['hint' => $hint, 'last_run' => RecountHint::lastRun($db) ?? ''];
    }

    private function disk(): ?int
    {
        $free = @disk_free_space(ABSPATH);
        if (!is_float($free) && !is_int($free)) {
            return null;
        }
        if ($free < Preflight::MIN_FREE_BYTES) {
            $this->errors[] = 'Weniger als 1 GB freier Speicher.';
        } elseif ($free < Preflight::WARN_FREE_BYTES) {
            $this->warnings[] = 'Weniger als 2 GB freier Speicher.';
        }

        return (int) $free;
    }
}
