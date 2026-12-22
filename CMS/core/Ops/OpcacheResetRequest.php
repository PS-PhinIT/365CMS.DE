<?php
declare(strict_types=1);

namespace CMS\Ops;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Marke und Ergebnis des OPcache-Resets im Webserver (4.3.2, Audit 4.3 OPS-06).
 *
 * `cli.php cache:opcache-reset` legt `<Sperrverzeichnis>/opcache-reset.request` an, weil die Konsole nur ihren eigenen
 * OPcache leeren könnte. Der erste Web-Request, der die Marke löschen kann, löst sie ein ({@see consume()}) und hält das
 * Ergebnis in `opcache-reset.result` fest; `status` zeigt es an (`opcache_reset_last`).
 *
 * Gründe: `reset` (geleert), `not_loaded` (OPcache im Webserver nicht geladen), `disabled` (`opcache.enable` aus) und
 * `refused` (`opcache_reset()` liefert false, etwa wegen `opcache.restrict_api`). Ohne OPcache gibt es keinen
 * veralteten Bytecode; nur `refused` gilt als Fehlschlag (`ok` false) und erzeugt in `status` eine Warnung.
 *
 * Die Marke wird auch bei einem Fehlschlag eingelöst: Die Ursache (Konfiguration) ändert sich nicht von Request zu
 * Request, ein erneuter Versuch bei jedem Aufruf brächte nichts. Teilen sich mehrere PHP-FPM-Pools oder Webserver ein
 * Sperrverzeichnis, leert nur der erste. Beide Dateien werden nie über einen symbolischen Link geschrieben (OPS-01).
 */
final class OpcacheResetRequest
{
    public const MARKER = 'opcache-reset.request';
    public const RESULT = 'opcache-reset.result';
    public const REASONS = ['reset', 'not_loaded', 'disabled', 'refused'];

    /** Gruppe darf schreiben und löschen: Webserver und Konsole laufen oft unter verschiedenen Benutzern einer Gruppe. */
    private const FILE_MODE = 0664;

    public static function markerPath(): string
    {
        return JobLock::directory() . DIRECTORY_SEPARATOR . self::MARKER;
    }

    public static function resultPath(): string
    {
        return JobLock::directory() . DIRECTORY_SEPARATOR . self::RESULT;
    }

    public static function pending(): bool
    {
        $path = self::markerPath();

        return is_file($path) && !is_link($path);
    }

    /**
     * Marke einlösen (Web-Request). Löschen zuerst: Bei parallelen Requests leert genau einer.
     *
     * @param (\Closure(): string)|null $reset liefert einen der REASONS (Test); Standard: OPcache dieses Prozesses
     * @return array{at: int, ok: bool, reason: string, sapi: string}|null null = keine Marke oder ein anderer Request war schneller
     */
    public static function consume(?\Closure $reset = null): ?array
    {
        $marker = self::markerPath();
        if (is_link($marker)) {
            @unlink($marker); // keine Marke der Konsole: nur den Link entfernen, das Ziel bleibt
            return null;
        }
        if (!is_file($marker) || !@unlink($marker)) {
            return null;
        }

        $reset ??= static function (): string {
            if (!function_exists('opcache_reset')) {
                return 'not_loaded';
            }
            if (!filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL)) {
                return 'disabled';
            }

            return @opcache_reset() ? 'reset' : 'refused';
        };
        try {
            $reason = (string) $reset();
        } catch (\Throwable) {
            $reason = 'refused';
        }
        if (!in_array($reason, self::REASONS, true)) {
            $reason = 'refused';
        }

        $result = ['at' => time(), 'ok' => $reason !== 'refused', 'reason' => $reason, 'sapi' => PHP_SAPI];
        // Ein Schreibfehler bleibt folgenlos: im Web-Bootstrap keine Ausnahme.
        self::writeFile(self::resultPath(), (string) json_encode($result, JSON_UNESCAPED_SLASHES));

        return $result;
    }

    /**
     * Letztes festgehaltenes Ergebnis; null, wenn keines vorliegt oder die Datei unbrauchbar ist.
     *
     * @return array{at: int, ok: bool, reason: string, sapi: string}|null
     */
    public static function lastResult(): ?array
    {
        $path = self::resultPath();
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path, false, null, 0, 4096), true);
        if (!is_array($data) || !is_int($data['at'] ?? null) || !is_bool($data['ok'] ?? null)
            || !in_array($data['reason'] ?? null, self::REASONS, true)) {
            return null;
        }

        return [
            'at' => $data['at'],
            'ok' => $data['ok'],
            'reason' => $data['reason'],
            'sapi' => is_string($data['sapi'] ?? null) ? substr((string) preg_replace('/[^a-z0-9-]+/', '', $data['sapi']), 0, 32) : '',
        ];
    }

    /** Altes Ergebnis entfernen, damit es nicht als Ergebnis einer neuen Marke gilt (Konsole). */
    public static function forgetResult(): void
    {
        @unlink(self::resultPath());
    }

    /** Marke für den nächsten Web-Request anlegen (Konsole). false = nicht anlegbar oder Symlink an ihrer Stelle. */
    public static function request(): bool
    {
        $directory = JobLock::directory();
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        self::forgetResult();

        return self::writeFile(self::markerPath(), (string) time());
    }

    public static function reasonText(string $reason): string
    {
        return match ($reason) {
            'reset' => 'OPcache geleert',
            'not_loaded' => 'OPcache ist im Webserver nicht geladen, nichts zu leeren',
            'disabled' => 'OPcache ist im Webserver ausgeschaltet, nichts zu leeren',
            default => 'opcache_reset() wurde abgelehnt, etwa durch opcache.restrict_api',
        };
    }

    /**
     * Schreibt Marke bzw. Ergebnis. Audit 4.3 OPS-01: Ein symbolischer Link, ein harter Link oder eine Nicht-Datei an der
     * Stelle wird nicht beschrieben; geprüft wird vor und nach dem Öffnen, geleert erst danach.
     */
    private static function writeFile(string $path, string $content): bool
    {
        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before !== false && ((int) $before['mode'] & 0170000) !== 0100000) {
            return false;
        }
        $handle = @fopen($path, 'c');
        if (!is_resource($handle)) {
            return false;
        }
        $opened = @fstat($handle);
        clearstatcache(true, $path);
        $current = @lstat($path);
        $safe = is_array($opened) && is_array($current)
            && ((int) $current['mode'] & 0170000) === 0100000
            && (DIRECTORY_SEPARATOR === '\\'
                || ((int) $opened['dev'] === (int) $current['dev'] && (int) $opened['ino'] === (int) $current['ino'] && (int) $opened['nlink'] === 1));
        $written = $safe && flock($handle, LOCK_EX)
            && ftruncate($handle, 0)
            && fwrite($handle, $content) === strlen($content);
        if ($safe) {
            fflush($handle);
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        if ($written && $before === false) {
            @chmod($path, self::FILE_MODE);
        }

        return $written;
    }
}
