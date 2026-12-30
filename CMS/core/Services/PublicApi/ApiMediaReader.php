<?php
/**
 * Angaben zu Mediendateien veröffentlichter Inhalte (4.4.0, V44-04).
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

use CMS\Services\Media\MediaPresentation;
use CMS\Database;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Media\MediaUsageIndex;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Genannt werden nur Dateien, die als Beitragsbild oder im öffentlichen Text stehen. Der Verwendungsindex kennt auch Dateien aus
 * nicht öffentlichen Feldern und aus Entwürfen von Übersetzungen, deshalb wird der Pfad im sichtbaren Text gegengeprüft.
 */
final class ApiMediaReader
{
    /**
     * @param list<ApiContentSource> $sources
     * @param list<string> $locales Sprachen, deren Texte der Client sehen darf
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function page(array $sources, array $locales, ?int $contentId, int $page, int $perPage): array
    {
        if (!MediaUsageIndex::getInstance()->isBuilt()) {
            throw new ApiException(503, 'temporarily_unavailable', 'Das Verzeichnis der Medien ist noch nicht aufgebaut.', ['Retry-After' => '3600']);
        }
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $base = preg_replace('/[^A-Za-z0-9_-]/', '', basename((string) parse_url((string) UPLOAD_URL, PHP_URL_PATH))) ?: 'uploads';
        $parts = [];
        foreach ($sources as $source) {
            // Adressen im Text vereinheitlichen (JSON-maskiert, /media-file?path=… kodiert) und den ganzen Pfad verlangen: Sonst
            // träfe „bericht.pdf“ auch „2026/bericht.pdf“ oder „bericht.pdf.zip“. Der Vergleich mit LOCATE spart das Muster meist.
            $inText = static function (string $column) use ($base): string {
                $text = "REPLACE(REPLACE(REPLACE({$column}, '\\\\/', '/'), '%2F', '/'), '%20', ' ')";

                return "(LOCATE(mu.media_path, {$text}) > 0 AND {$text} REGEXP CONCAT('(uploads/|{$base}/|path=)\\\\Q', mu.media_path, '\\\\E([^A-Za-z0-9._-]|\$)'))";
            };
            $available = implode(' OR ', array_map($source->availableSql(...), $locales)) ?: '0';
            $texts = $source->definition?->hasImage !== false ? ["(mu.context = 'featured' AND ({$available}))"] : [];
            foreach ($source->definition?->hasContent !== false ? $locales : [] as $locale) {
                if (LocaleRegistry::isTableLocale($locale)) {
                    $texts[] = "EXISTS (SELECT 1 FROM {$prefix}" . TranslationRepository::TABLE . ' ct WHERE ct.site_id = ' . TranslationRepository::SITE_ID
                        . " AND ct.entity_type = '{$source->kind}' AND ct.entity_id = e.id AND ct.locale = '{$locale}' AND ct.status = '" . TranslationRepository::PUBLISHED . "' AND " . $inText('ct.content_json') . ')';
                } elseif (in_array($locale, ['de', 'en'], true)) {
                    $texts[] = '(' . $source->availableSql($locale) . ' AND ' . $inText('e.content' . ($locale === 'en' ? '_en' : '')) . ')';
                }
            }
            if ($texts === []) {
                continue;
            }
            $parts[] = "SELECT mu.media_path FROM {$prefix}media_usage mu INNER JOIN {$prefix}{$source->table} e ON e.id = mu.content_id
                WHERE mu.content_type = '{$source->kind}' AND " . $source->visibleSql() . ($contentId !== null ? ' AND e.id = ' . $contentId : '')
                . " AND mu.media_path NOT LIKE 'member/%' AND mu.media_path NOT LIKE 'import/%' AND (" . implode(' OR ', $texts) . ')';
        }
        if ($parts === []) {
            return ['data' => [], 'total' => 0];
        }
        $union = implode(' UNION ', $parts);
        $total = (int) $db->get_var("SELECT COUNT(*) FROM ({$union}) files");
        $paths = array_map('strval', $db->get_col("SELECT media_path FROM ({$union}) files ORDER BY media_path LIMIT {$perPage} OFFSET " . (($page - 1) * $perPage)) ?: []);
        $texts = [];
        if ($paths !== []) {
            foreach ($db->get_results("SELECT filepath, title, alt_text, caption FROM {$prefix}media WHERE filepath IN (" . implode(',', array_fill(0, count($paths), '?')) . ')', $paths) ?: [] as $row) {
                $texts[(string) $row->filepath] = $row;
            }
        }

        return ['data' => array_map(fn (string $path): array => $this->item($path, $texts[$path] ?? null), $paths), 'total' => $total];
    }

    /** @return array<string, mixed> */
    /** @return array{x: int, y: int}|null */
    private static function focus(string $path): ?array
    {
        $value = sscanf((string) (MediaPresentation::entries()[$path]['f'] ?? ''), '%d%% %d%%');

        return is_array($value) && isset($value[0], $value[1]) ? ['x' => (int) $value[0], 'y' => (int) $value[1]] : null;
    }

    private function item(string $path, ?object $texts): array
    {
        $file = rtrim((string) UPLOAD_PATH, '/\\') . '/' . $path;
        $exists = !str_contains($path, '..') && is_file($file);
        $mime = $exists ? (string) (@mime_content_type($file) ?: 'application/octet-stream') : null;
        $size = $exists && str_starts_with((string) $mime, 'image/') ? @getimagesize($file) : false;

        return [
            'path' => $path,
            'url' => rtrim((string) UPLOAD_URL, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $path))),
            'mime_type' => $mime,
            'size' => $exists ? (int) filesize($file) : null,
            'width' => $size !== false && $size[0] > 0 ? $size[0] : null,
            'height' => $size !== false && $size[1] > 0 ? $size[1] : null,
            'title' => trim((string) ($texts->title ?? '')),
            'alt' => trim((string) ($texts->alt_text ?? '')),
            'caption' => trim((string) ($texts->caption ?? '')),
            // 4.4.1: Prozentwerte für `object-position`, null = Bildmitte.
            'focus' => self::focus($path),
        ];
    }
}
