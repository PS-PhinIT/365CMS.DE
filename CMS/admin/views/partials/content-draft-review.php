<?php
declare(strict_types=1);

/**
 * Freigabe und Vorschau der Arbeitsfassung (4.5.0), Teil von content-draft.php. Alle Schaltflächen senden das Editorformular, damit
 * Eingaben nicht verloren gehen; nur „Vorschau“ hat ein eigenes (content-draft-preview-form.php) und öffnet ein neues Fenster.
 *
 * Erwartet $draftState, $draftText und $draftEscape. Optional $draftPreviewLocales: Sprachen der Vorschau => Zusatz an der Beschriftung.
 */

use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\DraftEditor;

if (!defined('ABSPATH')) {
    exit;
}

$draftReview = $draftState['review'] ?? null;
if (!is_array($draftReview)) {
    return;
}
$draftPreviews = $draftPreviewLocales ?? [$draftState['locale'] !== '' ? $draftState['locale'] : 'de' => ''];
$draftHistory = $draftState['exists'] ? ContentWorkflow::instance()->history($draftReview['type'], (int) $draftState['id'], 20, $draftState['locale']) : [];
$draftLinks = $draftState['exists'] ? ContentWorkflow::instance()->activePreviewLinks($draftReview['type'], (int) $draftState['id'], $draftState['locale']) : [];
$draftDate = static fn (string $value): string => ($time = strtotime($value)) !== false ? date('d.m.Y H:i', $time) : $value;
// Der letzte Schritt sagt, wie es zum jetzigen Stand kam: von wem eingereicht oder warum zurückgegeben.
$draftSteps = [ContentWorkflow::ACTION_DRAFT_SUBMITTED, ContentWorkflow::ACTION_DRAFT_RETURNED, ContentWorkflow::ACTION_DRAFT_WITHDRAWN, ContentWorkflow::ACTION_DRAFT_PUBLISHED, ContentWorkflow::ACTION_DRAFT_DISCARDED];
$draftLast = array_values(array_filter($draftHistory, static fn (array $event): bool => in_array($event['action'], $draftSteps, true)))[0] ?? null;
$draftLastAction = $draftReview['pending'] ? ContentWorkflow::ACTION_DRAFT_SUBMITTED : ContentWorkflow::ACTION_DRAFT_RETURNED;
$draftLast = $draftLast !== null && $draftLast['action'] === $draftLastAction ? $draftLast : null;
?>
<div class="cms-draft-panel__review" role="group" aria-labelledby="draftReviewTitle" data-draft-review>
    <h3 class="cms-draft-panel__heading" id="draftReviewTitle"><?php echo $draftEscape($draftText('review.title')); ?>
        <?php if ($draftReview['pending']): ?><span class="badge bg-yellow-lt ms-1"><?php echo $draftEscape($draftText('review.badge')); ?></span><?php endif; ?>
    </h3>
    <?php if ($draftLast !== null): ?>
        <p class="cms-edit-guard__text"><?php echo $draftEscape($draftText($draftReview['pending'] ? 'review.submitted' : 'review.returned', $draftDate($draftLast['created_at']), $draftLast['user_name'] !== '' ? $draftLast['user_name'] : '–')); ?>
            <?php if ($draftLast['comment'] !== ''): ?><br><span class="d-block mt-1" data-draft-review-comment><?php echo nl2br($draftEscape($draftLast['comment'])); ?></span><?php endif; ?>
        </p>
    <?php endif; ?>
    <?php if ($draftReview['pending']): ?>
        <?php foreach (array_filter([
            'review_expired_pending' => $draftReview['expired'],
            'review.changed' => $draftReview['can_submit'],
            'review.involved' => $draftReview['stages'] === null && !$draftReview['expired'] && $draftReview['right'] && $draftReview['involved'] && !$draftReview['alone'],
            'review.alone' => $draftReview['stages'] === null && !$draftReview['expired'] && $draftReview['alone'],
            'review.waiting' => $draftReview['stages'] === null && !$draftReview['expired'] && !$draftReview['right'],
            'review.save_withdraws' => !$draftReview['right'],
        ]) as $draftHint => $draftApplies): ?>
            <p class="cms-edit-guard__text"><?php echo $draftEscape($draftText($draftHint)); ?></p>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php if ($draftReview['stages'] !== null): ?>
        <?php $approvalState = $draftReview['stages']; $approvalControls = ['name' => DraftEditor::FIELD_WORKFLOW, 'form' => '']; require __DIR__ . '/content-approval-progress.php'; ?>
    <?php endif; ?>
    <?php if ($draftReview['can_return'] || $draftReview['can_submit'] || ($draftReview['stages']['can_emergency'] ?? false)): ?>
        <div class="mb-2">
            <label class="form-label" for="draftReviewComment"><?php echo $draftEscape($draftText('review.comment')); ?></label>
            <textarea class="form-control" id="draftReviewComment" name="<?php echo DraftEditor::FIELD_COMMENT; ?>" rows="2" maxlength="<?php echo ContentWorkflow::COMMENT_MAX; ?>" aria-describedby="draftReviewCommentHint"><?php echo $draftEscape($draftState['comment'] ?? ''); ?></textarea>
            <div class="form-hint" id="draftReviewCommentHint"><?php echo $draftEscape($draftText($draftReview['can_return'] ? 'review.comment_required' : 'review.comment_hint')); ?></div>
        </div>
    <?php endif; ?>
    <div class="cms-edit-guard__actions mb-3">
        <?php if ($draftReview['can_review'] && $draftReview['stages'] === null): ?>
            <button type="submit" class="btn btn-sm btn-success" name="<?php echo DraftEditor::FIELD_WORKFLOW; ?>" value="approve" formnovalidate><i class="ti ti-check me-1" aria-hidden="true"></i><?php echo $draftEscape($draftText($draftState['live'] ? 'review.approve_publish' : 'review.approve')); ?></button>
        <?php endif; ?>
        <?php if ($draftReview['can_return'] && $draftReview['stages'] === null): ?>
            <button type="submit" class="btn btn-sm btn-outline-warning" name="<?php echo DraftEditor::FIELD_WORKFLOW; ?>" value="return" formnovalidate><i class="ti ti-arrow-back-up me-1" aria-hidden="true"></i><?php echo $draftEscape($draftText('review.return')); ?></button>
        <?php elseif ($draftReview['can_submit']): ?>
            <button type="submit" class="btn btn-sm btn-outline-primary" name="<?php echo DraftEditor::FIELD_WORKFLOW; ?>" value="submit"><i class="ti ti-send me-1" aria-hidden="true"></i><?php echo $draftEscape($draftText($draftReview['pending'] ? 'review.resubmit' : 'review.submit')); ?></button>
        <?php endif; ?>
        <?php if ($draftReview['can_withdraw']): ?>
            <button type="submit" class="btn btn-sm btn-outline-secondary" name="<?php echo DraftEditor::FIELD_WORKFLOW; ?>" value="withdraw" formnovalidate><?php echo $draftEscape($draftText('review.withdraw')); ?></button>
        <?php endif; ?>
    </div>

    <h3 class="cms-draft-panel__heading"><?php echo $draftEscape($draftText('preview.title')); ?></h3>
    <p class="form-hint mb-2"><?php echo $draftEscape($draftText('preview.hint', (int) (ContentWorkflow::PREVIEW_TTL_SECONDS / 86400))); ?></p>
    <div class="cms-edit-guard__actions mb-2">
        <?php foreach ($draftPreviews as $draftPreviewLocale => $draftPreviewSuffix): ?>
            <?php $draftPreviewSuffix = $draftPreviewSuffix !== '' ? ' (' . $draftPreviewSuffix . ')' : ''; ?>
            <button type="submit" class="btn btn-sm btn-outline-secondary" form="draftPreviewForm" name="locale" value="<?php echo $draftEscape($draftPreviewLocale); ?>"><i class="ti ti-eye me-1" aria-hidden="true"></i><?php echo $draftEscape($draftText('preview.open') . $draftPreviewSuffix); ?><span class="visually-hidden"> <?php echo $draftEscape($draftText('new_tab')); ?></span></button>
            <button type="submit" class="btn btn-sm btn-outline-secondary" name="<?php echo DraftEditor::FIELD_WORKFLOW; ?>" value="preview_link:<?php echo $draftEscape($draftPreviewLocale); ?>"><i class="ti ti-link me-1" aria-hidden="true"></i><?php echo $draftEscape($draftText('preview.create') . $draftPreviewSuffix); ?></button>
        <?php endforeach; ?>
        <?php if ($draftLinks !== []): ?>
            <button type="submit" class="btn btn-sm btn-outline-danger" name="<?php echo DraftEditor::FIELD_WORKFLOW; ?>" value="preview_revoke"><i class="ti ti-link-off me-1" aria-hidden="true"></i><?php echo $draftEscape($draftText('preview.revoke', count($draftLinks))); ?></button>
        <?php endif; ?>
    </div>
    <?php if ($draftLinks !== []): ?>
        <ul class="list-unstyled small mb-3">
            <?php foreach ($draftLinks as $draftLink): ?>
                <li><?php echo $draftEscape($draftText($draftLink['created_by_name'] !== '' ? 'preview.valid_by' : 'preview.valid', $draftDate($draftLink['expires_at']), $draftLink['created_by_name'])); ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php // Bei Beiträgen, Seiten und Einträgen steht der Verlauf im Bereich „Freigabe“. ?>
    <?php if ($draftState['locale'] !== '' && $draftHistory !== []): ?>
        <details class="cms-edit-guard__compare">
            <summary><?php echo $draftEscape($draftText('review.history')); ?></summary>
            <ol class="list-unstyled mb-0 cms-workflow-history">
                <?php foreach ($draftHistory as $draftEvent): ?>
                    <li class="mb-2">
                        <strong><?php echo $draftEscape(ContentWorkflow::actionLabel($draftEvent['action'])); ?></strong>
                        <span class="text-secondary small d-block"><?php echo $draftEscape(implode(' · ', array_filter([$draftDate($draftEvent['created_at']), $draftEvent['user_name']]))); ?></span>
                        <?php if ($draftEvent['comment'] !== '' && !in_array($draftEvent['action'], [ContentWorkflow::ACTION_PREVIEW_CREATED, ContentWorkflow::ACTION_PREVIEW_REVOKED], true)): ?>
                            <span class="d-block small"><?php echo nl2br($draftEscape($draftEvent['comment'])); ?></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        </details>
    <?php endif; ?>
</div>
