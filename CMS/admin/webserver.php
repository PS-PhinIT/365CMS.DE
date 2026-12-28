<?php
declare(strict_types=1);

/**
 * Webserver & .htaccess – Entry Point (4.3.8)
 * Route: /admin/webserver
 */

if (!defined('ABSPATH')) {
    exit;
}

$sectionPageConfig = [
    'section' => 'webserver',
    'route_path' => '/admin/webserver',
    'view_file' => __DIR__ . '/views/system/webserver.php',
    'page_title' => 'Diagnose · Webserver & .htaccess',
    'active_page' => 'webserver',
    'csrf_action' => 'admin_webserver',
    'guard_constant' => 'CMS_ADMIN_SYSTEM_VIEW',
    'module_file' => __DIR__ . '/modules/system/WebServerModule.php',
    'module_factory' => static fn (): WebServerModule => new WebServerModule(),
    'access_checker' => static fn (): bool => \CMS\Auth::instance()->isAdmin() && \CMS\Auth::instance()->hasCapability('manage_settings'),
    'post_handler' => static fn (WebServerModule $module, string $section, array $post): array => $module->handleAction($post),
    'data_loader' => static fn (WebServerModule $module): array => $module->getData(),
];

require __DIR__ . '/partials/section-page-shell.php';
