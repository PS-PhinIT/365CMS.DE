<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eigene Inhaltstypen – Entry Point (4.4.0, V44-01)
 * Route: /admin/content-types
 *
 * Ansichten: Liste und Typ (?action=type[&id=…]). POST-Aktionen (Feld `action`): save, delete.
 * Nur für Admins mit `manage_settings`; Einträge pflegt /admin/content-entries.
 */

use CMS\Auth;

const CMS_ADMIN_CONTENT_TYPES_CAPABILITY = 'manage_settings';

function cms_admin_content_types_can_access(): bool
{
    return Auth::instance()->isAdmin() && Auth::instance()->hasCapability(CMS_ADMIN_CONTENT_TYPES_CAPABILITY);
}

if (!cms_admin_content_types_can_access()) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/content-types/ContentTypesModule.php';

/**
 * @return array<string, mixed>
 */
function cms_admin_content_types_request_context(ContentTypesModule $module): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        return ['section' => 'list', 'data' => []];
    }

    $data = ($_GET['action'] ?? '') === 'type'
        ? $module->getTypeData(is_scalar($_GET['id'] ?? null) ? max(0, (int) $_GET['id']) : 0)
        : $module->getListData();
    if ($data === null) {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => 'Diesen Inhaltstyp gibt es nicht mehr.'];
        header('Location: ' . ContentTypesModule::ROUTE, true, 303);
        exit;
    }

    return ['section' => $data['view'], 'data' => $data];
}

$sectionPageConfig = [
    'section' => 'list',
    'route_path' => ContentTypesModule::ROUTE,
    'view_file' => __DIR__ . '/views/content-types/index.php',
    'page_title' => 'Inhaltstypen',
    'active_page' => 'content-types',
    'csrf_action' => 'admin_content_types',
    'module_factory' => static fn (): ContentTypesModule => new ContentTypesModule(),
    'access_checker' => static fn (): bool => cms_admin_content_types_can_access(),
    'access_denied_route' => '/',
    'request_context_resolver' => static fn (ContentTypesModule $module): array => cms_admin_content_types_request_context($module),
    'redirect_path_resolver' => static fn ($module, string $section, mixed $result = null): string => is_array($result) && is_string($result['__redirect'] ?? null)
        ? (string) $result['__redirect']
        : ContentTypesModule::ROUTE,
    'post_handler' => static fn (ContentTypesModule $module, string $section, array $post): array => $module->handlePost($post),
];

require __DIR__ . '/partials/section-page-shell.php';
