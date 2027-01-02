<?php
declare(strict_types=1);

/**
 * Ansichten, Spalten und Seitengröße der Verwaltungslisten (4.5.4, V50-12) – Route: /admin/list-views, nur POST.
 *
 * Felder: list (Schlüssel aus ListRegistry), query (Abfrage der Liste), action:
 * - columns: cols[], default_cols, per_page, remember; reset setzt Spalten und Seitengröße zurück
 * - save: name, share; speichert den Stand aus `query` als neue Ansicht
 * - update, rename (name), share, unshare, delete: view
 * - default: view; 0 = beim Öffnen wieder die Vorgabe zeigen
 *
 * Danach geht es zurück zur Liste; die Meldung zeigt views/partials/list-views.php. Unbekannte Liste, fehlendes Recht an der Liste und
 * fremde Ansichten: immer 404 ohne Grund.
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Security;
use CMS\Services\AdminLists\ListRegistry;
use CMS\Services\AdminLists\ListStateResolver;
use CMS\Services\AdminLists\ListViewService;
use CMS\Services\AdminMenu\DelegatedAdminAccess;

\CMS\CacheManager::instance()->sendResponseHeaders('private');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$refuse = static function (int $status, string $name, string $back = '/admin'): never {
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $e(ListRegistry::text('views'))
        . '</title></head><body><main><h1>' . $e(ListRegistry::text('views')) . '</h1><p>' . $e(ListRegistry::text($name)) . '</p><p><a href="' . $e($back) . '">' . $e(ListRegistry::text('back')) . '</a></p></main></body></html>';
    exit;
};

$auth = Auth::instance();
if (!$auth->isLoggedIn() || (!$auth->isAdmin() && !DelegatedAdminAccess::routerAllows(DelegatedAdminAccess::LIST_VIEWS_PAGE))) {
    $refuse(403, 'error_denied');
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    header('Allow: POST');
    $refuse(405, 'error_post_only');
}
$list = ListRegistry::get($text('list'));
if ($list === null || !$list->allowed()) {
    $refuse(404, 'error_not_found');
}
$home = $list->path . ($list->fixed !== [] ? '?' . http_build_query($list->fixed) : '');
if (!Security::instance()->verifyPersistentToken($text('csrf_token'), 'admin_list_views')) {
    $refuse(403, 'error_expired', $home);
}

$userId = (int) ($auth->currentUser()->id ?? 0);
$service = ListViewService::getInstance();
parse_str(substr($text('query'), 0, 4096), $params);
$state = ListStateResolver::resolve($list, $params, $userId);
$viewId = ctype_digit($text('view')) && strlen($text('view')) < 11 ? (int) $text('view') : 0;
$action = $text('action');
$target = null;

switch ($action) {
    case 'columns':
        $reset = $text('reset') === '1';
        $chosen = ListStateResolver::columns($list, is_array($_POST['cols'] ?? null) ? array_slice($_POST['cols'], 0, 60) : []) ?? [];
        // Wer genau die Spalten der Vorgabe wählt, bekommt die Vorgabe; sie passt sich dann weiter an.
        $columns = $reset || implode(',', $chosen) === $text('default_cols') ? null : $chosen;
        $perPage = $reset ? $list->sizes[0] : (int) $text('per_page');
        $perPage = in_array($perPage, $list->sizes, true) ? $perPage : $state->perPage;
        $result = ['success' => true, 'message' => ''];
        if ($reset || $text('remember') === '1') {
            $result = $service->savePreferences($list, $userId, ['columns' => $columns, 'per_page' => $perPage === $list->sizes[0] ? null : $perPage], $reset ? 'columns_reset' : 'columns_remembered');
        }
        $target = ListStateResolver::resolve($list, ['cols' => \CMS\Services\AdminLists\ListState::columnList($columns), 'per_page' => (string) $perPage] + $params, $userId)->url();
        break;
    case 'save':
        $result = $service->create($state, $text('name'), $text('share') === '1', $userId);
        if (isset($result['id'])) {
            $target = ListStateResolver::resolve($list, ['view' => (string) $result['id']], $userId)->url();
            if (array_any($list->filters, static fn (array $rule, string $name): bool => ($rule['private'] ?? false) && $state->filter($name) !== '')) {
                $result['message'] .= ' ' . ListRegistry::text('hint_private_search');
            }
        }
        break;
    case 'update':
        $result = $service->update($state, $viewId, $userId);
        $target = ListStateResolver::resolve($list, ['view' => (string) $viewId], $userId)->url();
        break;
    case 'rename':
        $result = $service->rename($list, $viewId, $text('name'), $userId);
        break;
    case 'share':
    case 'unshare':
        $result = $service->share($list, $viewId, $action === 'share', $userId);
        break;
    case 'delete':
        $result = $service->delete($list, $viewId, $userId);
        if ($state->view === $viewId) {
            unset($params['view']);
        }
        break;
    case 'default':
        $result = $service->savePreferences($list, $userId, ['view' => $viewId > 0 ? $viewId : null], $viewId > 0 ? 'default_set' : 'default_removed');
        break;
    default:
        $refuse(422, 'error_action', $home);
}
if ($result['missing'] ?? false) {
    $refuse(404, 'error_not_found', $home);
}
$target = $result['success'] && $target !== null ? $target : ListStateResolver::resolve($list, $params, $userId)->url(in_array($action, ['save', 'update'], true) ? [] : ['views' => 'manage']);
if ($result['message'] !== '') {
    $_SESSION['admin_list_views_flash'] = ['list' => $list->key, 'success' => $result['success'], 'message' => $result['message']] + ($result['success'] ? [] : ['name' => mb_substr($text('name'), 0, ListViewService::MAX_NAME)]);
}
header('Location: ' . $target . '#listViews', true, 303);
exit;
