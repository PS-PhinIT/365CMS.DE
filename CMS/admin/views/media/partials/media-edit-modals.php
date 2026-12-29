<?php
/**
 * Dialoge „Bild bearbeiten“ (Alternativtext, Fokuspunkt, Zuschnitt) und „Datei ersetzen“ der Medienbibliothek (4.4.1).
 *
 * Verhalten: `assets/js/admin-media-edit.js`, Speichern über `/admin/media-edit-api`.
 *
 * @var string $mediaActionToken Token für `/api/upload` (Teilstücke großer Dateien)
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$mediaEditText = static fn (string $key): string => htmlspecialchars(__('media_edit.' . $key), ENT_QUOTES);
$mediaEditLabels = [];
foreach (['error', 'network', 'saved', 'cropped', 'replaced', 'suggesting', 'suggested', 'no_file', 'uploading', 'crop_replace_hint', 'crop_copy_hint', 'extension', 'size'] as $mediaEditKey) {
    $mediaEditLabels[$mediaEditKey] = __('media_edit.' . $mediaEditKey);
}
$mediaEditConfig = [
    'endpoint' => '/admin/media-edit-api',
    'token' => \CMS\Security::instance()->generateToken('admin_media_edit'),
    'uploadUrl' => '/api/upload',
    'uploadToken' => $mediaActionToken,
    'chunkSize' => \CMS\Services\Media\ChunkedUploadService::chunkSize(),
    'labels' => $mediaEditLabels,
];
$mediaAltSuggestions = \CMS\Services\Media\AltTextSuggestionService::availability();
?>
<script type="application/json" id="mediaEditConfig"><?= json_encode($mediaEditConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

<div class="modal modal-blur fade" id="mediaEditModal" tabindex="-1" aria-hidden="true" aria-labelledby="mediaEditTitle">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="mediaEditTitle"><?= $mediaEditText('open') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= $mediaEditText('close') ?>"></button>
            </div>
            <div class="modal-body">
                <div class="text-secondary small mb-3"><span class="fw-semibold text-break" data-edit-name></span> · <span data-edit-usage></span> · <span data-edit-dimensions></span></div>
                <div class="row g-4">
                    <div class="col-lg-7">
                        <div class="btn-group mb-2" role="group" aria-label="<?= $mediaEditText('mode') ?>">
                            <input type="radio" class="btn-check" name="media_edit_mode" id="mediaEditModeFocus" value="focus" checked>
                            <label class="btn btn-sm" for="mediaEditModeFocus"><?= $mediaEditText('mode_focus') ?></label>
                            <input type="radio" class="btn-check" name="media_edit_mode" id="mediaEditModeCrop" value="crop">
                            <label class="btn btn-sm" for="mediaEditModeCrop"><?= $mediaEditText('mode_crop') ?></label>
                        </div>
                        <div class="cms-media-edit" data-edit-stage data-mode="focus">
                            <img alt="" draggable="false" data-edit-image>
                            <button type="button" class="cms-media-edit__focus" data-edit-focus aria-label="<?= $mediaEditText('focus_handle') ?>"></button>
                            <div class="cms-media-edit__crop" data-edit-crop hidden>
                                <?php foreach (['nw', 'ne', 'sw', 'se'] as $corner): ?><span data-corner="<?= $corner ?>"></span><?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-5">
                        <form class="cms-media-edit-panel" data-edit-panel="focus" novalidate>
                            <label class="form-label" for="mediaEditAlt"><?= $mediaEditText('alt') ?></label>
                            <textarea class="form-control" id="mediaEditAlt" rows="3" maxlength="255" aria-describedby="mediaEditAltHint"></textarea>
                            <div class="form-hint" id="mediaEditAltHint"><?= $mediaEditText('alt_hint') ?></div>
                            <?php if ($mediaAltSuggestions['enabled']): ?>
                                <div class="mt-2">
                                    <button type="button" class="btn btn-sm" data-edit-suggest <?= $mediaAltSuggestions['ready'] ? '' : 'disabled' ?>><?= $mediaEditText('suggest') ?></button>
                                    <div class="form-hint"><?= $mediaAltSuggestions['ready'] ? $mediaEditText('suggest_hint') : htmlspecialchars($mediaAltSuggestions['reason']) ?></div>
                                </div>
                            <?php endif; ?>
                            <fieldset class="mt-4">
                                <legend class="form-label"><?= $mediaEditText('focus') ?></legend>
                                <div class="row g-2">
                                    <?php foreach (['x', 'y'] as $axis): ?>
                                        <div class="col-6">
                                            <label class="form-label small" for="mediaEditFocus<?= strtoupper($axis) ?>"><?= $mediaEditText('focus_' . $axis) ?></label>
                                            <input type="number" class="form-control" id="mediaEditFocus<?= strtoupper($axis) ?>" min="0" max="100" step="1" value="50">
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="form-hint"><?= $mediaEditText('focus_hint') ?></div>
                                <button type="button" class="btn btn-sm btn-link px-0" data-edit-focus-reset><?= $mediaEditText('focus_reset') ?></button>
                            </fieldset>
                            <button type="submit" class="btn btn-primary mt-3"><?= $mediaEditText('save') ?></button>
                        </form>
                        <form class="cms-media-edit-panel" data-edit-panel="crop" hidden novalidate>
                            <label class="form-label" for="mediaEditRatio"><?= $mediaEditText('ratio') ?></label>
                            <select class="form-select" id="mediaEditRatio">
                                <option value=""><?= $mediaEditText('ratio_free') ?></option>
                                <?php foreach (['1:1', '4:3', '3:2', '16:9', '3:4', '2:3', '9:16'] as $ratio): ?>
                                    <option value="<?= $ratio ?>"><?= $ratio ?></option>
                                <?php endforeach; ?>
                            </select>
                            <fieldset class="mt-3">
                                <legend class="form-label"><?= $mediaEditText('area') ?></legend>
                                <div class="row g-2">
                                    <?php foreach (['x', 'y', 'w', 'h'] as $side): ?>
                                        <div class="col-6">
                                            <label class="form-label small" for="mediaEditCrop<?= strtoupper($side) ?>"><?= $mediaEditText('crop_' . $side) ?></label>
                                            <input type="number" class="form-control" id="mediaEditCrop<?= strtoupper($side) ?>" min="0" max="100" step="0.1">
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="form-hint" aria-live="polite" data-edit-crop-size></div>
                            </fieldset>
                            <fieldset class="mt-3">
                                <legend class="form-label"><?= $mediaEditText('crop_target') ?></legend>
                                <label class="form-check"><input type="radio" class="form-check-input" name="crop_target" value="copy" checked><span class="form-check-label"><?= $mediaEditText('crop_copy') ?></span></label>
                                <label class="form-check"><input type="radio" class="form-check-input" name="crop_target" value="replace"><span class="form-check-label"><?= $mediaEditText('crop_replace') ?></span></label>
                                <div class="form-hint" aria-live="polite" data-edit-crop-hint><?= $mediaEditText('crop_copy_hint') ?></div>
                            </fieldset>
                            <button type="submit" class="btn btn-primary mt-3"><?= $mediaEditText('crop_apply') ?></button>
                        </form>
                        <div class="alert alert-danger mt-3 mb-0" role="alert" data-edit-error hidden></div>
                        <div class="text-secondary small mt-3" role="status" data-edit-status></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal modal-blur fade" id="mediaReplaceModal" tabindex="-1" aria-hidden="true" aria-labelledby="mediaReplaceTitle">
    <div class="modal-dialog">
        <form class="modal-content" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="mediaReplaceTitle"><?= $mediaEditText('replace_open') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= $mediaEditText('close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2"><span class="fw-semibold text-break" data-replace-name></span> · <span data-replace-usage></span></p>
                <p class="text-secondary"><?= $mediaEditText('replace_hint') ?></p>
                <label class="form-label" for="mediaReplaceFile"><?= $mediaEditText('replace_file') ?></label>
                <input type="file" class="form-control" id="mediaReplaceFile" required aria-describedby="mediaReplaceTypeHint">
                <div class="form-hint" id="mediaReplaceTypeHint" data-replace-type></div>
                <div class="alert alert-danger mt-3 mb-0" role="alert" data-replace-error hidden></div>
                <div class="text-secondary small mt-3" role="status" data-replace-status></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal"><?= $mediaEditText('cancel') ?></button>
                <button type="submit" class="btn btn-primary"><?= $mediaEditText('replace_submit') ?></button>
            </div>
        </form>
    </div>
</div>
