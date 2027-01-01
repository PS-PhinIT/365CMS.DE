<?php
/**
 * Upload-Seite (4.5.2): Formular. Ohne JavaScript ein einfacher Upload in einer Anfrage; `upload-page.js` macht daraus Hineinziehen, Fortschritt,
 * Abbrechen und Fortsetzen. Ein Theme ersetzt die Datei unter `upload/form.php`; die `data-upload-*`-Attribute und Feldnamen müssen bleiben.
 *
 * @var array<string, mixed> $upload siehe UploadPageController::form()
 * @var \Closure(string, array<string, string>=): string $t Text der Seite
 * @var \Closure(string): string $e HTML maskieren
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}
$limits = $upload['limits'];
$wrong = static fn (string $field): string => $upload['field'] === $field ? ' aria-invalid="true"' : '';
$error = static fn (string $field): string => $upload['field'] === $field ? ' cms-upload-error' : '';
$required = '<span class="cms-upload__required" aria-hidden="true"> *</span>';
$autocomplete = ['name' => 'name', 'email' => 'email'];
?>
<div class="cms-upload" data-upload-view="form">
    <?php if ($upload['error'] !== ''): ?>
        <div class="cms-upload__message cms-upload__message--error" role="alert" id="cms-upload-error">
            <p><?= $e($upload['error']) ?></p>
            <?php if ($upload['choose_again']): ?><p><?= $e($t('choose_again')) ?></p><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($upload['intro'] !== ''): ?>
        <div class="cms-upload__text"><?= nl2br($e($upload['intro'])) ?></div>
    <?php endif; ?>
    <form method="post" action="<?= $e($upload['action']) ?>" enctype="multipart/form-data" data-upload-form
          data-max-file="<?= (int) $limits->fileBytes ?>" data-max-files="<?= (int) $limits->files ?>" data-max-total="<?= (int) $limits->submissionBytes ?>"
          data-extensions="<?= $e(implode(',', $upload['extensions'])) ?>" data-locale="<?= $e($upload['locale']) ?>"
          data-texts="<?= $e((string) json_encode($upload['script_texts'], JSON_UNESCAPED_UNICODE)) ?>">
        <input type="hidden" name="csrf_token" value="<?= $e($upload['csrf_token']) ?>">
        <input type="hidden" name="<?= $e($upload['time_field']) ?>" value="<?= $e($upload['time_token']) ?>">
        <div class="cms-upload__trap" aria-hidden="true">
            <label>Website <input type="text" name="<?= $e($upload['honeypot']) ?>" value="" tabindex="-1" autocomplete="off"></label>
        </div>

        <div class="cms-upload__field cms-upload__drop" data-upload-drop>
            <label for="cms-upload-files"><?= $e($t('files')) ?><?= $required ?></label>
            <p class="cms-upload__note" data-upload-script-only hidden><?= $e($t('drop')) ?></p>
            <input type="file" id="cms-upload-files" name="files[]" multiple required accept="<?= $e('.' . implode(',.', $upload['extensions'])) ?>" aria-describedby="cms-upload-rules<?= $error('files') ?>"<?= $wrong('files') ?>>
            <div class="cms-upload__rules" id="cms-upload-rules">
                <p><?= $e($upload['limits_text']) ?></p>
                <?php if ($upload['simple_text'] !== ''): ?><noscript><p><?= $e($upload['simple_text']) ?></p></noscript><?php endif; ?>
                <p><?= $e($t('allowed')) ?></p>
                <ul>
                    <?php foreach ($upload['types'] as $group => $extensions): ?>
                        <li><?= $e($t('group.' . $group)) ?>: <?= $e(implode(', ', $extensions)) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
        <ul class="cms-upload__list" data-upload-list aria-label="<?= $e($t('list')) ?>" hidden></ul>

        <?php foreach ($upload['fields'] as $name => $field): ?>
            <div class="cms-upload__field">
                <label for="cms-upload-<?= $name ?>"><?= $e($t('field.' . $name)) ?><?= $field['required'] ? $required : ' <span class="cms-upload__optional">' . $e($t('optional')) . '</span>' ?></label>
                <?php if ($name === 'message'): ?>
                    <textarea id="cms-upload-message" name="message" rows="5" maxlength="<?= (int) $field['length'] ?>"<?= $field['required'] ? ' required' : '' ?><?= $wrong($name) ?><?= $error($name) !== '' ? ' aria-describedby="cms-upload-error"' : '' ?>><?= $e($field['value']) ?></textarea>
                <?php else: ?>
                    <input type="<?= $name === 'email' ? 'email' : 'text' ?>" id="cms-upload-<?= $name ?>" name="<?= $name ?>" value="<?= $e($field['value']) ?>" maxlength="<?= (int) $field['length'] ?>" autocomplete="<?= $autocomplete[$name] ?>"<?= $field['required'] ? ' required' : '' ?><?= $wrong($name) ?><?= $error($name) !== '' ? ' aria-describedby="cms-upload-error"' : '' ?>>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <?php if ($upload['privacy'] !== ''): ?>
            <div class="cms-upload__text cms-upload__note"><?= nl2br($e($upload['privacy'])) ?></div>
        <?php endif; ?>
        <?php if ($upload['consent'] !== ''): ?>
            <div class="cms-upload__check">
                <input type="checkbox" id="cms-upload-consent" name="consent" value="1" required<?= $upload['consented'] ? ' checked' : '' ?><?= $wrong('consent') ?><?= $error('consent') !== '' ? ' aria-describedby="cms-upload-error"' : '' ?>>
                <label for="cms-upload-consent"><?= nl2br($e($upload['consent'])) ?><?= $required ?></label>
            </div>
        <?php endif; ?>
        <?php if ($upload['captcha'] !== ''): ?>
            <div data-upload-captcha><?= $upload['captcha'] /* HTML aus CaptchaService */ ?></div>
        <?php endif; ?>

        <p class="cms-upload__note"><?= $e($t('required_note')) ?></p>
        <div class="cms-upload__actions">
            <button type="submit" class="cms-upload__button cms-upload__button--primary" data-upload-submit><?= $e($t('submit')) ?></button>
            <button type="button" class="cms-upload__button" data-upload-cancel hidden><?= $e($t('cancel')) ?></button>
        </div>
        <div class="cms-upload__message cms-upload__message--error" role="alert" tabindex="-1" data-upload-error hidden></div>
        <p class="cms-upload__status" role="status" data-upload-status></p>
    </form>
</div>
