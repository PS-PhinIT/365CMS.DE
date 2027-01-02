<?php
/**
 * Sitemap-Adressen eines eigenen Inhaltstyps: Übersicht und öffentliche Einträge, Englisch nur mit eigener Fassung.
 *
 * @package CMSv2\Core\Services\Content\Types
 */

declare(strict_types=1);

namespace CMS\Services\Content\Types;

use CMS\Services\Access\ContentAccess;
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
        // Blockweise: eine Abfrage der Sprachfassungen je 500 Einträge statt je Eintrag (4.4.6).
        $block = [];
        foreach ($repository->publicRows($this->type) as $row) {
            $block[] = $row;
            if (count($block) === 500) {
                yield from $this->entriesOf($block);
                $block = [];
            }
        }
        yield from $this->entriesOf($block);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return \Generator<int, array{url:string, lastmod:string, priority:float, changefreq:string}>
     */
    private function entriesOf(array $rows): \Generator
    {
        $rows = ContentAccess::indexedRows($rows, $this->type->key);
        $slugs = TranslationRepository::getInstance()->publishedSlugsFor('content_entry', array_map('intval', array_column($rows, 'id')));
        foreach ($rows as $row) {
            $entry = ['lastmod' => max((string) $row['updated_at'], (string) $row['published_at']), 'priority' => 0.6, 'changefreq' => 'monthly'];
            if (trim((string) $row['title']) !== '') {
                yield ['url' => $this->type->entryPath($row)] + $entry;
            }
            if (!empty($row['has_en'])) {
                yield ['url' => $this->type->entryPath($row, 'en')] + $entry;
            }
            foreach ($slugs[(int) $row['id']] ?? [] as $locale => $slug) {
                yield ['url' => $this->type->entryPath(['slug_' . $locale => $slug] + $row, $locale)] + $entry;
            }
        }
    }
}
