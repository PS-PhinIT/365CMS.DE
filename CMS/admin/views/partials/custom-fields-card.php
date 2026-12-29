<?php
/**
 * Editor-Karte „Eigene Felder“ (4.4.0, V44-01) für Beiträge und Seiten. Ohne aktive Felder für den Inhaltstyp entfällt sie,
 * und das Speichern lässt vorhandene Werte unberührt.
 *
 * Erwartet $customFieldsCard = ['type' => 'post'|'page', 'row' => array mit `custom_fields_json`, optional
 * `custom_fields_form` (Rohwerte nach einem abgelehnten Speichervorgang)].
 */

declare(strict_types=1);

use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\Content\CustomFields\CustomFieldValidator;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;

if (!defined('ABSPATH')) {
    exit;
}

$cfService = CustomFieldService::getInstance();
$cfGroups = $cfService->editorGroups((string) $customFieldsCard['type']);
$cfRow = (array) $customFieldsCard['row'];
$cfJson = is_string($cfRow[CustomFieldService::COLUMN] ?? null) ? $cfRow[CustomFieldService::COLUMN] : null;
$cfUnknown = $cfService->unknownKeys($cfJson, (string) $customFieldsCard['type']);
if ($cfGroups === [] && $cfUnknown === []) {
    return;
}
$cfReadable = CustomFieldValueBag::fromJson($cfJson)->readable();
$cfValues = $cfService->formValues($cfJson, is_array($cfRow['custom_fields_form'] ?? null) ? $cfRow['custom_fields_form'] : null);
$cfE = static fn (mixed $value): string => htmlspecialchars(is_float($value) ? CustomFieldValidator::decimal($value) : (is_scalar($value) ? (string) $value : ''), ENT_QUOTES, 'UTF-8');
?>
<details class="card cms-edit-card cms-collapsible-card cms-custom-fields-card" id="customFieldsCard">
    <summary class="card-header cms-collapsible-card__summary">
        <h3 class="card-title mb-0">Eigene Felder</h3>
        <span class="cms-collapsible-card__chevron" aria-hidden="true"></span>
    </summary>
    <div class="card-body">
        <?php if (!$cfReadable): ?>
            <div class="alert alert-warning mb-0" role="status">Die gespeicherten Werte haben ein Format, das diese CMS-Version nicht lesen kann. Sie bleiben beim Speichern unverändert.</div>
        <?php else: ?>
            <?php if ($cfGroups !== []): ?>
                <input type="hidden" name="<?= CustomFieldService::FIELD_PRESENT ?>" value="1">
                <p class="form-hint mt-0">Die Werte gelten für alle Sprachfassungen. Pflichtfelder prüft das CMS beim Einreichen und Veröffentlichen, nicht im Entwurf.</p>
            <?php endif; ?>
            <?php foreach ($cfGroups as $cfGroup): ?>
                <fieldset class="mb-3">
                    <legend class="h4 mb-2"><?= $cfE($cfGroup['name']) ?></legend>
                    <div class="row g-3">
                        <?php foreach ($cfGroup['fields'] as $cfField):
                            $cfId = 'customField_' . $cfField->key;
                            $cfName = CustomFieldService::FIELD_VALUES . '[' . $cfField->key . ']';
                            $cfValue = $cfValues[$cfField->key] ?? null;
                            $cfHintId = $cfField->helpText !== '' ? $cfId . 'Hint' : '';
                            $cfAttrs = ' id="' . $cfE($cfId) . '" name="' . $cfE($cfName) . '"' . ($cfHintId !== '' ? ' aria-describedby="' . $cfE($cfHintId) . '"' : '');
                            $cfMax = min(CustomFieldTypes::hardLimit($cfField->type), $cfField->maxLength > 0 ? $cfField->maxLength : PHP_INT_MAX);
                            $cfWide = in_array($cfField->type, [CustomFieldTypes::TEXTAREA, CustomFieldTypes::RICHTEXT], true);
                            $cfLabel = $cfE($cfField->name) . ($cfField->required ? ' <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (Pflichtfeld)</span>' : '');
                            ?>
                            <div class="<?= $cfWide ? 'col-12' : 'col-md-6' ?>">
                                <?php if ($cfField->type === CustomFieldTypes::BOOLEAN): ?>
                                    <input type="hidden" name="<?= $cfE($cfName) ?>" value="0">
                                    <label class="form-check mb-0">
                                        <input type="checkbox" class="form-check-input" value="1"<?= $cfAttrs ?><?= in_array($cfValue, [true, 1, '1'], true) ? ' checked' : '' ?>>
                                        <span class="form-check-label"><?= $cfLabel ?></span>
                                    </label>
                                <?php elseif ($cfField->type === CustomFieldTypes::MULTISELECT):
                                    $cfSelected = array_map(static fn (mixed $entry): string => is_scalar($entry) ? (string) $entry : '', is_array($cfValue) ? $cfValue : []); ?>
                                    <div role="group" aria-labelledby="<?= $cfE($cfId) ?>Label"<?= $cfHintId !== '' ? ' aria-describedby="' . $cfE($cfHintId) . '"' : '' ?>>
                                        <div class="form-label" id="<?= $cfE($cfId) ?>Label"><?= $cfLabel ?></div>
                                        <input type="hidden" name="<?= $cfE($cfName) ?>[]" value="">
                                        <?php foreach ($cfField->options as $cfOption => $cfOptionLabel): ?>
                                            <label class="form-check form-check-inline">
                                                <input type="checkbox" class="form-check-input" name="<?= $cfE($cfName) ?>[]" value="<?= $cfE($cfOption) ?>"<?= in_array((string) $cfOption, $cfSelected, true) ? ' checked' : '' ?>>
                                                <span class="form-check-label"><?= $cfE($cfOptionLabel) ?></span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <label class="form-label" for="<?= $cfE($cfId) ?>"><?= $cfLabel ?></label>
                                    <?php if ($cfField->type === CustomFieldTypes::SELECT):
                                        $cfCurrent = is_scalar($cfValue) ? (string) $cfValue : ''; ?>
                                        <select class="form-select"<?= $cfAttrs ?>>
                                            <option value="">– keine Angabe –</option>
                                            <?php foreach ($cfField->options as $cfOption => $cfOptionLabel): ?>
                                                <option value="<?= $cfE($cfOption) ?>"<?= (string) $cfOption === $cfCurrent ? ' selected' : '' ?>><?= $cfE($cfOptionLabel) ?></option>
                                            <?php endforeach; ?>
                                            <?php if ($cfCurrent !== '' && !isset($cfField->options[$cfCurrent])): ?>
                                                <option value="<?= $cfE($cfCurrent) ?>" selected><?= $cfE($cfCurrent) ?> (nicht mehr verfügbar)</option>
                                            <?php endif; ?>
                                        </select>
                                    <?php elseif ($cfWide): ?>
                                        <textarea class="form-control" rows="<?= $cfField->type === CustomFieldTypes::RICHTEXT ? 6 : 4 ?>"<?= $cfField->type === CustomFieldTypes::TEXTAREA ? ' maxlength="' . $cfMax . '"' : '' ?><?= $cfAttrs ?>><?= $cfE($cfValue) ?></textarea>
                                        <?php if ($cfField->type === CustomFieldTypes::RICHTEXT): ?><div class="form-hint">HTML ist erlaubt und wird beim Speichern bereinigt.</div><?php endif; ?>
                                    <?php else:
                                        $cfInput = match ($cfField->type) {
                                            CustomFieldTypes::NUMBER => ['text', ' inputmode="decimal"'],
                                            CustomFieldTypes::DATE => ['date', ''],
                                            // Kein type="url"/"email": Die Prüfung des Browsers kann in der zugeklappten Karte keinen Hinweis zeigen und
                                            // würde das Speichern stumm verhindern. Der Server prüft und nennt das Feld.
                                            CustomFieldTypes::URL => ['text', ' inputmode="url" maxlength="' . $cfMax . '" placeholder="https://"'],
                                            CustomFieldTypes::EMAIL => ['text', ' inputmode="email" maxlength="' . $cfMax . '"'],
                                            CustomFieldTypes::IMAGE => ['text', ' maxlength="' . $cfMax . '" placeholder="/uploads/…"'],
                                            default => ['text', ' maxlength="' . $cfMax . '"'],
                                        }; ?>
                                        <input type="<?= $cfInput[0] ?>" class="form-control"<?= $cfInput[1] ?><?= $cfAttrs ?> value="<?= $cfE($cfValue) ?>">
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($cfHintId !== ''): ?><div class="form-hint" id="<?= $cfE($cfHintId) ?>"><?= $cfE($cfField->helpText) ?></div><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            <?php endforeach; ?>
            <?php if ($cfUnknown !== []): ?>
                <p class="text-secondary small mb-0">Gespeicherte Werte ohne Felddefinition für diesen Inhaltstyp (bleiben erhalten, werden nicht ausgegeben): <?= $cfE(implode(', ', $cfUnknown)) ?></p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</details>
