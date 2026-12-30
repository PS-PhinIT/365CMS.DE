<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;
use CMS\Services\Backup\BackupScheduleService;
use CMS\Services\BackupService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `backup.stale` (warning): die letzte vollständige Sicherung ist älter als `alerts.backup_max_age_hours` (Standard 26 h).
 * Ohne jede Sicherung meldet der Prüfer nichts (nicht eingerichtet; darauf weist der Admin-Hinweis „Kein Backup“ hin).
 * Läuft ein Zeitplan (4.4.0), gilt statt der festen Grenze je Plan `backup.stale:<typ>`: sechs Stunden nach dem Termin liegt
 * keine Sicherung vor, auch wenn noch nie eine lief.
 * Eine neue Sicherung entwarnt sofort (`EventSources::backupCreated()`), sonst der nächste Lauf.
 */
final class BackupStaleCheck implements AlertCheck
{
    public const KEY = 'backup.stale';

    /**
     * @param \Closure(): int $latestBackupAt Unix-Zeit der letzten Sicherung, 0 = keine
     * @param \Closure(): int $clock
     * @param (\Closure(): array<string, array{overdue: bool, due_at: int, latest: int}>)|null $schedule Stand der Zeitpläne, leer = keiner
     */
    public function __construct(
        private readonly \Closure $latestBackupAt,
        private readonly AlertSettings $settings,
        private readonly \Closure $clock,
        private readonly ?\Closure $schedule = null,
    ) {
    }

    public static function create(AlertSettings $settings): self
    {
        return new self(
            static fn (): int => (int) (BackupService::getInstance()->getBackupOverview()['latest']['timestamp'] ?? 0),
            $settings,
            static fn (): int => time(),
            static fn (): array => BackupScheduleService::getInstance()->health(),
        );
    }

    public function name(): string
    {
        return 'backup';
    }

    public function run(AlertService $alerts): array
    {
        $plans = $this->schedule !== null ? ($this->schedule)() : [];
        foreach (array_keys(BackupScheduleService::TYPES) as $type) {
            if (!isset($plans[$type])) {
                $alerts->resolve(self::KEY . ':' . $type, 'Für diese Sicherung läuft kein Zeitplan mehr.');
            }
        }
        if ($plans !== []) {
            $alerts->resolve(self::KEY, 'Die Sicherungen überwacht jetzt der Zeitplan.');

            return $this->runPlans($alerts, $plans);
        }

        $latest = ($this->latestBackupAt)();
        if ($latest <= 0) {
            return [self::KEY => self::SKIPPED];
        }
        $maxHours = $this->settings->backupMaxAgeHours();
        $age = ($this->clock)() - $latest;
        $ageHours = intdiv(max(0, $age), 3600);
        if ($age <= $maxHours * 3600) {
            $alerts->resolve(self::KEY, 'Es gibt wieder eine aktuelle Sicherung.');

            return [self::KEY => self::RESOLVED];
        }

        $alerts->raise(new Alert(
            self::KEY,
            'backup',
            'warning',
            'Letzte Sicherung zu alt',
            sprintf(
                'Die letzte Sicherung stammt vom %s UTC und ist %d Stunden alt (Grenze %d Stunden). Eine Sicherung unter Werkzeuge → Backups oder mit „php cli.php backup:create“ anlegen und den Zeitplan prüfen.',
                gmdate('Y-m-d H:i:s', $latest),
                $ageHours,
                $maxHours
            ),
            ['last_backup_at' => gmdate('Y-m-d H:i:s', $latest), 'age_hours' => $ageHours, 'max_age_hours' => $maxHours]
        ));

        return [self::KEY => self::RAISED];
    }

    /**
     * @param array<string, array{overdue: bool, due_at: int, latest: int}> $plans
     * @return array<string, string>
     */
    private function runPlans(AlertService $alerts, array $plans): array
    {
        $results = [];
        foreach ($plans as $type => $plan) {
            $key = self::KEY . ':' . $type;
            if (!$plan['overdue']) {
                $alerts->resolve($key, 'Die geplante Sicherung liegt wieder vor.');
                $results[$key] = self::RESOLVED;
                continue;
            }
            $label = BackupScheduleService::TYPES[$type] ?? $type;
            $due = gmdate('Y-m-d H:i:s', $plan['due_at']);
            $last = $plan['latest'] > 0 ? gmdate('Y-m-d H:i:s', $plan['latest']) : '';
            $alerts->raise(new Alert(
                $key,
                'backup',
                'warning',
                'Geplante Sicherung fehlt: ' . $label,
                sprintf('Die für %s UTC geplante Sicherung „%s“ liegt nicht vor. ', $due, $label)
                    . ($last !== '' ? 'Die letzte stammt vom ' . $last . ' UTC. ' : 'Bisher gibt es noch keine. ')
                    . 'Den Stand zeigt Einstellungen → Backup-Einstellungen; prüfen, ob der Cron läuft, oder „php cli.php backup:run-due“ ausführen.',
                ['type' => $type, 'due_at' => $due, 'last_backup_at' => $last]
            ));
            $results[$key] = self::RAISED;
        }

        return $results;
    }
}
