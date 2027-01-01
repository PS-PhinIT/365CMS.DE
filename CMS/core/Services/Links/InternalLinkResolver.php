<?php
/**
 * Ist eine Adresse dieser Website erreichbar? (4.4.0, V44-15) Antwort aus Routen, Datenbank und Dateisystem, ohne HTTP.
 *
 * Bewertet wird die Sicht eines anonymen Besuchers: Entwürfe, geplante und gelöschte Inhalte liefern dort 404. Kennt der Prüfer
 * eine Route, deren Inhalt er nicht beurteilen kann (Plugins, Community, Kontobereich), gilt der Link als in Ordnung.
 *
 * Seit 4.5.1 (V45-LINK) unterscheidet `check()` fünf Befunde. `redirect` heißt veraltet: Die Adresse führt nur über eine dauerhafte
 * Weiterleitung ans Ziel. `mismatch` heißt abweichend: Das Ziel öffnet, die Adresse nennt aber eine andere Sprache oder ein falsches
 * Datum. `final` nennt dann die heutige Adresse, bei `broken` einen eindeutigen Vorschlag.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\PageManager;
use CMS\Router;
use CMS\Routing\PublicRouter;
use CMS\Routing\ThemeArchiveRepository;
use CMS\Routing\ThemeRouter;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Translation\FeatureTranslation;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TermTranslationService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\Cookies\CookiePage;
use CMS\Services\CoreModuleService;
use CMS\Services\Downloads\DownloadPage;
use CMS\Services\Downloads\DownloadSecurity;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\Downloads\DownloadSettings;
use CMS\Services\Feed\AggregatorRepository;
use CMS\Services\Feed\AggregatorSettings;
use CMS\Services\Forms\FormFrontendController;
use CMS\Services\Forms\FormService;
use CMS\Services\Knowledgebase\Repository\EntryRepository;
use CMS\Services\PermalinkService;
use CMS\Services\RedirectService;
use CMS\Services\SEO\AiCrawlerService;
use CMS\Services\SiteTableService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type Finding array{status: string, reason: string, final: string}
 * @phpstan-type Route array{pattern: string, callback: callable, params: list<string>}
 */
final class InternalLinkResolver
{
    /**
     * Filter: Liefert ein Plugin dieses Ziel aus? `true` = ja; seit 4.5.1 auch ein Text = nein, mit diesem Grund.
     * Argumente: Wert, Pfad, Sprache.
     */
    public const FILTER = 'cms_link_is_reachable';

    private const OK = 'ok';
    private const REDIRECT = 'redirect';
    private const MISMATCH = 'mismatch';
    private const BROKEN = 'broken';
    private const UNVERIFIABLE = 'unverifiable';

    private const NOT_FOUND = 'Seite nicht gefunden';
    private const POST_NOT_FOUND = 'Beitrag nicht gefunden';
    private const NO_LOCALE = 'Keine Fassung in dieser Sprache';
    private const OTHER_LOCALE = 'Adresse nennt eine andere Sprache als der Inhalt';
    private const WRONG_DATE = 'Falsches Datum in der Adresse';
    private const OLD_ADDRESS = 'Frühere Adresse, leitet auf die heutige weiter';
    private const TOO_MANY_REDIRECTS = 'Zu viele Weiterleitungen';
    private const MAX_REDIRECTS = 5;

    /** Vergleich mit einem Zeichen, das die Tabelle nicht speichern kann (utf8mb3): Dort steht der Slug sicher nicht. */
    private const CHARSET_ERRORS = [1267, 1366, 3988];

    private ?Router $router = null;
    private ?SlugSuggestions $suggestions = null;
    private bool $suggesting = false;
    private bool $redirectsUnreadable = false;
    /** @var list<string>|null */
    private ?array $themeRoutes = null;

    /**
     * Befund für ein eigenes Ziel.
     *
     * @return array{status: string, reason: string, final: string} `status`: ok, redirect, mismatch, broken oder unverifiable;
     *                                                              `final`: vorgeschlagene Adresse oder ''
     */
    public function check(LinkTarget $target): array
    {
        if ($target->kind === LinkTarget::INVALID) {
            $mistake = LinkTarget::mistake($target->url);

            return $mistake !== '' ? self::finding(self::BROKEN, $mistake, LinkTarget::corrected($target->url)) : self::finding(self::UNVERIFIABLE, 'Adresse ohne / am Anfang');
        }
        if ($target->kind === LinkTarget::EXTERNAL) {
            return self::finding(self::UNVERIFIABLE, 'Fremde Adresse');
        }
        $finding = $this->fromPlugins(self::split($target->url)[0], '')
            ?? ($target->kind === LinkTarget::FILE ? $this->file($target->url) : $this->path($target->url, 0));
        if ($finding['status'] === self::BROKEN && $this->redirectsUnreadable) {
            $finding['reason'] .= ' (Weiterleitungen waren nicht lesbar)';
        }
        $base = rtrim(defined('SITE_URL_PATH') ? (string) SITE_URL_PATH : '', '/');
        if ($base !== '' && str_starts_with($finding['final'], '/') && preg_match('#^' . preg_quote($base, '#') . '(?:[/?\#]|$)#', $finding['final']) !== 1) {
            $finding['final'] = $base . $finding['final'];
        }

        return ['reason' => mb_substr($finding['reason'], 0, 190), 'final' => strlen($finding['final']) <= LinkTarget::MAX_LENGTH ? $finding['final'] : ''] + $finding;
    }

    /** @return string '' = erreichbar (auch veraltet oder abweichend), sonst der Grund */
    public function problem(LinkTarget $target): string
    {
        $finding = $this->check($target);

        return in_array($finding['status'], [self::OK, self::REDIRECT, self::MISMATCH], true) ? '' : $finding['reason'];
    }

    /** Ist ein Plugin beim Nachschlagen der Routen ausgefallen? Unbekannte Adressen gelten dann als nicht prüfbar. */
    public function hadRouteErrors(): bool
    {
        return ($this->router ??= Router::forLookup())->lookupFailed();
    }

    // ── Dateien, Weiterleitungen, Verteilung ────────────────────────────────

    /** @return Finding */
    private function file(string $path): array
    {
        $relative = rawurldecode(substr($path, strlen('/uploads/')));
        if (str_contains($relative, '..') || str_contains($relative, "\0")) {
            return self::broken('Ungültiger Dateipfad');
        }
        $root = rtrim(defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : ABSPATH . 'uploads', '/\\') . '/';

        return is_file($root . $relative) ? self::ok() : ($this->redirected($path, 0) ?? self::broken('Datei fehlt in der Mediathek'));
    }

    /**
     * Dieselbe Reihenfolge wie `Router::dispatch()`: vorhandene Datei, Weiterleitungsregel, Route, Startseiten-Alias, Seite.
     *
     * @return Finding
     */
    private function path(string $url, int $hops): array
    {
        [$path, $page, $pageQuery] = self::split($url);
        $decoded = LinkTarget::decode($path);
        // `/index.php` nimmt der Webserver zwar an, der Router kennt die Adresse aber nicht.
        if ($path === '/' || ($path !== '/index.php' && !str_contains($decoded, '..') && !str_contains($decoded, "\0") && is_file(ABSPATH . ltrim($decoded, '/')))) {
            return self::ok();
        }
        if (($redirected = $this->redirected($path, $hops)) !== null) {
            return $redirected;
        }

        $context = ContentLocalizationService::getInstance()->resolveRequestContext($path);
        $base = (string) $context['base_uri'];
        $locale = (string) $context['locale'];
        // Den Adminbereich gibt es nur ohne Sprachkürzel, `/en/admin` liefert 404.
        if ($base !== $path && preg_match('#^/admin(?:/|$)#', $base) === 1) {
            return self::broken('Der Adminbereich hat keine Adresse je Sprache');
        }
        if ($base === '/' || preg_match('#^/(?:admin|api|member|dashboard)(?:/|$)#', $base) === 1) {
            return self::ok();
        }
        if (($answer = $this->fromPlugins($base, $locale)) !== null) {
            return $answer;
        }

        // Der Browser schickt Umlaute und Leerzeichen kodiert, und der Router schlägt sie so nach. Kodierte Zeichen passen auf kein
        // Muster `:slug`; so kommt auch kein Zeichen in eine Abfrage, das alte Tabellen (utf8mb3) nicht vergleichen können.
        $base = (string) preg_replace_callback('/[^\x21-\x7E]/', static fn (array $char): string => rawurlencode($char[0]), $base);
        $post = null;
        foreach ($this->routes($base) as $route) {
            if (self::isPostRoute($route)) {
                $post ??= $route;
                continue;
            }
            $finding = $this->route($route, $base, $locale, $page);

            // Die richtige Adresse behält die Seitenzahl des Links.
            return $pageQuery !== '' && $finding['final'] !== '' && in_array($finding['status'], [self::REDIRECT, self::MISMATCH], true)
                ? ['final' => $finding['final'] . $pageQuery] + $finding
                : $finding;
        }
        // Versionsnummern mit Punkt passen auf kein Routenmuster; die Website meldet für sie beim Aufruf eine eigene Route an.
        if (preg_match('#^/download/([^/]+)/([^/]*\.[^/]*)$#', $base, $download) === 1) {
            return $this->downloadFile($download[1], $download[2]);
        }
        if ($post !== null) {
            $finding = $this->post($post, $base, $locale);

            return $finding['status'] === self::BROKEN && $this->matchesThemeRoute($base) ? self::ok() : $finding;
        }
        if (trim((string) \get_option('landing_slug', ''), '/') === trim($base, '/') || $this->matchesThemeRoute($base)) {
            return self::ok();
        }

        return $this->page(trim($base, '/'), $locale);
    }

    /**
     * Folgt einer Weiterleitungsregel bis zum Ziel.
     *
     * @return Finding|null null = keine Regel
     */
    private function redirected(string $path, int $hops): ?array
    {
        $rule = $this->rule($path);
        if ($rule === null) {
            return null;
        }
        if ($hops >= self::MAX_REDIRECTS) {
            return self::broken(self::TOO_MANY_REDIRECTS);
        }
        $url = trim($rule['target_url']);
        $target = LinkCheckService::target($url);
        // Kurzadressen auf fremde Seiten sind gewollt; ob das Ziel dort lebt, prüft die eigene Fundstelle der Regel.
        if ($target === null || !in_array($target->kind, [LinkTarget::INTERNAL, LinkTarget::FILE], true)) {
            return self::ok();
        }
        $finding = $target->kind === LinkTarget::FILE ? $this->file($target->url) : $this->path($target->url, $hops + 1);
        if ($finding['status'] === self::BROKEN) {
            return $finding['reason'] === self::TOO_MANY_REDIRECTS || str_starts_with($finding['reason'], 'Weiterleitung führt')
                ? $finding : self::broken('Weiterleitung führt ins Leere: ' . $finding['reason'], $finding['final']);
        }
        if ($finding['status'] === self::UNVERIFIABLE || !in_array($rule['redirect_type'], [301, 308], true)) {
            // Eine vorübergehende Weiterleitung (302) macht den Link nicht veraltet.
            return $finding['status'] === self::UNVERIFIABLE ? $finding : self::ok();
        }
        $own = str_starts_with($url, '/') || in_array(LinkTarget::parse($url)?->kind, [LinkTarget::INTERNAL, LinkTarget::FILE], true);
        // Adressen einer Hub-Domain bleiben vollständig, sonst reicht der Pfad samt Abfrage und Anker der Regel.
        $final = $own && !str_starts_with($url, '/') ? ((string) preg_replace('#^https?://[^/?\#]+#i', '', $url) ?: '/') : $url;

        return self::finding(self::REDIRECT, 'Weiterleitung auf eine neue Adresse', $finding['status'] !== self::OK && $finding['final'] !== '' ? $finding['final'] : $final);
    }

    /** @return array{target_url: string, redirect_type: int}|null */
    private function rule(string $path): ?array
    {
        try {
            return RedirectService::getInstance()->findRedirect($path, (string) parse_url((string) SITE_URL, PHP_URL_HOST), false);
        } catch (\Throwable $e) {
            if (!self::isCharsetError($e) && !$this->redirectsUnreadable) {
                $this->redirectsUnreadable = true;
                Logger::instance()->withChannel('seo')->warning('Weiterleitungen konnten bei der Link-Prüfung nicht gelesen werden.', ['exception' => $e->getMessage()]);
            }

            return null;
        }
    }

    /** @return Finding|null null = kein Plugin äußert sich */
    private function fromPlugins(string $path, string $locale): ?array
    {
        $answer = Hooks::applyFilters(self::FILTER, false, $path, $locale);

        return match (true) {
            $answer === true => self::ok(),
            is_string($answer) && trim($answer) !== '' => self::broken(trim($answer)),
            default => null,
        };
    }

    /**
     * Routen in der Reihenfolge, in der die Website sie prüft. Manche Plugins melden ihre Route am laufenden Router an statt am
     * übergebenen; sie gehen den Beitragsmustern vor.
     *
     * @return list<Route>
     */
    private function routes(string $path): array
    {
        $this->router ??= Router::forLookup();
        $routes = $this->router->matchingRoutes($path);

        return array_all($routes, self::isPostRoute(...)) ? [...Router::instance()->matchingRoutes($path), ...$routes] : $routes;
    }

    /** @param Route $route */
    private static function isPostRoute(array $route): bool
    {
        return in_array(self::method($route['callback']), ['renderBlogSingle', 'renderLegacyBlogSingle'], true);
    }

    private static function method(callable $callback): string
    {
        return is_array($callback) && $callback[0] instanceof ThemeRouter ? (string) $callback[1] : '';
    }

    /**
     * @param Route $route
     * @return Finding
     */
    private function route(array $route, string $base, string $locale, int $page): array
    {
        $method = self::method($route['callback']);
        $slug = rawurldecode($route['params'][0] ?? '');
        if (is_array($route['callback']) && $route['callback'][0] instanceof PublicRouter) {
            if ($route['pattern'] === CookiePage::ALIAS_PATH || ($route['pattern'] === CookiePage::OLD_PATH && CookiePage::conflict() === null)) {
                return self::finding(self::REDIRECT, self::OLD_ADDRESS, CookiePage::path($locale));
            }
            $modules = CoreModuleService::getInstance();
            $off = match ($route['pattern']) {
                '/order' => !$modules->isModuleEnabled('subscription_ordering') || !$modules->isModuleEnabled('subscription_public_pricing'),
                default => false,
            };

            return $off ? self::broken('Das Modul für diese Seite ist ausgeschaltet') : self::ok();
        }
        if (str_starts_with($route['pattern'], '/downloads') && $route['pattern'] !== '/downloads/file/:slug' && !DownloadPage::isEnabled()) {
            $file = $route['pattern'] === '/downloads/:slug' ? $this->downloadFile($slug, '') : self::broken('');

            return self::broken('Die öffentliche Download-Seite ist ausgeschaltet', $file['status'] === self::OK ? '/download/' . strtolower($slug) : '');
        }
        $archives = new ThemeArchiveRepository();
        $available = fn (): string => ContentLocalizationService::getInstance()->buildPostAvailabilitySql('p', $locale);
        switch ($method) {
            case 'serveLlmsTxt':
                return AiCrawlerService::llmsTxt() === null ? self::broken('Die Datei ist nicht eingeschaltet') : self::ok();
            case 'renderBlogIndex':
                return $this->paged(self::ok(), $page, $route['callback'][0]->configuredPostsPerPage(9), fn (): int => $this->countPosts($locale), $base, $locale);
            case 'renderCategoryArchive':
            case 'renderTagArchive':
                return $this->term($route, $method === 'renderCategoryArchive' ? 'category' : 'tag', $slug, $base, $locale, $page);
            case 'renderCategoryArchiveIndex':
                return $this->paged(self::termAddress('category', '', '', $base, $locale), $page, ThemeRouter::CATEGORY_INDEX_PER_PAGE, fn (): int => count($archives->getPublishedCategoryOverview($locale, $available())), $base, $locale);
            case 'renderTagArchiveIndex':
                return $this->paged(self::termAddress('tag', '', '', $base, $locale), $page, ThemeRouter::TAG_INDEX_PER_PAGE, fn (): int => count($archives->getPublishedTagOverview($locale, $available())), $base, $locale);
            case 'renderAuthorPage':
                $author = $route['callback'][0]->resolveAuthorPageProfile($slug, false);

                return $author === null
                    ? self::broken('Autorenseite nicht gefunden oder nicht öffentlich')
                    : $this->paged(self::ok(), $page, $route['callback'][0]->configuredPostsPerPage(10), fn (): int => $this->countPosts($locale, 'p.author_id = ?', [(int) $author['id']]), $base, $locale);
            case 'renderContact':
                return $this->contact($locale);
            case 'renderContactForm':
            case 'redirectLegacyContactForm':
                $key = FormService::normalizeKey($slug);
                if (FormService::getInstance()->findPublic($key) === null) {
                    return self::broken('Formular nicht gefunden oder nicht aktiv');
                }

                return $method === 'renderContactForm' ? self::ok() : self::finding(self::REDIRECT, self::OLD_ADDRESS, FormFrontendController::formPath($key, $locale));
        }
        if ($slug === '') {
            $type = $this->contentType($route['pattern']);

            return $type === null ? self::ok() : $this->paged(self::ok(), $page, $type->perPage, static fn (): int => ContentEntryRepository::getInstance()->countPublic($type, $locale), $base, $locale, false);
        }
        if (preg_match('#/kb/:slug$#', $route['pattern']) === 1) {
            $entries = EntryRepository::instance();
            $entry = FeatureTranslation::resolve(FeatureTranslation::KB_ENTRY, $slug, $locale, $entries->getActiveEntry(...), $entries->getEntryBySlug(...));

            return $entry === null
                ? $this->unknown('Glossareintrag fehlt oder ist nicht aktiv', 'kb_entry', '/kb/', $slug, $locale)
                : self::featureAddress(FeatureTranslation::localize(FeatureTranslation::KB_ENTRY, $entry, $locale), '/kb/', $slug, $locale);
        }
        if (str_starts_with($route['pattern'], '/download')) {
            return $this->download($route, strtolower($slug), $locale);
        }
        if (str_ends_with($route['pattern'], '/:catSlug') && in_array($route['pattern'], ['/feed/:catSlug', '/' . AggregatorSettings::archiveSlug() . '/:catSlug'], true)) {
            $category = AggregatorRepository::getInstance()->categoryBySlug(strtolower($slug));

            return $category !== null && (int) ($category['is_public'] ?? 0) === 1 ? self::ok() : self::broken('Feed-Bereich nicht gefunden');
        }
        $type = str_ends_with($route['pattern'], '/:slug') ? $this->contentType(substr($route['pattern'], 0, -strlen('/:slug'))) : null;

        return $type !== null ? $this->entry($type, $slug, $locale) : self::ok();
    }

    // ── Archive ─────────────────────────────────────────────────────────────

    /**
     * Seitenzahl eines Archivs: Seiten hinter der letzten liefern 404.
     *
     * @param Finding $finding Befund des Archivs selbst
     * @param \Closure(): int $total
     * @return Finding
     */
    private function paged(array $finding, int $page, int $perPage, \Closure $total, string $base, string $locale, bool $knowsOldName = true): array
    {
        // `?p=2` kennen nur Blog, Kategorien, Schlagwörter und Autoren; anderswo öffnet dieselbe Adresse Seite 1.
        if (abs($page) < 2 || ($page < 0 && !$knowsOldName)) {
            return $finding;
        }
        $page = abs($page);
        $last = max(1, (int) ceil($total() / max(1, $perPage)));

        return $page <= $last ? $finding : self::broken(sprintf('Seite %d gibt es in diesem Archiv nicht (letzte Seite: %d)', $page, $last), $finding['final'] !== '' ? $finding['final'] : self::localized($base, $locale));
    }

    /** @param list<mixed> $params */
    private function countPosts(string $locale, string $where = '1 = 1', array $params = []): int
    {
        $db = Database::instance();

        return (int) $db->get_var(
            "SELECT COUNT(*) FROM {$db->getPrefix()}posts p WHERE " . \cms_post_publication_where('p') . ' AND ' . ContentLocalizationService::getInstance()->buildPostAvailabilitySql('p', $locale) . " AND {$where}",
            $params
        );
    }

    /**
     * Archive ohne veröffentlichten Beitrag in dieser Sprache liefern 404.
     *
     * @param Route $route
     * @return Finding
     */
    private function term(array $route, string $type, string $slug, string $base, string $locale, int $page): array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $archive = new ThemeArchiveRepository();
        $terms = TermTranslationService::getInstance();
        $slug = $type === 'tag' ? $archive->normalizeArchiveSlug($slug) : trim($slug);
        $table = $prefix . TermTranslationService::TYPES[$type];
        $english = DraftFields::english('slug');
        $translated = $terms->idBySlug($type, $slug, $locale);
        $row = $slug === '' ? null : $db->get_row(
            "SELECT id, slug, {$english} FROM {$table} WHERE id = ? OR slug = ? OR ({$english} IS NOT NULL AND {$english} <> '' AND {$english} = ?) ORDER BY (id = ?) DESC LIMIT 1",
            [$translated, $slug, $slug, $translated]
        );
        if ($row === null) {
            // Schlagwörter aus der Zeit vor 4.3.6 stehen bis zur Übernahme als Freitext am Beitrag.
            if ($type === 'tag' && !$archive->legacyTagsMigrated()) {
                return self::ok();
            }

            return $this->unknown($type === 'category' ? 'Kategorie nicht gefunden' : 'Schlagwort nicht gefunden', $type, '/' . \cms_get_archive_base($type, $locale) . '/', $slug, $locale);
        }

        $id = (int) $row->id;
        $ids = $type === 'category' ? ($archive->getCategoryArchiveIds($id) ?: [$id]) : [$id];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $member = $type === 'category'
            ? "(p.category_id IN ({$marks}) OR EXISTS (SELECT 1 FROM {$prefix}post_category_rel r WHERE r.post_id = p.id AND r.category_id IN ({$marks})))"
            : "EXISTS (SELECT 1 FROM {$prefix}post_tag_rel r WHERE r.post_id = p.id AND r.tag_id IN ({$marks}))";
        $params = $type === 'category' ? [...$ids, ...$ids] : $ids;
        $found = $db->get_var(
            "SELECT p.id FROM {$prefix}posts p WHERE " . \cms_post_publication_where('p') . ' AND ' . ContentLocalizationService::getInstance()->buildPostAvailabilitySql('p', $locale) . " AND {$member} LIMIT 1",
            $params
        );
        if ($found === null) {
            return self::broken(($type === 'category' ? 'Kategorie' : 'Schlagwort') . ' ohne veröffentlichte Beiträge');
        }

        return $this->paged(
            self::termAddress($type, $slug, (string) $terms->localize($type, (array) $row, $locale)['slug'], $base, $locale),
            $page,
            $route['callback'][0]->configuredPostsPerPage(10),
            fn (): int => $this->countPosts($locale, $member, $params),
            $base,
            $locale
        );
    }

    /**
     * Archive öffnen auch unter dem Pfad einer anderen Sprache oder unter dem früheren Pfad. Die richtige Adresse kennt `cms_get_archive_path()`.
     *
     * @param string $requested Slug im Link, '' bei der Übersicht aller Begriffe
     * @param string $slug Slug in der Sprache des Links
     * @return Finding
     */
    private static function termAddress(string $type, string $requested, string $slug, string $base, string $locale): array
    {
        $segment = \cms_get_archive_base($type, $locale);
        // Einen Slug mit Umlaut kann die Archivroute nicht öffnen; dann bleibt die Adresse, die geht.
        if (preg_match('/^[A-Za-z0-9_-]*$/', $slug) !== 1) {
            return self::ok();
        }
        $sameSlug = $type === 'tag'
            ? SlugSuggestions::normalize($requested) === SlugSuggestions::normalize($slug)
            : strcasecmp($requested, $slug) === 0;

        return explode('/', trim($base, '/'))[0] === $segment && $sameSlug
            ? self::ok()
            : self::finding(self::MISMATCH, $sameSlug ? 'Archivpfad einer anderen Sprache oder früherer Archivpfad' : self::OTHER_LOCALE, \cms_get_archive_path($type, $slug, $locale));
    }

    // ── Beiträge und Seiten ─────────────────────────────────────────────────

    /**
     * Wie `ThemeRouter::renderBlogSingle()`, samt dessen Rückfällen auf andere Sprachen und auf Seiten.
     *
     * @param Route $route
     * @return Finding
     */
    private function post(array $route, string $base, string $locale): array
    {
        $slug = rawurldecode(trim((string) end($route['params']), '/'));
        $row = $this->findPost($slug, $locale);
        if ($row !== null) {
            $problem = self::visibilityProblem($row);

            return $problem !== '' ? self::broken($problem) : $this->postAddress($row, $route, $slug, $base, $locale);
        }

        $permalinks = PermalinkService::getInstance();
        if ($locale === 'de' && ($row = $this->findPost($slug, 'en')) !== null && self::visibilityProblem($row) === '') {
            return self::finding(self::MISMATCH, self::OTHER_LOCALE, self::postPath($row, 'en'));
        }
        $slugOnly = $permalinks->usesSlugOnlyStructure() && count($route['params']) === 1;
        $page = $slugOnly ? $this->pageBehindPostRoute($slug, $locale) : null;
        if ($page !== null && $page['status'] !== self::BROKEN) {
            return $page;
        }
        if ($locale !== 'de' && LocaleRegistry::fallbackFor('post') === 'redirect' && ($source = $this->findPost($slug, 'de')) !== null && strcasecmp((string) $source['slug'], $slug) === 0
            && \cms_post_is_publicly_visible($source)) {
            return self::finding(self::MISMATCH, 'Keine Fassung in dieser Sprache, öffnet die deutsche', self::postPath($source, 'de'));
        }
        if ($page !== null) {
            return $page;
        }
        if ($this->findPost($slug, null) !== null) {
            return self::broken(self::NO_LOCALE);
        }

        // Beginnt die Adressstruktur mit einem Platzhalter, passt sie auch auf Adressen eines ausgefallenen Plugins.
        return $this->unknown($slugOnly ? 'Beitrag oder Seite nicht gefunden' : self::POST_NOT_FOUND, 'post', '', $slug, $locale, str_starts_with($route['pattern'], '/:'), $slugOnly);
    }

    /**
     * @param string|null $locale null = in irgendeiner Sprache
     * @return array<string, mixed>|null
     */
    private function findPost(string $slug, ?string $locale): ?array
    {
        $db = Database::instance();
        $english = DraftFields::english('slug');
        $translatedId = $locale !== null && LocaleRegistry::isTableLocale($locale) ? TranslationRepository::getInstance()->findIdBySlug('post', $slug, $locale) : null;
        [$where, $params] = match (true) {
            $translatedId !== null => ['p.id = ?', [$translatedId]],
            $locale === 'en', $locale === null => ["(p.slug = ? OR p.{$english} = ?)", [$slug, $slug]],
            default => ['p.slug = ?', [$slug]],
        };
        $row = $db->get_row(
            "SELECT p.id, p.slug, p.{$english}, p.status, p.published_at, p.created_at FROM {$db->getPrefix()}posts p WHERE {$where}"
                . ($locale !== null ? ' AND ' . ContentLocalizationService::getInstance()->buildPostAvailabilitySql('p', $locale) : '')
                . ' ORDER BY ' . ($locale === 'en' ? "(p.{$english} = ?) DESC, " : '') . 'p.id LIMIT 1',
            $locale === 'en' ? [...$params, $slug] : $params
        );

        return $row !== null ? (array) $row : null;
    }

    /** @param array<string, mixed> $row */
    private static function postPath(array $row, string $locale): string
    {
        return PermalinkService::getInstance()->buildPostPath(ContentLocalizationService::getInstance()->localizePost($row, $locale), $locale);
    }

    /**
     * Passt die Adresse zur eingestellten Struktur, zur Sprache und zum Datum? Sonst leitet die Website dauerhaft weiter.
     *
     * @param array<string, mixed> $row
     * @param Route $route
     * @return Finding
     */
    private function postAddress(array $row, array $route, string $slug, string $base, string $locale): array
    {
        $localization = ContentLocalizationService::getInstance();
        $path = self::postPath($row, $locale);
        $expected = (string) $localization->resolveRequestContext($path)['base_uri'];
        if ($expected === $base || (string) $row['status'] === 'private') {
            return self::ok();
        }
        if (!self::isRoutable($expected)) {
            return self::broken(self::POST_NOT_FOUND);
        }
        $segments = explode('/', $expected);
        $sameSlug = strcasecmp((string) $localization->localizePost($row, $locale)['slug'], $slug) === 0;

        return match (true) {
            !$sameSlug => self::finding(self::MISMATCH, self::OTHER_LOCALE, $path),
            self::method($route['callback']) === 'renderLegacyBlogSingle' || count($route['params']) < 2 || strcasecmp($expected, $base) === 0 => self::finding(self::REDIRECT, self::OLD_ADDRESS, $path),
            default => self::finding(self::MISMATCH, count($segments) > 2 ? self::WRONG_DATE : self::OLD_ADDRESS, $path),
        };
    }

    /**
     * Struktur `/%postname%`: Die Seite öffnet unter jeder ihrer Adressen, ohne Weiterleitung.
     *
     * @return Finding|null null = keine Seite in dieser Sprache
     */
    private function pageBehindPostRoute(string $slug, string $locale): ?array
    {
        if (SiteTableService::getInstance()->hubExistsBySlug($slug)) {
            return self::ok();
        }
        $pages = PageManager::instance();
        $page = $pages->getPageBySlug($slug, $locale);
        if ($page === null || !$pages->pageMatchesLocaleAvailability($page, $locale)) {
            return null;
        }
        $problem = self::pageVisibilityProblem($page);
        $own = ContentLocalizationService::getInstance()->resolveLocalizedSlug($page, $locale);

        return match (true) {
            $problem !== '' => self::broken($problem),
            (string) $page['status'] !== 'private' && strcasecmp($own, $slug) !== 0 && self::isRoutable('/' . $own) => self::finding(self::MISMATCH, self::OTHER_LOCALE, self::localized('/' . $own, $locale)),
            default => self::ok(),
        };
    }

    /**
     * Wie `Router::dispatchDynamicPage()`: Der Slug wird so nachgeschlagen, wie er in der Adresse steht, also nicht dekodiert.
     *
     * @return Finding
     */
    private function page(string $slug, string $locale): array
    {
        if (SiteTableService::getInstance()->hubExistsBySlug($slug)) {
            return self::ok();
        }
        $pages = PageManager::instance();
        $localization = ContentLocalizationService::getInstance();
        $page = $pages->getPageBySlug($slug, $locale);
        $available = $page !== null && $pages->pageMatchesLocaleAvailability($page, $locale);
        $problem = $available ? self::pageVisibilityProblem($page) : '';
        if ($available && $problem === '') {
            $own = $localization->resolveLocalizedSlug($page, $locale);

            return match (true) {
                $own === $slug, (string) $page['status'] === 'private' => self::ok(),
                !self::isRoutable('/' . $own) => self::broken(self::NOT_FOUND),
                strcasecmp($own, $slug) === 0 => self::finding(self::REDIRECT, self::OLD_ADDRESS, self::localized('/' . $own, $locale)),
                default => self::finding(self::MISMATCH, self::OTHER_LOCALE, self::localized('/' . $own, $locale)),
            };
        }
        // /en/<slug> ohne Pfadanfang leitet auf den Beitrag weiter (Adressen aus der Zeit vor 4.0).
        if ($locale === 'en' && !str_contains($slug, '/') && ($post = $this->findPost($slug, null)) !== null && strcasecmp((string) $post['slug'], $slug) === 0
            && !in_array(trim((string) $post[DraftFields::english('slug')]), ['', (string) $post['slug']], true) && \cms_post_is_publicly_visible($post)) {
            return self::finding(self::REDIRECT, self::OLD_ADDRESS, self::postPath($post, 'en'));
        }
        if ($locale !== 'de' && LocaleRegistry::fallbackFor('page') === 'redirect' && ($source = $pages->getPageBySlug($slug, 'de')) !== null
            && (string) $source['status'] === 'published' && $pages->pageMatchesLocaleAvailability($source, 'de')) {
            return self::finding(self::MISMATCH, 'Keine Fassung in dieser Sprache, öffnet die deutsche', self::localized('/' . $source['slug'], 'de'));
        }

        return $page !== null ? self::broken($problem !== '' ? $problem : self::NO_LOCALE) : $this->unknown(self::NOT_FOUND, 'page', '/', $slug, $locale, true);
    }

    /** Anders als bei Beiträgen hält ein Datum in der Zukunft eine veröffentlichte Seite nicht zurück. */
    private static function pageVisibilityProblem(array $page): string
    {
        return (string) ($page['status'] ?? '') === 'published' ? '' : self::visibilityProblem($page);
    }

    /** Private Inhalte führen zur Anmeldung und gelten als erreichbar. */
    private static function visibilityProblem(array $row): string
    {
        $status = (string) ($row['status'] ?? '');

        return match (true) {
            $status === 'private', $status === 'published' && \cms_post_is_publicly_visible($row) => '',
            $status === 'published' => 'Erst zu einem späteren Termin veröffentlicht',
            $status === 'trash' => 'Liegt im Papierkorb',
            $status === 'pending' => 'Wartet auf Freigabe',
            default => 'Ist noch ein Entwurf',
        };
    }

    // ── Eigene Inhaltstypen, Glossar, Downloads, Formulare ──────────────────

    /** Eingeschalteter Inhaltstyp mit dem Archivpfad `/<adresse>`. */
    private function contentType(string $path): ?ContentTypeDefinition
    {
        return array_find(ContentTypeRepository::getInstance()->active(), static fn (ContentTypeDefinition $type): bool => '/' . $type->routePrefix === $path);
    }

    /** @return Finding */
    private function entry(ContentTypeDefinition $type, string $slug, string $locale): array
    {
        // Die Eintragsseite nimmt nur die gespeicherte Schreibweise an, die Datenbank findet auch andere.
        $row = preg_match('/^[a-z0-9-]{1,190}$/', $slug) === 1 ? ContentEntryRepository::getInstance()->findBySlug($type, $slug, $locale) : null;
        if ($row === null) {
            return $this->unknown('Eintrag nicht gefunden', 'content_entry', '/' . $type->routePrefix . '/', $slug, $locale, scope: $type->id);
        }
        $problem = self::visibilityProblem($row);
        $path = $type->entryPath($row, $locale);

        return match (true) {
            $problem !== '' => self::broken($problem),
            basename($path) === $slug, (string) $row['status'] === 'private' => self::ok(),
            default => self::finding(self::MISMATCH, self::OTHER_LOCALE, $path),
        };
    }

    /**
     * Glossar und Downloads führen unter jeder Sprache weiter auf den Slug dieser Sprache.
     *
     * @param array<string, mixed> $row Zeile in der Sprache des Links
     * @return Finding
     */
    private static function featureAddress(array $row, string $directory, string $slug, string $locale): array
    {
        $own = (string) ($row['localized_slug'] ?? $row['slug']);

        return mb_strtolower($own, 'UTF-8') === mb_strtolower($slug, 'UTF-8')
            ? self::ok()
            : self::finding(self::MISMATCH, self::OTHER_LOCALE, self::localized($directory . rawurlencode($own), $locale));
    }

    /**
     * @param Route $route
     * @return Finding
     */
    private function download(array $route, string $slug, string $locale): array
    {
        $service = DownloadService::getInstance();
        switch ($route['pattern']) {
            case '/downloads/category/:slug':
                $category = DownloadSecurity::isValidSlug($slug) && $service->isAvailable() ? $service->repository()->findTermBySlug('category', $slug) : null;

                return $category !== null && (string) $category['status'] === 'active' ? self::ok() : self::broken('Download-Kategorie nicht gefunden oder nicht aktiv');
            case '/downloads/file/:slug':
                $file = $this->downloadFile($slug, '');

                return $file['status'] === self::OK ? self::finding(self::REDIRECT, self::OLD_ADDRESS, '/download/' . $slug) : $file;
            case '/download/:slug':
            case '/download/:slug/:version':
                return $this->downloadFile($slug, rawurldecode($route['params'][1] ?? ''));
            case '/downloads/:slug':
                $item = FeatureTranslation::resolve(FeatureTranslation::DOWNLOAD, $slug, $locale, $service->get(...), $service->getBySlug(...));

                return match (true) {
                    $item === null => $this->unknown('Download nicht gefunden', 'download', '/downloads/', $slug, $locale),
                    ($item['status'] ?? '') !== 'published' => self::broken('Download ist nicht veröffentlicht'),
                    default => self::featureAddress(FeatureTranslation::localize(FeatureTranslation::DOWNLOAD, $item, $locale), '/downloads/', $slug, $locale),
                };
        }

        return self::ok();
    }

    /** @return Finding Datei eines Downloads; Zugriffsschutz führt zur Anmeldung und zählt als erreichbar */
    private function downloadFile(string $slug, string $version): array
    {
        $service = DownloadService::getInstance();
        $item = $service->getBySlug(strtolower(rawurldecode($slug)));
        if ($item === null) {
            return self::broken('Download nicht gefunden');
        }
        if (($item['status'] ?? '') !== 'published') {
            return self::broken('Download ist nicht veröffentlicht');
        }
        $file = $version === '' || DownloadSecurity::isValidVersion($version) ? $service->resolveVersion($item, $version === '' ? 'latest' : $version) : null;
        if ($file === null) {
            return self::broken($version === '' ? 'Download ohne Datei' : 'Diese Version gibt es nicht');
        }
        $exists = !empty($file['is_external'])
            ? DownloadSecurity::isAllowedExternalUrl((string) $file['external_url'], DownloadSettings::getInstance()->string('external_allowed_domains'))
            : $service->absolutePath($file) !== null;

        return $exists || $service->accessState($item) !== DownloadService::ACCESS_GRANTED ? self::ok() : self::broken('Datei des Downloads fehlt');
    }

    /** @return Finding Kontaktseite: Vorlage des Themes, sonst eine Seite, sonst das Kontaktformular */
    private function contact(string $locale): array
    {
        $directory = self::themeDirectory();
        if ($directory !== '' && is_file($directory . '/contact.php')) {
            return self::ok();
        }
        $pages = PageManager::instance();
        foreach (['contact', 'kontakt'] as $slug) {
            $page = $pages->getPageBySlug($slug, $locale);
            if ($page !== null && ($page['status'] ?? '') === 'published' && $pages->pageMatchesLocaleAvailability($page, $locale)) {
                return self::ok();
            }
        }

        return FormService::getInstance()->contactForm() !== null ? self::ok() : self::broken('Das Kontaktformular ist ausgeschaltet');
    }

    // ── Vorschläge ──────────────────────────────────────────────────────────

    /**
     * Befund für eine Adresse, zu der es nichts gibt, mit Vorschlag, wenn genau ein Inhalt fast gleich heißt.
     *
     * @param string $directory Pfad vor dem Slug; bei Beiträgen '', deren Adresse baut die Permalink-Struktur
     * @param bool $anyPlugin Könnte die Adresse einem ausgefallenen Plugin gehören?
     * @param bool $orPage Beitrag oder Seite (Struktur `/%postname%`)
     * @return Finding
     */
    private function unknown(string $reason, string $type, string $directory, string $slug, string $locale, bool $anyPlugin = false, bool $orPage = false, int $scope = 0): array
    {
        if ($anyPlugin && $this->hadRouteErrors()) {
            return self::finding(self::UNVERIFIABLE, 'Ein Plugin ist bei der Prüfung ausgefallen, die Adresse könnte ihm gehören');
        }
        // Ein Vorschlag wird selbst geprüft und braucht dann keinen weiteren.
        if ($this->suggesting) {
            return self::broken($reason);
        }
        $this->suggesting = true;
        try {
            return self::broken($reason, $this->suggest($type, $directory, $slug, $locale, $orPage, $scope));
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('seo')->debug('Kein Vorschlag für einen defekten Link möglich.', ['exception' => $e->getMessage()]);

            return self::broken($reason);
        } finally {
            $this->suggesting = false;
        }
    }

    private function suggest(string $type, string $directory, string $slug, string $locale, bool $orPage, int $scope): string
    {
        $this->suggestions ??= new SlugSuggestions();
        $paths = [];
        foreach ($orPage ? ['post', 'page'] : [$type] as $kind) {
            $near = $this->suggestions->nearest($kind, $slug, $locale, $scope);
            if ($near !== '') {
                $paths[] = $kind === 'post' ? $this->publicPostPath($near, $locale) : self::localized(($directory !== '' ? $directory : '/') . $near, $locale);
            }
        }
        // Alte Adressstruktur: `/2024/05/titel` oder `/titel`, der Beitrag heißt noch genauso.
        if ($type === 'page' && $paths === [] && preg_match('#^(?:blog/|\d{4}/(?:\d{1,2}/){0,2})?([^/]+)$#', $slug, $found) === 1) {
            $paths[] = $this->publicPostPath(SlugSuggestions::normalize($found[1]), $locale);
        }
        $paths = array_values(array_unique(array_filter($paths)));

        return count($paths) === 1 && $this->path($paths[0], 0)['status'] === self::OK ? $paths[0] : '';
    }

    private function publicPostPath(string $slug, string $locale): string
    {
        $row = $slug !== '' ? $this->findPost($slug, $locale) : null;

        return $row !== null && \cms_post_is_publicly_visible($row) ? self::postPath($row, $locale) : '';
    }

    // ── Theme und Hilfen ────────────────────────────────────────────────────

    /**
     * Routen des aktiven Themes. Im Adminbereich und im Cron ist das Theme nicht geladen; seine Muster kommen deshalb aus dem
     * Quelltext (`addRoute('GET', '/pfad', …)`). Lieber einen Link übersehen als eine gültige Seite melden.
     */
    private function matchesThemeRoute(string $path): bool
    {
        if ($this->themeRoutes === null) {
            $this->themeRoutes = [];
            $theme = self::themeDirectory();
            if ($theme !== '') {
                foreach ([...(glob($theme . '/*.php') ?: []), ...(glob($theme . '/{includes,inc}/*.php', GLOB_BRACE) ?: [])] as $file) {
                    if (preg_match_all('/addRoute\(\s*[\'"]GET[\'"]\s*,\s*[\'"](\/[^\'"]*)[\'"]/', (string) file_get_contents($file), $found) > 0) {
                        array_push($this->themeRoutes, ...$found[1]);
                    }
                }
            }
        }

        return array_any($this->themeRoutes, static fn (string $pattern): bool => preg_match('#^' . preg_replace('/:[a-zA-Z0-9_]+/', '[^/]+', $pattern) . '$#', $path) === 1);
    }

    private static function themeDirectory(): string
    {
        $theme = basename((string) \get_option('active_theme', ''));
        $root = defined('THEME_PATH') ? (string) THEME_PATH : ABSPATH . 'themes/';

        return $theme !== '' && is_dir($root . $theme) ? $root . $theme : '';
    }

    /** @return array{0: string, 1: int, 2: string} Pfad, Seitenzahl (0 = keine, negativ bei der alten Schreibweise `?p=`), Abfrage */
    private static function split(string $url): array
    {
        [$path, $query] = explode('?', $url, 2) + [1 => ''];
        $page = (int) substr((string) strstr($query, '='), 1);

        return [$path, str_starts_with($query, 'p=') ? -$page : $page, $query !== '' ? '?' . $query : ''];
    }

    private static function localized(string $path, string $locale): string
    {
        return ContentLocalizationService::getInstance()->buildLocalizedPath($path, $locale);
    }

    /** Öffnet der Router diese Adresse? Einen Slug mit Umlaut findet er nicht, auch wenn die Datenbank `über` und `uber` gleichsetzt. */
    private static function isRoutable(string $path): bool
    {
        return preg_match('/^[\x21-\x7E]+$/', $path) === 1;
    }

    private static function isCharsetError(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \PDOException && in_array((int) ($current->errorInfo[1] ?? 0), self::CHARSET_ERRORS, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return Finding */
    private static function finding(string $status, string $reason, string $final = ''): array
    {
        return ['status' => $status, 'reason' => $reason, 'final' => $final];
    }

    /** @return Finding */
    private static function ok(): array
    {
        return self::finding(self::OK, '');
    }

    /** @return Finding */
    private static function broken(string $reason, string $final = ''): array
    {
        return self::finding(self::BROKEN, $reason, $final);
    }
}
