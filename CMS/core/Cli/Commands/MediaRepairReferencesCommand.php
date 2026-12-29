<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Database;
use CMS\Ops\RunResult;
use CMS\Services\Media\MediaReferenceRepairService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `media:repair-references` (4.3.11): Verweise auf fehlende Bilder auf die vorhandene Fassung umstellen (z. B. `bild.png` →
 * `bild.webp` nach der WebP-Konvertierung), Originale aus der Konvertierungs-Sicherung zurückholen und Bilder ohne jede
 * Fassung mit Fundstelle melden. `--dry-run` ändert nichts.
 */
final class MediaRepairReferencesCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Verweise auf fehlende Bilder auf die vorhandene Fassung umstellen';
    }

    public function options(): array
    {
        return [
            'dry-run' => ['description' => 'nur zeigen, was geändert würde'],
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
            'rewritten' => is_array($data['rewritten'] ?? null) ? count($data['rewritten']) : 0,
            'restored' => is_array($data['restored'] ?? null) ? count($data['restored']) : 0,
            'missing' => is_array($data['missing'] ?? null) ? count($data['missing']) : 0,
            'dry_run' => !empty($data['dry_run']),
        ];
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $report = (new MediaReferenceRepairService(Database::instance()))->run($input->flag('dry-run'));
        foreach ($report['missing'] as $entry) {
            $output->line('fehlt: uploads/' . $entry['path'] . ' (' . implode('; ', $entry['used_in']) . ')');
        }

        return RunResult::ok(MediaReferenceRepairService::summary($report), $report);
    }
}
