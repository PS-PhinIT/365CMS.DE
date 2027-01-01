<?php
/**
 * Eine fremde Adresse abrufen (4.4.0, V44-15): HEAD, bei Ablehnung oder ausbleibender Antwort GET mit wenigen Bytes, Weiterleitungen einzeln.
 *
 * Jeder Sprung läuft über `Http\Client` und damit durch dessen Schutz vor internen Zielen. Zugangsschranken (401, 403, 429 …)
 * sagen nichts über den Link; das Ergebnis heißt dann „nicht prüfbar“.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Http\Client;

if (!defined('ABSPATH')) {
    exit;
}

final class ExternalLinkProbe
{
    public const OK = 'ok';
    public const FAILED = 'failed';
    public const UNVERIFIABLE = 'unverifiable';

    private const MAX_HOPS = 5;
    private const TIMEOUT = 8;
    /** Kürzer, weil der Server schon auf `HEAD` nicht geantwortet hat. */
    private const RETRY_TIMEOUT = 5;
    private const UNVERIFIABLE_STATUS = [401, 402, 403, 407, 423, 429, 451, 999];

    /** @var \Closure(string $method, string $url, int $timeout): array{status: int, headers?: array<string, string>, error?: string} */
    private \Closure $request;

    /** @param (\Closure(string, string, int): array{status: int, headers?: array<string, string>, error?: string})|null $request für Tests */
    public function __construct(?\Closure $request = null)
    {
        $this->request = $request ?? static fn (string $method, string $url, int $timeout = self::TIMEOUT): array => $method === 'HEAD'
            ? Client::getInstance()->head($url, self::options($timeout))
            : Client::getInstance()->get($url, self::options($timeout));
    }

    /** @return array{result: string, http: int, reason: string, final: string, moved: bool} */
    public function check(string $url): array
    {
        $current = $url;
        $moved = true;
        $status = 0;
        for ($hop = 0; $hop <= self::MAX_HOPS; $hop++) {
            $response = ($this->request)('HEAD', $current, self::TIMEOUT);
            $status = (int) $response['status'];
            $silent = $status === 0 && self::connectionStood((string) ($response['error'] ?? ''));
            if ($status >= 400 || $silent) {
                $response = ($this->request)('GET', $current, $silent ? self::RETRY_TIMEOUT : self::TIMEOUT);
                $status = (int) $response['status'];
            }
            if ($status === 0) {
                return self::connectionFailure((string) ($response['error'] ?? ''), $current);
            }
            $location = trim((string) ($response['headers']['location'] ?? ''));
            if ($status >= 300 && $status < 400 && $location !== '') {
                $moved = $moved && in_array($status, [301, 308], true);
                $current = self::absolute($location, $current);
                continue;
            }
            $redirected = $current !== $url;
            if ($status < 400 || $status === 416) {
                return self::result(self::OK, $status, '', $redirected ? $current : '', $redirected && $moved);
            }

            return in_array($status, self::UNVERIFIABLE_STATUS, true)
                ? self::result(self::UNVERIFIABLE, $status, $status === 429 ? 'Zu viele Anfragen, der Server bittet um Pause' : 'Der Server verweigert die automatische Prüfung', $redirected ? $current : '')
                : self::result(self::FAILED, $status, match (true) {
                    $status === 404 => 'Seite nicht gefunden',
                    $status === 410 => 'Seite dauerhaft entfernt',
                    $status >= 500 => 'Fehler des fremden Servers',
                    default => 'Abgelehnt',
                }, $redirected ? $current : '');
        }

        return self::result(self::FAILED, $status, 'Zu viele Weiterleitungen', $current);
    }

    /** @return array<string, mixed> */
    private static function options(int $timeout): array
    {
        return [
            'userAgent' => 'Mozilla/5.0 (compatible; 365CMS-LinkChecker/1.0)',
            'headers' => ['Accept: text/html,application/xhtml+xml,*/*;q=0.8', 'Range: bytes=0-2047'],
            'timeout' => $timeout,
            'connectTimeout' => 4,
            // Größere Antworten bricht der Client ab; der Status liegt dann schon vor.
            'maxBytes' => 65536,
        ];
    }

    /**
     * Die Verbindung stand, nur die Antwort auf `HEAD` blieb aus (4.5.1). Dann lohnt `GET`. Bei allem anderen (Server nicht
     * erreichbar, Name, Zertifikat, gesperrte Adresse) kostet ein zweiter Versuch nur Zeit.
     */
    private static function connectionStood(string $error): bool
    {
        return preg_match('/operation timed out.*bytes received|empty reply|(?:recv failure|ssl_read).*reset|stream \d+ was (?:not )?closed|transfer closed/i', $error) === 1;
    }

    /** @return array{result: string, http: int, reason: string, final: string, moved: bool} */
    private static function connectionFailure(string $error, string $url): array
    {
        return match (true) {
            str_contains($error, 'SSRF') => self::result(self::UNVERIFIABLE, 0, 'Interne Adresse, wird nicht abgerufen'),
            str_contains($error, 'cURL ist nicht') || str_contains($error, 'DNS-Pinnung') => self::result(self::UNVERIFIABLE, 0, 'Der Server kann keine Adressen abrufen (cURL fehlt)'),
            str_contains($error, 'DNS') => self::result(self::FAILED, 0, 'Domain nicht gefunden'),
            stripos($error, 'timed out') !== false || stripos($error, 'timeout') !== false => self::result(self::FAILED, 0, 'Keine Antwort (Zeitüberschreitung)'),
            stripos($error, 'ssl') !== false || stripos($error, 'certificate') !== false => self::result(self::FAILED, 0, 'Zertifikat ungültig oder verschlüsselte Verbindung nicht möglich'),
            str_starts_with($error, 'Ungültige URL') || str_contains($error, 'nicht erlaubt') || str_contains($error, 'Port ist ungültig') => self::result(self::FAILED, 0, 'Ungültige Adresse'),
            default => self::result(self::FAILED, 0, 'Verbindung nicht möglich'),
        };
    }

    /** @return array{result: string, http: int, reason: string, final: string, moved: bool} */
    private static function result(string $result, int $http, string $reason, string $final = '', bool $moved = false): array
    {
        return ['result' => $result, 'http' => $http, 'reason' => $reason, 'final' => mb_substr($final, 0, LinkTarget::MAX_LENGTH), 'moved' => $moved];
    }

    /** Ziel einer Weiterleitung, auch relativ (`/neu`, `neu.html`, `//host/pfad`). */
    public static function absolute(string $location, string $base): string
    {
        $location = Client::asciiUrl($location);
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return match (true) {
            str_starts_with($location, '//') => ($parts['scheme'] ?? 'https') . ':' . $location,
            str_starts_with($location, '/') => $origin . $location,
            str_starts_with($location, '?') => $origin . ($parts['path'] ?? '/') . $location,
            default => $origin . (string) preg_replace('#[^/]*$#', '', $parts['path'] ?? '/') . $location,
        };
    }
}
