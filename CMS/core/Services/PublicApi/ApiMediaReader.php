<?php
/**
 * Angaben zu Mediendateien veröffentlichter Inhalte (4.4.0, V44-04).
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

use CMS\CacheManager;
use CMS\Database;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Media\MediaPathNormalizer;
use CMS\Services\Media\MediaPresentation;
use CMS\Services\Media\MediaUsageIndex;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Genannt werden nur Dateien, die als Beitragsbild oder im öffentlichen Text stehen. Der Verwendungsindex kennt auch Dateien aus
 * nicht öffentlichen Feldern und aus Entwürfen von Übersetzungen, deshalb wird der Pfad im sichtbaren Text gegengeprüft.
 *
 * Dateien aus gesperrtem Text fehlen (4.6.1); das Beitragsbild gehört zum Teaser. Im Gaststand aufrufen, die Liste gilt für alle.
 */
final class ApiMediaReader
{
    private const CACHE_KEY = 'public_api_media_paths';
    private const CACHE_SECONDS = 300;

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
        $all = $this->paths($sources, $locales, $contentId);
        $paths = array_slice($all, ($page - 1) * $perPage, $perPage);
        $texts = [];
        if ($paths !== []) {
            foreach ($db->get_results("SELECT filepath, title, alt_text, caption FROM {$prefix}media WHERE filepath IN (" . implode(',', array_fill(0, count($paths), '?')) . ')', $paths) ?: [] as $row) {
                $texts[(string) $row->filepath] = $row;
            }
        }

        return ['data' => array_map(fn (string $path): array => $this->item($path, $texts[$path] ?? null), $paths), 'total' => count($all)];
    }

    /** Nach dem Speichern oder Löschen eines Inhalts: Die Liste muss sofort stimmen (PublicApiHooks). */
    public static function forgetPaths(): void
    {
        CacheManager::instance()->delete(self::CACHE_KEY);
    }

    /**
     * Sortierte Liste aller öffentlichen Dateien, einmal abgefragt für Anzahl und Ausschnitt (4.4.6).
     *
     * Der Zwischenspeicher gilt höchstens fünf Minuten, weil Inhalte auch ohne Speichern öffentlich werden oder ablaufen.
     *
     * @param list<ApiContentSource> $sources
     * @param list<string>           $locales
     * @return list<string>
     */
    private function paths(array $sources, array $locales, ?int $contentId): array
    {
        if ($contentId !== null) {
            return $this->queryPaths($sources, $locales, $contentId);
        }
        $variant = sha1(implode(',', array_map(static fn (ApiContentSource $source): string => $source->key, $sources)) . '|' . implode(',', $locales));
        $cached = CacheManager::instance()->get(self::CACHE_KEY);
        $cached = array_filter(is_array($cached) ? $cached : [], static fn (mixed $entry): bool => is_array($entry) && (int) ($entry['at'] ?? 0) > time() - self::CACHE_SECONDS);
        if (is_array($cached[$variant]['paths'] ?? null)) {
            return array_map('strval', $cached[$variant]['paths']);
        }
        $started = time();
        $paths = $this->queryPaths($sources, $locales, null);
        // Je Auswahl aus Inhaltsarten und Sprachen ein Eintrag; gemeinsam unter einem Schlüssel, damit ein Löschen alle trifft.
        CacheManager::instance()->set(self::CACHE_KEY, array_slice($cached, -9, null, true) + [$variant => ['at' => $started, 'paths' => $paths]], self::CACHE_SECONDS);

        return $paths;
    }

    /**
     * @param list<ApiContentSource> $sources
     * @param list<string>           $locales
     * @return list<string>
     */
    private function queryPaths(array $sources, array $locales, ?int $contentId): array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $base = preg_replace('/[^A-Za-z0-9_-]/', '', basename((string) parse_url((string) UPLOAD_URL, PHP_URL_PATH))) ?: 'uploads';
        // Mit Bytefolge: Für die Datenbank sind „Bücher“ und „Bucher“ gleich, DISTINCT und UNION ließen sonst eine der Dateien weg.
        $select = 'SELECT mu.media_path, CAST(mu.media_path AS BINARY) AS raw_path ';
        $parts = [];
        $encoded = [];
        foreach ($sources as $source) {
            // Adressen im Text vereinheitlichen (JSON-maskiert, /media-file?path=… kodiert) und den ganzen Pfad verlangen: Sonst
            // träfe „bericht.pdf“ auch „2026/bericht.pdf“ oder „bericht.pdf.zip“. Der Vergleich mit LOCATE spart das Muster meist.
            $inText = static function (string $column) use ($base): string {
                $text = "REPLACE(REPLACE(REPLACE({$column}, '\\\\/', '/'), '%2F', '/'), '%20', ' ')";

                return "(LOCATE(mu.media_path, {$text}) > 0 AND {$text} REGEXP CONCAT('(uploads/|{$base}/|path=)\\\\Q', mu.media_path, '\\\\E([^A-Za-z0-9._-]|\$)') AND {$column} NOT LIKE '%cmsAccess%')";
            };
            $available = implode(' OR ', array_map($source->availableSql(...), $locales)) ?: '0';
            $visible = $source->visibleSql() . ($contentId !== null ? ' AND e.id = ' . $contentId : '');
            $readable = ContentAccess::fullTextSql('e', $source->contentType());
            $readable = $readable === '1 = 1' ? '' : ' AND ' . $readable;
            $texts = [];
            $columns = [];
            foreach ($source->definition?->hasContent !== false ? $locales : [] as $locale) {
                if (LocaleRegistry::isTableLocale($locale)) {
                    $texts[] = "EXISTS (SELECT 1 FROM {$prefix}" . TranslationRepository::TABLE . ' ct WHERE ct.site_id = ' . TranslationRepository::SITE_ID
                        . " AND ct.entity_type = '{$source->kind}' AND ct.entity_id = e.id AND ct.locale = '{$locale}' AND ct.status = '" . TranslationRepository::PUBLISHED . "' AND " . $inText('ct.content_json') . ')';
                    $columns[] = "(SELECT ct.content_json FROM {$prefix}" . TranslationRepository::TABLE . ' ct WHERE ct.site_id = ' . TranslationRepository::SITE_ID
                        . " AND ct.entity_type = '{$source->kind}' AND ct.entity_id = e.id AND ct.locale = '{$locale}' AND ct.status = '" . TranslationRepository::PUBLISHED . "' LIMIT 1)";
                } elseif (in_array($locale, ['de', 'en'], true)) {
                    $texts[] = '(' . $source->availableSql($locale) . ' AND ' . $inText('e.content' . ($locale === 'en' ? '_en' : '')) . ')';
                    $columns[] = 'CASE WHEN ' . $source->availableSql($locale) . ' THEN e.content' . ($locale === 'en' ? '_en' : '') . ' END';
                }
            }
            $files = static fn (string $usage): string => "FROM {$prefix}media_usage {$usage} INNER JOIN {$prefix}{$source->table} e ON e.id = {$usage}.content_id
                WHERE {$usage}.content_type = '{$source->kind}' AND {$visible} AND {$usage}.media_path NOT LIKE 'member/%' AND {$usage}.media_path NOT LIKE 'import/%'";
            $featured = null;
            if ($source->definition?->hasImage !== false) {
                // Ein Filter darf Inhalte mit Regel ganz verbergen; SQL kennt sein Urteil nicht.
                $teaser = ContentAccess::hasFilter() ? $readable : '';
                $featured = static fn (string $usage): string => $files($usage) . " AND {$usage}.context = 'featured' AND ({$available})" . $teaser;
                $parts[] = $select . $featured('mu');
            }
            if ($texts !== []) {
                // Der Vergleich mit dem Text ist der teure Teil. Dateien, die schon als Beitragsbild öffentlich sind, brauchen ihn
                // nicht; CASE legt die Reihenfolge fest.
                $inText = '(' . implode(' OR ', $texts) . ')';
                $parts[] = $select . $files('mu') . $readable . ' AND ' . ($featured === null ? $inText
                    : 'CASE WHEN EXISTS (SELECT 1 ' . $featured('fu') . " AND fu.media_path = mu.media_path AND CAST(fu.media_path AS BINARY) = CAST(mu.media_path AS BINARY)) THEN 0 ELSE {$inText} END");
                $encoded += $this->encodedPaths($files('mu') . $readable, $source, $columns);
            }
        }
        if ($parts === []) {
            return [];
        }

        // Als eigener Teil der Abfrage, damit die Datenbank einheitlich sortiert.
        $encoded = array_map('strval', array_keys($encoded));
        if ($encoded !== []) {
            $parts[] = "{$select}FROM {$prefix}media_usage mu WHERE CAST(mu.media_path AS BINARY) IN (" . implode(', ', array_fill(0, count($encoded), '?')) . ')';
        }

        // DISTINCT für den Fall eines einzigen Teils: Dann entfernt kein UNION die Dubletten.
        return array_map('strval', $db->get_col('SELECT DISTINCT' . substr(implode(' UNION ', $parts), 6) . ' ORDER BY media_path, raw_path', $encoded) ?: []);
    }

    /**
     * Dateien mit Umlaut, Leerzeichen oder anderen Sonderzeichen im Pfad, die im sichtbaren Text stehen (4.4.6). Dort steht ihr Pfad
     * kodiert (`B%C3%BCcher`, `Kontrolle+1.jpg`, `\u00fc`), was SQL nicht auflösen kann. Gelesen werden nur die Texte von Inhalten,
     * die laut Verwendungsindex eine solche Datei nennen, mit derselben Auswertung wie beim Aufbau des Index.
     *
     * Ebenso Texte mit Blockregeln (4.6.1): Zuerst entfallen die Blöcke, die Gäste nicht sehen.
     *
     * @param string       $files   FROM/WHERE der Verwendungen `mu` sichtbarer Inhalte `e`
     * @param list<string> $columns SQL-Ausdrücke der Texte, die der Client sehen darf
     * @return array<string, true>
     */
    private function encodedPaths(string $files, ApiContentSource $source, array $columns): array
    {
        $db = Database::instance();
        $candidates = [];
        $read = "mu.media_path REGEXP '[^A-Za-z0-9/._-]'";
        if (RuleFlags::hasAccessRules()) {
            $read = '(' . implode(' OR ', [$read, ...array_map(static fn (string $column): string => "{$column} LIKE '%cmsAccess%'", $columns)]) . ')';
        }
        foreach ($db->get_results("SELECT DISTINCT mu.content_id, mu.media_path {$files} AND {$read}") ?: [] as $row) {
            $candidates[(int) $row->content_id][] = (string) $row->media_path;
        }
        $normalizer = $candidates !== [] ? MediaPathNormalizer::forSite() : null;
        $select = implode(', ', array_map(static fn (string $column, int $index): string => "{$column} AS t{$index}", $columns, array_keys($columns)));
        $found = [];
        foreach (array_chunk(array_keys($candidates), 100) as $ids) {
            foreach ($db->get_results("SELECT e.id, {$select} FROM {$db->getPrefix()}{$source->table} e WHERE e.id IN (" . implode(', ', $ids) . ')') ?: [] as $row) {
                $texts = array_map(ContentAccess::filterBlocks(...), array_filter(array_slice(array_values((array) $row), 1), is_string(...)));
                $found += array_fill_keys(array_intersect($candidates[(int) $row->id], $normalizer->extract($texts)), true);
            }
        }

        return $found;
    }

    /** @return array{x: int, y: int}|null */
    private static function focus(string $path): ?array
    {
        $value = sscanf((string) (MediaPresentation::entries()[$path]['f'] ?? ''), '%d%% %d%%');

        return is_array($value) && isset($value[0], $value[1]) ? ['x' => (int) $value[0], 'y' => (int) $value[1]] : null;
    }

    /** @return array<string, mixed> */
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
