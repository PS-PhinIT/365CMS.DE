<?php
/**
 * Upload-Seite (4.5.2): Dank mit Vorgangsnummer, ohne Adresse der Dateien. Ein Theme ersetzt die Datei unter `upload/done.php`.
 *
 * @var array<string, mixed> $upload `reference`, `thanks`, `again` (darf noch einmal hochladen), `action`
 * @var \Closure(string, array<string, string>=): string $t Text der Seite
 * @var \Closure(string): string $e HTML maskieren
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="cms-upload" data-upload-view="done">
    <div class="cms-upload__message cms-upload__message--success" role="status">
        <p><?= nl2br($e($upload['thanks'])) ?></p>
        <p><?= $e($t('reference')) ?> <strong data-upload-reference><?= $e($upload['reference']) ?></strong></p>
    </div>
    <p class="cms-upload__note"><?= $e($t('reference_note')) ?></p>
    <?php if ($upload['again']): ?>
        <p><a class="cms-upload__button" href="<?= $e($upload['action']) ?>"><?= $e($t('again')) ?></a></p>
    <?php endif; ?>
</div>
