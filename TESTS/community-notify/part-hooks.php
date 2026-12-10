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
