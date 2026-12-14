<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\UpdateService;

if (!defined('ABSPATH')) {
    exit;
}

/** `update:check` (4.3.0): verfügbares Core-Update wie *System → Updates*; installiert wird über die Konsole nicht (D43-08). */
final class UpdateCheckCommand extends AbstractCommand
{
    /** Felder des Update-Eintrags, die die Konsole zeigt (ohne Changelog-Text und Download-Adressen). */
    private const FIELDS = ['current_version', 'latest_version', 'update_available', 'critical', 'release_date', 'install_supported', 'requires_php', 'requires_cms'];

    public function description(): string
    {
        return 'Nach einem Core-Update suchen (nur anzeigen)';
    }

    public function options(): array
    {
        return ['refresh' => ['description' => 'Zwischenspeicher übergehen und die Update-Quelle neu abfragen']];
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $update = UpdateService::getInstance()->checkCoreUpdates($input->flag('refresh') ? true : null);
        $data = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $update)) {
                $data[$field] = is_scalar($update[$field]) ? $update[$field] : null;
            }
        }
        $data['update_available'] = !empty($update['update_available']);
        $data['critical'] = !empty($update['critical']);
        if (!empty($update['manual_reason']) && $data['update_available']) {
            $data['manual_reason'] = (string) $update['manual_reason'];
        }

        if (!$data['update_available']) {
            return RunResult::ok('Kein Core-Update verfügbar (installiert ' . ($data['current_version'] ?? '?') . ').', $data);
        }
        $warnings = $data['critical'] ? ['Kritisches Update: zeitnah installieren (System → Updates).'] : [];

        return RunResult::ok('Core-Update verfügbar: ' . ($data['current_version'] ?? '?') . ' → ' . ($data['latest_version'] ?? '?') . '.', $data, $warnings);
    }
}
