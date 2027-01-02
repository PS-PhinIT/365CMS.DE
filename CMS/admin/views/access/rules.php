<?php
/**
 * Zugriffsregeln: Liste und Vorgaben (4.6.1).
 *
 * @var array<string, mixed> $data ready, rules, types, categories, category_options, templates, sites
 * @var array<string, mixed>|null $alert
 * @var string $csrfToken
 */

declare(strict_types=1);

use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessSummary;
use CMS\Services\Access\AccessText;
use CMS\Services\Access\ContentColumnWatch;

if (!defined('ABSPATH')) {
    exit;
}

$arE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$arT = static fn (string $key, array $values = []): string => $arE(AccessText::get($key, $values));
$arCount = static fn (int $count): string => $arT($count === 1 ? 'ui.count_one' : 'ui.count', ['count' => $count]);
$arUrl = static fn (array $query): string => $arE(AccessChange::ROUTE . '?' . http_build_query($query));
?>
<div class="page-header d-print-none">
    <div class="container-xl d-flex flex-wrap gap-3 align-items-center">
        <div class="me-auto">
            <h1 class="page-title"><?= $arT('ui.title') ?></h1>
            <p class="text-secondary mb-0"><?= $arT('ui.intro') ?></p>
        </div>
        <?php if ($data['ready'] && $data['rules'] !== []): ?><a class="btn btn-primary" href="<?= $arUrl(['new' => 'empty']) ?>"><?= $arT('ui.new') ?></a><?php endif; ?>
    </div>
</div>
<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <?php if (!$data['ready']): ?>
            <div class="alert alert-warning" role="alert"><?= $arT('error.update_first') ?></div>
        <?php endif; ?>

        <section class="card mb-4" aria-labelledby="accessRulesTitle">
            <div class="card-header"><h2 class="card-title" id="accessRulesTitle"><?= $arT('ui.rules') ?></h2></div>
            <div class="card-body">
                <?php if ($data['rules'] === []): ?>
                    <p><?= $arT('ui.empty') ?></p>
                    <?php if ($data['ready']): ?>
                        <div class="btn-list">
                            <?php foreach ($data['templates'] as $arTemplate): ?>
                                <a class="btn btn-outline-primary" href="<?= $arUrl(['new' => $arTemplate]) ?>"><?= $arT('ui.template.' . $arTemplate) ?></a>
                            <?php endforeach; ?>
                            <a class="btn btn-outline-secondary" href="<?= $arUrl(['new' => 'empty']) ?>"><?= $arT('ui.new') ?></a>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <ul class="list-unstyled cms-rule-list mb-0">
                        <?php foreach ($data['rules'] as $arRule): ?>
                            <li data-access-rule="<?= $arRule['id'] ?>">
                                <div class="d-flex flex-wrap gap-2 align-items-start">
                                    <h3 class="h4 mb-1 me-auto"><?= $arE($arRule['name']) ?></h3>
                                    <div class="btn-list">
                                        <a class="btn btn-sm btn-outline-secondary" href="<?= $arUrl(['rule' => $arRule['id']]) ?>"><?= $arT('ui.edit') ?><span class="visually-hidden">: <?= $arE($arRule['name']) ?></span></a>
                                        <form method="post" action="<?= AccessChange::ROUTE ?>">
                                            <input type="hidden" name="csrf_token" value="<?= $arE($csrfToken) ?>">
                                            <input type="hidden" name="action" value="copy">
                                            <input type="hidden" name="rule" value="<?= $arRule['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-secondary"><?= $arT('ui.copy') ?><span class="visually-hidden">: <?= $arE($arRule['name']) ?></span></button>
                                        </form>
                                        <a class="btn btn-sm btn-outline-danger" href="<?= $arUrl(['delete' => $arRule['id']]) ?>"><?= $arT('ui.delete') ?><span class="visually-hidden">: <?= $arE($arRule['name']) ?></span></a>
                                    </div>
                                </div>
                                <p class="mb-1<?= $arRule['valid'] ? '' : ' text-danger' ?>"><?= $arE($arRule['sentence']) ?></p>
                                <p class="text-secondary small mb-0"><?= $arRule['usage'] === '' ? $arT('ui.unused') : $arT('ui.used', ['usage' => $arRule['usage']]) ?></p>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($data['rules'] !== [] || $data['categories'] !== [] || array_any($data['types'], static fn (array $type): bool => $type['rule'] > 0)): ?>
            <section class="card" aria-labelledby="accessDefaultsTitle">
                <div class="card-header">
                    <div>
                        <h2 class="card-title" id="accessDefaultsTitle"><?= $arT('ui.defaults') ?></h2>
                        <p class="text-secondary small mb-0"><?= $arT('ui.defaults_hint') ?></p>
                    </div>
                </div>
                <div class="card-body">
                    <h3 class="h4"><?= $arT('ui.types') ?></h3>
                    <ul class="list-unstyled cms-rule-list mb-4">
                        <?php foreach ($data['types'] as $arType): ?>
                            <li class="d-flex flex-wrap gap-2 align-items-center">
                                <div class="me-auto"><span class="fw-medium"><?= $arE($arType['label']) ?></span>: <?= $arE(AccessSummary::optionLabel($arType['rule'])) ?><div class="text-secondary small"><?= $arCount($arType['count']) ?></div></div>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= $arUrl(['type' => $arType['key']]) ?>"><?= $arT('ui.change') ?><span class="visually-hidden">: <?= $arE($arType['label']) ?></span></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <h3 class="h4"><?= $arT('ui.categories') ?></h3>
                    <?php if ($data['categories'] === []): ?>
                        <p class="text-secondary"><?= $arT('ui.categories_none') ?></p>
                    <?php else: ?>
                        <ul class="list-unstyled cms-rule-list mb-3">
                            <?php foreach ($data['categories'] as $arCategory): ?>
                                <li class="d-flex flex-wrap gap-2 align-items-center">
                                    <div class="me-auto"><span class="fw-medium"><?= $arE($arCategory['name']) ?></span>: <?= $arE(AccessSummary::optionLabel($arCategory['rule'])) ?><div class="text-secondary small"><?= $arCount($arCategory['count']) ?></div></div>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= $arUrl(['category' => $arCategory['id']]) ?>"><?= $arT('ui.change') ?><span class="visually-hidden">: <?= $arE($arCategory['name']) ?></span></a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($data['category_options'] !== []): ?>
                        <form method="get" action="<?= AccessChange::ROUTE ?>" class="row g-2 align-items-end">
                            <div class="col-sm-6 col-lg-4">
                                <label class="form-label" for="accessCategory"><?= $arT('ui.category') ?></label>
                                <select class="form-select" id="accessCategory" name="category">
                                    <?php foreach ($data['category_options'] as $arId => $arName): ?>
                                        <option value="<?= $arId ?>"><?= $arE($arName) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-auto"><button type="submit" class="btn btn-outline-secondary"><?= $arT('ui.set_default') ?></button></div>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($data['rules'] !== []): ?>
            <section class="card mt-4" id="access-sites" aria-labelledby="accessSitesTitle">
                <div class="card-header">
                    <div>
                        <h2 class="card-title" id="accessSitesTitle"><?= $arT('sites.title') ?></h2>
                        <p class="text-secondary small mb-0"><?= $arT($data['sites'] === [] ? 'sites.none' : 'sites.intro') ?></p>
                    </div>
                </div>
                <?php if ($data['sites'] !== []): ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead>
                                <tr>
                                    <?php foreach (['source', 'site', 'reads', 'last'] as $arHead): ?>
                                        <th scope="col"><?= $arT('sites.' . $arHead) ?></th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($data['sites'] as $arSite): ?>
                                    <?php
                                    [$arKind, $arSlug] = array_pad(explode(':', (string) $arSite['owner'], 2), 2, '');
                                    $arReads = array_merge(
                                        array_diff($arSite['columns'], [ContentColumnWatch::SEARCH]) !== [] ? [AccessText::get('sites.text')] : [],
                                        in_array(ContentColumnWatch::SEARCH, $arSite['columns'], true) ? [AccessText::get('sites.search')] : []
                                    );
                                    ?>
                                    <tr>
                                        <td><?= $arT($arKind === 'theme' ? 'sites.theme' : 'sites.plugin', ['name' => $arSlug]) ?></td>
                                        <td class="text-break"><code><?= $arE($arSite['file'] . ':' . $arSite['line']) ?></code></td>
                                        <td><?= $arE(implode(', ', $arReads)) ?></td>
                                        <td class="text-nowrap"><?= $arE(date('d.m.Y', (int) strtotime((string) $arSite['last']))) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <div class="card-body text-secondary small"><?= $arT('sites.limits') ?></div>
            </section>
        <?php endif; ?>
    </div>
</div>
