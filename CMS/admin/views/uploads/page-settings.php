<?php
declare(strict_types=1);

/**
 * Upload-Seite, Einstellungen (4.5.2).
 *
 * @var array<string, mixed> $data UploadPageModule::settingsData()
 * @var string $csrfToken
 */

use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadPage;
use CMS\Services\PublicUpload\UploadTypePolicy;

if (!defined('ABSPATH')) {
    exit;
}

$upE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$upT = static fn (string $key, array $replace = []): string => $upE(UploadPageModule::text($key, $replace));
$upS = $data['settings'];
$upSwitch = static function (string $key, bool $disabled = false, string $hint = '') use ($upE, $upT, $upS): string {
    return '<label class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" name="settings[' . $key . ']" value="1"' . ($upS[$key] ? ' checked' : '') . ($disabled ? ' disabled' : '')
        . ($hint !== '' ? ' aria-describedby="up_' . $key . '_hint"' : '') . '><span class="form-check-label">' . $upT('set_' . $key) . '</span></label>'
        . ($hint !== '' ? '<div class="form-hint mb-2" id="up_' . $key . '_hint">' . $upT($hint) . '</div>' : '');
};
$upNumber = static function (string $key, string $unit = '') use ($upE, $upT, $upS): string {
    [$min, $max] = PublicUploadSettings::LIMITS[$key];

    return '<label class="form-label" for="up_' . $key . '">' . $upT('set_' . $key) . '</label><div class="input-group"><input type="number" class="form-control" id="up_' . $key . '" name="settings[' . $key . ']" min="' . $min . '" max="' . $max . '" step="1" value="' . $upE($upS[$key]) . '">'
        . ($unit !== '' ? '<span class="input-group-text">' . $upT($unit) . '</span>' : '') . '</div>';
};
$upChecks = static function (string $name, array $options, array $chosen) use ($upE): string {
    $html = '';
    foreach ($options as $value => $label) {
        $html .= '<label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="' . $name . '[]" value="' . $upE($value) . '"' . (in_array((string) $value, array_map(strval(...), $chosen), true) ? ' checked' : '') . '><span class="form-check-label">' . $upE($label) . '</span></label>';
    }

    return $html;
};
$upConflict = $data['conflict'];
require __DIR__ . '/page-header.php';
?>
        <?php if ($upConflict !== null): ?>
            <div class="alert alert-warning" role="status" data-upload-conflict="<?= $upE($upConflict['type']) ?>">
                <div><?= $upE(UploadPage::conflictText($upConflict)) ?> <?= $upT($data['page_enabled'] ? 'conflict_on' : 'conflict_off') ?></div>
                <?php if ($upConflict['url'] !== ''): ?><div class="mt-1"><a class="alert-link" href="<?= $upE($upConflict['url']) ?>"><?= $upT('conflict_open') ?></a></div><?php endif; ?>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= $upE(UploadPageModule::url('settings')) ?>" data-upload-settings>
            <input type="hidden" name="csrf_token" value="<?= $upE($csrfToken) ?>">
            <input type="hidden" name="action" value="save_settings">

            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title"><?= $upT('card_page') ?></h2></div>
                <div class="card-body">
                    <?= $upSwitch('enabled', false, 'set_enabled_hint') ?>
                    <p class="mb-0"><?= $upT('address') ?> <a href="<?= $upE($data['url']) ?>" target="_blank" rel="noopener"><?= $upE($data['url']) ?></a>, <a href="<?= $upE($data['url_en']) ?>" target="_blank" rel="noopener"><?= $upE($data['url_en']) ?></a></p>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title"><?= $upT('card_access') ?></h2></div>
                <div class="card-body">
                    <p class="text-secondary"><?= $upT('access_intro') ?></p>
                    <div class="row g-4">
                        <fieldset class="col-lg-6">
                            <legend class="h4"><?= $upT('access_login') ?></legend>
                            <?= $upSwitch('access_login') ?>
                            <div class="form-label mt-2" id="up_roles"><?= $upT('login_roles') ?></div>
                            <div role="group" aria-labelledby="up_roles"><?= $upChecks('login_roles', $data['roles'], $upS['login_roles']) ?></div>
                            <div class="form-hint"><?= $upT('login_roles_hint') ?></div>
                        </fieldset>
                        <fieldset class="col-lg-6">
                            <legend class="h4"><?= $upT('access_password') ?></legend>
                            <?= $upSwitch('access_password') ?>
                            <label class="form-label mt-2" for="up_password"><?= $upT('password') ?></label>
                            <input type="password" class="form-control" id="up_password" name="new_password" autocomplete="new-password" minlength="<?= PublicUploadSettings::PASSWORD_MIN_LENGTH ?>" maxlength="72" aria-describedby="up_password_hint">
                            <div class="form-hint" id="up_password_hint"><?= $upT($data['has_password'] ? 'password_set' : 'password_hint') ?></div>
                            <?php if ($data['has_password']): ?>
                                <label class="form-check mt-2"><input class="form-check-input" type="checkbox" name="remove_password" value="1"><span class="form-check-label"><?= $upT('password_remove') ?></span></label>
                            <?php endif; ?>
                        </fieldset>
                        <fieldset class="col-lg-6">
                            <legend class="h4"><?= $upT('access_invitation') ?></legend>
                            <?= $upSwitch('access_invitation', false, 'access_invitation_hint') ?>
                        </fieldset>
                        <fieldset class="col-lg-6">
                            <legend class="h4"><?= $upT('access_open') ?></legend>
                            <?= $upSwitch('access_open', !$data['captcha'] && !$upS['access_open'], $data['captcha'] ? 'access_open_hint' : 'access_open_no_captcha') ?>
                            <?php if (!$upS['access_open'] && $data['captcha']): ?>
                                <label class="form-check mt-2"><input class="form-check-input" type="checkbox" name="confirm_open" value="1"><span class="form-check-label"><?= $upT('confirm_open') ?></span></label>
                            <?php endif; ?>
                        </fieldset>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title"><?= $upT('card_types') ?></h2></div>
                <div class="card-body">
                    <p class="text-secondary"><?= $upT('types_intro') ?></p>
                    <?php foreach (UploadTypePolicy::UPLOAD_GROUPS as $upGroup => $upExtensions): ?>
                        <fieldset class="mb-3">
                            <legend class="visually-hidden"><?= $upE(\CMS\Services\PublicUpload\UploadText::t('public_upload.page.group.' . $upGroup)) ?></legend>
                            <label class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" name="groups[]" value="<?= $upE($upGroup) ?>"<?= in_array($upGroup, $upS['groups'], true) ? ' checked' : '' ?>><span class="form-check-label fw-bold"><?= $upE(\CMS\Services\PublicUpload\UploadText::t('public_upload.page.group.' . $upGroup)) ?></span></label>
                            <?= $upChecks('extensions', array_combine($upExtensions, $upExtensions), array_diff($upExtensions, $upS['disabled_extensions'])) ?>
                        </fieldset>
                    <?php endforeach; ?>
                    <label class="form-label" for="up_extra"><?= $upT('extra_extensions') ?></label>
                    <input type="text" class="form-control" id="up_extra" name="settings[extra_extensions]" value="<?= $upE(implode(', ', $upS['extra_extensions'])) ?>" aria-describedby="up_extra_hint">
                    <div class="form-hint" id="up_extra_hint"><?= $upT('extra_extensions_hint') ?></div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title"><?= $upT('card_limits') ?></h2></div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-sm-6 col-lg-3"><?= $upNumber('max_file_mb', 'unit_mb') ?></div>
                        <div class="col-sm-6 col-lg-3"><?= $upNumber('max_files') ?></div>
                        <div class="col-sm-6 col-lg-3"><?= $upNumber('max_submission_mb', 'unit_mb') ?></div>
                        <div class="col-sm-6 col-lg-3"><?= $upNumber('max_per_hour') ?></div>
                    </div>
                    <h3 class="h4 mt-4"><?= $upT('limits_open') ?></h3>
                    <div class="row g-3">
                        <div class="col-sm-6 col-lg-3"><?= $upNumber('open_max_file_mb', 'unit_mb') ?></div>
                        <div class="col-sm-6 col-lg-3"><?= $upNumber('open_max_files') ?></div>
                        <div class="col-sm-6 col-lg-3"><?= $upNumber('open_max_submission_mb', 'unit_mb') ?></div>
                        <div class="col-sm-6 col-lg-3"><?= $upNumber('open_max_per_hour') ?></div>
                    </div>
                    <h3 class="h4 mt-4"><?= $upT('limits_inbox') ?></h3>
                    <div class="row g-3">
                        <div class="col-sm-6 col-lg-3"><?= $upNumber('inbox_max_mb', 'unit_mb') ?><div class="form-hint"><?= $upT('inbox_hint') ?></div></div>
                        <div class="col-sm-6 col-lg-3"><?= $upNumber('retention_days', 'unit_days') ?><div class="form-hint"><?= $upT('retention_hint') ?></div></div>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title"><?= $upT('card_form') ?></h2></div>
                <div class="card-body">
                    <div class="row g-3 mb-3">
                        <?php foreach (PublicUploadSettings::FIELDS as $upField): ?>
                            <div class="col-sm-4">
                                <label class="form-label" for="up_field_<?= $upField ?>"><?= $upT('field_' . $upField) ?></label>
                                <select class="form-select" id="up_field_<?= $upField ?>" name="settings[field_<?= $upField ?>]">
                                    <?php foreach (PublicUploadSettings::FIELD_STATES as $upState): ?><option value="<?= $upState ?>"<?= $upS['field_' . $upField] === $upState ? ' selected' : '' ?>><?= $upT('field_state_' . $upState) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?= $upSwitch('consent_required', false, 'consent_hint') ?>
                    <p class="text-secondary mt-3"><?= $upT('texts_intro') ?></p>
                    <div class="row g-3">
                        <?php foreach (['heading' => 0, 'intro' => 4, 'thanks' => 3, 'privacy' => 4, 'consent' => 3] as $upText => $upRows): ?>
                            <?php foreach (['de', 'en'] as $upLang): $upKey = $upText . '_' . $upLang; ?>
                                <div class="col-md-6">
                                    <label class="form-label" for="up_<?= $upKey ?>"><?= $upT('text_' . $upText) ?> (<?= $upT('lang_' . $upLang) ?>)</label>
                                    <?php if ($upRows === 0): ?>
                                        <input type="text" class="form-control" id="up_<?= $upKey ?>" name="settings[<?= $upKey ?>]" maxlength="190" value="<?= $upE($upS[$upKey]) ?>">
                                    <?php else: ?>
                                        <textarea class="form-control" id="up_<?= $upKey ?>" name="settings[<?= $upKey ?>]" rows="<?= $upRows ?>"><?= $upE($upS[$upKey]) ?></textarea>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title"><?= $upT('card_notify') ?></h2></div>
                <div class="card-body">
                    <p class="text-secondary" id="up_notify"><?= $upT('notify_intro') ?></p>
                    <div role="group" aria-labelledby="up_notify"><?= $upChecks('notify_users', $data['accounts'], $upS['notify_users']) ?></div>
                </div>
            </div>

            <button type="submit" class="btn btn-primary"<?= $data['ready'] ? '' : ' disabled' ?>><?= $upT('save') ?></button>
        </form>
    </div>
</div>
