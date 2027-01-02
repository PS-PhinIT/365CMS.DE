<?php
declare(strict_types=1);

namespace CMS\Services\ViewAs;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Community\Support\Urls;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Cookies\CookiePage;
use CMS\Services\Feed\AggregatorSettings;
use CMS\Services\PermalinkService;
use CMS\Services\SitemapService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * „Als Benutzer ansehen“ (4.5.4): Wen darf ein Admin ansehen, und welche Wege sind dabei offen?
 *
 * Beides sind Positivlisten. Ein Recht, das hier fehlt, schließt das Konto aus; ein Weg, der hier fehlt, ist gesperrt, auch ein neuer.
 * Plugins melden lesende Seiten über den Filter `cms_view_as_safe_routes`.
 */
final class ViewAsPolicy
{
    /** Mehr darf ein angesehenes Konto nicht dürfen. */
    public const CAPABILITIES = ['read', 'edit_profile', 'view_content', 'pages.view', 'posts.view', 'media.view', 'comments.view', 'community.view', 'community.participate'];

    /** Offene Seiten des Mitgliederbereichs. Alles andere dort zeigt private Daten oder ändert etwas. */
    public const MEMBER_PAGES = ['dashboard', 'contents', 'favorites', 'subscription'];

    public const SAFE_ROUTES_FILTER = 'cms_view_as_safe_routes';

    /** Nie offen, auch nicht über den Filter. */
    private const CLOSED = '~^/(?:admin|api|preview|install|upload|order|orders|download|payments|login|logout|register|forgot-password|mfa-[^/]*|cms-[^/]*|site-table|media-proxy|view-as)(?:/|$)'
        . '|^/downloads/file(?:/|$)|^/newsletter/(?:confirm|unsubscribe|subscribe)(?:/|$)|\.(?:php\d?|phtml|phar)(?:/|$)~';

    /** Feste Wege des Kerns; Platzhalter wie in den Routen. */
    private const ROUTES = [
        '/', '/sitemap', '/search', '/contact', '/kontakt', '/contact/:slug', '/kontakt/:slug', '/autoren', '/authors', '/author/:identifier', '/blog',
        '/feed', '/sitemap.xml', '/robots.txt', '/llms.txt', '/security.txt', '/.well-known/security.txt', '/media-file',
        '/downloads', '/downloads/category/:slug', '/downloads/:slug', '/kb', '/kb/:slug', '/glossar', '/glossar-sitemap.xml', '/newsletter', '/newsletter/issue/:id',
        CookiePage::PATH, CookiePage::OLD_PATH, CookiePage::ALIAS_PATH, PermalinkService::LEGACY_POST_ROUTE_PATTERN,
    ];

    /** @var list<string>|null */
    private static ?array $patterns = null;

    private function __construct()
    {
    }

    // ── Konto ────────────────────────────────────────────────────────────────

    /**
     * Warum lässt sich das Konto nicht ansehen? '' = es geht. Sonst `missing`, `inactive`, `self`, `admin` oder `rights`.
     *
     * Liest die Rechte frisch und ohne Rückfall: Scheitert die Abfrage, wirft sie, statt ein Recht zu übersehen.
     */
    public static function targetRefusal(int $targetId, int $adminId): string
    {
        $db = Database::instance();
        $p = $db->getPrefix();
        $user = $targetId > 0 ? $db->get_row("SELECT id, role, status FROM {$p}users WHERE id = ? LIMIT 1", [$targetId]) : null;
        if ($user === null) {
            return 'missing';
        }
        if ((string) $user->status !== 'active') {
            return 'inactive';
        }
        if ($targetId === $adminId) {
            return 'self';
        }
        $role = \cms_normalize_role_slug((string) $user->role);
        if ($role === 'admin' || $role === '') {
            return 'admin';
        }
        if (!self::isViewableRole($role)) {
            return 'rights';
        }

        return self::moderates($db, $p, $targetId) ? 'rights' : '';
    }

    /** Hat die Rolle nur Rechte aus der Positivliste? Forenmoderation einzelner Konten prüft erst targetRefusal(). */
    public static function isViewableRole(string $role): bool
    {
        $role = \cms_normalize_role_slug($role);
        if ($role === 'admin' || $role === '') {
            return false;
        }
        $db = Database::instance();
        $granted = (array) (\cms_get_default_role_definitions()[$role]['capabilities'] ?? []);
        foreach ($db->get_results("SELECT capability, granted FROM {$db->getPrefix()}role_permissions WHERE role = ?", [$role]) as $row) {
            $capability = \cms_normalize_role_capability((string) $row->capability);
            $granted[$capability !== '' ? $capability : (string) $row->capability] = !empty($row->granted);
        }

        return array_diff(array_keys(array_filter($granted)), self::CAPABILITIES) === [];
    }

    /** Moderiert das Konto oder eine seiner Gruppen ein Forum? Das steht nicht in den Rechten der Rolle. */
    private static function moderates(Database $db, string $p, int $userId): bool
    {
        if (!$db->tableExists($p . 'community_forum_moderators')) {
            return false;
        }
        $sql = "SELECT 1 FROM {$p}community_forum_moderators WHERE (subject_type = 'user' AND subject_id = ?)";
        $params = [$userId];
        if ($db->tableExists($p . 'user_group_members')) {
            $sql .= " OR (subject_type = 'group' AND subject_id IN (SELECT group_id FROM {$p}user_group_members WHERE user_id = ?))";
            $params[] = $userId;
        }

        return $db->get_var($sql . ' LIMIT 1', $params) !== null;
    }

    // ── Wege ─────────────────────────────────────────────────────────────────

    /**
     * Weg ohne Sprache und Installationsordner, klein geschrieben, ohne doppelte Schrägstriche und Prozentzeichen. Nur zum Prüfen;
     * ausgeliefert wird, was der Router daraus macht.
     */
    public static function canonicalPath(string $uri): string
    {
        return self::withoutLocale(self::decoded($uri));
    }

    private static function decoded(string $uri): string
    {
        $path = explode('?', $uri, 2)[0];
        $path = preg_replace('#^https?://[^/]+#i', '', $path) ?? $path;
        $base = defined('SITE_URL_PATH') ? rtrim((string) SITE_URL_PATH, '/') : '';
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }
        for ($i = 0; $i < 5 && str_contains($path, '%'); $i++) {
            $next = rawurldecode($path);
            if ($next === $path) {
                break;
            }
            $path = $next;
        }
        $path = '/' . trim(str_replace('\\', '/', mb_scrub($path, 'UTF-8')), '/');

        return mb_strtolower(preg_replace('#/(?:\./|/)+#', '/', $path) ?? $path, 'UTF-8');
    }

    private static function withoutLocale(string $path): string
    {
        $codes = implode('|', array_map(static fn (string $code): string => preg_quote(strtolower($code), '#'), ['de', 'en', ...LocaleRegistry::additional()]));

        return '/' . ltrim(preg_replace('#^(?:/(?:' . $codes . ')(?=/|$))+#', '', $path) ?? $path, '/');
    }

    /**
     * Entscheidung vor Plugins und Theme: false = sicher gesperrt. true heißt nur, dass der Router noch gefragt wird (`allowsRoute()`).
     *
     * @param array<string, mixed> $query
     */
    public static function allowsRequest(string $method, string $uri, array $query = []): bool
    {
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return false;
        }
        $path = self::canonicalPath($uri);
        // Steuerzeichen, Ordnerwechsel und was nach dem Dekodieren noch verschlüsselt ist: kein Weg der Website.
        if (preg_match('/[\x00-\x1F\x7F%]/', $path) === 1 || preg_match('#(?:^|/)\.\.(?:/|$)#', $path) === 1) {
            return false;
        }
        // PDF-Ausgabe zählt als Export.
        if (self::isClosed($path) || isset($query['pdf'])) {
            return false;
        }
        if (preg_match('#^/(?:member|dashboard)(?:/|$)#', $path) !== 1) {
            return true;
        }

        return self::isMemberPage($path) || str_starts_with($path, '/member/plugin/');
    }

    /** Darf der Router diese Route aufrufen? `$baseUri` ist der Weg ohne Sprache, `$callback` ihr Ziel. */
    public static function allowsRoute(string $method, string $pattern, mixed $callback, string $baseUri): bool
    {
        if (!self::allowsRequest($method, $baseUri)) {
            return false;
        }
        $path = self::canonicalPath($baseUri);
        if (self::isMemberPage($path)) {
            return self::isCoreCallback($callback);
        }
        if (!str_starts_with($path, '/member/') && self::isCoreCallback($callback)) {
            foreach (self::patterns() as $known) {
                if ($known === $pattern || $known === self::withoutLocale($pattern)) {
                    return true;
                }
            }
        }

        return self::isReportedSafe($pattern, $path);
    }

    /** Seiten ohne eigene Route: Seiten des Betreibers, Hub-Sites, Startseite unter anderer Adresse, 404. */
    public static function allowsPage(string $method, string $baseUri): bool
    {
        return self::allowsRequest($method, $baseUri) && !str_starts_with(self::canonicalPath($baseUri), '/member/');
    }

    /**
     * Weg für das Protokoll, ohne Abfrage. Ganz nur bei bekannten offenen Wegen, sonst der erste Abschnitt und `/…`: Dahinter kann ein
     * Token stehen.
     */
    public static function logPath(string $uri, bool $allowed): string
    {
        $full = preg_replace('/[\x00-\x1F\x7F]+/u', '', self::decoded($uri)) ?? '/';
        $path = self::withoutLocale($full);
        $known = false;
        if ($allowed) {
            $known = self::isMemberPage($path);
            foreach ($known ? [] : self::patterns() as $pattern) {
                if (self::matches($pattern, $path)) {
                    $known = true;
                    break;
                }
            }
        }
        if (!$known) {
            $segments = explode('/', trim($path, '/'));
            $path = '/' . $segments[0] . (count($segments) > 1 ? '/…' : '');
        }
        $rest = self::withoutLocale($full);
        // `/en` selbst hat hinter der Sprache nichts mehr, der Schrägstrich in $rest ist ergänzt.
        $locale = $rest === '/' ? rtrim($full, '/') : substr($full, 0, -strlen($rest));

        return mb_substr($locale !== '' && $path === '/' ? $locale : $locale . $path, 0, 500, 'UTF-8');
    }

    private static function isClosed(string $path): bool
    {
        if (preg_match(self::CLOSED, $path) === 1) {
            return true;
        }
        // Schreibseiten und Abmeldelinks der Community liegen unter ihrer einstellbaren Adresse.
        foreach (['de', 'en'] as $locale) {
            $community = Urls::routePatterns($locale);
            foreach (['reply', 'new_topic', 'edit'] as $name) {
                if (self::matches($community[$name], $path)) {
                    return true;
                }
            }
        }

        return Urls::isApiPath($path);
    }

    private static function isMemberPage(string $path): bool
    {
        return in_array($path, ['/member', '/dashboard'], true)
            || (str_starts_with($path, '/member/') && in_array(substr($path, 8), self::MEMBER_PAGES, true));
    }

    /** @return list<string> Muster offener Routen des Kerns, mit den Adressen aus den Einstellungen */
    private static function patterns(): array
    {
        if (self::$patterns !== null) {
            return self::$patterns;
        }
        $patterns = self::ROUTES;
        $patterns[] = PermalinkService::getInstance()->buildPostRoutePattern();
        foreach ([...SitemapService::sections(), 'news'] as $part) {
            array_push($patterns, '/' . $part . '.xml', '/' . $part . '-:part.xml');
        }
        foreach (['category', 'tag'] as $type) {
            foreach (\cms_get_archive_locales() as $locale) {
                foreach ([\cms_get_archive_base($type, $locale), \cms_get_default_archive_base($type, $locale)] as $base) {
                    $base = '/' . trim((string) $base, '/');
                    if ($base !== '/') {
                        array_push($patterns, $base, $base . '/:slug');
                    }
                }
            }
        }
        foreach (['de', 'en'] as $locale) {
            array_push($patterns, ...array_values(array_diff_key(Urls::routePatterns($locale), ['reply' => 1, 'new_topic' => 1, 'edit' => 1])));
        }
        foreach (ContentTypeRepository::getInstance()->active() as $type) {
            array_push($patterns, '/' . $type->routePrefix, '/' . $type->routePrefix . '/:slug');
        }
        if (AggregatorSettings::isEnabled()) {
            $slug = '/' . AggregatorSettings::archiveSlug();
            array_push($patterns, $slug, $slug . '/embed', '/feed/:catSlug', $slug . '/:catSlug');
        }

        return self::$patterns = array_values(array_unique($patterns));
    }

    private static function matches(string $pattern, string $path): bool
    {
        $regex = preg_replace_callback('/\\\\:([a-zA-Z0-9_]+)/', static fn (array $m): string => match ($m[1]) {
            'year' => '\d{4}',
            'month', 'day' => '\d{1,2}',
            default => '[a-z0-9_-]+',
        }, preg_quote(strtolower($pattern), '#'));

        return preg_match('#^' . $regex . '$#D', $path) === 1;
    }

    /** Ein Plugin kann eine Adresse des Kerns übernehmen; dann gilt dessen Freigabe nicht mehr. */
    private static function isCoreCallback(mixed $callback): bool
    {
        try {
            $reflection = match (true) {
                $callback instanceof \Closure => new \ReflectionFunction($callback),
                is_array($callback) && count($callback) === 2 => new \ReflectionMethod($callback[0], (string) $callback[1]),
                is_string($callback) && str_contains($callback, '::') => new \ReflectionMethod(...explode('::', $callback, 2)),
                is_string($callback) => new \ReflectionFunction($callback),
                default => null,
            };
            $file = (string) $reflection?->getFileName();
            $core = (string) realpath(CORE_PATH);

            return $file !== '' && $core !== '' && str_starts_with((string) realpath($file), $core . DIRECTORY_SEPARATOR);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Hat ein Plugin die Route als lesend gemeldet? Unter `/member/` zählt nur `/member/plugin/…`. */
    private static function isReportedSafe(string $pattern, string $path): bool
    {
        try {
            $routes = Hooks::applyFilters(self::SAFE_ROUTES_FILTER, []);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('view.as')->error('Ein Plugin ist beim Melden lesender Wege ausgefallen.', ['exception' => $e]);

            return false;
        }
        $isMember = str_starts_with($path, '/member/');
        foreach (is_array($routes) ? $routes : [] as $route) {
            if (!is_string($route) || !str_starts_with($route, '/')) {
                continue;
            }
            if ($isMember ? (str_starts_with($route, '/member/plugin/') && self::matches($route, $path)) : $route === $pattern) {
                return true;
            }
        }

        return false;
    }
}
