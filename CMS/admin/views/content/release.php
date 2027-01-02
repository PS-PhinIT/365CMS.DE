<?php
declare(strict_types=1);

/**
 * Ein Release-Paket (4.5.1): Inhalte mit Prüfung, Veröffentlichen, Zeitplan, Rücknahme, Angaben.
 *
 * @var array<string, mixed> $data release, items, report (bei veröffentlichten Paketen die Prüfung der Rücknahme, null nach der Frist), seen (Stand der Einträge)
 */

use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\Releases\ReleaseRepository;
use CMS\Services\Content\Releases\ReleaseRunner;
use CMS\Services\Content\Releases\ReleaseService;

if (!defined('ABSPATH')) {
    exit;
}

$rlE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$rlT = static fn (string $name, string|int ...$args): string => $rlE(ReleaseService::text($name, ...$args));
$rlDate = static fn (mixed $value): string => ($time = strtotime((string) $value)) !== false ? date('d.m.Y H:i', $time) : '–';
$rlBadges = ['draft' => 'bg-secondary-lt', 'scheduled' => 'bg-blue-lt', 'published' => 'bg-green-lt', 'failed' => 'bg-red-lt', 'reverted' => 'bg-orange-lt'];
$rlRelease = $data['release'];
$rlStatus = (string) $rlRelease['status'];
$rlReport = $data['report'];
$rlItems = $data['items'];
$rlHiddenItems = !empty($data['hidden']);
$rlDraft = $rlStatus === ReleaseRepository::DRAFT;
$rlScheduled = $rlStatus === ReleaseRepository::SCHEDULED;
$rlPublished = $rlStatus === ReleaseRepository::PUBLISHED;
$rlAt = $rlScheduled ? (strtotime((string) $rlRelease['scheduled_at']) ?: 0) : 0;
$rlDone = in_array($rlStatus, [ReleaseRepository::PUBLISHED, ReleaseRepository::REVERTED], true);
$rlOpenSteps = $rlDone ? count(array_filter($rlItems, static fn (array $item): bool => $item['announced_at'] === '')) : 0;
$rlHidden = static fn (string $action): string => '<input type="hidden" name="csrf_token" value="' . $rlE($csrfToken) . '"><input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="release_id" value="' . (int) $rlRelease['id'] . '">';
$rlUrl = ReleaseService::ROUTE . '?id=' . $rlRelease['id'];
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl d-flex flex-wrap justify-content-between align-items-start gap-3">
        <div>
            <div class="page-pretitle"><a href="<?= $rlE(ReleaseService::ROUTE) ?>"><?= $rlT('title') ?></a></div>
            <h1 class="page-title mb-1 text-break" dir="auto"><?= $rlE($rlRelease['title']) ?></h1>
            <p class="mb-0"><span class="badge <?= $rlBadges[$rlStatus] ?? 'bg-secondary-lt' ?>" data-release-status="<?= $rlE($rlStatus) ?>"><?= $rlT('status_' . $rlStatus) ?></span>
                <?php if ($rlDone): ?><span class="text-secondary ms-2"><?= $rlT('published_at', $rlDate($rlRelease['published_at'])) ?></span><?php endif; ?>
                <?php if ($rlStatus === ReleaseRepository::REVERTED): ?><span class="text-secondary ms-2"><?= $rlT('reverted_at', $rlDate($rlRelease['reverted_at'])) ?></span><?php endif; ?>
                <?php if ($rlScheduled): ?><span class="text-secondary ms-2" data-release-at="<?= $rlE(date(DATE_ATOM, $rlAt)) ?>"><?= $rlT('scheduled_for', $rlDate($rlRelease['scheduled_at']), date_default_timezone_get()) ?></span><?php endif; ?></p>
        </div>
        <?php if (($rlDraft || $rlScheduled) && $rlItems !== [] && !$rlHiddenItems): ?>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn" href="<?= $rlE($rlUrl) ?>"><i class="ti ti-refresh me-1" aria-hidden="true"></i><?= $rlT('check_again') ?></a>
                <?php if ($rlReport['ok']): ?>
                    <form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>" data-release-publish>
                        <?= $rlHidden('publish') ?>
                        <input type="hidden" name="seen" value="<?= $rlE($data['seen']) ?>">
                        <button type="submit" class="btn btn-primary" data-cms-confirm-modal data-cms-confirm-title="<?= $rlT('publish_question') ?>" data-cms-confirm-message="<?= $rlT('publish_hint', count($rlItems)) ?>" data-cms-confirm-text="<?= $rlT('publish') ?>" data-cms-confirm-class="btn-primary"><i class="ti ti-world-upload me-1" aria-hidden="true"></i><?= $rlT('publish') ?></button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <?php if ((string) $rlRelease['description'] !== ''): ?><p class="text-break"><?= nl2br($rlE($rlRelease['description'])) ?></p><?php endif; ?>
        <?php if ($rlHiddenItems): ?><div class="alert alert-info" role="status" data-release-hidden><?= $rlT('area_hidden') ?></div><?php endif; ?>
        <?php if ($rlOpenSteps > 0 && !$rlHiddenItems): ?><div class="alert alert-info" role="status" data-release-steps>
            <?php if ($rlRelease['announce_attempts'] < ReleaseRunner::MAX_ANNOUNCEMENTS): ?><?= $rlT('steps_open', $rlOpenSteps) ?>
            <?php else: ?>
                <p class="mb-2"><?= $rlT('steps_given_up', $rlOpenSteps) ?></p>
                <form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>"><?= $rlHidden('retry') ?><button type="submit" class="btn btn-sm"><?= $rlT('steps_retry') ?></button></form>
            <?php endif; ?>
        </div><?php endif; ?>

        <?php if ($rlStatus === ReleaseRepository::FAILED): ?>
            <div class="alert alert-danger" role="status">
                <p class="mb-2"><strong><?= $rlT('failed_hint') ?></strong><?= ReleaseService::lastError($rlRelease) !== '' ? '<br>' . $rlE(ReleaseService::lastError($rlRelease)) : '' ?></p>
                <?php if (!$rlHiddenItems): ?><form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>"><?= $rlHidden('reopen') ?><button type="submit" class="btn btn-sm"><?= $rlT('reopen') ?></button></form><?php endif; ?>
            </div>
        <?php elseif (!$rlDone && $rlReport !== null && $rlItems !== []): ?>
            <div class="alert alert-<?= $rlReport['ok'] ? 'success' : 'warning' ?>" role="status" data-release-check="<?= $rlReport['ok'] ? 'ok' : 'blocked' ?>">
                <?= $rlReport['ok'] ? $rlT('check_ok') : ($rlReport['blocked'] > 0 ? ($rlReport['blocked'] === 1 ? $rlT('check_blocked_one') : $rlT('check_blocked_many', $rlReport['blocked'])) : $rlT('check_blocked')) ?>
                <?php if ($rlReport['general'] !== []): ?><ul class="mb-0 mt-2 ps-3"><?php foreach ($rlReport['general'] as $rlReason): ?><li><?= $rlE($rlReason['text']) ?></li><?php endforeach; ?></ul><?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!$rlHiddenItems && ($rlScheduled || ($rlDraft && $rlItems !== [] && $rlReport['ok']))): ?>
            <div class="card mb-4" data-release-schedule>
                <div class="card-header"><h2 class="card-title"><?= $rlT('schedule_title') ?></h2></div>
                <div class="card-body">
                    <p><?= $rlT($rlScheduled ? 'schedule_running' : 'schedule_intro') ?></p>
                    <form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>" class="row g-3 align-items-end">
                        <?= $rlHidden('schedule') ?>
                        <input type="hidden" name="seen" value="<?= $rlE($data['seen']) ?>">
                        <div class="col-sm-auto">
                            <label class="form-label required" for="releaseDate"><?= $rlT('field_date') ?></label>
                            <input type="date" class="form-control" id="releaseDate" name="date" required value="<?= $rlScheduled ? date('Y-m-d', $rlAt) : '' ?>" aria-describedby="releaseScheduleHint">
                        </div>
                        <div class="col-sm-auto">
                            <label class="form-label required" for="releaseTime"><?= $rlT('field_time') ?></label>
                            <input type="time" class="form-control" id="releaseTime" name="time" required value="<?= $rlScheduled ? date('H:i', $rlAt) : '' ?>" aria-describedby="releaseScheduleHint">
                        </div>
                        <div class="col-sm-auto"><button type="submit" class="btn"><?= $rlT($rlScheduled ? 'reschedule' : 'schedule') ?></button></div>
                    </form>
                    <p class="form-hint mt-3 mb-0" id="releaseScheduleHint"><?= $rlT('schedule_hint', date_default_timezone_get()) ?></p>
                    <?php if ($rlScheduled): ?>
                        <form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>" class="border-top mt-3 pt-3">
                            <?= $rlHidden('unschedule') ?>
                            <p class="form-hint"><?= $rlT('unschedule_hint') ?></p>
                            <button type="submit" class="btn btn-sm"><?= $rlT('unschedule') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($rlPublished && !$rlHiddenItems): ?>
            <div class="card mb-4" data-release-revert="<?= $rlReport === null ? 'expired' : ($rlReport['ok'] ? 'ok' : 'blocked') ?>">
                <div class="card-header"><h2 class="card-title"><?= $rlT('revert_title') ?></h2></div>
                <div class="card-body">
                    <?php if ($rlReport === null): ?>
                        <p class="text-secondary mb-0"><?= $rlT('revert_expired') ?></p>
                    <?php else: ?>
                        <p><?= $rlT('revert_intro', $rlDate(date('Y-m-d H:i:s', (int) strtotime((string) $rlRelease['published_at'] . ' +' . CollaborationData::UNDO_DAYS . ' days')))) ?></p>
                        <?php if ($rlReport['ok']): ?>
                            <form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>">
                                <?= $rlHidden('revert') ?>
                                <button type="submit" class="btn btn-outline-danger" data-cms-confirm-modal data-cms-confirm-title="<?= $rlT('revert_question') ?>" data-cms-confirm-message="<?= $rlT('revert_confirm', count($rlItems)) ?>" data-cms-confirm-text="<?= $rlT('revert') ?>" data-cms-confirm-class="btn-danger"><?= $rlT('revert') ?></button>
                            </form>
                        <?php else: ?>
                            <div class="alert alert-warning mb-0" role="status"><?= $rlT('revert_not_possible') ?>
                                <?php if ($rlReport['general'] !== []): ?><ul class="mb-0 mt-2 ps-3"><?php foreach ($rlReport['general'] as $rlReason): ?><li><?= $rlE($rlReason['text']) ?></li><?php endforeach; ?></ul><?php endif; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="card mb-4">
            <div class="card-header"><h2 class="card-title"><?= $rlT('items_title', count($rlItems)) ?></h2></div>
            <?php if ($rlItems === []): ?>
                <div class="card-body"><p class="text-secondary mb-0" data-release-empty><?= $rlT($rlHiddenItems ? 'area_empty' : 'items_empty') ?></p></div>
            <?php else: ?>
                <form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>">
                    <?= $rlHidden('remove') ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead><tr><?php if ($rlDraft): ?><th scope="col" class="w-1"><span class="visually-hidden"><?= $rlT('col_select') ?></span></th><?php endif; ?><th scope="col"><?= $rlT('col_content') ?></th><th scope="col"><?= $rlT('col_action') ?></th><?php if ($rlReport !== null): ?><th scope="col"><?= $rlT($rlDone ? 'col_revert' : 'col_check') ?></th><?php endif; ?></tr></thead>
                            <tbody>
                                <?php foreach ($rlItems as $rlItem): ?>
                                    <?php $rlTitle = $rlItem['title'] !== '' ? $rlItem['title'] : '#' . $rlItem['content_id']; $rlNotes = ContentReleasesModule::notes($rlReport, $rlItem['id']); ?>
                                    <tr data-release-item="<?= $rlItem['id'] ?>">
                                        <?php if ($rlDraft): ?><td><input class="form-check-input" type="checkbox" name="items[]" value="<?= $rlItem['id'] ?>" aria-label="<?= $rlT('select', $rlTitle) ?>"></td><?php endif; ?>
                                        <td><?= $rlItem['edit_url'] !== '' ? '<a href="' . $rlE($rlItem['edit_url']) . '">' . $rlE($rlTitle) . '</a>' : $rlE($rlTitle) ?><div class="small text-secondary"><?= $rlE($rlItem['label']) ?></div></td>
                                        <td><?= $rlT('action_' . $rlItem['action']) ?></td>
                                        <?php if ($rlReport !== null): ?>
                                            <td>
                                                <?php if ($rlNotes['blocks'] === [] && $rlNotes['warnings'] === []): ?><span class="text-success"><i class="ti ti-check me-1" aria-hidden="true"></i><?= $rlT($rlDone ? 'item_revertible' : 'item_ok') ?></span><?php endif; ?>
                                                <?php foreach ($rlNotes['blocks'] as $rlNote): ?><div class="text-danger" data-release-block><i class="ti ti-alert-triangle me-1" aria-hidden="true"></i><?= $rlE($rlNote) ?></div><?php endforeach; ?>
                                                <?php foreach ($rlNotes['warnings'] as $rlNote): ?><div class="small text-secondary" data-release-warning><?= $rlT('hint') ?> <?= $rlE($rlNote) ?></div><?php endforeach; ?>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($rlDraft): ?><div class="card-footer"><button type="submit" class="btn btn-sm"><?= $rlT('remove') ?></button></div><?php endif; ?>
                </form>
            <?php endif; ?>
        </div>

        <?php if (!$rlDone && !$rlHiddenItems): ?>
            <details class="card cms-collapsible-card mb-4">
                <summary class="card-header cms-collapsible-card__summary"><span class="card-title"><?= $rlT('edit_title') ?></span><span class="cms-collapsible-card__chevron" aria-hidden="true"></span></summary>
                <div class="card-body">
                    <form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>">
                        <?= $rlHidden('rename') ?>
                        <label class="form-label required" for="releaseTitle"><?= $rlT('field_title') ?></label>
                        <input type="text" class="form-control mb-3" id="releaseTitle" name="title" maxlength="<?= ReleaseService::TITLE_MAX ?>" required value="<?= $rlE($rlRelease['title']) ?>">
                        <label class="form-label" for="releaseDescription"><?= $rlT('field_description') ?></label>
                        <textarea class="form-control mb-3" id="releaseDescription" name="description" rows="3" maxlength="<?= ReleaseService::DESCRIPTION_MAX ?>"><?= $rlE($rlRelease['description']) ?></textarea>
                        <button type="submit" class="btn btn-primary"><?= $rlT('save') ?></button>
                    </form>
                    <form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>" class="border-top mt-4 pt-3">
                        <?= $rlHidden('delete') ?>
                        <p class="form-hint"><?= $rlT('delete_hint') ?></p>
                        <button type="submit" class="btn btn-outline-danger" data-cms-confirm-modal data-cms-confirm-title="<?= $rlT('delete_question') ?>" data-cms-confirm-message="<?= $rlT('delete_hint') ?>" data-cms-confirm-text="<?= $rlT('delete') ?>" data-cms-confirm-class="btn-danger"><?= $rlT('delete') ?></button>
                    </form>
                </div>
            </details>
        <?php endif; ?>
    </div>
</div>
