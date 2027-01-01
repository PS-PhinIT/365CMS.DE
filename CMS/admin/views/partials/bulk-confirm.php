<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Rückfrage einer Mehrfachauswahl (4.5.1). Die Seite ist die Antwort auf das Absenden der Leiste; ausgeführt ist bis hierher nichts.
 * Sie braucht kein JavaScript. Angaben liefert CMS\Http\BulkAction::confirmation().
 *
 * @var array<string, mixed> $bulkConfirm
 * @var string $csrfToken
 * @var string $routePath
 * @var string $pageTitle
 */

$bcE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$bcBack = $bulkConfirm['back'] !== '' ? $bulkConfirm['back'] : $routePath;
// Seiten ohne gemeinsame Sektionshülle (Updates, Feeds) führen ihre Ansicht schon in $routePath.
if (function_exists('cms_admin_section_shell_keep_list_query')) {
    $bcBack = cms_admin_section_shell_keep_list_query($bcBack, $routePath, $bulkConfirm['list_query'], true);
}
$bcColumns = $bulkConfirm['columns'];
$bcNotes = static function (array $row) use ($bcE): string {
    $notes = array_filter([($row['skip'] ?? '') !== '' ? 'Wird ausgelassen: ' . $row['skip'] : '', ...($row['notes'] ?? [])]);

    return implode('', array_map(static fn (string $note): string => '<div class="text-secondary small">' . $bcE($note) . '</div>', $notes));
};
?>
<div class="page-header d-print-none">
    <div class="container-xl">
        <div class="page-pretitle"><?= $bcE($pageTitle) ?></div>
        <h1 class="page-title"><?= $bcE($bulkConfirm['ready'] > 0 ? $bulkConfirm['title'] : 'Nichts zu tun') ?></h1>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <form method="post" action="<?= $bcE($routePath) ?>" class="card" data-bulk-confirm>
            <input type="hidden" name="csrf_token" value="<?= $bcE($csrfToken) ?>">
            <input type="hidden" name="action" value="<?= $bcE($bulkConfirm['action']) ?>">
            <input type="hidden" name="bulk_action" value="<?= $bcE($bulkConfirm['bulk_action']) ?>">
            <input type="hidden" name="bulk_confirmed" value="1">
            <input type="hidden" name="list_query" value="<?= $bcE($bulkConfirm['list_query']) ?>">
            <?php foreach ($bulkConfirm['fields'] ?? [] as $bcName => $bcValue): ?><input type="hidden" name="<?= $bcE($bcName) ?>" value="<?= $bcE($bcValue) ?>"><?php endforeach; ?>
            <?php foreach ($bulkConfirm['rows'] as $bcRow): ?>
                <?php if (($bcRow['skip'] ?? '') !== '') { continue; } ?>
                <input type="hidden" name="ids[]" value="<?= $bcE($bcRow['id']) ?>">
                <?php foreach ($bcRow['fields'] ?? [] as $bcName => $bcValue): ?><input type="hidden" name="<?= $bcE($bcName) ?>" value="<?= $bcE($bcValue) ?>"><?php endforeach; ?>
            <?php endforeach; ?>
            <?php if ($bulkConfirm['warning'] !== ''): ?>
                <div class="card-body border-bottom"><?= $bcE($bulkConfirm['warning']) ?></div>
            <?php endif; ?>
            <?php if ($bcColumns === []): ?>
                <div class="card-body">
                    <ul class="mb-0">
                        <?php foreach ($bulkConfirm['rows'] as $bcRow): ?>
                            <li class="text-break"><?= $bcE($bcRow['cells'][0]) ?><?= $bcNotes($bcRow) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter table-mobile-md card-table">
                        <thead><tr><?php foreach ($bcColumns as $bcColumn): ?><th scope="col"><?= $bcE($bcColumn) ?></th><?php endforeach; ?></tr></thead>
                        <tbody>
                            <?php foreach ($bulkConfirm['rows'] as $bcRow): ?>
                                <tr>
                                    <?php foreach ($bcRow['cells'] as $bcIndex => $bcCell): ?>
                                        <td class="text-break" data-label="<?= $bcE($bcColumns[$bcIndex] ?? '') ?>"><?= $bcE($bcCell) ?><?= $bcIndex === 0 ? $bcNotes($bcRow) : '' ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <div class="card-footer d-flex flex-wrap gap-2">
                <?php if ($bulkConfirm['ready'] > 0): ?>
                    <button type="submit" class="btn <?= $bulkConfirm['danger'] ? 'btn-danger' : 'btn-primary' ?>"><?= $bcE($bulkConfirm['submit']) ?></button>
                <?php endif; ?>
                <a class="btn btn-outline-secondary" href="<?= $bcE($bcBack) ?>"><?= $bulkConfirm['ready'] > 0 ? 'Abbrechen' : 'Zurück zur Liste' ?></a>
            </div>
        </form>
    </div>
</div>
