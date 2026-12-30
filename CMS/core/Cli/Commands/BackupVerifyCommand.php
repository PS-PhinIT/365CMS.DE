<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Ops\RunResult;
use CMS\Services\BackupService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `backup:verify <name>` (4.3.0): Prüfung wie *Werkzeuge → Backups → Prüfen* (`BackupService::validateBackup()`):
 * Manifest, SHA-256, Entschlüsselbarkeit, Tabellen und eine Probe-Wiederherstellung in eine temporäre Datenbank.
 * Eine sperrende Prüfung ergibt Exit 1 (`backup_invalid`).
 */
final class BackupVerifyCommand extends AbstractCommand
{
    /** Gleiches Muster wie `BackupService::BACKUP_NAME_PATTERN`. */
    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9._-]{2,120}\z/i';

    public function description(): string
    {
        return 'Sicherung prüfen (Prüfsummen, Entschlüsselung, Probe-Wiederherstellung)';
    }

    public function arguments(): array
    {
        return ['name' => ['required' => true, 'description' => 'Name der Sicherung (backup:list)']];
    }

    public function options(): array
    {
        return ['no-restore-test' => ['description' => 'ohne Probe-Wiederherstellung in eine temporäre Datenbank (braucht CREATE DATABASE)']];
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $name = self::backupName($input);
        $output->progress('Prüfe ' . $name . ' …');
        try {
            $report = BackupService::getInstance()->validateBackup($name, !$input->flag('no-restore-test'));
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'Backup wurde nicht gefunden.') {
                return RunResult::failure(RunResult::ERROR, 'backup_not_found', 'Die Sicherung „' . $name . '“ gibt es nicht (backup:list zeigt alle).');
            }
            throw $e;
        }

        return self::evaluate($report);
    }

    /** @throws UsageException */
    public static function backupName(Input $input): string
    {
        $name = (string) $input->argument(0, '');
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new UsageException('invalid_value', 'Ungültiger Name einer Sicherung; erlaubt sind Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich.');
        }

        return $name;
    }

    /** @param array<string, mixed> $report Rückgabe von `validateBackup()` */
    public static function evaluate(array $report): RunResult
    {
        $checks = [];
        $warnings = [];
        $problems = [];
        foreach ((array) ($report['checks'] ?? []) as $check) {
            $status = (string) ($check['status'] ?? 'warning');
            $label = (string) ($check['label'] ?? 'Prüfung');
            $checks[] = ['label' => $label, 'status' => $status, 'current' => (string) ($check['current'] ?? ''), 'detail' => (string) ($check['detail'] ?? '')];
            $line = $label . ': ' . (string) (($check['detail'] ?? '') !== '' ? $check['detail'] : ($check['current'] ?? ''));
            if ($status === 'blocked') {
                $problems[] = $line;
            } elseif ($status === 'warning') {
                $warnings[] = $line;
            }
        }
        $tables = [];
        foreach ((array) ($report['table_probes'] ?? []) as $probe) {
            $tables[(string) ($probe['table'] ?? $probe['label'] ?? count($tables))] = (string) ($probe['status'] ?? 'warning');
        }
        $dryRun = (array) ($report['restore_dry_run'] ?? []);
        $restoredTables = [];
        $deviations = [];
        foreach ((array) ($dryRun['tables'] ?? []) as $table) {
            $tableName = (string) ($table['table'] ?? '');
            $restoredTables[$tableName] = ['status' => (string) ($table['status'] ?? 'warning'), 'live_rows' => $table['live_rows'] ?? null, 'restored_rows' => $table['restored_rows'] ?? null];
            if (($table['status'] ?? '') !== 'ok') {
                $deviations[] = $tableName . ' (aktuell ' . ($table['live_rows'] ?? '?') . ', Sicherung ' . ($table['restored_rows'] ?? 'fehlt') . ')';
            }
        }
        if (!empty($dryRun['requested']) && in_array($dryRun['status'] ?? '', ['warning', 'blocked'], true)) {
            $line = 'Probe-Wiederherstellung: ' . ($deviations !== [] && !empty($dryRun['performed'])
                ? 'Zeilenzahlen weichen vom aktuellen Stand ab: ' . implode(', ', $deviations) . '. Bei älteren Sicherungen ist das erwartbar.'
                : (string) ($dryRun['message'] ?? ''));
            if ($dryRun['status'] === 'blocked') {
                $problems[] = $line;
            } else {
                $warnings[] = $line;
            }
        }
        $summary = (array) ($report['summary'] ?? []);
        $data = [
            'backup' => (array) ($report['backup'] ?? []),
            'summary' => $summary,
            'checks' => $checks,
            'tables' => $tables,
            'restore_test' => [
                'performed' => !empty($dryRun['performed']),
                'status' => (string) ($dryRun['status'] ?? 'skipped'),
                'message' => (string) ($dryRun['message'] ?? ''),
                'tables' => $restoredTables,
            ],
        ];

        if (($summary['status'] ?? '') === 'blocked' || $problems !== []) {
            return new RunResult(RunResult::ERROR, 'backup_invalid', 'Die Sicherung ist nicht verwendbar: ' . implode(' | ', $problems !== [] ? $problems : ['siehe Prüfungen']), $data, $warnings);
        }

        return RunResult::ok($warnings === [] ? 'Sicherung geprüft, ohne Befund.' : 'Sicherung geprüft, mit Hinweisen.', $data, $warnings);
    }
}
