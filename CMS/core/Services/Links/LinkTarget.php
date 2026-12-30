<?php
/**
 * Ziel eines Links in vergleichbarer Form: eigene Adresse, eigene Datei oder fremde Adresse (4.4.0, V44-15).
 *
 * `url` ist der Schlüssel für Speichern und Vergleichen: bei eigenen Zielen der Pfad ohne Host, Anker und Abfrage (Ausnahme
 * `/media-file?path=…`), bei fremden Zielen die vollständige Adresse ohne Anker.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Http\Client;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkTarget
{
    public const INTERNAL = 'internal';
    public const FILE = 'file';
    public const EXTERNAL = 'external';
    public const MAX_LENGTH = 2000;

    private function __construct(
        public readonly string $kind,
        public readonly string $url,
        public readonly string $host = '',
    ) {
    }

    /**
     * @param (callable(string): bool)|null $isOwnHost weitere eigene Hosts (Hub-Domains)
     * @return self|null null bei Ankern, `mailto:`, `tel:`, Skripten, Platzhaltern und Pfaden ohne führenden Schrägstrich
     */
    public static function parse(string $raw, ?callable $isOwnHost = null): ?self
    {
        $raw = trim(str_replace(["\r", "\n", "\t"], '', $raw));
        if (str_starts_with($raw, '//')) {
            $raw = 'https:' . $raw;
        }
        if ($raw === '' || strlen($raw) > self::MAX_LENGTH || preg_match('#^(?:/|https?://)#i', $raw) !== 1 || preg_match('/\{\{|\[[a-z]/i', $raw) === 1) {
            return null;
        }

        $path = $raw;
        if ($raw[0] !== '/') {
            $parts = parse_url(Client::asciiUrl($raw));
            $host = strtolower((string) ($parts['host'] ?? ''));
            if ($host === '') {
                return null;
            }
            $authority = $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
            if (!self::isSiteAuthority($authority) && ($isOwnHost === null || !$isOwnHost($host))) {
                $url = (string) strtok(Client::asciiUrl($raw), '#');

                return new self(self::EXTERNAL, $url, $authority);
            }
            $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        }

        $path = (string) strtok($path, '#');
        [$path, $query] = explode('?', $path, 2) + [1 => ''];
        $base = '/' . trim((string) (defined('SITE_URL_PATH') ? SITE_URL_PATH : ''), '/');
        if ($base !== '/' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }
        $path = '/' . trim((string) preg_replace('#/{2,}#', '/', $path), '/');
        if ($path === '/media-file') {
            parse_str($query, $values);
            $file = is_string($values['path'] ?? null) ? ltrim($values['path'], '/') : '';

            return $file !== '' ? new self(self::FILE, '/uploads/' . (string) preg_replace('#^uploads/#', '', $file)) : new self(self::INTERNAL, $path);
        }

        return str_starts_with($path, '/uploads/')
            ? new self(self::FILE, self::decode($path))
            : new self(self::INTERNAL, $path);
    }

    public function hash(): string
    {
        return sha1($this->kind . "\n" . $this->url);
    }

    /** Prozentkodierung auflösen, solange dabei gültiger Text ohne Steuerzeichen entsteht. */
    public static function decode(string $path): string
    {
        $decoded = rawurldecode($path);

        return preg_match('//u', $decoded) === 1 && preg_match('/[\x00-\x1F\x7F]/', $decoded) !== 1 ? $decoded : $path;
    }

    private static function isSiteAuthority(string $authority): bool
    {
        $site = parse_url(Client::asciiUrl((string) SITE_URL));
        $own = strtolower((string) ($site['host'] ?? '')) . (isset($site['port']) ? ':' . $site['port'] : '');
        $plain = static fn (string $value): string => (string) preg_replace('/^www\.|:(?:80|443)$/', '', $value);

        return $own !== '' && $plain($authority) === $plain($own);
    }
}
