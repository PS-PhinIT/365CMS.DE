<?php
/**
 * Datenschutz und Betrieb der Mitgliedschaft (Release 4.6.2; T462-03, T462-51, T462-61, S462-18): Auskunft und Löschung eines Kontos, Löschregel
 * `membership.person_key`, Vorlage der Datenschutzerklärung, Läufe im Cron mit Anzeige und Alarm, Helfer für Themes und Plugins.
 *
 * In einer Installation (`TESTS/lib/LiveSite.php`): zuerst über HTTP Einstellung, Cron-Status und Health-Check, dann die Dienste (`dienst.php`),
 * zuletzt der Stand vor dem Datenbank-Update.
 *
 * Aufruf: CMS_TEST_DB_HOST=… CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/membership-privacy/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
$repo = dirname(__DIR__, 2);

T::run('Texte und Dokumentation', static function () use ($repo): void {
    foreach (['de', 'en'] as $locale) {
        $texts = (string) file_get_contents($repo . '/CMS/lang/' . $locale . '.yaml');
        foreach (['retention.rule.membership.person_key', 'retention.rule.membership.person_key_desc', 'retention.limit.person_key_now', 'retention.limit.person_key_months', 'retention.limit.person_key_months_one'] as $key) {
            T::check(str_contains($texts, "\n  \"{$key}\": \""), $locale . ': ' . $key);
        }
    }
    $help = (string) file_get_contents($repo . '/DOC/admin/subscription/MEMBERSHIP.md');
    T::check(str_contains($help, 'membership.person_key') && str_contains($help, 'Für Mitglieder'), 'Hilfe für Betreiber und Mitglieder');
    T::check(str_contains((string) file_get_contents($repo . '/DOC/INDEX.md'), 'admin/subscription/MEMBERSHIP.md'), 'im Index verlinkt');
    $access = (string) file_get_contents($repo . '/DOC/core/CONTENT-ACCESS.md');
    T::check(str_contains($access, 'cms_memberships(') && str_contains($access, 'cms_trial_offer('), 'Helfer beschrieben');
    T::check(str_contains((string) file_get_contents($repo . '/DOC/admin/system-settings/MONITORING.md'), 'membership.run_failed:trials'), 'Alarm beschrieben');
    T::check(str_contains((string) file_get_contents($repo . '/DOC/admin/legal/DATA-RETENTION.md'), 'membership.person_key'), 'Löschregel beschrieben');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('membership-privacy');
$pdo = $site->pdo();
$site->request('/');
$pdo->exec('DELETE FROM cms_subscription_plans');
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, price_yearly, is_active, sort_order, trial_days) VALUES (42, 'Silber', 'silber', 9, 90, 1, 2, 0), (43, 'Gold', 'gold', 19, 190, 1, 3, 0)");

T::run('T462-03 Ohne Testtage, Pause und Zeitangaben', static function () use ($site, $pdo): void {
    $id = $site->createUser('wieder', 'Passwort-123!');
    $pdo->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES ({$id}, 'email_verified_at', '2026-01-01 10:00:00')");
    // Ein Abo von vor dem Update: ohne gespeicherten Beginn.
    $pdo->exec("INSERT INTO cms_user_subscriptions (user_id, plan_id, status, billing_cycle, start_date, end_date) VALUES ({$id}, 42, 'active', 'yearly', NOW() - INTERVAL 40 DAY, CONCAT(CURDATE() + INTERVAL 325 DAY, ' 10:00:00'))");
    $row = static fn (): array => $pdo->query("SELECT plan_id, status, billing_cycle, start_date, end_date, access_since, paused_at FROM cms_user_subscriptions WHERE user_id = {$id}")->fetch();
    $before = $row();
    $jar = (string) $site->login('wieder', 'Passwort-123!');
    $pages = ['/orders.php?plan=43&billing=monthly', '/member/subscription', '/member/dashboard'];
    foreach ($pages as $path) {
        $page = $site->request($path, $jar);
        T::check($page['status'] === 200 && preg_match('/Testphase|Kostenlos testen|start_trial|Pausiert|checkout-trial/', $page['body']) === 0 && !str_contains($page['body'], '/member/contents'), $path . ': nichts von Testphase, Pause oder „Deine Inhalte“');
    }
    T::check(str_contains($site->request($pages[0], $jar)['body'], 'Zahlungspflichtig bestellen'), 'Kasse mit Bestellformular');
    $output = $site->runPhp("CMS\\Services\\FeatureHooks\\TrialHooks::register();\nCMS\\Services\\FeatureHooks\\MemberDigestHooks::register();\nCMS\\Hooks::doAction('cms_cron_daily');\nCMS\\Hooks::doAction('cms_cron_hourly');\n"
        . "echo '@@' . json_encode([CMS\\Services\\Access\\Membership::plans({$id}), CMS\\SubscriptionManager::instance()->getUserSubscription({$id})->plan_id ?? 0]) . '@@';");
    T::same([[42], 42], array_map(static fn (mixed $value): mixed => is_array($value) ? $value : (int) $value, json_decode(explode('@@', $output)[1] ?? '[]', true)), 'Zugang aus dem bestehenden Abo');
    T::same($before, $row(), 'Laufzeit und Abo unverändert, auch nach dem Cron');
    T::same([0, 0, 0], [(int) $pdo->query('SELECT COUNT(*) FROM cms_trial_uses')->fetchColumn(), (int) $pdo->query('SELECT COUNT(*) FROM cms_mail_queue')->fetchColumn(), (int) $pdo->query("SELECT COUNT(*) FROM cms_settings WHERE option_name LIKE 'membership.run_%'")->fetchColumn()], 'keine Testphase, keine Mail, kein Eintrag zu einem Lauf');
    $pdo->exec("DELETE FROM cms_users WHERE id = {$id}");
    $pdo->exec("DELETE FROM cms_user_subscriptions WHERE user_id = {$id}");
    $pdo->exec('UPDATE cms_subscription_plans SET trial_days = 14 WHERE id = 42');
});

T::run('Verwaltung', static function () use ($site, $pdo): void {
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $cron = $site->request('/admin/monitor-cron-status', $jar);
    T::check($cron['status'] === 200 && !str_contains($cron['body'], '<h2 class="card-title">Mitgliedschaft</h2>'), 'Cron-Status ohne Testphasen wie bisher');
    $pdo->exec("INSERT INTO cms_trial_uses (person_key, plan_id, started_at, ends_at, closed_at) VALUES (REPEAT('a', 64), 42, NOW() - INTERVAL 30 DAY, NOW() - INTERVAL 16 DAY, NOW() - INTERVAL 1 DAY)");
    $page = $site->request('/admin/packages', $jar)['body'];
    T::check(preg_match('/name="membership_person_key_months"[^>]*value="12"/', $page) === 1, 'Frist auf der Seite Pakete, ab Werk 12 Monate');
    $keys = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM cms_trial_uses WHERE person_key IS NOT NULL')->fetchColumn();
    $save = static function (string $months, string $token = '') use ($site, $jar): string {
        $page = $site->request('/admin/packages', $jar)['body'];
        $post = ['action' => 'save_package_settings', 'csrf_token' => $token !== '' ? $token : LiveSite::pageToken($page), 'grace_period_days' => '3', 'payment_methods' => 'invoice', 'tax_rate' => '19', 'tax_included' => '1',
            'notification_before_expiry' => '7', 'order_unpaid_retention_days' => '0', 'membership_person_key_months' => $months];
        $site->request('/admin/packages', $jar, $post);

        return $site->request('/admin/packages', $jar)['body'];
    };
    $value = static fn (): mixed => $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'membership_person_key_months'")->fetchColumn();
    $save('6', 'falsch');
    T::same(false, $value(), 'ohne gültiges Token keine Änderung');
    $save('6');
    T::same(['6', 1], [$value(), $keys()], 'Frist gespeichert, Prüfwerte bleiben');
    $retention = $site->request('/admin/data-retention', $jar)['body'];
    T::check(str_contains($retention, 'Testphasen gelöschter Konten') && str_contains($retention, '6 Monate'), 'Regel in der Übersicht der Löschfristen');
    $save('0');
    T::same(['0', 0], [$value(), $keys()], 'T462-61 bei 0 gehen vorhandene Prüfwerte beim Speichern');
    T::check(str_contains($site->request('/admin/data-retention', $jar)['body'], 'sofort'), 'Übersicht nennt „sofort“');
    $save('12');

    $site->runPhp("CMS\\Services\\FeatureHooks\\TrialHooks::register();\nCMS\\Hooks::doAction('cms_cron_daily');");
    $cron = $site->request('/admin/monitor-cron-status', $jar)['body'];
    T::check(str_contains($cron, '<h2 class="card-title">Mitgliedschaft</h2>') && str_contains($cron, '0 abgelaufen, 0 vorzeitig beendet, 0 erinnert.') && str_contains($cron, 'In Ordnung'), 'Cron-Status zeigt den letzten Lauf');
    $pdo->exec("UPDATE cms_settings SET option_value = REPLACE(option_value, '\"failed\":0', '\"failed\":2') WHERE option_name = 'membership.run_trials'");
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
    T::check(str_contains($site->request('/admin/monitor-cron-status', $jar)['body'], 'Mit Fehlern'), 'Cron-Status nennt Fehler');
    $health = $site->request('/admin/monitor-health-check', $jar)['body'];
    T::check(str_contains($health, 'Testphasen') && str_contains($health, '2 Fehler'), 'Health-Check nennt den Lauf');
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'membership.run_trials'");
    $pdo->exec('DELETE FROM cms_trial_uses');
});

$output = $site->runPhp('require ' . var_export(__DIR__ . '/../content-access/helfer.php', true) . ";\nrequire " . var_export(__DIR__ . '/dienst.php', true) . ';');
$results = json_decode(explode('@@', $output)[1] ?? '', true);
T::run('Dienste', static function () use ($results, $output): void {
    T::check(is_array($results) && $results !== [], 'Skript läuft durch', mb_substr($output, -1500));
    foreach ($results ?: [] as [$expected, $actual, $label]) {
        T::same($expected, $actual, $label);
    }
});

T::run('Vor dem Datenbank-Update', static function () use ($site): void {
    // dienst.php hat die neuen Spalten und die Tabelle entfernt.
    $output = $site->runPhp('require ' . var_export(__DIR__ . '/../content-access/helfer.php', true) . ';
        CMS\Services\FeatureHooks\TrialHooks::register();
        CMS\Hooks::doAction("cms_cron_daily");
        $id = Zugriff::einfuegen("users", ["username" => "hugo", "email" => "hugo@example.test", "password" => "x", "display_name" => "hugo", "role" => "member", "status" => "active"]);
        Zugriff::antworte([CMS\Services\UserService::getInstance()->deleteUser($id, true), CMS\Services\Retention\PersonKeyRetention::prune(), CMS\Services\Retention\PersonKeyRetention::rule()->days()]);');
    T::same([true, 0, 0], json_decode(explode('@@', $output)[1] ?? '', true), 'Konto löschen und Löschregel ohne die Tabelle', substr($output, -800));
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $codes = [];
    foreach (['/admin/packages', '/admin/data-retention', '/admin/monitor-cron-status', '/admin/monitor-health-check', '/admin/legal-sites'] as $path) {
        $codes[$path] = $site->request($path, $jar)['status'];
    }
    T::same(array_fill_keys(array_keys($codes), 200), $codes, 'Seiten laden ohne Fehler 500');
});

T::run('Keine Fehler im Protokoll', static function () use ($site): void {
    T::same(0, preg_match_all('/PHP (?:Fatal|Warning|Deprecated|Notice)/', $site->logs()), 'kein PHP-Fehler', substr($site->logs(), -1500));
});

$site->stop();
T::finish('membership-privacy');
