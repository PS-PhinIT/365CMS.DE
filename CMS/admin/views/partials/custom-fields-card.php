<?php
/**
 * Editor-Karte „Eigene Felder“ (4.4.0, V44-01, V44-09) für Beiträge, Seiten und Einträge eigener Typen. Ohne aktive Felder für
 * den Inhaltstyp entfällt sie, und das Speichern lässt vorhandene Werte unberührt.
 *
 * Erwartet $customFieldsCard = ['type' => 'post'|'page'|Schlüssel des Inhaltstyps, 'row' => array mit `custom_fields_json`,
 * optional `custom_fields_form` (Rohwerte nach einem abgelehnten Speichervorgang)].
 *
 * Bedienelemente je Typ: `custom-fields-control.php`. `js/admin-custom-fields.js` ergänzt Auswahlfenster, Suche, Reiter und die
 * bedingte Anzeige; ohne Skript sind alle Felder sichtbar und als Text bedienbar. Was gilt, entscheidet der Server.
 */

declare(strict_types=1);

use CMS\Auth;
use CMS\Security;
use CMS\Services\Content\CustomFields\CustomFieldDefinition;
use CMS\Services\Content\CustomFields\CustomFieldLocation;
use CMS\Services\Content\CustomFields\CustomFieldReferences;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\Content\CustomFields\CustomFieldValidator;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;

if (!defined('ABSPATH')) {
    exit;
}

$cfService = CustomFieldService::getInstance();
$cfType = (string) $customFieldsCard['type'];
$cfGroups = $cfService->editorGroups($cfType, (string) (Auth::getCurrentUser()->role ?? '') ?: null);
$cfRow = (array) $customFieldsCard['row'];
$cfJson = is_string($cfRow[CustomFieldService::COLUMN] ?? null) ? $cfRow[CustomFieldService::COLUMN] : null;
$cfUnknown = $cfService->unknownKeys($cfJson, $cfType);
if ($cfGroups === [] && $cfUnknown === []) {
    return;
}
$cfReadable = CustomFieldValueBag::fromJson($cfJson)->readable();
$cfSubmitted = is_array($cfRow['custom_fields_form'] ?? null) ? $cfRow['custom_fields_form'] : null;
$cfValues = $cfService->formValues($cfJson, $cfSubmitted ?? ((int) ($cfRow['id'] ?? 0) === 0 && $cfJson === null ? $cfService->defaults($cfType) : null));
$cfE = static fn (mixed $value): string => htmlspecialchars(is_float($value) ? CustomFieldValidator::decimal($value) : (is_scalar($value) ? (string) $value : ''), ENT_QUOTES, 'UTF-8');

$cfContext = CustomFieldLocation::context($cfType, $cfRow);
$cfRendered = [];
$cfConditions = [];
$cfLocations = [];
foreach ($cfGroups as $cfGroup) {
    $cfLocations[$cfGroup['id']] = [
        'categories' => $cfGroup['locations']['categories'] === [] ? null : array_map(CustomFieldReferences::getInstance()->id(...), $cfGroup['locations']['categories']),
        'templates' => $cfGroup['locations']['templates'] ?: null,
    ];
    foreach ($cfGroup['fields'] as $cfField) {
        $cfRendered[$cfField->key] = true;
        if ($cfField->conditions() !== null) {
            $cfConditions[$cfField->key] = $cfField->conditions();
        }
    }
}
// Felder, auf die sich Bedingungen beziehen, die in diesem Editor aber fehlen (andere Rolle): mit ihrem gespeicherten Wert.
$cfFixed = [];
foreach ($cfConditions as $cfSet) {
    foreach ($cfSet['rules'] as $cfRule) {
        if (!isset($cfRendered[$cfRule['field']])) {
            $cfFixed[$cfRule['field']] = CustomFieldValueBag::fromJson($cfJson)->get($cfRule['field']);
        }
    }
}
$cfLibrary = \CMS\Services\Media\TemporaryUploads::opensLibrary();
$cfConfig = [
    'conditions' => (object) $cfConditions,
    'fixed' => (object) $cfFixed,
    'locations' => (object) $cfLocations,
    'categories' => $cfContext['categories'] ?? [],
    'template' => $cfContext['template'] ?? 'default',
    'referencesUrl' => '/api/v1/admin/field-references',
    'referencesToken' => Security::instance()->generateToken(CustomFieldReferences::TOKEN_ACTION),
    'mediaUrl' => $cfLibrary ? '/api/media' : '',
    'mediaToken' => $cfLibrary ? Security::instance()->generateToken('editorjs_media') : '',
];
?>
<details class="card cms-edit-card cms-collapsible-card cms-custom-fields-card" id="customFieldsCard">
    <summary class="card-header cms-collapsible-card__summary">
        <h2 class="card-title mb-0">Eigene Felder</h2>
        <span class="cms-collapsible-card__chevron" aria-hidden="true"></span>
    </summary>
    <div class="card-body">
        <?php if (!$cfReadable): ?>
            <div class="alert alert-warning mb-0" role="status">Die gespeicherten Werte haben ein Format, das diese CMS-Version nicht lesen kann. Sie bleiben beim Speichern unverändert.</div>
        <?php else: ?>
            <?php if ($cfGroups !== []): ?>
                <input type="hidden" name="<?= CustomFieldService::FIELD_PRESENT ?>" value="1">
                <?php if ($cfContext['template'] !== null && $cfContext['template'] !== ''): ?>
                    <input type="hidden" name="<?= CustomFieldService::FIELD_TEMPLATE ?>" value="<?= $cfE($cfContext['template']) ?>">
                <?php endif; ?>
                <p class="form-hint mt-0">Die Werte gelten für alle Sprachfassungen. Pflichtfelder prüft das CMS beim Einreichen und Veröffentlichen, nicht im Entwurf.</p>
                <p class="form-hint" data-cf-none hidden>Für die gewählte Kategorie und Vorlage gibt es keine eigenen Felder.</p>
            <?php endif; ?>
            <?php foreach ($cfGroups as $cfGroup):
                // Reiter und Akkordeon beginnen einen Abschnitt, der bis zum nächsten reicht.
                $cfSections = [[null, []]];
                foreach ($cfGroup['fields'] as $cfField) {
                    if (CustomFieldTypes::isSection($cfField->type)) {
                        $cfSections[] = [$cfField, []];
                    } else {
                        $cfSections[array_key_last($cfSections)][1][] = $cfField;
                    }
                } ?>
                <fieldset class="mb-3" data-cf-group="<?= (int) $cfGroup['id'] ?>">
                    <legend class="h4 mb-2"><?= $cfE($cfGroup['name']) ?></legend>
                    <?php foreach ($cfSections as [$cfSection, $cfSectionFields]):
                        if ($cfSectionFields === []) {
                            continue;
                        }
                        /** @var ?CustomFieldDefinition $cfSection */
                        if ($cfSection?->type === CustomFieldTypes::ACCORDION): ?>
                            <details class="cms-cf-accordion" data-cf-section>
                                <summary><?= $cfE($cfSection->name) ?></summary>
                        <?php elseif ($cfSection !== null): ?>
                            <section class="cms-cf-tab" data-cf-section data-cf-tab="<?= $cfE($cfSection->name) ?>">
                                <h3 class="h4 cms-cf-tab__title"><?= $cfE($cfSection->name) ?></h3>
                        <?php endif; ?>
                        <?php if ($cfSection !== null && $cfSection->helpText !== ''): ?><p class="form-hint mt-0"><?= $cfE($cfSection->helpText) ?></p><?php endif; ?>
                        <div class="row g-3<?= $cfSection === null ? ' mb-3' : '' ?>">
                            <?php foreach ($cfSectionFields as $cfField) {
                                require __DIR__ . '/custom-fields-control.php';
                            } ?>
                        </div>
                        <?= $cfSection === null ? '' : ($cfSection->type === CustomFieldTypes::ACCORDION ? '</details>' : '</section>') ?>
                    <?php endforeach; ?>
                </fieldset>
            <?php endforeach; ?>
            <?php if ($cfUnknown !== []): ?>
                <p class="text-secondary small mb-0">Gespeicherte Werte ohne Felddefinition für diesen Inhaltstyp (bleiben erhalten, werden nicht ausgegeben): <?= $cfE(implode(', ', $cfUnknown)) ?></p>
            <?php endif; ?>
            <script type="application/json" id="customFieldsConfig"><?= json_encode($cfConfig, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
        <?php endif; ?>
    </div>
</details>
<script src="<?= $cfE(cms_asset_url('js/field-conditions.js')) ?>" defer></script>
<script src="<?= $cfE(cms_asset_url('js/admin-custom-fields.js')) ?>" defer></script>
