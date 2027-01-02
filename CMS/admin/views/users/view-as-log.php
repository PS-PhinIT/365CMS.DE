<?php
declare(strict_types=1);

/**
 * Protokoll „Als Benutzer ansehen“, Liste der Ansichten (4.5.4).
 *
 * @var array<string, mixed> $data ViewAsLogModule::listData()
 */

use CMS\Services\ViewAs\ViewAsPage;

if (!defined('ABSPATH')) {
    exit;
}

$vaE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$vaT = static fn (string $key, array $replace = []): string => $vaE(ViewAsPage::text('log.' . $key, $replace));
$vaRoute = ViewAsLogModule::ROUTE;
$vaReady = !empty($data['ready']);
$vaFilter = $data['filter'] ?? [];
$vaDays = (int) ($data['retention_days'] ?? 180);
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle"><?= $vaT('pretitle') ?></div>
        <h1 class="page-title mb-1"><?= $vaT('title') ?></h1>
        <p class="text-secondary mb-0"><?= $vaT('intro') ?></p>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <?php if (!$vaReady): ?>
            <div class="alert alert-warning" role="status" data-view-as-not-ready><?= $vaT('not_ready') ?></div>
        <?php else: ?>
            <div class="alert alert-info" role="note" data-view-as-state="<?= $data['enabled'] ? 'on' : 'off' ?>">
                <div><?= $data['enabled'] ? '' : $vaT('off') . ' ' ?><?= $vaT($vaDays > 0 ? 'retention_days' : 'retention_none', ['{days}' => (string) $vaDays]) ?>
                    <a class="alert-link ms-1" href="/admin/user-settings#view-as"><?= $vaT('settings') ?></a>
                    <a class="alert-link ms-2" href="/admin/security-audit#log-retention"><?= $vaE(ViewAsPage::text('setting.retention_link')) ?></a></div>
            </div>
            <div class="card">
                <form method="get" action="<?= $vaRoute ?>" class="card-body border-bottom" role="search" aria-label="<?= $vaT('filter') ?>" data-view-as-filter>
                    <div class="row g-3 align-items-end">
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label" for="viewAsAdmin"><?= $vaT('admin') ?></label>
                            <select class="form-select" id="viewAsAdmin" name="admin">
                                <option value=""><?= $vaT('admin_all') ?></option>
                                <?php foreach ($data['admins'] as $vaId => $vaName): ?><option value="<?= (int) $vaId ?>"<?= $vaFilter['admin'] === $vaId ? ' selected' : '' ?>><?= $vaE($vaName) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label" for="viewAsTarget"><?= $vaT('target') ?></label>
                            <input type="search" class="form-control" id="viewAsTarget" name="target" maxlength="100" value="<?= $vaE($vaFilter['target']) ?>" placeholder="<?= $vaT('target_hint') ?>">
                        </div>
                        <?php foreach (['from', 'to'] as $vaField): ?>
                            <div class="col-6 col-lg-3">
                                <label class="form-label" for="viewAs-<?= $vaField ?>"><?= $vaT($vaField) ?></label>
                                <input type="date" class="form-control" id="viewAs-<?= $vaField ?>" name="<?= $vaField ?>" value="<?= $vaE($vaFilter[$vaField]) ?>">
                            </div>
                        <?php endforeach; ?>
                        <div class="col-sm-6 col-lg-4">
                            <label class="form-label" for="viewAsState"><?= $vaT('state') ?></label>
                            <select class="form-select" id="viewAsState" name="state">
                                <option value=""><?= $vaT('state_all') ?></option>
                                <?php foreach (ViewAsLogModule::STATES as $vaState): ?><option value="<?= $vaState ?>"<?= $vaFilter['state'] === $vaState ? ' selected' : '' ?>><?= $vaT('state.' . $vaState) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-6 col-lg-4">
                            <label class="form-check mb-2">
                                <input type="checkbox" class="form-check-input" name="blocked" value="1"<?= $vaFilter['blocked'] === 1 ? ' checked' : '' ?>>
                                <span class="form-check-label"><?= $vaT('blocked_only') ?></span>
                            </label>
                        </div>
                        <div class="col-auto d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-primary"><?= $vaT('apply') ?></button>
                            <?php if ($data['filtered']): ?><a class="btn btn-outline-secondary" href="<?= $vaRoute ?>"><?= $vaT('reset') ?></a><?php endif; ?>
                        </div>
                    </div>
                </form>
                <?php if ($data['items'] === []): ?>
                    <div class="card-body"><p class="text-secondary mb-0" data-view-as-empty><?= $vaT($data['filtered'] ? 'empty_filter' : 'empty') ?></p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter table-mobile-md card-table">
                            <thead><tr><?php foreach (['col_started', 'admin', 'target', 'col_reason', 'col_end', 'col_requests'] as $vaColumn): ?><th scope="col"><?= $vaT($vaColumn) ?></th><?php endforeach; ?></tr></thead>
                            <tbody>
                                <?php foreach ($data['items'] as $vaItem): ?>
                                    <tr data-view="<?= $vaItem['id'] ?>">
                                        <td class="text-nowrap" data-label="<?= $vaT('col_started') ?>"><a href="<?= $vaRoute ?>?id=<?= $vaItem['id'] ?>" aria-label="<?= $vaT('details_name', ['{date}' => $vaItem['started']]) ?>"><?= $vaE($vaItem['started']) ?></a></td>
                                        <td class="text-break" data-label="<?= $vaT('admin') ?>"><?= $vaE($vaItem['admin']) ?></td>
                                        <td class="text-break" data-label="<?= $vaT('target') ?>"><?php if ($vaItem['target_id'] > 0): ?><a href="/admin/users?action=edit&amp;id=<?= $vaItem['target_id'] ?>"><?= $vaE($vaItem['target']) ?></a><?php else: ?><?= $vaE($vaItem['target']) ?><?php endif; ?></td>
                                        <td class="text-break" data-label="<?= $vaT('col_reason') ?>"><?= $vaE($vaItem['reason']) ?></td>
                                        <td data-label="<?= $vaT('col_end') ?>"><?= $vaE($vaItem['ended']) ?><div class="small text-secondary"><?= $vaT('state.' . $vaItem['state']) ?></div></td>
                                        <td data-label="<?= $vaT('col_requests') ?>"><?= $vaItem['requests'] ?><?php if ($vaItem['blocked'] > 0): ?><div class="small text-secondary"><?= $vaT('blocked_count', ['{count}' => (string) $vaItem['blocked']]) ?></div><?php endif; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php
                    $listPagination = $data['pagination'];
                    $listPaginationUrl = $vaRoute;
                    $listPaginationQuery = array_filter($vaFilter);
                    $listPaginationSizes = [];
                    $listPaginationLabel = ViewAsPage::text('log.views');
                    require __DIR__ . '/../partials/list-pagination.php';
                    ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
