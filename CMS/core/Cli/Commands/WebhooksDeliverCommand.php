<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\Webhooks\WebhookService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `webhooks:deliver` (4.3.0): fällige Webhook-Zustellungen senden wie der Cron (`WebhookService::deliverDue()`), in
 * Durchgängen, bis keine fällig ist oder das Budget endet. Jede Zustellung wird vor dem Senden übernommen; Cron und
 * Konsole senden nie dieselbe doppelt. Fehlgeschlagene Zustellungen plant der Dienst wie immer neu ein.
 */
final class WebhooksDeliverCommand extends AbstractCommand
{
    /** Zeitbudget je Durchgang ohne `--max-seconds` (wie der Cron). */
    private const PASS_SECONDS = 20.0;
    private const MAX_PASSES = 500;

    public function description(): string
    {
        return 'Fällige Webhook-Zustellungen senden';
    }

    public function options(): array
    {
        return self::MAX_SECONDS;
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $service = WebhookService::getInstance();

        return self::passes(static fn (float $seconds): array => $service->deliverDue(50, $seconds), self::maxSeconds($input), $output);
    }

    /**
     * @param \Closure(float): array{delivered: int, failed: int, dead: int} $deliver
     */
    public static function passes(\Closure $deliver, ?int $budget, Output $output, ?\Closure $clock = null): RunResult
    {
        $clock ??= static fn (): float => microtime(true);
        $startedAt = $clock();
        $totals = ['delivered' => 0, 'failed' => 0, 'dead' => 0];
        $exhausted = false;

        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $remaining = $budget === null ? self::PASS_SECONDS : $budget - ($clock() - $startedAt);
            if ($remaining <= 0) {
                $exhausted = true;
                break;
            }
            $result = $deliver(min(self::PASS_SECONDS, $remaining));
            $sent = 0;
            foreach ($totals as $key => $count) {
                $totals[$key] = $count + (int) ($result[$key] ?? 0);
                $sent += (int) ($result[$key] ?? 0);
            }
            if ($sent === 0) {
                break;
            }
            $output->progress(sprintf('%d zugestellt, %d fehlgeschlagen, %d aufgegeben', $totals['delivered'], $totals['failed'], $totals['dead']));
        }

        $warnings = [];
        if ($totals['failed'] > 0) {
            $warnings[] = $totals['failed'] . ' Zustellung(en) fehlgeschlagen; sie werden später erneut versucht.';
        }
        if ($totals['dead'] > 0) {
            $warnings[] = $totals['dead'] . ' Zustellung(en) endgültig aufgegeben (Einstellungen → Webhooks).';
        }
        if ($exhausted) {
            $warnings[] = self::BUDGET_EXHAUSTED;
        }
        $total = array_sum($totals);

        return RunResult::ok($total === 0 ? 'Keine Webhook-Zustellung fällig.' : $totals['delivered'] . ' von ' . $total . ' Zustellung(en) gesendet.', $totals + ['budget_exhausted' => $exhausted], $warnings);
    }
}
