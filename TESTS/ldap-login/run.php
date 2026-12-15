<?php
/**
 * Anmeldung mit Firmenkonto (LDAP) am öffentlichen Login `/cms-login` (4.3.0, W4.5).
 *
 * Legt eine frische Testinstallation an (Installer wie `install.php`, Schritt 5) und startet sie mehrfach über den eingebauten
 * PHP-Server (`router.php`), jeweils mit anderen LDAP-Konstanten:
 *  - mit einem echten OpenLDAP (`CMS_TEST_LDAP_HOST`, in CI ein Dienst-Container `osixia/openldap`): Formular, Knopf je nach
 *    Einstellung, Anmeldung, Anlegen des lokalen Kontos, falsche Zugangsdaten, gemeinsame Anmeldesperre mit dem Passwort-Login,
 *    deaktiviertes Konto, Konflikt mit einem Admin-Konto, Zwei-Faktor-Prüfung, Filter-Sonderzeichen, Audit;
 *  - ohne LDAP: Formular erscheint nicht, Anmeldung wird abgewiesen;
 *  - mit einem Server, der die Verbindung annimmt und nie antwortet: Abbruch nach `LDAP_TIMEOUT`, zählt nicht für die Sperre;
 *  - mit einem geschlossenen Port: sofortige Meldung, zählt nicht für die Sperre.
 *
 *   CMS_TEST_DB_HOST=127.0.0.1 CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… \
 *   CMS_TEST_LDAP_HOST=127.0.0.1 CMS_TEST_LDAP_PORT=3389 php TESTS/ldap-login/run.php [-v]
 *
 * Ohne Datenbank oder ohne PHP-Erweiterung `ldap` überspringt sich die Suite (Hinweis, Exit 0). Ohne `CMS_TEST_LDAP_HOST`
 * laufen nur die Teile ohne Verzeichnisserver. Weitere Variablen (Standard für `osixia/openldap` mit LDAP_DOMAIN=example.test):
 * `CMS_TEST_LDAP_BASE_DN` (dc=example,dc=test), `CMS_TEST_LDAP_ADMIN_DN` (cn=admin,dc=example,dc=test),
 * `CMS_TEST_LDAP_ADMIN_PASS` (ldapadmin).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';

T::$verbose = in_array('-v', $argv ?? [], true);

const LDAP_TEST_ADMIN_PASSWORD = 'Admin-Ldap-2026!x';
const LDAP_TEST_PASSWORDS = [
    'alice' => 'Alice-Verzeichnis-1',
    'bob' => 'Bob-Verzeichnis-2',
    'carol' => 'Carol-Verzeichnis-3',
    'dave' => 'Dave-Verzeichnis-4',
    'erin' => 'Erin-Verzeichnis-5',
    'frank' => 'Frank-Verzeichnis-6',
    'gina' => 'Gina-Verzeichnis-7',
];

if (($argv[1] ?? '') === '--install') {
    installSite((string) $argv[2], (string) $argv[3]);
    exit(0);
}

$skip = null;
if ((string) getenv('CMS_TEST_DB_HOST') === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl')) {
    $skip = 'übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)';
} elseif (!extension_loaded('ldap')) {
    $skip = 'übersprungen: PHP-Erweiterung ldap fehlt';
}
if ($skip !== null) {
    echo '  ' . $skip . PHP_EOL;
    T::info($skip);
    T::finish();
}

$ldapHost = (string) getenv('CMS_TEST_LDAP_HOST');
$ldapPort = (int) (getenv('CMS_TEST_LDAP_PORT') ?: 389);
$baseDn = (string) (getenv('CMS_TEST_LDAP_BASE_DN') ?: 'dc=example,dc=test');
$adminDn = (string) (getenv('CMS_TEST_LDAP_ADMIN_DN') ?: 'cn=admin,' . $baseDn);
$adminPass = (string) (getenv('CMS_TEST_LDAP_ADMIN_PASS') ?: 'ldapadmin');

$dbName = TestDatabasePrefix::resolve('ldapl_') . getmypid();
$siteDir = sys_get_temp_dir() . '/cms-ldap-login-' . getmypid();
$processes = [];
register_shutdown_function(static function () use (&$processes, $dbName, $siteDir): void {
    foreach ($processes as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    try {
        adminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (\Throwable) {
    }
    removeTree($siteDir);
});

buildSite($siteDir);
adminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
adminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --install ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($dbName), $code);
if ($code !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)');
    T::finish();
}
$pdo = sitePdo($dbName);

// Ein Server, der Verbindungen annimmt und nie antwortet (Zeitlimit), und ein geschlossener Port (sofortiger Fehler).
$silent = proc_open([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false); fwrite(STDOUT, substr($n, strrpos($n, ":") + 1) . "\n"); fflush(STDOUT); $c = []; while (true) { $x = @stream_socket_accept($s, 60); if ($x) { $c[] = $x; } }'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $silentPipes);
$processes[] = $silent;
$silentPort = (int) trim((string) fgets($silentPipes[1]));
$closedPort = freePort();

$ldapEnv = static fn (string $host, int $port, int $timeout = 5): array => [
    'CMS_LDAP_TEST_HOST' => $host,
    'CMS_LDAP_TEST_PORT' => (string) $port,
    'CMS_LDAP_TEST_BASE_DN' => $baseDn,
    'CMS_LDAP_TEST_BIND_DN' => $adminDn,
    'CMS_LDAP_TEST_BIND_PASS' => $adminPass,
    'CMS_LDAP_TEST_TIMEOUT' => (string) $timeout,
];

[$processes[], $noLdap] = startServer($siteDir, []);
[$processes[], $silentBase] = startServer($siteDir, $ldapEnv('127.0.0.1', $silentPort, 2));
[$processes[], $closedBase] = startServer($siteDir, $ldapEnv('127.0.0.1', $closedPort, 2));

$resetLimits = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
};

// ── Ohne Verzeichnisserver ──────────────────────────────────────────────────────────────────────────────────────

T::run('Ohne LDAP: kein Formular, kein Knopf, Anmeldung abgewiesen', static function () use ($noLdap, $pdo): void {
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('ldap_login_visible', '1') ON DUPLICATE KEY UPDATE option_value = '1'");
    $jar = jar();
    $page = http($noLdap, '/cms-login?method=ldap', $jar);
    T::same(200, $page['status'], 'Loginseite mit ?method=ldap antwortet');
    T::check(!str_contains($page['body'], 'data-login-method="ldap"'), 'ohne LDAP: normales Formular statt Firmenkonto');
    T::check(str_contains($page['body'], 'name="password"'), 'ohne LDAP: Passwortformular vorhanden');
    T::check(!str_contains(http($noLdap, '/cms-login', $jar)['body'], 'data-login-method-link="ldap"'), 'ohne LDAP: kein Knopf, auch mit eingeschalteter Einstellung');

    $result = ldapPost($noLdap, $jar, 'alice', 'egal');
    T::same(302, $result['status'], 'POST action=ldap_login leitet weiter');
    T::check(str_contains($result['location'], 'method=ldap') && str_contains($result['location'], 'login_error=invalid'), 'zurück auf die LDAP-Variante mit Fehlercode: ' . $result['location']);
    T::check(str_contains(http($noLdap, $result['location'], $jar)['body'], 'Die Anmeldung mit Firmenkonto ist nicht eingerichtet.'), 'Meldung „nicht eingerichtet“');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts")->fetchColumn(), 'ohne LDAP kein Eintrag in der Anmeldesperre');
    $pdo->exec("UPDATE cms_settings SET option_value = '0' WHERE option_name = 'ldap_login_visible'");
});

T::run('Server antwortet nicht: Abbruch nach LDAP_TIMEOUT, zählt nicht für die Sperre', static function () use ($silentBase, $pdo, $resetLimits): void {
    $resetLimits();
    $jar = jar();
    $result = ldapPost($silentBase, $jar, 'alice', 'irgendwas');
    T::info(sprintf('Anfrage gegen stummen Server: %.2f s (LDAP_TIMEOUT 2)', $result['seconds']));
    T::same(302, $result['status'], 'Antwort statt hängender Anfrage');
    T::check($result['seconds'] >= 1.5, sprintf('Zeitlimit abgewartet (%.2f s ≥ 1,5 s)', $result['seconds']));
    T::check($result['seconds'] < 8.0, sprintf('nach dem Zeitlimit abgebrochen (%.2f s < 8 s)', $result['seconds']));
    T::check(str_contains(http($silentBase, $result['location'], $jar)['body'], 'gerade nicht erreichbar'), 'Meldung „nicht erreichbar“');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts")->fetchColumn(), 'kein Eintrag in der Anmeldesperre (IP und Konto)');
    $audit = $pdo->query("SELECT severity, metadata FROM cms_audit_log WHERE action = 'ldap_login_failed' ORDER BY id DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
    T::check(is_array($audit) && str_contains((string) $audit['metadata'], '"reason":"unavailable"') && $audit['severity'] === 'error', 'Audit ldap_login_failed mit Grund unavailable, Schwere error');
});

T::run('Geschlossener Port: sofortige Meldung, zehn Versuche sperren niemanden aus', static function () use ($closedBase, $pdo, $resetLimits): void {
    $resetLimits();
    $jar = jar();
    $longest = 0.0;
    for ($i = 0; $i < 10; $i++) {
        $result = ldapPost($closedBase, $jar, 'alice', 'irgendwas-' . $i);
        $longest = max($longest, $result['seconds']);
    }
    T::check($longest < 4.0, sprintf('jede Anfrage schnell beantwortet (längste %.2f s)', $longest));
    T::check(str_contains(http($closedBase, $result['location'], $jar)['body'], 'gerade nicht erreichbar'), 'auch der zehnte Versuch meldet „nicht erreichbar“, nicht „zu viele Versuche“');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts")->fetchColumn(), 'kein Eintrag in der Anmeldesperre');

    $local = localPost($closedBase, jar(), 'admin', LDAP_TEST_ADMIN_PASSWORD);
    T::same('/admin', parse_url($local['location'], PHP_URL_PATH), 'Passwort-Login danach weiter möglich (Weiterleitung ' . $local['location'] . ')');
});

// ── Mit OpenLDAP ────────────────────────────────────────────────────────────────────────────────────────────────

if ($ldapHost === '') {
    $why = 'Teile mit Verzeichnisserver übersprungen: CMS_TEST_LDAP_HOST nicht gesetzt';
    echo '  ' . $why . PHP_EOL;
    T::info($why);
    T::finish();
}

$seeded = seedDirectory($ldapHost, $ldapPort, $baseDn, $adminDn, $adminPass);
T::check($seeded === true, 'Verzeichnis gefüllt: ' . (is_string($seeded) ? $seeded : 'ou=people mit fünf Personen'));
if ($seeded !== true) {
    T::finish();
}
[$processes[], $ldap] = startServer($siteDir, $ldapEnv($ldapHost, $ldapPort));

T::run('Formular unter ?method=ldap, Knopf nur mit Einstellung', static function () use ($ldap, $pdo): void {
    $jar = jar();
    $plain = http($ldap, '/cms-login', $jar)['body'];
    T::check(!str_contains($plain, 'data-login-method-link="ldap"'), 'Einstellung aus (Standard): kein Knopf im Login');
    T::check(!str_contains($plain, 'data-login-method="ldap"'), 'Einstellung aus: normales Formular');

    $form = http($ldap, '/cms-login?method=ldap&redirect=' . rawurlencode('/member/profile'), $jar)['body'];
    T::check(str_contains($form, 'data-login-method="ldap"'), 'Einstellung aus: Formular unter ?method=ldap trotzdem erreichbar');
    T::check(str_contains($form, 'name="action" value="ldap_login"'), 'Formular sendet action=ldap_login');
    T::check(str_contains($form, 'name="redirect" value="/member/profile"'), 'Weiterleitungsziel wird mitgegeben');
    T::check(preg_match('#href="(/cms-login\?redirect=%2Fmember%2Fprofile)"#', $form) === 1, 'Link zurück zum Login dieser Website mit Weiterleitungsziel');
    T::check(!str_contains($form, 'id="cms-passkey-form"'), 'keine Passkey-Anmeldung in der LDAP-Variante');

    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('ldap_login_visible', '1') ON DUPLICATE KEY UPDATE option_value = '1'");
    $visible = http($ldap, '/cms-login?redirect=' . rawurlencode('/member/profile'), $jar)['body'];
    T::check(preg_match('#<a [^>]*href="(/cms-login\?method=ldap&amp;redirect=%2Fmember%2Fprofile)"[^>]*data-login-method-link="ldap"[^>]*>Mit Firmenkonto anmelden</a>#', $visible) === 1, 'Einstellung an: Knopf „Mit Firmenkonto anmelden“ mit Ziel ?method=ldap und Weiterleitung');
    $pdo->exec("UPDATE cms_settings SET option_value = '0' WHERE option_name = 'ldap_login_visible'");
});

T::run('Erfolgreiche Anmeldung legt das lokale Konto an und startet die Sitzung', static function () use ($ldap, $pdo, $resetLimits): void {
    $resetLimits();
    $jar = jar();
    $result = ldapPost($ldap, $jar, 'alice', LDAP_TEST_PASSWORDS['alice'], '/member/profile');
    T::same(302, $result['status'], 'Weiterleitung nach der Anmeldung');
    T::same('/member/profile', parse_url($result['location'], PHP_URL_PATH), 'Weiterleitung auf das mitgegebene Ziel');
    $user = $pdo->query("SELECT id, username, email, role, status, display_name FROM cms_users WHERE email = 'alice@example.test'")->fetch(\PDO::FETCH_ASSOC);
    T::check(is_array($user) && $user['username'] === 'alice' && $user['role'] === 'member' && $user['status'] === 'active', 'lokales Konto alice (member, aktiv) angelegt');
    T::same('Alice Beispiel', (string) ($user['display_name'] ?? ''), 'Anzeigename aus cn');
    $dn = $pdo->query("SELECT meta_value FROM cms_user_meta WHERE meta_key = 'ldap_dn' AND user_id = " . (int) ($user['id'] ?? 0))->fetchColumn();
    T::same('uid=alice,ou=people,dc=example,dc=test', strtolower((string) $dn), 'DN am Konto gespeichert');
    $member = http($ldap, '/member/dashboard', $jar);
    T::same(200, $member['status'], 'Mitgliederbereich mit der Sitzung erreichbar' . ($member['location'] !== '' ? ' (weiter nach ' . $member['location'] . ')' : ''));
    T::check(str_contains($member['body'], 'Alice Beispiel'), 'Mitgliederbereich zeigt die angemeldete Person');
    T::check((int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'ldap_login_success' AND entity_id = " . (int) $user['id'])->fetchColumn() === 1, 'Audit ldap_login_success');

    // Zweite Anmeldung: dasselbe Konto (über den DN), kein zweites.
    $again = ldapPost($ldap, jar(), 'alice@example.test', LDAP_TEST_PASSWORDS['alice']);
    T::same('/member', parse_url($again['location'], PHP_URL_PATH), 'Anmeldung mit der E-Mail-Adresse funktioniert ebenfalls');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE email = 'alice@example.test'")->fetchColumn(), 'kein zweites Konto');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts")->fetchColumn(), 'erfolgreiche Anmeldungen hinterlassen keinen Sperreintrag');
});

T::run('Falsches Passwort, unbekannter Name, leeres Passwort, Filter-Sonderzeichen', static function () use ($ldap, $pdo, $resetLimits): void {
    $resetLimits();
    $aliceId = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'alice'")->fetchColumn();
    $jar = jar();
    $wrong = ldapPost($ldap, $jar, 'alice', 'falsch');
    T::check(str_contains($wrong['location'], 'method=ldap') && str_contains($wrong['location'], 'login_error=invalid'), 'falsches Passwort: zurück zur LDAP-Variante');
    $page = http($ldap, $wrong['location'], $jar)['body'];
    T::check(str_contains($page, 'Ungültige Anmeldedaten.'), 'Meldung „Ungültige Anmeldedaten.“ wie beim Passwort-Login');
    T::check(str_contains($page, 'value="alice"'), 'Benutzername bleibt im Formular');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'login'")->fetchColumn(), 'falsches Passwort zählt im IP-Limit');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'login_account' AND username = 'uid:" . $aliceId . "'")->fetchColumn(), 'und für das Konto (gleicher Schlüssel uid:ID wie beim Passwort-Login)');
    $audit = $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'ldap_login_failed' ORDER BY id DESC LIMIT 1")->fetchColumn();
    T::check(str_contains((string) $audit, '"reason":"credentials"'), 'Audit ldap_login_failed mit Grund credentials');

    $unknown = ldapPost($ldap, $jar, 'niemand', 'falsch');
    T::check(str_contains(http($ldap, $unknown['location'], $jar)['body'], 'Ungültige Anmeldedaten.'), 'unbekannter Name: dieselbe Meldung');
    T::same(2, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'login'")->fetchColumn(), 'unbekannter Name zählt ebenfalls');

    $empty = ldapPost($ldap, $jar, 'alice', '');
    T::check(str_contains(http($ldap, $empty['location'], $jar)['body'], 'Ungültige Anmeldedaten.'), 'leeres Passwort: abgewiesen (kein anonymer Bind)');
    T::same(2, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'login'")->fetchColumn(), 'leeres Passwort zählt nicht als Fehlversuch (wie beim Passwort-Login)');

    $star = ldapPost($ldap, $jar, '*', LDAP_TEST_PASSWORDS['alice']);
    T::check(str_contains($star['location'], 'login_error=invalid'), 'Name „*“ mit dem Passwort von alice: abgewiesen (Filter escaped)');
    $or = ldapPost($ldap, $jar, 'x)(uid=alice', LDAP_TEST_PASSWORDS['alice']);
    T::check(str_contains($or['location'], 'login_error=invalid'), 'Name mit Klammern: abgewiesen (Filter escaped)');
    T::check(http($ldap, '/member/dashboard', $jar)['status'] !== 200, 'keine Sitzung nach den abgewiesenen Versuchen');

    $ok = ldapPost($ldap, jar(), 'alice', LDAP_TEST_PASSWORDS['alice']);
    T::same('/member', parse_url($ok['location'], PHP_URL_PATH), 'danach richtige Zugangsdaten: angemeldet');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'login_account' AND username = 'uid:" . $aliceId . "'")->fetchColumn(), 'erfolgreiche Anmeldung löscht die Fehlversuche des Kontos (wie beim Passwort-Login)');
});

T::run('Gemeinsame Anmeldesperre: Passwort- und LDAP-Fehlversuche zählen zusammen', static function () use ($ldap, $pdo, $resetLimits): void {
    // Grenze des Passwort-Logins allein messen, dann gemischt: gleiche Zahl erlaubter Fehlversuche.
    $resetLimits();
    $jar = jar();
    $localOnly = 0;
    for ($i = 0; $i < 20; $i++) {
        $r = localPost($ldap, $jar, 'fremd-' . $i, 'falsch');
        if (str_contains(http($ldap, $r['location'], $jar)['body'], 'Zu viele Login-Versuche')) {
            break;
        }
        $localOnly++;
    }
    T::info('Passwort-Login allein: ' . $localOnly . ' Fehlversuche bis zur Sperre');
    T::check($localOnly >= 1 && $localOnly < 20, 'Passwort-Login sperrt nach ' . $localOnly . ' Fehlversuchen');

    $resetLimits();
    $jar = jar();
    $mixed = 0;
    $blockedLdap = false;
    for ($i = 0; $i < 20; $i++) {
        $r = $i % 2 === 0 ? localPost($ldap, $jar, 'fremd-' . $i, 'falsch') : ldapPost($ldap, $jar, 'fremd-' . $i, 'falsch');
        if (str_contains(http($ldap, $r['location'], $jar)['body'], 'Zu viele Login-Versuche')) {
            break;
        }
        $mixed++;
    }
    T::same($localOnly, $mixed, 'gemischt gleich viele Fehlversuche bis zur Sperre (kein doppeltes Kontingent)');

    $correct = ldapPost($ldap, $jar, 'alice', LDAP_TEST_PASSWORDS['alice']);
    T::check(str_contains(http($ldap, $correct['location'], $jar)['body'], 'Zu viele Login-Versuche'), 'gesperrt: auch richtige LDAP-Zugangsdaten werden nicht geprüft');
    $blocked = $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'login_blocked' ORDER BY id DESC LIMIT 1")->fetchColumn();
    T::check(str_contains((string) $blocked, '"method":"ldap"'), 'Audit login_blocked mit method ldap');
    $resetLimits();
});

T::run('Deaktiviertes Konto, Admin-Adresse im Verzeichnis, Zwei-Faktor-Prüfung', static function () use ($ldap, $pdo, $resetLimits): void {
    $resetLimits();
    // bob: einmal anmelden (Konto entsteht), dann lokal deaktivieren.
    $first = ldapPost($ldap, jar(), 'bob', LDAP_TEST_PASSWORDS['bob']);
    T::same('/member', parse_url($first['location'], PHP_URL_PATH), 'bob: erste Anmeldung');
    $pdo->exec("UPDATE cms_users SET status = 'inactive' WHERE username = 'bob'");
    $jar = jar();
    $inactive = ldapPost($ldap, $jar, 'bob', LDAP_TEST_PASSWORDS['bob']);
    T::check(str_contains(http($ldap, $inactive['location'], $jar)['body'], 'Ihr Konto ist deaktiviert.'), 'deaktiviertes lokales Konto: abgewiesen trotz gültigem Verzeichnispasswort');
    T::check(http($ldap, '/member/dashboard', $jar)['status'] !== 200, 'deaktiviert: keine Sitzung');

    // carol: E-Mail-Adresse des lokalen Admins → keine Übernahme des Admin-Kontos.
    $adminBefore = $pdo->query("SELECT id, display_name FROM cms_users WHERE username = 'admin'")->fetch(\PDO::FETCH_ASSOC);
    $jar = jar();
    $carol = ldapPost($ldap, $jar, 'carol', LDAP_TEST_PASSWORDS['carol']);
    T::check(str_contains(http($ldap, $carol['location'], $jar)['body'], 'keinem Benutzerkonto dieser Website zugeordnet'), 'Verzeichniseintrag mit Admin-Adresse: Meldung „nicht zugeordnet“');
    $adminAfter = $pdo->query("SELECT id, display_name FROM cms_users WHERE username = 'admin'")->fetch(\PDO::FETCH_ASSOC);
    T::same($adminBefore, $adminAfter, 'Admin-Konto unverändert');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE meta_key = 'ldap_dn' AND user_id = " . (int) $adminBefore['id'])->fetchColumn(), 'Admin-Konto nicht mit dem Verzeichnis verknüpft');
    $audit = $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'ldap_login_failed' ORDER BY id DESC LIMIT 1")->fetchColumn();
    T::check(str_contains((string) $audit, '"reason":"sync"'), 'Audit ldap_login_failed mit Grund sync');

    // dave: Zwei-Faktor-Prüfung aktiv → Weiterleitung zur MFA-Abfrage, noch keine Sitzung.
    ldapPost($ldap, jar(), 'dave', LDAP_TEST_PASSWORDS['dave']);
    $daveId = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'dave'")->fetchColumn();
    $pdo->prepare("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (?, 'mfa_enabled', '1') ON DUPLICATE KEY UPDATE meta_value = '1'")->execute([$daveId]);
    $jar = jar();
    $mfa = ldapPost($ldap, $jar, 'dave', LDAP_TEST_PASSWORDS['dave']);
    T::same('/mfa-challenge', parse_url($mfa['location'], PHP_URL_PATH), 'aktive Zwei-Faktor-Prüfung: Weiterleitung zur Abfrage');
    T::check(http($ldap, '/member/dashboard', $jar)['status'] !== 200, 'vor dem zweiten Faktor keine Sitzung');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts")->fetchColumn(), 'keiner dieser Fälle zählt als Fehlversuch');
});

T::run('Audit 4.3 REST-01: Erstanmeldung übernimmt nur bestätigte lokale Konten', static function () use ($ldap, $pdo, $resetLimits): void {
    $resetLimits();
    $hash = password_hash('Lokal-Passwort-2026!', PASSWORD_BCRYPT);
    $insert = $pdo->prepare("INSERT INTO cms_users (username, email, display_name, password, role, status, created_at, updated_at) VALUES (?, ?, ?, ?, 'member', 'active', NOW(), NOW())");
    // frank: Ein Dritter hat sich vorab mit der Firmenadresse registriert (Adresse unbestätigt, eigenes Passwort).
    $insert->execute(['vorab-frank', 'frank@example.test', 'Vorab', $hash]);
    $frankId = (int) $pdo->lastInsertId();
    $jar = jar();
    $frank = ldapPost($ldap, $jar, 'frank', LDAP_TEST_PASSWORDS['frank']);
    T::check(str_contains(http($ldap, $frank['location'], $jar)['body'], 'keinem Benutzerkonto dieser Website zugeordnet'), 'unbestätigtes Konto mit gleicher Adresse: keine Übernahme, Meldung „nicht zugeordnet“');
    T::check(http($ldap, '/member/dashboard', $jar)['status'] !== 200, 'keine Sitzung');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE meta_key = 'ldap_dn' AND user_id = " . $frankId)->fetchColumn(), 'kein ldap_dn am vorab registrierten Konto');
    T::same(['Vorab', $hash], array_values($pdo->query("SELECT display_name, password FROM cms_users WHERE id = " . $frankId)->fetch(\PDO::FETCH_ASSOC)), 'vorab registriertes Konto unverändert');

    // gina: lokales Konto mit bestätigter Adresse → Übernahme; das lokale Passwort gilt danach nicht mehr.
    $insert->execute(['gina-lokal', 'gina@example.test', 'Gina lokal', $hash]);
    $ginaId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (?, 'email_verified_at', '2026-12-01 10:00:00')")->execute([$ginaId]);
    $localJar = jar();
    T::same('/member', parse_url(localPost($ldap, $localJar, 'gina-lokal', 'Lokal-Passwort-2026!')['location'], PHP_URL_PATH), 'gina: lokale Anmeldung vor der Zuordnung');
    T::same(200, http($ldap, '/member/dashboard', $localJar)['status'], 'lokale Sitzung aktiv');
    $gina = ldapPost($ldap, jar(), 'gina', LDAP_TEST_PASSWORDS['gina']);
    T::same('/member', parse_url($gina['location'], PHP_URL_PATH), 'bestätigtes Konto: LDAP-Anmeldung übernimmt es');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE meta_key = 'ldap_dn' AND user_id = " . $ginaId)->fetchColumn(), 'ldap_dn am bestätigten Konto');
    T::check((string) $pdo->query("SELECT password FROM cms_users WHERE id = " . $ginaId)->fetchColumn() !== $hash, 'lokales Passwort ersetzt');
    T::check(http($ldap, '/member/dashboard', $localJar)['status'] !== 200, 'bestehende lokale Sitzung beendet');
    $old = localPost($ldap, jar(), 'gina-lokal', 'Lokal-Passwort-2026!');
    T::check(str_contains($old['location'], 'login_error'), 'altes lokales Passwort abgewiesen');
    $resetLimits();
});

T::run('Admin: Einstellung „Im öffentlichen Login anzeigen“ speichern', static function () use ($ldap, $pdo, $resetLimits): void {
    $resetLimits();
    $jar = jar();
    $login = localPost($ldap, $jar, 'admin', LDAP_TEST_ADMIN_PASSWORD);
    T::same('/admin', parse_url($login['location'], PHP_URL_PATH), 'Admin angemeldet');
    $page = http($ldap, '/admin/user-settings', $jar);
    T::same(200, $page['status'], 'Seite Benutzer → Einstellungen');
    T::check(preg_match('/<input class="form-check-input" type="checkbox" name="ldap_login_visible" value="1"\s*>/', $page['body']) === 1, 'Schalter vorhanden, aus');
    T::check(preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m) === 1, 'CSRF-Token der Seite');
    $fields = ['csrf_token' => $m[1] ?? '', 'action' => 'save', 'ldap_login_visible' => '1', 'registration_enabled' => '1', 'member_registration_enabled' => '1', 'member_default_role' => 'member'];
    $saved = http($ldap, '/admin/user-settings', $jar, $fields);
    T::check(in_array($saved['status'], [200, 302, 303], true), 'Speichern angenommen (HTTP ' . $saved['status'] . ')');
    T::same('1', (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'ldap_login_visible'")->fetchColumn(), 'Einstellung gespeichert');
    T::check(str_contains(http($ldap, '/cms-login', jar())['body'], 'data-login-method-link="ldap"'), 'Knopf erscheint im öffentlichen Login');
    T::check(preg_match('/name="ldap_login_visible" value="1"\s+checked/', http($ldap, '/admin/user-settings', $jar)['body']) === 1, 'Schalter zeigt den gespeicherten Stand');

    $page = http($ldap, '/admin/user-settings', $jar);
    preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m);
    http($ldap, '/admin/user-settings', $jar, ['csrf_token' => $m[1] ?? '', 'action' => 'save', 'registration_enabled' => '1', 'member_registration_enabled' => '1', 'member_default_role' => 'member']);
    T::same('0', (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'ldap_login_visible'")->fetchColumn(), 'ausgeschaltet gespeichert');
    T::check(!str_contains(http($ldap, '/cms-login', jar())['body'], 'data-login-method-link="ldap"'), 'Knopf wieder weg');
});

T::finish();

// ── Hilfsfunktionen ─────────────────────────────────────────────────────────────────────────────────────────────

/** Verzeichnis füllen: ou=people und fünf Personen (vorher entfernt, damit wiederholte Läufe gleich starten). */
function seedDirectory(string $host, int $port, string $baseDn, string $adminDn, string $adminPass): bool|string
{
    $conn = ldap_connect('ldap://' . $host . ':' . $port);
    if ($conn === false) {
        return 'ldap_connect fehlgeschlagen';
    }
    ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, 5);
    $bound = false;
    for ($i = 0; $i < 30 && !$bound; $i++) {
        $bound = @ldap_bind($conn, $adminDn, $adminPass);
        if (!$bound) {
            sleep(1);
        }
    }
    if (!$bound) {
        return 'Admin-Bind fehlgeschlagen: ' . ldap_error($conn);
    }
    $people = 'ou=people,' . $baseDn;
    if (@ldap_read($conn, $people, '(objectClass=*)') === false) {
        if (!@ldap_add($conn, $people, ['objectClass' => ['organizationalUnit'], 'ou' => 'people'])) {
            return 'ou=people: ' . ldap_error($conn);
        }
    }
    $persons = [
        'alice' => ['Alice Beispiel', 'alice@example.test'],
        'bob' => ['Bob Beispiel', 'bob@example.test'],
        'carol' => ['Carol Beispiel', 'admin@example.test'],
        'dave' => ['Dave Beispiel', 'dave@example.test'],
        'erin' => ['Erin Beispiel', 'erin@example.test'],
        'frank' => ['Frank Beispiel', 'frank@example.test'],
        'gina' => ['Gina Beispiel', 'gina@example.test'],
    ];
    foreach ($persons as $uid => [$cn, $mail]) {
        $dn = 'uid=' . $uid . ',' . $people;
        @ldap_delete($conn, $dn);
        $ok = @ldap_add($conn, $dn, [
            'objectClass' => ['inetOrgPerson'],
            'uid' => $uid,
            'cn' => $cn,
            'sn' => 'Beispiel',
            'mail' => $mail,
            'userPassword' => LDAP_TEST_PASSWORDS[$uid],
        ]);
        if (!$ok) {
            return $dn . ': ' . ldap_error($conn);
        }
    }
    ldap_unbind($conn);

    return true;
}

function adminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function sitePdo(string $dbName): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/** Testinstallation wie in `core-performance`: Code als symbolische Verknüpfung, eigene Verzeichnisse für Laufzeitdaten. */
function buildSite(string $siteDir): void
{
    $source = dirname(__DIR__, 2) . '/CMS';
    removeTree($siteDir);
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

/** Installer wie `install.php` (Schritt 5), in einem eigenen Prozess (`--install`), weil er Konstanten setzt. */
function installSite(string $siteDir, string $dbName): void
{
    define('ABSPATH', $siteDir . '/');
    define('CMS_INSTALLER_RUNNING', true);
    require $siteDir . '/install/InstallerService.php';
    $installer = new \CMS\Install\InstallerService($siteDir);
    $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
    $site = ['site_name' => 'LDAP-Test', 'site_url' => 'http://127.0.0.1', 'admin_email' => 'admin@example.test'];
    $modules = $installer->getDefaultInstallableCoreModuleStates();
    $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
    $pdo = sitePdo($dbName);
    $installer->createDatabaseTables($pdo, 'cms_');
    $ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', LDAP_TEST_ADMIN_PASSWORD, 'cms_') === true;
    $ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $modules, 'classic');
    $installer->initializeLandingPageData($pdo, 'cms_');
    $installer->clearSchemaManagerFlagFile();
    $installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
    exit($ok ? 0 : 1);
}

function freePort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    return (int) substr($name, strrpos($name, ':') + 1);
}

/**
 * @param array<string, string> $ldapEnv
 * @return array{0: resource, 1: string} Prozess und Basis-URL
 */
function startServer(string $siteDir, array $ldapEnv): array
{
    $port = freePort();
    $env = getenv();
    foreach (array_keys($env) as $name) {
        if (str_starts_with((string) $name, 'CMS_LDAP_TEST_')) {
            unset($env[$name]);
        }
    }
    $env = array_merge($env, ['CMS_LDAP_TEST_SITE' => $siteDir, 'PHP_CLI_SERVER_WORKERS' => '2'], $ldapEnv);
    $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $siteDir, __DIR__ . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $siteDir . '/logs/server.log', 'a'], 2 => ['file', $siteDir . '/logs/server.log', 'a']], $pipes, $siteDir, $env);
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(50000);
    }

    return [$process, 'http://127.0.0.1:' . $port];
}

function jar(): string
{
    return (string) tempnam(sys_get_temp_dir(), 'cms-ldap-jar');
}

/**
 * @param array<string, string> $post
 * @return array{status: int, location: string, body: string, seconds: float}
 */
function http(string $base, string $path, string $jar, array $post = []): array
{
    $ch = curl_init(str_starts_with($path, 'http') ? $path : $base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) ldap-login'],
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_COOKIEJAR => $jar,
    ]);
    if ($post !== []) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    }
    $started = microtime(true);
    $body = (string) curl_exec($ch);
    $seconds = microtime(true) - $started;
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $location = (string) (curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '');
    curl_close($ch);

    return ['status' => $status, 'location' => $location, 'body' => $body, 'seconds' => $seconds];
}

/** @return array{status: int, location: string, body: string, seconds: float} */
function ldapPost(string $base, string $jar, string $user, string $password, ?string $redirect = null): array
{
    $form = http($base, '/cms-login?method=ldap', $jar);
    preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m);
    $fields = ['csrf_token' => $m[1] ?? '', 'action' => 'ldap_login', 'username' => $user, 'password' => $password];
    if ($redirect !== null) {
        $fields['redirect'] = $redirect;
    }

    return http($base, '/cms-login', $jar, $fields);
}

/** @return array{status: int, location: string, body: string, seconds: float} */
function localPost(string $base, string $jar, string $user, string $password): array
{
    $form = http($base, '/cms-login', $jar);
    preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m);

    return http($base, '/cms-login', $jar, ['csrf_token' => $m[1] ?? '', 'username' => $user, 'password' => $password]);
}

function removeTree(string $dir): void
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
        is_dir($path) && !is_link($path) ? removeTree($path) : @unlink($path);
    }
    @rmdir($dir);
}
