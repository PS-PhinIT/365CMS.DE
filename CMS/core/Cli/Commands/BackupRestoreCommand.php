<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Database;
use CMS\DatabaseUpdateRunner;
use CMS\Ops\JobLock;
use CMS\Ops\RunResult;
use CMS\Services\AdminToolbarService;
use CMS\Services\Backup\RestoreJournal;
use CMS\Services\BackupService;
use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `backup:restore` (4.3.0, W2.4, D43-08): Sicherung einspielen wie *Werkzeuge → Backups → Wiederherstellen*, als
 * Notfallweg, wenn das Web nicht mehr läuft.
 *
 * Ablauf: Sperren `backup` und `schema` prüfen (belegt: Exit 75, Wartungsmodus unberührt; seit 4.3.2, `schema` seit
 * 4.3.3), Wartungsmodus an, `BackupService::restoreBackup()` (Sperren `backup` und `schema`, Prüfsummen und Entschlüsselung vor jeder
 * Änderung, Rollback-Snapshot, automatischer Rückfall bei gescheitertem Import), danach den Wartungsmodus auf den Stand
 * vor dem Befehl setzen. Der Import überschreibt `cms_settings` und damit auch den Schalter selbst; deshalb wird er
 * nach dem Lauf ausdrücklich geschrieben. Ist der Bestand nach einem Fehler unklar, bleibt die Wartung an.
 */
final class BackupRestoreCommand extends AbstractCommand
{
    /** @var \Closure(bool): bool */
    private \Closure $maintenance;

    /** @param ?\Closure(bool): bool $maintenance Wartungsmodus setzen (Tests); Standard `AdminToolbarService` */
    public function __construct(?\Closure $maintenance = null)
    {
        $this->maintenance = $maintenance ?? static fn (bool $on): bool => !empty(AdminToolbarService::getInstance()->setMaintenance($on, 0)['success']);
    }

    public function description(): string
    {
        return 'Sicherung wiederherstellen (vorher Rollback-Snapshot, währenddessen Wartungsmodus)';
    }

    public function arguments(): array
    {
        return ['name' => ['required' => true, 'description' => 'Name der Sicherung (backup:list)']];
    }

    public function options(): array
    {
        return [
            'keep-maintenance' => ['description' => 'Wartungsmodus danach eingeschaltet lassen (zum Prüfen vor der Freigabe)'],
            'allow-newer' => ['description' => 'auch eine Sicherung einer neueren Core-Version einspielen (danach meist Downgrade-Sperre)'],
        ];
    }

    public function destructive(): bool
    {
        return true;
    }

    public function preflightProfile(): ?string
    {
        return 'backup';
    }

    public function auditMetadata(RunResult $result): array
    {
        $metadata = [];
        foreach (['name', 'rollback_backup', 'restored_database', 'restored_files', 'restored_private', 'maintenance'] as $key) {
            if (isset($result->data[$key]) && is_scalar($result->data[$key])) {
                $metadata[$key] = $result->data[$key];
            }
        }

        return $metadata;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $name = BackupVerifyCommand::backupName($input);
        $service = BackupService::getInstance();
        $record = $service->getBackupRecord($name);
        if ($record === null) {
            return RunResult::failure(RunResult::ERROR, 'backup_not_found', 'Sicherung „' . $name . '“ wurde nicht gefunden (backup:list zeigt die vorhandenen).', ['name' => $name]);
        }
        $backupVersion = (string) ($record['cms_version'] ?? '');
        if ($backupVersion !== '' && version_compare($backupVersion, Version::CURRENT, '>') && !$input->flag('allow-newer')) {
            return RunResult::failure(RunResult::BLOCKED, 'backup_newer', 'Die Sicherung stammt von ' . $backupVersion . ', installiert ist ' . Version::CURRENT
                . '. Erst den Core aktualisieren oder bewusst --allow-newer setzen.', ['name' => $name, 'cms_version' => $backupVersion]);
        }

        $wasOn = AdminToolbarService::maintenanceActive();
        $keep = $input->flag('keep-maintenance');
        // Audit 4.3 CLI-09: belegte Sperre vor dem Wartungsmodus erkennen (kein Ein/Aus, kein Audit, kein Cache-Leeren).
        // Verbindlich nimmt die Sperre weiter restoreBackup(); im Wettlauf greift der Weg über failed().
        // Audit 4.3 F7-1 (4.3.3): ebenso ein laufendes Datenbank-Update (Sperre `schema`).
        foreach (['backup' => 'Ein Backup oder eine Wiederherstellung', 'schema' => 'Ein Datenbank-Update'] as $lockName => $what) {
            if (JobLock::isHeld($lockName)) {
                return RunResult::failure(RunResult::BUSY, 'lock_active', JobLock::busyMessage($lockName, $what), ['name' => $name, 'maintenance' => $wasOn, 'lock' => $lockName]);
            }
        }
        // 4.4.6: Nach einem abgebrochenen Import kann `settings` fehlen; die Website sperrt dann der Merker.
        $interrupted = RestoreJournal::read() !== null;
        if (!$wasOn && !($this->maintenance)(true) && !$interrupted) {
            return RunResult::failure(RunResult::ERROR, 'maintenance_failed', 'Der Wartungsmodus ließ sich nicht einschalten; nichts wiederhergestellt.', ['name' => $name]);
        }
        $output->progress('Wartungsmodus an, stelle „' . $name . '“ wieder her …');

        try {
            $restored = $service->restoreBackup($name);
        } catch (\Throwable $e) {
            return $this->failed($name, $e, $wasOn, $keep);
        }

        $maintenance = $wasOn || $keep;
        $warnings = [];
        if (!($this->maintenance)($maintenance)) {
            $warnings[] = 'Der Wartungsmodus ließ sich nach der Wiederherstellung nicht ' . ($maintenance ? 'einschalten' : 'ausschalten') . ' (maintenance:' . ($maintenance ? 'on' : 'off') . ').';
        }
        if ($interrupted && $wasOn && !$keep) {
            $warnings[] = 'Der Wartungsmodus war nach dem abgebrochenen Lauf noch an und bleibt an (ausschalten: maintenance:off).';
        }
        array_push($warnings, ...self::schemaWarnings(), ...array_map('strval', (array) ($restored['warnings'] ?? [])));
        // 4.3.6 (INJECT-01): Tabellen anderer Installationen aus älteren Sicherungen bleiben unverändert.
        $skipped = array_map('strval', (array) ($restored['skipped_tables'] ?? []));
        if ($skipped !== []) {
            $warnings[] = count($skipped) . ' Tabelle(n) ohne das Präfix dieser Installation bzw. fremde Anweisung(en) nicht eingespielt: '
                . implode(', ', array_slice($skipped, 0, 10)) . (count($skipped) > 10 ? ', …' : '') . '.';
        }

        return RunResult::ok(
            'Sicherung „' . $name . '“ wiederhergestellt; Rollback-Snapshot: ' . (string) ($restored['rollback_backup'] ?? '') . '.',
            [
                'name' => $name,
                'restored_database' => !empty($restored['restored_database']),
                'restored_files' => !empty($restored['restored_files']),
                'restored_private' => !empty($restored['restored_private']),
                'rollback_backup' => (string) ($restored['rollback_backup'] ?? ''),
                'skipped_tables' => $skipped,
                'maintenance' => $maintenance,
            ],
            $warnings
        );
    }

    /**
     * Fehlschlag von `restoreBackup()` als Laufergebnis; setzt den Wartungsmodus zurück, wenn der Bestand unverändert
     * ist (vor jeder Änderung abgebrochen oder zurückgespielt), sonst bleibt er an. Das Protokoll im Kanal `cli`
     * schreibt die Konsole für jeden Fehlschlag selbst.
     */
    private function failed(string $name, \Throwable $e, bool $wasOn, bool $keep): RunResult
    {
        $code = $e instanceof \RuntimeException ? (int) $e->getCode() : 0;
        [$status, $errorCode, $unchanged] = self::classify($code);
        $maintenance = $unchanged ? ($wasOn || $keep) : true;
        if ($unchanged && !$maintenance) {
            ($this->maintenance)(false);
        } elseif (!$unchanged) {
            // Nach einem halben oder gescheiterten Rückfall kann der Import den Schalter überschrieben haben.
            ($this->maintenance)(true);
        }
        $message = $e instanceof \RuntimeException ? $e->getMessage() : 'Die Wiederherstellung ist fehlgeschlagen (' . $e::class . ').';
        if (!$unchanged) {
            $message .= ' Der Wartungsmodus bleibt an.';
        }

        return RunResult::failure($status, $errorCode, $message, ['name' => $name, 'maintenance' => $maintenance]);
    }

    /**
     * Code der Ausnahme → [Status, Fehlercode, Bestand unverändert].
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    public static function classify(int $code): array
    {
        return match ($code) {
            BackupService::RESTORE_LOCK_ACTIVE => [RunResult::BUSY, 'lock_active', true],
            BackupService::RESTORE_LOCK_UNAVAILABLE => [RunResult::ERROR, 'lock_unavailable', true],
            BackupService::RESTORE_ROLLED_BACK => [RunResult::ERROR, 'restore_rolled_back', true],
            BackupService::RESTORE_ROLLBACK_FAILED => [RunResult::ERROR, 'rollback_failed', false],
            BackupService::RESTORE_FILES_FAILED => [RunResult::ERROR, 'files_restore_failed', false],
            default => [RunResult::ERROR, 'restore_rejected', true],
        };
    }

    /** @return list<string> */
    private static function schemaWarnings(): array
    {
        try {
            [, $warnings] = SchemaStatusCommand::describe((new DatabaseUpdateRunner(Database::instance()))->getStatus());
        } catch (\Throwable) {
            return ['Der Stand des Datenbankschemas ließ sich nach der Wiederherstellung nicht lesen (schema:status).'];
        }

        return $warnings;
    }
}
