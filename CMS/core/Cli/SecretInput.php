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
 *
 * Audit 4.3 CLI-11: Im Terminal schaltet `stty` Echo und Signale (ISIG) vor dem ersten Prompt ab und macht Strg+C zum
 * Zeilenende; danach stellt `stty <gesichert>` den vorherigen Zustand exakt wieder her. Strg+C bricht so mit
 * `input_aborted` ab, ohne ein stummes Terminal zu hinterlassen. Lässt sich das Echo nicht abschalten (kein stty,
 * proc_open gesperrt, Windows, kein Terminal), endet die Eingabe mit `echo_unavailable`, bevor etwas gelesen wird.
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
            return self::validated(self::line($stdin, false));
        }

        $saved = self::stty(['-g'], $stdin);
        if ($saved === null || preg_match('/^[\w:=.-]+$/', $saved) !== 1 || self::stty(['-echo', '-isig', 'eol', '^C'], $stdin) === null) {
            if ($saved !== null && preg_match('/^[\w:=.-]+$/', $saved) === 1) {
                self::stty([$saved], $stdin);
            }
            throw new UsageException('echo_unavailable', 'Im Terminal lässt sich das Echo nicht abschalten (stty fehlt oder proc_open ist gesperrt); nichts geändert. Das Passwort über eine Umleitung übergeben, z. B. --password-stdin < datei oder printf \'%s\n\' "$PASSWORT" | … --password-stdin.');
        }
        try {
            $first = self::hidden('Passwort: ', $stdin);
            $second = self::hidden('Passwort wiederholen: ', $stdin);
        } finally {
            self::stty([$saved], $stdin);
        }
        if ($first !== $second) {
            throw new UsageException('password_mismatch', 'Die beiden Eingaben stimmen nicht überein; nichts geändert.');
        }

        return self::validated($first);
    }

    /**
     * Eine Zeile lesen. Im Terminal mit fread: Ein kanonisches TTY liefert über STDIN bzw. php://stdin genau eine Zeile,
     * die mit \n oder (nach `eol ^C`) mit Strg+C endet; fgets würde nach Strg+C weiter auf \n warten. Das gilt nur für
     * STDIN/php://stdin (kein gieriges Lesen), nicht für einen mit fopen('/dev/tty') geöffneten Stream.
     *
     * @param resource $stdin
     */
    private static function line($stdin, bool $terminal): string
    {
        $line = $terminal ? fread($stdin, self::MAX_BYTES + 2) : fgets($stdin, self::MAX_BYTES + 2);
        if ($line === false || $line === '') {
            return '';
        }
        if (strlen($line) > self::MAX_BYTES && !str_ends_with($line, "\n")) {
            throw new UsageException('invalid_value', 'Das Passwort ist zu lang (höchstens ' . self::MAX_BYTES . ' Bytes).');
        }

        return rtrim($line, "\r\n");
    }

    /**
     * @param resource $stdin
     * @throws UsageException
     */
    private static function hidden(string $prompt, $stdin): string
    {
        fwrite(STDERR, $prompt);
        try {
            $line = self::line($stdin, true);
        } finally {
            fwrite(STDERR, PHP_EOL);
        }
        if (str_contains($line, "\x03")) {
            throw new UsageException('input_aborted', 'Eingabe abgebrochen (Strg+C); nichts geändert.');
        }

        return $line;
    }

    /**
     * `stty` auf genau dem gelesenen Stream ausführen (ohne Shell); Ausgabe bei Erfolg, sonst null (kein proc_open,
     * kein stty, kein Terminal, etwa php://memory oder Windows).
     *
     * @param list<string> $args
     * @param resource $stdin
     */
    private static function stty(array $args, $stdin): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $process = @proc_open(['stty', ...$args], [0 => $stdin, 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process) === 0 ? trim($out) : null;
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
