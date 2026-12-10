<?php
/**
 * Anbindung der Community-Dienste an Hooks, Cron, Sitemap, Mediathek und Router (Audit AP-11, TMP-AP11-2; Entwurf DESIGN-2b „W3“).
 *
 * Die Dienste der Interaktion lagen seit 4.2.0 fertig vor, waren aber nirgends angemeldet: kein Auto-Abo, keine Benachrichtigung, keine
 * Zustellung, kein Suchindex, keine Sitemap-Einträge, kein Neu-Rendern nach einem Renderer-Update, kein Abmeldelink. Diese Klasse meldet
 * sie an einer Stelle an; `CommunityHooks::register()` ruft `register()` hinter dem Modul-Gate (bei abgeschaltetem Modul läuft nichts davon).
 *
 * - Inhalte (`Support\Events`): Auto-Abo (`SubscriptionService::onTopicCreated/onPostCreated`), Zustellaufträge
 *   (`NotificationDispatcher::on*`) und Suchindex (`CommunitySearch::queuePosts/queueTopic`, geschrieben bei Request-Ende).
 * - Cron: Zustellung (`runQueue()`) im Mail-Takt und stündlich, Suchindex (`reconcile()`) und Renderer (`cronTick()`) stündlich.
 * - Filter `cms_sitemap_entries`: Gastsicht aus `CommunitySearch::sitemapEntries()` (nur Foren, die Gäste lesen dürfen).
 * - Mediathek: `CommunityMediaExtractor` über `MediaUsageIndex::REGISTER_ACTION`.
 * - Abmeldelink der Mails `/cms-community-unsubscribe/<token>`: GET zeigt die Rückfrage, POST bestellt ab (auch One-Click nach RFC 8058).
 *
 * Jeder Verbraucher läuft einzeln abgesichert (`guard()`): ein Fehler wird protokolliert und hält weder den Auslöser noch die übrigen auf.
 * Argumente kommen als `mixed` (Hooks) und werden hier zu Zahlen bzw. Texten; die Dienste prüfen Rechte und Zustand selbst.
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

namespace CMS\Services\Community;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Community\Http\UnsubscribeController;
use CMS\Services\Community\Service\CommunityMediaExtractor;
use CMS\Services\Community\Service\CommunitySearch;
use CMS\Services\Community\Service\NotificationDispatcher;
use CMS\Services\Community\Service\RenderService;
use CMS\Services\Community\Service\SubscriptionService;
use CMS\Services\Community\Support\Events;
use CMS\Services\Media\MediaUsageIndex;

if (!defined('ABSPATH')) {
    exit;
}

final class CommunityListeners
{
    /** Themen-Ereignisse, nach denen der Suchindex alle Beiträge des Themas abgleicht (Argument 1 = Thema). */
    public const SEARCH_TOPIC_EVENTS = [
        Events::TOPIC_DELETED, Events::TOPIC_APPROVED, Events::TOPIC_REJECTED, Events::TOPIC_HIDDEN, Events::TOPIC_RESTORED, Events::TOPIC_MOVED,
    ];

    /** Beitrags-Ereignisse, nach denen der Suchindex den Beitrag abgleicht (Argument 1 = Beitrag). */
    public const SEARCH_POST_EVENTS = [
        Events::POST_UPDATED, Events::POST_DELETED, Events::POST_APPROVED, Events::POST_REJECTED, Events::POST_HIDDEN, Events::POST_RESTORED, Events::POST_MOVED,
    ];

    /** Cron-Hooks der Zustellung (Mail-Takt, falls eingerichtet, sonst stündlich); die erzeugten Mails verschickt der nächste Lauf der Mail-Queue. */
    public const DELIVERY_CRON = ['cms_cron_mail_queue', 'cms_cron_hourly'];

    public static function register(): void
    {
        self::registerContent();
        self::registerModeration();

        foreach (self::DELIVERY_CRON as $cron) {
            Hooks::addAction($cron, static function (): void {
                self::guard('runQueue', static fn () => NotificationDispatcher::instance()->runQueue());
            }, 40);
        }
        Hooks::addAction('cms_cron_hourly', static function (): void {
            self::guard('reconcile', static fn () => CommunitySearch::instance()->reconcile());
            self::guard('cronTick', static fn () => RenderService::instance()->cronTick());
        }, 41);

        Hooks::addFilter('cms_sitemap_entries', static function (mixed $entries = []): mixed {
            if (!is_array($entries)) {
                return $entries;
            }
            try {
                return array_merge($entries, CommunitySearch::instance()->sitemapEntries());
            } catch (\Throwable $e) {
                self::log('sitemapEntries', $e);

                return $entries;
            }
        }, 20);

        Hooks::addAction(MediaUsageIndex::REGISTER_ACTION, static function (mixed $index = null): void {
            if ($index instanceof MediaUsageIndex) {
                self::guard('mediaExtractor', static fn () => $index->register(new CommunityMediaExtractor()));
            }
        });

        Hooks::addAction('register_routes', static function (mixed $router = null): void {
            if (is_object($router)) {
                self::guard('routes', static fn () => UnsubscribeController::instance()->registerRoutes($router));
            }
        }, 19);
    }

    /** Neue Inhalte: Auto-Abo, Zustellauftrag, Suchindex; Änderungen: Suchindex. */
    private static function registerContent(): void
    {
        Hooks::addAction(Events::TOPIC_CREATED, static function (mixed $topicId = 0, mixed $forumId = 0, mixed $userId = 0, mixed $status = '', mixed $firstPostId = 0): void {
            [$topicId, $forumId, $userId, $status, $firstPostId] = [(int) $topicId, (int) $forumId, (int) $userId, (string) $status, (int) $firstPostId];
            self::guard('autoSubscribe', static fn () => SubscriptionService::instance()->onTopicCreated($topicId, $forumId, $userId, $status, $firstPostId));
            self::guard('notify', static fn () => NotificationDispatcher::instance()->onTopicCreated($topicId, $forumId, $userId, $status, $firstPostId));
            self::guard('index', static fn () => CommunitySearch::instance()->queuePosts($firstPostId));
        });
        Hooks::addAction(Events::POST_CREATED, static function (mixed $postId = 0, mixed $topicId = 0, mixed $userId = 0, mixed $status = ''): void {
            [$postId, $topicId, $userId, $status] = [(int) $postId, (int) $topicId, (int) $userId, (string) $status];
            self::guard('autoSubscribe', static fn () => SubscriptionService::instance()->onPostCreated($postId, $topicId, $userId, $status));
            self::guard('notify', static fn () => NotificationDispatcher::instance()->onPostCreated($postId, $topicId, $userId, $status));
            self::guard('index', static fn () => CommunitySearch::instance()->queuePosts($postId));
        });
        // Titel steht nur im ersten Beitrag des Index.
        Hooks::addAction(Events::TOPIC_UPDATED, static function (mixed $topicId = 0): void {
            self::guard('index', static fn () => CommunitySearch::instance()->queueTopic((int) $topicId, true));
        });
        foreach (self::SEARCH_TOPIC_EVENTS as $event) {
            Hooks::addAction($event, static function (mixed $topicId = 0): void {
                self::guard('index', static fn () => CommunitySearch::instance()->queueTopic((int) $topicId));
            });
        }
        foreach (self::SEARCH_POST_EVENTS as $event) {
            Hooks::addAction($event, static function (mixed $postId = 0): void {
                self::guard('index', static fn () => CommunitySearch::instance()->queuePosts((int) $postId));
            });
        }
    }

    /** Moderation, Lösung, Reaktion, Meldung, Sperre: Zustellaufträge bzw. der synchrone Sperrhinweis. */
    private static function registerModeration(): void
    {
        $notify = static fn (string $what, \Closure $call): \Closure => static function (mixed ...$args) use ($what, $call): void {
            self::guard($what, static fn () => $call(NotificationDispatcher::instance(), ...$args));
        };
        Hooks::addAction(Events::TOPIC_APPROVED, $notify('notify', static fn (NotificationDispatcher $d, mixed $topicId = 0, mixed $forumId = 0, mixed $moderatorId = 0, mixed $firstPostId = 0) => $d->onTopicApproved((int) $topicId, (int) $forumId, (int) $moderatorId, (int) $firstPostId)));
        Hooks::addAction(Events::POST_APPROVED, $notify('notify', static fn (NotificationDispatcher $d, mixed $postId = 0, mixed $topicId = 0, mixed $moderatorId = 0) => $d->onPostApproved((int) $postId, (int) $topicId, (int) $moderatorId)));
        Hooks::addAction(Events::POST_REJECTED, $notify('notify', static fn (NotificationDispatcher $d, mixed $postId = 0, mixed $topicId = 0, mixed $actorId = 0) => $d->onModerated('rejected', (int) $topicId, (int) $postId, (int) $actorId)));
        Hooks::addAction(Events::POST_HIDDEN, $notify('notify', static fn (NotificationDispatcher $d, mixed $postId = 0, mixed $topicId = 0, mixed $actorId = 0) => $d->onModerated('hidden', (int) $topicId, (int) $postId, (int) $actorId)));
        Hooks::addAction(Events::TOPIC_REJECTED, $notify('notify', static fn (NotificationDispatcher $d, mixed $topicId = 0, mixed $forumId = 0, mixed $actorId = 0) => $d->onModerated('rejected', (int) $topicId, 0, (int) $actorId)));
        Hooks::addAction(Events::TOPIC_HIDDEN, $notify('notify', static fn (NotificationDispatcher $d, mixed $topicId = 0, mixed $forumId = 0, mixed $actorId = 0) => $d->onModerated('hidden', (int) $topicId, 0, (int) $actorId)));
        Hooks::addAction(Events::SOLUTION_MARKED, $notify('notify', static fn (NotificationDispatcher $d, mixed $topicId = 0, mixed $postId = 0, mixed $actorId = 0) => $d->onSolutionMarked((int) $topicId, (int) $postId, (int) $actorId)));
        Hooks::addAction(Events::REACTION_CHANGED, $notify('notify', static fn (NotificationDispatcher $d, mixed $postId = 0, mixed $userId = 0, mixed $reaction = '', mixed $previous = '') => $d->onReactionChanged((int) $postId, (int) $userId, (string) $reaction, (string) $previous)));
        Hooks::addAction(Events::REPORT_RESOLVED, $notify('notify', static fn (NotificationDispatcher $d, mixed $reportId = 0, mixed $status = '', mixed $moderatorId = 0) => $d->onReportResolved((int) $reportId, (string) $status, (int) $moderatorId)));
        Hooks::addAction(Events::TOPIC_MOVED, $notify('notify', static fn (NotificationDispatcher $d, mixed $topicId = 0, mixed $from = 0, mixed $to = 0, mixed $actorId = 0, mixed $stubId = 0) => $d->onTopicMoved((int) $topicId, (int) $from, (int) $to, (int) $actorId, (int) $stubId)));
        Hooks::addAction(Events::USER_BANNED, $notify('notify', static fn (NotificationDispatcher $d, mixed $userId = 0, mixed $banId = 0, mixed $scope = '', mixed $actorId = 0) => $d->onUserBanned((int) $userId, (int) $banId, (string) $scope, (int) $actorId)));
    }

    private static function guard(string $what, callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            self::log($what, $e);
        }
    }

    private static function log(string $what, \Throwable $e): void
    {
        try {
            Logger::instance()->withChannel('community')->warning('Community-Anbindung fehlgeschlagen ({what}): {exception}', ['what' => $what, 'exception' => $e]);
        } catch (\Throwable) {
        }
    }
}
