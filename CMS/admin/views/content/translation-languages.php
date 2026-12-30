<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Karte „Inhaltssprachen“ der Übersetzungsübersicht (4.4.0, V44-02).
 *
 * @var array<string, mixed> $data languages{can_manage, active, counts, fallbacks}
 * @var string $trsCsrf
 * @var callable $trsEsc
 */

use CMS\Services\Content\Translation\LocaleRegistry;

$tlData = $data['languages'];
?>
<details class="card cms-collapsible-card mt-4" id="contentLanguages">
    <summary class="card-header cms-collapsible-card__summary"><span class="card-title">Inhaltssprachen: Deutsch, Englisch<?= $tlData['active'] !== [] ? ', ' . $trsEsc(implode(', ', array_map(LocaleRegistry::label(...), $tlData['active']))) : '' ?></span><span class="cms-collapsible-card__chevron" aria-hidden="true"></span></summary>
    <form method="post" action="/admin/translations">
        <?= $trsCsrf ?>
        <input type="hidden" name="action" value="save_locales">
        <div class="card-body">
            <p class="text-secondary">Jede eingeschaltete Sprache bekommt eigene Adressen wie <code>/fr/…</code>, eine eigene Sitemap und einen eigenen Suchindex. Deutsch und Englisch sind immer eingeschaltet. Texte und Ziele der Menüs trägst Du im <a href="/admin/menu-editor">Menü-Editor</a> je Sprache ein. Schaltflächen und andere feste Texte des Themes erscheinen in weiteren Sprachen auf Englisch. Beim Abschalten bleiben die Übersetzungen gespeichert.</p>
            <fieldset class="mb-4"<?= $tlData['can_manage'] ? '' : ' disabled' ?>>
                <legend class="form-label">Weitere Sprachen</legend>
                <div class="row g-2">
                    <?php foreach (LocaleRegistry::KNOWN as $tlLocale => [$tlLabel, $tlNative]): if (in_array($tlLocale, LocaleRegistry::COLUMN_LOCALES, true)) { continue; } ?>
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-check mb-0">
                                <input type="checkbox" class="form-check-input" name="locales[]" value="<?= $trsEsc($tlLocale) ?>"<?= in_array($tlLocale, $tlData['active'], true) ? ' checked' : '' ?>>
                                <span class="form-check-label"><?= $trsEsc($tlLabel) ?> <span class="text-secondary small text-nowrap">/<?= $trsEsc($tlLocale) ?><?= ($tlData['counts'][$tlLocale] ?? 0) > 0 ? ' · ' . (int) $tlData['counts'][$tlLocale] . ' Übersetzungen' : '' ?></span></span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <fieldset<?= $tlData['can_manage'] ? '' : ' disabled' ?>>
                <legend class="form-label">Wenn eine Sprachfassung fehlt</legend>
                <div class="row g-3">
                    <?php foreach (['post' => 'Beiträge', 'page' => 'Seiten'] as $tlType => $tlTypeLabel): ?>
                        <div class="col-md-6">
                            <label class="form-label" for="tlFallback_<?= $tlType ?>"><?= $tlTypeLabel ?></label>
                            <select class="form-select" id="tlFallback_<?= $tlType ?>" name="fallback[<?= $tlType ?>]">
                                <option value="not_found"<?= $tlData['fallbacks'][$tlType] === 'not_found' ? ' selected' : '' ?>>Seite nicht gefunden (404)</option>
                                <option value="redirect"<?= $tlData['fallbacks'][$tlType] === 'redirect' ? ' selected' : '' ?>>Zur deutschen Fassung weiterleiten</option>
                            </select>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="form-hint mb-0">Gilt auch für Englisch. Einträge eigener Inhaltstypen zeigen ohne Übersetzung immer den deutschen Text und nennen Suchmaschinen die deutsche Adresse.</p>
            </fieldset>
        </div>
        <?php if ($tlData['can_manage']): ?>
            <div class="card-footer"><button type="submit" class="btn btn-primary">Sprachen speichern</button></div>
        <?php else: ?>
            <div class="card-footer text-secondary">Ändern kann das, wer Einstellungen verwalten darf.</div>
        <?php endif; ?>
    </form>
</details>
