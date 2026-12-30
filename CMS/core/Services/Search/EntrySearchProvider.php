<?php
/**
 * Such-Provider für einen eigenen Inhaltstyp (4.4.0, V44-01), eine Instanz je Typ mit „in der Suche“.
 *
 * Anders als Beiträge und Seiten haben die Einträge keine eigene Abfrage auf der Suchseite; ihre Treffer kommen aus dem
 * Suchindex (SearchIndexHooks::appendIndexResults()).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Search;

use CMS\Database;
use CMS\Services\Content\Types\ContentTypeDefinition;

if (!defined('ABSPATH')) {
    exit;
}

final class EntrySearchProvider extends AbstractTableSearchProvider
{
    public function __construct(private readonly ContentTypeDefinition $type, ?Database $db = null)
    {
        parent::__construct($db);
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

    protected function table(): string
    {
        return 'content_entries';
    }

    protected function translationType(): string
    {
        return 'content_entry';
    }

    protected function scopeCondition(): string
    {
        return 'c.content_type_id = ' . $this->type->id;
    }

    protected function localeCondition(string $locale): ?string
    {
        // Wie bei Seiten: ohne Übersetzung die deutsche Fassung; nur englisch gepflegte Einträge haben keine deutsche Ansicht.
        return $locale === 'de' ? "c.title <> ''" : '';
    }

    protected function buildUrl(array $row, string $locale): string
    {
        return $this->type->entryPath($row, $locale);
    }
}
