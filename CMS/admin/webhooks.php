<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Webhooks – Entry Point (4.1.0, Bereich 4b)
 * Route: /admin/webhooks
 *
 * Empfänger anlegen/ändern, aktivieren/deaktivieren, Test senden, Geheimnis neu erzeugen, löschen; Zustellprotokoll.
 * POST-Aktionen (Feld `action`): create, update, toggle, test, regenerate, delete, bulk. Capability `webhooks.manage`.
 */

use CMS\Auth;
use CMS\Http\BulkAction;
use CMS\Services\Webhooks\WebhookService;

function cms_admin_webhooks_can_access(): bool
{
    return Auth::instance()->hasCapability('webhooks.manage') && \CMS\Services\AdminMenu\DelegatedAdminAccess::canAccess('webhooks', 'webhooks.manage');
}

if (!cms_admin_webhooks_can_access()) {
    header('Location: /');
    exit;
}

/**
 * @param array<string, mixed> $post
 * @return list<string>
 */
function cms_admin_webhooks_events(array $post): array
{
    return array_values(array_filter(is_array($post['events'] ?? null) ? $post['events'] : [], 'is_string'));
}

/** Wunschzustand setzen: derselbe Weg für den einzelnen Knopf (Gegenteil von jetzt) und die Mehrfachauswahl (4.5.1). */
function cms_admin_webhooks_set_active(WebhookService $service, int $id, ?bool $active = null): array
{
    $endpoint = $service->endpoint($id);
    if ($endpoint === null) {
        return ['success' => false, 'error' => 'Empfänger nicht gefunden.'];
    }
    if ($active === (bool) $endpoint['is_active']) {
        return ['success' => false, 'error' => $active ? 'Empfänger ist schon aktiv.' : 'Empfänger ist nicht aktiv.'];
    }

    return $service->updateEndpoint($id, $endpoint['name'], $endpoint['url'], $endpoint['events'], !$endpoint['is_active'])
        + ['message' => $endpoint['is_active'] ? 'Empfänger deaktiviert.' : 'Empfänger aktiviert.'];
}

function cms_admin_webhooks_delete(WebhookService $service, int $id): array
{
    return $service->deleteEndpoint($id)
        ? ['success' => true, 'message' => 'Empfänger gelöscht.']
        : ['success' => false, 'error' => 'Empfänger nicht gefunden.'];
}

/** 4.5.1: Mehrfachauswahl der Empfänger. Ein neues Geheimnis gibt es nur einzeln, weil es nur einmal angezeigt wird. */
function cms_admin_webhooks_bulk(): BulkAction
{
    return new BulkAction('webhooksBulk', [
        'test' => ['label' => 'Test senden', 'done' => ['Ein Test gesendet.', '%d Tests gesendet.'], 'max' => 10, 'report' => true],
        'activate' => ['label' => 'Aktivieren', 'done' => ['Ein Empfänger aktiviert.', '%d Empfänger aktiviert.']],
        'deactivate' => ['label' => 'Deaktivieren', 'done' => ['Ein Empfänger deaktiviert.', '%d Empfänger deaktiviert.']],
        'delete' => [
            'label' => 'Löschen', 'done' => ['Ein Empfänger gelöscht.', '%d Empfänger gelöscht.'], 'danger' => true,
            'question' => ['Einen Empfänger löschen?', '%d Empfänger löschen?'],
            'warning' => 'Das lässt sich nicht rückgängig machen. Ausstehende Zustellungen entfallen.',
        ],
    ]);
}

$sectionPageConfig = [
    'section' => 'webhooks',
    'route_path' => '/admin/webhooks',
    'view_file' => __DIR__ . '/views/system/webhooks.php',
    'page_title' => 'Webhooks',
    'active_page' => 'webhooks',
    'csrf_action' => 'admin_webhooks',
    'module_factory' => static fn (): WebhookService => WebhookService::getInstance(),
    'page_assets' => ['js' => [cms_asset_url('js/admin-bulk.js')]],
    'data_loader' => static fn (WebhookService $service): array => [
        'endpoints' => $service->endpoints(),
        'deliveries' => $service->deliveries(0, 50),
        'events' => WebhookService::events(),
        'bulk' => cms_admin_webhooks_bulk(),
    ],
    'access_checker' => static fn (): bool => cms_admin_webhooks_can_access(),
    'access_denied_route' => '/',
    'redirect_path_resolver' => static fn (): string => '/admin/webhooks',
    'post_handler' => static function (WebhookService $service, string $section, array $post): array {
        $action = is_string($post['action'] ?? null) ? (string) $post['action'] : '';
        $id = max(0, (int) ($post['endpoint_id'] ?? 0));
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? (string) $post[$key] : '';
        $withSecret = static fn (array $result, string $message): array => !empty($result['success'])
            ? ['success' => true, 'message' => $message . ' Geheimnis (wird nur jetzt angezeigt): ' . (string) $result['secret']]
            : $result;

        return match ($action) {
            'create' => (static function () use ($service, $withSecret, $text, $post): array {
                $result = $withSecret(
                    $service->createEndpoint($text('name'), $text('url'), cms_admin_webhooks_events($post), (int) (Auth::instance()->currentUser()->id ?? 0)),
                    'Empfänger angelegt.'
                );

                // 4.4.4: Abgelehnte Eingaben stehen zur Korrektur wieder im Formular.
                return empty($result['success'])
                    ? $result + ['render_inline' => true, 'runtime_context' => ['template_vars' => ['whDraft' => ['name' => $text('name'), 'url' => $text('url'), 'events' => cms_admin_webhooks_events($post)]]]]
                    : $result;
            })(),
            'update' => $service->updateEndpoint($id, $text('name'), $text('url'), cms_admin_webhooks_events($post), !empty($post['is_active'])) + ['message' => 'Empfänger gespeichert.'],
            'toggle' => cms_admin_webhooks_set_active($service, $id),
            'bulk' => cms_admin_webhooks_bulk()->handle($post, static fn (string $id, string $action): array => match ($action) {
                'test' => $service->sendTest((int) $id),
                'delete' => cms_admin_webhooks_delete($service, (int) $id),
                default => cms_admin_webhooks_set_active($service, (int) $id, $action === 'activate'),
            }, ['name' => static fn (string $id): string => (string) ($service->endpoint((int) $id)['name'] ?? '')]),
            'test' => $service->sendTest($id),
            'regenerate' => $withSecret($service->regenerateSecret($id), 'Neues Geheimnis erzeugt.'),
            'delete' => cms_admin_webhooks_delete($service, $id),
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
    },
];

require __DIR__ . '/partials/section-page-shell.php';
