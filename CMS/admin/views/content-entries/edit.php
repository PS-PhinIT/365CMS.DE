<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Einträge eigener Inhaltstypen – Editor: Deutsch und Englisch in einem Formular, Freigabe, eigene Felder, Fassungen.
 * Formulare für Freigabe, Fassungen und Papierkorb stehen außerhalb des Speichern-Formulars.
 *
 * @var array<string, mixed> $ceData
 * @var \CMS\Services\Content\Types\ContentTypeDefinition $ceType
 * @var array<string, mixed> $ceEntry
 * @var int $ceId
 * @var callable $ceE
 * @var callable $ceDate
 * @var string $csrfToken
 */

use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJsService;
use CMS\Services\MediaDeliveryService;

$ceRoute = ContentEntriesModule::ROUTE;
$ceStatus = (string) ($ceEntry['status'] ?? ContentStatus::DRAFT);
$ceIsTrash = $ceStatus === ContentStatus::TRASH;
$ceForm = is_array($ceData['form'] ?? null) ? $ceData['form'] : null;
$cePublished = strtotime((string) ($ceEntry['published_at'] ?? ''));
$cePublishedDate = isset($ceForm['published_date']) ? (string) $ceForm['published_date'] : ($cePublished !== false ? date('Y-m-d', $cePublished) : '');
$cePublishedTime = isset($ceForm['published_time']) ? (string) $ceForm['published_time'] : ($cePublished !== false ? date('H:i', $cePublished) : '');
$ceImage = (string) ($ceEntry['featured_image'] ?? '');
// Gesperrte Felder der Rolle (4.6.1); ohne Bereichsregel null.
$fieldLocks = \CMS\Services\Content\Access\FieldLocks::forEditor($ceType->key, $ceId);
$ceEditor = static function (string $name, string $value, string $label) use ($ceE, $ceData, $fieldLocks): string {
    $content = trim($value);
    try {
        if ($content !== '') {
            $content = (string) json_encode(EditorJsContentNormalizer::normalize($content), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return EditorJsService::getInstance()->render($name, $content, [
            'keep_unknown_blocks' => true,
            'known_texts' => array_map(static fn (string $suffix): string => (string) ($ceData['stored']['content' . $suffix] ?? ''), ['', '_en']),
            'height' => 360, 'context' => 'cms-content-entry', 'aria_label' => $label, 'content_width' => 920, 'content_padding_x' => 28,
            'read_only' => $fieldLocks?->locks($name) ?? false,
        ]);
    } catch (\Throwable) {
        return '<textarea class="form-control" name="' . $ceE($name) . '" rows="10" aria-label="' . $ceE($label) . '">' . $ceE($value) . '</textarea>';
    }
};
$workflowPanel = [
    'type' => $ceType->key, 'id' => $ceId, 'status' => $ceStatus, 'author_id' => (int) ($ceEntry['author_id'] ?? 0), 'is_public' => (bool) $ceData['is_public'],
    'form_id' => 'entryWorkflowForm', 'editor_form_id' => 'entryForm', 'variant' => 'section',
    // Nach einem Konflikt stehen im Formular die Eingaben zum alten Stand: Dieser bleibt der geprüfte.
    'version' => \CMS\Services\ReusableBlocks\ReusableBlockService::getInstance()->reviewVersion((string) ($ceData['edit_form'][EditVersionGuard::FIELD_VERSION] ?? $ceData['edit_version'] ?? ''), 'content_entry', $ceId, false),
];
$ceLocales = ['' => 'Deutsch', '_en' => 'English'];
// Arbeitsfassung (4.5.0): Angaben aus DraftEditor::state(), null bei Entwürfen und ohne die Tabelle.
$draftState = is_array($ceData['draft_state'] ?? null) ? $ceData['draft_state'] : null;
$draftText = ContentDraftService::text(...);
$hasDraft = $draftState !== null && $draftState['exists'] && $draftState['readable'];
$draftPublishedUrl = $draftState !== null && !$draftState['expired'] && $ceType->active ? $ceType->entryPath((array) $ceData['stored'], 'de') : '';
$editGuard = $ceData['edit_guard'] ?? null;
// KI-Hilfe (4.4.3, F8-8): nur Aufgaben, die Rolle, Kontingent und Anbieter erlauben.
$ceAiTasks = $ceIsTrash ? [] : (array) ($ceData['ai_tasks'] ?? []);
$ceAiButtons = static function (string $suffix, array $buttons) use ($ceAiTasks): void {
    $buttons = array_intersect_key($buttons, array_flip($ceAiTasks));
    if ($buttons === []) {
        return;
    }
    ?>
    <div class="d-flex flex-wrap align-items-center gap-2 mt-2" data-ai-group>
        <?php foreach ($buttons as $task => $label): ?>
            <button type="button" class="btn btn-sm btn-outline-primary" data-ai-task="<?= $task ?>" data-suffix="<?= $suffix ?>"><i class="ti ti-wand me-1" aria-hidden="true"></i><?= $label ?></button>
        <?php endforeach; ?>
        <button type="button" class="btn btn-sm btn-link px-1" data-ai-undo hidden>Rückgängig</button>
        <span class="small text-secondary" role="status" aria-live="polite" data-ai-status></span>
    </div>
    <?php
};
?>
<?php if ($ceIsTrash): ?>
    <div class="alert alert-warning" role="status">Der Eintrag liegt im Papierkorb. Zum Bearbeiten zuerst in der Liste wiederherstellen.</div>
<?php endif; ?>
<?php $fieldLocks?->begin(); ?>
<form method="post" action="<?= $ceE($ceRoute) ?>" id="entryForm">
    <input type="hidden" name="csrf_token" value="<?= $ceE($csrfToken) ?>">
    <input type="hidden" name="type" value="<?= $ceE($ceType->key) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= $ceId ?>">
    <?= \CMS\Services\Content\Drafts\DraftEditor::defaultButton($draftState) ?>
    <?= \CMS\Services\Content\Drafts\DraftEditor::templatesField('content_entry', $ceId, $_POST) ?>
    <?php if ($editGuard !== null): ?>
        <?php $editGuardReloadUrl = $ceType->adminUrl(['action' => 'edit', 'id' => $ceId]); $editGuardListUrl = $ceType->adminUrl(); require __DIR__ . '/../partials/edit-guard.php'; ?>
    <?php else: ?>
        <?= EditVersionGuard::fields((string) ($ceData['edit_version'] ?? ''), (array) ($ceData['edit_form'] ?? []), $ceType->adminUrl(['action' => 'edit', 'id' => $ceId]),
            EditVersionGuard::statusNotice(ContentStatus::label((string) ($ceData['stored']['status'] ?? '')), ContentStatus::label(\CMS\Services\Content\EditLockService::targetStatus((array) ($ceData['edit_form'] ?? []))))) ?>
    <?php endif; ?>
    <?php if ($draftState !== null): ?>
        <?php $draftLoaded = $ceType->hasContent ? array_intersect_key($ceEntry, array_flip(array_map(static fn (string $suffix): string => 'content' . $suffix, array_keys($ceLocales)))) : []; $draftPreviewLocales = count($ceLocales) > 1 ? ['de' => $ceLocales[''], 'en' => $ceLocales['_en']] : ['de' => '']; require __DIR__ . '/../partials/content-draft.php'; ?>
    <?php endif; ?>
    <?php if ($ceAiTasks !== []): ?>
        <input type="hidden" data-ai-assist data-type="<?= $ceE($ceType->key) ?>" data-token="<?= $ceE(\CMS\Security::instance()->generateToken('admin_ai_assist')) ?>">
    <?php endif; ?>
    <div class="row g-4">
        <div class="col-xl-8">
            <?php if ($ceId > 0 && !$ceIsTrash && ($ceMore = \CMS\Services\Content\Translation\LocaleRegistry::additional()) !== []): ?>
                <p class="mb-3">Weitere Sprachen:
                    <?php foreach ($ceMore as $ceMoreLocale): ?>
                        <a class="btn btn-sm btn-outline-secondary ms-1" href="<?= $ceE('/admin/translations?action=edit&type=content_entry&id=' . $ceId . '&locale=' . $ceMoreLocale) ?>"><?= $ceE(\CMS\Services\Content\Translation\LocaleRegistry::label($ceMoreLocale)) ?></a>
                    <?php endforeach; ?>
                </p>
            <?php endif; ?>
            <?php foreach ($ceLocales as $ceSuffix => $ceLocaleLabel): ?>
                <div class="card mb-4">
                    <div class="card-header"><h2 class="card-title"><?= $ceE($ceLocaleLabel) ?></h2></div>
                    <div class="card-body">
                        <?php if ($ceSuffix === '_en'): ?><p class="form-hint mt-0">Optional. Ohne englische Fassung zeigt die englische Website den deutschen Text.</p><div class="mb-3"><?php $ceAiButtons('_en', ['translate' => 'Mit KI aus dem Deutschen übersetzen']); ?></div><?php endif; ?>
                        <div class="row g-3 mb-3">
                            <div class="col-md-7">
                                <label class="form-label<?= $ceSuffix === '' ? ' required' : '' ?>" for="entryTitle<?= $ceSuffix ?>">Titel</label>
                                <input type="text" class="form-control" id="entryTitle<?= $ceSuffix ?>" name="title<?= $ceSuffix ?>" maxlength="255" value="<?= $ceE($ceEntry['title' . $ceSuffix] ?? '') ?>">
                            </div>
                            <div class="col-md-5">
                                <label class="form-label" for="entrySlug<?= $ceSuffix ?>">Slug</label>
                                <input type="text" class="form-control" id="entrySlug<?= $ceSuffix ?>" name="slug<?= $ceSuffix ?>" maxlength="<?= ContentEntryService::SLUG_MAX ?>" value="<?= $ceE($ceEntry['slug' . $ceSuffix] ?? '') ?>" aria-describedby="entrySlugHint<?= $ceSuffix ?>">
                                <div class="form-hint" id="entrySlugHint<?= $ceSuffix ?>"><?= $ceSuffix === '' ? 'Leer: aus dem Titel gebildet.' : 'Leer: wie im Deutschen.' ?></div>
                            </div>
                        </div>
                        <?php if ($ceType->hasExcerpt): ?>
                            <div class="mb-3">
                                <label class="form-label" for="entryExcerpt<?= $ceSuffix ?>">Kurztext</label>
                                <textarea class="form-control" id="entryExcerpt<?= $ceSuffix ?>" name="excerpt<?= $ceSuffix ?>" rows="3" maxlength="1000"><?= $ceE($ceEntry['excerpt' . $ceSuffix] ?? '') ?></textarea>
                                <?php $ceAiButtons($ceSuffix, ($ceType->hasContent ? ['summary' => 'Kurztext mit KI vorschlagen'] : []) + ['rewrite' => 'Kurztext mit KI überarbeiten']); ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($ceType->hasContent): ?>
                            <div class="form-label">Inhalt</div>
                            <div id="entryContent<?= $ceSuffix ?>"><?= $ceEditor('content' . $ceSuffix, (string) ($ceEntry['content' . $ceSuffix] ?? ''), 'Inhalt (' . $ceLocaleLabel . ')') ?></div>
                            <?php
                            $linkSuggestions = ['type' => 'content_entry', 'id' => $ceId, 'locale' => $ceSuffix === '' ? 'de' : 'en', 'editor' => '#entryContent' . $ceSuffix, 'own_card' => 'mt-3'];
                            require __DIR__ . '/../partials/link-suggestions-card.php';
                            ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php $customFieldsCard = ['type' => $ceType->key, 'row' => $ceEntry]; require __DIR__ . '/../partials/custom-fields-card.php'; ?>
        </div>

        <div class="col-xl-4">
            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title">Veröffentlichen</h2></div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label" for="entryStatus">Status</label>
                        <select class="form-select" id="entryStatus" name="status">
                            <?php foreach (ContentStatus::EDITABLE as $ceOption): ?>
                                <option value="<?= $ceE($ceOption) ?>"<?= $ceStatus === $ceOption ? ' selected' : '' ?>><?= $ceE(ContentStatus::label($ceOption)) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (!$ceData['can_publish']): ?><div class="form-hint">Veröffentlichen braucht eine Freigabe: Der Eintrag wird dann zur Prüfung eingereicht.</div><?php endif; ?>
                    </div>
                    <?php $accessCard = ['type' => $ceType->key, 'id' => (int) ($ceEntry['id'] ?? 0)]; require __DIR__ . '/../partials/content-access-card.php'; ?>
                    <div class="row g-2 mb-3">
                        <div class="col-7"><label class="form-label" for="entryDate">Datum</label><input type="date" class="form-control" id="entryDate" name="published_date" value="<?= $ceE($cePublishedDate) ?>" aria-describedby="entryDateHint"></div>
                        <div class="col-5"><label class="form-label" for="entryTime">Uhrzeit</label><input type="time" class="form-control" id="entryTime" name="published_time" value="<?= $ceE($cePublishedTime) ?>"></div>
                        <div class="form-hint" id="entryDateHint">In der Zukunft: erscheint erst dann. Leer: Zeitpunkt der Veröffentlichung.</div>
                    </div>
                    <?php if ($draftState !== null && $draftState['readable']): ?>
                        <?php require __DIR__ . '/../partials/content-draft-save.php'; ?>
                    <?php else: ?>
                        <button type="submit" class="btn btn-primary w-100"<?= $ceIsTrash ? ' disabled' : '' ?>><i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Speichern</button>
                    <?php endif; ?>
                    <?php require __DIR__ . '/../partials/content-workflow-panel.php'; ?>
                </div>
            </div>

            <?php if (($ceData['schema'] ?? null) !== null): ?>
                <div class="card mb-4">
                    <div class="card-header"><h2 class="card-title">Strukturierte Daten</h2></div>
                    <div class="card-body">
                        <p class="mb-1"><?= $ceE(\CMS\Services\SEO\EntrySchema::TYPES[$ceData['schema']['type']][0]) ?>:
                            <?php if ($ceData['schema']['missing'] === []): ?>
                                <span class="badge bg-green-lt">vollständig</span>
                            <?php else: ?>
                                <span class="badge bg-yellow-lt">unvollständig</span>
                            <?php endif; ?>
                        </p>
                        <div class="form-hint"><?= $ceData['schema']['missing'] === []
                            ? 'Stand der letzten Speicherung. Suchmaschinen erhalten alle Pflichtangaben.'
                            : 'Es fehlt: ' . $ceE(implode(', ', $ceData['schema']['missing'])) . '. Bis dahin gilt der Eintrag als allgemeine Seite.' ?></div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($ceType->hasImage): ?>
                <div class="card mb-4">
                    <div class="card-header"><h2 class="card-title">Beitragsbild</h2></div>
                    <div class="card-body d-flex flex-column gap-2">
                        <div id="featuredImagePreview"><?php if ($ceImage !== ''): ?><img src="<?= $ceE(MediaDeliveryService::getInstance()->normalizeUrl($ceImage, true)) ?>" alt="" class="img-fluid rounded cms-featured-image-preview"><?php endif; ?></div>
                        <input type="hidden" name="featured_image" id="featuredImageInput" value="<?= $ceE($ceImage) ?>">
                        <input type="hidden" name="featured_image_temp_path" id="featuredImageInput_temp_path" value="<?= $ceE($ceForm['featured_image_temp_path'] ?? '') ?>">
                        <div id="featuredImageEmpty" class="text-secondary small<?= $ceImage !== '' ? ' d-none' : '' ?>">Noch kein Bild ausgewählt.</div>
                        <button type="button" class="btn btn-sm btn-outline-primary w-100" id="featuredImageBtn">Bild auswählen</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary<?= $ceImage === '' ? ' d-none' : '' ?>" id="featuredImageRemove">Entfernen</button>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</form>
<?php $fieldLocks?->end(); ?>
<?php
$workflowFormAction = $ceType->adminUrl();
$workflowFormCsrfToken = $csrfToken;
require __DIR__ . '/../partials/content-workflow-form.php';
require __DIR__ . '/../partials/content-draft-preview-form.php';
if (!$ceIsTrash && $ceType->hasContent) {
    $accessibilityCard = ['type' => $ceType->key, 'id' => $ceId, 'form' => 'entryForm', 'editors' => ['de' => '#entryContent', 'en' => '#entryContent_en']];
    require __DIR__ . '/../partials/accessibility-card.php';
    $contentNotes = ['type' => $ceType->key, 'id' => $ceId, 'author_id' => (int) ($ceEntry['author_id'] ?? 0), 'locales' => []];
    foreach (['de' => '', 'en' => '_en'] as $ceLocale => $ceSuffix) {
        $contentNotes['locales'][$ceLocale] = ['content' => (string) ($ceEntry['content' . $ceSuffix] ?? ''), 'editor' => '#entryContent' . $ceSuffix, 'label' => $ceLocales[$ceSuffix]];
    }
    require __DIR__ . '/../partials/content-notes.php';
}
?>

<?php if ($ceId > 0): ?>
    <div class="row g-4">
        <div class="col-xl-8">
            <div class="card mb-4" id="entryRevisions">
                <div class="card-header"><h2 class="card-title">Fassungen</h2></div>
                <?php if ($draftState !== null && $draftState['readable'] && count($ceData['revisions'] ?? []) > 1): ?>
                    <div class="card-body"><p class="text-secondary mb-0"><?= $ceE($draftText('revision_scope')) ?></p></div>
                <?php endif; ?>
                <?php if (($ceData['revisions'] ?? []) === []): ?>
                    <div class="card-body"><p class="text-secondary mb-0">Noch keine gespeicherten Fassungen.</p></div>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($ceData['revisions'] as $ceIndex => $ceRevision): ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                <span><?= $ceE($ceDate($ceRevision['created_at'])) ?> · <?= $ceE($ceRevision['label']) ?><span class="text-secondary small d-block"><?= $ceE(implode(' · ', array_filter([$ceRevision['user_name'], $ceRevision['source_label'], $ceRevision['title']]))) ?></span></span>
                                <?php if ($ceIndex === 0): ?>
                                    <span class="text-secondary small">Aktuell</span>
                                <?php elseif ($draftState !== null): ?>
                                    <?php if ($draftState['readable']): ?>
                                        <?php $draftRevision = ['id' => $ceRevision['id'], 'label' => $ceDate($ceRevision['created_at']), 'question' => $ceData['revision_question'], 'form' => 'entryForm']; require __DIR__ . '/../partials/content-draft-revision.php'; ?>
                                    <?php endif; ?>
                                <?php elseif (!$ceIsTrash): ?>
                                    <form method="post" action="<?= $ceE($ceRoute) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= $ceE($csrfToken) ?>">
                                        <input type="hidden" name="type" value="<?= $ceE($ceType->key) ?>">
                                        <input type="hidden" name="action" value="restore_revision">
                                        <input type="hidden" name="id" value="<?= $ceId ?>">
                                        <input type="hidden" name="revision_id" value="<?= (int) $ceRevision['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary" aria-label="Fassung vom <?= $ceE($ceDate($ceRevision['created_at'])) ?> wiederherstellen">Wiederherstellen</button>
                                    </form>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!$ceIsTrash): ?>
            <div class="col-xl-4">
                <form method="post" action="<?= $ceE($ceRoute) ?>">
                    <input type="hidden" name="csrf_token" value="<?= $ceE($csrfToken) ?>">
                    <input type="hidden" name="type" value="<?= $ceE($ceType->key) ?>">
                    <input type="hidden" name="action" value="bulk">
                    <input type="hidden" name="bulk_action" value="trash">
                    <input type="hidden" name="ids[]" value="<?= $ceId ?>">
                    <button type="submit" class="btn btn-outline-danger w-100"><i class="ti ti-trash me-1" aria-hidden="true"></i>In den Papierkorb</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php
if ($ceType->hasImage) {
    $pickerTitleInputId = 'entryTitle';
    $pickerSlugInputId = 'entrySlug';
    $pickerDialogTitle = 'Beitragsbild auswählen';
    $pickerIsNew = $ceId <= 0;
    $pickerContentType = 'page';
    $pickerFilenamePrefix = '';
    require __DIR__ . '/../partials/featured-image-picker.php';
    $ceUiConfig = [
        'formId' => 'entryForm', 'removeButtonId' => 'featuredImageRemove', 'imageInputId' => 'featuredImageInput',
        'tempPathInputId' => 'featuredImageInput_temp_path', 'previewContainerId' => 'featuredImagePreview', 'emptyStateId' => 'featuredImageEmpty',
    ];
    ?>
    <input type="hidden" id="contentEditorUiConfig" value="<?= $ceE((string) json_encode($ceUiConfig)) ?>">
    <?php
}
