<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Database;
use CMS\Logger;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Führt die Prüfer aus (4.3.0, W3.4): stündlich im Cron (`cms_cron_hourly`, Priorität 55, vor der Zusammenfassung
 * unterdrückter Wiederholungen) und über `cli.php alerts:check`. Ein scheiternder Prüfer stoppt die übrigen nicht
 * (Log-Kanal `alerts`). Ohne `alert_state` (Datenbank-Update auf v28 steht aus) läuft nichts.
 */
final class AlertChecks
{
    /** @param list<AlertCheck> $checks */
    public function __construct(private readonly AlertService $alerts, private readonly array $checks)
    {
    }

    public static function create(): self
    {
        $db = Database::instance();

        return new self(AlertService::instance(), self::defaultChecks($db, new AlertSettings($db)));
    }

    /** @return list<AlertCheck> */
    public static function defaultChecks(Database $db, AlertSettings $settings): array
    {
        return [
            CronStaleCheck::create(),
            BackupStaleCheck::create($settings),
            MailQueueCheck::create($db, $settings),
            DiskSpaceCheck::create(),
            SchemaPendingCheck::create($db),
            // Audit 4.3 OPS-07 (4.3.3): überfällige Sperren (ops.lock_overdue:<name>).
            LockOverdueCheck::create($settings),
            // Freigabestufen, die zu lange warten (4.5.1).
            ApprovalOverdueCheck::create($db),
            // Merker der Bereichsregeln und Zugriffsregeln (4.6.1).
            RuleFlagCheck::create($db),
            // Testphasen und Nachricht über neu freie Inhalte (4.6.2).
            MembershipRunCheck::create(),
        ];
    }

    /** @return array<string, string>|null Schlüssel bzw. Prüfer => Ergebnis; null, wenn `alert_state` fehlt */
    public function run(): ?array
    {
        if (!$this->alerts->available()) {
            return null;
        }
        $results = [];
        foreach ($this->checks as $check) {
            try {
                $results += $check->run($this->alerts);
            } catch (\Throwable $e) {
                $results[$check->name()] = AlertCheck::FAILED;
                try {
                    Logger::instance()->withChannel('alerts')->warning('Alarm-Prüfer {check} ist gescheitert ({exception}).', [
                        'check' => $check->name(),
                        'exception' => $e::class,
                    ]);
                } catch (\Throwable) {
                    // Protokollierung darf die übrigen Prüfer nicht aufhalten.
                }
            }
        }

        return $results;
    }
}
