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

    /** Option `--max-seconds` für lange Befehle (4.3.0, W2.3): bei Erreichen sauber enden, Exit 0 mit `budget_exhausted`. */
    protected const MAX_SECONDS = ['max-seconds' => ['value' => true, 'description' => 'Zeitbudget in Sekunden, 1 bis 86400; danach sauber beenden']];

    /** Warnung bei erschöpftem Zeitbudget. */
    public const BUDGET_EXHAUSTED = 'budget_exhausted';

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

    /**
     * Zusätzliche Metadaten für den Audit-Eintrag des Laufs (4.3.0), z. B. das betroffene Konto. Nur Skalare; die
     * Grundfelder (`command`, `options`, `status` …) überschreibt dieser Haken nicht.
     *
     * @return array<string, scalar>
     */
    public function auditMetadata(\CMS\Ops\RunResult $result): array
    {
        return [];
    }

    /**
     * Wert von `--max-seconds` oder null (kein Budget).
     *
     * @throws UsageException
     */
    public static function maxSeconds(Input $input): ?int
    {
        $value = $input->option('max-seconds');
        if ($value === null) {
            return null;
        }
        if (preg_match('/^[0-9]{1,5}\z/', $value) !== 1 || (int) $value < 1 || (int) $value > 86400) {
            throw new UsageException('invalid_value', '--max-seconds erwartet eine Zahl von 1 bis 86400.');
        }

        return (int) $value;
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
