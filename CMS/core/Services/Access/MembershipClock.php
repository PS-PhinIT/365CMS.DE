<?php
/**
 * Uhr der Mitgliedschaft (4.6.2): seit wann ein Abo für Inhalte zählt, die erst ab einem bestimmten Tag offen sind.
 *
 *   MembershipClock::beginFor($userId, $planId);        // Wert für `access_since` einer neuen Zeile, die jetzt beginnt
 *   MembershipClock::forSubscription($row);             // Beginn einer vorhandenen Zeile
 *   MembershipClock::starts($rows);                     // Beginn aller Zeilen eines Kontos, ohne Abfrage
 *
 * Regeln: Bezahlte Abos und Testphasen eines Kontos bilden eine Kette. Folgt eines direkt auf das andere, läuft die Uhr weiter. Liegt eine
 * Lücke dazwischen, zählen die genutzten Tage, die Lücke nicht. Pakete zum Preis 0 haben eine eigene Kette, ein Kauf danach beginnt neu.
 * Mit der Einstellung RESTART_OPTION beginnt die Uhr bei jedem Wechsel in ein anderes Paket neu; frühere Wechsel ändert sie nicht mehr.
 *
 * Steht `access_since` in der Zeile, gilt der Wert. NULL (Zeilen von vor 4.6.2) wird aus den früheren Zeilen berechnet; gespeichert wird
 * das erst beim nächsten Ereignis, nie beim Lesen.
 *
 * Gerechnet wird in Ortszeit ohne Zeitumstellung: Ein Tag bleibt ein Kalendertag.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Services\OptionStore;
use CMS\SubscriptionManager;

if (!defined('ABSPATH')) {
    exit;
}

final class MembershipClock
{
    /** Einstellung „Beim Paketwechsel neu beginnen“; ab Werk aus. */
    public const RESTART_OPTION = 'subscription_clock_restart_on_change';

    private function __construct()
    {
    }

    /**
     * Spalten für starts(): Zeile samt `paid` (1 bezahlt oder Testphase, 0 Preis 0, NULL ohne Paket).
     */
    public static function paidSql(string $alias, string $plan): string
    {
        return "CASE WHEN {$alias}.status = 'trial' THEN 1 WHEN {$plan}.id IS NULL THEN NULL WHEN COALESCE({$plan}.price_monthly, 0) > 0 OR COALESCE({$plan}.price_yearly, 0) > 0 THEN 1 ELSE 0 END";
    }

    /**
     * Beginn für eine Zeile, die zu `$now` mit diesem Paket entsteht. Vor dem Beenden der alten Zeile aufrufen: Danach ist ihre Karenz
     * nicht mehr zu erkennen.
     *
     * @param string|null $now `Y-m-d H:i:s` in Ortszeit
     * @param bool $trial Testphase; zählt auch bei einem Paket ohne Preis als bezahlt
     */
    public static function beginFor(int $userId, int $planId, ?string $now = null, bool $trial = false): string
    {
        $now ??= date('Y-m-d H:i:s');
        $db = Database::instance();
        $rows = self::rows($userId);
        if ($trial) {
            $paid = 1;
        } else {
            $plan = $db->get_row("SELECT (COALESCE(price_monthly, 0) > 0 OR COALESCE(price_yearly, 0) > 0) AS paid FROM {$db->getPrefix()}subscription_plans WHERE id = ?", [$planId]);
            $paid = $plan !== null ? (int) $plan->paid : null;
        }
        $last = null;
        foreach ($rows as $row) {
            if (self::inGrace($row, $now)) {
                $row->end_date = $now; // Die Karenz gab Zugang, also keine Lücke.
            }
            if ($row->paid !== null && (int) $row->paid === $paid && ($last === null || [$row->start_date, (int) $row->id] > [$last->start_date, (int) $last->id])) {
                $last = $row;
            }
        }
        if ($last !== null && (int) $last->plan_id !== $planId && OptionStore::getInstance()->get(self::RESTART_OPTION) === '1') {
            return $now;
        }
        $new = ['id' => PHP_INT_MAX, 'plan_id' => $planId, 'status' => 'active', 'start_date' => $now, 'end_date' => null, 'cancelled_at' => null, 'access_since' => null, 'paused_at' => null, 'paid' => $paid];

        return self::starts([...$rows, (object) $new])[PHP_INT_MAX];
    }

    /**
     * Beginn einer vorhandenen Zeile aus `user_subscriptions`: der gespeicherte Wert, sonst aus den früheren Zeilen des Kontos.
     *
     * @param array<string, mixed> $row mindestens `id`, `user_id`, `start_date`
     */
    public static function forSubscription(array $row): ?string
    {
        $stored = self::date($row['access_since'] ?? null);

        return $stored ?? self::starts(self::rows((int) $row['user_id']))[(int) $row['id']] ?? self::date($row['start_date'] ?? null);
    }

    /**
     * Spalten, die eine Verlängerung zusätzlich schreibt: den bisher nur berechneten Beginn und das Ende einer Pause. Leer ohne die Spalten.
     *
     * Kommt sie erst nach Laufzeit und Karenz, war der Zugang zu. Diese Lücke zählt nicht, der Beginn rückt um sie nach hinten, wie bei
     * einem neuen Kauf (beginFor()).
     *
     * @param array<string, mixed> $row vollständige Zeile
     * @return array<string, string|null>
     */
    public static function onRenewal(array $row, ?string $now = null): array
    {
        if (!array_key_exists('access_since', $row)) {
            return [];
        }
        $now ??= date('Y-m-d H:i:s');
        $since = self::forSubscription($row);
        $changes = [];
        $paused = self::date($row['paused_at'] ?? null);
        $end = self::date($row['end_date'] ?? null);
        if ($paused !== null) {
            $changes = ['access_since' => $since !== null ? self::move($since, $paused, $now) : null, 'paused_at' => null];
        } elseif ($since !== null && $end !== null && $end < $now && !self::inGrace((object) $row, $now)) {
            $changes = ['access_since' => self::move($since, $end, $now)];
        } elseif (self::date($row['access_since']) === null && $since !== null) {
            $changes = ['access_since' => $since];
        }

        return $changes;
    }

    /**
     * Beginn je Zeile, aus gespeicherten Werten und der Kette.
     *
     * @param list<object> $rows alle Zeilen eines Kontos mit `id`, `plan_id`, `status`, `start_date`, `end_date`, `cancelled_at`, `paid`,
     *                           dazu `access_since` und `paused_at`, falls vorhanden
     * @return array<int, string|null> Nummer der Zeile => `Y-m-d H:i:s`
     */
    public static function starts(array $rows): array
    {
        $order = [];
        foreach ($rows as $row) {
            $order[] = [self::seconds(self::date($row->start_date ?? null)), (int) $row->id, $row];
        }
        usort($order, static fn (array $a, array $b): int => [$a[0] ?? PHP_INT_MIN, $a[1]] <=> [$b[0] ?? PHP_INT_MIN, $b[1]]);
        $chains = [];
        $starts = [];
        foreach ($order as [$start, $id, $row]) {
            $stored = self::seconds(self::date($row->access_since ?? null));
            $kind = $row->paid === null ? null : (int) $row->paid;
            if ($start === null || $kind === null) {
                $starts[$id] = self::text($stored ?? $start);
                continue;
            }
            $previous = $chains[$kind] ?? null;
            $joined = $previous !== null && ($previous['end'] === null || $previous['end'] >= $start);
            $since = match (true) {
                $stored !== null => $stored,
                $previous === null => $start,
                $joined => min($start, $previous['since']),
                // Lücke: Beginn so weit vor dem Start, wie schon genutzt wurde.
                default => $start - max(0, $previous['end'] - $previous['since']),
            };
            $end = self::actualEnd($row, $start);
            if ($joined) {
                $end = $end === null || $previous['end'] === null ? null : max($end, $previous['end']);
            }
            $chains[$kind] = ['since' => $since, 'end' => $end];
            $starts[$id] = self::text($since);
        }

        return $starts;
    }

    /**
     * Kalendertage von `$from` bis `$to`, unabhängig von der Uhrzeit und der Zeitumstellung. Negativ, wenn `$to` davor liegt.
     */
    public static function days(string $from, string $to): int
    {
        return (int) round(((int) self::seconds(substr($to, 0, 10)) - (int) self::seconds(substr($from, 0, 10))) / 86400);
    }

    /** `$value` um die Dauer zwischen `$from` und `$to` nach hinten schieben; liegt `$to` davor, bleibt er stehen. */
    public static function move(string $value, string $from, string $to): string
    {
        return (string) self::text((int) self::seconds($value) + max(0, (int) self::seconds($to) - (int) self::seconds($from)));
    }

    /** Wert aus der Datenbank oder null; auch das Nulldatum älterer Server ist keins. */
    public static function date(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' || str_starts_with($value, '0000') ? null : $value;
    }

    /**
     * Tatsächliches Ende einer Zeile in Sekunden oder null = läuft noch. `end_date` allein wäre falsch: Ein Wechsel setzt nur den Status
     * auf `cancelled` und lässt es stehen. Lässt sich das Ende nicht bestimmen, zählt die Zeile nicht.
     */
    private static function actualEnd(object $row, int $start): ?int
    {
        $ends = [
            self::seconds(self::date($row->end_date ?? null)),
            self::seconds(self::date($row->paused_at ?? null)),
            $row->status === 'cancelled' ? self::seconds(self::date($row->cancelled_at ?? null)) : null,
        ];
        $ends = array_filter($ends, static fn (?int $end): bool => $end !== null);
        if ($ends === []) {
            return self::openEnded($row) ? null : $start;
        }

        return max($start, min($ends));
    }

    private static function openEnded(object $row): bool
    {
        return !in_array($row->status, ['cancelled', 'expired'], true) && self::date($row->end_date ?? null) === null && self::date($row->paused_at ?? null) === null;
    }

    private static function inGrace(object $row, string $now): bool
    {
        $end = self::date($row->end_date ?? null);
        if ($end === null || $end > $now || !in_array($row->status, ['active', 'trial'], true) || (string) ($row->provider_subscription_id ?? '') === '' || self::date($row->cancelled_at ?? null) !== null) {
            return false;
        }

        return (int) self::seconds($now) - (int) self::seconds($end) < 86400 * (int) SubscriptionManager::instance()->getRenewalSettings()['grace_period_days'];
    }

    /** @return list<object> */
    private static function rows(int $userId): array
    {
        $db = Database::instance();
        $p = $db->getPrefix();

        return $db->get_results(
            'SELECT us.*, ' . self::paidSql('us', 'sp') . " AS paid FROM {$p}user_subscriptions us LEFT JOIN {$p}subscription_plans sp ON sp.id = us.plan_id WHERE us.user_id = ?",
            [$userId]
        );
    }

    /** Ortszeit als Zahl; UTC dient nur als Kalender ohne Zeitumstellung. */
    private static function seconds(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $seconds = strtotime($value . ' UTC');

        return $seconds === false ? null : $seconds;
    }

    private static function text(?int $seconds): ?string
    {
        return $seconds === null ? null : gmdate('Y-m-d H:i:s', $seconds);
    }
}
