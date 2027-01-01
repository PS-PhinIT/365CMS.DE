<?php
declare(strict_types=1);

/**
 * Freigaben und Aufgaben, Ansicht eines Inhalts (4.5.1): Unterschiede, Vorschau, Entscheidung, Verlauf und Notizen, ohne den Editor.
 *
 * @var array<string, mixed> $data aus ContentReviews::describe(), dazu `comment`
 * @var string $csrfToken
 */

use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\ApprovalSubject;
use CMS\Services\Content\Approval\ContentReviews;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Translation\LocaleRegistry;

if (!defined('ABSPATH')) {
    exit;
}

$crE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$crT = static fn (string $name, string|int ...$args): string => $crE(ContentReviews::text($name, ...$args));
$crD = static fn (string $name, string|int ...$args): string => $crE(ContentDraftService::text($name, ...$args));
$crDate = static fn (string $value): string => ($time = strtotime($value)) !== false ? date('d.m.Y H:i', $time) : $value;
$crDecision = $data['decision'];
$crIsDraft = $data['kind'] === ApprovalSubject::DRAFT;
$crChanges = ['added' => $crD('diff.added'), 'removed' => $crD('diff.removed'), 'changed' => $crD('diff.changed')];
/** @param array<int, array{op?: string, text?: string}> $segments */
$crSegments = static function (array $segments) use ($crE, $crD): string {
    $html = '';
    foreach ($segments as $segment) {
        $text = $crE($segment['text'] ?? '');
        $html .= $text === '' ? '' : match ($segment['op'] ?? 'eq') {
            'ins' => '<ins class="cms-diff-ins"><span class="visually-hidden">[' . $crD('diff.ins') . ': </span>' . $text . '<span class="visually-hidden">]</span></ins>',
            'del' => '<del class="cms-diff-del"><span class="visually-hidden">[' . $crD('diff.del') . ': </span>' . $text . '<span class="visually-hidden">]</span></del>',
            default => $text,
        };
    }

    return $html !== '' ? $html : '<span class="cms-revision-diff__empty">' . $crD('diff.empty') . '</span>';
};
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle"><a href="<?= $crE(ContentReviews::ROUTE) ?>"><?= $crT('back') ?></a></div>
        <h1 class="page-title mb-1 cms-review__title" dir="auto"><?= $crE($data['title']) ?></h1>
        <p class="text-secondary mb-0">
            <?= $crE(implode(' · ', array_filter([$data['type_label'], $data['author'] !== '' ? ContentReviews::text('by', $data['author']) : '']))) ?>
            <span class="badge <?= $crDecision['waiting'] ? 'bg-yellow-lt' : ($data['kind'] === ApprovalSubject::TRANSLATION ? 'bg-secondary-lt' : $crE(ContentStatus::badgeClass($data['status']))) ?> ms-1"><?= $crDecision['waiting'] ? $crT('state_waiting') : $crE(ContentStatus::label($data['status'])) ?></span>
            <?php if ($crIsDraft): ?><span class="badge bg-blue-lt"><?= $crT($crDecision['waiting'] ? 'badge_draft' : 'badge_draft_open') ?></span><?php endif; ?>
        </p>
        <?php if ($data['editor_url'] !== ''): ?><p class="mt-2 mb-0"><a class="btn btn-sm btn-outline-secondary" href="<?= $crE($data['editor_url']) ?>"><?= $crT('open_editor') ?></a></p><?php endif; ?>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <div class="row g-4">
            <div class="col-lg-8">
                <?php if ($data['submitted'] !== null): ?>
                    <div class="card mb-4"><div class="card-body">
                        <p class="mb-0"><?= $crT($data['submitted']['user_name'] !== '' ? 'submitted_by' : 'submitted_at', ...array_values(array_filter([$crDate($data['submitted']['created_at']), $data['submitted']['user_name']], static fn (string $part): bool => $part !== ''))) ?></p>
                        <?php if ($data['submitted']['comment'] !== ''): ?><p class="cms-reviews__note mt-2 mb-0" dir="auto" data-review-comment><?= $crE($data['submitted']['comment']) ?></p><?php endif; ?>
                    </div></div>
                <?php endif; ?>

                <?php if ($crIsDraft && $data['comparison'] !== null): ?>
                    <section class="card mb-4" aria-labelledby="reviewDiffTitle" data-review-diff>
                        <div class="card-header"><h2 class="card-title" id="reviewDiffTitle"><?= $crT('changes') ?></h2></div>
                        <div class="card-body cms-review__scroll" tabindex="0" role="region" aria-label="<?= $crD('compare_label') ?>">
                            <?php if (!$data['comparison']['has_changes']): ?><p class="mb-0"><?= $crD('unchanged') ?></p><?php endif; ?>
                            <?php foreach ($data['hints'] as $crHint): ?><p class="text-secondary"><?= $crE($crHint) ?></p><?php endforeach; ?>
                            <?php if ($data['comparison']['fields'] !== []): ?>
                                <dl class="cms-revision-fields">
                                    <?php foreach ($data['comparison']['fields'] as $crField): ?>
                                        <div class="cms-revision-fields__row">
                                            <dt class="cms-revision-fields__label"><?= $crE($crField['label']) ?></dt>
                                            <dd class="cms-revision-fields__value cms-revision-diff"><?= $crSegments($crField['segments']) ?></dd>
                                        </div>
                                    <?php endforeach; ?>
                                </dl>
                            <?php endif; ?>
                            <?php foreach ($data['comparison']['content'] as $crContent): ?>
                                <h3 class="h4 mt-3"><?= $crE($crContent['label']) ?></h3>
                                <?php if (!empty($crContent['note'])): ?><p><?= $crE($crContent['note']) ?></p><?php endif; ?>
                                <ol class="cms-revision-blocks">
                                    <?php foreach ($crContent['blocks'] ?? [] as $crBlock): ?>
                                        <?php if (!isset($crChanges[$crBlock['status'] ?? ''])) { continue; } ?>
                                        <li class="cms-revision-block is-<?= $crE($crBlock['status']) ?>">
                                            <div class="cms-revision-block__head">
                                                <span class="cms-revision-badge is-<?= $crE($crBlock['status']) ?>"><?= $crChanges[$crBlock['status']] ?></span>
                                                <span class="cms-revision-block__type"><?= $crE($crBlock['type_label'] ?? $crBlock['type'] ?? '') ?></span>
                                            </div>
                                            <div class="cms-revision-block__text cms-revision-diff"><?= $crSegments($crBlock['segments'] ?? []) ?></div>
                                        </li>
                                    <?php endforeach; ?>
                                </ol>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endif; ?>

                <section class="card mb-4" aria-labelledby="reviewPreviewTitle">
                    <div class="card-header"><h2 class="card-title" id="reviewPreviewTitle"><?= $crT('preview') ?></h2></div>
                    <div class="card-body">
                        <p class="text-secondary"><?= $crT($crIsDraft ? 'preview_hint_draft' : 'preview_hint') ?></p>
                        <?php foreach ($data['previews'] as $crLocale => $crPreview): ?>
                            <?php if (count($data['previews']) > 1): ?><h3 class="h4"><?= $crE(LocaleRegistry::label($crLocale)) ?></h3><?php endif; ?>
                            <iframe class="cms-review__preview" src="<?= $crE($crPreview) ?>" title="<?= $crT('preview_title', LocaleRegistry::label($crLocale)) ?>" sandbox="allow-same-origin" loading="lazy" referrerpolicy="no-referrer"></iframe>
                        <?php endforeach; ?>
                        <details class="mt-3" data-review-overview<?= $crIsDraft ? '' : ' open' ?>>
                            <summary><?= $crT('overview') ?></summary>
                            <?php if ($data['overview']['fields'] !== []): ?>
                                <dl class="cms-revision-fields mt-2">
                                    <?php foreach ($data['overview']['fields'] as $crField): ?>
                                        <div class="cms-revision-fields__row">
                                            <dt class="cms-revision-fields__label"><?= $crE($crField['label']) ?></dt>
                                            <dd class="cms-revision-fields__value cms-revision-diff"><?= $crE($crField['text']) ?></dd>
                                        </div>
                                    <?php endforeach; ?>
                                </dl>
                            <?php endif; ?>
                            <?php foreach ($data['overview']['content'] as $crContent): ?>
                                <h3 class="h4 mt-3"><?= $crE($crContent['label']) ?></h3>
                                <ol class="cms-revision-blocks">
                                    <?php foreach ($crContent['blocks'] as $crBlock): ?>
                                        <li class="cms-revision-block">
                                            <div class="cms-revision-block__head"><span class="cms-revision-block__type"><?= $crE($crBlock['type']) ?></span></div>
                                            <div class="cms-revision-block__text cms-revision-diff"><?= $crE($crBlock['text']) ?></div>
                                        </li>
                                    <?php endforeach; ?>
                                </ol>
                            <?php endforeach; ?>
                        </details>
                    </div>
                </section>
            </div>

            <div class="col-lg-4">
                <section class="card mb-4" aria-labelledby="reviewDecisionTitle" id="reviewDecision">
                    <div class="card-header"><h2 class="card-title" id="reviewDecisionTitle"><?= $crT('decision') ?></h2></div>
                    <div class="card-body">
                        <?php if (!$crDecision['waiting']): ?>
                            <p class="text-secondary mb-0"><?= $crT('nothing_waiting') ?></p>
                        <?php else: ?>
                            <?php if ($crDecision['reason'] !== ''): ?><p data-review-reason><?= $crE($crDecision['reason']) ?></p><?php endif; ?>
                            <form method="post" action="<?= $crE($data['url']) ?>" data-review-form>
                                <input type="hidden" name="csrf_token" value="<?= $crE($csrfToken) ?>">
                                <input type="hidden" name="type" value="<?= $crE($data['type']) ?>">
                                <input type="hidden" name="id" value="<?= (int) $data['id'] ?>">
                                <input type="hidden" name="locale" value="<?= $crE($data['locale']) ?>">
                                <input type="hidden" name="subject" value="<?= $crE($data['kind']) ?>">
                                <?php foreach ($crDecision['seen'] as $crName => $crValue): ?>
                                    <input type="hidden" name="<?= $crE($crName) ?>" value="<?= $crE($crValue) ?>">
                                <?php endforeach; ?>
                                <?php if ($crDecision['can_approve'] || $crDecision['can_return'] || ($crDecision['stages']['can_publish'] ?? false) || ($crDecision['stages']['can_emergency'] ?? false)): ?>
                                    <div class="mb-3">
                                        <label class="form-label" for="reviewComment"><?= $crT('comment') ?></label>
                                        <textarea class="form-control" id="reviewComment" name="comment" rows="3" dir="auto" maxlength="<?= ContentWorkflow::COMMENT_MAX ?>" aria-describedby="reviewCommentHint"><?= $crE($data['comment']) ?></textarea>
                                        <div class="form-hint" id="reviewCommentHint"><?= $crT('comment_hint') ?></div>
                                    </div>
                                <?php endif; ?>
                                <?php if ($crDecision['stages'] !== null): ?>
                                    <?php $approvalState = $crDecision['stages']; $approvalControls = ['name' => 'decision', 'form' => '']; require __DIR__ . '/../partials/content-approval-progress.php'; ?>
                                <?php else: ?>
                                    <div class="d-flex flex-wrap gap-2">
                                        <?php if ($crDecision['can_approve']): ?><button type="submit" class="btn btn-success" name="decision" value="approve"><i class="ti ti-check me-1" aria-hidden="true"></i><?= $crDecision['live'] ? $crE(ApprovalStages::text('button_approve_publish')) : $crD('review.approve') ?></button><?php endif; ?>
                                        <?php if ($crDecision['can_return']): ?><button type="submit" class="btn btn-outline-warning" name="decision" value="return"><i class="ti ti-arrow-back-up me-1" aria-hidden="true"></i><?= $crE(ApprovalStages::text('button_return')) ?></button><?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </form>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="card mb-4" aria-labelledby="reviewHistoryTitle">
                    <div class="card-header"><h2 class="card-title" id="reviewHistoryTitle"><?= $crT('history') ?></h2></div>
                    <div class="card-body">
                        <?php if ($data['history'] === []): ?><p class="text-secondary mb-0"><?= $crT('history_empty') ?></p><?php else: ?>
                            <ol class="list-unstyled mb-0 cms-workflow-history">
                                <?php foreach ($data['history'] as $crEvent): ?>
                                    <li class="mb-2">
                                        <strong><?= $crE(ContentWorkflow::actionLabel($crEvent['action'])) ?></strong>
                                        <span class="text-secondary small d-block"><?= $crE(implode(' · ', array_filter([$crDate($crEvent['created_at']), $crEvent['user_name']]))) ?></span>
                                        <?php if ($crEvent['comment'] !== '' && !in_array($crEvent['action'], [ContentWorkflow::ACTION_PREVIEW_CREATED, ContentWorkflow::ACTION_PREVIEW_REVOKED], true)): ?>
                                            <span class="d-block small cms-reviews__note" dir="auto"><?= $crE($crEvent['comment']) ?></span>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
        </div>

        <?php
        $contentNotes = ['type' => $data['type'], 'id' => $data['id'], 'author_id' => $data['author_id'], 'page' => $data['url'], 'locales' => []];
        foreach ($data['notes'] as $crLocale => $crText) {
            $contentNotes['locales'][$crLocale] = ['content' => $crText, 'editor' => ''] + (count($data['notes']) > 1 ? ['label' => LocaleRegistry::label($crLocale)] : []);
        }
        require __DIR__ . '/../partials/content-notes.php';
        ?>
    </div>
</div>
