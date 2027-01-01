<?php
/**
 * Release-Pakete (4.5.1): fällige Pakete veröffentlichen und Folgeaktionen nachholen, die ein Abbruch offen gelassen hat.
 *
 * Ein Paket je Cron-Lauf. Ist die Hauptsperre des Cron belegt, laufen diese Hooks nicht; das Paket erscheint im nächsten freien Lauf.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\Releases\ReleaseRunner;
use CMS\Services\Content\Releases\ReleaseService;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentReleaseHooks
{
    /** Pakete je Lauf, deren Folgeaktionen nachgeholt werden. */
    private const PER_RUN = 5;
    /** Hat dieser Cron-Lauf schon ein Paket bearbeitet? Die Mail-Warteschlange läuft vor den stündlichen Aufgaben. */
    private static bool $ran = false;

    public static function register(): void
    {
        Hooks::addAction('cms_cron_mail_queue', static function (): void {
            self::$ran = self::guarded(static fn (ReleaseRunner $runner): int => $runner->runDue()) > 0;
        });
        Hooks::addAction('cms_cron_hourly', static function (): void {
            [$ran, self::$ran] = [self::$ran, false];
            // Höchstens ein Paket je Lauf, damit die übrigen Aufgaben drankommen.
            if (!$ran) {
                self::guarded(static fn (ReleaseRunner $runner): int => $runner->runDue());
            }
            self::guarded(static function (ReleaseRunner $runner): int {
                $done = $runner->catchUp(self::PER_RUN);
                $runner->reportGivenUp();

                return $done;
            });
        });
    }

    /** @param \Closure(ReleaseRunner): int $work */
    private static function guarded(\Closure $work): int
    {
        if (!ReleaseService::isUsed()) {
            return 0;
        }
        try {
            return $work(new ReleaseRunner(Database::instance()));
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.releases')->warning('Release-Pakete konnten im Cron nicht bearbeitet werden.', ['exception' => $e->getMessage()]);

            return 0;
        }
    }
}
