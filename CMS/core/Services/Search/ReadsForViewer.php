<?php
/**
 * Such-Provider, deren Inhalte eine Zugriffsregel tragen können (4.6.1).
 *
 * `SearchDocumentProvider` liefert den vollen Text für den Index. Was die Website zu einem Treffer zeigt und womit sie ihn vergleicht,
 * kommt aus dieser Schnittstelle: nur der Teil, den die angemeldete Person lesen darf.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Search;

use CMS\Services\ContentTypes\SearchDocument;

if (!defined('ABSPATH')) {
    exit;
}

interface ReadsForViewer
{
    /**
     * Öffentliche Inhalte und verborgene, die die Person lesen darf; sonst fehlen sie. Ohne Leserecht sind Text und Feldwerte leer.
     *
     * @param list<int> $ids
     * @return array<int, SearchDocument> nach Nummer
     */
    public function documentsForViewer(array $ids, string $locale): array;
}
