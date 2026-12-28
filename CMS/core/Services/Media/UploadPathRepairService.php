<?php
/**
 * Reparatur der Editor.js-Uploads mit Datumsordnern (Audit 4.3.6 FILES-01).
 *
 * Bis 4.3.5 lieferte der Editor.js-Upload bei eingeschalteter Medien-Einstellung „Datumsordner“ (`organize_month_year`)
 * die URL `<ziel>/<name>`, legte die Datei aber unter `<ziel>/JJJJ/MM/TT/<name>` ab. In Beiträgen, Seiten und Profilen
 * steht seitdem eine URL, die 404 liefert. Grundlage der Reparatur ist der Medien-Verwendungsindex (`media_usage`): Für
 * jeden verwiesenen Pfad unter den Editor.js-Zielordnern, den es nicht gibt, sucht `MediaService::repairMisplacedDatedUpload()`
 * genau eine Datei gleichen Namens in einem Datumsordner darunter und verschiebt sie an den verwiesenen Pfad. Inhalte
 * werden nicht geändert. Ist die Datei im Datumsordner (oder eine ihrer Fassungen) selbst im Index verwiesen, bleibt sie
 * liegen und wird unter `referenced` gemeldet. Aufruf über `php cli.php media:repair-paths [--dry-run]`.
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

use CMS\Database;
use CMS\Services\MediaService;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadPathRepairService
{
    /** Zielordner der Editor.js-Uploads (EditorJsUploadService::resolveRequestedTargetPath(), Mitgliederordner, Logo). */
    public const ROOTS = ['editorjs', 'articles', 'pages', 'hub-sites', 'events', 'theme-logos'];

    /** @var \Closure(): iterable<string> */
    private \Closure $referencedPaths;

    /**
     * @param \Closure(): iterable<string>|null $referencedPaths verwiesene Pfade relativ zu uploads/ (Standard: media_usage)
     */
    public function __construct(private readonly MediaService $media, ?\Closure $referencedPaths = null)
    {
        $this->referencedPaths = $referencedPaths ?? static function (): iterable {
            $db = Database::instance();
            $table = $db->getPrefix() . 'media_usage';
            if (!$db->tableExists($table)) {
                return [];
            }
            $rows = $db->get_col("SELECT DISTINCT media_path FROM {$table} ORDER BY media_path");

            return is_array($rows) ? array_map('strval', $rows) : [];
        };
    }

    /**
     * @return array{checked:int, repaired:list<array{path:string,from:string}>, ambiguous:list<array{path:string,candidates:list<string>}>, referenced:list<array{path:string,from:string,referenced:list<string>}>, failed:list<array{path:string,from:string,message:string}>, not_found:int, dry_run:bool}
     */
    public function run(bool $dryRun = false): array
    {
        $report = ['checked' => 0, 'repaired' => [], 'ambiguous' => [], 'referenced' => [], 'failed' => [], 'not_found' => 0, 'dry_run' => $dryRun];
        // Erst alle verwiesenen Pfade einlesen: Ein Kandidat im Datumsordner, der selbst verwendet wird, darf nicht
        // verschoben werden (sonst 404 an der anderen Stelle).
        $referenced = [];
        foreach (($this->referencedPaths)() as $path) {
            $path = trim(str_replace('\\', '/', (string) $path), '/');
            if ($path !== '') {
                $referenced[$path] = true;
            }
        }
        foreach (array_keys($referenced) as $path) {
            $path = (string) $path;
            if (!self::isCandidate($path)) {
                continue;
            }
            $result = $this->media->repairMisplacedDatedUpload($path, $referenced, $dryRun);
            if ($result['status'] === 'exists') {
                continue;
            }
            $report['checked']++;
            match ($result['status']) {
                'repaired', 'would_repair' => $report['repaired'][] = ['path' => $result['path'], 'from' => (string) ($result['from'] ?? '')],
                'ambiguous' => $report['ambiguous'][] = ['path' => $result['path'], 'candidates' => $result['candidates'] ?? []],
                'referenced' => $report['referenced'][] = ['path' => $result['path'], 'from' => (string) ($result['from'] ?? ''), 'referenced' => $result['referenced'] ?? []],
                'failed' => $report['failed'][] = ['path' => $result['path'], 'from' => (string) ($result['from'] ?? ''), 'message' => (string) ($result['message'] ?? '')],
                default => $report['not_found']++,
            };
        }

        return $report;
    }

    /** Pfad unter einem Editor.js-Zielordner, der selbst nicht in einem Datumsordner liegt. */
    public static function isCandidate(string $path): bool
    {
        $root = strstr($path, '/', true);
        if ($root === false || !in_array($root, self::ROOTS, true) || str_contains($path, '..')) {
            return false;
        }

        return preg_match('#/\d{4}/\d{2}/\d{2}/[^/]+$#', $path) !== 1;
    }
}
