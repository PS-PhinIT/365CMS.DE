<?php
/** Verwendungen der Kategoriebilder von Downloads (4.5.3). */

declare(strict_types=1);

namespace CMS\Services\Media\Usage;

use CMS\Database;
use CMS\Services\Downloads\DownloadImageService;
use CMS\Services\Media\MediaReferenceExtractor;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Download-Kategorien mit Bild. Ohne Kategoriebilder auf der Website ist die Liste leer; die Spalte fehlt vor dem Datenbank-Update.
 */
final class DownloadCategoryReferenceExtractor implements MediaReferenceExtractor
{
    public function contentType(): string
    {
        return 'download_category';
    }

    public function label(): string
    {
        return 'Download-Kategorie';
    }

    public function ids(int $afterId, int $limit): array
    {
        if (!DownloadImageService::isUsed() || !DownloadImageService::getInstance()->isAvailable()) {
            return [];
        }
        $db = Database::instance();

        return array_map('intval', $db->get_col(
            "SELECT id FROM {$db->getPrefix()}downloads_terms WHERE id > ? AND term_type = 'category' AND image_media <> '' ORDER BY id ASC LIMIT " . max(1, min(1000, $limit)),
            [$afterId]
        ));
    }

    public function load(int $id): ?array
    {
        if (!DownloadImageService::isUsed() || !DownloadImageService::getInstance()->isAvailable()) {
            return null;
        }
        $db = Database::instance();
        $row = $db->get_row("SELECT id, name, slug, image_media FROM {$db->getPrefix()}downloads_terms WHERE id = ? AND term_type = 'category' LIMIT 1", [$id]);
        if ($row === null) {
            return null;
        }

        return [
            'title' => ContentTableReferenceExtractor::title((string) $row->name, (string) $row->slug, 'Download-Kategorie', $id),
            'edit_url' => '/admin/downloads?tab=categories&edit=' . $id,
            'values' => [['context' => 'featured', 'value' => (string) $row->image_media]],
        ];
    }
}
