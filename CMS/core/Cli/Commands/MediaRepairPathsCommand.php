<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\Media\UploadPathRepairService;
use CMS\Services\MediaService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `media:repair-paths` (Audit 4.3.6 FILES-01): Editor.js-Bilder, die bis 4.3.5 bei eingeschalteten Datumsordnern unter
 * `<ziel>/JJJJ/MM/TT/` landeten, während Inhalte auf `<ziel>/<name>` verweisen, an den verwiesenen Pfad verschieben und
 * nachbearbeiten (Metadaten, WebP/AVIF). Grundlage ist der Medien-Verwendungsindex; `--dry-run` zeigt nur die Treffer.
 * Eine Datei im Datumsordner, die selbst verwendet wird, bleibt liegen (`referenced`).
 */
final class MediaRepairPathsCommand extends AbstractCommand
{
    /** @var \Closure(): UploadPathRepairService|null */
    private ?\Closure $factory;

    /** @param \Closure(): UploadPathRepairService|null $factory nur für Tests */
    public function __construct(?\Closure $factory = null)
    {
        $this->factory = $factory;
    }

    public function description(): string
    {
        return 'Editor.js-Bilder in Datumsordnern an die in Inhalten verwiesenen Pfade verschieben';
    }

    public function options(): array
    {
        return [
            'dry-run' => ['description' => 'nur zeigen, was verschoben würde'],
        ];
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditMetadata(RunResult $result): array
    {
        $data = $result->data;

        return [
            'repaired' => is_array($data['repaired'] ?? null) ? count($data['repaired']) : 0,
            'ambiguous' => is_array($data['ambiguous'] ?? null) ? count($data['ambiguous']) : 0,
            'referenced' => is_array($data['referenced'] ?? null) ? count($data['referenced']) : 0,
            'dry_run' => !empty($data['dry_run']),
        ];
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $dryRun = $input->flag('dry-run');
        $service = $this->factory !== null ? ($this->factory)() : new UploadPathRepairService(MediaService::getInstance());
        $report = $service->run($dryRun);

        $repaired = count($report['repaired']);
        $ambiguous = count($report['ambiguous']);
        $referenced = count($report['referenced']);
        $failed = count($report['failed']);
        $summary = $dryRun
            ? sprintf('Trockenlauf: %d Datei(en) würden verschoben, %d mehrdeutig, %d im Datumsordner selbst verwendet, %d ohne Datei; nichts geändert.', $repaired, $ambiguous, $referenced, $report['not_found'])
            : sprintf('%d Datei(en) verschoben, %d mehrdeutig, %d im Datumsordner selbst verwendet (nicht verschoben), %d ohne Datei, %d fehlgeschlagen.', $repaired, $ambiguous, $referenced, $report['not_found'], $failed);
        if ($report['checked'] === 0) {
            $summary = 'Keine fehlenden Editor.js-Pfade im Verwendungsindex.';
        }

        $result = $failed > 0
            ? RunResult::failure(RunResult::ERROR, 'repair_failed', $summary, $report)
            : RunResult::ok($summary, $report);

        return $result;
    }
}
