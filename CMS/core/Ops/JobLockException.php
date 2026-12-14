<?php
declare(strict_types=1);

namespace CMS\Ops;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sperrverzeichnis oder Sperrdatei nicht anlegbar (Code `lock_unavailable`). Eine belegte Sperre ist kein Fehler:
 * `JobLock::acquire()` gibt dann `null` zurück.
 */
final class JobLockException extends \RuntimeException
{
    public const CODE = 'lock_unavailable';

    public function __construct(string $message, private readonly string $path)
    {
        parent::__construct($message);
    }

    /** Pfad der Datei oder des Verzeichnisses, das nicht geöffnet werden konnte (nur für Logs). */
    public function path(): string
    {
        return $this->path;
    }
}
