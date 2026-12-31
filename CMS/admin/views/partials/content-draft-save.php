<?php
declare(strict_types=1);

/**
 * Schaltflächen zum Speichern bei Inhalten mit Arbeitsfassung (4.5.0): sofort veröffentlichen oder in die Arbeitsfassung.
 *
 * Erwartet: $draftState aus DraftEditor::state(), lesbar. Optional $draftSave mit `inline` (nebeneinander in einer Fußzeile), `id` (Anfang
 * der Element-IDs) und `direct` (false: Ohne Freigaberecht gibt es auch ohne Arbeitsfassung kein direktes Speichern, wie bei der
 * Freigabepflicht).
 */

use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;

if (!defined('ABSPATH')) {
    exit;
}

$draftSave = ($draftSave ?? []) + ['inline' => false, 'id' => '', 'direct' => true];
$draftSaveEscape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$draftSaveId = static fn (string $name): string => $draftSave['id'] !== '' ? ' id="' . $draftSaveEscape($draftSave['id'] . $name) . '"' : '';
$draftSave['direct'] = $draftSave['direct'] && !$draftState['held'];
$draftSavePending = !empty($draftState['review']['pending']);
$draftSaveWidth = $draftSave['inline'] ? '' : ' w-100';
?>
<div class="<?= $draftSave['inline'] ? 'ms-auto d-flex flex-wrap justify-content-end gap-2' : 'd-flex flex-column gap-2' ?>">
    <?php if (($draftState['can_publish'] && !$draftSavePending) || ($draftSave['direct'] && !$draftState['exists'])): ?>
        <button type="submit" name="save_target" value="publish" class="btn btn-primary<?= $draftSaveWidth ?>"<?= $draftSaveId('SaveButton') ?>><i class="ti ti-device-floppy me-1" aria-hidden="true"></i><?= $draftSaveEscape($draftState['exists'] ? DraftEditor::publishLabel($draftState) : ContentDraftService::text('button.update')) ?></button>
    <?php endif; ?>
    <button type="submit" name="save_target" value="draft" class="btn btn-outline-primary<?= $draftSaveWidth ?>"<?= $draftSaveId('DraftButton') ?>><?= $draftSaveEscape(ContentDraftService::text($draftState['exists'] || $draftState['held'] ? 'button.save_draft' : 'button.save_as_draft')) ?></button>
    <?php if (!$draftSavePending && !empty($draftState['review']['can_submit']) && !$draftState['review']['right']): ?>
        <button type="submit" name="<?= DraftEditor::FIELD_WORKFLOW ?>" value="submit" class="btn btn-outline-primary<?= $draftSaveWidth ?>"<?= $draftSaveId('SubmitButton') ?>><?= $draftSaveEscape(ContentDraftService::text('review.submit')) ?></button>
    <?php endif; ?>
</div>
<?php unset($draftSave); ?>
