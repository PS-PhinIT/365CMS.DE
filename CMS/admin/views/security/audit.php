<?php
declare(strict_types=1);
if (!defined('ABSPATH')) exit;

/** @var array $data */
$d        = $data ?? [];
$checks   = $d['checks'] ?? [];
$stats    = $d['stats'] ?? [];
$auditLog = $d['audit_log'] ?? [];

$statusIcon = [
    'ok'       => '<svg xmlns="http://www.w3.org/2000/svg" class="icon text-success" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M5 12l5 5l10 -10"/></svg>',
    'warning'  => '<svg xmlns="http://www.w3.org/2000/svg" class="icon text-warning" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 9v2m0 4v.01"/><path d="M5 19h14a2 2 0 0 0 1.84 -2.75l-7.1 -12.25a2 2 0 0 0 -3.5 0l-7.1 12.25a2 2 0 0 0 1.75 2.75"/></svg>',
    'critical' => '<svg xmlns="http://www.w3.org/2000/svg" class="icon text-danger" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 12m-9 0a9 9 0 1 0 18 0a9 9 0 1 0 -18 0"/><path d="M12 9v4"/><path d="M12 16v.01"/></svg>',
];
$statusBadge = ['ok' => 'bg-success', 'warning' => 'bg-warning', 'critical' => 'bg-danger'];
?>

<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="row g-2 align-items-center">
            <div class="col">
                <div class="page-pretitle">Sicherheit</div>
                <h1 class="page-title">Sicherheits-Audit</h1>
            </div>
        </div>
    </div>
</div>

<div class="page-body admin-redesign-page">
    <div class="container-xl admin-redesign-shell">

<?php if (!empty($alert)): ?>
    <?php
    $alertData = is_array($alert ?? null) ? $alert : [];
    require dirname(__DIR__) . '/partials/flash-alert.php';
    ?>
<?php endif; ?>

<div class="card admin-redesign-toolbar-card">
    <div class="card-body d-flex flex-wrap justify-content-between align-items-start gap-3">
        <div class="admin-redesign-info-box flex-fill">
            <p class="admin-redesign-info-box__title">Audit-Fokus</p>
            <p class="admin-redesign-info-box__text">Prüfungen priorisieren, kritische Punkte zuerst lösen, Änderungen im Audit-Log anschließend nachvollziehen.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="/admin/firewall" class="btn btn-outline-secondary btn-sm">Firewall</a>
            <a href="/admin/antispam" class="btn btn-outline-primary btn-sm">AntiSpam</a>
        </div>
    </div>
</div>

<div class="security-page-intro">
    <div class="security-page-intro__text">
        <p class="security-page-intro__title">Sicherheitszustand schnell erfassen und sauber nachverfolgen</p>
        <p class="security-page-intro__copy">Das Sicherheits-Audit bündelt die wichtigsten Prüfungen in einer kompakten Übersicht. Darunter bleibt das Audit-Log read-only und nachvollziehbar, ohne Rohdaten unnötig aufzublähen.</p>
    </div>
</div>

<!-- KPI-Karten -->
<div class="row row-deck row-cards mb-4">
    <div class="col-sm-6 col-lg-3">
        <div class="card security-kpi-card">
            <div class="card-body">
                <div class="subheader">Prüfungen gesamt</div>
                <div class="h1 mb-0"><?php echo (int)($stats['total'] ?? 0); ?></div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card security-kpi-card is-success">
            <div class="card-body">
                <div class="subheader">Bestanden</div>
                <div class="h1 mb-0 text-success"><?php echo (int)($stats['passed'] ?? 0); ?></div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card security-kpi-card is-warning">
            <div class="card-body">
                <div class="subheader">Warnungen</div>
                <div class="h1 mb-0 text-warning"><?php echo (int)($stats['warning'] ?? 0); ?></div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card security-kpi-card is-danger">
            <div class="card-body">
                <div class="subheader">Kritisch</div>
                <div class="h1 mb-0 text-danger"><?php echo (int)($stats['critical'] ?? 0); ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Aktionen -->
<div class="security-action-bar">
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken ?? ''); ?>">
        <input type="hidden" name="action" value="run_audit">
        <button type="submit" class="btn btn-primary">Audit erneut ausführen</button>
    </form>
    <form method="post" data-cms-confirm="Sicherheits-Logs älter als 30 Tage endgültig löschen?">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken ?? ''); ?>">
        <input type="hidden" name="action" value="clear_log">
        <button type="submit" class="btn btn-outline-secondary">Alte Logs bereinigen</button>
    </form>
</div>

<?php $logRetention = is_array($data['log_retention'] ?? null) ? $data['log_retention'] : ['activity_log' => 0, 'audit_log' => 0, 'minimum' => 90]; ?>
<div class="card security-panel-card mb-4" id="log-retention">
    <div class="card-header">
        <div class="card-title-wrap">
            <p class="card-eyebrow">Datenschutz</p>
            <h2 class="card-title">Aufbewahrung der Protokolle</h2>
            <div class="card-title-meta">Aktivitäts- und Audit-Protokoll enthalten IP-Adressen und Nutzerbezug. Standard: keine automatische Löschung (Nachweispflicht). Das Protokoll „Als Benutzer ansehen“ wird ab Werk nach 180 Tagen gelöscht. Die Frist gehört ins Verarbeitungsverzeichnis.</div>
        </div>
    </div>
    <div class="card-body">
        <form method="post" class="row g-3 align-items-end">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken ?? ''); ?>">
            <input type="hidden" name="action" value="save_log_retention">
            <div class="col-md-4">
                <label class="form-label" for="retention-activity-log">Aktivitätsprotokoll (Tage)</label>
                <input type="number" class="form-control" id="retention-activity-log" name="activity_log_days" min="0" max="3650" step="1" value="<?php echo (int)($logRetention['activity_log'] ?? 0); ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="retention-audit-log">Audit-Protokoll (Tage)</label>
                <input type="number" class="form-control" id="retention-audit-log" name="audit_log_days" min="0" max="3650" step="1" value="<?php echo (int)($logRetention['audit_log'] ?? 0); ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="retention-view-as">„Als Benutzer ansehen“ (Tage)</label>
                <input type="number" class="form-control" id="retention-view-as" name="view_as_days" min="0" max="3650" step="1" value="<?php echo (int)($logRetention['view_as_sessions'] ?? 180); ?>">
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-outline-primary">Fristen speichern</button>
            </div>
            <div class="col-12 form-hint">0 = nie automatisch löschen. Sonst mindestens <?php echo (int)($logRetention['minimum'] ?? 90); ?> Tage, höchstens 3650. Gelöscht wird beim täglichen Cron; der Filter <code>cms_data_retention_days</code> hat Vorrang.</div>
        </form>
    </div>
</div>

<!-- Sicherheitsprüfungen -->
<div class="card security-panel-card mb-4">
    <div class="card-header">
        <div class="card-title-wrap">
            <p class="card-eyebrow">Checks</p>
            <h2 class="card-title">Sicherheitsprüfungen</h2>
            <div class="card-title-meta">Kritische, warnende und bestandene Prüfungen in einer kompakten Matrix.</div>
        </div>
    </div>
    <div class="table-responsive security-table-wrap">
        <table class="table table-vcenter card-table security-table-modern">
            <thead>
                <tr>
                    <th style="width:40px"><span class="visually-hidden">Auswahl</span></th>
                    <th>Prüfung</th>
                    <th>Status</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($checks as $check): ?>
                <tr>
                    <td><?php echo $statusIcon[$check['status']] ?? ''; ?></td>
                    <td class="fw-bold"><?php echo htmlspecialchars($check['name']); ?></td>
                    <td><span class="badge <?php echo $statusBadge[$check['status']] ?? 'bg-secondary'; ?>"><?php echo htmlspecialchars(ucfirst($check['status'])); ?></span></td>
                    <td class="text-muted"><?php echo htmlspecialchars($check['detail']); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Dateiprüfung (4.4.3, V50-54) -->
<?php
$fileResult = is_array($data['files']['result'] ?? null) ? $data['files']['result'] : null;
$fileState = (string)($fileResult['state'] ?? '');
$fileStates = [
    'ok' => ['bg-success', 'Keine Abweichung'],
    'changed' => ['bg-danger', 'Abweichungen'],
    'no_list' => ['bg-secondary', 'Keine Prüfsummenliste'],
    'version' => ['bg-warning', 'Liste einer anderen Version'],
    'list_mismatch' => ['bg-danger', 'Prüfsummenliste verändert'],
];
$fileKinds = ['changed' => 'Geändert', 'missing' => 'Fehlt', 'unexpected' => 'Gehört nicht zum Release', 'uploads' => 'Ausführbar im Upload-Ordner'];
?>
<div class="card security-panel-card mb-4" id="file-integrity">
    <div class="card-header">
        <div class="card-title-wrap">
            <p class="card-eyebrow">Integrität</p>
            <h2 class="card-title">Dateien gegen das Release prüfen</h2>
            <div class="card-title-meta">Vergleicht alle Dateien des CMS mit den Prüfsummen des installierten Release und sucht fremde ausführbare Dateien. Läuft auch täglich über den Cron.</div>
        </div>
    </div>
    <div class="card-body">
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <?php if ($fileResult === null): ?>
                <span class="badge bg-secondary">Noch nicht geprüft</span>
            <?php else: ?>
                <span class="badge <?php echo $fileStates[$fileState][0] ?? 'bg-secondary'; ?>"><?php echo htmlspecialchars($fileStates[$fileState][1] ?? $fileState); ?></span>
                <span class="text-secondary"><?php echo (int)$fileResult['files']; ?> Dateien, zuletzt geprüft am <?php echo htmlspecialchars(date('d.m.Y H:i', (int)$fileResult['checked_at'])); ?></span>
            <?php endif; ?>
            <form method="post" class="m-0">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken ?? ''); ?>">
                <button type="submit" class="btn btn-primary btn-sm" name="action" value="verify_files">Jetzt prüfen</button>
            </form>
            <?php if ((int)($data['files']['accepted'] ?? 0) > 0): ?>
            <form method="post" class="m-0">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken ?? ''); ?>">
                <button type="submit" class="btn btn-outline-secondary btn-sm" name="action" value="reset_files"><?php echo (int)$data['files']['accepted']; ?> übernommene zurücksetzen</button>
            </form>
            <?php endif; ?>
        </div>
        <?php if ($fileState === 'no_list'): ?>
            <p class="form-hint mt-2 mb-0">Die Liste steckt in den Paketen ab 4.4.3. Eine Installation aus dem Git hat keine; dort zeigt <code>git status</code> Abweichungen.</p>
        <?php endif; ?>
        <?php if ($fileState === 'list_mismatch'): ?>
            <p class="form-hint mt-2 mb-0">Die Liste weicht vom veröffentlichten Release ab, das Ergebnis ist nicht verlässlich. Bitte die Dateien von außen mit dem Release-Paket vergleichen.</p>
        <?php endif; ?>
        <?php if (!empty($fileResult['separate'])): ?>
            <p class="form-hint mt-2 mb-0">Nicht verglichen, weil in anderer Fassung installiert oder entfernt: <?php echo htmlspecialchars(implode(', ', (array)$fileResult['separate'])); ?></p>
        <?php endif; ?>
    </div>
    <?php if (in_array($fileState, ['changed', 'list_mismatch'], true) && array_sum((array)($fileResult['counts'] ?? [])) > 0): ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken ?? ''); ?>">
        <input type="hidden" name="action" value="accept_files">
        <div class="table-responsive security-table-wrap">
            <table class="table table-vcenter card-table security-table-modern">
                <thead><tr><th scope="col"><span class="visually-hidden">Auswahl</span></th><th scope="col">Datei</th><th scope="col">Befund</th></tr></thead>
                <tbody>
                <?php foreach ($fileKinds as $fileKind => $fileLabel): ?>
                    <?php foreach ((array)($fileResult['items'][$fileKind] ?? []) as $filePath): ?>
                    <tr>
                        <td><input class="form-check-input" type="checkbox" name="files[]" value="<?php echo htmlspecialchars((string)$filePath); ?>" aria-label="<?php echo htmlspecialchars((string)$filePath); ?> übernehmen"></td>
                        <td><code class="text-break"><?php echo htmlspecialchars((string)$filePath); ?></code></td>
                        <td><?php echo htmlspecialchars($fileLabel); ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer">
            <?php if (!empty($fileResult['truncated'])): ?><p class="form-hint">Die Liste zeigt je Befund höchstens <?php echo \CMS\Services\Security\FileIntegrityService::MAX_ITEMS; ?> Dateien.</p><?php endif; ?>
            <button type="submit" class="btn btn-outline-secondary">Ausgewählte als gewollt übernehmen</button>
            <span class="form-hint d-inline-block ms-2">Nur, wenn du die Änderung kennst. Sonst die Datei aus dem Release-Paket wiederherstellen.</span>
        </div>
    </form>
    <?php endif; ?>
</div>

<!-- Audit-Log -->
<?php if (!empty($auditLog)): ?>
<div class="card security-panel-card">
    <div class="card-header">
        <div class="card-title-wrap">
            <p class="card-eyebrow">Historie</p>
            <h2 class="card-title">Audit-Log (letzte 50 Einträge)</h2>
            <div class="card-title-meta">Read-only Verlauf sicherheitsrelevanter Änderungen und Ereignisse.</div>
        </div>
    </div>
    <div class="table-responsive security-table-wrap">
        <table class="table table-vcenter card-table table-striped security-table-modern">
            <thead>
                <tr>
                    <th>Datum</th>
                    <th>Aktion</th>
                    <th>Benutzer</th>
                    <th>Details</th>
                    <th>IP</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($auditLog as $entry): ?>
                <tr>
                    <td class="text-nowrap"><?php echo htmlspecialchars($entry['created_at'] ?? ''); ?></td>
                    <td><?php echo htmlspecialchars($entry['action'] ?? ''); ?></td>
                    <td><?php echo htmlspecialchars((string)($entry['user_id'] ?? '-')); ?></td>
                    <td>
                        <div><?php echo htmlspecialchars((string)($entry['details'] ?? ($entry['description'] ?? ''))); ?></div>
                        <?php if (!empty($entry['category']) || !empty($entry['severity'])): ?>
                            <div class="text-secondary small">
                                <?php echo htmlspecialchars((string)($entry['category'] ?? '')); ?>
                                <?php if (!empty($entry['severity'])): ?>· <?php echo htmlspecialchars((string)$entry['severity']); ?><?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($entry['changes'])): ?>
                            <details class="small mt-1">
                                <summary>Vorher und nachher</summary>
                                <?php foreach ($entry['changes'] as $change): ?>
                                    <dl class="mb-1 mt-1 text-break">
                                        <?php if ($change['name'] !== ''): ?><dt><code><?php echo htmlspecialchars($change['name']); ?></code></dt><?php endif; ?>
                                        <dd class="mb-0">Vorher: <?php echo htmlspecialchars($change['before']); ?></dd>
                                        <dd class="mb-0">Nachher: <?php echo htmlspecialchars($change['after']); ?></dd>
                                    </dl>
                                <?php endforeach; ?>
                            </details>
                        <?php endif; ?>
                    </td>
                    <td><code><?php echo htmlspecialchars($entry['ip_address'] ?? '-'); ?></code></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php else: ?>
<div class="card security-panel-card">
    <div class="card-body text-center text-muted">
        <p>Kein Audit-Log vorhanden. Log-Einträge werden automatisch bei sicherheitsrelevanten Ereignissen erstellt.</p>
    </div>
</div>
<?php endif; ?>

    </div>
</div>
