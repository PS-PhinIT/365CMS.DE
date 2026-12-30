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
 * Ohne Datenbank überspringt sich die Suite (Hinweis, Exit 0). Ohne PHP-Erweiterung `ldap` läuft nur die Kontoanlage direkt
 * über `LdapAuthProvider` (Audit 4.3 REST-03 und REST-03b, ohne Verzeichnisserver). Ohne `CMS_TEST_LDAP_HOST` laufen nur die Teile ohne
 * Verzeichnisserver. Weitere Variablen (Standard für `osixia/openldap` mit LDAP_DOMAIN=example.test):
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
    'hans' => 'Hans-Verzeichnis-8',
    'lang' => 'Lang-Verzeichnis-9',
    'ines' => 'Ines-Verzeichnis-11',
    'jule' => 'Jule-Verzeichnis-12',
    'lena' => 'Lena-Verzeichnis-10',
];

if (($argv[1] ?? '') === '--install') {
    installSite((string) $argv[2], (string) $argv[3]);
    exit(0);
}

$skip = null;
if ((string) getenv('CMS_TEST_DB_HOST') === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl')) {
    $skip = 'übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)';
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

// ── Ohne Verzeichnisserver und ohne PHP-Erweiterung ldap: Kontoanlage direkt ────────────────────────────────────

T::run('Audit 4.3 REST-03: Kontoanlage mit vergebenem Namen, zu langer Adresse, Anlegefehler, Erstsynchronisierung', static function () use ($siteDir, $pdo): void {
    // Ein lokal registriertes Konto trägt zufällig denselben Namen wie der Verzeichniseintrag, aber eine andere Adresse.
    $hash = password_hash('Lokal-Jdoe-2026!', PASSWORD_BCRYPT);
    $pdo->prepare("INSERT INTO cms_users (username, email, display_name, password, role, status, created_at, updated_at) VALUES ('jdoe', 'jdoe.privat@example.org', 'Jemand lokal', ?, 'member', 'active', NOW(), NOW())")->execute([$hash]);
    $localId = (int) $pdo->lastInsertId();
    $data = providerChild($siteDir, <<<'PHP'
        $provider = \CMS\Auth\LDAP\LdapAuthProvider::instance();
        $entry = static fn (string $uid, string $mail, string $cn, string $ou = 'people'): array => ['dn' => 'uid=' . $uid . ',ou=' . $ou . ',dc=example,dc=test', 'uid' => ['count' => 1, 0 => $uid], 'mail' => ['count' => 1, 0 => $mail], 'cn' => ['count' => 1, 0 => $cn], 'count' => 3];
        $out = ['strict' => str_contains((string) \CMS\Database::instance()->get_var('SELECT @@SESSION.sql_mode'), 'STRICT')];
        $run = static function (callable $call): array {
            try {
                return ['ok' => $call()];
            } catch (\Throwable $e) {
                return ['exception' => get_class($e) . ': ' . $e->getMessage()];
            }
        };
        $jdoe = $entry('jdoe', 'jdoe@example.test', 'John Doe');
        $out['same_name'] = $run(static fn () => $provider->syncLocalUserDetailed($jdoe));
        $out['same_name_again'] = $run(static fn () => $provider->syncLocalUserDetailed($jdoe));
        $out['long_mail'] = $run(static fn () => $provider->syncLocalUserDetailed($entry('lang', str_repeat('l', 95) . '@example.test', 'Lang Beispiel')));
        $out['long_cn'] = $run(static fn () => $provider->syncLocalUserDetailed($entry('kurt', 'kurt@example.test', str_repeat('K', 150))));
        // Erstsynchronisierung: ein Eintrag scheitert im Abgleich (zu langer Anzeigename für ein verknüpftes Konto), der nächste
        // wird trotzdem angelegt.
        $out['directory'] = $run(static fn () => (new \ReflectionMethod($provider, 'syncDirectoryEntries'))->invoke($provider, [$entry('jdoe', 'jdoe@example.test', str_repeat('J', 150)), $entry('maria', 'maria@example.test', 'Maria Beispiel')]));
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        PHP);
    T::check(is_array($data), 'Kindprozess liefert ein Ergebnis', T::export($data));
    if (!is_array($data)) {
        return;
    }

    $created = $data['same_name']['ok'] ?? null;
    T::same('created', $created['action'] ?? ($data['same_name']['exception'] ?? null), 'lokales Konto mit gleichem Namen: neues Konto statt Datenbankfehler');
    $user = $pdo->query("SELECT id, username FROM cms_users WHERE email = 'jdoe@example.test'")->fetch(\PDO::FETCH_ASSOC);
    T::check(is_array($user) && preg_match('/^jdoe-[0-9a-f]{4}$/', (string) $user['username']) === 1, 'neues Konto mit freiem Namen jdoe-xxxx', T::export($user));
    T::same(['jdoe', 'jdoe.privat@example.org', 'Jemand lokal', $hash], array_values($pdo->query("SELECT username, email, display_name, password FROM cms_users WHERE id = " . $localId)->fetch(\PDO::FETCH_ASSOC)), 'lokales Konto jdoe unverändert');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE meta_key = 'ldap_dn' AND user_id = " . $localId)->fetchColumn(), 'lokales Konto jdoe nicht mit dem Verzeichnis verknüpft');
    T::same(['updated', (int) ($user['id'] ?? 0)], [$data['same_name_again']['ok']['action'] ?? null, (int) ($data['same_name_again']['ok']['user_id'] ?? 0)], 'zweiter Abgleich: dasselbe Konto über den DN, kein drittes');

    T::same(['error', 'Die E-Mail-Adresse des LDAP-Eintrags ist zu lang für ein lokales Konto.'], [$data['long_mail']['ok']['action'] ?? ($data['long_mail']['exception'] ?? null), $data['long_mail']['ok']['message'] ?? null], 'E-Mail-Adresse über 100 Zeichen: Fehler statt Datenbankfehler oder gekürzter Adresse');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE email LIKE 'lll%'")->fetchColumn(), 'kein Konto mit (gekürzter) langer Adresse');

    if (($data['strict'] ?? false) === true) {
        T::same(['error', 'Lokaler Benutzer konnte nicht angelegt werden.'], [$data['long_cn']['ok']['action'] ?? ($data['long_cn']['exception'] ?? null), $data['long_cn']['ok']['message'] ?? null], 'Anlegen scheitert in der Datenbank (Anzeigename zu lang): Fehler statt Ausnahme');
        T::same(['created' => 1, 'updated' => 0, 'skipped' => 0, 'errors' => 1], $data['directory']['ok'] ?? ($data['directory']['exception'] ?? null), 'Erstsynchronisierung: fehlerhafter Eintrag zählt als Fehler, der Lauf geht weiter');
        T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE email = 'maria@example.test'")->fetchColumn(), 'Eintrag nach dem Fehler angelegt');
    } else {
        T::info('Datenbank ohne Strict-Modus: Anlegefehler über zu langen Anzeigenamen nicht nachstellbar');
    }
    $pdo->exec("DELETE FROM cms_users WHERE email IN ('jdoe@example.test', 'maria@example.test', 'kurt@example.test') OR id = " . $localId);
    $pdo->exec('DELETE FROM cms_user_meta WHERE user_id NOT IN (SELECT id FROM cms_users)');
});

T::run('Audit 4.3 REST-03b: Zuordnung über objectGUID/entryUUID (ohne Verzeichnisserver)', static function () use ($siteDir, $pdo): void {
    $u1 = '6F2C1A40-1111-4C9B-9E1A-0000000000A1';
    $u2 = '6f2c1a40-2222-4c9b-9e1a-0000000000a2';
    // Konto aus früheren Versionen: DN ohne Kennung.
    $pdo->exec("INSERT INTO cms_users (username, email, display_name, password, role, status, created_at, updated_at) VALUES ('altbestand', 'altbestand@example.test', 'Altbestand', 'x', 'member', 'active', NOW(), NOW())");
    $legacyId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (?, 'ldap_dn', 'uid=altbestand,ou=people,dc=example,dc=test')")->execute([$legacyId]);
    // Konto nur mit Kennung (kein ldap_dn) und bestätigter Adresse: gilt als verknüpft, keine Übernahme über die Adresse.
    $pdo->exec("INSERT INTO cms_users (username, email, display_name, password, role, status, created_at, updated_at) VALUES ('nurkennung', 'nurkennung@example.test', 'Nur Kennung', 'y', 'member', 'active', NOW(), NOW())");
    $guidOnlyId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (?, 'ldap_guid', 'entryuuid:u4'), (?, 'email_verified_at', '2026-12-01 10:00:00')")->execute([$guidOnlyId, $guidOnlyId]);

    $helper = <<<'PHP'
        $provider = \CMS\Auth\LDAP\LdapAuthProvider::instance();
        $entry = static function (string $uid, string $mail, string $ou, ?string $uuid = null, string $cn = ''): array {
            $e = ['dn' => 'uid=' . $uid . ',ou=' . $ou . ',dc=example,dc=test', 'uid' => ['count' => 1, 0 => $uid], 'mail' => ['count' => 1, 0 => $mail], 'cn' => ['count' => 1, 0 => $cn !== '' ? $cn : ucfirst($uid) . ' Beispiel']];
            if ($uuid !== null) {
                $e['entryuuid'] = ['count' => 1, 0 => $uuid];
            }
            return $e;
        };
        $sync = static fn (array $e): array => $provider->syncLocalUserDetailed($e);
        PHP;
    $data = providerChild($siteDir, $helper . str_replace(['U1', 'U2'], [var_export($u1, true), var_export($u2, true)], <<<'PHP'
        $out = ['attributes' => \CMS\Auth\LDAP\LdapAuthProvider::uidAttributes()];
        $out['create'] = $sync($entry('ida', 'ida@example.test', 'people', U1));
        $out['moved'] = $sync($entry('ida', 'ida@example.test', 'vertrieb', U1));
        $out['dn_after_move'] = \CMS\Database::instance()->get_var("SELECT meta_value FROM cms_user_meta WHERE meta_key = 'ldap_dn' AND user_id = ?", [(int) ($out['moved']['user_id'] ?? 0)]);
        $out['moved_new_mail'] = $sync($entry('ida', 'ida.neu@example.test', 'vertrieb2', U1));
        $out['dn_reused'] = $sync($entry('ida', 'nachfolge@example.test', 'vertrieb2', U2, 'Nachfolge Beispiel'));
        $out['dn_without_id'] = $sync($entry('ida', 'nachfolge@example.test', 'vertrieb2'));
        $out['legacy'] = $sync($entry('altbestand', 'altbestand@example.test', 'people', 'u3'));
        $out['guid_only_mail'] = $sync($entry('nurkennung', 'nurkennung@example.test', 'people', 'u5'));
        $out['objectguid'] = \CMS\Auth\LDAP\LdapAuthProvider::directoryId(['objectguid' => ['count' => 1, 0 => hex2bin('d0b40d279d24a7469cc5eb695d9af9ac')], 'entryuuid' => ['count' => 1, 0 => U1]]);
        $out['no_id'] = \CMS\Auth\LDAP\LdapAuthProvider::directoryId(['dn' => 'x']);
        echo json_encode($out);
        PHP));
    T::check(is_array($data), 'Kindprozess liefert ein Ergebnis', T::export($data));
    if (!is_array($data)) {
        return;
    }
    $meta = static fn (int $userId, string $key): mixed => $pdo->query("SELECT meta_value FROM cms_user_meta WHERE meta_key = " . $pdo->quote($key) . " AND user_id = " . $userId)->fetchColumn();
    $idaId = (int) ($data['create']['user_id'] ?? 0);
    T::same(['objectguid', 'entryuuid'], $data['attributes'] ?? null, 'Standard (auto): objectGUID, sonst entryUUID');
    T::same(['created', 'entryuuid:' . strtolower($u1)], [$data['create']['action'] ?? null, $meta($idaId, 'ldap_guid')], 'erste Anmeldung: Konto angelegt, Kennung kleingeschrieben gespeichert');
    $idaHash = (string) $pdo->query("SELECT password FROM cms_users WHERE id = " . $idaId)->fetchColumn();
    T::same(['updated', $idaId, 'uid=ida,ou=vertrieb,dc=example,dc=test'], [$data['moved']['action'] ?? null, (int) ($data['moved']['user_id'] ?? 0), $data['dn_after_move'] ?? null], 'Eintrag verschoben (neuer DN, gleiche Kennung): dasselbe Konto, DN nachgeführt');
    T::same(['updated', $idaId], [$data['moved_new_mail']['action'] ?? null, (int) ($data['moved_new_mail']['user_id'] ?? 0)], 'verschoben und neue Adresse: dasselbe Konto, kein zweites');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE email = 'ida.neu@example.test'")->fetchColumn(), 'kein Konto mit der neuen Adresse');

    $nextId = (int) ($data['dn_reused']['user_id'] ?? 0);
    T::check(($data['dn_reused']['action'] ?? null) === 'created' && $nextId > 0 && $nextId !== $idaId, 'DN von einem neuen Verzeichnisobjekt wiederverwendet: neues Konto statt Übernahme', T::export($data['dn_reused'] ?? null));
    T::same(['Ida Beispiel', $idaHash, 'entryuuid:' . strtolower($u1), false], [(string) $pdo->query("SELECT display_name FROM cms_users WHERE id = " . $idaId)->fetchColumn(), (string) $pdo->query("SELECT password FROM cms_users WHERE id = " . $idaId)->fetchColumn(), $meta($idaId, 'ldap_guid'), $meta($idaId, 'ldap_dn')], 'altes Konto: Name, Passwort und Kennung unverändert, DN freigegeben');
    T::same([$nextId], array_map('intval', $pdo->query("SELECT user_id FROM cms_user_meta WHERE meta_key = 'ldap_dn' AND meta_value = 'uid=ida,ou=vertrieb2,dc=example,dc=test'")->fetchAll(\PDO::FETCH_COLUMN)), 'der DN gehört nur noch dem neuen Konto');
    T::same(['updated', $nextId], [$data['dn_without_id']['action'] ?? null, (int) ($data['dn_without_id']['user_id'] ?? 0)], 'Eintrag ohne Kennung unter diesem DN: neues Konto, nicht das alte');

    T::same(['updated', $legacyId, 'entryuuid:u3'], [$data['legacy']['action'] ?? null, (int) ($data['legacy']['user_id'] ?? 0), $meta($legacyId, 'ldap_guid')], 'Altbestand ohne Kennung: über den DN zugeordnet, Kennung nachgetragen');
    T::same(['skipped', 'entryuuid:u4', false], [$data['guid_only_mail']['action'] ?? null, $meta($guidOnlyId, 'ldap_guid'), $meta($guidOnlyId, 'ldap_dn')], 'Konto nur mit Kennung: über die Adresse nicht übernommen, unverändert');
    T::same('y', (string) $pdo->query("SELECT password FROM cms_users WHERE id = " . $guidOnlyId)->fetchColumn(), 'Passwort des Kontos nur mit Kennung unverändert');
    T::same(['objectguid:270db4d0-249d-46a7-9cc5-eb695d9af9ac', ''], [$data['objectguid'] ?? null, $data['no_id'] ?? null], 'objectGUID (binär) vor entryUUID, in der Schreibweise des AD; ohne Attribut leer');

    // Zuordnung über die Kennung aus: Verhalten von 4.3.2, keine Kennung wird gespeichert.
    $none = providerChild($siteDir, $helper . <<<'PHP'
        $out = ['attributes' => \CMS\Auth\LDAP\LdapAuthProvider::uidAttributes()];
        $out['reused_dn'] = $sync($entry('ida', 'nachfolge@example.test', 'vertrieb2', 'u2'));
        $out['create'] = $sync($entry('otto', 'otto@example.test', 'people', 'u6'));
        $out['moved'] = $sync($entry('otto', 'otto@example.test', 'vertrieb', 'u6'));
        echo json_encode($out);
        PHP, "define('LDAP_UID_ATTRIBUTE', 'none');");
    T::check(is_array($none), 'Kindprozess mit LDAP_UID_ATTRIBUTE none', T::export($none));
    if (is_array($none)) {
        T::same([], $none['attributes'] ?? null, 'none: keine Kennungsattribute');
        T::same(['updated', $nextId], [$none['reused_dn']['action'] ?? null, (int) ($none['reused_dn']['user_id'] ?? 0)], 'none: wiederverwendeter DN führt auf das neue Konto, nicht auf das alte');
        T::same(['created', 'skipped'], [$none['create']['action'] ?? null, $none['moved']['action'] ?? null], 'none: verschobener Eintrag wie in 4.3.2 nicht zugeordnet');
        T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE meta_key = 'ldap_guid' AND user_id = " . (int) ($none['create']['user_id'] ?? 0))->fetchColumn(), 'none: keine Kennung gespeichert');
    }
    foreach (["'nsUniqueId'" => ['nsuniqueid'], "'x y'" => ['objectguid', 'entryuuid'], 'false' => []] as $value => $expected) {
        T::same($expected, providerChild($siteDir, 'echo json_encode(\CMS\Auth\LDAP\LdapAuthProvider::uidAttributes());', "define('LDAP_UID_ATTRIBUTE', {$value});"), 'LDAP_UID_ATTRIBUTE ' . $value);
    }

    $pdo->exec("DELETE FROM cms_users WHERE email IN ('ida@example.test', 'ida.neu@example.test', 'nachfolge@example.test', 'otto@example.test') OR id IN (" . $legacyId . ', ' . $guidOnlyId . ')');
    $pdo->exec('DELETE FROM cms_user_meta WHERE user_id NOT IN (SELECT id FROM cms_users)');
});

T::run('Audit 4.3 REST-05: Sperre je Verzeichniskonto in der Datenbank (Wächter und Auswertung, ohne Verzeichnisserver)', static function () use ($siteDir, $pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $data = providerChild($siteDir, <<<'PHP'
        $auth = (new \ReflectionClass(\CMS\Auth::class))->newInstanceWithoutConstructor();
        $guardMethod = new \ReflectionMethod($auth, 'ldapAccountLockGuard');
        $settle = new \ReflectionMethod($auth, 'settleLdapAccountLock');
        $db = \CMS\Database::instance();
        $dn = 'uid=erin,ou=people,dc=example,dc=test';
        $dnKey = \CMS\Auth::ldapLockKey('dn', $dn);
        $rows = static fn (string $key): int => (int) $db->get_var("SELECT COUNT(*) FROM {$db->getPrefix()}login_attempts WHERE action = 'ldap_account' AND username = ?", [$key]);
        // Ein Versuch: Wächter mit DN (leer = unbekannter Name), danach Auswertung mit dem Grund des Binds.
        $attempt = static function (string $seenDn, string $lastFailure) use ($auth, $guardMethod, $settle): array {
            $lockKey = null;
            $args = ['192.0.2.10', 'Erin', 3, 1800, &$lockKey];
            $guard = $guardMethod->invokeArgs($auth, $args);
            $allowed = $guard($seenDn);
            if ($allowed) {
                $settle->invoke($auth, $lockKey, '192.0.2.10', $lastFailure);
            }
            return ['allowed' => $allowed, 'key' => $lockKey];
        };
        $out = [];
        foreach ([1, 2, 3] as $i) {
            $out['fail' . $i] = $attempt($dn, 'credentials');
        }
        $out['rows_after_three'] = $rows($dnKey);
        $out['fourth'] = $attempt(strtoupper($dn), '');
        $out['rows_after_fourth'] = $rows($dnKey);
        $out['unknown_unavailable'] = $attempt('', 'unavailable');
        $out['rows_name_after_unavailable'] = $rows(\CMS\Auth::ldapLockKey('name', 'erin'));
        $ids = $db->get_col("SELECT id FROM {$db->getPrefix()}login_attempts WHERE action = 'ldap_account' AND username = ? ORDER BY id", [$dnKey]);
        foreach ([50, 25, 0] as $i => $minutes) {
            $db->execute("UPDATE {$db->getPrefix()}login_attempts SET attempted_at = NOW() - INTERVAL {$minutes} MINUTE WHERE id = ?", [(int) ($ids[$i] ?? 0)]);
        }
        $out['chain'] = $attempt($dn, '');
        $db->execute("UPDATE {$db->getPrefix()}login_attempts SET attempted_at = attempted_at - INTERVAL 31 MINUTE WHERE action = 'ldap_account'");
        $out['after_window'] = $attempt($dn, '');
        $out['rows_after_success'] = $rows($dnKey);
        echo json_encode($out);
        PHP);
    T::check(is_array($data), 'Kindprozess liefert ein Ergebnis', T::export($data));
    if (!is_array($data)) {
        return;
    }
    T::same([true, true, true, 3], [$data['fail1']['allowed'] ?? null, $data['fail2']['allowed'] ?? null, $data['fail3']['allowed'] ?? null, $data['rows_after_three'] ?? null], 'drei Fehlversuche: Bind erlaubt, jeder bleibt als Eintrag stehen');
    T::same([false, null, 3], [$data['fourth']['allowed'] ?? null, (array_key_exists('key', $data['fourth'] ?? []) ? $data['fourth']['key'] : 'fehlt'), $data['rows_after_fourth'] ?? null], 'vierter Versuch (DN in anderer Schreibweise): gesperrt, eigener Eintrag zurückgenommen');
    T::same([true, 0], [$data['unknown_unavailable']['allowed'] ?? null, $data['rows_name_after_unavailable'] ?? null], 'unbekannter Name: eigener Zähler; „nicht erreichbar“ nimmt den Eintrag zurück');
    T::same(false, $data['chain']['allowed'] ?? null, 'Kette mit Abständen von 25 Minuten: weiter gesperrt');
    T::same([true, 0], [$data['after_window']['allowed'] ?? null, $data['rows_after_success'] ?? null], '31 Minuten nach dem letzten Fehlversuch frei; gelungener Bind löscht die Kette');
    $pdo->exec('DELETE FROM cms_login_attempts');
});

T::run('4.4.3: Kontoverzögerung trifft kein gleichnamiges lokales Konto und verrät keins', static function () use ($siteDir, $pdo): void {
    $pdo->exec("INSERT INTO cms_users (username, email, display_name, password, role, status, created_at, updated_at) VALUES ('nora', 'nora@example.org', 'Nora lokal', 'x', 'member', 'active', NOW(), NOW())");
    $id = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'nora'")->fetchColumn();
    $data = providerChild($siteDir, <<<'PHP'
        $_SESSION = [];
        $auth = CMS\Auth::instance();
        $delay = new ReflectionMethod($auth, 'delayRepeatedAccountFailures');
        $key = new ReflectionMethod($auth, 'loginAccountKey');
        $fail = new ReflectionMethod($auth, 'recordAccountLoginFailure');
        $answers = static function () use ($auth, $delay, $key): array {
            $result = [];
            foreach (['nora', 'fremd'] as $name) {
                $_SESSION = [];
                $result[$name] = [$delay->invoke($auth, $key->invoke($auth, $name), $name) !== null, $delay->invoke($auth, 'ldap:' . $name, $name, $key->invoke($auth, $name)) !== null];
            }

            return $result;
        };
        session_status() === PHP_SESSION_ACTIVE || session_start();
        foreach (['nora', 'fremd'] as $name) { for ($i = 0; $i < 8; $i++) { $fail->invoke($auth, 'ldap:' . $name); } }
        $out = ['ldap' => $answers()];
        CMS\Database::instance()->execute("DELETE FROM cms_login_attempts WHERE username LIKE 'ldap:%'");
        foreach (['nora', 'fremd'] as $name) { for ($i = 0; $i < 8; $i++) { $fail->invoke($auth, $key->invoke($auth, $name)); } }
        $out['local'] = $answers();
        echo json_encode($out);
PHP);
    T::same(['nora' => [false, true], 'fremd' => [false, true]], $data['ldap'] ?? null, 'Fehlversuche mit Firmenkonto: nur dessen Anmeldung wartet, gleich ob es das lokale Konto gibt', T::export($data));
    T::same(['nora' => [true, true], 'fremd' => [true, true]], $data['local'] ?? null, 'Fehlversuche mit Passwort: beide warten, gleich ob es das lokale Konto gibt');
    $pdo->exec("DELETE FROM cms_login_attempts WHERE username IN ('login:fremd', 'uid:{$id}')");
    $pdo->exec("DELETE FROM cms_users WHERE id = {$id}");
});

T::run('Audit 4.3 REST-05: gesperrte Versuche zählen im IP-Limit „login“, nicht in der Kette je Verzeichniskonto (loginViaLdap)', static function () use ($siteDir, $pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $pdo->exec("DELETE FROM cms_audit_log WHERE action IN ('ldap_login_failed', 'login_blocked')");
    // Ganzer Weg über Auth::loginViaLdap() mit Datenbank, ohne Verzeichnisserver: ein LdapRecord-Ersatz zählt die Binds (wie in
    // TESTS/security/ldap-config.php). Ohne PHP-Erweiterung ldap meldet AuthManager::isLdapEnabled() „nicht eingerichtet“;
    // der Kindprozess setzt dafür extension_loaded() im Namensraum CMS\Auth und die LDAP-Konstanten, die LdapRecord liest.
    $data = providerChild($siteDir, <<<'PHP'
        foreach (['LDAP_DEREF_NEVER' => 0, 'LDAP_OPT_PROTOCOL_VERSION' => 17, 'LDAP_OPT_REFERRALS' => 8, 'LDAP_OPT_NETWORK_TIMEOUT' => 20485,
            'LDAP_OPT_ERROR_STRING' => 50, 'LDAP_OPT_DIAGNOSTIC_MESSAGE' => 50, 'LDAP_OPT_SERVER_CONTROLS' => 18, 'LDAP_ESCAPE_FILTER' => 1,
            'LDAP_ESCAPE_DN' => 2, 'LDAP_CONTROL_PAGEDRESULTS' => '1.2.840.113556.1.4.319'] as $name => $value) {
            defined($name) || define($name, $value);
        }
        if (!extension_loaded('ldap')) {
            eval('namespace CMS\Auth; function extension_loaded(string $name): bool { return $name === "ldap" || \extension_loaded($name); }');
        }
        $_SERVER['REMOTE_ADDR'] = '192.0.2.20';
        final class CountingLdap extends \LdapRecord\Ldap
        {
            public array $binds = [];
            public array $attributes = [];
            private array $entries = [];
            private const PASSWORDS = ['cn=svc,dc=lab,dc=example' => 'lab-ldap-passwort', 'uid=alice,ou=people,dc=lab,dc=example' => 'richtig'];
            public function connect(string|array $hosts = [], int $port = 389, ?string $protocol = null): bool { $this->connection = true; $this->host = '127.0.0.1'; return true; }
            public function isConnected(): bool { return true; }
            public function setOption(int $option, mixed $value): bool { return true; }
            public function bind(?string $dn = null, ?string $password = null, ?array $controls = null): \LdapRecord\LdapResultResponse
            {
                $this->binds[] = (string) $dn;
                $this->bound = (self::PASSWORDS[$dn] ?? null) === $password;
                return new \LdapRecord\LdapResultResponse($this->bound ? 0 : 49);
            }
            public function search(string $dn, string $filter, array $attributes, bool $onlyAttributes = false, int $size = 0, int $time = 0, int $deref = 0, ?array $controls = null): mixed
            {
                $this->attributes[] = $attributes;
                $this->entries = str_contains($filter, '=alice)')
                    ? ['count' => 1, 0 => ['dn' => 'uid=alice,ou=people,dc=lab,dc=example', 'uid' => ['count' => 1, 0 => 'alice'], 'count' => 1]]
                    : ['count' => 0];
                return 'ergebnis';
            }
            public function parseResult(mixed $result, int &$errorCode = 0, ?string &$dn = null, ?string &$errorMessage = null, ?array &$referrals = null, ?array &$controls = null): \LdapRecord\LdapResultResponse|false { return new \LdapRecord\LdapResultResponse(0); }
            public function getEntries(mixed $result): array { return $this->entries; }
            public function freeResult(mixed $result): bool { return true; }
            public function getLastError(): ?string { return 'Invalid credentials'; }
            public function errNo(): ?int { return 49; }
            public function getDetailedError(): ?\LdapRecord\DetailedError { return null; }
        }
        $provider = \CMS\Auth\LDAP\LdapAuthProvider::instance();
        $fake = new CountingLdap();
        (new ReflectionProperty($provider, 'connection'))->setValue($provider, new \LdapRecord\Connection(\CMS\Auth\LDAP\LdapAuthProvider::connectionConfig(), $fake));
        $db = \CMS\Database::instance();
        $rows = static fn (): array => array_map('intval', array_values((array) $db->get_row(
            "SELECT SUM(action = 'login') AS ip, SUM(action = 'ldap_account') AS chain, SUM(action = 'login_account') AS account FROM {$db->getPrefix()}login_attempts"
        )));
        $attempt = static function (string $password) use ($fake): array {
            $fake->binds = [];
            $result = \CMS\Auth::instance()->loginViaLdap('alice', $password);
            return ['result' => $result, 'binds' => $fake->binds];
        };
        $out = ['enabled' => \CMS\Auth\AuthManager::instance()->isLdapEnabled(), 'invalid' => \CMS\Auth\AuthManager::LDAP_INVALID_MESSAGE, 'locked_message' => \CMS\Auth\AuthManager::LDAP_LOCKED_MESSAGE, 'fail' => [], 'locked' => []];
        foreach ([1, 2, 3] as $i) {
            $out['fail'][] = $attempt('falsch-' . $i);
        }
        $out['rows_after_fail'] = $rows();
        foreach ([1, 2, 3, 4] as $i) {
            $out['locked'][] = $attempt('richtig');
        }
        $out['rows_after_locked'] = $rows();
        $out['audit'] = $db->get_col("SELECT action FROM {$db->getPrefix()}audit_log WHERE action IN ('ldap_login_failed', 'login_blocked') ORDER BY id");
        $out['search_attributes'] = $fake->attributes[0] ?? [];
        // Audit 4.3 REST-05 (4.3.3): user:unlock --ldap ohne lokales Konto: DN über das Verzeichnis, Sperre und Kontoverzögerung weg.
        $out['clear'] = \CMS\Services\Security\LoginLockoutService::clearLdap('alice');
        $out['rows_after_clear'] = $rows();
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        PHP, <<<'PHP'
        define('LDAP_HOST', '127.0.0.1');
        define('LDAP_PORT', 389);
        define('LDAP_BASE_DN', 'dc=lab,dc=example');
        define('LDAP_USERNAME', 'cn=svc,dc=lab,dc=example');
        define('LDAP_PASSWORD', 'lab-ldap-passwort');
        define('LDAP_USE_SSL', false);
        define('LDAP_USE_TLS', false);
        PHP);
    T::check(is_array($data) && ($data['enabled'] ?? false) === true, 'Kindprozess liefert ein Ergebnis, LDAP gilt als eingerichtet', mb_substr(is_array($data) ? T::export($data) : (string) $data, 0, 600));
    if (!is_array($data) || ($data['enabled'] ?? false) !== true) {
        return;
    }
    $service = 'cn=svc,dc=lab,dc=example';
    $invalid = (string) ($data['invalid'] ?? '');
    T::same([$invalid, $invalid, $invalid], array_column($data['fail'], 'result'), 'drei falsche Passwörter: abgewiesen');
    T::same([3, 3, 3], $data['rows_after_fail'] ?? null, 'je drei Einträge im IP-Limit „login“, in der Kette je Verzeichniskonto und in der Kontoverzögerung');

    $locked = (string) ($data['locked_message'] ?? '');
    $results = array_column($data['locked'], 'result');
    T::same([$locked, $locked], array_slice($results, 0, 2), 'Versuche 4 und 5 (richtiges Passwort): Sperre je Verzeichniskonto');
    T::same([[$service], [$service]], array_slice(array_column($data['locked'], 'binds'), 0, 2), 'gesperrt: nur Dienstkonto-Bind, kein Bind mit dem Passwort');
    T::check(str_starts_with((string) ($results[2] ?? ''), 'Zu viele Login-Versuche') && str_starts_with((string) ($results[3] ?? ''), 'Zu viele Login-Versuche'), 'ab dem sechsten Versuch greift das IP-Limit (Standard 5 Fehlversuche)', T::export($results));
    T::same([[], []], array_slice(array_column($data['locked'], 'binds'), 2, 2), 'IP-Limit: keine weitere Anfrage an das Verzeichnis');
    T::same([5, 3, 3], $data['rows_after_locked'] ?? null, 'gesperrte Versuche bleiben im IP-Limit stehen, verlängern weder die Kette je Verzeichniskonto noch die Kontoverzögerung');
    T::same(['ldap_login_failed', 'ldap_login_failed', 'ldap_login_failed', 'ldap_login_failed', 'ldap_login_failed', 'login_blocked', 'login_blocked'], $data['audit'] ?? null, 'Audit: fünf Zeilen ldap_login_failed, danach nur noch login_blocked');
    // Audit 4.3 REST-03b: Die Suche fordert die Kennungsattribute ausdrücklich an (entryUUID ist operational).
    $searched = array_map('strtolower', (array) ($data['search_attributes'] ?? []));
    T::check(in_array('entryuuid', $searched, true) && in_array('objectguid', $searched, true), 'Suche fordert objectGUID und entryUUID an', T::export($searched));
    T::same(['removed' => 6, 'directory' => 'found', 'local_user_id' => null], $data['clear'] ?? null, 'clearLdap(alice) ohne lokales Konto: DN über das Verzeichnis gefunden, drei Fehlversuche der Kette und drei der Kontoverzögerung entfernt');
    T::same([5, 0, 0], $data['rows_after_clear'] ?? null, 'nach clearLdap: Kette und Kontoverzögerung leer, IP-Limit bleibt');
    $pdo->exec('DELETE FROM cms_login_attempts');
});

if (!extension_loaded('ldap')) {
    $why = 'Anmeldung über HTTP übersprungen: PHP-Erweiterung ldap fehlt';
    echo '  ' . $why . PHP_EOL;
    T::info($why);
    T::finish();
}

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
T::check($seeded === true, 'Verzeichnis gefüllt: ' . (is_string($seeded) ? $seeded : 'ou=people mit ' . count(LDAP_TEST_PASSWORDS) . ' Personen'));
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
    T::same('/member/dashboard', parse_url($again['location'], PHP_URL_PATH), 'Anmeldung mit der E-Mail-Adresse funktioniert ebenfalls');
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
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'login_account' AND username = 'ldap:alice'")->fetchColumn(), 'und für den eingegebenen Namen (seit 4.4.3 getrennt vom Passwort-Login)');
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
    T::same('/member/dashboard', parse_url($ok['location'], PHP_URL_PATH), 'danach richtige Zugangsdaten: angemeldet');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'login_account' AND username = 'ldap:alice'")->fetchColumn(), 'erfolgreiche Anmeldung löscht die Fehlversuche des Kontos (wie beim Passwort-Login)');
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
    T::same('/member/dashboard', parse_url($first['location'], PHP_URL_PATH), 'bob: erste Anmeldung');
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

    // Audit 4.3.6 AUTH-01: Passkey mit User Verification als einziger Faktor (kein TOTP) → ebenfalls zur Abfrage.
    $pdo->prepare("DELETE FROM cms_user_meta WHERE user_id = ? AND meta_key = 'mfa_enabled'")->execute([$daveId]);
    $pdo->prepare("INSERT INTO cms_passkey_credentials (user_id, credential_id, public_key, sign_count, name, user_verified) VALUES (?, ?, ?, 0, 'Test', 1)")
        ->execute([$daveId, base64_encode(random_bytes(32)), "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE\n-----END PUBLIC KEY-----\n"]);
    $jar = jar();
    $passkeyOnly = ldapPost($ldap, $jar, 'dave', LDAP_TEST_PASSWORDS['dave']);
    T::same('/mfa-challenge', parse_url($passkeyOnly['location'], PHP_URL_PATH), 'nur Passkey mit UV: Weiterleitung zur Abfrage (Audit 4.3.6 AUTH-01)');
    T::check(http($ldap, '/member/dashboard', $jar)['status'] !== 200, 'nur Passkey: vor dem zweiten Faktor keine Sitzung');
    $pdo->prepare('DELETE FROM cms_passkey_credentials WHERE user_id = ?')->execute([$daveId]);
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
    T::same('/member/dashboard', parse_url(localPost($ldap, $localJar, 'gina-lokal', 'Lokal-Passwort-2026!')['location'], PHP_URL_PATH), 'gina: lokale Anmeldung vor der Zuordnung');
    T::same(200, http($ldap, '/member/dashboard', $localJar)['status'], 'lokale Sitzung aktiv');
    $gina = ldapPost($ldap, jar(), 'gina', LDAP_TEST_PASSWORDS['gina']);
    T::same('/member/dashboard', parse_url($gina['location'], PHP_URL_PATH), 'bestätigtes Konto: LDAP-Anmeldung übernimmt es');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE meta_key = 'ldap_dn' AND user_id = " . $ginaId)->fetchColumn(), 'ldap_dn am bestätigten Konto');
    T::check((string) $pdo->query("SELECT password FROM cms_users WHERE id = " . $ginaId)->fetchColumn() !== $hash, 'lokales Passwort ersetzt');
    T::check(http($ldap, '/member/dashboard', $localJar)['status'] !== 200, 'bestehende lokale Sitzung beendet');
    $old = localPost($ldap, jar(), 'gina-lokal', 'Lokal-Passwort-2026!');
    T::check(str_contains($old['location'], 'login_error'), 'altes lokales Passwort abgewiesen');
    $resetLimits();
});

T::run('Audit 4.3 REST-03: Anmeldung mit lokal vergebenem Namen und mit zu langer Adresse', static function () use ($ldap, $pdo, $resetLimits): void {
    $resetLimits();
    $hash = password_hash('Lokal-Hans-2026!', PASSWORD_BCRYPT);
    $pdo->prepare("INSERT INTO cms_users (username, email, display_name, password, role, status, created_at, updated_at) VALUES ('hans', 'hans.privat@example.org', 'Hans lokal', ?, 'member', 'active', NOW(), NOW())")->execute([$hash]);
    $localId = (int) $pdo->lastInsertId();
    $first = ldapPost($ldap, jar(), 'hans', LDAP_TEST_PASSWORDS['hans']);
    T::same('/member/dashboard', parse_url($first['location'], PHP_URL_PATH), 'lokal vergebener Name: Anmeldung statt HTTP 500 (HTTP ' . $first['status'] . ')');
    $user = $pdo->query("SELECT id, username FROM cms_users WHERE email = 'hans@example.test'")->fetch(\PDO::FETCH_ASSOC);
    T::check(is_array($user) && preg_match('/^hans-[0-9a-f]{4}$/', (string) $user['username']) === 1, 'neues Konto mit freiem Namen hans-xxxx', T::export($user));
    T::same(['hans', 'hans.privat@example.org', 'Hans lokal', $hash], array_values($pdo->query("SELECT username, email, display_name, password FROM cms_users WHERE id = " . $localId)->fetch(\PDO::FETCH_ASSOC)), 'lokales Konto hans unverändert');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE meta_key = 'ldap_dn' AND user_id = " . $localId)->fetchColumn(), 'lokales Konto hans nicht mit dem Verzeichnis verknüpft');
    $dn = $pdo->query("SELECT meta_value FROM cms_user_meta WHERE meta_key = 'ldap_dn' AND user_id = " . (int) ($user['id'] ?? 0))->fetchColumn();
    T::same('uid=hans,ou=people,dc=example,dc=test', strtolower((string) $dn), 'DN am neuen Konto');
    $again = ldapPost($ldap, jar(), 'hans', LDAP_TEST_PASSWORDS['hans']);
    T::same('/member/dashboard', parse_url($again['location'], PHP_URL_PATH), 'zweite Anmeldung');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE email = 'hans@example.test'")->fetchColumn(), 'kein zweites Konto');

    $jar = jar();
    $long = ldapPost($ldap, $jar, 'lang', LDAP_TEST_PASSWORDS['lang']);
    T::check(str_contains(http($ldap, $long['location'], $jar)['body'], 'keinem Benutzerkonto dieser Website zugeordnet'), 'Adresse über 100 Zeichen: Meldung „nicht zugeordnet“ statt HTTP 500 (HTTP ' . $long['status'] . ')');
    $audit = $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'ldap_login_failed' ORDER BY id DESC LIMIT 1")->fetchColumn();
    T::check(str_contains((string) $audit, '"reason":"sync"'), 'Audit ldap_login_failed mit Grund sync');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE email LIKE 'lll%'")->fetchColumn(), 'kein Konto mit gekürzter Adresse');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts")->fetchColumn(), 'keiner dieser Fälle zählt als Fehlversuch');
});

T::run('Audit 4.3 REST-05: harte Grenze je Verzeichniskonto, unabhängig von IP und Schreibweise', static function () use ($ldap, $pdo, $resetLimits): void {
    $resetLimits();
    $ldapRows = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'ldap_account'")->fetchColumn();
    foreach ([['erin', 'falsch-1'], ['erin', 'falsch-2'], ['erin@example.test', 'falsch-3']] as [$name, $password]) {
        ldapPost($ldap, jar(), $name, $password);
    }
    T::same([1, 3], array_map('intval', $pdo->query("SELECT COUNT(DISTINCT username), COUNT(*) FROM cms_login_attempts WHERE action = 'ldap_account'")->fetch(\PDO::FETCH_NUM)), 'drei Fehlversuche unter einer Kennung (DN), auch mit der E-Mail-Adresse');
    // Andere IP nachbilden: IP-Limit und Kontoverzögerung entfernen, nur die Sperre je Verzeichniskonto bleibt.
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action <> 'ldap_account'");

    $jar = jar();
    $locked = ldapPost($ldap, $jar, 'erin', LDAP_TEST_PASSWORDS['erin']);
    T::check(str_contains(http($ldap, $locked['location'], $jar)['body'], 'vorübergehend gesperrt'), 'vierter Versuch mit richtigem Passwort: gesperrt');
    T::check(http($ldap, '/member/dashboard', $jar)['status'] !== 200, 'gesperrt: keine Sitzung');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE email = 'erin@example.test'")->fetchColumn(), 'gesperrt: kein Bind, kein lokales Konto');
    // Audit 4.3 REST-05: Der gesperrte Versuch bleibt im IP-Limit „login“ stehen (eine IP kann so nicht beliebig viele Anfragen
    // an das Verzeichnis schicken), verlängert die Kette je Verzeichniskonto aber nicht.
    T::same([3, 1], [$ldapRows(), (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'login'")->fetchColumn()], 'gesperrter Versuch verlängert die Sperre nicht und zählt im IP-Limit');
    $audit = $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'ldap_login_failed' ORDER BY id DESC LIMIT 1")->fetchColumn();
    T::check(str_contains((string) $audit, '"reason":"locked"'), 'Audit ldap_login_failed mit Grund locked');

    // Kettenregel: Abstände von 25 Minuten halten die Sperre, obwohl in den letzten 30 Minuten nur zwei Fehlversuche liegen.
    $ids = $pdo->query("SELECT id FROM cms_login_attempts WHERE action = 'ldap_account' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    foreach ([50, 25, 0] as $i => $minutes) {
        $pdo->exec('UPDATE cms_login_attempts SET attempted_at = NOW() - INTERVAL ' . $minutes . ' MINUTE WHERE id = ' . (int) ($ids[$i] ?? 0));
    }
    $jar = jar();
    $chain = ldapPost($ldap, $jar, 'erin', LDAP_TEST_PASSWORDS['erin']);
    T::check(str_contains(http($ldap, $chain['location'], $jar)['body'], 'vorübergehend gesperrt'), 'Kette mit Abständen unter 30 Minuten: weiter gesperrt');
    $pdo->exec("UPDATE cms_login_attempts SET attempted_at = attempted_at - INTERVAL 31 MINUTE WHERE action = 'ldap_account'");
    $free = ldapPost($ldap, jar(), 'erin', LDAP_TEST_PASSWORDS['erin']);
    T::same('/member/dashboard', parse_url($free['location'], PHP_URL_PATH), '31 Minuten nach dem letzten Fehlversuch: angemeldet');
    T::same(0, $ldapRows(), 'gelungener Bind löscht die Kette');

    // Unbekannter Name: dieselbe Sperre und dieselbe Meldung (keine Kontenaufzählung über die Sperre). Die gesperrten Versuche
    // oben stehen im IP-Limit; andere IP nachbilden, sonst griffe beim vierten Versuch das IP-Limit statt der Sperre je Konto.
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'login'");
    for ($i = 1; $i <= 3; $i++) {
        ldapPost($ldap, jar(), 'niemand-rest05', 'falsch-' . $i);
    }
    $jar = jar();
    $unknown = ldapPost($ldap, $jar, 'niemand-rest05', 'falsch-4');
    T::check(str_contains(http($ldap, $unknown['location'], $jar)['body'], 'vorübergehend gesperrt'), 'unbekannter Name: nach drei Fehlversuchen dieselbe Sperrmeldung');
    $resetLimits();
});

T::run('Audit 4.3 REST-05 (4.3.3): gesperrte erste Anmeldung mit user:unlock --ldap aufheben (OpenLDAP)', static function () use ($ldap, $pdo, $resetLimits, $siteDir, $ldapHost, $ldapPort, $baseDn, $adminDn, $adminPass): void {
    $resetLimits();
    foreach (['falsch-1', 'falsch-2', 'falsch-3'] as $password) {
        ldapPost($ldap, jar(), 'lena@example.test', $password);
    }
    // Andere IP nachbilden: nur die Sperre je Verzeichniskonto bleibt.
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action <> 'ldap_account'");
    $jar = jar();
    $locked = ldapPost($ldap, $jar, 'lena', LDAP_TEST_PASSWORDS['lena']);
    T::check(str_contains(http($ldap, $locked['location'], $jar)['body'], 'vorübergehend gesperrt'), 'vierter Versuch mit richtigem Passwort: gesperrt');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE email = 'lena@example.test'")->fetchColumn(), 'kein lokales Konto zu lena');

    $prelude = sprintf(
        "define('LDAP_HOST', %s);\ndefine('LDAP_PORT', %d);\ndefine('LDAP_BASE_DN', %s);\ndefine('LDAP_USERNAME', %s);\ndefine('LDAP_PASSWORD', %s);\ndefine('LDAP_USE_SSL', false);\ndefine('LDAP_USE_TLS', false);",
        var_export($ldapHost, true), $ldapPort, var_export($baseDn, true), var_export($adminDn, true), var_export($adminPass, true)
    );
    // Über den Konsolenbefehl selbst (Application wie cli.php), nicht nur über clearLdap(): JSON-Felder und Audit mit
    // ldap_directory=found prüfen.
    $cleared = providerChild(
        $siteDir,
        "exit(\\CMS\\Cli\\Application::create()->run(['cli.php', 'user:unlock', '--ldap=lena', '--json', '--allow-root']));",
        "define('CMS_CLI_RUNNING', true);\n" . $prelude
    );
    T::same(
        [0, 'ok', 3, 'found', null],
        [$cleared['exit_code'] ?? null, $cleared['status'] ?? null, $cleared['data']['removed_attempts'] ?? null, $cleared['data']['ldap_directory'] ?? null, $cleared['data']['local_user_id'] ?? null],
        'user:unlock --ldap=lena: DN über das Verzeichnis gefunden, drei Fehlversuche entfernt',
        is_array($cleared) ? json_encode($cleared, JSON_UNESCAPED_UNICODE) : (string) $cleared
    );
    $unlockAudit = json_decode((string) $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'cli.user:unlock' ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
    T::same(['found', 'lena'], [$unlockAudit['ldap_directory'] ?? null, $unlockAudit['options']['ldap'] ?? null], 'Audit cli.user:unlock: Verzeichnissuche found, Option --ldap', T::export($unlockAudit));
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'ldap_account'")->fetchColumn(), 'keine Sperre je Verzeichniskonto mehr');
    $ok = ldapPost($ldap, jar(), 'lena', LDAP_TEST_PASSWORDS['lena']);
    T::same('/member/dashboard', parse_url($ok['location'], PHP_URL_PATH), 'danach: angemeldet');
    $pdo->exec("DELETE FROM cms_users WHERE email = 'lena@example.test'");
    $pdo->exec('DELETE FROM cms_user_meta WHERE user_id NOT IN (SELECT id FROM cms_users)');
    $resetLimits();
});

T::run('Audit 4.3 REST-03b: verschobener DN und wiederverwendeter DN (OpenLDAP)', static function () use ($ldap, $pdo, $resetLimits, $ldapHost, $ldapPort, $baseDn, $adminDn, $adminPass): void {
    $resetLimits();
    $conn = ldapAdmin($ldapHost, $ldapPort, $adminDn, $adminPass);
    if (is_string($conn)) {
        T::check(false, 'Admin-Verbindung zum Verzeichnis: ' . $conn);
        return;
    }
    $people = 'ou=people,' . $baseDn;
    $meta = static fn (int $userId, string $key): mixed => $pdo->query("SELECT meta_value FROM cms_user_meta WHERE meta_key = " . $pdo->quote($key) . " AND user_id = " . $userId)->fetchColumn();
    $entryUuid = static function (string $dn) use ($conn): string {
        $read = @ldap_read($conn, $dn, '(objectClass=*)', ['entryuuid']);
        $entries = $read !== false ? ldap_get_entries($conn, $read) : [];
        return strtolower((string) ($entries[0]['entryuuid'][0] ?? ''));
    };

    // ines: Eintrag wird verschoben (neuer DN, gleiche entryUUID).
    T::same('/member/dashboard', parse_url(ldapPost($ldap, jar(), 'ines', LDAP_TEST_PASSWORDS['ines'])['location'], PHP_URL_PATH), 'ines: erste Anmeldung');
    $inesId = (int) $pdo->query("SELECT id FROM cms_users WHERE email = 'ines@example.test'")->fetchColumn();
    $uuid = $entryUuid('uid=ines,' . $people);
    T::check($uuid !== '', 'entryUUID von ines lesbar');
    T::same('entryuuid:' . $uuid, $meta($inesId, 'ldap_guid'), 'Kennung am Konto gespeichert');
    T::check(@ldap_rename($conn, 'uid=ines,' . $people, 'uid=ines', 'ou=moved,' . $baseDn, true), 'ines nach ou=moved verschoben: ' . ldap_error($conn));
    $jar = jar();
    $moved = ldapPost($ldap, $jar, 'ines', LDAP_TEST_PASSWORDS['ines']);
    T::same('/member/dashboard', parse_url($moved['location'], PHP_URL_PATH), 'nach dem Verschieben: angemeldet (bis 4.3.2 „nicht zugeordnet“)');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_users WHERE email = 'ines@example.test'")->fetchColumn(), 'kein zweites Konto');
    T::same('uid=ines,ou=moved,' . strtolower($baseDn), strtolower((string) $meta($inesId, 'ldap_dn')), 'DN am Konto nachgeführt');

    // jule: Eintrag gelöscht und unter demselben DN von einer anderen Person neu angelegt.
    T::same('/member/dashboard', parse_url(ldapPost($ldap, jar(), 'jule', LDAP_TEST_PASSWORDS['jule'])['location'], PHP_URL_PATH), 'jule: erste Anmeldung');
    $juleId = (int) $pdo->query("SELECT id FROM cms_users WHERE email = 'jule@example.test'")->fetchColumn();
    $juleGuid = $meta($juleId, 'ldap_guid');
    $juleDn = 'uid=jule,' . $people;
    @ldap_delete($conn, $juleDn);
    T::check(@ldap_add($conn, $juleDn, ['objectClass' => ['inetOrgPerson'], 'uid' => 'jule', 'cn' => 'Jule Nachfolge', 'sn' => 'Nachfolge', 'mail' => 'jule.nachfolge@example.test', 'userPassword' => LDAP_TEST_PASSWORDS['jule']]), 'DN neu angelegt: ' . ldap_error($conn));
    T::check($entryUuid($juleDn) !== '' && 'entryuuid:' . $entryUuid($juleDn) !== $juleGuid, 'neue entryUUID unter demselben DN');
    $next = ldapPost($ldap, jar(), 'jule', LDAP_TEST_PASSWORDS['jule']);
    T::same('/member/dashboard', parse_url($next['location'], PHP_URL_PATH), 'neues Verzeichnisobjekt: angemeldet');
    $new = $pdo->query("SELECT id, username FROM cms_users WHERE email = 'jule.nachfolge@example.test'")->fetch(\PDO::FETCH_ASSOC);
    T::check(is_array($new) && preg_match('/^jule-[0-9a-f]{4}$/', (string) $new['username']) === 1, 'eigenes neues Konto jule-xxxx statt Übernahme', T::export($new));
    T::same(['Jule Beispiel', $juleGuid, false], [(string) $pdo->query("SELECT display_name FROM cms_users WHERE id = " . $juleId)->fetchColumn(), $meta($juleId, 'ldap_guid'), $meta($juleId, 'ldap_dn')], 'altes Konto: Name und Kennung unverändert, DN freigegeben');
    T::same(strtolower($juleDn), strtolower((string) $meta((int) ($new['id'] ?? 0), 'ldap_dn')), 'DN gehört dem neuen Konto');
    ldap_unbind($conn);
    $resetLimits();
});

T::run('4.4.6: Passwortabfragen fragen das Verzeichnis, Reset und Passwortänderung bleiben dort', static function () use ($ldap, $pdo, $resetLimits, $ldapHost, $ldapPort, $baseDn, $adminDn, $adminPass): void {
    $resetLimits();
    $jar = jar();
    ldapPost($ldap, $jar, 'gina', LDAP_TEST_PASSWORDS['gina']);
    $id = (int) $pdo->query("SELECT id FROM cms_users WHERE email = 'gina@example.test'")->fetchColumn();
    T::check($id > 0, 'gina angemeldet');
    // Der lokale Name darf vom Namen im Verzeichnis abweichen; die Zuordnung zählt.
    $pdo->exec("UPDATE cms_users SET username = 'gina-lokal' WHERE id = {$id}");
    $confirm = static function (string $base, string $password) use ($jar): string {
        $page = http($base, '/member/security', $jar)['body'];
        $token = preg_match('/value="sessions_revoke_all">\s*<input type="hidden" name="csrf_token" value="([^"]+)"/', $page, $m) === 1 ? $m[1] : '';
        http($base, '/member/security', $jar, ['csrf_token' => $token, 'action' => 'sessions_revoke_all', 'current_password' => $password]);

        return html_entity_decode(strip_tags(http($base, '/member/security', $jar)['body']));
    };
    $wrong = 'Das Passwort ist nicht korrekt. Gib das Passwort deines Firmenkontos ein.';
    $attempts = static fn (string $action): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = '{$action}'")->fetchColumn();
    $done = 'Alle anderen Sitzungen und API-Tokens wurden abgemeldet.';

    T::check(str_contains($confirm($ldap, 'falsch'), $wrong), 'falsches Passwort: Meldung nennt das Firmenkonto');
    T::same([1, 1], [$attempts('reauth'), $attempts('ldap_account')], 'zählt bei der Abfrage und in der Sperre je Verzeichniskonto');
    $page = $confirm($ldap, LDAP_TEST_PASSWORDS['gina']);
    T::check(str_contains($page, $done), 'Verzeichnispasswort bestätigt');
    T::same(0, $attempts('ldap_account'), 'Erfolg hebt die Fehlversuche auf');
    T::same(200, http($ldap, '/member/dashboard', $jar)['status'], 'eigene Sitzung bleibt');
    T::check(str_contains($page, 'Das Passwort dieses Kontos verwaltet dein Unternehmen.'), 'kein Formular für ein lokales Passwort');

    // Wechselt das Kennungsattribut (LDAP_UID_ATTRIBUTE), ordnet die Anmeldung über den DN zu; die Passwortabfrage ebenso.
    $stored = (string) $pdo->query("SELECT meta_value FROM cms_user_meta WHERE meta_key = 'ldap_guid' AND user_id = {$id}")->fetchColumn();
    $pdo->exec("UPDATE cms_user_meta SET meta_value = 'nsuniqueid:abc-1' WHERE meta_key = 'ldap_guid' AND user_id = {$id}");
    T::check(str_contains($confirm($ldap, LDAP_TEST_PASSWORDS['gina']), $done), 'anderes Kennungsattribut: über den DN bestätigt');
    $pdo->prepare("UPDATE cms_user_meta SET meta_value = ? WHERE meta_key = 'ldap_guid' AND user_id = ?")->execute([$stored, $id]);

    // Drei Fehlversuche sperren auch hier; danach fragt das CMS das Verzeichnis nicht mehr.
    $resetLimits();
    for ($i = 0; $i < 3; $i++) {
        $confirm($ldap, 'falsch-' . $i);
    }
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'reauth'");
    $page = $confirm($ldap, LDAP_TEST_PASSWORDS['gina']);
    T::check(str_contains($page, 'Zu viele fehlgeschlagene Anmeldeversuche mit diesem Firmenkonto.') && $attempts('ldap_account') === 3, 'gesperrt: auch das richtige Passwort wird nicht geprüft');
    $resetLimits();

    // Verschoben: über die Verzeichniskennung gefunden. Ersetzt: neuer Eintrag unter demselben DN gehört nicht zum Konto.
    $conn = ldapAdmin($ldapHost, $ldapPort, $adminDn, $adminPass);
    $people = 'ou=people,' . $baseDn;
    @ldap_delete($conn, 'uid=gina,ou=moved,' . $baseDn);
    ldap_rename($conn, 'uid=gina,' . $people, 'uid=gina', 'ou=moved,' . $baseDn, true);
    T::check(str_contains($confirm($ldap, LDAP_TEST_PASSWORDS['gina']), $done), 'verschobener Eintrag: bestätigt');
    ldap_delete($conn, 'uid=gina,ou=moved,' . $baseDn);
    ldap_add($conn, 'uid=gina,' . $people, ['objectClass' => ['inetOrgPerson'], 'uid' => 'gina', 'cn' => 'Andere Gina', 'sn' => 'B', 'mail' => 'andere-gina@example.test', 'userPassword' => 'Andere-Gina-2026!']);
    T::check(str_contains($confirm($ldap, 'Andere-Gina-2026!'), $wrong), 'andere Person unter demselben DN: abgewiesen');
    $resetLimits();

    $jarReset = jar();
    $form = http($ldap, '/cms-password-forgot', $jarReset)['body'];
    preg_match('/name="csrf_token" value="([^"]+)"/', $form, $m);
    http($ldap, '/cms-password-forgot', $jarReset, ['csrf_token' => $m[1] ?? '', 'email' => 'gina@example.test']);
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_password_resets WHERE email = 'gina@example.test'")->fetchColumn(), 'kein Reset-Link: Das im Verzeichnis gesperrte Konto kommt so nicht zurück');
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

/** Verbindung als Verzeichnis-Admin (wartet bis 30 s auf den Server); Text bei Fehler. */
function ldapAdmin(string $host, int $port, string $adminDn, string $adminPass): \LDAP\Connection|string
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

    return $conn;
}

/** Verzeichnis füllen: ou=people und die Personen aus LDAP_TEST_PASSWORDS (vorher entfernt, damit wiederholte Läufe gleich starten). */
function seedDirectory(string $host, int $port, string $baseDn, string $adminDn, string $adminPass): bool|string
{
    $conn = ldapAdmin($host, $port, $adminDn, $adminPass);
    if (is_string($conn)) {
        return $conn;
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
        'hans' => ['Hans Beispiel', 'hans@example.test'],
        // Audit 4.3 REST-03: Adresse länger als die Spalte email (100 Zeichen).
        'lang' => ['Lang Beispiel', str_repeat('l', 95) . '@example.test'],
        // Audit 4.3 REST-03b: ines wird verschoben (ou=moved), jule gelöscht und unter demselben DN neu angelegt.
        'ines' => ['Ines Beispiel', 'ines@example.test'],
        'jule' => ['Jule Beispiel', 'jule@example.test'],
        // Audit 4.3 REST-05 (4.3.3): gesperrte erste Anmeldung, aufgehoben mit user:unlock --ldap.
        'lena' => ['Lena Beispiel', 'lena@example.test'],
    ];
    $moved = 'ou=moved,' . $baseDn;
    @ldap_delete($conn, 'uid=ines,' . $moved);
    if (@ldap_read($conn, $moved, '(objectClass=*)') === false) {
        if (!@ldap_add($conn, $moved, ['objectClass' => ['organizationalUnit'], 'ou' => 'moved'])) {
            return 'ou=moved: ' . ldap_error($conn);
        }
    }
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

/**
 * Audit 4.3 REST-03: PHP-Quelltext in einem Kindprozess mit der Konfiguration der Testinstallation ausführen (Datenbank wie
 * die Website); liefert die JSON-Ausgabe dekodiert, sonst die Rohausgabe. `$prelude` läuft vor `config.php` (etwa
 * LDAP-Konstanten, die die Konfiguration sonst mit leeren Werten belegt; ohne `$prelude` keine LDAP-Konstanten).
 */
function providerChild(string $siteDir, string $body, string $prelude = ''): mixed
{
    $file = tempnam(sys_get_temp_dir(), 'cms-ldap-provider-');
    $minPhp = version_compare(PHP_VERSION, '8.4.1', '<') ? "define('CMS_MIN_PHP_VERSION', PHP_VERSION);\n" : '';
    file_put_contents($file, "<?php\ndeclare(strict_types=1);\ndefine('ABSPATH', " . var_export($siteDir . '/', true) . ");\n" . $minPhp
        . $prelude . "\nrequire ABSPATH . 'config.php';\nrequire ABSPATH . 'core/autoload.php';\n" . $body . "\n");
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');
    @unlink($file);
    $data = json_decode($output, true);

    return is_array($data) ? $data : $output;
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
