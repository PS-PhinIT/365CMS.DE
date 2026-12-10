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
    T::check(str_contains($rotateBody, 'session_regenerate_id(true);') && str_contains($rotateBody, "\$_SESSION['user_role'] = \$currentRole;"), 'Rotation: neue ID (alte gelöscht) und neue Rolle in der Sitzung');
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
