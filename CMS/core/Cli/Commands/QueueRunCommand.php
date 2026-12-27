<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use CMS\Ops\RunResult;
use CMS\Services\MailQueueService;

if (!defined('ABSPATH')) {
    exit;
}

/** `queue:run` (4.3.0): fällige Mails versenden, unter der Sperre `mail-queue` wie Cron und Admin-Knopf. */
final class QueueRunCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Fällige Mails der Warteschlange versenden';
    }

    public function options(): array
    {
        return ['limit' => ['value' => true, 'description' => 'höchstens so viele Mails, 1 bis 100']];
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $limit = CronRunCommand::limit($input);
        try {
            $lock = JobLock::acquire('mail-queue', 900, 'cli');
        } catch (JobLockException $e) {
            // Audit 4.3 OPS-01 (4.3.3): nicht anlegbar (etwa für alle beschreibbares Sperrverzeichnis) ist Exit 1, keine Ausnahme.
            return RunResult::failure(RunResult::ERROR, JobLockException::CODE, 'Die Sperrdatei für den Mail-Versand konnte nicht angelegt werden. ' . $e->advice());
        }
        if ($lock === null) {
            return RunResult::failure(RunResult::BUSY, 'lock_active', JobLock::busyMessage('mail-queue', 'Der Mail-Versand'));
        }
        try {
            return RunResult::fromLegacy(MailQueueService::getInstance()->processDueJobs($limit, 'cli', false));
        } finally {
            $lock->release();
        }
    }
}
