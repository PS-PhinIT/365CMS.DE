<?php
declare(strict_types=1);

/**
 * Übersetzungen – Status je Inhalt und Sprache (fehlt / aktuell / veraltet)
 * Route: /admin/translations[?type=post|page][&locale=en][&status=…][&q=…][&page=n]
 *        /admin/translations?action=edit&type=…&id=…&locale=… (4.4.0: Sprachfassung bearbeiten; Englisch nur SEO-Angaben)
 *
 *        /admin/translations?action=glossary (4.4.2: Fachglossar, mit &export=csv als Datei)
 *        /admin/translations?action=xliff&type=…&locale=…[&id=…][&scope=all][&q=…] (4.4.2: Datei für Übersetzungsbüros)
 *
 * Aktionen (POST, CSRF): `create` (Englisch: DE → EN kopieren über die bestehenden Modul-Methoden; weitere Sprachen: Entwurf mit
 * dem deutschen Text), `mark_current`, `save`, `restore`, `delete` und `save_locales` (Inhaltssprachen); für Arbeitsfassungen (4.5.0)
 * `_action=draft_discard` und `_action=draft_revision:<id>`.
 * „Mit KI übersetzen“ öffnet den Editor in der Zielsprache und startet die vorhandene KI-Übersetzung; das Ergebnis
 * erscheint als Vorschau und wird nie automatisch veröffentlicht.
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Services\TranslationStatusService;

const CMS_ADMIN_TRANSLATIONS_CAPABILITY = 'manage_translations';
/** Ansichten und Aktionen, die für die ganze Website gelten oder den Übersetzungsdienst nutzen: nur für Administratoren. */
const CMS_ADMIN_TRANSLATIONS_ADMIN_VIEWS = ['terms', 'hub', 'glossary'];
const CMS_ADMIN_TRANSLATIONS_ADMIN_ACTIONS = ['save_locales', 'save_terms', 'save_hub', 'save_service', 'save_glossary', 'delete_glossary', 'import_glossary', 'translate', 'translate_batch', 'suggest', 'suggest_terms', 'suggest_hub'];

function cms_admin_translations_can_access(): bool
{
    return (Auth::instance()->isAdmin() && Auth::instance()->hasCapability(CMS_ADMIN_TRANSLATIONS_CAPABILITY)) || \CMS\Services\AdminMenu\DelegatedAdminAccess::opensEditor('translations');
}

/** @return list<string> */
function cms_admin_translations_types(): array
{
    $types = [];
    if (Auth::instance()->hasCapability('edit_all_posts')) {
        $types[] = 'post';
    }
    if (Auth::instance()->hasCapability('manage_pages')) {
        $types[] = 'page';
    }
    if (cms_admin_translations_entry_types() !== []) {
        $types[] = 'content_entry';
    }
    foreach (\CMS\Services\Content\Translation\FeatureTranslation::CAPABILITIES as $type => $capability) {
        if (Auth::instance()->hasCapability($capability)) {
            $types[] = $type;
        }
    }

    return $types;
}

/** @return list<int> Inhaltstypen, deren Einträge das Konto verwalten darf */
function cms_admin_translations_entry_types(): array
{
    static $ids = null;

    return $ids ??= array_values(array_map(
        static fn ($type): int => $type->id,
        array_filter(\CMS\Services\Content\Types\ContentTypeRepository::getInstance()->active(), \CMS\Services\Content\Types\ContentEntryService::canManage(...))
    ));
}

if (!cms_admin_translations_can_access()) {
    header('Location: /');
    exit;
}

require_once __DIR__ . '/modules/translations/TranslationsModule.php';

function cms_admin_translations_ai_enabled(): bool
{
    try {
        return Auth::instance()->isAdmin() && \CMS\Services\CoreModuleService::getInstance()->isModuleEnabled('ai_services')
            && (Auth::instance()->hasCapability('manage_ai_services') || Auth::instance()->hasCapability('use_ai_translation')
                || Auth::instance()->hasCapability('edit_all_posts') || Auth::instance()->hasCapability('manage_pages'));
    } catch (\Throwable) {
        return false;
    }
}

$sectionPageConfig = [
    'section' => 'translations',
    'route_path' => '/admin/translations',
    'view_file' => __DIR__ . '/views/content/translations.php',
    'page_title' => __('translations_status.title'),
    'active_page' => 'translations',
    'csrf_action' => 'admin_translations',
    'module_factory' => static fn (): TranslationStatusService => TranslationStatusService::getInstance(),
    'request_context_resolver' => static function (): array {
        $action = $_GET['action'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || !in_array($action, ['edit', 'terms', 'hub', 'glossary', 'xliff'], true)) {
            return [];
        }
        if (in_array($action, CMS_ADMIN_TRANSLATIONS_ADMIN_VIEWS, true) && !Auth::instance()->isAdmin()) {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('translations_status.error.not_found')];
            header('Location: ' . TranslationsModule::ROUTE, true, 303);
            exit;
        }
        $scalar = static fn (string $key): string => is_scalar($_GET[$key] ?? null) ? (string) $_GET[$key] : '';
        $module = new TranslationsModule();
        if ($action === 'xliff') {
            $error = $module->streamXliff($scalar('type'), (int) $scalar('id'), $scalar('locale'), $scalar('scope'), mb_substr($scalar('q'), 0, 100), cms_admin_translations_types(), cms_admin_translations_entry_types());
            $_SESSION['admin_alert'] = ['type' => 'warning', 'message' => $error];
            header('Location: ' . TranslationsModule::ROUTE, true, 303);
            exit;
        }
        if ($action === 'glossary' && $scalar('export') === 'csv') {
            $module->streamGlossary();
        }
        $context = match ($action) {
            'glossary' => $module->glossaryContext($scalar('id'), $scalar('q'), (int) $scalar('page')),
            'terms' => $module->termsContext($scalar('type'), $scalar('locale'), $scalar('q'), (int) $scalar('page')),
            'hub' => $module->hubContext((int) $scalar('id'), $scalar('locale')),
            default => $module->editContext($scalar('type'), (int) $scalar('id'), $scalar('locale')),
        };
        if ($context === null) {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('translations_status.error.not_found')];
            header('Location: ' . TranslationsModule::ROUTE, true, 303);
            exit;
        }

        return $context;
    },
    'data_loader' => static function (TranslationStatusService $service): array {
        $types = cms_admin_translations_types();
        $scalar = static fn (string $key): string => is_scalar($_GET[$key] ?? null) ? trim((string) $_GET[$key]) : '';
        $filters = [
            'types' => $types,
            'entry_types' => cms_admin_translations_entry_types(),
            'type' => in_array($scalar('type'), $types, true) ? $scalar('type') : '',
            'locale' => in_array($scalar('locale'), $service->locales(), true) ? $scalar('locale') : '',
            'status' => in_array($scalar('status'), TranslationStatusService::STATUSES, true) ? $scalar('status') : '',
            'search' => mb_substr(\CMS\PlainText::stripTags($scalar('q')), 0, 100),
        ];

        return [
            'available' => $service->isAvailable(),
            'filters' => $filters,
            'types' => $types,
            'locales' => $service->locales(),
            'languages' => ($module = new TranslationsModule())->localeData(),
            'is_admin' => $isAdmin = Auth::instance()->isAdmin(),
            'texts' => $isAdmin ? $module->textOverview() : [],
            'hubs' => $isAdmin ? $module->hubs() : [],
            'service' => $isAdmin ? $module->serviceData() : ['ready' => false, 'label' => ''],
            'glossary_terms' => $isAdmin ? count(\CMS\Services\Content\Translation\TranslationGlossary::getInstance()->terms()) : 0,
            'ai' => cms_admin_translations_ai_enabled(),
            'result' => $service->matrix($filters, max(1, (int) $scalar('page'))),
        ];
    },
    'access_checker' => static fn (): bool => cms_admin_translations_can_access(),
    'access_denied_route' => '/',
    'redirect_path_resolver' => static function ($module, string $section, mixed $result = null): string {
        $return = is_array($result) && is_string($result['__redirect'] ?? null) ? (string) $result['__redirect'] : '';

        return str_starts_with($return, '/admin/translations') && !preg_match('/[\r\n\\\\]/', $return) ? $return : '/admin/translations';
    },
    'invalid_token_message' => __('translations_status.error.token'),
    'unknown_action_message' => __('translations_status.error.action'),
    'post_handler' => static function (TranslationStatusService $service, string $section, array $post): array {
        $type = is_scalar($post['type'] ?? null) ? (string) $post['type'] : '';
        $id = (int) ($post['id'] ?? 0);
        $locale = is_scalar($post['locale'] ?? null) ? (string) $post['locale'] : 'en';
        $return = is_scalar($post['return'] ?? null) ? (string) $post['return'] : '/admin/translations';
        $userId = (int) (Auth::instance()->currentUser()->id ?? 0);
        $action = is_scalar($post['action'] ?? null) ? (string) $post['action'] : '';
        if (in_array($action, CMS_ADMIN_TRANSLATIONS_ADMIN_ACTIONS, true) && !Auth::instance()->isAdmin()) {
            return ['success' => false, 'error' => __('content_editors.admin_only'), '__redirect' => TranslationsModule::ROUTE];
        }
        $module = new TranslationsModule();
        // Schaltflächen der Arbeitsfassung (4.5.0) stehen im Formular, dessen `action` sonst „save“ heißt.
        $draftAction = is_scalar($post['_action'] ?? null) ? (string) $post['_action'] : '';
        if (\CMS\Services\Content\Drafts\DraftEditor::workflowStep($post) !== '') {
            return $module->draftWorkflow($type, $id, $locale, $post) + ['__redirect' => TranslationsModule::ROUTE];
        }
        if ($draftAction === 'draft_discard' || \CMS\Services\Content\Drafts\DraftEditor::revisionId($draftAction) > 0) {
            return $module->changeDraft($type, $id, $locale, \CMS\Services\Content\Drafts\DraftEditor::revisionId($draftAction), $post) + ['__redirect' => TranslationsModule::ROUTE];
        }
        if ($action === 'approval') {
            return $module->approval($type, $id, $locale, $post) + ['__redirect' => TranslationsModule::ROUTE];
        }
        if ($action === 'save_locales') {
            return $module->saveLocales($post) + ['__redirect' => TranslationsModule::ROUTE];
        }
        if ($action === 'save_terms') {
            return $module->saveTerms($type, $locale, $post) + ['__redirect' => TranslationsModule::ROUTE];
        }
        if ($action === 'save_hub') {
            return $module->saveHub($id, $locale, $post) + ['__redirect' => TranslationsModule::ROUTE];
        }
        if ($action === 'save_service') {
            return $module->saveService($post) + ['__redirect' => TranslationsModule::ROUTE];
        }
        if (in_array($action, ['save_glossary', 'delete_glossary', 'import_glossary'], true)) {
            return match ($action) {
                'save_glossary' => $module->saveGlossaryTerm($post),
                'delete_glossary' => $module->deleteGlossaryTerm(is_string($post['term'] ?? null) ? $post['term'] : ''),
                default => $module->importGlossary($_FILES['glossary_csv'] ?? null),
            };
        }
        if ($action === 'import_xliff') {
            return $module->importXliff($_FILES['xliff_file'] ?? null, ($post['live'] ?? '') === '1') + ['__redirect' => TranslationsModule::ROUTE];
        }
        if ($action === 'translate_batch') {
            return $module->translateBatch($type, $locale, cms_admin_translations_types(), cms_admin_translations_entry_types()) + ['__redirect' => TranslationsModule::ROUTE];
        }
        if (in_array($action, ['suggest', 'suggest_terms', 'suggest_hub'], true)) {
            return match ($action) {
                'suggest_terms' => $module->suggestTerms($type, $locale, $post),
                'suggest_hub' => $module->suggestHub($id, $locale, $post),
                default => $module->suggest($type, $id, $locale, $post),
            } + ['__redirect' => TranslationsModule::ROUTE];
        }
        if ($action === 'translate') {
            return $module->translate($type, $id, $locale) + ['__redirect' => $return];
        }
        if (in_array($action, ['save', 'restore', 'delete'], true) || ($action === 'create' && ($locale !== 'en' || \CMS\Services\Content\Translation\TranslationRepository::isTableOnly($type)))) {
            // Rechte und Sprache prüft das Modul je Inhalt, auch für Einträge eigener Inhaltstypen.
            return match ($action) {
                'save' => $module->save($type, $id, $locale, $post),
                'restore' => $module->restore($type, $id, $locale, is_scalar($post['revision_id'] ?? null) ? (int) $post['revision_id'] : 0, $post),
                'delete' => $module->delete($type, $id, $locale, $post),
                default => $module->createFromSource($type, $id, $locale),
            } + ['__redirect' => $return];
        }
        if (!in_array($type, cms_admin_translations_types(), true) || $id <= 0 || !in_array($locale, $service->locales(), true)) {
            return ['success' => false, 'error' => __('translations_status.error.not_found'), '__redirect' => $return];
        }

        if (($type === 'content_entry' || !Auth::instance()->isAdmin()) && !\CMS\Services\Content\Translation\TranslationEditorService::canEdit($type, $id, locale: $locale)) {
            return ['success' => false, 'error' => __('translations_status.error.not_found'), '__redirect' => $return];
        }

        if ($action === 'mark_current') {
            return $service->markCurrent($type, $id, $locale, $userId)
                ? ['success' => true, 'message' => __('translations_status.marked'), '__redirect' => $return]
                : ['success' => false, 'error' => __('translations_status.error.mark'), '__redirect' => $return];
        }
        if ($action === 'create' && $locale === 'en' && in_array($type, ['post', 'page'], true)) {
            // Die Übersicht kann älter sein als eine Übersetzung, die inzwischen jemand geschrieben hat.
            if ($service->statusOf($type, $id) !== 'missing') {
                return ['success' => false, 'type' => 'warning', 'error' => __('translations_status.error.exists'), '__redirect' => $return];
            }
            if ($type === 'post') {
                require_once __DIR__ . '/modules/posts/PostsModule.php';
                $result = (new PostsModule())->copyGermanToEnglish($id, $userId, null, true);
            } else {
                require_once __DIR__ . '/modules/pages/PagesModule.php';
                $result = (new PagesModule())->copyGermanToEnglish($id, $userId);
            }
            $result['__redirect'] = $return;
            if (!empty($result['success'])) {
                $result['message'] = __(($result['draft'] ?? null) !== null ? 'translations_status.created_draft' : 'translations_status.created');
            }

            return $result;
        }

        return ['success' => false, 'error' => __('translations_status.error.action'), '__redirect' => $return];
    },
];

require __DIR__ . '/partials/section-page-shell.php';
