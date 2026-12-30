<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Ops\RunResult;
use CMS\Services\Alerts\AlertOutcome;
use CMS\Services\Alerts\AlertService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `alerts:test` (4.3.0, W3.6): Testalarm `system.test` wie die Schaltfläche auf *Website-Zustand → Alarme*, optional nur über
 * die gewählten Kanäle. Mindestschwere je Kanal und Mail-Budget gelten; der Alarm wird sofort entwarnt.
 */
final class AlertsTestCommand extends AbstractCommand
{
    /** Name auf der Konsole → Name des Kanals. */
    public const CHANNELS = ['admin' => AlertService::ADMIN_NOTICE_CHANNEL, 'webhook' => 'webhook', 'mail' => AlertService::MAIL_CHANNEL];

    public function __construct(private readonly ?\Closure $service = null)
    {
    }

    public function description(): string
    {
        return 'Alarme: Testalarm system.test auslösen und sofort entwarnen';
    }

    public function options(): array
    {
        return [
            'severity' => ['value' => true, 'description' => 'info, warning (Standard), error oder critical'],
            'channel' => ['value' => true, 'description' => 'nur diese Kanäle, durch Komma getrennt: admin, webhook, mail; Standard alle'],
        ];
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $severity = (string) $input->option('severity', 'warning');
        if (!in_array($severity, AlertService::SEVERITIES, true)) {
            throw new UsageException('invalid_value', '--severity erwartet ' . implode(', ', AlertService::SEVERITIES) . '.');
        }
        $channels = null;
        if ($input->has('channel')) {
            $channels = [];
            foreach (explode(',', (string) $input->option('channel', '')) as $name) {
                $name = trim($name);
                if (!isset(self::CHANNELS[$name])) {
                    throw new UsageException('invalid_value', '--channel erwartet admin, webhook oder mail (durch Komma getrennt).');
                }
                $channels[] = self::CHANNELS[$name];
            }
        }

        $alerts = $this->service !== null ? ($this->service)() : AlertService::instance();
        if (!$alerts->available()) {
            return RunResult::failure(RunResult::BLOCKED, 'schema_pending', 'Alarme sind erst nach dem Datenbank-Update auf v28 verfügbar (php cli.php schema:update).');
        }
        $outcome = ($channels !== null ? $alerts->onlyChannels($channels) : $alerts)->sendTest($severity, 'cli');
        $delivered = array_values(array_filter(explode(',', (string) ($alerts->state(AlertService::TEST_KEY)['last_channels'] ?? ''))));
        $data = ['severity' => $severity, 'outcome' => $outcome->value, 'channels' => $delivered];
        if ($outcome !== AlertOutcome::Delivered || $delivered === []) {
            return RunResult::failure(RunResult::ERROR, 'not_delivered', 'Der Testalarm wurde über keinen Kanal zugestellt (Mindestschwere, Empfänger, Mail-Budget; Log-Kanal alerts).', $data);
        }

        return RunResult::ok('Testalarm (' . $severity . ') zugestellt über: ' . implode(', ', $delivered) . '; entwarnt.', $data);
    }
}
