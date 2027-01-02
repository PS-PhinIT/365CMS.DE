<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Karte „Dateien ohne Rechnung“ auf der Seite „Rechnungen“ (4.6.0), nur wenn es welche gibt. Entfernen ohne JavaScript, nur mit
 * `invoices.manage`; InvoiceService::removeOrphanFiles() prüft jede Datei noch einmal.
 *
 * @var array<string, mixed> $invData
 * @var string $csrfToken
 * @var \Closure(mixed): string $invE
 * @var bool $invCanManage
 */

use CMS\Services\Payments\InvoiceService;

/** @var list<array{path: string, size: int, modified: int, number_known: bool}> $invFiles */
$invFiles = $invData['orphan_files'];
$invFilesUnknown = count(array_filter($invFiles, static fn (array $invFile): bool => !$invFile['number_known']));
$invFilesShown = array_slice($invFiles, 0, InvoiceService::ORPHAN_FILE_LIMIT);
?>
<form method="post" action="/admin/invoices" class="card mb-4" id="dateien-ohne-rechnung">
    <input type="hidden" name="csrf_token" value="<?= $invE($csrfToken) ?>">
    <input type="hidden" name="action" value="remove_files">
    <div class="card-header"><h2 class="card-title">Dateien ohne Rechnung: <?= count($invFiles) ?></h2></div>
    <div class="card-body">
        <p>Im Rechnungsordner liegen Dateien, auf die keine Rechnung zeigt. Das passiert, wenn der Server beim Erstellen einer Rechnung abbricht. Die Dateien enthalten Kundendaten.</p>
        <div class="alert alert-warning" role="status">
            <div class="fw-semibold mb-1">Hast du eine ältere Sicherung der Datenbank eingespielt?</div>
            Dann entferne hier nichts. Die Dateien gehören in diesem Fall zu Rechnungen, die deine Kunden schon haben und die du aufbewahren musst. In der Datenbank fehlen sie nur. Entferne auch nichts, wenn eine zweite Installation denselben Ordner benutzt.
            <?php if ($invFilesUnknown > 0): ?>
                <div class="mt-1">Bei <?= $invFilesUnknown ?> von <?= count($invFiles) ?> Dateien kennt die Datenbank auch die Nummer im Namen nicht. Prüfe das zuerst.</div>
            <?php endif; ?>
        </div>
        <ul class="list-unstyled mb-3">
            <?php foreach ($invFilesShown as $invFile): ?>
                <li class="mb-2">
                    <?php ob_start(); ?>
                    <span class="text-break"><?= $invE(basename($invFile['path'])) ?></span>
                    <span class="d-block small text-secondary"><?= $invE(date('d.m.Y H:i', $invFile['modified'])) ?> · <?= max(1, (int) round($invFile['size'] / 1024)) ?> KB · <?= $invFile['number_known'] ? 'zu dieser Nummer gibt es eine Rechnung mit anderen Dateien' : 'Nummer fehlt in der Datenbank' ?></span>
                    <?php $invFileText = (string) ob_get_clean(); ?>
                    <?php if ($invCanManage): ?>
                        <label class="form-check mb-0"><input type="checkbox" class="form-check-input" name="files[]" value="<?= $invE($invFile['path']) ?>"><span class="form-check-label"><?= $invFileText ?></span></label>
                    <?php else: ?>
                        <?= $invFileText ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if (count($invFiles) > count($invFilesShown)): ?>
            <p class="form-hint">Hier stehen die neuesten <?= count($invFilesShown) ?> Dateien. Ältere erscheinen, sobald diese entfernt sind.</p>
        <?php endif; ?>
        <?php if ($invCanManage): ?>
            <label class="form-check mb-0"><input type="checkbox" class="form-check-input" name="confirm" value="1" required><span class="form-check-label">Ich habe geprüft, dass die ausgewählten Dateien zu keiner ausgestellten Rechnung gehören. Sie werden endgültig gelöscht.</span></label>
        <?php endif; ?>
    </div>
    <?php if ($invCanManage): ?>
        <div class="card-footer"><button type="submit" class="btn btn-danger">Ausgewählte Dateien entfernen</button></div>
    <?php endif; ?>
</form>
