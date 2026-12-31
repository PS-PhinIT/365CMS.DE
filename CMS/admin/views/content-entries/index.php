<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Einträge eigener Inhaltstypen – Rahmen für Liste und Editor.
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 * @var array|null $alert
 */

$ceData = is_array($data ?? null) ? $data : [];
$ceView = ($ceData['view'] ?? '') === 'edit' ? 'edit' : 'list';
$ceType = $ceData['type'];
$ceEntry = (array) ($ceData['entry'] ?? []);
$ceId = (int) ($ceEntry['id'] ?? 0);
$ceE = static fn (mixed $value): string => htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES, 'UTF-8');
$ceDate = static function (mixed $value): string {
    $time = is_string($value) && $value !== '' ? strtotime($value) : false;

    return $time !== false ? date('d.m.Y H:i', $time) : '–';
};
?>

<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="row g-2 align-items-center">
            <div class="col">
                <div class="page-pretitle"><?= $ceView === 'edit' ? $ceE($ceType->label) : 'Inhalte' ?></div>
                <h1 class="page-title"><?= $ceView === 'edit' ? $ceE($ceType->singular . ($ceId > 0 ? ' bearbeiten' : ' anlegen')) : $ceE($ceType->label) ?></h1>
            </div>
            <div class="col-auto ms-auto d-flex flex-wrap gap-2">
                <?php if ($ceView === 'edit'): ?>
                    <a class="btn" href="<?= $ceE($ceType->adminUrl()) ?>"><i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Zur Liste</a>
                    <?php if ($ceId > 0 && $ceType->active): ?>
                        <a class="btn" href="<?= $ceE($ceType->entryPath((array) ($ceData['stored'] ?? $ceEntry), 'de')) ?>" target="_blank" rel="noopener"><i class="ti ti-eye me-1" aria-hidden="true"></i>Ansehen</a>
                    <?php endif; ?>
                <?php else: ?>
                    <a class="btn btn-primary" href="<?= $ceE($ceType->adminUrl(['action' => 'edit'])) ?>"><i class="ti ti-plus me-1" aria-hidden="true"></i><?= $ceE($ceType->singular) ?> anlegen</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="page-body admin-redesign-page admin-content-entries-page">
    <div class="container-xl admin-redesign-shell">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <?php if (!$ceType->active): ?>
            <div class="alert alert-warning" role="status">Dieser Inhaltstyp ist abgeschaltet: Einträge lassen sich bearbeiten, sind auf der Website aber nicht erreichbar.</div>
        <?php endif; ?>

        <?php require __DIR__ . '/' . $ceView . '.php'; ?>
    </div>
</div>
