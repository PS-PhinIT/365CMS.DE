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

/** `queue:status` (4.3.0): Einträge je Status, ältester offener Eintrag, endgültig abgebrochene Einträge. */
final class QueueStatusCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Mail-Warteschlange: Einträge je Status, ältester offener Eintrag';
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $queue = MailQueueService::getInstance();

        return RunResult::ok('', ['enabled' => $queue->isEnabled()] + $queue->getStats() + $queue->getHealth());
    }
}
