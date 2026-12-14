<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Database;
use CMS\Ops\RunResult;
use CMS\Services\AdminToolbarService;

if (!defined('ABSPATH')) {
    exit;
}

/** `maintenance:on` / `maintenance:off` (4.3.0); `--message` setzt die Wartungsnachricht wie die Einstellungsseite. */
final class MaintenanceCommand extends AbstractCommand
{
    public function __construct(private readonly bool $on)
    {
    }

    public function description(): string
    {
        return $this->on ? 'Wartungsmodus einschalten' : 'Wartungsmodus ausschalten';
    }

    public function options(): array
    {
        return $this->on ? ['message' => ['value' => true, 'description' => 'Wartungsnachricht (erlaubt: p, strong, em, br)']] : [];
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditCategory(): string
    {
        return 'setting';
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $message = $this->on ? $input->option('message') : null;
        if ($message !== null) {
            $db = Database::instance();
            $db->execute(
                "INSERT INTO {$db->getPrefix()}settings (option_name, option_value) VALUES ('maintenance_message', ?)
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                [trim(strip_tags($message, '<p><strong><em><br>'))]
            );
        }
        $result = AdminToolbarService::getInstance()->setMaintenance($this->on, 0);
        if (empty($result['success'])) {
            return RunResult::failure(RunResult::ERROR, 'maintenance_failed', 'Der Wartungsmodus konnte nicht gespeichert werden.');
        }

        return RunResult::ok($this->on ? 'Wartungsmodus ist an.' : 'Wartungsmodus ist aus.', ['maintenance' => $this->on]);
    }
}
