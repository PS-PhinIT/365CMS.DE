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

    /** @return list<MembershipTerm> */
    private static function load(int $userId): array
    {
        $db = Database::instance();
        $p = $db->getPrefix();
        $terms = self::read(static fn (): array => array_map(
            static fn (object $row): MembershipTerm => new MembershipTerm(
                MembershipTerm::PLAN,
                (int) $row->plan_id,
                $row->start_date ?? $row->created_at,
                $row->end_date,
                match (true) {
                    $row->status === 'suspended' => MembershipTerm::PAUSED,
                    (int) $row->ended === 1 => MembershipTerm::GRACE,
                    $row->status === 'trial' => MembershipTerm::TRIAL,
                    default => MembershipTerm::ACTIVE,
                }
            ),
            $db->get_results(
                "SELECT us.plan_id, us.status, us.start_date, us.end_date, us.created_at, (us.end_date IS NOT NULL AND us.end_date <= NOW()) AS ended
                 FROM {$p}user_subscriptions us WHERE us.user_id = ? AND us.status IN ('active', 'trial', 'suspended') AND " . self::runningSql('us') . ' ORDER BY us.created_at DESC, us.id DESC',
                [$userId]
            ) ?: []
        ));
        $groups = self::read(static function () use ($db, $p, $userId): array {
            $groups = [];
            foreach ($db->get_results(
                "SELECT ug.id, ug.plan_id, ugm.joined_at FROM {$p}user_group_members ugm JOIN {$p}user_groups ug ON ug.id = ugm.group_id
                 WHERE ugm.user_id = ? AND ug.is_active = 1 ORDER BY ug.id",
                [$userId]
            ) ?: [] as $row) {
                $groups[] = new MembershipTerm(MembershipTerm::GROUP, (int) $row->id, $row->joined_at, null);
                if ((int) $row->plan_id > 0) {
                    $groups[] = new MembershipTerm(MembershipTerm::PLAN, (int) $row->plan_id, $row->joined_at, null, groupId: (int) $row->id);
                }
            }

            return $groups;
        });

        return [...$terms, ...$groups];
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
