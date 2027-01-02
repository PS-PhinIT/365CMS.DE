<?php
declare(strict_types=1);

/**
 * Protokoll „Als Benutzer ansehen“, eine Ansicht mit ihren Aufrufen (4.5.4).
 *
 * @var array<string, mixed> $data ViewAsLogModule::detailData()
 */

use CMS\Services\ViewAs\ViewAsPage;

if (!defined('ABSPATH')) {
    exit;
}

$vaE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$vaT = static fn (string $key, array $replace = []): string => $vaE(ViewAsPage::text('log.' . $key, $replace));
$vaRoute = ViewAsLogModule::ROUTE;
$vaView = $data['view'];
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle"><?= $vaT('title') ?></div>
        <h1 class="page-title mb-1"><?= $vaT('detail_title', ['{date}' => $vaView['started']]) ?></h1>
        <p class="mb-0"><a href="<?= $vaRoute ?>"><?= $vaT('back') ?></a></p>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <div class="card mb-3">
            <div class="card-body">
                <dl class="row mb-0" data-view-as-view="<?= $vaView['id'] ?>">
                    <dt class="col-sm-3"><?= $vaT('admin') ?></dt><dd class="col-sm-9 text-break"><?= $vaE($vaView['admin']) ?></dd>
                    <dt class="col-sm-3"><?= $vaT('target') ?></dt><dd class="col-sm-9 text-break"><?php if ($vaView['target_id'] > 0): ?><a href="/admin/users?action=edit&amp;id=<?= $vaView['target_id'] ?>"><?= $vaE($vaView['target']) ?></a><?php else: ?><?= $vaE($vaView['target']) ?><?php endif; ?></dd>
                    <dt class="col-sm-3"><?= $vaT('col_reason') ?></dt><dd class="col-sm-9 text-break"><?= $vaE($vaView['reason']) ?></dd>
                    <dt class="col-sm-3"><?= $vaT('col_end') ?></dt><dd class="col-sm-9"><?= $vaE(trim($vaView['ended'] . ' ' . ViewAsPage::text('log.state.' . $vaView['state']))) ?></dd>
                    <dt class="col-sm-3"><?= $vaT('col_requests') ?></dt><dd class="col-sm-9 mb-0"><?= $vaView['requests'] ?><?= $vaView['blocked'] > 0 ? ', ' . $vaT('blocked_count', ['{count}' => (string) $vaView['blocked']]) : '' ?></dd>
                </dl>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><h2 class="card-title"><?= $vaT('requests') ?></h2></div>
            <form method="get" action="<?= $vaRoute ?>" class="card-body border-bottom" aria-label="<?= $vaT('filter') ?>">
                <input type="hidden" name="id" value="<?= $vaView['id'] ?>">
                <p class="text-secondary"><?= $vaT('requests_hint') ?></p>
                <div class="row g-3 align-items-end">
                    <div class="col-sm-6 col-lg-3">
                        <label class="form-label" for="viewAsResult"><?= $vaT('result') ?></label>
                        <select class="form-select" id="viewAsResult" name="result">
                            <option value=""><?= $vaT('result_all') ?></option>
                            <?php foreach (['allowed', 'blocked'] as $vaResult): ?><option value="<?= $vaResult ?>"<?= $data['result'] === $vaResult ? ' selected' : '' ?>><?= $vaT('result.' . $vaResult) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-auto"><button type="submit" class="btn btn-primary"><?= $vaT('apply') ?></button></div>
                </div>
            </form>
            <?php if ($data['requests'] === []): ?>
                <div class="card-body"><p class="text-secondary mb-0" data-view-as-empty><?= $vaT($data['result'] !== '' ? 'empty_filter' : 'requests_empty') ?></p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter table-mobile-md card-table">
                        <thead><tr><?php foreach (['col_time', 'col_method', 'col_path', 'result'] as $vaColumn): ?><th scope="col"><?= $vaT($vaColumn) ?></th><?php endforeach; ?></tr></thead>
                        <tbody>
                            <?php foreach ($data['requests'] as $vaRequest): ?>
                                <tr data-result="<?= $vaRequest['result'] ?>">
                                    <td class="text-nowrap" data-label="<?= $vaT('col_time') ?>"><?= $vaE($vaRequest['time']) ?></td>
                                    <td data-label="<?= $vaT('col_method') ?>"><?= $vaE($vaRequest['method']) ?></td>
                                    <td class="text-break" data-label="<?= $vaT('col_path') ?>"><?= $vaE($vaRequest['path']) ?></td>
                                    <td data-label="<?= $vaT('result') ?>"><span class="badge <?= $vaRequest['result'] === 'blocked' ? 'bg-red-lt' : 'bg-green-lt' ?>"><?= $vaT('result.' . $vaRequest['result']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                $listPagination = $data['pagination'];
                $listPaginationUrl = $vaRoute;
                $listPaginationQuery = array_filter(['id' => $vaView['id'], 'result' => $data['result']]);
                $listPaginationSizes = [];
                $listPaginationLabel = ViewAsPage::text('log.requests');
                require __DIR__ . '/../partials/list-pagination.php';
                ?>
            <?php endif; ?>
        </div>
    </div>
</div>
