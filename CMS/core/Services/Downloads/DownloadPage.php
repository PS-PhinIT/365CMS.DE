<?php
/**
 * Öffentliche Download-Seite (4.5.2, V45-DL): Schalter und Sichtbarkeit von Übersicht, Kategorien und Einzelseiten unter `/downloads`.
 *
 * Die Dateien selbst liefert weiter `/download/<slug>` nach der Zugriffsregel des einzelnen Downloads aus. Bei ausgeschalteter Seite
 * nennt keine öffentliche Ausgabe eine Adresse unter `/downloads`. Die frühere Plugin-Adresse `/downloads/file/<slug>` führt zur Datei
 * und gehört nicht zur Seite.
 *
 * @package CMSv2\Core\Services\Downloads
 */

declare(strict_types=1);

namespace CMS\Services\Downloads;

use CMS\Auth;
use CMS\CacheManager;
use CMS\Services\ContentLocalizationService;
use CMS\Services\FeedService;
use CMS\Services\Links\LinkCheckService;
use CMS\Services\Links\LinkTarget;
use CMS\Services\SEOService;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

final class DownloadPage
{
    public const PUBLIC = 'public';
    public const MEMBERS = 'members';
    public const VISIBILITIES = [self::PUBLIC, self::MEMBERS];

    /** Action nach dem Umschalten: `bool $enabled, string $visibility` */
    public const CHANGED_ACTION = 'cms_download_page_changed';

    public static function isEnabled(): bool
    {
        return (bool) self::setting('page_enabled');
    }

    /** @return string `public` oder `members` */
    public static function visibility(): string
    {
        return (string) self::setting('page_visibility');
    }

    /** Einzeln statt mit der ganzen Gruppe: Diese Werte lädt jede Anfrage schon mit, auch Weiterleitungen brauchen so keine weitere Abfrage. */
    private static function setting(string $key): mixed
    {
        try {
            $value = SettingsService::getInstance()->get(DownloadSettings::GROUP, $key);
        } catch (\Throwable) {
            $value = null;
        }

        return DownloadSettings::normalize($value !== null ? [$key => $value] : [])[$key];
    }

    /** Dürfen Suchmaschinen und Gäste die Seite sehen? */
    public static function isPublic(): bool
    {
        return self::isEnabled() && self::visibility() === self::PUBLIC;
    }

    /** Darf die aufrufende Person die Seite sehen? */
    public static function isOpen(): bool
    {
        return self::isEnabled() && (self::visibility() === self::PUBLIC || Auth::instance()->isLoggedIn());
    }

    /** Führt diese Adresse zur Übersicht, zu einer Kategorie oder zu einer Einzelseite, in welcher Sprache auch immer? */
    public static function owns(string $url): bool
    {
        $target = self::mentions($url) ? LinkCheckService::target($url) : null;
        if ($target === null || $target->kind !== LinkTarget::INTERNAL) {
            return false;
        }
        $path = rawurldecode((string) strtok($target->url, '?'));
        $path = (string) ContentLocalizationService::getInstance()->resolveRequestContext($path)['base_uri'];

        return preg_match('#^/downloads(?:/(?!file/)|$)#i', $path) === 1;
    }

    /** Vorprüfung ohne Abfrage: Kann die Adresse überhaupt dorthin führen? */
    private static function mentions(string $url): bool
    {
        return stripos(rawurldecode($url), 'downloads') !== false;
    }

    /**
     * Nimmt bei ausgeschalteter Seite Menüpunkte heraus, die dorthin führen. Unterpunkte mit anderem Ziel rücken an ihre Stelle.
     *
     * @param array<int|string, mixed> $items Menü aus `ThemeManager::getMenu()`
     * @return array<int|string, mixed>
     */
    public static function filterMenu(array $items): array
    {
        $changed = false;
        $result = [];
        foreach ($items as $key => $item) {
            if (!is_array($item)) {
                $result[$key] = $item;
                continue;
            }
            $children = is_array($item['children'] ?? null) ? self::filterMenu($item['children']) : null;
            $url = is_scalar($item['url'] ?? null) ? (string) $item['url'] : '';
            if (self::mentions($url) && !self::isEnabled() && self::owns($url)) {
                $changed = true;
                array_push($result, ...array_values($children ?? []));
                continue;
            }
            if ($children !== null && $children !== $item['children']) {
                $changed = true;
                $item['children'] = $children;
            }
            is_int($key) ? $result[] = $item : $result[$key] = $item;
        }

        return $changed ? $result : $items;
    }

    /**
     * Ist eine Weiterleitungsregel gerade unwirksam? Regeln nach Slug-Änderungen verrieten sonst, welche Einträge es gibt.
     */
    public static function hidesRedirect(string $path, string $target): bool
    {
        return self::mentions($target) && !self::isOpen() && self::owns($target) && (!self::isEnabled() || self::owns($path));
    }

    /** Gespeicherte Seiten, Feeds und Sitemaps verwerfen; sie nennen sonst weiter die alten Adressen. */
    public static function clearCaches(): void
    {
        CacheManager::instance()->clear();
        FeedService::invalidatePublicFeedCache();
        SEOService::getInstance()->invalidateSavedSitemaps();
    }
}
