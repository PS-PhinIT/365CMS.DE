<?php
/**
 * Datenzugriff der GitHub-Verbindungen (4.5.3): `downloads_sources`, `downloads_source_items`, `downloads_source_releases`,
 * `downloads_source_runs`. Alle Werte sind gebunden; Spaltennamen kommen nur aus dem Code. Fehler lösen Ausnahmen aus.
 *
 * Sperren immer in dieser Reihenfolge: Zuordnung, Download, Versionen ({@see lockEntry()}). Abgleich und Editor nutzen dieselbe Methode.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 *
 * @phpstan-type Source array{id: int, category_id: int|null, repo_id: int, name: string, branch: string, follow_default: bool, sub_path: string, target_hash: string, kind: string, settings: array<string, mixed>, sync_interval: string, status: string, status_reason: string, commit_sha: string, tree_sha: string, commit_date: string, info: array<string, mixed>, next_run_at: string, last_run_at: string, last_success_at: string, error_count: int, created_by: int|null, publish_confirmed_by: int|null, created_at: string, updated_at: string}
 * @phpstan-type Item array{id: int, source_id: int|null, download_id: int|null, version_id: int|null, repo_id: int, repo_name: string, kind: string, path: string, target_hash: string, object_sha: string, readme_sha: string, state: string, previous_status: string, written: array<string, mixed>, missing_since: string, created_at: string, updated_at: string}
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Database;
use CMS\Json;

if (!defined('ABSPATH')) {
    exit;
}

final class SourceRepository
{
    public const SOURCES = 'downloads_sources';
    public const ITEMS = 'downloads_source_items';
    public const RELEASES = 'downloads_source_releases';
    public const RUNS = 'downloads_source_runs';

    /** Autoload-Option: Auf dieser Website gab es schon eine Verbindung. Vorher fragt die Website keine Herkunft ab. */
    public const USED_OPTION = 'downloads_sources_used';

    /** Zeichen in `path` und `sub_path`. Solche Links sind längst zu lang (500 Zeichen), die Ziele also nicht wählbar. */
    private const MAX_PATH = 1000;

    public const SEEN = 'seen';
    public const FRESH = 'new';
    public const LINKED = 'linked';
    public const ARCHIVED = 'archived';
    public const DETACHED = 'detached';
    public const IGNORED = 'ignored';
    public const REMOVED = 'removed';

    private readonly Database $db;
    private readonly string $prefix;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    public function db(): Database
    {
        return $this->db;
    }

    /** Die Tabellen fehlen, solange das Datenbank-Update aussteht. */
    public function isAvailable(): bool
    {
        try {
            return $this->db->tableExists($this->prefix . self::SOURCES) && $this->db->tableExists($this->prefix . self::ITEMS)
                && $this->db->tableExists($this->prefix . self::RELEASES) && $this->db->tableExists($this->prefix . self::RUNS);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Gab es auf dieser Website schon eine Verbindung? */
    public static function isUsed(): bool
    {
        return function_exists('get_option') && (string) get_option(self::USED_OPTION, '') === '1';
    }

    public static function markUsed(): void
    {
        if (!self::isUsed()) {
            update_option(self::USED_OPTION, '1');
        }
    }

    /** Ziel einer Zuordnung; unterscheidet Groß- und Kleinschreibung. */
    public static function targetHash(int $repoId, string $branch, string $kind, string $path): string
    {
        return hash('sha256', $repoId . "\0" . $branch . "\0" . $kind . "\0" . $path);
    }

    /** Lässt sich der Pfad ungekürzt merken? Ein gekürzter gälte im nächsten Lauf als verschwunden und neu. */
    public static function fits(string $path): bool
    {
        return mb_strlen($path, 'UTF-8') <= self::MAX_PATH;
    }

    // ── Verbindungen ───────────────────────────────────────────────────────

    /** @return Source|null */
    public function find(int $id): ?array
    {
        $row = $id > 0 ? $this->one('SELECT * FROM ' . $this->table(self::SOURCES) . ' WHERE id = ?', [$id]) : null;

        return $row !== null ? self::hydrateSource($row) : null;
    }

    /**
     * @param int|null $categoryId null = alle
     * @return list<Source>
     */
    public function all(?int $categoryId = null): array
    {
        return array_map([self::class, 'hydrateSource'], $this->rows('SELECT * FROM ' . $this->table(self::SOURCES)
            . ($categoryId !== null ? ' WHERE category_id = ?' : '') . ' ORDER BY owner, repo, sub_path, id', $categoryId !== null ? [$categoryId] : []));
    }

    /** Gibt es dieselbe Adresse in dieser Kategorie schon? Der eindeutige Schlüssel greift ohne Kategorie nicht. */
    public function findByTarget(?int $categoryId, string $targetHash, int $exceptId = 0): ?int
    {
        $id = (int) $this->db->get_var('SELECT id FROM ' . $this->table(self::SOURCES) . ' WHERE target_hash = ? AND category_id <=> ? AND id <> ? LIMIT 1', [$targetHash, $categoryId, $exceptId]);

        return $id > 0 ? $id : null;
    }

    /** @return list<int> fällige Verbindungen, die am längsten wartende zuerst */
    public function due(string $now, int $limit = 50): array
    {
        return array_map('intval', $this->db->get_col('SELECT id FROM ' . $this->table(self::SOURCES)
            . " WHERE status <> 'paused' AND sync_interval <> 'off' AND next_run_at IS NOT NULL AND next_run_at <= ? ORDER BY (last_run_at IS NOT NULL), last_run_at, id LIMIT " . $limit, [$now]));
    }

    /** @param array<string, mixed> $data Spalten; `settings`, `info` als Liste */
    public function insertSource(array $data): int
    {
        return $this->insert(self::SOURCES, self::sourceColumns($data));
    }

    /** @param array<string, mixed> $data */
    public function updateSource(int $id, array $data): void
    {
        $this->update(self::SOURCES, self::sourceColumns($data) + ['updated_at' => self::now()], ['id' => $id]);
    }

    /**
     * Ergebnis eines Laufs. Wurde die Verbindung währenddessen angehalten, bleibt sie es.
     *
     * @param array<string, mixed> $data
     */
    public function finishSource(int $id, string $status, string $reason, array $data): void
    {
        $this->updateSource($id, $data);
        $this->db->execute('UPDATE ' . $this->table(self::SOURCES) . " SET status = ?, status_reason = ? WHERE id = ? AND status <> 'paused'", [$status, $reason, $id]);
        $this->db->execute('UPDATE ' . $this->table(self::SOURCES) . " SET next_run_at = NULL WHERE id = ? AND status = 'paused'", [$id]);
    }

    public function deleteSource(int $id): void
    {
        $this->db->execute('DELETE FROM ' . $this->table(self::SOURCES) . ' WHERE id = ?', [$id]);
    }

    /** @param array<string, mixed> $data */
    private static function sourceColumns(array $data): array
    {
        foreach (['settings' => 'settings_json', 'info' => 'repo_json'] as $field => $column) {
            if (array_key_exists($field, $data)) {
                $data[$column] = self::json($data[$field]);
                unset($data[$field]);
            }
        }

        return $data;
    }

    // ── Zuordnungen ────────────────────────────────────────────────────────

    /** @return list<Item> */
    public function items(int $sourceId): array
    {
        return array_map([self::class, 'hydrateItem'], $this->rows('SELECT * FROM ' . $this->table(self::ITEMS) . ' WHERE source_id = ? ORDER BY id', [$sourceId]));
    }

    /** @return Item|null */
    public function item(int $id): ?array
    {
        $row = $id > 0 ? $this->one('SELECT * FROM ' . $this->table(self::ITEMS) . ' WHERE id = ?', [$id]) : null;

        return $row !== null ? self::hydrateItem($row) : null;
    }

    /** @return Item|null */
    public function itemByDownload(int $downloadId): ?array
    {
        $row = $downloadId > 0 ? $this->one('SELECT * FROM ' . $this->table(self::ITEMS) . ' WHERE download_id = ?', [$downloadId]) : null;

        return $row !== null ? self::hydrateItem($row) : null;
    }

    /** @return Item|null */
    public function itemByTarget(int $sourceId, string $targetHash): ?array
    {
        $row = $this->one('SELECT * FROM ' . $this->table(self::ITEMS) . ' WHERE source_id = ? AND target_hash = ?', [$sourceId, $targetHash]);

        return $row !== null ? self::hydrateItem($row) : null;
    }

    /**
     * Zuordnungen je Verbindung und Zustand
     *
     * @return array<int, array<string, int>>
     */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->rows('SELECT source_id, state, COUNT(*) AS total, SUM(missing_since IS NOT NULL) AS missing FROM ' . $this->table(self::ITEMS) . ' WHERE source_id IS NOT NULL GROUP BY source_id, state') as $row) {
            $id = (int) $row['source_id'];
            $counts[$id][(string) $row['state']] = (int) $row['total'];
            $counts[$id]['missing'] = ($counts[$id]['missing'] ?? 0) + ($row['state'] === self::LINKED ? (int) $row['missing'] : 0);
        }

        return $counts;
    }

    /** @param array<string, mixed> $data `written` als Liste */
    public function insertItem(array $data): int
    {
        return $this->insert(self::ITEMS, self::writtenColumn($data) + ['created_at' => self::now(), 'updated_at' => self::now()]);
    }

    /**
     * Viele Ziele auf einmal, ohne Download. Vorhandene bleiben.
     *
     * @param list<array{kind: string, path: string, sha: string}> $targets
     */
    public function insertTargets(int $sourceId, int $repoId, string $repoName, string $branch, array $targets, string $state): void
    {
        foreach (array_chunk($targets, 200) as $chunk) {
            $params = [];
            foreach ($chunk as $target) {
                array_push($params, $sourceId, $repoId, $repoName, $target['kind'], $target['path'], self::targetHash($repoId, $branch, $target['kind'], $target['path']), $target['sha'], $state, self::now(), self::now());
            }
            $this->db->execute('INSERT IGNORE INTO ' . $this->table(self::ITEMS) . ' (source_id, repo_id, repo_name, kind, path, target_hash, object_sha, state, created_at, updated_at) VALUES '
                . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')), $params);
        }
    }

    /** @param array<string, mixed> $data */
    public function updateItem(int $id, array $data): void
    {
        if ($data !== []) {
            $this->update(self::ITEMS, self::writtenColumn($data) + ['updated_at' => self::now()], ['id' => $id]);
        }
    }

    /** @param list<int> $ids */
    public function deleteItems(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->execute('DELETE FROM ' . $this->table(self::ITEMS) . ' WHERE download_id IS NULL AND id IN (' . self::marks($chunk) . ')', $chunk);
        }
    }

    /** Ein neuer Branch gehört zum Ziel: Alle Zuordnungen ziehen samt Zustand um. */
    public function rebranch(int $sourceId, int $repoId, string $branch): void
    {
        foreach ($this->rows('SELECT id, kind, path FROM ' . $this->table(self::ITEMS) . ' WHERE source_id = ?', [$sourceId]) as $row) {
            $this->db->execute('UPDATE ' . $this->table(self::ITEMS) . ' SET target_hash = ? WHERE id = ?', [self::targetHash($repoId, $branch, (string) $row['kind'], (string) $row['path']), (int) $row['id']]);
        }
    }

    /** Ohne Download heißt: vom Betreiber endgültig gelöscht, auch wenn der Hook `download_deleted` nicht lief. */
    public function settleDeleted(): void
    {
        $this->db->execute('UPDATE ' . $this->table(self::ITEMS) . " SET state = ?, version_id = NULL, missing_since = NULL WHERE download_id IS NULL AND source_id IS NOT NULL AND state IN ('linked', 'archived', 'detached')", [self::REMOVED]);
        $this->db->execute('DELETE FROM ' . $this->table(self::ITEMS) . ' WHERE download_id IS NULL AND source_id IS NULL');
    }

    /** Verbindung wird gelöscht: Nur Zuordnungen mit Download bleiben, ohne Abgleich. */
    public function detachAll(int $sourceId): void
    {
        $this->db->execute('DELETE FROM ' . $this->table(self::ITEMS) . ' WHERE source_id = ? AND download_id IS NULL', [$sourceId]);
        $this->db->execute('UPDATE ' . $this->table(self::ITEMS) . ' SET state = ?, source_id = NULL, missing_since = NULL, updated_at = ? WHERE source_id = ?', [self::DETACHED, self::now(), $sourceId]);
    }

    /**
     * Zuordnungen anderer Verbindungen oder ohne Verbindung zu diesen Zielen
     *
     * @param list<string> $hashes
     * @return array<string, Item> Ziel => Zuordnung mit Download, die eigene Verbindung zuerst
     */
    public function itemsByTargets(array $hashes, int $sourceId): array
    {
        $found = [];
        foreach (array_chunk($hashes, 500) as $chunk) {
            foreach ($this->rows('SELECT * FROM ' . $this->table(self::ITEMS) . ' WHERE download_id IS NOT NULL AND target_hash IN (' . self::marks($chunk) . ') ORDER BY (source_id <=> ?) DESC, id', [...$chunk, $sourceId]) as $row) {
                $found[(string) $row['target_hash']] ??= self::hydrateItem($row);
            }
        }

        return $found;
    }

    /**
     * Downloads mit genau diesem externen Link
     *
     * @param list<string> $urls
     * @return array<string, array{download_id: int, version_id: int}>
     */
    public function downloadsByUrl(array $urls): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($urls)), 200) as $chunk) {
            foreach ($this->rows("SELECT id, download_id, external_url FROM {$this->prefix}downloads_versions WHERE external_url IN (" . self::marks($chunk) . ') ORDER BY (current_flag IS NULL), id', $chunk) as $row) {
                // Die Datenbank unterscheidet keine Groß- und Kleinschreibung.
                if (in_array((string) $row['external_url'], $chunk, true)) {
                    $found[(string) $row['external_url']] ??= ['download_id' => (int) $row['download_id'], 'version_id' => (int) $row['id']];
                }
            }
        }

        return $found;
    }

    /**
     * Sperrt den Eintrag eines verbundenen Downloads bis zum Ende der Transaktion. Muss ihre erste Abfrage sein, sonst liest sie einen alten Stand.
     *
     * @return Item|null null = nicht (mehr) verbunden
     */
    public function lockEntry(int $downloadId): ?array
    {
        $row = $this->one('SELECT * FROM ' . $this->table(self::ITEMS) . ' WHERE download_id = ? FOR UPDATE', [$downloadId]);
        $this->rows("SELECT id FROM {$this->prefix}downloads_items WHERE id = ? FOR UPDATE", [$downloadId]);
        $this->rows("SELECT id FROM {$this->prefix}downloads_versions WHERE download_id = ? FOR UPDATE", [$downloadId]);

        return $row !== null ? self::hydrateItem($row) : null;
    }

    // ── Releases ───────────────────────────────────────────────────────────

    /** @return array<int, array{id: int, release_id: int, tag: string, version_id: int|null, state: string, fields: array<string, string>, published_at: string}> Kennung bei GitHub => Zeile */
    public function releases(int $itemId): array
    {
        $releases = [];
        foreach ($this->rows('SELECT * FROM ' . $this->table(self::RELEASES) . ' WHERE item_id = ? ORDER BY published_at, id', [$itemId]) as $row) {
            $written = Json::decodeArray((string) ($row['written_json'] ?? ''), []);
            $releases[(int) $row['release_id']] = ['id' => (int) $row['id'], 'release_id' => (int) $row['release_id'], 'tag' => (string) $row['tag'],
                'version_id' => $row['version_id'] !== null ? (int) $row['version_id'] : null, 'state' => (string) $row['state'],
                'fields' => is_array($written['fields'] ?? null) ? $written['fields'] : [], 'published_at' => (string) ($row['published_at'] ?? '')];
        }

        return $releases;
    }

    /** @param array<string, mixed> $data `fields` als Liste */
    public function saveRelease(int $itemId, int $releaseId, array $data): void
    {
        if (array_key_exists('fields', $data)) {
            $data['written_json'] = self::json(['fields' => $data['fields']]);
            unset($data['fields']);
        }
        $id = (int) $this->db->get_var('SELECT id FROM ' . $this->table(self::RELEASES) . ' WHERE item_id = ? AND release_id = ?', [$itemId, $releaseId]);
        if ($id > 0) {
            $this->update(self::RELEASES, $data, ['id' => $id]);
        } else {
            $this->insert(self::RELEASES, $data + ['item_id' => $itemId, 'release_id' => $releaseId, 'created_at' => self::now()]);
        }
    }

    /** @param list<int> $releaseIds */
    public function deleteReleases(int $itemId, array $releaseIds): void
    {
        foreach ($releaseIds as $releaseId) {
            $this->db->execute('DELETE FROM ' . $this->table(self::RELEASES) . ' WHERE item_id = ? AND release_id = ?', [$itemId, $releaseId]);
        }
    }

    // ── Downloads ──────────────────────────────────────────────────────────

    /**
     * Schreibt einzelne Spalten eines Downloads; nur in der Transaktion nach lockEntry().
     *
     * @param array<string, mixed> $data leer = nur `updated_at`
     */
    public function writeDownload(int $downloadId, array $data): void
    {
        $this->update('downloads_items', $data + ['updated_at' => self::now()], ['id' => $downloadId]);
    }

    /** @param array<string, mixed> $data */
    public function writeVersion(int $versionId, array $data): void
    {
        $this->update('downloads_versions', $data, ['id' => $versionId]);
    }

    /**
     * @param list<int> $downloadIds
     * @return array<int, string> Nummer => Status
     */
    public function statuses(array $downloadIds): array
    {
        $statuses = [];
        foreach (array_chunk($downloadIds, 500) as $chunk) {
            foreach ($this->rows("SELECT id, status FROM {$this->prefix}downloads_items WHERE id IN (" . self::marks($chunk) . ')', $chunk) as $row) {
                $statuses[(int) $row['id']] = (string) $row['status'];
            }
        }

        return $statuses;
    }

    // ── Berichte ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $data */
    public function insertRun(array $data): int
    {
        return $this->insert(self::RUNS, $data);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, int> $counts
     * @param list<array<string, mixed>> $details höchstens 200
     */
    public function finishRun(int $id, array $data, array $counts, array $details): void
    {
        $this->update(self::RUNS, $data + ['counts_json' => self::json($counts), 'details_json' => self::json(array_slice($details, 0, 200))], ['id' => $id]);
    }

    /** @return array<string, mixed>|null */
    public function run(int $id): ?array
    {
        $row = $this->one('SELECT * FROM ' . $this->table(self::RUNS) . ' WHERE id = ?', [$id]);

        return $row !== null ? self::hydrateRun($row) : null;
    }

    /** @return list<array<string, mixed>> neueste zuerst, `details` nur beim Lesen eines Berichts über run() */
    public function runs(int $sourceId, int $limit = 20, int $offset = 0): array
    {
        return array_map([self::class, 'hydrateRun'], $this->rows('SELECT id, source_id, mode, user_id, result, commit_sha, requests, counts_json, started_at, finished_at FROM ' . $this->table(self::RUNS)
            . ' WHERE source_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset), [$sourceId]));
    }

    // ── Website ────────────────────────────────────────────────────────────

    /**
     * Herkunft mehrerer Downloads in einer Abfrage. Ob der heutige Link noch in das Repository führt, prüft leadsTo(); den Zugriff prüft der Aufrufer.
     *
     * @param list<int> $downloadIds
     * @return array<int, array{name: string, url: string, kind: string, path: string, stand: string, state: string}>
     */
    public function origins(array $downloadIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $downloadIds), static fn (int $id): bool => $id > 0));
        if ($ids === [] || !$this->isAvailable()) {
            return [];
        }
        $origins = [];
        foreach ($this->rows('SELECT download_id, repo_name, kind, path, state, written_json FROM ' . $this->table(self::ITEMS) . ' WHERE download_id IN (' . self::marks($ids) . ')', $ids) as $row) {
            $written = Json::decodeArray((string) ($row['written_json'] ?? ''), []);
            $name = (string) $row['repo_name'];
            if (GithubAddress::isName($name)) {
                $origins[(int) $row['download_id']] = ['name' => $name, 'url' => GithubAddress::repositoryUrl($name), 'kind' => (string) $row['kind'], 'path' => (string) $row['path'], 'stand' => (string) ($written['stand'] ?? ''), 'state' => (string) $row['state']];
            }
        }

        return $origins;
    }

    /** Führt der Link in das Repository `besitzer/repository`? */
    public static function leadsTo(string $url, string $name): bool
    {
        $repository = strtolower(GithubAddress::repositoryUrl($name));
        $url = strtolower($url);

        return $url === $repository || str_starts_with($url, $repository . '/');
    }

    /**
     * Versionen, die der Abgleich fortschreibt. Als feste Version taugen sie nicht.
     *
     * @param list<int> $downloadIds
     * @return list<int>
     */
    public function movingVersions(array $downloadIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $downloadIds), static fn (int $id): bool => $id > 0));
        if ($ids === [] || !$this->isAvailable()) {
            return [];
        }

        return array_map('intval', $this->db->get_col('SELECT version_id FROM ' . $this->table(self::ITEMS) . ' WHERE version_id IS NOT NULL AND download_id IN (' . self::marks($ids) . ')', $ids));
    }

    /** @return int|null Nummer der fortgeschriebenen Version eines Downloads */
    public function movingVersion(int $downloadId): ?int
    {
        if (!$this->isAvailable()) {
            return null;
        }
        $id = (int) $this->db->get_var('SELECT version_id FROM ' . $this->table(self::ITEMS) . ' WHERE download_id = ?', [$downloadId]);

        return $id > 0 ? $id : null;
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    public static function now(?int $time = null): string
    {
        return date('Y-m-d H:i:s', $time ?? time());
    }

    /**
     * @param array<string, mixed> $row
     * @return Source
     */
    private static function hydrateSource(array $row): array
    {
        $number = static fn (mixed $value): ?int => $value !== null && (int) $value > 0 ? (int) $value : null;

        return [
            'id' => (int) $row['id'],
            'category_id' => $number($row['category_id']),
            'repo_id' => (int) $row['repo_id'],
            'name' => $row['owner'] . '/' . $row['repo'],
            'branch' => (string) $row['ref_name'],
            'follow_default' => (int) $row['follow_default'] === 1,
            'sub_path' => (string) $row['sub_path'],
            'target_hash' => (string) $row['target_hash'],
            'kind' => (string) $row['kind'],
            'settings' => SourceSettings::normalize(Json::decodeArray((string) ($row['settings_json'] ?? ''), [])),
            'sync_interval' => (string) $row['sync_interval'],
            'status' => (string) $row['status'],
            'status_reason' => (string) $row['status_reason'],
            'commit_sha' => (string) $row['commit_sha'],
            'tree_sha' => (string) $row['tree_sha'],
            'commit_date' => (string) ($row['commit_date'] ?? ''),
            'info' => Json::decodeArray((string) ($row['repo_json'] ?? ''), []),
            'next_run_at' => (string) ($row['next_run_at'] ?? ''),
            'last_run_at' => (string) ($row['last_run_at'] ?? ''),
            'last_success_at' => (string) ($row['last_success_at'] ?? ''),
            'error_count' => (int) $row['error_count'],
            'created_by' => $number($row['created_by']),
            'publish_confirmed_by' => $number($row['publish_confirmed_by']),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return Item
     */
    private static function hydrateItem(array $row): array
    {
        $number = static fn (mixed $value): ?int => $value !== null ? (int) $value : null;
        $written = Json::decodeArray((string) ($row['written_json'] ?? ''), []);

        return [
            'id' => (int) $row['id'],
            'source_id' => $number($row['source_id']),
            'download_id' => $number($row['download_id']),
            'version_id' => $number($row['version_id']),
            'repo_id' => (int) $row['repo_id'],
            'repo_name' => (string) $row['repo_name'],
            'kind' => (string) $row['kind'],
            'path' => (string) $row['path'],
            'target_hash' => (string) $row['target_hash'],
            'object_sha' => (string) $row['object_sha'],
            'readme_sha' => (string) $row['readme_sha'],
            'state' => $row['download_id'] === null && in_array($row['state'], [self::LINKED, self::ARCHIVED, self::DETACHED], true) ? self::REMOVED : (string) $row['state'],
            'previous_status' => (string) ($row['previous_status'] ?? ''),
            'written' => ['fields' => is_array($written['fields'] ?? null) ? $written['fields'] : []] + $written,
            'missing_since' => (string) ($row['missing_since'] ?? ''),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateRun(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'source_id' => (int) $row['source_id'],
            'mode' => (string) $row['mode'],
            'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
            'result' => (string) $row['result'],
            'commit_sha' => (string) $row['commit_sha'],
            'requests' => (int) $row['requests'],
            'counts' => Json::decodeArray((string) ($row['counts_json'] ?? ''), []),
            'details' => Json::decodeArray((string) ($row['details_json'] ?? ''), []),
            'started_at' => (string) $row['started_at'],
            'finished_at' => (string) ($row['finished_at'] ?? ''),
        ];
    }

    private function table(string $name): string
    {
        return $this->prefix . $name;
    }

    /** @param array<string, mixed> $data */
    private function insert(string $table, array $data): int
    {
        $this->db->execute('INSERT INTO ' . $this->table($table) . ' (' . implode(', ', array_keys($data)) . ') VALUES (' . self::marks($data) . ')', array_values($data));

        return (int) $this->db->getPdo()->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, int> $where
     */
    private function update(string $table, array $data, array $where): void
    {
        $this->db->execute('UPDATE ' . $this->table($table) . ' SET ' . implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($data)))
            . ' WHERE ' . implode(' AND ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($where))), [...array_values($data), ...array_values($where)]);
    }

    /** @param array<string, mixed> $data */
    private static function writtenColumn(array $data): array
    {
        if (array_key_exists('written', $data)) {
            $data['written_json'] = self::json($data['written']);
            unset($data['written']);
        }

        return $data;
    }

    /** @param array<mixed> $values */
    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function one(string $sql, array $params): ?array
    {
        $row = $this->db->execute($sql, $params)->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        return array_values($this->db->execute($sql, $params)->fetchAll(\PDO::FETCH_ASSOC));
    }
}
