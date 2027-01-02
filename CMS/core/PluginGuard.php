<?php
/**
 * Fehlerschutz für Plugins (4.4.3, V50-56).
 *
 * Ordnet Abstürze einem Plugin zu und pausiert es, bevor es die Website oder den Adminbereich sperrt. Ein pausiertes Plugin
 * bleibt eingeschaltet und behält seine Einstellungen, `PluginManager` lädt es aber nicht, bis es jemand fortsetzt oder eine
 * neue Fassung installiert ist.
 *
 * | Bereich | Wann | Folge |
 * |---|---|---|
 * | `load` | beim Einbinden der Plugin-Datei | das Plugin fehlt in dieser Anfrage und pausiert sofort; bei Speicher, Zeitlimit, Datenbankfehler oder `exit` erst nach {@see THRESHOLD} Abstürzen in Folge |
 * | `init` | nach dem Laden, vor dem Routing (jede Seite betroffen) | nach {@see THRESHOLD} Abstürzen in Folge |
 * | `admin` | Seitenaufruf eines angemeldeten Admins | nach {@see THRESHOLD} Abstürzen in Folge |
 * | `login`, `page` | Anmeldung und übrige Aufrufe | nur Vorfall; Besucher sollen kein Plugin abschalten können |
 *
 * „In Folge“ heißt: ohne gelungenen Aufruf desselben Bereichs dazwischen und innerhalb von {@see WINDOW} Sekunden.
 * Besucher sollen ein Plugin nicht mit einer präparierten Anfrage abschalten können. Ohne Admin-Anmeldung zählen in `load` und
 * `init` deshalb nur schlichte Seitenaufrufe ({@see isPlainView()}), und eine Folge muss mindestens {@see MIN_SPAN} Sekunden dauern.
 *
 * Der Stand liegt in `settings` (autoload), damit ein fehlerfreier Aufruf keine zusätzliche Abfrage kostet.
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

if (!defined('ABSPATH')) {
    exit;
}

final class PluginGuard
{
    public const OPTION_PAUSED = 'plugins_paused';
    public const OPTION_COUNTERS = 'plugin_guard_counters';
    public const OPTION_INCIDENTS = 'plugin_incidents';
    public const SETTINGS_GROUP = 'fault_protection';

    public const THRESHOLD = 3;
    public const WINDOW = 600;
    public const MIN_SPAN = 20;
    public const MAX_INCIDENTS = 20;

    public const SCOPE_LOAD = 'load';
    public const SCOPE_INIT = 'init';
    public const SCOPE_ADMIN = 'admin';
    public const SCOPE_LOGIN = 'login';
    public const SCOPE_PAGE = 'page';

    private const TYPE_EXIT = 'exit';
    private const FATAL_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /** Plugin, dessen Datei gerade eingebunden wird */
    private static ?string $loading = null;
    /** Der Kern hat alle Plugins geladen und startet das Routing. */
    private static bool $booted = false;
    private static bool $watching = false;
    /** @var array<string, mixed>|null Vorfall dieser Anfrage */
    private static ?array $fault = null;

    // ── Ablauf einer Anfrage ─────────────────────────────────────────────────

    /** Meldet den Abschluss-Handler an; er greift auch bei Fehlern, die sich nicht abfangen lassen. */
    public static function watch(): void
    {
        if (self::$watching) {
            return;
        }
        self::$watching = true;
        register_shutdown_function(static function (): void {
            try {
                self::finish();
            } catch (\Throwable $e) {
                error_log('PluginGuard: ' . $e::class);
            }
        });
    }

    public static function loading(string $slug): void
    {
        self::$loading = $slug;
    }

    public static function loaded(): void
    {
        self::$loading = null;
    }

    /** Alle Plugins sind geladen und ihre Start-Hooks durchgelaufen: Abstürze davor waren nicht dauerhaft. */
    public static function booted(): void
    {
        self::$booted = true;
        if (self::$fault !== null || Http\ReadOnlyMode::active()) {
            // Ein abgefangener Ladefehler dieser Anfrage bleibt gezählt; das Plugin fehlt hier nur.
            return;
        }
        self::clearCounters([self::SCOPE_LOAD, self::SCOPE_INIT]);
    }

    /**
     * Ausnahme, die niemand abgefangen hat (`index.php`) oder die beim Laden eines Plugins auftrat (`PluginManager`).
     *
     * @return array<string, mixed>|null Vorfall oder null, wenn kein Plugin beteiligt ist
     */
    public static function reportThrowable(\Throwable $e): ?array
    {
        // „Als Benutzer ansehen“ (4.5.4): Scheitert ein Plugin dort an der Schreibsperre, ist es nicht kaputt.
        if (Http\ReadOnlyMode::active()) {
            return null;
        }
        if (Database::isConnectionFailure($e)) {
            return null; // 4.4.6: Ausfall der Datenbank, kein defektes Plugin
        }
        $scope = self::scope();
        $slug = self::$loading ?? self::slugFromThrowable($e, $scope === self::SCOPE_INIT);
        if ($slug === null) {
            return null;
        }

        // Ein abgefangener Ladefehler sperrt nichts: Die Seite kommt ohne das Plugin. Sofort pausiert deshalb nur, was sicher am Code
        // liegt (Syntax) oder ein Admin auslöst; sonst könnte ein Besucher ein Plugin mit einer präparierten Anfrage abschalten.
        $transient = self::isDatabaseError($e) || ($scope === self::SCOPE_LOAD && !$e instanceof \ParseError && !self::isTrusted());

        return self::record($slug, $scope, $e::class, $e->getMessage(), $e->getFile(), $e->getLine(), $transient, $scope === self::SCOPE_LOAD && !$e instanceof \ParseError);
    }

    /**
     * Abbruch durch PHP selbst (`error_get_last()`): Übersetzungsfehler, Speicher- oder Zeitlimit.
     *
     * @param array{type: int, message: string, file: string, line: int}|null $error
     * @return array<string, mixed>|null
     */
    public static function reportFatal(?array $error): ?array
    {
        if (Http\ReadOnlyMode::active() || self::$fault !== null || $error === null || ($error['type'] & self::FATAL_TYPES) === 0) {
            return self::$fault;
        }
        self::makeRoom();
        $slug = self::$loading ?? self::slugFromPath($error['file']);
        if ($slug === null) {
            return null;
        }

        return self::record($slug, self::scope(), 'Fatal Error', $error['message'], $error['file'], $error['line'], self::isResourceLimit($error['message']));
    }

    /** Vorfall dieser Anfrage, falls schon gemeldet. */
    public static function currentFault(): ?array
    {
        return self::$fault;
    }

    private static function finish(): void
    {
        if (self::$fault !== null || Http\ReadOnlyMode::active()) {
            return;
        }
        $error = error_get_last();
        if ($error !== null && ($error['type'] & self::FATAL_TYPES) !== 0) {
            self::reportFatal($error);

            return;
        }
        if (self::$loading !== null) {
            // `exit` in der Plugin-Datei. Ein Plugin darf so eine eigene Anfrage beantworten; sperrt es aber jeden Seitenaufruf
            // im Adminbereich oder die Anmeldung, ist das ein Defekt. Eine Absage oder Weiterleitung an Besucher ist keiner: So
            // arbeiten Firewall- und Sperr-Plugins. Pausieren kann hier nur der Aufruf eines Admins.
            if (self::isPageView() && in_array(self::area(), [self::SCOPE_ADMIN, self::SCOPE_LOGIN], true) && (self::isTrusted() || self::answeredNormally())) {
                self::record(self::$loading, self::SCOPE_LOAD, self::TYPE_EXIT, 'Das Plugin beendet die Anfrage beim Laden.', '', 0, true);
            }

            return;
        }
        if (self::$booted && self::area() === self::SCOPE_ADMIN && self::isPageView() && self::counters(self::SCOPE_ADMIN) !== []
            && http_response_code() === 200 && self::viewerIsAdmin()) {
            self::clearCounters([self::SCOPE_ADMIN]);
        }
    }

    // ── Entscheidung ─────────────────────────────────────────────────────────

    /**
     * Soll das Plugin pausieren? `$count` zählt die Abstürze in Folge einschließlich des aktuellen, `$span` ihre Dauer in
     * Sekunden. `$trusted`: Anfrage eines angemeldeten Admins oder der Konsole.
     */
    public static function shouldPause(string $scope, bool $transient, int $count, bool $trusted, int $span): bool
    {
        $repeated = $count >= self::THRESHOLD && ($trusted || $span >= self::MIN_SPAN);

        return match ($scope) {
            self::SCOPE_LOAD => $count > 0 && (!$transient || $repeated),
            self::SCOPE_INIT => $repeated,
            self::SCOPE_ADMIN => $trusted && $repeated,
            default => false,
        };
    }

    /**
     * Nächster Zählerstand: außerhalb des Zeitfensters beginnt die Folge neu.
     *
     * @param array{n?: int, first?: int}|null $previous
     * @return array{n: int, first: int}
     */
    public static function nextCount(?array $previous, int $now): array
    {
        $first = (int) ($previous['first'] ?? 0);
        if ($previous === null || $first <= 0 || $first > $now || $now - $first > self::WINDOW) {
            return ['n' => 1, 'first' => $now];
        }

        return ['n' => (int) ($previous['n'] ?? 0) + 1, 'first' => $first];
    }

    /** Plugin, zu dem eine Datei gehört, sonst null. */
    public static function slugFromPath(string $file): ?string
    {
        return defined('PLUGIN_PATH') ? (self::locate($file, (string) PLUGIN_PATH)['slug'] ?? null) : null;
    }

    /**
     * Plugin oder Theme, zu dem eine Datei gehört, sonst null (4.5.0). `file` ist der Pfad innerhalb seines Ordners.
     *
     * @return array{type: 'plugin'|'theme', slug: string, file: string}|null
     */
    public static function ownerFromPath(string $file): ?array
    {
        foreach (['plugin' => 'PLUGIN_PATH', 'theme' => 'THEME_PATH'] as $type => $constant) {
            $found = defined($constant) ? self::locate($file, (string) constant($constant)) : null;
            if ($found !== null) {
                return ['type' => $type] + $found;
            }
        }

        return null;
    }

    /** @return array{slug: string, file: string}|null */
    private static function locate(string $file, string $path): ?array
    {
        if ($file === '') {
            return null;
        }
        $file = str_replace('\\', '/', $file);
        foreach (array_unique([$path, (string) realpath($path)]) as $root) {
            $root = rtrim(str_replace('\\', '/', $root), '/');
            if ($root !== '' && str_starts_with($file, $root . '/')) {
                [$folder, $rest] = array_pad(explode('/', substr($file, strlen($root) + 1), 2), 2, '');
                $slug = strtolower($folder);

                return preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug) === 1 ? ['slug' => $slug, 'file' => $rest] : null;
            }
        }

        return null;
    }

    /**
     * Verantwortliches Plugin einer Ausnahme: Datei der Ausnahme oder einer ihrer Ursachen. Entstand sie im Kern, zählt die
     * innerste Plugin-Datei im Aufrufweg nur bei Programmierfehlern (`\Error`) oder mit `$anyFrame`; ein Netz- oder
     * Datenbankausfall während einer Plugin-Abfrage ist kein defektes Plugin.
     */
    public static function slugFromThrowable(\Throwable $e, bool $anyFrame = false): ?string
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $slug = self::slugFromPath($current->getFile());
            if ($slug !== null) {
                return $slug;
            }
        }
        if (!$anyFrame && !$e instanceof \Error) {
            return null;
        }
        foreach ($e->getTrace() as $frame) {
            $slug = self::slugFromPath((string) ($frame['file'] ?? ''));
            if ($slug !== null) {
                return $slug;
            }
        }

        return null;
    }

    private static function isDatabaseError(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \PDOException) {
                return true;
            }
        }

        return false;
    }

    private static function isResourceLimit(string $message): bool
    {
        return str_starts_with($message, 'Allowed memory size') || str_starts_with($message, 'Out of memory') || str_starts_with($message, 'Maximum execution time');
    }

    private static function scope(): string
    {
        if (self::$loading !== null) {
            return self::SCOPE_LOAD;
        }

        return self::$booted ? self::area() : self::SCOPE_INIT;
    }

    /** Bereich der Adresse ohne Installationsverzeichnis und Sprachkürzel. */
    private static function area(): string
    {
        if (PHP_SAPI === 'cli') {
            return self::SCOPE_PAGE;
        }
        $path = self::requestPath();

        return match (true) {
            $path === '/admin' || str_starts_with($path, '/admin/') => self::SCOPE_ADMIN,
            in_array($path, ['/cms-login', '/login', '/mfa-challenge'], true) => self::SCOPE_LOGIN,
            default => self::SCOPE_PAGE,
        };
    }

    public static function requestPath(): string
    {
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $base = defined('SITE_URL_PATH') ? rtrim((string) SITE_URL_PATH, '/') : '';
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        $path = '/' . trim($path, '/');

        return preg_replace('#^/[a-z]{2}(?:-[a-z]{2})?(?=/)#i', '', $path) ?? $path;
    }

    /** Seitenaufruf im Browser; Abrufe von Skripten zählen nicht, weil sie sonst einen Seitenfehler verdecken oder auslösen. */
    private static function isPageView(): bool
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'GET'
            && str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')
            && strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== 'xmlhttprequest';
    }

    /**
     * Aufruf, dessen Absturz nicht am Inhalt der Anfrage liegt: Startseite, Anmeldung oder Adminbereich, `GET` ohne Parameter.
     */
    private static function isPlainView(): bool
    {
        return self::isPageView()
            && (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_QUERY) ?? '') === ''
            && in_array(self::requestPath(), ['/', '/admin', '/cms-login', '/login'], true);
    }

    /** Angemeldeter Admin? Nur für Zähler und Fehlerseite, nie als Zugriffsprüfung. */
    public static function viewerIsAdmin(): bool
    {
        try {
            return class_exists(Auth::class, false) && Auth::instance()->isAdmin();
        } catch (\Throwable) {
            return false;
        }
    }

    private static function isTrusted(): bool
    {
        return PHP_SAPI === 'cli' || self::viewerIsAdmin();
    }

    private static function answeredNormally(): bool
    {
        return (int) http_response_code() < 300 && preg_grep('/^(?:location|refresh):/i', headers_list()) === [];
    }

    /** Hat die installierte Fassung zuletzt beim Laden versagt? Dann ist auch ihr Aufräumcode nicht ausführbar. */
    public static function failsToLoad(string $slug): bool
    {
        $version = self::installedVersion($slug);

        return isset(self::paused()[$slug])
            || array_any(self::incidents($slug), static fn (array $incident): bool => ($incident['scope'] ?? '') === self::SCOPE_LOAD && ($incident['version'] ?? '') === $version);
    }

    // ── Vorfall und Pause ────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private static function record(string $slug, string $scope, string $type, string $message, string $file, int $line, bool $transient, bool $caught = false): array
    {
        $fault = [
            'slug' => $slug,
            'scope' => $scope,
            'type' => mb_substr($type, 0, 120),
            'message' => self::cleanMessage($message),
            'file' => self::relativePath($file),
            'line' => $line,
            'time' => time(),
            'version' => self::installedVersion($slug),
            'paused' => false,
        ];
        self::$fault = $fault;

        try {
            // Ein Absturz mitten in einer Transaktion nähme die folgenden Einträge sonst mit zurück.
            $pdo = Database::instance()->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (\Throwable) {
        }

        $trusted = self::isTrusted();
        $counts = match ($scope) {
            // Abgefangen und ohne Admin: nur Aufrufe ohne Cookies, damit auch sie den Absturz nicht auslösen können.
            self::SCOPE_LOAD => $trusted || (self::isPlainView() && (!$caught || $_COOKIE === [])),
            self::SCOPE_INIT => $trusted || self::isPlainView(),
            self::SCOPE_ADMIN => $trusted && self::isPageView(),
            default => false,
        };
        $counter = $counts ? self::count($scope, $slug) : ['n' => 0, 'first' => $fault['time']];
        // Beim Laden schützt die Pause immer: Ein Plugin, das nicht lädt, würde sonst jede Seite sperren.
        $pause = $counts && self::shouldPause($scope, $transient, $counter['n'], $trusted, max(0, $fault['time'] - $counter['first'])) && ($scope === self::SCOPE_LOAD || self::autoPause());
        if ($pause && $type === self::TYPE_EXIT && !$trusted) {
            $locksLogin = true;
        } elseif ($pause) {
            $fault['paused'] = self::pause($slug, $fault);
        }
        self::storeIncident($fault);
        self::$fault = $fault;

        Logger::instance()->withChannel('plugins')->critical(
            $fault['paused'] ? 'Plugin crashed and was paused.' : 'Plugin crashed.',
            ['plugin' => $slug, 'scope' => $scope, 'error' => $fault['message'], 'file' => $file, 'line' => $line, 'exception' => $type]
        );
        self::notifyLater($fault, $locksLogin ?? false);

        return $fault;
    }

    /**
     * Pausiert ein Plugin; der Eintrag nennt Grund und Fassung.
     *
     * @param array<string, mixed> $fault
     */
    public static function pause(string $slug, array $fault = []): bool
    {
        $paused = self::paused();
        $paused[$slug] = [
            'since' => time(),
            'scope' => (string) ($fault['scope'] ?? 'manual'),
            'type' => (string) ($fault['type'] ?? ''),
            'message' => (string) ($fault['message'] ?? ''),
            'file' => (string) ($fault['file'] ?? ''),
            'line' => (int) ($fault['line'] ?? 0),
            'version' => (string) ($fault['version'] ?? self::installedVersion($slug)),
        ];
        if (!self::write(self::OPTION_PAUSED, $paused)) {
            return false;
        }
        self::forgetCounters($slug);
        self::forgetSitemaps();
        self::audit('plugin.paused', sprintf('Plugin „%s“ pausiert.', $slug), $slug, $paused[$slug]['scope'] === 'manual' ? 'warning' : 'critical', [
            'scope' => $paused[$slug]['scope'],
            'type' => $paused[$slug]['type'],
        ]);

        return true;
    }

    /** Hebt die Pause auf; false, wenn das Plugin nicht pausiert war. */
    public static function resume(string $slug, string $reason = 'manual'): bool
    {
        $paused = self::paused();
        if (!isset($paused[$slug])) {
            return false;
        }
        unset($paused[$slug]);
        self::write(self::OPTION_PAUSED, $paused);
        self::forgetCounters($slug);
        self::forgetSitemaps();
        self::audit('plugin.resumed', sprintf('Pause des Plugins „%s“ aufgehoben.', $slug), $slug, 'info', ['reason' => $reason]);
        try {
            $alerts = Services\Alerts\AlertService::instance();
            if ($alerts->available()) {
                $alerts->resolve('plugin.paused:' . $slug, 'Die Pause des Plugins ist aufgehoben.');
            }
        } catch (\Throwable) {
        }

        return true;
    }

    /**
     * Gespeicherte Sitemaps verwerfen (4.4.6): Sie nennen sonst weiter Seiten, die ohne das Plugin 404 liefern. Läuft auch nach
     * einem Absturz am Ende der Anfrage und darf dort nichts auslösen.
     */
    public static function forgetSitemaps(): void
    {
        try {
            Services\SEOService::getInstance()->invalidateSavedSitemaps();
        } catch (\Throwable) {
        }
    }

    /** @return array<string, array<string, mixed>> pausierte Plugins mit Grund */
    public static function paused(): array
    {
        $paused = [];
        foreach (self::read(self::OPTION_PAUSED) as $slug => $entry) {
            if (is_string($slug) && is_array($entry)) {
                $paused[$slug] = $entry;
            }
        }

        return $paused;
    }

    /** @return list<array<string, mixed>> jüngster zuerst */
    public static function incidents(?string $slug = null): array
    {
        $incidents = array_values(array_filter(self::read(self::OPTION_INCIDENTS), 'is_array'));

        return $slug === null ? $incidents : array_values(array_filter($incidents, static fn (array $row): bool => ($row['slug'] ?? '') === $slug));
    }

    public static function autoPause(): bool
    {
        try {
            return Services\SettingsService::getInstance()->getBool(self::SETTINGS_GROUP, 'auto_pause', true);
        } catch (\Throwable) {
            return true;
        }
    }

    /** @return array{n: int, first: int} */
    private static function count(string $scope, string $slug): array
    {
        $counters = self::read(self::OPTION_COUNTERS);
        $key = $scope . ':' . $slug;
        $counters[$key] = self::nextCount(is_array($counters[$key] ?? null) ? $counters[$key] : null, time());
        self::write(self::OPTION_COUNTERS, $counters);

        return $counters[$key];
    }

    /** @return array<string, mixed> */
    private static function counters(string $scope): array
    {
        return array_filter(self::read(self::OPTION_COUNTERS), static fn (string|int $key): bool => str_starts_with((string) $key, $scope . ':'), ARRAY_FILTER_USE_KEY);
    }

    /** @param list<string> $scopes */
    private static function clearCounters(array $scopes): void
    {
        $counters = self::read(self::OPTION_COUNTERS);
        $kept = array_filter($counters, static fn (string|int $key): bool => !in_array(explode(':', (string) $key, 2)[0], $scopes, true), ARRAY_FILTER_USE_KEY);
        if (count($kept) !== count($counters)) {
            self::write(self::OPTION_COUNTERS, $kept);
        }
    }

    private static function forgetCounters(string $slug): void
    {
        $counters = self::read(self::OPTION_COUNTERS);
        $kept = array_filter($counters, static fn (string|int $key): bool => (explode(':', (string) $key, 2)[1] ?? '') !== $slug, ARRAY_FILTER_USE_KEY);
        if (count($kept) !== count($counters)) {
            self::write(self::OPTION_COUNTERS, $kept);
        }
    }

    /**
     * Gleiche Ursache bleibt ein Eintrag; er wird höchstens einmal je Minute fortgeschrieben, damit ein Fehler auf einer viel
     * besuchten Seite die Tabelle nicht mit Schreibzugriffen belegt.
     *
     * @param array<string, mixed> $fault
     */
    private static function storeIncident(array $fault): void
    {
        $incidents = self::incidents();
        $same = static fn (array $row): bool => ($row['slug'] ?? '') === $fault['slug'] && ($row['scope'] ?? '') === $fault['scope']
            && ($row['file'] ?? '') === $fault['file'] && ($row['line'] ?? 0) === $fault['line'] && ($row['type'] ?? '') === $fault['type'];
        $entry = ['count' => 1, 'first' => $fault['time']] + $fault;
        foreach ($incidents as $index => $row) {
            if ($same($row)) {
                if (!$fault['paused'] && $fault['time'] - (int) ($row['time'] ?? 0) < 60) {
                    return;
                }
                $entry['count'] = (int) ($row['count'] ?? 1) + 1;
                $entry['first'] = (int) ($row['first'] ?? $fault['time']);
                unset($incidents[$index]);
                break;
            }
        }
        array_unshift($incidents, $entry);
        self::write(self::OPTION_INCIDENTS, array_slice(array_values($incidents), 0, self::MAX_INCIDENTS));
    }

    /** Vorfälle eines gelöschten Plugins und seine Pause entfernen. */
    public static function forget(string $slug): void
    {
        self::resume($slug, 'removed');
        $incidents = self::incidents();
        $kept = array_values(array_filter($incidents, static fn (array $row): bool => ($row['slug'] ?? '') !== $slug));
        if (count($kept) !== count($incidents)) {
            self::write(self::OPTION_INCIDENTS, $kept);
        }
    }

    /**
     * Alarm und Notzugang erst nach der Antwort: Der Mailversand soll die Fehlerseite nicht aufhalten.
     *
     * @param array<string, mixed> $fault
     */
    private static function notifyLater(array $fault, bool $locksLogin): void
    {
        register_shutdown_function(static function () use ($fault, $locksLogin): void {
            try {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                if ($fault['paused']) {
                    $alerts = Services\Alerts\AlertService::instance();
                    if ($alerts->available()) {
                        $alerts->raise(new Services\Alerts\Alert(
                            'plugin.paused:' . $fault['slug'],
                            'system',
                            'error',
                            'Plugin nach Absturz pausiert: ' . mb_substr((string) $fault['slug'], 0, 100),
                            'Das Plugin wird nicht mehr geladen, die Website läuft ohne seine Funktionen weiter. Grund und Fortsetzen unter Plugins.',
                            ['plugin' => $fault['slug'], 'scope' => $fault['scope'], 'file' => $fault['file'], 'line' => $fault['line']]
                        ));
                    }
                } elseif ($locksLogin || in_array($fault['scope'], [self::SCOPE_INIT, self::SCOPE_LOGIN], true) || ($fault['scope'] === self::SCOPE_ADMIN && !self::autoPause())) {
                    Services\Security\EmergencyAccessService::getInstance()->sendAutomatically((string) $fault['slug']);
                }
            } catch (\Throwable $e) {
                error_log('PluginGuard: Benachrichtigung fehlgeschlagen (' . $e::class . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ').');
            }
        });
    }

    // ── Hilfen ───────────────────────────────────────────────────────────────

    /** Nach einem Abbruch durch Speicher- oder Zeitlimit braucht die Nacharbeit wieder Spielraum. */
    private static function makeRoom(): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0) {
            @ini_set('memory_limit', (string) ($limit + 33554432));
        }
        @set_time_limit(30);
    }

    /** Meldung ohne Geheimnisse und ohne Serverpfade, höchstens 300 Zeichen. */
    public static function cleanMessage(string $message): string
    {
        $message = str_replace('\\', '/', $message);
        foreach (array_unique([rtrim(ABSPATH, '/\\'), (string) realpath(ABSPATH)]) as $root) {
            if (strlen($root) > 1) {
                $message = str_replace(str_replace('\\', '/', $root) . '/', '', $message);
            }
        }
        $message = Ops\Redactor::redactText(trim((string) preg_replace('/\s+/u', ' ', mb_scrub($message, 'UTF-8'))));

        return mb_substr($message, 0, 300);
    }

    private static function relativePath(string $file): string
    {
        $file = str_replace('\\', '/', $file);
        foreach (array_unique([(string) realpath(ABSPATH), rtrim(ABSPATH, '/\\')]) as $root) {
            $root = str_replace('\\', '/', $root);
            if ($root !== '' && str_starts_with($file, $root . '/')) {
                return substr($file, strlen($root) + 1);
            }
        }

        return basename($file);
    }

    private static function installedVersion(string $slug): string
    {
        $dir = defined('PLUGIN_PATH') ? rtrim((string) PLUGIN_PATH, '/\\') . '/' . $slug : '';
        if ($dir === '' || !is_dir($dir)) {
            return '';
        }
        $update = is_file($dir . '/update.json') ? json_decode((string) @file_get_contents($dir . '/update.json'), true) : null;
        if (is_array($update) && is_scalar($update['version'] ?? null)) {
            return mb_substr((string) $update['version'], 0, 30);
        }
        $head = is_file($dir . '/' . $slug . '.php') ? (string) @file_get_contents($dir . '/' . $slug . '.php', false, null, 0, 4096) : '';

        return preg_match('/Version:\s*([\w.+-]{1,30})/i', $head, $m) === 1 ? $m[1] : '';
    }

    /** @return array<int|string, mixed> */
    private static function read(string $option): array
    {
        $value = Services\OptionStore::getInstance()->get($option);

        return $value === null || $value === '' ? [] : Json::decodeArray($value, []);
    }

    /** @param array<int|string, mixed> $value */
    private static function write(string $option, array $value): bool
    {
        try {
            $db = Database::instance();
            $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            if ((string) $db->get_var("SELECT 1 FROM {$db->getPrefix()}settings WHERE option_name = ? LIMIT 1", [$option]) === '1') {
                $db->execute("UPDATE {$db->getPrefix()}settings SET option_value = ? WHERE option_name = ?", [$json, $option]);
            } else {
                $db->execute("INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 1)", [$option, $json]);
            }
            Services\OptionStore::getInstance()->flush();

            return true;
        } catch (\Throwable $e) {
            error_log('PluginGuard: ' . $option . ' nicht gespeichert (' . $e::class . ').');

            return false;
        }
    }

    /** @param array<string, mixed> $context */
    private static function audit(string $action, string $message, string $slug, string $severity, array $context): void
    {
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_PLUGIN, $action, $message, 'plugin', null, ['plugin' => $slug] + $context, $severity);
        } catch (\Throwable) {
        }
    }

    /** Nur für Tests. */
    public static function reset(): void
    {
        self::$loading = null;
        self::$booted = false;
        self::$fault = null;
    }
}
