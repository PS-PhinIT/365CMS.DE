<?php
declare(strict_types=1);

/**
 * Protokoll „Als Benutzer ansehen“ (4.5.4): Ansichten und ihre Aufrufe, nur lesend.
 * Route: /admin/view-as-log
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Services\ViewAs\ViewAsPage;

$sectionPageConfig = [
    'section' => 'list',
    'route_path' => '/admin/view-as-log',
    'view_file' => __DIR__ . '/views/users/view-as-log.php',
    'page_title' => ViewAsPage::text('log.title'),
    'active_page' => 'view-as-log',
    'csrf_action' => 'admin_view_as_log',
    'module_file' => __DIR__ . '/modules/users/ViewAsLogModule.php',
    'module_factory' => static fn (): ViewAsLogModule => new ViewAsLogModule(),
    'access_checker' => static fn (): bool => Auth::isAdmin() && Auth::instance()->hasCapability('users.view_as'),
    'request_context_resolver' => static fn (ViewAsLogModule $module): array => $module->requestContext(),
];

require __DIR__ . '/partials/section-page-shell.php';
