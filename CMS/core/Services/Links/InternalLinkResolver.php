<?php
/**
 * Ist eine Adresse dieser Website erreichbar? (4.4.0, V44-15) Antwort aus Routen, Datenbank und Dateisystem, ohne HTTP.
 *
 * Bewertet wird die Sicht eines anonymen Besuchers: Entwürfe, geplante und gelöschte Inhalte liefern dort 404. Kennt der Prüfer
 * eine Route, deren Inhalt er nicht beurteilen kann (Plugins, Community, Kontobereich), gilt der Link als in Ordnung.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Database;
use CMS\Hooks;
use CMS\PageManager;
use CMS\Router;
use CMS\Routing\ThemeArchiveRepository;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TermTranslationService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\Feed\AggregatorRepository;
use CMS\Services\Knowledgebase\Repository\EntryRepository;
use CMS\Services\PermalinkService;
use CMS\Services\RedirectService;
use CMS\Services\SEO\AiCrawlerService;
use CMS\Services\SiteTableService;

if (!defined('ABSPATH')) {
    exit;
}

final class InternalLinkResolver
{
    /** Filter: `true` = dieses Ziel liefert ein Plugin aus. Argumente: Wert, Pfad, Sprache. */
    public const FILTER = 'cms_link_is_reachable';

    private const NOT_FOUND = 'Seite nicht gefunden';
    private const NO_LOCALE = 'Keine Fassung in dieser Sprache';

    private ?Router $router = null;
    /** @var list<string>|null */
    private ?array $themeRoutes = null;

    /** @return string '' = erreichbar, sonst der Grund */
    public function problem(LinkTarget $target): string
    {
        if (Hooks::applyFilters(self::FILTER, false, $target->url, '') === true) {
            return '';
        }

        return $target->kind === LinkTarget::FILE ? $this->fileProblem($target->url) : $this->pathProblem($target->url);
    }

    private function fileProblem(string $path): string
    {
        $relative = substr($path, strlen('/uploads/'));
        if (str_contains($relative, '..') || str_contains($relative, "\0")) {
            return 'Ungültiger Dateipfad';
        }
        $root = rtrim(defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : ABSPATH . 'uploads', '/\\') . '/';

        return file_exists($root . $relative) || $this->isRedirected($path) ? '' : 'Datei fehlt in der Mediathek';
    }

    private function pathProblem(string $path): string
    {
        $decoded = LinkTarget::decode($path);
        if ($path === '/' || $path === '/index.php' || (!str_contains($decoded, '..') && !str_contains($decoded, "\0") && is_file(ABSPATH . ltrim($decoded, '/')))) {
            return '';
        }
        if ($this->isRedirected($path)) {
            return '';
        }

        $context = ContentLocalizationService::getInstance()->resolveRequestContext($path);
        $base = (string) $context['base_uri'];
        $locale = (string) $context['locale'];
        if ($base === '/' || preg_match('#^/(?:admin|api|member)(?:/|$)#', $base) === 1 || Hooks::applyFilters(self::FILTER, false, $base, $locale) === true) {
            return '';
        }

        $post = null;
        foreach ($this->routes($base) as $route) {
            if (in_array(self::method($route['callback']), ['renderBlogSingle', 'renderLegacyBlogSingle'], true)) {
                $post ??= $route;
                continue;
            }

            return $this->routeProblem($route, $locale);
        }
        if ($post !== null) {
            $slug = rawurldecode((string) end($post['params']));
            $problem = $this->postProblem($slug, $locale);
            if ($problem === '' || count($post['params']) > 1 || !PermalinkService::getInstance()->usesSlugOnlyStructure()) {
                return $problem;
            }
            $page = $this->pageProblem($slug, $locale);

            return $page === self::NOT_FOUND ? $problem : $page;
        }
        if (trim((string) \get_option('landing_slug', ''), '/') === trim($base, '/')) {
            return '';
        }

        return $this->matchesThemeRoute($base) ? '' : $this->pageProblem(trim($base, '/'), $locale);
    }

    private function isRedirected(string $path): bool
    {
        return RedirectService::getInstance()->findRedirect($path, (string) parse_url((string) SITE_URL, PHP_URL_HOST), false) !== null;
    }

    /** @param array{pattern: string, callback: callable, params: list<string>} $route */
    private function routeProblem(array $route, string $locale): string
    {
        if (self::method($route['callback']) === 'serveLlmsTxt') {
            return AiCrawlerService::llmsTxt() === null ? 'Die Datei ist nicht eingeschaltet' : '';
        }
        $slug = rawurldecode($route['params'][0] ?? '');
        if ($slug === '') {
            return '';
        }
        if (self::method($route['callback']) === 'renderCategoryArchive') {
            return $this->termProblem('category', $slug, $locale);
        }
        if (self::method($route['callback']) === 'renderTagArchive') {
            return $this->termProblem('tag', $slug, $locale);
        }
        if (preg_match('#/kb/:slug$#', $route['pattern']) === 1) {
            return EntryRepository::instance()->getEntryBySlug(strtolower($slug)) !== null ? '' : 'Glossareintrag fehlt oder ist nicht aktiv';
        }
        if (preg_match('#^/(?:download|downloads|downloads/file)/:slug(?:/:version)?$#', $route['pattern']) === 1) {
            $item = DownloadService::getInstance()->getBySlug(strtolower($slug));

            return match (true) {
                $item === null => 'Download nicht gefunden',
                ($item['status'] ?? '') === 'published' => '',
                default => 'Download ist nicht veröffentlicht',
            };
        }
        if ($route['pattern'] === '/feed/:catSlug') {
            $category = AggregatorRepository::getInstance()->categoryBySlug(strtolower($slug));

            return $category !== null && (int) ($category['is_public'] ?? 0) === 1 ? '' : 'Feed-Bereich nicht gefunden';
        }
        foreach (ContentTypeRepository::getInstance()->active() as $type) {
            if ($route['pattern'] === '/' . $type->routePrefix . '/:slug') {
                $row = ContentEntryRepository::getInstance()->findBySlug($type, $slug, $locale);

                return $row === null ? 'Eintrag nicht gefunden' : self::visibilityProblem($row);
            }
        }

        return '';
    }

    /** Archive ohne veröffentlichten Beitrag in dieser Sprache liefern 404. */
    private function termProblem(string $type, string $slug, string $locale): string
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $archive = new ThemeArchiveRepository();
        $table = $prefix . ($type === 'category' ? 'post_categories' : 'post_tags');
        $id = TermTranslationService::getInstance()->idBySlug($type, $slug, $locale)
            ?: (int) $db->get_var("SELECT id FROM {$table} WHERE slug = ? OR (slug_en <> '' AND slug_en = ?) ORDER BY id LIMIT 1", [$slug, $slug]);
        if ($id <= 0) {
            // Schlagwörter aus der Zeit vor 4.3.6 stehen bis zur Übernahme als Freitext am Beitrag.
            return match (true) {
                $type === 'category' => 'Kategorie nicht gefunden',
                !$archive->legacyTagsMigrated() => '',
                default => 'Schlagwort nicht gefunden',
            };
        }
        $ids = $type === 'category' ? ($archive->getCategoryArchiveIds($id) ?: [$id]) : [$id];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $member = $type === 'category'
            ? "(p.category_id IN ({$marks}) OR EXISTS (SELECT 1 FROM {$prefix}post_category_rel r WHERE r.post_id = p.id AND r.category_id IN ({$marks})))"
            : "EXISTS (SELECT 1 FROM {$prefix}post_tag_rel r WHERE r.post_id = p.id AND r.tag_id IN ({$marks}))";
        $found = $db->get_var(
            "SELECT p.id FROM {$prefix}posts p WHERE " . \cms_post_publication_where('p') . ' AND ' . ContentLocalizationService::getInstance()->buildPostAvailabilitySql('p', $locale) . " AND {$member} LIMIT 1",
            $type === 'category' ? [...$ids, ...$ids] : $ids
        );

        return $found !== null ? '' : ($type === 'category' ? 'Kategorie' : 'Schlagwort') . ' ohne veröffentlichte Beiträge';
    }

    private function postProblem(string $slug, string $locale): string
    {
        $db = Database::instance();
        $localization = ContentLocalizationService::getInstance();
        $select = "SELECT p.id, p.status, p.published_at FROM {$db->getPrefix()}posts p WHERE ";
        $translatedId = LocaleRegistry::isTableLocale($locale) ? TranslationRepository::getInstance()->findIdBySlug('post', $slug, $locale) : null;
        [$where, $params] = match (true) {
            $translatedId !== null => ['p.id = ?', [$translatedId]],
            $locale === 'en' => ['(p.slug_en = ? OR p.slug = ?)', [$slug, $slug]],
            default => ['p.slug = ?', [$slug]],
        };
        $row = $db->get_row($select . $where . ' AND ' . $localization->buildPostAvailabilitySql('p', $locale) . ' ORDER BY p.id LIMIT 1', $params);
        if ($row !== null) {
            return self::visibilityProblem($row);
        }

        // Dieselben Rückfälle wie beim Aufruf: englischer Beitrag unter deutscher Adresse, sonst die deutsche Fassung, wenn eingestellt.
        $fallback = $locale === 'de' ? 'en' : (LocaleRegistry::fallbackFor('post') === 'redirect' ? 'de' : null);
        if ($fallback !== null) {
            $row = $db->get_row(
                $select . ($fallback === 'en' ? '(p.slug_en = ? OR p.slug = ?)' : '(p.slug = ? OR p.slug = ?)') . ' AND ' . $localization->buildPostAvailabilitySql('p', $fallback) . ' ORDER BY p.id LIMIT 1',
                [$slug, $slug]
            );
            if ($row !== null) {
                return self::visibilityProblem($row);
            }
        }

        return $db->get_row($select . '(p.slug = ? OR p.slug_en = ?) LIMIT 1', [$slug, $slug]) !== null ? self::NO_LOCALE : 'Beitrag nicht gefunden';
    }

    private function pageProblem(string $slug, string $locale): string
    {
        $slug = rawurldecode($slug);
        if (SiteTableService::getInstance()->hubExistsBySlug($slug)) {
            return '';
        }
        $pages = PageManager::instance();
        $page = $pages->getPageBySlug($slug, $locale);
        if ($page !== null && $pages->pageMatchesLocaleAvailability($page, $locale)) {
            return self::visibilityProblem($page);
        }
        $db = Database::instance();
        // /en/<slug> ohne Pfadanfang leitet auf den Beitrag weiter (Adressen aus der Zeit vor 4.0).
        if ($locale === 'en' && !str_contains($slug, '/') && (int) $db->get_var(
            "SELECT COUNT(*) FROM {$db->getPrefix()}posts p WHERE p.slug = ? AND p.slug_en IS NOT NULL AND TRIM(p.slug_en) <> '' AND p.slug_en <> p.slug AND " . \cms_post_publication_where('p'),
            [$slug]
        ) > 0) {
            return '';
        }
        if ($page === null) {
            return self::NOT_FOUND;
        }

        return $locale !== 'de' && LocaleRegistry::fallbackFor('page') === 'redirect' && ($page['status'] ?? '') === 'published' ? '' : self::NO_LOCALE;
    }

    /** Private Inhalte führen zur Anmeldung und gelten als erreichbar. */
    private static function visibilityProblem(array|object $row): string
    {
        $status = (string) (is_array($row) ? ($row['status'] ?? '') : ($row->status ?? ''));

        return match (true) {
            $status === 'private', $status === 'published' && \cms_post_is_publicly_visible($row) => '',
            $status === 'published' => 'Erst zu einem späteren Termin veröffentlicht',
            $status === 'trash' => 'Liegt im Papierkorb',
            $status === 'pending' => 'Wartet auf Freigabe',
            default => 'Ist noch ein Entwurf',
        };
    }

    /** @return list<array{pattern: string, callback: callable, params: list<string>}> */
    private function routes(string $path): array
    {
        $this->router ??= Router::forLookup();
        $routes = $this->router->matchingRoutes($path);
        // Plugins, die ihre Route am laufenden Router anmelden statt am übergebenen.
        return $routes !== [] || PHP_SAPI === 'cli' ? $routes : Router::instance()->matchingRoutes($path);
    }

    private static function method(callable $callback): string
    {
        return is_array($callback) && $callback[0] instanceof \CMS\Routing\ThemeRouter ? (string) $callback[1] : '';
    }

    /**
     * Routen des aktiven Themes. Im Adminbereich und im Cron ist das Theme nicht geladen; seine Muster kommen deshalb aus dem
     * Quelltext (`addRoute('GET', '/pfad', …)`). Lieber einen Link übersehen als eine gültige Seite melden.
     */
    private function matchesThemeRoute(string $path): bool
    {
        if ($this->themeRoutes === null) {
            $this->themeRoutes = [];
            $theme = basename((string) \get_option('active_theme', ''));
            $root = defined('THEME_PATH') ? (string) THEME_PATH : ABSPATH . 'themes/';
            if ($theme !== '' && is_dir($root . $theme)) {
                foreach ([...(glob($root . $theme . '/*.php') ?: []), ...(glob($root . $theme . '/{includes,inc}/*.php', GLOB_BRACE) ?: [])] as $file) {
                    if (preg_match_all('/addRoute\(\s*[\'"]GET[\'"]\s*,\s*[\'"](\/[^\'"]*)[\'"]/', (string) file_get_contents($file), $found) > 0) {
                        array_push($this->themeRoutes, ...$found[1]);
                    }
                }
            }
        }

        return array_any($this->themeRoutes, static fn (string $pattern): bool => preg_match('#^' . preg_replace('/:[a-zA-Z0-9_]+/', '[^/]+', $pattern) . '$#', $path) === 1);
    }
}
