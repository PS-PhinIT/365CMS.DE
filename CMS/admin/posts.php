<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Posts – Entry Point
 * Route: /admin/posts
 */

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

const CMS_ADMIN_POSTS_ALLOWED_ACTIONS = ['save', 'delete', 'trash', 'restore', 'delete_permanently', 'empty_trash', 'bulk', 'save_category', 'delete_category', 'switch_locale', 'copy_de_to_en', 'draft_discard', 'draft_revision', 'draft_workflow', 'edit_takeover', 'workflow'];
const CMS_ADMIN_POSTS_LIST_STATUSES = ['published', 'scheduled', 'pending', 'draft', 'private', 'trash'];
const CMS_ADMIN_POSTS_WORKFLOW_ACTIONS = ['approve', 'return', 'submit', 'comment', 'preview_link', 'preview_revoke'];
/** Dazu mit Freigabestufen: Notfallfreigabe und „Jetzt veröffentlichen“ (4.5.1). */
const CMS_ADMIN_POSTS_APPROVAL_ACTIONS = ['emergency', 'publish'];
const CMS_ADMIN_POSTS_ALLOWED_VIEWS = ['list', 'edit'];
const CMS_ADMIN_POSTS_ALLOWED_BULK_ACTIONS = [
    'delete',
    'trash',
    'restore',
    'delete_permanently',
    'publish',
    'draft',
    'set_category',
    'clear_category',
    'set_author_display_name',
    'clear_author_display_name',
    'add_to_release',
    AccessBulk::ACTION,
];
const CMS_ADMIN_POSTS_WRITE_CAPABILITY = 'edit_all_posts';

function cms_admin_posts_can_access(): bool
{
    return (Auth::instance()->isAdmin()
        && (
            Auth::instance()->hasCapability(CMS_ADMIN_POSTS_WRITE_CAPABILITY)
            || Auth::instance()->hasCapability('edit_own_posts')
            || Auth::instance()->hasCapability('posts.view')
        )) || \CMS\Services\AdminMenu\DelegatedAdminAccess::opensEditor('posts');
}

/**
 * `reason` is only filled when the SEO AI feature is switched on but the active provider is not ready
 * for the current editor locale, so the editor can explain why the AI button is missing.
 *
 * @return array{available:bool,reason:string}
 */
function cms_admin_posts_ai_seo_metadata_state(string $editorLocale): array
{
    $editorLocale = cms_admin_posts_normalize_editor_locale($editorLocale);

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
function cms_admin_posts_ai_settings_url(): string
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

function cms_admin_posts_normalize_editor_locale(mixed $locale): string
{
    $normalizedLocale = strtolower(trim(cms_admin_posts_scalar_string($locale)));

    return in_array($normalizedLocale, ['de', 'en'], true) ? $normalizedLocale : 'de';
}

function cms_admin_posts_scalar_string(mixed $value, string $fallback = ''): string
{
    return is_scalar($value) || $value === null ? (string) ($value ?? $fallback) : $fallback;
}

/** @param array<string,mixed> $post @return array<string,mixed> */
function cms_admin_posts_sanitize_inline_post(array $post): array
{
    foreach ($post as $key => $value) {
        // Eigene Felder (V44-01) prüft CustomFieldService; Mehrfachauswahlen sind verschachtelt.
        if ($key === \CMS\Services\Content\CustomFields\CustomFieldService::FIELD_VALUES && is_array($value)) {
            continue;
        }
        if (in_array((string) $key, ['additional_category_ids', 'post_meta'], true)) {
            if (is_array($value)) {
                foreach ($value as $nestedKey => $nestedValue) {
                    if (!is_scalar($nestedValue) && $nestedValue !== null) {
                        $post[$key][$nestedKey] = '';
                    }
                }
            }
            continue;
        }

        if (!is_scalar($value) && $value !== null) {
            $post[$key] = '';
        }
    }

    return $post;
}

function cms_admin_posts_target_url(?int $id = null, string $editorLocale = 'de', bool $forceEditView = false): string
{
    $editorLocale = cms_admin_posts_normalize_editor_locale($editorLocale);

    if ($id !== null && $id > 0) {
        $target = '/admin/posts?action=edit&id=' . $id;

        if ($editorLocale === 'en') {
            $target .= '&lang=en';
        }

        return $target;
    }

    if ($forceEditView) {
        $target = '/admin/posts?action=edit';

        if ($editorLocale === 'en') {
            $target .= '&lang=en';
        }

        return $target;
    }

    return '/admin/posts';
}

/**
 * Listen-URL mit erhaltenem Statusfilter (z. B. `?status=trash` nach Papierkorb-Aktionen).
 */
function cms_admin_posts_list_url(mixed $listStatus = ''): string
{
    $listStatus = trim(cms_admin_posts_scalar_string($listStatus));

    return in_array($listStatus, CMS_ADMIN_POSTS_LIST_STATUSES, true)
        ? '/admin/posts?status=' . rawurlencode($listStatus)
        : '/admin/posts';
}

function cms_admin_posts_flash(string $type, string $message): void
{
    $_SESSION['admin_alert'] = [
        'type' => in_array($type, ['success', 'warning', 'info'], true) ? $type : 'danger',
        'message' => trim($message),
    ];
}

function cms_admin_posts_redirect(?int $id = null, string $editorLocale = 'de', bool $forceEditView = false): never
{
    header('Location: ' . cms_admin_posts_target_url($id, $editorLocale, $forceEditView));
    exit;
}

function cms_admin_posts_normalize_action(mixed $action): string
{
    $normalizedAction = trim(cms_admin_posts_scalar_string($action));

    if (str_starts_with($normalizedAction, 'switch_locale:')) {
        $normalizedAction = 'switch_locale';
    }
    if (DraftEditor::revisionId($normalizedAction) > 0) {
        $normalizedAction = 'draft_revision';
    }

    return in_array($normalizedAction, CMS_ADMIN_POSTS_ALLOWED_ACTIONS, true) ? $normalizedAction : '';
}

function cms_admin_posts_extract_action_value(array $post): string
{
    // Die Schaltflächen der Freigabe nennen ein eigenes Feld: Vor dem Formular ginge ihnen sonst dessen verstecktes `_action` vor.
    return DraftEditor::workflowStep($post) !== '' ? 'draft_workflow' : trim(cms_admin_posts_scalar_string($post['_action'] ?? $post['action'] ?? ''));
}

function cms_admin_posts_resolve_switch_target_locale(mixed $actionValue, mixed $fallbackLocale = 'de'): string
{
    $fallbackLocale = cms_admin_posts_normalize_editor_locale($fallbackLocale);
    $normalizedActionValue = trim(cms_admin_posts_scalar_string($actionValue));

    if (preg_match('/^switch_locale:(de|en)$/', $normalizedActionValue, $matches) === 1) {
        return cms_admin_posts_normalize_editor_locale($matches[1] ?? $fallbackLocale);
    }

    return $fallbackLocale;
}

function cms_admin_posts_normalize_view(mixed $view): string
{
    $normalizedView = trim(cms_admin_posts_scalar_string($view));

    return in_array($normalizedView, CMS_ADMIN_POSTS_ALLOWED_VIEWS, true) ? $normalizedView : 'list';
}

function cms_admin_posts_normalize_positive_id(mixed $id): int
{
    $normalizedId = filter_var(cms_admin_posts_scalar_string($id), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    return $normalizedId === false ? 0 : (int) $normalizedId;
}

function cms_admin_posts_normalize_bulk_action(mixed $bulkAction): string
{
    $normalizedBulkAction = trim(cms_admin_posts_scalar_string($bulkAction));

    return in_array($normalizedBulkAction, CMS_ADMIN_POSTS_ALLOWED_BULK_ACTIONS, true) ? $normalizedBulkAction : '';
}

/**
 * @return array<int,int>
 */
function cms_admin_posts_normalize_bulk_ids(mixed $ids): array
{
    $normalizedIds = [];

    foreach ((array) $ids as $id) {
        $normalizedId = cms_admin_posts_normalize_positive_id($id);
        if ($normalizedId > 0) {
            $normalizedIds[$normalizedId] = $normalizedId;
        }

        if (count($normalizedIds) >= 200) {
            break;
        }
    }

    return array_values($normalizedIds);
}

function cms_admin_posts_can_run_action(string $action): bool
{
    // SEC-410-24: Kategorien wirken auf alle Beiträge – dafür reicht „eigene Beiträge bearbeiten“ nicht. Sie bleiben Administratoren vorbehalten.
    if (in_array($action, ['save_category', 'delete_category'], true)) {
        return Auth::instance()->isAdmin() && (Auth::instance()->hasCapability(CMS_ADMIN_POSTS_WRITE_CAPABILITY) || Auth::instance()->hasCapability('manage_settings'));
    }
    // SEC-410-27: Schreibaktionen nicht mit reinem Leserecht (posts.view).
    if (in_array($action, ['copy_de_to_en', 'draft_discard', 'draft_revision', 'draft_workflow', 'edit_takeover'], true)) {
        return Auth::instance()->hasCapability(CMS_ADMIN_POSTS_WRITE_CAPABILITY) || Auth::instance()->hasCapability('edit_own_posts');
    }

    return $action !== ''
        && (
            Auth::instance()->hasCapability(CMS_ADMIN_POSTS_WRITE_CAPABILITY)
            || Auth::instance()->hasCapability('edit_own_posts')
            || Auth::instance()->hasCapability('posts.view')
        );
}

/**
 * @return list<string>
 */
function cms_admin_posts_module_contract_methods(): array
{
    return [
        'getListData',
        'getEditData',
        'formEditData',
        'save',
        'saveFromEditor',
        'copyGermanToEnglish',
        'delete',
        'trash',
        'restore',
        'deletePermanently',
        'emptyTrash',
        'bulkAction',
        'workflowAction',
        'saveCategory',
        'deleteCategory',
    ];
}

function cms_admin_posts_module_matches_contract(mixed $module): bool
{
    if (!is_object($module)) {
        return false;
    }

    foreach (cms_admin_posts_module_contract_methods() as $method) {
        if (!method_exists($module, $method)) {
            return false;
        }
    }

    return true;
}

function cms_admin_posts_reflection_matches_contract(\ReflectionClass $reflection): bool
{
    if (!$reflection->isInstantiable()) {
        return false;
    }

    foreach (cms_admin_posts_module_contract_methods() as $method) {
        if (!$reflection->hasMethod($method) || !$reflection->getMethod($method)->isPublic()) {
            return false;
        }
    }

    return true;
}

/**
 * Editor-Daten aus den Eingaben, nach abgelehntem Speichern und beim Sprachwechsel.
 *
 * @param bool $draftStored Die Eingaben stehen schon in der Arbeitsfassung: Dann zeigt der Editor sie samt den Änderungen anderer.
 */
function cms_admin_posts_build_inline_edit_data(object $module, array $post, bool $draftStored = false): array
{
    $post = cms_admin_posts_sanitize_inline_post($post);
    $post['id'] = cms_admin_posts_normalize_positive_id($post['id'] ?? 0);
    $editorLocale = cms_admin_posts_normalize_editor_locale($post['editor_locale'] ?? ($_GET['lang'] ?? 'de'));
    [$post, $bothLocales] = $post['id'] > 0
        ? (new DraftEditor())->formInput(new DraftKey('post', $post['id']), $post, (int) (Auth::instance()->getCurrentUser()->id ?? 0), $editorLocale, $draftStored)
        : [$post, false];

    return $module->formEditData($post, $editorLocale, $bothLocales);
}

function cms_admin_posts_view_config(object $module, string $view, ?array $overrideEditData = null, string $editorLocale = 'de', ?array $editConflict = null, ?array $saveResult = null, bool $localeSwitch = false): array
{
    $normalizedView = cms_admin_posts_normalize_view($view);
    $editorLocale = cms_admin_posts_normalize_editor_locale($editorLocale);
    // KI und Übersetzungsdienst bleiben Administratoren vorbehalten.
    $isAdmin = Auth::instance()->isAdmin();
    // Übersetzungsdienst (4.4.0, V44-11.4): nur in der EN-Ansicht und nur, wenn er eingerichtet ist.
    $translationService = $isAdmin && $editorLocale === 'en' && \CMS\Services\Content\Translation\TranslationEditorService::canEdit('post')
        ? \CMS\Services\Content\Translation\MachineTranslationService::getInstance()->status() : ['ready' => false, 'label' => ''];
    $translationServiceLabel = $translationService['ready'] ? $translationService['label'] : '';
    $aiTranslationEnabled = $isAdmin && (!class_exists(CoreModuleService::class)
        || CoreModuleService::getInstance()->isModuleEnabled('ai_services'));
    $aiSeoMetadataState = $isAdmin ? cms_admin_posts_ai_seo_metadata_state($editorLocale) : ['available' => false, 'reason' => ''];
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
        'aiSettingsUrl' => $isAdmin ? cms_admin_posts_ai_settings_url() : '',
        'aiSeoMetadataToken' => $aiSeoMetadataEnabled ? Security::instance()->generateToken('admin_ai_seo_metadata') : '',
        'aiSeoMetadataUrl' => $aiSeoMetadataEnabled ? '/admin/ai-generate-seo-metadata' : '',
        'editorLocale' => $editorLocale,
        'useEditorJs' => false,
    ];

    if ($normalizedView === 'edit') {
        $id = cms_admin_posts_normalize_positive_id($_GET['id'] ?? 0);
        if ($id === 0 && !is_array($overrideEditData) && !\CMS\Services\Content\Access\ContentRights::allowsAny(\CMS\Services\Content\Access\RightsActor::current(), \CMS\Services\Content\Access\ContentRights::CREATE, 'post')) {
            cms_admin_posts_flash('danger', (string) __('content_editors.no_create'));
            cms_admin_posts_redirect();
        }
        // Bearbeitungssperre (V50-07): die Version vor den Daten lesen, siehe EditLockService::editorState().
        $editGuardId = $id > 0 ? $id : (is_array($overrideEditData) ? cms_admin_posts_normalize_positive_id($_POST['id'] ?? 0) : 0);
        $editGuardVersion = $editGuardId > 0 && !is_array($overrideEditData) ? EditLockService::getInstance()->version(EditLockService::TYPE_POST, $editGuardId) : '';
        $draftState = $editGuardId > 0 ? (new DraftEditor())->state(
            new DraftKey('post', $editGuardId),
            (int) (Auth::instance()->getCurrentUser()->id ?? 0),
            is_array($overrideEditData) ? $_POST : null,
            $saveResult,
            $localeSwitch,
            $editorLocale
        ) : null;
        $editData = is_array($overrideEditData) ? $overrideEditData : $module->getEditData($id);
        // Editor mit Arbeitsfassung (4.5.0): ihre Felder statt der veröffentlichten, Status und Termine aus dem Beitrag.
        if (!is_array($overrideEditData) && !empty($draftState['fields']) && empty($editData['isNew'])) {
            $editData = $module->formEditData(['id' => $id] + $draftState['fields'], $editorLocale, true, $editData);
        }

        if ($id > 0 && !empty($editData['isNew'])) {
            cms_admin_posts_flash('danger', 'Der angeforderte Beitrag existiert nicht mehr. Bitte Liste neu laden.');
            cms_admin_posts_redirect();
        }

        if ($id > 0 && (string) ($editData['post']['status'] ?? '') === 'trash') {
            cms_admin_posts_flash('warning', (string) __('trash.edit.blocked'));
            header('Location: ' . cms_admin_posts_list_url('trash'));
            exit;
        }

        // Page/Post edit routes use the local EditorJS runtime by default; fallback is handled client-side only after init failure.
        $useEditorJs = true;
        $pageAssets = [];

        $pageAssets = EditorJsService::getInstance()->getPageAssets();

        $pageAssets['css'] = $pageAssets['css'] ?? [];
        $pageAssets['js'] = $pageAssets['js'] ?? [];
        $pageAssets['modules'] = $pageAssets['modules'] ?? [];
        if (!class_exists(CoreModuleService::class) || CoreModuleService::getInstance()->isModuleEnabled('seo')) {
            $pageAssets['js'][] = cms_asset_url('js/admin-seo-editor.js');
            $pageAssets['js'][] = cms_asset_url('js/admin-link-suggestions.js');
        }
        $pageAssets['js'][] = cms_asset_url('js/admin-content-editor.js');
        // Editor-Layout, Veröffentlichungs-Checkliste, Fokusmodus, Autosave und Revisionen (ES-Module, 4.0.0).
        $pageAssets['css'][] = cms_asset_url('css/admin-post-editor.css');
        $pageAssets['css'][] = cms_asset_url('css/admin-editor-tools.css');
        $pageAssets['css'][] = cms_asset_url('css/admin-content-notes.css');
        $pageAssets['js'][] = cms_asset_url('js/admin-content-notes.js');
        $pageAssets['js'][] = cms_asset_url('js/admin-accessibility.js');
        $pageAssets['modules'][] = cms_asset_url('js/post-editor/editor.js');

        // Erst jetzt belegen: Fehlt der Inhalt oder das Recht daran, ist oben schon umgeleitet worden.
        $editGuardState = $editGuardId > 0 ? EditLockService::getInstance()->editorState(
            EditLockService::TYPE_POST,
            $editGuardId,
            (int) (Auth::instance()->getCurrentUser()->id ?? 0),
            is_array($overrideEditData) ? $_POST : null,
            $editConflict,
            $editGuardVersion
        ) : null;

        return [
            'section' => 'edit',
            'view_file' => __DIR__ . '/views/posts/edit.php',
            'page_title' => (!empty($editData['isNew']) ? 'Neuer Beitrag' : 'Beitrag bearbeiten') . ($editorLocale === 'en' ? ' · EN' : ''),
            'active_page' => 'posts',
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
        'view_file' => __DIR__ . '/views/posts/list.php',
        'page_title' => 'Beiträge',
        'active_page' => 'posts',
        'page_assets' => [],
        'template_vars' => array_replace($baseTemplateVars, [
            'listData' => $listData,
        ]),
        'data' => $listData,
    ];
}

function cms_admin_posts_resolve_module_class(string $moduleFile = __DIR__ . '/modules/posts/PostsModule.php'): string
{
    $moduleFile = realpath($moduleFile) ?: $moduleFile;
    $candidates = [
        'PostsModule',
        'CMS\\Admin\\Modules\\PostsModule',
        'CMSv2\\Admin\\Modules\\PostsModule',
    ];

    foreach ($candidates as $candidate) {
        if (!class_exists($candidate, false)) {
            continue;
        }

        try {
            $reflection = new \ReflectionClass($candidate);
        } catch (\ReflectionException) {
            continue;
        }

        if (!cms_admin_posts_reflection_matches_contract($reflection)) {
            continue;
        }

        return $candidate;
    }

    foreach (get_declared_classes() as $declaredClass) {
        try {
            $reflection = new \ReflectionClass($declaredClass);
        } catch (\ReflectionException) {
            continue;
        }

        $reflectionFile = $reflection->getFileName();
        if ($reflectionFile === false) {
            continue;
        }

        $reflectionFile = realpath($reflectionFile) ?: $reflectionFile;
        if ($reflectionFile !== $moduleFile) {
            continue;
        }

        if (!cms_admin_posts_reflection_matches_contract($reflection)) {
            continue;
        }

        return $declaredClass;
    }

    return '';
}

function cms_admin_posts_create_module(string $moduleFile = __DIR__ . '/modules/posts/PostsModule.php'): object
{
    $resolvedModuleFile = realpath($moduleFile) ?: $moduleFile;
    if (!is_file($resolvedModuleFile)) {
        throw new RuntimeException('PostsModule-Datei wurde nicht gefunden.');
    }

    $moduleClass = cms_admin_posts_resolve_module_class($resolvedModuleFile);
    if ($moduleClass === '') {
        require $resolvedModuleFile;
        $moduleClass = cms_admin_posts_resolve_module_class($resolvedModuleFile);
    }

    if ($moduleClass === '') {
        throw new RuntimeException('PostsModule konnte nach dem Laden der Moduldatei nicht aufgelöst werden.');
    }

    $module = new $moduleClass();
    if (!cms_admin_posts_module_matches_contract($module)) {
        throw new RuntimeException('PostsModule-Vertrag ist unvollständig oder inkompatibel.');
    }

    return $module;
}

if (!cms_admin_posts_can_access()) {
    header('Location: /');
    exit;
}

$postsModuleFile = __DIR__ . '/modules/posts/PostsModule.php';

$sectionPageConfig = [
    'route_path' => '/admin/posts',
    'view_file' => __DIR__ . '/views/posts/list.php',
    'page_title' => 'Beiträge',
    'active_page' => 'posts',
    'csrf_action' => 'admin_posts',
    'module_file' => $postsModuleFile,
    'module_factory' => static fn (): object => cms_admin_posts_create_module($postsModuleFile),
    'access_checker' => static fn (): bool => cms_admin_posts_can_access(),
    'request_context_resolver' => static function (object $module): array {
        $view = cms_admin_posts_normalize_view($_GET['action'] ?? 'list');
        $editorLocale = cms_admin_posts_normalize_editor_locale($_GET['lang'] ?? 'de');

        return cms_admin_posts_view_config($module, $view, null, $editorLocale);
    },
    'redirect_path_resolver' => static function (object $module, string $section, mixed $result): string {
        if (is_array($result) && isset($result['redirect_path']) && is_string($result['redirect_path'])) {
            return $result['redirect_path'];
        }

        $editorLocale = cms_admin_posts_normalize_editor_locale(
            is_array($result) && isset($result['editor_locale'])
                ? $result['editor_locale']
                : ($_POST['editor_locale'] ?? ($_GET['lang'] ?? 'de'))
        );

        if ($section === 'edit') {
            return cms_admin_posts_target_url(cms_admin_posts_normalize_positive_id($_GET['id'] ?? 0), $editorLocale, true);
        }

        return cms_admin_posts_target_url();
    },
    'post_handler' => static function (object $module, string $section, array $post): array {
        $rawPostAction = cms_admin_posts_extract_action_value($post);
        $postAction = cms_admin_posts_normalize_action($rawPostAction);
        $editorLocale = cms_admin_posts_normalize_editor_locale($post['editor_locale'] ?? ($_GET['lang'] ?? 'de'));

        if ($postAction === '') {
            return ['success' => false, 'error' => 'Unbekannte Beitrags-Aktion.'];
        }

        if (!cms_admin_posts_can_run_action($postAction)) {
            return ['success' => false, 'error' => 'Keine Berechtigung für diese Beitrags-Aktion.'];
        }

        switch ($postAction) {
            case 'switch_locale':
                $targetLocale = cms_admin_posts_resolve_switch_target_locale($rawPostAction, $editorLocale === 'en' ? 'de' : 'en');

                return [
                    'success' => true,
                    'message' => '',
                    'render_inline' => true,
                    'editor_locale' => $targetLocale,
                    'runtime_context' => cms_admin_posts_view_config(
                        $module,
                        'edit',
                        cms_admin_posts_build_inline_edit_data($module, $post),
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
                    Logger::instance()->withChannel('admin.posts')->error('Beitrag konnte nicht gespeichert werden.', [
                        'post_id' => cms_admin_posts_normalize_positive_id($post['id'] ?? 0),
                        'exception_class' => get_debug_type($e),
                        'exception' => $e->getMessage(),
                    ]);
                    $result = ['success' => false, 'error' => 'Beitrag konnte nicht gespeichert werden. Bitte Logs prüfen.'];
                }
                if (!empty($result['success'])) {
                    $result['editor_locale'] = $editorLocale;
                    $result['redirect_path'] = cms_admin_posts_target_url(cms_admin_posts_normalize_positive_id($result['id'] ?? 0), $editorLocale);
                    return $result;
                }

                return [
                    'success' => false,
                    'type' => (string) ($result['type'] ?? 'danger'),
                    'error' => (string) ($result['error'] ?? 'Beitrag konnte nicht gespeichert werden.'),
                    'details' => is_array($result['details'] ?? null) ? $result['details'] : [],
                    'render_inline' => true,
                    'editor_locale' => $editorLocale,
                    'runtime_context' => cms_admin_posts_view_config($module, 'edit', cms_admin_posts_build_inline_edit_data($module, $post, !empty($result['draft_stored'])), $editorLocale, is_array($result['edit_conflict'] ?? null) ? $result['edit_conflict'] : null, $result),
                ];

            case 'edit_takeover':
                // „Bearbeitung übernehmen“ ohne JavaScript; mit JavaScript macht das die Editor-API. Gespeichert wird dabei nichts.
                $id = cms_admin_posts_normalize_positive_id($post['id'] ?? 0);
                if ($id < 1 || !empty($module->getEditData($id)['isNew'])) {
                    return ['success' => false, 'error' => 'Dieser Beitrag ist nicht verfügbar.'];
                }
                EditLockService::getInstance()->takeOver(EditLockService::TYPE_POST, $id, (int) (Auth::instance()->getCurrentUser()->id ?? 0));

                return [
                    'success' => true,
                    'message' => 'Du bearbeitest diesen Beitrag jetzt. Deine Eingaben stehen unverändert im Editor und sind noch nicht gespeichert.',
                    'render_inline' => true,
                    'editor_locale' => $editorLocale,
                    'runtime_context' => cms_admin_posts_view_config($module, 'edit', cms_admin_posts_build_inline_edit_data($module, $post), $editorLocale),
                ];

            case 'draft_workflow':
                // Freigabe und Vorschau-Links der Arbeitsfassung (4.5.0)
                $id = cms_admin_posts_normalize_positive_id($post['id'] ?? 0);
                if ($id < 1) {
                    return ['success' => false, 'error' => 'Ungültige Beitrags-ID.'];
                }
                $result = array_diff_key((new DraftEditor())->workflow(new DraftKey('post', $id), $post, (int) (Auth::instance()->getCurrentUser()->id ?? 0)), ['draft' => 1]);
                if (!empty($result['success'])) {
                    return $result + ['redirect_path' => cms_admin_posts_target_url($id, $editorLocale)];
                }

                return [
                    'success' => false,
                    'type' => (string) ($result['type'] ?? 'danger'),
                    'error' => (string) ($result['error'] ?? ''),
                    'details' => is_array($result['details'] ?? null) ? $result['details'] : [],
                    'render_inline' => true,
                    'editor_locale' => $editorLocale,
                    'runtime_context' => cms_admin_posts_view_config($module, 'edit', cms_admin_posts_build_inline_edit_data($module, $post, !empty($result['draft_stored'])), $editorLocale, is_array($result['edit_conflict'] ?? null) ? $result['edit_conflict'] : null, $result),
                ];

            case 'copy_de_to_en':
            case 'draft_discard':
            case 'draft_revision':
                // Nach einer Ablehnung bleiben die Eingaben im Editor stehen. Arbeitsfassung (4.5.0): verwerfen oder eine frühere Version hineinladen.
                $id = cms_admin_posts_normalize_positive_id($post['id'] ?? ($_GET['id'] ?? 0));
                if ($id < 1) {
                    return ['success' => false, 'error' => $postAction === 'copy_de_to_en' ? 'Bitte den Beitrag zuerst speichern, bevor Inhalte nach EN kopiert werden.' : 'Ungültige Beitrags-ID.'];
                }
                $userId = (int) (Auth::instance()->getCurrentUser()->id ?? 0);
                $result = match ($postAction) {
                    'copy_de_to_en' => $module->copyGermanToEnglish($id, $userId, $post),
                    'draft_discard' => (new DraftEditor())->discard(new DraftKey('post', $id), $post, $userId),
                    default => $module->loadRevisionIntoDraft($id, DraftEditor::revisionId($rawPostAction), $userId, $post),
                };
                if (!empty($result['success'])) {
                    return $result + ['redirect_path' => cms_admin_posts_target_url($id, $postAction === 'copy_de_to_en' ? 'en' : $editorLocale)];
                }

                return [
                    'success' => false,
                    'type' => (string) ($result['type'] ?? 'danger'),
                    'error' => (string) ($result['error'] ?? ''),
                    'render_inline' => true,
                    'editor_locale' => $editorLocale,
                    'runtime_context' => cms_admin_posts_view_config($module, 'edit', cms_admin_posts_build_inline_edit_data($module, $post), $editorLocale, null, !empty($result['draft_compare']) ? $result : null),
                ];

            case 'delete':
            case 'trash':
            case 'restore':
            case 'delete_permanently':
                $id = cms_admin_posts_normalize_positive_id($post['id'] ?? 0);
                if ($id < 1) {
                    return ['success' => false, 'error' => 'Ungültige Beitrags-ID.'];
                }

                $result = match ($postAction) {
                    'restore' => $module->restore($id),
                    'delete_permanently' => $module->deletePermanently($id, cms_admin_posts_scalar_string($post['confirmed'] ?? '') === '1'),
                    default => $module->trash($id),
                };
                $result['redirect_path'] = cms_admin_posts_list_url($post['list_status'] ?? '');

                return $result;

            case 'empty_trash':
                $result = $module->emptyTrash(cms_admin_posts_scalar_string($post['confirmed'] ?? '') === '1');
                $result['redirect_path'] = cms_admin_posts_list_url('trash');

                return $result;

            case 'bulk':
                $bulkAction = cms_admin_posts_normalize_bulk_action($post['bulk_action'] ?? '');
                $ids = cms_admin_posts_normalize_bulk_ids($post['ids'] ?? []);
                if ($bulkAction === '') {
                    return ['success' => false, 'error' => 'Unbekannte Bulk-Aktion für Beiträge.'];
                }

                if ($ids === []) {
                    return ['success' => false, 'error' => 'Bitte mindestens einen gültigen Beitrag auswählen.'];
                }

                // Release-Paket (4.5.1): Aufgenommen wird auf der Seite der Pakete, mit dem Recht an jedem Inhalt.
                if ($bulkAction === 'add_to_release') {
                    return \CMS\Services\Content\Releases\ReleaseService::choose('post', array_values($ids));
                }

                // Zugriffsregel (4.6.1): Ohne Wahl folgt zuerst die Seite mit den Regeln.
                if ($bulkAction === AccessBulk::ACTION && !array_key_exists(AccessEditor::FIELD, $post)) {
                    return AccessBulk::choose('post', array_values($ids), [
                        'action' => '/admin/posts',
                        'active_page' => 'posts',
                        'fields' => ['action' => 'bulk', 'bulk_action' => AccessBulk::ACTION, 'list_status' => cms_admin_posts_scalar_string($post['list_status'] ?? ''), 'list_query' => cms_admin_posts_scalar_string($post['list_query'] ?? '')],
                        'cancel' => cms_admin_posts_list_url($post['list_status'] ?? ''),
                    ]);
                }

                $post['confirmed'] = cms_admin_posts_scalar_string($post['confirmed'] ?? '') === '1';
                $result = $module->bulkAction($bulkAction, $ids, $post);
                if (!empty($result['success']) || in_array($bulkAction, ['delete', 'trash', 'restore', 'delete_permanently'], true)) {
                    $result['redirect_path'] = cms_admin_posts_list_url($post['list_status'] ?? '');
                }

                return $result;

            case 'workflow':
                // Vier-Augen-Prinzip (4.1.0, 3a): Freigeben, Zurückgeben, Einreichen, Kommentar, Vorschau-Link.
                $id = cms_admin_posts_normalize_positive_id($post['id'] ?? 0);
                $workflowAction = cms_admin_posts_scalar_string($post['workflow_action'] ?? '');
                if ($id < 1 || !in_array($workflowAction, [...CMS_ADMIN_POSTS_WORKFLOW_ACTIONS, ...CMS_ADMIN_POSTS_APPROVAL_ACTIONS], true)) {
                    return ['success' => false, 'error' => 'Ungültige Freigabe-Aktion.'];
                }
                $result = $module->workflowAction($workflowAction, $id, cms_admin_posts_scalar_string($post['workflow_comment'] ?? ''), cms_admin_posts_scalar_string($post[EditLockService::FIELD_VERSION] ?? ''), cms_admin_posts_scalar_string($post['approval_version'] ?? ''));
                if (!empty($result['success']) && $workflowAction === 'preview_link') {
                    $result['message'] = 'Vorschau-Link (gültig bis ' . (string) ($result['expires_at'] ?? '') . ', wird nur jetzt angezeigt): ' . (string) ($result['url'] ?? '');
                }
                $result['redirect_path'] = cms_admin_posts_scalar_string($post['return_to'] ?? '') === 'list'
                    ? cms_admin_posts_list_url($post['list_status'] ?? '')
                    : cms_admin_posts_target_url($id, $editorLocale);

                return $result;

            case 'save_category':
                return $module->saveCategory($post);

            case 'delete_category':
                $catId = cms_admin_posts_normalize_positive_id($post['cat_id'] ?? 0);
                $replacementCategoryId = cms_admin_posts_normalize_positive_id($post['replacement_category_id'] ?? 0);
                if ($catId < 1) {
                    return ['success' => false, 'error' => 'Ungültige Kategorie-ID.'];
                }

                return $module->deleteCategory($catId, $replacementCategoryId);

            default:
                return ['success' => false, 'error' => 'Unbekannte Beitrags-Aktion.'];
        }
    },
];

require __DIR__ . '/partials/section-page-shell.php';
