<?php
/**
 * Sammelaktion „Zugriff setzen“ (4.6.1): Wahl der Regel und der Zeitangabe (4.6.2) für die in der Liste gewählten Inhalte, siehe CMS\Services\Access\AccessBulk.
 *
 * @var array<string, mixed> $data
 * @var array<string, mixed>|null $alert
 * @var string $csrfToken
 * @var string $pageTitle
 */

declare(strict_types=1);

use CMS\Services\Access\AccessBulk;
use CMS\Services\Access\AccessEditor;
use CMS\Services\Access\AccessSchedule;
use CMS\Services\Access\AccessText;

if (!defined('ABSPATH')) {
    exit;
}

$aaE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<div class="page-header d-print-none">
    <div class="container-xl"><h1 class="page-title"><?= $aaE($pageTitle) ?></h1></div>
</div>
<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <form method="post" action="<?= $aaE($data['action']) ?>" class="card cms-rule-form" id="accessAssign">
            <input type="hidden" name="csrf_token" value="<?= $aaE($csrfToken) ?>">
            <?php foreach ($data['fields'] as $aaName => $aaValue): ?>
                <input type="hidden" name="<?= $aaE($aaName) ?>" value="<?= $aaE($aaValue) ?>">
            <?php endforeach; ?>
            <?php foreach ($data['ids'] as $aaId): ?>
                <input type="hidden" name="ids[]" value="<?= (int) $aaId ?>">
            <?php endforeach; ?>
            <div class="card-body">
                <fieldset aria-describedby="accessAssignHint">
                    <legend class="form-label"><?= $aaE(AccessText::get('bulk.legend')) ?></legend>
                    <?php foreach ($data['choices'] as $aaValue => $aaChoice): ?>
                        <label class="form-check">
                            <input type="radio" class="form-check-input" name="<?= AccessEditor::FIELD ?>" value="<?= $aaE($aaValue) ?>" required>
                            <span class="form-check-label"><?= $aaE($aaChoice['label']) ?></span>
                            <?php if ($aaChoice['hint'] !== ''): ?><span class="form-check-description"><?= $aaE($aaChoice['hint']) ?></span><?php endif; ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <?php if ($data['schedule']): ?>
                    <fieldset class="mt-3" aria-describedby="accessAssignScheduleHint">
                        <legend class="form-label"><?= $aaE(AccessText::get('schedule.title')) ?></legend>
                        <label class="form-check">
                            <input type="checkbox" class="form-check-input" name="<?= AccessBulk::FIELD_SCHEDULE ?>" value="1">
                            <span class="form-check-label"><?= $aaE(AccessText::get('bulk.schedule')) ?></span>
                        </label>
                        <div class="row g-2">
                            <div class="col-6 col-md-3">
                                <label class="form-label" for="accessAssignAfter"><?= $aaE(AccessText::get('schedule.after')) ?></label>
                                <input type="number" class="form-control" id="accessAssignAfter" name="<?= AccessEditor::FIELD_AFTER ?>" min="0" max="<?= AccessSchedule::MAX_DAYS ?>" step="1" inputmode="numeric" placeholder="0">
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label" for="accessAssignFor"><?= $aaE(AccessText::get('schedule.for')) ?></label>
                                <input type="number" class="form-control" id="accessAssignFor" name="<?= AccessEditor::FIELD_FOR ?>" min="1" max="<?= AccessSchedule::MAX_DAYS ?>" step="1" inputmode="numeric" placeholder="<?= $aaE(AccessText::get('schedule.for_empty')) ?>">
                            </div>
                        </div>
                        <div class="form-hint" id="accessAssignScheduleHint">
                            <p class="mb-1"><?= $aaE(AccessText::get('schedule.hint')) ?></p>
                            <p class="mb-3"><?= $aaE(AccessText::get('bulk.schedule_hint')) ?></p>
                        </div>
                    </fieldset>
                <?php endif; ?>
                <p class="form-hint mb-0" id="accessAssignHint"><?= $aaE(AccessText::get('bulk.hint')) ?></p>
            </div>
            <div class="card-footer d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary"><?= $aaE(AccessText::get('bulk.submit')) ?></button>
                <a class="btn btn-outline-secondary" href="<?= $aaE($data['cancel']) ?>"><?= $aaE(AccessText::get('ui.cancel')) ?></a>
            </div>
        </form>
    </div>
</div>
