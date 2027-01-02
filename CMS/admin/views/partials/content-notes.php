<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Notizen und Aufgaben im Editor (4.5.1, V50-08), eine Karte je Sprache. Steht außerhalb des Editor-Formulars: Notizen speichern nichts am
 * Inhalt. Ohne JavaScript führen die Formulare über admin/content-notes-api.php zurück hierher; mit JavaScript übernimmt
 * `js/admin-content-notes.js` dieselben Formulare und Vorlagen (`<template>`).
 *
 * @var array{type: string, id: int, author_id: int, locales: array<string, array{content: string, editor: string, label?: string}>} $contentNotes
 *      `id` 0: noch nicht gespeichert; `content`: Text, den der Editor zeigt; `editor`: CSS-Auswahl des Bereichs mit dem Editor, leer ohne
 *      Editor. Auf der Seite „Freigaben und Aufgaben“ steht in `page` deren Adresse; Formulare und Links ohne JavaScript führen dorthin
 *      zurück.
 */

use CMS\Security;
use CMS\Services\Content\Notes\ContentNoteAccess;
use CMS\Services\Content\Notes\ContentNoteBlocks;
use CMS\Services\Content\Notes\ContentNoteService;
use CMS\Services\PostRevisionService;

$cnService = ContentNoteService::getInstance();
$cnUser = \CMS\Auth::instance()->currentUser();
$cnUserId = (int) ($cnUser->id ?? 0);
$cnRole = (string) ($cnUser->role ?? '');
// Bereichsregeln entscheiden am Inhalt selbst; ein neuer zählt als eigener Entwurf (4.6.1). Ohne Regel wird nichts geladen.
$cnSubject = !\CMS\Services\Content\Access\ContentRights::restricts(\CMS\Services\Content\Access\RightsActor::current(), $contentNotes['type']) ? null : ($contentNotes['id'] > 0
    ? \CMS\Services\Content\Access\RightsSubject::load($contentNotes['type'], $contentNotes['id'])
    : \CMS\Services\Content\Access\RightsSubject::draft($contentNotes['type'], $cnUserId));
$cnLocales = array_filter(
    $contentNotes['locales'],
    static fn (string $locale): bool => $cnService->access->canOpen($cnRole, $cnUserId, $contentNotes['type'], $locale, $contentNotes['id'] > 0 ? $contentNotes['author_id'] : $cnUserId, $cnSubject),
    ARRAY_FILTER_USE_KEY
);
if ($cnLocales === [] || !$cnService->available()) {
    return;
}
$cnE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cnT = ContentNoteService::text(...);
$cnJson = static fn (mixed $value): string => htmlspecialchars((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8');
$cnHide = static fn (bool $hidden): string => $hidden ? ' hidden' : '';

if ($contentNotes['id'] <= 0): ?>
    <section class="card mb-4 cms-notes" aria-labelledby="contentNotesTitle">
        <div class="card-header"><h2 class="card-title" id="contentNotesTitle"><?= $cnE($cnT('title')) ?></h2></div>
        <div class="card-body"><p class="text-secondary mb-0"><?= $cnE($cnT(array_diff(array_keys($cnLocales), ContentNoteAccess::MAIN_LOCALES) !== [] ? 'save_first_translation' : 'save_first')) ?></p></div>
    </section>
<?php
    return;
endif;

$cnBlocks = array_map(static fn (array $locale): ?array => ContentNoteBlocks::fromText($locale['content']), $cnLocales);
$cnAll = $cnService->notesOf($contentNotes['type'], $contentNotes['id'], $cnBlocks, $cnUserId, $cnRole);
$cnToken = Security::instance()->generateToken('admin_content_notes');
$cnFlash = is_array($_SESSION['content_notes_flash'] ?? null) ? $_SESSION['content_notes_flash'] : [];
$cnTexts = array_map(static fn (string $name): string => $cnT($name), array_combine($cnNames = [
    'new', 'edit', 'edit_task', 'edit_heading', 'edit_reply_heading', 'reply', 'reply_to', 'save', 'whole_content', 'unassigned', 'open_count', 'people_found', 'overdue', 'marker_one', 'marker_many', 'error_network', 'notified_at', 'notify_on',
], $cnNames));

/** Eine Notiz oder Antwort; ohne `$note` die Vorlage für das Skript. */
$cnItem = static function (?array $note, bool $reply, string $locale) use (&$cnItem, $contentNotes, $cnE, $cnT, $cnHide, $cnToken): void {
    $note ??= ['id' => 0, 'author' => '', 'created' => '', 'edited' => false, 'body' => '', 'status' => 'open', 'assignee' => null, 'due' => '', 'overdue' => false, 'notify' => false, 'notified' => '', 'mentions' => [], 'can_edit' => false, 'block_label' => '', 'replies' => []];
    $back = $contentNotes['page'] ?? explode('#', ContentNoteService::editorUrl($contentNotes['type'], $contentNotes['id'], $locale))[0];
    $form = static function (string $action) use ($contentNotes, $note, $cnE, $cnToken, $locale): void { ?>
        <input type="hidden" name="csrf_token" value="<?= $cnE($cnToken) ?>">
        <input type="hidden" name="content_type" value="<?= $cnE($contentNotes['type']) ?>">
        <input type="hidden" name="content_id" value="<?= (int) $contentNotes['id'] ?>">
        <input type="hidden" name="locale" value="<?= $cnE($locale) ?>">
        <?php if (isset($contentNotes['page'])): ?><input type="hidden" name="return" value="reviews"><?php endif; ?>
        <input type="hidden" name="note_id" value="<?= (int) $note['id'] ?>">
        <input type="hidden" name="action" value="<?= $cnE($action) ?>">
    <?php };
    $done = $note['status'] === ContentNoteService::STATUS_DONE;
    ?>
    <li class="cms-note<?= $reply ? ' cms-note--reply' : '' ?>" id="contentNote-<?= (int) $note['id'] ?>" data-note="<?= (int) $note['id'] ?>" tabindex="-1">
        <p class="cms-note__head">
            <strong data-f="author"><?= $cnE($note['author']) ?></strong>
            <span class="text-secondary"><span data-f="created"><?= $cnE($note['created']) ?></span><span data-f="edited"<?= $cnHide(!$note['edited']) ?>>, <?= $cnE($cnT('edited')) ?></span></span>
        </p>
        <?php if (!$reply): ?>
            <p class="cms-note__block"><button type="button" class="cms-note__jump" data-f="jump" hidden></button><span data-f="block"><?= $cnE($note['block_label']) ?></span></p>
        <?php endif; ?>
        <p class="cms-note__body" dir="auto" data-f="body"><?= $cnE($note['body']) ?></p>
        <?php if (!$reply): ?>
            <p class="cms-note__task" data-f="task"<?= $cnHide($note['assignee'] === null) ?>>
                <span><?= $cnE($cnT('assignee')) ?>: <strong data-f="assignee"><?= $cnE($note['assignee']['name'] ?? '') ?></strong></span>
                <span data-f="due_row"<?= $cnHide($note['due'] === '') ?>><?= $cnE($cnT('due_on')) ?> <strong data-f="due"><?= $cnE($note['due']) ?></strong><span class="badge bg-red-lt ms-1" data-f="overdue"<?= $cnHide(!$note['overdue']) ?>><?= $cnE($cnT('overdue')) ?></span></span>
            </p>
        <?php endif; ?>
        <p class="cms-note__meta" data-f="mentions_row"<?= $cnHide($note['mentions'] === []) ?>><?= $cnE($cnT('mentioned')) ?>: <span data-f="mentions"><?= $cnE(implode(', ', array_column($note['mentions'], 'name'))) ?></span></p>
        <p class="cms-note__meta" data-f="notified"<?= $cnHide(!$note['notify']) ?>><?= $cnE($note['notified'] !== '' ? $cnT('notified_at', $note['notified']) : $cnT('notify_on')) ?></p>
        <div class="cms-note__actions">
            <?php if (!$reply): ?>
                <a class="btn btn-sm" href="<?= $cnE($back . '&note=' . (int) $note['id'] . '&note_mode=reply#contentNoteForm-' . $locale) ?>" data-note-open="reply"><?= $cnE($cnT('reply')) ?></a>
                <form method="post" action="/admin/content-notes-api" data-note-form="resolve"<?= $cnHide($done) ?>><?php $form('resolve'); ?><button type="submit" class="btn btn-sm"><?= $cnE($cnT('resolve')) ?></button></form>
                <form method="post" action="/admin/content-notes-api" data-note-form="reopen"<?= $cnHide(!$done) ?>><?php $form('reopen'); ?><button type="submit" class="btn btn-sm"><?= $cnE($cnT('reopen')) ?></button></form>
            <?php endif; ?>
            <a class="btn btn-sm" href="<?= $cnE($back . '&note=' . (int) $note['id'] . '&note_mode=edit#contentNoteForm-' . $locale) ?>" data-note-open="edit"<?= $cnHide($reply && !$note['can_edit']) ?>><?= $cnE($cnT($note['can_edit'] ? 'edit' : 'edit_task')) ?></a>
            <details class="cms-note__delete" data-f="delete"<?= $cnHide(!$note['can_edit']) ?>>
                <summary class="btn btn-sm"><?= $cnE($cnT('delete')) ?></summary>
                <form method="post" action="/admin/content-notes-api" data-note-form="delete">
                    <?php $form('delete'); ?>
                    <?php if (!$reply): ?><p class="small mb-2"><?= $cnE($cnT('delete_hint')) ?></p><?php endif; ?>
                    <button type="submit" class="btn btn-sm btn-outline-danger"><?= $cnE($cnT('delete_confirm')) ?></button>
                </form>
            </details>
        </div>
        <?php if (!$reply): ?>
            <ol class="cms-note__replies" data-f="replies"<?= $cnHide($note['replies'] === []) ?>><?php foreach ($note['replies'] as $answer) { $cnItem($answer, true, $locale); } ?></ol>
        <?php endif; ?>
    </li>
<?php };

/** Zeile einer Person im Formular. `$id` 0 steht für „Niemand“. */
$cnPerson = static function (string $value, string $name, bool $mentioned, bool $assigned, bool $canMention, bool $canAssign = true) use ($cnE, $cnT, $cnHide): void { ?>
    <li class="cms-notes__person" data-person="<?= $cnE($value) ?>">
        <span class="cms-notes__person-name" data-f="name"><?= $cnE($name) ?></span>
        <label class="form-check mb-0"<?= $cnHide(!$canMention) ?> data-f="mention"><input class="form-check-input" type="checkbox" name="mentions[]" value="<?= $cnE($value) ?>"<?= $mentioned ? ' checked' : '' ?><?= $canMention ? '' : ' disabled' ?>><span class="form-check-label"><?= $cnE($cnT('mention')) ?><span class="visually-hidden" data-f="name">: <?= $cnE($name) ?></span></span></label>
        <label class="form-check mb-0" data-f="assign"<?= $cnHide(!$canAssign) ?>><input class="form-check-input" type="radio" name="assignee" value="<?= $cnE($value) ?>"<?= $assigned ? ' checked' : '' ?><?= $canAssign ? '' : ' disabled' ?>><span class="form-check-label"><?= $cnE($cnT('assignee')) ?><span class="visually-hidden" data-f="name">: <?= $cnE($name) ?></span></span></label>
    </li>
<?php };

foreach ($cnLocales as $cnLocale => $cnConfig):
    $cnNotes = $cnAll[$cnLocale];
    $cnKey = $contentNotes['type'] . ':' . $contentNotes['id'] . ':' . $cnLocale;
    $cnMine = ($cnFlash['key'] ?? '') === $cnKey ? $cnFlash : [];
    if ($cnMine !== []) {
        unset($_SESSION['content_notes_flash']);
    }
    $cnInput = is_array($cnMine['form'] ?? null) ? $cnMine['form'] : [];
    // Ziel des Formulars ohne JavaScript: neue Notiz, Antwort oder Bearbeiten.
    $cnMode = in_array($cnInput['mode'] ?? $_GET['note_mode'] ?? '', ['reply', 'edit'], true) ? (string) ($cnInput['mode'] ?? $_GET['note_mode']) : 'new';
    $cnTargetId = (int) ($cnInput['note_id'] ?? (is_string($_GET['note'] ?? null) ? $_GET['note'] : 0));
    $cnTarget = null;
    foreach ($cnMode === 'new' ? [] : $cnNotes as $cnNote) {
        foreach ([$cnNote, ...($cnMode === 'edit' ? $cnNote['replies'] : [])] as $cnCandidate) {
            $cnTarget = $cnCandidate['id'] === $cnTargetId && ($cnMode === 'reply' || $cnCandidate['parent_id'] === 0 || $cnCandidate['can_edit']) ? $cnCandidate : $cnTarget;
        }
    }
    $cnMode = $cnTarget === null ? 'new' : $cnMode;
    $cnIsReply = $cnMode === 'reply' || ($cnMode === 'edit' && $cnTarget['parent_id'] > 0);
    $cnOwn = $cnMode !== 'edit' || $cnTarget['can_edit'];
    $cnValues = $cnInput + ($cnMode === 'edit'
        ? ['body' => $cnTarget['body'], 'notify' => $cnTarget['notify'], 'mentions' => array_column($cnTarget['mentions'], 'id'), 'assignee' => $cnTarget['assignee']['id'] ?? 0, 'due_on' => $cnTarget['due_on'], 'block' => $cnTarget['block_id'] ?? '']
        : ['body' => '', 'notify' => false, 'mentions' => [], 'assignee' => 0, 'due_on' => '', 'block' => '']) + ['block' => '', 'people_q' => ''];
    $cnPeople = [];
    foreach ([...($cnMode === 'edit' ? [...$cnTarget['mentions'], ...($cnTarget['assignee'] !== null ? [$cnTarget['assignee']] : [])] : []), ...(is_array($cnMine['people'] ?? null) ? $cnMine['people'] : [])] as $cnPersonRow) {
        $cnPeople[(int) $cnPersonRow['id']] = (string) $cnPersonRow['name'];
    }
    // Gewählte Personen aus einem abgelehnten oder für die Suche abgeschickten Formular.
    $cnPeople += array_column($cnService->access->readers(array_values(array_diff(array_map(intval(...), [...$cnValues['mentions'], $cnValues['assignee']]), array_keys($cnPeople))), ['type' => $contentNotes['type'], 'locale' => $cnLocale, 'author_id' => $contentNotes['author_id']]), 'name', 'id');
    unset($cnPeople[$cnUserId]);
    $cnOpen = count(array_filter($cnNotes, static fn (array $note): bool => $note['status'] === ContentNoteService::STATUS_OPEN));
    $cnHtml = $cnBlocks[$cnLocale] === null;
    $cnLabels = [];
    foreach ($cnBlocks[$cnLocale] ?? [] as $cnPosition => $cnBlock) {
        $cnLabels[(string) $cnBlock['id']] = ContentNoteBlocks::label($cnPosition, is_string($cnBlock['type'] ?? null) ? $cnBlock['type'] : '', ContentNoteBlocks::excerpt($cnBlock));
    }
    // Die Notiz trägt die Kennung von damals; steht ihr Block jetzt unter einer anderen, zählt die Stelle.
    if ($cnMode === 'edit' && ($cnTarget['position'] ?? null) !== null && !isset($cnInput['block'])) {
        $cnValues['block'] = (string) $cnBlocks[$cnLocale][$cnTarget['position']]['id'];
    }
    $cnGroups = ['open' => [], 'unassigned' => [], 'done' => []];
    foreach ($cnNotes as $cnNote) {
        $cnGroups[$cnNote['status'] === ContentNoteService::STATUS_DONE ? 'done' : ($cnNote['block_id'] !== '' && $cnNote['position'] === null ? 'unassigned' : 'open')][] = $cnNote;
    }
    $cnTypes = array_values(array_unique(array_filter(array_column($cnBlocks[$cnLocale] ?? [], 'type'), is_string(...))));
    $cnId = static fn (string $name): string => 'contentNote' . $name . '-' . $cnLocale;
    ?>
    <section class="card mb-4 cms-notes" id="contentNotes-<?= $cnE($cnLocale) ?>" aria-labelledby="<?= $cnE($cnId('Title')) ?>" data-content-notes
        data-type="<?= $cnE($contentNotes['type']) ?>" data-id="<?= (int) $contentNotes['id'] ?>" data-locale="<?= $cnE($cnLocale) ?>" data-me="<?= $cnUserId ?>" data-editor="<?= $cnHtml ? '' : $cnE($cnConfig['editor']) ?>"
        data-notes="<?= $cnJson($cnNotes) ?>" data-texts="<?= $cnJson($cnTexts) ?>"
        data-block-types="<?= $cnJson(PostRevisionService::blockTypeLabels() + array_combine($cnTypes, array_map(PostRevisionService::blockTypeLabel(...), $cnTypes))) ?>">
        <div class="card-header">
            <h2 class="card-title" id="<?= $cnE($cnId('Title')) ?>"><?= $cnE(isset($cnConfig['label']) ? $cnT('title_locale', $cnConfig['label']) : $cnT('title')) ?></h2>
            <span class="badge bg-secondary-lt ms-2" data-notes-count<?= $cnHide($cnOpen === 0) ?>><?= $cnE($cnT('open_count', $cnOpen)) ?></span>
        </div>
        <div class="card-body">
            <p class="text-secondary small"><?= $cnE($cnT('intro')) ?></p>
            <p class="cms-notes__status<?= ($cnMine['message'] ?? '') !== '' ? ' alert alert-' . (!empty($cnMine['success']) ? 'success' : 'danger') : '' ?>" role="status" aria-live="polite" data-notes-status><?= $cnE($cnMine['message'] ?? '') ?></p>
            <p data-notes-empty<?= $cnHide($cnNotes !== []) ?>><?= $cnE($cnT($cnHtml ? 'none_html' : (isset($contentNotes['page']) ? 'none_page' : 'none'))) ?></p>
            <?php foreach (['open', 'unassigned'] as $cnGroup): ?>
                <div data-notes-group="<?= $cnGroup ?>"<?= $cnHide($cnGroups[$cnGroup] === []) ?>>
                    <h3 class="cms-notes__heading"><?= $cnE($cnT($cnGroup)) ?></h3>
                    <?php if ($cnGroup === 'unassigned'): ?><p class="text-secondary small"><?= $cnE($cnT('unassigned_hint')) ?></p><?php endif; ?>
                    <ol class="cms-notes__list"><?php foreach ($cnGroups[$cnGroup] as $cnNote) { $cnItem($cnNote, false, $cnLocale); } ?></ol>
                </div>
            <?php endforeach; ?>
            <details data-notes-group="done"<?= $cnHide($cnGroups['done'] === []) ?>>
                <summary class="cms-notes__heading"><?= $cnE($cnT('done')) ?></summary>
                <ol class="cms-notes__list"><?php foreach ($cnGroups['done'] as $cnNote) { $cnItem($cnNote, false, $cnLocale); } ?></ol>
            </details>
            <template data-notes-template="note"><?php $cnItem(null, false, $cnLocale); ?></template>
            <template data-notes-template="reply"><?php $cnItem(null, true, $cnLocale); ?></template>
            <template data-notes-template="person"><?php $cnPerson('', '', false, false, true); ?></template>

            <form method="post" action="/admin/content-notes-api" class="cms-notes__form" id="<?= $cnE($cnId('Form')) ?>" aria-labelledby="<?= $cnE($cnId('FormTitle')) ?>" data-notes-composer>
                <h3 class="cms-notes__heading" id="<?= $cnE($cnId('FormTitle')) ?>" data-notes-form-title><?= $cnE(match (true) {
                    $cnMode === 'reply' => $cnT('reply_to', $cnTarget['author']),
                    $cnMode === 'edit' => $cnT($cnIsReply ? 'edit_reply_heading' : ($cnOwn ? 'edit_heading' : 'edit_task')),
                    default => $cnT('new'),
                }) ?></h3>
                <input type="hidden" name="csrf_token" value="<?= $cnE($cnToken) ?>">
                <input type="hidden" name="content_type" value="<?= $cnE($contentNotes['type']) ?>">
                <input type="hidden" name="content_id" value="<?= (int) $contentNotes['id'] ?>">
                <input type="hidden" name="locale" value="<?= $cnE($cnLocale) ?>">
                <?php if (isset($contentNotes['page'])): ?><input type="hidden" name="return" value="reviews"><?php endif; ?>
                <input type="hidden" name="mode" value="<?= $cnE($cnMode) ?>">
                <input type="hidden" name="note_id" value="<?= $cnMode === 'edit' ? (int) $cnTarget['id'] : 0 ?>">
                <input type="hidden" name="parent_id" value="<?= $cnMode === 'reply' ? (int) $cnTarget['id'] : 0 ?>">
                <input type="hidden" name="block_json" value="">
                <div class="mb-3" data-notes-own<?= $cnHide(!$cnOwn) ?>>
                    <label class="form-label" for="<?= $cnE($cnId('Body')) ?>"><?= $cnE($cnT('body')) ?></label>
                    <textarea class="form-control" dir="auto" id="<?= $cnE($cnId('Body')) ?>" name="body" rows="3" maxlength="<?= ContentNoteService::BODY_MAX ?>" aria-describedby="<?= $cnE($cnId('BodyHint')) ?>"><?= $cnE($cnValues['body']) ?></textarea>
                    <div class="form-hint" id="<?= $cnE($cnId('BodyHint')) ?>"><?= $cnE($cnT('body_hint', ContentNoteService::BODY_MAX)) ?></div>
                </div>
                <div class="mb-3" data-notes-task<?= $cnHide($cnIsReply) ?>>
                    <label class="form-label" for="<?= $cnE($cnId('Block')) ?>"><?= $cnE($cnT('block')) ?></label>
                    <select class="form-select" id="<?= $cnE($cnId('Block')) ?>" name="block"<?= $cnIsReply ? ' disabled' : '' ?>>
                        <option value=""><?= $cnE($cnT('whole_content')) ?></option>
                        <?php foreach ($cnLabels as $cnBlockId => $cnLabel): ?>
                            <option value="<?= $cnE($cnBlockId) ?>"<?= (string) $cnBlockId === (string) $cnValues['block'] ? ' selected' : '' ?>><?= $cnE($cnLabel) ?></option>
                        <?php endforeach; ?>
                        <?php if (!$cnIsReply && $cnValues['block'] !== '' && !isset($cnLabels[$cnValues['block']]) && $cnMode === 'edit'): ?>
                            <option value="<?= $cnE($cnValues['block']) ?>" selected><?= $cnE($cnTarget['block_label']) ?></option>
                        <?php endif; ?>
                    </select>
                </div>
                <fieldset class="mb-3 cms-notes__people" data-notes-people>
                    <legend class="form-label"><?= $cnE($cnT('people')) ?></legend>
                    <label class="form-label fw-normal" for="<?= $cnE($cnId('People')) ?>"><?= $cnE($cnT('people_search')) ?></label>
                    <div class="input-group">
                        <input type="text" class="form-control" id="<?= $cnE($cnId('People')) ?>" name="people_q" maxlength="100" autocomplete="off" value="<?= $cnE($cnValues['people_q']) ?>" aria-describedby="<?= $cnE($cnId('PeopleHint')) ?>">
                        <button type="submit" class="btn" name="action" value="people"><?= $cnE($cnT('people_button')) ?></button>
                    </div>
                    <div class="form-hint" id="<?= $cnE($cnId('PeopleHint')) ?>"><?= $cnE($cnT('people_hint')) ?></div>
                    <p class="small mb-0" role="status" aria-live="polite" data-notes-people-status></p>
                    <ul class="cms-notes__persons">
                        <?php $cnPerson('', $cnT('nobody'), false, (int) $cnValues['assignee'] === 0, false, !$cnIsReply); ?>
                        <?php $cnPerson((string) $cnUserId, $cnT('me'), false, (int) $cnValues['assignee'] === $cnUserId, false, !$cnIsReply); ?>
                        <?php foreach ($cnPeople as $cnPersonId => $cnPersonName) {
                            $cnPerson((string) $cnPersonId, $cnPersonName, in_array($cnPersonId, $cnValues['mentions']), (int) $cnValues['assignee'] === $cnPersonId, $cnOwn, !$cnIsReply);
                        } ?>
                    </ul>
                </fieldset>
                <div class="mb-3" data-notes-task<?= $cnHide($cnIsReply) ?>>
                    <label class="form-label" for="<?= $cnE($cnId('Due')) ?>"><?= $cnE($cnT('due_on')) ?></label>
                    <input type="date" class="form-control cms-notes__due" id="<?= $cnE($cnId('Due')) ?>" name="due_on" value="<?= $cnE($cnValues['due_on']) ?>"<?= $cnIsReply ? ' disabled' : '' ?>>
                </div>
                <div class="mb-3" data-notes-own<?= $cnHide(!$cnOwn) ?>>
                    <label class="form-check mb-1"><input class="form-check-input" type="checkbox" name="notify" value="1"<?= $cnValues['notify'] ? ' checked' : '' ?> aria-describedby="<?= $cnE($cnId('NotifyHint')) ?>"><span class="form-check-label"><?= $cnE($cnT('notify')) ?></span></label>
                    <div class="form-hint" id="<?= $cnE($cnId('NotifyHint')) ?>"><?= $cnE($cnT('notify_hint')) ?></div>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary" name="action" value="<?= ['new' => 'create', 'reply' => 'reply', 'edit' => 'update'][$cnMode] ?>" data-notes-submit><?= $cnE($cnT(['new' => 'new', 'reply' => 'reply', 'edit' => 'save'][$cnMode])) ?></button>
                    <a class="btn" href="<?= $cnE(isset($contentNotes['page']) ? $contentNotes['page'] . '#contentNotes-' . $cnLocale : ContentNoteService::editorUrl($contentNotes['type'], $contentNotes['id'], $cnLocale)) ?>" data-notes-cancel<?= $cnHide($cnMode === 'new') ?>><?= $cnE($cnT('cancel')) ?></a>
                </div>
            </form>
        </div>
    </section>
<?php endforeach; ?>
