<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fachglossar für Übersetzungen (4.4.2, V50-44).
 *
 * @var array<string, mixed> $data id, term, terms, total, found, page, pages, search, locales
 * @var string $csrfToken
 */

use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationGlossary;

$tgE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$tgRoute = $tgE(TranslationsModule::ROUTE);
$tgTerm = $data['term'];
$tgId = (string) $data['id'];
$tgCsrf = '<input type="hidden" name="csrf_token" value="' . $tgE($csrfToken) . '">';
$tgPage = static fn (int $page): string => $tgE(TranslationsModule::glossaryUrl(array_filter(['q' => $data['search'], 'page' => $page], static fn (mixed $value): bool => $value !== '' && $value !== 1)));
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <div class="page-pretitle"><a href="<?= $tgRoute ?>">Übersetzungen</a></div>
                <h2 class="page-title mb-0">Fachglossar</h2>
            </div>
            <?php if ($data['total'] > 0): ?><a class="btn btn-outline-secondary" href="<?= $tgE(TranslationsModule::glossaryUrl(['export' => 'csv'])) ?>">Als CSV laden</a><?php endif; ?>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <p class="text-secondary">Diese Begriffe gelten für den Übersetzungsdienst und die KI-Übersetzung. In XLIFF-Dateien stehen sie als Hinweis beim Text. Gesucht wird das ganze Wort in genau dieser Form: Für „Mandant“ und „Mandanten“ legst Du zwei Begriffe an.</p>

        <form method="post" action="<?= $tgRoute ?>" class="card mb-4" id="glossaryForm">
            <?= $tgCsrf ?>
            <input type="hidden" name="action" value="save_glossary">
            <input type="hidden" name="term" value="<?= $tgE($tgId) ?>">
            <?= \CMS\Services\Content\EditVersionGuard::fields($data['edit_version'], $data['edit_form'], TranslationsModule::glossaryUrl(['id' => $tgId])) ?>
            <div class="card-header"><h3 class="card-title"><?= $tgId !== '' ? 'Begriff bearbeiten' : 'Neuer Begriff' ?></h3></div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label required" for="tgSource">Deutscher Begriff</label>
                        <input class="form-control" id="tgSource" name="source" maxlength="<?= TranslationGlossary::MAX_SOURCE ?>" required value="<?= $tgE($tgTerm['source']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="tgNote">Hinweis für Übersetzer</label>
                        <input class="form-control" id="tgNote" name="note" maxlength="<?= TranslationGlossary::MAX_NOTE ?>" value="<?= $tgE($tgTerm['note']) ?>">
                    </div>
                    <div class="col-12 d-flex flex-wrap gap-4">
                        <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="keep" value="1"<?= $tgTerm['keep'] ? ' checked' : '' ?>><span class="form-check-label">Nicht übersetzen (Name oder Marke)</span></label>
                        <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="case" value="1"<?= $tgTerm['case'] ? ' checked' : '' ?>><span class="form-check-label">Groß- und Kleinschreibung beachten</span></label>
                    </div>
                    <?php foreach ($data['locales'] as $tgLocale): ?>
                        <div class="col-md-6 col-xl-4">
                            <label class="form-label" for="tgTarget-<?= $tgE($tgLocale) ?>"><?= $tgE(LocaleRegistry::label($tgLocale)) ?></label>
                            <input class="form-control" dir="auto" lang="<?= $tgE(LocaleRegistry::languageTag($tgLocale)) ?>" id="tgTarget-<?= $tgE($tgLocale) ?>" name="targets[<?= $tgE($tgLocale) ?>]" maxlength="<?= TranslationGlossary::MAX_TARGET ?>" value="<?= $tgE($tgTerm['targets'][$tgLocale] ?? '') ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="form-hint mb-0 mt-3">In Sprachen ohne Eintrag wird der Begriff frei übersetzt.</p>
            </div>
            <div class="card-footer d-flex gap-2">
                <button type="submit" class="btn btn-primary">Speichern</button>
                <?php if ($tgId !== ''): ?><a class="btn btn-outline-secondary" href="<?= $tgE(TranslationsModule::glossaryUrl()) ?>">Abbrechen</a><?php endif; ?>
            </div>
        </form>

        <div class="card mb-4">
            <div class="card-header d-flex flex-wrap justify-content-between gap-2">
                <h3 class="card-title"><?= (int) $data['total'] ?> von höchstens <?= TranslationGlossary::MAX_TERMS ?> Begriffen</h3>
                <form method="get" action="<?= $tgRoute ?>" class="d-flex gap-2">
                    <input type="hidden" name="action" value="glossary">
                    <input class="form-control form-control-sm" type="search" name="q" maxlength="100" value="<?= $tgE($data['search']) ?>" aria-label="Begriff suchen">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Suchen</button>
                </form>
            </div>
            <?php if ($data['terms'] === []): ?>
                <div class="card-body text-secondary"><?= $data['total'] > 0 ? 'Keine Begriffe gefunden.' : 'Noch keine Begriffe.' ?></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table">
                        <thead><tr><th>Begriff</th><th>Übersetzung</th><th class="w-1"><span class="visually-hidden">Aktionen</span></th></tr></thead>
                        <tbody>
                            <?php foreach ($data['terms'] as $tgRowId => $tgRow): ?>
                                <tr>
                                    <td>
                                        <span class="fw-bold"><?= $tgE($tgRow['source']) ?></span>
                                        <?php if ($tgRow['case']): ?><span class="badge bg-secondary-lt">Schreibweise genau</span><?php endif; ?>
                                        <?php if ($tgRow['note'] !== ''): ?><div class="small text-secondary"><?= $tgE($tgRow['note']) ?></div><?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($tgRow['keep']): ?>
                                            <span class="badge bg-blue-lt">Nicht übersetzen</span>
                                        <?php else: foreach (array_intersect_key($tgRow['targets'], array_flip($data['locales'])) as $tgLocale => $tgTarget): ?>
                                            <div><span class="text-secondary small"><?= $tgE(strtoupper((string) $tgLocale)) ?></span> <?= $tgE($tgTarget) ?></div>
                                        <?php endforeach; endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex gap-2 justify-content-end">
                                            <a class="btn btn-sm btn-outline-secondary" href="<?= $tgE(TranslationsModule::glossaryUrl(['id' => $tgRowId])) ?>#glossaryForm" aria-label="<?= $tgE('„' . $tgRow['source'] . '“ bearbeiten') ?>">Bearbeiten</a>
                                            <form method="post" action="<?= $tgRoute ?>" data-confirm-title="Begriff löschen" data-confirm-message="<?= $tgE('„' . $tgRow['source'] . '“ aus dem Glossar löschen?') ?>" data-confirm-text="Löschen">
                                                <?= $tgCsrf ?>
                                                <input type="hidden" name="action" value="delete_glossary">
                                                <input type="hidden" name="term" value="<?= $tgE($tgRowId) ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="<?= $tgE('„' . $tgRow['source'] . '“ löschen') ?>">Löschen</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($data['pages'] > 1): ?>
                    <div class="card-footer d-flex justify-content-between align-items-center">
                        <?php if ($data['page'] > 1): ?><a class="btn btn-sm" href="<?= $tgPage($data['page'] - 1) ?>">Zurück</a><?php else: ?><span></span><?php endif; ?>
                        <span class="small text-secondary">Seite <?= (int) $data['page'] ?> von <?= (int) $data['pages'] ?></span>
                        <?php if ($data['page'] < $data['pages']): ?><a class="btn btn-sm" href="<?= $tgPage($data['page'] + 1) ?>">Weiter</a><?php else: ?><span></span><?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <form method="post" action="<?= $tgRoute ?>" enctype="multipart/form-data" class="card">
            <?= $tgCsrf ?>
            <input type="hidden" name="action" value="import_glossary">
            <div class="card-header"><h3 class="card-title">Aus CSV einlesen</h3></div>
            <div class="card-body">
                <label class="form-label required" for="tgFile">CSV-Datei</label>
                <input class="form-control" type="file" id="tgFile" name="glossary_csv" accept=".csv,.txt" required>
                <p class="form-hint mb-0 mt-2">Spalten: <code>begriff</code>, <code>nicht_uebersetzen</code> (ja), <code>schreibweise_beachten</code> (ja), <code>hinweis</code> und eine je Sprache, zum Beispiel <code>en</code>. Vorhandene Begriffe werden geändert, keine gelöscht.</p>
            </div>
            <div class="card-footer"><button type="submit" class="btn btn-primary">Einlesen</button></div>
        </form>
    </div>
</div>
