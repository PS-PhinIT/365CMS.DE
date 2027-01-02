<?php
/**
 * Security Class
 * 
 * Handles CSRF protection, XSS prevention, input sanitization
 * 
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

if (!defined('ABSPATH')) {
    exit;
}

class Security
{
    private static ?self $instance = null;
    private const int CSRF_TOKEN_TTL = 3600;
    private const int CSRF_TOKEN_HISTORY_LIMIT = 20;
    /** So viele zuletzt eingelöste Tokens merkt sich die Sitzung ({@see wasTokenUsed()}). */
    private const CSRF_USED_LIMIT = 30;

    /**
     * Per-Request CSP-Nonce (H-03)
     * Wird in init() einmalig generiert und in allen Templates genutzt.
     */
    private string $cspNonce = '';

    /** @var array<string, array<string, bool>> Direktive => zusätzliche Quellen */
    private array $extraCspSources = [];

    private bool $livePreviewPolicy = false;

    /**
     * Singleton instance
     */
    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private static function sanitizeDiagnosticText(string $value, int $maxLength = 500): string
    {
        $value = preg_replace('/([?&](?:token|csrf_token|nonce|key|secret|password|pass)=)[^&\s]+/i', '$1***', $value) ?? $value;
        $value = preg_replace('/\b(Bearer\s+)[A-Za-z0-9._~+\/-]+=*/i', '$1***', $value) ?? $value;
        $value = preg_replace('/(password|passwd|secret|token|credential|api[_-]?key)(\s*[=:]\s*)\S+/i', '$1$2***', $value) ?? $value;
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
    }

    /**
     * CSP-Nonce für inline <script nonce="..."> und <style nonce="..."> zurückgeben (H-03)
     */
    public function getNonce(): string
    {
        return $this->cspNonce;
    }

    /**
     * Fertiges nonce-Attribut zurückgeben, z. B.: nonce="abc123"
     * Nutzung in Templates: <script <?= Security::instance()->nonceAttr() ?>>
     */
    public function nonceAttr(): string
    {
        return 'nonce="' . htmlspecialchars($this->cspNonce, ENT_QUOTES, 'UTF-8') . '"';
    }
    
    /**
     * Initialize security measures
     * Nonce wird VOR den Headers generiert, damit er in den CSP-Header eingebettet werden kann.
     */
    public function init(): void
    {
        // H-03: Nonce einmalig pro Request generieren
        $this->cspNonce = base64_encode(random_bytes(18)); // 24 Zeichen base64
        $this->setSecurityHeaders();
        $this->startSession();
    }

    private function isHttpsRequest(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }

        $forwardedProto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if (in_array($forwardedProto, ['https', 'wss'], true)) {
            return true;
        }

        $forwardedSsl = strtolower((string)($_SERVER['HTTP_X_FORWARDED_SSL'] ?? ''));
        if (in_array($forwardedSsl, ['on', '1', 'true'], true)) {
            return true;
        }

        $frontEndHttps = strtolower((string)($_SERVER['HTTP_FRONT_END_HTTPS'] ?? ''));
        return in_array($frontEndHttps, ['on', '1'], true);
    }

    /**
     * @return array<int, string>
     */
    private function getBaseCspDirectives(string $nonce, bool $includeUpgradeInsecureRequests = true): array
    {
        $directives = [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'" . $this->getExtraCspSources('script-src'),
            "style-src 'self' 'nonce-{$nonce}' https://fonts.googleapis.com",
            "img-src 'self' data: blob:" . $this->getSiteOriginCspSource() . $this->getExtraCspSources('img-src'),
            "font-src 'self' data: https://fonts.gstatic.com",
            "connect-src 'self'" . $this->getExtraCspSources('connect-src'),
            "media-src 'self' data: blob:" . $this->getSiteOriginCspSource(),
            // Audit 4.2.0 (AP-17, INFO-4): Einbettungen nur von den freigegebenen Anbietern und erst nach Klick oder
            // Einwilligung (Services\EditorJs\EmbedProviders, js/cms-embed-consent.js); 'self' wie bisher über default-src.
            "frame-src 'self' " . implode(' ', \CMS\Services\EditorJs\EmbedProviders::frameSources()) . $this->getExtraCspSources('frame-src'),
            "object-src 'none'",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            // Über eine andere Domain leiten Anmeldung und manche Formulare zur Hauptdomain weiter; Chrome prüft auch das Ziel.
            "form-action 'self'" . $this->getSiteOriginCspSource(),
            "manifest-src 'self'",
        ];

        if ($includeUpgradeInsecureRequests && $this->isHttpsRequest()) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return $directives;
    }

    private function buildCspPolicy(array $directives): string
    {
        return implode('; ', $directives);
    }

    /**
     * Richtlinie der Live-Vorschau im Editor (4.4.0, V44-03): einbettbar nur in die eigene Website, ohne Skripte, Formulare und
     * Rahmen. Bilder, Medien und Verbindungen nur von der eigenen Website, damit ein Entwurf nichts bei Dritten abruft; Schriften wie
     * auf der Website. Gilt auch im Debug-Modus und bleibt bestehen, wenn später jemand Quellen freigibt.
     */
    public function useLivePreviewPolicy(): void
    {
        $this->livePreviewPolicy = true;
        if (!headers_sent()) {
            header('X-Frame-Options: SAMEORIGIN', true);
            $this->sendCspHeader();
        }
    }

    /**
     * Erlaubt zusätzliche HTTPS-Quellen für einzelne CSP-Direktiven (z. B. einen
     * explizit konfigurierten Analytics-Anbieter) und sendet die CSP neu.
     * Nur script-src, connect-src, img-src und frame-src; nur https-Hosts ohne Pfad.
     *
     * @param array<string, list<string>> $sourcesByDirective
     */
    public function allowCspSources(array $sourcesByDirective): bool
    {
        if (headers_sent()) {
            return false;
        }

        $added = false;
        foreach ($sourcesByDirective as $directive => $sources) {
            if (!in_array($directive, ['script-src', 'connect-src', 'img-src', 'frame-src'], true)) {
                continue;
            }

            foreach ((array) $sources as $source) {
                $source = strtolower(trim((string) $source));
                if (preg_match('#^https://(?:\*\.)?[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+(?::\d{2,5})?$#', $source) !== 1) {
                    continue;
                }
                $this->extraCspSources[$directive][$source] = true;
                $added = true;
            }
        }

        if ($added) {
            $this->sendCspHeader();
        }

        return true;
    }

    /**
     * Zusätzlich freigegebene Script-Origins (für die Trusted-Types-Policy der CSP-Runtime).
     *
     * @return list<string>
     */
    public function getAllowedScriptOrigins(): array
    {
        return array_keys($this->extraCspSources['script-src'] ?? []);
    }

    /**
     * Medien-URLs werden aus SITE_URL/UPLOAD_URL gebaut. Läuft der Request über einen anderen Host
     * (www-Alias, Hub-Alias-Domain), deckt 'self' diese Bilder nicht ab – daher den SITE_URL-Origin ergänzen.
     */
    private function getSiteOriginCspSource(): string
    {
        $parts = parse_url(defined('SITE_URL') ? (string) SITE_URL : '');
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return '';
        }

        $requestHost = strtolower(trim(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''), 2)[0], '.'));
        if ($requestHost === $host) {
            return '';
        }

        return ' ' . $scheme . '://' . $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
    }

    private function getExtraCspSources(string $directive): string
    {
        $sources = array_keys($this->extraCspSources[$directive] ?? []);

        return $sources === [] ? '' : ' ' . implode(' ', $sources);
    }

    private function getHttpsRedirectStrategy(): string
    {
        $strategy = strtolower(trim((string) (defined('CMS_HTTPS_REDIRECT_STRATEGY') ? CMS_HTTPS_REDIRECT_STRATEGY : 'upstream')));

        return in_array($strategy, ['upstream', 'apache', 'core', 'disabled'], true) ? $strategy : 'upstream';
    }

    private function getHstsValue(): string
    {
        $mode = strtolower(trim((string) (defined('CMS_HSTS_MODE') ? CMS_HSTS_MODE : 'https-only')));
        $isHttps = $this->isHttpsRequest();

        if (CMS_DEBUG || $mode === 'disabled' || !$isHttps) {
            return '';
        }

        $maxAge = defined('CMS_HSTS_MAX_AGE') ? max(0, (int) CMS_HSTS_MAX_AGE) : 31536000;
        if ($maxAge <= 0) {
            return '';
        }

        return 'max-age=' . $maxAge . '; includeSubDomains; preload';
    }

    public function getSecurityHeaderProfile(): array
    {
        $isHttps = $this->isHttpsRequest();
        $hstsValue = $this->getHstsValue();
        $hstsEnabled = $hstsValue !== '';
        $trustedTypesEnforced = !CMS_DEBUG;
        $redirectStrategy = $this->getHttpsRedirectStrategy();

        return [
            'https' => $isHttps,
            'https_redirect_strategy' => $redirectStrategy,
            'https_redirect_managed_by' => match ($redirectStrategy) {
                'apache' => '.htaccess / Apache',
                'core' => 'Core-PHP',
                'disabled' => 'deaktiviert',
                default => 'Reverse-Proxy / Webserver',
            },
            'csp_mode' => CMS_DEBUG ? 'report-only' : 'enforced',
            'csp_uses_nonce' => true,
            'trusted_types_enforced' => $trustedTypesEnforced,
            'trusted_types_report_only' => CMS_DEBUG,
            'hsts_enabled' => $hstsEnabled,
            'hsts_include_subdomains' => $hstsEnabled,
            'hsts_preload' => $hstsEnabled,
            'hsts_mode' => defined('CMS_HSTS_MODE') ? (string) CMS_HSTS_MODE : 'https-only',
            'hsts_value' => $hstsValue,
        ];
    }
    
    /**
     * Set security headers
     *
     * H-03: Nonce-basierte CSP (kein unsafe-inline mehr)
     * H-04: HSTS mit includeSubDomains
     */
    private function setSecurityHeaders(): void
    {
        if (!headers_sent()) {
            $xFrameOptions = 'DENY';
            if (!in_array($xFrameOptions, ['DENY', 'SAMEORIGIN'], true)) {
                $xFrameOptions = 'DENY';
            }

            header('X-Content-Type-Options: nosniff');
            // PHP-Version nicht verraten; Apache entfernt den Kopf per .htaccess, nginx nicht (4.4.5).
            header_remove('X-Powered-By');
            header('X-Frame-Options: ' . $xFrameOptions);
            header('X-XSS-Protection: 0');
            header('Referrer-Policy: strict-origin-when-cross-origin');
            header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
            header('Cross-Origin-Opener-Policy: same-origin');
            header('Cross-Origin-Resource-Policy: same-site');

            if (defined('CMS_MODE') && in_array(CMS_MODE, ['admin', 'api'], true)) {
                header('Cache-Control: no-store, max-age=0');
                header('Pragma: no-cache');
                header('X-Robots-Tag: noindex, nofollow');
            }

            // H-04: HSTS – nur über HTTPS senden, nicht im Debug-Modus
            $hstsValue = $this->getHstsValue();
            if ($hstsValue !== '') {
                header('Strict-Transport-Security: ' . $hstsValue);
            }

            $this->sendCspHeader();
        }
    }
    
    private function sendCspHeader(): void
    {
        if (headers_sent()) {
            return;
        }

        $nonce = $this->cspNonce;
        if ($this->livePreviewPolicy) {
            header_remove('Content-Security-Policy-Report-Only');
            header('Content-Security-Policy: ' . $this->buildCspPolicy([
                "default-src 'none'",
                "script-src 'none'",
                "style-src 'self' 'nonce-{$nonce}' https://fonts.googleapis.com",
                "font-src 'self' data: https://fonts.gstatic.com",
                "img-src 'self' data:" . $this->getSiteOriginCspSource(),
                "media-src 'self' data:" . $this->getSiteOriginCspSource(),
                "frame-src 'none'",
                "form-action 'none'",
                "base-uri 'none'",
                "frame-ancestors 'self'",
            ]), true);

            return;
        }
        $enforcedCsp = $this->buildCspPolicy(array_merge(
            $this->getBaseCspDirectives($nonce, true),
            [
                "trusted-types cms365 default sanitize-html dompurify",
                "require-trusted-types-for 'script'",
            ]
        ));
        $reportOnlyCsp = $this->buildCspPolicy(array_merge(
            $this->getBaseCspDirectives($nonce, false),
            [
                "trusted-types cms365 default sanitize-html dompurify",
                "require-trusted-types-for 'script'",
            ]
        ));

        if (CMS_DEBUG) {
            header('Content-Security-Policy-Report-Only: ' . $reportOnlyCsp);
        } else {
            header('Content-Security-Policy: ' . $enforcedCsp);
        }
    }

    /**
     * Start secure session
     */
    private function startSession(): void
    {
        // Lazy Session (index.php): anonyme GET-Anfragen starten die Session erst bei Bedarf.
        if (self::isSessionDeferred()) {
            return;
        }

        if (session_status() === PHP_SESSION_NONE) {
            // Start session with secure settings
            ini_set('session.cookie_httponly', '1');
            ini_set('session.cookie_secure', $this->isHttpsRequest() ? '1' : '0');
            ini_set('session.cookie_samesite', 'Strict');
            ini_set('session.use_only_cookies', '1');
            ini_set('session.use_strict_mode', '1');
            session_start();
            
            // Regenerate session ID for security (prevent session fixation)
            if (!isset($_SESSION['initialized'])) {
                session_regenerate_id(true);
                $_SESSION['initialized'] = true;
            }
        }
    }
    
    /**
     * true, solange eine anonyme Anfrage ohne Session läuft (index.php startet sie bei Schreibzugriffen
     * auf $_SESSION am Request-Ende nach).
     */
    public static function isSessionDeferred(): bool
    {
        return defined('CMS_SESSION_DEFERRED') && session_status() === PHP_SESSION_NONE;
    }

    /**
     * Generate CSRF token field (WP style compatibility)
     */
    public function generateNonceField(string $action = 'default'): void
    {
        $token = $this->generateToken($action);
        echo '<input type="hidden" name="_wpnonce" value="' . $this->escape($token) . '">';
    }

    /**
     * Verify CSRF token (WP style compatibility)
     */
    public function verifyNonce(string $token, string $action = 'default'): bool
    {
        return $this->verifyToken($token, $action);
    }

    /**
     * Generate CSRF token (Alias for generateToken)
     */
    public function createNonce(string $action = 'default'): string
    {
        return $this->generateToken($action);
    }

    /**
     * Generate CSRF token
     */
    public function generateToken(string $action = 'default'): string
    {
        $token = bin2hex(random_bytes(32));
        $tokens = $this->normalizeCsrfTokenBucket($action);
        $tokens[] = [
            'token' => $token,
            'time' => time(),
        ];

        $_SESSION['csrf_tokens'][$action] = [
            'tokens' => array_slice($tokens, -self::CSRF_TOKEN_HISTORY_LIMIT),
        ];
        
        return $token;
    }
    
    /**
     * Verify CSRF token
     *
     * Nimmt Rohwerte aus $_POST/$_GET an; Nicht-Strings (z. B. csrf_token[]=x) gelten als ungültig statt TypeError.
     */
    public function verifyToken(mixed $token, string $action = 'default'): bool
    {
        if (!is_string($token)) {
            return false;
        }

        $token = trim($token);
        if ($token === '' || !isset($_SESSION['csrf_tokens'][$action])) {
            return false;
        }

        $tokens = $this->normalizeCsrfTokenBucket($action);
        if ($tokens === []) {
            unset($_SESSION['csrf_tokens'][$action]);
            return false;
        }

        $valid = false;
        $remaining = [];
        foreach ($tokens as $stored) {
            $storedToken = (string) ($stored['token'] ?? '');
            if ($storedToken !== '' && !$valid && hash_equals($storedToken, $token)) {
                $valid = true;
                continue;
            }

            $remaining[] = $stored;
        }

        // Token nach erfolgreicher Prüfung invalidieren (verhindert Replay-Angriffe)
        if ($valid) {
            $used = is_array($_SESSION['csrf_used'] ?? null) ? $_SESSION['csrf_used'] : [];
            $_SESSION['csrf_used'] = array_slice([...$used, $token], -self::CSRF_USED_LIMIT);
            if ($remaining === []) {
                unset($_SESSION['csrf_tokens'][$action]);
            } else {
                $_SESSION['csrf_tokens'][$action] = ['tokens' => array_slice($remaining, -self::CSRF_TOKEN_HISTORY_LIMIT)];
            }
        }

        return $valid;
    }

    /**
     * Verify CSRF token without invalidating it.
     *
     * Nützlich für UI-Komponenten mit vielen Folge-Requests innerhalb derselben
     * Session (z. B. Dateimanager/Connectoren), bei denen ein Einmal-Token für
     * jeden einzelnen Request unpraktisch wäre.
     */
    public function verifyPersistentToken(string $token, string $action = 'default'): bool
    {
        $token = trim($token);
        if ($token === '' || !isset($_SESSION['csrf_tokens'][$action])) {
            return false;
        }

        $tokens = $this->normalizeCsrfTokenBucket($action);
        if ($tokens === []) {
            unset($_SESSION['csrf_tokens'][$action]);
            return false;
        }

        $_SESSION['csrf_tokens'][$action] = ['tokens' => array_slice($tokens, -self::CSRF_TOKEN_HISTORY_LIMIT)];

        foreach ($tokens as $stored) {
            $storedToken = (string) ($stored['token'] ?? '');
            if ($storedToken !== '' && hash_equals($storedToken, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Wurde dieses Token schon einmal eingelöst (4.4.6)? Doppelklick und Zurück-Taste sind damit von einem abgelaufenen Formular
     * zu unterscheiden, dessen Aktion noch nie lief.
     */
    public function wasTokenUsed(string $token): bool
    {
        return in_array(trim($token), is_array($_SESSION['csrf_used'] ?? null) ? $_SESSION['csrf_used'] : [], true);
    }

    /**
     * Gerade eingelöstes Token dieser Sitzung noch einmal gelten lassen (4.5.1). Nur für `BulkAction`: Bricht PHP eine Sammelaktion ab,
     * wiederholt der Browser dieselbe Anfrage mit demselben Token.
     */
    public function reopenToken(string $token, string $action): bool
    {
        if ($token === '' || !$this->wasTokenUsed($token)) {
            return false;
        }
        $_SESSION['csrf_used'] = array_values(array_diff($_SESSION['csrf_used'], [$token]));
        $_SESSION['csrf_tokens'][$action] = ['tokens' => [...$this->normalizeCsrfTokenBucket($action), ['token' => $token, 'time' => time()]]];

        return true;
    }

    /**
     * Noch gültige Tokens dieser Sitzung um eine weitere Laufzeit verlängern (offene Formulare, 4.4.6). Unbekannte, abgelaufene
     * und verdrängte Tokens bleiben ungültig: Wer ein Token nicht schon besitzt, gewinnt damit nichts.
     *
     * @param array<array-key, mixed> $tokens
     */
    public function renewTokens(array $tokens): int
    {
        $tokens = array_flip(array_filter($tokens, static fn (mixed $token): bool => is_string($token) && $token !== ''));
        $renewed = 0;
        foreach (array_keys(is_array($_SESSION['csrf_tokens'] ?? null) ? $_SESSION['csrf_tokens'] : []) as $action) {
            $kept = [];
            $extended = [];
            foreach ($this->normalizeCsrfTokenBucket((string) $action) as $stored) {
                if (isset($tokens[$stored['token']])) {
                    // Ans Ende der Liste: Verdrängt werden zuerst Tokens von Seiten, die niemand mehr offen hat.
                    $extended[] = ['token' => $stored['token'], 'time' => time()];
                } else {
                    $kept[] = $stored;
                }
            }
            if ($extended !== []) {
                $_SESSION['csrf_tokens'][$action] = ['tokens' => [...$kept, ...$extended]];
                $renewed += count($extended);
            }
        }

        return $renewed;
    }

    /**
     * @return list<array{token:string,time:int}>
     */
    private function normalizeCsrfTokenBucket(string $action): array
    {
        $stored = $_SESSION['csrf_tokens'][$action] ?? null;
        $candidates = [];

        if (is_array($stored) && isset($stored['token'], $stored['time'])) {
            $candidates[] = $stored;
        } elseif (is_array($stored) && is_array($stored['tokens'] ?? null)) {
            $candidates = $stored['tokens'];
        }

        $now = time();
        $tokens = [];
        foreach ($candidates as $candidate) {
            if (!is_array($candidate) || !is_string($candidate['token'] ?? null)) {
                continue;
            }

            $createdAt = (int) ($candidate['time'] ?? 0);
            if ($createdAt <= 0 || ($now - $createdAt) > self::CSRF_TOKEN_TTL) {
                continue;
            }

            $tokens[] = [
                'token' => $candidate['token'],
                'time' => $createdAt,
            ];
        }

        return array_slice($tokens, -self::CSRF_TOKEN_HISTORY_LIMIT);
    }
    
    /**
     * Sanitize input string (static wrapper)
     */
    public static function sanitize(string $input, string $type = 'text'): string
    {
        switch ($type) {
            case 'email':
                return filter_var($input, FILTER_SANITIZE_EMAIL);
            
            case 'url':
                return filter_var($input, FILTER_SANITIZE_URL);
            
            case 'int':
                return (string) filter_var($input, FILTER_SANITIZE_NUMBER_INT);
            
            case 'html':
                return htmlspecialchars($input, ENT_QUOTES, 'UTF-8');
            
            case 'username':
                // Username: alphanumeric + underscore only
                return preg_replace('/[^a-zA-Z0-9_]/', '', $input);
            
            case 'text':
            default:
                return \CMS\PlainText::stripTags(trim($input));
        }
    }
    
    /**
     * Sicheres lokales Weiterleitungsziel: nur ein Pfad dieser Website (optional mit Query/Fragment), sonst $fallback.
     *
     * Abgelehnt werden Schema und Host, `//` im Pfad, Backslashes sowie alle Steuer- und Leerzeichen –
     * Browser entfernen Tab/Zeilenumbruch vor dem Parsen, aus `/<TAB>/host` würde sonst `//host`.
     */
    public static function safeLocalPath(mixed $value, string $fallback = ''): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > 1000 || $value[0] !== '/'
            || str_contains($value, '\\') || preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
            return $fallback;
        }

        $path = substr($value, 0, strcspn($value, '?#'));

        return str_contains($path, '//') ? $fallback : $value;
    }

    /**
     * Escape output for HTML (static wrapper)
     */
    public static function escape(string|int $output): string
    {
        return htmlspecialchars((string)$output, ENT_QUOTES, 'UTF-8');
    }
    
    /**
     * Validate email (static wrapper)
     */
    public static function validateEmail(string $email): bool
    {
        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
    }
    
    /**
     * Validate URL (static wrapper)
     */
    public static function validateUrl(string $url): bool
    {
        return (bool) filter_var($url, FILTER_VALIDATE_URL);
    }
    
    /**
     * Hash password (static wrapper)
     */
    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    /**
     * Prüft, ob ein gespeicherter Passwort-Hash den aktuellen Algorithmus und die Kosten nutzt.
     */
    public static function passwordNeedsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => 12]);
    }
    
    /**
     * Verify password (static wrapper)
     */
    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }
    
    /**
     * Rate limiting check (static wrapper with session)
     * Fallback für Kontexte ohne DB. Primär: checkDbRateLimit() verwenden.
     */
    public static function checkRateLimit(string $identifier, int $maxAttempts = 5, int $timeWindow = 300): bool
    {
        $key = self::buildRateLimitSessionKey($identifier);
        
        if (!isset($_SESSION[$key])) {
            $_SESSION[$key] = [
                'attempts' => 1,
                'first_attempt' => time()
            ];
            return true;
        }
        
        $data = $_SESSION[$key];
        
        // Reset if time window passed
        if (time() - $data['first_attempt'] > $timeWindow) {
            $_SESSION[$key] = [
                'attempts' => 1,
                'first_attempt' => time()
            ];
            return true;
        }
        
        // Check if limit exceeded
        if ($data['attempts'] >= $maxAttempts) {
            return false;
        }
        
        // Increment attempts
        $_SESSION[$key]['attempts']++;
        return true;
    }

    /**
     * Audit 4.3.6 AUTH-04: Präfixlänge, auf die IPv6-Adressen für Rate-Limits gebündelt werden. Hoster und Anschlüsse
     * vergeben in der Regel ein ganzes /64; je Adresse gezählt, ließ sich jedes IP-Limit durch Adresswechsel umgehen.
     * IPv4 zählt weiter je Adresse. Wie `Services\Community\Support\IpHash::rateSubject()` (gemeinsame Hilfsfunktion).
     */
    public const RATE_LIMIT_IPV6_PREFIX = 64;

    /** RACE-02: höchste Wartezeit (Sekunden) auf die Sperre einer Ratenbegrenzung, bevor ohne Sperre gezählt wird. */
    public const RATE_LIMIT_LOCK_WAIT = 2;

    /**
     * RACE-02: Aktionen, die checkDbRateLimit() ohne Sperre der Datenbank prüft (heißer Pfad: jede API-Anfrage, jede Suche,
     * jede Anmeldung). Alle anderen Aktionen (Registrierung, Passkey-Login, Passwort-Reset, Zahlungs-Webhook, Formulare …)
     * legen „eintragen, nachzählen“ unter `GET_LOCK` und ergeben so auch bei gleichzeitigen Anfragen genau das Limit.
     */
    public const RATE_LIMIT_UNLOCKED_ACTIONS = ['api', 'site_search', 'login'];

    /** @var array<string, int> Schlüssel => ID der eigenen, noch nicht bestätigten Reservierung (RACE-02) */
    private static array $rateLimitPending = [];
    /** @var array<string, bool> Schlüssel, für die diese Anfrage schon einen gezählten Eintrag hat */
    private static array $rateLimitHeld = [];
    /** @var array<string, list<int>> „IP|Aktion|Kennung“ => IDs der eigenen Einträge (für releaseDbRateLimitAttempt()) */
    private static array $rateLimitOwn = [];
    /** @var array<int, string> ID einer Reservierung => „IP|Kennung“, mit denen sie geschrieben wurde (Bestätigung ohne UPDATE) */
    private static array $rateLimitPendingRows = [];
    /** @var list<string> von withRateLimitLocks() gehaltene, noch nicht freigegebene Sperren */
    private static array $rateLimitLocks = [];
    private static bool $rateLimitShutdownRegistered = false;

    /**
     * Schlüssel einer Client-IP in `login_attempts.ip_address` (AUTH-04): IPv6 als Netzadresse des /64 (`2001:db8:1:2::`),
     * IPv4 in IPv6 (`::ffff:198.51.100.7`) als IPv4, IPv4 und alles andere unverändert. Die Netzadresse ist selbst eine gültige
     * IP (Spalte VARCHAR(45), Maskierung in Berichten wie bisher).
     */
    public static function rateLimitIp(string $ip): string
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $subject = Services\Community\Support\IpHash::rateSubject($ip);
        if ($subject === null) {
            return $ip;
        }

        return str_ends_with($subject, '/' . self::RATE_LIMIT_IPV6_PREFIX) ? substr($subject, 0, -strlen('/' . self::RATE_LIMIT_IPV6_PREFIX)) : $subject;
    }

    /**
     * H-05: Rate-Limiting auf Datenbankbasis (IP + Action)
     *
     * Zählt Versuche aus der DB-Tabelle `login_attempts` – erkennt so auch verteilte Brute-Force-Angriffe über mehrere
     * Sessions/Browser. IPv6-Adressen zählen je /64 (AUTH-04, `rateLimitIp()`).
     *
     * Audit 4.3.6 RACE-02: atomar. Statt nur zu lesen, reserviert die Prüfung zuerst einen eigenen Eintrag und zählt ihn mit
     * (erlaubt, solange höchstens `$maxAttempts` Einträge im Fenster liegen). Parallele Anfragen sehen sich so gegenseitig,
     * statt alle denselben Stand unter dem Limit zu lesen. Ein abgelehnter Versuch nimmt seine Reservierung sofort zurück.
     * Ein späteres recordDbRateLimitAttempt() derselben Anfrage (gleiche IP, gleiche Aktion) bestätigt die Reservierung, statt
     * eine zweite Zeile zu schreiben; ohne Bestätigung verfällt sie am Ende der Anfrage. Für die Aufrufer bleibt die Wirkung
     * wie bisher („prüfen, dann bei Bedarf zählen“), nur ohne Lücke zwischen Prüfen und Zählen. Hat die Anfrage für IP und
     * Aktion schon einen gezählten Eintrag (Muster „erst zählen, dann prüfen“ mit `$maxAttempts + 1`), zählt die Prüfung nur.
     *
     * Eintragen und Nachzählen laufen unter einer Sperre der Datenbank (`GET_LOCK` je IP und Aktion, eine Abfrage mehr): auch
     * gleichzeitige Anfragen ergeben genau das Limit. Ausnahme sind die Aktionen in RATE_LIMIT_UNLOCKED_ACTIONS (API, Suche,
     * Anmeldung), die wie bisher zwei Abfragen kosten (Eintrag, Zählung; die Bestätigung schreibt nur, wenn sich IP oder Kennung
     * ändern). Auch dort kommen nie mehr als `$maxAttempts` gleichzeitige Anfragen durch; treffen viele genau an der Grenze
     * zusammen, können die gerade eingetragenen und gleich wieder zurückgenommenen Reservierungen abgelehnter Anfragen eine
     * weitere Anfrage mit ablehnen. Deshalb prüft dort eine Ablehnung einmal unter der Sperre nach (nur abgelehnte Anfragen
     * kosten die zusätzlichen Abfragen); danach ist das Ergebnis höchstens noch knapp zu streng, nie zu großzügig.
     *
     * @param  string $ip          Client-IP (aus getClientIp())
     * @param  string $action      Aktion-Bezeichner, z. B. 'login'
     * @param  int    $maxAttempts Maximale Versuche im Zeitfenster
     * @param  int    $timeWindow  Zeitfenster in Sekunden
     * @return bool   true = Versuch erlaubt, false = gesperrt
     */
    public static function checkDbRateLimit(
        string $ip,
        string $action,
        int $maxAttempts = 5,
        int $timeWindow = 300
    ): bool {
        $key = self::rateLimitIp($ip);
        $normalizedAction = self::normalizeRateLimitAction($action);
        $pendingKey = self::rateLimitKey('ip', $normalizedAction, $key);

        try {
            if (isset(self::$rateLimitPending[$pendingKey])) {
                // Eigene, noch unbestätigte Reservierung zählt mit: erlaubt bis einschließlich $maxAttempts.
                $allowed = self::countDbRateLimitByIp($key, $normalizedAction, $timeWindow) <= $maxAttempts;
            } elseif (isset(self::$rateLimitHeld[$pendingKey]) || !self::reservable($key, $normalizedAction)) {
                $allowed = self::countDbRateLimitByIp($key, $normalizedAction, $timeWindow) < $maxAttempts;
            } else {
                $reserve = static function () use ($key, $normalizedAction, $timeWindow, $maxAttempts, $pendingKey): bool {
                    try {
                        $id = self::insertRateLimitRow($key, $normalizedAction, '');
                    } catch (\Throwable) {
                        // Ohne Schreibrecht/Tabelle wie bisher nur zählen.
                        $id = null;
                    }
                    if ($id === null) {
                        return self::countDbRateLimitByIp($key, $normalizedAction, $timeWindow) < $maxAttempts;
                    }
                    if (self::countDbRateLimitByIp($key, $normalizedAction, $timeWindow) <= $maxAttempts) {
                        self::rememberPending($pendingKey, $id, $key, '');

                        return true;
                    }
                    self::deleteRateLimitRows([$id]);

                    return false;
                };
                if (in_array($normalizedAction, self::RATE_LIMIT_UNLOCKED_ACTIONS, true)) {
                    // Heißer Pfad (API, Suche, Anmeldung) ohne Sperre: keine zusätzliche Abfrage gegenüber früher. Nur eine
                    // Ablehnung prüft noch einmal unter der Sperre, weil gleichzeitige, gleich wieder zurückgenommene
                    // Reservierungen sonst an der Grenze alle Anfragen einer IP ablehnen könnten.
                    $allowed = $reserve() || self::withRateLimitLocks([$pendingKey], $reserve);
                } else {
                    $allowed = self::withRateLimitLocks([$pendingKey], $reserve);
                }
            }

            self::maybePruneRateLimitRows($timeWindow);

            return $allowed;
        } catch (\Throwable $e) {
            error_log('Security::checkDbRateLimit() Fehler (Fallback auf Session): ' . self::sanitizeDiagnosticText($e->getMessage()));
            // Fallback auf Session-basiertes Rate-Limiting wenn DB nicht verfügbar
            return self::checkRateLimit('db_rl_' . $action . '_' . $key, $maxAttempts, $timeWindow);
        }
    }

    /**
     * RACE-02: Prüft und zählt in einem Schritt („erst eintragen, dann nachzählen“). Erlaubt, solange mit dem eigenen Eintrag
     * höchstens `$maxAttempts` Einträge je IP (IPv6 je /64) und Aktion im Fenster liegen; ein abgelehnter Versuch nimmt seinen
     * Eintrag zurück und verlängert die Sperre damit nicht. Der Eintrag bleibt bei Erfolg stehen (gezählter Versuch).
     */
    public static function consumeDbRateLimit(string $ip, string $action, int $maxAttempts, int $timeWindow, string $username = ''): bool
    {
        $key = self::rateLimitIp($ip);
        $normalizedAction = self::normalizeRateLimitAction($action);

        try {
            if (!self::reservable($key, $normalizedAction)) {
                return self::countDbRateLimitByIp($key, $normalizedAction, $timeWindow) < $maxAttempts;
            }

            return self::withRateLimitLocks([self::rateLimitKey('ip', $normalizedAction, $key)], static function () use ($key, $normalizedAction, $username, $timeWindow, $maxAttempts): bool {
                $id = self::insertRateLimitRow($key, $normalizedAction, $username);
                if ($id === null) {
                    throw new \RuntimeException('Eintrag in login_attempts nicht möglich.');
                }
                if (self::countDbRateLimitByIp($key, $normalizedAction, $timeWindow) > $maxAttempts) {
                    self::deleteRateLimitRows([$id]);

                    return false;
                }
                self::rememberOwn($key, $normalizedAction, $username, $id);

                return true;
            });
        } catch (\Throwable $e) {
            error_log('Security::consumeDbRateLimit() Fehler (Fallback auf Session): ' . self::sanitizeDiagnosticText($e->getMessage()));

            return self::checkRateLimit('db_rl_' . $action . '_' . $key, $maxAttempts, $timeWindow);
        }
    }

    /**
     * RACE-02/RACE-04: wie consumeDbRateLimit(), aber je Kennung (Konto, Zieladresse), unabhängig von der IP. Die Zeile trägt die
     * Client-IP dieser Anfrage. Bei Datenbankfehlern erlaubt (wie countDbIdentifierAttempts()); leere Kennung: erlaubt.
     */
    public static function consumeDbIdentifierRateLimit(string $identifier, string $action, int $maxAttempts, int $timeWindow): bool
    {
        $identifier = self::normalizeRateLimitIdentifier($identifier);
        $normalizedAction = self::normalizeRateLimitAction($action);
        if ($identifier === '' || $normalizedAction === '') {
            return true;
        }

        try {
            $ip = self::rateLimitIp(self::getClientIp());

            return self::withRateLimitLocks([self::rateLimitKey('id', $normalizedAction, $identifier)], static function () use ($ip, $identifier, $normalizedAction, $timeWindow, $maxAttempts): bool {
                $id = self::insertRateLimitRow(filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0', $normalizedAction, $identifier);
                if ($id === null) {
                    return self::countDbIdentifierAttempts($identifier, $normalizedAction, $timeWindow) < $maxAttempts;
                }
                if (self::countDbIdentifierAttempts($identifier, $normalizedAction, $timeWindow) > $maxAttempts) {
                    self::deleteRateLimitRows([$id]);

                    return false;
                }

                return true;
            });
        } catch (\Throwable $e) {
            error_log('Security::consumeDbIdentifierRateLimit() Fehler: ' . self::sanitizeDiagnosticText($e->getMessage()));

            return true;
        }
    }

    /**
     * RACE-02 (Kommentare): ein gemeinsames Kontingent je IP (IPv6 je /64) oder Kennung (z. B. E-Mail-Adresse): gezählt werden alle
     * Einträge der Aktion, die zur IP oder zur Kennung passen. Atomar wie consumeDbRateLimit(). Ergänzt eine eigene Zählung des
     * Aufrufers; bei Datenbankfehlern deshalb erlaubt (wie countDbIdentifierAttempts()).
     */
    public static function consumeDbRateLimitEither(string $ip, string $identifier, string $action, int $maxAttempts, int $timeWindow): bool
    {
        $key = self::rateLimitIp($ip);
        $identifier = self::normalizeRateLimitIdentifier($identifier);
        $normalizedAction = self::normalizeRateLimitAction($action);
        if ($identifier === '') {
            return self::consumeDbRateLimit($ip, $action, $maxAttempts, $timeWindow);
        }

        try {
            $locks = [self::rateLimitKey('ip', $normalizedAction, $key), self::rateLimitKey('id', $normalizedAction, $identifier)];

            return self::withRateLimitLocks($locks, static function () use ($key, $identifier, $normalizedAction, $timeWindow, $maxAttempts): bool {
                $id = self::insertRateLimitRow(self::reservable($key, $normalizedAction) ? $key : '0.0.0.0', $normalizedAction, $identifier);
                if ($id === null) {
                    throw new \RuntimeException('Eintrag in login_attempts nicht möglich.');
                }
                $count = self::countRateLimitRows(
                    'action = ? AND attempted_at >= ? AND (ip_address = ? OR username = ?)',
                    [$normalizedAction, date('Y-m-d H:i:s', time() - $timeWindow), $key, $identifier]
                );
                if ($count > $maxAttempts) {
                    self::deleteRateLimitRows([$id]);

                    return false;
                }

                return true;
            });
        } catch (\Throwable $e) {
            error_log('Security::consumeDbRateLimitEither() Fehler: ' . self::sanitizeDiagnosticText($e->getMessage()));

            return true;
        }
    }

    /**
     * Zählt Einträge in `login_attempts` je Kennung (Konto, E-Mail-Adresse) und Aktion, unabhängig
     * von der IP – erfasst also auch verteilte Versuche gegen dasselbe Konto. 0 bei DB-Fehlern.
     */
    public static function countDbIdentifierAttempts(string $identifier, string $action, int $timeWindow): int
    {
        $identifier = self::normalizeRateLimitIdentifier($identifier);
        if ($identifier === '') {
            return 0;
        }

        try {
            return self::countRateLimitRows(
                'username = ? AND action = ? AND attempted_at >= ?',
                [$identifier, self::normalizeRateLimitAction($action), date('Y-m-d H:i:s', time() - $timeWindow)]
            );
        } catch (\Throwable $e) {
            error_log('Security::countDbIdentifierAttempts() Fehler: ' . self::sanitizeDiagnosticText($e->getMessage()));

            return 0;
        }
    }

    /**
     * Audit 4.3.6 (ACCESS-07): Kennung der Empfängeradresse für Versandgrenzen je Empfänger
     * (Bestellbestätigung, Eingangsbestätigung der Formulare, Newsletter-Bestätigung). Varianten, die dasselbe Postfach
     * erreichen, zählen gemeinsam: Groß-/Kleinschreibung, Anführungszeichen um den lokalen Teil („"opfer"@“, auch mit
     * Escapes), Subadressen („opfer+1@“) und bei gmail.com/googlemail.com Punkte im lokalen Teil. Versendet wird an die
     * Adresse wie eingegeben.
     */
    public static function mailboxIdentifier(string $email): string
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }
        $local = substr($email, 0, $at);
        $domain = rtrim(substr($email, $at + 1), '.');
        if (strlen($local) >= 2 && str_starts_with($local, '"') && str_ends_with($local, '"')) {
            $local = (string) preg_replace('/\\\\(.)/s', '$1', substr($local, 1, -1));
        }
        $plus = strpos($local, '+');
        if ($plus !== false && $plus > 0) {
            $local = substr($local, 0, $plus);
        }
        if ($domain === 'googlemail.com') {
            $domain = 'gmail.com';
        }
        if ($domain === 'gmail.com') {
            $local = str_replace('.', '', $local);
        }

        return $local . '@' . $domain;
    }

    /**
     * Rate-Limit je Kennung (siehe countDbIdentifierAttempts()); true = erlaubt.
     *
     * RACE-02: atomar wie checkDbRateLimit(): reserviert einen Eintrag (Kennung, Client-IP), den ein folgendes
     * recordDbRateLimitAttempt() derselben Anfrage mit derselben Aktion und Kennung bestätigt; sonst verfällt er am Ende der Anfrage.
     *
     * Ohne nutzbare Datenbank (Eintragen und Zählen scheitern) ist der Versuch erlaubt, wie countDbIdentifierAttempts(). Wer dann
     * strenger sein will (Passwort-Reset, erneuter Versand der Bestätigungsmail), übergibt `$onDbError` (z. B. eine Grenze in der
     * Sitzung über checkRateLimit()); dessen Ergebnis gilt dann.
     *
     * @param (\Closure(): bool)|null $onDbError
     */
    public static function checkDbIdentifierRateLimit(string $identifier, string $action, int $maxAttempts, int $timeWindow, ?\Closure $onDbError = null): bool
    {
        $identifier = self::normalizeRateLimitIdentifier($identifier);
        $normalizedAction = self::normalizeRateLimitAction($action);
        $pendingKey = self::rateLimitKey('id', $normalizedAction, $identifier);
        if ($identifier === '' || $normalizedAction === '') {
            return self::countDbIdentifierAttempts($identifier, $action, $timeWindow) < $maxAttempts;
        }
        if (isset(self::$rateLimitPending[$pendingKey])) {
            return self::countDbIdentifierAttempts($identifier, $normalizedAction, $timeWindow) <= $maxAttempts;
        }
        if (isset(self::$rateLimitHeld[$pendingKey])) {
            return self::countDbIdentifierAttempts($identifier, $normalizedAction, $timeWindow) < $maxAttempts;
        }

        return self::withRateLimitLocks([$pendingKey], static function () use ($identifier, $normalizedAction, $timeWindow, $maxAttempts, $pendingKey, $onDbError): bool {
            $ip = self::rateLimitIp(self::getClientIp());
            $rowIp = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
            try {
                $id = self::insertRateLimitRow($rowIp, $normalizedAction, $identifier);
            } catch (\Throwable) {
                $id = null;
            }
            if ($id === null) {
                if ($onDbError === null) {
                    return self::countDbIdentifierAttempts($identifier, $normalizedAction, $timeWindow) < $maxAttempts;
                }
                try {
                    return self::countRateLimitRows(
                        'username = ? AND action = ? AND attempted_at >= ?',
                        [$identifier, $normalizedAction, date('Y-m-d H:i:s', time() - $timeWindow)]
                    ) < $maxAttempts;
                } catch (\Throwable $e) {
                    error_log('Security::checkDbIdentifierRateLimit() Fehler (Ersatzgrenze des Aufrufers): ' . self::sanitizeDiagnosticText($e->getMessage()));

                    return (bool) $onDbError();
                }
            }
            if (self::countDbIdentifierAttempts($identifier, $normalizedAction, $timeWindow) <= $maxAttempts) {
                self::rememberPending($pendingKey, $id, $rowIp, $identifier);

                return true;
            }
            self::deleteRateLimitRows([$id]);

            return false;
        });
    }

    /**
     * Spaltenbreiten von `login_attempts` (action VARCHAR(30), username VARCHAR(60)).
     * Längere Werte ließen das INSERT im SQL-Strict-Mode scheitern – die betroffenen Limits
     * (Passwort-Reset je Konto und je Token) zählten dadurch nie.
     */
    public const RATE_LIMIT_ACTION_MAX_LENGTH = 30;
    /**
     * login_attempts.action-Werte für echte fehlgeschlagene Anmeldungen. Die Tabelle dient zugleich als
     * Rate-Limit-Speicher (Suche, API, Registrierung, Kontaktformular …) – Statistiken dürfen nur diese zählen.
     */
    public const FAILED_LOGIN_ACTIONS = ['login', 'mfa_verify'];
    public const RATE_LIMIT_IDENTIFIER_MAX_LENGTH = 60;

    public static function normalizeRateLimitAction(string $action): string
    {
        $action = preg_replace('/[^a-z0-9_.:-]/i', '_', trim($action)) ?? '';

        return substr($action, 0, self::RATE_LIMIT_ACTION_MAX_LENGTH);
    }

    public static function normalizeRateLimitIdentifier(string $identifier): string
    {
        $identifier = trim($identifier);
        if (strlen($identifier) <= self::RATE_LIMIT_IDENTIFIER_MAX_LENGTH) {
            return $identifier;
        }

        // Lange Kennungen (E-Mail-Adressen, Token-Hashes) eindeutig kürzen.
        return substr(hash('sha256', $identifier), 0, self::RATE_LIMIT_IDENTIFIER_MAX_LENGTH);
    }

    /**
     * Zählt einen Versuch. Hat diese Anfrage für IP und Aktion (bzw. Aktion und Kennung) eine offene Reservierung aus
     * checkDbRateLimit()/checkDbIdentifierRateLimit(), wird diese bestätigt (RACE-02) statt eine zweite Zeile zu schreiben.
     */
    public static function recordDbRateLimitAttempt(string $ip, string $action, string $username = ''): void
    {
        if (\CMS\Http\ReadOnlyMode::active()) {
            return;
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return;
        }

        $action = self::normalizeRateLimitAction($action);
        if ($action === '') {
            return;
        }
        $username = self::normalizeRateLimitIdentifier($username);
        $key = self::rateLimitIp($ip);
        $ipKey = self::rateLimitKey('ip', $action, $key);
        $idKey = $username !== '' ? self::rateLimitKey('id', $action, $username) : null;

        try {
            $pending = array_values(array_unique(array_filter([
                self::$rateLimitPending[$ipKey] ?? null,
                $idKey !== null ? (self::$rateLimitPending[$idKey] ?? null) : null,
            ], static fn (?int $id): bool => $id !== null)));
            unset(self::$rateLimitPending[$ipKey]);
            if ($idKey !== null) {
                unset(self::$rateLimitPending[$idKey]);
            }

            $id = null;
            if ($pending !== []) {
                $id = array_shift($pending);
                if ((self::$rateLimitPendingRows[$id] ?? '') !== $key . '|' . $username) {
                    $db = Database::instance();
                    $db->execute("UPDATE {$db->getPrefix()}login_attempts SET ip_address = ?, username = ? WHERE id = ?", [$key, $username, $id]);
                }
                foreach ([$id, ...$pending] as $done) {
                    unset(self::$rateLimitPendingRows[$done]);
                }
                self::deleteRateLimitRows($pending);
            } else {
                $id = self::insertRateLimitRow($key, $action, $username);
            }

            self::$rateLimitHeld[$ipKey] = true;
            if ($idKey !== null) {
                self::$rateLimitHeld[$idKey] = true;
            }
            if ($id !== null) {
                self::rememberOwn($key, $action, $username, $id);
            }
        } catch (\Throwable $e) {
            error_log('Security::recordDbRateLimitAttempt() Fehler: ' . self::sanitizeDiagnosticText($e->getMessage()));
        }
    }

    /**
     * Löscht Einträge in `login_attempts`, deren Aktion mit `$actionPrefix` beginnt und die älter als `$olderThanSeconds` sind
     * (`idx_action`). Für Request-Grenzen mit eigenem Präfix (Community: `community_`, stündlich), deren Zeilen sonst nur das
     * zufällige Aufräumen von checkDbRateLimit() erreicht. Ortszeit wie countDbIdentifierAttempts(). Leeres Präfix oder
     * Datenbankfehler: 0 (Fehler im Fehlerlog).
     */
    public static function pruneDbRateLimitAttempts(string $actionPrefix, int $olderThanSeconds): int
    {
        if ($actionPrefix === '') {
            return 0;
        }

        try {
            $db = Database::instance();

            return $db->execute(
                "DELETE FROM {$db->getPrefix()}login_attempts WHERE action LIKE ? AND attempted_at < ?",
                [addcslashes($actionPrefix, '%_\\') . '%', date('Y-m-d H:i:s', time() - max(0, $olderThanSeconds))]
            )->rowCount();
        } catch (\Throwable $e) {
            error_log('Security::pruneDbRateLimitAttempts() Fehler: ' . self::sanitizeDiagnosticText($e->getMessage()));

            return 0;
        }
    }

    /**
     * Nimmt den jüngsten eigenen Eintrag wieder zurück. Für Limits, die den Versuch vor der teuren Prüfung
     * zählen (damit parallele Anfragen einander sehen) und ihn bei Erfolg nicht als Fehlversuch behalten.
     * RACE-02: gelöscht wird die Zeile, die diese Anfrage selbst geschrieben hat (nicht die einer parallelen Anfrage mit
     * derselben IP); nur ohne eigene Zeile wie bisher die jüngste passende.
     */
    public static function releaseDbRateLimitAttempt(string $ip, string $action, string $username = ''): void
    {
        $key = self::rateLimitIp($ip);
        $action = self::normalizeRateLimitAction($action);
        $username = self::normalizeRateLimitIdentifier($username);
        $ownKey = $key . '|' . $action . '|' . $username;

        try {
            $db = Database::instance();
            $own = self::$rateLimitOwn[$ownKey] ?? [];
            if ($own !== []) {
                $id = array_pop($own);
                self::$rateLimitOwn[$ownKey] = $own;
                $db->execute("DELETE FROM {$db->getPrefix()}login_attempts WHERE id = ?", [$id]);
            } else {
                $db->execute(
                    "DELETE FROM {$db->getPrefix()}login_attempts WHERE ip_address = ? AND action = ? AND username = ? ORDER BY id DESC LIMIT 1",
                    [$key, $action, $username]
                );
            }
            if ($own === []) {
                unset(self::$rateLimitHeld[self::rateLimitKey('ip', $action, $key)]);
                if ($username !== '') {
                    unset(self::$rateLimitHeld[self::rateLimitKey('id', $action, $username)]);
                }
            }
        } catch (\Throwable $e) {
            error_log('Security::releaseDbRateLimitAttempt() Fehler: ' . self::sanitizeDiagnosticText($e->getMessage()));
        }
    }

    /**
     * Gibt die offenen Reservierungen dieser Anfrage frei (Prüfungen ohne anschließendes recordDbRateLimitAttempt()).
     * Läuft automatisch am Ende der Anfrage; lange laufende Prozesse (Worker, Tests) rufen es nach jedem Auftrag auf.
     */
    public static function releasePendingRateLimitReservations(): void
    {
        $ids = array_values(self::$rateLimitPending);
        self::$rateLimitPending = [];
        self::$rateLimitPendingRows = [];
        self::$rateLimitHeld = [];
        self::$rateLimitOwn = [];
        if ($ids !== []) {
            try {
                self::deleteRateLimitRows($ids);
            } catch (\Throwable $e) {
                error_log('Security::releasePendingRateLimitReservations() Fehler: ' . self::sanitizeDiagnosticText($e->getMessage()));
            }
        }
    }

    /**
     * Führt „eintragen, nachzählen“ unter benannten Sperren der Datenbank aus (`GET_LOCK`, je Schlüssel, höchstens
     * RATE_LIMIT_LOCK_WAIT Sekunden Wartezeit). Ohne Sperre wäre das Ergebnis weiter sicher (nie über dem Limit), parallele
     * Anfragen sähen aber ihre noch nicht entschiedenen Einträge gegenseitig und lehnten unter Last mehr ab als nötig. Mehrere
     * Sperren immer in sortierter Reihenfolge (keine Verklemmung). Ohne Sperrfunktion (andere Datenbank, Galera) läuft `$fn` ohne
     * Sperre. Genutzt von den consume…-Methoden und checkDbIdentifierRateLimit() (seltene Aktionen: Kommentare, Newsletter,
     * Captcha, E-Mail-Änderung) und von checkDbRateLimit() außer für RATE_LIMIT_UNLOCKED_ACTIONS.
     *
     * @param list<string> $keys
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    private static function withRateLimitLocks(array $keys, \Closure $fn): mixed
    {
        $db = Database::instance();
        $names = array_values(array_unique(array_map(
            static fn (string $key): string => 'cms_rl:' . substr(hash('sha256', $db->getPrefix() . '|' . $key), 0, 40),
            $keys
        )));
        sort($names);
        $held = [];
        foreach ($names as $name) {
            try {
                if ((int) $db->get_var('SELECT GET_LOCK(?, ' . self::RATE_LIMIT_LOCK_WAIT . ')', [$name]) === 1) {
                    $held[] = $name;
                }
            } catch (\Throwable) {
                break;
            }
        }
        self::$rateLimitLocks = $held;
        try {
            return $fn();
        } finally {
            // Normalfall: countRateLimitRows() hat die Sperren schon in der Zählabfrage freigegeben (keine eigene Abfrage).
            foreach (array_reverse(self::$rateLimitLocks) as $name) {
                try {
                    $db->get_var('SELECT RELEASE_LOCK(?)', [$name]);
                } catch (\Throwable) {
                }
            }
            self::$rateLimitLocks = [];
        }
    }

    /**
     * Zählt Einträge in `login_attempts` (`$where` mit Platzhaltern). Hält die Anfrage gerade Sperren aus withRateLimitLocks(),
     * gibt dieselbe Abfrage sie frei (`RELEASE_LOCK` als Zusatzspalte): Die Sperre umfasst damit genau „eintragen, nachzählen“
     * und kostet nur die eine Abfrage `GET_LOCK` mehr.
     *
     * @param list<scalar> $params
     */
    private static function countRateLimitRows(string $where, array $params): int
    {
        $db = Database::instance();
        $sql = "{$db->getPrefix()}login_attempts WHERE {$where}";
        $locks = self::$rateLimitLocks;
        if ($locks === []) {
            return (int) $db->get_var('SELECT COUNT(*) FROM ' . $sql, $params);
        }

        $columns = '';
        foreach (array_keys($locks) as $i) {
            $columns .= ', RELEASE_LOCK(?) AS released_' . $i;
        }
        $row = (array) ($db->get_row('SELECT COUNT(*) AS attempt_count' . $columns . ' FROM ' . $sql, [...$locks, ...$params]) ?? []);
        self::$rateLimitLocks = array_values(array_filter(
            $locks,
            static fn (int $i): bool => (int) ($row['released_' . $i] ?? 0) !== 1,
            ARRAY_FILTER_USE_KEY
        ));

        return (int) ($row['attempt_count'] ?? 0);
    }

    private static function rateLimitKey(string $scope, string $action, string $subject): string
    {
        return $scope . '|' . $action . '|' . $subject;
    }

    private static function reservable(string $key, string $action): bool
    {
        return $action !== '' && filter_var($key, FILTER_VALIDATE_IP) !== false;
    }

    /** Einträge einer IP (IPv6 je /64) und Aktion im Fenster, ohne etwas einzutragen. Bei Datenbankfehlern 0. */
    public static function countDbIpAttempts(string $ip, string $action, int $timeWindow): int
    {
        try {
            return self::countDbRateLimitByIp(self::rateLimitIp($ip), self::normalizeRateLimitAction($action), $timeWindow);
        } catch (\Throwable $e) {
            error_log('Security::countDbIpAttempts() Fehler: ' . self::sanitizeDiagnosticText($e->getMessage()));

            return 0;
        }
    }

    private static function countDbRateLimitByIp(string $key, string $action, int $timeWindow): int
    {
        return self::countRateLimitRows('ip_address = ? AND action = ? AND attempted_at >= ?', [$key, $action, date('Y-m-d H:i:s', time() - $timeWindow)]);
    }

    /** Schreibt eine Zeile und liefert ihre ID (null, wenn die Datenbank keine liefert). */
    private static function insertRateLimitRow(string $key, string $action, string $username): ?int
    {
        $db = Database::instance();
        $stmt = $db->prepare("INSERT INTO {$db->getPrefix()}login_attempts (username, ip_address, action, attempted_at) VALUES (?, ?, ?, NOW())");
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([self::normalizeRateLimitIdentifier($username), $key, $action]);
        $id = (int) $db->lastInsertId();

        return $id > 0 ? $id : null;
    }

    /** @param list<int> $ids */
    private static function deleteRateLimitRows(array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return;
        }
        $db = Database::instance();
        $db->execute(
            "DELETE FROM {$db->getPrefix()}login_attempts WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        );
    }

    private static function rememberPending(string $pendingKey, int $id, string $ip, string $username): void
    {
        self::$rateLimitPending[$pendingKey] = $id;
        self::$rateLimitPendingRows[$id] = $ip . '|' . $username;
        if (!self::$rateLimitShutdownRegistered) {
            self::$rateLimitShutdownRegistered = true;
            register_shutdown_function([self::class, 'releasePendingRateLimitReservations']);
        }
    }

    private static function rememberOwn(string $key, string $action, string $username, int $id): void
    {
        self::$rateLimitOwn[$key . '|' . $action . '|' . self::normalizeRateLimitIdentifier($username)][] = $id;
    }

    /** Gelegentlich alte Einträge bereinigen (1:20 Chance pro Prüfung). */
    private static function maybePruneRateLimitRows(int $timeWindow): void
    {
        if (random_int(1, 20) !== 1) {
            return;
        }
        $db = Database::instance();
        $cutoff = date('Y-m-d H:i:s', time() - max($timeWindow * 4, 86400));
        $del = $db->prepare("DELETE FROM {$db->getPrefix()}login_attempts WHERE attempted_at < ?");
        $del->execute([$cutoff]);
    }

    private static function buildRateLimitSessionKey(string $identifier): string
    {
        return 'rate_limit_' . hash('sha256', $identifier);
    }
    
    /**
     * Echte Client-IP (pro Request zwischengespeichert).
     *
     * Weiterleitungs-Header (X-Forwarded-For, Forwarded, X-Real-IP, CF-Connecting-IP …) werden nur
     * ausgewertet, wenn REMOTE_ADDR ein vertrauenswürdiger Proxy ist: `CMS_TRUSTED_PROXIES` bzw. die
     * Firewall-Einstellung „Proxy / CDN“, Standard `cloudflare`. Details und
     * Hoster-CDNs mit unbekannten Adressen: siehe Services\TrustedProxyService.
     */
    public static function getClientIp(): string
    {
        return Services\TrustedProxyService::clientIp();
    }
}
