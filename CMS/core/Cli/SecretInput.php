<?php
declare(strict_types=1);

namespace CMS\Cli;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Passwort für `--password-stdin` (4.3.0, W2.3): Passwörter nimmt die Konsole nie als Argument an (Prozessliste,
 * Shell-Verlauf). Ohne Terminal liest sie genau eine Zeile von STDIN; im Terminal fragt sie zweimal ohne Echo.
 * Nur das Zeilenende wird entfernt, Leerzeichen bleiben Teil des Passworts. Leer ist ein Benutzungsfehler.
 */
final class SecretInput
{
    /** Höchstlänge einer Zeile; längere Eingaben sind ein Benutzungsfehler. */
    public const MAX_BYTES = 4096;

    /**
     * @param resource|null $stdin
     * @throws UsageException
     */
    public static function read(?bool $terminal = null, $stdin = null): string
    {
        $stdin ??= defined('STDIN') ? STDIN : fopen('php://stdin', 'r');
        $terminal ??= function_exists('stream_isatty') && @stream_isatty($stdin);

        if (!$terminal) {
            return self::validated(self::line($stdin));
        }

        $first = self::hidden('Passwort: ', $stdin);
        $second = self::hidden('Passwort wiederholen: ', $stdin);
        if ($first !== $second) {
            throw new UsageException('password_mismatch', 'Die beiden Eingaben stimmen nicht überein; nichts geändert.');
        }

        return self::validated($first);
    }

    /** @param resource $stdin */
    private static function line($stdin): string
    {
        $line = fgets($stdin, self::MAX_BYTES + 2);
        if ($line === false) {
            return '';
        }
        if (strlen($line) > self::MAX_BYTES && !str_ends_with($line, "\n")) {
            throw new UsageException('invalid_value', 'Das Passwort ist zu lang (höchstens ' . self::MAX_BYTES . ' Bytes).');
        }

        return rtrim($line, "\r\n");
    }

    /** @param resource $stdin */
    private static function hidden(string $prompt, $stdin): string
    {
        fwrite(STDERR, $prompt);
        $echoOff = function_exists('shell_exec') && @shell_exec('stty -echo 2>/dev/null') !== false;
        try {
            return self::line($stdin);
        } finally {
            if ($echoOff) {
                @shell_exec('stty echo 2>/dev/null');
            }
            fwrite(STDERR, PHP_EOL);
        }
    }

    /** @throws UsageException */
    private static function validated(string $secret): string
    {
        if ($secret === '') {
            throw new UsageException('missing_value', 'Kein Passwort erhalten: --password-stdin liest eine Zeile von STDIN (z. B. aus einer Datei oder einem Passwortmanager).');
        }

        return $secret;
    }
}
