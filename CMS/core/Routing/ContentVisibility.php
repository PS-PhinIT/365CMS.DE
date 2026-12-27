<?php
/**
 * Sichtbarkeit von Beiträgen und Seiten im Frontend (Audit 4.3.6, CORE-02)
 *
 * Eine Stelle für die Entscheidung, wer einen nicht öffentlichen Inhalt sehen darf. Genutzt von der Seitenroute des Routers
 * (`Router::dispatchDynamicPage()`, Standard-Permalinkstruktur) und von `ThemeRouter` (Beitragsseite und Seiten-Rückfall bei
 * `/%postname%`), damit private Seiten und die Entwurfsvorschau nicht von der Permalinkstruktur abhängen.
 *
 *  - `published`: öffentlich (die Prüfung auf Veröffentlichungsdatum und Sprache bleibt beim Aufrufer);
 *  - `private`: angemeldete Benutzer sehen den Inhalt, Anonyme werden zum Login geleitet (302, nicht cachebar);
 *  - jeder andere Status (Entwurf, Prüfung, geplant): Vorschau für Administratoren, Inhaber der Fähigkeit und den Autor,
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
     * Entscheidung für einen Inhalt nach seinem Status.
     *
     * @param array<string,mixed>|object $content Zeile mit `status` und `author_id`
     * @param string $capability Fähigkeit, die eine Vorschau unveröffentlichter Inhalte erlaubt (`manage_pages`, `edit_all_posts`)
     * @return self::PUBLIC|self::MEMBER|self::LOGIN|self::PREVIEW|self::DENY
     */
    public static function decide(array|object $content, string $capability): string
    {
        $status = strtolower(trim((string) (is_array($content) ? ($content['status'] ?? '') : ($content->status ?? ''))));

        if ($status === 'published') {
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
     * Fähigkeit und der Autor ja.
     *
     * @param array<string,mixed>|object $content
     */
    public static function canViewUnpublished(array|object $content, string $capability): bool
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

        if (Auth::isAdmin() || $auth->hasCapability($capability)) {
            return true;
        }

        return $authorId > 0 && $authorId === $viewerId;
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
