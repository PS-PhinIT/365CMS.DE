<?php
/**
 * HTTP-Teil der Suite `mfa-enforcement` (Audit 4.3.6, AP-436-01): echte Testinstallation (Installer wie `install.php`, Schritt 5)
 * hinter dem eingebauten PHP-Server, Anmeldung über `/cms-login` und `/mfa-challenge`, Passkeys über einen Software-Authenticator
 * (EC P-256, WebAuthn-Assertion und Attestation `none` hier erzeugt). Wird von `run.php` eingebunden.
 *
 *  - AUTH-01: Passwort-Anmeldung × {nur TOTP, nur Passkey mit UV, beides, kein Faktor}; ein Konto unter MFA-Zwang mit Passkey als
 *    einzigem Faktor kommt ohne Passkey-Assertion nicht in den Mitgliederbereich. Assertion ohne UV-Bit, mit fremdem Passkey, mit
 *    eigenem Passkey ohne bekannte User Verification (`user_verified` NULL), mit abgelaufener (> 300 s) oder wiederholter
 *    Challenge: abgelehnt; nach fünf Fehlversuchen ist die ausstehende Anmeldung verworfen. Entra-Anmeldung ohne `amr`-Nachweis (Kindprozess, `EntraSsoService::finishLogin()`) für dieselben Konten.
 *  - AUTH-03: Passkey-Registrierung bei Schreibfehler der Datenbank meldet einen Fehler, ohne Ausnahmetext.
 *  - REFS-19: Anmeldung und angemeldete Aufrufe von Login, Registrierung und Passwort-Reset mit genau einer Weiterleitung;
 *    Mitglied ruft `/admin` oder `/admin/posts` auf: ein Sprung auf `/member/dashboard`.
 *
 *   CMS_TEST_DB_HOST=127.0.0.1 CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/mfa-enforcement/run.php [-v]
 *
 * Ohne Datenbank (oder ohne pdo_mysql/curl) überspringt sich dieser Teil mit Hinweis.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';

const MFA_E2E_PASSWORD = 'E2e-Passwort-2026!x';
const MFA_E2E_ADMIN_PASSWORD = 'E2e-Admin-2026!xY';

if ((string) getenv('CMS_TEST_DB_HOST') === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl')) {
    $why = 'HTTP-Teil übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)';
    echo '  ' . $why . PHP_EOL;
    T::info($why);

    return;
}

$mfaE2e = ['processes' => [], 'db' => TestDatabasePrefix::resolve('mfae2e_') . getmypid(), 'site' => sys_get_temp_dir() . '/cms-mfa-e2e-' . getmypid()];
register_shutdown_function(static function () use (&$mfaE2e): void {
    foreach ($mfaE2e['processes'] as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    try {
        mfaE2eAdminPdo()->exec('DROP DATABASE IF EXISTS `' . $mfaE2e['db'] . '`');
    } catch (\Throwable) {
    }
    mfaE2eRemoveTree($mfaE2e['site']);
});

$port = mfaE2eFreePort();
$base = 'http://localhost:' . $port;
mfaE2eBuildSite($mfaE2e['site']);
mfaE2eAdminPdo()->exec('DROP DATABASE IF EXISTS `' . $mfaE2e['db'] . '`');
mfaE2eAdminPdo()->exec('CREATE DATABASE `' . $mfaE2e['db'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/install.php') . ' ' . escapeshellarg($mfaE2e['site']) . ' ' . escapeshellarg($mfaE2e['db']) . ' ' . escapeshellarg($base) . ' ' . escapeshellarg(MFA_E2E_ADMIN_PASSWORD), $code);
if ($code !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)');

    return;
}
$pdo = mfaE2eSitePdo($mfaE2e['db']);
$mfaE2e['processes'][] = mfaE2eStartServer($mfaE2e['site'], $port);

// ── Konten ───────────────────────────────────────────────────────────────────────────────────────────────────────────
// Rolle editor steht unter MFA-Zwang. ed_* = Faktor-Matrix, mem = Mitglied ohne Faktor (REFS-19, AUTH-03).
$hash = password_hash(MFA_E2E_PASSWORD, PASSWORD_BCRYPT);
$userIds = [];
foreach (['ed_none' => 'editor', 'ed_totp' => 'editor', 'ed_pk' => 'editor', 'ed_both' => 'editor', 'ed_legacy' => 'editor', 'mem' => 'member', 'mem_pk' => 'member'] as $name => $role) {
    $pdo->prepare("INSERT INTO cms_users (username, email, display_name, password, role, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'active', NOW(), NOW())")
        ->execute([$name, $name . '@example.test', ucfirst($name), $hash, $role]);
    $userIds[$name] = (int) $pdo->lastInsertId();
}
foreach (['ed_totp', 'ed_both'] as $name) {
    $pdo->prepare("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (?, 'mfa_enabled', '1')")->execute([$userIds[$name]]);
}
$keys = [
    'ed_pk' => new MfaE2eAuthenticator(),
    'ed_both' => new MfaE2eAuthenticator(),
    'ed_legacy' => new MfaE2eAuthenticator(),
    'mem_pk' => new MfaE2eAuthenticator(),
];
foreach ($keys as $name => $authenticator) {
    // ed_legacy: Bestandspasskey ohne bekannte User Verification (user_verified NULL) – kein anerkannter Faktor.
    $pdo->prepare("INSERT INTO cms_passkey_credentials (user_id, credential_id, public_key, sign_count, name, user_verified) VALUES (?, ?, ?, 0, 'Test', ?)")
        ->execute([$userIds[$name], base64_encode($authenticator->credentialId), $authenticator->publicKeyPem(), $name === 'ed_legacy' ? null : 1]);
}
$policy = mfaE2eChild($mfaE2e['site'], <<<'PHP'
    echo json_encode(\CMS\Services\Security\MfaEnforcementService::save(['editor'], ['admin', 'editor', 'author', 'member']));
    PHP);
T::same(['editor'], $policy, 'MFA-Zwang für die Rolle editor eingerichtet');

$origin = $base;

T::run('Audit 4.3.6 AUTH-01: Passwort-Anmeldung × Faktor (MFA-Zwang für editor)', static function () use ($base, $pdo): void {
    $cases = [
        // Konto => [Ziel nach dem Passwort, Status von /member/dashboard danach]
        'ed_none' => ['/member/dashboard', 303],
        'ed_totp' => ['/mfa-challenge', 302],
        'ed_pk' => ['/mfa-challenge', 302],
        'ed_both' => ['/mfa-challenge', 302],
        'ed_legacy' => ['/member/dashboard', 303],
        'mem_pk' => ['/mfa-challenge', 302],
    ];
    foreach ($cases as $name => [$target, $dashboardStatus]) {
        $pdo->exec('DELETE FROM cms_login_attempts');
        $jar = mfaE2eJar();
        $login = mfaE2eLogin($base, $jar, $name, MFA_E2E_PASSWORD);
        T::same([302, $target], [$login['status'], (string) parse_url($login['location'], PHP_URL_PATH)], "{$name}: Ziel nach dem Passwort");
        $dashboard = mfaE2eHttp($base, '/member/dashboard', $jar);
        T::same($dashboardStatus, $dashboard['status'], "{$name}: GET /member/dashboard danach");
        if ($dashboardStatus === 303) {
            // Kein (anerkannter) Faktor: Konto-Weiche führt zur Einrichtung.
            T::same('/mfa-setup', (string) parse_url($dashboard['location'], PHP_URL_PATH), "{$name}: Konto-Weiche → /mfa-setup");
        } else {
            T::check(!str_starts_with((string) parse_url($dashboard['location'], PHP_URL_PATH), '/member'), "{$name}: ohne zweiten Faktor keine Sitzung", $dashboard['location']);
            T::same(302, mfaE2eHttp($base, '/admin', $jar)['status'], "{$name}: /admin ohne zweiten Faktor nicht erreichbar");
        }
    }
});

T::run('Audit 4.3.6 AUTH-01: Abfrageseite bietet je Konto die passenden Faktoren an', static function () use ($base, $pdo, $keys): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $jar = mfaE2eJar();
    mfaE2eLogin($base, $jar, 'ed_pk', MFA_E2E_PASSWORD);
    $page = mfaE2eHttp($base, '/mfa-challenge', $jar);
    $options = mfaE2eChallengeOptions($page['body']);
    T::check(is_array($options), 'nur Passkey: Seite enthält die Passkey-Abfrage', mb_substr($page['body'], 0, 400));
    T::check(!str_contains($page['body'], 'name="totp_code"'), 'nur Passkey: kein Codefeld');
    T::same('required', $options['publicKey']['userVerification'] ?? null, 'User Verification ist Pflicht');
    $allowed = array_map(static fn (array $c): string => (string) ($c['id'] ?? ''), (array) ($options['publicKey']['allowCredentials'] ?? []));
    T::same([MfaE2eAuthenticator::b64url($keys['ed_pk']->credentialId)], $allowed, 'nur der Passkey dieses Kontos ist erlaubt');

    $jar = mfaE2eJar();
    mfaE2eLogin($base, $jar, 'ed_both', MFA_E2E_PASSWORD);
    $page = mfaE2eHttp($base, '/mfa-challenge', $jar);
    T::check(is_array(mfaE2eChallengeOptions($page['body'])) && str_contains($page['body'], 'name="totp_code"'), 'TOTP und Passkey: beide Wege angeboten');

    $jar = mfaE2eJar();
    mfaE2eLogin($base, $jar, 'ed_totp', MFA_E2E_PASSWORD);
    $page = mfaE2eHttp($base, '/mfa-challenge', $jar);
    T::check(mfaE2eChallengeOptions($page['body']) === null && str_contains($page['body'], 'name="totp_code"'), 'nur TOTP: Codefeld wie bisher, keine Passkey-Abfrage');
});

T::run('Audit 4.3.6 AUTH-01: Passkey-Assertion als zweiter Schritt', static function () use ($base, $pdo, $keys, $origin, $userIds): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $jar = mfaE2eJar();
    mfaE2eLogin($base, $jar, 'ed_pk', MFA_E2E_PASSWORD);

    // Ohne UV-Bit (nur Anwesenheit): abgelehnt.
    $page = mfaE2eChallengePage($base, $jar);
    $noUv = mfaE2eHttp($base, '/mfa-challenge', $jar, ['csrf_token' => $page['csrf']] + $keys['ed_pk']->assertion($page['challenge'], $origin, 0x01));
    T::same('/mfa-challenge', (string) parse_url($noUv['location'], PHP_URL_PATH), 'Assertion ohne User Verification: zurück zur Abfrage');
    T::same(302, mfaE2eHttp($base, '/member/dashboard', $jar)['status'], 'ohne UV keine Sitzung');

    // Passkey eines anderen Kontos (gültig signiert): abgelehnt.
    $page = mfaE2eChallengePage($base, $jar);
    $foreign = mfaE2eHttp($base, '/mfa-challenge', $jar, ['csrf_token' => $page['csrf']] + $keys['ed_both']->assertion($page['challenge'], $origin, 0x05));
    T::same('/mfa-challenge', (string) parse_url($foreign['location'], PHP_URL_PATH), 'Passkey eines anderen Kontos: abgelehnt');
    T::same(302, mfaE2eHttp($base, '/member/dashboard', $jar)['status'], 'fremder Passkey: keine Sitzung');

    // Bereits verbrauchte Challenge (die vom fremden Versuch): abgelehnt.
    $stale = mfaE2eHttp($base, '/mfa-challenge', $jar, ['csrf_token' => $page['csrf']] + $keys['ed_pk']->assertion($page['challenge'], $origin, 0x05));
    T::same('/mfa-challenge', (string) parse_url($stale['location'], PHP_URL_PATH), 'verbrauchte Challenge: abgelehnt');
    T::same(302, mfaE2eHttp($base, '/member/dashboard', $jar)['status'], 'verbrauchte Challenge: keine Sitzung');

    // Eigener Passkey mit UV: Anmeldung abgeschlossen, Ziel ist direkt die Startseite des Mitgliederbereichs.
    $page = mfaE2eChallengePage($base, $jar);
    $ok = mfaE2eHttp($base, '/mfa-challenge', $jar, ['csrf_token' => $page['csrf']] + $keys['ed_pk']->assertion($page['challenge'], $origin, 0x05, 7));
    T::same([302, '/member/dashboard'], [$ok['status'], (string) parse_url($ok['location'], PHP_URL_PATH)], 'eigener Passkey mit UV: angemeldet');
    T::same(200, mfaE2eHttp($base, '/member/dashboard', $jar)['status'], 'danach Mitgliederbereich erreichbar');
    T::same(7, (int) $pdo->query('SELECT sign_count FROM cms_passkey_credentials WHERE user_id = ' . (int) $userIds['ed_pk'])->fetchColumn(), 'Signaturzähler nachgeführt');
    $audit = $pdo->query("SELECT action FROM cms_audit_log WHERE entity_id = " . (int) $userIds['ed_pk'] . " AND action IN ('mfa_passkey_success', 'mfa_verification_failed') ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    T::same(['mfa_verification_failed', 'mfa_verification_failed', 'mfa_passkey_success'], $audit, 'Audit: zwei Fehlversuche (ohne UV, fremder Passkey), dann Erfolg');
    T::same(2, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'mfa_verify' AND username = 'user:" . (int) $userIds['ed_pk'] . "'")->fetchColumn(), 'Fehlversuche zählen im Kontolimit mfa_verify, der Erfolg nicht');

    // (b) Passkey des eigenen Kontos ohne bekannte User Verification (user_verified NULL), Assertion mit UV-Bit: abgelehnt.
    $legacy = new MfaE2eAuthenticator();
    $pdo->prepare("INSERT INTO cms_passkey_credentials (user_id, credential_id, public_key, sign_count, name, user_verified) VALUES (?, ?, ?, 0, 'Alt', NULL)")
        ->execute([$userIds['ed_pk'], base64_encode($legacy->credentialId), $legacy->publicKeyPem()]);
    $pdo->exec('DELETE FROM cms_login_attempts');
    $jar = mfaE2eJar();
    mfaE2eLogin($base, $jar, 'ed_pk', MFA_E2E_PASSWORD);
    $page = mfaE2eChallengePage($base, $jar);
    $unverified = mfaE2eHttp($base, '/mfa-challenge', $jar, ['csrf_token' => $page['csrf']] + $legacy->assertion($page['challenge'], $origin, 0x05, 1));
    T::same('/mfa-challenge', (string) parse_url($unverified['location'], PHP_URL_PATH), 'eigener Passkey mit user_verified NULL (UV-Bit gesetzt): zurück zur Abfrage');
    T::same(302, mfaE2eHttp($base, '/member/dashboard', $jar)['status'], 'Passkey ohne bekannte User Verification: keine Sitzung');
    $reason = $pdo->query("SELECT JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.reason')) FROM cms_audit_log WHERE entity_id = " . (int) $userIds['ed_pk'] . " AND action = 'mfa_verification_failed' ORDER BY id DESC LIMIT 1")->fetchColumn();
    T::same('not_user_verified', $reason, 'Audit: Grund not_user_verified');

    // (a) Challenge älter als 300 s (Zeitstempel in der Sitzungsdatei zurückgesetzt): korrekt signierte UV-Assertion abgelehnt.
    $page = mfaE2eChallengePage($base, $jar);
    $aged = mfaE2eSessionSet(mfaE2eSessionId($jar), 'mfa_passkey_challenge_at', '-301'); // Schlüssel Auth::SESSION_MFA_PASSKEY_CHALLENGE_AT
    T::same(true, $aged, 'Sitzungsdatei: Zeitpunkt der Challenge auf time() - 301 gesetzt', is_string($aged) ? mb_substr($aged, 0, 400) : '');
    $expired = mfaE2eHttp($base, '/mfa-challenge', $jar, ['csrf_token' => $page['csrf']] + $keys['ed_pk']->assertion($page['challenge'], $origin, 0x05, 20));
    T::same('/mfa-challenge', (string) parse_url($expired['location'], PHP_URL_PATH), 'abgelaufene Challenge: zurück zur Abfrage');
    T::check(str_contains(mfaE2eHttp($base, '/mfa-challenge', $jar)['body'], 'Die Passkey-Abfrage ist abgelaufen'), 'abgelaufene Challenge: Meldung „Die Passkey-Abfrage ist abgelaufen“');
    T::same(302, mfaE2eHttp($base, '/member/dashboard', $jar)['status'], 'abgelaufene Challenge: keine Sitzung');
    T::same(7, (int) $pdo->query('SELECT sign_count FROM cms_passkey_credentials WHERE user_id = ' . (int) $userIds['ed_pk'] . ' AND user_verified = 1')->fetchColumn(), 'abgelaufene Challenge: Signaturzähler unverändert');

    // (c) Fünf Fehlversuche in einer Anmeldung: ausstehende Anmeldung verworfen, auch ein korrekter Passkey hilft danach nicht.
    $pdo->exec('DELETE FROM cms_login_attempts');
    $jar = mfaE2eJar();
    mfaE2eLogin($base, $jar, 'ed_pk', MFA_E2E_PASSWORD);
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $page = mfaE2eChallengePage($base, $jar);
        T::check($page['challenge'] !== '', "Fehlversuch {$attempt}: Abfrage noch offen");
        mfaE2eHttp($base, '/mfa-challenge', $jar, ['csrf_token' => $page['csrf']] + $keys['ed_pk']->assertion($page['challenge'], $origin, 0x01, 30 + $attempt));
    }
    $after = mfaE2eHttp($base, '/mfa-challenge', $jar);
    T::same([302, '/cms-login'], [$after['status'], (string) parse_url($after['location'], PHP_URL_PATH)], 'nach fünf Fehlversuchen: GET /mfa-challenge → /cms-login');
    $fresh = mfaE2eChallengePage($base, $jar);
    $late = mfaE2eHttp($base, '/mfa-challenge', $jar, ['csrf_token' => $fresh['csrf'] !== '' ? $fresh['csrf'] : $page['csrf']] + $keys['ed_pk']->assertion($fresh['challenge'] !== '' ? $fresh['challenge'] : $page['challenge'], $origin, 0x05, 40));
    T::check(!str_starts_with((string) parse_url($late['location'], PHP_URL_PATH), '/member'), 'nach fünf Fehlversuchen: korrekter Passkey schließt die Anmeldung nicht ab', $late['location']);
    T::same(302, mfaE2eHttp($base, '/member/dashboard', $jar)['status'], 'nach fünf Fehlversuchen: keine Sitzung');
    T::same(5, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'mfa_verify' AND username = 'user:" . (int) $userIds['ed_pk'] . "'")->fetchColumn(), 'fünf Fehlversuche unter dem Kontolimit (10): die Sperre kam von der Anmeldungsgrenze');
});

T::run('Audit 4.3.6 AUTH-01: Entra-Anmeldung ohne amr-Nachweis × Faktor', static function () use ($mfaE2e, $userIds): void {
    $data = mfaE2eChild($mfaE2e['site'], str_replace('USER_IDS', var_export($userIds, true), <<<'PHP'
        ini_set('session.save_path', ABSPATH . 'private'); // Sitzungsdatei in der Wegwerf-Installation, nicht in /tmp
        ini_set('session.use_cookies', '0');
        session_start();
        $service = \CMS\Auth\SSO\EntraSsoService::getInstance();
        $finish = new \ReflectionMethod($service, 'finishLogin');
        $claims = ['tid' => '11111111-2222-3333-4444-555555555555', 'oid' => '0a0b0c0d-1111-2222-3333-444455556666', 'sub' => 'x', 'amr' => ['pwd']];
        $out = [];
        foreach (USER_IDS as $name => $id) {
            $_SESSION = [];
            $result = $finish->invoke($service, $claims, ['status' => 'login', 'user_id' => $id], ['redirect' => '/member'], ['mfa_from_amr' => true]);
            $out[$name] = ['type' => $result['type'], 'session_user' => (int) ($_SESSION['user_id'] ?? 0), 'pending' => (int) ($_SESSION['mfa_pending_user_id'] ?? 0), 'sso_pending' => (int) ($_SESSION[\CMS\Auth\SSO\EntraSsoService::SESSION_SSO_PENDING] ?? 0)];
        }
        // Mit MFA-Nachweis aus Entra: keine lokale Abfrage.
        $_SESSION = [];
        $proof = $finish->invoke($service, ['amr' => ['pwd', 'mfa']] + $claims, ['status' => 'login', 'user_id' => USER_IDS['ed_pk']], ['redirect' => '/member'], ['mfa_from_amr' => true]);
        $out['proof'] = ['type' => $proof['type'], 'session_user' => (int) ($_SESSION['user_id'] ?? 0)];
        echo json_encode($out);
        PHP));
    T::check(is_array($data), 'Kindprozess liefert ein Ergebnis', is_string($data) ? mb_substr($data, 0, 800) : '');
    if (!is_array($data)) {
        return;
    }
    foreach (['ed_totp', 'ed_pk', 'ed_both', 'mem_pk'] as $name) {
        T::same(['mfa', 0, $userIds[$name], $userIds[$name]], array_values($data[$name] ?? []), "{$name}: Entra ohne amr → lokale Abfrage, SSO-Herkunft gemerkt, noch keine Sitzung");
    }
    foreach (['ed_none', 'ed_legacy', 'mem'] as $name) {
        T::same(['login', $userIds[$name], 0, 0], array_values($data[$name] ?? []), "{$name}: ohne anerkannten Faktor direkt angemeldet (Zwang greift über die Konto-Weiche)");
    }
    T::same(['login', $userIds['ed_pk']], array_values($data['proof'] ?? []), 'mit MFA-Nachweis aus Entra: keine lokale Abfrage');
});

T::run('Audit 4.3.6 REFS-19: Anmeldung und angemeldete Aufrufe ohne Zwischen-Weiterleitung', static function () use ($base, $pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $jar = mfaE2eJar();
    $login = mfaE2eLogin($base, $jar, 'mem', MFA_E2E_PASSWORD);
    T::same([302, '/member/dashboard'], [$login['status'], (string) parse_url($login['location'], PHP_URL_PATH)], 'Mitglied: genau ein 302 auf die Startseite des Mitgliederbereichs');
    T::same(200, mfaE2eHttp($base, $login['location'], $jar)['status'], 'Ziel antwortet direkt mit 200');
    foreach (['/cms-login', '/cms-register', '/cms-password-forgot'] as $path) {
        $response = mfaE2eHttp($base, $path, $jar);
        T::same([302, '/member/dashboard'], [$response['status'], (string) parse_url($response['location'], PHP_URL_PATH)], "angemeldet GET {$path}: ein Sprung");
    }
    $form = mfaE2eHttp($base, '/cms-login?redirect=' . rawurlencode('/member/profile'), $jar);
    T::same('/member/profile', (string) parse_url($form['location'], PHP_URL_PATH), 'angemeldet mit ?redirect=/member/profile: Ziel bleibt');
    // Mitglied ruft den Adminbereich auf: ein Sprung direkt auf die Startseite des Mitgliederbereichs (nicht über /member).
    foreach (['/admin', '/admin/posts'] as $path) {
        $response = mfaE2eHttp($base, $path, $jar);
        T::same([302, '/member/dashboard'], [$response['status'], (string) parse_url($response['location'], PHP_URL_PATH)], "Mitglied GET {$path}: ein Sprung");
        T::same(200, mfaE2eHttp($base, $response['location'], $jar)['status'], "Mitglied GET {$path}: Ziel antwortet mit 200");
    }
    // Anmeldung mit ?redirect=/admin: /admin, dann direkt /member/dashboard (zwei statt drei Sprünge).
    $jar = mfaE2eJar();
    $form = mfaE2eHttp($base, '/cms-login?redirect=' . rawurlencode('/admin'), $jar);
    preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m);
    $login = mfaE2eHttp($base, '/cms-login', $jar, ['csrf_token' => html_entity_decode($m[1] ?? ''), 'username' => 'mem', 'password' => MFA_E2E_PASSWORD, 'redirect' => '/admin']);
    $hop = mfaE2eHttp($base, $login['location'], $jar);
    T::same([302, '/member/dashboard'], [$hop['status'], (string) parse_url($hop['location'], PHP_URL_PATH)], 'Mitglied, Anmeldung mit ?redirect=/admin: zweiter Sprung führt direkt zum Ziel', $login['location']);
    T::same(200, mfaE2eHttp($base, $hop['location'], $jar)['status'], 'Mitglied, Anmeldung mit ?redirect=/admin: Ziel antwortet mit 200');

    $jar = mfaE2eJar();
    $admin = mfaE2eLogin($base, $jar, 'admin', MFA_E2E_ADMIN_PASSWORD);
    T::same([302, '/admin'], [$admin['status'], (string) parse_url($admin['location'], PHP_URL_PATH)], 'Admin: direkt ins Dashboard');
    T::same('/admin', (string) parse_url(mfaE2eHttp($base, '/cms-login', $jar)['location'], PHP_URL_PATH), 'Admin angemeldet GET /cms-login: /admin');
});

T::run('Audit 4.3.6 AUTH-03: Passkey-Registrierung meldet Schreibfehler', static function () use ($base, $pdo, $origin, $userIds): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $jar = mfaE2eJar();
    mfaE2eLogin($base, $jar, 'mem', MFA_E2E_PASSWORD);
    $userId = $userIds['mem'];
    // Sicherheitsseite laden (stellt die Challenge aus), Antwort darauf erzeugen, absenden, Seite mit der Meldung lesen.
    $register = static function (?callable $answer = null) use ($base, $jar, $origin): string {
        $page = mfaE2eHttp($base, '/member/security', $jar)['body'];
        preg_match('/<form[^>]*data-passkey-form[^>]*>[\s\S]*?name="csrf_token" value="([^"]+)"/', $page, $token);
        preg_match('/data-passkey-options="([^"]+)"/', $page, $m);
        $options = json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true);
        $challenge = (string) ($options['publicKey']['challenge'] ?? '');
        [$clientData, $attestation] = $answer !== null ? $answer($challenge) : (new MfaE2eAuthenticator())->attestation($challenge, $origin);
        mfaE2eHttp($base, '/member/security', $jar, [
            'action' => 'passkey_register',
            'csrf_token' => html_entity_decode($token[1] ?? '', ENT_QUOTES),
            'current_password' => MFA_E2E_PASSWORD,
            'credential_name' => 'Testschlüssel',
            'client_data_json' => $clientData,
            'attestation_object' => $attestation,
        ]);

        return mfaE2eHttp($base, '/member/security', $jar)['body'];
    };

    $pdo->exec('DROP TRIGGER IF EXISTS mfa_e2e_passkey_fail');
    $pdo->exec("CREATE TRIGGER mfa_e2e_passkey_fail BEFORE INSERT ON cms_passkey_credentials FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulierter Schreibfehler'");
    try {
        $after = $register();
        T::same(0, (int) $pdo->query('SELECT COUNT(*) FROM cms_passkey_credentials WHERE user_id = ' . $userId)->fetchColumn(), 'Schreibfehler: keine Zeile gespeichert');
        T::check(!str_contains($after, 'Passkey erfolgreich registriert.'), 'Schreibfehler: keine Erfolgsmeldung');
        T::check(str_contains($after, 'Der Passkey konnte nicht gespeichert werden. Bitte erneut versuchen.'), 'Schreibfehler: feste Fehlermeldung');
        T::check(!str_contains($after, 'Simulierter Schreibfehler') && !str_contains($after, 'SQLSTATE'), 'kein Datenbanktext in der Antwort');
        $actions = $pdo->query('SELECT action FROM cms_audit_log WHERE entity_id = ' . $userId . " AND action LIKE 'passkey_regist%' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        T::same(['passkey_registration_failed'], $actions, 'Audit: Fehlschlag statt passkey_registered');
    } finally {
        $pdo->exec('DROP TRIGGER IF EXISTS mfa_e2e_passkey_fail');
    }

    // Ungültige Antwort: feste Meldung, kein Bibliothekstext.
    $after = $register(static fn (string $challenge): array => [
        MfaE2eAuthenticator::b64url((string) json_encode(['type' => 'webauthn.create', 'challenge' => $challenge, 'origin' => $origin], JSON_UNESCAPED_SLASHES)),
        MfaE2eAuthenticator::b64url('kaputt'),
    ]);
    T::check(str_contains($after, 'Der Passkey konnte nicht geprüft werden. Bitte erneut versuchen.') && !str_contains($after, 'WebAuthn-Fehler:'), 'ungültige Antwort: feste Meldung ohne Ausnahmetext');

    // Gegenprobe ohne Schreibfehler: gespeichert, mit User Verification.
    $after = $register();
    T::check(str_contains($after, 'Passkey erfolgreich registriert.'), 'ohne Schreibfehler: Erfolgsmeldung');
    T::same([1, 1], array_map('intval', (array) $pdo->query('SELECT COUNT(*), MAX(user_verified) FROM cms_passkey_credentials WHERE user_id = ' . $userId)->fetch(\PDO::FETCH_NUM)), 'ohne Schreibfehler: eine Zeile mit user_verified = 1');
});

T::run('Testhygiene: Cookie-Dateien liegen in der Wegwerf-Installation (Verifier 4.3.6, 01.3)', static function () use ($mfaE2e): void {
    $jar = mfaE2eJar();
    T::check(str_starts_with($jar, $mfaE2e['site'] . '/'), 'mfaE2eJar() legt die Datei unter der Testinstallation an (der Shutdown-Handler löscht sie mit)', $jar);
});

// ── Hilfen ───────────────────────────────────────────────────────────────────────────────────────────────────────────

/** Software-Authenticator: EC-P-256-Schlüssel, Assertions (`webauthn.get`) und Registrierungen (Attestation `none`). */
final class MfaE2eAuthenticator
{
    public string $credentialId;
    private \OpenSSLAsymmetricKey $key;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new \RuntimeException('EC-Schlüssel konnte nicht erzeugt werden.');
        }
        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    public static function b64url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public function publicKeyPem(): string
    {
        return (string) openssl_pkey_get_details($this->key)['key'];
    }

    /** @return array<string, string> Formularfelder der Abfrageseite */
    public function assertion(string $challenge, string $origin, int $flags, int $counter = 0): array
    {
        $clientData = (string) json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
        $authData = hash('sha256', (string) parse_url($origin, PHP_URL_HOST), true) . chr($flags) . pack('N', $counter);
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return [
            'mfa_method' => 'passkey',
            'client_data_json' => self::b64url($clientData),
            'authenticator_data' => self::b64url($authData),
            'signature' => self::b64url((string) $signature),
            'credential_id' => self::b64url($this->credentialId),
        ];
    }

    /** @return array{0: string, 1: string} clientDataJSON und attestationObject (Base64url) */
    public function attestation(string $challenge, string $origin): array
    {
        $clientData = (string) json_encode(['type' => 'webauthn.create', 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
        $ec = openssl_pkey_get_details($this->key)['ec'];
        $x = str_pad((string) $ec['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad((string) $ec['y'], 32, "\0", STR_PAD_LEFT);
        // COSE-Schlüssel {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}
        $cose = "\xA5\x01\x02\x03\x26\x20\x01\x21" . self::cborBytes($x) . "\x22" . self::cborBytes($y);
        $authData = hash('sha256', (string) parse_url($origin, PHP_URL_HOST), true) . chr(0x45) . pack('N', 0)
            . str_repeat("\0", 16) . pack('n', strlen($this->credentialId)) . $this->credentialId . $cose;
        $attestation = "\xA3" . self::cborText('fmt') . self::cborText('none') . self::cborText('attStmt') . "\xA0"
            . self::cborText('authData') . self::cborBytes($authData);

        return [self::b64url($clientData), self::b64url($attestation)];
    }

    private static function cborText(string $value): string
    {
        return chr(0x60 + strlen($value)) . $value;
    }

    private static function cborBytes(string $value): string
    {
        $length = strlen($value);

        return match (true) {
            $length < 24 => chr(0x40 + $length),
            $length < 256 => "\x58" . chr($length),
            default => "\x59" . pack('n', $length),
        } . $value;
    }
}

function mfaE2eAdminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function mfaE2eSitePdo(string $dbName): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/** Testinstallation wie in `ldap-login`: Code als symbolische Verknüpfung, eigene Verzeichnisse für Laufzeitdaten. */
function mfaE2eBuildSite(string $siteDir): void
{
    $source = dirname(__DIR__, 2) . '/CMS';
    mfaE2eRemoveTree($siteDir);
    mkdir($siteDir, 0755, true);
    foreach (scandir($source) ?: [] as $entry) {
        if (in_array($entry, ['.', '..', 'cache', 'logs', 'uploads', 'config', 'backups', 'private', 'index.php', 'config.php', 'install.lock'], true)) {
            continue;
        }
        symlink($source . '/' . $entry, $siteDir . '/' . $entry);
    }
    copy($source . '/index.php', $siteDir . '/index.php');
    copy($source . '/config.php', $siteDir . '/config.php');
    foreach (['cache', 'logs', 'uploads', 'config', 'backups', 'private'] as $dir) {
        mkdir($siteDir . '/' . $dir, 0755, true);
    }
    $minPhp = preg_match("/MIN_PHP = '([0-9.]+)'/", (string) file_get_contents($source . '/core/Version.php'), $m) === 1 ? $m[1] : '8.4.1';
    if (version_compare(PHP_VERSION, $minPhp, '<')) {
        $signature = PHP_VERSION . '|' . $minPhp;
        foreach (['mailer', 'mime', 'translation', 'yaml', 'clock', 'egulias-email-validator'] as $package) {
            $manifest = $siteDir . '/assets/' . $package . '/composer.json';
            $signature .= '|' . (is_file($manifest) ? (string) filemtime($manifest) : '-');
        }
        file_put_contents($siteDir . '/cache/platform_ok_' . hash('crc32b', $signature) . '.flag', '');
    }
}

/**
 * PHP-Quelltext in einem Kindprozess mit der Konfiguration der Testinstallation ausführen; liefert die JSON-Ausgabe dekodiert,
 * sonst die Rohausgabe.
 */
function mfaE2eChild(string $siteDir, string $body): mixed
{
    $file = tempnam(sys_get_temp_dir(), 'cms-mfa-e2e-');
    $minPhp = version_compare(PHP_VERSION, '8.4.1', '<') ? "define('CMS_MIN_PHP_VERSION', PHP_VERSION);\n" : '';
    file_put_contents($file, "<?php\ndeclare(strict_types=1);\ndefine('ABSPATH', " . var_export($siteDir . '/', true) . ");\n" . $minPhp
        . "require ABSPATH . 'config.php';\nrequire ABSPATH . 'core/autoload.php';\n" . $body . "\n");
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');
    @unlink($file);
    $data = json_decode($output, true);

    return is_array($data) ? $data : $output;
}

function mfaE2eFreePort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    return (int) substr($name, strrpos($name, ':') + 1);
}

/** @return resource */
function mfaE2eStartServer(string $siteDir, int $port)
{
    $env = array_merge(getenv(), ['CMS_MFA_TEST_SITE' => $siteDir, 'PHP_CLI_SERVER_WORKERS' => '2']);
    $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $siteDir, __DIR__ . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $siteDir . '/logs/server.log', 'a'], 2 => ['file', $siteDir . '/logs/server.log', 'a']], $pipes, $siteDir, $env);
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(50000);
    }

    return $process;
}

/** Sitzungs-ID aus der Cookie-Datei von curl (Netscape-Format, HttpOnly-Zeilen mit Präfix `#HttpOnly_`). */
function mfaE2eSessionId(string $jar): string
{
    foreach (file($jar, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $fields = explode("\t", $line);
        if (count($fields) === 7 && $fields[5] === 'PHPSESSID') {
            return $fields[6];
        }
    }

    return '';
}

/**
 * Wert in der Sitzungsdatei des Testservers setzen (gleicher `session.save_path`, der Server läuft im selben System).
 * `$relativeSeconds` wie '-301': time() plus diesen Wert. Liefert true oder die Ausgabe des Kindprozesses.
 */
function mfaE2eSessionSet(string $sessionId, string $key, string $relativeSeconds): bool|string
{
    if ($sessionId === '') {
        return 'keine Sitzungs-ID in der Cookie-Datei';
    }
    $result = mfaE2eChild($GLOBALS['mfaE2e']['site'], strtr(<<<'PHP'
        ini_set('session.use_cookies', '0');
        ini_set('session.use_strict_mode', '0');
        session_id(SESSION_ID);
        session_start();
        $known = array_key_exists(KEY, $_SESSION);
        $_SESSION[KEY] = time() + OFFSET;
        session_write_close();
        echo json_encode(['known' => $known]);
        PHP, ['SESSION_ID' => var_export($sessionId, true), 'KEY' => var_export($key, true), 'OFFSET' => (string) (int) $relativeSeconds]));

    return is_array($result) && ($result['known'] ?? false) === true ? true : (is_string($result) ? $result : 'Schlüssel ' . $key . ' fehlte in der Sitzung');
}

/** Cookie-Datei in der Wegwerf-Installation: wird mit ihr gelöscht (Shutdown-Handler), nichts bleibt in /tmp liegen. */
function mfaE2eJar(): string
{
    return (string) tempnam($GLOBALS['mfaE2e']['site'] . '/private', 'jar');
}

/**
 * @param array<string, string> $post
 * @return array{status: int, location: string, body: string}
 */
function mfaE2eHttp(string $base, string $path, string $jar, array $post = []): array
{
    $url = str_starts_with($path, 'http') ? $path : $base . $path;
    $ch = curl_init($url);
    $port = (int) parse_url($base, PHP_URL_PORT);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) mfa-enforcement'],
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_COOKIEJAR => $jar,
        // SITE_URL ist http://localhost:<port> (RP-ID localhost erlaubt http); der Server lauscht auf 127.0.0.1.
        CURLOPT_RESOLVE => ['localhost:' . $port . ':127.0.0.1'],
    ]);
    if ($post !== []) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $location = (string) (curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '');
    curl_close($ch);

    return ['status' => $status, 'location' => $location, 'body' => $body];
}

/** @return array{status: int, location: string, body: string} */
function mfaE2eLogin(string $base, string $jar, string $user, string $password): array
{
    $form = mfaE2eHttp($base, '/cms-login', $jar);
    preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m);

    return mfaE2eHttp($base, '/cms-login', $jar, ['csrf_token' => html_entity_decode($m[1] ?? ''), 'username' => $user, 'password' => $password]);
}

/** WebAuthn-Optionen der Passkey-Abfrage auf `/mfa-challenge` (Attribut `data-options`), sonst null. */
function mfaE2eChallengeOptions(string $body): ?array
{
    if (preg_match('/id="cms-mfa-passkey-form"[^>]*data-options="([^"]+)"/', $body, $m) !== 1) {
        return null;
    }
    $options = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);

    return is_array($options) ? $options : null;
}

/**
 * Abfrageseite laden (stellt eine neue Passkey-Challenge aus): CSRF-Token und Challenge (Base64url).
 *
 * @return array{csrf: string, challenge: string}
 */
function mfaE2eChallengePage(string $base, string $jar): array
{
    $page = mfaE2eHttp($base, '/mfa-challenge', $jar)['body'];
    preg_match('/name="csrf_token" value="([^"]+)"/', $page, $m);
    $options = mfaE2eChallengeOptions($page);

    return ['csrf' => html_entity_decode($m[1] ?? '', ENT_QUOTES), 'challenge' => (string) ($options['publicKey']['challenge'] ?? '')];
}

function mfaE2eRemoveTree(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        @unlink($dir);

        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) && !is_link($path) ? mfaE2eRemoveTree($path) : @unlink($path);
    }
    @rmdir($dir);
}
