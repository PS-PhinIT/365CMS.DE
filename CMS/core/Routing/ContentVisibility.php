<?php
/**
 * Sichtbarkeit von Beiträgen und Seiten im Frontend (Audit 4.3.6, CORE-02)
 *
 * Eine Stelle für die Entscheidung, wer einen nicht öffentlichen Inhalt sehen darf. Genutzt von der Seitenroute des Routers
 * (`Router::dispatchDynamicPage()`, Standard-Permalinkstruktur) und von `ThemeRouter` (Beitragsseite und Seiten-Rückfall bei
 * `/%postname%`), damit private Seiten und die Entwurfsvorschau nicht von der Permalinkstruktur abhängen.
 *
 *  - `published`: öffentlich, sobald `published_at` erreicht ist (4.6.1, B46-05); bis dahin wie ein Entwurf. Die Zeile muss
 *    `published_at` enthalten, die Prüfung der Sprache bleibt beim Aufrufer;
 *  - `private`: angemeldete Benutzer sehen den Inhalt, Anonyme werden zum Login geleitet (302, nicht cachebar);
 *  - jeder andere Status (Entwurf, Prüfung): Vorschau für Administratoren, Inhaber der Fähigkeit und den Autor,
 *    mit `noindex` und ohne Cache. Alle anderen erhalten 404, auch Anonyme (kein Hinweis, dass der Slug existiert);
 *  - Papierkorb: immer 404.
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS\Routing;

use CMS\Auth;
use CMS\CacheManager;
use CMS\Services\CmsAuthPageService;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Publication;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentVisibility
{
    public const PUBLIC = 'public';
    public const MEMBER = 'member';
    public const LOGIN = 'login';
    public const PREVIEW = 'preview';
    public const DENY = 'deny';

    /**
     * Entscheidung für einen Inhalt nach Status und Termin.
     *
     * @param array<string,mixed>|object $content Zeile mit `status`, `published_at` und `author_id`
     * @param string $capability Fähigkeit, die eine Vorschau unveröffentlichter Inhalte erlaubt (`manage_pages`, `edit_all_posts`)
     * @return self::PUBLIC|self::MEMBER|self::LOGIN|self::PREVIEW|self::DENY
     */
    public static function decide(array|object $content, string $capability): string
    {
        $status = strtolower(trim((string) (is_array($content) ? ($content['status'] ?? '') : ($content->status ?? ''))));

        if ($status === 'published' && Publication::isReached((string) (is_array($content) ? ($content['published_at'] ?? '') : ($content->published_at ?? '')))) {
            return self::PUBLIC;
        }

        if ($status === 'trash' || $status === '') {
            return self::DENY;
        }

        if ($status === 'private') {
            return Auth::instance()->isLoggedIn() ? self::MEMBER : self::LOGIN;
        }

        return self::canViewUnpublished($content, $capability) ? self::PREVIEW : self::DENY;
    }

    /**
     * Darf der angemeldete Betrachter einen unveröffentlichten Inhalt sehen? Anonyme nie; Administratoren, Inhaber der
     * Fähigkeit und der Autor ja. Hat die Rolle Bereichsregeln (4.6.1), muss der Inhalt zusätzlich in ihrem Bereich liegen.
     *
     * @param array<string,mixed>|object $content
     * @param string|null $type `post`, `page` oder Schlüssel eines Inhaltstyps; ohne Angabe folgt er aus dem Recht
     */
    public static function canViewUnpublished(array|object $content, string $capability, ?string $type = null): bool
    {
        $auth = Auth::instance();
        $viewer = $auth->currentUser();
        $viewerId = (int) ($viewer->id ?? 0);
        $authorId = is_array($content)
            ? (int) ($content['author_id'] ?? 0)
            : (int) ($content->author_id ?? 0);

        if ($viewerId <= 0) {
            return false;
        }

        if (Auth::isAdmin()) {
            return true;
        }

        return ($auth->hasCapability($capability) || ($authorId > 0 && $authorId === $viewerId)) && self::inArea($content, $type ?? self::typeOf($capability));
    }

    /** @param array<string,mixed>|object $content */
    private static function inArea(array|object $content, string $type): bool
    {
        $actor = RightsActor::current();

        return $type === '' || !ContentRights::restricts($actor, $type)
            || ContentRights::withinRules($actor, ContentRights::VIEW, RightsSubject::ofRow($type, $content))->allowed;
    }

    private static function typeOf(string $capability): string
    {
        return match (true) {
            $capability === 'edit_all_posts' => ContentWorkflow::TYPE_POST,
            $capability === 'manage_pages' => ContentWorkflow::TYPE_PAGE,
            str_starts_with($capability, 'manage_content_') => substr($capability, strlen('manage_content_')),
            default => '',
        };
    }

    /**
     * Kopfzeilen der Vorschau: nicht indexieren, nicht zwischenspeichern (auch kein öffentliches ETag).
     */
    public static function sendPreviewHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        CacheManager::instance()->sendResponseHeaders('private');
        header('X-Robots-Tag: noindex, nofollow', true);
        header('Cache-Control: private, no-store, no-cache, must-revalidate', true);
        header('Pragma: no-cache', true);
    }

    /**
     * Login-Adresse der Sprache mit Rücksprung auf die aufgerufene Adresse.
     */
    public static function loginRedirectPath(string $locale): string
    {
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $loginPath = CmsAuthPageService::getInstance()->getPublicPath('login', $locale);

        return $loginPath . '?redirect=' . urlencode($requestUri);
    }
}
