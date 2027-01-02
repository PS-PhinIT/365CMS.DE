<?php
/**
 * Alle geltenden Pakete und Gruppen eines Kontos (4.6.1). Downloads, Limits und Zugriffsregeln fragen hier, damit sie gleich entscheiden.
 *
 *   Membership::forUser($userId);             // Liste mit Beginn, Ende und Zustand
 *   Membership::plans($userId);               // Nummern der Pakete mit Zugang
 *   Membership::groups($userId);              // Nummern der aktiven Gruppen
 *
 * Karenz: Ein Abo beim Zahlungsanbieter, das niemand gekündigt hat, gilt `grace_period_days` über sein Ende hinaus weiter. Gekündigte,
 * erstattete, von Hand vergebene und per Rechnung bezahlte Abos enden mit `end_date`.
 *
 * Das Gratispaket aus `SubscriptionManager::getUserSubscription()` steht nicht in der Liste: Es ist ein Rückfall für Limits.
 *
 * Zwei Abfragen je Konto und Anfrage, für Gäste keine. Schreibzugriffe auf die Tabellen verwerfen den Stand (`Database::noteWrite()`).
 * Lässt sich die Mitgliedschaft nicht lesen, hat das Konto keine.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Logger;
use CMS\SubscriptionManager;

if (!defined('ABSPATH')) {
    exit;
}

final class Membership
{
    /** @var array<int, list<MembershipTerm>> */
    private static array $terms = [];

    private function __construct()
    {
    }

    /** Gelesenen Stand verwerfen. */
    public static function flush(): void
    {
        self::$terms = [];
    }

    /** @return list<MembershipTerm> auch pausierte; `grantsAccess()` sagt, ob der Eintrag Zugang gibt */
    public static function forUser(int $userId): array
    {
        return $userId > 0 ? self::$terms[$userId] ??= self::load($userId) : [];
    }

    /** @return list<int> Pakete mit Zugang, aus Abos und aktiven Gruppen */
    public static function plans(int $userId): array
    {
        return self::ids($userId, MembershipTerm::PLAN);
    }

    /** @return list<int> aktive Gruppen des Kontos */
    public static function groups(int $userId): array
    {
        return self::ids($userId, MembershipTerm::GROUP);
    }

    /**
     * Bedingung „Laufzeit offen oder in der Karenz“ für `user_subscriptions`, ohne Platzhalter. Der Status gehört nicht dazu.
     */
    public static function runningSql(string $alias, ?int $graceDays = null): string
    {
        $graceDays ??= self::graceDays();

        return "({$alias}.end_date IS NULL OR {$alias}.end_date > NOW()" . ($graceDays > 0 ? ' OR ' . self::graceSql($alias, $graceDays) : '') . ')';
    }

    private static function graceSql(string $alias, int $graceDays): string
    {
        return "({$alias}.provider_subscription_id IS NOT NULL AND {$alias}.provider_subscription_id <> '' AND {$alias}.cancelled_at IS NULL"
            . " AND {$alias}.end_date > DATE_SUB(NOW(), INTERVAL {$graceDays} DAY))";
    }

    private static function graceDays(): int
    {
        return (int) SubscriptionManager::instance()->getRenewalSettings()['grace_period_days'];
    }

    /** @return list<int> */
    private static function ids(int $userId, string $kind): array
    {
        $ids = [];
        foreach (self::forUser($userId) as $term) {
            if ($term->kind === $kind && $term->id > 0 && $term->grantsAccess()) {
                $ids[$term->id] = $term->id;
            }
        }

        return array_values($ids);
    }

    /**
     * Abos und Gruppen in einer Abfrage. Scheitert sie, zählt jeder Teil für sich: Fehlende Gruppen nehmen niemandem das Abo.
     *
     * @return list<MembershipTerm>
     */
    private static function load(int $userId): array
    {
        $p = Database::instance()->getPrefix();
        $plans = "SELECT 0 AS part, us.created_at AS sort_at, -CAST(us.id AS SIGNED) AS sort_id, us.plan_id AS item_id, us.status, COALESCE(us.start_date, us.created_at) AS start_date, us.end_date,
                (us.end_date IS NOT NULL AND us.end_date <= NOW()) AS ended, 0 AS group_plan
             FROM {$p}user_subscriptions us WHERE us.user_id = ? AND us.status IN ('active', 'trial', 'suspended') AND " . self::runningSql('us');
        $groups = "SELECT 1 AS part, NULL AS sort_at, CAST(ug.id AS SIGNED) AS sort_id, ug.id AS item_id, '' AS status, ugm.joined_at AS start_date, NULL AS end_date, 0 AS ended, ug.plan_id AS group_plan
             FROM {$p}user_group_members ugm JOIN {$p}user_groups ug ON ug.id = ugm.group_id WHERE ugm.user_id = ? AND ug.is_active = 1";
        try {
            return self::terms("({$plans}) UNION ALL ({$groups})", [$userId, $userId]);
        } catch (\Throwable) {
            return [...self::read(static fn (): array => self::terms($plans, [$userId])), ...self::read(static fn (): array => self::terms($groups, [$userId]))];
        }
    }

    /**
     * @param list<int> $params
     * @return list<MembershipTerm>
     */
    private static function terms(string $sql, array $params): array
    {
        $terms = [];
        foreach (Database::instance()->get_results($sql . ' ORDER BY part, sort_at DESC, sort_id', $params) ?: [] as $row) {
            if ((int) $row->part === 0) {
                $terms[] = new MembershipTerm(MembershipTerm::PLAN, (int) $row->item_id, $row->start_date, $row->end_date, match (true) {
                    $row->status === 'suspended' => MembershipTerm::PAUSED,
                    (int) $row->ended === 1 => MembershipTerm::GRACE,
                    $row->status === 'trial' => MembershipTerm::TRIAL,
                    default => MembershipTerm::ACTIVE,
                });
                continue;
            }
            $terms[] = new MembershipTerm(MembershipTerm::GROUP, (int) $row->item_id, $row->start_date, null);
            if ((int) $row->group_plan > 0) {
                $terms[] = new MembershipTerm(MembershipTerm::PLAN, (int) $row->group_plan, $row->start_date, null, groupId: (int) $row->item_id);
            }
        }

        return $terms;
    }

    /**
     * @param \Closure(): list<MembershipTerm> $query
     * @return list<MembershipTerm>
     */
    private static function read(\Closure $query): array
    {
        try {
            return $query();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('access')->warning('Mitgliedschaft nicht lesbar, das Konto erhält keinen Zugang darüber.', ['exception' => $e->getMessage()]);

            return [];
        }
    }
}
