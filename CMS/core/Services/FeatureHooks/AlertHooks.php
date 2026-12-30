<?php
/**
 * Hooks der Alarmierung (4.3.0): Webhook-Ereignis `alert.raised` und Admin-Hinweis für unbestätigte Alarme (W3.2),
 * Quellen mit Ereignis (W3.3, `Alerts\Sources\EventSources`), Prüfung von `cron.stale` bei Admin-Aufrufen (W3.4) und
 * Entwarnung der Plugin-Alarme beim Deaktivieren oder Löschen eines Plugins (W3.7). Die stündliche Zusammenfassung unterdrückter
 * Wiederholungen und der Sicherheits-Scan hängen in `Bootstrap` an `cms_cron_hourly`.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Database;
use CMS\Hooks;
use CMS\PluginGuard;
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
    /**
     * Entwarnungstext, wenn `PluginManager::loadPlugins()` ein Plugin selbst deaktiviert (Startdatei fehlt; Audit 4.3
     * ALERT-05).
     */
    public const PLUGIN_AUTO_DISABLED = 'Plugin automatisch deaktiviert; offene Alarme des Plugins entwarnt.';
    /** Entwarnungstext, wenn der Fehlerschutz ein Plugin nach einem Ladefehler pausiert (4.4.3, V50-56). */
    public const PLUGIN_PAUSED = 'Plugin nach einem Ladefehler pausiert; offene Alarme des Plugins entwarnt.';
    /** Plugin-Ereignis → Entwarnungstext (W3.7). */
    public const PLUGIN_LIFECYCLE = [
        'plugin_deactivated' => 'Plugin deaktiviert; offene Alarme des Plugins entwarnt.',
        'plugin_deleted' => 'Plugin gelöscht; offene Alarme des Plugins entwarnt.',
    ];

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
        // W3.7: Ein deaktiviertes oder gelöschtes Plugin meldet nichts mehr; seine offenen Alarme bleiben nicht stehen.
        // 4.4.3: Eine neue Fassung bekommt eine neue Chance; stürzt sie ab, pausiert der Fehlerschutz wieder.
        Hooks::addAction('cms_update_installed', static function (mixed $type = '', mixed $name = ''): void {
            if ($type === 'plugin' && is_string($name) && isset(PluginGuard::paused()[strtolower($name)])) {
                PluginGuard::resume(strtolower($name), 'updated');
            }
        });
        foreach (self::PLUGIN_LIFECYCLE as $action => $message) {
            Hooks::addAction($action, static function (mixed $slug) use ($message): void {
                self::resolvePlugin($slug, $message);
            });
        }
    }

    /** Entwarnt die offenen Alarme der Quelle `plugin:<slug>`; Anzahl, 0 vor v28 oder bei ungültigem Slug. */
    public static function resolvePlugin(mixed $slug, string $message, ?AlertService $alerts = null): int
    {
        if (!is_string($slug)) {
            return 0;
        }
        try {
            // Vor v28 fehlt alert_state; ohne die Prüfung liefe nur eine scheiternde Abfrage mit Log-Eintrag.
            $alerts ??= AlertService::instance();

            return $alerts->available() ? $alerts->resolveSource('plugin:' . strtolower($slug), $message) : 0;
        } catch (\Throwable) {
            // Deaktivieren und Löschen dürfen an der Entwarnung nicht scheitern.
            return 0;
        }
    }
}
