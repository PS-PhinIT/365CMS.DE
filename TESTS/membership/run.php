<?php
/**
 * Mitgliedschaft mit Beginn, Ende und Pause (Release 4.6.2; K462-03, K462-04, K462-15 bis K462-18; T462-03, T462-04, T462-11, T462-14 bis
 * T462-21, T462-25). Ohne Datenbank: Kalendertage, Zeitumstellung, 29.02. und 3000 zufällige Verläufe gegen eine stundenweise Nachrechnung.
 * Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: dieselben Ereignisse über SubscriptionManager und PaymentService in einer Installation
 * (`ablaeufe.php`), jeder Zustand an allen Stellen, Gruppen, Testphase, Zahlungen.
 *
 * Die zufälligen Verläufe haben einen festen Startwert; ein Fehler lässt sich damit wiederholen.
 *
 * Aufruf: php TESTS/membership/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$repo = dirname(__DIR__, 2);
define('ABSPATH', $repo . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Access\Membership;
use CMS\Services\Access\MembershipClock;
use CMS\Services\Access\MembershipTerm;

T::$verbose = in_array('-v', $argv ?? [], true);
$row = static fn (int $id, string $start, ?string $end = null, array $values = []): object => (object) ($values + ['id' => $id, 'plan_id' => 1, 'status' => 'active', 'start_date' => $start, 'end_date' => $end, 'cancelled_at' => null, 'access_since' => null, 'paused_at' => null, 'paid' => 1]);

T::run('Kalendertage: Zeitzonen, Sommerzeit, 29.02. (T462-11)', static function (): void {
    $before = date_default_timezone_get();
    foreach (['Europe/Berlin', 'UTC', 'America/New_York', 'Pacific/Chatham', 'Australia/Lord_Howe', 'America/Santiago'] as $zone) {
        date_default_timezone_set($zone);
        $wrong = [];
        foreach (['2027-03-01 23:59:59', '2027-10-20 00:00:00', '2028-02-27 02:30:00', '2026-12-31 12:00:00'] as $since) {
            $term = new MembershipTerm(MembershipTerm::PLAN, 1, $since, null);
            $midnight = new DateTimeImmutable(substr($since, 0, 10));
            for ($day = 0; $day <= 60; $day++) {
                $first = $midnight->modify("+{$day} days"); // Beginn des Tages, auch wenn es 0:00 Uhr wegen der Umstellung nicht gibt.
                $last = $midnight->modify('+' . ($day + 1) . ' days')->modify('-1 second');
                $got = [$term->day($first->format('Y-m-d H:i:s')), $term->day($last->format('Y-m-d H:i:s')), $term->dateOfDay($day)];
                if ($got !== [$day, $day, $first->format('Y-m-d')]) {
                    $wrong[] = [$since, $day, $got];
                }
            }
        }
        T::same([], array_slice($wrong, 0, 3), $zone . ': jeder Tag beginnt um 0:00 Uhr Ortszeit');
    }
    date_default_timezone_set($before);
    $leap = new MembershipTerm(MembershipTerm::PLAN, 1, '2028-02-28 18:00:00', null);
    T::same(['2028-02-29', '2028-03-01', 366], [$leap->dateOfDay(1), $leap->dateOfDay(2), $leap->day('2029-02-28 00:00:00')], 'Schaltjahr');
    T::same([-1, null, null, 3], [
        (new MembershipTerm(MembershipTerm::PLAN, 1, '2027-01-02 00:00:00', null))->day('2027-01-01 23:59:59'), (new MembershipTerm(MembershipTerm::ACCOUNT, 1, null, null))->day(),
        (new MembershipTerm(MembershipTerm::ACCOUNT, 1, null, null))->dateOfDay(7),
        (new MembershipTerm(MembershipTerm::PLAN, 1, '2027-01-01 10:00:00', null, MembershipTerm::PAUSED, pausedAt: '2027-01-04 08:00:00'))->day('2027-05-01 10:00:00'),
    ], 'künftiger Beginn negativ, unbekannter null, in der Pause steht der Tag');
    T::same('2027-03-29 02:30:00', MembershipClock::move('2027-03-26 02:30:00', '2027-03-27 12:00:00', '2027-03-30 12:00:00'), 'Verschieben über die Umstellung behält die Uhrzeit');
    T::same('2027-03-26 02:30:00', MembershipClock::move('2027-03-26 02:30:00', '2027-03-27 12:00:00', '2027-03-20 12:00:00'), 'eine zurückgestellte Uhr verschiebt nichts nach vorn');
});

T::run('Beginn aus der Kette der Zeilen', static function () use ($row): void {
    $last = static fn (object ...$rows): ?string => MembershipClock::starts(array_values($rows))[end($rows)->id];
    T::same('2026-01-01 10:00:00', $last($row(1, '2026-01-01 10:00:00', '2027-01-01 10:00:00', ['status' => 'cancelled', 'cancelled_at' => '2026-12-28 09:00:00']), $row(2, '2026-12-28 09:00:00', '2027-12-28 09:00:00')), 'T462-17 zweite Zuweisung nach einem Jahr: Die Uhr läuft weiter');
    T::same('2026-03-02 10:00:00', $last($row(1, '2026-01-01 10:00:00', '2026-02-10 10:00:00'), $row(2, '2026-04-11 10:00:00')), 'Lücke von 60 Tagen: Die 40 genutzten zählen');
    T::same('2026-02-25 10:00:00', $last($row(1, '2026-01-01 10:00:00', '2026-06-01 10:00:00', ['status' => 'cancelled', 'cancelled_at' => '2026-01-05 10:00:00']), $row(2, '2026-03-01 10:00:00')), 'vorzeitig beendet: `end_date` in der Zukunft zählt nicht');
    T::same('2026-05-01 10:00:00', $last($row(1, '2025-05-01 10:00:00', '2026-05-01 10:00:00', ['paid' => 0]), $row(2, '2026-05-01 10:00:00')), 'T462-15 vom Gratispaket zum Kauf: neu');
    T::same('2026-01-01 10:00:00', $last($row(1, '2026-01-01 10:00:00', '2026-01-15 10:00:00', ['status' => 'cancelled', 'cancelled_at' => '2026-01-10 10:00:00']), $row(2, '2026-01-10 10:00:00', null, ['plan_id' => 2])), 'aus der Testphase ins bezahlte Paket: weiter');
    T::same('2026-03-06 10:00:00', $last($row(1, '2026-01-01 10:00:00', '2026-01-11 10:00:00'), $row(2, '2026-02-01 10:00:00', '2026-02-18 10:00:00'), $row(3, '2026-04-02 10:00:00')), 'mehrere Lücken: 10 + 17 Tage');
    T::same('2026-03-28 10:00:00', $last($row(1, '2026-01-01 10:00:00', null, ['status' => 'suspended', 'paused_at' => '2026-01-06 10:00:00']), $row(2, '2026-04-02 10:00:00')), 'neues Paket nach einer Pause: Die Pause zählt nicht');
    T::same('2026-02-20 10:00:00', $last($row(1, '2026-01-01 10:00:00', '2026-03-01 10:00:00', ['access_since' => '2026-02-20 10:00:00']), $row(2, '2026-03-01 10:00:00')), 'ein gespeicherter Beginn gilt auch für die nächste Zeile');
    T::same('2026-04-01 00:00:00', $last($row(1, '2026-01-01 10:00:00', '2026-03-01 10:00:00'), $row(2, '2026-03-01 10:00:00', null, ['access_since' => '2026-04-01 00:00:00'])), 'gespeichert geht vor berechnet');
    T::same('2026-02-01 10:00:00', $last($row(1, '2026-01-01 10:00:00', null, ['status' => 'cancelled']), $row(2, '2026-02-01 10:00:00')), 'beendet ohne Datum: zählt nicht');
    T::same('2026-02-01 10:00:00', $last($row(1, '2026-01-01 10:00:00', '2026-02-01 10:00:00', ['paid' => null]), $row(2, '2026-02-01 10:00:00')), 'gelöschtes Paket: zählt nicht');
    T::same('2026-01-01 10:00:00', $last($row(1, '2026-01-01 10:00:00', '2026-06-01 10:00:00'), $row(2, '2026-02-01 10:00:00', '2026-03-01 10:00:00'), $row(3, '2026-05-01 10:00:00')), 'überlappende Zeilen: das spätere Ende');
    T::same([2 => '2026-01-01 10:00:00', 7 => '2026-01-01 10:00:00'], (static function (array $all): array { ksort($all); return $all; })(MembershipClock::starts([$row(7, '2026-02-01 10:00:00'), $row(2, '2026-01-01 10:00:00', '2026-02-01 10:00:00')])), 'die Reihenfolge der Zeilen ist egal');
    T::same([3 => null], MembershipClock::starts([$row(3, '0000-00-00 00:00:00')]), 'ohne lesbares Datum unbekannt');
});

T::run('3000 zufällige Verläufe ohne gespeicherten Beginn', static function () use ($row): void {
    $random = new Random\Randomizer(new Random\Engine\Mt19937(46211));
    $base = (int) strtotime('2025-01-01 00:00:00 UTC');
    $at = static fn (int $hour): string => gmdate('Y-m-d H:i:s', $base + $hour * 3600);
    $wrong = [];
    $checked = 0;
    for ($run = 0; $run < 3000; $run++) {
        $rows = [];
        $used = [0 => 0, 1 => 0]; // genutzte Stunden: Preis 0, bezahlt
        $open = null;             // Index der laufenden Zeile
        $hour = 0;
        for ($step = $random->getInt(2, 9); $step > 0; $step--) {
            for ($i = $random->getInt(1, 24 * 40); $i > 0; $i--, $hour++) {
                if ($open !== null && ($rows[$open]->endHour === null || $hour < $rows[$open]->endHour)) {
                    $used[$rows[$open]->paid]++;
                }
            }
            $running = $open !== null && ($rows[$open]->endHour === null || $hour < $rows[$open]->endHour);
            if ($running && $random->getInt(1, 4) === 1) { // beendet, die Laufzeit bleibt manchmal stehen
                $rows[$open]->status = 'cancelled';
                $rows[$open]->cancelled_at = $at($hour);
                $rows[$open]->end_date = $random->getInt(0, 1) === 1 ? $at($hour) : $rows[$open]->end_date;
                $open = null;
                continue;
            }
            if ($open !== null) {
                $rows[$open]->status = $running ? 'cancelled' : $random->shuffleArray(['cancelled', 'expired', 'active'])[0];
                $rows[$open]->cancelled_at = $rows[$open]->status === 'cancelled' ? $at($hour) : null;
            }
            $length = $random->getInt(0, 5) === 0 ? null : $random->getInt(1, 24 * 60);
            $paid = $random->getInt(0, 4) === 0 ? 0 : 1;
            $open = count($rows);
            $rows[] = $row($open + 1, $at($hour), $length === null ? null : $at($hour + $length), ['paid' => $paid, 'plan_id' => $random->getInt(1, 3), 'endHour' => $length === null ? null : $hour + $length]);
            $got = MembershipClock::starts($random->shuffleArray($rows))[$open + 1];
            $expected = $at($hour - $used[$paid]);
            $checked++;
            if ($got !== $expected) {
                $wrong[] = ['lauf' => $run, 'erwartet' => $expected, 'ist' => $got, 'zeilen' => $rows];
            }
        }
    }
    T::check($checked > 9000, 'viele Zeilen geprüft', (string) $checked);
    T::same([], array_slice($wrong, 0, 1), 'Beginn = jetzt minus genutzte Zeit, je Kette');
});

T::run('Bedingungen in SQL', static function (): void {
    T::same("(us.status IN ('active', 'trial') AND " . Membership::runningSql('us', 3) . ')', Membership::accessSql('us', 3), 'Status und Laufzeit zusammen');
    T::same("(us.status IN ('active', 'trial') AND (us.end_date IS NULL OR us.end_date > NOW()))", Membership::accessSql('us', 0), 'ohne Karenz');
});

T::run('Dokumentation der Hooks', static function () use ($repo): void {
    $hooks = (string) file_get_contents($repo . '/DOC/core/HOOKS-REFERENCE.md');
    foreach (['cms_subscription_paused', 'cms_subscription_resumed', 'cms_membership_terms'] as $hook) {
        T::check(str_contains($hooks, '`' . $hook . '`'), $hook);
    }
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('membership');
$pdo = $site->pdo();
$site->request('/');
$pdo->exec('DELETE FROM cms_subscription_plans');
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, price_yearly, is_active, sort_order) VALUES (41, 'Gratis', 'free', 0, 0, 1, 1), (42, 'Silber', 'silber', 9, 90, 1, 2), (43, 'Gold', 'gold', 19, 190, 1, 3), (44, 'Jahr', 'jahr', 0, 60, 1, 4)");
$pdo->exec("INSERT INTO cms_user_groups (id, name, slug, plan_id, is_active) VALUES (51, 'Lesekreis', 'lesekreis', NULL, 1), (52, 'Team', 'team', 42, 1), (53, 'Vorstand', 'vorstand', 43, 1)");
$accounts = [];
foreach (['a', 'b', 'c'] as $name) {
    $accounts[$name] = $site->createUser('mitglied-' . $name, 'Passwort-123!', 'member');
}
foreach (['regeln', 'ablaeufe'] as $part) {
    $output = $site->runPhp('$k = ' . var_export($accounts, true) . ";\nrequire " . var_export(__DIR__ . '/../content-access/helfer.php', true) . ";\nrequire " . var_export(__DIR__ . '/' . $part . '.php', true) . ';');
    $results = json_decode(explode('@@', $output)[1] ?? '', true);
    T::run('In der Installation: ' . $part, static function () use ($results, $output): void {
        T::check(is_array($results) && $results !== [], 'Skript läuft durch', mb_substr($output, -1500));
        foreach ($results ?: [] as [$expected, $actual, $label]) {
            T::same($expected, $actual, $label);
        }
    });
}

$site->stop();
T::finish('membership');
