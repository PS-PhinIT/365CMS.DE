<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sprachfassung bearbeiten (4.4.0, V44-02). Englisch: nur SEO-Angaben, Titel und Text stehen im Editor des Inhalts.
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 */

use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Translation\FeatureTranslation;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJsService;
use CMS\Services\Knowledgebase\Service\SectionContent;
use CMS\Services\Knowledgebase\Support\ContentSections;

$trE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$trRoute = TranslationsModule::ROUTE;
$trType = (string) $data['type'];
$trId = (int) $data['id'];
$trLocale = (string) $data['locale'];
$trLang = LocaleRegistry::languageTag($trLocale);
$trEntity = $data['entity'];
$trValues = $data['values'];
$trMeta = $trValues['meta'];
$trSeoOnly = (bool) $data['seo_only'];
$trMetaFields = $data['meta_fields'];
$trLabel = LocaleRegistry::label($trLocale);
$trSourceUrl = ['post' => '/admin/posts?action=edit&id=', 'page' => '/admin/pages?action=edit&id=', 'content_entry' => '/admin/content-entries?action=edit&id=',
    'download' => '/admin/downloads?action=edit&id=', 'kb_entry' => '/admin/knowledgebase?section=edit&id='][$trType] . $trId;
$trSourceHtml = '';
$trSourceSections = [];
if (!$trSeoOnly) {
    try {
        if ($trType === FeatureTranslation::KB_ENTRY) {
            $trSourceSections = FeatureTranslation::split((string) $trEntity['content']);
            foreach (SectionContent::instance()->renderEntrySections($trSourceSections) as $trSection) {
                $trSourceHtml .= '<h3 class="h4">' . $trE($trSection['heading']) . '</h3>' . $trSection['html'];
            }
        } else {
            $trSourceHtml = \CMS\Services\EditorService::getInstance()->renderContent((string) ($trEntity['content'] ?? ''));
        }
    } catch (\Throwable) {
    }
}
$trHidden = static function (string $action) use ($trE, $csrfToken, $trType, $trId, $trLocale): string {
    $html = '';
    foreach (['csrf_token' => $csrfToken, 'action' => $action, 'type' => $trType, 'id' => $trId, 'locale' => $trLocale] as $name => $value) {
        $html .= '<input type="hidden" name="' . $name . '" value="' . $trE($value) . '">';
    }

    return $html;
};
$trDate = static fn (string $value): string => ($time = strtotime($value)) !== false ? date('d.m.Y H:i', $time) : '';
$trPublished = $trValues['status'] === TranslationRepository::PUBLISHED;
// Arbeitsfassung (4.5.0): Angaben aus DraftEditor::state(), null bei Entwürfen und ohne die Tabelle.
$draftState = is_array($data['draft']) ? $data['draft'] : null;
$draftText = \CMS\Services\Content\Drafts\ContentDraftService::text(...);
$hasDraft = $draftState !== null && $draftState['exists'] && $draftState['readable'];
$draftPublishedUrl = $draftState !== null ? (string) $data['public_url'] : '';
$trUrl = TranslationsModule::editUrl($trType, $trId, $trLocale);
$trLocked = $draftState === null && !$trSeoOnly && $data['exists'] && !$data['can_publish'] && $trPublished;
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <div class="page-pretitle"><a href="<?= $trE($trRoute) ?>">Übersetzungen</a> · <?= $trE($trLabel) ?></div>
                <h1 class="page-title mb-0"><?= $trE($trEntity['title'] !== '' ? $trEntity['title'] : '#' . $trId) ?></h1>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php if (TranslationsModule::opensSource($trType)): ?><a class="btn btn-outline-secondary" href="<?= $trE($trSourceUrl) ?>">Deutsche Fassung bearbeiten</a><?php endif; ?>
                <a class="btn btn-outline-secondary" href="<?= $trE($trRoute . '?' . http_build_query(['action' => 'xliff', 'type' => $trType, 'id' => $trId, 'locale' => $trLocale])) ?>">Als XLIFF laden</a>
                <?php if ($data['public_url'] !== '' && !$hasDraft): ?><a class="btn btn-outline-secondary" href="<?= $trE($data['public_url']) ?>" target="_blank" rel="noopener">Ansehen</a><?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <?php if ($data['outdated']): ?>
            <div class="alert alert-warning" role="status"><?= $trE($draftText('translation_outdated')) ?></div>
        <?php endif; ?>
        <?php if ($trLocked): ?>
            <div class="alert alert-info" role="status">Diese Fassung ist veröffentlicht. Zum Ändern brauchst du das Freigaberecht.</div>
        <?php endif; ?>

        <?php if ($draftState !== null && !$draftState['can_publish']): ?>
            <div class="alert alert-info" role="status"><?= $trE($draftText('translation_needs_right')) ?></div>
        <?php endif; ?>
        <?php if ($data['seo_draft']): ?>
            <div class="alert alert-info" role="status"><?= $trE($draftText('seo_info')) ?></div>
        <?php endif; ?>

        <?php if ($data['glossary'] !== []): ?>
            <details class="card cms-collapsible-card mb-4" id="translationGlossaryTerms">
                <summary class="card-header cms-collapsible-card__summary"><span class="card-title">Fachbegriffe in diesem Text (<?= count($data['glossary']) ?>)</span><span class="cms-collapsible-card__chevron" aria-hidden="true"></span></summary>
                <ul class="list-group list-group-flush">
                    <?php foreach ($data['glossary'] as $trRule): ?>
                        <li class="list-group-item py-2"><?= $trE($trRule['source']) ?> → <strong lang="<?= $trE($trLang) ?>"><?= $trE($trRule['target']) ?></strong><?php if ($trRule['note'] !== ''): ?><div class="small text-secondary"><?= $trE($trRule['note']) ?></div><?php endif; ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>

        <?php
        // Gesperrte Felder der Rolle (4.6.1); ohne Bereichsregel und bei Typen ohne Regeln null.
        $fieldLocks = \CMS\Services\Content\Access\FieldLocks::forEditor($trType, $trId, 0, $trLocale);
        $fieldLocks?->begin();
        ?>
        <form method="post" action="<?= $trE($trRoute) ?>" id="translationForm">
            <?= $trHidden('save') ?>
            <?= \CMS\Services\Content\Drafts\DraftEditor::defaultButton($draftState, $draftState['can_publish'] ?? true) ?>
            <?php if (in_array($trType, ['post', 'page', 'content_entry'], true)): ?>
                <?= \CMS\Services\Content\Drafts\DraftEditor::templatesField($trType, $trId, $_POST) ?>
            <?php endif; ?>
            <?php if ($data['edit_guard'] !== null): ?>
                <?php $editGuard = $data['edit_guard']; $editGuardReloadUrl = $trUrl; $editGuardListUrl = $trRoute; require __DIR__ . '/../partials/edit-guard.php'; ?>
            <?php else: ?>
                <?= \CMS\Services\Content\EditVersionGuard::fields($data['edit_version'], $data['edit_form'], $trUrl, $data['status_notice']) ?>
            <?php endif; ?>
            <?php
            $trSections = $trType === FeatureTranslation::KB_ENTRY ? FeatureTranslation::split((string) $trValues['content']) : [];
            $draftLoaded = [];
            foreach ($trType === FeatureTranslation::KB_ENTRY ? $trSections : ['' => (string) $trValues['content']] as $trColumn => $trText) {
                $draftLoaded[$trColumn !== '' ? 'section_' . $trColumn : 'content'] = $trText;
            }
            require __DIR__ . '/../partials/content-draft.php';
            ?>
            <div class="row g-4">
                <div class="col-xl-8">
                    <?php if ($trSeoOnly): ?>
                        <div class="alert alert-info" role="status">Titel, Slug und Text der englischen Fassung stehen im <a href="<?= $trE($trSourceUrl . '&lang=en') ?>">Editor des Inhalts</a>. Hier pflegst du die SEO-Angaben.</div>
                    <?php else: ?>
                        <div class="card mb-4">
                            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <h2 class="card-title"><?= $trE($trLabel) ?></h2>
                                <?php if (!$trLocked && \CMS\Auth::instance()->isAdmin() && ($trService = TranslationsModule::serviceLabel()) !== ''): ?>
                                    <button type="submit" name="action" value="suggest" class="btn btn-sm btn-outline-primary" formnovalidate>Aus dem Deutschen mit <?= $trE($trService) ?> übersetzen</button>
                                <?php endif; ?>
                            </div>
                            <div class="card-body">
                                <div class="row g-3 mb-3">
                                    <div class="col-md-7">
                                        <label class="form-label required" for="trTitle">Titel</label>
                                        <input type="text" class="form-control" dir="auto" id="trTitle" name="title" maxlength="255" required lang="<?= $trE($trLang) ?>" value="<?= $trE($trValues['title']) ?>" aria-describedby="trTitleSource">
                                        <div class="form-hint" id="trTitleSource">Deutsch: <?= $trE($trEntity['title']) ?></div>
                                    </div>
                                    <div class="col-md-5">
                                        <label class="form-label" for="trSlug">Slug</label>
                                        <input type="text" class="form-control" id="trSlug" name="slug" maxlength="190" value="<?= $trE($trValues['slug']) ?>" aria-describedby="trSlugHint">
                                        <div class="form-hint" id="trSlugHint">Leer: aus dem Titel gebildet. Deutsch: <?= $trE($trEntity['slug']) ?></div>
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label" for="trExcerpt">Kurztext</label>
                                    <textarea class="form-control" dir="auto" id="trExcerpt" name="excerpt" rows="3" maxlength="5000" lang="<?= $trE($trLang) ?>"<?= trim((string) ($trEntity['excerpt'] ?? '')) !== '' ? ' aria-describedby="trExcerptSource"' : '' ?>><?= $trE($trValues['excerpt']) ?></textarea>
                                    <?php if (trim((string) ($trEntity['excerpt'] ?? '')) !== ''): ?><div class="form-hint" id="trExcerptSource">Deutsch: <?= $trE($trEntity['excerpt']) ?></div><?php endif; ?>
                                </div>
                                <?php
                                $trEditor = static function (string $name, string $value, string $label, int $height) use ($trE, $data, $fieldLocks): string {
                                    $content = trim($value);
                                    try {
                                        if ($content !== '') {
                                            $content = (string) json_encode(EditorJsContentNormalizer::normalize($content), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                        }

                                        return EditorJsService::getInstance()->render($name, $content, [
                                            'keep_unknown_blocks' => true,
                                            'known_texts' => [$data['stored_content']],
                                            'height' => $height, 'context' => 'cms-translation', 'aria_label' => $label, 'content_width' => 920, 'content_padding_x' => 28,
                                            'read_only' => $fieldLocks?->locks($name) ?? false,
                                        ]);
                                    } catch (\Throwable) {
                                        return '<textarea class="form-control" name="' . $trE($name) . '" rows="10" aria-label="' . $trE($label) . '">' . $trE($value) . '</textarea>';
                                    }
                                };
                                if ($trType === FeatureTranslation::KB_ENTRY): ?>
                                    <div class="mb-3">
                                        <label class="form-label" for="trTooltip">Tooltip-Text</label>
                                        <textarea class="form-control" dir="auto" id="trTooltip" name="meta[tooltip_text]" rows="2" maxlength="5000" lang="<?= $trE($trLang) ?>"<?= trim((string) ($trEntity['tooltip_text'] ?? '')) !== '' ? ' aria-describedby="trTooltipSource"' : '' ?>><?= $trE($trMeta['tooltip_text'] ?? '') ?></textarea>
                                        <?php if (trim((string) ($trEntity['tooltip_text'] ?? '')) !== ''): ?><div class="form-hint" id="trTooltipSource">Deutsch: <?= $trE($trEntity['tooltip_text']) ?></div><?php endif; ?>
                                    </div>
                                    <p class="form-hint">Leere Bereiche zeigt die Seite nicht an. Keyword, Synonyme und Kategorie gelten für alle Sprachen.</p>
                                    <?php foreach (ContentSections::definitions() as $trSection): ?>
                                        <section class="mb-4">
                                            <h3 class="h4 mb-2"><?= $trE($trSection['label']) ?><?= ($trSourceSections[$trSection['column']] ?? '') === '' ? ' <span class="text-secondary fw-normal small">(im Deutschen leer)</span>' : '' ?></h3>
                                            <?= $trEditor('section_' . $trSection['column'], $trSections[$trSection['column']] ?? '', $trSection['label'] . ' (' . $trLabel . ')', $trSection['height']) ?>
                                        </section>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="form-label"><?= $trType === FeatureTranslation::DOWNLOAD ? 'Beschreibung' : 'Inhalt' ?></div>
                                    <div id="trContent"><?= $trEditor('content', (string) $trValues['content'], 'Inhalt (' . $trLabel . ')', 360) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <details class="card cms-collapsible-card mb-4">
                            <summary class="card-header cms-collapsible-card__summary"><span class="card-title">Deutscher Text zum Vergleich</span><span class="cms-collapsible-card__chevron" aria-hidden="true"></span></summary>
                            <div class="card-body" lang="de"><?= $trSourceHtml !== '' ? $trSourceHtml : '<p class="text-secondary mb-0">Die deutsche Fassung hat keinen Text.</p>' ?></div>
                        </details>
                    <?php endif; ?>

                    <div class="card mb-4">
                        <div class="card-header"><h2 class="card-title">SEO (<?= $trE($trLabel) ?>)</h2></div>
                        <div class="card-body">
                            <p class="form-hint mt-0">Leere Felder bildet das CMS aus Titel, Kurztext und Text dieser Sprache.<?= isset($trMetaFields['og_image']) ? ' Vorschaubild, Robots-Angaben und Schema-Typ gelten für alle Sprachen und stehen beim deutschen Inhalt.' : '' ?></p>
                            <div class="mb-3">
                                <label class="form-label" for="trMetaTitle">Meta-Titel</label>
                                <input type="text" class="form-control" id="trMetaTitle" name="meta[meta_title]" maxlength="255" lang="<?= $trE($trLang) ?>" value="<?= $trE($trMeta['meta_title'] ?? '') ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="trMetaDescription">Meta-Beschreibung</label>
                                <textarea class="form-control" id="trMetaDescription" name="meta[meta_description]" rows="2" maxlength="2000" lang="<?= $trE($trLang) ?>"><?= $trE($trMeta['meta_description'] ?? '') ?></textarea>
                            </div>
                            <?php if (isset($trMetaFields['canonical_url'])): ?>
                            <div class="mb-3">
                                <label class="form-label" for="trCanonical">Canonical</label>
                                <input type="text" class="form-control" id="trCanonical" name="meta[canonical_url]" maxlength="500" value="<?= $trE($trMeta['canonical_url'] ?? '') ?>" aria-describedby="trCanonicalHint">
                                <div class="form-hint" id="trCanonicalHint">Leer: Adresse dieser Sprachfassung. Der Canonical der deutschen Fassung gilt hier nicht.</div>
                            </div>
                            <div class="row g-3">
                                <?php foreach (['og' => 'Soziale Netzwerke', 'twitter' => 'X'] as $trNetwork => $trNetworkLabel): ?>
                                    <fieldset class="col-md-6">
                                        <legend class="form-label"><?= $trE($trNetworkLabel) ?></legend>
                                        <?php foreach (['title' => ['Titel', 255], 'description' => ['Beschreibung', 1000], 'image' => ['Bild (Adresse oder Pfad)', 500]] as $trField => [$trFieldLabel, $trMax]): $trKey = $trNetwork . '_' . $trField; ?>
                                            <div class="mb-2">
                                                <label class="form-label" for="tr_<?= $trKey ?>"><?= $trE($trFieldLabel) ?></label>
                                                <input type="text" class="form-control" id="tr_<?= $trKey ?>" name="meta[<?= $trKey ?>]" maxlength="<?= $trMax ?>" value="<?= $trE($trMeta[$trKey] ?? '') ?>">
                                            </div>
                                        <?php endforeach; ?>
                                    </fieldset>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-xl-4">
                    <div class="card mb-4">
                        <div class="card-header"><h2 class="card-title">Speichern</h2></div>
                        <div class="card-body">
                            <?php if (!$trSeoOnly): ?>
                                <div class="mb-3">
                                    <label class="form-label" for="trStatus">Status</label>
                                    <select class="form-select" id="trStatus" name="status" aria-describedby="trStatusHint">
                                        <option value="draft"<?= $trPublished ? '' : ' selected' ?>>Entwurf</option>
                                        <option value="published"<?= $trPublished ? ' selected' : '' ?><?= $data['can_publish'] ? '' : ' disabled' ?>>Veröffentlicht</option>
                                    </select>
                                    <div class="form-hint" id="trStatusHint"><?= $data['can_publish'] ? 'Sichtbar ist die Fassung, solange auch der Inhalt selbst veröffentlicht ist.' : ($data['approval'] !== null ? $trE(ApprovalStages::text('translation_stages')) : 'Veröffentlichen braucht das Freigaberecht.') ?></div>
                                </div>
                            <?php endif; ?>
                            <?php if ($draftState !== null && $draftState['readable']): ?>
                                <?php $draftSave = ['direct' => false]; require __DIR__ . '/../partials/content-draft-save.php'; ?>
                            <?php else: ?>
                                <button type="submit" class="btn btn-primary w-100"<?= $trLocked ? ' disabled' : '' ?>><i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Speichern</button>
                            <?php endif; ?>
                            <?php if ($data['approval'] !== null && $data['approval']['state'] === null): ?>
                                <?php if ($data['approval']['returned'] !== null): ?>
                                    <p class="form-hint mt-2 mb-0"><?= $trE($draftText('review.returned', $trDate($data['approval']['returned']['created_at']), $data['approval']['returned']['user_name'] ?: '–')) ?><br><?= nl2br($trE($data['approval']['returned']['comment'])) ?></p>
                                <?php endif; ?>
                                <button type="submit" name="approval_submit" value="1" class="btn btn-outline-primary w-100 mt-2"><i class="ti ti-send me-1" aria-hidden="true"></i><?= $trE($draftText('review.submit')) ?></button>
                            <?php endif; ?>
                            <?php
                            // Erst fragen, ob es Pakete gibt: Der Typ eines Eintrags kostet eine Abfrage.
                            $releaseType = !$trSeoOnly && $data['exists'] && \CMS\Services\Content\Releases\ReleaseService::isUsed() ? \CMS\Services\Content\Translation\TranslationEditorService::workflowType($trType, $trId) : '';
                            if ($releaseType !== '') {
                                $releaseContent = ['type' => $releaseType, 'id' => $trId, 'locale' => $trLocale, 'offer' => ($trEntity['status'] ?? '') !== 'trash'];
                                require __DIR__ . '/../partials/content-release-hint.php';
                            }
                            ?>
                            <?php if ($data['updated_at'] !== '' && !$trSeoOnly): ?><p class="text-secondary small mt-2 mb-0">Zuletzt geändert: <?= $trE($trDate($data['updated_at'])) ?></p><?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </form>
        <?php $fieldLocks?->end(); ?>
        <?php require __DIR__ . '/../partials/content-draft-preview-form.php'; ?>
        <?php if (($data['approval']['state'] ?? null) !== null): ?>
            <section class="card mb-4" aria-labelledby="translationApprovalTitle">
                <div class="card-header"><h2 class="card-title" id="translationApprovalTitle"><?= $trE($draftText('review.title')) ?> <span class="badge bg-yellow-lt ms-1"><?= $trE($draftText('review.badge')) ?></span></h2></div>
                <form method="post" action="<?= $trE($trRoute) ?>" class="card-body">
                    <?= $trHidden('approval') ?>
                    <input type="hidden" name="approval_version" value="<?= $trE($data['approval']['state']['version']) ?>">
                    <p class="form-hint"><?= $trE(ApprovalStages::text('translation_saved_only')) ?></p>
                    <?php $approvalState = $data['approval']['state']; $approvalControls = ['name' => 'approval_step', 'form' => '']; require __DIR__ . '/../partials/content-approval-progress.php'; ?>
                    <label class="form-label" for="approvalComment"><?= $trE($draftText('review.comment')) ?></label>
                    <textarea class="form-control" id="approvalComment" name="approval_comment" rows="2" maxlength="<?= ContentWorkflow::COMMENT_MAX ?>"></textarea>
                    <?php if ($data['approval']['state']['can_withdraw']): ?>
                        <button type="submit" class="btn btn-sm btn-outline-secondary mt-2" name="approval_step" value="withdraw"><?= $trE($draftText('review.withdraw')) ?></button>
                    <?php endif; ?>
                </form>
            </section>
        <?php endif; ?>
        <?php
        if (!$trSeoOnly && ($trEntity['status'] ?? '') !== 'trash' && in_array($trType, ['post', 'page', 'content_entry'], true)) {
            $contentNotes = ['type' => $trType === 'content_entry' ? (string) (\CMS\Services\Content\Types\ContentTypeRepository::getInstance()->find((int) ($trEntity['content_type_id'] ?? 0))?->key ?? '') : $trType,
                'id' => $data['exists'] ? $trId : 0, 'author_id' => (int) ($trEntity['author_id'] ?? 0), 'locales' => [$trLocale => ['content' => (string) $trValues['content'], 'editor' => '#trContent']]];
            require __DIR__ . '/../partials/content-notes.php';
        }
        ?>

        <?php if (!$trSeoOnly && $data['exists']): ?>
            <div class="row g-4">
                <div class="col-xl-8">
                    <div class="card mb-4">
                        <div class="card-header"><h2 class="card-title">Frühere Versionen</h2></div>
                        <?php if ($draftState !== null && $draftState['readable'] && $data['revisions'] !== []): ?>
                            <div class="card-body"><p class="text-secondary mb-0"><?= $trE($draftText('revision_scope')) ?></p></div>
                        <?php endif; ?>
                        <?php if ($data['revisions'] === []): ?>
                            <div class="card-body"><p class="text-secondary mb-0">Noch keine früheren Versionen.</p></div>
                        <?php else: ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($data['revisions'] as $trRevision): ?>
                                    <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                        <span><?= $trE($trDate($trRevision['created_at'])) ?><span class="text-secondary small d-block"><?= $trE(implode(' · ', array_filter([$trRevision['user_name'], $trRevision['source_label'], $trRevision['title']]))) ?></span></span>
                                        <?php if ($draftState !== null): ?>
                                            <?php if ($draftState['readable']): ?>
                                                <?php $draftRevision = ['id' => $trRevision['id'], 'label' => $trDate($trRevision['created_at']), 'question' => TranslationsModule::revisionQuestion($trType, $draftState['changes']), 'form' => 'translationForm']; require __DIR__ . '/../partials/content-draft-revision.php'; ?>
                                            <?php endif; ?>
                                        <?php elseif (!$trLocked): ?>
                                            <form method="post" action="<?= $trE($trRoute) ?>">
                                                <?= $trHidden('restore') ?>
                                                <input type="hidden" name="revision_id" value="<?= $trRevision['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-secondary" aria-label="Version vom <?= $trE($trDate($trRevision['created_at'])) ?> wiederherstellen">Wiederherstellen</button>
                                            </form>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!$trLocked && ($draftState === null || $draftState['can_publish'])): ?>
                    <div class="col-xl-4">
                        <form method="post" action="<?= $trE($trRoute) ?>" data-confirm-message="<?= $trE('Die Fassung „' . $trLabel . '“ dieses Inhalts löschen? Der deutsche Inhalt bleibt.' . ($draftState !== null && $draftState['exists'] ? ' ' . $draftText('translation_delete') : '')) ?>">
                            <?= $trHidden('delete') ?>
                            <?php if ($draftState !== null && $draftState['exists']): ?><input type="hidden" name="draft_version" value="<?= $trE($draftState['version']) ?>"><?php endif; ?>
                            <button type="submit" class="btn btn-outline-danger w-100"><i class="ti ti-trash me-1" aria-hidden="true"></i>Sprachfassung löschen</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
