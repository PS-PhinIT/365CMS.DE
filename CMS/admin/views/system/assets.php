<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('CMS_ADMIN_SYSTEM_VIEW')) {
    exit;
}

$assets = is_array($data['assets'] ?? null) ? $data['assets'] : [];
?>

<div class="page-header d-print-none">
    <div class="container-xl">
        <div class="page-pretitle">Diagnose</div>
        <h2 class="page-title">Assets</h2>
        <div class="text-secondary mt-1">Mitgelieferte Bibliotheken und eigene Editor.js-Module mit ihrem Stand in 365CMS.</div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php $alertData = $alert ?? []; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>

        <?php require __DIR__ . '/subnav.php'; ?>

        <div class="card">
            <div class="table-responsive">
                <table class="table table-vcenter card-table table-striped">
                    <thead>
                        <tr>
                            <th scope="col">Asset</th>
                            <th scope="col">Version in 365CMS</th>
                            <th scope="col">GitHub</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assets as $asset): ?>
                            <tr>
                                <td><?php echo htmlspecialchars((string) $asset['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <?php echo htmlspecialchars((string) $asset['version'], ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if (empty($asset['available'])): ?>
                                        <span class="badge bg-danger-lt ms-2">Datei fehlt</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?php echo htmlspecialchars((string) $asset['url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer"><?php echo htmlspecialchars(substr((string) $asset['url'], strlen('https://github.com/')), ENT_QUOTES, 'UTF-8'); ?></a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
