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
 * `alerts:resolve` (4.3.3, Audit 4.3 ALERT-05): entwarnt einen offenen Alarm von Hand und bestätigt ihn zugleich, wie
 * „Entwarnen“ auf *Website-Zustand → Alarme* (`AlertService::resolveManually()`); mit `--source=plugin:<slug>` alle offenen
 * Alarme einer Plugin-Quelle (höchstens 500 je Lauf), etwa solche, die bis 4.3.1 beim Deaktivieren eines Plugins offen
 * blieben. Der Zustand selbst wird nicht geprüft; besteht er weiter, meldet ihn die Quelle als neuen Alarm. Audit
 * `alerts.resolved_manually` je Alarm, dazu `cli.alerts:resolve`.
 */
final class AlertsResolveCommand extends AbstractCommand
{
    public function __construct(private readonly ?\Closure $service = null)
    {
    }

    public function description(): string
    {
        return 'Alarme: einen offenen Alarm von Hand entwarnen und bestätigen';
    }

    public function arguments(): array
    {
        return ['key' => ['required' => false, 'description' => 'Schlüssel des Alarms (alerts:list --open), z. B. plugin:shop:sync']];
    }

    public function options(): array
    {
        return [
            'source' => ['value' => true, 'description' => 'alle offenen Alarme einer Plugin-Quelle plugin:<slug> (höchstens 500 je Lauf)'],
        ];
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditMetadata(RunResult $result): array
    {
        return ['resolved' => (int) ($result->data['count'] ?? 0)];
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $key = $input->argument(0);
        $source = $input->has('source') ? (string) $input->option('source', '') : null;
        if (($key === null) === ($source === null)) {
            throw new UsageException('invalid_option', 'Genau eins angeben: <schlüssel> oder --source=plugin:<slug>.');
        }
        if ($key !== null && !AlertService::validKey($key)) {
            throw new UsageException('invalid_value', 'Ungültiger Schlüssel. Offene Alarme zeigt alerts:list --open.');
        }
        if ($source !== null && preg_match(AlertService::PLUGIN_SOURCE_PATTERN, $source) !== 1) {
            throw new UsageException('invalid_value', '--source erwartet plugin:<slug>; Core-Alarme einzeln entwarnen.');
        }
        $alerts = $this->service !== null ? ($this->service)() : AlertService::instance();
        if (!$alerts->available()) {
            return RunResult::failure(RunResult::BLOCKED, 'schema_pending', 'Alarme sind erst nach dem Datenbank-Update auf v28 verfügbar (php cli.php schema:update).');
        }

        // Feldnamen ohne „key“: die JSON-Ausgabe redigiert solche Felder.
        if ($key !== null) {
            if (!$alerts->resolveManually($key, null, 'cli')) {
                return RunResult::failure(RunResult::ERROR, 'not_found', 'Kein offener Alarm ' . $key . ' (unbekannt oder schon entwarnt).', ['alert' => $key]);
            }

            return RunResult::ok('Alarm entwarnt und bestätigt: ' . $key . '. Besteht der Zustand weiter, meldet die Quelle ihn erneut.', ['count' => 1, 'alerts' => [$key]]);
        }

        $keys = $alerts->resolveSourceManually($source, null, 'cli');
        if ($keys === []) {
            return RunResult::failure(RunResult::ERROR, 'not_found', 'Keine offenen Alarme der Quelle ' . $source . '.', ['source' => $source]);
        }
        $count = count($keys);

        return RunResult::ok(
            $count . ' Alarm(e) der Quelle ' . $source . ' entwarnt und bestätigt.' . ($count >= 500 ? ' Weitere mit erneutem Aufruf.' : ''),
            ['count' => $count, 'source' => $source, 'alerts' => $keys]
        );
    }
}
