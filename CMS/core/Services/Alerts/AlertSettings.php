<?php
declare(strict_types=1);

namespace CMS\Services\Alerts;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Einstellungen der Alarmierung (4.3.0, W3.1), gelesen aus `settings` mit einer Abfrage je Instanz.
 *
 * | Schlüssel | Standard | Grenzen |
 * |---|---|---|
 * | `alerts.cooldown_minutes.<schwere>` | 30 / 60 / 240 / 1440 | 5 bis 10 080 |
 * | `alerts.mail_min_severity`, `alerts.webhook_min_severity` | `warning` | eine der Schweren |
 * | `alerts.max_mails_per_hour` | 20 | 1 bis 500; ein Viertel davon (abgerundet) nur für `critical` (Audit 4.3 ALERT-06) |
 * | `alerts.send_resolved` | `1` | `0`/`1` |
 * | `security_alert_cooldown_minutes` | 180 | 15 bis 10 080; Cooldown der Schlüssel `security.*` (wie 4.2) |
 * | `alerts.backup_max_age_hours` | 26 | 1 bis 720; Schwelle `backup.stale` (W3.4) |
 * | `alerts.mail_queue_max_age_minutes` | 30 | 5 bis 1440; Schwelle `mail.queue_stale` (W3.4) |
 * | `alerts.lock_overdue_percent` | 200 | 100 bis 1000, 0 = aus; Schwelle `ops.lock_overdue:<name>` in Prozent der vorgesehenen Laufzeit einer Sperre (Audit 4.3 OPS-07, 4.3.3) |
 * | `capabilities_v28` | – | Zeitpunkt des Schritts von Schema v28 (UTC); 24 h danach endet die Schonfrist der Prüfer |
 *
 * Fehlt die Tabelle oder ist ein Wert ungültig, gilt der Standard.
 */
final class AlertSettings
{
    public const COOLDOWN_DEFAULTS = ['critical' => 30, 'error' => 60, 'warning' => 240, 'info' => 1440];
    public const DEFAULT_MIN_SEVERITY = 'warning';
    public const DEFAULT_MAX_MAILS_PER_HOUR = 20;
    /** Audit 4.3 ALERT-06: ein Viertel des Mail-Budgets (abgerundet) bleibt neuen `critical`-Alarmen vorbehalten. */
    public const CRITICAL_MAIL_RESERVE_DIVISOR = 4;
    public const SECURITY_COOLDOWN_DEFAULT = 180;
    public const BACKUP_MAX_AGE_HOURS_DEFAULT = 26;
    public const MAIL_QUEUE_MAX_AGE_MINUTES_DEFAULT = 30;
    public const LOCK_OVERDUE_PERCENT_DEFAULT = 200;
    /** Schonfrist nach dem Upgrade auf v28: Prüfer melden nur als Admin-Hinweis (Fehlalarme nach dem Update). */
    public const QUIET_SECONDS_AFTER_UPGRADE = 86400;

    /** Weitere Einstellungen außerhalb von `alerts.*`, die die Alarmierung liest. */
    private const EXTRA_OPTIONS = [
        'security_alert_cooldown_minutes',
        'monitor_alert_email',
        'monitor_email_notifications_enabled',
        'security_email_notifications_enabled',
        AlertSchema::MARKER,
    ];

    /** @var array<string, string>|null */
    /** Einstellungen der Seite *Website-Zustand → Alarme* mit Grenzen (Minimum, Maximum) bzw. erlaubten Werten. */
    public const FORM_LIMITS = [
        'alerts.cooldown_minutes.critical' => [5, 10080],
        'alerts.cooldown_minutes.error' => [5, 10080],
        'alerts.cooldown_minutes.warning' => [5, 10080],
        'alerts.cooldown_minutes.info' => [5, 10080],
        'alerts.max_mails_per_hour' => [1, 500],
        'alerts.backup_max_age_hours' => [1, 720],
        'alerts.mail_queue_max_age_minutes' => [5, 1440],
    ];

    private ?array $values = null;

    /** @param array<string, string>|null $values feste Werte (Tests); null = aus `settings` lesen */
    public function __construct(private readonly ?Database $db = null, ?array $values = null)
    {
        $this->values = $values;
    }

    public function raw(string $option, string $default = ''): string
    {
        return $this->all()[$option] ?? $default;
    }

    /** Cooldown einer Schwere in Minuten; Schlüssel `security.*` nutzen `security_alert_cooldown_minutes`. */
    public function cooldownMinutes(string $severity, string $key = ''): int
    {
        if (str_starts_with($key, 'security.')) {
            return self::clampInt($this->raw('security_alert_cooldown_minutes'), self::SECURITY_COOLDOWN_DEFAULT, 15, 10080);
        }
        $default = self::COOLDOWN_DEFAULTS[$severity] ?? self::COOLDOWN_DEFAULTS['warning'];

        return self::clampInt($this->raw('alerts.cooldown_minutes.' . $severity), $default, 5, 10080);
    }

    /** Mindestschwere eines Kanals (`mail`, `webhook`). */
    public function minSeverity(string $channel): string
    {
        $value = strtolower(trim($this->raw('alerts.' . $channel . '_min_severity')));

        return in_array($value, AlertService::SEVERITIES, true) ? $value : self::DEFAULT_MIN_SEVERITY;
    }

    public function maxMailsPerHour(): int
    {
        return self::clampInt($this->raw('alerts.max_mails_per_hour'), self::DEFAULT_MAX_MAILS_PER_HOUR, 1, 500);
    }

    /**
     * Teil des Mail-Budgets, den nur `critical`-Alarme nutzen (Audit 4.3 ALERT-06): ein Viertel, abgerundet (20 → 5);
     * unter 4 Mails je Stunde keiner.
     */
    public function criticalMailReserve(): int
    {
        return intdiv($this->maxMailsPerHour(), self::CRITICAL_MAIL_RESERVE_DIVISOR);
    }

    public function sendResolved(): bool
    {
        return trim($this->raw('alerts.send_resolved', '1')) !== '0';
    }

    public function backupMaxAgeHours(): int
    {
        return self::clampInt($this->raw('alerts.backup_max_age_hours'), self::BACKUP_MAX_AGE_HOURS_DEFAULT, 1, 720);
    }

    public function mailQueueMaxAgeMinutes(): int
    {
        return self::clampInt($this->raw('alerts.mail_queue_max_age_minutes'), self::MAIL_QUEUE_MAX_AGE_MINUTES_DEFAULT, 5, 1440);
    }

    /** Audit 4.3 OPS-07: Schwelle für `ops.lock_overdue:<name>` in Prozent der Laufzeit einer Sperre; 0 = Prüfung aus. */
    public function lockOverduePercent(): int
    {
        return self::normalizeLockOverduePercent($this->raw('alerts.lock_overdue_percent'));
    }

    /** Leer oder ungültig → 200, 0 bleibt 0 (aus), sonst 100 bis 1000. */
    private static function normalizeLockOverduePercent(string $value): int
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^\d{1,7}$/', $value) !== 1) {
            return self::LOCK_OVERDUE_PERCENT_DEFAULT;
        }
        $percent = (int) $value;

        return $percent === 0 ? 0 : max(100, min(1000, $percent));
    }

    /** Ende der Schonfrist (Unix-Zeit): Schritt `capabilities_v28` plus 24 h; null ohne gültigen Zeitpunkt. */
    public function quietUntil(): ?int
    {
        $marker = trim($this->raw(AlertSchema::MARKER));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $marker) !== 1) {
            return null;
        }
        $at = strtotime($marker . ' UTC');

        return $at === false ? null : $at + self::QUIET_SECONDS_AFTER_UPGRADE;
    }

    /**
     * Wirksame Werte für das Formular (Option → Wert).
     *
     * @return array<string, string>
     */
    public function formValues(): array
    {
        return [
            'alerts.mail_min_severity' => $this->minSeverity('mail'),
            'alerts.webhook_min_severity' => $this->minSeverity('webhook'),
            'alerts.cooldown_minutes.critical' => (string) $this->cooldownMinutes('critical'),
            'alerts.cooldown_minutes.error' => (string) $this->cooldownMinutes('error'),
            'alerts.cooldown_minutes.warning' => (string) $this->cooldownMinutes('warning'),
            'alerts.cooldown_minutes.info' => (string) $this->cooldownMinutes('info'),
            'alerts.max_mails_per_hour' => (string) $this->maxMailsPerHour(),
            'alerts.send_resolved' => $this->sendResolved() ? '1' : '0',
            'alerts.backup_max_age_hours' => (string) $this->backupMaxAgeHours(),
            'alerts.mail_queue_max_age_minutes' => (string) $this->mailQueueMaxAgeMinutes(),
            'alerts.lock_overdue_percent' => (string) $this->lockOverduePercent(),
        ];
    }

    /**
     * Formulareingaben → zu speichernde Werte; Zahlen werden in ihre Grenzen gesetzt, fehlende auf den Standard.
     * Feldnamen mit `_` statt `.` (PHP wandelt Punkte in POST-Namen um).
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public static function sanitize(array $input): array
    {
        $defaults = (new self(null, []))->formValues();
        $field = static fn (string $option): mixed => $input[str_replace('.', '_', $option)] ?? null;
        $values = [];
        foreach (['alerts.mail_min_severity', 'alerts.webhook_min_severity'] as $option) {
            $value = $field($option);
            $values[$option] = is_string($value) && in_array($value, AlertService::SEVERITIES, true) ? $value : self::DEFAULT_MIN_SEVERITY;
        }
        foreach (self::FORM_LIMITS as $option => [$min, $max]) {
            $value = $field($option);
            $values[$option] = (string) self::clampInt(is_scalar($value) ? (string) $value : '', (int) $defaults[$option], $min, $max);
        }
        $values['alerts.send_resolved'] = !empty($field('alerts.send_resolved')) ? '1' : '0';
        // Audit 4.3 OPS-07: nicht über FORM_LIMITS, weil 0 (aus) unter dem Minimum 100 liegt.
        $percent = $field('alerts.lock_overdue_percent');
        $values['alerts.lock_overdue_percent'] = (string) self::normalizeLockOverduePercent(is_scalar($percent) ? (string) $percent : '');
        ksort($values);

        return $values;
    }

    /** Plugin-Alarmtyp eingeschaltet (`alerts.plugin.<slug>.<typ>.enabled`, Standard an). */
    public function pluginEnabled(string $baseKey): bool
    {
        return trim($this->raw(AlertTypes::optionPrefix($baseKey) . 'enabled', '1')) !== '0';
    }

    /** Eingestellte Schwere eines Plugin-Alarmtyps oder dessen Standard. */
    public function pluginSeverity(string $baseKey, string $default): string
    {
        $value = strtolower(trim($this->raw(AlertTypes::optionPrefix($baseKey) . 'severity')));

        return in_array($value, AlertService::SEVERITIES, true) ? $value : $default;
    }

    /** Eingestellte Schwelle eines Plugin-Alarmtyps in ihren Grenzen oder deren Standard. */
    public function pluginThreshold(string $baseKey, string $name, int $default, int $min, int $max): int
    {
        $raw = trim($this->raw(AlertTypes::optionPrefix($baseKey) . 'threshold.' . $name));
        if ($raw === '' || preg_match('/^\d{1,8}\z/', $raw) !== 1) {
            return $default;
        }

        return max($min, min($max, (int) $raw));
    }

    /**
     * Eingabe für `monitor_alert_email` → Adressen mit „, “ getrennt, oder null bei mehr als
     * {@see Channels\MailChannel::MAX_RECIPIENTS} oder einer ungültigen Adresse. Leer bleibt leer.
     */
    public static function normalizeRecipients(string $input): ?string
    {
        $addresses = preg_split('/[\s,;]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($addresses) > Channels\MailChannel::MAX_RECIPIENTS) {
            return null;
        }
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                return null;
            }
        }

        return implode(', ', $addresses);
    }

    /**
     * Speichert Werte aus {@see sanitize()}; true bei Erfolg.
     *
     * @param array<string, string> $values
     */
    public function save(array $values): bool
    {
        if ($this->db === null) {
            return false;
        }
        try {
            foreach ($values as $option => $value) {
                $this->db->execute(
                    "INSERT INTO {$this->db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 0)
                     ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                    [$option, $value]
                );
            }
        } catch (\Throwable) {
            return false;
        }
        $this->values = null;

        return true;
    }

    /** @return array<string, string> */
    private function all(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }
        $this->values = [];
        if ($this->db === null) {
            return $this->values;
        }
        try {
            $placeholders = implode(', ', array_fill(0, count(self::EXTRA_OPTIONS), '?'));
            $rows = $this->db->get_results(
                "SELECT option_name, option_value FROM {$this->db->getPrefix()}settings
                 WHERE option_name LIKE 'alerts.%' OR option_name IN ({$placeholders})",
                self::EXTRA_OPTIONS
            );
            foreach ($rows as $row) {
                $this->values[(string) $row->option_name] = (string) ($row->option_value ?? '');
            }
        } catch (\Throwable) {
            // Tabelle fehlt oder ist nicht lesbar: Standardwerte.
        }

        return $this->values;
    }

    private static function clampInt(string $value, int $default, int $min, int $max): int
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^\d{1,7}$/', $value) !== 1) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }
}
