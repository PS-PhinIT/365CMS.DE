<?php
/**
 * Zufällige Abläufe über SubscriptionManager und PaymentService (T462-04, T462-14 bis T462-18), eingebunden von run.php in der Installation.
 *
 * Die Uhr der Website steht fest, stattdessen wandern die Zeilen: Zehn Tage vergehen, indem alle Zeitpunkte des Kontos zehn Tage früher
 * liegen. Nachgerechnet wird unabhängig vom Dienst in genutzten Stunden je Kette.
 */

declare(strict_types=1);

use CMS\Database;
use CMS\Services\Access\Membership;
use CMS\Services\Access\MembershipClock;
use CMS\Services\Access\MembershipTerm;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\OptionStore;
use CMS\Services\Payments\PaymentService;
use CMS\SubscriptionManager;

$db = Database::instance();
$manager = SubscriptionManager::instance();
$konto = $k['a'];
$results = [];
$wrong = [];
$random = new Random\Randomizer(new Random\Engine\Mt19937(46212));
$epoch = static fn (?string $value): ?int => $value === null ? null : (int) strtotime($value . ' UTC');
$now = static fn (): int => (int) $epoch(date('Y-m-d H:i:s'));
$own = static fn (): array => $db->get_results("SELECT * FROM cms_user_subscriptions WHERE user_id = ? ORDER BY id", [$konto]);
$counts = ['Ereignisse' => 0, 'Pausen' => 0, 'Testphasen' => 0, 'Wechsel' => 0, 'Lücken' => 0];

foreach (range(1, 160) as $lauf) {
    $restart = $lauf % 3 === 0;
    $legacy = $lauf % 4 === 1; // Beginn nie gespeichert, wie bei Zeilen von vor 4.6.2; dafür ohne Pausen
    $db->execute("DELETE FROM cms_settings WHERE option_name = ?", [MembershipClock::RESTART_OPTION]);
    if ($restart && !$legacy) {
        $db->execute("INSERT INTO cms_settings (option_name, option_value) VALUES (?, '1')", [MembershipClock::RESTART_OPTION]);
    }
    OptionStore::getInstance()->flush();
    $db->execute('DELETE FROM cms_user_subscriptions WHERE user_id = ?', [$konto]);
    $used = ['frei' => 0, 'bezahlt' => 0];       // genutzte Stunden je Kette
    $plans = ['bezahlt' => null, 'frei' => null]; // letztes Paket je Kette
    $current = null;                              // ['plan', 'kette', 'rest' => Stunden oder null, 'pause', 'trial', 'id']
    $beside = null;                               // Gratispaket neben einer Testphase
    $log = [];
    for ($step = 0; $step < 14; $step++) {
        // Zeit vergeht
        $hours = $random->getInt(1, 24 * 25);
        $db->execute('UPDATE cms_user_subscriptions SET start_date = start_date - INTERVAL ? HOUR, end_date = end_date - INTERVAL ? HOUR, next_billing_date = next_billing_date - INTERVAL ? HOUR, cancelled_at = cancelled_at - INTERVAL ? HOUR, access_since = access_since - INTERVAL ? HOUR, paused_at = paused_at - INTERVAL ? HOUR, created_at = created_at - INTERVAL ? HOUR WHERE user_id = ?', [...array_fill(0, 7, $hours), $konto]);
        foreach ([&$current, &$beside] as &$one) {
            if ($one !== null && !$one['pause']) {
                $spent = $one['rest'] === null ? $hours : min($hours, $one['rest']);
                $used[$one['kette']] += $spent;
                $one['rest'] = $one['rest'] === null ? null : $one['rest'] - $spent;
                if ($one['rest'] === 0) {
                    $one = null;
                }
            }
        }
        unset($one);
        // Ereignis
        $event = $random->shuffleArray(['kauf', 'kauf', 'kauf', 'gratis', 'pause', 'fortsetzen', 'fortsetzen', 'kündigen', 'beenden', 'test', 'nichts'])[0];
        $log[] = "{$hours}h {$event}";
        $counts['Ereignisse']++;
        if ($event === 'kauf' || $event === 'gratis') {
            $plan = $event === 'gratis' ? 41 : $random->getInt(42, 44);
            $cycle = $random->shuffleArray(['monthly', 'yearly', 'lifetime'])[0];
            $chain = $plan === 41 ? 'frei' : 'bezahlt';
            $changed = $plans[$chain] !== null && $plans[$chain] !== $plan;
            $counts['Wechsel'] += (int) ($changed && $current !== null);
            $counts['Lücken'] += (int) ($current === null && $used[$chain] > 0);
            if (!$manager->assignSubscription($konto, $plan, $cycle)) {
                $wrong[] = [$lauf, $log, 'Zuweisen gescheitert'];
            }
            if ($changed && $restart && !$legacy) {
                $used[$chain] = 0;
            }
            $rows = $own();
            $row = end($rows);
            $plans[$chain] = $plan;
            $current = ['plan' => $plan, 'kette' => $chain, 'rest' => $row->end_date === null ? null : (int) round(($epoch($row->end_date) - $epoch($row->start_date)) / 3600), 'pause' => false, 'trial' => false, 'id' => (int) $row->id];
            $beside = null;
            if ($legacy) {
                $db->execute('UPDATE cms_user_subscriptions SET access_since = NULL WHERE user_id = ?', [$konto]);
            }
        } elseif ($event === 'test' && ($current === null || $current['kette'] === 'frei') && $beside === null && !($current['pause'] ?? false)) {
            // Testphase wie in 4.6.2: eigene Zeile, das Gratispaket bleibt daneben.
            $plan = $random->getInt(42, 43);
            if ($restart && !$legacy && $plans['bezahlt'] !== null && $plans['bezahlt'] !== $plan) {
                $used['bezahlt'] = 0;
            }
            $days = $random->getInt(3, 30);
            $since = MembershipClock::beginFor($konto, $plan, null, true);
            $id = Zugriff::abo($konto, $plan, ['status' => 'trial', 'start_date' => date('Y-m-d H:i:s'), 'end_date' => gmdate('Y-m-d H:i:s', $now() + $days * 86400), 'access_since' => $legacy ? null : $since]);
            $beside = $current;
            $plans['bezahlt'] = $plan;
            $current = ['plan' => $plan, 'kette' => 'bezahlt', 'rest' => $days * 24, 'pause' => false, 'trial' => true, 'id' => $id];
            $counts['Testphasen']++;
        } elseif ($event === 'pause' && $current !== null && !$legacy) {
            $done = $manager->pauseSubscription($current['id'])['success'];
            if ($done !== (!$current['pause'] && !$current['trial'])) {
                $wrong[] = [$lauf, $log, 'Pause', $done];
            }
            $counts['Pausen'] += (int) $done;
            $current['pause'] = $current['pause'] || $done;
        } elseif ($event === 'fortsetzen' && $current !== null && !$legacy) {
            $done = $manager->resumeSubscription($current['id'])['success'];
            if ($done !== $current['pause']) {
                $wrong[] = [$lauf, $log, 'Fortsetzen', $done];
            }
            $current['pause'] = false;
        } elseif ($event === 'kündigen' && $current !== null && $current['rest'] !== null) {
            $answer = PaymentService::getInstance()->cancelMemberSubscription($konto);
            if (!$answer['success']) {
                $wrong[] = [$lauf, $log, 'Kündigen', $answer];
            }
        } elseif ($event === 'beenden' && $current !== null) {
            if (!$manager->endSubscription($current['id'])['success']) {
                $wrong[] = [$lauf, $log, 'Beenden'];
            }
            $current = $beside;
            $beside = null;
        }
        // Vergleich: Liste, Beginn, Limits, Downloads; Lesen schreibt nichts
        Membership::flush();
        $before = $own();
        $terms = [];
        foreach (Membership::forUser($konto) as $term) {
            $terms[$term->subscriptionId] = $term;
        }
        $expected = array_filter([$current, $beside]);
        $seen = [];
        foreach ($expected as $one) {
            $term = $terms[$one['id']] ?? null;
            // In einer Pause wandert der Beginn erst beim Fortsetzen; bis dahin zählt der Tag bis zum Beginn der Pause.
            $spent = $term?->since === null ? null : ($term->pausedAt === null ? $now() : $epoch($term->pausedAt)) - $epoch($term->since);
            $state = $one['pause'] ? MembershipTerm::PAUSED : ($one['trial'] ? MembershipTerm::TRIAL : MembershipTerm::ACTIVE);
            $seen[] = $term !== null && $term->id === $one['plan'] && $term->state === $state && abs($spent - $used[$one['kette']] * 3600) < 90 && $term->grantsAccess() === !$one['pause'];
        }
        $access = array_values(array_map(static fn (array $one): int => $one['plan'], array_filter($expected, static fn (array $one): bool => !$one['pause'])));
        $found = $manager->getUserSubscription($konto);
        $limit = (int) ($found->plan_id ?? $found->id ?? 0); // Das Gratispaket hat kein `plan_id`.
        $checks = [
            'Zeilen' => count($terms) === count($expected) && !in_array(false, $seen, true), 'Pakete' => array_diff($access, Membership::plans($konto)) === [] && count(array_unique($access)) === count(Membership::plans($konto)),
            'Limits' => $limit === ($access[0] ?? 41), 'Downloads' => DownloadService::getInstance()->hasMembership($konto, [42, 43, 44]) === (array_intersect($access, [42, 43, 44]) !== []), 'unverändert' => $own() == $before,
        ];
        if (in_array(false, $checks, true)) {
            $wrong[] = [$lauf, $log, $checks, $used, $current, $beside, $terms, $before];
            break;
        }
    }
}
$db->execute("DELETE FROM cms_settings WHERE option_name = ?", [MembershipClock::RESTART_OPTION]);
$results[] = [[], array_slice($wrong, 0, 1), '160 Abläufe: Beginn, Zustand, Limits und Downloads stimmen mit der Nachrechnung überein'];
$results[] = [true, min($counts) > 30, 'jede Art von Ereignis kam oft vor: ' . json_encode($counts, JSON_UNESCAPED_UNICODE)];
Zugriff::antworte($results);
