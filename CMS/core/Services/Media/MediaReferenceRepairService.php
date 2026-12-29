<?php
/**
 * Verweise auf fehlende Bilder reparieren (4.3.11).
 *
 * Die WebP-Konvertierung mit Ersetzen der Originale stellte bis 4.3.6 nur `content`, `excerpt` und das Beitragsbild um.
 * Englische Fassungen (`content_en`) und Revisionen zeigten danach weiter auf das gelöschte `bild.png`. Der Lauf liest alle
 * Inhaltstabellen aus `MediaReferenceRewriter::TARGETS` und prüft jeden Bildverweis dieser Installation:
 *
 * - Liefert `MediaDeliveryService::findStandIn()` eine andere Fassung (WebP, Originalformat, Bild ohne `-1024x467`), wird
 *   der Verweis darauf umgestellt.
 * - Fehlt jede Fassung, liegt das Original aber in `cache/performance-webp-backups/`, wird es zurückkopiert.
 * - Alles Übrige steht mit Fundstelle in `missing`: Diese Dateien müssen neu hochgeladen werden.
 *
 * Der Lauf ist wiederholbar; reparierte Verweise fallen beim nächsten Mal heraus.
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

use CMS\AuditLogger;
use CMS\CacheManager;
use CMS\Database;
use CMS\Logger;
use CMS\Services\MediaDeliveryService;
use CMS\Services\MediaService;

if (!defined('ABSPATH')) {
    exit;
}

final class MediaReferenceRepairService
{
    /** Zeitgrenze im Admin; der Rest folgt beim nächsten Aufruf. */
    public const WEB_SECONDS = 20.0;

    private const IMAGE = '/\.(?:jpe?g|png|gif|webp|avif)$/i';
    private const PAGE_SIZE = 100;

    private string $uploadPath;
    private string $backupPath;
    private MediaReferenceRewriter $rewriter;
    private MediaPathNormalizer $normalizer;

    public function __construct(private readonly Database $db, ?string $backupPath = null)
    {
        $this->uploadPath = rtrim(defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : ABSPATH . 'uploads/', '/\\') . '/';
        $this->backupPath = $backupPath ?? ABSPATH . 'cache/performance-webp-backups/';
        $this->rewriter = new MediaReferenceRewriter($db);
        // Ohne Rückführung auf das Original: Gesucht ist genau der Pfad, der im Inhalt steht.
        $this->normalizer = MediaPathNormalizer::forSite();
    }

    /**
     * @param float $seconds Zeitgrenze für Änderungen, 0 = keine
     * @return array{checked:int, rewritten:list<array{path:string, to:string, references:int}>, restored:list<string>, missing:list<array{path:string, used_in:list<string>}>, unresolved:list<string>, remaining:int, dry_run:bool}
     */
    public function run(bool $dryRun = false, float $seconds = 0.0): array
    {
        $started = microtime(true);
        $broken = $this->findBroken($checked);
        $report = ['checked' => $checked, 'rewritten' => [], 'restored' => [], 'missing' => [], 'unresolved' => [], 'remaining' => 0, 'dry_run' => $dryRun];
        $delivery = MediaDeliveryService::getInstance();
        $changed = [];

        foreach ($broken as $path => $rows) {
            $path = (string) $path;
            if (!$dryRun && $seconds > 0 && microtime(true) - $started >= $seconds) {
                $report['remaining']++;
                continue;
            }
            $target = $delivery->findStandIn($path);
            if ($target === null) {
                $backup = $this->findBackup($path);
                if ($backup !== null) {
                    [$file, $target] = $backup;
                    if (!$dryRun && !$this->restore($file, $target)) {
                        $report['unresolved'][] = $path;
                        continue;
                    }
                    $report['restored'][] = $target;
                }
            }
            if ($target === null) {
                $places = $this->places($rows);
                // Nur in alten Fassungen verwendet: auf der Website fehlt nichts.
                if ($places !== []) {
                    $report['missing'][] = ['path' => $path, 'used_in' => $places];
                }
                continue;
            }
            if ($target === $path) {
                continue;
            }
            if ($dryRun) {
                $report['rewritten'][] = ['path' => $path, 'to' => $target, 'references' => count($rows)];
                continue;
            }
            $result = $this->rewriter->rewrite($path, $target, $rows);
            if ($result['updated'] > 0) {
                $report['rewritten'][] = ['path' => $path, 'to' => $target, 'references' => $result['updated']];
                foreach ($result['changed'] as $entry) {
                    $changed[$entry[0] . ':' . $entry[1]] = $entry;
                }
            }
            if ($result['updated'] === 0 || $result['leftover'] !== '') {
                $report['unresolved'][] = $path;
            }
        }

        if (!$dryRun && ($report['rewritten'] !== [] || $report['restored'] !== [])) {
            $this->finish(array_values($changed), $report);
        }

        return $report;
    }

    /** @param array<string, mixed> $report */
    public static function summary(array $report): string
    {
        $references = array_sum(array_column($report['rewritten'], 'references'));
        if ($report['rewritten'] === [] && $report['restored'] === [] && $report['missing'] === [] && $report['unresolved'] === [] && $report['remaining'] === 0) {
            return sprintf('%d Bildverweis(e) geprüft, alle Dateien sind vorhanden.', $report['checked']);
        }
        $parts = $report['dry_run']
            ? [sprintf('Prüfung: %d Verweis(e) auf %d Bild(er) lassen sich umstellen, %d Original(e) aus der Sicherung zurückholen', $references, count($report['rewritten']), count($report['restored']))]
            : [sprintf('%d Verweis(e) auf %d Bild(er) umgestellt, %d Original(e) aus der Sicherung zurückgeholt', $references, count($report['rewritten']), count($report['restored']))];
        $parts[] = sprintf('%d Bild(er) fehlen ganz', count($report['missing']));
        if ($report['unresolved'] !== []) {
            $parts[] = sprintf('%d nicht umstellbar', count($report['unresolved']));
        }
        if ($report['remaining'] > 0) {
            $parts[] = sprintf('%d noch offen, bitte erneut starten', $report['remaining']);
        }

        return implode(', ', $parts) . ($report['dry_run'] ? '; nichts geändert.' : '.');
    }

    /**
     * @param-out int $checked Zahl der verschiedenen Bildpfade
     * @return array<string, list<array{0:string, 1:int}>> fehlender Pfad → Zeilen
     */
    private function findBroken(?int &$checked): array
    {
        clearstatcache();
        $prefix = $this->db->getPrefix();
        $exists = [];
        $broken = [];
        foreach (MediaReferenceRewriter::TARGETS as $table => $target) {
            if (!$this->db->tableExists($prefix . $table)) {
                continue;
            }
            $columns = array_values(array_filter($target['columns'], fn (string $column): bool => $this->db->columnExists($prefix . $table, $column)));
            if ($columns === []) {
                continue;
            }
            $where = implode(' OR ', array_map(static fn (string $column): string => "{$column} LIKE '%uploads%' OR {$column} LIKE '%media-file%'", $columns));
            $last = 0;
            do {
                $rows = $this->db->get_results('SELECT id, ' . implode(', ', $columns) . " FROM {$prefix}{$table} WHERE id > ? AND ({$where}) ORDER BY id LIMIT " . self::PAGE_SIZE, [$last]);
                foreach ($rows as $row) {
                    $last = (int) $row->id;
                    foreach ($columns as $column) {
                        foreach ($this->imagePaths((string) ($row->{$column} ?? '')) as $path) {
                            $exists[$path] ??= is_file($this->uploadPath . $path);
                            if (!$exists[$path]) {
                                $broken[$path][$table . ':' . $last] = [$table, $last];
                            }
                        }
                    }
                }
            } while (count($rows) === self::PAGE_SIZE);
        }
        $checked = count($exists);
        ksort($broken, SORT_NATURAL);

        return array_map('array_values', $broken);
    }

    /** @return list<string> */
    private function imagePaths(string $value): array
    {
        if ($value === '') {
            return [];
        }
        $paths = [];
        $collect = function (mixed $item) use (&$collect, &$paths): void {
            if (is_array($item)) {
                array_map($collect, $item);

                return;
            }
            if (!is_string($item) || (!str_contains($item, 'uploads') && !str_contains($item, 'media-file'))) {
                return;
            }
            foreach ($this->normalizer->candidates($item) as $candidate) {
                $path = $this->normalizer->toRelative($candidate);
                if ($path !== '' && preg_match(self::IMAGE, $path) === 1) {
                    $paths[$path] = true;
                }
            }
        };
        $decoded = in_array($value[0], ['{', '['], true) ? json_decode($value, true) : null;
        $collect(is_array($decoded) ? $decoded : $value);

        return array_map('strval', array_keys($paths));
    }

    /** @return array{0:string, 1:string}|null Sicherungsdatei und Zielpfad relativ zu uploads/ */
    private function findBackup(string $path): ?array
    {
        $runs = glob($this->backupPath . '*', GLOB_ONLYDIR) ?: [];
        rsort($runs, SORT_STRING);
        $stem = substr($path, 0, -strlen((string) pathinfo($path, PATHINFO_EXTENSION)));
        foreach ($runs as $run) {
            foreach (array_unique([$path, $stem . 'jpg', $stem . 'jpeg', $stem . 'png', $stem . 'gif']) as $candidate) {
                $file = $run . '/uploads/' . $candidate;
                if (is_file($file) && !is_link($file) && (int) filesize($file) > 0) {
                    return [$file, $candidate];
                }
            }
        }

        return null;
    }

    private function restore(string $file, string $relative): bool
    {
        $target = $this->uploadPath . $relative;
        if (is_file($target)) {
            return true;
        }
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
            return false;
        }
        if (!@copy($file, $target) || (int) filesize($target) !== (int) filesize($file)) {
            @unlink($target);

            return false;
        }
        MediaService::getInstance()->applyImageFileModes($relative);

        return true;
    }

    /**
     * @param list<array{0:string, 1:int}> $rows
     * @return list<string> z. B. „posts #12: Titel“; Revisionen zählen nicht
     */
    private function places(array $rows): array
    {
        $places = [];
        $prefix = $this->db->getPrefix();
        foreach ($rows as [$table, $id]) {
            if (str_ends_with($table, '_revisions')) {
                continue;
            }
            $title = $this->db->columnExists($prefix . $table, 'title')
                ? trim((string) $this->db->get_var("SELECT title FROM {$prefix}{$table} WHERE id = ? LIMIT 1", [$id]))
                : '';
            $places[] = $table . ' #' . $id . ($title !== '' ? ': ' . $title : '');
        }

        return $places;
    }

    /**
     * @param list<array{0:string, 1:int}> $changed
     * @param array<string, mixed> $report
     */
    private function finish(array $changed, array $report): void
    {
        try {
            $index = MediaUsageIndex::getInstance();
            if ($index->isBuilt()) {
                foreach ($changed as [$type, $id]) {
                    $index->reindexContent($type, $id);
                }
            }
            CacheManager::instance()->clear();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('media')->warning('Verwendungsindex oder Cache nach der Reparatur der Bildverweise nicht aktualisiert.', ['exception' => $e->getMessage()]);
        }
        AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'performance.media.repair_references', 'Bildverweise repariert', 'media', null, [
            'images' => count($report['rewritten']),
            'references' => array_sum(array_column($report['rewritten'], 'references')),
            'restored' => count($report['restored']),
            'missing' => count($report['missing']),
        ], 'info');
    }
}
