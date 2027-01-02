<?php
declare(strict_types=1);

/**
 * Ansichten, Sortierung und Spalten über einer Verwaltungsliste (4.5.4, V50-12). Aufklappbare Bereiche ohne JavaScript.
 *
 * Erwartet:
 *   $listState           CMS\Services\AdminLists\ListState
 *   $listColumnLabels    array<string, string> Namen der wählbaren Spalten, wie sie im Tabellenkopf stehen
 *   $listSortLabels      array<string, string> Namen der Sortierfelder
 *   $listDefaultColumns  optional: sichtbare Spalten der Vorgabe, wenn nicht alle
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Services\AdminLists\ListRegistry;
use CMS\Services\AdminLists\ListState;
use CMS\Services\AdminLists\ListViewService;

/** @var ListState $listState */
$lvList = $listState->list;
$lvE = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$lvT = static fn (string $name, string|int ...$args): string => $lvE(ListRegistry::text($name, ...$args));
$lvToken = \CMS\Security::instance()->generateToken('admin_list_views');
$lvActive = $listState->activeView();
$lvChanged = $listState->changed();
$lvShare = ListViewService::canShare();
$lvReady = ListViewService::getInstance()->available();
$lvManage = $lvReady && ($_GET['views'] ?? '') === 'manage';
$lvFlash = is_array($_SESSION['admin_list_views_flash'] ?? null) && ($_SESSION['admin_list_views_flash']['list'] ?? '') === $lvList->key ? $_SESSION['admin_list_views_flash'] : null;
unset($_SESSION['admin_list_views_flash']);
$lvDefaults = $listDefaultColumns ?? $lvList->columns;
unset($listDefaultColumns);
$lvMine = array_filter($listState->views, static fn (array $view): bool => $view['own']);
$lvShared = array_filter($listState->views, static fn (array $view): bool => $view['shared'] && !$view['own']);
$lvCanChange = static fn (array $view): bool => $view['own'] ? (!$view['shared'] || $lvShare) : $view['orphan'] && $lvShare;
$lvPrivate = array_any($lvList->filters, static fn (array $rule): bool => $rule['private'] ?? false);
/** Anfang eines Formulars; das leere `list_query` verhindert, dass admin.js die Abfrage dieser Seite anhängt. */
$lvForm = static function (string $action, array $fields = [], string $class = '') use ($lvE, $lvList, $lvToken, $listState): string {
    $html = '<form method="post" action="/admin/list-views"' . ($class !== '' ? ' class="' . $class . '"' : '') . '>';
    foreach (['csrf_token' => $lvToken, 'action' => $action, 'list' => $lvList->key, 'query' => http_build_query($listState->query()), 'list_query' => ''] + $fields as $name => $value) {
        $html .= '<input type="hidden" name="' . $name . '" value="' . $lvE((string) $value) . '">';
    }

    return $html;
};
$lvOrderNames = ['date' => ['oldest', 'newest'], 'text' => ['a_z', 'z_a'], 'number' => ['lowest', 'highest'], 'code' => ['ascending', 'descending']];
$lvSorts = [];
foreach ($lvList->sorts as $lvKey => $lvSort) {
    foreach (in_array($lvSort['type'], ['date', 'number'], true) ? [1, 0] : [0, 1] as $lvDown) {
        $lvSorts[($lvDown ? '-' : '') . $lvKey] = $listSortLabels[$lvKey] . ', ' . ListRegistry::text('order_' . $lvOrderNames[$lvSort['type']][$lvDown]);
    }
}
$lvMenu = static function (array $view) use ($listState, $lvE, $lvT): string {
    $current = $view['id'] === $listState->view;

    return '<li><a href="' . $lvE($listState->url(['view' => $view['id']])) . '"' . ($current ? ' aria-current="true"' : '') . '>' . $lvE($view['name']) . '</a>'
        . ($view['id'] === $listState->defaultView ? ' <span class="list-views__note">' . $lvT('opens_first') . '</span>' : '') . '</li>';
};
?>
<div class="list-views" id="listViews">
<?php if ($lvFlash !== null): ?>
    <div class="alert alert-<?= $lvFlash['success'] ? 'success' : 'danger' ?> mb-2" role="<?= $lvFlash['success'] ? 'status' : 'alert' ?>"><?= $lvE((string) $lvFlash['message']) ?></div>
<?php endif; ?>
<?php foreach ($listState->notices as $lvNotice): ?>
    <div class="alert alert-warning mb-2" role="status"><?= $lvE($lvNotice) ?></div>
<?php endforeach; ?>
    <div class="list-views__bar">
<?php if ($lvReady): ?>
        <details class="list-views__menu" name="listViewsMenu"<?= $lvFlash !== null && !$lvFlash['success'] && !$lvManage ? ' open' : '' ?>>
            <summary class="btn btn-sm btn-outline-secondary"><?= $lvT('views') ?><?= $lvActive !== null ? ': ' . $lvE($lvActive['name']) : '' ?></summary>
            <div class="list-views__panel">
                <ul class="list-views__list">
                    <li><a href="<?= $lvE($listState->url(['view' => 0])) ?>"<?= $lvActive === null && $listState->query() === $listState->query(['view' => 0]) ? ' aria-current="true"' : '' ?>><?= $lvT('all_default') ?></a></li>
                </ul>
<?php foreach (['mine' => $lvMine, 'shared_views' => $lvShared] as $lvTitle => $lvRows): if ($lvRows === []) { continue; } ?>
                <p class="list-views__title" id="listViews-<?= $lvTitle ?>"><?= $lvT($lvTitle) ?></p>
                <ul class="list-views__list" aria-labelledby="listViews-<?= $lvTitle ?>"><?= implode('', array_map($lvMenu, $lvRows)) ?></ul>
<?php endforeach; ?>
                <?= $lvForm('save', [], 'list-views__form') ?>

                    <label class="form-label mb-1" for="listViewsName"><?= $lvT('save_current') ?></label>
                    <input class="form-control form-control-sm" id="listViewsName" type="text" name="name" maxlength="<?= ListViewService::MAX_NAME ?>" required placeholder="<?= $lvT('name') ?>" value="<?= $lvE((string) ($lvFlash['name'] ?? '')) ?>"<?= $lvPrivate ? ' aria-describedby="listViewsPrivate"' : '' ?>>
<?php if ($lvShare): ?>
                    <label class="form-check mt-2 mb-0"><input class="form-check-input" type="checkbox" name="share" value="1"><span class="form-check-label"><?= $lvT('share_new') ?></span></label>
<?php endif; ?>
<?php if ($lvPrivate): ?>
                    <p class="list-views__note mb-0 mt-2" id="listViewsPrivate"><?= $lvT('hint_private_search') ?></p>
<?php endif; ?>
                    <button type="submit" class="btn btn-sm btn-primary mt-2"><?= $lvT('save') ?></button>
                </form>
<?php if ($listState->views !== [] || $listState->defaultView > 0): ?>
                <p class="mb-0 mt-2"><a href="<?= $lvE($listState->url(['views' => 'manage'])) ?>#listViews"><?= $lvT('manage') ?></a></p>
<?php endif; ?>
            </div>
        </details>
<?php endif; ?>
<?php if ($listState->inTrash()): ?>
        <span class="list-views__note"><?= $lvT('trash_order') ?></span>
<?php else: ?>
        <details class="list-views__menu" name="listViewsMenu">
            <summary class="btn btn-sm btn-outline-secondary"><?= $lvT('sort') ?>: <?= $lvE($lvSorts[$listState->sort]) ?></summary>
            <div class="list-views__panel">
                <form method="get" action="<?= $lvE($lvList->path) ?>">
                    <?= $listState->hiddenFields(['sort']) ?>

                    <label class="form-label mb-1" for="listViewsSort"><?= $lvT('sort_by') ?></label>
                    <select class="form-select form-select-sm" id="listViewsSort" name="sort">
<?php foreach ($lvSorts as $lvKey => $lvLabel): ?>
                        <option value="<?= $lvE($lvKey) ?>"<?= $lvKey === $listState->sort ? ' selected' : '' ?>><?= $lvE($lvLabel) ?></option>
<?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-sm btn-primary mt-2"><?= $lvT('apply') ?></button>
                </form>
            </div>
        </details>
<?php endif; ?>
        <details class="list-views__menu" name="listViewsMenu">
            <summary class="btn btn-sm btn-outline-secondary"><?= $lvT('columns') ?></summary>
            <div class="list-views__panel">
                <?= $lvForm('columns', ['default_cols' => implode(',', $lvDefaults)]) ?>

                    <fieldset class="list-views__columns">
                        <legend class="form-label mb-1"><?= $lvT('visible_columns') ?></legend>
<?php foreach ($listColumnLabels + array_map(static fn (array $column): string => $column['label'], ListRegistry::extraColumns($lvList)) as $lvKey => $lvLabel): ?>
                        <label class="form-check mb-1"><input class="form-check-input" type="checkbox" name="cols[]" value="<?= $lvE($lvKey) ?>"<?= $listState->shows($lvKey, in_array($lvKey, $lvDefaults, true)) ? ' checked' : '' ?>><span class="form-check-label"><?= $lvE($lvLabel) ?></span></label>
<?php endforeach; ?>
                    </fieldset>
                    <label class="form-label mb-1 mt-2" for="listViewsSize"><?= $lvT('per_page') ?></label>
                    <select class="form-select form-select-sm" id="listViewsSize" name="per_page">
<?php foreach ($lvList->sizes as $lvSize): ?>
                        <option value="<?= $lvSize ?>"<?= $lvSize === $listState->perPage ? ' selected' : '' ?>><?= $lvSize ?></option>
<?php endforeach; ?>
                    </select>
                    <label class="form-check mt-2 mb-0"><input class="form-check-input" type="checkbox" name="remember" value="1"><span class="form-check-label"><?= $lvT('remember') ?></span></label>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <button type="submit" class="btn btn-sm btn-primary"><?= $lvT('apply') ?></button>
                        <button type="submit" class="btn btn-sm btn-outline-secondary" name="reset" value="1"><?= $lvT('default_columns') ?></button>
                    </div>
                </form>
            </div>
        </details>
<?php if ($lvChanged): ?>
        <span class="list-views__changed"><?= $lvT('changed') ?></span>
<?php if ($lvCanChange($lvActive)): ?>
        <?= $lvForm('update', ['view' => $lvActive['id']]) ?><button type="submit" class="btn btn-sm btn-outline-primary"><?= $lvT('save_changes') ?></button></form>
<?php endif; ?>
        <a class="btn btn-sm btn-outline-secondary" href="<?= $lvE($listState->url(['view' => $lvActive['id']])) ?>"><?= $lvT('reset') ?></a>
<?php endif; ?>
    </div>
<?php if ($lvManage): ?>
    <section class="list-views__manage" aria-labelledby="listViewsManage">
        <h2 class="h4 mb-2" id="listViewsManage"><?= $lvT('manage') ?></h2>
<?php if ($listState->views === []): ?>
        <p class="mb-2"><?= $lvT('none') ?></p>
<?php endif; ?>
        <ul class="list-views__rows">
<?php foreach ($listState->views as $lvView): $lvId = $lvView['id']; $lvFields = ['view' => $lvId]; $lvName = $lvE($lvView['name']); ?>
            <li class="list-views__row">
<?php if ($lvCanChange($lvView)): ?>
                <?= $lvForm('rename', $lvFields, 'list-views__rename') ?>

                    <label class="visually-hidden" for="listViewName-<?= $lvId ?>"><?= $lvT('name_of', $lvView['name']) ?></label>
                    <input class="form-control form-control-sm" id="listViewName-<?= $lvId ?>" type="text" name="name" maxlength="<?= ListViewService::MAX_NAME ?>" required value="<?= $lvName ?>">
                    <button type="submit" class="btn btn-sm btn-outline-primary"><?= $lvT('rename') ?><span class="visually-hidden">: <?= $lvName ?></span></button>
                </form>
<?php else: ?>
                <strong><?= $lvName ?></strong>
<?php endif; ?>
                <span class="list-views__note"><?= $lvT($lvView['orphan'] ? 'state_orphan' : ($lvView['own'] ? ($lvView['shared'] ? 'state_shared' : 'state_own') : 'state_foreign')) ?></span>
                <div class="d-flex flex-wrap gap-2 align-items-start">
<?php if ($lvView['own'] && ($lvView['shared'] || $lvShare)): ?>
                    <?= $lvForm($lvView['shared'] ? 'unshare' : 'share', $lvFields) ?><button type="submit" class="btn btn-sm btn-outline-secondary"><?= $lvT($lvView['shared'] ? 'unshare' : 'share') ?><span class="visually-hidden">: <?= $lvName ?></span></button></form>
<?php endif; ?>
                    <?= $lvForm('default', ['view' => $lvId === $listState->defaultView ? 0 : $lvId]) ?><button type="submit" class="btn btn-sm btn-outline-secondary"><?= $lvT($lvId === $listState->defaultView ? 'default_remove' : 'default_set_button') ?><span class="visually-hidden">: <?= $lvName ?></span></button></form>
<?php if ($lvView['own'] || $lvCanChange($lvView)): ?>
                    <details class="list-views__delete">
                        <summary class="btn btn-sm btn-outline-danger"><?= $lvT('delete') ?><span class="visually-hidden">: <?= $lvName ?></span></summary>
                        <?= $lvForm('delete', $lvFields) ?><p class="mb-1 mt-2"><?= $lvT($lvView['shared'] ? 'delete_ask_shared' : 'delete_ask', $lvView['name']) ?></p><button type="submit" class="btn btn-sm btn-danger"><?= $lvT('delete_confirm') ?><span class="visually-hidden">: <?= $lvName ?></span></button></form>
                    </details>
<?php endif; ?>
                </div>
            </li>
<?php endforeach; ?>
        </ul>
        <a class="btn btn-sm btn-outline-secondary" href="<?= $lvE($listState->url()) ?>"><?= $lvT('close') ?></a>
    </section>
<?php endif; ?>
</div>
