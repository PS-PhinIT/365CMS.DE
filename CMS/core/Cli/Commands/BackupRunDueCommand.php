<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\Backup\BackupScheduleService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `backup:run-due` (4.4.0): fällige Sicherungen des Zeitplans erstellen, prüfen und aufräumen wie der stündliche Cron, aber
 * ohne dessen Zeitlimit. Ist nichts fällig, endet der Befehl ohne Wirkung mit Exit 0.
 */
final class BackupRunDueCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Fällige Sicherungen des Zeitplans ausführen';
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $output->progress('Zeitplan prüfen …');
        $run = BackupScheduleService::getInstance()->runDue('cli');
        $data = ['results' => $run['results']];
        if (!$run['success']) {
            return RunResult::failure($run['busy'] ? RunResult::BUSY : RunResult::ERROR, $run['error_code'], $run['error'], $data);
        }

        $created = count(array_filter($run['results'], static fn (array $row): bool => $row['type'] !== 'verify'));

        return RunResult::ok($run['results'] === [] ? 'Keine Sicherung fällig.' : $created . ' Sicherung(en) erstellt und geprüft.', $data);
    }
}
