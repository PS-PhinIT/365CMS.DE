<?php
/**
 * Menüs in der Sprache der Seite (4.4.0, V44-11).
 *
 * Text und Ziel je Sprache stehen am Menüeintrag (`i18n`, gepflegt im Menü-Editor). Ohne eigenes Ziel führt ein interner Link
 * zur Fassung der Sprache, wenn es sie gibt; sonst bleibt das deutsche Ziel, damit kein Menü auf eine 404-Seite zeigt.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Router;
use CMS\Routing\ThemeArchiveRepository;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\Cookies\CookiePage;
use CMS\Services\PermalinkService;
use CMS\Services\PublicUpload\UploadPage;
use CMS\Services\SiteTable\SiteTableRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class MenuLocalizer
{
    /** Seiten des Cores, die es in jeder Sprache gibt. */
    private const CORE_PATHS = ['/', '/blog', '/search', '/contact', '/kontakt', '/sitemap', '/authors', '/autoren', '/downloads', '/cookie-einstellungen',
        '/cms-login', '/cms-register', '/cms-password-forgot', '/login', '/register'];
    private const CORE_PREFIXES = ['/contact/', '/kontakt/', '/author/', '/downloads/'];

    /** @var array<string, array<string, string|null>> Sprache => deutscher Pfad => Pfad der Sprache, null = geprüft, keine Fassung */
    private static array $resolved = [];

    /**
     * @param array<int|string, mixed> $items Menü aus ThemeManager::getMenu()
     * @return array<int|string, mixed>
     */
    public static function localize(array $items, string $locale): array
    {
        if ($items === [] || $locale === '' || $locale === LocaleRegistry::SOURCE || !in_array($locale, ContentLocalizationService::getInstance()->getContentLocales(), true)) {
            return $items;
        }
        $paths = [];
        self::collect($items, $locale, $paths);
        $open = array_values(array_diff(array_keys($paths), array_keys(self::$resolved[$locale] ?? [])));
        if ($open !== []) {
            try {
                self::$resolved[$locale] = self::resolve(array_map('strval', $open), $locale) + array_fill_keys($open, null) + (self::$resolved[$locale] ?? []);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('translations')->warning('Menüziele konnten nicht in die Sprache der Seite übertragen werden.', ['locale' => $locale, 'exception' => $e->getMessage()]);
            }
        }

        return self::apply($items, $locale);
    }

    /** Pfad eines internen Ziels ohne Abfrage und Anker, null = unverändert lassen. */
    private static function internalPath(mixed $url): ?string
    {
        $url = is_string($url) ? trim($url) : '';
        $site = rtrim((string) SITE_URL, '/');
        if ($site !== '' && ($url === $site || str_starts_with($url, $site . '/'))) {
            $url = '/' . ltrim(substr($url, strlen($site)), '/');
        }
        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return null;
        }
        $path = '/' . trim(rawurldecode(substr($url, 0, strcspn($url, '?#'))), '/');

        return ContentLocalizationService::getInstance()->resolveRequestContext($path)['is_localized'] ? null : $path;
    }

    /** @param array<string, true> $paths */
    private static function collect(array $items, string $locale, array &$paths): void
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (empty($item['locale_prefix']) && trim((string) ($item['i18n'][$locale]['url'] ?? '')) === '' && ($path = self::internalPath($item['url'] ?? '')) !== null) {
                $paths[$path] = true;
            }
            if (is_array($item['children'] ?? null)) {
                self::collect($item['children'], $locale, $paths);
            }
        }
    }

    private static function apply(array $items, string $locale): array
    {
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $own = is_array($item['i18n'][$locale] ?? null) ? $item['i18n'][$locale] : [];
            $label = trim((string) ($own['label'] ?? ''));
            if ($label !== '') {
                $item['label'] = $label;
                unset($item['label_key']);
            }
            $url = trim((string) ($own['url'] ?? ''));
            if ($url !== '') {
                $item['url'] = $url;
                unset($item['locale_prefix']);
            } elseif (empty($item['locale_prefix']) && ($path = self::internalPath($item['url'] ?? '')) !== null) {
                $target = self::$resolved[$locale][$path] ?? null;
                if ($target !== null) {
                    $original = (string) $item['url'];
                    $item['url'] = $target . substr($original, strcspn($original, '?#'));
                }
            }
            if (is_array($item['children'] ?? null)) {
                $item['children'] = self::apply($item['children'], $locale);
            }
            $items[$index] = $item;
        }

        return $items;
    }

    /**
     * @param list<string> $paths
     * @return array<string, string> nur Pfade mit einer Fassung in der Sprache
     */
    private static function resolve(array $paths, string $locale): array
    {
        $localization = ContentLocalizationService::getInstance();
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $targets = [];
        $slugs = [];
        $posts = [];
        $archives = null;
        foreach ($paths as $path) {
            if (in_array($path, self::CORE_PATHS, true) || CookiePage::owns($path) || UploadPage::owns($path) || array_filter(self::CORE_PREFIXES, static fn (string $start): bool => str_starts_with($path, $start)) !== []
                || Router::instance()->hasRoute('/' . $locale . $path)) {
                $targets[$path] = $localization->buildLocalizedPath($path, $locale);
                continue;
            }
            foreach (array_keys(TermTranslationService::TYPES) as $type) {
                foreach (\cms_get_archive_base_aliases($type) as $base) {
                    $base = '/' . trim($base, '/');
                    if ($path === $base) {
                        $targets[$path] = \cms_get_archive_path($type, '', $locale);
                        continue 3;
                    }
                    if (str_starts_with($path, $base . '/')) {
                        $archives ??= self::archives($locale);
                        $slug = $archives[$type][substr($path, strlen($base) + 1)] ?? '';
                        if ($slug !== '') {
                            $targets[$path] = \cms_get_archive_path($type, $slug, $locale);
                        }
                        continue 3;
                    }
                }
            }
            if (substr_count($path, '/') === 1) {
                $slugs[substr($path, 1)] = $path;
            }
            $slug = PermalinkService::getInstance()->extractPostSlugFromPath($path);
            if ($slug !== null && $slug !== '') {
                $posts[$slug] = $path;
            }
        }

        $marks = static fn (array $values): string => implode(',', array_fill(0, count($values), '?'));
        if ($slugs !== []) {
            $rows = $db->get_results(
                "SELECT p.id, p.slug, p.slug_en FROM {$prefix}pages p WHERE p.slug IN ({$marks($slugs)}) AND " . \cms_post_publication_where('p') . ' AND p.trashed_at IS NULL AND '
                . $localization->buildPageAvailabilitySql('p', $locale),
                array_map('strval', array_keys($slugs))
            ) ?: [];
            foreach (self::localizedSlugs('page', $rows, $locale) as $german => [$slug]) {
                $targets[$slugs[$german]] = $localization->buildLocalizedPath('/' . $slug, $locale);
            }
        }
        $posts = array_filter($posts, static fn (string $path): bool => !isset($targets[$path]));
        if ($posts !== []) {
            $rows = $db->get_results(
                "SELECT p.id, p.slug, p.slug_en, p.published_at, p.created_at FROM {$prefix}posts p WHERE p.slug IN ({$marks($posts)}) AND " . \cms_post_publication_where('p') . ' AND '
                . $localization->buildPostAvailabilitySql('p', $locale),
                array_map('strval', array_keys($posts))
            ) ?: [];
            foreach (self::localizedSlugs('post', $rows, $locale) as $german => [$slug, $row]) {
                $targets[$posts[$german]] = PermalinkService::getInstance()->buildPostPathFromValues($slug, (string) $row->published_at, (string) $row->created_at, $locale);
            }
        }

        $open = array_values(array_filter($paths, static fn (string $path): bool => !isset($targets[$path])));
        foreach ($open !== [] ? ContentTypeRepository::getInstance()->active() : [] as $type) {
            $entries = [];
            foreach ($open as $path) {
                if ($path === '/' . $type->routePrefix) {
                    $targets[$path] = $localization->buildLocalizedPath($path, $locale);
                } elseif (str_starts_with($path, '/' . $type->routePrefix . '/')) {
                    $entries[substr($path, strlen($type->routePrefix) + 2)] = $path;
                }
            }
            if ($entries !== []) {
                $rows = $db->get_results(
                    "SELECT p.id, p.slug, p.slug_en FROM {$prefix}content_entries p WHERE p.content_type_id = ? AND p.slug IN ({$marks($entries)}) AND " . \cms_post_publication_where('p') . ' AND p.trashed_at IS NULL AND '
                    . (LocaleRegistry::isTableLocale($locale) ? TranslationRepository::availabilitySql('content_entry', 'p', $locale) : ContentLocalizationService::pageLocaleAvailabilityExpression($locale, 'p')),
                    [$type->id, ...array_map('strval', array_keys($entries))]
                ) ?: [];
                foreach (self::localizedSlugs('content_entry', $rows, $locale) as $german => [$slug]) {
                    $targets[$entries[$german]] = $localization->buildLocalizedPath('/' . $type->routePrefix . '/' . $slug, $locale);
                }
            }
        }

        $open = array_filter($slugs, static fn (string $path): bool => !isset($targets[$path]));
        $hubs = $open !== [] ? (new SiteTableRepository($db, $prefix))->getHubTablesBySlugs(array_map('strval', array_keys($open))) : [];
        $translations = HubTranslationService::getInstance();
        $translations->prime(array_map(static fn (array $hub): int => (int) ($hub['id'] ?? 0), array_values($hubs)), $locale);
        foreach ($hubs as $slug => $hub) {
            if ($translations->isTranslated($hub, $locale)) {
                $targets[$open[$slug]] = $localization->buildLocalizedPath($open[$slug], $locale);
            }
        }

        foreach ($paths as $path) {
            // Plugins nennen hier das Ziel ihrer eigenen Seiten; '' = deutsches Ziel behalten.
            $target = Hooks::applyFilters('cms_menu_localized_target', $targets[$path] ?? '', $path, $locale);
            if (is_string($target) && str_starts_with($target, '/') && !str_starts_with($target, '//')) {
                $targets[$path] = $target;
            } else {
                unset($targets[$path]);
            }
        }

        return $targets;
    }

    /**
     * @param list<object> $rows
     * @return array<string, array{0: string, 1: object}> deutscher Slug => Slug der Sprache und Zeile
     */
    private static function localizedSlugs(string $type, array $rows, string $locale): array
    {
        // Was der Filter cms_content_access_decision ganz verbirgt, behält die Adresse aus dem Menü (4.6.1).
        $rows = ContentAccess::redactRows($rows, $type);
        $own = [];
        if ($rows !== [] && LocaleRegistry::isTableLocale($locale)) {
            $db = Database::instance();
            $ids = array_map(static fn (object $row): int => (int) $row->id, $rows);
            foreach ($db->get_results(
                "SELECT entity_id, slug FROM {$db->getPrefix()}" . TranslationRepository::TABLE . ' WHERE site_id = ? AND entity_type = ? AND locale = ? AND status = ? AND entity_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')',
                [TranslationRepository::SITE_ID, $type, $locale, TranslationRepository::PUBLISHED, ...$ids]
            ) ?: [] as $row) {
                $own[(int) $row->entity_id] = trim((string) ($row->slug ?? ''));
            }
        }
        $result = [];
        foreach ($rows as $row) {
            $slug = $locale === 'en' ? trim((string) ($row->slug_en ?? '')) : ($own[(int) $row->id] ?? '');
            $result[(string) $row->slug] = [$slug !== '' ? $slug : (string) $row->slug, $row];
        }

        return $result;
    }

    /**
     * Archive mit Beiträgen in der Sprache, aus dem Übersichts-Cache.
     *
     * @return array<string, array<string, string>> Typ => deutscher Slug => Slug der Sprache
     */
    private static function archives(string $locale): array
    {
        $db = Database::instance();
        $repository = new ThemeArchiveRepository();
        $available = ContentLocalizationService::getInstance()->buildPostAvailabilitySql('p', $locale);
        $terms = TermTranslationService::getInstance();
        $result = [];
        foreach (TermTranslationService::TYPES as $type => $table) {
            $overview = $type === 'category' ? $repository->getPublishedCategoryOverview($locale, $available) : $repository->getPublishedTagOverview($locale, $available);
            $public = array_flip(array_column($overview, 'slug'));
            foreach ($public !== [] ? $db->get_results("SELECT id, slug, slug_en FROM {$db->getPrefix()}{$table}") ?: [] : [] as $row) {
                $slug = $terms->slug($type, (int) $row->id, $locale, (string) $row->slug, (string) ($row->slug_en ?? ''));
                if (isset($public[$slug])) {
                    $result[$type][(string) $row->slug] = $slug;
                }
            }
        }

        return $result;
    }
}
