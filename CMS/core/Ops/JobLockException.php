<?php
declare(strict_types=1);

namespace CMS\Ops;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sperrverzeichnis oder Sperrdatei nicht anlegbar (Code `lock_unavailable`). Eine belegte Sperre ist kein Fehler:
 * `JobLock::acquire()` gibt dann `null` zurück.
 *
 * Audit 4.3 OPS-01 (4.3.3): reason() nennt den Grund für Logs und Tests: `lock_unavailable` oder `lock_dir_insecure`
 * (Sperrverzeichnis für alle beschreibbar); Aufrufer melden weiterhin CODE. advice() liefert den Hinweis für die
 * Meldung an Admin und Konsole, damit ein unsicheres Verzeichnis nicht als „Schreibrechte prüfen“ erscheint.
 */
final class JobLockException extends \RuntimeException
{
    public const CODE = 'lock_unavailable';
    public const REASON_DIR_INSECURE = 'lock_dir_insecure';

    public function __construct(string $message, private readonly string $path, private readonly string $reason = self::CODE)
    {
        parent::__construct($message);
    }

    /** Pfad der Datei oder des Verzeichnisses, das nicht geöffnet werden konnte (nur für Logs). */
    public function path(): string
    {
        return $this->path;
    }

    /** Grund: `lock_unavailable` oder seit 4.3.3 `lock_dir_insecure`. */
    public function reason(): string
    {
        return $this->reason;
    }

    /** Hinweis für Meldungen (ohne Pfad): was der Betreiber tun soll. */
    public function advice(): string
    {
        if ($this->reason === self::REASON_DIR_INSECURE) {
            return 'Das Sperrverzeichnis ist für alle beschreibbar und wird deshalb nicht verwendet: chmod o-w <Verzeichnis> (0775 bzw. 2775) oder in config/app.php CMS_LOCK_ALLOW_WORLD_WRITABLE setzen; Details: php CMS/cli.php check.';
        }

        return 'Schreibrechte im Sperrverzeichnis prüfen (php CMS/cli.php check).';
    }
}
