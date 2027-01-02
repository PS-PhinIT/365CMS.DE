<?php
declare(strict_types=1);

namespace CMS\Services\Alerts\Sources;

use CMS\Services\Access\MembershipRuns;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `membership.run_failed:trials` und `:contents` (warning, 4.6.2): Der letzte Lauf der Testphasen oder der Nachricht über neu freie Inhalte
 * hatte Fehler, oder die Nachricht ist seit Tagen im Rückstand. Ein sauberer Lauf entwarnt. Ohne gespeicherten Lauf prüft nichts. Steht der
 * Cron ganz still, meldet das `CronStaleCheck`.
 */
final class MembershipRunCheck implements AlertCheck
{
    public const KEY = 'membership.run_failed';

    public static function create(): self
    {
        return new self();
    }

    public function name(): string
    {
        return 'membership_runs';
    }

    public function run(AlertService $alerts): array
    {
        $results = [];
        foreach (MembershipRuns::all() as $name => $run) {
            $key = self::KEY . ':' . $name;
            if ($run['ok']) {
                $alerts->resolve($key, 'Der letzte Lauf war fehlerfrei.');
                $results[$key] = self::RESOLVED;
                continue;
            }
            $message = $name === MembershipRuns::TRIALS
                ? 'Nicht alle Testphasen ließen sich abschließen oder erinnern. Der Zugang endet trotzdem pünktlich. Der nächste Tageslauf versucht es erneut.'
                : ($run['late'] !== ''
                    ? 'Die Nachricht wird nicht fertig. Führe den Cron stündlich aus, damit er den Lauf fortsetzen kann.'
                    : 'Die Nachricht wurde nicht an alle verschickt. Der nächste Lauf macht dort weiter; niemand bekommt sie doppelt.');
            $alerts->raise(new Alert($key, 'system', 'warning', $run['label'] . ': Lauf mit Fehlern', $message . ' Die Ursache steht unter Logs & Protokolle.', ['result' => MembershipRuns::describe($name, $run)]));
            $results[$key] = self::RAISED;
        }

        return $results;
    }
}
