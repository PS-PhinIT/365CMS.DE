<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Kategorien und Schlagwörter übersetzen (4.4.0, V44-11).
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 */

use CMS\Services\Content\Translation\LocaleRegistry;

$tE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$tLocale = (string) $data['locale'];
$tLang = LocaleRegistry::languageTag($tLocale);
$tDir = LocaleRegistry::direction($tLocale);
$tType = (string) $data['type'];
$tTitle = $tType === 'category' ? 'Kategorien' : 'Schlagwörter';
$tWithSlug = $tLocale !== 'en';
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <div class="page-pretitle"><a href="<?= $tE(TranslationsModule::ROUTE) ?>">Übersetzungen</a> · <?= $tE(LocaleRegistry::label($tLocale)) ?></div>
                <h2 class="page-title mb-0"><?= $tTitle ?></h2>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php foreach (array_diff($data['locales'], [$tLocale]) as $tOther): ?>
                    <a class="btn btn-outline-secondary" href="<?= $tE(TranslationsModule::termsUrl($tType, $tOther, $data['search'], $data['page'])) ?>"><?= $tE(LocaleRegistry::label($tOther)) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <p class="text-secondary">Ohne Namen erscheint der deutsche Begriff.<?= $tWithSlug ? ' Bleibt der Slug leer, entsteht er aus dem Namen; alte Adressen leiten weiter.' : ' Den englischen Slug trägst Du beim Begriff selbst ein.' ?></p>
        <div class="card">
            <div class="card-header">
                <form method="get" action="<?= $tE(TranslationsModule::ROUTE) ?>" class="d-flex flex-wrap gap-2 align-items-end">
                    <input type="hidden" name="action" value="terms">
                    <input type="hidden" name="type" value="<?= $tE($tType) ?>">
                    <input type="hidden" name="locale" value="<?= $tE($tLocale) ?>">
                    <div>
                        <label class="form-label mb-1 small text-secondary" for="termSearch">Deutscher Name</label>
                        <input class="form-control form-control-sm" type="search" id="termSearch" name="q" maxlength="100" value="<?= $tE($data['search']) ?>">
                    </div>
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Suchen</button>
                </form>
            </div>
            <?php if ($data['items'] === []): ?>
                <div class="card-body text-secondary">Keine Begriffe gefunden.</div>
            <?php else: ?>
                <form method="post" action="<?= $tE(TranslationsModule::ROUTE) ?>">
                    <?php foreach (['csrf_token' => $csrfToken, 'action' => 'save_terms', 'type' => $tType, 'locale' => $tLocale, 'q' => $data['search'], 'page' => $data['page']] as $tName => $tValue): ?>
                        <input type="hidden" name="<?= $tName ?>" value="<?= $tE($tValue) ?>">
                    <?php endforeach; ?>
                    <?= \CMS\Services\Content\EditVersionGuard::fields($data['edit_version'], $data['edit_form'], TranslationsModule::termsUrl($tType, $tLocale, $data['search'], $data['page'])) ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($data['items'] as $tItem): $tId = (int) $tItem['id']; $tSource = $tItem['source']; ?>
                            <div class="list-group-item">
                                <div class="row g-2">
                                    <div class="col-lg-3">
                                        <div class="fw-bold text-break"><?= $tE($tSource['name']) ?></div>
                                        <?php if (trim((string) $tSource['description']) !== ''): ?><div class="small text-secondary text-break"><?= $tE($tSource['description']) ?></div><?php endif; ?>
                                    </div>
                                    <div class="col-md-6 col-lg-<?= $tWithSlug ? 3 : 4 ?>">
                                        <label class="form-label" for="term<?= $tId ?>Name">Name</label>
                                        <input class="form-control" id="term<?= $tId ?>Name" name="terms[<?= $tId ?>][name]" maxlength="100" lang="<?= $tE($tLang) ?>" dir="<?= $tDir ?>" value="<?= $tE($tItem['values']['name']) ?>">
                                    </div>
                                    <?php if ($tWithSlug): ?>
                                        <div class="col-md-6 col-lg-3">
                                            <label class="form-label" for="term<?= $tId ?>Slug">Slug</label>
                                            <input class="form-control" id="term<?= $tId ?>Slug" name="terms[<?= $tId ?>][slug]" maxlength="100" placeholder="<?= $tE($tSource['slug']) ?>" value="<?= $tE($tItem['values']['slug']) ?>">
                                        </div>
                                    <?php endif; ?>
                                    <div class="col-lg-<?= $tWithSlug ? 3 : 5 ?>">
                                        <label class="form-label" for="term<?= $tId ?>Description">Beschreibung</label>
                                        <textarea class="form-control" id="term<?= $tId ?>Description" name="terms[<?= $tId ?>][description]" rows="1" maxlength="2000" lang="<?= $tE($tLang) ?>" dir="<?= $tDir ?>"><?= $tE($tItem['values']['description']) ?></textarea>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-primary">Speichern</button>
                            <?php if (($tService = TranslationsModule::serviceLabel()) !== ''): ?><button type="submit" name="action" value="suggest_terms" class="btn btn-outline-primary">Leere Felder mit <?= $tE($tService) ?> füllen</button><?php endif; ?>
                        </div>
                        <?php if ($data['pages'] > 1): ?>
                            <div class="d-flex align-items-center gap-2">
                                <?php if ($data['page'] > 1): ?><a class="btn btn-sm" href="<?= $tE(TranslationsModule::termsUrl($tType, $tLocale, $data['search'], $data['page'] - 1)) ?>">Zurück</a><?php endif; ?>
                                <span class="small text-secondary">Seite <?= (int) $data['page'] ?> von <?= (int) $data['pages'] ?></span>
                                <?php if ($data['page'] < $data['pages']): ?><a class="btn btn-sm" href="<?= $tE(TranslationsModule::termsUrl($tType, $tLocale, $data['search'], $data['page'] + 1)) ?>">Weiter</a><?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
