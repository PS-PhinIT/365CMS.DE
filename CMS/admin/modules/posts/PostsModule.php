<?php
declare(strict_types=1);

/**
 * Posts Module – CRUD-Logik für Beiträge
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/PostsCategoryViewModelBuilder.php';

use CMS\AuditLogger;
use CMS\Auth;
use CMS\CacheManager;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessEditor;
use CMS\Services\Access\AccessImpact;
use CMS\Services\Access\AccessRefused;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\AccessSummary;
use CMS\Services\Access\AccessText;
use CMS\Services\Access\BlockRules;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\ContentRuleRepository;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Media\TemporaryUploads;
use CMS\Slug;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentSave;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\AdminLists\ListStateResolver;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\PostDraftProvider;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\PostTags;
use CMS\Services\Content\SponsoredContentService;
use CMS\Services\ContentLocalizationService;
use CMS\Services\EditorialCalendarService;
use CMS\Services\ContentMediaPlacementService;
use CMS\Services\Content\Access\BulkRights;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\FeatureHooks\SponsoredContentHooks;
use CMS\Services\PermalinkService;
use CMS\Services\PostPublishChecklistService;
use CMS\Services\PostRevisionService;
use CMS\Services\RedirectService;
use CMS\Services\ReusableBlocks\ReusableBlockService;
use CMS\Services\SEO\SeoMetaRepository;
use CMS\Services\SEOService;
use CMS\Services\Trash\PostTrashProvider;
use CMS\Services\Trash\TrashConfirmationStore;
use CMS\Services\Trash\TrashListActions;
use CMS\Services\Trash\TrashService;
use CMS\Services\Trash\TrashSupport;

if (!class_exists('PostsModule', false)) {
class PostsModule
{
    /** Schritte, die veröffentlichen können (4.5.1: Notfallfreigabe und „Jetzt veröffentlichen“) */
    private const APPROVING_ACTIONS = ['approve', 'emergency', 'publish'];

    /**
     * Felder des Editors, die zum Inhalt gehören (4.5.0). Ein neues Formularfeld muss hier oder in den Steuerfeldern
     * (`ContentFormFields::CONTROL`) stehen, sonst fehlte es in Arbeitsfassungen.
     */
    public const FIELDS = [
        'de' => ['title', 'slug', 'excerpt', 'content'],
        'en' => ['title_en', 'slug_en', 'excerpt_en', 'content_en'],
        'shared' => [
            'category_id', 'additional_category_ids', 'tags', 'post_template', 'post_meta', 'featured_image', 'featured_image_temp_path', 'author_display_name', 'author_display_url',
            SponsoredContentService::FIELD_PRESENT, SponsoredContentService::FIELD_ENABLED, SponsoredContentService::FIELD_LABEL, SponsoredContentService::FIELD_SPONSOR_NAME,
            SponsoredContentService::FIELD_SPONSOR_URL, SponsoredContentService::FIELD_DISCLOSURE,
            ...ContentFormFields::DATES, ...ContentFormFields::SEO_FORM, ...ContentFormFields::CUSTOM,
        ],
    ];
    /** Einheiten einer Arbeitsfassung, die eine frühere Version mitbringt (`loadRevisionIntoDraft()`); Texte gelten für beide Sprachen */
    private const REVISION_UNITS = ['title', 'content', 'excerpt', 'featured_image', 'meta_title', 'meta_description', 'author_display_name', 'author_display_url', 'tags', 'custom_fields', 'categories'];
    /** Angaben außerhalb der Felder, die sich beim Veröffentlichen einer Arbeitsfassung mit ändern lassen */
    private const CONTROLS = ['status', 'publish_intent', 'publish_date', 'publish_time', 'treat_update_as_new', 'planned_date', 'planned_time', 'review_done', 'workflow_comment'];

    private Database $db;
    private string $prefix;
    private PostsCategoryViewModelBuilder $categoryViewModelBuilder;
    private ?PostTrashProvider $trashProvider = null;

    private function canManageAllPosts(): bool
    {
        return Auth::instance()->hasCapability('edit_all_posts');
    }

    private function currentUserId(): int
    {
        $user = Auth::instance()->currentUser();

        return is_object($user) ? (int) ($user->id ?? 0) : 0;
    }

    /** Eigene Beiträge ohne „alle bearbeiten“; mit Bereichsregeln (4.6.1) nur, woran die Rolle `$action` ausführen darf. */
    private function addOwnershipFilter(array &$where, array &$params, string $alias = 'p', string $action = ContentRights::VIEW): void
    {
        $actor = RightsActor::current();
        if (ContentRights::restricts($actor, 'post')) {
            $scope = RightsScope::forType($actor, $action, 'post', $alias);
            $where[] = $scope->sql;
            array_push($params, ...$scope->params);

            return;
        }
        if ($this->canManageAllPosts()) {
            return;
        }

        $userId = $this->currentUserId();
        $where[] = "{$alias}.author_id = ?";
        $params[] = $userId;
    }

    /**
     * 4.6.1: Hat die Rolle Bereichsregeln, muss der Beitrag auch für `$action` in ihrem Bereich liegen. Das Recht prüft die Methode wie bisher,
     * ohne `edit_own_posts` zu verlangen: Plugins mit eigenem Mitgliederformular speichern über saveMemberDraft().
     */
    private function canAccessPost(int $id, string $action = ContentRights::EDIT): bool
    {
        $actor = RightsActor::current();
        $restricted = ContentRights::restricts($actor, 'post');
        if (!$this->canManageAllPosts()) {
            $authorId = $this->db->get_var(
                "SELECT author_id FROM {$this->prefix}posts WHERE id = ? LIMIT 1",
                [$id]
            );
            if ($authorId === null || (int) $authorId !== $this->currentUserId()) {
                return false;
            }
        }
        if (!$restricted) {
            return true;
        }
        $subject = RightsSubject::load('post', $id);

        return $subject !== null && ContentRights::withinRules($actor, $action, $subject)->allowed;
    }

    /**
     * @var array<int,array{root: array{slug:string,name:string,sort_order:int}, children: array<string,string>}>
     */
    private const DEFAULT_CATEGORY_TREES = [
        [
            'root' => [
                'slug' => 'microsoft-365',
                'name' => 'Microsoft 365',
                'sort_order' => 10,
            ],
            'children' => [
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
            ],
        ],
        [
            'root' => [
                'slug' => 'technik-it',
                'name' => 'Technik & IT',
                'sort_order' => 200,
            ],
            'children' => [
                'it-infrastruktur' => 'IT-Infrastruktur',
                'cyber-security' => 'Cyber Security',
                'netzwerk-systeme' => 'Netzwerk & Systeme',
                'cloud-devops' => 'Cloud & DevOps',
                'softwareentwicklung' => 'Softwareentwicklung',
                'ki-automatisierung' => 'KI & Automatisierung',
                'hardware-devices' => 'Hardware & Devices',
                'open-source-tools' => 'Open Source & Tools',
            ],
        ],
    ];

    /** @var string[] */
    private const ALLOWED_LIST_STATUSES = ['published', 'scheduled', 'pending', 'draft', 'private', 'trash'];

    /** @var string[] Papierkorb-Aktionen; „delete“ verschiebt (wie „trash“) in den Papierkorb. */
    private const TRASH_BULK_ACTIONS = ['delete', 'trash', 'restore', 'delete_permanently'];

    /** @var string[] */
    private const ALLOWED_BULK_ACTIONS = [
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
        'set_access',
    ];

    public function __construct()
    {
        $this->db     = Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->categoryViewModelBuilder = new PostsCategoryViewModelBuilder();
        // Release-Prüfung 4.1.0 (PERF, db:1): Schemaprüfungen (rund 30 SHOW COLUMNS, 2 CREATE TABLE) nur einmal
        // je Dateistand statt bei jeder Anfrage; der Merker entsteht nur, wenn alle Schritte fehlerfrei waren.
        $this->db->runSchemaOnce('posts_module_schema', __FILE__, function (): bool {
            $ok = $this->ensureColumns();
            $ok = $this->ensureCategoryColumns() && $ok;
            $ok = $this->ensureTagColumns() && $ok;
            $ok = $this->ensurePostCategoryRelationTable() && $ok;

            return $this->ensurePostRevisionTable() && $ok;
        });
        $this->ensureDefaultCategories();
    }

    /**
     * Ergänzt fehlende Beitrags-Spalten in Altinstallationen.
     */
    private function ensureColumns(): bool
    {
        $columns = [
            'slug_en' => "ALTER TABLE {$this->prefix}posts ADD COLUMN slug_en VARCHAR(255) DEFAULT NULL AFTER slug",
            'featured_image' => "ALTER TABLE {$this->prefix}posts ADD COLUMN featured_image VARCHAR(500) DEFAULT NULL AFTER excerpt",
            'title_en' => "ALTER TABLE {$this->prefix}posts ADD COLUMN title_en VARCHAR(255) DEFAULT NULL AFTER title",
            'content_en' => "ALTER TABLE {$this->prefix}posts ADD COLUMN content_en LONGTEXT DEFAULT NULL AFTER content",
            'excerpt_en' => "ALTER TABLE {$this->prefix}posts ADD COLUMN excerpt_en TEXT DEFAULT NULL AFTER excerpt",
            'meta_title' => "ALTER TABLE {$this->prefix}posts ADD COLUMN meta_title VARCHAR(255) DEFAULT NULL AFTER allow_comments",
            'meta_description' => "ALTER TABLE {$this->prefix}posts ADD COLUMN meta_description TEXT DEFAULT NULL AFTER meta_title",
            'author_display_name' => "ALTER TABLE {$this->prefix}posts ADD COLUMN author_display_name VARCHAR(150) DEFAULT NULL AFTER author_id",
            'author_display_url' => "ALTER TABLE {$this->prefix}posts ADD COLUMN author_display_url VARCHAR(500) DEFAULT NULL AFTER author_display_name",
            'post_template' => "ALTER TABLE {$this->prefix}posts ADD COLUMN post_template VARCHAR(80) DEFAULT NULL AFTER author_display_name",
            'post_meta_json' => "ALTER TABLE {$this->prefix}posts ADD COLUMN post_meta_json TEXT DEFAULT NULL AFTER post_template",
            'content_updated_at' => "ALTER TABLE {$this->prefix}posts ADD COLUMN content_updated_at DATETIME DEFAULT NULL AFTER published_at",
        ];

        $ok = true;
        foreach ($columns as $column => $sql) {
            try {
                $stmt = $this->db->query("SHOW COLUMNS FROM {$this->prefix}posts LIKE '{$column}'");
                if ($stmt instanceof \PDOStatement && !$stmt->fetch()) {
                    $this->db->query($sql);
                }
            } catch (\Throwable $e) {
                $ok = false;
                Logger::instance()->withChannel('admin.posts')->warning('Beitrags-Spalte konnte nicht automatisch ergänzt werden.', [
                    'column' => $column,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $ok;
    }

    private function ensureCategoryColumns(): bool
    {
        $columns = [
            'slug_en' => "ALTER TABLE {$this->prefix}post_categories ADD COLUMN slug_en VARCHAR(100) DEFAULT NULL AFTER slug",
            'parent_id' => "ALTER TABLE {$this->prefix}post_categories ADD COLUMN parent_id INT UNSIGNED DEFAULT NULL AFTER description",
            'sort_order' => "ALTER TABLE {$this->prefix}post_categories ADD COLUMN sort_order INT DEFAULT 0 AFTER parent_id",
            'replacement_category_id' => "ALTER TABLE {$this->prefix}post_categories ADD COLUMN replacement_category_id INT UNSIGNED DEFAULT NULL AFTER sort_order",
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
                Logger::instance()->withChannel('admin.posts')->warning('Beitrags-Kategoriespalte konnte nicht automatisch ergänzt werden.', [
                    'column' => $column,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $ok;
    }

    /**
     * Ergänzt fehlende Tag-Spalten in Altinstallationen.
     */
    private function ensureTagColumns(): bool
    {
        $columns = [
            'slug_en' => "ALTER TABLE {$this->prefix}post_tags ADD COLUMN slug_en VARCHAR(100) DEFAULT NULL AFTER slug",
        ];

        $ok = true;
        foreach ($columns as $column => $sql) {
            try {
                $stmt = $this->db->query("SHOW COLUMNS FROM {$this->prefix}post_tags LIKE '{$column}'");
                if ($stmt instanceof \PDOStatement && !$stmt->fetch()) {
                    $this->db->query($sql);
                }
            } catch (\Throwable $e) {
                $ok = false;
                Logger::instance()->withChannel('admin.posts')->warning('Beitrags-Tagspalte konnte nicht automatisch ergänzt werden.', [
                    'column' => $column,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $ok;
    }

    private function ensurePostCategoryRelationTable(): bool
    {
        try {
            $this->db->query(
                "CREATE TABLE IF NOT EXISTS {$this->prefix}post_category_rel (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    post_id BIGINT UNSIGNED NOT NULL,
                    category_id INT UNSIGNED NOT NULL,
                    UNIQUE KEY unique_post_category (post_id, category_id),
                    INDEX idx_post_id (post_id),
                    INDEX idx_category_id (category_id),
                    FOREIGN KEY (post_id) REFERENCES {$this->prefix}posts(id) ON DELETE CASCADE,
                    FOREIGN KEY (category_id) REFERENCES {$this->prefix}post_categories(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.posts')->warning('Beitrags-Kategorie-Relationstabelle konnte nicht automatisch angelegt werden.', [
                'exception' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    private function ensurePostRevisionTable(): bool
    {
        try {
            $this->db->query(
                "CREATE TABLE IF NOT EXISTS {$this->prefix}post_revisions (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    post_id BIGINT UNSIGNED NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    title_en VARCHAR(255) DEFAULT NULL,
                    slug VARCHAR(255) DEFAULT NULL,
                    slug_en VARCHAR(255) DEFAULT NULL,
                    content LONGTEXT,
                    content_en LONGTEXT,
                    excerpt TEXT,
                    excerpt_en TEXT,
                    status VARCHAR(20) DEFAULT NULL,
                    category_id INT UNSIGNED DEFAULT NULL,
                    category_name VARCHAR(150) DEFAULT NULL,
                    tags VARCHAR(500) DEFAULT NULL,
                    author_id INT UNSIGNED DEFAULT NULL,
                    author_display_name VARCHAR(150) DEFAULT NULL,
                    author_display_url VARCHAR(500) DEFAULT NULL,
                    published_at TIMESTAMP NULL,
                        content_updated_at DATETIME DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_post_id (post_id),
                    INDEX idx_author_id (author_id),
                    INDEX idx_created_at (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $columns = [
                'title_en' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN title_en VARCHAR(255) DEFAULT NULL AFTER title",
                'slug' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN slug VARCHAR(255) DEFAULT NULL AFTER title_en",
                'slug_en' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN slug_en VARCHAR(255) DEFAULT NULL AFTER slug",
                'content_en' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN content_en LONGTEXT AFTER content",
                'excerpt_en' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN excerpt_en TEXT DEFAULT NULL AFTER excerpt",
                'status' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN status VARCHAR(20) DEFAULT NULL AFTER excerpt_en",
                'category_id' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN category_id INT UNSIGNED DEFAULT NULL AFTER status",
                'category_name' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN category_name VARCHAR(150) DEFAULT NULL AFTER category_id",
                'tags' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN tags VARCHAR(500) DEFAULT NULL AFTER category_name",
                'author_display_name' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN author_display_name VARCHAR(150) DEFAULT NULL AFTER author_id",
                'author_display_url' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN author_display_url VARCHAR(500) DEFAULT NULL AFTER author_display_name",
                'published_at' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN published_at TIMESTAMP NULL AFTER author_display_url",
                    'content_updated_at' => "ALTER TABLE {$this->prefix}post_revisions ADD COLUMN content_updated_at DATETIME DEFAULT NULL AFTER published_at",
            ];

            foreach ($columns as $column => $sql) {
                $stmt = $this->db->query("SHOW COLUMNS FROM {$this->prefix}post_revisions LIKE '{$column}'");
                if ($stmt instanceof \PDOStatement && !$stmt->fetch()) {
                    $this->db->query($sql);
                }
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.posts')->warning('Beitrags-Revisionsschema konnte nicht automatisch sichergestellt werden.', [
                'exception' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    private function ensureDefaultCategories(): void
    {
        try {
            // Release-Prüfung 4.1.0 (PERF, db:1): alle Standard-Slugs mit einer Abfrage laden statt je Kategorie
            // eine (rund 30 SELECTs je Anfrage). Die Prüfung selbst bleibt je Anfrage, damit gelöschte
            // Standardkategorien wie bisher wieder angelegt werden.
            $slugs = [];
            foreach (self::DEFAULT_CATEGORY_TREES as $tree) {
                $slugs[] = (string) ($tree['root']['slug'] ?? '');
                foreach (array_keys((array) ($tree['children'] ?? [])) as $childSlug) {
                    $slugs[] = (string) $childSlug;
                }
            }
            $rowsBySlug = $this->getDefaultCategoryRows($slugs);

            foreach (self::DEFAULT_CATEGORY_TREES as $tree) {
                $root = (array) ($tree['root'] ?? []);
                $rootSlug = (string) ($root['slug'] ?? '');
                $rootName = (string) ($root['name'] ?? '');
                $rootSortOrder = (int) ($root['sort_order'] ?? 0);

                if ($rootSlug === '' || $rootName === '') {
                    continue;
                }

                $rootRow = $rowsBySlug[self::defaultCategorySlugKey($rootSlug)] ?? null;
                $rootId = (int) ($rootRow['id'] ?? 0);

                if ($rootId <= 0) {
                    $this->db->execute(
                        "INSERT INTO {$this->prefix}post_categories (name, slug, parent_id, sort_order) VALUES (?, ?, NULL, ?)",
                        [$rootName, $rootSlug, $rootSortOrder]
                    );
                    $rootId = (int) $this->db->lastInsertId();
                } elseif (!$this->defaultCategoryMatches($rootRow, $rootName, null, $rootSortOrder)) {
                    // Nur bei Abweichung schreiben: sonst löst jeder Aufruf der Beitragsliste Schreibzugriffe aus.
                    $this->db->execute(
                        "UPDATE {$this->prefix}post_categories SET name = ?, parent_id = NULL, sort_order = ? WHERE id = ?",
                        [$rootName, $rootSortOrder, $rootId]
                    );
                }
                $rowsBySlug[self::defaultCategorySlugKey($rootSlug)] = ['id' => $rootId, 'name' => $rootName, 'parent_id' => null, 'sort_order' => $rootSortOrder];

                $sortOrder = $rootSortOrder + 10;
                foreach ((array) ($tree['children'] ?? []) as $slug => $name) {
                    $categoryRow = $rowsBySlug[self::defaultCategorySlugKey((string) $slug)] ?? null;
                    $categoryId = (int) ($categoryRow['id'] ?? 0);

                    if ($categoryId <= 0) {
                        $this->db->execute(
                            "INSERT INTO {$this->prefix}post_categories (name, slug, parent_id, sort_order) VALUES (?, ?, ?, ?)",
                            [(string) $name, (string) $slug, $rootId, $sortOrder]
                        );
                        $categoryId = (int) $this->db->lastInsertId();
                    } elseif (!$this->defaultCategoryMatches($categoryRow, (string) $name, $rootId, $sortOrder)) {
                        $this->db->execute(
                            "UPDATE {$this->prefix}post_categories SET name = ?, parent_id = ?, sort_order = ? WHERE id = ?",
                            [(string) $name, $rootId, $sortOrder, $categoryId]
                        );
                    }
                    $rowsBySlug[self::defaultCategorySlugKey((string) $slug)] = ['id' => $categoryId, 'name' => (string) $name, 'parent_id' => $rootId, 'sort_order' => $sortOrder];

                    $sortOrder += 10;
                }
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.posts')->warning('Standard-Beitragskategorien konnten nicht vollständig sichergestellt werden.', [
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

    private function postExists(int $postId): bool
    {
        if ($postId <= 0) {
            return false;
        }

        return (int) ($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}posts WHERE id = ?",
            [$postId]
        ) ?: 0) > 0;
    }

    /**
     * @param array<int,int> $ids
     * @return array<int,int>
     */
    private function getExistingPostIds(array $ids, ?int $authorId = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $where = "id IN ({$placeholders})";
        $params = $ids;
        if ($authorId !== null) {
            $where .= ' AND author_id = ?';
            $params[] = $authorId;
        }

        $rows = $this->db->get_results(
            "SELECT id FROM {$this->prefix}posts WHERE {$where}",
            $params
        ) ?: [];

        $existingIds = [];
        foreach ($rows as $row) {
            $postId = (int) ($row->id ?? 0);
            if ($postId > 0) {
                $existingIds[$postId] = $postId;
            }
        }

        return array_values($existingIds);
    }

    /**
     * Daten für die Listenansicht
     */
    public function getListData(): array
    {
        $listState = ListStateResolver::fromRequest('posts');
        $currentDateTime = date('Y-m-d H:i:s');
        $visibilityWhere = [];
        $visibilityParams = [];
        $this->addOwnershipFilter($visibilityWhere, $visibilityParams);
        // „Zur Prüfung“ zählt auch veröffentlichte Beiträge, deren Änderung auf eine Freigabe wartet (4.5.0).
        $inReview = ContentDraftService::getInstance()->pendingCondition('post', 'p.id');
        $isPending = "p.status = 'pending' OR (p.status <> 'trash' AND {$inReview})";
        // Audit 4.3.6 (PERF-03): die sieben Zähler der Kopfzeile in einer Abfrage (vorher je Status ein COUNT).
        $countRow = $this->db->get_row(
            "SELECT
                COALESCE(SUM(CASE WHEN p.status <> 'trash' THEN 1 ELSE 0 END), 0) AS total,
                COALESCE(SUM(CASE WHEN p.status = 'trash' THEN 1 ELSE 0 END), 0) AS trash,
                COALESCE(SUM(CASE WHEN " . cms_post_publication_where('p') . " THEN 1 ELSE 0 END), 0) AS published,
                COALESCE(SUM(CASE WHEN p.status = 'published' AND p.published_at IS NOT NULL AND p.published_at > ? THEN 1 ELSE 0 END), 0) AS scheduled,
                COALESCE(SUM(CASE WHEN p.status = 'draft' THEN 1 ELSE 0 END), 0) AS drafts,
                COALESCE(SUM(CASE WHEN {$isPending} THEN 1 ELSE 0 END), 0) AS pending,
                COALESCE(SUM(CASE WHEN p.status = 'private' THEN 1 ELSE 0 END), 0) AS private
             FROM {$this->prefix}posts p" . ($visibilityWhere !== [] ? ' WHERE ' . implode(' AND ', $visibilityWhere) : ''),
            array_merge([$currentDateTime], $visibilityParams)
        );
        $counts = [];
        foreach (['total', 'published', 'scheduled', 'pending', 'drafts', 'private', 'trash'] as $countKey) {
            $counts[$countKey] = (int) ($countRow->{$countKey} ?? 0);
        }

        $statusFilter   = $this->normalizeListStatus($listState->filter('status'));
        $categoryFilter = $this->normalizeExistingCategoryId((int) $listState->filter('category'));
        $search         = $this->sanitizeSearchTerm($listState->filter('q'));
        // Filter „Nur Anzeigen“ (4.3.5, S-02): Vorauswahl per LIKE auf die kanonische Schreibweise von `_cms.sponsored`
        // (kein JSON-SQL, MySQL/MariaDB-neutral), danach Prüfung in PHP.
        $sponsoredFilter = $listState->filter('sponsored') === '1';

        $where  = [];
        $params = [];
        $this->addOwnershipFilter($where, $params);
        $isTrashView = $statusFilter === 'trash';
        $where[] = $isTrashView ? "p.status = 'trash'" : "p.status <> 'trash'";
        $slugParking = $this->trashProvider()->supportsSlugParking();

        if ($statusFilter !== '' && !$isTrashView) {
            if ($statusFilter === 'published') {
                $where[] = cms_post_publication_where('p');
            } elseif ($statusFilter === 'scheduled') {
                $where[] = "p.status = 'published' AND p.published_at IS NOT NULL AND p.published_at > ?";
                $params[] = $currentDateTime;
            } elseif ($statusFilter === 'pending') {
                $where[] = '(' . $isPending . ')';
            } elseif ($statusFilter === 'draft') {
                $where[]  = 'p.status = ?';
                $params[] = $statusFilter;
            } elseif ($statusFilter === 'private') {
                $where[]  = 'p.status = ?';
                $params[] = $statusFilter;
            }
        }
        // Audit 4.3.6 (PERF-09): Kategoriefilter wie Admin-API und Kategoriearchiv: erst die Beiträge der Kategorie über
        // idx_category und idx_category_id (UNION), dann die Zeilen. Vorher „category_id = ? OR EXISTS (…)“ je Beitrag, was bei
        // kleinen oder leeren Kategorien den ganzen Index durchlief. Die Platzhalter stehen vor denen der WHERE-Bedingungen.
        $postsFrom = "{$this->prefix}posts p";
        $fromParams = [];
        if ($categoryFilter > 0) {
            $postsFrom = "(SELECT id FROM {$this->prefix}posts WHERE category_id = ?
                 UNION SELECT post_id FROM {$this->prefix}post_category_rel WHERE category_id = ?) cat
                 JOIN {$this->prefix}posts p ON p.id = cat.id";
            $fromParams = [$categoryFilter, $categoryFilter];
        }
        if ($sponsoredFilter) {
            $where[] = 'p.post_meta_json LIKE ?';
            $params[] = '%' . \cms_escape_like('"sponsored":{"v":1,"enabled":true') . '%';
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
        $accessWhere = AccessSummary::filterSql('p', 'post', $accessFilter);
        if ($accessWhere !== null) {
            $where[] = $accessWhere;
        }

        $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        // Im Papierkorb ist der Slug geparkt (`__trashed-<id>`); angezeigt wird der ursprüngliche.
        $slugSelect = $isTrashView && $slugParking
            ? "COALESCE(NULLIF(p.trash_slug, ''), p.slug) AS slug, COALESCE(NULLIF(p.trash_slug_en, ''), p.slug_en) AS slug_en"
            : 'p.slug, p.slug_en';

        // Audit 4.3.6 (PERF-03): seitenweise statt fest der neuesten 200 Einträge. Ohne Kategorie, Suche und Anzeigenfilter
        // steht die Gesamtzahl schon in den Zählern; sonst eine Zählung mit denselben Bedingungen.
        $perPage = $listState->perPage;
        $requestedPage = \CMS\Http\ListPagination::page($_GET['page'] ?? 1);
        $countKeyByStatus = ['' => 'total', 'published' => 'published', 'scheduled' => 'scheduled', 'draft' => 'drafts', 'pending' => 'pending', 'private' => 'private', 'trash' => 'trash'];
        if ($categoryFilter === 0 && $search === '' && !$sponsoredFilter && $accessWhere === null && isset($countKeyByStatus[$statusFilter])) {
            $filteredTotal = $counts[$countKeyByStatus[$statusFilter]];
        } else {
            $filteredTotal = (int) $this->db->get_var("SELECT COUNT(*) FROM {$postsFrom} {$whereClause}", array_merge($fromParams, $params));
        }
        $paging = \CMS\Http\ListPagination::resolve($filteredTotal, $requestedPage, $perPage);

        $posts = $this->db->get_results(
                "SELECT p.id, p.title, p.title_en, {$slugSelect}, p.status, p.author_id, p.category_id, p.published_at, p.created_at, p.updated_at,
                    p.previous_status, p.trashed_at, ({$inReview}) AS in_review, p.post_meta_json" . AccessSummary::listColumn('p', 'post') . ",
                    u.display_name AS author,
                    c.name AS category_name,
                    tu.display_name AS trashed_by_name
             FROM {$postsFrom}
             LEFT JOIN {$this->prefix}users u ON p.author_id = u.id
             LEFT JOIN {$this->prefix}post_categories c ON p.category_id = c.id
             LEFT JOIN {$this->prefix}users tu ON p.trashed_by = tu.id
             {$whereClause}
             ORDER BY " . $listState->orderSql() . "
             LIMIT " . $paging['per_page'] . ' OFFSET ' . $paging['offset'],
            array_merge($fromParams, $params)
        ) ?: [];

        $categories = $this->db->get_results(
            "SELECT id, name, slug, parent_id, sort_order FROM {$this->prefix}post_categories ORDER BY sort_order ASC, name ASC"
        ) ?: [];

        $categories = $this->categoryViewModelBuilder->buildOrderedCategoryOptions(array_map(fn($c) => (array) $c, $categories));

        $sponsoredService = SponsoredContentService::getInstance();
        $postRows = [];
        foreach ($posts as $postRow) {
            $postRow = (array) $postRow;
            $postRow['is_sponsored'] = $sponsoredService->fromMetaJson(is_string($postRow['post_meta_json'] ?? null) ? $postRow['post_meta_json'] : null) !== null;
            unset($postRow['post_meta_json']);
            if ($sponsoredFilter && !$postRow['is_sponsored']) {
                continue;
            }
            $postRows[] = $postRow;
        }

        return [
            'posts'      => $postRows,
            // Arbeitsfassungen (4.5.0): eine Abfrage für die ganze Seite.
            'drafts'     => $isTrashView ? [] : ContentDraftService::getInstance()->states('post', array_map(intval(...), array_column($postRows, 'id'))),
            'editors'    => $isTrashView ? [] : EditLockService::getInstance()->activeEditors(EditLockService::TYPE_POST, array_column($postRows, 'id'), $this->currentUserId()),
            'categories' => $categories,
            'counts'     => $counts,
            'pagination' => $paging,
            'listState' => $listState,
            'filter'     => $statusFilter,
            'catFilter'  => $categoryFilter,
            'accessFilter' => $accessFilter,
            'accessOptions' => AccessSummary::filterOptions(),
            'access'     => AccessSummary::listLabels('post', $postRows),
            'search'     => $search,
            'sponsoredFilter' => $sponsoredFilter,
            'trash'      => [
                'is_view' => $isTrashView,
                'retention_days' => TrashService::getInstance()->retentionDays(),
                'confirmation' => $isTrashView ? TrashConfirmationStore::pull('posts') : null,
            ],
        ];
    }

    /**
     * Daten für Edit/Create
     */
    public function getEditData(?int $id): array
    {
        $post = null;
        if ($id !== null) {
            $post = $this->db->get_row(
                "SELECT * FROM {$this->prefix}posts WHERE id = ?"
                . ($this->canManageAllPosts() ? '' : ' AND author_id = ?'),
                $this->canManageAllPosts() ? [$id] : [$id, $this->currentUserId()]
            );
            // 4.6.1: Beiträge außerhalb des eigenen Bereichs verhalten sich wie fehlende.
            if ($post !== null && !ContentRights::withinRules(RightsActor::current(), ContentRights::EDIT, RightsSubject::ofRow('post', (array) $post))->allowed) {
                $post = null;
                $id = 0;
            }
        }

        $postData = $post ? (array)$post : null;

        $categories = $this->db->get_results(
            "SELECT id, name, slug, parent_id, sort_order FROM {$this->prefix}post_categories ORDER BY sort_order ASC, name ASC"
        ) ?: [];

        $tags = $this->db->get_results(
            "SELECT id, name, slug FROM {$this->prefix}post_tags ORDER BY name ASC"
        ) ?: [];

        return [
            'post'       => $postData,
            'isNew'      => $post === null,
            'categories' => $this->categoryViewModelBuilder->buildOrderedCategoryOptions(array_map(fn($c) => (array)$c, $categories)),
            'assignedCategoryIds' => $postData !== null ? $this->getPostCategoryIds((int) ($postData['id'] ?? 0)) : [],
            'tags'       => array_map(fn($t) => (array)$t, $tags),
            'postTags'   => $postData !== null ? $this->getPostTags((int) ($postData['id'] ?? 0)) : [],
            'postTemplates' => $this->getPostTemplateDefinitions(),
            'seoMeta'    => $id !== null ? SEOService::getInstance()->getContentMeta('post', $id) : SEOService::getInstance()->getContentMeta('post', 0),
            'revisions'  => $postData !== null ? $this->listPostRevisions((int) ($postData['id'] ?? 0)) : [],
            // Gespeicherter Veröffentlichungszustand (bleibt beim Inline-Rendern nach Fehlern unverändert).
            'storedPublishState' => $postData !== null
                ? ['status' => (string) ($postData['status'] ?? ''), 'published_at' => $postData['published_at'] ?? null, 'slugs' => ['de' => (string) ($postData['slug'] ?? ''), 'en' => (string) ($postData[DraftFields::english('slug')] ?? '')]]
                : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function getPostTags(int $postId): array
    {
        return array_map(static fn (object $tag): array => (array) $tag, $this->db->get_results(
            "SELECT t.id, t.name, t.slug
             FROM {$this->prefix}post_tags t
             INNER JOIN {$this->prefix}post_tag_rel ptr ON ptr.tag_id = t.id
             WHERE ptr.post_id = ?
             ORDER BY t.name ASC",
            [$postId]
        ) ?: []);
    }

    /**
     * Daten für die Admin-Ansicht der Beitrags-Kategorien.
     */
    public function getCategoryAdminData(): array
    {
        // Release-Prüfung 4.1.0 (PERF, db:6): Zählung einmal vorab gruppiert statt einer korrelierten Unterabfrage
        // je Kategorie (das OR über zwei Tabellen verhinderte jeden Index). Gleiche Bedeutung: verschiedene Beiträge
        // je Kategorie über Hauptkategorie und Zuordnungstabelle, ohne Statusfilter, nur vorhandene Beiträge.
        $categories = $this->db->get_results(
            "SELECT c.id, c.name, c.slug, c.slug_en, c.description, c.parent_id, c.sort_order, c.replacement_category_id,
                    COALESCE(x.assigned_post_count, 0) AS assigned_post_count
             FROM {$this->prefix}post_categories c
             LEFT JOIN (
                 SELECT u.category_id, COUNT(DISTINCT u.post_id) AS assigned_post_count
                 FROM (
                     SELECT p.id AS post_id, p.category_id
                     FROM {$this->prefix}posts p
                     WHERE p.category_id IS NOT NULL
                     UNION
                     SELECT pcr.post_id, pcr.category_id
                     FROM {$this->prefix}post_category_rel pcr
                     INNER JOIN {$this->prefix}posts p3 ON p3.id = pcr.post_id
                 ) u
                 GROUP BY u.category_id
             ) x ON x.category_id = c.id
             ORDER BY c.sort_order ASC, c.name ASC"
        ) ?: [];

        $orderedCategories = $this->categoryViewModelBuilder->buildAdminCategoryRows(array_map(fn($category) => (array) $category, $categories));

        return [
            'categories' => $orderedCategories,
            'areaRoles' => ContentRuleRepository::getInstance()->rolesByCategory(),
            // Zugriffsregeln (4.6.1): eigene Vorgabe je Kategorie; ohne Regeln leer.
            'accessRules' => RuleFlags::hasAccessRules() ? array_map(static fn (array $category): string => AccessSummary::optionLabel($category['rule']), array_filter(AccessRuleRepository::getInstance()->categories(), static fn (array $category): bool => $category['rule'] !== null)) : [],
            'accessLink' => RuleFlags::hasAccessRules() && AccessChange::canManagePage(),
            'categoryOptions' => $this->categoryViewModelBuilder->buildOrderedCategoryOptions(array_map(fn($category) => (array) $category, $categories)),
            'counts' => [
                'total' => count($orderedCategories),
                'assigned_posts' => array_sum(array_map(static fn(array $category): int => (int) ($category['post_count_direct'] ?? 0), $orderedCategories)),
            ],
        ];
    }

    /**
     * Daten für die Admin-Ansicht der Beitrags-Tags, seitenweise und mit Suche (4.4.5).
     *
     * @return array{tags:list<array<string,mixed>>,tagOptions:list<array<string,mixed>>,editTag:?array<string,mixed>,search:string,pagination:array{page:int,pages:int,per_page:int,offset:int,total:int},counts:array{total:int,assigned_posts:int}}
     */
    public function getTagAdminData(int $editTagId = 0, string $search = '', int $page = 1, int $perPage = 50): array
    {
        $search = mb_substr(trim($search), 0, 100);
        $where = '';
        $params = [];
        if ($search !== '') {
            $like = '%' . addcslashes($search, '\\%_') . '%';
            $where = 'WHERE t.name LIKE ? OR t.slug LIKE ? OR t.slug_en LIKE ?';
            $params = [$like, $like, $like];
        }
        $total = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}post_tags");
        $paging = \CMS\Http\ListPagination::resolve(
            $search === '' ? $total : (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}post_tags t {$where}", $params),
            $page,
            $perPage
        );
        $select = "SELECT t.id, t.name, t.slug, t.slug_en, t.description,
                    (SELECT COUNT(*) FROM {$this->prefix}post_tag_rel ptr WHERE ptr.tag_id = t.id) AS post_count
             FROM {$this->prefix}post_tags t";
        $tags = $this->db->get_results("{$select} {$where} ORDER BY t.name ASC, t.id ASC LIMIT {$paging['per_page']} OFFSET {$paging['offset']}", $params) ?: [];
        $editTag = $editTagId > 0 ? $this->db->get_row("{$select} WHERE t.id = ?", [$editTagId]) : null;

        return [
            'tags' => array_map(static fn (object $tag): array => (array) $tag, $tags),
            'tagOptions' => array_map(static fn (object $tag): array => (array) $tag, $this->db->get_results("SELECT id, name FROM {$this->prefix}post_tags ORDER BY name ASC, id ASC") ?: []),
            'editTag' => $editTag ? (array) $editTag : null,
            'search' => $search,
            'pagination' => $paging,
            'counts' => [
                'total' => $total,
                'assigned_posts' => (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}post_tag_rel ptr INNER JOIN {$this->prefix}post_tags t ON t.id = ptr.tag_id"),
            ],
        ];
    }

    /**
     * Post speichern
     */
    /**
     * Speichert einen Beitrag aus dem Member-Bereich (Einreichung durch Mitglieder).
     *
     * Das Member-Formular kennt nur Titel, Slug, Auszug, Inhalt, Hauptkategorie, Beitragsbild und Tags.
     * `save()` setzt fehlende Felder auf Standardwerte zurück; bei einem bestehenden Entwurf würden
     * dadurch Beitragsvorlage, Vorlagen-Metadaten, Autor-Anzeige, Zusatzkategorien, geplanter
     * Veröffentlichungstermin, englische Fassung und SEO-Metadaten verloren gehen, die ein Admin
     * bereits gesetzt hat. Diese Methode übernimmt sie vor dem Speichern aus dem Bestand.
     * Meta-Titel/-Beschreibung folgen Titel/Auszug nur, solange sie nicht abweichend gepflegt wurden.
     *
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public function saveMemberDraft(array $post, int $userId): array
    {
        // Mitglieder setzen oder entfernen die Kennzeichnung „Anzeige“ nie (4.3.5, S-04): ohne `sponsored_present`
        // übernimmt der Speicherfilter den gespeicherten Zustand.
        foreach ([
            SponsoredContentService::FIELD_PRESENT,
            SponsoredContentService::FIELD_ENABLED,
            SponsoredContentService::FIELD_LABEL,
            SponsoredContentService::FIELD_SPONSOR_NAME,
            SponsoredContentService::FIELD_SPONSOR_URL,
            SponsoredContentService::FIELD_DISCLOSURE,
        ] as $sponsoredField) {
            unset($post[$sponsoredField]);
        }
        $id = (int) ($post['id'] ?? 0);
        if ($id <= 0) {
            return $this->save($post, $userId);
        }

        $existing = $this->db->get_row("SELECT * FROM {$this->prefix}posts WHERE id = ? LIMIT 1", [$id]);
        if (!$existing) {
            return $this->save($post, $userId);
        }

        // Was das Mitgliederformular nicht zeigt, kommt aus der Arbeitsfassung der Redaktion, wenn eine besteht (4.5.0), sonst aus der Zeile,
        // in der Form, in der das Admin-Formular es schickt.
        $draft = $this->memberDraftFields((array) $existing, $userId);
        $stored = ($draft ?? []) + $this->rowFields((array) $existing);
        $keep = static function (string $key, mixed $value) use (&$post): void {
            if (!array_key_exists($key, $post)) {
                $post[$key] = $value;
            }
        };
        foreach (['author_display_name', 'author_display_url', 'post_template', 'post_meta'] as $field) {
            $keep($field, $stored[$field]);
        }

        // Zusatzkategorien (Hauptkategorie kommt aus dem Formular).
        $primaryCategoryId = (int) ($post['category_id'] ?? 0);
        $keep('additional_category_ids', array_values(array_filter(
            $draft !== null ? array_map(intval(...), (array) ($draft['additional_category_ids'] ?? [])) : $this->getPostCategoryIds($id),
            static fn(int $categoryId): bool => $categoryId !== $primaryCategoryId
        )));

        $dates = array_combine(['publish_date', 'publish_time'], ContentFormFields::splitDateTime($existing->published_at ?? null))
            + array_combine(['content_updated_date', 'content_updated_time'], $draft !== null ? [(string) ($draft['content_updated_date'] ?? ''), (string) ($draft['content_updated_time'] ?? '')] : ContentFormFields::splitDateTime($existing->content_updated_at ?? null));
        foreach (array_filter($dates, static fn (string $value): bool => $value !== '') as $field => $value) {
            $keep($field, $value);
        }

        // Meta-Titel/-Beschreibung nur nachziehen, wenn sie bisher automatisch Titel/Auszug entsprachen.
        $before = $draft ?? (array) $existing;
        $existingMetaTitle = trim((string) ($before['meta_title'] ?? ''));
        if ($existingMetaTitle !== '' && $existingMetaTitle !== trim((string) ($before['title'] ?? ''))) {
            $post['meta_title'] = $existingMetaTitle;
        }
        $existingMetaDescription = trim((string) ($before['meta_description'] ?? ''));
        if ($existingMetaDescription !== '' && $existingMetaDescription !== trim((string) ($before['excerpt'] ?? ''))) {
            $post['meta_description'] = $existingMetaDescription;
        }

        // SEO-Metadaten (Canonical, Robots, Open Graph, Twitter, Schema, Sitemap) werden in save()
        // komplett aus $post neu geschrieben – Bestand übernehmen.
        try {
            foreach (($draft !== null ? array_intersect_key($draft, array_flip(ContentFormFields::SEO)) : []) + SEOService::getInstance()->getContentMeta('post', $id) as $key => $value) {
                $keep((string) $key, $value);
            }
            // Alle Angaben sind da: Meta-Titel und -Beschreibung dürfen Titel und Auszug folgen (4.4.6).
            $post[SEOService::FORM_COMPLETE_FIELD] = '1';
        } catch (\Throwable) {
        }

        return $this->save($post, $userId);
    }

    /**
     * @param string $revisionType Revisionstyp für den gespeicherten Stand (manual oder autosave).
     */
    public function save(array $post, int $userId, string $revisionType = PostRevisionService::TYPE_MANUAL): array
    {
        $id = (int) (is_scalar($post['id'] ?? null) ? $post['id'] : 0);
        if ($id > 0 && !$this->canAccessPost($id)) {
            return ['success' => false, 'error' => 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
        }

        // Konfliktprüfung (4.4.0, V50-07): nur mit `edit_base_version` aus dem Editor.
        $protected = $this->protectedForm($post, $id, $userId);
        $guarded = fn (array $form): array => EditLockService::getInstance()->guardedSave(
            EditLockService::TYPE_POST,
            $form,
            $userId,
            fn (): array => $this->persist($post, $userId, $revisionType),
            static function () use ($id): void {
                PostRevisionService::getInstance()->captureBaseline($id, null, false);
            }
        );
        $result = $guarded($protected);
        if ($protected !== $post && FieldGuard::nothingDisputed($result)) {
            $result = $guarded([EditLockService::FIELD_CONFIRM => $result['edit_conflict']['current_version']] + $protected);
        }
        if (($result['code'] ?? '') === 'edit_conflict') {
            $result['edit_conflict']['revision_stored'] = $this->keepRejectedInput($protected, $id, $userId);
        }

        return $result;
    }

    // ── Feldschutz (4.6.1) ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * Was die Rolle an diesem Beitrag schreiben darf; null ohne Bereichsregeln für sie.
     *
     * @param array<string, mixed> $stored Zeile; leer: neuer Beitrag in der Kategorie aus `$post`
     * @param array<string, mixed> $post
     */
    private function fieldGuard(array $stored, int $userId, array $post = []): ?FieldGuard
    {
        return FieldGuard::of($userId, $stored !== [] ? RightsSubject::ofRow('post', $stored) : RightsSubject::draft('post', $userId, $this->chosenCategory($post)));
    }

    /** @param array<string, mixed> $post Hauptkategorie, notfalls wie beim Speichern die erste weitere */
    private function chosenCategory(array $post): int
    {
        $categoryId = (int) ($post['category_id'] ?? 0);

        return $categoryId > 0 ? $categoryId : (int) ($this->normalizeSelectedCategoryIds(0, $post['additional_category_ids'] ?? [])[0] ?? 0);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $stored leer bei einem neuen Beitrag
     * @return array<string, mixed>
     */
    private function protectInput(FieldGuard $guard, array $post, array $stored): array
    {
        $provider = new PostDraftProvider($this->db);
        $fields = $stored === [] ? array_merge(...array_values(self::FIELDS)) : [...self::FIELDS[$this->editedSuffix($post) === '_en' ? 'en' : 'de'], ...self::FIELDS['shared']];

        return $guard->protect($provider, $post, $this->currentFields((int) ($stored['id'] ?? 0), $stored !== [] ? $stored : ['id' => 0]) ?? [], $provider->controls($stored), $fields);
    }

    /**
     * Formular mit den gespeicherten Werten in gesperrten Feldern, für Vergleich und gesicherte Eingaben. Ohne Regeln bleibt es, wie es ist.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function protectedForm(array $post, int $id, int $userId): array
    {
        if ($id <= 0 || FieldGuard::restrictedActor($userId, 'post') === null || $this->findUnexpectedInput($post) !== '') {
            return $post;
        }
        $stored = $this->storedRow($id);
        $guard = $stored !== [] ? $this->fieldGuard($stored, $userId) : null;

        return $guard !== null ? $this->protectInput($guard, $post, $stored) : $post;
    }

    /**
     * Felder der Arbeitsfassung zu einem Entwurf, abgeglichen mit der Zeile; null ohne Fassung. Solange der Beitrag öffentlich ist, bleibt sie
     * außen vor: Das Mitglied veröffentlicht nichts, was die Redaktion noch zurückhält.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function memberDraftFields(array $row, int $userId): ?array
    {
        if (!in_array((string) ($row['status'] ?? ''), [ContentStatus::DRAFT, ContentStatus::PENDING], true)) {
            return null;
        }
        $drafts = ContentDraftService::getInstance();
        $key = new DraftKey('post', (int) $row['id']);
        $provider = $drafts->available() ? $drafts->providerFor($key) : null;

        return $provider !== null ? $drafts->compare($key, $userId, null, $provider)['fields'] ?? null : null;
    }

    /**
     * Speichern aus dem Editor (4.5.0): `save_target` nennt Arbeitsfassung oder veröffentlichte Fassung. Formulare ohne `draft_version`
     * und nicht veröffentlichte Beiträge ohne Arbeitsfassung speichern über `save()`.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function saveFromEditor(array $post, int $userId): array
    {
        $id = (int) (is_scalar($post['id'] ?? null) ? $post['id'] : 0);
        if ($id > 0 && !$this->canAccessPost($id)) {
            return ['success' => false, 'error' => 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
        }
        // Karte „Zugriff“ (4.6.1): Die Regel gilt sofort, auch wenn die übrigen Änderungen in die Arbeitsfassung kommen.
        return AccessEditor::save('post', $id, $post, $userId, fn (array $form): array => $id <= 0
            ? DraftEditor::refuseNew('post', 'post', $form, $userId) ?? $this->save(array_diff_key($form, array_flip(DraftEditor::FORM_FIELDS)), $userId)
            : (new DraftEditor())->save(
                new DraftKey('post', $id),
                $form,
                $userId,
                fn (array $direct): array => $this->save($direct, $userId)
            ), fn (): bool => $this->canAccessPost($id));
    }

    /** Abgelehnte Eingaben als Revision ablegen: Sie gehen auch dann nicht verloren, wenn das Fenster geschlossen wird. */
    private function keepRejectedInput(array $post, int $id, int $userId): bool
    {
        try {
            $revisions = PostRevisionService::getInstance();
            $revisions->captureBaseline($id);
            $snapshot = $this->findUnexpectedNonScalarInput(array_diff_key($post, [CustomFieldService::FIELD_VALUES => true]), ['additional_category_ids', 'post_meta']) === ''
                ? $this->buildRevisionSnapshotFromInput($post, $id)
                : null;

            return $snapshot !== null
                && in_array($revisions->record($id, PostRevisionService::TYPE_CONFLICT, $userId > 0 ? $userId : null, $snapshot)['reason'], ['stored', 'unchanged'], true);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.posts')->warning('Abgelehnte Eingaben konnten nicht als Revision gesichert werden.', ['post_id' => $id, 'exception' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Live-Vorschau (4.4.0, V44-03): der Beitrag, wie er nach dem Speichern aussähe. Ohne Schreiben, Hooks und Medienverschiebung;
     * halb getippte Datumsangaben und Feldwerte zählen noch nicht.
     *
     * @param array<string, mixed> $post
     * @return array{row: array<string, mixed>}|array{error: string}
     */
    public function previewRow(array $post, int $userId): array
    {
        if ($this->findUnexpectedInput($post) !== '') {
            return ['error' => 'Die Vorschau konnte das Formular nicht lesen. Bitte die Seite neu laden.'];
        }
        $id = (int) ($post['id'] ?? 0);
        $stored = $id > 0 ? $this->storedRow($id) : [];
        if ($id > 0 && ($stored === [] || !$this->canAccessPost($id))) {
            return ['error' => 'Dieser Beitrag ist nicht verfügbar.'];
        }
        if (($stored['status'] ?? '') === 'trash') {
            return ['error' => TrashSupport::t('trash.edit.blocked')];
        }

        return ['row' => $this->buildPreviewRow($post, $stored, $userId)];
    }

    /**
     * Vorschauzeile einer vollständigen Feldmenge (4.5.0), etwa einer Arbeitsfassung: beide Sprachen aus den Feldern, Status und
     * Veröffentlichungsdatum aus der Zeile. null, wenn es den Beitrag nicht gibt.
     *
     * @internal Prüft keine Rechte; wer die Zeile ausgibt, muss das vorher tun.
     * @param array<string, mixed> $fields
     * @return array<string, mixed>|null
     */
    public function previewFields(int $id, array $fields): ?array
    {
        $stored = $this->storedRow($id);
        $post = $stored !== [] ? $this->completeInput($stored, $fields) : [];

        return $post !== [] && $this->findUnexpectedInput($post) === '' ? $this->buildPreviewRow($post, $stored, (int) ($stored['author_id'] ?? 0), true) : null;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private function buildPreviewRow(array $post, array $stored, int $authorId, bool $bothLocales = false): array
    {
        $now = date('Y-m-d H:i:s');
        $row = $stored + ['id' => 0, 'author_id' => $authorId, 'created_at' => $now, 'updated_at' => $now, 'views' => 0, 'allow_comments' => 1, 'title_en' => '', 'slug_en' => null, 'content_en' => '', 'excerpt_en' => '', 'title' => '', 'slug' => '', 'content' => '', 'excerpt' => ''];

        foreach ($bothLocales || $stored === [] ? ['', '_en'] : [$this->editedSuffix($post)] as $suffix) {
            $texts = $this->cleanTexts($post, $suffix);
            $row = array_replace($row, $texts, ['slug' . $suffix => $this->normalizeSlug($texts['slug' . $suffix], 255)]);
        }
        $row['slug'] = $row['slug'] !== '' ? $row['slug'] : $this->normalizeSlug($this->generateSlug($row['title'] !== '' ? $row['title'] : ($row['title_en'] !== '' ? $row['title_en'] : 'vorschau')), 255);

        $categoryId = (int) ($post['category_id'] ?? 0);
        $categoryIds = $this->normalizeSelectedCategoryIds($categoryId, $post['additional_category_ids'] ?? []);
        $row['category_id'] = in_array($categoryId, $categoryIds, true) ? $categoryId : ($categoryIds[0] ?? null);
        $featuredImage = $this->sanitizeMediaReference((string) ($post['featured_image'] ?? ''));
        $row['featured_image'] = $featuredImage !== '' ? $featuredImage : $this->sanitizeMediaReference((string) ($post['featured_image_temp_path'] ?? ''));
        $row['tag_items'] = $this->normalizeTagInput($post['tags'] ?? '');
        $row['meta_title'] = $this->sanitizePlainText((string) ($post['meta_title'] ?? ''), 255);
        $row['meta_description'] = $this->sanitizePlainText((string) ($post['meta_description'] ?? ''), 2000);
        $row['author_display_name'] = $this->sanitizeAuthorDisplayName((string) ($post['author_display_name'] ?? ''));
        $row['author_display_url'] = $this->sanitizeAuthorDisplayUrl((string) ($post['author_display_url'] ?? ''));

        $publishedAt = $this->normalizePublishedAtInput(trim((string) ($post['publish_date'] ?? '')), trim((string) ($post['publish_time'] ?? '')));
        $row['published_at'] = ContentExpiryService::keepSeconds($publishedAt['value'], $stored['published_at'] ?? null) ?? ($stored['published_at'] ?? null);
        $updatedAt = $this->normalizeContentUpdatedAtInput(trim((string) ($post['content_updated_date'] ?? '')), trim((string) ($post['content_updated_time'] ?? '')));
        $row['content_updated_at'] = $updatedAt['error'] === null ? ContentExpiryService::keepSeconds($updatedAt['value'], $stored['content_updated_at'] ?? null) : ($stored['content_updated_at'] ?? null);

        $templates = $this->getPostTemplateDefinitions();
        $row['post_template'] = $this->sanitizePostTemplate((string) ($post['post_template'] ?? ''), $templates);
        $sponsored = SponsoredContentService::getInstance();
        $storedMeta = isset($stored['post_meta_json']) ? (string) $stored['post_meta_json'] : null;
        $sponsoredInput = $sponsored->normalizeInput($post);
        $row['post_meta_json'] = $sponsored->mergeIntoMetaJson(
            $sponsored->carryReservedNamespace($this->sanitizePostTemplateMeta($post['post_meta'] ?? [], $row['post_template'], $templates), $storedMeta),
            $sponsoredInput['present'] ? $sponsoredInput['value'] : $sponsored->fromMetaJson($storedMeta)
        );
        $row['custom_fields_json'] = CustomFieldService::getInstance()->applyInput('post', $post, isset($stored['custom_fields_json']) ? (string) $stored['custom_fields_json'] : null, false, true, $bothLocales ? CustomFieldService::ALL_ROLES : null)['json'];

        return $row;
    }

    // ── Felder (4.5.0) ───────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Werte, die das Formular für den gespeicherten Beitrag zeigt, zu allen Feldern aus `FIELDS`. null, wenn es ihn nicht gibt.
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
        $primaryCategoryId = (int) ($row['category_id'] ?? 0);

        return $this->rowFields($row) + ContentFormFields::fromRow('post', $row) + [
            'additional_category_ids' => array_values(array_filter($this->getPostCategoryIds($id, array_key_exists('category_id', $row) ? $primaryCategoryId : null), static fn (int $categoryId): bool => $categoryId !== $primaryCategoryId)),
            'tags' => implode(', ', array_column($this->getPostTags($id), 'name')),
        ];
    }

    /**
     * Feldwerte, die allein aus der Zeile feststehen, ohne `seo_meta` und Zuordnungstabellen.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function rowFields(array $row): array
    {
        $fields = [];
        foreach ([...self::FIELDS['de'], ...self::FIELDS['en'], 'author_display_name', 'author_display_url', 'post_template'] as $field) {
            $fields[$field] = (string) ($row[$field] ?? '');
        }
        $metaJson = isset($row['post_meta_json']) ? (string) $row['post_meta_json'] : null;

        return $fields
            + ['post_meta' => ContentFormFields::templateValues($metaJson)]
            + $this->sponsoredFields(SponsoredContentService::getInstance()->fromMetaJson($metaJson));
    }

    /**
     * @param array<string, mixed>|null $sponsored
     * @return array<string, string>
     */
    private function sponsoredFields(?array $sponsored): array
    {
        return [
            SponsoredContentService::FIELD_PRESENT => '1',
            SponsoredContentService::FIELD_ENABLED => $sponsored !== null ? '1' : '0',
            SponsoredContentService::FIELD_LABEL => (string) ($sponsored['label'] ?? SponsoredContentService::DEFAULT_LABEL),
            SponsoredContentService::FIELD_SPONSOR_NAME => (string) ($sponsored['sponsor_name'] ?? ''),
            SponsoredContentService::FIELD_SPONSOR_URL => (string) ($sponsored['sponsor_url'] ?? ''),
            SponsoredContentService::FIELD_DISCLOSURE => (string) ($sponsored['disclosure'] ?? ''),
        ];
    }

    /**
     * Feldwerte aus einem abgeschickten Formular. Der Browser lässt leere Kästchen weg; hier bedeuten sie „aus“ statt „unverändert“.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function formFields(array $post): array
    {
        $fields = array_intersect_key($post, array_flip(array_merge(...array_values(self::FIELDS)))) + ['additional_category_ids' => []];
        if (($post[SponsoredContentService::FIELD_PRESENT] ?? '') === '1') {
            $fields += [SponsoredContentService::FIELD_ENABLED => '0'];
        }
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
     * Vollständige Eingabe für einen gespeicherten Beitrag: Felder aus `$fields`, der Rest samt Status und Veröffentlichungsdatum aus der Zeile.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $fields
     * @param array<string, string> $controls Angaben aus `CONTROLS`, die beim Veröffentlichen mit geändert werden
     * @return array<string, mixed>
     */
    private function completeInput(array $stored, array $fields, array $controls = []): array
    {
        $id = (int) $stored['id'];
        [$publishDate, $publishTime] = ContentFormFields::splitDateTime($stored['published_at'] ?? null);
        $current = $this->currentFields($id, $stored) ?? [];
        $fields = array_replace($current, array_intersect_key($fields, $current));

        return array_intersect_key($controls, array_flip(self::CONTROLS)) + ['id' => $id, 'editor_locale' => 'de', 'status' => (string) $stored['status'], 'publish_date' => $publishDate, 'publish_time' => $publishTime] + $fields;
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
        $save = $this->checkInput($post, $userId, $autosave ? PostRevisionService::TYPE_AUTOSAVE : PostRevisionService::TYPE_MANUAL, true, $draftCustomFields, $stored);

        return $save instanceof ContentSave ? ['success' => true, 'fields' => $this->cleanedFields($save), 'save' => $save] : $save;
    }

    /** @return array<string, mixed> Feldwerte nach der Bereinigung */
    private function cleanedFields(ContentSave $save): array
    {
        $payload = $save->payload;
        $fields = [];
        foreach ([...self::FIELDS['de'], ...self::FIELDS['en'], 'tags', 'featured_image', 'meta_title', 'meta_description', 'author_display_name', 'author_display_url', 'post_template'] as $field) {
            $fields[$field] = (string) ($payload[$field] ?? '');
        }
        $categoryId = (int) ($payload['category_id'] ?? 0);

        return array_replace(array_intersect_key($save->post, array_flip(array_merge(...array_values(self::FIELDS)))), $fields, [
            'category_id' => $categoryId,
            'additional_category_ids' => array_values(array_diff($save->categoryIds, [$categoryId])),
            'featured_image_temp_path' => $save->temporaryImage,
            'post_meta' => ContentFormFields::templateValues($payload['post_meta_json']),
            CustomFieldService::FIELD_VALUES => $this->cleanedCustomFields($save),
        ], $this->sponsoredFields(SponsoredContentService::getInstance()->normalizeInput($save->post)['value']));
    }

    /** @return array<string, mixed> eigene Felder samt denen, die gegenüber Zeile oder Arbeitsfassung geleert sind */
    private function cleanedCustomFields(ContentSave $save): array
    {
        $custom = CustomFieldService::getInstance();
        $input = is_array($save->post[CustomFieldService::FIELD_VALUES] ?? null) ? $save->post[CustomFieldService::FIELD_VALUES] : [];
        $json = $save->payload['custom_fields_json'];

        return $custom->valuesWithBlanks('post', $json !== null ? (string) $json : null, $input + ($save->draftCustomFields ?? []) + $custom->formValues($save->existing->custom_fields_json ?? null));
    }

    /** Vorlage, mit der ein Beitrag angezeigt und gespeichert wird: Unbekannte und fehlende Angaben gelten als Standard. */
    public function effectiveTemplate(string $template): string
    {
        return $this->sanitizePostTemplate($template, $this->getPostTemplateDefinitions());
    }

    /**
     * Daten für den Editor aus Feldwerten statt aus der Zeile: nach abgelehntem Speichern, beim Sprachwechsel und für Arbeitsfassungen.
     * Zeigt Eingaben unverändert, damit sie korrigiert werden können.
     *
     * @param array<string, mixed> $post bis auf Kategorien, Vorlagen- und eigene Felder nur einfache Werte
     * @param bool $bothLocales Texte beider Sprachen aus `$post` statt nur die der geöffneten
     * @param array<string, mixed>|null $editData aus `getEditData()`, wenn der Aufrufer es schon gelesen hat
     * @return array<string, mixed> wie `getEditData()`
     */
    public function formEditData(array $post, string $editorLocale, bool $bothLocales = false, ?array $editData = null): array
    {
        $id = max(0, (int) ($post['id'] ?? 0));
        $editData ??= $this->getEditData($id > 0 ? $id : null);
        $stored = is_array($editData['post'] ?? null) ? $editData['post'] : [];
        $draft = ['id' => $id > 0 ? $id : (int) ($stored['id'] ?? 0)];
        foreach (['de' => '', 'en' => '_en'] as $locale => $suffix) {
            // Die andere Sprache zeigt den gespeicherten Stand; beim neuen Beitrag bleibt der englische Teil der Eingabe erhalten.
            $fromInput = $bothLocales || $locale === $editorLocale;
            foreach (['title', 'slug', 'content', 'excerpt'] as $field) {
                $value = $stored[$field . $suffix] ?? null;
                $draft[$field . $suffix] = (string) ($fromInput ? ($post[$field . $suffix] ?? $value) : ($value ?? ($suffix === '_en' ? ($post[$field . $suffix] ?? null) : null)));
            }
        }
        foreach (['status' => 'draft', 'featured_image' => '', 'meta_title' => '', 'meta_description' => '', 'author_display_name' => '', 'author_display_url' => '', 'post_template' => 'default'] as $field => $default) {
            $draft[$field] = (string) ($post[$field] ?? $stored[$field] ?? $default);
        }
        $draft['category_id'] = max(0, (int) ($post['category_id'] ?? $stored['category_id'] ?? 0));
        $draft['post_meta_json'] = $this->draftMetaJson($post, isset($stored['post_meta_json']) ? (string) $stored['post_meta_json'] : null);
        $draft['published_at'] = ContentFormFields::submittedDateTime($post, 'publish', $stored['published_at'] ?? null);
        $draft['content_updated_at'] = ContentFormFields::submittedDateTime($post, 'content_updated', $stored['content_updated_at'] ?? null);
        $draft['treat_update_as_new'] = !empty($post['treat_update_as_new']);
        $draft += ContentFormFields::expiryDraft($post) + $this->sponsoredForm($post) + ContentFormFields::customFieldsDraft('post', $post, $stored) + ContentFormFields::plannedDraft($post);
        $tagNames = array_values(array_filter(array_map(trim(...), preg_split('/[\r\n,]+/', (string) ($post['tags'] ?? '')) ?: []), static fn (string $name): bool => $name !== ''));

        return array_replace($editData, [
            'post' => array_merge($stored, $draft),
            'assignedCategoryIds' => array_slice(array_values(array_unique(array_filter(
                array_map(intval(...), [$post['category_id'] ?? 0, ...(array) ($post['additional_category_ids'] ?? [])]),
                static fn (int $categoryId): bool => $categoryId > 0
            ))), 0, 200),
            'postTags' => array_key_exists('tags', $post) ? array_map(static fn (string $name): array => ['name' => $name, 'slug' => ''], $tagNames) : ($editData['postTags'] ?? []),
            'seoMeta' => array_merge(is_array($editData['seoMeta'] ?? null) ? $editData['seoMeta'] : [], ContentFormFields::seoEditorData($post, 'Article', 'monthly')),
        ]);
    }

    /**
     * Kennzeichnung „Anzeige“ (S-02): Eingaben nach einem abgelehnten Speichervorgang unverändert zeigen, auch eine ungültige Sponsor-URL.
     *
     * @param array<string, mixed> $post
     * @return array{sponsored_form?: array<string, mixed>}
     */
    private function sponsoredForm(array $post): array
    {
        $value = static fn (string $field): string => is_scalar($post[$field] ?? null) ? (string) $post[$field] : '';
        if ($value(SponsoredContentService::FIELD_PRESENT) !== '1') {
            return [];
        }

        return ['sponsored_form' => [
            'enabled' => in_array($value(SponsoredContentService::FIELD_ENABLED), ['1', 'on', 'true'], true),
            'label' => $value(SponsoredContentService::FIELD_LABEL),
            'sponsor_name' => $value(SponsoredContentService::FIELD_SPONSOR_NAME),
            'sponsor_url' => $value(SponsoredContentService::FIELD_SPONSOR_URL),
            'disclosure' => $value(SponsoredContentService::FIELD_DISCLOSURE),
        ]];
    }

    /**
     * `post_meta_json` für das erneute Anzeigen: Vorlagenfelder aus dem Formular, reservierter Block `_cms` aus dem Bestand und die
     * Kennzeichnung „Anzeige“ aus dem Formular (S-04).
     *
     * @param array<string, mixed> $post
     */
    private function draftMetaJson(array $post, ?string $storedJson): string
    {
        $json = is_array($post['post_meta'] ?? null)
            ? (string) json_encode($post['post_meta'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (string) $storedJson;

        try {
            $service = SponsoredContentService::getInstance();
            $json = $service->carryReservedNamespace($json, $storedJson) ?? '';
            $input = $service->normalizeInput($post);
            if ($input['present']) {
                $json = $service->mergeIntoMetaJson($json, $input['value']) ?? '';
            }
        } catch (\Throwable) {
            // Editor ohne Kennzeichnung ist besser als kein Editor.
        }

        return $json;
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
        $key = $id > 0 ? new DraftKey('post', $id) : null;
        if ($key === null || !ContentDraftService::getInstance()->isHeld($key, $userId)) {
            return null;
        }
        $invalid = $this->findUnexpectedInput($post);

        return $invalid !== ''
            ? $this->rejected('Ungültige Eingabe für das Feld „' . $invalid . '“. Bitte die Seite neu laden und erneut speichern.')
            : ContentDraftService::getInstance()->hold($key, $this->formFields($post), $userId, $this->editedSuffix($post) === '_en' ? 'en' : 'de', $post);
    }

    private function persist(array $post, int $userId, string $revisionType): array
    {
        $held = $this->holdForApproval($post, $userId);
        if ($held !== null) {
            return $held;
        }
        $save = $this->checkInput($post, $userId, $revisionType);
        if (!$save instanceof ContentSave) {
            return $save;
        }
        $error = $this->prepareSave($save);
        if ($error !== null) {
            return $error;
        }

        try {
            $this->applySave($save);

            return $this->announceSave($save);
        } catch (\Throwable $e) {
            return $this->saveFailed($e, $save);
        }
    }

    /** @return array<string, mixed> */
    private function storedRow(int $id): array
    {
        return $id > 0 ? (array) ($this->db->get_row("SELECT * FROM {$this->prefix}posts WHERE id = ? LIMIT 1", [$id]) ?: []) : [];
    }

    /** @param array<string, mixed> $post */
    private function findUnexpectedInput(array $post): string
    {
        return $this->findUnexpectedNonScalarInput(array_diff_key($post, [CustomFieldService::FIELD_VALUES => true]), ['additional_category_ids', 'post_meta']);
    }

    /** @param array<string, mixed> $post */
    private function editedSuffix(array $post): string
    {
        return strtolower(trim((string) ($post['editor_locale'] ?? 'de'))) === 'en' ? '_en' : '';
    }

    /**
     * Texte einer Sprache aus der Eingabe. Titel sind einzeilig (der Editor nutzt eine Textarea), Zeilenumbrüche werden Leerzeichen.
     *
     * @param array<string, mixed> $post
     * @return array<string, string>
     */
    private function cleanTexts(array $post, string $suffix): array
    {
        return [
            'title' . $suffix => $this->sanitizePlainText($this->collapseLineBreaks((string) ($post['title' . $suffix] ?? '')), 255),
            'slug' . $suffix => trim((string) ($post['slug' . $suffix] ?? '')),
            'content' . $suffix => $this->preserveOriginalEditorContentIfUnchanged($post['content' . $suffix] ?? '', $post['content' . $suffix . '_original'] ?? ''),
            'excerpt' . $suffix => $this->sanitizePlainText((string) ($post['excerpt' . $suffix] ?? ''), 2000),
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
            'excerpt' . $suffix => $this->sanitizePlainText((string) ($stored['excerpt' . $suffix] ?? ''), 2000),
        ];
    }

    /**
     * Eingabe prüfen und bereinigen, für Speichern und Arbeitsfassung gleich. Schreibt nichts, löst keine Speicher-Hooks aus und verschiebt keine Medien.
     *
     * @param array<string, mixed> $post
     * @param bool $draft Arbeitsfassung: Texte beider Sprachen aus der Eingabe, keine Prüfung auf Veröffentlichung
     * @return ContentSave|array{success: false, error: string}
     */
    private function checkInput(array $post, int $userId, string $revisionType, bool $draft = false, ?array $draftCustomFields = null, ?array $stored = null): ContentSave|array
    {
        $invalidInputField = $this->findUnexpectedInput($post);
        if ($invalidInputField !== '') {
            return $this->rejected('Ungültige Eingabe für das Feld „' . $invalidInputField . '“. Bitte die Seite neu laden und erneut speichern.');
        }

        $id = (int) ($post['id'] ?? 0);
        $stored ??= $this->storedRow($id);
        if (!$draft && $id > 0 && !$this->canAccessPost($id)) {
            return $this->rejected('Sie dürfen nur Ihre eigenen Beiträge bearbeiten.');
        }
        if (($stored['status'] ?? '') === 'trash') {
            return $this->rejected(TrashSupport::t('trash.edit.blocked'));
        }
        if ($id > 0 && $stored === []) {
            return $this->rejected('Der Beitrag existiert nicht mehr. Bitte Liste neu laden.');
        }
        if (!$draft && TemporaryUploads::usesForeign(ContentWorkflow::TYPE_POST, $post, $stored)) {
            return $this->rejected(ContentDraftService::text('temp_forbidden'));
        }
        $guard = $draft ? null : $this->fieldGuard($stored, $userId, $post);
        if ($guard !== null) {
            $refused = $stored !== [] ? null : FieldGuard::targetRefusal($userId, 'post', $userId, null, $this->chosenCategory($post)) ?? $guard->createRefusal();
            if ($refused !== null) {
                return $refused;
            }
            $post = $this->protectInput($guard, $post, $stored);
        }

        $save = new ContentSave(ContentWorkflow::TYPE_POST, $id, $post, $userId, $revisionType);
        $save->guard = $guard;
        $save->existing = $stored !== [] ? (object) $stored : null;
        $save->draftCustomFields = $draftCustomFields;
        $save->keepSeo = $stored !== [] && !SEOService::formIsComplete($post);
        $texts = [];
        foreach (['', '_en'] as $suffix) {
            $texts += $draft || $stored === [] || $suffix === $this->editedSuffix($post) ? $this->cleanTexts($post, $suffix) : $this->storedTexts($stored, $suffix);
        }
        $texts = $this->resolveSlugs($texts);
        $shared = $this->cleanSharedValues($save, $stored);

        $error = $this->checkTexts($texts, (int) $shared['category_id'], $id);
        if ($error !== null) {
            return $this->rejected($error);
        }
        $dates = $this->checkDates($post, $stored);
        // Zu lange Adressen passen nicht in die Datenbank (4.4.6): vor dem Verschieben von Medien ablehnen. Kennzeichnung „Anzeige“
        // (4.3.5, S-02): eine ungültige Sponsor-URL lehnt das Speichern ab, statt sie still zu verwerfen; übernommen wird die
        // Gruppe über FeatureHooks\SponsoredContentHooks.
        $error = $dates['error']
            ?? ($save->keepSeo ? null : SeoMetaRepository::lengthError($post))
            ?? SponsoredContentService::getInstance()->normalizeInput($post)['error'];
        if ($error !== null) {
            return $this->rejected($error);
        }

        [$status, $save->publishIntent] = $this->requestedStatus($post);
        if ($save->publishIntent === 'schedule' && !$this->isFutureDateTime($dates['published_at'])) {
            return $this->rejected('Zum Planen bitte Datum und Uhrzeit in der Zukunft wählen.');
        }

        $save->slug = $texts['slug'];
        $save->expiresAt = $dates['expires_at'];
        $save->treatAsNewPublishedAt = $id > 0 && $dates['treat_as_new'] ? $dates['content_updated_at'] : null;
        $save->payload = [
            'title' => $texts['title'],
            'title_en' => $texts['title_en'],
            'slug' => $texts['slug'],
            'slug_en' => $texts['slug_en'] !== '' ? $texts['slug_en'] : null,
            'content' => $texts['content'],
            'content_en' => $texts['content_en'],
            'excerpt' => $texts['excerpt'],
            'excerpt_en' => $texts['excerpt_en'],
            'status' => $status,
            ...$shared,
            'custom_fields_json' => null,
            'published_at' => $dates['published_at'],
            'content_updated_at' => $dates['content_updated_at'],
        ];
        $this->decideStatus($save);
        $refused = $guard !== null ? FieldGuard::targetRefusal($userId, 'post', (int) ($stored['author_id'] ?? $userId), $stored !== [] ? (int) $stored['category_id'] : null, (int) $shared['category_id'], (string) $save->payload['status']) : null;
        // Ein Wechsel der Hauptkategorie kann den Beitrag für mehr Personen lesbar machen (4.6.1, D46-50).
        $refused ??= $draft || $stored === [] || (int) $stored['category_id'] === (int) $shared['category_id'] ? null : AccessChange::categoryRefusal($userId, 'post', $id, (int) $shared['category_id']);
        if ($refused !== null) {
            return $refused;
        }

        $publishError = $draft ? null : $this->checkPublish($save);
        if ($publishError !== null) {
            return $publishError;
        }

        // Eigene Felder (4.4.0, V44-01): prüfen vor dem Verschieben temporärer Medien. Pflichtfelder gelten erst beim Einreichen
        // und Veröffentlichen; Autosave überspringt halb getippte Werte.
        $customFields = $this->applyCustomFields($save, !$draft && !$save->isAutosave() && $save->payload['status'] !== ContentStatus::DRAFT);
        if ($customFields['error'] !== null) {
            return $this->rejected($customFields['error']);
        }
        $save->payload['custom_fields_json'] = $customFields['json'];
        if ($guard !== null) {
            $save->payload = $guard->restoreColumns($save->payload, $stored);
            $save->slug = (string) $save->payload['slug'];
        }

        // EditorJS vergibt bei jedem Speichern einen neuen Zeitstempel („time“). Bei einem Autosave ohne
        // inhaltliche Änderung (z. B. ausgelöst durch nicht-semantische DOM-Mutationen im Editor) bleibt der
        // gespeicherte JSON-String erhalten – Zeile und updated_at bleiben dann unverändert.
        foreach ($save->isAutosave() && $stored !== [] ? ['content', 'content_en'] : [] as $field) {
            $save->payload[$field] = $this->keepStoredEditorContentWhenBlocksUnchanged($save->payload[$field], (string) ($stored[$field] ?? ''));
        }
        // Blockregeln (4.6.1, D46-50); eine Arbeitsfassung prüft die Lockerung erst beim Veröffentlichen.
        $refused = $stored !== [] && BlockRules::inUse((string) $stored['content'], (string) $stored['content_en'])
            ? BlockRules::refusal(RightsSubject::ofRow('post', $stored), !$draft && ContentStatus::isPublishing((string) $stored['status']), $stored, array_intersect_key($save->payload, ['content' => 1, 'content_en' => 1]), $userId)
            : null;
        if ($refused !== null) {
            return $refused;
        }
        $save->logContext = ['post_id' => $id, 'status' => $save->payload['status'], 'category_id' => (int) $save->payload['category_id'], 'user_id' => $userId];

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
        $texts['slug_en'] = $this->normalizeSlug($texts['slug_en'], 255);
        $source = $texts['slug'] !== '' ? $texts['slug'] : $texts['slug_en'];
        $texts['slug'] = $this->normalizeSlug($source !== '' ? $source : $this->generateSlug($texts['title'] !== '' ? $texts['title'] : $texts['title_en']), 255);

        return $texts;
    }

    /**
     * Angaben, die für beide Sprachen gelten, in der Reihenfolge der Speicherdaten. Kategorien und temporäres Bild stehen danach im Vorgang.
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private function cleanSharedValues(ContentSave $save, array $stored): array
    {
        $post = $save->post;
        $categoryId = (int) ($post['category_id'] ?? 0);
        $save->categoryIds = $this->normalizeSelectedCategoryIds($categoryId, $post['additional_category_ids'] ?? []);
        if ($categoryId <= 0 && $save->categoryIds !== []) {
            $categoryId = $save->categoryIds[0];
        }
        $save->temporaryImage = $this->sanitizeMediaReference((string) ($post['featured_image_temp_path'] ?? ''));
        // Die Meta-Beschreibung steht im Beitragseditor weit hinter der SEO-Karte, das Kennzeichen deckt sie nicht ab.
        $keepDescription = $stored !== [] && ($save->keepSeo || !isset($post['meta_description']));
        $templates = $this->getPostTemplateDefinitions();
        $template = $this->sanitizePostTemplate((string) ($post['post_template'] ?? ''), $templates);

        return [
            'category_id' => $categoryId ?: null,
            'featured_image' => $this->sanitizeMediaReference((string) ($post['featured_image'] ?? '')),
            'tags' => $this->serializeTagsForLegacyColumn($post['tags'] ?? ''),
            'meta_title' => $save->keepSeo ? (string) ($stored['meta_title'] ?? '') : $this->sanitizePlainText((string) ($post['meta_title'] ?? ''), 255),
            'meta_description' => $keepDescription ? (string) ($stored['meta_description'] ?? '') : $this->sanitizePlainText((string) ($post['meta_description'] ?? ''), 2000),
            'author_display_name' => $this->sanitizeAuthorDisplayName((string) ($post['author_display_name'] ?? '')),
            'author_display_url' => $this->sanitizeAuthorDisplayUrl((string) ($post['author_display_url'] ?? '')),
            'post_template' => $template,
            'post_meta_json' => $this->sanitizePostTemplateMeta($post['post_meta'] ?? [], $template, $templates),
        ];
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
        if ($this->isSlugTaken($texts['slug'], $id)) {
            return 'Dieser Slug ist bereits vergeben.' . \CMS\Services\Content\Translation\TranslationRepository::getInstance()->trashNote('post', $texts['slug'], $id);
        }
        if ($texts['slug_en'] !== '' && $this->isLocalizedSlugTaken($texts['slug_en'], $id)) {
            return 'Dieser englische Slug ist bereits vergeben.' . \CMS\Services\Content\Translation\TranslationRepository::getInstance()->trashNote('post', $texts['slug_en'], $id);
        }

        return null;
    }

    /**
     * Datumsfelder prüfen, bevor temporäre Medien verschoben werden: Ein abgelehntes Speichern soll keine Dateien bewegen, auf die das
     * Formular noch verweist. Geplantes Datum, Ablauf und Prüftermin schreiben FeatureHooks\EditorialCalendarHooks und ContentExpiryHooks.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $stored
     * @return array{error: ?string, published_at: ?string, content_updated_at: ?string, treat_as_new: bool, expires_at: ?string}
     */
    private function checkDates(array $post, array $stored): array
    {
        $text = static fn (string $field): string => is_scalar($post[$field] ?? null) ? (string) $post[$field] : '';
        $publishedAtInput = $this->normalizePublishedAtInput(trim($text('publish_date')), trim($text('publish_time')));
        $contentUpdatedAtInput = $this->normalizeContentUpdatedAtInput(trim($text('content_updated_date')), trim($text('content_updated_time')));
        $treatUpdateAsNew = !empty($post['treat_update_as_new']);
        $plannedAtInput = EditorialCalendarService::normalizePlannedAtInput($text('planned_date'), $text('planned_time'));
        $expiresAtInput = ContentExpiryService::normalizeInput($text('expires_date'), $text('expires_time'), 'Ablaufdatum');
        $reviewDueInput = ContentExpiryService::normalizeInput($text('review_due_date'), '', 'Wiedervorlage');
        $error = $publishedAtInput['error']
            ?? $contentUpdatedAtInput['error']
            ?? ($treatUpdateAsNew && $contentUpdatedAtInput['value'] === null ? 'Bitte zuerst ein Aktualisierungsdatum angeben, um den Beitrag als neu zu behandeln.' : null)
            ?? $plannedAtInput['error']
            ?? $expiresAtInput['error']
            ?? $reviewDueInput['error'];

        return [
            'error' => $error,
            'published_at' => ContentExpiryService::keepSeconds($publishedAtInput['value'], $stored['published_at'] ?? null),
            'content_updated_at' => ContentExpiryService::keepSeconds($contentUpdatedAtInput['value'], $stored['content_updated_at'] ?? null),
            'treat_as_new' => $treatUpdateAsNew,
            // Ohne Feld im Formular gilt das gespeicherte Ablaufdatum.
            'expires_at' => array_key_exists('expires_date', $post) ? $expiresAtInput['value'] : (string) ($stored['expires_at'] ?? ''),
        ];
    }

    /**
     * Gewünschter Status aus Statusfeld und Schaltfläche. „Veröffentlichen“, „Planen“ und „Zur Prüfung einreichen“ in der Kopfleiste
     * gehen dem Statusfeld vor.
     *
     * @param array<string, mixed> $post
     * @return array{string, string} Status und Absicht (`publish`, `schedule` oder leer)
     */
    private function requestedStatus(array $post): array
    {
        $intent = strtolower(trim(is_scalar($post['publish_intent'] ?? null) ? (string) $post['publish_intent'] : ''));
        if ($intent === 'submit') {
            // Vier-Augen-Prinzip: speichern und einreichen; ein Datum bleibt für die Freigabe stehen.
            return [ContentStatus::PENDING, ''];
        }
        if (in_array($intent, ['publish', 'schedule'], true)) {
            return [ContentStatus::PUBLISHED, $intent];
        }
        $status = (string) ($post['status'] ?? '');
        if (in_array($status, ['published', 'draft', 'private', 'pending'], true)) {
            return [$status, ''];
        }
        $defaultStatus = function_exists('get_option') ? (string) get_option('setting_post_default_status', 'draft') : 'draft';

        return [in_array($defaultStatus, ['published', 'draft', 'private'], true) ? $defaultStatus : 'draft', ''];
    }

    /**
     * Vier-Augen-Prinzip (4.1.0, 3a): ohne Veröffentlichungsrecht – oder bei eigenen Inhalten, wenn eine zweite Person freigeben
     * muss – wird aus „Veröffentlichen“/„Planen“/„Privat“ eine Einreichung zur Prüfung.
     */
    private function decideStatus(ContentSave $save): void
    {
        $workflow = ContentWorkflow::instance();
        $currentStatus = $save->currentStatus();
        $existing = $save->existing;
        $authorId = $existing !== null ? (int) ($existing->author_id ?? 0) : $save->userId;
        $save->canPublish = $workflow->canPublish(
            ContentWorkflow::TYPE_POST,
            $save->userId,
            $authorId,
            null,
            $currentStatus === ContentStatus::PENDING ? $workflow->lastSubmitterId(ContentWorkflow::TYPE_POST, $save->id) : 0
        ) && ($save->guard === null || ($save->guard->publishes() && $save->guard->publishes(at: RightsSubject::draft('post', $authorId, (int) $save->payload['category_id']))));
        $statusDecision = ContentWorkflow::resolveSaveStatus((string) $save->payload['status'], $currentStatus, $save->canPublish, ContentWorkflow::TYPE_POST);
        $save->payload['status'] = $statusDecision['status'];
        $save->submittedForReview = $statusDecision['downgraded'];
        $save->privateHeld = isset($statusDecision['private_held']);
        if ($save->submittedForReview) {
            $save->publishIntent = '';
        }
        // SEC-410-28: Ein freigegebener, geplanter Beitrag behält seinen Termin, wenn das Konto nicht veröffentlichen
        // darf – sonst ließe er sich im Editor (wie bis SEC-410-14 im Kalender) sofort veröffentlichen oder umplanen.
        if ($existing !== null && $save->payload['status'] === ContentStatus::PUBLISHED
            && PostPublishChecklistService::getInstance()->isScheduled(['status' => (string) $existing->status, 'published_at' => $existing->published_at])
            && !ContentWorkflow::canChangePublished(ContentWorkflow::TYPE_POST, $save->userId, $authorId)) {
            $save->payload['published_at'] = (string) $existing->published_at;
            $save->publishIntent = '';
            $save->treatAsNewPublishedAt = null;
        }
        $save->workflowComment = ContentWorkflow::cleanComment(is_scalar($save->post['workflow_comment'] ?? null) ? (string) $save->post['workflow_comment'] : '');
    }

    /**
     * Gründe gegen die Veröffentlichung im Zielstatus: Checkliste und Ablaufdatum, bei Arbeitsfassungen auch Pflichtfelder. Liest nur.
     *
     * @param bool $customFields auch die Pflichtfelder prüfen; beim Speichern geschieht das mit der Übernahme der eigenen Felder
     * @return array<string, mixed>|null Fehlerantwort oder null
     */
    public function checkPublish(ContentSave $save, bool $customFields = false): ?array
    {
        // Release-Paket (4.5.1): Solange der Inhalt dort steht, erscheint er mit dem Paket.
        $held = $save->isAutosave() ? null : ReleaseService::getInstance()->saveRefusal(ContentWorkflow::TYPE_POST, $save->id, $save->currentStatus(), $save->existing->published_at ?? null, (string) $save->payload['status'], $this->targetPublishedAt($save));
        if ($held !== null) {
            return $this->rejected($held);
        }
        $error = $this->checkChecklist($save, (string) $save->payload['featured_image'] !== '' ? (string) $save->payload['featured_image'] : $save->temporaryImage);
        if ($error !== null) {
            return $error;
        }
        // Ablaufdatum vor der Veröffentlichung (4.4.6). Autosave meldet nichts.
        $error = $save->isAutosave() ? null : ContentExpiryService::instance()->publishError((string) $save->payload['status'], $save->expiresAt, $this->targetPublishedAt($save));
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
            return $custom->applyInput('post', $save->post, $storedJson, $enforceRequired, $save->isAutosave());
        }
        // Was das Konto nicht bearbeiten darf, hat DraftEditor schon aus dem Formular entfernt. Hier stehen auch die Werte anderer Rollen
        // aus der Arbeitsfassung, und die bleiben, auch wenn sie nicht mehr zu ihrem Feld passen. Geprüft wird wie beim direkten
        // Speichern nur, was die eigene Rolle bearbeitet.
        $result = $custom->applyInput('post', $save->post, $custom->withValues($storedJson, $save->draftCustomFields), false, true, CustomFieldService::ALL_ROLES);

        return $custom->applyInput('post', $save->post, $result['json'], $enforceRequired, $save->isAutosave());
    }

    private function targetPublishedAt(ContentSave $save): ?string
    {
        return $this->resolveTargetPublishedAt((string) $save->payload['status'], $save->payload['published_at'], $save->existing, $save->publishIntent, $save->treatAsNewPublishedAt);
    }

    /** @return array<string, mixed>|null */
    private function checkChecklist(ContentSave $save, string $featuredImage): ?array
    {
        return $this->checkPublishChecklist(
            (string) $save->payload['status'],
            $this->targetPublishedAt($save),
            $save->existing,
            $featuredImage,
            (string) $save->payload['meta_description'],
            (int) ($save->payload['category_id'] ?? 0)
        );
    }

    /**
     * Phase „vorbereiten“, vor der Transaktion: alles, was sich nicht zurückrollen lässt oder eine Transaktion beenden könnte –
     * temporäre Medien, Speicherfilter, Dienste mit Tabellenprüfung, Sicherung des Stands ohne Revision, Schlagwörter.
     *
     * @internal für PostsModule und Arbeitsfassungen
     * @return array<string, mixed>|null Fehlerantwort oder null, wenn geschrieben werden darf
     */
    public function prepareSave(ContentSave $save): ?array
    {
        // Autosave verschiebt keine temporären Medien: Der geöffnete Editor verweist weiter auf die
        // temp-URLs; erst das manuelle Speichern (mit Neuladen des Editors) verschiebt sie.
        if (!$save->isAutosave()) {
            $this->relocateMedia($save);
        }
        $refused = $this->filterPayload($save);
        if ($refused !== null) {
            return $refused;
        }

        try {
            SEOService::getInstance();
            $save->publishedAt = $this->targetPublishedAt($save);
            // Erneut mit den endgültigen Werten (nach Medienverschiebung und Filter cms_prepare_post_save_payload).
            $checklistError = $this->checkChecklist($save, (string) $save->payload['featured_image']);
            if ($checklistError !== null) {
                return $checklistError;
            }
            if (!$save->isNew() && !$this->captureUntrackedState($save)) {
                return $this->failResult('posts.revision.snapshot_failed', 'Beitragsrevision konnte vor dem Speichern nicht gesichert werden.', null, ['post_id' => $save->id]);
            }
            $this->ensurePostTags($save->post['tags'] ?? '');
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
            [$payload['content'], $payload['content_en']] = $contentMediaPlacement->relocateTemporaryContentMediaBatch([$payload['content'], $payload['content_en']], 'post', $save->slug);
            $payload['featured_image'] = $contentMediaPlacement->relocateTemporaryFeaturedImage($payload['featured_image'], $save->temporaryImage, 'post', $save->slug);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.posts')->warning('Temporäre Beitragsmedien konnten beim Speichern nicht vollständig verarbeitet werden.', [
                'post_id' => $save->id,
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

    /** @return array<string, mixed>|null Ablehnung: Ein Filter schiebt den Beitrag in eine Kategorie außerhalb des Bereichs (4.6.1). */
    private function filterPayload(ContentSave $save): ?array
    {
        $categoryId = (int) $save->payload['category_id'];
        $status = (string) $save->payload['status'];
        $savePayload = $save->payload;
        $filteredPayload = Hooks::applyFilters('cms_prepare_post_save_payload', $savePayload, $save->post, $save->id, $save->userId);
        if (is_array($filteredPayload)) {
            $savePayload = array_merge($savePayload, $filteredPayload);
        }
        // Auch ein Filter darf das Freigaberecht nicht umgehen.
        $filteredStatus = (string) ($savePayload['status'] ?? $status);
        $filteredDecision = ContentWorkflow::resolveSaveStatus(ContentStatus::isEditable($filteredStatus) ? $filteredStatus : $status, $save->currentStatus(), $save->canPublish, ContentWorkflow::TYPE_POST);
        $savePayload['status'] = $filteredDecision['status'];
        $save->payload = $savePayload;
        $save->submittedForReview = $save->submittedForReview || $filteredDecision['downgraded'];
        $save->privateHeld = $save->privateHeld || isset($filteredDecision['private_held']);
        if ($save->categoryIds === [] && $savePayload['category_id'] !== null) {
            $save->categoryIds = [(int) $savePayload['category_id']];
        }

        return FieldGuard::targetRefusal($save->userId, 'post', (int) ($save->existing->author_id ?? $save->userId), $categoryId, (int) $savePayload['category_id'], (string) $savePayload['status'])
            ?? ($categoryId === (int) $savePayload['category_id'] ? null : AccessChange::categoryRefusal($save->userId, 'post', $save->id, (int) $savePayload['category_id']));
    }

    /** Bestandsbeiträge ohne Revision aus 4.0.0: bisherigen Stand vor dem Überschreiben sichern. */
    private function captureUntrackedState(ContentSave $save): bool
    {
        $revisionService = PostRevisionService::getInstance();
        if ($revisionService->hasTrackedRevisions($save->id)) {
            return true;
        }
        $current = $revisionService->buildSnapshotFromPost($save->id);

        return $current === null
            || !$this->hasTrackedPostRevisionChanges($current, ['published_at' => $save->publishedAt] + $save->payload)
            || $revisionService->captureBaseline($save->id, $current);
    }

    /**
     * Phase „schreiben“: nur Datenbank, alles oder nichts (4.4.6) – ein halb gespeicherter Beitrag wäre etwa ohne sein „noindex“ öffentlich.
     * Läuft auch in einer äußeren Transaktion; Fehler gehen als Ausnahme an den Aufrufer.
     *
     * @internal für PostsModule und Arbeitsfassungen, nach `prepareSave()`
     */
    public function applySave(ContentSave $save): void
    {
        $save->savedId = Transaction::run($this->db, function () use ($save): int {
            $id = $save->isNew() ? $this->insertRow($save) : $this->updateRow($save);
            if (!$save->keepSeo) {
                SEOService::getInstance()->saveContentMeta('post', $id, $save->post);
            }
            $this->syncPostTags($id, $save->post['tags'] ?? '');
            $this->syncPostCategories($id, $save->categoryIds);
            if ($save->isNew()) {
                AccessEditor::applyNew('post', $id, $save->post, $save->userId);
            }

            return $id;
        });
    }

    /** @return array<string, mixed> Spalten der Zeile mit den geprüften Werten */
    private function rowValues(ContentSave $save): array
    {
        $payload = $save->payload;
        $text = static fn (string $field, string $default = ''): string => (string) ($payload[$field] ?? $default);

        $values = [
            'title' => $text('title'),
            'title_en' => $text('title_en'),
            'slug' => $text('slug'),
            'slug_en' => $payload['slug_en'],
            'content' => $text('content'),
            'content_en' => $text('content_en'),
            'excerpt' => $text('excerpt'),
            'excerpt_en' => $text('excerpt_en'),
            'status' => $text('status'),
            'category_id' => $payload['category_id'],
            'featured_image' => $text('featured_image'),
            'tags' => $text('tags'),
            'meta_title' => $text('meta_title'),
            'meta_description' => $text('meta_description'),
            'author_display_name' => $text('author_display_name'),
            'author_display_url' => $text('author_display_url'),
            'post_template' => $text('post_template', 'default'),
            'post_meta_json' => $payload['post_meta_json'],
            'custom_fields_json' => $payload['custom_fields_json'],
            'published_at' => $save->publishedAt,
            'content_updated_at' => $payload['content_updated_at'],
        ];

        return $save->guard !== null && $save->existing !== null ? FieldGuard::keepNull($values, (array) $save->existing) : $values;
    }

    private function updateRow(ContentSave $save): int
    {
        $values = $this->rowValues($save);
        $columns = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values)));
        $statement = $this->db->execute("UPDATE {$this->prefix}posts SET {$columns}, updated_at = updated_at WHERE id = ?", [...array_values($values), $save->id]);
        // Aktualisierungsdatum nur bei tatsächlich geänderten Werten setzen, nicht bei bloßem erneuten Speichern.
        $save->rowChanged = $statement->rowCount() > 0;
        if ($save->rowChanged) {
            $this->db->execute("UPDATE {$this->prefix}posts SET updated_at = NOW() WHERE id = ?", [$save->id]);
        }

        return $save->id;
    }

    private function insertRow(ContentSave $save): int
    {
        $values = $this->rowValues($save) + ['author_id' => $save->userId];
        $this->db->execute(
            "INSERT INTO {$this->prefix}posts (" . implode(', ', array_keys($values)) . ', created_at, updated_at) VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ', NOW(), NOW())',
            array_values($values)
        );

        return (int) $this->db->lastInsertId();
    }

    /**
     * Phase „bekanntgeben“, nach dem Commit: Weiterleitung, Hooks, Revision, Freigabeverlauf, Cache und Meldung.
     *
     * @internal für PostsModule und Arbeitsfassungen, nach `applySave()`
     * @return array<string, mixed> Antwort des Speicherns
     */
    public function announceSave(ContentSave $save): array
    {
        $id = $save->savedId;
        $isAutosave = $save->isAutosave();
        $status = (string) $save->payload['status'];
        $this->redirectChangedSlugs($save);
        $hookNotice = $this->runSaveHook($id, $save->payload, $save->post);
        // Nur Gesperrtes geändert (4.6.1): Dazu gehört keine Version.
        $revision = !$save->rowChanged && (string) $save->guard?->notice() !== ''
            ? ['stored' => false, 'reason' => 'unchanged', 'revision_id' => 0]
            : $this->recordPostRevision($id, $save->revisionType, $save->userId);
        ApprovalRunService::getInstance()->afterEdit(ContentWorkflow::TYPE_POST, $id, $save->userId);
        $workflowAction = ContentWorkflow::instance()->recordTransition(ContentWorkflow::TYPE_POST, $id, $save->currentStatus(), $status, $save->userId, $save->workflowComment);
        // Autosave betrifft nur Entwürfe (nicht öffentlich) – kein minütliches Leeren des gesamten Caches.
        if (!$isAutosave) {
            $this->clearContentCacheIfEnabled($save->isNew() ? 'post_create' : 'post_update', $id);
        }
        $message = $this->buildSaveMessage($save->savedMessage ?: ($save->isNew() ? 'Beitrag erstellt.' : 'Beitrag aktualisiert.'), $save->publishIntent, $save->publishedAt);
        $message = $this->appendRevisionWarning($this->appendWorkflowNotice($message, $save->submittedForReview, $workflowAction, $save->privateHeld), $revision);
        $message = $this->appendSponsoredNotice($message, $id) . $hookNotice . ($save->keepSeo && !$isAutosave && ($save->guard === null || $save->guard->writes('meta_title')) ? SEOService::KEPT_NOTICE : '');
        $message = $save->guard !== null && !$isAutosave ? $save->guard->withNotice($message) : $message;

        return ['success' => true, 'id' => $id, 'status' => $status, 'workflow_action' => $workflowAction, 'message' => $message, 'revision' => $revision];
    }

    /** FUN-410-43: Weiterleitungen nur für Beiträge, die öffentlich waren, und nie beim Autosave (halb getippte Slugs). */
    private function redirectChangedSlugs(ContentSave $save): void
    {
        $existing = $save->existing;
        $isAutosave = $save->isAutosave();
        $wasLive = $existing !== null && PostPublishChecklistService::getInstance()->isLive(['status' => (string) $existing->status, 'published_at' => $existing->published_at]);
        if (!$isAutosave && $wasLive) {
            $createdAt = (string) ($existing->created_at ?? '');
            $this->createSlugRedirectIfNeeded((string) ($existing->slug ?? ''), $save->slug, (string) ($existing->slug_en ?? ''), (string) ($save->payload['slug_en'] ?? ''), [
                'published_at' => (string) ($existing->published_at ?? ''),
                'created_at' => $createdAt,
                'target_published_at' => $save->publishedAt,
                'target_created_at' => $createdAt,
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function saveFailed(\Throwable $e, ContentSave $save): array
    {
        if ($e instanceof AccessRefused) {
            return $this->rejected($e->getMessage());
        }

        return $this->failResult('posts.save.failed', 'Beitrag konnte nicht gespeichert werden.', $e, $save->logContext);
    }

    /**
     * Der Beitrag ist hier schon gespeichert: Wirft eine Folgeaktion, laufen die übrigen weiter, und die Meldung bleibt „gespeichert“.
     *
     * @param array<string, mixed> $savePayload
     * @param array<string, mixed> $post
     * @return string Zusatz zur Meldung, wenn eine Folgeaktion scheiterte, sonst leer
     */
    private function runSaveHook(int $id, array $savePayload, array $post): string
    {
        $notice = '';
        Hooks::doActionIsolated('cms_after_post_save', static function (\Throwable $e) use ($id, &$notice): void {
            $notice = ' Eine Folgeaktion, etwa eines Plugins, ist fehlgeschlagen. Einzelheiten stehen im Protokoll.';
            Logger::instance()->withChannel('admin.posts')->warning('Folgeaktion nach dem Speichern fehlgeschlagen.', ['post_id' => $id, 'exception' => $e->getMessage()]);
        }, $id, $savePayload, $post);

        return $notice;
    }

    /** Eingereichte Inhalte, die eine Sammelaktion geändert hat, beginnen mit der Freigabe neu (4.5.1). @param list<int> $ids */
    private function afterBulkEdit(array $ids): void
    {
        foreach (ApprovalStages::isActive(ContentWorkflow::TYPE_POST) ? $ids : [] as $id) {
            ApprovalRunService::getInstance()->afterEdit(ContentWorkflow::TYPE_POST, (int) $id, $this->currentUserId());
        }
    }

    private function appendWorkflowNotice(string $message, bool $submittedForReview, ?string $workflowAction, bool $privateHeld = false): string
    {
        if ($privateHeld) {
            return $message . ' ' . ApprovalStages::text('private_held');
        }
        if ($submittedForReview && ApprovalStages::isActive(ContentWorkflow::TYPE_POST)) {
            return $message . ' ' . ApprovalStages::text('submitted');
        }
        if ($submittedForReview) {
            return $message . ' ' . (ContentWorkflow::instance()->isSecondPersonRequired()
                ? 'Zur Prüfung eingereicht – eine zweite Person muss den Beitrag freigeben.'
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
     * Kopiert deutsche Beitragsinhalte serverseitig in die englischen Felder.
     *
     * Layout- und Medienreferenzen bleiben erhalten; nur Editor.js-Block-IDs werden
     * entfernt, damit die kopierte EN-Fassung eigene Block-IDs erzeugen kann.
     *
     * Gibt es eine Arbeitsfassung, wird darin kopiert; sonst verschwände das Ergebnis hinter ihr (4.5.0).
     *
     * @param array<string, mixed>|null $post Editorformular (4.5.0): Die Kopie ersetzt nur Texte, die es gezeigt hat
     * @param bool $keepExcerpt einen vorhandenen englischen Auszug stehen lassen (4.5.0), für „Übersetzung anlegen“ aus der Übersicht
     */
    public function copyGermanToEnglish(int $id, int $userId = 0, ?array $post = null, bool $keepExcerpt = false): array
    {
        $direct = fn (): array => $this->lockedEnglish($id, null, $userId, $keepExcerpt);
        $stored = FieldGuard::restrictedActor($userId, 'post') !== null && $this->canAccessPost($id) ? $this->storedRow($id) : [];
        $refused = $stored !== [] ? $this->fieldGuard($stored, $userId)?->copyRefusal(['title_en', 'content_en', ...($keepExcerpt ? [] : ['excerpt_en'])]) : null;
        if ($refused !== null) {
            return $refused + ['id' => $id];
        }

        return $id > 0 && $this->canAccessPost($id)
            ? (new DraftEditor())->replace(new DraftKey('post', $id), $post, fn (array $source): ?array => $this->englishTexts($source, $keepExcerpt), $userId, $direct) + ['id' => $id]
            : $direct();
    }

    /**
     * Übersetzte Texte in die englischen Felder schreiben (XLIFF-Austausch, 4.4.2). Status, Adressen und Termine bleiben.
     *
     * @param array{title: string, content: string, excerpt: string} $texts bereinigter Inhalt
     */
    public function saveEnglishTexts(int $id, array $texts, int $userId = 0): array
    {
        return $this->lockedEnglish($id, $texts, $userId);
    }

    /**
     * @param array<string, mixed> $source deutsche Texte
     * @param bool $keepExcerpt vorhandener englischer Auszug bleibt
     * @return array{title_en: string, content_en: string, excerpt_en: string}|null null ohne Text
     */
    private function englishTexts(array $source, bool $keepExcerpt = false): ?array
    {
        $title = $this->sanitizePlainText((string) ($source['title'] ?? ''), 255);
        $content = (string) ($source['content'] ?? '');
        $excerpt = $this->sanitizePlainText((string) ($source['excerpt'] ?? ''), 2000);
        $english = trim((string) ($source[DraftFields::english('excerpt')] ?? ''));

        return $title === '' && trim($content) === '' && $excerpt === '' ? null : [
            'title_en' => $title,
            'content_en' => $this->prepareEditorContentForLanguageCopy($content),
            'excerpt_en' => $keepExcerpt && $english !== '' ? $english : $excerpt,
        ];
    }

    /** @param array{title: string, content: string, excerpt: string}|null $texts wie bei `writeEnglish()` */
    private function lockedEnglish(int $id, ?array $texts, int $userId, bool $keepExcerpt = false): array
    {
        return ApprovalRunService::exclusive([['type' => 'post', 'id' => $id]], fn (): array => $this->writeEnglish($id, $texts, $userId, $keepExcerpt));
    }

    /** @param array{title: string, content: string, excerpt: string}|null $texts null = deutsche Fassung kopieren */
    private function writeEnglish(int $id, ?array $texts, int $userId, bool $keepExcerpt = false): array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige Beitrags-ID.'];
        }
        // SEC-410-27: wie Speichern, Autosave und Wiederherstellen nur für eigene Beiträge (ohne edit_all_posts).
        if (!$this->canAccessPost($id)) {
            return ['success' => false, 'error' => 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
        }

        if ($this->isPostTrashed($id)) {
            return ['success' => false, 'error' => TrashSupport::t('trash.edit.blocked')];
        }

        try {
            $revisionService = PostRevisionService::getInstance();
            $currentPost = $revisionService->buildSnapshotFromPost($id) ?? [];
            if ($currentPost === []) {
                return ['success' => false, 'error' => 'Der Beitrag wurde nicht gefunden.'];
            }

            $newData = $this->englishTexts($texts ?? $currentPost, $keepExcerpt);
            if ($newData === null) {
                return ['success' => false, 'error' => 'Der deutsche Beitrag enthält keinen kopierbaren Inhalt.'];
            }
            $guard = FieldGuard::restrictedActor($userId, 'post') !== null ? $this->fieldGuard($this->storedRow($id), $userId) : null;
            if ($guard !== null) {
                // 4.6.1: Gesperrte englische Felder behalten ihren Wert.
                $newData = $guard->keepLockedFields($newData, $currentPost);
            }
            if (ContentDraftService::getInstance()->isHeld(new DraftKey('post', $id), $userId, locale: 'en')) {
                return ContentDraftService::getInstance()->hold(new DraftKey('post', $id), $newData, $userId, 'en');
            }

            $refused = BlockRules::inUse((string) $currentPost['content_en'])
                ? BlockRules::refusal(RightsSubject::ofRow('post', ['id' => $id] + $currentPost), ContentStatus::isPublishing((string) $currentPost['status']), $currentPost, ['content_en' => (string) $newData['content_en']], $userId)
                : null;
            if ($refused !== null) {
                return $refused;
            }
            $comparisonPayload = array_merge($currentPost, $newData);
            if (
                $this->hasTrackedPostRevisionChanges($currentPost, $comparisonPayload)
                // Auch wenn es schon Revisionen gibt: Den letzten Autosave eines Entwurfs enthält oft keine davon.
                && !$revisionService->captureBaseline($id, $currentPost, false)
            ) {
                return ['success' => false, 'error' => 'Beitragsrevision konnte vor dem Kopieren nicht gesichert werden.'];
            }

            $this->db->execute(
                "UPDATE {$this->prefix}posts
                 SET title_en = ?, content_en = ?, excerpt_en = ?, updated_at = NOW()
                 WHERE id = ?",
                [
                    (string) $newData['title_en'],
                    (string) $newData['content_en'],
                    (string) $newData['excerpt_en'],
                    $id,
                ]
            );

            Hooks::doAction('cms_after_post_copy_de_to_en', $id, $newData, $userId);
            $revision = $this->recordPostRevision($id, PostRevisionService::TYPE_MANUAL, $userId);
            $this->clearContentCacheIfEnabled('post_copy_de_to_en', $id);
            AuditLogger::instance()->log(
                AuditLogger::CAT_CONTENT,
                $texts !== null ? 'posts.english_texts' : 'posts.copy_de_to_en',
                $texts !== null ? 'Englische Beitragsinhalte aus einer Übersetzung gespeichert.' : 'Deutsche Beitragsinhalte nach EN kopiert.',
                'posts',
                $id,
                ['post_id' => $id, 'user_id' => $userId],
                'info'
            );
            ApprovalRunService::getInstance()->afterEdit(ContentWorkflow::TYPE_POST, $id, $userId);

            return ['success' => true, 'id' => $id, 'message' => $this->appendRevisionWarning($texts !== null ? 'Englische Beitragsinhalte gespeichert.' : 'Deutsche Beitragsinhalte wurden serverseitig nach EN kopiert.', $revision)];
        } catch (\Throwable $e) {
            return $this->failResult('posts.copy_de_to_en.failed', 'Englische Beitragsinhalte konnten nicht gespeichert werden.', $e, ['post_id' => $id, 'user_id' => $userId]);
        }
    }

    /**
     * „Löschen“ verschiebt Beiträge in den Papierkorb (endgültig löschen: `deletePermanently()`).
     */
    public function delete(int $id): array
    {
        return $this->trash($id);
    }

    public function trash(int $id): array
    {
        $guard = $this->guardTrashTarget($id, ContentRights::TRASH);
        if ($guard !== null) {
            return $guard;
        }

        return $this->trashActions()->trash([$id], $this->currentUserId());
    }

    public function restore(int $id): array
    {
        $guard = $this->guardTrashTarget($id, ContentRights::TRASH);
        if ($guard !== null) {
            return $guard;
        }

        return $this->trashActions()->restore([$id], $this->currentUserId());
    }

    public function deletePermanently(int $id, bool $confirmed = false): array
    {
        $guard = $this->guardTrashTarget($id, ContentRights::DELETE);
        if ($guard !== null) {
            return $guard;
        }

        return $this->trashActions()->delete([$id], $this->currentUserId(), $confirmed);
    }

    /**
     * Leert den Papierkorb (Autoren mit `edit_own_posts`: nur eigene Beiträge), höchstens
     * `TrashService::EMPTY_BATCH_LIMIT` Einträge je Aufruf.
     */
    public function emptyTrash(bool $confirmed = false): array
    {
        try {
            $ids = $this->getTrashedPostIds(TrashService::EMPTY_BATCH_LIMIT);

            return $this->trashActions()->emptyTrash(
                $ids,
                $this->currentUserId(),
                $confirmed,
                fn (): int => count($this->getTrashedPostIds(TrashService::EMPTY_BATCH_LIMIT + 1)),
                $this->canManageAllPosts() ? 'all' : 'own'
            );
        } catch (\Throwable $e) {
            return $this->failResult('posts.trash.empty_failed', TrashSupport::t('trash.error.failed'), $e);
        }
    }

    private function trashProvider(): PostTrashProvider
    {
        return $this->trashProvider ??= new PostTrashProvider($this->db);
    }

    private function trashActions(): TrashListActions
    {
        return new TrashListActions($this->trashProvider(), 'posts');
    }

    private function guardTrashTarget(int $id, string $action): ?array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige Beitrags-ID.'];
        }

        if (!$this->postExists($id)) {
            return ['success' => false, 'error' => 'Beitrag wurde nicht gefunden oder bereits gelöscht.'];
        }

        if (!$this->canAccessPost($id, $action)) {
            // Mit Bereichsregeln sagt die Antwort nicht, ob es den Beitrag gibt.
            return ['success' => false, 'error' => ContentRights::restricts(RightsActor::current(), 'post') ? 'Beitrag wurde nicht gefunden oder bereits gelöscht.' : 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
        }

        return null;
    }

    private function isPostTrashed(int $id): bool
    {
        return $id > 0 && $this->trashProvider()->isTrashed($id);
    }

    /**
     * @return list<int>
     */
    private function getTrashedPostIds(int $limit): array
    {
        $where = ["p.status = 'trash'"];
        $params = [];
        $this->addOwnershipFilter($where, $params, action: ContentRights::DELETE);
        $params[] = max(1, $limit);

        return array_values(array_map('intval', $this->db->get_col(
            "SELECT p.id FROM {$this->prefix}posts p WHERE " . implode(' AND ', $where) . ' ORDER BY p.trashed_at ASC, p.id ASC LIMIT ?',
            $params
        ) ?: []));
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private function withoutTrashedPosts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return array_values(array_map('intval', $this->db->get_col(
            "SELECT id FROM {$this->prefix}posts WHERE id IN ({$placeholders}) AND status <> 'trash'",
            $ids
        ) ?: []));
    }

    /**
     * @param list<int> $ids
     * @return list<int> IDs, deren Status vom Zielstatus abweicht
     */
    private function postIdsWithOtherStatus(array $ids, string $status): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return array_values(array_map('intval', $this->db->get_col(
            "SELECT id FROM {$this->prefix}posts WHERE id IN ({$placeholders}) AND NOT (status <=> ?)",
            array_merge($ids, [$status])
        ) ?: []));
    }

    /**
     * Folgeaktionen eines Statuswechsels per Sammelaktion wie beim Einzelspeichern: Suchindex, Sitemaps, Feed und
     * IndexNow hängen an cms_after_post_save, die Übersicht „Letzte Änderungen“ an der Revision.
     *
     * @param list<int> $ids Nur Beiträge, deren Status sich tatsächlich geändert hat
     */
    private function afterBulkStatusChange(array $ids, string $status, string $bulkAction): void
    {
        $userId = $this->currentUserId();
        foreach ($ids as $id) {
            try {
                Hooks::doAction('cms_after_post_save', (int) $id, ['status' => $status, 'bulk_action' => $bulkAction], []);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('admin.posts')->warning('Folgeaktionen nach Sammelaktion fehlgeschlagen.', [
                    'post_id' => (int) $id,
                    'bulk_action' => $bulkAction,
                    'exception' => $e->getMessage(),
                ]);
            }
            $this->recordPostRevision((int) $id, PostRevisionService::TYPE_MANUAL, $userId);
        }
    }

    /**
     * Freigeben/Zurückgeben/Kommentieren aus Editor oder Liste.
     *
     * @param string $baseVersion Stand, den die prüfende Person geöffnet hat (4.4.6); leer = ohne Prüfung
     * @param string $approvalVersion dasselbe für Freigabestufen (4.5.1), dort Pflicht
     * @return array<string, mixed>
     */
    public function workflowAction(string $action, int $id, string $comment, string $baseVersion = '', string $approvalVersion = ''): array
    {
        if ($id <= 0 || !$this->canAccessPost($id)) {
            return ['success' => false, 'error' => 'Sie dürfen diesen Beitrag nicht bearbeiten.'];
        }

        return !in_array($action, self::APPROVING_ACTIONS, true) ? $this->runWorkflowAction($action, $id, $comment) : EditVersionGuard::ifUnchanged(
            ContentWorkflow::TYPE_POST . $id,
            $baseVersion,
            // Wartet der Beitrag nicht mehr auf eine Prüfung, meldet das approve().
            static fn (): string => (ContentWorkflow::instance()->statusMap(ContentWorkflow::TYPE_POST, [$id])[$id] ?? '') === ContentStatus::PENDING
                ? ReusableBlockService::getInstance()->reviewVersion(EditLockService::getInstance()->version(EditLockService::TYPE_POST, $id), 'post', $id) : '',
            fn (): array => $this->runWorkflowAction($action, $id, $comment, $approvalVersion)
        );
    }

    /** @return array<string, mixed> */
    private function runWorkflowAction(string $action, int $id, string $comment, string $approvalVersion = ''): array
    {
        $workflow = ContentWorkflow::instance();
        $userId = $this->currentUserId();
        // FUN-410-03: Die Freigabe veröffentlicht – dieselbe Checkliste wie beim Speichern und in der Sammelaktion.
        if (in_array($action, self::APPROVING_ACTIONS, true)) {
            // Der Editor zeigt die Arbeitsfassung, freigegeben würde die gespeicherte (4.5.0).
            if (ContentDraftService::getInstance()->find(new DraftKey('post', $id)) !== null) {
                return ['success' => false, 'error' => ContentDraftService::text('approve_blocked')];
            }
            [, $skipped] = $this->partitionPostsByPublishChecklist([$id]);
            if ($skipped !== []) {
                return ['success' => false, 'error' => 'Freigabe nicht möglich: Die Veröffentlichungs-Checkliste ist nicht erfüllt (Beitragsbild, Meta-Beschreibung, Kategorie, Pflichtfelder).'];
            }
        }
        $result = match ($action) {
            'approve' => $workflow->approve(ContentWorkflow::TYPE_POST, $id, $userId, $comment, null, $approvalVersion),
            'emergency' => ApprovalRunService::getInstance()->emergency(ContentWorkflow::TYPE_POST, $id, $userId, $approvalVersion, $comment),
            'publish' => ApprovalRunService::getInstance()->publishApproved(ContentWorkflow::TYPE_POST, $id, $userId, $approvalVersion),
            'return' => $workflow->returnToAuthor(ContentWorkflow::TYPE_POST, $id, $userId, $comment),
            'submit' => $workflow->submit(ContentWorkflow::TYPE_POST, $id, $userId, $comment),
            'comment' => $workflow->addComment(ContentWorkflow::TYPE_POST, $id, $userId, $comment),
            'preview_link' => $workflow->createPreviewLink(ContentWorkflow::TYPE_POST, $id, $userId),
            'preview_revoke' => ['success' => true, 'message' => $workflow->revokePreviewLinks(ContentWorkflow::TYPE_POST, $id, $userId) . ' Vorschau-Link(s) widerrufen.'],
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
        if (!empty($result['success']) && ($result['published'] ?? true) && in_array($action, [...self::APPROVING_ACTIONS, 'return', 'submit'], true)) {
            if ($action !== 'submit') {
                $this->recordPostRevision($id, PostRevisionService::TYPE_MANUAL, $userId);
            }
            $this->clearContentCacheIfEnabled('post_workflow_' . $action, $id);
            AuditLogger::instance()->log(
                AuditLogger::CAT_CONTENT,
                'post.workflow.' . $action,
                sprintf('Beitrag #%d: %s', $id, ContentWorkflow::actionLabel(match ($action) {
                    'approve', 'publish' => ContentWorkflow::ACTION_APPROVED,
                    'emergency' => ContentWorkflow::ACTION_EMERGENCY,
                    'return' => ContentWorkflow::ACTION_RETURNED,
                    default => ContentWorkflow::ACTION_SUBMITTED,
                })),
                'posts',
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
     * Bulk-Aktion
     */
    public function bulkAction(string $action, array $ids, array $payload = []): array
    {
        $action = $this->normalizeBulkAction($action);

        if (empty($ids)) {
            return ['success' => false, 'error' => 'Keine Einträge ausgewählt.'];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['success' => false, 'error' => 'Keine gültigen Beitrags-IDs ausgewählt.'];
        }

        // 4.6.1: Mit Bereichsregeln überspringt die Aktion, was die Rolle so nicht ändern darf.
        $allowed = BulkRights::allowed('post', $action, $ids);
        if ($allowed !== null && count($allowed) < count($ids)) {
            return BulkRights::withSkipped($allowed !== [] ? $this->bulkAction($action, $allowed, $payload) : null, count($ids) - count($allowed));
        }

        $existingIds = $this->getExistingPostIds($ids);
        if ($existingIds === []) {
            return ['success' => false, 'error' => 'Die ausgewählten Beiträge existieren nicht mehr. Bitte Liste neu laden.'];
        }

        if (count($existingIds) !== count($ids)) {
            return ['success' => false, 'error' => 'Mindestens ein ausgewählter Beitrag existiert nicht mehr. Bitte Liste neu laden und Aktion erneut ausführen.'];
        }

        if (!$this->canManageAllPosts()) {
            $ownedIds = $this->getExistingPostIds($existingIds, $this->currentUserId());
            if (count($ownedIds) !== count($existingIds)) {
                return ['success' => false, 'error' => 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
            }
            $existingIds = $ownedIds;
        }

        $ids = $existingIds;
        if ($action === 'set_access') {
            // Die Regel gehört nicht zur Arbeitsfassung; wer lockern darf, prüft AccessChange je Beitrag (4.6.1).
            $rule = AccessSummary::parse($payload[AccessEditor::FIELD] ?? null);

            return $rule === false ? ['success' => false, 'error' => AccessText::get('bulk.choose')] : AccessChange::assignMany('post', $ids, $rule, $this->currentUserId());
        }

        return ApprovalRunService::exclusive(
            array_map(static fn (int $id): array => ['type' => 'post', 'id' => $id], $ids),
            fn (): array => $this->runBulkAction($action, $ids, $payload)
        );
    }

    /**
     * Kategoriewechsel in der Sammelaktion für Rollen mit Bereichsregeln (4.6.1): Das Ziel muss im Bereich liegen, Zusatzkategorien
     * außerhalb bleiben am Beitrag.
     *
     * @param list<int> $ids
     * @param list<int> $selected erste = Hauptkategorie; leer = Kategorien entfernen
     * @return array{array<string, mixed>|null, array<int, list<int>>, string} Ablehnung, Kategorien je Beitrag, Hinweis
     */
    private function bulkCategories(array $ids, array $selected): array
    {
        $userId = $this->currentUserId();
        $kept = [];
        $note = '';
        foreach (FieldGuard::restrictedActor($userId, 'post') !== null ? $ids : [] as $id) {
            $subject = RightsSubject::load('post', $id);
            $guard = $subject !== null ? FieldGuard::of($userId, $subject) : null;
            if ($guard === null) {
                continue;
            }
            $refused = FieldGuard::targetRefusal($userId, 'post', $subject->authorId, (int) $subject->categoryId, $selected[0] ?? 0, $subject->status);
            if ($refused !== null) {
                return [$refused, [], ''];
            }
            $kept[$id] = $guard->categories($selected, $this->getPostCategoryIds($id, 0), $selected[0] ?? 0, (int) $subject->categoryId);
            $note = $note ?: $guard->notice();
        }

        return [null, $kept, $note !== '' ? ' ' . $note : ''];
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

        // Beiträge im Papierkorb bleiben von Status-, Kategorie- und Autorenaktionen unberührt.
        $ids = $this->withoutTrashedPosts($ids);
        if ($ids === []) {
            return ['success' => false, 'error' => TrashSupport::t('trash.list.error.is_trashed')];
        }

        // Freigabepflicht (4.5.0): Diese Aktionen kennen keine Arbeitsfassung. Veröffentlichtes, das dieses Konto nicht freigeben darf, bleibt.
        $held = $action !== 'publish' ? PublishGate::instance()->heldIds(ContentWorkflow::TYPE_POST, $ids) : [];
        if ($held !== []) {
            return $this->bulkWithout($held, $action, $ids, $payload, ContentDraftService::heldNote(count($held)));
        }

        $inRelease = $action === 'publish' ? array_keys(ReleaseService::getInstance()->holdingMany(ContentWorkflow::TYPE_POST, $ids)) : [];
        if ($inRelease !== []) {
            return $this->bulkWithout($inRelease, $action, $ids, $payload, ReleaseService::heldNote(count($inRelease)));
        }

        $changed = $action === 'publish' ? ContentWorkflow::instance()->withChangedTemplates(ContentWorkflow::TYPE_POST, $ids, $this->currentUserId()) : [];
        if ($changed !== []) {
            return $this->bulkWithout($changed, $action, $ids, $payload, ContentDraftService::text(count($changed) === 1 ? 'bulk_template_one' : 'bulk_template_many', count($changed)));
        }

        // Zugriffsregeln (4.6.1): Ein Wechsel der Hauptkategorie, der lockert, verlangt dasselbe wie Veröffentlichen.
        $category = match ($action) {
            'set_category' => (int) ($this->normalizeSelectedCategoryIds((int) ($payload['bulk_category_id'] ?? 0), $payload['bulk_category_ids'] ?? [])[0] ?? 0),
            'clear_category' => 0,
            default => null,
        };
        $closed = $category === null || ($action === 'set_category' && $category === 0) ? [] : AccessChange::heldByCategory($this->currentUserId(), 'post', $ids, $category);
        if ($closed !== []) {
            return $this->bulkWithout($closed, $action, $ids, $payload, AccessChange::skippedNote(count($closed)));
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        try {
            switch ($action) {
                case 'publish':
                    // Vier-Augen-Prinzip: Beiträge, die dieses Konto nicht freigeben darf, werden eingereicht statt veröffentlicht.
                    $workflow = ContentWorkflow::instance();
                    $workflowUserId = $this->currentUserId();
                    [$ids, $submitIds] = $workflow->partitionByPublishRight(ContentWorkflow::TYPE_POST, $ids, $workflowUserId);
                    $submittedCount = $workflow->submitMany(ContentWorkflow::TYPE_POST, $submitIds, $workflowUserId, $notSubmitted);
                    $submitNote = ContentWorkflow::incompleteNote($notSubmitted);
                    if ($ids === [] && ApprovalStages::isActive(ContentWorkflow::TYPE_POST)) {
                        return $submittedCount > 0
                            ? ['success' => true, 'message' => ApprovalStages::text('bulk_submitted', $submittedCount) . $submitNote]
                            : ['success' => false, 'error' => ApprovalStages::text('bulk_none') . $submitNote];
                    }
                    if ($ids === []) {
                        return $submittedCount > 0
                            ? ['success' => true, 'message' => $submittedCount . ' Beitrag/Beiträge zur Prüfung eingereicht – eine zweite Person muss freigeben.' . $submitNote]
                            : ['success' => false, 'error' => $submitNote !== '' ? 'Keine Beiträge eingereicht.' . $submitNote : 'Keine Beiträge veröffentlicht – Ihnen fehlt für die Auswahl das Freigaberecht.'];
                    }

                    // Veröffentlichungs-Checkliste wie im Editor: Entwürfe/private Beiträge ohne Beitragsbild,
                    // passende Meta-Beschreibung oder Kategorie bleiben unverändert.
                    [$publishIds, $skippedTitles] = $this->partitionPostsByPublishChecklist($ids);
                    if ($publishIds === []) {
                        return [
                            'success' => false,
                            'error' => 'Keine Beiträge veröffentlicht – die Veröffentlichungs-Checkliste ist unvollständig (Beitragsbild, Meta-Beschreibung mit 120–160 Zeichen, Kategorie, Pflichtfelder): ' . $this->formatTitleList($skippedTitles) . '.' . $submitNote,
                        ];
                    }

                    $expiredTitles = ContentExpiryService::instance()->expiredBeforePublish(ContentWorkflow::TYPE_POST, $publishIds);
                    $publishIds = array_values(array_diff($publishIds, array_keys($expiredTitles)));
                    $expiredNote = $expiredTitles !== [] ? ' Nicht veröffentlicht, weil das Ablaufdatum schon vorbei ist: ' . $this->formatTitleList(array_values($expiredTitles)) . '.' : '';
                    if ($publishIds === []) {
                        return ['success' => false, 'error' => 'Keine Beiträge veröffentlicht.' . $expiredNote
                            . ($skippedTitles !== [] ? ' Checkliste unvollständig: ' . $this->formatTitleList($skippedTitles) . '.' : '') . $submitNote];
                    }

                    $publishPlaceholders = implode(',', array_fill(0, count($publishIds), '?'));
                    $changedIds = $this->postIdsWithOtherStatus($publishIds, 'published');
                    $previousStatuses = $workflow->statusMap(ContentWorkflow::TYPE_POST, $changedIds);
                    $this->db->execute("UPDATE {$this->prefix}posts SET updated_at = IF(status <=> 'published', updated_at, NOW()), status = 'published', published_at = COALESCE(published_at, NOW()) WHERE id IN ({$publishPlaceholders})", $publishIds);
                    $this->afterBulkStatusChange($changedIds, 'published', 'publish');
                    $workflow->recordBulkTransitions(ContentWorkflow::TYPE_POST, $previousStatuses, 'published', $workflowUserId);
                    $this->clearContentCacheIfEnabled('post_bulk_publish', (int) $publishIds[0]);
                    $scheduled = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}posts WHERE id IN ({$publishPlaceholders}) AND published_at > NOW()", $publishIds);
                    $message = (count($publishIds) - $scheduled) . ' Beitrag/Beiträge veröffentlicht.'
                        . ($scheduled > 0 ? ' ' . $scheduled . ' geplant: Sie erscheinen zum eingestellten Termin.' : '');
                    if ($skippedTitles !== []) {
                        $message .= ' Nicht veröffentlicht, weil die Checkliste unvollständig ist: ' . $this->formatTitleList($skippedTitles) . '.';
                    }
                    if ($submittedCount > 0) {
                        $message .= ' ' . $submittedCount . ' weitere(r) zur Prüfung eingereicht.';
                    }

                    return ['success' => true, 'message' => $message . $expiredNote . $submitNote];

                case 'draft':
                    $changedIds = $this->postIdsWithOtherStatus($ids, 'draft');
                    $previousStatuses = ContentWorkflow::instance()->statusMap(ContentWorkflow::TYPE_POST, $changedIds);
                    $this->db->execute("UPDATE {$this->prefix}posts SET updated_at = IF(status <=> 'draft', updated_at, NOW()), status = 'draft' WHERE id IN ({$placeholders})", $ids);
                    $this->afterBulkStatusChange($changedIds, 'draft', 'draft');
                    ContentWorkflow::instance()->recordBulkTransitions(ContentWorkflow::TYPE_POST, $previousStatuses, 'draft', $this->currentUserId());
                    $this->clearContentCacheIfEnabled('post_bulk_draft', (int) $ids[0]);
                    return ['success' => true, 'message' => count($ids) . ' Beitrag/Beiträge als Entwurf gesetzt.'];

                case 'set_category':
                    $selectedCategoryIds = $this->normalizeSelectedCategoryIds(
                        (int) ($payload['bulk_category_id'] ?? 0),
                        $payload['bulk_category_ids'] ?? []
                    );
                    if ($selectedCategoryIds === []) {
                        return ['success' => false, 'error' => 'Bitte mindestens eine Kategorie für die Bulk-Aktion auswählen.'];
                    }
                    [$refused, $kept, $keptNote] = $this->bulkCategories($ids, $selectedCategoryIds);
                    if ($refused !== null) {
                        return $refused;
                    }

                    $params = array_merge([(int) ($selectedCategoryIds[0] ?? 0)], $ids);
                    Transaction::run($this->db, function () use ($params, $placeholders, $ids, $selectedCategoryIds, $kept): void {
                        $this->db->execute(
                            "UPDATE {$this->prefix}posts SET updated_at = IF(category_id <=> ?, updated_at, NOW()), category_id = ? WHERE id IN ({$placeholders})",
                            array_merge([$params[0]], $params)
                        );
                        foreach ($ids as $postId) {
                            $this->syncPostCategories((int) $postId, $kept[$postId] ?? $selectedCategoryIds);
                        }
                    });

                    $this->afterBulkEdit($ids);
                    $this->clearContentCacheIfEnabled('post_bulk_set_category', (int) $ids[0]);

                    return ['success' => true, 'message' => count($ids) . ' Beitrag/Beiträge den gewählten Kategorien zugewiesen.' . $keptNote];

                case 'clear_category':
                    [$refused, $kept, $keptNote] = $this->bulkCategories($ids, []);
                    if ($refused !== null) {
                        return $refused;
                    }
                    Transaction::run($this->db, function () use ($placeholders, $ids, $kept): void {
                        $this->db->execute("UPDATE {$this->prefix}posts SET updated_at = IF(category_id IS NULL, updated_at, NOW()), category_id = NULL WHERE id IN ({$placeholders})", $ids);
                        foreach ($ids as $postId) {
                            $this->syncPostCategories((int) $postId, $kept[$postId] ?? []);
                        }
                    });
                    $this->afterBulkEdit($ids);
                    $this->clearContentCacheIfEnabled('post_bulk_clear_category', (int) $ids[0]);
                    return ['success' => true, 'message' => count($ids) . ' Beitrag/Beiträge aus der Kategorie entfernt.' . $keptNote];

                case 'set_author_display_name':
                    $authorDisplayName = $this->sanitizeAuthorDisplayName((string) ($payload['bulk_author_display_name'] ?? ''));
                    if ($authorDisplayName === '') {
                        return ['success' => false, 'error' => 'Bitte einen Anzeigenamen für die Bulk-Aktion angeben.'];
                    }

                    $params = array_merge([$authorDisplayName], $ids);
                    $this->db->execute(
                        "UPDATE {$this->prefix}posts SET updated_at = IF(author_display_name <=> ?, updated_at, NOW()), author_display_name = ? WHERE id IN ({$placeholders})",
                        array_merge([$params[0]], $params)
                    );

                    $this->afterBulkEdit($ids);
                    $this->clearContentCacheIfEnabled('post_bulk_set_author_display_name', (int) $ids[0]);

                    return ['success' => true, 'message' => count($ids) . ' Beitrag/Beiträge mit neuem Autoren-Anzeigenamen aktualisiert.'];

                case 'clear_author_display_name':
                    $this->db->execute("UPDATE {$this->prefix}posts SET updated_at = IF(author_display_name IS NULL, updated_at, NOW()), author_display_name = NULL WHERE id IN ({$placeholders})", $ids);
                    $this->afterBulkEdit($ids);
                    $this->clearContentCacheIfEnabled('post_bulk_clear_author_display_name', (int) $ids[0]);
                    return ['success' => true, 'message' => count($ids) . ' Beitrag/Beiträge auf den normalen 365CMS-Anzeigenamen zurückgesetzt.'];

                default:
                    return ['success' => false, 'error' => 'Unbekannte Aktion.'];
            }
        } catch (\Throwable $e) {
            return $this->failResult(
                'posts.bulk.failed',
                'Bulk-Aktion für Beiträge fehlgeschlagen.',
                $e,
                ['bulk_action' => $action, 'post_ids' => $ids]
            );
        }
    }

    /**
     * Kategorie speichern
     */
    public function saveCategory(array $post): array
    {
        $id   = (int)($post['cat_id'] ?? 0);
        $name = $this->sanitizePlainText((string)($post['cat_name'] ?? ''), 100);
        $slug = $this->normalizeSlug((string)($post['cat_slug'] ?? ''), 100);
        $slugEn = $this->normalizeSlug((string)($post['cat_slug_en'] ?? ''), 100);
        $description = $this->sanitizePlainText((string)($post['cat_description'] ?? ''), 2000);
        $parentId = (int) ($post['parent_id'] ?? 0);
        $replacementCategoryId = (int) ($post['replacement_category_id'] ?? 0);

        if ($name === '') {
            return ['success' => false, 'error' => 'Kategoriename darf nicht leer sein.'];
        }
        if ($slug === '') {
            $slug = $this->normalizeSlug($this->generateSlug($name), 100);
        }

        if ($slug === '') {
            return ['success' => false, 'error' => 'Bitte einen gültigen Kategorie-Slug angeben.'];
        }

        if ($slugEn === $slug) {
            $slugEn = '';
        }

        if ($id > 0 && !$this->categoryExists($id)) {
            return ['success' => false, 'error' => 'Die zu bearbeitende Kategorie existiert nicht mehr.'];
        }

        $previousSlug = $id > 0 ? $this->getCurrentCategorySlug($id) : '';
        $previousSlugEn = $id > 0 ? $this->getCurrentCategorySlugEn($id) : '';

        if ($this->isCategorySlugTaken($slug, $id)) {
            return ['success' => false, 'error' => 'Dieser Kategorie-Slug ist bereits vergeben.'];
        }

        if ($slugEn !== '' && $this->isCategorySlugTaken($slugEn, $id)) {
            return ['success' => false, 'error' => 'Dieser englische Kategorie-Slug ist bereits vergeben.'];
        }

        if ($parentId > 0 && !$this->categoryExists($parentId)) {
            return ['success' => false, 'error' => 'Die gewählte Elternkategorie existiert nicht.'];
        }

        if ($id > 0 && $parentId === $id) {
            return ['success' => false, 'error' => 'Eine Kategorie kann nicht ihr eigenes Elternteil sein.'];
        }

        if ($id > 0 && $parentId > 0 && $this->isCategoryDescendant($parentId, $id)) {
            return ['success' => false, 'error' => 'Die gewählte Elternkategorie liegt bereits unterhalb dieser Kategorie.'];
        }

        if ($replacementCategoryId > 0) {
            if ($replacementCategoryId === $id) {
                return ['success' => false, 'error' => 'Die Ersatzkategorie darf nicht identisch mit der aktuellen Kategorie sein.'];
            }

            if (!$this->categoryExists($replacementCategoryId)) {
                return ['success' => false, 'error' => 'Die gewählte Ersatzkategorie existiert nicht.'];
            }
        }

        try {
            if ($id > 0) {
                $this->db->execute(
                    "UPDATE {$this->prefix}post_categories SET name = ?, slug = ?, slug_en = ?, description = ?, parent_id = ?, replacement_category_id = ? WHERE id = ?",
                    [$name, $slug, $slugEn !== '' ? $slugEn : null, $description !== '' ? $description : null, $parentId > 0 ? $parentId : null, $replacementCategoryId > 0 ? $replacementCategoryId : null, $id]
                );
                $redirectDetails = $this->createLocalizedTaxonomyArchiveRedirects('category', $previousSlug, $slug, $previousSlugEn, $slugEn);
                $this->clearContentCacheIfEnabled('post_category_update', $id);
                \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_term_save', 'category', $id);

                return [
                    'success' => true,
                    'message' => $redirectDetails !== [] ? 'Kategorie aktualisiert. Archiv-Weiterleitungen wurden geprüft.' : 'Kategorie aktualisiert.',
                    'details' => $redirectDetails,
                ];
            } else {
                $this->db->execute(
                    "INSERT INTO {$this->prefix}post_categories (name, slug, slug_en, description, parent_id, replacement_category_id) VALUES (?, ?, ?, ?, ?, ?)",
                    [$name, $slug, $slugEn !== '' ? $slugEn : null, $description !== '' ? $description : null, $parentId > 0 ? $parentId : null, $replacementCategoryId > 0 ? $replacementCategoryId : null]
                );
                $newId = (int) $this->db->lastInsertId();
                $this->clearContentCacheIfEnabled('post_category_create', $newId);
                \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_term_save', 'category', $newId);

                return ['success' => true, 'message' => 'Kategorie erstellt.'];
            }
        } catch (\Throwable $e) {
            return $this->failResult(
                'posts.category.save.failed',
                'Kategorie konnte nicht gespeichert werden.',
                $e,
                ['category_id' => $id, 'parent_id' => $parentId, 'replacement_category_id' => $replacementCategoryId]
            );
        }
    }

    /**
     * Rückfrage, wenn eine Aktion der Kategorienverwaltung Inhalte mit Zugriffsregel für mehr Personen lesbar macht (4.6.1).
     * Was die Aktion ohnehin ablehnt, fragt nicht erst nach. Ohne Zugriffsregeln keine Abfrage.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null
     */
    public function categoryAccessQuestion(string $action, array $post): ?array
    {
        if (!RuleFlags::hasAccessRules()) {
            return null;
        }
        $id = (int) ($post['cat_id'] ?? 0);
        $parentId = (int) ($post['parent_id'] ?? 0);
        $common = is_scalar($post['bulk_replacement_category_id'] ?? null) ? (int) $post['bulk_replacement_category_id'] : 0;
        $impact = match ($action) {
            'save_category' => $id > 0 && $parentId !== $id && ($parentId === 0 || ($this->categoryExists($parentId) && !$this->isCategoryDescendant($parentId, $id))) ? AccessImpact::ofCategoryParent($id, $parentId) : null,
            'delete_category' => $this->deletionImpact([$id => (int) ($post['replacement_category_id'] ?? 0) ?: $this->getStoredReplacementCategoryId($id)]),
            'delete_categories_with_replacement' => $this->deletionImpact(array_column($this->getCategoriesWithStoredReplacement(), 'replacement_category_id', 'id')),
            'bulk_delete_categories' => $this->deletionImpact(array_map(fn (int $categoryId): int => $common ?: $this->getStoredReplacementCategoryId($categoryId), array_combine($ids = $this->normalizePositiveIds(is_array($post['category_ids'] ?? null) ? $post['category_ids'] : []), $ids))),
            default => null,
        };

        return $impact?->question($post, [
            'action' => '/admin/post-categories',
            'cancel' => '/admin/post-categories',
            'title' => AccessText::get($action === 'save_category' ? 'confirm.category_move' : 'confirm.category_delete'),
            'submit' => AccessText::get($action === 'save_category' ? 'confirm.save' : 'confirm.delete'),
            'active_page' => 'post-categories',
        ]);
    }

    /** @param array<int, int|string> $replacements gelöschte Kategorie => Ersatz */
    private function deletionImpact(array $replacements): ?AccessImpact
    {
        $resolved = [];
        foreach ($replacements as $id => $replacement) {
            // Auch die Ersatzkategorie kann mit gelöscht werden: Die Beiträge landen dann in deren Ersatz.
            for ($target = (int) $replacement, $steps = 0; isset($replacements[$target]) && $steps <= count($replacements); $steps++) {
                $target = (int) $replacements[$target];
            }
            if ($id <= 0 || (($target <= 0 || $target === $id) && $this->countAssignedPostsForCategory($id) > 0)) {
                continue;
            }
            $resolved[$id] = $target;
        }

        return $resolved === [] ? null : AccessImpact::ofCategoryDeletion($resolved);
    }

    /**
     * Kategorie löschen
     */
    public function deleteCategory(int $id, int $replacementId = 0): array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige Kategorie.'];
        }

        if ($replacementId <= 0) {
            $replacementId = $this->getStoredReplacementCategoryId($id);
        }

        return $this->deleteCategoryResolved($id, $replacementId);
    }

    public function deleteCategoriesWithStoredReplacement(): array
    {
        $categories = $this->getCategoriesWithStoredReplacement();
        if ($categories === []) {
            return ['success' => false, 'error' => 'Es sind keine Kategorien mit hinterlegter Ersatzkategorie vorhanden.'];
        }

        $eligible = [];
        $skippedInvalid = [];

        foreach ($categories as $category) {
            $categoryId = (int) ($category['id'] ?? 0);
            $categoryName = trim((string) ($category['name'] ?? 'Kategorie'));
            $replacementId = (int) ($category['replacement_category_id'] ?? 0);

            if ($categoryId <= 0 || $replacementId <= 0 || $replacementId === $categoryId || !$this->categoryExists($replacementId)) {
                $skippedInvalid[] = $categoryName;
                continue;
            }

            $eligible[$categoryId] = [
                'id' => $categoryId,
                'name' => $categoryName,
                'replacement_category_id' => $replacementId,
            ];
        }

        if ($eligible === []) {
            return ['success' => false, 'error' => 'Keine der Kategorien mit hinterlegter Ersatzkategorie ist aktuell löschbar.'];
        }

        $orderedCategories = [];
        $cyclicCategories = [];
        $pending = $eligible;

        while ($pending !== []) {
            $targetedPendingIds = [];
            foreach ($pending as $pendingCategory) {
                $targetId = (int) ($pendingCategory['replacement_category_id'] ?? 0);
                if ($targetId > 0 && isset($pending[$targetId])) {
                    $targetedPendingIds[$targetId] = true;
                }
            }

            $progress = false;
            foreach ($pending as $categoryId => $pendingCategory) {
                if (isset($targetedPendingIds[$categoryId])) {
                    continue;
                }

                $orderedCategories[] = $pendingCategory;
                unset($pending[$categoryId]);
                $progress = true;
            }

            if (!$progress) {
                foreach ($pending as $pendingCategory) {
                    $cyclicCategories[] = trim((string) ($pendingCategory['name'] ?? 'Kategorie'));
                }
                break;
            }
        }

        $deletedNames = [];
        $failedNames = [];

        foreach ($orderedCategories as $category) {
            $categoryId = (int) ($category['id'] ?? 0);
            $categoryName = trim((string) ($category['name'] ?? 'Kategorie'));
            $replacementId = (int) ($category['replacement_category_id'] ?? 0);
            $result = $this->deleteCategoryResolved($categoryId, $replacementId);

            if (!empty($result['success'])) {
                $deletedNames[] = $categoryName;
                continue;
            }

            $failedNames[] = $categoryName;
        }

        if ($deletedNames === []) {
            $details = [];
            if ($cyclicCategories !== []) {
                $details[] = 'Zyklische Ersatzketten: ' . implode(', ', $cyclicCategories) . '.';
            }
            if ($skippedInvalid !== []) {
                $details[] = 'Ungültige Ersatzkategorien: ' . implode(', ', $skippedInvalid) . '.';
            }
            if ($failedNames !== []) {
                $details[] = 'Fehlgeschlagen: ' . implode(', ', $failedNames) . '.';
            }

            return ['success' => false, 'error' => trim('Es konnte keine Kategorie gelöscht werden. ' . implode(' ', $details))];
        }

        $messageParts = [];
        $messageParts[] = count($deletedNames) . ' Kategorie/Kategorien mit Ersatzkategorie wurden gelöscht und automatisch umgestellt.';

        if ($cyclicCategories !== []) {
            $messageParts[] = count($cyclicCategories) . ' wegen zyklischer Ersatzketten übersprungen.';
        }

        if ($skippedInvalid !== []) {
            $messageParts[] = count($skippedInvalid) . ' wegen ungültiger Ersatzkategorie übersprungen.';
        }

        if ($failedNames !== []) {
            $messageParts[] = count($failedNames) . ' konnten nicht gelöscht werden.';
        }

        return ['success' => true, 'message' => implode(' ', $messageParts)];
    }

    /**
     * @param array<int|string,mixed> $categoryIds
     */
    public function bulkDeleteCategories(array $categoryIds, int $replacementId = 0): array
    {
        $requestedIds = $this->normalizePositiveIds($categoryIds);
        if ($requestedIds === []) {
            return ['success' => false, 'error' => 'Bitte mindestens eine Kategorie auswählen.'];
        }

        $existingIds = $this->getExistingCategoryIds($requestedIds);
        if (count($existingIds) !== count($requestedIds)) {
            return ['success' => false, 'error' => 'Mindestens eine ausgewählte Kategorie existiert nicht mehr. Bitte Liste neu laden.'];
        }

        $selectedLookup = array_fill_keys($existingIds, true);
        if ($replacementId > 0) {
            if (isset($selectedLookup[$replacementId])) {
                return ['success' => false, 'error' => 'Die gemeinsame Ersatzkategorie darf nicht selbst gelöscht werden.'];
            }

            if (!$this->categoryExists($replacementId)) {
                return ['success' => false, 'error' => 'Die gemeinsame Ersatzkategorie existiert nicht mehr.'];
            }
        }

        $resolvedReplacements = [];
        foreach ($existingIds as $categoryId) {
            $assignedPostCount = $this->countAssignedPostsForCategory($categoryId);
            if ($assignedPostCount <= 0) {
                $resolvedReplacements[$categoryId] = 0;
                continue;
            }

            $resolvedReplacementId = $replacementId > 0 ? $replacementId : $this->getStoredReplacementCategoryId($categoryId);
            if ($resolvedReplacementId <= 0) {
                return ['success' => false, 'error' => 'Für mindestens eine ausgewählte Kategorie mit Beiträgen fehlt eine gültige Ersatzkategorie. Bitte eine gemeinsame Ersatzkategorie wählen oder je Kategorie eine Ersatzkategorie hinterlegen.'];
            }

            if (isset($selectedLookup[$resolvedReplacementId])) {
                return ['success' => false, 'error' => 'Eine Ersatzkategorie darf nicht Teil der Lösch-Auswahl sein.'];
            }

            if (!$this->categoryExists($resolvedReplacementId)) {
                return ['success' => false, 'error' => 'Mindestens eine hinterlegte Ersatzkategorie existiert nicht mehr. Bitte Liste neu laden.'];
            }

            $resolvedReplacements[$categoryId] = $resolvedReplacementId;
        }

        $pdo = $this->db->getPdo();
        $startedTransaction = !$pdo->inTransaction();

        try {
            if ($startedTransaction) {
                $pdo->beginTransaction();
            }

            foreach ($existingIds as $categoryId) {
                $result = $this->deleteCategoryResolved($categoryId, (int) ($resolvedReplacements[$categoryId] ?? 0), false);
                if (empty($result['success'])) {
                    if ($startedTransaction && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    return ['success' => false, 'error' => (string) ($result['error'] ?? 'Bulk-Löschen der Kategorien fehlgeschlagen.')];
                }
            }

            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->commit();
            }

            if ($existingIds !== []) {
                $this->clearContentCacheIfEnabled('post_category_bulk_delete', (int) $existingIds[0]);
            }
            foreach ($existingIds as $categoryId) {
                \CMS\Services\FeatureHooks\SaveHooks::fire('cms_term_deleted', 'category', (int) $categoryId);
            }

            AuditLogger::instance()->log(
                AuditLogger::CAT_CONTENT,
                'posts.category.bulk_delete',
                count($existingIds) . ' Beitragskategorie(n) per Bulk-Aktion gelöscht.',
                'post_categories',
                null,
                ['category_ids' => $existingIds, 'replacement_category_id' => $replacementId],
                'info'
            );

            return ['success' => true, 'message' => count($existingIds) . ' Kategorie/Kategorien gelöscht.'];
        } catch (\Throwable $e) {
            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return $this->failResult('posts.category.bulk_delete.failed', 'Bulk-Löschen der Kategorien fehlgeschlagen.', $e, ['category_ids' => $existingIds, 'replacement_category_id' => $replacementId]);
        }
    }

    private function deleteCategoryResolved(int $id, int $replacementId = 0, bool $clearCache = true): array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige Kategorie.'];
        }

        if (!$this->categoryExists($id)) {
            return ['success' => false, 'error' => 'Kategorie wurde nicht gefunden oder bereits gelöscht.'];
        }

        $assignedPostCount = $this->countAssignedPostsForCategory($id);

        if ($assignedPostCount > 0) {
            if ($replacementId <= 0) {
                if ($this->countAvailableReplacementCategories($id) <= 0) {
                    return ['success' => false, 'error' => 'Es ist keine Ersatzkategorie verfügbar. Bitte lege zuerst eine weitere Kategorie an, bevor du diese löschst.'];
                }

                return ['success' => false, 'error' => 'Bitte eine neue Kategorie für die betroffenen Beiträge auswählen.'];
            }

            if ($replacementId === $id) {
                return ['success' => false, 'error' => 'Die Ersatzkategorie darf nicht identisch mit der zu löschenden Kategorie sein.'];
            }

            if (!$this->categoryExists($replacementId)) {
                return ['success' => false, 'error' => 'Die gewählte Ersatzkategorie existiert nicht mehr.'];
            }
        }

        try {
            if ($assignedPostCount > 0 && $replacementId > 0) {
                $this->reassignPostsFromDeletedCategory($id, $replacementId);
            } else {
                $this->db->execute("DELETE FROM {$this->prefix}post_category_rel WHERE category_id = ?", [$id]);
                $this->db->execute("UPDATE {$this->prefix}posts SET category_id = NULL, updated_at = updated_at WHERE category_id = ?", [$id]);
            }

            // Seiten ziehen mit um, sonst verlören sie die Zugriffsregel der Kategorie (4.6.1).
            $this->db->execute(
                "UPDATE {$this->prefix}pages SET category_id = ?, updated_at = updated_at WHERE category_id = ?",
                [$replacementId > 0 && $replacementId !== $id && $this->categoryExists($replacementId) ? $replacementId : null, $id]
            );

            $this->db->execute("UPDATE {$this->prefix}post_categories SET parent_id = NULL WHERE parent_id = ?", [$id]);
            $this->db->execute("UPDATE {$this->prefix}post_categories SET replacement_category_id = NULL WHERE replacement_category_id = ?", [$id]);
            // 4.6.1: Eine Regel ohne verbliebene Kategorie deckt danach nichts mehr ab.
            ContentRuleRepository::getInstance()->deleteCategory($id);
            $deleteStatement = $this->db->execute("DELETE FROM {$this->prefix}post_categories WHERE id = ? LIMIT 1", [$id]);
            if (!$deleteStatement instanceof \PDOStatement) {
                return $this->failResult(
                    'posts.category.delete.failed',
                    'Kategorie konnte nicht gelöscht werden.',
                    null,
                    ['category_id' => $id, 'replacement_category_id' => $replacementId, 'db_last_error' => trim((string) $this->db->last_error)]
                );
            }

            if ($deleteStatement->rowCount() < 1) {
                return ['success' => false, 'error' => 'Kategorie wurde nicht gefunden oder bereits gelöscht.'];
            }

            \CMS\Services\Content\Translation\TermTranslationService::getInstance()->delete('category', $id);
            if ($clearCache) {
                $this->clearContentCacheIfEnabled('post_category_delete', $id);
                \CMS\Services\FeatureHooks\SaveHooks::fire('cms_term_deleted', 'category', $id);
            }

            return ['success' => true, 'message' => 'Kategorie gelöscht.'];
        } catch (\Throwable $e) {
            return $this->failResult(
                'posts.category.delete.failed',
                'Kategorie konnte nicht gelöscht werden.',
                $e,
                ['category_id' => $id, 'replacement_category_id' => $replacementId]
            );
        }
    }

    private function countAssignedPostsForCategory(int $categoryId): int
    {
        if ($categoryId <= 0) {
            return 0;
        }

        return (int) ($this->db->get_var(
            "SELECT COUNT(DISTINCT p.id)
             FROM {$this->prefix}posts p
             LEFT JOIN {$this->prefix}post_category_rel pcr ON pcr.post_id = p.id
             WHERE p.category_id = ? OR pcr.category_id = ?",
            [$categoryId, $categoryId]
        ) ?: 0);
    }

    private function getStoredReplacementCategoryId(int $categoryId): int
    {
        if ($categoryId <= 0) {
            return 0;
        }

        $replacementId = (int) ($this->db->get_var(
            "SELECT replacement_category_id FROM {$this->prefix}post_categories WHERE id = ? LIMIT 1",
            [$categoryId]
        ) ?: 0);

        if ($replacementId <= 0 || $replacementId === $categoryId) {
            return 0;
        }

        return $this->categoryExists($replacementId) ? $replacementId : 0;
    }

    /**
     * @return array<int,array{id:int,name:string,replacement_category_id:int}>
     */
    private function getCategoriesWithStoredReplacement(): array
    {
        $rows = $this->db->get_results(
            "SELECT id, name, replacement_category_id
             FROM {$this->prefix}post_categories
             WHERE replacement_category_id IS NOT NULL AND replacement_category_id > 0
             ORDER BY name ASC"
        ) ?: [];

        $categories = [];
        foreach ($rows as $row) {
            $categoryId = (int) ($row->id ?? 0);
            if ($categoryId <= 0) {
                continue;
            }

            $categories[] = [
                'id' => $categoryId,
                'name' => trim((string) ($row->name ?? 'Kategorie')),
                'replacement_category_id' => (int) ($row->replacement_category_id ?? 0),
            ];
        }

        return $categories;
    }

    private function reassignPostsFromDeletedCategory(int $deletedCategoryId, int $replacementCategoryId): void
    {
        $postRows = $this->db->get_results(
            "SELECT DISTINCT p.id, p.category_id
             FROM {$this->prefix}posts p
             LEFT JOIN {$this->prefix}post_category_rel pcr ON pcr.post_id = p.id
             WHERE p.category_id = ? OR pcr.category_id = ?",
            [$deletedCategoryId, $deletedCategoryId]
        ) ?: [];

        foreach ($postRows as $row) {
            $postId = (int) ($row->id ?? 0);
            if ($postId <= 0) {
                continue;
            }

            $categoryIds = $this->getPostCategoryIds($postId);
            $categoryIds = array_values(array_filter(
                $categoryIds,
                static fn(int $categoryId): bool => $categoryId > 0 && $categoryId !== $deletedCategoryId
            ));

            if (!in_array($replacementCategoryId, $categoryIds, true)) {
                $categoryIds[] = $replacementCategoryId;
            }

            $newPrimaryCategoryId = (int) ($row->category_id ?? 0) === $deletedCategoryId
                ? $replacementCategoryId
                : ((int) ($row->category_id ?? 0) > 0 ? (int) $row->category_id : $replacementCategoryId);

            if (!in_array($newPrimaryCategoryId, $categoryIds, true)) {
                array_unshift($categoryIds, $newPrimaryCategoryId);
            }

            $this->db->execute(
                "UPDATE {$this->prefix}posts SET category_id = ?, updated_at = updated_at WHERE id = ?",
                [$newPrimaryCategoryId, $postId]
            );

            $this->syncPostCategories($postId, $categoryIds);
        }

        $this->db->execute("DELETE FROM {$this->prefix}post_category_rel WHERE category_id = ?", [$deletedCategoryId]);
    }

    /**
     * Tag speichern.
     */
    public function saveTag(array $post): array
    {
        $id = (int) ($post['tag_id'] ?? 0);
        $name = $this->sanitizePlainText((string) ($post['tag_name'] ?? ''), 100);
        $slug = $this->normalizeSlug((string) ($post['tag_slug'] ?? ''), 100);
        $slugEn = $this->normalizeSlug((string) ($post['tag_slug_en'] ?? ''), 100);
        $description = $this->sanitizePlainText((string) ($post['tag_description'] ?? ''), 2000);

        if ($name === '') {
            return ['success' => false, 'error' => 'Tag-Name darf nicht leer sein.'];
        }

        $slug = $slug !== '' ? $slug : $this->normalizeSlug($this->generateSlug($name), 100);
        if ($slug === '') {
            return ['success' => false, 'error' => 'Bitte einen gültigen Tag-Slug angeben.'];
        }

        if ($slugEn === $slug) {
            $slugEn = '';
        }

        if ($id > 0 && !$this->tagExists($id)) {
            return ['success' => false, 'error' => 'Der zu bearbeitende Tag existiert nicht mehr.'];
        }

        $previousSlug = $id > 0 ? $this->getCurrentTagSlug($id) : '';
        $previousSlugEn = $id > 0 ? $this->getCurrentTagSlugEn($id) : '';

        if ($this->isTagSlugTaken($slug, $id)) {
            return ['success' => false, 'error' => 'Dieser Tag-Slug ist bereits vergeben.'];
        }

        if ($slugEn !== '' && $this->isTagSlugTaken($slugEn, $id)) {
            return ['success' => false, 'error' => 'Dieser englische Tag-Slug ist bereits vergeben.'];
        }

        try {
            if ($id > 0) {
                $this->db->execute(
                    "UPDATE {$this->prefix}post_tags SET name = ?, slug = ?, slug_en = ?, description = ? WHERE id = ?",
                    [$name, $slug, $slugEn !== '' ? $slugEn : null, $description !== '' ? $description : null, $id]
                );

                $redirectDetails = $this->createLocalizedTaxonomyArchiveRedirects('tag', $previousSlug, $slug, $previousSlugEn, $slugEn);

                $this->clearContentCacheIfEnabled('post_tag_update', $id);
                \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_term_save', 'tag', $id);

                return [
                    'success' => true,
                    'message' => $redirectDetails !== [] ? 'Tag aktualisiert. Archiv-Weiterleitungen wurden geprüft.' : 'Tag aktualisiert.',
                    'details' => $redirectDetails,
                ];
            }

            $this->db->execute(
                "INSERT INTO {$this->prefix}post_tags (name, slug, slug_en, description) VALUES (?, ?, ?, ?)",
                [$name, $slug, $slugEn !== '' ? $slugEn : null, $description !== '' ? $description : null]
            );

            $newId = (int) $this->db->lastInsertId();
            $this->clearContentCacheIfEnabled('post_tag_create', $newId);
            \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_term_save', 'tag', $newId);

            return ['success' => true, 'message' => 'Tag erstellt.'];
        } catch (\Throwable $e) {
            return $this->failResult('posts.tag.save.failed', 'Tag konnte nicht gespeichert werden.', $e, ['tag_id' => $id]);
        }
    }

    /**
     * Tag löschen.
     */
    public function deleteTag(int $id, int $replacementId = 0): array
    {
        return $this->deleteTagInternal($id, $replacementId, true);
    }

    private function deleteTagInternal(int $id, int $replacementId = 0, bool $clearCache = true): array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültiger Tag.'];
        }

        if (!$this->tagExists($id)) {
            return ['success' => false, 'error' => 'Tag wurde nicht gefunden oder bereits gelöscht.'];
        }

        $assignedPostCount = $this->countAssignedPostsForTag($id);

        if ($assignedPostCount > 0) {
            if ($replacementId <= 0) {
                if ($this->countAvailableReplacementTags($id) <= 0) {
                    return ['success' => false, 'error' => 'Es ist kein Ersatztag verfügbar. Bitte lege zuerst einen weiteren Tag an, bevor du diesen löschst.'];
                }

                return ['success' => false, 'error' => 'Bitte einen Ersatztag für die betroffenen Beiträge auswählen.'];
            }

            if ($replacementId === $id) {
                return ['success' => false, 'error' => 'Der Ersatztag darf nicht identisch mit dem zu löschenden Tag sein.'];
            }

            if (!$this->tagExists($replacementId)) {
                return ['success' => false, 'error' => 'Der gewählte Ersatztag existiert nicht mehr.'];
            }
        }

        try {
            if ($assignedPostCount > 0 && $replacementId > 0) {
                $this->reassignPostsFromDeletedTag($id, $replacementId);
            } else {
                $this->db->execute("DELETE FROM {$this->prefix}post_tag_rel WHERE tag_id = ?", [$id]);
            }

            $deleteStatement = $this->db->execute("DELETE FROM {$this->prefix}post_tags WHERE id = ? LIMIT 1", [$id]);
            if (!$deleteStatement instanceof \PDOStatement) {
                return $this->failResult(
                    'posts.tag.delete.failed',
                    'Tag konnte nicht gelöscht werden.',
                    null,
                    ['tag_id' => $id, 'replacement_tag_id' => $replacementId, 'db_last_error' => trim((string) $this->db->last_error)]
                );
            }

            if ($deleteStatement->rowCount() < 1) {
                return ['success' => false, 'error' => 'Tag wurde nicht gefunden oder bereits gelöscht.'];
            }

            \CMS\Services\Content\Translation\TermTranslationService::getInstance()->delete('tag', $id);
            if ($clearCache) {
                $this->clearContentCacheIfEnabled('post_tag_delete', $id);
                \CMS\Services\FeatureHooks\SaveHooks::fire('cms_term_deleted', 'tag', $id);
            }

            return ['success' => true, 'message' => 'Tag gelöscht.'];
        } catch (\Throwable $e) {
            return $this->failResult('posts.tag.delete.failed', 'Tag konnte nicht gelöscht werden.', $e, ['tag_id' => $id, 'replacement_tag_id' => $replacementId]);
        }
    }

    /**
     * @param array<int|string,mixed> $tagIds
     */
    public function bulkDeleteTags(array $tagIds, int $replacementId = 0): array
    {
        $requestedIds = $this->normalizePositiveIds($tagIds);
        if ($requestedIds === []) {
            return ['success' => false, 'error' => 'Bitte mindestens einen Tag auswählen.'];
        }

        $existingIds = $this->getExistingTagIds($requestedIds);
        if (count($existingIds) !== count($requestedIds)) {
            return ['success' => false, 'error' => 'Mindestens ein ausgewählter Tag existiert nicht mehr. Bitte Liste neu laden.'];
        }

        $selectedLookup = array_fill_keys($existingIds, true);
        $requiresReplacement = false;
        foreach ($existingIds as $tagId) {
            if ($this->countAssignedPostsForTag($tagId) > 0) {
                $requiresReplacement = true;
                break;
            }
        }

        if ($requiresReplacement) {
            if ($replacementId <= 0) {
                return ['success' => false, 'error' => 'Für Tags mit Beitragsbezug bitte einen gemeinsamen Ersatztag auswählen.'];
            }

            if (isset($selectedLookup[$replacementId])) {
                return ['success' => false, 'error' => 'Der gemeinsame Ersatztag darf nicht selbst gelöscht werden.'];
            }

            if (!$this->tagExists($replacementId)) {
                return ['success' => false, 'error' => 'Der gemeinsame Ersatztag existiert nicht mehr.'];
            }
        }

        $pdo = $this->db->getPdo();
        $startedTransaction = !$pdo->inTransaction();

        try {
            if ($startedTransaction) {
                $pdo->beginTransaction();
            }

            foreach ($existingIds as $tagId) {
                $result = $this->deleteTagInternal($tagId, $requiresReplacement ? $replacementId : 0, false);
                if (empty($result['success'])) {
                    if ($startedTransaction && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    return ['success' => false, 'error' => (string) ($result['error'] ?? 'Bulk-Löschen der Tags fehlgeschlagen.')];
                }
            }

            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->commit();
            }

            if ($existingIds !== []) {
                $this->clearContentCacheIfEnabled('post_tag_bulk_delete', (int) $existingIds[0]);
            }
            foreach ($existingIds as $tagId) {
                \CMS\Services\FeatureHooks\SaveHooks::fire('cms_term_deleted', 'tag', (int) $tagId);
            }

            AuditLogger::instance()->log(
                AuditLogger::CAT_CONTENT,
                'posts.tag.bulk_delete',
                count($existingIds) . ' Beitrags-Tag(s) per Bulk-Aktion gelöscht.',
                'post_tags',
                null,
                ['tag_ids' => $existingIds, 'replacement_tag_id' => $replacementId],
                'info'
            );

            return ['success' => true, 'message' => count($existingIds) . ' Tag(s) gelöscht.'];
        } catch (\Throwable $e) {
            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return $this->failResult('posts.tag.bulk_delete.failed', 'Bulk-Löschen der Tags fehlgeschlagen.', $e, ['tag_ids' => $existingIds, 'replacement_tag_id' => $replacementId]);
        }
    }

    // ── Editor 4.0.0: Autosave, Revisionen, Veröffentlichungs-Checkliste ──

    /**
     * Autosave aus dem Beitragseditor.
     *
     * Entwürfe werden gespeichert (Revision höchstens alle zehn Minuten). Bei veröffentlichten, geplanten und privaten
     * Beiträgen landet der Zwischenstand in der Arbeitsfassung, ohne deren Tabelle wie in 4.4 als Autosave-Revision.
     *
     * @return array<string,mixed>
     */
    public function autosave(array $post, int $userId): array
    {
        $draftVersion = $post[DraftEditor::FIELD_VERSION] ?? '';
        $draftPost = $post;
        $post = array_diff_key($post, array_flip(DraftEditor::FORM_FIELDS));
        $invalidInputField = $this->findUnexpectedNonScalarInput(array_diff_key($post, [CustomFieldService::FIELD_VALUES => true]), ['additional_category_ids', 'post_meta']);
        if ($invalidInputField !== '') {
            return ['success' => false, 'error' => 'Ungültige Eingabe für das Feld „' . $invalidInputField . '“. Bitte die Seite neu laden.'];
        }

        $id = (int) ($post['id'] ?? 0);
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Neue Beiträge bitte zuerst manuell speichern.'];
        }

        if (!$this->canAccessPost($id)) {
            return ['success' => false, 'error' => 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
        }

        $status = (string) ($this->db->get_var("SELECT status FROM {$this->prefix}posts WHERE id = ? LIMIT 1", [$id]) ?? '');
        if ($status === '') {
            return ['success' => false, 'error' => 'Der Beitrag existiert nicht mehr. Bitte Liste neu laden.'];
        }

        if ($status === 'trash') {
            return ['success' => false, 'error' => TrashSupport::t('trash.edit.blocked')];
        }

        // Ab 4.5.0 landet der Zwischenstand in der Arbeitsfassung. Fenster von vor dem Update sichern ihn weiter als Revision.
        $drafts = ContentDraftService::getInstance();
        $draftKey = new DraftKey('post', $id);
        $draft = $draftVersion !== '' ? $drafts->find($draftKey) : null;
        if ($draftVersion !== '' && $drafts->available() && ($draft !== null ? $draft->readable : ContentStatus::isPublishing($status))) {
            $result = (new DraftEditor())->autosave($draftKey, $draftPost, $userId);

            return $result['success'] ? $result + ['revision_question' => self::revisionQuestion($result['draft']['changes'] ?? [])] : $result;
        }

        if ($status === 'draft' || $status === ContentStatus::PENDING) {
            // Entwürfe und eingereichte Beiträge sind nicht öffentlich: direkt speichern, Status bleibt.
            $post['status'] = $status;
            unset($post['publish_intent'], $post['treat_update_as_new']);
            $result = $this->save($post, $userId, PostRevisionService::TYPE_AUTOSAVE);
            $result['mode'] = 'saved';

            return $result;
        }

        try {
            $snapshot = $this->buildRevisionSnapshotFromInput($this->protectedForm($post, $id, $userId), $id);
            if ($snapshot === null) {
                return ['success' => false, 'error' => 'Der Beitrag existiert nicht mehr. Bitte Liste neu laden.'];
            }

            $revision = PostRevisionService::getInstance()->record($id, PostRevisionService::TYPE_AUTOSAVE, $userId, $snapshot);
        } catch (\Throwable $e) {
            return $this->failResult('posts.autosave.failed', 'Zwischenstand konnte nicht gesichert werden.', $e, ['post_id' => $id]);
        }

        if ($revision['reason'] === 'failed') {
            return ['success' => false, 'error' => 'Zwischenstand konnte nicht gesichert werden.'];
        }

        return [
            'success' => true,
            'id' => $id,
            'mode' => 'revision',
            'revision' => $revision,
            'message' => 'Zwischenstand als Revision gesichert – der Beitrag selbst bleibt bis zum Speichern unverändert.',
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listPostRevisions(int $postId): array
    {
        if ($postId <= 0 || !$this->canAccessPost($postId)) {
            return [];
        }

        try {
            return PostRevisionService::getInstance()->listRevisions($postId);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.posts')->warning('Beitragsrevisionen konnten nicht geladen werden.', [
                'post_id' => $postId,
                'exception' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @return array<string,mixed>
     */
    public function comparePostRevision(int $postId, int $revisionId): array
    {
        if ($postId <= 0 || $revisionId <= 0) {
            return ['success' => false, 'error' => 'Ungültige Revision.'];
        }

        if (!$this->canAccessPost($postId)) {
            return ['success' => false, 'error' => 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
        }

        try {
            $comparison = PostRevisionService::getInstance()->compare($postId, $revisionId);
        } catch (\Throwable $e) {
            return $this->failResult('posts.revision.compare_failed', 'Die Revisionen konnten nicht verglichen werden.', $e, ['post_id' => $postId, 'revision_id' => $revisionId]);
        }

        if ($comparison === null) {
            return ['success' => false, 'error' => 'Die Revision wurde nicht gefunden.'];
        }

        return ['success' => true, 'comparison' => $comparison];
    }

    /**
     * Stellt Titel, Inhalte, Kurzfassungen, Beitragsbild, Meta-Felder, Kategorie, Tags und Autorenangaben
     * einer Revision wieder her. Status, Slugs und Datumswerte bleiben unverändert. Der bisherige Stand
     * wird vorher gesichert, die Wiederherstellung selbst als neue Revision abgelegt – es wird nie
     * Historie gelöscht.
     *
     * @return array<string,mixed>
     */
    public function restorePostRevision(int $postId, int $revisionId, int $userId): array
    {
        return ApprovalRunService::exclusive([['type' => 'post', 'id' => $postId]], fn (): array => $this->writeRevision($postId, $revisionId, $userId));
    }

    /** @return array<string, mixed> */
    private function writeRevision(int $postId, int $revisionId, int $userId): array
    {
        if ($postId <= 0 || $revisionId <= 0) {
            return ['success' => false, 'error' => 'Ungültige Revision.'];
        }

        if (!$this->canAccessPost($postId)) {
            return ['success' => false, 'error' => 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
        }

        if ($this->isPostTrashed($postId)) {
            return ['success' => false, 'error' => TrashSupport::t('trash.edit.blocked')];
        }

        $revisionService = PostRevisionService::getInstance();
        $revision = $revisionService->getRevision($postId, $revisionId);
        if ($revision === null) {
            return ['success' => false, 'error' => 'Die Revision wurde nicht gefunden.'];
        }

        $current = $revisionService->buildSnapshotFromPost($postId);
        if ($current === null) {
            return ['success' => false, 'error' => 'Der Beitrag existiert nicht mehr. Bitte Liste neu laden.'];
        }
        $drafts = ContentDraftService::getInstance();
        $guard = FieldGuard::restrictedActor($userId, 'post') !== null ? $this->fieldGuard($this->storedRow($postId), $userId) : null;
        if ($drafts->isHeld(new DraftKey('post', $postId), $userId)) {
            // Freigabepflicht (4.5.0): Die Version kommt in die Arbeitsfassung.
            $shown = ($guard !== null ? (new DraftEditor())->fields(new DraftKey('post', $postId), $userId) : null) ?? $this->currentFields($postId) ?? [];
            [$fields, $notes] = $this->revisionFields($revision, $shown);
            [$fields, $notes] = $this->restorable($guard, $fields, $shown, $userId, $current['status'], $notes);
            $held = $drafts->hold(new DraftKey('post', $postId), $fields, $userId);
            $notes = [...$notes, ...array_filter([BlockRules::restoreNotice($shown, $fields)])];

            return ['details' => $held['success'] ? $notes : []] + $held;
        }

        $locked = [];
        $fields = [];
        if ($guard !== null) {
            $shown = $this->currentFields($postId) ?? [];
            [$wanted] = $this->revisionFields($revision, $shown);
            [$fields, $locked] = $this->restorable($guard, $wanted, $shown, $userId, $current['status'], []);
            // Was die Rolle nicht zurückholen darf, gilt wie in der Version nicht erfasst.
            $revision = array_replace($revision, array_fill_keys(array_keys(array_diff_key($wanted, $fields)), null));
            if (($revision['custom_fields_json'] ?? null) !== null) {
                $revision['custom_fields_json'] = (string) $guard->mergeCustom((string) $current['custom_fields_json'], (string) $revision['custom_fields_json']);
            }
        }

        $restored = $current;
        foreach (['title', 'title_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'featured_image', 'meta_title', 'meta_description', 'author_display_name', 'author_display_url', 'tags', 'custom_fields_json'] as $field) {
            // NULL = Feld wurde in dieser (älteren) Revision nicht erfasst → aktuellen Wert behalten.
            if (array_key_exists($field, $revision) && $revision[$field] !== null) {
                $restored[$field] = (string) $revision[$field];
            }
        }

        $blockNotice = BlockRules::restoreNotice($current, ['content' => $restored['content'], 'content_en' => $restored['content_en']]);
        $refused = BlockRules::inUse((string) $current['content'], (string) $current['content_en'])
            ? BlockRules::refusal(RightsSubject::ofRow('post', ['id' => $postId] + $current), ContentStatus::isPublishing((string) $current['status']), $current, ['content' => (string) $restored['content'], 'content_en' => (string) $restored['content_en']], $userId)
            : null;
        if ($refused !== null) {
            return $refused;
        }

        $notice = $blockNotice !== '' ? ' ' . $blockNotice : '';
        $revisionCategoryId = (int) ($guard !== null && !isset($fields['category_id']) ? $current['category_id'] : ($revision['category_id'] ?? 0));
        if ($revisionCategoryId > 0 && !$this->categoryExists($revisionCategoryId)) {
            $revisionCategoryId = (int) $current['category_id'];
            $notice = ' Die damalige Kategorie existiert nicht mehr; die aktuelle Kategorie wurde beibehalten.';
        }

        $additionalCategoryIds = array_values(array_filter(
            $this->getPostCategoryIds($postId),
            static fn(int $categoryId): bool => $categoryId !== (int) $current['category_id']
        ));
        $notice .= $this->revisionScopeNotice($postId, $additionalCategoryIds !== []);
        $assignedCategoryIds = $this->normalizeSelectedCategoryIds($revisionCategoryId, $additionalCategoryIds);
        if ($revisionCategoryId <= 0 && $assignedCategoryIds !== []) {
            $revisionCategoryId = (int) $assignedCategoryIds[0];
        }
        $restored['category_id'] = $revisionCategoryId;
        $opened = $revisionCategoryId === (int) $current['category_id'] ? null : AccessChange::categoryRefusal($userId, 'post', $postId, $revisionCategoryId);
        if ($opened !== null) {
            return $opened;
        }

        $checklist = PostPublishChecklistService::getInstance();
        $currentState = ['status' => $current['status'], 'published_at' => $current['published_at']];
        if ($checklist->isScheduled($currentState)) {
            $checklistResult = $checklist->evaluate([
                'featured_image' => $restored['featured_image'],
                'meta_description' => $restored['meta_description'],
                'category_id' => $restored['category_id'],
                // FUN-410-42: auch der Prüfpunkt „Downloads“ (nicht verfügbare Downloads im Inhalt).
                'content' => [(string) ($restored['content'] ?? ''), (string) ($restored['content_en'] ?? '')],
            ]);
            if (!$checklistResult['passed']) {
                return [
                    'success' => false,
                    'error' => $checklist->buildErrorMessage($checklistResult, 'Wiederherstellen'),
                    'checklist' => $checklistResult,
                ];
            }
        }

        if ($revisionService->computeFingerprint($restored) === $revisionService->computeFingerprint($current)) {
            return [
                'success' => true,
                'id' => $postId,
                'unchanged' => true,
                'message' => $locked === [] ? 'Diese Version entspricht bereits dem aktuellen Stand – es wurde nichts geändert.' : implode(' ', $locked),
            ];
        }

        if (!$revisionService->captureBaseline($postId, $current, false)) {
            return ['success' => false, 'error' => 'Der aktuelle Stand konnte vor der Wiederherstellung nicht gesichert werden.'];
        }

        try {
            $legacyTags = $this->serializeTagsForLegacyColumn((string) $restored['tags']);
            $this->ensurePostTags((string) $restored['tags']);
            Transaction::run($this->db, function () use ($restored, $revisionCategoryId, $legacyTags, $postId, $assignedCategoryIds): void {
                $this->db->execute(
                    "UPDATE {$this->prefix}posts
                     SET title = ?, title_en = ?, content = ?, content_en = ?, excerpt = ?, excerpt_en = ?,
                         category_id = ?, featured_image = ?, tags = ?, meta_title = ?, meta_description = ?,
                         author_display_name = ?, author_display_url = ?, custom_fields_json = ?, updated_at = NOW()
                     WHERE id = ?",
                    [
                        (string) $restored['title'],
                        (string) $restored['title_en'],
                        (string) $restored['content'],
                        (string) $restored['content_en'],
                        (string) $restored['excerpt'],
                        (string) $restored['excerpt_en'],
                        $revisionCategoryId > 0 ? $revisionCategoryId : null,
                        (string) $restored['featured_image'],
                        $legacyTags,
                        (string) $restored['meta_title'],
                        (string) $restored['meta_description'],
                        (string) $restored['author_display_name'],
                        (string) $restored['author_display_url'],
                        (string) $restored['custom_fields_json'] !== '' ? (string) $restored['custom_fields_json'] : null,
                        $postId,
                    ]
                );
                $this->syncPostTags($postId, (string) $restored['tags']);
                $this->syncPostCategories($postId, $assignedCategoryIds !== [] ? $assignedCategoryIds : ($revisionCategoryId > 0 ? [$revisionCategoryId] : []));
            });

            $savePayload = [
                'title' => (string) $restored['title'],
                'title_en' => (string) $restored['title_en'],
                'slug' => (string) $current['slug'],
                'slug_en' => (string) $current['slug_en'] !== '' ? (string) $current['slug_en'] : null,
                'content' => (string) $restored['content'],
                'content_en' => (string) $restored['content_en'],
                'excerpt' => (string) $restored['excerpt'],
                'excerpt_en' => (string) $restored['excerpt_en'],
                'status' => (string) $current['status'],
                'category_id' => $revisionCategoryId > 0 ? $revisionCategoryId : null,
                'featured_image' => (string) $restored['featured_image'],
                'tags' => $legacyTags,
                'meta_title' => (string) $restored['meta_title'],
                'meta_description' => (string) $restored['meta_description'],
                'author_display_name' => (string) $restored['author_display_name'],
                'author_display_url' => (string) $restored['author_display_url'],
                'custom_fields_json' => (string) $restored['custom_fields_json'] !== '' ? (string) $restored['custom_fields_json'] : null,
                'published_at' => $current['published_at'],
                'content_updated_at' => $current['content_updated_at'],
            ];
            // Suchindex, Sitemaps und IndexNow hängen an cms_after_post_save – eine Wiederherstellung ist ein Speichervorgang.
            $notice .= $this->runSaveHook($postId, $savePayload, []);
            $record = $this->recordPostRevision($postId, PostRevisionService::TYPE_RESTORE, $userId);
            ApprovalRunService::getInstance()->afterEdit(ContentWorkflow::TYPE_POST, $postId, $userId);
            $this->clearContentCacheIfEnabled('post_revision_restore', $postId);
            AuditLogger::instance()->log(
                AuditLogger::CAT_CONTENT,
                'posts.revision_restore',
                'Beitragsrevision wiederhergestellt.',
                'posts',
                $postId,
                ['post_id' => $postId, 'revision_id' => $revisionId, 'new_revision_id' => $record['revision_id'], 'user_id' => $userId],
                'info'
            );
        } catch (\Throwable $e) {
            return $this->failResult(
                'posts.revision.restore_failed',
                'Die Version konnte nicht wiederhergestellt werden.',
                $e,
                ['post_id' => $postId, 'revision_id' => $revisionId, 'user_id' => $userId]
            );
        }

        $meta = $revisionService->buildRevisionMeta($revision);
        // Der Editor zeigt danach weiter die Arbeitsfassung; ohne Hinweis sähe das aus, als hätte das Wiederherstellen nichts bewirkt.
        $notice = ((new DraftEditor())->fields(new DraftKey('post', $postId), $userId) !== null ? ' ' . ContentDraftService::text('revision_keeps_draft') : '') . $notice;

        return [
            'success' => true,
            'id' => $postId,
            'revision_id' => $record['revision_id'],
            'message' => $this->appendRevisionWarning('Version vom ' . $meta['created_at_label'] . ' wiederhergestellt.' . $notice . implode('', array_map(static fn (string $text): string => ' ' . $text, $locked)), $record),
        ];
    }

    /**
     * Inhalte einer Version in die Arbeitsfassung übernehmen (4.5.0); die veröffentlichte Fassung bleibt, wie sie ist.
     *
     * @param array<string, mixed> $post Formular oder `draft_version`, `draft_read` und `edit_session` daraus; ohne sie wird nichts ersetzt, was
     *        sich vom Inhalt der Version unterscheidet
     * @return array<string, mixed>
     */
    public function loadRevisionIntoDraft(int $postId, int $revisionId, int $userId, array $post = []): array
    {
        if ($postId <= 0 || !$this->canAccessPost($postId)) {
            return ['success' => false, 'error' => 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
        }
        $revisions = PostRevisionService::getInstance();
        $revision = $revisionId > 0 ? $revisions->getRevision($postId, $revisionId) : null;
        if ($revision === null) {
            return ['success' => false, 'error' => 'Die Revision wurde nicht gefunden.'];
        }

        $key = new DraftKey('post', $postId);
        [$fields, $notes] = $this->revisionFields($revision, $shown = (new DraftEditor())->fields($key, $userId) ?? $this->currentFields($postId) ?? []);
        if (FieldGuard::restrictedActor($userId, 'post') !== null) {
            $stored = $this->storedRow($postId);
            [$fields, $notes] = $this->restorable($this->fieldGuard($stored, $userId), $fields, $shown, $userId, (string) ($stored['status'] ?? ''), $notes);
        }

        $notes = [...$notes, ...array_filter([BlockRules::restoreNotice($shown, $fields)])];

        return (new DraftEditor())->loadRevision($key, $post, $fields, $userId, (string) $revision['created_at'], $notes);
    }

    /**
     * Was die Rolle aus einer Version zurückholen darf (4.6.1), und dazu der Hinweis auf den Rest.
     *
     * @param array<string, mixed> $fields aus `revisionFields()`
     * @param array<string, mixed> $current
     * @param list<string> $notes
     * @return array{array<string, mixed>, list<string>}
     */
    private function restorable(?FieldGuard $guard, array $fields, array $current, int $userId, string $status, array $notes): array
    {
        if ($guard === null) {
            return [$fields, $notes];
        }
        $fields = $guard->restorable(new PostDraftProvider($this->db), $fields, $current, $userId, $status);

        return [$fields, [...$notes, ...array_filter([$guard->notice()])]];
    }

    /**
     * Felder einer Version für die Arbeitsfassung.
     *
     * @param array<string, mixed> $revision
     * @param array<string, mixed> $current Felder, die gerade gelten
     * @return array{array<string, mixed>, list<string>} Felder und Hinweise, was die Version nicht mitbringen konnte
     */
    private function revisionFields(array $revision, array $current): array
    {
        $fields = [];
        $texts = ['title', 'content', 'excerpt'];
        foreach ([...$texts, ...array_map(DraftFields::english(...), $texts), 'featured_image', 'meta_title', 'meta_description', 'author_display_name', 'author_display_url', 'tags'] as $field) {
            // Ältere Versionen kennen manche Felder nicht; die bleiben, wie sie sind.
            if (($revision[$field] ?? null) !== null) {
                $fields[$field] = (string) $revision[$field];
            }
        }
        if (isset($fields['featured_image'])) {
            $fields['featured_image_temp_path'] = '';
        }
        if (($revision['custom_fields_json'] ?? null) !== null) {
            // Felder, die es damals nicht gab, werden leer, wie beim direkten Wiederherstellen.
            $fields += [CustomFieldService::FIELD_PRESENT => '1', CustomFieldService::FIELD_VALUES => CustomFieldService::getInstance()->formValues((string) $revision['custom_fields_json']) + array_fill_keys(array_keys((array) ($current[CustomFieldService::FIELD_VALUES] ?? [])), '')];
        }
        $notes = [];
        $categoryId = (int) ($revision['category_id'] ?? 0);
        if ($categoryId > 0 && $this->categoryExists($categoryId)) {
            $fields['category_id'] = $categoryId;
            $fields['additional_category_ids'] = array_values(array_diff((array) ($current['additional_category_ids'] ?? []), [$categoryId]));
        } elseif ($categoryId > 0) {
            $notes[] = ContentDraftService::text('revision_category');
        }

        return [$fields, $notes];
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
     * Weitere Kategorien und die Angaben der SEO-Karte stehen nicht in den Versionen und bleiben beim Wiederherstellen auf dem
     * aktuellen Stand. Der Hinweis erscheint nur, wenn der Beitrag solche Angaben hat (4.4.6).
     */
    private function revisionScopeNotice(int $postId, bool $hasAdditionalCategories): string
    {
        $seo = SEOService::getInstance()->getContentMeta('post', $postId);
        $texts = array_intersect_key($seo, array_flip([
            'canonical_url', 'og_title', 'og_description', 'og_image', 'twitter_title', 'twitter_description', 'twitter_image', 'focus_keyphrase', 'keywords', 'sitemap_priority', 'hreflang_group',
        ]));
        $kept = array_keys(array_filter([
            'weitere Kategorien' => $hasAdditionalCategories,
            'Angaben für Suchmaschinen und soziale Netze' => implode('', $texts) !== '' || empty($seo['robots_index']) || empty($seo['robots_follow']),
        ]));

        return $kept === [] ? '' : ' Unverändert auf dem aktuellen Stand: ' . implode(' und ', $kept) . '.';
    }

    /**
     * Snapshot aus Formulardaten für Autosave-Revisionen nicht veröffentlichter Zwischenstände.
     * Spiegelt die Sprachlogik von save(): Felder der anderen Sprache bleiben auf dem gespeicherten Stand.
     *
     * @param array<string,mixed> $post
     * @return array<string,mixed>|null
     */
    private function buildRevisionSnapshotFromInput(array $post, int $id): ?array
    {
        $snapshot = PostRevisionService::getInstance()->buildSnapshotFromPost($id);
        if ($snapshot === null) {
            return null;
        }

        $editorLocale = strtolower(trim((string) ($post['editor_locale'] ?? 'de'))) === 'en' ? 'en' : 'de';
        $suffix = $editorLocale === 'en' ? '_en' : '';
        $snapshot['title' . $suffix] = $this->sanitizePlainText((string) ($post['title' . $suffix] ?? ''), 255);
        $snapshot['content' . $suffix] = $this->preserveOriginalEditorContentIfUnchanged(
            $post['content' . $suffix] ?? '',
            $post['content' . $suffix . '_original'] ?? ''
        );
        $snapshot['excerpt' . $suffix] = $this->sanitizePlainText((string) ($post['excerpt' . $suffix] ?? ''), 2000);
        $slug = $this->normalizeSlug(trim((string) ($post['slug' . $suffix] ?? '')), 255);
        if ($slug !== '') {
            $snapshot['slug' . $suffix] = $slug;
        }

        $snapshot['featured_image'] = $this->sanitizeMediaReference((string) ($post['featured_image'] ?? ''));
        if (SEOService::formIsComplete($post)) {
            $snapshot['meta_title'] = $this->sanitizePlainText((string) ($post['meta_title'] ?? ''), 255);
            $snapshot['meta_description'] = isset($post['meta_description']) ? $this->sanitizePlainText((string) $post['meta_description'], 2000) : $snapshot['meta_description'];
        }
        $snapshot['author_display_name'] = $this->sanitizeAuthorDisplayName((string) ($post['author_display_name'] ?? ''));
        $snapshot['author_display_url'] = $this->sanitizeAuthorDisplayUrl((string) ($post['author_display_url'] ?? ''));
        $snapshot['tags'] = $this->serializeTagsForLegacyColumn(is_array($post['tags'] ?? null) ? $post['tags'] : (string) ($post['tags'] ?? ''));

        $snapshot['custom_fields_json'] = (string) CustomFieldService::getInstance()->applyInput('post', $post, (string) $snapshot['custom_fields_json'], false, true)['json'];

        $categoryId = (int) ($post['category_id'] ?? 0);
        $assignedCategoryIds = $this->normalizeSelectedCategoryIds($categoryId, $post['additional_category_ids'] ?? []);
        if (!in_array($categoryId, $assignedCategoryIds, true)) {
            $categoryId = (int) ($assignedCategoryIds[0] ?? 0);
        }
        $snapshot['category_id'] = $categoryId;
        $snapshot['category_name'] = $categoryId > 0
            ? trim((string) ($this->db->get_var("SELECT name FROM {$this->prefix}post_categories WHERE id = ? LIMIT 1", [$categoryId]) ?? ''))
            : '';

        return $snapshot;
    }

    /**
     * Revision nach einem erfolgreichen Speichervorgang anlegen. Fehler blockieren das bereits
     * gespeicherte Ergebnis nicht, sondern werden protokolliert.
     *
     * @return array{stored:bool,reason:string,revision_id:int}
     */
    private function recordPostRevision(int $postId, string $type, int $userId): array
    {
        $inTransaction = $this->db->getPdo()->inTransaction();
        try {
            return PostRevisionService::getInstance()->record($postId, $type, $userId > 0 ? $userId : null);
        } catch (\Throwable $e) {
            PostRevisionService::rethrowInTransaction($e, $inTransaction);
            Logger::instance()->withChannel('admin.posts')->warning('Beitragsrevision konnte nach dem Speichern nicht angelegt werden.', [
                'post_id' => $postId,
                'revision_type' => $type,
                'exception' => $e->getMessage(),
            ]);

            return ['stored' => false, 'reason' => 'failed', 'revision_id' => 0];
        }
    }

    /**
     * Macht einen fehlgeschlagenen Revisions-Snapshot trotz erfolgreicher Inhaltsänderung sichtbar.
     *
     * @param array{reason?:string} $revision
     */
    /** Meldung der Kennzeichnung „Anzeige“ (z. B. Entfernen ohne Veröffentlichungsrecht abgelehnt, S-03). */
    private function appendSponsoredNotice(string $message, int $id): string
    {
        $notice = SponsoredContentHooks::consumeNotice($id);

        return $notice !== null ? trim($message . ' ' . $notice) : $message;
    }

    private function appendRevisionWarning(string $message, array $revision): string
    {
        if (($revision['reason'] ?? '') !== 'failed') {
            return $message;
        }

        return $message . ' Warnung: Die Änderung wurde gespeichert, aber die Revision konnte nicht gesichert werden.';
    }

    private function hasTrackedPostRevisionChanges(array $currentPost, array $newData): bool
    {
        foreach (['title', 'title_en', 'slug', 'slug_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'status', 'tags', 'featured_image', 'meta_title', 'meta_description', 'author_display_name', 'author_display_url', 'custom_fields_json', 'published_at', 'content_updated_at'] as $field) {
            if (!array_key_exists($field, $newData)) {
                continue;
            }

            if ((string) ($currentPost[$field] ?? '') !== (string) ($newData[$field] ?? '')) {
                return true;
            }
        }

        if (array_key_exists('category_id', $newData) && (int) ($currentPost['category_id'] ?? 0) !== (int) ($newData['category_id'] ?? 0)) {
            return true;
        }

        return false;
    }

    /**
     * Ziel-Veröffentlichungsdatum inkl. „Als neu behandeln“ und Kopfleisten-Aktion „Veröffentlichen“
     * (geht sofort live, auch wenn noch ein künftiges Datum eingetragen ist).
     */
    private function resolveTargetPublishedAt(string $status, ?string $requestedPublishedAt, ?object $existing, string $publishIntent, ?string $treatAsNewPublishedAt): ?string
    {
        $resolved = $this->resolvePublishedAtValue($status, $requestedPublishedAt, $existing);
        if ($treatAsNewPublishedAt !== null) {
            $resolved = $treatAsNewPublishedAt;
        }

        if ($status === 'published' && $publishIntent === 'publish' && $this->isFutureDateTime($resolved)) {
            $resolved = date('Y-m-d H:i:s');
        }

        return $resolved;
    }

    private function buildSaveMessage(string $default, string $publishIntent, ?string $resolvedPublishedAt): string
    {
        if ($publishIntent === 'publish') {
            return 'Beitrag veröffentlicht.';
        }

        $timestamp = $publishIntent === 'schedule' ? strtotime((string) $resolvedPublishedAt) : false;
        if ($timestamp !== false) {
            return 'Beitrag für ' . date('d.m.Y, H:i', $timestamp) . ' Uhr geplant.';
        }

        return $default;
    }

    private function isFutureDateTime(?string $value): bool
    {
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return false;
        }

        $timestamp = strtotime($value);

        return $timestamp !== false && $timestamp > time();
    }

    /**
     * Serverseitige Veröffentlichungs-Checkliste (gleiche Regeln wie im Editor).
     *
     * @return array<string,mixed>|null Fehlerergebnis oder null, wenn gespeichert werden darf.
     */
    private function checkPublishChecklist(string $status, ?string $targetPublishedAt, ?object $existing, string $featuredImage, string $metaDescription, int $categoryId): ?array
    {
        $checklist = PostPublishChecklistService::getInstance();
        $existingState = $existing !== null
            ? ['status' => (string) ($existing->status ?? ''), 'published_at' => $existing->published_at ?? null]
            : null;

        if (!$checklist->requiresChecklist($status, $targetPublishedAt, $existingState)) {
            return null;
        }

        $result = $checklist->evaluate([
            'featured_image' => $featuredImage,
            'meta_description' => $metaDescription,
            'category_id' => $categoryId,
        ]);
        if ($result['passed']) {
            return null;
        }

        return [
            'success' => false,
            'error' => $checklist->buildErrorMessage($result, $this->isFutureDateTime($targetPublishedAt) ? 'Planen' : 'Veröffentlichen', false),
            'details' => $result['missing'],
            'checklist' => $result,
        ];
    }

    /**
     * Teilt Beitrags-IDs für die Bulk-Aktion „Veröffentlichen“: bereits veröffentlichte/geplante Beiträge
     * bleiben unverändert erlaubt, alle anderen müssen die Checkliste erfüllen.
     *
     * @param list<int> $ids
     * @return array{0:list<int>,1:list<string>}
     */
    private function partitionPostsByPublishChecklist(array $ids): array
    {
        if ($ids === []) {
            return [[], []];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $relationSelect = $this->db->tableExists($this->prefix . 'post_category_rel')
            ? "(SELECT MIN(r.category_id) FROM {$this->prefix}post_category_rel r WHERE r.post_id = p.id)"
            : 'NULL';
        $rows = $this->db->get_results(
            "SELECT p.id, p.title, p.title_en, p.status, p.featured_image, p.meta_description, p.category_id, p.content, p.content_en,
                    p.post_template, p.custom_fields_json,
                    {$relationSelect} AS rel_category_id
             FROM {$this->prefix}posts p
             WHERE p.id IN ({$placeholders})",
            $ids
        ) ?: [];

        $checklist = PostPublishChecklistService::getInstance();
        $publishIds = [];
        $skippedTitles = [];
        foreach ($rows as $row) {
            $postId = (int) ($row->id ?? 0);
            if ((string) ($row->status ?? '') === 'published') {
                $publishIds[] = $postId;
                continue;
            }

            $categoryId = (int) ($row->category_id ?? 0);
            if ($categoryId <= 0) {
                $categoryId = (int) ($row->rel_category_id ?? 0);
            }

            $result = $checklist->evaluate([
                'featured_image' => (string) ($row->featured_image ?? ''),
                'meta_description' => (string) ($row->meta_description ?? ''),
                'category_id' => $categoryId,
                'content' => [(string) ($row->content ?? ''), (string) ($row->content_en ?? '')], // FUN-410-42
            ]);
            if ($result['passed'] && CustomFieldService::getInstance()->missingRequired('post', (array) $row) === null) {
                $publishIds[] = $postId;
                continue;
            }

            $title = trim((string) ($row->title ?? ''));
            if ($title === '') {
                $title = trim((string) ($row->title_en ?? ''));
            }
            $skippedTitles[] = $title !== '' ? $title : 'Beitrag #' . $postId;
        }

        return [$publishIds, $skippedTitles];
    }

    /**
     * @param list<string> $titles
     */
    private function formatTitleList(array $titles): string
    {
        $visible = array_map(
            static fn(string $title): string => '„' . (function_exists('mb_substr') ? mb_substr($title, 0, 80) : substr($title, 0, 80)) . '“',
            array_slice($titles, 0, 5)
        );
        $remaining = count($titles) - count($visible);

        return implode(', ', $visible) . ($remaining > 0 ? ' und ' . $remaining . ' weitere' : '');
    }

    private function sanitizeAuthorDisplayName(string $value): string
    {
        $value = trim(\CMS\PlainText::stripTags($value));

        if ($value === '') {
            return '';
        }

        return function_exists('mb_substr')
            ? mb_substr($value, 0, 150)
            : substr($value, 0, 150);
    }

    private function sanitizeAuthorDisplayUrl(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $value = function_exists('mb_substr') ? mb_substr($value, 0, 500) : substr($value, 0, 500);

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        $scheme = strtolower((string) (parse_url($value, PHP_URL_SCHEME) ?? ''));

        return in_array($scheme, ['http', 'https'], true) ? $value : '';
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getPostTemplateDefinitions(): array
    {
        $definitions = [];

        try {
            $themePath = rtrim(\CMS\ThemeManager::instance()->getThemePath(), "\\/") . DIRECTORY_SEPARATOR;
            $themeJson = $themePath . 'theme.json';
            if (is_file($themeJson)) {
                $decoded = json_decode((string) file_get_contents($themeJson), true, 512, JSON_THROW_ON_ERROR);
                $templates = is_array($decoded['post_templates'] ?? null) ? $decoded['post_templates'] : [];

                foreach ($templates as $template) {
                    if (!is_array($template)) {
                        continue;
                    }

                    $id = $this->sanitizeTemplateIdentifier((string) ($template['id'] ?? ''));
                    if ($id === '') {
                        continue;
                    }

                    $metaFields = is_array($template['meta_fields'] ?? null) ? $template['meta_fields'] : [];
                    $definitions[] = [
                        'id' => $id,
                        'label' => $this->sanitizePlainText((string) ($template['label'] ?? $id), 120),
                        'description' => $this->sanitizePlainText((string) ($template['description'] ?? ''), 500),
                        'file' => $this->sanitizePlainText((string) ($template['file'] ?? ''), 160),
                        'meta_fields' => $this->normalizeTemplateMetaFieldDefinitions($metaFields),
                    ];
                }
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.posts')->warning('Beitrags-Templates konnten nicht aus dem aktiven Theme gelesen werden.', [
                'exception' => $e->getMessage(),
            ]);
        }

        if ($definitions === []) {
            $definitions[] = [
                'id' => 'default',
                'label' => 'Standard',
                'description' => '',
                'file' => 'post.php',
                'meta_fields' => [],
            ];
        }

        return $definitions;
    }

    /**
     * Feld-ID eines Vorlagenfelds. Ein führender Unterstrich ist dem Kern vorbehalten (`_cms` in `post_meta_json`,
     * 4.3.5 D435-01); solche Felder werden ignoriert.
     */
    private function sanitizeTemplateFieldKey(string $value): string
    {
        $key = $this->sanitizeTemplateIdentifier($value);

        return str_starts_with($key, '_') ? '' : $key;
    }

    private function sanitizeTemplateIdentifier(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9_-]/', '', $value) ?? '';

        return $this->truncateText($value, 80);
    }

    /**
     * @param array<string,mixed> $fields
     * @return array<string,array<string,mixed>>
     */
    private function normalizeTemplateMetaFieldDefinitions(array $fields): array
    {
        $normalized = [];

        foreach ($fields as $key => $field) {
            if (!is_array($field)) {
                continue;
            }

            $fieldKey = $this->sanitizeTemplateFieldKey((string) $key);
            if ($fieldKey === '') {
                continue;
            }

            $type = strtolower(trim((string) ($field['type'] ?? 'text')));
            if (!in_array($type, ['text', 'textarea', 'date', 'url', 'select', 'array'], true)) {
                $type = 'text';
            }

            $options = [];
            foreach ((array) ($field['options'] ?? []) as $optionKey => $optionValue) {
                $optionValue = is_array($optionValue) ? ($optionValue['value'] ?? '') : $optionValue;
                $option = $this->sanitizePlainText((string) (is_string($optionKey) ? $optionKey : $optionValue), 120);
                if ($option !== '') {
                    $options[] = $option;
                }
            }

            $normalized[$fieldKey] = [
                'label' => $this->sanitizePlainText((string) ($field['label'] ?? $fieldKey), 160),
                'type' => $type,
                'placeholder' => $this->sanitizePlainText((string) ($field['placeholder'] ?? ''), 200),
                'options' => array_values(array_unique($options)),
            ];
        }

        return $normalized;
    }

    /**
     * @param array<int,array<string,mixed>> $templates
     */
    private function sanitizePostTemplate(string $value, array $templates): string
    {
        $candidate = $this->sanitizeTemplateIdentifier($value);
        $allowed = [];

        foreach ($templates as $template) {
            $id = $this->sanitizeTemplateIdentifier((string) ($template['id'] ?? ''));
            if ($id !== '') {
                $allowed[$id] = true;
            }
        }

        if ($candidate !== '' && isset($allowed[$candidate])) {
            return $candidate;
        }

        return isset($allowed['default']) ? 'default' : (string) array_key_first($allowed ?: ['default' => true]);
    }

    /**
     * @param array<int,array<string,mixed>> $templates
     */
    private function sanitizePostTemplateMeta(mixed $rawMeta, string $templateId, array $templates): ?string
    {
        $selectedFields = [];
        foreach ($templates as $template) {
            if ((string) ($template['id'] ?? '') === $templateId && is_array($template['meta_fields'] ?? null)) {
                $selectedFields = $template['meta_fields'];
                break;
            }
        }

        if ($selectedFields === [] || !is_array($rawMeta)) {
            return null;
        }

        $normalized = [];
        foreach ($selectedFields as $key => $field) {
            if (!is_array($field)) {
                continue;
            }

            $fieldKey = $this->sanitizeTemplateFieldKey((string) $key);
            if ($fieldKey === '') {
                continue;
            }

            $type = (string) ($field['type'] ?? 'text');
            $value = $rawMeta[$fieldKey] ?? null;
            $normalizedValue = $this->sanitizePostTemplateMetaValue($value, $type, (array) ($field['options'] ?? []));

            if (is_array($normalizedValue)) {
                if ($normalizedValue !== []) {
                    $normalized[$fieldKey] = $normalizedValue;
                }
                continue;
            }

            if ($normalizedValue !== '') {
                $normalized[$fieldKey] = $normalizedValue;
            }
        }

        if ($normalized === []) {
            return null;
        }

        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($json) ? $json : null;
    }

    /**
     * @param array<int,string> $options
     * @return string|array<int,string>
     */
    private function sanitizePostTemplateMetaValue(mixed $value, string $type, array $options = []): string|array
    {
        $type = strtolower(trim($type));

        if ($type === 'array') {
            $entries = is_array($value) ? $value : (preg_split('/[\r\n,;]+/', (string) $value) ?: []);
            $normalized = [];
            foreach ($entries as $entry) {
                if (!is_scalar($entry) && $entry !== null) {
                    continue;
                }
                $text = $this->sanitizePlainText((string) $entry, 180);
                if ($text !== '') {
                    $normalized[] = $text;
                }
            }

            return array_values(array_unique($normalized));
        }

        $stringValue = is_scalar($value) || $value === null ? trim((string) $value) : '';

        if ($type === 'url') {
            if ($stringValue === '') {
                return '';
            }

            $scheme = strtolower((string) parse_url($stringValue, PHP_URL_SCHEME));
            if ($scheme === '' || !in_array($scheme, ['http', 'https'], true)) {
                return '';
            }

            return filter_var($stringValue, FILTER_VALIDATE_URL) ? $this->truncateText($stringValue, 500) : '';
        }

        if ($type === 'date') {
            if ($stringValue === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $stringValue) !== 1) {
                return '';
            }

            return $stringValue;
        }

        if ($type === 'select') {
            $allowed = array_fill_keys(array_map('strval', $options), true);

            return isset($allowed[$stringValue]) ? $stringValue : '';
        }

        return $this->sanitizePlainText($stringValue, $type === 'textarea' ? 2000 : 500);
    }

    private function collapseLineBreaks(string $value): string
    {
        return preg_replace('/\s*[\r\n]+\s*/u', ' ', $value) ?? $value;
    }

    private function sanitizePlainText(string $value, int $maxLength): string
    {
        $value = trim(\CMS\PlainText::stripTags($value));
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $value) ?? '';

        return function_exists('mb_substr')
            ? mb_substr($value, 0, $maxLength)
            : substr($value, 0, $maxLength);
    }

    /**
     * @param array<string,mixed> $input
     * @param list<string> $allowedArrayFields
     */
    private function findUnexpectedNonScalarInput(array $input, array $allowedArrayFields = []): string
    {
        foreach ($input as $key => $value) {
            if (!is_array($value) && !is_object($value)) {
                continue;
            }

            if (is_array($value) && in_array((string) $key, $allowedArrayFields, true)) {
                foreach ($value as $entry) {
                    if (!is_scalar($entry) && $entry !== null) {
                        $field = preg_replace('/[^a-z0-9_-]/i', '', (string) $key) ?? '';
                        return $field !== '' ? $field : 'Eingabe';
                    }
                }
                continue;
            }

            $field = preg_replace('/[^a-z0-9_-]/i', '', (string) $key) ?? '';
            return $field !== '' ? $field : 'Eingabe';
        }

        return '';
    }

    private function keepStoredEditorContentWhenBlocksUnchanged(string $submitted, string $stored): string
    {
        return \CMS\Services\EditorJs\EditorJsBlockIdentity::same($submitted, $stored) ? $stored : $submitted;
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

    private function sanitizeMediaReference(string $value): string
    {
        $value = trim(str_replace('\\', '/', $value));
        if ($value === '' || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return '';
        }

        return function_exists('mb_substr') ? mb_substr($value, 0, 500) : substr($value, 0, 500);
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

    /**
     * @param array<int|string,mixed> $ids
     * @return array<int,int>
     */
    private function normalizePositiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn(int $id): bool => $id > 0
        )));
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

    private function logFailure(string $action, string $message, ?\Throwable $exception = null, array $context = []): void
    {
        if ($exception !== null) {
            $context['exception'] = $exception->getMessage();
        }

        Logger::instance()->withChannel('admin.posts')->error($message, $context);
        AuditLogger::instance()->log(
            AuditLogger::CAT_CONTENT,
            $action,
            $message,
            'posts',
            null,
            $context,
            'error'
        );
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
            Logger::instance()->withChannel('admin.posts')->warning('Content-Cache konnte nach Beitragsänderung nicht automatisch geleert werden.', [
                'reason' => $reason,
                'post_id' => $contentId,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Slug aus Titel oder Name erzeugen (Umlaut-Umschrift über {@see Slug}).
     */
    private function generateSlug(string $text): string
    {
        return Slug::fromText($text);
    }

    /**
     * Eingegebenen oder erzeugten Slug normalisieren; optional auf die Spaltenbreite kürzen
     * (Kategorien/Tags: VARCHAR(100)). Bereits gespeicherte ASCII-Slugs bleiben unverändert.
     */
    private function normalizeSlug(string $slug, int $maxLength = 0): string
    {
        return Slug::fromText($slug, $maxLength);
    }

    private function truncateText(string $value, int $maxLength): string
    {
        return function_exists('mb_substr')
            ? mb_substr($value, 0, $maxLength)
            : substr($value, 0, $maxLength);
    }

    /**
     * @return array{value:?string,error:?string}
     */
    private function normalizePublishedAtInput(string $date, string $time): array
    {
        $date = trim($date);
        $time = trim($time);

        if ($date === '' && $time === '') {
            return ['value' => null, 'error' => null];
        }

        if ($date === '') {
            return ['value' => null, 'error' => 'Bitte ein Veröffentlichungsdatum angeben.'];
        }

        if ($time === '') {
            $time = '00:00';
        }

        $publishedAt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time);
        $errors = \DateTimeImmutable::getLastErrors();
        $hasErrors = is_array($errors) && ((int) ($errors['warning_count'] ?? 0) > 0 || (int) ($errors['error_count'] ?? 0) > 0);

        if (!$publishedAt instanceof \DateTimeImmutable || $hasErrors) {
            return ['value' => null, 'error' => 'Bitte ein gültiges Veröffentlichungsdatum mit Uhrzeit angeben.'];
        }

        return ['value' => $publishedAt->format('Y-m-d H:i:s'), 'error' => null];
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

    private function resolvePublishedAtValue(string $status, ?string $requestedPublishedAt, ?object $existing): ?string
    {
        $requestedPublishedAt = is_string($requestedPublishedAt) && trim($requestedPublishedAt) !== ''
            ? trim($requestedPublishedAt)
            : null;

        $existingPublishedAt = $existing !== null && !empty($existing->published_at)
            ? trim((string) $existing->published_at)
            : null;

        if ($status === 'draft' || $status === 'private') {
            return $requestedPublishedAt;
        }

        if ($requestedPublishedAt !== null) {
            return $requestedPublishedAt;
        }

        if ($existingPublishedAt !== null && $existingPublishedAt !== '') {
            return $existingPublishedAt;
        }

        return date('Y-m-d H:i:s');
    }

    /**
     * Audit 4.3.6 (CORE-08): Ein DE-Slug darf auch nicht der EN-Slug eines anderen Datensatzes sein (wie isLocalizedSlugTaken()
     * umgekehrt), sonst trifft /en/<slug> zwei Inhalte.
     */
    private function isSlugTaken(string $slug, int $ignoreId = 0): bool
    {
        $params = [$slug, $slug];
        $sql = "SELECT COUNT(*) FROM {$this->prefix}posts WHERE (slug = ? OR slug_en = ?)";

        if ($ignoreId > 0) {
            $sql .= " AND id != ?";
            $params[] = $ignoreId;
        }

        return (int)$this->db->get_var($sql, $params) > 0
            || \CMS\Services\Content\Translation\TranslationRepository::getInstance()->slugTaken('post', $slug, $ignoreId);
    }

    private function isLocalizedSlugTaken(string $slugEn, int $ignoreId = 0): bool
    {
        $slugEn = trim($slugEn);
        if ($slugEn === '') {
            return false;
        }

        $params = [$slugEn, $slugEn];
        $sql = "SELECT COUNT(*) FROM {$this->prefix}posts WHERE (slug_en = ? OR slug = ?)";

        if ($ignoreId > 0) {
            $sql .= " AND id != ?";
            $params[] = $ignoreId;
        }

        return (int)$this->db->get_var($sql, $params) > 0
            || \CMS\Services\Content\Translation\TranslationRepository::getInstance()->slugTaken('post', $slugEn, $ignoreId);
    }

    private function isCategorySlugTaken(string $slug, int $ignoreId = 0): bool
    {
        $params = [$slug, $slug];
        $sql = "SELECT COUNT(*) FROM {$this->prefix}post_categories WHERE (slug = ? OR slug_en = ?)";

        if ($ignoreId > 0) {
            $sql .= " AND id != ?";
            $params[] = $ignoreId;
        }

        return (int) $this->db->get_var($sql, $params) > 0
            || \CMS\Services\Content\Translation\TermTranslationService::getInstance()->slugTaken('category', $slug, $ignoreId);
    }

    private function isTagSlugTaken(string $slug, int $ignoreId = 0): bool
    {
        $params = [$slug, $slug];
        $sql = "SELECT COUNT(*) FROM {$this->prefix}post_tags WHERE (slug = ? OR slug_en = ?)";

        if ($ignoreId > 0) {
            $sql .= " AND id != ?";
            $params[] = $ignoreId;
        }

        return (int) $this->db->get_var($sql, $params) > 0
            || \CMS\Services\Content\Translation\TermTranslationService::getInstance()->slugTaken('tag', $slug, $ignoreId);
    }

    private function isCategoryDescendant(int $candidateParentId, int $categoryId): bool
    {
        if ($candidateParentId <= 0 || $categoryId <= 0) {
            return false;
        }

        $currentParentId = $candidateParentId;
        $guard = 0;
        while ($currentParentId > 0 && $guard < 50) {
            if ($currentParentId === $categoryId) {
                return true;
            }

            $currentParentId = (int) ($this->db->get_var(
                "SELECT parent_id FROM {$this->prefix}post_categories WHERE id = ? LIMIT 1",
                [$currentParentId]
            ) ?: 0);
            $guard++;
        }

        return false;
    }

    private function countAvailableReplacementCategories(int $excludeId): int
    {
        return (int) ($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}post_categories WHERE id != ?",
            [$excludeId]
        ) ?: 0);
    }

    private function tagExists(int $tagId): bool
    {
        if ($tagId <= 0) {
            return false;
        }

        return (int) ($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}post_tags WHERE id = ?",
            [$tagId]
        ) ?: 0) > 0;
    }

    private function countAvailableReplacementTags(int $excludeId): int
    {
        return (int) ($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}post_tags WHERE id != ?",
            [$excludeId]
        ) ?: 0);
    }

    /**
     * @param array<int,int> $tagIds
     * @return array<int,int>
     */
    private function getExistingTagIds(array $tagIds): array
    {
        $tagIds = $this->normalizePositiveIds($tagIds);
        if ($tagIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($tagIds), '?'));
        $rows = $this->db->get_results(
            "SELECT id FROM {$this->prefix}post_tags WHERE id IN ({$placeholders})",
            $tagIds
        ) ?: [];

        $existing = [];
        foreach ($rows as $row) {
            $existing[(int) ($row->id ?? 0)] = true;
        }

        return array_values(array_filter($tagIds, static fn(int $id): bool => isset($existing[$id])));
    }

    private function countAssignedPostsForTag(int $tagId): int
    {
        if ($tagId <= 0) {
            return 0;
        }

        return (int) ($this->db->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$this->prefix}post_tag_rel WHERE tag_id = ?",
            [$tagId]
        ) ?: 0);
    }

    private function reassignPostsFromDeletedTag(int $deletedTagId, int $replacementTagId): void
    {
        $postRows = $this->db->get_results(
            "SELECT DISTINCT post_id FROM {$this->prefix}post_tag_rel WHERE tag_id = ?",
            [$deletedTagId]
        ) ?: [];

        $postIds = [];
        foreach ($postRows as $row) {
            $postId = (int) ($row->post_id ?? 0);
            if ($postId > 0) {
                $postIds[] = $postId;
            }
        }

        if ($postIds !== []) {
            $this->db->execute(
                "INSERT IGNORE INTO {$this->prefix}post_tag_rel (post_id, tag_id)
                 SELECT DISTINCT post_id, ?
                 FROM {$this->prefix}post_tag_rel
                 WHERE tag_id = ?",
                [$replacementTagId, $deletedTagId]
            );
        }

        $this->db->execute("DELETE FROM {$this->prefix}post_tag_rel WHERE tag_id = ?", [$deletedTagId]);

        foreach ($postIds as $postId) {
            $tagNames = $this->getPostTagNames($postId);
            $this->db->execute(
                "UPDATE {$this->prefix}posts SET tags = ?, updated_at = updated_at WHERE id = ?",
                [implode(', ', $tagNames), $postId]
            );
        }
    }

    /**
     * @return array<int,string>
     */
    private function getPostTagNames(int $postId): array
    {
        if ($postId <= 0) {
            return [];
        }

        $rows = $this->db->get_results(
            "SELECT t.name
             FROM {$this->prefix}post_tags t
             INNER JOIN {$this->prefix}post_tag_rel ptr ON ptr.tag_id = t.id
             WHERE ptr.post_id = ?
             ORDER BY t.name ASC",
            [$postId]
        ) ?: [];

        $names = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row->name ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @return array<int, array{name:string, slug:string}>
     */
    private function normalizeTagInput(string|array $rawTags): array
    {
        return PostTags::parse($rawTags);
    }

    private function syncPostTags(int $postId, string|array $rawTags): void
    {
        if ($postId <= 0) {
            return;
        }

        $tags = $this->normalizeTagInput($rawTags);

        $this->db->execute(
            "DELETE FROM {$this->prefix}post_tag_rel WHERE post_id = ?",
            [$postId]
        );

        if ($tags === []) {
            return;
        }

        // Zuordnung nach dem Namen, ohne vorhandene Schlagwörter umzubenennen (4.4.6): Das gehört in die Schlagwort-Verwaltung.
        foreach (array_unique(PostTags::ensure($this->db, array_column($tags, 'name'))) as $tagId) {
            $this->db->execute(
                "INSERT IGNORE INTO {$this->prefix}post_tag_rel (post_id, tag_id) VALUES (?, ?)",
                [$postId, $tagId]
            );
        }
    }

    /** Vor der Transaktion anlegen: Darin sähe ein zweiter Blick ein eben von jemand anderem angelegtes Schlagwort nicht. */
    private function ensurePostTags(string|array $rawTags): void
    {
        PostTags::ensure($this->db, array_column($this->normalizeTagInput($rawTags), 'name'));
    }

    private function serializeTagsForLegacyColumn(string|array $rawTags): string
    {
        $tags = $this->normalizeTagInput($rawTags);

        if ($tags === []) {
            return '';
        }

        // Schreibweise des vorhandenen Schlagworts, damit Textspalte und Zuordnung gleich bleiben.
        $names = array_column($tags, 'name');
        $stored = PostTags::find($this->db, $names);

        return implode(', ', array_unique(array_map(static fn (string $name): string => (string) ($stored[$name]['name'] ?? $name), $names)));
    }

    /**
     * @param mixed $additionalCategoryIds
     * @return array<int,int>
     */
    private function normalizeSelectedCategoryIds(int $primaryCategoryId, mixed $additionalCategoryIds): array
    {
        $requestedIds = [];
        if ($primaryCategoryId > 0) {
            $requestedIds[] = $primaryCategoryId;
        }

        foreach ((array) $additionalCategoryIds as $categoryId) {
            if (!is_scalar($categoryId) && $categoryId !== null) {
                continue;
            }
            $normalizedId = (int) $categoryId;
            if ($normalizedId > 0) {
                $requestedIds[] = $normalizedId;
            }
        }

        if ($requestedIds === []) {
            return [];
        }

        return $this->getExistingCategoryIds(array_values(array_unique($requestedIds)));
    }

    /**
     * @param array<int,int> $categoryIds
     * @return array<int,int>
     */
    private function getExistingCategoryIds(array $categoryIds): array
    {
        $categoryIds = array_values(array_unique(array_filter(array_map('intval', $categoryIds), static fn(int $id): bool => $id > 0)));
        if ($categoryIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
        $rows = $this->db->get_results(
            "SELECT id FROM {$this->prefix}post_categories WHERE id IN ({$placeholders})",
            $categoryIds
        ) ?: [];

        $existing = [];
        foreach ($rows as $row) {
            $existing[(int) ($row->id ?? 0)] = true;
        }

        return array_values(array_filter($categoryIds, static fn(int $id): bool => isset($existing[$id])));
    }

    /**
     * @param int|null $primaryCategoryId Hauptkategorie, wenn die Zeile des Beitrags schon gelesen ist
     * @return array<int,int>
     */
    private function getPostCategoryIds(int $postId, ?int $primaryCategoryId = null): array
    {
        if ($postId <= 0) {
            return [];
        }

        $tableExists = $this->db->tableExists($this->prefix . 'post_category_rel');
        $categoryIds = [];

        if ($tableExists) {
            $rows = $this->db->get_results(
                "SELECT category_id FROM {$this->prefix}post_category_rel WHERE post_id = ? ORDER BY id ASC",
                [$postId]
            ) ?: [];

            foreach ($rows as $row) {
                $categoryId = (int) ($row->category_id ?? 0);
                if ($categoryId > 0) {
                    $categoryIds[] = $categoryId;
                }
            }
        }

        $primaryCategoryId ??= (int) ($this->db->get_var(
            "SELECT category_id FROM {$this->prefix}posts WHERE id = ? LIMIT 1",
            [$postId]
        ) ?: 0);

        if ($primaryCategoryId > 0) {
            array_unshift($categoryIds, $primaryCategoryId);
        }

        return array_values(array_unique(array_filter($categoryIds, static fn(int $id): bool => $id > 0)));
    }

    /**
     * @param array<int,int> $categoryIds
     */
    private function syncPostCategories(int $postId, array $categoryIds): void
    {
        if ($postId <= 0) {
            return;
        }

        $tableExists = $this->db->tableExists($this->prefix . 'post_category_rel');
        if (!$tableExists) {
            return;
        }

        $categoryIds = $this->getExistingCategoryIds($categoryIds);
        $this->db->execute(
            "DELETE FROM {$this->prefix}post_category_rel WHERE post_id = ?",
            [$postId]
        );

        foreach ($categoryIds as $categoryId) {
            $this->db->execute(
                "INSERT IGNORE INTO {$this->prefix}post_category_rel (post_id, category_id) VALUES (?, ?)",
                [$postId, $categoryId]
            );
        }
    }

    private function getCurrentCategorySlug(int $categoryId): string
    {
        if ($categoryId <= 0) {
            return '';
        }

        return trim((string) ($this->db->get_var(
            "SELECT slug FROM {$this->prefix}post_categories WHERE id = ? LIMIT 1",
            [$categoryId]
        ) ?: ''));
    }

    private function getCurrentCategorySlugEn(int $categoryId): string
    {
        if ($categoryId <= 0) {
            return '';
        }

        return trim((string) ($this->db->get_var(
            "SELECT slug_en FROM {$this->prefix}post_categories WHERE id = ? LIMIT 1",
            [$categoryId]
        ) ?: ''));
    }

    private function getCurrentTagSlug(int $tagId): string
    {
        if ($tagId <= 0) {
            return '';
        }

        return trim((string) ($this->db->get_var(
            "SELECT slug FROM {$this->prefix}post_tags WHERE id = ? LIMIT 1",
            [$tagId]
        ) ?: ''));
    }

    private function getCurrentTagSlugEn(int $tagId): string
    {
        if ($tagId <= 0) {
            return '';
        }

        return trim((string) ($this->db->get_var(
            "SELECT slug_en FROM {$this->prefix}post_tags WHERE id = ? LIMIT 1",
            [$tagId]
        ) ?: ''));
    }

    /**
     * Legt Archiv-Weiterleitungen je Sprache an, wenn sich der effektive Slug ändert.
     *
     * DE nutzt immer den Haupt-Slug; EN nutzt den EN-Slug und fällt sonst auf den Haupt-Slug zurück.
     *
     * @return array<int, string>
     */
    private function createLocalizedTaxonomyArchiveRedirects(string $archiveType, string $oldSlug, string $newSlug, string $oldSlugEn = '', string $newSlugEn = ''): array
    {
        $details = $this->createTaxonomyArchiveRedirectsIfNeeded($archiveType, $oldSlug, $newSlug, 'de');

        $locales = function_exists('cms_get_archive_locales') ? cms_get_archive_locales() : ['de'];
        if (in_array('en', array_map('strval', $locales), true)) {
            $effectiveOldEn = $oldSlugEn !== '' ? $oldSlugEn : $oldSlug;
            $effectiveNewEn = $newSlugEn !== '' ? $newSlugEn : $newSlug;
            $details = array_merge(
                $details,
                $this->createTaxonomyArchiveRedirectsIfNeeded($archiveType, $effectiveOldEn, $effectiveNewEn, 'en')
            );
        }

        return array_values(array_unique($details));
    }

    private function createTaxonomyArchiveRedirectsIfNeeded(string $archiveType, string $oldSlug, string $newSlug, ?string $locale = null): array
    {
        $redirectPairs = $this->getTaxonomyArchiveRedirectPairs($archiveType, $oldSlug, $newSlug, $locale);
        if ($redirectPairs === []) {
            return [];
        }

        $notes = $archiveType === 'tag'
            ? 'Automatisch bei Tag-Slug-Änderung angelegt'
            : 'Automatisch bei Kategorie-Slug-Änderung angelegt';

        foreach ($redirectPairs as $redirectPair) {
            RedirectService::getInstance()->createAutomaticRedirect(
                (string) ($redirectPair['source_path'] ?? ''),
                (string) ($redirectPair['target_path'] ?? ''),
                $notes
            );
        }

        return $this->buildTaxonomyRedirectDetails($archiveType, $oldSlug, $newSlug, $redirectPairs);
    }

    /**
     * @return array<int, array{source_path:string,target_path:string}>
     */
    private function getTaxonomyArchiveRedirectPairs(string $archiveType, string $oldSlug, string $newSlug, ?string $locale = null): array
    {
        $oldSlug = $this->normalizeSlug($oldSlug);
        $newSlug = $this->normalizeSlug($newSlug);

        if ($oldSlug === '' || $newSlug === '' || $oldSlug === $newSlug) {
            return [];
        }

        if (!function_exists('cms_get_archive_locales') || !function_exists('cms_get_archive_base')) {
            return [];
        }

        $pairs = [];
        $seenPaths = [];
        $locales = $locale !== null ? [$locale] : cms_get_archive_locales();

        foreach ($locales as $archiveLocale) {
            $archiveBase = trim((string) cms_get_archive_base($archiveType, (string) $archiveLocale), '/');
            if ($archiveBase === '') {
                continue;
            }

            $sourcePath = '/' . $archiveBase . '/' . $oldSlug;
            $targetPath = '/' . $archiveBase . '/' . $newSlug;

            if (isset($seenPaths[$sourcePath])) {
                continue;
            }

            $seenPaths[$sourcePath] = true;
            $pairs[] = [
                'source_path' => $sourcePath,
                'target_path' => $targetPath,
            ];
        }

        return $pairs;
    }

    /**
     * @param array<int, array{source_path:string,target_path:string}> $redirectPairs
     * @return array<int, string>
     */
    private function buildTaxonomyRedirectDetails(string $archiveType, string $oldSlug, string $newSlug, array $redirectPairs): array
    {
        $oldSlug = $this->normalizeSlug($oldSlug);
        $newSlug = $this->normalizeSlug($newSlug);

        if ($redirectPairs === [] || $oldSlug === '' || $newSlug === '') {
            return [];
        }

        $details = array_map(
            static fn(array $redirectPair): string => (string) ($redirectPair['source_path'] ?? '') . ' → ' . (string) ($redirectPair['target_path'] ?? ''),
            $redirectPairs
        );

        $details[] = $archiveType === 'tag'
            ? 'Legacy-/Theme-Links mit ?tag=' . $oldSlug . ' bleiben weiterhin auf den aktuellen Archiv-Slug auflösbar.'
            : 'Legacy-/Theme-Links mit ?category=' . $oldSlug . ' bleiben weiterhin auf den aktuellen Archiv-Slug auflösbar.';
        $details[] = 'Die Redirect-Regeln werden weiter zentral über den Redirect-Manager geführt.';

        return $details;
    }

    /**
     * @param array<string, string> $postDates
     */
    /** FUN-410-47: Schalter „Weiterleitung bei Slug-Änderung automatisch“ (SEO → Technisches SEO); Standard an. */
    private static function autoSlugRedirectEnabled(): bool
    {
        return !function_exists('get_option') || (string) get_option('seo_technical_auto_redirect_slug', '1') !== '0';
    }

    private function createSlugRedirectIfNeeded(string $oldSlug, string $newSlug, string $oldLocalizedSlug = '', string $newLocalizedSlug = '', array $postDates = []): void
    {
        if (!self::autoSlugRedirectEnabled()) {
            return;
        }
        $oldSlug = trim($oldSlug);
        $newSlug = trim($newSlug);
        $oldLocalizedSlug = trim($oldLocalizedSlug);
        $newLocalizedSlug = trim($newLocalizedSlug);

        $permalinkService = PermalinkService::getInstance();
        $publishedAt = (string)($postDates['published_at'] ?? '');
        $createdAt = (string)($postDates['created_at'] ?? '');
            $targetPublishedAt = (string)($postDates['target_published_at'] ?? $publishedAt);
            $targetCreatedAt = (string)($postDates['target_created_at'] ?? $createdAt);

        if ($oldSlug !== '' && $newSlug !== '' && $oldSlug !== $newSlug) {
            $oldPath = $permalinkService->buildPostPathFromValues($oldSlug, $publishedAt, $createdAt);
                $newPath = $permalinkService->buildPostPathFromValues($newSlug, $targetPublishedAt, $targetCreatedAt);

            RedirectService::getInstance()->createAutomaticRedirect(
                $oldPath,
                $newPath,
                'Automatisch bei Beitrags-Slug-Änderung angelegt'
            );

            $legacyOldPath = $permalinkService->getLegacyPostPath($oldSlug);
            if ($legacyOldPath !== $oldPath) {
                RedirectService::getInstance()->createAutomaticRedirect(
                    $legacyOldPath,
                    $newPath,
                    'Legacy-Weiterleitung bei Beitrags-Slug-Änderung angelegt'
                );
            }
        }

        foreach (ContentLocalizationService::getInstance()->getContentLocales() as $locale) {
            if ($locale === 'de') {
                continue;
            }

            $sourceSlug = $locale === 'en' && $oldLocalizedSlug !== '' ? $oldLocalizedSlug : $oldSlug;
            $targetSlug = $locale === 'en' && $newLocalizedSlug !== '' ? $newLocalizedSlug : $newSlug;

            if ($sourceSlug === '' || $targetSlug === '' || $sourceSlug === $targetSlug) {
                continue;
            }

            $localizedOldPath = $permalinkService->buildPostPathFromValues($sourceSlug, $publishedAt, $createdAt, $locale);
                $localizedNewPath = $permalinkService->buildPostPathFromValues($targetSlug, $targetPublishedAt, $targetCreatedAt, $locale);
            RedirectService::getInstance()->createAutomaticRedirect(
                $localizedOldPath,
                $localizedNewPath,
                'Automatisch bei lokalisiertem Beitrags-Slug angelegt'
            );

            $localizedLegacyOldPath = $permalinkService->getLegacyPostPath($sourceSlug, $locale);
            if ($localizedLegacyOldPath !== $localizedOldPath) {
                RedirectService::getInstance()->createAutomaticRedirect(
                    $localizedLegacyOldPath,
                    $localizedNewPath,
                    'Legacy-Weiterleitung bei lokalisiertem Beitrags-Slug angelegt'
                );
            }
        }
    }
}
}
