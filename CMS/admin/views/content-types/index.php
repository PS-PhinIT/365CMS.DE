<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eigene Inhaltstypen – Rahmen für Liste und Typ.
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 * @var array|null $alert
 */

$ctData = is_array($data ?? null) ? $data : [];
$ctView = ($ctData['view'] ?? '') === 'type' ? 'type' : 'list';
$ctE = static fn (mixed $value): string => htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES, 'UTF-8');
$ctValues = (array) ($ctData['values'] ?? []);
$ctId = (int) ($ctValues['id'] ?? 0);
$ctType = $ctData['type'] ?? null;
?>

<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="row g-2 align-items-center">
            <div class="col">
                <div class="page-pretitle">Inhalte</div>
                <h1 class="page-title"><?= $ctView === 'list' ? 'Inhaltstypen' : ($ctId > 0 ? 'Inhaltstyp bearbeiten' : 'Neuer Inhaltstyp') ?></h1>
            </div>
            <div class="col-auto ms-auto d-flex flex-wrap gap-2">
                <?php if ($ctView === 'type'): ?>
                    <a class="btn" href="<?= $ctE(ContentTypesModule::ROUTE) ?>"><i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Zur Liste</a>
                    <?php if ($ctType !== null): ?>
                        <a class="btn" href="<?= $ctE($ctType->adminUrl()) ?>"><i class="ti ti-<?= $ctE($ctType->icon) ?> me-1" aria-hidden="true"></i>Einträge</a>
                    <?php endif; ?>
                <?php else: ?>
                    <a class="btn btn-primary" href="<?= $ctE(ContentTypesModule::ROUTE) ?>?action=type"><i class="ti ti-plus me-1" aria-hidden="true"></i>Neuer Inhaltstyp</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="page-body admin-redesign-page admin-content-types-page">
    <div class="container-xl admin-redesign-shell">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>

        <?php require __DIR__ . '/' . $ctView . '.php'; ?>
    </div>
</div>
