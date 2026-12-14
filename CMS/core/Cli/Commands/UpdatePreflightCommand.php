<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Logger;
use CMS\Ops\Preflight;
use CMS\Ops\RunResult;
use CMS\Services\UpdateService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `update:preflight` (4.3.0): dieselbe Update-Vorprüfung wie *System → Updates* (`Preflight::run('update')` und
 * `Preflight::component('core', …)`). Sperrt eine Zeile, endet der Befehl mit Exit 3.
 */
final class UpdatePreflightCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Vorprüfung für ein Core-Update (wie die Admin-Seite Updates)';
    }

    public function options(): array
    {
        return self::EXIT_ON;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $global = Preflight::run('update');
        $sourceFailed = false;
        try {
            $core = UpdateService::getInstance()->checkCoreUpdates();
        } catch (\Throwable $e) {
            // Wie die Admin-Seite: ohne Update-Eintrag nur die globale Prüfung, der Fehler steht im Log.
            Logger::instance()->withChannel('cli')->warning('Core-Update-Prüfung fehlgeschlagen.', ['exception_class' => $e::class]);
            $core = [];
            $sourceFailed = true;
        }

        $result = self::evaluate($global->toArray(), Preflight::component('core', $core, $global->blockingMessages()), $core, $input);
        if (!$sourceFailed) {
            return $result;
        }

        return new RunResult($result->status, $result->code, $result->message, $result->data,
            [...$result->warnings, 'Die Update-Quelle war nicht abfragbar; geprüft wurde nur die Installation.'], $result->durationMs, $result->exitOverride);
    }

    /**
     * @param array<string, mixed> $global `PreflightReport::toArray()`
     * @param array{ready: bool, checks: list<array<string, mixed>>, blocking_messages: list<string>} $component
     * @param array<string, mixed> $core Update-Eintrag
     */
    public static function evaluate(array $global, array $component, array $core, Input $input): RunResult
    {
        $rows = [];
        foreach ((array) ($global['checks'] ?? []) as $row) {
            $rows[(string) ($row['key'] ?? count($rows))] = $row;
        }
        // Paketprüfungen mit eigenem Präfix: Zielpfade des Core heißen sonst wie die globalen Pfadzeilen.
        foreach ($component['checks'] as $row) {
            $rows['core.' . (string) ($row['key'] ?? count($rows))] = $row;
        }
        $checks = [];
        $warnings = [];
        $code = '';
        foreach ($rows as $key => $row) {
            // Der Redactor entfernt Werte unter Schlüsseln mit `signature`; die Zeile heißt in der Ausgabe `signing`.
            $key = str_replace('signature', 'signing', (string) $key);
            $checks[$key] = (string) ($row['status'] ?? '') . (($row['current'] ?? '') !== '' ? ' (' . $row['current'] . ')' : '');
            if (($row['status'] ?? '') === 'warning') {
                $warnings[] = $row['label'] . ': ' . $row['instruction'];
            }
            if (($row['status'] ?? '') === 'blocked' && $code === '') {
                $code = (string) (($row['code'] ?? '') !== '' ? $row['code'] : 'preflight_blocked');
            }
        }
        $data = [
            'update_available' => !empty($core['update_available']),
            'current_version' => (string) ($core['current_version'] ?? (defined('CMS_VERSION') ? CMS_VERSION : '')),
            'latest_version' => (string) ($core['latest_version'] ?? ''),
            'ready' => $component['ready'],
            'checks' => $checks,
        ];

        $result = $component['ready']
            ? RunResult::ok($data['update_available'] ? 'Vorprüfung ohne Sperre: das Core-Update kann installiert werden.' : 'Vorprüfung ohne Sperre (kein Core-Update verfügbar).', $data, $warnings)
            : new RunResult(RunResult::BLOCKED, $code !== '' ? $code : 'preflight_blocked', implode(' | ', $component['blocking_messages']), $data, $warnings);

        return self::trafficLight($result, $input, count($warnings), $component['ready'] ? 0 : 1);
    }
}
