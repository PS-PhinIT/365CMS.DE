<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: alle Verbindungen und der Zugangsschlüssel (4.5.3).
 *
 * @var array<string, mixed> $dlData
 * @var callable $dlE
 * @var callable $dlT
 * @var callable $dlDate
 * @var callable $dsUrl
 * @var callable $dsForm
 */

$dsRows = (array) ($dlData['rows'] ?? []);
$dsCategory = (int) ($dlData['category'] ?? 0);
$dsCategories = (array) ($dlData['categories'] ?? []);
$dsToken = (string) ($dlData['token_state'] ?? 'none');
$dsStatusBadge = ['active' => 'bg-green-lt', 'paused' => 'bg-secondary-lt', 'question' => 'bg-yellow-lt', 'error' => 'bg-red-lt'];
?>
<div class="card mb-4">
    <div class="card-header d-flex flex-wrap gap-2">
        <h2 class="card-title"><?= $dlT('downloads.connections.title') ?></h2>
        <a class="btn btn-primary ms-auto" href="<?= $dsUrl(['action' => 'connect', 'category' => $dsCategory]) ?>"><i class="ti ti-brand-github me-1" aria-hidden="true"></i><?= $dlT('downloads.connections.connect') ?></a>
    </div>
    <div class="card-body">
        <p class="text-secondary mb-0"><?= $dlT('downloads.connections.intro') ?></p>
        <?php if ($dsCategory > 0): ?>
            <p class="mt-3 mb-0"><?= $dlT('downloads.connections.only_category', (string) ($dsCategories[$dsCategory] ?? '#' . $dsCategory)) ?> <a href="<?= $dsUrl() ?>"><?= $dlT('downloads.connections.show_all') ?></a></p>
        <?php endif; ?>
    </div>
    <?php if ($dsRows === []): ?>
        <div class="card-body border-top text-secondary"><?= $dlT('downloads.connections.empty') ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter table-mobile-md card-table">
                <thead><tr>
                    <th scope="col"><?= $dlT('downloads.connections.col_repository') ?></th>
                    <th scope="col"><?= $dlT('downloads.admin.col_category') ?></th>
                    <th scope="col"><?= $dlT('downloads.connections.col_entries') ?></th>
                    <th scope="col"><?= $dlT('downloads.connections.last_checked') ?></th>
                    <th scope="col"><?= $dlT('downloads.admin.col_status') ?></th>
                    <th scope="col" class="w-1"><span class="visually-hidden"><?= $dlT('downloads.admin.col_actions') ?></span></th>
                </tr></thead>
                <tbody>
                <?php foreach ($dsRows as $dsRow): ?>
                    <?php $dsCounts = $dsRow['counts']; ?>
                    <tr>
                        <td data-label="<?= $dlT('downloads.connections.col_repository') ?>">
                            <a class="text-break" href="<?= $dsUrl(['source' => $dsRow['id']]) ?>"><?= $dlE($dsRow['name'] . ($dsRow['sub_path'] !== '' ? '/' . $dsRow['sub_path'] : '')) ?></a>
                            <div class="small text-secondary"><?= $dlT('downloads.connections.kind_' . $dsRow['kind']) ?> · <?= $dlE($dsRow['branch']) ?></div>
                        </td>
                        <td data-label="<?= $dlT('downloads.admin.col_category') ?>"><?= $dsRow['category_id'] !== null && isset($dsCategories[$dsRow['category_id']]) ? $dlE($dsCategories[$dsRow['category_id']]) : '<span class="text-secondary">' . $dlT('downloads.connections.category_gone') . '</span>' ?></td>
                        <td data-label="<?= $dlT('downloads.connections.col_entries') ?>">
                            <?= (int) ($dsCounts['linked'] ?? 0) ?>
                            <?php if (($dsCounts['new'] ?? 0) > 0): ?><div class="small"><?= $dlT('downloads.connections.count_new', (int) $dsCounts['new']) ?></div><?php endif; ?>
                            <?php if (($dsCounts['missing'] ?? 0) > 0): ?><div class="small"><?= $dlT('downloads.connections.count_missing', (int) $dsCounts['missing']) ?></div><?php endif; ?>
                        </td>
                        <td data-label="<?= $dlT('downloads.connections.last_checked') ?>"><?= $dlE($dlDate($dsRow['last_success_at'])) ?></td>
                        <td data-label="<?= $dlT('downloads.admin.col_status') ?>">
                            <span class="badge <?= $dsStatusBadge[$dsRow['status']] ?? 'bg-secondary-lt' ?>"><?= $dlT('downloads.connections.status_' . $dsRow['status']) ?></span>
                            <div class="small text-secondary"><?= $dlT('downloads.connections.interval') ?>: <?= $dlT('downloads.connections.interval_' . $dsRow['sync_interval']) ?></div>
                        </td>
                        <td>
                            <?php if ($dsRow['status'] !== 'paused'): ?>
                                <?= $dsForm('source_sync', ' class="d-inline"', ['source' => $dsRow['id']]) ?><button type="submit" class="btn btn-sm"><?= $dlT('downloads.connections.sync_now') ?><span class="visually-hidden">: <?= $dlE($dsRow['name']) ?></span></button></form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card" id="dsToken">
    <div class="card-header"><h2 class="card-title"><?= $dlT('downloads.connections.token_title') ?></h2></div>
    <div class="card-body">
        <p><?= $dlT('downloads.connections.token_state_' . $dsToken) ?></p>
        <p class="text-secondary"><?= $dlT('downloads.connections.token_intro') ?></p>
        <div class="row g-3 align-items-end">
            <?= $dsForm('source_token', ' class="col-md-8" autocomplete="off"') ?>
                <label class="form-label" for="dsTokenField"><?= $dlT($dsToken === 'none' ? 'downloads.connections.token_field' : 'downloads.connections.token_field_new') ?></label>
                <div class="input-group">
                    <input type="password" class="form-control" id="dsTokenField" name="github_token" maxlength="1000" required autocomplete="new-password" spellcheck="false" aria-describedby="dsTokenHint">
                    <button type="submit" class="btn btn-primary"><?= $dlT('downloads.admin.save') ?></button>
                </div>
                <div class="form-hint" id="dsTokenHint"><?= $dlT('downloads.connections.token_hint') ?></div>
            </form>
            <?php if ($dsToken !== 'none'): ?>
                <?= $dsForm('source_token_delete', ' class="col-md-4"') ?><button type="submit" class="btn btn-outline-danger"><?= $dlT('downloads.connections.token_remove') ?></button></form>
            <?php endif; ?>
        </div>
    </div>
</div>
<p class="text-secondary small mt-4"><?= $dlT('downloads.connections.privacy') ?></p>
