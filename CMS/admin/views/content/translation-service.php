<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Karte „Übersetzungsdienst“ der Übersetzungsübersicht (4.4.0, V44-11.4/.5): Stapel und Einstellungen.
 *
 * @var array<string, mixed> $data service, types
 * @var callable $trsEsc
 * @var callable $trsT
 * @var string $trsCsrf
 */

use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Translation\MachineTranslationService;

$tvData = $data['service'];
$tvNumber = static fn (int $value): string => number_format($value, 0, ',', '.');
?>
<details class="card cms-collapsible-card mt-4" id="translationService"<?= $tvData['ready'] ? ' open' : '' ?>>
    <summary class="card-header cms-collapsible-card__summary"><span class="card-title">Übersetzungsdienst: <?= $tvData['ready'] ? $trsEsc($tvData['label']) : 'aus' ?></span><span class="cms-collapsible-card__chevron" aria-hidden="true"></span></summary>
    <?php if ($tvData['ready']): ?>
        <div class="card-body border-bottom">
            <p class="mb-3">Diesen Monat <?= $tvNumber($tvData['used']) ?> von <?= $tvNumber($tvData['limit']) ?> Zeichen an <?= $trsEsc($tvData['label']) ?> gesendet.</p>
            <?php if ($data['types'] !== [] && ($tvData['locales'] !== [] || array_filter($data['types'], TranslationRepository::isTableOnly(...)) !== [])): ?>
                <form method="post" action="/admin/translations" class="d-flex flex-wrap gap-2 align-items-end">
                    <?= $trsCsrf ?>
                    <div>
                        <label class="form-label mb-1" for="tvType">Inhalt</label>
                        <select class="form-select" id="tvType" name="type">
                            <?php foreach ($data['types'] as $tvType): ?><option value="<?= $trsEsc($tvType) ?>"><?= $trsT('content_changes.type.' . $tvType) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label mb-1" for="tvLocale">Sprache</label>
                        <select class="form-select" id="tvLocale" name="locale">
                            <?php if (array_filter($data['types'], TranslationRepository::isTableOnly(...)) !== []): ?><option value="en">Englisch (nur Downloads und Wissensdatenbank)</option><?php endif; ?>
                            <?php foreach ($tvData['locales'] as $tvLocale): ?><option value="<?= $trsEsc($tvLocale) ?>"><?= $trsEsc(LocaleRegistry::label($tvLocale)) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" name="action" value="translate_batch" class="btn btn-primary">Bis zu <?= TranslationsModule::BATCH_ITEMS ?> fehlende übersetzen</button>
                </form>
                <p class="form-hint mb-0">Jede Übersetzung wird als Entwurf gespeichert. Vorhandene Fassungen bleiben unverändert. Die englische Fassung von Beiträgen, Seiten und Einträgen übersetzt Du im Editor des Inhalts.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($tvData['can_manage']): ?>
        <form method="post" action="/admin/translations" autocomplete="off">
            <?= $trsCsrf ?>
            <input type="hidden" name="action" value="save_service">
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="tvProvider">Dienst</label>
                        <select class="form-select" id="tvProvider" name="provider">
                            <option value="">Keiner</option>
                            <?php foreach ($tvData['providers'] as $tvSlug => $tvLabel): ?><option value="<?= $trsEsc($tvSlug) ?>"<?= $tvData['provider'] === $tvSlug ? ' selected' : '' ?>><?= $trsEsc($tvLabel) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="tvLimit">Zeichen je Monat, höchstens</label>
                        <input class="form-control" type="number" id="tvLimit" name="limit" min="1" max="<?= MachineTranslationService::MAX_LIMIT ?>" required value="<?= (int) $tvData['limit'] ?>">
                        <div class="form-hint">Ist das Limit erreicht, wird bis zum Monatsende nichts mehr gesendet.</div>
                    </div>
                    <?php foreach ($tvData['providers'] as $tvSlug => $tvLabel): ?>
                        <div class="col-md-6">
                            <label class="form-label" for="tvKey_<?= $trsEsc($tvSlug) ?>">API-Schlüssel für <?= $trsEsc($tvLabel) ?></label>
                            <input class="form-control" type="password" id="tvKey_<?= $trsEsc($tvSlug) ?>" name="keys[<?= $trsEsc($tvSlug) ?>]" maxlength="300" autocomplete="new-password" placeholder="<?= $tvData['has_key'][$tvSlug] ? 'Gespeichert, leer lassen zum Behalten' : '' ?>">
                            <?php if ($tvData['has_key'][$tvSlug]): ?>
                                <label class="form-check mt-2 mb-0"><input class="form-check-input" type="checkbox" name="clear[]" value="<?= $trsEsc($tvSlug) ?>"><span class="form-check-label">Schlüssel löschen</span></label>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <div class="col-12">
                        <label class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" name="allow_external" value="1"<?= $tvData['enabled'] ? ' checked' : '' ?>>
                            <span class="form-check-label">Texte an den gewählten Dienst senden</span>
                        </label>
                        <div class="form-hint">Gesendet werden Titel, Kurztext und Inhalt, die jemand zum Übersetzen auswählt, auch aus Entwürfen. Enthalten sie personenbezogene Daten, brauchst Du einen Vertrag zur Auftragsverarbeitung mit dem Anbieter.</div>
                    </div>
                </div>
            </div>
            <div class="card-footer"><button type="submit" class="btn btn-primary">Dienst speichern</button></div>
        </form>
    <?php else: ?>
        <div class="card-body text-secondary">Einrichten kann den Dienst, wer Einstellungen verwalten darf.</div>
    <?php endif; ?>
</details>
