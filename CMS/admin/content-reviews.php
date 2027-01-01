<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Freigaben und Aufgaben – Entry Point (4.5.1, V50-09, V50-10)
 * Route: /admin/content-reviews
 *
 * Ansichten: Liste (?tab=review|submitted|tasks|mentions&page=…&done=1) und ein Inhalt (?type=…&id=…[&locale=…]) mit Unterschieden, Vorschau,
 * Entscheidung, Verlauf und Notizen. POST-Feld `decision`: approve, return, publish, emergency.
 *
 * Capability `content.review`, auch ohne Adminrolle. Zu sehen sind nur Inhalte, die das Konto bearbeiten darf; ansehen schreibt nichts.
 */

use CMS\Auth;
use CMS\Services\Content\Approval\ContentReviews;

if (!ContentReviews::canAccess()) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/content/ContentReviewsModule.php';

$sectionPageConfig = [
    'section' => 'list',
    'route_path' => ContentReviews::ROUTE,
    'view_file' => __DIR__ . '/views/content/reviews.php',
    'page_title' => ContentReviews::text('title'),
    'active_page' => 'content-reviews',
    'csrf_action' => 'admin_content_reviews',
    'module_factory' => static fn (): ContentReviewsModule => new ContentReviewsModule(),
    'page_assets' => ['css' => [cms_asset_url('css/admin-content-reviews.css')]],
    'access_checker' => static fn (): bool => Auth::instance()->hasCapability('content.review') && ContentReviews::canAccess(),
    'access_denied_route' => '/',
    'request_context_resolver' => static fn (ContentReviewsModule $module): array => $module->requestContext(),
    'redirect_path_resolver' => static fn (ContentReviewsModule $module, string $section, mixed $result = null): string => is_array($result) && is_string($result['__redirect'] ?? null) ? $result['__redirect'] : ContentReviews::ROUTE,
    'post_handler' => static fn (ContentReviewsModule $module, string $section, array $post): array => $module->handlePost($post),
];

require __DIR__ . '/partials/section-page-shell.php';
