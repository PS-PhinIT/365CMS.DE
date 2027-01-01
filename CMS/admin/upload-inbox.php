<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eingegangene Dateien – Entry Point (4.5.2)
 * Route: /admin/upload-inbox
 *
 * ?status=…&access=…&invitation=…&q=…&page=…   Liste
 * ?id=<Nummer>                                 eine Einsendung
 * ?file=<Nummer>                               Datei als Anhang
 * ?preview=<Nummer>                            Vorschau, neu berechnet
 * POST-Feld `action`: bulk (Einsendungen), files (Dateien einer Einsendung), scan.
 *
 * Capability `uploads.inbox`, auch ohne Adminrolle. Zum Übernehmen gilt das Recht des Ziels zusätzlich. Ansehen schreibt nichts.
 */

use CMS\Auth;
use CMS\Services\PublicUpload\UploadInbox;
use CMS\Services\PublicUpload\UploadText;

if (!Auth::instance()->hasCapability('uploads.inbox')) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/uploads/UploadInboxModule.php';

// Dateien vor der Seitenausgabe; kehrt nur zurück, wenn es nichts auszuliefern gibt.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (isset($_GET['file']) || isset($_GET['preview']))) {
    (new UploadInboxModule())->stream($_GET);
}

$sectionPageConfig = [
    'section' => 'list',
    'route_path' => UploadInbox::ROUTE,
    'view_file' => __DIR__ . '/views/uploads/inbox.php',
    'page_title' => UploadText::t('public_upload.inbox.title'),
    'active_page' => 'upload-inbox',
    'page_assets' => ['js' => [cms_asset_url('js/admin-bulk.js')]],
    'csrf_action' => 'admin_upload_inbox',
    'module_factory' => static fn (): UploadInboxModule => new UploadInboxModule(),
    'access_checker' => static fn (): bool => Auth::instance()->hasCapability('uploads.inbox'),
    'access_denied_route' => '/',
    'request_context_resolver' => static fn (UploadInboxModule $module): array => $module->requestContext(),
    'redirect_path_resolver' => static fn (UploadInboxModule $module, string $section, mixed $result = null): string => is_array($result) && is_string($result['__redirect'] ?? null) ? $result['__redirect'] : UploadInbox::ROUTE,
    'post_handler' => static fn (UploadInboxModule $module, string $section, array $post): array => $module->handlePost($post),
];

require __DIR__ . '/partials/section-page-shell.php';
