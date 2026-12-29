<?php
/**
 * Optionale Fähigkeit eines Inhaltstyps (4.4.0): eigene Adressen in der Sitemap (`plugins.xml`).
 *
 * Angemeldet wie die übrigen Fähigkeiten über ContentTypeRegistry; SeoSitemapService prüft jede Adresse wie die Einträge
 * des Filters `cms_sitemap_entries` (nur die eigene Website, keine doppelten).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\ContentTypes;

if (!defined('ABSPATH')) {
    exit;
}

interface SitemapEntryProvider extends ContentTypeProvider
{
    /**
     * Öffentliche Adressen, möglichst als Generator (blockweise gelesen).
     *
     * @return iterable<array{url:string, lastmod?:string, priority?:float, changefreq?:string}>
     */
    public function sitemapEntries(): iterable;
}
