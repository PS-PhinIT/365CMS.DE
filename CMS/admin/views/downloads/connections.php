<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – Reiter „GitHub“ (4.5.3): Rahmen der Schritte unter connections/ mit gemeinsamen Helfern.
 *
 * @var array<string, mixed> $dlData
 * @var string $csrfToken
 * @var callable $dlE
 * @var callable $dlT
 */

if (empty($dlData['sources_available'])) {
    echo '<div class="alert alert-warning" role="alert">' . $dlT('downloads.source.error.unavailable') . '</div>';

    return;
}

$dsSource = is_array($dlData['source'] ?? null) ? $dlData['source'] : null;
$dsId = (int) ($dsSource['id'] ?? 0);
$dsUrl = static fn (array $query = []): string => $dlE(DownloadSourcesModule::url($query));
/** Anfang eines Formulars. Das leere `list_query` verhindert, dass admin.js die Abfrage dieser Seite an den Rücksprung hängt. */
$dsForm = static function (string $action, string $extra = '', array $fields = [], string $anchor = '') use ($dlE, $csrfToken, $dsId): string {
    $html = '<form method="post" action="' . $dlE(DownloadSourcesModule::url() . $anchor) . '"' . $extra . '>';
    foreach (['csrf_token' => $csrfToken, 'action' => $action, 'list_query' => '', 'source' => $dsId] + $fields as $name => $value) {
        $html .= '<input type="hidden" name="' . $dlE($name) . '" value="' . $dlE($value) . '">';
    }

    return $html;
};
$dsKind = static fn (string $kind): string => '<i class="ti ti-' . ['folder' => 'folder', 'file' => 'file', 'repository' => 'brand-github', 'link' => 'link', 'submodule' => 'git-fork'][$kind] . ' me-1" aria-hidden="true"></i><span class="visually-hidden">' . $dlT('downloads.connections.kind_' . $kind) . ': </span>';
$dsPath = static fn (array $row): string => $dlE((string) ($row['path'] ?? '') !== '' ? $row['path'] : ($dsSource['name'] ?? ''));
/** Link zu einem Download; ohne Eintrag ein Strich */
$dsDownload = static function (?int $id, array $known) use ($dlE, $dlT, $dlStatusBadge): string {
    if ($id === null || !isset($known[$id])) {
        return '<span class="text-secondary">–</span>';
    }
    $status = $known[$id]['status'];

    return '<a class="text-decoration-underline" href="' . $dlE(DownloadsModule::url(['action' => 'edit', 'id' => $id])) . '">' . $dlE($known[$id]['title']) . '</a> <span class="badge ' . $dlE($dlStatusBadge[$status] ?? 'bg-secondary-lt') . '">' . $dlT('downloads.status.' . $status) . '</span>';
};
$dsField = static fn (string $field): string => $dlT(['summary' => 'downloads.admin.field_summary', 'license' => 'downloads.field.license', 'tags' => 'downloads.admin.field_tags', 'version' => 'downloads.admin.col_version', 'release_date' => 'downloads.admin.col_release',
    'changelog' => 'downloads.field.changelog', 'external_url' => 'downloads.admin.field_external', 'current' => 'downloads.single.current', 'status' => 'downloads.admin.col_status'][$field] ?? 'downloads.connections.field_other');
$dsFields = static fn (array $fields): string => implode(', ', array_map(static fn (mixed $field): string => $dsField((string) $field), $fields));
$dsPages = static function (int $page, int $pages, array $query) use ($dsUrl, $dlT): string {
    if ($pages < 2) {
        return '';
    }
    $html = '<nav class="d-flex align-items-center gap-2" aria-label="' . $dlT('downloads.connections.pages') . '">';
    $html .= $page > 1 ? '<a class="btn btn-sm" href="' . $dsUrl(['page' => $page - 1] + $query) . '">' . $dlT('downloads.connections.page_previous') . '</a>' : '';
    $html .= '<span class="text-secondary small">' . $dlT('downloads.connections.page_of', $page, $pages) . '</span>';

    return $html . ($page < $pages ? '<a class="btn btn-sm" href="' . $dsUrl(['page' => $page + 1] + $query) . '">' . $dlT('downloads.connections.page_next') . '</a>' : '') . '</nav>';
};
$dsStep = in_array($dlData['step'] ?? '', ['list', 'connect', 'detail', 'select', 'preview', 'create', 'run', 'link'], true) ? (string) $dlData['step'] : 'list';
?>
<?php if ((string) ($dlData['problem'] ?? '') !== ''): ?>
    <div class="alert alert-danger" role="alert"><?= $dlE($dlData['problem']) ?></div>
<?php endif; ?>
<?php if ($dsStep !== 'list'): ?>
    <nav class="mb-3" aria-label="<?= $dlT('downloads.connections.back_nav') ?>">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $dsUrl() ?>"><?= $dlT('downloads.connections.title') ?></a></li>
            <?php if ($dsSource !== null && $dsStep !== 'detail'): ?><li class="breadcrumb-item"><a href="<?= $dsUrl(['source' => $dsId]) ?>"><?= $dlE($dsSource['name'] . ($dsSource['sub_path'] !== '' ? '/' . $dsSource['sub_path'] : '')) ?></a></li><?php endif; ?>
            <li class="breadcrumb-item active" aria-current="page"><?= $dsStep === 'detail' ? $dlE($dsSource['name'] . ($dsSource['sub_path'] !== '' ? '/' . $dsSource['sub_path'] : '')) : $dlT('downloads.connections.step_' . $dsStep) ?></li>
        </ol>
    </nav>
<?php endif; ?>
<?php require __DIR__ . '/connections/' . $dsStep . '.php'; ?>
