<?php
/**
 * Testphase im täglichen Cron (4.6.2): abgelaufene schließen, an das Ende erinnern. Der Zugang endet auch ohne Cron pünktlich.
 * Dazu die Löschregel für den Prüfwert gelöschter Konten.
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Access\MembershipRuns;
use CMS\Services\Access\TrialService;
use CMS\Services\DataRetentionService;
use CMS\Services\Retention\PersonKeyRetention;

if (!defined('ABSPATH')) {
    exit;
}

final class TrialHooks
{
    public static function register(): void
    {
        Hooks::addAction('cms_cron_daily', static function (): void {
            try {
                $trials = TrialService::getInstance();
                $counts = $trials->runDaily();
                if (array_sum($counts) + $trials->failures() > 0 || $trials->wasUsed()) {
                    MembershipRuns::record(MembershipRuns::TRIALS, $counts, $trials->failures());
                }
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('subscriptions')->warning('Testphasen im Tageslauf nicht geprüft.', ['exception' => $e::class]);
                MembershipRuns::record(MembershipRuns::TRIALS, [], 1);
            }
        }, 30);
        Hooks::addAction(DataRetentionService::REGISTER_ACTION, static fn () => DataRetentionService::registerRule(PersonKeyRetention::rule()));
    }
}
