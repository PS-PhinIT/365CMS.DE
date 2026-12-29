<?php
/**
 * Sitemap-Adressen eines eigenen Inhaltstyps: Übersicht und öffentliche Einträge, Englisch nur mit eigener Fassung.
 *
 * @package CMSv2\Core\Services\Content\Types
 */

declare(strict_types=1);

namespace CMS\Services\Content\Types;

use CMS\Services\ContentTypes\SitemapEntryProvider;
use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class EntrySitemapProvider implements SitemapEntryProvider
{
    public function __construct(private readonly ContentTypeDefinition $type)
    {
    }

    public function type(): string
    {
        return $this->type->key;
    }

    public function label(): string
    {
        return $this->type->label;
    }

    public function capability(): string
    {
        return $this->type->manageCapability();
    }

    public function sitemapEntries(): iterable
    {
        $repository = ContentEntryRepository::getInstance();
        if ($this->type->hasArchive && ($changed = $repository->lastPublicChange($this->type, 'de')) !== '') {
            yield ['url' => $this->type->archivePath(), 'lastmod' => $changed, 'priority' => 0.6, 'changefreq' => 'weekly'];
        }
        foreach ($repository->publicRows($this->type) as $row) {
            $lastmod = max((string) $row['updated_at'], (string) $row['published_at']);
            if (trim((string) $row['title']) !== '') {
                yield ['url' => $this->type->entryPath($row), 'lastmod' => $lastmod, 'priority' => 0.6, 'changefreq' => 'monthly'];
            }
            if (!empty($row['has_en'])) {
                yield ['url' => $this->type->entryPath($row, 'en'), 'lastmod' => $lastmod, 'priority' => 0.6, 'changefreq' => 'monthly'];
            }
            foreach (TranslationRepository::getInstance()->publishedSlugs('content_entry', (int) $row['id']) as $locale => $slug) {
                yield ['url' => $this->type->entryPath(['slug_' . $locale => $slug] + $row, $locale), 'lastmod' => $lastmod, 'priority' => 0.6, 'changefreq' => 'monthly'];
            }
        }
    }
}
