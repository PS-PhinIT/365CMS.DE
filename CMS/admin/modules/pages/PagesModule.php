<?php
declare(strict_types=1);

/**
 * Pages Module – CRUD-Logik für Seiten
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Database;
use CMS\Hooks;
use CMS\CacheManager;
use CMS\AuditLogger;
use CMS\Logger;
use CMS\PageManager;
use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessEditor;
use CMS\Services\Access\AccessRefused;
use CMS\Services\Access\AccessSummary;
use CMS\Services\Access\AccessText;
use CMS\Services\Access\BlockRules;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Media\TemporaryUploads;
use CMS\Slug;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentSave;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\AdminLists\ListStateResolver;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\PageDraftProvider;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentEditPermission;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\RedirectService;
use CMS\Services\ReusableBlocks\ReusableBlockService;
use CMS\Services\ContentMediaPlacementService;
use CMS\Services\ContentLocalizationService;
use CMS\Services\Content\Access\BulkRights;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\EditorialCalendarService;
use CMS\Services\SEO\SeoMetaRepository;
use CMS\Services\SEOService;
use CMS\Services\PageTemplateService;
use CMS\Services\Trash\PageTrashProvider;
use CMS\Services\Trash\TrashConfirmationStore;
use CMS\Services\Trash\TrashListActions;
use CMS\Services\Trash\TrashService;
use CMS\Services\Trash\TrashSupport;

class PagesModule
{
    /** Schritte, die veröffentlichen können (4.5.1: Notfallfreigabe und „Jetzt veröffentlichen“) */
    private const APPROVING_ACTIONS = ['approve', 'emergency', 'publish'];

    /**
     * Felder des Editors, die zum Inhalt gehören (4.5.0). Ein neues Formularfeld muss hier oder in den Steuerfeldern
     * (`ContentFormFields::CONTROL`) stehen, sonst fehlte es in Arbeitsfassungen.
     */
    public const FIELDS = [
        'de' => ['title', 'slug', 'content'],
        'en' => ['title_en', 'slug_en', 'content_en'],
        'shared' => [
            'hide_title', 'show_title_toc', 'category_id', 'page_template', 'page_meta', 'featured_image', 'featured_image_temp_path',
            ...ContentFormFields::DATES, ...ContentFormFields::SEO_FORM, ...ContentFormFields::CUSTOM,
        ],
    ];

    /** Einheiten einer Arbeitsfassung, die eine frühere Version mitbringt (`loadRevisionIntoDraft()`); Texte gelten für beide Sprachen */
    private const REVISION_UNITS = ['title', 'content', 'template', 'custom_fields'];
    /** Angaben außerhalb der Felder, die sich beim Veröffentlichen einer Arbeitsfassung mit ändern lassen */
    private const CONTROLS = ['status', 'publish_intent', 'planned_date', 'planned_time', 'review_done', 'workflow_comment'];

    private Database $db;
    private PageManager $pageManager;
    private string $prefix;
    private ?PageTrashProvider $trashProvider = null;

    private const DEFAULT_MS365_ROOT = [
        'slug' => 'microsoft-365',
        'name' => 'Microsoft 365',
    ];

    /** @var array<string,string> */
    private const DEFAULT_MS365_CHILD_CATEGORIES = [
        'microsoft-cloud-services' => 'Microsoft Cloud Services',
        'microsoft-copilot' => 'Microsoft Copilot',
        'microsoft-teams' => 'Microsoft Teams',
        'exchange-online' => 'Exchange Online',
        'outlook' => 'Outlook',
        'sharepoint-online' => 'SharePoint Online',
        'onedrive-for-business' => 'OneDrive for Business',
        'microsoft-entra-id' => 'Microsoft Entra ID',
        'microsoft-intune' => 'Microsoft Intune',
        'microsoft-defender' => 'Microsoft Defender',
        'microsoft-purview' => 'Microsoft Purview',
        'power-platform' => 'Power Platform',
        'power-automate' => 'Power Automate',
        'power-apps' => 'Power Apps',
        'power-bi' => 'Power BI',
        'planner-to-do' => 'Planner & To Do',
        'microsoft-viva' => 'Microsoft Viva',
        'microsoft-forms' => 'Microsoft Forms',
        'microsoft-loop' => 'Microsoft Loop',
        'windows-365' => 'Windows 365',
    ];

    /** @var string[] */
    private const ALLOWED_LIST_STATUSES = ['published', 'pending', 'draft', 'private', 'trash'];

    /** @var string[] Papierkorb-Aktionen; „delete“ verschiebt (wie „trash“) in den Papierkorb. */
    private const TRASH_BULK_ACTIONS = ['delete', 'trash', 'restore', 'delete_permanently'];

    /** @var string[] */
    private const ALLOWED_BULK_ACTIONS = ['delete', 'trash', 'restore', 'delete_permanently', 'publish', 'draft', 'set_category', 'clear_category', 'set_access'];

    public function __construct()
    {
        $this->db          = Database::instance();
        $this->prefix      = $this->db->getPrefix();
        $this->pageManager = PageManager::instance();
        // Release-Prüfung 4.1.0 (PERF, db:1): SHOW COLUMNS nur einmal je Dateistand statt bei jeder Anfrage.
        $this->db->runSchemaOnce('pages_module_schema', __FILE__, fn (): bool => $this->ensureCategoryColumns());
        $this->ensureDefaultCategories();
    }

    private function ensureCategoryColumns(): bool
    {
        $columns = [
            'parent_id' => "ALTER TABLE {$this->prefix}post_categories ADD COLUMN parent_id INT UNSIGNED DEFAULT NULL AFTER description",
            'sort_order' => "ALTER TABLE {$this->prefix}post_categories ADD COLUMN sort_order INT DEFAULT 0 AFTER parent_id",
        ];

        $ok = true;
        foreach ($columns as $column => $sql) {
            try {
                $stmt = $this->db->query("SHOW COLUMNS FROM {$this->prefix}post_categories LIKE '{$column}'");
                if ($stmt instanceof \PDOStatement && !$stmt->fetch()) {
                    $this->db->query($sql);
                }
            } catch (\Throwable $e) {
                $ok = false;
                Logger::instance()->withChannel('admin.pages')->warning('Zusätzliche Kategorien-Spalte konnte nicht sichergestellt werden.', [
                    'column' => $column,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $ok;
    }

    private function ensureDefaultCategories(): void
    {
        try {
            // Release-Prüfung 4.1.0 (PERF, db:1): alle Standard-Slugs mit einer Abfrage laden statt je Kategorie
            // eine (21 SELECTs je Anfrage). Die Prüfung selbst bleibt je Anfrage, damit gelöschte
            // Standardkategorien wie bisher wieder angelegt werden.
            $rowsBySlug = $this->getDefaultCategoryRows(array_merge(
                [(string) self::DEFAULT_MS365_ROOT['slug']],
                array_map('strval', array_keys(self::DEFAULT_MS365_CHILD_CATEGORIES))
            ));
            $rootRow = $rowsBySlug[self::defaultCategorySlugKey((string) self::DEFAULT_MS365_ROOT['slug'])] ?? null;
            $rootId = (int) ($rootRow['id'] ?? 0);

            if ($rootId <= 0) {
                $this->db->execute(
                    "INSERT INTO {$this->prefix}post_categories (name, slug, parent_id, sort_order) VALUES (?, ?, NULL, ?)",
                    [
                        (string) self::DEFAULT_MS365_ROOT['name'],
                        (string) self::DEFAULT_MS365_ROOT['slug'],
                        10,
                    ]
                );
                $rootId = (int) $this->db->lastInsertId();
            } elseif (!$this->defaultCategoryMatches($rootRow, (string) self::DEFAULT_MS365_ROOT['name'], null, 10)) {
                // Nur bei Abweichung schreiben: sonst löst jeder Aufruf der Seitenverwaltung Schreibzugriffe aus.
                $this->db->execute(
                    "UPDATE {$this->prefix}post_categories SET name = ?, parent_id = NULL, sort_order = ? WHERE id = ?",
                    [(string) self::DEFAULT_MS365_ROOT['name'], 10, $rootId]
                );
            }

            $sortOrder = 20;
            foreach (self::DEFAULT_MS365_CHILD_CATEGORIES as $slug => $name) {
                $categoryRow = $rowsBySlug[self::defaultCategorySlugKey((string) $slug)] ?? null;
                $categoryId = (int) ($categoryRow['id'] ?? 0);

                if ($categoryId <= 0) {
                    $this->db->execute(
                        "INSERT INTO {$this->prefix}post_categories (name, slug, parent_id, sort_order) VALUES (?, ?, ?, ?)",
                        [$name, $slug, $rootId, $sortOrder]
                    );
                } elseif (!$this->defaultCategoryMatches($categoryRow, (string) $name, $rootId, $sortOrder)) {
                    $this->db->execute(
                        "UPDATE {$this->prefix}post_categories SET name = ?, parent_id = ?, sort_order = ? WHERE id = ?",
                        [$name, $rootId, $sortOrder, $categoryId]
                    );
                }

                $sortOrder += 10;
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.pages')->warning('Standardkategorien für Seiten konnten nicht vollständig synchronisiert werden.', [
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, db:1): lädt die Zeilen aller übergebenen Slugs mit einer Abfrage.
     *
     * @param list<string> $slugs
     * @return array<string,array{id:int,name:string,parent_id:?int,sort_order:int}> Schlüssel: defaultCategorySlugKey()
     */
    private function getDefaultCategoryRows(array $slugs): array
    {
        $slugs = array_values(array_unique(array_filter($slugs, static fn (string $slug): bool => $slug !== '')));
        if ($slugs === []) {
            return [];
        }

        $rows = $this->db->get_results(
            "SELECT id, slug, name, parent_id, sort_order FROM {$this->prefix}post_categories WHERE slug IN ("
            . implode(',', array_fill(0, count($slugs), '?')) . ') ORDER BY id ASC',
            $slugs
        ) ?: [];

        $rowsBySlug = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $key = self::defaultCategorySlugKey((string) ($row['slug'] ?? ''));
            if ($key === '' || isset($rowsBySlug[$key])) {
                continue;
            }

            $rowsBySlug[$key] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => (string) ($row['name'] ?? ''),
                'parent_id' => isset($row['parent_id']) ? (int) $row['parent_id'] : null,
                'sort_order' => (int) ($row['sort_order'] ?? 0),
            ];
        }

        return $rowsBySlug;
    }

    /**
     * Vergleichsschlüssel wie die Spaltenkollation (utf8mb4_unicode_ci): Groß/Klein und Leerzeichen am Ende egal.
     */
    private static function defaultCategorySlugKey(string $slug): string
    {
        return strtolower(rtrim($slug, ' '));
    }

    /**
     * @param array{id:int,name:string,parent_id:?int,sort_order:int}|null $row
     */
    private function defaultCategoryMatches(?array $row, string $name, ?int $parentId, int $sortOrder): bool
    {
        return $row !== null
            && $row['name'] === $name
            && $row['parent_id'] === $parentId
            && $row['sort_order'] === $sortOrder;
    }

    private function categoryExists(int $categoryId): bool
    {
        if ($categoryId <= 0) {
            return false;
        }

        return (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}post_categories WHERE id = ?",
            [$categoryId]
        ) > 0;
    }

    private function pageExists(int $pageId): bool
    {
        if ($pageId <= 0) {
            return false;
        }

        return (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}pages WHERE id = ?",
            [$pageId]
        ) > 0;
    }

    /**
     * @param array<int,int> $ids
     * @return array<int,int>
     */
    private function getExistingPageIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->get_results(
            "SELECT id FROM {$this->prefix}pages WHERE id IN ({$placeholders})",
            $ids
        ) ?: [];

        $existingIds = array_map(static fn (object $row): int => (int) ($row->id ?? 0), $rows);
        $existingIds = array_values(array_unique(array_filter($existingIds, static fn (int $id): bool => $id > 0)));
        sort($existingIds);

        return $existingIds;
    }

    /**
     * Daten für die Listenansicht
     */
    public function getListData(): array
    {
        $listState = ListStateResolver::fromRequest('pages');
        // „Zur Prüfung“ zählt auch veröffentlichte Seiten, deren Änderung auf eine Freigabe wartet (4.5.0).
        $inReview = ContentDraftService::getInstance()->pendingCondition('page', 'p.id');
        $isPending = "p.status = 'pending' OR (p.status <> 'trash' AND {$inReview})";
        $scope = RightsScope::visible('page', 'p');
        // KPI-Counts. Audit 4.3.6 (PERF-03): in einer Abfrage statt je Status ein COUNT.
        $countRow = $this->db->get_row(
            "SELECT
                COALESCE(SUM(CASE WHEN status <> 'trash' THEN 1 ELSE 0 END), 0) AS total,
                COALESCE(SUM(CASE WHEN status = 'trash' THEN 1 ELSE 0 END), 0) AS trash,
                COALESCE(SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END), 0) AS published,
                COALESCE(SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END), 0) AS drafts,
                COALESCE(SUM(CASE WHEN {$isPending} THEN 1 ELSE 0 END), 0) AS pending,
                COALESCE(SUM(CASE WHEN status = 'private' THEN 1 ELSE 0 END), 0) AS private
             FROM {$this->prefix}pages p" . ($scope->isUnrestricted() ? '' : ' WHERE ' . $scope->sql),
            $scope->params
        );
        $counts = [];
        foreach (['total', 'published', 'pending', 'drafts', 'private', 'trash'] as $countKey) {
            $counts[$countKey] = (int) ($countRow->{$countKey} ?? 0);
        }

        // Filter
        $statusFilter = $this->normalizeListStatus($listState->filter('status'));
        $categoryFilter = $this->normalizeExistingCategoryId((int) $listState->filter('category'));
        $search       = $this->sanitizeSearchTerm($listState->filter('q'));

        // Query bauen
        $isTrashView = $statusFilter === 'trash';
        $slugParking = $this->trashProvider()->supportsSlugParking();
        $where  = [$isTrashView ? "p.status = 'trash'" : "p.status <> 'trash'"];
        $params = $scope->params;
        if (!$scope->isUnrestricted()) {
            $where[] = $scope->sql;
        }

        if ($statusFilter === 'pending') {
            $where[] = '(' . $isPending . ')';
        } elseif ($statusFilter !== '' && !$isTrashView) {
            $where[]  = 'p.status = ?';
            $params[] = $statusFilter;
        }
        if ($categoryFilter > 0) {
            $where[] = 'p.category_id = ?';
            $params[] = $categoryFilter;
        }
        if ($search !== '') {
            $searchColumns = ['p.title', 'p.title_en', 'p.slug', 'p.slug_en'];
            if ($isTrashView && $slugParking) {
                $searchColumns[] = 'p.trash_slug';
                $searchColumns[] = 'p.trash_slug_en';
            }
            $where[] = '(' . implode(' OR ', array_map(static fn (string $column): string => $column . ' LIKE ?', $searchColumns)) . ')';
            foreach ($searchColumns as $ignored) {
                $params[] = '%' . \cms_escape_like($search) . '%';
            }
        }

        // Zugriffsregeln (4.6.1); ohne Regel gibt es den Filter nicht.
        $accessFilter = AccessSummary::filterOptions() !== [] ? $listState->filter('access') : '';
        $accessWhere = AccessSummary::filterSql('p', 'page', $accessFilter);
        if ($accessWhere !== null) {
            $where[] = $accessWhere;
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);
        // Im Papierkorb ist der Slug geparkt (`__trashed-<id>`); angezeigt wird der ursprüngliche.
        $slugSelect = $isTrashView && $slugParking
            ? "COALESCE(NULLIF(p.trash_slug, ''), p.slug) AS slug, COALESCE(NULLIF(p.trash_slug_en, ''), p.slug_en) AS slug_en"
            : 'p.slug, p.slug_en';

        // Audit 4.3.6 (PERF-03): seitenweise statt fest der neuesten 200 Einträge.
        $perPage = $listState->perPage;
        $requestedPage = \CMS\Http\ListPagination::page($_GET['page'] ?? 1);
        $countKeyByStatus = ['' => 'total', 'published' => 'published', 'draft' => 'drafts', 'pending' => 'pending', 'private' => 'private', 'trash' => 'trash'];
        if ($categoryFilter === 0 && $search === '' && $accessWhere === null && isset($countKeyByStatus[$statusFilter])) {
            $filteredTotal = $counts[$countKeyByStatus[$statusFilter]];
        } else {
            $filteredTotal = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}pages p {$whereClause}", $params);
        }
        $paging = \CMS\Http\ListPagination::resolve($filteredTotal, $requestedPage, $perPage);

        // content_en nur als Merkmal „hat englische Fassung“ (vorher ganze Spalte je Zeile gelesen).
        $pages = $this->db->get_results(
                "SELECT p.id, p.title, p.title_en, {$slugSelect}, (CASE WHEN TRIM(COALESCE(p.content_en, '')) <> '' THEN 1 ELSE 0 END) AS has_content_en,
                    p.status, p.author_id, p.published_at, p.category_id, p.created_at, p.updated_at,
                    p.previous_status, p.trashed_at, ({$inReview}) AS in_review" . AccessSummary::listColumn('p', 'page') . ",
                    u.display_name AS author,
                    c.name AS category_name,
                    tu.display_name AS trashed_by_name
             FROM {$this->prefix}pages p
             LEFT JOIN {$this->prefix}users u ON p.author_id = u.id
             LEFT JOIN {$this->prefix}post_categories c ON c.id = p.category_id
             LEFT JOIN {$this->prefix}users tu ON p.trashed_by = tu.id
             {$whereClause}
             ORDER BY " . $listState->orderSql() . "
             LIMIT " . $paging['per_page'] . ' OFFSET ' . $paging['offset'],
            $params
        ) ?: [];

        $categories = $this->db->get_results(
            "SELECT id, name, slug, parent_id, sort_order FROM {$this->prefix}post_categories ORDER BY sort_order ASC, name ASC"
        ) ?: [];

        return [
            'pages'     => array_map(static function (object $page): object {
                $page->is_english_only = trim((string) ($page->title ?? '')) === ''
                    && trim((string) ($page->slug ?? '')) === ''
                    && (
                        trim((string) ($page->title_en ?? '')) !== ''
                        || !empty($page->has_content_en)
                        || trim((string) ($page->slug_en ?? '')) !== ''
                    );
                $page->has_english_variant = trim((string) ($page->title_en ?? '')) !== ''
                    || !empty($page->has_content_en)
                    || trim((string) ($page->slug_en ?? '')) !== '';
                $page->display_title = trim((string) ($page->title ?? '')) !== ''
                    ? (string) ($page->title ?? '')
                    : (string) ($page->title_en ?? '');
                $page->display_slug = trim((string) ($page->slug ?? '')) !== ''
                    ? (string) ($page->slug ?? '')
                    : (string) ($page->slug_en ?? '');

                return $page;
            }, $pages),
            'categories' => $this->buildOrderedCategoryOptions(array_map(fn($category) => (array) $category, $categories)),
            'drafts'    => $isTrashView ? [] : ContentDraftService::getInstance()->states('page', array_map(intval(...), array_column($pages, 'id'))),
            'editors'   => $isTrashView ? [] : EditLockService::getInstance()->activeEditors(EditLockService::TYPE_PAGE, array_column($pages, 'id'), ContentEditPermission::currentUserId()),
            'counts'    => $counts,
            'pagination' => $paging,
            'listState' => $listState,
            'filter'    => $statusFilter,
            'catFilter' => $categoryFilter,
            'accessFilter' => $accessFilter,
            'accessOptions' => AccessSummary::filterOptions(),
            'access'    => AccessSummary::listLabels('page', $pages),
            'search'    => $search,
            'trash'     => [
                'is_view' => $isTrashView,
                'retention_days' => TrashService::getInstance()->retentionDays(),
                'confirmation' => $isTrashView ? TrashConfirmationStore::pull('pages') : null,
            ],
        ];
    }

    /**
     * Daten für Edit/Create-View
     */
    public function getEditData(?int $id): array
    {
        $page = null;
        if ($id !== null) {
            $page = $this->db->get_row(
                "SELECT * FROM {$this->prefix}pages WHERE id = ?",
                [$id]
            );
            // 4.6.1: Seiten außerhalb des eigenen Bereichs verhalten sich wie fehlende.
            if ($page !== null && !ContentRights::withinRules(RightsActor::current(), ContentRights::EDIT, RightsSubject::ofRow('page', (array) $page))->allowed) {
                $page = null;
                $id = 0;
            }
        }

        $categories = $this->db->get_results(
            "SELECT id, name, slug, parent_id, sort_order FROM {$this->prefix}post_categories ORDER BY sort_order ASC, name ASC"
        ) ?: [];

        return [
            'page'   => $page,
            'isNew'  => $page === null,
            'categories' => $this->buildOrderedCategoryOptions(array_map(fn($category) => (array) $category, $categories)),
            'seoMeta' => $id !== null ? SEOService::getInstance()->getContentMeta('page', $id) : SEOService::getInstance()->getContentMeta('page', 0),
            'revisionHistory' => $this->buildPageRevisionHistory($page),
            'pageTemplates' => $this->getPageTemplateDefinitions(),
            // Stand der Zeile, auch wenn das Formular schon andere Werte zeigt (4.5.0)
            'storedPublishState' => $page !== null
                ? ['status' => (string) $page->status, 'slugs' => ['de' => (string) $page->slug, 'en' => (string) ($page->slug_en ?? '')]]
                : null,
        ];
    }

    /**
     * Seite speichern (Create oder Update)
     */
    public function save(array $post, int $userId): array
    {
        $id = (int) (is_scalar($post['id'] ?? null) ? $post['id'] : 0);
        $refused = $this->areaRefusal($id, $userId);
        if ($refused !== null) {
            return $refused;
        }
        // Konfliktprüfung (4.4.0, V50-07): nur mit `edit_base_version` aus dem Editor. Den überschriebenen Stand sichert PageManager::updatePage().
        $protected = $this->protectedForm($post, $id, $userId);
        $guarded = fn (array $form): array => EditLockService::getInstance()->guardedSave(EditLockService::TYPE_PAGE, $form, $userId, fn (): array => $this->persist($post, $userId));
        $result = $guarded($protected);

        return $protected !== $post && FieldGuard::nothingDisputed($result)
            ? $guarded([EditLockService::FIELD_CONFIRM => $result['edit_conflict']['current_version']] + $protected)
            : $result;
    }

    // ── Bereichsregeln und Feldschutz (4.6.1) ───────────────────────────────────────────────────────────────────

    /** Ablehnung für eine Seite außerhalb des Bereichs der Rolle; eine fehlende bekommt dieselbe. @return array{success: false, error: string}|null */
    private function areaRefusal(int $id, int $userId): ?array
    {
        if ($id > 0 && FieldGuard::outOfReach($userId, 'page', $id)) {
            return $this->rejected(FieldGuard::unreachable()['error']);
        }
        $subject = $id > 0 && FieldGuard::restrictedActor($userId, 'page') !== null ? RightsSubject::load('page', $id) : null;

        return $subject === null || FieldGuard::allows($userId, ContentRights::EDIT, $subject) ? null : $this->rejected('Sie dürfen diese Seite nicht bearbeiten.');
    }

    /**
     * Was die Rolle an dieser Seite schreiben darf; null ohne Bereichsregeln für sie.
     *
     * @param array<string, mixed> $stored Zeile; leer: neue Seite in der Kategorie aus `$post`
     * @param array<string, mixed> $post
     */
    private function fieldGuard(array $stored, int $userId, array $post = []): ?FieldGuard
    {
        return FieldGuard::of($userId, $stored !== [] ? RightsSubject::ofRow('page', $stored) : RightsSubject::draft('page', $userId, (int) ($post['category_id'] ?? 0)));
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $stored leer bei einer neuen Seite
     * @return array<string, mixed>
     */
    private function protectInput(FieldGuard $guard, array $post, array $stored): array
    {
        $provider = new PageDraftProvider($this->db);
        $fields = $stored === [] ? array_merge(...array_values(self::FIELDS)) : [...self::FIELDS[$this->editedSuffix($post) === '_en' ? 'en' : 'de'], ...self::FIELDS['shared']];

        return $guard->protect($provider, $post, $this->currentFields((int) ($stored['id'] ?? 0), $stored !== [] ? $stored : ['id' => 0]) ?? [], $provider->controls($stored), $fields);
    }

    /**
     * Formular mit den gespeicherten Werten in gesperrten Feldern, für den Vergleich. Ohne Regeln bleibt es, wie es ist.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function protectedForm(array $post, int $id, int $userId): array
    {
        if ($id <= 0 || FieldGuard::restrictedActor($userId, 'page') === null || $this->findUnexpectedInput($post) !== '') {
            return $post;
        }
        $stored = $this->storedRow($id);
        $guard = $stored !== [] ? $this->fieldGuard($stored, $userId) : null;

        return $guard !== null ? $this->protectInput($guard, $post, $stored) : $post;
    }

    /**
     * Speichern aus dem Editor (4.5.0): `save_target` nennt Arbeitsfassung oder veröffentlichte Fassung. Formulare ohne `draft_version`
     * und nicht veröffentlichte Seiten ohne Arbeitsfassung speichern über `save()`.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function saveFromEditor(array $post, int $userId): array
    {
        $id = (int) (is_scalar($post['id'] ?? null) ? $post['id'] : 0);

        // Karte „Zugriff“ (4.6.1): Die Regel gilt sofort, auch wenn die übrigen Änderungen in die Arbeitsfassung kommen.
        return AccessEditor::save('page', $id, $post, $userId, fn (array $form): array => $id <= 0
            ? DraftEditor::refuseNew('page', 'page', $form, $userId) ?? $this->save(array_diff_key($form, array_flip(DraftEditor::FORM_FIELDS)), $userId)
            : (new DraftEditor())->save(new DraftKey('page', $id), $form, $userId, fn (array $direct): array => $this->save($direct, $userId)), fn (): bool => $this->areaRefusal($id, $userId) === null);
    }

    /**
     * Live-Vorschau (4.4.0, V44-03): die Seite, wie sie nach dem Speichern aussähe. Ohne Schreiben, Hooks und Medienverschiebung.
     *
     * @param array<string, mixed> $post
     * @return array{row: array<string, mixed>}|array{error: string}
     */
    public function previewRow(array $post, int $userId): array
    {
        if ($this->findUnexpectedInput($post) !== '') {
            return ['error' => 'Die Vorschau konnte das Formular nicht lesen. Bitte die Seite neu laden.'];
        }
        $template = $this->resolvePageTemplateSelection($post);
        if (isset($template['error'])) {
            return ['error' => (string) $template['error']];
        }
        $id = (int) ($post['id'] ?? 0);
        $stored = $this->storedRow($id);
        if ($id > 0 && ($stored === [] || $this->areaRefusal($id, $userId) !== null)) {
            return ['error' => 'Diese Seite ist nicht verfügbar.'];
        }
        if (($stored['status'] ?? '') === 'trash') {
            return ['error' => TrashSupport::t('trash.edit.blocked')];
        }

        return ['row' => $this->buildPreviewRow($post, $stored, $template, $userId)];
    }

    /**
     * Vorschauzeile einer vollständigen Feldmenge (4.5.0), etwa einer Arbeitsfassung: beide Sprachen aus den Feldern, der Status aus
     * der Zeile. null, wenn es die Seite nicht gibt oder die Vorlage nicht mehr passt.
     *
     * @internal Prüft keine Rechte; wer die Zeile ausgibt, muss das vorher tun.
     * @param array<string, mixed> $fields
     * @return array<string, mixed>|null
     */
    public function previewFields(int $id, array $fields): ?array
    {
        $stored = $this->storedRow($id);
        $post = $stored !== [] ? $this->completeInput($stored, $fields) : [];
        if ($post === [] || $this->findUnexpectedInput($post) !== '') {
            return null;
        }
        $template = $this->resolvePageTemplateSelection($post);

        return isset($template['error']) ? null : $this->buildPreviewRow($post, $stored, $template, (int) ($stored['author_id'] ?? 0), true);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $stored
     * @param array{provided:bool,template:string,meta_json:?string} $template
     * @return array<string, mixed>
     */
    private function buildPreviewRow(array $post, array $stored, array $template, int $authorId, bool $bothLocales = false): array
    {
        $now = date('Y-m-d H:i:s');
        $row = $stored + ['id' => 0, 'author_id' => $authorId, 'status' => 'draft', 'created_at' => $now, 'updated_at' => $now, 'title' => '', 'title_en' => '', 'slug' => '', 'slug_en' => null, 'content' => '', 'content_en' => '', 'page_template' => PageTemplateService::DEFAULT_TEMPLATE, 'page_meta_json' => null];

        foreach ($bothLocales || $stored === [] ? ['', '_en'] : [$this->editedSuffix($post)] as $suffix) {
            $texts = $this->cleanTexts($post, $suffix);
            $row = array_replace($row, $texts, ['slug' . $suffix => $this->normalizeSlug($texts['slug' . $suffix])]);
        }
        $row['slug'] = $row['slug'] !== '' ? $row['slug'] : 'vorschau';
        $row['hide_title'] = (int) ($post['hide_title'] ?? 0);
        $row['show_title_toc'] = !empty($post['show_title_toc']) ? 1 : 0;
        $row['category_id'] = (int) ($post['category_id'] ?? 0) ?: null;
        $featuredImage = $this->sanitizeMediaReference((string) ($post['featured_image'] ?? ''));
        $row['featured_image'] = $featuredImage !== '' ? $featuredImage : $this->sanitizeMediaReference((string) ($post['featured_image_temp_path'] ?? ''));
        $row['meta_title'] = $this->sanitizePlainText((string) ($post['meta_title'] ?? ''), 255);
        $row['meta_description'] = $this->sanitizePlainText((string) ($post['meta_description'] ?? ''), 2000);
        $updatedAt = $this->normalizeContentUpdatedAtInput(trim((string) ($post['content_updated_date'] ?? '')), trim((string) ($post['content_updated_time'] ?? '')));
        $row['content_updated_at'] = $updatedAt['error'] === null ? ContentExpiryService::keepSeconds($updatedAt['value'], $stored['content_updated_at'] ?? null) : ($stored['content_updated_at'] ?? null);
        if ($template['provided']) {
            $row['page_template'] = $template['template'];
            $row['page_meta_json'] = $template['meta_json'];
        }
        $row['custom_fields_json'] = CustomFieldService::getInstance()->applyInput('page', $post, isset($stored['custom_fields_json']) ? (string) $stored['custom_fields_json'] : null, false, true, $bothLocales ? CustomFieldService::ALL_ROLES : null)['json'];

        return $row;
    }

    // ── Felder (4.5.0) ───────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Werte, die das Formular für die gespeicherte Seite zeigt, zu allen Feldern aus `FIELDS`. null, wenn es sie nicht gibt.
     *
     * @internal Prüft keine Rechte.
     * @param array<string, mixed>|null $row Zeile der Tabelle, wenn sie schon gelesen ist
     * @return array<string, mixed>|null
     */
    public function currentFields(int $id, ?array $row = null): ?array
    {
        $row ??= $this->storedRow($id);
        if ($row === []) {
            return null;
        }
        $fields = [];
        foreach ([...self::FIELDS['de'], ...self::FIELDS['en']] as $field) {
            $fields[$field] = (string) ($row[$field] ?? '');
        }

        return $fields + [
            'hide_title' => empty($row['hide_title']) ? '0' : '1',
            'show_title_toc' => empty($row['show_title_toc']) ? '0' : '1',
            'page_template' => (string) ($row['page_template'] ?? PageTemplateService::DEFAULT_TEMPLATE),
            'page_meta' => ContentFormFields::templateValues(isset($row['page_meta_json']) ? (string) $row['page_meta_json'] : null, true),
        ] + ContentFormFields::fromRow('page', $row);
    }

    /**
     * Feldwerte aus einem abgeschickten Formular. Der Browser lässt leere Kästchen weg; hier bedeuten sie „aus“ statt „unverändert“.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function formFields(array $post): array
    {
        $fields = array_intersect_key($post, array_flip(array_merge(...array_values(self::FIELDS)))) + ['hide_title' => '0', 'show_title_toc' => '0'];
        foreach (['content', 'content_en'] as $field) {
            // Der Editor schreibt älteren Text schon beim Öffnen um. Hat ihn niemand bearbeitet, gilt der geladene.
            $untouched = ContentFormFields::untouchedContent($post, $field);
            if ($untouched !== null) {
                $fields[$field] = $untouched;
            } elseif (is_string($post[$field] ?? null)) {
                $fields[$field] = $this->preserveOriginalEditorContentIfUnchanged($post[$field], is_string($post[$field . '_original'] ?? null) ? $post[$field . '_original'] : '');
            }
        }

        return SEOService::formIsComplete($post) ? $fields : array_diff_key($fields, array_flip(ContentFormFields::SEO_FORM));
    }

    /**
     * Vollständige Eingabe für eine gespeicherte Seite: Felder aus `$fields`, der Rest samt Status aus der Zeile.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $fields
     * @param array<string, string> $controls Angaben aus `CONTROLS`, die beim Veröffentlichen mit geändert werden
     * @return array<string, mixed>
     */
    private function completeInput(array $stored, array $fields, array $controls = []): array
    {
        $id = (int) $stored['id'];
        $current = $this->currentFields($id, $stored) ?? [];
        $fields = array_replace($current, array_intersect_key($fields, $current));
        if ($fields['page_template'] === $current['page_template'] && $this->effectiveTemplate($current['page_template']) !== $current['page_template']) {
            // Eine Vorlage, die das aktive Theme nicht kennt, ist kein Grund, die übrigen Änderungen abzulehnen: Sie bleibt samt Zusatzfeldern gespeichert.
            unset($fields['page_template'], $fields['page_meta']);
        }

        return array_intersect_key($controls, array_flip(self::CONTROLS)) + ['id' => $id, 'editor_locale' => 'de', 'status' => (string) $stored['status']] + $fields;
    }

    /**
     * Feldmenge einer Arbeitsfassung prüfen und bereinigen (4.5.0), ohne zu schreiben: dieselben Regeln wie beim Speichern, aber mit beiden
     * Sprachen. Was fehlt, kommt aus der Zeile; Unbekanntes, Status und Termine in `$fields` zählen nicht. Gründe gegen die
     * Veröffentlichung nennt `checkPublish()`.
     *
     * @internal Prüft keine Rechte; das ist Sache des Aufrufers.
     * @param array<string, mixed> $fields
     * @param array<string, string> $controls Status und Termine, die mit veröffentlicht werden
     * @param array<string, mixed>|null $draftCustomFields bisherige eigene Felder der Arbeitsfassung; null: die der Zeile
     * @return array{success: true, fields: array<string, mixed>, save: ContentSave}|array{success: false, error: string}
     */
    public function checkFields(int $id, array $fields, int $userId, bool $autosave = false, array $controls = [], ?array $draftCustomFields = null): array
    {
        $stored = $this->storedRow($id);
        $post = $stored !== [] ? $this->completeInput($stored, $fields, $controls) : ['id' => $id];
        $save = $this->checkInput($post, $userId, true, $autosave ? ContentSave::AUTOSAVE : 'manual', $draftCustomFields, $stored);

        return $save instanceof ContentSave ? ['success' => true, 'fields' => $this->cleanedFields($save), 'save' => $save] : $save;
    }

    /** @return array<string, mixed> Feldwerte nach der Bereinigung */
    private function cleanedFields(ContentSave $save): array
    {
        $payload = $save->payload;
        $fields = [];
        foreach ([...self::FIELDS['de'], ...self::FIELDS['en'], 'hide_title', 'show_title_toc', 'featured_image', 'meta_title', 'meta_description', 'page_template'] as $field) {
            $fields[$field] = (string) ($payload[$field] ?? '');
        }

        return array_replace(array_intersect_key($save->post, array_flip(array_merge(...array_values(self::FIELDS)))), $fields, [
            'category_id' => (int) ($payload['category_id'] ?? 0),
            'featured_image_temp_path' => $save->temporaryImage,
            'page_meta' => ContentFormFields::templateValues($payload['page_meta_json'], true),
            CustomFieldService::FIELD_VALUES => $this->cleanedCustomFields($save),
        ]);
    }

    /** @return array<string, mixed> eigene Felder samt denen, die gegenüber Zeile oder Arbeitsfassung geleert sind */
    private function cleanedCustomFields(ContentSave $save): array
    {
        $custom = CustomFieldService::getInstance();
        $input = is_array($save->post[CustomFieldService::FIELD_VALUES] ?? null) ? $save->post[CustomFieldService::FIELD_VALUES] : [];
        $json = $save->payload['custom_fields_json'];

        return $custom->valuesWithBlanks('page', $json !== null ? (string) $json : null, $input + ($save->draftCustomFields ?? []) + $custom->formValues($save->existing->custom_fields_json ?? null));
    }

    /** Vorlage, mit der eine Seite angezeigt wird: Was das aktive Theme nicht kennt, gilt als Standard (4.5.0). */
    public function effectiveTemplate(string $template): string
    {
        return in_array($template, array_column($this->getPageTemplateDefinitions(), 'id'), true) ? $template : PageTemplateService::DEFAULT_TEMPLATE;
    }

    /**
     * Daten für den Editor aus Feldwerten statt aus der Zeile: nach abgelehntem Speichern, beim Sprachwechsel und für Arbeitsfassungen.
     * Zeigt Eingaben unverändert, damit sie korrigiert werden können.
     *
     * @param array<string, mixed> $post bis auf Vorlagen- und eigene Felder nur einfache Werte
     * @param bool $bothLocales Texte beider Sprachen aus `$post` statt nur die der geöffneten
     * @param array<string, mixed>|null $editData aus `getEditData()`, wenn der Aufrufer es schon gelesen hat
     * @return array<string, mixed> wie `getEditData()`
     */
    public function formEditData(array $post, string $editorLocale, bool $bothLocales = false, ?array $editData = null): array
    {
        $id = max(0, (int) ($post['id'] ?? 0));
        $editData ??= $this->getEditData($id > 0 ? $id : null);
        $stored = is_object($editData['page'] ?? null) ? (array) $editData['page'] : [];
        $draft = ['id' => $id > 0 ? $id : (int) ($stored['id'] ?? 0)];
        foreach (['de' => '', 'en' => '_en'] as $locale => $suffix) {
            // Die andere Sprache zeigt den gespeicherten Stand; bei der neuen Seite bleibt der englische Teil der Eingabe erhalten.
            $fromInput = $bothLocales || $locale === $editorLocale;
            foreach (['title', 'slug', 'content'] as $field) {
                $value = $stored[$field . $suffix] ?? null;
                $draft[$field . $suffix] = (string) ($fromInput ? ($post[$field . $suffix] ?? $value) : ($value ?? ($suffix === '_en' ? ($post[$field . $suffix] ?? null) : null)));
            }
        }
        foreach (['status' => 'draft', 'featured_image' => '', 'meta_title' => '', 'meta_description' => ''] as $field => $default) {
            $draft[$field] = (string) ($post[$field] ?? $stored[$field] ?? $default);
        }
        $draft['hide_title'] = !empty($post['hide_title']) ? 1 : 0;
        $draft['show_title_toc'] = !empty($post['show_title_toc']) ? 1 : 0;
        $draft['category_id'] = max(0, (int) ($post['category_id'] ?? $stored['category_id'] ?? 0));
        $draft['content_updated_at'] = ContentFormFields::submittedDateTime($post, 'content_updated', $stored['content_updated_at'] ?? null);
        $draft += $this->draftTemplate($post, $stored) + ContentFormFields::customFieldsDraft('page', $post, $stored) + ContentFormFields::plannedDraft($post) + ContentFormFields::expiryDraft($post);

        return array_replace($editData, [
            'page' => (object) array_merge($stored, $draft),
            'seoMeta' => array_merge(is_array($editData['seoMeta'] ?? null) ? $editData['seoMeta'] : [], ContentFormFields::seoEditorData($post, 'WebPage', 'weekly')),
        ]);
    }

    /**
     * Vorlage und Rohwerte ihrer Zusatzfelder, auch fehlerhaftes JSON. Ohne Auswahl im Formular gilt die gespeicherte.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $stored
     * @return array{page_template: string, page_meta_json: ?string}
     */
    private function draftTemplate(array $post, array $stored): array
    {
        $key = static fn (mixed $value): string => preg_replace('/[^a-z0-9_-]/i', '', is_scalar($value) ? (string) $value : '') ?? '';
        $values = [];
        foreach (is_array($post['page_meta'] ?? null) ? $post['page_meta'] : [] as $field => $value) {
            if ($key($field) !== '') {
                $values[$key($field)] = is_scalar($value) ? (string) $value : (is_array($value) ? $value : '');
            }
        }
        $json = $values !== [] ? (json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: null) : null;
        if (!array_key_exists('page_template', $post)) {
            return ['page_template' => (string) ($stored['page_template'] ?? PageTemplateService::DEFAULT_TEMPLATE), 'page_meta_json' => is_array($post['page_meta'] ?? null) ? $json : ($stored['page_meta_json'] ?? null)];
        }

        return ['page_template' => $key($post['page_template']) ?: PageTemplateService::DEFAULT_TEMPLATE, 'page_meta_json' => $json];
    }

    // ── Speichern in Phasen (4.5.0): prüfen, vorbereiten, schreiben, bekanntgeben ────────────────────────────────

    /**
     * Freigabepflicht (4.5.0): Darf das Konto die veröffentlichte Fassung nicht selbst ändern, kommt die Eingabe in die Arbeitsfassung.
     * Gilt auch für Aufrufer außerhalb des Editors, etwa Plugins.
     *
     * @param array<string, mixed> $post Formularwerte
     * @return array<string, mixed>|null null: Es darf direkt gespeichert werden
     */
    private function holdForApproval(array $post, int $userId): ?array
    {
        $id = (int) (is_scalar($post['id'] ?? null) ? $post['id'] : 0);
        $key = $id > 0 ? new DraftKey('page', $id) : null;
        if ($key === null || !ContentDraftService::getInstance()->isHeld($key, $userId)) {
            return null;
        }
        $invalid = $this->findUnexpectedInput($post);

        return $invalid !== ''
            ? $this->rejected('Ungültige Eingabe für das Feld „' . $invalid . '“. Bitte die Seite neu laden und erneut speichern.')
            : ContentDraftService::getInstance()->hold($key, $this->formFields($post), $userId, $this->editedSuffix($post) === '_en' ? 'en' : 'de', $post);
    }

    private function persist(array $post, int $userId): array
    {
        $held = $this->holdForApproval($post, $userId);
        if ($held !== null) {
            return $held;
        }
        $save = $this->checkInput($post, $userId);
        if (!$save instanceof ContentSave) {
            return $save;
        }
        $error = $this->prepareSave($save);
        if ($error !== null) {
            return $error;
        }

        try {
            if (!$this->applySave($save)) {
                return $this->rejected($save->isNew() ? 'Seite konnte nicht erstellt werden.' : 'Seite konnte nicht aktualisiert werden.');
            }

            return $this->announceSave($save);
        } catch (\Throwable $e) {
            return $this->saveFailed($e, $save);
        }
    }

    /** @return array<string, mixed> */
    private function storedRow(int $id): array
    {
        return $id > 0 ? (array) ($this->db->get_row("SELECT * FROM {$this->prefix}pages WHERE id = ? LIMIT 1", [$id]) ?: []) : [];
    }

    /** @param array<string, mixed> $post */
    private function findUnexpectedInput(array $post): string
    {
        return $this->findUnexpectedNonScalarInput(array_diff_key($post, ['page_meta' => true, CustomFieldService::FIELD_VALUES => true]));
    }

    /** @param array<string, mixed> $post */
    private function editedSuffix(array $post): string
    {
        return strtolower(trim((string) ($post['editor_locale'] ?? 'de'))) === 'en' ? '_en' : '';
    }

    /**
     * Texte einer Sprache aus der Eingabe.
     *
     * @param array<string, mixed> $post
     * @return array<string, string>
     */
    private function cleanTexts(array $post, string $suffix): array
    {
        return [
            'title' . $suffix => $this->sanitizePlainText((string) ($post['title' . $suffix] ?? ''), 255),
            'slug' . $suffix => trim((string) ($post['slug' . $suffix] ?? '')),
            'content' . $suffix => $this->preserveOriginalEditorContentIfUnchanged($post['content' . $suffix] ?? '', $post['content' . $suffix . '_original'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $stored
     * @return array<string, string>
     */
    private function storedTexts(array $stored, string $suffix): array
    {
        return [
            'title' . $suffix => $this->sanitizePlainText((string) ($stored['title' . $suffix] ?? ''), 255),
            'slug' . $suffix => trim((string) ($stored['slug' . $suffix] ?? '')),
            'content' . $suffix => (string) ($stored['content' . $suffix] ?? ''),
        ];
    }

    /**
     * Eingabe prüfen und bereinigen, für Speichern und Arbeitsfassung gleich. Schreibt nichts, löst keine Speicher-Hooks aus und verschiebt keine Medien.
     *
     * @param array<string, mixed> $post
     * @param bool $draft Arbeitsfassung: Texte beider Sprachen aus der Eingabe, keine Prüfung auf Veröffentlichung
     * @param array<string, mixed>|null $draftCustomFields bisherige eigene Felder der Arbeitsfassung
     * @return ContentSave|array{success: false, error: string}
     */
    private function checkInput(array $post, int $userId, bool $draft = false, string $revisionType = 'manual', ?array $draftCustomFields = null, ?array $stored = null): ContentSave|array
    {
        $invalidInputField = $this->findUnexpectedInput($post);
        if ($invalidInputField !== '') {
            return $this->rejected('Ungültige Eingabe für das Feld „' . $invalidInputField . '“. Bitte die Seite neu laden und erneut speichern.');
        }
        $id = (int) ($post['id'] ?? 0);
        $guard = null;
        if (!$draft && FieldGuard::restrictedActor($userId, 'page') !== null) {
            $stored ??= $this->storedRow($id);
            $guard = $id <= 0 || $stored !== [] ? $this->fieldGuard($stored, $userId, $post) : null;
            $refused = match (true) {
                $guard === null => null,
                $id > 0 => $this->areaRefusal($id, $userId),
                default => FieldGuard::targetRefusal($userId, 'page', $userId, null, (int) ($post['category_id'] ?? 0)) ?? $guard->createRefusal(),
            };
            if ($refused !== null) {
                return $refused;
            }
            $post = $guard !== null ? $this->protectInput($guard, $post, $stored) : $post;
        }
        // Seitenvorlage und Zusatzfelder vor jedem Datenbankzugriff validieren.
        $templateSelection = $this->resolvePageTemplateSelection($post);
        if (isset($templateSelection['error'])) {
            return $this->rejected((string) $templateSelection['error']);
        }

        $stored ??= $this->storedRow($id);
        if (($stored['status'] ?? '') === 'trash') {
            return $this->rejected(TrashSupport::t('trash.edit.blocked'));
        }
        $dates = $this->checkDates($post, $stored);
        $error = $dates['error'] ?? ($id > 0 && $stored === [] ? 'Die Seite existiert nicht mehr. Bitte Liste neu laden.' : null);
        if ($error !== null) {
            return $this->rejected($error);
        }
        if (!$draft && TemporaryUploads::usesForeign(ContentWorkflow::TYPE_PAGE, $post, $stored)) {
            return $this->rejected(ContentDraftService::text('temp_forbidden'));
        }

        $save = new ContentSave(ContentWorkflow::TYPE_PAGE, $id, $post, $userId, $revisionType);
        $save->guard = $guard;
        $save->existing = $stored !== [] ? (object) $stored : null;
        $save->keepSeo = $stored !== [] && !SEOService::formIsComplete($post);
        $save->temporaryImage = $this->sanitizeMediaReference((string) ($post['featured_image_temp_path'] ?? ''));
        $save->expiresAt = $dates['expires_at'];
        $save->draftCustomFields = $draftCustomFields;
        $texts = [];
        foreach (['', '_en'] as $suffix) {
            $texts += $draft || $stored === [] || $suffix === $this->editedSuffix($post) ? $this->cleanTexts($post, $suffix) : $this->storedTexts($stored, $suffix);
        }
        $texts = $this->resolveSlugs($texts);
        $categoryId = (int) ($post['category_id'] ?? 0);
        $error = $this->checkTexts($texts, $categoryId, $id);
        if ($error !== null) {
            return $this->rejected($error);
        }

        $save->slug = $texts['slug'];
        $save->payload = [
            'title' => $texts['title'],
            'title_en' => $texts['title_en'],
            'slug' => $texts['slug'],
            'slug_en' => $texts['slug_en'] !== '' ? $texts['slug_en'] : null,
            'status' => $this->requestedStatus($post),
            'content' => $texts['content'],
            'content_en' => $texts['content_en'],
            'hide_title' => (int) ($post['hide_title'] ?? 0),
            'show_title_toc' => !empty($post['show_title_toc']) ? 1 : 0,
            'category_id' => $categoryId > 0 ? $categoryId : null,
            'featured_image' => $this->sanitizeMediaReference((string) ($post['featured_image'] ?? '')),
            'meta_title' => $save->keepSeo ? (string) ($stored['meta_title'] ?? '') : $this->sanitizePlainText((string) ($post['meta_title'] ?? ''), 255),
            'meta_description' => $save->keepSeo ? (string) ($stored['meta_description'] ?? '') : $this->sanitizePlainText((string) ($post['meta_description'] ?? ''), 2000),
            'content_updated_at' => $dates['content_updated_at'],
            'page_template' => PageTemplateService::DEFAULT_TEMPLATE,
            'page_meta_json' => null,
            'custom_fields_json' => null,
        ];
        if ($templateSelection['provided']) {
            $save->payload['page_template'] = $templateSelection['template'];
            $save->payload['page_meta_json'] = $templateSelection['meta_json'];
        } elseif (array_key_exists('page_template', $stored)) {
            // Ältere Formulare ohne Vorlagenauswahl: gespeicherte Vorlage und Zusatzfelder unverändert lassen.
            $save->payload['page_template'] = $stored['page_template'];
            $save->payload['page_meta_json'] = $stored['page_meta_json'] ?? null;
        }
        $this->decideStatus($save);
        $refused = $guard !== null ? FieldGuard::targetRefusal($userId, 'page', (int) ($stored['author_id'] ?? $userId), $stored !== [] ? (int) $stored['category_id'] : null, $categoryId, (string) $save->payload['status']) : null;
        // Ein Wechsel der Kategorie oder zur Adresse der Kontaktseite kann die Seite für mehr Personen lesbar machen (4.6.1, D46-50).
        $refused ??= $draft || $stored === [] || ((int) $stored['category_id'] === $categoryId && (string) $stored['slug'] === $texts['slug']) ? null : AccessChange::categoryRefusal($userId, 'page', $id, $categoryId, $texts['slug']);
        if ($refused !== null) {
            return $refused;
        }

        // Zu lange Adressen und ein Ablaufdatum in der Vergangenheit (4.4.6): vor dem Verschieben von Medien ablehnen.
        $error = $save->keepSeo ? null : SeoMetaRepository::lengthError($post);
        $publishError = $error !== null ? $this->rejected($error) : ($draft ? null : $this->checkPublish($save));
        if ($publishError !== null) {
            return $publishError;
        }

        // Eigene Felder (4.4.0, V44-01): Pflichtfelder gelten erst beim Einreichen und Veröffentlichen.
        $customFields = $this->applyCustomFields($save, !$draft && $save->payload['status'] !== ContentStatus::DRAFT);
        if ($customFields['error'] !== null) {
            return $this->rejected($customFields['error']);
        }
        $save->payload['custom_fields_json'] = $customFields['json'];
        if ($guard !== null) {
            $save->payload = $guard->restoreColumns($save->payload, $stored);
            $save->slug = (string) $save->payload['slug'];
        }
        // Blockregeln (4.6.1, D46-50); eine Arbeitsfassung prüft die Lockerung erst beim Veröffentlichen.
        $refused = $stored !== [] && BlockRules::inUse((string) $stored['content'], (string) $stored['content_en'])
            ? BlockRules::refusal(RightsSubject::ofRow('page', $stored), !$draft && ContentStatus::isPublishing((string) $stored['status']), $stored, array_intersect_key($save->payload, ['content' => 1, 'content_en' => 1]), $userId)
            : null;
        if ($refused !== null) {
            return $refused;
        }
        $save->logContext = ['page_id' => $id, 'status' => $save->payload['status'], 'category_id' => $categoryId, 'user_id' => $userId];

        return $save;
    }

    /** @return array{success: false, error: string} */
    private function rejected(string $error): array
    {
        return ['success' => false, 'error' => $error];
    }

    /**
     * @param array<string, string> $texts
     * @return array<string, string>
     */
    private function resolveSlugs(array $texts): array
    {
        $texts['slug_en'] = $this->normalizeSlug($texts['slug_en']);
        $source = $texts['slug'] !== '' ? $texts['slug'] : $texts['slug_en'];
        $texts['slug'] = $this->normalizeSlug($source !== '' ? $source : $this->pageManager->generateSlug($texts['title'] !== '' ? $texts['title'] : $texts['title_en']));

        return $texts;
    }

    /** @param array<string, string> $texts */
    private function checkTexts(array $texts, int $categoryId, int $id): ?string
    {
        if ($texts['title'] === '' && $texts['title_en'] === '') {
            return 'Bitte mindestens einen deutschen oder englischen Titel angeben.';
        }
        if ($texts['slug'] === '') {
            return 'Bitte einen gültigen Slug angeben.';
        }
        if ($categoryId > 0 && !$this->categoryExists($categoryId)) {
            return 'Die ausgewählte Kategorie existiert nicht mehr.';
        }
        $archiveType = ContentTypeRepository::getInstance()->archiveAt($texts['slug']) ?? ContentTypeRepository::getInstance()->archiveAt($texts['slug_en']);
        if ($archiveType !== null) {
            return sprintf('Unter „/%s“ liegt die Übersicht des Inhaltstyps „%s“. Bitte einen anderen Slug wählen.', $archiveType->routePrefix, $archiveType->label);
        }
        foreach (array_unique([$texts['slug'], $texts['slug_en']]) as $candidate) {
            if (\CMS\Services\Content\Translation\LocaleRegistry::isTableLocale($candidate)) {
                return sprintf('Unter „/%s“ liegt die Startseite einer weiteren Sprache. Bitte einen anderen Slug wählen.', $candidate);
            }
        }
        if ($this->isSlugTaken($texts['slug'], $id)) {
            return 'Dieser Slug ist bereits vergeben.' . \CMS\Services\Content\Translation\TranslationRepository::getInstance()->trashNote('page', $texts['slug'], $id);
        }
        if ($texts['slug_en'] !== '' && $this->isLocalizedSlugTaken($texts['slug_en'], $id)) {
            return 'Dieser englische Slug ist bereits vergeben.' . \CMS\Services\Content\Translation\TranslationRepository::getInstance()->trashNote('page', $texts['slug_en'], $id);
        }

        return null;
    }

    /**
     * Datumsfelder prüfen. Geplantes Datum, Ablauf und Prüftermin schreiben FeatureHooks\EditorialCalendarHooks und ContentExpiryHooks.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $stored
     * @return array{error: ?string, content_updated_at: ?string, expires_at: ?string}
     */
    private function checkDates(array $post, array $stored): array
    {
        $text = static fn (string $field): string => is_scalar($post[$field] ?? null) ? (string) $post[$field] : '';
        $contentUpdatedAtInput = $this->normalizeContentUpdatedAtInput(trim($text('content_updated_date')), trim($text('content_updated_time')));
        $plannedAtInput = EditorialCalendarService::normalizePlannedAtInput($text('planned_date'), $text('planned_time'));
        $expiresAtInput = ContentExpiryService::normalizeInput($text('expires_date'), $text('expires_time'), 'Ablaufdatum');
        $reviewDueInput = ContentExpiryService::normalizeInput($text('review_due_date'), '', 'Wiedervorlage');

        return [
            'error' => $contentUpdatedAtInput['error'] ?? $plannedAtInput['error'] ?? $expiresAtInput['error'] ?? $reviewDueInput['error'],
            'content_updated_at' => ContentExpiryService::keepSeconds($contentUpdatedAtInput['value'], $stored['content_updated_at'] ?? null),
            // Ohne Feld im Formular gilt das gespeicherte Ablaufdatum.
            'expires_at' => array_key_exists('expires_date', $post) ? $expiresAtInput['value'] : (string) ($stored['expires_at'] ?? ''),
        ];
    }

    /** @param array<string, mixed> $post */
    private function requestedStatus(array $post): string
    {
        if (is_scalar($post['publish_intent'] ?? null) && (string) $post['publish_intent'] === 'submit') {
            return ContentStatus::PENDING;
        }
        $status = (string) ($post['status'] ?? '');
        if (in_array($status, ['published', 'draft', 'private', 'pending'], true)) {
            return $status;
        }
        $defaultStatus = function_exists('get_option') ? (string) get_option('setting_page_default_status', 'draft') : 'draft';

        return in_array($defaultStatus, ['published', 'draft', 'private'], true) ? $defaultStatus : 'draft';
    }

    /** Vier-Augen-Prinzip (4.1.0, 3a): ohne Freigaberecht wird aus „Veröffentlichen“/„Privat“ eine Einreichung. */
    private function decideStatus(ContentSave $save): void
    {
        $workflow = ContentWorkflow::instance();
        $currentStatus = $save->currentStatus();
        $save->canPublish = $workflow->canPublish(
            ContentWorkflow::TYPE_PAGE,
            $save->userId,
            $save->existing !== null ? (int) ($save->existing->author_id ?? 0) : $save->userId,
            null,
            $currentStatus === ContentStatus::PENDING ? $workflow->lastSubmitterId(ContentWorkflow::TYPE_PAGE, $save->id) : 0
        ) && ($save->guard === null || ($save->guard->publishes() && $save->guard->publishes(at: RightsSubject::draft('page', (int) ($save->existing->author_id ?? $save->userId), (int) $save->payload['category_id']))));
        $statusDecision = ContentWorkflow::resolveSaveStatus((string) $save->payload['status'], $currentStatus, $save->canPublish, ContentWorkflow::TYPE_PAGE);
        $save->payload['status'] = $statusDecision['status'];
        $save->submittedForReview = $statusDecision['downgraded'];
        $save->privateHeld = isset($statusDecision['private_held']);
        $save->workflowComment = ContentWorkflow::cleanComment(is_scalar($save->post['workflow_comment'] ?? null) ? (string) $save->post['workflow_comment'] : '');
    }

    /**
     * Gründe gegen die Veröffentlichung im Zielstatus: Ablaufdatum, bei Arbeitsfassungen auch Pflichtfelder. Liest nur.
     *
     * @param bool $customFields auch die Pflichtfelder prüfen; beim Speichern geschieht das mit der Übernahme der eigenen Felder
     * @return array{success: false, error: string}|null Fehlerantwort oder null
     */
    public function checkPublish(ContentSave $save, bool $customFields = false): ?array
    {
        // Release-Paket (4.5.1): Solange der Inhalt dort steht, erscheint er mit dem Paket.
        $publishedAt = $save->existing->published_at ?? null;
        $held = $save->isAutosave() ? null : ReleaseService::getInstance()->saveRefusal(ContentWorkflow::TYPE_PAGE, $save->id, $save->currentStatus(), $publishedAt, (string) $save->payload['status'], $publishedAt);
        if ($held !== null) {
            return $this->rejected($held);
        }
        $error = $save->isAutosave() ? null : ContentExpiryService::instance()->publishError((string) $save->payload['status'], $save->expiresAt);
        if ($error === null && $customFields && $save->payload['status'] !== ContentStatus::DRAFT) {
            $error = $this->applyCustomFields($save, true)['error'];
        }

        return $error !== null ? $this->rejected($error) : null;
    }

    /** @return array{error: ?string, json: ?string} */
    private function applyCustomFields(ContentSave $save, bool $enforceRequired): array
    {
        $custom = CustomFieldService::getInstance();
        $storedJson = isset($save->existing->custom_fields_json) ? (string) $save->existing->custom_fields_json : null;
        if ($save->draftCustomFields === null) {
            return $custom->applyInput('page', $save->post, $storedJson, $enforceRequired, $save->isAutosave());
        }
        // Wie bei Beiträgen: Werte anderer Rollen aus der Arbeitsfassung bleiben, geprüft wird nur, was die eigene Rolle bearbeitet.
        $result = $custom->applyInput('page', $save->post, $custom->withValues($storedJson, $save->draftCustomFields), false, true, CustomFieldService::ALL_ROLES);

        return $custom->applyInput('page', $save->post, $result['json'], $enforceRequired, $save->isAutosave());
    }

    /**
     * Phase „vorbereiten“, vor der Transaktion: alles, was sich nicht zurückrollen lässt oder eine Transaktion beenden könnte –
     * temporäre Medien, Speicherfilter, Dienste mit Tabellenprüfung.
     *
     * @internal für PagesModule und Arbeitsfassungen
     * @return array<string, mixed>|null Fehlerantwort oder null, wenn geschrieben werden darf
     */
    public function prepareSave(ContentSave $save): ?array
    {
        $this->relocateMedia($save);
        $refused = $this->filterPayload($save);
        if ($refused !== null) {
            return $refused;
        }

        try {
            SEOService::getInstance();
        } catch (\Throwable $e) {
            return $this->saveFailed($e, $save);
        }

        return null;
    }

    private function relocateMedia(ContentSave $save): void
    {
        $payload = &$save->payload;
        try {
            $contentMediaPlacement = ContentMediaPlacementService::getInstance();
            [$payload['content'], $payload['content_en']] = $contentMediaPlacement->relocateTemporaryContentMediaBatch([$payload['content'], $payload['content_en']], 'page', $save->slug);
            $payload['featured_image'] = $contentMediaPlacement->relocateTemporaryFeaturedImage($payload['featured_image'], $save->temporaryImage, 'page', $save->slug);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.pages')->warning('Temporäre Seitenmedien konnten beim Speichern nicht vollständig verarbeitet werden.', [
                'page_id' => $save->id,
                'slug' => $save->slug,
                'featured_image' => $payload['featured_image'],
                'featured_image_temp_path' => $save->temporaryImage,
                'exception' => $e->getMessage(),
            ]);
        }
        if ($save->mediaMoved !== null) {
            ($save->mediaMoved)(array_map(strval(...), array_intersect_key($payload, array_flip(['content', DraftFields::english('content'), 'featured_image']))));
        }
    }

    /** @return array<string, mixed>|null Ablehnung: Ein Filter schiebt die Seite in eine Kategorie außerhalb des Bereichs (4.6.1). */
    private function filterPayload(ContentSave $save): ?array
    {
        $categoryId = (int) $save->payload['category_id'];
        $status = (string) $save->payload['status'];
        $savePayload = $save->payload;
        $filteredPayload = Hooks::applyFilters('cms_prepare_page_save_payload', $savePayload, $save->post, $save->id, $save->userId);
        if (is_array($filteredPayload)) {
            $savePayload = array_merge($savePayload, $filteredPayload);
        }
        // Auch ein Filter darf das Freigaberecht nicht umgehen.
        $filteredStatus = (string) ($savePayload['status'] ?? $status);
        $filteredDecision = ContentWorkflow::resolveSaveStatus(ContentStatus::isEditable($filteredStatus) ? $filteredStatus : $status, $save->currentStatus(), $save->canPublish, ContentWorkflow::TYPE_PAGE);
        $savePayload['status'] = $filteredDecision['status'];
        $save->payload = $savePayload;
        $save->submittedForReview = $save->submittedForReview || $filteredDecision['downgraded'];
        $save->privateHeld = $save->privateHeld || isset($filteredDecision['private_held']);

        return FieldGuard::targetRefusal($save->userId, 'page', (int) ($save->existing->author_id ?? $save->userId), $categoryId, (int) $savePayload['category_id'], (string) $savePayload['status'])
            ?? ($categoryId === (int) $savePayload['category_id'] && $save->slug === (string) $savePayload['slug'] ? null : AccessChange::categoryRefusal($save->userId, 'page', $save->id, (int) $savePayload['category_id'], (string) $savePayload['slug']));
    }

    /**
     * Phase „schreiben“: nur Datenbank, alles oder nichts (4.4.6) – eine halb gespeicherte Seite wäre etwa ohne ihr „noindex“ öffentlich.
     * Läuft auch in einer äußeren Transaktion; Fehler gehen als Ausnahme an den Aufrufer.
     *
     * @internal für PagesModule und Arbeitsfassungen, nach `prepareSave()`
     * @return bool false, wenn der PageManager die Zeile nicht schreiben konnte
     */
    public function applySave(ContentSave $save): bool
    {
        $save->savedId = Transaction::run($this->db, function () use ($save): int {
            $id = $save->isNew() ? $this->insertRow($save) : ($this->pageManager->updatePage($save->id, $save->guard !== null ? FieldGuard::keepNull($save->payload, (array) $save->existing) : $save->payload) ? $save->id : 0);
            if ($id > 0 && !$save->keepSeo) {
                SEOService::getInstance()->saveContentMeta('page', $id, $save->post);
            }
            // 4.6.1 (B46-05): Der Editor kennt für Seiten keinen Termin. Wer einen Entwurf veröffentlicht, meint „jetzt“.
            if ($id > 0 && $save->existing !== null && $save->currentStatus() !== ContentStatus::PUBLISHED
                && \cms_post_is_scheduled(['status' => $save->payload['status'], 'published_at' => $save->existing->published_at ?? null])) {
                $this->db->execute("UPDATE {$this->prefix}pages SET published_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), $id]);
            }
            if ($save->isNew()) {
                AccessEditor::applyNew('page', $id, $save->post, $save->userId);
            }

            return $id;
        });

        return $save->savedId > 0;
    }

    private function insertRow(ContentSave $save): int
    {
        $payload = $save->payload;
        $id = $this->pageManager->createPage((string) $payload['title'], (string) $payload['content'], (string) $payload['status'], $save->userId, (int) $payload['hide_title']);
        if ($id > 0) {
            $values = [
                'slug' => (string) $payload['slug'],
                'slug_en' => $payload['slug_en'],
                'title_en' => (string) ($payload['title_en'] ?? ''),
                'content_en' => (string) ($payload['content_en'] ?? ''),
                'show_title_toc' => (int) $payload['show_title_toc'],
                'category_id' => $payload['category_id'],
                'featured_image' => (string) $payload['featured_image'],
                'meta_title' => (string) $payload['meta_title'],
                'meta_description' => (string) $payload['meta_description'],
                'content_updated_at' => $payload['content_updated_at'],
                'page_template' => (string) ($payload['page_template'] ?? PageTemplateService::DEFAULT_TEMPLATE),
                'page_meta_json' => $payload['page_meta_json'] ?? null,
                'custom_fields_json' => $payload['custom_fields_json'] ?? null,
            ];
            $columns = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values)));
            $this->db->execute("UPDATE {$this->prefix}pages SET {$columns} WHERE id = ?", [...array_values($values), $id]);
        }

        return $id;
    }

    /**
     * Phase „bekanntgeben“, nach dem Commit: Weiterleitung, Hooks, Freigabeverlauf, Cache und Meldung.
     *
     * @internal für PagesModule und Arbeitsfassungen, nach `applySave()`
     * @return array<string, mixed> Antwort des Speicherns
     */
    public function announceSave(ContentSave $save): array
    {
        $id = $save->savedId;
        $status = (string) $save->payload['status'];
        // Nur für Seiten, die öffentlich waren (4.4.6): Die Adresse eines Entwurfs kennt niemand, und die Weiterleitung
        // belegte sie für andere Inhalte.
        if ($save->currentStatus() === ContentStatus::PUBLISHED) {
            $this->createSlugRedirectIfNeeded((string) ($save->existing->slug ?? ''), $save->slug, (string) ($save->existing->slug_en ?? ''), (string) ($save->payload['slug_en'] ?? ''));
        }
        $hookNotice = $this->runSaveHook($id, $save->payload, $save->post);
        ApprovalRunService::getInstance()->afterEdit(ContentWorkflow::TYPE_PAGE, $id, $save->userId);
        $workflowAction = ContentWorkflow::instance()->recordTransition(ContentWorkflow::TYPE_PAGE, $id, $save->currentStatus(), $status, $save->userId, $save->workflowComment);
        $this->clearContentCacheIfEnabled($save->isNew() ? 'page_create' : 'page_update', $id);
        $message = $this->appendWorkflowNotice($save->savedMessage ?: ($save->isNew() ? 'Seite erstellt.' : 'Seite aktualisiert.'), $save->submittedForReview, $workflowAction, $save->privateHeld);

        $message .= $hookNotice . ($save->keepSeo && ($save->guard === null || $save->guard->writes('meta_title')) ? SEOService::KEPT_NOTICE : '');

        return ['success' => true, 'id' => $id, 'status' => $status, 'workflow_action' => $workflowAction, 'message' => $save->guard !== null ? $save->guard->withNotice($message) : $message];
    }

    /** @return array<string, mixed> */
    private function saveFailed(\Throwable $e, ContentSave $save): array
    {
        if ($e instanceof AccessRefused) {
            return $this->rejected($e->getMessage());
        }

        return $this->failResult('pages.save.failed', 'Seite konnte nicht gespeichert werden.', $e, $save->logContext);
    }

    /**
     * Kopiert die deutschen Editor-Inhalte serverseitig in die englischen Felder.
     *
     * Medienreferenzen und Layoutdaten bleiben erhalten; Editor.js-Block-IDs werden
     * entfernt, damit die EN-Fassung keine doppelten Block-IDs übernimmt.
     *
     * Gibt es eine Arbeitsfassung, wird darin kopiert; sonst verschwände das Ergebnis hinter ihr (4.5.0).
     *
     * @param array<string, mixed>|null $post Editorformular (4.5.0): Die Kopie ersetzt nur Texte, die es gezeigt hat
     */
    public function copyGermanToEnglish(int $id, int $userId = 0, ?array $post = null): array
    {
        $direct = fn (): array => $this->writeEnglish($id, null, $userId);
        $stored = FieldGuard::restrictedActor($userId, 'page') !== null ? $this->storedRow($id) : [];
        $refused = $this->areaRefusal($id, $userId) ?? ($stored !== [] ? $this->fieldGuard($stored, $userId)?->copyRefusal(['title_en', 'content_en']) : null);
        if ($refused !== null) {
            return $refused + ['id' => $id];
        }

        return $id > 0 ? (new DraftEditor())->replace(new DraftKey('page', $id), $post, $this->englishTexts(...), $userId, $direct) + ['id' => $id] : $direct();
    }

    /**
     * @param array<string, mixed> $source deutsche Texte
     * @return array{title_en: string, content_en: string}|null null ohne Text
     */
    private function englishTexts(array $source): ?array
    {
        $title = $this->sanitizePlainText((string) ($source['title'] ?? ''), 255);
        $content = (string) ($source['content'] ?? '');

        return $title === '' && trim($content) === '' ? null : ['title_en' => $title, 'content_en' => $this->prepareEditorContentForLanguageCopy($content)];
    }

    /**
     * Inhalte einer Version in die Arbeitsfassung übernehmen (4.5.0); die veröffentlichte Fassung bleibt, wie sie ist.
     *
     * @param array<string, mixed> $post Formular; ohne die Angaben zur Arbeitsfassung wird nichts ersetzt, was sich vom Inhalt der Version
     *        unterscheidet
     * @return array<string, mixed>
     */
    public function loadRevisionIntoDraft(int $id, int $revisionId, int $userId, array $post = []): array
    {
        $refused = $this->areaRefusal($id, $userId);
        if ($refused !== null) {
            return $refused;
        }
        $revision = array_column($this->pageManager->storedRevisions($id), null, 'id')[$revisionId] ?? null;
        if ($revision === null || $id <= 0) {
            return ['success' => false, 'error' => 'Diese Version wurde nicht gefunden.'];
        }

        $key = new DraftKey('page', $id);
        $current = (new DraftEditor())->fields($key, $userId) ?? $this->currentFields($id) ?? [];
        $fields = [];
        foreach (['title', 'content', DraftFields::english('title'), DraftFields::english('content')] as $field) {
            // Ältere Versionen kennen manche Felder nicht; die bleiben, wie sie sind.
            if (($revision[$field] ?? null) !== null) {
                $fields[$field] = (string) $revision[$field];
            }
        }
        $notes = [];
        $template = (string) ($revision['page_template'] ?? '');
        if ($template !== '' && $this->effectiveTemplate($template) === $template) {
            $fields += ['page_template' => $template, 'page_meta' => ContentFormFields::templateValues($revision['page_meta_json'] ?? null, true)];
        } elseif ($template !== '' && $template !== ($current['page_template'] ?? '')) {
            $notes[] = ContentDraftService::text('revision_template');
        }
        if (($revision['custom_fields_json'] ?? null) !== null) {
            // Felder, die es damals nicht gab, werden leer, wie beim Wiederherstellen eines Beitrags.
            $fields += [CustomFieldService::FIELD_PRESENT => '1', CustomFieldService::FIELD_VALUES => CustomFieldService::getInstance()->formValues((string) $revision['custom_fields_json']) + array_fill_keys(array_keys((array) ($current[CustomFieldService::FIELD_VALUES] ?? [])), '')];
        }
        $guard = FieldGuard::restrictedActor($userId, 'page') !== null ? $this->fieldGuard($this->storedRow($id), $userId) : null;
        if ($guard !== null) {
            $fields = $guard->restorable(new PageDraftProvider($this->db), $fields, $current, $userId);
            $notes = [...$notes, ...array_filter([$guard->notice()])];
        }

        $notes = [...$notes, ...array_filter([BlockRules::restoreNotice($current, $fields)])];

        return (new DraftEditor())->loadRevision($key, $post, $fields, $userId, (string) $revision['created_at'], $notes);
    }

    /**
     * Rückfrage vor dem Laden einer Version in die Arbeitsfassung (4.5.0). Sie nennt die Änderungen, die dabei wegfallen können.
     *
     * @param array<string, string> $changes Einheiten, die die Arbeitsfassung ändert, mit Bezeichnung
     */
    public static function revisionQuestion(array $changes): string
    {
        return DraftEditor::revisionQuestion($changes, self::REVISION_UNITS);
    }

    /**
     * Übersetzte Texte in die englischen Felder schreiben (XLIFF-Austausch, 4.4.2). Status und Adressen bleiben.
     *
     * @param array{title: string, content: string, excerpt: string} $texts bereinigter Inhalt; Seiten führen keinen englischen Kurztext
     */
    public function saveEnglishTexts(int $id, array $texts, int $userId = 0): array
    {
        return $this->writeEnglish($id, $texts, $userId);
    }

    /** @param array{title: string, content: string, excerpt: string}|null $texts null = deutsche Fassung kopieren */
    private function writeEnglish(int $id, ?array $texts, int $userId): array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige Seiten-ID.'];
        }
        $refused = $this->areaRefusal($id, $userId);
        if ($refused !== null) {
            return $refused;
        }

        try {
            $page = $this->pageManager->storedPage($id);
            if ($page === null) {
                return ['success' => false, 'error' => 'Die Seite wurde nicht gefunden.'];
            }

            if ((string) ($page['status'] ?? '') === 'trash') {
                return ['success' => false, 'error' => TrashSupport::t('trash.edit.blocked')];
            }

            $payload = $this->englishTexts($texts ?? $page);
            if ($payload === null) {
                return ['success' => false, 'error' => 'Die deutsche Seite enthält keinen kopierbaren Inhalt.'];
            }
            $guard = FieldGuard::restrictedActor($userId, 'page') !== null ? $this->fieldGuard($page, $userId) : null;
            if ($guard !== null) {
                // 4.6.1: Gesperrte englische Felder behalten ihren Wert.
                $payload = $guard->keepLockedFields($payload, $page);
            }
            if (ContentDraftService::getInstance()->isHeld(new DraftKey('page', $id), $userId, locale: 'en')) {
                return ContentDraftService::getInstance()->hold(new DraftKey('page', $id), $payload, $userId, 'en');
            }

            $refused = BlockRules::inUse((string) ($page['content_en'] ?? ''))
                ? BlockRules::refusal(RightsSubject::ofRow('page', $page), ContentStatus::isPublishing((string) ($page['status'] ?? '')), $page, ['content_en' => (string) ($payload['content_en'] ?? '')], $userId)
                : null;
            if ($refused !== null) {
                return $refused;
            }
            if (!$this->pageManager->updatePage($id, $payload)) {
                return ['success' => false, 'error' => 'Die englischen Seiteninhalte konnten nicht aktualisiert werden.'];
            }

            Hooks::doAction('cms_after_page_copy_de_to_en', $id, $payload, $userId);
            $this->clearContentCacheIfEnabled('page_copy_de_to_en', $id);
            AuditLogger::instance()->log(
                AuditLogger::CAT_CONTENT,
                $texts !== null ? 'pages.english_texts' : 'pages.copy_de_to_en',
                $texts !== null ? 'Englische Seiteninhalte aus einer Übersetzung gespeichert.' : 'Deutsche Seiteninhalte nach EN kopiert.',
                'pages',
                $id,
                ['page_id' => $id, 'user_id' => $userId],
                'info'
            );

            return ['success' => true, 'id' => $id, 'message' => $texts !== null ? 'Englische Seiteninhalte gespeichert.' : 'Deutsche Inhalte wurden serverseitig nach EN kopiert.'];
        } catch (\Throwable $e) {
            return $this->failResult('pages.copy_de_to_en.failed', 'Englische Seiteninhalte konnten nicht gespeichert werden.', $e, ['page_id' => $id, 'user_id' => $userId]);
        }
    }

    /**
     * „Löschen“ verschiebt Seiten in den Papierkorb (endgültig löschen: `deletePermanently()`).
     */
    public function delete(int $id): array
    {
        return $this->trash($id);
    }

    public function trash(int $id): array
    {
        $guard = $this->guardTrashTarget($id, ContentRights::TRASH);

        return $guard ?? $this->trashActions()->trash([$id], $this->currentUserId());
    }

    public function restore(int $id): array
    {
        $guard = $this->guardTrashTarget($id, ContentRights::TRASH);

        return $guard ?? $this->trashActions()->restore([$id], $this->currentUserId());
    }

    public function deletePermanently(int $id, bool $confirmed = false): array
    {
        $guard = $this->guardTrashTarget($id, ContentRights::DELETE);

        return $guard ?? $this->trashActions()->delete([$id], $this->currentUserId(), $confirmed);
    }

    /**
     * Leert den Seiten-Papierkorb (höchstens `TrashService::EMPTY_BATCH_LIMIT` Einträge je Aufruf).
     */
    public function emptyTrash(bool $confirmed = false): array
    {
        try {
            return $this->trashActions()->emptyTrash(
                $this->getTrashedPageIds(TrashService::EMPTY_BATCH_LIMIT),
                $this->currentUserId(),
                $confirmed,
                fn (): int => count($this->getTrashedPageIds(TrashService::EMPTY_BATCH_LIMIT + 1))
            );
        } catch (\Throwable $e) {
            return $this->failResult('pages.trash.empty_failed', TrashSupport::t('trash.error.failed'), $e);
        }
    }

    private function trashProvider(): PageTrashProvider
    {
        return $this->trashProvider ??= new PageTrashProvider($this->db);
    }

    private function trashActions(): TrashListActions
    {
        return new TrashListActions($this->trashProvider(), 'pages');
    }

    private function currentUserId(): int
    {
        $user = \CMS\Auth::getCurrentUser();

        return (int) ($user->id ?? 0);
    }

    private function guardTrashTarget(int $id, string $action): ?array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige Seiten-ID.'];
        }

        // 4.6.1: Seiten außerhalb des eigenen Bereichs verhalten sich wie fehlende.
        if (!$this->pageExists($id) || BulkRights::allowed('page', $action === ContentRights::DELETE ? 'delete_permanently' : 'trash', [$id]) === []) {
            return ['success' => false, 'error' => 'Seite wurde nicht gefunden oder bereits gelöscht.'];
        }

        return null;
    }

    /**
     * @return list<int>
     */
    private function getTrashedPageIds(int $limit): array
    {
        return $this->trashProvider()->deletableIds($limit);
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private function withoutTrashedPages(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return array_values(array_map('intval', $this->db->get_col(
            "SELECT id FROM {$this->prefix}pages WHERE id IN ({$placeholders}) AND status <> 'trash'",
            $ids
        ) ?: []));
    }

    /**
     * @param list<int> $ids
     * @return list<int> IDs, deren Status vom Zielstatus abweicht
     */
    private function pageIdsWithOtherStatus(array $ids, string $status): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return array_values(array_map('intval', $this->db->get_col(
            "SELECT id FROM {$this->prefix}pages WHERE id IN ({$placeholders}) AND NOT (status <=> ?)",
            array_merge($ids, [$status])
        ) ?: []));
    }

    /**
     * Folgeaktionen eines Statuswechsels per Sammelaktion wie beim Einzelspeichern: Suchindex, Sitemaps und
     * IndexNow hängen an cms_after_page_save.
     *
     * @param list<int> $ids Nur Seiten, deren Status sich tatsächlich geändert hat
     */
    private function afterBulkStatusChange(array $ids, string $status, string $bulkAction): void
    {
        foreach ($ids as $id) {
            try {
                Hooks::doAction('cms_after_page_save', (int) $id, ['status' => $status, 'bulk_action' => $bulkAction], []);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('admin.pages')->warning('Folgeaktionen nach Sammelaktion fehlgeschlagen.', [
                    'page_id' => (int) $id,
                    'bulk_action' => $bulkAction,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Die Seite ist hier schon gespeichert: Wirft eine Folgeaktion, laufen die übrigen weiter, und die Meldung bleibt „gespeichert“.
     *
     * @param array<string, mixed> $savePayload
     * @param array<string, mixed> $post
     * @return string Zusatz zur Meldung, wenn eine Folgeaktion scheiterte, sonst leer
     */
    private function runSaveHook(int $id, array $savePayload, array $post): string
    {
        $notice = '';
        Hooks::doActionIsolated('cms_after_page_save', static function (\Throwable $e) use ($id, &$notice): void {
            $notice = ' Eine Folgeaktion, etwa eines Plugins, ist fehlgeschlagen. Einzelheiten stehen im Protokoll.';
            Logger::instance()->withChannel('admin.pages')->warning('Folgeaktion nach dem Speichern fehlgeschlagen.', ['page_id' => $id, 'exception' => $e->getMessage()]);
        }, $id, $savePayload, $post);

        return $notice;
    }

    /** Eingereichte Inhalte, die eine Sammelaktion geändert hat, beginnen mit der Freigabe neu (4.5.1). @param list<int> $ids */
    private function afterBulkEdit(array $ids): void
    {
        foreach (ApprovalStages::isActive(ContentWorkflow::TYPE_PAGE) ? $ids : [] as $id) {
            ApprovalRunService::getInstance()->afterEdit(ContentWorkflow::TYPE_PAGE, (int) $id, $this->currentUserId());
        }
    }

    private function appendWorkflowNotice(string $message, bool $submittedForReview, ?string $workflowAction, bool $privateHeld = false): string
    {
        if ($privateHeld) {
            return $message . ' ' . ApprovalStages::text('private_held');
        }
        if ($submittedForReview && ApprovalStages::isActive(ContentWorkflow::TYPE_PAGE)) {
            return $message . ' ' . ApprovalStages::text('submitted');
        }
        if ($submittedForReview) {
            return $message . ' ' . (ContentWorkflow::instance()->isSecondPersonRequired()
                ? 'Zur Prüfung eingereicht – eine zweite Person muss die Seite freigeben.'
                : 'Zur Prüfung eingereicht – Ihnen fehlt das Recht zum Veröffentlichen.');
        }

        return match ($workflowAction) {
            ContentWorkflow::ACTION_SUBMITTED => $message . ' Zur Prüfung eingereicht.',
            ContentWorkflow::ACTION_APPROVED => $message . ' Freigegeben.',
            ContentWorkflow::ACTION_RETURNED => $message . ' Zurückgegeben.',
            default => $message,
        };
    }

    /**
     * Freigeben/Zurückgeben/Kommentieren/Vorschau-Link aus Editor oder Liste.
     *
     * @param string $baseVersion Stand, den die prüfende Person geöffnet hat (4.4.6); leer = ohne Prüfung
     * @param string $approvalVersion dasselbe für Freigabestufen (4.5.1), dort Pflicht
     * @return array<string, mixed>
     */
    public function workflowAction(string $action, int $id, string $comment, string $baseVersion = '', string $approvalVersion = ''): array
    {
        $subject = $id > 0 ? RightsSubject::load('page', $id) : null;
        if ($subject === null || !ContentEditPermission::currentUserCanEdit(ContentEditPermission::TYPE_PAGE, $subject->authorId, $subject)) {
            return ['success' => false, 'error' => 'Sie dürfen diese Seite nicht bearbeiten.'];
        }

        return !in_array($action, self::APPROVING_ACTIONS, true) ? $this->runWorkflowAction($action, $id, $comment) : EditVersionGuard::ifUnchanged(
            ContentWorkflow::TYPE_PAGE . $id,
            $baseVersion,
            // Wartet die Seite nicht mehr auf eine Prüfung, meldet das approve().
            static fn (): string => (ContentWorkflow::instance()->statusMap(ContentWorkflow::TYPE_PAGE, [$id])[$id] ?? '') === ContentStatus::PENDING
                ? ReusableBlockService::getInstance()->reviewVersion(EditLockService::getInstance()->version(EditLockService::TYPE_PAGE, $id), 'page', $id) : '',
            fn (): array => $this->runWorkflowAction($action, $id, $comment, $approvalVersion)
        );
    }

    /** @return array<string, mixed> */
    private function runWorkflowAction(string $action, int $id, string $comment, string $approvalVersion = ''): array
    {
        $workflow = ContentWorkflow::instance();
        $userId = $this->currentUserId();
        // Der Editor zeigt die Arbeitsfassung, freigegeben würde die gespeicherte (4.5.0).
        if (in_array($action, self::APPROVING_ACTIONS, true) && ContentDraftService::getInstance()->find(new DraftKey('page', $id)) !== null) {
            return ['success' => false, 'error' => ContentDraftService::text('approve_blocked')];
        }
        $result = match ($action) {
            'approve' => $workflow->approve(ContentWorkflow::TYPE_PAGE, $id, $userId, $comment, null, $approvalVersion),
            'emergency' => ApprovalRunService::getInstance()->emergency(ContentWorkflow::TYPE_PAGE, $id, $userId, $approvalVersion, $comment),
            'publish' => ApprovalRunService::getInstance()->publishApproved(ContentWorkflow::TYPE_PAGE, $id, $userId, $approvalVersion),
            'return' => $workflow->returnToAuthor(ContentWorkflow::TYPE_PAGE, $id, $userId, $comment),
            'submit' => $workflow->submit(ContentWorkflow::TYPE_PAGE, $id, $userId, $comment),
            'comment' => $workflow->addComment(ContentWorkflow::TYPE_PAGE, $id, $userId, $comment),
            'preview_link' => $workflow->createPreviewLink(ContentWorkflow::TYPE_PAGE, $id, $userId),
            'preview_revoke' => ['success' => true, 'message' => $workflow->revokePreviewLinks(ContentWorkflow::TYPE_PAGE, $id, $userId) . ' Vorschau-Link(s) widerrufen.'],
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
        if (!empty($result['success']) && ($result['published'] ?? true) && in_array($action, [...self::APPROVING_ACTIONS, 'return', 'submit'], true)) {
            $this->clearContentCacheIfEnabled('page_workflow_' . $action, $id);
            AuditLogger::instance()->log(
                AuditLogger::CAT_CONTENT,
                'page.workflow.' . $action,
                sprintf('Seite #%d: %s', $id, ContentWorkflow::actionLabel(match ($action) {
                    'approve', 'publish' => ContentWorkflow::ACTION_APPROVED,
                    'emergency' => ContentWorkflow::ACTION_EMERGENCY,
                    'return' => ContentWorkflow::ACTION_RETURNED,
                    default => ContentWorkflow::ACTION_SUBMITTED,
                })),
                'pages',
                $id,
                [],
                'info'
            );
        }

        return $result;
    }

    /**
     * Sammelaktion ohne die Inhalte in `$left`, mit dem Grund dahinter.
     *
     * @param list<int> $left
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    private function bulkWithout(array $left, string $action, array $ids, array $payload, string $note): array
    {
        $rest = array_values(array_diff($ids, $left));
        $result = $rest !== [] ? $this->bulkAction($action, $rest, $payload) : ['success' => false, 'error' => ''];
        $text = $result['success'] ? 'message' : 'error';

        return ['type' => 'warning', $text => trim($result[$text] . ' ' . $note)] + $result;
    }

    /**
     * Bulk-Aktion ausführen
     */
    public function bulkAction(string $action, array $ids, array $payload = []): array
    {
        $action = $this->normalizeBulkAction($action);

        if (empty($ids)) {
            return ['success' => false, 'error' => 'Keine Einträge ausgewählt.'];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['success' => false, 'error' => 'Keine gültigen Seiten-IDs ausgewählt.'];
        }

        // 4.6.1: Mit Bereichsregeln überspringt die Aktion, was die Rolle so nicht ändern darf.
        $allowed = BulkRights::allowed('page', $action, $ids);
        if ($allowed !== null && count($allowed) < count($ids)) {
            return BulkRights::withSkipped($allowed !== [] ? $this->bulkAction($action, $allowed, $payload) : null, count($ids) - count($allowed));
        }

        $existingIds = $this->getExistingPageIds($ids);
        if ($existingIds === []) {
            return ['success' => false, 'error' => 'Die ausgewählten Seiten existieren nicht mehr. Bitte Liste neu laden.'];
        }

        if (count($existingIds) !== count($ids)) {
            return ['success' => false, 'error' => 'Mindestens eine ausgewählte Seite existiert nicht mehr. Bitte Liste neu laden und Aktion erneut ausführen.'];
        }

        $ids = $existingIds;
        if ($action === 'set_access') {
            // Die Regel gehört nicht zur Arbeitsfassung; wer lockern darf, prüft AccessChange je Seite (4.6.1).
            $rule = AccessSummary::parse($payload[AccessEditor::FIELD] ?? null);

            return $rule === false ? ['success' => false, 'error' => AccessText::get('bulk.choose')] : AccessChange::assignMany('page', $ids, $rule, $this->currentUserId());
        }

        return ApprovalRunService::exclusive(
            array_map(static fn (int $id): array => ['type' => 'page', 'id' => $id], $ids),
            fn (): array => $this->runBulkAction($action, $ids, $payload)
        );
    }

    /** Liegt das Ziel der Sammelaktion im Bereich der Rolle (4.6.1)? @param list<int> $ids @return array<string, mixed>|null */
    private function bulkCategoryRefusal(array $ids, int $categoryId): ?array
    {
        $userId = $this->currentUserId();
        foreach (FieldGuard::restrictedActor($userId, 'page') !== null ? $ids : [] as $id) {
            $subject = RightsSubject::load('page', $id);
            $refused = $subject !== null ? FieldGuard::targetRefusal($userId, 'page', $subject->authorId, (int) $subject->categoryId, $categoryId, $subject->status) : null;
            if ($refused !== null) {
                return $refused;
            }
        }

        return null;
    }

    /**
     * @param list<int> $ids vorhandene Inhalte, die das Konto bearbeiten darf
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function runBulkAction(string $action, array $ids, array $payload): array
    {
        if (in_array($action, self::TRASH_BULK_ACTIONS, true)) {
            $userId = $this->currentUserId();

            return match ($action) {
                'restore' => $this->trashActions()->restore($ids, $userId),
                'delete_permanently' => $this->trashActions()->delete($ids, $userId, !empty($payload['confirmed'])),
                default => $this->trashActions()->trash($ids, $userId),
            };
        }

        // Seiten im Papierkorb bleiben von Status- und Kategorieaktionen unberührt.
        $ids = $this->withoutTrashedPages($ids);
        if ($ids === []) {
            return ['success' => false, 'error' => TrashSupport::t('trash.list.error.is_trashed')];
        }

        // Freigabepflicht (4.5.0): Diese Aktionen kennen keine Arbeitsfassung. Veröffentlichtes, das dieses Konto nicht freigeben darf, bleibt.
        $held = $action !== 'publish' ? PublishGate::instance()->heldIds(ContentWorkflow::TYPE_PAGE, $ids) : [];
        if ($held !== []) {
            return $this->bulkWithout($held, $action, $ids, $payload, ContentDraftService::heldNote(count($held)));
        }

        $inRelease = $action === 'publish' ? array_keys(ReleaseService::getInstance()->holdingMany(ContentWorkflow::TYPE_PAGE, $ids)) : [];
        if ($inRelease !== []) {
            return $this->bulkWithout($inRelease, $action, $ids, $payload, ReleaseService::heldNote(count($inRelease)));
        }

        $changed = $action === 'publish' ? ContentWorkflow::instance()->withChangedTemplates(ContentWorkflow::TYPE_PAGE, $ids, $this->currentUserId()) : [];
        if ($changed !== []) {
            return $this->bulkWithout($changed, $action, $ids, $payload, ContentDraftService::text(count($changed) === 1 ? 'bulk_template_one' : 'bulk_template_many', count($changed)));
        }

        // Zugriffsregeln (4.6.1): Ein Kategoriewechsel, der lockert, verlangt dasselbe wie Veröffentlichen.
        $category = match ($action) {
            'set_category' => (int) ($payload['bulk_category_id'] ?? 0),
            'clear_category' => 0,
            default => null,
        };
        $closed = $category === null || ($action === 'set_category' && $category <= 0) ? [] : AccessChange::heldByCategory($this->currentUserId(), 'page', $ids, $category);
        if ($closed !== []) {
            return $this->bulkWithout($closed, $action, $ids, $payload, AccessChange::skippedNote(count($closed)));
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        try {
            switch ($action) {
                case 'publish':
                    // Vier-Augen-Prinzip: Seiten, die dieses Konto nicht freigeben darf, werden eingereicht statt veröffentlicht.
                    $workflow = ContentWorkflow::instance();
                    $workflowUserId = $this->currentUserId();
                    [$ids, $submitIds] = $workflow->partitionByPublishRight(ContentWorkflow::TYPE_PAGE, $ids, $workflowUserId);
                    $submittedCount = $workflow->submitMany(ContentWorkflow::TYPE_PAGE, $submitIds, $workflowUserId, $notSubmitted);
                    $submitNote = ContentWorkflow::incompleteNote($notSubmitted);
                    if ($ids === [] && ApprovalStages::isActive(ContentWorkflow::TYPE_PAGE)) {
                        return $submittedCount > 0
                            ? ['success' => true, 'message' => ApprovalStages::text('bulk_submitted', $submittedCount) . $submitNote]
                            : ['success' => false, 'error' => ApprovalStages::text('bulk_none') . $submitNote];
                    }
                    if ($ids === []) {
                        return $submittedCount > 0
                            ? ['success' => true, 'message' => $submittedCount . ' Seite(n) zur Prüfung eingereicht – eine zweite Person muss freigeben.' . $submitNote]
                            : ['success' => false, 'error' => $submitNote !== '' ? 'Keine Seiten eingereicht.' . $submitNote : 'Keine Seiten veröffentlicht – Ihnen fehlt für die Auswahl das Freigaberecht.'];
                    }
                    // Pflichtfelder wie im Editor: Seiten mit leerem Pflichtfeld bleiben unverändert (4.4.4).
                    $skippedTitles = [];
                    $rows = $this->db->get_results("SELECT * FROM {$this->prefix}pages WHERE status <> 'published' AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) ?: [];
                    foreach ($rows as $row) {
                        if (CustomFieldService::getInstance()->missingRequired('page', (array) $row) !== null) {
                            $skippedTitles[(int) $row->id] = '„' . trim((string) ($row->title ?? '')) . '“';
                        }
                    }
                    $ids = array_values(array_diff($ids, array_keys($skippedTitles)));
                    $skippedNote = $skippedTitles !== [] ? ' Nicht veröffentlicht, weil ein Pflichtfeld leer ist: ' . implode(', ', array_slice($skippedTitles, 0, 5)) . (count($skippedTitles) > 5 ? ' …' : '') . '.' : '';
                    $expiredTitles = ContentExpiryService::instance()->expiredBeforePublish(ContentWorkflow::TYPE_PAGE, $ids);
                    if ($expiredTitles !== []) {
                        $ids = array_values(array_diff($ids, array_keys($expiredTitles)));
                        $skippedNote .= ' Nicht veröffentlicht, weil das Ablaufdatum schon vorbei ist: „' . implode('“, „', array_slice($expiredTitles, 0, 5)) . '“' . (count($expiredTitles) > 5 ? ' …' : '') . '.';
                    }
                    if ($ids === []) {
                        return ['success' => false, 'error' => 'Keine Seiten veröffentlicht.' . $skippedNote . $submitNote];
                    }
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $changedIds = $this->pageIdsWithOtherStatus($ids, 'published');
                    $previousStatuses = $workflow->statusMap(ContentWorkflow::TYPE_PAGE, $changedIds);
                    $this->db->execute(
                        "UPDATE {$this->prefix}pages SET updated_at = IF(status <=> 'published', updated_at, NOW()),
                            published_at = IF(status <=> 'published' OR published_at IS NULL OR published_at <= ?, published_at, ?), status = 'published'
                         WHERE id IN ({$placeholders})",
                        [date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), ...$ids]
                    );
                    $this->afterBulkStatusChange($changedIds, 'published', 'publish');
                    $workflow->recordBulkTransitions(ContentWorkflow::TYPE_PAGE, $previousStatuses, 'published', $workflowUserId);
                    $this->clearContentCacheIfEnabled('page_bulk_publish', (int) $ids[0]);
                    return ['success' => true, 'message' => count($ids) . ' Seite(n) veröffentlicht.' . $skippedNote . ($submittedCount > 0 ? ' ' . $submittedCount . ' weitere zur Prüfung eingereicht.' : '') . $submitNote];

                case 'draft':
                    $changedIds = $this->pageIdsWithOtherStatus($ids, 'draft');
                    $previousStatuses = ContentWorkflow::instance()->statusMap(ContentWorkflow::TYPE_PAGE, $changedIds);
                    $this->db->execute(
                        "UPDATE {$this->prefix}pages SET updated_at = IF(status <=> 'draft', updated_at, NOW()), status = 'draft' WHERE id IN ({$placeholders})",
                        $ids
                    );
                    $this->afterBulkStatusChange($changedIds, 'draft', 'draft');
                    ContentWorkflow::instance()->recordBulkTransitions(ContentWorkflow::TYPE_PAGE, $previousStatuses, 'draft', $this->currentUserId());
                    $this->clearContentCacheIfEnabled('page_bulk_draft', (int) $ids[0]);
                    return ['success' => true, 'message' => count($ids) . ' Seite(n) als Entwurf gespeichert.'];

                case 'set_category':
                    $categoryId = (int) ($payload['bulk_category_id'] ?? 0);
                    if ($categoryId <= 0) {
                        return ['success' => false, 'error' => 'Bitte eine Kategorie für die Bulk-Aktion auswählen.'];
                    }

                    if (!$this->categoryExists($categoryId)) {
                        return ['success' => false, 'error' => 'Die ausgewählte Kategorie existiert nicht.'];
                    }
                    $refused = $this->bulkCategoryRefusal($ids, $categoryId);
                    if ($refused !== null) {
                        return $refused;
                    }

                    $params = array_merge([$categoryId], $ids);
                    $this->db->execute(
                        "UPDATE {$this->prefix}pages SET updated_at = IF(category_id <=> ?, updated_at, NOW()), category_id = ? WHERE id IN ({$placeholders})",
                        array_merge([$params[0]], $params)
                    );

                    $this->afterBulkEdit($ids);
                    $this->clearContentCacheIfEnabled('page_bulk_set_category', (int) $ids[0]);

                    return ['success' => true, 'message' => count($ids) . ' Seite(n) einer Kategorie zugewiesen.'];

                case 'clear_category':
                    $refused = $this->bulkCategoryRefusal($ids, 0);
                    if ($refused !== null) {
                        return $refused;
                    }
                    $this->db->execute(
                        "UPDATE {$this->prefix}pages SET updated_at = IF(category_id IS NULL, updated_at, NOW()), category_id = NULL WHERE id IN ({$placeholders})",
                        $ids
                    );
                    $this->afterBulkEdit($ids);
                    $this->clearContentCacheIfEnabled('page_bulk_clear_category', (int) $ids[0]);
                    return ['success' => true, 'message' => count($ids) . ' Seite(n) aus der Kategorie entfernt.'];

                default:
                    return ['success' => false, 'error' => 'Unbekannte Aktion.'];
            }
        } catch (\Throwable $e) {
            return $this->failResult(
                'pages.bulk.failed',
                'Bulk-Aktion für Seiten fehlgeschlagen.',
                $e,
                ['bulk_action' => $action, 'page_ids' => $ids]
            );
        }
    }

    /**
     * @return array{provided:bool,template:string,meta_json:?string}|array{error:string}
     */
    private function resolvePageTemplateSelection(array $post): array
    {
        if (!array_key_exists('page_template', $post)) {
            return ['provided' => false, 'template' => PageTemplateService::DEFAULT_TEMPLATE, 'meta_json' => null];
        }

        $rawMeta = $post['page_meta'] ?? [];
        if (!is_array($rawMeta)) {
            return ['error' => 'Ungültige Zusatzfelder der Seitenvorlage. Bitte die Seite neu laden.'];
        }

        try {
            $service = PageTemplateService::forActiveTheme();
            $template = $service->normalizeTemplate($post['page_template']);

            return [
                'provided' => true,
                'template' => $template,
                'meta_json' => $service->encodeMetadata($rawMeta, $template),
            ];
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.pages')->error('Seitenvorlage konnte nicht geprüft werden.', [
                'exception' => $e->getMessage(),
            ]);

            return ['error' => 'Die Seitenvorlage konnte nicht geprüft werden.'];
        }
    }

    /** @return list<array<string,mixed>> */
    public function getPageTemplateDefinitions(): array
    {
        try {
            return PageTemplateService::forActiveTheme()->getDefinitions();
        } catch (\Throwable) {
            return [];
        }
    }

    private function sanitizePlainText(string $value, int $maxLength): string
    {
        $value = trim(\CMS\PlainText::stripTags($value));
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $value) ?? '';

        return function_exists('mb_substr')
            ? mb_substr($value, 0, $maxLength)
            : substr($value, 0, $maxLength);
    }

    /** @param array<string,mixed> $input */
    private function findUnexpectedNonScalarInput(array $input): string
    {
        foreach ($input as $key => $value) {
            if ($key === 'page_meta' && is_array($value)) {
                continue;
            }
            if (!is_array($value) && !is_object($value)) {
                continue;
            }

            $field = preg_replace('/[^a-z0-9_-]/i', '', (string) $key) ?? '';
            return $field !== '' ? $field : 'Eingabe';
        }

        return '';
    }

    private function preserveOriginalEditorContentIfUnchanged(mixed $submittedValue, mixed $originalValue): string
    {
        $submitted = (string) $submittedValue;
        $original = (string) $originalValue;

        if ($original === '') {
            return \CMS\Services\EditorJs\EditorJsBlockIdentity::repairJson($submitted);
        }

        if ($submitted === $original) {
            return $original;
        }

        $decodedSubmitted = json_decode(trim($submitted), true);
        $submittedIsEditorPayload = is_array($decodedSubmitted) && isset($decodedSubmitted['blocks']) && is_array($decodedSubmitted['blocks']);
        $submittedIsFallbackPayload = $submittedIsEditorPayload && (string) ($decodedSubmitted['version'] ?? '') === 'cms-editor-fallback';

        if ($submittedIsEditorPayload && !$submittedIsFallbackPayload) {
            // Neue Kennungen oder ein neuer Zeitstempel allein sind keine Änderung (4.5.0).
            return \CMS\Services\EditorJs\EditorJsBlockIdentity::same($submitted, $original) ? $original : \CMS\Services\EditorJs\EditorJsBlockIdentity::repairJson($submitted);
        }

        $decodedOriginal = json_decode(trim($original), true);
        if (!is_array($decodedOriginal) || !isset($decodedOriginal['blocks']) || !is_array($decodedOriginal['blocks'])) {
            return \CMS\Services\EditorJs\EditorJsBlockIdentity::repairJson($submitted);
        }

        if ($this->extractPlainTextFromContentPayload($submitted) === $this->extractPlainTextFromContentPayload($original)) {
            return $original;
        }

        return \CMS\Services\EditorJs\EditorJsBlockIdentity::repairJson($submitted);
    }

    private function extractPlainTextFromContentPayload(string $rawContent): string
    {
        $rawContent = trim($rawContent);
        if ($rawContent === '') {
            return '';
        }

        $decoded = json_decode($rawContent, true);
        if (!is_array($decoded) || !isset($decoded['blocks']) || !is_array($decoded['blocks'])) {
            return trim(strip_tags(str_replace('<br>', "\n", $rawContent)));
        }

        $parts = [];
        foreach ($decoded['blocks'] as $block) {
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            foreach (['text', 'message', 'title', 'code', 'caption', 'content', 'html'] as $key) {
                $value = isset($data[$key]) ? trim((string) $data[$key]) : '';
                if ($value !== '') {
                    $parts[] = trim(strip_tags(str_replace('<br>', "\n", $value)));
                    break;
                }
            }
        }

        return trim(implode("\n\n", array_filter($parts, static fn(string $part): bool => $part !== '')));
    }

    /**
     * @return array<string,mixed>
     */
    private function summarizeEditorContentValue(mixed $value): array
    {
        $stringValue = is_string($value)
            ? $value
            : (is_scalar($value) || $value === null ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if (!is_string($stringValue)) {
            $stringValue = '';
        }

        $normalizedPreview = preg_replace('/\s+/u', ' ', trim($stringValue)) ?? '';
        $summary = [
            'length' => strlen($stringValue),
            'sha256' => hash('sha256', $stringValue),
            'is_empty' => trim($stringValue) === '',
            'preview' => substr($normalizedPreview, 0, 180),
        ];

        try {
            $decoded = json_decode($stringValue, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && isset($decoded['blocks']) && is_array($decoded['blocks'])) {
                $summary['json_blocks'] = count($decoded['blocks']);

                if (!empty($decoded['blocks'][0]) && is_array($decoded['blocks'][0])) {
                    $summary['first_block_type'] = (string) ($decoded['blocks'][0]['type'] ?? '');
                }
            }
        } catch (\Throwable $_error) {
            $summary['json_blocks'] = null;
        }

        return $summary;
    }

    /**
     * @return array<string,mixed>
     */
    private function buildPageRevisionHistory(?object $page): array
    {
        $pageData = is_object($page) ? (array) $page : [];
        $pageId = (int) ($pageData['id'] ?? 0);

        if ($pageId <= 0) {
            return [
                'total' => 0,
                'displayed' => 0,
                'has_more' => false,
                'items' => [],
            ];
        }

        $rawRevisions = $this->pageManager->storedRevisions($pageId);
        $items = [];

        foreach (array_slice($rawRevisions, 0, 6) as $revision) {
            if (!is_array($revision)) {
                continue;
            }

            $comparison = $this->buildPageRevisionComparison($pageData, $revision);
            $items[] = [
                'id' => (int) ($revision['id'] ?? 0),
                'created_at' => (string) ($revision['created_at'] ?? ''),
                'created_at_label' => $this->formatAdminTimestamp((string) ($revision['created_at'] ?? '')),
                'author_label' => $this->resolveRevisionAuthorLabel($revision),
                'source_label' => \CMS\Services\Content\ChangeSource::note($revision['source'] ?? null, true),
                'changed_fields' => $comparison['changed_fields'],
                'field_diffs' => $comparison['field_diffs'],
            ];
        }

        return [
            'total' => count($rawRevisions),
            'displayed' => count($items),
            'has_more' => count($rawRevisions) > count($items),
            'items' => $items,
        ];
    }

    /**
     * @param array<string,mixed> $currentPage
     * @param array<string,mixed> $revision
     * @return array{changed_fields: array<int,string>, field_diffs: array<int,array<string,mixed>>}
     */
    private function buildPageRevisionComparison(array $currentPage, array $revision): array
    {
        $changedFields = [];
        $fieldDiffs = [];

        $this->appendRevisionTextDiff($changedFields, $fieldDiffs, 'Titel (DE)', $currentPage['title'] ?? '', $revision['title'] ?? '');
        $this->appendRevisionTextDiff($changedFields, $fieldDiffs, 'Slug (DE)', $currentPage['slug'] ?? '', $revision['slug'] ?? '');
        $this->appendRevisionTextDiff($changedFields, $fieldDiffs, 'Titel (EN)', $currentPage['title_en'] ?? '', $revision['title_en'] ?? '');
        $this->appendRevisionTextDiff($changedFields, $fieldDiffs, 'Slug (EN)', $currentPage['slug_en'] ?? '', $revision['slug_en'] ?? '');
        $this->appendRevisionTextDiff($changedFields, $fieldDiffs, 'Status', $currentPage['status'] ?? '', $revision['status'] ?? '');
        $this->appendRevisionTextDiff($changedFields, $fieldDiffs, 'Seitenvorlage', $currentPage['page_template'] ?? '', $revision['page_template'] ?? '');
        $this->appendRevisionTextDiff($changedFields, $fieldDiffs, 'Vorlagen-Zusatzfelder', $currentPage['page_meta_json'] ?? '', $revision['page_meta_json'] ?? '');
        $customFields = static fn (array $row): ?string => is_string($row['custom_fields_json'] ?? null) ? $row['custom_fields_json'] : null;
        foreach (CustomFieldService::getInstance()->changes('page', $customFields($currentPage), $customFields($revision)) as $change) {
            $this->appendRevisionTextDiff($changedFields, $fieldDiffs, $change['label'], $change['before'], $change['after']);
        }
        $this->appendRevisionTextDiff($changedFields, $fieldDiffs, 'Aktualisierungsdatum', $currentPage['content_updated_at'] ?? '', $revision['content_updated_at'] ?? '');
        $this->appendRevisionContentDiff($changedFields, $fieldDiffs, 'Inhalt (DE)', $currentPage['content'] ?? '', $revision['content'] ?? '');
        $this->appendRevisionContentDiff($changedFields, $fieldDiffs, 'Inhalt (EN)', $currentPage['content_en'] ?? '', $revision['content_en'] ?? '');

        return [
            'changed_fields' => array_values(array_unique($changedFields)),
            'field_diffs' => $fieldDiffs,
        ];
    }

    /**
     * @param array<int,string> $changedFields
     * @param array<int,array<string,mixed>> $fieldDiffs
     */
    private function appendRevisionTextDiff(array &$changedFields, array &$fieldDiffs, string $label, mixed $current, mixed $revision): void
    {
        $currentValue = $this->normalizeRevisionTextValue($current);
        $revisionValue = $this->normalizeRevisionTextValue($revision);

        if ($currentValue === $revisionValue) {
            return;
        }

        $changedFields[] = $label;
        $fieldDiffs[] = [
            'label' => $label,
            'type' => 'text',
            'current_label' => 'Aktuell',
            'current_value' => $this->formatRevisionDisplayText($currentValue),
            'revision_label' => 'Revision',
            'revision_value' => $this->formatRevisionDisplayText($revisionValue),
        ];
    }

    /**
     * @param array<int,string> $changedFields
     * @param array<int,array<string,mixed>> $fieldDiffs
     */
    private function appendRevisionContentDiff(array &$changedFields, array &$fieldDiffs, string $label, mixed $current, mixed $revision): void
    {
        $currentSummary = $this->summarizeEditorContentValue($current);
        $revisionSummary = $this->summarizeEditorContentValue($revision);

            if (($currentSummary['sha256'] ?? '') === ($revisionSummary['sha256'] ?? '')) {
            return;
        }

        $changedFields[] = $label;
        $fieldDiffs[] = [
            'label' => $label,
            'type' => 'content',
            'current_label' => 'Aktuell',
            'current_summary' => $this->formatContentSummaryForView($currentSummary),
            'revision_label' => 'Revision',
            'revision_summary' => $this->formatContentSummaryForView($revisionSummary),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function formatContentSummaryForView(array $summary): array
    {
        return [
            'preview' => trim((string) ($summary['preview'] ?? '')) !== '' ? (string) $summary['preview'] : '— leer —',
            'length' => (int) ($summary['length'] ?? 0),
            'json_blocks' => isset($summary['json_blocks']) && is_numeric($summary['json_blocks']) ? (int) $summary['json_blocks'] : null,
            'first_block_type' => trim((string) ($summary['first_block_type'] ?? '')),
            'is_empty' => !empty($summary['is_empty']),
        ];
    }

    private function normalizeRevisionTextValue(mixed $value): string
    {
        $stringValue = is_scalar($value) || $value === null ? (string) $value : '';
        $stringValue = preg_replace('/\s+/u', ' ', trim(\CMS\PlainText::stripTags($stringValue))) ?? '';

        return $stringValue;
    }

    private function formatRevisionDisplayText(string $value): string
    {
        if ($value === '') {
            return '— leer —';
        }

        $maxLength = 180;
        $truncated = function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
        $fullLength = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);

        return $fullLength > $maxLength ? $truncated . ' …' : $truncated;
    }

    private function formatAdminTimestamp(string $value): string
    {
        if ($value === '') {
            return 'Unbekanntes Datum';
        }

        $timestamp = strtotime($value);

        return $timestamp !== false ? date('d.m.Y H:i', $timestamp) : $value;
    }

    /**
     * @param array<string,mixed> $revision
     */
    private function resolveRevisionAuthorLabel(array $revision): string
    {
        $displayName = trim((string) ($revision['display_name'] ?? ''));
        if ($displayName !== '') {
            return $displayName;
        }

        $username = trim((string) ($revision['username'] ?? ''));
        if ($username !== '') {
            return $username;
        }

        $authorId = (int) ($revision['author_id'] ?? 0);

        return $authorId > 0 ? 'Benutzer #' . $authorId : 'Unbekannt';
    }

    private function sanitizeMediaReference(string $value): string
    {
        $value = trim(str_replace('\\', '/', $value));
        if ($value === '' || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return '';
        }

        return function_exists('mb_substr') ? mb_substr($value, 0, 500) : substr($value, 0, 500);
    }

    /**
     * @return array{value:?string,error:?string}
     */
    private function normalizeContentUpdatedAtInput(string $date, string $time): array
    {
        $date = trim($date);
        $time = trim($time);

        if ($date === '' && $time === '') {
            return ['value' => null, 'error' => null];
        }

        if ($date === '') {
            return ['value' => null, 'error' => 'Bitte ein Aktualisierungsdatum angeben.'];
        }

        if ($time === '') {
            $time = '00:00';
        }

        $contentUpdatedAt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time);
        $errors = \DateTimeImmutable::getLastErrors();
        $hasErrors = is_array($errors) && ((int) ($errors['warning_count'] ?? 0) > 0 || (int) ($errors['error_count'] ?? 0) > 0);

        if (!$contentUpdatedAt instanceof \DateTimeImmutable || $hasErrors) {
            return ['value' => null, 'error' => 'Bitte ein gültiges Aktualisierungsdatum mit Uhrzeit angeben.'];
        }

        return ['value' => $contentUpdatedAt->format('Y-m-d H:i:s'), 'error' => null];
    }

    private function prepareEditorContentForLanguageCopy(string $content): string
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            return '';
        }

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $content;
        }

        if (!is_array($decoded) || !isset($decoded['blocks']) || !is_array($decoded['blocks'])) {
            return $content;
        }

        $decoded['blocks'] = $this->removeEditorBlockIds($decoded['blocks']);

        try {
            return (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $content;
        }
    }

    /**
     * @param array<int|string,mixed> $blocks
     * @return array<int|string,mixed>
     */
    private function removeEditorBlockIds(array $blocks): array
    {
        return \CMS\Services\EditorJs\EditorJsBlockIdentity::strip($blocks);
    }

    private function sanitizeSearchTerm(string $value): string
    {
        return $this->sanitizePlainText($value, 120);
    }

    private function normalizeListStatus(string $status): string
    {
        $status = strtolower(trim($status));

        return in_array($status, self::ALLOWED_LIST_STATUSES, true) ? $status : '';
    }

    private function normalizeExistingCategoryId(int $categoryId): int
    {
        return $this->categoryExists($categoryId) ? $categoryId : 0;
    }

    private function normalizeBulkAction(string $action): string
    {
        $action = trim($action);

        return in_array($action, self::ALLOWED_BULK_ACTIONS, true) ? $action : '';
    }

    private function failResult(string $action, string $message, ?\Throwable $exception = null, array $context = []): array
    {
        $this->logFailure($action, $message, $exception, $context);

        return ['success' => false, 'error' => $message . ' Bitte Logs prüfen.'];
    }

    private function clearContentCacheIfEnabled(string $reason, int $contentId): void
    {
        try {
            $enabled = (string)($this->db->get_var("SELECT option_value FROM {$this->prefix}settings WHERE option_name = 'perf_auto_clear_content_cache' LIMIT 1") ?? '1') !== '0';
            if (!$enabled) {
                return;
            }

            CacheManager::instance()->clear();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.pages')->warning('Content-Cache konnte nach Seitenänderung nicht automatisch geleert werden.', [
                'reason' => $reason,
                'page_id' => $contentId,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    private function logFailure(string $action, string $message, ?\Throwable $exception = null, array $context = []): void
    {
        if ($exception !== null) {
            $context['exception'] = $exception->getMessage();
        }

        Logger::instance()->withChannel('admin.pages')->error($message, $context);
        AuditLogger::instance()->log(
            AuditLogger::CAT_CONTENT,
            $action,
            $message,
            'pages',
            null,
            $context,
            'error'
        );
    }

    private function normalizeSlug(string $slug): string
    {
        // pages.slug und pages.slug_en sind VARCHAR(200)
        return Slug::fromText($slug, 200);
    }

    /**
     * Audit 4.3.6 (CORE-08): Ein DE-Slug darf auch nicht der EN-Slug eines anderen Datensatzes sein (wie isLocalizedSlugTaken()
     * umgekehrt), sonst trifft /en/<slug> zwei Inhalte.
     */
    private function isSlugTaken(string $slug, int $ignoreId = 0): bool
    {
        $params = [$slug, $slug];
        $sql = "SELECT COUNT(*) FROM {$this->prefix}pages WHERE (slug = ? OR slug_en = ?)";

        if ($ignoreId > 0) {
            $sql .= " AND id != ?";
            $params[] = $ignoreId;
        }

        return (int)$this->db->get_var($sql, $params) > 0
            || \CMS\Services\Content\Translation\TranslationRepository::getInstance()->slugTaken('page', $slug, $ignoreId);
    }

    private function isLocalizedSlugTaken(string $slug, int $ignoreId = 0): bool
    {
        $params = [$slug, $slug];
        $sql = "SELECT COUNT(*) FROM {$this->prefix}pages WHERE (slug_en = ? OR slug = ?)";

        if ($ignoreId > 0) {
            $sql .= " AND id != ?";
            $params[] = $ignoreId;
        }

        return (int)$this->db->get_var($sql, $params) > 0
            || \CMS\Services\Content\Translation\TranslationRepository::getInstance()->slugTaken('page', $slug, $ignoreId);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function buildOrderedCategoryOptions(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $row['id'] = $id;
            $row['parent_id'] = (int) ($row['parent_id'] ?? 0);
            $byId[$id] = $row;
        }

        $byParent = [];
        foreach ($byId as $id => $row) {
            $parentId = (int) ($row['parent_id'] ?? 0);
            if ($parentId > 0 && !isset($byId[$parentId])) {
                $parentId = 0;
            }
            $byParent[$parentId][] = $id;
        }

        $flat = [];
        $walker = function (int $parentId, int $depth) use (&$walker, &$flat, $byParent, $byId): void {
            foreach ($byParent[$parentId] ?? [] as $categoryId) {
                if (!isset($byId[$categoryId])) {
                    continue;
                }

                $row = $byId[$categoryId];
                $row['depth'] = $depth;
                $row['option_label'] = str_repeat('— ', $depth) . (string) ($row['name'] ?? '');
                $flat[] = $row;
                $walker($categoryId, $depth + 1);
            }
        };

        $walker(0, 0);

        return $flat;
    }

    /** FUN-410-47: Schalter „Weiterleitung bei Slug-Änderung automatisch“ (SEO → Technisches SEO); Standard an. */
    private static function autoSlugRedirectEnabled(): bool
    {
        return !function_exists('get_option') || (string) get_option('seo_technical_auto_redirect_slug', '1') !== '0';
    }

    private function createSlugRedirectIfNeeded(string $oldSlug, string $newSlug, string $oldLocalizedSlug = '', string $newLocalizedSlug = ''): void
    {
        if (!self::autoSlugRedirectEnabled()) {
            return;
        }
        $oldSlug = trim($oldSlug);
        $newSlug = trim($newSlug);
        $oldLocalizedSlug = trim($oldLocalizedSlug);
        $newLocalizedSlug = trim($newLocalizedSlug);
        $localizationService = ContentLocalizationService::getInstance();

        if ($oldSlug === '' || $newSlug === '' || $oldSlug === $newSlug) {
            // lokalisierte Redirects ggf. trotzdem weiter prüfen
        } else {
            RedirectService::getInstance()->createAutomaticRedirect(
                '/' . $oldSlug,
                '/' . $newSlug,
                'Automatisch bei Seiten-Slug-Änderung angelegt'
            );
        }

        foreach (ContentLocalizationService::getInstance()->getContentLocales() as $locale) {
            $sourceSlug = $locale === 'en' && $oldLocalizedSlug !== '' ? $oldLocalizedSlug : $oldSlug;
            $targetSlug = $locale === 'en' && $newLocalizedSlug !== '' ? $newLocalizedSlug : $newSlug;

            if ($sourceSlug === '' || $targetSlug === '' || $sourceSlug === $targetSlug) {
                continue;
            }

            $localizedSourcePath = $localizationService->buildLocalizedPath('/' . ltrim($sourceSlug, '/'), $locale);
            $localizedTargetPath = $localizationService->buildLocalizedPath('/' . ltrim($targetSlug, '/'), $locale);

            RedirectService::getInstance()->createAutomaticRedirect(
                $localizedSourcePath,
                $localizedTargetPath,
                'Automatisch bei lokalisiertem Seiten-Slug angelegt'
            );

            $legacyLocalizedSourcePath = $this->buildLegacyLocalizedPagePath($sourceSlug, $locale);
            if ($legacyLocalizedSourcePath !== $localizedSourcePath) {
                RedirectService::getInstance()->createAutomaticRedirect(
                    $legacyLocalizedSourcePath,
                    $localizedTargetPath,
                    'Legacy-Weiterleitung bei lokalisiertem Seiten-Slug angelegt'
                );
            }
        }
    }

    private function buildLegacyLocalizedPagePath(string $slug, string $locale): string
    {
        $slug = trim($slug, '/');
        $locale = trim($locale, '/');

        return '/' . $slug . '/' . $locale;
    }
}
