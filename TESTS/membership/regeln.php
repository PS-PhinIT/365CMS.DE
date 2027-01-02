<?php
/**
 * Einzelne Regeln der Mitgliedschaft (T462-03, T462-04, T462-14 bis T462-21, T462-25), eingebunden von run.php in der Installation.
 * Jedes Ergebnis ist `[erwartet, ist, Beschreibung]`.
 */

declare(strict_types=1);

use CMS\Database;
use CMS\Hooks;
use CMS\Services\Access\Membership;
use CMS\Services\Access\MembershipClock;
use CMS\Services\Access\MembershipTerm;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\OptionStore;
use CMS\Services\Payments\PaymentService;
use CMS\SubscriptionManager;

$db = Database::instance();
$manager = SubscriptionManager::instance();
$payments = PaymentService::getInstance();
[$a, $b, $c] = [$k['a'], $k['b'], $k['c']];
$results = [];
$same = static function (mixed $expected, mixed $actual, string $label) use (&$results): void {
    $results[] = [$expected, $actual, $label];
};
/** Ortszeit, `$days` Tage ab jetzt, ohne Sprung durch die Zeitumstellung. */
$at = static fn (float $days): string => gmdate('Y-m-d H:i:s', (int) strtotime(date('Y-m-d H:i:s') . ' UTC') + (int) round($days * 86400));
$row = static fn (int $id): object => $db->get_row('SELECT * FROM cms_user_subscriptions WHERE id = ?', [$id]);
$clear = static function () use ($db): void {
    foreach (['user_subscriptions', 'user_group_members', 'orders'] as $table) {
        $db->execute("DELETE FROM cms_{$table}");
    }
};
$plan = static function (int $user) use ($manager): int { // Das Gratispaket ist die Zeile des Pakets, ohne `plan_id`.
    $found = $manager->getUserSubscription($user);

    return (int) ($found->plan_id ?? $found->id ?? 0);
};
$last = static fn (int $user): object => $db->get_row('SELECT * FROM cms_user_subscriptions WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$user]);
/** Genutzte Tage bis jetzt, auf eine Stelle. */
$since = static fn (?string $value): ?float => $value === null ? null : round(((int) strtotime(date('Y-m-d H:i:s') . ' UTC') - (int) strtotime($value . ' UTC')) / 86400, 1);

// ── T462-04 Jeder Zustand an allen Stellen gleich ──────────────────────────────────────────────────────────────
$provider = ['provider' => 'stripe', 'provider_subscription_id' => 'sub_1'];
$rule = Zugriff::regel(['plan' => 42]);
$post = Zugriff::inhalt(['access_rule_id' => $rule]);
Zugriff::als($a);
$wrong = [];
$list = [];
foreach (['active', 'trial', 'suspended', 'cancelled', 'expired'] as $status) {
    foreach (['offen' => null, 'läuft' => $at(5), 'Karenz' => $at(-1), 'vorbei' => $at(-9)] as $name => $end) {
        foreach (['von Hand' => [], 'Anbieter' => $provider, 'Anbieter, gekündigt' => $provider + ['cancelled_at' => $at(-2)]] as $kind => $values) {
            $clear();
            Zugriff::abo($a, 42, ['status' => $status, 'end_date' => $end] + $values);
            $access = in_array($status, ['active', 'trial'], true) && ($end === null || $end > $at(0) || ($name === 'Karenz' && $kind === 'Anbieter'));
            $got = [Zugriff::urteil($post) === 'full', DownloadService::getInstance()->hasMembership($a, [42]), $plan($a) === 42, Membership::plans($a) === [42]];
            if ($got !== array_fill(0, 4, $access)) {
                $wrong[] = [$status, $name, $kind, $got];
            }
            $states = array_map(static fn (MembershipTerm $term): string => $term->state, Membership::forUser($a));
            $expected = match (true) {
                $access && $name === 'Karenz' => ['grace'],
                $access => [$status],
                // Pausiert von vor 4.6.2: ohne Zeitpunkt, solange die Laufzeit offen ist.
                $status === 'suspended' && ($end === null || $name === 'läuft' || ($name === 'Karenz' && $kind === 'Anbieter')) => ['paused'],
                default => [],
            };
            if ($states !== $expected) {
                $list[] = [$status, $name, $kind, $states];
            }
        }
    }
}
$same([[], []], [$wrong, $list], 'T462-04 Inhalt, Download, Limit und Liste entscheiden in allen 60 Fällen gleich');

// ── K462-04 Mehrere Abos ───────────────────────────────────────────────────────────────────────────────────────
$clear();
Zugriff::abo($a, 42, ['status' => 'trial', 'end_date' => $at(5), 'created_at' => $at(-5)]);
Zugriff::abo($a, 41, ['created_at' => $at(-1)]);
$order = [$plan($a), Membership::plans($a)];
Zugriff::abo($a, 43, ['created_at' => $at(-9)]);
$same([42, [41, 42], 43], [$order[0], (static function (array $ids): array { sort($ids); return $ids; })($order[1]), $plan($a)], 'K462-04 Testphase vor Preis 0, bezahlt vor Testphase');
$clear();
Zugriff::abo($b, 42, ['status' => 'trial', 'end_date' => $at(5)]);
Zugriff::einfuegen('user_group_members', ['user_id' => $b, 'group_id' => 53]);
$group = $plan($b);
$db->execute('UPDATE cms_user_subscriptions SET plan_id = 43 WHERE user_id = ?', [$b]);
$db->execute('UPDATE cms_user_group_members SET group_id = 52 WHERE user_id = ?', [$b]);
$same([43, 43], [$group, $plan($b)], 'das teurere Paket gewinnt, ob aus Testphase oder Gruppe');
$same([41, 42], [$plan($a), $plan($c) === 41 ? 42 : 0], 'ohne Abo weiter das Gratispaket');

// ── T462-14 bis T462-17 Wechsel ────────────────────────────────────────────────────────────────────────────────
$clear();
Zugriff::abo($a, 42, ['start_date' => $at(-30), 'end_date' => $at(1)]);
$manager->assignSubscription($a, 43, 'yearly');
$first = $since($last($a)->access_since);
$db->execute('DELETE FROM cms_user_subscriptions');
Zugriff::abo($a, 42, ['start_date' => $at(-30), 'end_date' => $at(1)]);
$db->execute("INSERT INTO cms_settings (option_name, option_value) VALUES (?, '1')", [MembershipClock::RESTART_OPTION]);
OptionStore::getInstance()->flush();
$manager->assignSubscription($a, 43, 'yearly');
$second = $since($last($a)->access_since);
$db->execute('DELETE FROM cms_user_subscriptions');
Zugriff::abo($a, 43, ['start_date' => $at(-3), 'end_date' => $at(30)]);
$manager->assignSubscription($a, 43, 'yearly');
$third = $since($last($a)->access_since);
$db->execute('DELETE FROM cms_user_subscriptions');
$old = Zugriff::abo($a, 42, ['start_date' => $at(-30), 'end_date' => $at(-10), 'status' => 'expired']);
Zugriff::abo($a, 43, ['start_date' => $at(-10), 'end_date' => $at(20)]);
$read = $since(Membership::forUser($a)[0]->since);
$db->execute('DELETE FROM cms_settings WHERE option_name = ?', [MembershipClock::RESTART_OPTION]);
OptionStore::getInstance()->flush();
$same([30.0, 0.0, 3.0, 30.0], [$first, $second, $third, $read], 'T462-14 Wechsel zählt weiter; mit „neu beginnen“ ab jetzt, dasselbe Paket läuft weiter, frühere Wechsel ändert die Einstellung nicht');

$clear();
Zugriff::abo($a, 41, ['start_date' => $at(-365), 'end_date' => null]);
$manager->assignSubscription($a, 42);
$same([0.0, [42]], [$since($last($a)->access_since), Membership::plans($a)], 'T462-15 ein Jahr Preis 0, dann Kauf: Die Uhr beginnt beim Kauf');
$clear();
Zugriff::abo($a, 42, ['start_date' => $at(-140), 'end_date' => $at(-100), 'status' => 'expired']);
$manager->assignSubscription($a, 42);
$term = Membership::forUser($a)[0];
$same([40.0, 40, null], [$since($last($a)->access_since), $term->day(), $term->pausedAt], 'T462-16 40 Tage Mitglied, 100 Tage Lücke: Tag 40');
$clear();
Zugriff::abo($a, 44, ['start_date' => $at(-365), 'end_date' => $at(0.01), 'billing_cycle' => 'yearly', 'cancelled_at' => $at(-200)]);
$manager->assignSubscription($a, 44, 'yearly');
$same([365.0, 1, 'cancelled'], [$since($last($a)->access_since), (int) $db->get_var("SELECT COUNT(*) FROM cms_user_subscriptions WHERE status = 'active'"), $db->get_var('SELECT status FROM cms_user_subscriptions ORDER BY id LIMIT 1')], 'T462-17 zweite Zuweisung nach einem Jahr; ein Paket nur mit Jahrespreis gilt als bezahlt, eine frühere Kündigung kostet keine Tage');
$clear();
Zugriff::abo($a, 42, ['start_date' => $at(-33), 'end_date' => $at(-2)] + $provider);
$begin = MembershipClock::beginFor($a, 42);
$same(33.0, $since($begin), 'Kauf während der Karenz: keine Lücke');

// ── T462-18, T462-19 Pause ─────────────────────────────────────────────────────────────────────────────────────
$clear();
$events = [];
foreach (['paused', 'resumed'] as $name) {
    Hooks::addAction('cms_subscription_' . $name, static function (int $id, int $user) use (&$events, $name): void {
        $events[] = [$name, $id, $user];
    });
}
$id = Zugriff::abo($a, 42, ['start_date' => $at(-30), 'end_date' => $at(10), 'next_billing_date' => $at(10)]);
$pause = $manager->pauseSubscription($id);
$paused = [$pause['success'], $row($id)->status, $since($row($id)->paused_at), $since($row($id)->access_since), Membership::plans($a), $plan($a), Zugriff::urteil($post), DownloadService::getInstance()->hasMembership($a, [42]), $manager->pauseSubscription($id)['success']];
$same([true, 'suspended', 0.0, 30.0, [], 41, 'teaser', false, false], $paused, 'T462-18 Pause: kein Zugang, Beginn gespeichert, ein zweites Mal abgelehnt');
$db->execute('UPDATE cms_user_subscriptions SET start_date = start_date - INTERVAL 20 DAY, end_date = end_date - INTERVAL 20 DAY, next_billing_date = next_billing_date - INTERVAL 20 DAY, access_since = access_since - INTERVAL 20 DAY, paused_at = paused_at - INTERVAL 20 DAY');
$term = Membership::forUser($a)[0];
$same([MembershipTerm::PAUSED, 30, false, $id], [$term->state, $term->day(), $term->grantsAccess(), $term->subscriptionId], 'nach 20 Tagen Pause steht der Tag, auch über das alte Ende hinaus');
$resume = $manager->resumeSubscription($id);
$now = $row($id);
$same([true, 'active', null, 30.0, -10.0, -10.0, 50.0, [42], false], [$resume['success'], $now->status, $now->paused_at, $since($now->access_since), $since($now->end_date), $since($now->next_billing_date), $since($now->start_date), Membership::plans($a), $manager->resumeSubscription($id)['success']], 'Beginn und Ende 20 Tage später; ein zweites Fortsetzen verschiebt nichts');
$same([['paused', $id, $a], ['resumed', $id, $a]], $events, 'je ein Ereignis');
$refused = [];
foreach (['Anbieter' => $provider, 'Testphase' => ['status' => 'trial'], 'vorbei' => ['end_date' => $at(-1)], 'beendet' => ['status' => 'cancelled'], 'schon pausiert' => ['status' => 'suspended']] as $name => $values) {
    $one = Zugriff::abo($b, 42, $values + ['end_date' => $at(9)]);
    $before = $row($one);
    $answer = $manager->pauseSubscription($one);
    if ($answer['success'] || ($answer['error'] ?? '') === '' || $row($one) != $before) {
        $refused[] = [$name, $answer];
    }
}
$same([[], false, 2], [$refused, $manager->pauseSubscription(999999)['success'], count($events)], 'T462-19 Anbieter-Abo, Testphase, Beendetes: abgelehnt mit Hinweis, Zeile unverändert, kein Ereignis');
$clear();
$id = Zugriff::abo($a, 42, ['status' => 'suspended', 'start_date' => $at(-30), 'end_date' => $at(5)]);
$gone = Zugriff::abo($b, 42, ['status' => 'suspended', 'start_date' => $at(-30), 'end_date' => $at(-5)]);
$same([true, -5.0, 30.0, false, 'suspended'], [$manager->resumeSubscription($id)['success'], $since($row($id)->end_date), $since($row($id)->access_since), $manager->resumeSubscription($gone)['success'], $row($gone)->status], 'pausiert vor 4.6.2: läuft mit dem alten Ende weiter, abgelaufen nicht');

// ── T462-20, T462-25 Gruppen ───────────────────────────────────────────────────────────────────────────────────
$clear();
Zugriff::abo($a, 42, ['start_date' => $at(-5), 'end_date' => $at(20)]);
foreach ([52 => -90, 53 => -40] as $group => $days) {
    Zugriff::einfuegen('user_group_members', ['user_id' => $a, 'group_id' => $group, 'joined_at' => $at($days)]);
}
$db->execute('UPDATE cms_user_groups SET plan_since = CASE id WHEN 52 THEN ? ELSE NULL END', [$at(-7)]);
$terms = [];
foreach (Membership::forUser($a) as $term) {
    $terms[] = [$term->kind, $term->id, $term->groupId, $term->day()];
}
$same([['plan', 42, 0, 5], ['group', 52, 0, 90], ['plan', 42, 52, 7], ['group', 53, 0, 40], ['plan', 43, 53, 40]], $terms, 'T462-20, T462-25 eigenes Abo, Gruppe seit Beitritt, Gruppenpaket ab dem späteren Zeitpunkt, ohne Zuordnung ab Beitritt');
$db->execute('UPDATE cms_user_groups SET plan_since = ? WHERE id = 52', [$at(-200)]);
$same(90, Membership::forUser($a)[2]->day(), 'Beitritt nach der Zuordnung: Der Beitritt zählt');

require_once ABSPATH . 'admin/modules/users/GroupsModule.php';
Zugriff::als(1);
$groups = new GroupsModule();
$planSince = static fn (int $id): ?string => $db->get_var('SELECT plan_since FROM cms_user_groups WHERE id = ?', [$id]);
$form = static fn (int $id, int $plan): array => $groups->save(['id' => $id, 'name' => 'Team', 'slug' => 'team', 'plan_id' => $plan, 'is_active' => 1]);
$db->execute("UPDATE cms_user_groups SET plan_id = 42, plan_since = '2026-01-01 08:00:00' WHERE id = 52");
$steps = [$form(52, 42)['success'], $planSince(52)];
array_push($steps, $form(52, 43)['success'], $since($planSince(52)), $form(52, 0)['success'], $planSince(52));
$created = $groups->save(['name' => 'Neu', 'slug' => 'neu-gruppe', 'plan_id' => 42, 'is_active' => 1])['success'];
$new = (int) $db->get_var("SELECT id FROM cms_user_groups WHERE slug = 'neu-gruppe'");
$same([true, '2026-01-01 08:00:00', true, 0.0, true, null, true, 0.0, 42], [...$steps, $created, $since($planSince($new)), (int) $db->get_var('SELECT plan_id FROM cms_user_groups WHERE id = ?', [$new])], 'Gruppe speichern: Zeitpunkt nur beim Zuordnen und Wechseln, leer ohne Paket');
$db->execute("UPDATE cms_user_groups SET plan_id = 42, plan_since = '2026-01-01 08:00:00' WHERE id = 52");
$db->execute('UPDATE cms_user_groups SET plan_id = 43, plan_since = ? WHERE id = 53', ['2026-01-01 08:00:00']);
$bulk = [$groups->bulkAction('set_plan', [52, 53], ['bulk_plan_id' => 42])['success'], $planSince(52), $since($planSince(53)), $groups->bulkAction('clear_plan', [52, 53])['success'], $planSince(52), $planSince(53)];
$same([true, '2026-01-01 08:00:00', 0.0, true, null, null], $bulk, 'Sammelaktion ebenso');
$db->execute('UPDATE cms_user_groups SET plan_id = CASE id WHEN 52 THEN 42 ELSE 43 END WHERE id IN (52, 53)');

// ── T462-21 Zeilen von vor 4.6.2 ───────────────────────────────────────────────────────────────────────────────
$clear();
Zugriff::abo($a, 42, ['status' => 'expired', 'start_date' => $at(-300), 'end_date' => $at(-270)]);
Zugriff::abo($a, 42, ['status' => 'cancelled', 'start_date' => $at(-200), 'end_date' => $at(-100), 'cancelled_at' => $at(-190)]);
Zugriff::abo($a, 41, ['status' => 'cancelled', 'start_date' => $at(-190), 'end_date' => null, 'cancelled_at' => $at(-60)]);
$id = Zugriff::abo($a, 43, ['start_date' => $at(-60), 'end_date' => $at(5)] + $provider);
$writes = static fn (): int => (int) $db->getPdo()->query("SHOW SESSION STATUS LIKE 'Com_update'")->fetch(PDO::FETCH_NUM)[1] + (int) $db->getPdo()->query("SHOW SESSION STATUS LIKE 'Com_insert'")->fetch(PDO::FETCH_NUM)[1];
$before = $writes();
$day = Membership::forUser($a)[0]->day();
$same([100, 0, null], [$day, $writes() - $before, $row($id)->access_since], 'T462-21 Beginn aus der Kette (30 + 10 + 60 Tage), Lesen schreibt nichts');
$same([1, 0], [Zugriff::abfragen(static function () use ($a): void { Membership::flush(); Membership::forUser($a); Membership::account($a); Membership::plans($a); }), Zugriff::abfragen(static fn () => [Membership::forUser(0), Membership::account(0)])], 'eine Abfrage für alles, für Gäste keine');
$renew = (new ReflectionMethod($payments, 'renew'))->invoke($payments, 'stripe', ['subscription_id' => 'sub_1', 'period_end' => null, 'payment_ref' => '', 'amount_cents' => 0, 'currency' => 'EUR', 'id' => 'evt_1']);
$same(['processed', 100.0, 60.0, true], [$renew['status'], $since($row($id)->access_since), $since($row($id)->start_date), $row($id)->end_date > $at(6)], 'die Verlängerung speichert den berechneten Beginn und ändert ihn nicht');
$spaet = [];
foreach (['in der Karenz' => -1, 'nach der Karenz' => -90] as $fall => $ende) {
    $clear();
    $id = Zugriff::abo($a, 42, ['start_date' => $at($ende - 30), 'end_date' => $at($ende), 'access_since' => $at($ende - 30)] + $provider);
    (new ReflectionMethod($payments, 'renew'))->invoke($payments, 'stripe', ['subscription_id' => 'sub_1', 'period_end' => null, 'payment_ref' => '', 'amount_cents' => 0, 'currency' => 'EUR', 'id' => 'evt_3']);
    $spaet[$fall] = [$since($row($id)->access_since), Membership::plans($a)];
}
$same(['in der Karenz' => [31.0, [42]], 'nach der Karenz' => [30.0, [42]]], $spaet, 'S462-04 späte Verlängerung: Die Zeit ohne Zugang zählt nicht');

// ── Kündigen, Erstatten, Beenden (B46-11) ──────────────────────────────────────────────────────────────────────
$clear();
Zugriff::abo($a, 41, ['start_date' => $at(-9)]);
$trial = Zugriff::abo($a, 42, ['status' => 'trial', 'start_date' => $at(-2), 'end_date' => $at(5)]);
$answers = [$payments->cancelMemberSubscription($a), $payments->cancelMemberSubscription($a)];
$same([true, true, 'trial', 42, 42], [str_contains($answers[0]['message'] ?? '', 'Testphase ist gekündigt'), str_contains($answers[1]['message'] ?? '', 'Testphase ist bereits gekündigt'), $row($trial)->status, $plan($a), $manager->endSubscription($trial)['plan_id'] ?? null], 'Testphase neben Preis 0: kündbar, Zugang bis zum Ende, durch die Verwaltung zu beenden');
$same([41, 'cancelled'], [$plan($a), $row($trial)->status], 'danach wieder das Gratispaket');
$same('Dieses Paket hat keine Laufzeit und muss nicht gekündigt werden.', $payments->cancelMemberSubscription($a)['error'] ?? '', 'Gratispaket wie bisher');
$clear();
$id = Zugriff::abo($a, 42, ['start_date' => $at(-20), 'end_date' => $at(10)]);
$manager->pauseSubscription($id);
$answer = $payments->cancelMemberSubscription($a);
$same([true, 'suspended', true], [$answer['success'], $row($id)->status, $row($id)->cancelled_at !== null], 'pausiertes Abo lässt sich kündigen und bleibt pausiert');
$assigned = $manager->assignSubscription($a, 43);
$same([true, 'cancelled', 20.0, [43], false], [$assigned, $row($id)->status, $since($last($a)->access_since), Membership::plans($a), $manager->resumeSubscription($id)['success']], 'ein neues Paket ersetzt das pausierte; es lässt sich danach nicht fortsetzen');
$clear();
$id = Zugriff::abo($a, 42, ['status' => 'suspended', 'start_date' => $at(-20), 'end_date' => $at(-5)]);
$same('Kein aktives Abo.', $payments->cancelMemberSubscription($a)['error'] ?? '', 'vor 4.6.2 pausiert: für das Mitglied wie bisher kein Abo');

$refund = [];
foreach (['active' => [], 'suspended' => [], 'trial' => [], 'trial mit Anbieter' => $provider, 'expired' => []] as $status => $values) {
    $clear();
    $order = Zugriff::einfuegen('orders', ['order_number' => 'BST-' . bin2hex(random_bytes(3)), 'user_id' => $a, 'plan_id' => 42, 'status' => 'paid', 'provider' => 'stripe', 'payment_ref' => 'pi_1', 'total_amount' => 9, 'amount' => 9, 'email' => 'a@example.test', 'paid_at' => $at(-3)]);
    $id = Zugriff::abo($a, 42, ['status' => explode(' ', $status)[0], 'start_date' => $at(-3), 'end_date' => $at(20)] + $values);
    $steps = implode(' ', $payments->openStepsForOrder($order));
    $event = ['type' => 'refunded', 'order_id' => $order, 'payment_ref' => 'pi_1', 'subscription_id' => '', 'amount_cents' => 900, 'currency' => 'EUR', 'id' => 'evt_2'];
    (new ReflectionMethod($payments, 'refund'))->invoke($payments, 'stripe', $event);
    $refund[$status] = [str_contains($steps, 'Abo des Kontos'), $row($id)->status === 'cancelled', $db->get_var('SELECT status FROM cms_orders WHERE id = ?', [$order])];
}
$same(['active' => [true, true, 'refunded'], 'suspended' => [true, true, 'refunded'], 'trial' => [false, false, 'refunded'], 'trial mit Anbieter' => [true, true, 'refunded'], 'expired' => [false, false, 'refunded']], $refund, 'Erstattung beendet das bezahlte Abo, auch pausiert; eine Testphase ohne Anbieter gehört nicht zur Bestellung');

$clear();
$order = Zugriff::einfuegen('orders', ['order_number' => 'BST-' . bin2hex(random_bytes(3)), 'user_id' => $a, 'plan_id' => 42, 'status' => 'paid', 'provider' => 'stripe', 'payment_ref' => 'pi_9', 'total_amount' => 9, 'amount' => 9, 'email' => 'a@example.test', 'paid_at' => $at(-180)]);
$id = Zugriff::abo($a, 42, ['start_date' => $at(-180), 'end_date' => $at(-150), 'access_since' => $at(-180)]);
(new ReflectionMethod($payments, 'refund'))->invoke($payments, 'stripe', ['type' => 'refunded', 'order_id' => $order, 'payment_ref' => 'pi_9', 'subscription_id' => '', 'amount_cents' => 900, 'currency' => 'EUR', 'id' => 'evt_9']);
$manager->assignSubscription($a, 42);
$same(['cancelled', 150.0, 30.0], [$row($id)->status, $since($row($id)->end_date), $since($last($a)->access_since)], 'S462-04 Erstattung nach dem Ende: Die Zeit dazwischen zählt bei der Rückkehr nicht');

$clear();
$id = Zugriff::abo($a, 42, ['start_date' => $at(-50), 'end_date' => $at(20), 'cancelled_at' => $at(-30)]);
$manager->endSubscription($id);
$same([50.0, 0.0, 0.0], [$since(MembershipClock::beginFor($a, 42)), $since($row($id)->cancelled_at), $since($row($id)->end_date)], 'gekündigt, später von der Verwaltung beendet: Alle 50 genutzten Tage zählen');
$same([false, [41]], [$manager->endSubscription($id)['success'], $manager->assignConfiguredDefaultPlan($b) ? [41] : []], 'Beendetes lässt sich nicht noch einmal beenden');

// ── Meldungen des Anbieters zu beendeten Abos, Pause über die Zeitumstellung ───────────────────────────────────
$clear();
$id = Zugriff::abo($a, 42, ['start_date' => $at(-100), 'end_date' => $at(265), 'status' => 'cancelled', 'cancelled_at' => $at(-70)] + $provider);
Zugriff::abo($a, 43, ['start_date' => $at(-70), 'end_date' => $at(-60), 'status' => 'cancelled', 'cancelled_at' => $at(-60), 'access_since' => $at(-100)]);
$ended = new ReflectionMethod($payments, 'endSubscription');
$ended->invoke($payments, 'stripe', ['subscription_id' => 'sub_1']);
$same(['cancelled', 70.0, 40.0], [$row($id)->status, $since($row($id)->cancelled_at), $since(MembershipClock::beginFor($a, 42))], 'Paketwechsel, der Anbieter meldet das Ende des alten Abos erst 70 Tage später: 40 genutzte Tage bleiben 40');
$clear();
$id = Zugriff::abo($a, 42, ['end_date' => $at(5)] + $provider);
$ended->invoke($payments, 'stripe', ['subscription_id' => 'sub_1']);
$same(['cancelled', 0.0], [$row($id)->status, $since($row($id)->cancelled_at)], 'ein laufendes Abo endet mit der Meldung');

$zone = date_default_timezone_get();
date_default_timezone_set('Europe/Berlin');
$periods = [];
// Ende immer 23:30 Uhr Ortszeit, eine Pause von 200 Tagen wechselt zwischen Sommer- und Winterzeit.
foreach (['01-20', '07-20'] as $day) {
    $clear();
    $end = (int) date('Y') + 1 . '-' . $day . ' 23:30:00';
    $id = Zugriff::abo($a, 42, ['status' => 'suspended', 'end_date' => $end, 'current_period_end' => gmdate('Y-m-d H:i:s', (int) strtotime($end)), 'paused_at' => $at(-200), 'access_since' => $at(-210), 'provider' => 'stripe']);
    $resumed = $manager->resumeSubscription($id);
    $periods[] = [$resumed['success'], substr((string) $row($id)->end_date, 11), (new DateTimeImmutable($row($id)->current_period_end . ' UTC'))->getTimestamp() === strtotime((string) $row($id)->end_date)];
}
date_default_timezone_set($zone);
$same([[true, '23:30:00', true], [true, '23:30:00', true]], $periods, 'Fortsetzen über die Zeitumstellung: Ende der Abrechnungsperiode und Laufzeitende bleiben derselbe Zeitpunkt');

// ── Filter, Registrierung, Zwischenspeicher ────────────────────────────────────────────────────────────────────
$clear();
$filter = static fn (array $terms, int $user): array => $user === $b ? [...$terms, new MembershipTerm(MembershipTerm::PLAN, 42, $at(-3), null), 'Unsinn'] : $terms;
Hooks::addFilter('cms_membership_terms', $filter);
Membership::flush();
$same([[42], [], true, 1], [Membership::plans($b), Membership::plans($a), DownloadService::getInstance()->hasMembership($b, [42]), count(Membership::forUser($b))], 'cms_membership_terms ergänzt Mitgliedschaften eines Kontos, Falsches fällt weg');
$broken = static fn (): string => 'kaputt';
Hooks::addFilter('cms_membership_terms', $broken, 20);
Membership::flush();
$same([], Membership::plans($b), 'ein kaputter Filter gibt keinen Zugang');
Hooks::removeFilter('cms_membership_terms', $broken, 20);
Hooks::removeFilter('cms_membership_terms', $filter);

// Zeitstempel aus der anderen Hälfte des Jahres: Der Server rechnet mit dem heutigen Abstand zu UTC, der Kalendertag muss trotzdem stimmen.
$wrong = [];
foreach (['Europe/Berlin', 'America/New_York', 'Australia/Lord_Howe'] as $zone) {
    date_default_timezone_set($zone);
    foreach (['2026-01-15 23:30:00', '2026-07-15 00:15:00', '2026-07-15 23:45:00', '2026-01-15 00:15:00'] as $local) {
        $stamp = (new DateTimeImmutable($local))->getTimestamp();
        $db->execute('UPDATE cms_users SET created_at = FROM_UNIXTIME(?) WHERE id = ?', [$stamp, $c]);
        $db->execute('DELETE FROM cms_user_group_members');
        $db->execute('INSERT INTO cms_user_group_members (user_id, group_id, joined_at) VALUES (?, 51, FROM_UNIXTIME(?))', [$c, $stamp]);
        Membership::flush();
        $got = [Membership::account($c)?->since, Membership::forUser($c)[0]->since, Membership::account($c)?->kind];
        if ($got !== [$local, $local, MembershipTerm::ACCOUNT]) {
            $wrong[] = [$zone, $local, $got];
        }
    }
}
$same([[], null], [$wrong, Membership::account(999999)], 'Registrierung und Beitritt als Ortszeit, unabhängig von der Jahreszeit');

$clear();
$manager->assignSubscription($a, 42);
$first = $plan($a);
$db->execute("UPDATE cms_user_subscriptions SET status = 'expired' WHERE user_id = ?", [$a]);
$same([42, 41], [$first, $plan($a)], 'Schreibzugriffe verwerfen auch das gemerkte Abo für die Limits');

Zugriff::antworte($results);
