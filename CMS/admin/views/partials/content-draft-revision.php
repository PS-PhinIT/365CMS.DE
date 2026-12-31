<?php
declare(strict_types=1);

/**
 * Frühere Version in die Arbeitsfassung laden, mit Rückfrage und ohne JavaScript (4.5.0).
 *
 * Erwartet: $draftRevision mit `id`, `label` (Datum), `question` (`DraftEditor::revisionQuestion()`) und optional `form`, der ID des
 * Editorformulars, wenn die Liste außerhalb steht.
 */

use CMS\Services\Content\Drafts\ContentDraftService;

if (!defined('ABSPATH')) {
    exit;
}

$draftRevisionText = static fn (string $key): string => htmlspecialchars(ContentDraftService::text($key), ENT_QUOTES, 'UTF-8');
?>
<details class="cms-draft-discard">
    <summary class="btn btn-sm btn-outline-secondary" aria-label="<?= $draftRevisionText('button.load_revision') ?>: <?= htmlspecialchars((string) $draftRevision['label'], ENT_QUOTES, 'UTF-8') ?>"><?= $draftRevisionText('button.load_revision') ?></summary>
    <div class="cms-draft-discard__confirm">
        <p class="mb-2"><?= htmlspecialchars((string) $draftRevision['question'], ENT_QUOTES, 'UTF-8') ?> <?= $draftRevisionText('revision_unsaved') ?></p>
        <button type="submit"<?= isset($draftRevision['form']) ? ' form="' . htmlspecialchars((string) $draftRevision['form'], ENT_QUOTES, 'UTF-8') . '"' : '' ?> class="btn btn-sm btn-primary" name="_action" value="draft_revision:<?= (int) $draftRevision['id'] ?>" formnovalidate><?= $draftRevisionText('revision_confirm_button') ?></button>
    </div>
</details>
<?php unset($draftRevision); ?>
