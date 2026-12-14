<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;
use CMS\Services\BackupService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `backup.stale` (warning): die letzte vollständige Sicherung ist älter als `alerts.backup_max_age_hours` (Standard 26 h).
 * Ohne jede Sicherung meldet der Prüfer nichts (nicht eingerichtet; darauf weist der Admin-Hinweis „Kein Backup“ hin).
 * Eine neue Sicherung entwarnt sofort (`EventSources::backupCreated()`), sonst der nächste Lauf.
 */
final class BackupStaleCheck implements AlertCheck
{
    public const KEY = 'backup.stale';

    /**
     * @param \Closure(): int $latestBackupAt Unix-Zeit der letzten Sicherung, 0 = keine
     * @param \Closure(): int $clock
     */
    public function __construct(
        private readonly \Closure $latestBackupAt,
        private readonly AlertSettings $settings,
        private readonly \Closure $clock,
    ) {
    }

    public static function create(AlertSettings $settings): self
    {
        return new self(
            static fn (): int => (int) (BackupService::getInstance()->getBackupOverview()['latest']['timestamp'] ?? 0),
            $settings,
            static fn (): int => time(),
        );
    }

    public function name(): string
    {
        return 'backup';
    }

    public function run(AlertService $alerts): array
    {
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
                'Die letzte Sicherung stammt vom %s UTC und ist %d Stunden alt (Grenze %d Stunden). Eine Sicherung unter System → Backup oder mit „php cli.php backup:create“ anlegen und den Zeitplan prüfen.',
                gmdate('Y-m-d H:i:s', $latest),
                $ageHours,
                $maxHours
            ),
            ['last_backup_at' => gmdate('Y-m-d H:i:s', $latest), 'age_hours' => $ageHours, 'max_age_hours' => $maxHours]
        ));

        return [self::KEY => self::RAISED];
    }
}
