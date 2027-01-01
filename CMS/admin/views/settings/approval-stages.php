<?php
declare(strict_types=1);

/**
 * Freigabestufen je Inhaltstyp (4.5.1), Teil von general.php im Reiter „Beiträge & Sites“. Jeder Typ hat ein eigenes Formular außerhalb
 * des großen: So ändert „Einstellungen speichern“ keine Freigabe.
 *
 * @var array{types: array<string, array{label: string, stages: list<array<string, mixed>>, warnings: list<string>, open: bool}>, roles: array<string, string>} $approvalData
 * @var string $csrfToken
 */

use CMS\Services\Content\Approval\ApprovalStages;

if (!defined('ABSPATH')) {
    exit;
}

$asE = static fn (string|int $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<section class="card mt-3" id="approval-stages" aria-labelledby="approvalStagesTitle">
    <div class="card-header"><h2 class="card-title" id="approvalStagesTitle"><?= $asE(ApprovalStages::text('settings_title')) ?></h2></div>
    <div class="card-body">
        <p class="text-secondary"><?= $asE(ApprovalStages::text('settings_intro')) ?></p>
        <ul class="text-secondary mb-3">
            <?php foreach (['settings_rule_people', 'settings_rule_last', 'settings_rule_change', 'settings_rule_running'] as $asRule): ?>
                <li><?= $asE(ApprovalStages::text($asRule)) ?></li>
            <?php endforeach; ?>
        </ul>
        <?php foreach ($approvalData['types'] as $asType => $asEntry): ?>
            <?php $asId = 'approvalStages' . ucfirst((string) preg_replace('/[^a-z0-9]/i', '', $asType)); ?>
            <details class="border rounded p-3 mb-3" id="<?= $asE($asId) ?>"<?= $asEntry['open'] ? ' open' : '' ?>>
                <summary>
                    <strong><?= $asE($asEntry['label']) ?></strong>
                    <span class="badge <?= $asEntry['stages'] !== [] ? 'bg-green-lt' : 'bg-secondary-lt' ?> ms-1"><?= $asE($asEntry['stages'] !== [] ? ApprovalStages::text('settings_on', count($asEntry['stages'])) : ApprovalStages::text('settings_off')) ?></span>
                </summary>
                <?php foreach ($asEntry['warnings'] as $asWarning): ?>
                    <div class="alert alert-warning mt-3 mb-0" role="status"><?= $asE($asWarning) ?></div>
                <?php endforeach; ?>
                <form method="post" class="mt-3" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= $asE($csrfToken) ?>">
                    <input type="hidden" name="tab" value="content">
                    <input type="hidden" name="action" value="save_approval_stages">
                    <input type="hidden" name="approval_type" value="<?= $asE($asType) ?>">
                    <?php for ($asN = 1; $asN <= ApprovalStages::MAX_STAGES; $asN++): ?>
                        <?php $asStage = $asEntry['stages'][$asN - 1] ?? ['name' => '', 'roles' => [], 'min_approvals' => 1]; $asField = $asId . $asN; ?>
                        <fieldset class="border-top pt-3 mb-3">
                            <legend class="h4 mb-2"><?= $asE(ApprovalStages::text('settings_stage', $asN)) ?></legend>
                            <div class="row g-3">
                                <div class="col-md-5">
                                    <label class="form-label" for="<?= $asE($asField) ?>Name"><?= $asE(ApprovalStages::text('settings_name')) ?></label>
                                    <input type="text" class="form-control" id="<?= $asE($asField) ?>Name" name="stages[<?= $asN ?>][name]" maxlength="<?= ApprovalStages::NAME_MAX ?>" value="<?= $asE($asStage['name']) ?>" aria-describedby="<?= $asE($asField) ?>Hint">
                                    <div class="form-hint" id="<?= $asE($asField) ?>Hint"><?= $asE(ApprovalStages::text('settings_name_hint')) ?></div>
                                    <label class="form-label mt-2" for="<?= $asE($asField) ?>Approvals"><?= $asE(ApprovalStages::text('settings_approvals')) ?></label>
                                    <input type="number" class="form-control" id="<?= $asE($asField) ?>Approvals" name="stages[<?= $asN ?>][min_approvals]" min="1" max="<?= ApprovalStages::MAX_APPROVALS ?>" value="<?= $asE($asStage['min_approvals']) ?>">
                                </div>
                                <div class="col-md-7" role="group" aria-labelledby="<?= $asE($asField) ?>Roles">
                                    <div class="form-label" id="<?= $asE($asField) ?>Roles"><?= $asE(ApprovalStages::text('settings_roles')) ?></div>
                                    <?php foreach ($approvalData['roles'] as $asRole => $asLabel): ?>
                                        <label class="form-check form-check-inline">
                                            <input type="checkbox" class="form-check-input" name="stages[<?= $asN ?>][roles][]" value="<?= $asE($asRole) ?>"<?= in_array((string) $asRole, $asStage['roles'], true) ? ' checked' : '' ?>>
                                            <span class="form-check-label"><?= $asE($asLabel) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </fieldset>
                    <?php endfor; ?>
                    <button type="submit" class="btn btn-primary"><?= $asE(ApprovalStages::text('settings_save', $asEntry['label'])) ?></button>
                </form>
            </details>
        <?php endforeach; ?>
    </div>
</section>
