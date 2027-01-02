<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Zugriffsregeln – Entry Point (4.6.1, V50-03)
 * Route: /admin/access-rules
 *
 * Ansichten: Liste mit Vorgaben, neue Regel (?new=Vorlage), Regel ändern (?rule=…) oder löschen (?delete=…), Vorgabe einer Kategorie
 * (?category=…) oder eines Inhaltstyps (?type=…).
 * POST-Feld `action`: save, copy, delete, save_default. Was Inhalte für mehr Personen lesbar macht, fragt vorher nach.
 *
 * Capability `content_access.manage`, auch ohne Adminrolle. Ansehen schreibt nichts.
 */

use CMS\Auth;
use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessText;

if (!Auth::instance()->hasCapability('content_access.manage') || !AccessChange::canManagePage()) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/content/AccessRulesModule.php';

$sectionPageConfig = [
    'section' => 'list',
    'route_path' => AccessChange::ROUTE,
    'view_file' => __DIR__ . '/views/access/rules.php',
    'page_title' => AccessText::get('ui.title'),
    'active_page' => 'access-rules',
    'csrf_action' => 'admin_access_rules',
    'module_factory' => static fn (): AccessRulesModule => new AccessRulesModule(),
    'access_checker' => static fn (): bool => Auth::instance()->hasCapability('content_access.manage') && AccessChange::canManagePage(),
    'access_denied_route' => '/',
    'request_context_resolver' => static fn (AccessRulesModule $module): array => $module->requestContext(),
    'redirect_path_resolver' => static fn (AccessRulesModule $module, string $section, mixed $result = null): string => is_array($result) && is_string($result['__redirect'] ?? null) ? $result['__redirect'] : AccessChange::ROUTE,
    'post_handler' => static fn (AccessRulesModule $module, string $section, array $post): array => $module->handlePost($post),
];

require __DIR__ . '/partials/section-page-shell.php';
