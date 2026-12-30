<?php
/**
 * SMTP-Gegenstelle für `teile/nachtrag.php`: lehnt den Absender `formulare@…` und Empfänger der Domain `relay.test` ab, nimmt sonst
 * alles an. Gibt den Port aus.
 */

declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0');
$name = (string) stream_socket_get_name($server, false);
echo substr($name, (int) strrpos($name, ':') + 1), "\n";
while (($client = @stream_socket_accept($server, 120)) !== false) {
    fwrite($client, "220 test ESMTP\r\n");
    $data = false;
    while (($line = fgets($client)) !== false) {
        if ($data) {
            if (rtrim($line) === '.') {
                $data = false;
                fwrite($client, "250 Ok\r\n");
            }
            continue;
        }
        $verb = strtoupper(substr($line, 0, 4));
        $data = $verb === 'DATA';
        fwrite($client, match (true) {
            $verb === 'MAIL' && str_contains($line, 'formulare@') => "550 5.7.60 SMTP; Client does not have permissions to send as this sender\r\n",
            $verb === 'RCPT' && str_contains($line, '@relay.test') => "554 5.7.1 Relay access denied\r\n",
            $verb === 'EHLO' => "250-test\r\n250 SIZE 10485760\r\n",
            $verb === 'DATA' => "354 go\r\n",
            $verb === 'QUIT' => "221 Bye\r\n",
            default => "250 Ok\r\n",
        });
        if ($verb === 'QUIT') {
            break;
        }
    }
    fclose($client);
}
