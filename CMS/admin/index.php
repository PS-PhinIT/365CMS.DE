<?php
declare(strict_types=1);

/**
 * Admin Dashboard – Entry Point
 *
 * Route: /admin
 * Loads: DashboardModule → views/dashboard/index.php
 *
 * @package CMSv2\Admin
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Services\AdminMenu\DelegatedAdminAccess;

if (DelegatedAdminAccess::opensStart()) {
    // 4.6.1: Konten ohne Administratorrolle sehen statt des Dashboards ihre Ziele; die Seite fragt keine Inhalte ab.
    $sectionPageConfig = [
        'section' => 'editorial',
        'route_path' => '/admin',
        'view_file' => __DIR__ . '/views/dashboard/editorial.php',
        'page_title' => __('content_editors.start_title'),
        'active_page' => 'dashboard',
        'csrf_action' => 'admin_dashboard',
        'module_factory' => static fn (): \stdClass => new \stdClass(),
        'access_checker' => static fn (): bool => DelegatedAdminAccess::opensStart(),
        'access_denied_route' => '/',
        'unknown_action_message' => __('content_editors.admin_only'),
        'post_handler' => static fn (): array => ['success' => false, 'error' => __('content_editors.admin_only')],
    ];

    require __DIR__ . '/partials/section-page-shell.php';
    return;
}

$sectionPageConfig = [
    'section' => 'overview',
    'route_path' => '/admin',
    'view_file' => __DIR__ . '/views/dashboard/index.php',
    'page_title' => 'Dashboard',
    'active_page' => 'dashboard',
    'page_assets' => [
        'css' => [
            cms_asset_url('css/admin-dashboard.css'),
        ],
        'js' => [
            cms_asset_url('js/admin-dashboard.js'),
        ],
    ],
    'csrf_action' => 'admin_dashboard',
    'guard_constant' => '',
    'module_file' => __DIR__ . '/modules/dashboard/DashboardModule.php',
    'module_factory' => static function (): DashboardModule {
        return new DashboardModule();
    },
    'post_handler' => static function ($module, string $section, array $post): array {
        return $module instanceof DashboardModule ? $module->handleAction($post) : ['success' => false, 'error' => 'Dashboard-Aktion konnte nicht verarbeitet werden.'];
    },
    'data_loader' => static function ($module): array {
        return $module instanceof DashboardModule ? $module->getData() : [];
    },
    'access_checker' => static function (): bool {
        return Auth::instance()->isAdmin();
    },
    'access_denied_route' => '/',
    'unknown_action_message' => 'Unbekannte Dashboard-Aktion.',
];

require __DIR__ . '/partials/section-page-shell.php';
