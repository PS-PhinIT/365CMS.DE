<?php
declare(strict_types=1);

/**
 * Seiten – Entry Point
 *
 * Route: /admin/pages
 * Actions: list (default), edit, save, copy_de_to_en, draft_discard, draft_revision, draft_workflow, edit_takeover, delete/trash, restore, delete_permanently, empty_trash, bulk
 *
 * @package CMSv2\Admin
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Logger;
use CMS\Security;
use CMS\Services\Access\AccessBulk;
use CMS\Services\Access\AccessEditor;
use CMS\Services\AI\AiSettingsService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\EditLockService;
use CMS\Services\CoreModuleService;
use CMS\Services\EditorJsService;

const CMS_ADMIN_PAGES_ALLOWED_ACTIONS = ['save', 'delete', 'trash', 'restore', 'delete_permanently', 'empty_trash', 'bulk', 'switch_locale', 'copy_de_to_en', 'draft_discard', 'draft_revision', 'draft_workflow', 'edit_takeover', 'workflow'];
const CMS_ADMIN_PAGES_LIST_STATUSES = ['published', 'pending', 'draft', 'private', 'trash'];
const CMS_ADMIN_PAGES_WORKFLOW_ACTIONS = ['approve', 'return', 'submit', 'comment', 'preview_link', 'preview_revoke'];
/** Dazu mit Freigabestufen: Notfallfreigabe und „Jetzt veröffentlichen“ (4.5.1). */
const CMS_ADMIN_PAGES_APPROVAL_ACTIONS = ['emergency', 'publish'];
const CMS_ADMIN_PAGES_ALLOWED_VIEWS = ['list', 'edit'];
const CMS_ADMIN_PAGES_ALLOWED_BULK_ACTIONS = ['delete', 'trash', 'restore', 'delete_permanently', 'publish', 'draft', 'set_category', 'clear_category', 'add_to_release', AccessBulk::ACTION];
const CMS_ADMIN_PAGES_WRITE_CAPABILITY = 'manage_pages';

function cms_admin_pages_can_access(): bool
{
    return (Auth::instance()->isAdmin() && Auth::instance()->hasCapability(CMS_ADMIN_PAGES_WRITE_CAPABILITY)) || \CMS\Services\AdminMenu\DelegatedAdminAccess::opensEditor('pages');
}

/**
 * `reason` is only filled when the SEO AI feature is switched on but the active provider is not ready
 * for the current editor locale, so the editor can explain why the AI button is missing.
 *
 * @return array{available:bool,reason:string}
 */
function cms_admin_pages_ai_seo_metadata_state(string $editorLocale): array
{
    $editorLocale = cms_admin_pages_normalize_editor_locale($editorLocale);

    try {
        if (class_exists(CoreModuleService::class) && !CoreModuleService::getInstance()->isModuleEnabled('ai_services')) {
            return ['available' => false, 'reason' => ''];
        }

        $configuration = AiSettingsService::getInstance()->getConfiguration();
        $features = is_array($configuration['features'] ?? null) ? $configuration['features'] : [];
        if (empty($features['ai_services_enabled']) || empty($features['ai_seo_meta_enabled']) || empty($features['ai_editorjs_enabled'])) {
            return ['available' => false, 'reason' => ''];
        }

        $providers = is_array($configuration['providers'] ?? null) ? $configuration['providers'] : [];
        $activeProviderId = trim((string) ($providers['active_provider_id'] ?? ''));
        foreach ((array) ($providers['entries'] ?? []) as $provider) {
            if (!is_array($provider) || (string) ($provider['id'] ?? '') !== $activeProviderId) {
                continue;
            }

            $readiness = AiSettingsService::getInstance()->getProviderReadiness($configuration, $provider, 'seo_metadata', $editorLocale);
            if (!empty($readiness['ready'])) {
                return ['available' => true, 'reason' => ''];
            }

            $readinessWithoutLocale = AiSettingsService::getInstance()->getProviderReadiness($configuration, $provider, 'seo_metadata', '');
            if (!empty($readinessWithoutLocale['ready'])) {
                return [
                    'available' => false,
                    'reason' => sprintf(
                        'Die Sprache „%s“ ist für den aktiven AI-Provider nicht freigegeben. Unter AI-Services → Einstellungen → Provider bei „Erlaubte Sprachen“ „%s“ ergänzen.',
                        strtoupper($editorLocale),
                        $editorLocale
                    ),
                ];
            }

            return ['available' => false, 'reason' => (string) ($readiness['reason'] ?? '')];
        }
    } catch (\Throwable) {
        return ['available' => false, 'reason' => ''];
    }

    return ['available' => false, 'reason' => ''];
}

/** Link to the AI provider settings, only for users who may change them and only if the admin page is enabled. */
function cms_admin_pages_ai_settings_url(): string
{
    try {
        if (!Auth::instance()->hasCapability('manage_settings')) {
            return '';
        }

        if (class_exists(CoreModuleService::class) && !CoreModuleService::getInstance()->isAdminPageEnabled('ai-settings')) {
            return '';
        }
    } catch (\Throwable) {
        return '';
    }

    return '/admin/ai-settings';
}

function cms_admin_pages_normalize_editor_locale(mixed $locale): string
{
    $normalizedLocale = strtolower(trim(cms_admin_pages_scalar_string($locale)));

    return in_array($normalizedLocale, ['de', 'en'], true) ? $normalizedLocale : 'de';
}

function cms_admin_pages_scalar_string(mixed $value, string $fallback = ''): string
{
    return is_scalar($value) || $value === null ? (string) ($value ?? $fallback) : $fallback;
}

/** @param array<string,mixed> $post @return array<string,mixed> */
function cms_admin_pages_sanitize_inline_post(array $post): array
{
    foreach ($post as $key => $value) {
        if ($key === 'page_meta' && is_array($value)) {
            $post[$key] = array_map(static fn(mixed $field): string => is_scalar($field) || $field === null
                ? (string) $field
                : json_encode($field, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $value);
            continue;
        }
        // Eigene Felder (V44-01) prüft CustomFieldService; Mehrfachauswahlen sind verschachtelt.
        if ($key === \CMS\Services\Content\CustomFields\CustomFieldService::FIELD_VALUES && is_array($value)) {
            continue;
        }
        if (!is_scalar($value) && $value !== null) {
            $post[$key] = '';
        }
    }

    return $post;
}

function cms_admin_pages_target_url(?int $id = null, string $editorLocale = 'de', bool $forceEditView = false): string
{
    $editorLocale = cms_admin_pages_normalize_editor_locale($editorLocale);

    if ($id !== null && $id > 0) {
        $target = '/admin/pages?action=edit&id=' . $id;

        if ($editorLocale === 'en') {
            $target .= '&lang=en';
        }

        return $target;
    }

    if ($forceEditView) {
        $target = '/admin/pages?action=edit';

        if ($editorLocale === 'en') {
            $target .= '&lang=en';
        }

        return $target;
    }

    return '/admin/pages';
}

/**
 * Listen-URL mit erhaltenem Statusfilter (z. B. `?status=trash` nach Papierkorb-Aktionen).
 */
function cms_admin_pages_list_url(mixed $listStatus = ''): string
{
    $listStatus = trim(cms_admin_pages_scalar_string($listStatus));

    return in_array($listStatus, CMS_ADMIN_PAGES_LIST_STATUSES, true)
        ? '/admin/pages?status=' . rawurlencode($listStatus)
        : '/admin/pages';
}

function cms_admin_pages_normalize_action(mixed $action): string
{
    $normalizedAction = trim(cms_admin_pages_scalar_string($action));

    if (str_starts_with($normalizedAction, 'switch_locale:')) {
        $normalizedAction = 'switch_locale';
    }
    if (DraftEditor::revisionId($normalizedAction) > 0) {
        $normalizedAction = 'draft_revision';
    }

    return in_array($normalizedAction, CMS_ADMIN_PAGES_ALLOWED_ACTIONS, true) ? $normalizedAction : '';
}

function cms_admin_pages_extract_action_value(array $post): string
{
    // Die Schaltflächen der Freigabe nennen ein eigenes Feld: Vor dem Formular ginge ihnen sonst dessen verstecktes `_action` vor.
    return DraftEditor::workflowStep($post) !== '' ? 'draft_workflow' : trim(cms_admin_pages_scalar_string($post['_action'] ?? $post['action'] ?? ''));
}

function cms_admin_pages_resolve_switch_target_locale(mixed $actionValue, mixed $fallbackLocale = 'de'): string
{
    $fallbackLocale = cms_admin_pages_normalize_editor_locale($fallbackLocale);
    $normalizedActionValue = trim(cms_admin_pages_scalar_string($actionValue));

    if (preg_match('/^switch_locale:(de|en)$/', $normalizedActionValue, $matches) === 1) {
        return cms_admin_pages_normalize_editor_locale($matches[1] ?? $fallbackLocale);
    }

    return $fallbackLocale;
}

function cms_admin_pages_normalize_view(mixed $view): string
{
    $normalizedView = trim(cms_admin_pages_scalar_string($view));

    return in_array($normalizedView, CMS_ADMIN_PAGES_ALLOWED_VIEWS, true) ? $normalizedView : 'list';
}

function cms_admin_pages_normalize_positive_id(mixed $id): int
{
    $normalizedId = filter_var(cms_admin_pages_scalar_string($id), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    return $normalizedId === false ? 0 : (int) $normalizedId;
}

function cms_admin_pages_normalize_bulk_action(mixed $bulkAction): string
{
    $normalizedBulkAction = trim(cms_admin_pages_scalar_string($bulkAction));

    return in_array($normalizedBulkAction, CMS_ADMIN_PAGES_ALLOWED_BULK_ACTIONS, true) ? $normalizedBulkAction : '';
}

/**
 * @return array<int,int>
 */
function cms_admin_pages_normalize_bulk_ids(mixed $ids, mixed $csvIds = ''): array
{
    $candidates = (array) $ids;
    $csvIds = cms_admin_pages_scalar_string($csvIds);
    if ($candidates === [] && trim($csvIds) !== '') {
        $candidates = explode(',', $csvIds);
    }

    $normalizedIds = [];
    foreach ($candidates as $id) {
        $normalizedId = cms_admin_pages_normalize_positive_id($id);
        if ($normalizedId > 0) {
            $normalizedIds[$normalizedId] = $normalizedId;
        }

        if (count($normalizedIds) >= 200) {
            break;
        }
    }

    return array_values($normalizedIds);
}

/**
 * Editor-Daten aus den Eingaben, nach abgelehntem Speichern und beim Sprachwechsel.
 *
 * @param bool $draftStored Die Eingaben stehen schon in der Arbeitsfassung: Dann zeigt der Editor sie samt den Änderungen anderer.
 */
function cms_admin_pages_build_inline_edit_data(PagesModule $module, array $post, bool $draftStored = false): array
{
    // Zusatzfelder der Vorlage ohne die Umwandlung in Text übergeben: Auch fehlerhafte Eingaben bleiben erhalten.
    $templateMeta = is_array($post['page_meta'] ?? null) ? ['page_meta' => $post['page_meta']] : [];
    $post = $templateMeta + cms_admin_pages_sanitize_inline_post($post);
    $post['id'] = cms_admin_pages_normalize_positive_id($post['id'] ?? 0);
    $editorLocale = cms_admin_pages_normalize_editor_locale($post['editor_locale'] ?? ($_GET['lang'] ?? 'de'));
    [$post, $bothLocales] = $post['id'] > 0
        ? (new DraftEditor())->formInput(new DraftKey('page', $post['id']), $post, (int) (Auth::instance()->getCurrentUser()->id ?? 0), $editorLocale, $draftStored)
        : [$post, false];

    return $module->formEditData($post, $editorLocale, $bothLocales);
}

function cms_admin_pages_view_config(PagesModule $module, string $view, ?array $overrideEditData = null, string $editorLocale = 'de', ?array $editConflict = null, ?array $saveResult = null, bool $localeSwitch = false): array
{
    $normalizedView = cms_admin_pages_normalize_view($view);
    $editorLocale = cms_admin_pages_normalize_editor_locale($editorLocale);
    // KI und Übersetzungsdienst bleiben Administratoren vorbehalten.
    $isAdmin = Auth::instance()->isAdmin();
    // Übersetzungsdienst (4.4.0, V44-11.4): nur in der EN-Ansicht und nur, wenn er eingerichtet ist.
    $translationService = $isAdmin && $editorLocale === 'en' && \CMS\Services\Content\Translation\TranslationEditorService::canEdit('page')
        ? \CMS\Services\Content\Translation\MachineTranslationService::getInstance()->status() : ['ready' => false, 'label' => ''];
    $translationServiceLabel = $translationService['ready'] ? $translationService['label'] : '';
    $aiTranslationEnabled = $isAdmin && (!class_exists(CoreModuleService::class)
        || CoreModuleService::getInstance()->isModuleEnabled('ai_services'));
    $aiSeoMetadataState = $isAdmin ? cms_admin_pages_ai_seo_metadata_state($editorLocale) : ['available' => false, 'reason' => ''];
    $aiSeoMetadataEnabled = $aiSeoMetadataState['available'];
    $baseTemplateVars = [
        'editorMediaToken' => Security::instance()->generateToken('editorjs_media'),
        'translationServiceLabel' => $translationServiceLabel,
        'translationServiceToken' => $translationServiceLabel !== '' ? Security::instance()->generateToken('admin_translation_service') : '',
        'aiTranslationEnabled' => $aiTranslationEnabled,
        'aiTranslationToken' => $aiTranslationEnabled ? Security::instance()->generateToken('admin_ai_editorjs_translation') : '',
        'aiTranslationUrl' => $aiTranslationEnabled ? '/admin/ai-translate-editorjs' : '',
        'aiSeoMetadataEnabled' => $aiSeoMetadataEnabled,
        'aiSeoMetadataUnavailableReason' => $aiSeoMetadataState['reason'],
        'aiSettingsUrl' => $isAdmin ? cms_admin_pages_ai_settings_url() : '',
        'aiSeoMetadataToken' => $aiSeoMetadataEnabled ? Security::instance()->generateToken('admin_ai_seo_metadata') : '',
        'aiSeoMetadataUrl' => $aiSeoMetadataEnabled ? '/admin/ai-generate-seo-metadata' : '',
        'editorLocale' => $editorLocale,
        'useEditorJs' => false,
    ];

    if ($normalizedView === 'edit') {
        if (!is_array($overrideEditData) && cms_admin_pages_normalize_positive_id($_GET['id'] ?? 0) === 0 && !\CMS\Services\Content\Access\ContentRights::allowsAny(\CMS\Services\Content\Access\RightsActor::current(), \CMS\Services\Content\Access\ContentRights::CREATE, 'page')) {
            cms_admin_section_shell_flash('admin_alert', ['type' => 'danger', 'message' => (string) __('content_editors.no_create')]);
            cms_admin_section_shell_redirect(cms_admin_pages_target_url());
        }
        // Page/Post edit routes use the local EditorJS runtime by default; fallback is handled client-side only after init failure.
        $useEditorJs = true;
        $pageAssets = [];

        $pageAssets = EditorJsService::getInstance()->getPageAssets();

        $pageAssets['css'] = $pageAssets['css'] ?? [];
        $pageAssets['js'] = $pageAssets['js'] ?? [];
        if (!class_exists(CoreModuleService::class) || CoreModuleService::getInstance()->isModuleEnabled('seo')) {
            $pageAssets['js'][] = cms_asset_url('js/admin-seo-editor.js');
            $pageAssets['js'][] = cms_asset_url('js/admin-link-suggestions.js');
        }
        $pageAssets['js'][] = cms_asset_url('js/admin-content-editor.js');
        // Bearbeitungssperre (ES-Module, 4.4.0).
        $pageAssets['css'][] = cms_asset_url('css/admin-editor-tools.css');
        $pageAssets['css'][] = cms_asset_url('css/admin-content-notes.css');
        $pageAssets['js'][] = cms_asset_url('js/admin-content-notes.js');
        $pageAssets['js'][] = cms_asset_url('js/admin-accessibility.js');
        $pageAssets['modules'] = [...($pageAssets['modules'] ?? []), cms_asset_url('js/post-editor/page-editor.js')];

        $id = cms_admin_pages_normalize_positive_id($_GET['id'] ?? 0);
        // Bearbeitungssperre (V50-07): die Version vor den Daten lesen, siehe EditLockService::editorState().
        $editGuardId = $id > 0 ? $id : (is_array($overrideEditData) ? cms_admin_pages_normalize_positive_id($_POST['id'] ?? 0) : 0);
        $editGuardVersion = $editGuardId > 0 && !is_array($overrideEditData) ? EditLockService::getInstance()->version(EditLockService::TYPE_PAGE, $editGuardId) : '';
        $draftState = $editGuardId > 0 ? (new DraftEditor())->state(
            new DraftKey('page', $editGuardId),
            (int) (Auth::instance()->getCurrentUser()->id ?? 0),
            is_array($overrideEditData) ? $_POST : null,
            $saveResult,
            $localeSwitch,
            $editorLocale
        ) : null;
        $editData = is_array($overrideEditData) ? $overrideEditData : $module->getEditData($id);
        // Editor mit Arbeitsfassung (4.5.0): ihre Felder statt der veröffentlichten, Status und Termine aus der Seite.
        if (!is_array($overrideEditData) && !empty($draftState['fields']) && empty($editData['isNew'])) {
            $editData = $module->formEditData(['id' => $id] + $draftState['fields'], $editorLocale, true, $editData);
        }

        if ($id > 0 && !empty($editData['isNew'])) {
            cms_admin_section_shell_flash('admin_alert', [
                'type' => 'danger',
                'message' => 'Die angeforderte Seite existiert nicht mehr. Bitte Liste neu laden.',
            ]);
            cms_admin_section_shell_redirect(cms_admin_pages_target_url());
        }

        if ($id > 0 && (string) ($editData['page']->status ?? '') === 'trash') {
            cms_admin_section_shell_flash('admin_alert', [
                'type' => 'warning',
                'message' => (string) __('trash.edit.blocked'),
            ]);
            cms_admin_section_shell_redirect(cms_admin_pages_list_url('trash'));
        }

        // Erst jetzt belegen: Fehlt der Inhalt oder das Recht daran, ist oben schon umgeleitet worden.
        $editGuardState = $editGuardId > 0 ? EditLockService::getInstance()->editorState(
            EditLockService::TYPE_PAGE,
            $editGuardId,
            (int) (Auth::instance()->getCurrentUser()->id ?? 0),
            is_array($overrideEditData) ? $_POST : null,
            $editConflict,
            $editGuardVersion
        ) : null;

        return [
            'section' => 'edit',
            'view_file' => __DIR__ . '/views/pages/edit.php',
            'page_title' => ($editData['isNew'] ? 'Neue Seite' : 'Seite bearbeiten') . ($editorLocale === 'en' ? ' · EN' : ''),
            'active_page' => 'pages',
            'page_assets' => $pageAssets,
            'template_vars' => array_replace($baseTemplateVars, [
                'useEditorJs' => $useEditorJs,
                'editData' => $editData,
                'editGuard' => $editGuardState,
                'draftState' => $draftState,
                'postEditorApiUrl' => '/admin/post-editor-api',
                'postEditorApiToken' => Security::instance()->generateToken('admin_post_editor'),
            ]),
            'data' => $editData,
        ];
    }

    $listData = $module->getListData();

    return [
        'section' => 'list',
        'view_file' => __DIR__ . '/views/pages/list.php',
        'page_title' => 'Seiten',
        'active_page' => 'pages',
        'page_assets' => [
            'css' => [],
            'js' => [],
        ],
        'template_vars' => array_replace($baseTemplateVars, [
            'listData' => $listData,
        ]),
        'data' => $listData,
    ];
}

function cms_admin_pages_resolve_module_class(): string
{
    $globalClass = 'PagesModule';
    $candidates = [
        $globalClass,
        'CMS\\Admin\\Modules\\PagesModule',
        'CMSv2\\Admin\\Modules\\PagesModule',
    ];

    foreach ($candidates as $candidate) {
        if (!class_exists($candidate, false)) {
            continue;
        }

        if ($candidate !== $globalClass && !class_exists($globalClass, false)) {
            class_alias($candidate, $globalClass);
        }

        return $globalClass;
    }

    throw new RuntimeException('PagesModule konnte nach dem Laden der Moduldatei nicht aufgelöst werden.');
}

// ─── Auth-Check ────────────────────────────────────────────────────────────
if (!cms_admin_pages_can_access()) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/pages/PagesModule.php';
$pagesModuleClass = cms_admin_pages_resolve_module_class();

$sectionPageConfig = [
    'route_path' => '/admin/pages',
    'view_file' => __DIR__ . '/views/pages/list.php',
    'page_title' => 'Seiten',
    'active_page' => 'pages',
    'csrf_action' => 'admin_pages',
    'module_file' => __DIR__ . '/modules/pages/PagesModule.php',
    'module_factory' => static fn (): PagesModule => new $pagesModuleClass(),
    'access_checker' => static fn (): bool => cms_admin_pages_can_access(),
    'request_context_resolver' => static function (PagesModule $module): array {
        $view = cms_admin_pages_normalize_view($_GET['action'] ?? 'list');
        $editorLocale = cms_admin_pages_normalize_editor_locale($_GET['lang'] ?? 'de');

        return cms_admin_pages_view_config($module, $view, null, $editorLocale);
    },
    'redirect_path_resolver' => static function (PagesModule $module, string $section, mixed $result): string {
        if (is_array($result) && isset($result['redirect_path']) && is_string($result['redirect_path'])) {
            return $result['redirect_path'];
        }

        $editorLocale = cms_admin_pages_normalize_editor_locale(
            is_array($result) && isset($result['editor_locale'])
                ? $result['editor_locale']
                : ($_POST['editor_locale'] ?? ($_GET['lang'] ?? 'de'))
        );

        if ($section === 'edit') {
            return cms_admin_pages_target_url(cms_admin_pages_normalize_positive_id($_GET['id'] ?? 0), $editorLocale, true);
        }

        return cms_admin_pages_target_url();
    },
    'post_handler' => static function (PagesModule $module, string $section, array $post): array {
        $rawPostAction = cms_admin_pages_extract_action_value($post);
        $postAction = cms_admin_pages_normalize_action($rawPostAction);
        $editorLocale = cms_admin_pages_normalize_editor_locale($post['editor_locale'] ?? ($_GET['lang'] ?? 'de'));

        if ($postAction === '') {
            return ['success' => false, 'error' => 'Unbekannte Seiten-Aktion.'];
        }

        switch ($postAction) {
            case 'switch_locale':
                $targetLocale = cms_admin_pages_resolve_switch_target_locale($rawPostAction, $editorLocale === 'en' ? 'de' : 'en');

                return [
                    'success' => true,
                    'message' => '',
                    'render_inline' => true,
                    'editor_locale' => $targetLocale,
                    'runtime_context' => cms_admin_pages_view_config(
                        $module,
                        'edit',
                        cms_admin_pages_build_inline_edit_data($module, $post),
                        $targetLocale,
                        localeSwitch: true
                    ),
                ];

            case 'save':
                $userId = Auth::instance()->getCurrentUser()->id ?? 0;
                try {
                    $result = $module->saveFromEditor($post, (int) $userId);
                } catch (\Throwable $e) {
                    // Unerwartete Fehler nicht als HTTP 500 enden lassen: Eingaben bleiben im Editor erhalten.
                    Logger::instance()->withChannel('admin.pages')->error('Seite konnte nicht gespeichert werden.', [
                        'page_id' => cms_admin_pages_normalize_positive_id($post['id'] ?? 0),
                        'exception_class' => get_debug_type($e),
                        'exception' => $e->getMessage(),
                    ]);
                    $result = ['success' => false, 'error' => 'Seite konnte nicht gespeichert werden. Bitte Logs prüfen.'];
                }
                if (!empty($result['success'])) {
                    $result['editor_locale'] = $editorLocale;
                    $result['redirect_path'] = cms_admin_pages_target_url(cms_admin_pages_normalize_positive_id($result['id'] ?? 0), $editorLocale);
                    return $result;
                }

                return [
                    'success' => false,
                    'type' => (string) ($result['type'] ?? 'danger'),
                    'error' => (string) ($result['error'] ?? 'Seite konnte nicht gespeichert werden.'),
                    'details' => is_array($result['details'] ?? null) ? $result['details'] : [],
                    'render_inline' => true,
                    'editor_locale' => $editorLocale,
                    'runtime_context' => cms_admin_pages_view_config($module, 'edit', cms_admin_pages_build_inline_edit_data($module, $post, !empty($result['draft_stored'])), $editorLocale, is_array($result['edit_conflict'] ?? null) ? $result['edit_conflict'] : null, $result),
                ];

            case 'edit_takeover':
                // „Bearbeitung übernehmen“ ohne JavaScript; mit JavaScript macht das die Editor-API. Gespeichert wird dabei nichts.
                $id = cms_admin_pages_normalize_positive_id($post['id'] ?? 0);
                if ($id < 1 || !empty($module->getEditData($id)['isNew'])) {
                    return ['success' => false, 'error' => 'Diese Seite ist nicht verfügbar.'];
                }
                EditLockService::getInstance()->takeOver(EditLockService::TYPE_PAGE, $id, (int) (Auth::instance()->getCurrentUser()->id ?? 0));

                return [
                    'success' => true,
                    'message' => 'Du bearbeitest diese Seite jetzt. Deine Eingaben stehen unverändert im Editor und sind noch nicht gespeichert.',
                    'render_inline' => true,
                    'editor_locale' => $editorLocale,
                    'runtime_context' => cms_admin_pages_view_config($module, 'edit', cms_admin_pages_build_inline_edit_data($module, $post), $editorLocale),
                ];

            case 'draft_workflow':
                // Freigabe und Vorschau-Links der Arbeitsfassung (4.5.0)
                $id = cms_admin_pages_normalize_positive_id($post['id'] ?? 0);
                if ($id < 1) {
                    return ['success' => false, 'error' => 'Ungültige Seiten-ID.'];
                }
                $result = array_diff_key((new DraftEditor())->workflow(new DraftKey('page', $id), $post, (int) (Auth::instance()->getCurrentUser()->id ?? 0)), ['draft' => 1]);
                if (!empty($result['success'])) {
                    return $result + ['redirect_path' => cms_admin_pages_target_url($id, $editorLocale)];
                }

                return [
                    'success' => false,
                    'type' => (string) ($result['type'] ?? 'danger'),
                    'error' => (string) ($result['error'] ?? ''),
                    'details' => is_array($result['details'] ?? null) ? $result['details'] : [],
                    'render_inline' => true,
                    'editor_locale' => $editorLocale,
                    'runtime_context' => cms_admin_pages_view_config($module, 'edit', cms_admin_pages_build_inline_edit_data($module, $post, !empty($result['draft_stored'])), $editorLocale, is_array($result['edit_conflict'] ?? null) ? $result['edit_conflict'] : null, $result),
                ];

            case 'copy_de_to_en':
            case 'draft_discard':
            case 'draft_revision':
                // Nach einer Ablehnung bleiben die Eingaben im Editor stehen. Arbeitsfassung (4.5.0): verwerfen oder eine frühere Version hineinladen.
                $id = cms_admin_pages_normalize_positive_id($post['id'] ?? ($_GET['id'] ?? 0));
                if ($id < 1) {
                    return ['success' => false, 'error' => $postAction === 'copy_de_to_en' ? 'Bitte die Seite zuerst speichern, bevor Inhalte nach EN kopiert werden.' : 'Ungültige Seiten-ID.'];
                }
                $userId = (int) (Auth::instance()->getCurrentUser()->id ?? 0);
                $result = match ($postAction) {
                    'copy_de_to_en' => $module->copyGermanToEnglish($id, $userId, $post),
                    'draft_discard' => (new DraftEditor())->discard(new DraftKey('page', $id), $post, $userId),
                    default => $module->loadRevisionIntoDraft($id, DraftEditor::revisionId($rawPostAction), $userId, $post),
                };
                if (!empty($result['success'])) {
                    $targetLocale = $postAction === 'copy_de_to_en' ? 'en' : $editorLocale;

                    return ['editor_locale' => $targetLocale, 'redirect_path' => cms_admin_pages_target_url($id, $targetLocale)] + $result;
                }

                return [
                    'success' => false,
                    'type' => (string) ($result['type'] ?? 'danger'),
                    'error' => (string) ($result['error'] ?? ''),
                    'render_inline' => true,
                    'editor_locale' => $editorLocale,
                    'runtime_context' => cms_admin_pages_view_config($module, 'edit', cms_admin_pages_build_inline_edit_data($module, $post), $editorLocale, null, !empty($result['draft_compare']) ? $result : null),
                ];

            case 'delete':
            case 'trash':
            case 'restore':
            case 'delete_permanently':
                $id = cms_admin_pages_normalize_positive_id($post['id'] ?? 0);
                if ($id < 1) {
                    return ['success' => false, 'error' => 'Ungültige Seiten-ID.'];
                }

                $result = match ($postAction) {
                    'restore' => $module->restore($id),
                    'delete_permanently' => $module->deletePermanently($id, cms_admin_pages_scalar_string($post['confirmed'] ?? '') === '1'),
                    default => $module->trash($id),
                };
                $result['redirect_path'] = cms_admin_pages_list_url($post['list_status'] ?? '');

                return $result;

            case 'empty_trash':
                $result = $module->emptyTrash(cms_admin_pages_scalar_string($post['confirmed'] ?? '') === '1');
                $result['redirect_path'] = cms_admin_pages_list_url('trash');

                return $result;

            case 'bulk':
                $bulkAction = cms_admin_pages_normalize_bulk_action($post['bulk_action'] ?? '');
                $bulkIds = cms_admin_pages_normalize_bulk_ids($post['ids'] ?? [], $post['bulk_ids'] ?? '');
                if ($bulkAction === '') {
                    return ['success' => false, 'error' => 'Unbekannte Bulk-Aktion für Seiten.'];
                }

                if ($bulkIds === []) {
                    return ['success' => false, 'error' => 'Bitte mindestens eine gültige Seite auswählen.'];
                }

                // Release-Paket (4.5.1): Aufgenommen wird auf der Seite der Pakete, mit dem Recht an jedem Inhalt.
                if ($bulkAction === 'add_to_release') {
                    return \CMS\Services\Content\Releases\ReleaseService::choose('page', array_values($bulkIds));
                }

                // Zugriffsregel (4.6.1): Ohne Wahl folgt zuerst die Seite mit den Regeln.
                if ($bulkAction === AccessBulk::ACTION && !array_key_exists(AccessEditor::FIELD, $post)) {
                    return AccessBulk::choose('page', array_values($bulkIds), [
                        'action' => '/admin/pages',
                        'active_page' => 'pages',
                        'fields' => ['action' => 'bulk', 'bulk_action' => AccessBulk::ACTION, 'list_status' => cms_admin_pages_scalar_string($post['list_status'] ?? ''), 'list_query' => cms_admin_pages_scalar_string($post['list_query'] ?? '')],
                        'cancel' => cms_admin_pages_list_url($post['list_status'] ?? ''),
                    ]);
                }

                $post['confirmed'] = cms_admin_pages_scalar_string($post['confirmed'] ?? '') === '1';
                $result = $module->bulkAction($bulkAction, $bulkIds, $post);
                if (!empty($result['success']) || in_array($bulkAction, ['delete', 'trash', 'restore', 'delete_permanently'], true)) {
                    $result['redirect_path'] = cms_admin_pages_list_url($post['list_status'] ?? '');
                }

                return $result;

            case 'workflow':
                // Vier-Augen-Prinzip (4.1.0, 3a): Freigeben, Zurückgeben, Einreichen, Kommentar, Vorschau-Link.
                $id = cms_admin_pages_normalize_positive_id($post['id'] ?? 0);
                $workflowAction = cms_admin_pages_scalar_string($post['workflow_action'] ?? '');
                if ($id < 1 || !in_array($workflowAction, [...CMS_ADMIN_PAGES_WORKFLOW_ACTIONS, ...CMS_ADMIN_PAGES_APPROVAL_ACTIONS], true)) {
                    return ['success' => false, 'error' => 'Ungültige Freigabe-Aktion.'];
                }
                $result = $module->workflowAction($workflowAction, $id, cms_admin_pages_scalar_string($post['workflow_comment'] ?? ''), cms_admin_pages_scalar_string($post[EditLockService::FIELD_VERSION] ?? ''), cms_admin_pages_scalar_string($post['approval_version'] ?? ''));
                if (!empty($result['success']) && $workflowAction === 'preview_link') {
                    $result['message'] = 'Vorschau-Link (gültig bis ' . (string) ($result['expires_at'] ?? '') . ', wird nur jetzt angezeigt): ' . (string) ($result['url'] ?? '');
                }
                $result['redirect_path'] = cms_admin_pages_scalar_string($post['return_to'] ?? '') === 'list'
                    ? cms_admin_pages_list_url($post['list_status'] ?? '')
                    : cms_admin_pages_target_url($id, $editorLocale);

                return $result;

            default:
                return ['success' => false, 'error' => 'Unbekannte Seiten-Aktion.'];
        }
    },
];

require __DIR__ . '/partials/section-page-shell.php';
