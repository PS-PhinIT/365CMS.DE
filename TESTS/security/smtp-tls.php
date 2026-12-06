<?php
/**
 * Audit 4.2.0 (AP-16, Punkt 16.1): Mit „TLS“ (STARTTLS) im Mail-Setup verlangt der SMTP-Versand eine verschlüsselte
 * Verbindung. Ein Angreifer in der Leitung darf das nicht aushebeln, indem er EHLO ablehnt (Rückfall auf HELO ohne TLS)
 * oder hinter die STARTTLS-Antwort eigene Daten schiebt. Beides lief mit symfony/mailer bis 8.1.11 durch.
 * Ohne Datenbank: ein kleiner Schein-SMTP-Server läuft als eigener PHP-Prozess auf 127.0.0.1.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

/**
 * Startet einen SMTP-Server, der eine Verbindung annimmt und nach $mode antwortet.
 *
 * @return array{0: resource, 1: int}|null Prozess und Port, null wenn kein Kindprozess möglich ist
 */
$cmsSmtpFakeServer = static function (string $mode): ?array {
    if (!function_exists('proc_open')) {
        return null;
    }

    $script = <<<'PHP'
        <?php
        $mode = $argv[1];
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) { exit(1); }
        echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
        fflush(STDOUT);
        $client = @stream_socket_accept($server, 10);
        if ($client === false) { exit(0); }
        stream_set_timeout($client, 5);
        fwrite($client, "220 fake.test ESMTP\r\n");
        while (($line = fgets($client)) !== false) {
            $cmd = strtoupper(substr(trim($line), 0, 8));
            if (str_starts_with($cmd, 'EHLO')) {
                // reject: EHLO abgelehnt, damit der Client auf HELO ausweicht; starttls: STARTTLS anbieten
                fwrite($client, $mode === 'reject' ? "502 not implemented\r\n" : "250-fake.test\r\n250 STARTTLS\r\n");
            } elseif (str_starts_with($cmd, 'HELO')) {
                fwrite($client, "250 fake.test\r\n");
            } elseif (str_starts_with($cmd, 'STARTTLS')) {
                // Antwort und eingeschobene Daten in einem Paket, vor dem TLS-Handshake
                fwrite($client, "220 go ahead\r\n250 injected\r\n");
                usleep(300000);
                break;
            } elseif (str_starts_with($cmd, 'QUIT')) {
                fwrite($client, "221 bye\r\n");
                break;
            } else {
                fwrite($client, "250 ok\r\n");
            }
        }
        fclose($client);
        PHP;

    $file = tempnam(sys_get_temp_dir(), 'cms-smtp-');
    if ($file === false) {
        return null;
    }
    file_put_contents($file, $script);
    $process = proc_open([PHP_BINARY, $file, $mode], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
    if (!is_resource($process)) {
        @unlink($file);

        return null;
    }
    stream_set_timeout($pipes[1], 5);
    $port = (int) trim((string) fgets($pipes[1]));
    fclose($pipes[1]);
    register_shutdown_function(static fn () => @unlink($file));

    return $port > 0 ? [$process, $port] : null;
};

/**
 * Baut den Transport wie MailService mit Verschlüsselung „tls“ und versucht den Verbindungsaufbau.
 */
$cmsSmtpStart = static function (int $port): ?\Throwable {
    $service = (new ReflectionClass(\CMS\Services\MailService::class))->newInstanceWithoutConstructor();
    $create = new ReflectionMethod(\CMS\Services\MailService::class, 'createTransport');
    $transport = $create->invoke($service, [
        'smtp_host' => '127.0.0.1', 'smtp_port' => $port, 'smtp_encryption' => 'tls',
        'smtp_username' => '', 'smtp_password' => '', 'auth_mode' => 'password',
    ]);
    $transport->getStream()->setTimeout(5);
    try {
        $transport->start();
        $transport->stop();
    } catch (\Throwable $e) {
        return $e;
    }

    return null;
};

T::run('AP-16 / 16.1: SMTP mit „TLS“ fällt bei abgelehntem EHLO nicht unverschlüsselt auf HELO zurück', static function () use ($cmsSmtpFakeServer, $cmsSmtpStart): void {
    require_once ABSPATH . 'assets/autoload.php';
    if (!defined('SITE_URL')) {
        define('SITE_URL', 'https://example.test');
    }
    $server = $cmsSmtpFakeServer('reject');
    if ($server === null) {
        T::info('smtp-tls: kein Kindprozess möglich, übersprungen');

        return;
    }
    [$process, $port] = $server;
    $error = $cmsSmtpStart($port);
    proc_close($process);

    T::check($error instanceof \Symfony\Component\Mailer\Exception\TransportExceptionInterface, 'Verbindungsaufbau wird abgebrochen', $error === null ? 'Verbindung ohne TLS aufgebaut' : get_class($error));
    T::check($error !== null && str_contains($error->getMessage(), 'TLS required'), 'Grund: TLS verlangt', $error?->getMessage() ?? '');
});

T::run('AP-16 / 16.1: SMTP mit „TLS“ verwirft eingeschobene Daten nach der STARTTLS-Antwort', static function () use ($cmsSmtpFakeServer, $cmsSmtpStart): void {
    require_once ABSPATH . 'assets/autoload.php';
    $server = $cmsSmtpFakeServer('starttls');
    if ($server === null) {
        T::info('smtp-tls: kein Kindprozess möglich, übersprungen');

        return;
    }
    [$process, $port] = $server;
    $error = $cmsSmtpStart($port);
    proc_close($process);

    T::check($error !== null && str_contains($error->getMessage(), 'unexpected data before the TLS handshake'), 'eingeschobene Daten vor dem Handshake werden erkannt', $error?->getMessage() ?? 'kein Fehler');
});
