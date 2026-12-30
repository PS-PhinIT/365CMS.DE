<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\Security\FileIntegrityService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `files:verify` (4.4.3, V50-54): Dateiprüfung wie im Sicherheits-Audit. Abweichungen sind Fehler (Exit 1); ohne Liste
 * (Git-Checkout) ist nichts zu prüfen (Exit 0 mit Warnung).
 */
final class FilesVerifyCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Dateien des CMS gegen die Prüfsummen des Release prüfen';
    }

    public function options(): array
    {
        return ['online' => ['description' => 'zusätzlich die Prüfsummenliste mit dem auf 365cms.de veröffentlichten Wert vergleichen']];
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditCategory(): string
    {
        return 'security';
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $service = FileIntegrityService::getInstance();
        $result = $service->run($input->flag('online'));
        $data = ['state' => $result['state'], 'version' => $result['version'], 'files' => $result['files'], 'counts' => $result['counts'], 'items' => $result['items'], 'separate' => $result['separate']];
        $warnings = [];
        if ($result['state'] === FileIntegrityService::STATE_LIST) {
            $data['list'] = 'mismatch';

            return RunResult::failure(RunResult::ERROR, 'list_mismatch', 'Die Prüfsummenliste weicht vom veröffentlichten Release ab; das Ergebnis der Prüfung ist nicht verlässlich.', $data);
        }
        if ($input->flag('online')) {
            $data['list'] = $result['list'] ?? 'no_list';
            if ($data['list'] === 'unavailable') {
                $warnings[] = 'Der veröffentlichte Wert der Prüfsummenliste war nicht abrufbar.';
            }
        }
        if ($result['state'] === FileIntegrityService::STATE_NO_LIST) {
            return RunResult::ok('Keine Prüfsummenliste vorhanden (Installation aus dem Git oder vor 4.4.3).', $data, $warnings);
        }
        if ($result['state'] === FileIntegrityService::STATE_VERSION) {
            return RunResult::failure(RunResult::ERROR, 'list_version', 'Die Prüfsummenliste gehört zu Version ' . $result['version'] . ', nicht zum installierten Code.', $data);
        }
        foreach (['changed' => 'geändert', 'missing' => 'fehlt', 'unexpected' => 'fremd', 'uploads' => 'im Upload-Ordner'] as $kind => $label) {
            foreach ($result['items'][$kind] as $path) {
                $output->line($label . '  ' . $path);
            }
        }

        return $result['state'] === FileIntegrityService::STATE_OK
            ? RunResult::ok($result['files'] . ' Dateien geprüft, keine Abweichung.', $data, $warnings)
            : RunResult::failure(RunResult::ERROR, 'files_changed', array_sum($result['counts']) . ' Abweichung(en) bei ' . $result['files'] . ' geprüften Dateien.', $data);
    }
}
