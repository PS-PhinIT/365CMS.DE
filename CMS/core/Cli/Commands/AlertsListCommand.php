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
 * `alerts:list` (4.3.0, W3.6): Alarme wie auf *Website-Zustand → Alarme*, also offene und entwarnte `error`/`critical`, die
 * noch niemand bestätigt hat; mit `--open` nur die offenen. Zeiten in UTC.
 */
final class AlertsListCommand extends AbstractCommand
{
    /** Ausgabefelder; der Schlüssel heißt `alert`, weil der JSON-Rahmen Felder mit „key“ im Namen redigiert. */
    public const FIELDS = ['alert', 'source', 'severity', 'title', 'message', 'first_raised_at', 'last_raised_at', 'occurrences', 'suppressed_count', 'last_sent_at', 'resolved_at', 'acknowledged_at'];

    public function __construct(private readonly ?\Closure $service = null)
    {
    }

    public function description(): string
    {
        return 'Alarme auflisten (offen und unbestätigt; Zeiten in UTC)';
    }

    public function options(): array
    {
        return [
            'open' => ['description' => 'nur offene (nicht entwarnte) Alarme'],
            'source' => ['value' => true, 'description' => 'nur eine Quelle, z. B. cron, backup, mail_queue, security, plugin:<slug>'],
            'limit' => ['value' => true, 'description' => 'höchstens so viele Einträge, 1 bis 500; Standard 100'],
        ];
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $limit = $input->option('limit', '100');
        if (preg_match('/^[0-9]{1,3}\z/', (string) $limit) !== 1 || (int) $limit < 1 || (int) $limit > 500) {
            throw new UsageException('invalid_value', '--limit erwartet eine Zahl von 1 bis 500.');
        }
        $source = $input->has('source') ? (string) $input->option('source', '') : null;
        if ($source !== null && !in_array($source, AlertService::SOURCES, true) && preg_match(AlertService::PLUGIN_SOURCE_PATTERN, $source) !== 1) {
            throw new UsageException('invalid_value', '--source erwartet eine Quelle: ' . implode(', ', AlertService::SOURCES) . ' oder plugin:<slug>.');
        }

        $alerts = $this->service();
        if (!$alerts->available()) {
            return RunResult::failure(RunResult::BLOCKED, 'schema_pending', 'Alarme sind erst nach dem Datenbank-Update auf v28 verfügbar (php cli.php schema:update).');
        }
        // Quelle und --open filtern erst nach dem Lesen (Reihenfolge wie auf der Seite); daher höchstens 500 lesen.
        $open = $input->flag('open');
        $list = [];
        foreach ($alerts->pendingAlerts(500) as $row) {
            if (($source !== null && (string) ($row['source'] ?? '') !== $source) || ($open && $row['resolved_at'] !== null)) {
                continue;
            }
            $row['alert'] = $row['alert_key'] ?? '';
            $list[] = array_merge(array_flip(self::FIELDS), array_intersect_key($row, array_flip(self::FIELDS)));
            if (count($list) === (int) $limit) {
                break;
            }
        }

        $message = $list === [] ? 'Keine Alarme.' : count($list) . ' Alarm(e), zuerst: ' . $list[0]['alert'] . ' (' . $list[0]['severity'] . ').';
        return RunResult::ok($message, ['count' => count($list), 'alerts' => $list]);
    }

    private function service(): AlertService
    {
        return $this->service !== null ? ($this->service)() : AlertService::instance();
    }
}
