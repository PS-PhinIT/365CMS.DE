<?php
declare(strict_types=1);

namespace CMS\Services\SEO;

use CMS\Services\Access\AccessDecision;
use CMS\Services\Access\ContentAccess;
use CMS\Services\SeoAnalysisService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class SeoHeadRenderer
{
    /** @var array<string,mixed> */
    private array $requestMeta = [];
    private string $requestImage = '';

    /** Automatisch gebildeter (selbstreferenzierender) Canonical der aktuellen Anfrage. */
    private string $selfCanonicalUrl = '';

    public function __construct(
        private readonly SeoMetaRepository $repository,
        private readonly SeoSettingsStore $settings,
        private readonly SeoSchemaRenderer $schemaRenderer
    ) {
    }

    /**
     * Aufgelöste SEO-Daten der aktuellen Anfrage (inkl. Redaktions-Overrides aus dem SEO-Panel),
     * damit Themes mit eigener Meta-Ausgabe dieselben Werte verwenden können.
     *
     * @return array<string, mixed>
     */
    public function getCurrentPayload(): array
    {
        return $this->getCurrentSeoPayload();
    }

    public function renderCurrentHeadTags(): string
    {
        $payload = $this->getCurrentSeoPayload();
        if ($payload === []) {
            return '';
        }

        $lines = [];
        $metaDescription = trim((string) ($payload['description'] ?? ''));
        if ($metaDescription !== '') {
            $lines[] = '<meta name="description" content="' . htmlspecialchars($metaDescription, ENT_QUOTES, 'UTF-8') . '">';
        }

        $metaKeywords = trim((string) ($payload['keywords'] ?? ''));
        if ($metaKeywords !== '') {
            $lines[] = '<meta name="keywords" content="' . htmlspecialchars($metaKeywords, ENT_QUOTES, 'UTF-8') . '">';
        }

        $robots = [];
        $robots[] = !empty($payload['robots_index']) ? 'index' : 'noindex';
        $robots[] = !empty($payload['robots_follow']) ? 'follow' : 'nofollow';
        $lines[] = '<meta name="robots" content="' . htmlspecialchars(implode(',', $robots), ENT_QUOTES, 'UTF-8') . '">';

        if (!empty($payload['canonical_url'])) {
            $lines[] = '<link rel="canonical" href="' . htmlspecialchars((string) $payload['canonical_url'], ENT_QUOTES, 'UTF-8') . '">';
        }

        $ogMap = [
            'og:title' => $payload['og_title'] ?? '',
            'og:description' => $payload['og_description'] ?? '',
            'og:image' => $payload['og_image'] ?? '',
            'og:type' => $payload['og_type'] ?? 'website',
            'og:url' => $payload['canonical_url'] ?? '',
            'og:site_name' => $payload['og_site_name'] ?? SITE_NAME,
            'og:locale' => ($payload['content_locale'] ?? '') !== '' ? LocaleRegistry::ogLocale((string) $payload['content_locale']) : '',
        ];

        foreach ($ogMap as $property => $value) {
            if ((string) $value === '') {
                continue;
            }
            $lines[] = '<meta property="' . htmlspecialchars($property, ENT_QUOTES, 'UTF-8') . '" content="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '">';
        }

        $alternates = $this->buildHreflangAlternates($payload);
        if ($ogMap['og:locale'] !== '') {
            foreach (array_keys($alternates) as $alternateLocale) {
                if ($alternateLocale !== 'x-default' && strtolower($alternateLocale) !== $payload['content_locale']) {
                    $lines[] = '<meta property="og:locale:alternate" content="' . htmlspecialchars(LocaleRegistry::ogLocale(strtolower($alternateLocale)), ENT_QUOTES, 'UTF-8') . '">';
                }
            }
        }

        $twitterHandle = $this->settings->getTwitterHandle();
        $twitterMap = [
            'twitter:card' => $payload['twitter_card'] ?? 'summary_large_image',
            'twitter:title' => $payload['twitter_title'] ?? '',
            'twitter:description' => $payload['twitter_description'] ?? '',
            'twitter:image' => $payload['twitter_image'] ?? '',
            'twitter:site' => $twitterHandle !== '' ? '@' . $twitterHandle : '',
        ];

        foreach ($twitterMap as $name => $value) {
            if ((string) $value === '') {
                continue;
            }
            $lines[] = '<meta name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" content="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '">';
        }

        foreach ($alternates as $hreflang => $alternateUrl) {
            $lines[] = '<link rel="alternate" hreflang="' . htmlspecialchars($hreflang, ENT_QUOTES, 'UTF-8') . '" href="' . htmlspecialchars($alternateUrl, ENT_QUOTES, 'UTF-8') . '">';
        }

        $schema = !empty($payload['suppress_schema']) ? '' : $this->schemaRenderer->renderSchemaForPayload($payload);
        if ($schema !== '') {
            $lines[] = $schema;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Sets non-persistent metadata for the current request only.
     *
     * @param array<string,mixed> $payload
     */
    public function setRequestMeta(array $payload): void
    {
        $this->requestMeta = $this->normalizeRequestMeta($payload);
    }

    /**
     * Bild für die Teilen-Vorschau dieser Anfrage, wenn der Inhalt selbst keines nennt; alle übrigen Angaben bleiben (4.5.3).
     */
    public function setRequestImage(string $url): void
    {
        $this->requestImage = $this->sanitizeRequestUrl($url);
    }

    /** @return array<string,mixed> */
    public function getRequestMeta(): array
    {
        return $this->requestMeta;
    }

    private function getCurrentSeoPayload(): array
    {
        $analysis = SeoAnalysisService::getInstance();
        $socialDefaults = $this->settings->getSocialDefaults();
        $uri = isset($_SERVER['REQUEST_URI']) ? strtok((string) $_SERVER['REQUEST_URI'], '?') : '/';
        $uri = $uri !== false ? $uri : '/';
        // Bei Installation in einem Unterverzeichnis enthält SITE_URL den Pfad bereits.
        $sitePath = rtrim((string) parse_url((string) SITE_URL, PHP_URL_PATH), '/');
        if ($sitePath !== '' && ($uri === $sitePath || str_starts_with($uri, $sitePath . '/'))) {
            $uri = substr($uri, strlen($sitePath)) ?: '/';
        }
        // Audit 4.3.6 CORE-12: Canonical nicht aus dem rohen Anfragepfad (abschließender oder doppelter Schrägstrich,
        // Archiv-Basis oder Slug der anderen Sprache), sondern aus Permalink bzw. normalisiertem Pfad.
        // Einzelne Beiträge sind nicht paginiert: ?page=N bzw. ?p=N ergäbe sonst je Zahl eine eigene Variante mit eigenem
        // Canonical. Seiten behalten den Parameter (sie können paginierte Listenblöcke enthalten).
        [$uri, $paginated] = $this->resolveSelfCanonicalPath($uri);
        $canonicalUrl = SITE_URL . ($uri === '/' ? '/' : $uri) . ($paginated ? $this->buildPaginationQuery() : '');
        $this->selfCanonicalUrl = $canonicalUrl;

        if ($this->requestMeta !== []) {
            return $this->applyRequestRobotsPolicy($this->buildRequestMetaPayload($socialDefaults, $canonicalUrl));
        }

        $pageData = $GLOBALS['page'] ?? null;
        $postData = $GLOBALS['post'] ?? null;
        $content = null;
        $contentType = 'page';

        if (is_object($postData) || is_array($postData)) {
            $content = $postData;
            $contentType = 'post';
        } elseif (is_object($pageData) || is_array($pageData)) {
            $content = $pageData;
            $contentType = 'page';
        }

        if ($content === null) {
            $description = $this->settings->getMetaDescription('');
            $genericTitle = (string) SITE_NAME;
            if ($uri === '/' || LocaleRegistry::isLocaleHome($uri)) {
                // Unter SEO → Meta-Daten gepflegte Startseiten-Angaben.
                $genericTitle = trim($this->settings->getHomepageTitle('')) ?: $genericTitle;
                $description = trim($this->settings->getHomepageDescription('')) ?: $description;
            }
            return $this->applyRequestRobotsPolicy([
                'description' => $description,
                'canonical_url' => $canonicalUrl,
                'robots_index' => true,
                'robots_follow' => true,
                'og_title' => $genericTitle,
                'og_description' => $description,
                'og_image' => $this->absolutizeUrl($socialDefaults['image']),
                'og_type' => $socialDefaults['og_type'],
                'og_site_name' => $socialDefaults['brand_name'],
                'twitter_card' => $socialDefaults['twitter_card'],
                'twitter_title' => $genericTitle,
                'twitter_description' => $description,
                'twitter_image' => $this->absolutizeUrl($socialDefaults['image']),
                'schema_type' => 'WebPage',
                'title' => $genericTitle,
                'content_type' => $genericTitle !== (string) SITE_NAME ? 'home' : '',
                'url' => $canonicalUrl,
                'updated_at' => date(DATE_W3C),
            ]);
        }

        $id = (int) ($this->readField($content, 'id') ?? 0);
        // Hub-Sites tragen die ID ihrer Site-Table; ein SEO-Datensatz `page` mit dieser ID gehört zu einer anderen Seite.
        if ($contentType === 'page' && $this->isHubPayload($content)) {
            $id = 0;
        }
        $resolvedContext = [
            'title' => (string) ($this->readField($content, 'title') ?? SITE_NAME),
            'slug' => (string) ($this->readField($content, 'slug') ?? ''),
            // Gesperrt steht hier höchstens der Hinweis zum Zugang; eine Beschreibung ist er nicht (4.6.1).
            'content' => in_array($this->readField($content, ContentAccess::KEY_STATE), [null, AccessDecision::FULL], true) ? (string) ($this->readField($content, 'content') ?? '') : '',
            'excerpt' => (string) ($this->readField($content, 'excerpt') ?? ''),
            'meta_title' => (string) ($this->readField($content, 'meta_title') ?? ''),
            'meta_description' => (string) ($this->readField($content, 'meta_description') ?? ''),
        ];

        $title = trim($analysis->resolveMetaTitle($resolvedContext));
        $description = trim($analysis->resolveMetaDescription($resolvedContext));
        $featuredImage = trim((string) ($this->readField($content, 'featured_image') ?? ''));
        $meta = $this->repository->getContentMeta($contentType, $id);
        $locale = $this->resolveRequestLocale($uri);
        if ($locale !== 'de') {
            [$meta, $title, $description] = $this->localizedMeta($contentType, $id, $locale, $content, $meta, $resolvedContext, $title, $description);
        }
        foreach (['og_title', 'og_description', 'twitter_title', 'twitter_description'] as $templateField) {
            $meta[$templateField] = $analysis->resolveTemplateVariables((string) ($meta[$templateField] ?? ''), $resolvedContext);
        }
        $updatedAt = (string) ($this->readField($content, 'updated_at') ?? $this->readField($content, 'created_at') ?? date(DATE_W3C));
        $resolvedOgImage = $meta['og_image'] !== '' ? $meta['og_image'] : ($featuredImage !== '' ? $featuredImage : ($this->requestImage !== '' ? $this->requestImage : $socialDefaults['image']));
        $resolvedOgImage = $this->absolutizeUrl($resolvedOgImage);
        // 4.6.1: Eine Zugriffsregel kann ihre Teaser aus Suchmaschinen herausnehmen.
        $isPublic = $this->isPubliclyVisibleContent($content) && ContentAccess::isIndexedRow($content);

        return $this->applyRequestRobotsPolicy([
            'title' => $title,
            'description' => $description,
            'keywords' => (string) ($meta['keywords'] ?? ''),
            'canonical_url' => $meta['canonical_url'] !== '' ? $this->absolutizeUrl($meta['canonical_url']) : $canonicalUrl,
            // Entwürfe, geplante und private Inhalte (Admin-Vorschau) nie indexieren.
            'robots_index' => $meta['robots_index'] && $isPublic,
            'robots_follow' => $meta['robots_follow'] && $isPublic,
            'og_title' => $meta['og_title'] !== '' ? $meta['og_title'] : $title,
            'og_description' => $meta['og_description'] !== '' ? $meta['og_description'] : $description,
            'og_image' => $resolvedOgImage,
            'og_type' => $meta['og_type'] !== '' ? $meta['og_type'] : $socialDefaults['og_type'],
            'og_site_name' => $socialDefaults['brand_name'],
            'twitter_card' => $meta['twitter_card'] !== '' ? $meta['twitter_card'] : $socialDefaults['twitter_card'],
            'twitter_title' => $meta['twitter_title'] !== '' ? $meta['twitter_title'] : $title,
            'twitter_description' => $meta['twitter_description'] !== '' ? $meta['twitter_description'] : $description,
            'twitter_image' => $meta['twitter_image'] !== '' ? $this->absolutizeUrl($meta['twitter_image']) : $resolvedOgImage,
            'schema_type' => SeoSchemaRenderer::effectiveTypeFor((string) $meta['schema_type'], $contentType),
            'url' => $canonicalUrl,
            'content_type' => $contentType,
            'content_locale' => $locale,
            'content_title' => trim($resolvedContext['title']),
            'content_source' => $content,
            'teaser' => ContentAccess::isTeaserRow($content),
            'updated_at' => (string) ($this->readField($content, 'content_updated_at') ?: $updatedAt),
            'published_at' => (string) ($this->readField($content, 'published_at') ?? $this->readField($content, 'created_at') ?? ''),
            'author_name' => trim((string) ($this->readField($content, 'author_name') ?? '')),
            'locale' => (string) ($this->readField($content, 'locale') ?? $this->readField($content, 'content_locale') ?? ''),
        ]);
    }

    /**
     * SEO-Angaben einer Sprachfassung (4.4.0, V44-06 Nr. 4): Die gepflegten Angaben des Inhalts sind die der deutschen Fassung.
     * Titel, Beschreibung, Texte für soziale Netzwerke und Canonical kommen aus der Übersetzung, sonst aus dem übersetzten Text.
     * Vorschaubild, Robots, Schema-Typ und Kartentyp gelten für alle Sprachen. Eine alte englische Adresse ohne englischen Text
     * zeigt den deutschen Inhalt und behält dessen Angaben.
     *
     * @param object|array<string, mixed> $content
     * @param array<string, mixed> $meta
     * @param array<string, string> $context
     * @return array{0: array<string, mixed>, 1: string, 2: string}
     */
    private function localizedMeta(string $contentType, int $id, string $locale, object|array $content, array $meta, array $context, string $title, string $description): array
    {
        if ($id <= 0 || !$this->hasLocalizedText($content, $locale)) {
            return [$meta, $title, $description];
        }
        $own = TranslationRepository::getInstance()->meta($contentType, $id, $locale);
        $analysis = SeoAnalysisService::getInstance();
        $excerpt = $this->readField($content, 'excerpt_' . $locale);
        $context = array_merge($context, [
            // Ein deutscher Kurztext beschreibt keine übersetzte Seite; ohne eigenen gilt der Anfang des Textes.
            'excerpt' => is_string($excerpt) ? $excerpt : '',
            'meta_title' => $own['meta_title'] ?? '',
            'meta_description' => $own['meta_description'] ?? '',
        ]);
        foreach (['og_title', 'og_description', 'twitter_title', 'twitter_description'] as $field) {
            $meta[$field] = $analysis->resolveTemplateVariables($own[$field] ?? '', $context);
        }
        $meta['canonical_url'] = $own['canonical_url'] ?? '';
        $meta['keywords'] = '';
        foreach (['og_image', 'twitter_image'] as $field) {
            $meta[$field] = ($own[$field] ?? '') !== '' ? $own[$field] : $meta[$field];
        }

        return [$meta, trim($analysis->resolveMetaTitle($context)), trim($analysis->resolveMetaDescription($context))];
    }

    /** @param object|array<string, mixed> $content */
    private function hasLocalizedText(object|array $content, string $locale): bool
    {
        return trim((string) ($this->readField($content, 'title_' . $locale) ?? '')) !== ''
            || trim((string) ($this->readField($content, 'content_' . $locale) ?? '')) !== '';
    }

    /**
     * Fehlerseiten, Suchergebnisse und nicht öffentliche Bereiche dürfen nicht in den Index.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function applyRequestRobotsPolicy(array $payload): array
    {
        $status = http_response_code();
        if (is_int($status) && $status >= 400) {
            $payload['robots_index'] = false;
            // Fehlerseiten bekommen weder Canonical noch strukturierte Daten.
            $payload['canonical_url'] = '';
            $payload['suppress_schema'] = true;

            return $payload;
        }

        $path = (string) (strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?') ?: '/');
        $sitePath = rtrim((string) parse_url((string) SITE_URL, PHP_URL_PATH), '/');
        if ($sitePath !== '' && str_starts_with($path, $sitePath)) {
            $path = substr($path, strlen($sitePath)) ?: '/';
        }
        $locales = implode('|', array_map(static fn (string $locale): string => preg_quote($locale, '#'), ['en', 'de', ...LocaleRegistry::additional()]));
        $path = '/' . trim(preg_replace('#^/(?:' . $locales . ')(?=/|$)#', '', $path) ?? $path, '/');

        $noindexPaths = ['/search', '/suche', '/login', '/register', '/cms-login', '/cms-register', '/cms-password-forgot', '/forgot-password', '/order', '/orders.php'];
        if (in_array($path, $noindexPaths, true) || str_starts_with($path, '/member') || str_starts_with($path, '/mfa-')) {
            $payload['robots_index'] = false;
        }

        // FUN-410-46: SEO → Meta-Daten „Self-referencing Canonical automatisch setzen“ aus = nur redaktionell gesetzte Canonicals.
        if ($this->settings->getSetting('self_referencing_canonical', '1') === '0'
            && $this->selfCanonicalUrl !== ''
            && (string) ($payload['canonical_url'] ?? '') === $this->selfCanonicalUrl) {
            $payload['canonical_url'] = '';
        }

        // FUN-410-47: SEO → Technisches SEO „Kategorie-/Schlagwort-Archive auf noindex“ (bisher gespeichert, aber ohne Wirkung).
        foreach (['category' => 'technical_noindex_archives', 'tag' => 'technical_noindex_tags'] as $archiveType => $settingKey) {
            if ($this->settings->getSetting($settingKey, '0') === '1' && $this->isArchivePath($path, $archiveType)) {
                $payload['robots_index'] = false;
            }
        }

        return $payload;
    }

    /** Liegt $path (ohne Sprachpräfix) unter einer Archiv-Basis des Typs (z. B. /kategorie/…, /tag/…)? */
    private function isArchivePath(string $path, string $type): bool
    {
        if (!function_exists('cms_get_archive_locales') || !function_exists('cms_get_archive_base')) {
            return false;
        }
        foreach (\cms_get_archive_locales() as $locale) {
            foreach (array_unique([(string) \cms_get_archive_base($type, $locale), (string) \cms_get_default_archive_base($type, $locale)]) as $base) {
                $base = '/' . trim($base, '/');
                if ($base !== '/' && ($path === $base || str_starts_with($path, $base . '/'))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Audit 4.3.6 CORE-12: Pfad des selbstreferenzierenden Canonicals (ohne SITE_URL-Pfad, mit Sprachpräfix).
     *
     * - Beiträge: Permalink in der Sprache der Anfrage (Slug der Sprache, aktuelle Permalink-Struktur).
     * - Kategorie- und Schlagwortarchive: konfigurierte Archiv-Basis der Sprache und Slug des Begriffs in dieser Sprache
     *   (aus den Template-Daten, `$GLOBALS['cms_current_archive']`, ohne weitere Abfrage).
     * - Sonst der Anfragepfad ohne doppelte und abschließende Schrägstriche.
     *
     * Zweiter Wert: darf der Canonical den Seitenparameter (`?page=N`/`?p=N`) tragen? Für einen Beitrag nein.
     *
     * @return array{0: string, 1: bool}
     */
    private function resolveSelfCanonicalPath(string $uri): array
    {
        $path = self::normalizeCanonicalPath($uri);
        $locale = $this->resolveRequestLocale($path);

        $postData = $GLOBALS['post'] ?? null;
        if (is_array($postData) || is_object($postData)) {
            $slug = trim((string) ($this->readField($postData, 'slug_base') ?? $this->readField($postData, 'slug') ?? ''), '/');
            if ($slug === '' || $this->isHubPayload($postData)) {
                return [$path, true];
            }
            try {
                $source = is_object($postData) ? get_object_vars($postData) : $postData;
                $source['slug'] = $slug;
                $postPath = \CMS\Services\PermalinkService::getInstance()->buildPostPath($source, $locale);

                return [self::normalizeCanonicalPath($postPath), false];
            } catch (\Throwable) {
                return [$path, false];
            }
        }

        $pageData = $GLOBALS['page'] ?? null;
        if ((is_array($pageData) || is_object($pageData)) && $this->readField($pageData, 'content_translated') === false) {
            // Hub-Site ohne Übersetzung: derselbe Inhalt wie unter der deutschen Adresse (4.4.0).
            return [self::normalizeCanonicalPath((string) (\CMS\Services\ContentLocalizationService::getInstance()->resolveRequestContext($path)['base_uri'] ?? $path)), true];
        }
        $archive = $GLOBALS['cms_current_archive'] ?? null;
        if ($pageData === null && is_array($archive) && in_array($archive['type'] ?? '', ['category', 'tag'], true)
            && function_exists('cms_get_archive_path')) {
            try {
                return [self::normalizeCanonicalPath((string) \cms_get_archive_path((string) $archive['type'], (string) ($archive['slug'] ?? ''), $locale)), true];
            } catch (\Throwable) {
                return [$path, true];
            }
        }

        return [$path, true];
    }

    /** Doppelte Schrägstriche zusammenfassen, abschließenden entfernen (außer „/“). */
    public static function normalizeCanonicalPath(string $path): string
    {
        $path = '/' . ltrim((string) preg_replace('#/{2,}#', '/', trim($path)), '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private function resolveRequestLocale(string $path): string
    {
        try {
            $locale = (string) (\CMS\Services\ContentLocalizationService::getInstance()->resolveRequestContext($path)['locale'] ?? 'de');
        } catch (\Throwable) {
            $locale = 'de';
        }

        return $locale !== '' ? $locale : 'de';
    }

    /**
     * Folgeseiten paginierter Listen kanonisieren auf sich selbst, nicht auf Seite 1.
     */
    private function buildPaginationQuery(): string
    {
        // FUN-410-47: Schalter „Pagination-SEO aktiv“ (SEO → Technisches SEO); aus = Canonical ohne Seitenparameter.
        if ($this->settings->getSetting('technical_pagination_rel', '1') === '0') {
            return '';
        }
        // 4.3.6 (CORE-01): Listen lesen `page` vor `p`; das Canonical trägt immer den Parameter der Seitenlinks (`?page=N`), auch
        // wenn die Seite über einen alten Link `?p=N` aufgerufen wurde.
        $value = $_GET['page'] ?? $_GET['p'] ?? null;
        if (is_string($value) && ctype_digit($value) && (int) $value > 1) {
            return '?page=' . (int) $value;
        }

        return '';
    }

    private function absolutizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        if (str_starts_with($url, '//')) {
            return (str_starts_with((string) SITE_URL, 'http://') ? 'http:' : 'https:') . $url;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
            return '';
        }

        $siteUrl = rtrim((string) SITE_URL, '/');
        $sitePath = rtrim((string) parse_url($siteUrl, PHP_URL_PATH), '/');
        $origin = $sitePath !== '' ? substr($siteUrl, 0, -strlen($sitePath)) : $siteUrl;
        if ($sitePath !== '' && str_starts_with($url, $sitePath . '/')) {
            return $origin . $url;
        }

        return $siteUrl . '/' . ltrim($url, '/');
    }

    /**
     * hreflang aller vorhandenen Sprachfassungen (Deutsch ist x-default): dieselbe Bedingung wie Auslieferung und Sitemap.
     *
     * @param array<string,mixed> $payload
     * @return array<string,string>
     */
    private function buildHreflangAlternates(array $payload): array
    {
        // 4.4.0: Seiten mit eigenen Kopfdaten nennen ihre Sprachfassungen selbst (`alternates`).
        if (is_array($payload['alternates'] ?? null) && $payload['alternates'] !== [] && !empty($payload['robots_index'])
            && $this->settings->getSetting('technical_hreflang_enabled', '1') !== '0') {
            $alternates = $payload['alternates'];

            $tagged = [];
            foreach ($alternates as $locale => $url) {
                $tagged[LocaleRegistry::languageTag((string) $locale)] = $url;
            }

            return $tagged + (isset($alternates['de']) ? ['x-default' => $alternates['de']] : []);
        }

        $content = $payload['content_source'] ?? null;
        if ((!is_array($content) && !is_object($content)) || empty($payload['robots_index'])
            || $this->settings->getSetting('technical_hreflang_enabled', '1') === '0'
        ) {
            return [];
        }

        $baseSlug = trim((string) ($this->readField($content, 'slug_base') ?? $this->readField($content, 'slug') ?? ''), '/');
        if ($baseSlug === '' || $this->isHubPayload($content)) {
            return [];
        }

        $type = (string) ($payload['content_type'] ?? '');
        $slugs = [];
        $hasBase = $this->readField($content, 'content_has_base');
        if ($hasBase === null || (bool) $hasBase) {
            $slugs['de'] = '';
        }
        if ($this->hasLocalizedText($content, 'en')) {
            $slugs['en'] = trim((string) ($this->readField($content, 'slug_en') ?? ''), '/');
        }
        if (in_array($type, ['post', 'page'], true)) {
            $slugs += TranslationRepository::getInstance()->publishedSlugs($type, (int) ($this->readField($content, 'id') ?? 0));
        }
        if (count($slugs) < 2) {
            return [];
        }

        $alternates = [];
        try {
            $base = array_merge(is_object($content) ? get_object_vars($content) : $content, ['slug' => $baseSlug]);
            foreach ($slugs as $locale => $slug) {
                $alternates[LocaleRegistry::languageTag($locale)] = $type === 'post'
                    ? \CMS\Services\PermalinkService::getInstance()->buildPostUrl($locale === 'de' ? $base : array_merge($base, ['slug_' . $locale => $slug]), $locale)
                    : rtrim((string) SITE_URL, '/') . ($locale === 'de' ? '' : '/' . $locale) . '/' . ($slug !== '' ? $slug : $baseSlug);
            }
        } catch (\Throwable) {
            return [];
        }

        return $alternates + (isset($alternates['de']) ? ['x-default' => $alternates['de']] : []);
    }

    private function isHubPayload(object|array $content): bool
    {
        if (strtolower(trim((string) ($this->readField($content, 'content_type') ?? ''))) === 'hub') {
            return true;
        }

        return str_contains((string) ($this->readField($content, 'content') ?? ''), 'cms-hub-site');
    }

    private function isPubliclyVisibleContent(object|array $content): bool
    {
        $status = (string) ($this->readField($content, 'status') ?? 'published');
        if ($status !== '' && $status !== 'published') {
            return false;
        }

        $publishedAt = trim((string) ($this->readField($content, 'published_at') ?? ''));
        $timestamp = $publishedAt !== '' ? strtotime($publishedAt) : false;

        return $timestamp === false || $timestamp <= time();
    }

    private function readField(object|array $source, string $key): mixed
    {
        if (is_array($source)) {
            return $source[$key] ?? null;
        }

        return $source->{$key} ?? null;
    }

    /** @param array<string,mixed> $socialDefaults
     *  @return array<string,mixed>
     */
    private function buildRequestMetaPayload(array $socialDefaults, string $fallbackCanonicalUrl): array
    {
        $title = (string) ($this->requestMeta['title'] ?? SITE_NAME);
        $description = (string) ($this->requestMeta['description'] ?? $this->settings->getMetaDescription(''));
        $canonicalUrl = (string) ($this->requestMeta['canonical_url'] ?? $fallbackCanonicalUrl);
        $ogImage = $this->absolutizeUrl((string) ($this->requestMeta['og_image'] ?? ($this->requestImage !== '' ? $this->requestImage : $socialDefaults['image'])));

        return [
            'title' => $title,
            'description' => $description,
            'keywords' => (string) ($this->requestMeta['keywords'] ?? ''),
            'canonical_url' => $canonicalUrl,
            'robots_index' => !array_key_exists('robots_index', $this->requestMeta) || !empty($this->requestMeta['robots_index']),
            'robots_follow' => !array_key_exists('robots_follow', $this->requestMeta) || !empty($this->requestMeta['robots_follow']),
            'og_title' => (string) ($this->requestMeta['og_title'] ?? $title),
            'og_description' => (string) ($this->requestMeta['og_description'] ?? $description),
            'og_image' => $ogImage,
            'og_type' => (string) ($this->requestMeta['og_type'] ?? 'website'),
            'og_site_name' => (string) ($this->requestMeta['og_site_name'] ?? $socialDefaults['brand_name']),
            'twitter_card' => (string) ($this->requestMeta['twitter_card'] ?? ($ogImage !== '' ? 'summary_large_image' : $socialDefaults['twitter_card'])),
            'twitter_title' => (string) ($this->requestMeta['twitter_title'] ?? $title),
            'twitter_description' => (string) ($this->requestMeta['twitter_description'] ?? $description),
            'twitter_image' => (string) ($this->requestMeta['twitter_image'] ?? $ogImage),
            'schema_type' => (string) ($this->requestMeta['schema_type'] ?? 'WebPage'),
            'url' => $canonicalUrl,
            'content_type' => 'request',
            'alternates' => (array) ($this->requestMeta['alternates'] ?? []),
            'schema_entity' => (array) ($this->requestMeta['schema_entity'] ?? []),
            'teaser' => !empty($this->requestMeta['teaser']),
            'updated_at' => date(DATE_W3C),
        ];
    }

    /** @param array<string,mixed> $payload
     *  @return array<string,mixed>
     */
    private function normalizeRequestMeta(array $payload): array
    {
        $normalized = [];
        foreach (['title', 'description', 'keywords', 'og_title', 'og_description', 'og_site_name', 'twitter_title', 'twitter_description'] as $key) {
            $value = $this->sanitizeRequestText($payload[$key] ?? '', $key === 'description' || str_contains($key, 'description') ? 500 : 255);
            if ($value !== '') {
                $normalized[$key] = $value;
            }
        }

        foreach (['canonical_url', 'og_image', 'twitter_image'] as $key) {
            $value = $this->sanitizeRequestUrl($payload[$key] ?? '');
            if ($value !== '') {
                $normalized[$key] = $value;
            }
        }

        foreach (is_array($payload['alternates'] ?? null) ? $payload['alternates'] : [] as $locale => $url) {
            $url = $this->sanitizeRequestUrl($url);
            if ($url !== '' && preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/i', (string) $locale) === 1) {
                $normalized['alternates'][(string) $locale] = $url;
            }
        }

        foreach (['robots_index', 'robots_follow'] as $key) {
            if (array_key_exists($key, $payload)) {
                $normalized[$key] = !empty($payload[$key]);
            }
        }

        $ogType = strtolower(trim((string) ($payload['og_type'] ?? '')));
        if (in_array($ogType, ['website', 'article'], true)) {
            $normalized['og_type'] = $ogType;
        }

        $twitterCard = strtolower(trim((string) ($payload['twitter_card'] ?? '')));
        if (in_array($twitterCard, ['summary', 'summary_large_image'], true)) {
            $normalized['twitter_card'] = $twitterCard;
        }

        $schemaType = trim((string) ($payload['schema_type'] ?? ''));
        if (in_array($schemaType, SeoSchemaRenderer::SUPPORTED_TYPES, true)) {
            $normalized['schema_type'] = $schemaType;
        }
        // Fertige Strukturdaten eigener Inhaltstypen (4.4.2); der Renderer maskiert sie bei der Ausgabe.
        if (is_array($payload['schema_entity'] ?? null) && is_string($payload['schema_entity']['@type'] ?? null)) {
            $normalized['schema_entity'] = $payload['schema_entity'];
        }
        // Gesperrter Text, auf der Seite steht der Hinweis zum Zugang (4.6.1).
        if (!empty($payload['teaser'])) {
            $normalized['teaser'] = true;
        }

        return $normalized;
    }

    private function sanitizeRequestText(mixed $value, int $maxLength): string
    {
        if (!is_scalar($value) && $value !== null) {
            return '';
        }

        $value = trim(\CMS\PlainText::stripTags((string) $value));
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
    }

    private function sanitizeRequestUrl(mixed $value): string
    {
        if (!is_scalar($value) && $value !== null) {
            return '';
        }

        $url = trim((string) $value);
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $url : '';
    }
}
