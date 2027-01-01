<?php
/**
 * Fortschritt der Freigabestufen und Schaltflächen dazu (4.5.1), für den Bereich „Freigabe“, die Arbeitsfassung und Übersetzungen.
 *
 * Kommentar, Grund der Rückgabe und Begründung der Notfallfreigabe stehen in dem Kommentarfeld, das die Ansicht selbst zeigt.
 *
 * Erwartet $approvalState aus ApprovalRunService::state() und $approvalControls = [name (Name der Schaltflächen), form (ID des Formulars,
 * leer = umgebendes)].
 */

declare(strict_types=1);

use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;

if (!defined('ABSPATH')) {
    exit;
}

$apE = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$apDate = static fn (string $value): string => ($time = strtotime($value)) !== false ? date('d.m.Y H:i', $time) : $value;
$apButton = static fn (string $value, string $class, string $icon, string $label): string => '<button type="submit" class="btn btn-sm ' . $class . '"'
    . ($approvalControls['form'] !== '' ? ' form="' . $apE($approvalControls['form']) . '"' : '') . ' name="' . $apE($approvalControls['name']) . '" value="' . $value . '" formnovalidate>'
    . '<i class="ti ' . $icon . ' me-1" aria-hidden="true"></i>' . $apE($label) . '</button>';
$apRelease = $approvalState['release'];
?>
<div class="mb-3" role="group" aria-labelledby="approvalProgressTitle" data-approval-progress>
    <h3 class="h5 mb-2" id="approvalProgressTitle"><?= $apE(ApprovalStages::text('progress_title')) ?></h3>
    <ol class="list-unstyled mb-2">
        <?php foreach ($approvalState['stages'] as $apStage): ?>
            <li class="mb-2" data-approval-stage="<?= $apE($apStage['state']) ?>"<?= $apStage['state'] === 'current' ? ' aria-current="step"' : '' ?>>
                <span class="badge <?= ['done' => 'bg-green-lt', 'current' => 'bg-yellow-lt', 'open' => 'bg-secondary-lt'][$apStage['state']] ?>"><?= $apE(ApprovalStages::text('progress_' . $apStage['state'])) ?></span>
                <strong><?= $apE(ApprovalStages::text('progress_stage', $apStage['position'], $apStage['name'])) ?></strong>
                <span class="text-secondary small d-block"><?= $apE(ApprovalStages::text('progress_count', count($apStage['approvals']), $apStage['min_approvals'])) ?></span>
                <?php foreach ($apStage['approvals'] as $apApproval): ?>
                    <span class="small d-block"><?= $apE(implode(' · ', array_filter([$apApproval['name'], $apDate($apApproval['created_at'])]))) ?></span>
                <?php endforeach; ?>
            </li>
        <?php endforeach; ?>
    </ol>
    <?php foreach (array_filter([
        $apRelease !== null ? ApprovalStages::text($approvalState['approved'] ? 'progress_in_release' : 'progress_release', $apRelease['title']) : '',
        $approvalState['approved'] && $apRelease === null ? ApprovalStages::text('progress_ready') : '',
        $approvalState['refusal'],
        $approvalState['stuck'] ? ApprovalStages::text('progress_stuck') : '',
    ]) as $apHint): ?>
        <p class="form-hint mb-2"><?= $apE($apHint) ?></p>
    <?php endforeach; ?>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($approvalState['can_approve']): ?>
            <?= $apButton('approve', 'btn-success', 'ti-check', match (true) {
                !$approvalState['last'] => ApprovalStages::text('button_approve'),
                $apRelease !== null => ApprovalStages::text('button_approve_release', $apRelease['title']),
                default => ApprovalStages::text('button_approve_publish'),
            }) ?>
        <?php endif; ?>
        <?php if ($approvalState['can_publish']): ?>
            <?= $apButton('publish', 'btn-success', 'ti-world-upload', ApprovalStages::text('button_publish')) ?>
        <?php endif; ?>
        <?php if ($approvalState['can_return']): ?>
            <?= $apButton('return', 'btn-outline-warning', 'ti-arrow-back-up', ApprovalStages::text('button_return')) ?>
        <?php endif; ?>
    </div>
    <?php if ($approvalState['can_emergency']): ?>
        <details class="mt-2">
            <summary><?= $apE(ApprovalStages::text('emergency_title')) ?></summary>
            <p class="form-hint my-2"><?= $apE(ApprovalStages::text('emergency_hint', ApprovalRunService::REASON_MIN)) ?></p>
            <?= $apButton('emergency', 'btn-outline-danger', 'ti-alert-triangle', ApprovalStages::text('button_emergency')) ?>
        </details>
    <?php endif; ?>
</div>
