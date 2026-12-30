<?php
/**
 * Bekannte Geräte, Mail bei neuer Anmeldung und Sperre geleakter Passwörter (4.4.3, V50-55).
 *
 * Teil 1 ohne Datenbank (Antwort des Abgleichdienstes, Ausfall, Bezeichnungen), Teil 2 mit `CMS_TEST_DB_*` per HTTP.
 * Es geht keine Anfrage an den echten Dienst.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
$repo = dirname(__DIR__, 2);
define('ABSPATH', $repo . '/CMS/');
spl_autoload_register(static function (string $class) use ($repo): void {
    $file = $repo . '/CMS/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'CMS\\') && is_file($file)) {
        require_once $file;
    }
});

use CMS\Services\Security\KnownDeviceService;
use CMS\Services\Security\LeakedPasswordService;
use CMS\Services\Security\PasswordPolicyService;

T::run('Geleakte Passwörter: Abgleich ohne das Passwort zu übertragen', static function (): void {
    $asked = [];
    $until = 0;
    $now = 1000;
    $suffix = substr(strtoupper(sha1('Sommer2026!x')), 5);
    $answer = ['success' => true, 'status' => 200, 'body' => "0018A45C4D1DEF81644B54AB7F969B88D65:0\r\n" . $suffix . ":37\r\nFFF:2"];
    $service = new LeakedPasswordService([
        'fetch' => static function (string $prefix) use (&$asked, &$answer): array {
            $asked[] = $prefix;

            return $answer;
        },
        'pausedUntil' => static function () use (&$until): int {
            return $until;
        },
        'pause' => static function (int $time) use (&$until): void {
            $until = $time;
        },
        'clock' => static function () use (&$now): int {
            return $now;
        },
    ]);
    T::same(true, $service->isLeaked('Sommer2026!x'), 'Treffer');
    T::same([substr(strtoupper(sha1('Sommer2026!x')), 0, 5)], $asked, 'nur fünf Zeichen des SHA-1-Werts gehen hinaus');
    T::same(false, $service->isLeaked('Winter2026!y'), 'kein Treffer');
    $answer['body'] = $suffix . ':0';
    T::same(false, $service->isLeaked('Sommer2026!x'), 'Füllzeile mit Anzahl 0');

    $answer = ['success' => false, 'status' => 0, 'body' => ''];
    T::same(false, $service->isLeaked('Sommer2026!x'), 'Ausfall blockiert nicht');
    $count = count($asked);
    $service->isLeaked('Sommer2026!x');
    T::same($count, count($asked), 'nach einem Ausfall zunächst keine weitere Anfrage');
    $now += LeakedPasswordService::PAUSE;
    $answer = ['success' => true, 'status' => 200, 'body' => $suffix . ':1'];
    T::same(true, $service->isLeaked('Sommer2026!x'), 'danach wieder');
    $broken = new LeakedPasswordService(['pausedUntil' => static fn (): int => throw new RuntimeException('Datenbank'), 'fetch' => static fn (): array => []]);
    T::same(false, @$broken->isLeaked('x'), 'eigener Fehler blockiert nicht');
});

T::run('Passwort-Richtlinie: Abgleich zuletzt', static function (): void {
    $calls = 0;
    $policy = new PasswordPolicyService(['settings' => static fn (): array => [], 'leaked' => static function (string $password) use (&$calls): bool {
        $calls++;

        return $password === 'Geleakt-Passwort-1!';
    }]);
    T::check(is_string($policy->validate('kurz')) && $calls === 0, 'zu schwach: kein Abgleich');
    T::same(LeakedPasswordService::MESSAGE, $policy->validate('Geleakt-Passwort-1!'), 'geleakt: abgelehnt');
    T::same(true, $policy->validate('Anderes-Passwort-1!'), 'sonst angenommen');
});

T::run('Bezeichnung der Geräte', static function (): void {
    foreach ([
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 Edg/130.0' => 'Edge, Windows',
        'Mozilla/5.0 (X11; Linux x86_64; rv:130.0) Gecko/20100101 Firefox/130.0' => 'Firefox, Linux',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1' => 'Safari, iOS',
        'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Mobile Safari/537.36' => 'Chrome, Android',
        '' => 'Unbekannter Browser',
        '<script>' => 'Unbekannter Browser',
    ] as $agent => $label) {
        T::same($label, KnownDeviceService::label($agent), $label);
    }
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('devices');
$pdo = $site->pdo();
$set = static function (string $name, string $value) use ($pdo): void {
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')->execute([$name, $value]);
};
$set('password_policy.check_leaked', '0'); // keine Anfrage an den echten Dienst
$adminId = (int) $pdo->query("SELECT id FROM cms_users WHERE username = '" . LiveSite::ADMIN_USER . "'")->fetchColumn();
$state = static function (int $userId) use ($pdo): ?array {
    $value = $pdo->query("SELECT meta_value FROM cms_user_meta WHERE meta_key = 'known_devices' AND user_id = " . $userId)->fetchColumn();

    return is_string($value) ? json_decode($value, true) : null;
};
$news = static fn (int $userId): array => array_map(static fn (string $json): array => json_decode($json, true), $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'login_new_device' AND entity_id = " . $userId . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$free = static fn () => $pdo->exec('DELETE FROM cms_login_attempts');
/** Anmeldung im selben Browser (Cookies bleiben). */
$again = static function (string $jar, string $user, string $password) use ($site, $free): int {
    $free();
    $site->request('/logout', $jar);
    $form = $site->request('/cms-login', $jar)['body'];

    return $site->request('/cms-login', $jar, ['csrf_token' => LiveSite::csrfToken($form), 'username' => $user, 'password' => $password])['status'];
};
$cookie = static fn (string $jar): string => preg_match('/\tcms_known_device\t([a-f0-9]{64})/', (string) file_get_contents($jar), $m) === 1 ? $m[1] : '';

T::run('Erste Anmeldung still, neues Gerät mit Mail, bekanntes ohne', static function () use ($site, $adminId, $state, $news, $again, $cookie, $free): void {
    $site->request('/');
    $first = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    T::check($cookie($first) !== '', 'Cookie gesetzt');
    T::check(preg_match('/#HttpOnly_[^\t]*\t.*\tcms_known_device/', (string) file_get_contents($first)) === 1, 'HttpOnly');
    T::same([1, []], [count($state($adminId)['devices'] ?? []), $news($adminId)], 'erstes Gerät ohne Meldung gemerkt');
    T::check(!str_contains((string) json_encode($state($adminId)), $cookie($first)), 'gespeichert ist nur ein Hash');
    $again($first, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    T::same([1, []], [count($state($adminId)['devices'] ?? []), $news($adminId)], 'dasselbe Gerät: nichts Neues');

    for ($i = 0; $i < 4; $i++) {
        $free();
        $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    }
    T::same([true, true, true, false], array_column($news($adminId), 'mail'), 'je neues Gerät eine Meldung, höchstens drei Mails am Tag');
    T::same(5, count($state($adminId)['devices']), 'fünf Geräte');
});

T::run('Sicherheitsseite: Liste, vergessen, Passwortänderung', static function () use ($site, $adminId, $state, $free, $cookie): void {
    $free();
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $page = $site->request('/member/security', $jar)['body'];
    T::check(str_contains($page, 'Bekannte Geräte') && substr_count($page, 'name="device"') === 6 && str_contains($page, 'Dieses Gerät'), 'sechs Geräte, eigenes markiert', (string) substr_count($page, 'name="device"'));
    $id = $state($adminId)['devices'][5]['id'];
    $site->request('/member/security', $jar, ['action' => 'device_forget', 'device' => $id, 'csrf_token' => LiveSite::csrfToken($page, 'member-devices-title')]);
    T::same(false, in_array($id, array_column($state($adminId)['devices'], 'id'), true), 'vergessen');
    $site->request('/member/security', $jar, ['action' => 'device_forget', 'device' => $state($adminId)['devices'][0]['id'], 'csrf_token' => 'falsch']);
    T::same(5, count($state($adminId)['devices']), 'ohne gültiges Formular nicht');

    $form = $site->request('/member/security', $jar)['body'];
    $site->request('/member/security', $jar, ['action' => 'password_change', 'csrf_token' => LiveSite::csrfToken($form, 'value="password_change"'), 'current_password' => LiveSite::ADMIN_PASSWORD, 'new_password' => 'Neues-Kennwort-2027!z', 'confirm_password' => 'Neues-Kennwort-2027!z']);
    $devices = $state($adminId)['devices'];
    T::same([hash('sha256', $adminId . ':' . $cookie($jar))], array_column($devices, 'hash'), 'nach der Änderung zählt nur noch das eigene Gerät');
});

T::run('Rollen und Abschalten', static function () use ($site, $set, $state, $free, $cookie): void {
    $member = $site->createUser('geraet-mitglied', 'Mitglied-Live-2026!x');
    $free();
    $jar = (string) $site->login('geraet-mitglied', 'Mitglied-Live-2026!x');
    T::same([null, ''], [$state($member), $cookie($jar)], 'Standard: Mitglieder ohne Erfassung und ohne Cookie');
    T::check(!str_contains($site->request('/member/security', $jar)['body'], 'Bekannte Geräte'), 'und ohne Liste');
    $set('login_notify.mode', 'all');
    $free();
    $site->login('geraet-mitglied', 'Mitglied-Live-2026!x');
    T::same(1, count($state($member)['devices'] ?? []), 'für alle eingeschaltet');
    $editor = $site->createUser('geraet-redaktion', 'Redaktion-Live-2026!x', 'editor');
    $set('login_notify.mode', 'off');
    $free();
    $site->login('geraet-redaktion', 'Redaktion-Live-2026!x');
    T::same(null, $state($editor), 'aus');
});

T::run('Einstellungen speichern und Auskunft ohne Hash', static function () use ($site, $pdo, $adminId): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $jar = (string) $site->login(LiveSite::ADMIN_USER, 'Neues-Kennwort-2027!z');
    $form = $site->request('/admin/settings?tab=security', $jar)['body'];
    T::same(303, $site->request('/admin/settings?tab=security', $jar, ['form' => 'login_notify', 'mode' => 'all', 'csrf_token' => LiveSite::csrfToken($form, 'id="login-notify"')])['status'], 'gespeichert');
    $form = $site->request('/admin/settings?tab=security', $jar)['body'];
    $site->request('/admin/settings?tab=security', $jar, ['form' => 'login_notify', 'mode' => 'quatsch', 'csrf_token' => LiveSite::csrfToken($form, 'id="login-notify"')]);
    $value = static fn (string $name): string => (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = '{$name}'")->fetchColumn();
    T::same('all', $value('login_notify.mode'), 'unbekannter Wert ändert nichts');
    $site->request('/admin/settings?tab=security', $jar, ['form' => 'password_policy', 'min_length' => '12', 'history' => '5', 'max_age_days' => '0', 'check_leaked' => '1', 'csrf_token' => LiveSite::csrfToken($form, 'id="password-policy"')]);
    T::same('1', $value('password_policy.check_leaked'), 'Abgleich eingeschaltet');
    $form = $site->request('/admin/settings?tab=security', $jar)['body'];
    $site->request('/admin/settings?tab=security', $jar, ['form' => 'password_policy', 'min_length' => '12', 'history' => '5', 'max_age_days' => '0', 'csrf_token' => LiveSite::csrfToken($form, 'id="password-policy"')]);
    T::same('0', $value('password_policy.check_leaked'), 'und wieder aus');

    $export = $site->runPhp("echo json_encode(CMS\\Services\\MemberService::getInstance()->exportCoreUserData({$adminId})['meta']['known_devices'] ?? null);");
    $data = json_decode((string) json_decode($export), true);
    T::check(is_array($data) && isset($data[0]['device'], $data[0]['last_login']) && !str_contains($export, 'hash'), 'Auskunft nennt Geräte ohne Hash', $export);
});

T::run('Rollenwechsel tauscht die Sitzungsnummer (rotateCurrentSession, 4.5.0)', static function () use ($site, $pdo, $free): void {
    $id = $site->createUser('wechsel', 'Wechsel-Live-2026!x');
    $free();
    $jar = (string) $site->login('wechsel', 'Wechsel-Live-2026!x');
    $number = static fn (): string => preg_match('/\tPHPSESSID\t(\S+)/', (string) file_get_contents($jar), $m) === 1 ? $m[1] : '';
    $rows = static fn (): array => $pdo->query("SELECT id FROM cms_sessions WHERE user_id = {$id}")->fetchAll(\PDO::FETCH_COLUMN);
    $site->request('/member/dashboard', $jar);
    $before = $number();
    T::same([hash('sha256', $before)], $rows(), 'eine Sitzung eingetragen');
    $pdo->exec("UPDATE cms_users SET role = 'editor' WHERE id = {$id}");
    T::same(200, $site->request('/member/dashboard', $jar)['status'], 'weiter angemeldet');
    T::check($before !== '' && $number() !== $before, 'neue Sitzungsnummer');
    T::same([hash('sha256', $number())], $rows(), 'alter Eintrag ersetzt, neuer steht sofort da');
});

T::finish();
