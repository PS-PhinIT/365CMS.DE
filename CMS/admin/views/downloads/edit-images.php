<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – Abschnitt „Bilder“ (4.5.3): Download-Bild und bis zu 20 Screenshots mit Reihenfolge und Texten.
 * Ohne JavaScript bedienbar: Dateifelder, Pfade als Text, Nummer für die Reihenfolge, Kästchen zum Entfernen.
 *
 * @var array<string, mixed> $dlData
 * @var array<string, mixed> $dlItem
 * @var bool $dlIsTrash
 * @var callable $dlE
 * @var callable $dlT
 * @var callable $dlValue
 * @var callable $dlChecked
 * @var callable $dlFormStart
 */

use CMS\Services\Downloads\DownloadImageService;
use CMS\Services\Downloads\DownloadRenderer;

if (empty($dlData['images_available'])) {
    echo '<div class="alert alert-warning" role="alert">' . $dlT('downloads.images.update_needed') . '</div>';

    return;
}

$dlMaySelect = !empty($dlData['may_select']);
$dlMayUpload = !empty($dlData['may_upload']);
$dlCoverPath = $dlValue('cover_media');
$dlCoverUrl = DownloadRenderer::coverUrl($dlCoverPath);
$dlCoverTexts = (array) ($dlData['cover_texts'] ?? ['alt' => ['de' => '', 'en' => ''], 'decorative' => false]);
$dlShots = (array) ($dlData['screenshots'] ?? []);
$dlAccept = '.' . implode(',.', DownloadImageService::EXTENSIONS);
$dlFree = max(0, DownloadImageService::MAX_SCREENSHOTS - count($dlShots));
$dlOff = $dlIsTrash ? ' disabled' : '';
?>
<?= $dlFormStart('save_images', ' enctype="multipart/form-data" data-dl-images') ?>
    <input type="hidden" name="file_count" value="" data-dl-file-count>
    <?php if (!$dlMaySelect || !$dlMayUpload): ?>
        <div class="alert alert-info" role="note"><?= $dlT(!$dlMaySelect && !$dlMayUpload ? 'downloads.images.no_rights' : ($dlMaySelect ? 'downloads.images.no_upload' : 'downloads.images.no_select')) ?></div>
    <?php endif; ?>
    <div class="card mb-4">
        <div class="card-header"><h2 class="card-title"><?= $dlT('downloads.images.cover') ?></h2></div>
        <div class="card-body">
            <p class="text-secondary"><?= $dlT('downloads.images.public_hint') ?></p>
            <div class="row g-3">
                <div class="col-md-4">
                    <div id="dlCoverPreview" class="cms-dl-preview<?= $dlCoverUrl === '' ? ' d-none' : '' ?>"><?php if ($dlCoverUrl !== ''): ?><img src="<?= $dlE($dlCoverUrl) ?>" alt=""><?php endif; ?></div>
                    <p id="dlCoverEmpty" class="text-secondary<?= $dlCoverUrl !== '' ? ' d-none' : '' ?>"><?= $dlT('downloads.images.cover_empty') ?></p>
                    <?php if ($dlCoverPath !== '' && $dlCoverUrl === ''): ?><div class="alert alert-warning" role="note"><?= $dlT('downloads.images.foreign') ?></div><?php endif; ?>
                    <?php if ($dlCoverUrl !== '' && empty($dlCoverTexts['decorative']) && (string) $dlCoverTexts['alt']['de'] === ''): ?><p class="text-warning-emphasis small"><i class="ti ti-alert-triangle me-1" aria-hidden="true"></i><?= $dlT('downloads.images.alt_missing') ?></p><?php endif; ?>
                    <?php if ($dlCoverPath !== ''): ?><label class="form-check"><input class="form-check-input" type="checkbox" name="cover_remove" value="1"<?= $dlChecked(!empty($dlData['cover_remove'])) ?><?= $dlOff ?>><span class="form-check-label"><?= $dlT('downloads.images.cover_remove') ?></span></label><?php endif; ?>
                </div>
                <div class="col-md-8">
                    <label class="form-label" for="dlCoverPath"><?= $dlT('downloads.images.path') ?></label>
                    <div class="input-group mb-2">
                        <input type="text" class="form-control" id="dlCoverPath" name="cover_media" maxlength="500" placeholder="/uploads/…" value="<?= $dlE($dlData['cover_input'] ?? $dlCoverPath) ?>" aria-describedby="dlCoverPathHint"<?= $dlMaySelect ? $dlOff : ' disabled' ?>>
                        <?php if ($dlMaySelect && !$dlIsTrash): ?><button type="button" class="btn" id="dlCoverPick" data-dl-js hidden><?= $dlT('downloads.images.pick') ?></button><?php endif; ?>
                    </div>
                    <div class="form-hint mb-3" id="dlCoverPathHint"><?= $dlT('downloads.images.path_hint') ?></div>
                    <label class="form-label" for="dlCoverFile"><?= $dlT('downloads.images.upload') ?></label>
                    <input type="file" class="form-control mb-3" id="dlCoverFile" name="cover_file" accept="<?= $dlE($dlAccept) ?>" data-dl-preview="dlCoverPreview" data-dl-preview-empty="dlCoverEmpty"<?= $dlMayUpload ? $dlOff : ' disabled' ?>>
                    <div class="row g-3">
                        <?php foreach (['de' => 'downloads.images.alt_de', 'en' => 'downloads.images.alt_en'] as $dlLocale => $dlLabel): ?>
                            <div class="col-sm-6">
                                <label class="form-label" for="dlCoverAlt_<?= $dlLocale ?>"><?= $dlT($dlLabel) ?></label>
                                <input type="text" class="form-control" id="dlCoverAlt_<?= $dlLocale ?>" name="cover_alt[<?= $dlLocale ?>]" maxlength="<?= DownloadImageService::MAX_ALT ?>" value="<?= $dlE($dlCoverTexts['alt'][$dlLocale] ?? '') ?>"<?= $dlOff ?>>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <label class="form-check mt-3"><input class="form-check-input" type="checkbox" name="cover_decorative" value="1"<?= $dlChecked(!empty($dlCoverTexts['decorative'])) ?><?= $dlOff ?>><span class="form-check-label"><?= $dlT('downloads.images.decorative') ?></span></label>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h2 class="card-title"><?= $dlT('downloads.images.screenshots') ?></h2><span class="badge bg-secondary-lt ms-2"><?= $dlT('downloads.images.count', count($dlShots), DownloadImageService::MAX_SCREENSHOTS) ?></span></div>
        <div class="card-body">
            <p class="text-secondary"><?= $dlT('downloads.images.screenshots_hint') ?></p>
            <p class="visually-hidden" role="status" data-dl-shot-status data-text="<?= $dlT('downloads.images.moved') ?>"></p>
            <ol class="cms-dl-shots" data-dl-shots>
                <?php foreach ($dlShots as $dlIndex => $dlShot): ?>
                    <?php
                    $dlSid = (int) $dlShot['id'];
                    $dlName = static fn (string $field): string => 'shots[' . $dlSid . '][' . $field . ']';
                    $dlNumberLabel = $dlT('downloads.images.shot_number', $dlIndex + 1);
                    ?>
                    <li class="cms-dl-shot" data-dl-shot>
                        <fieldset>
                            <legend class="visually-hidden"><?= $dlNumberLabel ?>: <?= $dlE(basename((string) $dlShot['path'])) ?></legend>
                            <div class="row g-3">
                                <div class="col-md-3">
                                    <div class="cms-dl-preview"><img src="<?= $dlE(DownloadRenderer::coverUrl((string) $dlShot['path'])) ?>" alt="" loading="lazy"></div>
                                    <code class="small text-break"><?= $dlE((string) $dlShot['path']) ?></code>
                                    <?php if (!$dlShot['is_decorative'] && (string) $dlShot['texts']['alt']['de'] === ''): ?><p class="text-warning-emphasis small mb-0"><i class="ti ti-alert-triangle me-1" aria-hidden="true"></i><?= $dlT('downloads.images.alt_missing') ?></p><?php endif; ?>
                                </div>
                                <div class="col-md-9">
                                    <div class="row g-2">
                                        <?php foreach (['alt' => [DownloadImageService::MAX_ALT, 'downloads.images.alt_'], 'caption' => [DownloadImageService::MAX_CAPTION, 'downloads.images.caption_']] as $dlKind => [$dlMax, $dlKey]): ?>
                                            <?php foreach (DownloadImageService::LOCALES as $dlLocale): ?>
                                                <div class="col-sm-6">
                                                    <label class="form-label" for="dlShot<?= $dlSid . $dlKind . $dlLocale ?>"><?= $dlT($dlKey . $dlLocale) ?></label>
                                                    <input type="text" class="form-control" id="dlShot<?= $dlSid . $dlKind . $dlLocale ?>" name="<?= $dlName($dlKind . '_' . $dlLocale) ?>" maxlength="<?= $dlMax ?>" value="<?= $dlE($dlShot['texts'][$dlKind][$dlLocale] ?? '') ?>"<?= $dlOff ?>>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                                        <label class="d-flex align-items-center gap-2"><?= $dlT('downloads.images.position') ?> <input type="number" class="form-control cms-dl-shot__sort" name="<?= $dlName('sort') ?>" min="1" max="999" step="1" value="<?= (int) ($dlShot['sort'] ?? $dlIndex + 1) ?>" data-dl-shot-sort<?= $dlOff ?>></label>
                                        <?php if (!$dlIsTrash): ?>
                                            <span class="btn-list" data-dl-js hidden>
                                                <button type="button" class="btn btn-sm btn-icon" data-dl-shot-move="-1" aria-label="<?= $dlT('downloads.images.move_up', basename((string) $dlShot['path'])) ?>"><i class="ti ti-arrow-up" aria-hidden="true"></i></button>
                                                <button type="button" class="btn btn-sm btn-icon" data-dl-shot-move="1" aria-label="<?= $dlT('downloads.images.move_down', basename((string) $dlShot['path'])) ?>"><i class="ti ti-arrow-down" aria-hidden="true"></i></button>
                                            </span>
                                        <?php endif; ?>
                                        <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="<?= $dlName('decorative') ?>" value="1"<?= $dlChecked($dlShot['is_decorative']) ?><?= $dlOff ?>><span class="form-check-label"><?= $dlT('downloads.images.decorative') ?></span></label>
                                        <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="<?= $dlName('remove') ?>" value="1"<?= $dlChecked(!empty($dlShot['remove'])) ?><?= $dlOff ?>><span class="form-check-label"><?= $dlT('downloads.images.shot_remove') ?></span></label>
                                    </div>
                                </div>
                            </div>
                        </fieldset>
                    </li>
                <?php endforeach; ?>
            </ol>
            <?php if ($dlFree > 0): ?>
                <div class="row g-3<?= $dlShots !== [] ? ' border-top pt-3' : '' ?>">
                    <div class="col-md-6">
                        <label class="form-label" for="dlShotFiles"><?= $dlT('downloads.images.shots_upload') ?></label>
                        <input type="file" class="form-control" id="dlShotFiles" name="shot_files[]" multiple accept="<?= $dlE($dlAccept) ?>" aria-describedby="dlShotFilesHint"<?= $dlMayUpload ? $dlOff : ' disabled' ?>>
                        <div class="form-hint" id="dlShotFilesHint"><?= $dlT('downloads.images.shots_free', $dlFree) ?></div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="dlShotPaths"><?= $dlT('downloads.images.shots_paths') ?></label>
                        <textarea class="form-control" id="dlShotPaths" name="new_paths" rows="3" placeholder="/uploads/…" aria-describedby="dlShotPathsHint"<?= $dlMaySelect ? $dlOff : ' disabled' ?>><?= $dlE($dlData['new_paths'] ?? '') ?></textarea>
                        <div class="form-hint" id="dlShotPathsHint"><?= $dlT('downloads.images.shots_paths_hint') ?></div>
                        <?php if ($dlMaySelect && !$dlIsTrash): ?><button type="button" class="btn mt-2" id="dlShotPick" data-dl-js hidden><?= $dlT('downloads.images.pick') ?></button><?php endif; ?>
                        <div id="dlShotPreview" class="cms-dl-preview-list d-none mt-2"></div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <div class="card-footer text-end"><button type="submit" class="btn btn-primary"<?= $dlOff ?>><?= $dlT('downloads.admin.save') ?></button></div>
    </div>
</form>
<?php
if ($dlMaySelect && !$dlIsTrash) {
    $pickerListUrl = '/admin/downloads?action=images';
    $pickerAllowUpload = false;
    $pickerFilenamePrefix = '';
    $pickerRemoveButtonId = '';
    foreach ([['dlCover', 'path', 'dlCoverPath', 'dlCoverEmpty', 'downloads.images.cover'], ['dlShot', 'list', 'dlShotPaths', '', 'downloads.images.screenshots']] as [$dlPicker, $pickerTarget, $pickerInputId, $pickerEmptyStateId, $dlPickerTitle]) {
        if ($dlPicker === 'dlShot' && $dlFree === 0) {
            continue;
        }
        $pickerModalId = $dlPicker . 'Modal';
        $pickerOpenButtonId = $dlPicker . 'Pick';
        $pickerPreviewContainerId = $dlPicker . 'Preview';
        $pickerDialogTitle = __($dlPickerTitle) . ': ' . __('downloads.images.pick');
        require __DIR__ . '/../partials/featured-image-picker.php';
    }
}
