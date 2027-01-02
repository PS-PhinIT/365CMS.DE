<?php
/** Über HTTP: Pause und Beginn in der Verwaltung, Einstellungen, Anzeige für Mitglieder, Abmeldelink, gleichzeitige Aktionen, Datenbank vor dem Update. */

declare(strict_types=1);

/** Zählt Zeilen: `maWert($site, 'SELECT …')`. */
function maWert(LiveSite $site, string $sql): mixed
{
    return $site->pdo()->query($sql)->fetchColumn();
}

function maTag(int $tage): string
{
    return date('Y-m-d', (int) strtotime(date('Y-m-d') . ' 12:00:00 ' . sprintf('%+d', $tage) . ' days'));
}

/** Aktion in der Verwaltung mit dem Token der Seite; liefert den Text der Seite danach. @param array<string, mixed> $felder */
function maAktion(LiveSite $site, string $jar, string $seite, array $felder): string
{
    $token = LiveSite::pageToken($site->request($seite, $jar)['body']);
    $antwort = $site->request($seite, $jar, $felder + ['csrf_token' => $token]);

    return maText($antwort['status'] >= 300 && $antwort['status'] < 400 ? $site->request($antwort['location'], $jar)['body'] : $antwort['body']);
}

function maText(string $html): string
{
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('~<(script|style)\b.*?</\1>~s', '', $html)))));
}

/** Gleichzeitig abschicken. @param list<array{0: string, 1: string, 2: array<string, string>}> $anfragen Pfad, Cookie-Datei, Felder */
function maZugleich(LiveSite $site, array $anfragen): void
{
    $multi = curl_multi_init();
    $alle = [];
    foreach ($anfragen as [$pfad, $jar, $felder]) {
        $ch = curl_init($site->base . $pfad);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEFILE => $jar, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($felder), CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) cms-live-site']]);
        curl_multi_add_handle($multi, $ch);
        $alle[] = $ch;
    }
    do {
        curl_multi_exec($multi, $laeuft);
        curl_multi_select($multi, 0.2);
    } while ($laeuft > 0);
    foreach ($alle as $ch) {
        curl_multi_remove_handle($multi, $ch);
    }
}

/** Ein Abo an der Verwaltung vorbei. @param array<string, string|null> $werte */
function maAbo(LiveSite $site, int $user, int $plan, array $werte = []): int
{
    $werte += ['user_id' => $user, 'plan_id' => $plan, 'status' => 'active', 'start_date' => maTag(-10) . ' 10:00:00', 'end_date' => maTag(20) . ' 10:00:00', 'access_since' => maTag(-10) . ' 10:00:00', 'created_at' => maTag(-10) . ' 10:00:00'];
    $site->pdo()->prepare('INSERT INTO cms_user_subscriptions (' . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

    return (int) $site->pdo()->lastInsertId();
}

$pdo->exec('DELETE FROM cms_user_subscriptions');
$pdo->exec("DELETE FROM cms_settings WHERE option_name LIKE 'member_contents_digest%'");
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$zweiter = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);

T::run('Pause in der Verwaltung', static function () use ($site, $admin): void {
    $id = $site->createUser('petra', MA_PASS);
    $abo = maAbo($site, $id, 42);
    $beim = maAbo($site, $site->createUser('anton', MA_PASS), 42, ['provider_subscription_id' => 'sub_live']);
    $test = maAbo($site, $site->createUser('tim', MA_PASS), 43, ['status' => 'trial']);
    $seite = $site->request('/admin/orders', $admin)['body'];
    $knopf = static fn (string $html, string $formular, int $nummer): bool => str_contains($html, 'form="' . $formular . '" name="id" value="' . $nummer . '"');
    T::same([true, false, false], [$knopf($seite, 'pauseSubscriptionForm', $abo), $knopf($seite, 'pauseSubscriptionForm', $beim), $knopf($seite, 'pauseSubscriptionForm', $test)], '„Pausieren“ nur am Abo ohne Abbuchung, nicht an der Testphase');
    T::check(substr_count(maText($seite), 'Keine Pause möglich: Der Zahlungsanbieter bucht ab.') === 1, 'Hinweis am Abo beim Zahlungsanbieter');
    T::check(str_contains(maAktion($site, $admin, '/admin/orders', ['action' => 'pause_subscription', 'id' => (string) $beim]), 'Dieses Abo bucht der Zahlungsanbieter ab. Es lässt sich nicht pausieren.'), 'auch ein nachgebauter Aufruf pausiert es nicht');
    T::same('active', maWert($site, "SELECT status FROM cms_user_subscriptions WHERE id = {$beim}"), 'es läuft weiter');

    $site->request('/admin/orders', $admin, ['action' => 'pause_subscription', 'id' => (string) $abo, 'csrf_token' => 'falsch']);
    $site->request('/admin/orders', $admin, ['action' => 'pause_subscription', 'id' => (string) $abo]);
    $mitglied = (string) $site->login('petra', MA_PASS);
    $site->request('/admin/orders', $mitglied, ['action' => 'pause_subscription', 'id' => (string) $abo, 'csrf_token' => 'x']);
    $site->request('/admin/orders', $site->newJar(), ['action' => 'pause_subscription', 'id' => (string) $abo, 'csrf_token' => 'x']);
    T::same('active', maWert($site, "SELECT status FROM cms_user_subscriptions WHERE id = {$abo}"), 'ohne gültiges Token und ohne Recht keine Pause');

    $text = maAktion($site, $admin, '/admin/orders', ['action' => 'pause_subscription', 'id' => (string) $abo]);
    T::check(str_contains($text, 'Das Abo ist pausiert.') && str_contains($text, 'Pausiert seit ' . date('d.m.Y')) && str_contains($text, 'Abo pausiert'), 'Meldung, Zustand und Verlauf', (string) strstr($text, 'Das Abo ist'));
    $seite = $site->request('/admin/orders', $admin)['body'];
    T::same([false, true], [$knopf($seite, 'pauseSubscriptionForm', $abo), $knopf($seite, 'resumeSubscriptionForm', $abo)], 'statt „Pausieren“ steht „Fortsetzen“ da');
    T::check(str_contains(maAktion($site, $admin, '/admin/orders', ['action' => 'pause_subscription', 'id' => (string) $abo]), 'Das Abo ist schon pausiert.'), 'ein zweites Mal: Meldung statt Fehler');

    $site->pdo()->exec("UPDATE cms_user_subscriptions SET paused_at = paused_at - INTERVAL 3 DAY WHERE id = {$abo}");
    T::check(str_contains(maAktion($site, $admin, '/admin/orders', ['action' => 'resume_subscription', 'id' => (string) $abo]), 'Das Abo läuft weiter, jetzt bis ' . date('d.m.Y', (int) strtotime(maTag(23))) . '.'), 'fortgesetzt mit neuem Ende');
    T::same(['active', null, maTag(-7), maTag(23)], array_values((array) $site->pdo()->query("SELECT status, paused_at, DATE(access_since), DATE(end_date) FROM cms_user_subscriptions WHERE id = {$abo}")->fetch(PDO::FETCH_ASSOC)), 'Beginn und Ende um drei Tage verschoben');
    T::check(str_contains(maAktion($site, $admin, '/admin/orders', ['action' => 'resume_subscription', 'id' => (string) $abo]), 'Das Abo ist nicht pausiert.'), 'zweites Fortsetzen verschiebt nichts');
    T::same(['subscription.paused', 'subscription.resumed'], $site->pdo()->query("SELECT action FROM cms_audit_log WHERE action IN ('subscription.paused', 'subscription.resumed') AND entity_id = {$abo} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN), 'je ein Eintrag im Audit-Log');
});

T::run('T462-19 gleichzeitige Aktionen', static function () use ($site, $admin, $zweiter): void {
    $id = $site->createUser('zoe', MA_PASS);
    $tokens = static fn (): array => array_map(static fn (string $jar): string => LiveSite::pageToken($site->request('/admin/orders', $jar)['body']), [$admin, $zweiter]);
    foreach (range(1, 4) as $runde) {
        $abo = maAbo($site, $id, 42);
        [$a, $b] = $tokens();
        $post = ['action' => 'pause_subscription', 'id' => (string) $abo];
        maZugleich($site, [['/admin/orders', $admin, ['csrf_token' => $a] + $post], ['/admin/orders', $zweiter, ['csrf_token' => $b] + $post]]);
        $pausiert = maWert($site, "SELECT COUNT(*) FROM cms_audit_log WHERE action = 'subscription.paused' AND entity_id = {$abo}");
        $site->pdo()->exec("UPDATE cms_user_subscriptions SET paused_at = paused_at - INTERVAL 2 DAY WHERE id = {$abo}");
        [$a, $b] = $tokens();
        $post['action'] = 'resume_subscription';
        maZugleich($site, [['/admin/orders', $admin, ['csrf_token' => $a] + $post], ['/admin/orders', $zweiter, ['csrf_token' => $b] + $post]]);
        T::same([1, 'active', maTag(-8), maTag(22)], [(int) $pausiert, ...array_values((array) $site->pdo()->query("SELECT status, DATE(access_since), DATE(end_date) FROM cms_user_subscriptions WHERE id = {$abo}")->fetch(PDO::FETCH_ASSOC))], "Runde {$runde}: eine Pause, einmal verschoben");

        // Pausieren, während ein anderer ein neues Paket zuweist: danach höchstens ein laufendes oder pausiertes Abo.
        [$a, $b] = $tokens();
        maZugleich($site, [
            ['/admin/orders', $admin, ['csrf_token' => $a, 'action' => 'pause_subscription', 'id' => (string) $abo]],
            ['/admin/orders', $zweiter, ['csrf_token' => $b, 'action' => 'assign_subscription', 'user_id' => (string) $id, 'plan_id' => '43', 'billing_cycle' => 'monthly']],
        ]);
        T::same([[43, 'active']], array_map(static fn (array $zeile): array => [(int) $zeile['plan_id'], $zeile['status']], $site->pdo()->query("SELECT plan_id, status FROM cms_user_subscriptions WHERE user_id = {$id} AND status IN ('active', 'trial', 'suspended')")->fetchAll(PDO::FETCH_ASSOC)), "Runde {$runde}: nach dem Wechsel läuft nur das neue Paket");
    }
});

T::run('K462-21 Beginn am Konto', static function () use ($site, $admin): void {
    $id = $site->createUser('bea', MA_PASS);
    $abo = maAbo($site, $id, 42);
    $fremd = maAbo($site, $site->createUser('fritz', MA_PASS), 42);
    $seite = '/admin/users?action=edit&id=' . $id;
    $site->pdo()->exec("UPDATE cms_settings SET option_value = '0' WHERE option_name = 'content_access_rules_used'");
    T::check(!str_contains($site->request($seite, $admin)['body'], 'id="membership-begin"'), 'ohne Zugriffsregeln keine Karte');
    T::check(!str_contains($site->request('/admin/groups', $admin)['body'], 'id="groupPlanBegin"'), 'und kein Hinweis an der Gruppe');
    $site->runPhp('require ' . var_export(__DIR__ . '/../content-access/helfer.php', true) . '; Zugriff::inhalt(["title" => "Lektion 8", "slug" => "lektion-8", "access_rule_id" => Zugriff::regel(["plan" => 42]), "access_after_days" => 8]); Zugriff::merker();');
    $site->pdo()->exec("INSERT INTO cms_user_group_members (user_id, group_id, joined_at) VALUES ({$id}, 51, NOW())");
    T::check(str_contains(maText($site->request('/admin/groups', $admin)['body']), 'zählen die Tage ab der Zuordnung, bei späterem Beitritt ab dem Beitritt.'), 'S462-21 die Gruppe nennt vor dem Speichern, ab wann die Tage zählen');
    $text = maText((string) strstr($site->request($seite, $admin)['body'], 'id="membership-begin"'));
    T::check(str_contains($text, 'Paket „Silber“ ' . date('d.m.Y', (int) strtotime(maTag(-10))) . ' 10') && str_contains($text, 'Gruppe „Team“ ' . date('d.m.Y') . ' 0') && str_contains($text, 'Paket „Silber“ über Gruppe „Team“') && str_contains($text, 'Registrierung'), 'Beginn und Tag jeder Mitgliedschaft', mb_substr($text, 0, 700));
    $aendern = static fn (array $werte, int $nummer): string => maAktion($site, $admin, $seite, $werte + ['action' => 'change_begin', 'id' => (string) $id, 'subscription_id' => (string) $nummer, "begin_expected[{$nummer}]" => maTag(-10), "begin_date[{$nummer}]" => maTag(-30), "begin_reason[{$nummer}]" => 'War schon vorher Mitglied']);
    $beginn = static fn (int $nummer): string => (string) maWert($site, "SELECT DATE(access_since) FROM cms_user_subscriptions WHERE id = {$nummer}");
    T::check(str_contains($aendern(["begin_reason[{$abo}]" => '  ab '], $abo), 'Begründe die Änderung in mindestens 5 Zeichen.'), 'ohne Begründung keine Änderung');
    T::check(str_contains($aendern(["begin_date[{$abo}]" => maTag(2)], $abo), 'Der Beginn darf nicht in der Zukunft liegen.'), 'nicht in der Zukunft');
    T::check(str_contains($aendern(["begin_expected[{$abo}]" => maTag(-11)], $abo), 'Der Beginn wurde inzwischen geändert.'), 'veraltete Ansicht');
    T::check(str_contains($aendern([], $fremd), 'Dieses Abo gehört nicht zum Konto.'), 'fremdes Abo');
    $site->request($seite, $admin, ['action' => 'change_begin', 'id' => (string) $id, 'subscription_id' => (string) $abo, "begin_expected[{$abo}]" => maTag(-10), "begin_date[{$abo}]" => maTag(-30), "begin_reason[{$abo}]" => 'War schon vorher Mitglied', 'csrf_token' => 'falsch']);
    T::same([maTag(-10), maTag(-10)], [$beginn($abo), $beginn($fremd)], 'bis dahin nichts geändert, auch nicht ohne gültiges Token');
    $abgelehnt = $site->request($seite, $admin, ['csrf_token' => LiveSite::pageToken($site->request($seite, $admin)['body']), 'action' => 'change_begin', 'id' => (string) $id, 'subscription_id' => (string) $abo, "begin_expected[{$abo}]" => maTag(-10), "begin_date[{$abo}]" => maTag(1), "begin_reason[{$abo}]" => 'Bleibt <b>stehen</b>']);
    $html = $site->request($abgelehnt['location'], $admin)['body'];
    T::check(str_contains($html, 'Bleibt &lt;b&gt;stehen&lt;/b&gt;</textarea>') && str_contains($html, 'value="' . maTag(1) . '"'), 'nach einer Ablehnung bleiben die Eingaben stehen');
    T::check(str_contains($aendern([], $abo), 'Der Beginn ist jetzt der ' . date('d.m.Y', (int) strtotime(maTag(-30))) . '.'), 'geändert');
    T::same(maTag(-30), $beginn($abo), 'gespeichert');
    $eintrag = (array) json_decode((string) maWert($site, "SELECT metadata FROM cms_audit_log WHERE action = 'subscription.begin.changed' ORDER BY id DESC LIMIT 1"), true);
    T::same([maTag(-10), maTag(-30), 'War schon vorher Mitglied', $id], [$eintrag['from'] ?? null, $eintrag['to'] ?? null, $eintrag['reason'] ?? null, $eintrag['user_id'] ?? null], 'alter und neuer Tag mit Begründung im Audit-Log');
    $jar = (string) $site->login('bea', MA_PASS);
    $site->request($seite, $jar, ['action' => 'change_begin', 'id' => (string) $id, 'subscription_id' => (string) $abo, "begin_expected[{$abo}]" => maTag(-30), "begin_date[{$abo}]" => maTag(-90), "begin_reason[{$abo}]" => 'Mehr für mich', 'csrf_token' => 'x']);
    T::same(maTag(-30), $beginn($abo), 'ein Mitglied ändert nichts');
});

T::run('K462-15 und K462-20 Einstellungen', static function () use ($site, $admin): void {
    $seite = '/admin/subscription-settings';
    $wert = static fn (string $name): mixed => maWert($site, "SELECT option_value FROM cms_settings WHERE option_name = '{$name}'");
    $html = $site->request($seite, $admin)['body'];
    T::same([0, 0], [preg_match('/name="subscription_clock_restart_on_change"[^>]*\schecked/', $html), preg_match('/name="member_contents_digest"[^>]*\schecked/', $html)], 'beide ab Werk aus');
    $felder = ['action' => 'save_settings', 'subscription_limits_enabled' => 'on', 'subscription_member_area_enabled' => 'on', 'subscription_ordering_enabled' => 'on', 'subscription_public_pricing_enabled' => 'on', 'subscription_default_plan_id' => '0'];
    $mitglied = (string) $site->login('bea', MA_PASS);
    T::check(!str_contains($site->request('/member/notifications', $mitglied)['body'], 'name="email_contents"'), 'ohne die Sammelnachricht keine Schalter für Mitglieder');
    maAktion($site, $admin, $seite, $felder + ['subscription_clock_restart_on_change' => 'on', 'member_contents_digest' => 'on']);
    $html = $site->request($seite, $admin)['body'];
    T::same(['1', '1', 1, 1], [$wert('subscription_clock_restart_on_change'), $wert('member_contents_digest'), preg_match('/name="subscription_clock_restart_on_change"[^>]*\schecked/', $html), preg_match('/name="member_contents_digest"[^>]*\schecked/', $html)], 'gespeichert und angezeigt');

    $id = $site->createUser('wanda', MA_PASS);
    $wechsel = static function (int $plan) use ($site, $admin, $id): array {
        maAktion($site, $admin, '/admin/orders', ['action' => 'assign_subscription', 'user_id' => (string) $id, 'plan_id' => (string) $plan, 'billing_cycle' => 'monthly']);

        return array_map(strval(...), $site->pdo()->query("SELECT DATEDIFF(CURDATE(), access_since) FROM cms_user_subscriptions WHERE user_id = {$id} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    };
    maAbo($site, $id, 42);
    T::same(['10', '0'], $wechsel(43), 'T462-14 eingeschaltet: Der Wechsel beginnt neu, das frühere Abo bleibt');
    $site->pdo()->exec("UPDATE cms_user_subscriptions SET access_since = access_since - INTERVAL 4 DAY, start_date = start_date - INTERVAL 4 DAY WHERE user_id = {$id}");
    maAktion($site, $admin, $seite, $felder);
    T::same(['0', '0'], [$wert('subscription_clock_restart_on_change'), $wert('member_contents_digest')], 'ausgeschaltet');
    T::same(['14', '4', '4'], $wechsel(42), 'aus: Die Tage zählen weiter');
});

T::run('Abbestellen', static function () use ($site, $pdo): void {
    $pdo->exec("UPDATE cms_settings SET option_value = '1' WHERE option_name = 'member_contents_digest'");
    $id = (int) maWert($site, "SELECT id FROM cms_users WHERE username = 'bea'");
    $jar = (string) $site->login('bea', MA_PASS);
    $html = $site->request('/member/notifications', $jar)['body'];
    T::check(str_contains($html, 'Neu freie Inhalte') && preg_match('/name="email_contents"[^>]*checked/', $html) === 1 && preg_match('/name="notify_contents"[^>]*checked/', $html) === 1, 'zwei Schalter im Mitgliederbereich, eingeschaltet');
    $wahl = static fn (): array => (array) json_decode((string) maWert($site, "SELECT meta_value FROM cms_user_meta WHERE user_id = {$id} AND meta_key = 'notification_preferences'"), true);
    $site->request('/member/notifications', $jar, ['action' => 'notifications_save', 'csrf_token' => LiveSite::csrfToken($html, 'value="notifications_save"'), 'email_notifications' => '1', 'email_contents' => '1']);
    T::same([true, false], [$wahl()['email_contents'] ?? null, $wahl()['notify_contents'] ?? null], 'Auswahl gespeichert');
    $pdo->exec("UPDATE cms_settings SET option_value = '0' WHERE option_name = 'member_contents_digest'");
    $site->request('/member/notifications', $jar, ['action' => 'notifications_save', 'csrf_token' => LiveSite::csrfToken($site->request('/member/notifications', $jar)['body'], 'value="notifications_save"'), 'email_notifications' => '1']);
    T::same([true, false], [$wahl()['email_contents'] ?? null, $wahl()['notify_contents'] ?? null], 'solange die Nachricht aus ist, bleibt die Auswahl beim Speichern erhalten');
    $pdo->exec("UPDATE cms_settings SET option_value = '1' WHERE option_name = 'member_contents_digest'");

    $token = trim($site->runPhp("echo CMS\\Services\\Access\\MemberDigest::token({$id});"));
    $pfad = '/cms-contents-unsubscribe/' . $token;
    $pdo->exec("INSERT INTO cms_mail_queue (recipient, subject, body, source, status) VALUES ((SELECT email FROM cms_users WHERE id = {$id}), 'Neu', 'x', 'member-contents', 'pending'), ((SELECT email FROM cms_users WHERE id = {$id}), 'Rechnung', 'x', 'system', 'pending')");
    $frage = $site->request($pfad);
    T::check($frage['status'] === 200 && str_contains($frage['body'], 'Möchtest du keine E-Mails über neu freie Inhalte mehr bekommen?') && str_contains(implode($frage['headers']['x-robots-tag'] ?? []), 'noindex') && str_contains(implode($frage['headers']['cache-control'] ?? []), 'no-store'), 'Seite ohne Anmeldung, nicht im Index und nicht im Zwischenspeicher', (string) json_encode($frage['headers']));
    T::same([true, 404, 404], [$wahl()['email_contents'], $site->request('/cms-contents-unsubscribe/1-' . str_repeat('a', 64))['status'], $site->request('/cms-contents-unsubscribe/1-' . str_repeat('a', 64), null, ['x' => '1'])['status']], 'Öffnen bestellt nichts ab; fremde Links gelten nicht');
    $fertig = $site->request($pfad, null, ['weiter' => '1']);
    T::same([200, true, false], [$fertig['status'], str_contains($fertig['body'], 'Du bekommst keine E-Mails über neu freie Inhalte mehr.'), $wahl()['email_contents']], 'mit dem Knopf abbestellt');
    T::same(['Rechnung'], $pdo->query("SELECT subject FROM cms_mail_queue WHERE recipient = (SELECT email FROM cms_users WHERE id = {$id})")->fetchAll(PDO::FETCH_COLUMN), 'eine wartende Nachricht geht nicht mehr hinaus, andere Mails bleiben');
    $klick = $site->request($pfad, null, ['List-Unsubscribe' => 'One-Click']);
    T::same([200, 'Unsubscribed'], [$klick['status'], trim($klick['body'])], 'Abbestellen mit einem Klick aus dem Postfach, auch ein zweites Mal');
});

T::run('Cron der Website', static function () use ($site, $pdo): void {
    $id = $site->createUser('carlo', MA_PASS);
    maAbo($site, $id, 42, ['access_since' => maTag(-8) . ' 10:00:00', 'start_date' => maTag(-8) . ' 10:00:00']);
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'member_contents_digest_state'");
    $tageslauf = static fn (): string => $site->runPhp("require_once ABSPATH . 'includes/functions.php'; CMS\\Bootstrap::instance(); CMS\\Hooks::doAction('cms_cron_daily'); CMS\\Hooks::doAction('cms_cron_hourly');");
    $ausgabe = $tageslauf() . $tageslauf();
    T::same(1, (int) maWert($site, "SELECT COUNT(*) FROM cms_notifications WHERE user_id = {$id} AND type = 'content'"), 'über die Cron-Hooks, zwei Tagesläufe, ein Hinweis');
    T::same('', trim($ausgabe), 'ohne Ausgabe');
    $jar = (string) $site->login('carlo', MA_PASS);
    $text = maText($site->request('/member/notifications', $jar)['body']);
    T::check(str_contains($text, 'Ein neuer Inhalt ist für dich frei') && str_contains($text, 'Lektion 8'), 'der Hinweis steht im Mitgliederbereich');
    T::check(str_contains(maText($site->request('/member/contents', $jar)['body']), 'Lektion 8'), 'und der Inhalt unter „Deine Inhalte“');
});

T::run('Anzeige im Mitgliederbereich', static function () use ($site, $pdo): void {
    $id = $site->createUser('mika', MA_PASS);
    $abo = maAbo($site, $id, 42);
    $jar = (string) $site->login('mika', MA_PASS);
    $html = $site->request('/member/subscription', $jar)['body'];
    T::check(!str_contains($html, 'data-member-paused') && str_contains($html, 'Silber'), 'laufendes Abo wie bisher');
    $pdo->exec("UPDATE cms_user_subscriptions SET status = 'suspended', paused_at = '2026-12-24 10:00:00' WHERE id = {$abo}");
    $html = $site->request('/member/subscription', $jar)['body'];
    $text = maText((string) strstr($html, 'data-member-paused'));
    T::check(str_contains($text, 'Silber Pausiert seit 24.12.2026') && str_contains($text, 'die Laufzeit steht'), 'Paket, „Pausiert seit“ und was das heißt', mb_substr($text, 0, 300));
    T::check(str_contains(maText($html), 'Gratis'), 'daneben das Paket, das solange gilt');
    $site->request('/member/subscription', $jar, ['action' => 'cancel_subscription', 'confirm_cancel' => '1', 'csrf_token' => LiveSite::csrfToken($html, 'value="cancel_subscription"')]);
    $text = maText($site->request('/member/subscription', $jar)['body']);
    T::check(str_contains($text, 'Das Abo ist gekündigt. Nach der Pause läuft es bis zum Ende der bezahlten Periode.') && str_contains($text, 'Gekündigt. Nach der Pause läuft es noch'), 'kündigen während der Pause');
    T::same(['suspended', 1], [maWert($site, "SELECT status FROM cms_user_subscriptions WHERE id = {$abo}"), (int) maWert($site, "SELECT cancelled_at IS NOT NULL FROM cms_user_subscriptions WHERE id = {$abo}")], 'bleibt pausiert, Kündigung vermerkt');
    $pdo->exec("UPDATE cms_user_subscriptions SET paused_at = NULL, cancelled_at = NULL, end_date = NULL WHERE id = {$abo}");
    $html = $site->request('/member/subscription', $jar)['body'];
    T::check(str_contains(maText((string) strstr($html, 'data-member-paused')), 'Silber Pausiert ') && !str_contains($html, 'value="cancel_subscription"'), 'pausiert vor 4.6.2: ohne Datum, ohne Kündigung');
    T::same(200, $site->request('/member/dashboard', $jar)['status'], 'Dashboard lädt');
});

T::run('Vor dem Datenbank-Update', static function () use ($site, $pdo, $admin): void {
    $id = (int) maWert($site, "SELECT id FROM cms_users WHERE username = 'bea'");
    $abo = (int) maWert($site, "SELECT id FROM cms_user_subscriptions WHERE user_id = {$id}");
    $pdo->exec("UPDATE cms_user_subscriptions SET status = 'active', end_date = NULL WHERE id = {$abo}");
    $pdo->exec('ALTER TABLE cms_user_subscriptions DROP INDEX idx_plan_since, DROP COLUMN access_since, DROP COLUMN paused_at');
    $pdo->exec('ALTER TABLE cms_user_groups DROP COLUMN plan_since');
    foreach (glob($site->dir . '/cache/db_runtime_exists_*') ?: [] as $datei) {
        unlink($datei);
    }
    $codes = [];
    $mitglied = (string) $site->login('bea', MA_PASS);
    foreach ([['/admin/orders', $admin], ['/admin/users?action=edit&id=' . $id, $admin], ['/admin/subscription-settings', $admin], ['/member/subscription', $mitglied], ['/member/notifications', $mitglied]] as [$pfad, $jar]) {
        $codes[] = $site->request($pfad, $jar)['status'];
    }
    T::same([200, 200, 200, 200, 200], $codes, 'alle Seiten laden');
    T::check(str_contains(maAktion($site, $admin, '/admin/orders', ['action' => 'pause_subscription', 'id' => (string) $abo]), 'Das Datenbank-Update steht noch aus.'), 'Pausieren nennt den Grund');
    T::check(str_contains(maAktion($site, $admin, '/admin/users?action=edit&id=' . $id, ['action' => 'change_begin', 'id' => (string) $id, 'subscription_id' => (string) $abo, "begin_expected[{$abo}]" => maTag(-10), "begin_date[{$abo}]" => maTag(-30), "begin_reason[{$abo}]" => 'Grund genug']), 'Das Datenbank-Update steht noch aus.'), 'Beginn ändern ebenso');
    T::same('0', trim($site->runPhp("require_once ABSPATH . 'includes/functions.php'; echo (new CMS\\Services\\Access\\MemberDigest(CMS\\Database::instance()))->run(true);")), 'die Sammelnachricht wartet');
});
