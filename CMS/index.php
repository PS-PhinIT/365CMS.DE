<?php
/**
 * 365CMS - Main Bootstrap File
 * 
 * Minimal entry point - all logic handled by core classes
 * 
 * @package 365CMS
 * @since 2026-02-17
 */

declare(strict_types=1);

// Update-Sperre (Core-Update/FTP-Deployment): bewusst inline ohne core/, Autoloader, Datenbank und Session,
// weil die Installation währenddessen unvollständig sein kann. cache/.update.lock enthält die Ablaufzeit
// (Unix-Zeit); eine leere, manuell angelegte Datei gilt 60 Minuten. Höchstalter 60 Minuten ab Änderungszeit.
(static function (): void {
    // 4.3.4 (Audit 4.2 AP-09.3 INFO-4): Liegt das Tauschjournal eines mitten im Tausch abgebrochenen Core-Updates vor,
    // ist die Installation halb getauscht. Sperre ohne Ablauf, bis `php CMS/update-recover.php` sie auflöst; so bootet
    // nie ein halber Core und migriert nichts. Notausgang: cache/.update-swap.json von Hand löschen (nicht empfohlen).
    if (is_file(__DIR__ . '/cache/.update-swap.json')) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "365CMS: Update unterbrochen – Wiederherstellung erforderlich: php CMS/update-recover.php\n");
            exit(75);
        }
        http_response_code(503);
        header('Retry-After: 120');
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex');
        $swapPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
        if (preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2})?/)?api(?:/|$)#i', $swapPath) === 1 || basename(__FILE__) === 'cron.php') {
            header('Content-Type: application/json; charset=utf-8');
            echo '{"success":false,"error":"update_interrupted","retry_after":120}';
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex"><title>Wartung</title></head><body><h1>Wartung</h1><p>Update unterbrochen – Wiederherstellung erforderlich. Die Website ist vorübergehend nicht erreichbar.</p></body></html>';
        }
        exit;
    }
    // 4.4.6: Merker eines mitten im Datenbank-Import abgebrochenen `backup:restore`: Die Datenbank ist unvollständig. Sperre ohne
    // Ablauf, bis die Wiederherstellung durchgelaufen ist. Notausgang ohne Konsole: cache/.restore-journal.json löschen.
    $restorePending = is_file(__DIR__ . '/cache/.restore-journal.json');
    $lockFile = __DIR__ . '/cache/.update.lock';
    $lockMtime = is_file($lockFile) ? (int) @filemtime($lockFile) : 0;
    if ($lockMtime <= 0 && !$restorePending) {
        return;
    }
    $lockUntil = (int) trim((string) @file_get_contents($lockFile, false, null, 0, 32));
    $lockUntil = $lockUntil > 0 ? min($lockUntil, $lockMtime + 3600) : $lockMtime + 3600;
    if ($lockUntil <= time() && !$restorePending) {
        return; // abgelaufene bzw. hängen gebliebene Sperre ignorieren
    }
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $restorePending
            ? "365CMS: Wiederherstellung läuft oder wurde abgebrochen; Stand mit: php CMS/cli.php status\n"
            : "365CMS: Update läuft, bitte später erneut versuchen.\n");
        exit(75);
    }
    $retryAfter = (string) ($restorePending ? 120 : max(5, min(120, $lockUntil - time())));
    http_response_code(503);
    header('Retry-After: ' . $retryAfter);
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex');
    $lockPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
    if (preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2})?/)?api(?:/|$)#i', $lockPath) === 1 || basename(__FILE__) === 'cron.php') {
        header('Content-Type: application/json; charset=utf-8');
        echo '{"success":false,"error":"' . ($restorePending ? 'restore_pending' : 'maintenance') . '","retry_after":' . $retryAfter . '}';
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex"><title>Wartung</title></head><body><h1>Wartung</h1><p>' . ($restorePending
            ? 'Eine Sicherung wird wiederhergestellt. Die Website ist vorübergehend nicht erreichbar.'
            : 'Die Website wird gerade aktualisiert. Bitte in wenigen Augenblicken erneut versuchen.') . '</p></body></html>';
    }
    exit;
})();

$isHttpsRequest = static function (): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }

    $forwardedProto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    if (in_array($forwardedProto, ['https', 'wss'], true)) {
        return true;
    }

    $forwardedSsl = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? ''));
    if (in_array($forwardedSsl, ['on', '1', 'true'], true)) {
        return true;
    }

    $frontEndHttps = strtolower((string) ($_SERVER['HTTP_FRONT_END_HTTPS'] ?? ''));
    return in_array($frontEndHttps, ['on', '1'], true);
};

$earlyAppConfig = __DIR__ . '/config/app.php';
if (file_exists($earlyAppConfig)) {
    require_once $earlyAppConfig;
}

$resolveSessionCookieDomain = static function (): string {
    $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($host === '') {
        return '';
    }

    if (str_contains($host, ':')) {
        $host = explode(':', $host, 2)[0];
    }

    if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
        return '';
    }

    $normalizedHost = preg_replace('/^www\./i', '', $host) ?? '';
    if ($normalizedHost === '') {
        return '';
    }

    $siteHost = strtolower(trim((string) (parse_url((string) (defined('SITE_URL') ? SITE_URL : ''), PHP_URL_HOST) ?? '')));
    if ($siteHost !== '') {
        $siteHost = preg_replace('/^www\./i', '', $siteHost) ?? '';
        if ($siteHost === '') {
            return '';
        }

        if ($normalizedHost === $siteHost) {
            return $siteHost;
        }

        // Für alternative Hostnamen (z. B. Hub-/Alias-Domains) kein erzwungenes
        // cookie_domain setzen: Host-only Cookies sind dort stabiler und verhindern,
        // dass die Session beim Redirect auf einen anderen Host verloren geht.
        return '';
    }

    return $normalizedHost;
};

$legacySessionCookieDomain = $resolveSessionCookieDomain();

$isAuthEntryPath = static function (): bool {
    $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
    $path = '/' . trim($path, '/');

    return preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2})?/)?(?:cms-login|login)$#i', $path) === 1;
};

// Ergebnis wird 10 Minuten unter cache/ zwischengespeichert: Vorher öffnete jeder
// Request hierfür eine zweite Datenbankverbindung (PerformanceModule löscht die
// Datei beim Speichern der Sitzungs-Timeouts).
$sessionGcLifetimeCacheFile = __DIR__ . '/cache/session_gc_lifetime.cache';
$resolveConfiguredSessionGcLifetime = static function () use ($sessionGcLifetimeCacheFile): int {
    $cachedMtime = @filemtime($sessionGcLifetimeCacheFile);
    if ($cachedMtime !== false && $cachedMtime > time() - 600) {
        $cachedValue = (int) @file_get_contents($sessionGcLifetimeCacheFile);
        if ($cachedValue >= 300) {
            return $cachedValue;
        }
    }

    $adminLifetime = 28_800;
    $memberLifetime = 2_592_000;

    if (!defined('DB_HOST') || !defined('DB_NAME') || !defined('DB_USER') || !defined('DB_PASS') || !defined('DB_CHARSET') || !defined('DB_PREFIX')) {
        return max($adminLifetime, $memberLifetime);
    }

    if (str_contains((string) DB_USER, 'YOUR_') || str_contains((string) DB_NAME, 'YOUR_')) {
        return max($adminLifetime, $memberLifetime);
    }

    $prefix = (string) DB_PREFIX;
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $prefix)) {
        return max($adminLifetime, $memberLifetime);
    }

    try {
        $pdo = new \PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, DB_CHARSET),
            DB_USER,
            DB_PASS,
            [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );

        $table = $prefix . 'settings';
        $stmt = $pdo->prepare("SELECT option_name, option_value FROM `{$table}` WHERE option_name IN (?, ?)");
        $stmt->execute(['perf_session_timeout_admin', 'perf_session_timeout_member']);

        foreach ($stmt->fetchAll() as $row) {
            $optionName = (string) ($row['option_name'] ?? '');
            $optionValue = (int) ($row['option_value'] ?? 0);

            if ($optionName === 'perf_session_timeout_admin') {
                $adminLifetime = max(300, min(604800, $optionValue));
                continue;
            }

            if ($optionName === 'perf_session_timeout_member') {
                $memberLifetime = max(300, min(31536000, $optionValue));
            }
        }
    } catch (\Throwable) {
        return max($adminLifetime, $memberLifetime);
    }

    $resolvedLifetime = max(300, $adminLifetime, $memberLifetime);
    $cacheDir = dirname($sessionGcLifetimeCacheFile);
    if (is_dir($cacheDir) || @mkdir($cacheDir, 0755, true)) {
        @file_put_contents($sessionGcLifetimeCacheFile, (string) $resolvedLifetime, LOCK_EX);
    }

    return $resolvedLifetime;
};

$sessionGcMaxLifetime = $resolveConfiguredSessionGcLifetime();
$sanitizeFatalLog = static function (string $value, int $maxLength = 4000): string {
    $value = preg_replace('/([?&](?:token|csrf_token|nonce|key|secret|password|pass)=)[^&\s]+/i', '$1***', $value) ?? $value;
    $value = preg_replace('/\b(Bearer\s+)[A-Za-z0-9._~+\/-]+=*/i', '$1***', $value) ?? $value;
    $value = preg_replace('/(password|passwd|secret|token|credential|api[_-]?key)(\s*[=:]\s*)\S+/i', '$1$2***', $value) ?? $value;
    $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');

    return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
};

// Notfall-Antwort für den globalen Fehlerhandler und den Shutdown-Handler: ohne Theme, Datenbank und Autoloader.
$isApiRequestPath = static function (): bool {
    $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');

    return preg_match('#^/(?:[a-z]{2}(?:-[a-z]{2})?/)?api(?:/|$)#i', $path) === 1;
};
$renderStaticFatalPage = static function (bool $unavailable = false) use ($isApiRequestPath): void {
    $isApi = $isApiRequestPath();
    if (!headers_sent()) {
        http_response_code($unavailable ? 503 : 500);
        if ($unavailable) {
            header('Retry-After: 120');
        }
        header_remove('Content-Length');
        header_remove('Content-Encoding');
        header('Cache-Control: private, no-store');
        header('Content-Type: ' . ($isApi ? 'application/json' : 'text/html') . '; charset=utf-8');
    }

    // API-Clients erhalten JSON im Format von ApiRouter::jsonError().
    echo $isApi
        ? ($unavailable ? '{"success":false,"error":"Vorübergehend nicht verfügbar."}' : '{"success":false,"error":"Interner Fehler."}')
        : ($unavailable ? '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>365CMS – Vorübergehend nicht verfügbar</title></head><body><h1>Vorübergehend nicht verfügbar</h1><p>Bitte in einigen Minuten erneut versuchen.</p></body></html>' : '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>365CMS – Fehler</title></head><body><h1>Interner Fehler</h1><p>365CMS konnte die Anfrage gerade nicht verarbeiten.</p></body></html>');
};

// Echte Fatal Errors (Speicher-/Zeitlimit) sind kein Throwable: ohne diesen Handler bliebe die 500-Antwort leer.
// Die Reserve wird im Handler freigegeben, damit nach einer Speichererschöpfung noch Platz für die Antwort bleibt.
$cmsFatalReserve = str_repeat(' ', 262144);
// 4.4.3 (V50-56): Verursacht ein Plugin den Abbruch, sieht ein angemeldeter Admin Plugin, Grund und Weg in den abgesicherten Modus.
$renderPluginFaultPage = static function (?array $fault) use ($isApiRequestPath): bool {
    try {
        if ($fault === null || $isApiRequestPath() || !CMS\PluginGuard::viewerIsAdmin()) {
            return false;
        }
        $html = CMS\Services\Security\EmergencyAccessPage::adminFaultHtml($fault);
    } catch (Throwable) {
        return false;
    }
    if (!headers_sent()) {
        http_response_code(500);
        header_remove('Content-Length');
        header_remove('Content-Encoding');
        header('Cache-Control: private, no-store');
        header('Content-Type: text/html; charset=utf-8');
    }
    echo $html;

    return true;
};
register_shutdown_function(static function () use (&$cmsFatalReserve, $renderStaticFatalPage, $renderPluginFaultPage): void {
    $cmsFatalReserve = null;
    $lastError = error_get_last();
    $pluginFault = null;
    try {
        $pluginFault = class_exists('CMS\\PluginGuard', false) ? CMS\PluginGuard::reportFatal($lastError) : null;
        // 4.5.1: Bricht ein Plugin mitten in einer Mehrfachauswahl ab, geht sie ohne diesen Eintrag weiter.
        if (class_exists('CMS\\Http\\BulkAction', false) && CMS\Http\BulkAction::continueAfterCrash($lastError)) {
            return;
        }
    } catch (Throwable) {
    }
    if ($lastError === null || ($lastError['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) === 0 || headers_sent()) {
        return;
    }

    // PHP verwirft offene Puffer nach den Shutdown-Funktionen; die Antwort deshalb ungepuffert ausgeben.
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!$renderPluginFaultPage($pluginFault)) {
        $renderStaticFatalPage();
    }
});

// Start session with secure settings
// Alle ini_set MÜSSEN vor session_start() gesetzt werden (Security::startSession() prüft nur ob Session noch nicht gestartet ist)
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_secure', $isHttpsRequest() ? '1' : '0');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_strict_mode', '1');  // Verhindert Session-Fixation (H-03-Ergänzung)
ini_set('session.cookie_samesite', 'Strict');  // CSRF-Zusatzschutz
ini_set('session.gc_maxlifetime', (string) $sessionGcMaxLifetime);

// Nach Neuinstallationen können vom Installer Host-only-Cookies und vom CMS ältere
// Domain-Cookies mit demselben Namen parallel existieren. Browser senden dann ggf.
// das falsche PHPSESSID-Cookie; CSRF-Token und Login-Session wirken dadurch „still“
// verloren. Der Runtime-Login nutzt deshalb bewusst Host-only-Cookies und löscht auf
// Auth-Einstiegspfaden alte Domain-Cookies im Browser, ohne das eingehende Cookie
// vor session_start() zu verwerfen.
if ($legacySessionCookieDomain !== '' && $isAuthEntryPath()) {
    $expiredCookieOptions = [
        'expires' => time() - 42000,
        'path' => '/',
        'domain' => $legacySessionCookieDomain,
        'secure' => $isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Strict',
    ];
    setcookie(session_name(), '', $expiredCookieOptions);
    setcookie('cms_device', '', $expiredCookieOptions);
}

// Lazy Sessions: Anonyme GET/HEAD-Anfragen ohne Session-Cookie starten keine Session. So entstehen
// weder Session-Datei noch Set-Cookie, und CDN/Reverse Proxy dürfen öffentliche Seiten cachen.
// Schreibt der Request doch in $_SESSION (CSRF-Token für ein Formular, Flash-Meldung …), wird die
// Session beim Request-Ende nachgestartet; die Ausgabe wird dafür gepuffert, damit Set-Cookie und
// Cache-Control: private noch gesendet werden können. Abschalten: CMS_LAZY_SESSIONS = false.
$requiresImmediateSession = static function (): bool {
    if (defined('CMS_LAZY_SESSIONS') && CMS_LAZY_SESSIONS === false) {
        return true;
    }

    if (PHP_SAPI === 'cli' || !in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true)) {
        return true;
    }

    if (isset($_COOKIE[session_name()]) || isset($_COOKIE['cms_device'])) {
        return true;
    }

    $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
    $path = '/' . trim($path, '/');
    $path = preg_replace('#^/[a-z]{2}(?:-[a-z]{2})?(?=/|$)#i', '', $path) ?: '/';

    return preg_match(
        '#^/(?:admin|member|api|install|orders\.php|order|checkout|cms-login|login|cms-register|register|cms-password-forgot|forgot-password|cms-verify-email|cms-confirm-email-change|cms-emergency|logout|mfa-[a-z-]+)(?:/|$)#i',
        $path
    ) === 1;
};

// Anfragen neben einer Seite (Bilder, Skripte, Abfragen aus Verwaltung und Mitgliederbereich) mit unbekannter Sitzungsnummer
// bekommen kein neues Cookie (4.5.4). War so eine Anfrage beim Wechsel der Nummer noch unterwegs, etwa beim Ende von „Als Benutzer
// ansehen“, ersetzte ihre leere Sitzung sonst die neue und meldete ab. Seiten bekommen wie bisher ein Cookie.
$isSideRequest = static function (): bool {
    $path = '/' . ltrim((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/'), '/');
    $target = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));

    return in_array($target, ['image', 'style', 'script', 'font', 'audio', 'video', 'track', 'manifest'], true) || $path === '/media-file'
        || (preg_match('#^/(?:admin|member)(?:/|$)#i', $path) === 1
            && ($target === 'empty' || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'));
};

if ($requiresImmediateSession()) {
    session_start();
    if (($_COOKIE[session_name()] ?? '') !== '' && $_COOKIE[session_name()] !== session_id() && $isSideRequest()) {
        header_remove('Set-Cookie');
    }
} else {
    define('CMS_SESSION_DEFERRED', true);
    $_SESSION = [];
    ob_start();
    register_shutdown_function(static function (): void {
        if (session_status() !== PHP_SESSION_NONE || empty($_SESSION) || headers_sent()) {
            return;
        }

        $pending = $_SESSION;
        if (!@session_start()) {
            return;
        }

        $_SESSION = array_replace($_SESSION, $pending);
        $_SESSION['initialized'] = true;

        // Die Antwort enthält jetzt ein Session-Cookie → darf nicht mehr öffentlich gecacht werden.
        header_remove('ETag');
        header_remove('Last-Modified');
        if (class_exists('CMS\\CacheManager', false)) {
            CMS\CacheManager::instance()->sendResponseHeaders('private');
        } else {
            header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: 0');
        }
        session_write_close();
    });
}

// Load configuration – frisch entpacktes Vollpaket ohne config.php: zum Installer statt Fatal Error (500).
if (!is_file(__DIR__ . '/config.php')) {
    if (is_file(__DIR__ . '/install.php')) {
        $installBase = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
        header('Location: ' . $installBase . '/install.php', true, 302);
    } else {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'CMS ist nicht konfiguriert.';
    }
    exit;
}
require_once __DIR__ . '/config.php';

// Autoloader
spl_autoload_register(function ($class) {
    $prefix = 'CMS\\';
    $baseDir = __DIR__ . '/core/';
    
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }
    
    $relativeClass = substr($class, $len);
    $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';
    
    if (file_exists($file)) {
        require_once $file;
    }
});

// Initialize CMS
try {
    $app = CMS\Bootstrap::instance();
    $app->run();
} catch (Throwable $e) {
    // Log error and show friendly message
    error_log('CMS Fatal Error: ' . $sanitizeFatalLog($e->getMessage(), 800));
    error_log('Stack trace: ' . $sanitizeFatalLog($e->getTraceAsString(), 4000));
    // 4.4.6: Datenbank nicht erreichbar ist vorübergehend: 503 mit Retry-After. SQL-Fehler bleiben 500.
    $databaseDown = class_exists('CMS\\Database', false) && CMS\Database::isConnectionFailure($e);
    $pluginFault = null;
    try {
        $pluginFault = class_exists('CMS\\PluginGuard', false) ? CMS\PluginGuard::reportThrowable($e) : null;
    } catch (Throwable) {
    }

    // Offene Puffer (Lazy-Session, InlineStyleRewriter) verwerfen, sonst hängt die Fehlerseite an einer halb gerenderten Seite.
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }

    if ($isApiRequestPath()) {
        $renderStaticFatalPage($databaseDown);
        exit;
    }

    if ($renderPluginFaultPage($pluginFault)) {
        exit;
    }

    if (class_exists('CMS\\CacheManager') && !headers_sent()) {
        CMS\CacheManager::instance()->sendResponseHeaders('private');
    }
    
    if (!headers_sent()) {
        http_response_code($databaseDown ? 503 : 500);
        if ($databaseDown) {
            header('Retry-After: 120');
            header('Cache-Control: private, no-store');
        }
    }

    $defaultTheme = defined('DEFAULT_THEME') && is_string(DEFAULT_THEME) && trim(DEFAULT_THEME) !== ''
        ? (preg_replace('/[^a-zA-Z0-9_-]/', '', trim(DEFAULT_THEME)) ?: 'cms-default')
        : 'cms-default';

    // Fehlerseite des aktiven Themes (sofern ermittelbar), sonst Standard-Theme.
    $activeTheme = '';
    try {
        if (class_exists('CMS\\ThemeManager', false)) {
            $activeTheme = preg_replace('/[^a-zA-Z0-9_-]/', '', CMS\ThemeManager::instance()->getActiveThemeSlug()) ?: '';
        }
    } catch (Throwable) {
        $activeTheme = '';
    }

    $errorTemplates = array_values(array_unique(array_filter([
        $activeTheme !== '' ? __DIR__ . '/themes/' . $activeTheme . '/error.php' : '',
        __DIR__ . '/themes/' . $defaultTheme . '/error.php',
        __DIR__ . '/themes/cms-default/error.php',
        __DIR__ . '/themes/default/error.php',
    ])));

    // Variablen für Theme-Fehlerseiten: eigenständiges Dokument ohne Header/Footer (Datenbank evtl. nicht erreichbar).
    $error_code = $databaseDown ? 503 : 500;
    $error_standalone = true;
    if ($databaseDown) {
        $error_title = 'Vorübergehend nicht verfügbar';
        $error_message = 'Bitte in einigen Minuten erneut versuchen.';
    }

    foreach ($errorTemplates as $errorTemplate) {
        if (!is_file($errorTemplate)) {
            continue;
        }

        // Theme-Fehlerseiten sind meist Fragmente: puffern und wie im Router in ein vollständiges Dokument einbetten.
        $errorBufferLevel = ob_get_level();
        try {
            ob_start();
            include $errorTemplate;
            $renderedErrorPage = (string) ob_get_clean();
            if (trim($renderedErrorPage) === '') {
                continue;
            }

            $errorThemeDir = dirname($errorTemplate);
            $renderedErrorPage = CMS\Router::wrapStandaloneErrorDocument(
                $renderedErrorPage,
                $error_code . (isset($errorTitle) && is_string($errorTitle) && $errorTitle !== '' ? ' – ' . $errorTitle : ''),
                'de',
                defined('SITE_URL') && is_file($errorThemeDir . '/style.css')
                    ? rtrim((string) SITE_URL, '/') . '/themes/' . basename($errorThemeDir) . '/style.css'
                    : ''
            );
        } catch (Throwable) {
            while (ob_get_level() > $errorBufferLevel) {
                ob_end_clean();
            }
            continue;
        }

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        echo $renderedErrorPage;
        exit;
    }

    $renderStaticFatalPage($databaseDown);
    exit;
}
