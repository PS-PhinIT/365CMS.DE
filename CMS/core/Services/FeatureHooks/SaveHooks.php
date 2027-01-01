<?php
/**
 * Meldet gespeicherte Änderungen an die Folgeaktionen (4.5.1).
 *
 * Aufgerufen wird nach dem Schreiben. Jeder Callback läuft einzeln abgesichert: Scheitert einer, laufen die übrigen weiter,
 * und das Speichern gilt weiter als gelungen.
 *
 * @package CMSv2\Core\Services\FeatureHooks
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;

if (!defined('ABSPATH')) {
    exit;
}

final class SaveHooks
{
    public static function fire(string $hook, mixed ...$args): void
    {
        Hooks::doActionIsolated($hook, static function (\Throwable $e) use ($hook): void {
            Logger::instance()->withChannel('hooks')->warning('Folgeaktion nach dem Speichern fehlgeschlagen.', ['hook' => $hook, 'exception' => $e->getMessage()]);
        }, ...$args);
    }
}
