<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Rollen & Rechte – Entry Point
 * Route: /admin/roles
 */

use CMS\Auth;
use CMS\Security;

const CMS_ADMIN_ROLES_WRITE_CAPABILITY = 'manage_users';

const CMS_ADMIN_ROLES_ALLOWED_ACTIONS = [
    'save_permissions',
    'reset_permissions',
    'add_role',
    'update_role',
    'delete_role',
    'add_capability',
    'update_capability',
    'delete_capability',
];

/** Reiter „Bereiche“ (4.6.1): eigenes Modul, eigene Rücksprünge. */
const CMS_ADMIN_ROLES_AREA_ACTIONS = ['save_area_rule', 'delete_area_rule'];

/** @param array<string, string|int> $query */
function cms_admin_roles_areas_url(array $query): string
{
    return '/admin/roles?' . http_build_query(['tab' => 'areas'] + $query);
}

function cms_admin_roles_normalize_action(mixed $action): string
{
    $normalizedAction = trim((string) $action);

    return in_array($normalizedAction, CMS_ADMIN_ROLES_ALLOWED_ACTIONS, true) ? $normalizedAction : '';
}

/**
 * @return array{action:string,post:array<string,mixed>}
 */
function cms_admin_roles_normalize_payload(array $post): array
{
    return [
        'action' => cms_admin_roles_normalize_action($post['action'] ?? ''),
        'post' => $post,
    ];
}

function cms_admin_roles_handle_action(RolesModule $module, array $payload): array
{
    return match ($payload['action']) {
        'save_permissions' => $module->savePermissions($payload['post']),
        'reset_permissions' => $module->resetPermissions(),
        'add_role' => $module->addRole($payload['post']),
        'update_role' => $module->updateRole($payload['post']),
        'delete_role' => $module->deleteRole($payload['post']),
        'add_capability' => $module->addCapability($payload['post']),
        'update_capability' => $module->updateCapability($payload['post']),
        'delete_capability' => $module->deleteCapability($payload['post']),
        default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
    };
}

if (!Auth::instance()->isAdmin() || !Auth::instance()->hasCapability(CMS_ADMIN_ROLES_WRITE_CAPABILITY)) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/users/RolesModule.php';
require_once __DIR__ . '/modules/users/RoleAreasModule.php';
$module    = new RolesModule();
$areas     = new RoleAreasModule();
$alert     = null;
$tab       = in_array($_GET['tab'] ?? '', ['areas', 'check'], true) ? $_GET['tab'] : 'rights';
$areaData  = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!\CMS\Services\Security\AdminFormGuard::verify('admin_roles')) {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => 'Sicherheitstoken ungültig.'];
        header('Location: ' . ($tab === 'areas' ? cms_admin_roles_areas_url([]) : '/admin/roles'), true, 303);
        exit;
    }

    $areaAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (in_array($areaAction, CMS_ADMIN_ROLES_AREA_ACTIONS, true)) {
        $result = $areaAction === 'save_area_rule' ? $areas->saveRule($_POST) : $areas->deleteRule($_POST);
        if ($areaAction === 'delete_area_rule' || $result['success']) {
            $_SESSION['admin_alert'] = ['type' => $result['success'] ? 'success' : 'danger', 'message' => $result['message'] ?? $result['error'] ?? ''];
            header('Location: ' . cms_admin_roles_areas_url(['role' => $result['role'] ?? '']), true, 303);
            exit;
        }
        // Abgelehnt: Das Formular bleibt mit den Eingaben stehen.
        $tab = 'areas';
        $areaData = $areas->rejected($_POST, $result);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $areaData === null) {
    $payload = cms_admin_roles_normalize_payload($_POST);
    $result = cms_admin_roles_handle_action($module, $payload);

    $_SESSION['admin_alert'] = [
        'type'    => $result['success'] ? 'success' : 'danger',
        'message' => $result['message'] ?? $result['error'] ?? '',
    ];

    header('Location: /admin/roles', true, 303);
    exit;
}

if (!empty($_SESSION['admin_alert'])) {
    $alert = $_SESSION['admin_alert'];
    unset($_SESSION['admin_alert']);
}

$csrfToken  = Security::instance()->generateToken('admin_roles');
$data       = $tab === 'rights' ? $module->getData($_GET) : [];
if ($tab === 'rights') {
    $comparison = $data['roleComparison'] ?? [];
    $data['areaComparison'] = !empty($comparison['available']) ? RoleAreasModule::comparison((string) $comparison['from_role'], (string) $comparison['to_role']) : [];
}
$pageTitle  = 'Rollen & Rechte';
$activePage = 'roles';
$pageAssets = [
    'js' => $tab === 'rights' ? [
        cms_asset_url('js/admin-users.js'),
        cms_asset_url('js/admin-matrix-form.js'),
    ] : [],
];

require __DIR__ . '/partials/header.php';
require __DIR__ . '/partials/sidebar.php';
require __DIR__ . ($tab === 'rights' ? '/views/users/roles.php' : ($tab === 'check' ? '/views/users/role-rights-check.php' : '/views/users/role-areas.php'));
require __DIR__ . '/partials/footer.php';
