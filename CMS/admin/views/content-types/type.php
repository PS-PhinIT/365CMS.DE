<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eigene Inhaltstypen – Typ anlegen/bearbeiten.
 *
 * @var array<string, mixed> $ctData
 * @var array<string, mixed> $ctValues
 * @var int $ctId
 * @var callable $ctE
 * @var string $csrfToken
 */

use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\AccessSummary;
use CMS\Services\Access\AccessText;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\SEO\EntrySchema;

$ctInput = static function (string $name, string $label, string $hint = '', bool $required = false, int $max = 150) use ($ctValues, $ctE): string {
    $id = 'ct' . str_replace('_', '', ucwords($name, '_'));

    return '<label class="form-label' . ($required ? ' required' : '') . '" for="' . $id . '">' . $ctE($label) . '</label>'
        . '<input type="text" class="form-control" id="' . $id . '" name="' . $name . '" maxlength="' . $max . '" value="' . $ctE($ctValues[$name] ?? '') . '"'
        . ($required ? ' required' : '') . ($hint !== '' ? ' aria-describedby="' . $id . 'Hint"' : '') . '>'
        . ($hint !== '' ? '<div class="form-hint" id="' . $id . 'Hint">' . $ctE($hint) . '</div>' : '');
};
$ctFlags = [
    'Bearbeiten' => ['content' => 'Inhalt mit Block-Editor', 'excerpt' => 'Kurztext', 'image' => 'Beitragsbild'],
    'Website' => ['archive' => 'Übersichtsseite mit allen Einträgen', 'search' => 'In der Suche', 'sitemap' => 'In der Sitemap', 'is_active' => 'Aktiv: öffentlich erreichbar'],
];
$ctIconNames = ['box' => 'Kiste', 'list-details' => 'Liste', 'photo' => 'Bild', 'calendar' => 'Kalender', 'tags' => 'Etiketten', 'users' => 'Personen', 'star' => 'Stern', 'book' => 'Buch', 'map' => 'Karte', 'building' => 'Gebäude'];
$ctEntries = (int) ($ctData['entries'] ?? 0);
$ctGroups = (array) ($ctData['field_groups'] ?? []);
$ctSchema = (array) ($ctValues['schema'] ?? []);
$ctSchemaFields = (array) ($ctData['schema_fields'] ?? []);
?>
<div class="row g-4">
    <div class="col-lg-8">
        <form method="post" action="<?= $ctE(ContentTypesModule::ROUTE) ?>">
            <input type="hidden" name="csrf_token" value="<?= $ctE($csrfToken) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $ctId ?>">

            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title">Bezeichnung und Adresse</h2></div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6"><?= $ctInput('label', 'Mehrzahl', 'Name im Menü und Überschrift der Übersicht, z. B. „Referenzen“.', true) ?></div>
                        <div class="col-md-6"><?= $ctInput('singular', 'Einzahl', 'Zum Beispiel „Referenz“. Leer: wie Mehrzahl.') ?></div>
                        <div class="col-md-6"><?= $ctInput('label_en', 'Mehrzahl (English)', 'Für englische Seiten. Leer: deutsche Bezeichnung.') ?></div>
                        <div class="col-md-6"><?= $ctInput('singular_en', 'Einzahl (English)') ?></div>
                        <div class="col-md-6">
                            <?php if ($ctId > 0): ?>
                                <div class="form-label">Schlüssel</div>
                                <div class="form-control-plaintext"><code><?= $ctE($ctValues['key']) ?></code></div>
                                <div class="form-hint">Steht nach dem Anlegen fest: Rechte, eigene Felder und Vorlagen verweisen darauf.</div>
                            <?php else: ?>
                                <?= $ctInput('key', 'Schlüssel', 'Kleinbuchstaben, Ziffern, Unterstriche. Leer: aus der Mehrzahl gebildet. Später nicht mehr änderbar.', false, 30) ?>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6"><?= $ctInput('route_prefix', 'Adressanfang', 'Einträge liegen unter /adressanfang/slug. Leer: wie der Schlüssel.' . ($ctEntries > 0 ? ' Alte Adressen leiten nach einer Änderung nicht weiter.' : ''), false, 60) ?></div>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title">Bereiche</h2></div>
                <div class="card-body">
                    <div class="row g-3">
                        <?php foreach ($ctFlags as $ctLegend => $ctItems): ?>
                            <fieldset class="col-md-6">
                                <legend class="form-label"><?= $ctE($ctLegend) ?></legend>
                                <?php foreach ($ctItems as $ctFlag => $ctFlagLabel): ?>
                                    <label class="form-check">
                                        <input type="checkbox" class="form-check-input" name="<?= $ctE($ctFlag) ?>" value="1"<?= !empty($ctValues[$ctFlag]) ? ' checked' : '' ?>>
                                        <span class="form-check-label"><?= $ctE($ctFlagLabel) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                        <?php endforeach; ?>
                    </div>
                    <p class="form-hint mb-0">Abgeschaltete Bereiche löschen keine Inhalte. Nach dem Wiedereinschalten sind die Werte wieder da.</p>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title">Übersicht und Darstellung</h2></div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6"><?= $ctInput('description', 'Einleitung der Übersicht', 'Auch Meta-Beschreibung der Übersicht.', false, 500) ?></div>
                        <div class="col-md-6"><?= $ctInput('description_en', 'Einleitung (English)', '', false, 500) ?></div>
                        <div class="col-md-6">
                            <label class="form-label" for="ctPerPage">Einträge je Übersichtsseite</label>
                            <input type="number" class="form-control" id="ctPerPage" name="per_page" min="1" max="100" value="<?= $ctE($ctValues['per_page'] ?? 12) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="ctIcon">Symbol im Adminmenü</label>
                            <select class="form-select" id="ctIcon" name="icon">
                                <?php foreach (ContentTypeDefinition::ICONS as $ctIcon): ?>
                                    <option value="<?= $ctE($ctIcon) ?>"<?= ($ctValues['icon'] ?? '') === $ctIcon ? ' selected' : '' ?>><?= $ctE($ctIconNames[$ctIcon] ?? $ctIcon) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($ctId > 0): ?>
                <div class="card mb-4 ct-schema" id="schema">
                    <div class="card-header"><h2 class="card-title">Strukturierte Daten</h2></div>
                    <div class="card-body">
                        <label class="form-label" for="ctSchemaType">Art der Einträge</label>
                        <select class="form-select" id="ctSchemaType" name="schema[type]" aria-describedby="ctSchemaTypeHint">
                            <option value="">Allgemeine Seite</option>
                            <?php foreach (EntrySchema::TYPES as $ctKind => [$ctKindLabel]): ?>
                                <option value="<?= $ctE($ctKind) ?>"<?= ($ctSchema['type'] ?? '') === $ctKind ? ' selected' : '' ?>><?= $ctE($ctKindLabel) ?> (<?= $ctE($ctKind) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-hint" id="ctSchemaTypeHint">Suchmaschinen erkennen damit Standorte, Termine, Stellen und Produkte. Titel, Kurztext und Beitragsbild kommen aus dem Eintrag, alles andere aus eigenen Feldern.</div>
                        <?php foreach (EntrySchema::TYPES as $ctKind => [$ctKindLabel, $ctProperties]): ?>
                            <?php $ctActive = ($ctSchema['type'] ?? '') === $ctKind; ?>
                            <fieldset class="ct-schema__map mt-4" data-schema="<?= $ctE($ctKind) ?>">
                                <legend class="form-label">Angaben für <?= $ctE($ctKindLabel) ?></legend>
                                <div class="table-responsive">
                                    <table class="table table-vcenter mb-2">
                                        <thead><tr><th scope="col">Angabe</th><th scope="col">Eigenes Feld</th><th scope="col">Fester Wert, wenn das Feld leer ist</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($ctProperties as $ctProperty => [$ctPropertyLabel, $ctPropertyKind]): ?>
                                                <?php
                                                $ctMapped = $ctActive ? (string) ($ctSchema['map'][$ctProperty] ?? '') : '';
                                                $ctOptions = array_filter($ctSchemaFields, static fn ($field): bool => EntrySchema::accepts($ctPropertyKind, $field));
                                                ?>
                                                <tr>
                                                    <th scope="row" class="fw-normal"><?= $ctE($ctPropertyLabel) ?><?= in_array($ctProperty, EntrySchema::REQUIRED[$ctKind], true) ? ' <span class="badge bg-blue-lt">Pflicht</span>' : '' ?></th>
                                                    <td>
                                                        <select class="form-select" name="schema[map][<?= $ctE($ctKind) ?>][<?= $ctE($ctProperty) ?>]" aria-label="Feld für <?= $ctE($ctPropertyLabel) ?>">
                                                            <option value="">Kein Feld</option>
                                                            <?php foreach ($ctOptions as $ctField): ?>
                                                                <option value="<?= $ctE($ctField->key) ?>"<?= $ctMapped === $ctField->key ? ' selected' : '' ?>><?= $ctE($ctField->name) ?></option>
                                                            <?php endforeach; ?>
                                                            <?php if ($ctMapped !== '' && !isset($ctOptions[$ctMapped])): ?>
                                                                <option value="<?= $ctE($ctMapped) ?>" selected><?= $ctE($ctMapped) ?> (nicht mehr passend)</option>
                                                            <?php endif; ?>
                                                        </select>
                                                    </td>
                                                    <td>
                                                        <?php if (EntrySchema::allowsFixed($ctPropertyKind)): ?>
                                                            <input type="text" class="form-control" maxlength="255" name="schema[fixed][<?= $ctE($ctKind) ?>][<?= $ctE($ctProperty) ?>]" value="<?= $ctE($ctActive ? ($ctSchema['fixed'][$ctProperty] ?? '') : '') ?>" aria-label="Fester Wert für <?= $ctE($ctPropertyLabel) ?>">
                                                        <?php else: ?>
                                                            <span class="text-secondary">–</span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </fieldset>
                        <?php endforeach; ?>
                        <p class="form-hint mb-0">Zur Auswahl stehen nur öffentliche Felder dieses Typs mit passender Feldart. Fehlt einem Eintrag eine Pflichtangabe, bleibt es bei der allgemeinen Seite; im Editor des Eintrags steht, was fehlt. Öffnungszeiten je Zeile eintragen, zum Beispiel „Mo–Fr 9:00–12:00, 13:00–17:00“.</p>
                    </div>
                </div>
            <?php endif; ?>

            <div class="d-flex gap-2 mb-4">
                <button type="submit" class="btn btn-primary"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i><?= $ctId > 0 ? 'Speichern' : 'Inhaltstyp anlegen' ?></button>
                <a class="btn" href="<?= $ctE(ContentTypesModule::ROUTE) ?>">Abbrechen</a>
            </div>
        </form>
    </div>

    <?php if ($ctId > 0): ?>
        <div class="col-lg-4">
            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title">Eigene Felder</h2></div>
                <div class="card-body">
                    <p class="mb-2"><?= $ctGroups === [] ? 'Noch keine Feldgruppe zugeordnet.' : 'Feldgruppen: ' . $ctE(implode(', ', $ctGroups)) ?></p>
                    <a href="/admin/custom-fields">Eigene Felder verwalten</a>
                </div>
            </div>
            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title">Rechte</h2></div>
                <div class="card-body">
                    <p>Unter „Rollen“ vergibst du:</p>
                    <ul class="mb-0">
                        <li><code>edit_content_<?= $ctE($ctValues['key']) ?></code>: eigene Einträge schreiben und einreichen</li>
                        <li><code>manage_content_<?= $ctE($ctValues['key']) ?></code>: alle Einträge bearbeiten und veröffentlichen</li>
                    </ul>
                </div>
            </div>
            <?php if (AccessChange::canManagePage()): ?>
                <div class="card mb-4">
                    <div class="card-header"><h2 class="card-title"><?= $ctE(AccessText::get('card.title')) ?></h2></div>
                    <div class="card-body">
                        <p><?= $ctE(AccessText::get('ui.default_type', ['name' => $ctValues['label']])) ?>: <strong><?= $ctE(AccessSummary::optionLabel((int) AccessRuleRepository::getInstance()->typeDefault((string) $ctValues['key']))) ?></strong></p>
                        <a class="btn btn-outline-secondary" href="<?= $ctE(AccessChange::ROUTE . '?type=' . rawurlencode((string) $ctValues['key'])) ?>"><?= $ctE(AccessText::get('ui.change')) ?></a>
                    </div>
                </div>
            <?php endif; ?>
            <div class="card mb-4">
                <div class="card-header"><h2 class="card-title">Löschen</h2></div>
                <div class="card-body">
                    <?php if ($ctEntries > 0): ?>
                        <p class="mb-0">Der Typ hat noch <?= $ctEntries ?> <?= $ctEntries === 1 ? 'Eintrag' : 'Einträge' ?>, auch im Papierkorb. Lösche sie zuerst endgültig, oder schalte den Typ ab.</p>
                    <?php else: ?>
                        <form method="post" action="<?= $ctE(ContentTypesModule::ROUTE) ?>">
                            <input type="hidden" name="csrf_token" value="<?= $ctE($csrfToken) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= $ctId ?>">
                            <label class="form-check mb-2">
                                <input type="checkbox" class="form-check-input" name="confirmed" value="1" required>
                                <span class="form-check-label">Inhaltstyp samt vergebener Rechte löschen.</span>
                            </label>
                            <button type="submit" class="btn btn-outline-danger w-100"><i class="ti ti-trash me-1" aria-hidden="true"></i>Löschen</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
