<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Einträge eigener Inhaltstypen – Entry Point (4.4.0, V44-01)
 * Route: /admin/content-entries?type=<schlüssel>
 *
 * Ansichten: Liste (?status=…&q=…&page=…) und Bearbeiten (?action=edit[&id=…]). Verweise aus Medien- und Vorlagenindex kennen
 * nur die ID (?action=edit&id=…); der Typ wird dann aus dem Eintrag bestimmt.
 * POST-Aktionen: save, restore_revision, workflow, bulk, empty_trash.
 * Rechte je Typ: `edit_content_<schlüssel>` (eigene Einträge), `manage_content_<schlüssel>` (alle).
 */

use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\Content\Types\ContentTypeRepository;

/** Typ aus `type`, sonst aus der Eintrags-ID. */
function cms_admin_content_entries_type(): ?ContentTypeDefinition
{
    $source = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : $_GET;
    if (is_string($source['type'] ?? null) && $source['type'] !== '') {
        return ContentTypeRepository::getInstance()->byKey($source['type']);
    }

    $id = is_scalar($source['id'] ?? null) ? (int) $source['id'] : 0;

    // Außerhalb des eigenen Bereichs gilt die Nummer als unbekannt (4.6.1).
    return $id > 0 && !FieldGuard::outOfReach(0, RightsSubject::TYPE_ENTRY, $id) ? ContentEntryRepository::getInstance()->typeOf($id) : null;
}

$cmsContentEntriesType = cms_admin_content_entries_type();

function cms_admin_content_entries_can_access(?ContentTypeDefinition $type): bool
{
    return $type !== null && DelegatedAdminAccess::routerAllows('content-entries') && ContentEntryService::canCreate($type);
}

if (!cms_admin_content_entries_can_access($cmsContentEntriesType)) {
    header('Location: ' . (\CMS\Auth::instance()->isAdmin() ? '/admin/content-types' : '/'), true, 303);
    exit;
}

require_once __DIR__ . '/modules/content-types/ContentEntriesModule.php';

$sectionPageConfig = [
    'section' => 'list',
    'route_path' => ContentEntriesModule::ROUTE,
    'view_file' => __DIR__ . '/views/content-entries/index.php',
    'page_title' => $cmsContentEntriesType->label,
    'active_page' => 'content-entries-' . $cmsContentEntriesType->key,
    'csrf_action' => 'admin_content_entries',
    'module_factory' => static fn (): ContentEntriesModule => new ContentEntriesModule($cmsContentEntriesType),
    'access_checker' => static fn (): bool => cms_admin_content_entries_can_access($cmsContentEntriesType),
    'access_denied_route' => '/',
    'request_context_resolver' => static fn (ContentEntriesModule $module): array => $module->requestContext(),
    'redirect_path_resolver' => static fn (ContentEntriesModule $module, string $section, mixed $result = null): string => is_array($result) && is_string($result['__redirect'] ?? null)
        ? (string) $result['__redirect']
        : $module->type()->adminUrl(),
    'post_handler' => static fn (ContentEntriesModule $module, string $section, array $post): array => $module->handlePost($post),
];

require __DIR__ . '/partials/section-page-shell.php';
