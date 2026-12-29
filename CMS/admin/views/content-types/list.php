<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eigene Inhaltstypen – Liste.
 *
 * @var array<string, mixed> $ctData
 * @var callable $ctE
 */

$ctTypes = (array) ($ctData['types'] ?? []);
?>
<div class="card mb-4">
    <div class="card-body">
        <p class="mb-0">Ein Inhaltstyp ist eine eigene Sammlung neben Beiträgen und Seiten, zum Beispiel Referenzen, Veranstaltungen oder Produkte. Jeder Typ bekommt einen eigenen Menüpunkt, eigene Rechte und auf Wunsch eine Übersichtsseite.</p>
    </div>
</div>

<div class="card">
    <?php if ($ctTypes === []): ?>
        <div class="card-body"><p class="text-secondary mb-0">Noch keine Inhaltstypen. Lege mit „Neuer Inhaltstyp“ den ersten an.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead><tr><th scope="col">Inhaltstyp</th><th scope="col">Schlüssel</th><th scope="col">Adresse</th><th scope="col">Einträge</th><th scope="col">Status</th></tr></thead>
                <tbody>
                    <?php foreach ($ctTypes as $ctItem): ?>
                        <tr>
                            <td><i class="ti ti-<?= $ctE($ctItem->icon) ?> me-1" aria-hidden="true"></i><a href="<?= $ctE(ContentTypesModule::ROUTE) ?>?action=type&amp;id=<?= $ctItem->id ?>"><?= $ctE($ctItem->label) ?></a></td>
                            <td><code><?= $ctE($ctItem->key) ?></code></td>
                            <td><code>/<?= $ctE($ctItem->routePrefix) ?></code></td>
                            <td><a href="<?= $ctE($ctItem->adminUrl()) ?>"><?= (int) ($ctData['counts'][$ctItem->id] ?? 0) ?></a></td>
                            <td><?= $ctItem->active ? '<span class="badge bg-green-lt text-green">Aktiv</span>' : '<span class="badge bg-secondary-lt">Inaktiv</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
