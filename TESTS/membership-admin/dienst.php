<?php
/** Pause, Beginn und Webhooks während der Pause im Dienst. Eingebunden von run.php in der Installation, nach vorbereiten.php. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Access\Membership;
use CMS\Services\Payments\PaymentService;
use CMS\Services\Payments\PaymentSettings;
use CMS\Services\Payments\StripeGateway;
use CMS\SubscriptionManager;

$manager = SubscriptionManager::instance();
$zeile = static fn (int $id): object => $db->get_row('SELECT * FROM cms_user_subscriptions WHERE id = ?', [$id]);
$tag = static fn (int $tage): string => date('Y-m-d', (int) strtotime(date('Y-m-d') . ' 12:00:00 ' . sprintf('%+d', $tage) . ' days'));
$pausiert = static function (int $id, int $tage) use ($db): void {
    // So, als hätte die Pause schon vor Tagen begonnen.
    $db->execute('UPDATE cms_user_subscriptions SET paused_at = paused_at - INTERVAL ? DAY WHERE id = ?', [$tage, $id]);
    Membership::flush();
};
$meldungen = [];
Hooks::addAction('cms_subscription_begin_changed', static function (mixed ...$werte) use (&$meldungen): void {
    $meldungen[] = $werte;
}, 10, 4);

// ── Beginn ändern ───────────────────────────────────────────────────────────
$a = $konto('anna');
$abo = Zugriff::abo($a, 42, ['start_date' => $tag(-3) . ' 10:00:00', 'end_date' => $tag(20) . ' 10:00:00']);
$fehler = static fn (string $datum, string $bisher) => $manager->changeBegin($abo, $datum, $bisher)['error'] ?? 'kein Fehler';
$soll('Gib ein gültiges Datum an.', $fehler('2026-02-30', $tag(-3)), 'kein gültiger Kalendertag');
$soll(['Gib ein gültiges Datum an.', 'Gib ein gültiges Datum an.'], [$fehler('', $tag(-3)), $fehler('0206-01-01', $tag(-3))], 'leer oder vertipptes Jahr');
$soll('Der Beginn darf nicht in der Zukunft liegen.', $fehler($tag(1), $tag(-3)), 'Zukunft');
$soll('Der Beginn wurde inzwischen geändert. Lade die Seite neu.', $fehler($tag(-10), $tag(-4)), 'veraltete Ansicht');
$soll('Das ist schon der Beginn.', $fehler($tag(-3), $tag(-3)), 'unverändert');
$soll([null, []], [$zeile($abo)->access_since, $meldungen], 'bis dahin nichts gespeichert');
$vorher = (array) $zeile($abo);
$soll(['success' => true, 'user_id' => $a, 'plan_id' => 42, 'from' => $tag(-3), 'to' => $tag(-10)], $manager->changeBegin($abo, $tag(-10), $tag(-3)), 'geändert');
$soll(['access_since' => $tag(-10) . ' 00:00:00'], array_diff_assoc((array) $zeile($abo), $vorher), 'nur der Beginn ändert sich: Laufzeit und Preis bleiben');
$soll([[$abo, $a, $tag(-10), $tag(-3)]], $meldungen, 'Hook mit altem und neuem Tag');
$soll(10, Membership::forUser($a)[0]->day(), 'die Mitgliedschaft zählt sofort damit');

// ── Beginn in der Pause ─────────────────────────────────────────────────────
$soll(true, $manager->pauseSubscription($abo)['success'], 'pausiert');
$pausiert($abo, 4);
$soll(['Der Beginn darf nicht nach dem Beginn der Pause liegen.', true], [$fehler($tag(-2), $tag(-10)), $manager->changeBegin($abo, $tag(-9), $tag(-10))['success']], 'spätestens der Beginn der Pause');
$soll([5, []], [Membership::forUser($a)[0]->day(), Membership::plans($a)], 'der Tag steht in der Pause, kein Zugang');
$soll([42, true], [(int) ($manager->pausedSubscription($a)->plan_id ?? 0), $manager->pausedSubscription($a)->paused_at !== null], 'das pausierte Abo ist abrufbar');
$soll([41, 0], [(int) $manager->getUserSubscription($a)->id, Zugriff::abfragen(static fn () => $manager->pausedSubscription($a))], 'Limits nach dem Gratispaket, ohne weitere Abfrage');
$soll(true, $manager->resumeSubscription($abo)['success'], 'fortgesetzt');
$soll([5, null, $tag(24)], [Membership::forUser($a)[0]->day(), $manager->pausedSubscription($a), substr((string) $zeile($abo)->end_date, 0, 10)], 'Tag läuft weiter, Ende um die Pause verschoben');
$manager->endSubscription($abo);
$soll('Das Abo läuft nicht mehr.', $fehler($tag(-9), $tag(-5)), 'beendetes Abo');

// ── Gruppenpaket neben der Pause ────────────────────────────────────────────
$b = $konto('bert');
$eigenes = Zugriff::abo($b, 43, ['access_since' => $tag(-30) . ' 10:00:00', 'end_date' => $tag(30) . ' 10:00:00']);
Zugriff::einfuegen('user_group_members', ['user_id' => $b, 'group_id' => 51, 'joined_at' => $tag(-2) . ' 10:00:00']);
Membership::flush();
$soll([42, 43], (static function () use ($b): array { $p = Membership::plans($b); sort($p); return $p; })(), 'eigenes und Gruppenpaket');
$manager->pauseSubscription($eigenes);
Membership::flush();
$soll([[42], 42, 43], [Membership::plans($b), (int) $manager->getUserSubscription($b)->plan_id, (int) $manager->pausedSubscription($b)->plan_id], 'die Pause trifft nur das eigene Abo, das Gruppenpaket gilt weiter');
$soll([true, 30], [$manager->resumeSubscription($eigenes)['success'], Membership::forUser($b)[0]->day()], 'danach zählt das eigene weiter');

// ── Webhooks während der Pause ──────────────────────────────────────────────
$config = new PaymentSettings(['stripe_enabled' => '1', 'test_mode' => '1', 'recurring' => '1', 'stripe_secret_test' => 'sk_test_abcdefghijklmnop', 'stripe_webhook_secret_test' => 'whsec_pruefung', 'return_key' => str_repeat('k', 64)]);
$service = new PaymentService($db, $config, ['stripe' => new StripeGateway($config, static fn (): array => ['status' => 404, 'body' => '{}'])]);
$stripe = static function (string $typ, array $objekt) use ($service): int {
    static $nummer = 0;
    $body = (string) json_encode(['id' => 'evt_m' . ++$nummer, 'type' => $typ, 'livemode' => false, 'data' => ['object' => $objekt]]);
    $zeit = time();

    return $service->handleWebhook('stripe', ['stripe-signature' => 't=' . $zeit . ',v1=' . hash_hmac('sha256', $zeit . '.' . $body, 'whsec_pruefung')], $body)['status'];
};
$bestellung = static fn (int $user, array $werte): int => Zugriff::einfuegen('orders', $werte + ['order_number' => 'BST-' . bin2hex(random_bytes(4)), 'user_id' => $user, 'plan_id' => 42, 'customer_email' => 'x@example.test', 'amount' => 9, 'tax_amount' => 0, 'total_amount' => 9, 'currency' => 'EUR', 'status' => 'pending', 'billing_cycle' => 'monthly', 'provider' => 'stripe', 'contact_data' => '{}', 'created_at' => date('Y-m-d H:i:s')]);

// Ein Kauf während der Pause löst das pausierte Abo ab; die Uhr läuft ohne die Pause weiter.
$c = $konto('cora');
$alt = Zugriff::abo($c, 42, ['start_date' => $tag(-20) . ' 10:00:00', 'end_date' => $tag(10) . ' 10:00:00']);
$manager->pauseSubscription($alt);
$pausiert($alt, 8);
$kauf = $bestellung($c, ['provider_checkout_id' => 'cs_p1']);
$soll(200, $stripe('checkout.session.completed', ['id' => 'cs_p1', 'payment_status' => 'paid', 'amount_total' => 900, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $kauf], 'subscription' => 'sub_p1']), 'Kauf während der Pause angenommen');
Membership::flush();
$reihen = $db->get_results('SELECT * FROM cms_user_subscriptions WHERE user_id = ? ORDER BY id', [$c]);
$soll([['cancelled', 'active'], 12, false], [array_column($reihen, 'status'), Membership::forUser($c)[0]->day(), $manager->resumeSubscription($alt)['success']], 'ein laufendes Abo, zwölf genutzte Tage zählen, das alte lässt sich nicht mehr fortsetzen');
$neu = (int) $reihen[1]->id;
$soll([false, 'active'], [$manager->pauseSubscription($neu)['success'], $zeile($neu)->status], 'das neue bucht der Anbieter ab: keine Pause');

// Ein pausiertes Abo beim Anbieter (Altbestand): Die Zahlung setzt es fort.
$db->execute("UPDATE cms_user_subscriptions SET status = 'suspended', paused_at = NOW() - INTERVAL 5 DAY WHERE id = ?", [$neu]);
Membership::flush();
$stand = $zeile($neu);
$soll(200, $stripe('invoice.paid', ['id' => 'in_p2', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_p1', 'amount_paid' => 900, 'currency' => 'eur', 'lines' => ['data' => [['period' => ['end' => time() + 40 * 86400]]]]]), 'Verlängerung während der Pause angenommen');
$danach = $zeile($neu);
$soll(['active', null, 5], [$danach->status, $danach->paused_at, (int) round((strtotime($danach->access_since) - strtotime($stand->access_since)) / 86400)], 'bezahlt: läuft wieder, die Pause zählt nicht mit');
$soll(false, $manager->resumeSubscription($neu)['success'], 'ein Klick auf „Fortsetzen“ danach verschiebt nichts ein zweites Mal');
$db->execute("UPDATE cms_user_subscriptions SET status = 'suspended', paused_at = NOW() WHERE id = ?", [$neu]);
$soll([200, 'cancelled'], [$stripe('customer.subscription.deleted', ['id' => 'sub_p1']), $zeile($neu)->status], 'der Anbieter beendet das Abo während der Pause');
$soll([false, false], [$manager->resumeSubscription($neu)['success'], $manager->pauseSubscription($neu)['success']], 'danach weder fortsetzen noch pausieren');

// Erstattung während der Pause.
$d = $konto('dirk');
$bezahlt = $bestellung($d, ['provider_checkout_id' => 'cs_p3']);
$stripe('checkout.session.completed', ['id' => 'cs_p3', 'payment_status' => 'paid', 'amount_total' => 900, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $bezahlt], 'payment_intent' => 'pi_p3']);
$gekauft = (int) $db->get_var('SELECT id FROM cms_user_subscriptions WHERE user_id = ?', [$d]);
$soll(true, $manager->pauseSubscription($gekauft)['success'], 'einmalig bezahltes Abo lässt sich pausieren');
$soll([200, 'cancelled'], [$stripe('charge.refunded', ['refunded' => true, 'amount_refunded' => 900, 'payment_intent' => 'pi_p3', 'currency' => 'eur']), $zeile($gekauft)->status], 'Erstattung während der Pause beendet das Abo');

Zugriff::antworte($results);
