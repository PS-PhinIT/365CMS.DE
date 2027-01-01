<?php
declare(strict_types=1);

namespace CMS\Services\SEO;

use CMS\Contracts\DatabaseInterface;

if (!defined('ABSPATH')) {
    exit;
}

final class SeoMetaService
{
    private readonly SeoSettingsStore $settings;
    private readonly SeoMetaRepository $repository;
    private readonly SeoSchemaRenderer $schemaRenderer;
    private readonly SeoAnalyticsRenderer $analyticsRenderer;
    private readonly SeoHeadRenderer $headRenderer;

    public function __construct(
        DatabaseInterface $db,
        string $prefix
    ) {
        $this->settings = new SeoSettingsStore($db, $prefix);
        $this->repository = new SeoMetaRepository($db, $prefix);
        $this->schemaRenderer = new SeoSchemaRenderer($this->settings);
        $this->analyticsRenderer = new SeoAnalyticsRenderer($this->settings);
        $this->headRenderer = new SeoHeadRenderer($this->repository, $this->settings, $this->schemaRenderer);
    }

    public function getContentMeta(string $contentType, int $contentId): array
    {
        return $this->repository->getContentMeta($contentType, $contentId);
    }

    public function saveContentMeta(string $contentType, int $contentId, array $data): void
    {
        $this->repository->saveContentMeta($contentType, $contentId, $data);
    }

    /** @return array<string, mixed> geprüfte Werte, ohne zu schreiben (4.5.0) */
    public function cleanValues(string $contentType, array $data): array
    {
        return $this->repository->cleanValues($contentType, $data);
    }

    public function forgetContentMeta(string $contentType, int $contentId): void
    {
        $this->repository->forgetContentMeta($contentType, $contentId);
    }

    public function renderCurrentHeadTags(): string
    {
        return $this->headRenderer->renderCurrentHeadTags();
    }

    /**
     * @return array<string, mixed>
     */
    public function getCurrentSeoPayload(): array
    {
        return $this->headRenderer->getCurrentPayload();
    }

    /** @param array<string,mixed> $payload */
    public function setRequestMeta(array $payload): void
    {
        $this->headRenderer->setRequestMeta($payload);
    }

    public function setRequestImage(string $url): void
    {
        $this->headRenderer->setRequestImage($url);
    }

    /** @return array<string,mixed> */
    public function getRequestMeta(): array
    {
        return $this->headRenderer->getRequestMeta();
    }

    public function generateOrganizationSchema(): string
    {
        return $this->schemaRenderer->generateOrganizationSchema();
    }

    public function generateWebSiteSchema(): string
    {
        return $this->schemaRenderer->generateWebSiteSchema();
    }

    public function generateWebPageSchema(string $title, string $description, string $url): string
    {
        return $this->schemaRenderer->generateWebPageSchema($title, $description, $url);
    }

    public function getCustomHeaderCode(): string
    {
        return $this->settings->getCustomHeaderCode();
    }

    public function getAnalyticsHeadCode(): string
    {
        return $this->analyticsRenderer->getAnalyticsHeadCode();
    }

    public function getAnalyticsBodyCode(): string
    {
        return $this->analyticsRenderer->getAnalyticsBodyCode();
    }

    /**
     * @return array<string, list<string>>
     */
    public function getAnalyticsCspSources(): array
    {
        return $this->analyticsRenderer->getCspSources();
    }

    /**
     * @return array{respectDnt: bool, providers: array<string, array<string, mixed>>}
     */
    public function getAnalyticsClientConfig(): array
    {
        return $this->analyticsRenderer->getClientConfig();
    }

    public function getHomepageTitle(string $default = ''): string
    {
        return $this->settings->getHomepageTitle($default);
    }

    public function getHomepageDescription(string $default = ''): string
    {
        return $this->settings->getHomepageDescription($default);
    }

    public function getMetaDescription(string $default = ''): string
    {
        return $this->settings->getMetaDescription($default);
    }

    public function getSitemapSettings(): array
    {
        return $this->settings->getSitemapSettings();
    }

    public function getSiteTitleFormat(): string
    {
        return $this->settings->getSiteTitleFormat();
    }

    public function getTitleSeparator(): string
    {
        return $this->settings->getTitleSeparator();
    }

    public function getSetting(string $key, string $default = ''): string
    {
        return $this->settings->getSetting($key, $default);
    }
}
