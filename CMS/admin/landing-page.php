<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Landingpage – Entry Point
 * Route: /admin/landing-page
 * Reiter: header, content, footer, design, plugins (nur mit passenden Plugins); reset = „Landingpage leeren“ mit Rückfrage
 */

use CMS\Auth;

const CMS_ADMIN_LANDING_PAGE_TABS = ['header' => 'Kopf', 'content' => 'Inhalt', 'footer' => 'Fuß', 'design' => 'Gestaltung', 'plugins' => 'Plugins', 'reset' => 'Leeren'];

/** Aktion => Reiter, zu dem es danach geht */
const CMS_ADMIN_LANDING_PAGE_ACTIONS = [
    'save_header' => 'header',
    'save_content' => 'content',
    'save_feature' => 'content',
    'delete_feature' => 'content',
    'bulk' => 'content',
    'save_footer' => 'footer',
    'save_design' => 'design',
    'save_plugin' => 'plugins',
    'clear' => 'header',
    'restore' => 'header',
    'discard_backup' => 'reset',
];

const CMS_ADMIN_LANDING_PAGE_WRITE_CAPABILITY = 'manage_settings';

function cms_admin_landing_page_can_access(): bool
{
    return Auth::instance()->isAdmin() && Auth::instance()->hasCapability(CMS_ADMIN_LANDING_PAGE_WRITE_CAPABILITY);
}

function cms_admin_landing_page_tab(mixed $tab): string
{
    return is_string($tab) && isset(CMS_ADMIN_LANDING_PAGE_TABS[$tab]) ? $tab : 'header';
}

function cms_admin_landing_page_handle(LandingPageModule $module, string $action, array $post): array
{
    return match ($action) {
        'save_header' => $module->saveHeader($post),
        'save_content' => $module->saveContent($post),
        'save_footer' => $module->saveFooter($post),
        'save_design' => $module->saveDesign($post),
        'save_feature' => $module->saveFeature($post),
        'delete_feature' => $module->deleteFeature(is_scalar($post['feature_id'] ?? null) ? (int) $post['feature_id'] : 0),
        'bulk' => $module->bulk($post),
        'save_plugin' => $module->savePlugin($post),
        'clear' => $module->clear($post),
        'restore' => $module->restore(),
        'discard_backup' => $module->discardBackup(),
        default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
    };
}

$sectionPageConfig = [
    'route_path' => '/admin/landing-page',
    'view_file' => __DIR__ . '/views/landing/page.php',
    'page_title' => 'Landingpage',
    'active_page' => 'landing-page',
    'csrf_action' => 'admin_landing_page',
    'page_assets' => ['js' => [cms_asset_url('js/admin-landing-page.js'), cms_asset_url('js/admin-bulk.js')]],
    'module_file' => __DIR__ . '/modules/landing/LandingPageModule.php',
    'module_factory' => static fn (): LandingPageModule => new LandingPageModule(),
    'data_loader' => static function (LandingPageModule $module): array {
        $tab = cms_admin_landing_page_tab($_GET['tab'] ?? '');
        $tabs = CMS_ADMIN_LANDING_PAGE_TABS;
        if (!$module->hasPlugins()) {
            unset($tabs['plugins']);
            $tab = $tab === 'plugins' ? 'header' : $tab;
        }

        return $module->getData($tab) + ['activeTab' => $tab, 'tabs' => $tabs];
    },
    'access_checker' => static fn (): bool => cms_admin_landing_page_can_access(),
    'access_denied_route' => '/',
    'redirect_path_resolver' => static function (LandingPageModule $module, string $section, mixed $result): string {
        if (is_array($result) && is_string($result['__redirect'] ?? null)) {
            return $result['__redirect'];
        }

        return '/admin/landing-page?tab=' . cms_admin_landing_page_tab($result['redirect_tab'] ?? $_GET['tab'] ?? '');
    },
    'unknown_action_message' => 'Unbekannte Aktion.',
    'post_handler' => static function (LandingPageModule $module, string $section, array $post): array {
        if (!cms_admin_landing_page_can_access()) {
            return ['success' => false, 'error' => 'Dafür fehlt dir die Berechtigung.'];
        }
        $action = is_string($post['action'] ?? null) ? $post['action'] : '';

        return cms_admin_landing_page_handle($module, $action, $post) + ['redirect_tab' => CMS_ADMIN_LANDING_PAGE_ACTIONS[$action] ?? $post['active_tab'] ?? ''];
    },
];

require __DIR__ . '/partials/section-page-shell.php';
