<?php
/**
 * Einbettungen mit Einwilligung (Zwei-Klick-Lösung) für Editor.js-Inhalte.
 *
 * Audit 4.2.0 (AP-17, INFO-4): Bisher gab der Renderer jedes `embed` als `<iframe>` aus; die CSP (`default-src 'self'`, ohne
 * `frame-src`) blockierte es, die Einbettung funktionierte nie. Jetzt gilt:
 *
 * - Nur drei Anbieter werden eingebettet, jeweils in der datensparsamen Form: YouTube über `www.youtube-nocookie.com`,
 *   Vimeo über `player.vimeo.com` mit `dnt=1`, Google Maps über `www.google.com/maps/embed`. Alle anderen Ziele werden ein Link.
 * - Der Server gibt nie ein `<iframe>` aus, sondern einen Platzhalter mit Hinweis, Schaltfläche und Link zum Anbieter. Erst
 *   `js/cms-embed-consent.js` setzt nach einem Klick oder bei erteilter Einwilligung der Kategorie `external_media` (bzw. des
 *   Dienstes im Cookie-Banner) das `<iframe>`, ohne HTML-Senke (Trusted Types).
 * - `Security` erlaubt in `frame-src` genau diese drei Hosts (FRAME_SOURCES) neben `'self'`.
 *
 * @package CMSv2\Services
 */

declare(strict_types=1);

namespace CMS\Services\EditorJs;

if (!defined('ABSPATH')) {
    exit;
}

final class EmbedConsent
{
    /** Consent-Kategorie des Cookie-Managers (`CookieManagerModule::DEFAULT_CATEGORIES`). */
    public const CATEGORY = 'external_media';

    /** Origins für `frame-src` (zusätzlich zu `'self'`). */
    public const FRAME_SOURCES = [
        'https://www.youtube-nocookie.com',
        'https://player.vimeo.com',
        'https://www.google.com',
    ];

    /**
     * Anbieter: Anzeigename, Betreiber für den Hinweis, Dienst-Slug im Cookie-Manager (`CURATED_SERVICES`), Beschriftung.
     *
     * @var array<string, array{name: string, operator: string, service: string, action: string, link: string}>
     */
    public const PROVIDERS = [
        'youtube' => ['name' => 'YouTube', 'operator' => 'Google Ireland Limited', 'service' => 'youtube', 'action' => 'Video laden', 'link' => 'Video auf YouTube öffnen'],
        'vimeo' => ['name' => 'Vimeo', 'operator' => 'Vimeo.com, Inc.', 'service' => 'vimeo', 'action' => 'Video laden', 'link' => 'Video auf Vimeo öffnen'],
        'gmaps' => ['name' => 'Google Maps', 'operator' => 'Google Ireland Limited', 'service' => 'google_maps', 'action' => 'Karte laden', 'link' => 'Karte bei Google Maps öffnen'],
    ];

    /** Wurde in diesem Request mindestens ein Platzhalter ausgegeben? (Bootstrap lädt dann das Skript.) */
    private static bool $rendered = false;

    /**
     * Prüft eine Einbettungsadresse gegen die Freigabeliste und gibt die datensparsame Adresse zurück.
     *
     * @return array{provider: string, src: string}|null
     */
    public static function resolve(string $url): ?array
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\s"\'<>\\\\]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        parse_str((string) ($parts['query'] ?? ''), $query);

        if (in_array($host, ['www.youtube.com', 'youtube.com', 'm.youtube.com', 'www.youtube-nocookie.com', 'youtube-nocookie.com'], true)) {
            if (preg_match('#^/embed/([A-Za-z0-9_-]{6,20})/?$#', $path, $match) !== 1) {
                return null;
            }
            $params = [];
            if ($match[1] === 'videoseries') {
                $list = (string) ($query['list'] ?? '');
                if (preg_match('/^[A-Za-z0-9_-]{10,64}$/', $list) !== 1) {
                    return null;
                }
                $params[] = 'list=' . $list;
            }
            $start = (string) ($query['start'] ?? '');
            if (preg_match('/^\d{1,6}$/', $start) === 1) {
                $params[] = 'start=' . (int) $start;
            }

            return ['provider' => 'youtube', 'src' => 'https://www.youtube-nocookie.com/embed/' . $match[1] . ($params !== [] ? '?' . implode('&', $params) : '')];
        }

        if ($host === 'player.vimeo.com') {
            if (preg_match('#^/video/(\d{1,12})/?$#', $path, $match) !== 1) {
                return null;
            }
            $params = [];
            $hash = (string) ($query['h'] ?? '');
            if (preg_match('/^[A-Za-z0-9]{1,32}$/', $hash) === 1) {
                $params[] = 'h=' . $hash;
            }
            $params[] = 'dnt=1';

            return ['provider' => 'vimeo', 'src' => 'https://player.vimeo.com/video/' . $match[1] . '?' . implode('&', $params)];
        }

        if ($host === 'www.google.com' || $host === 'maps.google.com') {
            if (preg_match('#^/maps/embed(/v1/(?:place|view|directions|search|streetview))?/?$#', $path, $match) !== 1) {
                return null;
            }
            $rawQuery = (string) ($parts['query'] ?? '');
            // Nur die Zeichen, die Maps-Einbettungen verwenden (pb-Kette mit „!“, Embed-API mit key/q/center/zoom).
            if ($rawQuery === '' || strlen($rawQuery) > 2000 || preg_match('/^[A-Za-z0-9!._~%:*+,;=&@\/-]+$/', $rawQuery) !== 1) {
                return null;
            }
            if (($match[1] ?? '') === '' && !isset($query['pb'])) {
                return null;
            }

            return ['provider' => 'gmaps', 'src' => 'https://www.google.com/maps/embed' . ($match[1] ?? '') . '?' . $rawQuery];
        }

        return null;
    }

    /**
     * Wie resolve(), nimmt aber auch die Adresse aus der Adresszeile des Browsers oder dem Teilen-Dialog (4.4.0, V44-09):
     * `youtube.com/watch?v=…`, `youtu.be/…`, `youtube.com/shorts/…` und `vimeo.com/…`.
     *
     * @return array{provider: string, src: string}|null
     */
    public static function resolvePage(string $url): ?array
    {
        $url = trim($url);
        $direct = self::resolve($url);
        $parts = $direct === null ? parse_url($url) : false;
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return $direct;
        }

        $host = (string) preg_replace('/^(?:www|m)\./', '', strtolower((string) ($parts['host'] ?? '')));
        $path = (string) ($parts['path'] ?? '');
        parse_str((string) ($parts['query'] ?? ''), $query);
        if ($host === 'youtube.com' || $host === 'youtu.be') {
            $id = $host === 'youtu.be' ? trim($path, '/') : (is_string($query['v'] ?? null) && $path === '/watch' ? $query['v'] : '');
            if ($id === '' && preg_match('#^/(?:shorts|live)/([A-Za-z0-9_-]+)/?$#', $path, $match) === 1) {
                $id = $match[1];
            }
            $start = is_string($query['t'] ?? null) && preg_match('/^(\d{1,6})s?$/', $query['t'], $match) === 1 ? '?start=' . $match[1] : '';

            return preg_match('/^[A-Za-z0-9_-]{6,20}$/', $id) === 1 ? self::resolve('https://www.youtube.com/embed/' . $id . $start) : null;
        }
        if ($host === 'vimeo.com' && preg_match('#^/(\d{1,12})(?:/([A-Za-z0-9]{1,32}))?/?$#', $path, $match) === 1) {
            return self::resolve('https://player.vimeo.com/video/' . $match[1] . (isset($match[2]) ? '?h=' . $match[2] : ''));
        }

        return null;
    }

    /**
     * Platzhalter statt `<iframe>`. `$captionHtml` ist bereits bereinigt, `$sourceUrl` eine geprüfte http(s)-Adresse.
     */
    public static function placeholder(array $resolved, string $sourceUrl, string $title, int $width, int $height, string $captionHtml = ''): string
    {
        $provider = self::PROVIDERS[$resolved['provider']] ?? null;
        if ($provider === null) {
            return '';
        }

        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $linkUrl = $sourceUrl !== '' ? $sourceUrl : $resolved['src'];
        if (self::isLinkOnly($resolved['provider'])) {
            return '<div class="editorjs-block editorjs-embed editorjs-embed--link-only"><a href="' . $esc($linkUrl) . '" target="_blank" rel="noopener noreferrer">'
                . $esc($provider['link']) . '</a>' . ($captionHtml !== '' ? '<p>' . $captionHtml . '</p>' : '') . '</div>';
        }
        self::$rendered = true;

        return '<figure class="editorjs-block editorjs-embed editorjs-embed--consent" data-cms-embed-provider="' . $esc($resolved['provider']) . '">'
            . '<div class="editorjs-embed__frame editorjs-embed__frame--sized editorjs-embed__frame--consent" data-width="' . $width . '" data-height="' . $height . '">'
            . '<canvas class="editorjs-embed__sizer" width="' . $width . '" height="' . $height . '" aria-hidden="true"></canvas>'
            . '<div class="editorjs-embed__consent" data-cms-embed'
            . ' data-cms-embed-src="' . $esc($resolved['src']) . '"'
            . ' data-cms-embed-title="' . $esc($title) . '"'
            . ' data-cms-embed-service="' . $esc($provider['service']) . '"'
            . ' data-cms-embed-category="' . self::CATEGORY . '">'
            . '<p class="editorjs-embed__consent-title">Externer Inhalt von ' . $esc($provider['name']) . '</p>'
            . '<p class="editorjs-embed__consent-text">Erst nach Ihrem Klick wird der Inhalt geladen. Dabei überträgt Ihr Browser Daten wie Ihre IP-Adresse an '
            . $esc($provider['name']) . ' (' . $esc($provider['operator']) . ').</p>'
            . '<button type="button" class="editorjs-embed__consent-load" data-cms-embed-load>' . $esc($provider['action']) . '</button>'
            . '<a class="editorjs-embed__consent-link" href="' . $esc($linkUrl) . '" target="_blank" rel="noopener noreferrer">' . $esc($provider['link']) . '</a>'
            . '</div>'
            . '</div>'
            . ($captionHtml !== '' ? '<figcaption>' . $captionHtml . '</figcaption>' : '')
            . '</figure>';
    }

    /**
     * Ersetzt `<iframe>`-Elemente freigegebener Anbieter in bereinigtem Roh-HTML durch den Platzhalter. Andere `<iframe>` bleiben
     * (die CSP blockiert sie wie bisher).
     */
    public static function replaceFramesInHtml(string $html): string
    {
        if (stripos($html, '<iframe') === false) {
            return $html;
        }

        return (string) preg_replace_callback('#<iframe\b([^>]*)>\s*</iframe>#i', static function (array $match): string {
            if (preg_match('/\ssrc="([^"]*)"/i', $match[1], $src) !== 1) {
                return $match[0];
            }
            $resolved = self::resolve(html_entity_decode($src[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($resolved === null) {
                return $match[0];
            }
            $title = preg_match('/\stitle="([^"]*)"/i', $match[1], $titleMatch) === 1 ? html_entity_decode($titleMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
            $width = preg_match('/\swidth="(\d{1,4})"/i', $match[1], $w) === 1 ? (int) $w[1] : 640;
            $height = preg_match('/\sheight="(\d{1,4})"/i', $match[1], $h) === 1 ? (int) $h[1] : 360;

            return self::placeholder($resolved, '', $title !== '' ? $title : 'Eingebetteter Inhalt', max(200, min(1920, $width)), max(120, min(1080, $height)));
        }, $html);
    }

    /**
     * Gibt die Website Einbettungen dieses Anbieters nur als Link aus (Performance → Einstellungen, 4.4.0, V44-08)? Gespeicherte
     * Inhalte bleiben unverändert; nach dem Zurückstellen erscheint wieder der Zwei-Klick-Platzhalter.
     */
    public static function isLinkOnly(string $provider): bool
    {
        if (!function_exists('get_option')) {
            return false;
        }

        return (string) get_option('perf_embeds_mode', 'click') === 'link'
            || in_array($provider, explode(',', (string) get_option('perf_embeds_link_only', '')), true);
    }

    public static function hasRendered(): bool
    {
        return self::$rendered;
    }

    /** Nur für Tests. */
    public static function resetRendered(): void
    {
        self::$rendered = false;
    }
}
