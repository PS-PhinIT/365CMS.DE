<?php
/**
 * Hooks der Alarmierung (4.3.0): Webhook-Ereignis `alert.raised` und Admin-Hinweis für unbestätigte Alarme (W3.2),
 * Quellen mit Ereignis (W3.3, `Alerts\Sources\EventSources`) und Prüfung von `cron.stale` bei Admin-Aufrufen (W3.4). Die stündliche Zusammenfassung unterdrückter
 * Wiederholungen und der Sicherheits-Scan hängen in `Bootstrap` an `cms_cron_hourly`.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Database;
use CMS\Hooks;
use CMS\Services\AdminNoticeService;
use CMS\Services\Alerts\Channels\AdminNoticeChannel;
use CMS\Services\Alerts\Channels\WebhookChannel;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\Sources\CronStaleCheck;
use CMS\Services\Alerts\Sources\EventSources;

if (!defined('ABSPATH')) {
    exit;
}

final class AlertHooks
{
    /** Hinweis-Prüfung, die bei Admin-Aufrufen `cron.stale` prüft (W3.4); liefert selbst nie einen Hinweis. */
    public const CRON_STALE_CHECK_NAME = 'Alarme: Cron-Ausfall';

    public static function register(): void
    {
        Hooks::addFilter('cms_webhook_event', static function (mixed $events): mixed {
            if (is_array($events)) {
                $events[WebhookChannel::EVENT] = WebhookChannel::EVENT_LABEL;
            }

            return $events;
        });
        // Steht der Cron, läuft auch sein stündlicher Prüfer nicht: Admin-Aufrufe prüfen `cron.stale` mit (mit dem
        // Hinweis-Cache höchstens alle 5 min), vor dem Hinweis „Alarme“, damit ein neuer Alarm gleich erscheint.
        AdminNoticeService::registerCheck(
            self::CRON_STALE_CHECK_NAME,
            static function (): ?array {
                try {
                    $alerts = AlertService::instance();
                    if ($alerts->available()) {
                        CronStaleCheck::create()->run($alerts);
                    }
                } catch (\Throwable) {
                    // Die Hinweisliste darf an der Prüfung nicht scheitern.
                }

                return null;
            }
        );
        AdminNoticeService::registerCheck(
            AdminNoticeChannel::CHECK_NAME,
            static function (): ?array {
                try {
                    return AdminNoticeChannel::notice(Database::instance());
                } catch (\Throwable) {
                    // Tabelle fehlt (Datenbank-Update auf v28 steht aus); darauf weist der Hinweis zum Schema hin.
                    return null;
                }
            }
        );
        EventSources::register();
    }
}
