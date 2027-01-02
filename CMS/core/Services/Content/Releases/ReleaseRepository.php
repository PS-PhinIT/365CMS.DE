<?php
/**
 * Ablage der Release-Pakete und ihrer Einträge (4.5.1). Prüft keine Rechte; das tut ReleaseService.
 *
 * `open_key` ist belegt, solange der Eintrag zu einem offenen Paket gehört. Der eindeutige Schlüssel sorgt dafür, dass ein Inhalt in
 * höchstens einem offenen Paket steht, auch bei zwei gleichzeitigen Anfragen.
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

use CMS\Database;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\ContentWorkflow;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type ReleaseItem array{id: int, release_id: int, type: string, content_id: int, locale: string, action: string, planned_version: string, before: array<string, mixed>, after_version: string, announced_at: string}
 */
final class ReleaseRepository
{
    public const PUBLISH = 'publish';
    public const UNPUBLISH = 'unpublish';

    public const DRAFT = 'draft';
    public const SCHEDULED = 'scheduled';
    public const PUBLISHED = 'published';
    public const FAILED = 'failed';
    public const REVERTED = 'reverted';

    /** Zustände, in denen ein Lauf beginnen darf. */
    public const OPEN = [self::DRAFT, self::SCHEDULED];
    public const STATUSES = [self::DRAFT, self::SCHEDULED, self::PUBLISHED, self::FAILED, self::REVERTED];

    private readonly string $releases;
    private readonly string $items;

    public function __construct(private readonly Database $db)
    {
        $this->releases = $db->getPrefix() . 'content_releases';
        $this->items = $db->getPrefix() . 'content_release_items';
    }

    // ── Pakete ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $lock = false): ?array
    {
        $row = $this->db->execute("SELECT * FROM {$this->releases} WHERE id = ?" . ($lock ? ' FOR UPDATE' : ''), [$id])->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? ['id' => (int) $row['id'], 'attempts' => (int) $row['attempts'], 'announce_attempts' => (int) $row['announce_attempts'],
            'published_by' => (int) $row['published_by'], 'scheduled_by' => (int) $row['scheduled_by'], 'reverted_by' => (int) $row['reverted_by'], 'created_by' => (int) $row['created_by']] + $row : null;
    }

    public function create(string $title, string $description, int $userId): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->execute(
            "INSERT INTO {$this->releases} (title, description, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)",
            [$title, $description !== '' ? $description : null, self::DRAFT, $userId > 0 ? $userId : null, $now, $now]
        );

        return (int) $this->db->getPdo()->lastInsertId();
    }

    /**
     * Angaben ändern, nur solange das Paket in einem der genannten Zustände ist.
     *
     * @param array<string, mixed> $values Spalte => Wert, Spalten aus dem Code
     * @param list<string> $while
     */
    public function update(int $id, array $values, array $while = self::STATUSES): bool
    {
        $values += ['updated_at' => date('Y-m-d H:i:s')];
        $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values)));

        return $this->db->execute("UPDATE {$this->releases} SET {$set} WHERE id = ? AND status IN (" . self::marks($while) . ')', [...array_values($values), $id, ...$while])->rowCount() > 0;
    }

    /** Lauf zählen. @return bool false, wenn inzwischen ein anderer Lauf fertig ist */
    public function countAttempt(int $id): bool
    {
        return $this->db->execute("UPDATE {$this->releases} SET attempts = attempts + 1 WHERE id = ? AND status IN (" . self::marks(self::OPEN) . ')', [$id, ...self::OPEN])->rowCount() > 0;
    }

    /** Nacharbeit zählen. @return bool false, wenn sie schon so oft lief */
    public function countAnnouncement(int $id, int $limit): bool
    {
        return $this->db->execute(
            "UPDATE {$this->releases} SET announce_attempts = announce_attempts + 1 WHERE id = ? AND status IN (?, ?) AND announce_attempts < ?",
            [$id, self::PUBLISHED, self::REVERTED, $limit]
        )->rowCount() > 0;
    }

    /**
     * Geplante Pakete, deren Zeitpunkt erreicht ist, älteste zuerst.
     *
     * @return list<int>
     */
    public function due(int $limit, int $now): array
    {
        // Endet die Sommerzeit, gibt es eine Stunde zweimal. Der Text allein sagt dann nicht, welche gemeint ist; `isDue()` rechnet nach.
        $rows = $this->db->execute(
            "SELECT id, scheduled_at FROM {$this->releases} WHERE status = ? AND scheduled_at <= ? ORDER BY scheduled_at, id LIMIT " . $limit,
            [self::SCHEDULED, date('Y-m-d H:i:s', $now + 3600)]
        )->fetchAll(\PDO::FETCH_ASSOC);

        return array_values(array_map(static fn (array $row): int => (int) $row['id'], array_filter($rows, static fn (array $row): bool => self::isDue($row, $now))));
    }

    /** @param array<string, mixed> $release */
    public static function isDue(array $release, int $now): bool
    {
        $at = strtotime((string) ($release['scheduled_at'] ?? ''));

        return $at !== false && $at <= $now;
    }

    /**
     * Geplante Pakete eines Zeitraums für den Redaktionskalender.
     *
     * @return list<array{id: int, title: string, scheduled_at: string}>
     */
    public function scheduledBetween(string $from, string $until, int $limit): array
    {
        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'scheduled_at' => (string) $row['scheduled_at']], $this->db->execute(
            "SELECT id, title, scheduled_at FROM {$this->releases} WHERE status = ? AND scheduled_at >= ? AND scheduled_at < ? ORDER BY scheduled_at, id LIMIT " . $limit,
            [self::SCHEDULED, $from, $until]
        )->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function delete(int $id): void
    {
        $this->db->execute("DELETE FROM {$this->items} WHERE release_id = ?", [$id]);
        $this->db->execute("DELETE FROM {$this->releases} WHERE id = ?", [$id]);
    }

    /**
     * Seite der Übersicht, neueste zuerst.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function page(string $status, int $page, int $perPage = 25): array
    {
        [$where, $values] = $status !== '' ? [' WHERE r.status = ?', [$status]] : ['', []];
        $total = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->releases} r{$where}", $values);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $rows = $total === 0 ? [] : $this->db->execute(
            "SELECT r.id, r.title, r.status, r.scheduled_at, r.published_at, r.reverted_at, r.updated_at, r.last_error,
                    (SELECT COUNT(*) FROM {$this->items} i WHERE i.release_id = r.id) AS items,
                    COALESCE(NULLIF(u.display_name, ''), u.username, '') AS creator
             FROM {$this->releases} r LEFT JOIN {$this->db->getPrefix()}users u ON u.id = r.created_by{$where}
             ORDER BY r.updated_at DESC, r.id DESC LIMIT " . $perPage . ' OFFSET ' . (($page - 1) * $perPage),
            $values
        )->fetchAll(\PDO::FETCH_ASSOC);

        return ['items' => array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'items' => (int) $row['items']] + $row, $rows), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return array<string, int> Zustand => Zahl der Pakete */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->db->execute("SELECT status, COUNT(*) AS n FROM {$this->releases} GROUP BY status")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    /** Pakete, in die sich noch etwas aufnehmen lässt. @return array<int, string> Nummer => Name */
    public function drafts(): array
    {
        $titles = [];
        foreach ($this->db->execute("SELECT id, title FROM {$this->releases} WHERE status = ? ORDER BY updated_at DESC, id DESC LIMIT 200", [self::DRAFT])->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $titles[(int) $row['id']] = (string) $row['title'];
        }

        return $titles;
    }

    /** Veröffentlichte und zurückgenommene Pakete, deren Folgeaktionen noch nicht fertig sind. @return list<int> */
    public function unannounced(int $limit, int $attempts): array
    {
        return $this->unfinished('r.announce_attempts < ?', $limit, $attempts);
    }

    /** Pakete, deren Nacharbeit nach `$attempts` Versuchen aufgehört hat. @return list<int> */
    public function givenUp(int $limit, int $attempts): array
    {
        return $this->unfinished('r.announce_attempts = ?', $limit, $attempts);
    }

    /** @return list<int> */
    private function unfinished(string $condition, int $limit, int $attempts): array
    {
        return array_map(intval(...), $this->db->get_col(
            "SELECT DISTINCT r.id FROM {$this->releases} r INNER JOIN {$this->items} i ON i.release_id = r.id
             WHERE r.status IN (?, ?) AND {$condition} AND i.announced_at IS NULL ORDER BY r.id LIMIT " . $limit,
            [self::PUBLISHED, self::REVERTED, $attempts]
        ) ?: []);
    }

    // ── Einträge ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<ReleaseItem> in der Reihenfolge, in der sie geschrieben werden */
    public function items(int $releaseId): array
    {
        return $this->itemsOf([$releaseId]);
    }

    /** Einträge mehrerer Pakete in einer Abfrage. @param list<int> $releaseIds @return list<ReleaseItem> */
    public function itemsOf(array $releaseIds): array
    {
        return $releaseIds === [] ? [] : array_map(static function (array $row): array {
            $before = json_decode((string) ($row['before_json'] ?? ''), true);

            return [
                'id' => (int) $row['id'], 'release_id' => (int) $row['release_id'], 'type' => (string) $row['content_type'], 'content_id' => (int) $row['content_id'],
                'locale' => (string) $row['locale'], 'action' => (string) $row['action'], 'planned_version' => (string) $row['planned_version'],
                'before' => is_array($before) ? $before : [], 'after_version' => (string) $row['after_version'], 'announced_at' => (string) $row['announced_at'],
            ];
        }, $this->db->execute("SELECT * FROM {$this->items} WHERE release_id IN (" . self::marks($releaseIds) . ") ORDER BY sort_order, id", $releaseIds)->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function count(int $releaseId): int
    {
        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->items} WHERE release_id = ?", [$releaseId]);
    }

    /** @return bool false, wenn der Inhalt schon in einem offenen Paket steht */
    public function add(int $releaseId, string $type, int $id, string $locale, string $action, int $position): bool
    {
        // ON DUPLICATE KEY statt IGNORE: IGNORE verschluckt auch andere Fehler.
        return $this->db->execute(
            "INSERT INTO {$this->items} (release_id, content_type, content_id, locale, action, sort_order, open_key) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = {$this->items}.id",
            [$releaseId, $type, $id, $locale, $action, $position, CollaborationData::openKey($type, $id, $locale)]
        )->rowCount() === 1;
    }

    /** @param list<int> $itemIds @return int entfernte Einträge */
    public function remove(int $releaseId, array $itemIds): int
    {
        return $itemIds === [] ? 0 : $this->db->execute("DELETE FROM {$this->items} WHERE release_id = ? AND id IN (" . self::marks($itemIds) . ')', [$releaseId, ...$itemIds])->rowCount();
    }

    /** Stand davor und danach festhalten und den Inhalt für das nächste Paket freigeben. @param array<string, mixed> $before */
    public function written(int $itemId, array $before, string $version): void
    {
        $this->db->execute(
            "UPDATE {$this->items} SET before_json = ?, after_version = ?, announced_at = NULL, open_key = NULL WHERE id = ?",
            [json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $version, $itemId]
        );
    }

    public function announced(int $itemId): void
    {
        $this->db->execute("UPDATE {$this->items} SET announced_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), $itemId]);
    }

    /** Der frühere Stand wird nicht mehr gebraucht. */
    public function forgetBefore(int $itemId): void
    {
        $this->db->execute("UPDATE {$this->items} SET before_json = NULL WHERE id = ?", [$itemId]);
    }

    /** Ohne Termin gibt es auch keinen gesehenen Stand mehr. */
    public function unplan(int $releaseId): void
    {
        $this->db->execute("UPDATE {$this->items} SET planned_version = '' WHERE release_id = ?", [$releaseId]);
    }

    /** Stand, den die Redaktion beim Planen gesehen hat. */
    public function planned(int $itemId, string $version): void
    {
        $this->db->execute("UPDATE {$this->items} SET planned_version = ? WHERE id = ?", [$version, $itemId]);
    }

    /**
     * Vorgang, der nur Verweise auf Dateien umschreibt, etwa die Umwandlung nach WebP: Was vorher unverändert war, gilt danach weiter als
     * unverändert. Ein veröffentlichtes Paket lässt sich weiter zurücknehmen, ein geplantes erscheint weiter zum Termin.
     *
     * @template T
     * @param \Closure(): T $work
     * @param \Closure(): ?list<array{0: string, 1: int}> $contents betroffene Inhalte als Art (wie in `content_drafts`) und ID; null: alle
     * @return T
     */
    public function keepDuring(\Closure $work, \Closure $contents): mixed
    {
        $affected = $contents();
        $unchanged = [];
        foreach ($affected === [] ? [] : $this->db->execute(
            "SELECT i.id, i.content_type, i.content_id, i.locale, i.after_version, i.planned_version, r.status FROM {$this->items} i INNER JOIN {$this->releases} r ON r.id = i.release_id
             WHERE (r.status = ? AND i.before_json IS NOT NULL AND i.after_version <> '') OR (r.status = ? AND i.planned_version <> '')",
            [self::PUBLISHED, self::SCHEDULED]
        )->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!ContentWorkflow::isSupportedType((string) $row['content_type'])
                || ($affected !== null && !in_array([ContentWorkflow::draftEntity((string) $row['content_type']), (int) $row['content_id']], $affected, true))) {
                continue;
            }
            $content = AbstractReleasable::of($this->db, (string) $row['content_type'], (int) $row['content_id'], (string) $row['locale']);
            $column = $row['status'] === self::SCHEDULED ? 'planned_version' : 'after_version';
            $version = static fn (): string => $column === 'planned_version' ? $content->targetVersion($content->row() ?? []) : $content->version();
            if ($version() === (string) $row[$column]) {
                $unchanged[] = [(int) $row['id'], $column, (string) $row[$column], $version];
            }
        }
        try {
            return $work();
        } finally {
            foreach ($unchanged as [$id, $column, $before, $version]) {
                $now = $version();
                if ($now !== $before) {
                    $this->db->execute("UPDATE {$this->items} SET {$column} = ? WHERE id = ? AND {$column} = ?", [$now, $id, $before]);
                }
            }
        }
    }

    /** Alle Inhalte des Pakets freigeben: Sie lassen sich wieder einzeln veröffentlichen oder in ein anderes Paket aufnehmen. */
    public function releaseKeys(int $releaseId): void
    {
        $this->db->execute("UPDATE {$this->items} SET open_key = NULL WHERE release_id = ?", [$releaseId]);
    }

    /** Inhalte wieder an das Paket binden. Steht einer inzwischen in einem anderen, wirft der eindeutige Schlüssel. */
    public function claimKeys(int $releaseId): void
    {
        foreach ($this->items($releaseId) as $item) {
            $this->db->execute("UPDATE {$this->items} SET open_key = ? WHERE id = ?", [CollaborationData::openKey($item['type'], $item['content_id'], $item['locale']), $item['id']]);
        }
    }

    /**
     * Offene Pakete zu Inhalten eines Typs, in einer Abfrage.
     *
     * @param list<int> $ids
     * @return array<int, array{id: int, title: string, status: string}> Inhaltsnummer => Paket
     */
    public function openFor(string $type, array $ids, string $locale = ''): array
    {
        $keys = [];
        foreach (array_unique($ids) as $id) {
            $keys[CollaborationData::openKey($type, $id, $locale)] = $id;
        }
        $found = [];
        foreach ($keys === [] ? [] : $this->db->execute(
            "SELECT i.open_key, r.id, r.title, r.status FROM {$this->items} i INNER JOIN {$this->releases} r ON r.id = i.release_id WHERE i.open_key IN (" . self::marks($keys) . ')',
            array_keys($keys)
        )->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $found[$keys[$row['open_key']]] = ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'status' => (string) $row['status']];
        }

        return $found;
    }

    /**
     * Titel der Inhalte für die Ansicht, je Typ eine Abfrage.
     *
     * @param list<ReleaseItem> $items
     * @param RightsActor|null $viewer Was dieses Konto nicht ansehen darf, fehlt (4.6.1)
     * @return array<int, string> Eintrag => Titel
     */
    public function titles(array $items, ?RightsActor $viewer = null): array
    {
        $byType = $titles = [];
        foreach ($items as $item) {
            $byType[$item['type']][$item['content_id']][] = $item['id'];
        }
        foreach ($byType as $type => $contents) {
            if (!ContentWorkflow::isSupportedType((string) $type)) {
                continue;
            }
            [$table, $scope] = ContentWorkflow::source((string) $type);
            $area = $viewer !== null ? RightsScope::forType($viewer, ContentRights::VIEW, (string) $type) : null;
            foreach ($this->db->execute("SELECT id, title FROM {$this->db->getPrefix()}{$table} WHERE id IN (" . self::marks($contents) . "){$scope}" . ($area !== null ? ' AND ' . $area->sql : ''), [...array_keys($contents), ...($area->params ?? [])])->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $titles += array_fill_keys($contents[(int) $row['id']], (string) $row['title']);
            }
        }

        return $titles;
    }

    /** @param array<array-key, mixed> $values */
    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
