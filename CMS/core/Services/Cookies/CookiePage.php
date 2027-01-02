<?php
/**
 * Adresse der Seite „Cookies und Dienste“ (4.5.2, D45-85): `/cookies`, frühere Adressen leiten dorthin um.
 *
 * Liegt unter `/cookies` in irgendeiner Sprache schon etwas Eigenes (Seite, Beitrag, Hub-Site, Weiterleitung, Startseiten-Adresse oder
 * die Route eines Plugins), bleibt es dort, und die Seite gilt in allen Sprachen weiter unter `/cookie-einstellungen`. Ob das so ist,
 * prüft der Router bei Aufrufen dieser Adressen; Links in Seitenfuß, Banner, Menüs und Sitemap lesen das gespeicherte Ergebnis.
 *
 * @package CMSv2\Core\Services\Cookies
 */

declare(strict_types=1);

namespace CMS\Services\Cookies;

use CMS\CacheManager;
use CMS\Database;
use CMS\Logger;
use CMS\PageManager;
use CMS\Router;
use CMS\Routing\ContentVisibility;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\OptionStore;
use CMS\Services\PermalinkService;
use CMS\Services\RedirectService;
use CMS\Services\SEOService;
use CMS\Services\SiteTable\SiteTableSql;

if (!defined('ABSPATH')) {
    exit;
}

final class CookiePage
{
    public const PATH = '/cookies';
    /** Frühere Adresse; gilt weiter, solange `/cookies` belegt ist. */
    public const OLD_PATH = '/cookie-einstellungen';
    /** So hieß die englische Adresse in Links mancher Themes; eine Seite gab es dort nie. */
    public const ALIAS_PATH = '/cookie-settings';

    /** JSON der Belegung oder `-`, wenn `/cookies` frei ist */
    public const OPTION = 'cookie_page_conflict';

    /** @var array<string, array{type: string, title: string, url: string}|null> Ergebnis je Adresse in dieser Anfrage */
    private static array $found = [];

    /** Gültige Adresse ohne Sprachkürzel. */
    public static function basePath(): string
    {
        return self::conflict() === null ? self::PATH : self::OLD_PATH;
    }

    /** Gültige Adresse in einer Sprache, z. B. `/en/cookies`. */
    public static function path(string $locale = 'de'): string
    {
        return ContentLocalizationService::getInstance()->buildLocalizedPath(self::basePath(), $locale);
    }

    /** Führt dieser Pfad ohne Sprachkürzel zur Cookie-Seite? */
    public static function owns(string $basePath): bool
    {
        $basePath = '/' . trim($basePath, '/');

        return in_array($basePath, [self::OLD_PATH, self::ALIAS_PATH], true) || ($basePath === self::PATH && self::conflict() === null);
    }

    /** Zeigt dieser Link auf die Cookie-Seite, in welcher Sprache und unter welcher ihrer Adressen auch immer? */
    public static function isLink(string $url): bool
    {
        return self::linkLocale($url) !== null;
    }

    /**
     * Menüpunkte mit einer früheren Adresse auf die gültige umstellen, damit Besucher nicht über die Weiterleitung gehen.
     *
     * @param array<int|string, mixed> $items Menü aus `ThemeManager::getMenu()`
     * @return array<int|string, mixed>
     */
    public static function updateMenu(array $items): array
    {
        foreach ($items as $key => $item) {
            if (!is_array($item)) {
                continue;
            }
            $url = is_string($item['url'] ?? null) ? $item['url'] : '';
            if (($locale = self::linkLocale($url)) !== null) {
                $items[$key]['url'] = self::path($locale) . substr($url, strcspn($url, '?#'));
            }
            if (is_array($item['children'] ?? null)) {
                $items[$key]['children'] = self::updateMenu($item['children']);
            }
        }

        return $items;
    }

    /** Sprache eines Links auf die Cookie-Seite; null = führt woanders hin. */
    private static function linkLocale(string $url): ?string
    {
        // Vorprüfung ohne weitere Arbeit, weil Menüs auf jeder Seite stehen.
        if (stripos($url, 'cookie') === false) {
            return null;
        }
        $site = rtrim((string) SITE_URL, '/');
        $path = $site !== '' && str_starts_with($url, $site . '/') ? substr($url, strlen($site)) : $url;
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }
        $context = ContentLocalizationService::getInstance()->resolveRequestContext(substr($path, 0, strcspn($path, '?#')));

        return self::owns((string) $context['base_uri']) ? (string) $context['locale'] : null;
    }

    /**
     * Was belegt `/cookies`? Ohne Abfrage aus der gespeicherten Einstellung; fehlt sie noch, wird einmal geprüft.
     *
     * @return array{type: string, title: string, url: string}|null `type`: page, post, hub, redirect, landing oder route; `url` in der Verwaltung, sonst ''
     */
    public static function conflict(): ?array
    {
        $stored = OptionStore::getInstance()->get(self::OPTION);

        return $stored === null || $stored === '' ? self::refresh() : self::decode($stored);
    }

    /**
     * Prüft die Belegung und speichert sie, wenn sie sich geändert hat. Dann verfallen auch Sitemaps und gespeicherte Seiten.
     *
     * @param bool $routes auch Routen der Plugins prüfen (baut einen zweiten Router auf)
     * @return array{type: string, title: string, url: string}|null
     */
    public static function refresh(bool $routes = false): ?array
    {
        self::$found = [];
        $stored = OptionStore::getInstance()->get(self::OPTION);
        $before = self::decode((string) $stored);
        try {
            $conflict = self::detect(self::PATH);
            // Nur die Routen selbst sagen, ob das Plugin noch da ist.
            if ($conflict === null && ($routes || ($before['type'] ?? '') === 'route')) {
                $conflict = Router::forLookup()->isYieldingRoute(self::PATH) ? null : self::row('route');
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('cookies')->warning('Belegung von /cookies konnte nicht geprüft werden.', ['exception' => $e]);

            return $before;
        }
        self::store($conflict, $before, $stored === null);

        return $conflict;
    }

    /**
     * Gehört diese Adresse in der laufenden Anfrage zu etwas anderem? Fragt der Router, bevor er die eigene Seite zeigt. Anders als
     * conflict() zählt hier auch ein Entwurf, den die angemeldete Person in der Vorschau sehen darf.
     */
    public static function isTaken(string $basePath): bool
    {
        try {
            if (!array_key_exists($basePath, self::$found)) {
                self::$found[$basePath] = self::detect($basePath);
                if ($basePath === self::PATH) {
                    $stored = OptionStore::getInstance()->get(self::OPTION);
                    $before = self::decode((string) $stored);
                    if (self::$found[$basePath] !== null || ($before['type'] ?? '') !== 'route') {
                        self::store(self::$found[$basePath], $before, $stored === null);
                    }
                }
            }
            if (self::$found[$basePath] !== null) {
                return true;
            }
            $locale = (string) (Router::instance()->getRequestContext()['locale'] ?? 'de');
            $page = PageManager::instance()->storedPageBySlug(trim($basePath, '/'), $locale);

            return $page !== null && ContentVisibility::decide($page, 'manage_pages') === ContentVisibility::PREVIEW;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Hat ein Plugin die Route übernommen? Der Router meldet das, sobald es geschieht. */
    public static function takenByRoute(): void
    {
        $stored = OptionStore::getInstance()->get(self::OPTION);
        $before = self::decode((string) $stored);
        if ($before === null) {
            self::store(self::row('route'), $before, $stored === null);
        }
    }

    /**
     * Was liegt unter einer Adresse ohne Sprachkürzel, in irgendeiner Sprache? Ohne Routen der Plugins. Auch für andere Seiten des Cores.
     *
     * @return array{type: string, title: string, url: string}|null wie conflict(), ohne `route`
     */
    public static function occupant(string $path): ?array
    {
        return self::detect($path);
    }

    /** @return array{type: string, title: string, url: string}|null */
    private static function detect(string $path): ?array
    {
        $slug = trim($path, '/');
        $localization = ContentLocalizationService::getInstance();
        $locales = ['de', ...$localization->getContentLocales()];
        $host = (string) parse_url((string) SITE_URL, PHP_URL_HOST);
        foreach ($locales as $locale) {
            $source = $localization->buildLocalizedPath($path, $locale);
            $rule = RedirectService::getInstance()->findRedirect($source, $host, false);
            if ($rule !== null) {
                return self::row('redirect', $source . ' → ' . $rule['target_url'], '/admin/redirect-manager');
            }
        }
        if (trim((string) (OptionStore::getInstance()->get('landing_slug') ?? ''), '/') === $slug) {
            return self::row('landing', '', '/admin/landing-page');
        }

        $db = Database::instance();
        $hub = $db->get_row("SELECT id, table_name FROM {$db->getPrefix()}site_tables WHERE table_slug = ? AND " . SiteTableSql::IS_HUB . ' AND trashed_at IS NULL LIMIT 1', [$slug]);
        if ($hub !== null) {
            return self::row('hub', (string) $hub->table_name, '/admin/hub-sites?action=edit&id=' . (int) $hub->id);
        }
        $pages = PageManager::instance();
        foreach ($locales as $locale) {
            $page = $pages->storedPageBySlug($slug, $locale);
            if ($page !== null && ((string) ($page['status'] ?? '') === 'private' || \cms_post_is_publicly_visible($page)) && $pages->pageMatchesLocaleAvailability($page, $locale)) {
                return self::row('page', (string) ($page['title'] ?? ''), '/admin/pages?action=edit&id=' . (int) $page['id']);
            }
        }

        return PermalinkService::getInstance()->usesSlugOnlyStructure() ? self::post($slug, $locales) : null;
    }

    /**
     * Beitrag direkt unter der Adresse; das geht nur, wenn Beiträge keinen Ordner im Pfad haben.
     *
     * @param list<string> $locales
     * @return array{type: string, title: string, url: string}|null
     */
    private static function post(string $slug, array $locales): ?array
    {
        $db = Database::instance();
        $english = DraftFields::english('slug');
        $ids = [];
        foreach ($locales as $locale) {
            $ids[] = LocaleRegistry::isTableLocale($locale) ? (int) TranslationRepository::getInstance()->findIdBySlug('post', $slug, $locale) : 0;
        }
        $rows = $db->get_results(
            "SELECT p.id, p.title, p.status, p.published_at FROM {$db->getPrefix()}posts p WHERE (p.slug = ? OR p.{$english} = ? OR p.id IN ("
                . implode(',', $ids) . ")) AND p.status IN ('published', 'private') ORDER BY p.id LIMIT 20",
            [$slug, $slug]
        ) ?: [];
        foreach ($rows as $row) {
            if ((string) $row->status === 'private' || \cms_post_is_publicly_visible((array) $row)) {
                return self::row('post', (string) $row->title, '/admin/posts?action=edit&id=' . (int) $row->id);
            }
        }

        return null;
    }

    /** @return array{type: string, title: string, url: string} */
    private static function row(string $type, string $title = '', string $url = ''): array
    {
        return ['type' => $type, 'title' => mb_substr(trim($title), 0, 200), 'url' => $url];
    }

    /** @return array{type: string, title: string, url: string}|null */
    private static function decode(string $stored): ?array
    {
        $row = json_decode($stored, true);

        return is_array($row) && is_string($row['type'] ?? null) ? self::row($row['type'], (string) ($row['title'] ?? ''), (string) ($row['url'] ?? '')) : null;
    }

    /**
     * @param array{type: string, title: string, url: string}|null $conflict
     * @param array{type: string, title: string, url: string}|null $before
     */
    private static function store(?array $conflict, ?array $before, bool $missing): void
    {
        if (!$missing && $conflict === $before) {
            return;
        }
        try {
            \update_option(self::OPTION, $conflict === null ? '-' : (string) json_encode($conflict, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            OptionStore::getInstance()->flush();
            // Beim ersten Mal stand noch keine Adresse in Sitemap und Seiten, die jetzt falsch sein könnte.
            if (($conflict === null) !== ($before === null)) {
                SEOService::getInstance()->invalidateSavedSitemaps();
                CacheManager::bumpSiteContentVersion();
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('cookies')->warning('Adresse der Cookie-Seite konnte nicht gespeichert werden.', ['exception' => $e]);
        }
    }
}
