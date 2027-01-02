<?php
/**
 * Zeilen der Tabellen `content_notes` und `content_note_mentions` (4.5.1). Rechte prüft der Dienst, nicht diese Klasse.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Notes;

use CMS\Database;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\Translation\LocaleRegistry;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentNoteRepository
{
    public const TABLE = 'content_notes';
    public const MENTIONS = 'content_note_mentions';

    private const NAMES = 'a.display_name AS author_display, a.username AS author_username, z.display_name AS assignee_display, z.username AS assignee_username';

    private readonly string $notes;
    private readonly string $mentions;
    private readonly string $users;

    public function __construct(private readonly Database $db)
    {
        $this->notes = $db->getPrefix() . self::TABLE;
        $this->mentions = $db->getPrefix() . self::MENTIONS;
        $this->users = $db->getPrefix() . 'users';
    }

    /** Vor dem Datenbank-Update gibt es keine Notizen. */
    public static function available(Database $db): bool
    {
        return $db->tableExists($db->getPrefix() . self::TABLE) && $db->tableExists($db->getPrefix() . self::MENTIONS);
    }

    public function find(int $id, bool $lock = false): ?object
    {
        return $id > 0 ? $this->db->get_row("SELECT * FROM {$this->notes} WHERE id = ?" . ($lock ? ' FOR UPDATE' : ''), [$id]) : null;
    }

    /**
     * Notizen und Antworten eines Inhalts mit Namen, älteste zuerst.
     *
     * @param list<string> $locales
     * @return list<object>
     */
    public function ofContent(string $type, int $id, array $locales): array
    {
        return $this->db->get_results(
            'SELECT n.*, ' . self::NAMES . " FROM {$this->notes} n LEFT JOIN {$this->users} a ON a.id = n.author_id LEFT JOIN {$this->users} z ON z.id = n.assignee_id
              WHERE n.content_type = ? AND n.content_id = ? AND n.locale IN (" . implode(', ', array_fill(0, count($locales), '?')) . ') ORDER BY n.id',
            [$type, $id, ...$locales]
        ) ?: [];
    }

    /**
     * Erwähnte Personen je Notiz.
     *
     * @param list<int> $noteIds
     * @return array<int, list<array{id: int, name: string}>>
     */
    public function mentions(array $noteIds): array
    {
        $mentions = [];
        foreach ($noteIds === [] ? [] : ($this->db->get_results(
            "SELECT m.note_id, m.user_id, u.display_name, u.username FROM {$this->mentions} m LEFT JOIN {$this->users} u ON u.id = m.user_id
              WHERE m.note_id IN (" . implode(', ', array_map(intval(...), $noteIds)) . ') ORDER BY m.id'
        ) ?: []) as $row) {
            $mentions[(int) $row->note_id][] = ['id' => (int) $row->user_id, 'name' => ContentNoteAccess::name($row->display_name, $row->username, (int) $row->user_id)];
        }

        return $mentions;
    }

    /** @return list<int> */
    public function mentionIds(int $noteId): array
    {
        return array_map(intval(...), $this->db->get_col("SELECT user_id FROM {$this->mentions} WHERE note_id = ? ORDER BY id", [$noteId]) ?: []);
    }

    /** @param array<string, mixed> $values @param list<int> $mentions */
    public function insert(array $values, array $mentions): int
    {
        $this->db->execute(
            "INSERT INTO {$this->notes} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')',
            array_values($values)
        );
        $id = (int) $this->db->lastInsertId();
        $this->setMentions($id, $mentions);

        return $id;
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->db->execute("UPDATE {$this->notes} SET " . implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values))) . ' WHERE id = ?', [...array_values($values), $id]);
    }

    /** @param list<int> $userIds */
    public function setMentions(int $noteId, array $userIds): void
    {
        $known = $this->mentionIds($noteId);
        foreach (array_diff($known, $userIds) as $gone) {
            $this->db->execute("DELETE FROM {$this->mentions} WHERE note_id = ? AND user_id = ?", [$noteId, $gone]);
        }
        foreach (array_diff($userIds, $known) as $added) {
            $this->db->execute("INSERT INTO {$this->mentions} (note_id, user_id) VALUES (?, ?)", [$noteId, $added]);
        }
    }

    /** Notiz mit Antworten und Erwähnungen löschen. */
    public function delete(int $id): void
    {
        $this->db->execute("DELETE m FROM {$this->mentions} m INNER JOIN {$this->notes} n ON n.id = m.note_id WHERE n.id = ? OR n.parent_id = ?", [$id, $id]);
        $this->db->execute("DELETE FROM {$this->notes} WHERE id = ? OR parent_id = ?", [$id, $id]);
    }

    /** @return list<object> Notizen, die an einem Block hängen */
    public function anchored(string $type, int $id): array
    {
        return $this->db->get_results(
            "SELECT id, locale, block_id, block_type, block_hash, excerpt FROM {$this->notes} WHERE content_type = ? AND content_id = ? AND parent_id IS NULL AND block_id IS NOT NULL",
            [$type, $id]
        ) ?: [];
    }

    /** Darf jetzt versendet werden? Genau ein Aufruf bekommt true. @param 'notified_at'|'reminded_at' $column */
    public function claim(int $id, string $column, string $now): bool
    {
        return $this->db->execute("UPDATE {$this->notes} SET {$column} = ? WHERE id = ? AND {$column} IS NULL AND notify = 1", [$now, $id])->rowCount() === 1;
    }

    /** Offene Aufgaben mit „Benachrichtigen“, deren Frist erreicht ist. @return list<object> */
    public function dueForReminder(string $today, int $afterId, int $limit): array
    {
        return $this->db->get_results(
            "SELECT * FROM {$this->notes} WHERE status = ? AND due_on <= ? AND notify = 1 AND reminded_at IS NULL AND parent_id IS NULL AND assignee_id IS NOT NULL AND id > ? ORDER BY id LIMIT " . $limit,
            [ContentNoteService::STATUS_OPEN, $today, $afterId]
        ) ?: [];
    }

    /** Alias der Inhaltstabelle in ofUser(). */
    public static function alias(string $type): string
    {
        return ['post' => 'p', 'page' => 'g'][$type] ?? 'e';
    }

    /**
     * Aufgaben oder Erwähnungen eines Kontos in allen Inhalten, die es öffnen darf.
     *
     * @param array<string, array{main: int, other: int, scope: int, area?: \CMS\Services\Content\Access\RightsScope}> $levels Typ => Umfang des Rechts für Deutsch/Englisch
     *     und für weitere Sprachen, ID des Inhaltstyps, Bereich der Rolle mit dem Alias aus alias()
     * @return array{total: int, rows: list<object>}
     */
    public function ofUser(string $what, int $userId, array $levels, bool $withDone, int $offset, int $limit): array
    {
        $visible = $params = [];
        foreach ($levels as $type => $level) {
            $alias = self::alias((string) $type);
            $condition = "(n.content_type = ? AND {$alias}.id IS NOT NULL AND {$alias}.status <> ?" . ($alias === 'e' ? ' AND e.content_type_id = ' . $level['scope'] : '');
            $params[] = $type;
            $params[] = ContentStatus::TRASH;
            if ($level['main'] === ContentNoteAccess::OWN) {
                $condition .= " AND {$alias}.author_id = ?";
                $params[] = $userId;
            }
            if (isset($level['area'])) {
                $condition .= ' AND ' . $level['area']->sql;
                array_push($params, ...$level['area']->params);
            }
            $locales = [...ContentNoteAccess::MAIN_LOCALES, ...($level['other'] === ContentNoteAccess::ALL ? LocaleRegistry::additional() : [])];
            $visible[] = $condition . ' AND n.locale IN (' . implode(', ', array_fill(0, count($locales), '?')) . '))';
            array_push($params, ...$locales);
        }
        if ($visible === []) {
            return ['total' => 0, 'rows' => []];
        }
        $prefix = $this->db->getPrefix();
        $tasks = $what === 'tasks';
        $from = "FROM {$this->notes} n" . ($tasks ? '' : " INNER JOIN {$this->mentions} m ON m.note_id = n.id AND m.user_id = ? LEFT JOIN {$this->notes} t ON t.id = n.parent_id")
            . " LEFT JOIN {$prefix}posts p ON n.content_type = 'post' AND p.id = n.content_id"
            . " LEFT JOIN {$prefix}pages g ON n.content_type = 'page' AND g.id = n.content_id"
            . " LEFT JOIN {$prefix}content_entries e ON n.content_type NOT IN ('post', 'page') AND e.id = n.content_id";
        $status = $tasks ? 'n.status' : 'COALESCE(t.status, n.status)';
        $where = ' WHERE ' . ($tasks ? 'n.assignee_id = ? AND n.parent_id IS NULL AND ' : '') . ($withDone ? '' : "{$status} = '" . ContentNoteService::STATUS_OPEN . "' AND ") . '(' . implode(' OR ', $visible) . ')';
        $params = [$userId, ...$params];
        $total = (int) $this->db->get_var('SELECT COUNT(*) ' . $from . $where, $params);

        return ['total' => $total, 'rows' => $total <= $offset ? [] : ($this->db->get_results(
            "SELECT n.*, {$status} AS thread_status, COALESCE(p.title, g.title, e.title) AS content_title, a.display_name AS author_display, a.username AS author_username {$from}
               LEFT JOIN {$this->users} a ON a.id = n.author_id{$where}
              ORDER BY " . ($tasks ? "n.status = '" . ContentNoteService::STATUS_DONE . "', n.due_on IS NULL, n.due_on, n.id" : 'n.id DESC') . ' LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        ) ?: [])];
    }
}
