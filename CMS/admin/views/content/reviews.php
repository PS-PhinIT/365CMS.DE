<?php
declare(strict_types=1);

/**
 * Freigaben und Aufgaben, Listen (4.5.1).
 *
 * @var array<string, mixed> $data view, tab, items, with_done, pagination, counts
 */

use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\ContentReviews;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Notes\ContentNoteService;
use CMS\Services\Content\Translation\LocaleRegistry;

if (!defined('ABSPATH')) {
    exit;
}

$crE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$crT = static fn (string $name, string|int ...$args): string => $crE(ContentReviews::text($name, ...$args));
$crTab = (string) $data['tab'];
$crDate = static fn (string $value): string => ($time = strtotime($value)) !== false ? date('d.m.Y H:i', $time) : '–';
$crTypeLabel = static fn (array $item): string => ContentWorkflow::typeLabel($item['type']) . (!in_array($item['locale'], ['', 'de'], true) ? ' (' . LocaleRegistry::label($item['locale']) . ')' : '');
$crTabUrl = static fn (string $tab): string => ContentReviews::ROUTE . ($tab !== 'review' ? '?tab=' . $tab : '');
$crStates = ['waiting' => 'bg-yellow-lt', 'approved' => 'bg-blue-lt', 'published' => 'bg-green-lt', 'returned' => 'bg-orange-lt', 'withdrawn' => 'bg-secondary-lt', 'deleted' => 'bg-red-lt', 'draft' => 'bg-secondary-lt'];
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle"><?= $crT('pretitle') ?></div>
        <h1 class="page-title mb-1"><?= $crT('title') ?></h1>
        <p class="text-secondary mb-0"><?= $crT('intro') ?></p>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>

        <div class="card cms-reviews">
            <nav class="card-header" aria-label="<?= $crT('tabs') ?>">
                <ul class="nav nav-tabs card-header-tabs cms-reviews__tabs">
                    <?php foreach ($data['counts'] as $crName => $crCount): ?>
                        <li class="nav-item">
                            <a class="nav-link<?= $crTab === $crName ? ' active' : '' ?>" href="<?= $crE($crTabUrl($crName)) ?>"<?= $crTab === $crName ? ' aria-current="page"' : '' ?> data-review-tab="<?= $crE($crName) ?>"><?= $crT('tab_' . $crName) ?>
                                <?php if ($crCount > 0): ?><span class="badge bg-secondary-lt ms-2"><?= (int) $crCount ?><span class="visually-hidden"> <?= $crT('count_open') ?></span></span><?php endif; ?></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </nav>
            <div class="card-body">
                <h2 class="h3 mb-1"><?= $crT('tab_' . $crTab) ?></h2>
                <p class="text-secondary mb-0"><?= $crT('hint_' . $crTab) ?></p>
                <?php if (in_array($crTab, ['tasks', 'mentions'], true)): ?>
                    <p class="mt-2 mb-0"><a href="<?= $crE($crTabUrl($crTab) . ($data['with_done'] ? '' : '&done=1')) ?>"><?= $crT($data['with_done'] ? 'hide_done' : 'show_done') ?></a></p>
                <?php endif; ?>
            </div>
            <?php if ($data['items'] === []): ?>
                <div class="card-body border-top"><p class="text-secondary mb-0" data-reviews-empty><?= $crT('empty_' . $crTab) ?></p></div>
            <?php else: ?>
                <ul class="list-group list-group-flush cms-reviews__list">
                    <?php foreach ($data['items'] as $crItem): ?>
                        <?php
                        $crNote = in_array($crTab, ['tasks', 'mentions'], true);
                        $crUrl = ($crItem['visible'] ?? true) ? ContentReviews::url($crItem['type'], $crNote ? $crItem['content_id'] : $crItem['id'], $crItem['locale']) . ($crNote ? '#contentNote-' . $crItem['id'] : '') : '';
                        $crTitle = $crItem['title'] !== '' ? $crItem['title'] : ContentReviews::text('untitled', $crNote ? $crItem['content_id'] : $crItem['id']);
                        $crStage = $crItem['stage'] ?? null;
                        $crMeta = match ($crTab) {
                            'review' => [$crTypeLabel($crItem), $crItem['author_name'] !== '' ? ContentReviews::text('by', $crItem['author_name']) : '', ContentReviews::text('submitted_at', $crDate($crItem['submitted_at']))],
                            'submitted' => [$crTypeLabel($crItem), ContentReviews::text('submitted_at', $crDate($crItem['submitted_at']))],
                            default => [$crTypeLabel($crItem), $crItem['author'], $crDate($crItem['created_at'])],
                        };
                        ?>
                        <li class="list-group-item" data-review-item="<?= $crE($crItem['type'] . ':' . $crItem['id'] . ':' . $crItem['locale']) ?>">
                            <div class="cms-reviews__item">
                                <div class="cms-reviews__main">
                                    <?php if (!($crItem['visible'] ?? true)): ?>
                                        <span class="text-secondary"><?= $crT($crItem['state'] === 'deleted' ? 'hidden_deleted' : 'hidden_title') ?></span>
                                    <?php elseif (($crItem['state'] ?? '') === 'deleted'): ?>
                                        <strong><?= $crE($crTitle) ?></strong>
                                    <?php else: ?>
                                        <a class="fw-bold" href="<?= $crE($crUrl) ?>"><?= $crE($crTitle) ?></a>
                                    <?php endif; ?>
                                    <?php if ($crNote): ?><p class="cms-reviews__note" dir="auto"><?= $crE(mb_strimwidth($crItem['body'], 0, 300, '…')) ?></p><?php endif; ?>
                                    <p class="small text-secondary mb-0"><?= $crE(implode(' · ', array_filter($crMeta))) ?></p>
                                </div>
                                <div class="cms-reviews__badges">
                                    <?php if (!empty($crItem['draft'])): ?><span class="badge bg-blue-lt"><?= $crT('badge_draft') ?></span><?php endif; ?>
                                    <?php if (isset($crItem['state'])): ?><span class="badge <?= $crStates[$crItem['state']] ?? 'bg-secondary-lt' ?>"><?= $crT('state_' . $crItem['state']) ?></span><?php endif; ?>
                                    <?php if (!empty($crItem['approved'])): ?><span class="badge bg-green-lt"><?= $crT('badge_ready') ?></span>
                                    <?php elseif ($crStage !== null): ?><span class="badge bg-yellow-lt"><?= $crE(ApprovalStages::text('progress_stage', $crStage['position'], $crStage['name'])) ?></span><?php endif; ?>
                                    <?php if (($crItem['due_on'] ?? '') !== ''): ?><span class="badge <?= $crItem['overdue'] ? 'bg-red-lt' : 'bg-secondary-lt' ?>"><?= $crE(ContentNoteService::text('due_on') . ' ' . ContentNoteService::date($crItem['due_on']) . ($crItem['overdue'] ? ', ' . ContentNoteService::text('overdue') : '')) ?></span><?php endif; ?>
                                    <?php if (($crItem['status'] ?? '') === ContentNoteService::STATUS_DONE): ?><span class="badge bg-green-lt"><?= $crE(ContentNoteService::text('done')) ?></span><?php endif; ?>
                                </div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php
                $listPagination = $data['pagination'];
                $listPaginationUrl = ContentReviews::ROUTE;
                $listPaginationQuery = ['tab' => $crTab !== 'review' ? $crTab : '', 'done' => $data['with_done'] ? '1' : ''];
                $listPaginationSizes = [];
                $listPaginationLabel = ContentReviews::text('entries');
                require __DIR__ . '/../partials/list-pagination.php';
                ?>
            <?php endif; ?>
        </div>
    </div>
</div>
