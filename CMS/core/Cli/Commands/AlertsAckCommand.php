<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Ops\RunResult;
use CMS\Services\Alerts\AlertService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `alerts:ack` (4.3.0, W3.6): bestätigt einen Alarm wie *Website-Zustand → Alarme* (offen, oder entwarnt mit `error`/`critical`);
 * der Admin-Hinweis für ihn endet. Auf der Konsole ohne Konto (`acknowledged_by` leer), der Audit-Eintrag nennt den
 * Betriebssystem-Benutzer.
 */
final class AlertsAckCommand extends AbstractCommand
{
    public function __construct(private readonly ?\Closure $service = null)
    {
    }

    public function description(): string
    {
        return 'Alarme: einen Alarm bestätigen';
    }

    public function arguments(): array
    {
        return ['key' => ['required' => true, 'description' => 'Schlüssel des Alarms (alerts:list), z. B. cron.failed:daily']];
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $key = (string) $input->argument(0, '');
        if (!AlertService::validKey($key)) {
            throw new UsageException('invalid_value', 'Ungültiger Schlüssel. Schlüssel zeigt alerts:list.');
        }
        $alerts = $this->service !== null ? ($this->service)() : AlertService::instance();
        if (!$alerts->available()) {
            return RunResult::failure(RunResult::BLOCKED, 'schema_pending', 'Alarme sind erst nach dem Datenbank-Update auf v28 verfügbar (php cli.php schema:update).');
        }
        if (!$alerts->acknowledge($key, null)) {
            return RunResult::failure(RunResult::ERROR, 'not_found', 'Kein unbestätigter Alarm ' . $key . ' (unbekannt, schon bestätigt oder als Warnung entwarnt).', ['alert' => $key]);
        }

        return RunResult::ok('Alarm bestätigt: ' . $key . '.', ['alert' => $key]);
    }
}
