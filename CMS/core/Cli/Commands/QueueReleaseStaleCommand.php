<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\MailQueueService;

if (!defined('ABSPATH')) {
    exit;
}

/** `queue:release-stale` (4.3.0): hängende Einträge freigeben; ohne verbleibende Versuche endgültig fehlgeschlagen. */
final class QueueReleaseStaleCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Hängende Einträge der Mail-Warteschlange freigeben';
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $released = MailQueueService::getInstance()->releaseStaleProcessingJobs();

        return RunResult::ok($released . ' Eintrag/Einträge freigegeben.', ['released' => $released]);
    }
}
