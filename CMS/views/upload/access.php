<?php
/**
 * Upload-Seite (4.5.2): Zugang, solange die aufrufende Person noch nicht hochladen darf. Ein Theme ersetzt die Datei unter `upload/access.php`.
 *
 * @var array<string, mixed> $upload `error`, `field`, `intro`, `login_url`, `denied_role`, `password`, `password_action`, `invitation`, `csrf_token`, `action`
 * @var \Closure(string, array<string, string>=): string $t Text der Seite
 * @var \Closure(string): string $e HTML maskieren
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}
$hints = $upload['login_url'] !== '' || $upload['password'];
?>
<div class="cms-upload" data-upload-view="access">
    <?php if ($upload['error'] !== ''): ?>
        <p class="cms-upload__message cms-upload__message--error" role="alert" id="cms-upload-error"><?= $e($upload['error']) ?></p>
    <?php endif; ?>
    <?php if ($upload['intro'] !== ''): ?>
        <div class="cms-upload__text"><?= nl2br($e($upload['intro'])) ?></div>
    <?php endif; ?>
    <?php if ($upload['denied_role']): ?>
        <p class="cms-upload__message"><?= $e($t('denied_role')) ?></p>
    <?php endif; ?>
    <?php if ($upload['login_url'] !== ''): ?>
        <section class="cms-upload__box" aria-labelledby="cms-upload-login">
            <h2 id="cms-upload-login"><?= $e($t('login_heading')) ?></h2>
            <p><?= $e($t('login_text')) ?></p>
            <p><a class="cms-upload__button cms-upload__button--primary" href="<?= $e($upload['login_url']) ?>" rel="nofollow"><?= $e($t('login')) ?></a></p>
        </section>
    <?php endif; ?>
    <?php if ($upload['password']): ?>
        <form class="cms-upload__box" method="post" action="<?= $e($upload['action']) ?>">
            <input type="hidden" name="csrf_token" value="<?= $e($upload['csrf_token']) ?>">
            <input type="hidden" name="action" value="<?= $e($upload['password_action']) ?>">
            <div class="cms-upload__field">
                <label for="cms-upload-password"><?= $e($t('password_label')) ?></label>
                <input type="password" id="cms-upload-password" name="upload_password" autocomplete="off" required<?= $upload['field'] === 'password' ? ' aria-invalid="true" aria-describedby="cms-upload-error" autofocus' : '' ?>>
            </div>
            <button type="submit" class="cms-upload__button cms-upload__button--primary"><?= $e($t('password_submit')) ?></button>
        </form>
    <?php endif; ?>
    <?php if ($upload['invitation'] && $upload['error'] === ''): ?>
        <p class="cms-upload__note"><?= $e($t($hints ? 'invitation_also' : 'invitation_only')) ?></p>
    <?php endif; ?>
</div>
