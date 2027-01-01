<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Upload-Seite: Einstellungen und Einladungen – Entry Point (4.5.2)
 * Route: /admin/upload-page
 *
 * ?tab=settings               Einstellungen, Recht `uploads.settings`
 * ?tab=invitations[&page=…]   Einladungen, Recht `uploads.invite`
 * ?tab=invitations&id=<Nr.>   eine Einladung mit ihren Einsendungen
 * POST-Feld `action`: save_settings, create_invitation, resend_invitation, revoke_invitation.
 *
 * Auch ohne Adminrolle; es genügt eines der beiden Rechte. Ansehen schreibt nichts.
 */

use CMS\Auth;
use CMS\Services\PublicUpload\UploadPage;
use CMS\Services\PublicUpload\UploadText;

if (!Auth::instance()->hasCapability('uploads.settings') && !Auth::instance()->hasCapability('uploads.invite')) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/uploads/UploadPageModule.php';

$sectionPageConfig = [
    'section' => 'settings',
    'route_path' => UploadPage::ADMIN_ROUTE,
    'view_file' => __DIR__ . '/views/uploads/page-settings.php',
    'page_title' => UploadText::t('public_upload.admin.title'),
    'active_page' => 'upload-page',
    'csrf_action' => 'admin_upload_page',
    'module_factory' => static fn (): UploadPageModule => new UploadPageModule(),
    'access_checker' => static fn (): bool => Auth::instance()->hasCapability('uploads.settings') || Auth::instance()->hasCapability('uploads.invite'),
    'access_denied_route' => '/',
    'request_context_resolver' => static fn (UploadPageModule $module): array => $module->requestContext(),
    'redirect_path_resolver' => static fn (UploadPageModule $module, string $section, mixed $result = null): string => is_array($result) && is_string($result['__redirect'] ?? null) ? $result['__redirect'] : UploadPage::ADMIN_ROUTE,
    'post_handler' => static fn (UploadPageModule $module, string $section, array $post): array => $module->handlePost($post),
];

require __DIR__ . '/partials/section-page-shell.php';
