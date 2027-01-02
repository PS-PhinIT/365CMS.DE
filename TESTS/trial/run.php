<?php
/**
 * Testphase ohne Zahlungsmittel (Release 4.6.2; K462-40 bis K462-49; T462-50 bis T462-52, T462-58 bis T462-60, T462-71).
 *
 * In einer Installation (`TESTS/lib/LiveSite.php`): der Dienst samt Kauf über die Webhooks beider Anbieter (`dienst.php`), dann über HTTP
 * Mitgliederbereich, `/order`, Pakete und Bestellungen in der Verwaltung, je zwei gleichzeitige Anfragen und Tagesläufe, Englisch und der
 * Stand vor dem Datenbank-Update.
 *
 * Aufruf: CMS_TEST_DB_HOST=… CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/trial/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
$repo = dirname(__DIR__, 2);

T::run('Texte und Dokumentation', static function () use ($repo): void {
    $texts = [];
    foreach (['de', 'en'] as $locale) {
        preg_match_all('/^  "((?:member\.subscription|checkout)\.trial[^"]*)": "(.*)"$/m', (string) file_get_contents($repo . '/CMS/lang/' . $locale . '.yaml'), $m);
        $texts[$locale] = array_combine($m[1], $m[2]);
    }
    T::check(count($texts['de']) >= 30, 'Texte vorhanden');
    T::same(array_keys($texts['de']), array_keys($texts['en']), 'dieselben Schlüssel in beiden Sprachen');
    $places = static function (array $all): array {
        return array_map(static function (string $text): array {
            preg_match_all('/\{\w+\}/', $text, $m);
            sort($m[0]);

            return $m[0];
        }, $all);
    };
    T::same($places($texts['de']), $places($texts['en']), 'dieselben Platzhalter');
    $reasons = (string) file_get_contents($repo . '/CMS/core/Services/Access/TrialService.php');
    foreach (['unavailable', 'unverified', 'used', 'running', 'paid', 'known', 'failed'] as $reason) {
        T::check(str_contains($reasons, "= '{$reason}';") && isset($texts['de']['member.subscription.trial_error_' . $reason], $texts['de']['checkout.trial.error.' . $reason]), 'Meldung für ' . $reason);
    }
    $fixed = (string) file_get_contents($repo . '/CMS/core/Services/FixedTextTranslator.php');
    foreach (['Die Testphase ist gekündigt und läuft bis zu ihrem Ende.', 'Die Testphase ist bereits gekündigt.'] as $text) {
        T::check(str_contains($fixed, "'{$text}' =>"), 'englisch: ' . $text);
    }
    $hooks = (string) file_get_contents($repo . '/DOC/core/HOOKS-REFERENCE.md');
    foreach (['cms_subscription_trial_started', 'cms_subscription_trial_ended'] as $hook) {
        T::check(str_contains($hooks, '`' . $hook . '`'), 'Hook dokumentiert: ' . $hook);
    }
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

const TR_PASS = 'Passwort-123!';

$site = LiveSite::start('trial');
$pdo = $site->pdo();
$site->request('/');
$pdo->exec('DELETE FROM cms_subscription_plans');
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, price_yearly, is_active, sort_order, trial_days) VALUES (41, 'Gratis', 'free', 0, 0, 1, 1, 14), (42, 'Silber', 'silber', 9, 90, 1, 2, 14),
    (43, 'Gold', 'gold', 19, 190, 1, 3, 30), (44, 'Jahr', 'jahr', 0, 60, 1, 4, 0), (45, 'Alt', 'alt', 5, 50, 0, 5, 14), (46, 'Kurz', 'kurz', 3, 30, 1, 6, 2)");
$pdo->exec("INSERT INTO cms_user_groups (id, name, slug, plan_id, is_active) VALUES (51, 'Team', 'team', 42, 1)");

$output = $site->runPhp('require ' . var_export(__DIR__ . '/../content-access/helfer.php', true) . ";\nrequire " . var_export(__DIR__ . '/dienst.php', true) . ';');
$results = json_decode(explode('@@', $output)[1] ?? '', true);
T::run('Dienst', static function () use ($results, $output): void {
    T::check(is_array($results) && $results !== [], 'Skript läuft durch', mb_substr($output, -1500));
    foreach ($results ?: [] as [$expected, $actual, $label]) {
        T::same($expected, $actual, $label);
    }
});

/** Konto mit bestätigter Adresse. */
function trUser(LiveSite $site, string $name, bool $verified = true, string $email = ''): int
{
    $id = $site->createUser($name, TR_PASS, 'member', $email);
    if ($verified) {
        $site->pdo()->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES ({$id}, 'email_verified_at', '2026-01-01 10:00:00')");
    }

    return $id;
}

function trCount(LiveSite $site, string $sql): int
{
    return (int) $site->pdo()->query('SELECT COUNT(*) FROM ' . $sql)->fetchColumn();
}

/** Token des Formulars „Kostenlos testen“ für dieses Paket im Mitgliederbereich. */
function trToken(string $html, int $plan): string
{
    return preg_match('~name="action" value="start_trial">\s*<input type="hidden" name="plan_id" value="' . $plan . '">\s*<input type="hidden" name="csrf_token" value="([^"]+)"~', $html, $m) === 1 ? html_entity_decode($m[1]) : '';
}

/** Zwei Anfragen zugleich. @param list<array{0: string, 1: string, 2: array<string, string>}> $requests Pfad, Cookie-Datei, Felder */
function trTogether(LiveSite $site, array $requests): void
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($requests as [$path, $jar, $post]) {
        $ch = curl_init($site->base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEFILE => $jar, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post), CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) cms-live-site']]);
        curl_multi_add_handle($multi, $ch);
        $handles[] = $ch;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.2);
    } while ($running > 0);
    foreach ($handles as $ch) {
        curl_multi_remove_handle($multi, $ch);
        curl_close($ch);
    }
}

$date = static fn (int $days): string => date('d.m.Y', (int) strtotime('today +' . $days . ' days'));

T::run('Mitgliederbereich', static function () use ($site, $pdo, $date): void {
    $id = trUser($site, 'mara');
    $jar = (string) $site->login('mara', TR_PASS);
    $page = $site->request('/member/subscription', $jar);
    T::same(200, $page['status'], 'Seite lädt');
    T::check(str_contains($page['body'], 'Kostenlos testen') && str_contains($page['body'], 'Endet am ' . $date(14) . ' von selbst.') && str_contains($page['body'], 'Endet am ' . $date(30) . ' von selbst.'), 'Schaltfläche und Enddatum je Paket');
    T::same([true, true, false, false, false], array_map(static fn (int $plan): bool => trToken($page['body'], $plan) !== '', [42, 43, 41, 44, 45]), 'nur bezahlte, aktive Pakete mit Testtagen');
    $post = ['action' => 'start_trial', 'plan_id' => '42', 'csrf_token' => 'falsch'];
    $site->request('/member/subscription', $jar, $post);
    T::same(0, trCount($site, "cms_user_subscriptions WHERE user_id = {$id}"), 'T462-71 ohne gültiges Token keine Testphase');
    $site->request('/member/subscription', $site->newJar(), $post);
    $mails = trCount($site, 'cms_mail_queue');
    $answer = $site->request('/member/subscription', $jar, ['csrf_token' => trToken($site->request('/member/subscription', $jar)['body'], 42)] + $post);
    T::check(in_array($answer['status'], [302, 303], true), 'Weiterleitung nach dem Beginn');
    $page = $site->request('/member/subscription', $jar);
    T::check(str_contains($page['body'], 'Deine Testphase läuft bis ' . $date(14) . '.'), 'Meldung mit Datum');
    T::check(str_contains($page['body'], 'Testphase bis ' . $date(14)) && str_contains($page['body'], 'Testphase kündigen') && !str_contains($page['body'], 'Ende der bezahlten Periode'), 'Anzeige der Testphase, nichts von einer bezahlten Periode');
    T::check(!str_contains($page['body'], 'Kostenlos testen') && str_contains($page['body'], 'href="/order?plan=42"'), 'keine zweite Testphase, aber der Weg zur Bestellung');
    T::same([0, 0, $mails], [trCount($site, 'cms_orders WHERE user_id = ' . $id), trCount($site, 'cms_invoices WHERE order_id IN (SELECT id FROM cms_orders WHERE user_id = ' . $id . ')'), trCount($site, 'cms_mail_queue')], 'keine Bestellung, keine Rechnung, keine Mail');
    $token = LiveSite::csrfToken($page['body'], 'value="cancel_subscription"');
    $site->request('/member/subscription', $jar, ['action' => 'cancel_subscription', 'csrf_token' => $token, 'confirm_cancel' => '1']);
    $page = $site->request('/member/subscription', $jar);
    T::check(str_contains($page['body'], 'Gekündigt, läuft bis ' . $date(14)) && !str_contains($page['body'], 'Testphase kündigen'), 'T462-58 gekündigt, Zugang bis zum Ende');
    $pdo->exec("UPDATE cms_user_subscriptions SET end_date = NOW() - INTERVAL 1 MINUTE WHERE user_id = {$id}");
    T::check(!str_contains($site->request('/member/subscription', $jar)['body'], 'Testphase bis'), 'T462-52 nach dem Ende ohne Cron verschwunden');

    trUser($site, 'nina', false);
    $jar = (string) $site->login('nina', TR_PASS);
    $page = $site->request('/member/subscription', $jar)['body'];
    T::check(!str_contains($page, 'value="start_trial"') && str_contains($page, 'Zum Testen brauchst du eine bestätigte E-Mail-Adresse.'), 'ohne bestätigte Adresse ein Hinweis statt der Schaltfläche');
});

T::run('Kasse /order', static function () use ($site, $date): void {
    $guest = $site->request('/orders.php?plan=42', $site->newJar());
    T::check($guest['status'] === 200 && str_contains($guest['body'], 'Endet am ' . $date(14) . ' von selbst.') && str_contains($guest['body'], 'Melden Sie sich an, um das Paket zu testen.') && !str_contains($guest['body'], 'value="start_trial"'), 'Gast sieht Enddatum und Anmeldung, kein Formular', (string) $guest['status']);
    T::check(!str_contains($site->request('/orders.php?plan=44&billing=yearly', $site->newJar())['body'], 'checkout-trial'), 'Paket ohne Testtage: Kasse wie bisher');
    $jar = $site->newJar();
    $token = LiveSite::csrfToken($site->request('/orders.php?plan=42', $jar)['body'], 'class="checkout-form-section"');
    $site->request('/orders.php?plan=42', $jar, ['action' => 'start_trial', 'csrf_token' => $token]);

    $id = trUser($site, 'olga');
    $jar = (string) $site->login('olga', TR_PASS);
    $orders = trCount($site, 'cms_orders');
    $bad = $site->request('/orders.php?plan=42', $jar, ['action' => 'start_trial', 'csrf_token' => 'falsch']);
    T::check(str_contains($bad['body'], 'Die Sicherheitsprüfung ist fehlgeschlagen.') && trCount($site, "cms_trial_uses WHERE user_id = {$id}") === 0, 'falsches Token');
    $token = LiveSite::csrfToken($bad['body'], 'value="start_trial"');
    $done = $site->request('/orders.php?plan=42&billing=monthly', $jar, ['action' => 'start_trial', 'csrf_token' => $token]);
    T::same([303, '/order?plan=42&billing=monthly&trial=started'], [$done['status'], $done['location']], 'Weiterleitung nach dem Beginn');
    $next = $site->request($done['location'], $jar);
    T::check(str_ends_with($next['location'], '/orders.php?plan=42&billing=monthly&trial=started'), '/order führt zur Kasse', $next['location']);
    $page = $site->request((string) parse_url($next['location'], PHP_URL_PATH) . '?' . parse_url($next['location'], PHP_URL_QUERY), $jar)['body'];
    T::check(str_contains($page, 'Ihre Testphase läuft bis ' . $date(14) . '.') && !str_contains($page, 'Zahlungspflichtig bestellen'), 'Bestätigung mit Enddatum');
    $page = $site->request('/orders.php?plan=42', $jar)['body'];
    T::check(str_contains($page, 'Zahlungspflichtig bestellen') && str_contains($page, 'Sobald eine Bestellung bezahlt ist') && !str_contains($page, 'value="start_trial"'), 'Kauf bleibt möglich, mit Hinweis zur Testphase');
    T::same([$orders, 1, 0], [trCount($site, 'cms_orders'), trCount($site, "cms_user_subscriptions WHERE user_id = {$id}"), trCount($site, "cms_login_attempts WHERE action = 'checkout_order'")], 'keine Bestellung, kein verbrauchter Bestellversuch');
});

T::run('Gleichzeitige Anfragen', static function () use ($site): void {
    $wrong = [];
    for ($round = 1; $round <= 6; $round++) {
        // Runden 1 bis 3: ein Konto in zwei Sitzungen. Runden 4 bis 6: zwei Konten mit demselben Postfach.
        $one = trUser($site, 'paar' . $round, true, "paar{$round}@example.test");
        $two = $round > 3 ? trUser($site, 'paarb' . $round, true, "paar{$round}+b@example.test") : $one;
        $requests = [];
        foreach ([['paar' . $round, 42], [$round > 3 ? 'paarb' . $round : 'paar' . $round, 43]] as [$name, $plan]) {
            $jar = (string) $site->login($name, TR_PASS);
            $requests[] = ['/member/subscription', $jar, ['action' => 'start_trial', 'plan_id' => (string) $plan, 'csrf_token' => trToken($site->request('/member/subscription', $jar)['body'], $plan)]];
        }
        trTogether($site, $requests);
        $count = [trCount($site, "cms_trial_uses WHERE user_id IN ({$one}, {$two})"), trCount($site, "cms_user_subscriptions WHERE user_id IN ({$one}, {$two}) AND status = 'trial'")];
        if ($count !== [1, 1]) {
            $wrong[] = [$round, $count];
        }
    }
    T::same([], $wrong, 'T462-50 zwei zugleich ergeben eine Testphase, auch über zwei Konten mit einem Postfach');
});

T::run('Verwaltung: Pakete', static function () use ($site, $pdo): void {
    $site->createUser('chefin', TR_PASS, 'admin');
    $jar = (string) $site->login('chefin', TR_PASS);
    $page = $site->request('/admin/packages', $jar)['body'];
    T::check(str_contains($page, 'name="trial_days"') && str_contains($page, 'Testphase: <strong>14 Tage</strong>'), 'Feld Testtage und Anzeige an der Karte');
    $save = static function (array $values) use ($site, $jar): string {
        $token = LiveSite::pageToken($site->request('/admin/packages', $jar)['body']);
        $site->request('/admin/packages', $jar, $values + ['action' => 'save', 'csrf_token' => $token, 'id' => '43', 'name' => 'Gold', 'slug' => 'gold', 'price_monthly' => '19', 'price_yearly' => '190', 'is_active' => '1']);

        return $site->request('/admin/packages', $jar)['body'];
    };
    $days = static fn (): int => (int) $pdo->query('SELECT trial_days FROM cms_subscription_plans WHERE id = 43')->fetchColumn();
    $save(['trial_days' => '21']);
    T::same(21, $days(), 'K462-40 Testtage gespeichert');
    $save([]);
    T::same(21, $days(), 'ohne das Feld bleibt der Wert');
    T::check(str_contains($save(['trial_days' => '']), 'Testtage') && $days() === 21, 'leeres Feld: Wert bleibt, Hinweis');
    $save(['trial_days' => '900']);
    T::same(365, $days(), 'höchstens 365');
    T::check(str_contains($save(['trial_days' => '5', 'price_monthly' => '0', 'price_yearly' => '0']), 'Ein kostenloses Paket hat keine Testphase.') && $days() === 365, 'Gratispaket ohne Testphase');
});

T::run('Verwaltung: verlängern und beenden', static function () use ($site, $pdo): void {
    $id = trUser($site, 'rita');
    $member = (string) $site->login('rita', TR_PASS);
    $site->request('/member/subscription', $member, ['action' => 'start_trial', 'plan_id' => '42', 'csrf_token' => trToken($site->request('/member/subscription', $member)['body'], 42)]);
    $row = static fn (): array => $pdo->query("SELECT * FROM cms_user_subscriptions WHERE user_id = {$id}")->fetch();
    $subscription = (string) $row()['id'];
    $old = $row()['end_date'];
    $jar = (string) $site->login('chefin', TR_PASS);
    $page = $site->request('/admin/orders', $jar)['body'];
    T::check(str_contains($page, 'value="extend_trial"') && str_contains($page, 'form="endTrialForm" name="id" value="' . $subscription . '"') && !str_contains($page, 'form="endSubscriptionForm" name="id" value="' . $subscription . '"'), 'Verlängern und „Testphase beenden“ an der Zeile');
    $post = ['action' => 'extend_trial', 'id' => $subscription, 'days' => '5'];
    $site->request('/admin/orders', $jar, $post + ['csrf_token' => 'falsch']);
    $site->request('/admin/orders', $member, $post + ['csrf_token' => 'falsch']);
    T::same($old, $row()['end_date'], 'T462-71 ohne Token oder Recht keine Änderung');
    $site->request('/admin/orders', $jar, $post + ['csrf_token' => LiveSite::pageToken($page)]);
    $new = date('Y-m-d', (int) strtotime($old . ' +5 days')) . ' 23:59:59';
    T::same([$new, $new], [$row()['end_date'], $pdo->query("SELECT ends_at FROM cms_trial_uses WHERE user_id = {$id}")->fetchColumn()], 'T462-60 um fünf Tage verlängert');
    T::same(1, trCount($site, "cms_audit_log WHERE action = 'subscription.trial.extended' AND entity_id = {$subscription}"), 'Audit-Eintrag');
    T::check(str_contains($site->request('/member/subscription', $member)['body'], 'Testphase bis ' . date('d.m.Y', (int) strtotime($new))), 'das Mitglied sieht das neue Ende');
    $site->request('/admin/orders', $jar, ['action' => 'end_subscription', 'id' => $subscription, 'csrf_token' => LiveSite::pageToken($site->request('/admin/orders', $jar)['body'])]);
    T::same(['cancelled', 1, 1], [$row()['status'], trCount($site, "cms_trial_uses WHERE user_id = {$id} AND closed_at IS NOT NULL AND converted_at IS NULL"), trCount($site, "cms_audit_log WHERE action = 'subscription.assignment.ended' AND entity_id = {$subscription}")], 'sofort beendet, Audit-Eintrag');
    T::check(!str_contains($site->request('/member/subscription', $member)['body'], 'Testphase bis'), 'der Zugang ist weg');
});

T::run('Zwei Tagesläufe zugleich', static function () use ($site, $pdo): void {
    $pdo->exec("DELETE FROM cms_mail_queue WHERE source = 'subscription_trial'");
    $pdo->exec('UPDATE cms_trial_uses SET closed_at = NOW() WHERE closed_at IS NULL');
    $ids = [];
    for ($i = 1; $i <= 12; $i++) {
        $ids[] = $id = trUser($site, 'lauf' . $i);
        $end = $i <= 8 ? 'CONCAT(CURDATE() + INTERVAL 2 DAY, " 23:59:59")' : 'NOW() - INTERVAL 1 HOUR';
        $pdo->exec("INSERT INTO cms_user_subscriptions (user_id, plan_id, status, billing_cycle, start_date, end_date) VALUES ({$id}, 42, 'trial', 'monthly', NOW() - INTERVAL 12 DAY, " . str_replace('"', "'", $end) . ')');
        $pdo->exec('INSERT INTO cms_trial_uses (person_key, user_id, plan_id, subscription_id, started_at, ends_at) SELECT SHA2(user_id, 256), user_id, 42, id, start_date, end_date FROM cms_user_subscriptions WHERE id = ' . (int) $pdo->lastInsertId());
    }
    $script = $site->dir . '/private/lauf.php';
    file_put_contents($script, "<?php\nrequire_once __DIR__ . '/live-prepend.php';\nrequire dirname(__DIR__) . '/config.php';\nrequire CORE_PATH . 'autoload.php';\nrequire_once ABSPATH . 'includes/functions.php';\n"
        . "while (microtime(true) < (float) \$argv[1]) { usleep(1000); }\necho '@@' . json_encode(CMS\\Services\\Access\\TrialService::getInstance()->runDaily()) . '@@';\n");
    $start = (string) (microtime(true) + 1.5);
    $running = [];
    foreach ([0, 1] as $n) {
        $running[$n] = proc_open([PHP_BINARY, $script, $start], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes[$n]);
    }
    $sum = ['expired' => 0, 'closed' => 0, 'reminded' => 0];
    foreach ($running as $n => $process) {
        $out = (string) stream_get_contents($pipes[$n][1]);
        proc_close($process);
        $one = json_decode(explode('@@', $out)[1] ?? '', true);
        T::check(is_array($one), 'Lauf ' . $n . ' endet ohne Fehler', substr($out, -500));
        foreach ($one ?: [] as $name => $value) {
            $sum[$name] += $value;
        }
    }
    unlink($script);
    T::same(['expired' => 4, 'closed' => 0, 'reminded' => 8], $sum, 'T462-59 zusammen jede Testphase einmal');
    T::same([8, 8], [trCount($site, "cms_mail_queue WHERE source = 'subscription_trial'"), (int) $pdo->query("SELECT COUNT(DISTINCT recipient) FROM cms_mail_queue WHERE source = 'subscription_trial'")->fetchColumn()], 'je Konto genau eine Mail');
});

T::run('Englisch', static function () use ($site, $pdo): void {
    $id = trUser($site, 'emma');
    $jar = (string) $site->login('emma', TR_PASS);
    $page = $site->request('/en/member/subscription', $jar)['body'];
    T::check(str_contains($page, 'Try for free') && str_contains($page, 'Ends by itself on ') && !str_contains($page, 'Kostenlos testen'), 'Mitgliederbereich englisch');
    // Website auf Englisch: Kasse und Erinnerung.
    $language = static function (string $value) use ($site, $pdo): void {
        $pdo->prepare("INSERT INTO cms_settings (option_name, option_value) VALUES ('language', ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)")->execute([$value]);
        foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
            if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
                unlink($file);
            }
        }
    };
    $language('en');
    $page = $site->request('/orders.php?plan=42', $jar)['body'];
    T::check(str_contains($page, 'Try for free') && str_contains($page, 'You do not need to enter payment details.'), 'Kasse englisch');
    $output = $site->runPhp('require ' . var_export(__DIR__ . '/../content-access/helfer.php', true) . ';
        $trials = CMS\Services\Access\TrialService::getInstance();
        $done = $trials->start(' . $id . ', 42);
        $db = CMS\Database::instance();
        $db->execute("UPDATE cms_user_subscriptions SET end_date = end_date - INTERVAL 12 DAY WHERE user_id = ' . $id . '");
        $db->execute("UPDATE cms_trial_uses SET started_at = started_at - INTERVAL 12 DAY, ends_at = ends_at - INTERVAL 12 DAY WHERE user_id = ' . $id . '");
        Zugriff::antworte([$done["success"], $trials->runDaily()["reminded"], (array) $db->get_row("SELECT subject, body FROM cms_mail_queue WHERE recipient = \'emma@example.test\'")]);');
    $got = json_decode(explode('@@', $output)[1] ?? '', true);
    T::check(($got[1] ?? 0) === 1 && str_starts_with((string) ($got[2]['subject'] ?? ''), 'Your trial ends on ') && str_contains((string) ($got[2]['body'] ?? ''), 'ends by itself'), 'Erinnerung englisch', substr($output, -600));
    $language('de');
});

T::run('Als Benutzer ansehen', static function () use ($site, $pdo): void {
    $id = trUser($site, 'vera');
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('view_as_enabled', '1', 1) ON DUPLICATE KEY UPDATE option_value = '1'");
    $own = (string) $site->login('vera', TR_PASS);
    $token = trToken($site->request('/member/subscription', $own)['body'], 42);
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $edit = '/admin/users?action=edit&id=' . $id;
    $start = $site->request($edit, $jar, ['csrf_token' => LiveSite::csrfToken($site->request($edit, $jar)['body'], 'name="username"'), 'action' => 'view_as', 'id' => (string) $id, 'view_as_reason' => 'Mitglied fragt nach der Testphase', 'view_as_password' => LiveSite::ADMIN_PASSWORD]);
    T::same(303, $start['status'], 'Ansicht gestartet');
    $page = $site->request('/member/subscription', $jar);
    $member = $site->request('/member/subscription', $jar, ['action' => 'start_trial', 'plan_id' => '42', 'csrf_token' => trToken($page['body'], 42) ?: $token]);
    $order = $site->request('/orders.php?plan=42', $jar, ['action' => 'start_trial', 'csrf_token' => $token]);
    T::same([200, 403, 403, 0], [$page['status'], $member['status'], $order['status'], trCount($site, "cms_trial_uses WHERE user_id = {$id}")], 'S462-20 in der Ansicht beginnt keine Testphase');
});

T::run('Vor dem Datenbank-Update', static function () use ($site, $pdo): void {
    $pdo->exec('DROP TABLE cms_trial_uses');
    $pdo->exec('ALTER TABLE cms_subscription_plans DROP COLUMN trial_days');
    foreach (glob($site->dir . '/cache/db_runtime_exists_*') ?: [] as $file) {
        unlink($file);
    }
    $output = $site->runPhp('require ' . var_export(__DIR__ . '/../content-access/helfer.php', true) . ';
        $db = CMS\Database::instance();
        $trials = CMS\Services\Access\TrialService::getInstance();
        $plan = $db->get_row("SELECT * FROM cms_subscription_plans WHERE id = 42");
        $user = (int) $db->get_var("SELECT id FROM cms_users WHERE username = \'emma\'");
        Zugriff::antworte([$db->tableExists("cms_trial_uses"), $trials->days($plan), $trials->current($user), $trials->runDaily(), $trials->start($user, 42)["error"] ?? null, CMS\SubscriptionManager::instance()->assignSubscription($user, 43)]);');
    $got = json_decode(explode('@@', $output)[1] ?? '', true);
    T::same([false, 0, null, ['expired' => 0, 'closed' => 0, 'reminded' => 0], 'unavailable', true], $got, 'Dienst ohne Tabelle und Spalte: keine Testphase, Zuweisen geht weiter');
    $jar = (string) $site->login('emma', TR_PASS);
    $admin = (string) $site->login('chefin', TR_PASS);
    $codes = [];
    foreach ([['/member/subscription', $jar], ['/orders.php?plan=42', $jar], ['/admin/packages', $admin], ['/admin/orders', $admin]] as [$path, $session]) {
        $codes[$path] = $site->request($path, $session)['status'];
    }
    T::same(['/member/subscription' => 200, '/orders.php?plan=42' => 200, '/admin/packages' => 200, '/admin/orders' => 200], $codes, 'Seiten laden ohne Fehler 500');
});

T::run('Keine Fehler im Protokoll', static function () use ($site): void {
    T::same(0, preg_match_all('/PHP (?:Fatal|Warning|Deprecated|Notice)/', $site->logs()), 'kein PHP-Fehler', substr($site->logs(), -1500));
});

$site->stop();
T::finish('trial');
