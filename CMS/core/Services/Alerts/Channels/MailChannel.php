<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Channels;

use CMS\Services\Alerts\AlertChannel;
use CMS\Services\Alerts\AlertDelivery;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;
use CMS\Services\MailQueueService;
use CMS\Services\MailService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Alarm-Mail (4.3.0, W3.2): Klartext ohne Anhänge an bis zu fünf Adressen aus `monitor_alert_email`.
 *
 * - An nur, wenn `monitor_email_notifications_enabled` gesetzt ist; Alarme der Quelle `security` brauchen zusätzlich
 *   `security_email_notifications_enabled` (wie 4.2). Mindestschwere `alerts.mail_min_severity`.
 * - `critical`/`error` und Entwarnungen gehen direkt über `MailService::sendPlainDetailed()`, weil die Warteschlange
 *   selbst Ursache sein kann; scheitert der Direktversand, wird einmal eingestellt (nicht bei abgeschalteter
 *   Warteschlange, dort bliebe die Mail liegen und gälte als zugestellt). `warning` geht über die
 *   Warteschlange (ist sie aus oder scheitert das Einstellen: direkt).
 * - Alarme der Quelle `mail_queue` mit Schlüssel `mail.*` gehen nur direkt, nie über die Warteschlange.
 * - Betreff `[365CMS][<Schwere>] <Titel> – <Site-Name>`, Link zur Alarmübersicht.
 */
final class MailChannel implements AlertChannel
{
    public const NAME = AlertService::MAIL_CHANNEL;
    public const MAX_RECIPIENTS = 5;
    public const OVERVIEW_PATH = '/admin/monitor-email-alerts';
    public const QUEUE_SOURCE = 'alerts';
    public const SEVERITY_LABELS = ['info' => 'Hinweis', 'warning' => 'Warnung', 'error' => 'Fehler', 'critical' => 'Kritisch'];

    /**
     * @param \Closure(string, string, string, array<string, string>): bool $sendDirect Empfänger, Betreff, Text, Kopfzeilen
     * @param \Closure(string, string, string, array<string, string>): bool $enqueue
     * @param \Closure(): bool $queueEnabled
     */
    public function __construct(
        private readonly \Closure $sendDirect,
        private readonly \Closure $enqueue,
        private readonly \Closure $queueEnabled,
        private readonly string $siteName,
        private readonly string $siteUrl,
    ) {
    }

    public static function create(): self
    {
        return new self(
            static fn (string $to, string $subject, string $body, array $headers): bool
                => !empty(MailService::getInstance()->sendPlainDetailed($to, $subject, $body, $headers)['success']),
            static fn (string $to, string $subject, string $body, array $headers): bool
                => !empty(MailQueueService::getInstance()->enqueuePlain($to, $subject, $body, $headers, null, self::QUEUE_SOURCE)['success']),
            static fn (): bool => MailQueueService::getInstance()->shouldQueue(),
            defined('SITE_NAME') && (string) SITE_NAME !== '' ? (string) SITE_NAME : '365CMS',
            defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : ''
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function wants(AlertDelivery $delivery, AlertSettings $settings): bool
    {
        $alert = $delivery->alert;
        if ($settings->raw('monitor_email_notifications_enabled') !== '1') {
            return false;
        }
        if ($alert->source === 'security' && $settings->raw('security_email_notifications_enabled') !== '1') {
            return false;
        }
        if (self::recipients($settings) === []) {
            return false;
        }

        return AlertService::severityRank($alert->severity) >= AlertService::severityRank($settings->minSeverity('mail'));
    }

    public function deliver(AlertDelivery $delivery, AlertSettings $settings): bool
    {
        $alert = $delivery->alert;
        $subject = $this->subject($delivery);
        $body = $this->body($delivery);
        $headers = ['X-365CMS-Alert' => $alert->key];
        $directOnly = $alert->source === 'mail_queue' && str_starts_with($alert->key, 'mail.');
        $direct = $directOnly || $delivery->isResolved() || AlertService::severityRank($alert->severity) >= 2 || !($this->queueEnabled)();

        $sent = false;
        foreach (self::recipients($settings) as $recipient) {
            if ($direct) {
                $ok = ($this->sendDirect)($recipient, $subject, $body, $headers) || (!$directOnly && ($this->queueEnabled)() && ($this->enqueue)($recipient, $subject, $body, $headers));
            } else {
                $ok = ($this->enqueue)($recipient, $subject, $body, $headers) || ($this->sendDirect)($recipient, $subject, $body, $headers);
            }
            $sent = $sent || $ok;
        }

        return $sent;
    }

    /**
     * Gültige Adressen aus `monitor_alert_email` (Komma, Semikolon oder Leerraum getrennt), ohne Doppelte, höchstens fünf.
     *
     * @return list<string>
     */
    public static function recipients(AlertSettings $settings): array
    {
        $recipients = [];
        foreach (preg_split('/[\s,;]+/', $settings->raw('monitor_alert_email'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $candidate) {
            $address = strtolower($candidate);
            if (filter_var($address, FILTER_VALIDATE_EMAIL) !== false && !in_array($address, $recipients, true)) {
                $recipients[] = $address;
            }
            if (count($recipients) === self::MAX_RECIPIENTS) {
                break;
            }
        }

        return $recipients;
    }

    public function subject(AlertDelivery $delivery): string
    {
        $label = $delivery->isResolved() ? 'Entwarnung' : self::SEVERITY_LABELS[$delivery->alert->severity] ?? $delivery->alert->severity;

        return '[365CMS][' . $label . '] ' . $delivery->alert->title . ' – ' . $this->siteName;
    }

    public function body(AlertDelivery $delivery): string
    {
        $alert = $delivery->alert;
        $severity = self::SEVERITY_LABELS[$alert->severity] ?? $alert->severity;
        $lines = [];
        if ($delivery->isResolved()) {
            $lines[] = 'Entwarnung: ' . $alert->title;
            $lines[] = '';
            $lines[] = $delivery->resolvedMessage !== '' ? $delivery->resolvedMessage : 'Der Zustand ist behoben.';
        } else {
            $lines[] = $alert->title;
            if ($alert->message !== '') {
                $lines[] = '';
                $lines[] = $alert->message;
            }
        }
        $lines[] = '';
        $lines[] = 'Schwere: ' . $severity;
        $lines[] = 'Quelle: ' . $alert->source;
        $lines[] = 'Schlüssel: ' . $alert->key;
        $lines[] = 'Aufgetreten seit: ' . $delivery->firstRaisedAt . ' UTC';
        $lines[] = 'Anzahl in dieser Phase: ' . $delivery->occurrences;
        if ($delivery->suppressedSinceLast > 0) {
            $lines[] = 'Seit der letzten Meldung: ' . $delivery->suppressedSinceLast . '× unterdrückt';
        }
        if ($alert->context !== [] && !$delivery->isResolved()) {
            $lines[] = '';
            $lines[] = 'Kontext:';
            foreach ($alert->context as $key => $value) {
                $lines[] = '  ' . $key . ': ' . self::formatValue($value);
            }
        }
        $lines[] = '';
        $lines[] = 'Alarmübersicht: ' . $this->siteUrl . self::OVERVIEW_PATH;

        return implode("\n", $lines) . "\n";
    }

    private static function formatValue(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'ja' : 'nein',
            $value === null => '–',
            is_array($value) => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => (string) $value,
        };
    }
}
