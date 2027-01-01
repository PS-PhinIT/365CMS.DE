<?php
declare(strict_types=1);

/**
 * Kopf, Reiter und Meldungen der Seite „Upload-Seite“ (4.5.2); öffnet `.page-body > .container-xl`, die Ansicht schließt beides.
 *
 * @var array<string, mixed> $data
 * @var \Closure $upE
 * @var \Closure $upT
 */

if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle"><?= $upT('pretitle') ?></div>
        <h1 class="page-title mb-1"><?= $upT('title') ?></h1>
        <p class="text-secondary mb-0"><?= $upT('intro') ?></p>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <?php if (count($data['tabs']) > 1): ?>
            <nav class="mb-4" aria-label="<?= $upT('tabs') ?>">
                <ul class="nav nav-tabs">
                    <?php foreach ($data['tabs'] as $upTab): ?>
                        <li class="nav-item"><a class="nav-link<?= $data['tab'] === $upTab ? ' active' : '' ?>" href="<?= $upE(UploadPageModule::url($upTab)) ?>"<?= $data['tab'] === $upTab ? ' aria-current="page"' : '' ?>><?= $upT('tab_' . $upTab) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </nav>
        <?php endif; ?>
        <?php if (!$data['ready']): ?>
            <div class="alert alert-warning" role="status" data-upload-not-ready><?= $upT('not_ready') ?></div>
        <?php endif; ?>
