<?php
/**
 * Page Manager
 * 
 * Handles Pages, Content, Revisions and Search
 * 
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

use CMS\Services\Access\ContentAccess;
use CMS\Services\Access\ContentColumnWatch;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentStatus;
use CMS\Services\ContentEditPermission;
use CMS\Services\EditorJs\EditorJsBlockIdentity;

if (!defined('ABSPATH')) {
    exit;
}

class PageManager
{
    /**
     * Release-Prüfung 4.1.0 (PERF, batch:9): Höchstzahl gespeicherter Revisionen je Seite, wie bei Beiträgen
     * (PostRevisionService::MAX_REVISIONS_PER_POST). Ältere Snapshots werden nach jedem Speichern entfernt.
     */
    public const MAX_REVISIONS_PER_PAGE = 30;

    private static ?self $instance = null;
    private Database $db;
    private string $prefix;
    
    /**
     * Singleton instance
     */
    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->db->runSchemaOnce('page_manager', __FILE__, fn (): bool => $this->ensureColumns() && $this->ensureRevisionColumns());
    }

    /**
     * Migrate: add hide_title column if missing (safe for existing installs)
     */
    private function ensureColumns(): bool
    {
        try {
            $columns = [
                'slug_en' => "ALTER TABLE {$this->prefix}pages ADD COLUMN slug_en VARCHAR(200) DEFAULT NULL AFTER slug",
                'hide_title' => "ALTER TABLE {$this->prefix}pages ADD COLUMN hide_title TINYINT(1) NOT NULL DEFAULT 0",
                'show_title_toc' => "ALTER TABLE {$this->prefix}pages ADD COLUMN show_title_toc TINYINT(1) NOT NULL DEFAULT 0 AFTER hide_title",
                'featured_image' => "ALTER TABLE {$this->prefix}pages ADD COLUMN featured_image VARCHAR(500) DEFAULT NULL AFTER show_title_toc",
                'meta_title' => "ALTER TABLE {$this->prefix}pages ADD COLUMN meta_title VARCHAR(255) DEFAULT NULL AFTER featured_image",
                'meta_description' => "ALTER TABLE {$this->prefix}pages ADD COLUMN meta_description TEXT DEFAULT NULL AFTER meta_title",
                'title_en' => "ALTER TABLE {$this->prefix}pages ADD COLUMN title_en VARCHAR(255) DEFAULT NULL AFTER title",
                'content_en' => "ALTER TABLE {$this->prefix}pages ADD COLUMN content_en LONGTEXT DEFAULT NULL AFTER content",
                'category_id' => "ALTER TABLE {$this->prefix}pages ADD COLUMN category_id INT UNSIGNED DEFAULT NULL AFTER author_id",
                'content_updated_at' => "ALTER TABLE {$this->prefix}pages ADD COLUMN content_updated_at DATETIME DEFAULT NULL AFTER published_at",
                // Seitenvorlagen aus theme.json (`page_templates`) samt validierten Zusatzfeldern.
                'page_template' => "ALTER TABLE {$this->prefix}pages ADD COLUMN page_template VARCHAR(80) DEFAULT NULL AFTER category_id",
                'page_meta_json' => "ALTER TABLE {$this->prefix}pages ADD COLUMN page_meta_json TEXT DEFAULT NULL AFTER page_template",
                'custom_fields_json' => "ALTER TABLE {$this->prefix}pages ADD COLUMN custom_fields_json LONGTEXT DEFAULT NULL",
            ];

            foreach ($columns as $column => $sql) {
                if (!$this->db->columnExists($this->prefix . 'pages', $column)) {
                    $this->db->query($sql);
                }
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('pages')->warning('Page schema compatibility columns could not be ensured.', [
                'exception' => $e,
            ]);
            return false;
        }

        return true;
    }

    /**
     * Migrate: expand page revision snapshots for DE/EN compare views.
     */
    private function ensureRevisionColumns(): bool
    {
        try {
            $this->db->query("CREATE TABLE IF NOT EXISTS {$this->prefix}page_revisions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                page_id INT UNSIGNED NOT NULL,
                title VARCHAR(255) NOT NULL,
                title_en VARCHAR(255) DEFAULT NULL,
                slug VARCHAR(200) DEFAULT NULL,
                slug_en VARCHAR(200) DEFAULT NULL,
                content LONGTEXT,
                content_en LONGTEXT,
                excerpt TEXT,
                status VARCHAR(20) DEFAULT NULL,
                author_id INT UNSIGNED,
                content_updated_at DATETIME DEFAULT NULL,
                page_template VARCHAR(80) DEFAULT NULL,
                page_meta_json TEXT DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_page_id (page_id),
                INDEX idx_author (author_id),
                INDEX idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $columns = [
                'title_en' => "ALTER TABLE {$this->prefix}page_revisions ADD COLUMN title_en VARCHAR(255) DEFAULT NULL AFTER title",
                'slug' => "ALTER TABLE {$this->prefix}page_revisions ADD COLUMN slug VARCHAR(200) DEFAULT NULL AFTER title_en",
                'slug_en' => "ALTER TABLE {$this->prefix}page_revisions ADD COLUMN slug_en VARCHAR(200) DEFAULT NULL AFTER slug",
                'content_en' => "ALTER TABLE {$this->prefix}page_revisions ADD COLUMN content_en LONGTEXT AFTER content",
                'status' => "ALTER TABLE {$this->prefix}page_revisions ADD COLUMN status VARCHAR(20) DEFAULT NULL AFTER excerpt",
                'content_updated_at' => "ALTER TABLE {$this->prefix}page_revisions ADD COLUMN content_updated_at DATETIME DEFAULT NULL AFTER author_id",
                'page_template' => "ALTER TABLE {$this->prefix}page_revisions ADD COLUMN page_template VARCHAR(80) DEFAULT NULL AFTER content_updated_at",
                'page_meta_json' => "ALTER TABLE {$this->prefix}page_revisions ADD COLUMN page_meta_json TEXT DEFAULT NULL AFTER page_template",
                'custom_fields_json' => "ALTER TABLE {$this->prefix}page_revisions ADD COLUMN custom_fields_json LONGTEXT DEFAULT NULL",
            ];

            foreach ($columns as $column => $sql) {
                if (!$this->db->columnExists($this->prefix . 'page_revisions', $column)) {
                    $this->db->query($sql);
                }
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('pages')->warning('Page revision compatibility columns could not be ensured.', [
                'exception' => $e,
            ]);
            return false;
        }

        return true;
    }
    
    /**
     * Create Page
     */
    public function createPage(string $title, string $content, string $status, int $authorId, int $hideTitle = 0): int
    {
        // Mit Freigabestufen entsteht auch aus einem Plugin nur ein Entwurf (4.5.1).
        if ($this->needsStages($status)) {
            Logger::instance()->withChannel('pages')->warning('Seite als Entwurf angelegt: Veröffentlichen braucht die Freigabestufen.', ['title' => $title, 'user_id' => ContentEditPermission::currentUserId()]);
            $status = ContentStatus::DRAFT;
        }
        $slug = $this->generateSlug($title);
        // Ensure unique slug
        $originalSlug = $slug;
        $count = 1;
        while ($this->storedPageBySlug($slug) !== null) {
            $slug = $originalSlug . '-' . $count++;
        }
        
        $sql = "INSERT INTO {$this->prefix}pages (title, content, slug, status, hide_title, author_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$title, $content, $slug, $status, $hideTitle, $authorId]);
        
        return (int)$this->db->insert_id();
    }
    
    /**
     * Update Page
     *
     * @return bool false auch dann, wenn die Seite veröffentlicht ist und das angemeldete Konto Änderungen freigeben lassen muss (4.5.0)
     */
    public function updatePage(int $id, array $data): bool
    {
        return ApprovalRunService::exclusive([['type' => 'page', 'id' => $id]], fn (): bool => $this->writePage($id, $data), static fn (): bool => false);
    }

    /** @param array<string, mixed> $data */
    private function writePage(int $id, array $data): bool
    {
        $currentPage = $this->storedPage($id);
        if ($currentPage === null) {
            return false;
        }
        $userId = ContentEditPermission::currentUserId();
        // Aus dem Papierkorb käme die Seite mit ihrem früheren Status zurück.
        $status = (string) (($currentPage['status'] ?? '') === 'trash' ? $currentPage['previous_status'] ?? '' : $currentPage['status'] ?? '');
        if (PublishGate::instance()->holdsBack('page', $status, $userId, (int) ($currentPage['author_id'] ?? 0))) {
            Logger::instance()->withChannel('pages')->warning('Seite nicht geändert: Das Konto darf veröffentlichte Seiten nur über die Arbeitsfassung ändern.', ['page_id' => $id, 'user_id' => $userId]);

            return false;
        }

        // Veröffentlichen ist mit Freigabestufen Sache der letzten Freigabe (4.5.1).
        if ($this->needsStages((string) ($data['status'] ?? ''))) {
            Logger::instance()->withChannel('pages')->warning('Seite nicht geändert: Veröffentlichen braucht die Freigabestufen.', ['page_id' => $id, 'user_id' => $userId]);

            return false;
        }

        // Wer die Seite mit getPage() gelesen hat, schreibt fehlenden Text nicht leer zurück (4.6.1).
        $data = ContentAccess::withoutBlanks($currentPage, $data, 'page');
        if ($data === null) {
            Logger::instance()->withChannel('pages')->warning('Seite nicht geändert: Der neue Text enthält die Blöcke nicht, die das Konto nicht sehen darf.', ['page_id' => $id, 'user_id' => $userId]);

            return false;
        }

        $fields = [];
        $values = [];
        
        foreach ($data as $key => $value) {
            if (in_array($key, ['title', 'title_en', 'content', 'content_en', 'status', 'slug', 'slug_en', 'hide_title', 'show_title_toc', 'featured_image', 'meta_title', 'meta_description', 'category_id', 'content_updated_at', 'page_template', 'page_meta_json', 'custom_fields_json'], true)) {
                $fields[] = "$key = ?";
                $values[] = $value;
            }
        }
        
        if (empty($fields)) {
            return false;
        }

        if ($this->hasTrackedRevisionChanges($currentPage, $data) && !$this->storeRevisionSnapshot($currentPage)) {
            return false;
        }
        
        $fields[] = "updated_at = updated_at";
        $values[] = $id;
        
        $sql = "UPDATE {$this->prefix}pages SET " . implode(', ', $fields) . " WHERE id = ?";
        $stmt = $this->db->prepare($sql);
        if (!$stmt->execute($values)) {
            return false;
        }

        // Aktualisierungsdatum nur bei tatsächlich geänderten Werten setzen, nicht bei bloßem erneuten Speichern.
        // Neue Block-Kennungen allein zählen nicht (4.5.0).
        if ($stmt->rowCount() > 0 && !EditorJsBlockIdentity::onlyIdsDiffer($currentPage, array_intersect_key($data, $currentPage), ['content', 'content_en'])) {
            $this->db->execute("UPDATE {$this->prefix}pages SET updated_at = NOW() WHERE id = ?", [$id]);
        }
        ApprovalRunService::getInstance()->afterEdit('page', $id, $userId);

        return true;
    }

    /** Macht dieser Status eine Seite sichtbar, obwohl das Konto dafür die Freigabestufen braucht? Ohne Stufen nein. */
    private function needsStages(string $status): bool
    {
        $gate = PublishGate::instance();

        return ContentStatus::isPublishing($status) && $gate->hasStages('page') && $gate->holdsBack('page', $status, ContentEditPermission::currentUserId());
    }

    /**
     * Prüft, ob sich revisionsrelevante Inhaltsfelder geändert haben.
     */
    private function hasTrackedRevisionChanges(array $currentPage, array $newData): bool
    {
        foreach (['title', 'title_en', 'slug', 'slug_en', 'content', 'content_en', 'excerpt', 'status', 'content_updated_at', 'page_template', 'page_meta_json', 'custom_fields_json'] as $field) {
            if (!array_key_exists($field, $newData)) {
                continue;
            }

            $old = (string)($currentPage[$field] ?? '');
            $new = (string)$newData[$field];
            if ($old !== $new && (!in_array($field, ['content', 'content_en'], true) || !EditorJsBlockIdentity::same($old, $new))) {
                return true;
            }
        }

        return false;
    }
    
    /**
     * Seite löschen (öffentliche API für Plugins): verschiebt in den Papierkorb.
     *
     * Release-Prüfung 4.1.0 (FUN-410-36): bisher ein direktes DELETE ohne Papierkorb, ohne Lösch-Hooks und ohne
     * Aufräumen der Verwendungsindizes. Endgültiges Löschen läuft über den Papierkorb (Admin oder TrashService).
     */
    public function deletePage(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        $userId = (int) (Auth::getCurrentUser()->id ?? 0);

        return (new \CMS\Services\Trash\PageTrashProvider($this->db))->trash($id, $userId)->ok;
    }

    /**
     * URL-Slug aus einem Titel erzeugen (Umlaut-Umschrift und Akzente über {@see Slug}).
     */
    public function generateSlug(string $title): string
    {
        $slug = Slug::fromText($title);
        return $slug !== '' ? $slug : 'seite';
    }

    /**
     * Seite nach Nummer für Themes und Plugins. Mit Zugriffsregeln (4.6.1) fehlt gesperrter Text wie nach ContentAccess::redact().
     */
    public function getPage(int $id): ?array
    {
        return $this->readable(ContentColumnWatch::within(fn (): ?array => $this->storedPage($id)));
    }

    /**
     * Seite nach Adresse, sonst wie getPage(). Jeder Status; die Sichtbarkeit prüft der Aufrufer.
     */
    public function getPageBySlug(string $slug, string $locale = 'de'): ?array
    {
        return $this->readable(ContentColumnWatch::within(fn (): ?array => $this->storedPageBySlug($slug, $locale)));
    }

    /** @param array<string, mixed>|null $page @return array<string, mixed>|null */
    private function readable(?array $page): ?array
    {
        return $page === null ? null : ContentAccess::delivered($page, 'page');
    }

    /**
     * Seite mit dem ganzen gespeicherten Text, nur für den Kern: Verwaltung, Urteil über den Zugang und Schreibvorgänge (4.6.1). Was davon
     * nach außen geht, muss durch ContentAccess::redact().
     *
     * @return array<string, mixed>|null
     */
    public function storedPage(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM {$this->prefix}pages WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $result = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $result ?: null;
    }
    
    /** Wie storedPage() nach Adresse. @return array<string, mixed>|null */
    public function storedPageBySlug(string $slug, string $locale = 'de'): ?array
    {
        $normalizedLocale = strtolower(trim($locale));
        if ($normalizedLocale === 'en') {
            // Audit 4.3.6 (CORE-08): Trifft der Slug den EN-Slug einer Seite und den DE-Slug einer anderen, gewinnt der EN-Slug
            // (danach die ältere Seite). Ohne ORDER BY entschied die Zeilenreihenfolge des Index-Merge.
            $stmt = $this->db->prepare("SELECT * FROM {$this->prefix}pages WHERE (slug_{$normalizedLocale} = ? OR slug = ?) ORDER BY (slug_{$normalizedLocale} = ?) DESC, id ASC LIMIT 1");
            $stmt->execute([$slug, $slug, $slug]);
        } elseif (($translatedId = $this->translatedPageId($slug, $normalizedLocale)) !== null) {
            $stmt = $this->db->prepare("SELECT * FROM {$this->prefix}pages WHERE id = ? LIMIT 1");
            $stmt->execute([$translatedId]);
        } else {
            $stmt = $this->db->prepare("SELECT * FROM {$this->prefix}pages WHERE slug = ? LIMIT 1");
            $stmt->execute([$slug]);
        }
        $result = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $result ? Services\Content\Translation\TranslationRepository::getInstance()->hydrate('page', $result, $normalizedLocale) : null;
    }

    /** Seite, deren Fassung in einer weiteren Sprache (4.4.0) diese Adresse trägt. */
    private function translatedPageId(string $slug, string $locale): ?int
    {
        return Services\Content\Translation\LocaleRegistry::isTableLocale($locale)
            ? Services\Content\Translation\TranslationRepository::getInstance()->findIdBySlug('page', $slug, $locale)
            : null;
    }

    public function pageMatchesLocaleAvailability(array $page, string $locale): bool
    {
        $locale = strtolower(trim($locale));
        if ($locale === '' || $locale === 'de') {
            return $this->pageHasBaseContent($page);
        }

        return $this->pageHasLocalizedContent($page, $locale);
    }

    private function pageHasBaseContent(array $page): bool
    {
        foreach (['title', 'content'] as $field) {
            if (trim((string) ($page[$field] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    private function pageHasLocalizedContent(array $page, string $locale): bool
    {
        $locale = preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/', $locale) === 1 ? $locale : 'en';
        foreach (['title_' . $locale, 'content_' . $locale] as $field) {
            if (trim((string) ($page[$field] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }
    
    /**
     * Öffentliche Seiten zu einem Suchbegriff. Zugriffsregeln (4.6.1) gelten wie für Gäste, auch für Angemeldete: Gesperrter Text wird
     * nicht durchsucht und kommt leer zurück.
     */
    public function search(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        // Platzhalter im Suchbegriff wörtlich nehmen („%“ lieferte sonst alle Seiten).
        $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query) . '%';
        $readable = ContentAccess::asGuest(static fn (): string => ContentAccess::fullTextSql('', 'page'));
        $readable = $readable === '1 = 1' ? '' : $readable . ' AND ';
        $access = $readable === '' ? '' : ContentAccess::columnsSql('', 'page');
        // Öffentliche Suche: geplante Seiten (published_at in der Zukunft) und interne Spalten
        // wie page_meta_json/author_id nicht ausliefern.
        $stmt = ContentColumnWatch::within(fn (): \PDOStatement|false => $this->db->prepare("SELECT id, slug, slug_en, title, title_en, excerpt, content, content_en, featured_image, meta_title, meta_description, status, created_at, updated_at, published_at{$access} FROM {$this->prefix}pages WHERE (title LIKE ? ESCAPE '!' OR ({$readable}content LIKE ? ESCAPE '!') OR title_en LIKE ? ESCAPE '!' OR ({$readable}content_en LIKE ? ESCAPE '!')) AND " . \cms_post_publication_where() . ' ORDER BY created_at DESC LIMIT 20'));
        $stmt->execute([$term, $term, $term, $term]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($readable === '') {
            return $rows;
        }

        return array_map(
            static fn (array $row): array => array_diff_key($row, ['author_id' => true, 'category_id' => true] + array_flip(array_diff(ContentAccess::INTERNAL_KEYS, [ContentAccess::KEY_STATE]))),
            ContentAccess::asGuest(static fn (): array => ContentAccess::redactRows($rows, 'page'))
        );
    }

    /** Gespeicherten Stand einer Seite als Revision sichern, bevor sie auf anderem Weg überschrieben wird (Import, 4.4.6). */
    public function captureRevision(int $pageId): bool
    {
        $page = $this->db->execute("SELECT * FROM {$this->prefix}pages WHERE id = ?", [$pageId])->fetch(\PDO::FETCH_ASSOC);

        return is_array($page) && $this->storeRevisionSnapshot($page);
    }

    /**
     * Speichert einen Revisions-Snapshot der aktuellen Seite.
     */
    private function storeRevisionSnapshot(array $page): bool
    {
        $pageId = (int)($page['id'] ?? 0);
        if ($pageId <= 0) {
            return false;
        }

        $hasCreatedBy = $this->db->columnExists($this->prefix . 'page_revisions', 'created_by');
        $source = Services\Content\ChangeSource::values($this->db, 'page_revisions');
        $sql = "INSERT INTO {$this->prefix}page_revisions (page_id, title, title_en, slug, slug_en, content, content_en, excerpt, status, author_id, content_updated_at, page_template, page_meta_json, custom_fields_json"
            . ($hasCreatedBy ? ', created_by' : '') . ($source !== [] ? ', source' : '')
            . ") VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . ($hasCreatedBy ? ', ?' : '') . ($source !== [] ? ', ?' : '') . ")";
        $stmt = $this->db->prepare($sql);

        $params = [
            $pageId,
            (string)($page['title'] ?? ''),
            (string)($page['title_en'] ?? ''),
            (string)($page['slug'] ?? ''),
            (string)($page['slug_en'] ?? ''),
            (string)($page['content'] ?? ''),
            (string)($page['content_en'] ?? ''),
            (string)($page['excerpt'] ?? ''),
            (string)($page['status'] ?? 'draft'),
            (int)($page['author_id'] ?? 0),
                trim((string)($page['content_updated_at'] ?? '')) ?: null,
            trim((string)($page['page_template'] ?? '')) ?: null,
            trim((string)($page['page_meta_json'] ?? '')) ?: null,
            trim((string)($page['custom_fields_json'] ?? '')) ?: null,
        ];
        if ($hasCreatedBy) {
            $currentUserId = (int) (\CMS\Auth::instance()->currentUser()->id ?? 0);
            $params[] = $currentUserId > 0 ? $currentUserId : null;
        }
        array_push($params, ...array_values($source));

        if (!$stmt->execute($params)) {
            return false;
        }

        $this->pruneRevisions($pageId);

        return true;
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:9): Behält nur die letzten MAX_REVISIONS_PER_PAGE Revisionen einer
     * Seite (über idx_page_id). Ein Fehler beim Aufräumen bricht das Speichern nicht ab.
     */
    private function pruneRevisions(int $pageId): void
    {
        $inTransaction = $this->db->getPdo()->inTransaction();
        try {
            $oldestKeptId = (int) $this->db->get_var(
                "SELECT id FROM {$this->prefix}page_revisions WHERE page_id = ? ORDER BY id DESC LIMIT 1 OFFSET " . (self::MAX_REVISIONS_PER_PAGE - 1),
                [$pageId]
            );
            if ($oldestKeptId > 0) {
                $this->db->execute(
                    "DELETE FROM {$this->prefix}page_revisions WHERE page_id = ? AND id < ?",
                    [$pageId, $oldestKeptId]
                );
            }
        } catch (\Throwable $e) {
            // Ein Deadlock hat die umgebende Transaktion schon verworfen: Weiterschreiben speicherte nur noch die Hälfte (4.4.6).
            if ($inTransaction && Services\Community\Support\Transaction::isRetryable($e)) {
                throw $e;
            }
            \CMS\Logger::instance()->withChannel('admin.pages')->warning('Alte Seitenrevisionen konnten nicht bereinigt werden.', [
                'page_id' => $pageId,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Gespeicherte Revisionen einer Seite. Wer die Seite wegen einer Zugriffsregel (4.6.1) nicht ganz lesen darf, bekommt keine.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRevisions(int $pageId): array
    {
        $revisions = ContentColumnWatch::within(fn (): array => $this->storedRevisions($pageId));
        $page = $revisions !== [] ? ContentColumnWatch::within(fn (): ?array => $this->storedPage($pageId)) : null;
        if ($page === null || !ContentAccess::decide($page, 'page')->isFull()) {
            return [];
        }

        // Frühere Fassungen können Blöcke tragen, die nur andere sehen. Über sie urteilt der heutige Stand der Seite.
        $current = array_intersect_key($page, ['id' => 1, 'author_id' => 1, 'status' => 1]);

        return array_map(static fn (array $row): array => array_replace($row, array_diff_key(array_intersect_key(ContentAccess::delivered($current + $row + $page, 'page'), $row), $current)), $revisions);
    }

    /** Revisionen mit dem ganzen Text, nur für den Kern. @return array<int, array<string, mixed>> */
    public function storedRevisions(int $pageId): array
    {
        if ($pageId <= 0) {
            return [];
        }

        $source = Services\Content\ChangeSource::available($this->db, 'page_revisions') ? ', pr.source' : '';
        $sql = "SELECT pr.id,
                       pr.page_id,
                       pr.title,
                       pr.title_en,
                       pr.slug,
                       pr.slug_en,
                       pr.content,
                       pr.content_en,
                       pr.excerpt,
                       pr.status,
                       pr.author_id,
                       pr.content_updated_at,
                       pr.page_template,
                       pr.page_meta_json,
                       pr.custom_fields_json,
                       pr.created_at,
                       u.username,
                       u.display_name{$source}
                FROM {$this->prefix}page_revisions pr
                LEFT JOIN {$this->prefix}users u ON pr.author_id = u.id
                WHERE pr.page_id = ?
                ORDER BY pr.created_at DESC, pr.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$pageId]);
        $revisions = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return $revisions ?: [];
    }
}
