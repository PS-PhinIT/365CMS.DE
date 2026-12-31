<?php
declare(strict_types=1);

/**
 * Formular der Schaltfläche „Vorschau“ (4.5.0), außerhalb des Editorformulars: Es öffnet ein neues Fenster und lässt den Editor samt
 * seinen Eingaben stehen. Gezeigt wird die gespeicherte Arbeitsfassung.
 *
 * Erwartet $draftState aus DraftEditor::state() oder null. Optional $postEditorApiToken.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!is_array($draftState['review'] ?? null)) {
    return;
}
$draftPreviewFields = [
    'csrf_token' => ($postEditorApiToken ?? '') ?: \CMS\Security::instance()->generateToken('admin_post_editor'),
    'action' => 'draft_preview',
    'content_type' => $draftState['type'],
    'content_id' => $draftState['id'],
    'content_locale' => $draftState['locale'],
];
?>
<form method="post" action="/admin/post-editor-api" id="draftPreviewForm" target="_blank" hidden>
    <?php foreach ($draftPreviewFields as $draftPreviewName => $draftPreviewValue): ?>
        <input type="hidden" name="<?php echo $draftPreviewName; ?>" value="<?php echo htmlspecialchars((string) $draftPreviewValue, ENT_QUOTES, 'UTF-8'); ?>">
    <?php endforeach; ?>
</form>
