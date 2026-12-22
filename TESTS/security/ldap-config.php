<?php
/**
 * Audit 4.2.0 (AP-20, Punkt 20.5, TMP-AP20-3): LDAP-Verbindung aus den Konstanten `LDAP_*`.
 *
 * LdapRecord 3 kennt nur `use_tls` (ldaps) und `use_starttls`; der frühere Schlüssel `use_ssl` ließ jeden LDAP-Test und
 * jede Erstsynchronisierung mit „Option use_ssl does not exist“ scheitern. Ohne `LDAP_OPT_TIMEOUT` wartete StartTLS
 * (Standard) auf einen Server, der die Verbindung annimmt und nicht antwortet, bis dieser die Verbindung schließt.
 * Die Konstanten gelten prozessweit, deshalb laufen beide Prüfungen in Kindprozessen. Die Hänge-Prüfung braucht die
 * PHP-Erweiterung ldap (geladen oder mit `-d extension=ldap` ladbar), sonst Hinweis. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

/**
 * Startet ein PHP-Skript als Kindprozess und liefert [Ausgabe, Sekunden]; nach $limit Sekunden wird es beendet.
 *
 * @param list<string> $args
 * @return array{0: string, 1: float}|null
 */
$cmsLdapChild = static function (string $script, array $args, array $phpOptions, float $limit): ?array {
    if (!function_exists('proc_open')) {
        return null;
    }
    $file = tempnam(sys_get_temp_dir(), 'cms-ldap-');
    if ($file === false) {
        return null;
    }
    file_put_contents($file, $script);
    $start = microtime(true);
    $process = proc_open(array_merge([PHP_BINARY], $phpOptions, [$file], $args), [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
    if (!is_resource($process)) {
        @unlink($file);

        return null;
    }
    stream_set_blocking($pipes[1], false);
    $output = '';
    while (true) {
        $output .= (string) stream_get_contents($pipes[1]);
        if (!proc_get_status($process)['running']) {
            $output .= (string) stream_get_contents($pipes[1]);
            break;
        }
        if (microtime(true) - $start > $limit) {
            proc_terminate($process, 9);
            break;
        }
        usleep(50000);
    }
    fclose($pipes[1]);
    proc_close($process);
    @unlink($file);

    return [$output, microtime(true) - $start];
};

$cmsLdapChildScript = static function (string $body): string {
    $abspath = var_export(dirname(__DIR__, 2) . '/CMS/', true);

    return <<<PHP
        <?php
        declare(strict_types=1);
        define('ABSPATH', {$abspath});
        [\$port, \$ssl, \$tls] = [(int) \$argv[1], \$argv[2] === '1', \$argv[3] === '1'];
        define('LDAP_HOST', '127.0.0.1');
        define('LDAP_PORT', \$port);
        define('LDAP_BASE_DN', 'dc=lab,dc=example');
        define('LDAP_USERNAME', 'cn=svc,dc=lab,dc=example');
        define('LDAP_PASSWORD', 'lab-ldap-passwort');
        define('LDAP_USE_SSL', \$ssl);
        define('LDAP_USE_TLS', \$tls);
        if (isset(\$argv[4])) { define('LDAP_TIMEOUT', (int) \$argv[4]); }
        require ABSPATH . 'core/autoload.php';
        {$body}
        PHP;
};

T::run('AP-20 / 20.5: LDAP-Konfiguration passt zu LdapRecord (ldaps, StartTLS, Zeitlimit)', static function () use ($cmsLdapChild, $cmsLdapChildScript): void {
    // Private getConnection() gibt es vor und nach der Korrektur; so bleibt die Prüfung als Gegenprobe lauffähig.
    $script = $cmsLdapChildScript(<<<'PHP'
        try {
            $provider = (new ReflectionClass(\CMS\Auth\LDAP\LdapAuthProvider::class))->newInstanceWithoutConstructor();
            $connection = (new ReflectionMethod($provider, 'getConnection'))->invoke($provider);
            $c = $connection->getConfiguration();
            echo json_encode(['ok' => true, 'use_tls' => $c->get('use_tls'), 'use_starttls' => $c->get('use_starttls'), 'timeout' => $c->get('timeout'), 'port' => $c->get('port'), 'options' => $c->get('options')]);
        } catch (\Throwable $e) {
            echo json_encode(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()]);
        }
        PHP);
    $cases = [
        'StartTLS (Vorgabe)' => [['389', '0', '1'], ['use_tls' => false, 'use_starttls' => true]],
        'ldaps' => [['636', '1', '1'], ['use_tls' => true, 'use_starttls' => false]],
        'unverschlüsselt' => [['389', '0', '0'], ['use_tls' => false, 'use_starttls' => false]],
    ];
    foreach ($cases as $label => [$args, $expected]) {
        $run = $cmsLdapChild($script, $args, [], 30.0);
        if ($run === null) {
            T::info('proc_open nicht verfügbar: Prüfung übersprungen');

            return;
        }
        $data = json_decode($run[0], true);
        $data = is_array($data) ? $data : ['ok' => false, 'error' => $run[0]];
        T::check(($data['ok'] ?? false) === true, $label . ': LdapRecord nimmt die Konfiguration an', (string) ($data['error'] ?? ''));
        if (($data['ok'] ?? false) !== true) {
            continue;
        }
        T::same($expected, ['use_tls' => $data['use_tls'], 'use_starttls' => $data['use_starttls']], $label . ': Verschlüsselungsart');
        T::same(\CMS\Auth\LDAP\LdapAuthProvider::DEFAULT_TIMEOUT, $data['timeout'], $label . ': Zeitlimit für den Verbindungsaufbau');
    }
});

T::run('AP-20 / 20.5: LDAP-Test hängt nicht an einem Server, der annimmt und schweigt', static function () use ($cmsLdapChild, $cmsLdapChildScript): void {
    $probe = $cmsLdapChild('<?php echo extension_loaded("ldap") ? "1" : "0";', [], extension_loaded('ldap') ? [] : ['-d', 'extension=ldap'], 15.0);
    if ($probe === null || trim($probe[0]) !== '1') {
        T::info('PHP-Erweiterung ldap nicht verfügbar: Hänge-Prüfung übersprungen');

        return;
    }
    $silent = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($silent === false) {
        T::info('Kein lokaler Port: Hänge-Prüfung übersprungen');

        return;
    }
    $port = (string) parse_url('tcp://' . stream_socket_get_name($silent, false), PHP_URL_PORT);
    // Der Kernel nimmt Verbindungen in die Warteschlange an, ohne dass accept() läuft: der Server schweigt.
    $script = $cmsLdapChildScript('$r = \CMS\Auth\LDAP\LdapAuthProvider::instance()->testConnection(); echo json_encode($r, JSON_UNESCAPED_UNICODE);');
    $options = extension_loaded('ldap') ? [] : ['-d', 'extension=ldap'];
    foreach (['StartTLS' => ['0', '1'], 'ldaps' => ['1', '1']] as $label => [$ssl, $tls]) {
        $run = $cmsLdapChild($script, [$port, $ssl, $tls, '2'], $options, 25.0);
        if ($run === null) {
            T::info('proc_open nicht verfügbar: Prüfung übersprungen');
            break;
        }
        $data = json_decode($run[0], true);
        T::check(is_array($data) && ($data['success'] ?? null) === false, $label . ': testConnection() meldet einen Fehler statt zu hängen', $run[0] === '' ? 'Kindprozess nach 25 s beendet' : mb_substr($run[0], 0, 200));
        T::check($run[1] < 15.0, $label . ': Ende innerhalb des Zeitlimits (LDAP_TIMEOUT = 2 s)', sprintf('%.1f s', $run[1]));
        T::check(!str_contains($run[0], 'lab-ldap-passwort'), $label . ': Fehlermeldung ohne Bind-Passwort');
    }
    fclose($silent);
});

/**
 * Audit 4.3 REST-04/REST-05: Kindprozess mit einem LdapRecord-Ersatz, der Binds zählt und kein Netz braucht. Ohne PHP-Erweiterung
 * ldap setzt das Skript die wenigen LDAP_*-Konstanten selbst, die LdapRecord beim Aufbau der Verbindung und der Suche liest.
 * `$guard` ist PHP-Quelltext für den Wächter von authenticate() (`null` = ohne). Ausgabe je Fall: Ergebnis, Grund
 * (lastFailure), die gebundenen DNs und die DNs, die der Wächter gesehen hat.
 */
$cmsLdapCountingScript = static function (string $guard) use ($cmsLdapChildScript): string {
    $constants = <<<'PHP'
        foreach (['LDAP_DEREF_NEVER' => 0, 'LDAP_OPT_PROTOCOL_VERSION' => 17, 'LDAP_OPT_REFERRALS' => 8, 'LDAP_OPT_NETWORK_TIMEOUT' => 20485,
            'LDAP_OPT_ERROR_STRING' => 50, 'LDAP_OPT_DIAGNOSTIC_MESSAGE' => 50, 'LDAP_OPT_SERVER_CONTROLS' => 18, 'LDAP_ESCAPE_FILTER' => 1,
            'LDAP_ESCAPE_DN' => 2, 'LDAP_CONTROL_PAGEDRESULTS' => '1.2.840.113556.1.4.319'] as $name => $value) {
            defined($name) || define($name, $value);
        }
        PHP;

    return str_replace('__GUARD__', $guard, $cmsLdapChildScript($constants . "\n" . <<<'PHP'
        final class CountingLdap extends \LdapRecord\Ldap
        {
            public array $binds = [];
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
        $out = [];
        foreach (['niemand' => ['niemand', 'falsch'], 'alice_falsch' => ['alice', 'falsch'], 'alice_richtig' => ['alice', 'richtig']] as $case => [$user, $password]) {
            $fake->binds = [];
            $seen = [];
            $guard = __GUARD__;
            $result = $guard === null ? $provider->authenticate($user, $password) : $provider->authenticate($user, $password, $guard);
            $out[$case] = ['result' => $result === null ? null : 'user', 'reason' => $provider->lastFailure(), 'binds' => $fake->binds, 'seen' => $seen];
        }
        echo json_encode($out);
        PHP));
};

T::run('Audit 4.3 REST-04: unbekannter Name bindet so oft wie ein falsches Passwort', static function () use ($cmsLdapChild, $cmsLdapCountingScript): void {
    $run = $cmsLdapChild($cmsLdapCountingScript('null'), ['389', '0', '0'], [], 20.0);
    if ($run === null) {
        T::info('proc_open nicht verfügbar: Bind-Zählung übersprungen');

        return;
    }
    $data = json_decode($run[0], true);
    T::check(is_array($data) && isset($data['niemand'], $data['alice_falsch'], $data['alice_richtig']), 'Kindprozess liefert alle drei Fälle', mb_substr($run[0], 0, 300));
    if (!is_array($data) || !isset($data['niemand'], $data['alice_falsch'], $data['alice_richtig'])) {
        return;
    }
    T::same(count($data['alice_falsch']['binds']), count($data['niemand']['binds']), 'unbekannter Name: gleich viele Binds wie falsches Passwort', T::export($data['niemand']['binds']));
    T::same('credentials', $data['niemand']['reason'], 'unbekannter Name bleibt Fehlversuch (credentials)');
    T::same('cn=365cms-timing-dummy,dc=lab,dc=example', $data['niemand']['binds'][1] ?? null, 'Ausgleichs-Bind mit festem DN ohne Eintrag');
    T::same('cn=svc,dc=lab,dc=example', end($data['niemand']['binds']), 'danach wieder als Dienstkonto gebunden');
    T::same(null, $data['niemand']['result'], 'unbekannter Name: kein Ergebnis');
    T::same(['credentials', 'user', ''], [$data['alice_falsch']['reason'], $data['alice_richtig']['result'], $data['alice_richtig']['reason']], 'Gegenprobe: falsches Passwort abgewiesen, richtiges angemeldet');
});

T::run('Audit 4.3 REST-05: gesperrtes Verzeichniskonto bindet nicht, bekannt und unbekannt gleich', static function () use ($cmsLdapChild, $cmsLdapCountingScript): void {
    $guard = 'function (string $dn) use (&$seen): bool { $seen[] = $dn; return false; }';
    $run = $cmsLdapChild($cmsLdapCountingScript($guard), ['389', '0', '0'], [], 20.0);
    if ($run === null) {
        T::info('proc_open nicht verfügbar: Bind-Zählung übersprungen');

        return;
    }
    $data = json_decode($run[0], true);
    T::check(is_array($data) && isset($data['niemand'], $data['alice_richtig']), 'Kindprozess liefert die Fälle', mb_substr($run[0], 0, 300));
    if (!is_array($data) || !isset($data['niemand'], $data['alice_richtig'])) {
        return;
    }
    $service = ['cn=svc,dc=lab,dc=example'];
    T::same([$service, $service, $service], [$data['niemand']['binds'], $data['alice_falsch']['binds'], $data['alice_richtig']['binds']], 'gesperrt: nur der Dienstkonto-Bind, kein Ausgleichs-Bind und kein Bind mit dem Passwort');
    T::same(['locked', 'locked'], [$data['niemand']['reason'], $data['alice_richtig']['reason']], 'Grund locked, auch mit richtigem Passwort');
    T::same([[''], ['uid=alice,ou=people,dc=lab,dc=example']], [$data['niemand']['seen'], $data['alice_richtig']['seen']], 'Wächter genau einmal, mit dem DN (leer bei unbekanntem Namen)');
});
