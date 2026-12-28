<?php
/**
 * Kapazitätsprüfung der Seiten Cache, Datenbank und Medien (gemeinsamer Block seit 4.3.9).
 *
 * Erwartet: $capacity (PerformanceModule::getCapacityPrecheck()), $capacityTitle.
 */
declare(strict_types=1);
if (!defined('ABSPATH')) exit;
if (!defined('CMS_ADMIN_PERFORMANCE_VIEW')) exit;

$capacityWarnings = is_array($capacity['warnings'] ?? null) ? $capacity['warnings'] : [];
$capacityJobs = is_array($capacity['active_jobs'] ?? null) ? $capacity['active_jobs'] : [];
$capacityBadge = in_array($capacity['status'] ?? '', ['danger', 'warning'], true) ? $capacity['status'] : 'success';
$capacityDiskKnown = !empty($capacity['disk_total_bytes']);
$capacityLoad = array_filter([$capacity['load_1m'] ?? null, $capacity['load_5m'] ?? null, $capacity['load_15m'] ?? null], static fn (mixed $value): bool => $value !== null);
$capacityTiles = [
    'Freier Speicher (Server)' => $capacityDiskKnown ? $formatBytes((int) ($capacity['disk_free_bytes'] ?? 0)) : '–',
    'Belegung (Server)' => ($capacity['disk_used_percent'] ?? null) !== null ? number_format((float) $capacity['disk_used_percent'], 1, ',', '.') . ' %' : '–',
    'Empfohlener Puffer' => $formatBytes((int) ($capacity['recommended_free_bytes'] ?? 0)),
    'Serverlast (1 / 5 / 15 Min.)' => $capacityLoad !== []
        ? implode(' / ', array_map(static fn (float $value): string => number_format($value, 1, ',', '.'), $capacityLoad))
        : 'nicht verfügbar',
];
?>
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h3 class="card-title mb-0"><?php echo htmlspecialchars((string) $capacityTitle); ?></h3>
        <span class="badge bg-<?php echo $capacityBadge; ?>-lt"><?php echo htmlspecialchars((string) ($capacity['status_label'] ?? 'Bereit')); ?></span>
    </div>
    <div class="card-body">
        <div class="row row-cards mb-3">
            <?php foreach ($capacityTiles as $label => $value): ?>
                <div class="col-sm-6 col-lg-3"><div class="card card-sm"><div class="card-body"><div class="subheader"><?php echo htmlspecialchars($label); ?></div><div class="h3 mb-0"><?php echo htmlspecialchars($value); ?></div></div></div></div>
            <?php endforeach; ?>
        </div>

        <?php if ($capacityWarnings !== []): ?>
            <div class="d-flex flex-column gap-2">
                <?php foreach ($capacityWarnings as $warning): ?>
                    <div class="alert alert-<?php echo ($warning['level'] ?? 'warning') === 'danger' ? 'danger' : 'warning'; ?> mb-0">
                        <strong><?php echo htmlspecialchars((string) ($warning['title'] ?? 'Warnung')); ?>:</strong>
                        <?php echo htmlspecialchars((string) ($warning['detail'] ?? '')); ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="alert alert-success mb-0">Kein Engpass erkannt.</div>
        <?php endif; ?>

        <?php if ($capacityJobs !== []): ?>
            <div class="mt-3">
                <div class="small text-secondary mb-2">Laufende Hintergrundjobs</div>
                <ul class="mb-0 text-secondary small">
                    <?php foreach ($capacityJobs as $job): ?>
                        <li><?php echo htmlspecialchars((string) ($job['detail'] ?? ($job['label'] ?? 'Job'))); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="text-secondary small mt-3">Speicher und Last gelten für den ganzen Server. Bei gemeinsam genutzten Servern ist eine hohe Last normal, sie wird deshalb nicht bewertet. Den eigenen Speicherplatz zeigt das Kundencenter des Hosters.</div>
    </div>
</div>
