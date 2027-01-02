<?php
/** `browser.cjs` mit Playwright: Bestellungen, Beginn am Konto, Einstellungen, Abo und Benachrichtigungen, Abmeldeseite; 1280 und 390 px mit axe, Tastatur und ohne Skript. */

declare(strict_types=1);

T::run('Bedienung im Browser', static function () use ($site): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $pdo = $site->pdo();
    $pdo->exec('DELETE FROM cms_user_subscriptions');
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'member_contents_digest'");
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('member_contents_digest', '1', 1)");
    $ida = $site->createUser('ida', 'Passwort-123!');
    $pia = $site->createUser('pia', 'Passwort-123!');
    $abo = static function (int $user, array $werte = []) use ($pdo): int {
        $tag = static fn (int $tage): string => date('Y-m-d', (int) strtotime(date('Y-m-d') . ' 12:00:00 ' . sprintf('%+d', $tage) . ' days')) . ' 10:00:00';
        $werte += ['user_id' => $user, 'plan_id' => 42, 'status' => 'active', 'start_date' => $tag(-10), 'end_date' => $tag(20), 'access_since' => $tag(-10)];
        $pdo->prepare('INSERT INTO cms_user_subscriptions (' . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

        return (int) $pdo->lastInsertId();
    };
    $ids = ['ida' => $ida, 'aboIda' => $abo($ida), 'aboPia' => $abo($pia, ['status' => 'suspended', 'paused_at' => '2026-12-24 10:00:00']), 'aboAnbieter' => $abo(1, ['provider_subscription_id' => 'sub_b'])];
    $site->runPhp('require ' . var_export(__DIR__ . '/../content-access/helfer.php', true) . '; Zugriff::inhalt(["title" => "Lektion 9", "slug" => "lektion-9", "access_rule_id" => Zugriff::regel(["plan" => 42]), "access_after_days" => 9]); Zugriff::merker();');
    $pdo->exec("INSERT INTO cms_user_group_members (user_id, group_id, joined_at) VALUES ({$ida}, 51, NOW())");
    $ids['token'] = trim($site->runPhp("echo CMS\\Services\\Access\\MemberDigest::token({$pia});"));
    putenv('CMS_RIGHTS_ADMIN=' . json_encode([LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD]));
    putenv('CMS_RIGHTS_MEMBER=' . json_encode(['pia', 'Passwort-123!']));
    foreach (['verwaltung', 'mitglied'] as $name) {
        $zeilen = [];
        exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, $name, (string) json_encode($ids), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
        $fertig = false;
        foreach ($zeilen as $zeile) {
            $ergebnis = json_decode($zeile, true);
            if (is_array($ergebnis) && isset($ergebnis['label'])) {
                T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) ($ergebnis['detail'] ?? ''));
            } else {
                $fertig = $fertig || $zeile === 'fertig';
                if (str_starts_with($zeile, 'axe-core fehlt')) {
                    T::info($zeile);
                }
            }
        }
        T::check($code === 0 && $fertig, 'Ablauf „' . $name . '“ vollständig', implode("\n", array_slice($zeilen, -30)));
    }
    T::same(['active', null], array_values((array) $pdo->query("SELECT status, paused_at FROM cms_user_subscriptions WHERE id = {$ids['aboIda']}")->fetch(PDO::FETCH_ASSOC)), 'pausiert und fortgesetzt, zuletzt ohne Skript');
    T::same('2026-12-01', $pdo->query("SELECT DATE(access_since) FROM cms_user_subscriptions WHERE id = {$ids['aboIda']}")->fetchColumn(), 'Beginn mit der Tastatur geändert');
});
