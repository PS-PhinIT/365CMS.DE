<?php
/**
 * Abfragen der Zähler-Neuberechnung `community:recount` (4.3.0, W4.6, Audit AP-10 INFO-3): Ist-Werte lesen (mit oder ohne Sperre),
 * Soll-Werte per COUNT bestimmen und abweichende Zeilen setzen. Regeln wie `CounterBook` (Semantik S1) und das Orakel
 * `TESTS/lib/CommunityAudit.php`.
 *
 * Ausnahme von der Regel „Zähler nur atomar“: Die `set…()`-Methoden schreiben absolute Werte. Das ist nur sicher, weil der Aufrufer
 * (`CounterRecount`) die Zeile vorher in derselben Transaktion sperrt und die Soll-Werte erst danach liest. Jede Buchung der Dienste
 * hält dieselbe Zeile gesperrt, bevor sie schreibt; sie läuft also ganz vor oder ganz nach der Neuberechnung.
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

namespace CMS\Services\Community\Repository;

if (!defined('ABSPATH')) {
    exit;
}

final class RecountRepository extends AbstractRepository
{
    public const CHUNK = 100;

    private const FORUMS = 'community_forums';
    private const TOPICS = 'community_topics';
    private const POSTS = 'community_posts';
    private const REACTIONS = 'community_reactions';
    private const STATS = 'community_user_stats';

    /** Zählerspalten der Statistikzeile in fester Reihenfolge. */
    public const MEMBER_COLUMNS = ['topic_count', 'post_count', 'solutions_count', 'reactions_received', 'reactions_given'];

    /**
     * IDs aller Foren bzw. nur von `$forumId` (leer, wenn es das Forum nicht gibt), aufsteigend.
     *
     * @return list<int>
     */
    public function forumIds(?int $forumId): array
    {
        $rows = $forumId === null
            ? $this->fetchAll('SELECT id FROM ' . $this->table(self::FORUMS) . ' ORDER BY id ASC')
            : $this->fetchAll('SELECT id FROM ' . $this->table(self::FORUMS) . ' WHERE id = ?', [$forumId]);

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Themen der Foren (alle Status), aufsteigend.
     *
     * @param list<int> $forumIds
     * @return list<int>
     */
    public function topicIds(array $forumIds): array
    {
        $ids = [];
        foreach (array_chunk(self::ids($forumIds), self::CHUNK) as $chunk) {
            foreach ($this->fetchAll('SELECT id FROM ' . $this->table(self::TOPICS) . ' WHERE forum_id IN (' . self::placeholders(count($chunk)) . ')', $chunk) as $row) {
                $ids[] = (int) $row['id'];
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * Mitglieder mit Zählbarem: ohne Forum alle Statistikzeilen, Autoren und Reagierenden; mit Forum die Autoren und Reagierenden
     * seiner Beiträge. Starter stecken in den Autoren (der erste Beitrag liegt immer im Thema und wandert beim Verschieben mit).
     * Aufsteigend, ohne Doppelte.
     *
     * @param list<int>|null $forumIds null = alle Foren
     * @return list<int>
     */
    public function memberIds(?array $forumIds): array
    {
        $posts = $this->table(self::POSTS);
        $reactions = $this->table(self::REACTIONS);
        $queries = [];
        if ($forumIds === null) {
            $queries[] = ['SELECT user_id FROM ' . $this->table(self::STATS), []];
            $queries[] = ['SELECT DISTINCT user_id FROM ' . $posts . ' WHERE user_id IS NOT NULL', []];
            $queries[] = ['SELECT DISTINCT user_id FROM ' . $reactions, []];
        } else {
            foreach (array_chunk(self::ids($forumIds), self::CHUNK) as $chunk) {
                $in = self::placeholders(count($chunk));
                $queries[] = ['SELECT DISTINCT user_id FROM ' . $posts . ' WHERE forum_id IN (' . $in . ') AND user_id IS NOT NULL', $chunk];
                $queries[] = ['SELECT DISTINCT r.user_id FROM ' . $reactions . ' r INNER JOIN ' . $posts . ' p ON p.id = r.post_id WHERE p.forum_id IN (' . $in . ')', $chunk];
            }
        }
        $ids = [];
        foreach ($queries as [$sql, $params]) {
            foreach ($this->fetchAll($sql, $params) as $row) {
                $ids[(int) $row['user_id']] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    // ── Themen und Beiträge ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Zählerspalten des Themas; mit `$lock` gesperrt (Ebene 2).
     *
     * @return array<string, mixed>|null
     */
    public function topic(int $id, bool $lock): ?array
    {
        return $this->fetchOne(
            'SELECT id, forum_id, status, created_at, reply_count, reaction_count, last_post_id, last_post_at, last_poster_id, has_attachments FROM '
            . $this->table(self::TOPICS) . ' WHERE id = ?' . ($lock ? self::forUpdate() : ''),
            [$id]
        );
    }

    /**
     * Beiträge des Themas (alle Status) mit gespeichertem Reaktionszähler, aufsteigend; mit `$lock` gesperrt (Ebene 3).
     *
     * @return array<int, int> Beitrag => reaction_count
     */
    public function postReactionCounters(int $topicId, bool $lock): array
    {
        $map = [];
        foreach ($this->fetchAll(
            'SELECT id, reaction_count FROM ' . $this->table(self::POSTS) . ' WHERE topic_id = ? ORDER BY id ASC' . ($lock ? self::forUpdate() : ''),
            [$topicId]
        ) as $row) {
            $map[(int) $row['id']] = (int) $row['reaction_count'];
        }

        return $map;
    }

    /**
     * Reaktionszeilen je Beitrag des Themas (nur Beiträge mit Reaktionen).
     *
     * @return array<int, int>
     */
    public function reactionsInTopic(int $topicId): array
    {
        $map = [];
        foreach ($this->fetchAll(
            'SELECT r.post_id, COUNT(*) AS n FROM ' . $this->table(self::REACTIONS) . ' r INNER JOIN ' . $this->table(self::POSTS) . ' p ON p.id = r.post_id'
            . ' WHERE p.topic_id = ? GROUP BY r.post_id',
            [$topicId]
        ) as $row) {
            $map[(int) $row['post_id']] = (int) $row['n'];
        }

        return $map;
    }

    /** Veröffentlichte Antworten (ohne Erstbeitrag, unabhängig vom Themenstatus). */
    public function publishedReplies(int $topicId): int
    {
        return (int) $this->fetchValue(
            'SELECT COUNT(*) FROM ' . $this->table(self::POSTS) . " WHERE topic_id = ? AND status = 'published' AND is_first_post = 0",
            [$topicId]
        );
    }

    public function setPostReactions(int $postId, int $count): void
    {
        $this->run('UPDATE ' . $this->table(self::POSTS) . ' SET reaction_count = ? WHERE id = ?', [$count, $postId]);
    }

    /**
     * Zähler und „letzter Beitrag“ des gesperrten Themas setzen (`version + 1` für den Gastcache).
     *
     * @param array{reply_count: int, reaction_count: int, last_post_id: int|null, last_post_at: string|null, last_poster_id: int|null, has_attachments: int} $values
     */
    public function setTopic(int $id, array $values, string $nowUtc): void
    {
        $this->run(
            'UPDATE ' . $this->table(self::TOPICS) . ' SET reply_count = ?, reaction_count = ?, last_post_id = ?, last_post_at = ?, last_poster_id = ?,'
            . ' has_attachments = ?, version = version + 1, updated_at = ? WHERE id = ?',
            [$values['reply_count'], $values['reaction_count'], $values['last_post_id'], $values['last_post_at'], $values['last_poster_id'], $values['has_attachments'], $nowUtc, $id]
        );
    }

    // ── Foren ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Zählerspalten des Forums; mit `$lock` gesperrt (Ebene 1).
     *
     * @return array<string, mixed>|null
     */
    public function forum(int $id, bool $lock): ?array
    {
        return $this->fetchOne(
            'SELECT id, topic_count, post_count, last_post_id, last_post_at, last_topic_id, last_poster_id FROM ' . $this->table(self::FORUMS)
            . ' WHERE id = ?' . ($lock ? self::forUpdate() : ''),
            [$id]
        );
    }

    /** Veröffentlichte Themen des Forums (S1). */
    public function publishedTopics(int $forumId): int
    {
        return (int) $this->fetchValue('SELECT COUNT(*) FROM ' . $this->table(self::TOPICS) . " WHERE forum_id = ? AND status = 'published'", [$forumId]);
    }

    /** Veröffentlichte Beiträge in veröffentlichten Themen des Forums (S1). */
    public function countedPosts(int $forumId): int
    {
        return (int) $this->fetchValue(
            'SELECT COUNT(*) FROM ' . $this->table(self::POSTS) . ' p INNER JOIN ' . $this->table(self::TOPICS) . ' t ON t.id = p.topic_id'
            . " WHERE p.forum_id = ? AND p.status = 'published' AND t.status = 'published'",
            [$forumId]
        );
    }

    /**
     * Gilt `last_*` des Forums als stimmig, obwohl die Neubestimmung ein anderes Thema wählte? Ja, wenn das genannte Thema veröffentlicht
     * im Forum liegt und genau diesen „letzten Beitrag“ trägt (in derselben Sekunde setzt `bumpCounters()` den neuesten Beitrag,
     * die Neubestimmung das Thema mit der größten ID).
     */
    public function forumLastMatchesTopic(int $forumId, int $topicId, ?int $postId, string $postAt, ?int $posterId): bool
    {
        $row = $this->fetchOne(
            'SELECT last_post_id, last_post_at, last_poster_id FROM ' . $this->table(self::TOPICS) . " WHERE id = ? AND forum_id = ? AND status = 'published'",
            [$topicId, $forumId]
        );

        return $row !== null
            && ($row['last_post_id'] === null ? null : (int) $row['last_post_id']) === $postId
            && (string) $row['last_post_at'] === $postAt
            && ($row['last_poster_id'] === null ? null : (int) $row['last_poster_id']) === $posterId;
    }

    /**
     * Zähler und „letzter Beitrag“ des gesperrten Forums setzen.
     *
     * @param array{topic_count: int, post_count: int, last_post_id: int|null, last_post_at: string|null, last_topic_id: int|null, last_poster_id: int|null} $values
     */
    public function setForum(int $id, array $values, string $nowUtc): void
    {
        $this->run(
            'UPDATE ' . $this->table(self::FORUMS) . ' SET topic_count = ?, post_count = ?, last_post_id = ?, last_post_at = ?, last_topic_id = ?, last_poster_id = ?,'
            . ' version = version + 1, updated_at = ? WHERE id = ?',
            [$values['topic_count'], $values['post_count'], $values['last_post_id'], $values['last_post_at'], $values['last_topic_id'], $values['last_poster_id'], $nowUtc, $id]
        );
    }

    // ── Mitglieder ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Gespeicherte Zähler der Statistikzeilen (fehlende Zeile: kein Eintrag). Ohne Sperre; gesperrt wird vorher über
     * `UserStatsRepository::lockMany()`.
     *
     * @param list<int> $userIds höchstens CHUNK
     * @return array<int, list<int>> Mitglied => Werte in der Reihenfolge von MEMBER_COLUMNS
     */
    public function memberCounters(array $userIds): array
    {
        $ids = self::ids($userIds);
        if ($ids === []) {
            return [];
        }
        $map = [];
        foreach ($this->fetchAll(
            'SELECT user_id, ' . implode(', ', self::MEMBER_COLUMNS) . ' FROM ' . $this->table(self::STATS) . ' WHERE user_id IN (' . self::placeholders(count($ids)) . ')',
            $ids
        ) as $row) {
            $map[(int) $row['user_id']] = array_map(static fn (string $column): int => (int) $row[$column], self::MEMBER_COLUMNS);
        }

        return $map;
    }

    /**
     * Soll-Werte der Statistik je Mitglied (S1; Reaktionen über alle Beitragsstatus), fünf gruppierte Abfragen.
     *
     * @param list<int> $userIds höchstens CHUNK
     * @return array<int, list<int>> Mitglied => Werte in der Reihenfolge von MEMBER_COLUMNS (jedes Mitglied der Liste)
     */
    public function memberFacts(array $userIds): array
    {
        $ids = self::ids($userIds);
        $facts = array_fill_keys($ids, [0, 0, 0, 0, 0]);
        if ($ids === []) {
            return [];
        }
        $in = self::placeholders(count($ids));
        $topics = $this->table(self::TOPICS);
        $posts = $this->table(self::POSTS);
        $reactions = $this->table(self::REACTIONS);
        $queries = [
            0 => 'SELECT user_id AS member, COUNT(*) AS n FROM ' . $topics . " WHERE status = 'published' AND user_id IN (" . $in . ') GROUP BY user_id',
            1 => 'SELECT p.user_id AS member, COUNT(*) AS n FROM ' . $posts . ' p INNER JOIN ' . $topics . ' t ON t.id = p.topic_id'
                . " WHERE p.user_id IN (" . $in . ") AND p.status = 'published' AND t.status = 'published' GROUP BY p.user_id",
            2 => 'SELECT p.user_id AS member, COUNT(*) AS n FROM ' . $topics . ' t INNER JOIN ' . $posts . ' p ON p.id = t.solution_post_id'
                . " WHERE t.status = 'published' AND p.user_id IN (" . $in . ') GROUP BY p.user_id',
            3 => 'SELECT p.user_id AS member, COUNT(*) AS n FROM ' . $reactions . ' r INNER JOIN ' . $posts . ' p ON p.id = r.post_id'
                . ' WHERE p.user_id IN (' . $in . ') GROUP BY p.user_id',
            4 => 'SELECT user_id AS member, COUNT(*) AS n FROM ' . $reactions . ' WHERE user_id IN (' . $in . ') GROUP BY user_id',
        ];
        foreach ($queries as $index => $sql) {
            foreach ($this->fetchAll($sql, $ids) as $row) {
                $facts[(int) $row['member']][$index] = (int) $row['n'];
            }
        }

        return $facts;
    }

    /**
     * Zähler einer gesperrten Statistikzeile setzen.
     *
     * @param list<int> $values Reihenfolge von MEMBER_COLUMNS
     */
    public function setMember(int $userId, array $values, string $nowUtc): void
    {
        $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', self::MEMBER_COLUMNS));
        $this->run('UPDATE ' . $this->table(self::STATS) . ' SET ' . $set . ', updated_at = ? WHERE user_id = ?', [...array_values($values), $nowUtc, $userId]);
    }
}
