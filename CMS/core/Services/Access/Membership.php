<?php
/**
 * Alle geltenden Pakete und Gruppen eines Kontos (4.6.1). Downloads, Limits und Zugriffsregeln fragen hier, damit sie gleich entscheiden.
 *
 *   Membership::forUser($userId);             // Liste mit Beginn, Ende und Zustand
 *   Membership::plans($userId);               // Nummern der Pakete mit Zugang
 *   Membership::groups($userId);              // Nummern der aktiven Gruppen
 *   Membership::account($userId);             // Registrierung des Kontos (4.6.2)
 *   Membership::accessSql('us');              // Abos mit Zugang als Bedingung in SQL (4.6.2)
 *
 * Zustände eines Abos: `active` und `trial` geben Zugang, solange die Laufzeit offen ist. `suspended` ist pausiert und gibt keinen,
 * `cancelled` und `expired` sind beendet. Den Beginn liefert `MembershipClock`.
 *
 * Karenz: Ein Abo beim Zahlungsanbieter, das niemand gekündigt hat, gilt `grace_period_days` über sein Ende hinaus weiter. Gekündigte,
 * erstattete, von Hand vergebene und per Rechnung bezahlte Abos enden mit `end_date`.
 *
 * Das Gratispaket aus `SubscriptionManager::getUserSubscription()` steht nicht in der Liste: Es ist ein Rückfall für Limits.
 *
 * Eine Abfrage je Konto und Anfrage, für Gäste keine. Schreibzugriffe auf die Tabellen verwerfen den Stand (`Database::noteWrite()`).
 * Lässt sich die Mitgliedschaft nicht lesen, hat das Konto keine. Vor dem Datenbank-Update auf v38 fehlen Beginn und Pause; der Beginn
 * wird dann aus den früheren Abos berechnet.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\SubscriptionManager;

if (!defined('ABSPATH')) {
    exit;
}

final class Membership
{
    /** @var array<int, list<MembershipTerm>> */
    private static array $terms = [];
    /** @var array<int, MembershipTerm|null> */
    private static array $accounts = [];
    /** @var array<int, list<object>> gelesene Zeilen aus preload(), bis forUser() sie auswertet */
    private static array $rows = [];

    private const ORDER = ' ORDER BY part, sort_at DESC, sort_id';

    private function __construct()
    {
    }

    /** Gelesenen Stand verwerfen. */
    public static function flush(): void
    {
        self::$terms = [];
        self::$accounts = [];
        self::$rows = [];
        SubscriptionManager::forgetSubscriptions();
    }

    /**
     * Mitgliedschaften vieler Konten mit einer Abfrage lesen (4.6.2), für Läufe im Cron. forUser() und account() antworten danach ohne weitere.
     *
     * @internal
     * @param list<int> $userIds
     */
    public static function preload(array $userIds): void
    {
        $userIds = array_values(array_filter(array_map(intval(...), $userIds), static fn (int $id): bool => $id > 0 && !isset(self::$terms[$id])));
        if ($userIds === []) {
            return;
        }
        $sql = '(' . implode(') UNION ALL (', self::parts('IN (' . implode(', ', $userIds) . ')')) . ')';
        self::$rows = array_fill_keys($userIds, []) + self::$rows;
        foreach (Database::instance()->get_results($sql . self::ORDER) ?: [] as $row) {
            self::$rows[(int) $row->owner][] = $row;
        }
    }

    /**
     * Mitgliedschaften des Kontos. Der Filter `cms_membership_terms` (4.6.2) ergänzt eigene; was kein `MembershipTerm` ist, fällt weg.
     *
     * @return list<MembershipTerm> auch pausierte; `grantsAccess()` sagt, ob der Eintrag Zugang gibt
     */
    public static function forUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        if (!isset(self::$terms[$userId])) {
            $terms = self::load($userId);
            $filtered = Hooks::applyFilters('cms_membership_terms', $terms, $userId);
            self::$terms[$userId] = is_array($filtered) ? array_values(array_filter($filtered, static fn (mixed $term): bool => $term instanceof MembershipTerm)) : $terms;
        }

        return self::$terms[$userId];
    }

    /** Das Konto selbst mit dem Zeitpunkt der Registrierung (4.6.2), für Regeln mit „angemeldet“. Null ohne Konto. */
    public static function account(int $userId): ?MembershipTerm
    {
        self::forUser($userId);

        return self::$accounts[$userId] ?? null;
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

    /** Bedingung „gibt Zugang“ für `user_subscriptions` samt Status (4.6.2): aktiv oder Testphase, Laufzeit offen oder in der Karenz. */
    public static function accessSql(string $alias, ?int $graceDays = null): string
    {
        return "({$alias}.status IN ('active', 'trial') AND " . self::runningSql($alias, $graceDays) . ')';
    }

    /**
     * Rang für `ORDER BY … DESC`, wenn mehrere Abos Zugang geben (4.6.2): bezahlt vor Testphase vor Preis 0 (K462-04).
     */
    public static function rankSql(string $alias, string $plan): string
    {
        return "CASE WHEN {$alias}.status = 'trial' THEN 1 WHEN COALESCE({$plan}.price_monthly, 0) > 0 OR COALESCE({$plan}.price_yearly, 0) > 0 THEN 2 ELSE 0 END";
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
     * Abos, Gruppen und Registrierung in einer Abfrage. Scheitert sie, zählt jeder Teil für sich: Fehlende Gruppen nehmen niemandem das Abo.
     *
     * @return list<MembershipTerm>
     */
    private static function load(int $userId): array
    {
        if (isset(self::$rows[$userId])) {
            $rows = self::$rows[$userId];
            unset(self::$rows[$userId]);

            return self::evaluate($userId, $rows);
        }
        $parts = [];
        try {
            $parts = self::parts();

            return self::terms($userId, '(' . implode(') UNION ALL (', $parts) . ')', 3);
        } catch (\Throwable) {
            self::$accounts[$userId] = null;

            return array_merge(...array_map(static fn (string $part): array => self::read(static fn (): array => self::terms($userId, $part, 1)), $parts));
        }
    }

    /**
     * Zeilen für terms(), je Teil mit einem Platzhalter für das Konto. Beendete Abos sind dabei, weil der Beginn von ihnen abhängt.
     *
     * @param string $match Vergleich mit der Nummer des Kontos
     * @return array{string, string, string} Abos, Gruppen, Konto
     */
    private static function parts(string $match = '= ?'): array
    {
        $db = Database::instance();
        $p = $db->getPrefix();
        // Große Tabellen bekommen die Spalten von v38 erst im Datenbank-Update. Die Antwort ist über Anfragen hinweg gemerkt.
        $column = static fn (string $table, string $alias, string $name): string => $db->columnExists($p . $table, $name) ? $alias . '.' . $name : 'NULL';
        $since = $column('user_subscriptions', 'us', 'access_since');
        $paused = $column('user_subscriptions', 'us', 'paused_at');
        $assigned = $column('user_groups', 'ug', 'plan_since');

        return [
            "SELECT 0 AS part, us.user_id AS owner, us.created_at AS sort_at, -CAST(us.id AS SIGNED) AS sort_id, us.plan_id AS item_id, us.status, us.start_date, us.end_date, us.cancelled_at,
                {$since} AS access_since, {$paused} AS paused_at, (us.end_date IS NOT NULL AND us.end_date <= NOW()) AS ended, " . self::runningSql('us') . ' AS running,
                ' . MembershipClock::paidSql('us', 'sp') . " AS paid, 0 AS group_plan, UNIX_TIMESTAMP(us.created_at) AS stamp
             FROM {$p}user_subscriptions us LEFT JOIN {$p}subscription_plans sp ON sp.id = us.plan_id WHERE us.user_id {$match}",
            "SELECT 1 AS part, ugm.user_id AS owner, NULL AS sort_at, CAST(ug.id AS SIGNED) AS sort_id, ug.id AS item_id, '' AS status, {$assigned} AS start_date, NULL AS end_date, NULL AS cancelled_at,
                NULL AS access_since, NULL AS paused_at, 0 AS ended, 1 AS running, NULL AS paid, ug.plan_id AS group_plan, UNIX_TIMESTAMP(ugm.joined_at) AS stamp
             FROM {$p}user_group_members ugm JOIN {$p}user_groups ug ON ug.id = ugm.group_id WHERE ugm.user_id {$match} AND ug.is_active = 1",
            "SELECT 2 AS part, u.id AS owner, NULL AS sort_at, 0 AS sort_id, u.id AS item_id, '' AS status, NULL AS start_date, NULL AS end_date, NULL AS cancelled_at,
                NULL AS access_since, NULL AS paused_at, 0 AS ended, 1 AS running, NULL AS paid, 0 AS group_plan, UNIX_TIMESTAMP(u.created_at) AS stamp
             FROM {$p}users u WHERE u.id {$match}",
        ];
    }

    /**
     * @param int $parts Zahl der Platzhalter für das Konto
     * @return list<MembershipTerm>
     */
    private static function terms(int $userId, string $sql, int $parts): array
    {
        return self::evaluate($userId, Database::instance()->get_results($sql . self::ORDER, array_fill(0, $parts, $userId)) ?: []);
    }

    /**
     * @param list<object> $rows Zeilen eines Kontos aus parts(), sortiert nach ORDER
     * @return list<MembershipTerm>
     */
    private static function evaluate(int $userId, array $rows): array
    {
        $terms = [];
        $starts = null;
        foreach ($rows as $row) {
            // Zeitstempel rechnet PHP um: In SQL gälte für alle Zeilen der heutige Abstand zu UTC, auch für die andere Hälfte des Jahres.
            $stamp = (int) $row->stamp > 0 ? date('Y-m-d H:i:s', (int) $row->stamp) : null;
            if ((int) $row->part === 2) {
                self::$accounts[$userId] = new MembershipTerm(MembershipTerm::ACCOUNT, (int) $row->item_id, $stamp, null);
                continue;
            }
            if ((int) $row->part === 0) {
                $paused = $row->status === 'suspended' ? MembershipClock::date($row->paused_at) : null;
                // In einer Pause steht die Laufzeit: Ihr altes Ende zählt nicht.
                if (!in_array($row->status, ['active', 'trial', 'suspended'], true) || ((int) $row->running !== 1 && $paused === null)) {
                    continue;
                }
                $starts ??= self::starts($rows);
                $terms[] = new MembershipTerm(MembershipTerm::PLAN, (int) $row->item_id, $starts[-(int) $row->sort_id] ?? $stamp, $row->end_date, match (true) {
                    $row->status === 'suspended' => MembershipTerm::PAUSED,
                    (int) $row->ended === 1 => MembershipTerm::GRACE,
                    $row->status === 'trial' => MembershipTerm::TRIAL,
                    default => MembershipTerm::ACTIVE,
                }, subscriptionId: -(int) $row->sort_id, pausedAt: $paused);
                continue;
            }
            $terms[] = new MembershipTerm(MembershipTerm::GROUP, (int) $row->item_id, $stamp, null);
            if ((int) $row->group_plan > 0) {
                $assigned = MembershipClock::date($row->start_date);
                $terms[] = new MembershipTerm(MembershipTerm::PLAN, (int) $row->group_plan, $assigned !== null && ($stamp === null || $assigned > $stamp) ? $assigned : $stamp, null, groupId: (int) $row->item_id);
            }
        }

        return $terms;
    }

    /**
     * @param list<object> $rows
     * @return array<int, string|null>
     */
    private static function starts(array $rows): array
    {
        $own = [];
        foreach ($rows as $row) {
            if ((int) $row->part === 0) {
                $own[] = (object) ['id' => -(int) $row->sort_id, 'plan_id' => (int) $row->item_id, 'status' => $row->status, 'start_date' => $row->start_date, 'end_date' => $row->end_date,
                    'cancelled_at' => $row->cancelled_at, 'access_since' => $row->access_since, 'paused_at' => $row->paused_at, 'paid' => $row->paid];
            }
        }

        return MembershipClock::starts($own);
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
