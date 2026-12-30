<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use CMS\Ops\RunResult;
use CMS\Services\DataRetentionService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `retention:run` (4.3.0): Datenaufbewahrung wie *Einstellungen → Löschfristen*, unter der Sperre `retention`.
 * `--rule` führt eine Regel aus, `--dry-run` zählt nur, was der nächste Lauf entfernen würde. Belegte Sperre: Exit 75
 * (`lock_active`); nicht anlegbare Sperrdatei: Exit 1 (`lock_unavailable`, seit 4.3.2).
 */
final class RetentionRunCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Datenaufbewahrung ausführen (alle Regeln oder eine)';
    }

    public function options(): array
    {
        return [
            'rule' => ['value' => true, 'description' => 'nur diese Regel (Schlüssel wie auf der Admin-Seite)'],
            'dry-run' => ['description' => 'nur zählen, nichts löschen'],
        ];
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $service = DataRetentionService::getInstance();
        $rules = array_keys($service->getRules());
        $rule = $input->option('rule');
        if ($rule !== null && !in_array($rule, $rules, true)) {
            throw new UsageException('invalid_value', 'Unbekannte Regel „' . mb_substr($rule, 0, 60) . '“ für --rule; bekannt: ' . implode(', ', $rules) . '.');
        }

        if ($input->flag('dry-run')) {
            $counts = $service->dryRun();
            if ($rule !== null) {
                $counts = [$rule => $counts[$rule] ?? null];
            }
            $failed = array_keys(array_filter($counts, static fn (?int $count): bool => $count === null));
            $due = array_sum(array_filter($counts, 'is_int'));

            return RunResult::ok('Trockenlauf: ' . $due . ' Einträge wären fällig; nichts gelöscht.', ['dry_run' => true, 'due' => $counts, 'rules' => self::ruleCounts($counts)],
                $failed === [] ? [] : ['Zählung fehlgeschlagen für: ' . implode(', ', $failed) . '.']);
        }

        if ($rule !== null) {
            $result = $service->runRule($rule);
            if (!empty($result['lock_unavailable'])) {
                return self::lockUnavailable((string) ($result['advice'] ?? 'Schreibrechte im Sperrverzeichnis prüfen.'));
            }
            if (!empty($result['busy'])) {
                return self::busy();
            }
            if (!empty($result['error'])) {
                return RunResult::failure(RunResult::ERROR, 'rule_failed', 'Die Regel „' . $rule . '“ ist fehlgeschlagen; Details im Log-Kanal retention.', ['deleted' => [$rule => 0], 'rules' => self::ruleCounts([$rule => 0])]);
            }

            return RunResult::ok('Regel „' . $rule . '“: ' . (int) ($result['count'] ?? 0) . ' Einträge entfernt.', ['deleted' => [$rule => (int) ($result['count'] ?? 0)], 'rules' => self::ruleCounts([$rule => (int) ($result['count'] ?? 0)])]);
        }

        try {
            $result = $service->runIfFree();
        } catch (JobLockException $e) {
            return self::lockUnavailable($e->advice());
        }
        if ($result === null) {
            return self::busy();
        }
        $errors = (array) ($service->getLastRun()['errors'] ?? []);
        $data = ['deleted' => $result, 'total' => array_sum($result), 'rules' => self::ruleCounts($result)];
        if ($errors !== []) {
            return RunResult::failure(RunResult::ERROR, 'rule_failed', 'Fehlgeschlagen: ' . implode(', ', $errors) . '; die übrigen Regeln liefen (Details im Log-Kanal retention).', $data);
        }

        return RunResult::ok($data['total'] . ' Einträge entfernt.', $data);
    }

    /**
     * 4.4.6: Zähler als Liste. In `due` und `deleted` ist der Regelname der Schlüssel; Namen wie `password_resets` sehen für die
     * Schwärzung der Ausgabe wie Geheimnisse aus, statt der Zahl stand dort „[entfernt]“.
     *
     * @param array<string, int|null> $counts
     * @return list<array{rule: string, count: int|null}>
     */
    private static function ruleCounts(array $counts): array
    {
        return array_map(static fn (string $rule, ?int $count): array => ['rule' => $rule, 'count' => $count], array_map('strval', array_keys($counts)), array_values($counts));
    }

    private static function busy(): RunResult
    {
        return RunResult::failure(RunResult::BUSY, 'lock_active', JobLock::busyMessage('retention', 'Die Datenaufbewahrung'));
    }

    /**
     * Audit 4.3 CLI-07: Sperrdatei nicht anlegbar ist ein Fehler (Exit 1), kein „läuft bereits“ (Exit 75); kein Pfad.
     * OPS-01 (4.3.3): `$advice` aus der JobLockException nennt die Ursache (auch „für alle beschreibbar“).
     */
    private static function lockUnavailable(string $advice): RunResult
    {
        return RunResult::failure(RunResult::ERROR, JobLockException::CODE, 'Die Sperrdatei für die Datenaufbewahrung konnte nicht angelegt werden (Details im Log-Kanal retention). ' . $advice);
    }
}
