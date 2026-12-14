<?php
/**
 * SMTP-Testserver der Suite `release-4.3.0` (4.3.0, W5.2): nimmt Mails ohne TLS und ohne Anmeldung an und legt jede als
 * `<dir>/<n>.eml` ab, dazu `<dir>/<n>.json` mit Umschlag (MAIL FROM, RCPT TO). Schreibt den Port auf STDOUT.
 *
 *   php TESTS/release-4.3.0/smtp-sink.php <dir>
 *
 * Mehrere Verbindungen nacheinander und gleichzeitig (stream_select); beendet sich mit dem Elternprozess (proc_terminate).
 */

declare(strict_types=1);

$dir = rtrim((string) ($argv[1] ?? ''), '/');
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "Verzeichnis fehlt\n");
    exit(2);
}
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, $errstr . "\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, strrpos($name, ':') + 1) . "\n");
fflush(STDOUT);

/** @var array<int, array{socket: resource, buffer: string, data: bool, from: string, to: list<string>, body: string}> $clients */
$clients = [];
$count = 0;
$send = static function ($socket, string $line): void {
    @fwrite($socket, $line . "\r\n");
};

while (true) {
    $read = [$server];
    foreach ($clients as $client) {
        $read[] = $client['socket'];
    }
    $write = $except = null;
    if (@stream_select($read, $write, $except, 60) === false) {
        break;
    }
    foreach ($read as $socket) {
        if ($socket === $server) {
            $accepted = @stream_socket_accept($server, 0);
            if ($accepted !== false) {
                $clients[(int) $accepted] = ['socket' => $accepted, 'buffer' => '', 'data' => false, 'from' => '', 'to' => [], 'body' => ''];
                $send($accepted, '220 smtp-sink.test ESMTP');
            }
            continue;
        }
        $id = (int) $socket;
        $chunk = @fread($socket, 65536);
        if ($chunk === false || ($chunk === '' && feof($socket))) {
            fclose($socket);
            unset($clients[$id]);
            continue;
        }
        $clients[$id]['buffer'] .= $chunk;
        while (($pos = strpos($clients[$id]['buffer'], "\r\n")) !== false) {
            $line = substr($clients[$id]['buffer'], 0, $pos);
            $clients[$id]['buffer'] = substr($clients[$id]['buffer'], $pos + 2);
            if ($clients[$id]['data']) {
                if ($line === '.') {
                    $count++;
                    file_put_contents($dir . '/' . $count . '.eml', $clients[$id]['body']);
                    file_put_contents($dir . '/' . $count . '.json', json_encode(['from' => $clients[$id]['from'], 'to' => $clients[$id]['to']]));
                    $clients[$id]['data'] = false;
                    $clients[$id]['body'] = '';
                    $clients[$id]['from'] = '';
                    $clients[$id]['to'] = [];
                    $send($socket, '250 2.0.0 Ok: queued as ' . $count);
                } else {
                    $clients[$id]['body'] .= (str_starts_with($line, '..') ? substr($line, 1) : $line) . "\r\n";
                }
                continue;
            }
            $verb = strtoupper(substr($line, 0, 4));
            if ($verb === 'EHLO') {
                $send($socket, '250-smtp-sink.test');
                $send($socket, '250-8BITMIME');
                $send($socket, '250 SIZE 10485760');
            } elseif ($verb === 'HELO') {
                $send($socket, '250 smtp-sink.test');
            } elseif ($verb === 'MAIL') {
                $clients[$id]['from'] = preg_match('/<([^>]*)>/', $line, $m) === 1 ? $m[1] : '';
                $send($socket, '250 2.1.0 Ok');
            } elseif ($verb === 'RCPT') {
                $clients[$id]['to'][] = preg_match('/<([^>]*)>/', $line, $m) === 1 ? $m[1] : '';
                $send($socket, '250 2.1.5 Ok');
            } elseif ($verb === 'DATA') {
                $clients[$id]['data'] = true;
                $send($socket, '354 End data with <CR><LF>.<CR><LF>');
            } elseif ($verb === 'RSET') {
                $clients[$id]['from'] = '';
                $clients[$id]['to'] = [];
                $send($socket, '250 2.0.0 Ok');
            } elseif ($verb === 'NOOP') {
                $send($socket, '250 2.0.0 Ok');
            } elseif ($verb === 'QUIT') {
                $send($socket, '221 2.0.0 Bye');
                fclose($socket);
                unset($clients[$id]);
                continue 2;
            } else {
                $send($socket, '502 5.5.2 Command not recognized');
            }
        }
    }
}
