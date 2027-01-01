<?php
declare(strict_types=1);

/**
 * Eingegangene Dateien, Liste (4.5.2).
 *
 * @var array<string, mixed> $data UploadInboxModule::listData()
 * @var string $csrfToken
 */

use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadInbox;

if (!defined('ABSPATH')) {
    exit;
}

$uiE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$uiT = static fn (string $key, array $replace = []): string => $uiE(UploadInboxModule::text($key, $replace));
$uiBadges = ['new' => 'bg-blue-lt', 'accepted' => 'bg-green-lt', 'rejected' => 'bg-secondary-lt'];
$uiReady = !empty($data['ready']);
$uiFilter = $data['filter'] ?? [];
$uiQuery = array_filter(['status' => $uiFilter['status'] ?? '', 'access' => $uiFilter['access_mode'] ?? '', 'invitation' => $uiFilter['invitation_id'] ?? 0, 'q' => $uiFilter['search'] ?? '']);
$uiTotal = array_sum($data['counts'] ?? []);
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle"><?= $uiT('pretitle') ?></div>
        <h1 class="page-title mb-1"><?= $uiT('title') ?></h1>
        <p class="text-secondary mb-0"><?= $uiT('intro') ?></p>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <?php if (!$uiReady): ?>
            <div class="alert alert-warning" role="status" data-upload-not-ready><?= $uiT('not_ready') ?></div>
        <?php elseif ($uiTotal === 0): ?>
            <div class="card"><div class="card-body"><p class="text-secondary mb-0" data-upload-empty><?= $uiT('empty') ?></p></div></div>
        <?php else: ?>
            <div class="alert alert-info" role="note" data-upload-scanner="<?= $data['scanner'] ? 'on' : 'off' ?>"><?= $uiT($data['scanner'] ? 'scanner' : 'no_scanner') ?></div>
            <div class="card">
                <nav class="card-header" aria-label="<?= $uiT('col_status') ?>">
                    <ul class="nav nav-tabs card-header-tabs">
                        <?php foreach (['' => $uiTotal] + $data['counts'] as $uiStatus => $uiCount): ?>
                            <?php $uiHref = http_build_query(array_diff_key($uiQuery, ['status' => 1]) + ($uiStatus !== '' ? ['status' => $uiStatus] : [])); ?>
                            <li class="nav-item"><a class="nav-link<?= $uiFilter['status'] === $uiStatus ? ' active' : '' ?>" href="<?= $uiE(UploadInbox::ROUTE . ($uiHref !== '' ? '?' . $uiHref : '')) ?>"<?= $uiFilter['status'] === $uiStatus ? ' aria-current="page"' : '' ?>><?= $uiT($uiStatus === '' ? 'all' : 'status.' . $uiStatus) ?> <span class="badge bg-secondary-lt ms-2"><?= (int) $uiCount ?></span></a></li>
                        <?php endforeach; ?>
                    </ul>
                </nav>
                <form method="get" action="<?= $uiE(UploadInbox::ROUTE) ?>" class="card-body border-bottom" role="search" aria-label="<?= $uiT('filter') ?>" data-upload-filter>
                    <?php if ($uiFilter['status'] !== ''): ?><input type="hidden" name="status" value="<?= $uiE($uiFilter['status']) ?>"><?php endif; ?>
                    <div class="row g-3 align-items-end">
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label" for="uploadAccess"><?= $uiT('access') ?></label>
                            <select class="form-select" id="uploadAccess" name="access">
                                <option value=""><?= $uiT('access_all') ?></option>
                                <?php foreach (PublicUploadSettings::ACCESS_MODES as $uiMode): ?><option value="<?= $uiE($uiMode) ?>"<?= $uiFilter['access_mode'] === $uiMode ? ' selected' : '' ?>><?= $uiT('access.' . $uiMode) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($data['invitations'] !== []): ?>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="uploadInvitation"><?= $uiT('invitation') ?></label>
                                <select class="form-select" id="uploadInvitation" name="invitation">
                                    <option value=""><?= $uiT('invitation_all') ?></option>
                                    <?php foreach ($data['invitations'] as $uiId => $uiLabel): ?><option value="<?= (int) $uiId ?>"<?= $uiFilter['invitation_id'] === (int) $uiId ? ' selected' : '' ?>><?= $uiE($uiLabel) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                        <div class="col-sm-6 col-lg-4">
                            <label class="form-label" for="uploadSearch"><?= $uiT('search') ?></label>
                            <input type="search" class="form-control" id="uploadSearch" name="q" maxlength="100" value="<?= $uiE($uiFilter['search']) ?>" placeholder="<?= $uiT('search_hint') ?>">
                        </div>
                        <div class="col-auto d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-primary"><?= $uiT('apply') ?></button>
                            <?php if (array_diff_key($uiQuery, ['status' => 1]) !== []): ?><a class="btn btn-outline-secondary" href="<?= $uiE(UploadInbox::ROUTE . ($uiFilter['status'] !== '' ? '?status=' . $uiFilter['status'] : '')) ?>"><?= $uiT('reset') ?></a><?php endif; ?>
                        </div>
                    </div>
                </form>
                <?php if ($data['items'] === []): ?>
                    <div class="card-body"><p class="text-secondary mb-0" data-upload-empty><?= $uiT('empty_filter') ?></p></div>
                <?php else: ?>
                    <?php $bulkBar = $data['bulk']; $bulkUrl = UploadInbox::ROUTE; $bulkAll = 'd-md-none'; require __DIR__ . '/../partials/bulk-bar.php'; ?>
                    <?php if ($data['folders'] !== []): ?>
                        <div class="card-body border-bottom py-2 d-flex flex-wrap align-items-center gap-2">
                            <label class="small" for="uploadBulkFolder"><?= $uiT('bulk_folder') ?></label>
                            <select class="form-select form-select-sm w-auto mw-100" id="uploadBulkFolder" name="folder" form="<?= $uiE($bulkBar->form) ?>">
                                <?php foreach ($data['folders'] as $uiPath => $uiLabel): ?><option value="<?= $uiE($uiPath) ?>"><?= $uiE($uiLabel) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter table-mobile-md card-table">
                            <thead><tr><th scope="col" class="w-1"><?= $bulkBar->headCheckbox() ?></th><?php foreach (['submission', 'sender', 'files', 'status', 'received'] as $uiColumn): ?><th scope="col"><?= $uiT('col_' . $uiColumn) ?></th><?php endforeach; ?></tr></thead>
                            <tbody>
                                <?php foreach ($data['items'] as $uiItem): ?>
                                    <tr data-submission="<?= (int) $uiItem['id'] ?>">
                                        <td><?= $bulkBar->checkbox((string) $uiItem['id'], (string) $uiItem['reference']) ?></td>
                                        <td data-label="<?= $uiT('col_submission') ?>"><a href="<?= $uiE(UploadInboxModule::detailUrl((int) $uiItem['id'])) ?>"><?= $uiE($uiItem['reference']) ?></a>
                                            <div class="small text-secondary text-break"><?= $uiT('access.' . $uiItem['access_mode']) ?><?= (string) $uiItem['invitation_label'] !== '' ? ': ' . $uiE($uiItem['invitation_label']) : '' ?></div></td>
                                        <td class="text-break" data-label="<?= $uiT('col_sender') ?>"><?= $uiE(UploadInboxModule::sender($uiItem)) ?></td>
                                        <td data-label="<?= $uiT('col_files') ?>"><?= $uiE(UploadInboxModule::filesLabel((int) $uiItem['file_count'], (int) $uiItem['total_bytes'])) ?></td>
                                        <td data-label="<?= $uiT('col_status') ?>"><span class="badge <?= $uiBadges[$uiItem['status']] ?? 'bg-secondary-lt' ?>"><?= $uiT('status.' . $uiItem['status']) ?></span></td>
                                        <td class="text-nowrap" data-label="<?= $uiT('col_received') ?>"><?= $uiE(date('d.m.Y H:i', (int) strtotime((string) $uiItem['created_at']))) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php
                    $listPagination = $data['pagination'];
                    $listPaginationUrl = UploadInbox::ROUTE;
                    $listPaginationQuery = $uiQuery;
                    $listPaginationSizes = [];
                    $listPaginationLabel = UploadInboxModule::text('submissions');
                    require __DIR__ . '/../partials/list-pagination.php';
                    ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
