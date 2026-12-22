<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Channels;

use CMS\Ops\OpsContext;
use CMS\Services\Alerts\AlertChannel;
use CMS\Services\Alerts\AlertDelivery;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;
use CMS\Services\Webhooks\WebhookService;
use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Webhook-Ereignis `alert.raised` (4.3.0, W3.2) über `WebhookService::dispatch()`: Signatur, Wiederholungen und
 * Abschaltung wie alle Webhooks. Mindestschwere `alerts.webhook_min_severity`; keine Entwarnungen. Alarme der Quelle
 * `webhook` werden nicht per Webhook verteilt (Rekursionsschutz). Ohne aktiven Empfänger, der `alert.raised` abonniert
 * hat, übernimmt der Kanal nichts (kein Fehlschlag im Protokoll). Für `critical` im Cron- oder Konsolenlauf folgt
 * direkt nach dem Alarm (einmal je `raise()`/`flushSuppressed()`) eine Zustellung fälliger Webhooks mit 5 s Budget.
 */
final class WebhookChannel implements AlertChannel
{
    public const NAME = 'webhook';
    public const EVENT = 'alert.raised';
    public const EVENT_LABEL = 'Alarm ausgelöst';
    public const CRITICAL_DELIVERY_BUDGET_SECONDS = 5.0;
    /** Name der sofortigen Zustellung in {@see AlertService::afterDispatch()} (einmal je Alarm bzw. Lauf). */
    public const AFTER_DISPATCH_TASK = 'webhook.deliver_due';

    /**
     * @param \Closure(string, array<string, mixed>): int $dispatch Ereignis, Nutzlast → Anzahl eingestellter Zustellungen
     * @param \Closure(float): void $deliverNow fällige Zustellungen mit Zeitbudget senden
     * @param \Closure(): bool $batchRun läuft der Prozess als Cron oder Konsole?
     * @param \Closure(): bool $subscribed hat ein aktiver Empfänger `alert.raised` abonniert?
     */
    public function __construct(
        private readonly \Closure $dispatch,
        private readonly \Closure $deliverNow,
        private readonly \Closure $batchRun,
        private readonly \Closure $subscribed,
        private readonly string $siteUrl,
        private readonly string $cmsVersion,
    ) {
    }

    public static function create(): self
    {
        return new self(
            static fn (string $event, array $payload): int => WebhookService::getInstance()->dispatch($event, $payload),
            static function (float $budget): void {
                WebhookService::getInstance()->deliverDue(20, $budget);
            },
            static fn (): bool => in_array(OpsContext::active()?->source, ['cron', 'cli'], true),
            static function (): bool {
                foreach (WebhookService::getInstance()->endpoints() as $endpoint) {
                    if ($endpoint['is_active'] && in_array(self::EVENT, $endpoint['events'], true)) {
                        return true;
                    }
                }

                return false;
            },
            defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '',
            Version::CURRENT
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function wants(AlertDelivery $delivery, AlertSettings $settings): bool
    {
        if ($delivery->isResolved() || $delivery->alert->source === 'webhook') {
            return false;
        }

        return AlertService::severityRank($delivery->alert->severity) >= AlertService::severityRank($settings->minSeverity('webhook'))
            && ($this->subscribed)();
    }

    public function deliver(AlertDelivery $delivery, AlertSettings $settings): bool
    {
        $queued = ($this->dispatch)(self::EVENT, $this->payload($delivery));
        if ($queued > 0 && $delivery->alert->severity === 'critical' && ($this->batchRun)()) {
            // Audit 4.3 ALERT-03: erst nach dem Alarm senden; schaltet die Zustellung einen Empfänger ab, kommt der Alarm
            // webhook.endpoint_disabled:<id> sonst nicht am Rekursionsschutz vorbei.
            $deliverNow = $this->deliverNow;
            AlertService::afterDispatch(self::AFTER_DISPATCH_TASK, static function () use ($deliverNow): void {
                $deliverNow(self::CRITICAL_DELIVERY_BUDGET_SECONDS);
            });
        }

        return $queued > 0;
    }

    /**
     * Nutzlast unter `data` des Webhooks (Rahmen `id`, `event`, `created_at` setzt der `WebhookService`).
     *
     * @return array{alert: array<string, mixed>, site: array{url: string, cms_version: string}}
     */
    public function payload(AlertDelivery $delivery): array
    {
        $alert = $delivery->alert;
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $delivery->firstRaisedAt, new \DateTimeZone('UTC'));

        return [
            'alert' => [
                'key' => $alert->key,
                'source' => $alert->source,
                'severity' => $alert->severity,
                'title' => $alert->title,
                'message' => $alert->message,
                'first_raised_at' => $first !== false ? $first->format('c') : $delivery->firstRaisedAt,
                'occurrences' => $delivery->occurrences,
                'suppressed_since_last' => $delivery->suppressedSinceLast,
                'context' => (object) $alert->context,
            ],
            'site' => ['url' => $this->siteUrl, 'cms_version' => $this->cmsVersion],
        ];
    }
}
