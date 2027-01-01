<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Updates – Entry Point
 * Route: /admin/updates
 */

use CMS\Auth;
use CMS\Security;

const CMS_ADMIN_UPDATES_CAPABILITY = 'manage_settings';

function cms_admin_updates_can_access(): bool
{
    return Auth::instance()->isAdmin()
        && Auth::instance()->hasCapability(CMS_ADMIN_UPDATES_CAPABILITY);
}

if (!cms_admin_updates_can_access()) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/system/UpdatesModule.php';
$module    = new UpdatesModule();
$alert     = null;

function cms_admin_updates_target_url(): string
{
    return '/admin/updates';
}

function cms_admin_updates_redirect(): never
{
    header('Location: ' . cms_admin_updates_target_url());
    exit;
}

function cms_admin_updates_flash(array $payload): void
{
    $_SESSION['admin_alert'] = [
        'type' => in_array($payload['type'] ?? '', ['success', 'info', 'warning'], true) ? $payload['type'] : 'danger',
        'message' => trim((string) ($payload['message'] ?? '')),
        'details' => is_array($payload['details'] ?? null) ? $payload['details'] : [],
    ];
}

function cms_admin_updates_flash_result(array $result, string $fallbackMessage): void
{
    cms_admin_updates_flash([
        'type' => !empty($result['success']) ? (($result['type'] ?? '') === 'warning' ? 'warning' : 'success') : 'danger',
        'message' => (string) ($result['message'] ?? $result['error'] ?? $fallbackMessage),
        'details' => $result['details'] ?? [],
    ]);
}

function cms_admin_updates_pull_alert(): ?array
{
    $alert = $_SESSION['admin_alert'] ?? null;
    unset($_SESSION['admin_alert']);

    return is_array($alert) ? $alert : null;
}

function cms_admin_updates_store_snapshot(array $snapshot): void
{
    $_SESSION['admin_updates_snapshot'] = $snapshot;
}

function cms_admin_updates_pull_snapshot(): ?array
{
    $snapshot = $_SESSION['admin_updates_snapshot'] ?? null;
    unset($_SESSION['admin_updates_snapshot']);

    return is_array($snapshot) ? $snapshot : null;
}

/** @return array<string, true> */
function cms_admin_updates_allowed_actions(): array
{
    return [
        'check_updates' => true,
        'run_database_update' => true,
        'install_core' => true,
        'install_plugin' => true,
        'bulk_plugins' => true,
        'install_theme' => true,
    ];
}

function cms_admin_updates_normalize_plugin_slug(array $post): string
{
    return (string) preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($post['plugin_slug'] ?? '')));
}

function cms_admin_updates_handle_action(UpdatesModule $module, string $action, array $post): array
{
    return match ($action) {
        'check_updates' => ['success' => true, 'type' => 'info', 'message' => 'Update-Prüfung abgeschlossen.', 'callback' => static function () use ($module): void {
            cms_admin_updates_store_snapshot($module->checkAllUpdates());
        }],
        'run_database_update' => $module->runDatabaseUpdate(),
        'install_core' => $module->installCoreUpdate(),
        'install_plugin' => $module->installPluginUpdate(cms_admin_updates_normalize_plugin_slug($post)),
        'bulk_plugins' => $module->bulkPluginUpdates($post),
        'install_theme' => $module->installThemeUpdate(),
        default => ['success' => false, 'error' => 'Ungültige Update-Aktion.'],
    };
}

$allowedActions = cms_admin_updates_allowed_actions();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!\CMS\Services\Security\AdminFormGuard::verify('admin_updates')) {
        cms_admin_updates_flash(['type' => 'danger', 'message' => 'Sicherheitstoken ungültig.']);
        cms_admin_updates_redirect();
    }

    $action = trim((string) ($_POST['action'] ?? ''));

    if (!isset($allowedActions[$action])) {
        cms_admin_updates_flash(['type' => 'danger', 'message' => 'Ungültige Update-Aktion.']);
        cms_admin_updates_redirect();
    }

    $result = cms_admin_updates_handle_action($module, $action, $_POST);

    // 4.5.1: Rückfrage der Mehrfachauswahl. Installiert ist bis hierher nichts.
    if (!empty($result['render_inline'])) {
        $bulkConfirm = $result['runtime_context']['template_vars']['bulkConfirm'];
        $csrfToken = Security::instance()->generateToken('admin_updates');
        $routePath = cms_admin_updates_target_url();
        $pageTitle = 'Updates';
        $activePage = 'updates';
        $pageAssets = ['js' => [cms_asset_url('js/admin-bulk.js')]];
        require __DIR__ . '/partials/header.php';
        require __DIR__ . '/partials/sidebar.php';
        require __DIR__ . '/views/partials/bulk-confirm.php';
        require __DIR__ . '/partials/footer.php';

        return;
    }

    $callback = $result['callback'] ?? null;
    if (is_callable($callback)) {
        $callback();
        cms_admin_updates_flash([
            'type' => (string) ($result['type'] ?? 'info'),
            'message' => (string) ($result['message'] ?? 'Update-Prüfung abgeschlossen.'),
        ]);
    } else {
        $fallbackMessage = $action === 'run_database_update'
            ? 'Datenbankschema-Update konnte nicht verarbeitet werden.'
            : ($action === 'install_core'
            ? 'Core-Update konnte nicht verarbeitet werden.'
            : ($action === 'install_theme'
                ? 'Theme-Update konnte nicht verarbeitet werden.'
                : 'Plugin-Update konnte nicht verarbeitet werden.'));

        cms_admin_updates_flash_result($result, $fallbackMessage);
    }

    cms_admin_updates_redirect();
}

$alert = cms_admin_updates_pull_alert();
$snapshot = cms_admin_updates_pull_snapshot();

if (is_array($snapshot)) {
    $module->hydrateUpdateSnapshot($snapshot);
}

$csrfToken  = Security::instance()->generateToken('admin_updates');
$data       = $module->getData();
$pageTitle  = 'Updates';
$activePage = 'updates';
$pageAssets = ['js' => [cms_asset_url('js/admin-bulk.js')]];

require __DIR__ . '/partials/header.php';
require __DIR__ . '/partials/sidebar.php';
defined('CMS_ADMIN_SYSTEM_VIEW') || define('CMS_ADMIN_SYSTEM_VIEW', true);
require __DIR__ . '/views/system/updates.php';
require __DIR__ . '/partials/footer.php';
