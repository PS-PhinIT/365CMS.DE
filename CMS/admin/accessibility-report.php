<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bericht der Prüfhilfe für Barrierefreiheit – Entry Point (4.5.4, V50-13)
 * Route: /admin/accessibility-report
 *
 * ?type=…&locale=…&rule=…&severity=…&state=…&q=…&page=…   Inhalte mit Funden
 * ?check=<Nummer>                                         eine Sprachfassung mit allen Funden
 * POST-Feld `action`: bulk (ausblenden, wieder anzeigen), run (alles prüfen), settings; step liefert JSON für die Fortschrittsanzeige.
 *
 * Gezeigt wird nur, was das Konto bearbeiten darf, auch ohne Adminrolle. Ansehen schreibt nichts. Den Menüpunkt öffnet eines dieser Rechte:
 * 'edit_all_posts', 'edit_own_posts', 'manage_pages', 'blocks.reusable', 'manage_knowledgebase', 'manage_downloads'; dazu kommen die Rechte
 * eigener Inhaltstypen. Maßgeblich ist AccessibilityScope.
 */

require_once __DIR__ . '/modules/content/AccessibilityModule.php';

if (!AccessibilityModule::canOpen()) {
    header('Location: /');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'step') {
    \CMS\CacheManager::instance()->sendResponseHeaders('private');
    header('Content-Type: application/json; charset=UTF-8');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    $token = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    if (!AccessibilityModule::canRun() || !\CMS\Security::instance()->verifyPersistentToken($token, AccessibilityModule::CHECK_CSRF)) {
        http_response_code(403);
        $answer = ['success' => false, 'error' => AccessibilityModule::text(AccessibilityModule::canRun() ? 'error_expired' : 'error_denied')];
    } else {
        // Andere Seiten desselben Kontos warten nicht auf den Schritt.
        session_write_close();
        $answer = (new AccessibilityModule())->step();
    }
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
    echo json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$sectionPageConfig = [
    'section' => 'accessibility-report',
    'route_path' => AccessibilityModule::ROUTE,
    'view_file' => __DIR__ . '/views/content/accessibility-report.php',
    'page_title' => AccessibilityModule::text('title'),
    'active_page' => 'accessibility-report',
    'page_assets' => ['js' => [cms_asset_url('js/admin-bulk.js'), cms_asset_url('js/admin-batch-runner.js'), cms_asset_url('js/admin-accessibility.js')]],
    'csrf_action' => AccessibilityModule::CSRF,
    'module_factory' => static fn (): AccessibilityModule => new AccessibilityModule(),
    'access_checker' => AccessibilityModule::canOpen(...),
    'access_denied_route' => '/',
    'request_context_resolver' => static fn (AccessibilityModule $module): array => ['data' => ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? [] : $module->data($_GET)],
    'post_handler' => static fn (AccessibilityModule $module, string $section, array $post): array => $module->handlePost($post),
];

require __DIR__ . '/partials/section-page-shell.php';
