<?php
/**
 * Hooks der Seite „Cookies und Dienste“ (4.5.2): Sitemap und die Prüfung, ob unter `/cookies` inzwischen etwas Eigenes liegt.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Auth;
use CMS\Hooks;
use CMS\Services\Cookies\CookiePage;

if (!defined('ABSPATH')) {
    exit;
}

final class CookieHooks
{
    /** Danach kann sich geändert haben, was unter `/cookies` liegt. */
    private const ADDRESS_HOOKS = ['cms_after_post_save', 'cms_after_page_save', 'post_deleted', 'page_deleted', 'cms_after_translation_save', 'cms_content_type_saved', 'cms_content_type_deleted'];

    public static function register(): void
    {
        Hooks::addFilter('cms_sitemap_entries', static function (mixed $entries = []): mixed {
            if (!is_array($entries)) {
                return $entries;
            }
            foreach (['de', 'en'] as $locale) {
                $entries[] = ['url' => CookiePage::path($locale), 'changefreq' => 'monthly', 'priority' => 0.2];
            }

            return $entries;
        });
        // In der Verwaltung prüft nur das Ende der Anfrage, sonst kostet eine Sammelaktion die Abfragen je Inhalt.
        $deferred = defined('CMS_MODE') && CMS_MODE === 'admin' && !in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD', 'OPTIONS'], true);
        $changed = false;
        foreach (self::ADDRESS_HOOKS as $hook) {
            Hooks::addAction($hook, static function () use ($deferred, &$changed): void {
                if ($deferred) {
                    $changed = true;
                    return;
                }
                CookiePage::refresh();
            }, 88);
        }
        foreach (['plugin_activated', 'plugin_deactivated', 'cms_cron_daily'] as $hook) {
            Hooks::addAction($hook, static function (): void {
                CookiePage::refresh(true);
            }, 88);
        }
        // Hub-Sites, Weiterleitungen und die Startseiten-Adresse haben keinen eigenen Hook, sie ändern sich nur in der Verwaltung.
        if ($deferred) {
            register_shutdown_function(static function () use (&$changed): void {
                try {
                    $status = http_response_code();
                    if ($changed || (($status === false || $status < 400) && Auth::isLoggedIn())) {
                        CookiePage::refresh();
                    }
                } catch (\Throwable) {
                    // Die Adresse prüft auch der nächste Aufruf von /cookies.
                }
            });
        }
    }
}
