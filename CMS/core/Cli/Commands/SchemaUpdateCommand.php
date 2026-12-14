<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Database;
use CMS\DatabaseUpdateRunner;
use CMS\Ops\RunResult;
use CMS\Services\BackupService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `schema:update` (4.3.0): Datenbank-Update unter der Sperre `schema` (`DatabaseUpdateRunner::run()`), Vorprüfung
 * `schema`. `--backup` legt vorher eine Datenbanksicherung an; scheitert sie, bleibt das Schema unverändert.
 */
final class SchemaUpdateCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Datenbank-Update ausführen (idempotent, unter Sperre)';
    }

    public function options(): array
    {
        return ['backup' => ['description' => 'vorher eine Datenbanksicherung anlegen']];
    }

    public function writes(): bool
    {
        return true;
    }

    public function preflightProfile(): ?string
    {
        return 'schema';
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $backup = null;
        if ($input->flag('backup')) {
            $output->progress('Datenbanksicherung …');
            $created = BackupService::getInstance()->createStandaloneDatabaseBackup();
            if (empty($created['success'])) {
                $failed = RunResult::fromLegacy($created);

                return $failed->status === RunResult::BUSY
                    ? $failed
                    : RunResult::failure(RunResult::ERROR, 'backup_failed', 'Die Sicherung vor dem Datenbank-Update ist fehlgeschlagen; das Schema wurde nicht geändert. ' . $failed->message);
            }
            $backup = (string) ($created['name'] ?? '');
        }

        $output->progress('Datenbank-Update …');
        $result = self::toRunResult((new DatabaseUpdateRunner(Database::instance()))->run());
        if ($backup === null) {
            return $result;
        }

        return new RunResult($result->status, $result->code, $result->message, ['backup' => $backup] + $result->data, $result->warnings);
    }

    /**
     * Rückgabe von `DatabaseUpdateRunner::run()` als Laufergebnis: belegte Sperre `busy` (75), Downgrade `blocked` (3).
     *
     * @param array<string, mixed> $result
     */
    public static function toRunResult(array $result): RunResult
    {
        $data = ['before' => $result['before'] ?? [], 'after' => $result['after'] ?? []];
        if (!empty($result['success'])) {
            return RunResult::ok((string) ($result['message'] ?? 'Datenbank-Update abgeschlossen.'), $data);
        }
        if (!isset($result['error_code']) && !empty($result['before']['downgrade_detected'])) {
            return RunResult::failure(RunResult::BLOCKED, 'schema_downgrade', (string) ($result['message'] ?? 'Downgrade gesperrt.'), $data);
        }
        $failed = RunResult::fromLegacy($result + ['error_code' => 'schema_update_failed']);

        return RunResult::failure($failed->status, $failed->code, $failed->message, $data);
    }
}
