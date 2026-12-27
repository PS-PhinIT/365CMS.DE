<?php
/**
 * Abschnitte zur Neuberechnung der Zähler `community:recount` (4.3.0, W4.6, Audit AP-10 INFO-3). Orakel `communityAudit()`
 * (`TESTS/lib/CommunityAudit.php`).
 *
 *  counters-recount       Drift in allen Zählern und `last_*`, fehlende Statistikzeile: Trockenlauf ändert nichts und meldet die
 *                         Abweichungen, `--forum` korrigiert nur das Forum und seine Mitglieder, der volle Lauf stellt alles her,
 *                         ein zweiter Lauf findet nichts; belegte Sperre, unbekanntes Forum, `version` nur bei Änderung
 *  counters-delete        Antwort löschen (Autor, Moderation) hebt die Lösung auf und bestimmt has_attachments neu; eine Antwort im wartenden Thema
 *                         zählt beim Autor erst mit der Freigabe, genau einmal (Befunde W4.6)
 *  counters-recount-tie   gleiche Sekunde: ein anderes Thema mit derselben jüngsten Aktivität bleibt; ein veralteter Verweis nicht
 *  counters-recount-locks fremde Verbindung hält Thema, Beitrag, Forum oder Mitglied: die Neuberechnung wartet an der sperrenden
 *                         Leseanweisung und sieht die Buchung; Ausfall beim Schreiben eines Themas nimmt auch seine Beiträge zurück
 *  counters-recount-race  Neuberechnung in einem Prozess, gleichzeitig Antworten, Reaktionen, Verschieben und Löschen in anderen:
 *                         mit Drift danach alles stimmig, ohne Drift findet die Neuberechnung keine Abweichung (die Sperren
 *                         trennen sie von jeder Buchung)
 *  counters-recount-hint  Hinweis „Community-Zähler neu berechnen“ (Audit 4.3 F7-8): Marker capabilities_v28 gegen das Alter der
 *                         Beiträge, nur ein vollständiger Lauf beendet ihn, Ausblenden, Rückfall über das Audit, Konstante
 *                         CMS_COMMUNITY_RECOUNT_HINT
 *
 * Geladen von `run.php` (nutzt `cdbSection()`, `cdbRace()`, `cdbProcessProblems()`, `cdbOpenForum()`, `cdbScalar()`); die Hilfen aus
 * `sections-counters.php` (`cdbCtSeed()`, `cdbCtAudit()`, `CDB_COUNTER_COLUMNS`) stehen bereit, weil `counters` vor `recount` lädt.
 * Worker-Aktion in `actions-recount.php`.
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/CommunityAudit.php';

use CMS\Ops\JobLock;
use CMS\Services\Community\Service\CounterRecount;
use CMS\Services\Community\Support\RecountHint;

/** Alle Zähler- und `last_*`-Spalten als Momentaufnahme (zum Vergleich vor und nach einem Trockenlauf). */
function cdbRcSnapshot(MariaDbTestDatabase $db): array
{
    return [
        'forums' => $db->execute('SELECT id, topic_count, post_count, last_post_id, last_post_at, last_topic_id, last_poster_id, version FROM cms_community_forums ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC),
        'topics' => $db->execute('SELECT id, reply_count, reaction_count, last_post_id, last_post_at, last_poster_id, has_attachments, version FROM cms_community_topics ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC),
        'posts' => $db->execute('SELECT id, reaction_count FROM cms_community_posts ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC),
        'stats' => $db->execute('SELECT user_id, topic_count, post_count, solutions_count, reactions_received, reactions_given FROM cms_community_user_stats ORDER BY user_id')->fetchAll(\PDO::FETCH_ASSOC),
    ];
}

/** Drift: alle Zähler falsch, „letzter Beitrag“ falsch, `has_attachments` umgedreht. */
function cdbRcDrift(MariaDbTestDatabase $db): void
{
    $db->execute('UPDATE cms_community_posts SET reaction_count = reaction_count + 3');
    $db->execute('UPDATE cms_community_topics SET reply_count = reply_count + 2, reaction_count = 0, last_post_id = NULL, last_poster_id = NULL, has_attachments = 1 - has_attachments');
    $db->execute("UPDATE cms_community_forums SET topic_count = 0, post_count = post_count + 7, last_post_id = NULL, last_post_at = '2030-01-01 00:00:00', last_topic_id = NULL, last_poster_id = NULL");
    $db->execute('UPDATE cms_community_user_stats SET topic_count = topic_count + 1, post_count = 0, solutions_count = 4, reactions_received = 0, reactions_given = reactions_given + 5');
}

/**
 * Zwei Foren mit Themen, Antworten (auch ausgeblendet und wartend), Reaktionen, Lösung, Anhang und einem Verweis-Thema.
 *
 * @return array{a: int, b: int, users: list<int>, topics: list<int>}
 */
function cdbRcWorld(MariaDbTestDatabase $db, int $topicsPerForum = 3): array
{
    $users = [];
    for ($i = 0; $i < 5; $i++) {
        $users[] = $db->user();
    }
    $a = cdbOpenForum($db);
    $b = cdbOpenForum($db);
    $topics = [];
    $n = 0;
    foreach ([$a, $b] as $forum) {
        for ($t = 0; $t < $topicsPerForum; $t++) {
            $n++;
            [$topic, $posts] = cdbCtSeed($db, $forum, $users[$n % 5], [
                [$users[($n + 1) % 5], 'published'], [$users[($n + 2) % 5], 'published'], [$users[($n + 3) % 5], 'hidden'], [$users[($n + 4) % 5], 'pending'],
            ], gmdate('Y-m-d H:i:s', (int) strtotime('2026-01-01 00:00:00 UTC') + $n * 60));
            $topics[] = $topic;
            foreach ([[$posts[0], ($n + 1) % 5], [$posts[1], $n % 5], [$posts[1], ($n + 2) % 5], [$posts[3], ($n + 1) % 5]] as [$post, $user]) {
                $db->reaction(['post' => $post, 'user' => $users[$user]]);
            }
            if ($t === 0) {
                $db->execute("UPDATE cms_community_topics SET solution_post_id = ?, solved_at = '2026-02-01 00:00:00', solved_by = ? WHERE id = ?", [$posts[2], $users[$n % 5], $topic]);
                $db->attachment(['post' => $posts[1], 'user' => $users[($n + 1) % 5]]);
            }
        }
    }
    // Ein ausgeblendetes Thema mit Lösung (zählt nicht im Forum und nicht bei den Lösungen, seine Antworten aber im Thema) und ein
    // Verweis-Thema ohne Beiträge.
    $hiddenReply = (int) cdbScalar($db, "SELECT id FROM cms_community_posts WHERE topic_id = ? AND is_first_post = 0 AND status = 'published' ORDER BY id LIMIT 1", [$topics[1]]);
    $db->execute("UPDATE cms_community_topics SET status = 'hidden', solution_post_id = ?, solved_at = '2026-02-01 00:00:00', solved_by = ? WHERE id = ?", [$hiddenReply, $users[0], $topics[1]]);
    $db->topic(['forum' => $a, 'user' => $users[0], 'status' => 'moved', 'created_at' => '2026-03-01 00:00:00']);

    return ['a' => $a, 'b' => $b, 'users' => $users, 'topics' => $topics];
}

cdbSection('counters-recount', 'counters-recount: community:recount korrigiert Drift in allen Zählern (Trockenlauf, Forum, Sperre)', static function (): void {
    $db = MariaDbTestDatabase::create();
    $world = cdbRcWorld($db);
    communityRecount($db, gmdate('Y-m-d H:i:s'));
    // Die Zeit des Verweis-Themas liegt nach seiner Anlage (Zeitpunkt des Verschiebens); das Orakel setzt die Anlagezeit.
    $db->execute("UPDATE cms_community_topics SET last_post_at = '2026-03-05 00:00:00' WHERE status = 'moved'");
    T::same([], communityAudit($db, gmdate('Y-m-d H:i:s')), 'Ausgangslage stimmig');
    $service = new CounterRecount($db, static fn (): int => (int) strtotime('2036-06-01 12:00:00 UTC'));

    $clean = $service->run(null, true);
    T::same([0, 0, 0, 0], array_values($clean['changed']), 'Trockenlauf ohne Drift: keine Abweichung', json_encode($clean));
    T::same(['topics' => 7, 'posts' => 30, 'forums' => 2, 'members' => 5], $clean['checked'], 'geprüft: alle Themen (auch Verweis), Beiträge, Foren und Mitglieder');
    $stable = $service->run();
    T::same([0, 0, 0, 0, []], [...array_values($stable['changed']), $stable['examples']], 'Lauf ohne Drift ändert nichts');

    cdbRcDrift($db);
    $db->execute('DELETE FROM cms_community_user_stats WHERE user_id = ?', [$world['users'][4]]);
    // Nur im vollen Lauf: ein Mitglied ohne Inhalte mit falscher Statistikzeile und ein reiner Reagierer ohne Zeile (Forum A).
    $statsOnly = $db->user();
    $db->execute('INSERT INTO cms_community_user_stats (user_id, topic_count, post_count) VALUES (?, 2, 3)', [$statsOnly]);
    $reactor = $db->user();
    $db->reaction(['post' => (int) cdbScalar($db, "SELECT id FROM cms_community_posts WHERE topic_id = ? AND is_first_post = 0 AND status = 'published' ORDER BY id LIMIT 1", [$world['topics'][0]]), 'user' => $reactor]);
    $reactorB = $db->user(); // reagiert nur in Forum B, ohne Zeile: auch der Lauf mit --forum legt sie an
    $db->reaction(['post' => (int) cdbScalar($db, "SELECT id FROM cms_community_posts WHERE topic_id = ? AND is_first_post = 0 AND status = 'published' ORDER BY id LIMIT 1", [$world['topics'][3]]), 'user' => $reactorB]);
    $statsOf = static fn (int $user): ?array => ($row = $db->execute('SELECT topic_count, post_count, solutions_count, reactions_received, reactions_given FROM cms_community_user_stats WHERE user_id = ?', [$user])->fetch(\PDO::FETCH_ASSOC)) === false ? null : array_map('intval', array_values($row));
    $drifted = communityAudit($db, gmdate('Y-m-d H:i:s'));
    T::check(count($drifted) > 30, 'Gegenprobe: das Orakel meldet die Drift', (string) count($drifted));
    $before = cdbRcSnapshot($db);

    $dry = $service->run(null, true);
    T::same($before, cdbRcSnapshot($db), 'Trockenlauf ändert nichts (auch keine version)');
    T::same(0, (int) cdbScalar($db, 'SELECT COUNT(*) FROM cms_community_user_stats WHERE user_id = ?', [$world['users'][4]]), 'Trockenlauf legt keine Statistikzeile an');
    T::same(['topics' => 7, 'posts' => 30, 'forums' => 2, 'members' => 8], $dry['changed'], 'Trockenlauf meldet jede abweichende Zeile', json_encode($dry['changed']));
    T::same(CounterRecount::EXAMPLES, count($dry['examples']), 'höchstens 20 Beispiele');
    T::check(in_array('Beitrag ' . $before['posts'][0]['id'] . ': reaction_count ' . $before['posts'][0]['reaction_count'] . ' → ' . ((int) $before['posts'][0]['reaction_count'] - 3), $dry['examples'], true), 'Beispiel nennt alten und neuen Wert', implode(' | ', array_slice($dry['examples'], 0, 3)));
    T::same(true, $dry['dry_run'], 'Bericht: dry_run');

    // Nur Forum B: dessen Themen, Beiträge, das Forum und alle Mitglieder mit Inhalten darin; Forum A bleibt falsch.
    $partial = $service->run($world['b']);
    T::same(['topics' => 3, 'posts' => 15, 'forums' => 1, 'members' => 6], $partial['checked'], '--forum: Themen, Beiträge und Forum B, dazu seine Mitglieder (auch wer dort nur reagiert)');
    T::same([0, 0, 0, 0, 1], $statsOf($reactorB), '--forum: Zeile des Reagierers aus Forum B angelegt');
    $remaining = communityAudit($db, gmdate('Y-m-d H:i:s'));
    $inB = array_filter($remaining, static function (string $line) use ($world, $db): bool {
        if (preg_match('/^Forum (\d+):/', $line, $m) === 1) {
            return (int) $m[1] === $world['b'];
        }
        if (preg_match('/^Thema (\d+):/', $line, $m) === 1) {
            return (int) cdbScalar($db, 'SELECT forum_id FROM cms_community_topics WHERE id = ?', [(int) $m[1]]) === $world['b'];
        }
        if (preg_match('/^Beitrag (\d+):/', $line, $m) === 1) {
            return (int) cdbScalar($db, 'SELECT forum_id FROM cms_community_posts WHERE id = ?', [(int) $m[1]]) === $world['b'];
        }

        return false;
    });
    T::same([], array_values($inB), '--forum: Forum B, seine Themen und Beiträge stimmen');
    // Mitglieder: Das Orakel liest `reactions_received` aus den (in Forum A noch falschen) Beitragszählern; die Neuberechnung zählt
    // die Reaktionszeilen selbst. Deshalb hier direkt gegen die Inhalte.
    $truth = static fn (int $user): array => [
        (int) cdbScalar($db, "SELECT COUNT(*) FROM cms_community_topics WHERE user_id = ? AND status = 'published'", [$user]),
        (int) cdbScalar($db, "SELECT COUNT(*) FROM cms_community_posts p JOIN cms_community_topics t ON t.id = p.topic_id WHERE p.user_id = ? AND p.status = 'published' AND t.status = 'published'", [$user]),
        (int) cdbScalar($db, "SELECT COUNT(*) FROM cms_community_topics t JOIN cms_community_posts p ON p.id = t.solution_post_id WHERE p.user_id = ? AND t.status = 'published'", [$user]),
        (int) cdbScalar($db, 'SELECT COUNT(*) FROM cms_community_reactions r JOIN cms_community_posts p ON p.id = r.post_id WHERE p.user_id = ?', [$user]),
        (int) cdbScalar($db, 'SELECT COUNT(*) FROM cms_community_reactions WHERE user_id = ?', [$user]),
    ];
    $stored = static fn (int $user): array => array_map('intval', array_values((array) $db->execute('SELECT topic_count, post_count, solutions_count, reactions_received, reactions_given FROM cms_community_user_stats WHERE user_id = ?', [$user])->fetch(\PDO::FETCH_ASSOC)));
    T::same(array_map($truth, $world['users']), array_map($stored, $world['users']), '--forum: Statistik der Mitglieder aus den Inhalten (auch die fehlende Zeile angelegt)');
    T::check(count($remaining) > 10, '--forum: Forum A bleibt unverändert falsch', (string) count($remaining));
    T::same([[2, 3, 0, 0, 0], null], [$statsOf($statsOnly), $statsOf($reactor)], '--forum: Mitglieder ohne Inhalte in B bleiben unberührt');

    $held = JobLock::acquire(CounterRecount::LOCK, 60, 'test');
    $snapshot = cdbRcSnapshot($db);
    T::same(null, $service->run(), 'belegte Sperre: kein Lauf (null)');
    T::same($snapshot, cdbRcSnapshot($db), 'belegte Sperre: nichts geändert');
    T::same(true, ($service->run(null, true)['dry_run'] ?? false), 'Trockenlauf braucht die Sperre nicht');
    $held->release();

    $fixed = $service->run();
    T::same([], communityAudit($db, gmdate('Y-m-d H:i:s')), 'voller Lauf: alle Zähler, last_* und has_attachments stimmen wieder');
    T::same(['topics' => 4, 'posts' => 15, 'forums' => 1, 'members' => 2], $fixed['changed'], 'voller Lauf korrigiert nur, was noch abwich');
    T::same([[0, 0, 0, 0, 0], [0, 0, 0, 0, 1]], [$statsOf($statsOnly), $statsOf($reactor)], 'voller Lauf: Statistikzeile ohne Inhalte genullt, Zeile des Reagierers angelegt');
    $after = cdbRcSnapshot($db);
    $versions = static fn (array $rows): array => array_column($rows, 'version', 'id');
    $changedTopics = array_keys(array_diff_assoc($versions($after['topics']), $versions($snapshot['topics'])));
    T::same(4, count($changedTopics), 'version + 1 nur bei den korrigierten Themen (Gastcache)');
    T::same([$world['a']], array_keys(array_diff_assoc($versions($after['forums']), $versions($snapshot['forums']))), 'version + 1 nur beim korrigierten Forum');
    T::same('2036-06-01 12:00:00', (string) cdbScalar($db, 'SELECT updated_at FROM cms_community_topics WHERE id = ?', [$changedTopics[0]]), 'updated_at aus der Uhr');
    $again = $service->run();
    T::same([0, 0, 0, 0], array_values($again['changed']), 'zweiter Lauf: nichts mehr zu tun');
    T::same($after, cdbRcSnapshot($db), 'zweiter Lauf schreibt nichts');

    // Verweis-Thema behält last_post_at; Thema ohne veröffentlichten Beitrag ebenso.
    $stub = (array) $db->execute("SELECT last_post_id, last_post_at FROM cms_community_topics WHERE status = 'moved'")->fetch(\PDO::FETCH_ASSOC);
    T::same([null, '2026-03-05 00:00:00'], [$stub['last_post_id'], $stub['last_post_at']], 'Verweis-Thema: ohne Beitrag, Zeit des Verschiebens bleibt');
    $solver = (int) cdbScalar($db, 'SELECT p.user_id FROM cms_community_topics t JOIN cms_community_posts p ON p.id = t.solution_post_id WHERE t.id = ?', [$world['topics'][1]]);
    T::same((int) cdbScalar($db, "SELECT COUNT(*) FROM cms_community_topics t JOIN cms_community_posts p ON p.id = t.solution_post_id WHERE t.status = 'published' AND p.user_id = ?", [$solver]), $statsOf($solver)[2], 'Lösung im ausgeblendeten Thema zählt nicht bei solutions_count');

    try {
        $service->run(999999, true);
        T::check(false, 'unbekanntes Forum wirft');
    } catch (\InvalidArgumentException $e) {
        T::same('Forum 999999 gibt es nicht.', $e->getMessage(), 'unbekanntes Forum: InvalidArgumentException');
    }
    $db->dispose();
});

cdbSection('counters-recount-tie', 'counters-recount-tie: gleiche Sekunde im Forum gilt, ein veralteter Verweis nicht (W4.6)', static function (): void {
    $db = MariaDbTestDatabase::create();
    $u = $db->user();
    $v = $db->user();
    $forum = cdbOpenForum($db);
    [$t1, $p1] = cdbCtSeed($db, $forum, $u, [[$v, 'published']], '2026-05-01 09:00:00');
    [$t2, $p2] = cdbCtSeed($db, $forum, $v, [[$u, 'published']], '2026-05-01 09:30:00');
    $db->execute("UPDATE cms_community_posts SET created_at = '2026-05-01 10:00:00' WHERE id IN (?, ?)", [$p1[1], $p2[1]]);
    communityRecount($db, gmdate('Y-m-d H:i:s'));
    $service = new CounterRecount($db, static fn (): int => (int) strtotime('2036-06-01 12:00:00 UTC'));
    $last = static fn (): array => (array) $db->execute('SELECT last_post_id, last_post_at, last_topic_id, last_poster_id FROM cms_community_forums WHERE id = ?', [$forum])->fetch(\PDO::FETCH_ASSOC);
    T::same([0, 0, 0, 0], array_values($service->run()['changed']), 'Ausgangslage: nichts zu tun');
    $chosen = (int) $last()['last_topic_id'];
    $other = $chosen === $t1 ? $t2 : $t1;
    $o = (array) $db->execute('SELECT last_post_id, last_poster_id FROM cms_community_topics WHERE id = ?', [$other])->fetch(\PDO::FETCH_ASSOC);
    $db->execute('UPDATE cms_community_forums SET last_post_id = ?, last_topic_id = ?, last_poster_id = ? WHERE id = ?', [$o['last_post_id'], $other, $o['last_poster_id'], $forum]);
    T::same(0, $service->run()['changed']['forums'], 'gleiche Sekunde: das andere Thema ist ebenso richtig, das Forum bleibt');
    T::same($other, (int) $last()['last_topic_id'], 'gleiche Sekunde: Verweis unverändert');

    // Das andere Thema ist inzwischen älter (etwa nach dem Löschen seiner letzten Antwort), das Forum zeigt noch darauf.
    $db->execute("UPDATE cms_community_posts SET created_at = '2026-05-01 09:45:00' WHERE id = ?", [(int) $o['last_post_id']]);
    $db->execute("UPDATE cms_community_topics SET last_post_at = '2026-05-01 09:45:00' WHERE id = ?", [$other]);
    $stale = $service->run();
    T::same(['topics' => 0, 'forums' => 1], ['topics' => $stale['changed']['topics'], 'forums' => $stale['changed']['forums']], 'veralteter Verweis: das Forum wird korrigiert', implode(' | ', $stale['examples']));
    T::same([$chosen, '2026-05-01 10:00:00'], [(int) $last()['last_topic_id'], (string) $last()['last_post_at']], 'veralteter Verweis: das Forum zeigt auf das Thema mit der jüngsten Aktivität');
    T::same([], communityAudit($db, gmdate('Y-m-d H:i:s')), 'danach stimmig');
    $db->dispose();
});

cdbSection('counters-recount-locks', 'counters-recount-locks: Neuberechnung wartet an der Sperre von Thema, Beitrag, Forum und Mitglied; Rücknahme je Thema (W4.6)', static function (): void {
    $db = MariaDbTestDatabase::create();
    $world = cdbRcWorld($db);
    $fan = $db->user();
    communityRecount($db, gmdate('Y-m-d H:i:s'));
    ['a' => $a, 'b' => $b, 'users' => $users, 'topics' => $topics] = $world;
    $reply = static fn (int $topic, string $status): int => (int) cdbScalar($db, 'SELECT id FROM cms_community_posts WHERE topic_id = ? AND is_first_post = 0 AND status = ? ORDER BY id LIMIT 1', [$topic, $status]);
    $value = static fn (string $sql, int $id): int => (int) cdbScalar($db, $sql, [$id]);
    $truthReplies = static fn (int $topic): int => (int) cdbScalar($db, "SELECT COUNT(*) FROM cms_community_posts WHERE topic_id = ? AND status = 'published' AND is_first_post = 0", [$topic]);

    /*
     * Eine zweite Verbindung hält `$lockSql`; die Neuberechnung läuft als eigener Prozess und muss an der sperrenden Leseanweisung
     * `$waitPrefix` warten (nicht erst beim Schreiben, sonst schriebe sie einen Wert, den sie vor der fremden Buchung gelesen hat).
     * Dann bucht die zweite Verbindung wie ein Schreibpfad unter dieser Sperre und gibt frei.
     */
    $holdThen = static function (string $lockSql, int $id, string $waitPrefix, \Closure $write, int $forum) use ($db): array {
        $hold = $db->connection();
        $hold->beginTransaction();
        $statement = $hold->prepare($lockSql);
        $statement->execute([$id]);
        $statement->fetchAll();
        $handle = cdbSpawn($db, [['action' => 'community.recount', 'args' => ['forum' => $forum], 'settings' => CDB_NOLIMIT_SETTINGS]]);
        touch($handle['dir'] . '/start');
        $deadline = microtime(true) + 15;
        $waits = false;
        while (!$waits && microtime(true) < $deadline) {
            $waits = cdbCtWaits($db, $waitPrefix);
        }
        if ($waits) {
            $write($hold);
            $hold->commit();
        } else {
            $hold->rollBack(); // wartet sie woanders, könnte die Buchung mit ihr verklemmen
        }
        $result = cdbFinish($handle, false)[0];

        return [$waits, $result];
    };

    // Thema: Ausblenden rückgängig (Antwort wieder veröffentlicht) unter der Themensperre.
    $topic = $topics[0];
    $hidden = $reply($topic, 'hidden');
    $db->execute('UPDATE cms_community_topics SET reply_count = reply_count + 5 WHERE id = ?', [$topic]);
    [$waits, $result] = $holdThen('SELECT id FROM cms_community_topics WHERE id = ? FOR UPDATE', $topic, 'SELECT id, forum_id, status, created_at, reply_count', static function (\PDO $hold) use ($hidden, $topic): void {
        $hold->prepare("UPDATE cms_community_posts SET status = 'published' WHERE id = ?")->execute([$hidden]);
        $hold->prepare('UPDATE cms_community_topics SET reply_count = reply_count + 1 WHERE id = ?')->execute([$topic]);
    }, $a);
    T::same([true, []], [$waits, cdbProcessProblems([$result])], 'Thema: die Neuberechnung wartet an der Themensperre');
    T::same($truthReplies($topic), $value('SELECT reply_count FROM cms_community_topics WHERE id = ?', $topic), 'Thema: reply_count enthält die Antwort, die während des Wartens veröffentlicht wurde');

    // Beitrag: neue Reaktion unter der Beitragssperre.
    $post = $reply($topics[3], 'published');
    $db->execute('UPDATE cms_community_posts SET reaction_count = reaction_count + 4 WHERE id = ?', [$post]);
    [$waits, $result] = $holdThen('SELECT id FROM cms_community_posts WHERE id = ? FOR UPDATE', $post, 'SELECT id, reaction_count FROM cms_community_posts', static function (\PDO $hold) use ($post, $fan): void {
        $hold->prepare("INSERT INTO cms_community_reactions (post_id, user_id, reaction, created_at) VALUES (?, ?, 'like', '2026-04-01 00:00:00')")->execute([$post, $fan]);
        $hold->prepare('UPDATE cms_community_posts SET reaction_count = reaction_count + 1 WHERE id = ?')->execute([$post]);
    }, $b);
    T::same([true, []], [$waits, cdbProcessProblems([$result])], 'Beitrag: die Neuberechnung wartet an der Beitragssperre');
    T::same($value('SELECT COUNT(*) FROM cms_community_reactions WHERE post_id = ?', $post), $value('SELECT reaction_count FROM cms_community_posts WHERE id = ?', $post), 'Beitrag: reaction_count enthält die Reaktion aus der Wartezeit');

    // Forum: eine Antwort in Forum B wird veröffentlicht, während das Forum gesperrt ist.
    $hiddenB = $reply($topics[4], 'hidden');
    $db->execute('UPDATE cms_community_forums SET post_count = post_count + 3 WHERE id = ?', [$b]);
    [$waits, $result] = $holdThen('SELECT id FROM cms_community_forums WHERE id = ? FOR UPDATE', $b, 'SELECT id, topic_count, post_count', static function (\PDO $hold) use ($hiddenB, $topics, $b): void {
        $hold->prepare("UPDATE cms_community_posts SET status = 'published' WHERE id = ?")->execute([$hiddenB]);
        $hold->prepare('UPDATE cms_community_topics SET reply_count = reply_count + 1 WHERE id = ?')->execute([$topics[4]]);
        $hold->prepare('UPDATE cms_community_forums SET post_count = post_count + 1 WHERE id = ?')->execute([$b]);
    }, $b);
    T::same([true, []], [$waits, cdbProcessProblems([$result])], 'Forum: die Neuberechnung wartet an der Forensperre');
    T::same((int) cdbScalar($db, "SELECT COUNT(*) FROM cms_community_posts p JOIN cms_community_topics t ON t.id = p.topic_id WHERE p.forum_id = ? AND p.status = 'published' AND t.status = 'published'", [$b]), $value('SELECT post_count FROM cms_community_forums WHERE id = ?', $b), 'Forum: post_count enthält die Antwort aus der Wartezeit');

    // Mitglied: es reagiert in Forum A, während seine Statistikzeile gesperrt ist; die Neuberechnung läuft für Forum B.
    $member = $users[0];
    $hiddenA = $reply($topics[0], 'hidden') ?: $reply($topics[0], 'pending');
    $author = $value('SELECT user_id FROM cms_community_posts WHERE id = ?', $hiddenA);
    $db->execute('UPDATE cms_community_user_stats SET reactions_given = reactions_given + 2 WHERE user_id = ?', [$member]);
    [$waits, $result] = $holdThen('SELECT user_id FROM cms_community_user_stats WHERE user_id = ? FOR UPDATE', $member, 'SELECT user_id FROM cms_community_user_stats WHERE user_id IN', static function (\PDO $hold) use ($hiddenA, $member, $author, $topics): void {
        $hold->prepare("INSERT INTO cms_community_reactions (post_id, user_id, reaction, created_at) VALUES (?, ?, 'like', '2026-04-01 00:00:00')")->execute([$hiddenA, $member]);
        $hold->prepare('UPDATE cms_community_posts SET reaction_count = reaction_count + 1 WHERE id = ?')->execute([$hiddenA]);
        $hold->prepare('UPDATE cms_community_topics SET reaction_count = reaction_count + 1 WHERE id = ?')->execute([$topics[0]]);
        $hold->prepare('UPDATE cms_community_user_stats SET reactions_received = reactions_received + 1 WHERE user_id = ?')->execute([$author]);
        $hold->prepare('UPDATE cms_community_user_stats SET reactions_given = reactions_given + 1 WHERE user_id = ?')->execute([$member]);
    }, $b);
    T::same([true, []], [$waits, cdbProcessProblems([$result])], 'Mitglied: die Neuberechnung wartet an der Statistiksperre');
    T::same($value('SELECT COUNT(*) FROM cms_community_reactions WHERE user_id = ?', $member), $value('SELECT reactions_given FROM cms_community_user_stats WHERE user_id = ?', $member), 'Mitglied: reactions_given enthält die Reaktion aus der Wartezeit');
    T::same([], communityAudit($db, gmdate('Y-m-d H:i:s')), 'nach allen vier Abläufen stimmig');

    // Rücknahme: Scheitert das Schreiben des Themas, bleiben auch seine Beitragszähler unverändert (eine Transaktion je Thema).
    $post = $reply($topics[3], 'published');
    $db->execute('UPDATE cms_community_posts SET reaction_count = reaction_count + 3 WHERE id = ?', [$post]);
    $db->execute('UPDATE cms_community_topics SET reply_count = reply_count + 2 WHERE id = ?', [$topics[3]]);
    $drifted = $value('SELECT reaction_count FROM cms_community_posts WHERE id = ?', $post);
    $db->failOn = ['/^UPDATE cms_community_topics SET reply_count/'];
    $thrown = null;
    try {
        (new CounterRecount($db))->run($b);
    } catch (\Throwable $e) {
        $thrown = $e;
    }
    $db->failOn = [];
    T::check($thrown instanceof \PDOException, 'Rücknahme: der Fehler erreicht den Aufrufer', $thrown === null ? 'kein Fehler' : $thrown::class);
    T::same($drifted, $value('SELECT reaction_count FROM cms_community_posts WHERE id = ?', $post), 'Rücknahme: der Beitragszähler des Themas ist mit zurückgenommen');
    $lock = JobLock::acquire(CounterRecount::LOCK, 60, 'test');
    T::check($lock !== null, 'Rücknahme: die Sperre ist wieder frei');
    $lock?->release();
    (new CounterRecount($db))->run();
    T::same([], communityAudit($db, gmdate('Y-m-d H:i:s')), 'Rücknahme: der nächste Lauf stellt alles her');
    $db->dispose();
});

cdbSection('counters-recount-race', 'counters-recount-race: Neuberechnung neben Antworten, Reaktionen, Verschieben und Löschen (W4.6)', static function (): void {
    $db = MariaDbTestDatabase::create();
    $world = cdbRcWorld($db, 6);
    $mod = $db->user(['role' => 'moderator']);
    communityRecount($db, gmdate('Y-m-d H:i:s'));
    $set = CDB_NOLIMIT_SETTINGS;
    $users = $world['users'];
    $topics = $world['topics'];
    $posts = static fn (int $topic): array => array_map('intval', $db->execute("SELECT id FROM cms_community_posts WHERE topic_id = ? AND status = 'published' ORDER BY id", [$topic])->fetchAll(\PDO::FETCH_COLUMN));
    $jobs = static fn (int $round): array => [
        ['action' => 'community.recount', 'args' => ['rounds' => 4], 'settings' => $set],
        ['action' => 'post.reply', 'args' => ['user' => $users[0], 'topic' => $topics[2], 'body' => 'Runde ' . $round . ', Antwort A'], 'settings' => $set],
        ['action' => 'post.reply', 'args' => ['user' => $users[1], 'topic' => $topics[8], 'body' => 'Runde ' . $round . ', Antwort B'], 'settings' => $set],
        ['action' => 'reaction.sweep', 'args' => ['user' => $users[2], 'posts' => array_merge($posts($topics[2]), $posts($topics[8])), 'steps' => ['like', 'remove', 'love']], 'settings' => $set],
        ['action' => 'reaction.sweep', 'args' => ['user' => $users[3], 'posts' => array_merge($posts($topics[0]), $posts($topics[11])), 'steps' => ['love', 'remove', 'like', 'remove']], 'settings' => $set],
        ['action' => 'mod.move-topic', 'args' => ['user' => $mod, 'topic' => $topics[3], 'forum' => $round === 1 ? $world['b'] : $world['a'], 'stub' => false], 'settings' => $set],
        ['action' => 'post.delete', 'args' => ['user' => $mod, 'post' => $posts($topics[4 + $round])[1]], 'settings' => $set],
    ];

    // Runde 1 mit Drift: danach stimmt alles, egal in welcher Reihenfolge Buchungen und Neuberechnung liefen.
    cdbRcDrift($db);
    $results = cdbRace($db, $jobs(1));
    T::same([], cdbProcessProblems($results), 'Runde 1: keine Ausnahme, kein db_error, keine offene Transaktion');
    T::same(true, !empty($results[0]['result']['success']) && !in_array(null, (array) ($results[0]['result']['rounds'] ?? [null]), true), 'Runde 1: alle vier Neuberechnungen liefen', json_encode($results[0]['result'] ?? $results[0]));
    T::check(array_sum((array) (($results[0]['result']['rounds'] ?? [])[0] ?? [])) > 0, 'Runde 1: die erste Neuberechnung korrigierte die Drift');
    cdbCtAudit($db, 'Runde 1 (Drift, Neuberechnung gegen Buchungen)');

    // Runde 2 ohne Drift: Die Neuberechnung darf nichts finden. Fände sie etwas, hätte sie eine Buchung halb gesehen.
    $pre = (new CounterRecount($db))->run(null, true);
    T::same([0, 0, 0, 0], array_values($pre['changed']), 'nach Runde 1: Trockenlauf ohne Abweichung', implode(' | ', $pre['examples']));
    $results = cdbRace($db, $jobs(2));
    T::same([], cdbProcessProblems($results), 'Runde 2: keine Ausnahme, kein db_error, keine offene Transaktion');
    T::same(array_fill(0, 4, ['topics' => 0, 'posts' => 0, 'forums' => 0, 'members' => 0]), $results[0]['result']['rounds'] ?? null, 'Runde 2: keine Neuberechnung fand eine Abweichung', json_encode($results[0]['result'] ?? $results[0]));
    cdbCtAudit($db, 'Runde 2 (ohne Drift)');
    $db->dispose();
});

cdbSection('counters-recount-hint', 'counters-recount-hint: Hinweis „Community-Zähler neu berechnen“ nach Update von < 4.3.0 (Audit 4.3 F7-8)', static function (): void {
    $db = MariaDbTestDatabase::create();
    $setting = static fn (string $name): ?string => ($value = cdbScalar($db, 'SELECT option_value FROM cms_settings WHERE option_name = ?', [$name])) === null || $value === false ? null : (string) $value;
    $marker = static function (string $value) use ($db): void {
        $db->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('capabilities_v28', ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", [$value]);
    };

    T::same(false, RecountHint::pending($db), 'ohne Marker capabilities_v28: kein Hinweis');
    $marker('2026-12-15 08:00:00');
    T::same(false, RecountHint::pending($db), 'Marker, aber keine Beiträge: kein Hinweis');
    $world = cdbRcWorld($db, 1);
    T::same(true, RecountHint::pending($db), 'Beiträge vom 2026-01-01, älter als der Marker: Hinweis');
    $marker('2025-01-01 00:00:00');
    T::same(false, RecountHint::pending($db), 'frische 4.3-Installation (Marker vor allen Beiträgen): kein Hinweis');
    $marker('kaputt');
    T::same(false, RecountHint::pending($db), 'unlesbarer Marker: kein Hinweis');
    $marker('2026-12-15 08:00:00');

    $service = new CounterRecount($db, static fn (): int => (int) strtotime('2036-06-01 12:00:00 UTC'));
    $service->run(null, true);
    T::same([true, null], [RecountHint::pending($db), $setting(RecountHint::LAST_RUN)], 'Trockenlauf: Hinweis bleibt, kein Zeitpunkt');
    $service->run($world['a']);
    T::same([true, null], [RecountHint::pending($db), $setting(RecountHint::LAST_RUN)], '--forum: Hinweis bleibt, kein Zeitpunkt');
    $held = JobLock::acquire(CounterRecount::LOCK, 60, 'test');
    T::same([null, true], [$service->run(), RecountHint::pending($db)], 'belegte Sperre: kein Lauf, Hinweis bleibt');
    $held->release();
    T::check(is_array($service->run()), 'vollständiger Lauf');
    T::same([false, '2036-06-01 12:00:00', '2036-06-01 12:00:00'], [RecountHint::pending($db), RecountHint::lastRun($db), $setting(RecountHint::LAST_RUN)], 'vollständiger Lauf beendet den Hinweis und hält die Zeit (UTC, Uhr des Dienstes) fest');

    $db->execute('DELETE FROM cms_settings WHERE option_name = ?', [RecountHint::LAST_RUN]);
    T::same(true, RecountHint::pending($db), 'ohne Zeitpunkt wieder offen');
    RecountHint::dismiss($db, 7, 2000000000);
    $dismissed = json_decode((string) $setting(RecountHint::DISMISSED), true);
    T::same([false, 7, '2033-05-18 03:33:20'], [RecountHint::pending($db), $dismissed['user_id'] ?? null, $dismissed['at'] ?? null], 'ausgeblendet: kein Hinweis, Konto und Zeit festgehalten');
    RecountHint::dismiss($db, 8, 2000000060);
    T::same([1, 8], [(int) cdbScalar($db, 'SELECT COUNT(*) FROM cms_settings WHERE option_name = ?', [RecountHint::DISMISSED]), json_decode((string) $setting(RecountHint::DISMISSED), true)['user_id'] ?? null], 'erneutes Ausblenden überschreibt die eine Zeile');
    $db->execute('DELETE FROM cms_settings WHERE option_name = ?', [RecountHint::DISMISSED]);

    // Rückfall für Läufe unter 4.3.0 bis 4.3.2: Audit-Einträge der Konsole (Form wie Application::recordAudit).
    $db->execute('CREATE TABLE cms_audit_log (id BIGINT AUTO_INCREMENT PRIMARY KEY, action VARCHAR(100), metadata LONGTEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
    foreach ([
        ['{"status":"ok","options":{"dry-run":true,"json":true}}', 'Trockenlauf im Audit'],
        ['{"status":"ok","options":{"forum":"3"}}', '--forum im Audit'],
        ['{"status":"busy","options":[]}', 'belegte Sperre im Audit'],
        ['kein JSON', 'unlesbare Metadaten'],
    ] as [$metadata, $label]) {
        $db->execute("INSERT INTO cms_audit_log (action, metadata) VALUES ('cli.community:recount', ?)", [$metadata]);
        T::same(true, RecountHint::pending($db), $label . ': Hinweis bleibt');
    }
    $db->execute("INSERT INTO cms_audit_log (action, metadata) VALUES ('cli.community:recountx', ?)", ['{"status":"ok","options":[]}']);
    T::same(true, RecountHint::pending($db), 'andere Aktion zählt nicht');
    $db->execute("INSERT INTO cms_audit_log (action, metadata) VALUES ('cli.community:recount', ?)", ['{"status":"ok","options":{"json":true}}']);
    T::same(false, RecountHint::pending($db), 'vollständiger Lauf im Audit (4.3.0 bis 4.3.2): kein Hinweis');
    $db->execute('DELETE FROM cms_audit_log');
    T::same(true, RecountHint::pending($db), 'Audit gelöscht: wieder offen');

    // Ausweg CMS_COMMUNITY_RECOUNT_HINT = false in eigenen Prozessen (die Konstante lässt sich hier nicht zurücknehmen).
    [$off, $on] = cdbRace($db, [
        ['action' => 'community.recount-hint', 'args' => ['off' => true]],
        ['action' => 'community.recount-hint', 'args' => []],
    ]);
    T::same([false, true], [$off['result']['pending'] ?? null, $on['result']['pending'] ?? null], 'CMS_COMMUNITY_RECOUNT_HINT = false schaltet den Hinweis ab, ohne Konstante bleibt er', json_encode([$off, $on]));
    $db->dispose();
});

cdbSection('counters-delete', 'counters-delete: Antwort löschen hebt die Lösung auf und bestimmt has_attachments neu; Antwort im wartenden Thema zählt erst mit der Freigabe (Befunde W4.6)', static function (): void {
    // Bis 4.2 buchte PostService::deleteLocked() die Zähler selbst: Eine gelöschte Lösung blieb Lösung, und `has_attachments` blieb
    // gesetzt, obwohl der gelöschte Beitrag den einzigen Anhang trug. Seit 4.3.0 bucht es wie das Ausblenden über CounterBook.
    $w = new CdbWorld(CDB_NOLIMIT_SETTINGS);
    $db = $w->db;
    $mod = $db->user(['role' => 'moderator']);
    $starter = $db->user();
    $author = $db->user();
    $forum = cdbOpenForum($db);
    [$topic, $posts] = cdbCtSeed($db, $forum, $starter, [[$author, 'published'], [$author, 'published'], [$starter, 'published']], '2026-01-01 00:00:00');
    $db->execute("UPDATE cms_community_topics SET solution_post_id = ?, solved_at = '2026-02-01 00:00:00', solved_by = ? WHERE id = ?", [$posts[1], $starter, $topic]);
    $db->attachment(['post' => $posts[2], 'user' => $author]);
    communityRecount($db, gmdate('Y-m-d H:i:s'));
    T::same([], communityAudit($db), 'Ausgangslage stimmig');
    T::same([1, 1], [(int) cdbScalar($db, 'SELECT solutions_count FROM cms_community_user_stats WHERE user_id = ?', [$author]), (int) cdbScalar($db, 'SELECT has_attachments FROM cms_community_topics WHERE id = ?', [$topic])], 'Voraussetzung: Lösung von $author, Anhang im Thema');

    T::same(true, $w->posts->delete($mod, $posts[1])['success'] ?? null, 'Moderation löscht die Lösung');
    T::same([null, null, null], array_values((array) $db->execute('SELECT solution_post_id, solved_at, solved_by FROM cms_community_topics WHERE id = ?', [$topic])->fetch(\PDO::FETCH_ASSOC)), 'Lösung aufgehoben (alle drei Spalten)');
    T::same(0, (int) cdbScalar($db, 'SELECT solutions_count FROM cms_community_user_stats WHERE user_id = ?', [$author]), 'solutions_count des Autors sinkt');
    T::same([], communityAudit($db), 'nach dem Löschen der Lösung stimmig');

    T::same(true, $w->posts->delete($author, $posts[2])['success'] ?? null, 'Autor löscht den Beitrag mit dem einzigen Anhang');
    T::same(0, (int) cdbScalar($db, 'SELECT has_attachments FROM cms_community_topics WHERE id = ?', [$topic]), 'has_attachments neu bestimmt');
    T::same([], communityAudit($db), 'nach dem Löschen des Anhang-Beitrags stimmig');

    T::same(true, $w->posts->delete($starter, $posts[3])['success'] ?? null, 'letzte Antwort gelöscht');
    T::same([(int) $posts[0], 0], [(int) cdbScalar($db, 'SELECT last_post_id FROM cms_community_topics WHERE id = ?', [$topic]), (int) cdbScalar($db, 'SELECT reply_count FROM cms_community_topics WHERE id = ?', [$topic])], 'last_post_id zurück auf den Themenstart, keine Antwort mehr');
    T::same([], communityAudit($db), 'nach dem Löschen der letzten Antwort stimmig');
    $db->dispose();

    // Antwort in einem wartenden Thema: Bis 4.2 zählte sie beim Autor sofort mit (S1 verlangt ein veröffentlichtes Thema) und bei der
    // Freigabe des Themas ein zweites Mal; das alte Löschen zog ohne Rücksicht auf den Themenstatus ab und verdeckte das.
    $w = new CdbWorld();   // new_member_approval_posts = 2: das Thema eines neuen Mitglieds wartet
    $db = $w->db;
    $newbie = $db->user();
    $mod = $db->user(['role' => 'moderator']);
    $forum = $db->forum();
    (new \CMS\Services\Community\Repository\ForumRepository($db))->savePermissions($forum, [
        ['subject_type' => 'role', 'subject_key' => 'member', 'permissions' => ['read' => 1, 'create_topic' => 1, 'reply' => 1]],
    ], gmdate('Y-m-d H:i:s'));
    $postCount = static fn (int $user): int => (int) cdbScalar($db, 'SELECT COALESCE(MAX(post_count), 0) FROM cms_community_user_stats WHERE user_id = ?', [$user]);
    $pending = $w->topics->create($newbie, $forum, 'Wartendes Thema', 'Wartender Themenstart');
    T::same('pending', $pending['status'] ?? null, 'Vorbedingung: das Thema wartet auf Freigabe');
    $topic = (int) $pending['topic_id'];
    $w->at(60);
    $reply = $w->posts->reply($mod, $topic, 'Antwort der Moderation');
    T::same(['published', 0], [$reply['status'] ?? null, $postCount($mod)], 'Antwort im wartenden Thema: veröffentlicht, zählt beim Autor nicht (S1)');
    T::same([], communityAudit($db), 'nach der Antwort im wartenden Thema stimmig');
    $w->at(120);
    T::same(true, cdbModeration($w)->approveTopic($mod, $topic)['success'] ?? null, 'Moderation gibt das Thema frei');
    T::same([1, 1], [$postCount($mod), $postCount($newbie)], 'nach der Freigabe zählt jeder Beitrag genau einmal');
    T::same([], communityAudit($db), 'nach der Freigabe stimmig');
    $db->dispose();
});
