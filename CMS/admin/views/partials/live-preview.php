<?php
/**
 * Live-Vorschau neben dem Editor (4.4.0, V44-03) für Beiträge und Seiten. Steht vor dem Editorformular im gemeinsamen Rahmen
 * `[data-live-preview-layout]`; Verhalten: assets/js/post-editor/live-preview.js. Ohne JavaScript bleiben Bereich und Schalter verborgen,
 * die gespeicherte Vorschau ist davon unabhängig.
 *
 * Erwartet: $livePreviewType ('post'|'page'), $livePreviewLocale ('de'|'en').
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$livePreviewUrl = \CMS\Services\ContentLocalizationService::getInstance()->buildLocalizedPath(
    \CMS\Services\Content\LivePreviewService::ROUTE,
    $livePreviewLocale === 'en' ? 'en' : 'de'
);
?>
<section class="cms-live-preview" id="livePreview" aria-labelledby="livePreviewTitle" hidden
    data-live-preview
    data-content-type="<?php echo $livePreviewType === 'page' ? 'page' : 'post'; ?>"
    data-preview-url="<?php echo htmlspecialchars($livePreviewUrl, ENT_QUOTES, 'UTF-8'); ?>">
    <div class="cms-live-preview__head">
        <h2 class="cms-live-preview__title" id="livePreviewTitle">Live-Vorschau</h2>
        <label class="visually-hidden" for="livePreviewWidth">Breite der Vorschau</label>
        <select class="form-select form-select-sm cms-live-preview__width" id="livePreviewWidth" data-live-preview-width>
            <option value="fit">Breite der Spalte</option>
            <option value="1280">Desktop, verkleinert</option>
            <option value="375">Smartphone</option>
        </select>
        <?php $livePreviewViews = \CMS\Services\Access\AccessPreview::options(); ?>
        <?php if ($livePreviewViews !== []): ?>
            <label class="visually-hidden" for="livePreviewAccess"><?php echo htmlspecialchars(\CMS\Services\Access\AccessText::get('preview.label'), ENT_QUOTES, 'UTF-8'); ?></label>
            <select class="form-select form-select-sm cms-live-preview__width cms-live-preview__access" id="livePreviewAccess" data-live-preview-access>
                <?php foreach ($livePreviewViews as $livePreviewView => $livePreviewLabel): ?>
                    <option value="<?php echo $livePreviewView; ?>"><?php echo htmlspecialchars($livePreviewLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <button type="button" class="btn btn-icon btn-ghost-secondary" data-live-preview-refresh aria-label="Vorschau neu laden" title="Vorschau neu laden">
            <i class="ti ti-refresh" aria-hidden="true"></i>
        </button>
        <button type="button" class="btn btn-icon btn-ghost-secondary" data-live-preview-close aria-label="Live-Vorschau schließen" title="Live-Vorschau schließen">
            <i class="ti ti-x" aria-hidden="true"></i>
        </button>
    </div>
    <p class="cms-live-preview__error" data-live-preview-error hidden></p>
    <div class="cms-live-preview__viewport" data-live-preview-viewport></div>
    <p class="cms-live-preview__foot"><span data-live-preview-status>Noch nicht geladen</span> · Nicht gespeichert. Links, Skripte und Inhalte fremder Websites sind hier aus.</p>
</section>
