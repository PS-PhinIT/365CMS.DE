<?php
declare(strict_types=1);

/**
 * Release-Pakete, Liste und Anlegen (4.5.1).
 *
 * @var array<string, mixed> $data status, counts, list{items, total, page, pages}
 */

use CMS\Services\Content\Releases\ReleaseRepository;
use CMS\Services\Content\Releases\ReleaseService;

if (!defined('ABSPATH')) {
    exit;
}

$rlE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$rlT = static fn (string $name, string|int ...$args): string => $rlE(ReleaseService::text($name, ...$args));
$rlDate = static fn (mixed $value): string => ($time = strtotime((string) $value)) !== false ? date('d.m.Y H:i', $time) : '–';
$rlBadges = ['draft' => 'bg-secondary-lt', 'scheduled' => 'bg-blue-lt', 'published' => 'bg-green-lt', 'failed' => 'bg-red-lt', 'reverted' => 'bg-orange-lt'];
$rlList = $data['list'];
$rlTotal = array_sum($data['counts']);
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle"><?= $rlT('pretitle') ?></div>
        <h1 class="page-title mb-1"><?= $rlT('title') ?></h1>
        <p class="text-secondary mb-0"><?= $rlT('intro') ?></p>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>

        <form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>" class="card mb-4" data-release-create>
            <div class="card-header"><h2 class="card-title"><?= $rlT('create_title') ?></h2></div>
            <div class="card-body">
                <input type="hidden" name="csrf_token" value="<?= $rlE($csrfToken) ?>">
                <input type="hidden" name="action" value="create">
                <div class="row g-3">
                    <div class="col-md-5">
                        <label class="form-label required" for="releaseTitle"><?= $rlT('field_title') ?></label>
                        <input type="text" class="form-control" id="releaseTitle" name="title" maxlength="<?= ReleaseService::TITLE_MAX ?>" required>
                    </div>
                    <div class="col-md-7">
                        <label class="form-label" for="releaseDescription"><?= $rlT('field_description') ?></label>
                        <textarea class="form-control" id="releaseDescription" name="description" rows="1" maxlength="<?= ReleaseService::DESCRIPTION_MAX ?>"></textarea>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary mt-3"><?= $rlT('create') ?></button>
            </div>
        </form>

        <div class="card">
            <?php if ($rlTotal > 0): ?>
                <nav class="card-header" aria-label="<?= $rlT('filter') ?>">
                    <ul class="nav nav-tabs card-header-tabs">
                        <?php foreach (['' => $rlTotal] + array_intersect_key($data['counts'], array_flip(ReleaseRepository::STATUSES)) as $rlStatus => $rlCount): ?>
                            <li class="nav-item"><a class="nav-link<?= $data['status'] === $rlStatus ? ' active' : '' ?>" href="<?= $rlE(ReleaseService::ROUTE . ($rlStatus !== '' ? '?status=' . $rlStatus : '')) ?>"<?= $data['status'] === $rlStatus ? ' aria-current="page"' : '' ?>><?= $rlT($rlStatus === '' ? 'status_all' : 'status_' . $rlStatus) ?> <span class="badge bg-secondary-lt ms-2"><?= (int) $rlCount ?></span></a></li>
                        <?php endforeach; ?>
                    </ul>
                </nav>
            <?php endif; ?>
            <?php if ($rlList['items'] === []): ?>
                <div class="card-body"><p class="text-secondary mb-0" data-releases-empty><?= $rlT($rlTotal > 0 ? 'list_empty_filter' : 'list_empty') ?></p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table">
                        <thead><tr><th scope="col"><?= $rlT('col_release') ?></th><th scope="col"><?= $rlT('col_status') ?></th><th scope="col"><?= $rlT('col_items') ?></th><th scope="col"><?= $rlT('col_creator') ?></th><th scope="col"><?= $rlT('col_changed') ?></th></tr></thead>
                        <tbody>
                            <?php foreach ($rlList['items'] as $rlItem): ?>
                                <tr data-release="<?= $rlItem['id'] ?>">
                                    <td><a href="<?= $rlE(ReleaseService::ROUTE . '?id=' . $rlItem['id']) ?>"><?= $rlE($rlItem['title']) ?></a>
                                        <?php if ($rlItem['status'] === ReleaseRepository::FAILED && ($rlError = ReleaseService::lastError($rlItem)) !== ''): ?><div class="small text-danger"><?= $rlE($rlError) ?></div><?php endif; ?></td>
                                    <td><span class="badge <?= $rlBadges[$rlItem['status']] ?? 'bg-secondary-lt' ?>"><?= $rlT('status_' . $rlItem['status']) ?></span>
                                        <?php $rlWhen = match ($rlItem['status']) { ReleaseRepository::SCHEDULED => $rlItem['scheduled_at'], ReleaseRepository::PUBLISHED => $rlItem['published_at'], ReleaseRepository::REVERTED => $rlItem['reverted_at'], default => null }; ?>
                                        <?php if ($rlWhen !== null): ?><div class="small text-secondary"><?= $rlE($rlDate($rlWhen)) ?></div><?php endif; ?></td>
                                    <td><?= $rlItem['items'] ?><?php if (!empty($rlItem['hidden'])): ?><div class="small text-secondary"><?= $rlT('area_more') ?></div><?php endif; ?></td>
                                    <td><?= $rlE($rlItem['creator'] !== '' ? $rlItem['creator'] : '–') ?></td>
                                    <td class="text-nowrap"><?= $rlE($rlDate($rlItem['updated_at'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                $listPagination = ['page' => $rlList['page'], 'pages' => $rlList['pages'], 'per_page' => 25, 'total' => $rlList['total']];
                $listPaginationUrl = ReleaseService::ROUTE;
                $listPaginationQuery = ['status' => $data['status']];
                $listPaginationSizes = [];
                $listPaginationLabel = ReleaseService::text('title');
                require __DIR__ . '/../partials/list-pagination.php';
                ?>
            <?php endif; ?>
        </div>
    </div>
</div>
