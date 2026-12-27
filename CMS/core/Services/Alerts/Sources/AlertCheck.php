<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Services\Alerts\AlertService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Prüfer für einen Zustand ohne eigenes Ereignis (4.3.0, W3.4). Läuft stündlich (`cms_cron_hourly`) und über
 * `cli.php alerts:check`, meldet mit `raise()` oder entwarnt mit `resolve()`. Nur zählende Abfragen.
 */
interface AlertCheck
{
    public const RAISED = 'raised';
    public const RESOLVED = 'resolved';
    /** Funktion nicht eingerichtet oder Zustand unbekannt: weder gemeldet noch entwarnt. */
    public const SKIPPED = 'skipped';
    /** Zustand liegt vor, die Wartezeit bis zur Meldung läuft noch. */
    public const WAITING = 'waiting';
    public const FAILED = 'failed';

    /** Kurzname für Protokoll und Ausgabe (`cron`, `backup`, `mail_queue`, `disk`, `schema`, seit 4.3.3 `locks`). */
    public function name(): string;

    /**
     * @return array<string, string> Schlüssel => {@see RAISED}, {@see RESOLVED}, {@see SKIPPED} oder {@see WAITING}
     */
    public function run(AlertService $alerts): array;
}
