<?php
/**
 * Einträge eigener Inhaltstypen lesen (`content_entries`). Jede Abfrage ist an einen Typ gebunden; Schreiben: ContentEntryService.
 *
 * @package CMSv2\Core\Services\Content\Types
 */

declare(strict_types=1);

namespace CMS\Services\Content\Types;

use CMS\Database;
use CMS\Services\Access\AccessSummary;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Access\ContentColumnWatch;
use CMS\Services\AdminLists\ListRegistry;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentEntryRepository
{
    /** Feste Reihenfolge der Verwaltungsliste, die Nummer hält Seiten bei gleichen Werten stabil (4.5.0). */
    private const ADMIN_ORDER = 'e.updated_at DESC, e.id DESC';

    private static ?self $instance = null;

    private Database $db;
    private string $prefix;
    private string $table;
    /** @var array<int, int> Eintrag => Typ, mit dem ihn `find()` in dieser Anfrage gelesen hat */
    private array $found = [];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->table = $this->prefix . 'content_entries';
    }

    /** Eintrag für Themes und Plugins. Mit Zugriffsregeln (4.6.1) fehlt gesperrter Text wie nach ContentAccess::redact(). @return array<string, mixed>|null */
    public function find(ContentTypeDefinition $type, int $id): ?array
    {
        $row = ContentColumnWatch::within(fn (): ?array => $this->stored($type, $id));

        return $row === null ? null : ContentAccess::delivered($row, $type->key);
    }

    /**
     * Eintrag mit dem ganzen gespeicherten Text, nur für den Kern: Verwaltung, Urteil über den Zugang und Schreibvorgänge (4.6.1).
     *
     * @return array<string, mixed>|null
     */
    public function stored(ContentTypeDefinition $type, int $id): ?array
    {
        $row = $id > 0 ? $this->db->get_row("SELECT * FROM {$this->table} WHERE id = ? AND content_type_id = ? LIMIT 1", [$id, $type->id]) : null;
        unset($this->found[$id]);
        if ($row !== null) {
            $this->found = array_slice($this->found, -99, null, true) + [$id => $type->id];
        }

        return $row !== null ? (array) $row : null;
    }

    /** Typ eines Eintrags; Verlauf, Medien- und Vorlagenindex kennen nur die (über alle Typen eindeutige) ID. */
    public function typeOf(int $id): ?ContentTypeDefinition
    {
        $typeId = $id > 0 ? $this->db->get_var("SELECT content_type_id FROM {$this->table} WHERE id = ? LIMIT 1", [$id]) : null;

        return is_numeric($typeId) ? ContentTypeRepository::getInstance()->find((int) $typeId) : null;
    }

    /**
     * Wie `typeOf()`, aber ohne Abfrage, wenn `find()` den Eintrag in dieser Anfrage schon gelesen hat. Ob es ihn noch gibt, sagt erst das
     * nächste Lesen seiner Zeile.
     */
    public function knownTypeOf(int $id): ?ContentTypeDefinition
    {
        return (isset($this->found[$id]) ? ContentTypeRepository::getInstance()->find($this->found[$id]) : null) ?? $this->typeOf($id);
    }

    /**
     * Eintrag zu einem Adressteil. Wie bei Seiten gilt für Englisch zuerst der englische, dann der deutsche Slug.
     *
     * Gesperrter Text fehlt wie in find().
     *
     * @return array<string, mixed>|null jeder Status, die Sichtbarkeit prüft der Aufrufer
     */
    public function findBySlug(ContentTypeDefinition $type, string $slug, string $locale): ?array
    {
        $row = ContentColumnWatch::within(fn (): ?array => $this->storedBySlug($type, $slug, $locale));

        return $row === null ? null : ContentAccess::delivered($row, $type->key);
    }

    /** Wie stored() zu einem Adressteil. @return array<string, mixed>|null */
    public function storedBySlug(ContentTypeDefinition $type, string $slug, string $locale): ?array
    {
        if ($slug === '') {
            return null;
        }
        $row = $locale === 'en'
            ? $this->db->get_row(
                "SELECT e.*, u.display_name AS author_name FROM {$this->table} e LEFT JOIN {$this->prefix}users u ON u.id = e.author_id
                 WHERE e.content_type_id = ? AND (e.slug_en = ? OR e.slug = ?) ORDER BY (e.slug_en = ?) DESC, e.id ASC LIMIT 1",
                [$type->id, $slug, $slug, $slug]
            )
            : (($translatedId = LocaleRegistry::isTableLocale($locale) ? TranslationRepository::getInstance()->findIdBySlug('content_entry', $slug, $locale, $type->id) : null) !== null
            ? $this->db->get_row(
                "SELECT e.*, u.display_name AS author_name FROM {$this->table} e LEFT JOIN {$this->prefix}users u ON u.id = e.author_id
                 WHERE e.content_type_id = ? AND e.id = ? LIMIT 1",
                [$type->id, $translatedId]
            )
            : $this->db->get_row(
                "SELECT e.*, u.display_name AS author_name FROM {$this->table} e LEFT JOIN {$this->prefix}users u ON u.id = e.author_id
                 WHERE e.content_type_id = ? AND e.slug = ? LIMIT 1",
                [$type->id, $slug]
            ));
        if ($row === null) {
            return null;
        }
        $row = TranslationRepository::getInstance()->hydrate('content_entry', (array) $row, $locale);

        // Nur englisch gepflegte Einträge haben keine deutsche Ansicht (wie Seiten).
        return $locale === 'de' && trim((string) $row['title']) === '' ? null : $row;
    }

    /** @param bool $viewer verborgene Einträge mitzählen, die die angemeldete Person lesen darf (4.6.1) */
    public function countPublic(ContentTypeDefinition $type, string $locale, bool $viewer = false): int
    {
        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table} e WHERE " . self::publicWhere($type, $locale, $viewer));
    }

    /**
     * @param bool $viewer wie in countPublic()
     * @return list<array<string, mixed>> neueste zuerst; gesperrter Text fehlt wie in find()
     */
    public function listPublic(ContentTypeDefinition $type, string $locale, int $offset, int $limit, bool $viewer = false): array
    {
        return ContentAccess::redactRows(ContentColumnWatch::within(fn (): array => $this->storedPublic($type, $locale, $offset, $limit, $viewer)), $type->key);
    }

    /**
     * Wie listPublic() mit dem ganzen Text, nur für den Kern: nach der Sprachfassung durch ContentAccess::redactRows() geben.
     *
     * @return list<array<string, mixed>>
     */
    public function storedPublic(ContentTypeDefinition $type, string $locale, int $offset, int $limit, bool $viewer = false): array
    {
        return array_map(static fn (object $row): array => (array) $row, $this->db->get_results(
            "SELECT e.* FROM {$this->table} e WHERE " . self::publicWhere($type, $locale, $viewer) . '
             ORDER BY COALESCE(e.published_at, e.created_at) DESC, e.id DESC LIMIT ' . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset)
        ) ?: []);
    }

    /** Neueste öffentliche Änderung (für die Prüfwerte der Übersicht) oder ''. */
    public function lastPublicChange(ContentTypeDefinition $type, string $locale): string
    {
        return (string) ($this->db->get_var("SELECT MAX(GREATEST(e.updated_at, COALESCE(e.published_at, e.updated_at))) FROM {$this->table} e WHERE " . self::publicWhere($type, $locale)) ?? '');
    }

    /**
     * Adressen für die Sitemap, blockweise nach ID.
     *
     * @return \Generator<int, array<string, mixed>> Zeilen mit id, slug, slug_en, title, has_en, updated_at
     */
    public function publicRows(ContentTypeDefinition $type, int $batch = 500): \Generator
    {
        $lastId = 0;
        do {
            $rows = ContentColumnWatch::within(fn (): array => $this->db->get_results(
                "SELECT e.id, e.slug, e.slug_en, e.title, e.updated_at, e.published_at,
                        (CHAR_LENGTH(TRIM(COALESCE(e.title_en, ''))) > 0 OR CHAR_LENGTH(TRIM(COALESCE(e.content_en, ''))) > 0) AS has_en" . ContentAccess::columnsSql('e', $type->key) . "
                 FROM {$this->table} e WHERE " . self::publicWhere($type, 'en') . ' AND e.id > ? ORDER BY e.id ASC LIMIT ' . max(1, $batch),
                [$lastId]
            ) ?: []);
            foreach ($rows as $row) {
                $lastId = (int) $row->id;
                yield (array) $row;
            }
        } while (count($rows) === $batch);
    }

    /**
     * @param array{status?:string, search?:string, author?:int, scope?:RightsScope|null, access?:string} $filter author > 0: nur Einträge dieses Kontos; scope mit Alias `e`
     * @param string|null $sort Sortierschlüssel aus ListRegistry (4.5.4); null = zuletzt geänderte zuerst
     * @return array{items: list<array<string, mixed>>, total:int, page:int, pages:int}
     */
    public function adminList(ContentTypeDefinition $type, array $filter, int $page, int $perPage, ?string $sort = null): array
    {
        $order = $sort === null ? self::ADMIN_ORDER : ListRegistry::orderSql(ListRegistry::CONTENT_ENTRIES, $sort, ($filter['status'] ?? '') === 'trash');
        [$where, $params] = $this->adminWhere($type, $filter);
        $total = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table} e WHERE {$where}", $params);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $items = $this->db->get_results(
            "SELECT e.id, e.title, e.title_en, e.slug, e.slug_en, e.status, e.author_id, e.published_at, e.updated_at, e.trashed_at, e.trash_slug" . AccessSummary::listColumn('e', $type->key) . ",
                    COALESCE(NULLIF(u.display_name, ''), u.username, '') AS author_name
             FROM {$this->table} e LEFT JOIN {$this->prefix}users u ON u.id = e.author_id
             WHERE {$where} ORDER BY {$order} LIMIT {$perPage} OFFSET " . (($page - 1) * $perPage),
            $params
        ) ?: [];

        return ['items' => array_map(static fn (object $row): array => (array) $row, $items), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @param RightsScope|null $scope Bereich des Kontos mit Alias `e` (4.6.1) @return array<string, int> Status => Anzahl; `all` ohne Papierkorb */
    public function statusCounts(ContentTypeDefinition $type, int $authorId = 0, ?RightsScope $scope = null): array
    {
        [$where, $params] = $this->adminWhere($type, ['status' => 'any', 'author' => $authorId, 'scope' => $scope]);
        $counts = ['all' => 0];
        foreach ($this->db->get_results("SELECT e.status, COUNT(*) AS n FROM {$this->table} e WHERE {$where} GROUP BY e.status", $params) ?: [] as $row) {
            $counts[(string) $row->status] = (int) $row->n;
            $counts['all'] += (string) $row->status !== 'trash' ? (int) $row->n : 0;
        }

        return $counts;
    }

    /** Deutsch und Englisch zusammen: `/en/<slug>` sucht in beiden Spalten und träfe sonst zwei Einträge (wie bei Seiten). */
    public function slugTaken(ContentTypeDefinition $type, string $slug, int $ignoreId): bool
    {
        return (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->table} WHERE content_type_id = ? AND id <> ? AND (slug = ? OR slug_en = ?)",
            [$type->id, $ignoreId, $slug, $slug]
        ) > 0 || TranslationRepository::getInstance()->slugTaken('content_entry', $slug, $ignoreId, null, $type->id);
    }

    /** @return array{0:string, 1:list<mixed>} */
    private function adminWhere(ContentTypeDefinition $type, array $filter): array
    {
        $where = ['e.content_type_id = ?'];
        $params = [$type->id];
        $status = (string) ($filter['status'] ?? '');
        if ($status === '') {
            $where[] = "e.status <> 'trash'";
        } elseif ($status === 'pending' && ($filter['in_review'] ?? []) !== []) {
            // Veröffentlichte Einträge, deren Änderung auf eine Freigabe wartet (4.5.0)
            $where[] = "(e.status = 'pending' OR (e.status <> 'trash' AND e.id IN (" . implode(',', array_map(intval(...), $filter['in_review'])) . ')))';
        } elseif ($status !== 'any') {
            $where[] = 'e.status = ?';
            $params[] = $status;
        }
        if ((int) ($filter['author'] ?? 0) > 0) {
            $where[] = 'e.author_id = ?';
            $params[] = (int) $filter['author'];
        }
        $scope = $filter['scope'] ?? null;
        if ($scope !== null && !$scope->isUnrestricted()) {
            $where[] = $scope->sql;
            array_push($params, ...$scope->params);
        }
        $access = AccessSummary::filterSql('e', $type->key, (string) ($filter['access'] ?? ''));
        if ($access !== null) {
            $where[] = $access;
        }
        $search = trim((string) ($filter['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = '(e.title LIKE ? OR e.title_en LIKE ? OR e.slug LIKE ?)';
            array_push($params, $like, $like, $like);
        }

        return [implode(' AND ', $where), $params];
    }

    /** Öffentlich sichtbar und in der Sprache vorhanden; Englisch zeigt ohne Übersetzung die deutsche Fassung. */
    private static function publicWhere(ContentTypeDefinition $type, string $locale, bool $viewer = false): string
    {
        return 'e.content_type_id = ' . $type->id . ' AND ' . ($viewer ? ContentAccess::listSql('e', $type->key) : \cms_post_publication_where('e'))
            . ($locale === 'de' ? " AND e.title <> ''" : '');
    }
}
