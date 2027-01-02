<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Posts – Listenansicht
 *
 * Erwartet: $data (aus PostsModule::getListData())
 *           $alert (Session-Alert)
 */

$posts      = is_array($data['posts'] ?? null) ? $data['posts'] : [];
$categories = is_array($data['categories'] ?? null) ? $data['categories'] : [];
$counts     = is_array($data['counts'] ?? null) ? $data['counts'] : [];
$filter     = (string)($data['filter'] ?? '');
$catFilter  = (int)($data['catFilter'] ?? 0);
$accessFilter = (string) ($data['accessFilter'] ?? '');
$accessOptions = (array) ($data['accessOptions'] ?? []);
$accessLabels = (array) ($data['access'] ?? []);
$search     = (string)($data['search'] ?? '');
$sponsoredFilter = !empty($data['sponsoredFilter']);
$trashData  = is_array($data['trash'] ?? null) ? $data['trash'] : [];
$isTrashView = !empty($trashData['is_view']);
$trashCount = (int)($counts['trash'] ?? 0);
$listStatusValue = $filter;
$statusLabels = [
    'published' => ['Veröffentlicht', 'bg-green-lt text-green'],
    'scheduled' => ['Geplant', 'bg-azure-lt text-azure'],
    'pending'   => ['Zur Prüfung', 'bg-orange-lt text-orange'],
    'draft'     => ['Entwurf', 'bg-yellow-lt text-yellow'],
    'private'   => ['Privat', 'bg-purple-lt text-purple'],
    'trash'     => [\CMS\Services\Trash\TrashSupport::t('trash.list.status_label'), 'bg-red-lt text-red'],
];
$tt = static fn (string $key, string|int ...$args): string => htmlspecialchars(\CMS\Services\Trash\TrashSupport::t($key, ...$args), ENT_QUOTES, 'UTF-8');
$pagination = is_array($data['pagination'] ?? null) ? $data['pagination'] : ['page' => 1, 'pages' => 1, 'per_page' => count($posts), 'total' => count($posts)];
// Audit 4.3.6 (PERF-13): Zeilensymbole aus dem Sprite der Seite statt je Zeile als Inline-SVG.
$editorActions = \CMS\Services\Content\Access\EditorActions::anywhere('post');
$rowIcon = static fn (string $name): string => \CMS\Services\AdminListIcons::icon($name);
?>

<?php
$postsHasActiveFilters = ($filter !== '') || ($catFilter > 0) || ($search !== '') || $sponsoredFilter || $accessFilter !== '';
$postsAuthorKeys = [];
foreach ($posts as $postAuthorRow) {
    $postAuthorKey = strtolower(trim((string)($postAuthorRow['author'] ?? '')));
    if ($postAuthorKey !== '') {
        $postsAuthorKeys[$postAuthorKey] = true;
    }
}
$postsHasMultipleAuthors = count($postsAuthorKeys) > 1;
/** @var \CMS\Services\AdminLists\ListState $listState */
$listState = $data['listState'];
$showAuthor = $listState->shows('author', $postsHasMultipleAuthors);
$extraColumns = $listState->extraColumns(array_column($posts, 'id'));
?>

<div class="page-header d-print-none">
    <div class="container-xl">
        <div class="content-listing-header">
            <div>
                <div class="page-pretitle">Seiten &amp; Beiträge</div>
                <h1 class="page-title mb-1">Beiträge</h1>
                <div class="content-listing-header__meta">
                    <span><?php echo (int)($counts['total'] ?? 0); ?> Einträge</span>
                    <span>Veröffentlicht: <?php echo (int)($counts['published'] ?? 0); ?></span>
                    <span>Geplant: <?php echo (int)($counts['scheduled'] ?? 0); ?></span>
                    <span><a href="/admin/posts?status=pending" class="<?php echo $filter === 'pending' ? 'fw-semibold' : 'text-reset'; ?>">Zur Prüfung: <?php echo (int)($counts['pending'] ?? 0); ?></a></span>
                    <span>Entwurf: <?php echo (int)($counts['drafts'] ?? 0); ?></span>
                    <span>Privat: <?php echo (int)($counts['private'] ?? 0); ?></span>
                    <span><a href="/admin/posts?status=trash" class="<?php echo $isTrashView ? 'fw-semibold' : 'text-reset'; ?>"><?php echo $tt('trash.list.status_label'); ?>: <?php echo $trashCount; ?></a></span>
                </div>
            </div>
            <?php if ($editorActions['create']): ?>
            <a href="/admin/posts?action=edit" class="btn btn-primary">
                <svg xmlns="http://www.w3.org/2000/svg" class="icon icon-tabler" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 5l0 14"/><path d="M5 12l14 0"/></svg>
                Neuer Beitrag
            </a>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php echo \CMS\Services\AdminListIcons::sprite(!\CMS\Services\AdminMenu\DelegatedAdminAccess::isEditor() ? ['edit', 'trash', 'trash-x', 'restore'] : ['edit', 'eye', 'trash', 'trash-x', 'restore']); ?>
        <?php /* Audit 4.3.6 (PERF-03): ein Formular für die Zeilenaktionen; die Schaltflächen tragen Aktion und ID als data-Attribute. */ ?>
        <form method="post" action="/admin/posts" id="postsRowActionForm" class="d-none">
            <?= $listState->returnField() ?>

            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="">
            <input type="hidden" name="id" value="">
            <input type="hidden" name="list_status" value="<?php echo htmlspecialchars($listStatusValue, ENT_QUOTES, 'UTF-8'); ?>">
        </form>

        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-3'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>

        <?php if ($isTrashView && is_array($trashData['confirmation'] ?? null)): ?>
            <?php
            $trashConfirmation = $trashData['confirmation'];
            $trashConfirmationForm = [
                'action' => '/admin/posts',
                'csrf_token' => (string) $csrfToken,
                'fields' => ['action' => 'bulk', 'bulk_action' => 'delete_permanently', 'list_status' => 'trash'],
                'id_field' => 'ids[]',
                'dismiss_url' => '/admin/posts?status=trash',
            ];
            require __DIR__ . '/../partials/trash-confirmation.php';
            ?>
        <?php endif; ?>

        <div class="card content-listing-card">
            <div class="card-header content-listing-toolbar">
                <div class="content-listing-toolbar__label">Filter &amp; Suche</div>
                <form method="get" action="/admin/posts" id="postsFilterForm" class="content-listing-filters">
                    <?= $listState->hiddenFields(['status', 'category', 'sponsored', 'access', 'q']) ?>

                    <div class="content-listing-filters__group">
                        <label for="statusFilter" class="form-label mb-0 small text-secondary">Status</label>
                        <select class="form-select form-select-sm" id="statusFilter" name="status" data-cms-call="applyFilters" data-cms-call-on="change">
                            <option value="">Alle Status</option>
                            <option value="published" <?php if ($filter === 'published') echo 'selected'; ?>>Veröffentlicht</option>
                            <option value="scheduled" <?php if ($filter === 'scheduled') echo 'selected'; ?>>Geplant</option>
                            <option value="pending" <?php if ($filter === 'pending') echo 'selected'; ?>>Zur Prüfung</option>
                            <option value="draft" <?php if ($filter === 'draft') echo 'selected'; ?>>Entwurf</option>
                            <option value="private" <?php if ($filter === 'private') echo 'selected'; ?>>Privat</option>
                            <option value="trash" <?php if ($isTrashView) echo 'selected'; ?>><?php echo $tt('trash.list.filter_option', $trashCount); ?></option>
                        </select>
                    </div>
                    <div class="content-listing-filters__group">
                        <label for="categoryFilter" class="form-label mb-0 small text-secondary">Kategorie</label>
                        <select class="form-select form-select-sm" id="categoryFilter" name="category" data-cms-call="applyFilters" data-cms-call-on="change">
                            <option value="0">Alle Kategorien</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo (int)$cat['id']; ?>" <?php if ($catFilter === (int)$cat['id']) echo 'selected'; ?>>
                                    <?php echo htmlspecialchars((string) ($cat['option_label'] ?? $cat['name'] ?? '')); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="content-listing-filters__group">
                        <label for="sponsoredFilter" class="form-label mb-0 small text-secondary"><?php echo htmlspecialchars(__('posts.sponsored.list_filter'), ENT_QUOTES, 'UTF-8'); ?></label>
                        <select class="form-select form-select-sm" id="sponsoredFilter" name="sponsored" data-cms-call="applyFilters" data-cms-call-on="change">
                            <option value=""><?php echo htmlspecialchars(__('posts.sponsored.list_filter_all'), ENT_QUOTES, 'UTF-8'); ?></option>
                            <option value="1" <?php if ($sponsoredFilter) echo 'selected'; ?>><?php echo htmlspecialchars(__('posts.sponsored.list_filter_only'), ENT_QUOTES, 'UTF-8'); ?></option>
                        </select>
                    </div>
                    <?php if ($accessOptions !== []): ?>
                    <div class="content-listing-filters__group">
                        <label for="accessFilter" class="form-label mb-0 small text-secondary"><?php echo htmlspecialchars(\CMS\Services\Access\AccessText::get('list.filter'), ENT_QUOTES, 'UTF-8'); ?></label>
                        <select id="accessFilter" name="access" class="form-select form-select-sm" data-cms-call="applyFilters" data-cms-call-on="change">
                            <?php foreach ($accessOptions as $accessValue => $accessLabel): ?>
                                <option value="<?php echo htmlspecialchars((string) $accessValue, ENT_QUOTES, 'UTF-8'); ?>"<?php echo (string) $accessValue === $accessFilter ? ' selected' : ''; ?>><?php echo htmlspecialchars($accessLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="content-listing-filters__search">
                        <label for="searchInput" class="form-label mb-0 small text-secondary">Suche</label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text">
                                <svg xmlns="http://www.w3.org/2000/svg" class="icon icon-sm" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><circle cx="10" cy="10" r="7"/><path d="M21 21l-6 -6"/></svg>
                            </span>
                            <input type="text" class="form-control form-control-sm" id="searchInput" name="q" placeholder="Titel oder Slug suchen"
                                   value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>"
                                   data-cms-enter-call="applyFilters">
                            <button type="submit" class="btn btn-outline-secondary">Suchen</button>
                        </div>
                    </div>
                    <div class="content-listing-filters__actions">
                        <?php if ($postsHasActiveFilters): ?>
                            <a href="<?= htmlspecialchars($listState->url(['view' => 0]), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-sm btn-outline-secondary">Filter zurücksetzen</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <?php if ($isTrashView): ?>
                <?php
                $trashBar = [
                    'count' => $trashCount,
                    'retention_days' => (int)($trashData['retention_days'] ?? 0),
                    'form_action' => '/admin/posts',
                    'csrf_token' => (string) $csrfToken,
                    'fields' => ['action' => 'empty_trash'],
                    'can_empty' => $editorActions['delete'],
                    'central_link' => \CMS\Services\Trash\TrashService::getInstance()->canManage() && \CMS\Services\AdminMenu\CommandCatalog::canOpen('/admin/trash'),
                ];
                require __DIR__ . '/../partials/trash-list-bar.php';
                ?>
            <?php endif; ?>

            <div class="card-body py-2 d-none content-listing-bulkbar" id="bulkBarPosts">
                <form method="post" action="/admin/posts" id="bulkFormPosts" class="d-flex flex-wrap align-items-center gap-2">
                    <?= $listState->returnField() ?>

                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <input type="hidden" name="action" value="bulk">
                    <input type="hidden" name="list_status" value="<?php echo htmlspecialchars($listStatusValue, ENT_QUOTES, 'UTF-8'); ?>">
                    <span class="text-secondary"><strong id="selectedCountPosts">0</strong> ausgewählt</span>
                    <?php if ($isTrashView): ?>
                    <label for="bulkActionPosts" class="form-label mb-0 small text-secondary"><?php echo $tt('trash.list.bulk_label'); ?></label>
                    <select name="bulk_action" id="bulkActionPosts" class="form-select form-select-sm w-auto">
                        <option value=""><?php echo $tt('trash.list.bulk_placeholder'); ?></option>
                        <?php if ($editorActions['trash']): ?>
                        <option value="restore"><?php echo $tt('trash.action.restore'); ?></option>
                        <?php endif; ?>
                        <?php if ($editorActions['delete']): ?>
                        <option value="delete_permanently"><?php echo $tt('trash.action.delete_permanently'); ?></option>
                        <?php endif; ?>
                    </select>
                    <button type="submit" id="bulkSubmitPosts" class="btn btn-sm btn-primary" disabled>Anwenden</button>
                    <?php if ($editorActions['delete']): ?>
                    <button type="button" id="bulkDeletePosts" class="btn btn-sm btn-danger" data-bulk-action="delete_permanently"><?php echo $tt('trash.action.delete_permanently'); ?></button>
                    <?php endif; ?>
                    <?php else: ?>
                    <label for="bulkActionPosts" class="form-label mb-0 small text-secondary">Status ändern</label>
                    <select name="bulk_action" id="bulkActionPosts" class="form-select form-select-sm w-auto">
                        <option value="">Status wählen…</option>
                        <?php if ($editorActions['publish']): ?>
                        <option value="publish">Veröffentlichen</option>
                        <?php endif; ?>
                        <?php if ($editorActions['edit']): ?>
                        <option value="draft">Als Entwurf setzen</option>
                        <?php endif; ?>
                        <?php if ($editorActions['category']): ?>
                        <option value="set_category">Kategorie(n) setzen</option>
                        <?php endif; ?>
                        <?php if ($editorActions['category']): ?>
                        <option value="clear_category">Kategorie entfernen</option>
                        <?php endif; ?>
                        <?php if ($editorActions['byline']): ?>
                        <option value="set_author_display_name">Autoren-Anzeigenamen setzen</option>
                        <?php endif; ?>
                        <?php if ($editorActions['byline']): ?>
                        <option value="clear_author_display_name">Autoren-Anzeigenamen zurücksetzen</option>
                        <?php endif; ?>
                        <?php if (\CMS\Services\Access\AccessBulk::isOffered()): ?>
                            <option value="set_access"><?php echo htmlspecialchars(\CMS\Services\Access\AccessText::get('bulk.action'), ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endif; ?>
                        <?php if (\CMS\Services\Content\Releases\ReleaseService::isOffered()): ?>
                            <option value="add_to_release"><?php echo htmlspecialchars(\CMS\Services\Content\Releases\ReleaseService::text('add_to'), ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endif; ?>
                        <?php if ($editorActions['trash']): ?>
                        <option value="trash"><?php echo $tt('trash.action.move'); ?></option>
                        <?php endif; ?>
                    </select>
                    <select name="bulk_category_ids[]" id="bulkCategoryPosts" class="form-select form-select-sm w-auto d-none" multiple size="6" aria-label="Bulk-Kategorien auswählen">
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?php echo (int) ($cat['id'] ?? 0); ?>"><?php echo htmlspecialchars((string) ($cat['option_label'] ?? $cat['name'] ?? '')); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="text"
                           name="bulk_author_display_name"
                           id="bulkAuthorDisplayNamePosts" aria-label="Neuer Anzeigename für ausgewählte Beiträge"
                           class="form-control form-control-sm w-auto d-none"
                           maxlength="150"
                           placeholder="Neuer Anzeigename für ausgewählte Beiträge">
                    <button type="submit" id="bulkSubmitPosts" class="btn btn-sm btn-primary" disabled>Anwenden</button>
                    <?php if ($editorActions['trash']): ?>
                    <button type="button" id="bulkDeletePosts" class="btn btn-sm btn-danger" data-bulk-action="trash"><?php echo $tt('trash.action.move'); ?></button>
                    <?php endif; ?>
                    <?php endif; ?>
                    <button type="button" id="bulkCancelPosts" class="btn btn-sm btn-link p-0 text-decoration-none">Abbrechen</button>
                </form>
            </div>

            <?php
            $listColumnLabels = ['slug' => 'Slug', 'category' => 'Kategorie', 'status' => 'Status', 'author' => 'Autor', 'updated' => 'Aktualisiert'];
            $listSortLabels = ['created' => 'Angelegt', 'updated' => 'Aktualisiert', 'title' => 'Titel', 'status' => 'Status'];
            $listDefaultColumns = $postsHasMultipleAuthors ? $listState->list->columns : ['slug', 'category', 'status', 'updated'];
            require __DIR__ . '/../partials/list-views.php';
            ?>

            <div class="table-responsive">
                <table class="table table-vcenter card-table content-listing-table js-content-listing-table" id="postsListingTable">
                    <thead>
                        <tr>
                            <th class="w-1">
                                <?php if (array_any(['edit', 'publish', 'trash', 'delete'], static fn (string $action): bool => $editorActions[$action])): ?>
                                <input class="form-check-input" type="checkbox" id="postsSelectAll" aria-label="Alle Beiträge auswählen">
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
                    <?php if (empty($posts)): ?>
                        <?php
                        $emptyStateColspan = 3 + count(array_filter(['slug', 'category', 'status', 'updated'], $listState->shows(...))) + (int) $showAuthor + count($extraColumns);
                        $emptyStateMessage = $isTrashView && $search === '' ? \CMS\Services\Trash\TrashSupport::t('trash.list.empty') : 'Keine Beiträge gefunden.';
                        $emptyStateSubtitle = $isTrashView && $search === '' ? \CMS\Services\Trash\TrashSupport::t('trash.list.empty_hint') : 'Prüfen Sie Filter oder Suche – die serverseitige Liste liefert aktuell keine Einträge.';
                        $emptyStateIcon = 'file-text';
                        require __DIR__ . '/../partials/empty-table-row.php';
                        ?>
                    <?php else: ?>
                        <?php foreach ($posts as $post): ?>
                            <?php
                            $postId = (int)($post['id'] ?? 0);
                            $postTitle = trim((string)($post['title'] ?? $post['title_en'] ?? ''));
                            $postSlug = trim((string)($post['slug'] ?? $post['slug_en'] ?? ''));
                            $postSlugEn = trim((string)($post['slug_en'] ?? ''));
                            $postStatus = (string)($post['status'] ?? 'draft');
                            $publishedAt = trim((string)($post['published_at'] ?? ''));
                            if ($postStatus === 'published' && $publishedAt !== '') {
                                $publishedTimestamp = strtotime($publishedAt);
                                if ($publishedTimestamp !== false && $publishedTimestamp > time()) {
                                    $postStatus = 'scheduled';
                                }
                            }
                            [$postStatusLabel, $postStatusClass] = $statusLabels[$postStatus] ?? [$postStatus, 'bg-secondary-lt text-secondary'];
                            $postCategory = trim((string)($post['category_name'] ?? ''));
                            $postAuthor = trim((string)($post['author'] ?? ''));
                            $postUpdatedAt = trim((string)($post['updated_at'] ?? $post['created_at'] ?? ''));
                            $postUpdatedAtLabel = $postUpdatedAt;
                            if ($postUpdatedAt !== '') {
                                $postUpdatedTimestamp = strtotime($postUpdatedAt);
                                if ($postUpdatedTimestamp !== false) {
                                    $postUpdatedAtLabel = date('d.m.Y · H:i', $postUpdatedTimestamp);
                                }
                            }
                            $postPreviousStatus = (string)($post['previous_status'] ?? '');
                            $postTrashedBy = trim((string)($post['trashed_by_name'] ?? ''));
                            if ($isTrashView) {
                                $postTrashedAt = trim((string)($post['trashed_at'] ?? ''));
                                $postTrashedTimestamp = $postTrashedAt !== '' ? strtotime($postTrashedAt) : false;
                                $postUpdatedAtLabel = $postTrashedTimestamp !== false ? date('d.m.Y · H:i', $postTrashedTimestamp) : '';
                            }
                            $postHasEnglishVariant = $postSlugEn !== '' && $postSlugEn !== $postSlug;
                            $postAuthorEmail = filter_var($postAuthor, FILTER_VALIDATE_EMAIL) ? $postAuthor : '';
                            $postAuthorLabel = $postAuthorEmail !== '' ? explode('@', $postAuthorEmail)[0] : $postAuthor;
                            $postAuthorForInitials = trim((string)$postAuthorLabel) !== '' ? (string)$postAuthorLabel : 'N A';
                            $postAuthorParts = preg_split('/\s+/', trim($postAuthorForInitials)) ?: [];
                            $postAuthorInitials = '';
                            foreach ($postAuthorParts as $postAuthorPart) {
                                if ($postAuthorPart !== '') {
                                    $postAuthorInitials .= strtoupper(substr($postAuthorPart, 0, 1));
                                }
                                if (strlen($postAuthorInitials) >= 2) {
                                    break;
                                }
                            }
                            if ($postAuthorInitials === '') {
                                $postAuthorInitials = strtoupper(substr($postAuthorForInitials, 0, 2));
                            }
                            $postAuthorSeed = strtolower(trim((string)($postAuthorEmail !== '' ? $postAuthorEmail : $postAuthor)));
                            $postAuthorHue = abs((int)crc32($postAuthorSeed !== '' ? $postAuthorSeed : 'na')) % 360;
                            ?>
                            <?php $rowActions = \CMS\Services\Content\Access\EditorActions::forRow('post', $post); ?>
                            <tr class="content-listing-table__row"
                                <?php if (!$isTrashView && $rowActions['edit']): ?>data-edit-url="/admin/posts?action=edit&id=<?php echo $postId; ?>"<?php endif; ?>>
                                <td>
                                    <?php if (in_array(true, array_slice($rowActions, 1), true)): ?>
                                    <input class="form-check-input" type="checkbox" name="ids[]" value="<?php echo $postId; ?>" form="bulkFormPosts" aria-label="Beitrag #<?php echo $postId; ?> auswählen">
                                    <?php endif; ?>
                                </td>
                                <td class="content-listing-table__title-cell">
                                    <?php if ($isTrashView): ?>
                                        <span class="fw-medium"><?php echo htmlspecialchars($postTitle !== '' ? $postTitle : 'Ohne Titel', ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php elseif (!$rowActions['edit']): ?>
                                        <a href="<?php echo htmlspecialchars(\CMS\Services\Content\Access\EditorActions::viewUrl('post', $postId), ENT_QUOTES, 'UTF-8'); ?>" class="text-reset fw-medium"><?php echo htmlspecialchars($postTitle !== '' ? $postTitle : 'Ohne Titel', ENT_QUOTES, 'UTF-8'); ?></a>
                                    <?php else: ?>
                                    <a href="/admin/posts?action=edit&id=<?php echo $postId; ?>" class="text-reset fw-medium">
                                        <?php echo htmlspecialchars($postTitle !== '' ? $postTitle : 'Ohne Titel', ENT_QUOTES, 'UTF-8'); ?>
                                    </a>
                                    <?php endif; ?>
                                    <span class="content-listing-id-badge">#<?php echo $postId; ?></span>
                                    <?php if (!empty($post['is_sponsored'])): ?>
                                        <span class="badge bg-orange-lt text-orange ms-2"><?php echo htmlspecialchars(__('posts.sponsored.list_badge'), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                    <?php if ($postHasEnglishVariant): ?>
                                        <span class="badge bg-secondary-lt ms-2">EN</span>
                                    <?php endif; ?>
                                    <?php if (isset($data['editors'][$postId])): ?>
                                        <span class="badge bg-yellow-lt ms-2"><?php echo htmlspecialchars((string) $data['editors'][$postId], ENT_QUOTES, 'UTF-8'); ?> bearbeitet gerade</span>
                                    <?php endif; ?>
                                    <?php if (!$rowActions['edit'] && !$isTrashView): ?>
                                        <?php $editRefusal = ['type' => 'post', 'row' => $post, 'title' => $postTitle !== '' ? $postTitle : '#' . $postId]; require __DIR__ . '/../partials/edit-refusal.php'; ?>
                                    <?php endif; ?>
                                </td>
                                <?php if ($listState->shows('slug')): ?>
                                <td class="text-secondary content-listing-table__slug-cell">
                                    /blog/<?php echo htmlspecialchars($postSlug, ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if ($postHasEnglishVariant): ?>
                                        <div class="small mt-1">/en/blog/<?php echo htmlspecialchars($postSlugEn, ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <?php if ($listState->shows('category')): ?>
                                <td>
                                    <?php if ($postCategory !== ''): ?>
                                        <span class="badge bg-azure-lt"><?php echo htmlspecialchars($postCategory, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php else: ?>
                                        <span class="text-secondary">–</span>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <?php if ($listState->shows('status')): ?>
                                <td>
                                    <span class="badge <?php echo htmlspecialchars($postStatusClass, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($postStatusLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php if (isset($data['drafts'][$postId]) || !empty($post['in_review'])): ?>
                                        <span class="badge bg-purple-lt text-purple"><?php echo htmlspecialchars(__(!empty($post['in_review']) ? 'content_drafts.badge_review' : 'content_drafts.badge'), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                    <?php if (isset($accessLabels[$postId])): ?>
                                        <div class="small text-secondary mt-1"><?php echo htmlspecialchars($accessLabels[$postId], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php endif; ?>
                                    <?php if ($isTrashView && isset($statusLabels[$postPreviousStatus])): ?>
                                        <div class="small text-secondary mt-1"><?php echo $tt('trash.list.previous_status', $statusLabels[$postPreviousStatus][0]); ?></div>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <?php if ($showAuthor): ?>
                                    <td>
                                        <div class="content-listing-author">
                                            <span class="content-listing-author__avatar"
                                                  style="background-color:hsl(<?php echo $postAuthorHue; ?> 45% 32%);"
                                                  title="<?php echo htmlspecialchars($postAuthorEmail !== '' ? $postAuthorEmail : $postAuthor, ENT_QUOTES, 'UTF-8'); ?>">
                                                <?php echo htmlspecialchars($postAuthorInitials !== '' ? $postAuthorInitials : 'NA', ENT_QUOTES, 'UTF-8'); ?>
                                            </span>
                                            <span class="content-listing-author__name"><?php echo htmlspecialchars($postAuthorLabel !== '' ? $postAuthorLabel : '–', ENT_QUOTES, 'UTF-8'); ?></span>
                                        </div>
                                    </td>
                                <?php endif; ?>
                                <?php if ($listState->shows('updated')): ?>
                                <td class="text-secondary">
                                    <?php echo htmlspecialchars($postUpdatedAtLabel !== '' ? $postUpdatedAtLabel : '–', ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if ($isTrashView && $postTrashedBy !== ''): ?>
                                        <div class="small"><?php echo $tt('trash.list.trashed_by', $postTrashedBy); ?></div>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <?= $listState::extraCells($extraColumns, $postId) ?>

                                <td class="table-actions content-listing-table__actions-cell">
                                    <div class="table-row-actions table-row-actions--icons">
                                        <?php if ($isTrashView): ?>
<?php if ($rowActions['trash']): ?>
<button type="button" form="postsRowActionForm" class="btn btn-outline-success btn-sm btn-icon js-row-action" data-row-action="restore" data-row-id="<?php echo $postId; ?>" aria-label="<?php echo $tt('trash.action.restore'); ?>" title="<?php echo $tt('trash.action.restore'); ?>"><?php echo $rowIcon('restore'); ?></button>
<?php endif; ?>
<?php if ($rowActions['delete']): ?>
<button type="button" form="postsRowActionForm" class="btn btn-ghost-danger btn-sm btn-icon content-listing-delete-action js-row-action" data-row-action="delete_permanently" data-row-id="<?php echo $postId; ?>" aria-label="<?php echo $tt('trash.action.delete_permanently'); ?>" title="<?php echo $tt('trash.action.delete_permanently'); ?>" data-cms-confirm-modal data-cms-confirm-title="<?php echo $tt('trash.confirm.delete_title'); ?>" data-cms-confirm-message="<?php echo $tt('trash.confirm.delete_message'); ?>" data-cms-confirm-text="<?php echo $tt('trash.action.delete_permanently'); ?>" data-cms-confirm-class="btn-danger"><?php echo $rowIcon('trash-x'); ?></button>
<?php endif; ?>
                                        <?php else: ?>
<?php if ($rowActions['edit']): ?>
<a href="/admin/posts?action=edit&id=<?php echo $postId; ?>" class="btn btn-outline-primary btn-sm btn-icon js-row-action" aria-label="Beitrag bearbeiten" title="Bearbeiten"><?php echo $rowIcon('edit'); ?></a>
<?php else: ?>
<a href="<?php echo htmlspecialchars(\CMS\Services\Content\Access\EditorActions::viewUrl('post', $postId), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm btn-icon js-row-action" aria-label="<?php echo htmlspecialchars(__('content_editors.view') . ' #' . $postId, ENT_QUOTES, 'UTF-8'); ?>" title="<?php echo htmlspecialchars(__('content_editors.view'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $rowIcon('eye'); ?></a>
<?php endif; ?>
<?php if ($rowActions['trash']): ?>
<button type="button" form="postsRowActionForm" class="btn btn-ghost-danger btn-sm btn-icon content-listing-delete-action js-row-action" data-row-action="trash" data-row-id="<?php echo $postId; ?>" aria-label="<?php echo $tt('trash.action.move'); ?>" title="<?php echo $tt('trash.action.move'); ?>" data-cms-confirm-modal data-cms-confirm-title="<?php echo $tt('trash.confirm.move_title'); ?>" data-cms-confirm-message="<?php echo $tt('trash.confirm.move_message'); ?>" data-cms-confirm-text="<?php echo $tt('trash.action.move'); ?>" data-cms-confirm-class="btn-danger"><?php echo $rowIcon('trash'); ?></button>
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
            $listPaginationUrl = '/admin/posts';
            $listPaginationQuery = $listState->paginationQuery();
            $listPaginationDefaultSize = $listState->defaultPerPage();
            $listPaginationSizes = \CMS\Http\ListPagination::PAGE_SIZES;
            $listPaginationLabel = 'Beiträgen';
            require __DIR__ . '/../partials/list-pagination.php';
            ?>
        </div>

    </div>
</div>

<script <?= \CMS\Security::instance()->nonceAttr() ?>>

function applyFilters() {
    cmsSubmitFormSafely(document.getElementById('postsFilterForm'));
}

// Ohne Ansicht stehen nur gesetzte Filter in der Adresse; mit Ansicht heißt ein leerer Wert „ohne diesen Filter“.
document.getElementById('postsFilterForm').addEventListener('formdata', function (event) {
    if (!event.formData.has('view')) {
        Array.from(event.formData.entries()).forEach(function (entry) {
            if (entry[1] === '' || (entry[0] === 'category' && entry[1] === '0')) {
                event.formData.delete(entry[0]);
            }
        });
    }
});

(function() {
    var trashTexts = <?php echo json_encode([
        'move' => \CMS\Services\Trash\TrashSupport::t('trash.action.move'),
        'restore' => \CMS\Services\Trash\TrashSupport::t('trash.action.restore'),
        'deletePermanently' => \CMS\Services\Trash\TrashSupport::t('trash.action.delete_permanently'),
        'moveTitle' => \CMS\Services\Trash\TrashSupport::t('trash.confirm.bulk_move_title'),
        'moveMessage' => \CMS\Services\Trash\TrashSupport::t('trash.confirm.bulk_move_message'),
        'deleteTitle' => \CMS\Services\Trash\TrashSupport::t('trash.confirm.bulk_delete_title'),
        'deleteMessage' => \CMS\Services\Trash\TrashSupport::t('trash.confirm.bulk_delete_message'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
    var bulkForm = document.getElementById('bulkFormPosts');
    var bulkBar = document.getElementById('bulkBarPosts');
    var countEl = document.getElementById('selectedCountPosts');
    var bulkActionSelect = bulkForm ? bulkForm.querySelector('[name="bulk_action"]') : null;
    var bulkAuthorDisplayName = document.getElementById('bulkAuthorDisplayNamePosts');
    var bulkCategorySelect = document.getElementById('bulkCategoryPosts');
    var bulkSubmit = document.getElementById('bulkSubmitPosts');
    var bulkDelete = document.getElementById('bulkDeletePosts');
    var bulkCancel = document.getElementById('bulkCancelPosts');
    var selectAll = document.getElementById('postsSelectAll');
    var table = document.getElementById('postsListingTable');
    var rowActionForm = document.getElementById('postsRowActionForm');

    if (!bulkForm || !bulkBar || !countEl) {
        return;
    }

    function bulkSubmitMeta(action) {
        switch (action) {
            case 'publish':
                return { text: 'Beiträge veröffentlichen', className: 'btn btn-sm btn-primary' };
            case 'add_to_release':
                return { text: 'Paket wählen', className: 'btn btn-sm btn-primary' };
            case 'draft':
                return { text: 'Als Entwurf setzen', className: 'btn btn-sm btn-warning' };
            case 'set_category':
                return { text: 'Kategorien setzen', className: 'btn btn-sm btn-primary' };
            case 'clear_category':
                return { text: 'Kategorien entfernen', className: 'btn btn-sm btn-outline-secondary' };
            case 'set_author_display_name':
                return { text: 'Autorenname setzen', className: 'btn btn-sm btn-primary' };
            case 'clear_author_display_name':
                return { text: 'Autorenname zurücksetzen', className: 'btn btn-sm btn-outline-secondary' };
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
    document.addEventListener('click', function(event) {
        var trigger = event.target instanceof Element ? event.target.closest('[data-row-action][form="postsRowActionForm"]') : null;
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

    function updateBulkActionUi() {
        if (!bulkActionSelect || !bulkAuthorDisplayName || !bulkCategorySelect) {
            updateBulkSubmitState();
            return;
        }

        var requiresName = bulkActionSelect.value === 'set_author_display_name';
        var requiresCategory = bulkActionSelect.value === 'set_category';
        bulkAuthorDisplayName.classList.toggle('d-none', !requiresName);
        bulkAuthorDisplayName.required = requiresName;
        bulkCategorySelect.classList.toggle('d-none', !requiresCategory);

        if (!requiresName) {
            bulkAuthorDisplayName.value = '';
        }
        if (!requiresCategory) {
            Array.prototype.forEach.call(bulkCategorySelect.options, function(option) {
                option.selected = false;
            });
        }

        updateBulkSubmitState();
    }

    function getRowCheckboxes() {
        return Array.prototype.slice.call(document.querySelectorAll('input[name="ids[]"][form="bulkFormPosts"]'));
    }

    function updateBulkState() {
        var rowCheckboxes = getRowCheckboxes();
        var checkedCount = rowCheckboxes.filter(function(checkbox) { return checkbox.checked; }).length;

        countEl.textContent = String(checkedCount);
        bulkBar.classList.toggle('d-none', checkedCount === 0);
        updateBulkSubmitState();

        if (selectAll) {
            selectAll.checked = rowCheckboxes.length > 0 && checkedCount === rowCheckboxes.length;
            selectAll.indeterminate = checkedCount > 0 && checkedCount < rowCheckboxes.length;
        }
    }

    function updateBulkSubmitState() {
        if (!bulkSubmit || !bulkActionSelect) {
            return;
        }

        var action = bulkActionSelect.value || '';
        var requiresName = action === 'set_author_display_name';
        var requiresCategory = action === 'set_category';
        var nameReady = !requiresName || (bulkAuthorDisplayName && bulkAuthorDisplayName.value.trim() !== '');
        var categoryReady = !requiresCategory || (bulkCategorySelect && bulkCategorySelect.selectedOptions.length > 0);
        var meta = bulkSubmitMeta(action);

        bulkSubmit.textContent = meta.text;
        bulkSubmit.className = meta.className;
        var selectedCount = getRowCheckboxes().filter(function(checkbox) { return checkbox.checked; }).length;
        bulkSubmit.disabled = selectedCount === 0 || action === '' || !nameReady || !categoryReady;
        if (bulkDelete) {
            bulkDelete.disabled = selectedCount === 0;
        }
    }

    if (selectAll) {
        selectAll.addEventListener('change', function() {
            getRowCheckboxes().forEach(function(checkbox) {
                checkbox.checked = selectAll.checked;
            });
            updateBulkState();
        });
    }

    getRowCheckboxes().forEach(function(checkbox) {
        checkbox.addEventListener('change', updateBulkState);
    });

    getRows().forEach(function(row) {
        row.addEventListener('click', function(event) {
            if (isInteractiveTarget(event.target)) {
                return;
            }
            var editUrl = row.getAttribute('data-edit-url');
            if (editUrl) {
                window.location.href = editUrl;
            }
        });
    });

    bulkForm.addEventListener('submit', function(event) {
        var checkedBoxes = getRowCheckboxes().filter(function(checkbox) { return checkbox.checked; });

        if (checkedBoxes.length === 0) {
            event.preventDefault();
            return;
        }

        if (bulkActionSelect && !bulkActionSelect.value) {
            event.preventDefault();
            bulkActionSelect.focus();
            return;
        }

        if (bulkActionSelect && bulkActionSelect.value === 'set_author_display_name' && bulkAuthorDisplayName && !bulkAuthorDisplayName.value.trim()) {
            event.preventDefault();
            bulkAuthorDisplayName.focus();
            return;
        }

        if (bulkActionSelect && bulkActionSelect.value === 'set_category' && bulkCategorySelect && bulkCategorySelect.selectedOptions.length === 0) {
            event.preventDefault();
            bulkCategorySelect.focus();
            return;
        }

        var confirmAction = bulkActionSelect ? bulkActionSelect.value : '';
        if (confirmAction === 'delete' || confirmAction === 'trash' || confirmAction === 'delete_permanently') {
            var isPermanent = confirmAction === 'delete_permanently';
            var deleteMessage = (isPermanent ? trashTexts.deleteMessage : trashTexts.moveMessage).replace('%d', String(checkedBoxes.length));

            if (bulkForm.dataset.bulkDeleteConfirmed === '1') {
                bulkForm.dataset.bulkDeleteConfirmed = '0';
                return;
            }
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
            return;
        }
    });

    if (bulkActionSelect) {
        bulkActionSelect.addEventListener('change', updateBulkActionUi);
    }
    if (bulkAuthorDisplayName) {
        bulkAuthorDisplayName.addEventListener('input', updateBulkSubmitState);
    }
    if (bulkCategorySelect) {
        bulkCategorySelect.addEventListener('change', updateBulkSubmitState);
    }

    if (bulkDelete) {
        bulkDelete.addEventListener('click', function() {
            if (!bulkActionSelect || bulkDelete.disabled) {
                return;
            }
            bulkActionSelect.value = bulkDelete.getAttribute('data-bulk-action') || 'trash';
            updateBulkActionUi();
            if (bulkForm) {
                bulkForm.requestSubmit();
            }
        });
    }

    if (bulkCancel) {
        bulkCancel.addEventListener('click', function() {
            getRowCheckboxes().forEach(function(checkbox) {
                checkbox.checked = false;
            });
            if (bulkActionSelect) {
                bulkActionSelect.value = '';
            }
            updateBulkActionUi();
            updateBulkState();
        });
    }

    updateBulkActionUi();
    updateBulkState();
})();
</script>
