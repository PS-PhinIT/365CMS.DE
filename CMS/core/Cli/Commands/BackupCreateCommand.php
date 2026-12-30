<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use CMS\Ops\RunResult;
use CMS\Services\Backup\OffsiteBackupService;
use CMS\Services\BackupService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `backup:create` (4.3.0): Voll- oder Datenbanksicherung unter der Sperre `backup`, Vorprüfung `backup` (Speicher,
 * Schreibrechte, Update-Sperre). Ist Offsite eingeschaltet, kopiert der Hook `cms_backup_created` die Sicherung wie im
 * Admin. `--offsite` verlangt die Kopie ausdrücklich: Ist sie danach nicht hochgeladen, lädt der Befehl selbst hoch und
 * endet bei einem Fehler mit Exit 1, hält eine andere Sicherung die Sperre `backup`, mit Exit 75 (`lock_active`, seit
 * 4.3.2); die lokale Sicherung bleibt in beiden Fällen erhalten.
 */
final class BackupCreateCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Sicherung erstellen (voll oder nur Datenbank)';
    }

    public function options(): array
    {
        return [
            'type' => ['value' => true, 'choices' => ['full', 'database'], 'description' => 'Art der Sicherung, Standard full'],
            'offsite' => ['description' => 'danach auf das Offsite-Ziel kopieren, auch wenn das automatische Kopieren aus ist'],
        ];
    }

    public function writes(): bool
    {
        return true;
    }

    public function preflightProfile(): ?string
    {
        return 'backup';
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $type = $input->option('type', 'full');
        $service = BackupService::getInstance();
        $output->progress($type === 'full' ? 'Vollsicherung …' : 'Datenbanksicherung …');
        $created = $type === 'full' ? $service->createFullBackup() : $service->createStandaloneDatabaseBackup();
        if (empty($created['success'])) {
            $failed = RunResult::fromLegacy($created);

            return $failed->status === RunResult::BUSY || $failed->code !== 'failed'
                ? $failed
                : RunResult::failure(RunResult::ERROR, 'backup_failed', $failed->message);
        }

        $name = (string) ($created['name'] ?? '');
        $data = [
            'name' => $name,
            'type' => $type,
            'size_bytes' => (int) ($created['manifest']['size'] ?? 0),
            'encrypted' => isset($created['manifest']['encryption']),
            'offsite' => self::offsiteStatus($name),
        ];
        $warnings = array_values(array_map('strval', (array) ($created['warnings'] ?? [])));
        if (!$input->flag('offsite') || $data['offsite'] === 'uploaded') {
            return RunResult::ok($type === 'full' ? 'Vollsicherung erstellt.' : 'Datenbanksicherung erstellt.', $data, $warnings);
        }

        $output->progress('Offsite-Kopie …');
        $upload = self::uploadOffsite($name);
        $data['offsite'] = self::offsiteStatus($name);
        if (!empty($upload['success'])) {
            return RunResult::ok('Sicherung erstellt und offsite kopiert.', $data, $warnings);
        }

        // Audit 4.3 CLI-12: belegte Sperre `backup` ist „später erneut“ (Exit 75), kein Fehler der Kopie.
        $code = (string) ($upload['error_code'] ?? 'offsite_failed');
        $busy = $code === 'lock_active';

        return RunResult::failure(
            $busy ? RunResult::BUSY : RunResult::ERROR,
            $code,
            ($busy ? 'Sicherung erstellt, die Offsite-Kopie ist zurückgestellt: ' : 'Sicherung erstellt, die Offsite-Kopie ist fehlgeschlagen: ')
                . (string) ($upload['error'] ?? 'unbekannter Fehler') . ' Nachholen mit backup:offsite-retry.',
            $data
        );
    }

    /** Offsite-Stand einer Sicherung: `uploaded`, `pending`, `failed`, `deleted` oder `disabled` (nicht eingerichtet). */
    public static function offsiteStatus(string $name, ?array $map = null): string
    {
        try {
            $offsite = OffsiteBackupService::getInstance();
            $map ??= $offsite->statusMap();
            if (isset($map[$name]['status'])) {
                return (string) $map[$name]['status'];
            }

            return !empty($offsite->settings()['enabled']) ? 'pending' : 'disabled';
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    /** @return array{success: bool, error?: string, error_code?: string} */
    private static function uploadOffsite(string $name): array
    {
        $offsite = OffsiteBackupService::getInstance();
        if (!$offsite->isConfigured()) {
            return ['success' => false, 'error_code' => 'offsite_not_configured', 'error' => 'Das Offsite-Ziel ist nicht vollständig eingerichtet (Einstellungen → Backup-Einstellungen → Offsite).'];
        }
        try {
            $lock = JobLock::acquire('backup', 7200, 'cli:offsite');
        } catch (JobLockException $e) {
            // Audit 4.3 OPS-01 (4.3.3): Hinweis nennt die Ursache.
            return ['success' => false, 'error_code' => 'lock_unavailable', 'error' => 'Die Sperrdatei für Sicherungen konnte nicht angelegt werden. ' . $e->advice()];
        }
        if ($lock === null) {
            return ['success' => false, 'error_code' => 'lock_active', 'error' => JobLock::busyMessage('backup', 'Eine andere Sicherung')];
        }
        try {
            $result = $offsite->uploadBackup($name);
            if (!empty($result['success'])) {
                $offsite->applyRetention();
            }

            return $result;
        } finally {
            $lock->release();
        }
    }
}
