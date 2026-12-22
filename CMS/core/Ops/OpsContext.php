<?php
declare(strict_types=1);

namespace CMS\Ops;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Herkunft eines Betriebslaufs (4.3, W1.4): Quelle (`cli`, `cron`, `admin`, `web`), OS-Benutzer und Befehl.
 *
 * Konsole und Cron setzen den Kontext für die Dauer eines Laufs mit {@see activate()} und stellen den vorherigen mit
 * {@see restore()} wieder her. Solange ein Kontext aktiv ist, ergänzt `AuditLogger::log()` die Metadaten um `source`,
 * `os_user` und `command` ({@see mergeAuditMetadata()}); Werte des Aufrufers haben Vorrang. Ohne aktiven Kontext
 * (normale Web- und Admin-Requests) bleiben Audit-Einträge unverändert.
 */
final class OpsContext
{
    public const SOURCES = ['cli', 'cron', 'admin', 'web'];

    /** OS-Benutzer, wenn er ohne PHP-Erweiterung posix nicht ermittelbar ist (Audit 4.3 CLI-08). */
    public const UNKNOWN_USER = 'unknown';

    private static ?self $active = null;

    public readonly string $command;
    public readonly string $osUser;

    public function __construct(public readonly string $source, string $command = '', string $osUser = '')
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException('Unbekannte Quelle: ' . $source);
        }
        $this->command = self::clean($command, 200);
        $this->osUser = self::clean($osUser, 64);
    }

    /** Kontext für einen Konsolen- oder Cron-Prozess, mit dem OS-Benutzer des Prozesses. */
    public static function forProcess(string $source, string $command): self
    {
        return new self($source, $command, self::detectOsUser());
    }

    /** Setzt den aktiven Kontext und gibt den vorherigen zurück (für {@see restore()}). */
    public static function activate(self $context): ?self
    {
        $previous = self::$active;
        self::$active = $context;

        return $previous;
    }

    public static function restore(?self $previous): void
    {
        self::$active = $previous;
    }

    public static function active(): ?self
    {
        return self::$active;
    }

    /**
     * Ergänzt Audit-Metadaten um den aktiven Kontext; vorhandene Schlüssel bleiben unverändert.
     *
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public static function mergeAuditMetadata(array $metadata): array
    {
        return self::$active === null ? $metadata : $metadata + self::$active->auditMetadata();
    }

    /** @return array<string, string> */
    public function auditMetadata(): array
    {
        return array_filter(['source' => $this->source, 'os_user' => $this->osUser, 'command' => $this->command], static fn (string $value): bool => $value !== '');
    }

    /**
     * Effektive Benutzerkennung des Prozesses: aus der PHP-Erweiterung posix, sonst unter Linux aus `/proc/self/status`
     * (Zeile `Uid:`, zweites Feld). Audit 4.3 CLI-08: So greift die root-Sperre auch auf Linux-Hosts ohne posix, ohne
     * dort jeden Aufruf auf `--allow-root` umzustellen. null, wenn nicht ermittelbar.
     *
     * @param string $procStatus anderer Pfad als `/proc/self/status` (nur für Tests)
     */
    public static function effectiveUid(string $procStatus = '/proc/self/status'): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        if (PHP_OS_FAMILY !== 'Linux' || !is_file($procStatus) || !is_readable($procStatus)) {
            return null;
        }
        $status = @file_get_contents($procStatus, false, null, 0, 8192);
        if (!is_string($status) || preg_match('/^Uid:\s+\d+\s+(\d+)\b/m', $status, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }

    /**
     * Name des effektiven OS-Benutzers (POSIX); sonst `unknown`. Audit 4.3 CLI-08: get_current_user() nennt den Besitzer
     * des Skripts, nicht den ausführenden Benutzer, und wird deshalb nicht mehr verwendet.
     */
    public static function detectOsUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $entry = posix_getpwuid(posix_geteuid());
            if (is_array($entry) && is_string($entry['name'] ?? null) && $entry['name'] !== '') {
                return $entry['name'];
            }
        }

        return self::UNKNOWN_USER;
    }

    private static function clean(string $value, int $maxLength): string
    {
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
    }
}
