<?php
/**
 * Abschnitte zu den Zählern über den ganzen Lebenszyklus (Audit AP-10.3): Antworten, Reaktionen, Verschieben, Löschen,
 * Papierkorb und DSGVO-Löschung, jeweils parallel in mehreren Prozessen. Orakel nach jedem Schritt `communityAudit()`
 * (`TESTS/lib/CommunityAudit.php`, Neuberechnung aller Zähler per COUNT) und `cdbAudit()`, dazu die Obergrenze der Zähler
 * (ein Unterlauf einer UNSIGNED-Spalte endete bei 4.294.967.295 statt bei 0).
 *
 *  counters-lifecycle   vier Runden mit je 6 bis 8 Prozessen: Verschieben, Antworten und Reaktionen; Antwort und Thema löschen
 *                       gegen Reaktionen und Antworten; Papierkorb zurück und zurückverschieben; Anonymisieren und Beiträge
 *                       löschen (`erase_mode`) gegen Reaktionen auf die Beiträge des Mitglieds und dessen eigene Reaktionen
 *  counters-floor       Zähler bereits auf 0 (Drift): Antwort löschen, Reaktion entfernen, Thema löschen, Verschieben und
 *                       DSGVO-Löschung gelingen, kein Zähler läuft unter 0 (kein Fehler 1690, kein Umlauf); `communityRecount()`
 *                       stellt den Abgleich wieder her
 *  counters-erase-pair  8 DSGVO-Löschungen gleichzeitig (6 Runden), die Mitglieder haben Beiträge der anderen bearbeitet und
 *                       zuletzt geantwortet: alle gelingen (kein Deadlock nach außen), kein Bezug bleibt, Zähler stimmen
 *                       (Audit AP-10, TMP-AP10-9)
 *  counters-erase-lock  fester Ablauf zweier Verbindungen: die zweite hält einen Beitrag, den das Mitglied bearbeitet hat, und sperrt
 *                       danach einen unbeteiligten Beitrag mit kleinerer ID; die Löschung sperrt nur ihre Zeilen, es entsteht kein
 *                       Deadlock und sie gelingt (TMP-AP10-9)
 *  counters-erase-race  fester Ablauf zweier Verbindungen: die DSGVO-Löschung entfernt eine Reaktion, die das Mitglied in derselben
 *                       Zeit selbst zurücknimmt; der Zähler sinkt genau einmal (Audit AP-10, TMP-AP10-8)
 *
 * Geladen von `run.php` (nutzt `cdbSection()`, `CdbWorld`, `cdbSpawn()`, `cdbFinish()`, `cdbRace()`, `cdbProcessProblems()`,
 * `cdbOpenForum()`); Worker-Aktionen in `actions-counters.php`. Die Hilfen aus `sections-moderation.php` stehen beim Laden dieser
 * Datei noch nicht bereit (alphabetische Reihenfolge, die Abschnitte laufen sofort); Thema, Ergebnis und Moderationsdienst baut
 * diese Datei deshalb selbst.
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/CommunityAudit.php';

use CMS\Services\Community\CommunityPrivacy;
use CMS\Services\Community\Service\CounterBook;
use CMS\Services\Community\Service\ModerationService;
use CMS\Services\Community\Service\ReactionService;
use CMS\Services\Community\Service\TopicTrashService;

/** Zählerspalten je Tabelle (alle UNSIGNED). */
const CDB_COUNTER_COLUMNS = [
    'community_forums' => ['topic_count', 'post_count'],
    'community_topics' => ['reply_count', 'reaction_count'],
    'community_posts' => ['reaction_count'],
    'community_user_stats' => ['topic_count', 'post_count', 'reactions_received', 'reactions_given', 'solutions_count'],
];

/**
 * Zähler über der Grenze `$ceiling` als `tabelle.spalte = wert` (ein Unterlauf ergäbe einen Wert nahe 2^32).
 *
 * @return list<string>
 */
function cdbCounterWraps(MariaDbTestDatabase $db, int $ceiling = 100000): array
{
    $problems = [];
    foreach (CDB_COUNTER_COLUMNS as $table => $columns) {
        foreach ($columns as $column) {
            $max = (int) cdbScalar($db, "SELECT COALESCE(MAX({$column}), 0) FROM cms_{$table}");
            if ($max > $ceiling) {
                $problems[] = $table . '.' . $column . ' = ' . $max;
            }
        }
    }

    return $problems;
}

/** Orakel, `cdbAudit()` und Obergrenze als je eine Prüfung. */
function cdbCtAudit(MariaDbTestDatabase $db, string $label): void
{
    T::same([], communityAudit($db, gmdate('Y-m-d H:i:s')), $label . ': communityAudit() grün (alle Zähler = Neuberechnung)');
    T::same([], cdbAudit($db), $label . ': cdbAudit() grün');
    T::same([], cdbCounterWraps($db), $label . ': kein Zähler unter 0 gelaufen (kein Umlauf)');
}

/** Ergebnis als `ok`, `unchanged` oder Fehlercode. */
function cdbCtOutcome(array $result): string
{
    if (empty($result['success'])) {
        return (string) ($result['error'] ?? ($result['exception'] ?? '?'));
    }

    return ($result['changed'] ?? true) === false ? 'unchanged' : 'ok';
}

/**
 * Thema mit erstem Beitrag und Antworten `[[user, status], …]` (Zeiten ab `$at`, je eine Sekunde Abstand).
 *
 * @param list<array{0: int, 1: string}> $replies
 * @return array{0: int, 1: list<int>}
 */
function cdbCtSeed(MariaDbTestDatabase $db, int $forum, int $starter, array $replies, string $at): array
{
    $base = (int) strtotime($at . ' UTC');
    $topic = $db->topic(['forum' => $forum, 'user' => $starter, 'created_at' => gmdate('Y-m-d H:i:s', $base)]);
    $ids = [$db->post(['topic' => $topic, 'user' => $starter, 'first' => true, 'created_at' => gmdate('Y-m-d H:i:s', $base)])];
    foreach ($replies as $i => [$user, $status]) {
        $ids[] = $db->post(['topic' => $topic, 'user' => $user, 'status' => $status, 'created_at' => gmdate('Y-m-d H:i:s', $base + $i + 1)]);
    }
    $db->execute('UPDATE cms_community_topics SET first_post_id = ? WHERE id = ?', [$ids[0], $topic]);

    return [$topic, $ids];
}

/** Lädt die Klassen der Abläufe im Hauptprozess (sonst gälte eine Gegenprobe in `TESTS/community-mutants` als nie angewendet). */
function cdbCtPreload(): void
{
    foreach ([CommunityPrivacy::class, TopicTrashService::class, ReactionService::class, ModerationService::class, CounterBook::class] as $class) {
        class_exists($class);
    }
}

/**
 * Steht eine Anweisung, die mit `$prefix` beginnt, in der Prozessliste und 300 ms später noch immer (sie wartet)? INNODB_TRX
 * meldete den Wartezustand nicht verlässlich (zwischengespeichert, `trx_state` RUNNING ohne Anweisung); MySQL 8.0 kennt `time_ms` nicht.
 */
function cdbCtWaits(MariaDbTestDatabase $db, string $prefix): bool
{
    $running = static fn (): array => array_map('intval', array_column(array_filter(
        $db->execute('SELECT id, info FROM information_schema.PROCESSLIST WHERE db = ? AND id <> CONNECTION_ID()', [$db->databaseName])->fetchAll(\PDO::FETCH_ASSOC),
        static fn (array $row): bool => str_starts_with((string) $row['info'], $prefix)
    ), 'id'));
    $first = $running();
    if ($first === []) {
        return false;
    }
    usleep(300000);

    return array_intersect($first, $running()) !== [];
}

/** Ergebnisse als `aktion:ergebnis` (für Hinweise). */
function cdbCtSummary(array $results): string
{
    return implode(', ', array_map(static fn (array $r): string => ($r['action'] ?? '?') . ':' . cdbCtOutcome((array) ($r['result'] ?? ['success' => false, 'error' => $r['exception'] ?? '?'])), $results));
}

/** IDs der veröffentlichten Beiträge eines Themas oder eines Autors. @return list<int> */
function cdbCtPosts(MariaDbTestDatabase $db, string $column, int $id): array
{
    return array_map('intval', $db->execute("SELECT id FROM cms_community_posts WHERE {$column} = ? AND status = 'published' ORDER BY id", [$id])->fetchAll(\PDO::FETCH_COLUMN));
}

cdbSection('counters-lifecycle', 'counters-lifecycle: Zähler über Verschieben, Löschen, Papierkorb und DSGVO-Löschung unter Parallelität (AP-10.3)', static function (): void {
    cdbCtPreload();
    $db = MariaDbTestDatabase::create();
    $mod = $db->user(['role' => 'moderator']);
    $s = $db->user();
    $m = [];
    for ($i = 1; $i <= 6; $i++) {
        $m[$i] = $db->user();
    }
    $a = cdbOpenForum($db);
    $b = cdbOpenForum($db);
    [$topic, $tPosts] = cdbCtSeed($db, $a, $s, [[$m[1], 'published'], [$m[2], 'published']], '2036-01-01 00:00:00');
    [$other, $oPosts] = cdbCtSeed($db, $a, $m[1], [[$m[3], 'published'], [$m[4], 'published']], '2036-01-02 00:00:00');
    foreach ([[$tPosts[0], $m[5]], [$tPosts[1], $m[6]], [$oPosts[0], $m[2]], [$oPosts[2], $m[1]]] as [$post, $user]) {
        $db->reaction(['post' => $post, 'user' => $user]);
    }
    communityRecount($db, gmdate('Y-m-d H:i:s'));
    cdbCtAudit($db, 'Ausgangslage');
    $set = CDB_NOLIMIT_SETTINGS;
    $reply = static fn (int $user, int $topic, string $body): array => ['action' => 'post.reply', 'args' => ['user' => $user, 'topic' => $topic, 'body' => $body], 'settings' => $set];
    $sweep = static fn (int $user, array $posts, array $steps): array => ['action' => 'reaction.sweep', 'args' => ['user' => $user, 'posts' => $posts, 'steps' => $steps], 'settings' => $set];

    // Runde 1: Thema A → B verschieben, gleichzeitig Antworten in beiden Themen und Reaktionen auf beide.
    $results = cdbRace($db, [
        ['action' => 'mod.move-topic', 'args' => ['user' => $mod, 'topic' => $topic, 'forum' => $b, 'stub' => true], 'settings' => $set],
        $reply($m[3], $topic, 'Runde 1, Antwort von 3'),
        $reply($m[4], $topic, 'Runde 1, Antwort von 4'),
        $reply($m[6], $other, 'Runde 1, Antwort von 6'),
        $sweep($m[1], [$tPosts[0], $oPosts[0]], ['like', 'love', 'remove', 'like']),
        $sweep($m[4], $tPosts, ['like']),
        $sweep($m[2], [$oPosts[0], $oPosts[1]], ['remove', 'like', 'remove']),
        $sweep($m[5], [$tPosts[0], $tPosts[2]], ['remove', 'love']),
    ]);
    T::same([], cdbProcessProblems($results), 'Runde 1: keine Ausnahme, kein db_error, keine offene Transaktion');
    T::same(array_fill(0, 8, 'ok'), array_map(static fn (array $r): string => cdbCtOutcome((array) ($r['result'] ?? [])), $results), 'Runde 1: Verschieben, Antworten und Reaktionen gelingen', cdbCtSummary($results));
    cdbCtAudit($db, 'Runde 1 (Verschieben, Antworten, Reaktionen)');

    // Runde 2: eine Antwort mit Reaktionen löscht ihr Autor, das andere Thema die Moderation (Papierkorb); gleichzeitig Reaktionen
    // auf beide und eine Antwort in das gelöschte Thema (gelingt oder wird abgelehnt, nie db_error).
    $results = cdbRace($db, [
        ['action' => 'post.delete', 'args' => ['user' => $m[1], 'post' => $tPosts[1]], 'settings' => $set],
        ['action' => 'topic.delete', 'args' => ['user' => $mod, 'topic' => $other], 'settings' => $set],
        $sweep($m[3], [$tPosts[1], $oPosts[0], $oPosts[2]], ['like', 'love']),
        $sweep($m[5], [$tPosts[1]], ['like', 'remove', 'like']),
        $sweep($m[6], $oPosts, ['remove', 'like']),
        $reply($m[5], $other, 'Runde 2, Antwort ins gelöschte Thema'),
        $reply($m[2], $topic, 'Runde 2, Antwort von 2'),
    ]);
    T::same([], cdbProcessProblems($results), 'Runde 2: keine Ausnahme, kein db_error, keine offene Transaktion');
    T::same(['ok', 'ok'], [cdbCtOutcome((array) ($results[0]['result'] ?? [])), cdbCtOutcome((array) ($results[1]['result'] ?? []))], 'Runde 2: Antwort und Thema gelöscht', cdbCtSummary($results));
    T::same(['deleted', 'deleted'], [(string) cdbScalar($db, 'SELECT status FROM cms_community_posts WHERE id = ?', [$tPosts[1]]), (string) cdbScalar($db, 'SELECT status FROM cms_community_topics WHERE id = ?', [$other])], 'Runde 2: Antwort und Thema stehen auf deleted');
    T::info('Runde 2: ' . cdbCtSummary($results));
    cdbCtAudit($db, 'Runde 2 (Antwort und Thema löschen)');

    // Runde 3: das Thema aus dem Papierkorb zurückholen, das erste Thema zurück nach A verschieben; dazu Reaktionen und Antworten.
    $results = cdbRace($db, [
        ['action' => 'trash.restore', 'args' => ['user' => $mod, 'topic' => $other], 'settings' => $set],
        ['action' => 'mod.move-topic', 'args' => ['user' => $mod, 'topic' => $topic, 'forum' => $a, 'stub' => false], 'settings' => $set],
        $sweep($m[6], $oPosts, ['like', 'remove', 'like']),
        $sweep($m[4], cdbCtPosts($db, 'topic_id', $topic), ['love']),
        $reply($m[3], $topic, 'Runde 3, Antwort von 3'),
        $reply($m[5], $topic, 'Runde 3, Antwort von 5'),
    ]);
    T::same([], cdbProcessProblems($results), 'Runde 3: keine Ausnahme, kein db_error, keine offene Transaktion');
    T::same(['ok', 'ok'], [cdbCtOutcome((array) ($results[0]['result'] ?? [])), cdbCtOutcome((array) ($results[1]['result'] ?? []))], 'Runde 3: Zurückholen und Verschieben gelingen', cdbCtSummary($results));
    T::same('published', (string) cdbScalar($db, 'SELECT status FROM cms_community_topics WHERE id = ?', [$other]), 'Runde 3: Thema wieder veröffentlicht');
    cdbCtAudit($db, 'Runde 3 (Papierkorb zurück, zurückverschieben)');

    // Runde 4: DSGVO-Löschung zweier Mitglieder (anonymisieren und Beiträge löschen), gleichzeitig Reaktionen anderer auf ihre
    // Beiträge, eigene Reaktionen des ersten Mitglieds (noch angemeldet) und Antworten.
    $own1 = cdbCtPosts($db, 'user_id', $m[1]);
    $own4 = cdbCtPosts($db, 'user_id', $m[4]);
    $results = cdbRace($db, [
        ['action' => 'privacy.erase', 'args' => ['user' => $m[1]], 'settings' => $set + ['erase_mode' => 'anonymize']],
        ['action' => 'privacy.erase', 'args' => ['user' => $m[4]], 'settings' => $set + ['erase_mode' => 'delete']],
        $sweep($m[5], array_merge($own1, $own4), ['love', 'remove', 'like']),
        $sweep($m[1], cdbCtPosts($db, 'topic_id', $topic), ['remove', 'like', 'remove']),
        $sweep($m[6], $own4, ['like']),
        $reply($m[2], $topic, 'Runde 4, Antwort von 2'),
        $reply($m[3], $other, 'Runde 4, Antwort von 3'),
    ]);
    T::same([], cdbProcessProblems($results), 'Runde 4: keine Ausnahme, kein db_error, keine offene Transaktion');
    T::same(['ok', 'ok'], [cdbCtOutcome((array) ($results[0]['result'] ?? [])), cdbCtOutcome((array) ($results[1]['result'] ?? []))], 'Runde 4: beide Löschungen gelingen', cdbCtSummary($results));
    T::same([0, 0], [(int) cdbScalar($db, 'SELECT COUNT(*) FROM cms_community_posts WHERE user_id IN (?, ?)', [$m[1], $m[4]]), (int) cdbScalar($db, 'SELECT COUNT(*) FROM cms_community_topics WHERE user_id IN (?, ?)', [$m[1], $m[4]])], 'Runde 4: kein Beitrag und kein Thema verweist mehr auf die Mitglieder');
    T::info('Runde 4: ' . cdbCtSummary($results) . '; Reaktionen von 1 danach: ' . (int) cdbScalar($db, 'SELECT COUNT(*) FROM cms_community_reactions WHERE user_id = ?', [$m[1]]) . ', Statistikzeilen von 1 und 4: ' . (int) cdbScalar($db, 'SELECT COUNT(*) FROM cms_community_user_stats WHERE user_id IN (?, ?)', [$m[1], $m[4]]));
    cdbCtAudit($db, 'Runde 4 (DSGVO-Löschung)');
    $db->dispose();
});

cdbSection('counters-floor', 'counters-floor: Zähler bereits auf 0 (Drift): Löschen, Entfernen, Verschieben und DSGVO-Löschung bleiben bei 0 (AP-10.3)', static function (): void {
    cdbCtPreload();
    $w = new CdbWorld(CDB_NOLIMIT_SETTINGS);
    $db = $w->db;
    $mod = $db->user(['role' => 'moderator']);
    $s = $db->user();
    $u = $db->user();
    $v = $db->user();
    $a = cdbOpenForum($db);
    $b = cdbOpenForum($db);
    [$topic, $posts] = cdbCtSeed($db, $a, $s, [[$u, 'published'], [$v, 'published']], '2036-01-01 00:00:00');
    [$second, $secondPosts] = cdbCtSeed($db, $a, $u, [[$v, 'published']], '2036-01-02 00:00:00');
    foreach ([[$posts[0], $u], [$posts[1], $v], [$posts[2], $u], [$secondPosts[0], $v], [$secondPosts[1], $u]] as [$post, $user]) {
        $db->reaction(['post' => $post, 'user' => $user]);
    }
    communityRecount($db, gmdate('Y-m-d H:i:s'));
    // Drift: alle Zähler auf 0, obwohl Beiträge und Reaktionen bestehen.
    foreach (CDB_COUNTER_COLUMNS as $table => $columns) {
        $db->execute("UPDATE cms_{$table} SET " . implode(', ', array_map(static fn (string $c): string => "{$c} = 0", $columns)));
    }
    T::check(communityAudit($db, gmdate('Y-m-d H:i:s')) !== [], 'Gegenprobe: das Orakel meldet die Drift');
    $reactions = new ReactionService($db, $w->settings, null, static fn (?int $userId, string $action, array $context) => $w->access->can($userId, $action, $context), static function (): void {
    }, static fn (): array => ['allowed' => true, 'retry_after' => 0]);
    $noop = static function (mixed ...$args): void {
    };
    $steps = [
        'Reaktion entfernen' => static fn (): array => $reactions->remove($u, $posts[0]),
        'Antwort löschen (Moderation)' => static fn (): array => $w->posts->delete($mod, $posts[1]),
        'Thema verschieben' => static fn (): array => (new ModerationService($db, $w->settings, null, static fn (?int $userId, string $action, array $context) => $w->access->can($userId, $action, $context), $noop, static fn (?int $userId, array $context = []): array => $w->access->moderationScope($userId, $context), null))->moveTopic($mod, $second, $b, false),
        'Thema löschen (Moderation)' => static fn (): array => $w->topics->delete($mod, $topic),
        'Thema zurückholen' => static fn (): array => (new TopicTrashService($db, null, $noop, $noop, $noop))->restore($topic, $mod),
        'DSGVO-Löschung (anonymisieren)' => static function () use ($db, $u): array {
            (new CommunityPrivacy($db, \CMS\Services\Community\Support\Settings::fromArray(['erase_mode' => 'anonymize']), static function (array $ids): void {
            }))->erase($u);

            return ['success' => true];
        },
    ];
    foreach ($steps as $label => $step) {
        try {
            $result = $step();
        } catch (\Throwable $e) {
            $result = ['success' => false, 'error' => get_class($e) . ': ' . $e->getMessage()];
        }
        T::check(!empty($result['success']), $label . ': gelingt trotz Zähler 0 (kein Fehler 1690)', json_encode($result));
        T::same([], cdbCounterWraps($db), $label . ': kein Zähler unter 0 gelaufen');
    }
    T::same(0, (int) cdbScalar($db, 'SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = CONNECTION_ID()'), 'keine offene Transaktion');
    // Korrigierbar ist die Drift nur über eine Neuberechnung; das Produkt hat dafür kein Werkzeug (Audit AP-10, INFO-3).
    communityRecount($db, gmdate('Y-m-d H:i:s'));
    cdbCtAudit($db, 'nach communityRecount()');
    $db->dispose();
});

cdbSection('counters-erase-race', 'counters-erase-race: DSGVO-Löschung gegen gleichzeitiges Zurücknehmen derselben Reaktion, Zähler sinkt genau einmal (TMP-AP10-8)', static function (): void {
    cdbCtPreload();
    $db = MariaDbTestDatabase::create();
    $s = $db->user();
    $u = $db->user();
    $v = $db->user();
    $forum = cdbOpenForum($db);
    [$topic, $posts] = cdbCtSeed($db, $forum, $s, [[$v, 'published']], '2036-01-01 00:00:00');
    foreach ([[$posts[0], $u], [$posts[0], $v], [$posts[1], $u]] as [$post, $user]) {
        $db->reaction(['post' => $post, 'user' => $user]);
    }
    communityRecount($db, gmdate('Y-m-d H:i:s'));
    // Zweite Verbindung: hält die Reaktionszeile von $u auf dem ersten Beitrag, bis die Löschung an ihr wartet.
    $second = new MariaDbTestDatabase(MariaDbTestDatabase::connect($db->databaseName), $db->databaseName);
    $w = new CdbWorld(CDB_NOLIMIT_SETTINGS, null, $second);
    $reactions = new ReactionService($second, $w->settings, null, static fn (?int $userId, string $action, array $context) => $w->access->can($userId, $action, $context), static function (): void {
    }, static fn (): array => ['allowed' => true, 'retry_after' => 0]);
    $second->getPdo()->beginTransaction();
    $second->execute('SELECT * FROM cms_community_reactions WHERE post_id = ? AND user_id = ? FOR UPDATE', [$posts[0], $u])->fetchAll();
    $handle = cdbSpawn($db, [['action' => 'privacy.erase', 'args' => ['user' => $u], 'settings' => CDB_NOLIMIT_SETTINGS + ['erase_mode' => 'anonymize'], 'lockTimeout' => 20]]);
    touch($handle['dir'] . '/start');
    $waiting = false;
    $deadline = microtime(true) + 15;
    while (!$waiting && microtime(true) < $deadline) {
        usleep(5000);
        $waiting = cdbCtWaits($db, 'DELETE FROM cms_community_reactions');
    }
    T::check($waiting, 'die Löschung wartet an der gehaltenen Reaktionszeile');
    // Das Mitglied nimmt seine Reaktion zurück (innerhalb der offenen Transaktion; Transaction::run setzt einen Savepoint).
    $removed = $reactions->remove($u, $posts[0]);
    $second->getPdo()->commit();
    $results = cdbFinish($handle, false);
    T::same([], cdbProcessProblems($results), 'Löschung ohne Ausnahme und ohne offene Transaktion');
    T::same([true, true], [!empty($removed['success']), !empty($removed['changed'])], 'das Zurücknehmen gelingt und entfernt die Zeile', json_encode($removed));
    T::same(0, (int) cdbScalar($db, 'SELECT COUNT(*) FROM cms_community_reactions WHERE user_id = ?', [$u]), 'keine Reaktion des gelöschten Mitglieds bleibt');
    T::same([1, 1, 1], [
        (int) cdbScalar($db, 'SELECT reaction_count FROM cms_community_posts WHERE id = ?', [$posts[0]]),
        (int) cdbScalar($db, 'SELECT reaction_count FROM cms_community_topics WHERE id = ?', [$topic]),
        (int) cdbScalar($db, 'SELECT reactions_received FROM cms_community_user_stats WHERE user_id = ?', [$s]),
    ], 'Beitrag, Thema und Autor zählen die verbliebene Reaktion von $v (nicht doppelt abgezogen)');
    cdbCtAudit($db, 'counters-erase-race');
    unset($reactions, $w, $second);
    $db->dispose();
});

cdbSection('counters-erase-pair', 'counters-erase-pair: 8 DSGVO-Löschungen gleichzeitig mit gegenseitigen Bearbeitungen, 6 Runden: alle gelingen, kein Bezug bleibt (TMP-AP10-9)', static function (): void {
    cdbCtPreload();
    $db = MariaDbTestDatabase::create();
    $forum = cdbOpenForum($db);
    // 4.096 Beiträge eines unbeteiligten Mitglieds: Anweisungen ohne passenden Index lesen und sperren dann spürbar lange.
    $filler = $db->user();
    [$fillerTopic] = cdbCtSeed($db, $forum, $filler, [[$filler, 'published']], '2035-01-01 00:00:00');
    for ($i = 0; $i < 11; $i++) {
        $db->execute('INSERT INTO cms_community_posts (topic_id, forum_id, user_id, is_first_post, status, body, created_at, updated_at) SELECT topic_id, forum_id, user_id, 0, status, body, created_at, updated_at FROM cms_community_posts WHERE topic_id = ?', [$fillerTopic]);
    }
    for ($round = 0; $round < 6; $round++) {
        $members = [];
        for ($i = 0; $i < 8; $i++) {
            $members[] = $db->user();
        }
        $posts = [];
        foreach ($members as $i => $member) {
            [$topic, $ids] = cdbCtSeed($db, $forum, $member, [[$members[($i + 1) % 8], 'published'], [$members[($i + 2) % 8], 'published']], gmdate('Y-m-d H:i:s', strtotime('2036-01-01 00:00:00 UTC') + $round * 100 + $i * 10));
            // Bearbeitet hat jeweils das übernächste Mitglied; zuletzt geantwortet hat es auch.
            $db->execute('UPDATE cms_community_posts SET edited_by = ? WHERE topic_id = ?', [$members[($i + 2) % 8], $topic]);
            $db->execute('UPDATE cms_community_topics SET last_poster_id = ? WHERE id = ?', [$members[($i + 2) % 8], $topic]);
            $db->reaction(['post' => $ids[0], 'user' => $members[($i + 3) % 8]]);
            $posts = array_merge($posts, $ids);
        }
        // Zeitfolge gegen die ID-Folge: der Index nach Autor und Zeit sperrt die Beiträge eines Mitglieds in anderer Reihenfolge als
        // ein Durchlauf über den Primärschlüssel.
        $db->execute("UPDATE cms_community_posts SET created_at = '2036-06-01 00:00:00' - INTERVAL id SECOND WHERE id IN (" . implode(', ', $posts) . ')');
        communityRecount($db, gmdate('Y-m-d H:i:s'));
        $jobs = [];
        foreach ($members as $member) {
            $jobs[] = ['action' => 'privacy.erase', 'args' => ['user' => $member], 'settings' => CDB_NOLIMIT_SETTINGS + ['erase_mode' => 'anonymize']];
        }
        $results = cdbRace($db, $jobs);
        T::same([], cdbProcessProblems($results), 'Runde ' . $round . ': keine Ausnahme (Deadlock) erreicht den Aufrufer');
        $in = implode(', ', $members);
        T::same([0, 0, 0, 0], [
            (int) cdbScalar($db, "SELECT COUNT(*) FROM cms_community_posts WHERE user_id IN ({$in}) OR edited_by IN ({$in})"),
            (int) cdbScalar($db, "SELECT COUNT(*) FROM cms_community_topics WHERE user_id IN ({$in}) OR last_poster_id IN ({$in})"),
            (int) cdbScalar($db, "SELECT COUNT(*) FROM cms_community_reactions WHERE user_id IN ({$in})"),
            (int) cdbScalar($db, "SELECT COUNT(*) FROM cms_community_user_stats WHERE user_id IN ({$in})"),
        ], 'Runde ' . $round . ': kein Beitrag, Thema, keine Reaktion und Statistik verweist mehr auf die Mitglieder');
        cdbCtAudit($db, 'Runde ' . $round);
    }
    $db->dispose();
});

cdbSection('counters-erase-lock', 'counters-erase-lock: DSGVO-Löschung sperrt beim Anonymisieren nur die betroffenen Beiträge, kein Deadlock (TMP-AP10-9)', static function (): void {
    cdbCtPreload();
    $db = MariaDbTestDatabase::create();
    $forum = cdbOpenForum($db);
    $u = $db->user();
    $v = $db->user();
    // Beitrag $low (kleine ID) ist unbeteiligt; Beitrag $high gehört $v, bearbeitet hat ihn $u.
    [, $posts] = cdbCtSeed($db, $forum, $v, [[$v, 'published'], [$v, 'published'], [$v, 'published']], '2036-01-01 00:00:00');
    [$low, $high] = [$posts[0], $posts[3]];
    $db->execute('UPDATE cms_community_posts SET edited_by = ? WHERE id IN (?, ?)', [$u, $posts[2], $high]);
    communityRecount($db, gmdate('Y-m-d H:i:s'));
    $db->getPdo()->exec('CREATE TABLE cdb_weight (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, pad CHAR(32) NOT NULL) ENGINE=InnoDB');
    // Zweite Verbindung: schreibt viel (InnoDB rollt bei einem Deadlock die leichtere Transaktion zurück) und hält $high.
    $second = MariaDbTestDatabase::connect($db->databaseName);
    $second->exec('SET SESSION innodb_lock_wait_timeout = 20');
    $second->beginTransaction();
    for ($i = 0; $i < 20; $i++) {
        $second->exec("INSERT INTO cdb_weight (pad) VALUES ('" . implode("'), ('", array_fill(0, 100, str_repeat('x', 32))) . "')");
    }
    $second->query('SELECT id FROM cms_community_posts WHERE id = ' . $high . ' FOR UPDATE')->fetchAll();
    $handle = cdbSpawn($db, [['action' => 'privacy.erase', 'args' => ['user' => $u], 'settings' => CDB_NOLIMIT_SETTINGS + ['erase_mode' => 'anonymize'], 'lockTimeout' => 20]]);
    touch($handle['dir'] . '/start');
    $waiting = false;
    $deadline = microtime(true) + 15;
    while (!$waiting && microtime(true) < $deadline) {
        usleep(5000);
        $waiting = cdbCtWaits($db, 'UPDATE cms_community_posts SET edited_by');
    }
    T::check($waiting, 'die Löschung wartet an dem Beitrag, den das Mitglied bearbeitet hat');
    // Ein unbeteiligter Beitrag mit kleinerer ID bleibt frei, solange die Löschung nur ihre eigenen Zeilen sperrt.
    $lowLock = 'ok';
    try {
        $second->query('SELECT id FROM cms_community_posts WHERE id = ' . $low . ' FOR UPDATE')->fetchAll();
    } catch (\PDOException $e) {
        $lowLock = (string) ($e->errorInfo[1] ?? $e->getCode());
    }
    if ($second->inTransaction()) {
        $second->commit();
    }
    $results = cdbFinish($handle, false);
    T::same('ok', $lowLock, 'die zweite Verbindung sperrt den unbeteiligten Beitrag ohne Deadlock');
    T::same([], cdbProcessProblems($results), 'die Löschung erreicht keine Ausnahme (kein Deadlock nach außen)');
    T::same(0, (int) cdbScalar($db, 'SELECT COUNT(*) FROM cms_community_posts WHERE edited_by = ?', [$u]), 'kein Beitrag nennt das Mitglied noch als Bearbeiter');
    cdbCtAudit($db, 'counters-erase-lock');
    unset($second);
    $db->dispose();
});
