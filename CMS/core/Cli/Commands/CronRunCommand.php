<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Ops\RunResult;
use CMS\Services\CronRunnerService;

if (!defined('ABSPATH')) {
    exit;
}

/** `cron:run` (4.3.0): derselbe Lauf wie `cron.php`, mit Quelle `cli.php`. */
final class CronRunCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Cron-Aufgaben ausführen (wie cron.php)';
    }

    public function options(): array
    {
        return [
            'task' => ['value' => true, 'description' => 'all, mail-queue, hourly, daily, feeds oder ein cms_cron_*-Hook; Standard all'],
            'limit' => ['value' => true, 'description' => 'höchstens so viele Einträge je Warteschlange, 1 bis 100'],
            'force' => ['description' => 'Mail-Warteschlange auch verarbeiten, wenn sie deaktiviert ist'],
        ];
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $task = $input->option('task', 'all');
        if (!in_array($task, CronRunnerService::getInstance()->getSupportedTasks(), true) && preg_match('/^cms_cron_[a-z0-9_]+\z/', $task) !== 1) {
            throw new UsageException('invalid_value', 'Unbekannte Aufgabe „' . $task . '“ für --task.');
        }
        $limit = self::limit($input);
        $output->progress('Cron-Lauf „' . $task . '“ …');
        $result = CronRunnerService::getInstance()->run([
            'task' => $task,
            'limit' => $limit,
            'force' => $input->flag('force'),
            'mode' => 'cli',
            'source' => 'cli.php',
        ]);

        return RunResult::fromLegacy($result);
    }

    /** @throws UsageException */
    public static function limit(Input $input): ?int
    {
        $limit = $input->option('limit');
        if ($limit === null) {
            return null;
        }
        if (preg_match('/^[0-9]{1,3}\z/', $limit) !== 1 || (int) $limit < 1 || (int) $limit > 100) {
            throw new UsageException('invalid_value', '--limit erwartet eine Zahl von 1 bis 100.');
        }

        return (int) $limit;
    }
}
