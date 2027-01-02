<?php
declare(strict_types=1);

namespace CMS\Http;

if (!defined('ABSPATH')) {
    exit;
}

final class Client
{
    private static ?self $instance = null;
    /**
     * Release-Prüfung 4.1.0 (PERF, blocking:2): DNS-Auflösungen je Host für den laufenden Prozess merken. Die
     * Vorabauflösung liegt außerhalb der cURL-Timeouts und lief sonst mehrfach je Anfrage für denselben Host.
     * Die kurze Gültigkeit hält lang laufende CLI-Prozesse (Cron, Queue) aktuell.
     *
     * @var array<string, array{ips: list<string>, at: int}>
     */
    private static array $resolvedHostCache = [];
    private const RESOLVED_HOST_CACHE_TTL = 60;
    private const RESOLVED_HOST_CACHE_LIMIT = 64;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    /**
     * @param array{
     *   userAgent?: string,
     *   headers?: string[],
     *   body?: string,
     *   timeout?: int,
     *   connectTimeout?: int,
     *   maxBytes?: int,
     *   allowedContentTypes?: string[],
    *   allowPrivateHosts?: bool,
    *   allowedPrivateHosts?: string[],
    *   allowUnresolvedHosts?: bool
     * } $options
     * @return array{success: bool, status: int, body: string, headers: array<string,string>, contentType: string, error?: string}
     */
    public function get(string $url, array $options = []): array
    {
        return $this->request('GET', $url, $options);
    }

    /**
     * @param array{
     *   userAgent?: string,
     *   headers?: string[],
     *   body?: string,
     *   timeout?: int,
     *   connectTimeout?: int,
     *   maxBytes?: int,
     *   allowedContentTypes?: string[],
    *   allowPrivateHosts?: bool,
    *   allowedPrivateHosts?: string[],
    *   allowUnresolvedHosts?: bool
     * } $options
     * @return array{success: bool, status: int, body: string, headers: array<string,string>, contentType: string, error?: string}
     */
    public function post(string $url, string $body = '', array $options = []): array
    {
        $options['body'] = $body;

        return $this->request('POST', $url, $options);
    }

    /**
     * @param array<string, scalar|null> $formData
     * @param array{
     *   userAgent?: string,
     *   headers?: string[],
     *   timeout?: int,
     *   connectTimeout?: int,
     *   maxBytes?: int,
     *   allowedContentTypes?: string[],
    *   allowPrivateHosts?: bool,
    *   allowedPrivateHosts?: string[],
    *   allowUnresolvedHosts?: bool
     * } $options
     * @return array{success: bool, status: int, body: string, headers: array<string,string>, contentType: string, error?: string}
     */
    public function postForm(string $url, array $formData, array $options = []): array
    {
        $headers = (array) ($options['headers'] ?? []);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $options['headers'] = $headers;
        $options['body'] = http_build_query($formData, '', '&', PHP_QUERY_RFC3986);

        return $this->request('POST', $url, $options);
    }

    /**
     * @param array{
     *   userAgent?: string,
     *   headers?: string[],
     *   body?: string,
     *   timeout?: int,
     *   connectTimeout?: int,
     *   maxBytes?: int,
     *   allowedContentTypes?: string[],
    *   allowPrivateHosts?: bool,
    *   allowedPrivateHosts?: string[],
    *   allowUnresolvedHosts?: bool
     * } $options
     * @return array{success: bool, status: int, body: string, headers: array<string,string>, contentType: string, error?: string}
     */
    public function put(string $url, string $body = '', array $options = []): array
    {
        $options['body'] = $body;

        return $this->request('PUT', $url, $options);
    }

    /**
     * @param array{
     *   userAgent?: string,
     *   headers?: string[],
     *   body?: string,
     *   timeout?: int,
     *   connectTimeout?: int,
     *   maxBytes?: int,
     *   allowedContentTypes?: string[],
    *   allowPrivateHosts?: bool,
    *   allowUnresolvedHosts?: bool
     * } $options
     * @return array{success: bool, status: int, body: string, headers: array<string,string>, contentType: string, error?: string}
     */
    /**
     * DELETE mit denselben Schutzmechanismen (seit 4.1.0, Offsite-Backups).
     */
    public function delete(string $url, array $options = []): array
    {
        return $this->request('DELETE', $url, $options);
    }

    /**
     * HEAD: nur Status und Header, kein Body (seit 4.1.0, Offsite-Backups).
     */
    public function head(string $url, array $options = []): array
    {
        return $this->request('HEAD', $url, $options);
    }

    private function request(string $method, string $url, array $options = []): array
    {
        // „Als Benutzer ansehen“ (4.5.4): Auch ein Abruf kann beim Empfänger etwas auslösen.
        if (\CMS\Http\ReadOnlyMode::active()) {
            return $this->failure('In dieser Anfrage gehen keine Verbindungen nach außen.');
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return $this->failure('Ungültige URL.');
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return $this->failure('Nur HTTP- und HTTPS-URLs sind erlaubt.');
        }

        if ((string) parse_url($url, PHP_URL_USER) !== '' || (string) parse_url($url, PHP_URL_PASS) !== '') {
            return $this->failure('URLs mit eingebetteten Zugangsdaten sind nicht erlaubt.');
        }

        $port = parse_url($url, PHP_URL_PORT);
        if ($port !== null && ((int) $port < 1 || (int) $port > 65535)) {
            return $this->failure('URL-Port ist ungültig.');
        }

        $allowedPrivateHosts = $this->normalizeAllowedPrivateHosts((array) ($options['allowedPrivateHosts'] ?? []));
        $allowPrivateHosts = (bool) ($options['allowPrivateHosts'] ?? false)
            || $this->isExplicitlyAllowedPrivateHost($url, $allowedPrivateHosts);
        $pinnedIp = '';

        if (!$allowPrivateHosts) {
            $pinnedIp = $this->resolveSafeExternalIp($url, $blockReason);
            if ($pinnedIp === '') {
                // Nicht auflösbare Hosts (DNS-/Netzwerkproblem) nicht als SSRF-Angriff melden – das führt Admins in die Irre.
                return $this->failure($blockReason === 'dns'
                    ? 'Host konnte nicht aufgelöst werden (DNS) – Internetverbindung bzw. DNS des Servers prüfen.'
                    : 'URL wurde durch den SSRF-Schutz blockiert.');
            }
        }

        if (!extension_loaded('curl')) {
            return $this->failure('cURL ist nicht verfügbar.');
        }

        if ($pinnedIp !== '' && !defined('CURLOPT_RESOLVE')) {
            return $this->failure('Der HTTP-Transport unterstützt keine sichere DNS-Pinnung.');
        }

        $responseHeaders = [];
        $body = '';
        $maxBytes = max(0, (int) ($options['maxBytes'] ?? 0));
        $curlHeaders = $this->buildRequestHeaders(
            (string) ($options['userAgent'] ?? '365CMS-HttpClient/1.0'),
            (array) ($options['headers'] ?? [])
        );
        if ($curlHeaders === null) {
            return $this->failure('Ungültige HTTP-Header (Steuerzeichen oder fehlerhafter Header-Name).');
        }

        $ch = curl_init($url);
        $curlOptions = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => max(1, (int) ($options['connectTimeout'] ?? 5)),
            CURLOPT_TIMEOUT        => max(1, (int) ($options['timeout'] ?? 10)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => $curlHeaders,
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                $trimmed = trim($headerLine);
                if ($trimmed === '' || !str_contains($trimmed, ':')) {
                    return strlen($headerLine);
                }

                [$name, $value] = explode(':', $trimmed, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);

                return strlen($headerLine);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, $maxBytes): int {
                $body .= $chunk;

                if ($maxBytes > 0 && strlen($body) > $maxBytes) {
                    return 0;
                }

                return strlen($chunk);
            },
        ];

        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $curlOptions[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $curlOptions[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        if ($pinnedIp !== '') {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $port = (int) (parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80));
            $resolveIp = str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp;
            $curlOptions[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . $resolveIp];
        }

        $normalizedMethod = strtoupper($method);

        if ($normalizedMethod === 'HEAD') {
            $curlOptions[CURLOPT_NOBODY] = true;
        }

        if ($normalizedMethod === 'POST') {
            $curlOptions[CURLOPT_POST] = true;
            $curlOptions[CURLOPT_POSTFIELDS] = (string) ($options['body'] ?? '');
        } elseif (in_array($normalizedMethod, ['PUT', 'PATCH', 'DELETE'], true) && array_key_exists('body', $options)) {
            $curlOptions[CURLOPT_POSTFIELDS] = (string) ($options['body'] ?? '');
        }

        // Verbindungen über mehrere Abrufe desselben Aufrufers offen halten; Zertifikats- und SSRF-Prüfung gelten je Abruf weiter.
        if (($options['share'] ?? null) instanceof \CurlShareHandle) {
            $curlOptions[CURLOPT_SHARE] = $options['share'];
        }

        curl_setopt_array($ch, $curlOptions);

        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = strtolower(trim((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE)));
        $primaryIp = defined('CURLINFO_PRIMARY_IP') ? trim((string) curl_getinfo($ch, CURLINFO_PRIMARY_IP)) : '';
        // curl_close() ist seit PHP 8.0 wirkungslos und seit 8.5 veraltet; das Handle wird mit unset() freigegeben.
        unset($ch);

        if ($contentType !== '' && str_contains($contentType, ';')) {
            $contentType = trim((string) strtok($contentType, ';'));
        }

        if ($response === false && $maxBytes > 0 && strlen($body) > $maxBytes) {
            return $this->failure('HTTP-Response überschreitet die erlaubte Maximalgröße.', $status, $responseHeaders, '', $contentType) + ['tooLarge' => true];
        }

        if ($response === false) {
            return $this->failure('HTTP-Request fehlgeschlagen: ' . $curlError, $status, $responseHeaders, '', $contentType);
        }

        if (!$allowPrivateHosts && ($primaryIp === '' || !hash_equals($pinnedIp, $primaryIp) || self::isNonPublicIp($primaryIp))) {
            return $this->failure('HTTP-Request wurde durch den SSRF-Schutz blockiert.', $status, $responseHeaders, '', $contentType);
        }

        if ($maxBytes > 0 && strlen($body) > $maxBytes) {
            return $this->failure('HTTP-Response überschreitet die erlaubte Maximalgröße.', $status, $responseHeaders, '', $contentType) + ['tooLarge' => true];
        }

        if (!$this->matchesAllowedContentType($contentType, (array) ($options['allowedContentTypes'] ?? []))) {
            return $this->failure('HTTP-Response hat einen nicht erlaubten Content-Type.', $status, $responseHeaders, '', $contentType);
        }

        if ($status < 200 || $status >= 300) {
            return $this->failure('HTTP-Request lieferte Status ' . $status . '.', $status, $responseHeaders, $body, $contentType);
        }

        return [
            'success' => true,
            'status' => $status,
            'body' => $body,
            'headers' => $responseHeaders,
            'contentType' => $contentType,
        ];
    }

    /**
     * Baut die Request-Header so, dass jeder Header-Name genau einmal gesendet wird.
     * Ein expliziter "User-Agent:"-Eintrag in $headers ersetzt die userAgent-Option –
     * doppelte User-Agent-Header lassen Gegenstellen (z. B. Google Fonts) auf
     * Legacy-Formate zurückfallen.
     *
     * @param array<int|string, mixed> $headers
     * @return list<string>|null null bei Header-Injection-Versuch
     */
    private function buildRequestHeaders(string $userAgent, array $headers): ?array
    {
        $normalized = [];
        $candidates = array_merge(['User-Agent: ' . $userAgent], array_values($headers));

        foreach ($candidates as $header) {
            if (!is_string($header) || trim($header) === '') {
                continue;
            }

            if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $header) === 1 || !str_contains($header, ':')) {
                return null;
            }

            [$name, $value] = explode(':', $header, 2);
            $name = trim($name);
            if (preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $name) !== 1) {
                return null;
            }

            $normalized[strtolower($name)] = $name . ': ' . trim($value);
        }

        return array_values($normalized);
    }

    /**
     * @param string[] $allowedContentTypes
     */
    private function matchesAllowedContentType(string $contentType, array $allowedContentTypes): bool
    {
        if ($allowedContentTypes === [] || $contentType === '') {
            return true;
        }

        foreach ($allowedContentTypes as $allowedType) {
            if (stripos($contentType, (string) $allowedType) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{success: bool, status: int, body: string, headers: array<string,string>, contentType: string, error: string}
     */
    private function failure(string $message, int $status = 0, array $headers = [], string $body = '', string $contentType = ''): array
    {
        return [
            'success' => false,
            'status' => $status,
            'body' => $body,
            'headers' => $headers,
            'contentType' => $contentType,
            'error' => $message,
        ];
    }

    /**
     * true, wenn die Adresse nicht öffentlich routbar ist (privat, reserviert, Loopback,
     * Link-Local, Site-Local, CGNAT, NAT64, IPv4-mapped IPv6 …). Gemeinsamer SSRF-Filter für
     * Http\Client, FeedService und UpdateService.
     */
    public static function isNonPublicIp(string $ip): bool
    {
        $ip = strtolower(trim($ip, " \t\n\r\0\x0B[]"));

        // IPv4-mapped/-kompatible IPv6-Adressen (::ffff:127.0.0.1, ::127.0.0.1) wie IPv4 prüfen.
        if (preg_match('/^::(?:ffff:(?:0:)?)?(\d{1,3}(?:\.\d{1,3}){3})$/', $ip, $matches) === 1) {
            $ip = $matches[1];
        } elseif (preg_match('/^::ffff:([0-9a-f]{1,4}):([0-9a-f]{1,4})$/', $ip, $matches) === 1) {
            $high = hexdec($matches[1]);
            $low = hexdec($matches[2]);
            $ip = sprintf('%d.%d.%d.%d', $high >> 8, $high & 0xFF, $low >> 8, $low & 0xFF);
        }

        // NAT64 (64:ff9b::/96, 64:ff9b:1::/48) kann auf interne IPv4-Ziele zeigen.
        if (str_starts_with($ip, '64:ff9b:')) {
            return true;
        }

        // Audit 4.2.0 (AP-03, 03.5): Eingebettete IPv4-Adressen und Multicast. FILTER_FLAG_GLOBAL_RANGE lässt IPv4-kompatible
        // (::a.b.c.d), IPv4-übersetzte (::ffff:0:a.b.c.d) und 6to4-Adressen (2002::/16) sowie Multicast durch, auch wenn die
        // eingebettete IPv4-Adresse intern ist. Das wird über inet_pton() unabhängig von der Schreibweise (Hex oder Punktform) geprüft.
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 4 && ord($packed[0]) >= 224) {
            return true;
        }
        if ($packed !== false && strlen($packed) === 16) {
            if (ord($packed[0]) === 0xFF) {
                return true;
            }
            // Audit 4.3 REST-08: Site-Local fec0::/10 (RFC 3879 abgekündigt) ist nicht global routbar,
            // FILTER_FLAG_GLOBAL_RANGE stuft den Bereich aber als öffentlich ein.
            if (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0xC0) {
                return true;
            }
            $embedded = self::embeddedIpv4($packed);
            if ($embedded !== null) {
                return self::isNonPublicIp($embedded);
            }
        }

        // FILTER_FLAG_GLOBAL_RANGE schließt neben privaten/reservierten Netzen auch
        // Shared Address Space (100.64.0.0/10), Dokumentations- und Benchmark-Netze aus.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false;
    }


    /**
     * Audit 4.2 AP-20.3-c / NEW-AP20-2 (4.3.4): Bringt eine URL mit Umlauten, Leerzeichen oder internationalem Host
     * (IRI, z. B. `https://bücher.example/größe?q=ä`) in die ASCII-Form, die FILTER_VALIDATE_URL und cURL erwarten:
     * Host per IDNA (UTS46, Punycode), in Pfad, Abfrage und Fragment jedes Byte außerhalb von 0x21–0x7E per
     * Prozentkodierung. Reine ASCII-URLs kommen unverändert zurück. Die URL wird dabei nicht geprüft; Schema,
     * Zugangsdaten und SSRF-Ziele prüft weiterhin der Aufrufer auf dem Ergebnis.
     */
    public static function asciiUrl(string $url): string
    {
        if (preg_match('/[^\x21-\x7E]/', $url) !== 1) {
            return $url;
        }

        $encodeBytes = static fn (string $value): string => (string) preg_replace_callback(
            '/[^\x21-\x7E]/',
            static fn (array $match): string => rawurlencode($match[0]),
            $value
        );

        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url) !== 1) {
            return $encodeBytes($url);
        }

        $host = (string) $parts['host'];
        if (preg_match('/[^\x21-\x7E]/', $host) === 1) {
            $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : false;
            // Nicht umwandelbare Hosts bleiben stehen: die anschließende Prüfung des Aufrufers weist sie ab.
            if (is_string($ascii) && $ascii !== '') {
                $host = $ascii;
            }
        }

        $result = $parts['scheme'] . '://';
        if (isset($parts['user'])) {
            $result .= $encodeBytes((string) $parts['user']) . (isset($parts['pass']) ? ':' . $encodeBytes((string) $parts['pass']) : '') . '@';
        }
        $result .= $host;
        if (isset($parts['port'])) {
            $result .= ':' . $parts['port'];
        }
        $result .= $encodeBytes((string) ($parts['path'] ?? ''));
        if (isset($parts['query'])) {
            $result .= '?' . $encodeBytes((string) $parts['query']);
        }
        if (isset($parts['fragment'])) {
            $result .= '#' . $encodeBytes((string) $parts['fragment']);
        }

        return $result;
    }

    /**
     * In einer IPv6-Adresse (16 Byte) eingebettete IPv4-Adresse: IPv4-kompatibel (::/96), IPv4-übersetzt (::ffff:0:0:0/96),
     * IPv4-abgebildet (::ffff:0:0/96) und 6to4 (2002::/16). `::` und `::1` gehören nicht dazu. Sonst null.
     */
    private static function embeddedIpv4(string $packed): ?string
    {
        $head = substr($packed, 0, 12);
        $tail = substr($packed, 12, 4);
        $zeros = str_repeat("\0", 12);
        $isEmbedded = ($head === $zeros && $tail !== "\0\0\0\0" && $tail !== "\0\0\0\1")
            || $head === str_repeat("\0", 10) . "\xFF\xFF"
            || $head === str_repeat("\0", 8) . "\xFF\xFF\0\0";
        if ($isEmbedded) {
            return inet_ntop($tail) ?: null;
        }
        if (str_starts_with($packed, "\x20\x02")) {
            return inet_ntop(substr($packed, 2, 4)) ?: null;
        }

        return null;
    }

    /**
     * @param-out string $blockReason '' | 'dns' | 'private'
     */
    private function resolveSafeExternalIp(string $url, ?string &$blockReason = null): string
    {
        $blockReason = 'private';
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || in_array($host, ['localhost', 'localhost.localdomain', 'ip6-localhost', 'ip6-loopback'], true)) {
            return '';
        }

        // IPv6-Literale liefert parse_url() in eckigen Klammern ([::1]).
        $resolvedIps = $this->resolveHostIps(trim($host, '[]'));
        if ($resolvedIps === []) {
            $blockReason = 'dns';
            \CMS\Logger::instance()->withChannel('http-client')->warning('External HTTP request blocked because the host could not be pinned to a safe IP.', [
                'host' => $host,
                'url' => $this->sanitizeUrlForLog($url),
            ]);
            return '';
        }

        foreach ($resolvedIps as $ip) {
            if (self::isNonPublicIp($ip)) {
                \CMS\Logger::instance()->withChannel('http-client')->warning('External HTTP request blocked because the host resolved to a private IP.', [
                    'host' => $host,
                    'ip' => $ip,
                    'url' => $this->sanitizeUrlForLog($url),
                ]);
                return '';
            }
        }

        $blockReason = '';

        return (string) $resolvedIps[0];
    }

    private function sanitizeUrlForLog(string $url): string
    {
        $url = preg_replace('/([?&](?:token|csrf_token|nonce|key|secret|password|pass|code)=)[^&\s]+/i', '$1***', $url) ?? $url;

        return (string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $url);
    }

    /** @param list<mixed> $hosts
     *  @return list<string>
     */
    private function normalizeAllowedPrivateHosts(array $hosts): array
    {
        $normalized = [];
        foreach ($hosts as $host) {
            $host = strtolower(trim((string) $host));
            if ($host === '' || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
                continue;
            }

            $normalized[$host] = $host;
        }

        return array_values($normalized);
    }

    /** @param list<string> $allowedHosts */
    private function isExplicitlyAllowedPrivateHost(string $url, array $allowedHosts): bool
    {
        if ($allowedHosts === []) {
            return false;
        }

        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST)));

        return $host !== '' && in_array($host, $allowedHosts, true);
    }

    /**
     * @return string[]
     */
    private function resolveHostIps(string $host): array
    {
        return self::resolveHostAddresses($host);
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, blocking:2): Gemeinsame, gemerkte Auflösung (A/AAAA, Fallback
     * gethostbynamel) für Client und UpdateService. Auch leere Ergebnisse werden kurz gemerkt, damit ein
     * langsamer oder nicht erreichbarer Resolver nicht bei jedem Aufruf erneut wartet.
     *
     * @return list<string>
     */
    public static function resolveHostAddresses(string $host): array
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return [];
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $now = time();
        $cached = self::$resolvedHostCache[$host] ?? null;
        if ($cached !== null && ($now - $cached['at']) < self::RESOLVED_HOST_CACHE_TTL) {
            return $cached['ips'];
        }

        $ips = self::lookupHostIps($host);
        if (count(self::$resolvedHostCache) >= self::RESOLVED_HOST_CACHE_LIMIT) {
            self::$resolvedHostCache = array_slice(self::$resolvedHostCache, -(self::RESOLVED_HOST_CACHE_LIMIT - 1), null, true);
        }
        unset(self::$resolvedHostCache[$host]);
        self::$resolvedHostCache[$host] = ['ips' => $ips, 'at' => $now];

        return $ips;
    }

    /** Leert den Auflösungsspeicher (Tests, lang laufende Prozesse). */
    public static function clearResolvedHostCache(): void
    {
        self::$resolvedHostCache = [];
    }

    /**
     * @return list<string>
     */
    private static function lookupHostIps(string $host): array
    {
        $ips = [];

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    $ip = trim((string) ($record['ip'] ?? $record['ipv6'] ?? ''));
                    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                        $ips[] = $ip;
                    }
                }
            }
        }

        if ($ips === [] && function_exists('gethostbynamel')) {
            $fallbackRecords = @gethostbynamel($host);
            if (is_array($fallbackRecords)) {
                foreach ($fallbackRecords as $ip) {
                    $ip = trim((string) $ip);
                    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                        $ips[] = $ip;
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }
}