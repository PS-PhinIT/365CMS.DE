<?php
declare(strict_types=1);

// Teil von release-4.4.6: Kasse, Rechnungen, Pakete, Bestellungen, Zahlenfelder.

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446geschaeft');
$pdo = $site->pdo();
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$password = 'Sehr-Langes-Kennwort-1!';

$value = static function (string $sql, array $params = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
};
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare('INSERT INTO cms_' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$option = static function (string $name, string $text) use ($pdo): void {
    $pdo->prepare('DELETE FROM cms_settings WHERE option_name = ?')->execute([$name]);
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?)')->execute([$name, $text]);
};
/** Formular absenden; Antwort des POST und die Meldung der Folgeseite. */
$act = static function (string $path, array $post, string $after = '') use ($site, $jar): array {
    $form = $site->request($path, $jar)['body'];
    $token = $after === '' ? LiveSite::pageToken($form) : LiveSite::csrfToken($form, $after);
    $response = $site->request($path, $jar, ['csrf_token' => $token] + $post);
    $page = $response['location'] !== '' ? $site->request((string) (preg_replace('~^https?://[^/]+~', '', $response['location'])), $jar)['body'] : $response['body'];
    preg_match_all('~<div class="alert[^>]*>.*?</div>~s', $page, $alerts);

    return ['location' => $response['location'], 'status' => $response['status'], 'message' => html_entity_decode(strip_tags(implode(' ', $alerts[0]))), 'body' => $page];
};
$json = static function (string $output): mixed {
    return preg_match('/#(.*)#/s', $output, $match) === 1 ? json_decode($match[1], true) : $output;
};
$order = static function (array $row = []) use ($insert): int {
    static $number = 0;

    return $insert('orders', $row + [
        'order_number' => 'T-' . ++$number, 'plan_id' => 901, 'amount' => '100.00', 'tax_amount' => '19.00', 'total_amount' => '119.00', 'status' => 'paid',
        'forename' => 'Erika', 'lastname' => 'Muster', 'street' => 'Hauptstraße 1', 'zip' => '12345', 'city' => 'Musterstadt', 'country' => 'DE',
        'email' => 'kundin@example.test', 'customer_email' => 'kundin@example.test', 'payment_method' => 'invoice', 'created_at' => '2026-01-10 10:00:00', 'updated_at' => '2026-01-10 10:00:00',
    ]);
};
$invoice = static function (int $orderId, array $row = []) use ($insert): int {
    static $number = 0;
    $number++;

    return $insert('invoices', $row + [
        'invoice_number' => sprintf('X-%05d', $number), 'sequence_key' => 'X-#', 'sequence_number' => $number, 'type' => 'invoice', 'order_id' => $orderId, 'user_id' => null,
        'issued_at' => date('Y-m-d H:i:s', 1767225600 + $number * 60), 'net_total' => '100.00', 'tax_total' => '19.00', 'gross_total' => '119.00', 'currency' => 'EUR',
        'tax_mode' => 'standard', 'snapshot_json' => '{"customer":{"name":"Kunde ' . $number . '"}}', 'pdf_path' => 'x.pdf', 'pdf_sha256' => str_repeat('0', 64), 'created_at' => '2026-01-01 00:00:00',
    ]);
};
$checkout = static function (string $query, array $post) use ($site, $pdo): array {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $visitor = $site->newJar();
    $form = $site->request('/orders.php?' . $query, $visitor)['body'];
    $response = $site->request('/orders.php?' . $query, $visitor, $post + [
        'csrf_token' => LiveSite::csrfToken($form, 'checkout-form-section'), 'first_name' => 'Erika', 'last_name' => 'Muster', 'address' => 'Hauptstraße 1',
        'zip' => '12345', 'city' => 'Musterstadt', 'country' => 'DE', 'email' => 'kasse@example.test', 'payment_method' => 'invoice',
    ]);

    return ['form' => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($form)))), 'body' => $response['body']];
};

$pdo->exec('DELETE FROM cms_subscription_plans');
foreach ([[901, 'Starter', 9.99, 99.0], [902, 'Profi', 49.99, 499.0], [903, 'Gruppenpaket', 5.0, 50.0]] as $sort => [$id, $name, $monthly, $yearly]) {
    $insert('subscription_plans', ['id' => $id, 'name' => $name, 'slug' => strtolower($name), 'price_monthly' => $monthly, 'price_yearly' => $yearly, 'is_active' => 1, 'sort_order' => $sort, 'plugin_experts' => 1, 'limit_experts' => 50]);
}
foreach (['sender_name' => 'Muster GmbH', 'sender_street' => 'Weg 1', 'sender_zip' => '10115', 'sender_city' => 'Berlin', 'sender_country' => 'DE', 'tax_number' => '12/345/67890', 'send_mail' => '0'] as $key => $text) {
    $site->runPhp('CMS\Services\SettingsService::getInstance()->setMany("invoices", [' . var_export($key, true) . ' => ' . var_export($text, true) . ']);');
}

T::run('Rechnung: Steuersatz entspricht bei jedem Betrag dem berechneten', static function () use ($site, $json, $checkout, $value, $pdo, $option): void {
    $code = <<<'PHP'
        $source = file_get_contents(ABSPATH . 'orders.php');
        $start = strpos($source, 'function cms_checkout_calculate_totals(');
        eval(substr($source, $start, strpos($source, "\n}\n", $start) + 2 - $start));
        $wrong = [];
        foreach ([[7, 7], [19, 19], [20, 20], [19, 7]] as [$rate, $configured]) {
            foreach ([true, false] as $included) {
                // Nach einer Änderung des Satzes ist er erst ab einigen Euro eindeutig erkennbar.
                for ($cents = $rate === $configured ? 50 : 300; $cents <= 5000; $cents++) {
                    $t = cms_checkout_calculate_totals($cents / 100, $rate, $included);
                    if (CMS\Services\Payments\InvoiceService::taxRate($t['net_amount'], $t['tax_amount'], (float) $configured) !== (float) $rate) {
                        $wrong[] = $rate . '/' . $configured . '/' . $cents;
                    }
                }
            }
        }
        $other = [CMS\Services\Payments\InvoiceService::taxRate(100.0, 7.7, 19.0), CMS\Services\Payments\InvoiceService::taxRate(100.0, 0.0, 19.0), CMS\Services\Payments\InvoiceService::taxRate(0.0, 0.0, null)];
        echo '#' . json_encode([count($wrong), array_slice($wrong, 0, 5), $other]) . '#';
        PHP;
    T::same([0, [], [7.7, 0, 0]], $json($site->runPhp($code)), 'alle Centbeträge von 0,50 bis 50,00 Euro mit 7, 19 und 20 Prozent');

    $checkout('plan=901', []);
    $id = (int) $value('SELECT MAX(id) FROM cms_orders');
    $pdo->exec("UPDATE cms_orders SET status = 'paid', paid_at = '2026-02-01 10:00:00' WHERE id = {$id}");
    $result = $json($site->runPhp('require_once ABSPATH . "assets/autoload.php"; $r = CMS\Services\Payments\InvoiceService::getInstance()->createForOrder(' . $id . '); $s = $r["invoice"]["snapshot"] ?? []; echo "#" . json_encode([$r["error"] ?? "", $s["items"][0]["tax_rate"] ?? null, $s["totals"]["by_rate"][0]["rate"] ?? null]) . "#";'));
    T::same(['', 19, 19], $result, '9,99 Euro über die Kasse: 19 % statt 19,07 %');
});

T::run('Kasse: PLZ und Ort sind auch auf dem Server Pflicht', static function () use ($checkout, $value): void {
    $before = (int) $value('SELECT COUNT(*) FROM cms_orders');
    foreach ([['zip' => ''], ['zip' => ' '], ['city' => ''], ['city' => ' ']] as $post) {
        T::check(str_contains($checkout('plan=901', $post)['body'], 'Bitte füllen Sie alle Pflichtfelder aus'), 'abgelehnt: ' . json_encode($post));
    }
    T::same($before, (int) $value('SELECT COUNT(*) FROM cms_orders'), 'keine Bestellung gespeichert');
    $checkout('plan=901', ['zip' => '0']);
    T::same($before + 1, (int) $value('SELECT COUNT(*) FROM cms_orders'), 'der Wert 0 gilt als ausgefüllt');
});

T::run('Kleinunternehmer: Kasse und Rechnung ohne Mehrwertsteuer', static function () use ($site, $checkout, $value, $option, $act, $jar): void {
    $mode = static fn (string $mode): string => $site->runPhp('CMS\Services\SettingsService::getInstance()->setMany("invoices", ["tax_mode" => "' . $mode . '"]);');
    $standard = $checkout('plan=902', []);
    T::check(str_contains($standard['form'], 'MwSt. (19 %)') && str_contains($standard['form'], 'inkl. MwSt.'), 'Regelbesteuerung unverändert');
    $mode('small_business');
    $option('tax_included', '0');
    $small = $checkout('plan=902', []);
    T::check(!str_contains($small['form'], 'MwSt.') && str_contains($small['form'], '§ 19 UStG') && str_contains($small['form'], '49,99'), 'Kasse nennt § 19 statt Mehrwertsteuer');
    T::same('49.99|0.00|49.99', $value("SELECT CONCAT(amount, '|', tax_amount, '|', total_amount) FROM cms_orders ORDER BY id DESC LIMIT 1"), 'auch bei Nettopreisen kein Aufschlag');
    T::check(str_contains(strip_tags($site->request('/admin/packages', $jar)['body']), 'Kleinunternehmer'), 'Hinweis beim Steuersatz der Pakete');
    $option('tax_included', '1');
    $mode('standard');
});

T::run('Verlängerung: Wechsel des Steuermodus seit der letzten Zahlung', static function () use ($site, $order, $insert, $invoice, $value, $json, $pdo, $password): void {
    $user = $site->createUser('verlaengert446', $password, 'member', 'verlaengert446@example.test');
    $renew = static function (string $mode, array $template, string $billedAs) use ($site, $order, $insert, $invoice, $value, $json, $pdo, $user): array {
        static $run = 0;
        $run++;
        $id = $order($template + ['user_id' => $user, 'provider' => 'stripe', 'payment_method' => 'stripe', 'paid_at' => '2026-01-10 10:00:00']);
        $invoice($id, ['tax_mode' => $billedAs, 'user_id' => $user]);
        $insert('user_subscriptions', ['user_id' => $user, 'plan_id' => 901, 'status' => 'active', 'billing_cycle' => 'monthly', 'start_date' => '2026-01-10 10:00:00', 'provider' => 'stripe', 'provider_subscription_id' => 'sub_446_' . $run]);
        $site->runPhp('CMS\Services\SettingsService::getInstance()->setMany("invoices", ["tax_mode" => ' . var_export($mode, true) . ']);');
        $output = $site->runPhp('require_once ABSPATH . "assets/autoload.php";
            $service = new CMS\Services\Payments\PaymentService(null, new CMS\Services\Payments\PaymentSettings(["test_mode" => "0", "stripe_enabled" => "1", "recurring" => "1", "stripe_secret_live" => "sk_live_abcdefghijklmnop", "stripe_webhook_secret_live" => "whsec_abcdefghijklmnop"]));
            $body = json_encode(["id" => "evt_446_' . $run . '", "type" => "invoice.paid", "livemode" => true, "data" => ["object" => ["id" => "in_446_' . $run . '", "billing_reason" => "subscription_cycle", "subscription" => "sub_446_' . $run . '", "amount_paid" => 11900, "currency" => "eur"]]]);
            $time = time();
            $result = $service->handleWebhook("stripe", ["stripe-signature" => "t={$time},v1=" . hash_hmac("sha256", "{$time}.{$body}", "whsec_abcdefghijklmnop")], $body);
            echo "#" . json_encode($result) . "#";');
        $renewal = (int) $value('SELECT id FROM cms_orders WHERE payment_ref = ?', ['in_446_' . $run]);
        $site->runPhp('require_once ABSPATH . "assets/autoload.php"; CMS\Services\Payments\InvoiceService::getInstance()->createForOrder(' . $renewal . ');');
        $result = [
            (string) $value("SELECT CONCAT(amount, '|', tax_amount, '|', total_amount) FROM cms_orders WHERE id = ?", [$renewal]),
            (string) $value("SELECT CONCAT(tax_mode, '|', net_total, '|', tax_total, '|', gross_total) FROM cms_invoices WHERE order_id = ?", [$renewal]),
        ];
        if ($renewal === 0) {
            $result[] = $output;
        }
        $pdo->exec("DELETE FROM cms_invoices WHERE user_id = {$user}");
        $pdo->exec("DELETE FROM cms_orders WHERE user_id = {$user}");
        $pdo->exec("DELETE FROM cms_user_subscriptions WHERE user_id = {$user}");

        return $result;
    };
    $site->runPhp('CMS\Services\SettingsService::getInstance()->setMany("invoices", ["exempt_note" => "Steuerfrei nach § 4 Nr. 21 UStG"]);');
    $free = ['amount' => '119.00', 'tax_amount' => '0.00'];
    T::same(['100.00|19.00|119.00', 'standard|100.00|19.00|119.00'], $renew('standard', [], 'standard'), 'unverändert: Beträge der Vorlage');
    T::same(['119.00|0.00|119.00', 'small_business|119.00|0.00|119.00'], $renew('small_business', [], 'standard'), 'jetzt Kleinunternehmer: Bestellung und Rechnung ohne Steuer');
    T::same(['100.00|19.00|119.00', 'standard|100.00|19.00|119.00'], $renew('standard', $free, 'small_business'), 'nicht mehr Kleinunternehmer: Steuer im gleichen Gesamtbetrag');
    T::same(['119.00|0.00|119.00', 'standard|119.00|0.00|119.00'], $renew('standard', $free, 'standard'), 'steuerfrei verkauft: bleibt steuerfrei');
});

T::run('Zahlenfelder: leer oder keine Zahl behält den bisherigen Wert', static function () use ($act, $value, $option, $site, $json): void {
    foreach (['tax_rate' => '19', 'grace_period_days' => '3', 'notification_before_expiry' => '7'] as $key => $text) {
        $option($key, $text);
    }
    $form = ['action' => 'save_package_settings', 'subscription_enabled' => '1', 'auto_renewal' => '1', 'tax_included' => '1', 'payment_methods' => 'invoice'];
    $read = static fn (): array => array_map(static fn (string $key): string => (string) $value('SELECT option_value FROM cms_settings WHERE option_name = ?', [$key]), ['tax_rate', 'grace_period_days', 'notification_before_expiry']);
    $result = $act('/admin/packages', $form + ['tax_rate' => '', 'grace_period_days' => 'abc', 'notification_before_expiry' => ' ']);
    T::same(['19', '3', '7'], $read(), 'Pakete: Werte unverändert');
    T::check(str_contains($result['message'], 'Steuersatz') && str_contains($result['message'], 'Kulanzzeit'), 'Meldung nennt die Felder', $result['message']);
    $act('/admin/packages', $form + ['tax_rate' => '0', 'grace_period_days' => '999', 'notification_before_expiry' => '5']);
    T::same(['0', '365', '5'], $read(), 'echte 0 gilt, Grenzen wie bisher');
    $act('/admin/packages', $form + ['tax_rate' => '19', 'grace_period_days' => '3', 'notification_before_expiry' => '7']);

    $quotas = static fn (): array => (array) $json($site->runPhp('$q = CMS\Services\AI\AiSettingsService::getInstance(); echo "#" . json_encode([$q->getQuotas()["monthly_requests_per_provider"], $q->getQuotas()["daily_requests_per_user"], $q->getConfiguration()["logging"]["retention_days"]]) . "#";'));
    $act('/admin/ai-settings', ['action' => 'save_quotas', 'tab' => 'quotas', 'monthly_requests_per_provider' => '4000', 'daily_requests_per_user' => '30']);
    $act('/admin/ai-settings', ['action' => 'save_logging', 'tab' => 'logging', 'retention_days' => '365']);
    T::same([4000, 30, 365], $quotas(), 'KI: gültige Werte gespeichert');
    $result = $act('/admin/ai-settings', ['action' => 'save_quotas', 'tab' => 'quotas', 'monthly_requests_per_provider' => '', 'daily_requests_per_user' => '']);
    $act('/admin/ai-settings', ['action' => 'save_logging', 'tab' => 'logging', 'retention_days' => '']);
    T::same([4000, 30, 365], $quotas(), 'KI: leere Felder ändern nichts');
    T::check(str_contains($result['message'], 'Anfragen pro Provider / Monat'), 'KI: Meldung nennt das Feld', $result['message']);

    $landing = ['action' => 'save_content', 'content_type' => 'posts'];
    $act('/admin/landing-page?tab=content', $landing + ['posts_count' => '12']);
    $act('/admin/landing-page?tab=content', $landing + ['posts_count' => '']);
    T::check(str_contains($site->runPhp('echo "#" . CMS\Services\LandingPageService::getInstance()->getContentSettings()["posts_count"] . "#";'), '#5#'), 'Startseite: geleerte Anzahl ergibt den Standard');

    $feature = ['action' => 'save_feature', 'title' => 'Kachel 446', 'icon' => 'star'];
    $act('/admin/landing-page?tab=content', $feature + ['sort_order' => '7']);
    $featureId = (int) $value("SELECT id FROM cms_landing_sections WHERE type = 'feature' AND data LIKE '%Kachel 446%'");
    $act('/admin/landing-page?tab=content', $feature + ['feature_id' => (string) $featureId, 'sort_order' => '']);
    T::same('7', (string) $value('SELECT sort_order FROM cms_landing_sections WHERE id = ?', [$featureId]), 'Startseite: Reihenfolge einer Kachel bleibt');

    $pack = ['action' => 'save', 'id' => '902', 'name' => 'Profi', 'slug' => 'profi', 'is_active' => '1', 'plugin_experts' => '1'];
    $act('/admin/packages', $pack + ['price_monthly' => '49.99', 'price_yearly' => '499', 'limit_experts' => '']);
    T::same('50', (string) $value('SELECT limit_experts FROM cms_subscription_plans WHERE id = 902'), 'Paket: geleertes Limit sperrt nichts');
    $result = $act('/admin/packages', $pack + ['price_monthly' => '', 'price_yearly' => '499', 'limit_experts' => '50']);
    T::same('49.99', (string) $value('SELECT price_monthly FROM cms_subscription_plans WHERE id = 902'), 'Paket: ohne Monatspreis abgelehnt: ' . $result['message']);
});

T::run('Paketeinstellungen: jedes Feld wird auch gelesen', static function () use ($site, $jar): void {
    $root = dirname(__DIR__, 3) . '/CMS/';
    preg_match('/PACKAGE_SETTINGS_KEYS = \[(.*?)\];/s', (string) file_get_contents($root . 'admin/modules/subscriptions/SubscriptionSettingsModule.php'), $block);
    preg_match_all("/^\s+'(\w+)'/m", $block[1], $keys);
    $sources = '';
    foreach (['orders.php', 'core', 'admin', 'includes', 'member', 'themes', 'plugins', 'assets/js'] as $path) {
        $files = is_file($root . $path) ? [new SplFileInfo($root . $path)] : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $path, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (in_array($file->getExtension(), ['php', 'js'], true) && !in_array($file->getFilename(), ['SubscriptionSettingsModule.php', 'packages.php'], true)) {
                $sources .= file_get_contents($file->getPathname());
            }
        }
    }
    T::check(count($keys[1]) >= 10, 'Schlüssel gefunden');
    T::same([], array_values(array_filter($keys[1], static fn (string $key): bool => preg_match('/\b' . $key . '\b/', $sources) !== 1)), 'kein Schalter ohne Wirkung');
    T::check(str_contains($site->request('/admin/packages', $jar)['body'], 'href="/admin/invoices"'), 'Nummernkreis: Verweis auf Rechnungen');
});

T::run('Ohne kostenloses Paket erhält ein Konto ohne Abo nichts', static function () use ($site, $insert, $pdo, $json, $password): void {
    $none = $site->createUser('ohneabo446', $password, 'member', 'ohneabo446@example.test');
    $expired = $site->createUser('abgelaufen446', $password, 'member', 'abgelaufen446@example.test');
    $insert('user_subscriptions', ['user_id' => $expired, 'plan_id' => 902, 'status' => 'active', 'billing_cycle' => 'monthly', 'start_date' => '2025-01-01 00:00:00', 'end_date' => '2025-02-01 00:00:00']);
    $state = static fn (int $user): mixed => $json($site->runPhp('$m = CMS\SubscriptionManager::instance(); echo "#" . json_encode([$m->getUserSubscription(' . $user . ')->name ?? null, $m->canAccessPlugin(' . $user . ', "experts"), $m->checkLimit(' . $user . ', "experts")]) . "#";'));
    T::same([null, false, false], $state($none), 'Konto ohne Kauf');
    T::same([null, false, false], $state($expired), 'abgelaufenes Abo');
    $member = (string) $site->login('ohneabo446', $password);
    $page = $site->request('/member/subscription', $member);
    T::check($page['status'] === 200 && preg_match('~Aktives Paket.{0,200}Starter~s', strip_tags($page['body'])) !== 1, 'Mitgliederbereich ohne aktives Paket');
    T::same(200, $site->request('/member/dashboard', $member)['status'], 'Übersicht erreichbar');
    $insert('subscription_plans', ['id' => 904, 'name' => 'Umgepreist', 'slug' => 'free', 'price_monthly' => 3, 'price_yearly' => 0, 'is_active' => 1]);
    T::same([null, false, false], $state($none), 'Paket free mit Preis zählt nicht als kostenlos');
    $insert('subscription_plans', ['id' => 905, 'name' => 'Gratis', 'slug' => 'gratis', 'price_monthly' => 0, 'price_yearly' => 0, 'is_active' => 1, 'plugin_experts' => 1, 'limit_experts' => 5]);
    T::same(['Gratis', true, true], $state($none), 'Paket zum Preis 0 greift');
    $pdo->exec('DELETE FROM cms_subscription_plans WHERE id IN (904, 905)');
});

T::run('Paket löschen: Gruppen und Probeabos schützen', static function () use ($option, $act, $insert, $pdo, $value, $site, $password): void {
    $group = $insert('user_groups', ['name' => 'Redaktion', 'slug' => 'redaktion446', 'plan_id' => 903, 'is_active' => 1]);
    $result = $act('/admin/packages', ['action' => 'delete', 'id' => '903']);
    T::check((int) $value('SELECT COUNT(*) FROM cms_subscription_plans WHERE id = 903') === 1 && str_contains($result['message'], 'Redaktion'), 'Gruppe genannt', $result['message']);
    $pdo->exec("DELETE FROM cms_user_groups WHERE id = {$group}");
    $user = $site->createUser('probe446', $password, 'member', 'probe446@example.test');
    $insert('user_subscriptions', ['user_id' => $user, 'plan_id' => 903, 'status' => 'trial', 'start_date' => '2026-01-01 00:00:00']);
    $act('/admin/packages', ['action' => 'delete', 'id' => '903']);
    T::same(1, (int) $value('SELECT COUNT(*) FROM cms_subscription_plans WHERE id = 903'), 'Probeabo');
    $pdo->exec("DELETE FROM cms_user_subscriptions WHERE user_id = {$user}");
    $option('subscription_default_plan_id', '903');
    $result = $act('/admin/packages', ['action' => 'delete', 'id' => '903']);
    T::check((int) $value('SELECT COUNT(*) FROM cms_subscription_plans WHERE id = 903') === 1 && str_contains($result['message'], 'Standardpaket'), 'Standardpaket für neue Konten', $result['message']);
    $option('subscription_default_plan_id', '0');
    $act('/admin/packages', ['action' => 'delete', 'id' => '903']);
    T::same(0, (int) $value('SELECT COUNT(*) FROM cms_subscription_plans WHERE id = 903'), 'ohne Verwendung gelöscht');
});

T::run('Download: Beschränkung auf ein deaktiviertes Paket bleibt', static function () use ($site, $jar, $act, $insert, $pdo, $value, $json, $password): void {
    $user = $site->createUser('basis446', $password, 'member', 'basis446@example.test');
    $insert('user_subscriptions', ['user_id' => $user, 'plan_id' => 901, 'status' => 'active', 'billing_cycle' => 'lifetime', 'start_date' => '2026-01-01 00:00:00']);
    $site->request('/admin/downloads', $jar);
    $created = (array) $json($site->runPhp('echo "#" . json_encode(CMS\Services\Downloads\DownloadService::getInstance()->save(["title" => "Nur Profi", "status" => "published", "access_level" => "member", "access_plans" => ["902"]], 0, 1)) . "#";'));
    $id = (int) ($created['id'] ?? 0);
    $url = '/admin/downloads?action=edit&id=' . $id . '&section=access';
    $form = ['action' => 'save', 'id' => (string) $id, 'section' => 'access', 'access_level' => 'member'];
    $plans = static fn (): string => (string) $value('SELECT access_plans FROM cms_downloads_items WHERE id = ?', [$id]);
    $granted = static fn (): mixed => $json($site->runPhp('$s = CMS\Services\Downloads\DownloadService::getInstance(); $i = $s->get(' . $id . '); echo "#" . json_encode($s->hasMembership(' . $user . ', $i["access_plans"])) . "#";'));
    $before = $plans();
    T::check(str_contains($before, '902') && $granted() === false, 'Ausgangslage: gesperrt', $before);
    $pdo->exec('UPDATE cms_subscription_plans SET is_active = 0 WHERE id = 902');
    T::check(preg_match('~value="902" checked>\s*<span[^>]*>Profi \(deaktiviert\)~', $site->request($url, $jar)['body']) === 1, 'deaktiviertes Paket bleibt sichtbar angehakt');
    $act($url, $form + ['access_plans' => ['902']]);
    T::same([$before, false], [$plans(), $granted()], 'unverändert gespeichert: weiter gesperrt');
    $pdo->exec("UPDATE cms_downloads_items SET access_plans = REPLACE(access_plans, '902', '999') WHERE id = {$id}");
    T::check(str_contains($site->request($url, $jar)['body'], 'nicht vorhanden'), 'gelöschtes Paket bleibt sichtbar');
    $act($url, $form + ['access_plans' => ['999']]);
    T::check(str_contains($plans(), '999') && $granted() === false, 'gelöschtes Paket: weiter gesperrt');
    $result = $act($url, $form + ['access_plans' => ['777']]);
    T::check(str_contains($plans(), '999'), 'unbekanntes Paket öffnet nicht: ' . $result['message']);
    $act($url, $form);
    T::same(true, $granted(), 'bewusst ohne Auswahl: jede Mitgliedschaft');
    $pdo->exec('UPDATE cms_subscription_plans SET is_active = 1 WHERE id = 902');
});

T::run('Löschantrag ohne Konto: Rechnung gesperrt, unbezahlte Bestellungen gelöscht', static function () use ($site, $jar, $order, $invoice, $insert, $act, $value, $pdo, $password): void {
    $site->request('/admin/data-requests', $jar);
    $other = $site->createUser('fremd446', $password, 'member', 'fremd446@example.test');
    $old = ['email' => 'Gast@Example.test', 'customer_email' => 'gast@example.test'];
    $recent = date('Y-m-d H:i:s', time() - 3600);
    $paid = $order($old);
    $ids = [
        'bezahlt' => $paid,
        'storniert' => $order(['status' => 'cancelled'] + $old),
        'fehlgeschlagen' => $order(['status' => 'failed', 'payment_method' => 'stripe'] + $old),
        'online offen, alt' => $order(['status' => 'pending', 'payment_method' => 'mollie', 'provider_checkout_id' => 'tr_1'] + $old),
        'online offen, frisch' => $order(['status' => 'pending', 'payment_method' => 'stripe', 'provider_checkout_id' => 'cs_1', 'created_at' => $recent] + $old),
        'Rechnungskauf offen' => $order(['status' => 'pending'] + $old),
        'storniert mit Rechnung' => $order(['status' => 'cancelled'] + $old),
        'storniert, war bezahlt' => $order(['status' => 'cancelled', 'paid_at' => '2026-01-10 11:00:00'] + $old),
        'Zahlung nach Storno' => $order(['status' => 'cancelled', 'provider_checkout_id' => 'cs_2'] + $old),
        'fremdes Konto, gleiche Adresse' => $order(['status' => 'cancelled', 'user_id' => $other] + $old),
        'andere Person' => $order(['status' => 'cancelled']),
    ];
    $insert('payment_events', ['provider' => 'stripe', 'provider_event_id' => 'evt_1', 'type' => 'paid', 'order_id' => $ids['Zahlung nach Storno'], 'status' => 'failed', 'payload_hash' => str_repeat('0', 64), 'received_at' => '2026-01-11 00:00:00']);
    $mine = $invoice($paid);
    $cancelled = $invoice($ids['storniert mit Rechnung']);
    $foreign = $invoice($ids['fremdes Konto, gleiche Adresse'], ['user_id' => $other]);
    $stranger = $invoice($order());
    $request = $insert('privacy_requests', ['type' => 'deletion', 'email' => 'gast@example.test', 'name' => 'Gast', 'status' => 'processing', 'created_at' => '2026-01-01 00:00:00']);
    $page = $act('/admin/data-requests', ['action' => 'execute', 'scope' => 'deletion', 'id' => (string) $request]);
    T::same('completed', $value('SELECT status FROM cms_privacy_requests WHERE id = ?', [$request]), 'Antrag ausgeführt: ' . $page['message']);
    $locked = static fn (int $id): bool => (string) $value('SELECT restricted_at FROM cms_invoices WHERE id = ?', [$id]) !== '';
    T::same([true, true, false, false], [$locked($mine), $locked($cancelled), $locked($foreign), $locked($stranger)], 'nur die Rechnungen des Gastes gesperrt');
    $left = array_keys(array_filter($ids, static fn (int $id): bool => (int) $value('SELECT COUNT(*) FROM cms_orders WHERE id = ?', [$id]) === 1));
    T::same(['bezahlt', 'online offen, frisch', 'Rechnungskauf offen', 'storniert mit Rechnung', 'storniert, war bezahlt', 'Zahlung nach Storno', 'fremdes Konto, gleiche Adresse', 'andere Person'], $left, 'nur nie bezahlte ohne Rechnung gelöscht');
    T::check(str_contains($page['message'], '3 unbezahlte Bestellung'), 'Verbliebene gemeldet', $page['message']);
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_audit_log WHERE CONCAT(COALESCE(metadata, ''), description) LIKE '%gast@example.test%' AND action LIKE '%privacy%'"), 'keine Adresse im Audit-Protokoll');

    // Ohne Adresse (nicht bestätigt) darf nichts über die Adresse getroffen werden.
    $keep = $order(['status' => 'cancelled', 'email' => '', 'customer_email' => null]);
    $site->runPhp('CMS\Hooks::doAction("dsgvo_delete_data", null, "");');
    T::same(1, (int) $value('SELECT COUNT(*) FROM cms_orders WHERE id = ?', [$keep]), 'leere Adresse bleibt wirkungslos');
});

T::run('Aufbewahrung: nie bezahlte Bestellungen nach einstellbarer Frist', static function () use ($site, $order, $invoice, $act, $value, $pdo): void {
    $pdo->exec('DELETE FROM cms_invoices');
    $pdo->exec('DELETE FROM cms_orders');
    $recent = date('Y-m-d H:i:s', time() - 5 * 86400);
    $order(['status' => 'cancelled']);
    $order(['status' => 'pending', 'payment_method' => 'paypal']);
    $keep = [
        $order(), $order(['status' => 'refunded']), $order(['status' => 'pending']),
        $order(['status' => 'cancelled', 'created_at' => $recent, 'updated_at' => $recent]),
        $order(['status' => 'cancelled', 'updated_at' => $recent]),
    ];
    $invoice($keep[] = $order(['status' => 'cancelled']));
    $run = static fn (): array => $act('/admin/data-retention', ['action' => 'run_rule', 'rule_key' => 'orders.unpaid']);
    T::check(str_contains($run()['body'], 'Nie bezahlte Bestellungen'), 'Regel in der Übersicht');
    T::same(8, (int) $value('SELECT COUNT(*) FROM cms_orders'), 'ab Werk aus: nichts gelöscht');
    $act('/admin/packages', ['action' => 'save_package_settings', 'subscription_enabled' => '1', 'auto_renewal' => '1', 'tax_included' => '1', 'payment_methods' => 'invoice', 'tax_rate' => '19', 'grace_period_days' => '3', 'notification_before_expiry' => '7', 'order_unpaid_retention_days' => '30']);
    $run();
    T::same($keep, array_map('intval', $pdo->query('SELECT id FROM cms_orders ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)), 'bezahlte, offene Rechnungskäufe, frische und solche mit Rechnung bleiben');
    $pdo->exec("UPDATE cms_settings SET option_value = '1' WHERE option_name = 'order_unpaid_retention_days'");
    T::check(str_contains($site->runPhp('echo "#" . CMS\Services\Payments\UnpaidOrders::days() . "#";'), '#14#'), 'mindestens 14 Tage');
});

T::run('Bestellungen: jedes Konto zuweisbar, alle Zuweisungen erreichbar', static function () use ($site, $jar, $act, $pdo, $value, $insert): void {
    $rows = [];
    for ($i = 1; $i <= 520; $i++) {
        $rows[] = "('k446_{$i}', 'k446_{$i}@example.test', 'x', 'K {$i}', 'member', 'active')";
    }
    $pdo->exec('INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES ' . implode(', ', $rows));
    $last = $site->createUser('zoe446', 'Sehr-Langes-Kennwort-1!', 'member', 'zoe446@example.test');
    $found = json_decode($site->request('/admin/orders?users=1&q=zoe446', $jar)['body'], true);
    T::same([$last], array_column((array) ($found['items'] ?? []), 'id'), 'Suche findet das letzte Konto');
    T::same([], json_decode($site->request('/admin/orders?users=1&q=%25', $jar)['body'], true)['items'] ?? null, 'Platzhalter wirken nicht');
    T::check(!str_contains($site->request('/admin/orders?users=1&q=zoe446', $site->newJar())['body'], 'zoe446@'), 'ohne Anmeldung keine Konten');
    $act('/admin/orders', ['action' => 'assign_subscription', 'user_id' => (string) $last, 'plan_id' => '902', 'billing_cycle' => 'monthly']);
    T::same(902, (int) $value("SELECT plan_id FROM cms_user_subscriptions WHERE user_id = ? AND status = 'active'", [$last]), 'zugewiesen');

    $pdo->exec("INSERT INTO cms_user_subscriptions (user_id, plan_id, status, start_date, created_at) SELECT id, 901, 'active', '2026-01-01', '2026-01-02 00:00:00' FROM cms_users WHERE username LIKE 'k446%' LIMIT 160");
    $oldest = $insert('user_subscriptions', ['user_id' => (int) $value("SELECT id FROM cms_users WHERE username = 'k446_520'"), 'plan_id' => 901, 'status' => 'active', 'start_date' => '2025-01-01', 'created_at' => '2025-01-01 00:00:00']);
    $button = 'name="id" value="' . $oldest . '"';
    $first = $site->request('/admin/orders', $jar)['body'];
    T::check(!str_contains($first, $button) && preg_match('~href="(/admin/orders\?assignments_page=\d+#assignments)"~', $first) === 1, 'erste Seite mit Seitenlinks');
    $url = '/admin/orders?assignments_page=9999';
    T::check(str_contains($site->request($url, $jar)['body'], $button), 'älteste Zuweisung auf der letzten Seite');
    $act($url, ['action' => 'end_subscription', 'id' => (string) $oldest]);
    T::same('cancelled', $value('SELECT status FROM cms_user_subscriptions WHERE id = ?', [$oldest]), 'älteste Zuweisung beendet');
});

T::run('Export: Bestellungen und Nutzung ohne Obergrenze', static function () use ($site, $jar, $pdo): void {
    $pdo->exec('DELETE FROM cms_invoices');
    $pdo->exec('DELETE FROM cms_orders');
    $numbers = [];
    for ($chunk = 0; $chunk < 11; $chunk++) {
        $rows = [];
        for ($i = $chunk * 500 + 1; $i <= $chunk * 500 + 500; $i++) {
            $numbers[] = 'E-' . $i;
            $rows[] = "('E-{$i}', 901, 'paid', 10, 1.9, 11.9, '2026-01-01 00:00:00')";
        }
        $pdo->exec('INSERT INTO cms_orders (order_number, plan_id, status, amount, tax_amount, total_amount, created_at) VALUES ' . implode(', ', $rows));
    }
    $parse = static function (string $csv): array {
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, substr($csv, 3));
        rewind($stream);
        $lines = [];
        while (($line = fgetcsv($stream, null, ';', '"', '')) !== false) {
            $lines[] = $line;
        }

        return $lines;
    };
    $response = $site->request('/admin/orders?export=orders&status=paid', $jar);
    $lines = $parse($response['body']);
    T::same([200, 5501, 'Bestell-ID'], [$response['status'], count($lines), $lines[0][0] ?? ''], '5.500 Bestellungen und Kopfzeile');
    $exported = array_column(array_slice($lines, 1), 1);
    sort($exported);
    sort($numbers);
    T::check($exported === $numbers, 'jede Bestellung genau einmal');
    T::same(5500, (int) (json_decode((string) $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'orders.export.csv' ORDER BY id DESC LIMIT 1")->fetchColumn(), true)['rows'] ?? 0), 'Protokoll nennt die Zeilenzahl');
    T::same(1, count($parse($site->request('/admin/orders?export=orders&status=failed', $jar)['body'])), 'leerer Export: nur die Kopfzeile');

    foreach (range(0, 5) as $chunk) {
        $pdo->exec('INSERT INTO cms_subscription_usage (user_id, resource_type, current_count) VALUES ' . implode(', ', array_map(static fn (int $i): string => '(' . (intdiv($i, 2) + 1) . ", '" . ($i % 2 === 0 ? 'events' : 'experts') . "', 1)", range($chunk * 1000, $chunk * 1000 + 999))));
    }
    $lines = $parse($site->request('/admin/orders?export=usage', $jar)['body']);
    $pairs = array_map(static fn (array $line): string => $line[0] . '/' . $line[8], array_slice($lines, 1));
    T::same([6000, 6000], [count($pairs), count(array_unique($pairs))], 'Nutzung vollständig und ohne Doppelte');
});

T::run('Rechnungen: Seiten statt der neuesten 200', static function () use ($site, $jar, $order, $invoice, $act, $value, $pdo): void {
    $id = $order();
    $first = $invoice($id, ['invoice_number' => 'ALT-1']);
    for ($i = 0; $i < 120; $i++) {
        $invoice($id);
    }
    $page = $site->request('/admin/invoices', $jar)['body'];
    T::check(!str_contains($page, 'ALT-1') && str_contains($page, 'data-total="121"') && str_contains($page, 'href="/admin/invoices?page=3"'), 'Seitenleiste mit Gesamtzahl');
    T::check(str_contains($site->request('/admin/invoices?page=3', $jar)['body'], 'ALT-1'), 'älteste Rechnung auf der letzten Seite');
    $search = $site->request('/admin/invoices?q=X-', $jar)['body'];
    T::check(str_contains($search, 'data-total="120"') && str_contains($search, 'href="/admin/invoices?q=X-&amp;page=2"'), 'Suche blättert mit eigener Gesamtzahl');
    $back = $act('/admin/invoices?q=X-&page=2', ['action' => 'resend', 'invoice_id' => (string) $first, 'list_query' => '?q=X-&page=2'])['location'];
    T::check(str_contains($back, 'q=X-') && str_contains($back, 'page=2'), 'Suche und Seite bleiben nach einer Aktion', $back);
});

$assertCleanLogs($site);
