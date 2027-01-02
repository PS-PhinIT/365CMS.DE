<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Startseite der Verwaltung für Konten ohne Administratorrolle (4.6.1): die Ziele aus dem Menü des Kontos als Kacheln, dazu
 * „Neuer Beitrag“ und „Neue Seite“, soweit erlaubt.
 */

use CMS\Services\AdminMenu\AdminMenuService;
use CMS\Services\AdminMenu\CommandCatalog;
use CMS\Services\AdminSiteContextService;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RightsActor;

$edE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$edSiteUrl = rtrim(defined('SITE_URL') ? (string) SITE_URL : '', '/');
try {
    $edSiteKey = (string) (AdminSiteContextService::getInstance()->getCurrentSite()['key'] ?? '');
} catch (\Throwable) {
    $edSiteKey = '';
}

$edMenu = AdminMenuService::getInstance();
$edTiles = [];
foreach ($edMenu->tree($edMenu->registeredPluginMenus(), $edSiteKey, $edSiteUrl)['tree']['sections'] as $edSection) {
    foreach ($edSection['nodes'] as $edNode) {
        foreach ($edNode['kind'] === 'group' ? $edNode['items'] : [$edNode] as $edItem) {
            if ($edItem['id'] !== 'dashboard' && str_starts_with((string) $edItem['route'], '/admin/')) {
                $edTiles[$edItem['id']] = $edItem;
            }
        }
    }
}
$edActor = RightsActor::current();
$edNew = array_filter([
    'post' => ['/admin/posts?action=edit', __('content_editors.new_post')],
    'page' => ['/admin/pages?action=edit', __('content_editors.new_page')],
], static fn (array $entry, string $type): bool => CommandCatalog::canOpen($entry[0]) && ContentRights::allowsAny($edActor, ContentRights::CREATE, $type), ARRAY_FILTER_USE_BOTH);
?>
<div class="container-xl">
    <div class="page-header d-print-none mb-4">
        <div class="row align-items-center g-2">
            <div class="col">
                <h1 class="page-title"><?= $edE(__('content_editors.start_title')) ?></h1>
                <p class="text-secondary mb-0"><?= $edE(__('content_editors.start_intro')) ?></p>
            </div>
            <?php if ($edNew !== []): ?>
                <div class="col-auto d-flex flex-wrap gap-2">
                    <?php foreach ($edNew as [$edUrl, $edLabel]): ?>
                        <a class="btn btn-primary" href="<?= $edE($edSiteUrl . $edUrl) ?>"><i class="ti ti-plus icon" aria-hidden="true"></i><?= $edE($edLabel) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php if (!empty($alert)): ?>
        <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require dirname(__DIR__) . '/partials/flash-alert.php'; ?>
    <?php endif; ?>
    <ul class="row row-cards list-unstyled" data-editorial-start>
        <?php foreach ($edTiles as $edId => $edItem): ?>
            <li class="col-12 col-sm-6 col-lg-4">
                <a class="card card-link h-100" href="<?= $edE($edSiteUrl . $edItem['route']) ?>" data-start-item="<?= $edE($edId) ?>">
                    <span class="card-body d-flex align-items-center gap-3">
                        <?php if (($edItem['icon']['type'] ?? '') === 'tabler'): ?>
                            <i class="ti ti-<?= $edE($edItem['icon']['name']) ?> icon" aria-hidden="true"></i>
                        <?php endif; ?>
                        <span class="fw-medium"><?= $edE($edItem['label']) ?></span>
                    </span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
