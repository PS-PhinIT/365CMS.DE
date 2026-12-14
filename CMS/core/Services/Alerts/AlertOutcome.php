<?php
declare(strict_types=1);

namespace CMS\Services\Alerts;

if (!defined('ABSPATH')) {
    exit;
}

/** Ergebnis von `AlertService::raise()` (4.3.0, W3.1). */
enum AlertOutcome: string
{
    /** Zustellung beansprucht und an die Kanäle gegeben (auch wenn ein Kanal scheiterte). */
    case Delivered = 'delivered';
    /** Im Cooldown: nur gezählt (`suppressed_count`), Zusammenfassung später über `flushSuppressed()`. */
    case Suppressed = 'suppressed';
    /** Ungültig, verschachtelt (Hook ruft `raise()`) oder interner Fehler; protokolliert im Kanal `alerts`. */
    case Rejected = 'rejected';
}
