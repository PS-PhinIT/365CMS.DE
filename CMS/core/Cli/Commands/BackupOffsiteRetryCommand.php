<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\JobLock;
use CMS\Ops\RunResult;
use CMS\Services\Backup\OffsiteBackupService;

if (!defined('ABSPATH')) {
    exit;
}

/** `backup:offsite-retry` (4.3.0): ausstehende und fehlgeschlagene Offsite-Kopien nachholen wie der tägliche Cron. */
final class BackupOffsiteRetryCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Ausstehende Offsite-Kopien nachholen';
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $offsite = OffsiteBackupService::getInstance();
        if (empty($offsite->settings()['enabled'])) {
            return RunResult::ok('Offsite-Kopien sind ausgeschaltet; nichts zu tun.', ['enabled' => false, 'retried' => 0, 'uploaded' => 0]);
        }

        $result = $offsite->retryPending();
        $data = ['enabled' => true, 'retried' => (int) ($result['retried'] ?? 0), 'uploaded' => (int) ($result['uploaded'] ?? 0)];
        $skipped = (string) ($result['skipped'] ?? '');
        if ($skipped === 'lock_active') {
            return RunResult::failure(RunResult::BUSY, 'lock_active', JobLock::busyMessage('backup', 'Eine Sicherung oder Wiederherstellung'), $data);
        }
        if ($skipped !== '') {
            return RunResult::failure(RunResult::ERROR, $skipped, trim('Die Sperrdatei für Sicherungen konnte nicht angelegt werden. ' . (string) ($result['advice'] ?? '')), $data);
        }
        if ($data['uploaded'] < $data['retried']) {
            return RunResult::failure(RunResult::ERROR, 'offsite_failed', ($data['retried'] - $data['uploaded']) . ' von ' . $data['retried'] . ' Offsite-Kopien sind fehlgeschlagen (Einstellungen → Backup-Einstellungen → Offsite).', $data);
        }

        return RunResult::ok($data['retried'] === 0 ? 'Keine Offsite-Kopie ausstehend.' : $data['uploaded'] . ' Offsite-Kopie(n) hochgeladen.', $data);
    }
}
