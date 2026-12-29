<?php
/**
 * Ein eigenes Feld in der Editor-Karte (V44-09), eingebunden je Feld aus `custom-fields-card.php`.
 *
 * Kein `type="url"`, `type="email"` oder `required`: Die Prüfung des Browsers kann in der zugeklappten Karte keinen Hinweis
 * zeigen und würde das Speichern stumm verhindern. Der Server prüft und nennt das Feld.
 *
 * @var \CMS\Services\Content\CustomFields\CustomFieldDefinition $cfField
 * @var array<string, mixed> $cfValues
 * @var callable(mixed): string $cfE
 */

declare(strict_types=1);

use CMS\Services\Content\CustomFields\CustomFieldIcons;
use CMS\Services\Content\CustomFields\CustomFieldReferences;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\Content\CustomFields\CustomFieldValidator;
use CMS\Services\Forms\FormService;

if (!defined('ABSPATH')) {
    exit;
}

$cfFieldType = $cfField->type;
$cfId = 'customField_' . $cfField->key;
$cfName = CustomFieldService::FIELD_VALUES . '[' . $cfField->key . ']';
$cfValue = $cfValues[$cfField->key] ?? null;
$cfText = is_float($cfValue) ? CustomFieldValidator::decimal($cfValue) : (is_scalar($cfValue) && !is_bool($cfValue) ? (string) $cfValue : '');
$cfList = array_values(array_filter(array_map(static fn (mixed $entry): string => is_scalar($entry) ? (string) $entry : '', is_array($cfValue) ? $cfValue : [$cfText]), static fn (string $entry): bool => $entry !== ''));
$cfHintId = $cfField->helpText !== '' ? $cfId . 'Hint' : '';
$cfDescribed = $cfHintId !== '' ? ' aria-describedby="' . $cfE($cfHintId) . '"' : '';
$cfAttrs = ' id="' . $cfE($cfId) . '" name="' . $cfE($cfName) . '"' . $cfDescribed;
$cfMax = min(CustomFieldTypes::hardLimit($cfFieldType), $cfField->maxLength > 0 ? $cfField->maxLength : PHP_INT_MAX);
$cfLabel = $cfE($cfField->name) . ($cfField->required ? ' <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (Pflichtfeld)</span>' : '');
$cfPlaceholder = static fn (string $fallback = ''): string => ($text = $cfField->text('placeholder') ?: $fallback) !== '' ? ' placeholder="' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '"' : '';
$cfGroupLabel = '<div class="form-label" id="' . $cfE($cfId) . 'Label">' . $cfLabel . '</div>';
$cfPlainLabel = '<label class="form-label" for="' . $cfE($cfId) . '">' . $cfLabel . '</label>';
$cfUnavailable = static fn (string $value): string => $value . ' (nicht mehr verfügbar)';
$cfColumns = $cfField->columns();
?>
<div class="<?= $cfColumns === 12 ? 'col-12' : 'col-md-' . $cfColumns ?>" data-cf-field="<?= $cfE($cfField->key) ?>">
<?php if ($cfFieldType === CustomFieldTypes::MESSAGE): ?>
    <div class="alert alert-info mb-0"><strong class="d-block"><?= $cfE($cfField->name) ?></strong><?= nl2br($cfE($cfField->text('message')), false) ?></div>
<?php elseif ($cfFieldType === CustomFieldTypes::BOOLEAN): ?>
    <input type="hidden" name="<?= $cfE($cfName) ?>" value="0">
    <label class="form-check mb-0">
        <input type="checkbox" class="form-check-input" value="1"<?= $cfAttrs ?><?= in_array($cfValue, [true, 1, '1'], true) ? ' checked' : '' ?>>
        <span class="form-check-label"><?= $cfLabel ?></span>
    </label>
<?php elseif ($cfFieldType === CustomFieldTypes::MULTISELECT): ?>
    <div role="group" aria-labelledby="<?= $cfE($cfId) ?>Label"<?= $cfDescribed ?>>
        <?= $cfGroupLabel ?>
        <input type="hidden" name="<?= $cfE($cfName) ?>[]" value="">
        <?php foreach ($cfField->options as $cfOption => $cfOptionLabel): ?>
            <label class="form-check form-check-inline">
                <input type="checkbox" class="form-check-input" name="<?= $cfE($cfName) ?>[]" value="<?= $cfE($cfOption) ?>"<?= in_array((string) $cfOption, $cfList, true) ? ' checked' : '' ?>>
                <span class="form-check-label"><?= $cfE($cfOptionLabel) ?></span>
            </label>
        <?php endforeach; ?>
    </div>
<?php elseif ($cfFieldType === CustomFieldTypes::RADIO || $cfFieldType === CustomFieldTypes::BUTTON_GROUP || $cfFieldType === CustomFieldTypes::ICON):
    $cfOptions = $cfFieldType === CustomFieldTypes::ICON ? CustomFieldIcons::NAMES : $cfField->options;
    if ($cfText !== '' && !isset($cfOptions[$cfText])) {
        $cfOptions[$cfText] = $cfUnavailable($cfText);
    }
    $cfButtons = $cfFieldType !== CustomFieldTypes::RADIO; ?>
    <div role="radiogroup" aria-labelledby="<?= $cfE($cfId) ?>Label"<?= $cfDescribed ?>>
        <?= $cfGroupLabel ?>
        <div class="<?= $cfButtons ? 'cms-cf-buttons' . ($cfFieldType === CustomFieldTypes::ICON ? ' cms-cf-buttons--icons' : '') : '' ?>">
            <?php foreach ($cfField->required ? $cfOptions : ['' => $cfButtons ? '–' : 'keine Angabe'] + $cfOptions as $cfOption => $cfOptionLabel):
                $cfOption = (string) $cfOption;
                $cfChecked = $cfOption === $cfText ? ' checked' : '';
                if ($cfButtons): ?>
                    <label class="cms-cf-button"<?= $cfFieldType === CustomFieldTypes::ICON ? ' title="' . $cfE($cfOption === '' ? 'Kein Symbol' : $cfOptionLabel) . '"' : '' ?>>
                        <input type="radio" name="<?= $cfE($cfName) ?>" value="<?= $cfE($cfOption) ?>"<?= $cfChecked ?>>
                        <span><?php if ($cfFieldType === CustomFieldTypes::ICON): ?><?= CustomFieldIcons::svg($cfOption, '', 20) ?: '<span aria-hidden="true">–</span>' ?><span class="visually-hidden"><?= $cfE($cfOption === '' ? 'Kein Symbol' : $cfOptionLabel) ?></span><?php else: ?><?= $cfOption === '' ? '<span aria-hidden="true">–</span><span class="visually-hidden">keine Angabe</span>' : $cfE($cfOptionLabel) ?><?php endif; ?></span>
                    </label>
                <?php else: ?>
                    <label class="form-check mb-1">
                        <input type="radio" class="form-check-input" name="<?= $cfE($cfName) ?>" value="<?= $cfE($cfOption) ?>"<?= $cfChecked ?>>
                        <span class="form-check-label"><?= $cfE($cfOptionLabel) ?></span>
                    </label>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
<?php elseif ($cfFieldType === CustomFieldTypes::SELECT || $cfFieldType === CustomFieldTypes::FORM):
    $cfOptions = $cfFieldType === CustomFieldTypes::FORM ? FormService::getInstance()->choices() : $cfField->options;
    if ($cfText !== '' && !isset($cfOptions[$cfText])) {
        $cfOptions[$cfText] = $cfUnavailable($cfText);
    } ?>
    <?= $cfPlainLabel ?>
    <select class="form-select"<?= $cfAttrs ?>>
        <option value="">– keine Angabe –</option>
        <?php foreach ($cfOptions as $cfOption => $cfOptionLabel): ?>
            <option value="<?= $cfE($cfOption) ?>"<?= (string) $cfOption === $cfText ? ' selected' : '' ?>><?= $cfE($cfOptionLabel) ?></option>
        <?php endforeach; ?>
    </select>
<?php elseif ($cfFieldType === CustomFieldTypes::TEXTAREA || $cfFieldType === CustomFieldTypes::RICHTEXT): ?>
    <?= $cfPlainLabel ?>
    <textarea class="form-control" rows="<?= $cfFieldType === CustomFieldTypes::RICHTEXT ? 6 : 4 ?>"<?= $cfFieldType === CustomFieldTypes::TEXTAREA ? ' maxlength="' . $cfMax . '"' . $cfPlaceholder() : '' ?><?= $cfAttrs ?>><?= $cfE($cfText) ?></textarea>
    <?php if ($cfFieldType === CustomFieldTypes::RICHTEXT): ?><div class="form-hint">HTML ist erlaubt und wird beim Speichern bereinigt.</div><?php endif; ?>
<?php elseif ($cfFieldType === CustomFieldTypes::GALLERY): ?>
    <?= $cfPlainLabel ?>
    <textarea class="form-control font-monospace" rows="3" placeholder="/uploads/…" data-cf-gallery<?= $cfAttrs ?>><?= $cfE(implode("\n", $cfList)) ?></textarea>
    <div class="form-hint">Eine Bildadresse je Zeile, in der Reihenfolge der Anzeige.</div>
    <button type="button" class="btn btn-sm mt-2" data-cf-media="image" data-cf-target="<?= $cfE($cfId) ?>" hidden>Bilder hinzufügen</button>
    <div class="cms-cf-thumbs" data-cf-thumbs="<?= $cfE($cfId) ?>"></div>
<?php elseif (CustomFieldTypes::isReference($cfFieldType)):
    $cfReferences = CustomFieldReferences::getInstance();
    $cfMultiple = $cfField->multiple() && CustomFieldTypes::isList($cfFieldType);
    $cfInputName = $cfName . (CustomFieldTypes::isList($cfFieldType) ? '[]' : ''); ?>
    <div data-cf-references data-cf-key="<?= $cfE($cfField->key) ?>" data-cf-name="<?= $cfE($cfInputName) ?>" data-cf-max="<?= $cfMultiple ? CustomFieldTypes::MAX_ITEMS : 1 ?>">
        <label class="form-label" for="<?= $cfE($cfId) ?>"><?= $cfLabel ?></label>
        <input type="hidden" name="<?= $cfE($cfInputName) ?>" value="">
        <ul class="cms-cf-references" data-cf-chosen>
            <?php foreach ($cfList as $cfReference): ?>
                <li data-cf-item>
                    <input type="hidden" name="<?= $cfE($cfInputName) ?>" value="<?= $cfE($cfReference) ?>">
                    <span class="cms-cf-references__label"><?= $cfE($cfReferences->label($cfReference)) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <input type="search" class="form-control" id="<?= $cfE($cfId) ?>" placeholder="Suchen …" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="<?= $cfE($cfId) ?>Results"<?= $cfDescribed ?> data-cf-search>
        <ul class="cms-cf-results" id="<?= $cfE($cfId) ?>Results" role="listbox" aria-label="Treffer" data-cf-results hidden></ul>
        <div class="form-hint" role="status" data-cf-status></div>
    </div>
<?php else:
    $cfDecimal = static fn (?float $number): string => $number !== null ? CustomFieldValidator::decimal($number) : '';
    [$cfInputType, $cfInputAttrs] = match ($cfFieldType) {
        CustomFieldTypes::NUMBER => ['text', ' inputmode="decimal"' . $cfPlaceholder()],
        CustomFieldTypes::RANGE => ['text', ' inputmode="decimal" size="6"'],
        CustomFieldTypes::DATE => ['date', ''],
        CustomFieldTypes::TIME => ['time', ''],
        CustomFieldTypes::DATETIME => ['datetime-local', ''],
        CustomFieldTypes::URL => ['text', ' inputmode="url" maxlength="' . $cfMax . '"' . $cfPlaceholder('https://')],
        CustomFieldTypes::EMBED => ['text', ' inputmode="url" maxlength="' . $cfMax . '" placeholder="https://www.youtube.com/watch?v=…"'],
        CustomFieldTypes::EMAIL => ['text', ' inputmode="email" maxlength="' . $cfMax . '"' . $cfPlaceholder()],
        CustomFieldTypes::PHONE => ['text', ' inputmode="tel" maxlength="' . $cfMax . '"' . $cfPlaceholder('+49 …')],
        CustomFieldTypes::COLOR => ['text', ' maxlength="7" size="8" placeholder="#rrggbb"'],
        CustomFieldTypes::IMAGE, CustomFieldTypes::FILE => ['text', ' maxlength="' . $cfMax . '" placeholder="/uploads/…"'],
        default => ['text', ' maxlength="' . $cfMax . '"' . $cfPlaceholder()],
    };
    $cfAffix = $cfField->text('prefix') !== '' || $cfField->text('suffix') !== '';
    $cfHelper = in_array($cfFieldType, [CustomFieldTypes::RANGE, CustomFieldTypes::COLOR, CustomFieldTypes::IMAGE, CustomFieldTypes::FILE], true); ?>
    <?= $cfPlainLabel ?>
    <?php if ($cfAffix || $cfHelper): ?><div class="input-group flex-nowrap"><?php endif; ?>
        <?php if ($cfFieldType === CustomFieldTypes::RANGE): ?>
            <span class="input-group-text flex-fill" data-cf-helper hidden><input type="range" class="form-range" aria-label="<?= $cfE($cfField->name) ?>: Schieberegler" min="<?= $cfDecimal($cfField->min) ?>" max="<?= $cfDecimal($cfField->max) ?>" step="<?= $cfDecimal($cfField->settings['step'] ?? null) ?: '1' ?>" value="<?= $cfE($cfText) ?>" data-cf-range="<?= $cfE($cfId) ?>"></span>
        <?php elseif ($cfFieldType === CustomFieldTypes::COLOR): ?>
            <span class="input-group-text" data-cf-helper hidden><input type="color" class="cms-cf-color" aria-label="<?= $cfE($cfField->name) ?>: Farbwähler" value="<?= preg_match('/^#[0-9a-f]{6}$/i', $cfText) === 1 ? $cfE($cfText) : '#000000' ?>" data-cf-color="<?= $cfE($cfId) ?>"></span>
        <?php endif; ?>
        <?php if ($cfField->text('prefix') !== ''): ?><span class="input-group-text"><?= $cfE($cfField->text('prefix')) ?></span><?php endif; ?>
        <input type="<?= $cfInputType ?>" class="form-control"<?= $cfInputAttrs ?><?= $cfAttrs ?> value="<?= $cfE($cfText) ?>">
        <?php if ($cfField->text('suffix') !== ''): ?><span class="input-group-text"><?= $cfE($cfField->text('suffix')) ?></span><?php endif; ?>
        <?php if ($cfFieldType === CustomFieldTypes::IMAGE || $cfFieldType === CustomFieldTypes::FILE): ?>
            <button type="button" class="btn" data-cf-media="<?= $cfFieldType === CustomFieldTypes::IMAGE ? 'image' : 'file' ?>" data-cf-target="<?= $cfE($cfId) ?>" hidden>Auswählen</button>
        <?php endif; ?>
    <?php if ($cfAffix || $cfHelper): ?></div><?php endif; ?>
    <?php if ($cfFieldType === CustomFieldTypes::IMAGE): ?><div class="cms-cf-thumbs" data-cf-thumbs="<?= $cfE($cfId) ?>"></div><?php endif; ?>
<?php endif; ?>
<?php if ($cfHintId !== ''): ?><div class="form-hint" id="<?= $cfE($cfHintId) ?>"><?= $cfE($cfField->helpText) ?></div><?php endif; ?>
</div>
