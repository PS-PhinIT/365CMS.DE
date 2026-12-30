<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;
use CMS\Services\CronExpressionAdapter;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `cron.stale` (error): der letzte Cron-Lauf (`cron.last_run_at`, jede Task) ist älter als zweimal das Intervall des
 * stündlichen Zeitplans, mindestens 2 h. Lief der Cron noch nie, meldet der Prüfer nichts (nicht eingerichtet).
 *
 * Steht der Cron, läuft auch sein stündlicher Prüfer nicht; deshalb prüft ihn zusätzlich jeder Admin-Aufruf (mit dem
 * Hinweis-Cache höchstens alle 5 min, `FeatureHooks\AlertHooks`) und `cli.php alerts:check` aus einer eigenen
 * Überwachung. Jeder Cron-Lauf entwarnt (`EventSources::cronRunFinished()`).
 */
final class CronStaleCheck implements AlertCheck
{
    public const KEY = 'cron.stale';
    public const MIN_THRESHOLD_SECONDS = 7200;
    public const DEFAULT_INTERVAL_SECONDS = 3600;

    /**
     * @param \Closure(): int $lastRunAt Unix-Zeit des letzten Cron-Laufs, 0 = nie
     * @param \Closure(): int $intervalSeconds Intervall des stündlichen Zeitplans in Sekunden
     * @param \Closure(): int $clock
     */
    public function __construct(
        private readonly \Closure $lastRunAt,
        private readonly \Closure $intervalSeconds,
        private readonly \Closure $clock,
    ) {
    }

    public static function create(): self
    {
        return new self(
            static fn (): int => (int) SettingsService::getInstance()->getString('cron', 'last_run_at', '0'),
            static fn (): int => self::scheduleInterval(SettingsService::getInstance()->getString('cron', 'hourly_expression', '0 * * * *')),
            static fn (): int => time(),
        );
    }

    /** Abstand zweier Läufe des Zeitplans (höchstens 24 h); ungültig oder ohne Bibliothek 1 h. */
    public static function scheduleInterval(string $expression, ?CronExpressionAdapter $adapter = null, ?int $now = null): int
    {
        $expression = trim($expression);
        $adapter ??= CronExpressionAdapter::getInstance();
        $now ??= time();
        if ($expression !== '' && $adapter->isLibraryAvailable() && $adapter->isValid($expression)) {
            $first = $adapter->getNextRunTimestamp($expression, $now);
            $second = $first !== null ? $adapter->getNextRunTimestamp($expression, $first) : null;
            if ($first !== null && $second !== null) {
                // Untergrenze unnötig: die Alarmgrenze ist ohnehin mindestens MIN_THRESHOLD_SECONDS.
                return min(86400, $second - $first);
            }
        }

        return self::DEFAULT_INTERVAL_SECONDS;
    }

    public function name(): string
    {
        return 'cron';
    }

    public function run(AlertService $alerts): array
    {
        $lastRunAt = ($this->lastRunAt)();
        if ($lastRunAt <= 0) {
            return [self::KEY => self::SKIPPED];
        }
        $threshold = max(self::MIN_THRESHOLD_SECONDS, 2 * ($this->intervalSeconds)());
        $age = ($this->clock)() - $lastRunAt;
        if ($age <= $threshold) {
            $alerts->resolve(self::KEY, 'Der Cron läuft wieder.');

            return [self::KEY => self::RESOLVED];
        }

        $alerts->raise(new Alert(
            self::KEY,
            'cron',
            'error',
            'Cron läuft nicht',
            sprintf(
                'Seit %d Minuten kein Cron-Lauf (letzter Lauf %s UTC, Grenze %d Minuten). Ohne Cron bleiben Mail-Warteschlange, Webhooks, Offsite-Kopien und die stündlichen Prüfungen liegen. Crontab bzw. Aufgabenplanung für „php cron.php“ prüfen; Stand unter Website-Zustand → Cron-Job-Status.',
                intdiv($age, 60),
                gmdate('Y-m-d H:i:s', $lastRunAt),
                intdiv($threshold, 60)
            ),
            ['last_run_at' => gmdate('Y-m-d H:i:s', $lastRunAt), 'age_minutes' => intdiv($age, 60), 'threshold_minutes' => intdiv($threshold, 60)]
        ));

        return [self::KEY => self::RAISED];
    }
}
