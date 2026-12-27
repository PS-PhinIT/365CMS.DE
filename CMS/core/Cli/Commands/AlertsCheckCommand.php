<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\Alerts\Sources\AlertCheck;
use CMS\Services\Alerts\Sources\AlertChecks;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `alerts:check` (4.3.0, W3.4): führt die Zustandsprüfer aus wie der stündliche Cron (Cron-Ausfall, Sicherungsalter,
 * Mail-Warteschlange, Speicher, ausstehendes Datenbank-Update, seit 4.3.3 überfällige Sperren). Für eine Überwachung außerhalb des Cron, die einen
 * stehenden Cron bemerken soll. Ergebnis je Schlüssel: `raised`, `resolved`, `skipped`, `waiting` oder `failed`.
 */
final class AlertsCheckCommand extends AbstractCommand
{
    /** @param (\Closure(): ?array<string, string>)|null $run Tests; Standard: `AlertChecks::create()->run()` */
    public function __construct(private readonly ?\Closure $run = null)
    {
    }

    public function description(): string
    {
        return 'Alarme: Zustandsprüfer ausführen (Cron-Ausfall, Sicherung, Mail-Warteschlange, Speicher, Schema, Sperren)';
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $results = $this->run !== null ? ($this->run)() : AlertChecks::create()->run();
        if ($results === null) {
            return RunResult::failure(RunResult::BLOCKED, 'schema_pending', 'Alarme sind erst nach dem Datenbank-Update auf v28 verfügbar (php cli.php schema:update).');
        }
        $failed = array_keys(array_filter($results, static fn (string $result): bool => $result === AlertCheck::FAILED));
        $raised = array_keys(array_filter($results, static fn (string $result): bool => $result === AlertCheck::RAISED));
        $data = ['checks' => $results, 'raised' => $raised];
        if ($failed !== []) {
            return RunResult::failure(RunResult::ERROR, 'check_failed', 'Prüfer gescheitert: ' . implode(', ', $failed) . ' (Log-Kanal alerts).', $data);
        }

        return RunResult::ok($raised === [] ? 'Keine Auffälligkeiten.' : 'Gemeldet: ' . implode(', ', $raised) . '.', $data);
    }
}
