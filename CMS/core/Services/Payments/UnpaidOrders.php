<?php
/**
 * Bestellungen, die nie bezahlt wurden (4.4.6): abgebrochene, stornierte und fehlgeschlagene Käufe enthalten Name, Anschrift
 * und E-Mail-Adresse, ohne dass eine Aufbewahrungspflicht besteht. Sie gehen bei einer DSGVO-Löschung und nach der Frist der
 * Aufbewahrungsregel `orders.unpaid` (ab Werk aus).
 *
 * Nie betroffen: Bestellungen mit Zahlung (auch laut Audit-Log, siehe `neverPaid()`) oder Rechnung (auch stornierter), offene
 * Käufe auf Rechnung – die Zahlung kann noch kommen – und solche mit einem ungeklärten Zahlungsereignis (z. B. Zahlung nach
 * Storno, Erstattung steht aus).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Payments;

use CMS\Database;
use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final class UnpaidOrders
{
    public const OPTION_DAYS = 'order_unpaid_retention_days';
    /** So lange kann eine angefangene Online-Zahlung beim Anbieter noch eingehen; kürzere Fristen gibt es nicht. */
    public const MIN_DAYS = 14;
    public const MAX_DAYS = 3650;

    private const BLOCK_SIZE = 500;

    /** Frist der Aufbewahrungsregel in Tagen, 0 = aus. */
    public static function days(): int
    {
        $days = OptionStore::getInstance()->get(self::OPTION_DAYS, '0');
        $days = is_numeric($days) ? (int) $days : 0;

        return $days <= 0 ? 0 : max(self::MIN_DAYS, min(self::MAX_DAYS, $days));
    }

    /**
     * DSGVO-Löschung: unbezahlte Bestellungen des Kontos und – ohne Konto – der geprüften E-Mail-Adresse löschen. Ohne begonnene
     * Online-Zahlung sofort, sonst erst nach {@see self::MIN_DAYS} Tagen; die übrigen zählt {@see self::countOpen()}.
     */
    public static function eraseForUser(int $userId, string $email): int
    {
        [$person, $params] = self::person($userId, $email);
        if ($person === '') {
            return 0;
        }
        $condition = '(' . self::closed() . " AND COALESCE(o.provider_checkout_id, '') = '') OR " . self::abandoned();

        return self::delete("({$condition}) AND {$person}", [self::cutoff(self::MIN_DAYS), ...$params]);
    }

    /** Unbezahlte Bestellungen der Person, die noch da sind (offener Rechnungskauf, laufende Online-Zahlung, Zahlung nach Storno). */
    public static function countOpen(int $userId, string $email): int
    {
        [$person, $params] = self::person($userId, $email);
        if ($person === '') {
            return 0;
        }
        $prefix = Database::instance()->getPrefix();

        return (int) Database::instance()->get_var(
            "SELECT COUNT(*) FROM {$prefix}orders o WHERE LOWER(TRIM(o.status)) IN ('pending', 'failed', 'cancelled') AND " . self::neverPaid() . "
               AND NOT EXISTS (SELECT 1 FROM {$prefix}invoices i WHERE i.order_id = o.id) AND {$person}",
            $params
        );
    }

    /** Aufbewahrungsregel: jetzt fällige Bestellungen (Trockenlauf). */
    public static function countDue(): int
    {
        $prefix = Database::instance()->getPrefix();

        return (int) Database::instance()->get_var(
            "SELECT COUNT(*) FROM {$prefix}orders o WHERE " . self::untouched() . ' AND ' . self::abandoned(),
            [self::cutoff(self::days())]
        );
    }

    /** Aufbewahrungsregel: fällige Bestellungen in Blöcken löschen. */
    public static function prune(): int
    {
        return self::days() > 0 ? self::delete(self::abandoned(), [self::cutoff(self::days())]) : 0;
    }

    /** @param list<int|string> $params */
    private static function delete(string $condition, array $params): int
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $deleted = 0;
        do {
            $ids = array_map('intval', $db->get_col(
                "SELECT o.id FROM {$prefix}orders o WHERE " . self::untouched() . " AND ({$condition}) ORDER BY o.id LIMIT " . self::BLOCK_SIZE,
                $params
            ));
            if ($ids === []) {
                break;
            }
            // Bedingung beim Löschen erneut prüfen: Eine inzwischen eingegangene Zahlung hält die Bestellung.
            $count = $db->execute(
                "DELETE o FROM {$prefix}orders o WHERE o.id IN (" . implode(', ', $ids) . ') AND ' . self::untouched() . " AND ({$condition})",
                $params
            )->rowCount();
            $deleted += $count;
        } while ($count > 0 && count($ids) === self::BLOCK_SIZE);

        return $deleted;
    }

    /** Keine Zahlung, keine Rechnung, kein ungeklärtes Zahlungsereignis. */
    private static function untouched(): string
    {
        $prefix = Database::instance()->getPrefix();

        return self::neverPaid() . " AND COALESCE(o.payment_ref, '') = ''
            AND NOT EXISTS (SELECT 1 FROM {$prefix}invoices i WHERE i.order_id = o.id)
            AND NOT EXISTS (SELECT 1 FROM {$prefix}payment_events e WHERE e.order_id = o.id AND e.status IN ('received', 'failed'))";
    }

    /**
     * Keine Zahlungszeit und nie „bezahlt“ gewesen: Vor 4.3.3 von Hand auf „bezahlt“ gesetzte Bestellungen haben keine Zahlungszeit.
     * Wurden sie danach storniert, weiß das nur noch das Audit-Log.
     */
    private static function neverPaid(): string
    {
        $prefix = Database::instance()->getPrefix();

        return "o.paid_at IS NULL AND o.id NOT IN (SELECT a.entity_id FROM {$prefix}audit_log a WHERE a.action = 'order.status.updated'
            AND a.entity_type = 'order' AND a.entity_id IS NOT NULL AND (a.metadata LIKE '%\"from_status\":\"paid\"%' OR a.metadata LIKE '%\"to_status\":\"paid\"%'))";
    }

    private static function closed(): string
    {
        return "LOWER(TRIM(o.status)) IN ('failed', 'cancelled')";
    }

    /** Storniert, fehlgeschlagen oder als Online-Zahlung nie abgeschlossen, seit dem Zeitpunkt des ersten Parameters unverändert. */
    private static function abandoned(): string
    {
        $online = "'" . implode("', '", array_keys(PaymentService::METHOD_PROVIDER)) . "'";

        return '((' . self::closed() . " OR (LOWER(TRIM(o.status)) = 'pending' AND o.payment_method IN ({$online})))
            AND GREATEST(o.created_at, COALESCE(o.updated_at, o.created_at)) < ?)";
    }

    private static function cutoff(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    /**
     * Bestellungen der Person: über das Konto oder, wenn keines hinterlegt ist, über die Adresse. Bestellungen eines anderen
     * Kontos mit derselben Adresse bleiben außen vor.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private static function person(int $userId, string $email): array
    {
        $email = mb_strtolower(trim($email));
        $parts = [];
        $params = [];
        if ($userId > 0) {
            $parts[] = 'o.user_id = ?';
            $params[] = $userId;
        }
        if ($email !== '') {
            $parts[] = '(o.user_id IS NULL AND (LOWER(o.email) = ? OR LOWER(o.customer_email) = ?))';
            array_push($params, $email, $email);
        }

        return [$parts !== [] ? '(' . implode(' OR ', $parts) . ')' : '', $params];
    }
}
