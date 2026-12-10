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
