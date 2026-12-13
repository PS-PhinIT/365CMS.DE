<?php
/**
 * Anbindung der Interaktion an Hooks, Cron, Sitemap und Router über `CommunityListeners` (Audit AP-11, TMP-AP11-2).
 *
 * Bis 4.2.0 meldete niemand die Listener an: ein neues Thema oder eine Antwort legte weder Auto-Abo noch Zustellauftrag an, der Cron
 * stellte nichts zu, der Suchindex entstand nie, und der Abmeldelink der Mails lief ins Leere. Diese Fälle feuern die echten
 * Ereignisse über `Hooks` und prüfen die Wirkung in der Welt (`CnWorld`); die Dienst-Singletons zeigen dafür auf die Welt.
 * Die Anmeldung hinter dem Modul-Gate prüft `TESTS/community-settings`.
 *
 * Geladen von `run.php` am Ende.
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Community\CommunityListeners;
use CMS\Services\Community\Http\UnsubscribeController;
use CMS\Services\Community\Service\AccessDecision;
use CMS\Services\Community\Service\CommunitySearch;
use CMS\Services\Community\Service\NotificationDispatcher;
use CMS\Services\Community\Service\SubscriptionService;
use CMS\Services\Community\Support\Events;
use CMS\Services\Media\MediaUsageIndex;

/** Router-Attrappe: zeichnet `addRoute()` auf. */
final class CnRouteRecorder
{
    /** @var list<array{0: string, 1: string, 2: callable}> */
    public array $routes = [];

    public function addRoute(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = [$method, $pattern, $handler];
    }
}

T::run('Anbindung (AP-11): Thema und Antwort über Hooks ⇒ Auto-Abo, Zustellauftrag, Suchindex vorgemerkt; Mail-Cron stellt zu, ohne Leserecht nichts', static function (): void {
    $w = new CnWorld();
    $search = new CommunitySearch(
        $w->db,
        $w->settings,
        static fn (): int => (int) $w->time['now'],
        static fn (?int $u, string $a, array $c): AccessDecision => $w->access->can($u, $a, $c),
        static fn (?int $u): array => $w->access->readableForumIds($u),
        null,
        static fn (): ?string => null
    );
    cnSingleton(SubscriptionService::class, $w->subs);
    cnSingleton(NotificationDispatcher::class, $w->dispatcher);
    cnSingleton(CommunitySearch::class, $search);
    try {
        CommunityListeners::register();
        foreach ([Events::TOPIC_CREATED, Events::POST_CREATED, Events::POST_APPROVED, Events::SOLUTION_MARKED, Events::USER_BANNED, 'cms_cron_mail_queue', 'cms_cron_hourly', MediaUsageIndex::REGISTER_ACTION, 'register_routes'] as $hook) {
            T::check(Hooks::hasAction($hook), "angemeldet: {$hook}");
        }
        T::check(Hooks::getCallbacks('cms_sitemap_entries', 'filter') !== [], 'angemeldet: Filter cms_sitemap_entries');

        Hooks::doAction(Events::TOPIC_CREATED, $w->topic, $w->forum, $w->author, 'published', $w->first);
        T::same('instant', $w->subs->status($w->author, 'topic', $w->topic)['mode'] ?? null, 'TOPIC_CREATED: Auto-Abo des Starters');

        $replier = $w->member();
        $outsider = $w->member();
        $w->subscribe($outsider);

        $post = $w->post($w->topic, $replier, 'Antwort über den Hook');
        Hooks::doAction(Events::POST_CREATED, $post, $w->topic, $replier, 'published');
        T::same('instant', $w->subs->status($replier, 'topic', $w->topic)['mode'] ?? null, 'POST_CREATED: Auto-Abo des Antwortenden');
        T::same([['new_topic', $w->first], ['reply', $post]], array_map(static fn (array $r): array => [$r['kind'], (int) $r['post_id']], $w->db->rows('community_notify_queue', [], 'id')), 'TOPIC_CREATED und POST_CREATED: je ein Zustellauftrag');

        $pending = (new ReflectionProperty(CommunitySearch::class, 'pending'))->getValue($search);
        T::check(isset($pending['p:' . $w->first], $pending['p:' . $post]), 'Suchindex: erster Beitrag und Antwort vorgemerkt', json_encode($pending));

        Hooks::doAction('cms_cron_mail_queue', ['mail_queue_already_handled' => true]);
        T::same([1, 1], [count($w->notes($w->author)), count($w->notes($outsider))], 'Mail-Cron: Starter und Abonnent erhalten den Hinweis');
        T::same([], $w->db->rows('community_notify_queue', [], 'id'), 'Aufträge erledigt');

        // Thema wandert in ein verborgenes Forum, danach Antwort: Rechte zählen zum Zustellzeitpunkt.
        $internal = $w->db->forum(['title' => 'Intern', 'status' => 'hidden']);
        $w->db->execute('UPDATE cms_community_topics SET forum_id = ? WHERE id = ?', [$internal, $w->topic]);
        $w->db->execute('UPDATE cms_community_posts SET forum_id = ? WHERE topic_id = ?', [$internal, $w->topic]);
        $w->access->flush();
        $second = $w->post($w->topic, $replier, 'Zweite Antwort');
        Hooks::doAction(Events::POST_CREATED, $second, $w->topic, $replier, 'published');
        Hooks::doAction('cms_cron_hourly');
        T::same([[], [1, 1]], [$w->db->rows('community_notify_queue', [], 'id'), [count($w->notes($w->author)), count($w->notes($outsider))]], 'Stunden-Cron verarbeitet den Auftrag; verborgenes Forum: kein weiterer Hinweis an Abonnenten ohne Leserecht');

        $entries = Hooks::applyFilters('cms_sitemap_entries', [['loc' => 'https://forum.example.test/kern']]);
        T::same(array_merge([['loc' => 'https://forum.example.test/kern']], $search->sitemapEntries()), $entries, 'Sitemap: Einträge der Community werden angehängt, vorhandene bleiben');
        T::same('kaputt', Hooks::applyFilters('cms_sitemap_entries', 'kaputt'), 'Sitemap: fremder Wert bleibt unverändert');
    } finally {
        cnSingleton(SubscriptionService::class, null);
        cnSingleton(NotificationDispatcher::class, null);
        cnSingleton(CommunitySearch::class, null);
        (new ReflectionProperty(CommunitySearch::class, 'queued'))->setValue(null, []);
    }
});

T::run('Abmeldelink (AP-11): Route mit Punkten im Token, One-Click-POST bestellt ab (idempotent), falsches Token 404', static function (): void {
    $w = new CnWorld();
    cnSingleton(SubscriptionService::class, $w->subs);
    try {
        $member = $w->member();
        $w->subscribe($member);
        $token = (string) $w->subs->token($member, 'topic:' . $w->topic);

        $router = new CnRouteRecorder();
        UnsubscribeController::instance()->registerRoutes($router);
        T::same([['GET', UnsubscribeController::PATTERN], ['POST', UnsubscribeController::PATTERN]], array_map(static fn (array $r): array => [$r[0], $r[1]], $router->routes), 'GET und POST angemeldet');

        $match = new ReflectionMethod(\CMS\Router::class, 'matchRoute');
        $core = (new ReflectionClass(\CMS\Router::class))->newInstanceWithoutConstructor();
        $parts = $match->invoke($core, UnsubscribeController::PATTERN, '/cms-community-unsubscribe/' . $token);
        T::same(explode('.', $token), $parts, 'Router trifft das Token {uid}.t{id}.{sig} (Parameter ohne Punkt)');
        T::same(false, $match->invoke($core, UnsubscribeController::PATTERN, '/cms-community-unsubscribe/' . str_replace('.', 'x', $token)), 'andere Trennzeichen treffen nicht');
        T::check(str_contains((string) file_get_contents(ABSPATH . 'core/Router.php'), "'/cms-community-unsubscribe/'"), 'Router: POST des Abmeldelinks ohne Formular-Token (One-Click kommt ohne Sitzung)');

        $call = static function (array $parts) use ($router): string {
            $_POST = ['List-Unsubscribe' => 'One-Click'];
            ob_start();
            try {
                ($router->routes[1][2])(...$parts);
            } finally {
                $out = (string) ob_get_clean();
                $_POST = [];
            }

            return $out;
        };
        T::same('Unsubscribed', $call($parts), 'One-Click: bestätigt');
        T::same('none', $w->subs->status($member, 'topic', $w->topic)['mode'] ?? null, 'Abo steht auf none');
        T::same('Unsubscribed', $call($parts), 'zweimal: weiter bestätigt (idempotent)');
        $parts[2] = substr($parts[2], 0, -1) . (substr($parts[2], -1) === '0' ? '1' : '0');
        T::same('Unknown token', $call($parts), 'falsche Signatur: abgelehnt');
    } finally {
        cnSingleton(SubscriptionService::class, null);
    }
});

T::run('Tor Forum über den Seitenaufruf (AP-11 INFO-5): Leseseite vermerkt den Besuch, das Mail-Tor öffnet; höchstens ein Schreibzugriff je Fenster', static function (): void {
    // Vor 4.2.11 rief keine Seite ReadStateService::touchSeen() auf: Nach der ersten Mail eines Forum-Abos blieb das Mail-Tor zu, bis
    // das Mitglied „Alles gelesen“ wählte; weitere neue Themen kamen nur im Konto an. Hier besucht der Abonnent die Startseite über den
    // echten PublicController (Lesebereich, Sink statt Ausgabe).
    $w = new CnWorld();
    $sub = $w->member();
    $w->subscribe($sub, $w->forum, 'forum');
    $starter = $w->member();
    $newTopic = static function (string $title) use ($w, $starter): void {
        [$t, $p] = $w->thread($w->forum, $starter, $title);
        $w->db->execute('UPDATE cms_community_topics SET created_at = ? WHERE id = ?', [cnUtc((int) $w->time['now'] - cnAt() - 5), $t]);
        $w->dispatcher->onTopicCreated($t, $w->forum, $starter, 'published', $p);
    };
    $visit = static function (?int $viewer) use ($w): array {
        $auth = (new ReflectionClass(\CMS\Auth::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(\CMS\Auth::class, 'currentUser'))->setValue($auth, $viewer === null ? null : (object) ['id' => $viewer, 'role' => 'member']);
        $swapped = [
            \CMS\Auth::class => $auth,
            \CMS\Database::class => $w->db,
            \CMS\Services\Community\Service\CommunityAccess::class => $w->access,
            \CMS\Services\Community\Service\ReadStateService::class => $w->reads,
        ];
        $previous = [];
        foreach ($swapped as $class => $instance) {
            $previous[$class] = CommunityWiring::swap($class, $instance);
        }
        $seen = null;
        \CMS\Services\Community\Http\PublicController::setSink(static function (string $view, array $vars, array $meta, int $status) use (&$seen): void {
            $seen = [$view, $status];
        });
        $pdo = $w->db->getPdo();
        $before = count($w->db->log);
        try {
            \CMS\Services\Community\Http\PublicController::instance()->index();
        } finally {
            \CMS\Services\Community\Http\PublicController::setSink(null);
            foreach ($previous as $class => $instance) {
                CommunityWiring::swap($class, $instance);
            }
        }
        $writes = array_values(array_filter(array_slice($w->db->log, $before), static fn (string $sql): bool => preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $sql) === 1));

        return ['page' => $seen, 'writes' => $writes];
    };

    $newTopic('Neu 1');
    $w->run();
    T::same(1, count($w->mailsTo($sub)), 'erstes neues Thema: Mail');
    $w->at(60);
    $newTopic('Neu 2');
    $w->run();
    T::same(1, count($w->mailsTo($sub)), 'zweites ohne Besuch: keine Mail (Tor zu)');

    $w->at(120);
    $guest = $visit(null);
    T::same([['index', 200], []], [$guest['page'], $guest['writes']], 'Gast: Startseite ohne Schreibzugriff');
    $first = $visit($sub);
    T::same(['index', 200], $first['page'], 'Abonnent: Startseite 200');
    T::same(1, count($first['writes']), 'erster Besuch: genau ein Schreibzugriff', implode("\n", $first['writes']));
    T::check(str_starts_with(trim($first['writes'][0] ?? ''), 'UPDATE cms_community_user_stats SET last_seen_at'), 'geschrieben wird nur last_seen_at');
    T::same(cnUtc(120), $w->db->row('community_user_stats', ['user_id' => $sub])['last_seen_at'], 'last_seen_at = Zeit des Besuchs (UTC)');
    $w->at(150);
    T::same([], $visit($sub)['writes'], 'zweiter Besuch im Fenster: kein Schreibzugriff');

    $w->at(180);
    $newTopic('Neu 3');
    $w->run();
    T::same(2, count($w->mailsTo($sub)), 'nach dem Besuch: Mail-Tor offen, neues Thema mailt');
    $w->at(120 + 301);
    T::same(1, count($visit($sub)['writes']), 'nach Ablauf des Fensters: wieder ein Schreibzugriff');
});
