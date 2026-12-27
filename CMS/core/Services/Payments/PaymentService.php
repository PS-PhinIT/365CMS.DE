<?php
/**
 * Zahlungen (4.1.0, Bereich 5a): Bestellung → gehosteter Checkout, Webhook → Zustandswechsel und Abo-Laufzeit.
 *
 * - **Webhooks sind die Wahrheit:** Der Rücksprung des Browsers zeigt nur den Stand; bezahlt wird eine Bestellung
 *   ausschließlich durch ein verifiziertes Anbieter-Ereignis.
 * - **Idempotenz:** Jedes Ereignis landet genau einmal in `payment_events` (eindeutig je Anbieter und Ereignis-ID);
 *   eine Wiederholung wird mit 200 beantwortet und nicht erneut verarbeitet.
 * - **Beträge aus der eigenen Bestellung:** Weicht der gemeldete Betrag oder die Währung ab, bleibt die Bestellung
 *   unbezahlt und das Ereignis steht auf `failed`.
 * - **Zustandsautomat:** pending → paid | failed | cancelled, failed → paid | cancelled, paid → refunded; keine Rücksprünge.
 * - Abo: Nach der Erstzahlung `SubscriptionManager::assignSubscription()` und Laufzeit (`current_period_end`) setzen,
 *   bei automatischer Verlängerung die Abo-ID des Anbieters speichern (Mollie: Abo hier anlegen). Verlängerungen
 *   verschieben das Periodenende und legen eine bezahlte Folgebestellung an (Grundlage der Rechnung).
 * - Ereignisse: `cms_payment_succeeded` (orderId, provider, event), `cms_payment_failed` (orderId|0, provider, event),
 *   `cms_subscription_renewed` (subscriptionRowId, userId, renewalOrderId, periodEnd, testMode), `cms_subscription_ended`.
 *   `cms_payment_succeeded` trägt im Ereignis `test_mode` (Testmodus der Zahlungseinstellungen beim Verarbeiten).
 * - Audit 4.2.0 (AP-20.5, INFO-6), seit 4.3.4: Webhooks, für die beim Anbieter nachgefragt wird (Mollie), belegen einen
 *   von {@see webhookSlots()} Plätzen (Konstante `CMS_PAYMENT_WEBHOOK_SLOTS`, Standard 4, 0 = ohne Begrenzung). Ist kein
 *   Platz frei oder der Anbieter nicht erreichbar, lautet die Antwort 503 („Später erneut.“); der Anbieter wiederholt.
 *
 * @package CMSv2\Core\Services\Payments
 */

declare(strict_types=1);

namespace CMS\Services\Payments;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;

if (!defined('ABSPATH')) {
    exit;
}

final class PaymentService
{
    public const MAX_WEBHOOK_BYTES = 65536;
    public const WEBHOOK_PATH = '/payments/webhook/';
    public const RETURN_PATH = '/payments/return/';
    /** Zahlart im Checkout → Anbieter (PayPal läuft über Mollie). */
    public const METHOD_PROVIDER = ['stripe' => 'stripe', 'mollie' => 'mollie', 'paypal' => 'mollie'];
    /** Audit 4.2.0 (AP-20.5): gleichzeitig verarbeitete Webhooks mit Abruf beim Anbieter (Konstante, 0 = ohne Grenze). */
    public const WEBHOOK_SLOTS_CONSTANT = 'CMS_PAYMENT_WEBHOOK_SLOTS';
    public const WEBHOOK_SLOTS_DEFAULT = 4;
    public const WEBHOOK_SLOTS_MAX = 32;
    /** Sperrnamen der Plätze: `payment-webhook-1` … `payment-webhook-<N>` ({@see \CMS\Ops\JobLock}). */
    public const WEBHOOK_SLOT_PREFIX = 'payment-webhook-';
    public const WEBHOOK_RETRY_AFTER_SECONDS = 60;
    private const TRANSITIONS = [
        'pending' => ['paid', 'failed', 'cancelled'],
        'failed' => ['paid', 'cancelled'],
        'paid' => ['refunded'],
    ];

    private static ?self $instance = null;

    /** Release-Prüfung 4.1.0 (FUN-410-37): Anbieter-Abo, das nach dem Commit angelegt wird. @var array<int, mixed>|null */
    private ?array $pendingRecurring = null;

    /** 4.3.0 (W4.3): Zahlung nach Storno, die nach dem Commit gemeldet wird. @var array<string, int|string|bool>|null */
    private ?array $pendingAfterCancel = null;

    /** 4.3.1 (Audit 4.3 REST-02): Verlängerung eines unbekannten oder gekündigten Abos, nach dem Commit gemeldet. @var array<string, int|string>|null */
    private ?array $pendingUnexpectedRenewal = null;

    /** Release-Prüfung 4.1.0 (FUN-410-21): Anbieter-Abo, das gerade zugewiesen wird (nicht beenden). */
    public static string $assigningProviderSubscriptionId = '';

    private Database $db;
    private string $prefix;
    private PaymentSettings $settings;
    /** @var array<string, PaymentGatewayInterface> */
    private array $gateways;
    /** @var \Closure(): int */
    private \Closure $clock;
    /** @var \Closure(int, int, string): bool */
    private \Closure $assigner;
    /** @var \Closure(array<string, int|string|bool>): void Zahlung nach Storno melden (W4.3) */
    private \Closure $afterCancel;
    /** @var \Closure(array<string, int|string>): void Verlängerung eines unbekannten oder gekündigten Abos melden (4.3.1) */
    private \Closure $unexpectedRenewal;

    /**
     * @param array<string, PaymentGatewayInterface>|null $gateways
     */
    public function __construct(
        ?Database $db = null,
        ?PaymentSettings $settings = null,
        ?array $gateways = null,
        ?\Closure $clock = null,
        ?\Closure $assigner = null,
        ?\Closure $afterCancel = null,
        ?\Closure $unexpectedRenewal = null
    ) {
        $this->afterCancel = $afterCancel ?? static function (array $payment): void {
            self::raiseAfterCancel($payment);
        };
        $this->unexpectedRenewal = $unexpectedRenewal ?? static function (array $renewal): void {
            self::raiseUnexpectedRenewal($renewal);
        };
        $this->db = $db ?? Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->settings = $settings ?? PaymentSettings::load();
        $this->gateways = $gateways ?? [
            'stripe' => new StripeGateway($this->settings),
            'mollie' => new MollieGateway($this->settings),
        ];
        $this->clock = $clock ?? static fn (): int => time();
        $this->assigner = $assigner ?? static fn (int $userId, int $planId, string $cycle): bool
            => \CMS\SubscriptionManager::instance()->assignSubscription($userId, $planId, $cycle);
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function settings(): PaymentSettings
    {
        return $this->settings;
    }

    public function gateway(string $provider): ?PaymentGatewayInterface
    {
        $gateway = $this->gateways[$provider] ?? null;

        return $gateway !== null && $gateway->isConfigured() ? $gateway : null;
    }

    /**
     * Online-Zahlarten, die gerade wirklich funktionieren (Anbieter eingeschaltet und vollständig).
     *
     * @param list<string> $wanted aus der Abo-Einstellung (z. B. ['invoice', 'stripe', 'paypal'])
     * @return list<string>
     */
    public function filterMethods(array $wanted): array
    {
        return array_values(array_filter($wanted, function (string $method): bool {
            if ($method === 'invoice') {
                return true;
            }
            $provider = self::METHOD_PROVIDER[$method] ?? null;

            return $provider !== null && $this->gateway($provider) !== null;
        }));
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[strtolower(trim($from))] ?? [], true);
    }

    /**
     * Ende der nächsten Periode ab `$base` (lifetime → null).
     */
    public static function periodEnd(int $base, string $cycle): ?int
    {
        // W4.2 (AP-08 INFO-6): am Monatsletzten bleiben (31.01. → 28./29.02. statt 03.03.), in der Zeitzone der Seite
        // wie Rechnungszeitraum und SubscriptionManager.
        return BillingCycle::shift($base, $cycle, 1, new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Audit 4.2.0 (DB-420-01): vorläufige Bestellnummer für den INSERT. Die endgültige Nummer hängt an der echten ID
     * (`formatOrderNumber()`); `information_schema.TABLES.AUTO_INCREMENT` ist unter MySQL 8 bis zu 24 h zwischengespeichert
     * und unter Last nicht eindeutig, die eindeutige Spalte `order_number` ließ Folgebestellungen sonst scheitern.
     *
     * @param \Closure(int): string|null $bytes Standard `random_bytes()`
     */
    public static function provisionalOrderNumber(?\Closure $bytes = null): string
    {
        return 'TMP-' . bin2hex(($bytes ?? static fn (int $n): string => random_bytes($n))(16));
    }

    /**
     * Audit 4.2.0 (DB-420-01): Bestellnummer aus dem Format (`{Y}`, `{M}`, `{D}`, `{ID}`, `{R}`) und der echten ID der Zeile.
     * Ohne `{ID}` im Format wird `-{ID}` angehängt (sonst wäre die Nummer nicht eindeutig); `{R}` sind vier Hex-Zeichen aus
     * `random_bytes()`. Erlaubt sind Buchstaben, Ziffern, `-`, `_`, `.` und `/`; zu lange oder leere Ergebnisse fallen auf
     * `BST{Y}{M}-{ID}` zurück (Spalte höchstens 64 Zeichen, Verlängerungen hängen `-Vxxxxxx` an).
     *
     * @param \Closure(int): string|null $bytes Standard `random_bytes()`
     */
    public static function formatOrderNumber(string $format, int $orderId, int $timestamp, ?\Closure $bytes = null): string
    {
        $bytes ??= static fn (int $n): string => random_bytes($n);
        $id = str_pad((string) max(1, $orderId), 4, '0', STR_PAD_LEFT);
        $build = static function (string $pattern) use ($id, $timestamp, $bytes): string {
            if (!str_contains($pattern, '{ID}')) {
                $pattern .= '-{ID}';
            }

            return strtr($pattern, [
                '{Y}' => date('Y', $timestamp),
                '{M}' => date('m', $timestamp),
                '{D}' => date('d', $timestamp),
                '{ID}' => $id,
                '{R}' => strtoupper(bin2hex($bytes(2))),
            ]);
        };
        $number = $build(trim($format));
        if (preg_match('#^[A-Za-z0-9][A-Za-z0-9._/\-]{0,55}$#D', $number) !== 1) {
            $number = $build('BST{Y}{M}-{ID}');
        }

        return $number;
    }

    public static function interval(string $cycle): string
    {
        return match ($cycle) {
            'monthly' => 'month',
            'yearly' => 'year',
            default => '',
        };
    }

    // ── Rücksprung ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $order
     */
    public function returnPath(array $order): string
    {
        $number = (string) ($order['order_number'] ?? '');

        return self::RETURN_PATH . rawurlencode($number) . '?sig=' . $this->returnSignature($order);
    }

    /**
     * @param array<string, mixed> $order
     */
    public function returnSignature(array $order): string
    {
        return substr(hash_hmac('sha256', (int) ($order['id'] ?? 0) . '|' . (string) ($order['order_number'] ?? ''), $this->settings->returnKey()), 0, 32);
    }

    /**
     * Bestellung zum signierten Rücksprung (nur Anzeige, ändert nichts).
     *
     * @return array<string, mixed>|null
     */
    public function orderForReturn(string $orderNumber, string $signature): ?array
    {
        $order = $this->findOrder('order_number = ?', [$orderNumber]);
        if ($order === null || $signature === '' || !hash_equals($this->returnSignature($order), $signature)) {
            return null;
        }

        return $order;
    }

    // ── Checkout ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Legt den Checkout für eine offene Bestellung an und merkt sich die Checkout-ID.
     *
     * @return array{success: bool, redirect_url?: string, error?: string}
     */
    public function startCheckout(int $orderId, string $method, string $baseUrl, string $description = ''): array
    {
        $provider = self::METHOD_PROVIDER[$method] ?? '';
        $gateway = $this->gateway($provider);
        $order = $this->findOrder('id = ?', [$orderId]);
        if ($gateway === null) {
            return ['success' => false, 'error' => 'Diese Zahlart ist gerade nicht verfügbar.'];
        }
        if ($order === null || strtolower((string) $order['status']) !== 'pending') {
            return ['success' => false, 'error' => 'Die Bestellung kann nicht mehr bezahlt werden.'];
        }
        if (AbstractGateway::amountCents($order) <= 0) {
            return ['success' => false, 'error' => 'Die Bestellung hat keinen zahlbaren Betrag.'];
        }
        $baseUrl = rtrim($baseUrl, '/');
        $returnUrl = $baseUrl . $this->returnPath($order);
        $cycle = (string) ($order['billing_cycle'] ?? '');
        $result = $gateway->createCheckout($order, [
            'success_url' => $returnUrl,
            'cancel_url' => $returnUrl . '&cancelled=1',
            'webhook_url' => $baseUrl . self::WEBHOOK_PATH . $provider,
            'description' => $description !== '' ? $description : 'Bestellung ' . (string) $order['order_number'],
            'interval' => $this->settings->recurring() && (int) ($order['user_id'] ?? 0) > 0 ? self::interval($cycle) : '',
            'method' => $method,
        ]);
        if (!$result['success']) {
            Logger::instance()->withChannel('payments')->warning('Checkout konnte nicht angelegt werden.', [
                'provider' => $provider, 'order_id' => $orderId, 'error' => (string) ($result['error'] ?? ''),
            ]);

            return ['success' => false, 'error' => 'Die Zahlung konnte gerade nicht gestartet werden. Bitte später erneut versuchen.'];
        }
        $this->db->update('orders', [
            'provider' => $provider,
            'provider_checkout_id' => (string) $result['checkout_id'],
            'payment_method' => $method,
        ], ['id' => $orderId]);

        return ['success' => true, 'redirect_url' => (string) $result['redirect_url']];
    }

    // ── Webhook ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, string> $headers Schlüssel in Kleinbuchstaben
     * @return array{status: int, message: string}
     */
    public function handleWebhook(string $provider, array $headers, string $rawBody): array
    {
        if (strlen($rawBody) > self::MAX_WEBHOOK_BYTES) {
            return ['status' => 413, 'message' => 'Zu groß.'];
        }
        $gateway = $this->gateway($provider);
        if ($gateway === null) {
            return ['status' => 404, 'message' => 'Unbekannter Anbieter.'];
        }
        // Audit 4.2.0 (AP-20.5): Ein Webhook mit Abruf beim Anbieter hält bei langsamer API einen PHP-Worker. Höchstens
        // webhookSlots() gleichzeitig, sonst sofort 503 ohne Abruf (der Anbieter wiederholt).
        $slot = $gateway instanceof AbstractGateway && $gateway->webhookFetchesFromProvider() ? $this->acquireWebhookSlot($provider) : true;
        if ($slot === false) {
            return ['status' => 503, 'message' => 'Später erneut.'];
        }
        try {
            return $this->processWebhook($gateway, $provider, $headers, $rawBody);
        } finally {
            if ($slot instanceof \CMS\Ops\JobLock) {
                $slot->release();
            }
        }
    }

    /**
     * Audit 4.2.0 (AP-20.5): Zahl der Plätze für Webhooks mit Abruf beim Anbieter aus `CMS_PAYMENT_WEBHOOK_SLOTS`
     * (ganze Zahl 0 … 32; 0 = ohne Begrenzung; ungültige Werte = Standard 4).
     */
    public static function webhookSlots(): int
    {
        return defined(self::WEBHOOK_SLOTS_CONSTANT) ? self::parseWebhookSlots(constant(self::WEBHOOK_SLOTS_CONSTANT)) : self::WEBHOOK_SLOTS_DEFAULT;
    }

    /** Wert von `CMS_PAYMENT_WEBHOOK_SLOTS` → Zahl der Plätze (0 … 32, 0 = ohne Begrenzung, ungültig = 4). */
    public static function parseWebhookSlots(mixed $value): int
    {
        if (is_string($value) && preg_match('/^\d{1,3}$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }

        return is_int($value) && $value >= 0 ? min(self::WEBHOOK_SLOTS_MAX, $value) : self::WEBHOOK_SLOTS_DEFAULT;
    }

    /**
     * Einen freien Platz belegen. true = ohne Begrenzung (abgeschaltet oder Sperrverzeichnis nicht nutzbar, dann wie
     * bis 4.3.3), false = alle Plätze belegt.
     */
    private function acquireWebhookSlot(string $provider): \CMS\Ops\JobLock|bool
    {
        $slots = self::webhookSlots();
        if ($slots === 0) {
            return true;
        }
        try {
            for ($i = 1; $i <= $slots; $i++) {
                $lock = \CMS\Ops\JobLock::acquire(self::WEBHOOK_SLOT_PREFIX . $i, 60, 'payment-webhook:' . $provider);
                if ($lock !== null) {
                    return $lock;
                }
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('payments')->warning('Webhook-Plätze nicht nutzbar; Webhook wird ohne Begrenzung verarbeitet.', ['provider' => $provider, 'exception' => $e::class]);

            return true;
        }
        Logger::instance()->withChannel('payments')->notice('Alle Webhook-Plätze belegt; Antwort 503, der Anbieter wiederholt.', ['provider' => $provider, 'slots' => $slots]);

        return false;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, message: string}
     */
    private function processWebhook(PaymentGatewayInterface $gateway, string $provider, array $headers, string $rawBody): array
    {
        $parsed = $gateway->parseWebhook($headers, $rawBody);
        if (!$parsed['valid']) {
            Logger::instance()->withChannel('payments')->warning('Webhook abgelehnt.', ['provider' => $provider, 'error' => (string) ($parsed['error'] ?? '')]);

            // AP-20 INFO-6: Anbieter nicht erreichbar oder gestört → 503, damit er wiederholt; sonst 400.
            return !empty($parsed['retry']) ? ['status' => 503, 'message' => 'Später erneut.'] : ['status' => 400, 'message' => 'Ungültig.'];
        }
        $retry = false;
        foreach ($parsed['events'] ?? [] as $event) {
            $retry = $this->receive($provider, $event, hash('sha256', $rawBody)) === 'error' || $retry;
        }

        // 500 = Anbieter wiederholt die Zustellung (Stripe/Mollie mit Backoff).
        return $retry ? ['status' => 500, 'message' => 'Später erneut.'] : ['status' => 200, 'message' => 'OK'];
    }

    /**
     * Ein Ereignis einmalig aufnehmen und verarbeiten.
     *
     * @param array<string, mixed> $event
     * @return string received-Status: duplicate | processed | ignored | failed | error (interner Fehler, nicht gespeichert)
     */
    public function receive(string $provider, array $event, string $payloadHash = ''): string
    {
        $eventId = mb_substr((string) ($event['event_id'] ?? ''), 0, 255);
        if ($eventId === '') {
            return 'failed';
        }
        $exists = $this->db->get_var(
            "SELECT id FROM {$this->prefix}payment_events WHERE provider = ? AND provider_event_id = ? LIMIT 1",
            [$provider, $eventId]
        );
        if ($exists !== null && $exists !== false) {
            return 'duplicate';
        }
        $rowId = $this->db->insert('payment_events', [
            'provider' => $provider,
            'provider_event_id' => $eventId,
            'type' => mb_substr((string) ($event['type'] ?? ''), 0, 80),
            'order_id' => (int) ($event['order_id'] ?? 0) ?: null,
            'status' => 'received',
            'payload_hash' => $payloadHash !== '' ? $payloadHash : str_repeat('0', 64),
            'received_at' => $this->now(),
        ]);
        if (!$rowId) {
            // Eindeutiger Schlüssel griff (parallele Zustellung) – schon in Arbeit.
            return 'duplicate';
        }
        // SEC-410-04: Bestellstatus, Abo-Zuweisung und Folgeschritte (Rechnung, Webhooks) in einer Transaktion – bei einem
        // internen Fehler bleibt nichts halb verbucht, und die Wiederholung des Anbieters verarbeitet das Ereignis neu.
        $pdo = $this->transactionPdo();
        $ownTransaction = $pdo !== null && !$pdo->inTransaction() && $pdo->beginTransaction();
        $this->pendingRecurring = null;
        // W4.3: Vormerkung gilt nur für dieses Ereignis (auch nach einem Fehler im vorigen).
        $this->pendingAfterCancel = null;
        $this->pendingUnexpectedRenewal = null;
        try {
            $outcome = $this->process($provider, $event);
            if ($ownTransaction) {
                self::assertTransactionAlive($pdo);
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            // FUN-410-37: Nach einem Rollback wird kein Anbieter-Abo angelegt (die Wiederholung legt es dann an).
            $this->pendingRecurring = null;
            $this->pendingAfterCancel = null;
            $this->pendingUnexpectedRenewal = null;
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::instance()->withChannel('payments')->error('Zahlungsereignis fehlgeschlagen.', ['provider' => $provider, 'event' => $eventId, 'exception' => $e::class]);
            // SEC-410-04: Interner Fehler (z. B. Datenbank kurz weg) ist kein endgültiges Ergebnis. Den Eintrag wieder
            // entfernen, damit die Wiederholung des Anbieters (Antwort 500) erneut verarbeitet statt als Duplikat
            // verworfen wird – sonst bliebe eine bezahlte Bestellung dauerhaft offen.
            try {
                $this->db->execute("DELETE FROM {$this->prefix}payment_events WHERE id = ?", [(int) $rowId]);
            } catch (\Throwable $cleanup) {
                // Audit 4.2.0 (AP-15): Bleibt der Eintrag stehen, verwirft die Wiederholung des Anbieters das Ereignis als
                // Duplikat. Kritisch protokollieren (landet auch im Audit-Log), damit die Bestellung geprüft wird.
                Logger::instance()->withChannel('payments')->critical('Zahlungsereignis bleibt als empfangen markiert; Wiederholung des Anbieters wird verworfen. Bestellung prüfen.', ['provider' => $provider, 'event' => $eventId, 'row' => (int) $rowId, 'exception' => $cleanup::class]);
            }

            return 'error';
        }
        $recurringError = $this->runPendingRecurring();
        $this->reportAfterCancel();
        $this->reportUnexpectedRenewal();
        if ($recurringError !== '') {
            $outcome['error'] = trim((string) ($outcome['error'] ?? '') . ' ' . $recurringError);
        }
        $this->db->update('payment_events', [
            'status' => $outcome['status'],
            // Audit 4.2.0 (AP-20.5, INFO-3): Fehlertexte der Anbieter (Stripe, Mollie) maskiert und ohne Steuerzeichen.
            'error' => isset($outcome['error']) ? \CMS\Ops\Redactor::foreignText((string) $outcome['error'], 500) : null,
            'order_id' => (int) ($outcome['order_id'] ?? $event['order_id'] ?? 0) ?: null,
            'processed_at' => $this->now(),
        ], ['id' => (int) $rowId]);

        return $outcome['status'];
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: string, error?: string, order_id?: int}
     */
    private function process(string $provider, array $event): array
    {
        return match ((string) ($event['kind'] ?? 'ignored')) {
            'paid' => $this->markPaid($provider, $event),
            'failed' => $this->markOrder($provider, $event, 'failed'),
            'cancelled' => $this->markOrder($provider, $event, 'cancelled'),
            'renewed' => $this->renew($provider, $event),
            'renewal_failed' => $this->renewalFailed($provider, $event),
            'subscription_ended' => $this->endSubscription($provider, $event),
            'refunded' => $this->refund($provider, $event),
            default => ['status' => 'ignored'],
        };
    }

    /**
     * @param array<string, mixed> $event
     * @return array{order: ?array<string, mixed>, error?: string}
     */
    private function orderForEvent(string $provider, array $event): array
    {
        $orderId = (int) ($event['order_id'] ?? 0);
        $order = $orderId > 0 ? $this->findOrder('id = ?', [$orderId]) : null;
        if ($order === null && (string) ($event['checkout_id'] ?? '') !== '') {
            $order = $this->findOrder('provider = ? AND provider_checkout_id = ?', [$provider, (string) $event['checkout_id']]);
        }
        if ($order === null) {
            return ['order' => null, 'error' => 'Bestellung unbekannt.'];
        }
        if ((string) ($order['provider'] ?? '') !== $provider) {
            return ['order' => null, 'error' => 'Bestellung gehört zu einem anderen Anbieter.'];
        }
        $known = (string) ($order['provider_checkout_id'] ?? '');
        if ($known !== '' && (string) ($event['checkout_id'] ?? '') !== '' && !hash_equals($known, (string) $event['checkout_id'])) {
            return ['order' => null, 'error' => 'Checkout passt nicht zur Bestellung.'];
        }

        return ['order' => $order];
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: string, error?: string, order_id?: int}
     */
    private function markPaid(string $provider, array $event): array
    {
        $found = $this->orderForEvent($provider, $event);
        $order = $found['order'];
        if ($order === null) {
            return ['status' => 'failed', 'error' => (string) ($found['error'] ?? '')];
        }
        $orderId = (int) $order['id'];
        $expected = AbstractGateway::amountCents($order);
        if ($event['amount_cents'] === null || (int) $event['amount_cents'] !== $expected
            || strtoupper((string) $event['currency']) !== AbstractGateway::currency($order)) {
            return ['status' => 'failed', 'order_id' => $orderId, 'error' => sprintf(
                'Betrag passt nicht: erwartet %d %s, gemeldet %s %s.',
                $expected,
                AbstractGateway::currency($order),
                $event['amount_cents'] === null ? '–' : (string) (int) $event['amount_cents'],
                (string) $event['currency']
            )];
        }
        if (!self::canTransition((string) $order['status'], 'paid')) {
            return (string) $order['status'] === 'cancelled' ? $this->paidAfterCancel($provider, $event, $order) : ['status' => 'ignored', 'order_id' => $orderId];
        }
        $now = ($this->clock)();
        // SEC-410-03: Zustandswechsel atomar – zwei gleichzeitige „bezahlt“-Ereignisse (z. B. `completed` und
        // `async_payment_succeeded`) aktivieren das Abo sonst doppelt. Nur die Anfrage, die die Zeile umstellt, fährt fort.
        $changed = $this->db->execute(
            "UPDATE {$this->prefix}orders SET status = 'paid', paid_at = ?, payment_ref = ? WHERE id = ? AND status IN ('pending', 'failed')",
            [self::localTime($now), mb_substr((string) $event['payment_ref'], 0, 200) ?: null, $orderId]
        )->rowCount();
        if ($changed !== 1) {
            // Inzwischen storniert (paralleles Ereignis): wie eine Zahlung nach Storno behandeln.
            $current = $this->findOrder('id = ?', [$orderId]);

            return $current !== null && (string) $current['status'] === 'cancelled'
                ? $this->paidAfterCancel($provider, $event, $current)
                : ['status' => 'ignored', 'order_id' => $orderId];
        }

        $error = $this->activateSubscription($provider, $event, $order, $now);
        // Audit 4.2.0 (TMP-AP08-2): Der Modus steht am Ereignis, damit Testzahlungen keine Rechnungsnummer verbrauchen.
        Hooks::doAction('cms_payment_succeeded', $orderId, $provider, $event + ['test_mode' => $this->settings->testMode()]);

        return ['status' => 'processed', 'order_id' => $orderId] + ($error !== '' ? ['error' => $error] : []);
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $order
     */
    private function activateSubscription(string $provider, array $event, array $order, int $now): string
    {
        $userId = (int) ($order['user_id'] ?? 0);
        $planId = (int) ($order['plan_id'] ?? 0);
        if ($userId <= 0 || $planId <= 0) {
            return '';
        }
        $cycle = (string) ($order['billing_cycle'] ?? 'monthly');
        // FUN-410-21: Beim Zuweisen beendet SubscriptionManager die Anbieter-Abos des alten Pakets, nicht dieses.
        self::$assigningProviderSubscriptionId = (string) ($event['subscription_id'] ?? '');
        try {
            $assigned = ($this->assigner)($userId, $planId, $cycle);
        } finally {
            self::$assigningProviderSubscriptionId = '';
        }
        if (!$assigned) {
            return 'Abo konnte nicht zugewiesen werden.';
        }
        $periodEnd = self::periodEnd($now, $cycle);
        $subscriptionId = (string) ($event['subscription_id'] ?? '');
        $error = '';
        $interval = self::interval($cycle);
        $deferRecurring = null;
        if ($subscriptionId === '' && $interval !== '' && $this->settings->recurring() && ($gateway = $this->gateway($provider)) !== null) {
            // Release-Prüfung 4.1.0 (FUN-410-37): Das Anbieter-Abo (Mollie) entsteht erst nach dem Commit. Innerhalb
            // der Transaktion angelegt, blieb es nach einem Rollback bestehen und die Wiederholung legte ein zweites an.
            $deferRecurring = [$gateway, $event, $order, $this->recurringContext($provider) + [
                'interval' => $interval,
                'start_date' => $periodEnd !== null ? gmdate('Y-m-d', $periodEnd) : '',
                'webhook_url' => '',
                'description' => 'Abo',
            ]];
        }
        $rowId = (int) $this->db->get_var(
            "SELECT id FROM {$this->prefix}user_subscriptions WHERE user_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1",
            [$userId]
        );
        if ($rowId > 0) {
            $this->db->update('user_subscriptions', [
                'provider' => $provider,
                'provider_subscription_id' => $subscriptionId !== '' ? mb_substr($subscriptionId, 0, 255) : null,
                'current_period_end' => $periodEnd !== null ? gmdate('Y-m-d H:i:s', $periodEnd) : null,
            ], ['id' => $rowId]);
        }
        if ($deferRecurring !== null) {
            $this->pendingRecurring = [...$deferRecurring, $rowId];
        }

        return $error;
    }

    /**
     * Basis-URL für Webhooks wiederkehrender Zahlungen (Mollie braucht sie je Abo).
     *
     * @return array<string, string>
     */
    private function recurringContext(string $provider): array
    {
        $base = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';

        return $base !== '' ? ['webhook_url' => $base . self::WEBHOOK_PATH . $provider] : [];
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: string, error?: string, order_id?: int}
     */
    private function markOrder(string $provider, array $event, string $status): array
    {
        $found = $this->orderForEvent($provider, $event);
        $order = $found['order'];
        if ($order === null) {
            return ['status' => 'failed', 'error' => (string) ($found['error'] ?? '')];
        }
        $orderId = (int) $order['id'];
        if (!self::canTransition((string) $order['status'], $status) || !$this->transition($orderId, $status)) {
            return ['status' => 'ignored', 'order_id' => $orderId];
        }
        if ($status === 'failed') {
            Hooks::doAction('cms_payment_failed', $orderId, $provider, $event);
        }

        return ['status' => 'processed', 'order_id' => $orderId];
    }

    /**
     * Audit 4.2.0 (TMP-AP08-1): Zustandswechsel als bedingtes UPDATE wie bei „bezahlt“ (SEC-410-03). Zwei gleichzeitige
     * Ereignisse mit verschiedenem Ziel (bezahlt gegen fehlgeschlagen oder abgelaufen, Erstattung gegen Rückbuchung) lasen
     * beide den alten Stand; das spätere überschrieb danach den Zustand des früheren (paid → failed) bzw. verarbeitete die
     * Erstattung ein zweites Mal. Nur die Anfrage, die die Zeile tatsächlich umstellt, fährt fort.
     */
    private function transition(int $orderId, string $to): bool
    {
        $from = array_keys(array_filter(self::TRANSITIONS, static fn (array $targets): bool => in_array($to, $targets, true)));
        if ($from === []) {
            return false;
        }

        return $this->db->execute(
            "UPDATE {$this->prefix}orders SET status = ? WHERE id = ? AND status IN (" . implode(', ', array_fill(0, count($from), '?')) . ')',
            [$to, $orderId, ...$from]
        )->rowCount() === 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function subscriptionFor(string $provider, string $subscriptionId): ?array
    {
        if ($subscriptionId === '') {
            return null;
        }
        $row = $this->db->get_row(
            "SELECT * FROM {$this->prefix}user_subscriptions WHERE provider = ? AND provider_subscription_id = ? ORDER BY id DESC LIMIT 1",
            [$provider, $subscriptionId]
        );

        return $row !== null ? (array) $row : null;
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: string, error?: string, order_id?: int}
     */
    private function renew(string $provider, array $event): array
    {
        $subscription = $this->subscriptionFor($provider, (string) $event['subscription_id']);
        if ($subscription === null) {
            // Audit 4.3 REST-02: Der Anbieter bucht ab, ohne dass es hier ein Abo gibt (etwa nach einer Zahlung auf eine
            // stornierte Bestellung) – ohne Alarm bemerkte das niemand.
            $this->noteUnexpectedRenewal($provider, $event, 'unknown');

            return ['status' => 'failed', 'error' => 'Abo unbekannt.'];
        }
        // FUN-410-20: Ein gekündigtes oder durch einen Tarifwechsel ersetztes Abo wird nie wieder aktiv; die Abbuchung
        // beim Anbieter steht am Ereignis, damit sie dort beendet und erstattet werden kann.
        if (strtolower((string) ($subscription['status'] ?? '')) === 'cancelled') {
            $this->noteUnexpectedRenewal($provider, $event, 'cancelled');

            return ['status' => 'failed', 'error' => 'Verlängerung für ein gekündigtes Abo – das Abo beim Anbieter beenden und die Zahlung prüfen.'];
        }
        $now = ($this->clock)();
        $current = strtotime((string) ($subscription['current_period_end'] ?? '') . ' UTC') ?: 0;
        $cycle = (string) ($subscription['billing_cycle'] ?? 'monthly');
        $periodEnd = $event['period_end'] !== null && (int) $event['period_end'] > $now
            ? (int) $event['period_end']
            : (self::periodEnd(max($current, $now), $cycle) ?? $now);
        // DB-420-02: `current_period_end` in UTC (Anbieter-Periode); `end_date`/`next_billing_date` wie `SubscriptionManager`
        // in Ortszeit, weil die Leser sie mit NOW() der Sitzung (Zeitzone von PHP) vergleichen.
        $end = self::localTime($periodEnd);
        $this->db->update('user_subscriptions', [
            'status' => 'active',
            'current_period_end' => gmdate('Y-m-d H:i:s', $periodEnd),
            'end_date' => $end,
            'next_billing_date' => $end,
        ], ['id' => (int) $subscription['id']]);

        $mismatch = '';
        $renewalOrderId = $this->createRenewalOrder($provider, $event, $subscription, $now, $mismatch);
        Hooks::doAction('cms_subscription_renewed', (int) $subscription['id'], (int) $subscription['user_id'], $renewalOrderId, $periodEnd, $this->settings->testMode());

        // SEC-410-05: Der Anbieter hat abgebucht, die Laufzeit gilt. Weicht Betrag oder Währung von der Vorlage ab,
        // steht das sichtbar am Ereignis (Zahlungen → Ereignisse), damit die Rechnung geprüft wird.
        return ['status' => 'processed', 'order_id' => $renewalOrderId] + ($mismatch !== '' ? ['error' => $mismatch] : []);
    }

    /**
     * Release-Prüfung 4.1.0 (FUN-410-38): Vorlage für Folgebestellungen. Zuerst die letzte bezahlte Bestellung beim
     * Anbieter, sonst die letzte bezahlte oder erstattete Bestellung des Pakets (z. B. nach Anbieterwechsel).
     * Audit 4.3 F7-7: „letzte“ nach Zahlungszeit (`paid_at`, ersatzweise `created_at`), bei gleicher Zeit die größere ID; zwei
     * offene Bestellungen können in umgekehrter Reihenfolge bezahlt werden.
     *
     * @param array<string, mixed> $subscription
     * @return array<string, mixed>|null
     */
    private function renewalTemplate(string $provider, array $subscription): ?array
    {
        $userId = (int) $subscription['user_id'];
        $planId = (int) $subscription['plan_id'];

        return $this->findOrder("user_id = ? AND plan_id = ? AND provider = ? AND status = 'paid' ORDER BY COALESCE(paid_at, created_at) DESC, id DESC", [$userId, $planId, $provider])
            ?? $this->findOrder("user_id = ? AND plan_id = ? AND status IN ('paid', 'refunded') ORDER BY COALESCE(paid_at, created_at) DESC, id DESC", [$userId, $planId]);
    }

    /**
     * Bezahlte Folgebestellung nach dem Muster der Vorlage dieses Abos (Grundlage der Rechnung).
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $subscription
     */
    private function createRenewalOrder(string $provider, array $event, array $subscription, int $now, string &$mismatch = ''): int
    {
        $template = $this->renewalTemplate($provider, $subscription);
        if ($template === null) {
            // FUN-410-38: ohne Vorlage keine Folgebestellung und keine Rechnung; sichtbar machen statt still.
            Logger::instance()->withChannel('payments')->warning('Verlängerung ohne Vorlagebestellung: keine Folgebestellung/Rechnung erzeugt.', [
                'subscription' => (int) $subscription['id'], 'provider' => $provider, 'event' => (string) ($event['event_id'] ?? ''),
            ]);
            Hooks::doAction('cms_subscription_renewal_unbilled', (int) $subscription['id'], (int) $subscription['user_id'], $provider, $event);

            return 0;
        }
        $copy = array_intersect_key($template, array_flip([
            'user_id', 'plan_id', 'customer_name', 'customer_email', 'amount', 'tax_amount', 'total_amount', 'currency',
            'payment_method', 'billing_cycle', 'contact_data', 'forename', 'lastname', 'company', 'email', 'phone',
            'street', 'zip', 'city', 'country',
        ]));
        $expected = AbstractGateway::amountCents($template);
        $currency = strtoupper((string) ($event['currency'] ?? ''));
        if (($event['amount_cents'] !== null && (int) $event['amount_cents'] !== $expected)
            || ($currency !== '' && $currency !== AbstractGateway::currency($template))) {
            $mismatch = sprintf(
                'Verlängerung mit abweichendem Betrag: erwartet %d %s, gemeldet %s %s – Rechnung prüfen.',
                $expected,
                AbstractGateway::currency($template),
                $event['amount_cents'] === null ? '–' : (string) (int) $event['amount_cents'],
                $currency !== '' ? $currency : '–'
            );
            Logger::instance()->withChannel('payments')->warning('Verlängerung mit abweichendem Betrag.', ['subscription' => (int) $subscription['id']]);
        }
        $baseNumber = preg_replace('/-V[0-9a-f]{6}$/', '', (string) $template['order_number']);
        $id = $this->db->insert('orders', $copy + [
            'order_number' => mb_substr($baseNumber, 0, 56) . '-V' . substr(hash('sha256', (string) $event['event_id']), 0, 6),
            'status' => 'paid',
            'provider' => $provider,
            'provider_checkout_id' => mb_substr((string) $event['payment_ref'], 0, 255) ?: null,
            'payment_ref' => mb_substr((string) $event['payment_ref'], 0, 200) ?: null,
            'paid_at' => self::localTime($now),
            'notes' => 'Automatische Verlängerung',
            'created_at' => self::localTime($now),
        ]);

        return (int) $id;
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: string, error?: string}
     */
    private function renewalFailed(string $provider, array $event): array
    {
        $subscription = $this->subscriptionFor($provider, (string) $event['subscription_id']);
        if ($subscription === null) {
            return ['status' => 'failed', 'error' => 'Abo unbekannt.'];
        }
        // Release-Prüfung 4.1.0 (FUN-410-38): Hook mit der letzten Bestellung des Abos statt order_id 0, damit
        // Empfänger (Mail, Webhooks) Kunde und Paket zuordnen können; `renewal` kennzeichnet die Verlängerung.
        $template = $this->renewalTemplate($provider, $subscription);
        $orderId = $template !== null ? (int) $template['id'] : 0;
        Hooks::doAction('cms_payment_failed', $orderId, $provider, $event + ['renewal' => true, 'subscription_row_id' => (int) $subscription['id']]);

        return ['status' => 'processed', 'order_id' => $orderId];
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: string, error?: string}
     */
    private function endSubscription(string $provider, array $event): array
    {
        $subscription = $this->subscriptionFor($provider, (string) $event['subscription_id']);
        if ($subscription === null) {
            return ['status' => 'ignored'];
        }
        $this->db->update('user_subscriptions', [
            'status' => 'cancelled',
            'cancelled_at' => self::localTime(($this->clock)()),
        ], ['id' => (int) $subscription['id']]);
        Hooks::doAction('cms_subscription_ended', (int) $subscription['id'], (int) $subscription['user_id'], $provider);

        return ['status' => 'processed'];
    }

    /**
     * 4.3.0 (W4.3, AP-08 INFO-3): Der Anbieter meldet eine Zahlung für eine stornierte Bestellung. Die Bestellung bleibt
     * storniert, es wird nichts freigeschaltet; das Ereignis steht als fehlgeschlagen mit Hinweis unter *Zahlungen →
     * Ereignisse*, und nach dem Commit folgt der Alarm `payment.after_cancel:<bestellung>` (Admin-Hinweis). Die
     * Erstattung beim Anbieter bleibt Handarbeit.
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $order
     * @return array{status: string, error: string, order_id: int}
     */
    private function paidAfterCancel(string $provider, array $event, array $order): array
    {
        $orderId = (int) $order['id'];
        $this->pendingAfterCancel = [
            'order_id' => $orderId,
            'order_number' => (string) ($order['order_number'] ?? ''),
            'provider' => $provider,
            'amount_cents' => (int) ($event['amount_cents'] ?? 0),
            'currency' => (string) ($event['currency'] ?? ''),
        ];
        // Audit 4.3 REST-02: Ein Abo-Checkout legt das Abo beim Anbieter schon an (Stripe). Ohne Beenden buchte es jede
        // Periode weiter ab, ohne Leistung; beendet wird nach dem Commit (reportAfterCancel()).
        $subscriptionId = (string) ($event['subscription_id'] ?? '');
        if ($subscriptionId !== '') {
            $this->pendingAfterCancel['subscription_id'] = mb_substr($subscriptionId, 0, 255);
            $this->pendingAfterCancel['user_id'] = (int) ($order['user_id'] ?? 0);
        }

        return ['status' => 'failed', 'order_id' => $orderId, 'error' => 'Zahlung nach Storno: Bestellung bleibt storniert, Betrag beim Anbieter erstatten.'];
    }

    /** W4.3: die vorgemerkte Zahlung nach Storno melden; ein Fehler dabei ändert das Ergebnis des Ereignisses nicht. */
    private function reportAfterCancel(): void
    {
        $pending = $this->pendingAfterCancel;
        $this->pendingAfterCancel = null;
        if ($pending === null) {
            return;
        }
        $subscriptionId = (string) ($pending['subscription_id'] ?? '');
        if ($subscriptionId !== '') {
            // Gehört das Anbieter-Abo inzwischen zu einem aktiven Abo hier, bleibt es bestehen (nur melden).
            $local = $this->subscriptionFor((string) $pending['provider'], $subscriptionId);
            if ($local !== null && strtolower((string) ($local['status'] ?? '')) === 'active') {
                $pending['subscription_cancelled'] = false;
            } else {
                try {
                    $result = $this->cancelRecurring([
                        'provider' => (string) $pending['provider'],
                        'provider_subscription_id' => $subscriptionId,
                        'user_id' => (int) ($pending['user_id'] ?? 0),
                    ], false);
                    $pending['subscription_cancelled'] = !empty($result['success']);
                } catch (\Throwable $e) {
                    $pending['subscription_cancelled'] = false;
                    Logger::instance()->withChannel('payments')->warning('Anbieter-Abo nach Zahlung auf stornierte Bestellung nicht beendet.', ['order_id' => $pending['order_id'], 'exception' => $e::class]);
                }
            }
            unset($pending['user_id']);
        }
        try {
            ($this->afterCancel)($pending);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('payments')->warning('Alarm „Zahlung nach Storno“ nicht ausgelöst.', ['order_id' => $pending['order_id'], 'exception' => $e::class]);
        }
    }

    /**
     * Alarm `payment.after_cancel:<bestellung>` (warning, Quelle `payment`); vor Schema v28 nur der Log-Eintrag.
     *
     * @param array<string, int|string> $payment
     */
    public static function raiseAfterCancel(array $payment, ?\CMS\Services\Alerts\AlertService $alerts = null): \CMS\Services\Alerts\AlertOutcome
    {
        try {
            Logger::instance()->withChannel('payments')->warning('Zahlung nach Storno der Bestellung; Erstattung beim Anbieter nötig.', ['order_id' => $payment['order_id'], 'provider' => $payment['provider']]);
        } catch (\Throwable) {
            // Protokoll darf den Alarm nicht verhindern.
        }
        $alerts ??= \CMS\Services\Alerts\AlertService::instance();
        if (!$alerts->available()) {
            return \CMS\Services\Alerts\AlertOutcome::Rejected;
        }
        $amount = number_format(((int) $payment['amount_cents']) / 100, 2, ',', '.') . ' ' . $payment['currency'];
        $context = ['order_id' => $payment['order_id'], 'provider' => $payment['provider'], 'amount_cents' => $payment['amount_cents'], 'currency' => $payment['currency']];
        $subscriptionNote = '';
        if ((string) ($payment['subscription_id'] ?? '') !== '') {
            $context['subscription_id'] = (string) $payment['subscription_id'];
            $context['subscription_cancelled'] = !empty($payment['subscription_cancelled']);
            $subscriptionNote = !empty($payment['subscription_cancelled'])
                ? ' Das zugehörige Abo ' . $payment['subscription_id'] . ' wurde beim Anbieter beendet.'
                : ' Das zugehörige Abo ' . $payment['subscription_id'] . ' konnte nicht beendet werden – beim Anbieter von Hand beenden.';
        }
        return $alerts->raise(new \CMS\Services\Alerts\Alert(
            'payment.after_cancel:' . $payment['order_id'],
            'payment',
            'warning',
            'Zahlung nach Storno: Bestellung ' . ($payment['order_number'] !== '' ? $payment['order_number'] : '#' . $payment['order_id']),
            'Für die stornierte Bestellung ist eine Zahlung über ' . $amount . ' eingegangen (' . $payment['provider'] . '). Die Bestellung bleibt storniert; den Betrag beim Anbieter erstatten und den Alarm danach bestätigen.' . $subscriptionNote,
            $context
        ));
    }

    /**
     * 4.3.1 (Audit 4.3 REST-02): Der Anbieter meldet eine Verlängerung für ein Abo, das hier unbekannt oder gekündigt ist.
     *
     * @param array<string, mixed> $event
     */
    private function noteUnexpectedRenewal(string $provider, array $event, string $reason): void
    {
        $this->pendingUnexpectedRenewal = [
            'provider' => $provider,
            'subscription_id' => mb_substr((string) ($event['subscription_id'] ?? ''), 0, 255),
            'reason' => $reason,
            'amount_cents' => (int) ($event['amount_cents'] ?? 0),
            'currency' => (string) ($event['currency'] ?? ''),
        ];
    }

    private function reportUnexpectedRenewal(): void
    {
        $pending = $this->pendingUnexpectedRenewal;
        $this->pendingUnexpectedRenewal = null;
        if ($pending === null || $pending['subscription_id'] === '') {
            return;
        }
        try {
            ($this->unexpectedRenewal)($pending);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('payments')->warning('Alarm „unerwartete Verlängerung“ nicht ausgelöst.', ['provider' => $pending['provider'], 'exception' => $e::class]);
        }
    }

    /**
     * Alarm `payment.unexpected_renewal:<abo>` (warning, Quelle `payment`): Verlängerung für ein unbekanntes oder gekündigtes
     * Abo. Der Schlüssel enthält die Abo-ID in Kleinbuchstaben, der Kontext die Original-ID.
     *
     * @param array<string, int|string> $renewal
     */
    public static function raiseUnexpectedRenewal(array $renewal, ?\CMS\Services\Alerts\AlertService $alerts = null): \CMS\Services\Alerts\AlertOutcome
    {
        try {
            Logger::instance()->withChannel('payments')->warning('Verlängerung für ein unbekanntes oder gekündigtes Abo; Abo beim Anbieter beenden.', ['provider' => $renewal['provider'], 'reason' => $renewal['reason']]);
        } catch (\Throwable) {
            // Protokoll darf den Alarm nicht verhindern.
        }
        $alerts ??= \CMS\Services\Alerts\AlertService::instance();
        if (!$alerts->available()) {
            return \CMS\Services\Alerts\AlertOutcome::Rejected;
        }
        $subscriptionId = (string) $renewal['subscription_id'];
        $suffix = substr((string) preg_replace('/[^a-z0-9_.-]/u', '_', mb_strtolower($subscriptionId)), 0, 60);
        $amount = number_format(((int) $renewal['amount_cents']) / 100, 2, ',', '.') . ' ' . $renewal['currency'];

        return $alerts->raise(new \CMS\Services\Alerts\Alert(
            'payment.unexpected_renewal:' . $suffix,
            'payment',
            'warning',
            'Abbuchung ohne Abo: ' . $subscriptionId,
            'Der Zahlungsanbieter (' . $renewal['provider'] . ') hat ' . $amount . ' für das Abo ' . $subscriptionId . ' abgebucht, das hier '
                . ($renewal['reason'] === 'cancelled' ? 'gekündigt ist' : 'nicht bekannt ist') . '. Das Abo beim Anbieter beenden, die Zahlung erstatten und den Alarm danach bestätigen.',
            ['provider' => $renewal['provider'], 'subscription_id' => $subscriptionId, 'reason' => $renewal['reason'], 'amount_cents' => $renewal['amount_cents'], 'currency' => $renewal['currency']]
        ));
    }

    /** FUN-410-37: das vorgemerkte Anbieter-Abo nach dem Commit anlegen; Rückgabe: Fehlertext oder ''. */
    private function runPendingRecurring(): string
    {
        $pending = $this->pendingRecurring;
        $this->pendingRecurring = null;
        if ($pending === null) {
            return '';
        }
        [$gateway, $event, $order, $context, $rowId] = $pending;
        try {
            $result = $gateway->activateRecurring($event, $order, $context);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'error' => $e->getMessage()];
        }
        $subscriptionId = (string) ($result['subscription_id'] ?? '');
        if (!empty($result['success']) && $subscriptionId !== '' && (int) $rowId > 0) {
            $this->db->update('user_subscriptions', ['provider_subscription_id' => mb_substr($subscriptionId, 0, 255)], ['id' => (int) $rowId]);
        }

        return !empty($result['success']) ? '' : 'Automatische Verlängerung nicht eingerichtet: ' . (string) ($result['error'] ?? '');
    }

    /**
     * Release-Prüfung 4.1.0 (FUN-410-27): vollständige Erstattung oder Rückbuchung. Bestellung → `refunded`,
     * Rechnung → Stornorechnung, zugehöriges Abo endet sofort (auch beim Anbieter, damit nicht weiter abgebucht wird).
     * Seit 4.3.0 (W4.2, AP-08 INFO-4) nur, wenn die erstattete Bestellung die aktuelle Periode bezahlt hat: Gibt es eine
     * neuere bezahlte Bestellung desselben Kontos und Pakets (Verlängerung), läuft das Abo weiter. Seit 4.3.3 (Audit 4.3
     * F7-7) heißt „neuer“ später bezahlt, nicht größere ID ({@see newerPaidOrderExists()}).
     *
     * @param array<string, mixed> $event
     * @return array{status: string, error?: string, order_id?: int}
     */
    private function refund(string $provider, array $event): array
    {
        $order = null;
        $paymentRef = (string) ($event['payment_ref'] ?? '');
        if ($paymentRef !== '') {
            $order = $this->findOrder('provider = ? AND (payment_ref = ? OR provider_checkout_id = ?)', [$provider, $paymentRef, $paymentRef]);
        }
        if ($order === null) {
            $found = $this->orderForEvent($provider, $event);
            $order = $found['order'];
            if ($order === null) {
                return ['status' => 'failed', 'error' => (string) ($found['error'] ?? 'Bestellung unbekannt.')];
            }
        }
        $orderId = (int) $order['id'];
        if (!self::canTransition((string) $order['status'], 'refunded') || !$this->transition($orderId, 'refunded')) {
            return ['status' => 'ignored', 'order_id' => $orderId];
        }

        $reason = ($event['reason'] ?? '') === 'chargeback' ? 'Rückbuchung beim Zahlungsanbieter' : 'Erstattung beim Zahlungsanbieter';
        try {
            InvoiceService::getInstance()->cancelForOrder($orderId, $reason);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('payments')->warning('Stornorechnung nach Erstattung fehlgeschlagen.', ['order_id' => $orderId, 'exception' => $e->getMessage()]);
        }

        $userId = (int) ($order['user_id'] ?? 0);
        $planId = (int) ($order['plan_id'] ?? 0);
        // $order ist der Stand vor der Erstattung (paid_at, created_at unverändert).
        if ($this->newerPaidOrderExists($order)) {
            Hooks::doAction('cms_payment_refunded', $orderId, $provider, $event);

            return ['status' => 'processed', 'order_id' => $orderId, 'error' => 'Erstattung einer früheren Periode: Das Abo läuft weiter, weil eine neuere Zahlung die aktuelle Periode deckt.'];
        }
        $subscription = $userId > 0 ? $this->db->get_row(
            "SELECT * FROM {$this->prefix}user_subscriptions WHERE user_id = ? AND status = 'active' AND plan_id = ? ORDER BY id DESC LIMIT 1",
            [$userId, $planId]
        ) : null;
        if ($subscription !== null) {
            $subscription = (array) $subscription;
            if ((string) ($subscription['provider_subscription_id'] ?? '') !== '') {
                $this->cancelRecurring($subscription, false);
            }
            $this->db->update('user_subscriptions', [
                'status' => 'cancelled',
                'cancelled_at' => self::localTime(($this->clock)()),
                'end_date' => self::localTime(($this->clock)()),
                'next_billing_date' => null,
            ], ['id' => (int) $subscription['id']]);
            Hooks::doAction('cms_subscription_ended', (int) $subscription['id'], $userId, $provider);
        }
        Hooks::doAction('cms_payment_refunded', $orderId, $provider, $event);

        return ['status' => 'processed', 'order_id' => $orderId];
    }

    /**
     * Audit 4.3 F7-7: Gibt es eine später bezahlte Bestellung desselben Kontos und Pakets? „Später“ heißt nach Zahlungszeit
     * (`paid_at`, ersatzweise `created_at`), bei gleicher Zeit die größere ID. Zwei offene Bestellungen desselben Pakets können
     * in umgekehrter Reihenfolge bezahlt werden; bis 4.3.2 entschied die ID. `updated_at` zählt nicht, weil jede Änderung (auch
     * die Erstattung selbst) es neu setzt. Ohne jede Zeitangabe gilt die bisherige Regel (größere ID).
     *
     * @param array<string, mixed> $order Bestellung vor der Erstattung
     */
    private function newerPaidOrderExists(array $order): bool
    {
        $userId = (int) ($order['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        $orderId = (int) ($order['id'] ?? 0);
        $planId = (int) ($order['plan_id'] ?? 0);
        $at = trim((string) ($order['paid_at'] ?? '')) !== '' ? (string) $order['paid_at'] : trim((string) ($order['created_at'] ?? ''));
        if ($at === '') {
            return (int) $this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}orders WHERE user_id = ? AND plan_id = ? AND id > ? AND status = 'paid'",
                [$userId, $planId, $orderId]
            ) > 0;
        }

        return (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}orders WHERE user_id = ? AND plan_id = ? AND status = 'paid' AND id <> ?
             AND (COALESCE(paid_at, created_at) > ? OR (COALESCE(paid_at, created_at) = ? AND id > ?))",
            [$userId, $planId, $orderId, $at, $at, $orderId]
        ) > 0;
    }

    /**
     * Release-Prüfung 4.1.0 (FUN-410-21): wiederkehrendes Abo beim Anbieter beenden (Tarifwechsel, Kündigung,
     * Erstattung). Ohne Anbieter-Abo gibt es nichts zu tun.
     *
     * @param array<string, mixed> $subscription Zeile aus user_subscriptions
     * @return array{success: bool, error?: string}
     */
    public function cancelRecurring(array $subscription, bool $atPeriodEnd): array
    {
        $provider = (string) ($subscription['provider'] ?? '');
        $providerId = (string) ($subscription['provider_subscription_id'] ?? '');
        if ($provider === '' || $providerId === '') {
            return ['success' => true];
        }
        $gateway = $this->gateway($provider);
        if ($gateway === null || !method_exists($gateway, 'cancelRecurring')) {
            return ['success' => false, 'error' => 'Zahlungsanbieter nicht konfiguriert.'];
        }
        $context = ['at_period_end' => $atPeriodEnd];
        // Mollie braucht die Kunden-ID; sie steckt in der letzten Zahlung des Kontos bei diesem Anbieter.
        $paymentId = $this->db->get_var(
            "SELECT COALESCE(NULLIF(payment_ref, ''), provider_checkout_id) FROM {$this->prefix}orders
              WHERE user_id = ? AND provider = ? AND status IN ('paid', 'refunded') ORDER BY id DESC LIMIT 1",
            [(int) ($subscription['user_id'] ?? 0), $provider]
        );
        if (is_string($paymentId) && $paymentId !== '') {
            $context['payment_id'] = $paymentId;
        }
        $result = $gateway->cancelRecurring($providerId, $context);
        if (empty($result['success'])) {
            Logger::instance()->withChannel('payments')->warning('Abo beim Anbieter nicht beendet.', [
                'subscription_id' => (int) ($subscription['id'] ?? 0), 'provider' => $provider, 'error' => (string) ($result['error'] ?? ''),
            ]);
        }

        return $result;
    }

    /**
     * Release-Prüfung 4.1.0 (FUN-410-21): Kündigung durch das Mitglied zum Ende der bezahlten Periode. Das Abo
     * bleibt bis `end_date` aktiv; beim Anbieter wird nicht mehr verlängert.
     *
     * @return array{success: bool, message?: string, error?: string}
     */
    public function cancelMemberSubscription(int $userId): array
    {
        $row = $this->db->get_row(
            "SELECT * FROM {$this->prefix}user_subscriptions WHERE user_id = ? AND status = 'active' AND (end_date IS NULL OR end_date > ?) ORDER BY id DESC LIMIT 1",
            [$userId, self::localTime(($this->clock)())]
        );
        if ($row === null) {
            return ['success' => false, 'error' => 'Kein aktives Abo.'];
        }
        $subscription = (array) $row;
        if (!empty($subscription['cancelled_at'])) {
            return ['success' => true, 'message' => 'Das Abo ist bereits gekündigt.'];
        }
        if (empty($subscription['end_date'])) {
            return ['success' => false, 'error' => 'Dieses Paket hat keine Laufzeit und muss nicht gekündigt werden.'];
        }
        $result = $this->cancelRecurring($subscription, true);
        if (empty($result['success'])) {
            return ['success' => false, 'error' => 'Die Kündigung beim Zahlungsanbieter ist fehlgeschlagen. Bitte versuche es später erneut oder wende dich an uns.'];
        }
        $this->db->update('user_subscriptions', [
            'cancelled_at' => self::localTime(($this->clock)()),
            'next_billing_date' => null,
        ], ['id' => (int) $subscription['id']]);
        Hooks::doAction('cms_subscription_cancelled_by_member', (int) $subscription['id'], $userId);

        return ['success' => true, 'message' => 'Das Abo ist gekündigt und läuft bis zum Ende der bezahlten Periode.'];
    }

    // ── Admin ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    public function recentEvents(int $limit = 50): array
    {
        $rows = $this->db->get_results(
            "SELECT id, provider, provider_event_id, type, order_id, status, error, received_at, processed_at
             FROM {$this->prefix}payment_events ORDER BY id DESC LIMIT " . max(1, min(200, $limit))
        );

        return array_map(static fn (mixed $row): array => (array) $row, $rows);
    }

    // ── intern ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function findOrder(string $where, array $params): ?array
    {
        $row = $this->db->get_row("SELECT * FROM {$this->prefix}orders WHERE {$where} LIMIT 1", $params);

        return $row !== null ? (array) $row : null;
    }

    /** Zeitstempel der Tabelle `payment_events` (UTC). */
    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', ($this->clock)());
    }

    /**
     * Audit 4.2.0 (DB-420-02): Zeit für Spalten, die der übrige Core in Ortszeit schreibt und mit NOW() vergleicht
     * (`orders.paid_at`/`created_at`, `user_subscriptions.end_date`/`next_billing_date`/`cancelled_at`).
     */
    private static function localTime(int $timestamp): string
    {
        return date('Y-m-d H:i:s', $timestamp);
    }

    /**
     * Audit 4.2.0 (AP-10, Nachtrag 13.12.2026): Ein Deadlock in einem Folgeschritt (z. B. Rechnung in `InvoiceHooks`) rollt die
     * ganze Transaktion auf dem Server zurück; der Folgeschritt fängt den Fehler und meldet nur „nicht erstellt“. PDO kennt
     * den Abbruch erst nach der nächsten Antwort des Servers, `commit()` lief deshalb ohne Fehler, das Ereignis galt als
     * verarbeitet, die Bestellung blieb aber offen (Statuswechsel zurückgerollt). Eine Abfrage frischt den Transaktionsstatus
     * auf; ist die Transaktion weg, endet das Ereignis als interner Fehler (Antwort 500, der Anbieter wiederholt).
     */
    private static function assertTransactionAlive(\PDO $pdo): void
    {
        $pdo->query('SELECT 1')->closeCursor();
        if (!$pdo->inTransaction()) {
            throw new \RuntimeException('Transaktion wurde vom Datenbankserver abgebrochen (Deadlock oder Sperrkonflikt).');
        }
    }

    /**
     * PDO der Datenbank für die Transaktion; null, wenn keine verfügbar ist (Test-Doubles).
     */
    private function transactionPdo(): ?\PDO
    {
        try {
            $pdo = $this->db->getPdo();
        } catch (\Throwable) {
            return null;
        }

        return $pdo instanceof \PDO ? $pdo : null;
    }
}
