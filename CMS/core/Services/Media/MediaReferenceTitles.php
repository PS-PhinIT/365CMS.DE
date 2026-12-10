<?php
/**
 * Optionale Ergänzung zu `MediaReferenceExtractor` (Audit 4.2.0, AP-12.1): Titel und Editor-Link vieler Inhalte in einer Abfrage.
 *
 * `MediaUsageIndex::usageMap()` braucht für die Anzeige der Verwendungen nur Titel und Link. Ohne diese Schnittstelle lädt der
 * Index jeden verwendenden Inhalt einzeln über `load()` samt durchsuchbarer Werte (bei Beiträgen Inhalt DE/EN): In einem
 * Medienordner mit 416 Bildern waren das 220 Einzelabfragen.
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

if (!defined('ABSPATH')) {
    exit;
}

interface MediaReferenceTitles
{
    /**
     * Titel und Editor-Link je ID; IDs, die es nicht (mehr) gibt, fehlen im Ergebnis.
     *
     * @param list<int> $ids
     * @return array<int, array{title:string, edit_url:string}>
     */
    public function describeMany(array $ids): array;
}
