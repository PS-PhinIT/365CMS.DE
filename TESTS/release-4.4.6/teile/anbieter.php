<?php
declare(strict_types=1);

// Teil von release-4.4.6: Zahlungsanbieter (Tarifwechsel, Kontolöschung, Erstattung, Ereignisse, Bestellungen löschen).
// Die Anbieter sind nachgebildet; Einzelfälle der Gateways prüft TESTS/payments.

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446anbieter');
$pdo = $site->pdo();
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
foreach (['/admin/orders', '/admin/data-requests'] as $path) {
    $site->request($path, $jar); // legt die Tabellen an
}
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, is_active) VALUES (31, 'Basis', 'basis', 10, 1), (32, 'Pro', 'pro', 50, 1)");

// Mollie führt Abos je Kunde und legt für jeden Checkout einen neuen Kunden an.
$provider = <<<'CODE'
use CMS\Services\Payments\{PaymentService, PaymentSettings, StripeGateway, MollieGateway};
$_SERVER['REQUEST_URI'] = '/';
$db = CMS\Database::instance();
$calls = [];
$mollie = ['n' => random_int(1000, 900000), 'payments' => [], 'subs' => []];
$transport = static function (string $method, string $url, string $body) use (&$mollie, &$calls): array {
    $path = substr($url, strpos($url, '/v') + 4);
    $calls[] = $method . ' ' . $path;
    $answer = static fn (int $status, array $data): array => ['status' => $status, 'body' => (string) json_encode($data)];
    $data = (array) json_decode($body, true);
    if (str_contains($url, 'stripe')) {
        return $method === 'DELETE' ? $answer(200, ['status' => 'canceled']) : $answer(404, []);
    }
    if ($method === 'POST') {
        $n = ++$mollie['n'];
        if ($path === 'customers') {
            return $answer(201, ['id' => 'cst_kunde' . $n]);
        }
        if ($path === 'payments') {
            $payment = ['id' => 'tr_zahl' . $n, 'status' => 'paid'] + $data;
            $mollie['payments'][$payment['id']] = $payment;

            return $answer(201, $payment + ['_links' => ['checkout' => ['href' => 'https://pay.example/' . $n]]]);
        }
        $mollie['subs']['sub_abo' . $n] = explode('/', $path)[1];

        return $answer(201, ['id' => 'sub_abo' . $n]);
    }
    if ($method === 'GET') {
        return isset($mollie['payments'][basename($path)]) ? $answer(200, $mollie['payments'][basename($path)]) : $answer(404, []);
    }
    if (($mollie['subs'][basename($path)] ?? '') !== explode('/', $path)[1]) {
        return $answer(404, []);
    }
    unset($mollie['subs'][basename($path)]);

    return $answer(200, ['status' => 'canceled']);
};
$settings = new PaymentSettings(['stripe_enabled' => '1', 'mollie_enabled' => '1', 'test_mode' => '1', 'recurring' => '1', 'stripe_secret_test' => 'sk_test_abcdefghijklmnop',
    'stripe_webhook_secret_test' => 'whsec_testgeheimnis1234567890', 'mollie_key_test' => 'test_abcdefghijklmnopqrstuvwxyz', 'return_key' => str_repeat('k', 64)]);
$payments = new PaymentService($db, $settings, ['stripe' => new StripeGateway($settings, $transport), 'mollie' => new MollieGateway($settings, $transport)]);
(new ReflectionProperty(PaymentService::class, 'instance'))->setValue(null, $payments);
$buy = static function (int $user, int $plan, string $cycle = 'monthly') use ($db, $payments): void {
    $id = (int) $db->insert('orders', ['order_number' => uniqid('B'), 'user_id' => $user, 'plan_id' => $plan, 'customer_name' => 'K', 'customer_email' => 'k@example.test',
        'amount' => 10, 'total_amount' => 10, 'currency' => 'EUR', 'status' => 'pending', 'billing_cycle' => $cycle]);
    $payments->startCheckout($id, 'mollie', 'http://127.0.0.1');
    $payments->handleWebhook('mollie', [], 'id=' . $db->get_var("SELECT provider_checkout_id FROM cms_orders WHERE id = {$id}"));
};
CODE;
$run = static function (string $code) use ($site, $provider): mixed {
    $output = $site->runPhp($provider . "\n" . $code);

    return json_decode($output, true) ?? $output;
};
$alerts = static fn (): array => $pdo->query('SELECT alert_key FROM cms_alert_state ORDER BY alert_key')->fetchAll(PDO::FETCH_COLUMN);
$post = static function (string $path, array $fields) use ($site, $jar): string {
    $token = LiveSite::csrfToken($site->request($path, $jar)['body']);
    $site->request($path, $jar, ['csrf_token' => $token] + $fields);

    return html_entity_decode($site->request($path, $jar)['body']);
};
$order = static function (int $id, ?int $user, array $values) use ($pdo): void {
    $row = $values + ['id' => $id, 'order_number' => 'BST-' . $id, 'user_id' => $user, 'plan_id' => 32, 'customer_name' => 'Kim Kunde', 'customer_email' => 'kim@example.test', 'forename' => 'Kim',
        'lastname' => 'Kunde', 'email' => 'kim@example.test', 'street' => 'Weg 1', 'zip' => '10115', 'city' => 'Berlin', 'country' => 'DE', 'amount' => 42.02, 'tax_amount' => 7.98, 'total_amount' => 50,
        'currency' => 'EUR', 'status' => 'paid', 'billing_cycle' => 'monthly', 'payment_method' => 'stripe', 'provider' => 'stripe'];
    $pdo->prepare('INSERT INTO cms_orders (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
};
$subscribe = static function (int $user, string $providerId) use ($pdo): void {
    $pdo->prepare("INSERT INTO cms_user_subscriptions (user_id, plan_id, status, billing_cycle, start_date, end_date, provider, provider_subscription_id)
        VALUES (?, 32, 'active', 'monthly', NOW(), NOW() + INTERVAL 1 MONTH, 'stripe', ?)")->execute([$user, $providerId]);
};

T::run('Paketwechsel bei Mollie: nur das neue Abo läuft weiter', static function () use ($site, $run, $alerts): void {
    $user = $site->createUser('wechsel', 'Konto-2026!xyz', 'member', 'wechsel@example.test');
    $result = $run("\$buy({$user}, 31); \$first = array_keys(\$mollie['subs']); \$buy({$user}, 32); \$second = array_keys(\$mollie['subs']); \$buy({$user}, 32, 'yearly');
        echo json_encode([\$first, \$second, array_keys(\$mollie['subs']), \$db->get_var(\"SELECT provider_subscription_id FROM cms_user_subscriptions WHERE user_id = {$user} AND status = 'active'\")]);");
    T::check(is_array($result) && count($result[0]) === 1 && count($result[1]) === 1 && $result[0] !== $result[1], 'anderes Paket: ein neues Abo beim Anbieter');
    T::check(is_array($result) && $result[2] === [$result[3]] && $result[2] !== $result[1], 'monatlich zu jährlich: nur das hier geführte Abo');
    T::same([], $alerts(), 'kein Alarm');
});

T::run('Kontolöschung beendet das Anbieter-Abo', static function () use ($site, $run, $pdo, $post, $alerts, $subscribe): void {
    $user = $site->createUser('loeschen1', 'Konto-2026!xyz', 'member', 'loeschen1@example.test');
    $result = $run("\$buy({$user}, 31); \$calls = []; \$ok = CMS\\Services\\UserService::getInstance()->deleteUser({$user}, true);
        echo json_encode([\$ok, \$mollie['subs'], count(preg_grep('/^DELETE/', \$calls))]);");
    T::same([true, [], 1], $result, 'endgültig gelöscht, ein Kündigungsaufruf');

    // Hier ist kein Anbieter eingerichtet: Die Löschung läuft durch, Alarm und Meldung nennen das Abo.
    $user = $site->createUser('loeschen2', 'Konto-2026!xyz', 'member', 'loeschen2@example.test');
    $subscribe($user, 'sub_Verwaltung1');
    $body = $post('/admin/users', ['action' => 'delete', 'id' => $user]);
    T::check(str_contains($body, 'stripe sub_Verwaltung1'), 'Benutzerverwaltung: Meldung nennt das offene Abo');
    $user = $site->createUser('loeschen3', 'Konto-2026!xyz', 'member', 'loeschen3@example.test');
    $subscribe($user, 'sub_Antrag1');
    $pdo->exec("INSERT INTO cms_privacy_requests (type, status, user_id, email, name, created_at, execute_after)
        VALUES ('deletion', 'processing', {$user}, 'loeschen3@example.test', 'L', NOW() - INTERVAL 31 DAY, NOW() - INTERVAL 1 DAY)");
    $body = $post('/admin/data-requests', ['scope' => 'deletion', 'action' => 'execute', 'id' => $pdo->lastInsertId()]);
    T::check(str_contains($body, 'stripe sub_Antrag1'), 'Löschantrag: Meldung nennt das offene Abo');
    $bulk = [];
    foreach ([4, 5] as $n) {
        $bulk[] = $user = $site->createUser('loeschen' . $n, 'Konto-2026!xyz', 'member', "loeschen{$n}@example.test");
        $subscribe($user, 'sub_Sammel' . $n);
    }
    $body = $post('/admin/users', ['action' => 'bulk', 'bulk_action' => 'hard_delete', 'bulk_confirmed' => '1', 'ids' => $bulk]);
    T::check(str_contains($body, 'stripe sub_Sammel4, stripe sub_Sammel5'), 'Sammelaktion: Meldung nennt die offenen Abos');
    T::same(['0', '0'], [(string) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE username LIKE 'loeschen%'")->fetchColumn(),
        (string) $pdo->query("SELECT COUNT(*) FROM cms_user_subscriptions WHERE provider_subscription_id IN ('sub_Verwaltung1', 'sub_Antrag1', 'sub_Sammel4', 'sub_Sammel5')")->fetchColumn()], 'Konten und Abos sind gelöscht');
    $expected = ['payment.recurring_open:sub_antrag1', 'payment.recurring_open:sub_sammel4', 'payment.recurring_open:sub_sammel5', 'payment.recurring_open:sub_verwaltung1'];
    T::same($expected, $alerts(), 'je ein Alarm');

    // Löschantrag für das eigene Konto: abgelehnt, bevor Abos beendet oder Daten gelöscht werden.
    $own = (int) $pdo->query("SELECT id FROM cms_users WHERE username = " . $pdo->quote(LiveSite::ADMIN_USER))->fetchColumn();
    $subscribe($own, 'sub_Eigenes1');
    $pdo->exec("INSERT INTO cms_privacy_requests (type, status, user_id, email, name, created_at, execute_after)
        VALUES ('deletion', 'processing', {$own}, 'admin@example.test', 'A', NOW() - INTERVAL 31 DAY, NOW() - INTERVAL 1 DAY)");
    $body = $post('/admin/data-requests', ['scope' => 'deletion', 'action' => 'execute', 'id' => $pdo->lastInsertId()]);
    T::check(str_contains($body, 'Dein eigenes Konto kannst Du nicht löschen.'), 'eigenes Konto: abgelehnt');
    T::same([$expected, null], [$alerts(), $pdo->query("SELECT cancelled_at FROM cms_user_subscriptions WHERE provider_subscription_id = 'sub_Eigenes1'")->fetchColumn()], 'eigenes Konto: Abo unberührt');
});

T::run('Von Hand erstattet: Meldung nennt offene Schritte, die Anbieter-Meldung holt sie nach', static function () use ($site, $run, $pdo, $post, $order, $subscribe): void {
    $site->runPhp('CMS\Services\Payments\InvoiceService::getInstance()->saveSettings(["number_format" => "RE-{YYYY}-{NNNN}", "cancellation_format" => "ST-{YYYY}-{NNNN}", "tax_mode" => "standard",
        "sender_name" => "Firma", "sender_street" => "Weg 1", "sender_zip" => "10115", "sender_city" => "Berlin", "tax_number" => "12/345"]);');
    foreach (['refunded' => 101, 'cancelled' => 102] as $status => $id) {
        $user = $site->createUser('erstattet' . $id, 'Konto-2026!xyz', 'member', "erstattet{$id}@example.test");
        $order($id, $user, ['provider_checkout_id' => 'cs_' . $id, 'payment_ref' => 'pi_' . $id, 'paid_at' => date('Y-m-d H:i:s')]);
        $subscribe($user, 'sub_hand' . $id);
        $site->runPhp("CMS\\Services\\Payments\\InvoiceService::getInstance()->createForOrder({$id});");
        $number = (string) $pdo->query("SELECT invoice_number FROM cms_invoices WHERE order_id = {$id}")->fetchColumn();
        $body = $post('/admin/orders', ['action' => 'update_status', 'id' => $id, 'status' => $status]);
        T::check($number !== '' && str_contains($body, "Rechnung {$number} stornieren") && str_contains($body, 'aktive Abo des Kontos') && str_contains($body, 'den Betrag bei Stripe erstatten'), "{$status}: offene Schritte genannt");

        $refund = static fn (string $event): string => "\$payments->receive('stripe', StripeGateway::mapEvent(['id' => '{$event}', 'type' => 'charge.refunded', 'data' => ['object' => ['refunded' => true, 'amount_refunded' => 5000, 'currency' => 'eur', 'payment_intent' => 'pi_{$id}']]]))";
        T::same(['processed', 'ignored', ["DELETE subscriptions/sub_hand{$id}"]], $run('echo json_encode([' . $refund('evt_a' . $id) . ', ' . $refund('evt_b' . $id) . ', $calls]);'), "{$status}: nachgeholt, zweite Meldung ohne Wirkung");
        T::same([$status, 'cancelled', '1'], [(string) $pdo->query("SELECT status FROM cms_orders WHERE id = {$id}")->fetchColumn(),
            (string) $pdo->query("SELECT status FROM cms_user_subscriptions WHERE user_id = {$user}")->fetchColumn(),
            (string) $pdo->query("SELECT COUNT(*) FROM cms_invoices WHERE order_id = {$id} AND cancels_invoice_id IS NOT NULL")->fetchColumn()], "{$status}: eine Stornorechnung, Abo beendet");
    }

    // Inzwischen von Hand zugewiesen: Das Paket gehört nicht zur erstatteten Bestellung.
    $user = $site->createUser('zugewiesen', 'Konto-2026!xyz', 'member', 'zugewiesen@example.test');
    $order(103, $user, ['status' => 'refunded', 'payment_ref' => 'pi_103', 'paid_at' => date('Y-m-d H:i:s')]);
    $pdo->exec("INSERT INTO cms_user_subscriptions (user_id, plan_id, status, billing_cycle, start_date) VALUES ({$user}, 32, 'active', 'monthly', NOW())");
    $run("\$payments->receive('stripe', StripeGateway::mapEvent(['id' => 'evt_c', 'type' => 'charge.refunded', 'data' => ['object' => ['refunded' => true, 'currency' => 'eur', 'payment_intent' => 'pi_103']]]));");
    T::same('active', (string) $pdo->query("SELECT status FROM cms_user_subscriptions WHERE user_id = {$user}")->fetchColumn(), 'von Hand zugewiesenes Paket bleibt');
});

T::run('Bestellung mit offenem Checkout lässt sich nicht löschen', static function () use ($pdo, $post, $order): void {
    $exists = static fn (int $id): bool => (int) $pdo->query("SELECT COUNT(*) FROM cms_orders WHERE id = {$id}")->fetchColumn() === 1;
    $order(201, null, ['status' => 'pending', 'provider_checkout_id' => 'cs_201']);
    $body = $post('/admin/orders', ['action' => 'delete', 'id' => 201]);
    T::check($exists(201) && str_contains($body, 'Bitte storniere sie, statt sie zu löschen.'), 'offen: abgelehnt mit Hinweis');
    $post('/admin/orders', ['action' => 'update_status', 'id' => 201, 'status' => 'cancelled']);
    $post('/admin/orders', ['action' => 'delete', 'id' => 201]);
    T::check($exists(201), 'storniert: ebenfalls, der Checkout läuft noch');
    $pdo->exec("INSERT INTO cms_payment_events (provider, provider_event_id, type, order_id, status, payload_hash, received_at) VALUES ('stripe', 'evt_ende', 'checkout.session.expired', 201, 'ignored', REPEAT('0', 64), UTC_TIMESTAMP())");
    $post('/admin/orders', ['action' => 'delete', 'id' => 201]);
    T::check(!$exists(201), 'Checkout beim Anbieter beendet: löschbar');
    $order(202, null, ['status' => 'cancelled', 'provider_checkout_id' => 'cs_202', 'created_at' => date('Y-m-d H:i:s', time() - 15 * 86400)]);
    $order(203, null, ['status' => 'pending', 'provider' => null, 'payment_method' => 'invoice']);
    foreach ([202 => 'nach 14 Tagen', 203 => 'ohne Online-Zahlung'] as $id => $label) {
        $post('/admin/orders', ['action' => 'delete', 'id' => $id]);
        T::check(!$exists($id), $label . ': löschbar');
    }
});

T::run('Ereignis nach Prozessabbruch', static function () use ($site, $provider, $pdo, $order): void {
    $order(301, null, ['status' => 'pending', 'provider_checkout_id' => 'cs_301']);
    $receive = "\$payments->receive('stripe', StripeGateway::mapEvent(['id' => 'evt_301', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_301', 'payment_status' => 'paid',
        'amount_total' => 5000, 'currency' => 'eur', 'metadata' => ['order_id' => '301'], 'payment_intent' => 'pi_301']]]))";
    $status = static fn (): string => (string) $pdo->query('SELECT status FROM cms_orders WHERE id = 301')->fetchColumn();
    $pdo->exec("INSERT INTO cms_payment_events (provider, provider_event_id, type, status, payload_hash, received_at) VALUES ('stripe', 'evt_301', 'checkout.session.completed', 'received', REPEAT('0', 64), UTC_TIMESTAMP())");
    T::same(['busy', 'pending'], [$site->runPhp($provider . "\necho {$receive};"), $status()], 'frisch liegengeblieben: Anbieter soll wiederholen');
    $pdo->exec("UPDATE cms_payment_events SET received_at = UTC_TIMESTAMP() - INTERVAL 6 MINUTE WHERE provider_event_id = 'evt_301'");
    T::same(['processed duplicate', 'paid'], [$site->runPhp($provider . "\necho {$receive}, ' ', {$receive};"), $status()], 'nach fünf Minuten genau einmal verarbeitet');
});

$assertCleanLogs($site);
