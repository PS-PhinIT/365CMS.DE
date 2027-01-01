<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Release-Pakete – Entry Point (4.5.1, V50-09)
 * Route: /admin/content-releases
 *
 * Ansichten: Liste (?status=…&page=…), ein Paket mit Prüfung (?id=…) und die Wahl des Pakets für Inhalte aus Editoren und Listen (?add=typ:nummer[:sprache],…).
 * POST-Feld `action`: create, rename, add, remove, publish, schedule, unschedule, reopen, revert, retry, delete.
 *
 * Capability `content.releases`, auch ohne Adminrolle. Das Recht am einzelnen Inhalt gilt zusätzlich. Ansehen schreibt nichts.
 */

use CMS\Auth;
use CMS\Services\Content\Releases\ReleaseService;

if (!Auth::instance()->hasCapability('content.releases') || !ReleaseService::canManage()) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/content/ContentReleasesModule.php';

$sectionPageConfig = [
    'section' => 'list',
    'route_path' => ReleaseService::ROUTE,
    'view_file' => __DIR__ . '/views/content/releases.php',
    'page_title' => ReleaseService::text('title'),
    'active_page' => 'content-releases',
    'csrf_action' => 'admin_content_releases',
    'module_factory' => static fn (): ContentReleasesModule => new ContentReleasesModule(),
    'access_checker' => static fn (): bool => Auth::instance()->hasCapability('content.releases') && ReleaseService::canManage(),
    'access_denied_route' => '/',
    'request_context_resolver' => static fn (ContentReleasesModule $module): array => $module->requestContext(),
    'redirect_path_resolver' => static fn (ContentReleasesModule $module, string $section, mixed $result = null): string => is_array($result) && is_string($result['__redirect'] ?? null) ? $result['__redirect'] : ReleaseService::ROUTE,
    'post_handler' => static fn (ContentReleasesModule $module, string $section, array $post): array => $module->handlePost($post),
];

require __DIR__ . '/partials/section-page-shell.php';
