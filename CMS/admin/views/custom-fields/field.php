<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eigene Felder – Feld anlegen/bearbeiten. Typ und Schlüssel stehen nach dem Anlegen fest. Alle typabhängigen Angaben sind
 * ohne JavaScript sichtbar; nicht passende Angaben ignoriert das Speichern. `js/admin-custom-fields.js` blendet beim Anlegen
 * aus, was nicht zum gewählten Typ gehört (`data-cf-types`).
 *
 * @var array<string, mixed> $cfData
 * @var array<string, mixed> $cfGroup
 * @var array<string, mixed> $cfValues
 * @var callable $cfE
 * @var string $csrfToken
 */

use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\CustomFields\CustomFieldSettings;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\FieldConditions;

$cfFieldId = (int) ($cfValues['id'] ?? 0);
$cfType = is_string($cfValues['type'] ?? null) ? $cfValues['type'] : 'text';
// Angabe zeigen, wenn sie zum Typ passt; beim Anlegen alle, mit den passenden Typen für das Skript.
$cfShow = static fn (callable $applies): bool => $cfFieldId === 0 || $applies($cfType);
$cfTypes = static fn (callable $applies): string => $cfFieldId === 0 ? ' data-cf-types="' . implode(' ', array_filter(CustomFieldTypes::all(), $applies)) . '"' : '';
$cfIsMessage = static fn (string $type): bool => $type === CustomFieldTypes::MESSAGE;
$cfIsTaxonomy = static fn (string $type): bool => $type === CustomFieldTypes::TAXONOMY;
$cfHasContentSources = static fn (string $type): bool => CustomFieldTypes::hasSources($type) && $type !== CustomFieldTypes::TAXONOMY;
$cfHasMultiple = static fn (string $type): bool => $type === CustomFieldTypes::TAXONOMY || $type === CustomFieldTypes::USER;
$cfHasWidth = static fn (string $type): bool => !CustomFieldTypes::isSection($type);
$cfSources = (array) ($cfValues['sources'] ?? []);
$cfRuleSet = FieldConditions::normalize($cfValues['conditions'] ?? null) ?? ['match' => 'all', 'rules' => []];
$cfUsage = (int) ($cfData['usage'] ?? 0);
$cfFlags = [
    'required' => ['Pflichtfeld', 'Gilt beim Einreichen und Veröffentlichen, nicht im Entwurf und nicht für Ja/Nein-Felder.'],
    'is_public' => ['Öffentlich', 'Darf auf der Website erscheinen. Ohne Haken bleibt der Wert intern.'],
    'is_searchable' => ['In der Suche', 'Nur öffentliche Felder werden durchsucht. Ja/Nein, Farbe, Symbol, Bilder, Einbettungen und Formulare zählen nicht.'],
    'is_exportable' => ['Im Export', 'Der Wert kommt in Exportpakete der Beiträge und Seiten.'],
    'is_active' => ['Aktiv', 'Inaktive Felder fehlen im Editor und auf der Website; ihre Werte bleiben gespeichert.'],
];
?>
<div class="row g-4">
    <div class="col-lg-8">
        <form method="post" action="<?= $cfE(CustomFieldsModule::ROUTE) ?>" class="card" data-cf-field-form>
            <input type="hidden" name="csrf_token" value="<?= $cfE($csrfToken) ?>">
            <input type="hidden" name="action" value="save_field">
            <input type="hidden" name="id" value="<?= $cfFieldId ?>">
            <input type="hidden" name="group_id" value="<?= (int) $cfGroup['id'] ?>">
            <div class="card-header"><h2 class="card-title">Feld in „<?= $cfE($cfGroup['name'] ?? '') ?>“</h2></div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label required" for="cfFieldName">Bezeichnung</label>
                        <input type="text" class="form-control" id="cfFieldName" name="name" maxlength="150" required value="<?= $cfE($cfValues['name'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="cfFieldKey">Schlüssel</label>
                        <input type="text" class="form-control" id="cfFieldKey" name="key" maxlength="60" pattern="[a-z][a-z0-9_]*" value="<?= $cfE($cfValues['key'] ?? '') ?>"<?= $cfFieldId > 0 ? ' disabled' : '' ?> aria-describedby="cfFieldKeyHint">
                        <div class="form-hint" id="cfFieldKeyHint"><?= $cfFieldId > 0 ? 'Steht nach dem Anlegen fest.' : 'Name im Theme, zum Beispiel produkt_version. Leer: aus der Bezeichnung. Später nicht änderbar.' ?></div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="cfFieldType">Typ</label>
                        <select class="form-select" id="cfFieldType" name="type" data-cf-type<?= $cfFieldId > 0 ? ' disabled' : '' ?> aria-describedby="cfFieldTypeHint">
                            <?php foreach (CustomFieldTypes::CATALOG as $cfTypeGroup => $cfTypeLabels): ?>
                                <optgroup label="<?= $cfE($cfTypeGroup) ?>">
                                    <?php foreach ($cfTypeLabels as $cfTypeKey => $cfTypeLabel): ?>
                                        <option value="<?= $cfE($cfTypeKey) ?>"<?= $cfType === $cfTypeKey ? ' selected' : '' ?>><?= $cfE($cfTypeLabel) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-hint" id="cfFieldTypeHint"><?= $cfFieldId > 0 ? 'Steht nach dem Anlegen fest.' : 'Später nicht änderbar.' ?></div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="cfFieldSort">Reihenfolge</label>
                        <input type="number" class="form-control" id="cfFieldSort" name="sort_order" value="<?= $cfE($cfValues['sort_order'] ?? 0) ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="cfFieldHelp">Hilfetext</label>
                        <input type="text" class="form-control" id="cfFieldHelp" name="help_text" maxlength="255" value="<?= $cfE($cfValues['help_text'] ?? '') ?>" aria-describedby="cfFieldHelpHint">
                        <div class="form-hint" id="cfFieldHelpHint">Erscheint im Editor unter dem Feld.</div>
                    </div>
                    <?php if ($cfShow($cfIsMessage)): ?>
                        <div class="col-12"<?= $cfTypes($cfIsMessage) ?>>
                            <label class="form-label" for="cfFieldMessage">Text des Hinweises</label>
                            <textarea class="form-control" id="cfFieldMessage" name="message" rows="4" maxlength="2000"><?= $cfE($cfValues['message'] ?? '') ?></textarea>
                        </div>
                    <?php endif; ?>
                    <?php if ($cfShow(CustomFieldTypes::hasOptions(...))): ?>
                        <div class="col-12"<?= $cfTypes(CustomFieldTypes::hasOptions(...)) ?>>
                            <label class="form-label" for="cfFieldOptions">Auswahlmöglichkeiten</label>
                            <textarea class="form-control" id="cfFieldOptions" name="options" rows="5" aria-describedby="cfFieldOptionsHint"><?= $cfE($cfValues['options'] ?? '') ?></textarea>
                            <div class="form-hint" id="cfFieldOptionsHint">Für Auswahlfelder: eine je Zeile, wahlweise als <code>wert|Bezeichnung</code>. Einen Wert nachträglich zu entfernen blendet ihn an vorhandenen Inhalten aus.</div>
                        </div>
                    <?php endif; ?>
                    <?php if ($cfShow(CustomFieldTypes::hasLength(...))): ?>
                        <div class="col-md-4"<?= $cfTypes(CustomFieldTypes::hasLength(...)) ?>>
                            <label class="form-label" for="cfFieldMaxLength">Höchstlänge (Zeichen)</label>
                            <input type="number" class="form-control" id="cfFieldMaxLength" name="max_length" min="0" value="<?= $cfE($cfValues['max_length'] ?? '') ?>" aria-describedby="cfFieldMaxLengthHint">
                            <div class="form-hint" id="cfFieldMaxLengthHint">Für Textfelder.</div>
                        </div>
                    <?php endif; ?>
                    <?php if ($cfShow(CustomFieldTypes::isNumeric(...))): ?>
                        <?php foreach (['min' => 'Mindestwert', 'max' => 'Höchstwert', 'step' => 'Schrittweite'] as $cfRule => $cfRuleLabel): ?>
                            <div class="col-md-4"<?= $cfTypes(CustomFieldTypes::isNumeric(...)) ?>>
                                <label class="form-label" for="cfField_<?= $cfRule ?>"><?= $cfRuleLabel ?></label>
                                <input type="text" inputmode="decimal" class="form-control" id="cfField_<?= $cfRule ?>" name="<?= $cfRule ?>" maxlength="30" value="<?= $cfE($cfValues[$cfRule] ?? '') ?>" aria-describedby="cfField_<?= $cfRule ?>Hint">
                                <div class="form-hint" id="cfField_<?= $cfRule ?>Hint">Für Zahlen<?= $cfRule === 'step' ? '; leer: beliebig' : '; beim Schieberegler Pflicht' ?>.</div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <?php foreach ([
                        ['default', 'Standardwert', 2000, 'Vorbelegung bei neuen Inhalten. Ja/Nein: 1 für Ja. Auswahl: der Wert.', CustomFieldTypes::hasDefault(...)],
                        ['placeholder', 'Platzhalter', 150, 'Beispiel im leeren Feld.', CustomFieldTypes::hasPlaceholder(...)],
                        ['prefix', 'Vorsatz', 50, 'Steht vor dem Wert, auch auf der Website.', CustomFieldTypes::hasAffix(...)],
                        ['suffix', 'Nachsatz', 50, 'Steht nach dem Wert, zum Beispiel eine Einheit.', CustomFieldTypes::hasAffix(...)],
                    ] as [$cfSetting, $cfSettingLabel, $cfSettingMax, $cfSettingHint, $cfApplies]):
                        if (!$cfShow($cfApplies)) {
                            continue;
                        } ?>
                        <div class="col-md-6"<?= $cfTypes($cfApplies) ?>>
                            <label class="form-label" for="cfField_<?= $cfSetting ?>"><?= $cfSettingLabel ?></label>
                            <?php if ($cfSetting === 'default' && $cfType === CustomFieldTypes::TEXTAREA): ?>
                                <textarea class="form-control" id="cfField_<?= $cfSetting ?>" name="<?= $cfSetting ?>" rows="3" maxlength="<?= $cfSettingMax ?>" aria-describedby="cfField_<?= $cfSetting ?>Hint"><?= $cfE($cfValues[$cfSetting] ?? '') ?></textarea>
                            <?php else: ?>
                                <input type="text" class="form-control" id="cfField_<?= $cfSetting ?>" name="<?= $cfSetting ?>" maxlength="<?= $cfSettingMax ?>" value="<?= $cfE($cfValues[$cfSetting] ?? '') ?>" aria-describedby="cfField_<?= $cfSetting ?>Hint">
                            <?php endif; ?>
                            <div class="form-hint" id="cfField_<?= $cfSetting ?>Hint"><?= $cfE($cfSettingHint) ?></div>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach ([[$cfHasContentSources, 'Erlaubte Inhaltstypen', CustomFieldDefinitionRepository::contentTargets()], [$cfIsTaxonomy, 'Erlaubte Begriffe', CustomFieldSettings::TAXONOMIES]] as [$cfApplies, $cfSourceLabel, $cfSourceChoices]):
                        if (!$cfShow($cfApplies)) {
                            continue;
                        } ?>
                        <fieldset class="col-12"<?= $cfTypes($cfApplies) ?>>
                            <legend class="form-label"><?= $cfE($cfSourceLabel) ?></legend>
                            <?php foreach ($cfSourceChoices as $cfSource => $cfSourceName): ?>
                                <label class="form-check form-check-inline">
                                    <input type="checkbox" class="form-check-input" name="sources[]" value="<?= $cfE($cfSource) ?>"<?= in_array((string) $cfSource, $cfSources, true) ? ' checked' : '' ?>>
                                    <span class="form-check-label"><?= $cfE($cfSourceName) ?></span>
                                </label>
                            <?php endforeach; ?>
                            <div class="form-hint">Ohne Auswahl sind alle erlaubt. Auf der Website erscheinen nur veröffentlichte Ziele.</div>
                        </fieldset>
                    <?php endforeach; ?>
                    <?php if ($cfShow($cfHasMultiple)): ?>
                        <div class="col-12"<?= $cfTypes($cfHasMultiple) ?>>
                            <label class="form-check mb-0">
                                <input type="checkbox" class="form-check-input" name="multiple" value="1"<?= !empty($cfValues['multiple']) ? ' checked' : '' ?>>
                                <span class="form-check-label">Mehrere Einträge erlauben</span>
                            </label>
                        </div>
                    <?php endif; ?>
                    <?php if ($cfShow($cfHasWidth)): ?>
                        <div class="col-md-6"<?= $cfTypes($cfHasWidth) ?>>
                            <label class="form-label" for="cfFieldWidth">Breite im Editor</label>
                            <select class="form-select" id="cfFieldWidth" name="width">
                                <option value="">Automatisch</option>
                                <?php foreach (array_keys(CustomFieldSettings::WIDTHS) as $cfWidth): ?>
                                    <option value="<?= $cfWidth ?>"<?= (int) ($cfValues['width'] ?? 0) === $cfWidth ? ' selected' : '' ?>><?= $cfWidth ?> %</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <details class="col-12"<?= $cfTypes($cfHasWidth) ?><?= $cfRuleSet['rules'] !== [] ? ' open' : '' ?>>
                            <summary class="form-label">Nur unter Bedingungen anzeigen</summary>
                            <div class="mb-2">
                                <label class="form-label" for="cfConditionMatch">Anzeigen, wenn</label>
                                <select class="form-select" id="cfConditionMatch" name="conditions[match]">
                                    <option value="all">alle Regeln zutreffen</option>
                                    <option value="any"<?= $cfRuleSet['match'] === 'any' ? ' selected' : '' ?>>mindestens eine Regel zutrifft</option>
                                </select>
                            </div>
                            <?php for ($cfIndex = 0; $cfIndex < min(FieldConditions::MAX_RULES, count($cfRuleSet['rules']) + 3); $cfIndex++):
                                $cfRule = $cfRuleSet['rules'][$cfIndex] ?? ['field' => '', 'op' => 'equals', 'value' => '']; ?>
                                <div class="row g-2 mb-2" role="group" aria-label="Regel <?= $cfIndex + 1 ?>">
                                    <div class="col-md-5">
                                        <select class="form-select" name="conditions[rules][<?= $cfIndex ?>][field]" aria-label="Feld">
                                            <option value="">– keine Regel –</option>
                                            <?php foreach ((array) ($cfData['condition_fields'] ?? []) + ($cfRule['field'] !== '' ? [$cfRule['field'] => $cfRule['field'] . ' (nicht vorhanden)'] : []) as $cfOther => $cfOtherLabel): ?>
                                                <option value="<?= $cfE($cfOther) ?>"<?= (string) $cfOther === $cfRule['field'] ? ' selected' : '' ?>><?= $cfE($cfOtherLabel) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <select class="form-select" name="conditions[rules][<?= $cfIndex ?>][op]" aria-label="Vergleich">
                                            <?php foreach (FieldConditions::OPERATORS as $cfOperator => $cfOperatorLabel): ?>
                                                <option value="<?= $cfOperator ?>"<?= $cfOperator === $cfRule['op'] ? ' selected' : '' ?>><?= $cfE($cfOperatorLabel) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4"><input type="text" class="form-control" name="conditions[rules][<?= $cfIndex ?>][value]" maxlength="200" value="<?= $cfE($cfRule['value']) ?>" aria-label="Wert"></div>
                                </div>
                            <?php endfor; ?>
                            <p class="form-hint mb-0">Bei Auswahlfeldern zählt der hinterlegte Wert, bei Ja/Nein steht 1 für Ja. Ein ausgeblendetes Feld ist nie Pflicht, behält seinen Wert und erscheint nicht auf der Website. Nach dem Speichern gibt es weitere leere Zeilen.</p>
                        </details>
                    <?php endif; ?>
                    <fieldset class="col-12">
                        <legend class="form-label">Eigenschaften</legend>
                        <?php foreach ($cfFlags as $cfFlag => [$cfFlagLabel, $cfFlagHint]): ?>
                            <label class="form-check">
                                <input type="checkbox" class="form-check-input" name="<?= $cfFlag ?>" value="1"<?= !empty($cfValues[$cfFlag]) ? ' checked' : '' ?>>
                                <span class="form-check-label"><?= $cfE($cfFlagLabel) ?></span>
                                <span class="form-check-description"><?= $cfE($cfFlagHint) ?></span>
                            </label>
                        <?php endforeach; ?>
                        <?php if ($cfShow($cfHasWidth)): ?>
                            <label class="form-check"<?= $cfTypes($cfHasWidth) ?>>
                                <input type="checkbox" class="form-check-input" name="teaser" value="1"<?= !empty($cfValues['teaser']) ? ' checked' : '' ?>>
                                <span class="form-check-label">Im Teaser zeigen</span>
                                <span class="form-check-description">Auch wer den Inhalt nicht lesen darf, sieht den Wert. Gilt nur für öffentliche Felder.</span>
                            </label>
                        <?php endif; ?>
                    </fieldset>
                </div>
            </div>
            <div class="card-footer d-flex gap-2">
                <button type="submit" class="btn btn-primary"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i><?= $cfFieldId > 0 ? 'Speichern' : 'Feld anlegen' ?></button>
                <a class="btn" href="<?= $cfE(CustomFieldsModule::url(['action' => 'group', 'id' => (int) $cfGroup['id']])) ?>">Abbrechen</a>
            </div>
        </form>
    </div>

    <?php if ($cfFieldId > 0): ?>
        <div class="col-lg-4">
            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title">Verwendung</h2></div>
                <div class="card-body">
                    <p><?= $cfUsage === 0 ? 'Noch kein Inhalt hat einen Wert für dieses Feld.' : ($cfUsage === 1 ? 'Ein Inhalt hat' : $cfUsage . ' Inhalte haben') . ' einen Wert für dieses Feld.' ?></p>
                    <p class="mb-1">Im Theme:</p>
                    <code class="d-block text-break">cms_custom_field_html($post, '<?= $cfE($cfValues['key']) ?>')</code>
                </div>
            </div>
            <form method="post" action="<?= $cfE(CustomFieldsModule::ROUTE) ?>"
                  data-confirm-title="Feld löschen?"
                  data-confirm-message="Das Feld „<?= $cfE($cfValues['name']) ?>“ wird gelöscht. Gespeicherte Werte (<?= $cfUsage ?>) bleiben an den Inhalten, erscheinen aber weder im Editor noch auf der Website."
                  data-confirm-text="Löschen" data-confirm-class="btn-danger">
                <input type="hidden" name="csrf_token" value="<?= $cfE($csrfToken) ?>">
                <input type="hidden" name="action" value="delete_field">
                <input type="hidden" name="id" value="<?= $cfFieldId ?>">
                <button type="submit" class="btn btn-ghost-danger"><i class="ti ti-trash me-1" aria-hidden="true"></i>Feld löschen</button>
            </form>
        </div>
    <?php endif; ?>
</div>
