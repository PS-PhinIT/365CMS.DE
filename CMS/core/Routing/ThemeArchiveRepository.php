<?php
/**
 * Theme Archive Repository
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS\Routing;

use CMS\Database;
use CMS\Services\Content\PostTags;
use CMS\Services\Content\Translation\TermTranslationService;

if (!defined('ABSPATH')) {
    exit;
}

final class ThemeArchiveRepository
{
    /**
     * Release-Prüfung 4.1.0 (PERF, db:8): Cache-Schlüssel der Kategorie- und Schlagwort-Übersichten.
     * Je Schlüssel liegt eine Map „Locale|Ausdruck-Hash“ => {until, items}; die URLs werden beim Lesen gebaut.
     */
    public const OVERVIEW_CACHE_KEYS = [
        'category' => 'theme_archive_overview_category',
        'tag' => 'theme_archive_overview_tag',
        // Integration 4.3.6 (PERF-19 mit THEME-25): gekürzte Varianten (Seitenleiste, Startseite: erste n Schlagwörter) unter eigenem
        // Schlüssel. Die volle Übersicht laden auch Schlagwort- und Kategorieseiten (hreflang der anderen Sprache); läge sie im selben
        // Eintrag, läse jede Seite mit Schlagwortwolke die ganze Liste aller Schlagwörter mit.
        'tag_limited' => 'theme_archive_overview_tag_limited',
        // Audit 4.2.0 (AP-12.1): Beitragszahl je Kategorie für die Kategorie-Leiste des Standard-Themes (Kopf, Seitenleiste, Fuß).
        'category_counts' => 'theme_archive_category_counts',
        // 4.3.6 (AP-436-04): Generation der Listenkennzahlen (listStats()). Die Kennzahlen selbst liegen je Liste unter eigenem
        // Schlüssel (LIST_STATS_KEY_PREFIX); wer diesen kleinen Eintrag löscht, verwirft sie alle.
        'list_counts' => 'theme_archive_list_counts',
        // 4.3.6 (PERF-02): Schlagwort-Slugs ohne Treffer im Altbestand `posts.tags`, solange dessen Übernahme aussteht.
        'legacy_tag_misses' => 'theme_archive_legacy_tag_misses',
    ];

    /** 4.3.6 (CORE-07): Ergebnis von hasUndatedPublishedPosts() je Prozess (Anfrage). */
    private static ?bool $undated = null;

    /** 4.3.6 (PERF-02): Höchstzahl gemerkter Fehltreffer (zufällige /tag/…-Adressen sollen den Eintrag nicht beliebig wachsen lassen). */
    private const LEGACY_TAG_MISS_LIMIT = 500;

    /**
     * 4.3.6 (PERF-02): Höchstlänge eines Schlagwort-Slugs (Spalte `post_tags.slug`, Slug::fromText($name, 100)). Längere Slugs aus
     * der Adresse sind ohne Datenbankzugriff 404.
     */
    public const TAG_SLUG_MAX_LENGTH = 100;

    /**
     * 4.3.6 (PERF-02): Höchstlänge eines Slugs, den der Freitext `posts.tags` liefern kann (Name höchstens 100 Zeichen,
     * normalizeArchiveSlug() macht aus ä, ö, ü, ß je zwei Zeichen). Gilt bis zur Übernahme nach `post_tag_rel`.
     */
    public const LEGACY_TAG_SLUG_MAX_LENGTH = 200;

    /**
     * 4.3.6 (AP-436-04): Präfix der Listenkennzahlen, ein Eintrag je Liste, Sprache und Sichtbarkeitsausdruck (vorher alle in einem
     * Eintrag: wuchs mit jedem besuchten Schlagwort und Autor, wurde bei jedem Aufruf ganz gelesen und je neuer Liste ganz neu
     * geschrieben).
     */
    public const LIST_STATS_KEY_PREFIX = 'theme_archive_list_counts:';

    /** 4.3.6 (AP-436-04): Lebensdauer der Generation der Listenkennzahlen (fehlt sie, entsteht eine neue). */
    private const LIST_STATS_GENERATION_TTL = 86400;

    /**
     * 4.3.6 (PERF-19): Höchstzahl der Schlagwörter mit derselben Zahl wie das n-te, die computeTagOverview() für die Grenze der
     * Auswahl lädt (Sortierfolge der Datenbank nach Name). Bis zu dieser Zahl folgt die Auswahl der natürlichen Sortierung nach Titel.
     */
    private const TAG_TIE_ROWS = 200;

    /** Release-Prüfung 4.1.0 (PERF, db:8): Höchstalter eines Eintrags in Sekunden (Schreibzugriffe über rohes PDO). */
    public const OVERVIEW_CACHE_TTL = 600;

    /**
     * Release-Prüfung 4.1.0 (PERF, db:8): verwirft die gecachten Übersichten. Database::noteWrite() ruft das bei
     * Schreibzugriffen auf posts/post_categories/post_category_rel/post_tags/post_tag_rel auf.
     */
    public static function invalidateOverviewCache(): void
    {
        self::$undated = null;
        if (!defined('ABSPATH')) {
            return;
        }

        try {
            $cache = \CMS\CacheManager::instance();
            foreach (self::OVERVIEW_CACHE_KEYS as $key) {
                $cache->delete($key);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, db:8): liefert die Übersicht aus dem Cache oder berechnet sie neu.
     * Ein Eintrag gilt höchstens OVERVIEW_CACHE_TTL Sekunden und nie über die nächste geplante Veröffentlichung
     * hinaus, damit zeitgesteuerte Beiträge wie bisher pünktlich mitzählen.
     *
     * @param \Closure(): array<int,array<string,mixed>> $compute Übersicht ohne `url`
     * @return array<int,array<string,mixed>>
     */
    private function cachedOverview(string $kind, string $locale, string $localeAvailabilityExpression, \Closure $compute, string $variant = ''): array
    {
        $cacheKey = self::OVERVIEW_CACHE_KEYS[$kind];
        $entryKey = $locale . '|' . md5($localeAvailabilityExpression);
        if ($variant !== '') {
            // 4.3.6 (PERF-19): eigener Eintrag je Variante (z. B. nur die ersten 20 Schlagwörter der Seitenleiste), unter eigenem
            // Cache-Schlüssel, sofern es einen gibt (OVERVIEW_CACHE_KEYS['tag_limited']).
            $entryKey .= '|' . $variant;
            $cacheKey = self::OVERVIEW_CACHE_KEYS[$kind . '_limited'] ?? $cacheKey;
        }
        $now = time();
        $cache = null;
        $stored = [];

        try {
            $cache = \CMS\CacheManager::instance();
            $stored = $cache->get($cacheKey, []);
            $stored = is_array($stored) ? $stored : [];
        } catch (\Throwable) {
            $cache = null;
        }

        $entry = $stored[$entryKey] ?? null;
        if (is_array($entry) && (int) ($entry['until'] ?? 0) > $now && is_array($entry['items'] ?? null)) {
            $items = $entry['items'];
        } else {
            try {
                $items = $compute();
            } catch (\Throwable $e) {
                // 4.3.6 (PERF-19): Scheitert der Neuaufbau, den abgelaufenen Stand weiter ausliefern statt die Seite scheitern zu
                // lassen (und den Neuaufbau bei jedem folgenden Aufruf zu wiederholen). Ohne alten Stand bleibt der Fehler.
                if (!is_array($entry) || !is_array($entry['items'] ?? null)) {
                    throw $e;
                }
                $items = $entry['items'];
                $cache = null;
            }
            if ($cache !== null) {
                $until = $now + self::OVERVIEW_CACHE_TTL;
                $nextPublication = $this->nextScheduledPublication();
                if ($nextPublication !== null) {
                    $until = min($until, $nextPublication);
                }
                if ($until > $now) {
                    foreach ($stored as $key => $value) {
                        if (!is_array($value) || (int) ($value['until'] ?? 0) <= $now) {
                            unset($stored[$key]);
                        }
                    }
                    $stored[$entryKey] = ['until' => $until, 'items' => $items];
                    try {
                        $cache->set($cacheKey, $stored, max(1, max(array_map(static fn (array $value): int => (int) $value['until'], $stored)) - $now));
                    } catch (\Throwable) {
                    }
                }
            }
        }

        if ($kind === 'category' || $kind === 'tag') {
            foreach ($items as &$item) {
                $item['url'] = \cms_get_archive_url($kind, (string) ($item['slug'] ?? ''), $locale);
            }
            unset($item);
        }

        return array_values($items);
    }

    /**
     * 4.3.6 (AP-436-04): Kennzahlen einer Beitragsliste (Gesamtzahl, Zahl ohne Sortierschlüssel usw.), ein Cache-Eintrag je Liste
     * (`theme_archive_list_counts:` + md5 aus Liste, Sprache und Ausdruck). Gültig, solange die Generation stimmt (verworfen bei jeder
     * Änderung an Beiträgen und Schlagwörtern über invalidateOverviewCache(), Database::noteWrite()), höchstens OVERVIEW_CACHE_TTL
     * Sekunden und nie über die nächste geplante Veröffentlichung hinaus. Listen mit Suchbegriff nicht über diese Methode.
     *
     * Vorher lagen alle Listen in einem Eintrag: Ein Crawler über viele Schlagwort- oder Autorenseiten ließ ihn linear wachsen,
     * jeder Aufruf von Startseite, Blog und Feed (hasUndatedPublishedPosts()) las ihn ganz, jede neue Liste schrieb ihn ganz neu
     * (10.000 Listen: 1,4 MB, 9 ms Lesen, 33 MB Speicher), und parallele Aufrufe überschrieben sich gegenseitig ihre Einträge.
     *
     * @param string $scope Liste, z. B. `blog` oder `author:5`
     * @param \Closure(): array<string,int> $compute
     * @return array<string,int>
     */
    public function listStats(string $scope, string $locale, string $localeAvailabilityExpression, \Closure $compute): array
    {
        $now = time();
        try {
            $cache = \CMS\CacheManager::instance();
        } catch (\Throwable) {
            return array_map('intval', $compute());
        }

        // Generation vor der Zählung lesen: Verwirft ein Schreiber sie währenddessen, landet ein veralteter Stand unter der alten.
        $generation = self::listStatsGeneration($cache);
        $key = self::LIST_STATS_KEY_PREFIX . md5($scope . '|' . $locale . '|' . $localeAvailabilityExpression);
        try {
            $entry = $cache->get($key);
        } catch (\Throwable) {
            $entry = null;
        }
        $stored = is_array($entry) && is_array($entry['stats'] ?? null) ? array_map('intval', $entry['stats']) : null;
        if ($stored !== null && $generation !== null && ($entry['generation'] ?? null) === $generation && (int) ($entry['until'] ?? 0) > $now) {
            return $stored;
        }

        try {
            $stats = array_map('intval', $compute());
        } catch (\Throwable $e) {
            // Wie cachedOverview(): scheitert die Zählung, den letzten Stand ausliefern statt die Seite scheitern zu lassen.
            if ($stored === null) {
                throw $e;
            }

            return $stored;
        }

        if ($generation !== null) {
            $until = $now + self::OVERVIEW_CACHE_TTL;
            $nextPublication = $this->nextScheduledPublication();
            if ($nextPublication !== null) {
                $until = min($until, $nextPublication);
            }
            if ($until > $now) {
                try {
                    $cache->set($key, ['generation' => $generation, 'until' => $until, 'stats' => $stats], $until - $now);
                } catch (\Throwable) {
                }
            }
        }

        return $stats;
    }

    /**
     * 4.3.6 (AP-436-04): Generation der Listenkennzahlen (kleiner Eintrag OVERVIEW_CACHE_KEYS['list_counts']). invalidateOverviewCache()
     * löscht ihn; der nächste Leser legt eine neue, zufällige Generation an, und alle Einträge der alten gelten nicht mehr (ohne
     * Liste der Schlüssel und ohne Lesen-Ändern-Schreiben). null: Cache nicht beschreibbar, dann wird nichts gespeichert.
     */
    private static function listStatsGeneration(\CMS\CacheManager $cache): ?string
    {
        $key = self::OVERVIEW_CACHE_KEYS['list_counts'];
        try {
            $generation = $cache->get($key);
            if (is_string($generation) && $generation !== '') {
                return $generation;
            }
            $generation = bin2hex(random_bytes(8));

            return $cache->set($key, $generation, self::LIST_STATS_GENERATION_TTL) ? $generation : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 4.3.6 (CORE-07, PERF-21): Gibt es veröffentlichte Beiträge ohne `published_at`? Schema v29 füllt das Feld für alle
     * veröffentlichten Beiträge aus `created_at` (Marke schema_v29_published_at); danach sortieren die Listen direkt nach
     * `published_at` über die Indizes. Solange es solche Beiträge gibt (Übernahme ausstehend, Schreiber ohne Datum), bleibt der
     * Sortierschlüssel COALESCE(published_at, created_at): richtig, nur langsamer.
     */
    public function hasUndatedPublishedPosts(): bool
    {
        if (self::$undated === null) {
            try {
                self::$undated = ($this->listStats('undated', '', '', static function (): array {
                    $db = Database::instance();

                    return ['undated' => $db->get_var(
                        "SELECT 1 FROM {$db->getPrefix()}posts WHERE status = 'published' AND published_at IS NULL LIMIT 1"
                    ) !== null ? 1 : 0];
                })['undated'] ?? 1) > 0;
            } catch (\Throwable) {
                self::$undated = true;
            }
        }

        return self::$undated;
    }

    /**
     * 4.3.6 (CORE-07): Sortierschlüssel öffentlicher Beitragslisten (absteigend, Gleichstand nach `id` absteigend). Ohne Beiträge
     * ohne Datum direkt `published_at` (Index nutzbar, z. B. idx_status_locale_*, idx_posts_author_status_published).
     */
    public function postSortKey(string $alias = 'p'): string
    {
        $column = rtrim($alias, '.') . '.';

        return $this->hasUndatedPublishedPosts()
            ? "COALESCE({$column}published_at, {$column}created_at)"
            : "{$column}published_at";
    }

    /** Nur für Tests: gemerkte Kennzahlen dieses Prozesses verwerfen. */
    public static function resetRequestState(): void
    {
        self::$undated = null;
    }

    /**
     * 4.3.6 (PERF-02): Ist die Übernahme der Freitext-Schlagwörter `posts.tags` nach `post_tag_rel` gelaufen (Schema v29, Marke
     * schema_v29_legacy_tags)? Dann gibt es keine Schlagwörter mehr nur im Freitext, und ein unbekannter Slug ist ohne Suche 404.
     */
    public function legacyTagsMigrated(): bool
    {
        try {
            return \CMS\Services\Schema\SchemaV29::isDone(Database::instance(), \CMS\Services\Schema\SchemaV29::MARKER_LEGACY_TAGS);
        } catch (\Throwable) {
            return false;
        }
    }

    /** 4.3.6 (PERF-02): Lieferte die Suche im Freitext `posts.tags` für diesen Slug zuletzt nichts (und gilt das noch)? */
    public function isLegacyTagMiss(string $slug): bool
    {
        try {
            $misses = \CMS\CacheManager::instance()->get(self::OVERVIEW_CACHE_KEYS['legacy_tag_misses'], []);
        } catch (\Throwable) {
            return false;
        }

        return is_array($misses) && (int) ($misses[$slug] ?? 0) > time();
    }

    /**
     * 4.3.6 (PERF-02): Fehltreffer der Freitextsuche merken, bis sich Beiträge oder Schlagwörter ändern (invalidateOverviewCache()),
     * höchstens OVERVIEW_CACHE_TTL Sekunden und nie über die nächste geplante Veröffentlichung hinaus.
     */
    public function rememberLegacyTagMiss(string $slug): void
    {
        // Längere Slugs kann der Freitext nicht liefern; ThemeRouter beantwortet sie vorher mit 404 (Eintrag bleibt klein).
        if ($slug === '' || strlen($slug) > self::LEGACY_TAG_SLUG_MAX_LENGTH) {
            return;
        }
        try {
            $cache = \CMS\CacheManager::instance();
            $key = self::OVERVIEW_CACHE_KEYS['legacy_tag_misses'];
            $misses = $cache->get($key, []);
            $misses = is_array($misses) ? $misses : [];
            $now = time();
            $until = $now + self::OVERVIEW_CACHE_TTL;
            $nextPublication = $this->nextScheduledPublication();
            if ($nextPublication !== null) {
                $until = min($until, $nextPublication);
            }
            if ($until <= $now) {
                return;
            }
            $misses = array_filter($misses, static fn (mixed $value): bool => (int) $value > $now);
            unset($misses[$slug]);
            $misses[$slug] = $until;
            if (count($misses) > self::LEGACY_TAG_MISS_LIMIT) {
                $misses = array_slice($misses, -self::LEGACY_TAG_MISS_LIMIT, null, true);
            }
            $cache->set($key, $misses, max(1, max(array_map('intval', $misses)) - $now));
        } catch (\Throwable) {
        }
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, db:8): Zeitpunkt der nächsten geplanten Veröffentlichung (Unix-Zeit) oder null.
     */
    private function nextScheduledPublication(): ?int
    {
        try {
            $db = Database::instance();
            $next = $db->get_var(
                "SELECT MIN(published_at) FROM {$db->getPrefix()}posts WHERE status = 'published' AND published_at > ?",
                [date('Y-m-d H:i:s')]
            );
        } catch (\Throwable) {
            return null;
        }

        $timestamp = is_string($next) && $next !== '' ? strtotime($next) : false;

        return $timestamp !== false ? (int) $timestamp : null;
    }
    /**
     * @return array<int,int>
     */
    public function getCategoryArchiveIds(int $categoryId): array
    {
        if ($categoryId <= 0) {
            return [];
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();
        $rows = $db->get_results(
            "SELECT id, parent_id FROM {$prefix}post_categories",
            []
        ) ?: [];

        $byParent = [];
        foreach ($rows as $row) {
            $parentId = (int) ($row->parent_id ?? 0);
            $byParent[$parentId][] = (int) ($row->id ?? 0);
        }

        $collected = [];
        $walker = function (int $currentId) use (&$walker, &$collected, $byParent): void {
            if ($currentId <= 0 || isset($collected[$currentId])) {
                return;
            }

            $collected[$currentId] = true;
            foreach ($byParent[$currentId] ?? [] as $childId) {
                $walker((int) $childId);
            }
        };

        $walker($categoryId);

        return array_map('intval', array_keys($collected));
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function getPublishedCategoryOverview(string $locale, string $localeAvailabilityExpression): array
    {
        // Release-Prüfung 4.1.0 (PERF, db:8): nicht bei jedem Sidebar-Aufruf alle veröffentlichten Beiträge lesen.
        return $this->cachedOverview('category', $locale, $localeAvailabilityExpression,
            fn (): array => $this->computeCategoryOverview($locale, $localeAvailabilityExpression));
    }

    /**
     * Audit 4.2.0 (AP-12.1): Zahl der veröffentlichten Beiträge je Kategorie (Hauptkategorie oder Zuordnung, jeder Beitrag einmal),
     * aus demselben Cache wie die Übersichten. Das Standard-Theme las dafür bei jedem Seitenaufruf alle veröffentlichten Beiträge
     * und alle Zuordnungen (bei 5.000 Beiträgen rund 6.000 Zeilen in zwei Abfragen).
     *
     * @return array<int,int> Kategorie-ID => Zahl der Beiträge (nur Kategorien mit Beiträgen)
     */
    public function getPublishedCategoryPostCounts(string $locale, string $localeAvailabilityExpression): array
    {
        $items = $this->cachedOverview('category_counts', $locale, $localeAvailabilityExpression,
            fn (): array => $this->computeCategoryPostCounts($localeAvailabilityExpression));

        $counts = [];
        foreach ($items as $item) {
            $categoryId = (int) ($item['id'] ?? 0);
            if ($categoryId > 0) {
                $counts[$categoryId] = (int) ($item['count'] ?? 0);
            }
        }

        return $counts;
    }

    /**
     * @return list<array{id:int,count:int}>
     */
    private function computeCategoryPostCounts(string $localeAvailabilityExpression): array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $publication = \cms_post_publication_where('p');
        $rows = $db->get_results(
            "SELECT category_id, COUNT(*) AS post_count
             FROM (
                 SELECT p.id AS post_id, p.category_id AS category_id
                 FROM {$prefix}posts p
                 WHERE {$publication}
                   AND {$localeAvailabilityExpression}
                   AND p.category_id IS NOT NULL
                   AND p.category_id > 0
                 UNION
                 SELECT p.id AS post_id, pcr.category_id AS category_id
                 FROM {$prefix}post_category_rel pcr
                 INNER JOIN {$prefix}posts p ON p.id = pcr.post_id
                 WHERE {$publication}
                   AND {$localeAvailabilityExpression}
             ) assigned
             GROUP BY category_id"
        ) ?: [];

        $items = [];
        foreach ($rows as $row) {
            $categoryId = (int) ($row->category_id ?? 0);
            if ($categoryId > 0) {
                $items[] = ['id' => $categoryId, 'count' => (int) ($row->post_count ?? 0)];
            }
        }

        return $items;
    }

    /**
     * 4.3.6 (PERF-19): Zahlen per SQL (GROUP BY über computeCategoryPostCounts()) statt aller Zuordnungszeilen als PHP-Objekte
     * (50.000 Beiträge: rund 60.000 Zeilen je Neuaufbau).
     *
     * @return array<int,array<string,mixed>> Übersicht ohne `url`
     */
    private function computeCategoryOverview(string $locale, string $localeAvailabilityExpression): array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $categories = $db->get_results(
            "SELECT id, name, slug, slug_en, description, parent_id
             FROM {$prefix}post_categories
             ORDER BY name ASC"
        ) ?: [];

        $counts = [];
        foreach ($this->computeCategoryPostCounts($localeAvailabilityExpression) as $row) {
            $counts[(int) $row['id']] = (int) $row['count'];
        }

        $terms = TermTranslationService::getInstance();
        $items = [];
        foreach ($categories as $category) {
            $category = (object) $terms->localize('category', (array) $category, $locale);
            $categoryId = (int) ($category->id ?? 0);
            $count = $counts[$categoryId] ?? 0;
            $slug = trim((string) ($category->slug ?? ''));

            if ($count <= 0 || $slug === '') {
                continue;
            }

            $items[] = [
                'title' => trim((string) ($category->name ?? 'Kategorie')),
                'slug' => $slug,
                'description' => trim((string) ($category->description ?? '')),
                'count' => $count,
            ];
        }

        usort($items, self::compareOverviewItems(...));

        return $items;
    }

    /**
     * SQL-Bedingung „dieser Begriff hat ein Archiv“ (4.4.6): mindestens ein öffentlicher Beitrag in der Sprache, bei Kategorien auch
     * in einer Unterkategorie. Dieselbe Regel wie die Archivseiten, damit Suche und Feed keine Begriffe zeigen, deren Archiv 404 ist.
     *
     * @param string $type `category` oder `tag`
     * @param string $alias Alias der Begriffstabelle in der Abfrage
     */
    public function publicTermCondition(string $type, string $alias, string $locale, string $localeAvailabilityExpression): string
    {
        $prefix = Database::instance()->getPrefix();
        if ($type === 'tag') {
            return "EXISTS (SELECT 1 FROM {$prefix}post_tag_rel ptr INNER JOIN {$prefix}posts p ON p.id = ptr.post_id WHERE ptr.tag_id = {$alias}.id AND "
                . \cms_post_publication_where('p') . " AND {$localeAvailabilityExpression})";
        }

        $counts = $this->getPublishedCategoryPostCounts($locale, $localeAvailabilityExpression);
        $parents = [];
        foreach ($counts !== [] ? Database::instance()->get_results("SELECT id, parent_id FROM {$prefix}post_categories") ?: [] : [] as $row) {
            $parents[(int) $row->id] = (int) ($row->parent_id ?? 0);
        }
        $ids = [];
        foreach (array_keys(array_filter($counts)) as $id) {
            for (; $id > 0 && !isset($ids[$id]); $id = $parents[$id] ?? 0) {
                $ids[$id] = $id;
            }
        }

        return $ids !== [] ? "{$alias}.id IN (" . implode(',', $ids) . ')' : '0 = 1';
    }

    /**
     * Schlagwörter mit Zahl der veröffentlichten Beiträge, meistverwendete zuerst.
     *
     * @param int|null $limit nur die ersten n Einträge (Seitenleiste, Startseite); null = alle (Übersichtsseite /tag)
     * @return array<int,array<string,mixed>>
     */
    public function getPublishedTagOverview(string $locale, string $localeAvailabilityExpression, ?int $limit = null): array
    {
        $limit = $limit !== null && $limit > 0 ? $limit : null;
        // Release-Prüfung 4.1.0 (PERF, db:8): Schlagwortwolke aus dem Cache statt Vollscan je Seitenaufruf.
        return $this->cachedOverview('tag', $locale, $localeAvailabilityExpression,
            fn (): array => $this->computeTagOverview($locale, $localeAvailabilityExpression, $limit), $limit !== null ? 'limit' . $limit : '');
    }

    /**
     * 4.3.6 (PERF-19): Zählung in SQL (eine Zeile je Schlagwort) statt jeder Zuordnung Beitrag × Schlagwort als PHP-Objekt; die
     * Freitextspalte `posts.tags` wird nicht mehr gelesen (Übernahme nach `post_tag_rel` mit Schema v29). Vorher bei 60.000 Beiträgen
     * rund 115 MB je Neuaufbau und mit memory_limit=128M dauerhaft HTTP 500 auf Startseite, Blog und Archiven.
     *
     * @return array<int,array<string,mixed>> Übersicht ohne `url`
     */
    private function computeTagOverview(string $locale, string $localeAvailabilityExpression, ?int $limit = null): array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $grouped = static fn (string $having, string $tail, array $params = []): array => $db->get_results(
            // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string -- Sichtbarkeitsausdruck aus fester Liste bzw. geprüftem Sprachcode, LIMIT als Ganzzahl
            "SELECT t.id, t.name, t.slug, t.slug_en, x.post_count
             FROM (
                 SELECT ptr.tag_id, COUNT(DISTINCT ptr.post_id) AS post_count
                 FROM {$prefix}post_tag_rel ptr
                 INNER JOIN {$prefix}posts p ON p.id = ptr.post_id
                 WHERE " . \cms_post_publication_where('p') . "
                   AND {$localeAvailabilityExpression}
                 GROUP BY ptr.tag_id{$having}
             ) x
             INNER JOIN {$prefix}post_tags t ON t.id = x.tag_id{$tail}",
            $params
        ) ?: [];

        if ($limit === null) {
            $rows = $grouped('', '');
        } else {
            // Die ersten n nach Zahl; Schlagwörter mit derselben Zahl wie das n-te kommen dazu, damit die Auswahl an der Grenze der
            // natürlichen Sortierung nach Titel folgt (wie die ganze Übersicht), nicht der Sortierfolge der Datenbank. Höchstens
            // TAG_TIE_ROWS davon (nach Name in der Sortierfolge der Datenbank): Bei einem langen Schwanz (z. B. Tausende einmal
            // verwendete Schlagwörter aus einem WordPress-Import, Grenze bei Zahl 1) lud der Neuaufbau sonst wieder alle als PHP-Objekte.
            $rows = $grouped('', ' ORDER BY x.post_count DESC LIMIT ' . (int) $limit);
            if (count($rows) === $limit) {
                $threshold = (int) end($rows)->post_count;
                $rows = array_merge(
                    array_values(array_filter($rows, static fn (object $row): bool => (int) $row->post_count > $threshold)),
                    $grouped(' HAVING COUNT(DISTINCT ptr.post_id) = ?', ' ORDER BY t.name ASC, t.id ASC LIMIT ' . self::TAG_TIE_ROWS, [$threshold])
                );
            }
        }

        $terms = TermTranslationService::getInstance();
        $items = [];
        foreach ($rows as $row) {
            $row = (object) $terms->localize('tag', (array) $row, $locale);
            $slug = trim((string) ($row->slug ?? ''));
            $count = (int) ($row->post_count ?? 0);
            if ($slug === '' || $count <= 0) {
                continue;
            }
            $title = trim((string) ($row->name ?? ''));
            $items[] = [
                'title' => $title !== '' ? $title : $slug,
                'slug' => $slug,
                'description' => '',
                'count' => $count,
            ];
        }

        usort($items, self::compareOverviewItems(...));

        return $limit !== null ? array_slice($items, 0, $limit) : $items;
    }

    /** Sortierung der Übersichten: meiste Beiträge zuerst, bei Gleichstand natürlich nach Titel. */
    private static function compareOverviewItems(array $left, array $right): int
    {
        $countCompare = ((int) ($right['count'] ?? 0)) <=> ((int) ($left['count'] ?? 0));
        if ($countCompare !== 0) {
            return $countCompare;
        }

        return strnatcasecmp((string) ($left['title'] ?? ''), (string) ($right['title'] ?? ''));
    }

    /**
     * @return array<int,array{name:string,slug:string}>
     */
    public function getPostTagRows(int $postId, string $locale = 'de'): array
    {
        if ($postId <= 0) {
            return [];
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();
        $rows = $db->get_results(
            "SELECT t.id, t.name, t.slug, t.slug_en
             FROM {$prefix}post_tags t
             INNER JOIN {$prefix}post_tag_rel ptr ON ptr.tag_id = t.id
             WHERE ptr.post_id = ?
             ORDER BY t.name ASC",
            [$postId]
        ) ?: [];

        return array_values(array_filter(array_map(static function (object $row) use ($locale): array {
            $tag = TermTranslationService::getInstance()->localize('tag', (array) $row, $locale);
            $name = trim((string) ($tag['name'] ?? ''));
            $slug = trim((string) ($tag['slug'] ?? ''));

            return $name !== '' && $slug !== ''
                ? ['name' => $name, 'slug' => $slug]
                : [];
        }, $rows)));
    }

    /**
     * Schlagwörter nach Namen in der Sprache und Reihenfolge, die nach dem Speichern gelten (Live-Vorschau, V44-03).
     *
     * @param list<array{name: string, slug: string}> $tags
     * @return list<array{name: string, slug: string}>
     */
    public function localizeTagNames(array $tags, string $locale): array
    {
        if ($tags === []) {
            return [];
        }
        $db = Database::instance();
        $known = PostTags::find($db, array_column($tags, 'name'));
        $result = $reserved = [];
        foreach ($tags as $tag) {
            if (!isset($known[$tag['name']])) {
                $tag['slug'] = $reserved[] = PostTags::freeSlug($db, $tag['name'], $reserved);
            }
            $stored = $known[$tag['name']] ?? $tag;
            $localized = isset($stored['id']) ? TermTranslationService::getInstance()->localize('tag', $stored, $locale) : $tag;
            $result[(string) $stored['name'] . "\0" . $stored['slug']] = ['name' => (string) ($localized['name'] ?? $tag['name']), 'slug' => (string) ($localized['slug'] ?? $tag['slug'])];
        }
        uksort($result, 'strcasecmp');

        return array_values($result);
    }

    public function normalizeArchiveSlug(string $value): string
    {
        $value = trim(mb_strtolower($value, 'UTF-8'));
        if ($value === '') {
            return '';
        }

        $value = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $value);
        $value = preg_replace('/[^a-z0-9]+/u', '-', $value) ?? '';

        return trim($value, '-');
    }

    /**
     * @return array<int,array{name:string,slug:string}>
     */
    public function parsePostTags(string $rawTags): array
    {
        $tags = [];

        foreach (array_filter(array_map('trim', explode(',', $rawTags))) as $tagName) {
            $tags[] = [
                'name' => $tagName,
                'slug' => $this->normalizeArchiveSlug($tagName),
            ];
        }

        return $tags;
    }
}
