<?php
/**
 * Öffentliche Ansichten der eigenen Inhaltstypen: Übersicht `/<adresse>`, Eintrag `/<adresse>/<slug>` und die Vorschau.
 *
 * Vorlagen in dieser Reihenfolge: Theme `content-types/<schlüssel>/<archive|single>.php`, Theme `content-types/<…>.php`,
 * Kern `views/content-types/<…>.php`. Die Sichtbarkeit entscheidet ContentVisibility wie bei Seiten.
 *
 * @package CMSv2\Core\Services\Content\Types
 */

declare(strict_types=1);

namespace CMS\Services\Content\Types;

use CMS\Logger;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Router;
use CMS\Routing\ContentGate;
use CMS\Routing\ContentVisibility;
use CMS\Services\Access\AccessNotice;
use CMS\Services\Access\AccessPreview;
use CMS\Services\Access\ContentAccess;
use CMS\Services\ContentLocalizationService;
use CMS\Services\SEO\EntrySchema;
use CMS\Services\SeoAnalysisService;
use CMS\Services\SEOService;
use CMS\Services\SiteTableService;
use CMS\Services\TrackingService;
use CMS\ThemeManager;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentEntryController
{
    private const TEXTS = [
        'de' => ['home' => 'Startseite', 'empty' => 'Hier gibt es noch keine Einträge.', 'more' => 'Weiterlesen', 'updated' => 'Aktualisiert am', 'pages' => 'Seiten', 'previous' => 'Zurück', 'next' => 'Weiter', 'page' => 'Seite', 'breadcrumb' => 'Brotkrumen'],
        'en' => ['home' => 'Home', 'empty' => 'There are no entries yet.', 'more' => 'Read more', 'updated' => 'Updated on', 'pages' => 'Pages', 'previous' => 'Previous', 'next' => 'Next', 'page' => 'Page', 'breadcrumb' => 'Breadcrumb'],
    ];

    private static ?self $instance = null;
    private static bool $rendering = false;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function registerRoutes(Router $router): void
    {
        foreach (ContentTypeRepository::getInstance()->active() as $type) {
            // Beim Speichern geprüft; ein später installiertes Plugin mit derselben Adresse behält trotzdem Vorrang.
            if ($router->hasRouteSegment($type->routePrefix)) {
                Logger::instance()->withChannel('content.types')->warning('Adresse eines Inhaltstyps ist inzwischen anderweitig belegt.', ['type' => $type->key, 'prefix' => $type->routePrefix]);
                continue;
            }
            if ($type->hasArchive) {
                $router->addRoute('GET', '/' . $type->routePrefix, fn () => $this->archive($router, $type));
            }
            $router->addRoute('GET', '/' . $type->routePrefix . '/:slug', fn (string $slug = '') => $this->single($router, $type, $slug));
        }
    }

    public static function printStyles(): void
    {
        if (self::$rendering && is_file(ABSPATH . 'assets/css/content-types.css')) {
            echo '<link rel="stylesheet" href="' . htmlspecialchars(cms_asset_url('css/content-types.css'), ENT_QUOTES, 'UTF-8') . '">' . "\n";
        }
    }

    private function archive(Router $router, ContentTypeDefinition $type): void
    {
        $locale = self::locale($router);
        $repository = ContentEntryRepository::getInstance();
        $total = $repository->countPublic($type, $locale, true);
        $pages = max(1, (int) ceil($total / $type->perPage));
        $requested = $_GET['page'] ?? '1';
        $page = is_string($requested) && ctype_digit($requested) ? (int) $requested : 0;
        if ($page < 1 || $page > $pages) {
            $router->render404();
            return;
        }
        $changed = $repository->lastPublicChange($type, $locale);
        if ($changed !== '' && !$router->sendConditionalPublicPageHeaders('entries-' . $type->key . '-p' . $page, ['id' => $type->id, 'updated_at' => $changed], $locale)) {
            return;
        }

        $localization = ContentLocalizationService::getInstance();
        $rows = $repository->storedPublic($type, $locale, ($page - 1) * $type->perPage, $type->perPage, true);
        $localization->primeTranslations('content_entry', array_column($rows, 'id'), $locale);
        $entries = array_map(static function (array $row) use ($type, $locale, $localization): array {
            $row = TranslationRepository::getInstance()->hydrate('content_entry', $row, $locale);
            $url = self::absolute($type->entryPath($row, $locale));

            return ['url' => $url] + $localization->localizeEntry($row, $locale);
        }, $rows);
        $entries = ContentAccess::redactRows($entries, $type->key);

        $archiveUrl = self::absolute($type->archivePath($locale));
        $canonical = $archiveUrl . ($page > 1 ? '?page=' . $page : '');
        $this->meta($type->labelFor($locale) . ($page > 1 ? ' – ' . self::TEXTS[self::textLocale($locale)]['page'] . ' ' . $page : ''), $type->descriptionFor($locale), $canonical, '', 'website', $page === 1 ? array_map(
            self::absolute(...),
            array_combine($locales = ['de', ...$localization->getContentLocales()], array_map($type->archivePath(...), $locales))
        ) : []);
        $this->render('archive', $type, [
            'entries' => $entries, 'total' => $total, 'currentPage' => $page, 'totalPages' => $pages, 'archiveUrl' => $archiveUrl,
            'title' => $type->labelFor($locale), 'contentLocale' => $locale, 'isOverview' => true,
        ]);
        self::track($type->routePrefix, $type->label);
    }

    private function single(Router $router, ContentTypeDefinition $type, string $slug): void
    {
        $locale = self::locale($router);
        $slug = rawurldecode($slug);
        $row = preg_match('/^[a-z0-9-]{1,190}$/', $slug) === 1 ? ContentEntryRepository::getInstance()->storedBySlug($type, $slug, $locale) : null;
        $visibility = $row !== null ? ContentGate::decide($row, $type->manageCapability(), $type->key) : ContentVisibility::DENY;
        if ($visibility === ContentVisibility::LOGIN) {
            $router->redirect(ContentVisibility::loginRedirectPath($locale), 302);
            return;
        }
        if ($visibility === ContentGate::FORBIDDEN) {
            $router->renderAccessDenied();
            return;
        }
        if ($row === null || $visibility === ContentVisibility::DENY) {
            $router->render404();
            return;
        }

        // Eine Adresse je Sprache: Der deutsche Slug unter /en leitet auf den englischen weiter.
        $canonicalPath = $type->entryPath($row, $locale);
        if (basename($canonicalPath) !== $slug) {
            $router->redirect($canonicalPath, 301);
            return;
        }

        $row['updated_at'] = SiteTableService::getInstance()->resolveContentLastModified((string) ($row['content'] ?? ''), max((string) $row['updated_at'], (string) $row['published_at']));
        if ($visibility === ContentVisibility::PREVIEW) {
            ContentVisibility::sendPreviewHeaders();
        } elseif (!$router->sendConditionalPublicPageHeaders('entry-' . $type->key, $row, $locale)) {
            return;
        }
        $this->renderEntry($router, $type, $row, $locale, $visibility === ContentVisibility::PREVIEW);
        if ($visibility === ContentVisibility::PUBLIC) {
            self::track($type->routePrefix . '/' . $row['slug'], (string) $row['title']);
        }
    }

    /** Vorschau-Link; Token und Kopfzeilen hat ThemeRouter::renderPreview() schon geprüft bzw. gesendet. */
    /** @param array<string, mixed>|null $row Zeile der Arbeitsfassung statt der gespeicherten (4.5.0) */
    public function renderPreview(Router $router, string $typeKey, int $id, ?array $row = null): bool
    {
        $type = ContentTypeRepository::getInstance()->byKey($typeKey);
        $row ??= $type !== null ? ContentEntryRepository::getInstance()->stored($type, $id) : null;
        if ($type === null || $row === null || (string) $row['status'] === 'trash') {
            return false;
        }
        $this->renderEntry($router, $type, $row, self::locale($router), true);

        return true;
    }

    /** @param array<string, mixed> $row */
    private function renderEntry(Router $router, ContentTypeDefinition $type, array $row, string $locale, bool $preview): void
    {
        $row = TranslationRepository::getInstance()->hydrate('content_entry', $row, $locale);
        $alternates = trim((string) $row['title']) !== '' ? ['de' => self::absolute($type->entryPath($row, 'de'))] : [];
        if (trim((string) ($row['title_en'] ?? '')) !== '' || trim((string) ($row['content_en'] ?? '')) !== '') {
            $alternates['en'] = self::absolute($type->entryPath($row, 'en'));
        }
        foreach (TranslationRepository::getInstance()->publishedSlugs('content_entry', (int) $row['id']) as $other => $otherSlug) {
            $alternates[$other] = self::absolute($type->entryPath(['slug_' . $other => $otherSlug] + $row, $other));
        }
        // Die Arbeitsfassung einer Sprache steht vielleicht noch nicht unter einer Adresse, aber in der Zeile.
        if (!empty($row['_translation_' . $locale])) {
            $alternates[$locale] ??= self::absolute($type->entryPath($row, $locale));
        }
        // Ohne eigene Fassung steht unter /en oder /fr der deutsche Text: Maßgeblich ist dann die deutsche Adresse.
        $canonical = self::absolute($type->entryPath($row, isset($alternates[$locale]) ? $locale : 'de'));
        // Eigene SEO-Angaben haben nur die Sprachfassungen; ohne eigenen Text zeigt die Adresse den deutschen Eintrag samt dessen Angaben.
        $own = $locale !== 'de' && isset($alternates[$locale]) ? ($row['_translation_meta'] ?? TranslationRepository::getInstance()->meta('content_entry', (int) $row['id'], $locale)) : [];
        $alternates = count($alternates) > 1 ? $alternates : [];
        $entry = ContentLocalizationService::getInstance()->localizeEntry($row, $locale);
        // 4.6.1: Ohne Leserecht steht der Hinweis an der Stelle des Textes. Vorschauen zeigen alles.
        $entry = $preview ? $entry : ContentAccess::redact($entry, $type->key);
        $notice = AccessNotice::html($entry, $locale);
        $image = $type->hasImage ? trim((string) ($entry['featured_image'] ?? '')) : '';
        $entry['featured_image'] = $image;
        $excerpt = $type->hasExcerpt ? trim((string) ($entry['excerpt'] ?? '')) : '';
        $entry['excerpt'] = $excerpt;
        $entry['content'] = $type->hasContent && trim((string) ($entry['content'] ?? '')) !== ''
            ? ($preview
                ? $router->previewContent((string) $entry['content'], $type->key, $row, $locale)
                : $router->prepareRenderableContent((string) $entry['content'], $type->key, (int) $entry['id'], ['access' => 'checked', 'access_row' => $entry]))
            : $notice;
        if ($preview) {
            $entry = ['content' => $entry['content']] + AccessPreview::row($entry, $type->key);
        }

        $this->meta((string) $entry['title'], $excerpt, $canonical, $image !== '' ? self::absolute($image) : '', 'article', $alternates, $preview || !ContentAccess::isIndexedRow($entry), $preview ? null : $this->schema($type, $entry, $canonical, $locale), $this->ownMeta($own, $entry), ContentAccess::isTeaserRow($entry));
        $this->render('single', $type, [
            'entry' => $entry,
            'archiveUrl' => $type->hasArchive ? self::absolute($type->archivePath($locale)) : '',
            'title' => (string) $entry['title'],
            'contentLocale' => $locale,
            'isPreview' => $preview,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function render(string $view, ContentTypeDefinition $type, array $data): void
    {
        self::$rendering = true;
        $theme = ThemeManager::instance();
        $theme->getHeader(['title' => $data['title']]);
        $data['texts'] = self::TEXTS[self::textLocale((string) $data['contentLocale'])];
        $data['homeUrl'] = self::absolute(ContentLocalizationService::getInstance()->buildLocalizedPath('/', (string) $data['contentLocale']));
        (static function (string $__file, array $__data): void {
            extract($__data, EXTR_SKIP);
            include $__file;
        })($this->viewPath($theme, $view, $type), ['type' => $type] + $data);
        $theme->getFooter();
    }

    private function viewPath(ThemeManager $theme, string $view, ContentTypeDefinition $type): string
    {
        $themePath = rtrim($theme->getThemePath(), '/\\') . DIRECTORY_SEPARATOR . 'content-types' . DIRECTORY_SEPARATOR;
        foreach ([$themePath . $type->key . DIRECTORY_SEPARATOR . $view . '.php', $themePath . $view . '.php'] as $file) {
            if (is_file($file)) {
                return $file;
            }
        }

        return ABSPATH . 'views/content-types/' . $view . '.php';
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>|null
     */
    private function schema(ContentTypeDefinition $type, array $entry, string $url, string $locale): ?array
    {
        try {
            return EntrySchema::forEntry($type, $entry, $url, $locale, (string) $entry['content'])['data'] ?? null;
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.types')->warning('Strukturierte Daten konnten nicht gebildet werden.', ['type' => $type->key, 'exception' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * SEO-Angaben einer Sprachfassung ohne Leeres, mit aufgelösten Platzhaltern und vollständigen Adressen.
     *
     * @param array<string, string> $own
     * @param array<string, mixed> $entry
     * @return array<string, string>
     */
    private function ownMeta(array $own, array $entry): array
    {
        $values = [];
        foreach (array_filter(array_map(trim(...), $own), static fn (string $value): bool => $value !== '') as $field => $value) {
            $values[$field] = in_array($field, ['canonical_url', 'og_image', 'twitter_image'], true) ? self::absolute($value) : SeoAnalysisService::getInstance()->resolveTemplateVariables($value, $entry);
        }

        return $values;
    }

    /**
     * @param array<string, string> $alternates
     * @param array<string, mixed>|null $schema
     * @param array<string, string> $own Angaben der Sprachfassung aus `ownMeta()`; sie gehen den übrigen vor
     * @param bool $teaser Der Text ist gesperrt, auf der Seite steht der Hinweis zum Zugang
     */
    private function meta(string $title, string $description, string $canonical, string $image, string $ogType, array $alternates, bool $noindex = false, ?array $schema = null, array $own = [], bool $teaser = false): void
    {
        try {
            $seo = SEOService::getInstance();
            $title = $own['meta_title'] ?? $title;
            $description = $own['meta_description'] ?? $description;
            $siteTitle = defined('SITE_NAME') ? (string) SITE_NAME : '';
            $separator = trim($seo->getTitleSeparator()) ?: '|';
            $seo->setRequestMeta(array_filter([
                'title' => $title . ($siteTitle !== '' && !str_contains($own['meta_title'] ?? '', $siteTitle) ? ' ' . $separator . ' ' . $siteTitle : ''),
                'og_title' => $own['og_title'] ?? $title,
                'twitter_title' => $own['twitter_title'] ?? $title,
                'og_description' => $own['og_description'] ?? '',
                'twitter_description' => $own['twitter_description'] ?? '',
                'description' => trim((string) preg_replace('/\s+/u', ' ', $description)),
                'canonical_url' => $own['canonical_url'] ?? $canonical,
                'og_image' => $own['og_image'] ?? $image,
                'twitter_image' => $own['twitter_image'] ?? '',
                'og_type' => $ogType,
                'alternates' => $alternates,
                'schema_entity' => $schema ?? [],
                'teaser' => $teaser ? '1' : '',
            ], static fn (mixed $value): bool => $value !== '' && $value !== []) + ($noindex ? ['robots_index' => false, 'robots_follow' => false] : []));
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.types')->warning('Kopfdaten konnten nicht gesetzt werden.', ['exception' => $e->getMessage()]);
        }
    }

    private static function track(string $slug, string $title): void
    {
        try {
            TrackingService::getInstance()->trackPageView(null, $slug, $title, isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null);
        } catch (\Throwable) {
            // Statistik darf keine Seite verhindern.
        }
    }

    private static function locale(Router $router): string
    {
        return $router->getRequestLocale() ?: 'de';
    }

    private static function textLocale(string $locale): string
    {
        return isset(self::TEXTS[$locale]) ? $locale : ($locale === 'de' ? 'de' : 'en');
    }

    private static function absolute(string $path): string
    {
        return preg_match('#^https?://#i', $path) === 1 ? $path : rtrim((string) SITE_URL, '/') . '/' . ltrim($path, '/');
    }
}
