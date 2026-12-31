<?php
declare(strict_types=1);

/**
 * Voreinstellungen für den Block-Editor (4.5.0), Karte unter der Editorwahl in general.php. Sichtbar, wenn „Block Editor“ gewählt
 * ist (ohne JavaScript nach dem gespeicherten Wert); ausgeblendet werden die Werte weiter mitgesendet.
 *
 * Erwartet: $s, $formValues, $controlClass, $controlDescribedBy, $hasInvalidField aus general.php.
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Services\EditorJs\EditorDefaults;

$edText = static fn (string $key): string => htmlspecialchars(__('admin.settings.editor_defaults.' . $key), ENT_QUOTES, 'UTF-8');
$edValues = EditorDefaults::get();
foreach (EditorDefaults::LISTS as $edList) {
    $edValues[$edList] = EditorDefaults::listText($edValues[$edList]);
}
// Abgewiesene Eingaben stehen lassen; nicht angehakte Schalter fehlen in den Formularwerten.
if (($formValues[EditorDefaults::FORM_MARKER] ?? '') === '1') {
    foreach (array_merge(array_keys(EditorDefaults::CHOICES), EditorDefaults::LISTS) as $edKey) {
        $edValues[$edKey] = (string) ($formValues[$edKey] ?? $edValues[$edKey]);
    }
    foreach (array_keys(EditorDefaults::SWITCHES) as $edKey) {
        $edValues[$edKey] = !empty($formValues[$edKey]);
    }
}
$edInvalid = array_filter(array_keys(EditorDefaults::factory()), $hasInvalidField) !== [];
$edVisible = $s['editor_type'] === 'editorjs' || $edInvalid;
$edId = static fn (string $key): string => 'settings_' . $key;

$edSelect = static function (string $key, string $column = 'col-md-6 col-xl-4', string $hint = '', string $suffix = '') use ($edText, $edValues, $edId, $controlClass, $controlDescribedBy, $hasInvalidField): void {
    $describedBy = $controlDescribedBy($key, $hint !== '' ? [$edId($key) . '_hint'] : []);
    ?>
    <div class="<?= $column ?>">
        <label class="form-label" for="<?= $edId($key) ?>"><?= $edText(substr($key, 7)) ?></label>
        <select name="<?= $key ?>" id="<?= $edId($key) ?>" class="<?= htmlspecialchars($controlClass($key, 'form-select'), ENT_QUOTES, 'UTF-8') ?>"<?= $describedBy !== '' ? ' aria-describedby="' . htmlspecialchars($describedBy, ENT_QUOTES, 'UTF-8') . '"' : '' ?> aria-invalid="<?= $hasInvalidField($key) ? 'true' : 'false' ?>">
            <?php
            $options = EditorDefaults::CHOICES[$key];
            if (ctype_digit($options[0])) {
                sort($options, SORT_NUMERIC);
            }
            foreach ($options as $option):
                $label = ctype_digit($option) ? ($key === 'editor_heading_level' ? 'H' . $option : $option . $suffix) : null;
                ?>
                <option value="<?= $option ?>"<?= (string) $edValues[$key] === $option ? ' selected' : '' ?>><?= $label ?? $edText(substr($key, 7) . '.' . $option) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($hint !== ''): ?>
            <small id="<?= $edId($key) ?>_hint" class="form-hint"><?= $edText($hint) ?></small>
        <?php endif; ?>
    </div>
    <?php
};
$edSwitch = static function (string $key, string $hint = '') use ($edText, $edValues, $edId): void {
    ?>
    <label class="form-check form-switch mb-0">
        <input type="checkbox" class="form-check-input" name="<?= $key ?>" id="<?= $edId($key) ?>" value="1"<?= $hint !== '' ? ' aria-describedby="' . $edId($key) . '_hint"' : '' ?><?= $edValues[$key] ? ' checked' : '' ?>>
        <span class="form-check-label"><?= $edText(substr($key, 7)) ?></span>
    </label>
    <?php if ($hint !== ''): ?>
        <small id="<?= $edId($key) ?>_hint" class="form-hint"><?= $edText($hint) ?></small>
    <?php endif;
};
$edList = static function (string $key) use ($edText, $edValues, $edId, $controlClass, $controlDescribedBy, $hasInvalidField): void {
    ?>
    <div class="col-md-6">
        <label class="form-label" for="<?= $edId($key) ?>"><?= $edText(substr($key, 7)) ?></label>
        <textarea name="<?= $key ?>" id="<?= $edId($key) ?>" rows="4" maxlength="<?= EditorDefaults::MAX_LIST_LENGTH ?>" spellcheck="false" autocapitalize="off" class="<?= htmlspecialchars($controlClass($key), ENT_QUOTES, 'UTF-8') ?>" placeholder="example.com" aria-describedby="<?= htmlspecialchars($controlDescribedBy($key, [$edId($key) . '_hint', 'settingsEditorDomainsHint']), ENT_QUOTES, 'UTF-8') ?>" aria-invalid="<?= $hasInvalidField($key) ? 'true' : 'false' ?>"><?= htmlspecialchars((string) $edValues[$key], ENT_QUOTES, 'UTF-8') ?></textarea>
        <small id="<?= $edId($key) ?>_hint" class="form-hint"><?= $edText(substr($key, 7) . '_hint') ?></small>
    </div>
    <?php
};
?>
<div class="col-12 mb-4" id="settingsEditorDefaults" data-settings-editor-defaults<?= $edVisible ? '' : ' hidden' ?>>
    <div class="card">
        <div class="card-header"><h2 class="card-title"><?= $edText('title') ?></h2></div>
        <div class="card-body">
            <input type="hidden" name="<?= EditorDefaults::FORM_MARKER ?>" value="1">
            <p class="text-secondary"><?= $edText('intro') ?></p>

            <fieldset class="mb-4">
                <legend class="h4"><?= $edText('group_links') ?></legend>
                <div class="row g-3">
                    <?php $edSelect('editor_link_rel', 'col-md-6', 'link_rel_hint'); ?>
                    <div class="col-md-6 pt-md-4">
                        <?php $edSwitch('editor_link_new_tab', 'link_new_tab_hint'); ?>
                    </div>
                    <?php $edList('editor_link_sponsored_domains'); ?>
                    <?php $edList('editor_link_untrusted_domains'); ?>
                    <div class="col-12">
                        <small id="settingsEditorDomainsHint" class="form-hint mt-0"><?= htmlspecialchars(sprintf(__('admin.settings.editor_defaults.domains_hint'), EditorDefaults::MAX_DOMAINS), ENT_QUOTES, 'UTF-8') ?></small>
                    </div>
                    <div class="col-12">
                        <?php $edSwitch('editor_ugc_nofollow', 'ugc_nofollow_hint'); ?>
                    </div>
                </div>
                <details class="mt-3">
                    <summary><?= $edText('help_title') ?></summary>
                    <p class="text-secondary mt-2 mb-2"><?= $edText('help_text') ?></p>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th scope="col"><?= $edText('help_kind') ?></th><th scope="col"><?= $edText('help_advice') ?></th></tr></thead>
                            <tbody>
                                <?php foreach (['internal', 'editorial', 'paid', 'user', 'untrusted'] as $edRow): ?>
                                    <tr><td><?= $edText('help_' . $edRow) ?></td><td><?= $edText('help_' . $edRow . '_advice') ?></td></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="text-secondary small mt-2 mb-0"><?= $edText('help_sponsored') ?></p>
                </details>
            </fieldset>

            <fieldset class="mb-4">
                <legend class="h4"><?= $edText('group_spacing') ?></legend>
                <div class="row g-3">
                    <?php $edSelect('editor_block_gap', 'col-md-6 col-xl-4', 'block_gap_hint'); ?>
                    <?php $edSelect('editor_spacer_height', 'col-md-6 col-xl-4', '', ' px'); ?>
                    <?php $edSelect('editor_delimiter_thickness', 'col-md-6 col-xl-4', '', ' px'); ?>
                </div>
            </fieldset>

            <fieldset class="mb-4">
                <legend class="h4"><?= $edText('group_text') ?></legend>
                <div class="row g-3">
                    <?php $edSelect('editor_heading_level', 'col-md-6 col-xl-3'); ?>
                    <?php $edSelect('editor_list_style', 'col-md-6 col-xl-3'); ?>
                    <?php $edSelect('editor_quote_design', 'col-md-6 col-xl-3'); ?>
                    <?php $edSelect('editor_notice_type', 'col-md-6 col-xl-3'); ?>
                </div>
            </fieldset>

            <fieldset class="mb-4">
                <legend class="h4"><?= $edText('group_media') ?></legend>
                <div class="row g-3">
                    <?php $edSelect('editor_image_size', 'col-md-6 col-xl-3'); ?>
                    <?php $edSelect('editor_image_alignment', 'col-md-6 col-xl-3'); ?>
                    <?php $edSelect('editor_image_border', 'col-md-6 col-xl-3'); ?>
                    <?php $edSelect('editor_gallery_columns', 'col-md-6 col-xl-3'); ?>
                </div>
            </fieldset>

            <fieldset class="mb-3">
                <legend class="h4"><?= $edText('group_more') ?></legend>
                <div class="row g-3">
                    <?php $edSelect('editor_button_color', 'col-md-6 col-xl-3'); ?>
                    <?php $edSelect('editor_button_align', 'col-md-6 col-xl-3'); ?>
                    <div class="col-md-6 pt-md-4">
                        <?php $edSwitch('editor_table_headings'); ?>
                    </div>
                </div>
            </fieldset>

            <?php // Rückfrage ohne JavaScript: Der eigentliche Knopf erscheint erst nach dem Aufklappen. ?>
            <details class="border-top pt-3" data-settings-editor-reset>
                <summary><?= $edText('reset') ?></summary>
                <p class="mt-2 mb-2"><?= $edText('reset_question') ?></p>
                <button type="submit" class="btn btn-outline-danger btn-sm" name="action" value="reset_editor_defaults" formnovalidate><?= $edText('reset_confirm') ?></button>
            </details>
        </div>
    </div>
</div>
<p class="col-12 text-secondary small mb-4" data-settings-editor-defaults-note<?= $edVisible ? ' hidden' : '' ?>><?= $edText('classic_note') ?></p>
