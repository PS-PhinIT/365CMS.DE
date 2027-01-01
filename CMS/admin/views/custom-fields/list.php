<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eigene Felder – Liste der Feldgruppen.
 *
 * @var array<string, mixed> $cfData
 * @var callable $cfE
 * @var string $csrfToken
 */

use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;

$cfTargets = CustomFieldDefinitionRepository::targets();
$cfGroups = (array) ($cfData['groups'] ?? []);
?>
<div class="card mb-4">
    <div class="card-body">
        <p class="mb-0">Eigene Felder ergänzen Beiträge, Seiten und eigene Inhaltstypen um strukturierte Angaben, zum Beispiel Produktversion, Schwierigkeitsgrad oder Prüfdatum. Eine Feldgruppe fasst zusammengehörige Felder zusammen und legt fest, bei welchen Inhalten sie im Editor erscheinen.</p>
    </div>
</div>

<div class="card">
    <?php if ($cfGroups === []): ?>
        <div class="card-body">
            <p class="text-secondary mb-0">Noch keine Feldgruppen. Lege mit „Neue Feldgruppe“ die erste an.</p>
        </div>
    <?php else: ?>
        <?php
        $bulkBar = $cfData['bulk'];
        $bulkUrl = CustomFieldsModule::ROUTE;
        $bulkAction = 'bulk_groups';
        require __DIR__ . '/../partials/bulk-bar.php';
        ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead>
                    <tr>
                        <th class="w-1"><?= $bulkBar->headCheckbox() ?></th>
                        <th scope="col">Feldgruppe</th>
                        <th scope="col">Inhalte</th>
                        <th scope="col">Felder</th>
                        <th scope="col">Ausgabe</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($cfGroups as $cfItem): ?>
                        <tr>
                            <td><?= $bulkBar->checkbox((string) (int) $cfItem['id'], (string) $cfItem['name']) ?></td>
                            <td><a href="<?= $cfE(CustomFieldsModule::url(['action' => 'group', 'id' => (int) $cfItem['id']])) ?>"><?= $cfE($cfItem['name']) ?></a></td>
                            <td><?= $cfE(implode(', ', array_map(static fn (string $target): string => $cfTargets[$target] ?? $target, $cfItem['targets']))) ?></td>
                            <td><?= $cfItem['fields'] === [] ? '<span class="text-secondary">keine</span>' : $cfE(implode(', ', array_map(static fn ($field): string => $field->name, $cfItem['fields']))) ?></td>
                            <td><?= $cfE(CustomFieldDefinitionRepository::DISPLAYS[$cfItem['display']]) ?></td>
                            <td><?= $cfItem['is_active'] ? '<span class="badge bg-green-lt text-green">Aktiv</span>' : '<span class="badge bg-secondary-lt">Inaktiv</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
