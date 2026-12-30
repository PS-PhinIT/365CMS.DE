<?php
declare(strict_types=1);

if (!defined('ABSPATH')) exit;
if (!defined('CMS_ADMIN_SYSTEM_VIEW')) exit;

$server = (array) ($data['server'] ?? []);
$servers = (array) ($data['servers'] ?? []);
$overview = (array) ($data['overview'] ?? []);
$summary = (array) ($overview['summary'] ?? []);
$webconfig = is_array($overview['webconfig'] ?? null) ? $overview['webconfig'] : null;
$live = is_array($data['live'] ?? null) ? $data['live'] : null;
$snippet = (string) ($data['snippet'] ?? '');
$backups = (array) ($data['backups'] ?? []);
$hoster = (array) ($data['hoster'] ?? []);
$hosters = (array) ($data['hosters'] ?? []);
$currentHoster = is_array($hosters[$hoster['key'] ?? ''] ?? null) ? $hosters[$hoster['key']] : null;
$usesHtaccess = !empty($server['htaccess']);

$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$token = '<input type="hidden" name="csrf_token" value="' . $e($csrfToken ?? '') . '">';
$formatTime = static fn (int $time): string => $time > 0 ? date('d.m.Y H:i', $time) : '–';
$states = [
    'ok' => ['Ja', 'bg-green-lt text-green', 'in Ordnung'],
    'warning' => ['Ja', 'bg-yellow-lt text-yellow', 'mit Hinweisen'],
    'error' => ['Ja', 'bg-red-lt text-red', 'mit Fehlern'],
    'missing' => ['Nein', 'bg-red-lt text-red', 'fehlt'],
    'absent' => ['Nicht nötig', 'bg-secondary-lt text-secondary', 'Ordner nicht vorhanden'],
    'outside' => ['Nicht nötig', 'bg-green-lt text-green', 'außerhalb des Webroots'],
];
$severities = ['error' => ['Fehler', 'bg-red-lt text-red'], 'warning' => ['Hinweis', 'bg-yellow-lt text-yellow'], 'info' => ['Info', 'bg-blue-lt text-blue']];
$reasons = ['fix' => 'Automatisch behoben', 'create' => 'Datei angelegt', 'reset' => 'Zurückgesetzt', 'restore' => 'Wiederherstellung'];

/** Zeile einer .htaccess samt Meldungen */
$renderFile = static function (array $file) use ($e, $token, $states, $severities, $usesHtaccess): void {
    $state = $states[$file['state']] ?? $states['ok'];
    $issues = (array) ($file['issues'] ?? []);
    ?>
    <tr>
        <td><code><?php echo $e($file['label']); ?></code><div class="text-secondary small"><?php echo $e($file['purpose']); ?></div></td>
        <td><span class="badge <?php echo $state[1]; ?>"><?php echo $e($state[0]); ?></span></td>
        <td><?php echo $e($state[2]); ?><?php if (!empty($file['pristine'])): ?><div class="text-secondary small">Auslieferungsstand</div><?php endif; ?></td>
        <td class="text-end">
            <?php if ($usesHtaccess && !empty($file['fixable'])): ?>
                <form method="post" class="d-inline">
                    <?php echo $token; ?>
                    <input type="hidden" name="action" value="fix"><input type="hidden" name="file" value="<?php echo $e($file['key']); ?>">
                    <button type="submit" class="btn btn-sm btn-primary"><?php echo $file['state'] === 'missing' ? 'Anlegen' : 'Automatisch beheben'; ?></button>
                </form>
            <?php endif; ?>
            <?php if ($usesHtaccess && $file['wanted'] === 'wanted' && ($file['key'] === 'root' || in_array($file['state'], ['warning', 'error'], true)) && $file['state'] !== 'missing' && empty($file['pristine']) && !empty($file['writable']) && $file['area'] !== 'uploads'): ?>
                <form method="post" class="d-inline" data-confirm-title="Auf Auslieferungsstand zurücksetzen" data-confirm-message="<?php echo $e($file['label'] . '.htaccess durch die Fassung des CMS ersetzen? Eigene Regeln entfallen, eine Sicherung bleibt erhalten.'); ?>" data-confirm-text="Zurücksetzen" data-confirm-class="btn-warning" data-confirm-status-class="bg-warning">
                    <?php echo $token; ?>
                    <input type="hidden" name="action" value="reset"><input type="hidden" name="file" value="<?php echo $e($file['key']); ?>">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Zurücksetzen</button>
                </form>
            <?php endif; ?>
            <?php if (in_array($file['state'], ['missing', 'error', 'warning'], true) && empty($file['writable'])): ?><span class="text-danger small">nicht beschreibbar</span><?php endif; ?>
        </td>
    </tr>
    <?php if ($issues !== []): ?>
    <tr>
        <td colspan="4" class="pt-0 text-wrap">
            <ul class="list-unstyled mb-0">
                <?php foreach ($issues as $issue): $severity = $severities[$issue['severity']] ?? $severities['info']; ?>
                    <li class="mb-1"><span class="badge <?php echo $severity[1]; ?>"><?php echo $severity[0]; ?></span>
                        <?php if ((int) $issue['line'] > 0): ?><strong>Zeile <?php echo (int) $issue['line']; ?>:</strong><?php endif; ?>
                        <?php echo $e($issue['message']); ?>
                        <?php if ($issue['fix'] !== ''): ?><span class="text-secondary">Lösung: <?php echo $e($issue['fix']); ?>.</span><?php elseif ($issue['severity'] !== 'info'): ?><span class="text-secondary">Bitte von Hand korrigieren.</span><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </td>
    </tr>
    <?php endif;
};
?>
<div class="page-header d-print-none admin-redesign-header"><div class="container-xl"><div class="row g-2 align-items-center">
    <div class="col"><div class="page-pretitle">Diagnose</div><h1 class="page-title">Webserver &amp; .htaccess</h1><div class="text-secondary mt-1">Schutz- und Weiterleitungsregeln prüfen, fehlende Dateien anlegen und Fehler beheben.</div></div>
    <div class="col-auto d-flex gap-2">
        <form method="post"><?php echo $token; ?><input type="hidden" name="action" value="live_check"><button type="submit" class="btn btn-outline-primary">Live-Prüfung starten</button></form>
        <?php if ((int) ($summary['fixable'] ?? 0) > 0): ?>
            <form method="post" data-confirm-title="Alles automatisch beheben" data-confirm-message="Alle automatisch lösbaren Fehler beheben? Vorher wird jede Datei gesichert." data-confirm-text="Beheben" data-confirm-class="btn-primary" data-confirm-status-class="bg-primary"><?php echo $token; ?><input type="hidden" name="action" value="fix_all"><button type="submit" class="btn btn-primary">Alles automatisch beheben</button></form>
        <?php endif; ?>
    </div>
</div></div></div>
<div class="page-body admin-redesign-page"><div class="container-xl admin-redesign-shell">
    <?php $alertData = is_array($alert ?? null) ? $alert : []; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
    <?php require __DIR__ . '/subnav.php'; ?>

    <div class="row row-deck row-cards mb-4">
        <div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body"><div class="subheader">Webserver</div><div class="h2 mb-0"><?php echo $e($server['label'] ?? ''); ?></div><div class="text-secondary small"><?php echo ($server['manual'] ?? '') !== '' ? 'von Hand gewählt' : (($server['key'] ?? '') !== '' ? 'automatisch erkannt' : 'bitte unten wählen'); ?></div></div></div></div>
        <div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body"><div class="subheader">Fehlende Dateien</div><div class="h2 mb-0 <?php echo (int) ($summary['missing'] ?? 0) > 0 ? 'text-danger' : 'text-success'; ?>"><?php echo (int) ($summary['missing'] ?? 0); ?></div></div></div></div>
        <div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body"><div class="subheader">Fehler</div><div class="h2 mb-0 <?php echo (int) ($summary['errors'] ?? 0) > 0 ? 'text-danger' : 'text-success'; ?>"><?php echo (int) ($summary['errors'] ?? 0); ?></div></div></div></div>
        <div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body"><div class="subheader">Hinweise</div><div class="h2 mb-0"><?php echo (int) ($summary['warnings'] ?? 0); ?></div></div></div></div>
    </div>

    <div class="row row-cards mb-4">
        <div class="col-lg-6"><div class="card h-100">
            <div class="card-header"><h2 class="card-title">Webserver</h2></div>
            <div class="card-body">
                <form method="post" class="mb-3"><?php echo $token; ?><input type="hidden" name="action" value="save_server">
                    <label class="form-label" for="fld-webserver">Regeln prüfen für</label>
                    <div class="input-group">
                        <select class="form-select" id="fld-webserver" name="server">
                            <option value="">Automatisch<?php echo $e(isset($servers[$server['detected'] ?? '']) ? ' (erkannt: ' . $servers[$server['detected']]['label'] . ')' : ' (nicht erkannt)'); ?></option>
                            <?php foreach ($servers as $key => $entry): ?><option value="<?php echo $e($key); ?>"<?php echo ($server['manual'] ?? '') === $key ? ' selected' : ''; ?>><?php echo $e($entry['label']); ?></option><?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-primary">Speichern</button>
                    </div>
                    <div class="form-hint">Kennung des Servers: <?php echo $e($server['source'] ?? ''); ?></div>
                </form>
                <div class="alert alert-info mb-0"><?php echo $e($server['note'] ?? ''); ?></div>
            </div>
        </div></div>
        <div class="col-lg-6"><div class="card h-100">
            <div class="card-header"><h2 class="card-title">Live-Prüfung</h2></div>
            <div class="card-body">
                <?php if ($live === null): ?>
                    <p class="text-secondary mb-0">Noch nicht ausgeführt. Die Live-Prüfung legt kurz eine Testdatei in jeden geschützten Ordner und ruft sie über die Adresse der Website ab. So zeigt sich, ob die Regeln auf diesem Webserver wirklich greifen.</p>
                <?php else: ?>
                    <p><?php echo $e($live['message']); ?></p>
                    <?php foreach ((array) ($live['rows'] ?? []) as $row): ?>
                        <div class="d-flex justify-content-between mb-1"><code><?php echo $e($row['label'] ?? ''); ?></code><span class="badge <?php echo ['open' => 'bg-red-lt text-red', 'blocked' => 'bg-green-lt text-green'][$row['state'] ?? ''] ?? 'bg-secondary-lt text-secondary'; ?>"><?php echo $e($row['text'] ?? ''); ?></span></div>
                    <?php endforeach; ?>
                    <div class="text-secondary small mt-2">Stand <?php echo $e($formatTime((int) $live['time'])); ?><?php echo ($live['server'] ?? '') !== '' ? $e(' · Antwort von: ' . $live['server']) : ''; ?></div>
                <?php endif; ?>
            </div>
        </div></div>
    </div>

    <?php if ($webconfig !== null): $state = $states[$webconfig['state']] ?? $states['ok']; ?>
    <div class="card mb-4">
        <div class="card-header"><h2 class="card-title">web.config (IIS)</h2>
            <?php if (!empty($webconfig['fixable'])): ?><div class="card-actions"><form method="post"><?php echo $token; ?><input type="hidden" name="action" value="fix"><input type="hidden" name="file" value="webconfig"><button type="submit" class="btn btn-primary btn-sm"><?php echo $webconfig['state'] === 'missing' ? 'Anlegen' : 'Automatisch beheben'; ?></button></form></div><?php endif; ?>
        </div>
        <div class="card-body">
            <p><span class="badge <?php echo $state[1]; ?>"><?php echo $e($state[0]); ?></span> web.config im Hauptordner: <?php echo $e($state[2]); ?>. Sie schützt auch alle Unterordner.</p>
            <ul class="mb-0"><?php foreach ((array) $webconfig['issues'] as $issue): ?><li><?php echo $e($issue['message']); ?></li><?php endforeach; ?></ul>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($snippet !== ''): ?>
    <div class="card mb-4">
        <div class="card-header"><h2 class="card-title">Regeln für <?php echo $e($server['label'] ?? ''); ?></h2></div>
        <div class="card-body">
            <label class="form-label" for="fld-snippet"><?php echo $webconfig !== null ? 'Vollständige web.config zum Kopieren, falls das Anlegen nicht möglich ist' : 'In die Server-Konfiguration übernehmen, danach die Live-Prüfung starten'; ?></label>
            <textarea class="form-control font-monospace" id="fld-snippet" rows="14" readonly spellcheck="false" wrap="off"><?php echo $e($snippet); ?></textarea>
        </div>
    </div>
    <?php endif; ?>

    <div class="card mb-4">
        <div class="card-header"><h2 class="card-title">Ordner mit eigener .htaccess</h2></div>
        <?php if (!$usesHtaccess): ?><div class="card-body pb-0"><div class="alert alert-info mb-0"><?php echo $e($server['label'] ?? ''); ?> wertet diese Dateien nicht aus. Die Liste zeigt nur, was vorhanden ist.</div></div><?php endif; ?>
        <div class="table-responsive"><table class="table table-vcenter card-table">
            <thead><tr><th>Ordner</th><th>Vorhanden</th><th>Zustand</th><th><span class="visually-hidden">Aktionen</span></th></tr></thead>
            <tbody><?php foreach ((array) ($overview['files'] ?? []) as $file) { $renderFile($file); } ?></tbody>
        </table></div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="card-title">Ordner, die der Hauptordner mitschützt</h2></div>
        <div class="table-responsive"><table class="table table-vcenter card-table">
            <thead><tr><th>Ordner</th><th>Eigene .htaccess</th><th>Sperre im Hauptordner</th></tr></thead>
            <tbody><?php foreach ((array) ($overview['covered'] ?? []) as $folder): ?>
                <tr><td><code><?php echo $e($folder['label']); ?></code><div class="text-secondary small"><?php echo $e($folder['purpose']); ?></div></td>
                    <td><?php echo $folder['own'] ? 'Ja' : 'Nein, nicht nötig'; ?></td>
                    <td><?php if (!$usesHtaccess && $webconfig === null): ?><span class="badge bg-secondary-lt text-secondary">siehe Live-Prüfung</span><?php else: ?><span class="badge <?php echo $folder['protected'] ? 'bg-green-lt text-green' : 'bg-red-lt text-red'; ?>"><?php echo $folder['protected'] ? 'Ja' : 'Fehlt'; ?></span><?php endif; ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </div>

    <?php if (($overview['extra'] ?? []) !== [] || !empty($overview['truncated'])): ?>
    <div class="card mb-4">
        <div class="card-header"><h2 class="card-title">Weitere gefundene .htaccess-Dateien</h2></div>
        <?php if (!empty($overview['truncated'])): ?><div class="card-body pb-0"><div class="alert alert-warning mb-0">Die Website hat sehr viele Ordner. Die Suche wurde nach zwei Sekunden beendet, die Liste ist unvollständig.</div></div><?php endif; ?>
        <div class="table-responsive"><table class="table table-vcenter card-table">
            <thead><tr><th>Ordner</th><th>Vorhanden</th><th>Zustand</th><th><span class="visually-hidden">Aktionen</span></th></tr></thead>
            <tbody><?php foreach ((array) $overview['extra'] as $file) { $renderFile($file); } ?></tbody>
        </table></div>
    </div>
    <?php endif; ?>

    <div class="card mb-4" id="hoster">
        <div class="card-header"><h2 class="card-title">Tipps für den Hoster</h2></div>
        <div class="card-body">
            <form method="post" class="mb-3"><?php echo $token; ?><input type="hidden" name="action" value="save_hoster">
                <label class="form-label" for="fld-hoster">Hoster</label>
                <div class="input-group">
                    <select class="form-select" id="fld-hoster" name="hoster">
                        <option value="">Bitte wählen</option>
                        <?php foreach ($hosters as $key => $entry): ?><option value="<?php echo $e($key); ?>"<?php echo ($hoster['key'] ?? '') === $key ? ' selected' : ''; ?>><?php echo $e($entry['name']); ?></option><?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-primary">Tipps anzeigen</button>
                </div>
                <?php if (!empty($hoster['guessed'])): ?><div class="form-hint">Vorschlag anhand der Dateien im Webspace.</div><?php endif; ?>
            </form>
            <?php if ($currentHoster !== null): ?>
                <h3 class="h4"><?php echo $e($currentHoster['name'] . ' · ' . $currentHoster['panel']); ?></h3>
                <?php if ($currentHoster['server'] !== ''): ?><p class="text-secondary">Webserver laut Anbieter: <?php echo $e($currentHoster['server']); ?></p><?php endif; ?>
                <ul class="mb-3"><?php foreach ($currentHoster['tips'] as $tip): ?>
                    <li class="mb-2"><strong><?php echo $e($tip['title']); ?>:</strong> <?php echo $e($tip['text']); ?> <a href="<?php echo $e($tip['source']); ?>" target="_blank" rel="noopener noreferrer">Hilfeseite</a></li>
                <?php endforeach; ?></ul>
            <?php endif; ?>
            <h3 class="h4">Für jeden Hoster</h3>
            <ul class="mb-0"><?php foreach ((array) ($data['hoster_general'] ?? []) as $tip): ?><li class="mb-1"><strong><?php echo $e($tip['title']); ?>:</strong> <?php echo $e($tip['text']); ?></li><?php endforeach; ?></ul>
            <?php if ($currentHoster !== null): ?><div class="text-secondary small mt-3">Stand der Angaben: <?php echo $e($data['hoster_reviewed'] ?? ''); ?>. Menüs und Tarife können sich ändern, maßgeblich ist die verlinkte Hilfeseite.</div><?php endif; ?>
        </div>
    </div>

    <?php if ($backups !== []): ?>
    <div class="card mb-4">
        <div class="card-header"><h2 class="card-title">Sicherungen</h2></div>
        <div class="table-responsive"><table class="table table-vcenter card-table">
            <thead><tr><th>Zeitpunkt</th><th>Datei</th><th>Anlass</th><th><span class="visually-hidden">Aktionen</span></th></tr></thead>
            <tbody><?php foreach ($backups as $backup): ?>
                <tr><td><?php echo $e($formatTime((int) $backup['created'])); ?></td><td><code><?php echo $e($backup['file']); ?></code></td><td><?php echo $e($reasons[$backup['reason']] ?? $backup['reason']); ?><?php if (!$backup['existed']): ?><div class="text-secondary small">Die Datei gab es vorher nicht</div><?php endif; ?></td>
                    <td class="text-end"><form method="post" data-confirm-title="Stand wiederherstellen" data-confirm-message="<?php echo $e($backup['existed'] ? $backup['file'] . ' auf den Stand vor dieser Änderung zurücksetzen?' : $backup['file'] . ' wieder entfernen? Vor dieser Änderung gab es die Datei nicht.'); ?>" data-confirm-text="Wiederherstellen" data-confirm-class="btn-warning" data-confirm-status-class="bg-warning"><?php echo $token; ?><input type="hidden" name="action" value="restore"><input type="hidden" name="backup" value="<?php echo $e($backup['id']); ?>"><button type="submit" class="btn btn-sm btn-outline-secondary">Wiederherstellen</button></form></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </div>
    <?php endif; ?>
</div></div>
