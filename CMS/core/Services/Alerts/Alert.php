<?php
declare(strict_types=1);

namespace CMS\Services\Alerts;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Ein gemeldeter Zustand (4.3.0, W3.1). Der Konstruktor prüft nichts und wirft nie; geprüft und normalisiert wird in
 * `AlertService::raise()`, das ungültige Alarme mit `AlertOutcome::Rejected` ablehnt.
 *
 * - `key`: stabiler Bezeichner, `^[a-z][a-z0-9_]*\.[a-z0-9_]+(?::[a-z0-9_.-]{1,60})?$`, höchstens 120 Zeichen
 *   (z. B. `cron.failed:daily`); gleiche Ursache = gleicher Schlüssel.
 * - `source`: `cron`, `backup`, `offsite`, `update`, `schema`, `mail_queue`, `security`, `webhook`, `system`,
 *   `payment`, `downloads` oder `plugin:<slug>`.
 * - `severity`: `info`, `warning`, `error`, `critical`.
 * - `title`: eine Zeile, höchstens 150 Zeichen, ohne Personenbezug; `message`: Klartext, höchstens 2 000 Zeichen.
 * - `context`: Skalare und Listen davon (Tiefe 2, höchstens 20 Schlüssel); Ausnahmen nur über `exceptionContext()`.
 */
final class Alert
{
    /** @param array<string, mixed> $context */
    public function __construct(
        public readonly string $key,
        public readonly string $source,
        public readonly string $severity,
        public readonly string $title,
        public readonly string $message,
        public readonly array $context = [],
    ) {
    }

    /**
     * Kontext für eine Ausnahme: nur Klassenname und ein fester Fehlercode, nie `getMessage()` (Meldungen können SQL,
     * Pfade oder Daten enthalten).
     *
     * @return array{exception: string, error_code: string}
     */
    public static function exceptionContext(\Throwable $e, string $errorCode): array
    {
        $code = strtolower((string) preg_replace('/[^a-z0-9_.-]+/i', '_', $errorCode));

        return ['exception' => $e::class, 'error_code' => $code !== '' ? substr($code, 0, 60) : 'unknown'];
    }
}
