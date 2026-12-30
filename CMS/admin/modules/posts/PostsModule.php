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
use CMS\Slug;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\PostTags;
use CMS\Services\Content\SponsoredContentService;
use CMS\Services\ContentLocalizationService;
use CMS\Services\ContentMediaPlacementService;
use CMS\Services\FeatureHooks\SponsoredContentHooks;
use CMS\Services\PermalinkService;
use CMS\Services\PostPublishChecklistService;
use CMS\Services\PostRevisionService;
use CMS\Services\RedirectService;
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

    private function addOwnershipFilter(array &$where, array &$params, string $alias = 'p'): void
    {
        if ($this->canManageAllPosts()) {
            return;
        }

        $userId = $this->currentUserId();
        $where[] = "{$alias}.author_id = ?";
        $params[] = $userId;
    }

    private function canAccessPost(int $id): bool
    {
        if ($this->canManageAllPosts()) {
            return true;
        }

        $authorId = $this->db->get_var(
            "SELECT author_id FROM {$this->prefix}posts WHERE id = ? LIMIT 1",
            [$id]
        );

        return $authorId !== null && (int) $authorId === $this->currentUserId();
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
        $currentDateTime = date('Y-m-d H:i:s');
        $visibilityWhere = [];
        $visibilityParams = [];
        $this->addOwnershipFilter($visibilityWhere, $visibilityParams);
        // Audit 4.3.6 (PERF-03): die sieben Zähler der Kopfzeile in einer Abfrage (vorher je Status ein COUNT).
        $countRow = $this->db->get_row(
            "SELECT
                COALESCE(SUM(CASE WHEN p.status <> 'trash' THEN 1 ELSE 0 END), 0) AS total,
                COALESCE(SUM(CASE WHEN p.status = 'trash' THEN 1 ELSE 0 END), 0) AS trash,
                COALESCE(SUM(CASE WHEN " . cms_post_publication_where('p') . " THEN 1 ELSE 0 END), 0) AS published,
                COALESCE(SUM(CASE WHEN p.status = 'published' AND p.published_at IS NOT NULL AND p.published_at > ? THEN 1 ELSE 0 END), 0) AS scheduled,
                COALESCE(SUM(CASE WHEN p.status = 'draft' THEN 1 ELSE 0 END), 0) AS drafts,
                COALESCE(SUM(CASE WHEN p.status = 'pending' THEN 1 ELSE 0 END), 0) AS pending,
                COALESCE(SUM(CASE WHEN p.status = 'private' THEN 1 ELSE 0 END), 0) AS private
             FROM {$this->prefix}posts p" . ($visibilityWhere !== [] ? ' WHERE ' . implode(' AND ', $visibilityWhere) : ''),
            array_merge([$currentDateTime], $visibilityParams)
        );
        $counts = [];
        foreach (['total', 'published', 'scheduled', 'pending', 'drafts', 'private', 'trash'] as $countKey) {
            $counts[$countKey] = (int) ($countRow->{$countKey} ?? 0);
        }

        $statusFilter   = $this->normalizeListStatus((string)($_GET['status'] ?? ''));
        $categoryFilter = $this->normalizeExistingCategoryId((int)($_GET['category'] ?? 0));
        $search         = $this->sanitizeSearchTerm((string)($_GET['q'] ?? ''));
        // Filter „Nur Anzeigen“ (4.3.5, S-02): Vorauswahl per LIKE auf die kanonische Schreibweise von `_cms.sponsored`
        // (kein JSON-SQL, MySQL/MariaDB-neutral), danach Prüfung in PHP.
        $sponsoredFilter = is_scalar($_GET['sponsored'] ?? null) && (string) $_GET['sponsored'] === '1';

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
            } elseif ($statusFilter === 'draft' || $statusFilter === 'pending') {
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

        $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        // Im Papierkorb ist der Slug geparkt (`__trashed-<id>`); angezeigt wird der ursprüngliche.
        $slugSelect = $isTrashView && $slugParking
            ? "COALESCE(NULLIF(p.trash_slug, ''), p.slug) AS slug, COALESCE(NULLIF(p.trash_slug_en, ''), p.slug_en) AS slug_en"
            : 'p.slug, p.slug_en';

        // Audit 4.3.6 (PERF-03): seitenweise statt fest der neuesten 200 Einträge. Ohne Kategorie, Suche und Anzeigenfilter
        // steht die Gesamtzahl schon in den Zählern; sonst eine Zählung mit denselben Bedingungen.
        $perPage = \CMS\Http\ListPagination::perPage($_GET['per_page'] ?? null);
        $requestedPage = \CMS\Http\ListPagination::page($_GET['page'] ?? 1);
        $countKeyByStatus = ['' => 'total', 'published' => 'published', 'scheduled' => 'scheduled', 'draft' => 'drafts', 'pending' => 'pending', 'private' => 'private', 'trash' => 'trash'];
        if ($categoryFilter === 0 && $search === '' && !$sponsoredFilter && isset($countKeyByStatus[$statusFilter])) {
            $filteredTotal = $counts[$countKeyByStatus[$statusFilter]];
        } else {
            $filteredTotal = (int) $this->db->get_var("SELECT COUNT(*) FROM {$postsFrom} {$whereClause}", array_merge($fromParams, $params));
        }
        $paging = \CMS\Http\ListPagination::resolve($filteredTotal, $requestedPage, $perPage);

        $posts = $this->db->get_results(
                "SELECT p.id, p.title, p.title_en, {$slugSelect}, p.status, p.category_id, p.published_at, p.created_at, p.updated_at,
                    p.previous_status, p.trashed_at, p.post_meta_json,
                    u.display_name AS author,
                    c.name AS category_name,
                    tu.display_name AS trashed_by_name
             FROM {$postsFrom}
             LEFT JOIN {$this->prefix}users u ON p.author_id = u.id
             LEFT JOIN {$this->prefix}post_categories c ON p.category_id = c.id
             LEFT JOIN {$this->prefix}users tu ON p.trashed_by = tu.id
             {$whereClause}
             ORDER BY " . ($isTrashView ? 'p.trashed_at DESC, p.id DESC' : 'p.created_at DESC, p.id DESC') . "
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
            'editors'    => $isTrashView ? [] : EditLockService::getInstance()->activeEditors(EditLockService::TYPE_POST, array_column($postRows, 'id'), $this->currentUserId()),
            'categories' => $categories,
            'counts'     => $counts,
            'pagination' => $paging,
            'filter'     => $statusFilter,
            'catFilter'  => $categoryFilter,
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
        }

        $postData = $post ? (array)$post : null;

        $categories = $this->db->get_results(
            "SELECT id, name, slug, parent_id, sort_order FROM {$this->prefix}post_categories ORDER BY sort_order ASC, name ASC"
        ) ?: [];

        $tags = $this->db->get_results(
            "SELECT id, name, slug FROM {$this->prefix}post_tags ORDER BY name ASC"
        ) ?: [];

        $postTags = [];
        if ($postData !== null) {
            $postTags = $this->db->get_results(
                "SELECT t.id, t.name, t.slug
                 FROM {$this->prefix}post_tags t
                 INNER JOIN {$this->prefix}post_tag_rel ptr ON ptr.tag_id = t.id
                 WHERE ptr.post_id = ?
                 ORDER BY t.name ASC",
                [(int)($postData['id'] ?? 0)]
            ) ?: [];
        }

        return [
            'post'       => $postData,
            'isNew'      => $post === null,
            'categories' => $this->categoryViewModelBuilder->buildOrderedCategoryOptions(array_map(fn($c) => (array)$c, $categories)),
            'assignedCategoryIds' => $postData !== null ? $this->getPostCategoryIds((int) ($postData['id'] ?? 0)) : [],
            'tags'       => array_map(fn($t) => (array)$t, $tags),
            'postTags'   => array_map(fn($t) => (array)$t, $postTags),
            'postTemplates' => $this->getPostTemplateDefinitions(),
            'seoMeta'    => $id !== null ? SEOService::getInstance()->getContentMeta('post', $id) : SEOService::getInstance()->getContentMeta('post', 0),
            'revisions'  => $postData !== null ? $this->listPostRevisions((int) ($postData['id'] ?? 0)) : [],
            // Gespeicherter Veröffentlichungszustand (bleibt beim Inline-Rendern nach Fehlern unverändert).
            'storedPublishState' => $postData !== null
                ? ['status' => (string) ($postData['status'] ?? ''), 'published_at' => $postData['published_at'] ?? null]
                : null,
        ];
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

        $existing = $this->db->get_row(
            "SELECT title, excerpt, meta_title, meta_description, author_display_name, author_display_url,
                    post_template, post_meta_json, published_at, content_updated_at
             FROM {$this->prefix}posts WHERE id = ? LIMIT 1",
            [$id]
        );
        if (!$existing) {
            return $this->save($post, $userId);
        }

        $keep = static function (string $key, mixed $value) use (&$post): void {
            if (!array_key_exists($key, $post)) {
                $post[$key] = $value;
            }
        };

        $keep('author_display_name', (string) ($existing->author_display_name ?? ''));
        $keep('author_display_url', (string) ($existing->author_display_url ?? ''));
        $keep('post_template', (string) ($existing->post_template ?? ''));
        // Wie das Admin-Formular: Listenfelder als Zeilen-Text übergeben, findUnexpectedNonScalarInput()
        // lässt in post_meta nur skalare Werte zu.
        $existingMeta = json_decode((string) ($existing->post_meta_json ?? ''), true);
        $existingMeta = is_array($existingMeta) ? $existingMeta : [];
        // Reservierter Kernblock (`_cms`, z. B. Kennzeichnung „Anzeige“) ist kein Vorlagenfeld; er bleibt über den
        // Speicherfilter aus der gespeicherten Zeile erhalten.
        unset($existingMeta[SponsoredContentService::META_NAMESPACE]);
        foreach ($existingMeta as $metaKey => $metaValue) {
            if (is_array($metaValue)) {
                $existingMeta[$metaKey] = implode("\n", array_map(
                    static fn(mixed $line): string => is_scalar($line) ? (string) $line : '',
                    $metaValue
                ));
            } elseif (!is_scalar($metaValue) && $metaValue !== null) {
                unset($existingMeta[$metaKey]);
            }
        }
        $keep('post_meta', $existingMeta);

        // Zusatzkategorien (Hauptkategorie kommt aus dem Formular).
        $primaryCategoryId = (int) ($post['category_id'] ?? 0);
        $keep('additional_category_ids', array_values(array_filter(
            $this->getPostCategoryIds($id),
            static fn(int $categoryId): bool => $categoryId !== $primaryCategoryId
        )));

        foreach (['published_at' => 'publish', 'content_updated_at' => 'content_updated'] as $column => $prefix) {
            $timestamp = strtotime((string) ($existing->{$column} ?? ''));
            if ($timestamp !== false && !empty($existing->{$column})) {
                $keep($prefix . '_date', date('Y-m-d', $timestamp));
                $keep($prefix . '_time', date('H:i', $timestamp));
            }
        }

        // Meta-Titel/-Beschreibung nur nachziehen, wenn sie bisher automatisch Titel/Auszug entsprachen.
        $existingMetaTitle = trim((string) ($existing->meta_title ?? ''));
        if ($existingMetaTitle !== '' && $existingMetaTitle !== trim((string) ($existing->title ?? ''))) {
            $post['meta_title'] = $existingMetaTitle;
        }
        $existingMetaDescription = trim((string) ($existing->meta_description ?? ''));
        if ($existingMetaDescription !== '' && $existingMetaDescription !== trim((string) ($existing->excerpt ?? ''))) {
            $post['meta_description'] = $existingMetaDescription;
        }

        // SEO-Metadaten (Canonical, Robots, Open Graph, Twitter, Schema, Sitemap) werden in save()
        // komplett aus $post neu geschrieben – Bestand übernehmen.
        try {
            foreach (SEOService::getInstance()->getContentMeta('post', $id) as $key => $value) {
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
        $result = EditLockService::getInstance()->guardedSave(
            EditLockService::TYPE_POST,
            $post,
            $userId,
            fn (): array => $this->persist($post, $userId, $revisionType),
            static function () use ($id): void {
                PostRevisionService::getInstance()->captureBaseline($id, null, false);
            }
        );
        if (($result['code'] ?? '') === 'edit_conflict') {
            $result['edit_conflict']['revision_stored'] = $this->keepRejectedInput($post, $id, $userId);
        }

        return $result;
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

    /** @return array<string,mixed> */
    /**
     * Live-Vorschau (4.4.0, V44-03): der Beitrag, wie er nach dem Speichern aussähe. Gleiche Aufbereitung der Felder wie in persist(),
     * aber ohne Schreiben, Hooks und Medienverschiebung; halb getippte Datumsangaben und Feldwerte zählen noch nicht.
     *
     * @param array<string, mixed> $post
     * @return array{row: array<string, mixed>}|array{error: string}
     */
    public function previewRow(array $post, int $userId): array
    {
        if ($this->findUnexpectedNonScalarInput(array_diff_key($post, [CustomFieldService::FIELD_VALUES => true]), ['additional_category_ids', 'post_meta']) !== '') {
            return ['error' => 'Die Vorschau konnte das Formular nicht lesen. Bitte die Seite neu laden.'];
        }
        $id = (int) ($post['id'] ?? 0);
        $stored = $id > 0 ? (array) ($this->db->get_row("SELECT * FROM {$this->prefix}posts WHERE id = ? LIMIT 1", [$id]) ?: []) : [];
        if ($id > 0 && ($stored === [] || !$this->canAccessPost($id))) {
            return ['error' => 'Dieser Beitrag ist nicht verfügbar.'];
        }
        if (($stored['status'] ?? '') === 'trash') {
            return ['error' => TrashSupport::t('trash.edit.blocked')];
        }
        $now = date('Y-m-d H:i:s');
        $row = $stored + ['id' => 0, 'author_id' => $userId, 'created_at' => $now, 'updated_at' => $now, 'views' => 0, 'allow_comments' => 1, 'title_en' => '', 'slug_en' => null, 'content_en' => '', 'excerpt_en' => '', 'title' => '', 'slug' => '', 'content' => '', 'excerpt' => ''];

        $suffix = strtolower(trim((string) ($post['editor_locale'] ?? 'de'))) === 'en' ? '_en' : '';
        foreach ($stored === [] ? ['', '_en'] : [$suffix] as $field) {
            $row['title' . $field] = $this->sanitizePlainText($this->collapseLineBreaks((string) ($post['title' . $field] ?? '')), 255);
            $row['content' . $field] = $this->preserveOriginalEditorContentIfUnchanged($post['content' . $field] ?? '', $post['content' . $field . '_original'] ?? '');
            $row['excerpt' . $field] = $this->sanitizePlainText((string) ($post['excerpt' . $field] ?? ''), 2000);
            $row['slug' . $field] = $this->normalizeSlug(trim((string) ($post['slug' . $field] ?? '')), 255);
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
        $row['custom_fields_json'] = CustomFieldService::getInstance()->applyInput('post', $post, isset($stored['custom_fields_json']) ? (string) $stored['custom_fields_json'] : null, false, true)['json'];

        return ['row' => $row];
    }

    private function persist(array $post, int $userId, string $revisionType): array
    {
        $invalidInputField = $this->findUnexpectedNonScalarInput(array_diff_key($post, [CustomFieldService::FIELD_VALUES => true]), ['additional_category_ids', 'post_meta']);
        if ($invalidInputField !== '') {
            return ['success' => false, 'error' => 'Ungültige Eingabe für das Feld „' . $invalidInputField . '“. Bitte die Seite neu laden und erneut speichern.'];
        }

        $id         = (int)($post['id'] ?? 0);
        $editorLocale = in_array(strtolower(trim((string) ($post['editor_locale'] ?? 'de'))), ['de', 'en'], true)
            ? strtolower(trim((string) ($post['editor_locale'] ?? 'de')))
            : 'de';
        $existingPost = $id > 0
            ? (array) ($this->db->get_row("SELECT title, title_en, slug, slug_en, content, content_en, excerpt, excerpt_en, author_id, custom_fields_json, meta_title, meta_description, published_at, expires_at, content_updated_at FROM {$this->prefix}posts WHERE id = ? LIMIT 1", [$id]) ?: [])
            : [];
        if ($id > 0 && !$this->canAccessPost($id)) {
            return ['success' => false, 'error' => 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
        }
        if ($this->isPostTrashed($id)) {
            return ['success' => false, 'error' => TrashSupport::t('trash.edit.blocked')];
        }
        // Titel sind einzeilig (Editor nutzt eine Textarea) – Zeilenumbrüche werden zu Leerzeichen.
        $title      = $this->sanitizePlainText($this->collapseLineBreaks((string)($post['title'] ?? '')), 255);
        $slug       = trim((string)($post['slug'] ?? ''));
        $slugEn     = trim((string)($post['slug_en'] ?? ''));
        $defaultStatus = function_exists('get_option') ? (string)get_option('setting_post_default_status', 'draft') : 'draft';
        if (!in_array($defaultStatus, ['published', 'draft', 'private'], true)) {
            $defaultStatus = 'draft';
        }

        $status     = in_array((string)($post['status'] ?? ''), ['published', 'draft', 'private', 'pending'], true) ? (string)$post['status'] : $defaultStatus;
        // „Veröffentlichen“/„Planen“ in der Editor-Kopfleiste setzen den Zielstatus unabhängig vom Statusfeld.
        $publishIntent = strtolower(trim(is_scalar($post['publish_intent'] ?? null) ? (string) $post['publish_intent'] : ''));
        if (!in_array($publishIntent, ['publish', 'schedule', 'submit'], true)) {
            $publishIntent = '';
        }
        if ($publishIntent === 'submit') {
            // „Zur Prüfung einreichen“ (Vier-Augen-Prinzip): speichern und einreichen; ein Datum bleibt für die Freigabe stehen.
            $status = 'pending';
            $publishIntent = '';
        } elseif ($publishIntent !== '') {
            $status = 'published';
        }
        $content    = $this->preserveOriginalEditorContentIfUnchanged($post['content'] ?? '', $post['content_original'] ?? '');
        $titleEn    = $this->sanitizePlainText($this->collapseLineBreaks((string)($post['title_en'] ?? '')), 255);
        $contentEn  = $this->preserveOriginalEditorContentIfUnchanged($post['content_en'] ?? '', $post['content_en_original'] ?? '');
        $excerpt    = $this->sanitizePlainText((string)($post['excerpt'] ?? ''), 2000);
        $excerptEn  = $this->sanitizePlainText((string)($post['excerpt_en'] ?? ''), 2000);
        $categoryId = (int)($post['category_id'] ?? 0);
        $assignedCategoryIds = $this->normalizeSelectedCategoryIds($categoryId, $post['additional_category_ids'] ?? []);
        if ($categoryId <= 0 && $assignedCategoryIds !== []) {
            $categoryId = (int) ($assignedCategoryIds[0] ?? 0);
        }
        $featuredImage = $this->sanitizeMediaReference((string)($post['featured_image'] ?? ''));
        $featuredImageTempPath = $this->sanitizeMediaReference((string)($post['featured_image_temp_path'] ?? ''));
        $publishDateRaw = trim((string)($post['publish_date'] ?? ''));
        $publishTimeRaw = trim((string)($post['publish_time'] ?? ''));
        $metaTitle  = $this->sanitizePlainText((string)($post['meta_title'] ?? ''), 255);
        $metaDesc   = $this->sanitizePlainText((string)($post['meta_description'] ?? ''), 2000);
        $keepSeo = $existingPost !== [] && !SEOService::formIsComplete($post);
        if ($keepSeo) {
            $metaTitle = (string) ($existingPost['meta_title'] ?? '');
        }
        // Die Meta-Beschreibung steht im Beitragseditor weit hinter der SEO-Karte, das Kennzeichen deckt sie nicht ab.
        if ($existingPost !== [] && ($keepSeo || !isset($post['meta_description']))) {
            $metaDesc = (string) ($existingPost['meta_description'] ?? '');
        }
        $authorDisplayName = $this->sanitizeAuthorDisplayName((string)($post['author_display_name'] ?? ''));
        $authorDisplayUrl = $this->sanitizeAuthorDisplayUrl((string)($post['author_display_url'] ?? ''));
        $postTemplates = $this->getPostTemplateDefinitions();
        $postTemplate = $this->sanitizePostTemplate((string)($post['post_template'] ?? ''), $postTemplates);
        $postMetaJson = $this->sanitizePostTemplateMeta($post['post_meta'] ?? [], $postTemplate, $postTemplates);
        $rawTags    = $post['tags'] ?? '';

        if ($id > 0 && $existingPost === []) {
            return ['success' => false, 'error' => 'Der Beitrag existiert nicht mehr. Bitte Liste neu laden.'];
        }

        if ($editorLocale === 'en' && $existingPost !== []) {
            $title = $this->sanitizePlainText((string) ($existingPost['title'] ?? ''), 255);
            $slug = trim((string) ($existingPost['slug'] ?? ''));
            $content = $existingPost['content'] ?? '';
            $excerpt = $this->sanitizePlainText((string) ($existingPost['excerpt'] ?? ''), 2000);
        }

        if ($editorLocale === 'de' && $existingPost !== []) {
            $titleEn = $this->sanitizePlainText((string) ($existingPost['title_en'] ?? ''), 255);
            $slugEn = trim((string) ($existingPost['slug_en'] ?? ''));
            $contentEn = $existingPost['content_en'] ?? '';
            $excerptEn = $this->sanitizePlainText((string) ($existingPost['excerpt_en'] ?? ''), 2000);
        }

        $slugEn     = $this->normalizeSlug($slugEn, 255);
        $slugSource = $slug !== ''
            ? $slug
            : ($slugEn !== ''
                ? $slugEn
                : $this->generateSlug($title !== '' ? $title : $titleEn));
        $slug       = $this->normalizeSlug($slugSource, 255);
        $legacyTags = $this->serializeTagsForLegacyColumn($rawTags);

        if ($title === '' && $titleEn === '') {
            return ['success' => false, 'error' => 'Bitte mindestens einen deutschen oder englischen Titel angeben.'];
        }

        if ($slug === '') {
            return ['success' => false, 'error' => 'Bitte einen gültigen Slug angeben.'];
        }

        if ($categoryId > 0 && !$this->categoryExists($categoryId)) {
            return ['success' => false, 'error' => 'Die ausgewählte Kategorie existiert nicht mehr.'];
        }

        if ($this->isSlugTaken($slug, $id)) {
            return ['success' => false, 'error' => 'Dieser Slug ist bereits vergeben.' . \CMS\Services\Content\Translation\TranslationRepository::getInstance()->trashNote('post', $slug, $id)];
        }

        if ($slugEn !== '' && $this->isLocalizedSlugTaken($slugEn, $id)) {
            return ['success' => false, 'error' => 'Dieser englische Slug ist bereits vergeben.' . \CMS\Services\Content\Translation\TranslationRepository::getInstance()->trashNote('post', $slugEn, $id)];
        }

        // Datums- und Checklistenprüfung vor dem Verschieben temporärer Medien: abgelehnte
        // Speichervorgänge sollen keine Dateien bewegen, auf die das Formular noch verweist.
        $publishedAtInput = $this->normalizePublishedAtInput($publishDateRaw, $publishTimeRaw);
        if ($publishedAtInput['error'] !== null) {
            return ['success' => false, 'error' => (string) $publishedAtInput['error']];
        }

        $contentUpdatedAtInput = $this->normalizeContentUpdatedAtInput(
            trim((string) ($post['content_updated_date'] ?? '')),
            trim((string) ($post['content_updated_time'] ?? ''))
        );
        if ($contentUpdatedAtInput['error'] !== null) {
            return ['success' => false, 'error' => (string) $contentUpdatedAtInput['error']];
        }
        $publishedAtInput['value'] = ContentExpiryService::keepSeconds($publishedAtInput['value'], $existingPost['published_at'] ?? null);
        $contentUpdatedAtInput['value'] = ContentExpiryService::keepSeconds($contentUpdatedAtInput['value'], $existingPost['content_updated_at'] ?? null);
        $treatUpdateAsNew = !empty($post['treat_update_as_new']);
        if ($treatUpdateAsNew && $contentUpdatedAtInput['value'] === null) {
            return ['success' => false, 'error' => 'Bitte zuerst ein Aktualisierungsdatum angeben, um den Beitrag als neu zu behandeln.'];
        }

        // Redaktionskalender: „Geplantes Datum“ prüfen; gespeichert wird es über FeatureHooks\EditorialCalendarHooks.
        $plannedAtInput = \CMS\Services\EditorialCalendarService::normalizePlannedAtInput(
            is_scalar($post['planned_date'] ?? null) ? (string) $post['planned_date'] : '',
            is_scalar($post['planned_time'] ?? null) ? (string) $post['planned_time'] : ''
        );
        if ($plannedAtInput['error'] !== null) {
            return ['success' => false, 'error' => (string) $plannedAtInput['error']];
        }

        // Ablauf- und Prüfdaten (4.1.0, 3c): prüfen, gespeichert wird über FeatureHooks\ContentExpiryHooks.
        $dateInputs = [
            ContentExpiryService::normalizeInput(is_scalar($post['expires_date'] ?? null) ? (string) $post['expires_date'] : '', is_scalar($post['expires_time'] ?? null) ? (string) $post['expires_time'] : '', 'Ablaufdatum'),
            ContentExpiryService::normalizeInput(is_scalar($post['review_due_date'] ?? null) ? (string) $post['review_due_date'] : '', '', 'Wiedervorlage'),
        ];
        foreach ($dateInputs as $expiryInput) {
            if ($expiryInput['error'] !== null) {
                return ['success' => false, 'error' => (string) $expiryInput['error']];
            }
        }

        // Zu lange Adressen passen nicht in die Datenbank (4.4.6): vor dem Verschieben von Medien ablehnen.
        $seoError = $keepSeo ? null : SeoMetaRepository::lengthError($post);
        if ($seoError !== null) {
            return ['success' => false, 'error' => $seoError];
        }

        // Kennzeichnung „Anzeige“ (4.3.5, S-02): eine ungültige Sponsor-URL lehnt das Speichern ab, statt sie still zu
        // verwerfen; übernommen wird die Gruppe über FeatureHooks\SponsoredContentHooks.
        $sponsoredInput = SponsoredContentService::getInstance()->normalizeInput($post);
        if ($sponsoredInput['error'] !== null) {
            return ['success' => false, 'error' => (string) $sponsoredInput['error']];
        }

        if ($publishIntent === 'schedule' && !$this->isFutureDateTime($publishedAtInput['value'])) {
            return ['success' => false, 'error' => 'Zum Planen bitte Datum und Uhrzeit in der Zukunft wählen.'];
        }

        $existing = $id > 0
            ? $this->db->get_row("SELECT slug, slug_en, status, published_at, created_at FROM {$this->prefix}posts WHERE id = ? LIMIT 1", [$id])
            : null;

        // Vier-Augen-Prinzip (4.1.0, 3a): ohne Veröffentlichungsrecht – oder bei eigenen Inhalten, wenn eine zweite
        // Person freigeben muss – wird aus „Veröffentlichen“/„Planen“/„Privat“ eine Einreichung zur Prüfung.
        $workflow = ContentWorkflow::instance();
        $currentStatus = (string) ($existing->status ?? '');
        $workflowAuthorId = $id > 0 ? (int) ($existingPost['author_id'] ?? 0) : $userId;
        $canPublishPost = $workflow->canPublish(
            ContentWorkflow::TYPE_POST,
            $userId,
            $workflowAuthorId,
            null,
            $currentStatus === ContentStatus::PENDING ? $workflow->lastSubmitterId(ContentWorkflow::TYPE_POST, $id) : 0
        );
        $statusDecision = ContentWorkflow::resolveSaveStatus($status, $currentStatus, $canPublishPost);
        $status = $statusDecision['status'];
        $submittedForReview = $statusDecision['downgraded'];
        if ($submittedForReview) {
            $publishIntent = '';
        }
        // SEC-410-28: Ein freigegebener, geplanter Beitrag behält seinen Termin, wenn das Konto nicht veröffentlichen
        // darf – sonst ließe er sich im Editor (wie bis SEC-410-14 im Kalender) sofort veröffentlichen oder umplanen.
        if ($existing !== null && $status === ContentStatus::PUBLISHED
            && PostPublishChecklistService::getInstance()->isScheduled(['status' => (string) $existing->status, 'published_at' => $existing->published_at])
            && !ContentWorkflow::canPublishWith(ContentWorkflow::TYPE_POST, $userId, $workflowAuthorId, static fn (string $cap): bool => Auth::instance()->hasCapability($cap), false)) {
            $publishedAtInput['value'] = (string) $existing->published_at;
            $publishIntent = '';
            $treatUpdateAsNew = false;
        }
        $workflowComment = ContentWorkflow::cleanComment(is_scalar($post['workflow_comment'] ?? null) ? (string) $post['workflow_comment'] : '');
        $treatAsNewPublishedAt = $id > 0 && $treatUpdateAsNew ? $contentUpdatedAtInput['value'] : null;

        $checklistError = $this->checkPublishChecklist(
            $status,
            $this->resolveTargetPublishedAt($status, $publishedAtInput['value'], $existing, $publishIntent, $treatAsNewPublishedAt),
            $existing,
            $featuredImage !== '' ? $featuredImage : $featuredImageTempPath,
            $metaDesc,
            $categoryId
        );
        if ($checklistError !== null) {
            return $checklistError;
        }

        // Ablaufdatum vor der Veröffentlichung (4.4.6); ohne Feld im Formular gilt das gespeicherte. Autosave meldet nichts.
        $expiresAt = array_key_exists('expires_date', $post) ? $dateInputs[0]['value'] : (string) ($existingPost['expires_at'] ?? '');
        $expiryError = $revisionType === PostRevisionService::TYPE_AUTOSAVE ? null : ContentExpiryService::instance()->publishError(
            $status,
            $expiresAt,
            $this->resolveTargetPublishedAt($status, $publishedAtInput['value'], $existing, $publishIntent, $treatAsNewPublishedAt)
        );
        if ($expiryError !== null) {
            return ['success' => false, 'error' => $expiryError];
        }

        // Eigene Felder (4.4.0, V44-01): prüfen vor dem Verschieben temporärer Medien. Pflichtfelder gelten erst beim Einreichen
        // und Veröffentlichen; Autosave überspringt halb getippte Werte.
        $isCustomFieldAutosave = $revisionType === PostRevisionService::TYPE_AUTOSAVE;
        $customFields = CustomFieldService::getInstance()->applyInput(
            'post',
            $post,
            isset($existingPost['custom_fields_json']) ? (string) $existingPost['custom_fields_json'] : null,
            !$isCustomFieldAutosave && $status !== ContentStatus::DRAFT,
            $isCustomFieldAutosave
        );
        if ($customFields['error'] !== null) {
            return ['success' => false, 'error' => $customFields['error']];
        }

        // Autosave verschiebt keine temporären Medien: Der geöffnete Editor verweist weiter auf die
        // temp-URLs; erst das manuelle Speichern (mit Neuladen des Editors) verschiebt sie.
        $isAutosave = $revisionType === PostRevisionService::TYPE_AUTOSAVE;
        // EditorJS vergibt bei jedem Speichern einen neuen Zeitstempel („time“). Bei einem Autosave ohne
        // inhaltliche Änderung (z. B. ausgelöst durch nicht-semantische DOM-Mutationen im Editor) bleibt der
        // gespeicherte JSON-String erhalten – Zeile und updated_at bleiben dann unverändert.
        if ($isAutosave && $existingPost !== []) {
            $content = $this->keepStoredEditorContentWhenBlocksUnchanged((string) $content, (string) ($existingPost['content'] ?? ''));
            $contentEn = $this->keepStoredEditorContentWhenBlocksUnchanged((string) $contentEn, (string) ($existingPost['content_en'] ?? ''));
        }
        try {
            if (!$isAutosave) {
                $contentMediaPlacement = ContentMediaPlacementService::getInstance();
                [$content, $contentEn] = $contentMediaPlacement->relocateTemporaryContentMediaBatch([$content, $contentEn], 'post', $slug);
                $featuredImage = $contentMediaPlacement->relocateTemporaryFeaturedImage($featuredImage, $featuredImageTempPath, 'post', $slug);
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.posts')->warning('Temporäre Beitragsmedien konnten beim Speichern nicht vollständig verarbeitet werden.', [
                'post_id' => $id,
                'slug' => $slug,
                'featured_image' => $featuredImage,
                'featured_image_temp_path' => $featuredImageTempPath,
                'exception' => $e->getMessage(),
            ]);
        }

        $savePayload = [
            'title' => $title,
            'title_en' => $titleEn,
            'slug' => $slug,
            'slug_en' => $slugEn !== '' ? $slugEn : null,
            'content' => $content,
            'content_en' => $contentEn,
            'excerpt' => $excerpt,
            'excerpt_en' => $excerptEn,
            'status' => $status,
            'category_id' => $categoryId ?: null,
            'featured_image' => $featuredImage,
            'tags' => $legacyTags,
            'meta_title' => $metaTitle,
            'meta_description' => $metaDesc,
            'author_display_name' => $authorDisplayName,
            'author_display_url' => $authorDisplayUrl,
            'post_template' => $postTemplate,
            'post_meta_json' => $postMetaJson,
            'custom_fields_json' => $customFields['json'],
            'published_at' => $publishedAtInput['value'],
            'content_updated_at' => $contentUpdatedAtInput['value'],
        ];

        $filteredPayload = Hooks::applyFilters('cms_prepare_post_save_payload', $savePayload, $post, $id, $userId);
        if (is_array($filteredPayload)) {
            $savePayload = array_merge($savePayload, $filteredPayload);
        }
        // Auch ein Filter darf das Freigaberecht nicht umgehen.
        $filteredStatus = (string) ($savePayload['status'] ?? $status);
        if (!ContentStatus::isEditable($filteredStatus)) {
            $filteredStatus = $status;
        }
        $filteredDecision = ContentWorkflow::resolveSaveStatus($filteredStatus, $currentStatus, $canPublishPost);
        $savePayload['status'] = $filteredDecision['status'];
        $submittedForReview = $submittedForReview || $filteredDecision['downgraded'];

        $categoryIdsToSave = $assignedCategoryIds !== [] ? $assignedCategoryIds : ($savePayload['category_id'] !== null ? [(int) $savePayload['category_id']] : []);
        try {
            $seoService = SEOService::getInstance();
            if ($id > 0) {
                $resolvedPublishedAt = $this->resolveTargetPublishedAt((string) $savePayload['status'], $savePayload['published_at'], $existing, $publishIntent, $treatAsNewPublishedAt);
                // Erneut mit den endgültigen Werten (nach Medienverschiebung und Filter cms_prepare_post_save_payload).
                $checklistError = $this->checkPublishChecklist(
                    (string) $savePayload['status'],
                    $resolvedPublishedAt,
                    $existing,
                    (string) $savePayload['featured_image'],
                    (string) $savePayload['meta_description'],
                    (int) ($savePayload['category_id'] ?? 0)
                );
                if ($checklistError !== null) {
                    return $checklistError;
                }

                // Bestandsbeiträge ohne Revision aus 4.0.0: bisherigen Stand vor dem Überschreiben sichern.
                $revisionService = PostRevisionService::getInstance();
                if (!$revisionService->hasTrackedRevisions($id)) {
                    $currentRevisionSource = $revisionService->buildSnapshotFromPost($id);
                    $revisionComparisonPayload = $savePayload;
                    $revisionComparisonPayload['published_at'] = $resolvedPublishedAt;
                    if (
                        $currentRevisionSource !== null
                        && $this->hasTrackedPostRevisionChanges($currentRevisionSource, $revisionComparisonPayload)
                        && !$revisionService->captureBaseline($id, $currentRevisionSource)
                    ) {
                        return $this->failResult(
                            'posts.revision.snapshot_failed',
                            'Beitragsrevision konnte vor dem Speichern nicht gesichert werden.',
                            null,
                            ['post_id' => $id]
                        );
                    }
                }

                // Alles oder nichts (4.4.6): Ein halb gespeicherter Beitrag wäre etwa ohne sein „noindex“ öffentlich.
                $this->ensurePostTags($rawTags);
                Transaction::run($this->db, function () use ($savePayload, $resolvedPublishedAt, $id, $keepSeo, $seoService, $post, $rawTags, $categoryIdsToSave): void {
                    $saveStatement = $this->db->execute(
                        "UPDATE {$this->prefix}posts 
                         SET title = ?, title_en = ?, slug = ?, slug_en = ?, content = ?, content_en = ?, excerpt = ?, excerpt_en = ?, status = ?,
                             category_id = ?, featured_image = ?, tags = ?,
                             meta_title = ?, meta_description = ?, author_display_name = ?, author_display_url = ?, post_template = ?, post_meta_json = ?, custom_fields_json = ?, published_at = ?,
                             content_updated_at = ?,
                             updated_at = updated_at
                         WHERE id = ?",
                        [
                            (string)$savePayload['title'],
                            (string)($savePayload['title_en'] ?? ''),
                            (string)$savePayload['slug'],
                            $savePayload['slug_en'],
                            (string)$savePayload['content'],
                            (string)($savePayload['content_en'] ?? ''),
                            (string)$savePayload['excerpt'],
                            (string)($savePayload['excerpt_en'] ?? ''),
                            (string)$savePayload['status'],
                            $savePayload['category_id'],
                            (string)$savePayload['featured_image'],
                            (string)($savePayload['tags'] ?? ''),
                            (string)$savePayload['meta_title'],
                            (string)$savePayload['meta_description'],
                            (string)($savePayload['author_display_name'] ?? ''),
                            (string)($savePayload['author_display_url'] ?? ''),
                            (string)($savePayload['post_template'] ?? 'default'),
                            $savePayload['post_meta_json'],
                            $savePayload['custom_fields_json'],
                            $resolvedPublishedAt,
                            $savePayload['content_updated_at'],
                            $id,
                        ]
                    );
                    // Aktualisierungsdatum nur bei tatsächlich geänderten Werten setzen, nicht bei bloßem erneuten Speichern.
                    if ($saveStatement->rowCount() > 0) {
                        $this->db->execute("UPDATE {$this->prefix}posts SET updated_at = NOW() WHERE id = ?", [$id]);
                    }

                    if (!$keepSeo) {
                        $seoService->saveContentMeta('post', $id, $post);
                    }
                    $this->syncPostTags($id, $rawTags);
                    $this->syncPostCategories($id, $categoryIdsToSave);
                });
                // FUN-410-43: nur für Beiträge, die öffentlich waren, und nie beim Autosave (halb getippte Slugs).
                $wasLive = $existing !== null && PostPublishChecklistService::getInstance()->isLive(['status' => (string) $existing->status, 'published_at' => $existing->published_at]);
                if (!$isAutosave && $wasLive) {
                    $this->createSlugRedirectIfNeeded(
                        (string)($existing->slug ?? ''),
                        $slug,
                        (string)($existing->slug_en ?? ''),
                        (string)($savePayload['slug_en'] ?? ''),
                        [
                            'published_at' => (string)($existing->published_at ?? ''),
                            'created_at' => (string)($existing->created_at ?? ''),
                                'target_published_at' => $resolvedPublishedAt,
                                'target_created_at' => (string)($existing->created_at ?? ''),
                        ]
                    );
                }
                $hookNotice = $this->runSaveHook($id, $savePayload, $post);
                $revision = $this->recordPostRevision($id, $revisionType, $userId);
                $workflowAction = $workflow->recordTransition(ContentWorkflow::TYPE_POST, $id, $currentStatus, (string) $savePayload['status'], $userId, $workflowComment);
                // Autosave betrifft nur Entwürfe (nicht öffentlich) – kein minütliches Leeren des gesamten Caches.
                if (!$isAutosave) {
                    $this->clearContentCacheIfEnabled('post_update', $id);
                }
                return ['success' => true, 'id' => $id, 'status' => (string) $savePayload['status'], 'workflow_action' => $workflowAction, 'message' => $this->appendSponsoredNotice($this->appendRevisionWarning($this->appendWorkflowNotice($this->buildSaveMessage('Beitrag aktualisiert.', $publishIntent, $resolvedPublishedAt), $submittedForReview, $workflowAction), $revision), $id) . $hookNotice . ($keepSeo && !$isAutosave ? SEOService::KEPT_NOTICE : ''), 'revision' => $revision];
            } else {
                $resolvedPublishedAt = $this->resolveTargetPublishedAt((string) $savePayload['status'], $savePayload['published_at'], null, $publishIntent, null);
                $checklistError = $this->checkPublishChecklist(
                    (string) $savePayload['status'],
                    $resolvedPublishedAt,
                    null,
                    (string) $savePayload['featured_image'],
                    (string) $savePayload['meta_description'],
                    (int) ($savePayload['category_id'] ?? 0)
                );
                if ($checklistError !== null) {
                    return $checklistError;
                }

                $this->ensurePostTags($rawTags);
                $newId = Transaction::run($this->db, function () use ($savePayload, $resolvedPublishedAt, $userId, $seoService, $post, $rawTags, $categoryIdsToSave): int {
                    $this->db->execute(
                        "INSERT INTO {$this->prefix}posts
                         (title, title_en, slug, slug_en, content, content_en, excerpt, excerpt_en, status, category_id, featured_image, tags, meta_title, meta_description, author_id, author_display_name, author_display_url, post_template, post_meta_json, custom_fields_json, published_at, content_updated_at, created_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
                        [
                            (string)$savePayload['title'],
                            (string)($savePayload['title_en'] ?? ''),
                            (string)$savePayload['slug'],
                            $savePayload['slug_en'],
                            (string)$savePayload['content'],
                            (string)($savePayload['content_en'] ?? ''),
                            (string)$savePayload['excerpt'],
                            (string)($savePayload['excerpt_en'] ?? ''),
                            (string)$savePayload['status'],
                            $savePayload['category_id'],
                            (string)$savePayload['featured_image'],
                            (string)($savePayload['tags'] ?? ''),
                            (string)$savePayload['meta_title'],
                            (string)$savePayload['meta_description'],
                            $userId,
                            (string)($savePayload['author_display_name'] ?? ''),
                            (string)($savePayload['author_display_url'] ?? ''),
                            (string)($savePayload['post_template'] ?? 'default'),
                            $savePayload['post_meta_json'],
                            $savePayload['custom_fields_json'],
                            $resolvedPublishedAt,
                            $savePayload['content_updated_at'],
                        ]
                    );
                    $newId = (int)$this->db->lastInsertId();
                    $seoService->saveContentMeta('post', $newId, $post);
                    $this->syncPostTags($newId, $rawTags);
                    $this->syncPostCategories($newId, $categoryIdsToSave);

                    return $newId;
                });
                $hookNotice = $this->runSaveHook($newId, $savePayload, $post);
                $revision = $this->recordPostRevision($newId, $revisionType, $userId);
                $workflowAction = $workflow->recordTransition(ContentWorkflow::TYPE_POST, $newId, '', (string) $savePayload['status'], $userId, $workflowComment);
                $this->clearContentCacheIfEnabled('post_create', $newId);
                return ['success' => true, 'id' => $newId, 'status' => (string) $savePayload['status'], 'workflow_action' => $workflowAction, 'message' => $this->appendSponsoredNotice($this->appendRevisionWarning($this->appendWorkflowNotice($this->buildSaveMessage('Beitrag erstellt.', $publishIntent, $resolvedPublishedAt), $submittedForReview, $workflowAction), $revision), $newId) . $hookNotice, 'revision' => $revision];
            }
        } catch (\Throwable $e) {
            return $this->failResult(
                'posts.save.failed',
                'Beitrag konnte nicht gespeichert werden.',
                $e,
                ['post_id' => $id, 'status' => $status, 'category_id' => $categoryId, 'user_id' => $userId]
            );
        }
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

    private function appendWorkflowNotice(string $message, bool $submittedForReview, ?string $workflowAction): string
    {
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
     */
    public function copyGermanToEnglish(int $id, int $userId = 0): array
    {
        return $this->writeEnglish($id, null, $userId);
    }

    /**
     * Übersetzte Texte in die englischen Felder schreiben (XLIFF-Austausch, 4.4.2). Status, Adressen und Termine bleiben.
     *
     * @param array{title: string, content: string, excerpt: string} $texts bereinigter Inhalt
     */
    public function saveEnglishTexts(int $id, array $texts, int $userId = 0): array
    {
        return $this->writeEnglish($id, $texts, $userId);
    }

    /** @param array{title: string, content: string, excerpt: string}|null $texts null = deutsche Fassung kopieren */
    private function writeEnglish(int $id, ?array $texts, int $userId): array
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

            $source = $texts ?? $currentPost;
            $title = $this->sanitizePlainText((string) ($source['title'] ?? ''), 255);
            $content = (string) ($source['content'] ?? '');
            $excerpt = $this->sanitizePlainText((string) ($source['excerpt'] ?? ''), 2000);

            if ($title === '' && trim($content) === '' && $excerpt === '') {
                return ['success' => false, 'error' => 'Der deutsche Beitrag enthält keinen kopierbaren Inhalt.'];
            }

            $newData = [
                'title_en' => $title,
                'content_en' => $this->prepareEditorContentForLanguageCopy($content),
                'excerpt_en' => $excerpt,
            ];

            $comparisonPayload = array_merge($currentPost, $newData);
            if (
                !$revisionService->hasTrackedRevisions($id)
                && $this->hasTrackedPostRevisionChanges($currentPost, $comparisonPayload)
                && !$revisionService->captureBaseline($id, $currentPost)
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
        $guard = $this->guardTrashTarget($id);
        if ($guard !== null) {
            return $guard;
        }

        return $this->trashActions()->trash([$id], $this->currentUserId());
    }

    public function restore(int $id): array
    {
        $guard = $this->guardTrashTarget($id);
        if ($guard !== null) {
            return $guard;
        }

        return $this->trashActions()->restore([$id], $this->currentUserId());
    }

    public function deletePermanently(int $id, bool $confirmed = false): array
    {
        $guard = $this->guardTrashTarget($id);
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

    private function guardTrashTarget(int $id): ?array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige Beitrags-ID.'];
        }

        if (!$this->postExists($id)) {
            return ['success' => false, 'error' => 'Beitrag wurde nicht gefunden oder bereits gelöscht.'];
        }

        if (!$this->canAccessPost($id)) {
            return ['success' => false, 'error' => 'Sie dürfen nur Ihre eigenen Beiträge bearbeiten.'];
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
        $this->addOwnershipFilter($where, $params);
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
     * @return array<string, mixed>
     */
    public function workflowAction(string $action, int $id, string $comment, string $baseVersion = ''): array
    {
        if ($id <= 0 || !$this->canAccessPost($id)) {
            return ['success' => false, 'error' => 'Sie dürfen diesen Beitrag nicht bearbeiten.'];
        }

        return $action !== 'approve' ? $this->runWorkflowAction($action, $id, $comment) : EditVersionGuard::ifUnchanged(
            ContentWorkflow::TYPE_POST . $id,
            $baseVersion,
            // Wartet der Beitrag nicht mehr auf eine Prüfung, meldet das approve().
            static fn (): string => (ContentWorkflow::instance()->statusMap(ContentWorkflow::TYPE_POST, [$id])[$id] ?? '') === ContentStatus::PENDING
                ? EditLockService::getInstance()->version(EditLockService::TYPE_POST, $id) : '',
            fn (): array => $this->runWorkflowAction($action, $id, $comment)
        );
    }

    /** @return array<string, mixed> */
    private function runWorkflowAction(string $action, int $id, string $comment): array
    {
        $workflow = ContentWorkflow::instance();
        $userId = $this->currentUserId();
        // FUN-410-03: Die Freigabe veröffentlicht – dieselbe Checkliste wie beim Speichern und in der Sammelaktion.
        if ($action === 'approve') {
            [, $skipped] = $this->partitionPostsByPublishChecklist([$id]);
            if ($skipped !== []) {
                return ['success' => false, 'error' => 'Freigabe nicht möglich: Die Veröffentlichungs-Checkliste ist nicht erfüllt (Beitragsbild, Meta-Beschreibung, Kategorie, Pflichtfelder).'];
            }
        }
        $result = match ($action) {
            'approve' => $workflow->approve(ContentWorkflow::TYPE_POST, $id, $userId, $comment),
            'return' => $workflow->returnToAuthor(ContentWorkflow::TYPE_POST, $id, $userId, $comment),
            'submit' => $workflow->submit(ContentWorkflow::TYPE_POST, $id, $userId, $comment),
            'comment' => $workflow->addComment(ContentWorkflow::TYPE_POST, $id, $userId, $comment),
            'preview_link' => $workflow->createPreviewLink(ContentWorkflow::TYPE_POST, $id, $userId),
            'preview_revoke' => ['success' => true, 'message' => $workflow->revokePreviewLinks(ContentWorkflow::TYPE_POST, $id, $userId) . ' Vorschau-Link(s) widerrufen.'],
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
        if (!empty($result['success']) && in_array($action, ['approve', 'return', 'submit'], true)) {
            if ($action !== 'submit') {
                $this->recordPostRevision($id, PostRevisionService::TYPE_MANUAL, $userId);
            }
            $this->clearContentCacheIfEnabled('post_workflow_' . $action, $id);
            AuditLogger::instance()->log(
                AuditLogger::CAT_CONTENT,
                'post.workflow.' . $action,
                sprintf('Beitrag #%d: %s', $id, ContentWorkflow::actionLabel(match ($action) {
                    'approve' => ContentWorkflow::ACTION_APPROVED,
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

                    $params = array_merge([(int) ($selectedCategoryIds[0] ?? 0)], $ids);
                    Transaction::run($this->db, function () use ($params, $placeholders, $ids, $selectedCategoryIds): void {
                        $this->db->execute(
                            "UPDATE {$this->prefix}posts SET updated_at = IF(category_id <=> ?, updated_at, NOW()), category_id = ? WHERE id IN ({$placeholders})",
                            array_merge([$params[0]], $params)
                        );
                        foreach ($ids as $postId) {
                            $this->syncPostCategories((int) $postId, $selectedCategoryIds);
                        }
                    });

                    $this->clearContentCacheIfEnabled('post_bulk_set_category', (int) $ids[0]);

                    return ['success' => true, 'message' => count($ids) . ' Beitrag/Beiträge den gewählten Kategorien zugewiesen.'];

                case 'clear_category':
                    Transaction::run($this->db, function () use ($placeholders, $ids): void {
                        $this->db->execute("UPDATE {$this->prefix}posts SET updated_at = IF(category_id IS NULL, updated_at, NOW()), category_id = NULL WHERE id IN ({$placeholders})", $ids);
                        foreach ($ids as $postId) {
                            $this->syncPostCategories((int) $postId, []);
                        }
                    });
                    $this->clearContentCacheIfEnabled('post_bulk_clear_category', (int) $ids[0]);
                    return ['success' => true, 'message' => count($ids) . ' Beitrag/Beiträge aus der Kategorie entfernt.'];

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

                    $this->clearContentCacheIfEnabled('post_bulk_set_author_display_name', (int) $ids[0]);

                    return ['success' => true, 'message' => count($ids) . ' Beitrag/Beiträge mit neuem Autoren-Anzeigenamen aktualisiert.'];

                case 'clear_author_display_name':
                    $this->db->execute("UPDATE {$this->prefix}posts SET updated_at = IF(author_display_name IS NULL, updated_at, NOW()), author_display_name = NULL WHERE id IN ({$placeholders})", $ids);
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
                $this->clearContentCacheIfEnabled('post_category_create', (int) $this->db->lastInsertId());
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

            $this->db->execute("UPDATE {$this->prefix}post_categories SET parent_id = NULL WHERE parent_id = ?", [$id]);
            $this->db->execute("UPDATE {$this->prefix}post_categories SET replacement_category_id = NULL WHERE replacement_category_id = ?", [$id]);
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

            $this->clearContentCacheIfEnabled('post_tag_create', (int) $this->db->lastInsertId());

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
     * Entwürfe werden gespeichert (Revision höchstens alle zehn Minuten). Veröffentlichte, geplante und
     * private Beiträge erhalten nur eine Autosave-Revision, damit ungeprüfte Zwischenstände nicht live gehen.
     *
     * @return array<string,mixed>
     */
    public function autosave(array $post, int $userId): array
    {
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

        if ($status === 'draft' || $status === ContentStatus::PENDING) {
            // Entwürfe und eingereichte Beiträge sind nicht öffentlich: direkt speichern, Status bleibt.
            $post['status'] = $status;
            unset($post['publish_intent'], $post['treat_update_as_new']);
            $result = $this->save($post, $userId, PostRevisionService::TYPE_AUTOSAVE);
            $result['mode'] = 'saved';

            return $result;
        }

        try {
            $snapshot = $this->buildRevisionSnapshotFromInput($post, $id);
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

        $restored = $current;
        foreach (['title', 'title_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'featured_image', 'meta_title', 'meta_description', 'author_display_name', 'author_display_url', 'tags', 'custom_fields_json'] as $field) {
            // NULL = Feld wurde in dieser (älteren) Revision nicht erfasst → aktuellen Wert behalten.
            if (array_key_exists($field, $revision) && $revision[$field] !== null) {
                $restored[$field] = (string) $revision[$field];
            }
        }

        $notice = '';
        $revisionCategoryId = (int) ($revision['category_id'] ?? 0);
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
                'message' => 'Diese Version entspricht bereits dem aktuellen Stand – es wurde nichts geändert.',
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

        return [
            'success' => true,
            'id' => $postId,
            'revision_id' => $record['revision_id'],
            'message' => $this->appendRevisionWarning('Version vom ' . $meta['created_at_label'] . ' wiederhergestellt.' . $notice, $record),
        ];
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
        try {
            return PostRevisionService::getInstance()->record($postId, $type, $userId > 0 ? $userId : null);
        } catch (\Throwable $e) {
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
        if ($submitted === $stored || $submitted === '' || $stored === '') {
            return $submitted;
        }

        $decodedSubmitted = json_decode(trim($submitted), true);
        $decodedStored = json_decode(trim($stored), true);
        if (
            !is_array($decodedSubmitted) || !is_array($decodedSubmitted['blocks'] ?? null)
            || !is_array($decodedStored) || !is_array($decodedStored['blocks'] ?? null)
        ) {
            return $submitted;
        }

        return $decodedSubmitted['blocks'] === $decodedStored['blocks'] ? $stored : $submitted;
    }

    private function preserveOriginalEditorContentIfUnchanged(mixed $submittedValue, mixed $originalValue): string
    {
        $submitted = (string) $submittedValue;
        $original = (string) $originalValue;

        if ($original === '') {
            return $submitted;
        }

        if ($submitted === $original) {
            return $original;
        }

        $decodedSubmitted = json_decode(trim($submitted), true);
        $submittedIsEditorPayload = is_array($decodedSubmitted) && isset($decodedSubmitted['blocks']) && is_array($decodedSubmitted['blocks']);
        $submittedIsFallbackPayload = $submittedIsEditorPayload && (string) ($decodedSubmitted['version'] ?? '') === 'cms-editor-fallback';

        if ($submittedIsEditorPayload && !$submittedIsFallbackPayload) {
            return $submitted;
        }

        $decodedOriginal = json_decode(trim($original), true);
        if (!is_array($decodedOriginal) || !isset($decodedOriginal['blocks']) || !is_array($decodedOriginal['blocks'])) {
            return $submitted;
        }

        if ($this->extractPlainTextFromContentPayload($submitted) === $this->extractPlainTextFromContentPayload($original)) {
            return $original;
        }

        return $submitted;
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
        foreach ($blocks as $index => $block) {
            if (!is_array($block)) {
                continue;
            }

            unset($block['id']);
            if (isset($block['data']['blocks']) && is_array($block['data']['blocks'])) {
                $block['data']['blocks'] = $this->removeEditorBlockIds($block['data']['blocks']);
            }

            $blocks[$index] = $block;
        }

        return $blocks;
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
     * @return array<int,int>
     */
    private function getPostCategoryIds(int $postId): array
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

        $primaryCategoryId = (int) ($this->db->get_var(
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
