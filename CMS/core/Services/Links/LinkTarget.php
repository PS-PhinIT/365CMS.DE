<?php
/**
 * Ziel eines Links in vergleichbarer Form: eigene Adresse, eigene Datei oder fremde Adresse (4.4.0, V44-15).
 *
 * `url` ist der Schlüssel für Speichern und Vergleichen und ergibt beim erneuten Zerlegen dasselbe Ziel: bei eigenen Zielen der
 * Pfad ohne Host, Anker und Abfrage. Von der Abfrage bleibt nur die Seitenzahl eines Archivs (`?page=2`, bei alten Links `?p=2`,
 * 4.5.1); `/media-file?path=…` wird zur Datei. Bei fremden Zielen ist es die vollständige Adresse ohne Anker, bei unvollständigen
 * Adressen (4.5.1) die Eingabe ohne Anker.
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
    /** Adresse, die der Browser nicht wie gemeint öffnet: falsch geschrieben oder relativ (4.5.1); Näheres sagt `mistake()`. */
    public const INVALID = 'invalid';
    public const MAX_LENGTH = 2000;

    private function __construct(
        public readonly string $kind,
        public readonly string $url,
        public readonly string $host = '',
    ) {
    }

    /**
     * @param (callable(string): bool)|null $isOwnHost weitere eigene Hosts (Hub-Domains)
     * @return self|null null bei Ankern, `mailto:`, `tel:`, Skripten, Adressen anderer Programme und Platzhaltern
     */
    public static function parse(string $raw, ?callable $isOwnHost = null): ?self
    {
        $raw = trim(str_replace(["\r", "\n", "\t"], '', $raw));
        // Platzhalter: `{{…}}` überall, `[kontakt]` nur vor der Abfrage; `?filter[name]=x` ist eine echte Adresse.
        if ($raw === '' || $raw[0] === '#' || strlen($raw) > self::MAX_LENGTH || preg_match('/\{\{|^[^?]*\[[a-z]/i', $raw) === 1) {
            return null;
        }
        if (str_starts_with($raw, '//')) {
            $raw = 'https:' . $raw;
        }
        if (preg_match('#^(?:/|https?://)#i', $raw) !== 1) {
            $url = trim((string) strtok($raw, '#'));

            return self::mistake($url) !== '' || self::isRelative($url) ? new self(self::INVALID, $url) : null;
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
        $path = self::withoutDotSegments($path);
        $base = '/' . trim((string) (defined('SITE_URL_PATH') ? SITE_URL_PATH : ''), '/');
        if ($base !== '/' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }
        $path = '/' . trim((string) preg_replace('#/{2,}#', '/', $path), '/');
        if ($path === '/media-file') {
            parse_str($query, $values);
            $file = is_string($values['path'] ?? null) ? ltrim($values['path'], '/') : '';

            return $file !== '' ? new self(self::FILE, self::filePath('/uploads/' . (string) preg_replace('#^uploads/#', '', $file))) : new self(self::INTERNAL, $path);
        }

        return str_starts_with($path, '/uploads/')
            ? new self(self::FILE, self::filePath(self::decode($path)))
            : new self(self::INTERNAL, $path . ($path !== '/' ? self::pageQuery($query) : ''));
    }

    /**
     * Grund, warum eine Adresse eindeutig falsch geschrieben ist (`www.…`, `http:/x`, `https//x`, `htp://x`, Mailadresse ohne
     * `mailto:`), sonst ''. Adressen anderer Programme wie `ftp://` oder `msteams:` gelten nicht als Fehler.
     */
    public static function mistake(string $url): string
    {
        if (preg_match('#^[^\s/@?:]+@[^\s/@?:]+\.[a-z]{2,}$#i', $url) === 1) {
            return 'Adresse unvollständig (mailto: fehlt)';
        }

        return self::typo($url) !== null ? 'Adresse unvollständig (https:// fehlt oder ist falsch geschrieben)' : '';
    }

    /** Vermutlich gemeinte Adresse zu einem Tippfehler, '' ohne klaren Vorschlag. */
    public static function corrected(string $url): string
    {
        if (preg_match('#^[^\s/@?:]+@[^\s/@?:]+\.[a-z]{2,}$#i', $url) === 1) {
            return 'mailto:' . $url;
        }
        $typo = self::typo($url);

        return $typo !== null && preg_match('#^(?:[a-z0-9-]+\.)+[a-z]{2,}(?::\d+)?(?:[/?]|$)#i', $typo[1]) === 1 ? $typo[0] . '://' . $typo[1] : '';
    }

    /** @return array{0: string, 1: string}|null gemeintes Schema und Rest ab dem Host */
    private static function typo(string $url): ?array
    {
        if (preg_match('#^www\.[^/\s]#i', $url) === 1) {
            return ['https', $url];
        }
        // `http:/x`, `https:x`, `https//x`; alles Vollständige hat parse() schon erkannt.
        if (preg_match('#^(https?)(?::[/\\\\]*|//)(.*)$#is', $url, $found) === 1 && preg_match('#^https?://#i', $url) !== 1) {
            return [strtolower($found[1]), $found[2]];
        }
        // Buchstabendreher und fehlende Buchstaben in http(s): `htp://`, `htps://`, `hhtps://`, `htpp://`.
        if (preg_match('#^([a-z]{3,7}):/{1,2}(.+)$#is', $url, $found) === 1) {
            $scheme = strtolower($found[1]);
            foreach (['https', 'http'] as $meant) {
                if ($scheme !== $meant && (levenshtein($scheme, $meant) === 1 || (count_chars($scheme, 1) === count_chars($meant, 1) && $scheme[0] === 'h'))) {
                    return [str_contains($scheme, 's') ? 'https' : 'http', $found[2]];
                }
            }
        }

        return null;
    }

    /** Relative Adresse (`seite.html`, `../x`, `?p=12`), die je nach Seite woanders hinführt; keine Werte wie `1` oder `_blank`. */
    private static function isRelative(string $url): bool
    {
        return preg_match('#^[^\s<>"\'{}|\\\\^`\[\]:]*(?:\?\S*)?$#', $url) === 1
            && preg_match('/[a-z]/i', $url) === 1
            && preg_match('/^(?:true|false|yes|no|ja|nein|on|off|none|null|auto|_\w+)$/i', $url) !== 1;
    }

    /** `./` und `../` auflösen wie der Browser, bevor er die Adresse aufruft. */
    private static function withoutDotSegments(string $path): string
    {
        if (preg_match('#/\.{1,2}(?:/|$)#', $path) !== 1) {
            return $path;
        }
        $kept = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($kept);
            } elseif ($segment !== '.') {
                $kept[] = $segment;
            }
        }

        return '/' . ltrim(implode('/', $kept), '/');
    }

    /** Seitenzahl eines Archivs; Seite 1 ist das Archiv selbst. */
    private static function pageQuery(string $query): string
    {
        foreach (['page', 'p'] as $name) {
            if (preg_match('/(?:^|&)' . $name . '=([^&]*)/', $query, $found) === 1) {
                $number = ctype_digit($found[1]) ? ltrim($found[1], '0') : '';

                return $number === '' || $number === '1' ? '' : '?' . $name . '=' . (strlen($number) > 9 ? '999999999' : $number);
            }
        }

        return '';
    }

    /**
     * Dateipfad, der sich speichern und wieder zerlegen lässt: ungültige Zeichenkodierung (`%E4` aus alten Links) je Abschnitt
     * kodiert, sonst nur `%`, `#` und `?`.
     */
    private static function filePath(string $path): string
    {
        if (preg_match('//u', $path) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return implode('/', array_map(rawurlencode(...), explode('/', $path)));
        }

        // Adressen, die decode() unverändert zurückgab, sind schon kodiert.
        return self::decode($path) === $path && preg_match('/%[0-9a-f]{2}/i', $path) === 1 ? $path : str_replace(['%', '#', '?'], ['%25', '%23', '%3F'], $path);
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
