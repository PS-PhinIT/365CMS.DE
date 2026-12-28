<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;
use CMS\Services\VisitorKey;
use CMS\Slug;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema v29 (Release 4.3.6, AP-436-23): Indizes auf großen Tabellen und einmalige Datenübernahmen.
 *
 * Indizes (DEFERRED_INDEXES, zugleich in SchemaManager::REQUIRED_INDEXES und im CREATE der Neuinstallation):
 * - `posts.idx_posts_author_status_published (author_id, status, published_at)` – Autorenarchiv (PERF-21)
 * - `comments.idx_comments_post_status_date (post_id, status, post_date)` – Kommentarliste eines Beitrags (PERF-07)
 * - `post_tag_rel.idx_post_tag_rel_tag_sort (tag_id, sort_at, post_id)` – Tag-Archiv und Tag-Feed (PERF-18)
 * - `media.idx_media_filepath (filepath(191))` – Alternativtext eines Bildes nach Dateipfad (Titelbilder im Theme, THEME-15)
 *
 * Indizes auf den generierten Spalten `posts.has_locale_*` (LOCALE_INDEXES; die Spalten legt erst die Laufzeitprüfung an,
 * SchemaManager::ensurePostLocaleColumns(), deshalb nicht im CREATE und nicht in REQUIRED_INDEXES):
 * - `posts.idx_posts_author_locale_de (author_id, status, has_locale_de, published_at)` und `…_en` – Autorenarchiv je Sprache
 *   ganz aus dem Index, auch auf tiefen Seiten (PERF-21)
 *
 * Datenübernahmen, je eine Marke in `settings` (erst gesetzt, wenn der Schritt vollständig gelaufen ist):
 * - `schema_v29_published_at`: veröffentlichte Beiträge ohne `published_at` erhalten `created_at` (`updated_at` bleibt).
 * - `schema_v29_legacy_tags`: Schlagwörter aus der Freitextspalte `posts.tags` stehen in `post_tags`/`post_tag_rel`
 *   (Slug wie im Beitragseditor, vorhandene Zuordnungen und Namen bleiben). Danach muss niemand mehr `posts.tags` lesen (PERF-02,
 *   PERF-19); die Spalte selbst bleibt (nur hinzufügend).
 * - `schema_v29_tag_sort_at`: `post_tag_rel.sort_at` = `COALESCE(published_at, created_at)` des Beitrags.
 * - `schema_v29_visitor_keys`: rohe Sitzungskennungen in `page_views.session_id`, `core_web_vitals.session_id` und
 *   `feature_usage.session_id` sind durch Besucherschlüssel ersetzt (VisitorKey, PRIV-01). Schon gehashte Werte bleiben
 *   unverändert; doppelte Tageszeilen der Funktionsnutzung werden zusammengeführt.
 *
 * Laufzeit: Im Web-Request (automatische Migration beim ersten Aufruf nach dem Update, Laufzeitprüfung) laufen Indexaufbau und
 * Übernahme nur, wenn die betroffene Tabelle höchstens REQUEST_ROW_LIMIT Zeilen hat (Neuinstallation, kleine Seiten). Sonst bleiben
 * Index bzw. Marke offen, die Integritätsprüfung (DatabaseUpdateRunner) meldet sie, und das Datenbank-Update (`schema:update`,
 * System → Updates) holt sie nach (`$explicit` = true, ohne Zeitlimit). Alle Schritte arbeiten in Stapeln, sind wiederholbar und
 * nutzen nur die übergebene Verbindung (DB-410-02).
 */
final class SchemaV29
{
    public const MARKER_PUBLISHED_AT = 'schema_v29_published_at';
    public const MARKER_LEGACY_TAGS = 'schema_v29_legacy_tags';
    public const MARKER_TAG_SORT_AT = 'schema_v29_tag_sort_at';
    public const MARKER_VISITOR_KEYS = 'schema_v29_visitor_keys';

    /** @var list<string> in Ausführungsreihenfolge */
    public const MARKERS = [self::MARKER_PUBLISHED_AT, self::MARKER_LEGACY_TAGS, self::MARKER_TAG_SORT_AT, self::MARKER_VISITOR_KEYS];

    /** @var array<string, array<string, list<string>>> Tabelle => Indexname => Spalten (Teilmenge von SchemaManager::REQUIRED_INDEXES) */
    public const DEFERRED_INDEXES = [
        'posts' => ['idx_posts_author_status_published' => ['author_id', 'status', 'published_at']],
        'comments' => ['idx_comments_post_status_date' => ['post_id', 'status', 'post_date']],
        'post_tag_rel' => ['idx_post_tag_rel_tag_sort' => ['tag_id', 'sort_at', 'post_id']],
        'media' => ['idx_media_filepath' => ['filepath']],
    ];

    /**
     * Indizes auf `posts.has_locale_*` (PERF-21, AP-436-04): Anlage in SchemaManager::ensurePostLocaleColumns() (Web-Request, nur bis
     * REQUEST_ROW_LIMIT Zeilen) und in ensureIndexes() (Datenbank-Update), jeweils erst, wenn die Spalten existieren. Die
     * Integritätsprüfung (DatabaseUpdateRunner) meldet sie, sobald die Spalten da sind.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const LOCALE_INDEXES = [
        'posts' => [
            'idx_posts_author_locale_de' => ['author_id', 'status', 'has_locale_de', 'published_at'],
            'idx_posts_author_locale_en' => ['author_id', 'status', 'has_locale_en', 'published_at'],
        ],
    ];

    /** Bis zu dieser Zeilenzahl laufen Indexaufbau und Übernahmen auch im Web-Request. */
    public const REQUEST_ROW_LIMIT = 5000;

    private const BATCH = 1000;
    private const TAG_BATCH = 500;

    /** @var array<string, true> erledigte Marken dieses Prozesses (nur positive Ergebnisse) */
    private static array $done = [];

    private function __construct()
    {
    }

    /**
     * Führt die offenen Übernahmen aus.
     *
     * @return array<string, string> Marke => `done` (in diesem Lauf erledigt), `already` (Marke war gesetzt), `deferred` (zu groß
     *         für den Web-Request, bleibt für das Datenbank-Update), `skipped` (eine beteiligte Tabelle fehlt; die Integritätsprüfung
     *         meldet sie, der Lauf nach ihrer Anlage holt den Schritt nach) oder `failed: …`
     */
    public static function migrate(Database $db, bool $explicit): array
    {
        $result = [];
        $done = self::doneMarkers($db);
        if ($explicit) {
            self::liftTimeLimit();
        }
        // Marke => [beteiligte Tabellen, passt in den Web-Request?, Ausführung]
        $steps = [
            self::MARKER_PUBLISHED_AT => [
                ['posts'],
                static fn (): bool => self::fitsInRequest($db, 'posts', "status = 'published' AND published_at IS NULL"),
                static fn () => self::fillPublishedAt($db),
            ],
            self::MARKER_LEGACY_TAGS => [
                ['posts', 'post_tags', 'post_tag_rel'],
                static fn (): bool => self::fitsInRequest($db, 'posts'),
                static fn () => self::migrateLegacyTags($db),
            ],
            self::MARKER_TAG_SORT_AT => [
                ['posts', 'post_tag_rel'],
                static fn (): bool => self::fitsInRequest($db, 'post_tag_rel'),
                static fn () => self::fillTagSortAt($db),
            ],
            self::MARKER_VISITOR_KEYS => [
                ['page_views', 'core_web_vitals'],
                static fn (): bool => self::fitsInRequest($db, 'page_views') && self::fitsInRequest($db, 'core_web_vitals')
                    && self::fitsInRequest($db, 'feature_usage'),
                static fn () => self::hashVisitorKeys($db),
            ],
        ];
        foreach ($steps as $marker => [$tables, $fits, $run]) {
            if (isset($done[$marker])) {
                $result[$marker] = 'already';
                continue;
            }
            if (!self::tablesExist($db, ['settings', ...$tables])) {
                $result[$marker] = 'skipped';
                continue;
            }
            if (!$explicit && !$fits()) {
                $result[$marker] = 'deferred';
                continue;
            }
            try {
                $run();
                self::setMarker($db, $marker);
                $result[$marker] = 'done';
            } catch (\Throwable $e) {
                // Marke bleibt offen; die Integritätsprüfung meldet sie, der nächste Lauf setzt fort (alle Schritte wiederholbar).
                $result[$marker] = 'failed: ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 0, 300);
            }
        }

        return $result;
    }

    /**
     * Legt fehlende Indizes aus DEFERRED_INDEXES und LOCALE_INDEXES an (gleichnamiger Index mit anderen Spalten wird ersetzt). Ohne
     * `$explicit` nur für Tabellen bis REQUEST_ROW_LIMIT Zeilen; fehlt eine Tabelle oder Spalte, geschieht nichts.
     *
     * @return array<string, string> `tabelle.index` => `created`, `deferred` oder `failed: …` (vorhandene fehlen)
     */
    public static function ensureIndexes(Database $db, bool $explicit): array
    {
        $result = [];
        if ($explicit) {
            self::liftTimeLimit();
        }
        foreach ([self::DEFERRED_INDEXES, self::LOCALE_INDEXES] as $set) {
            foreach ($set as $table => $indexes) {
                $result += self::ensureIndexSet($db, $table, $indexes, $explicit);
            }
        }

        return $result;
    }

    /**
     * Indizes einer Tabelle anlegen bzw. ersetzen (siehe ensureIndexes()). Fehlt eine Spalte eines Index (z. B. has_locale_* vor der
     * Laufzeitprüfung), bleibt er ohne Eintrag im Ergebnis.
     *
     * @param array<string, list<string>> $indexes
     * @return array<string, string>
     */
    private static function ensureIndexSet(Database $db, string $table, array $indexes, bool $explicit): array
    {
        $result = [];
        $existing = self::loadIndexes($db, $db->getPrefix() . $table);
        if ($existing === null) {
            return $result;
        }
        foreach ($indexes as $name => $columns) {
            if (($existing[$name] ?? null) === $columns) {
                continue;
            }
            if (!self::columnsExist($db, $table, $columns)) {
                continue;
            }
            if (!$explicit && !self::fitsInRequest($db, $table)) {
                $result[$table . '.' . $name] = 'deferred';
                continue;
            }
            $replace = isset($existing[$name]) ? "DROP INDEX {$name}, " : '';
            try {
                $db->getPdo()->exec("ALTER TABLE {$db->getPrefix()}{$table} {$replace}ADD INDEX {$name} (" . \CMS\SchemaManager::indexColumnsSql($table, $name, $columns) . ')');
                $result[$table . '.' . $name] = 'created';
            } catch (\Throwable $e) {
                $result[$table . '.' . $name] = 'failed: ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 0, 300);
            }
        }

        return $result;
    }

    /** Hat die Tabelle alle Spalten? (Ein Fehler beim Lesen zählt als fehlend.) */
    private static function columnsExist(Database $db, string $table, array $columns): bool
    {
        foreach ($columns as $column) {
            try {
                if (!$db->columnExists($db->getPrefix() . $table, $column)) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }

    /** Darf ein Index aus DEFERRED_INDEXES im Web-Request entstehen? (für SchemaManager::ensureRequiredIndexes()) */
    public static function mayBuildIndexInRequest(Database $db, string $table, string $indexName): bool
    {
        return !isset(self::DEFERRED_INDEXES[$table][$indexName]) || self::fitsInRequest($db, $table);
    }

    /**
     * Höchstens REQUEST_ROW_LIMIT Zeilen (mit `$where`: passende Zeilen)? Liest höchstens so viele Zeilen über den kleinsten
     * Index bzw. den Index der Bedingung. Fehlt die Tabelle: true (nichts zu tun).
     */
    public static function fitsInRequest(Database $db, string $table, string $where = ''): bool
    {
        if (preg_match('/^[a-z0-9_]+$/', $table) !== 1) {
            return false;
        }
        try {
            $statement = $db->getPdo()->query(
                "SELECT 1 FROM {$db->getPrefix()}{$table}" . ($where !== '' ? " WHERE {$where}" : '') . ' LIMIT 1 OFFSET ' . self::REQUEST_ROW_LIMIT
            );

            return $statement === false || $statement->fetchColumn() === false;
        } catch (\Throwable) {
            return true;
        }
    }

    /** Ist die Übernahme mit dieser Marke gelaufen? (ein Ergebnis je Prozess, sobald sie gesetzt ist) */
    public static function isDone(Database $db, string $marker): bool
    {
        if (isset(self::$done[$marker])) {
            return true;
        }

        return isset(self::doneMarkers($db)[$marker]);
    }

    /**
     * Offene Marken (für die Integritätsprüfung).
     *
     * @return list<string>
     */
    public static function pendingMarkers(Database $db): array
    {
        // Ohne den Merker des Prozesses: eine Wiederherstellung kann Marken entfernt haben.
        self::$done = [];
        $done = self::doneMarkers($db);

        return array_values(array_filter(self::MARKERS, static fn (string $marker): bool => !isset($done[$marker])));
    }

    /** Nur für Tests: Merker dieses Prozesses verwerfen. */
    public static function resetForTests(): void
    {
        self::$done = [];
    }

    /**
     * Veröffentlichte Beiträge ohne `published_at`: `created_at` übernehmen (Sortierung nur nach `published_at`, PERF-21/CORE-07).
     * `updated_at` bleibt (sonst stempelte ON UPDATE jeden Beitrag als geändert).
     *
     * @return int geänderte Beiträge
     */
    public static function fillPublishedAt(Database $db): int
    {
        $posts = $db->getPrefix() . 'posts';
        $changed = 0;
        $lastId = 0;
        do {
            $ids = array_map('intval', $db->get_col(
                "SELECT id FROM {$posts} WHERE status = 'published' AND published_at IS NULL AND id > ? ORDER BY id LIMIT " . self::BATCH,
                [$lastId]
            ));
            if ($ids === []) {
                break;
            }
            $lastId = max($ids);
            $changed += $db->execute(
                "UPDATE {$posts} SET published_at = COALESCE(created_at, CURRENT_TIMESTAMP), updated_at = updated_at
                 WHERE id IN (" . implode(',', $ids) . ") AND published_at IS NULL"
            )->rowCount();
        } while (count($ids) === self::BATCH);

        return $changed;
    }

    /**
     * Schlagwörter aus `posts.tags` (kommagetrennt, wie bis 4.3.5 vom Beitragseditor und alten Importen geschrieben) in
     * `post_tags`/`post_tag_rel` übernehmen. Zerlegung und Slug wie PostsModule::normalizeTagInput() (Trennzeichen Komma und
     * Zeilenumbruch, `Slug::fromText($name, 100)`, Name auf 100 Zeichen gekürzt). Vorhandene Schlagwörter werden über den Slug
     * gefunden und nicht umbenannt; vorhandene Zuordnungen bleiben (`INSERT IGNORE`). `post_count` der berührten Schlagwörter
     * wird neu gezählt.
     *
     * @return int neue Zuordnungen
     */
    public static function migrateLegacyTags(Database $db): int
    {
        $prefix = $db->getPrefix();
        $inserted = 0;
        $lastId = 0;
        do {
            $rows = $db->get_results(
                "SELECT id, tags, COALESCE(published_at, created_at) AS sort_at FROM {$prefix}posts
                 WHERE id > ? AND tags IS NOT NULL AND tags <> '' ORDER BY id LIMIT " . self::TAG_BATCH,
                [$lastId]
            );
            if ($rows === []) {
                break;
            }
            $lastId = (int) end($rows)->id;

            $wanted = [];
            $names = [];
            foreach ($rows as $row) {
                foreach (self::parseLegacyTags((string) ($row->tags ?? '')) as $slug => $name) {
                    $wanted[(int) $row->id][$slug] = true;
                    $names[$slug] ??= $name;
                }
            }
            if ($names === []) {
                continue;
            }

            $tagIds = self::tagIds($db, array_keys($names));
            foreach (array_diff_key($names, $tagIds) as $slug => $name) {
                $db->execute("INSERT IGNORE INTO {$prefix}post_tags (name, slug) VALUES (?, ?)", [$name, (string) $slug]);
            }
            if (count($tagIds) < count($names)) {
                $tagIds = self::tagIds($db, array_keys($names));
            }

            $values = [];
            $params = [];
            $sortAt = [];
            foreach ($rows as $row) {
                $sortAt[(int) $row->id] = $row->sort_at;
            }
            $touched = [];
            foreach ($wanted as $postId => $slugs) {
                foreach (array_keys($slugs) as $slug) {
                    $tagId = $tagIds[(string) $slug] ?? 0;
                    if ($tagId <= 0) {
                        continue;
                    }
                    $values[] = '(?, ?, ?)';
                    array_push($params, $postId, $tagId, $sortAt[$postId] ?? null);
                    $touched[$tagId] = true;
                }
            }
            if ($values === []) {
                continue;
            }
            $inserted += $db->execute(
                "INSERT IGNORE INTO {$prefix}post_tag_rel (post_id, tag_id, sort_at) VALUES " . implode(', ', $values),
                $params
            )->rowCount();
            $db->execute(
                "UPDATE {$prefix}post_tags t SET post_count = (SELECT COUNT(*) FROM {$prefix}post_tag_rel r WHERE r.tag_id = t.id)
                 WHERE t.id IN (" . implode(',', array_map('intval', array_keys($touched))) . ')'
            );
        } while (count($rows) === self::TAG_BATCH);

        return $inserted;
    }

    /**
     * `post_tag_rel.sort_at` = `COALESCE(published_at, created_at)` des Beitrags, in Stapeln über die Zeilen-ID.
     *
     * @return int geänderte Zuordnungen
     */
    public static function fillTagSortAt(Database $db): int
    {
        $prefix = $db->getPrefix();
        $bounds = $db->get_results("SELECT MIN(id) AS lo, MAX(id) AS hi FROM {$prefix}post_tag_rel")[0] ?? null;
        $lo = (int) ($bounds->lo ?? 0);
        $hi = (int) ($bounds->hi ?? 0);
        $changed = 0;
        for ($from = $lo; $hi > 0 && $from <= $hi; $from += self::BATCH * 5) {
            $changed += $db->execute(
                "UPDATE {$prefix}post_tag_rel r INNER JOIN {$prefix}posts p ON p.id = r.post_id
                 SET r.sort_at = COALESCE(p.published_at, p.created_at)
                 WHERE r.id BETWEEN ? AND ? AND NOT (r.sort_at <=> COALESCE(p.published_at, p.created_at))",
                [$from, $from + self::BATCH * 5 - 1]
            )->rowCount();
        }

        return $changed;
    }

    /**
     * `sort_at` der Zuordnungen eines Beitrags neu setzen. Für Schreiber, die Schlagwörter, `published_at` oder `created_at`
     * eines Beitrags ändern (Beitragseditor, Import, Inhaltsaustausch; AP-436-04).
     */
    public static function refreshTagSortAt(Database $db, int $postId): void
    {
        if ($postId <= 0) {
            return;
        }
        $prefix = $db->getPrefix();
        $db->execute(
            "UPDATE {$prefix}post_tag_rel r INNER JOIN {$prefix}posts p ON p.id = r.post_id
             SET r.sort_at = COALESCE(p.published_at, p.created_at)
             WHERE r.post_id = ? AND NOT (r.sort_at <=> COALESCE(p.published_at, p.created_at))",
            [$postId]
        );
    }

    /**
     * Rohe Sitzungskennungen in `page_views`, `core_web_vitals` und `feature_usage` durch Besucherschlüssel ersetzen (PRIV-01).
     * Leere Werte, schon gehashte (`vk1:…`) und die Ersatzkennungen der Funktionsnutzung ohne Sitzung (`fallback-…`, ein Hash aus
     * IP-Adresse, User-Agent und Tag) bleiben unverändert; ein abgebrochener Lauf setzt beim nächsten Mal fort, ohne doppelt zu
     * hashen.
     *
     * `feature_usage` hat den eindeutigen Schlüssel `(feature_key, session_id, usage_date)`: Hat dieselbe Sitzung die Funktion am
     * selben Tag nach dem Update schon mit Besucherschlüssel genutzt, wird die Altzeile in diese Zeile übernommen (Zähler addiert,
     * frühester erster und spätester letzter Zeitpunkt) und gelöscht. `last_used_at` bleibt beim Umschreiben erhalten (die Spalte
     * hat ON UPDATE CURRENT_TIMESTAMP), damit die Löschfrist der Funktionsnutzung nicht neu beginnt.
     *
     * @return int geänderte Zeilen (umgeschrieben oder übernommen)
     */
    public static function hashVisitorKeys(Database $db): int
    {
        $changed = 0;
        foreach (['page_views', 'core_web_vitals', 'feature_usage'] as $tableName) {
            $table = $db->getPrefix() . $tableName;
            if (!$db->tableExists($table)) {
                continue;
            }
            $featureUsage = $tableName === 'feature_usage';
            $lastId = 0;
            do {
                $rows = $db->get_results(
                    "SELECT id, session_id FROM {$table} WHERE id > ? ORDER BY id LIMIT " . self::BATCH,
                    [$lastId]
                );
                if ($rows === []) {
                    break;
                }
                $lastId = (int) end($rows)->id;
                $cases = [];
                $params = [];
                $keys = [];
                foreach ($rows as $row) {
                    $raw = (string) ($row->session_id ?? '');
                    if ($raw === '' || VisitorKey::isKey($raw) || ($featureUsage && str_starts_with($raw, 'fallback-'))) {
                        continue;
                    }
                    $key = (string) VisitorKey::fromSessionId($raw);
                    $cases[] = 'WHEN ? THEN ?';
                    array_push($params, (int) $row->id, $key);
                    $keys[(int) $row->id] = $key;
                }
                if ($keys === []) {
                    continue;
                }
                $ids = implode(',', array_keys($keys));
                if (!$featureUsage) {
                    $changed += $db->execute(
                        "UPDATE {$table} SET session_id = CASE id " . implode(' ', $cases) . " ELSE session_id END WHERE id IN ({$ids})",
                        $params
                    )->rowCount();
                    continue;
                }
                // IGNORE: Zeilen, deren Schlüssel am selben Tag für dieselbe Funktion schon existiert, bleiben roh und werden
                // unten übernommen.
                $changed += $db->execute(
                    "UPDATE IGNORE {$table} SET session_id = CASE id " . implode(' ', $cases) . " ELSE session_id END,
                     last_used_at = last_used_at WHERE id IN ({$ids})",
                    $params
                )->rowCount();
                $changed += self::mergeFeatureUsageDuplicates($db, $table, $keys);
            } while (count($rows) === self::BATCH);
        }

        return $changed;
    }

    /**
     * Übernimmt die nach dem Umschreiben noch rohen Zeilen der Funktionsnutzung in die Zeile mit dem Besucherschlüssel.
     *
     * @param array<int, string> $keys ID => Besucherschlüssel
     */
    private static function mergeFeatureUsageDuplicates(Database $db, string $table, array $keys): int
    {
        $merged = 0;
        $leftovers = $db->get_results(
            "SELECT id, feature_key, usage_date, user_id, use_count, first_used_at, last_used_at FROM {$table}
             WHERE id IN (" . implode(',', array_keys($keys)) . ") AND session_id NOT LIKE 'vk1:%'"
        );
        foreach ($leftovers as $row) {
            $id = (int) $row->id;
            $key = $keys[$id] ?? null;
            if ($key === null) {
                continue;
            }
            $target = (int) ($db->get_var(
                "SELECT id FROM {$table} WHERE feature_key = ? AND session_id = ? AND usage_date = ? LIMIT 1",
                [(string) $row->feature_key, $key, (string) $row->usage_date]
            ) ?? 0);
            if ($target > 0 && $target !== $id) {
                $db->execute(
                    "UPDATE {$table} SET use_count = use_count + ?, user_id = COALESCE(user_id, ?),
                        first_used_at = LEAST(COALESCE(first_used_at, ?), COALESCE(?, first_used_at)),
                        last_used_at = GREATEST(COALESCE(last_used_at, ?), COALESCE(?, last_used_at))
                     WHERE id = ?",
                    [(int) $row->use_count, $row->user_id, $row->first_used_at, $row->first_used_at, $row->last_used_at, $row->last_used_at, $target]
                );
                $merged += $db->execute("DELETE FROM {$table} WHERE id = ?", [$id])->rowCount();
            } else {
                // Zielzeile inzwischen weg (Löschfrist): doch umschreiben.
                $merged += $db->execute(
                    "UPDATE IGNORE {$table} SET session_id = ?, last_used_at = last_used_at WHERE id = ?",
                    [$key, $id]
                )->rowCount();
            }
        }

        return $merged;
    }

    /**
     * Zerlegung wie PostsModule::normalizeTagInput(): Slug => Name, je Beitrag ohne doppelte Slugs.
     *
     * @return array<string, string>
     */
    public static function parseLegacyTags(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[,\n]+/', $raw) ?: [] as $value) {
            $name = trim((string) $value);
            if ($name === '') {
                continue;
            }
            $slug = Slug::fromText($name, 100);
            if ($slug === '' || isset($out[$slug])) {
                continue;
            }
            $out[$slug] = function_exists('mb_substr') ? mb_substr($name, 0, 100) : substr($name, 0, 100);
        }

        return $out;
    }

    /**
     * @param list<string|int> $slugs
     * @return array<string, int>
     */
    private static function tagIds(Database $db, array $slugs): array
    {
        $out = [];
        foreach (array_chunk(array_map('strval', $slugs), 500) as $chunk) {
            foreach ($db->get_results(
                "SELECT id, slug FROM {$db->getPrefix()}post_tags WHERE slug IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')',
                $chunk
            ) as $row) {
                $out[(string) $row->slug] = (int) $row->id;
            }
        }

        return $out;
    }

    /** @param list<string> $tables Tabellennamen ohne Präfix */
    private static function tablesExist(Database $db, array $tables): bool
    {
        foreach ($tables as $table) {
            try {
                if (!$db->tableExists($db->getPrefix() . $table)) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, true> */
    private static function doneMarkers(Database $db): array
    {
        try {
            $rows = $db->get_col(
                "SELECT option_name FROM {$db->getPrefix()}settings WHERE option_name IN (" . implode(',', array_fill(0, count(self::MARKERS), '?')) . ')',
                self::MARKERS
            );
        } catch (\Throwable) {
            return self::$done;
        }
        foreach ($rows as $marker) {
            self::$done[(string) $marker] = true;
        }

        return self::$done;
    }

    private static function setMarker(Database $db, string $marker): void
    {
        $db->execute(
            "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 0)
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            [$marker, gmdate('Y-m-d H:i:s')]
        );
        self::$done[$marker] = true;
    }

    /**
     * Indizes einer Tabelle (Name => Spalten in Kleinschreibung, Indexreihenfolge) oder null, wenn die Tabelle fehlt.
     *
     * @return array<string, list<string>>|null
     */
    private static function loadIndexes(Database $db, string $table): ?array
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
            return null;
        }
        try {
            $statement = $db->getPdo()->query("SHOW INDEX FROM {$table}");
            $rows = $statement instanceof \PDOStatement ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['Key_name']][(int) $row['Seq_in_index'] - 1] = strtolower((string) $row['Column_name']);
        }
        foreach ($out as &$columns) {
            ksort($columns);
            $columns = array_values($columns);
        }
        unset($columns);

        return $out === [] ? null : $out;
    }

    private static function liftTimeLimit(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
    }
}
