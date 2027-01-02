<?php
/** Tägliche Sammelnachricht: wer was bekommt, genau einmal, nach Ausfall und Abbruch. Eingebunden von run.php in der Installation. */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Access\MemberDigest;
use CMS\Services\FeatureHooks\MemberDigestHooks;
use CMS\Services\MemberService;
use CMS\Services\OptionStore;
use CMS\Services\SettingsService;
use CMS\SubscriptionManager;

$tag = static fn (int $tage): string => date('Y-m-d', (int) strtotime(date('Y-m-d') . ' 12:00:00 ' . sprintf('%+d', $tage) . ' days'));
$option = static function (string $name, ?string $wert) use ($db): void {
    $db->execute('DELETE FROM cms_settings WHERE option_name = ?', [$name]);
    if ($wert !== null) {
        Zugriff::einfuegen('settings', ['option_name' => $name, 'option_value' => $wert, 'autoload' => 0]);
    }
    OptionStore::getInstance()->flush();
};
$stand = static fn (?array $wert = null): mixed => $wert === null ? json_decode((string) $db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'member_contents_digest_state'"), true) : $option('member_contents_digest_state', (string) json_encode($wert));
$lauf = static function (bool $start = true): int {
    Zugriff::frisch();

    return (new MemberDigest(CMS\Database::instance()))->run($start);
};
$titel = static function (int $user) use ($db): array {
    $texte = $db->get_col("SELECT message FROM cms_notifications WHERE user_id = ? AND type = 'content' ORDER BY id", [$user]);

    return array_map(static function (string $text): array { $zeilen = explode("\n", $text); sort($zeilen); return $zeilen; }, $texte);
};
$mails = static fn (string $name): array => $db->get_results('SELECT * FROM cms_mail_queue WHERE recipient = ? ORDER BY id', [$name . '@example.test']);
$neustart = static function () use ($db, $stand): void {
    $db->execute('DELETE FROM cms_notifications');
    $db->execute('DELETE FROM cms_mail_queue');
    $db->execute("DELETE FROM cms_user_meta WHERE meta_key = 'contents_digest'");
    $db->execute("DELETE FROM cms_settings WHERE option_name = 'member_contents_digest_state'");
};
$warteschlange = static fn (bool $an): bool => SettingsService::getInstance()->set('mail', 'queue_enabled', $an ? '1' : '0');
$seit = static fn (int $tage): array => ['start_date' => $tag(-$tage) . ' 23:59:00', 'access_since' => $tag(-$tage) . ' 23:59:00'];

Zugriff::leeren();
$warteschlange(true);
$regel = Zugriff::regel(['plan' => 42], 'Silber');
$lektion = Zugriff::inhalt(['title' => 'Lektion „Woche 2“', 'title_en' => 'Lesson week 2', 'slug' => 'woche-2', 'access_rule_id' => $regel, 'access_after_days' => 7]);
Zugriff::inhalt(['title' => 'Kursseite', 'slug' => 'kursseite', 'access_rule_id' => $regel, 'access_after_days' => 7, 'access_for_days' => 3], 'pages');
Zugriff::inhalt(['title' => 'Sofort', 'access_rule_id' => $regel]);
Zugriff::inhalt(['title' => 'Befristet', 'access_rule_id' => $regel, 'access_for_days' => 30]);
Zugriff::inhalt(['title' => 'Verborgen', 'status' => 'private', 'access_rule_id' => $regel, 'access_after_days' => 7]);
Zugriff::inhalt(['title' => 'Entwurf', 'status' => 'draft', 'access_rule_id' => $regel, 'access_after_days' => 7]);
Zugriff::inhalt(['title' => 'Geplant', 'published_at' => $tag(3) . ' 10:00:00', 'access_rule_id' => $regel, 'access_after_days' => 7]);
Zugriff::inhalt(['title' => 'Anderes Paket', 'access_rule_id' => Zugriff::regel(['plan' => 43]), 'access_after_days' => 7]);
Zugriff::inhalt(['title' => 'Kaputte Regel', 'access_rule_id' => Zugriff::regel([['blau', '1']]), 'access_after_days' => 7]);
Zugriff::merker();

$p = [];
foreach (['heute' => 7, 'morgen' => 6, 'gestern' => 8, 'spaet' => 30] as $name => $tage) {
    $p[$name] = $konto('tag-' . $name);
    Zugriff::abo($p[$name], 42, $seit($tage));
}
foreach (['gesperrt' => ['status' => 'inactive'], 'redaktion' => ['role' => 'editor'], 'admin2' => ['role' => 'admin']] as $name => $werte) {
    $p[$name] = $konto($name, $werte);
    Zugriff::abo($p[$name], 42, $seit(7));
}
$p['offen'] = $konto('unbestaetigt', [], false);
Zugriff::abo($p['offen'], 42, $seit(7));
foreach (['ohne-mail' => ['email_contents' => false], 'ohne-alle-mails' => ['email_notifications' => false], 'ohne-hinweis' => ['notify_contents' => false], 'ohne-beides' => ['email_contents' => false, 'notify_contents' => false]] as $name => $wahl) {
    $p[$name] = $konto($name);
    Zugriff::abo($p[$name], 42, $seit(7));
    MemberService::getInstance()->updateNotificationPreferences($p[$name], $wahl + MemberService::NOTIFICATION_PREFERENCE_DEFAULTS);
}
$p['beendet'] = $konto('beendet');
Zugriff::abo($p['beendet'], 42, ['status' => 'cancelled'] + $seit(7));
$p['vorbei'] = $konto('vorbei');
Zugriff::abo($p['vorbei'], 42, ['end_date' => date('Y-m-d H:i:s', time() - 60)] + $seit(7));
$p['pause'] = $konto('pause');
$pause = Zugriff::abo($p['pause'], 42, $seit(7));
SubscriptionManager::instance()->pauseSubscription($pause);
$p['test'] = $konto('testphase');
Zugriff::abo($p['test'], 42, ['status' => 'trial', 'end_date' => $tag(7) . ' 10:00:00'] + $seit(7));
// Abos von vor 4.6.2 ohne gespeicherten Beginn
$p['alt'] = $konto('alt-einzeln');
Zugriff::abo($p['alt'], 42, ['start_date' => $tag(-7) . ' 10:00:00']);
$p['alt-nicht'] = $konto('alt-nicht');
Zugriff::abo($p['alt-nicht'], 42, ['start_date' => $tag(-5) . ' 10:00:00']);
$p['kette'] = $konto('alt-kette');
Zugriff::abo($p['kette'], 43, ['start_date' => $tag(-7) . ' 10:00:00', 'end_date' => $tag(-3) . ' 10:00:00', 'status' => 'cancelled', 'cancelled_at' => $tag(-3) . ' 10:00:00', 'created_at' => $tag(-7) . ' 10:00:00']);
Zugriff::abo($p['kette'], 42, ['start_date' => $tag(-3) . ' 10:00:00', 'created_at' => $tag(-3) . ' 10:00:00']);
// Pakete über eine Gruppe: der spätere Zeitpunkt zählt
$db->execute('UPDATE cms_user_groups SET plan_since = ? WHERE id = 51', [$tag(-40) . ' 10:00:00']);
foreach (['gruppe' => 7, 'gruppe-neu' => 2] as $name => $tage) {
    $p[$name] = $konto($name);
    Zugriff::einfuegen('user_group_members', ['user_id' => $p[$name], 'group_id' => 51, 'joined_at' => $tag(-$tage) . ' 12:00:00']);
}
Zugriff::einfuegen('user_groups', ['id' => 52, 'name' => 'Zugeordnet', 'slug' => 'zugeordnet', 'plan_id' => 42, 'is_active' => 1, 'plan_since' => $tag(-7) . ' 12:00:00']);
Zugriff::einfuegen('user_groups', ['id' => 53, 'name' => 'Aus', 'slug' => 'aus', 'plan_id' => 42, 'is_active' => 0, 'plan_since' => $tag(-7) . ' 12:00:00']);
foreach (['zuordnung' => 52, 'gruppe-aus' => 53] as $name => $gruppe) {
    $p[$name] = $konto($name);
    Zugriff::einfuegen('user_group_members', ['user_id' => $p[$name], 'group_id' => $gruppe, 'joined_at' => $tag(-90) . ' 12:00:00']);
}

// ── Aus ─────────────────────────────────────────────────────────────────────
MemberDigestHooks::register();
Zugriff::frisch();
Hooks::doAction('cms_cron_daily');
Hooks::doAction('cms_cron_hourly');
$soll([0, null, 0], [$lauf(), $stand(), (int) $db->get_var('SELECT COUNT(*) FROM cms_notifications')], 'ab Werk aus: kein Lauf, kein Stand');
$soll(0, (static function (): int { Zugriff::frisch(); MemberDigest::isEnabled(); $lauf = new ReflectionMethod(MemberDigestHooks::class, 'run'); return Zugriff::abfragen(static fn () => [$lauf->invoke(null, true), $lauf->invoke(null, false)]); })(), 'ausgeschaltet keine Abfrage');

// ── Erster Lauf ─────────────────────────────────────────────────────────────
$option('member_contents_digest', '1');
$soll([0, null], [$lauf(false), $stand()], 'der stündliche Lauf beginnt keinen Tag');
$erwartet = ['heute', 'offen', 'ohne-mail', 'ohne-alle-mails', 'ohne-hinweis', 'test', 'alt', 'kette', 'gruppe', 'zuordnung'];
$soll(count($erwartet), $lauf(), 'erster Lauf: nur, wessen siebter Tag heute ist');
$soll([['Kursseite', 'Lektion „Woche 2“']], $titel($p['heute']), 'ein Hinweis mit beiden Titeln, ohne sofort freie, verborgene, geplante und Entwürfe');
$ohne = [];
foreach ($p as $name => $id) {
    if ($titel($id) !== [] || $mails($db->get_var('SELECT username FROM cms_users WHERE id = ?', [$id])) !== []) {
        $ohne[] = $name;
    }
}
sort($ohne);
sort($erwartet);
$soll($erwartet, $ohne, 'niemand sonst: gestern schon frei, gesperrte Konten, Redaktion, beendet, abgelaufen, pausiert, inaktive Gruppe');
$soll([1, 0, 0, 0, 1], [count($mails('tag-heute')), count($mails('unbestaetigt')), count($mails('ohne-mail')), count($mails('ohne-alle-mails')), count($mails('ohne-hinweis'))], 'E-Mail nur an bestätigte Adressen und nur, wer sie nicht abbestellt hat');
$soll([1, []], [count($titel($p['ohne-mail'])), $titel($p['ohne-hinweis'])], 'Hinweis und E-Mail lassen sich getrennt abbestellen');
$mail = $mails('tag-heute')[0];
$soll(['member-contents', 'plain', 'pending'], [$mail->source, $mail->content_type, $mail->status], 'über die Warteschlange, als Massenmail');
$soll([true, true, true, true], [str_contains($mail->body, '- Lektion „Woche 2“') && str_contains($mail->body, '/woche-2'), str_contains($mail->body, SITE_URL . '/member/contents'), str_contains($mail->body, '/cms-contents-unsubscribe/' . $p['heute'] . '-'), str_contains($mail->headers, 'One-Click') && str_contains($mail->headers, 'List-Unsubscribe')], 'Titel mit Adresse, Liste im Mitgliederbereich, Abmeldelink');
$soll(0, preg_match('/Verborgen|Entwurf|Geplant|Anderes|Kaputte|Geheimwort/', $mail->body . $mail->subject), 'kein gesperrter oder verborgener Titel, kein Text');
$hinweis = $db->get_row("SELECT * FROM cms_notifications WHERE user_id = ?", [$p['heute']]);
$soll(['content', '/member/contents', '2 neue Inhalte sind für dich frei'], [$hinweis->type, $hinweis->url, $hinweis->title], 'Hinweis führt zu „Deine Inhalte“');
$soll(['done' => $tag(0)], $stand(), 'Tag abgeschlossen');

// ── Genau einmal ────────────────────────────────────────────────────────────
$soll([0, 0, 1, 1], [$lauf(), $lauf(false), count($titel($p['heute'])), count($mails('tag-heute'))], 'ein zweiter Lauf am selben Tag meldet nichts');
MemberDigest::reset();
$soll([0, 1], [$lauf(), count($titel($p['heute']))], 'auch nach Aus- und Einschalten nicht');
$stand(['done' => $tag(-1)]);
$db->execute('UPDATE cms_user_meta SET meta_value = REPLACE(meta_value, ?, ?) WHERE meta_key = ?', [$tag(0), $tag(-1), 'contents_digest']);
$soll([0, 1], [$lauf(), count($titel($p['heute']))], 'am nächsten Tag nicht noch einmal dieselben Titel');

// ── Ausfall ─────────────────────────────────────────────────────────────────
$neustart();
Zugriff::inhalt(['title' => 'Tag 28', 'access_rule_id' => $regel, 'access_after_days' => 28]);
Zugriff::inhalt(['title' => 'Tag 29 kurz', 'access_rule_id' => $regel, 'access_after_days' => 28, 'access_for_days' => 2]);
Zugriff::inhalt(['title' => 'Tag 10', 'access_rule_id' => $regel, 'access_after_days' => 10]);
$stand(['done' => $tag(-4)]);
$lauf();
$soll([[['Kursseite', 'Lektion „Woche 2“']], [['Kursseite', 'Lektion „Woche 2“']], [['Tag 28']]], [$titel($p['heute']), $titel($p['gestern']), $titel($p['spaet'])], 'nach vier Tagen Ausfall eine Nachricht über alles, was noch frei ist; inzwischen wieder Geschlossenes fehlt');
$neustart();
$stand(['done' => '2020-01-01']);
$lauf();
$soll([[], 1], [$titel($konto('leer')), count($titel($p['spaet']))], 'nach sehr langem Ausfall höchstens 14 Tage zurück');
$soll([[['Tag 28']]], [$titel($p['spaet'])], 'Tag 10 und Tag 7 liegen länger zurück');

// ── Abbruch ─────────────────────────────────────────────────────────────────
$neustart();
$db->execute('RENAME TABLE cms_mail_queue TO cms_mail_queue_weg');
$fehler = '';
try {
    $lauf();
} catch (Throwable $e) {
    $fehler = $e::class;
}
$soll([true, 0, 0, ['cursor' => 0, 'day' => $tag(0), 'from' => $tag(-1)]], [$fehler !== '', (int) $db->get_var('SELECT COUNT(*) FROM cms_notifications'), (int) $db->get_var("SELECT COUNT(*) FROM cms_user_meta WHERE meta_key = 'contents_digest'"), $stand()], 'Abbruch mitten im Block: nichts halb gespeichert, der Tag bleibt offen');
$db->execute('RENAME TABLE cms_mail_queue_weg TO cms_mail_queue');
$soll([10, 1, 1], [$lauf(false), count($titel($p['heute'])), count($mails('tag-heute'))], 'der stündliche Lauf holt ihn nach');
$neustart();
$stand(['cursor' => $p['heute'], 'day' => $tag(0), 'from' => $tag(-1)]);
$soll([9, 0, 1], [$lauf(false), count($titel($p['heute'])), count($titel($p['test']))], 'fortgesetzt wird nach dem letzten fertigen Konto');
$neustart();
$stand(['cursor' => $p['zuordnung'], 'day' => $tag(-1), 'from' => $tag(-2)]);
$lauf(false);
$soll([1, 1, ['done' => $tag(0)]], [count($titel($p['gestern'])), count($titel($p['heute'])), $stand()], 'ein unfertiger Vortag geht im neuen Tag auf, niemand fehlt');
$neustart();
$stand(['day' => 'kaputt', 'cursor' => 'x']);
$soll(10, $lauf(), 'unlesbarer Stand: wie beim ersten Lauf');
$neustart();
$stand(['done' => $tag(2)]);
$soll(0, $lauf(), 'zurückgestellte Uhr: kein Lauf');

// ── Nach der Pause und nach einer geänderten Angabe ─────────────────────────
$neustart();
$lauf();
SubscriptionManager::instance()->pauseSubscription((int) $db->get_var('SELECT id FROM cms_user_subscriptions WHERE user_id = ?', [$p['heute']]));
$db->execute('UPDATE cms_user_subscriptions SET paused_at = paused_at - INTERVAL 1 DAY WHERE user_id = ?', [$p['heute']]);
SubscriptionManager::instance()->resumeSubscription((int) $db->get_var('SELECT id FROM cms_user_subscriptions WHERE user_id = ?', [$p['heute']]));
$db->execute('UPDATE cms_user_subscriptions SET access_since = access_since - INTERVAL 1 DAY WHERE user_id = ?', [$p['heute']]);
$db->execute('UPDATE cms_user_meta SET meta_value = REPLACE(meta_value, ?, ?) WHERE meta_key = ?', [$tag(0), $tag(-1), 'contents_digest']);
$stand(['done' => $tag(-1)]);
$lauf();
$soll(1, count($titel($p['heute'])), 'läuft derselbe Tag nach einer Pause erneut ab, kommt keine zweite Nachricht');

// ── Regeln: angemeldet, Gruppe, jedes Paket, Rolle, Filter, Autor ───────────
$neustart();
Zugriff::leeren();
$db->execute('DELETE FROM cms_users WHERE id > 1');
foreach (['angemeldet' => [['logged_in', '']], 'gruppe' => [['group', 51]], 'jedes' => [['plan', '*']], 'rolle' => [['plan', 42], ['role', 'member']]] as $name => $bedingung) {
    Zugriff::inhalt(['title' => $name, 'access_rule_id' => Zugriff::regel($bedingung), 'access_after_days' => 7]);
}
$autor = $konto('autorin', ['role' => 'author']);
Zugriff::abo($autor, 43, $seit(7));
Zugriff::inhalt(['title' => 'Eigener', 'author_id' => $autor, 'access_rule_id' => Zugriff::regel(['plan' => 43]), 'access_after_days' => 7]);
$neu = $konto('frisch', ['created_at' => $tag(-7) . ' 12:00:00']);
$drin = $konto('drin');
Zugriff::einfuegen('user_group_members', ['user_id' => $drin, 'group_id' => 51, 'joined_at' => $tag(-7) . ' 12:00:00']);
$kunde = $konto('kunde');
Zugriff::abo($kunde, 43, $seit(7));
$lauf();
$soll([[['angemeldet']], [['gruppe', 'jedes']], [['Eigener', 'jedes']]], [$titel($neu), $titel($drin), $titel($kunde)], 'angemeldet, Gruppe samt ihrem Paket und jedes Paket; über die Rolle sofort Freies ist keine Meldung');
$soll([['jedes']], $titel($autor), 'der eigene Inhalt ist keine Meldung');
$neustart();
$filter = static fn (mixed $urteil, mixed $zeile): mixed => str_contains((string) ((array) $zeile)['title'], 'jedes') ? 'denied' : $urteil;
Hooks::addFilter(ContentAccess::FILTER, $filter, 10, 3);
$lauf();
$soll([['Eigener']], $titel($kunde), 'was der Filter sperrt, steht nicht in der Nachricht');
Hooks::removeFilter(ContentAccess::FILTER, $filter, 10);
$neustart();
Hooks::addFilter('cms_membership_terms', $kaputt = static fn (array $terms, int $user): array => $user === $kunde ? throw new RuntimeException('kaputt') : $terms, 10, 2);
$soll([3, []], [$lauf(), $titel($kunde)], 'ein Fehler bei einer Person hält die anderen nicht auf');
Hooks::removeFilter('cms_membership_terms', $kaputt, 10);

// ── Viele Titel, Sprache, Warteschlange aus ─────────────────────────────────
$neustart();
$viele = Zugriff::regel(['plan' => 43]);
foreach (range(1, 12) as $i) {
    Zugriff::inhalt(['title' => "Kapitel\n" . $i, 'title_en' => 'Chapter ' . $i, 'access_rule_id' => $viele, 'access_after_days' => 7]);
}
$lauf();
$zeilen = explode("\n", (string) $db->get_var('SELECT message FROM cms_notifications WHERE user_id = ?', [$kunde]));
$soll([11, 'und 4 weitere'], [count($zeilen), end($zeilen)], 'höchstens zehn Titel, dann die Zahl der übrigen; kein Umbruch im Titel');
$neustart();
$warteschlange(false);
$lauf();
$soll([1, []], [count($titel($kunde)), $mails('kunde')], 'ohne Warteschlange nur der Hinweis im Mitgliederbereich');
$warteschlange(true);

// ── Abmeldelink ─────────────────────────────────────────────────────────────
$marke = MemberDigest::token($kunde);
$soll([$kunde, 0, 0, 0, 0], [MemberDigest::userOfToken($marke), MemberDigest::userOfToken(str_replace($kunde . '-', $neu . '-', $marke)), MemberDigest::userOfToken(substr($marke, 0, -1)), MemberDigest::userOfToken(''), MemberDigest::userOfToken('0-' . str_repeat('0', 64))], 'Abmeldelink gilt für genau ein Konto');

// ── Ohne Zeitangabe, ohne Regeln ────────────────────────────────────────────
$neustart();
$option('content_access_schedules_used', '0');
$soll([0, null], [$lauf(), $stand()], 'ohne Zeitangabe auf der Website kein Lauf');

Zugriff::antworte($results);
