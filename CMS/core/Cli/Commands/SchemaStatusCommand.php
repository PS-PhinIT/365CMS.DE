<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Database;
use CMS\DatabaseUpdateRunner;
use CMS\Ops\RunResult;

if (!defined('ABSPATH')) {
    exit;
}

/** `schema:status` (4.3.0): Stand von Core-Version und Datenbankschema wie `update.php --status`. */
final class SchemaStatusCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Stand des Datenbankschemas (installiert, Ziel, fehlende Elemente)';
    }

    public function options(): array
    {
        return self::EXIT_ON;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $status = (new DatabaseUpdateRunner(Database::instance()))->getStatus();
        [$message, $warnings, $errors] = self::describe($status);

        return self::trafficLight(RunResult::ok($message, ['schema' => $status], $warnings), $input, count($warnings), $errors);
    }

    /**
     * Meldung, Warnungen und Fehlerzahl zu `DatabaseUpdateRunner::getStatus()`.
     *
     * @param array<string, mixed> $status
     * @return array{0: string, 1: list<string>, 2: int}
     */
    public static function describe(array $status): array
    {
        $installed = (string) ($status['installed_schema_version'] ?? '') ?: 'unbekannt';
        $target = (string) ($status['target_schema_version'] ?? '');
        $missing = array_values(array_map('strval', (array) ($status['schema_missing'] ?? [])));

        if (!empty($status['downgrade_detected'])) {
            // Audit 4.3 CLI-06: Core-Downgrade bei gleichem Schema nennt die Version (sonst „v28 > v28“).
            $what = $installed !== $target
                ? $installed . ' > ' . $target
                : 'Version ' . ((string) ($status['installed_version'] ?? '') ?: 'unbekannt') . ' > ' . (string) ($status['target_version'] ?? '') . ', Schema ' . $target;

            return ['Die Datenbank ist neuer als dieser Core (' . $what . ').', [
                'Ein Downgrade wird nicht ausgeführt; den Core auf die passende Version bringen.',
            ], 1];
        }
        if (!empty($status['schema_update_required']) || !empty($status['version_update_required'])) {
            $warnings = ['Datenbank-Update ausstehend: schema:update ausführen.'];
            if ($missing !== []) {
                $warnings[] = 'Es fehlen ' . count($missing) . ' Schema-Element(e), z. B. ' . implode(', ', array_slice($missing, 0, 5)) . '.';
            }

            // Nach dem Tausch der Dateien hebt schon der erste Prozess mit Datenbank das Schema an (SchemaManager); offen ist
            // dann nur noch der Versionsstand. „v28 → v28“ läse sich wie ein Fehler, daher je nach Lage Schema, Lücken oder Version.
            if ($installed !== $target) {
                $what = $installed . ' → ' . $target;
            } elseif ($missing !== []) {
                $what = 'Schema ' . $target . ' unvollständig';
            } else {
                $what = 'Version ' . ((string) ($status['installed_version'] ?? '') ?: 'unbekannt') . ' → ' . (string) ($status['target_version'] ?? '') . ', Schema ' . $target;
            }

            return ['Datenbank-Update ausstehend (' . $what . ').', $warnings, 0];
        }

        return ['Schema ' . $target . ' ist aktuell.', [], 0];
    }
}
