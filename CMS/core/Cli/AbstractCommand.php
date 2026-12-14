<?php
declare(strict_types=1);

namespace CMS\Cli;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Standardwerte für Konsolenbefehle (4.3, W2.0): lesend, ohne Optionen, Argumente und Vorprüfung, Audit-Kategorie `system`.
 * Ein Befehl überschreibt nur, was er braucht, und implementiert {@see Command::description()} und {@see Command::execute()}.
 */
abstract class AbstractCommand implements Command
{
    /** Option `--exit-on` für Befehle mit Ampel (status, check). */
    protected const EXIT_ON = ['exit-on' => ['value' => true, 'choices' => ['warning', 'error'], 'description' => 'Ampel als Exitcode: 0 grün, 1 gelb, 2 rot']];

    public function options(): array
    {
        return [];
    }

    public function arguments(): array
    {
        return [];
    }

    public function writes(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function auditCategory(): string
    {
        return 'system';
    }

    public function preflightProfile(): ?string
    {
        return null;
    }

    /** Mit `--exit-on`: 2 bei Fehlern, 1 bei Warnungen (nur `--exit-on=warning`), sonst 0. Ohne Option bleibt der Exitcode. */
    protected static function trafficLight(\CMS\Ops\RunResult $result, Input $input, int $warnings, int $errors): \CMS\Ops\RunResult
    {
        $exitOn = $input->option('exit-on');
        if ($exitOn === null) {
            return $result;
        }

        return $result->withExitCode($errors > 0 ? 2 : ($warnings > 0 && $exitOn === 'warning' ? 1 : 0));
    }
}
