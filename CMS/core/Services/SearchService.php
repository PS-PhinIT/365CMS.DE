<?php
/**
 * Search Service – Volltextsuche via TNTSearch
 *
 * Nutzt die TNTSearch-Bibliothek (SQLite-Engine, GermanStemmer) für
 * performante Volltextsuche über Pages, Posts und Plugin-Inhalte.
 *
 * Zusätzlich verwaltet der Service Dokumentindizes je Inhaltstyp und Sprache
 * (`cache/search/doc-<typ>-<sprache>.index`), die die Suchindex-Verwaltung
 * (`SearchIndexService`) aus den Such-Providern der Inhaltstyp-Registry befüllt.
 * Ein Neuaufbau schreibt in `….building.index` und ersetzt den aktiven Index erst
 * am Ende per `rename()`; Titel, URL und Auszug liegen in der Zusatztabelle
 * `cms_documents` derselben SQLite-Datei.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Translation\EnglishTextReader;
use CMS\Services\ContentTypes\SearchDocument;
use TeamTNT\TNTSearch\TNTSearch;
use TeamTNT\TNTSearch\Stemmer\GermanStemmer;
use TeamTNT\TNTSearch\Stemmer\NoStemmer;
use TeamTNT\TNTSearch\Support\Highlighter;

if (!defined('ABSPATH')) {
    exit;
}

final class SearchService
{
    /** Dateinamen der Dokumentindizes: `doc-<typ>-<sprache>.index` bzw. `….building.index`. */
    private const DOCUMENT_INDEX_PATTERN = '/^doc-([a-z][a-z0-9_]{0,39})-([a-z]{2}(?:-[a-z]{2})?)(\.building)?\.index$/';
    private const DOCUMENT_BUSY_TIMEOUT = 5;
    private const DOCUMENT_TERM_LIMIT = 500;

    /**
     * Aufbau der Dokumentindizes (Info `cms_format`). 2 = seit 4.3.6: Auszug ungekürzt im Index (Audit 4.3.6 PERF-22). 3 = seit 4.6.1:
     * zwei Felder je Dokument. Titel, Auszug und freie Felder stehen unter der Nummer, der Text unter der negativen Nummer. So zählt ein
     * Wort aus gesperrtem Text nur für Berechtigte, und eine geänderte Regel braucht keinen neuen Index. Format 2 bleibt benutzbar.
     * Die Vorauswahl der Seitensuche nutzt nur Indizes dieses Stands; ältere zeigt die Verwaltung als „Neuaufbau nötig“.
     */
    public const DOCUMENT_INDEX_FORMAT = 3;
    private const FORMAT_FULL_EXCERPT = 2;
    private const FORMAT_TWO_FIELDS = 3;

    /** Stemmer je Sprachcode (erste zwei Buchstaben); unbekannte Sprachen ohne Stemming. */
    private const LOCALE_STEMMERS = [
        'de' => 'German',
        'en' => 'Porter',
        'fr' => 'French',
        'it' => 'Italian',
        'pt' => 'Portuguese',
        'ru' => 'Russian',
        'pl' => 'Polish',
        'hr' => 'Croatian',
        'lv' => 'Latvian',
        'uk' => 'Ukrainian',
        'ar' => 'Arabic',
    ];

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly string $prefix;
    private readonly string $storagePath;
    private Logger $logger;
    private ?TNTSearch $tnt = null;
    private bool $available = false;
    private string $unavailableReason = '';

    /**
     * Konfiguration der Suchindizes.
     * Key = Index-Name, Value = SQL-Query + Felder.
     */
    private array $indexDefinitions = [];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db     = Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->logger = Logger::instance()->withChannel('search');

        // Storage-Pfad für SQLite-Indizes
        $this->storagePath = ABSPATH . '/cache/search/';

        if (!is_dir($this->storagePath) && !$this->ensureDirectoryExists($this->storagePath)) {
            $this->unavailableReason = 'Verzeichnis cache/search/ konnte nicht erstellt werden.';
        }

        $this->initTNTSearch();
        $this->registerDefaultIndices();
        $this->initHooks();
    }

    /**
     * TNTSearch-Instanz initialisieren.
     */
    private function initTNTSearch(): void
    {
        // SQLite-Extension prüfen (TNTSearch speichert Indizes als SQLite-DBs)
        if (!extension_loaded('pdo_sqlite')) {
            $this->unavailableReason = 'PHP-Extension pdo_sqlite ist nicht geladen. Bitte in der php.ini aktivieren.';
            $this->logger->warning('Search service is unavailable because pdo_sqlite is missing.', [
                'reason' => $this->unavailableReason,
            ]);
            return;
        }

        if (!class_exists(TNTSearch::class)) {
            $this->unavailableReason = 'TNTSearch-Klasse nicht verfügbar. CMS/assets/autoload.php prüfen.';
            $this->logger->warning('Search service is unavailable because TNTSearch is missing.', [
                'reason' => $this->unavailableReason,
            ]);
            return;
        }

        // Storage-Verzeichnis beschreibbar?
        if (!is_dir($this->storagePath) || !is_writable($this->storagePath)) {
            $this->unavailableReason = 'Verzeichnis cache/search/ existiert nicht oder ist nicht beschreibbar.';
            $this->logger->warning('Search service is unavailable because the storage path is not writable.', [
                'reason' => $this->unavailableReason,
                'storage_path' => $this->storagePath,
            ]);
            return;
        }

        try {
            $this->tnt = new TNTSearch();

            $this->tnt->loadConfig([
                'driver'  => 'mysql',
                'host'    => DB_HOST,
                'database' => DB_NAME,
                'username' => DB_USER,
                'password' => DB_PASS,
                'storage' => $this->storagePath,
                'stemmer' => GermanStemmer::class,
                'wal'     => true,
            ]);

            // MySQL-PDO aus CMS-Database nutzen (Connection-Reuse)
            $this->tnt->setDatabaseHandle($this->db->getPdo());

            $this->available = true;
        } catch (\Throwable $e) {
            // Ausnahmetexte können Verbindungsdetails enthalten – Details nur im Protokoll.
            $this->unavailableReason = 'TNTSearch konnte nicht initialisiert werden. Details stehen im Systemprotokoll (Kanal „search“).';
            $this->logger->error('TNTSearch could not be initialized.', [
                'storage_path' => $this->storagePath,
                'exception' => $e,
            ]);
            $this->available = false;
        }
    }

    private function ensureDirectoryExists(string $directory): bool
    {
        if (is_dir($directory)) {
            return is_writable($directory);
        }
        if (\CMS\Http\ReadOnlyMode::active()) {
            return false;
        }

        $parentDir = dirname(rtrim($directory, '/\\'));
        if ($parentDir === '' || $parentDir === $directory) {
            $this->logger->warning('Search-Storage-Verzeichnis hat keinen gültigen Elternpfad.', [
                'operation' => 'mkdir_preflight',
                'path' => $directory,
            ]);

            return false;
        }

        if (!is_dir($parentDir) && !$this->ensureDirectoryExists($parentDir)) {
            return false;
        }

        if (!is_writable($parentDir)) {
            $this->logger->warning('Search-Storage-Elternpfad ist nicht beschreibbar.', [
                'operation' => 'mkdir_preflight',
                'path' => $directory,
                'parent' => $parentDir,
            ]);

            return false;
        }

        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });

        try {
            $created = mkdir($directory, 0755);
        } finally {
            restore_error_handler();
        }

        if ($created || is_dir($directory)) {
            return true;
        }

        $context = [
            'operation' => 'mkdir',
            'path' => $directory,
        ];

        if ($warning !== null) {
            $context['warning'] = $warning;
        }

        $this->logger->warning('Search-Storage-Verzeichnis konnte nicht erstellt werden.', $context);

        return false;
    }

    /**
     * Standard-Indizes registrieren (Pages + Posts).
     */
    private function registerDefaultIndices(): void
    {
        // Pages-Index
        $this->indexDefinitions['pages'] = [
            'query'      => "SELECT id, title, title_en, content, content_en, excerpt, slug, slug_en FROM {$this->prefix}pages WHERE " . \cms_post_publication_where(),
            'primaryKey' => 'id',
        ];

        // Posts-Index (Blog)
        $this->indexDefinitions['posts'] = [
            'query'      => "SELECT id, title, title_en, content, content_en, excerpt, excerpt_en, slug, slug_en FROM {$this->prefix}posts WHERE " . \cms_post_publication_where(),
            'primaryKey' => 'id',
        ];
    }

    /**
     * Hooks für automatisches Index-Update registrieren.
     */
    private function initHooks(): void
    {
        // Index-Rebuild bei Page/Post-Speichern
        Hooks::addAction('cms_after_page_save', [$this, 'onPageSaved'], 50);
        Hooks::addAction('page_deleted', [$this, 'onPageDeleted'], 50);
        Hooks::addAction('cms_after_post_save', [$this, 'onPostSaved'], 50);
        Hooks::addAction('post_deleted', [$this, 'onPostDeleted'], 50);

        // Ermögliche Plugins, eigene Indizes zu registrieren
        Hooks::addAction('cms_init', function () {
            Hooks::doAction('search_register_indices', $this);
        }, 99);
    }

    // ──────────────────────────────────────────────────────────
    //  Öffentliche API
    // ──────────────────────────────────────────────────────────
    /**
     * Prüft, ob die Volltextsuche verfügbar ist.
     */
    public function isAvailable(): bool
    {
        return $this->available;
    }

    /**
     * Gibt den Grund zurück, warum die Suche nicht verfügbar ist.
     */
    public function getUnavailableReason(): string
    {
        return $this->unavailableReason;
    }

    /**
     * Einen zusätzlichen Suchindex registrieren (für Plugins).
     *
     * @param string $name     Index-Name (z. B. 'experts', 'events')
     * @param string $query    SQL-Query zum Indexieren (muss id + Text-Felder liefern)
     * @param string $primaryKey  Primärschlüssel-Feld (Standard: 'id')
     */
    public function registerIndex(string $name, string $query, string $primaryKey = 'id'): void
    {
        $this->indexDefinitions[$name] = [
            'query'      => $query,
            'primaryKey' => $primaryKey,
        ];
    }

    /**
     * Einen einzelnen Index komplett neu erstellen.
     */
    public function buildIndex(string $name): bool
    {
        if (!$this->available || !isset($this->indexDefinitions[$name])) {
            return false;
        }

        $def = $this->indexDefinitions[$name];

        try {
            $indexer = $this->tnt->createIndex("{$name}.index", true);
            $indexer->setLanguage('german');
            $indexer->setPrimaryKey($def['primaryKey']);
            $indexer->query($def['query']);
            $indexer->run();

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Search index build failed.', [
                'index' => $name,
                'exception' => $e,
            ]);
            return false;
        } finally {
            $this->restoreBufferedQueries();
        }
    }

    /**
     * Der TNTSearch-Indexer schaltet die gemeinsam genutzte MySQL-Verbindung auf ungepufferte
     * Abfragen um. Danach scheitern weitere CMS-Abfragen im selben Request („Cannot execute queries
     * while other unbuffered queries are active“) – daher nach jeder Indexoperation zurückstellen.
     */
    private function restoreBufferedQueries(): void
    {
        try {
            $pdo = $this->db->getPdo();
            if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $pdo->setAttribute(\CMS\Database::mysqlAttribute('ATTR_USE_BUFFERED_QUERY'), true);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Search could not restore buffered MySQL queries.', [
                'exception' => $e,
            ]);
        }
    }

    /**
     * Alle registrierten Indizes neu erstellen.
     */
    public function rebuildAllIndices(): array
    {
        $results = [];
        foreach (array_keys($this->indexDefinitions) as $name) {
            $results[$name] = $this->buildIndex($name);
        }
        return $results;
    }

    /**
     * Volltextsuche über einen bestimmten Index.
     *
     * @param string $query     Suchbegriff
     * @param string $indexName Index-Name (z. B. 'pages', 'posts')
     * @param int    $limit     Max. Ergebnisse
     * @param bool   $fuzzy     Fuzzy-Suche aktivieren
     *
     * @return array{ids: int[], hits: int, execution_time: string}
     */
    public function search(string $query, string $indexName = 'pages', int $limit = 50, bool $fuzzy = false): array
    {
        if (!$this->available) {
            return ['ids' => [], 'hits' => 0, 'execution_time' => '0 ms'];
        }

        $indexFile = "{$indexName}.index";
        $indexPath = $this->storagePath . $indexFile;

        // Falls Index nicht existiert → automatisch erstellen
        if (!file_exists($indexPath)) {
            $built = $this->buildIndex($indexName);
            if (!$built) {
                return ['ids' => [], 'hits' => 0, 'execution_time' => '0 ms'];
            }
        }

        try {
            $this->tnt->selectIndex($indexFile);
            $this->tnt->setFuzziness($fuzzy);

            $result = $this->tnt->search($query, $limit);
            $ids = $result['ids'] ?? [];
            $type = ['pages' => 'page', 'posts' => 'post'][$indexName] ?? '';
            if ($type !== '' && $ids !== [] && ContentAccess::fullTextSql('', $type) !== '1 = 1') {
                // 4.6.1: Dieser Index kennt nur ein Feld. Treffer, die allein der gesperrte Text liefert, entfallen samt ihrer Zahl.
                $ids = $this->withoutLockedMatches(array_map(intval(...), $ids), $type, $query);
                $result['hits'] = count($ids);
            }

            return [
                'ids'            => $ids,
                'hits'           => $result['hits'] ?? 0,
                'execution_time' => $result['execution_time'] ?? '0 ms',
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('Search query failed.', [
                'index' => $indexName,
                'query' => mb_substr($query, 0, 120),
                'limit' => $limit,
                'fuzzy' => $fuzzy,
                'exception' => $e,
            ]);
            return ['ids' => [], 'hits' => 0, 'execution_time' => '0 ms'];
        }
    }

    /**
     * Treffer der Indizes `pages` und `posts` ohne die, deren Suchwort nur in Text steht, den die Person nicht lesen darf.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function withoutLockedMatches(array $ids, string $type, string $query): array
    {
        $table = $this->prefix . ($type === 'page' ? 'pages' : 'posts');
        $ruled = implode(' OR ', array_map(static fn (string $column): string => "{$column} LIKE '%cmsAccess%'", explode(', ', EnglishTextReader::columns($type, '', ['content']))));
        $rows = $this->db->get_results(
            'SELECT id, ' . EnglishTextReader::columns($type, '', ['title', 'excerpt', 'slug', 'content']) . ContentAccess::columnsSql('', $type)
            . " FROM {$table} WHERE id IN (" . implode(', ', $ids) . ') AND (NOT COALESCE((' . ContentAccess::fullTextSql('', $type) . "), 0) OR {$ruled})"
        ) ?: [];
        $other = array_flip(['id', 'access_rule_id', 'category_id', 'author_id', 'status', ContentAccess::KEY_STATE, ContentAccess::KEY_RULE]);
        $words = SiteSearchService::parseQuery($query)['words'];
        $remove = array_fill_keys(array_map(static fn (object $row): int => (int) $row->id, $rows), true);
        foreach (ContentAccess::redactRows($rows, $type) as $row) {
            $text = '';
            foreach (array_diff_key((array) $row, $other) as $value) {
                $text .= ' ' . SiteSearchService::plainText((string) $value);
            }
            $text = SiteSearchService::fold($text);
            if (array_any($words, static fn (string $word): bool => SiteSearchService::matchingTerms($text, [SiteSearchService::fold($word)], 'de') !== null)) {
                unset($remove[(int) $row->id]);
            }
        }

        return array_values(array_filter($ids, static fn (int $id): bool => !isset($remove[$id])));
    }

    /**
     * Übergreifende Suche über Pages + Posts (+ registrierte Plugin-Indizes).
     *
     * Seit 4.6.1 gehen die Zeilen durch ContentAccess::redactRows(): Gesperrter Text ist leer.
     *
     * @return array Array mit Ergebnis-Datensätzen (angereichert mit _type, _type_label, slug, title, meta_description)
     */
    public function searchAll(string $query, int $limit = 50, bool $fuzzy = false): array
    {
        $allResults = [];

        // Pages
        $pageResult = $this->search($query, 'pages', $limit, $fuzzy);
        if (!empty($pageResult['ids'])) {
            $rows = ContentAccess::redactRows($this->fetchRowsByIds("{$this->prefix}pages", $pageResult['ids']), 'page');
            foreach ($rows as $row) {
                $row['_type']       = 'page';
                $row['_type_label'] = 'Seite';
                $allResults[] = $row;
            }
        }

        // Posts
        $postResult = $this->search($query, 'posts', $limit, $fuzzy);
        if (!empty($postResult['ids'])) {
            $rows = ContentAccess::redactRows($this->fetchRowsByIds("{$this->prefix}posts", $postResult['ids']), 'post');
            foreach ($rows as $row) {
                $row['_type']       = 'post';
                $row['_type_label'] = 'Beitrag';
                $allResults[] = $row;
            }
        }

        // Plugins können eigene Ergebnisse hinzufügen
        $allResults = Hooks::applyFilters('search_results', $allResults, $query, $limit);

        return $allResults;
    }

    /**
     * Text-Highlighting für Suchergebnisse.
     */
    public function highlight(string $text, string $query, string $tag = 'mark'): string
    {
        if (!$this->available || empty($query)) {
            return $text;
        }

        try {
            $highlighter = new Highlighter();
            return $highlighter->highlight($text, $query, $tag);
        } catch (\Throwable $e) {
            return $text;
        }
    }

    /**
     * Snippet (Textauszug) erstellen, der den Suchbegriff enthält.
     */
    public function snippet(string $text, string $query, int $length = 200): string
    {
        // HTML entfernen
        $plain = strip_tags($text);

        if (empty($query)) {
            return mb_substr($plain, 0, $length) . (mb_strlen($plain) > $length ? '…' : '');
        }

        // Position des ersten Treffers finden
        $pos = mb_stripos($plain, $query);

        if ($pos === false) {
            // Kein Treffer → Anfang zurückgeben
            return mb_substr($plain, 0, $length) . (mb_strlen($plain) > $length ? '…' : '');
        }

        // Kontext um den Treffer herum
        $start = max(0, $pos - (int)($length / 3));
        $snippet = mb_substr($plain, $start, $length);

        // Am Wortanfang beginnen
        if ($start > 0) {
            $firstSpace = mb_strpos($snippet, ' ');
            if ($firstSpace !== false && $firstSpace < 30) {
                $snippet = mb_substr($snippet, $firstSpace + 1);
            }
            $snippet = '…' . $snippet;
        }

        if ($start + $length < mb_strlen($plain)) {
            $snippet .= '…';
        }

        return $snippet;
    }

    // ──────────────────────────────────────────────────────────
    //  Inkrementelle Index-Updates (Hook-Handler)
    // ──────────────────────────────────────────────────────────

    /**
     * Page gespeichert → Index aktualisieren.
     */
    public function onPageSaved(int $pageId, array $savePayload = [], array $originalPayload = []): void
    {
        $this->updateDocument('pages', $pageId, "{$this->prefix}pages", [
            'title', 'title_en', 'content', 'content_en', 'meta_description', 'slug', 'slug_en',
        ]);
    }

    /**
     * Page gelöscht → aus Index entfernen.
     */
    public function onPageDeleted(int $pageId): void
    {
        $this->removeDocument('pages', $pageId);
    }

    /**
     * Post gespeichert → Index aktualisieren.
     */
    public function onPostSaved(int $postId, array $savePayload = [], array $originalPayload = []): void
    {
        $this->updateDocument('posts', $postId, "{$this->prefix}posts", [
            'title', 'title_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'slug', 'slug_en',
        ]);
    }

    /**
     * Post gelöscht → aus Index entfernen.
     */
    public function onPostDeleted(int $postId): void
    {
        $this->removeDocument('posts', $postId);
    }

    // ──────────────────────────────────────────────────────────
    //  Interne Helfer
    // ──────────────────────────────────────────────────────────

    /**
     * Einzelnes Dokument im Index aktualisieren (Insert oder Update).
     */
    private function updateDocument(string $indexName, int $docId, string $table, array $fields): void
    {
        if (!$this->available) {
            return;
        }

        $indexFile = "{$indexName}.index";
        $indexPath = $this->storagePath . $indexFile;

        if (!file_exists($indexPath)) {
            // Noch kein Index: search() baut ihn beim ersten Aufruf vollständig auf. Ein Neuaufbau
            // mitten in einem Speichervorgang (oder Import-Stapel) würde den Request blockieren.
            return;
        }

        try {
            $this->tnt->selectIndex($indexFile);
            // Stemmer/Tokenizer des gewählten Index für das Schreiben übernehmen. createIndex() darf hier
            // nicht verwendet werden: Es löscht die vorhandene Indexdatei (danach enthielte sie nur noch
            // dieses eine Dokument).
            $this->prepareEngineForWrites($this->tnt);

            // Dokument aus DB holen
            $cols = implode(', ', array_merge(['id'], $fields));
            $where = \cms_post_publication_where();
            $stmt = $this->db->prepare("SELECT {$cols} FROM {$table} WHERE id = ? AND {$where}");
            $stmt->execute([$docId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($row) {
                foreach (array_filter(array_keys($row), static fn (string $name): bool => str_starts_with($name, 'content')) as $column) {
                    // Blöcke mit Zugriffsregel kommen nie in den Index.
                    $row[$column] = ContentAccess::withoutRuledBlocks((string) $row[$column]);
                }
                // Dokument existiert und ist published → Update/Insert
                $this->tnt->engine->update($docId, $row);
            } else {
                // Dokument nicht gefunden oder nicht published → aus Index löschen
                try {
                    $this->tnt->engine->delete($docId);
                } catch (\Throwable $ignore) {
                    // Dokument war ggf. nicht im Index
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Search index document update failed.', [
                'index' => $indexName,
                'document_id' => $docId,
                'table' => $table,
                'exception' => $e,
            ]);
        } finally {
            $this->restoreBufferedQueries();
        }
    }

    /**
     * Einzelnes Dokument aus dem Index entfernen.
     */
    private function removeDocument(string $indexName, int $docId): void
    {
        if (!$this->available) {
            return;
        }

        $indexFile = "{$indexName}.index";
        $indexPath = $this->storagePath . $indexFile;

        if (!file_exists($indexPath)) {
            return;
        }

        try {
            $this->tnt->selectIndex($indexFile);
            $this->tnt->engine->delete($docId);
        } catch (\Throwable $e) {
            $this->logger->warning('Search index document removal failed.', [
                'index' => $indexName,
                'document_id' => $docId,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Zeilen anhand einer ID-Liste aus der Datenbank laden (IN-Clause).
     */
    private function fetchRowsByIds(string $table, array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        // Nur Integer-IDs zulassen
        $ids = array_map('intval', $ids);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $stmt = $this->db->prepare("SELECT * FROM {$table} WHERE id IN ({$placeholders})");
        $stmt->execute($ids);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        // Ergebnis in der Reihenfolge der IDs sortieren (TNTSearch-Relevanz)
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[(int)$row['id']] = $row;
        }

        $sorted = [];
        foreach ($ids as $id) {
            if (isset($indexed[$id])) {
                $sorted[] = $indexed[$id];
            }
        }

        return $sorted;
    }

    /**
     * Alle registrierten Index-Definitionen abfragen.
     *
     * @return array<string, array{query: string, primaryKey: string}>
     */
    public function getIndexDefinitions(): array
    {
        return $this->indexDefinitions;
    }

    /**
     * Prüft, ob ein bestimmter Index bereits erstellt wurde.
     */
    public function indexExists(string $name): bool
    {
        return file_exists($this->storagePath . "{$name}.index");
    }

    /**
     * Gibt Infos über alle Indizes zurück (für Admin-Dashboard).
     *
     * @return array<string, array{exists: bool, size: int, modified: string|null}>
     */
    public function getIndexInfo(): array
    {
        $info = [];
        foreach (array_keys($this->indexDefinitions) as $name) {
            $path = $this->storagePath . "{$name}.index";
            $info[$name] = [
                'exists'   => file_exists($path),
                'size'     => file_exists($path) ? filesize($path) : 0,
                'modified' => file_exists($path) ? date('Y-m-d H:i:s', filemtime($path)) : null,
            ];
        }
        return $info;
    }

    // ──────────────────────────────────────────────────────────
    //  Dokumentindizes je Inhaltstyp und Sprache
    // ──────────────────────────────────────────────────────────

    public static function isValidDocumentIndexKey(string $type, string $locale): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,39}$/', $type) === 1
            && preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/', $locale) === 1;
    }

    /** Dateiname eines Dokumentindex in cache/search/ (ohne Verzeichnis). */
    public static function documentIndexFile(string $type, string $locale, bool $building = false): string
    {
        if (!self::isValidDocumentIndexKey($type, $locale)) {
            throw new \InvalidArgumentException('Ungültiger Inhaltstyp oder Sprachcode für den Suchindex.');
        }

        return 'doc-' . $type . '-' . $locale . ($building ? '.building' : '') . '.index';
    }

    /**
     * @return array{type:string, locale:string, building:bool}|null
     */
    public static function parseDocumentIndexFile(string $file): ?array
    {
        if (preg_match(self::DOCUMENT_INDEX_PATTERN, $file, $match) !== 1) {
            return null;
        }

        return ['type' => $match[1], 'locale' => $match[2], 'building' => ($match[3] ?? '') !== ''];
    }

    /** Stemmer-Klasse für einen Sprachcode; unbekannte Sprachen werden nicht gestemmt. */
    public static function stemmerForLocale(string $locale): string
    {
        $name = self::LOCALE_STEMMERS[strtolower(substr($locale, 0, 2))] ?? null;
        $class = $name !== null ? 'TeamTNT\\TNTSearch\\Stemmer\\' . $name . 'Stemmer' : NoStemmer::class;

        return class_exists($class) ? $class : NoStemmer::class;
    }

    public function hasDocumentIndex(string $type, string $locale, bool $building = false): bool
    {
        return self::isValidDocumentIndexKey($type, $locale)
            && is_file($this->storagePath . self::documentIndexFile($type, $locale, $building));
    }

    /**
     * Legt eine leere Aufbau-Datei (`….building.index`) an; eine vorhandene wird verworfen.
     */
    public function createDocumentIndex(string $type, string $locale): bool
    {
        if (!$this->available || !self::isValidDocumentIndexKey($type, $locale)) {
            return false;
        }

        try {
            $tnt = $this->newDocumentSearch($locale);
            $tnt->createIndex(self::documentIndexFile($type, $locale, true), true);
            $pdo = $tnt->engine->index;
            $pdo->exec('CREATE TABLE IF NOT EXISTS cms_documents (id INTEGER PRIMARY KEY, title TEXT NOT NULL, url TEXT NOT NULL, excerpt TEXT NOT NULL, updated_at TEXT NOT NULL)');
            $pdo->exec('CREATE TABLE IF NOT EXISTS cms_dirty (id INTEGER PRIMARY KEY)');
            self::writeInfo($pdo, ['cms_type' => $type, 'cms_locale' => $locale, 'cms_built_at' => '', 'cms_format' => (string) self::DOCUMENT_INDEX_FORMAT]);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Suchindex: Aufbau-Datei konnte nicht angelegt werden.', [
                'type' => $type,
                'locale' => $locale,
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * Schreibt Dokumente in einen Dokumentindex; vorhandene Fassungen derselben IDs werden ersetzt.
     * Dokumente eines anderen Typs oder einer anderen Sprache werden übersprungen.
     *
     * @param list<SearchDocument> $documents
     * @return int Anzahl geschriebener Dokumente, -1 bei Fehlern oder fehlendem Index
     */
    public function writeDocuments(string $type, string $locale, array $documents, bool $building = false): int
    {
        if ($documents === []) {
            return 0;
        }

        $tnt = $this->openDocumentIndex($type, $locale, $building, true);
        if ($tnt === null) {
            return -1;
        }

        $engine = $tnt->engine;
        $pdo = $engine->index;
        $written = 0;

        try {
            $pdo->beginTransaction();
            $twoFields = self::hasFormat($pdo, self::FORMAT_TWO_FIELDS);
            $store = $pdo->prepare('INSERT OR REPLACE INTO cms_documents (id, title, url, excerpt, updated_at) VALUES (?, ?, ?, ?, ?)');
            foreach ($documents as $document) {
                if (!$document instanceof SearchDocument || $document->id <= 0
                    || $document->type !== $type || $document->locale !== $locale) {
                    continue;
                }

                $engine->delete($document->id);
                $separate = $twoFields && $document->openText !== null;
                if ($twoFields) {
                    $engine->delete(-$document->id);
                }
                // Audit 4.3.6 (PERF-22): In den Index kommt der ungekürzte Auszug; die gekürzte Fassung ist nur für die Anzeige
                // (cms_documents). Sonst fände die Vorauswahl Wörter nicht, die nur hinten in einem langen Auszug stehen.
                $engine->insert([
                    'id' => $document->id,
                    'title' => $document->title,
                    'excerpt' => $separate && $document->excerptFromText ? '' : ($document->fullExcerpt !== '' ? $document->fullExcerpt : $document->excerpt),
                    'content' => $separate ? $document->openText : $document->content,
                ]);
                if ($separate && $document->content !== '') {
                    $engine->insert(['id' => -$document->id, 'content' => $document->content]);
                }
                $store->execute([
                    $document->id,
                    mb_substr($document->title, 0, 500),
                    mb_substr($document->url, 0, 2000),
                    mb_substr($document->excerpt, 0, 500),
                    mb_substr($document->updatedAt, 0, 40),
                ]);
                $written++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->logger->warning('Suchindex: Dokumente konnten nicht geschrieben werden.', [
                'type' => $type,
                'locale' => $locale,
                'building' => $building,
                'exception' => $e,
            ]);

            return -1;
        }

        return $written;
    }

    /**
     * @param list<int> $ids
     * @return bool false bei Schreibfehlern (ein fehlender Index gilt als Erfolg)
     */
    public function removeDocuments(string $type, string $locale, array $ids, bool $building = false): bool
    {
        $ids = self::normalizeDocumentIds($ids);
        if ($ids === [] || !$this->hasDocumentIndex($type, $locale, $building)) {
            return true;
        }

        $tnt = $this->openDocumentIndex($type, $locale, $building, true);
        if ($tnt === null) {
            return false;
        }

        $pdo = $tnt->engine->index;
        try {
            $pdo->beginTransaction();
            $forget = $pdo->prepare('DELETE FROM cms_documents WHERE id = ?');
            foreach ($ids as $id) {
                $tnt->engine->delete($id);
                $tnt->engine->delete(-$id);
                $forget->execute([$id]);
            }
            $pdo->commit();

            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->logger->warning('Suchindex: Dokumente konnten nicht entfernt werden.', [
                'type' => $type,
                'locale' => $locale,
                'building' => $building,
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * Merkt IDs in einer laufenden Aufbau-Datei vor, damit der Neuaufbau sie vor dem Aktivieren mit
     * dem aktuellen Stand neu liest (Änderungen während des Neuaufbaus gehen so nicht verloren).
     *
     * @param list<int> $ids
     */
    public function markDocumentsDirty(string $type, string $locale, array $ids): bool
    {
        $ids = self::normalizeDocumentIds($ids);
        if ($ids === [] || !$this->hasDocumentIndex($type, $locale, true)) {
            return true;
        }

        try {
            $pdo = $this->openDocumentPdo($this->storagePath . self::documentIndexFile($type, $locale, true));
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT OR IGNORE INTO cms_dirty (id) VALUES (?)');
            foreach ($ids as $id) {
                $stmt->execute([$id]);
            }
            $pdo->commit();

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Suchindex: Änderung konnte für den laufenden Neuaufbau nicht vorgemerkt werden.', [
                'type' => $type,
                'locale' => $locale,
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * Liefert und leert die vorgemerkten IDs einer Aufbau-Datei.
     *
     * @return list<int>
     */
    public function pullDirtyDocuments(string $type, string $locale): array
    {
        if (!$this->hasDocumentIndex($type, $locale, true)) {
            return [];
        }

        try {
            $pdo = $this->openDocumentPdo($this->storagePath . self::documentIndexFile($type, $locale, true));
            $pdo->exec('BEGIN IMMEDIATE');
            $ids = array_map('intval', $pdo->query('SELECT id FROM cms_dirty ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN) ?: []);
            $pdo->exec('DELETE FROM cms_dirty');
            $pdo->exec('COMMIT');

            return $ids;
        } catch (\Throwable $e) {
            $this->logger->warning('Suchindex: vorgemerkte Änderungen konnten nicht gelesen werden.', [
                'type' => $type,
                'locale' => $locale,
                'exception' => $e,
            ]);

            return [];
        }
    }

    /**
     * Ersetzt den aktiven Index durch die fertige Aufbau-Datei (atomar per rename()).
     */
    public function activateDocumentIndex(string $type, string $locale): bool
    {
        if (!$this->hasDocumentIndex($type, $locale, true)) {
            return false;
        }

        $building = $this->storagePath . self::documentIndexFile($type, $locale, true);
        $live = $this->storagePath . self::documentIndexFile($type, $locale);

        try {
            $pdo = $this->openDocumentPdo($building);
            self::writeInfo($pdo, ['cms_built_at' => date('Y-m-d H:i:s')]);
            $pdo = null;
        } catch (\Throwable $e) {
            $this->logger->warning('Suchindex: Aufbauzeitpunkt konnte nicht gespeichert werden.', [
                'type' => $type,
                'locale' => $locale,
                'exception' => $e,
            ]);
        }

        if (!@rename($building, $live)) {
            $this->logger->error('Suchindex: Aufbau-Datei konnte nicht aktiviert werden.', [
                'type' => $type,
                'locale' => $locale,
            ]);

            return false;
        }
        clearstatcache(true, $live);

        return true;
    }

    public function dropDocumentIndex(string $type, string $locale, bool $building = false): bool
    {
        if (!self::isValidDocumentIndexKey($type, $locale)) {
            return false;
        }

        $path = $this->storagePath . self::documentIndexFile($type, $locale, $building);
        if (!is_file($path)) {
            return true;
        }

        return @unlink($path) || !is_file($path);
    }

    /**
     * @return array{exists:bool, documents:int, size:int, built_at:string, outdated:bool}
     */
    public function documentIndexStats(string $type, string $locale): array
    {
        $stats = ['exists' => false, 'documents' => 0, 'size' => 0, 'built_at' => '', 'outdated' => false];
        if (!$this->hasDocumentIndex($type, $locale)) {
            return $stats;
        }

        $path = $this->storagePath . self::documentIndexFile($type, $locale);
        $stats['exists'] = true;
        $stats['size'] = (int) @filesize($path);

        try {
            $pdo = $this->openDocumentPdo($path);
            $stats['documents'] = (int) $pdo->query('SELECT COUNT(*) FROM cms_documents')->fetchColumn();
            $stats['built_at'] = (string) self::readInfo($pdo, 'cms_built_at');
            // Ein Index in Format 2 liefert dieselben Treffer; erst mit Zugriffsregeln lohnt der Neuaufbau.
            $stats['outdated'] = !self::hasFormat($pdo, RuleFlags::hasAccessRules() ? self::FORMAT_TWO_FIELDS : self::FORMAT_FULL_EXCERPT);
        } catch (\Throwable $e) {
            $this->logger->warning('Suchindex: Kennzahlen konnten nicht gelesen werden.', [
                'type' => $type,
                'locale' => $locale,
                'exception' => $e,
            ]);
        }

        return $stats;
    }

    /**
     * Vorhandene Dokumentindex-Dateien (aktive und Aufbau-Dateien).
     *
     * @return list<array{type:string, locale:string, building:bool, file:string}>
     */
    public function listDocumentIndices(): array
    {
        $indices = [];
        foreach (glob($this->storagePath . 'doc-*.index') ?: [] as $path) {
            $parsed = self::parseDocumentIndexFile(basename($path));
            if ($parsed !== null) {
                $indices[] = $parsed + ['file' => basename($path)];
            }
        }

        return $indices;
    }

    /**
     * Dokument-IDs, die jedes Wort enthalten (nach Tokenizer und Stemmer der Indexsprache).
     *
     * @param list<string> $words
     * @param (\Closure(list<int>): list<int>)|null $readable 4.6.1: welche dieser Nummern die Person ganz lesen darf. Gefragt wird nur nach
     *     Dokumenten, die ein Wort allein im Text enthalten; die übrigen davon entfallen. Ohne Angabe zählt jeder Text.
     * @return array<int, float> ID => Relevanz, absteigend sortiert
     */
    public function searchDocumentIndex(string $type, string $locale, array $words, int $limit = 200, ?\Closure $readable = null): array
    {
        $tnt = $this->openDocumentIndex($type, $locale, false, false);
        if ($tnt === null) {
            return [];
        }

        $scores = null;
        $inText = [];
        try {
            $factor = self::hasFormat($tnt->engine->index, self::FORMAT_TWO_FIELDS) ? 2 : 1;
            $tnt->engine->maxDocs = self::DOCUMENT_TERM_LIMIT * $factor;
            foreach ($words as $word) {
                $word = (string) $word;
                if ($tnt->breakIntoTokens($word) === []) {
                    continue;
                }

                $result = $tnt->search($word, self::DOCUMENT_TERM_LIMIT * $factor);
                $wordScores = [];
                $open = [];
                foreach (is_array($result['docScores'] ?? null) ? $result['docScores'] : [] as $id => $score) {
                    $wordScores[abs((int) $id)] = ($wordScores[abs((int) $id)] ?? 0.0) + (float) $score;
                    if ((int) $id > 0) {
                        $open[(int) $id] = true;
                    }
                }
                $inText += array_diff_key($wordScores, $open);
                $next = [];
                if ($scores === null) {
                    foreach ($wordScores as $id => $score) {
                        $next[(int) $id] = (float) $score;
                    }
                } else {
                    foreach ($scores as $id => $score) {
                        if (isset($wordScores[$id])) {
                            $next[$id] = $score + (float) $wordScores[$id];
                        }
                    }
                }
                $scores = $next;
                if ($scores === []) {
                    return [];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Suchindex: Abfrage fehlgeschlagen.', [
                'type' => $type,
                'locale' => $locale,
                'exception' => $e,
            ]);

            return [];
        }

        if ($scores === null) {
            return [];
        }
        $inText = $readable !== null ? array_intersect_key($inText, $scores) : [];
        if ($inText !== []) {
            $scores = array_diff_key($scores, array_diff_key($inText, array_flip($readable(array_keys($inText)))));
        }

        arsort($scores);

        return array_slice($scores, 0, max(1, $limit), true);
    }

    /**
     * Audit 4.3.6 (PERF-22): Vorauswahl der Seitensuche aus dem Dokumentindex statt LIKE über alle Zeilen.
     *
     * Liefert die IDs aller Dokumente, die für jedes Wort einen Indexbegriff enthalten, der zum Wort passt: Der gefaltete
     * Begriff enthält das gefaltete Wort (klein, ohne Akzente, ß als ss, wie SiteSearchService::fold(); dazu ae/oe/ue ↔ Umlaut),
     * ist dessen Grundform, oder das Wort setzt einen Begriff über dessen Ende hinaus fort (Begriffe sind Grundformen:
     * „bedingung“ trifft „beding“ aus „Bedingungen“). Begriffe mit Akzenten faltet die SQLite-Funktion `cms_fold_match`, denn
     * LIKE in SQLite unterscheidet „é“ und „e“. Die Menge ist damit eine Obermenge der Treffer des Textabgleichs; die
     * Seitensuche prüft jede Zeile danach wie bisher per LIKE und Textabgleich, gesperrten Text dabei nur bei Leserecht.
     *
     * @param list<string> $words Wörter der Suche (klein geschrieben)
     * @return list<int>|null null = kein Index, Index älteren Aufbaus (DOCUMENT_INDEX_FORMAT), Fehler oder mehr als `$limit`
     *                        Dokumente (dann LIKE-Rückfall)
     */
    public function documentCandidateIds(string $type, string $locale, array $words, int $limit = 5000): ?array
    {
        $tnt = $this->openDocumentIndex($type, $locale, false, false);
        if ($tnt === null) {
            return null;
        }

        $stemmer = self::stemmerForLocale($locale);
        $candidates = null;
        try {
            $pdo = $this->openDocumentPdo($this->storagePath . self::documentIndexFile($type, $locale));
            if (!self::hasFormat($pdo, self::FORMAT_FULL_EXCERPT) || !$pdo instanceof \Pdo\Sqlite) {
                return null;
            }

            /** @var \Closure(string): bool $matcher */
            $matcher = static fn (string $term): bool => false;
            $pdo->createFunction('cms_fold_match', static function (mixed $term) use (&$matcher): int {
                return $matcher((string) $term) ? 1 : 0;
            }, 1, \Pdo\Sqlite::DETERMINISTIC);

            $tokens = [];
            foreach ($words as $word) {
                array_push($tokens, ...array_filter(array_map(strval(...), $tnt->breakIntoTokens((string) $word)), static fn (string $token): bool => $token !== ''));
            }
            // Ein einzelner Begriff, der zu häufig für eine IN-Liste ist, scheidet schon an der Grenze aus. Mehrere schränken einander ein.
            $stop = count($tokens) === 1 ? ' LIMIT ' . ($limit + 1) : '';
            foreach ($tokens as $token) {
                [$sql, $params, $matcher] = self::candidateTermQuery($token, $stemmer);
                // Titel und Text eines Dokuments stehen unter positiver und negativer Nummer (DOCUMENT_INDEX_FORMAT 3).
                $stmt = $pdo->prepare('SELECT DISTINCT ABS(d.doc_id) FROM doclist d WHERE d.term_id IN (SELECT w.id FROM wordlist w WHERE ' . $sql . ')' . $stop);
                $stmt->execute($params);
                $ids = array_fill_keys(array_map(intval(...), $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []), true);
                $stmt = null;

                $candidates = $candidates === null ? $ids : array_intersect_key($candidates, $ids);
                if ($candidates === []) {
                    return [];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Suchindex: Vorauswahl der Seitensuche fehlgeschlagen.', [
                'type' => $type,
                'locale' => $locale,
                'exception' => $e,
            ]);

            return null;
        }

        if ($candidates === null || count($candidates) > $limit) {
            return null;
        }

        return array_keys($candidates);
    }

    /**
     * Bedingung über `wordlist.term` für ein Suchwort (siehe documentCandidateIds()) und die Prüfung für Begriffe mit Akzenten
     * (`cms_fold_match`): dieselben Muster auf den gefalteten Begriff.
     *
     * @param class-string $stemmer
     * @return array{0: string, 1: list<string>, 2: \Closure(string): bool}
     */
    private static function candidateTermQuery(string $token, string $stemmer): array
    {
        $escape = static fn (string $value): string => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
        $lower = mb_strtolower($token, 'UTF-8');
        $folded = strtr($lower, SiteSearchService::FOLD_MAP);
        $forms = [$lower, $folded];
        // Umschreibungen (ae, oe, ue) wie gefaltete Umlaute: Der deutsche Stemmer speichert „Häuser“ als „haus“.
        $forms[] = str_replace(['ae', 'oe', 'ue'], ['a', 'o', 'u'], $folded);
        // Umgekehrt: „Müller“ findet auch „Mueller“ (CORE-11).
        if (preg_match('/[äöü]/u', $lower) === 1) {
            $forms[] = strtr(str_replace(['ä', 'ö', 'ü'], ['ae', 'oe', 'ue'], $lower), SiteSearchService::FOLD_MAP);
        }
        $forms = array_values(array_unique($forms));

        $contains = [];
        $suffixes = [];
        $exact = [];
        foreach ($forms as $form) {
            $contains[$form] = true;
            // Wort reicht über das Ende der gespeicherten Grundform hinaus (bis 6 Zeichen Endung, Grundform ab 3 Zeichen).
            $length = mb_strlen($form);
            for ($cut = max(3, $length - 6); $cut < $length; $cut++) {
                $suffixes[mb_substr($form, 0, $cut)] = true;
            }
            try {
                $stem = (string) $stemmer::stem($form);
            } catch (\Throwable) {
                $stem = '';
            }
            if ($stem !== '' && $stem !== $form) {
                $exact[$stem] = true;
            }
        }

        $params = [];
        foreach (array_keys($contains) as $form) {
            $params[] = '%' . $escape((string) $form) . '%';
        }
        foreach (array_keys($suffixes) as $suffix) {
            $params[] = '%' . $escape((string) $suffix);
        }
        $conditions = array_fill(0, count($params), "w.term LIKE ? ESCAPE '!'");
        if ($exact !== []) {
            $conditions[] = 'w.term IN (' . implode(', ', array_fill(0, count($exact), '?')) . ')';
            array_push($params, ...array_map('strval', array_keys($exact)));
        }
        // Begriffe mit Zeichen, die fold() ersetzt (é, ç, ñ, ä …): gefaltet prüfen. GLOB filtert in SQLite vor, die Funktion
        // läuft nur für diese Begriffe.
        $conditions[] = '(w.term GLOB ? AND cms_fold_match(w.term))';
        $params[] = self::foldableGlob();

        $foldedContains = array_values(array_unique(array_map(static fn ($form): string => strtr((string) $form, SiteSearchService::FOLD_MAP), array_keys($contains))));
        $foldedSuffixes = array_values(array_unique(array_map(static fn ($suffix): string => strtr((string) $suffix, SiteSearchService::FOLD_MAP), array_keys($suffixes))));
        $foldedExact = [];
        foreach (array_keys($exact) as $stem) {
            $foldedExact[strtr((string) $stem, SiteSearchService::FOLD_MAP)] = true;
        }
        $matcher = static function (string $term) use ($foldedContains, $foldedSuffixes, $foldedExact): bool {
            $term = strtr(mb_strtolower($term, 'UTF-8'), SiteSearchService::FOLD_MAP);
            if (isset($foldedExact[$term])) {
                return true;
            }
            foreach ($foldedContains as $form) {
                if ($form !== '' && str_contains($term, $form)) {
                    return true;
                }
            }
            foreach ($foldedSuffixes as $suffix) {
                if ($suffix !== '' && str_ends_with($term, $suffix)) {
                    return true;
                }
            }

            return false;
        };

        return ['(' . implode(' OR ', $conditions) . ')', $params, $matcher];
    }

    /** GLOB-Muster für Begriffe mit mindestens einem Zeichen aus SiteSearchService::FOLD_MAP. */
    private static function foldableGlob(): string
    {
        static $glob = null;

        return $glob ??= '*[' . implode('', array_keys(SiteSearchService::FOLD_MAP)) . ']*';
    }

    /** Index in diesem Aufbau (oder neuer)? Siehe DOCUMENT_INDEX_FORMAT. */
    private static function hasFormat(\PDO $pdo, int $format): bool
    {
        return (int) (self::readInfo($pdo, 'cms_format') ?? '0') >= $format;
    }

    /**
     * Gespeicherte Anzeigedaten (Titel, URL, Auszug) indexierter Dokumente.
     *
     * @param list<int> $ids
     * @return array<int, array{id:int, title:string, url:string, excerpt:string, updated_at:string}>
     */
    public function getIndexedDocuments(string $type, string $locale, array $ids): array
    {
        $ids = self::normalizeDocumentIds($ids);
        if ($ids === [] || !$this->hasDocumentIndex($type, $locale)) {
            return [];
        }

        try {
            $pdo = $this->openDocumentPdo($this->storagePath . self::documentIndexFile($type, $locale));
            $stmt = $pdo->prepare('SELECT id, title, url, excerpt, updated_at FROM cms_documents WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            $documents = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                $documents[(int) $row['id']] = [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'url' => (string) $row['url'],
                    'excerpt' => (string) $row['excerpt'],
                    'updated_at' => (string) $row['updated_at'],
                ];
            }

            return $documents;
        } catch (\Throwable $e) {
            $this->logger->warning('Suchindex: Dokumentdaten konnten nicht gelesen werden.', [
                'type' => $type,
                'locale' => $locale,
                'exception' => $e,
            ]);

            return [];
        }
    }

    private function newDocumentSearch(string $locale): TNTSearch
    {
        $tnt = new TNTSearch();
        // Treiber „filesystem“ baut keine Datenbankverbindung auf; Dokumente schreibt writeDocuments().
        // Ohne WAL besteht ein Index aus genau einer Datei – Voraussetzung für das Aktivieren per rename().
        $tnt->loadConfig([
            'driver' => 'filesystem',
            'storage' => $this->storagePath,
            'stemmer' => self::stemmerForLocale($locale),
            'wal' => false,
        ]);

        return $tnt;
    }

    private function openDocumentIndex(string $type, string $locale, bool $building, bool $forWriting): ?TNTSearch
    {
        if (!$this->available || !$this->hasDocumentIndex($type, $locale, $building)) {
            return null;
        }

        try {
            $tnt = $this->newDocumentSearch($locale);
            $tnt->selectIndex(self::documentIndexFile($type, $locale, $building));
            $tnt->engine->index->setAttribute(\PDO::ATTR_TIMEOUT, self::DOCUMENT_BUSY_TIMEOUT);
            if ($forWriting) {
                $this->prepareEngineForWrites($tnt);
            }

            return $tnt;
        } catch (\Throwable $e) {
            $this->logger->warning('Suchindex: Index konnte nicht geöffnet werden.', [
                'type' => $type,
                'locale' => $locale,
                'building' => $building,
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * selectIndex() setzt Stemmer und Tokenizer nur am TNTSearch-Objekt; die Engine braucht sie zum
     * Schreiben. Ohne Term-Cache, weil Löschungen Wortlisten-Einträge entfernen und zwischengespeicherte
     * Term-IDs danach ins Leere zeigen würden.
     */
    private function prepareEngineForWrites(TNTSearch $tnt): void
    {
        $engine = $tnt->engine;
        if ($tnt->stemmer !== null) {
            $engine->stemmer = $tnt->stemmer;
        }
        if ($tnt->tokenizer !== null) {
            $engine->tokenizer = $tnt->tokenizer;
        }
        $engine->inMemory = false;
    }

    /** Öffnet eine vorhandene Indexdatei, ohne sie bei Fehlen neu anzulegen. */
    private function openDocumentPdo(string $path): \PDO
    {
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_TIMEOUT => self::DOCUMENT_BUSY_TIMEOUT,
        ];
        if (class_exists(\Pdo\Sqlite::class)) {
            $options[\Pdo\Sqlite::ATTR_OPEN_FLAGS] = \Pdo\Sqlite::OPEN_READWRITE;
        } elseif (defined('PDO::SQLITE_ATTR_OPEN_FLAGS')) {
            $options[\PDO::SQLITE_ATTR_OPEN_FLAGS] = \PDO::SQLITE_OPEN_READWRITE;
        }

        // PHP 8.4+: PDO::connect() liefert Pdo\Sqlite (createFunction() für die Vorauswahl der Seitensuche).
        if (method_exists(\PDO::class, 'connect')) {
            return \PDO::connect('sqlite:' . $path, null, null, $options);
        }

        return new \PDO('sqlite:' . $path, null, null, $options);
    }

    /**
     * @param array<string, string> $values
     */
    private static function writeInfo(\PDO $pdo, array $values): void
    {
        $delete = $pdo->prepare('DELETE FROM info WHERE key = ?');
        $insert = $pdo->prepare('INSERT INTO info (key, value) VALUES (?, ?)');
        foreach ($values as $key => $value) {
            $delete->execute([$key]);
            $insert->execute([$key, $value]);
        }
    }

    private static function readInfo(\PDO $pdo, string $key): ?string
    {
        $stmt = $pdo->prepare('SELECT value FROM info WHERE key = ? LIMIT 1');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    private static function normalizeDocumentIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));
    }
}
