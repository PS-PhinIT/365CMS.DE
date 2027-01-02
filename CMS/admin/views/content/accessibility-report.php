<?php
declare(strict_types=1);

/**
 * Bericht der Prüfhilfe für Barrierefreiheit (4.5.4).
 *
 * @var array<string, mixed> $data AccessibilityModule::data()
 * @var string $csrfToken
 */

use CMS\Services\Accessibility\AccessibilityRules;
use CMS\Services\BatchJobService;

if (!defined('ABSPATH')) {
    exit;
}

$arE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$arT = static fn (string $name, string|int ...$args): string => $arE(AccessibilityModule::text($name, ...$args));
$arDate = static fn (mixed $value): string => ($time = strtotime((string) $value)) !== false ? date('d.m.Y H:i', $time) : '–';
$arUrl = static fn (array $query): string => $arE(AccessibilityModule::ROUTE . ($query !== [] ? '?' . http_build_query($query) : ''));
$arReady = !empty($data['ready']);
$arJob = $data['job'] ?? null;
$arRunning = !empty($data['running']);
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <div class="page-pretitle"><?= $arT('pretitle') ?></div>
                <h1 class="page-title mb-1"><?= $arT('title') ?></h1>
                <p class="text-secondary mb-0"><?= $arT('intro') ?></p>
            </div>
            <?php if ($arReady && AccessibilityModule::canRun()): ?>
                <form method="post" action="<?= AccessibilityModule::ROUTE ?>" data-accessibility-run="<?= $arE(json_encode([
                    'endpoint' => AccessibilityModule::ROUTE,
                    'token' => \CMS\Security::instance()->generateToken(AccessibilityModule::CHECK_CSRF),
                ], JSON_THROW_ON_ERROR)) ?>">
                    <input type="hidden" name="csrf_token" value="<?= $arE($csrfToken) ?>">
                    <input type="hidden" name="action" value="run">
                    <button type="submit" class="btn btn-primary"><?= $arT($arRunning ? 'run_continue' : 'run') ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <p class="alert alert-info" role="note" data-accessibility-notice><?= $arE(AccessibilityRules::notice()) ?></p>
        <?php if (!$arReady): ?>
            <div class="alert alert-warning" role="status" data-accessibility-not-ready><?= $arT('not_ready') ?> <a class="alert-link" href="/admin/updates"><?= $arT('to_updates') ?></a></div>
        <?php else: ?>
            <?php
            $arSummary = $data['summary'];
            $arFilter = $data['filter'];
            $arQuery = $data['query'];
            ?>
            <div class="card mb-4 d-none" data-accessibility-progress><div class="card-body"></div></div>
            <?php if (!$data['enabled']): ?><div class="alert alert-warning" role="status" data-accessibility-off><?= $arT('disabled') ?></div><?php endif; ?>
            <?php if ($arRunning): ?>
                <div class="alert alert-info" role="status" data-accessibility-running><?= $arT('running', (int) $arJob['processed'], (int) $arJob['total']) ?></div>
            <?php elseif ($arJob !== null && $arJob['status'] === BatchJobService::STATUS_FAILED): ?>
                <div class="alert alert-warning" role="status"><?= $arT('run_failed') ?></div>
            <?php endif; ?>

            <?php if ($arSummary['contents'] === 0): ?>
                <div class="card"><div class="card-body"><p class="text-secondary mb-0" data-accessibility-empty><?= $arT('never') ?></p></div></div>
            <?php else: ?>
                <div class="card card-body mb-4" data-accessibility-summary>
                    <dl class="row g-3 mb-0">
                        <?php foreach (['contents', 'affected', 'errors', 'hints', 'ignored', 'unchecked_blocks'] as $arKey): ?>
                            <div class="col-6 col-md-4 col-xl-2"><dt class="text-secondary fw-normal"><?= $arT('sum_' . $arKey) ?></dt><dd class="h2 mb-0"><?= (int) $arSummary[$arKey] ?></dd></div>
                        <?php endforeach; ?>
                    </dl>
                    <p class="text-secondary small mb-0 mt-3"><?= $arT('last_checked', $arDate($arSummary['last_checked'])) ?><?php if ($arSummary['failed'] > 0): ?> <a href="<?= $arUrl(['state' => 'unchecked']) ?>"><?= $arE(AccessibilityModule::count('failed', $arSummary['failed'])) ?></a><?php endif; ?></p>
                </div>

                <div class="card">
                    <form method="get" action="<?= AccessibilityModule::ROUTE ?>" class="card-body border-bottom" role="search" aria-label="<?= $arT('filter') ?>" data-accessibility-filter>
                        <div class="row g-3 align-items-end">
                            <?php
                            $arSelects = [
                                'state' => ['open' => $arT('state_open'), 'ignored' => $arT('state_ignored'), 'unchecked' => $arT('state_unchecked'), 'all' => $arT('state_all')],
                                'type' => ['' => $arT('all_types')] + array_map($arE, $data['types']),
                                'locale' => ['' => $arT('all_locales')] + array_map($arE, $data['locales']),
                                'severity' => ['' => $arT('all_severities'), AccessibilityRules::ERROR => $arT('severity_error'), AccessibilityRules::HINT => $arT('severity_hint')],
                                'rule' => ['' => $arT('all_rules')],
                            ];
                            foreach (array_keys(AccessibilityRules::SEVERITIES) as $arRule) {
                                $arOpen = $arSummary['rules'][$arRule] ?? 0;
                                $arSelects['rule'][$arRule] = $arE(AccessibilityRules::label($arRule) . ($arOpen > 0 ? ' (' . $arOpen . ')' : ''));
                            }
                            ?>
                            <?php foreach ($arSelects as $arName => $arOptions): ?>
                                <div class="col-sm-6 col-lg-4">
                                    <label class="form-label" for="accessibility-<?= $arName ?>"><?= $arT('filter_' . $arName) ?></label>
                                    <select class="form-select" id="accessibility-<?= $arName ?>" name="<?= $arName ?>">
                                        <?php foreach ($arOptions as $arValue => $arLabel): ?><option value="<?= $arE($arValue) ?>"<?= $arFilter[$arName] === (string) $arValue ? ' selected' : '' ?>><?= $arLabel ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                            <?php endforeach; ?>
                            <div class="col-sm-6 col-lg-4">
                                <label class="form-label" for="accessibility-q"><?= $arT('filter_q') ?></label>
                                <input type="search" class="form-control" id="accessibility-q" name="q" maxlength="100" value="<?= $arE($arFilter['q']) ?>">
                            </div>
                            <div class="col-12 d-flex flex-wrap gap-2">
                                <button type="submit" class="btn btn-primary"><?= $arT('apply') ?></button>
                                <?php if ($arQuery !== []): ?><a class="btn btn-outline-secondary" href="<?= AccessibilityModule::ROUTE ?>"><?= $arT('reset') ?></a><?php endif; ?>
                            </div>
                        </div>
                    </form>
                    <?php if ($data['rows'] === []): ?>
                        <div class="card-body"><p class="text-secondary mb-0" data-accessibility-empty><?= $arT($arQuery === [] ? 'empty' : 'empty_filter') ?></p></div>
                    <?php else: ?>
                        <?php $bulkBar = $data['bulk']; $bulkUrl = AccessibilityModule::ROUTE; $bulkAll = ''; require __DIR__ . '/../partials/bulk-bar.php'; ?>
                        <?php foreach ($data['rows'] as $arRow): ?>
                            <section class="card-body border-bottom" aria-labelledby="accessibility-content-<?= $arRow['check_id'] ?>" data-accessibility-content="<?= $arRow['check_id'] ?>">
                                <h2 class="h3 mb-1 text-break" id="accessibility-content-<?= $arRow['check_id'] ?>"><a href="<?= $arE($arRow['url']) ?>"><?= $arE($arRow['title'] !== '' ? $arRow['title'] : '#' . $arRow['id']) ?></a></h2>
                                <p class="text-secondary small mb-2"><?= $arE($arRow['type_label']) ?> · <?= $arE($data['locales'][$arRow['locale']] ?? $arRow['locale']) ?> · <?= $arE(AccessibilityModule::count('errors', $arRow['errors'])) ?>, <?= $arE(AccessibilityModule::count('hints', $arRow['hints'])) ?><?= $arRow['ignored'] > 0 ? ' · ' . $arE(AccessibilityModule::count('ignored_short', $arRow['ignored'])) : '' ?> · <?= $arT('checked_at', $arDate($arRow['checked_at'])) ?></p>
                                <?php if ($arRow['failed']): ?><p class="mb-2" data-accessibility-failed><?= $arT('content_failed') ?></p><?php endif; ?>
                                <?php if ($arRow['unchecked_blocks'] > 0): ?><p class="small mb-2" data-accessibility-unchecked><?= $arE(AccessibilityModule::count('unchecked', $arRow['unchecked_blocks'])) ?></p><?php endif; ?>
                                <?php if ($arRow['findings'] !== []): ?>
                                    <ul class="list-unstyled mb-0">
                                        <?php foreach ($arRow['findings'] as $arFinding): ?>
                                            <?php $arPlace = AccessibilityModule::place($arFinding); ?>
                                            <li class="d-flex gap-3 py-2" data-accessibility-finding="<?= $arFinding['id'] ?>">
                                                <div><?= $bulkBar->checkbox((string) $arFinding['id'], $arFinding['label'] . ($arPlace !== '' ? ', ' . $arPlace : '') . ', ' . $arRow['title']) ?></div>
                                                <div class="min-w-0">
                                                    <div><span class="badge <?= AccessibilityModule::severityClass($arFinding['severity']) ?> me-1"><?= $arE(AccessibilityModule::severityLabel($arFinding['severity'])) ?></span><strong><?= $arE($arFinding['label']) ?></strong><?php if ($arPlace !== ''): ?> <span class="text-secondary">· <?= $arE($arPlace) ?></span><?php endif; ?></div>
                                                    <?php if ($arFinding['excerpt'] !== ''): ?><div class="text-break">„<?= $arE($arFinding['excerpt']) ?>“</div><?php endif; ?>
                                                    <div class="small text-secondary"><?= $arE($arFinding['help']) ?></div>
                                                    <?php if ($arFinding['ignored']): ?><div class="small" data-accessibility-ignored><?= $arT('ignored_info', AccessibilityRules::ignoreReasons()[$arFinding['ignore_reason']] ?? $arFinding['ignore_reason'], $arDate($arFinding['ignored_at']), $data['people'][$arFinding['ignored_by']] ?? AccessibilityModule::text('unknown_person')) ?></div><?php endif; ?>
                                                </div>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <?php if ($arRow['more'] > 0): ?><p class="mb-0 mt-2"><a href="<?= $arUrl(['check' => $arRow['check_id'], 'state' => $arFilter['state'] === 'unchecked' ? 'all' : $arFilter['state']]) ?>"><?= $arE(AccessibilityModule::count('more', $arRow['more'])) ?></a></p><?php endif; ?>
                                <?php endif; ?>
                            </section>
                        <?php endforeach; ?>
                        <?php
                        $listPagination = $data['pagination'];
                        $listPaginationUrl = AccessibilityModule::ROUTE;
                        $listPaginationQuery = $arQuery;
                        $listPaginationSizes = [];
                        $listPaginationLabel = AccessibilityModule::text('contents');
                        require __DIR__ . '/../partials/list-pagination.php';
                        ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (AccessibilityModule::canConfigure()): ?>
                <form method="post" action="<?= AccessibilityModule::ROUTE ?>" class="card mt-4" data-accessibility-settings>
                    <div class="card-header"><h2 class="card-title"><?= $arT('settings') ?></h2></div>
                    <div class="card-body">
                        <input type="hidden" name="csrf_token" value="<?= $arE($csrfToken) ?>">
                        <input type="hidden" name="action" value="settings">
                        <label class="form-check form-switch mb-1">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"<?= $data['enabled'] ? ' checked' : '' ?> aria-describedby="accessibilityEnabledHint">
                            <span class="form-check-label"><?= $arT('enabled') ?></span>
                        </label>
                        <p class="form-hint mb-3" id="accessibilityEnabledHint"><?= $arT('enabled_hint') ?></p>
                        <button type="submit" class="btn btn-outline-primary"><?= $arT('save') ?></button>
                    </div>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
