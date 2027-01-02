<?php
/**
 * Site Search Service – Seitensuche für /search
 *
 * Treffer müssen alle Suchbegriffe im sichtbaren Text enthalten (Titel, Auszug, Inhalt).
 * Editor.js-JSON und HTML werden vor dem Abgleich in reinen Text umgewandelt, damit
 * JSON-Schlüssel, Blocktypen, CSS-Klassen oder Link-Adressen („text“, „version“, „https“ …)
 * keine Treffer erzeugen. Sortierung nach Relevanz oder Datum.
 *
 * Ablauf je Inhaltstyp: Die Datenbank liefert per LIKE eine Vorauswahl (jedes Wort in einer der
 * Spalten, neueste zuerst), anschließend prüft PHP den reinen Text und berechnet die Relevanz.
 * Gibt die Quelle einen Suchindex an (`index` = Typ und Sprache, siehe `SearchService`), prüft LIKE seit
 * 4.3.6 (Audit 4.3.6 PERF-22) nur noch die Zeilen, die laut Index passen können, und die Zeilen der letzten
 * zwei Stunden (geplante Veröffentlichungen gleicht der Index stündlich ab). Ohne Index liest LIKE wie bisher
 * alle Zeilen, dann mit Zeitlimit je Anweisung und höchstens zwei solchen Suchen gleichzeitig.
 * Zusätzlich ergänzt der Index die Vorauswahl um Treffer in der Grundform („Häuser“ findet „Haus“);
 * auch diese Zeilen durchlaufen die Bedingungen der Quelle und den Textabgleich.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;
use CMS\Logger;
use CMS\Services\Access\ContentAccess;
use CMS\Services\EditorJs\EditorJsContentNormalizer;

if (!defined('ABSPATH')) {
    exit;
}

final class SiteSearchService
{
    public const SORT_RELEVANCE = 'relevance';
    public const SORT_DATE = 'date';

    /** Höchstzahl an Treffern je Typ auf der Suchseite. */
    public const RESULT_LIMITS = [
        'post' => 60,
        'page' => 30,
        'category' => 20,
        'tag' => 20,
    ];

    private const MAX_QUERY_LENGTH = 200;
    private const MAX_TERMS = 8;

    /** Vorauswahl je Inhaltstyp aus der Datenbank (neueste zuerst), bevor der Textabgleich greift. */
    private const CANDIDATE_LIMIT = 400;

    /** Zusätzliche Kandidaten je Inhaltstyp aus dem Suchindex. */
    private const INDEX_CANDIDATE_LIMIT = 200;

    /** Höchstzahl an Index-Kandidaten für die IN-Liste der LIKE-Vorauswahl; darüber gilt der LIKE-Rückfall (PERF-22). */
    private const INDEX_PRESELECT_LIMIT = 5000;

    /** Zeilen der letzten Sekunden (Datumsspalte der Quelle) prüft LIKE immer direkt: geplante Beiträge, Index-Abgleich stündlich. */
    private const FRESH_WINDOW_SECONDS = 7200;

    /** LIKE-Rückfall ohne Index: Zeitlimit je Anweisung (Millisekunden, Filter `cms_search_scan_time_limit_ms`). */
    public const SCAN_TIME_LIMIT_MS = 1500;

    /** LIKE-Rückfall ohne Index: höchstens so viele gleichzeitig (Filter `cms_search_scan_concurrency`). */
    public const SCAN_CONCURRENCY = 2;

    /** Suchen je IP und Zeitfenster (Sekunden), über alle Suchfelder der Website zusammen. */
    public const RATE_LIMIT = 30;
    public const RATE_WINDOW = 60;

    /** Wartezeit auf einen freien Platz für den LIKE-Rückfall (Mikrosekunden). */
    private const SCAN_SLOT_WAIT_US = 2_000_000;

    /** Grundformen kürzer als diese Länge gelten nicht als Treffer (zu unspezifisch). */
    private const MIN_STEM_LENGTH = 3;

    /** Kurze Begriffe (≤ 3 Zeichen mit Buchstaben) müssen am Wortanfang stehen: „EWS“ trifft nicht „News“. */
    private const WORD_START_MAX_LENGTH = 3;

    private const SORT_ALIASES = [
        'relevance' => self::SORT_RELEVANCE,
        'relevanz' => self::SORT_RELEVANCE,
        'score' => self::SORT_RELEVANCE,
        'date' => self::SORT_DATE,
        'datum' => self::SORT_DATE,
        'newest' => self::SORT_DATE,
        'neueste' => self::SORT_DATE,
        'neu' => self::SORT_DATE,
        'date_desc' => self::SORT_DATE,
    ];

    /** Editor.js-Datenfelder ohne sichtbaren Text (Adressen, Layout, Technik). */
    private const NON_TEXT_KEYS = [
        'url', 'file', 'link', 'href', 'src', 'image', 'icon', 'id', 'type', 'style', 'level',
        'alignment', 'align', 'stretched', 'withborder', 'withbackground', 'withheadings',
        'service', 'source', 'embed', 'width', 'height', 'color', 'background', 'checked',
        'language', 'lang', 'mime', 'extension', 'size', 'target', 'rel', 'class', 'tunes',
    ];

    /** Ersetzungen von fold() nach der Kleinschreibung; SearchService faltet Indexbegriffe für die Vorauswahl damit. */
    public const FOLD_MAP = [
        'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'à' => 'a', 'á' => 'a', 'â' => 'a',
        'ã' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e',
        'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ò' => 'o',
        'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o', 'œ' => 'oe', 'ù' => 'u', 'ú' => 'u',
        'û' => 'u', 'ý' => 'y', 'ÿ' => 'y',
    ];

    /** Satzzeichen, die am Rand eines Suchworts entfernt werden. */
    private const TRIM_CHARACTERS = " \t\n\r\0\x0B.,;:!?()[]{}<>\"'`´„“”‚‘’«»…*";

    private static ?self $instance = null;

    private readonly Database $db;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
    }

    // ──────────────────────────────────────────────────────────
    //  Suchbegriff und Sortierung
    // ──────────────────────────────────────────────────────────

    /**
     * Zerlegt die Eingabe in Suchbegriffe.
     *
     * `terms` sind gefaltet (klein, ohne Akzente, ß als ss, Bindestriche als Leerzeichen) und werden im
     * reinen Text geprüft; Phrasen in Anführungszeichen bleiben zusammen. `words` sind die einzelnen Wörter
     * in Kleinschreibung für die LIKE-Vorauswahl. Groß-/Kleinschreibung und Akzente (ä = a) gleicht dort die
     * Kollation aus (utf8mb4_unicode_ci), ß = ss und Umschreibungen wie ae = ä aber nicht: LIKE vergleicht
     * zeichenweise. Dafür prüft die Vorauswahl je Wort zusätzlich die Varianten aus likeVariants() und der
     * Textabgleich die aus termVariants() (Audit 4.3.6 CORE-11), in beide Richtungen: „Mueller“ findet „Müller“ und
     * „Müller“ findet „Mueller“.
     *
     * `variants` nennt je Begriff weitere gefaltete Schreibweisen aus der Eingabe (Umlaut als ae/oe/ue: „müller“ → „mueller“).
     *
     * @return array{query:string, terms:list<string>, words:list<string>, variants:array<string, list<string>>}
     */
    public static function parseQuery(string $query): array
    {
        $query = trim((string) preg_replace('/\s+/u', ' ', \CMS\PlainText::stripTags($query)));
        $query = mb_substr($query, 0, self::MAX_QUERY_LENGTH);

        $chunks = [];
        $rest = (string) preg_replace_callback(
            '/["„“”]([^"„“”]+)["„“”]/u',
            static function (array $match) use (&$chunks): string {
                $chunks[] = $match[1];
                return ' ';
            },
            $query
        );
        foreach (preg_split('/\s+/u', $rest, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $chunks[] = $word;
        }

        $terms = [];
        $words = [];
        $variants = [];
        foreach ($chunks as $chunk) {
            $term = trim(self::fold($chunk), self::TRIM_CHARACTERS);
            if (mb_strlen($term) < 2 || isset($terms[$term])) {
                continue;
            }

            $terms[$term] = true;
            // „Müller“ findet auch „Mueller“: Umlaut als Umschreibung, gefaltet wie der Text (CORE-11).
            $lowerChunk = mb_strtolower($chunk, 'UTF-8');
            if (preg_match('/[äöü]/u', $lowerChunk) === 1) {
                $expanded = trim(self::fold(str_replace(['ä', 'ö', 'ü'], ['ae', 'oe', 'ue'], $lowerChunk)), self::TRIM_CHARACTERS);
                if ($expanded !== $term) {
                    $variants[$term] = [$expanded];
                }
            }
            foreach (preg_split('/[\s\p{Pd}_]+/u', mb_strtolower($chunk, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $word = trim($word, self::TRIM_CHARACTERS);
                if (mb_strlen($word) >= 2) {
                    $words[$word] = true;
                }
            }

            if (count($terms) >= self::MAX_TERMS) {
                break;
            }
        }

        // array_keys() liefert Zahlen wie „365“ als int – Begriffe bleiben Strings.
        return [
            'query' => $query,
            'terms' => array_map('strval', array_keys($terms)),
            'words' => array_map('strval', array_slice(array_keys($words), 0, self::MAX_TERMS * 2)),
            'variants' => $variants,
        ];
    }

    public static function normalizeSort(mixed $sort): string
    {
        $sort = is_string($sort) ? strtolower(trim($sort)) : '';

        return self::SORT_ALIASES[$sort] ?? self::SORT_RELEVANCE;
    }

    /** Kleinschreibung, Akzente entfernen, Bindestriche/Unterstriche als Worttrenner. */
    public static function fold(string $text): string
    {
        $text = strtr(mb_strtolower($text, 'UTF-8'), self::FOLD_MAP);
        $text = (string) preg_replace('/[\s\p{Z}\p{Pd}_]+/u', ' ', $text);

        return trim($text);
    }

    /**
     * Schreibweisen eines Worts für die LIKE-Vorauswahl (Audit 4.3.6 CORE-11): das Wort selbst, ß ↔ ss, die
     * Umschreibungen ae/oe/ue als Umlaut und Umlaute als ae/oe/ue. „Strasse“ findet so „Straße“, „STRASSE“ ebenso,
     * „Mueller“ findet „Müller“ und „Müller“ findet „Mueller“.
     *
     * @return list<string>
     */
    public static function likeVariants(string $word): array
    {
        $word = mb_strtolower($word, 'UTF-8');
        $variants = [$word, str_replace('ß', 'ss', $word), str_replace('ss', 'ß', $word)];
        if (preg_match('/[aou]e/u', $word) === 1) {
            $variants[] = str_replace(['ae', 'oe', 'ue'], ['ä', 'ö', 'ü'], $word);
        }
        if (preg_match('/[äöü]/u', $word) === 1) {
            foreach ($variants as $variant) {
                $variants[] = str_replace(['ä', 'ö', 'ü'], ['ae', 'oe', 'ue'], $variant);
            }
        }

        return array_values(array_unique($variants));
    }

    /**
     * Gefaltete Schreibweisen eines Suchbegriffs für den Textabgleich: der Begriff, falls er ae/oe/ue enthält dieselbe
     * Folge mit gefaltetem Umlaut („mueller“ → „muller“, wie „Müller“ gefaltet), dazu `$extra` aus parseQuery()['variants']
     * („müller“ → „mueller“). ß ist bereits als ss gefaltet.
     *
     * @param list<string> $extra
     * @return list<string>
     */
    public static function termVariants(string $term, array $extra = []): array
    {
        $variants = [$term];
        if (preg_match('/[aou]e/u', $term) === 1) {
            $variants[] = str_replace(['ae', 'oe', 'ue'], ['a', 'o', 'u'], $term);
        }
        foreach ($extra as $variant) {
            $variant = (string) $variant;
            if ($variant !== '') {
                $variants[] = $variant;
            }
        }

        return array_values(array_unique($variants));
    }

    // ──────────────────────────────────────────────────────────
    //  Text und Abgleich
    // ──────────────────────────────────────────────────────────

    /** @var array<string, \Closure(array<string, mixed>, string): string> Text verweisender Blöcke (z. B. „Vorlagen“) */
    private static array $blockTextResolvers = [];

    /**
     * Für Blöcke, die Inhalt nur per Verweis enthalten (z. B. `reusableBlock` → `{ "id": 12 }`): liefert den
     * sichtbaren Text des Ziels, damit Suchindex und Suche ihn mitfinden (seit 4.1.0).
     *
     * @param callable(array<string, mixed>, string): string $resolver Blockdaten, Sprache → Text oder Editor.js-JSON
     */
    public static function registerBlockTextResolver(string $blockType, callable $resolver): void
    {
        self::$blockTextResolvers[$blockType] = \Closure::fromCallable($resolver);
    }

    /**
     * Sichtbarer Text aus Editor.js-JSON oder HTML; `$locale` wählt bei verweisenden Blöcken die Sprache. Blöcke mit Zugriffsregel fehlen
     * immer (4.6.1), auch in wiederverwendbaren Blöcken: Suchindex und Trefferliste gelten für alle Personen.
     */
    public static function plainText(string $content, string $locale = 'de'): string
    {
        $content = trim(ContentAccess::withoutRuledBlocks($content));
        if ($content === '') {
            return '';
        }

        if ($content[0] === '{' || $content[0] === '[') {
            $decoded = json_decode($content, true, 512);
            if (is_array($decoded)) {
                $parts = [];
                $blocks = $decoded['blocks'] ?? null;
                if (is_array($blocks)) {
                    foreach ($blocks as $block) {
                        if (!is_array($block) || !isset($block['data'])) {
                            continue;
                        }
                        $resolver = self::$blockTextResolvers[EditorJsContentNormalizer::blockType($block)] ?? null;
                        if ($resolver !== null && is_array($block['data'])) {
                            try {
                                $resolved = self::plainText((string) $resolver($block['data'], $locale), $locale);
                            } catch (\Throwable) {
                                $resolved = '';
                            }
                            if ($resolved !== '') {
                                $parts[] = htmlspecialchars($resolved, ENT_NOQUOTES, 'UTF-8');
                            }
                            continue;
                        }
                        self::collectText($block['data'], $parts);
                    }
                } else {
                    self::collectText($decoded, $parts);
                }

                // Blöcke als eigene Absätze zusammenfügen, HTML aus Inline-Formatierungen einmal entfernen.
                return self::htmlToText(implode('</p>', $parts));
            }
        }

        return self::htmlToText($content);
    }

    /**
     * @param list<string> $terms gefaltete Begriffe aus parseQuery()
     */
    public static function matchesAll(string $foldedText, array $terms): bool
    {
        if ($terms === []) {
            return false;
        }

        foreach ($terms as $term) {
            if (!self::containsTerm($foldedText, $term)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Wie matchesAll(), lässt aber je Einzelwort auch die Grundform der Sprache zu (Stemmer des Suchindex).
     * Phrasen müssen exakt vorkommen.
     *
     * @param list<string> $terms gefaltete Begriffe aus parseQuery()
     * @return list<string>|null tatsächlich gefundene Begriffe bzw. Grundformen; null = kein Treffer
     */
    public static function matchingTerms(string $foldedText, array $terms, string $locale): ?array
    {
        if ($terms === []) {
            return null;
        }

        $stemmer = SearchService::stemmerForLocale($locale);
        $matched = [];
        foreach ($terms as $term) {
            if (self::containsTerm($foldedText, $term)) {
                $matched[] = $term;
                continue;
            }

            if (str_contains($term, ' ')) {
                return null;
            }

            try {
                $stem = self::fold((string) $stemmer::stem($term));
            } catch (\Throwable) {
                return null;
            }

            if ($stem === $term || mb_strlen($stem) < self::MIN_STEM_LENGTH || !self::containsTerm($foldedText, $stem)) {
                return null;
            }
            $matched[] = $stem;
        }

        return $matched;
    }

    /**
     * Relevanz aus Titel, Auszug und Inhalt (reiner Text).
     *
     * @param list<string> $terms
     */
    public static function score(string $title, string $excerpt, string $body, array $terms): float
    {
        return self::scoreFolded(self::fold($title), self::fold($excerpt), self::fold($body), $terms);
    }

    // ──────────────────────────────────────────────────────────
    //  Datenbank
    // ──────────────────────────────────────────────────────────

    /**
     * Durchsucht eine Inhaltstabelle und liefert nur Zeilen, deren reiner Text alle Begriffe enthält.
     *
     * `title`, `excerpt`, `content` und `date` sind Spaltennamen in Prioritätsreihenfolge – der erste
     * nicht leere Wert gilt (z. B. `['title_en', 'title']` für englische Inhalte mit deutschem Fallback).
     * `where` schränkt die Tabelle ein (Status, Sprache). Jede Zeile erhält `_search_score` und
     * `_search_date`. Optional `index` = `['type' => …, 'locale' => …]`: Treffer des Suchindex werden
     * zusätzlich geprüft; Treffer nur über die Grundform zählen halb. Optional `extra` (weitere Spalten für die LIKE-Vorauswahl)
     * mit `extra_text` (Spaltenwert → durchsuchbarer Text): Ein Treffer zählt nur, wenn der Text ihn enthält, nicht der Rohwert.
     * Optional `access` (4.6.1) = `post`, `page` oder Schlüssel eines Inhaltstyps: `content` und `extra` zählen nur, wo die Person den Text
     * ganz lesen darf, sonst bleiben Titel, Auszug und Felder mit „Im Teaser zeigen“. `where` dazu aus ContentAccess::listSql().
     *
     * @param array{query:string, terms:list<string>, words:list<string>, variants?:array<string, list<string>>} $parsed
     * @param array{table:string, alias:string, where:string, params?:list<mixed>, title:list<string>, excerpt:list<string>, content:list<string>, date:list<string>, extra?:list<string>, extra_text?:callable(string): string, index?:array{type:string, locale:string}, access?:string} $source
     * @return list<array<string, mixed>>
     */
    public function searchTable(array $parsed, array $source): array
    {
        if ($parsed['terms'] === [] || $parsed['words'] === []) {
            return [];
        }

        $alias = $source['alias'];
        $readable = isset($source['access']) ? ContentAccess::fullTextSql($alias, $source['access']) : '1 = 1';
        $guarded = $readable !== '1 = 1';
        $ifReadable = static fn (string $expression): string => $guarded && $expression !== '' ? "CASE WHEN {$readable} THEN {$expression} END" : $expression;
        $searchable = array_values(array_filter([
            self::columnExpression($alias, $source['title']),
            self::columnExpression($alias, $source['excerpt']),
            $ifReadable(self::columnExpression($alias, $source['content'])),
            self::columnExpression($alias, $source['extra'] ?? []),
        ], static fn(string $expression): bool => $expression !== ''));

        $conditions = [];
        $likeParams = [];
        foreach ($parsed['words'] as $word) {
            $alternatives = [];
            foreach (self::likeVariants($word) as $variant) {
                $like = '%' . self::escapeLike($variant) . '%';
                foreach ($searchable as $expression) {
                    $alternatives[] = "{$expression} LIKE ? ESCAPE '!'";
                    $likeParams[] = $like;
                }
            }
            $conditions[] = '(' . implode(' OR ', $alternatives) . ')';
        }
        $sourceParams = array_values($source['params'] ?? []);

        $dateExpression = $source['date'] !== []
            ? 'COALESCE(' . implode(', ', array_map(static fn(string $column): string => "{$alias}.{$column}", $source['date'])) . ')'
            : "{$alias}.id";
        // Projektion: Bei Quellen mit LONGTEXT-Inhalt nur ID und die Suchspalten laden (nicht z. B. die
        // jeweils andere Sprachfassung oder JSON-Metadaten aller 400 Kandidaten). Vollständige Zeilen
        // lädt hydrate() später nur für die nach rank() verbleibenden Treffer.
        $projected = $source['content'] !== [];
        if ($projected) {
            $columns = array_values(array_unique(array_merge(
                ['id'],
                $source['title'],
                $source['excerpt'],
                $source['content'],
                $source['extra'] ?? [],
                $source['date']
            )));
            $selectList = implode(', ', array_map(
                static fn(string $column): string => $guarded && in_array($column, $source['content'], true) ? $ifReadable("{$alias}.{$column}") . " AS {$column}" : "{$alias}.{$column}",
                $columns
            )) . ($guarded ? ", CASE WHEN {$readable} THEN 1 ELSE 0 END AS _search_readable" : '');
        } else {
            $selectList = "{$alias}.*";
        }

        $likeSql = implode(' AND ', $conditions);
        // Audit 4.3.6 (PERF-22): Mit Suchindex prüft LIKE nur die Kandidaten des Index (und die frischen Zeilen), sonst alle
        // Zeilen – dann mit Zeitlimit und begrenzter Gleichzeitigkeit (scanRows()).
        $candidateIds = $source['content'] !== [] ? $this->indexPreselection($parsed, $source) : null;
        if ($candidateIds !== null) {
            $rows = $this->preselectedRows($source, $selectList, $dateExpression, $likeSql, $sourceParams, $likeParams, $candidateIds);
        } else {
            $sql = "SELECT {$selectList} FROM " . ($source['from'] ?? $source['table']) . " {$alias}"
                . " WHERE ({$source['where']}) AND " . $likeSql
                . " ORDER BY {$dateExpression} DESC LIMIT " . self::CANDIDATE_LIMIT;
            $rows = $source['content'] !== []
                ? $this->scanRows($sql, array_merge($sourceParams, $likeParams), $source)
                : $this->fetchRows($sql, array_merge($sourceParams, $likeParams), $source);
        }
        if ($rows === null) {
            return [];
        }

        $indexLocale = (string) ($source['index']['locale'] ?? '');
        $indexIds = $this->indexCandidates($parsed, $source);
        if ($indexIds !== []) {
            $rows = array_merge($rows, $this->loadIndexCandidates($source, $selectList, $indexIds, $rows));
        }

        $hits = [];
        foreach ($rows as $row) {
            $title = self::fold(self::firstValue($row, $source['title']));
            $excerpt = self::fold(self::htmlToText(self::firstValue($row, $source['excerpt'])));
            $body = self::fold(self::plainText(self::firstValue($row, $source['content'])));
            foreach ($source['extra'] ?? [] as $column) {
                $value = $guarded && (int) ($row['_search_readable'] ?? 0) !== 1 ? ContentAccess::teaserFields($row[$column] ?? null) : ($row[$column] ?? null);
                $body .= ' ' . self::fold(($source['extra_text'])((string) $value));
            }
            unset($row['_search_readable']);
            $terms = $parsed['terms'];
            $weight = 1.0;
            $variantTerms = self::matchingVariants($title . ' ' . $excerpt . ' ' . $body, $terms, $parsed['variants'] ?? []);
            if ($variantTerms !== null) {
                $terms = $variantTerms;
            } else {
                $stemmed = isset($indexIds[(int) ($row['id'] ?? 0)])
                    ? self::matchingTerms($title . ' ' . $excerpt . ' ' . $body, $terms, $indexLocale)
                    : null;
                if ($stemmed === null) {
                    continue;
                }
                $terms = $stemmed;
                $weight = 0.5;
            }

            $score = self::scoreFolded($title, $excerpt, $body, $terms);
            // Treffer nur über die Grundform stehen hinter gleichwertigen exakten Treffern.
            $row['_search_score'] = $weight < 1.0 ? max(0.1, $score * $weight) : $score;
            $row['_search_date'] = self::firstValue($row, $source['date']);
            if ($projected) {
                // Inhalt wird nur zum Abgleich gebraucht; hydrate() lädt ihn für die Endtreffer neu.
                foreach (array_merge($source['content'], $source['extra'] ?? []) as $column) {
                    unset($row[$column]);
                }
                $row['_search_table'] = $source['table'];
            }
            $hits[] = $row;
        }

        return $hits;
    }

    /**
     * Wie matchesAll(), je Begriff aber auch mit den Schreibweisen aus termVariants().
     *
     * @param list<string> $terms
     * @param array<string, list<string>> $variants weitere Schreibweisen je Begriff (parseQuery()['variants'])
     * @return list<string>|null die gefundenen Schreibweisen; null = nicht alle Begriffe enthalten
     */
    private static function matchingVariants(string $foldedText, array $terms, array $variants = []): ?array
    {
        if ($terms === []) {
            return null;
        }

        $matched = [];
        foreach ($terms as $term) {
            $found = null;
            foreach (self::termVariants($term, $variants[$term] ?? []) as $variant) {
                if (self::containsTerm($foldedText, $variant)) {
                    $found = $variant;
                    break;
                }
            }
            if ($found === null) {
                return null;
            }
            $matched[] = $found;
        }

        return $matched;
    }

    /**
     * IDs, auf die der Suchindex die LIKE-Vorauswahl beschränkt (Audit 4.3.6 PERF-22), oder null für den LIKE-Rückfall
     * (keine Indexangabe, Index fehlt oder ist nicht lesbar, zu viele Kandidaten).
     *
     * @param array{query:string, terms:list<string>, words:list<string>, variants?:array<string, list<string>>} $parsed
     * @param array<string, mixed> $source
     * @return list<int>|null
     */
    private function indexPreselection(array $parsed, array $source): ?array
    {
        $index = $source['index'] ?? null;
        if (!is_array($index) || !SearchService::isValidDocumentIndexKey((string) ($index['type'] ?? ''), (string) ($index['locale'] ?? ''))) {
            return null;
        }

        try {
            $search = SearchService::getInstance();
            if (!$search->isAvailable() || !$search->hasDocumentIndex((string) $index['type'], (string) $index['locale'])) {
                return null;
            }

            $words = [];
            foreach ($parsed['words'] as $word) {
                // Für den Index zählt die gefaltete Schreibweise (ß → ss); likeVariants() deckt den Rest ab.
                $words[] = str_replace('ß', 'ss', $word);
            }

            return $search->documentCandidateIds((string) $index['type'], (string) $index['locale'], $words, self::INDEX_PRESELECT_LIMIT);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('search')->warning('Seitensuche: Suchindex für die Vorauswahl nicht nutzbar.', [
                'table' => $source['table'] ?? '',
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * LIKE nur auf die Index-Kandidaten und auf Zeilen der letzten FRESH_WINDOW_SECONDS (erste Datumsspalte der Quelle):
     * eine Anweisung (UNION ALL), jede Hälfte über ihren Index (Primärschlüssel bzw. Datumsspalte).
     *
     * @param array<string, mixed> $source
     * @param list<mixed> $sourceParams
     * @param list<string> $likeParams
     * @param list<int> $candidateIds
     * @return list<array<string, mixed>>|null
     */
    private function preselectedRows(array $source, string $selectList, string $dateExpression, string $likeSql, array $sourceParams, array $likeParams, array $candidateIds): ?array
    {
        $alias = $source['alias'];
        $from = "SELECT {$selectList}, {$dateExpression} AS _search_order FROM " . ($source['from'] ?? $source['table']) . " {$alias} WHERE ({$source['where']}) AND ";
        $parts = [];
        $params = [];
        if ($candidateIds !== []) {
            $parts[] = '(' . $from . "{$alias}.id IN (" . implode(', ', array_map('intval', $candidateIds)) . ") AND {$likeSql})";
            $params = array_merge($params, $sourceParams, $likeParams);
        }
        // Verborgene Inhalte stehen in keinem Index; Berechtigte finden sie über ihre Nummern (4.6.1).
        $hidden = isset($source['access']) ? ContentAccess::readableHidden((string) $source['access']) : [];
        if ($hidden !== []) {
            $parts[] = '(' . $from . "{$alias}.id IN (" . implode(', ', $hidden) . ") AND {$likeSql})";
            $params = array_merge($params, $sourceParams, $likeParams);
        }
        $freshColumn = (string) ($source['date'][0] ?? '');
        if ($freshColumn !== '' && preg_match('/^[A-Za-z0-9_]+$/', $freshColumn) === 1) {
            $parts[] = '(' . $from . "{$alias}.{$freshColumn} >= ? AND {$likeSql})";
            $params = array_merge($params, $sourceParams, [date('Y-m-d H:i:s', time() - self::FRESH_WINDOW_SECONDS)], $likeParams);
        }
        if ($parts === []) {
            return [];
        }

        $rows = $this->fetchRows(implode(' UNION ALL ', $parts) . ' ORDER BY _search_order DESC LIMIT ' . self::CANDIDATE_LIMIT, $params, $source);
        if ($rows === null) {
            return null;
        }

        $unique = [];
        foreach ($rows as $row) {
            unset($row['_search_order']);
            $unique[(int) ($row['id'] ?? 0)] ??= $row;
        }

        return array_values($unique);
    }

    /**
     * LIKE-Rückfall ohne Suchindex: liest alle Zeilen der Quelle. Höchstens SCAN_CONCURRENCY solcher Suchen gleichzeitig
     * (Sperrdateien unter cache/), jede mit Zeitlimit; ist kein Platz frei oder läuft das Limit ab, gibt es keine Treffer
     * dieses Typs und einen Hinweis im Protokoll (Abhilfe: Suchindex aufbauen, `search:reindex`).
     *
     * @param list<mixed> $params
     * @param array<string, mixed> $source
     * @return list<array<string, mixed>>|null
     */
    private function scanRows(string $sql, array $params, array $source): ?array
    {
        $slot = self::acquireScanSlot();
        if ($slot === false) {
            Logger::instance()->withChannel('search')->warning('Seitensuche: zu viele gleichzeitige Suchen ohne Suchindex, Anfrage ohne Treffer beantwortet. Suchindex aufbauen (search:reindex).', [
                'table' => $source['table'],
            ]);

            return null;
        }

        try {
            return $this->fetchRows($this->withTimeLimit($sql), $params, $source, true);
        } finally {
            if (is_resource($slot)) {
                flock($slot, LOCK_UN);
                fclose($slot);
            }
        }
    }

    /**
     * @param list<mixed> $params
     * @param array<string, mixed> $source
     * @return list<array<string, mixed>>|null null bei Fehler oder Zeitlimit
     */
    private function fetchRows(string $sql, array $params, array $source, bool $scan = false): ?array
    {
        try {
            $stmt = $this->db->prepare($sql);

            return $stmt !== false && $stmt->execute($params) ? ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []) : [];
        } catch (\Throwable $e) {
            $code = $e instanceof \PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
            // MySQL 3024 (MAX_EXECUTION_TIME), MariaDB 1969 (max_statement_time).
            $timeout = $scan && in_array($code, [3024, 1969], true);
            Logger::instance()->withChannel('search')->warning($timeout
                ? 'Seitensuche: Zeitlimit der Suche ohne Suchindex erreicht, Anfrage ohne Treffer beantwortet. Suchindex aufbauen (search:reindex).'
                : 'Seitensuche: Abfrage fehlgeschlagen.', [
                'table' => $source['table'],
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * Beliebige SELECT-Suche mit LIKE über Inhaltsspalten: gleiche Grenzen wie der Rückfall ohne Suchindex.
     *
     * @param list<mixed> $params
     * @return list<array<string, mixed>>|null null bei Fehler, Zeitlimit oder wenn kein Platz frei ist
     */
    public function limitedRows(string $sql, array $params, string $table): ?array
    {
        return $this->scanRows($sql, $params, ['table' => $table]);
    }

    /** Zählt eine Suche der anfragenden IP; false, wenn das Kontingent (alle Suchfelder der Website zusammen) ausgeschöpft ist. */
    public static function claimSearch(): bool
    {
        // „Als Benutzer ansehen“ (4.5.4): ein Admin, kein Kontingent nötig; gezählt wird nicht.
        if (\CMS\Http\ReadOnlyMode::active()) {
            return true;
        }
        $ip = \CMS\Security::getClientIp();
        if (!\CMS\Security::checkDbRateLimit($ip, 'site_search', self::RATE_LIMIT, self::RATE_WINDOW)) {
            return false;
        }
        \CMS\Security::recordDbRateLimitAttempt($ip, 'site_search');

        return true;
    }

    /**
     * Für Suchfelder außerhalb von `/search` (Archive, Wissensdatenbank, Downloads, Feeds): zählt die Suche und gibt bei
     * ausgeschöpftem Kontingent selbst die Hinweisseite aus (429). true = Antwort ist fertig.
     */
    public static function rejectThrottled(string $query): bool
    {
        if (trim($query) === '' || self::claimSearch()) {
            return false;
        }
        self::renderUnavailable($query, 429);

        return true;
    }

    /** Suchseite mit Hinweis statt Treffern (429 Kontingent, 503 Zeitlimit). */
    public static function renderUnavailable(string $query, int $status): void
    {
        http_response_code($status);
        header('Retry-After: ' . self::RATE_WINDOW);
        \CMS\ThemeManager::instance()->render('search', [
            'results' => [],
            'query' => $query,
            'type' => '',
            'sort' => self::normalizeSort(''),
            'total' => 0,
            'location' => '',
            'filter' => '',
            'search_notice' => $status === 429
                ? 'Zu viele Suchanfragen in kurzer Zeit. Bitte in einer Minute erneut versuchen.'
                : 'Die Suche dauert gerade zu lange. Bitte in einer Minute erneut versuchen oder den Suchbegriff eingrenzen.',
        ]);
    }

    /** Zeitlimit je Anweisung: MySQL per Optimizer-Hinweis, MariaDB per SET STATEMENT (andere Treiber unverändert). */
    private function withTimeLimit(string $sql): string
    {
        $limit = (int) \CMS\Hooks::applyFilters('cms_search_scan_time_limit_ms', self::SCAN_TIME_LIMIT_MS);
        if ($limit <= 0 || !str_starts_with($sql, 'SELECT ')) {
            return $sql;
        }

        try {
            $pdo = $this->db->getPdo();
            if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return $sql;
            }
            $version = (string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable) {
            return $sql;
        }

        if (stripos($version, 'mariadb') !== false) {
            return 'SET STATEMENT max_statement_time=' . sprintf('%.3F', $limit / 1000) . ' FOR ' . $sql;
        }

        return 'SELECT /*+ MAX_EXECUTION_TIME(' . $limit . ') */ ' . substr($sql, 7);
    }

    /**
     * Freier Platz für eine Suche ohne Index (flock auf `cache/search-scan-<n>.lock`), wartet bis SCAN_SLOT_WAIT_US.
     *
     * @return resource|true|false true = keine Begrenzung möglich (kein Cache-Verzeichnis), false = kein Platz frei
     */
    private static function acquireScanSlot(): mixed
    {
        if (\CMS\Http\ReadOnlyMode::active()) {
            return true;
        }
        $slots = (int) \CMS\Hooks::applyFilters('cms_search_scan_concurrency', self::SCAN_CONCURRENCY);
        $dir = defined('ABSPATH') ? rtrim((string) ABSPATH, '/\\') . '/cache' : '';
        if ($slots <= 0 || $dir === '' || !is_dir($dir) || !is_writable($dir)) {
            return true;
        }

        $deadline = microtime(true) + self::SCAN_SLOT_WAIT_US / 1_000_000;
        do {
            for ($i = 0; $i < $slots; $i++) {
                $handle = @fopen($dir . '/search-scan-' . $i . '.lock', 'c');
                if ($handle === false) {
                    return true;
                }
                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    return $handle;
                }
                fclose($handle);
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    /**
     * IDs aus dem Suchindex der Quelle (leer ohne `index` oder ohne aktiven Index).
     *
     * @param array{query:string, terms:list<string>, words:list<string>, variants?:array<string, list<string>>} $parsed
     * @param array<string, mixed> $source
     * @return array<int, true>
     */
    private function indexCandidates(array $parsed, array $source): array
    {
        $index = $source['index'] ?? null;
        if (!is_array($index) || !SearchService::isValidDocumentIndexKey((string) ($index['type'] ?? ''), (string) ($index['locale'] ?? ''))) {
            return [];
        }

        try {
            $search = SearchService::getInstance();
            if (!$search->hasDocumentIndex((string) $index['type'], (string) $index['locale'])) {
                return [];
            }
            $scores = $search->searchDocumentIndex((string) $index['type'], (string) $index['locale'], $parsed['words'], self::INDEX_CANDIDATE_LIMIT, isset($source['access']) ? static fn (array $ids): array => ContentAccess::readableIds($ids, (string) $source['access']) : null);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('search')->warning('Seitensuche: Suchindex nicht abfragbar.', [
                'table' => $source['table'] ?? '',
                'exception' => $e,
            ]);
            return [];
        }

        return array_fill_keys(array_map('intval', array_keys($scores)), true);
    }

    /**
     * Zeilen zu Index-Treffern, die die LIKE-Vorauswahl nicht enthält – mit denselben Bedingungen der Quelle.
     *
     * @param array<string, mixed> $source
     * @param array<int, true> $indexIds
     * @param list<array<string, mixed>> $rows bereits geladene Zeilen
     * @return list<array<string, mixed>>
     */
    private function loadIndexCandidates(array $source, string $selectList, array $indexIds, array $rows): array
    {
        foreach ($rows as $row) {
            unset($indexIds[(int) ($row['id'] ?? 0)]);
        }
        if ($indexIds === []) {
            return [];
        }

        $ids = array_keys($indexIds);
        $alias = $source['alias'];
        $sql = "SELECT {$selectList} FROM " . ($source['from'] ?? $source['table']) . " {$alias}"
            . " WHERE ({$source['where']}) AND {$alias}.id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')';

        try {
            $stmt = $this->db->prepare($sql);
            $params = array_merge(array_values($source['params'] ?? []), $ids);

            return $stmt !== false && $stmt->execute($params) ? ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []) : [];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('search')->warning('Seitensuche: Index-Treffer konnten nicht geladen werden.', [
                'table' => $source['table'],
                'exception' => $e,
            ]);
            return [];
        }
    }

    /**
     * Lädt für projizierte Treffer aus searchTable() (Marker `_search_table`) die vollständigen Zeilen –
     * nach rank(), also nur für die tatsächlich angezeigten Treffer. Felder des Treffers (z. B. `_type`,
     * `_search_score`) bleiben erhalten; inzwischen gelöschte Zeilen entfallen.
     *
     * @param list<array<string, mixed>> $results
     * @return list<array<string, mixed>>
     */
    public function hydrate(array $results): array
    {
        $idsByTable = [];
        foreach ($results as $result) {
            $table = (string) ($result['_search_table'] ?? '');
            $id = (int) ($result['id'] ?? 0);
            if ($table !== '' && $id > 0 && preg_match('/^[A-Za-z0-9_]+$/', $table) === 1) {
                $idsByTable[$table][$id] = $id;
            }
        }

        if ($idsByTable === []) {
            return $results;
        }

        $rowsByTable = [];
        foreach ($idsByTable as $table => $ids) {
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            try {
                $stmt = $this->db->prepare("SELECT * FROM {$table} WHERE id IN ({$placeholders})");
                $rows = $stmt !== false && $stmt->execute(array_values($ids)) ? ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []) : [];
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('search')->warning('Seitensuche: Treffer konnten nicht geladen werden.', [
                    'table' => $table,
                    'exception' => $e,
                ]);
                $rows = [];
            }

            foreach ($rows as $row) {
                $rowsByTable[$table][(int) ($row['id'] ?? 0)] = $row;
            }
        }

        $hydrated = [];
        foreach ($results as $result) {
            $table = (string) ($result['_search_table'] ?? '');
            if ($table === '') {
                $hydrated[] = $result;
                continue;
            }

            $full = $rowsByTable[$table][(int) ($result['id'] ?? 0)] ?? null;
            if ($full === null) {
                continue;
            }

            unset($result['_search_table']);
            $hydrated[] = array_replace($full, $result);
        }

        return $hydrated;
    }

    // ──────────────────────────────────────────────────────────
    //  Sortierung
    // ──────────────────────────────────────────────────────────

    /**
     * Sortiert Treffer nach Relevanz (Standard) oder Datum (neueste zuerst) und begrenzt je Typ.
     *
     * Treffer ohne `_search_score` (z. B. von Plugins) werden über Titel und Auszug bewertet;
     * Treffer ohne `_search_date` stehen bei der Datumssortierung hinter datierten Treffern.
     *
     * @param list<array<string, mixed>> $results
     * @param list<string> $terms
     * @return list<array<string, mixed>>
     */
    public function rank(array $results, array $terms, string $sort): array
    {
        $sort = self::normalizeSort($sort);
        $entries = [];
        foreach (array_values($results) as $position => $result) {
            if (!isset($result['_search_score'])) {
                $result['_search_score'] = self::score(
                    (string) ($result['title'] ?? $result['name'] ?? ''),
                    self::htmlToText((string) ($result['excerpt'] ?? $result['meta_description'] ?? '')),
                    '',
                    $terms
                );
            }
            $date = trim((string) ($result['_search_date'] ?? ''));
            $timestamp = $date !== '' ? strtotime($date) : false;
            $entries[] = [
                'result' => $result,
                'score' => (float) $result['_search_score'],
                'time' => $timestamp !== false ? $timestamp : null,
                'position' => $position,
            ];
        }

        usort($entries, static function (array $a, array $b) use ($sort): int {
            if ($sort === self::SORT_DATE && $a['time'] !== $b['time']) {
                if ($a['time'] === null) {
                    return 1;
                }
                if ($b['time'] === null) {
                    return -1;
                }

                return $b['time'] <=> $a['time'];
            }

            return [$b['score'], $b['time'] ?? 0, $a['position']] <=> [$a['score'], $a['time'] ?? 0, $b['position']];
        });

        $counts = [];
        $ranked = [];
        foreach ($entries as $entry) {
            $type = (string) ($entry['result']['_type'] ?? '');
            $limit = self::RESULT_LIMITS[$type] ?? null;
            $counts[$type] = ($counts[$type] ?? 0) + 1;
            if ($limit !== null && $counts[$type] > $limit) {
                continue;
            }
            $ranked[] = $entry['result'];
        }

        return $ranked;
    }

    // ──────────────────────────────────────────────────────────
    //  Hilfen
    // ──────────────────────────────────────────────────────────

    /**
     * @param list<string> $terms
     */
    private static function scoreFolded(string $title, string $excerpt, string $body, array $terms): float
    {
        if ($terms === []) {
            return 0.0;
        }

        $phrase = implode(' ', $terms);
        $score = 0.0;

        if ($title === $phrase) {
            $score += 100;
        } elseif (str_starts_with($title, $phrase)) {
            $score += 60;
        } elseif (count($terms) > 1 && str_contains($title, $phrase)) {
            $score += 40;
        }

        $allInTitle = true;
        foreach ($terms as $term) {
            if (self::containsTerm($title, $term)) {
                $score += 20;
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '(?![\p{L}\p{N}])/u', $title) === 1) {
                    $score += 10;
                }
            } else {
                $allInTitle = false;
            }

            if ($excerpt !== '' && self::containsTerm($excerpt, $term)) {
                $score += 6;
            }

            if ($body !== '') {
                $score += min(substr_count($body, $term), 10);
            }
        }

        if ($allInTitle) {
            $score += 25;
        }

        return $score;
    }

    private static function containsTerm(string $foldedText, string $term): bool
    {
        if (mb_strlen($term) <= self::WORD_START_MAX_LENGTH && preg_match('/\p{L}/u', $term) === 1) {
            return preg_match('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '/u', $foldedText) === 1;
        }

        return str_contains($foldedText, $term);
    }

    /**
     * SQL-Ausdruck für Spalten in Prioritätsreihenfolge (erste nicht leere gewinnt).
     *
     * @param list<string> $columns
     */
    private static function columnExpression(string $alias, array $columns): string
    {
        if ($columns === []) {
            return '';
        }

        $last = array_pop($columns);
        $parts = array_map(static fn(string $column): string => "NULLIF({$alias}.{$column}, '')", $columns);
        $parts[] = "{$alias}.{$last}";

        return count($parts) === 1 ? $parts[0] : 'COALESCE(' . implode(', ', $parts) . ')';
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $columns
     */
    private static function firstValue(array $row, array $columns): string
    {
        foreach ($columns as $column) {
            $value = (string) ($row[$column] ?? '');
            if (trim($value) !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param array<int|string, mixed> $parts
     */
    private static function collectText(mixed $value, array &$parts, string $key = ''): void
    {
        if ($key !== '' && in_array(strtolower($key), self::NON_TEXT_KEYS, true)) {
            return;
        }

        if (is_array($value)) {
            foreach ($value as $childKey => $child) {
                self::collectText($child, $parts, is_string($childKey) ? $childKey : '');
            }
            return;
        }

        if (!is_string($value)) {
            return;
        }

        $value = trim($value);
        if ($value !== '' && preg_match('#^(?:https?:|mailto:|tel:|data:|//|www\.)#i', $value) !== 1) {
            $parts[] = $value;
        }
    }

    private static function htmlToText(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $html = (string) preg_replace('#<(script|style|template|noscript)\b[^>]*>.*?</\1>#is', ' ', $html);
        // Block-Elemente trennen Wörter, Inline-Elemente (<b>, <a>) nicht.
        $html = (string) preg_replace('#<(?:br|hr)\b[^>]*>|</(?:p|div|li|h[1-6]|td|th|tr|blockquote|pre|ul|ol|table|section|article|figcaption|dd|dt)\s*>#i', ' ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $text));
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
