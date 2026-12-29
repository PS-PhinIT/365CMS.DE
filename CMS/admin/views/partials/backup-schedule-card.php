<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Karte „Zeitplan“ der Backup-Einstellungen (4.4.0, V44-07): Rhythmus, Aufbewahrung und Stand je Art.
 *
 * @var array<string, mixed> $bsData
 * @var callable(mixed): string $bsE
 * @var string $csrfToken
 */

use CMS\Services\Backup\BackupScheduleService;

$scData = (array) ($bsData['schedule'] ?? []);
$scTime = static fn (int $timestamp): string => $timestamp > 0 ? date('d.m.Y H:i', $timestamp) . ' Uhr' : '';
$scStatus = [
    'ok' => ['Erfolgreich', 'bg-green-lt text-green'],
    'running' => ['Läuft', 'bg-azure-lt text-azure'],
    'failed' => ['Fehlgeschlagen', 'bg-red-lt text-red'],
    'aborted' => ['Abgebrochen', 'bg-red-lt text-red'],
    'partial' => ['Dateien geprüft', 'bg-azure-lt text-azure'],
];
$scVerify = (array) ($scData['verify'] ?? []);
?>
<form method="post" action="/admin/backup-settings" class="card mb-4" id="backup-schedule">
    <input type="hidden" name="csrf_token" value="<?= $bsE($csrfToken) ?>">
    <input type="hidden" name="action" value="save_schedule">
    <div class="card-header"><h3 class="card-title">Zeitplan</h3></div>
    <div class="card-body">
        <p class="form-hint mt-0">Der stündliche Cron startet eine Sicherung beim ersten Lauf nach der gewählten Uhrzeit, prüft sie und räumt danach alte geplante Sicherungen auf. Verpasste Termine holt er einmal nach. Von Hand erstellte Sicherungen löscht der Zeitplan nie.</p>
        <?php foreach ((array) ($scData['plans'] ?? []) as $scType => $scPlan): ?>
            <?php $scId = 'bsPlan-' . $bsE($scType) . '-'; $scName = $bsE($scType) . '_'; ?>
            <fieldset class="mb-4">
                <legend class="h4"><?= $bsE($scPlan['label']) ?></legend>
                <div class="row g-3">
                    <div class="col-sm-6 col-md-3">
                        <label class="form-label" for="<?= $scId ?>frequency">Rhythmus</label>
                        <select class="form-select" id="<?= $scId ?>frequency" name="<?= $scName ?>frequency">
                            <?php foreach (BackupScheduleService::FREQUENCIES as $scValue => $scLabel): ?>
                                <option value="<?= $bsE($scValue) ?>"<?= $scPlan['frequency'] === $scValue ? ' selected' : '' ?>><?= $bsE($scLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <label class="form-label" for="<?= $scId ?>time">Uhrzeit</label>
                        <input type="time" class="form-control" id="<?= $scId ?>time" name="<?= $scName ?>time" required value="<?= $bsE($scPlan['time']) ?>">
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <label class="form-label" for="<?= $scId ?>weekday">Wochentag <span class="text-secondary">(wöchentlich)</span></label>
                        <select class="form-select" id="<?= $scId ?>weekday" name="<?= $scName ?>weekday">
                            <?php foreach (BackupScheduleService::WEEKDAYS as $scValue => $scLabel): ?>
                                <option value="<?= $scValue ?>"<?= (int) $scPlan['weekday'] === $scValue ? ' selected' : '' ?>><?= $bsE($scLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <label class="form-label" for="<?= $scId ?>day">Tag <span class="text-secondary">(monatlich)</span></label>
                        <input type="number" class="form-control" id="<?= $scId ?>day" name="<?= $scName ?>day" min="1" max="31" required value="<?= (int) $scPlan['day'] ?>">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="<?= $scId ?>keep_last">Behalten: letzte</label>
                        <div class="input-group">
                            <input type="number" class="form-control" id="<?= $scId ?>keep_last" name="<?= $scName ?>keep_last" min="0" max="365" required value="<?= (int) $scPlan['keep_last'] ?>">
                            <span class="input-group-text">Sicherungen</span>
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="<?= $scId ?>keep_days">und nicht älter als</label>
                        <div class="input-group">
                            <input type="number" class="form-control" id="<?= $scId ?>keep_days" name="<?= $scName ?>keep_days" min="0" max="3650" required value="<?= (int) $scPlan['keep_days'] ?>">
                            <span class="input-group-text">Tage</span>
                        </div>
                    </div>
                </div>
                <div class="mt-2 small">
                    <?php if (isset($scStatus[$scPlan['status']])): ?>
                        <span class="badge <?= $bsE($scStatus[$scPlan['status']][1]) ?>"><?= $bsE($scStatus[$scPlan['status']][0]) ?></span>
                        Letzter Lauf: <?= $bsE($scTime($scPlan['attempt_at'])) ?>.
                        <?php if ($scPlan['status'] !== 'ok' && $scPlan['success_at'] > 0): ?>Zuletzt erfolgreich: <?= $bsE($scTime($scPlan['success_at'])) ?>.<?php endif; ?>
                    <?php else: ?>
                        Noch nicht gelaufen.
                    <?php endif; ?>
                    <?php if ($scPlan['next_at'] !== null): ?>
                        <?= $scPlan['pending'] ? 'Ein Termin ist fällig und startet mit dem nächsten Lauf.' : 'Nächster Lauf: ab ' . $bsE($scTime((int) $scPlan['next_at'])) . '.' ?>
                    <?php endif; ?>
                    <?php if ($scPlan['status'] === 'aborted'): ?>
                        <div class="text-danger mt-1">Der Lauf endete ohne Ergebnis, oft wegen eines Zeitlimits des Webservers. Abhilfe: Sicherungen über die Konsole ausführen.</div>
                    <?php elseif ($scPlan['error'] !== ''): ?>
                        <div class="text-danger mt-1"><?= $bsE($scPlan['error']) ?></div>
                    <?php endif; ?>
                </div>
            </fieldset>
        <?php endforeach; ?>
        <div class="form-hint mb-3">0 = Grenze aus. Die jüngste geprüfte Sicherung bleibt immer erhalten.</div>
        <label class="form-check">
            <input type="checkbox" class="form-check-input" name="verify_weekly" value="1"<?= !empty($scData['verify_weekly']) ? ' checked' : '' ?>>
            <span class="form-check-label">Einmal pro Woche probeweise wiederherstellen (in eine temporäre Datenbank)</span>
        </label>
        <?php if (isset($scStatus[$scVerify['status'] ?? ''])): ?>
            <div class="small mb-2">
                <span class="badge <?= $bsE($scStatus[$scVerify['status']][1]) ?>"><?= $bsE($scStatus[$scVerify['status']][0]) ?></span>
                Letzte Prüfung: <?= $bsE($scTime((int) $scVerify['attempt_at'])) ?>, <?= $bsE($scVerify['name']) ?>.
                <?php if ($scVerify['status'] === 'partial'): ?>Für die Probe-Wiederherstellung fehlt dem Datenbankbenutzer das Recht CREATE DATABASE.<?php endif; ?>
                <?php if (($scVerify['error'] ?? '') !== ''): ?><div class="text-danger mt-1"><?= $bsE($scVerify['error']) ?></div><?php endif; ?>
            </div>
        <?php endif; ?>
        <label class="form-check mb-0">
            <input type="checkbox" class="form-check-input" name="full_cli_only" value="1"<?= !empty($scData['full_cli_only']) ? ' checked' : '' ?>>
            <span class="form-check-label">Vollsicherung nur über die Konsole starten</span>
            <span class="form-check-description">Empfohlen bei vielen Uploads: Ein Cron über eine Webadresse kann am Zeitlimit abbrechen. Dafür stündlich <code>php cli.php backup:run-due</code> als Benutzer des Webservers in der Crontab eintragen.</span>
        </label>
    </div>
    <div class="card-footer">
        <button type="submit" class="btn btn-primary"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Zeitplan speichern</button>
    </div>
</form>
