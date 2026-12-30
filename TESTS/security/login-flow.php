<?php
/**
 * Audit 4.2.0 (AP-01, Nachprüfung der offenen Punkte 01.2 und 01.10): Anmeldung ohne Konto-Orakel und mit
 * ausschließlich lokalen Rücksprungzielen. Ohne Datenbank. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

if (!defined('SITE_URL')) {
    define('SITE_URL', 'https://example.test');
}

T::run('AP-01 / 01.2: Vergleichs-Hash für unbekannte Konten kostet so viel wie ein echter Passwort-Hash', static function (): void {
    // Unbekannter Benutzername und falsches Passwort laufen gleich lang, solange der Dummy-Hash dieselben Kosten hat
    // wie neu erzeugte Hashes. Hebt man die Kosten an und vergisst den Dummy, entsteht ein Zeit-Orakel für Benutzernamen.
    $dummy = (string) (new ReflectionClassConstant(\CMS\Auth::class, 'LOGIN_TIMING_DUMMY_HASH'))->getValue();
    $real = \CMS\Security::hashPassword('Beispiel-Passwort-1');

    $dummyInfo = password_get_info($dummy);
    $realInfo = password_get_info($real);
    T::same($realInfo['algoName'], $dummyInfo['algoName'], 'gleiches Verfahren');
    T::same($realInfo['options']['cost'] ?? null, $dummyInfo['options']['cost'] ?? 'fehlt', 'gleiche Kosten');
    T::check(!\CMS\Security::passwordNeedsRehash($dummy), 'Dummy-Hash entspricht dem aktuellen Soll der Hash-Parameter');
    T::check(!password_verify('Beispiel-Passwort-1', $dummy), 'Dummy-Hash passt auf kein übliches Passwort');
});

T::run('AP-01 / 01.10: Ziel nach der Anmeldung ist immer ein lokaler Pfad dieser Website', static function (): void {
    $class = new ReflectionClass(\CMS\Routing\PublicRouter::class);
    $router = $class->newInstanceWithoutConstructor();
    $normalize = $class->getMethod('normalizeAllowedRedirectTarget');

    $hostile = [
        '//evil.test/x', '///evil.test', 'https://evil.test/admin', '/\\evil.test', '/admin/\\evil.test',
        '/member?next=//evil.test', "/member\r\nSet-Cookie: x=1", '/member/%0d%0aSet-Cookie:x=1', '/admin/../../etc',
        'javascript:alert(1)', 'data:text/html,x', 'https://example.test.evil.test/member', "\x00/member",
    ];
    foreach ($hostile as $input) {
        $target = (string) $normalize->invoke($router, $input);
        $label = json_encode($input, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . ' → ' . $target;
        T::check(str_starts_with($target, '/') && !str_starts_with($target, '//'), 'beginnt mit genau einem „/“: ' . $label);
        T::check(parse_url($target, PHP_URL_HOST) === null && parse_url($target, PHP_URL_SCHEME) === null, 'ohne Host und Schema: ' . $label);
        T::check(preg_match('/[\x00-\x1F\x7F\\\\]/', $target) !== 1, 'ohne Steuerzeichen und Rückwärtsstrich: ' . $label);
    }

    T::same('/member/profile?tab=1', (string) $normalize->invoke($router, 'https://example.test/member/profile?tab=1'), 'eigene absolute Adresse wird auf den Pfad gekürzt');
    T::same('/member', (string) $normalize->invoke($router, 'https://evil.test/member'), 'fremder Host fällt auf den Mitgliederbereich zurück');
    T::same('/member', (string) $normalize->invoke($router, ''), 'leeres Ziel: Mitgliederbereich');
});

T::run('4.3.0 W4.5: Anmeldung mit Firmenkonto unter derselben Sperre wie der Passwort-Login', static function (): void {
    // Verhalten gegen OpenLDAP prüft die Suite ldap-login; hier die Struktur, damit sie auch ohne Datenbank gesichert ist.
    $auth = (string) file_get_contents(ABSPATH . 'core/Auth.php');
    $start = (int) strpos($auth, 'public function loginViaLdap(');
    $ldap = substr($auth, $start, (int) strpos($auth, 'private function loginAccountKey(') - $start);
    T::check($start > 0 && $ldap !== '', 'Auth::loginViaLdap() vorhanden');

    $record = strpos($ldap, "Security::recordDbRateLimitAttempt(\$clientIp, 'login', \$username);");
    $check = strpos($ldap, "checkDbRateLimit(\$clientIp, 'login', \$maxLoginAttempts + 1, \$loginLockout)");
    $delay = strpos($ldap, '$this->delayRepeatedAccountFailures($accountKey, $username, $this->loginAccountKey($username))');
    // Audit 4.3 REST-05: Aufruf mit dem Wächter der Sperre je Verzeichniskonto.
    $verify = strpos($ldap, '$authManager->authenticateViaLdap($username, $password, $remember, $guard)');
    T::check($record !== false && $check !== false && $delay !== false && $verify !== false && $record < $check && $check < $delay && $delay < $verify, 'Eintrag im IP-Limit „login“, Limitprüfung und Kontoverzögerung vor der LDAP-Prüfung');
    T::check(preg_match("/finally \\{\\s*if \\(!\\\$counts\\) \\{\\s*Security::releaseDbRateLimitAttempt\\(\\\$clientIp, 'login', \\\$username\\);/", $ldap) === 1, 'Eintrag wird zurückgenommen, wenn der Versuch kein Fehlversuch war (finally)');
    // Audit 4.3 REST-05: Zweite Stelle ist der gesperrte Versuch (bleibt im IP-Limit, ohne Kontoverzögerung); Verhalten mit
    // Datenbank prüft die Suite ldap-login.
    T::same(2, substr_count($ldap, '$counts = true;'), 'genau zwei Stellen lassen den Eintrag im IP-Limit stehen (Fehlversuch, gesperrter Versuch)');
    T::check(preg_match('/lastFailure\\(\\) === \\\\CMS\\\\Auth\\\\LDAP\\\\LdapAuthProvider::FAILURE_LOCKED\\) \\{\\s*(?:\\/\\/[^\\n]*\\s*)*\\$counts = true;\\s*\\}/', $ldap) === 1, 'gesperrter Versuch zählt im IP-Limit, ohne Kontoverzögerung');
    T::check(preg_match('/lastFailure\\(\\) === \\\\CMS\\\\Auth\\\\LDAP\\\\LdapAuthProvider::FAILURE_CREDENTIALS\\) \\{\\s*\\$counts = true;\\s*\\$this->recordAccountLoginFailure\\(\\$accountKey\\);/', $ldap) === 1, 'nur unbekannter Name oder falsches Passwort zählt (nicht „Verzeichnis nicht erreichbar“)');

    $provider = (string) file_get_contents(ABSPATH . 'core/Auth/LDAP/LdapAuthProvider.php');
    $auth2 = substr($provider, (int) strpos($provider, 'public function authenticate('), 4000);
    T::check(str_contains($auth2, "if (trim(\$username) === '' || \$password === '') {"), 'leeres Passwort erreicht den Server nicht (kein anonymer Bind)');
    T::check(strpos($auth2, 'FAILURE_UNAVAILABLE') < strpos($auth2, '$this->findLdapUser('), 'Fehler beim Dienstkonto-Bind gilt als „nicht erreichbar“');
});

T::run('Audit 4.3 REST-03: Datenbankfehler beim Abgleich enden als „nicht zugeordnet“ statt HTTP 500', static function (): void {
    // Verhalten gegen MariaDB und OpenLDAP prüft die Suite ldap-login; hier die Einbindung in AuthManager.
    $manager = (string) file_get_contents(ABSPATH . 'core/Auth/AuthManager.php');
    $method = substr($manager, (int) strpos($manager, 'public function authenticateViaLdap('), 5000);
    T::check(preg_match("/try \\{\\s*\\\$userId = \\\$ldap->syncLocalUser\\(\\\$ldapUser\\);\\s*\\} catch \\(\\\\Throwable \\\$e\\) \\{.*?\\\$userId = null;\\s*\\}\\s*if \\(\\\$userId === null\\) \\{\\s*\\\$this->auditLdapFailure\\(\\\$username, 'sync'\\);/s", $method) === 1, 'Ausnahme im Abgleich führt in den bestehenden Pfad mit Audit-Grund sync');
});

T::run('Audit 4.3 REST-05: harte Grenze je Verzeichniskonto (Kettenregel)', static function (): void {
    T::same(false, \CMS\Auth::ldapFailureChainBlocks([], 3, 1800), 'keine Fehlversuche: frei');
    T::same(false, \CMS\Auth::ldapFailureChainBlocks([10, 20], 3, 1800), 'zwei Fehlversuche: frei');
    T::same(true, \CMS\Auth::ldapFailureChainBlocks([10, 20, 30], 3, 1800), 'drei Fehlversuche kurz hintereinander: gesperrt');
    T::same(false, \CMS\Auth::ldapFailureChainBlocks([1801, 1900, 2000], 3, 1800), 'neuester Fehlversuch älter als das Fenster: frei');
    T::same(true, \CMS\Auth::ldapFailureChainBlocks([0, 1500, 3000], 3, 1800), 'Kette über mehr als ein Fenster (ein gleitendes Fenster zählte nur zwei): gesperrt');
    T::same(false, \CMS\Auth::ldapFailureChainBlocks([0, 1000, 2801], 3, 1800), 'Lücke über dem Fenster unterbricht die Kette: frei');
    T::same(false, \CMS\Auth::ldapFailureChainBlocks([0, 1, 2], 0, 1800), 'Schwelle 0: aus');
    T::same(\CMS\Auth::ldapLockKey('dn', 'UID=Erin,ou=people,dc=example,dc=test'), \CMS\Auth::ldapLockKey('dn', 'uid=erin,ou=people,dc=example,dc=test'), 'DN-Schlüssel ohne Unterschied der Groß- und Kleinschreibung');
    T::check(\CMS\Auth::ldapLockKey('dn', 'erin') !== \CMS\Auth::ldapLockKey('name', 'erin'), 'DN- und Namensschlüssel getrennt');
    T::check(strlen(\CMS\Auth::ldapLockKey('name', str_repeat('x', 300))) <= 60, 'Schlüssel passt in login_attempts.username (60)');
    T::same([3, 1800], [\CMS\Auth\LDAP\LdapAuthProvider::lockoutThreshold(), \CMS\Auth\LDAP\LdapAuthProvider::lockoutWindow()], 'ohne Konstanten: Schwelle 3, Fenster 1800 s');
    T::same('locked', \CMS\Auth\LDAP\LdapAuthProvider::FAILURE_LOCKED, 'eigener Grund locked');
    T::check(!str_contains(\CMS\Auth\AuthManager::LDAP_LOCKED_MESSAGE, 'Zu viele Login-Versuche'), 'Meldung unterscheidet sich von der Sperre je IP');

    // Struktur: Wächter genau einmal, nach der Suche und vor dem Ausgleichs-Bind (REST-04) und vor dem Bind mit dem Passwort.
    $provider = (string) file_get_contents(ABSPATH . 'core/Auth/LDAP/LdapAuthProvider.php');
    $method = substr($provider, (int) strpos($provider, 'public function authenticate('));
    $method = substr($method, 0, (int) strpos($method, 'public function verifyLinkedPassword('));
    $search = strpos($method, '$this->findLdapUser(');
    $guard = strpos($method, '$beforeBind($dn)');
    $dummy = strpos($method, "if (\$dn === '') {");
    $bind = strpos($method, '->auth()->attempt($dn');
    T::check($search !== false && $guard !== false && $dummy !== false && $bind !== false && $search < $guard && $guard < $dummy && $dummy < $bind, 'authenticate(): Suche, Wächter, Ausgleichs-Bind, Bind mit Passwort in dieser Reihenfolge');
    T::same(1, substr_count($method, '$beforeBind('), 'Wächter wird genau einmal aufgerufen');

    $auth = (string) file_get_contents(ABSPATH . 'core/Auth.php');
    $start = (int) strpos($auth, 'public function loginViaLdap(');
    $ldap = substr($auth, $start, (int) strpos($auth, 'private function loginAccountKey(') - $start);
    $call = strpos($ldap, 'authenticateViaLdap(');
    T::check($call !== false && !str_contains(substr($ldap, 0, (int) $call), 'ldapFailureChainBlocks(') && !str_contains(substr($ldap, 0, (int) $call), 'ldapFailureAges('), 'loginViaLdap(): keine Sperrprüfung vor der Suche im Verzeichnis (sonst andere Antwortzeit für gesperrte unbekannte Namen)');
    T::check(str_contains($ldap, '$this->settleLdapAccountLock($ldapLockKey, $clientIp, $authManager->ldap()->lastFailure());'), 'loginViaLdap(): Eintrag nach dem Bind behalten, löschen oder zurücknehmen');
});

T::run('AP-01 / 01.2: IP-Grenze des Passwort-Logins ohne Wettlauf (TMP-AP01-2)', static function (): void {
    // Gemessen auf MariaDB: 30 gleichzeitige Fehlversuche einer IP führten 9 Passwortprüfungen aus (Grenze 5), weil alle
    // Anfragen vor dem ersten Eintrag zählten. Jetzt: Eintrag vor der Prüfung, Grenze + 1 mit eigenem Eintrag, Rücknahme
    // bei Abweisung und bei allem, was kein Fehlversuch ist.
    $auth = (string) file_get_contents(ABSPATH . 'core/Auth.php');
    $start = (int) strpos($auth, 'public function login(');
    $login = substr($auth, $start, (int) strpos($auth, 'private function loginWithReservedAttempt(') - $start);
    $inner = substr($auth, (int) strpos($auth, 'private function loginWithReservedAttempt('), 9000);
    $inner = substr($inner, 0, (int) strpos($inner, "\n    }\n"));

    $record = strpos($login, "Security::recordDbRateLimitAttempt(\$clientIp, 'login', \$username);");
    $check = strpos($login, "checkDbRateLimit(\$clientIp, 'login', \$maxLoginAttempts + 1, \$loginLockout)");
    $delegate = strpos($login, 'return $this->loginWithReservedAttempt($username, $password, $remember);');
    T::check($record !== false && $check !== false && $delegate !== false && $record < $check && $check < $delegate, 'login(): Eintrag vor der Limitprüfung, beides vor der Passwortprüfung');
    T::check(preg_match("/finally \\{\\s*if \\(!\\\$this->loginAttemptCounts\\) \\{\\s*Security::releaseDbRateLimitAttempt\\(\\\$clientIp, 'login', \\\$username\\);/", $login) === 1, 'login(): Eintrag wird zurückgenommen, wenn der Versuch kein Fehlversuch war (finally)');
    T::same(2, substr_count($login, "releaseDbRateLimitAttempt(\$clientIp, 'login', \$username)"), 'login(): Rücknahme nur bei Abweisung und im finally');
    T::same(2, substr_count($inner, '$this->loginAttemptCounts = true;'), 'nur unbekanntes Konto und falsches Passwort zählen als Fehlversuch');
    T::check(!str_contains($inner, 'checkDbRateLimit(') && !str_contains($inner, "'login', ") && !str_contains($auth, 'function logLoginAttempt('), 'kein zweiter, nachträglicher Eintrag nach der Passwortprüfung');
    T::check(strpos($inner, '$this->loginAttemptCounts = true;') < strpos($inner, "return 'Ungültige Anmeldedaten.';", (int) strpos($inner, 'if (!$user)')), 'Fehlversuch wird vor der Antwort markiert');
});

T::run('AP-01 / 01.1: Rollenwechsel erneuert die Sitzung und setzt die Höchstdauer der neuen Rolle durch (TMP-AP01-1)', static function (): void {
    $lifetimes = ['admin' => 8 * 3600, 'member' => 30 * 86400];
    $now = 2_000_000_000;
    $decide = static fn(string $sessionRole, string $currentRole, int $age): string
        => \CMS\Auth::sessionRoleDecision($sessionRole, $currentRole, $now - $age, $now, $lifetimes);

    T::same('keep', $decide('member', 'member', 10 * 86400), 'unveränderte Rolle: Sitzung bleibt');
    T::same('keep', $decide('admin', '', 60), 'Rolle des Kontos unbekannt: keine Entscheidung');
    T::same('rotate', $decide('member', 'admin', 3600), 'Beförderung innerhalb von 8 Stunden: neue Sitzungs-ID');
    T::same('expire', $decide('member', 'admin', 9 * 3600), 'Beförderung einer 9 Stunden alten Mitgliedssitzung: Sitzung endet (Admin-Höchstdauer)');
    T::same('rotate', $decide('admin', 'member', 9 * 3600), 'Rückstufung: neue Sitzungs-ID, Mitgliedsdauer gilt');
    T::same('rotate', $decide('member', 'moderator', 60), 'Wechsel zwischen Nicht-Admin-Rollen: neue Sitzungs-ID');
    T::same('expire', \CMS\Auth::sessionRoleDecision('member', 'admin', 0, $now, $lifetimes), 'fehlender Startzeitpunkt: Sitzung endet');

    // Die Entscheidung muss in der Sitzungsprüfung wirken: Rotation mit Löschung der alten ID, Rolle in der Sitzung nachgezogen.
    $source = (string) file_get_contents(ABSPATH . 'core/Auth.php');
    $start = strpos($source, 'private function checkSession(');
    $end = strpos($source, 'public static function sessionRoleDecision(');
    $body = $start !== false && $end !== false ? substr($source, $start, $end - $start) : '';
    T::check(str_contains($body, 'self::sessionRoleDecision($role, $currentRole, $sessionStart, time(), $this->getConfiguredSessionLifetimes())'), 'checkSession() vergleicht Sitzungsrolle und Kontorolle');
    $rotate = strpos($body, "if (\$roleDecision === 'rotate') {");
    $rotateBody = $rotate !== false ? substr($body, $rotate, 600) : '';
    $helper = strpos($source, 'public function rotateCurrentSession(');
    $helperBody = $helper !== false ? substr($source, $helper, 700) : '';
    T::check(str_contains($rotateBody, '$this->rotateCurrentSession();') && str_contains($helperBody, 'session_regenerate_id(true);') && str_contains($rotateBody, "\$_SESSION['user_role'] = \$currentRole;"), 'Rotation: neue ID (alte gelöscht) und neue Rolle in der Sitzung');
    T::check(preg_match("/if \\(\\\$roleDecision === 'expire'\\) \\{\\s*\\\$this->forceExpireSession\\(\\);\\s*return;/", $body) === 1, 'zu alte Sitzung für die neue Rolle wird beendet');
});

T::run('AP-01 / 01.5: Passkey-Antworten nur von der Origin der Website (TMP-AP01-4)', static function (): void {
    // Gemessen mit selbst signierten Antworten: Die Bibliothek nahm eine gültig signierte Anmeldung mit Origin
    // http://localhost:9999 an, weil sie nur den Host gegen die RP-ID prüft (Subdomains und andere Ports eingeschlossen).
    $adapter = \CMS\Auth\Passkey\WebAuthnAdapter::class;
    $client = static fn(string $origin): string => (string) json_encode(['type' => 'webauthn.get', 'challenge' => 'x', 'origin' => $origin]);

    T::same('https://example.test', $adapter::expectedOrigin('https://example.test/'), 'Origin ohne Pfad');
    T::same('https://example.test', $adapter::expectedOrigin('https://Example.TEST:443/cms'), 'Standardport und Großschreibung');
    T::same('http://localhost:8151', $adapter::expectedOrigin('http://localhost:8151'), 'eigener Port bleibt');
    T::check($adapter::isExpectedOrigin($client('https://example.test'), 'https://example.test/cms'), 'eigene Origin angenommen');
    foreach (['https://evil.example.test', 'https://example.test:8443', 'http://example.test', 'https://example.test.evil', 'https://evilexample.test', 'android:apk-key-hash:abc', ''] as $origin) {
        T::check(!$adapter::isExpectedOrigin($client($origin), 'https://example.test'), 'abgelehnt: ' . ($origin === '' ? '(leer)' : $origin));
    }
    T::check(!$adapter::isExpectedOrigin('kein json', 'https://example.test'), 'abgelehnt: kein JSON');

    $source = (string) file_get_contents(ABSPATH . 'core/Auth/Passkey/WebAuthnAdapter.php');
    foreach (['processCreate(' => 'Registrierung', 'processGet(' => 'Anmeldung'] as $call => $label) {
        $callPos = strpos($source, '$wa->' . $call);
        $checkPos = $callPos !== false ? strrpos(substr($source, 0, $callPos), 'if (!self::isExpectedOrigin($clientDataJSON, (string) SITE_URL)) {') : false;
        T::check($checkPos !== false && $callPos - $checkPos < 400, $label . ': Origin wird vor der Bibliothek geprüft');
    }
});

T::run('AP-01 / 01.7: LDAP-Verbindung mit der gebündelten LdapRecord-Fassung (TMP-AP01-5)', static function (): void {
    // Gemessen gegen einen isolierten OpenLDAP: Jede Verbindung scheiterte mit „Option use_ssl does not exist“,
    // weil die gebündelte LdapRecord-Fassung `use_ssl` nicht mehr kennt und `use_tls` dort ldaps:// bedeutet.
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'LdapRecord\\')) {
            $file = ABSPATH . 'assets/ldaprecord/' . str_replace('\\', '/', substr($class, 11)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
    $provider = \CMS\Auth\LDAP\LdapAuthProvider::class;
    T::same(['use_tls' => false, 'use_starttls' => true], $provider::transportOptions(false, true), 'Standard (LDAP_USE_TLS): StartTLS auf ldap://');
    T::same(['use_tls' => true, 'use_starttls' => false], $provider::transportOptions(true, true), 'LDAP_USE_SSL: ldaps://, kein zusätzliches StartTLS');
    T::same(['use_tls' => true, 'use_starttls' => false], $provider::transportOptions(true, false), 'nur LDAP_USE_SSL: ldaps://');
    T::same(['use_tls' => false, 'use_starttls' => false], $provider::transportOptions(false, false), 'beides aus: unverschlüsselt (ausdrücklich konfiguriert)');

    $base = ['hosts' => ['ldap.example.test'], 'port' => 389, 'base_dn' => 'dc=example,dc=test', 'username' => 'cn=svc', 'password' => 'x'];
    foreach ([[false, true], [true, false]] as [$ssl, $tls]) {
        try {
            new \LdapRecord\Configuration\DomainConfiguration($base + $provider::transportOptions($ssl, $tls));
            $accepted = true;
        } catch (\Throwable) {
            $accepted = false;
        }
        T::check($accepted, 'LdapRecord nimmt die Optionen an (ssl=' . var_export($ssl, true) . ', tls=' . var_export($tls, true) . ')');
    }

    $source = (string) file_get_contents(ABSPATH . 'core/Auth/LDAP/LdapAuthProvider.php');
    $start = strpos($source, 'private function getConnection(');
    $body = $start !== false ? substr($source, $start, 1200) : '';
    // Seit dem Zusammenführen mit AP-20 (TMP-AP20-3) baut connectionConfig() die Konfiguration samt Zeitlimit.
    $cfgStart = strpos($source, 'public static function connectionConfig(');
    $cfgBody = $cfgStart !== false ? substr($source, $cfgStart, 1400) : '';
    T::check(str_contains($body, 'new Connection(self::connectionConfig())') && str_contains($cfgBody, '] + self::transportOptions(') && !str_contains($cfgBody, "'use_ssl'") && !preg_match("/'use_(?:start)?tls'\\s*=>/", $cfgBody), 'getConnection() übergibt nur die Optionen aus transportOptions() (über connectionConfig())');
});

T::run('AP-01 / 01.7: LDAP-Abgleich übernimmt per E-Mail keine privilegierten Konten (TMP-AP01-6)', static function (): void {
    // Gemessen: Ein Verzeichniseintrag mit der Adresse des lokalen Admins wurde dessen Konto zugeordnet
    // (Anzeigename überschrieben, ldap_dn gesetzt); eine LDAP-Anmeldung hätte die Admin-Sitzung geöffnet.
    $provider = \CMS\Auth\LDAP\LdapAuthProvider::class;
    T::check($provider::mayAdoptByEmail('member', '', 'active', true), 'aktives Mitglied mit bestätigter Adresse ohne Zuordnung: Übernahme erlaubt');
    foreach (['admin', 'Admin ', 'editor', 'author', 'moderator'] as $role) {
        T::check(!$provider::mayAdoptByEmail($role, '', 'active', true), 'Rolle ' . trim($role) . ': keine Übernahme per E-Mail');
    }
    T::check(!$provider::mayAdoptByEmail('member', 'uid=andere,ou=people,dc=example,dc=test', 'active', true), 'Konto mit anderem DN: keine Übernahme');
    // Audit 4.3 REST-01: vorab registriertes Konto mit fremder Adresse (unbestätigt) bzw. inaktives Konto oder MFA-Zwang.
    T::check(!$provider::mayAdoptByEmail('member', '', 'active', false), 'Adresse nicht bestätigt: keine Übernahme');
    foreach (['inactive', 'pending', 'banned', ''] as $status) {
        T::check(!$provider::mayAdoptByEmail('member', '', $status, true), 'Status „' . $status . '“: keine Übernahme');
    }
    T::check(!$provider::mayAdoptByEmail('member', '', 'active', true, ['Member ']), 'Rolle mit MFA-Zwang: keine Übernahme');
    T::check($provider::mayAdoptByEmail('member', '', 'active', true, ['admin']), 'MFA-Zwang nur für andere Rollen: Übernahme erlaubt');

    $source = (string) file_get_contents(ABSPATH . 'core/Auth/LDAP/LdapAuthProvider.php');
    $guard = strpos($source, "if (\$existing !== null && \$existing['via'] === 'email'\n            && !self::mayAdoptByEmail(\$existing['role'], \$existing['ldap_dn'], \$existing['status'], self::emailVerified(\$existing['id']), self::mfaEnforcedRoles())) {");
    $update = strpos($source, 'UPDATE {$prefix}users SET display_name = ?');
    T::check($guard !== false && $update !== false && $guard < $update, 'Prüfung steht vor der Aktualisierung des lokalen Kontos');
    $skip = $guard !== false ? substr($source, $guard, 900) : '';
    T::check(str_contains($skip, "'action' => 'skipped'") && str_contains($skip, "'user_id' => null"), 'abgelehnte Übernahme liefert kein Konto');
});

T::run('AP-01 / 01.9: Registrierung im Wettlauf um eine Adresse antwortet wie bei belegter Adresse (TMP-AP01-8)', static function (): void {
    // Gemessen: Registrierung und Bestätigung einer Adressänderung gleichzeitig; in 3 von 6 Läufen lehnte der
    // eindeutige Index das Einfügen ab und die Registrierung meldete „Registrierung fehlgeschlagen.“ statt der
    // üblichen Antwort für belegte Adressen.
    $source = (string) file_get_contents(ABSPATH . 'core/Auth.php');
    $start = strpos($source, 'public function register(array $data)');
    $end = strpos($source, 'public function isEmailVerificationRequired(');
    $body = $start !== false && $end !== false ? substr($source, $start, $end - $start) : '';
    $insert = strpos($body, "\$userId = \$db->insert('users', [");
    $race = strpos($body, '$raceUserId = (int) $db->get_var(');
    $fail = strrpos($body, "return 'Registrierung fehlgeschlagen.';");
    T::check($insert !== false && $race !== false && $fail !== false && $insert < $race && $race < $fail, 'nach gescheitertem Einfügen wird die Adresse erneut geprüft');
    $raceBody = $race !== false ? substr($body, $race, 900) : '';
    T::check(preg_match('/notifyExistingAccountOfRegistration\(\$raceUserId, \$email\);\s*return true;/', $raceBody) === 1, 'belegte Adresse: Hinweis an den Inhaber, gleiche Antwort wie sonst');
    T::check(str_contains($raceBody, "return 'Benutzername bereits vergeben.';"), 'belegter Name: dieselbe Meldung wie bei der Vorprüfung');
});

T::run('Audit 4.3.6 AUTH-02: cms_device ist als Hilfscookie dokumentiert, nicht als Schutz gegen Session-Diebstahl', static function (): void {
    // Entscheidung (Audit 4.3.6, F8-3): Doku korrigieren, das Cookie wird nicht erzwungen. Ein gestohlenes Session-Cookie
    // ohne passendes `cms_device` bekommt ein neues ausgestellt; die Doku darf daraus keinen Schutz ableiten.
    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/core/SECURITY.md');
    T::check(!str_contains($doc, 'erschwert Session-Diebstahl'), 'SECURITY.md verspricht keinen Schutz vor Session-Diebstahl mehr');
    T::check(preg_match('/`cms_device`[^\n]*Hilfscookie für verzögerte Sitzungen[^\n]*\*\*keine\*\* Sitzungsbindung/', $doc) === 1, 'SECURITY.md beschreibt das Hilfscookie und schließt die Sitzungsbindung aus');
    T::check(!str_contains($doc, 'device binding'), 'englische Übersicht nennt keine Gerätebindung mehr');

    // Verhalten, das die Doku beschreibt: fehlendes oder ungültiges Cookie wird neu ausgestellt, die Sitzung läuft weiter.
    $source = (string) file_get_contents(ABSPATH . 'core/Auth.php');
    T::check(preg_match('/if \(!\$this->hasValidDeviceCookie\(\$userId\)\) \{\s*\$this->bindCurrentSessionToDeviceCookie\(\$userId\);\s*\}/', $source) === 1, 'checkSession stellt das Cookie neu aus statt abzumelden');
});
