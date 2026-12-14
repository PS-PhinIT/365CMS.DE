<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Ops\RunResult;
use CMS\Services\Backup\OffsiteBackupService;
use CMS\Services\BackupService;

if (!defined('ABSPATH')) {
    exit;
}

/** `backup:list` (4.3.0): lokale Sicherungen, neueste zuerst, mit Offsite-Stand; ohne Pfade. */
final class BackupListCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Sicherungen auflisten (Name, Art, Größe, Alter, Offsite)';
    }

    public function options(): array
    {
        return ['limit' => ['value' => true, 'description' => 'höchstens so viele Einträge, 1 bis 100; Standard 25']];
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $limit = $input->option('limit', '25');
        if (preg_match('/^[0-9]{1,3}\z/', $limit) !== 1 || (int) $limit < 1 || (int) $limit > 100) {
            throw new UsageException('invalid_value', '--limit erwartet eine Zahl von 1 bis 100.');
        }

        try {
            $map = OffsiteBackupService::getInstance()->statusMap();
        } catch (\Throwable) {
            $map = [];
        }
        $now = time();
        $backups = [];
        $warnings = [];
        foreach (BackupService::getInstance()->listBackups((int) $limit) as $record) {
            $name = (string) ($record['name'] ?? '');
            $timestamp = (int) ($record['timestamp'] ?? 0);
            $status = (string) ($record['status'] ?? 'ok');
            $backups[] = [
                'name' => $name,
                'type' => (string) ($record['type'] ?? 'database'),
                'status' => $status,
                'created_at' => $timestamp > 0 ? date(DATE_ATOM, $timestamp) : '',
                'age_hours' => $timestamp > 0 ? round(max(0, $now - $timestamp) / 3600, 1) : null,
                'size_bytes' => (int) ($record['size'] ?? 0),
                'encrypted' => isset($record['encryption']),
                'cms_version' => (string) ($record['cms_version'] ?? ''),
                'offsite' => BackupCreateCommand::offsiteStatus($name, $map),
            ];
            if ($status === 'incomplete') {
                $warnings[] = 'Unvollständige Sicherung ' . $name . ': ' . (string) ($record['error'] ?? '');
            }
        }

        $message = $backups === [] ? 'Keine Sicherungen vorhanden.' : count($backups) . ' Sicherung(en), neueste: ' . $backups[0]['name'] . '.';

        return RunResult::ok($message, ['count' => count($backups), 'backups' => $backups], $warnings);
    }
}
