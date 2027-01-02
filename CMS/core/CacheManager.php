<?php
/**
 * Cache Manager
 * 
 * Handles File-based caching and LiteSpeed integration
 * 
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

use CMS\Contracts\CacheInterface;

if (!defined('ABSPATH')) {
    exit;
}

class CacheManager implements CacheInterface
{
    private static ?self $instance = null;
    /** Release-Prüfung 4.1.0 (PERF, cache:0): Namensraum der eigenen APCu-Schlüssel, Grundlage für clear(). */
    private const APCU_PREFIX = '365cms:';
    private string $cacheDir;
    private bool $useLiteSpeed;

    /**
     * M-05: APCu vorhanden und aktiviert?
     * L1-Cache (In-Memory, sub-Millisekunde) vor File-Cache (L2).
     */
    private bool $useApcu;
    
    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function sanitizeDiagnosticText(string $value, int $maxLength = 500): string
    {
        $value = preg_replace('/([?&](?:token|csrf_token|nonce|key|secret|password|pass)=)[^&\s]+/i', '$1***', $value) ?? $value;
        $value = preg_replace('/\b(Bearer\s+)[A-Za-z0-9._~+\/-]+=*/i', '$1***', $value) ?? $value;
        $value = preg_replace('/(password|passwd|secret|token|credential|api[_-]?key)(\s*[=:]\s*)\S+/i', '$1$2***', $value) ?? $value;
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
    }
    
    private function __construct()
    {
        $this->cacheDir = ABSPATH . 'cache/';
        $this->useLiteSpeed = isset($_SERVER['SERVER_SOFTWARE']) && strpos($_SERVER['SERVER_SOFTWARE'], 'LiteSpeed') !== false;

        // M-05: APCu als L1-Cache aktivieren (schneller In-Memory-Layer)
        $this->useApcu = function_exists('apcu_fetch') &&
                         function_exists('apcu_store') &&
                         function_exists('apcu_delete') &&
                         function_exists('apcu_clear_cache') &&
                         ini_get('apc.enabled') &&
                         PHP_SAPI !== 'cli'; // APCu deaktiviert im CLI ohne apc.enable_cli

        if (!file_exists($this->cacheDir)) {
            // M-03: Race-Condition-sicher, kein @ – is_dir als zweite Prüfung
            if (!mkdir($this->cacheDir, 0755, true) && !is_dir($this->cacheDir)) {
                error_log('CacheManager: Cache-Verzeichnis konnte nicht erstellt werden: ' . $this->cacheDir);
            }
        }
    }

    /**
     * HMAC-Key aus Konfigurations-Konstante lesen
     */
    private function getHmacKey(): string
    {
        foreach (['NONCE_KEY', 'SECURE_AUTH_KEY', 'AUTH_KEY', 'JWT_SECRET'] as $constant) {
            if (!defined($constant)) {
                continue;
            }

            $value = trim((string) constant($constant));
            if ($value === '' || str_contains($value, 'REPLACE_VIA_INSTALLER')) {
                continue;
            }

            return $value;
        }

        return hash('sha256', ABSPATH . '|' . __FILE__ . '|' . PHP_VERSION);
    }

    /**
     * Get item from cache.
     * M-05: Liest zuerst aus APCu (L1), danach File-Cache (L2).
     *       Bei L2-Treffer wird L1 nachgefüllt (Read-Through).
     */
    public function get(string $key, mixed $default = null): mixed
    {
        // L1: APCu (In-Memory)
        if ($this->useApcu) {
            $success = false;
            $val = apcu_fetch($this->apcuKey($key), $success);
            if ($success) {
                return $val;
            }
        }

        // L2: File-Cache
        $file = $this->getCacheFile($key);
        if (!file_exists($file)) {
            return $default;
        }

        $raw = $this->readCacheFile($file);
        if ($raw === false) {
            return $default;
        }

        // Format: <hmac>:<base64-encoded-json>
        $sep = strpos($raw, ':');
        if ($sep === false) {
            // Altes Format (serialize) – Datei ungültig löschen
            if (file_exists($file)) { unlink($file); }
            return $default;
        }

        $storedHmac = substr($raw, 0, $sep);
        $payload    = base64_decode(substr($raw, $sep + 1), true);

        if ($payload === false) {
            $this->discard($file);
            return $default;
        }

        // HMAC-Integritätsprüfung (verhindert PHP Object Injection)
        $expectedHmac = hash_hmac('sha256', $payload, $this->getHmacKey());
        if (!hash_equals($expectedHmac, $storedHmac)) {
            $this->discard($file);
            error_log('CacheManager: HMAC-Fehlschlag für Cache-Schlüssel ' . $this->sanitizeDiagnosticText($key, 120) . ' – mögliche Manipulation!');
            return $default;
        }

        $data = Json::decodeArray($payload, []);
        if (!is_array($data) || !array_key_exists('v', $data) || !isset($data['e'])) {
            $this->discard($file);
            return $default;
        }

        // Ablaufzeit prüfen
        if ($data['e'] < time()) {
            $this->discard($file);
            return $default;
        }

        // M-05: Read-Through – L2-Treffer in L1 zurückschreiben (restliche TTL)
        if ($this->useApcu && !self::readOnly()) {
            $remainingTtl = $data['e'] - time();
            if ($remainingTtl > 0) {
                apcu_store($this->apcuKey($key), $data['v'], $remainingTtl);
            }
        }

        return $data['v'];
    }

    /** Darf diese Anfrage nur lesen? config.php braucht diese Klasse vor dem Autoloader; bis dahin ist die Sperre nie an. */
    private static function readOnly(): bool
    {
        return class_exists(Http\ReadOnlyMode::class, false) && Http\ReadOnlyMode::active();
    }

    /** Unbrauchbare oder abgelaufene Datei löschen; in einer Anfrage, die nur lesen darf, bleibt sie liegen. */
    private function discard(string $file): void
    {
        if (!self::readOnly() && file_exists($file)) {
            unlink($file);
        }
    }

    /**
     * Set item in cache.
     * M-05: Schreibt in APCu (L1) UND File-Cache (L2) gleichzeitig (Write-Through).
     *
     * Audit 4.3.6 (CORE-15): Beide Ebenen liefern denselben Wert. Gespeichert wird die JSON-Form (Objekte werden zu Arrays,
     * Gleitkommazahlen bleiben Gleitkommazahlen), auch in APCu. Lässt sich der Wert nicht als JSON darstellen, landet er auf
     * keiner Ebene (bisher nur in APCu). TTL 0 oder negativ löscht den Eintrag wie in PSR-16 (bisher: APCu unbegrenzt,
     * Datei sofort abgelaufen).
     */
    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        // 4.5.4 („Als Benutzer ansehen“): nichts ablegen, nichts löschen.
        if (self::readOnly()) {
            return false;
        }
        $ttl  = $ttl ?? 3600;
        if ($ttl <= 0) {
            $this->delete($key);

            return true;
        }

        $file = $this->getCacheFile($key);

        try {
            $payload = json_encode(['v' => $value, 'e' => time() + $ttl], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $e) {
            error_log('CacheManager::set() JSON error: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            // Kein veralteter Eintrag unter dem Schlüssel stehen lassen.
            $this->delete($key);

            return false;
        }

        // L1: APCu (dieselbe Form wie die Datei, siehe get())
        if ($this->useApcu) {
            $normalized = Json::decodeArray($payload, []);
            apcu_store($this->apcuKey($key), $normalized['v'] ?? null, $ttl);
        }

        // L2: File-Cache (JSON + HMAC)
        $hmac = hash_hmac('sha256', $payload, $this->getHmacKey());

        return $this->writeCacheFile($file, $hmac . ':' . base64_encode($payload));
    }

    /**
     * Delete item from cache.
     * M-05: Entfernt aus APCu (L1) und File-Cache (L2).
     */
    public function delete(string $key): bool
    {
        if (self::readOnly()) {
            return false;
        }
        // L1: APCu
        if ($this->useApcu) {
            apcu_delete($this->apcuKey($key));
        }

        // L2: File-Cache
        $file = $this->getCacheFile($key);
        if (file_exists($file)) {
            return unlink($file); // M-03: kein @, file_exists geprüft
        }
        return true;
    }

    /**
     * Prüft ob ein gültiger Cache-Eintrag existiert (CacheInterface::has)
     */
    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * Flush entire cache (Alias: clear() für CacheInterface)
     */
    public function flush(): bool
    {
        return $this->clear();
    }

    /**
     * Leert den gesamten Cache (L1 APCu + L2 File).
     * M-05: APCu wird ebenfalls vollständig geleert.
     */
    public function clear(): bool
    {
        if (self::readOnly()) {
            return false;
        }
        // L1: APCu löschen
        // Release-Prüfung 4.1.0 (PERF, cache:0): nur der eigene Namensraum 365cms:, nicht der ganze APCu-Pool.
        if ($this->useApcu) {
            $this->clearApcuNamespace();
        }

        // L2: File-Cache löschen
        // Release-Prüfung 4.1.0 (PERF, cache:0): nur eigene Einträge (<sha512>.cache). Schema-, Plattform- und
        // Laufzeit-Flags, Sperrdateien und session_gc_lifetime.cache bleiben erhalten, sonst läuft beim nächsten
        // Request der komplette Schema-Abgleich erneut (ohne Sperre, bei jedem parallelen Request).
        $success = true;
        foreach ($this->ownCacheFiles() as $file) {
            if (!unlink($file)) { // M-03: kein @, is_file vorher geprüft
                $success = false;
            }
        }

        // LiteSpeed Purge
        if ($this->useLiteSpeed) {
            header('X-LiteSpeed-Purge: *');
        }

        // Release-Prüfung 4.1.0 (PERF, cache:1): Inhaltsänderung, also neue ETags/Last-Modified für alle Seiten.
        self::bumpSiteContentVersion();

        return $success;
    }

    // ── CacheInterface: Batch-Methoden ────────────────────────────────────────

    /**
     * Liest mehrere Werte in einem Aufruf (CacheInterface::getMultiple)
     *
     * @param  string[] $keys
     * @return array<string, mixed>
     */
    public function getMultiple(array $keys, mixed $default = null): array
    {
        $result = [];
        foreach ($keys as $key) {
            $val = $this->get($key);
            $result[$key] = ($val !== null) ? $val : $default;
        }
        return $result;
    }

    /**
     * Speichert mehrere Werte (CacheInterface::setMultiple)
     *
     * @param  array<string, mixed> $values
     */
    public function setMultiple(array $values, ?int $ttl = null): bool
    {
        $success = true;
        foreach ($values as $key => $value) {
            $success = $this->set((string) $key, $value, $ttl) && $success;
        }
        return $success;
    }

    /**
     * Löscht mehrere Einträge (CacheInterface::deleteMultiple)
     *
     * @param  string[] $keys
     */
    public function deleteMultiple(array $keys): bool
    {
        $success = true;
        foreach ($keys as $key) {
            $success = $this->delete($key) && $success;
        }
        return $success;
    }
    
    /**
     * Clear ALL caches (OPcache, APCu, File-Cache, Realpath, etc.)
     * 
     * @return array Status-Report mit Details zu jedem Cache-Typ
     */
    public function clearAll(): array
    {
        $report = [
            'file_cache' => false,
            'opcache' => false,
            'apcu' => false,
            'realpath_cache' => false,
            'stat_cache' => false,
            'litespeed' => false,
            'details' => []
        ];
        if (self::readOnly()) {
            return $report;
        }
        
        // 1. File-based Cache
        try {
            // Release-Prüfung 4.1.0 (PERF, cache:0): wie clear() nur eigene Cache-Dateien, keine Flags oder Sperren.
            $count = 0;
            foreach ($this->ownCacheFiles() as $file) {
                if (unlink($file)) {
                    $count++;
                }
            }
            $report['file_cache'] = true;
            $report['details']['file_cache'] = "$count Dateien gelöscht";
        } catch (\Exception $e) {
            $report['details']['file_cache'] = 'Fehler: ' . $e->getMessage();
        }
        
        // 2. OPcache (Bytecode-Cache)
        if (function_exists('opcache_reset')) {
            try {
                opcache_reset();
                $report['opcache'] = true;
                $report['details']['opcache'] = 'Erfolgreich geleert';
            } catch (\Exception $e) {
                $report['details']['opcache'] = 'Fehler: ' . $e->getMessage();
            }
        } else {
            $report['details']['opcache'] = 'Nicht installiert oder deaktiviert';
        }
        
        // 3. APCu (User-Cache)
        if (function_exists('apcu_clear_cache')) {
            try {
                // Release-Prüfung 4.1.0 (PERF, cache:0): nur CMS-Schlüssel, Einträge anderer Anwendungen im Pool bleiben.
                $this->clearApcuNamespace();
                $report['apcu'] = true;
                $report['details']['apcu'] = 'Erfolgreich geleert';
            } catch (\Exception $e) {
                $report['details']['apcu'] = 'Fehler: ' . $e->getMessage();
            }
        } else {
            $report['details']['apcu'] = 'Nicht installiert oder deaktiviert';
        }
        
        // 4. Realpath Cache (PHP Pfad-Cache)
        if (function_exists('clearstatcache')) {
            clearstatcache(true); // true = auch Realpath-Cache leeren
            $report['realpath_cache'] = true;
            $report['details']['realpath_cache'] = 'Erfolgreich geleert';
        }
        
        // 5. Stat Cache (Datei-Status-Cache)
        clearstatcache();
        $report['stat_cache'] = true;
        $report['details']['stat_cache'] = 'Erfolgreich geleert';
        
        // Release-Prüfung 4.1.0 (PERF, cache:1): wie clear(), öffentliche Seiten bekommen neue Validatoren.
        self::bumpSiteContentVersion();

        // 6. LiteSpeed Cache
        if ($this->useLiteSpeed) {
            header('X-LiteSpeed-Purge: *');
            $report['litespeed'] = true;
            $report['details']['litespeed'] = 'Purge-Header gesendet';
        } else {
            $report['details']['litespeed'] = 'Nicht verfügbar (kein LiteSpeed)';
        }
        
        return $report;
    }
    
    /**
     * Cache-Status abrufen
     * 
     * @return array Informationen über alle Cache-Typen
     */
    public function getStatus(): array
    {
        $status = [
            'file_cache' => [
                'enabled' => true,
                'directory' => $this->cacheDir,
                'writable' => is_writable($this->cacheDir),
                'files' => count(glob($this->cacheDir . '*.cache') ?: []),
                'size' => $this->getCacheDirSize()
            ],
            'opcache' => [
                'enabled' => function_exists('opcache_get_status') && opcache_get_status(false) !== false,
                'status' => function_exists('opcache_get_status') ? opcache_get_status(false) : null
            ],
            'apcu' => [
                'enabled' => function_exists('apcu_cache_info') && function_exists('apcu_enabled') && apcu_enabled(),
                'info' => (function_exists('apcu_cache_info') && function_exists('apcu_enabled') && apcu_enabled()) ? @apcu_cache_info(true) : null
            ],
            'litespeed' => [
                'enabled' => $this->useLiteSpeed,
                'server' => $_SERVER['SERVER_SOFTWARE'] ?? 'Unknown'
            ]
        ];
        
        return $status;
    }
    
    /**
     * Berechne Größe des Cache-Verzeichnisses
     */
    private function getCacheDirSize(): string
    {
        $bytes = 0;
        $files = glob($this->cacheDir . '*') ?: [];
        foreach ($files as $file) {
            if (is_file($file)) {
                $size = filesize($file);
                $bytes += $size === false ? 0 : $size;
            }
        }
        
        // Formatieren (B, KB, MB, GB)
        $units = ['B', 'KB', 'MB', 'GB'];
        $power = $bytes > 0 ? floor(log($bytes, 1024)) : 0;
        return round($bytes / pow(1024, $power), 2) . ' ' . $units[$power];
    }

    /**
     * Set LiteSpeed Cache Control Header
     */
    public function setCacheHeaders(int $ttl = 300, bool $private = false): void
    {
        if ($this->useLiteSpeed) {
            $type = $private ? 'private' : 'public';
            header("X-LiteSpeed-Cache-Control: {$type}, max-age={$ttl}");
        } else {
            // Fallback for standard browsers/proxies
            $ts = gmdate("D, d M Y H:i:s", time() + $ttl) . " GMT";
            header("Expires: $ts");
            header("Pragma: cache");
            header("Cache-Control: max-age=$ttl");
        }
    }

    /**
     * Sendet zentrale Response-Header für öffentliche und private Antworten.
     */
    public function sendResponseHeaders(string $profile = 'public', int $ttl = 300): void
    {
        if (headers_sent()) {
            return;
        }

        $this->applyResponseHeaders($this->buildResponseHeaders($profile, $ttl));
    }

    /**
     * @return array<string, string|array<int, string>|false|null> false = Header entfernen, null = nicht setzen
     */
    private function buildResponseHeaders(string $profile = 'public', int $ttl = 300): array
    {
        if (self::readOnly()) {
            $profile = 'private';
        }
        if ($profile === 'private') {
            return [
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
                'Expires' => '0',
                'Surrogate-Control' => 'no-store',
                'Vary' => ['Accept-Encoding', 'Cookie'],
                'X-LiteSpeed-Cache-Control' => $this->useLiteSpeed ? 'no-cache, no-store' : null,
            ];
        }

        if ($profile === 'public_no_cache') {
            return [
                'Cache-Control' => 'public, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
                'Expires' => '0',
                'Surrogate-Control' => 'no-store',
                'Vary' => ['Accept-Encoding'],
                'X-LiteSpeed-Cache-Control' => $this->useLiteSpeed ? 'no-cache' : null,
            ];
        }

        $ttl = max(60, $ttl);
        $expires = gmdate('D, d M Y H:i:s', time() + $ttl) . ' GMT';

        return [
            'Cache-Control' => 'public, max-age=' . $ttl . ', s-maxage=' . $ttl . ', stale-while-revalidate=60, stale-if-error=300',
            // Audit 4.3.6 (PERF-11): config.php setzt zuerst das private Profil mit „Pragma: no-cache“. Neben „public“
            // werten manche Proxys und CDNs das als nicht cachebar; das öffentliche Profil entfernt es deshalb.
            'Pragma' => false,
            'Expires' => $expires,
            'Surrogate-Control' => 'max-age=' . $ttl . ', stale-while-revalidate=60, stale-if-error=300',
            'Vary' => ['Accept-Encoding', 'Cookie'],
            'X-LiteSpeed-Cache-Control' => $this->useLiteSpeed ? 'public, max-age=' . $ttl : null,
        ];
    }

    /**
     * @param array<string, string|array<int, string>|false|null> $headers
     */
    private function applyResponseHeaders(array $headers): void
    {
        foreach ($headers as $name => $value) {
            if ($value === null) {
                continue;
            }

            if ($value === false) {
                header_remove($name);
                continue;
            }

            if ($name === 'Vary' && is_array($value)) {
                $this->appendTokenHeader($name, $value);
                continue;
            }

            if (is_string($value) && $value !== '') {
                header($name . ': ' . $value);
            }
        }
    }

    /**
     * @param array<int, string> $tokens
     */
    private function appendTokenHeader(string $name, array $tokens): void
    {
        $merged = $this->mergeHeaderTokenList(
            $this->getCurrentHeaderValues($name),
            $tokens
        );

        if ($merged === []) {
            return;
        }

        header_remove($name);
        header($name . ': ' . implode(', ', $merged));
    }

    /**
     * @return array<int, string>
     */
    private function getCurrentHeaderValues(string $name): array
    {
        $values = [];

        foreach (headers_list() as $headerLine) {
            if (stripos($headerLine, $name . ':') !== 0) {
                continue;
            }

            $rawValue = trim(substr($headerLine, strlen($name) + 1));
            if ($rawValue === '') {
                continue;
            }

            foreach (explode(',', $rawValue) as $token) {
                $token = trim($token);
                if ($token !== '') {
                    $values[] = $token;
                }
            }
        }

        return $values;
    }

    /**
     * @param array<int, string> ...$lists
     * @return array<int, string>
     */
    private function mergeHeaderTokenList(array ...$lists): array
    {
        $merged = [];
        $seen = [];

        foreach ($lists as $list) {
            foreach ($list as $token) {
                $normalized = strtolower(trim($token));
                if ($normalized === '' || isset($seen[$normalized])) {
                    continue;
                }

                $seen[$normalized] = true;
                $merged[] = trim($token);
            }
        }

        return $merged;
    }

    /**
     * Sendet ETag-/Last-Modified-Header für öffentliche Ressourcen und
     * beantwortet bedingte GET-/HEAD-Requests bei unverändertem Stand mit 304.
     *
     * @return bool true = Response kann normal weiterlaufen, false = 304 gesendet
     */
    public function sendConditionalHeaders(string $resourceKey, int|string|null $lastModified): bool
    {
        if (headers_sent() || self::readOnly()) {
            return true;
        }

        $timestamp = $this->normalizeLastModifiedTimestamp($lastModified);
        if ($timestamp === null) {
            return true;
        }

        $etag = '"' . substr(hash('sha512', $resourceKey . '|' . $timestamp), 0, 48) . '"';
        $lastModifiedHeader = gmdate('D, d M Y H:i:s', $timestamp) . ' GMT';

        header('ETag: ' . $etag);
        header('Last-Modified: ' . $lastModifiedHeader);

        $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        // Release-Prüfung 4.1.0 (PERF, cache:6): Listen, W/ und die Endung -gzip/-br von mod_deflate/mod_brotli
        // erkennen. Liegt If-None-Match vor, entscheidet allein das ETag (RFC 9110, 13.1.3): sonst lieferte ein
        // passendes If-Modified-Since trotz geändertem ETag (z. B. neue CMS-Version) weiter 304.
        if ($ifNoneMatch !== '') {
            if (self::etagMatches($ifNoneMatch, $etag)) {
                $this->sendNotModified();
                return false;
            }

            return true;
        }

        $ifModifiedSince = trim((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
        if ($ifModifiedSince !== '') {
            $ifModifiedSinceTs = strtotime($ifModifiedSince);
            if ($ifModifiedSinceTs !== false && $ifModifiedSinceTs >= $timestamp) {
                $this->sendNotModified();
                return false;
            }
        }

        return true;
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:6): Prüft einen If-None-Match-Header gegen ein starkes ETag.
     * Akzeptiert "*", kommagetrennte Listen, schwache Validatoren (W/) und die Endungen, die mod_deflate
     * und mod_brotli beim Komprimieren an das ETag hängen ("<etag>-gzip", "-br", "-deflate").
     */
    public static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        $normalize = static function (string $value): string {
            $value = trim($value);
            if (str_starts_with($value, 'W/')) {
                $value = substr($value, 2);
            }

            return (string) preg_replace('/-(?:gzip|br|deflate|zstd)"$/', '"', $value);
        };

        $expected = $normalize($etag);
        if ($expected === '' || $expected === '""') {
            return false;
        }

        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*') {
                return true;
            }
            if ($candidate !== '' && hash_equals($expected, $normalize($candidate))) {
                return true;
            }
        }

        return false;
    }

    /** Release-Prüfung 4.1.0 (PERF, cache:1): Option mit dem Zeitpunkt der letzten seitenweiten Änderung. */
    public const SITE_CONTENT_VERSION_OPTION = 'site_content_version';

    private static int $siteContentVersionBumpedAt = 0;

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:1): Unix-Zeit der letzten Änderung, die jede öffentliche Seite betreffen
     * kann (Einstellungen, Menüs, Theme, Plugins, wiederverwendbare Blöcke, Inhalte in Listen). Fließt in ETag und
     * Last-Modified der Seiten ein, damit nach solchen Änderungen kein 304 mit altem Rahmen ausgeliefert wird.
     * Gelesen über den OptionStore (Autoload-Option, keine zusätzliche Abfrage).
     */
    public static function siteContentVersion(): int
    {
        try {
            $value = Services\OptionStore::getInstance()->get(self::SITE_CONTENT_VERSION_OPTION, '0');
        } catch (\Throwable) {
            return 0;
        }

        return max(0, (int) $value);
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:1): Setzt die seitenweite Inhaltsversion auf jetzt (höchstens einmal
     * je Sekunde und Request). Aufrufer: clear()/clearAll() nach Inhaltsänderungen und Bootstrap nach
     * schreibenden Admin-Anfragen. Eine zweite Änderung in derselben Sekunde zählt um eins weiter (4.6.1): Mit gleicher
     * Version bekäme ein Browser für einen eben gesperrten Inhalt weiter 304 und behielte den alten Text.
     */
    public static function bumpSiteContentVersion(): void
    {
        if (self::readOnly()) {
            return;
        }
        $now = time();
        if (self::$siteContentVersionBumpedAt === $now) {
            return;
        }
        self::$siteContentVersionBumpedAt = $now;

        try {
            if (!class_exists(Database::class)) {
                return;
            }
            $db = Database::instance();
            $value = (string) $now;
            $db->execute(
                "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 1)
                 ON DUPLICATE KEY UPDATE option_value = IF(CAST(option_value AS UNSIGNED) < ?, ?, CAST(option_value AS UNSIGNED) + 1)",
                [self::SITE_CONTENT_VERSION_OPTION, $value, $now, $value]
            );
        } catch (\Throwable) {
            // Ohne Datenbank (Installer, CLI-Wartung) bleibt die Version unverändert.
        }
    }

    /**
     * 304-Antworten dürfen keine neue CSP mitsenden: Browser übernehmen Header aus
     * dem 304 in die gecachte Antwort, deren Inline-Nonces dann nicht mehr passen würden.
     */
    private function sendNotModified(): void
    {
        http_response_code(304);
        header_remove('Content-Security-Policy');
        header_remove('Content-Security-Policy-Report-Only');
    }

    private function normalizeLastModifiedTimestamp(int|string|null $lastModified): ?int
    {
        if (is_int($lastModified)) {
            return $lastModified > 0 ? $lastModified : null;
        }

        if (!is_string($lastModified) || trim($lastModified) === '') {
            return null;
        }

        $timestamp = strtotime($lastModified);
        return $timestamp !== false && $timestamp > 0 ? $timestamp : null;
    }

    /**
     * Liest eine Cache-Datei ohne Warnung, falls sie zwischen file_exists() und dem Lesen
     * von einem parallelen Request (TTL-Ablauf, flush, GC) gelöscht wurde.
     */
    private function readCacheFile(string $file): string|false
    {
        set_error_handler(static fn (): bool => true);
        try {
            return file_get_contents($file);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Audit 4.2.0 (AP-12.4): schreibt eine Cache-Datei atomar (temporäre Datei im selben Verzeichnis, dann `rename()`).
     * `file_put_contents(LOCK_EX)` kürzt die Datei vor dem Schreiben; get() liest ohne Sperre und sah dabei leere oder halbe
     * Einträge, verwarf sie als Manipulation (HMAC-Alarm im Fehlerlog) und löschte sie. Unter parallelen Anfragen kam so ein
     * gerade geschriebener Eintrag kaum zur Geltung. Mit `rename()` sieht ein Leser immer den alten oder den neuen Eintrag.
     */
    private function writeCacheFile(string $file, string $contents): bool
    {
        try {
            $temp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        } catch (\Throwable) {
            return false;
        }

        set_error_handler(static fn (): bool => true);
        try {
            if (file_put_contents($temp, $contents) !== strlen($contents) || !rename($temp, $file)) {
                if (is_file($temp)) {
                    unlink($temp);
                }

                return false;
            }

            return true;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:0): Dateien, die dieser Cache selbst schreibt (getCacheFile()).
     * Alles andere im Verzeichnis cache/ (db_*.flag, platform_ok_*.flag, theme_scan_*.ok, .update.lock,
     * opcache-warmup.*, session_gc_lifetime.cache, pdf-render-*.lock, Unterordner) gehört anderen Diensten.
     *
     * @return list<string>
     */
    private function ownCacheFiles(): array
    {
        $files = [];
        foreach (glob($this->cacheDir . '*.cache') ?: [] as $file) {
            if (self::isOwnCacheFileName(basename($file)) && is_file($file) && !is_link($file)) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * Löscht eigene Cache-Dateien, deren Laufzeit seit mindestens `$graceSeconds` vorbei ist (4.4.0, Aufbewahrung). Bisher
     * verschwand eine abgelaufene Datei erst, wenn jemand denselben Schlüssel las. Unlesbare Dateien bleiben.
     *
     * @return int gelöschte Dateien, mit `$dryRun` die Anzahl der fälligen
     */
    public function pruneExpired(int $graceSeconds = 0, bool $dryRun = false): int
    {
        if (self::readOnly()) {
            return 0;
        }
        $limit = time() - max(0, $graceSeconds);
        $count = 0;
        foreach ($this->ownCacheFiles() as $file) {
            // Seit der Frist geschrieben: kann nicht so lange abgelaufen sein.
            if ((int) @filemtime($file) > $limit) {
                continue;
            }
            // set() hängt die Ablaufzeit an das Ende der Nutzlast; dafür genügen die letzten Bytes (Base64, Vierergruppen).
            $size = (int) @filesize($file);
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }
            fseek($handle, max(0, $size - 64));
            $tail = (string) fread($handle, 64);
            fclose($handle);
            // Bei sehr kleinen Einträgen reicht das Ende bis in die Prüfsumme vor dem Doppelpunkt.
            $tail = base64_decode(substr($tail, (int) strpos(':' . $tail, ':', 1)), true);
            if (!is_string($tail) || preg_match('/"e":(\d+)\}$/D', $tail, $match) !== 1 || (int) $match[1] > $limit) {
                continue;
            }
            if ($dryRun || @unlink($file)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:0): true nur für Dateinamen aus getCacheFile() (128 Hex-Zeichen + .cache).
     */
    public static function isOwnCacheFileName(string $basename): bool
    {
        return preg_match('/^[0-9a-f]{128}\.cache$/D', $basename) === 1;
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:0): löscht nur die Schlüssel mit Präfix 365cms: (siehe apcuKey()).
     * Ohne APCUIterator (sehr alte APCu-Versionen) bleibt es beim bisherigen vollständigen Leeren.
     */
    private function clearApcuNamespace(): void
    {
        if (class_exists('APCUIterator') && function_exists('apcu_delete')) {
            apcu_delete(new \APCUIterator('/^' . preg_quote(self::APCU_PREFIX, '/') . '/', defined('APC_ITER_KEY') ? APC_ITER_KEY : 2));
            return;
        }

        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
    }

    private function getCacheFile(string $key): string
    {
        return $this->cacheDir . hash('sha512', $key) . '.cache';
    }

    /**
     * M-05: Erzeugt einen präfixierten APCu-Schlüssel um Namespace-Konflikte
     * mit anderen Anwendungen auf demselben Server zu vermeiden.
     */
    private function apcuKey(string $key): string
    {
        return self::APCU_PREFIX . hash('sha256', $key);
    }
}
