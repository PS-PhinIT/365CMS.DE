<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('CMS_ADMIN_SYSTEM_VIEW')) {
    exit;
}

$assets = is_array($data['assets'] ?? null) ? $data['assets'] : [];
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$formatSize = static fn(int $bytes): string => $bytes >= 1048576
    ? number_format($bytes / 1048576, 1, ',', '.') . ' MB'
    : number_format(max(1, $bytes / 1024), 0, ',', '.') . ' KB';
$categories = array_values(array_unique(array_column($assets, 'category')));
sort($categories, SORT_NATURAL | SORT_FLAG_CASE);
$ownCount = count(array_filter($assets, static fn(array $asset): bool => !empty($asset['own'])));
$outdatedCount = count(array_filter($assets, static fn(array $asset): bool => !empty($asset['outdated'])));
$brokenCount = count(array_filter($assets, static fn(array $asset): bool => ($asset['loadable'] ?? null) === false));
$checked = date('d.m.Y', strtotime(\CMS\AssetInventory::UPSTREAM_CHECKED));
$modifiedCount = count(array_filter($assets, static fn(array $asset): bool => !empty($asset['modified'])));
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
            <div class="card-body border-bottom">
                <div class="row g-2 align-items-center">
                    <div class="col-12 col-md-5">
                        <input type="search" class="form-control" id="assetSearch" aria-label="Assets durchsuchen" placeholder="Name, Zweck, Verwendung, Pfad oder Lizenz suchen…">
                    </div>
                    <div class="col-12 col-md-3">
                        <select class="form-select" id="assetCategory" aria-label="Kategorie filtern">
                            <option value="">Alle Kategorien</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?php echo $escape($category); ?>"><?php echo $escape($category); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-4 text-md-end">
                        <span class="badge bg-primary-lt"><?php echo $ownCount; ?> eigene 365CMS-Module</span>
                        <span class="badge bg-secondary-lt"><?php echo count($assets) - $ownCount; ?> Fremdpakete</span>
                        <span class="badge bg-yellow-lt"><?php echo $modifiedCount; ?> lokal angepasst</span>
                        <span class="badge <?php echo $outdatedCount > 0 ? 'bg-orange-lt' : 'bg-green-lt'; ?>"><?php echo $outdatedCount; ?> veraltet</span>
                        <?php if ($brokenCount > 0): ?>
                            <span class="badge bg-red-lt"><?php echo $brokenCount; ?> laden nicht</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="text-secondary small mt-2" id="assetCounter" aria-live="polite"><?php echo count($assets); ?> von <?php echo count($assets); ?> Einträgen</div>
                <div class="text-secondary small">Upstream-Stände bei npm und Packagist abgefragt am <?php echo $escape($checked); ?>, keine Live-Abfrage.</div>
                <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken ?? ''); ?>">
                        <input type="hidden" name="action" value="export_sbom">
                        <button type="submit" class="btn btn-outline-primary"><i class="ti ti-download me-1" aria-hidden="true"></i>Stückliste (SBOM) herunterladen</button>
                    </form>
                    <div class="text-secondary small">CycloneDX 1.6 (JSON), nur der Core, ohne Plugins und Themes. Sicherheitslücke in 365CMS gefunden? Bitte vertraulich an <a href="mailto:<?php echo $escape(\CMS\Services\Security\SbomService::SECURITY_CONTACT); ?>"><?php echo $escape(\CMS\Services\Security\SbomService::SECURITY_CONTACT); ?></a> melden.</div>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th scope="col">Asset</th>
                            <th scope="col">Kategorie</th>
                            <th scope="col">Version in 365CMS</th>
                            <th scope="col">Upstream aktuell</th>
                            <th scope="col">Lizenz</th>
                            <th scope="col">Pfad unter <code>assets/</code></th>
                            <th scope="col" class="text-end">Größe</th>
                            <th scope="col">PHP-Ladeprüfung</th>
                            <th scope="col">Links</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assets as $asset): ?>
                            <tr data-asset-category="<?php echo $escape($asset['category']); ?>" data-asset-search="<?php echo $escape(mb_strtolower(implode(' ', [$asset['name'], $asset['purpose'], $asset['change'], $asset['used_by'], $asset['path'], $asset['license']]))); ?>">
                                <td>
                                    <div class="fw-semibold">
                                        <?php echo $escape($asset['name']); ?>
                                        <?php if (!empty($asset['own'])): ?>
                                            <span class="badge bg-primary text-primary-fg ms-1">Eigenes Modul</span>
                                        <?php endif; ?>
                                        <?php if (!empty($asset['modified'])): ?>
                                            <span class="badge bg-yellow text-yellow-fg ms-1">Angepasst</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-secondary small"><?php echo $escape($asset['purpose']); ?></div>
                                    <div class="small">Verwendet von: <?php echo $escape($asset['used_by']); ?></div>
                                    <?php if (!empty($asset['change'])): ?>
                                        <div class="small">Angepasst: <?php echo $escape($asset['change']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge bg-secondary-lt"><?php echo $escape($asset['category']); ?></span></td>
                                <td>
                                    <?php echo $escape(preg_replace('/ \(lokal[^)]*\)$/', '', (string) $asset['version'])); ?>
                                </td>
                                <td class="text-nowrap">
                                    <?php echo $escape($asset['upstream'] !== '' ? $asset['upstream'] : '—'); ?>
                                    <?php if (!empty($asset['outdated'])): ?>
                                        <span class="badge bg-orange-lt ms-1">Update</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo $escape($asset['license']); ?></td>
                                <td><code class="text-break"><?php echo $escape($asset['path']); ?></code></td>
                                <td class="text-end text-nowrap">
                                    <?php if (!empty($asset['available'])): ?>
                                        <?php echo $escape($formatSize((int) $asset['size'])); ?>
                                        <?php if (!empty($asset['minified'])): ?>
                                            <br><span class="text-secondary small" title="Ausgeliefert wird die minifizierte Fassung (.min)">.min: <?php echo $escape($formatSize((int) $asset['minified'])); ?></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-danger-lt">Datei fehlt</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($asset['loadable'] === null): ?>
                                        <span class="text-secondary">—</span>
                                    <?php elseif ($asset['loadable']): ?>
                                        <span class="badge bg-green-lt">Lädt</span>
                                    <?php else: ?>
                                        <span class="badge bg-red-lt">Lädt nicht</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?php echo $escape($asset['url']); ?>" target="_blank" rel="noopener noreferrer">GitHub</a>
                                    <?php if (!empty($asset['website'])): ?>
                                        <br><a href="<?php echo $escape($asset['website']); ?>" target="_blank" rel="noopener noreferrer">Website</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<script <?= \CMS\Security::instance()->nonceAttr() ?>>
(function () {
    const search = document.getElementById('assetSearch');
    const category = document.getElementById('assetCategory');
    const counter = document.getElementById('assetCounter');
    if (!search || !category || !counter) {
        return;
    }
    const rows = Array.from(document.querySelectorAll('tr[data-asset-search]'));

    function applyFilter() {
        const term = search.value.trim().toLowerCase();
        let visible = 0;
        rows.forEach((row) => {
            const matches = (term === '' || row.dataset.assetSearch.includes(term))
                && (category.value === '' || row.dataset.assetCategory === category.value);
            row.classList.toggle('d-none', !matches);
            visible += matches ? 1 : 0;
        });
        counter.textContent = visible + ' von ' + rows.length + ' Einträgen';
    }

    search.addEventListener('input', applyFilter);
    category.addEventListener('change', applyFilter);
})();
</script>
