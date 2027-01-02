<?php
/**
 * Einzige Stelle mit SQL auf `content_drafts` für Lesen und Schreiben von Arbeitsfassungen (4.5.0).
 *
 * Geändert und gelöscht wird nur mit der Marke `version`, die beim Lesen in der Zeile stand. Hat dazwischen jemand geschrieben, trifft die
 * Bedingung nicht zu, und der Aufrufer erfährt es. Ausnahme ist das endgültige Löschen des Inhalts.
 *
 * Abkürzung: Es gibt nur `site_id` 1; die Spalte hält Platz für mehrere Websites.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Database;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentDraftRepository
{
    public const TABLE = 'content_drafts';

    /** Platz für die übrigen Spalten und den Kopf der Anweisung in einem Datenbankpaket. */
    private const PACKET_RESERVE = 65536;

    private readonly string $table;

    /** @param int|null $maxPacket `@@max_allowed_packet` in Byte, für Tests austauschbar */
    public function __construct(private readonly Database $db, private ?int $maxPacket = null)
    {
        $this->table = $db->getPrefix() . self::TABLE;
    }

    /** Fehlt die Tabelle (Datenbank-Update steht aus), arbeitet der Editor wie in 4.4. */
    public static function available(Database $db): bool
    {
        return $db->tableExists($db->getPrefix() . self::TABLE);
    }

    public function find(DraftKey $key): ?ContentDraft
    {
        $row = $this->db->get_row(
            "SELECT * FROM {$this->table} WHERE site_id = 1 AND entity_type = ? AND entity_id = ? AND locale = ? LIMIT 1",
            [$key->type, $key->id, $key->locale]
        );

        return $row !== null ? $this->hydrate((array) $row, $key) : null;
    }

    /** @param list<DraftKey> $keys @return array<string, ContentDraft> Schlüssel der Fassung => Fassung; fehlende fehlen */
    public function findMany(array $keys): array
    {
        $found = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            foreach ($this->db->get_results(
                "SELECT * FROM {$this->table} WHERE site_id = 1 AND (entity_type, entity_id, locale) IN (" . implode(', ', array_fill(0, count($chunk), '(?, ?, ?)')) . ')',
                array_merge(...array_map(static fn (DraftKey $key): array => [$key->type, $key->id, $key->locale], $chunk))
            ) ?: [] as $row) {
                $key = new DraftKey((string) $row->entity_type, (int) $row->entity_id, (string) $row->locale);
                $found[(string) $key] = $this->hydrate((array) $row, $key);
            }
        }

        return $found;
    }

    /** Passen beide JSON-Felder zusammen in ein Datenbankpaket? Sonst lehnte der Server das Schreiben ab. */
    public function fits(string $fieldsJson, string $baseJson): bool
    {
        $this->maxPacket ??= (int) $this->db->get_var('SELECT @@max_allowed_packet');

        return strlen($fieldsJson) + strlen($baseJson) <= $this->maxPacket - self::PACKET_RESERVE;
    }

    /** Gibt es die Fassung schon, wirft die Datenbank „Duplicate entry“; unter der Speichersperre kommt das nicht vor. */
    public function insert(DraftKey $key, string $title, string $fieldsJson, string $baseJson, string $baseVersion, string $version, string $source, int $userId): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->execute(
            "INSERT INTO {$this->table} (site_id, entity_type, entity_id, locale, format, title, fields_json, base_json, base_version, version, status, source, editors_json, created_by, updated_by, created_at, updated_at)
             VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$key->type, $key->id, $key->locale, ContentDraft::FORMAT, $title, $fieldsJson, $baseJson, $baseVersion, $version, ContentDraft::STATUS_DRAFT, $source,
                self::editorsJson($userId > 0 ? [$userId] : []), $userId ?: null, $userId ?: null, $now, $now]
        );
    }

    /**
     * Nennt nur geänderte Spalten: `base_json` geht nur beim Abgleich über die Leitung.
     *
     * @param array{title?: string, fields_json?: string, base_json?: string, base_version?: string, version?: string, status?: string, source?: string, editors?: list<int>, updated_by?: int, submitted_by?: int, submitted_at?: string|null, touch?: bool} $changes
     *        `touch`: Änderungsdatum setzen
     * @return bool false, wenn die Fassung inzwischen anders ist oder fehlt
     */
    public function update(ContentDraft $draft, array $changes): bool
    {
        if (isset($changes['editors'])) {
            $changes['editors_json'] = self::editorsJson($changes['editors']);
        }
        foreach (['updated_by', 'submitted_by'] as $account) {
            if (isset($changes[$account])) {
                $changes[$account] = $changes[$account] ?: null;
            }
        }
        if (!empty($changes['touch'])) {
            $changes['updated_at'] = date('Y-m-d H:i:s');
        }
        $changes = array_diff_key($changes, ['editors' => 1, 'touch' => 1]);
        $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($changes)));
        $where = [$draft->id, $draft->storedVersion];
        if ($this->db->execute("UPDATE {$this->table} SET {$set} WHERE id = ? AND version = ?", [...array_values($changes), ...$where])->rowCount() > 0) {
            return true;
        }

        // MySQL zählt eine Zeile nicht, deren Werte schon so waren.
        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table} WHERE id = ? AND version = ?", [$draft->id, $changes['version'] ?? $draft->storedVersion]) === 1;
    }

    public function delete(ContentDraft $draft): bool
    {
        return $this->db->execute("DELETE FROM {$this->table} WHERE id = ? AND version = ?", [$draft->id, $draft->storedVersion])->rowCount() > 0;
    }

    /** Alle Fassungen eines Inhalts, der endgültig gelöscht wird; Anzahl. */
    public function deleteEntity(string $type, int $id): int
    {
        return $this->db->execute("DELETE FROM {$this->table} WHERE entity_type = ? AND entity_id = ?", [$type, $id])->rowCount();
    }

    /** Fassung einer Sprachfassung, die gelöscht wird; auf Inhalte in den eigenen Spalten wirkt das nicht. */
    public function deleteLocale(string $type, int $id, string $locale): int
    {
        return $locale !== '' ? $this->db->execute("DELETE FROM {$this->table} WHERE entity_type = ? AND entity_id = ? AND locale = ?", [$type, $id, $locale])->rowCount() : 0;
    }

    /** Alle Fassungen eines Bereichs, der vollständig zurückgesetzt wird; Anzahl. */
    public function deleteType(string $type): int
    {
        return $this->db->execute("DELETE FROM {$this->table} WHERE entity_type = ?", [$type])->rowCount();
    }

    /**
     * Fassungen für die Kennzeichnung in Listen, ohne Inhalte.
     *
     * @param list<int> $ids
     * @return array<int, array{status: string, updated_at: string, updated_by: int}> Nummer des Inhalts => Angaben
     */
    public function states(string $type, array $ids, string $locale = ''): array
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), $ids), static fn (int $id): bool => $id > 0)));
        $states = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->db->get_results(
                "SELECT entity_id, status, updated_at, updated_by FROM {$this->table}
                 WHERE site_id = 1 AND entity_type = ? AND locale = ? AND status NOT IN (?, ?) AND entity_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')',
                [$type, $locale, ...ContentDraft::FINISHED, ...$chunk]
            ) as $row) {
                $states[(int) $row->entity_id] = ['status' => (string) $row->status, 'updated_at' => (string) $row->updated_at, 'updated_by' => (int) $row->updated_by];
            }
        }

        return $states;
    }

    /**
     * Fassungen, die auf eine Prüfung warten, älteste Einreichung zuerst, mit Titel und Autor des Inhalts.
     *
     * @return list<array{entity_type: string, entity_id: int, locale: string, content_type_id: int, category_id: int, title: string, author_id: int, author_name: string, submitted_at: string, submitted_by: int, created_by: int, editors: list<int>}>
     */
    public function pending(int $limit = 1000): array
    {
        $prefix = $this->db->getPrefix();
        $rows = $this->db->get_results(
            "SELECT d.entity_type, d.entity_id, d.locale, d.submitted_at, d.submitted_by, d.created_by, d.editors_json, e.content_type_id, COALESCE(p.category_id, s.category_id) AS category_id,
                    COALESCE(p.title, s.title, e.title, '') AS title, COALESCE(p.author_id, s.author_id, e.author_id) AS author_id,
                    COALESCE(NULLIF(u.display_name, ''), u.username, '') AS author_name
             FROM {$this->table} d
             LEFT JOIN {$prefix}posts p ON d.entity_type = 'post' AND p.id = d.entity_id
             LEFT JOIN {$prefix}pages s ON d.entity_type = 'page' AND s.id = d.entity_id
             LEFT JOIN {$prefix}content_entries e ON d.entity_type = 'content_entry' AND e.id = d.entity_id
             LEFT JOIN {$prefix}users u ON u.id = COALESCE(p.author_id, s.author_id, e.author_id)
             WHERE d.site_id = 1 AND d.status = ? AND d.locale IN (" . self::activeLocales() . ") AND COALESCE(p.status, s.status, e.status, 'trash') <> 'trash'
             ORDER BY d.submitted_at, d.id
             LIMIT " . max(1, $limit),
            [ContentDraft::STATUS_PENDING]
        );

        return array_map(static fn (object $row): array => [
            'entity_type' => (string) $row->entity_type,
            'entity_id' => (int) $row->entity_id,
            'locale' => (string) $row->locale,
            'content_type_id' => (int) $row->content_type_id,
            'category_id' => (int) $row->category_id,
            'title' => (string) $row->title,
            'author_id' => (int) $row->author_id,
            'author_name' => (string) $row->author_name,
            'submitted_at' => (string) $row->submitted_at,
            'submitted_by' => (int) $row->submitted_by,
            'created_by' => (int) $row->created_by,
            'editors' => array_map(intval(...), (array) (json_decode((string) $row->editors_json, true) ?: [])),
        ], $rows);
    }

    /**
     * Anzahl wartender Fassungen je Art, ohne Obergrenze und ohne Texte, für die Abzeichen im Menü.
     *
     * @param int $reviewerId ohne Fassungen, an denen dieses Konto beteiligt ist; 0: alle
     * @return list<array{entity_type: string, content_type_id: int, count: int}>
     */
    public function pendingCounts(int $reviewerId = 0): array
    {
        $prefix = $this->db->getPrefix();
        $rows = $this->db->get_results(
            "SELECT d.entity_type, e.content_type_id, COUNT(*) AS amount
             FROM {$this->table} d
             LEFT JOIN {$prefix}posts p ON d.entity_type = 'post' AND p.id = d.entity_id
             LEFT JOIN {$prefix}pages s ON d.entity_type = 'page' AND s.id = d.entity_id
             LEFT JOIN {$prefix}content_entries e ON d.entity_type = 'content_entry' AND e.id = d.entity_id
             WHERE d.site_id = 1 AND d.status = ? AND d.locale IN (" . self::activeLocales() . ") AND COALESCE(p.status, s.status, e.status, 'trash') <> 'trash'"
            . ($reviewerId > 0 ? " AND COALESCE(p.author_id, s.author_id, e.author_id, 0) <> ? AND COALESCE(d.submitted_by, 0) <> ? AND COALESCE(d.created_by, 0) <> ?
               AND COALESCE(CASE WHEN JSON_VALID(d.editors_json) THEN JSON_CONTAINS(d.editors_json, ?) END, 0) = 0" : '') . '
             GROUP BY d.entity_type, e.content_type_id',
            [ContentDraft::STATUS_PENDING, ...($reviewerId > 0 ? [$reviewerId, $reviewerId, $reviewerId, (string) $reviewerId] : [])]
        );

        return array_map(static fn (object $row): array => ['entity_type' => (string) $row->entity_type, 'content_type_id' => (int) $row->content_type_id, 'count' => (int) $row->amount], $rows ?: []);
    }

    /**
     * Inhalte, deren Arbeitsfassung auf eine Prüfung wartet.
     *
     * @param string|null $locale nur diese Fassung; null: alle Sprachen
     * @return list<int>
     */
    public function pendingIds(string $type, ?string $locale = null, int $limit = 1000): array
    {
        return array_map(intval(...), $this->db->get_col(
            "SELECT DISTINCT entity_id FROM {$this->table} WHERE status = ? AND site_id = 1 AND entity_type = ?" . ($locale !== null ? ' AND locale = ?' : ' AND locale IN (' . self::activeLocales() . ')') . ' LIMIT ' . max(1, $limit),
            [ContentDraft::STATUS_PENDING, $type, ...($locale !== null ? [$locale] : [])]
        ));
    }

    /** SQL-Bedingung für Inhalte mit einer Änderung in Prüfung, damit Listen dafür keine eigene Abfrage brauchen. */
    public function pendingCondition(string $type, string $column): string
    {
        return $column . " IN (SELECT entity_id FROM {$this->table} WHERE status = '" . ContentDraft::STATUS_PENDING . "' AND site_id = 1 AND entity_type = '" . preg_replace('/[^a-z_]/', '', $type) . "' AND locale IN (" . self::activeLocales() . '))';
    }

    /** Eingereichtes in abgeschalteten Sprachen. Es bleibt gespeichert, zählt aber nicht als wartend: Kein Editor öffnet es. @param list<string> $locales */
    public function pendingInLocales(array $locales): int
    {
        return $locales === [] ? 0 : (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->table} WHERE status = ? AND site_id = 1 AND locale IN (" . implode(',', array_fill(0, count($locales), '?')) . ')',
            [ContentDraft::STATUS_PENDING, ...$locales]
        );
    }

    /** SQL-Liste der Sprachen, deren Fassungen sich bearbeiten lassen; '' steht für Deutsch und Englisch in den eigenen Spalten. */
    private static function activeLocales(): string
    {
        return "'" . implode("', '", ['', ...LocaleRegistry::additional()]) . "'";
    }

    /**
     * Anzahl der Fassungen je Inhalt, über alle Sprachen.
     *
     * @param list<int> $ids
     * @return array<int, int> Nummer des Inhalts => Anzahl; Inhalte ohne Fassung fehlen
     */
    public function countFor(string $type, array $ids): array
    {
        $counts = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            foreach ($this->db->get_results(
                "SELECT entity_id, COUNT(*) AS n FROM {$this->table}
                 WHERE site_id = 1 AND entity_type = ? AND status NOT IN (?, ?) AND entity_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ') GROUP BY entity_id',
                [$type, ...ContentDraft::FINISHED, ...$chunk]
            ) as $row) {
                $counts[(int) $row->entity_id] = (int) $row->n;
            }
        }

        return $counts;
    }

    /**
     * Fassungen der genannten Typen, für Vorgänge, die in jeder nach etwas suchen.
     *
     * @param list<string> $types
     * @return list<array{id: int, type: string, entity_id: int, locale: string}>
     */
    public function listOf(array $types): array
    {
        return $types === [] ? [] : array_map(
            static fn (object $row): array => ['id' => (int) $row->id, 'type' => (string) $row->entity_type, 'entity_id' => (int) $row->entity_id, 'locale' => (string) $row->locale],
            $this->db->get_results("SELECT id, entity_type, entity_id, locale FROM {$this->table} WHERE site_id = 1 AND entity_type IN (" . implode(',', array_fill(0, count($types), '?')) . ') ORDER BY id', $types)
        );
    }

    /**
     * Inhalte, deren Arbeitsfassung eigenen englischen Text enthält.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function withEnglishText(string $type, array $ids): array
    {
        $found = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            foreach ($this->db->get_results(
                "SELECT entity_id, fields_json, base_json FROM {$this->table}
                 WHERE site_id = 1 AND entity_type = ? AND locale = '' AND status NOT IN (?, ?) AND entity_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')',
                [$type, ...ContentDraft::FINISHED, ...$chunk]
            ) as $row) {
                [$fields, $base] = [json_decode((string) $row->fields_json, true), json_decode((string) $row->base_json, true)];
                foreach (array_map(DraftFields::english(...), ['title', 'content', 'excerpt']) as $field) {
                    $value = DraftFields::comparable($fields[$field] ?? null);
                    if ($value !== '' && $value !== DraftFields::comparable($base[$field] ?? null)) {
                        $found[] = (int) $row->entity_id;
                        break;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Schlüssel von Fassungen, deren Veröffentlichung abgebrochen ist.
     *
     * @return list<DraftKey>
     */
    public function interrupted(int $limit = 50): array
    {
        return array_map(
            static fn (object $row): DraftKey => new DraftKey((string) $row->entity_type, (int) $row->entity_id, (string) $row->locale),
            $this->db->get_results("SELECT entity_type, entity_id, locale FROM {$this->table} WHERE status IN (?, ?) ORDER BY id LIMIT " . max(1, $limit), ContentDraft::FINISHED)
        );
    }

    /** Fassungen ohne Inhalt entfernen, z. B. nach einem Löschen an der Verwaltung vorbei; Anzahl. */
    public function deleteOrphans(): int
    {
        $deleted = 0;
        foreach (TranslationRepository::TYPES as $type => $config) {
            $content = $this->db->getPrefix() . $config['table'];
            // Fehlt die Tabelle eines Moduls nur vorübergehend, bleibt die Fassung.
            if ($this->db->tableExists($content)) {
                $deleted += $this->db->execute("DELETE FROM {$this->table} WHERE entity_type = ? AND NOT EXISTS (SELECT 1 FROM {$content} c WHERE c.id = entity_id)", [$type])->rowCount();
            }
        }
        $translations = $this->db->getPrefix() . TranslationRepository::TABLE;
        if ($this->db->tableExists($translations)) {
            $deleted += $this->db->execute(
                "DELETE FROM {$this->table} WHERE locale <> '' AND NOT EXISTS (SELECT 1 FROM {$translations} t WHERE t.entity_type = {$this->table}.entity_type AND t.entity_id = {$this->table}.entity_id AND t.locale = {$this->table}.locale)"
            )->rowCount();
        }

        return $deleted;
    }

    // ── Medien, Vorlagen und Links ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Werte aller Fassungen eines Inhalts für den Verwendungsnachweis: Ein Bild, das nur in der Arbeitsfassung steht, wird gebraucht.
     *
     * @return list<array{context: string, value: mixed}>
     */
    public function mediaValues(string $type, int $id): array
    {
        $values = [];
        foreach ($this->fieldsOf($type, [$id])[$id] ?? [] as $fields) {
            foreach ($fields as $field => $value) {
                $values[] = ['context' => match (true) {
                    str_starts_with($field, 'featured_image') => 'featured',
                    in_array($field, ['og_image', 'twitter_image'], true) => 'setting',
                    DraftFields::isEnglish($field) => DraftFields::english('content'),
                    default => 'content',
                }, 'value' => is_array($value) ? array_values($value) : $value];
            }
        }

        return $values;
    }

    /** @return list<string> Texte mit Editor.js-Blöcken, für den Nutzungsnachweis der Blockvorlagen */
    public function texts(string $type, int $id): array
    {
        return $this->textsOf($type, [$id])[$id] ?? [];
    }

    /**
     * Wie `texts()` für mehrere Inhalte.
     *
     * @param list<int> $ids
     * @return array<int, list<string>>
     */
    public function textsOf(string $type, array $ids): array
    {
        return array_map(static fn (array $drafts): array => array_values(array_filter(array_merge(...array_map(array_values(...), $drafts)), static fn (mixed $value): bool => is_string($value) && preg_match('/^\s*[{\[]/', $value) === 1)), $this->fieldsOf($type, $ids));
    }

    /**
     * Texte und Bild aller Fassungen eines Typs in der Form einer Inhaltszeile, für die Suche ohne Verwendungsindex.
     *
     * @return list<object>
     */
    public function contentRows(string $type): array
    {
        return array_map(static function (object $row): object {
            $fields = json_decode((string) $row->fields_json, true);
            $text = static fn (string $field): string => is_string($fields[$field] ?? null) ? $fields[$field] : '';

            return (object) ['id' => (int) $row->entity_id, 'title' => (string) $row->title, 'slug' => $text('slug'),
                'featured_image' => $text('featured_image') !== '' ? $text('featured_image') : $text('featured_image_temp_path'), 'content' => $text('content'), DraftFields::english('content') => $text(DraftFields::english('content'))];
        }, $this->db->get_results("SELECT entity_id, title, fields_json FROM {$this->table} WHERE entity_type = ?", [$type]));
    }

    /**
     * Adressen in Fassung und Ausgangsstand umstellen. Jeder Text wird einzeln ersetzt: Im JSON der Tabelle ist der Editor-Inhalt
     * doppelt maskiert. Die Marke ändert sich mit, damit ein gleichzeitiges Speichern den neuen Stand nicht mit dem alten überschreibt.
     *
     * @param \Closure(string): array{value: string, count: int, leftover: bool} $rewrite
     * @param list<string> $only nur diese Felder; leer: alle
     * @param int $userId handelndes Konto; ändert es damit, was die Fassung vom veröffentlichten Stand unterscheidet, zählt es als beteiligt
     * @return array{count: int, leftover: bool} `count` zählt beide Stände
     */
    public function rewriteTexts(int $draftId, \Closure $rewrite, array $only = [], int $userId = 0): array
    {
        $row = $this->db->get_row("SELECT fields_json, base_json, editors_json, version FROM {$this->table} WHERE id = ? LIMIT 1", [$draftId]);
        $count = 0;
        $leftover = false;
        $columns = $before = $after = [];
        foreach (['fields_json', 'base_json'] as $column) {
            $values = json_decode((string) ($row->{$column} ?? ''), true);
            if (!is_array($values)) {
                return ['count' => 0, 'leftover' => $row !== null];
            }
            $chosen = $only === [] ? $values : array_intersect_key($values, array_flip($only));
            array_walk_recursive($chosen, static function (mixed &$value) use ($rewrite, &$count, &$leftover): void {
                if (is_string($value) && $value !== '') {
                    $result = $rewrite($value);
                    $value = $result['value'];
                    $count += $result['count'];
                    $leftover = $leftover || $result['leftover'];
                }
            });
            [$before[$column], $after[$column]] = [$values, $chosen];
            $columns[$column] = self::encode(array_replace($values, $chosen));
        }
        $editors = array_map(intval(...), (array) (json_decode((string) $row->editors_json, true) ?: []));
        // Was die Fassung gar nicht ändert, zählt nicht als Mitarbeit an ihr.
        $involved = array_any(array_keys($after['fields_json']), static fn (int|string $name): bool => $after['fields_json'][$name] !== $before['fields_json'][$name] && $before['fields_json'][$name] !== ($before['base_json'][$name] ?? null));
        if ($userId > 0 && $involved) {
            $editors[] = $userId;
        }
        if ($count > 0 && $this->db->execute(
            "UPDATE {$this->table} SET fields_json = ?, base_json = ?, editors_json = ?, version = ? WHERE id = ? AND version = ?",
            [$columns['fields_json'], $columns['base_json'], self::editorsJson($editors), 'media.' . bin2hex(random_bytes(16)), $draftId, (string) $row->version]
        )->rowCount() === 0) {
            return ['count' => 0, 'leftover' => true];
        }

        return ['count' => $count, 'leftover' => $leftover];
    }

    /** @param array<string, mixed> $values */
    public static function encode(array $values): string
    {
        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<int> $ids
     * @return array<int, list<array<string, mixed>>> Nummer => Felder je Sprache
     */
    private function fieldsOf(string $type, array $ids): array
    {
        $all = [];
        foreach ($ids === [] ? [] : $this->db->get_results("SELECT entity_id, fields_json FROM {$this->table} WHERE entity_type = ? AND entity_id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')', [$type, ...$ids]) as $row) {
            $fields = json_decode((string) $row->fields_json, true);
            if (is_array($fields)) {
                $all[(int) $row->entity_id][] = $fields;
            }
        }

        return $all;
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row, DraftKey $key): ContentDraft
    {
        $fields = json_decode((string) $row['fields_json'], true);
        $base = json_decode((string) $row['base_json'], true);
        $editors = json_decode((string) $row['editors_json'], true);

        return new ContentDraft(
            (int) $row['id'],
            $key,
            is_array($fields) ? $fields : [],
            is_array($base) ? $base : [],
            (string) $row['version'],
            (string) $row['version'],
            (string) $row['status'],
            (string) $row['source'],
            array_values(array_map(intval(...), array_filter(is_array($editors) ? $editors : [], is_scalar(...)))),
            (int) $row['created_by'],
            (int) $row['updated_by'],
            (int) $row['submitted_by'],
            (string) $row['created_at'],
            (string) $row['updated_at'],
            (string) $row['submitted_at'],
            is_array($fields) && is_array($base) && (int) $row['format'] === ContentDraft::FORMAT,
        );
    }

    /** @param list<int> $editors Form für Auskunft und Löschung eines Kontos: `[3,7]` */
    private static function editorsJson(array $editors): string
    {
        return (string) json_encode(array_values(array_unique($editors)));
    }
}
