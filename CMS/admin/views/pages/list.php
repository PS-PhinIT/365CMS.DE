<?php
declare(strict_types=1);

/**
 * Pages List View – Seitenübersicht
 *
 * Erwartet:
 *   $listData['pages']   – array  Seitenliste
 *   $listData['counts']  – array  Status-Counts
 *   $listData['filter']  – string Aktiver Filter
 *   $listData['search']  – string Suchbegriff
 *   $csrfToken           – string CSRF-Token
 *   $alert               – array|null  Erfolgs-/Fehlermeldung
 *
 * @package CMSv2\Admin\Views
 */

if (!defined('ABSPATH')) {
    exit;
}

$pagesAdminBaseUrl = '/admin/pages';
$counts  = is_array($listData['counts'] ?? null) ? $listData['counts'] : [];
$pages   = is_array($listData['pages'] ?? null) ? $listData['pages'] : [];
$categories = $listData['categories'] ?? [];
$filter  = (string)($listData['filter'] ?? '');
$catFilter = (int)($listData['catFilter'] ?? 0);
$accessFilter = (string) ($listData['accessFilter'] ?? '');
$accessOptions = (array) ($listData['accessOptions'] ?? []);
$accessLabels = (array) ($listData['access'] ?? []);
$search  = (string)($listData['search'] ?? '');
$trashData = is_array($listData['trash'] ?? null) ? $listData['trash'] : [];
$isTrashView = !empty($trashData['is_view']);
$trashCount = (int)($counts['trash'] ?? 0);

$statusLabels = [
    'published' => ['Veröffentlicht', 'bg-green-lt text-green'],
    'pending'   => ['Zur Prüfung', 'bg-orange-lt text-orange'],
    'draft'     => ['Entwurf',        'bg-yellow-lt text-yellow'],
    'private'   => ['Privat',         'bg-purple-lt text-purple'],
    'trash'     => [\CMS\Services\Trash\TrashSupport::t('trash.list.status_label'), 'bg-red-lt text-red'],
];
$tt = static fn (string $key, string|int ...$args): string => htmlspecialchars(\CMS\Services\Trash\TrashSupport::t($key, ...$args), ENT_QUOTES, 'UTF-8');
$pagination = is_array($listData['pagination'] ?? null) ? $listData['pagination'] : ['page' => 1, 'pages' => 1, 'per_page' => count($pages), 'total' => count($pages)];
// Audit 4.3.6 (PERF-13): Zeilensymbole aus dem Sprite der Seite statt je Zeile als Inline-SVG.
$editorActions = \CMS\Services\Content\Access\EditorActions::anywhere('page');
$rowIcon = static fn (string $name): string => \CMS\Services\AdminListIcons::icon($name);

$pagesHasActiveFilters = ($filter !== '') || ($catFilter > 0) || ($search !== '') || $accessFilter !== '';
$pagesAuthorKeys = [];
foreach ($pages as $pageAuthorRow) {
    $pageAuthorKey = strtolower(trim((string)($pageAuthorRow->author ?? '')));
    if ($pageAuthorKey !== '') {
        $pagesAuthorKeys[$pageAuthorKey] = true;
    }
}
$pagesHasMultipleAuthors = count($pagesAuthorKeys) > 1;
/** @var \CMS\Services\AdminLists\ListState $listState */
$listState = $listData['listState'];
$showAuthor = $listState->shows('author', $pagesHasMultipleAuthors);
$extraColumns = $listState->extraColumns(array_column($pages, 'id'));
?>

<div class="page-header d-print-none">
    <div class="container-xl">
        <div class="content-listing-header">
            <div>
                <div class="page-pretitle">Seiten & Beiträge</div>
                <h1 class="page-title mb-1">Seiten</h1>
                <div class="content-listing-header__meta">
                    <span><?php echo (int)($counts['total'] ?? 0); ?> Einträge</span>
                    <span>Veröffentlicht: <?php echo (int)($counts['published'] ?? 0); ?></span>
                    <span><a href="/admin/pages?status=pending" class="<?php echo $filter === 'pending' ? 'fw-semibold' : 'text-reset'; ?>">Zur Prüfung: <?php echo (int)($counts['pending'] ?? 0); ?></a></span>
                    <span>Entwurf: <?php echo (int)($counts['drafts'] ?? 0); ?></span>
                    <span>Privat: <?php echo (int)($counts['private'] ?? 0); ?></span>
                    <span><a href="<?= $pagesAdminBaseUrl ?>?status=trash" class="<?= $isTrashView ? 'fw-semibold' : 'text-reset' ?>"><?= $tt('trash.list.status_label') ?>: <?= $trashCount ?></a></span>
                </div>
            </div>
            <?php if ($editorActions['create']): ?>
            <a href="<?= $pagesAdminBaseUrl ?>?action=edit" class="btn btn-primary d-print-none">
                <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 5l0 14"/><path d="M5 12l14 0"/></svg>
                Neue Seite
            </a>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?= \CMS\Services\AdminListIcons::sprite(!\CMS\Services\AdminMenu\DelegatedAdminAccess::isEditor() ? ['edit', 'trash', 'trash-x', 'restore'] : ['edit', 'eye', 'trash', 'trash-x', 'restore']) ?>
        <?php /* Audit 4.3.6 (PERF-03): ein Formular für die Zeilenaktionen; die Schaltflächen tragen Aktion und ID als data-Attribute. */ ?>
        <form method="post" action="<?= $pagesAdminBaseUrl ?>" id="pagesRowActionForm" class="d-none">
            <?= $listState->returnField() ?>

            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="">
            <input type="hidden" name="id" value="">
            <input type="hidden" name="list_status" value="<?= htmlspecialchars($isTrashView ? 'trash' : $filter, ENT_QUOTES, 'UTF-8') ?>">
        </form>

        <?php
        $alertData = is_array($alert ?? null) ? $alert : [];
        $alertMarginClass = 'mb-3';
        include __DIR__ . '/../partials/flash-alert.php';
        ?>

        <?php if ($isTrashView && is_array($trashData['confirmation'] ?? null)): ?>
            <?php
            $trashConfirmation = $trashData['confirmation'];
            $trashConfirmationForm = [
                'action' => $pagesAdminBaseUrl,
                'csrf_token' => (string) $csrfToken,
                'fields' => ['action' => 'bulk', 'bulk_action' => 'delete_permanently', 'list_status' => 'trash'],
                'id_field' => 'ids[]',
                'dismiss_url' => $pagesAdminBaseUrl . '?status=trash',
            ];
            require __DIR__ . '/../partials/trash-confirmation.php';
            ?>
        <?php endif; ?>

        <div class="card content-listing-card">
            <div class="card-header content-listing-toolbar">
                <div class="content-listing-toolbar__label">Filter &amp; Suche</div>
                <div class="content-listing-filters">
                    <div class="content-listing-filters__group">
                        <label for="pagesStatusFilter" class="form-label mb-0 small text-secondary">Status</label>
                        <select id="pagesStatusFilter" name="status" form="pagesFilterForm" class="form-select form-select-sm js-pages-filter-submit">
                            <option value="">Alle Status</option>
                            <option value="published"<?= $filter === 'published' ? ' selected' : '' ?>>Veröffentlicht</option>
                            <option value="pending"<?= $filter === 'pending' ? ' selected' : '' ?>>Zur Prüfung</option>
                            <option value="draft"<?= $filter === 'draft' ? ' selected' : '' ?>>Entwurf</option>
                            <option value="private"<?= $filter === 'private' ? ' selected' : '' ?>>Privat</option>
                            <option value="trash"<?= $isTrashView ? ' selected' : '' ?>><?= $tt('trash.list.filter_option', $trashCount) ?></option>
                        </select>
                    </div>
                    <div class="content-listing-filters__group">
                        <label for="pagesCategoryFilter" class="form-label mb-0 small text-secondary">Kategorie</label>
                        <select id="pagesCategoryFilter" name="category" form="pagesFilterForm" class="form-select form-select-sm js-pages-filter-submit">
                            <option value="0">Alle Kategorien</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= (int)($category['id'] ?? 0) ?>"<?= $catFilter === (int)($category['id'] ?? 0) ? ' selected' : '' ?>><?= htmlspecialchars((string)($category['option_label'] ?? $category['name'] ?? '')) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if ($accessOptions !== []): ?>
                    <div class="content-listing-filters__group">
                        <label for="accessFilter" class="form-label mb-0 small text-secondary"><?php echo htmlspecialchars(\CMS\Services\Access\AccessText::get('list.filter'), ENT_QUOTES, 'UTF-8'); ?></label>
                        <select id="accessFilter" name="access" form="pagesFilterForm" class="form-select form-select-sm js-pages-filter-submit">
                            <?php foreach ($accessOptions as $accessValue => $accessLabel): ?>
                                <option value="<?php echo htmlspecialchars((string) $accessValue, ENT_QUOTES, 'UTF-8'); ?>"<?php echo (string) $accessValue === $accessFilter ? ' selected' : ''; ?>><?php echo htmlspecialchars($accessLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="content-listing-filters__search">
                        <label for="pagesSearchInput" class="form-label mb-0 small text-secondary">Suche</label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text">
                                <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><circle cx="10" cy="10" r="7"/><path d="M21 21l-6 -6"/></svg>
                            </span>
                            <input id="pagesSearchInput" type="text" name="q" form="pagesFilterForm" class="form-control form-control-sm" placeholder="Titel oder Slug suchen" value="<?= htmlspecialchars($search) ?>">
                            <button type="submit" form="pagesFilterForm" class="btn btn-outline-secondary">Suchen</button>
                        </div>
                    </div>
                    <div class="content-listing-filters__actions">
                        <?php if ($pagesHasActiveFilters): ?>
                            <a href="<?= htmlspecialchars($listState->url(['view' => 0]), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-sm btn-outline-secondary">Filter zurücksetzen</a>
                        <?php endif; ?>
                    </div>
                </div>
                <form method="get" action="<?= $pagesAdminBaseUrl ?>" id="pagesFilterForm" class="js-pages-filter-form"><?= $listState->hiddenFields(['status', 'category', 'access', 'q']) ?></form>
            </div>

            <?php if ($isTrashView): ?>
                <?php
                $trashBar = [
                    'count' => $trashCount,
                    'retention_days' => (int)($trashData['retention_days'] ?? 0),
                    'form_action' => $pagesAdminBaseUrl,
                    'csrf_token' => (string) $csrfToken,
                    'fields' => ['action' => 'empty_trash'],
                    'can_empty' => $editorActions['delete'],
                    'central_link' => \CMS\Services\Trash\TrashService::getInstance()->canManage() && \CMS\Services\AdminMenu\CommandCatalog::canOpen('/admin/trash'),
                ];
                require __DIR__ . '/../partials/trash-list-bar.php';
                ?>
            <?php endif; ?>

            <div class="card-body border-bottom py-2 d-none content-listing-bulkbar" id="bulkBarPages">
                <form method="post" action="<?= $pagesAdminBaseUrl ?>" id="bulkFormPages" class="d-flex flex-wrap align-items-center gap-2">
                    <?= $listState->returnField() ?>

                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="bulk">
                    <input type="hidden" name="list_status" value="<?= htmlspecialchars($filter, ENT_QUOTES, 'UTF-8') ?>">
                    <span class="text-secondary"><strong id="selectedCountPages">0</strong> ausgewählt</span>
                    <?php if ($isTrashView): ?>
                    <label for="bulkActionPages" class="form-label mb-0 small text-secondary"><?= $tt('trash.list.bulk_label') ?></label>
                    <select name="bulk_action" id="bulkActionPages" class="form-select form-select-sm w-auto">
                        <option value=""><?= $tt('trash.list.bulk_placeholder') ?></option>
                        <?php if ($editorActions['trash']): ?>
                        <option value="restore"><?= $tt('trash.action.restore') ?></option>
                        <?php endif; ?>
                        <?php if ($editorActions['delete']): ?>
                        <option value="delete_permanently"><?= $tt('trash.action.delete_permanently') ?></option>
                        <?php endif; ?>
                    </select>
                    <button type="submit" id="bulkSubmitPages" class="btn btn-sm btn-primary" disabled>Anwenden</button>
                    <?php if ($editorActions['delete']): ?>
                    <button type="button" id="bulkDeletePages" class="btn btn-sm btn-danger" data-bulk-action="delete_permanently"><?= $tt('trash.action.delete_permanently') ?></button>
                    <?php endif; ?>
                    <?php else: ?>
                    <label for="bulkActionPages" class="form-label mb-0 small text-secondary">Status ändern</label>
                    <select name="bulk_action" id="bulkActionPages" class="form-select form-select-sm w-auto">
                        <option value="">Status wählen…</option>
                        <?php if ($editorActions['publish']): ?>
                        <option value="publish">Veröffentlichen</option>
                        <?php endif; ?>
                        <?php if ($editorActions['edit']): ?>
                        <option value="draft">Als Entwurf setzen</option>
                        <?php endif; ?>
                        <?php if ($editorActions['category']): ?>
                        <option value="set_category">Kategorie setzen</option>
                        <?php endif; ?>
                        <?php if ($editorActions['category']): ?>
                        <option value="clear_category">Kategorie entfernen</option>
                        <?php endif; ?>
                        <?php if (\CMS\Services\Access\AccessBulk::isOffered()): ?>
                            <option value="set_access"><?php echo htmlspecialchars(\CMS\Services\Access\AccessText::get('bulk.action'), ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endif; ?>
                        <?php if (\CMS\Services\Content\Releases\ReleaseService::isOffered()): ?>
                            <option value="add_to_release"><?= htmlspecialchars(\CMS\Services\Content\Releases\ReleaseService::text('add_to'), ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endif; ?>
                        <?php if ($editorActions['trash']): ?>
                        <option value="trash"><?= $tt('trash.action.move') ?></option>
                        <?php endif; ?>
                    </select>
                    <select name="bulk_category_id" id="bulkCategoryPages" aria-label="Kategorie für ausgewählte Seiten wählen" class="form-select form-select-sm w-auto d-none">
                        <option value="0">Kategorie wählen…</option>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?= (int)($category['id'] ?? 0) ?>"><?= htmlspecialchars((string)($category['option_label'] ?? $category['name'] ?? '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" id="bulkSubmitPages" class="btn btn-sm btn-primary" disabled>Anwenden</button>
                    <?php if ($editorActions['trash']): ?>
                    <button type="button" id="bulkDeletePages" class="btn btn-sm btn-danger" data-bulk-action="trash"><?= $tt('trash.action.move') ?></button>
                    <?php endif; ?>
                    <?php endif; ?>
                    <button type="button" id="bulkCancelPages" class="btn btn-sm btn-link p-0 text-decoration-none">Abbrechen</button>
                </form>
            </div>

            <?php
            $listColumnLabels = ['slug' => 'Slug', 'category' => 'Kategorie', 'status' => 'Status', 'author' => 'Autor', 'updated' => 'Aktualisiert'];
            $listSortLabels = ['created' => 'Angelegt', 'updated' => 'Aktualisiert', 'title' => 'Titel', 'status' => 'Status'];
            $listDefaultColumns = $pagesHasMultipleAuthors ? $listState->list->columns : ['slug', 'category', 'status', 'updated'];
            require __DIR__ . '/../partials/list-views.php';
            ?>

            <div class="table-responsive">
                <table class="table table-vcenter card-table content-listing-table js-content-listing-table" id="pagesListingTable">
                    <thead>
                        <tr>
                            <th class="w-1">
                                <?php if (array_any(['edit', 'publish', 'trash', 'delete'], static fn (string $action): bool => $editorActions[$action])): ?>
                                <input class="form-check-input" type="checkbox" id="pagesSelectAll" aria-label="Alle Seiten auswählen">
                                <?php endif; ?>
                            </th>
                            <?= $listState->header('title', 'Titel', 'content-listing-table__title-col') ?>

                            <?php if ($listState->shows('slug')): ?>
                            <th>Slug</th>
                            <?php endif; ?>
                            <?php if ($listState->shows('category')): ?>
                            <th class="text-nowrap">Kategorie</th>
                            <?php endif; ?>
                            <?= $listState->shows('status') ? $listState->header('status', 'Status', 'text-nowrap') : '' ?>

                            <?php if ($showAuthor): ?>
                                <th class="text-nowrap">Autor</th>
                            <?php endif; ?>
                            <?= $listState->shows('updated') ? $listState->header('updated', $isTrashView ? \CMS\Services\Trash\TrashSupport::t('trash.list.column_trashed') : 'Aktualisiert', 'text-nowrap') : '' ?>

                            <?= $listState::extraHeaders($extraColumns) ?>

                            <th class="w-1"><span class="visually-hidden">Aktionen</span></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($pages)): ?>
                        <?php
                        $emptyStateColspan = 3 + count(array_filter(['slug', 'category', 'status', 'updated'], $listState->shows(...))) + (int) $showAuthor + count($extraColumns);
                        $emptyStateMessage = $isTrashView && $search === '' ? \CMS\Services\Trash\TrashSupport::t('trash.list.empty') : 'Keine Seiten gefunden.';
                        $emptyStateSubtitle = $isTrashView && $search === '' ? \CMS\Services\Trash\TrashSupport::t('trash.list.empty_hint') : 'Prüfen Sie Filter oder Suche – die serverseitige Liste liefert aktuell keine Einträge.';
                        $emptyStateIcon = 'file-text';
                        require __DIR__ . '/../partials/empty-table-row.php';
                        ?>
                    <?php else: ?>
                        <?php foreach ($pages as $page): ?>
                            <?php
                            $pageId = (int)($page->id ?? 0);
                            $pageTitle = trim((string)($page->display_title ?? $page->title ?? ''));
                            $pageSlug = trim((string)($page->display_slug ?? $page->slug ?? ''));
                            $pageSlugEn = trim((string)($page->slug_en ?? ''));
                            $pageStatus = (string)($page->status ?? 'draft');
                            [$pageStatusLabel, $pageStatusClass] = $statusLabels[$pageStatus] ?? [$pageStatus, 'bg-secondary-lt text-secondary'];
                            $pageCategory = trim((string)($page->category_name ?? ''));
                            $pageAuthor = trim((string)($page->author ?? ''));
                            $pageUpdatedAt = trim((string)($page->updated_at ?? $page->created_at ?? ''));
                            $pageUpdatedAtLabel = $pageUpdatedAt;
                            if ($pageUpdatedAt !== '') {
                                $pageUpdatedTimestamp = strtotime($pageUpdatedAt);
                                if ($pageUpdatedTimestamp !== false) {
                                    $pageUpdatedAtLabel = date('d.m.Y · H:i', $pageUpdatedTimestamp);
                                }
                            }
                            $pagePreviousStatus = (string)($page->previous_status ?? '');
                            $pageTrashedBy = trim((string)($page->trashed_by_name ?? ''));
                            if ($isTrashView) {
                                $pageTrashedAt = trim((string)($page->trashed_at ?? ''));
                                $pageTrashedTimestamp = $pageTrashedAt !== '' ? strtotime($pageTrashedAt) : false;
                                $pageUpdatedAtLabel = $pageTrashedTimestamp !== false ? date('d.m.Y · H:i', $pageTrashedTimestamp) : '';
                            }
                            $pageHasEnglishVariant = !empty($page->has_english_variant);
                            $pageIsEnglishOnly = !empty($page->is_english_only);
                            $pageAuthorEmail = filter_var($pageAuthor, FILTER_VALIDATE_EMAIL) ? $pageAuthor : '';
                            $pageAuthorLabel = $pageAuthorEmail !== '' ? explode('@', $pageAuthorEmail)[0] : $pageAuthor;
                            $pageAuthorForInitials = trim((string)$pageAuthorLabel) !== '' ? (string)$pageAuthorLabel : 'N A';
                            $pageAuthorParts = preg_split('/\s+/', trim($pageAuthorForInitials)) ?: [];
                            $pageAuthorInitials = '';
                            foreach ($pageAuthorParts as $pageAuthorPart) {
                                if ($pageAuthorPart !== '') {
                                    $pageAuthorInitials .= strtoupper(substr($pageAuthorPart, 0, 1));
                                }
                                if (strlen($pageAuthorInitials) >= 2) {
                                    break;
                                }
                            }
                            if ($pageAuthorInitials === '') {
                                $pageAuthorInitials = strtoupper(substr($pageAuthorForInitials, 0, 2));
                            }
                            $pageAuthorSeed = strtolower(trim((string)($pageAuthorEmail !== '' ? $pageAuthorEmail : $pageAuthor)));
                            $pageAuthorHue = abs((int)crc32($pageAuthorSeed !== '' ? $pageAuthorSeed : 'na')) % 360;
                            ?>
                            <?php $rowActions = \CMS\Services\Content\Access\EditorActions::forRow('page', $page); ?>
                            <tr class="content-listing-table__row"
                                <?php if (!$isTrashView && $rowActions['edit']): ?>data-edit-url="<?= $pagesAdminBaseUrl ?>?action=edit&id=<?= $pageId ?>"<?php endif; ?>>
                                <td>
                                    <?php if (in_array(true, array_slice($rowActions, 1), true)): ?>
                                    <input class="form-check-input" type="checkbox" name="ids[]" value="<?= $pageId ?>" form="bulkFormPages" aria-label="Seite #<?= $pageId ?> auswählen">
                                    <?php endif; ?>
                                </td>
                                <td class="content-listing-table__title-cell">
                                    <?php if ($isTrashView): ?>
                                        <span class="fw-medium"><?= htmlspecialchars($pageTitle !== '' ? $pageTitle : 'Ohne Titel') ?></span>
                                    <?php elseif (!$rowActions['edit']): ?>
                                        <a href="<?= htmlspecialchars(\CMS\Services\Content\Access\EditorActions::viewUrl('page', $pageId), ENT_QUOTES, 'UTF-8') ?>" class="text-reset fw-medium"><?= htmlspecialchars($pageTitle !== '' ? $pageTitle : 'Ohne Titel') ?></a>
                                    <?php else: ?>
                                    <a href="<?= $pagesAdminBaseUrl ?>?action=edit&id=<?= $pageId ?>" class="text-reset fw-medium">
                                        <?= htmlspecialchars($pageTitle !== '' ? $pageTitle : 'Ohne Titel') ?>
                                    </a>
                                    <?php endif; ?>
                                    <span class="content-listing-id-badge">#<?= $pageId ?></span>
                                    <?php if ($pageIsEnglishOnly): ?>
                                        <span class="badge bg-blue-lt ms-2">Nur EN</span>
                                    <?php elseif ($pageHasEnglishVariant): ?>
                                        <span class="badge bg-secondary-lt ms-2">EN</span>
                                    <?php endif; ?>
                                    <?php if (isset($data['drafts'][$pageId]) || !empty($page->in_review)): ?>
                                        <span class="badge bg-purple-lt text-purple ms-2"><?= htmlspecialchars(__(!empty($page->in_review) ? 'content_drafts.badge_review' : 'content_drafts.badge'), ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                    <?php if (isset($data['editors'][$pageId])): ?>
                                        <span class="badge bg-yellow-lt ms-2"><?= htmlspecialchars((string) $data['editors'][$pageId]) ?> bearbeitet gerade</span>
                                    <?php endif; ?>
                                    <?php if (!$rowActions['edit'] && !$isTrashView): ?>
                                        <?php $editRefusal = ['type' => 'page', 'row' => $page, 'title' => $pageTitle !== '' ? $pageTitle : '#' . $pageId]; require __DIR__ . '/../partials/edit-refusal.php'; ?>
                                    <?php endif; ?>
                                </td>
                                <?php if ($listState->shows('slug')): ?>
                                <td class="text-secondary content-listing-table__slug-cell">
                                    /<?= htmlspecialchars($pageSlug) ?>
                                    <?php if ($pageSlugEn !== '' && $pageSlugEn !== $pageSlug): ?>
                                        <div class="small mt-1">/en/<?= htmlspecialchars($pageSlugEn) ?></div>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <?php if ($listState->shows('category')): ?>
                                <td>
                                    <?php if ($pageCategory !== ''): ?>
                                        <span class="badge bg-azure-lt"><?= htmlspecialchars($pageCategory) ?></span>
                                    <?php else: ?>
                                        <span class="text-secondary">–</span>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <?php if ($listState->shows('status')): ?>
                                <td>
                                    <span class="badge <?= htmlspecialchars($pageStatusClass) ?>"><?= htmlspecialchars($pageStatusLabel) ?></span>
                                    <?php if (!$isTrashView && cms_post_is_scheduled($page)): ?>
                                        <div class="small text-secondary mt-1">Erscheint am <?= htmlspecialchars(date('d.m.Y · H:i', (int) strtotime((string) $page->published_at))) ?></div>
                                    <?php endif; ?>
                                    <?php if (isset($accessLabels[$pageId])): ?>
                                        <div class="small text-secondary mt-1"><?php echo htmlspecialchars($accessLabels[$pageId], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php endif; ?>
                                    <?php if ($isTrashView && isset($statusLabels[$pagePreviousStatus])): ?>
                                        <div class="small text-secondary mt-1"><?= $tt('trash.list.previous_status', $statusLabels[$pagePreviousStatus][0]) ?></div>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <?php if ($showAuthor): ?>
                                    <td>
                                        <div class="content-listing-author">
                                            <span class="content-listing-author__avatar"
                                                  style="background-color:hsl(<?= $pageAuthorHue ?> 45% 32%);"
                                                  title="<?= htmlspecialchars($pageAuthorEmail !== '' ? $pageAuthorEmail : $pageAuthor, ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($pageAuthorInitials !== '' ? $pageAuthorInitials : 'NA', ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                            <span class="content-listing-author__name"><?= htmlspecialchars($pageAuthorLabel !== '' ? $pageAuthorLabel : '–', ENT_QUOTES, 'UTF-8') ?></span>
                                        </div>
                                    </td>
                                <?php endif; ?>
                                <?php if ($listState->shows('updated')): ?>
                                <td class="text-secondary">
                                    <?= htmlspecialchars($pageUpdatedAtLabel !== '' ? $pageUpdatedAtLabel : '–') ?>
                                    <?php if ($isTrashView && $pageTrashedBy !== ''): ?>
                                        <div class="small"><?= $tt('trash.list.trashed_by', $pageTrashedBy) ?></div>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <?= $listState::extraCells($extraColumns, $pageId) ?>

                                <td class="table-actions content-listing-table__actions-cell">
                                    <div class="table-row-actions table-row-actions--icons">
                                        <?php if ($isTrashView): ?>
<?php if ($rowActions['trash']): ?>
<button type="button" form="pagesRowActionForm" class="btn btn-outline-success btn-sm btn-icon js-row-action" data-row-action="restore" data-row-id="<?= $pageId ?>" aria-label="<?= $tt('trash.action.restore') ?>" title="<?= $tt('trash.action.restore') ?>"><?= $rowIcon('restore') ?></button>
<?php endif; ?>
<?php if ($rowActions['delete']): ?>
<button type="button" form="pagesRowActionForm" class="btn btn-ghost-danger btn-sm btn-icon content-listing-delete-action js-row-action" data-row-action="delete_permanently" data-row-id="<?= $pageId ?>" aria-label="<?= $tt('trash.action.delete_permanently') ?>" title="<?= $tt('trash.action.delete_permanently') ?>" data-cms-confirm-modal data-cms-confirm-title="<?= $tt('trash.confirm.delete_title') ?>" data-cms-confirm-message="<?= $tt('trash.confirm.delete_message') ?>" data-cms-confirm-text="<?= $tt('trash.action.delete_permanently') ?>" data-cms-confirm-class="btn-danger"><?= $rowIcon('trash-x') ?></button>
<?php endif; ?>
                                        <?php else: ?>
<?php if ($rowActions['edit']): ?>
<a href="<?= $pagesAdminBaseUrl ?>?action=edit&id=<?= $pageId ?>" class="btn btn-outline-primary btn-sm btn-icon js-row-action" aria-label="Seite bearbeiten" title="Bearbeiten"><?= $rowIcon('edit') ?></a>
<?php else: ?>
<a href="<?= htmlspecialchars(\CMS\Services\Content\Access\EditorActions::viewUrl('page', $pageId), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-primary btn-sm btn-icon js-row-action" aria-label="<?= htmlspecialchars(__('content_editors.view') . ' #' . $pageId, ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('content_editors.view'), ENT_QUOTES, 'UTF-8') ?>"><?= $rowIcon('eye') ?></a>
<?php endif; ?>
<?php if ($rowActions['trash']): ?>
<button type="button" form="pagesRowActionForm" class="btn btn-ghost-danger btn-sm btn-icon content-listing-delete-action js-row-action" data-row-action="trash" data-row-id="<?= $pageId ?>" aria-label="<?= $tt('trash.action.move') ?>" title="<?= $tt('trash.action.move') ?>" data-cms-confirm-modal data-cms-confirm-title="<?= $tt('trash.confirm.move_title') ?>" data-cms-confirm-message="<?= $tt('trash.confirm.move_message') ?>" data-cms-confirm-text="<?= $tt('trash.action.move') ?>" data-cms-confirm-class="btn-danger"><?= $rowIcon('trash') ?></button>
<?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $listPagination = $pagination;
            $listPaginationUrl = $pagesAdminBaseUrl;
            $listPaginationQuery = $listState->paginationQuery();
            $listPaginationDefaultSize = $listState->defaultPerPage();
            $listPaginationSizes = \CMS\Http\ListPagination::PAGE_SIZES;
            $listPaginationLabel = 'Seiten';
            require __DIR__ . '/../partials/list-pagination.php';
            ?>
        </div>

    </div><!-- /.container-xl -->
</div><!-- /.page-body -->

<script <?= \CMS\Security::instance()->nonceAttr() ?>>
document.addEventListener('DOMContentLoaded', function () {
    var trashTexts = <?= json_encode([
        'move' => \CMS\Services\Trash\TrashSupport::t('trash.action.move'),
        'restore' => \CMS\Services\Trash\TrashSupport::t('trash.action.restore'),
        'deletePermanently' => \CMS\Services\Trash\TrashSupport::t('trash.action.delete_permanently'),
        'moveTitle' => \CMS\Services\Trash\TrashSupport::t('trash.confirm.bulk_move_title'),
        'moveMessage' => \CMS\Services\Trash\TrashSupport::t('trash.confirm.bulk_move_message'),
        'deleteTitle' => \CMS\Services\Trash\TrashSupport::t('trash.confirm.bulk_delete_title'),
        'deleteMessage' => \CMS\Services\Trash\TrashSupport::t('trash.confirm.bulk_delete_message'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
    var selectAll = document.getElementById('pagesSelectAll');
    var bulkForm = document.getElementById('bulkFormPages');
    var bulkBar = document.getElementById('bulkBarPages');
    var bulkAction = document.querySelector('#bulkFormPages [name="bulk_action"]');
    var bulkCategory = document.getElementById('bulkCategoryPages');
    var selectedCount = document.getElementById('selectedCountPages');
    var bulkSubmit = document.getElementById('bulkSubmitPages');
    var bulkDelete = document.getElementById('bulkDeletePages');
    var bulkCancel = document.getElementById('bulkCancelPages');
    var filterForm = document.getElementById('pagesFilterForm');
    var filterInputs = Array.prototype.slice.call(document.querySelectorAll('.js-pages-filter-submit'));
    var table = document.getElementById('pagesListingTable');
    var rowActionForm = document.getElementById('pagesRowActionForm');

    filterInputs.forEach(function (input) {
        input.addEventListener('change', function () {
            if (filterForm) {
                cmsSubmitFormSafely(filterForm);
            }
        });
    });

    function bulkSubmitMeta(action) {
        switch (action) {
            case 'publish':
                return { text: 'Seiten veröffentlichen', className: 'btn btn-sm btn-primary' };
            case 'add_to_release':
                return { text: 'Paket wählen', className: 'btn btn-sm btn-primary' };
            case 'draft':
                return { text: 'Als Entwurf setzen', className: 'btn btn-sm btn-warning' };
            case 'set_category':
                return { text: 'Kategorie setzen', className: 'btn btn-sm btn-primary' };
            case 'clear_category':
                return { text: 'Kategorie entfernen', className: 'btn btn-sm btn-outline-secondary' };
            case 'delete':
            case 'trash':
                return { text: trashTexts.move, className: 'btn btn-sm btn-danger' };
            case 'restore':
                return { text: trashTexts.restore, className: 'btn btn-sm btn-success' };
            case 'delete_permanently':
                return { text: trashTexts.deletePermanently, className: 'btn btn-sm btn-danger' };
            default:
                return { text: 'Anwenden', className: 'btn btn-sm btn-primary' };
        }
    }

    function getRowCheckboxes() {
        return Array.prototype.slice.call(document.querySelectorAll('input[name="ids[]"][form="bulkFormPages"]'));
    }

    function getRows() {
        if (!table || !table.tBodies.length) {
            return [];
        }
        return Array.prototype.slice.call(table.tBodies[0].querySelectorAll('tr.content-listing-table__row'));
    }

    function isInteractiveTarget(target) {
        return !!target.closest('a, button, input, select, textarea, label, .js-row-action');
    }

    // Audit 4.3.6 (PERF-03): Zeilenaktionen über ein gemeinsames Formular (Aktion und ID aus data-Attributen). Capture-Phase:
    // die Felder stehen fest, bevor cms-inline-actions.js die Bestätigung öffnet und das Formular abschickt.
    document.addEventListener('click', function (event) {
        var trigger = event.target instanceof Element ? event.target.closest('[data-row-action][form="pagesRowActionForm"]') : null;
        if (!trigger || !rowActionForm) {
            return;
        }
        rowActionForm.elements.action.value = trigger.getAttribute('data-row-action') || '';
        rowActionForm.elements.id.value = trigger.getAttribute('data-row-id') || '';
        if (!trigger.hasAttribute('data-cms-confirm-modal')) {
            event.preventDefault();
            cmsSubmitFormSafely(rowActionForm);
        }
    }, true);

    function updateSelectionState() {
        var rowCheckboxes = getRowCheckboxes();
        var checkedCount = rowCheckboxes.filter(function (checkbox) {
            return checkbox.checked;
        }).length;

        if (selectedCount) {
            selectedCount.textContent = String(checkedCount);
        }

        if (bulkBar) {
            bulkBar.classList.toggle('d-none', checkedCount === 0);
        }

        syncBulkSubmitState(checkedCount);

        if (!selectAll) {
            return;
        }

        selectAll.checked = rowCheckboxes.length > 0 && checkedCount === rowCheckboxes.length;
        selectAll.indeterminate = checkedCount > 0 && checkedCount < rowCheckboxes.length;
    }

    function syncBulkCategoryVisibility() {
        if (!bulkAction || !bulkCategory) {
            syncBulkSubmitState();
            return;
        }

        var requiresCategory = bulkAction.value === 'set_category';
        bulkCategory.classList.toggle('d-none', !requiresCategory);
        bulkCategory.required = requiresCategory;

        if (!requiresCategory) {
            bulkCategory.value = '0';
        }

        syncBulkSubmitState();
    }

    function syncBulkSubmitState(selectedCountOverride) {
        if (!bulkSubmit || !bulkAction) {
            return;
        }

        var selectedItems = typeof selectedCountOverride === 'number'
            ? selectedCountOverride
            : getRowCheckboxes().filter(function (checkbox) { return checkbox.checked; }).length;
        var action = bulkAction.value || '';
        var requiresCategory = action === 'set_category';
        var categoryReady = !requiresCategory || !bulkCategory || bulkCategory.value !== '0';
        var meta = bulkSubmitMeta(action);

        bulkSubmit.textContent = meta.text;
        bulkSubmit.className = meta.className;
        bulkSubmit.disabled = selectedItems === 0 || action === '' || !categoryReady;
        if (bulkDelete) {
            bulkDelete.disabled = selectedItems === 0;
        }
    }

    if (!selectAll) {
        updateSelectionState();
        syncBulkCategoryVisibility();
        return;
    }

    selectAll.addEventListener('change', function () {
        getRowCheckboxes().forEach(function (checkbox) {
            checkbox.checked = selectAll.checked;
        });
        updateSelectionState();
    });

    getRowCheckboxes().forEach(function (checkbox) {
        checkbox.addEventListener('change', updateSelectionState);
    });

    getRows().forEach(function (row) {
        row.addEventListener('click', function (event) {
            if (isInteractiveTarget(event.target)) {
                return;
            }
            var editUrl = row.getAttribute('data-edit-url');
            if (editUrl) {
                window.location.href = editUrl;
            }
        });
    });

    if (bulkAction) {
        bulkAction.addEventListener('change', syncBulkCategoryVisibility);
    }

    if (bulkCategory) {
        bulkCategory.addEventListener('change', function () {
            syncBulkSubmitState();
        });
    }

    if (bulkDelete) {
        bulkDelete.addEventListener('click', function () {
            if (!bulkAction || bulkDelete.disabled) {
                return;
            }
            bulkAction.value = bulkDelete.getAttribute('data-bulk-action') || 'trash';
            syncBulkCategoryVisibility();
            if (bulkForm) {
                bulkForm.requestSubmit();
            }
        });
    }

    if (bulkCancel) {
        bulkCancel.addEventListener('click', function () {
            getRowCheckboxes().forEach(function (checkbox) {
                checkbox.checked = false;
            });
            if (bulkAction) {
                bulkAction.value = '';
            }
            syncBulkCategoryVisibility();
            updateSelectionState();
        });
    }

    if (bulkForm) {
        bulkForm.addEventListener('submit', function (event) {
            var selectedCheckboxes = getRowCheckboxes().filter(function (checkbox) {
                return checkbox.checked;
            });

            if (!bulkAction || bulkAction.value === '') {
                event.preventDefault();
                if (bulkAction) {
                    bulkAction.focus();
                }
                return;
            }

            if (selectedCheckboxes.length === 0) {
                event.preventDefault();
                return;
            }

            if (bulkAction.value === 'set_category' && bulkCategory && bulkCategory.value === '0') {
                event.preventDefault();
                bulkCategory.focus();
                return;
            }

            if (bulkAction.value === 'delete' || bulkAction.value === 'trash' || bulkAction.value === 'delete_permanently') {
                if (bulkForm.dataset.bulkDeleteConfirmed === '1') {
                    bulkForm.dataset.bulkDeleteConfirmed = '0';
                    return;
                }
                var isPermanent = bulkAction.value === 'delete_permanently';
                var deleteMessage = (isPermanent ? trashTexts.deleteMessage : trashTexts.moveMessage).replace('%d', String(selectedCheckboxes.length));

                event.preventDefault();
                if (typeof cmsConfirm === 'function') {
                    cmsConfirm({
                        title: isPermanent ? trashTexts.deleteTitle : trashTexts.moveTitle,
                        message: deleteMessage,
                        confirmText: isPermanent ? trashTexts.deletePermanently : trashTexts.move,
                        confirmClass: 'btn-danger',
                        onConfirm: function () {
                            bulkForm.dataset.bulkDeleteConfirmed = '1';
                            cmsSubmitFormSafely(bulkForm);
                        }
                    });
                    return;
                }
                if (window.confirm(deleteMessage)) {
                    bulkForm.dataset.bulkDeleteConfirmed = '1';
                    cmsSubmitFormSafely(bulkForm);
                }
            }
        });
    }

    syncBulkCategoryVisibility();
    updateSelectionState();
});
</script>

