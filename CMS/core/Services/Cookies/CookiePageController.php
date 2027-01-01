<?php
/**
 * Aufruf der Seite „Cookies und Dienste“ (4.5.2): Kopfdaten, Vorschau der Verwaltung und Ausgabe über die Vorlage `page` des Themes.
 *
 * @package CMSv2\Core\Services\Cookies
 */

declare(strict_types=1);

namespace CMS\Services\Cookies;

use CMS\Auth;
use CMS\CacheManager;
use CMS\Services\CookieConsentService;
use CMS\Services\SEOService;
use CMS\ThemeManager;

if (!defined('ABSPATH')) {
    exit;
}

final class CookiePageController
{
    /** Zustand für die Vorschau, nur mit dem Recht `manage_settings` */
    public const PREVIEW_PARAMETER = 'cookie_preview';

    public static function render(): void
    {
        $preview = self::previewState();
        $page = CookieConsentService::getInstance()->getPublicConsentPage($preview);
        $state = (string) $page['consent_overview']['state'];
        if ($preview !== '') {
            CacheManager::instance()->sendResponseHeaders('private');
            if (!headers_sent()) {
                header('X-Robots-Tag: noindex, nofollow', true);
            }
            $page['title'] .= ' (' . CookieTexts::text('page.preview') . ')';
        }
        self::meta($page, $preview !== '');

        $level = ob_get_level();
        ob_start();
        try {
            ThemeManager::instance()->render('page', ['page' => $page]);
        } finally {
            $html = '';
            while (ob_get_level() > $level) {
                $html = (string) ob_get_clean() . $html;
            }
            echo CookiePageOutput::adapt($html, $state === CookieInventory::STATE_BANNER);
        }
    }

    private static function previewState(): string
    {
        $state = $_GET[self::PREVIEW_PARAMETER] ?? '';
        if (!is_string($state) || !in_array($state, CookieInventory::STATES, true) || !Auth::instance()->hasCapability('manage_settings')) {
            return '';
        }

        return $state;
    }

    /** @param array<string, mixed> $page */
    private static function meta(array $page, bool $preview): void
    {
        $seo = SEOService::getInstance();
        $siteTitle = defined('SITE_NAME') ? (string) SITE_NAME : '';
        $address = static fn (string $locale): string => rtrim((string) SITE_URL, '/') . CookiePage::path($locale);
        $locale = CookieTexts::urlLocale();
        // Weitere Inhaltssprachen zeigen den englischen Text; die Fassung für Suchmaschinen ist dann die englische.
        $own = in_array($locale, ['', 'de'], true) ? 'de' : 'en';
        $seo->setRequestMeta([
            'title' => $page['title'] . ($siteTitle !== '' ? ' ' . (trim($seo->getTitleSeparator()) ?: '|') . ' ' . $siteTitle : ''),
            'og_title' => $page['title'],
            'twitter_title' => $page['title'],
            'description' => $page['meta_description'],
            'canonical_url' => $address($own),
            'alternates' => ['de' => $address('de'), 'en' => $address('en')],
        ] + ($preview ? ['robots_index' => false, 'robots_follow' => false] : []));
    }
}
