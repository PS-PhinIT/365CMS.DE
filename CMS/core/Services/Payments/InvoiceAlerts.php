<?php
/**
 * Alarme zu Rechnungen (4.6.0): Scheitert die Automatik, soll das niemand erst im Protokoll entdecken.
 *
 * | Schlüssel | Auslöser | Entwarnung |
 * |---|---|---|
 * | `payment.invoice_failed:<bestellung>` | Zahlung oder Verlängerung ohne Rechnung, nur bei eingeschalteter E-Rechnung | Rechnung erstellt oder Zahlung erstattet |
 * | `payment.cancellation_failed:<bestellung>` | Erstattung beim Anbieter, Storno-Rechnung nicht erstellt | Storno-Rechnung erstellt |
 *
 * Beides passiert in der Transaktion des Webhooks. PaymentService hält die Alarme deshalb mit hold() bis nach dem Commit zurück (flush())
 * und verwirft sie nach einem Rollback (discard()), denn dann verarbeitet die Wiederholung des Anbieters die Zahlung neu. Texte und Angaben nennen nur die
 * Bestellung und die Namen der Felder, keine Kundendaten.
 *
 * @package CMSv2\Core\Services\Payments
 */

declare(strict_types=1);

namespace CMS\Services\Payments;

use CMS\Logger;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;

if (!defined('ABSPATH')) {
    exit;
}

final class InvoiceAlerts
{
    public const INVOICE_FAILED = 'payment.invoice_failed';
    public const CANCELLATION_FAILED = 'payment.cancellation_failed';

    /** @var array<string, Alert> Schlüssel → Alarm, wartet auf das Ende der Transaktion */
    private static array $pending = [];
    private static bool $held = false;
    /** @var (\Closure(): AlertService)|null */
    private static ?\Closure $service = null;

    private function __construct()
    {
    }

    /** Nur für Tests: Alarmdienst ersetzen, mit null zurücksetzen. */
    public static function useService(?\Closure $service): void
    {
        self::$service = $service;
        self::discard();
    }

    /** Hält neue Alarme zurück, bis flush() oder discard() folgt. */
    public static function hold(): void
    {
        self::$pending = [];
        self::$held = true;
    }

    /**
     * Alarm für eine bezahlte Bestellung ohne Rechnung.
     *
     * @param array<string, mixed> $result Antwort von InvoiceService::createForOrder(), leer nach einer Ausnahme
     */
    public static function invoiceFailed(int $orderId, array $result = []): void
    {
        self::note(
            self::INVOICE_FAILED,
            $orderId,
            'Bezahlte Bestellung ohne Rechnung: #' . $orderId,
            'Für die bezahlte Bestellung #' . $orderId . ' ist keine Rechnung entstanden. ' . self::cause($result)
                . ' Die Bestellung steht unter Abos → Rechnungen bei den bezahlten Bestellungen ohne Rechnung. Dort lässt sich die Rechnung nach der Korrektur erstellen.',
            $result
        );
    }

    /** @param array<string, mixed> $result Antwort von InvoiceService::cancelForOrder(), leer nach einer Ausnahme */
    public static function cancellationFailed(int $orderId, array $result = []): void
    {
        self::note(
            self::CANCELLATION_FAILED,
            $orderId,
            'Erstattung ohne Storno-Rechnung: Bestellung #' . $orderId,
            'Die Zahlung der Bestellung #' . $orderId . ' ist erstattet, die Rechnung aber noch gültig. ' . self::cause($result)
                . ' Die Rechnung nach der Korrektur unter Abos → Rechnungen stornieren.',
            $result
        );
    }

    /** Meldet die zurückgehaltenen Alarme, nach dem Commit. Wirft nie. */
    public static function flush(): void
    {
        self::$held = false;
        $pending = self::$pending;
        self::$pending = [];
        if ($pending === []) {
            return;
        }
        try {
            $alerts = self::service();
            if (!$alerts->available()) {
                return;
            }
            foreach ($pending as $alert) {
                $alerts->raise($alert);
            }
        } catch (\Throwable $e) {
            self::logFailure($e);
        }
    }

    /** Verwirft die zurückgehaltenen Alarme nach einem Rollback. */
    public static function discard(): void
    {
        self::$held = false;
        self::$pending = [];
    }

    /** Entwarnt einen Alarm der Bestellung; ohne offenen Alarm passiert nichts. Wirft nie. */
    public static function resolve(string $type, int $orderId, string $message): void
    {
        unset(self::$pending[$type . ':' . $orderId]);
        if ($orderId <= 0) {
            return;
        }
        try {
            $alerts = self::service();
            if ($alerts->available()) {
                $alerts->resolve($type . ':' . $orderId, $message);
            }
        } catch (\Throwable $e) {
            self::logFailure($e);
        }
    }

    /** @param array<string, mixed> $result */
    private static function note(string $type, int $orderId, string $title, string $message, array $result): void
    {
        $context = ['order_id' => $orderId];
        if (($result['missing'] ?? []) !== []) {
            $context['missing'] = array_values((array) $result['missing']);
        }
        self::$pending[$type . ':' . $orderId] = new Alert($type . ':' . $orderId, 'payment', 'warning', $title, $message, $context);
        if (!self::$held) {
            self::flush();
        }
    }

    /** Ohne Liste der Angaben nur ein Verweis: Fehlertexte können Pfade enthalten. */
    private static function cause(array $result): string
    {
        $missing = array_map('strval', (array) ($result['missing'] ?? []));

        return $missing !== []
            ? 'Es fehlt oder ist ungültig: ' . mb_substr(implode(', ', $missing), 0, 1000) . '.'
            : 'Der Grund steht im Protokoll „invoices“.';
    }

    private static function service(): AlertService
    {
        return self::$service !== null ? (self::$service)() : AlertService::instance();
    }

    private static function logFailure(\Throwable $e): void
    {
        try {
            Logger::instance()->withChannel('invoices')->warning('Alarm zur Rechnung nicht verarbeitet.', ['exception' => $e::class]);
        } catch (\Throwable) {
            // Ein Fehler im Protokoll darf die Zahlung nicht aufhalten.
        }
    }
}
