<?php
declare(strict_types=1);

/**
 * Arbeitsfassung im Editor (4.5.0): Hinweis, Unterschiede, Verwerfen und Rückfragen. Steht innerhalb des Editorformulars und kommt ohne
 * JavaScript aus; assets/js/post-editor/content-draft.js hält den Hinweis nach dem automatischen Speichern aktuell.
 *
 * Erwartet: $draftState aus DraftEditor::state() oder null; $draftPublishedUrl zur veröffentlichten Fassung, leer ohne öffentliche Seite.
 * Optional $draftPreviewLocales, siehe content-draft-review.php, und $draftLoaded: Feldname => geladener Text je Editor.js-Feld, dessen Editor kein eigenes Skript zum Vergleichen hat.
 */

use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\EditLockService;

if (!defined('ABSPATH')) {
    exit;
}

if (!is_array($draftState ?? null)) {
    return;
}

$draftText = ContentDraftService::text(...);
$draftEscape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$draftStatusLabels = ['added' => $draftText('diff.added'), 'removed' => $draftText('diff.removed'), 'changed' => $draftText('diff.changed')];
/** @param array<int, array{op?: string, text?: string}> $segments */
$draftSegments = static function (array $segments, string $added, string $removed) use ($draftEscape, $draftText): string {
    $html = '';
    foreach ($segments as $segment) {
        $text = $draftEscape($segment['text'] ?? '');
        if ($text === '') {
            continue;
        }
        $html .= match ($segment['op'] ?? 'eq') {
            'ins' => '<ins class="cms-diff-ins"><span class="visually-hidden">[' . $draftEscape($added) . ': </span>' . $text . '<span class="visually-hidden">]</span></ins>',
            'del' => '<del class="cms-diff-del"><span class="visually-hidden">[' . $draftEscape($removed) . ': </span>' . $text . '<span class="visually-hidden">]</span></del>',
            default => $text,
        };
    }

    return $html !== '' ? $html : '<span class="cms-revision-diff__empty">' . $draftEscape($draftText('diff.empty')) . '</span>';
};
$draftBlocks = static function (array $content, string $added, string $removed) use ($draftEscape, $draftSegments, $draftStatusLabels): void {
    if (!empty($content['note'])) {
        echo '<p class="cms-revision-compare__empty">' . $draftEscape($content['note']) . '</p>';

        return;
    }
    ?>
    <ol class="cms-revision-blocks">
        <?php foreach ($content['blocks'] ?? [] as $block): ?>
            <?php if (!isset($draftStatusLabels[$block['status'] ?? ''])) { continue; } ?>
            <li class="cms-revision-block is-<?php echo $draftEscape($block['status']); ?>">
                <div class="cms-revision-block__head">
                    <span class="cms-revision-badge is-<?php echo $draftEscape($block['status']); ?>"><?php echo $draftEscape($draftStatusLabels[$block['status']]); ?></span>
                    <span class="cms-revision-block__type"><?php echo $draftEscape($block['type_label'] ?? $block['type'] ?? ''); ?></span>
                </div>
                <div class="cms-revision-block__text cms-revision-diff"><?php echo $draftSegments($block['segments'] ?? [], $added, $removed); ?></div>
            </li>
        <?php endforeach; ?>
    </ol>
    <?php
};
/** Auswahl je Feld; $options: Wert => Beschriftung, der erste Wert steht für den eingefügten Text */
$draftQuestion = static function (string $field, array $units, array $options) use ($draftEscape, $draftSegments, $draftBlocks): void {
    [$added, $removed] = array_values($options);
    // Ohne Vorauswahl: Wer eine Rückfrage überliest, soll damit nichts überschreiben. Nur eine schon gegebene Antwort steht wieder da.
    foreach ($units as $name => $unit): ?>
        <fieldset class="cms-draft-choice">
            <legend class="cms-draft-choice__legend"><?php echo $draftEscape($unit['label']); ?></legend>
            <?php if ($unit['blocks'] !== null): ?>
                <?php $draftBlocks($unit['blocks'], $added, $removed); ?>
            <?php else: ?>
                <p class="cms-revision-diff mb-2"><?php echo $draftSegments($unit['segments'], $added, $removed); ?></p>
            <?php endif; ?>
            <?php foreach ($options as $value => $label): ?>
                <label class="form-check form-check-inline cms-draft-choice__option">
                    <input type="radio" class="form-check-input" name="<?php echo $draftEscape($field . '[' . $name . ']'); ?>" value="<?php echo $draftEscape($value); ?>"<?php echo ($unit['choice'] ?? '') === $value ? ' checked' : ''; ?>>
                    <span class="form-check-label"><?php echo $draftEscape($label); ?></span>
                </label>
            <?php endforeach; ?>
        </fieldset>
    <?php endforeach;
};
?>
<?php foreach ($draftLoaded ?? [] as $draftField => $draftValue): ?>
    <?php // „1“, wenn der Editor den Text zwar umgeschrieben hat, ihn aber niemand bearbeitet hat (EditorJsAssetService) ?>
    <input type="hidden" name="<?php echo $draftEscape($draftField); ?>_original" value="<?php echo $draftEscape($draftValue); ?>">
    <input type="hidden" name="<?php echo $draftEscape($draftField . DraftEditor::UNTOUCHED); ?>" value="">
<?php endforeach; ?>
<input type="hidden" name="<?php echo DraftEditor::FIELD_VERSION; ?>" value="<?php echo $draftEscape($draftState['version']); ?>">
<input type="hidden" name="<?php echo DraftEditor::FIELD_READ; ?>" value="<?php echo $draftEscape($draftState['read']); ?>">
<input type="hidden" name="<?php echo DraftEditor::FIELD_CONTROLS; ?>" value="<?php echo $draftEscape($draftState['controls']); ?>">
<?php if ($draftState['pending'] !== ''): ?>
    <input type="hidden" name="<?php echo DraftEditor::FIELD_PENDING; ?>" value="<?php echo $draftEscape($draftState['pending']); ?>">
<?php endif; ?>
<?php if ($draftState['settings_confirm'] !== ''): ?>
    <input type="hidden" name="<?php echo EditLockService::FIELD_CONFIRM; ?>" value="<?php echo $draftEscape($draftState['settings_confirm']); ?>">
<?php endif; ?>
<?php if ($draftState['input_conflicts'] !== []): ?>
    <section class="cms-edit-guard__panel is-conflict" aria-labelledby="draftInputConflictTitle" data-draft-question>
        <h2 class="cms-edit-guard__title" id="draftInputConflictTitle"><i class="ti ti-alert-triangle" aria-hidden="true"></i><?php echo $draftEscape($draftText('question.input_title')); ?></h2>
        <p class="cms-edit-guard__text"><?php echo $draftEscape($draftText('question.input_text')); ?></p>
        <input type="hidden" name="<?php echo DraftEditor::FIELD_CONFIRM; ?>" value="<?php echo $draftEscape($draftState['confirm']); ?>">
        <input type="hidden" name="<?php echo DraftEditor::FIELD_INPUT_SHOWN; ?>" value="<?php echo $draftEscape($draftState['input_shown']); ?>">
        <?php $draftQuestion(DraftEditor::FIELD_INPUT_CHOICE, $draftState['input_conflicts'], ['mine' => $draftText('question.mine'), 'theirs' => $draftText('question.theirs')]); ?>
        <div class="cms-edit-guard__actions">
            <button type="submit" class="btn btn-primary" name="<?php echo DraftEditor::FIELD_TARGET; ?>" value="<?php echo $draftEscape($draftState['answer_target']); ?>"><?php echo $draftEscape($draftText('question.apply')); ?></button>
        </div>
    </section>
<?php endif; ?>
<?php if ($draftState['held'] && $draftState['locale'] === ''): // Bei Sprachfassungen steht der Hinweis über dem Formular. ?>
    <div class="alert alert-info" role="status" data-draft-held><?php echo $draftEscape($draftText('held_hint')); ?></div>
<?php endif; ?>
<section class="cms-edit-guard__panel cms-draft-panel" id="contentDraftPanel" aria-labelledby="contentDraftTitle"<?php echo $draftState['exists'] ? '' : ' hidden'; ?> data-content-type="<?php echo $draftEscape($draftState['type']); ?>" data-content-id="<?php echo (int) $draftState['id']; ?>" data-content-locale="<?php echo $draftEscape($draftState['locale']); ?>">
    <h2 class="cms-edit-guard__title" id="contentDraftTitle"><i class="ti ti-file-description" aria-hidden="true"></i><?php echo $draftEscape($draftText('title')); ?></h2>
    <?php if (!$draftState['readable']): ?>
        <p class="cms-edit-guard__text"><?php echo $draftEscape($draftText('unreadable')); ?></p>
    <?php else: ?>
        <p class="cms-edit-guard__text">
            <span data-draft-info><?php echo $draftEscape($draftState['info']); ?></span>
            <?php if ($draftState['scheduled']): ?><?php echo $draftEscape($draftText('scheduled')); ?><?php endif; ?>
            <?php if ($draftState['expired']): ?><?php echo $draftEscape($draftText('expired')); ?><?php endif; ?>
        </p>
        <?php foreach ($draftState['notes'] as $draftNote): ?>
            <p class="cms-edit-guard__text"><?php echo $draftEscape($draftNote); ?></p>
        <?php endforeach; ?>
        <?php if ($draftState['conflicts'] !== []): ?>
            <div class="cms-draft-panel__question" role="group" aria-labelledby="draftConflictTitle" data-draft-question>
                <h3 class="cms-draft-panel__heading" id="draftConflictTitle"><?php echo $draftEscape($draftText('question.published_title')); ?></h3>
                <input type="hidden" name="<?php echo DraftEditor::FIELD_CHOICE_SHOWN; ?>" value="<?php echo $draftEscape($draftState['shown']); ?>">
                <?php $draftQuestion(DraftEditor::FIELD_CHOICE, $draftState['conflicts'], ['draft' => $draftText('question.draft'), 'published' => $draftText('question.published')]); ?>
                <button type="submit" class="btn btn-sm btn-outline-primary mb-3" name="<?php echo DraftEditor::FIELD_TARGET; ?>" value="<?php echo DraftEditor::TARGET_DRAFT; ?>"><?php echo $draftEscape($draftText('question.apply')); ?></button>
            </div>
        <?php endif; ?>
        <details class="cms-edit-guard__compare" data-draft-compare<?php echo $draftState['compare_open'] ? ' open' : ''; ?>>
            <summary><?php echo $draftEscape($draftText('compare')); ?></summary>
            <?php if ($draftState['compared'] !== ''): ?>
                <input type="hidden" name="<?php echo DraftEditor::FIELD_COMPARED; ?>" value="<?php echo $draftEscape($draftState['compared']); ?>">
            <?php endif; ?>
            <div class="cms-draft-panel__compare" data-draft-compare-body tabindex="0" role="region" aria-label="<?php echo $draftEscape($draftText('compare_label')); ?>">
                <?php if (!$draftState['comparison']['has_changes']): ?>
                    <p class="mb-0"><?php echo $draftEscape($draftText('unchanged')); ?></p>
                <?php endif; ?>
                <?php if ($draftState['comparison']['fields'] !== []): ?>
                    <dl class="cms-revision-fields">
                        <?php foreach ($draftState['comparison']['fields'] as $draftField): ?>
                            <div class="cms-revision-fields__row">
                                <dt class="cms-revision-fields__label"><?php echo $draftEscape($draftField['label']); ?></dt>
                                <dd class="cms-revision-fields__value cms-revision-diff"><?php echo $draftSegments($draftField['segments'], $draftText('diff.ins'), $draftText('diff.del')); ?></dd>
                            </div>
                        <?php endforeach; ?>
                    </dl>
                <?php endif; ?>
                <?php foreach ($draftState['comparison']['content'] as $draftContent): ?>
                    <h3 class="cms-draft-panel__heading"><?php echo $draftEscape($draftContent['label']); ?></h3>
                    <?php $draftBlocks($draftContent, $draftText('diff.ins'), $draftText('diff.del')); ?>
                <?php endforeach; ?>
            </div>
        </details>
        <?php require __DIR__ . '/content-draft-review.php'; ?>
    <?php endif; ?>
    <div class="cms-edit-guard__actions cms-draft-panel__actions">
        <?php if ($draftPublishedUrl !== ''): ?>
            <a class="btn btn-sm btn-outline-secondary" href="<?php echo $draftEscape($draftPublishedUrl); ?>" target="_blank" rel="noopener noreferrer"><?php echo $draftEscape($draftText($draftState['live'] ? 'view_published' : 'view_stored')); ?><span class="visually-hidden"> <?php echo $draftEscape($draftText('new_tab')); ?></span></a>
        <?php endif; ?>
        <details class="cms-draft-discard">
            <summary class="btn btn-sm btn-outline-danger"><?php echo $draftEscape($draftText('discard')); ?></summary>
            <div class="cms-draft-discard__confirm">
                <p class="mb-2"><?php echo $draftEscape($draftText('discard_question')); ?></p>
                <button type="submit" class="btn btn-sm btn-danger" name="_action" value="draft_discard" formnovalidate<?php echo $draftState['exists'] ? '' : ' disabled'; ?> data-draft-discard><?php echo $draftEscape($draftText('discard_confirm')); ?></button>
            </div>
        </details>
    </div>
</section>
