<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\BatchJobService;
use CMS\Services\Search\SearchIndexService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `search:reindex` (4.3.0): Neuaufbau des Suchindex wie *Werkzeuge → Suchindex* (`startRebuild()` und `step()` in einer
 * Schleife). Ein laufender Neuaufbau wird fortgesetzt, nie ein zweiter gestartet. Mit `--max-seconds` endet der Befehl
 * nach dem Budget mit Exit 0 und `budget_exhausted`; der nächste Aufruf (oder die Admin-Seite) macht weiter.
 * Ein fortgesetzter Lauf übernimmt die Aufbau-Dateien des Auftrags; nur ein neuer Auftrag verwirft Reste abgebrochener Läufe.
 */
final class SearchReindexCommand extends AbstractCommand
{
    /** So lange darf ein fremder Schritt (z. B. ein offener Admin-Tab) den Auftrag halten, bevor der Befehl mit 75 endet. */
    public const BUSY_WAIT_SECONDS = 150;

    /** @var \Closure(int): void */
    private \Closure $sleep;

    /** @var \Closure(): float */
    private \Closure $clock;

    /**
     * @param ?\Closure(int): void $sleep Warten auf einen belegten Auftrag (Tests); Standard usleep()
     * @param ?\Closure(): float $clock Uhr für --max-seconds (Tests); Standard microtime(true)
     */
    public function __construct(?\Closure $sleep = null, ?\Closure $clock = null)
    {
        $this->sleep = $sleep ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
        // Audit 4.3 TEST-reindex-resume: Uhr einspeisbar, damit ein Test das Budget deterministisch erschöpfen kann.
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function description(): string
    {
        return 'Suchindex neu aufbauen (setzt einen laufenden Neuaufbau fort)';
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
        $budget = self::maxSeconds($input);
        $service = SearchIndexService::getInstance();
        if (!$service->isAvailable()) {
            return RunResult::failure(RunResult::ERROR, 'search_unavailable', 'Der Suchindex ist nicht verfügbar (Verzeichnis oder SQLite prüfen, Werkzeuge → Suchindex).');
        }
        $started = $service->startRebuild(null);
        $job = $started['job'];
        $output->progress($started['resumed'] ? 'Setze den laufenden Neuaufbau fort …' : 'Neuaufbau gestartet …');

        return self::loop(
            $job,
            static fn (int $id): array => $service->step($id),
            $budget,
            $output,
            $this->sleep,
            ['resumed' => (bool) $started['resumed']],
            $this->clock
        );
    }

    /**
     * Schritte bis zum Ende, zum Budget oder bis ein fremder Schritt zu lange hält.
     *
     * @param array<string, mixed> $job
     * @param \Closure(int): array<string, mixed> $step
     * @param \Closure(int): void $sleep
     * @param array<string, mixed> $extra
     */
    public static function loop(array $job, \Closure $step, ?int $budget, Output $output, \Closure $sleep, array $extra = [], ?\Closure $clock = null): RunResult
    {
        $clock ??= static fn (): float => microtime(true);
        $startedAt = $clock();
        $busySince = null;
        $lastProgress = 0.0;
        $id = (int) ($job['id'] ?? 0);

        while (in_array($job['status'] ?? '', [BatchJobService::STATUS_PENDING, BatchJobService::STATUS_RUNNING], true)) {
            $now = $clock();
            if ($budget !== null && $now - $startedAt >= $budget) {
                return RunResult::ok('Zeitbudget erreicht; der Neuaufbau läuft beim nächsten Aufruf weiter.', self::jobData($job, $extra + ['budget_exhausted' => true]), [self::BUDGET_EXHAUSTED]);
            }
            $job = $step($id);
            if (!empty($job['busy'])) {
                $busySince ??= $now;
                if ($now - $busySince >= self::BUSY_WAIT_SECONDS) {
                    return RunResult::failure(RunResult::BUSY, 'job_busy', 'Ein anderer Vorgang arbeitet gerade am Neuaufbau (z. B. die Admin-Seite); später erneut versuchen.', self::jobData($job, $extra));
                }
                $sleep(500_000);
                continue;
            }
            $busySince = null;
            if ($now - $lastProgress >= 2.0) {
                $output->progress(sprintf('%d von %d', (int) ($job['processed'] ?? 0), (int) ($job['total'] ?? 0)));
                $lastProgress = $now;
            }
        }

        $data = self::jobData($job, $extra);

        return match ($job['status'] ?? '') {
            BatchJobService::STATUS_DONE => RunResult::ok('Suchindex neu aufgebaut.', $data, ((int) ($job['failed'] ?? 0)) > 0 ? [(int) $job['failed'] . ' Einträge konnten nicht indiziert werden (Details im Auftrag).'] : []),
            BatchJobService::STATUS_CANCELLED => RunResult::failure(RunResult::ERROR, 'job_cancelled', 'Der Neuaufbau wurde abgebrochen.', $data),
            default => RunResult::failure(RunResult::ERROR, 'job_failed', 'Der Neuaufbau ist fehlgeschlagen: ' . (string) ($job['message'] ?? ''), $data),
        };
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function jobData(array $job, array $extra): array
    {
        return [
            'job_id' => (int) ($job['id'] ?? 0),
            'status' => (string) ($job['status'] ?? ''),
            'processed' => (int) ($job['processed'] ?? 0),
            'total' => (int) ($job['total'] ?? 0),
            'failed' => (int) ($job['failed'] ?? 0),
        ] + $extra;
    }
}
