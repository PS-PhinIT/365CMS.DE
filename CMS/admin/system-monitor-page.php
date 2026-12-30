<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

const CMS_ADMIN_SYSTEM_MONITOR_SECTION_ACTIONS = [
    'info' => [],
    'diagnose' => ['clear_cache', 'optimize_db', 'create_tables', 'repair_tables', 'export_diagnostic_report', 'clear_error_reports'],
    'warnings' => ['ignore_warning_center_warning', 'snooze_warning_center_warning', 'restore_warning_center_warning'],
    'assets' => ['export_sbom'],
    'logs' => ['clear_logs', 'clear_cms_log', 'clear_all_cms_logs', 'export_diagnostic_report'],
    'response-time' => [],
    'disk' => [],
    'scheduled-tasks' => [],
    'health-check' => [],
    'email-alerts' => ['save_monitoring_alerts', 'send_monitoring_test_email', 'save_alert_settings', 'acknowledge_alert', 'resolve_alert', 'send_test_alert', 'save_plugin_alert_types'],
    'cron' => ['run_cron_direct', 'run_cron_loopback'],
];

// 4.3.0 (W3.5): Aktionen mit zusätzlichem Recht (D43-05); 4.3.2 (Audit 4.3 ALERT-07): auch Empfänger und Schwellen.
// Die Test-E-Mail ändert nichts und bleibt ohne zusätzliches Recht.
const CMS_ADMIN_SYSTEM_MONITOR_ACTION_CAPABILITIES = [
    'save_monitoring_alerts' => 'manage_alerts',
    'save_alert_settings' => 'manage_alerts',
    'acknowledge_alert' => 'manage_alerts',
    'resolve_alert' => 'manage_alerts', // Audit 4.3 ALERT-05: Entwarnen von Hand
    'send_test_alert' => 'manage_alerts',
    'save_plugin_alert_types' => 'manage_alerts',
];

const CMS_ADMIN_SYSTEM_MONITOR_PAGE_CONFIGS = [
    'info' => [
        'route_path' => '/admin/info',
        'view_file' => __DIR__ . '/views/system/info.php',
        'page_title' => 'Diagnose · Übersicht',
        'active_page' => 'info',
    ],
    'diagnose' => [
        'route_path' => '/admin/diagnose',
        'view_file' => __DIR__ . '/views/system/diagnose.php',
        'page_title' => 'Diagnose · Datenbank',
        'active_page' => 'diagnose',
    ],
    'warnings' => [
        'route_path' => '/admin/monitor-warnings',
        'view_file' => __DIR__ . '/views/system/warnings.php',
        'page_title' => 'Diagnose · Warnzentrale',
        'active_page' => 'monitor-warnings',
    ],
    'assets' => [
        'route_path' => '/admin/monitor-assets',
        'view_file' => __DIR__ . '/views/system/assets.php',
        'page_title' => 'Diagnose · Assets',
        'active_page' => 'monitor-assets',
    ],
    'logs' => [
        'route_path' => '/admin/cms-logs',
        'view_file' => __DIR__ . '/views/system/cms-logs.php',
        'page_title' => 'Diagnose · Logs & Protokolle',
        'active_page' => 'cms-logs',
    ],
    'response-time' => [
        'route_path' => '/admin/monitor-response-time',
        'view_file' => __DIR__ . '/views/system/response-time.php',
        'page_title' => 'Monitoring · Response Time',
        'active_page' => 'monitor-response-time',
    ],
    'disk' => [
        'route_path' => '/admin/monitor-disk-usage',
        'view_file' => __DIR__ . '/views/system/disk-usage.php',
        'page_title' => 'Monitoring · Disk Usage',
        'active_page' => 'monitor-disk-usage',
    ],
    'scheduled-tasks' => [
        'route_path' => '/admin/monitor-scheduled-tasks',
        'view_file' => __DIR__ . '/views/system/scheduled-tasks.php',
        'page_title' => 'Monitoring · Scheduled Tasks',
        'active_page' => 'monitor-scheduled-tasks',
    ],
    'health-check' => [
        'route_path' => '/admin/monitor-health-check',
        'view_file' => __DIR__ . '/views/system/health-check.php',
        'page_title' => 'Monitoring · Health Check',
        'active_page' => 'monitor-health-check',
    ],
    'email-alerts' => [
        'route_path' => '/admin/monitor-email-alerts',
        'view_file' => __DIR__ . '/views/system/email-alerts.php',
        'page_title' => 'Monitoring · Alarme',
        'active_page' => 'monitor-email-alerts',
    ],
    'cron' => [
        'route_path' => '/admin/monitor-cron-status',
        'view_file' => __DIR__ . '/views/system/cron-status.php',
        'page_title' => 'Monitoring · Cron-Status',
        'active_page' => 'monitor-cron-status',
    ],
];

function cms_admin_system_monitor_can_access(): bool
{
    return \CMS\Auth::instance()->isAdmin() && \CMS\Auth::instance()->hasCapability('manage_settings');
}

function cms_admin_system_monitor_normalize_section(string $section): string
{
    $section = trim($section);

    return array_key_exists($section, CMS_ADMIN_SYSTEM_MONITOR_SECTION_ACTIONS) ? $section : 'info';
}

function cms_admin_system_monitor_normalize_action(string $section, mixed $action): string
{
    $normalizedSection = cms_admin_system_monitor_normalize_section($section);
    $normalizedAction = trim((string) $action);
    $allowedActions = CMS_ADMIN_SYSTEM_MONITOR_SECTION_ACTIONS[$normalizedSection] ?? [];

    return in_array($normalizedAction, $allowedActions, true) ? $normalizedAction : '';
}

function cms_admin_system_monitor_can_run_action(string $section, string $action): bool
{
    $capability = CMS_ADMIN_SYSTEM_MONITOR_ACTION_CAPABILITIES[$action] ?? null;

    return $action !== ''
        && array_key_exists(cms_admin_system_monitor_normalize_section($section), CMS_ADMIN_SYSTEM_MONITOR_SECTION_ACTIONS)
        && \CMS\Auth::instance()->hasCapability('manage_settings')
        && ($capability === null || \CMS\Auth::instance()->hasCapability($capability));
}

/**
 * @param array<string, mixed> $pageConfig
 * @return array{
 *     section: string,
 *     route_path: string,
 *     view_file: string,
 *     page_title: string,
 *     active_page: string,
 *     page_assets: array<int|string, mixed>
 * }
 */
function cms_admin_system_monitor_normalize_page_config(array $pageConfig): array
{
    $section = cms_admin_system_monitor_normalize_section((string) ($pageConfig['section'] ?? 'info'));
    $defaults = CMS_ADMIN_SYSTEM_MONITOR_PAGE_CONFIGS[$section] ?? CMS_ADMIN_SYSTEM_MONITOR_PAGE_CONFIGS['info'];

    return [
        'section' => $section,
        'route_path' => (string) ($defaults['route_path'] ?? '/admin/info'),
        'view_file' => (string) ($defaults['view_file'] ?? (__DIR__ . '/views/system/info.php')),
        'page_title' => (string) ($defaults['page_title'] ?? 'Diagnose · Übersicht'),
        'active_page' => (string) ($defaults['active_page'] ?? 'info'),
        'page_assets' => is_array($pageConfig['page_assets'] ?? null) ? $pageConfig['page_assets'] : [],
    ];
}

/**
 * @param array{
 *     section: string,
 *     route_path: string,
 *     view_file: string,
 *     page_title: string,
 *     active_page: string,
 *     page_assets: array<int|string, mixed>
 * } $systemMonitorPageConfig
 * @return array<string, mixed>
 */
function cms_admin_system_monitor_build_section_page_config(array $systemMonitorPageConfig): array
{
    return [
        'section' => $systemMonitorPageConfig['section'],
        'route_path' => $systemMonitorPageConfig['route_path'],
        'view_file' => $systemMonitorPageConfig['view_file'],
        'page_title' => $systemMonitorPageConfig['page_title'],
        'active_page' => $systemMonitorPageConfig['active_page'],
        'page_assets' => $systemMonitorPageConfig['page_assets'],
        'csrf_action' => 'admin_system_info',
        'guard_constant' => 'CMS_ADMIN_SYSTEM_VIEW',
        'module_file' => __DIR__ . '/modules/system/SystemInfoModule.php',
        'module_factory' => static function () {
            return new SystemInfoModule();
        },
        'access_checker' => static function (): bool {
            return cms_admin_system_monitor_can_access();
        },
        'post_handler' => static function ($module, string $section, array $postData): array {
            if (!$module instanceof SystemInfoModule) {
                return ['success' => false, 'error' => 'System-Modul konnte nicht initialisiert werden.'];
            }

            $normalizedSection = cms_admin_system_monitor_normalize_section($section);
            $action = cms_admin_system_monitor_normalize_action($normalizedSection, $postData['action'] ?? '');
            if ($action === '') {
                return ['success' => false, 'error' => 'Unbekannte Aktion.'];
            }

            if (!cms_admin_system_monitor_can_run_action($normalizedSection, $action)) {
                return ['success' => false, 'error' => 'Keine Berechtigung für diese Aktion.'];
            }

            return $module->handleAction($normalizedSection, $action, $postData);
        },
        'data_loader' => static function ($module) use ($systemMonitorPageConfig): array {
            return $module instanceof SystemInfoModule
                ? $module->getSectionData((string) ($systemMonitorPageConfig['section'] ?? 'info'))
                : [];
        },
        'request_context_resolver' => static function ($module, string $section): array {
            if (cms_admin_system_monitor_normalize_section($section) !== 'cron') {
                return [];
            }

            return [
                'page_assets' => [
                    'js' => [cms_asset_url('js/admin-system-cron.js')],
                ],
                'template_vars' => [
                    'cronRunnerEndpoint' => '/admin/monitor-cron-runner',
                    'cronRunnerToken' => \CMS\Security::instance()->generateToken('admin_system_cron_runner'),
                ],
            ];
        },
    ];
}

$systemMonitorPageConfig = cms_admin_system_monitor_normalize_page_config(array_merge(
    [
        'section' => $systemSection ?? 'info',
        'route_path' => $systemRoutePath ?? '/admin/info',
        'view_file' => $systemViewFile ?? (__DIR__ . '/views/system/info.php'),
        'page_title' => $pageTitle ?? 'Diagnose · Übersicht',
        'active_page' => $activePage ?? 'info',
        'page_assets' => $pageAssets ?? [],
    ],
    is_array($systemMonitorPageConfig ?? null) ? $systemMonitorPageConfig : []
));

$systemMonitorPageConfig['section'] = cms_admin_system_monitor_normalize_section((string) ($systemMonitorPageConfig['section'] ?? 'info'));

$sectionPageConfig = cms_admin_system_monitor_build_section_page_config($systemMonitorPageConfig);

require __DIR__ . '/partials/section-page-shell.php';
