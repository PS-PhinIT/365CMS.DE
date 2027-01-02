<?php
declare(strict_types=1);

/**
 * Bestellungen – Entry Point
 * Route: /admin/orders
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Services\CoreModuleService;

const CMS_ADMIN_ORDERS_CAPABILITY = 'manage_settings';
const CMS_ADMIN_ORDERS_ALLOWED_STATUSES = ['pending', 'paid', 'cancelled', 'refunded', 'failed'];
const CMS_ADMIN_ORDERS_STATUS_ALIASES = ['confirmed' => 'paid', 'completed' => 'paid'];
const CMS_ADMIN_ORDERS_ALLOWED_BILLING_CYCLES = ['monthly', 'yearly', 'lifetime'];
const CMS_ADMIN_ORDERS_ALLOWED_EXPORTS = ['orders', 'usage'];

/**
 * @return array<string, string>
 */
function cms_admin_orders_allowed_actions(): array
{
    return [
        'assign_subscription' => 'assign_subscription',
        'end_subscription' => 'end_subscription',
        'extend_trial' => 'extend_trial',
        'pause_subscription' => 'pause_subscription',
        'resume_subscription' => 'resume_subscription',
        'update_status' => 'update_status',
        'bulk' => 'bulk',
        'delete' => 'delete',
    ];
}

function cms_admin_orders_normalize_action(mixed $action): string
{
    $action = is_string($action) ? trim($action) : '';
    $allowedActions = cms_admin_orders_allowed_actions();

    return $allowedActions[$action] ?? '';
}

function cms_admin_orders_normalize_positive_id(mixed $value): int
{
    if (is_int($value)) {
        return $value > 0 ? $value : 0;
    }

    if (!is_scalar($value)) {
        return 0;
    }

    $value = trim((string) $value);
    if ($value === '' || preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
        return 0;
    }

    return (int) $value;
}

function cms_admin_orders_normalize_status_value(mixed $status): string
{
    $status = is_string($status) ? strtolower(trim($status)) : '';

    if (isset(CMS_ADMIN_ORDERS_STATUS_ALIASES[$status])) {
        $status = CMS_ADMIN_ORDERS_STATUS_ALIASES[$status];
    }

    return in_array($status, CMS_ADMIN_ORDERS_ALLOWED_STATUSES, true) ? $status : '';
}

function cms_admin_orders_normalize_billing_cycle(mixed $billingCycle): string
{
    $billingCycle = is_string($billingCycle) ? strtolower(trim($billingCycle)) : '';

    return in_array($billingCycle, CMS_ADMIN_ORDERS_ALLOWED_BILLING_CYCLES, true) ? $billingCycle : 'monthly';
}

function cms_admin_orders_redirect_to(string $path): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

function cms_admin_orders_flash(string $type, string $message): void
{
    $_SESSION['admin_alert'] = [
        'type' => $type === 'success' ? 'success' : 'danger',
        'message' => trim($message),
    ];
}

function cms_admin_orders_normalize_status_filter(string $status): string
{
    return cms_admin_orders_normalize_status_value($status);
}

function cms_admin_orders_normalize_export(mixed $export): string
{
    $export = is_string($export) ? strtolower(trim($export)) : '';

    return in_array($export, CMS_ADMIN_ORDERS_ALLOWED_EXPORTS, true) ? $export : '';
}

function cms_admin_orders_build_redirect_path(string $statusFilter = ''): string
{
    return $statusFilter !== ''
        ? '/admin/orders?status=' . rawurlencode($statusFilter)
        : '/admin/orders';
}

function cms_admin_orders_handle_action(OrdersModule $module, string $action, array $post): ?OrdersActionResult
{
    return match ($action) {
        'assign_subscription' => $module->assignSubscription(
            cms_admin_orders_normalize_positive_id($post['user_id'] ?? 0),
            cms_admin_orders_normalize_positive_id($post['plan_id'] ?? 0),
            cms_admin_orders_normalize_billing_cycle($post['billing_cycle'] ?? 'monthly')
        ),
        'end_subscription' => $module->endSubscription(cms_admin_orders_normalize_positive_id($post['id'] ?? 0)),
        'extend_trial' => $module->extendTrial(
            cms_admin_orders_normalize_positive_id($post['id'] ?? 0),
            cms_admin_orders_normalize_positive_id($post['days'] ?? 0)
        ),
        'pause_subscription' => $module->pauseSubscription(cms_admin_orders_normalize_positive_id($post['id'] ?? 0)),
        'resume_subscription' => $module->resumeSubscription(cms_admin_orders_normalize_positive_id($post['id'] ?? 0)),
        'update_status' => $module->updateStatus(
            cms_admin_orders_normalize_positive_id($post['id'] ?? 0),
            cms_admin_orders_normalize_status_value($post['status'] ?? '')
        ),
        'delete' => $module->delete(cms_admin_orders_normalize_positive_id($post['id'] ?? 0)),
        default => null,
    };
}

if (!Auth::instance()->isAdmin()
    || !Auth::instance()->hasCapability(CMS_ADMIN_ORDERS_CAPABILITY)
    || !CoreModuleService::getInstance()->isAdminPageEnabled('orders')) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/subscriptions/OrdersModule.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['export'])) {
    $statusFilter = cms_admin_orders_normalize_status_filter((string) ($_GET['status'] ?? ''));
    $redirectPath = cms_admin_orders_build_redirect_path($statusFilter);
    $exportType = cms_admin_orders_normalize_export($_GET['export'] ?? '');

    if ($exportType === '') {
        cms_admin_orders_flash('danger', 'Unbekannter Exporttyp.');
        cms_admin_orders_redirect_to($redirectPath);
    }

    try {
        (new OrdersModule())->streamCsvExport($exportType, $statusFilter);
    } catch (\RuntimeException $e) {
        \CMS\Logger::instance()->withChannel('orders')->warning(
            'CSV-Export konnte nicht vorbereitet werden.',
            [
                'export_type' => $exportType,
                'status_filter' => $statusFilter,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]
        );
        cms_admin_orders_flash('danger', 'Der Export konnte nicht vorbereitet werden.');
    } catch (\Throwable) {
        cms_admin_orders_flash('danger', 'Der Export konnte nicht vorbereitet werden.');
    }

    cms_admin_orders_redirect_to($redirectPath);
}

// Zuweisungsfenster: Konten suchen, als JSON (4.4.6).
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['users'])) {
    \CMS\CacheManager::instance()->sendResponseHeaders('private');
    header('Content-Type: application/json; charset=UTF-8');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
    echo json_encode(
        ['success' => true] + (new OrdersModule())->searchUsers(is_string($_GET['q'] ?? null) ? $_GET['q'] : ''),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

$ordersListState = null;
$sectionPageConfig = [
    'route_path' => '/admin/orders',
    'view_file' => __DIR__ . '/views/subscriptions/orders.php',
    'page_title' => 'Bestellungen & Zuweisung',
    'active_page' => 'orders',
    'csrf_action' => 'admin_orders',
    'page_assets' => ['js' => [cms_asset_url('js/admin-bulk.js')]],
    'module_file' => __DIR__ . '/modules/subscriptions/OrdersModule.php',
    'module_factory' => static fn (): OrdersModule => new OrdersModule(),
    'access_checker' => static fn (): bool => Auth::instance()->isAdmin()
        && Auth::instance()->hasCapability(CMS_ADMIN_ORDERS_CAPABILITY)
        && CoreModuleService::getInstance()->isAdminPageEnabled('orders'),
    'request_context_resolver' => static function (OrdersModule $module) use (&$ordersListState): array {
        // Ältere Bezeichnungen in der Adresse (confirmed, completed) gelten als „bezahlt“.
        if (is_string($_GET['status'] ?? null)) {
            $_GET['status'] = cms_admin_orders_normalize_status_filter($_GET['status']);
        }
        $listState = $ordersListState = \CMS\Services\AdminLists\ListStateResolver::fromRequest('orders');
        $statusFilter = $listState->filter('status');

        return [
            'section' => $statusFilter,
            // Audit 4.3.6 (PERF-03, PERF-13): seitenweise wie Beiträge, Seiten und Kommentare (?page=, ?per_page=).
            'data' => $module->getData(
                $statusFilter,
                \CMS\Http\ListPagination::page($_GET['page'] ?? 1),
                $listState->perPage,
                \CMS\Http\ListPagination::page($_GET['assignments_page'] ?? 1),
                $listState->sort
            )->toArray() + ['list_state' => $listState],
        ];
    },
    // Stand der Liste aus der Adresse; ohne Angaben öffnet der Rücksprung wieder die Startansicht (4.5.4).
    'redirect_path_resolver' => static function () use (&$ordersListState): string {
        return $_GET === [] ? '/admin/orders' : $ordersListState->url();
    },
    'post_handler' => static function (OrdersModule $module, string $section, array $post): array {
        $action = cms_admin_orders_normalize_action($post['action'] ?? '');
        if ($action === '') {
            return ['success' => false, 'error' => 'Unbekannte Aktion.'];
        }

        if ($action === 'bulk') {
            return $module->bulk($post);
        }

        $result = cms_admin_orders_handle_action($module, $action, $post);

        return $result instanceof OrdersActionResult
            ? $result->toArray()
            : ['success' => false, 'error' => 'Unbekannte Aktion.'];
    },
];

require __DIR__ . '/partials/section-page-shell.php';
