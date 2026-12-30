<?php
declare(strict_types=1);

namespace CMS\Services\Alerts;

use CMS\Auth;
use CMS\AuditLogger;
use CMS\Database;
use CMS\Services\Alerts\Channels\MailChannel;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Logik der Seite *Website-Zustand → Alarme* (`/admin/monitor-email-alerts`, seit 4.3.0): Übersicht der offenen und
 * unbestätigten Alarme, Alarm-Einstellungen, Plugin-Alarmtypen (W3.7), Bestätigen, Entwarnen (seit 4.3.3) und Testalarm.
 * Ändern, Bestätigen, Entwarnen und Testalarm verlangen `manage_alerts`; das Ansehen regelt die Seite.
 */
final class AlertAdmin
{
    public const CAPABILITY = 'manage_alerts';
    public const LIST_LIMIT = 100;
    public const SEVERITY_LABELS = ['info' => 'Hinweis', 'warning' => 'Warnung', 'error' => 'Fehler', 'critical' => 'Kritisch'];

    /**
     * @param \Closure(): bool $canManage
     * @param \Closure(): ?int $userId
     * @param (\Closure(string, string, array<string, mixed>, string): void)|null $audit Aktion, Text, Metadaten, Schwere
     */
    public function __construct(
        private readonly AlertService $alerts,
        private readonly AlertSettings $settings,
        private readonly \Closure $canManage,
        private readonly \Closure $userId,
        private readonly \Closure $clock,
        private readonly ?\Closure $audit = null,
    ) {
    }

    public static function create(): self
    {
        $db = Database::instance();

        return new self(
            AlertService::instance(),
            new AlertSettings($db),
            static fn (): bool => Auth::instance()->hasCapability(self::CAPABILITY),
            static function (): ?int {
                $user = Auth::getCurrentUser();
                $id = is_object($user) ? (int) ($user->id ?? 0) : 0;

                return $id > 0 ? $id : null;
            },
            static fn (): int => time(),
        );
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $available = $this->alerts->available();
        $quietUntil = $this->settings->quietUntil();

        return [
            'available' => $available,
            'can_manage' => ($this->canManage)(),
            'alerts' => $available ? $this->alerts->pendingAlerts(self::LIST_LIMIT) : [],
            'settings' => $this->settings->formValues(),
            'quiet_until' => $quietUntil !== null && ($this->clock)() < $quietUntil ? gmdate('Y-m-d H:i', $quietUntil) . ' UTC' : null,
            'recipients' => count(MailChannel::recipients($this->settings)),
            'severity_labels' => self::SEVERITY_LABELS,
            'plugin_types' => $this->pluginTypes(),
        ];
    }

    /**
     * Angemeldete Alarmtypen der Plugins (W3.7) nach Slug, je Typ mit den eingestellten Werten.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function pluginTypes(): array
    {
        $groups = [];
        foreach ($this->alerts->types()->all() as $key => $type) {
            $thresholds = [];
            foreach ($type['thresholds'] as $name => $threshold) {
                $thresholds[$name] = $threshold + ['value' => $this->settings->pluginThreshold($key, $name, $threshold['default'], $threshold['min'], $threshold['max'])];
            }
            $groups[$type['slug']][] = [
                'key' => $key,
                'label' => $type['label'],
                'description' => $type['description'],
                'default_severity' => $type['severity'],
                'enabled' => $this->settings->pluginEnabled($key),
                'severity' => $this->settings->pluginSeverity($key, $type['severity']),
                'thresholds' => $thresholds,
            ];
        }

        return $groups;
    }

    /**
     * Speichert Ein/Aus, Schwere und Schwellen der Plugin-Alarmtypen (W3.7).
     *
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string}
     */
    public function savePluginTypes(array $post): array
    {
        if (!($this->canManage)()) {
            return self::denied();
        }
        $values = $this->alerts->types()->sanitize($post);
        if ($values === []) {
            return ['success' => false, 'error' => 'Kein Plugin meldet Alarmtypen an.'];
        }
        if (!$this->settings->save($values)) {
            return ['success' => false, 'error' => 'Plugin-Alarmtypen konnten nicht gespeichert werden. Bitte Logs prüfen.'];
        }
        $this->audit('alerts.plugin_types_saved', 'Plugin-Alarmtypen gespeichert', $values, 'warning');

        return ['success' => true, 'message' => 'Plugin-Alarmtypen gespeichert.'];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string}
     */
    public function saveSettings(array $post): array
    {
        if (!($this->canManage)()) {
            return self::denied();
        }
        // Geleerte Zahlen behalten den bisherigen Wert statt des Standards (4.4.6).
        $rejected = new \CMS\Http\RejectedInput();
        $previous = [];
        foreach ($this->settings->formValues() as $option => $value) {
            $previous[str_replace('.', '_', $option)] = $value;
        }
        $values = AlertSettings::sanitize($rejected->numbers($post, $previous, [
            'alerts_cooldown_minutes_critical' => 'Cooldown („Kritisch“)',
            'alerts_cooldown_minutes_error' => 'Cooldown („Fehler“)',
            'alerts_cooldown_minutes_warning' => 'Cooldown („Warnung“)',
            'alerts_cooldown_minutes_info' => 'Cooldown („Hinweis“)',
            'alerts_max_mails_per_hour' => 'Höchstens Mails je Stunde',
            'alerts_backup_max_age_hours' => 'Sicherung höchstens alt (Std.)',
            'alerts_mail_queue_max_age_minutes' => 'Mail wartet höchstens (Min.)',
            'alerts_lock_overdue_percent' => 'Sperre überfällig ab',
        ]));
        if (!$this->settings->save($values)) {
            return ['success' => false, 'error' => 'Alarm-Einstellungen konnten nicht gespeichert werden. Bitte Logs prüfen.'];
        }
        $this->audit('alerts.settings_saved', 'Alarm-Einstellungen gespeichert', $values, 'warning');

        $message = 'Alarm-Einstellungen gespeichert.';

        return $rejected->isEmpty() ? ['success' => true, 'message' => $message] : $rejected->result($message);
    }

    /**
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string}
     */
    public function acknowledge(array $post): array
    {
        if (!($this->canManage)()) {
            return self::denied();
        }
        $key = is_string($post['alert_key'] ?? null) ? $post['alert_key'] : '';
        if (!AlertService::validKey($key)) {
            return ['success' => false, 'error' => 'Unbekannter Alarm.'];
        }
        if (!$this->alerts->acknowledge($key, ($this->userId)())) {
            return ['success' => false, 'error' => 'Der Alarm ist schon bestätigt oder nicht mehr offen.'];
        }

        return ['success' => true, 'message' => 'Alarm bestätigt: ' . $key . '.'];
    }

    /**
     * Audit 4.3 ALERT-05: entwarnt einen offenen Alarm von Hand und bestätigt ihn zugleich (Schaltfläche „Entwarnen“).
     *
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string}
     */
    public function resolve(array $post): array
    {
        if (!($this->canManage)()) {
            return self::denied();
        }
        $key = is_string($post['alert_key'] ?? null) ? $post['alert_key'] : '';
        if (!AlertService::validKey($key)) {
            return ['success' => false, 'error' => 'Unbekannter Alarm.'];
        }
        if (!$this->alerts->resolveManually($key, ($this->userId)(), 'admin')) {
            return ['success' => false, 'error' => 'Der Alarm ist nicht mehr offen (schon entwarnt oder unbekannt).'];
        }

        return ['success' => true, 'message' => 'Alarm entwarnt und bestätigt: ' . $key . '. Besteht der Zustand weiter, meldet die Quelle ihn erneut.'];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string}
     */
    public function sendTest(array $post): array
    {
        if (!($this->canManage)()) {
            return self::denied();
        }
        $severity = is_string($post['test_severity'] ?? null) ? $post['test_severity'] : '';
        if (!in_array($severity, AlertService::SEVERITIES, true)) {
            return ['success' => false, 'error' => 'Bitte eine Schwere für den Testalarm wählen.'];
        }
        if (!$this->alerts->available()) {
            return ['success' => false, 'error' => 'Alarme sind erst nach dem Datenbank-Update auf v28 verfügbar.'];
        }
        $outcome = $this->alerts->sendTest($severity, 'admin');
        if ($outcome !== AlertOutcome::Delivered) {
            return ['success' => false, 'error' => 'Der Testalarm wurde nicht zugestellt. Bitte den Log-Kanal „alerts“ prüfen.'];
        }

        return [
            'success' => true,
            'message' => sprintf('Testalarm (%s) ausgelöst und entwarnt. Zugestellt über: %s.', self::SEVERITY_LABELS[$severity], $this->channelsOfTest()),
        ];
    }

    private function channelsOfTest(): string
    {
        $channels = array_filter(explode(',', (string) ($this->alerts->state(AlertService::TEST_KEY)['last_channels'] ?? '')));

        return $channels !== [] ? implode(', ', $channels) : 'keinen Kanal';
    }

    /** @param array<string, mixed> $metadata */
    private function audit(string $action, string $description, array $metadata, string $severity): void
    {
        try {
            if ($this->audit !== null) {
                ($this->audit)($action, $description, $metadata, $severity);

                return;
            }
            AuditLogger::instance()->log(AuditLogger::CAT_SYSTEM, $action, $description, 'alert', null, $metadata, $severity);
        } catch (\Throwable) {
            // Audit darf die Aktion nicht scheitern lassen.
        }
    }

    /** @return array{success: false, error: string} */
    private static function denied(): array
    {
        return ['success' => false, 'error' => 'Für Alarme fehlt das Recht „manage_alerts“.'];
    }
}
