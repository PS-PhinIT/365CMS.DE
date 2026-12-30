<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\UpdateService;

if (!defined('ABSPATH')) {
    exit;
}

/** `update:check` (4.3.0): verfügbares Core-Update wie *Updates*; installiert wird über die Konsole nicht (D43-08). */
final class UpdateCheckCommand extends AbstractCommand
{
    /** Felder des Update-Eintrags, die die Konsole zeigt (ohne Changelog-Text und Download-Adressen). */
    private const FIELDS = ['current_version', 'latest_version', 'update_available', 'critical', 'release_date', 'install_supported', 'requires_php', 'requires_cms'];

    /** Versionsformat wie UpdateSignatureVerifier, aber mit \z (kein Zeilenumbruch am Ende); Audit 4.3 OPS-03. */
    private const VERSION_PATTERN = '/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]{1,32})?\z/';

    public function description(): string
    {
        return 'Nach einem Core-Update suchen (nur anzeigen)';
    }

    public function options(): array
    {
        return ['refresh' => ['description' => 'Zwischenspeicher übergehen und die Update-Quelle neu abfragen']];
    }

    public function execute(Input $input, Output $output): RunResult
    {
        return self::evaluate(UpdateService::getInstance()->checkCoreUpdates($input->flag('refresh') ? true : null));
    }

    /**
     * Ergebnis aus dem Update-Eintrag von UpdateService (öffentlich für Tests).
     *
     * Audit 4.3 OPS-03: Die gemeldete Version steht in der Meldung und muss deshalb dem Format x.y.z (optional `-…`/`+…`)
     * folgen; ein führendes v/V (GitHub-Tags) wird entfernt. Ist sie ungültig und meldet die Quelle ein Update, endet der
     * Befehl mit `update_version_invalid` (Exit 1); ohne Update genügt ein Hinweis.
     *
     * @param array<string, mixed> $update
     */
    public static function evaluate(array $update): RunResult
    {
        $data = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $update)) {
                $data[$field] = is_scalar($update[$field]) ? $update[$field] : null;
            }
        }
        $data['update_available'] = !empty($update['update_available']);
        $data['critical'] = !empty($update['critical']);
        if (!empty($update['manual_reason']) && $data['update_available']) {
            $data['manual_reason'] = (string) $update['manual_reason'];
        }

        $warnings = [];
        // Audit 4.3.6 UPD-07: UpdateService::checkCoreUpdates() prüft das Format selbst und meldet dann kein Update.
        if (!empty($update['version_invalid'])) {
            $data['latest_version'] = null;
            $data['update_available'] = false;
            unset($data['manual_reason']);

            return RunResult::failure(RunResult::ERROR, 'update_version_invalid', 'Die Update-Quelle meldet keine gültige Versionsnummer (erwartet x.y.z); bitte die Update-Quelle unter Updates prüfen.', $data);
        }
        if (!empty($update['check_failed'])) {
            $data['latest_version'] = null;
            $data['update_available'] = false;

            return RunResult::failure(RunResult::ERROR, 'update_source_unreachable', 'Die Update-Quelle ist nicht erreichbar; ob es eine neuere Version gibt, ist nicht bekannt.', $data);
        }
        $latest = $data['latest_version'] ?? null;
        if ($latest !== null) {
            $latest = is_string($latest) ? ltrim(trim($latest), 'vV') : $latest;
            if (!is_string($latest) || preg_match(self::VERSION_PATTERN, $latest) !== 1) {
                $data['latest_version'] = null;
                if ($data['update_available']) {
                    $data['update_available'] = false;
                    unset($data['manual_reason']);

                    return RunResult::failure(RunResult::ERROR, 'update_version_invalid', 'Die Update-Quelle meldet keine gültige Versionsnummer (erwartet x.y.z); bitte die Update-Quelle unter Updates prüfen.', $data);
                }
                $warnings[] = 'Die Update-Quelle meldet keine gültige Versionsnummer (x.y.z).';
            } else {
                $data['latest_version'] = $latest;
            }
        }

        if (!$data['update_available']) {
            return RunResult::ok('Kein Core-Update verfügbar (installiert ' . ($data['current_version'] ?? '?') . ').', $data, $warnings);
        }
        $warnings = $data['critical'] ? ['Kritisches Update: zeitnah installieren (Updates).'] : [];

        return RunResult::ok('Core-Update verfügbar: ' . ($data['current_version'] ?? '?') . ' → ' . ($data['latest_version'] ?? '?') . '.', $data, $warnings);
    }
}
