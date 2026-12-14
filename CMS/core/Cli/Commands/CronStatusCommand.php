<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\JobLock;
use CMS\Ops\RunResult;
use CMS\Services\CronExpressionAdapter;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

/** `cron:status` (4.3.0): Zeitplan, letzte Läufe, nächste Fälligkeit und laufende Sperren. */
final class CronStatusCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Cron: Zeitplan, letzte Läufe, nächste Fälligkeit';
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $settings = SettingsService::getInstance();
        $expression = trim($settings->getString('cron', 'hourly_expression', '0 * * * *')) ?: '0 * * * *';
        $hourly = strtotime($settings->getString('cron', 'hourly_last_run', '')) ?: 0;
        $adapter = CronExpressionAdapter::getInstance();
        $next = $hourly > 0 && $adapter->isValid($expression) ? $adapter->getNextRunTimestamp($expression, $hourly) : null;
        $next ??= $hourly > 0 ? $hourly + 3600 : null;
        $lastRunAt = (int) $settings->getString('cron', 'last_run_at', '0');

        $data = [
            'hourly_expression' => $expression,
            'hourly_last_run' => $hourly > 0 ? date('Y-m-d H:i:s', $hourly) : '',
            'hourly_next_due' => $next !== null ? date('Y-m-d H:i:s', $next) : 'jetzt',
            'last_run_at' => $lastRunAt > 0 ? date('Y-m-d H:i:s', $lastRunAt) : '',
            'last_run_status' => $settings->getString('cron', 'last_run_status', ''),
            'last_run_task' => $settings->getString('cron', 'last_run_task', ''),
            'running' => array_values(array_filter(['cron', 'mail-queue'], static fn (string $name): bool => JobLock::isHeld($name))),
        ];
        $error = $settings->getString('cron', 'last_error', '');
        if ($data['last_run_status'] === 'failed' && $error !== '') {
            $data['last_error'] = $error;
        }

        return RunResult::ok('', $data);
    }
}
