<?php
declare(strict_types=1);
if (!defined('ABSPATH')) exit;
if (!defined('CMS_ADMIN_PERFORMANCE_VIEW')) exit;

$db = $data['database'] ?? [];
$safety = $data['safety']['database'] ?? [];
$capacity = $data['capacity'] ?? [];
$tables = $db['top_tables'] ?? [];
$preview = $db['maintenance_preview'] ?? [];
$revisions = $db['revisions'] ?? [];
$removable = is_array($revisions['removable'] ?? null) ? $revisions['removable'] : [];
$optimizeTables = is_array($preview['optimize_tables'] ?? null) ? $preview['optimize_tables'] : [];
$repairCount = (int) ($preview['repair_supported_count'] ?? 0);
$formatBytes = static function (int $bytes): string {
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2, ',', '.') . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2, ',', '.') . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 2, ',', '.') . ' KB';
    return $bytes . ' B';
};
$formatNumber = static fn (mixed $value): string => number_format((int) $value, 0, ',', '.');
$confirmAttributes = static function (string $title, string $message, string $button, string $class = 'warning') use ($capacity): string {
    $attributes = [
        'title' => $title,
        'message' => $message . (string) ($capacity['confirm_suffix'] ?? ''),
        'text' => $button,
        'class' => 'btn-' . $class,
        'status-class' => 'bg-' . $class,
    ];

    return implode(' ', array_map(
        static fn (string $name, string $value): string => 'data-confirm-' . $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"',
        array_keys($attributes),
        $attributes
    ));
};
$hiddenFields = static fn (string $action): string => '<input type="hidden" name="csrf_token" value="' . htmlspecialchars((string) ($csrfToken ?? ''), ENT_QUOTES)
    . '"><input type="hidden" name="action" value="' . $action . '">';
$hasRollback = !empty($safety['available']) && empty($safety['is_expired']) && empty($safety['rolled_back_at']);
$rollbackMinutes = (int) round(((int) ($preview['rollback_window_seconds'] ?? 0)) / 60);
$tablePrefix = \CMS\Database::instance()->getPrefix();
$tableHints = [
    'post_revisions' => ['#revisionen', 'Revisionen bereinigen'],
    'page_revisions' => ['#revisionen', 'Revisionen bereinigen'],
    'content_entry_revisions' => ['#revisionen', 'Revisionen bereinigen'],
    'security_log' => ['/admin/data-retention', 'Löschfristen'],
    'page_views' => ['/admin/data-retention', 'Löschfristen'],
    'not_found_logs' => ['/admin/data-retention', 'Löschfristen'],
    'audit_log' => ['/admin/data-retention', 'Löschfristen'],
    'activity_log' => ['/admin/data-retention', 'Löschfristen'],
    'redirect_rules' => ['/admin/redirect-manager', 'Weiterleitungen'],
];
?>
<div class="page-header d-print-none admin-redesign-header"><div class="container-xl"><div class="row g-2 align-items-center"><div class="col"><div class="page-pretitle">Performance</div><h1 class="page-title">Datenbank-Wartung</h1><div class="text-secondary mt-1">Tabellengrößen, Revisionen und Wartungsaktionen für die Datenbank.</div></div></div></div></div>
<div class="page-body admin-redesign-page"><div class="container-xl admin-redesign-shell">
    <?php if (!empty($alert)): ?><div class="alert alert-<?php echo htmlspecialchars($alert['type'] ?? 'info'); ?> mb-4"><?php echo htmlspecialchars($alert['message'] ?? ''); ?></div><?php endif; ?>
    <?php require __DIR__ . '/subnav.php'; ?>

    <div class="row row-deck row-cards mb-4">
        <div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body"><div class="subheader">DB-Größe</div><div class="h1 mb-0"><?php echo htmlspecialchars($formatBytes((int) ($db['total_size_bytes'] ?? 0))); ?></div><div class="text-secondary"><?php echo $formatNumber($db['table_count'] ?? 0); ?> Tabellen</div></div></div></div>
        <div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body"><div class="subheader">Rückgewinnbar</div><div class="h1 mb-0"><?php echo htmlspecialchars($formatBytes((int) ($db['recoverable_bytes'] ?? 0))); ?></div><div class="text-secondary"><?php echo htmlspecialchars($formatBytes((int) ($db['total_overhead_bytes'] ?? 0))); ?> frei in Tabellen</div></div></div></div>
        <div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body"><div class="subheader">Revisionen</div><div class="h1 mb-0"><?php echo $formatNumber(($revisions['posts'] ?? 0) + ($revisions['pages'] ?? 0)); ?></div><div class="text-secondary"><?php echo $formatNumber($revisions['posts'] ?? 0); ?> Beiträge, <?php echo $formatNumber($revisions['pages'] ?? 0); ?> Seiten</div></div></div></div>
        <div class="col-sm-6 col-lg-3"><div class="card"><div class="card-body"><div class="subheader">Größe der Revisionen</div><div class="h1 mb-0"><?php echo htmlspecialchars($formatBytes((int) ($revisions['size_bytes'] ?? 0))); ?></div><?php if ((int) ($db['total_size_bytes'] ?? 0) > 0): ?><div class="text-secondary"><?php echo (int) round((int) ($revisions['size_bytes'] ?? 0) / (int) $db['total_size_bytes'] * 100); ?> % der Datenbank</div><?php endif; ?></div></div></div>
    </div>

    <?php $capacityTitle = 'Kapazität vor DB-Wartung'; require __DIR__ . '/capacity.php'; ?>

    <div class="alert alert-info mb-4">Vor jeder Aktion, die etwas ändert, legt das CMS ein Datenbank-Backup an. Es lässt sich hier <?php echo $rollbackMinutes; ?> Minuten lang zurückspielen und bleibt danach unter <a href="/admin/backups">Backups</a>, bis es dort gelöscht wird.</div>

    <div class="row row-cards mb-4">
        <div class="col-lg-6" id="revisionen">
            <div class="card h-100">
                <div class="card-header"><h2 class="card-title">Alte Revisionen bereinigen</h2></div>
                <div class="card-body">
                    <p class="text-secondary">Beim Speichern bleiben je Beitrag und Seite bis zu <?php echo \CMS\Services\PostRevisionService::MAX_REVISIONS_PER_POST; ?> Revisionen. Hier lässt sich der Bestand einmalig verkleinern, die neuesten bleiben immer erhalten.</p>
                    <?php if (array_sum($removable) === 0): ?>
                        <div class="alert alert-success mb-0">Nichts zu bereinigen: Kein Inhalt hat mehr als <?php echo (int) min(\CMS\Services\RevisionMaintenanceService::KEEP_OPTIONS); ?> Revisionen.</div>
                    <?php else: ?>
                        <form method="post" <?php echo $confirmAttributes('Alte Revisionen bereinigen', 'Ältere Fassungen von Beiträgen und Seiten endgültig löschen? Sie fehlen danach im Versionsvergleich und in den Änderungen.', 'Revisionen löschen', 'danger'); ?>>
                            <?php echo $hiddenFields('prune_revisions'); ?>
                            <label for="fld-revision_keep" class="form-label">Je Beitrag und Seite behalten</label>
                            <select id="fld-revision_keep" name="revision_keep" class="form-select mb-3">
                                <?php foreach ($removable as $keep => $count): ?>
                                    <option value="<?php echo (int) $keep; ?>"<?php echo (int) $keep === 10 ? ' selected' : ''; ?>>die neuesten <?php echo (int) $keep; ?> (löscht <?php echo $formatNumber($count); ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-outline-danger">Alte Revisionen löschen</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><h2 class="card-title">Tabellen optimieren</h2></div>
                <div class="card-body">
                    <?php if ($optimizeTables === []): ?>
                        <div class="alert alert-success mb-0">Nichts zu optimieren. Freier Platz bis etwa 7 MB je Tabelle ist bei InnoDB normal und entsteht nach jeder Optimierung wieder.</div>
                    <?php else: ?>
                        <p class="text-secondary">Baut nur die Tabellen neu auf, bei denen es sich lohnt. Schreibzugriffe auf diese Tabellen warten so lange.</p>
                        <ul class="mb-3"><?php foreach ($optimizeTables as $name): ?><li><code><?php echo htmlspecialchars((string) $name); ?></code></li><?php endforeach; ?></ul>
                        <form method="post" <?php echo $confirmAttributes('Tabellen optimieren', count($optimizeTables) . ' Tabelle(n) neu aufbauen und den freien Platz zurückgeben?', 'Optimieren'); ?>>
                            <?php echo $hiddenFields('optimize_database'); ?>
                            <button type="submit" class="btn btn-primary">Tabellen optimieren</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($repairCount > 0): ?>
                        <form method="post" class="mt-3" <?php echo $confirmAttributes('Tabellen reparieren', $repairCount . ' Tabelle(n) prüfen und reparieren?', 'Prüfen und reparieren'); ?>>
                            <?php echo $hiddenFields('repair_tables'); ?>
                            <button type="submit" class="btn btn-outline-warning"><?php echo $repairCount; ?> Tabelle(n) reparieren</button>
                        </form>
                    <?php else: ?>
                        <div class="text-secondary small mt-3">Reparieren ist nicht nötig: InnoDB-Tabellen reparieren sich selbst.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <form method="post" class="card mb-4" id="regelmaessig">
        <?php echo $hiddenFields('save_retention_settings'); ?>
        <div class="card-header"><h2 class="card-title">Regelmäßig bereinigen</h2></div>
        <div class="card-body">
            <p class="text-secondary">Läuft einmal täglich mit der <a href="/admin/data-retention">Datenaufbewahrung</a>, ohne Backup davor.</p>
            <label for="fld-perf_retention_revisions" class="form-label">Revisionen je Inhalt behalten</label>
            <select id="fld-perf_retention_revisions" name="perf_retention_revisions" class="form-select mb-3">
                <option value="0">Alle (aus)</option>
                <?php foreach (\CMS\Services\RevisionMaintenanceService::KEEP_OPTIONS as $keep): ?>
                    <option value="<?php echo $keep; ?>"<?php echo (int) ($data['settings']['perf_retention_revisions'] ?? 0) === $keep ? ' selected' : ''; ?>>die neuesten <?php echo $keep; ?></option>
                <?php endforeach; ?>
            </select>
            <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="perf_retention_cache" value="1"<?php echo ($data['settings']['perf_retention_cache'] ?? '0') === '1' ? ' checked' : ''; ?>><span class="form-check-label">Abgelaufene Cache-Dateien löschen</span></label>
        </div>
        <div class="card-footer"><button type="submit" class="btn btn-primary">Speichern</button></div>
    </form>

    <?php if (!empty($safety['available'])): ?>
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="card-title mb-0">Backup der letzten Wartung</h2>
                <?php if (!empty($safety['rolled_back_at'])): ?>
                    <span class="badge bg-success-lt">Zurückgespielt am <?php echo htmlspecialchars((string) $safety['rolled_back_at']); ?></span>
                <?php elseif (!$hasRollback): ?>
                    <span class="badge bg-secondary-lt">Zeitfenster abgelaufen</span>
                <?php else: ?>
                    <span class="badge bg-warning-lt">Rückgängig bis <?php echo htmlspecialchars((string) ($safety['expires_at'] ?? '–')); ?></span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <div><code><?php echo htmlspecialchars((string) ($safety['backup_name'] ?? '–')); ?></code>, erstellt am <?php echo htmlspecialchars((string) ($safety['created_at'] ?? '–')); ?></div>
                <?php if (!empty($safety['rollback_backup'])): ?>
                    <div class="text-secondary small mt-2">Stand vor dem Zurückspielen: <code><?php echo htmlspecialchars((string) $safety['rollback_backup']); ?></code></div>
                <?php endif; ?>
                <?php if ($hasRollback): ?>
                    <form method="post" class="mt-3" <?php echo $confirmAttributes('Wartung rückgängig machen', 'Das ganze Backup vom ' . (string) ($safety['created_at'] ?? '') . ' zurückspielen? Alles, was seitdem gespeichert wurde (Inhalte, Kommentare, Bestellungen, Einstellungen), geht dabei verloren. Vorher entsteht ein weiteres Backup.', 'Zurückspielen', 'danger'); ?>>
                        <?php echo $hiddenFields('rollback_database_maintenance'); ?>
                        <button type="submit" class="btn btn-outline-danger">Letzte Wartung rückgängig machen</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header"><h2 class="card-title">Größte Tabellen</h2></div>
        <div class="table-responsive"><table class="table table-vcenter card-table table-striped">
            <thead><tr><th>Tabelle</th><th>Zeilen (ca.)</th><th>Größe</th><th>Freier Platz</th><th>Engine</th><th>Aufräumen</th></tr></thead>
            <tbody>
                <?php if (empty($tables)): ?>
                    <tr><td colspan="6" class="text-center text-secondary py-4">Keine Tabelleninformationen verfügbar.</td></tr>
                <?php endif; ?>
                <?php foreach ($tables as $table): $hint = $tableHints[substr((string) $table['name'], strlen($tablePrefix))] ?? null; ?>
                    <tr>
                        <td><code><?php echo htmlspecialchars((string) $table['name']); ?></code></td>
                        <td><?php echo $formatNumber($table['rows']); ?></td>
                        <td><?php echo htmlspecialchars($formatBytes((int) $table['size'])); ?></td>
                        <td><?php echo htmlspecialchars($formatBytes((int) $table['overhead'])); ?><?php if (!empty($table['optimize_recommended'])): ?> <span class="badge bg-warning-lt">optimieren</span><?php endif; ?></td>
                        <td><?php echo htmlspecialchars((string) $table['engine']); ?></td>
                        <td><?php if ($hint !== null): ?><a href="<?php echo htmlspecialchars($hint[0]); ?>"><?php echo htmlspecialchars($hint[1]); ?></a><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
</div></div>
