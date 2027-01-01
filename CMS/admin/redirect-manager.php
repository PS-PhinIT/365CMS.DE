<?php
declare(strict_types=1);

/**
 * 404-Errors & Weiterleitung – Entry Point
 * Route: /admin/redirect-manager
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Security;
use CMS\Services\CoreModuleService;

const CMS_ADMIN_REDIRECT_MANAGER_ALLOWED_ACTIONS = [
    'save_redirect',
    'delete_redirect',
    'delete_redirects_by_slug',
    'toggle_redirect',
    'clear_logs',
    'import_redirects',
    'bulk',
];

const CMS_ADMIN_REDIRECT_MANAGER_ACTION_CAPABILITIES = [
    'save_redirect' => 'manage_settings',
    'delete_redirect' => 'manage_settings',
    'delete_redirects_by_slug' => 'manage_settings',
    'toggle_redirect' => 'manage_settings',
    'clear_logs' => 'manage_settings',
    'import_redirects' => 'manage_settings',
    'bulk' => 'manage_settings',
];

function cms_admin_redirect_manager_can_access(): bool
{
    return Auth::instance()->isAdmin()
        && Auth::instance()->hasCapability('manage_settings')
        && (!class_exists(CoreModuleService::class) || CoreModuleService::getInstance()->isAdminPageEnabled('redirect-manager'));
}

function cms_admin_redirect_manager_target_url(int $page = 1): string
{
    return '/admin/redirect-manager' . ($page > 1 ? '?seite=' . $page : '');
}

/** Seitennummer aus `?seite=` bzw. dem Feld `return_page` (Ganzzahl ab 1, sonst 1); zu große Werte begrenzt der Dienst. */
function cms_admin_redirect_manager_normalize_page(mixed $page): int
{
    $normalizedPage = filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);

    return $normalizedPage === false ? 1 : (int) $normalizedPage;
}

function cms_admin_redirect_manager_redirect(string $redirectUrl): never
{
    header('Location: ' . $redirectUrl);
    exit;
}

function cms_admin_redirect_manager_flash(array $payload): void
{
    $type = (string) ($payload['type'] ?? 'danger');
    $_SESSION['admin_alert'] = [
        'type' => in_array($type, ['success', 'warning'], true) ? $type : 'danger',
        'message' => trim((string) ($payload['message'] ?? '')),
        'details' => is_array($payload['details'] ?? null) ? $payload['details'] : [],
    ];
}

function cms_admin_redirect_manager_flash_result(array $result): void
{
    cms_admin_redirect_manager_flash([
        'type' => !empty($result['success']) ? 'success' : (string) ($result['type'] ?? 'danger'),
        'message' => (string) ($result['message'] ?? $result['error'] ?? ''),
        'details' => $result['details'] ?? [],
    ]);
}

function cms_admin_redirect_manager_pull_alert(): ?array
{
    $alert = $_SESSION['admin_alert'] ?? null;
    unset($_SESSION['admin_alert']);

    return is_array($alert) ? $alert : null;
}

function cms_admin_redirect_manager_normalize_action(mixed $action): string
{
    $normalizedAction = trim((string) $action);

    return in_array($normalizedAction, CMS_ADMIN_REDIRECT_MANAGER_ALLOWED_ACTIONS, true) ? $normalizedAction : '';
}

function cms_admin_redirect_manager_normalize_positive_id(mixed $id): int
{
    $normalizedId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    return $normalizedId === false ? 0 : (int) $normalizedId;
}

function cms_admin_redirect_manager_normalize_slug_filter(mixed $slugFilter): string
{
    return trim((string) $slugFilter);
}

function cms_admin_redirect_manager_can_run_action(string $action): bool
{
    $requiredCapability = CMS_ADMIN_REDIRECT_MANAGER_ACTION_CAPABILITIES[$action] ?? null;

    return is_string($requiredCapability)
        && $requiredCapability !== ''
        && Auth::instance()->hasCapability($requiredCapability);
}

if (!cms_admin_redirect_manager_can_access()) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/seo/RedirectManagerModule.php';
$module = new RedirectManagerModule();

function cms_admin_redirect_manager_handle_action(RedirectManagerModule $module, string $action, array $post): array
{
    return match ($action) {
        'save_redirect' => $module->saveRedirect($post),
        'delete_redirect' => $module->deleteRedirect(cms_admin_redirect_manager_normalize_positive_id($post['id'] ?? 0)),
        'delete_redirects_by_slug' => $module->deleteRedirectsBySlug(cms_admin_redirect_manager_normalize_slug_filter($post['slug_filter'] ?? '')),
        'toggle_redirect' => $module->toggleRedirect(cms_admin_redirect_manager_normalize_positive_id($post['id'] ?? 0)),
        'clear_logs' => $module->clearLogs(),
        'import_redirects' => $module->importRedirectsCsv($_FILES['redirect_csv'] ?? null),
        default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
    };
}

$alert = null;

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['export'] ?? null) === 'csv') {
    try {
        $module->streamRedirectsCsvExport();
    } catch (\Throwable $e) {
        \CMS\Logger::instance()->withChannel('seo')->warning('Weiterleitungs-CSV-Export fehlgeschlagen.', [
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ]);
        cms_admin_redirect_manager_flash(['type' => 'danger', 'message' => 'Der CSV-Export konnte nicht erstellt werden.']);
        cms_admin_redirect_manager_redirect(cms_admin_redirect_manager_target_url());
    }
}

// Mehrfachauswahl (4.5.1): Token, Rückfrage und Rücksprung übernimmt die gemeinsame Seitenhülle.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk') {
    // Nur die Seite der Liste behalten; eine Vorbelegung aus dem 404-Monitor öffnete sonst wieder das Fenster.
    parse_str(is_string($_POST['list_query'] ?? null) ? $_POST['list_query'] : '', $listQuery);
    $_POST['list_query'] = http_build_query(array_intersect_key($listQuery, ['seite' => 1]));
    $sectionPageConfig = [
        'route_path' => cms_admin_redirect_manager_target_url(),
        'view_file' => __DIR__ . '/views/seo/redirects.php',
        'page_title' => 'Weiterleitungen',
        'active_page' => 'redirect-manager',
        'page_assets' => ['js' => [cms_asset_url('js/admin-bulk.js')]],
        'csrf_action' => 'admin_redirect_manager',
        'module_factory' => static fn (): RedirectManagerModule => $module,
        'access_checker' => static fn (): bool => cms_admin_redirect_manager_can_access(),
        'post_handler' => static fn (RedirectManagerModule $module, string $section, array $post): array => cms_admin_redirect_manager_can_run_action('bulk')
            ? $module->bulk($post)
            : ['success' => false, 'error' => 'Keine Berechtigung für diese Aktion.'],
    ];
    require __DIR__ . '/partials/section-page-shell.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!\CMS\Services\Security\AdminFormGuard::verify('admin_redirect_manager')) {
        cms_admin_redirect_manager_flash(['type' => 'danger', 'message' => 'Sicherheitstoken ungültig.']);
        cms_admin_redirect_manager_redirect(cms_admin_redirect_manager_target_url());
    }

    $action = cms_admin_redirect_manager_normalize_action($_POST['action'] ?? '');
    if ($action === '') {
        cms_admin_redirect_manager_flash(['type' => 'danger', 'message' => 'Unbekannte Aktion.']);
        cms_admin_redirect_manager_redirect(cms_admin_redirect_manager_target_url());
    }

    if (!cms_admin_redirect_manager_can_run_action($action)) {
        cms_admin_redirect_manager_flash(['type' => 'danger', 'message' => 'Keine Berechtigung für diese Aktion.']);
        cms_admin_redirect_manager_redirect(cms_admin_redirect_manager_target_url());
    }

    if (in_array($action, ['delete_redirect', 'toggle_redirect'], true)
        && cms_admin_redirect_manager_normalize_positive_id($_POST['id'] ?? 0) < 1
    ) {
        cms_admin_redirect_manager_flash(['type' => 'danger', 'message' => 'Ungültige Weiterleitungs-ID.']);
        cms_admin_redirect_manager_redirect(cms_admin_redirect_manager_target_url());
    }

    if ($action === 'delete_redirects_by_slug' && cms_admin_redirect_manager_normalize_slug_filter($_POST['slug_filter'] ?? '') === '') {
        cms_admin_redirect_manager_flash(['type' => 'danger', 'message' => 'Bitte einen gültigen Slug angeben.']);
        cms_admin_redirect_manager_redirect(cms_admin_redirect_manager_target_url());
    }

    $result = cms_admin_redirect_manager_handle_action($module, $action, $_POST);

    cms_admin_redirect_manager_flash_result($result);
    // Löschen und Umschalten kehren auf die Seite der Liste zurück, von der sie kamen.
    cms_admin_redirect_manager_redirect(cms_admin_redirect_manager_target_url(
        in_array($action, ['delete_redirect', 'toggle_redirect'], true) ? cms_admin_redirect_manager_normalize_page($_POST['return_page'] ?? 1) : 1
    ));
}

$alert = cms_admin_redirect_manager_pull_alert();

$csrfToken = Security::instance()->generateToken('admin_redirect_manager');
$seoSuiteCsrfToken = Security::instance()->generateToken('admin_seo_suite');
$pageTitle = 'Weiterleitungen';
$activePage = 'redirect-manager';
$pageAssets = [
    'js' => [
        cms_asset_url('js/admin-seo-redirects.js'),
        cms_asset_url('js/admin-bulk.js'),
    ],
];
$data = $module->getRedirectManagerData(cms_admin_redirect_manager_normalize_page($_GET['seite'] ?? 1));

require_once __DIR__ . '/partials/header.php';
require_once __DIR__ . '/partials/sidebar.php';
defined('CMS_ADMIN_SEO_VIEW') || define('CMS_ADMIN_SEO_VIEW', true);
require_once __DIR__ . '/views/seo/redirects.php';
require_once __DIR__ . '/partials/footer.php';
