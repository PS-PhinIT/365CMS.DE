<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eigene Felder – Feld anlegen/bearbeiten. Typ und Schlüssel stehen nach dem Anlegen fest. Alle typabhängigen Angaben sind
 * ohne JavaScript sichtbar und benannt; nicht passende Angaben ignoriert das Speichern.
 *
 * @var array<string, mixed> $cfData
 * @var array<string, mixed> $cfGroup
 * @var array<string, mixed> $cfValues
 * @var callable $cfE
 * @var string $csrfToken
 */

use CMS\Services\Content\CustomFields\CustomFieldTypes;

$cfFieldId = (int) ($cfValues['id'] ?? 0);
$cfType = is_string($cfValues['type'] ?? null) ? $cfValues['type'] : 'text';
$cfShow = static fn (bool $applies): bool => $cfFieldId === 0 || $applies;
$cfUsage = (int) ($cfData['usage'] ?? 0);
$cfFlags = [
    'required' => ['Pflichtfeld', 'Gilt beim Einreichen und Veröffentlichen, nicht im Entwurf und nicht für Ja/Nein-Felder.'],
    'is_public' => ['Öffentlich', 'Darf auf der Website erscheinen. Ohne Haken bleibt der Wert intern.'],
    'is_searchable' => ['In der Suche', 'Nur öffentliche Felder werden durchsucht. Ja/Nein und Bild zählen nicht.'],
    'is_exportable' => ['Im Export', 'Der Wert kommt in Exportpakete der Beiträge und Seiten.'],
    'is_active' => ['Aktiv', 'Inaktive Felder fehlen im Editor und auf der Website; ihre Werte bleiben gespeichert.'],
];
?>
<div class="row g-4">
    <div class="col-lg-8">
        <form method="post" action="<?= $cfE(CustomFieldsModule::ROUTE) ?>" class="card">
            <input type="hidden" name="csrf_token" value="<?= $cfE($csrfToken) ?>">
            <input type="hidden" name="action" value="save_field">
            <input type="hidden" name="id" value="<?= $cfFieldId ?>">
            <input type="hidden" name="group_id" value="<?= (int) $cfGroup['id'] ?>">
            <div class="card-header"><h3 class="card-title">Feld in „<?= $cfE($cfGroup['name'] ?? '') ?>“</h3></div>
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
                        <select class="form-select" id="cfFieldType" name="type"<?= $cfFieldId > 0 ? ' disabled' : '' ?> aria-describedby="cfFieldTypeHint">
                            <?php foreach (CustomFieldTypes::LABELS as $cfTypeKey => $cfTypeLabel): ?>
                                <option value="<?= $cfE($cfTypeKey) ?>"<?= $cfType === $cfTypeKey ? ' selected' : '' ?>><?= $cfE($cfTypeLabel) ?></option>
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
                    <?php if ($cfShow(CustomFieldTypes::hasOptions($cfType))): ?>
                        <div class="col-12">
                            <label class="form-label" for="cfFieldOptions">Auswahlmöglichkeiten</label>
                            <textarea class="form-control" id="cfFieldOptions" name="options" rows="5" aria-describedby="cfFieldOptionsHint"><?= $cfE($cfValues['options'] ?? '') ?></textarea>
                            <div class="form-hint" id="cfFieldOptionsHint">Für Auswahlfelder: eine je Zeile, wahlweise als <code>wert|Bezeichnung</code>. Einen Wert nachträglich zu entfernen blendet ihn an vorhandenen Inhalten aus.</div>
                        </div>
                    <?php endif; ?>
                    <?php if ($cfShow(CustomFieldTypes::hasLength($cfType))): ?>
                        <div class="col-md-4">
                            <label class="form-label" for="cfFieldMaxLength">Höchstlänge (Zeichen)</label>
                            <input type="number" class="form-control" id="cfFieldMaxLength" name="max_length" min="0" value="<?= $cfE($cfValues['max_length'] ?? '') ?>" aria-describedby="cfFieldMaxLengthHint">
                            <div class="form-hint" id="cfFieldMaxLengthHint">Für Textfelder.</div>
                        </div>
                    <?php endif; ?>
                    <?php if ($cfShow($cfType === CustomFieldTypes::NUMBER)): ?>
                        <?php foreach (['min' => 'Mindestwert', 'max' => 'Höchstwert'] as $cfRule => $cfRuleLabel): ?>
                            <div class="col-md-4">
                                <label class="form-label" for="cfField_<?= $cfRule ?>"><?= $cfRuleLabel ?></label>
                                <input type="text" inputmode="decimal" class="form-control" id="cfField_<?= $cfRule ?>" name="<?= $cfRule ?>" maxlength="30" value="<?= $cfE($cfValues[$cfRule] ?? '') ?>" aria-describedby="cfField_<?= $cfRule ?>Hint">
                                <div class="form-hint" id="cfField_<?= $cfRule ?>Hint">Für Zahlen.</div>
                            </div>
                        <?php endforeach; ?>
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
                <div class="card-header"><h3 class="card-title">Verwendung</h3></div>
                <div class="card-body">
                    <p><?= $cfUsage === 0 ? 'Noch kein Beitrag und keine Seite hat einen Wert für dieses Feld.' : ($cfUsage === 1 ? 'Ein Inhalt hat' : $cfUsage . ' Inhalte haben') . ' einen Wert für dieses Feld.' ?></p>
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
