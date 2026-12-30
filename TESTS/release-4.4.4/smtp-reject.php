<?php
/**
 * SMTP-Gegenstelle für `TESTS/release-4.4.4`: nimmt Verbindungen an und beantwortet den Befehl RCPT mit der Zeile aus <datei>.
 * Gibt den Port aus, schreibt je Empfängerversuch eine Zeile nach <datei>.log.
 */

declare(strict_types=1);

$file = (string) ($argv[1] ?? '');
$server = stream_socket_server('tcp://127.0.0.1:0');
$name = (string) stream_socket_get_name($server, false);
echo substr($name, (int) strrpos($name, ':') + 1), "\n";
while (($client = @stream_socket_accept($server, 120)) !== false) {
    fwrite($client, "220 reject.test ESMTP\r\n");
    while (($line = fgets($client)) !== false) {
        $verb = strtoupper(substr($line, 0, 4));
        if ($verb === 'RCPT') {
            file_put_contents($file . '.log', $line, FILE_APPEND);
        }
        fwrite($client, match ($verb) {
            'EHLO' => "250-reject.test\r\n250 SIZE 10485760\r\n",
            'RCPT' => trim((string) file_get_contents($file)) . "\r\n",
            'QUIT' => "221 Bye\r\n",
            default => "250 Ok\r\n",
        });
        if ($verb === 'QUIT') {
            break;
        }
    }
    fclose($client);
}
