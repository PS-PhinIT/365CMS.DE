<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\Preflight;
use CMS\Ops\RunResult;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `check`: allgemeine Vorprüfung (PHP, Datenbank, Erweiterungen, Schreibrechte, Schema, Update-Sperre) (4.3.0).
 * Audit 4.3 OPS-07 (4.3.2): zusätzlich Sperrverzeichnis (Rechte, Gruppe, überfällige Sperren), dessen Dateisystem
 * (NFS/SMB) und die Besitzer von cache/, uploads/ und Sicherungsverzeichnis; Befunde als Hinweise. Seit 4.3.3
 * blockiert ein für alle beschreibbares Sperrverzeichnis (`lock_dir_insecure`, Audit 4.3 OPS-01); überfällige
 * Sperren meldet zusätzlich der Alarm `ops.lock_overdue:<name>` (Audit 4.3 OPS-07).
 */
final class CheckCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Vorprüfung: PHP, Datenbank, Erweiterungen, Schreibrechte, Sperrverzeichnis, Besitzer, Schema, Update-Sperre';
    }

    public function options(): array
    {
        return self::EXIT_ON;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $report = Preflight::run('general');
        $checks = [];
        foreach ($report->toArray()['checks'] as $row) {
            $checks[(string) $row['key']] = $row['status'] . ($row['current'] !== '' ? ' (' . $row['current'] . ')' : '');
        }
        $warnings = array_map(static fn (array $row): string => $row['label'] . ': ' . $row['instruction'], $report->warnings());
        $result = $report->blocked()
            ? new RunResult(RunResult::BLOCKED, $report->codes()[0] ?? 'preflight_blocked', implode(' | ', $report->blockingMessages()), ['checks' => $checks], $warnings)
            : RunResult::ok('Vorprüfung ohne Befund.', ['checks' => $checks], $warnings);

        return self::trafficLight($result, $input, count($warnings), $report->blocked() ? 1 : 0);
    }
}
