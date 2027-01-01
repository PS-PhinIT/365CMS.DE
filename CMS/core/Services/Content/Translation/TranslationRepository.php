<?php
/**
 * Lesen und Schreiben von `content_translations` (4.4.0, V44-02, D44-04 bis D44-06, D44-20).
 *
 * Eine Zeile je Inhalt und Sprache; Schlüssel ist `entity_type` + `entity_id` + `locale`. Deutsch und Englisch sind Spiegel der
 * Inhaltsspalten (TranslationMirror) und werden für die Ausgabe nicht gelesen. Für alle weiteren Sprachen ist die Tabelle die
 * einzige Quelle: `hydrate()` blendet die Werte als `title_fr`, `content_fr` … in die Zeile des Inhalts ein, sodass
 * ContentLocalizationService sie wie die englischen Spalten verwendet.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Database;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Types\ContentEntryRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class TranslationRepository
{
    public const TABLE = 'content_translations';
    public const REVISION_TABLE = 'content_translation_revisions';

    /** `site_id` ist für mehrere Websites in einer Installation vorgesehen (5.x) und bis dahin immer 1. */
    public const SITE_ID = 1;

    public const DRAFT = 'draft';
    public const PUBLISHED = 'published';

    public const REVISIONS_KEPT = 20;

    /**
     * Übersetzbare Typen. `scope`: Spalte, innerhalb derer Adressen eindeutig sind (Einträge je Inhaltstyp). `columns`: Die
     * Inhaltstabelle hat eigene Spalten für Englisch; sonst steht auch Englisch nur in dieser Tabelle (FeatureTranslation).
     *
     * @var array<string, array{table: string, scope: string, columns: bool}>
     */
    public const TYPES = [
        'post' => ['table' => 'posts', 'scope' => '', 'columns' => true],
        'page' => ['table' => 'pages', 'scope' => '', 'columns' => true],
        'content_entry' => ['table' => 'content_entries', 'scope' => 'content_type_id', 'columns' => true],
        'download' => ['table' => 'downloads_items', 'scope' => '', 'columns' => false],
        'kb_entry' => ['table' => 'kb_entries', 'scope' => '', 'columns' => false],
    ];

    /** In die Inhaltszeile eingeblendete Felder: Feld => Spalte bzw. Schlüssel in `meta_json`. */
    private const FIELDS = ['title' => 'title', 'content' => 'content_json', 'excerpt' => 'excerpt', 'slug' => 'slug'];

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly string $table;
    private readonly string $revisions;

    /** @var array<string, array<string, mixed>|null> veröffentlichte Fassungen dieser Anfrage, `typ:id:sprache` */
    private array $published = [];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->table = $this->db->getPrefix() . self::TABLE;
        $this->revisions = $this->db->getPrefix() . self::REVISION_TABLE;
    }

    /** Steht jede Sprache außer Deutsch, auch Englisch, nur in dieser Tabelle? */
    public static function isTableOnly(string $type): bool
    {
        return (self::TYPES[$type]['columns'] ?? true) === false;
    }

    /** Ist diese Tabelle für Typ und (eingeschaltete) Sprache die einzige Quelle der Texte? */
    public static function storesLocale(string $type, string $locale): bool
    {
        return isset(self::TYPES[$type]) && (LocaleRegistry::isTableLocale($locale) || ($locale === 'en' && self::isTableOnly($type)));
    }

    /** @return list<string> eingeschaltete Sprachen, deren Texte nur in dieser Tabelle stehen */
    public static function localesOf(string $type): array
    {
        return self::isTableOnly($type) ? ['en', ...LocaleRegistry::additional()] : LocaleRegistry::additional();
    }

    /** SQL-Liste der Sprachen, die in den Inhaltsspalten stehen und hier nur gespiegelt sind. */
    private static function mirroredSql(string $type): string
    {
        return self::isTableOnly($type) ? "('de')" : "('de', 'en')";
    }

    /**
     * SQL-Bedingung „in dieser Sprache veröffentlicht“ für Sprachen ohne eigene Spalten.
     *
     * `$alias` ist der Alias der Inhaltstabelle. Typ und Sprache stammen aus festen Listen.
     */
    public static function availabilitySql(string $type, string $alias, string $locale): string
    {
        if (!isset(self::TYPES[$type]) || !isset(LocaleRegistry::KNOWN[$locale]) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            return '1=0';
        }
        $table = Database::instance()->getPrefix() . self::TABLE;

        return "EXISTS (SELECT 1 FROM {$table} ctl WHERE ctl.site_id = " . self::SITE_ID . " AND ctl.entity_type = '{$type}' AND ctl.entity_id = {$alias}.id"
            . " AND ctl.locale = '{$locale}' AND ctl.status = '" . self::PUBLISHED . "')";
    }

    /** ID des Inhalts mit dieser Adresse in der Sprache, sonst null. Nur veröffentlichte Sprachfassungen. */
    public function findIdBySlug(string $type, string $slug, string $locale, int $scopeId = 0): ?int
    {
        if ($slug === '' || !isset(self::TYPES[$type])) {
            return null;
        }
        $id = $this->db->get_var(
            "SELECT entity_id FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND scope_id = ? AND locale = ? AND slug = ? AND status = ? LIMIT 1",
            [self::SITE_ID, $type, $scopeId, $locale, $slug, self::PUBLISHED]
        );

        return $id !== null && (int) $id > 0 ? (int) $id : null;
    }

    /** @return array<string, mixed>|null Fassung unabhängig vom Status (Bearbeitung) */
    public function find(string $type, int $id, string $locale): ?array
    {
        $row = $this->db->execute(
            "SELECT * FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale = ?",
            [self::SITE_ID, $type, $id, $locale]
        )->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? self::decode($row) : null;
    }

    /**
     * Veröffentlichte Fassungen in einer Abfrage laden; danach fragt `published()` die Datenbank nicht mehr.
     *
     * @param array<mixed> $ids
     */
    public function prime(string $type, array $ids, string $locale): void
    {
        $missing = [];
        foreach ($ids as $id) {
            $id = is_numeric($id) ? (int) $id : 0;
            if ($id > 0 && !array_key_exists("{$type}:{$id}:{$locale}", $this->published)) {
                $missing[$id] = $id;
            }
        }
        foreach (array_chunk($missing, 500) as $chunk) {
            foreach ($chunk as $id) {
                $this->published["{$type}:{$id}:{$locale}"] = null;
            }
            $rows = $this->db->execute(
                "SELECT * FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND locale = ? AND status = ? AND entity_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')',
                [self::SITE_ID, $type, $locale, self::PUBLISHED, ...$chunk]
            )->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $row) {
                $this->published["{$type}:" . (int) $row['entity_id'] . ":{$locale}"] = self::decode($row);
            }
        }
    }

    /**
     * Texte weiterer Sprachen eines Inhalts, auch Entwürfe (Verwendungsindizes für Medien, Downloads und wiederverwendbare Blöcke).
     *
     * @return list<string>
     */
    public function texts(string $type, int $id): array
    {
        try {
            return $this->textsOf($type, [$id])[$id] ?? [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Wie `texts()` für mehrere Inhalte (4.5.0). Fehler kommen beim Aufrufer an.
     *
     * @param list<int> $ids
     * @return array<int, list<string>> nur Inhalte mit weiteren Sprachen
     */
    public function textsOf(string $type, array $ids): array
    {
        $texts = [];
        $rows = $ids === [] ? [] : ($this->db->execute(
            "SELECT entity_id, content_json, excerpt, meta_json FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ') AND locale NOT IN ' . self::mirroredSql($type),
            [self::SITE_ID, $type, ...$ids]
        )->fetchAll(\PDO::FETCH_NUM) ?: []);
        foreach ($rows as [$id, $content, $excerpt, $meta]) {
            $texts[(int) $id] = array_merge($texts[(int) $id] ?? [], array_values(array_filter([(string) $content, (string) $excerpt, (string) $meta], static fn (string $text): bool => $text !== '')));
        }

        return $texts;
    }

    /** @return array<string, mixed>|null */
    public function published(string $type, int $id, string $locale): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $this->prime($type, [$id], $locale);

        return $this->published["{$type}:{$id}:{$locale}"] ?? null;
    }

    /**
     * Sprachfassung als `feld_<sprache>` einblenden. Deutsch, Englisch und unbekannte Sprachen bleiben unverändert.
     *
     * Kurztext und SEO-Angaben fallen nicht auf Deutsch zurück: Fehlen sie in der Übersetzung, sind sie leer und die Ausgabe
     * bildet sie aus dem übersetzten Inhalt.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function hydrate(string $type, array $row, string $locale): array
    {
        if (!LocaleRegistry::isTableLocale($locale) || !isset(self::TYPES[$type]) || self::isTableOnly($type) || !empty($row['_translation_' . $locale])) {
            return $row;
        }
        try {
            $translation = $this->published($type, (int) ($row['id'] ?? 0), $locale);
        } catch (\Throwable) {
            // Tabelle fehlt (Update noch nicht abgeschlossen): deutsche Fassung.
            return $row;
        }
        if ($translation === null) {
            return $row;
        }
        foreach (self::FIELDS as $field => $column) {
            $row[$field . '_' . $locale] = (string) ($translation[$column] ?? '');
        }
        foreach (['excerpt', 'meta_title', 'meta_description'] as $field) {
            if (array_key_exists($field, $row)) {
                $row[$field] = '';
            }
        }
        $row['_translation_' . $locale] = 1;

        return $row;
    }

    /**
     * SEO-Angaben der veröffentlichten Fassung (alle Sprachen außer Deutsch, auch Englisch).
     *
     * @return array<string, string>
     */
    public function meta(string $type, int $id, string $locale): array
    {
        try {
            $meta = $this->published($type, $id, $locale)['meta'] ?? [];
        } catch (\Throwable) {
            return [];
        }

        return is_array($meta) ? $meta : [];
    }

    /**
     * Veröffentlichte Sprachen je Inhalt (nur Sprachen ohne eigene Spalten) mit ihrer Adresse.
     *
     * @return array<string, string> Sprache => Slug ('' = wie im Deutschen)
     */
    public function publishedSlugs(string $type, int $id): array
    {
        return $this->publishedSlugsFor($type, [$id])[$id] ?? [];
    }

    /**
     * Wie publishedSlugs() für viele Inhalte, je 500 eine Abfrage (4.4.6, Sitemap).
     *
     * @param list<int> $ids
     * @return array<int, array<string, string>> ID => Sprache => Slug, nur Inhalte mit veröffentlichter Fassung
     */
    public function publishedSlugsFor(string $type, array $ids): array
    {
        $locales = self::localesOf($type);
        $ids = array_filter($ids, static fn (int $id): bool => $id > 0);
        if ($locales === [] || !isset(self::TYPES[$type])) {
            return [];
        }
        $slugs = [];
        try {
            foreach (array_chunk($ids, 500) as $chunk) {
                $rows = $this->db->execute(
                    "SELECT entity_id, locale, slug FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id IN (" . implode(',', array_fill(0, count($chunk), '?'))
                        . ') AND status = ? AND locale IN (' . implode(',', array_fill(0, count($locales), '?')) . ') ORDER BY locale',
                    [self::SITE_ID, $type, ...$chunk, self::PUBLISHED, ...$locales]
                )->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                foreach ($rows as $row) {
                    $slugs[(int) $row['entity_id']][(string) $row['locale']] = (string) $row['slug'];
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return $slugs;
    }

    /** Verwendet ein anderer Inhalt die Adresse in dieser Sprache (oder, ohne `$locale`, in einer der weiteren Sprachen)? */
    public function slugTaken(string $type, string $slug, int $ignoreId, ?string $locale = null, int $scopeId = 0): bool
    {
        if ($slug === '' || ($locale === null && self::localesOf($type) === [])) {
            return false;
        }

        return (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND scope_id = ? AND slug = ? AND entity_id <> ? AND "
                . ($locale !== null ? 'locale = ?' : 'locale NOT IN ' . self::mirroredSql($type)),
            array_merge([self::SITE_ID, $type, $scopeId, $slug, $ignoreId], $locale !== null ? [$locale] : [])
        ) > 0;
    }

    /**
     * Zusatz zu „Slug vergeben“, wenn ihn nur Inhalte im Papierkorb halten (4.4.6): In den Listen sucht man sie sonst vergeblich.
     * Übersetzte Adressen bleiben dort reserviert, damit das Wiederherstellen sie nicht verliert.
     */
    public function trashNote(string $type, string $slug, int $ignoreId, int $scopeId = 0): string
    {
        $source = self::TYPES[$type] ?? null;
        if ($source === null || $slug === '') {
            return '';
        }
        try {
            $onlyTrash = $this->db->get_var(
                "SELECT MIN(c.trashed_at IS NOT NULL) FROM {$this->db->getPrefix()}{$source['table']} c WHERE c.id <> ?"
                    . ($source['scope'] !== '' ? " AND c.{$source['scope']} = ?" : '')
                    . ' AND (c.slug = ?' . ($source['columns'] ? ' OR c.slug_en = ?' : '')
                    . " OR c.id IN (SELECT ct.entity_id FROM {$this->table} ct WHERE ct.site_id = ? AND ct.entity_type = ? AND ct.slug = ?))",
                [$ignoreId, ...($source['scope'] !== '' ? [$scopeId] : []), $slug, ...($source['columns'] ? [$slug] : []), self::SITE_ID, $type, $slug]
            );
        } catch (\Throwable) {
            return '';
        }

        return (int) $onlyTrash === 1 ? ' ' . \CMS\Services\Trash\TrashSupport::t('trash.slug_held') : '';
    }

    /** Verwendet ein anderer Inhalt die Adresse in seiner deutschen Fassung? */
    public function sourceSlugTaken(string $type, string $slug, int $ignoreId, int $scopeId = 0): bool
    {
        $source = self::TYPES[$type];

        return $slug !== '' && (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->db->getPrefix()}{$source['table']} WHERE slug = ? AND id <> ?" . ($source['scope'] !== '' ? " AND {$source['scope']} = ?" : ''),
            $source['scope'] !== '' ? [$slug, $ignoreId, $scopeId] : [$slug, $ignoreId]
        ) > 0;
    }

    /**
     * Fassung anlegen oder ersetzen. Ohne `meta` bleiben die SEO-Angaben unverändert (Spiegel der Spalten).
     *
     * @param array{scope_id?: int, slug?: ?string, title?: string, content?: string, excerpt?: string, status?: string, meta?: array<string, string>,
     *     source_locale?: ?string, source_version?: ?string, method?: string, updated_by?: ?int, updated_at?: string} $values
     */
    public function save(string $type, int $id, string $locale, array $values): void
    {
        $now = date('Y-m-d H:i:s');
        $status = ($values['status'] ?? self::DRAFT) === self::PUBLISHED ? self::PUBLISHED : self::DRAFT;
        $slug = trim((string) ($values['slug'] ?? ''));
        $meta = array_filter(array_map(static fn (mixed $value): string => trim((string) $value), $values['meta'] ?? []), static fn (string $value): bool => $value !== '');
        $row = [
            'site_id' => self::SITE_ID,
            'entity_type' => $type,
            'entity_id' => $id,
            'scope_id' => (int) ($values['scope_id'] ?? 0),
            'locale' => $locale,
            // Leer = NULL: der eindeutige Schlüssel lässt beliebig viele Fassungen ohne eigene Adresse zu.
            'slug' => $slug !== '' ? $slug : null,
            'title' => (string) ($values['title'] ?? ''),
            'content_json' => (string) ($values['content'] ?? ''),
            'excerpt' => (string) ($values['excerpt'] ?? ''),
            'status' => $status,
            'meta_json' => $meta !== [] ? (string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'source_locale' => $values['source_locale'] ?? null,
            'source_version' => $values['source_version'] ?? null,
            'method' => substr((string) ($values['method'] ?? 'edit'), 0, 20),
            'updated_by' => ($values['updated_by'] ?? 0) > 0 ? (int) $values['updated_by'] : null,
            'created_at' => $now,
            'updated_at' => (string) ($values['updated_at'] ?? $now),
            'published_at' => $status === self::PUBLISHED ? $now : null,
        ];
        $updates = [];
        $keep = ['site_id', 'entity_type', 'entity_id', 'locale', 'created_at', ...(array_key_exists('meta', $values) ? [] : ['meta_json'])];
        foreach (array_keys($row) as $column) {
            if (in_array($column, $keep, true)) {
                continue;
            }
            // Zeitpunkt der ersten Veröffentlichung behalten.
            $updates[] = $column === 'published_at'
                ? 'published_at = IF(VALUES(published_at) IS NULL, NULL, COALESCE(published_at, VALUES(published_at)))'
                : "{$column} = VALUES({$column})";
        }
        $this->db->execute(
            "INSERT INTO {$this->table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
                . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates),
            array_values($row)
        );
        $this->forget($type, $id);
    }

    /** Status ohne Textänderung setzen, zu einem vorgegebenen Zeitpunkt (Release-Pakete, 4.5.1). */
    public function setStatus(string $type, int $id, string $locale, string $status, string $moment): void
    {
        $this->db->execute(
            "UPDATE {$this->table} SET status = ?, published_at = ?, updated_at = ? WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale = ?",
            [$status, $status === self::PUBLISHED ? $moment : null, $moment, self::SITE_ID, $type, $id, $locale]
        );
        $this->forget($type, $id);
    }

    /**
     * Nur die SEO-Angaben einer vorhandenen Fassung ändern (Englisch: Titel und Text stehen in den Inhaltsspalten).
     *
     * @param array<string, string> $meta
     */
    public function saveMeta(string $type, int $id, string $locale, array $meta): void
    {
        $meta = array_filter(array_map('trim', $meta), static fn (string $value): bool => $value !== '');
        $this->db->execute(
            "UPDATE {$this->table} SET meta_json = ? WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale = ?",
            [$meta !== [] ? (string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, self::SITE_ID, $type, $id, $locale]
        );
        $this->forget($type, $id);
    }

    /** „Als aktuell markieren“: Die Fassung gehört zum heutigen Stand der deutschen Fassung. */
    public function markSource(string $type, int $id, string $locale, string $sourceVersion): bool
    {
        $this->db->execute(
            "UPDATE {$this->table} SET source_version = ? WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale = ?",
            [$sourceVersion, self::SITE_ID, $type, $id, $locale]
        );
        $this->forget($type, $id);

        return $this->find($type, $id, $locale) !== null;
    }

    /**
     * Stand aller Fassungen weiterer Sprachen zu einer Liste von Inhalten (Übersetzungsübersicht), ohne Texte.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function states(string $type, array $ids): array
    {
        $locales = self::localesOf($type);
        $states = [];
        foreach ($locales !== [] ? array_chunk($ids, 500) : [] as $chunk) {
            array_push($states, ...($this->db->execute(
                "SELECT entity_type, entity_id, locale, status, source_version, method, updated_at FROM {$this->table} WHERE site_id = ? AND entity_type = ?
                 AND locale IN (" . implode(',', array_fill(0, count($locales), '?')) . ') AND entity_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
                [self::SITE_ID, $type, ...$locales, ...$chunk]
            )->fetchAll(\PDO::FETCH_ASSOC) ?: []));
        }

        return $states;
    }

    public function delete(string $type, int $id, string $locale): bool
    {
        $deleted = $this->db->execute(
            "DELETE FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale = ?",
            [self::SITE_ID, $type, $id, $locale]
        )->rowCount() > 0;
        if ($deleted) {
            $this->drafts()?->deleteLocale($type, $id, $locale);
            // Ein alter Vorschau-Link zeigte sonst die nächste Arbeitsfassung dieser Sprache.
            $workflowType = $type === 'content_entry' ? ContentEntryRepository::getInstance()->typeOf($id)->key ?? '' : $type;
            if (ContentWorkflow::isSupportedType($workflowType)) {
                ContentWorkflow::instance()->deleteDraftLinks($workflowType, $id, $locale);
                // 4.5.1: Notizen, Durchläufe und offene Paketeinträge. Deutsch und Englisch löscht hier auch der Spiegel, wenn ein Text leer ist;
                // ihre Notizen gehören zum Inhalt.
                if (!in_array($locale, LocaleRegistry::COLUMN_LOCALES, true)) {
                    CollaborationData::deleteLocale($this->db, $workflowType, $id, $locale);
                }
            }
        }
        $this->forget($type, $id);

        return $deleted;
    }

    /** Alle Fassungen und ihre Versionen eines endgültig gelöschten Inhalts entfernen. */
    public function deleteEntity(string $type, int $id): int
    {
        $count = $this->db->execute("DELETE FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id = ?", [self::SITE_ID, $type, $id])->rowCount();
        $count += $this->db->execute("DELETE FROM {$this->revisions} WHERE entity_type = ? AND entity_id = ?", [$type, $id])->rowCount();
        $this->drafts()?->deleteEntity($type, $id);
        $this->forget($type, $id);

        return $count;
    }

    /** Alle Fassungen eines Bereichs entfernen, der vollständig zurückgesetzt wird. */
    public function deleteType(string $type): void
    {
        $this->db->execute("DELETE FROM {$this->table} WHERE site_id = ? AND entity_type = ?", [self::SITE_ID, $type]);
        $this->db->execute("DELETE FROM {$this->revisions} WHERE entity_type = ?", [$type]);
        $this->drafts()?->deleteType($type);
        $this->published = [];
    }

    /** Arbeitsfassungen (4.5.0) gehen mit ihrer Sprachfassung; null, solange es die Tabelle nicht gibt. */
    private function drafts(): ?ContentDraftRepository
    {
        return ContentDraftRepository::available($this->db) ? new ContentDraftRepository($this->db) : null;
    }

    /** @param array<string, mixed> $snapshot */
    public function addRevision(string $type, int $id, string $locale, array $snapshot, int $userId): void
    {
        $source = ChangeSource::values($this->db, self::REVISION_TABLE);
        $this->db->execute(
            "INSERT INTO {$this->revisions} (entity_type, entity_id, locale, snapshot_json, created_by, created_at" . ($source !== [] ? ', source' : '')
                . ') VALUES (?, ?, ?, ?, ?, ?' . ($source !== [] ? ', ?' : '') . ')',
            [$type, $id, $locale, (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $userId > 0 ? $userId : null, date('Y-m-d H:i:s'), ...array_values($source)]
        );
        $oldest = $this->db->get_var(
            "SELECT id FROM {$this->revisions} WHERE entity_type = ? AND entity_id = ? AND locale = ? ORDER BY id DESC LIMIT 1 OFFSET " . (self::REVISIONS_KEPT - 1),
            [$type, $id, $locale]
        );
        if ($oldest !== null && (int) $oldest > 0) {
            $this->db->execute("DELETE FROM {$this->revisions} WHERE entity_type = ? AND entity_id = ? AND locale = ? AND id < ?", [$type, $id, $locale, (int) $oldest]);
        }
    }

    /** @return list<array{id: int, title: string, status: string, created_at: string, user_name: string, source_label: string}> */
    public function revisions(string $type, int $id, string $locale): array
    {
        $prefix = $this->db->getPrefix();
        $source = ChangeSource::available($this->db, self::REVISION_TABLE) ? ', r.source' : '';
        $rows = $this->db->execute(
            "SELECT r.id, r.snapshot_json, r.created_at, COALESCE(NULLIF(u.display_name, ''), u.username, '') AS user_name{$source}
             FROM {$this->revisions} r LEFT JOIN {$prefix}users u ON u.id = r.created_by
             WHERE r.entity_type = ? AND r.entity_id = ? AND r.locale = ? ORDER BY r.id DESC",
            [$type, $id, $locale]
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        return array_map(static function (array $row): array {
            $snapshot = json_decode((string) $row['snapshot_json'], true);

            return [
                'id' => (int) $row['id'],
                'title' => (string) ($snapshot['title'] ?? ''),
                'status' => (string) ($snapshot['status'] ?? ''),
                'created_at' => (string) $row['created_at'],
                'user_name' => (string) $row['user_name'],
                'source_label' => ChangeSource::note($row['source'] ?? null, true),
            ];
        }, $rows);
    }

    /** @return array<string, mixed>|null jüngste aufbewahrte Version */
    public function latestRevision(string $type, int $id, string $locale): ?array
    {
        $json = $this->db->get_var(
            "SELECT snapshot_json FROM {$this->revisions} WHERE entity_type = ? AND entity_id = ? AND locale = ? ORDER BY id DESC LIMIT 1",
            [$type, $id, $locale]
        );
        $snapshot = is_string($json) ? json_decode($json, true) : null;

        return is_array($snapshot) ? $snapshot : null;
    }

    /** @return array<string, mixed>|null */
    public function revision(int $revisionId, string $type, int $id, string $locale): ?array
    {
        $json = $this->db->get_var(
            "SELECT snapshot_json FROM {$this->revisions} WHERE id = ? AND entity_type = ? AND entity_id = ? AND locale = ?",
            [$revisionId, $type, $id, $locale]
        );
        $snapshot = is_string($json) ? json_decode($json, true) : null;

        return is_array($snapshot) ? $snapshot : null;
    }

    public function forget(string $type, int $id): void
    {
        foreach (array_keys($this->published) as $key) {
            if (str_starts_with($key, "{$type}:{$id}:")) {
                unset($this->published[$key]);
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $meta = json_decode((string) ($row['meta_json'] ?? ''), true);
        $row['meta'] = is_array($meta) ? array_map('strval', array_filter($meta, 'is_scalar')) : [];

        return $row;
    }
}
