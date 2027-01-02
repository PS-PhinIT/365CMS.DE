<?php
/**
 * Übersetzungsstatus von Beiträgen und Seiten (Werkzeuge → Übersetzungen).
 *
 * Quelle ist die deutsche Fassung (`title`, `content`, `excerpt`), Ziel die Spalten der Inhaltssprache
 * (`title_en`, `content_en`, `excerpt_en`). Der Status je Inhalt und Sprache:
 * - `missing`  – keine Übersetzung (Titel und Inhalt leer),
 * - `current`  – der Fingerabdruck der Quelle entspricht dem Stand beim letzten Abgleich,
 * - `outdated` – die Quelle wurde seitdem geändert.
 *
 * Abgleich (`translation_sync`): beim Speichern, wenn sich die Übersetzung geändert hat (jemand hat sie
 * bearbeitet), bei „DE → EN kopieren“, bei „Als aktuell markieren“ und – einmalig – für bereits vorhandene
 * Übersetzungen ohne Eintrag (gelten ab Einführung als aktuell). Keine Site-Dimension, Hub-Sites nicht enthalten.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\Content\Drafts\ContentDraft;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Translation\FeatureTranslation;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\EditorJs\EditorJsBlockIdentity;

if (!defined('ABSPATH')) {
    exit;
}

final class TranslationStatusService
{
    public const TYPES = ['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries', 'download' => 'downloads_items', 'kb_entry' => 'kb_entries'];
    public const STATUSES = ['missing', 'current', 'outdated'];
    private const READ_BLOCK = 200;
    public const PER_PAGE = 50;

    /** Inhaltssprachen mit eigenen Spalten in posts/pages. */
    public const COLUMN_LOCALES = ['en'];

    private static ?self $instance = null;
    private Database $db;
    private string $prefix;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    public function isAvailable(): bool
    {
        try {
            return $this->db->tableExists($this->prefix . 'translation_sync');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Sprachen der Matrix: Englisch und die eingeschalteten weiteren Sprachen (4.4.0). */
    public function locales(): array
    {
        try {
            $configured = ContentLocalizationService::getInstance()->getContentLocales();
        } catch (\Throwable) {
            $configured = ['en'];
        }

        return array_values(array_intersect([...self::COLUMN_LOCALES, ...LocaleRegistry::additional()], $configured)) ?: ['en'];
    }

    /** Hooks: Abgleich nach dem Speichern und nach „DE → EN kopieren“. */
    public static function register(): void
    {
        foreach (['cms_after_post_save' => 'post', 'cms_after_page_save' => 'page', 'cms_after_content_entry_save' => 'content_entry'] as $hook => $type) {
            Hooks::addAction($hook, static function (mixed $id = 0) use ($type): void {
                self::getInstance()->syncIfTranslationChanged($type, (int) $id);
            }, 80);
        }
        foreach (['cms_after_post_copy_de_to_en' => 'post', 'cms_after_page_copy_de_to_en' => 'page'] as $hook => $type) {
            Hooks::addAction($hook, static function (mixed $id = 0, mixed $payload = [], mixed $userId = 0) use ($type): void {
                self::getInstance()->markCurrent($type, (int) $id, 'en', (int) $userId, 'copy');
            }, 80);
        }
    }

    /**
     * @param array{types?:list<string>,entry_types?:list<int>,type?:string,locale?:string,status?:string,search?:string} $filters
     * @return array{items:list<array<string,mixed>>,counts:array<string,int>,total:int,page:int,pages:int}
     */
    public function matrix(array $filters, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $types = array_values(array_intersect(array_keys(self::TYPES), $filters['types'] ?? array_keys(self::TYPES)));
        if (!empty($filters['type']) && in_array($filters['type'], $types, true)) {
            $types = [(string) $filters['type']];
        }
        $locales = $this->locales();
        $empty = ['items' => [], 'counts' => array_fill_keys(self::STATUSES, 0), 'total' => 0, 'page' => 1, 'pages' => 1];
        if ($types === [] || !$this->isAvailable()) {
            return $empty;
        }

        $items = [];
        $counts = array_fill_keys(self::STATUSES, 0);
        $statusFilter = in_array($filters['status'] ?? '', self::STATUSES, true) ? (string) $filters['status'] : '';
        $localeFilter = in_array($filters['locale'] ?? '', $locales, true) ? (string) $filters['locale'] : '';
        // In Blöcken lesen und nur Titel, Status und Zellen behalten: Die Texte aller Inhalte passen nicht in den Speicher.
        foreach ($this->rowBlocks($types, (string) ($filters['search'] ?? ''), $filters['entry_types'] ?? null) as $rows) {
            $sync = $this->baselineUntracked($rows, $locales, $this->syncRecords($rows));
            foreach ($rows as $row) {
                $cells = [];
                $matches = $statusFilter === '';
                foreach ($locales as $locale) {
                    $record = $sync[$row['type'] . ':' . $row['id'] . ':' . $locale] ?? null;
                    $status = $this->statusFor($row, $locale, $record);
                    $cells[$locale] = [
                        'status' => $status,
                        'synced_at' => $record['synced_at'] ?? '',
                        'method' => $record['method'] ?? '',
                        'publication' => $record['publication'] ?? '',
                    ];
                    if ($localeFilter === '' || $localeFilter === $locale) {
                        $counts[$status]++;
                        if ($statusFilter === $status) {
                            $matches = true;
                        }
                    }
                }
                if ($matches) {
                    $items[] = [
                        'type' => $row['type'],
                        'id' => $row['id'],
                        'title' => $row['title'],
                        'status' => $row['status'],
                        'updated_at' => $row['updated_at'],
                        'cells' => $cells,
                    ];
                }
            }
        }

        usort($items, static fn (array $a, array $b): int => [(string) $b['updated_at'], $b['id'], $b['type']] <=> [(string) $a['updated_at'], $a['id'], $a['type']]);
        $total = count($items);
        $pages = max(1, (int) ceil($total / max(1, $perPage)));
        $page = max(1, min($pages, $page));

        return [
            'items' => $this->markDrafts(array_slice($items, ($page - 1) * $perPage, $perPage)),
            'counts' => $counts,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    /**
     * Arbeitsfassungen (4.5.0) mit `in_draft` kennzeichnen: Sprachfassungen mit einer eigenen und fehlende englische Texte, die schon in der
     * des Inhalts stehen. Der Status bleibt, denn veröffentlicht ist noch nichts.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function markDrafts(array $items): array
    {
        $drafts = ContentDraftService::getInstance();
        $missing = [];
        $stored = [];
        foreach ($items as $index => $item) {
            foreach ($item['cells'] as $locale => $cell) {
                if ($cell['status'] !== 'missing' && TranslationRepository::storesLocale($item['type'], $locale)) {
                    $stored[$locale][$item['type']][$item['id']] = $index;
                } elseif ($cell['status'] === 'missing' && $locale === 'en') {
                    $missing[$item['type']][$item['id']] = $index;
                }
            }
        }
        foreach ($stored as $locale => $types) {
            foreach ($types as $type => $indexes) {
                foreach ($drafts->states($type, array_keys($indexes), (string) $locale) as $id => $state) {
                    $items[$indexes[$id]]['cells'][$locale]['in_draft'] = true;
                    $items[$indexes[$id]]['cells'][$locale]['in_review'] = $state['status'] === ContentDraft::STATUS_PENDING;
                }
            }
        }
        foreach ($missing as $type => $indexes) {
            foreach ($drafts->withEnglishText($type, array_keys($indexes)) as $id) {
                $items[$indexes[$id]]['cells']['en']['in_draft'] = true;
            }
        }

        return $items;
    }

    /** Status eines einzelnen Inhalts (für Editor und Tests). */
    public function statusOf(string $type, int $id, string $locale = 'en'): string
    {
        $row = $this->loadRow($type, $id);
        if ($row === null) {
            return 'missing';
        }
        $record = $this->syncRecords([$row])[$type . ':' . $id . ':' . $locale] ?? null;

        return $this->statusFor($row, $locale, $record);
    }

    /** Übersetzung als aktuell markieren (Quelle und Übersetzung neu abgleichen). */
    public function markCurrent(string $type, int $id, string $locale, int $userId, string $method = 'manual'): bool
    {
        $row = $this->loadRow($type, $id);
        if ($row === null) {
            return false;
        }
        if (TranslationRepository::storesLocale($type, $locale)) {
            $ok = TranslationRepository::getInstance()->markSource($type, $id, $locale, self::sourceHash($row));
        } elseif (!in_array($locale, self::COLUMN_LOCALES, true) || !$this->hasTranslation($row, $locale)) {
            return false;
        } else {
            $ok = $this->store($type, $id, $locale, $row, $userId, $method);
        }
        if ($ok && $method === 'manual') {
            try {
                AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'translations.marked_current', sprintf('Übersetzung (%s) als aktuell markiert.', strtoupper($locale)), self::TYPES[$type], $id, ['user_id' => $userId]);
            } catch (\Throwable) {
            }
        }

        return $ok;
    }

    /** Übersetzung bleibt veraltet, obwohl sie gerade gespeichert wurde: Teile gehören zu einem früheren deutschen Text (4.4.2). */
    public function markOutdated(string $type, int $id, string $locale): void
    {
        $unknown = str_repeat('0', 40);
        if (!TranslationRepository::storesLocale($type, $locale)) {
            $this->db->execute("UPDATE {$this->prefix}translation_sync SET source_hash = ? WHERE content_type = ? AND content_id = ? AND locale = ?", [$unknown, $type, $id, $locale]);
        }
        TranslationRepository::getInstance()->markSource($type, $id, $locale, $unknown);
    }

    /**
     * Nach dem Speichern: Hat sich die Übersetzung gegenüber dem letzten Abgleich geändert, wurde sie bearbeitet und
     * gilt als aktuell. Ändert sich nur die Quelle, bleibt der Eintrag – die Übersetzung wird damit „veraltet“.
     */
    public function syncIfTranslationChanged(string $type, int $id): void
    {
        if ($id <= 0 || !isset(self::TYPES[$type]) || !$this->isAvailable()) {
            return;
        }
        try {
            $row = $this->loadRow($type, $id);
            if ($row === null) {
                return;
            }
            $records = $this->syncRecords([$row]);
            foreach (self::COLUMN_LOCALES as $locale) {
                if (!$this->hasTranslation($row, $locale)) {
                    continue;
                }
                $record = $records[$type . ':' . $id . ':' . $locale] ?? null;
                if ($record === null || !in_array($record['target_hash'], [self::targetHash($row, $locale), self::hash($row, '_' . $locale, true)], true)) {
                    $this->store($type, $id, $locale, $row, (int) (\CMS\Auth::instance()->currentUser()->id ?? 0), 'edit');
                }
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('translations')->warning('Übersetzungsstatus konnte nicht abgeglichen werden.', ['type' => $type, 'id' => $id, 'exception' => $e->getMessage()]);
        }
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /**
     * Inhalte in Blöcken nach ID.
     *
     * @param list<string>   $types
     * @param list<int>|null $entryTypes erlaubte Inhaltstypen bei Einträgen, null = alle
     * @return \Generator<int, list<array<string, mixed>>>
     */
    private function rowBlocks(array $types, string $search, ?array $entryTypes): \Generator
    {
        foreach ($types as $type) {
            $where = 'trashed_at IS NULL';
            $params = [];
            if ($type === 'content_entry' && $entryTypes !== null) {
                if ($entryTypes === []) {
                    continue;
                }
                $where .= ' AND content_type_id IN (' . implode(',', array_fill(0, count($entryTypes), '?')) . ')';
                $params = array_values($entryTypes);
            }
            if (!TranslationRepository::isTableOnly($type)) {
                // 4.6.1: dieselbe Menge wie die Listen der Inhalte
                $scope = $type === 'content_entry' ? RightsScope::visibleEntries() : RightsScope::visible($type);
                if ($scope->isEmpty()) {
                    continue;
                }
                $where .= $scope->isUnrestricted() ? '' : ' AND ' . $scope->sql;
                array_push($params, ...$scope->params);
            }
            $search = trim($search);
            if ($search !== '') {
                $like = '%' . addcslashes(mb_substr($search, 0, 100), '\\%_') . '%';
                $columns = TranslationRepository::isTableOnly($type) ? ['title'] : ['title', 'title_en'];
                $where .= ' AND (' . implode(' OR ', array_map(static fn (string $column): string => "{$column} LIKE ?", $columns)) . ')';
                array_push($params, ...array_fill(0, count($columns), $like));
            }
            $after = 0;
            do {
                $rows = $this->db->execute(
                    'SELECT ' . self::columns($type) . " FROM {$this->prefix}" . self::TYPES[$type] . " WHERE id > ? AND {$where} ORDER BY id LIMIT " . self::READ_BLOCK,
                    [$after, ...$params]
                )->fetchAll(\PDO::FETCH_ASSOC);
                if ($rows === []) {
                    break;
                }
                $after = (int) $rows[array_key_last($rows)]['id'];
                yield array_map(static fn (array $row): array => ['type' => $type, 'id' => (int) $row['id']] + FeatureTranslation::source($type, $row), $rows);
            } while (count($rows) === self::READ_BLOCK);
        }
    }

    /** @return array<string, mixed>|null */
    private function loadRow(string $type, int $id): ?array
    {
        if (!isset(self::TYPES[$type]) || $id <= 0) {
            return null;
        }
        $table = $this->prefix . self::TYPES[$type];
        $row = $this->db->execute('SELECT ' . self::columns($type) . " FROM {$table} WHERE id = ?", [$id])->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? ['type' => $type, 'id' => (int) $row['id']] + FeatureTranslation::source($type, $row) : null;
    }

    private static function columns(string $type): string
    {
        return match (true) {
            TranslationRepository::isTableOnly($type) => implode(', ', FeatureTranslation::sourceColumns($type)),
            $type === 'page' => "id, title, content, excerpt, '' AS excerpt_en, title_en, content_en, status, updated_at",
            default => 'id, title, content, excerpt, excerpt_en, title_en, content_en, status, updated_at',
        };
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private function syncRecords(array $rows): array
    {
        $records = [];
        $ids = [];
        foreach ($rows as $row) {
            $ids[(string) $row['type']][] = (int) $row['id'];
        }
        foreach ($ids as $type => $typeIds) {
            foreach (array_chunk($typeIds, 500) as $chunk) {
                foreach ($this->db->execute(
                    "SELECT * FROM {$this->prefix}translation_sync WHERE content_type = ? AND content_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')',
                    [$type, ...$chunk]
                )->fetchAll(\PDO::FETCH_ASSOC) as $record) {
                    $records[$record['content_type'] . ':' . (int) $record['content_id'] . ':' . $record['locale']] = $record;
                }
            }
        }

        // Weitere Sprachen führen Quelle und Stand in content_translations selbst.
        foreach ($ids as $type => $typeIds) {
            foreach (TranslationRepository::getInstance()->states($type, $typeIds) as $state) {
                $records[$type . ':' . (int) $state['entity_id'] . ':' . $state['locale']] = [
                    'source_hash' => (string) $state['source_version'],
                    'synced_at' => (string) $state['updated_at'],
                    'method' => (string) $state['method'],
                    'publication' => (string) $state['status'],
                ];
            }
        }

        return $records;
    }

    /**
     * Vorhandene Übersetzungen ohne Abgleich gelten ab Einführung des Übersetzungsstatus als aktuell. Ein gleichzeitig
     * gespeicherter Abgleich gewinnt (INSERT IGNORE).
     *
     * @param list<array<string, mixed>>          $rows
     * @param list<string>                        $locales
     * @param array<string, array<string, mixed>> $records
     * @return array<string, array<string, mixed>> Abgleiche samt neu angelegten
     */
    private function baselineUntracked(array $rows, array $locales, array $records): array
    {
        $now = date('Y-m-d H:i:s');
        $params = [];
        foreach ($rows as $row) {
            foreach (array_intersect($locales, self::COLUMN_LOCALES) as $locale) {
                $key = $row['type'] . ':' . $row['id'] . ':' . $locale;
                if (!isset($records[$key]) && $this->hasTranslation($row, $locale)) {
                    $hash = self::sourceHash($row);
                    $records[$key] = ['source_hash' => $hash, 'synced_at' => $now, 'method' => 'baseline'];
                    array_push($params, $row['type'], $row['id'], $locale, $hash, self::targetHash($row, $locale), 'baseline', null, $now);
                }
            }
        }
        if ($params !== []) {
            try {
                $this->db->execute(
                    "INSERT IGNORE INTO {$this->prefix}translation_sync (content_type, content_id, locale, source_hash, target_hash, method, synced_by, synced_at) VALUES "
                        . implode(', ', array_fill(0, intdiv(count($params), 8), '(?, ?, ?, ?, ?, ?, ?, ?)')),
                    $params
                );
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('translations')->warning('Übersetzungsabgleich konnte nicht gespeichert werden.', ['exception' => $e->getMessage()]);
            }
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $record
     */
    private function statusFor(array $row, string $locale, ?array $record): string
    {
        if (TranslationRepository::storesLocale((string) $row['type'], $locale) ? $record === null : !$this->hasTranslation($row, $locale)) {
            return 'missing';
        }
        if ($record === null) {
            return 'current';
        }

        return self::matchesSource((string) $record['source_hash'], $row) ? 'current' : 'outdated';
    }

    /** @param array<string, mixed> $row */
    private function hasTranslation(array $row, string $locale): bool
    {
        if ($locale !== 'en') {
            return false;
        }

        return trim((string) ($row['title_en'] ?? '')) !== '' || self::hasBody((string) ($row['content_en'] ?? ''));
    }

    public static function hasBody(string $content): bool
    {
        $content = trim($content);
        if ($content === '') {
            return false;
        }
        $decoded = json_decode($content, true);

        return !is_array($decoded) || !empty($decoded['blocks']);
    }

    /** @param array<string, mixed> $row */
    public static function sourceHash(array $row): string
    {
        return self::hash($row, '');
    }

    /**
     * Gehört ein gespeicherter Fingerabdruck zum heutigen deutschen Text? Bis 4.4 zählten Kennungen in Spalten und anderen verschachtelten
     * Blöcken mit; solche Werte gelten weiter, sonst stünde nach dem Update jede Übersetzung eines solchen Inhalts als veraltet da.
     *
     * @param array<string, mixed> $row
     */
    public static function matchesSource(string $stored, array $row): bool
    {
        return hash_equals(self::sourceHash($row), $stored) || hash_equals(self::hash($row, '', true), $stored);
    }

    /** @param array<string, mixed> $row */
    public static function targetHash(array $row, string $locale = 'en'): string
    {
        return self::hash($row, '_' . $locale);
    }

    /** @param array<string, mixed> $row @param bool $nestedIds wie bis 4.4: nur Kennungen der obersten Ebene weglassen */
    private static function hash(array $row, string $suffix, bool $nestedIds = false): string
    {
        return sha1(trim((string) ($row['title' . $suffix] ?? '')) . "\0" . self::normalizeContent((string) ($row['content' . $suffix] ?? ''), $nestedIds) . "\0" . trim((string) ($row['excerpt' . $suffix] ?? '')));
    }

    /** Editor.js-JSON ohne Zeitstempel, Versionsangabe und Block-Kennungen vergleichen (nur die Blöcke zählen). */
    private static function normalizeContent(string $content, bool $nestedIds): string
    {
        $decoded = json_decode($content, true);
        if (is_array($decoded) && isset($decoded['blocks']) && is_array($decoded['blocks'])) {
            $blocks = $nestedIds
                ? array_map(static fn (mixed $block): mixed => is_array($block) ? array_diff_key($block, ['id' => 1]) : $block, $decoded['blocks'])
                : EditorJsBlockIdentity::strip($decoded['blocks']);

            return (string) json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return trim($content);
    }

    /** @param array<string, mixed> $row */
    private function store(string $type, int $id, string $locale, array $row, ?int $userId, string $method): bool
    {
        try {
            $this->db->execute(
                "INSERT INTO {$this->prefix}translation_sync (content_type, content_id, locale, source_hash, target_hash, method, synced_by, synced_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE source_hash = VALUES(source_hash), target_hash = VALUES(target_hash), method = VALUES(method),
                    synced_by = VALUES(synced_by), synced_at = VALUES(synced_at)",
                [$type, $id, $locale, self::sourceHash($row), self::targetHash($row, $locale), $method, $userId !== null && $userId > 0 ? $userId : null, date('Y-m-d H:i:s')]
            );

            return true;
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('translations')->warning('Übersetzungsabgleich konnte nicht gespeichert werden.', ['exception' => $e->getMessage()]);

            return false;
        }
    }
}
