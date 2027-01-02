<?php
/** Auskunft, Löschung, Löschregel, Läufe im Cron, Alarm und Helfer. Eingebunden von run.php in der Installation. */

declare(strict_types=1);

use CMS\Database;
use CMS\Hooks;
use CMS\Services\Access\MemberDigest;
use CMS\Services\Access\Membership;
use CMS\Services\Access\MembershipRuns;
use CMS\Services\Access\PersonKey;
use CMS\Services\Access\TrialService;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\Sources\MembershipRunCheck;
use CMS\Services\DataRetentionService;
use CMS\Services\FeatureHooks\MemberDigestHooks;
use CMS\Services\FeatureHooks\TrialHooks;
use CMS\Services\MailQueueService;
use CMS\Services\OptionStore;
use CMS\Services\Retention\PersonKeyRetention;
use CMS\Services\UserDataExporter;
use CMS\Services\UserService;

$db = Database::instance();
$trials = TrialService::getInstance();
$results = [];
$soll = static function (mixed $expected, mixed $actual, string $label) use (&$results): void {
    $results[] = [$expected, $actual, $label];
};
$konto = static function (string $name, string $email = '') use ($db): int {
    $id = Zugriff::einfuegen('users', ['username' => $name, 'email' => $email !== '' ? $email : $name . '@example.test', 'password' => 'x', 'display_name' => $name, 'role' => 'member', 'status' => 'active', 'created_at' => '2026-01-01 10:00:00']);
    Zugriff::einfuegen('user_meta', ['user_id' => $id, 'meta_key' => 'email_verified_at', 'meta_value' => '2026-01-01 10:00:00']);

    return $id;
};
$option = static function (string $name, string $value) use ($db): void {
    $db->execute('DELETE FROM cms_settings WHERE option_name = ?', [$name]);
    $db->execute('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)', [$name, $value]);
    OptionStore::getInstance()->flush();
};
$auskunft = static fn (int $user, string $email): array => UserDataExporter::collect($db->getPdo(), 'cms_', $user, $email);
$zeile = static fn (string $email): array => (array) $db->get_row('SELECT * FROM cms_trial_uses WHERE person_key = ?', [PersonKey::forEmail($email)]);
/** So viele Monate und Tage liegt die Löschung des Kontos zurück. */
$altern = static fn (string $email, string $spanne): mixed => $db->execute('UPDATE cms_trial_uses SET closed_at = ? WHERE person_key = ?', [date('Y-m-d H:i:s', strtotime($spanne)), PersonKey::forEmail($email)]);
$plan = $db->get_row('SELECT * FROM cms_subscription_plans WHERE id = 42');

TrialHooks::register();
MemberDigestHooks::register();

// ── Ohne Testphase: kein Lauf, keine Prüfung ────────────────────────────────
Hooks::doAction('cms_cron_daily');
$soll([], MembershipRuns::all(), 'ohne Testphase und ohne Nachricht kein Eintrag zu einem Lauf');
$soll([], MembershipRunCheck::create()->run(AlertService::instance()), 'und keine Prüfung');

// ── Auskunft ────────────────────────────────────────────────────────────────
$anna = $konto('anna');
$soll(true, $trials->start($anna, 42)['success'], 'Vorbedingung: Testphase begonnen');
$key = PersonKey::forEmail('anna@example.test');
$export = $auskunft($anna, 'anna@example.test');
$soll(['plan_id', 'started_at', 'ends_at', 'converted_at'], array_keys($export['trial_uses'][0] ?? []), 'T462-61 Auskunft: Paket, Beginn und Ende der Testphase');
$soll(true, ($export['subscriptions'][0]['access_since'] ?? null) !== null && array_key_exists('paused_at', $export['subscriptions'][0]), 'Auskunft: Beginn der Mitgliedschaft und Pause am Abo');
$soll(false, str_contains((string) json_encode($export), $key), 'S462-18 der Prüfwert steht nicht in der Auskunft');
$soll([], $auskunft(0, 'Anna+x@example.test')['trial_uses'] ?? null, 'ohne Konto nennt die Auskunft keine Testphase eines bestehenden Kontos');

// ── Löschung ────────────────────────────────────────────────────────────────
$mail = MailQueueService::getInstance();
foreach ([TrialService::MAIL_SOURCE, MemberDigest::MAIL_SOURCE, 'orders'] as $source) {
    $mail->enqueuePlainStrict('anna@example.test', 'Betreff', 'Text', [], $source);
}
$ended = [];
Hooks::addAction('cms_subscription_trial_ended', static function (mixed ...$values) use (&$ended): void {
    $ended[] = $values;
}, 10, 4);
$soll(true, UserService::getInstance()->deleteUser($anna, true), 'Konto gelöscht');
$row = $zeile('anna@example.test');
$soll([null, null, true], [$row['user_id'], $row['subscription_id'], abs(strtotime((string) $row['closed_at']) - time()) < 60], 'T462-61 Eintrag ohne Konto und Abo, die Frist zählt ab dem Löschen');
$soll([0, 0, 0], array_map(static fn (string $table): int => (int) $db->get_var("SELECT COUNT(*) FROM cms_{$table} WHERE user_id = ?", [$anna]), ['trial_uses', 'user_subscriptions', 'user_meta']), 'T462-61 kein Konto mehr in den Tabellen');
$soll(['orders'], $db->get_col("SELECT source FROM cms_mail_queue WHERE recipient = 'anna@example.test'"), 'wartende Erinnerung und Nachricht verworfen');
Hooks::doAction('cms_cron_daily');
$soll([], $ended, 'das Löschen meldet kein Ende der Testphase');
$soll(1, count($auskunft(0, 'Anna+x@example.test')['trial_uses'] ?? []), 'T462-61 Auskunft ohne Konto über das bestätigte Postfach');

$neu = $konto('anna-neu', 'Anna+neu@example.test');
$soll(TrialService::USED, $trials->start($neu, 42)['error'] ?? '', 'T462-51 dasselbe Postfach testet nach dem Löschen nicht noch einmal');
$soll(1, count($auskunft($neu, 'Anna+neu@example.test')['trial_uses'] ?? []), 'die Auskunft des neuen Kontos nennt die frühere Testphase');
$soll(0, count($auskunft($neu, '')['trial_uses'] ?? ['fehlt']), 'ohne bestätigte Adresse nicht');

// Die Testphase ist lange vorbei, gelöscht wird erst heute.
$bert = $konto('bert');
$trials->start($bert, 42);
$db->execute("UPDATE cms_trial_uses SET started_at = '2024-01-01 10:00:00', ends_at = '2024-01-15 23:59:59', closed_at = '2024-01-16 03:00:00' WHERE user_id = ?", [$bert]);
UserService::getInstance()->deleteUser($bert, true, false);
DataRetentionService::getInstance()->run();
$soll(true, $zeile('bert@example.test') !== [], 'eine alte Testphase: Die Frist beginnt trotzdem mit dem Löschen des Kontos');

// ── Löschregel ──────────────────────────────────────────────────────────────
$rule = DataRetentionService::getInstance()->getRules()[PersonKeyRetention::RULE] ?? null;
$soll(['12 Monate', 'anonymize', '/admin/packages'], [$rule?->limitText(), $rule?->action, $rule?->settingsUrl], 'Löschregel mit Frist, Aktion und Link');
$altern('anna@example.test', '-11 months');
$soll([0, 0], [PersonKeyRetention::countDue(), PersonKeyRetention::prune()], 'nach 11 Monaten bleibt der Prüfwert');
$altern('anna@example.test', '-12 months -2 days');
$soll([1, 1, []], [PersonKeyRetention::countDue(), PersonKeyRetention::prune(), $zeile('anna@example.test')], 'T462-61 nach 12 Monaten leert die Löschregel den Prüfwert');
$soll(true, $trials->start($neu, 42)['success'], 'T462-51 danach ist eine Testphase wieder möglich');
$soll(false, PersonKeyRetention::countDue() > 0, 'bestehende Konten sind nie fällig');
$soll([12, 12, 60, 3], array_map(static function (string $value) use ($option): int {
    $option(PersonKeyRetention::OPTION, $value);

    return PersonKeyRetention::months();
}, ['', 'abc', '999', '3']), 'Frist: unlesbar gilt 12, höchstens 60');

// Ein Konto verschwindet an der Kontolöschung vorbei.
$carl = $konto('carl');
$trials->start($carl, 42);
$db->execute('DELETE FROM cms_user_subscriptions WHERE user_id = ?', [$carl]);
$db->execute('DELETE FROM cms_users WHERE id = ?', [$carl]);
PersonKeyRetention::prune();
$row = $zeile('carl@example.test');
$soll([true, null, true], [$row !== [], $row['user_id'] ?? null, ($row['closed_at'] ?? null) !== null], 'der Tageslauf löst den Bezug zu verschwundenen Konten');

// 0 Monate
$option(PersonKeyRetention::OPTION, '0');
$soll(['sofort', true], [PersonKeyRetention::rule()->limitText(), PersonKeyRetention::rule()->days() > 0], '0 Monate: sofort, die Regel bleibt aktiv');
$dora = $konto('dora');
$trials->start($dora, 42);
UserService::getInstance()->deleteUser($dora, true);
$soll([], $zeile('dora@example.test'), 'T462-61 bei 0 Monaten geht der Prüfwert mit dem Konto');
$soll([true, 0], [PersonKeyRetention::prune() > 0, (int) $db->get_var('SELECT COUNT(*) FROM cms_trial_uses WHERE user_id IS NULL AND person_key IS NOT NULL')], 'und die Regel leert auch ältere');
$option(PersonKeyRetention::OPTION, '12');

// ── Läufe und Alarm ─────────────────────────────────────────────────────────
Hooks::doAction('cms_cron_daily');
OptionStore::getInstance()->flush();
$runs = MembershipRuns::all();
$soll([['trials'], true], [array_keys($runs), $runs['trials']['ok'] ?? null], 'nach der ersten Testphase steht der Lauf da');
$erna = $konto('erna');
$trials->start($erna, 42);
$db->execute("UPDATE cms_users SET email = 'keine Adresse' WHERE id = ?", [$erna]);
$db->execute("UPDATE cms_user_subscriptions SET end_date = ? WHERE user_id = ?", [date('Y-m-d', strtotime('+2 days')) . ' 23:59:59', $erna]);
$db->execute('UPDATE cms_trial_uses SET started_at = started_at - INTERVAL 12 DAY WHERE user_id = ?', [$erna]);
$option('mail_queue_enabled', '1');
Hooks::doAction('cms_cron_daily');
$runs = MembershipRuns::all();
$soll([1, false], [$runs['trials']['failed'] ?? null, $runs['trials']['ok'] ?? null], 'eine gescheiterte Erinnerung zählt als Fehler');
$soll('0 abgelaufen, 0 vorzeitig beendet, 0 erinnert, 1 Fehler.', MembershipRuns::describe('trials', $runs['trials']), 'Ergebnis in Worten');
$check = MembershipRunCheck::create();
$soll(['membership.run_failed:trials' => 'raised'], $check->run(AlertService::instance()), 'Alarm wird ausgelöst');
$alert = $db->get_row("SELECT * FROM cms_alert_state WHERE alert_key = 'membership.run_failed:trials'");
$soll(['warning', null], [$alert->severity ?? '', $alert->resolved_at ?? null], 'Alarm als Warnung offen');
$soll(false, str_contains((string) json_encode($alert), 'erna'), 'Alarm ohne Angaben zur Person');
$db->execute("UPDATE cms_users SET email = 'erna@example.test' WHERE id = ?", [$erna]);
Hooks::doAction('cms_cron_daily');
$check->run(AlertService::instance());
$soll(true, $db->get_var("SELECT resolved_at FROM cms_alert_state WHERE alert_key = 'membership.run_failed:trials'") !== null, 'ein sauberer Lauf entwarnt');

$option(MemberDigest::OPTION, '1');
Hooks::doAction('cms_cron_daily');
$soll(true, MembershipRuns::all()['contents']['ok'] ?? null, 'Lauf der Nachricht über neu freie Inhalte');
$state = static fn (int $days): mixed => $option('member_contents_digest_state', (string) json_encode(['cursor' => 7, 'day' => date('Y-m-d'), 'from' => date('Y-m-d', strtotime("-{$days} days"))]));
$state(1);
$soll(true, MembershipRuns::all()['contents']['ok'], 'ein unfertiger Lauf von heute ist kein Rückstand');
$state(4);
$runs = MembershipRuns::all();
$soll([false, true], [$runs['contents']['ok'], str_contains(MembershipRuns::describe('contents', $runs['contents']), 'im Rückstand seit ' . date('d.m.Y', strtotime('-4 days')))], 'vier Tage Rückstand');
$soll('raised', $check->run(AlertService::instance())['membership.run_failed:contents'] ?? '', 'Alarm beim Rückstand');
$option(MemberDigest::OPTION, '0');
$soll(['trials'], array_keys(MembershipRuns::all()), 'ausgeschaltet: keine Anzeige');

// ── Helfer für Themes und Plugins ───────────────────────────────────────────
$fee = $konto('fee');
Membership::flush();
$soll([[], []], [cms_memberships(), cms_memberships($fee)], 'cms_memberships(): Gast und Konto ohne Paket');
Zugriff::abo($fee, 43);
Membership::flush();
$terms = cms_memberships($fee);
$soll([[43, true]], array_map(static fn ($term): array => [$term->id, $term->grantsAccess()], $terms), 'cms_memberships(): Paket des Kontos');
$soll(null, cms_trial_offer(['trial_days' => 0] + (array) $plan), 'cms_trial_offer(): Paket ohne Testtage');
$soll(['days' => 14, 'ends_at' => date('Y-m-d', strtotime('+14 days')) . ' 23:59:59', 'allowed' => false, 'reason' => 'login', 'url' => '/order?plan=42'], cms_trial_offer($plan), 'cms_trial_offer(): Gast');
$gerd = $konto('gerd');
$soll([true, ''], [cms_trial_offer($plan, $gerd)['allowed'], cms_trial_offer($plan, $gerd)['reason']], 'cms_trial_offer(): darf testen');
$trials->start($gerd, 42);
$soll([false, TrialService::RUNNING], [cms_trial_offer($plan, $gerd)['allowed'], cms_trial_offer($plan, $gerd)['reason']], 'cms_trial_offer(): testet gerade');

// ── Datenschutzerklärung ────────────────────────────────────────────────────
require_once ABSPATH . 'admin/modules/legal/LegalSitesModule.php';
$text = static function () : string {
    $module = new LegalSitesModule();

    return (string) (new ReflectionMethod($module, 'buildTrialPrivacySection'))->invoke($module);
};
$soll([true, true], [str_contains($text(), 'Kostenlose Testphase'), str_contains($text(), 'noch 12 Monate gespeichert')], 'Vorlage der Datenschutzerklärung nennt Testphase und Frist');
$option(PersonKeyRetention::OPTION, '0');
$soll(true, str_contains($text(), 'löschen wir auch den Prüfwert'), 'mit 0 Monaten ohne Frist');
$option(PersonKeyRetention::OPTION, '12');
$db->execute('UPDATE cms_subscription_plans SET trial_days = 0');
$soll(true, $text() !== '', 'keine Testphase mehr im Angebot: Der Abschnitt bleibt, solange Prüfwerte gespeichert sind');
$db->execute('UPDATE cms_trial_uses SET person_key = NULL');
$soll('', $text(), 'ohne Angebot und ohne Prüfwerte kein Abschnitt');
$db->execute('UPDATE cms_subscription_plans SET trial_days = 14 WHERE id = 42');

// ── Vor dem Datenbank-Update ────────────────────────────────────────────────
$db->execute('ALTER TABLE cms_user_subscriptions DROP INDEX idx_plan_since, DROP COLUMN access_since, DROP COLUMN paused_at');
$export = $auskunft($fee, 'fee@example.test');
$soll([1, false], [count($export['subscriptions'] ?? []), array_key_exists('access_since', $export['subscriptions'][0] ?? [])], 'vor dem Update: Abos in der Auskunft, ohne die neuen Spalten');
$db->execute('DROP TABLE cms_trial_uses');
foreach (glob(ABSPATH . 'cache/db_runtime_exists_*') ?: [] as $file) {
    unlink($file);
}
Zugriff::antworte($results);
