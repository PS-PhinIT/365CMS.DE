<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Leiste der Mehrfachauswahl (4.5.1): Aktion wählen und auf alle angekreuzten Einträge anwenden. Die Kästchen der Liste gehören
 * über ihr `form`-Attribut dazu, damit keine Formulare ineinander stehen. Verwendung: DOC/admin/BULK-ACTIONS.md.
 *
 * Erwartet:
 *   $bulkBar     CMS\Http\BulkAction
 *   $bulkUrl     Adresse der Liste ohne Abfrage
 *   $csrfToken   Token der Seite
 *   $bulkAction  optional: Wert des Felds `action`, an dem die Seite die Sammelaktion erkennt (Standard `bulk`)
 *   $bulkOnly    optional: nur diese Aktionen anbieten
 *   $bulkAll     optional: CSS-Klasse für „Alle auf dieser Seite auswählen“ in der Leiste; nötig, wo kein Tabellenkopf zu sehen ist
 *                (`d-md-none` bei Tabellen, die auf schmalen Bildschirmen zu Karten werden, sonst `''`); null = weglassen
 * Die optionalen Angaben gelten nur für diesen Aufruf.
 */

$bbE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$bbForm = $bbE($bulkBar->form);
$bbQuery = (string) ($_SERVER['QUERY_STRING'] ?? '');
?>
<form method="post" action="<?= $bbE($bulkUrl) ?>" id="<?= $bbForm ?>" class="card-body flex-grow-0 border-bottom py-2 d-flex flex-wrap align-items-center gap-2" data-bulk>
    <input type="hidden" name="csrf_token" value="<?= $bbE($csrfToken) ?>">
    <input type="hidden" name="action" value="<?= $bbE($bulkAction ?? 'bulk') ?>">
    <input type="hidden" name="list_query" value="<?= $bbE($bbQuery) ?>">
    <?php if (isset($bulkAll)): ?>
        <label class="form-check m-0 me-2 <?= $bbE($bulkAll) ?>" data-bulk-script hidden>
            <input class="form-check-input" type="checkbox" data-bulk-all="<?= $bbForm ?>">
            <span class="form-check-label">Alle auf dieser Seite auswählen</span>
        </label>
    <?php endif; ?>
    <label class="visually-hidden" for="<?= $bbForm ?>-action">Aktion für ausgewählte Einträge</label>
    <select class="form-select form-select-sm w-auto" id="<?= $bbForm ?>-action" name="bulk_action" required>
        <option value="">Aktion für Ausgewählte</option>
        <?php foreach ($bulkBar->options($bulkOnly ?? null) as $bbKey => $bbOption): ?>
            <option value="<?= $bbE($bbKey) ?>" data-max="<?= $bbOption['max'] ?>"><?= $bbE($bbOption['label']) ?></option>
        <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-sm">Anwenden</button>
    <span class="text-secondary small" role="status" data-bulk-count></span>
</form>
<?php unset($bulkAction, $bulkOnly, $bulkAll); ?>
