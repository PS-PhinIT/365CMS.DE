<?php
/**
 * Extraktor des Cores für den Verwendungsindex (4.1.0, Bereich 2b). Nur lesende Abfragen mit gebundenen Parametern.
 *
 * @package CMSv2\Core\Services\Media\Usage
 */

declare(strict_types=1);

namespace CMS\Services\Media\Usage;

use CMS\Database;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Downloads\DownloadImageService;
use CMS\Services\Media\MediaReferenceExtractor;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads: Download-Bild, Screenshots und Beschreibungen (Dateiversionen liegen im privaten Speicher, nicht in der Mediathek).
 */
final class DownloadReferenceExtractor implements MediaReferenceExtractor
{
    public function contentType(): string
    {
        return 'download';
    }

    public function label(): string
    {
        return 'Download';
    }

    public function ids(int $afterId, int $limit): array
    {
        $db = Database::instance();

        return array_map('intval', $db->get_col(
            "SELECT id FROM {$db->getPrefix()}downloads_items WHERE id > ? ORDER BY id ASC LIMIT " . max(1, min(1000, $limit)),
            [$afterId]
        ));
    }

    public function load(int $id): ?array
    {
        $db = Database::instance();
        $row = $db->get_row(
            "SELECT id, title, slug, cover_media, summary, description, custom_fields_json FROM {$db->getPrefix()}downloads_items WHERE id = ? LIMIT 1",
            [$id]
        );
        if ($row === null) {
            return null;
        }

        return [
            'title' => ContentTableReferenceExtractor::title((string) ($row->title ?? ''), (string) ($row->slug ?? ''), 'Download', $id),
            'edit_url' => '/admin/downloads?action=edit&id=' . $id,
            'values' => [
                ['context' => 'featured', 'value' => (string) ($row->cover_media ?? '')],
                // 4.5.3: Screenshots, sobald es welche gab.
                ...array_map(static fn (array $shot): array => ['context' => 'gallery', 'value' => $shot['path']], DownloadImageService::isUsed() ? DownloadImageService::getInstance()->screenshots($id) : []),
                ['context' => 'content', 'value' => (string) ($row->summary ?? '')],
                ['context' => 'content', 'value' => (string) ($row->description ?? '')],
                // 4.4.0: eigene Felder und Sprachfassungen.
                ['context' => 'content', 'value' => array_values(CustomFieldValueBag::fromJson(isset($row->custom_fields_json) ? (string) $row->custom_fields_json : null)->all())],
                ...array_map(static fn (string $text): array => ['context' => 'content', 'value' => $text], TranslationRepository::getInstance()->texts('download', $id)),
                // 4.5.0: Ein Bild, das bisher nur in der Arbeitsfassung einer Sprachfassung steht, wird gebraucht.
                ...(ContentDraftRepository::available($db) ? (new ContentDraftRepository($db))->mediaValues('download', $id) : []),
            ],
        ];
    }
}
