<?php
/**
 * Hooks der Alarmierung (4.3.0): Webhook-Ereignis `alert.raised` und Admin-Hinweis für unbestätigte Alarme (W3.2),
 * Quellen mit Ereignis (W3.3, `Alerts\Sources\EventSources`). Die stündliche Zusammenfassung unterdrückter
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
use CMS\Services\Alerts\Sources\EventSources;

if (!defined('ABSPATH')) {
    exit;
}

final class AlertHooks
{
    public static function register(): void
    {
        Hooks::addFilter('cms_webhook_event', static function (mixed $events): mixed {
            if (is_array($events)) {
                $events[WebhookChannel::EVENT] = WebhookChannel::EVENT_LABEL;
            }

            return $events;
        });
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
