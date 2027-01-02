<?php
/** Testphase im Dienst: Bedingungen, Ende, Erinnerung, Kündigung, Kauf über beide Anbieter. Eingebunden von run.php in der Installation. */

declare(strict_types=1);

use CMS\Database;
use CMS\Hooks;
use CMS\Member\MemberI18n;
use CMS\Services\Access\Membership;
use CMS\Services\Access\PersonKey;
use CMS\Services\Access\TrialService;
use CMS\Services\Payments\MollieGateway;
use CMS\Services\Payments\PaymentService;
use CMS\Services\Payments\PaymentSettings;
use CMS\Services\Payments\StripeGateway;
use CMS\SubscriptionManager;

$db = Database::instance();
$trials = TrialService::getInstance();
$manager = SubscriptionManager::instance();
$results = [];
$soll = static function (mixed $expected, mixed $actual, string $label) use (&$results): void {
    $results[] = [$expected, $actual, $label];
};
/** @var list<array<int, mixed>> $events */
$events = [];
foreach (['cms_subscription_trial_started' => 4, 'cms_subscription_trial_ended' => 4, 'cms_payment_succeeded' => 3, 'subscription_assigned' => 2, 'order_created' => 1] as $hook => $args) {
    Hooks::addAction($hook, static function (mixed ...$values) use (&$events, $hook): void {
        $events[] = [$hook, ...$values];
    }, 10, $args);
}
$hooks = static function (string $name) use (&$events): array {
    return array_values(array_map(static fn (array $event): array => array_slice($event, 1), array_filter($events, static fn (array $event): bool => $event[0] === $name)));
};
$konto = static function (string $name, string $email = '', bool $verified = true) use ($db): int {
    $id = Zugriff::einfuegen('users', ['username' => $name, 'email' => $email !== '' ? $email : $name . '@example.test', 'password' => 'x', 'display_name' => $name, 'role' => 'member', 'status' => 'active', 'created_at' => '2026-01-01 10:00:00']);
    if ($verified) {
        Zugriff::einfuegen('user_meta', ['user_id' => $id, 'meta_key' => 'email_verified_at', 'meta_value' => '2026-01-01 10:00:00']);
    }

    return $id;
};
/** Tage vergehen: Alle Zeitpunkte des Kontos wandern zurück. */
$tage = static function (int $user, int $days) use ($db): void {
    $db->execute('UPDATE cms_user_subscriptions SET start_date = start_date - INTERVAL ? DAY, end_date = end_date - INTERVAL ? DAY, cancelled_at = cancelled_at - INTERVAL ? DAY, access_since = access_since - INTERVAL ? DAY, created_at = created_at - INTERVAL ? DAY WHERE user_id = ?', [$days, $days, $days, $days, $days, $user]);
    $db->execute('UPDATE cms_trial_uses SET started_at = started_at - INTERVAL ? DAY, ends_at = ends_at - INTERVAL ? DAY WHERE user_id = ?', [$days, $days, $user]);
    Membership::flush();
};
$paket = static fn (int $user): ?int => ($row = $manager->getUserSubscription($user)) !== null ? (int) $row->plan_id : null;
$use = static fn (int $user): array => (array) $db->get_row('SELECT * FROM cms_trial_uses WHERE user_id = ?', [$user]);
$mails = static fn (string $email): array => $db->get_results('SELECT subject, body, source FROM cms_mail_queue WHERE recipient = ? ORDER BY id', [$email]);
$zahl = static fn (string $table): int => (int) $db->get_var("SELECT COUNT(*) FROM cms_{$table}");
$offer = static fn (int $user, int $plan): ?string => $trials->check($user, $db->get_results('SELECT * FROM cms_subscription_plans'))[$plan] ?? null;

// ── Prüfwert ────────────────────────────────────────────────────────────────
$key = PersonKey::forEmail('J.Doe+test@GoogleMail.com');
$soll([true, true, ''], [strlen($key) === 64 && ctype_xdigit($key), $key === PersonKey::forEmail('jdoe@gmail.com'), PersonKey::forEmail('keine Adresse')], 'Prüfwert: 64 Zeichen, gleich für dasselbe Postfach, leer ohne Adresse');
$soll(false, $key === hash('sha256', 'jdoe@gmail.com') || $key === PersonKey::forEmail('jdoe@example.test'), 'Prüfwert hängt am Schlüssel der Installation und an der Adresse');

// ── Beginn ──────────────────────────────────────────────────────────────────
$a = $konto('anna');
Zugriff::abo($a, 41);
$before = [$zahl('orders'), $zahl('invoices')];
$result = $trials->start($a, 42);
$end = date('Y-m-d', strtotime('today +14 days')) . ' 23:59:59';
$soll([true, $end], [$result['success'], $result['ends_at'] ?? null], 'T462-50 Testphase beginnt, Ende nach 14 Tagen am Tagesende');
$rows = $db->get_results('SELECT plan_id, status, end_date, next_billing_date, provider_subscription_id, cancelled_at FROM cms_user_subscriptions WHERE user_id = ? ORDER BY id', [$a]);
$soll([['41', 'active', null], ['42', 'trial', $end]], array_map(static fn (object $row): array => [(string) $row->plan_id, $row->status, $row->end_date], $rows), 'eine Zeile `trial`, das Gratispaket läuft daneben weiter');
$soll([null, null], [$rows[1]->next_billing_date, $rows[1]->provider_subscription_id], 'ohne nächste Abrechnung und ohne Anbieter');
$soll([42, [42, 41]], [$paket($a), Membership::plans($a)], 'die Testphase gibt Zugang');
$soll($before, [$zahl('orders'), $zahl('invoices')], 'keine Bestellung, keine Rechnung');
$soll([[], [], []], [$hooks('cms_payment_succeeded'), $hooks('subscription_assigned'), $hooks('order_created')], 'kein Hook meldet Zahlung, Zuweisung oder Bestellung');
$soll([[$result['subscription_id'], $a, 42, $end]], $hooks('cms_subscription_trial_started'), 'Hook cms_subscription_trial_started');
$row = $use($a);
$soll([PersonKey::forEmail('anna@example.test'), $result['subscription_id'], $end, null, '0'], [$row['person_key'], (int) $row['subscription_id'], $row['ends_at'], $row['closed_at'], (string) $row['with_payment']], 'Eintrag in trial_uses');
$soll(1, (int) $db->get_var("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'subscription.trial.started' AND entity_id = ?", [$result['subscription_id']]), 'Eintrag im Audit-Log');
$soll(0, (int) $db->get_var('SELECT COUNT(*) FROM cms_audit_log WHERE metadata LIKE ? OR description LIKE ?', ['%' . $row['person_key'] . '%', '%' . $row['person_key'] . '%']), 'der Prüfwert steht nicht im Protokoll');
$soll([false, TrialService::RUNNING], array_values($trials->start($a, 43)), 'eine zweite Testphase beginnt nicht');
$soll($end, $trials->current($a)->end_date ?? null, 'current() nennt die laufende Testphase');

// ── Bedingungen ─────────────────────────────────────────────────────────────
$b = $konto('ben', verified: false);
$soll([false, TrialService::UNVERIFIED], array_values($trials->start($b, 42)), 'ohne bestätigte Adresse keine Testphase');
$x = $konto('anna-zwei', 'Anna+2@example.test', false);
$soll(TrialService::UNVERIFIED, $offer($x, 42), 'unbestätigt: kein Hinweis, dass das Postfach schon getestet hat');
Zugriff::einfuegen('user_meta', ['user_id' => $x, 'meta_key' => 'email_verified_at', 'meta_value' => '2026-01-01 10:00:00']);
$soll([false, TrialService::USED], array_values($trials->start($x, 43)), 'dasselbe Postfach in anderer Schreibweise testet nicht noch einmal');
$soll([TrialService::UNAVAILABLE, TrialService::UNAVAILABLE, TrialService::UNAVAILABLE, TrialService::UNAVAILABLE], array_map(static fn (int $plan): string => $trials->start($b, $plan)['error'], [41, 44, 45, 999]), 'Gratispaket, ohne Testtage, abgeschaltet, unbekannt');
$c = $konto('carla');
$manager->assignSubscription($c, 44);
$soll(TrialService::PAID, $offer($c, 42), 'mit laufendem bezahltem Abo keine Testphase');
$db->execute("UPDATE cms_user_subscriptions SET status = 'suspended', paused_at = NOW() WHERE user_id = ?", [$c]);
$soll(TrialService::PAID, $offer($c, 42), 'mit pausiertem auch nicht');
$db->execute("UPDATE cms_user_subscriptions SET status = 'expired', paused_at = NULL, end_date = '2026-06-01 00:00:00', plan_id = 43 WHERE user_id = ?", [$c]);
Membership::flush();
$soll(['', TrialService::KNOWN], [$offer($c, 42), $offer($c, 43)], 'früher bezahltes Paket nicht, ein anderes schon');
$g = $konto('gerd');
Zugriff::einfuegen('user_group_members', ['user_id' => $g, 'group_id' => 51]);
Membership::flush();
$soll(['', TrialService::KNOWN], [$offer($g, 43), $offer($g, 42)], 'das Paket einer Gruppe braucht keine Testphase');
$none = $db->get_results('SELECT * FROM cms_subscription_plans WHERE trial_days = 0');
$soll([0, []], [Zugriff::abfragen(static fn () => $trials->check($b, $none)), $trials->check($b, $none)], 'ohne Testtage keine Abfrage');

// ── Ende ────────────────────────────────────────────────────────────────────
$tage($a, 14);
$soll([42, '23:59:59'], [$paket($a), substr((string) $trials->current($a)->end_date, 11)], 'am letzten Tag besteht der Zugang');
$tage($a, 1);
$soll([41, [41], null], [$paket($a), Membership::plans($a), $trials->current($a)], 'T462-52 danach gilt ohne Cron wieder das Gratispaket');
$soll('trial', $db->get_var('SELECT status FROM cms_user_subscriptions WHERE id = ?', [$result['subscription_id']]), 'der Status steht bis zum Tageslauf noch auf trial');
$soll(['expired' => 1, 'closed' => 0, 'reminded' => 0], $trials->runDaily(), 'der Tageslauf schließt sie, ohne späte Erinnerung');
$soll(['expired', true, null], [$db->get_var('SELECT status FROM cms_user_subscriptions WHERE id = ?', [$result['subscription_id']]), $use($a)['closed_at'] !== null, $use($a)['converted_at']], 'Status expired, Eintrag geschlossen');
$soll([[$result['subscription_id'], $a, 42, 'expired']], $hooks('cms_subscription_trial_ended'), 'Hook cms_subscription_trial_ended einmal');
$soll(['expired' => 0, 'closed' => 0, 'reminded' => 0], $trials->runDaily(), 'ein zweiter Lauf tut nichts');
$soll([41, TrialService::USED], [$paket($a), $offer($a, 43)], 'das Gratispaket bleibt, noch einmal testen geht nicht');

// ── Löschen und neu anlegen ─────────────────────────────────────────────────
$db->execute('DELETE FROM cms_user_subscriptions WHERE user_id = ?', [$a]);
$db->execute('DELETE FROM cms_users WHERE id = ?', [$a]);
$db->execute('UPDATE cms_trial_uses SET user_id = NULL, subscription_id = NULL WHERE user_id = ?', [$a]);
$a2 = $konto('anna-neu', 'ANNA@example.test');
$soll([false, TrialService::USED], array_values($trials->start($a2, 42)), 'T462-51 neues Konto mit demselben Postfach');

// ── Erinnerung ──────────────────────────────────────────────────────────────
$d = $konto('dora');
$trials->start($d, 42);
$tage($d, 10);
$soll([0, 0], [$trials->runDaily()['reminded'], count($mails('dora@example.test'))], 'vier Tage vorher noch keine Erinnerung');
$tage($d, 1);
$soll([1, 1], [$trials->runDaily()['reminded'], count($mails('dora@example.test'))], 'drei Tage vorher genau eine');
$mail = $mails('dora@example.test')[0];
$last = MemberI18n::formatDate($trials->current($d)->end_date, false);
$soll(['Deine Testphase endet am ' . $last, 'subscription_trial', true, true, true], [$mail->subject, $mail->source, str_contains($mail->body, 'Silber'), str_contains($mail->body, $last), str_contains($mail->body, '/member/subscription')], 'Mail mit Paket, Datum und Link zu den Paketen');
$soll([0, 1], [$trials->runDaily()['reminded'], count($mails('dora@example.test'))], 'beim nächsten Lauf keine zweite');
$e = $konto('emil');
$trials->start($e, 42);
$tage($e, 13);
$soll([1, 1], [$trials->runDaily()['reminded'], count($mails('emil@example.test'))], 'T462-59 Cron stand zwei Tage still: Die Erinnerung kommt vor dem Ende noch');
$f = $konto('fred');
$trials->start($f, 46);
$soll(0, $trials->runDaily()['reminded'], 'kurze Testphase: nicht am Tag des Beginns');
$tage($f, 1);
$soll(1, $trials->runDaily()['reminded'], 'sondern am Tag danach');

// ── Kündigen ────────────────────────────────────────────────────────────────
$k1 = $konto('kira');
Zugriff::abo($k1, 41);
$trials->start($k1, 42);
$payments = PaymentService::getInstance();
$soll('Die Testphase ist gekündigt und läuft bis zu ihrem Ende.', $payments->cancelMemberSubscription($k1)['message'] ?? null, 'T462-58 Kündigen');
Membership::flush();
$soll([42, true], [$paket($k1), $trials->current($k1)->cancelled_at !== null], 'der Zugang bleibt bis zum Ende');
$tage($k1, 12);
$soll([0, 42], [$trials->runDaily()['reminded'], $paket($k1)], 'gekündigt: keine Erinnerung, Zugang besteht');
$tage($k1, 3);
$soll(41, $paket($k1), 'am Ende gilt wieder das Gratispaket');
$soll(1, $trials->runDaily()['expired'], 'und der Tageslauf schließt sie');

// ── Verlängern und beenden ──────────────────────────────────────────────────
$subscription = (int) $trials->current($e)->subscription_id;
$old = $trials->current($e)->end_date;
$extended = $trials->extend($subscription, 5);
$expected = date('Y-m-d', strtotime($old . ' +5 days')) . ' 23:59:59';
$soll([true, $expected, $expected, null], [$extended['success'], $trials->current($e)->end_date, $use($e)['ends_at'], $use($e)['reminded_at']], 'T462-60 verlängert: Ende an beiden Stellen, Erinnerung wieder offen');
$soll([], $mails('emil@example.test'), 'die wartende Mail mit dem alten Datum ist verworfen');
$soll(0, $trials->runDaily()['reminded'], 'noch nicht fällig');
$tage($e, 3);
$soll([1, 1], [$trials->runDaily()['reminded'], count($mails('emil@example.test'))], 'Erinnerung mit dem neuen Datum');
$soll([false, false, false], [$trials->extend($subscription, 0)['success'], $trials->extend($subscription, 366)['success'], $trials->extend(Zugriff::abo($g, 41), 5)['success']], 'keine 0, keine 366 Tage, kein gewöhnliches Abo');
$foreign = Zugriff::abo($g, 42, ['status' => 'trial', 'end_date' => '2099-01-01 00:00:00', 'provider_subscription_id' => 'sub_x']);
$soll(false, $trials->extend($foreign, 5)['success'], 'Testphase beim Anbieter: nicht verlängern');
$db->execute('DELETE FROM cms_user_subscriptions WHERE id = ?', [$foreign]);
$events = [];
$soll([true, [[$subscription, $e, 42, 'ended']], null], [$manager->endSubscription($subscription)['success'], $hooks('cms_subscription_trial_ended'), $trials->current($e)], 'sofort beendet, Hook mit Grund ended');
$soll([false, []], [$trials->extend($subscription, 5)['success'], $mails('emil@example.test')], 'danach nicht mehr verlängern, wartende Mail verworfen');

// ── Kauf während der Testphase, beide Anbieter ──────────────────────────────
$config = new PaymentSettings(['stripe_enabled' => '1', 'mollie_enabled' => '1', 'test_mode' => '1', 'recurring' => '1', 'stripe_secret_test' => 'sk_test_abcdefghijklmnop', 'stripe_webhook_secret_test' => 'whsec_pruefung', 'mollie_key_test' => 'test_abcdefghijklmnopqrstuvwxyz', 'return_key' => str_repeat('k', 64)]);
$responses = [];
$transport = static function (string $method, string $url, string $body, array $headers) use (&$responses): array {
    return $responses[$method . ' ' . $url] ?? ['status' => 404, 'body' => '{}'];
};
$service = new PaymentService($db, $config, ['stripe' => new StripeGateway($config, $transport), 'mollie' => new MollieGateway($config, $transport)]);
$stripe = static function (array $event) use ($service): int {
    $body = (string) json_encode($event + ['livemode' => false]);
    $time = time();

    return $service->handleWebhook('stripe', ['stripe-signature' => 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, 'whsec_pruefung')], $body)['status'];
};
foreach (['stripe', 'mollie'] as $provider) {
    $events = [];
    $user = $konto('kauf-' . $provider);
    Zugriff::abo($user, 41);
    $trial = $trials->start($user, 42)['subscription_id'];
    $tage($user, 4);
    $since = $db->get_var('SELECT access_since FROM cms_user_subscriptions WHERE id = ?', [$trial]);
    $order = Zugriff::einfuegen('orders', ['order_number' => 'BST-' . strtoupper($provider), 'user_id' => $user, 'plan_id' => 42, 'customer_email' => 'kauf-' . $provider . '@example.test', 'amount' => 9, 'tax_amount' => 0, 'total_amount' => 9, 'currency' => 'EUR', 'status' => 'pending', 'billing_cycle' => 'monthly',
        'provider' => $provider, 'provider_checkout_id' => $provider === 'stripe' ? 'cs_t1' : 'tr_trial1', 'contact_data' => '{}', 'created_at' => date('Y-m-d H:i:s')]);
    Membership::flush();
    $soll(42, (int) ($trials->current($user)->plan_id ?? 0), "{$provider}: eine offene Bestellung ändert nichts an der Testphase");
    if ($provider === 'stripe') {
        $status = $stripe(['id' => 'evt_t1', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_t1', 'payment_status' => 'paid', 'amount_total' => 900, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $order], 'subscription' => 'sub_t1']]]);
    } else {
        $responses['GET https://api.mollie.com/v2/payments/tr_trial1'] = ['status' => 200, 'body' => (string) json_encode(['id' => 'tr_trial1', 'status' => 'paid', 'amount' => ['value' => '9.00', 'currency' => 'EUR'], 'metadata' => ['order_id' => $order], 'sequenceType' => 'first', 'customerId' => 'cst_trial1'])];
        $responses['POST https://api.mollie.com/v2/customers/cst_trial1/subscriptions'] = ['status' => 201, 'body' => '{"id":"sub_m1"}'];
        $status = $service->handleWebhook('mollie', [], 'id=tr_trial1')['status'];
    }
    Membership::flush();
    $rows = $db->get_results('SELECT * FROM cms_user_subscriptions WHERE user_id = ? ORDER BY id', [$user]);
    $soll([200, ['cancelled', 'cancelled', 'active']], [$status, array_column($rows, 'status')], "{$provider}: bezahlt, genau ein laufendes Abo, die Testphase ist beendet");
    $soll([$provider === 'stripe' ? 'sub_t1' : 'sub_m1', $since], [$rows[2]->provider_subscription_id, $rows[2]->access_since], "{$provider}: Abo beim Anbieter gespeichert, die Uhr der Testphase läuft weiter");
    $soll([true, true], [$use($user)['closed_at'] !== null, $use($user)['converted_at'] !== null], "{$provider}: trial_uses als umgewandelt geschlossen");
    $soll([[$trial, $user, 42, 'converted']], $hooks('cms_subscription_trial_ended'), "{$provider}: Hook mit Grund converted");
    $soll([0, 0], [$trials->runDaily()['expired'], count($mails('kauf-' . $provider . '@example.test'))], "{$provider}: keine Erinnerung nach dem Kauf");
    $soll(false, $trials->extend($trial, 5)['success'], "{$provider}: die alte Testphase lässt sich nicht verlängern");
}
$soll([200, 'cancelled'], [$stripe(['id' => 'evt_t2', 'type' => 'customer.subscription.deleted', 'data' => ['object' => ['id' => 'sub_t1']]]), $db->get_var("SELECT status FROM cms_user_subscriptions WHERE provider_subscription_id = 'sub_t1'")], 'spätere Meldungen des Anbieters treffen nur das gekaufte Abo');

// ── Zuweisen eines Gratispakets, abgelaufen ohne Cron, Reste ────────────────
$events = [];
$m = $konto('mira');
$trial = $trials->start($m, 42)['subscription_id'];
$manager->assignSubscription($m, 41, 'lifetime');
$soll([[$trial, $m, 42, 'ended'], null], [$hooks('cms_subscription_trial_ended')[0] ?? null, $use($m)['converted_at']], 'Zuweisen des Gratispakets beendet die Testphase, ohne Umwandlung');
$n = $konto('nora');
$trial = $trials->start($n, 42)['subscription_id'];
$tage($n, 15);
$manager->assignSubscription($n, 43);
$soll([[$trial, $n, 42, 'expired'], null], [$hooks('cms_subscription_trial_ended')[1] ?? null, $use($n)['converted_at']], 'Kauf nach dem Ende, aber vor dem Tageslauf: abgelaufen, nicht umgewandelt');
$o = $konto('otto');
$trial = $trials->start($o, 42)['subscription_id'];
$db->execute('DELETE FROM cms_user_subscriptions WHERE id = ?', [$trial]);
$soll(['expired' => 0, 'closed' => 1, 'reminded' => 0], $trials->runDaily(), 'fehlt das Abo, schließt der Tageslauf den Eintrag');
$soll(TrialService::USED, $offer($o, 43), 'eine neue Testphase gibt es trotzdem nicht');

$p = $konto('paula');
Zugriff::einfuegen('user_group_members', ['user_id' => $p, 'group_id' => 51]);
Membership::flush();
$soll([true, 43], [$trials->start($p, 43)['success'], $paket($p)], 'teurere Testphase neben einem Gruppenpaket');

// ── Gesperrtes Konto ────────────────────────────────────────────────────────
$q = $konto('quirin');
$trials->start($q, 42);
$tage($q, 12);
$db->execute("UPDATE cms_users SET status = 'inactive' WHERE id = ?", [$q]);
$soll(0, $trials->runDaily()['reminded'], 'gesperrtes Konto: keine Mail');

Zugriff::antworte($results);
