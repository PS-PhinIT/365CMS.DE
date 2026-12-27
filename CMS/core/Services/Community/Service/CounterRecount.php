<?php
/**
 * Neuberechnung der Community-Zähler (4.3.0, W4.6, Audit AP-10 INFO-3), Konsolenbefehl `community:recount`.
 *
 * Berechnet aus den Beiträgen, Themen und Reaktionen neu (Semantik S1 wie `CounterBook`, Orakel `TESTS/lib/CommunityAudit.php`):
 * - Beitrag: `reaction_count` = Reaktionszeilen.
 * - Thema: `reply_count` = veröffentlichte Antworten (unabhängig vom Themenstatus), `reaction_count` = Reaktionen aller Beiträge,
 *   `last_*` = jüngster veröffentlichter Beitrag (ohne Beitrag `last_post_id`/`last_poster_id` NULL, `last_post_at` bleibt),
 *   `has_attachments`.
 * - Forum: `topic_count` = veröffentlichte Themen, `post_count` = veröffentlichte Beiträge in veröffentlichten Themen, `last_*` aus dem
 *   veröffentlichten Thema mit der jüngsten Aktivität (wie `CounterBook::refreshForum()`). Unterforen zählen nicht mit.
 * - Mitglied: `topic_count`, `post_count`, `solutions_count` (S1), `reactions_received`, `reactions_given` (alle Beitragsstatus).
 *
 * Ablauf neben dem laufenden Betrieb: Je Thema, je Forum und je 100 Mitglieder eine eigene Transaktion. Zuerst wird gesperrt (Thema,
 * dann seine Beiträge; Forum; Statistikzeilen über `UserStatsRepository::lockMany()`), erst danach gelesen und geschrieben. Jede Buchung
 * der Dienste sperrt dieselbe Zeile, bevor sie schreibt, und läuft deshalb ganz vor oder ganz nach dem Abschnitt: Ein Beitrag, der in der
 * Zeit entsteht, wird entweder mitgezählt oder danach gebucht, nie doppelt. Themen kommen vor den Foren, weil das Forum `last_*` der
 * Themen liest. Ein Deadlock wiederholt `Transaction::run()`; Ergebnisse zählen erst nach dem Commit.
 *
 * `$dryRun`: dieselben Abfragen ohne Sperren und ohne Schreiben; der Bericht nennt die Abweichungen. Nur der schreibende Lauf nimmt die
 * Betriebssperre `community-recount` (`JobLock`); ist sie belegt, liefert `run()` null.
 *
 * Ein vollständiger schreibender Lauf (ohne `$dryRun` und ohne `$forumId`) hält seinen Zeitpunkt fest (`RecountHint::LAST_RUN`);
 * damit endet der Hinweis „Community-Zähler neu berechnen“ (Audit 4.3 F7-8). Scheitert das Festhalten, bleibt der Lauf gültig.
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

namespace CMS\Services\Community\Service;

use CMS\Database;
use CMS\Logger;
use CMS\Ops\JobLock;
use CMS\Services\Community\Repository\PostRepository;
use CMS\Services\Community\Repository\RecountRepository;
use CMS\Services\Community\Repository\TopicRepository;
use CMS\Services\Community\Repository\UserStatsRepository;
use CMS\Services\Community\Support\RecountHint;
use CMS\Services\Community\Support\Transaction;

if (!defined('ABSPATH')) {
    exit;
}

final class CounterRecount
{
    public const LOCK = 'community-recount';
    /** Höchstzahl der Beispiele im Bericht. */
    public const EXAMPLES = 20;

    private Database $db;
    private RecountRepository $repo;
    private PostRepository $posts;
    private TopicRepository $topics;
    private UserStatsRepository $stats;
    private \Closure $clock;

    /**
     * @param \Closure(): int|null $clock Unix-Zeit (Standard `time()`)
     */
    public function __construct(?Database $db = null, ?\Closure $clock = null)
    {
        $this->db = $db ?? Database::instance();
        $this->repo = new RecountRepository($this->db);
        $this->posts = new PostRepository($this->db);
        $this->topics = new TopicRepository($this->db);
        $this->stats = new UserStatsRepository($this->db);
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Zähler aller Foren bzw. nur von `$forumId` (dessen Themen, Beiträge und deren Mitglieder) prüfen und korrigieren.
     *
     * @return array{dry_run: bool, forum: int|null, checked: array{topics: int, posts: int, forums: int, members: int},
     *     changed: array{topics: int, posts: int, forums: int, members: int}, examples: list<string>}|null null = Sperre belegt
     * @throws \InvalidArgumentException unbekanntes Forum
     * @throws \CMS\Ops\JobLockException Sperrdatei nicht anlegbar (seit 4.3.3 auch bei für alle beschreibbarem Sperrverzeichnis)
     */
    public function run(?int $forumId = null, bool $dryRun = false): ?array
    {
        $forumIds = $this->repo->forumIds($forumId);
        if ($forumId !== null && $forumIds === []) {
            throw new \InvalidArgumentException('Forum ' . $forumId . ' gibt es nicht.');
        }
        $lock = null;
        if (!$dryRun) {
            $lock = JobLock::acquire(self::LOCK, 3600, 'community:recount');
            if ($lock === null) {
                return null;
            }
        }
        try {
            $report = $this->recount($forumId, $forumIds, !$dryRun);
            // Audit 4.3 F7-8: nur ein vollständiger schreibender Lauf beendet den Hinweis.
            if (!$dryRun && $forumId === null) {
                $this->remember();
            }
        } finally {
            $lock?->release();
        }
        if (!$dryRun && array_sum($report['changed']) > 0) {
            Logger::instance()->withChannel('community')->info(
                'community:recount: {topics} Themen, {posts} Beiträge, {forums} Foren und {members} Mitglieder korrigiert.',
                $report['changed'] + ['forum' => $forumId]
            );
        }

        return $report;
    }

    /** Audit 4.3 F7-8: Zeitpunkt des vollständigen Laufs festhalten; ein Fehler dabei lässt den Lauf gelten. */
    private function remember(): void
    {
        try {
            RecountHint::recordRun($this->db, ($this->clock)());
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('community')->warning('community:recount: Zeitpunkt des Laufs nicht gespeichert.', ['exception_class' => $e::class]);
        }
    }

    /**
     * @param list<int> $forumIds
     * @return array{dry_run: bool, forum: int|null, checked: array{topics: int, posts: int, forums: int, members: int},
     *     changed: array{topics: int, posts: int, forums: int, members: int}, examples: list<string>}
     */
    private function recount(?int $forumId, array $forumIds, bool $write): array
    {
        $now = gmdate('Y-m-d H:i:s', ($this->clock)());
        $report = [
            'dry_run' => !$write,
            'forum' => $forumId,
            'checked' => ['topics' => 0, 'posts' => 0, 'forums' => 0, 'members' => 0],
            'changed' => ['topics' => 0, 'posts' => 0, 'forums' => 0, 'members' => 0],
            'examples' => [],
        ];
        $note = static function (string $line) use (&$report): void {
            if (count($report['examples']) < self::EXAMPLES) {
                $report['examples'][] = $line;
            }
        };

        foreach ($this->repo->topicIds($forumIds) as $topicId) {
            $result = $this->section($write, fn (): ?array => $this->topic($topicId, $write, $now));
            if ($result === null) {
                continue; // inzwischen endgültig gelöscht
            }
            $report['checked']['topics']++;
            $report['checked']['posts'] += $result['posts'];
            $report['changed']['posts'] += count($result['post_changes']);
            foreach ($result['post_changes'] as $postId => [$from, $to]) {
                $note('Beitrag ' . $postId . ': reaction_count ' . $from . ' → ' . $to);
            }
            if ($result['diff'] !== []) {
                $report['changed']['topics']++;
                $note('Thema ' . $topicId . ': ' . self::describe($result['diff']));
            }
        }

        foreach ($forumIds as $id) {
            $diff = $this->section($write, fn (): ?array => $this->forum($id, $write, $now));
            if ($diff === null) {
                continue;
            }
            $report['checked']['forums']++;
            if ($diff !== []) {
                $report['changed']['forums']++;
                $note('Forum ' . $id . ': ' . self::describe($diff));
            }
        }

        foreach (array_chunk($this->repo->memberIds($forumId === null ? null : $forumIds), RecountRepository::CHUNK) as $chunk) {
            if ($write) {
                // Fehlende Zeilen im Autocommit vor der Sperre anlegen (keine Lückensperre); vorhandene fasst `INSERT IGNORE` nicht an.
                $missing = array_values(array_diff($chunk, array_keys($this->repo->memberCounters($chunk))));
                if ($missing !== []) {
                    $this->stats->ensureMany($missing, $now);
                }
            }
            $changes = $this->section($write, fn (): array => $this->members($chunk, $write, $now));
            $report['checked']['members'] += count($chunk);
            $report['changed']['members'] += count($changes);
            foreach ($changes as $userId => $diff) {
                $note('Mitglied ' . $userId . ': ' . self::describe($diff));
            }
        }

        return $report;
    }

    /** Ein Abschnitt: schreibend in einer eigenen Transaktion, im Trockenlauf direkt. */
    private function section(bool $write, \Closure $work): mixed
    {
        return $write ? Transaction::run($this->db, $work) : $work();
    }

    /**
     * Thema und seine Beiträge (gesperrt in dieser Reihenfolge, wenn `$write`).
     *
     * @return array{posts: int, post_changes: array<int, array{0: int, 1: int}>, diff: array<string, array{0: mixed, 1: mixed}>}|null
     */
    private function topic(int $id, bool $write, string $now): ?array
    {
        $topic = $this->repo->topic($id, $write);
        if ($topic === null) {
            return null;
        }
        $stored = $this->repo->postReactionCounters($id, $write);
        $actual = $this->repo->reactionsInTopic($id);
        $postChanges = [];
        foreach ($stored as $postId => $count) {
            $expected = $actual[$postId] ?? 0;
            if ($expected !== $count) {
                $postChanges[$postId] = [$count, $expected];
            }
        }
        $last = $this->posts->lastPublishedInTopic($id);
        $have = [
            'reply_count' => (int) $topic['reply_count'],
            'reaction_count' => (int) $topic['reaction_count'],
            'last_post_id' => self::intOrNull($topic['last_post_id']),
            'last_post_at' => $topic['last_post_at'] === null ? null : (string) $topic['last_post_at'],
            'last_poster_id' => self::intOrNull($topic['last_poster_id']),
            'has_attachments' => (int) $topic['has_attachments'],
        ];
        $want = [
            'reply_count' => $this->repo->publishedReplies($id),
            'reaction_count' => array_sum($actual),
            'last_post_id' => $last['id'] ?? null,
            // Ohne veröffentlichten Beitrag bleibt die Zeit (Verweis-Themen, ausgeblendete Themen); nie NULL.
            'last_post_at' => $last !== null ? (string) $last['created_at'] : ($have['last_post_at'] ?? (string) $topic['created_at']),
            'last_poster_id' => $last['user_id'] ?? null,
            'has_attachments' => $this->posts->topicHasPublishedAttachments($id) ? 1 : 0,
        ];
        $diff = self::diff($have, $want);
        if ($write) {
            foreach ($postChanges as $postId => [, $expected]) {
                $this->repo->setPostReactions($postId, $expected);
            }
            if ($diff !== []) {
                $this->repo->setTopic($id, $want, $now);
            }
        }

        return ['posts' => count($stored), 'post_changes' => $postChanges, 'diff' => $diff];
    }

    /**
     * Forum (gesperrt, wenn `$write`).
     *
     * @return array<string, array{0: mixed, 1: mixed}>|null Abweichungen; null = Forum gibt es nicht mehr
     */
    private function forum(int $id, bool $write, string $now): ?array
    {
        $forum = $this->repo->forum($id, $write);
        if ($forum === null) {
            return null;
        }
        $have = [
            'topic_count' => (int) $forum['topic_count'],
            'post_count' => (int) $forum['post_count'],
            'last_post_id' => self::intOrNull($forum['last_post_id']),
            'last_post_at' => $forum['last_post_at'] === null ? null : (string) $forum['last_post_at'],
            'last_topic_id' => self::intOrNull($forum['last_topic_id']),
            'last_poster_id' => self::intOrNull($forum['last_poster_id']),
        ];
        $latest = $this->topics->lastPublished($id);
        $want = [
            'topic_count' => $this->repo->publishedTopics($id),
            'post_count' => $this->repo->countedPosts($id),
            'last_post_id' => $latest['last_post_id'] ?? null,
            'last_post_at' => $latest['last_post_at'] ?? null,
            'last_topic_id' => $latest['id'] ?? null,
            'last_poster_id' => $latest['last_poster_id'] ?? null,
        ];
        // Gleiche Sekunde: Ein anderes Thema mit derselben jüngsten Aktivität ist ebenso richtig (siehe forumLastMatchesTopic()).
        if ($have['last_post_at'] !== null && $have['last_post_at'] === $want['last_post_at'] && $have['last_topic_id'] !== null
            && $have['last_topic_id'] !== $want['last_topic_id']
            && $this->repo->forumLastMatchesTopic($id, $have['last_topic_id'], $have['last_post_id'], $have['last_post_at'], $have['last_poster_id'])
        ) {
            foreach (['last_post_id', 'last_topic_id', 'last_poster_id'] as $key) {
                $want[$key] = $have[$key];
            }
        }
        $diff = self::diff($have, $want);
        if ($write && $diff !== []) {
            $this->repo->setForum($id, $want, $now);
        }

        return $diff;
    }

    /**
     * Statistikzeilen eines Stücks (gesperrt, wenn `$write`; fehlende Zeilen hat `ensureMany()` vorher angelegt).
     *
     * @param list<int> $userIds
     * @return array<int, array<string, array{0: int, 1: int}>> Mitglied => Abweichungen
     */
    private function members(array $userIds, bool $write, string $now): array
    {
        if ($write) {
            $this->stats->lockMany($userIds, $now);
        }
        $have = $this->repo->memberCounters($userIds);
        $changes = [];
        foreach ($this->repo->memberFacts($userIds) as $userId => $values) {
            $current = $have[$userId] ?? [0, 0, 0, 0, 0];
            if ($current === $values) {
                continue;
            }
            $changes[$userId] = self::diff(array_combine(RecountRepository::MEMBER_COLUMNS, $current), array_combine(RecountRepository::MEMBER_COLUMNS, $values));
            if ($write) {
                $this->repo->setMember($userId, $values, $now);
            }
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $have
     * @param array<string, mixed> $want
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private static function diff(array $have, array $want): array
    {
        $diff = [];
        foreach ($want as $key => $value) {
            if ($have[$key] !== $value) {
                $diff[$key] = [$have[$key], $value];
            }
        }

        return $diff;
    }

    /** @param array<string, array{0: mixed, 1: mixed}> $diff */
    private static function describe(array $diff): string
    {
        $parts = [];
        foreach ($diff as $key => [$from, $to]) {
            $parts[] = $key . ' ' . ($from ?? 'NULL') . ' → ' . ($to ?? 'NULL');
        }

        return implode(', ', $parts);
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
