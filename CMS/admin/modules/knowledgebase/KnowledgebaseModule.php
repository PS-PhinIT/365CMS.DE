<?php
declare(strict_types=1);

/**
 * Knowledgebase – Admin-Modul (Übersicht, Einträge, Editor, Kategorien, Einstellungen).
 *
 * Datenzugriff über `CMS\Services\Knowledgebase\Repository\EntryRepository` und
 * `CMS\Services\Knowledgebase\Service\StandardPackages`. Einträge wandern beim Löschen in den
 * Papierkorb (`/admin/trash`, Provider `kb_entry`); endgültig gelöscht wird nur dort oder per Hardreset.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Database;
use CMS\Http\BulkAction;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\KbEntryDraftProvider;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\EditVersionGuard;
use CMS\Logger;
use CMS\Services\Knowledgebase\KnowledgebaseContentProvider;
use CMS\Services\Knowledgebase\Repository\EntryRepository;
use CMS\Services\Knowledgebase\Service\EntryEditorService;
use CMS\Services\Knowledgebase\Service\StandardPackages;
use CMS\Services\Knowledgebase\Support\ContentSections;
use CMS\Services\Knowledgebase\Support\Defaults;
use CMS\Services\Search\SearchIndexService;

final class KnowledgebaseModule
{
    public const SECTIONS = ['dashboard', 'entries', 'edit', 'categories', 'settings'];
    public const SETTINGS_TABS = ['general', 'design', 'import', 'system'];
    public const PER_PAGE = 25;
    private const DRAFT_SESSION_KEY = 'admin_knowledgebase_entry_draft';

    private EntryRepository $repository;

    public function __construct()
    {
        $this->repository = EntryRepository::instance();
    }

    /**
     * @param array<string, scalar|null> $params
     */
    public static function url(array $params = []): string
    {
        $params = array_filter($params, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== 0);

        return '/admin/knowledgebase' . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    // ── Daten für die Ansichten ─────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function getDashboardData(): array
    {
        $db = Database::instance();
        $table = $db->getPrefix() . 'kb_entries';
        $latest = $db->execute(
            "SELECT id, title, slug, category, is_active, updated_at FROM {$table} WHERE trashed_at IS NULL ORDER BY updated_at DESC, id DESC LIMIT 8"
        )->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'view' => 'dashboard',
            'stats' => $this->repository->getDashboardStats(),
            'trashed' => (int) $db->get_var("SELECT COUNT(*) FROM {$table} WHERE trashed_at IS NOT NULL"),
            'latest' => is_array($latest) ? $latest : [],
            'settings' => $this->repository->getSettings(),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function getEntriesData(array $query): array
    {
        $filters = [
            'search' => is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 120) : '',
            'category' => is_string($query['category'] ?? null) ? trim($query['category']) : '',
            'status' => in_array($query['status'] ?? '', ['active', 'inactive'], true) ? (string) $query['status'] : '',
        ];
        $total = $this->repository->countEntries($filters);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, (int) ($query['page'] ?? 1)));
        $entries = $total > 0
            ? $this->repository->getEntryList($filters + ['limit' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE])
            : [];

        return [
            'view' => 'entries',
            'filters' => $filters,
            'entries' => $entries,
            'drafts' => ContentDraftService::getInstance()->states('kb_entry', array_map(static fn (array $row): int => (int) $row['id'], $entries)),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'categories' => $this->repository->getCategories(),
            'bulk' => self::entryBulkAction(),
        ];
    }

    /**
     * @param array<string, mixed>|null $post abgelehnte Eingaben eines Eintrags mit Arbeitsfassung (4.5.0)
     * @param array<string, mixed>|null $result
     * @return array<string, mixed>|null null, wenn die ID nicht existiert
     */
    public function getEditData(int $id, ?array $post = null, ?array $result = null): ?array
    {
        $entry = null;
        if ($id > 0) {
            $entry = $this->repository->getEntry($id);
            if ($entry === null) {
                return null;
            }
        }

        $draft = $_SESSION[self::DRAFT_SESSION_KEY] ?? null;
        unset($_SESSION[self::DRAFT_SESSION_KEY]);
        $userId = \CMS\Services\ContentEditPermission::currentUserId();
        $state = $entry !== null && empty($entry['trashed_at']) ? (new DraftEditor())->state(new DraftKey('kb_entry', $id), $userId, $post, $result, row: KbEntryDraftProvider::withStatus($entry)) : null;
        $values = ContentFormFields::draftRow($entry ?? [], $state['fields'] ?? []);
        $form = [];
        if ($state !== null && $post !== null) {
            $form = EditVersionGuard::rejectedForm($post, $result ?? []);
            $post = (new DraftEditor())->formInput(new DraftKey('kb_entry', $id), $post, $userId, 'de', !empty($result['draft_stored']), $state)[0];
            $values = array_replace($values, self::formValues($post), ContentFormFields::expiryDraft($post));
        }
        if (is_array($draft) && (int) ($draft['id'] ?? -1) === $id) {
            unset($draft['id']);
            $form = $draft;
            $values = array_replace($values, $draft, ContentFormFields::expiryDraft($draft));
        }

        return [
            'view' => 'edit',
            'is_new' => $entry === null,
            'entry' => $values,
            'stored' => $entry ?? [],
            'draft_state' => $state,
            'edit_guard' => $state !== null && is_array($result['edit_conflict'] ?? null)
                ? EditLockService::getInstance()->editorState('kb_entry', $id, $userId, $form, $result['edit_conflict'], EntryEditorService::version($entry)) : null,
            'edit_version' => $entry !== null ? EntryEditorService::version($entry) : '',
            'edit_form' => $form,
            'trashed' => $entry !== null && !empty($entry['trashed_at']),
            'categories' => $this->repository->getCategories(),
            'sections' => ContentSections::definitions(),
        ];
    }

    /**
     * @param array<string, mixed> $data aus `getEditData()`
     * @return array<string, mixed>
     */
    public static function editContext(array $data): array
    {
        return [
            'section' => 'edit',
            'page_title' => !empty($data['is_new'])
                ? __('knowledgebase.admin.new_title')
                : sprintf(__('knowledgebase.admin.edit_title'), (string) ($data['entry']['title'] ?? '')),
            'page_assets' => [
                'css' => [cms_asset_url('css/admin-knowledgebase.css'), ...(($data['draft_state'] ?? null) !== null ? [cms_asset_url('css/admin-editor-tools.css')] : [])],
                'js' => [cms_asset_url('js/admin-knowledgebase.js')],
            ],
            'data' => $data,
        ];
    }

    /**
     * Skalare Formularfelder und die Eingaben der eigenen Felder, für das erneut angezeigte Formular.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private static function formValues(array $post): array
    {
        return array_map(
            'strval',
            array_filter($post, static fn (mixed $value, mixed $key): bool => is_string($key) && is_scalar($value) && !in_array($key, ['csrf_token', 'action', 'id', CustomFieldService::COLUMN], true), ARRAY_FILTER_USE_BOTH)
        ) + (is_array($post[CustomFieldService::FIELD_VALUES] ?? null) ? ['custom_fields_form' => $post[CustomFieldService::FIELD_VALUES]] : []);
    }

    /**
     * @return array<string, mixed>
     */
    public function getCategoriesData(int $editId): array
    {
        return [
            'view' => 'categories',
            'categories' => $this->repository->getCategories(),
            'edit' => $editId > 0 ? $this->repository->getCategory($editId) : null,
            'bulk' => self::categoryBulkAction(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettingsData(string $tab): array
    {
        $tab = in_array($tab, self::SETTINGS_TABS, true) ? $tab : 'general';
        $packages = StandardPackages::instance();

        return [
            'view' => 'settings',
            'tab' => $tab,
            'settings' => $this->repository->getSettings(),
            'stats' => $this->repository->getDashboardStats(),
            'design_choices' => Defaults::designChoices(),
            'packages' => $tab === 'import' ? $packages->getPackages() : [],
            'csv_warnings' => $tab === 'import' ? $packages->getCsvFilenameWarnings() : [],
            'template_columns' => $tab === 'import' ? $packages->templateColumns() : [],
            'template_available' => $tab === 'import' && is_readable($packages->templateCsvPath()),
        ];
    }

    // ── Aktionen ────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post, int $userId): array
    {
        $action = $post['_action'] ?? $post['action'] ?? '';
        $action = is_string($action) ? $action : '';

        try {
            $result = match ($action) {
                'save_entry' => $this->saveEntry($post, $userId),
                'draft_discard' => $this->discardDraft($post, $userId),
                'trash_entry' => $this->repository->trashEntry((int) ($post['entry_id'] ?? 0), $userId)
                    + ['__redirect' => self::url(['section' => 'entries'])],
                'save_category' => $this->repository->saveCategory($post)
                    + ['__redirect' => self::url(['section' => 'categories'])],
                'delete_category' => $this->repository->deleteCategory((int) ($post['category_id'] ?? 0))
                    + ['__redirect' => self::url(['section' => 'categories'])],
                'bulk_entries' => $this->bulkEntries($post, $userId),
                'bulk_categories' => $this->bulkCategories($post, $userId),
                'save_settings' => $this->saveSettings($post),
                'import_package' => $this->withIndexRefresh(static fn (): array => StandardPackages::instance()->importPackage((string) ($post['package_key'] ?? '')))
                    + ['__redirect' => self::url(['section' => 'settings', 'tab' => 'import'])],
                'import_all_packages' => $this->withIndexRefresh(static fn (): array => StandardPackages::instance()->importAllPackages())
                    + ['__redirect' => self::url(['section' => 'settings', 'tab' => 'import'])],
                'hard_reset' => $this->hardReset(false),
                'hard_reset_import' => $this->hardReset(true),
                default => ['success' => false, 'error' => (string) __('knowledgebase.admin.error_unknown_action')],
            };
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('knowledgebase')->error('Knowledgebase-Aktion fehlgeschlagen.', ['action' => $action, 'exception' => $e->getMessage()]);
            $result = ['success' => false, 'error' => (string) __('knowledgebase.admin.error_action_failed')];
        }

        // Fehlermeldungen kommen bei einigen Diensten als `message` (z. B. Import ohne Treffer).
        if (empty($result['success']) && empty($result['error']) && !empty($result['message'])) {
            $result['error'] = (string) $result['message'];
        }

        return $result;
    }

    /** 4.5.1: Mehrfachauswahl der Einträge. */
    public static function entryBulkAction(): BulkAction
    {
        return new BulkAction('kbEntriesBulk', ['trash' => [
            'label' => (string) __('knowledgebase.admin.action_trash'), 'danger' => true,
            'done' => [(string) __('knowledgebase.admin.bulk_trashed_one'), (string) __('knowledgebase.admin.bulk_trashed_many')],
            'question' => [(string) __('knowledgebase.admin.bulk_trash_question_one'), (string) __('knowledgebase.admin.bulk_trash_question_many')],
            'warning' => (string) __('knowledgebase.admin.bulk_trash_warning'),
        ]]);
    }

    /** 4.5.1: Mehrfachauswahl der Kategorien. */
    public static function categoryBulkAction(): BulkAction
    {
        return new BulkAction('kbCategoriesBulk', ['delete' => [
            'label' => (string) __('knowledgebase.admin.action_delete'), 'danger' => true,
            'done' => [(string) __('knowledgebase.admin.bulk_categories_deleted_one'), (string) __('knowledgebase.admin.bulk_categories_deleted_many')],
            'question' => [(string) __('knowledgebase.admin.bulk_categories_question_one'), (string) __('knowledgebase.admin.bulk_categories_question_many')],
            'warning' => (string) __('knowledgebase.admin.bulk_categories_warning'),
        ]]);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function bulkEntries(array $post, int $userId): array
    {
        return self::entryBulkAction()->handle($post, fn (string $id): array => $this->handlePost(['action' => 'trash_entry', 'entry_id' => $id], $userId), [
            'name' => fn (string $id): string => (string) ($this->repository->getEntry((int) $id)['title'] ?? ''),
            'back' => self::url(['section' => 'entries']),
        ]);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function bulkCategories(array $post, int $userId): array
    {
        return self::categoryBulkAction()->handle($post, fn (string $id): array => $this->handlePost(['action' => 'delete_category', 'category_id' => $id], $userId), [
            'name' => fn (string $id): string => (string) ($this->repository->getCategory((int) $id)['category'] ?? ''),
            'back' => self::url(['section' => 'categories']),
        ]);
    }

    /** Liefert die Beispiel-CSV aus; false, wenn sie fehlt. */
    public function streamCsvTemplate(): bool
    {
        $path = StandardPackages::instance()->templateCsvPath();
        if ($path === '' || !is_readable($path)) {
            return false;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . StandardPackages::TEMPLATE_FILE_NAME . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        readfile($path);
        exit;
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function saveEntry(array $post, int $userId): array
    {
        $id = (int) ($post['entry_id'] ?? 0);
        $version = function (bool $previous = false) use ($id): string {
            $entry = $this->repository->getEntry($id);

            return $entry !== null ? EntryEditorService::version($entry, $previous) : '';
        };
        $result = $id <= 0
            ? $this->persistEntry(array_diff_key($post, array_flip(DraftEditor::FORM_FIELDS)))
            : (new DraftEditor())->save(new DraftKey('kb_entry', $id), $post, $userId, fn (array $form): array => EditVersionGuard::guardedSave('kb:' . $id, $form, $version, fn (): array => $this->persistEntry($form), static fn (): string => $version(true)));
        if (empty($result['success'])) {
            $missing = $this->missing($id, $post);
            if ($missing !== null) {
                return $missing;
            }
            $data = $id > 0 ? $this->getEditData($id, $post, $result) : null;
            if (($data['draft_state'] ?? null) !== null) {
                return $result + ['render_inline' => true, 'runtime_context' => self::editContext($data)];
            }
            // Eingaben für das erneut angezeigte Formular aufbewahren.
            $_SESSION[self::DRAFT_SESSION_KEY] = ['id' => $id] + self::formValues(EditVersionGuard::rejectedForm($post, $result));
        }
        $result['__redirect'] = self::url(['section' => 'edit', 'id' => (int) ($result['id'] ?? $id)]);

        return $result;
    }

    /**
     * Arbeitsfassung verwerfen (4.5.0). Nach einer Ablehnung bleiben die Eingaben im Editor.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function discardDraft(array $post, int $userId): array
    {
        $id = is_scalar($post['entry_id'] ?? null) ? (int) $post['entry_id'] : 0;
        if ($id <= 0) {
            return ['success' => false, 'error' => (string) __('knowledgebase.admin.error_not_found')];
        }
        $result = (new DraftEditor())->discard(new DraftKey('kb_entry', $id), $post, $userId);
        $missing = !$result['success'] && isset($post['title']) ? $this->missing($id, $post) : null;
        if ($missing !== null) {
            return $missing;
        }
        $data = $result['success'] ? null : $this->getEditData($id, $post, !empty($result['draft_compare']) ? $result : null);

        return $result + (($data['draft_state'] ?? null) !== null
            ? ['render_inline' => true, 'runtime_context' => self::editContext($data)]
            : ['__redirect' => self::url(['section' => 'edit', 'id' => $id])]);
    }

    /**
     * Endgültig gelöscht, während das Fenster offen war: Das Formular kommt mit allen Eingaben als neuer, nicht aktiver Eintrag zurück.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null null: den Eintrag gibt es noch
     */
    private function missing(int $id, array $post): ?array
    {
        if ($id <= 0 || $this->repository->getEntry($id) !== null) {
            return null;
        }
        $_SESSION[self::DRAFT_SESSION_KEY] = ['id' => 0, 'is_active' => '0'] + self::formValues(array_diff_key($post, array_flip(DraftEditor::FORM_FIELDS), ['entry_id' => 1]));

        return ['success' => false, 'error' => ContentDraftService::text('kb_entry_deleted'), 'render_inline' => true, 'runtime_context' => self::editContext((array) $this->getEditData(0))];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function persistEntry(array $post): array
    {
        return EntryEditorService::getInstance()->save($post);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function saveSettings(array $post): array
    {
        $tab = in_array($post['settings_tab'] ?? '', ['general', 'design'], true) ? (string) $post['settings_tab'] : 'general';
        // Das Repository speichert nur die Felder des abgeschickten Tabs (Checkboxen anderer Tabs bleiben erhalten).
        $post['redirect_section'] = $tab;

        $rejected = new \CMS\Http\RejectedInput();
        $post = $rejected->numbers($post, $this->repository->getSettings(), array_map(static fn (string $key): string => (string) __('knowledgebase.admin.' . $key), [
            'max_links_per_page' => 'set_max_links',
            'related_posts_limit' => 'set_related_posts',
            'content_max_width' => 'set_content_width',
            'sidebar_width' => 'set_sidebar_width',
            'design_border_radius' => 'set_radius',
            'archive_excerpt_lines' => 'set_excerpt_lines',
        ]));
        $result = $this->repository->saveSettings($post);
        if (!empty($result['success']) && !$rejected->isEmpty()) {
            $result = $rejected->result((string) ($result['message'] ?? '')) + $result;
        }

        return $result + ['__redirect' => self::url(['section' => 'settings', 'tab' => $tab])];
    }

    /**
     * CSV-Importe schreiben ohne Eintrags-Hooks; der Suchindex wird deshalb im Anschluss für alle
     * dabei geänderten Einträge aktualisiert.
     *
     * @param \Closure(): array<string, mixed> $import
     * @return array<string, mixed>
     */
    private function withIndexRefresh(\Closure $import): array
    {
        $since = (string) Database::instance()->get_var('SELECT DATE_SUB(NOW(), INTERVAL 1 SECOND)');
        $result = \CMS\Services\Content\ChangeSource::during(\CMS\Services\Content\ChangeSource::IMPORT, $import);
        try {
            $ids = (new KnowledgebaseContentProvider())->changedDocumentIds($since, date('Y-m-d H:i:s'), 5000);
            SearchIndexService::getInstance()->refreshMany(KnowledgebaseContentProvider::TYPE, $ids);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('knowledgebase')->warning('Suchindex nach CSV-Import nicht aktualisiert.', ['exception' => $e->getMessage()]);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function hardReset(bool $reimport): array
    {
        $db = Database::instance();
        $ids = array_map('intval', $db->execute('SELECT id FROM ' . $db->getPrefix() . 'kb_entries')->fetchAll(\PDO::FETCH_COLUMN) ?: []);
        $result = $this->repository->hardResetEntries();
        foreach ($ids as $id) {
            try {
                SearchIndexService::getInstance()->remove(KnowledgebaseContentProvider::TYPE, $id);
            } catch (\Throwable) {
                break;
            }
        }
        $redirect = self::url(['section' => 'settings', 'tab' => 'system']);
        if (!$reimport || empty($result['success'])) {
            return $result + ['__redirect' => $redirect];
        }

        $import = $this->withIndexRefresh(static fn (): array => StandardPackages::instance()->importAllPackages());

        return [
            'success' => !empty($import['success']),
            'message' => trim((string) ($result['message'] ?? '') . ' ' . (string) ($import['message'] ?? '')),
            'error' => empty($import['success']) ? trim((string) ($result['message'] ?? '') . ' ' . (string) ($import['error'] ?? $import['message'] ?? '')) : null,
            '__redirect' => $redirect,
        ];
    }
}
