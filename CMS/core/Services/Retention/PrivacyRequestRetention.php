<?php
/**
 * Erledigte DSGVO-Anträge (`privacy_requests`, 4.4.4): Der Vorgang bleibt als Nachweis, die Angaben zur Person gehen.
 *
 * - Beim Löschen eines Kontos sofort (`anonymizeForUser()`); vorher verschwand der ausgeführte Löschantrag ganz und die
 *   Übersicht zeigte keinen Nachweis mehr.
 * - Sonst drei Jahre nach dem Abschluss (regelmäßige Verjährung, §§ 195, 199 BGB, ab dem Abschluss gerechnet).
 *
 * @package CMSv2\Core\Services\Retention
 */

declare(strict_types=1);

namespace CMS\Services\Retention;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

final class PrivacyRequestRetention
{
    public const DAYS = 1095;

    private const DUE = "status IN ('completed', 'rejected') AND completed_at < ? AND (email <> '' OR name IS NOT NULL OR reject_reason IS NOT NULL OR user_id IS NOT NULL)";

    public static function rule(): RetentionRule
    {
        return new RetentionRule(
            'privacy_requests',
            RetentionRule::text('retention.rule.privacy_requests', 'Erledigte DSGVO-Anträge'),
            RetentionRule::text('retention.rule.privacy_requests_desc', 'Name, E-Mail, Begründung und Kontobezug werden entfernt, Art und Zeitpunkte bleiben als Nachweis.'),
            // Die Tabelle entsteht erst mit dem ersten Antrag bzw. dem ersten Aufruf der Verwaltung.
            static fn (): int => Database::instance()->tableExists(Database::instance()->getPrefix() . 'privacy_requests') ? self::DAYS : 0,
            static fn (): int => self::countDue(),
            static fn (): int => self::anonymizeDue(),
            '/admin/data-requests',
            RetentionRule::ACTION_ANONYMIZE
        );
    }

    public static function countDue(): int
    {
        $db = Database::instance();

        return (int) $db->get_var("SELECT COUNT(*) FROM {$db->getPrefix()}privacy_requests WHERE " . self::DUE, [self::cutoff()]);
    }

    public static function anonymizeDue(): int
    {
        $db = Database::instance();

        return $db->execute(
            "UPDATE {$db->getPrefix()}privacy_requests SET email = '', name = NULL, reject_reason = NULL, user_id = NULL WHERE " . self::DUE,
            [self::cutoff()]
        )->rowCount();
    }

    /** Konto endgültig gelöscht: Löschanträge gelten als erledigt, alle Anträge verlieren die Angaben zur Person. */
    public static function anonymizeForUser(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        $db = Database::instance();
        $now = date('Y-m-d H:i:s');
        $db->execute(
            "UPDATE {$db->getPrefix()}privacy_requests
                SET status = CASE WHEN status IN ('pending', 'processing') THEN IF(type = 'deletion', 'completed', 'rejected') ELSE status END,
                    completed_at = COALESCE(completed_at, ?), email = '', name = NULL, reject_reason = NULL, user_id = NULL
              WHERE user_id = ?",
            [$now, $userId]
        );
    }

    private static function cutoff(): string
    {
        return date('Y-m-d H:i:s', time() - self::DAYS * 86400);
    }
}
