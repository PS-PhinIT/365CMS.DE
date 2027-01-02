<?php
/**
 * Router Class
 *
 * Handles URL routing and request dispatching
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

if (!defined('ABSPATH')) {
    exit;
}

class Router
{
    /**
     * Filter für öffentliche Formulare mit sessiongebundenem Persistent-Token (statt Einmal-Token `form_guard`).
     * Callback: fn(array|null $current, string $routingUri, string $method): ?array – Rückgabe
     * `['action' => 'token-aktion', 'token' => 'übermittelter Token']` oder null. Themes prüfen die
     * Unterstützung über defined('\CMS\Router::PUBLIC_FORM_TOKEN_FILTER').
     */
    public const PUBLIC_FORM_TOKEN_FILTER = 'cms_public_form_persistent_token';

    /**
     * Audit 4.3.6 (REFS-24): Öffentliche POST-Routen eines Plugins ohne CSRF-Token des Cores, z. B. für signierte Aufrufe
     * fremder Systeme. Callback: fn(array $routes): array – je Eintrag `['path' => '/mein-plugin/aktion', 'verify' => callable]`.
     * Der Core übergeht seine CSRF-Prüfung nur, wenn der Pfad genau passt und `verify(string $routingUri, string $method)`
     * die Anfrage selbst geprüft hat (Signatur, eigenes Token) und `true` liefert. Einträge ohne `verify` gelten nicht.
     * Ersetzt die feste Ausnahme für das M365-Lizenz-Plugin (bis 4.3.5).
     */
    public const CSRF_EXEMPT_ROUTES_FILTER = 'cms_csrf_exempt_public_routes';

    private static ?self $instance = null;
    private string $requestUri;
    private string $requestMethod;
    private array $routes = [];
    /** @var array<string, array<string, \Closure(): bool>> Routen des Cores, die eigenen Inhalten unter derselben Adresse weichen */
    private array $yielding = [];
    private array $requestContext = [
        'uri' => '/',
        'base_uri' => '/',
        'locale' => 'de',
        'is_localized' => false,
    ];
    private bool $notFoundLogged = false;
    /** Routing-Pfad ohne Sprachpräfix des aktuellen dispatch() (für JSON-Fehler unter /api). */
    private string $routingUri = '/';
    private bool $lookupFailed = false;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Eigener Router mit den öffentlichen Routen, nur zum Nachschlagen (4.4.0, Link-Prüfung): im Adminbereich und im Cron lädt
     * die laufende Anfrage sie nicht. Er nimmt keine Anfrage an.
     *
     * 4.5.1: Ein Plugin, das dabei scheitert, nimmt den übrigen ihre Routen nicht; `lookupFailed()` sagt, dass welche fehlen können.
     */
    public static function forLookup(): self
    {
        $router = new self('/');
        Hooks::doActionIsolated('register_routes', static function (\Throwable $e) use ($router): void {
            $router->lookupFailed = true;
            Logger::instance()->withChannel('router')->warning('Ein Plugin ist beim Nachschlagen der Routen ausgefallen.', ['exception' => $e]);
        }, $router);

        return $router;
    }

    /** Ist beim Aufbau über `forLookup()` ein Plugin ausgefallen? */
    public function lookupFailed(): bool
    {
        return $this->lookupFailed;
    }

    /**
     * Alle GET-Routen, die auf einen Pfad ohne Sprachkürzel passen, in der Reihenfolge ihrer Anmeldung; eine Route ohne Platzhalter zuerst.
     *
     * @return list<array{pattern: string, callback: callable, params: list<string>}>
     */
    public function matchingRoutes(string $path): array
    {
        $matches = [];
        if (isset($this->routes['GET'][$path]) && !$this->routeYields('GET', $path)) {
            $matches[] = ['pattern' => $path, 'callback' => $this->routes['GET'][$path], 'params' => []];
        }
        foreach ($this->routes['GET'] ?? [] as $pattern => $callback) {
            $params = (string) $pattern !== $path ? $this->matchRoute((string) $pattern, $path) : false;
            if ($params !== false) {
                $matches[] = ['pattern' => (string) $pattern, 'callback' => $callback, 'params' => array_values($params)];
            }
        }

        return $matches;
    }

    private function __construct(?string $requestUri = null)
    {
        $this->requestUri = $requestUri ?? $this->resolveRequestUri();
        $this->requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $this->registerDefaultRoutes();
    }

    private function resolveRequestUri(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';

        if (($pos = strpos($uri, '?')) !== false) {
            $uri = substr($uri, 0, $pos);
        }

        // Nur das Präfix des Installationsverzeichnisses entfernen, nicht jedes Vorkommen im Pfad.
        $basePath = rtrim((string) SITE_URL_PATH, '/');
        if ($basePath !== '' && ($uri === $basePath || str_starts_with($uri, $basePath . '/'))) {
            $uri = substr($uri, strlen($basePath));
        }

        return '/' . trim($uri, '/');
    }

    private function registerDefaultRoutes(): void
    {
        if ($this->isApiRequest($this->requestUri)) {
            $this->loadRouteModule('ApiRouter');
            return;
        }

        if ($this->isAdminRequest($this->requestUri)) {
            $this->loadRouteModule('AdminRouter');
            return;
        }

        // 4.4.4: ohne Sprachpräfix prüfen; `/en/member/…` fand sonst keine Route und endete mit 404.
        if ($this->isMemberRequest((string) Services\ContentLocalizationService::getInstance()->resolveRequestContext($this->requestUri)['base_uri'])) {
            $this->loadRouteModule('MemberRouter');
            return;
        }

        $this->loadRouteModule('PublicRouter');
        // 4.1.0 (1c): Entra-ID-Anmeldung unter /cms-login/sso/ (Start, Callback).
        if (str_starts_with($this->requestUri, '/cms-login/sso/')) {
            $this->loadRouteModule('SsoRouter');
        }
        // 4.1.0 (5a): Webhooks und Rücksprung der Zahlungsanbieter.
        if (str_starts_with($this->requestUri, '/payments/')) {
            $this->loadRouteModule('PaymentRouter');
        }
        $this->loadRouteModule('ThemeRouter');
    }

    private function loadRouteModule(string $moduleName): void
    {
        $className = 'CMS\\Routing\\' . $moduleName;
        if (!class_exists($className, false)) {
            $file = CORE_PATH . 'Routing/' . $moduleName . '.php';
            if (!is_file($file)) {
                Logger::instance()->withChannel('router')->warning('Route module file not found.', [
                    'module' => $moduleName,
                    'file' => $file,
                ]);
                return;
            }

            require_once $file;
        }

        if (!class_exists($className)) {
            Logger::instance()->withChannel('router')->warning('Route module class could not be loaded.', [
                'module' => $moduleName,
                'class' => $className,
            ]);
            return;
        }

        $module = new $className($this);
        if (!method_exists($module, 'registerRoutes')) {
            Logger::instance()->withChannel('router')->warning('Route module does not expose registerRoutes().', [
                'module' => $moduleName,
                'class' => $className,
            ]);
            return;
        }

        $module->registerRoutes();
    }

    /**
     * Konto-Weiche (4.1.0): abgelaufenes Passwort → nur Passwortänderung; MFA-Zwang ohne Faktor → nur Einrichtung.
     * Die Entscheidung trifft `MfaEnforcementService::decide()`; hier nur Kontext sammeln und antworten.
     *
     * @return bool true, wenn die Anfrage beantwortet wurde
     */
    private function enforceAccountGates(string $routingUri, string $method): bool
    {
        // „Als Benutzer ansehen“ (4.5.4): Die Weiche schickt das angesehene Konto sonst auf gesperrte Seiten.
        if (Http\ReadOnlyMode::active()) {
            return false;
        }
        $auth = Auth::instance();
        $user = $auth->currentUser();
        if ($user === null || $auth->isBearerAuthenticated()) {
            return false;
        }

        $userId = (int) ($user->id ?? 0);
        $decision = Services\Security\MfaEnforcementService::getInstance()->decisionForUser(
            $user,
            $routingUri,
            $method,
            $this->isApiRequest($routingUri),
            is_string($_POST['action'] ?? null) ? (string) $_POST['action'] : ''
        );
        if ($decision === null) {
            return false;
        }

        if ($decision['gate'] === 'mfa' && empty($_SESSION['mfa_enforcement_logged'])) {
            $_SESSION['mfa_enforcement_logged'] = 1;
            AuditLogger::instance()->log(
                AuditLogger::CAT_SECURITY,
                'mfa_enforcement_redirect',
                'MFA-Zwang: Konto ohne zweiten Faktor zur Einrichtung umgeleitet.',
                'user',
                $userId,
                ['role' => (string) ($user->role ?? ''), 'path' => $routingUri]
            );
        }

        if ($decision['type'] === 'json') {
            http_response_code((int) ($decision['status'] ?? 403));
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
            echo json_encode(['error' => (string) ($decision['error'] ?? 'forbidden')]);

            return true;
        }

        if ($decision['gate'] === 'password') {
            $_SESSION['member_alert'] ??= [
                'type' => 'warning',
                'message' => 'Dein Passwort ist abgelaufen. Bitte vergib ein neues Passwort, um fortzufahren.',
                'payload' => [],
            ];
        }

        $this->redirect((string) ($decision['target'] ?? '/'), 303);

        return true;
    }

    private function isApiRequest(string $uri): bool
    {
        return $uri === '/api' || str_starts_with($uri, '/api/');
    }

    private function isAdminRequest(string $uri): bool
    {
        return $uri === '/admin' || str_starts_with($uri, '/admin/');
    }

    private function isMemberRequest(string $uri): bool
    {
        $prefixes = ['/member', '/dashboard'];
        foreach ($prefixes as $prefix) {
            if ($uri === $prefix || str_starts_with($uri, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    public function addRoute(string $method, string $path, callable $callback): void
    {
        $this->routes[$method][$path] = $callback;
        if (isset($this->yielding[$method][$path])) {
            unset($this->yielding[$method][$path]);
            if ($path === Services\Cookies\CookiePage::PATH) {
                Services\Cookies\CookiePage::takenByRoute();
            }
        }
    }

    /**
     * Route, die nur gilt, solange unter der Adresse nichts Eigenes liegt (4.5.2, `/cookies`). Meldet ein Plugin oder ein Inhaltstyp
     * dieselbe Adresse an, ersetzt er sie; hasRouteSegment() zählt sie nicht als belegt.
     *
     * @param \Closure(): bool $yields true = die Adresse gehört einer Seite, Hub-Site oder Weiterleitung
     */
    public function addYieldingRoute(string $method, string $path, callable $callback, \Closure $yields): void
    {
        $this->routes[$method][$path] = $callback;
        $this->yielding[$method][$path] = $yields;
    }

    /** Gehört die Route unter dieser Adresse noch dem Core? */
    public function isYieldingRoute(string $path, string $method = 'GET'): bool
    {
        return isset($this->yielding[$method][$path]);
    }

    private function routeYields(string $method, string $path): bool
    {
        return isset($this->yielding[$method][$path]) && ($this->yielding[$method][$path])();
    }

    /** Gibt es für diesen Pfad eine eigene Route ohne Platzhalter? */
    public function hasRoute(string $path, string $method = 'GET'): bool
    {
        return isset($this->routes[$method][$path]);
    }

    /** Gibt es schon eine Route, deren erster Pfadteil `$segment` ist? Routen mit Platzhalter vorn zählen nicht. */
    public function hasRouteSegment(string $segment): bool
    {
        foreach ($this->routes as $method => $routes) {
            foreach (array_keys($routes) as $path) {
                if (!isset($this->yielding[$method][$path]) && explode('/', trim((string) $path, '/'), 2)[0] === $segment) {
                    return true;
                }
            }
        }

        return false;
    }

    public function dispatch(): void
    {
        $method = $this->requestMethod;
        $routeMethod = $method === 'HEAD' ? 'GET' : $method;
        $uri = $this->requestUri;
        Debug::checkpoint('router.dispatch.start', ['method' => $method, 'uri' => $uri]);
        $this->requestContext = Services\ContentLocalizationService::getInstance()->resolveRequestContext($uri);
        $routingUri = (string)($this->requestContext['base_uri'] ?? $uri);
        $this->routingUri = $routingUri;
        // 4.6.1 (B46-05): vor jedem Validator; ein eben erschienener Inhalt darf nicht hinter einem alten Stand verschwinden.
        if (!str_starts_with($routingUri . '/', '/admin/')) {
            Services\Content\PublicationClock::tick();
        }

        $this->applyRequestCacheHeaders($routingUri, $method);

        // 4.4.0 (V50-64): Ein Vorabruf darf nichts auslösen; Konto, Bestellung, Downloads und Aktionen lädt erst der Klick.
        if (Http\PrefetchRequest::isPrefetch() && !Http\PrefetchRequest::isSafePath($routingUri)
            && Services\OptionStore::getInstance()->get('perf_prefetch', '0') === '1') {
            http_response_code(503);
            header('Cache-Control: no-store');
            return;
        }

        // Apache-ErrorDocument (siehe .htaccess): Der Webserver leitet eigene Fehler (z. B. 403 für gesperrte
        // Pfade) intern an index.php weiter und setzt REDIRECT_STATUS. Normales Rewrite-Routing liefert 200.
        $webServerErrorStatus = (int) ($_SERVER['REDIRECT_STATUS'] ?? 0);
        if ($webServerErrorStatus >= 400 && $webServerErrorStatus <= 599 && !$this->isApiRequest($routingUri)) {
            $this->renderError($webServerErrorStatus);
            return;
        }

        if ($this->maybeRedirectWwwAliasHost()) {
            return;
        }

        if ($this->maybeRedirectHubAccountPath($routingUri)) {
            return;
        }

        if ($this->maybeRedirectHubAliasDomain($routingUri)) {
            return;
        }

        if (class_exists('\\CMS\\Services\\RedirectService')) {
            $redirect = Services\RedirectService::getInstance()->findRedirect(
                $uri,
                (string)($_SERVER['HTTP_HOST'] ?? '')
            );
            if (is_array($redirect) && !empty($redirect['target_url']) && !Services\Downloads\DownloadPage::hidesRedirect($uri, (string) $redirect['target_url'])) {
                // 4.6.1 (B46-09): Führt die Regel auf einen eigenen Inhalt, entscheidet erst dessen Sichtbarkeit.
                $verdict = Routing\RedirectGate::check($this, (string) $redirect['target_url']);
                if ($verdict === Routing\RedirectGate::LOGIN) {
                    $this->redirect(Routing\ContentVisibility::loginRedirectPath($this->getRequestLocale()), 302);
                    return;
                }
                if ($verdict === Routing\RedirectGate::DENIED) {
                    $this->renderAccessDenied();
                    return;
                }
                if ($verdict === Routing\RedirectGate::GONE) {
                    $this->renderError(410);
                    return;
                }
                if ($verdict === Routing\RedirectGate::OPEN) {
                    $this->redirectToRuleTarget((string)$redirect['target_url'], (int)($redirect['redirect_type'] ?? 301));
                }
            }
        }

        if ($this->isApiRequest($routingUri)) {
            // Optional: API-Clients per JWT-Bearer-Token anmelden (nur wenn JWT_SECRET gesetzt ist).
            Auth::instance()->authenticateBearerToken();
        }

        if ($this->shouldServeMaintenancePage($routingUri)) {
            $this->renderMaintenancePage($routingUri);
            return;
        }

        // 4.1.0: Konto-Weiche (Passwort-Ablauf, rollenbasierter MFA-Zwang) – vor jedem Inhalt und vor dem CSRF-Block.
        if ($this->enforceAccountGates($routingUri, $method)) {
            return;
        }

        // `/newsletter/`: Anmeldung prüft ihr eigenes Token; Bestätigen/Abmelden sind über das geheime Empfänger-Token
        // geschützt, und die One-Click-Abmeldung (RFC 8058) senden Postfachanbieter grundsätzlich ohne Token.
        // `/cms-verify-email`, `/cms-confirm-email-change`: Die Bestätigungsseite wird aus dem Mailprogramm ohne Sitzung
        // geöffnet (Sitzungs-Cookie ist SameSite=Strict); geschützt ist der POST über den geheimen Bestätigungs-Token.
        // `/payments/webhook/`: Aufrufe der Zahlungsanbieter ohne Sitzung; geprüft wird die Signatur bzw. der Abruf beim Anbieter.
        // `/cms-community-unsubscribe/`: Abmeldelink der Community-Mails, geschützt über das HMAC-Token; One-Click (RFC 8058) ohne Sitzung.
        // `/cms-contents-unsubscribe/`: Abmeldelink der Sammelnachricht über neu freie Inhalte (4.6.2), ebenso.
        // `/preview/live`: Live-Vorschau im Editor (V44-03); prüft Anmeldung, Recht und das Token des Editors selbst.
        $csrfBypassPrefixes = ['/contact/', '/newsletter/', '/cms-community-unsubscribe/', '/cms-contents-unsubscribe/', '/payments/webhook/'];
        $csrfBypassExact = ['/login', '/register', '/forgot-password', '/cms-login', '/cms-register', '/cms-password-forgot', '/cms-verify-email', '/cms-confirm-email-change', '/logout', '/contact', '/kontakt', '/comments/post', '/mfa-challenge', '/mfa-setup', '/mfa-disable', Services\Content\LivePreviewService::ROUTE, '/view-as/end'];
        $isProtectedMethod = in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true);

        if ($isProtectedMethod
            && !$this->isPluginVerifiedPublicRequest($routingUri, $method)
            && !$this->isApiRequest($routingUri)
            && !$this->isAdminRequest($routingUri)
            && !$this->isMemberRequest($routingUri)
            && !in_array($routingUri, $csrfBypassExact, true)
            // `/upload` (4.5.2): UploadIntake prüft sein eigenes Token, je Teilstück ein neues. Nur solange die Seite an und die Route die des Cores ist.
            && !($routingUri === Services\PublicUpload\UploadPage::PATH && $this->isYieldingRoute($routingUri, $method) && !$this->routeYields($method, $routingUri))
            && !array_reduce($csrfBypassPrefixes, fn(bool $carry, string $prefix): bool => $carry || str_starts_with($routingUri, $prefix), false)
        ) {
            $csrfToken = trim((string) ($_POST['csrf_token'] ?? ''));
            $hasValidPersistentFormToken = false;

            // Generischer Weg: Theme/Plugin nennt Token-Aktion und Token für dieses Formular.
            $persistentFormToken = Hooks::applyFilters(self::PUBLIC_FORM_TOKEN_FILTER, null, $routingUri, $method);
            if (is_array($persistentFormToken)) {
                $persistentAction = trim((string) ($persistentFormToken['action'] ?? ''));
                $persistentToken = trim((string) ($persistentFormToken['token'] ?? ''));
                $hasValidPersistentFormToken = $persistentAction !== ''
                    && $persistentToken !== ''
                    && Security::instance()->verifyPersistentToken($persistentToken, $persistentAction);
            }

            if (!$hasValidPersistentFormToken && $csrfToken === '') {
                $this->respondWithPublicPostNotFound($routingUri);
            }

            if (!$hasValidPersistentFormToken && !Security::instance()->verifyToken($csrfToken, 'form_guard')) {
                http_response_code(403);
                Logger::instance()->withChannel('router')->warning('CSRF validation failed.', [
                    'method' => $method,
                    'routing_uri' => $routingUri,
                ]);
                if ($this->isAjaxRequest()) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => 'CSRF-Sicherheitsüberprüfung fehlgeschlagen.']);
                } else {
                    $this->renderError(
                        403,
                        'Sicherheitsprüfung fehlgeschlagen',
                        'Das Formular war abgelaufen oder ungültig. Lade die vorherige Seite neu und sende es erneut.'
                    );
                }
                exit;
            }
        }

        if (isset($this->routes[$routeMethod][$routingUri]) && !$this->routeYields((string) $routeMethod, $routingUri)) {
            Debug::checkpoint('router.route.exact_match', ['method' => $routeMethod, 'uri' => $routingUri]);
            $this->guardViewing($routingUri, $this->routes[$routeMethod][$routingUri], $routingUri);
            call_user_func($this->routes[$routeMethod][$routingUri]);
            return;
        }

        foreach ($this->routes[$routeMethod] ?? [] as $pattern => $callback) {
            // Ohne Platzhalter hätte die Route oben schon gepasst; eine, die eigenen Inhalten weicht, darf hier nicht zurückkommen.
            $params = isset($this->yielding[$routeMethod][$pattern]) ? false : $this->matchRoute($pattern, $routingUri);
            if ($params !== false) {
                Debug::checkpoint('router.route.pattern_match', ['method' => $routeMethod, 'pattern' => $pattern, 'uri' => $routingUri]);
                $this->guardViewing((string) $pattern, $callback, $routingUri);
                call_user_func_array($callback, $params);
                return;
            }
        }

        // Route existiert, aber nicht für diese Methode → 405 statt 404 (RFC 9110 inkl. Allow-Header).
        $allowedMethods = $this->findAllowedMethods($routingUri, $routeMethod);
        if ($allowedMethods !== []) {
            if (!headers_sent()) {
                header('Allow: ' . implode(', ', $allowedMethods));
            }
            $this->renderError(405);
            return;
        }

        $this->guardViewing(null, null, $routingUri);
        $landingAliasPath = $this->resolveLandingAliasPath();
        if ($landingAliasPath !== '' && $routingUri === $landingAliasPath) {
            Debug::checkpoint('router.route.landing_alias', ['uri' => $routingUri, 'alias' => $landingAliasPath]);
            ThemeManager::instance()->render('home');
            return;
        }

        if (!$this->shouldAttemptDynamicPageLookup($routingUri)) {
            Debug::checkpoint('router.route.404_direct', ['uri' => $routingUri]);
            $this->render404();
            return;
        }

        Debug::checkpoint('router.route.dynamic_lookup', ['uri' => $routingUri]);
        $this->dispatchDynamicPage($routingUri, $uri);
    }

    /** „Als Benutzer ansehen“ (4.5.4): Nur bekannte und von Plugins gemeldete Wege sind offen ({@see Services\ViewAs\ViewAsPolicy}). */
    private function guardViewing(?string $pattern, mixed $callback, string $routingUri): void
    {
        if (!Http\ReadOnlyMode::active()) {
            return;
        }
        if (!($pattern === null
            ? Services\ViewAs\ViewAsPolicy::allowsPage($this->requestMethod, $routingUri)
            : Services\ViewAs\ViewAsPolicy::allowsRoute($this->requestMethod, $pattern, $callback, $routingUri))) {
            Services\ViewAs\ViewAsService::block();
        }
    }

    /**
     * Wartungsmodus (Option `maintenance_mode`): Besucher erhalten 503, Admins sowie
     * Admin-, Login- und Auth-Routen bleiben erreichbar.
     */
    private function shouldServeMaintenancePage(string $routingUri): bool
    {
        if ($this->isAdminRequest($routingUri)) {
            return false;
        }

        $exempt = ['/login', '/logout', '/cms-login', '/cms-login/sso/entra/start', '/cms-login/sso/entra/callback', '/cms-password-forgot', '/forgot-password', '/cms-verify-email', '/cms-confirm-email-change', '/mfa-challenge', '/mfa-setup', '/mfa-disable', '/health'];
        // Zahlungs-Webhooks auch im Wartungsmodus annehmen (sonst gehen Zahlungseingänge verloren).
        if (in_array($routingUri, $exempt, true) || str_starts_with($routingUri, '/payments/webhook/')) {
            return false;
        }

        if (Services\OptionStore::getInstance()->get('maintenance_mode', '0') !== '1') {
            return false;
        }

        if (Auth::isAdmin()) {
            return false;
        }

        // Audit 4.2.0 (AP-17.6): Impressum, Datenschutzerklärung und Barrierefreiheitserklärung müssen auch während
        // der Wartung erreichbar sein (§ 5 DDG: „ständig verfügbar“). Vorher lieferten auch sie 503.
        if (array_key_exists(rtrim($routingUri, '/'), $this->maintenanceLegalPages())) {
            return false;
        }

        // Konfigurierte (ggf. umbenannte) Login-/Passwort-Pfade freihalten, damit Admins sich anmelden können.
        try {
            $authPages = Services\CmsAuthPageService::getInstance();
            foreach (['login', 'forgot-password'] as $authPage) {
                if (rtrim($authPages->getPublicPath($authPage, $this->getRequestLocale()), '/') === rtrim($routingUri, '/')) {
                    return false;
                }
            }
        } catch (\Throwable) {
        }

        return true;
    }

    /**
     * Audit 4.3.6 (RACE-01): Wartungsweiche für Einstiegsdateien, die der Webserver direkt ausliefert (z. B. `orders.php`)
     * und die deshalb nie durch dispatch() laufen. Gleiche Regel und Ausnahmen wie dispatch(): Ist der Wartungsmodus an
     * und der Pfad nicht ausgenommen, gibt es für Nicht-Admins die Wartungsseite (503, Retry-After, Cache-Control: no-store)
     * und true; der Aufrufer beendet dann den Request. `$path` ist der Routing-Pfad ohne Sprachpräfix (z. B. `/order`).
     */
    public static function maintenanceResponseFor(string $path): bool
    {
        $router = self::instance();
        $routingUri = '/' . trim($path, '/');
        if (!$router->shouldServeMaintenancePage($routingUri)) {
            return false;
        }

        // Wie Bootstrap::run() vor dispatch(): style-Attribute der Theme-Fehlerseite in nonce-geschützte Klassen (CSP).
        if (class_exists(Http\InlineStyleRewriter::class)) {
            Http\InlineStyleRewriter::startBuffer(Security::instance()->getNonce());
        }
        $router->renderMaintenancePage($routingUri);

        return true;
    }

    private function renderMaintenancePage(string $routingUri): void
    {
        $message = (string) Services\OptionStore::getInstance()->get('maintenance_message', '');
        if (trim($message) === '') {
            $message = 'Die Website wird gerade gewartet.';
        }

        if (!headers_sent()) {
            http_response_code(503);
            header('Retry-After: 3600');
            header('Cache-Control: no-store, private');
            header('Content-Type: ' . ($this->isApiRequest($routingUri) ? 'application/json' : 'text/html') . '; charset=utf-8');
        }

        if ($this->isApiRequest($routingUri)) {
            echo json_encode(['success' => false, 'error' => 'maintenance'], JSON_UNESCAPED_UNICODE);
            return;
        }

        // Theme-Fehlerseite im eigenständigen Modus (ohne Navigation – Links würden nur wieder hier landen).
        // Ausnahme sind die Pflichtseiten, die im Wartungsmodus erreichbar bleiben (AP-17.6): Sie werden verlinkt.
        $legalNav = $this->maintenanceLegalNav();
        $plainMessage = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($message), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $bufferLevel = ob_get_level();
        ob_start();
        $themed = $this->renderThemeErrorTemplate(503, 'Wartungsmodus', $plainMessage, ['error_standalone' => true, 'error_retry_after' => 3600]);
        $themedHtml = ob_get_level() > $bufferLevel ? (string) ob_get_clean() : '';
        if ($themed) {
            $at = strripos($themedHtml, '</body>');
            echo $at === false ? $themedHtml . $legalNav : substr($themedHtml, 0, $at) . $legalNav . substr($themedHtml, $at);
            return;
        }

        // Nachricht ist beim Speichern auf <p><strong><em><br> begrenzt (SettingsModule).
        $safeMessage = (string) preg_replace('/<(\/?)(p|strong|em|br)\b[^>]*>/i', '<$1$2>', strip_tags($message, '<p><strong><em><br>'));
        $siteName = defined('SITE_NAME') ? htmlspecialchars((string) SITE_NAME, ENT_QUOTES, 'UTF-8') : '365CMS';
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex"><title>Wartungsmodus – ' . $siteName . '</title>'
            . '<style ' . Security::instance()->nonceAttr() . '>body{font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0;background:#f8fafc;color:#0f172a}main{max-width:36rem;padding:2rem;text-align:center}</style></head>'
            . '<body><main><h1>' . $siteName . '</h1><div>' . $safeMessage . '</div>' . $legalNav . '</main></body></html>';
    }

    /** @var array<string, string>|null Pfad => Titel, je Request einmal ermittelt */
    private ?array $maintenanceLegalPagesCache = null;

    /**
     * Zugeordnete und veröffentlichte Pflichtseiten (Impressum, Datenschutz, Barrierefreiheit), die im Wartungsmodus
     * erreichbar bleiben. Nur Seiten aus den Zuordnungen der Rechtstexte, keine frei wählbaren Pfade.
     *
     * @return array<string, string> Pfad (`/slug`) => Titel
     */
    private function maintenanceLegalPages(): array
    {
        if ($this->maintenanceLegalPagesCache === null) {
            $this->maintenanceLegalPagesCache = [];
            foreach (Services\Legal\LegalPageLinks::published() as $link) {
                $this->maintenanceLegalPagesCache[$link['path']] = $link['title'];
            }
        }

        return $this->maintenanceLegalPagesCache;
    }

    private function maintenanceLegalNav(): string
    {
        $nav = Services\Legal\LegalPageLinks::navHtml('maintenance-legal');

        return $nav === '' ? '' : '<p>' . $nav . '</p>';
    }

    private function shouldAttemptDynamicPageLookup(string $routingUri): bool
    {
        foreach (['/api', '/admin', '/member'] as $prefix) {
            if ($routingUri === $prefix || str_starts_with($routingUri, $prefix . '/')) {
                return false;
            }
        }

        return true;
    }

    private function dispatchDynamicPage(string $routingUri, string $uri): void
    {
        try {
            $slug = trim($routingUri, '/');
            if ($slug === '') {
                $slug = 'home';
            }

            $hubPage = Services\SiteTableService::getInstance()->getHubPageBySlug($slug, $this->getRequestLocale());
            if ($hubPage !== null) {
                if (!$this->sendConditionalPublicPageHeaders('hub', $hubPage, $this->getRequestLocale())) {
                    return;
                }

                ThemeManager::instance()->render('page', ['page' => $hubPage, 'contentLocale' => $this->getRequestLocale()]);
                return;
            }

            $pageManager = PageManager::instance();

            $page = $pageManager->storedPageBySlug($slug, $this->getRequestLocale());
            $locale = $this->getRequestLocale();
            // Audit 4.3.6 (CORE-02): Private Seiten und die Entwurfsvorschau unabhängig von der Permalinkstruktur, mit
            // derselben Prüfung wie der Seiten-Rückfall in ThemeRouter (vorher hier nur `published`, sonst 404).
            $visibility = $page !== null && $pageManager->pageMatchesLocaleAvailability($page, $locale)
                ? Routing\ContentGate::decide($page, 'manage_pages', 'page')
                : Routing\ContentVisibility::DENY;
            if ($visibility === Routing\ContentVisibility::LOGIN) {
                $this->redirect(Routing\ContentVisibility::loginRedirectPath($locale), 302);
                return;
            }
            if ($visibility === Routing\ContentGate::FORBIDDEN) {
                $this->renderAccessDenied();
                return;
            }
            if ($page && $visibility !== Routing\ContentVisibility::DENY) {
                $requestBaseUri = (string)($this->requestContext['base_uri'] ?? $routingUri);
                $canonicalPath = $this->buildLocalizedPagePath($page, $locale);
                $localizedCanonicalContext = Services\ContentLocalizationService::getInstance()->resolveRequestContext($canonicalPath);
                $expectedRequestBasePath = $locale === 'de'
                    ? $canonicalPath
                    : (string) ($localizedCanonicalContext['base_uri'] ?? $canonicalPath);

                if ($requestBaseUri !== '' && $requestBaseUri !== $expectedRequestBasePath) {
                    $query = trim((string) ($_SERVER['QUERY_STRING'] ?? ''));
                    $target = $canonicalPath . ($query !== '' ? '?' . $query : '');
                    $this->redirect($target, 301);
                    return;
                }

                if (!empty($page['content'])) {
                    $page['updated_at'] = Services\SiteTableService::getInstance()->resolveContentLastModified(
                        (string) $page['content'],
                        (string) ($page['updated_at'] ?? $page['created_at'] ?? '')
                    );
                }

                if ($visibility === Routing\ContentVisibility::PREVIEW) {
                    Routing\ContentVisibility::sendPreviewHeaders();
                } elseif (!$this->sendConditionalPublicPageHeaders('page', $page, $locale)) {
                    return;
                }

                // 4.6.1: Ohne Leserecht steht der Hinweis an der Stelle des Textes; Verzeichnis, Ausgabe und PDF entfallen.
                $page = Services\Access\ContentAccess::redact(Services\ContentLocalizationService::getInstance()->localizePage($page, $locale), 'page');
                $notice = Services\Access\AccessNotice::html($page, $locale);
                if ($notice !== '') {
                    $page['content'] = $notice;
                } elseif (!empty($page['content'])) {
                    $showTitleToc = !empty($page['show_title_toc']);
                    $page['content'] = $this->prepareRenderableContent((string)$page['content'], 'page', (int)($page['id'] ?? 0), [
                        'skip_toc' => $showTitleToc,
                        'access' => 'checked',
                        'access_row' => $page,
                    ]);

                    if ($showTitleToc) {
                        $titleTocResult = TableOfContents::instance()->buildPageTitleToc((string)$page['content']);
                        $page['content'] = (string)($titleTocResult['toc'] ?? '') . (string)($titleTocResult['content'] ?? $page['content']);
                    }
                }
                if (isset($_GET['pdf']) && $_GET['pdf'] === '1' && $notice === '') {
                    $this->streamContentAsPdf(
                        htmlspecialchars((string)($page['title'] ?? 'Seite'), ENT_QUOTES, 'UTF-8'),
                        (string)$page['content'],
                        null
                    );
                    return;
                }

                ThemeManager::instance()->render('page', ['page' => $page, 'contentLocale' => $locale]);
                return;
            }

            if (CMS_DEBUG) {
                if ($page === null) {
                    Logger::instance()->withChannel('router')->debug('Dynamic page lookup returned no page.', [
                        'slug' => $slug,
                    ]);
                } else {
                    Logger::instance()->withChannel('router')->debug('Dynamic page lookup returned a non-published page.', [
                        'slug' => $slug,
                        'page_id' => (int) ($page['id'] ?? 0),
                        'status' => (string) ($page['status'] ?? 'unbekannt'),
                    ]);
                }
            }

            if ($this->redirectLegacyEnglishPostSlug($routingUri)) {
                return;
            }

            // 4.4.0 (V44-02): fehlende Sprachfassung einer Seite, nur mit der Einstellung „Zur deutschen Fassung“.
            if ($locale !== 'de' && Services\Content\Translation\LocaleRegistry::fallbackFor('page') === 'redirect') {
                $sourcePage = $pageManager->storedPageBySlug($slug, 'de');
                if ($sourcePage !== null && $pageManager->pageMatchesLocaleAvailability($sourcePage, 'de')
                    && Routing\ContentGate::decide($sourcePage, 'manage_pages', 'page') === Routing\ContentVisibility::PUBLIC) {
                    $this->redirect($this->buildLocalizedPagePath($sourcePage, 'de'), 302);
                    return;
                }
            }

            // Abgelaufen und zurückgestuft (4.1.0, 3c): auf Wunsch 410 Gone statt 404.
            if ($page !== null && Services\Content\ContentExpiryService::instance()->frontendStatusFor($page) === 410) {
                $this->renderError(410);
                return;
            }
        } catch (\Throwable $e) {
            // Audit 4.3.6 (CORE-10): Ein Datenbankfehler ist kein „nicht gefunden“. 503 mit Retry-After hält Crawler davon
            // ab, die Seite aus dem Index zu nehmen, und das Monitoring sieht den Serverfehler.
            if (self::isDatabaseFailure($e)) {
                Logger::instance()->withChannel('router')->error('Dynamic page lookup failed (database).', [
                    'slug' => $slug ?? $uri,
                    'request_uri' => $uri,
                    'exception' => $e,
                ]);
                $this->renderError(503, 'Vorübergehend nicht verfügbar', 'Die Seite kann gerade nicht geladen werden. Bitte versuche es in einigen Minuten erneut.');
                return;
            }

            Logger::instance()->withChannel('router')->warning('Dynamic page lookup failed.', [
                'slug' => $slug ?? $uri,
                'request_uri' => $uri,
                'exception' => $e,
            ]);
        }

        $this->render404();
    }

    /**
     * Audit 4.3.6 (CORE-10): Stammt die Ausnahme aus der Datenbankschicht (PDO oder die Laufzeitfehler von `Database`)?
     */
    public static function isDatabaseFailure(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \PDOException) {
                return true;
            }

            if ($current instanceof \RuntimeException
                && preg_match('/^(Database (connection|prepare error|query error)|PDO prepare failed)/', $current->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    private function redirectLegacyEnglishPostSlug(string $routingUri): bool
    {
        if ($this->getRequestLocale() !== 'en' || !in_array($this->requestMethod, ['GET', 'HEAD'], true)) {
            return false;
        }

        $slug = trim($routingUri, '/');
        if ($slug === '' || str_contains($slug, '/')) {
            return false;
        }

        $slug = rawurldecode($slug);
        $db = Database::instance();
        $post = $db->get_row(
            "SELECT p.slug, p.slug_en, p.published_at, p.created_at
             FROM {$db->getPrefix()}posts p
             WHERE p.slug = ?
               AND p.slug_en IS NOT NULL
               AND TRIM(p.slug_en) <> ''
               AND p.slug_en <> p.slug
               AND " . \cms_post_publication_where('p') . "
             LIMIT 1",
            [$slug]
        );

        if (!$post) {
            return false;
        }

        $target = Services\PermalinkService::getInstance()->buildPostPath($post, 'en');
        $query = trim((string) ($_SERVER['QUERY_STRING'] ?? ''));
        if ($query !== '') {
            $target .= '?' . $query;
        }

        $this->redirect($target, 301);
        return true;
    }

    /**
     * Leitet den reinen www-Alias (bzw. die Variante ohne www) per 301 auf den Host aus SITE_URL um.
     * Sonst lädt die Seite auf dem Alias-Host, während Medien-URLs auf SITE_URL zeigen (CSP/Cookies/Duplicate Content).
     */
    private function maybeRedirectWwwAliasHost(): bool
    {
        if (!in_array($this->requestMethod, ['GET', 'HEAD'], true) || PHP_SAPI === 'cli') {
            return false;
        }

        $siteUrl = rtrim((string) SITE_URL, '/');
        $requestHost = $this->normalizeHost((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $mainHost = $this->normalizeHost((string) (parse_url($siteUrl, PHP_URL_HOST) ?? ''));
        if ($requestHost === '' || $mainHost === '' || $requestHost === $mainHost) {
            return false;
        }

        if ($requestHost !== 'www.' . $mainHost && 'www.' . $requestHost !== $mainHost) {
            return false;
        }

        // Explizit als Hub-Domain konfigurierte www-Hosts nicht umleiten.
        try {
            if (Services\SiteTableService::getInstance()->getHubPageByDomain($requestHost, $this->getRequestLocale()) !== null) {
                return false;
            }
        } catch (\Throwable) {
        }

        if (headers_sent()) {
            return false;
        }

        http_response_code(301);
        header('Location: ' . $siteUrl . self::requestTargetRelativeToSite((string) ($_SERVER['REQUEST_URI'] ?? '/'), $siteUrl, (string) SITE_URL_PATH), true, 301);
        exit;
    }

    /**
     * Pfad und Abfrage der Anfrage für eine Weiterleitung auf `SITE_URL . <Ergebnis>` (www-Alias, Hub-Domain).
     *
     * Audit 4.3.6 (AIHUB-12): Liegt die Installation in einem Unterordner, enthalten REQUEST_URI und SITE_URL denselben
     * Basispfad; angehängt ergab das `https://haupt/cms/cms/admin`. Entfernt wird wie in resolveRequestUri() nur das Präfix
     * (SITE_URL_PATH bzw. der Pfad aus SITE_URL), die Abfrage bleibt. Ungültige Angaben (kein führender Schrägstrich,
     * `//host`, Zeilenumbrüche) ergeben `/`.
     *
     * @internal öffentlich nur für Tests
     */
    public static function requestTargetRelativeToSite(string $requestUri, string $siteUrl, string $siteUrlPath): string
    {
        if ($requestUri === '' || $requestUri[0] !== '/' || str_starts_with($requestUri, '//') || preg_match('/[\r\n]/', $requestUri) === 1) {
            return '/';
        }

        $queryPos = strpos($requestUri, '?');
        $path = $queryPos === false ? $requestUri : substr($requestUri, 0, $queryPos);
        $query = $queryPos === false ? '' : substr($requestUri, $queryPos);

        foreach ([rtrim($siteUrlPath, '/'), rtrim((string) (parse_url($siteUrl, PHP_URL_PATH) ?? ''), '/')] as $basePath) {
            if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
                $path = substr($path, strlen($basePath));
                break;
            }
        }

        return ($path === '' ? '/' : $path) . $query;
    }

    /**
     * Pfade der Anmeldung, des Adminbereichs und des Mitgliederbereichs (Audit 4.3.6, AIHUB-12): unter einer Hub-Domain
     * nicht ausliefern, sondern auf die Hauptdomain umleiten.
     */
    private const HUB_ACCOUNT_PATHS = ['/login', '/register', '/forgot-password', '/logout', '/cms-login', '/cms-register',
        '/cms-password-forgot', '/cms-verify-email', '/cms-confirm-email-change', '/mfa-challenge', '/mfa-setup', '/mfa-disable'];

    /** @var list<string> Präfixe wie HUB_ACCOUNT_PATHS (der Pfad selbst und alles darunter). */
    private const HUB_ACCOUNT_PREFIXES = ['/admin', '/member', '/dashboard', '/cms-login'];

    public static function isHubAccountPath(string $routingUri): bool
    {
        $path = '/' . trim($routingUri, '/');
        if (in_array($path, self::HUB_ACCOUNT_PATHS, true)) {
            return true;
        }

        foreach (self::HUB_ACCOUNT_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Audit 4.3.6 (AIHUB-12): Login, Admin und Mitgliederbereich gibt es nur unter der Hauptdomain (SITE_URL). Unter einer
     * Hub-Domain leitet der Router diese Pfade dauerhaft um (GET/HEAD 301, andere Methoden 308), damit Sitzungen, Cookies
     * und Formulare nicht je Domain entstehen. Übrige Pfade der Hub-Domain bleiben wie bisher.
     */
    private function maybeRedirectHubAccountPath(string $routingUri): bool
    {
        if (PHP_SAPI === 'cli' || !self::isHubAccountPath($routingUri)) {
            return false;
        }

        $siteUrl = rtrim((string) SITE_URL, '/');
        $requestHost = $this->normalizeHost((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $mainHost = $this->normalizeHost((string) (parse_url($siteUrl, PHP_URL_HOST) ?? ''));
        if ($requestHost === '' || $mainHost === '' || $requestHost === $mainHost) {
            return false;
        }

        try {
            if (!Services\SiteTableService::getInstance()->isHubDomain($requestHost)) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        if (headers_sent()) {
            return false;
        }

        $status = in_array($this->requestMethod, ['GET', 'HEAD'], true) ? 301 : 308;
        CacheManager::instance()->sendResponseHeaders('private');
        http_response_code($status);
        header('Location: ' . $siteUrl . self::requestTargetRelativeToSite((string) ($_SERVER['REQUEST_URI'] ?? '/'), $siteUrl, (string) SITE_URL_PATH), true, $status);
        exit;
    }

    private function maybeRedirectHubAliasDomain(string $routingUri): bool
    {
        if (!in_array($this->requestMethod, ['GET', 'HEAD'], true)) {
            return false;
        }

        if ($routingUri !== '/') {
            return false;
        }

        $requestHost = $this->normalizeHost((string)($_SERVER['HTTP_HOST'] ?? ''));
        $mainHost = $this->normalizeHost((string)(parse_url((string)SITE_URL, PHP_URL_HOST) ?? ''));
        if ($requestHost === '' || $mainHost === '' || $requestHost === $mainHost) {
            return false;
        }

        $locale = $this->getRequestLocale();
        $hubPage = Services\SiteTableService::getInstance()->getHubPageByDomain($requestHost, $locale);
        if ($hubPage === null) {
            return false;
        }

        $slug = trim((string)($hubPage['slug'] ?? ''), '/');
        if ($slug === '') {
            return false;
        }

        $targetPath = '/' . $slug;
        if ($locale !== '' && $locale !== 'de') {
            $targetPath = Services\ContentLocalizationService::getInstance()->buildLocalizedPath($targetPath, $locale);
        }

        $query = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_QUERY) ?? '');
        if ($query !== '') {
            $targetPath .= '?' . $query;
        }

        $this->redirect($targetPath, 302);
        return true;
    }

    private function matchRoute(string $pattern, string $uri): array|false
    {
        // Datums-Parameter der Permalink-Struktur nur für Ziffern, damit /:year/:slug keine Pfade wie /download/<slug> trifft.
        $pattern = preg_replace_callback('/:([a-zA-Z0-9_]+)/', static fn (array $m): string => match ($m[1]) {
            'year' => '(\d{4})',
            'month', 'day' => '(\d{1,2})',
            default => '([a-zA-Z0-9_-]+)',
        }, $pattern);
        $pattern = '#^' . $pattern . '$#';

        if (preg_match($pattern, $uri, $matches)) {
            array_shift($matches);
            return $matches;
        }

        return false;
    }

    private function isAjaxRequest(): bool
    {
        return !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    }

    /**
     * Audit 4.3.6 (REFS-24): Plugin-Route ohne CSRF-Token des Cores, siehe {@see self::CSRF_EXEMPT_ROUTES_FILTER}.
     * Nur mit Prüfung durch das Plugin; Fehler im Prüfer zählen als „nicht geprüft“.
     */
    private function isPluginVerifiedPublicRequest(string $routingUri, string $method): bool
    {
        if (Hooks::getCallbacks(self::CSRF_EXEMPT_ROUTES_FILTER) === []) {
            return false;
        }

        $routes = Hooks::applyFilters(self::CSRF_EXEMPT_ROUTES_FILTER, []);
        if (!is_array($routes)) {
            return false;
        }

        foreach ($routes as $route) {
            if (!is_array($route) || !is_string($route['path'] ?? null) || !is_callable($route['verify'] ?? null)) {
                continue;
            }

            $path = '/' . trim($route['path'], '/');
            if ($path === '/' || $path !== $routingUri) {
                continue;
            }

            try {
                return ($route['verify'])($routingUri, $method) === true;
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('router')->warning('Plugin verification of CSRF-exempt route failed.', [
                    'routing_uri' => $routingUri,
                    'exception' => $e,
                ]);

                return false;
            }
        }

        return false;
    }

    private function respondWithPublicPostNotFound(string $routingUri): never
    {
        // Öffentlicher POST ohne CSRF-Token: Existiert der Pfad für andere Methoden, ist es 405, sonst 404 –
        // jeweils als Fehlerseite des aktiven Themes.
        $allowedMethods = $this->findAllowedMethods($routingUri, 'POST');
        if ($allowedMethods !== []) {
            if (!headers_sent()) {
                header('Allow: ' . implode(', ', $allowedMethods));
            }
            $this->renderError(405);
            exit;
        }

        $this->render404();
        exit;
    }

    private function applyRequestCacheHeaders(string $routingUri, string $method): void
    {
        $cache = CacheManager::instance();

        if (!in_array($method, ['GET', 'HEAD'], true) || Http\ReadOnlyMode::active()) {
            $cache->sendResponseHeaders('private');
            return;
        }

        if ($this->requestHasPersonalizedAuthState()) {
            $cache->sendResponseHeaders('private');
            return;
        }

        foreach (['/admin', '/member', '/api'] as $prefix) {
            if ($routingUri === $prefix || str_starts_with($routingUri, $prefix . '/')) {
                $cache->sendResponseHeaders('private');
                return;
            }
        }

        if (in_array($routingUri, ['/login', '/register', '/forgot-password', '/cms-login', '/cms-login/sso/entra/start', '/cms-login/sso/entra/callback', '/cms-register', '/cms-password-forgot', '/cms-verify-email', '/cms-confirm-email-change', '/logout', '/mfa-challenge', '/mfa-setup', '/order'], true)) {
            $cache->sendResponseHeaders('private');
            return;
        }

        $publicHtmlTtl = $this->resolvePublicHtmlCacheTtl();
        // Audit 4.3.6 (CORE-05): Die öffentlichen Header stehen vor dem Routing fest. Endet die Antwort als Fehler (429 der
        // Suche, 403, 404, 5xx) oder als vorübergehende Weiterleitung, werden sie beim Senden auf „private, no-store“ gesetzt,
        // auch wenn ein Theme oder Plugin den Status selbst setzt.
        if (PHP_SAPI !== 'cli') {
            header_register_callback(static function (): void {
                self::downgradeCacheHeadersForStatus((int) http_response_code());
            });
        }

        if ($publicHtmlTtl <= 0) {
            $cache->sendResponseHeaders('public_no_cache', 0);
            return;
        }

        $cache->sendResponseHeaders('public', $publicHtmlTtl);
    }

    /**
     * Audit 4.3.6 (CORE-05): Status, deren Antwort nie öffentlich zwischengespeichert werden darf: alle Fehler (4xx, 5xx)
     * und vorübergehende Weiterleitungen. 301/308 und 304 bleiben öffentlich.
     */
    public static function statusRequiresPrivateCaching(int $status): bool
    {
        return $status >= 400 || in_array($status, [302, 303, 307], true);
    }

    /** Läuft beim Senden der Header (header_register_callback), siehe applyRequestCacheHeaders(). */
    private static function downgradeCacheHeadersForStatus(int $status): void
    {
        if (!self::statusRequiresPrivateCaching($status)) {
            return;
        }

        // Auch wenn Cache-Control schon „no-store“ trägt (renderError()): Expires und Surrogate-Control des öffentlichen
        // Profils stünden sonst weiter auf max-age.
        CacheManager::instance()->sendResponseHeaders('private');
        header_remove('ETag');
        header_remove('Last-Modified');
    }

    private function requestHasPersonalizedAuthState(): bool
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            if ((int)($_SESSION['user_id'] ?? 0) > 0) {
                return true;
            }

            if ((int)($_SESSION['mfa_pending_user_id'] ?? 0) > 0) {
                return true;
            }
        }

        try {
            if (Auth::instance()->isLoggedIn()) {
                return true;
            }
        } catch (\Throwable) {
        }

        return trim((string)($_COOKIE['cms_device'] ?? '')) !== '';
    }

    private function resolvePublicHtmlCacheTtl(): int
    {
        $ttl = 300;

        try {
            // Über den OptionStore: die Autoload-Optionen sind meist schon geladen (keine Extra-Abfrage).
            $options = Services\OptionStore::getInstance()->getMany(['perf_page_cache', 'perf_html_cache_ttl']);
            $pageCacheEnabled = (string) ($options['perf_page_cache'] ?? '1') !== '0';
            $configuredTtl = isset($options['perf_html_cache_ttl']) ? (int) $options['perf_html_cache_ttl'] : $ttl;

            if (!$pageCacheEnabled) {
                return 0;
            }

            if ($configuredTtl > 0) {
                $ttl = $configuredTtl;
            }
        } catch (\Throwable) {
            return $ttl;
        }

        return max(60, min(86400, $ttl));
    }

    /**
     * ETag und Last-Modified für eine öffentliche Seite, einen Beitrag (Audit 4.3.6, PERF-06) oder eine Hub-Site; beantwortet
     * passende bedingte Anfragen mit 304.
     *
     * @param array<string,mixed> $resource Zeile mit `id`, `updated_at` (oder `created_at`) und optional `content_updated_at`
     * @param int $rotateSeconds > 0: Validatoren wechseln spätestens nach so vielen Sekunden (Seiten mit zeitlich begrenzten
     *                           Formular-Token, z. B. das Kommentarformular der Beitragsseite)
     * @return bool false = 304 gesendet, nichts weiter ausgeben
     */
    public function sendConditionalPublicPageHeaders(string $type, array $resource, string $locale, int $rotateSeconds = 0): bool
    {
        if (!in_array($this->requestMethod, ['GET', 'HEAD'], true)) {
            return true;
        }

        if ($this->requestHasPersonalizedAuthState()) {
            return true;
        }

        $resourceId = (int)($resource['id'] ?? 0);
        if ($resourceId <= 0) {
            return true;
        }

        $lastModified = (string)($resource['updated_at'] ?? $resource['created_at'] ?? '');
        if ($lastModified === '') {
            return true;
        }

        // Release-Prüfung 4.1.0 (PERF, cache:1): Menüs, Theme, Einstellungen, Plugins und wiederverwendbare Blöcke
        // ändern den Seitenrahmen, ohne updated_at der Seite zu berühren. Die seitenweite Inhaltsversion und die
        // CMS-Version fließen deshalb in ETag und Last-Modified ein, sonst bekämen Browser und CDNs nach Ablauf von
        // max-age weiter 304 mit altem Rahmen.
        $lastModifiedTs = strtotime($lastModified);
        if ($lastModifiedTs === false || $lastModifiedTs <= 0) {
            return true;
        }
        $contentUpdatedTs = strtotime((string) ($resource['content_updated_at'] ?? ''));
        if ($contentUpdatedTs !== false && $contentUpdatedTs > $lastModifiedTs) {
            $lastModifiedTs = $contentUpdatedTs;
        }
        $siteVersion = CacheManager::siteContentVersion();
        $key = self::buildPublicPageValidatorKey($type, $resourceId, $locale, $siteVersion);
        if ($rotateSeconds > 0) {
            $periodStart = intdiv(time(), $rotateSeconds) * $rotateSeconds;
            $key .= '|r' . $periodStart;
            $lastModifiedTs = max($lastModifiedTs, $periodStart);
        }

        return CacheManager::instance()->sendConditionalHeaders($key, max($lastModifiedTs, $siteVersion));
    }

    /** Sekunden, nach denen die Validatoren der Listen spätestens wechseln. */
    private const LISTING_VALIDATOR_ROTATION = 43200;

    /**
     * Audit 4.3.6 (PERF-06): ETag und Last-Modified für Beitragslisten (Startseite, /blog, Archive). Der Inhalt einer Liste
     * ändert sich mit der seitenweiten Inhaltsversion (jedes Speichern von Beiträgen, Seiten, Menüs, Einstellungen) und mit
     * jedem geplanten Beitrag, der live geht. Letzteres liefert der jüngste erreichte Veröffentlichungszeitpunkt (eine
     * Abfrage über `idx_status_published`, 60 Sekunden zwischengespeichert, also im Rahmen des öffentlichen max-age).
     * Pfad und Abfrage (Seite, Filter, Suchbegriff; nach Namen sortiert) gehören zum Schlüssel. Aufrufer werten die bedingte
     * Anfrage erst aus, wenn feststeht, dass die Antwort 200 wäre (Archiv und Seite existieren, keine Weiterleitung).
     *
     * @return bool false = 304 gesendet, nichts weiter ausgeben
     */
    public function sendConditionalListingHeaders(string $type): bool
    {
        if (!in_array($this->requestMethod, ['GET', 'HEAD'], true) || $this->requestHasPersonalizedAuthState()) {
            return true;
        }

        $siteVersion = CacheManager::siteContentVersion();
        $lastModified = max($siteVersion, self::latestReachedPublication());

        // Wie bei Beiträgen: spätestens alle 12 Stunden neue Validatoren (signierte Formular-Token im Seitenrahmen).
        $periodStart = intdiv(time(), self::LISTING_VALIDATOR_ROTATION) * self::LISTING_VALIDATOR_ROTATION;
        $locale = $this->getRequestLocale();
        $query = $_GET;
        ksort($query);
        $key = 'list:' . $type . ':' . $this->requestUri . '?' . http_build_query($query) . ':' . $locale
            . '|' . (defined('CMS_VERSION') ? (string) CMS_VERSION : '')
            . '|' . $siteVersion . '|r' . $periodStart;

        return CacheManager::instance()->sendConditionalHeaders($key, max($lastModified, $periodStart));
    }

    /** Unix-Zeit des jüngsten Beitrags, der bereits öffentlich ist (geplante zählen ab ihrem Datum); 0 ohne Beiträge. */
    private static function latestReachedPublication(): int
    {
        $cache = CacheManager::instance();
        $cached = $cache->get('router_latest_publication');
        if (is_array($cached) && isset($cached['ts'])) {
            return (int) $cached['ts'];
        }

        try {
            $db = Database::instance();
            $value = $db->get_var(
                "SELECT MAX(published_at) FROM {$db->getPrefix()}posts WHERE status = 'published' AND published_at <= ?",
                [date('Y-m-d H:i:s')]
            );
            $timestamp = is_string($value) && $value !== '' ? (int) strtotime($value) : 0;
        } catch (\Throwable) {
            return 0;
        }

        $cache->set('router_latest_publication', ['ts' => max(0, $timestamp)], 60);

        return max(0, $timestamp);
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:1): Schlüssel für das ETag öffentlicher Seiten und Hub-Sites.
     */
    public static function buildPublicPageValidatorKey(string $type, int $resourceId, string $locale, int $siteVersion): string
    {
        return $type . ':' . $resourceId . ':' . $locale
            . '|' . (defined('CMS_VERSION') ? (string) CMS_VERSION : '')
            . '|' . $siteVersion;
    }

    private function buildLocalizedPagePath(array $page, string $locale): string
    {
        $localization = Services\ContentLocalizationService::getInstance();
        $resolvedSlug = $localization->resolveLocalizedSlug($page, $locale);
        $pagePath = '/' . ltrim($resolvedSlug !== '' ? $resolvedSlug : 'home', '/');

        return $localization->buildLocalizedPath($pagePath, $locale);
    }

    private function resolveLandingAliasPath(): string
    {
        if (!function_exists('get_option')) {
            return '';
        }

        $landingSlug = trim((string) get_option('landing_slug', ''));
        if ($landingSlug === '' || $landingSlug === '/') {
            return '';
        }

        return '/' . trim($landingSlug, '/');
    }

    public function render404(): void
    {
        Debug::checkpoint('router.render_404', ['uri' => $this->requestUri]);
        if (!$this->notFoundLogged && class_exists('\\CMS\\Services\\RedirectService')) {
            Services\RedirectService::getInstance()->logNotFound($this->requestUri, [
                'request_host' => (string)($_SERVER['HTTP_HOST'] ?? ''),
                'request_method' => $this->requestMethod,
                'referrer_url' => (string)($_SERVER['HTTP_REFERER'] ?? ''),
                'ip_address' => Security::getClientIp(),
                'user_agent' => (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
            ]);
            $this->notFoundLogged = true;
        }

        if ($this->isApiRequest($this->routingUri)) {
            $this->renderApiError(404, 'not_found');
            return;
        }

        // Audit 4.3.6 (CORE-05): Kein öffentliches max-age auf 404 (vorgeschaltete Caches lieferten eine eben veröffentlichte
        // Seite sonst noch Minuten als 404 aus).
        CacheManager::instance()->sendResponseHeaders('private');
        http_response_code(404);

        $rendered = '';

        try {
            ob_start();
            ThemeManager::instance()->render('404');
            $rendered = (string) ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            Logger::instance()->withChannel('router')->error('404 page rendering failed.', [
                'request_uri' => $this->requestUri,
                'exception' => $e,
            ]);
            $rendered = '';
        }

        if (trim($rendered) !== '') {
            echo $rendered;
            return;
        }

        echo $this->buildFallbackErrorPage(
            404,
            'Seite nicht gefunden',
            'Die angeforderte Seite konnte nicht gefunden werden.',
            $this->requestUri
        );
    }

    public function getRequestLocale(): string
    {
        return (string)($this->requestContext['locale'] ?? 'de');
    }

    public function getRequestContext(): array
    {
        return $this->requestContext;
    }

    /**
     * Etwas so ausgeben, als wäre `$path` aufgerufen worden (verwaltete API, 4.4.0): Sprache, Sprungmarken und Formularadressen im
     * Inhalt richten sich nach der Anfrage. Danach gilt wieder die eigentliche Anfrage.
     *
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    public function withRequestPath(string $path, \Closure $callback): mixed
    {
        [$context, $uri, $query] = [$this->requestContext, $_SERVER['REQUEST_URI'] ?? '/', $_GET];
        try {
            $basePath = rtrim((string) SITE_URL_PATH, '/');
            $relative = $basePath !== '' && str_starts_with($path, $basePath . '/') ? substr($path, strlen($basePath)) : $path;
            $this->requestContext = Services\ContentLocalizationService::getInstance()->resolveRequestContext($relative);
            $_SERVER['REQUEST_URI'] = $path;
            $_GET = [];

            return $callback();
        } finally {
            $this->requestContext = $context;
            $_SERVER['REQUEST_URI'] = $uri;
            $_GET = $query;
        }
    }

    /**
     * Gespeicherten Text für die Website aufbereiten.
     *
     * 4.6.1: Blöcke mit Zugriffsregel entfallen, wenn die Person sie nicht sehen darf. Dazu die zweite Sicherung: Ohne `access` prüft die
     * Methode bei `post`, `page` und eigenen Typen über `$id` das Leserecht und liefert sonst `''`.
     *
     * @param array<string, mixed> $options `skip_toc`; `link_context`; `access`: `checked` = der Aufrufer hat ContentAccess schon gefragt,
     *     `preview` = Vorschau, zeigt alles; `access_row`: Zeile des Inhalts, erspart das Nachlesen
     */
    public function prepareRenderableContent(string $content, string $type, int $id = 0, array $options = []): string
    {
        $content = $this->readableContent($content, $type, $id, $options);
        $content = Services\EditorService::getInstance()->renderContent($content);
        $content = Services\SiteTableService::getInstance()->replaceShortcodes($content);

        if (!empty($options['skip_toc'])) {
            $prepared = str_replace('[cms_toc]', '', $content);
        } else {
            $tocResult = TableOfContents::instance()->process($content, $type, $id);
            $prepared = (string)($tocResult['content'] ?? $content);
            $tocHtml = (string)($tocResult['toc'] ?? '');

            if ($tocHtml !== '') {
                $prepared = $this->injectTocIntoContent(
                    $prepared,
                    $tocHtml,
                    (string)TableOfContents::instance()->getSetting('position', 'before')
                );
            }
        }

        $prepared = (string) Hooks::applyFilters('content_render', $prepared, $type, $id);

        // Linkregel (4.3.5, S-06/D435-21) nach allen Plugin-Filtern: gekennzeichnete Inhalte („Anzeige“) bekommen an
        // externen Links `sponsored` (+ `nofollow`). Option `link_context`: LinkContext oder die bereits geladene Zeile;
        // ohne Option lädt der Dienst die Kennzeichnung per ID. Ohne Link im HTML entfällt jede Abfrage.
        // Sichtbarer Werbehinweis „(Werbung)“ hinter Werbelinks nicht gekennzeichneter Inhalte (S-10, D435-18), nur mit
        // Einstellung `seo_sponsored_link_marker`.
        if (stripos($prepared, '<a') !== false) {
            $linkContext = $this->resolveLinkContext($type, $id, $options);
            $prepared = Services\Content\SponsoredLinkPolicy::apply($prepared, $linkContext);
            $prepared = Services\Content\SponsoredLinkPolicy::markSponsoredLinks(
                $prepared,
                $linkContext,
                function_exists('cms_sponsored_request_locale') ? \cms_sponsored_request_locale() : 'de'
            );
        }

        return $prepared;
    }

    /** @param array<string, mixed> $options siehe prepareRenderableContent() */
    private function readableContent(string $content, string $type, int $id, array $options): string
    {
        $access = $options['access'] ?? '';
        if ($access === 'preview') {
            return $content;
        }
        $known = $id > 0 && ($type === 'post' || $type === 'page' || (str_contains($content, 'cmsAccess') || Services\Content\Access\RuleFlags::hasAccessRules())
            && Services\Content\Types\ContentTypeRepository::getInstance()->byKey($type) !== null);
        $row = is_array($options['access_row'] ?? null) || is_object($options['access_row'] ?? null) ? $options['access_row'] : ['id' => $id];
        if ($known) {
            Services\Access\ContentColumnWatch::handled([['id' => $id]], $type);
        }
        if ($access !== 'checked' && $known && !Services\Access\ContentAccess::decide($row, $type)->isFull()) {
            return '';
        }

        return Services\Access\ContentAccess::filterBlocks($content, $known ? $row : null, $known ? $type : '');
    }

    /**
     * Text für Vorschau-Link und Vorschau der Redaktion (4.6.1): ganz, auch mit Zugriffsregel, mit einem Hinweis darauf, oder wie ihn ein
     * Gast oder eine Person mit Zugang sieht. Das Recht an der Vorschau prüft der Aufrufer.
     *
     * @param array<string,mixed> $row gespeicherter Inhalt
     * @param array<string,mixed> $options wie bei prepareRenderableContent()
     */
    public function previewContent(string $content, string $type, array $row, string $locale, array $options = []): string
    {
        $id = (int) ($row['id'] ?? 0);

        return Services\Access\AccessPreview::render($content, $type, $row, $locale, fn (string $text): string => $this->prepareRenderableContent($text, $type, $id, ['access' => 'preview'] + $options));
    }

    /**
     * @param array<string,mixed> $options
     */
    private function resolveLinkContext(string $type, int $id, array $options): Services\Content\LinkContext
    {
        $given = $options['link_context'] ?? null;
        if ($given instanceof Services\Content\LinkContext) {
            return $given;
        }
        if (is_array($given) || is_object($given)) {
            return Services\Content\LinkContext::fromRow($type, $given);
        }

        return Services\Content\LinkContext::forContent($type, $id);
    }

    private function injectTocIntoContent(string $content, string $tocHtml, string $position): string
    {
        if ($tocHtml === '') {
            return $content;
        }

        return match ($position) {
            'top' => $tocHtml . $content,
            'bottom' => $content . $tocHtml,
            'after' => $this->insertAfterFirstHeading($content, $tocHtml),
            default => $this->insertBeforeFirstHeading($content, $tocHtml),
        };
    }

    private function insertBeforeFirstHeading(string $content, string $html): string
    {
        if (preg_match('/<h[1-6]\b[^>]*>/i', $content, $match, PREG_OFFSET_CAPTURE)) {
            $position = (int)($match[0][1] ?? 0);
            return substr($content, 0, $position) . $html . substr($content, $position);
        }

        return $html . $content;
    }

    private function insertAfterFirstHeading(string $content, string $html): string
    {
        if (preg_match('/<h[1-6]\b[^>]*>.*?<\/h[1-6]>/is', $content, $match, PREG_OFFSET_CAPTURE)) {
            $fullMatch = (string)($match[0][0] ?? '');
            $position = (int)($match[0][1] ?? 0) + strlen($fullMatch);
            return substr($content, 0, $position) . $html . substr($content, $position);
        }

        return $html . $content;
    }

    public function redirect(string $url, int $status = 302): void
    {
        $status = $this->normalizeRedirectStatus($status);
        $targetPath = $this->resolveRedirectPath($url);
        $locationPath = $this->buildRedirectLocationPath($targetPath);

        if (!headers_sent()) {
            // Audit 4.3.6 (CORE-05): Vorübergehende Weiterleitungen (z. B. auf den Login bei privaten Inhalten) hängen vom
            // Zustand der Anfrage ab und dürfen nicht mit den vorab gesetzten öffentlichen Cache-Headern ausgehen.
            if (in_array($status, [302, 303, 307], true)) {
                CacheManager::instance()->sendResponseHeaders('private');
            }
            http_response_code($status);
            header('Location: ' . $locationPath, true, $status);
            exit;
        }

        http_response_code($status);
        echo $this->buildRedirectFallbackPage(SITE_URL . $locationPath, $status);
        exit;
    }

    /**
     * Weiterleitung aus der SEO-Verwaltung. Anders als redirect() darf das Ziel auch eine fremde http(s)-Adresse sein, weil es
     * ein Administrator eingetragen hat; Umlaute und Sonderzeichen in Pfaden werden kodiert. Ungültige Ziele werden übergangen,
     * statt wie früher alle Aufrufe auf die Startseite zu schicken.
     */
    private function redirectToRuleTarget(string $target, int $status): void
    {
        $target = trim($target);
        if ($target === '' || preg_match('/[\x00-\x1F\x7F]/', $target) === 1) {
            return;
        }

        if (preg_match('#^https?://#i', $target) !== 1) {
            $target = (string) preg_replace_callback(
                '#[^A-Za-z0-9\-._~%!$&()*+,;=:@/?\#]#',
                static fn (array $match): string => rawurlencode($match[0]),
                $target
            );
            if ($this->normalizeInternalRedirectPath($target) !== '') {
                $this->redirect($target, $status);
            }

            return;
        }

        $target = Http\Client::asciiUrl($target);
        if (filter_var($target, FILTER_VALIDATE_URL) === false) {
            return;
        }

        $status = $this->normalizeRedirectStatus($status);
        http_response_code($status);
        header('Location: ' . $target, true, $status);
        exit;
    }

    private function normalizeRedirectStatus(int $status): int
    {
        return in_array($status, [301, 302, 303, 307, 308], true) ? $status : 302;
    }

    private function buildRedirectLocationPath(string $targetPath): string
    {
        $targetPath = $this->normalizeInternalRedirectPath($targetPath);
        if ($targetPath === '') {
            $targetPath = '/';
        }

        return '/' . ltrim($targetPath, '/');
    }

    private function resolveRedirectPath(string $url): string
    {
        $normalizedPath = $this->normalizeInternalRedirectPath($url);
        if ($normalizedPath === '') {
            return '/';
        }

        return $normalizedPath;
    }

    private function normalizeInternalRedirectPath(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return '';
        }

        if (str_starts_with($url, '//')) {
            return '';
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
            return '';
        }

        if (!str_starts_with($url, '/')) {
            $url = '/' . ltrim($url, '/');
        }

        if (preg_match('#^/(?:[A-Za-z0-9\-._~%!$&()*+,;=:@/]*)?(?:\?[A-Za-z0-9\-._~%!$&()*+,;=:@/?]*)?(?:\#[A-Za-z0-9\-._~%!$&()*+,;=:@/?]*)?$#', $url) !== 1) {
            return '';
        }

        if (str_contains($url, '/../') || str_contains($url, '/./') || str_ends_with($url, '/..') || str_ends_with($url, '/.')) {
            return '';
        }

        return $url;
    }

    private function normalizeHost(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }

        if (str_contains($value, ':')) {
            $value = explode(':', $value, 2)[0];
        }

        return trim($value, '.');
    }

    private function buildRedirectFallbackPage(string $targetUrl, int $status): string
    {
        $safeUrl = htmlspecialchars($targetUrl, ENT_QUOTES, 'UTF-8');
        $safeStatus = max(300, min(399, $status));

        return '<!DOCTYPE html>'
            . '<html lang="de"><head><meta charset="utf-8">'
            . '<meta http-equiv="refresh" content="0;url=' . $safeUrl . '">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<title>Weiterleitung</title></head><body>'
            . '<h1>Weiterleitung</h1>'
            . '<p>Die Seite leitet weiter (' . $safeStatus . '). Falls nichts passiert, nutze bitte diesen Link:</p>'
            . '<p><a href="' . $safeUrl . '">' . $safeUrl . '</a></p>'
            . '</body></html>';
    }

    /**
     * Rendert eine HTTP-Fehlerseite (4xx/5xx) mit dem aktiven Theme.
     *
     * Reihenfolge: Theme-Template `<status>.php` (z. B. 403.php), sonst `error.php` mit `$error_code`;
     * 404 nutzt render404(). Ohne passendes Theme-Template greift die neutrale Fallback-Seite.
     */
    public function renderError(int $status, string $title = '', string $message = ''): void
    {
        $status = $status >= 400 && $status <= 599 ? $status : 500;

        if ($status === 404) {
            $this->render404();
            return;
        }

        if ($this->isApiRequest($this->routingUri)) {
            $this->renderApiError($status, $status === 405 ? 'method_not_allowed' : 'error_' . $status);
            return;
        }

        if (!headers_sent()) {
            http_response_code($status);
            header('Cache-Control: no-store, private');
            if (in_array($status, [429, 503], true)) {
                header('Retry-After: 120');
            }
        }

        if ($this->renderThemeErrorTemplate($status, $title, $message)) {
            return;
        }

        echo $this->buildFallbackErrorPage(
            $status,
            $title !== '' ? $title : 'Fehler ' . $status,
            $message !== '' ? $message : 'Die Anfrage konnte nicht verarbeitet werden.',
            $this->requestUri
        );
    }

    /**
     * 403 für einen verborgenen Inhalt ohne Leserecht (4.6.1, K461-29): nennt weder Titel noch Adresse, nie zwischengespeichert, nicht für
     * Suchmaschinen.
     */
    public function renderAccessDenied(): void
    {
        Routing\ContentVisibility::sendPreviewHeaders();
        $locale = $this->getRequestLocale();
        $this->renderError(403, Services\Access\AccessText::get('denied.title', locale: $locale), Services\Access\AccessText::get('denied.text', locale: $locale));
    }

    /** JSON-Fehlerantwort für /api (Format wie ApiRouter::jsonError() und Wartungsmodus); ein gesetzter Allow-Header bleibt erhalten. */
    private function renderApiError(int $status, string $error): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Cache-Control: no-store, private');
            header('Content-Type: application/json; charset=utf-8');
            if (in_array($status, [429, 503], true)) {
                header('Retry-After: 120');
            }
        }

        echo json_encode(['success' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Bettet ein Fehlerseiten-Fragment ohne eigenes `<html>` in ein minimales Dokument mit dem Theme-Stylesheet ein.
     * Auch vom globalen Fehlerhandler in index.php genutzt (dort ohne Datenbank).
     */
    public static function wrapStandaloneErrorDocument(string $fragment, string $title, string $locale, string $stylesheetUrl = ''): string
    {
        if (stripos($fragment, '<html') !== false) {
            return $fragment;
        }

        $stylesheet = $stylesheetUrl !== ''
            ? '<link rel="stylesheet" href="' . htmlspecialchars($stylesheetUrl, ENT_QUOTES, 'UTF-8') . '">'
            : '';

        return '<!DOCTYPE html><html lang="' . htmlspecialchars($locale, ENT_QUOTES, 'UTF-8') . '"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
            . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>' . $stylesheet
            . '</head><body class="error-standalone">' . $fragment . '</body></html>';
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function renderThemeErrorTemplate(int $status, string $title, string $message, array $extra = []): bool
    {
        try {
            $themeManager = ThemeManager::instance();
            $themePath = rtrim($themeManager->getThemePath(), '/\\') . DIRECTORY_SEPARATOR;
            $template = is_file($themePath . $status . '.php') ? (string) $status : (is_file($themePath . 'error.php') ? 'error' : '');
            if ($template === '') {
                return false;
            }

            $data = array_merge([
                'error_code' => $status,
                'error_title' => $title,
                'error_message' => $message,
            ], $extra);
            if ($title !== '') {
                // Seitentitel für Themes, die getHeader(['title' => …]) auswerten; sonst bestimmt das Theme ihn.
                $data['title'] = $status . ' – ' . $title;
            }

            ob_start();
            if (!empty($data['error_standalone'])) {
                (static function (string $__file, array $__data): void {
                    extract($__data, EXTR_SKIP);
                    include $__file;
                })($themePath . $template . '.php', $data);
            } else {
                $themeManager->render($template, $data);
            }
            $rendered = (string) ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            Logger::instance()->withChannel('router')->error('Error page rendering failed.', [
                'status' => $status,
                'request_uri' => $this->requestUri,
                'exception' => $e,
            ]);

            return false;
        }

        if (trim($rendered) === '') {
            return false;
        }

        // Eigenständige Fehlerseiten (z. B. Wartungsmodus) ohne Theme-Kopf: Fragment in ein minimales Dokument
        // mit dem Theme-Stylesheet einbetten, damit Besucher keine ungestaltete Seite sehen.
        if (!empty($data['error_standalone'])) {
            $rendered = self::wrapStandaloneErrorDocument(
                $rendered,
                $status . ($title !== '' ? ' – ' . $title : ''),
                $this->getRequestLocale(),
                is_file($themePath . 'style.css') ? rtrim($themeManager->getThemeUrl(), '/') . '/style.css' : ''
            );
        }

        echo $rendered;
        return true;
    }

    /**
     * Methoden, für die der Pfad registriert ist – leer, wenn er für keine andere Methode existiert.
     *
     * @return list<string>
     */
    private function findAllowedMethods(string $routingUri, string $currentMethod): array
    {
        $allowed = [];
        foreach ($this->routes as $routeMethod => $routes) {
            if ($routeMethod === $currentMethod) {
                continue;
            }

            $matches = isset($routes[$routingUri]) && !$this->routeYields((string) $routeMethod, $routingUri);
            if (!$matches) {
                foreach (array_keys($routes) as $pattern) {
                    if (!isset($this->yielding[$routeMethod][$pattern]) && $this->matchRoute((string) $pattern, $routingUri) !== false) {
                        $matches = true;
                        break;
                    }
                }
            }

            if ($matches) {
                $allowed[] = (string) $routeMethod;
                if ($routeMethod === 'GET') {
                    $allowed[] = 'HEAD';
                }
            }
        }

        return array_values(array_unique($allowed));
    }

    private function buildFallbackErrorPage(int $status, string $title, string $message, string $path = ''): string
    {
        $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $safePath = htmlspecialchars($path, ENT_QUOTES, 'UTF-8');
        $details = $safePath !== '' ? '<p><small>Angefragter Pfad: ' . $safePath . '</small></p>' : '';

        return '<!DOCTYPE html>'
            . '<html lang="de"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<title>' . (int) $status . ' – ' . $safeTitle . '</title>'
            . '<style ' . \CMS\Security::instance()->nonceAttr() . '>body{font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;margin:0;background:#f8fafc;color:#0f172a}main{max-width:720px;margin:8vh auto;padding:2rem}a{color:#2563eb}h1{margin-bottom:.75rem}p{line-height:1.6}</style>'
            . '</head><body><main>'
            . '<p>' . (int) $status . '</p>'
            . '<h1>' . $safeTitle . '</h1>'
            . '<p>' . $safeMessage . '</p>'
            . $details
            . '<p><a href="' . htmlspecialchars(SITE_URL . '/', ENT_QUOTES, 'UTF-8') . '">Zur Startseite</a></p>'
            . '</main></body></html>';
    }

    public function streamContentAsPdf(string $title, string $htmlContent, ?string $author): void
    {
        $pdf = Services\PdfService::getInstance();
        if (!$pdf->isAvailable()) {
            http_response_code(503);
            echo 'PDF-Generierung ist nicht verfügbar.';
            return;
        }

        // AP-12 TMP-AP12-14: Inhalt über MAX_PUBLIC_HTML_BYTES erzeugt kein PDF (Dompdf bräuchte zweistellige Sekunden und Hunderte
        // MB); fertige PDFs kommen aus cache/pdf, ohne Platz und ohne Dompdf, bis der Inhalt sich ändert oder CACHE_TTL abläuft.
        if (strlen($htmlContent) > Services\PdfService::MAX_PUBLIC_HTML_BYTES) {
            http_response_code(422);
            header('Cache-Control: no-store');
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Dieser Inhalt ist für die PDF-Ansicht zu lang. Bitte die Druckfunktion des Browsers verwenden.';
            return;
        }
        $safeFilename = preg_replace('/[^a-zA-Z0-9_\-]/', '_', mb_substr($title, 0, 80)) . '.pdf';
        $cacheKey = $pdf->publicCacheKey($title, $htmlContent);
        $cached = $pdf->cachedPublicPdf($cacheKey);
        if ($cached !== null) {
            $pdf->sendPdf($cached, $safeFilename);
            return;
        }

        // Audit 4.2.0 (AP-12.6): höchstens PdfService::RENDER_SLOTS Erzeugungen gleichzeitig; sonst 503 mit Retry-After statt
        // weiterer Dompdf-Läufe (je langer Beitrag rund 2 s und 120 MB), die Gäste beliebig parallel anstoßen konnten.
        $slot = $pdf->acquireRenderSlot();
        if ($slot === null) {
            http_response_code(503);
            header('Retry-After: 10');
            header('Cache-Control: no-store');
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Die PDF-Erzeugung ist gerade ausgelastet. Bitte in einigen Sekunden erneut versuchen.';
            return;
        }

        try {
            // Während des Wartens auf den Platz kann ein anderer Aufruf dasselbe PDF erzeugt haben.
            $binary = $pdf->cachedPublicPdf($cacheKey);
            if ($binary === null) {
                $binary = $pdf->generateFromHtml($pdf->wrapTemplate($title, $htmlContent));
                $pdf->storePublicPdf($cacheKey, $binary);
            }
            $pdf->sendPdf($binary, $safeFilename);
        } finally {
            $pdf->releaseRenderSlot($slot);
        }
    }
}
