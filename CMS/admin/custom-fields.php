<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eigene Felder für Beiträge und Seiten – Entry Point (4.4.0, V44-01)
 * Route: /admin/custom-fields
 *
 * Ansichten: Liste, Feldgruppe (?action=group[&id=…]) und Feld (?action=field&id=… oder &group=… für ein neues Feld).
 * POST-Aktionen (Feld `action`): save_group, delete_group, save_field, delete_field, bulk_groups, bulk_fields. Nur für Admins mit `manage_settings`.
 */

use CMS\Auth;

const CMS_ADMIN_CUSTOM_FIELDS_CAPABILITY = 'manage_settings';

function cms_admin_custom_fields_can_access(): bool
{
    return Auth::instance()->isAdmin() && Auth::instance()->hasCapability(CMS_ADMIN_CUSTOM_FIELDS_CAPABILITY);
}

if (!cms_admin_custom_fields_can_access()) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/custom-fields/CustomFieldsModule.php';

/**
 * @return array<string, mixed>
 */
function cms_admin_custom_fields_request_context(CustomFieldsModule $module): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        return ['section' => 'list', 'data' => []];
    }

    $id = is_scalar($_GET['id'] ?? null) ? max(0, (int) $_GET['id']) : 0;
    $data = match ($_GET['action'] ?? '') {
        'group' => $module->getGroupData($id),
        'field' => $module->getFieldData($id, is_scalar($_GET['group'] ?? null) ? max(0, (int) $_GET['group']) : 0),
        default => $module->getListData(),
    };
    if ($data === null) {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => 'Diesen Eintrag gibt es nicht mehr.'];
        header('Location: ' . CustomFieldsModule::url(), true, 303);
        exit;
    }

    return ['section' => $data['view'], 'data' => $data, 'page_assets' => ['js' => [cms_asset_url('js/admin-custom-fields.js'), cms_asset_url('js/admin-bulk.js')]]];
}

$sectionPageConfig = [
    'section' => 'list',
    'route_path' => CustomFieldsModule::ROUTE,
    'view_file' => __DIR__ . '/views/custom-fields/index.php',
    'page_title' => 'Eigene Felder',
    'active_page' => 'custom-fields',
    'csrf_action' => 'admin_custom_fields',
    'module_factory' => static fn (): CustomFieldsModule => new CustomFieldsModule(),
    'access_checker' => static fn (): bool => cms_admin_custom_fields_can_access(),
    'access_denied_route' => '/',
    'request_context_resolver' => static fn (CustomFieldsModule $module): array => cms_admin_custom_fields_request_context($module),
    'redirect_path_resolver' => static function ($module, string $section, mixed $result = null): string {
        if (is_array($result) && is_string($result['__redirect'] ?? null)) {
            return (string) $result['__redirect'];
        }

        return CustomFieldsModule::url();
    },
    'post_handler' => static fn (CustomFieldsModule $module, string $section, array $post): array => $module->handlePost($post),
];

require __DIR__ . '/partials/section-page-shell.php';
