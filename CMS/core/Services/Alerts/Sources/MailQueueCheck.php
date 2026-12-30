<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Database;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Mail-Warteschlange (Quelle `mail_queue`; die Mails dieser Alarme gehen nur direkt, nie über die Warteschlange):
 *
 * - `mail.queue_stale` (error): offene Einträge, die seit mehr als `alerts.mail_queue_max_age_minutes` (Standard 30)
 *   fällig sind (`available_at`, ohne Wert `created_at`).
 * - `mail.queue_poisoned` (warning): Einträge, die `MailQueueService::releaseStaleProcessingJobs()` in den letzten
 *   7 Tagen endgültig aufgegeben hat (`error_category = 'stale_lock'`); entwarnt, sobald keine mehr im Fenster liegen.
 *
 * Zeiten vergleicht die Datenbank (`NOW()` in der Sitzungszeitzone, wie die Warteschlange sie schreibt).
 */
final class MailQueueCheck implements AlertCheck
{
    public const STALE_KEY = 'mail.queue_stale';
    public const POISONED_KEY = 'mail.queue_poisoned';
    public const POISONED_WINDOW_DAYS = 7;

    public function __construct(private readonly Database $db, private readonly AlertSettings $settings)
    {
    }

    public static function create(Database $db, AlertSettings $settings): self
    {
        return new self($db, $settings);
    }

    public function name(): string
    {
        return 'mail_queue';
    }

    public function run(AlertService $alerts): array
    {
        $table = $this->db->getPrefix() . 'mail_queue';
        if (!$this->db->tableExists($table)) {
            return [self::STALE_KEY => self::SKIPPED, self::POISONED_KEY => self::SKIPPED];
        }

        return $this->stale($alerts, $table) + $this->poisoned($alerts, $table);
    }

    /** @return array<string, string> */
    private function stale(AlertService $alerts, string $table): array
    {
        $maxMinutes = $this->settings->mailQueueMaxAgeMinutes();
        $row = $this->db->get_row(
            "SELECT COUNT(*) AS due, TIMESTAMPDIFF(MINUTE, MIN(COALESCE(available_at, created_at)), NOW()) AS age_minutes
             FROM {$table}
             WHERE status = 'pending' AND COALESCE(available_at, created_at) <= NOW() - INTERVAL ? MINUTE",
            [$maxMinutes]
        );
        // 4.4.4: Lehnt der Mail-Server Zugangsdaten, Absender oder Server ab, wird jede Mail neu terminiert und wäre nie überfällig.
        $rejected = (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$table}
             WHERE status = 'pending' AND error_category = 'configuration' AND created_at <= NOW() - INTERVAL ? MINUTE",
            [$maxMinutes]
        );
        if ($rejected > 0) {
            $alerts->raise(new Alert(
                self::STALE_KEY,
                'mail_queue',
                'error',
                'Mail-Server lehnt Zugangsdaten oder Absender ab',
                sprintf(
                    '%d Mails warten, weil der Mail-Server die Anmeldung, die Absenderadresse oder diesen Server ablehnt. Bitte Zugangsdaten und Absender unter Einstellungen → E-Mail & OAuth2 prüfen, ebenso eine mögliche Sperrliste; danach gehen die Mails von selbst hinaus. Bei abgelehntem Absender gelten sie nach drei Tagen als fehlgeschlagen.',
                    $rejected
                ),
                ['rejected' => $rejected, 'threshold_minutes' => $maxMinutes]
            ));

            return [self::STALE_KEY => self::RAISED];
        }
        $due = (int) ($row->due ?? 0);
        if ($due === 0) {
            $alerts->resolve(self::STALE_KEY, 'Die Mail-Warteschlange wird wieder abgearbeitet.');

            return [self::STALE_KEY => self::RESOLVED];
        }
        $age = (int) ($row->age_minutes ?? 0);
        $alerts->raise(new Alert(
            self::STALE_KEY,
            'mail_queue',
            'error',
            'Mail-Warteschlange hängt',
            sprintf(
                '%d Mails warten seit mehr als %d Minuten auf den Versand (die älteste seit %d Minuten). Läuft der Cron für die Warteschlange? Stand unter Einstellungen → E-Mail & OAuth2 → Warteschlange oder mit „php cli.php queue:status“.',
                $due,
                $maxMinutes,
                $age
            ),
            ['due' => $due, 'age_minutes' => $age, 'threshold_minutes' => $maxMinutes]
        ));

        return [self::STALE_KEY => self::RAISED];
    }

    /** @return array<string, string> */
    private function poisoned(AlertService $alerts, string $table): array
    {
        $count = (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$table}
             WHERE status = 'failed' AND error_category = 'stale_lock' AND updated_at >= NOW() - INTERVAL ? DAY",
            [self::POISONED_WINDOW_DAYS]
        );
        if ($count === 0) {
            $alerts->resolve(self::POISONED_KEY, 'Keine aufgegebenen Mails mehr in den letzten ' . self::POISONED_WINDOW_DAYS . ' Tagen.');

            return [self::POISONED_KEY => self::RESOLVED];
        }
        $alerts->raise(new Alert(
            self::POISONED_KEY,
            'mail_queue',
            'warning',
            'Mails endgültig aufgegeben',
            sprintf(
                '%d Mails wurden in den letzten %d Tagen endgültig aufgegeben, weil ihr Versand den Worker mehrfach abgebrochen hat (etwa Speicher- oder Zeitlimit bei großen Anhängen). Die Einträge unter Einstellungen → E-Mail & OAuth2 → Warteschlange prüfen und löschen oder neu einreihen.',
                $count,
                self::POISONED_WINDOW_DAYS
            ),
            ['count' => $count, 'window_days' => self::POISONED_WINDOW_DAYS]
        ));

        return [self::POISONED_KEY => self::RAISED];
    }
}
