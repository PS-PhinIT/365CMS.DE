<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eigene Felder – Feldgruppe anlegen/bearbeiten samt Liste ihrer Felder. Das Löschformular steht außerhalb des
 * Speichern-Formulars (keine verschachtelten Formulare).
 *
 * @var array<string, mixed> $cfData
 * @var array<string, mixed> $cfGroup
 * @var callable $cfE
 * @var string $csrfToken
 */

use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\CustomFields\CustomFieldLocation;
use CMS\Services\Content\CustomFields\CustomFieldTypes;

$cfGroupId = (int) ($cfGroup['id'] ?? 0);
$cfFields = (array) ($cfGroup['fields'] ?? []);
$cfTargets = (array) ($cfGroup['targets'] ?? []);
$cfLocations = CustomFieldLocation::normalize($cfGroup['locations'] ?? null);
?>
<div class="row g-4">
    <div class="<?= $cfGroupId > 0 ? 'col-lg-5' : 'col-lg-8' ?>">
        <form method="post" action="<?= $cfE(CustomFieldsModule::ROUTE) ?>" class="card">
            <input type="hidden" name="csrf_token" value="<?= $cfE($csrfToken) ?>">
            <input type="hidden" name="action" value="save_group">
            <input type="hidden" name="id" value="<?= $cfGroupId ?>">
            <div class="card-header"><h2 class="card-title">Einstellungen</h2></div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label required" for="cfGroupName">Name</label>
                    <input type="text" class="form-control" id="cfGroupName" name="name" maxlength="150" required value="<?= $cfE($cfGroup['name'] ?? '') ?>" aria-describedby="cfGroupNameHint">
                    <div class="form-hint" id="cfGroupNameHint">Überschrift im Editor.</div>
                </div>
                <fieldset class="mb-3">
                    <legend class="form-label required">Erscheint bei</legend>
                    <?php foreach (CustomFieldDefinitionRepository::targets() as $cfTarget => $cfTargetLabel): ?>
                        <label class="form-check">
                            <input type="checkbox" class="form-check-input" name="targets[]" value="<?= $cfE($cfTarget) ?>"<?= in_array($cfTarget, $cfTargets, true) ? ' checked' : '' ?>>
                            <span class="form-check-label"><?= $cfE($cfTargetLabel) ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <details class="mb-3"<?= $cfLocations !== CustomFieldLocation::EMPTY ? ' open' : '' ?>>
                    <summary class="form-label cms-cf-summary">Nur an bestimmten Orten</summary>
                    <p class="form-hint">Ohne Auswahl gilt die Gruppe überall. Mehrere Kategorien, Vorlagen oder Rollen sind Alternativen; Angaben aus mehreren Bereichen müssen gemeinsam zutreffen. Einträge eigener Inhaltstypen haben weder Kategorie noch Vorlage.</p>
                    <?php foreach (['categories' => 'Kategorien', 'templates' => 'Vorlagen des aktiven Themes', 'roles' => 'Rollen'] as $cfPlace => $cfPlaceLabel):
                        $cfChoices = (array) ($cfData['places'][$cfPlace] ?? []);
                        // Nicht mehr vorhandene Angaben bleiben sichtbar, damit sie nicht unbemerkt verloren gehen.
                        foreach ($cfLocations[$cfPlace] as $cfStored) {
                            $cfChoices[$cfStored] ??= $cfStored . ' (hier nicht vorhanden)';
                        }
                        if ($cfChoices === []) {
                            continue;
                        }
                        // Gewählte zuerst: Die Liste kann länger sein als ihr sichtbarer Bereich.
                        $cfChoices = array_replace(array_intersect_key($cfChoices, array_flip($cfLocations[$cfPlace])), $cfChoices); ?>
                        <fieldset class="mb-2 cms-cf-places">
                            <legend class="form-label"><?= $cfE($cfPlaceLabel) ?></legend>
                            <?php foreach ($cfChoices as $cfChoice => $cfChoiceLabel): ?>
                                <label class="form-check">
                                    <input type="checkbox" class="form-check-input" name="locations[<?= $cfPlace ?>][]" value="<?= $cfE($cfChoice) ?>"<?= in_array((string) $cfChoice, $cfLocations[$cfPlace], true) ? ' checked' : '' ?>>
                                    <span class="form-check-label"><?= $cfE($cfChoiceLabel) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                    <?php endforeach; ?>
                    <p class="form-hint mb-0">Kategorie und Vorlage gelten im Editor und auf der Website. Die Rolle blendet die Gruppe nur im Editor aus und ist kein Zugriffsschutz.</p>
                </details>
                <div class="mb-3">
                    <label class="form-label" for="cfGroupDisplay">Ausgabe auf der Website</label>
                    <select class="form-select" id="cfGroupDisplay" name="display" aria-describedby="cfGroupDisplayHint">
                        <?php foreach (CustomFieldDefinitionRepository::DISPLAYS as $cfDisplay => $cfDisplayLabel): ?>
                            <option value="<?= $cfE($cfDisplay) ?>"<?= ($cfGroup['display'] ?? '') === $cfDisplay ? ' selected' : '' ?>><?= $cfE($cfDisplayLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-hint" id="cfGroupDisplayHint">Die automatische Ausgabe zeigt öffentliche Felder mit Wert und braucht ein Theme mit Unterstützung, zum Beispiel cms-default.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="cfGroupSort">Reihenfolge</label>
                    <input type="number" class="form-control" id="cfGroupSort" name="sort_order" value="<?= $cfE($cfGroup['sort_order'] ?? 0) ?>">
                </div>
                <label class="form-check mb-0">
                    <input type="checkbox" class="form-check-input" name="is_active" value="1"<?= !empty($cfGroup['is_active']) ? ' checked' : '' ?>>
                    <span class="form-check-label">Aktiv</span>
                    <span class="form-check-description">Inaktive Gruppen fehlen im Editor und auf der Website; ihre Werte bleiben gespeichert.</span>
                </label>
            </div>
            <div class="card-footer d-flex gap-2">
                <button type="submit" class="btn btn-primary"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i><?= $cfGroupId > 0 ? 'Speichern' : 'Feldgruppe anlegen' ?></button>
                <a class="btn" href="<?= $cfE(CustomFieldsModule::url()) ?>">Abbrechen</a>
            </div>
        </form>
    </div>

    <?php if ($cfGroupId > 0): ?>
        <div class="col-lg-7">
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="card-title">Felder</h2>
                    <div class="card-actions">
                        <a class="btn btn-primary btn-sm" href="<?= $cfE(CustomFieldsModule::url(['action' => 'field', 'group' => $cfGroupId])) ?>"><i class="ti ti-plus me-1" aria-hidden="true"></i>Neues Feld</a>
                    </div>
                </div>
                <?php if ($cfFields === []): ?>
                    <div class="card-body"><p class="text-secondary mb-0">Diese Gruppe hat noch keine Felder.</p></div>
                <?php else: ?>
                    <?php
                    $bulkBar = $cfData['bulk'];
                    $bulkUrl = CustomFieldsModule::ROUTE;
                    $bulkAction = 'bulk_fields';
                    require __DIR__ . '/../partials/bulk-bar.php';
                    ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead>
                                <tr>
                                    <th class="w-1"><?= $bulkBar->headCheckbox() ?></th>
                                    <th scope="col">Bezeichnung</th>
                                    <th scope="col">Schlüssel</th>
                                    <th scope="col">Typ</th>
                                    <th scope="col">Eigenschaften</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($cfFields as $cfField):
                                    $cfFlags = array_keys(array_filter([
                                        'inaktiv' => !$cfField->ownActive,
                                        'Pflicht' => $cfField->required,
                                        'intern' => !$cfField->public,
                                        'in der Suche' => $cfField->public && $cfField->searchable,
                                        'nicht im Export' => !$cfField->exportable,
                                        'mit Bedingung' => $cfField->conditions() !== null,
                                    ])); ?>
                                    <tr>
                                        <td><?= $bulkBar->checkbox((string) $cfField->id, $cfField->name) ?></td>
                                        <td><a href="<?= $cfE(CustomFieldsModule::url(['action' => 'field', 'id' => $cfField->id])) ?>"><?= $cfE($cfField->name) ?></a></td>
                                        <td><code><?= $cfE($cfField->key) ?></code></td>
                                        <td><?= $cfE(CustomFieldTypes::label($cfField->type)) ?></td>
                                        <td><?= $cfE(implode(', ', $cfFlags)) ?: '–' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <form method="post" action="<?= $cfE(CustomFieldsModule::ROUTE) ?>"
                  data-confirm-title="Feldgruppe löschen?"
                  data-confirm-message="Die Gruppe und ihre <?= count($cfFields) ?> Feld(er) werden gelöscht. Gespeicherte Werte bleiben an den Inhalten, erscheinen aber weder im Editor noch auf der Website."
                  data-confirm-text="Löschen" data-confirm-class="btn-danger">
                <input type="hidden" name="csrf_token" value="<?= $cfE($csrfToken) ?>">
                <input type="hidden" name="action" value="delete_group">
                <input type="hidden" name="id" value="<?= $cfGroupId ?>">
                <button type="submit" class="btn btn-ghost-danger"><i class="ti ti-trash me-1" aria-hidden="true"></i>Feldgruppe löschen</button>
            </form>
        </div>
    <?php endif; ?>
</div>
