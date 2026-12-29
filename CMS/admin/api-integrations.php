<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * API-Integrationen – Entry Point (4.4.0, V44-04)
 * Route: /admin/api-integrations
 *
 * Verwaltete API ein- und ausschalten; Integrationen anlegen, ändern, Geheimnis erneuern, widerrufen, löschen.
 * POST-Aktionen (Feld `action`): settings, create, update, rotate, revoke, delete. Capability `api.manage`.
 */

use CMS\Auth;
use CMS\AuditLogger;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\PublicApi\ApiClientService;
use CMS\Services\PublicApi\ApiTokenService;

function cms_admin_api_integrations_can_access(): bool
{
    return Auth::instance()->hasCapability('api.manage') && DelegatedAdminAccess::canAccess('api-integrations', 'api.manage');
}

if (!cms_admin_api_integrations_can_access()) {
    header('Location: /');
    exit;
}

$sectionPageConfig = [
    'section' => 'api-integrations',
    'route_path' => '/admin/api-integrations',
    'view_file' => __DIR__ . '/views/system/api-integrations.php',
    'page_title' => 'API-Integrationen',
    'active_page' => 'api-integrations',
    'csrf_action' => 'admin_api_integrations',
    'module_factory' => static fn (): ApiClientService => ApiClientService::getInstance(),
    'data_loader' => static fn (ApiClientService $service): array => [
        'enabled' => ApiClientService::isEnabled(),
        'can_sign' => ApiTokenService::available(),
        'clients' => $service->all(),
        'usage' => $service->usage(),
        'types' => ApiClientService::contentTypes(),
        'locales' => ApiClientService::locales(),
    ],
    'access_checker' => static fn (): bool => cms_admin_api_integrations_can_access(),
    'access_denied_route' => '/',
    'redirect_path_resolver' => static fn (): string => '/admin/api-integrations',
    'post_handler' => static function (ApiClientService $service, string $section, array $post): array {
        $id = max(0, (int) (is_scalar($post['client'] ?? null) ? $post['client'] : 0));
        // Das Geheimnis steht nur in dieser einen Meldung; gespeichert ist allein sein Hash.
        $withSecret = static fn (array $result, string $message): array => !empty($result['success'])
            ? ['success' => true, 'message' => $message, 'details' => ['Client-ID: ' . $result['client_id'], 'Geheimnis (wird nur jetzt angezeigt): ' . $result['secret']]]
            : $result;

        return match (is_string($post['action'] ?? null) ? $post['action'] : '') {
            'settings' => (static function () use ($post): array {
                $enabled = !empty($post['enabled']);
                update_option(ApiClientService::OPTION_ENABLED, $enabled ? '1' : '0');
                AuditLogger::instance()->log('security', 'api.settings', 'Verwaltete API ' . ($enabled ? 'eingeschaltet' : 'ausgeschaltet'), 'setting', null, ['enabled' => $enabled], 'warning');

                return ['success' => true, 'message' => $enabled ? 'Die API ist eingeschaltet.' : 'Die API ist ausgeschaltet. Integrationen und ihre Zugangsdaten bleiben erhalten.'];
            })(),
            'create' => $withSecret($service->create($post, (int) (Auth::instance()->currentUser()->id ?? 0)), 'Integration angelegt. Kopiere das Geheimnis jetzt an einen sicheren Ort.'),
            'update' => $service->update($id, $post) + ['message' => 'Integration gespeichert.'],
            'rotate' => $withSecret($service->rotate($id), 'Neues Geheimnis erzeugt. Das alte und alle damit geholten Tokens gelten ab sofort nicht mehr.'),
            'revoke' => $service->revoke($id)
                ? ['success' => true, 'message' => 'Integration widerrufen. Geheimnis und Tokens gelten ab sofort nicht mehr.']
                : ['success' => false, 'error' => 'Die Integration gibt es nicht oder sie ist schon widerrufen.'],
            'delete' => $service->delete($id)
                ? ['success' => true, 'message' => 'Integration gelöscht. Die Einträge im Audit-Protokoll bleiben.']
                : ['success' => false, 'error' => 'Löschen geht erst nach dem Widerruf.'],
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
    },
];

require __DIR__ . '/partials/section-page-shell.php';
