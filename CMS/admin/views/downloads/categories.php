<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – Kategorien verwalten.
 *
 * @var array<string, mixed> $dlData
 * @var string $csrfToken
 * @var callable $dlE
 * @var callable $dlT
 */

$dlList = (array) ($dlData['list'] ?? []);
$dlEdit = is_array($dlData['edit'] ?? null) ? $dlData['edit'] : null;
$dlV = static fn (string $key): string => $dlEdit !== null && is_scalar($dlEdit[$key] ?? null) ? (string) $dlEdit[$key] : '';
$dlHasImages = !empty($dlData['images_available']);
$dlMaySelect = !empty($dlData['may_select']);
$dlImageUrl = \CMS\Services\Downloads\DownloadRenderer::coverUrl($dlV('image_media'));
?>
<div class="row g-4">
    <div class="col-lg-7">
        <div class="card">
            <?php if ($dlList === []): ?>
                <div class="card-body text-secondary"><?= $dlT('downloads.admin.categories_empty') ?></div>
            <?php else: ?>
                <?php
                $bulkBar = $dlData['bulk'];
                $bulkUrl = '/admin/downloads';
                $bulkAction = 'bulk_categories';
                require __DIR__ . '/../partials/bulk-bar.php';
                ?>
                <div class="table-responsive"><table class="table table-vcenter card-table">
                    <thead><tr><th class="w-1"><?= $bulkBar->headCheckbox() ?></th><th><?= $dlT('downloads.admin.field_name') ?></th><th class="text-end"><?= $dlT('downloads.admin.col_downloads') ?></th><th><?= $dlT('downloads.admin.col_status') ?></th><th class="w-1"><span class="visually-hidden">Aktionen</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($dlList as $dlCategory): ?>
                        <tr>
                            <td><?= $bulkBar->checkbox((string) (int) $dlCategory['id'], (string) $dlCategory['name']) ?></td>
                            <td><?= $dlE(($dlCategory['icon'] ?? '') !== '' ? $dlCategory['icon'] . ' ' : '') ?><a href="<?= $dlE(DownloadsModule::url(['tab' => 'categories', 'edit' => (int) $dlCategory['id']])) ?>"><?= $dlE($dlCategory['name']) ?></a><div class="small text-secondary"><code><?= $dlE($dlCategory['slug']) ?></code></div></td>
                            <td class="text-end"><a href="<?= $dlE(DownloadsModule::url(['category' => (int) $dlCategory['id']])) ?>"><?= (int) ($dlCategory['item_count'] ?? 0) ?></a></td>
                            <td><?= $dlT(($dlCategory['status'] ?? 'active') === 'active' ? 'downloads.admin.category_active' : 'downloads.admin.category_inactive') ?></td>
                            <td>
                                <?php $dlSources = (int) ($dlData['source_counts'][(int) $dlCategory['id']] ?? 0); ?>
                                <?php if (!empty($dlData['sources_available'])): ?>
                                    <a class="btn btn-sm mb-1" href="<?= $dlE(DownloadSourcesModule::url(['action' => 'connect', 'category' => (int) $dlCategory['id']])) ?>"><i class="ti ti-brand-github me-1" aria-hidden="true"></i><?= $dlT('downloads.connections.connect') ?><span class="visually-hidden">: <?= $dlE($dlCategory['name']) ?></span></a>
                                    <?php if ($dlSources > 0): ?><div class="small mb-1"><a href="<?= $dlE(DownloadSourcesModule::url(['category' => (int) $dlCategory['id']])) ?>"><?= $dlT('downloads.connections.category_count_' . ($dlSources === 1 ? 'one' : 'many'), ...($dlSources === 1 ? [] : [$dlSources])) ?></a></div><?php endif; ?>
                                <?php endif; ?>
                                <form method="post" action="/admin/downloads?tab=categories" class="d-inline"<?php if ($dlSources === 0): // sonst fragt der Server nach und nennt die Verbindungen ?>

                                      data-confirm-title="<?= $dlT('downloads.admin.category_delete_title') ?>" data-confirm-message="<?= $dlE(sprintf((string) __('downloads.admin.category_delete_confirm'), (string) $dlCategory['name'])) ?>"
                                      data-confirm-text="<?= $dlT('downloads.admin.action_delete') ?>" data-confirm-class="btn-danger"<?php endif; ?>>
                                    <input type="hidden" name="csrf_token" value="<?= $dlE($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete_category">
                                    <input type="hidden" name="category_id" value="<?= (int) $dlCategory['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger"><?= $dlT('downloads.admin.action_delete') ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-lg-5">
        <form method="post" action="/admin/downloads?tab=categories" class="card"<?= $dlHasImages ? ' enctype="multipart/form-data"' : '' ?>>
            <input type="hidden" name="csrf_token" value="<?= $dlE($csrfToken) ?>">
            <input type="hidden" name="action" value="save_category">
            <input type="hidden" name="category_id" value="<?= $dlEdit !== null ? (int) $dlEdit['id'] : 0 ?>">
            <div class="card-header"><h2 class="card-title"><?= $dlT($dlEdit !== null ? 'downloads.admin.category_edit' : 'downloads.admin.category_new') ?></h2></div>
            <div class="card-body">
                <div class="mb-3"><label class="form-label required" for="dlCatName"><?= $dlT('downloads.admin.field_name') ?></label><input type="text" class="form-control" id="dlCatName" name="name" maxlength="190" required value="<?= $dlE($dlV('name')) ?>"></div>
                <div class="mb-3"><label class="form-label" for="dlCatSlug"><?= $dlT('downloads.admin.field_slug') ?></label><input type="text" class="form-control" id="dlCatSlug" name="slug" maxlength="190" value="<?= $dlE($dlV('slug')) ?>"></div>
                <div class="mb-3"><label class="form-label" for="dlCatDesc"><?= $dlT('downloads.admin.field_description') ?></label><textarea class="form-control" id="dlCatDesc" name="description" rows="3" maxlength="2000"><?= $dlE($dlV('description')) ?></textarea></div>
                <div class="row g-3">
                    <div class="col-6"><label class="form-label" for="dlCatIcon"><?= $dlT('downloads.admin.field_icon') ?></label><input type="text" class="form-control" id="dlCatIcon" name="icon" maxlength="64" value="<?= $dlE($dlV('icon')) ?>"></div>
                    <div class="col-6"><label class="form-label" for="dlCatSort"><?= $dlT('downloads.admin.field_sort') ?></label><input type="number" class="form-control" id="dlCatSort" name="sort_order" step="1" value="<?= (int) ($dlEdit['sort_order'] ?? 0) ?>"></div>
                </div>
                <?php if ($dlHasImages): ?>
                    <div class="mt-3">
                        <label class="form-label" for="dlCatImage"><?= $dlT('downloads.images.category') ?></label>
                        <div id="dlCatPreview" class="cms-dl-preview mb-2<?= $dlImageUrl === '' ? ' d-none' : '' ?>"><?php if ($dlImageUrl !== ''): ?><img src="<?= $dlE($dlImageUrl) ?>" alt=""><?php endif; ?></div>
                        <div class="input-group">
                            <input type="text" class="form-control" id="dlCatImage" name="image_media" maxlength="500" placeholder="/uploads/…" value="<?= $dlE($dlV('image_media')) ?>" aria-describedby="dlCatImageHint"<?= $dlMaySelect ? '' : ' disabled' ?>>
                            <?php if ($dlMaySelect): ?><button type="button" class="btn" id="dlCatPick" data-dl-js hidden><?= $dlT('downloads.images.pick') ?></button><?php endif; ?>
                        </div>
                        <div class="form-hint" id="dlCatImageHint"><?= $dlT('downloads.images.category_hint') ?></div>
                        <label class="form-label mt-2" for="dlCatFile"><?= $dlT('downloads.images.upload') ?></label>
                        <input type="file" class="form-control" id="dlCatFile" name="image_file" accept=".<?= $dlE(implode(',.', \CMS\Services\Downloads\DownloadImageService::EXTENSIONS)) ?>" data-dl-preview="dlCatPreview"<?= !empty($dlData['may_upload']) ? '' : ' disabled' ?>>
                        <?php if ($dlV('image_media') !== ''): ?><label class="form-check mt-2"><input class="form-check-input" type="checkbox" name="image_remove" value="1"><span class="form-check-label"><?= $dlT('downloads.images.category_remove') ?></span></label><?php endif; ?>
                    </div>
                <?php endif; ?>
                <label class="form-check mt-3"><input class="form-check-input" type="checkbox" name="inactive" value="1"<?= ($dlEdit['status'] ?? 'active') === 'inactive' ? ' checked' : '' ?>><span class="form-check-label"><?= $dlT('downloads.admin.category_hide') ?></span></label>
            </div>
            <div class="card-footer d-flex gap-2">
                <?php if ($dlEdit !== null): ?><a class="btn" href="/admin/downloads?tab=categories"><?= $dlT('downloads.admin.cancel') ?></a><?php endif; ?>
                <button type="submit" class="btn btn-primary ms-auto"><?= $dlT('downloads.admin.save') ?></button>
            </div>
        </form>
    </div>
</div>
<?php
if ($dlHasImages && $dlMaySelect) {
    $pickerListUrl = '/admin/downloads?action=images';
    $pickerAllowUpload = false;
    $pickerFilenamePrefix = '';
    $pickerTarget = 'path';
    $pickerRemoveButtonId = '';
    $pickerEmptyStateId = '';
    $pickerModalId = 'dlCatModal';
    $pickerOpenButtonId = 'dlCatPick';
    $pickerPreviewContainerId = 'dlCatPreview';
    $pickerInputId = 'dlCatImage';
    $pickerDialogTitle = __('downloads.images.category') . ': ' . __('downloads.images.pick');
    require __DIR__ . '/../partials/featured-image-picker.php';
}
