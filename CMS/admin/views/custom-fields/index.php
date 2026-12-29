<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eigene Felder – Rahmen (Kopfzeile, Meldungen) für Liste, Feldgruppe und Feld.
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 * @var array|null $alert
 */

$cfData = is_array($data ?? null) ? $data : [];
$cfView = in_array($cfData['view'] ?? '', ['group', 'field'], true) ? (string) $cfData['view'] : 'list';
$cfE = static fn (mixed $value): string => htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES, 'UTF-8');
$cfGroup = (array) ($cfData['group'] ?? []);
$cfValues = (array) ($cfData['values'] ?? []);
$cfTitle = match ($cfView) {
    'group' => (int) ($cfGroup['id'] ?? 0) > 0 ? 'Feldgruppe bearbeiten' : 'Neue Feldgruppe',
    'field' => (int) ($cfValues['id'] ?? 0) > 0 ? 'Feld bearbeiten' : 'Neues Feld',
    default => 'Eigene Felder',
};
$cfBack = $cfView === 'field' ? CustomFieldsModule::url(['action' => 'group', 'id' => (int) $cfGroup['id']]) : CustomFieldsModule::url();
?>

<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="row g-2 align-items-center">
            <div class="col">
                <div class="page-pretitle">Inhalte</div>
                <h2 class="page-title"><?= $cfE($cfTitle) ?></h2>
            </div>
            <div class="col-auto ms-auto d-flex flex-wrap gap-2">
                <?php if ($cfView !== 'list'): ?>
                    <a class="btn" href="<?= $cfE($cfBack) ?>"><i class="ti ti-arrow-left me-1" aria-hidden="true"></i><?= $cfView === 'field' ? 'Zur Feldgruppe' : 'Zur Liste' ?></a>
                <?php else: ?>
                    <a class="btn btn-primary" href="<?= $cfE(CustomFieldsModule::url(['action' => 'group'])) ?>"><i class="ti ti-plus me-1" aria-hidden="true"></i>Neue Feldgruppe</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="page-body admin-redesign-page admin-custom-fields-page">
    <div class="container-xl admin-redesign-shell">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>

        <?php require __DIR__ . '/' . $cfView . '.php'; ?>
    </div>
</div>
