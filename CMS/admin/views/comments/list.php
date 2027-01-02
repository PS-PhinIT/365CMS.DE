<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Comments – Listenansicht (Moderation)
 *
 * Erwartet: $data (aus CommentsModule::getListData())
 *           $alert, $csrfToken
 */

$comments = $data['comments'] ?? [];
$counts   = $data['counts'] ?? [];
$status   = $data['status'] ?? 'all';
$tabs = $data['tabs'] ?? [];
$summaryCards = is_array($data['summaryCards'] ?? null) ? $data['summaryCards'] : [];
$filters = is_array($data['filters'] ?? null) ? $data['filters'] : [];
$filterMeta = is_array($data['filterMeta'] ?? null) ? $data['filterMeta'] : [];
$activeFilters = array_values(array_filter((array) ($filterMeta['active_filters'] ?? []), static fn (mixed $entry): bool => is_array($entry)));
$contentView = (string) ($data['contentView'] ?? ($filters['content_view'] ?? 'excerpt'));
$showFullCommentContent = $contentView === 'full';
$canModerate = (bool)($data['canModerate'] ?? false);
$canDelete = (bool)($data['canDelete'] ?? false);
$canEdit = (bool)($data['canEdit'] ?? false);
$canBulkActions = $canModerate || $canDelete;
$showActionColumn = $canModerate || $canDelete || $canEdit;
$commentsBaseUrl = '/admin/comments';
/** @var \CMS\Services\AdminLists\ListState $listState */
$listState = $data['listState'];
$extraColumns = $listState->extraColumns(array_column($comments, 'id'));

// Audit 4.3.6 (PERF-13): Symbole einmal als Sprite, die Zeilen verweisen per <use> darauf (vorher je Aktion ein Inline-SVG).
$renderCommentIcon = static fn (string $icon, string $class = 'icon'): string => \CMS\Services\AdminListIcons::icon($icon === 'edit' ? 'pencil' : $icon, $class);
$pagination = is_array($data['pagination'] ?? null) ? $data['pagination'] : ['page' => 1, 'pages' => 1, 'per_page' => count($comments), 'total' => count($comments)];

$actionClass = static function (string $variant): string {
    return match ($variant) {
        'warning' => 'dropdown-item text-warning',
        'danger' => 'dropdown-item text-danger',
        default => 'dropdown-item',
    };
};
?>

<div class="page-header d-print-none">
    <div class="container-xl">
        <div class="content-listing-header">
            <div>
                <div class="page-pretitle">Seiten &amp; Beiträge</div>
                <h1 class="page-title mb-1">Kommentare</h1>
                <div class="content-listing-header__meta">
                    <span><?php echo (int) ($counts['all'] ?? 0); ?> gesamt</span>
                    <span><?php echo (int) ($counts['pending'] ?? 0); ?> offen</span>
                    <span><?php echo (int) ($counts['approved'] ?? 0); ?> freigegeben</span>
                    <span><?php echo (int) ($counts['spam'] ?? 0); ?> Spam</span>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php echo \CMS\Services\AdminListIcons::sprite(['pencil', 'check', 'alert', 'ban', 'trash', 'message', 'dots']); ?>
        <?php if ($showActionColumn): ?>
        <?php /* Audit 4.3.6 (PERF-03): ein Formular für alle Zeilenaktionen; Aktion, ID und Zielstatus kommen aus data-Attributen. */ ?>
        <form method="post" id="commentRowActionForm" class="d-none">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
            <input type="hidden" name="action" value="">
            <input type="hidden" name="id" value="">
            <input type="hidden" name="new_status" value="">
        </form>
        <?php endif; ?>

        <?php
        $alertData = $alert ?? [];
        $alertDismissible = true;
        $alertMarginClass = 'mb-3';
        require __DIR__ . '/../partials/flash-alert.php';
        ?>

        <div class="card content-listing-card">
            <div class="card-header content-listing-toolbar">
                <div class="content-listing-toolbar__label">Status</div>
                <ul class="nav nav-tabs card-header-tabs">
                    <?php foreach ($tabs as $tab): ?>
                        <?php
                        $tabStatus = (string)($tab['status'] ?? 'all');
                        $tabCount = (int)($tab['count'] ?? 0);
                        $tabUrl = $listState->url(['status' => $tabStatus === 'all' ? '' : $tabStatus]);
                        $tabBadgeClass = (string)($tab['badge_class'] ?? 'bg-secondary');
                        ?>
                        <li class="nav-item">
                            <a class="nav-link <?php echo $status === $tabStatus ? 'active' : ''; ?>"
                               href="<?php echo htmlspecialchars($tabUrl); ?>">
                                <?php echo htmlspecialchars((string)($tab['label'] ?? '')); ?>
                                <?php if ($tabCount > 0): ?>
                                    <span class="badge <?php echo htmlspecialchars($tabBadgeClass); ?> ms-1"><?php echo $tabCount; ?></span>
                                <?php endif; ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <?php if ($status === 'trash' && $canDelete): ?>
                <div class="card-body py-2 border-bottom d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div class="text-secondary small"><?php echo (int) ($counts['trash'] ?? 0); ?> Kommentar(e) im Papierkorb.</div>
                    <?php if ((int) ($counts['trash'] ?? 0) > 0): ?>
                        <form method="post"
                              action="<?php echo htmlspecialchars($commentsBaseUrl); ?>"
                              class="m-0"
                              id="emptyTrashForm"
                              data-confirm-title="Papierkorb leeren"
                              data-confirm-message="Alle Kommentare im Papierkorb endgültig löschen? Dies kann nicht rückgängig gemacht werden."
                              data-confirm-text="Papierkorb leeren"
                              data-confirm-class="btn-danger"
                              data-confirm-status-class="bg-danger">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                            <input type="hidden" name="action" value="empty_trash">
                            <input type="hidden" name="list_query" value="<?php echo htmlspecialchars((string) ($_SERVER['QUERY_STRING'] ?? ''), ENT_QUOTES); ?>">
                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                <?php echo $renderCommentIcon('trash', 'icon me-1'); ?>
                                Papierkorb leeren
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="card-body border-bottom">
                <div class="content-listing-toolbar__label">Filter &amp; Suche</div>
                <form method="get" action="<?php echo htmlspecialchars($commentsBaseUrl); ?>" class="content-listing-filters comments-listing-filters">
                    <div class="content-listing-filters__search">
                        <label for="comment-search" class="form-label mb-0 small text-secondary">Schnellsuche</label>
                        <input
                            type="search"
                            class="form-control form-control-sm"
                            id="comment-search"
                            name="q"
                            maxlength="80"
                            value="<?php echo htmlspecialchars((string) ($filters['query'] ?? ''), ENT_QUOTES); ?>"
                            placeholder="Autor, E-Mail, Kommentartext oder Beitrag suchen">
                    </div>
                    <div class="content-listing-filters__group">
                        <label for="comment-author-scope" class="form-label mb-0 small text-secondary">Autorentyp</label>
                        <select class="form-select form-select-sm" id="comment-author-scope" name="author_scope">
                            <?php foreach ((array) ($filterMeta['author_scope_options'] ?? []) as $scopeValue => $scopeLabel): ?>
                                <option value="<?php echo htmlspecialchars((string) $scopeValue, ENT_QUOTES); ?>" <?php echo ((string) ($filters['author_scope'] ?? 'all') === (string) $scopeValue) ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) $scopeLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="content-listing-filters__group">
                        <label for="comment-link-scope" class="form-label mb-0 small text-secondary">Beitragsbezug</label>
                        <select class="form-select form-select-sm" id="comment-link-scope" name="link_scope">
                            <?php foreach ((array) ($filterMeta['link_scope_options'] ?? []) as $scopeValue => $scopeLabel): ?>
                                <option value="<?php echo htmlspecialchars((string) $scopeValue, ENT_QUOTES); ?>" <?php echo ((string) ($filters['link_scope'] ?? 'all') === (string) $scopeValue) ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) $scopeLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="content-listing-filters__group">
                        <label for="comment-content-view" class="form-label mb-0 small text-secondary">Kommentarinhalt</label>
                        <select class="form-select form-select-sm" id="comment-content-view" name="content_view">
                            <?php foreach ((array) ($filterMeta['content_view_options'] ?? []) as $scopeValue => $scopeLabel): ?>
                                <option value="<?php echo htmlspecialchars((string) $scopeValue, ENT_QUOTES); ?>" <?php echo ($contentView === (string) $scopeValue) ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) $scopeLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="content-listing-filters__actions">
                        <?= $listState->hiddenFields(['q', 'author_scope', 'link_scope', 'content_view']) ?>

                        <button type="submit" class="btn btn-sm btn-primary">Filtern</button>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                        <?php if ($activeFilters !== []): ?>
                            <span class="text-secondary small"><?php echo (int) ($filterMeta['active_filter_count'] ?? count($activeFilters)); ?> aktive Filter:</span>
                            <?php foreach ($activeFilters as $activeFilter): ?>
                                <span class="badge bg-secondary-lt text-secondary-emphasis"><?php echo htmlspecialchars((string) ($activeFilter['label'] ?? 'Filter')); ?>: <?php echo htmlspecialchars((string) ($activeFilter['value'] ?? '')); ?></span>
                            <?php endforeach; ?>
                            <a class="btn btn-sm btn-outline-secondary" href="<?php echo htmlspecialchars($listState->url(['q' => '', 'author_scope' => '', 'link_scope' => '', 'content_view' => '']), ENT_QUOTES); ?>">Filter zurücksetzen</a>
                        <?php else: ?>
                            <span class="text-secondary small">Keine zusätzlichen Filter aktiv. Status-Tabs und Schnellfilter lassen sich kombinieren.</span>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <!-- Bulk-Aktionen -->
            <?php if ($canBulkActions): ?>
                <div class="card-body py-2 d-none content-listing-bulkbar content-listing-bulkbar-nojs" id="bulkBar">
                    <form method="post" id="bulkForm">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_confirmed" value="" autocomplete="off">
                        <input type="hidden" name="list_query" value="<?php echo htmlspecialchars((string) ($_SERVER['QUERY_STRING'] ?? ''), ENT_QUOTES); ?>">
                        <div class="d-flex align-items-center gap-2">
                            <span class="text-secondary content-listing-js-only"><strong id="selectedCount">0</strong> ausgewählt</span>
                            <label for="bulkActionComments" class="form-label mb-0 small text-secondary">Aktion</label>
                            <select name="bulk_action" id="bulkActionComments" class="form-select form-select-sm w-auto">
                                <option value="">Aktion wählen…</option>
                                <?php if ($canModerate): ?>
                                    <option value="approve">Freigeben</option>
                                    <option value="pending">Ausstehend</option>
                                    <option value="spam">Als Spam</option>
                                    <option value="trash">Papierkorb</option>
                                <?php endif; ?>
                                <?php if ($canDelete): ?>
                                    <option value="delete">Endgültig löschen</option>
                                <?php endif; ?>
                            </select>
                            <button type="submit" id="bulkSubmitComments" class="btn btn-sm btn-primary">Anwenden</button>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <?php
            $listColumnLabels = ['post' => 'Beitrag', 'status' => 'Status', 'date' => 'Datum'];
            $listSortLabels = ['date' => 'Datum'];
            require __DIR__ . '/../partials/list-views.php';
            ?>

            <!-- Tabelle -->
            <div class="table-responsive comments-table-responsive">
                <table class="table table-vcenter card-table content-listing-table">
                    <thead>
                        <tr>
                            <?php if ($canBulkActions): ?>
                                <th class="w-1"><input class="form-check-input content-listing-js-only" type="checkbox" id="selectAll" aria-label="Alle Kommentare auswählen"></th>
                            <?php endif; ?>
                            <th>Autor</th>
                            <th>Kommentar</th>
                            <?php foreach ($listColumnLabels as $listColumn => $listColumnLabel): ?>
                                <?= $listState->shows($listColumn) ? $listState->header($listColumn, $listColumnLabel) : '' ?>

                            <?php endforeach; ?>
                            <?= $listState::extraHeaders($extraColumns) ?>

                            <?php if ($showActionColumn): ?>
                                <th class="w-1"><span class="visually-hidden">Aktionen</span></th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($comments)): ?>
                        <?php
                        $emptyStateColspan = 2 + count(array_filter($listState->list->columns, $listState->shows(...))) + count($extraColumns) + ($canBulkActions ? 1 : 0) + ($showActionColumn ? 1 : 0);
                        $emptyStateMessage = 'Keine Kommentare in dieser Ansicht.';
                        $emptyStateSubtitle = 'Passen Sie den Statusfilter an oder warten Sie auf neue Moderationsfälle.';
                        $emptyStateIcon = 'comments';
                        require __DIR__ . '/../partials/empty-table-row.php';
                        ?>
                    <?php else: ?>
                        <?php foreach ($comments as $c): ?>
<?php
$cId = (int)($c['id'] ?? 0);
$cAuthor = (string)($c['author'] ?? '');
$cEmail = (string)($c['author_email'] ?? '');
$cStatus = (string)($c['status'] ?? '');
$cPostTitle = (string)($c['post_title'] ?? '');
$cPostUrl = (string)($c['post_url'] ?? '');
?>
<tr class="content-listing-table__row">
<?php if ($canBulkActions): ?><td><input class="form-check-input row-check" type="checkbox" name="ids[]" value="<?php echo $cId; ?>" form="bulkForm" aria-label="Kommentar #<?php echo $cId; ?> auswählen"></td><?php endif; ?>
<td><div class="d-flex align-items-center"><span class="avatar avatar-sm me-2"><?php echo htmlspecialchars((string)($c['author_initials'] ?? 'KO')); ?></span><div><div class="font-weight-medium"><?php echo htmlspecialchars($cAuthor); ?></div><div class="text-secondary small"><?php echo htmlspecialchars($cEmail); ?></div><div class="text-secondary small"><?php echo htmlspecialchars((string) ($c['author_scope_label'] ?? '')); ?></div></div></div></td>
<td><?php if ($showFullCommentContent): ?><div class="small text-wrap" style="max-width: 420px; white-space: pre-wrap; overflow-wrap: anywhere;"><?php echo nl2br(htmlspecialchars((string)($c['content'] ?? ''), ENT_QUOTES, 'UTF-8')); ?></div><?php else: ?><div class="text-truncate" style="max-width:300px;"><?php echo htmlspecialchars((string)($c['excerpt'] ?? '')); ?></div><?php endif; ?>
<?php if (!empty($c['is_edited'])): ?><div class="text-secondary small fst-italic mt-1">Bearbeitet vom Administrator<?php echo (string) ($c['formatted_edited_at'] ?? '') !== '' ? ' · ' . htmlspecialchars((string) $c['formatted_edited_at']) : ''; ?></div><?php endif; ?></td>
<?php if ($listState->shows('post')): ?>
<td><?php if ($cPostTitle && !empty($c['has_post_link'])): ?><a href="<?php echo htmlspecialchars($cPostUrl); ?>" class="text-reset" target="_blank" rel="noopener noreferrer"><?php echo htmlspecialchars($cPostTitle); ?></a><?php elseif ($cPostTitle): ?><span class="text-reset"><?php echo htmlspecialchars($cPostTitle); ?></span><?php else: ?><span class="text-secondary">–</span><?php endif; ?>
<?php if (empty($c['has_linked_post'])): ?><div class="text-warning small"><?php echo $cPostTitle ? 'Beitragsdatensatz fehlt' : 'verwaist'; ?></div><?php endif; ?></td>
<?php endif; ?>
<?php if ($listState->shows('status')): ?>
<td><span class="badge <?php echo htmlspecialchars((string)($c['status_badge'] ?? 'bg-secondary-lt')); ?>"><?php echo htmlspecialchars((string)($c['status_label'] ?? $cStatus)); ?></span></td>
<?php endif; ?>
<?php if ($listState->shows('date')): ?>
<td class="text-secondary"><?php echo htmlspecialchars((string)($c['formatted_date'] ?? '–')); ?></td>
<?php endif; ?>
<?= $listState::extraCells($extraColumns, $cId) ?>

<?php if ($showActionColumn): ?>
<td class="table-actions content-listing-table__actions-cell"><div class="dropdown"><button type="button" class="btn btn-ghost-secondary btn-icon btn-sm comment-row-menu-trigger" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Aktionen öffnen"><?php echo $renderCommentIcon('dots'); ?></button><div class="dropdown-menu dropdown-menu-end">
<?php foreach ((array) ($c['actions'] ?? []) as $action): ?>
<?php
$actionType = (string) ($action['type'] ?? 'status');
$buttonClass = $actionClass((string) ($action['variant'] ?? 'default'));
$iconClass = 'icon dropdown-item-icon' . (str_contains($buttonClass, 'text-') ? ' ' . trim(str_replace('dropdown-item', '', $buttonClass)) : '');
$actionCommentId = (int) ($action['comment_id'] ?? $cId);
?>
<?php if ($actionType === 'edit'): ?>
<button type="button" class="<?php echo htmlspecialchars($buttonClass); ?> w-100 text-start js-comment-edit-trigger" data-bs-toggle="modal" data-bs-target="#commentEditModal" data-comment-id="<?php echo $actionCommentId; ?>" data-comment-author="<?php echo htmlspecialchars($cAuthor, ENT_QUOTES, 'UTF-8'); ?>" data-comment-content="<?php echo htmlspecialchars((string)($c['content'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $renderCommentIcon((string) ($action['icon'] ?? 'edit'), $iconClass); ?><?php echo htmlspecialchars((string) ($action['label'] ?? 'Bearbeiten')); ?></button>
<?php else: ?>
<button type="button" class="<?php echo htmlspecialchars($buttonClass); ?> w-100 text-start js-comment-row-action" data-comment-action="<?php echo $actionType === 'delete' ? 'delete' : 'status'; ?>" data-comment-id="<?php echo $actionCommentId; ?>"<?php if ($actionType !== 'delete'): ?> data-comment-status="<?php echo htmlspecialchars((string) ($action['status'] ?? '')); ?>"<?php endif; ?>><?php echo $renderCommentIcon((string) ($action['icon'] ?? 'check'), $iconClass); ?><?php echo htmlspecialchars((string) ($action['label'] ?? 'Aktion')); ?></button>
<?php endif; ?>
<?php endforeach; ?>
</div></div></td>
<?php endif; ?>
</tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $listPagination = $pagination;
            $listPaginationUrl = $commentsBaseUrl;
            $listPaginationQuery = $listState->paginationQuery();
            $listPaginationDefaultSize = $listState->defaultPerPage();
            $listPaginationSizes = \CMS\Http\ListPagination::PAGE_SIZES;
            $listPaginationLabel = 'Kommentaren';
            require __DIR__ . '/../partials/list-pagination.php';
            ?>
        </div>

    </div>
</div>

<?php if ($canEdit): ?>
<div class="modal modal-blur fade" id="commentEditModal" tabindex="-1" aria-labelledby="commentEditModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form method="post" class="modal-content" id="commentEditForm">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="commentEditId" value="0">
            <div class="modal-header">
                <h5 class="modal-title" id="commentEditModalTitle">Kommentar bearbeiten</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label for="commentEditAuthor" class="form-label required">Autorname</label>
                    <input type="text" class="form-control" id="commentEditAuthor" name="author" maxlength="100" required>
                </div>
                <div class="mb-3">
                    <label for="commentEditContent" class="form-label required">Kommentar</label>
                    <textarea class="form-control" id="commentEditContent" name="content" rows="8" maxlength="5000" required></textarea>
                </div>
                <div class="text-secondary small">
                    Nach dem Speichern erscheint am Kommentar auf der Website der Hinweis „Bearbeitet vom Administrator“. Status und Datum bleiben unverändert.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">Abbrechen</button>
                <button type="submit" class="btn btn-primary">Speichern</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
