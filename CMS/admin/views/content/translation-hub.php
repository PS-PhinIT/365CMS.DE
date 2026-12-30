<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Hub-Site in eine weitere Sprache übersetzen (4.4.0, V44-11).
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 */

use CMS\Services\Content\Translation\HubTranslationService;
use CMS\Services\Content\Translation\LocaleRegistry;

$tE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$tLocale = (string) $data['locale'];
$tLang = LocaleRegistry::languageTag($tLocale);
$tDir = LocaleRegistry::direction($tLocale);
$tGroup = '';
$tMissing = count(array_filter(array_keys($data['texts']), static fn (string $key): bool => trim((string) ($data['values'][$key] ?? '')) === ''));
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <div class="page-pretitle"><a href="<?= $tE(TranslationsModule::ROUTE) ?>">Übersetzungen</a> · Hub-Site · <?= $tE(LocaleRegistry::label($tLocale)) ?></div>
                <h2 class="page-title mb-0"><?= $tE($data['name']) ?></h2>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-outline-secondary" href="/admin/hub-sites?action=edit&amp;id=<?= (int) $data['id'] ?>">Deutsche Fassung bearbeiten</a>
                <?php foreach (array_diff($data['locales'], [$tLocale]) as $tOther): ?>
                    <a class="btn btn-outline-secondary" href="<?= $tE(TranslationsModule::hubUrl((int) $data['id'], $tOther)) ?>"><?= $tE(LocaleRegistry::label($tOther)) ?></a>
                <?php endforeach; ?>
                <?php if ($data['public_url'] !== ''): ?><a class="btn btn-outline-secondary" href="<?= $tE($data['public_url']) ?>" target="_blank" rel="noopener">Ansehen</a><?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <p class="text-secondary"><?= $tMissing === 0 ? 'Alle Texte sind übersetzt.' : $tMissing . ' von ' . count($data['texts']) . ' Texten sind noch nicht übersetzt und erscheinen auf Deutsch.' ?> Nach einer Änderung am deutschen Text muss er neu übersetzt werden.</p>
        <?php if ($data['texts'] === []): ?>
            <div class="card"><div class="card-body text-secondary">Diese Hub-Site hat noch keine eigenen Texte.</div></div>
        <?php else: ?>
            <form method="post" action="<?= $tE(TranslationsModule::ROUTE) ?>" class="card">
                <?php foreach (['csrf_token' => $csrfToken, 'action' => 'save_hub', 'id' => $data['id'], 'locale' => $tLocale] as $tName => $tValue): ?>
                    <input type="hidden" name="<?= $tName ?>" value="<?= $tE($tValue) ?>">
                <?php endforeach; ?>
                <?= \CMS\Services\Content\EditVersionGuard::fields($data['edit_version'], $data['edit_form'], TranslationsModule::hubUrl((int) $data['id'], $tLocale)) ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($data['texts'] as $tKey => $tText): ?>
                        <?php if ($tText['group'] !== $tGroup): $tGroup = $tText['group']; ?>
                            <div class="list-group-item bg-body-secondary"><h3 class="card-title mb-0"><?= $tE($tGroup) ?></h3></div>
                        <?php endif; ?>
                        <div class="list-group-item">
                            <div class="row g-3">
                                <div class="col-md-6 text-break">
                                    <div class="form-label"><?= $tE($tText['label']) ?> (Deutsch)</div>
                                    <?= HubTranslationService::sourceHtml($tText['text'], $tText['rich']) ?>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="hubText<?= $tE($tKey) ?>"><?= $tE($tText['label']) ?></label>
                                    <?php if ($tText['rich']): ?>
                                        <textarea class="form-control" id="hubText<?= $tE($tKey) ?>" name="texts[<?= $tE($tKey) ?>]" rows="4" maxlength="8000" lang="<?= $tE($tLang) ?>" dir="<?= $tDir ?>"><?= $tE($data['values'][$tKey] ?? '') ?></textarea>
                                        <div class="form-hint">Einfacher Text oder HTML</div>
                                    <?php else: ?>
                                        <input class="form-control" id="hubText<?= $tE($tKey) ?>" name="texts[<?= $tE($tKey) ?>]" maxlength="200" lang="<?= $tE($tLang) ?>" dir="<?= $tDir ?>" value="<?= $tE($data['values'][$tKey] ?? '') ?>">
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="card-footer d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary">Speichern</button>
                    <?php if (($tService = TranslationsModule::serviceLabel()) !== ''): ?><button type="submit" name="action" value="suggest_hub" class="btn btn-outline-primary">Leere Felder mit <?= $tE($tService) ?> füllen</button><?php endif; ?>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
