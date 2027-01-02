<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Einträge eigener Inhaltstypen – Liste mit Statusfilter, Suche und Papierkorb.
 *
 * @var array<string, mixed> $ceData
 * @var \CMS\Services\Content\Types\ContentTypeDefinition $ceType
 * @var callable $ceE
 * @var callable $ceDate
 * @var string $csrfToken
 */

use CMS\Services\Access\AccessBulk;
use CMS\Services\Access\AccessText;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Trash\TrashSupport;

$ceStatus = (string) $ceData['status'];
$ceIsTrash = $ceStatus === ContentStatus::TRASH;
$ceCounts = (array) $ceData['counts'];
$ceItems = (array) $ceData['items'];
$ceRoute = ContentEntriesModule::ROUTE;
/** @var \CMS\Services\AdminLists\ListState $listState */
$listState = $ceData['list_state'];
$ceExtra = $listState->extraColumns(array_column($ceItems, 'id'));
$ceFilters = ['' => 'Alle'];
foreach ([...ContentStatus::EDITABLE, ContentStatus::TRASH] as $ceKey) {
    $ceFilters[$ceKey] = ContentStatus::label($ceKey);
}

if ($ceIsTrash && is_array($ceData['confirmation'] ?? null)) {
    $trashConfirmation = $ceData['confirmation'];
    $trashConfirmationForm = [
        'action' => $ceRoute, 'csrf_token' => $csrfToken, 'id_field' => 'ids[]', 'dismiss_url' => $ceType->adminUrl(['status' => ContentStatus::TRASH]),
        'fields' => ['type' => $ceType->key, 'action' => 'bulk', 'bulk_action' => 'delete_permanently'],
    ];
    require __DIR__ . '/../partials/trash-confirmation.php';
}
?>
<div class="card">
    <div class="card-header d-flex flex-wrap gap-3 align-items-center">
        <ul class="nav nav-pills" aria-label="Status">
            <?php foreach ($ceFilters as $ceKey => $ceLabel): ?>
                <?php $ceCount = (int) ($ceCounts[$ceKey === '' ? 'all' : $ceKey] ?? 0); ?>
                <?php if ($ceKey === '' || $ceCount > 0 || $ceKey === $ceStatus): ?>
                    <li class="nav-item"><a class="nav-link<?= $ceKey === $ceStatus ? ' active' : '' ?>"<?= $ceKey === $ceStatus ? ' aria-current="page"' : '' ?> href="<?= $ceE($listState->url(['status' => $ceKey, 'q' => ''])) ?>"><?= $ceE($ceLabel) ?> (<?= $ceCount ?>)</a></li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
        <form method="get" action="<?= $ceE($ceRoute) ?>" class="ms-auto d-flex gap-2" role="search">
            <?= $listState->hiddenFields(['access', 'q']) ?>

            <?php if ($ceData['access_options'] !== []): ?>
                <select class="form-select form-select-sm" name="access" aria-label="<?= $ceE(AccessText::get('list.filter')) ?>">
                    <?php foreach ($ceData['access_options'] as $ceKey => $ceLabel): ?>
                        <option value="<?= $ceE($ceKey) ?>"<?= (string) $ceKey === $ceData['access_filter'] ? ' selected' : '' ?>><?= $ceE($ceLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <input type="search" class="form-control form-control-sm" name="q" value="<?= $ceE($ceData['search']) ?>" maxlength="100" placeholder="Titel oder Slug" aria-label="Einträge durchsuchen">
            <button type="submit" class="btn btn-sm">Suchen</button>
        </form>
    </div>

    <?php if ($ceIsTrash): ?>
        <?php
        $trashBar = [
            'count' => (int) ($ceCounts[ContentStatus::TRASH] ?? 0), 'retention_days' => (int) $ceData['retention_days'], 'form_action' => $ceRoute,
            'csrf_token' => $csrfToken, 'fields' => ['type' => $ceType->key, 'action' => 'empty_trash'], 'can_empty' => (bool) $ceData['can_manage'],
        ];
        require __DIR__ . '/../partials/trash-list-bar.php';
        ?>
    <?php endif; ?>

    <?php
    $listColumnLabels = ['status' => 'Status', 'author' => 'Autor', 'updated' => $ceIsTrash ? 'Gelöscht' : 'Geändert'];
    $listSortLabels = ['updated' => 'Geändert', 'title' => 'Titel', 'status' => 'Status'];
    require __DIR__ . '/../partials/list-views.php';
    ?>

    <?php if ($ceItems === []): ?>
        <div class="card-body"><p class="text-secondary mb-0"><?= $ceIsTrash ? 'Der Papierkorb ist leer.' : ((string) $ceData['search'] !== '' || $ceStatus !== '' || $ceData['access_filter'] !== '' ? 'Keine Einträge gefunden.' : 'Noch keine Einträge.') ?></p></div>
    <?php else: ?>
        <form method="post" action="<?= $ceE($ceRoute) ?>">
            <?= $listState->returnField() ?>

            <input type="hidden" name="csrf_token" value="<?= $ceE($csrfToken) ?>">
            <input type="hidden" name="type" value="<?= $ceE($ceType->key) ?>">
            <input type="hidden" name="action" value="bulk">
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead><tr><th scope="col" class="w-1"><span class="visually-hidden">Auswahl</span></th><?= $listState->header('title', 'Titel') ?><?= $listState->shows('status') ? $listState->header('status', 'Status') : '' ?><?php if ($listState->shows('author')): ?><th scope="col">Autor</th><?php endif; ?><?= $listState->shows('updated') ? $listState->header('updated', $listColumnLabels['updated']) : '' ?><?= $listState::extraHeaders($ceExtra) ?></tr></thead>
                    <tbody>
                        <?php foreach ($ceItems as $ceRow): ?>
                            <?php
                            $ceTitle = trim((string) $ceRow['title']) !== '' ? (string) $ceRow['title'] : (string) $ceRow['title_en'];
                            $ceScheduled = (string) $ceRow['status'] === ContentStatus::PUBLISHED && strtotime((string) $ceRow['published_at']) > time();
                            // Mit Bereichsregeln (4.6.1) zeigt die Liste auch Einträge, die das Konto nur ansehen darf.
                            $ceMayEdit = \CMS\Services\Content\Access\FieldGuard::allows(0, \CMS\Services\Content\Access\ContentRights::EDIT, \CMS\Services\Content\Access\RightsSubject::ofRow($ceType->key, $ceRow));
                            ?>
                            <tr>
                                <td><input class="form-check-input" type="checkbox" name="ids[]" value="<?= (int) $ceRow['id'] ?>" aria-label="<?= $ceE($ceTitle) ?> auswählen"></td>
                                <td>
                                    <?php if ($ceIsTrash || !$ceMayEdit): ?><?= $ceE($ceTitle) ?><?php else: ?><a href="<?= $ceE($ceType->adminUrl(['action' => 'edit', 'id' => (int) $ceRow['id']])) ?>"><?= $ceE($ceTitle) ?></a><?php endif; ?>
                                    <?php if (!$ceMayEdit && !$ceIsTrash): ?>
                                        <?php $editRefusal = ['type' => $ceType->key, 'row' => $ceRow, 'title' => $ceTitle]; require __DIR__ . '/../partials/edit-refusal.php'; ?>
                                    <?php endif; ?>
                                    <?php if (isset($ceData['drafts'][(int) $ceRow['id']]) || isset($ceData['in_review'][(int) $ceRow['id']])): ?><span class="badge bg-purple-lt text-purple ms-2"><?= $ceE(__(isset($ceData['in_review'][(int) $ceRow['id']]) ? 'content_drafts.badge_review' : 'content_drafts.badge')) ?></span><?php endif; ?>
                                    <div class="text-secondary small">/<?= $ceE($ceType->routePrefix) ?>/<?= $ceE($ceIsTrash && (string) $ceRow['trash_slug'] !== '' ? $ceRow['trash_slug'] : $ceRow['slug']) ?><?= trim((string) $ceRow['title_en']) !== '' ? ' · DE/EN' : '' ?></div>
                                </td>
                                <?php if ($listState->shows('status')): ?><td><span class="badge <?= $ceE(ContentStatus::badgeClass((string) $ceRow['status'])) ?>"><?= $ceE(ContentStatus::label((string) $ceRow['status'])) ?></span><?php if ($ceScheduled): ?><div class="text-secondary small">ab <?= $ceE($ceDate($ceRow['published_at'])) ?></div><?php endif; ?><?php if (isset($ceData['access'][(int) $ceRow['id']])): ?><div class="text-secondary small"><?= $ceE($ceData['access'][(int) $ceRow['id']]) ?></div><?php endif; ?></td><?php endif; ?>


                                <?php if ($listState->shows('author')): ?><td><?= $ceE((string) $ceRow['author_name'] !== '' ? $ceRow['author_name'] : '–') ?></td><?php endif; ?>

                                <?php if ($listState->shows('updated')): ?><td><?= $ceE($ceDate($ceIsTrash ? $ceRow['trashed_at'] : $ceRow['updated_at'])) ?></td><?php endif; ?>

                                <?= $listState::extraCells($ceExtra, (int) $ceRow['id']) ?>

                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="card-body border-top d-flex flex-wrap gap-2 align-items-center">
                <span class="text-secondary small">Ausgewählte:</span>
                <?php if ($ceIsTrash): ?>
                    <button type="submit" class="btn btn-sm" name="bulk_action" value="restore"><?= $ceE(TrashSupport::t('trash.action.restore')) ?></button>
                    <?php if ($ceData['can_manage']): ?>
                        <button type="submit" class="btn btn-sm btn-outline-danger" name="bulk_action" value="delete_permanently" data-cms-confirm-modal data-cms-confirm-title="<?= $ceE(TrashSupport::t('trash.confirm.bulk_delete_title')) ?>" data-cms-confirm-message="<?= $ceE(TrashSupport::t('trash.confirm.bulk_delete_message')) ?>" data-cms-confirm-text="<?= $ceE(TrashSupport::t('trash.action.delete_permanently')) ?>" data-cms-confirm-class="btn-danger"><?= $ceE(TrashSupport::t('trash.action.delete_permanently')) ?></button>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if (AccessBulk::isOffered()): ?>
                        <button type="submit" class="btn btn-sm" name="bulk_action" value="<?= AccessBulk::ACTION ?>"><?= $ceE(AccessText::get('bulk.action')) ?></button>
                    <?php endif; ?>
                    <?php if (ReleaseService::isOffered()): ?>
                        <button type="submit" class="btn btn-sm" name="bulk_action" value="add_to_release"><?= $ceE(ReleaseService::text('add_to')) ?></button>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-sm btn-outline-danger" name="bulk_action" value="trash"><?= $ceE(TrashSupport::t('trash.action.move')) ?></button>
                <?php endif; ?>
            </div>
        </form>
        <?php
        $listPagination = $ceData['pagination'];
        $listPaginationUrl = $ceRoute;
        $listPaginationQuery = $listState->paginationQuery();
        $listPaginationSizes = $listState->list->sizes;
        $listPaginationDefaultSize = $listState->defaultPerPage();
        $listPaginationLabel = 'Einträgen';
        require __DIR__ . '/../partials/list-pagination.php';
        ?>
    <?php endif; ?>
</div>
