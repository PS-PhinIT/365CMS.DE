<?php
/**
 * Mollie (4.1.0, Bereich 5a): Payments API (Hosted Payment Page) und Subscriptions API, ohne SDK.
 *
 * - Checkout: `POST /v2/payments` (JSON) mit Betrag als Zeichenkette (`"12.00"`), `redirectUrl`, `cancelUrl`,
 *   `webhookUrl`, `metadata.order_id`. PayPal läuft über Mollie (`method=paypal`). Für automatische Verlängerung wird
 *   zuerst ein Kunde angelegt und die erste Zahlung mit `sequenceType=first` ausgelöst (Mandat).
 * - Webhook: Mollie sendet nur `id=tr_…` und signiert nicht. Echt ist, was der Abruf `GET /v2/payments/{id}` mit dem
 *   eigenen API-Key liefert – der Körper selbst wird nie als Wahrheit genommen.
 * - Ereignis-ID: `{payment-id}:{status}` (Mollie ruft bei jedem Statuswechsel erneut auf).
 * - Nach der ersten bezahlten Zahlung: `POST /v2/customers/{id}/subscriptions` (Start = nächste Periode); Folgezahlungen
 *   tragen `subscriptionId` und werden als Verlängerung verbucht.
 *
 * @package CMSv2\Core\Services\Payments
 */

declare(strict_types=1);

namespace CMS\Services\Payments;

if (!defined('ABSPATH')) {
    exit;
}

final class MollieGateway extends AbstractGateway
{
    public const API = 'https://api.mollie.com/v2/';
    private const PAYMENT_ID = '/^tr_[A-Za-z0-9]{4,40}$/';
    private const CUSTOMER_ID = '/^cst_[A-Za-z0-9]{4,40}$/';

    /** Kunde je Zahlung (4.4.6), damit mehrere Abos eines Kontos dieselben Zahlungen nicht erneut abrufen. @var array<string, string> */
    private array $paymentCustomers = [];

    public function id(): string
    {
        return 'mollie';
    }

    /** Mollie signiert nicht; jeder Webhook fragt beim Anbieter nach (Audit 4.2.0, AP-20.5). */
    public function webhookFetchesFromProvider(): bool
    {
        return true;
    }

    public function label(): string
    {
        return 'Mollie';
    }

    public function isConfigured(): bool
    {
        return $this->settings->enabled('mollie') && $this->settings->missing('mollie') === [];
    }

    public static function formatAmount(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    public static function parseAmount(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^\d+\.\d{2}$/', $value) === 1 ? (int) round(((float) $value) * 100) : null;
    }

    public static function interval(string $interval): string
    {
        return $interval === 'year' ? '12 months' : '1 month';
    }

    public function createCheckout(array $order, array $context): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'Mollie ist nicht eingerichtet.'];
        }
        $orderId = (int) ($order['id'] ?? 0);
        $recurring = in_array((string) ($context['interval'] ?? ''), ['month', 'year'], true);
        $body = [
            'amount' => ['currency' => self::currency($order), 'value' => self::formatAmount(self::amountCents($order))],
            'description' => mb_substr((string) ($context['description'] ?? 'Bestellung'), 0, 255),
            'redirectUrl' => (string) ($context['success_url'] ?? ''),
            'cancelUrl' => (string) ($context['cancel_url'] ?? ''),
            'webhookUrl' => (string) ($context['webhook_url'] ?? ''),
            'metadata' => ['order_id' => $orderId, 'order_number' => (string) ($order['order_number'] ?? '')],
        ];
        if (($context['method'] ?? '') === 'paypal') {
            $body['method'] = 'paypal';
        }
        $customerId = '';
        if ($recurring) {
            $customer = $this->call('POST', self::API . 'customers', (string) json_encode([
                'name' => mb_substr((string) ($order['customer_name'] ?? ''), 0, 255),
                'email' => (string) ($order['customer_email'] ?? $order['email'] ?? ''),
                'metadata' => ['order_id' => $orderId],
            ]), $this->headers());
            $customerId = (string) ($customer['data']['id'] ?? '');
            if ($customer['error'] !== '' || preg_match(self::CUSTOMER_ID, $customerId) !== 1) {
                return ['success' => false, 'error' => $customer['error'] !== '' ? $customer['error'] : 'Mollie lieferte keinen Kunden.'];
            }
            $body['customerId'] = $customerId;
            $body['sequenceType'] = 'first';
        }
        $result = $this->call('POST', self::API . 'payments', (string) json_encode($body), $this->headers());
        $id = (string) ($result['data']['id'] ?? '');
        $url = (string) ($result['data']['_links']['checkout']['href'] ?? '');
        if ($result['error'] !== '' || preg_match(self::PAYMENT_ID, $id) !== 1 || !str_starts_with($url, 'https://')) {
            return ['success' => false, 'error' => $result['error'] !== '' ? $result['error'] : 'Mollie lieferte keine Checkout-URL.'];
        }

        return ['success' => true, 'checkout_id' => $id, 'redirect_url' => $url, 'customer_id' => $customerId];
    }

    public function parseWebhook(array $headers, string $rawBody): array
    {
        parse_str($rawBody, $form);
        $id = is_string($form['id'] ?? null) ? $form['id'] : '';
        if (preg_match(self::PAYMENT_ID, $id) !== 1) {
            return ['valid' => false, 'error' => 'Unbekannte Zahlungs-ID.'];
        }
        // Audit 4.2.0 (AP-20.5): kürzeres Zeitlimit als beim Checkout (8 statt 20 s), damit ein Webhook bei langsamer
        // API keinen PHP-Worker lange hält. Nicht erreichbar, 429 oder 5xx: `retry` → Antwort 503 (INFO-6), Mollie wiederholt.
        $result = $this->call('GET', self::API . 'payments/' . rawurlencode($id), '', $this->headers(), self::WEBHOOK_LOOKUP_TIMEOUT);
        if ($result['error'] !== '' || ($result['data']['id'] ?? '') !== $id) {
            $status = (int) $result['status'];

            return [
                'valid' => false,
                'error' => $result['error'] !== '' ? $result['error'] : 'Zahlung beim Anbieter nicht gefunden.',
                'retry' => $status === 0 || $status === 429 || $status >= 500,
            ];
        }

        return ['valid' => true, 'events' => [self::mapPayment($result['data'])]];
    }

    /**
     * @param array<string, mixed> $payment
     * @return array<string, mixed>
     */
    public static function mapPayment(array $payment): array
    {
        $status = (string) ($payment['status'] ?? '');
        $subscription = is_string($payment['subscriptionId'] ?? null) ? $payment['subscriptionId'] : '';
        $kind = match ($status) {
            'paid' => $subscription !== '' ? 'renewed' : 'paid',
            'failed' => $subscription !== '' ? 'renewal_failed' : 'failed',
            'canceled', 'expired' => $subscription !== '' ? 'ignored' : 'cancelled',
            default => 'ignored',
        };
        // Release-Prüfung 4.1.0 (FUN-410-27): Mollie ruft denselben Webhook bei Erstattung und Rückbuchung auf; die
        // Zahlung bleibt `paid`, erkennbar an amountRefunded/amountChargedBack. Eigene Ereignis-ID, sonst gälte der
        // Aufruf als Wiederholung des Zahlungseingangs.
        $amount = self::parseAmount($payment['amount']['value'] ?? null);
        $refunded = self::parseAmount($payment['amountRefunded']['value'] ?? null) ?? 0;
        $chargedBack = self::parseAmount($payment['amountChargedBack']['value'] ?? null) ?? 0;
        $suffix = $status;
        if ($status === 'paid' && ($chargedBack > 0 || ($amount !== null && $amount > 0 && $refunded >= $amount))) {
            $kind = 'refunded';
            $suffix = $chargedBack > 0 ? 'chargeback' : 'refunded';
        }

        return self::event([
            'event_id' => (string) $payment['id'] . ':' . $suffix,
            'type' => 'payment.' . ($status !== '' ? $status : 'unknown'),
            'kind' => $kind,
            'order_id' => (int) ($payment['metadata']['order_id'] ?? 0),
            'checkout_id' => (string) $payment['id'],
            'subscription_id' => $subscription,
            'customer_id' => is_string($payment['customerId'] ?? null) ? $payment['customerId'] : '',
            'amount_cents' => self::parseAmount($payment['amount']['value'] ?? null),
            'currency' => strtoupper((string) ($payment['amount']['currency'] ?? '')),
            'payment_ref' => (string) $payment['id'],
        ]);
    }

    public function activateRecurring(array $event, array $order, array $context): array
    {
        $customerId = (string) ($event['customer_id'] ?? '');
        if (preg_match(self::CUSTOMER_ID, $customerId) !== 1) {
            return ['success' => false, 'error' => 'Kein Mollie-Kunde für die Verlängerung.'];
        }
        $result = $this->call('POST', self::API . 'customers/' . rawurlencode($customerId) . '/subscriptions', (string) json_encode([
            'amount' => ['currency' => self::currency($order), 'value' => self::formatAmount(self::amountCents($order))],
            'interval' => self::interval((string) ($context['interval'] ?? 'month')),
            'startDate' => (string) ($context['start_date'] ?? ''),
            'description' => mb_substr((string) ($context['description'] ?? 'Abo') . ' (' . (string) ($order['order_number'] ?? '') . ')', 0, 255),
            'webhookUrl' => (string) ($context['webhook_url'] ?? ''),
            'metadata' => ['order_id' => (int) ($order['id'] ?? 0)],
        ]), $this->headers());
        $id = (string) ($result['data']['id'] ?? '');
        if ($result['error'] !== '' || !str_starts_with($id, 'sub_')) {
            return ['success' => false, 'error' => $result['error'] !== '' ? $result['error'] : 'Mollie lieferte kein Abo.'];
        }

        return ['success' => true, 'subscription_id' => $id];
    }

    /**
     * Release-Prüfung 4.1.0 (FUN-410-21): Mollie-Abo beenden. Mollie kennt nur sofortiges Beenden; die bezahlte
     * Periode bleibt im CMS über `end_date` erhalten. Die Kunden-ID kommt aus dem Kontext oder aus einer Zahlung.
     *
     * 4.4.6: Jeder Abo-Checkout legt einen eigenen Mollie-Kunden an, das Abo hängt an genau einem davon. Deshalb werden die
     * Kunden aller übergebenen Zahlungen probiert, bis einer das Abo kennt. Kennt es keiner, trägt das Ergebnis `not_found`:
     * Das Abo kann schon beendet sein, sicher ist das nicht.
     *
     * @param array<string, mixed> $context customer_id, payment_id oder payment_ids (Liste, wahrscheinlichste zuerst)
     * @return array{success: bool, error?: string, not_found?: bool}
     */
    public function cancelRecurring(string $subscriptionId, array $context = []): array
    {
        if (preg_match('/^sub_[A-Za-z0-9]{4,40}$/', $subscriptionId) !== 1) {
            return ['success' => false, 'error' => 'Unbekannte Mollie-Abo-ID.'];
        }
        $customerId = (string) ($context['customer_id'] ?? '');
        if (preg_match(self::CUSTOMER_ID, $customerId) === 1) {
            return array_diff_key($this->deleteSubscription($customerId, $subscriptionId), ['gone' => true]);
        }
        $paymentIds = is_array($context['payment_ids'] ?? null) ? $context['payment_ids'] : [$context['payment_id'] ?? ''];
        $tried = [];
        $gone = false;
        foreach ($paymentIds as $paymentId) {
            if (!is_string($paymentId) || preg_match(self::PAYMENT_ID, $paymentId) !== 1) {
                continue;
            }
            if (!isset($this->paymentCustomers[$paymentId])) {
                $payment = $this->call('GET', self::API . 'payments/' . rawurlencode($paymentId), '', $this->headers());
                if ($payment['error'] !== '' && !in_array($payment['status'], [404, 410], true)) {
                    // Anbieter gestört oder Schlüssel abgelehnt: Die übrigen Abrufe scheitern ebenso.
                    return ['success' => false, 'error' => $payment['error']];
                }
                $this->paymentCustomers[$paymentId] = is_string($payment['data']['customerId'] ?? null) ? $payment['data']['customerId'] : '';
            }
            $customerId = $this->paymentCustomers[$paymentId];
            if (preg_match(self::CUSTOMER_ID, $customerId) !== 1 || isset($tried[$customerId])) {
                continue;
            }
            $tried[$customerId] = true;
            $result = $this->deleteSubscription($customerId, $subscriptionId);
            if (empty($result['not_found']) && empty($result['gone'])) {
                return $result;
            }
            $gone = $gone || !empty($result['gone']);
        }
        if ($gone) {
            // Kein anderer Kunde kennt das Abo: Es endete mit dem bei Mollie gelöschten Kunden.
            return ['success' => true];
        }

        return $tried === []
            ? ['success' => false, 'error' => 'Mollie-Kunde zum Abo nicht gefunden.']
            : ['success' => true, 'not_found' => true];
    }

    /**
     * @return array{success: bool, error?: string, not_found?: bool, gone?: bool}
     */
    private function deleteSubscription(string $customerId, string $subscriptionId): array
    {
        $result = $this->call('DELETE', self::API . 'customers/' . rawurlencode($customerId) . '/subscriptions/' . rawurlencode($subscriptionId), '', $this->headers());
        if ($result['status'] === 404) {
            return ['success' => true, 'not_found' => true];
        }
        if ($result['status'] === 410) {
            // Der Kunde selbst ist bei Mollie gelöscht. Ob das Abo seines war, sagt die Antwort nicht.
            return ['success' => true, 'gone' => true];
        }
        // 422: Dieser Kunde kennt das Abo, es ist schon beendet.
        return $result['error'] === '' || $result['status'] === 422
            ? ['success' => true]
            : ['success' => false, 'error' => $result['error']];
    }

    protected function errorMessage(array $data): string
    {
        return is_string($data['detail'] ?? null) ? 'Mollie: ' . $data['detail'] : '';
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        return ['Authorization: Bearer ' . $this->settings->mollieKey(), 'Content-Type: application/json'];
    }
}
