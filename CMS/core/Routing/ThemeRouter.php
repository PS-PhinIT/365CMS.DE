<?php
/**
 * Theme Router Module
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS\Routing;

use CMS\Api;
use CMS\Database;
use CMS\Http\Request;
use CMS\PageManager;
use CMS\PluginManager;
use CMS\Router;
use CMS\Services;
use CMS\ThemeManager;

if (!defined('ABSPATH')) {
    exit;
}

if (class_exists(__NAMESPACE__ . '\\ThemeRouter', false)) {
    return;
}

if (!class_exists(__NAMESPACE__ . '\\ThemeRouter', false)) {
final class ThemeRouter
{

    /**
     * Rückwärtskompatible Aliase für den Such-Scope (`?type=`).
     * Ältere/gecachte Suchformulare können noch Singular-Werte senden;
     * diese werden hier transparent auf die intern erwarteten Plural-Werte gemappt.
     */
    private const SEARCH_TYPE_ALIASES = [
        'post' => 'posts',
        'page' => 'pages',
        'category' => 'categories',
        'tag' => 'tags',
        'company' => 'companies',
        'event' => 'events',
        'speaker' => 'speakers',
        'expert' => 'experts',
        // Deutsche Bezeichnungen aus Theme-Formularen bzw. Links
        'beitraege' => 'posts',
        'beiträge' => 'posts',
        'beitrag' => 'posts',
        'artikel' => 'posts',
        'blog' => 'posts',
        'seiten' => 'pages',
        'seite' => 'pages',
        'kategorien' => 'categories',
        'kategorie' => 'categories',
        'schlagwoerter' => 'tags',
        'schlagwörter' => 'tags',
        // „Alle Typen“
        'all' => '',
        'alle' => '',
        'alles' => '',
    ];

    /** Such-Scopes, die der Core selbst bedient; alle anderen (`?type=`) gehören Plugins. */
    private const CORE_SEARCH_TYPES = ['pages', 'posts', 'categories', 'tags', 'experts', 'companies', 'speakers', 'events'];

    /** Höchstzahl an Plugin-Treffern pro Suche. */
    private const MAX_PLUGIN_SEARCH_RESULTS = 50;

    /** Einträge je Seite in den Übersichten aller Kategorien und Schlagwörter. */
    public const CATEGORY_INDEX_PER_PAGE = 18;
    public const TAG_INDEX_PER_PAGE = 24;

    private ThemeArchiveRepository $archiveRepository;

    public function __construct(private readonly Router $router, ?ThemeArchiveRepository $archiveRepository = null)
    {
        $this->archiveRepository = $archiveRepository ?? new ThemeArchiveRepository();
    }

    public function registerRoutes(): void
    {
        $permalinkService = Services\PermalinkService::getInstance();
        $currentPostRoutePattern = $permalinkService->buildPostRoutePattern();
        $indexNowKey = Services\IndexingService::getInstance()->getIndexNowKey();

        $this->router->addRoute('GET', '/', [$this, 'renderHome']);
        $this->router->addRoute('GET', '/sitemap', [$this, 'renderHtmlSitemap']);
        $this->router->addRoute('GET', '/search', [$this, 'renderSearch']);
        $this->router->addRoute('GET', '/contact', [$this, 'renderContact']);
        $this->router->addRoute('GET', '/kontakt', [$this, 'renderContact']);
        // Formulare (FormService) senden an dieselbe URL bzw. an /contact/<schlüssel>. Das Token je Formular prüft
        // der FormFrontendController, siehe Router-Bypass für /contact, /kontakt und /contact/*.
        $this->router->addRoute('POST', '/contact', [$this, 'renderContact']);
        $this->router->addRoute('POST', '/kontakt', [$this, 'renderContact']);
        // Vor den Beitragsmustern (z. B. /:year/:slug) registriert, damit /contact/<schlüssel> kein Beitrag ist.
        $this->router->addRoute('GET', '/contact/:slug', [$this, 'renderContactForm']);
        $this->router->addRoute('POST', '/contact/:slug', [$this, 'renderContactForm']);
        $this->router->addRoute('GET', '/kontakt/:slug', [$this, 'redirectLegacyContactForm']);
        $this->router->addRoute('GET', '/autoren', [$this, 'renderAuthorsIndex']);
        $this->router->addRoute('GET', '/authors', [$this, 'renderAuthorsIndex']);
        $this->router->addRoute('GET', '/author/:identifier', [$this, 'renderAuthorPage']);
        $this->registerArchiveRoutes('category', [$this, 'renderCategoryArchive'], [$this, 'renderCategoryArchiveIndex']);
        $this->registerArchiveRoutes('tag', [$this, 'renderTagArchive'], [$this, 'renderTagArchiveIndex']);
        $this->router->addRoute('GET', '/site-table/export/:id/:format', [$this, 'streamSiteTableExport']);
        $this->router->addRoute('GET', '/blog', [$this, 'renderBlogIndex']);
        // Vorschau-Link für Entwürfe und eingereichte Inhalte (4.1.0, 3a): signierter Token statt Login.
        $this->router->addRoute('GET', '/preview/review', [$this, 'renderReviewPreview']);
        $this->router->addRoute('GET', '/preview/:token', [$this, 'renderPreview']);
        $this->router->addRoute('POST', Services\Content\LivePreviewService::ROUTE, [$this, 'renderLivePreview']);
        // Beitragsmuster erst nach den Routen der Funktionsbereiche und Plugins (`register_routes`) eintragen:
        // Muster wie /:year/:slug fingen sonst /download/<slug>, /kb/<slug> oder /feed/<bereich> ab (erster Treffer gewinnt).
        $registerPostRoutes = function () use ($currentPostRoutePattern): void {
            $this->router->addRoute('GET', $currentPostRoutePattern, [$this, 'renderBlogSingle']);
            if ($currentPostRoutePattern !== Services\PermalinkService::LEGACY_POST_ROUTE_PATTERN) {
                $this->router->addRoute('GET', Services\PermalinkService::LEGACY_POST_ROUTE_PATTERN, [$this, 'renderLegacyBlogSingle']);
            }
        };
        if (\CMS\Hooks::didAction('register_routes') > 0) {
            $registerPostRoutes();
        } else {
            \CMS\Hooks::addAction('register_routes', $registerPostRoutes, PHP_INT_MAX);
        }
        $this->router->addRoute('GET', '/feed', [$this, 'serveRssFeed']);
        $this->router->addRoute('GET', '/sitemap.xml', [$this, 'serveSitemap']);
        foreach ([...Services\SitemapService::sections(), 'news'] as $sitemapPart) {
            $this->router->addRoute('GET', '/' . $sitemapPart . '.xml', fn() => $this->serveSitemapFile($sitemapPart . '.xml'));
            // Audit 4.3.6 PERF-01: Teil-Sitemaps ab 25.000 URLs (posts-1.xml, posts-2.xml …).
            $this->router->addRoute('GET', '/' . $sitemapPart . '-:part.xml', fn(string $part) => $this->serveSitemapFile($sitemapPart . '-' . $part . '.xml'));
        }
        $this->router->addRoute('GET', '/robots.txt', [$this, 'serveRobotsTxt']);
        $this->router->addRoute('GET', '/llms.txt', [$this, 'serveLlmsTxt']);
        $this->router->addRoute('GET', '/security.txt', [$this, 'serveSecurityTxt']);
        $this->router->addRoute('GET', '/.well-known/security.txt', [$this, 'serveSecurityTxt']);
        // Nur protokollgültige Keys (a-z, A-Z, 0-9, -) registrieren – sonst könnten Zeichen wie ':' als Routen-Parameter wirken.
        if (Services\IndexingService::isValidIndexNowKey($indexNowKey)) {
            $this->router->addRoute('GET', '/' . $indexNowKey . '.txt', [$this, 'serveIndexNowKeyFile']);
        }
    }

    private function registerArchiveRoutes(string $type, callable $archiveCallback, ?callable $indexCallback = null): void
    {
        $detailPaths = [];
        $indexPaths = [];

        foreach (\cms_get_archive_locales() as $locale) {
            $baseSegments = [
                (string) \cms_get_archive_base($type, $locale),
                (string) \cms_get_default_archive_base($type, $locale),
            ];

            foreach (array_unique($baseSegments) as $baseSegment) {
                $basePath = '/' . trim($baseSegment, '/');
                if ($basePath === '/') {
                    continue;
                }

                $indexPaths[] = $basePath;
                $detailPaths[] = $basePath . '/:slug';
            }
        }

        if ($indexCallback !== null) {
            foreach (array_values(array_unique($indexPaths)) as $path) {
                $this->router->addRoute('GET', $path, $indexCallback);
            }
        }

        foreach (array_values(array_unique($detailPaths)) as $path) {
            $this->router->addRoute('GET', $path, $archiveCallback);
        }
    }

    public function renderHome(): void
    {
        // Audit 4.3.6 (PERF-06): ETag/Last-Modified, 304 bei unverändertem Stand (Router::sendConditionalListingHeaders()).
        if (!$this->router->sendConditionalListingHeaders('home')) {
            return;
        }
        ThemeManager::instance()->render('home');
    }

    public function renderSearch(): void
    {
        $type = $this->normalizeSearchType($_GET['type'] ?? '');
        $sort = Services\SiteSearchService::normalizeSort($_GET['sort'] ?? '');
        $location = trim(Request::stringFromGet('location'));
        $filter = trim(Request::stringFromGet('filter'));
        $contentLocale = $this->getResolvedContentLocale();

        $siteSearch = Services\SiteSearchService::getInstance();
        $parsed = Services\SiteSearchService::parseQuery(Request::stringFromGet('q'));
        $query = $parsed['query'];

        $results = [];
        $pluginMgr = PluginManager::instance();
        $db = Database::instance();
        $prefix = $db->getPrefix();

        // Jede Suche führt mehrere LIKE-Scans über LONGTEXT-Spalten aus: Kontingent je IP,
        // damit Bots/Flooding die Datenbank nicht auslasten.
        if ($parsed['terms'] !== [] || $location !== '' || $filter !== '') {
            if (!Services\SiteSearchService::claimSearch()) {
                http_response_code(429);
                header('Retry-After: ' . Services\SiteSearchService::RATE_WINDOW);
                ThemeManager::instance()->render('search', [
                    'results' => [],
                    'query' => $query,
                    'type' => $type,
                    'sort' => $sort,
                    'total' => 0,
                    'location' => $location,
                    'filter' => $filter,
                    'search_notice' => 'Zu viele Suchanfragen in kurzer Zeit. Bitte in einer Minute erneut versuchen.',
                ]);
                return;
            }
        }

        // Ohne verwertbaren Suchbegriff keine Inhaltstreffer (bisher listete eine leere Suche alle Seiten).
        if ($parsed['terms'] !== []) {
            if ($type === '' || $type === 'pages') {
                $results = array_merge($results, $this->searchPagesForQuery($siteSearch, $parsed, $contentLocale));
            }
            if ($type === '' || $type === 'posts') {
                $results = array_merge($results, $this->searchPostsForQuery($siteSearch, $parsed, $contentLocale));
            }
            if ($type === '' || $type === 'categories') {
                $results = array_merge($results, $this->searchTaxonomyForQuery($siteSearch, $parsed, 'post_categories', 'category', $contentLocale));
            }
            if ($type === '' || $type === 'tags') {
                $results = array_merge($results, $this->searchTaxonomyForQuery($siteSearch, $parsed, 'post_tags', 'tag', $contentLocale));
            }
        }

        if ($type === 'experts' && $pluginMgr->isPluginActive('cms-experts')) {
            try {
                $where = ["e.status = 'active'"];
                $params = [];
                if ($query !== '') {
                    $where[] = '(e.name LIKE ? OR e.title LIKE ? OR e.skills LIKE ? OR e.specializations LIKE ?)';
                    $like = '%' . \cms_escape_like($query) . '%';
                    $params = array_merge($params, [$like, $like, $like, $like]);
                }
                if ($location !== '') {
                    $where[] = '(e.location LIKE ? OR e.availability LIKE ?)';
                    $locLike = '%' . \cms_escape_like($location) . '%';
                    $params[] = $locLike;
                    $params[] = $locLike;
                }
                if ($filter !== '') {
                    $where[] = '(e.skills LIKE ? OR e.specializations LIKE ?)';
                    $fLike = '%' . \cms_escape_like($filter) . '%';
                    $params[] = $fLike;
                    $params[] = $fLike;
                }
                $sql = "SELECT e.* FROM {$prefix}experts e WHERE " . implode(' AND ', $where) . ' ORDER BY e.created_at DESC LIMIT 20';
                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                foreach ($rows as $row) {
                    $row['_type'] = 'expert';
                    $row['_type_label'] = 'Experte';
                    $row['slug'] = 'experts/' . ($row['id'] ?? 0);
                    $row['title'] = $row['name'] ?? $row['display_name'] ?? 'Experte';
                    $row['meta_description'] = $row['title'] ?? $row['skills'] ?? '';
                    $results[] = $row;
                }
            } catch (\Throwable) {
            }
        }

        if ($type === 'companies' && $pluginMgr->isPluginActive('cms-companies')) {
            try {
                $where = ["c.status = 'active'"];
                $params = [];
                if ($query !== '') {
                    $where[] = '(c.name LIKE ? OR c.description LIKE ? OR c.industry LIKE ?)';
                    $like = '%' . \cms_escape_like($query) . '%';
                    $params = array_merge($params, [$like, $like, $like]);
                }
                if ($location !== '') {
                    $where[] = '(c.location LIKE ? OR c.city LIKE ?)';
                    $locLike = '%' . \cms_escape_like($location) . '%';
                    $params[] = $locLike;
                    $params[] = $locLike;
                }
                if ($filter !== '') {
                    $where[] = '(c.industry LIKE ? OR c.description LIKE ?)';
                    $fLike = '%' . \cms_escape_like($filter) . '%';
                    $params[] = $fLike;
                    $params[] = $fLike;
                }
                $sql = "SELECT c.* FROM {$prefix}companies c WHERE " . implode(' AND ', $where) . ' ORDER BY c.created_at DESC LIMIT 20';
                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                foreach ($rows as $row) {
                    $row['_type'] = 'company';
                    $row['_type_label'] = 'Firma';
                    $row['slug'] = 'companies/' . ($row['id'] ?? 0);
                    $row['title'] = $row['name'] ?? $row['company_name'] ?? 'Firma';
                    $row['meta_description'] = $row['description'] ?? $row['short_description'] ?? '';
                    $results[] = $row;
                }
            } catch (\Throwable) {
            }
        }

        if ($type === 'speakers' && $pluginMgr->isPluginActive('cms-speakers')) {
            try {
                $where = ["s.status = 'active'"];
                $params = [];
                if ($query !== '') {
                    $where[] = '(s.name LIKE ? OR s.bio LIKE ? OR s.expertise LIKE ?)';
                    $like = '%' . \cms_escape_like($query) . '%';
                    $params = array_merge($params, [$like, $like, $like]);
                }
                if ($location !== '') {
                    $where[] = '(s.location LIKE ?)';
                    $params[] = '%' . \cms_escape_like($location) . '%';
                }
                if ($filter !== '') {
                    $where[] = '(s.expertise LIKE ? OR s.topics LIKE ?)';
                    $fLike = '%' . \cms_escape_like($filter) . '%';
                    $params[] = $fLike;
                    $params[] = $fLike;
                }
                $sql = "SELECT s.* FROM {$prefix}event_speakers s WHERE " . implode(' AND ', $where) . ' ORDER BY s.created_at DESC LIMIT 20';
                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                foreach ($rows as $row) {
                    $row['_type'] = 'speaker';
                    $row['_type_label'] = 'Speaker';
                    $row['slug'] = 'speakers/' . ($row['id'] ?? 0);
                    $row['title'] = $row['name'] ?? 'Speaker';
                    $row['meta_description'] = $row['bio'] ?? $row['expertise'] ?? '';
                    $results[] = $row;
                }
            } catch (\Throwable) {
            }
        }

        if ($type === 'events' && $pluginMgr->isPluginActive('cms-events')) {
            try {
                $where = ["ev.status = 'active'"];
                $params = [];
                if ($query !== '') {
                    $where[] = '(ev.title LIKE ? OR ev.description LIKE ?)';
                    $like = '%' . \cms_escape_like($query) . '%';
                    $params = array_merge($params, [$like, $like]);
                }
                if ($location !== '') {
                    $where[] = '(ev.location LIKE ? OR ev.venue LIKE ?)';
                    $locLike = '%' . \cms_escape_like($location) . '%';
                    $params[] = $locLike;
                    $params[] = $locLike;
                }
                $sql = "SELECT ev.* FROM {$prefix}events ev WHERE " . implode(' AND ', $where) . ' ORDER BY ev.start_date DESC LIMIT 20';
                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                foreach ($rows as $row) {
                    $row['_type'] = 'event';
                    $row['_type_label'] = 'Event';
                    $row['slug'] = 'events/' . ($row['id'] ?? 0);
                    $row['title'] = $row['title'] ?? 'Event';
                    $row['meta_description'] = $row['description'] ?? '';
                    $results[] = $row;
                }
            } catch (\Throwable) {
            }
        }

        if ($parsed['terms'] !== [] && !in_array($type, self::CORE_SEARCH_TYPES, true)) {
            $results = array_merge($results, $this->collectPluginSearchResults($query, $type, $contentLocale));
        }

        $results = $this->readableSearchResults($this->localizeSearchResults($siteSearch->hydrate($siteSearch->rank($results, $parsed['terms'], $sort)), $contentLocale));

        if ($parsed['terms'] !== []) {
            // Anonyme Suchbegriff-Statistik (Suchindex-Verwaltung) und Erweiterungen.
            \CMS\Hooks::doAction('cms_after_site_search', $parsed, count($results), $contentLocale, $type);
        }

        ThemeManager::instance()->render('search', [
            'results' => $results,
            'query' => $query,
            'type' => $type,
            'sort' => $sort,
            'total' => count($results),
            'location' => $location,
            'filter' => $filter,
        ]);
    }

    /**
     * Kandidaten der Seitensuche für die verwaltete API (4.4.0, V44-04), nach Relevanz. Ob der Aufrufer sie sehen darf, prüft die API
     * danach mit ihrer eigenen Sichtbarkeitsregel.
     *
     * @param array{query:string, terms:list<string>, words:list<string>} $parsed
     * @param list<string> $types `post`, `page` und Schlüssel eigener Inhaltstypen
     * @return list<array{type: string, id: int}>
     */
    public function searchPublicIds(array $parsed, array $types, string $locale): array
    {
        // 4.6.1: immer der Stand der Gäste, gleich wer die API aufruft.
        return Services\Access\ContentAccess::asGuest(fn (): array => $this->publicSearchIds($parsed, $types, $locale));
    }

    /**
     * @param array{query:string, terms:list<string>, words:list<string>} $parsed
     * @param list<string> $types
     * @return list<array{type: string, id: int}>
     */
    private function publicSearchIds(array $parsed, array $types, string $locale): array
    {
        $siteSearch = Services\SiteSearchService::getInstance();
        $results = [];
        foreach ($types as $type) {
            $results = array_merge($results, match ($type) {
                'post' => $this->searchPostsForQuery($siteSearch, $parsed, $locale),
                'page' => $this->searchPagesForQuery($siteSearch, $parsed, $locale),
                default => Services\FeatureHooks\SearchIndexHooks::appendIndexResults([], $parsed['query'], 100, ['type' => $type, 'locale' => $locale, 'source' => 'search_page', 'paged' => true]),
            });
        }

        return array_map(
            static fn (array $row): array => ['type' => (string) $row['_type'], 'id' => (int) ($row['id'] ?? $row['_source_id'] ?? 0)],
            $siteSearch->rank($results, $parsed['terms'], '')
        );
    }

    /** Such-Scope aus `?type=` (Plural-Werte, Aliase, Plugin-Scopes); ungültige Werte = alle Typen. */
    private function normalizeSearchType(mixed $type): string
    {
        $type = is_string($type) ? mb_strtolower(trim($type), 'UTF-8') : '';
        if ($type === '' || preg_match('/^[\p{Ll}\p{N}_-]{1,40}$/u', $type) !== 1) {
            return '';
        }

        return self::SEARCH_TYPE_ALIASES[$type] ?? $type;
    }

    /**
     * Eigene Felder in der Seitensuche (4.4.0, V44-01), nur wenn es durchsuchbare gibt.
     *
     * @return array{}|array{extra: list<string>, extra_text: \Closure(string): string}
     */
    private function customFieldSearchSource(string $type, string $locale): array
    {
        $customFields = Services\Content\CustomFields\CustomFieldService::getInstance();

        return $customFields->hasSearchableFields() ? [
            'extra' => [Services\Content\CustomFields\CustomFieldService::COLUMN],
            'extra_text' => static fn (string $json): string => $customFields->searchText($json, $locale, $type),
        ] : [];
    }

    /**
     * Weitere Sprachen (4.4.0, V44-02) durchsucht die Seitensuche in `content_translations`, nur veröffentlichte Fassungen.
     *
     * @return array{}|array{from: string, title: list<string>, excerpt: list<string>, content: list<string>}
     */
    private function translatedSearchSource(string $type, string $locale): array
    {
        if (!Services\Content\Translation\LocaleRegistry::isTableLocale($locale)) {
            return [];
        }
        $prefix = Database::instance()->getPrefix();
        $table = Services\Content\Translation\TranslationRepository::TYPES[$type]['table'];
        $translations = $prefix . Services\Content\Translation\TranslationRepository::TABLE;

        // Typ und Sprache stammen aus festen Listen (TYPES, LocaleRegistry::KNOWN).
        return [
            'from' => "(SELECT b.*, tr.title AS tr_title, tr.excerpt AS tr_excerpt, tr.content_json AS tr_content FROM {$prefix}{$table} b"
                . " INNER JOIN {$translations} tr ON tr.site_id = " . Services\Content\Translation\TranslationRepository::SITE_ID
                . " AND tr.entity_type = '{$type}' AND tr.entity_id = b.id AND tr.locale = '{$locale}' AND tr.status = 'published')",
            'title' => ['tr_title'],
            'excerpt' => ['tr_excerpt'],
            'content' => ['tr_content'],
        ];
    }

    /**
     * @param array{query:string, terms:list<string>, words:list<string>} $parsed
     * @return list<array<string, mixed>>
     */
    private function searchPagesForQuery(Services\SiteSearchService $siteSearch, array $parsed, string $locale): array
    {
        $prefix = Database::instance()->getPrefix();
        $english = $locale === 'en';
        $rows = $siteSearch->searchTable($parsed, $this->translatedSearchSource('page', $locale) + [
            'table' => "{$prefix}pages",
            'alias' => 'pg',
            'access' => 'page',
            'where' => Services\Access\ContentAccess::listSql('pg', 'page') . ' AND ' . Services\ContentLocalizationService::getInstance()->buildPageAvailabilitySql('pg', $locale),
            'title' => $english ? ['title_en', 'title'] : ['title'],
            'excerpt' => ['excerpt'],
            'content' => $english ? ['content_en', 'content'] : ['content'],
            'date' => ['published_at', 'created_at'],
            'index' => ['type' => 'page', 'locale' => $locale],
        ] + $this->customFieldSearchSource('page', $locale));

        foreach ($rows as &$row) {
            $row['_type'] = 'page';
            $row['_type_label'] = $this->searchTypeLabel('page', $locale);
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array{query:string, terms:list<string>, words:list<string>} $parsed
     * @return list<array<string, mixed>>
     */
    private function searchPostsForQuery(Services\SiteSearchService $siteSearch, array $parsed, string $locale): array
    {
        $prefix = Database::instance()->getPrefix();
        $english = $locale === 'en';
        $rows = $siteSearch->searchTable($parsed, $this->translatedSearchSource('post', $locale) + [
            'table' => "{$prefix}posts",
            'alias' => 'p',
            'access' => 'post',
            'where' => Services\Access\ContentAccess::listSql('p', 'post') . ' AND ' . $this->buildPostLocaleAvailabilityExpression('p', $locale),
            'title' => $english ? ['title_en', 'title'] : ['title'],
            'excerpt' => $english ? ['excerpt_en', 'excerpt'] : ['excerpt'],
            'content' => $english ? ['content_en', 'content'] : ['content'],
            'date' => ['published_at', 'created_at'],
            'index' => ['type' => 'post', 'locale' => $locale],
        ] + $this->customFieldSearchSource('post', $locale));

        foreach ($rows as &$row) {
            $row['_type'] = 'post';
            $row['_type_label'] = $this->searchTypeLabel('post', $locale);
        }
        unset($row);

        return $rows;
    }

    /**
     * Bezeichnung eines Core-Treffertyps in der Sprache der Suche (Sprachschlüssel `search.type.*`).
     */
    private function searchTypeLabel(string $type, string $locale): string
    {
        $fallback = [
            'post' => ['de' => 'Beitrag', 'en' => 'Post', 'key' => 'search.type.post'],
            'page' => ['de' => 'Seite', 'en' => 'Page', 'key' => 'search.type.page'],
            'category' => ['de' => 'Kategorie', 'en' => 'Category', 'key' => 'search.type.category'],
            'tag' => ['de' => 'Tag', 'en' => 'Tag', 'key' => 'search.type.tag'],
        ][$type] ?? null;
        if ($fallback === null) {
            return $type;
        }

        try {
            $label = trim(Services\TranslationService::getInstance()->translate($fallback['key'], 'default', [], $locale));
        } catch (\Throwable) {
            $label = '';
        }

        return $label !== '' && $label !== $fallback['key'] ? $label : ($locale !== 'de' ? $fallback['en'] : $fallback['de']);
    }

    /**
     * Audit 4.3.6 (CORE-04, Nachprüfung): Beiträge und Seiten wurden unter /en über title_en/excerpt_en/content_en gefunden,
     * die vollständigen Zeilen aus hydrate() trugen aber die deutschen Felder `title`, `excerpt` und `content`. Unter einer
     * anderen Sprache als Deutsch jetzt wie auf der Beitrags-/Seitenansicht lokalisiert (ContentLocalizationService); ohne
     * Übersetzung eines Auszugs bzw. einer Meta-Beschreibung bleibt das Feld bei Inhalten mit englischer Fassung leer, damit
     * die Vorlage auf den englischen Inhalt ausweicht statt den deutschen Auszug zu zeigen. `slug` bleibt unverändert
     * (Vorlagen bauen den Link selbst aus slug/slug_en).
     *
     * @param list<array<string, mixed>> $results
     * @return list<array<string, mixed>>
     */
    private function localizeSearchResults(array $results, string $locale): array
    {
        if ($locale === '' || $locale === 'de') {
            return $results;
        }

        $localization = Services\ContentLocalizationService::getInstance();
        foreach (['post', 'page'] as $primed) {
            $localization->primeTranslations($primed, array_column(array_filter($results, static fn (array $row): bool => ($row['_type'] ?? '') === $primed), 'id'), $locale);
        }
        foreach ($results as &$row) {
            $type = (string) ($row['_type'] ?? '');
            if ($type !== 'post' && $type !== 'page') {
                continue;
            }
            $row = Services\Content\Translation\TranslationRepository::getInstance()->hydrate($type, $row, $locale);

            $slug = $row['slug'] ?? null;
            $translated = trim((string) ($row['title_' . $locale] ?? '')) !== '' || trim((string) ($row['content_' . $locale] ?? '')) !== '';
            $row = $type === 'post' ? $localization->localizePost($row, $locale) : $localization->localizePage($row, $locale);
            if ($slug !== null) {
                $row['slug'] = $slug;
            }
            if ($translated) {
                foreach (['excerpt', 'meta_description'] as $field) {
                    if (trim((string) ($row[$field . '_' . $locale] ?? '')) === '') {
                        $row[$field] = '';
                    }
                }
            }
        }
        unset($row);

        return $results;
    }

    /**
     * Beiträge und Seiten der Trefferliste nach dem Einsetzen der Sprachfassung schwärzen (4.6.1); der Ausschnitt kommt sonst aus dem Text.
     *
     * @param list<array<string, mixed>> $results
     * @return list<array<string, mixed>>
     */
    private function readableSearchResults(array $results): array
    {
        $rows = [];
        foreach ($results as $position => $row) {
            $rows[$row['_type'] ?? '']['r' . $position] = $row;
        }
        $kept = [];
        foreach ($rows as $type => $typed) {
            $kept += in_array($type, ['post', 'page'], true) ? Services\Access\ContentAccess::redactRows($typed, $type) : $typed;
        }
        uksort($kept, static fn (string $a, string $b): int => (int) substr($a, 1) <=> (int) substr($b, 1));

        return array_values($kept);
    }

    /**
     * Kategorien bzw. Tags: alle Begriffe müssen in Name oder Beschreibung vorkommen. Unter einer anderen Sprache als Deutsch
     * führt der Treffer zum Archiv mit Sprachpräfix und übersetztem Slug (`/en/category/<slug_en>`, wie die Kategorielinks
     * des Themes). Nur Begriffe, deren Archiv es in der Sprache gibt (4.4.6).
     *
     * @param array{query:string, terms:list<string>, words:list<string>} $parsed
     * @return list<array<string, mixed>>
     */
    private function searchTaxonomyForQuery(Services\SiteSearchService $siteSearch, array $parsed, string $table, string $type, string $locale = 'de'): array
    {
        $label = $this->searchTypeLabel($type, $locale);
        $prefix = Database::instance()->getPrefix();
        $visible = $this->archiveRepository->publicTermCondition($type, 't', $locale, $this->buildPostLocaleAvailabilityExpression('p', $locale));
        $rows = $siteSearch->searchTable($parsed, [
            'table' => "{$prefix}{$table}",
            'alias' => 't',
            'where' => $visible,
            'title' => ['name'],
            'excerpt' => ['description'],
            'content' => [],
            'date' => [],
        ]);
        $terms = Services\Content\Translation\TermTranslationService::getInstance();
        $rows = $this->addTranslatedTermMatches($rows, $parsed, $prefix . $table, $type, $locale, $visible);

        foreach ($rows as &$row) {
            $row = $terms->localize($type, $row, $locale);
            $row['_type'] = $type;
            $row['_type_label'] = $label;
            $slug = (string) ($row['slug'] ?? '');
            $row['slug'] = ($locale !== '' && $locale !== 'de' ? $locale . '/' : '') . $type . '/' . rawurlencode($slug);
            $row['title'] = $row['name'] ?? $label;
            $row['meta_description'] = $row['description'] ?? '';
            $row['_search_date'] = '';
        }
        unset($row);

        return $rows;
    }

    /**
     * Begriffe, deren übersetzter Name oder deren übersetzte Beschreibung alle Suchwörter enthält (4.4.0).
     *
     * @param array<int, array<string, mixed>> $rows Treffer im deutschen Text
     * @param string $visible Bedingung aus ThemeArchiveRepository::publicTermCondition() für den Alias `t`
     * @return array<int, array<string, mixed>>
     */
    private function addTranslatedTermMatches(array $rows, array $parsed, string $table, string $type, string $locale, string $visible): array
    {
        $known = array_map('intval', array_column($rows, 'id'));
        $ids = [];
        foreach ($locale !== '' && $locale !== 'de' ? Services\Content\Translation\TermTranslationService::getInstance()->all($type, $locale) : [] as $id => $term) {
            $haystack = mb_strtolower($term['name'] . ' ' . $term['description'], 'UTF-8');
            foreach ($parsed['words'] ?? [] as $word) {
                if (!str_contains($haystack, mb_strtolower((string) $word, 'UTF-8'))) {
                    continue 2;
                }
            }
            if (!in_array($id, $known, true)) {
                $ids[] = $id;
            }
        }
        if ($ids === [] || ($parsed['words'] ?? []) === []) {
            return $rows;
        }
        // Bedingung vor der Obergrenze: Begriffe ohne Archiv verdrängen keine sichtbaren.
        $found = Database::instance()->get_results("SELECT t.* FROM {$table} t WHERE t.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND {$visible} ORDER BY t.name ASC LIMIT 50", $ids) ?: [];

        return array_merge($rows, array_map(static fn (object $row): array => (array) $row, $found));
    }

    /**
     * Treffer aus Plugins (z. B. Message Center, Tools) über den Filter `search_results`.
     *
     * Aufruf: `search_results($results, $query, $limit, $context)` mit `$context = ['type', 'locale', 'source']`.
     * Jeder Treffer braucht `title` und `url` (absolute URL der eigenen Domain oder Pfad relativ zu
     * SITE_URL); optional `excerpt`, `_type` (Such-Scope, z. B. `messagecenter`), `_type_label` und
     * `date` (Veröffentlichungs- oder Änderungsdatum für „Neueste zuerst“). Die Relevanz berechnet der
     * Core aus Titel und Auszug; Plugins liefern nur Treffer, die alle Suchbegriffe enthalten.
     *
     * @return array<int, array<string, mixed>>
     */
    private function collectPluginSearchResults(string $query, string $type, string $locale): array
    {
        try {
            $rows = \CMS\Hooks::applyFilters('search_results', [], $query, 20, [
                'type' => $type,
                'locale' => $locale,
                'source' => 'search_page',
            ]);
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('search')->warning('Plugin-Suchergebnisse konnten nicht geladen werden.', [
                'exception' => $e,
            ]);
            return [];
        }

        if (!is_array($rows)) {
            return [];
        }

        $siteUrl = rtrim((string) SITE_URL, '/');
        $siteHost = strtolower((string) parse_url($siteUrl, PHP_URL_HOST));
        $results = [];
        foreach ($rows as $row) {
            if (!is_array($row) || count($results) >= self::MAX_PLUGIN_SEARCH_RESULTS) {
                continue;
            }

            $title = trim(\CMS\PlainText::stripTags((string) ($row['title'] ?? '')));
            $url = trim((string) ($row['url'] ?? ''));
            if ($title === '' || $url === '' || preg_match('/[\s<>"]/', $url) === 1) {
                continue;
            }

            if (preg_match('#^https?://#i', $url) === 1) {
                if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== $siteHost) {
                    continue;
                }
            } elseif (str_starts_with($url, '//') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
                continue;
            } else {
                $url = $siteUrl . '/' . ltrim($url, '/');
            }

            $resultType = strtolower(trim((string) ($row['_type'] ?? '')));
            $resultType = $resultType !== '' ? $resultType : 'plugin';
            if ($type !== '' && $resultType !== $type) {
                continue;
            }

            $description = trim((string) ($row['meta_description'] ?? $row['excerpt'] ?? ''));
            $row['title'] = $title;
            $row['url'] = $url;
            // Themes bauen Links teils aus `slug` (Pfad relativ zu SITE_URL) – beide Felder bereitstellen.
            $row['slug'] = str_starts_with($url, $siteUrl . '/') ? substr($url, strlen($siteUrl) + 1) : ltrim((string) parse_url($url, PHP_URL_PATH), '/');
            $row['excerpt'] = trim((string) ($row['excerpt'] ?? $description));
            $row['meta_description'] = $description;
            $row['_type'] = $resultType;
            $row['_type_label'] = trim((string) ($row['_type_label'] ?? '')) ?: 'Inhalt';
            $date = trim((string) ($row['date'] ?? ''));
            $row['_search_date'] = $date !== '' && strtotime($date) !== false ? $date : '';
            unset($row['_search_score']);
            $results[] = $row;
        }

        return $results;
    }

    public function renderContact(): void
    {
        $forms = Services\Forms\FormService::getInstance();

        if (Services\Forms\FormFrontendController::isFormPost()) {
            $form = $forms->findPublic(Services\Forms\FormService::normalizeKey((string) $_POST['cms_form']));
            if ($form !== null) {
                Services\Forms\FormFrontendController::instance()->handlePost($form, Services\Forms\FormRenderer::currentPath());
                return;
            }
        }

        if (Services\Forms\FormFrontendController::isOversizedPost() && ($form = $forms->contactForm($_GET)) !== null) {
            Services\Forms\FormFrontendController::instance()->handleOversizedPost($form);
            return;
        }

        // POST ohne Formular-Kennung: ältere Theme-Vorlagen verarbeiten ihr eigenes Formular weiterhin selbst.
        $this->renderContactView($forms->contactForm($_GET), true);
    }

    /** `/contact/<schlüssel>`: einzelnes Formular anzeigen bzw. verarbeiten. */
    public function renderContactForm(string $key): void
    {
        $form = Services\Forms\FormService::getInstance()->findPublic(Services\Forms\FormService::normalizeKey(rawurldecode($key)));
        if ($form === null) {
            $this->router->render404();
            return;
        }

        if (Services\Forms\FormFrontendController::isFormPost()) {
            Services\Forms\FormFrontendController::instance()->handlePost($form);
            return;
        }
        if (Services\Forms\FormFrontendController::isOversizedPost()) {
            Services\Forms\FormFrontendController::instance()->handleOversizedPost($form);
            return;
        }

        $this->renderContactView($form, false);
    }

    /** Frühere Plugin-URL `/kontakt/<schlüssel>` → 301 auf `/contact/<schlüssel>` (Sprache und Abfrage bleiben). */
    public function redirectLegacyContactForm(string $key): void
    {
        $target = Services\Forms\FormFrontendController::formPath(Services\Forms\FormService::normalizeKey(rawurldecode($key)), $this->router->getRequestLocale());
        $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
        $this->router->redirect($target . ($query !== '' ? '?' . $query : ''), 301);
    }

    /**
     * Kontaktseite bzw. Formularseite rendern: Theme-Vorlage `contact.php`, sonst veröffentlichte Seite
     * „contact“/„kontakt“ (Formular wird angehängt, falls die Seite keinen Formular-Block enthält),
     * sonst eine schlichte Seite mit dem Formular.
     *
     * @param array<string, mixed>|null $form
     */
    private function renderContactView(?array $form, bool $isContactPage): void
    {
        $themeManager = ThemeManager::instance();
        $locale = $this->getResolvedContentLocale();
        $renderForm = static fn(): string => $form !== null
            ? Services\Forms\FormRenderer::render($form, [
                'context' => 'page',
                'locale' => $locale,
                'action' => Services\Forms\FormRenderer::currentPath(),
                // Auf /contact/<schlüssel> ist die Formular-Überschrift bereits der Seitentitel.
                'show_heading' => $isContactPage,
            ])
            : '';
        $title = $form !== null && !$isContactPage
            ? (Services\Forms\FormI18n::pick($form['settings']['heading'] ?? [], $locale) ?: (string) $form['title'])
            : ($locale !== 'de' ? 'Contact' : 'Kontakt');

        if (is_file($themeManager->getThemePath() . 'contact.php')) {
            $themeManager->render('contact', [
                'title' => $title,
                'contactForm' => $form,
                'contactFormHtml' => $renderForm(),
                'isContactPage' => $isContactPage,
                'contentLocale' => $locale,
            ]);
            return;
        }

        if ($isContactPage) {
            foreach (['contact', 'kontakt'] as $slug) {
                $pageManager = PageManager::instance();
                $page = $pageManager->storedPageBySlug($slug, $locale);
                if ($page === null || !Services\Content\Publication::isPublic($page) || !$pageManager->pageMatchesLocaleAvailability($page, $locale)) {
                    continue;
                }

                $page = Services\ContentLocalizationService::getInstance()->localizePage($page, $locale);
                $content = !empty($page['content'])
                    ? $this->router->prepareRenderableContent((string)$page['content'], 'page', (int)($page['id'] ?? 0), ['access_row' => $page])
                    : '';
                if ($form !== null && !str_contains($content, 'data-cms-form="')) {
                    $content .= $renderForm();
                }
                $page['content'] = $content;

                $themeManager->render('page', ['page' => $page, 'contentLocale' => $locale]);
                return;
            }
        }

        if ($form === null) {
            $this->router->render404();
            return;
        }

        $themeManager->render('page', [
            'title' => $title,
            'page' => [
                'id' => 0,
                'title' => $title,
                'slug' => $isContactPage ? 'contact' : 'contact/' . $form['form_key'],
                'content' => $renderForm(),
                'meta_description' => '',
                'content_updated_at' => '',
            ],
            'contentLocale' => $locale,
        ]);
    }

    public function streamSiteTableExport(string $id, string $format): void
    {
        $tableId = (int)$id;
        if ($tableId <= 0 || !Services\SiteTableService::getInstance()->streamExportById($tableId, $format, true)) {
            $this->router->render404();
        }
    }

    private function redirectToArchive(string $type, string $slug): void
    {
        $query = $_GET;
        unset($query['category'], $query['tag']);
        $locale = $this->router->getRequestLocale();
        $table = Database::instance()->getPrefix() . Services\Content\Translation\TermTranslationService::TYPES[$type];
        $term = $locale !== 'de' ? Database::instance()->get_row("SELECT id, slug, slug_en FROM {$table} WHERE slug = ? LIMIT 1", [$slug]) : null;
        if ($term !== null) {
            $slug = (string) Services\Content\Translation\TermTranslationService::getInstance()->localize($type, (array) $term, $locale)['slug'];
        }
        $target = \cms_get_archive_path($type, $slug, $locale);
        if ($query !== []) {
            $target .= (str_contains($target, '?') ? '&' : '?') . http_build_query($query);
        }

        $this->router->redirect($target, 301);
    }

    public function renderBlogIndex(): void
    {
        $requestedCategory = trim(Request::stringFromGet('category'));
        if ($requestedCategory !== '') {
            $resolvedCategorySlug = $this->resolveRequestedCategorySlug($requestedCategory);
            // Ohne Archiv in dieser Sprache gleich 404 statt einer Weiterleitung, die den Begriff bestätigt (4.4.6).
            if ($resolvedCategorySlug === '' || !$this->termHasArchive('category', $resolvedCategorySlug)) {
                $this->router->render404();
                return;
            }

            // Filter-URL /blog?category=… ist Duplicate Content des Archivs: dauerhaft auf die kanonische Archiv-URL.
            $this->redirectToArchive('category', $resolvedCategorySlug);
            return;
        }

        $requestedTag = trim(Request::stringFromGet('tag'));
        if ($requestedTag !== '') {
            $resolvedTagSlug = $this->resolveRequestedTagSlug($requestedTag);
            // Bis zur Übernahme der Freitext-Schlagwörter kann es das Archiv auch ohne Eintrag geben; dann entscheidet das Archiv selbst.
            if ($resolvedTagSlug === '' || ($this->archiveRepository->legacyTagsMigrated() && !$this->termHasArchive('tag', $resolvedTagSlug))) {
                $this->router->render404();
                return;
            }

            // Filter-URL /blog?tag=… ist Duplicate Content des Archivs: dauerhaft auf die kanonische Archiv-URL.
            $this->redirectToArchive('tag', $resolvedTagSlug);
            return;
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();
        $locale = $this->getResolvedContentLocale();
        $localeFilter = $this->buildPostLocaleAvailabilityExpression('p', $locale);
        $perPage = $this->configuredPostsPerPage(9);
        // 4.3.6 (CORE-01): wie alle Archive `?page=N` (Paginator des Themes, Canonical), `?p=N` bleibt für alte Links gültig.
        $page = $this->requestedListPage();
        $publication = \cms_post_publication_where('p');
        // Gesamtzahl aus dem Übersichts-Cache (Zählung über idx_status_locale_* ohne Zeilenzugriff, bei 46.500 Beiträgen dennoch
        // je Aufruf alle Indexeinträge).
        $total = $this->archiveRepository->listStats('blog', $locale, $localeFilter, static fn (): array => [
            'total' => (int) $db->get_var("SELECT COUNT(*) FROM {$prefix}posts p WHERE {$publication} AND {$localeFilter}"),
        ])['total'] ?? 0;
        $hiddenIds = $this->readableHiddenPosts($locale);
        $total += count($hiddenIds);
        $totalPages = max(1, (int) ceil($total / $perPage));
        // 4.3.6 (CORE-07, PERF-20): Seiten hinter der letzten sind 404 wie in den Archiven. Vorher wurde ?p=99999 auf die letzte Seite
        // geklemmt (Status 200, Canonical ?p=99999) und löste damit für jede große Zahl die teuerste Abfrage aus.
        if ($page > $totalPages) {
            $this->router->render404();
            return;
        }
        // Audit 4.3.6 (PERF-06): Bedingte Anfragen erst auswerten, wenn feststeht, dass die Antwort 200 wäre (RFC 9110, 13.1.2):
        // sonst erhielten /blog?category=<unbekannt>, /blog?page=<hinter der letzten> oder „If-None-Match: *“ ein 304 statt 404
        // bzw. der Weiterleitung. Die Gesamtzahl kommt aus dem Übersichts-Cache, die Seitenabfrage folgt erst danach.
        if (!$this->router->sendConditionalListingHeaders('blog')) {
            return;
        }
        $offset = ($page - 1) * $perPage;
        // 4.3.6 (PERF-20, CORE-07): Deferred Join. Erst nur IDs über den Index in Sortierreihenfolge (published_at, bei Gleichstand id,
        // beides absteigend), ganze Zeilen samt LONGTEXT nur für die Seite. Vorher las OFFSET n alle n + 9 Zeilen komplett
        // (60.000 Beiträge, OFFSET 45.000: 788 statt 15 ms). Die Gleichstand-Regel verhindert doppelte und fehlende Beiträge über
        // Seiten hinweg bei gleichem Datum (z. B. nach einem Import).
        // MySQL 8.0 wählte ohne Hinweis idx_status_published und las für jede übersprungene Zeile den Datensatz, um has_locale_* zu
        // prüfen (25.000 Beiträge, letzte Seite: 77 statt 17 ms); der Optimizer-Hinweis nennt den Index (status, has_locale_*,
        // published_at), aus dem die IDs ohne Zeilenzugriff kommen. MariaDB wählt ihn selbst und überliest den Hinweis; fehlt der Index,
        // gibt MySQL nur eine Warnung aus.
        $indexHint = in_array($locale, ['de', 'en'], true) && str_contains($localeFilter, 'has_locale_' . $locale)
            ? '/*+ INDEX(p idx_status_locale_' . $locale . ') */ '
            : '';
        $sortKey = $this->archiveRepository->postSortKey('p');
        $pickSql = self::pickWithHidden(
            "SELECT {$indexHint}p.id, {$sortKey} AS sort_at
                  FROM {$prefix}posts p
                 WHERE {$publication} AND {$localeFilter}
                 ORDER BY {$sortKey} DESC, p.id DESC",
            $hiddenIds,
            $sortKey,
            $perPage,
            $offset
        );
        $posts = $db->get_results(
            // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string -- Werte über Platzhalter; Spalten- und Sprachausdruck aus fester Liste bzw. geprüftem Sprachcode, LIMIT als Ganzzahl
            "SELECT p.*, c.name AS category_name, " . $this->categorySlugSelectExpression($locale) . ",
                    " . \cms_post_author_name_sql($locale) . " AS author_name
             FROM (
                {$pickSql}
             ) pick
             JOIN {$prefix}posts p ON p.id = pick.id
             LEFT JOIN {$prefix}users u ON u.id = p.author_id
             LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id
             ORDER BY pick.sort_at DESC, pick.id DESC"
        ) ?: [];

        ThemeManager::instance()->render('blog', [
            'posts' => Services\Access\ContentAccess::redactRows($posts, 'post'),
            'total' => $total,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'perPage' => $perPage,
        ]);
    }

    /**
     * 4.3.6 (CORE-01): Seitenzahl einer öffentlichen Liste aus `?page=N` (Paginator des Themes, Canonical) oder `?p=N` (alte Links),
     * mindestens 1.
     */
    private function requestedListPage(): int
    {
        $raw = $_GET['page'] ?? $_GET['p'] ?? 1;

        return is_scalar($raw) ? max(1, (int) $raw) : 1;
    }

    /**
     * Verborgene Beiträge mit Zugriffsregel, die diese Person lesen darf (4.6.1), mit Fassung in dieser Sprache, die neuesten zuerst. Ihre
     * Zahl kommt zur Gesamtzahl der Liste dazu.
     *
     * @param string $condition Auswahl der Liste für den Alias `h`, ohne Platzhalter
     * @return list<int>
     */
    private function readableHiddenPosts(string $locale, string $condition = '1 = 1'): array
    {
        return Services\Access\ContentAccess::readableHidden('post', $this->buildPostLocaleAvailabilityExpression('h', $locale) . " AND {$condition}");
    }

    /**
     * @param non-empty-list<int> $ids
     * @param string $sortKey Sortierschlüssel für den Alias `p`
     */
    private static function hiddenPick(array $ids, string $sortKey): string
    {
        return "SELECT p.id, {$sortKey} AS sort_at FROM " . Database::instance()->getPrefix() . 'posts p WHERE p.id IN (' . implode(', ', $ids) . ')';
    }

    /**
     * Nummern einer Listenseite. Verborgene Beiträge kommen mit `UNION ALL` dazu: Ein ODER über zwei Status verlöre die Sortierung aus dem Index.
     *
     * @param string $published Abfrage mit `id` und `sort_at`, sortiert, ohne LIMIT
     * @param list<int> $hiddenIds verborgene Beiträge derselben Auswahl, die neuesten zuerst; ohne bleibt es bei der einen Abfrage
     * @param string $sortKey Sortierschlüssel der Liste für den Alias `p`
     */
    private static function pickWithHidden(string $published, array $hiddenIds, string $sortKey, int $perPage, int $offset): string
    {
        if ($hiddenIds === []) {
            return "{$published}
                 LIMIT {$perPage} OFFSET {$offset}";
        }
        $limit = $perPage + $offset;
        if ($sortKey === 'p.published_at') {
            // Gleiche Reihenfolge wie die Nummern: Weiter hinten steht keine, die auf diese Seite gehört.
            $hiddenIds = array_slice($hiddenIds, 0, $limit);
        }
        $hidden = self::hiddenPick($hiddenIds, $sortKey);

        return "SELECT part.id, part.sort_at
                  FROM (SELECT pub.id, pub.sort_at FROM ({$published} LIMIT {$limit}) pub
                        UNION ALL {$hidden}) part
                 ORDER BY part.sort_at DESC, part.id DESC
                 LIMIT {$perPage} OFFSET {$offset}";
    }

    /**
     * Zeilen eines Archivs. Mit Suchbegriff liest die Abfrage jeden Beitrag des Begriffs samt Inhalt: dann mit Zeitlimit und begrenzter
     * Gleichzeitigkeit wie die Seitensuche ohne Index. Bricht sie ab, ist der Hinweis schon ausgegeben (null).
     *
     * @param list<mixed> $params
     * @return list<object>|null
     */
    private function archiveRows(string $sql, array $params, string $query): ?array
    {
        if ($query === '') {
            return Database::instance()->get_results($sql, $params) ?: [];
        }

        $rows = Services\SiteSearchService::getInstance()->limitedRows($sql, $params, 'posts');
        if ($rows === null) {
            Services\SiteSearchService::renderUnavailable($query, 503);

            return null;
        }

        return array_map(static fn(array $row): object => (object) $row, $rows);
    }

    public function renderCategoryArchive(string $slug): void
    {
        $slug = trim(rawurldecode($slug));
        if ($slug === '') {
            $this->router->render404();
            return;
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();
        $locale = $this->getResolvedContentLocale();
        $terms = Services\Content\Translation\TermTranslationService::getInstance();
        $category = $db->get_row(
            "SELECT id, name, slug, slug_en, description, parent_id
             FROM {$prefix}post_categories
             WHERE id = ? OR slug = ? OR (slug_en IS NOT NULL AND slug_en != '' AND slug_en = ?)
             ORDER BY (id = ?) DESC
             LIMIT 1",
            [$translatedId = $terms->idBySlug('category', $slug, $locale), $slug, $slug, $translatedId]
        );

        if ($category === null) {
            $this->router->render404();
            return;
        }

        $categoryData = (array) $category;
        $categoryData['slug_de'] = trim((string) ($categoryData['slug'] ?? ''));
        $categoryData['slug_en'] = trim((string) ($categoryData['slug_en'] ?? ''));
        $categoryData = $terms->localize('category', $categoryData, $locale);

        $query = mb_substr(trim(Request::stringFromGet('q')), 0, 120);
        $page = $this->requestedListPage();
        $perPage = $this->configuredPostsPerPage(10);
        if ($query !== '' && Services\SiteSearchService::rejectThrottled($query)) {
            return;
        }

        $categoryIds = $this->archiveRepository->getCategoryArchiveIds((int) ($category->id ?? 0));
        if ($categoryIds === []) {
            $categoryIds = [(int) ($category->id ?? 0)];
        }

        // Audit 4.2 NEW-01 (Lasttest AP-12): Beiträge der Kategorie (Haupt- oder Zusatzkategorie) zuerst über die Indizes idx_category
        // und idx_category_id, statt für jeden veröffentlichten Beitrag „category_id IN … OR EXISTS …“ auszuwerten (50.000 Beiträge:
        // 0,6 bis 0,8 s je Abfrage). Die Veröffentlichungs- und Sprachbedingung wird danach an der Beitragszeile geprüft (Primärschlüssel).
        $categoryPlaceholders = implode(',', array_fill(0, count($categoryIds), '?'));
        $categoryPostsSql = "(SELECT id FROM {$prefix}posts WHERE category_id IN ({$categoryPlaceholders})
             UNION SELECT post_id FROM {$prefix}post_category_rel WHERE category_id IN ({$categoryPlaceholders}))";
        $localeFilter = $this->buildPostLocaleAvailabilityExpression('p', $locale);
        // 4.6.1: Mit Suchbegriff liest die Abfrage ohnehin alle Beiträge der Kategorie, verborgene für Berechtigte gleich mit. Ohne kommen sie
        // getrennt dazu, die Gesamtzahl im gemeinsamen Zwischenspeicher bleibt die der Gäste.
        $where = [$query !== '' ? Services\Access\ContentAccess::listSql('p', 'post') : \cms_post_publication_where('p'), $localeFilter];
        $categoryList = implode(', ', array_map(intval(...), $categoryIds));
        $hiddenIds = $query === ''
            ? $this->readableHiddenPosts($locale, "(h.category_id IN ({$categoryList}) OR EXISTS (SELECT 1 FROM {$prefix}post_category_rel hr WHERE hr.post_id = h.id AND hr.category_id IN ({$categoryList})))")
            : [];
        $params = array_merge($categoryIds, $categoryIds);

        if ($query !== '') {
            $where[] = $this->buildLocalizedPostSearchClause('p', $locale);
            $like = '%' . \cms_escape_like($query) . '%';
            array_push($params, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $where);
        // Immer ausdrücklich erst die Beiträge der Kategorie (wie Kategorie-Feed und Admin-Beitragsliste). Mit Suchbegriff muss ohnehin
        // jede Zeile gelesen werden (LIKE auf Titel, Auszug, Inhalt; 50.000 Beiträge: 0,8 statt 2,2 s je Abfrage). 4.3.6 (PERF-05):
        // Ohne Suchbegriff wählte MySQL 8.0 bei 25.000 Beiträgen sonst den Einstieg über posts mit idx_expires (8.334 Zeilen, 5 %
        // gefiltert) statt über die Kategorie; MariaDB war schon vorher richtig.
        $joinOrder = 'STRAIGHT_JOIN ';
        // 4.3.10: Ohne Suchbegriff läuft die Zählung über idx_status_locale_* (status, has_locale_*, published_at) und gleicht die Nummern
        // mit den Beiträgen der Kategorie ab. Über den Primärschlüssel las die Datenbank jeden Beitrag der Kategorie, und bei langen
        // Texten liegen die Zeilen weit verstreut (20.000 Beiträge mit je 10 KB: 2,5 s je Aufruf). Das Ergebnis steht im
        // Übersichts-Cache; der Schlüssel nennt die Kategorien, weil sich Unterkategorien ändern können.
        $indexHint = in_array($locale, ['de', 'en'], true) && str_contains($localeFilter, 'has_locale_' . $locale)
            ? 'idx_status_locale_' . $locale
            : '';
        if ($query === '') {
            sort($categoryIds);
            $total = (int) ($this->archiveRepository->listStats(
                'category:' . (int) ($category->id ?? 0) . ':' . md5(implode(',', $categoryIds)),
                $locale,
                $localeFilter,
                static fn (): array => ['total' => (int) $db->get_var(
                    $indexHint !== ''
                        ? "SELECT /*+ INDEX(p {$indexHint}) */ STRAIGHT_JOIN COUNT(*) FROM {$prefix}posts p JOIN {$categoryPostsSql} cat ON cat.id = p.id WHERE {$whereSql}"
                        : "SELECT STRAIGHT_JOIN COUNT(*) FROM {$categoryPostsSql} cat JOIN {$prefix}posts p ON p.id = cat.id WHERE {$whereSql}",
                    $params
                )]
            )['total'] ?? 0);
        } else {
            $countRow = $this->archiveRows(
                "SELECT {$joinOrder}COUNT(*) AS total
                 FROM {$categoryPostsSql} cat
                 JOIN {$prefix}posts p ON p.id = cat.id
                 WHERE {$whereSql}",
                $params,
                $query
            );
            if ($countRow === null) {
                return;
            }
            $total = (int) ($countRow[0]->total ?? 0);
        }
        $publicTotal = $total;
        $total += count($hiddenIds);
        $totalPages = max(1, (int) ceil($total / $perPage));
        if (($query === '' && $total === 0) || $page > $totalPages) {
            $this->router->render404();
            return;
        }
        // Audit 4.3.6 (PERF-06): erst jetzt steht fest, dass Kategorie und Seite existieren (sonst 304 statt 404 bei
        // „If-None-Match: *“ oder einem If-Modified-Since in der Zukunft); die Liste selbst wird bei 304 nicht geladen.
        if (!$this->router->sendConditionalListingHeaders('category')) {
            return;
        }
        $offset = ($page - 1) * $perPage;
        $partOffset = $offset;

        // Sortiert werden nur IDs, ganze Zeilen nur für die Seite; p.id DESC macht die Reihenfolge bei gleichem Datum eindeutig (kein
        // Doppeln über Seiten). Ohne Suchbegriff der Sortierschlüssel COALESCE(published_at, created_at) in zwei getrennten Teilen: mit
        // Datum ist er published_at, created_at gilt nur für Beiträge ohne Veröffentlichungsdatum (50.000 Beiträge, Kategorie mit 9.900:
        // 35 statt 440 ms). Beide Teile beginnen bei den Beiträgen der Kategorie und lesen die Beitragszeile über den Primärschlüssel.
        // 4.3.10: Ab 200 Beiträgen und ohne Beiträge ohne Datum liest die Liste idx_status_locale_* in Sortierreihenfolge und bricht nach
        // der Seite ab; kleine Kategorien sind über ihre Beiträge schneller gefunden.
        if ($query === '' && $indexHint !== '' && $publicTotal > 200 && !$this->archiveRepository->hasUndatedPublishedPosts()) {
            $pickSql = "SELECT /*+ INDEX(p {$indexHint}) */ STRAIGHT_JOIN p.id, p.published_at AS sort_at
                  FROM {$prefix}posts p
                  JOIN {$categoryPostsSql} cat ON cat.id = p.id
                 WHERE {$whereSql}
                 ORDER BY p.published_at DESC, p.id DESC
                 LIMIT " . ($hiddenIds === [] ? "{$perPage} OFFSET {$offset}" : (string) ($perPage + $offset));
            $pickParams = $params;
            $partOffset = $hiddenIds === [] ? 0 : $offset;
        } elseif ($query === '') {
            $pickSql = "SELECT STRAIGHT_JOIN p.id, p.published_at AS sort_at
                  FROM {$categoryPostsSql} cat
                  JOIN {$prefix}posts p ON p.id = cat.id
                 WHERE {$whereSql} AND p.published_at IS NOT NULL
                UNION ALL
                SELECT STRAIGHT_JOIN p.id, p.created_at AS sort_at
                  FROM {$categoryPostsSql} cat
                  JOIN {$prefix}posts p ON p.id = cat.id
                 WHERE {$whereSql} AND p.published_at IS NULL";
            $pickParams = array_merge($params, $params);
        } else {
            $pickSql = "SELECT STRAIGHT_JOIN p.id, COALESCE(p.published_at, p.created_at) AS sort_at
                  FROM {$categoryPostsSql} cat
                  JOIN {$prefix}posts p ON p.id = cat.id
                 WHERE {$whereSql}";
            $pickParams = $params;
        }
        if ($hiddenIds !== []) {
            $pickSql = "SELECT pub.id, pub.sort_at FROM ({$pickSql}) pub
                UNION ALL
                " . self::hiddenPick($hiddenIds, 'COALESCE(p.published_at, p.created_at)');
        }
        $posts = $this->archiveRows(
            // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string -- Werte über Platzhalter; Spalten- und Sprachausdruck aus fester Liste bzw. geprüftem Sprachcode, LIMIT als Ganzzahl
            "SELECT p.*, c.name AS category_name, " . $this->categorySlugSelectExpression($locale) . ",
                    " . \cms_post_author_name_sql($locale) . " AS author_name
             FROM (
                SELECT part.id, part.sort_at
                  FROM ({$pickSql}) part
                 ORDER BY part.sort_at DESC, part.id DESC
                 LIMIT {$perPage} OFFSET {$partOffset}
             ) pick
             JOIN {$prefix}posts p ON p.id = pick.id
             LEFT JOIN {$prefix}users u ON u.id = p.author_id
             LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id
             ORDER BY pick.sort_at DESC, pick.id DESC",
            $pickParams,
            $query
        );
        if ($posts === null) {
            return;
        }

        ThemeManager::instance()->render('category', [
            'category' => $categoryData,
            'posts' => Services\Access\ContentAccess::redactRows($posts, 'post'),
            'query' => $query,
            'total' => $total,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'perPage' => $perPage,
        ]);
    }

    public function renderCategoryArchiveIndex(): void
    {
        $locale = $this->getResolvedContentLocale();
        $query = trim(Request::stringFromGet('q'));
        $page = max(1, (int) ($_GET['page'] ?? $_GET['p'] ?? 1));
        $perPage = self::CATEGORY_INDEX_PER_PAGE;
        $overview = $this->buildArchiveOverviewPage(
            $this->archiveRepository->getPublishedCategoryOverview($locale, $this->buildPostLocaleAvailabilityExpression('p', $locale)),
            $query,
            $page,
            $perPage
        );
        if ($overview === null) {
            $this->router->render404();
            return;
        }

        ThemeManager::instance()->render('category', [
            'category' => [
                'name' => $locale !== 'de' ? 'Categories' : 'Kategorien',
                'slug' => '',
                'description' => $locale !== 'de'
                    ? 'Browse all editorial categories and jump directly into the right topic cluster.'
                    : 'Alle Themenbereiche im Überblick – direkt zum passenden Fachbereich springen.',
            ],
            'posts' => [],
            'query' => $query,
            'total' => $overview['total'],
            'currentPage' => $overview['currentPage'],
            'totalPages' => $overview['totalPages'],
            'perPage' => $perPage,
            'isOverview' => true,
            'overviewItems' => $overview['items'],
        ]);
    }

    public function renderTagArchive(string $slug): void
    {
        $normalizedSlug = $this->archiveRepository->normalizeArchiveSlug(rawurldecode($slug));
        // 4.3.6 (PERF-02): Schlagwort-Slugs haben höchstens 100 Zeichen (post_tags.slug), aus dem Freitext posts.tags höchstens 200.
        // Längere Adressen sind ohne Datenbankzugriff 404 (vorher landete jeder Slug bis zur Länge der Adresse im Fehltreffer-Merker).
        if ($normalizedSlug === '' || strlen($normalizedSlug) > ThemeArchiveRepository::LEGACY_TAG_SLUG_MAX_LENGTH) {
            $this->router->render404();
            return;
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();
        $locale = $this->getResolvedContentLocale();
        $query = mb_substr(trim(Request::stringFromGet('q')), 0, 120);
        $page = $this->requestedListPage();
        $perPage = $this->configuredPostsPerPage(10);

        $terms = Services\Content\Translation\TermTranslationService::getInstance();
        // Länger als die Spalte post_tags.slug: kein Schlagwort-Eintrag möglich (nur noch der Freitext bis zur Übernahme).
        $tagRow = strlen($normalizedSlug) > ThemeArchiveRepository::TAG_SLUG_MAX_LENGTH ? null : $db->get_row(
            "SELECT id, name, slug, slug_en, description
             FROM {$prefix}post_tags
             WHERE id = ? OR slug = ? OR (slug_en IS NOT NULL AND slug_en != '' AND slug_en = ?)
             ORDER BY (id = ?) DESC
             LIMIT 1",
            [$translatedId = $terms->idBySlug('tag', $normalizedSlug, $locale), $normalizedSlug, $normalizedSlug, $translatedId]
        );

        if ($tagRow !== null) {
            if ($query !== '' && Services\SiteSearchService::rejectThrottled($query)) {
                return;
            }
            $tagId = (int) ($tagRow->id ?? 0);
            $localeFilter = $this->buildPostLocaleAvailabilityExpression('p', $locale);
            // 4.6.1: verborgene Beiträge für Berechtigte wie im Kategorie-Archiv.
            $where = [$query !== '' ? Services\Access\ContentAccess::listSql('p', 'post') : \cms_post_publication_where('p'), $localeFilter, 'ptr.tag_id = ?'];
            $hiddenIds = $query === '' ? $this->readableHiddenPosts($locale, "EXISTS (SELECT 1 FROM {$prefix}post_tag_rel hr WHERE hr.post_id = h.id AND hr.tag_id = {$tagId})") : [];
            $params = [$tagId];

            if ($query !== '') {
                $where[] = $this->buildLocalizedPostSearchClause('p', $locale);
                $like = '%' . \cms_escape_like($query) . '%';
                array_push($params, $like, $like, $like);
            }

            $whereSql = implode(' AND ', $where);
            // Zuordnungen des Schlagworts zuerst (eindeutig je Beitrag, kein DISTINCT nötig). `unsorted` zählt Zuordnungen ohne
            // Sortierschlüssel `sort_at` (Schreiber ohne Pflege, Übernahme ausstehend); dann sortiert die Liste über die Beiträge.
            $countSql = "SELECT STRAIGHT_JOIN COUNT(*) AS total, COALESCE(SUM(ptr.sort_at IS NULL), 0) AS unsorted
                 FROM {$prefix}post_tag_rel ptr
                 JOIN {$prefix}posts p ON p.id = ptr.post_id
                 WHERE {$whereSql}";
            if ($query !== '') {
                $countRows = $this->archiveRows($countSql, $params, $query);
                if ($countRows === null) {
                    return;
                }
            }
            $countRow = static function () use ($db, $countSql, $params): array {
                $row = $db->get_row($countSql, $params);

                return ['total' => (int) ($row->total ?? 0), 'unsorted' => (int) ($row->unsorted ?? 0)];
            };
            $stats = $query === ''
                ? $this->archiveRepository->listStats('tag:' . $tagId, $locale, $localeFilter, $countRow)
                : ['total' => (int) ($countRows[0]->total ?? 0), 'unsorted' => (int) ($countRows[0]->unsorted ?? 0)];
            $total = (int) ($stats['total'] ?? 0) + count($hiddenIds);

            $totalPages = max(1, (int) ceil($total / $perPage));
            if (($query === '' && $total === 0) || $page > $totalPages) {
                $this->router->render404();
                return;
            }
            // Audit 4.3.6 (PERF-06): bedingte Anfrage erst, wenn Schlagwort und Seite existieren (wie bei Kategorien).
            if (!$this->router->sendConditionalListingHeaders('tag')) {
                return;
            }
            $offset = ($page - 1) * $perPage;

            // 4.3.6 (PERF-18, PERF-20, CORE-07): Deferred Join in der Reihenfolge des Index idx_post_tag_rel_tag_sort
            // (tag_id, sort_at, post_id): sort_at = COALESCE(published_at, created_at) des Beitrags (Schema v29, gepflegt beim Speichern).
            // Vorher sortierte die Liste alle Beiträge des Schlagworts per temporärer Tabelle und filesort nach COALESCE(…).
            // Fehlt sort_at bei einer Zuordnung, sortiert sie nach dem Schlüssel der Beiträge (richtig, nur langsamer).
            // 4.3.10: Hintere Seiten lesen über diesen Weg jeden übersprungenen Beitrag aus der Tabelle, bei langen Texten weit
            // verstreut (20.000 Beiträge mit je 10 KB, letzte Seite: 0,6 s). Ab 200 übersprungenen Beiträgen deshalb über
            // idx_status_locale_* wie im Kategorie-Archiv; sort_at ist ohne Beiträge ohne Datum gleich published_at.
            $indexHint = in_array($locale, ['de', 'en'], true) && str_contains($localeFilter, 'has_locale_' . $locale)
                ? 'idx_status_locale_' . $locale
                : '';
            $deepPage = $query === '' && $offset >= 200 && $indexHint !== '' && !$this->archiveRepository->hasUndatedPublishedPosts();
            $pickSql = $deepPage
                ? "SELECT /*+ INDEX(p {$indexHint}) */ STRAIGHT_JOIN p.id, p.published_at AS sort_at
                     FROM {$prefix}posts p
                     JOIN {$prefix}post_tag_rel ptr ON ptr.post_id = p.id
                    WHERE {$whereSql}
                    ORDER BY p.published_at DESC, p.id DESC"
                : ((int) ($stats['unsorted'] ?? 1) === 0
                ? "SELECT STRAIGHT_JOIN ptr.post_id AS id, ptr.sort_at
                     FROM {$prefix}post_tag_rel ptr
                     JOIN {$prefix}posts p ON p.id = ptr.post_id
                    WHERE {$whereSql}
                    ORDER BY ptr.sort_at DESC, ptr.post_id DESC"
                : "SELECT STRAIGHT_JOIN p.id, COALESCE(p.published_at, p.created_at) AS sort_at
                     FROM {$prefix}post_tag_rel ptr
                     JOIN {$prefix}posts p ON p.id = ptr.post_id
                    WHERE {$whereSql}
                    ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC");
            $pickSql = self::pickWithHidden($pickSql, $hiddenIds, 'COALESCE(p.published_at, p.created_at)', $perPage, $offset);
            $posts = $this->archiveRows(
                // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string -- Werte über Platzhalter; Spalten- und Sprachausdruck aus fester Liste bzw. geprüftem Sprachcode, LIMIT als Ganzzahl
                "SELECT p.*, c.name AS category_name, " . $this->categorySlugSelectExpression($locale) . ",
                        " . \cms_post_author_name_sql($locale) . " AS author_name
                 FROM ({$pickSql}) pick
                 JOIN {$prefix}posts p ON p.id = pick.id
                 LEFT JOIN {$prefix}users u ON u.id = p.author_id
                 LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id
                 ORDER BY pick.sort_at DESC, pick.id DESC",
                $params,
                $query
            );
            if ($posts === null) {
                return;
            }

            $tagSlugDe = trim((string) ($tagRow->slug ?? $normalizedSlug));
            $tagSlugEn = trim((string) ($tagRow->slug_en ?? ''));
            $localizedTag = $terms->localize('tag', (array) $tagRow, $locale);

            ThemeManager::instance()->render('tag', [
                'tag' => [
                    'id' => $tagId,
                    'name' => (string) ($localizedTag['name'] ?? str_replace('-', ' ', $normalizedSlug)),
                    'slug' => (string) $localizedTag['slug'],
                    'slug_de' => $tagSlugDe,
                    'slug_en' => $tagSlugEn,
                    // 4.3.6 (THEME-25): Beschreibung aus der Schlagwort-Verwaltung (Vorlage und Meta-Beschreibung), ohne zusätzliche Abfrage.
                    'description' => trim((string) ($localizedTag['description'] ?? '')),
                ],
                'posts' => Services\Access\ContentAccess::redactRows($posts, 'post'),
                'query' => $query,
                'total' => $total,
                'currentPage' => $page,
                'totalPages' => $totalPages,
                'perPage' => $perPage,
            ]);
            return;
        }

        // 4.3.6 (PERF-02): Unbekannter Slug. Nach der Übernahme der Freitext-Schlagwörter nach post_tag_rel (Schema v29) gibt es keine
        // Schlagwörter nur in posts.tags mehr: sofort 404. Vorher lud jede zufällige /tag/xyz-Adresse alle veröffentlichten Beiträge
        // mit Schlagwörtern ohne LIMIT und zerlegte sie in PHP (25.000 Beiträge: 0,4 s je Aufruf). Bis zur Übernahme bleibt die
        // Suche im Freitext; ein Fehltreffer wird je Slug gemerkt, bis sich Beiträge ändern.
        if ($this->archiveRepository->legacyTagsMigrated() || (Services\Access\ContentAccess::readableHidden('post') === [] && $this->archiveRepository->isLegacyTagMiss($normalizedSlug))) {
            $this->router->render404();
            return;
        }

        // Legacy-Fallback (Tags nur als Freitext in posts.tags): zuerst nur ID und Tag-Feld laden,
        // Volltextzeilen anschließend nur für die passenden Beiträge.
        $publicationWhere = Services\Access\ContentAccess::listSql('p', 'post') . " AND " . $this->buildPostLocaleAvailabilityExpression('p', $locale);
        $tagRows = $db->get_results(
            "SELECT p.id, p.tags FROM {$prefix}posts p
               WHERE {$publicationWhere} AND p.tags IS NOT NULL AND p.tags != ''"
        ) ?: [];

        $matchingIds = [];
        $resolvedTagName = '';
        foreach ($tagRows as $tagRow) {
            foreach ($this->archiveRepository->parsePostTags((string) ($tagRow->tags ?? '')) as $tag) {
                if (($tag['slug'] ?? '') !== $normalizedSlug) {
                    continue;
                }

                if ($resolvedTagName === '') {
                    $resolvedTagName = (string) ($tag['name'] ?? '');
                }

                $matchingIds[] = (int) ($tagRow->id ?? 0);
                break;
            }
        }
        unset($tagRows);

        if ($matchingIds === []) {
            $this->archiveRepository->rememberLegacyTagMiss($normalizedSlug);
            $this->router->render404();
            return;
        }

        $placeholders = implode(',', array_fill(0, count($matchingIds), '?'));
        $rows = $db->get_results(
            "SELECT p.*, c.name AS category_name,
                    " . \cms_post_author_name_sql($locale) . " AS author_name
             FROM {$prefix}posts p
             LEFT JOIN {$prefix}users u ON u.id = p.author_id
             LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id
               WHERE p.id IN ({$placeholders}) AND {$publicationWhere}
             ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC",
            $matchingIds
        ) ?: [];

        $allMatchingPosts = [];
        $matchingPosts = [];

        // Erst schwärzen, dann suchen: Gesperrter Text zählt nicht als Treffer.
        foreach (Services\Access\ContentAccess::redactRows($rows, 'post') as $row) {
            $post = (array) $row;
            $allMatchingPosts[] = (object) $post;

            if ($this->matchesArchiveSearch($post, $query, $locale)) {
                $matchingPosts[] = (object) $post;
            }
        }

        if ($allMatchingPosts === []) {
            $this->router->render404();
            return;
        }

        $total = count($matchingPosts);
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $this->router->render404();
            return;
        }
        if (!$this->router->sendConditionalListingHeaders('tag')) {
            return;
        }
        $offset = ($page - 1) * $perPage;
        $posts = array_slice($matchingPosts, $offset, $perPage);

        ThemeManager::instance()->render('tag', [
            'tag' => [
                'name' => $resolvedTagName !== '' ? $resolvedTagName : str_replace('-', ' ', $normalizedSlug),
                'slug' => $normalizedSlug,
            ],
            'posts' => $posts,
            'query' => $query,
            'total' => $total,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'perPage' => $perPage,
        ]);
    }

    public function renderTagArchiveIndex(): void
    {
        $locale = $this->getResolvedContentLocale();
        $query = trim(Request::stringFromGet('q'));
        $page = max(1, (int) ($_GET['page'] ?? $_GET['p'] ?? 1));
        $perPage = self::TAG_INDEX_PER_PAGE;
        $overview = $this->buildArchiveOverviewPage(
            $this->archiveRepository->getPublishedTagOverview($locale, $this->buildPostLocaleAvailabilityExpression('p', $locale)),
            $query,
            $page,
            $perPage
        );
        if ($overview === null) {
            $this->router->render404();
            return;
        }

        ThemeManager::instance()->render('tag', [
            'tag' => [
                'name' => $locale !== 'de' ? 'Tags' : 'Schlagwörter',
                'slug' => '',
                'description' => $locale !== 'de'
                    ? 'Explore recurring topics, tools, releases and keyword clusters across the blog.'
                    : 'Alle Schlagwörter im Überblick – ideal für Serien, Tools, Releases und wiederkehrende Themen.',
            ],
            'posts' => [],
            'query' => $query,
            'total' => $overview['total'],
            'currentPage' => $overview['currentPage'],
            'totalPages' => $overview['totalPages'],
            'perPage' => $perPage,
            'isOverview' => true,
            'overviewItems' => $overview['items'],
        ]);
    }

    public function renderAuthorsIndex(): void
    {
        ThemeManager::instance()->render('authors');
    }

    public function renderHtmlSitemap(): void
    {
        ThemeManager::instance()->render('sitemap');
    }

    public function renderAuthorPage(string $identifier): void
    {
        $viewerIsLoggedIn = \CMS\Auth::instance()->isLoggedIn();
        $author = $this->resolveAuthorPageProfile($identifier, $viewerIsLoggedIn);

        if ($author === null) {
            $this->router->render404();
            return;
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();
        $locale = $this->getResolvedContentLocale();
        $perPage = $this->configuredPostsPerPage(10);
        $authorId = (int)($author['id'] ?? 0);
        $localeFilter = $this->buildPostLocaleAvailabilityExpression('p', $locale);

        $publication = \cms_post_publication_where('p');
        // 4.3.6 (PERF-21): Index je Sprache (author_id, status, has_locale_*, published_at; Schema v29, SchemaV29::LOCALE_INDEXES):
        // Zählung und IDs der Liste ganz aus dem Index. Über (author_id, status, published_at) las die Datenbank für jede gezählte
        // und jede übersprungene Zeile den Datensatz, um has_locale_* zu prüfen (54.000 Beiträge eines Autors, letzte Seite:
        // MariaDB 814 ms). MySQL 8.0 bekommt den Index als Optimizer-Hinweis (wie der Blog), MariaDB wählt ihn selbst und überliest
        // den Hinweis; fehlt der Index (Datenbank-Update ausstehend), gibt MySQL nur eine Warnung aus.
        $indexHint = in_array($locale, ['de', 'en'], true) && str_contains($localeFilter, 'has_locale_' . $locale)
            ? '/*+ INDEX(p idx_posts_author_locale_' . $locale . ') */ '
            : '';
        // Gesamtzahl aus dem Übersichts-Cache (vorher lief die Zählung bei jedem Aufruf: 60.000 Beiträge eines Autors 680 ms).
        $total = $this->archiveRepository->listStats('author:' . $authorId, $locale, $localeFilter, static fn (): array => [
            'total' => (int) $db->get_var(
                "SELECT {$indexHint}COUNT(*) FROM {$prefix}posts p WHERE p.author_id = ? AND {$publication} AND {$localeFilter}",
                [$authorId]
            ),
        ])['total'] ?? 0;
        $hiddenIds = $this->readableHiddenPosts($locale, "h.author_id = {$authorId}");
        $total += count($hiddenIds);
        $totalPages = max(1, (int)ceil($total / $perPage));
        $page = $this->requestedListPage();
        // Wie Kategorie-/Tag-Archive: überzählige Seiten sind 404. Riesige ?page=-Werte liefen sonst
        // als Float-OFFSET ins SQL (Syntaxfehler, HTTP 500).
        if ($page > $totalPages) {
            $this->router->render404();
            return;
        }
        $offset = ($page - 1) * $perPage;

        // 4.3.6 (PERF-21, CORE-07): sortiert wie der Blog nach published_at, bei Gleichstand id (Reihenfolge aus dem Index
        // idx_posts_author_locale_* statt filesort über alle Beiträge des Autors nach COALESCE(…): 60.000 Beiträge 626 statt
        // 0,5 ms), ganze Zeilen nur für die Seite (Deferred Join).
        $sortKey = $this->archiveRepository->postSortKey('p');
        $pickSql = self::pickWithHidden(
            "SELECT {$indexHint}p.id, {$sortKey} AS sort_at
                  FROM {$prefix}posts p
                 WHERE p.author_id = ? AND {$publication} AND {$localeFilter}
                 ORDER BY {$sortKey} DESC, p.id DESC",
            $hiddenIds,
            $sortKey,
            $perPage,
            $offset
        );
        $posts = $db->get_results(
            // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string -- Werte über Platzhalter; Spalten- und Sprachausdruck aus fester Liste bzw. geprüftem Sprachcode, LIMIT als Ganzzahl
            "SELECT p.*, c.name AS category_name, " . $this->categorySlugSelectExpression($locale) . "
             FROM (
                {$pickSql}
             ) pick
             JOIN {$prefix}posts p ON p.id = pick.id
             LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id
             ORDER BY pick.sort_at DESC, pick.id DESC",
            [$authorId]
        ) ?: [];

        // Audit 4.3.6 (PERF-25): Profiltext vor dem <head> rendern; enthält er Editor-Inhalt, steht editorjs-content.css samt
        // kritischer Regeln im Kopf statt am Seitenende. Die Vorlage bekommt das HTML als $authorBioHtml.
        $authorBioRaw = (string) ($author['bio'] ?? $author['description'] ?? '');
        $authorBioHtml = $authorBioRaw !== '' ? Services\EditorService::getInstance()->renderContent($authorBioRaw) : '';

        ThemeManager::instance()->render('author', [
            'author' => $author,
            'authorBioHtml' => $authorBioHtml,
            'posts' => Services\Access\ContentAccess::redactRows($posts, 'post'),
            'total' => $total,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'perPage' => $perPage,
        ]);
    }

    /**
     * Profil einer Autorenseite oder null = 404. Öffentlich für die Link-Prüfung (4.5.1), damit beide dieselbe Regel nutzen.
     *
     * @return array<string,mixed>|null
     */
    public function resolveAuthorPageProfile(string $identifier, bool $viewerIsLoggedIn): ?array
    {
        // Benutzernamen löst die Adresse nur für angemeldete Konten auf, sonst ließen sich Anmeldenamen durchprobieren.
        // Verlinkt wird überall /author/user-<id>.
        if (!$viewerIsLoggedIn && preg_match('/^(?:user-)?\d+$/', trim($identifier)) !== 1) {
            return null;
        }

        $memberService = Services\MemberService::getInstance();
        $author = $memberService->getPublicAuthorProfile($identifier, $viewerIsLoggedIn);
        if ($author !== null) {
            return $author;
        }

        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        $userId = 0;
        if (preg_match('/^user-(\d+)$/', $identifier, $matches) === 1) {
            $userId = (int) ($matches[1] ?? 0);
        } elseif (ctype_digit($identifier)) {
            $userId = (int) $identifier;
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();

        $user = $userId > 0
            ? $db->get_row(
                "SELECT id, username, display_name, status
                 FROM {$prefix}users
                 WHERE id = ?
                 LIMIT 1",
                [$userId]
            )
            : $db->get_row(
                "SELECT id, username, display_name, status
                 FROM {$prefix}users
                 WHERE username = ?
                 LIMIT 1",
                [$identifier]
            );

        if ($user === null || (string) ($user->status ?? 'active') === 'banned') {
            return null;
        }

        $resolvedUserId = (int) ($user->id ?? 0);
        if ($resolvedUserId <= 0) {
            return null;
        }

        // 4.3.6 (PERF-21): nur „hat mindestens einen veröffentlichten Beitrag?“ – erster Treffer genügt (vorher COUNT über alle
        // Beiträge des Autors: 60.000 Beiträge 700 ms, jetzt unter 1 ms über idx_posts_author_status_published bzw. idx_author).
        $hasPublishedPost = $db->get_var(
            "SELECT 1
             FROM {$prefix}posts
             WHERE author_id = ? AND " . \cms_post_publication_where() . "
             LIMIT 1",
            [$resolvedUserId]
        );

        if ($hasPublishedPost === null) {
            return null;
        }

        $displayName = trim((string) ($user->display_name ?? ''));
        if ($displayName === '') {
            $displayName = \cms_default_author_label($this->getResolvedContentLocale());
        }

        return [
            'id' => $resolvedUserId,
            'slug' => 'user-' . $resolvedUserId,
            'username' => (string) ($user->username ?? ''),
            'display_name' => $displayName,
            'bio' => '',
            'avatar_url' => '',
            'details' => [],
            'profile_visibility' => 'public',
            'show_activity' => true,
            'profile_url' => $memberService->buildPublicAuthorPath($resolvedUserId),
        ];
    }

    public function renderBlogSingle(string ...$segments): void
    {
        $slug = rawurldecode(trim((string)end($segments), '/'));
        if ($slug === '') {
            $this->router->render404();
            return;
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();
        $locale = $this->router->getRequestLocale();
        $localeAvailability = $this->buildPostLocaleAvailabilityExpression('p', $locale);
        $slugField = $locale === 'en' ? '(p.slug_en = ? OR p.slug = ?)' : 'p.slug = ?';
        $slugParams = $locale === 'en' ? [$slug, $slug] : [$slug];
        // 4.4.0 (V44-02): Adressen weiterer Sprachen stehen in content_translations, sonst gilt wie bei Englisch der deutsche Slug.
        $translatedId = Services\Content\Translation\LocaleRegistry::isTableLocale($locale)
            ? Services\Content\Translation\TranslationRepository::getInstance()->findIdBySlug('post', $slug, $locale)
            : null;
        if ($translatedId !== null) {
            $slugField = 'p.id = ?';
            $slugParams = [$translatedId];
        }
        $postRow = $db->get_row(
            "SELECT p.*, " . \cms_post_author_name_sql($locale) . " AS author_name, c.name AS category_name, " . $this->categorySlugSelectExpression($locale) . "
             FROM {$prefix}posts p
             LEFT JOIN {$prefix}users u ON u.id = p.author_id
             LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id
             WHERE {$slugField} AND {$localeAvailability}" . ($locale === 'en' ? '
             ORDER BY (p.slug_en = ?) DESC, p.id ASC
             LIMIT 1' : ''),
            $locale === 'en' ? [...$slugParams, $slug] : $slugParams
        );

        if (!$postRow) {
            if ($locale === 'de') {
                $englishAvailability = $this->buildPostLocaleAvailabilityExpression('p', 'en');
                $englishRow = $db->get_row(
                    "SELECT p.*, " . \cms_post_author_name_sql('en') . " AS author_name, c.name AS category_name, " . $this->categorySlugSelectExpression('en') . "
                     FROM {$prefix}posts p
                     LEFT JOIN {$prefix}users u ON u.id = p.author_id
                     LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id
                     WHERE (p.slug_en = ? OR p.slug = ?) AND {$englishAvailability}
                     ORDER BY (p.slug_en = ?) DESC, p.id ASC
                     LIMIT 1",
                    [$slug, $slug, $slug]
                );

                // 4.6.1 (B46-09): erst das Urteil, dann die Umleitung. Gäste erführen sonst die Adresse eines privaten Beitrags.
                $englishVerdict = $englishRow ? ContentGate::decide($englishRow, 'edit_all_posts', 'post') : ContentVisibility::DENY;
                if ($englishVerdict === ContentVisibility::LOGIN) {
                    $this->router->redirect($this->buildLocalizedLoginRedirectPath(), 302);
                    return;
                }
                if ($englishVerdict === ContentGate::FORBIDDEN) {
                    $this->router->renderAccessDenied();
                    return;
                }
                if ($englishVerdict === ContentVisibility::PUBLIC || $englishVerdict === ContentVisibility::MEMBER) {
                    $englishPost = Services\ContentLocalizationService::getInstance()->localizePost((array) $englishRow, 'en');
                    $this->router->redirect(Services\PermalinkService::getInstance()->buildPostPath($englishPost, 'en'), 301);
                    return;
                }
            }

            if (Services\PermalinkService::getInstance()->usesSlugOnlyStructure() && count($segments) === 1 && $this->renderPageFallback($slug)) {
                return;
            }
            if ($this->redirectToSourceLanguage($slug, $locale)) {
                return;
            }

            $this->router->render404();
            return;
        }

        // 4.6.1: dieselbe Entscheidung wie bei Seiten und Einträgen, vor jeder Umleitung.
        $verdict = ContentGate::decide($postRow, 'edit_all_posts', 'post');
        if ($verdict === ContentVisibility::LOGIN) {
            $this->router->redirect($this->buildLocalizedLoginRedirectPath(), 302);
            return;
        }
        if ($verdict === ContentGate::FORBIDDEN) {
            $this->router->renderAccessDenied();
            return;
        }
        if ($verdict === ContentVisibility::DENY) {
            // Auch Anonyme erhalten 404 (kein Login-Redirect): sonst verrät die Antwort, dass der Slug existiert.
            // Abgelaufen und zurückgestuft (4.1.0, 3c): auf Wunsch 410 Gone statt 404.
            if (Services\Content\ContentExpiryService::instance()->frontendStatusFor($postRow) === 410) {
                $this->router->renderError(410);
                return;
            }
            $this->router->render404();
            return;
        }
        if ($verdict === ContentVisibility::PREVIEW) {
            $this->sendDraftPreviewHeaders();
        }

        $requestContext = $this->router->getRequestContext();
        $requestBaseUri = (string)($requestContext['base_uri'] ?? '');
        $postData = Services\ContentLocalizationService::getInstance()->localizePost((array)$postRow, $locale);
        $permalinkService = Services\PermalinkService::getInstance();
        $canonicalBasePath = $permalinkService->buildPostPath($postData);
        $canonicalPath = $permalinkService->buildPostPath($postData, $locale);
        $localizedCanonicalContext = Services\ContentLocalizationService::getInstance()->resolveRequestContext($canonicalPath);
        $expectedRequestBasePath = $locale === 'de'
            ? $canonicalBasePath
            : (string) ($localizedCanonicalContext['base_uri'] ?? $canonicalBasePath);

        if ($requestBaseUri !== '' && $requestBaseUri !== $expectedRequestBasePath) {
            $query = trim((string)($_SERVER['QUERY_STRING'] ?? ''));
            $target = $canonicalPath . ($query !== '' ? '?' . $query : '');
            $this->router->redirect($target, 301);
            return;
        }

        // Audit 4.3.6 (PERF-06): ETag/Last-Modified wie bei Seiten; ein bedingter Aufruf mit unverändertem Stand erhält 304.
        // Nur für öffentliche Beiträge (private und Vorschau sind nie öffentlich zwischengespeichert). Die Validatoren
        // wechseln alle 12 Stunden, damit das signierte Token des Kommentarformulars (24 Stunden gültig) nicht veraltet.
        // Rückmeldung des Kommentarformulars (Sitzung, einmalig): diese Antwort ist persönlich, ohne Validatoren und privat.
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['comment_form_state'][(int) ($postRow->id ?? 0)])) {
            \CMS\CacheManager::instance()->sendResponseHeaders('private');
        } elseif (\cms_post_is_publicly_visible($postRow)
            && !$this->router->sendConditionalPublicPageHeaders('post', (array) $postRow, $locale, intdiv(Services\Forms\FormSpamGuard::MAX_AGE, 2))) {
            return;
        }

        $postData = $this->attachLegacyCompatibleTagsToPost($postData);

        // 4.6.1: Ohne Leserecht steht der Hinweis an der Stelle des Textes, vor SEO, Filtern und Vorlage. Ein PDF gibt es dann nicht.
        $post = (object) Services\Access\ContentAccess::redact($postData, 'post');
        $notice = Services\Access\AccessNotice::html($post, $locale);
        if (\cms_post_is_publicly_visible($postRow) && $this->shouldCountPostView()) {
            // Audit 4.3.6 (PERF-06): gepuffert statt UPDATE je Aufruf, gesammelt geschrieben (Services\PostViewCounter).
            Services\PostViewCounter::record((int) $post->id);
        }

        if ($notice !== '') {
            $post->content = $notice;
        } elseif (!empty($post->content)) {
            $post->content = $this->router->prepareRenderableContent((string)$post->content, 'post', (int)($post->id ?? 0), [
                'link_context' => Services\Content\LinkContext::fromRow('post', $postRow),
                'access' => 'checked',
                'access_row' => $post,
            ]);
        }

        if (isset($_GET['pdf']) && $_GET['pdf'] === '1' && $notice === '') {
            $this->router->streamContentAsPdf(
                htmlspecialchars((string)($post->title ?? 'Beitrag'), ENT_QUOTES, 'UTF-8'),
                (string)$post->content,
                $post->author_name ?? null
            );
            return;
        }

        ThemeManager::instance()->render('blog-single', [
            'post' => $post,
            'contentLocale' => $locale,
        ]);
    }

    /**
     * Vorschau-Link `/preview/<token>` (4.1.0, 3a): zeigt einen Beitrag oder eine Seite in jedem Status außer
     * Papierkorb über dieselben Theme-Vorlagen wie die normale Ansicht – ohne Login, mit noindex und ohne Cache.
     * Ungültige, abgelaufene oder widerrufene Tokens liefern 404 (kein Hinweis, ob der Token je existierte).
     */
    public function renderPreview(string $token): void
    {
        $link = Services\Content\ContentWorkflow::instance()->resolvePreviewToken(rawurldecode($token));
        if ($link === null) {
            $this->router->render404();
            return;
        }

        $this->sendDraftPreviewHeaders();
        if (!headers_sent()) {
            header('Referrer-Policy: no-referrer', true);
        }
        $locale = $this->router->getRequestLocale();
        if (!empty($link['draft'])) {
            $this->renderDraftPreview($link, $token, $locale);
            return;
        }

        if ($link['type'] === Services\Content\ContentWorkflow::TYPE_POST) {
            $db = Database::instance();
            $prefix = $db->getPrefix();
            $postRow = $db->get_row(
                "SELECT p.*, " . \cms_post_author_name_sql($locale) . " AS author_name, c.name AS category_name, " . $this->categorySlugSelectExpression($locale) . "
                 FROM {$prefix}posts p
                 LEFT JOIN {$prefix}users u ON u.id = p.author_id
                 LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id
                 WHERE p.id = ? AND p.status <> 'trash'
                 LIMIT 1",
                [$link['id']]
            );
            if (!$postRow) {
                $this->router->render404();
                return;
            }
            $this->renderPostPreview((array) $postRow, $locale);
            return;
        }

        if ($link['type'] !== Services\Content\ContentWorkflow::TYPE_PAGE) {
            // 4.4.0 (V44-01): Einträge eigener Inhaltstypen über dieselben Vorlagen wie ihre Einzelansicht.
            if (!Services\Content\Types\ContentEntryController::instance()->renderPreview($this->router, (string) $link['type'], (int) $link['id'])) {
                $this->router->render404();
            }
            return;
        }

        $page = PageManager::instance()->storedPage((int) $link['id']);
        if ($page === null || (string) ($page['status'] ?? '') === 'trash') {
            $this->router->render404();
            return;
        }
        $this->renderPagePreview($page, $locale);
    }

    /**
     * Arbeitsfassung zu einem Vorschau-Link (4.5.0). Gibt es sie nicht mehr, gilt auch der Link nicht mehr.
     *
     * @param array{type: string, id: int, locale: string} $link
     */
    private function renderDraftPreview(array $link, string $token, string $locale): void
    {
        $row = Services\Content\Drafts\ContentDraftService::getInstance()->previewRow($link['type'], $link['id'], $link['locale']);
        if ($row === null) {
            $this->router->render404();
            return;
        }
        // Kopf, Menü und Fuß richten sich nach der Sprache der Adresse.
        if ($locale !== $link['locale']) {
            header('Location: ' . Services\Content\ContentWorkflow::previewPath(rawurldecode($token), $link['locale']), true, 302);
            return;
        }
        $this->renderPreviewRow($link['type'], $link['id'], $row, $locale);
    }

    /** @param array<string, mixed> $row */
    private function renderPreviewRow(string $type, int $id, array $row, string $locale): void
    {
        if ($type === Services\Content\ContentWorkflow::TYPE_POST) {
            $this->renderPostPreview($this->withPreviewRelations($row, $locale), $locale, is_array($row['tag_items'] ?? null) ? $row['tag_items'] : null);
        } elseif ($type === Services\Content\ContentWorkflow::TYPE_PAGE) {
            $this->renderPagePreview($row, $locale);
        } elseif (!Services\Content\Types\ContentEntryController::instance()->renderPreview($this->router, $type, $id, $row)) {
            $this->router->render404();
        }
    }

    /**
     * `/preview/review?type=…&id=…`: Inhalt für das iframe der Arbeitsseite „Freigaben und Aufgaben“ (4.5.1), nur mit Anmeldung und Recht
     * am Inhalt. Die Sprache steht wie beim Vorschau-Link am Anfang der Adresse.
     */
    public function renderReviewPreview(): void
    {
        $locale = $this->router->getRequestLocale();
        $type = is_string($_GET['type'] ?? null) ? $_GET['type'] : '';
        $id = is_string($_GET['id'] ?? null) && ctype_digit($_GET['id']) ? (int) $_GET['id'] : 0;
        (new Services\Content\LivePreviewService())->respondStored(
            // 4.6.1: Aus der Beitrags- oder Seitenliste öffnet hier auch, wer den Inhalt nur ansehen darf.
            static fn (): ?array => Services\Content\Approval\ContentReviews::previewRow($type, $id, $locale, Services\ContentEditPermission::currentUserId())
                ?? Services\Content\Access\EditorActions::viewableRow($type, $id),
            fn (string $type, array $row) => $this->renderPreviewRow($type, $id, $row, $locale)
        );
    }

    /**
     * Live-Vorschau im Editor (4.4.0, V44-03): der ungespeicherte Stand des Formulars über dieselbe Ausgabe wie der Vorschau-Link.
     */
    public function renderLivePreview(): void
    {
        $locale = $this->router->getRequestLocale();
        (new Services\Content\LivePreviewService())->respond($_POST, function (string $type, array $row) use ($locale): void {
            if ($type === Services\Content\ContentWorkflow::TYPE_PAGE) {
                $this->renderPagePreview($row, $locale);
                return;
            }
            $this->renderPostPreview($this->withPreviewRelations($row, $locale), $locale, is_array($row['tag_items'] ?? null) ? $row['tag_items'] : []);
        });
    }

    /**
     * Zeile eines Beitrags in der Vorschau ausgeben. `$tags` ersetzt die gespeicherten Schlagwörter (Live-Vorschau).
     *
     * @param array<string, mixed> $row
     * @param list<array{name: string, slug: string}>|null $tags
     */
    private function renderPostPreview(array $postRow, string $locale, ?array $tags = null): void
    {
        $post = Services\ContentLocalizationService::getInstance()->localizePost($postRow, $locale);
        if ($tags === null) {
            $post = $this->attachLegacyCompatibleTagsToPost($post);
        } else {
            $tags = $this->archiveRepository->localizeTagNames($tags, $locale);
            $post['tag_items'] = $tags;
            $post['tags'] = implode(', ', array_column($tags, 'name'));
        }
        $content = empty($post['content']) ? $post['content'] ?? '' : $this->router->previewContent((string) $post['content'], 'post', $postRow, $locale, [
            'link_context' => Services\Content\LinkContext::fromRow('post', $postRow),
        ]);
        $post = (object) (['content' => $content] + Services\Access\AccessPreview::row($post, 'post'));
        ThemeManager::instance()->render('blog-single', ['post' => $post, 'contentLocale' => $locale, 'isPreview' => true]);
    }

    /** @param array<string, mixed> $row */
    private function renderPagePreview(array $row, string $locale): void
    {
        $page = Services\ContentLocalizationService::getInstance()->localizePage($row, $locale);
        $content = empty($page['content']) ? $page['content'] ?? '' : $this->router->previewContent((string) $page['content'], 'page', $row, $locale);
        $page = ['content' => $content] + Services\Access\AccessPreview::row($page, 'page');
        ThemeManager::instance()->render('page', ['page' => $page, 'contentLocale' => $locale, 'isPreview' => true]);
    }

    /**
     * Autor und Kategorie zur ungespeicherten Zeile, wie sie die Abfrage des Vorschau-Links mitliefert.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withPreviewRelations(array $row, string $locale): array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $relations = $db->get_row(
            'SELECT ' . \cms_post_author_name_sql($locale) . ' AS author_name, c.name AS category_name, ' . $this->categorySlugSelectExpression($locale) . "
             FROM (SELECT ? AS author_id, ? AS category_id, ? AS author_display_name) p
             LEFT JOIN {$prefix}users u ON u.id = p.author_id
             LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id",
            [(int) ($row['author_id'] ?? 0), (int) ($row['category_id'] ?? 0), (string) ($row['author_display_name'] ?? '')]
        );

        return array_merge($row, (array) ($relations ?: []));
    }

    public function renderLegacyBlogSingle(string $slug): void
    {
        $this->renderBlogSingle($slug);
    }

    public function serveSitemap(): void
    {
        $this->serveSitemapFile('sitemap.xml');
    }

    public function serveSitemapFile(string $fileName): void
    {
        // Audit 4.3.6 PERF-01: Router::matchRoute() maskiert keine Literale, der Punkt in '/posts-:part.xml' (wie in
        // '/sitemap.xml') passt auf jedes Zeichen. Nur der echte Dateiname wird beantwortet, sonst lieferte etwa /posts-1axml
        // den Inhalt von posts-1.xml unter einer zweiten Adresse.
        $requestPath = rtrim((string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'), '/');
        if (!str_ends_with($requestPath, '/' . $fileName)) {
            $this->router->render404();
            return;
        }

        $response = Services\SEOService::getInstance()->getSitemapResponse($fileName);
        $status = (int) $response['status'];
        if ($status === 404) {
            $this->router->render404();
            return;
        }

        if (!headers_sent()) {
            // Audit 4.3.6 PERF-12: alle Cache-Header aus einem Profil (vorher max-age=3600 neben Expires/Surrogate-Control
            // 300 s aus dem allgemeinen Public-Profil und Pragma: no-cache), dazu Validatoren aus der gespeicherten Datei.
            header_remove('Pragma');
            header('Content-Type: application/xml; charset=utf-8');
            header('X-Robots-Tag: noindex', true);

            if ($status !== 200) {
                http_response_code($status);
                \CMS\CacheManager::instance()->sendResponseHeaders('public_no_cache', 0);
                header_remove('Pragma');
                header('Retry-After: ' . max(1, (int) $response['retry_after']));
                exit;
            }

            \CMS\CacheManager::instance()->sendResponseHeaders('public', Services\SEO\SeoSitemapService::SITEMAP_TTL);
            $path = $response['path'];
            $mtime = is_string($path) ? (int) @filemtime($path) : 0;
            $etag = '"' . ($mtime > 0 ? 'sm-' . dechex($mtime) . '-' . dechex(strlen($response['body'])) : 'sm-' . md5($response['body'])) . '"';
            header('ETag: ' . $etag);
            if ($mtime > 0) {
                header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
            }

            $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
            $ifModifiedSince = trim((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
            $matchesEtag = $ifNoneMatch !== '' && ($ifNoneMatch === '*' || in_array($etag, array_map(
                static fn(string $tag): string => (string) preg_replace('/^W\//', '', trim($tag)),
                explode(',', $ifNoneMatch)
            ), true));
            $notModifiedSince = $ifNoneMatch === '' && $mtime > 0 && $ifModifiedSince !== ''
                && ($since = strtotime($ifModifiedSince)) !== false && $since >= $mtime;
            if ($matchesEtag || $notModifiedSince) {
                http_response_code(304);
                exit;
            }
        }
        echo $response['body'];
        exit;
    }

    public function serveRssFeed(): void
    {
        Services\FeedService::getInstance()->serveRssFeed($this->router->getRequestLocale());
    }

    public function serveRobotsTxt(): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        echo Services\SEOService::getInstance()->generateRobotsTxt();
        exit;
    }

    /** `/llms.txt` (4.4.0, V50-41); ausgeschaltet wie eine unbekannte Adresse. */
    public function serveLlmsTxt(): void
    {
        $text = Services\SEO\AiCrawlerService::llmsTxt();
        if ($text === null) {
            http_response_code(404);
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo $text ?? "Not found\n";
        exit;
    }

    public function serveSecurityTxt(): void
    {
        $canonicalUrl = rtrim(SITE_URL, '/') . '/.well-known/security.txt';
        $contactEmail = $this->resolveSecurityContactEmail();
        $expires = gmdate('Y-m-d\TH:i:s\Z', strtotime('+180 days'));

        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
        }

        $lines = [
            'Contact: mailto:' . $contactEmail,
            'Canonical: ' . $canonicalUrl,
            'Preferred-Languages: de, en',
            'Expires: ' . $expires,
        ];

        echo implode("\n", $lines) . "\n";
        exit;
    }

    public function serveIndexNowKeyFile(): void
    {
        $indexNowKey = Services\IndexingService::getInstance()->getIndexNowKey();
        if (!Services\IndexingService::isValidIndexNowKey($indexNowKey)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Page not found';
            exit;
        }

        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        echo $indexNowKey;
        exit;
    }

    /**
     * Fehlende Sprachfassung (4.4.0, V44-02): Ab Werk 404; mit der Einstellung „Zur deutschen Fassung“ eine vorübergehende
     * Weiterleitung, wenn der Inhalt auf Deutsch öffentlich ist.
     */
    private function redirectToSourceLanguage(string $slug, string $locale): bool
    {
        if ($locale === 'de' || Services\Content\Translation\LocaleRegistry::fallbackFor('post') !== 'redirect') {
            return false;
        }
        $prefix = Database::instance()->getPrefix();
        $row = Database::instance()->get_row(
            "SELECT p.* FROM {$prefix}posts p WHERE p.slug = ? AND " . \cms_post_publication_where('p') . ' AND ' . $this->buildPostLocaleAvailabilityExpression('p', 'de') . ' LIMIT 1',
            [$slug]
        );
        if (!$row) {
            return false;
        }
        $this->router->redirect(Services\PermalinkService::getInstance()->buildPostPath($row, 'de'), 302);

        return true;
    }

    private function renderPageFallback(string $slug): bool
    {
        $hubPage = Services\SiteTableService::getInstance()->getHubPageBySlug($slug, $this->router->getRequestLocale());
        if ($hubPage !== null) {
            ThemeManager::instance()->render('page', ['page' => $hubPage, 'contentLocale' => $this->router->getRequestLocale()]);
            return true;
        }

        $pageManager = PageManager::instance();
        $locale = $this->router->getRequestLocale();
        $page = $pageManager->storedPageBySlug($slug, $locale);
        if ($page !== null && $pageManager->pageMatchesLocaleAvailability($page, $locale)) {
            // Dieselbe Entscheidung wie in Router::dispatchDynamicPage(), samt Termin (4.6.1, B46-05).
            $visibility = ContentGate::decide($page, 'manage_pages', 'page');
            if ($visibility === ContentVisibility::LOGIN) {
                $this->router->redirect($this->buildLocalizedLoginRedirectPath(), 302);
                return true;
            }
            if ($visibility === ContentGate::FORBIDDEN) {
                $this->router->renderAccessDenied();
                return true;
            }
            // Anonyme wie Unberechtigte: 404 über den Aufrufer statt Login-Redirect (kein Existenz-Orakel).
            if ($visibility === ContentVisibility::DENY) {
                return false;
            }
            if ($visibility === ContentVisibility::PREVIEW) {
                $this->sendDraftPreviewHeaders();
            }

            $page = Services\Access\ContentAccess::redact(Services\ContentLocalizationService::getInstance()->localizePage($page, $locale), 'page');
            $notice = Services\Access\AccessNotice::html($page, $locale);
            if ($notice !== '') {
                $page['content'] = $notice;
            } elseif (!empty($page['content'])) {
                $page['content'] = $this->router->prepareRenderableContent((string)$page['content'], 'page', (int)($page['id'] ?? 0), ['access' => 'checked', 'access_row' => $page]);
            }

            ThemeManager::instance()->render('page', ['page' => $page, 'contentLocale' => $locale]);
            return true;
        }

        return false;
    }

    /**
     * @param array<int,array<string,mixed>> $items
     * @return array{items:array<int,array<string,mixed>>,total:int,currentPage:int,totalPages:int}|null
     */
    private function buildArchiveOverviewPage(array $items, string $query, int $page, int $perPage): ?array
    {
        if ($query !== '') {
            $needle = mb_strtolower($query, 'UTF-8');
            $items = array_values(array_filter($items, static function (array $item) use ($needle): bool {
                $haystack = mb_strtolower(
                    trim((string) ($item['title'] ?? '')) . ' ' . trim((string) ($item['description'] ?? '')) . ' ' . trim((string) ($item['slug'] ?? '')),
                    'UTF-8'
                );

                return str_contains($haystack, $needle);
            }));
        }

        $total = count($items);
        $totalPages = max(1, (int) ceil($total / max(1, $perPage)));
        if ($page > $totalPages) {
            return null;
        }
        $offset = ($page - 1) * $perPage;

        return [
            'items' => array_slice($items, $offset, $perPage),
            'total' => $total,
            'currentPage' => $page,
            'totalPages' => $totalPages,
        ];
    }

    /**
     * SQL-Ausdruck für den sprachabhängigen Kategorie-Slug in Beitragslisten.
     */
    /**
     * „Beiträge pro Seite“ aus den allgemeinen Einstellungen (Blog, Kategorie-, Tag- und Autorenarchiv).
     * Ohne gespeicherten Wert bleibt die bisherige Vorgabe der jeweiligen Ansicht. Öffentlich für die Link-Prüfung (4.5.1).
     */
    public function configuredPostsPerPage(int $fallback): int
    {
        $value = function_exists('get_option') ? trim((string) get_option('posts_per_page', '')) : '';
        if ($value === '' || !ctype_digit($value)) {
            return $fallback;
        }

        return max(1, min(100, (int) $value));
    }

    private function categorySlugSelectExpression(string $locale, string $alias = 'c'): string
    {
        return $locale === 'en'
            ? "COALESCE(NULLIF({$alias}.slug_en, ''), {$alias}.slug) AS category_slug"
            : "{$alias}.slug AS category_slug";
    }

    /** Hat der Begriff (deutscher Slug) in der Sprache der Anfrage ein öffentliches Archiv? */
    private function termHasArchive(string $type, string $slug): bool
    {
        $db = Database::instance();
        $locale = $this->getResolvedContentLocale();
        $table = $db->getPrefix() . ($type === 'tag' ? 'post_tags' : 'post_categories');
        $visible = $this->archiveRepository->publicTermCondition($type, 't', $locale, $this->buildPostLocaleAvailabilityExpression('p', $locale));

        return $db->get_var("SELECT 1 FROM {$table} t WHERE t.slug = ? AND {$visible} LIMIT 1", [$slug]) !== null;
    }

    private function resolveRequestedCategorySlug(string $value): string
    {
        $value = trim(rawurldecode($value));
        if ($value === '') {
            return '';
        }
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $rows = $db->get_results(
            "SELECT id, slug, slug_en, name
             FROM {$prefix}post_categories",
            []
        ) ?: [];

        $translatedId = Services\Content\Translation\TermTranslationService::getInstance()->idBySlug('category', $value, $this->getResolvedContentLocale());
        $needle = mb_strtolower($value, 'UTF-8');
        $normalizedNeedle = $this->archiveRepository->normalizeArchiveSlug($value);

        foreach ($rows as $row) {
            $slug = trim((string) ($row->slug ?? ''));
            $slugEn = trim((string) ($row->slug_en ?? ''));
            $name = trim((string) ($row->name ?? ''));

            if ($slug === '') {
                continue;
            }

            if (($translatedId > 0 && (int) $row->id === $translatedId) || $slug === $value || ($slugEn !== '' && $slugEn === $value) || mb_strtolower($name, 'UTF-8') === $needle) {
                return $slug;
            }

            if ($normalizedNeedle !== '' && $this->archiveRepository->normalizeArchiveSlug($name) === $normalizedNeedle) {
                return $slug;
            }
        }

        if ($normalizedNeedle !== '') {
            $redirectedSlug = $this->resolveArchiveSlugFromRedirect('category', $normalizedNeedle);
            if ($redirectedSlug !== '') {
                return $redirectedSlug;
            }
        }

        return '';
    }

    private function resolveRequestedTagSlug(string $value): string
    {
        $value = trim(rawurldecode($value));
        if ($value === '') {
            return '';
        }

        $normalizedNeedle = $this->archiveRepository->normalizeArchiveSlug($value);
        if ($normalizedNeedle === '') {
            return '';
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();
        $rows = $db->get_results(
            "SELECT id, slug, slug_en, name
             FROM {$prefix}post_tags",
            []
        ) ?: [];

        $translatedId = Services\Content\Translation\TermTranslationService::getInstance()->idBySlug('tag', $value, $this->getResolvedContentLocale());
        $needle = mb_strtolower($value, 'UTF-8');

        foreach ($rows as $row) {
            $slug = trim((string) ($row->slug ?? ''));
            $slugEn = trim((string) ($row->slug_en ?? ''));
            $name = trim((string) ($row->name ?? ''));

            if ($slug === '') {
                continue;
            }

            if (($translatedId > 0 && (int) $row->id === $translatedId) || $slug === $value || ($slugEn !== '' && $slugEn === $value) || mb_strtolower($name, 'UTF-8') === $needle) {
                return $slug;
            }

            if ($this->archiveRepository->normalizeArchiveSlug($name) === $normalizedNeedle) {
                return $slug;
            }
        }

        $redirectedSlug = $this->resolveArchiveSlugFromRedirect('tag', $normalizedNeedle);
        if ($redirectedSlug !== '') {
            return $redirectedSlug;
        }

        return $normalizedNeedle;
    }

    private function resolveArchiveSlugFromRedirect(string $archiveType, string $slug): string
    {
        $slug = $this->archiveRepository->normalizeArchiveSlug($slug);
        if ($slug === '' || !function_exists('cms_get_archive_locales') || !function_exists('cms_get_archive_base')) {
            return '';
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();
        $checkedPaths = [];

        foreach (cms_get_archive_locales() as $locale) {
            $archiveBase = trim((string) cms_get_archive_base($archiveType, (string) $locale), '/');
            if ($archiveBase === '') {
                continue;
            }

            $sourcePath = '/' . $archiveBase . '/' . $slug;
            if (isset($checkedPaths[$sourcePath])) {
                continue;
            }

            $checkedPaths[$sourcePath] = true;

            $row = $db->get_row(
                "SELECT target_url FROM {$prefix}redirect_rules WHERE source_path = ? AND site_scope = ? AND is_active = 1 LIMIT 1",
                [$sourcePath, '']
            );

            if ($row === null) {
                continue;
            }

            $resolvedSlug = $this->extractArchiveSlugFromTarget($archiveType, (string) ($row->target_url ?? ''));
            if ($resolvedSlug !== '') {
                return $resolvedSlug;
            }
        }

        return '';
    }

    private function extractArchiveSlugFromTarget(string $archiveType, string $targetUrl): string
    {
        $targetUrl = trim($targetUrl);
        if ($targetUrl === '' || !function_exists('cms_get_archive_locales') || !function_exists('cms_get_archive_base')) {
            return '';
        }

        if (($queryPosition = strpos($targetUrl, '?')) !== false) {
            $targetUrl = substr($targetUrl, 0, $queryPosition);
        }

        if (filter_var($targetUrl, FILTER_VALIDATE_URL)) {
            $targetUrl = (string) parse_url($targetUrl, PHP_URL_PATH);
        }

        $targetPath = '/' . ltrim($targetUrl, '/');
        if ($targetPath !== '/') {
            $targetPath = rtrim($targetPath, '/');
        }

        foreach (cms_get_archive_locales() as $locale) {
            $archiveBase = trim((string) cms_get_archive_base($archiveType, (string) $locale), '/');
            if ($archiveBase === '') {
                continue;
            }

            $archivePrefix = '/' . $archiveBase . '/';
            if (!str_starts_with($targetPath, $archivePrefix)) {
                continue;
            }

            $resolvedSlug = trim(substr($targetPath, strlen($archivePrefix)), '/');

            return $this->archiveRepository->normalizeArchiveSlug($resolvedSlug);
        }

        return '';
    }


    /**
     * Aufrufzähler nur für echte Seitenaufrufe: HEAD-Anfragen, Prefetch und Crawler/Monitoring
     * schrieben sonst bei jedem Abruf in `posts` (Schreiblast, verfälschte „Beliebt“-Listen).
     */
    private function shouldCountPostView(): bool
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return false;
        }

        if (\CMS\Http\PrefetchRequest::isPrefetch()) {
            return false;
        }

        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        if ($userAgent === '') {
            return false;
        }

        return preg_match('/bot|crawl|spider|slurp|scrape|preview|monitor|uptime|headless|lighthouse|curl|wget|python|java\/|go-http|okhttp|httpclient|facebookexternalhit|embedly/i', $userAgent) !== 1;
    }

    /**
     * @param array<string,mixed> $postData
     * @return array<string,mixed>
     */
    private function attachLegacyCompatibleTagsToPost(array $postData): array
    {
        $postId = (int) ($postData['id'] ?? 0);
        if ($postId <= 0) {
            return $postData;
        }

        $tagRows = $this->archiveRepository->getPostTagRows($postId, $this->getResolvedContentLocale());
        if ($tagRows !== []) {
            $postData['tags'] = implode(', ', array_map(
                static fn(array $tag): string => (string) ($tag['name'] ?? ''),
                $tagRows
            ));
            $postData['tag_items'] = $tagRows;
            return $postData;
        }

        $legacyTags = $this->archiveRepository->parsePostTags((string) ($postData['tags'] ?? ''));
        if ($legacyTags !== []) {
            $postData['tag_items'] = $legacyTags;
        }

        return $postData;
    }

    private function buildLocalizedLoginRedirectPath(): string
    {
        return ContentVisibility::loginRedirectPath($this->router->getRequestLocale());
    }

    private function sendDraftPreviewHeaders(): void
    {
        ContentVisibility::sendPreviewHeaders();
    }


    private function buildLocalizedPostSearchClause(string $alias, string $locale): string
    {
        $locale = Services\ContentLocalizationService::getInstance()->normalizeLocale($locale);
        // 4.6.1: Im Text sucht die Abfrage nur, wo die Person ihn ganz lesen darf. Sonst verriete schon die Trefferzahl den gesperrten Text.
        $readable = Services\Access\ContentAccess::fullTextSql($alias, 'post');
        $inText = static fn (string $column): string => $readable === '1 = 1' ? "{$column} LIKE ?" : "({$readable} AND {$column} NOT LIKE '%cmsAccess%' AND {$column} LIKE ?)";

        if ($locale === 'en') {
            return '('
                . "COALESCE(NULLIF({$alias}.title_en, ''), {$alias}.title) LIKE ?"
                . " OR COALESCE(NULLIF({$alias}.excerpt_en, ''), {$alias}.excerpt) LIKE ?"
                . ' OR ' . $inText("COALESCE(NULLIF({$alias}.content_en, ''), {$alias}.content)")
                . ')';
        }

        if (Services\Content\Translation\LocaleRegistry::isTableLocale($locale)) {
            $table = Database::instance()->getPrefix() . Services\Content\Translation\TranslationRepository::TABLE;

            return "EXISTS (SELECT 1 FROM {$table} cts WHERE cts.site_id = " . Services\Content\Translation\TranslationRepository::SITE_ID
                . " AND cts.entity_type = 'post' AND cts.entity_id = {$alias}.id AND cts.locale = '{$locale}' AND cts.status = 'published'"
                . ' AND (cts.title LIKE ? OR cts.excerpt LIKE ? OR ' . $inText('cts.content_json') . '))';
        }

        return "({$alias}.title LIKE ? OR {$alias}.excerpt LIKE ? OR " . $inText("{$alias}.content") . ')';
    }

    private function buildLocalizedPostSearchHaystack(array $post, string $locale): string
    {
        $locale = Services\ContentLocalizationService::getInstance()->normalizeLocale($locale);
        if (Services\Content\Translation\LocaleRegistry::isTableLocale($locale)) {
            // Die Sprachfassung bringt ihren Text neu mit.
            $post = Services\Access\ContentAccess::redact(Services\ContentLocalizationService::getInstance()->localizePost($post, $locale), 'post');
        }

        if ($locale === 'en') {
            $title = trim((string) ($post['title_en'] ?? '')) !== ''
                ? (string) ($post['title_en'] ?? '')
                : (string) ($post['title'] ?? '');
            $excerpt = trim((string) ($post['excerpt_en'] ?? '')) !== ''
                ? (string) ($post['excerpt_en'] ?? '')
                : (string) ($post['excerpt'] ?? '');
            $content = trim((string) ($post['content_en'] ?? '')) !== ''
                ? (string) ($post['content_en'] ?? '')
                : (string) ($post['content'] ?? '');

            return trim($title . ' ' . $excerpt . ' ' . $content);
        }

        return trim(
            trim((string) ($post['title'] ?? '')) . ' '
            . trim((string) ($post['excerpt'] ?? '')) . ' '
            . trim((string) ($post['content'] ?? ''))
        );
    }


    private function matchesArchiveSearch(array $post, string $query, string $locale): bool
    {
        if ($query === '') {
            return true;
        }

        $haystack = mb_strtolower($this->buildLocalizedPostSearchHaystack($post, $locale), 'UTF-8');

        return str_contains($haystack, mb_strtolower($query, 'UTF-8'));
    }

    private function resolveSecurityContactEmail(): string
    {
        // Die öffentliche Kontaktadresse geht vor: ADMIN_EMAIL ist zugleich Anmeldekennung.
        $contact = trim((string) Services\OptionStore::getInstance()->get('contact_email', ''));
        if (filter_var($contact, FILTER_VALIDATE_EMAIL) !== false) {
            return $contact;
        }

        if (defined('ADMIN_EMAIL')) {
            $adminEmail = trim((string) ADMIN_EMAIL);
            if ($adminEmail !== '') {
                return $adminEmail;
            }
        }

        $host = (string) (parse_url(SITE_URL, PHP_URL_HOST) ?: 'localhost');

        return 'security@' . preg_replace('/^www\./i', '', $host);
    }

    private function getResolvedContentLocale(): string
    {
        $locale = Services\ContentLocalizationService::getInstance()->normalizeLocale($this->router->getRequestLocale());

        return $locale !== '' ? $locale : 'de';
    }

    private function buildPostLocaleAvailabilityExpression(string $alias, string $locale): string
    {
        // Gespeicherte Spalten has_locale_* statt CHAR_LENGTH(TRIM(content)) je Zeile (Folgeaudit PERF-12/OFFEN-14).
        return Services\ContentLocalizationService::getInstance()->buildPostAvailabilitySql($alias, $locale);
    }
}
}
