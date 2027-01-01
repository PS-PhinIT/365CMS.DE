<?php
/**
 * SEO Service
 *
 * Schema.org, Sitemap, robots.txt
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;
use CMS\Hooks;
use CMS\Http\Client as HttpClient;
use CMS\Logger;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\VendorRegistry;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\ContentEditPermission;
use CMS\Services\SEO\SearchEngineVerification;
use CMS\Services\SEO\SeoAuditService;
use CMS\Services\SEO\SeoMetaService;
use CMS\Services\SEO\SeoSitemapService;

if (!defined('ABSPATH')) {
    exit;
}

VendorRegistry::instance()->loadPackage('melbahja-seo');

class SEOService
{
    private const DEFAULT_AUDIT_ROW_LIMIT_PER_TYPE = 1000;

    private static ?self $instance = null;

    private readonly SeoMetaService $metaService;
    private readonly SeoSitemapService $sitemapService;
    private readonly SeoAuditService $auditService;
    private bool $requestMetaHooksRegistered = false;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * Backwards-compatible singleton alias for existing plugins.
     */
    public static function instance(): self
    {
        return self::getInstance();
    }

    private function __construct()
    {
        $db = Database::instance();
        $logger = Logger::instance()->withChannel('seo');
        $prefix = $db->getPrefix();

        $this->metaService = new SeoMetaService($db, $prefix);
        $this->sitemapService = new SeoSitemapService($db, $logger, HttpClient::getInstance(), $prefix, $this->metaService);
        $this->auditService = new SeoAuditService($db, $prefix);
    }

    /** Verstecktes Feld am Ende der SEO-Karte in den Editoren für Seiten und Beiträge */
    public const FORM_COMPLETE_FIELD = 'seo_form_complete';
    public const KEPT_NOTICE = ' Die SEO-Angaben wurden nicht übernommen, weil das Formular unvollständig oder vor einem Update geladen war. Bitte die Seite neu laden und die Angaben prüfen.';

    /**
     * Kam das Formular samt SEO-Karte vollständig an? Bricht die Ansicht vorher ab, würden leere Felder die gespeicherten
     * Angaben löschen und noindex aufheben (4.4.6). Nur für die Editoren, nicht für andere Aufrufer von saveContentMeta().
     *
     * @param array<string, mixed> $post
     */
    public static function formIsComplete(array $post): bool
    {
        return !empty($post[self::FORM_COMPLETE_FIELD]);
    }

    public function getContentMeta(string $contentType, int $contentId): array
    {
        return $this->metaService->getContentMeta($contentType, $contentId);
    }

    /**
     * @param array<string, mixed> $data
     * @throws \RuntimeException auch wenn der Inhalt veröffentlicht ist (auch vor dem Papierkorb) und das angemeldete Konto Änderungen freigeben lassen muss (4.5.0)
     */
    public function saveContentMeta(string $contentType, int $contentId, array $data): void
    {
        ApprovalRunService::exclusive([['type' => $contentType, 'id' => $contentId]], function () use ($contentType, $contentId, $data): void {
            if (PublishGate::instance()->heldIds($contentType, [$contentId], true) !== []) {
                throw new \RuntimeException(ContentDraftService::text('held_refused'));
            }
            $this->metaService->saveContentMeta($contentType, $contentId, $data);
            ApprovalRunService::getInstance()->afterEdit($contentType, $contentId, ContentEditPermission::currentUserId());
        }, static fn () => throw new \RuntimeException('Der Inhalt wird gerade von einer anderen Anfrage gespeichert.'));
    }

    /** @return array<string, mixed> geprüfte Werte, ohne zu schreiben (4.5.0) */
    public function cleanValues(string $contentType, array $data): array
    {
        return $this->metaService->cleanValues($contentType, $data);
    }

    public function forgetContentMeta(string $contentType, int $contentId): void
    {
        $this->metaService->forgetContentMeta($contentType, $contentId);
    }

    public function getAuditRows(int $limitPerType = self::DEFAULT_AUDIT_ROW_LIMIT_PER_TYPE): array
    {
        return $this->auditService->getAuditRows($limitPerType);
    }

    public function renderCurrentHeadTags(): string
    {
        return $this->metaService->renderCurrentHeadTags();
    }

    /**
     * SEO-Daten der aktuellen Seite/des Beitrags inkl. Overrides (Meta-Titel, -Beschreibung,
     * Canonical, Robots, Open Graph, Twitter) – für Themes mit eigener Head-Ausgabe.
     *
     * @return array<string, mixed>
     */
    public function getCurrentSeoPayload(): array
    {
        return $this->metaService->getCurrentSeoPayload();
    }

    /**
     * Stores metadata only for the active HTTP request. No database value is changed.
     *
     * @param array<string,mixed> $payload
     */
    public function setRequestMeta(array $payload): void
    {
        $this->metaService->setRequestMeta(array_merge($this->metaService->getRequestMeta(), $payload));
        $this->registerRequestMetaHooks();
    }

    /** Bild für die Teilen-Vorschau, wenn der Inhalt selbst keines nennt; Titel, Beschreibung und Schema bleiben (4.5.3). */
    public function setRequestImage(string $url): void
    {
        $this->metaService->setRequestImage($url);
    }

    public function setTitle(string $title): void
    {
        $this->setRequestMeta(['title' => $title]);
    }

    public function setDescription(string $description): void
    {
        $this->setRequestMeta(['description' => $description]);
    }

    public function setCanonical(string $canonicalUrl): void
    {
        $this->setRequestMeta(['canonical_url' => $canonicalUrl]);
    }

    /** @param array<string,mixed> $values */
    public function setOpenGraph(array $values): void
    {
        $map = [
            'og:title' => 'og_title',
            'og:description' => 'og_description',
            'og:image' => 'og_image',
            'og:type' => 'og_type',
            'og:url' => 'canonical_url',
            'og:site_name' => 'og_site_name',
        ];
        $payload = [];
        foreach ($map as $source => $target) {
            if (array_key_exists($source, $values)) {
                $payload[$target] = $values[$source];
            }
        }

        $this->setRequestMeta($payload);
    }

    public function addMeta(string $name, string $value, string $type = 'name'): void
    {
        $name = strtolower(trim($name));
        $type = strtolower(trim($type));
        $map = [
            'description' => 'description',
            'keywords' => 'keywords',
            'og:title' => 'og_title',
            'og:description' => 'og_description',
            'og:image' => 'og_image',
            'og:type' => 'og_type',
            'og:url' => 'canonical_url',
            'og:site_name' => 'og_site_name',
            'twitter:card' => 'twitter_card',
            'twitter:title' => 'twitter_title',
            'twitter:description' => 'twitter_description',
            'twitter:image' => 'twitter_image',
        ];
        if (($type === 'name' || $type === 'property') && isset($map[$name])) {
            $this->setRequestMeta([$map[$name] => $value]);
        }
    }

    /**
     * Generate Schema.org JSON-LD for Organization.
     */
    public function generateOrganizationSchema(): string
    {
        return $this->metaService->generateOrganizationSchema();
    }

    /**
     * Generate Schema.org JSON-LD for WebSite.
     */
    public function generateWebSiteSchema(): string
    {
        return $this->metaService->generateWebSiteSchema();
    }

    /**
     * Generate Schema.org JSON-LD for WebPage.
     */
    public function generateWebPageSchema(string $title, string $description, string $url): string
    {
        return $this->metaService->generateWebPageSchema($title, $description, $url);
    }

    /**
     * Generate XML Sitemap index.
     */
    public function generateSitemap(): string
    {
        return $this->sitemapService->generateSitemap();
    }

    /**
     * Eine Datei des Sitemap-Bundles (sitemap.xml, pages.xml, posts.xml, plugins.xml, images.xml, news.xml).
     */
    public function getSitemapFile(string $fileName): string
    {
        return $this->sitemapService->getSitemapFile($fileName);
    }

    /**
     * Antwort für eine Datei des Sitemap-Bundles mit Status (200, 404, 503), Inhalt, Pfad der gespeicherten Datei
     * (für ETag/Last-Modified) und Retry-After (Audit 4.3.6 PERF-01/PERF-12).
     *
     * @return array{status: int, body: string, path: ?string, retry_after: int}
     */
    public function getSitemapResponse(string $fileName): array
    {
        return $this->sitemapService->getSitemapResponse($fileName);
    }

    public function invalidateSavedSitemaps(): void
    {
        $this->sitemapService->invalidateSavedSitemaps();
    }

    /**
     * Generate robots.txt.
     */
    public function generateRobotsTxt(?string $siteUrl = null): string
    {
        return $this->sitemapService->generateRobotsTxt($siteUrl);
    }

    /**
     * Save sitemap bundle to disk.
     */
    public function saveSitemap(): bool
    {
        return $this->sitemapService->saveSitemap();
    }

    public function generateImageSitemap(): string
    {
        return $this->sitemapService->generateImageSitemap();
    }

    public function generateNewsSitemap(): string
    {
        return $this->sitemapService->generateNewsSitemap();
    }

    public function saveImageSitemap(): bool
    {
        return $this->sitemapService->saveImageSitemap();
    }

    public function saveNewsSitemap(): bool
    {
        return $this->sitemapService->saveNewsSitemap();
    }

    public function saveSitemapBundle(): bool
    {
        return $this->sitemapService->saveSitemapBundle();
    }

    /**
     * Save robots.txt to file.
     */
    public function saveRobotsTxt(?string $siteUrl = null): bool
    {
        return $this->sitemapService->saveRobotsTxt($siteUrl);
    }

    /**
     * Get Custom Header Code.
     */
    public function getCustomHeaderCode(): string
    {
        return $this->metaService->getCustomHeaderCode();
    }

    /**
     * Meta-Tags zur Website-Verifizierung (Google, Bing, Yandex, Seznam, Naver, Baidu).
     */
    public function getSearchEngineVerificationTags(): string
    {
        return SearchEngineVerification::renderTags();
    }

    /**
     * Get all Analytics Head Code.
     */
    public function getAnalyticsHeadCode(): string
    {
        return $this->metaService->getAnalyticsHeadCode();
    }

    /**
     * Get Analytics Body Code.
     */
    public function getAnalyticsBodyCode(): string
    {
        return $this->metaService->getAnalyticsBodyCode();
    }

    /**
     * @return array<string, list<string>>
     */
    public function getAnalyticsCspSources(): array
    {
        return $this->metaService->getAnalyticsCspSources();
    }

    /**
     * Aktive, validierte Analytics-Anbieter (z. B. damit Themes kein doppeltes Tracking ausgeben).
     *
     * @return array{respectDnt: bool, providers: array<string, array<string, mixed>>}
     */
    public function getAnalyticsClientConfig(): array
    {
        return $this->metaService->getAnalyticsClientConfig();
    }

    /**
     * Get SEO homepage title.
     */
    public function getHomepageTitle(string $default = ''): string
    {
        return $this->metaService->getHomepageTitle($default);
    }

    /**
     * Get SEO homepage meta description.
     */
    public function getHomepageDescription(string $default = ''): string
    {
        return $this->metaService->getHomepageDescription($default);
    }

    /**
     * Get global meta description.
     */
    public function getMetaDescription(string $default = ''): string
    {
        return $this->metaService->getMetaDescription($default);
    }

    public function getSitemapSettings(): array
    {
        return $this->metaService->getSitemapSettings();
    }

    /**
     * Get site title format.
     */
    public function getSiteTitleFormat(): string
    {
        return $this->metaService->getSiteTitleFormat();
    }

    /**
     * Get title separator.
     */
    public function getTitleSeparator(): string
    {
        return $this->metaService->getTitleSeparator();
    }

    public function getLastSitemapError(): ?string
    {
        return $this->sitemapService->getLastSitemapError();
    }

    private function registerRequestMetaHooks(): void
    {
        if ($this->requestMetaHooksRegistered || !class_exists(Hooks::class)) {
            return;
        }

        $this->requestMetaHooksRegistered = true;
        Hooks::addFilter('page_title', function (mixed $title): string {
            $requestMeta = $this->metaService->getRequestMeta();
            $requestTitle = trim((string) ($requestMeta['title'] ?? ''));

            return $requestTitle !== '' ? $requestTitle : (string) $title;
        }, 1000);
        // Audit 4.3.6 (REFS-24): Der Filter `phinit_head_meta_data` (PHINIT-Theme, weder im Repository noch im Marktplatz)
        // entfällt; weder der Core noch ein ausgeliefertes Theme löste ihn aus.
    }
}
