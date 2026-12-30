<?php
/**
 * Einbettungen mit Einwilligung (Zwei-Klick-Lösung) für Editor.js-Inhalte.
 *
 * Audit 4.2.0 (AP-17, INFO-4): Bisher gab der Renderer jedes `embed` als `<iframe>` aus; die CSP (`default-src 'self'`, ohne
 * `frame-src`) blockierte es, die Einbettung funktionierte nie. Jetzt gilt:
 *
 * - Nur die Anbieter aus `EmbedProviders` werden eingebettet, jeweils in der datensparsamen Form (bis 4.3.x YouTube, Vimeo und
 *   Google Maps, seit 4.4.0 weitere). Alle anderen Ziele werden ein Link.
 * - Der Server gibt nie ein `<iframe>` aus, sondern einen Platzhalter mit Hinweis, Schaltfläche und Link zum Anbieter. Erst
 *   `js/cms-embed-consent.js` setzt nach einem Klick oder bei erteilter Einwilligung der Kategorie `external_media` (bzw. des
 *   Dienstes im Cookie-Banner) das `<iframe>`, ohne HTML-Senke (Trusted Types).
 * - `Security` erlaubt in `frame-src` genau die Hosts des Katalogs neben `'self'`.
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

    /** Texte des Platzhalters; `%s` ist der Anbieter. */
    private const STRINGS = [
        'de' => [
            'title' => 'Externer Inhalt von %s',
            'text' => 'Erst nach Ihrem Klick wird der Inhalt geladen. Dabei überträgt Ihr Browser Daten wie Ihre IP-Adresse an %s.',
            'load_video' => 'Video laden', 'load_map' => 'Karte laden',
            'open_video' => 'Video auf %s öffnen', 'open_map' => 'Karte bei %s öffnen',
            'remember' => 'Externe Medien künftig ohne Rückfrage laden',
        ],
        'en' => [
            'title' => 'External content from %s',
            'text' => 'The content only loads after you click. Your browser then sends data such as your IP address to %s.',
            'load_video' => 'Load video', 'load_map' => 'Load map',
            'open_video' => 'Open video on %s', 'open_map' => 'Open map on %s',
            'remember' => 'Load external media without asking in future',
        ],
    ];

    /** Wurde in diesem Request mindestens ein Platzhalter ausgegeben? (Bootstrap lädt dann das Skript.) */
    private static bool $rendered = false;

    /**
     * Prüft eine Einbettungsadresse gegen den Katalog und gibt die datensparsame Adresse zurück.
     *
     * @return array{provider: string, src: string}|null
     */
    public static function resolve(string $url): ?array
    {
        return EmbedProviders::resolve($url);
    }

    /**
     * Wie resolve(), nimmt aber auch die Adresse aus der Adresszeile des Browsers oder dem Teilen-Dialog (4.4.0, V44-09).
     *
     * @return array{provider: string, src: string}|null
     */
    public static function resolvePage(string $url, int $start = 0): ?array
    {
        return EmbedProviders::resolve($url, true, $start);
    }

    /**
     * Platzhalter statt `<iframe>`. `$captionHtml` ist bereits bereinigt, `$sourceUrl` eine geprüfte http(s)-Adresse.
     *
     * @param string $poster geprüfte Adresse eines eigenen Vorschaubilds
     * @param string $class zusätzliche Klasse am `<figure>`
     */
    public static function placeholder(array $resolved, string $sourceUrl, string $title, int $width, int $height, string $captionHtml = '', string $poster = '', string $class = ''): string
    {
        $provider = EmbedProviders::CATALOG[$resolved['provider']] ?? null;
        if ($provider === null) {
            return '';
        }

        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $t = self::STRINGS[function_exists('cms_plugin_public_language') && cms_plugin_public_language() === 'en' ? 'en' : 'de'];
        $linkUrl = $sourceUrl !== '' ? $sourceUrl : $resolved['src'];
        $linkText = sprintf($t['open_' . $provider['kind']], $provider['name']);
        if (self::isLinkOnly($resolved['provider'])) {
            return '<div class="editorjs-block editorjs-embed editorjs-embed--link-only"><a href="' . $esc($linkUrl) . '" target="_blank" rel="noopener noreferrer">'
                . $esc($linkText) . '</a>' . ($captionHtml !== '' ? '<p>' . $captionHtml . '</p>' : '') . '</div>';
        }
        self::$rendered = true;
        $operator = $provider['operator'] !== '' ? $provider['operator'] : (string) parse_url($resolved['src'], PHP_URL_HOST);

        return '<figure class="editorjs-block editorjs-embed editorjs-embed--consent' . ($class !== '' ? ' ' . $esc($class) : '') . '" data-cms-embed-provider="' . $esc($resolved['provider']) . '">'
            . '<div class="editorjs-embed__frame editorjs-embed__frame--sized editorjs-embed__frame--consent" data-width="' . $width . '" data-height="' . $height . '">'
            . '<canvas class="editorjs-embed__sizer" width="' . $width . '" height="' . $height . '" aria-hidden="true"></canvas>'
            . ($poster !== '' ? '<img class="editorjs-embed__poster" src="' . $esc($poster) . '" alt="" decoding="async">' : '')
            . '<div class="editorjs-embed__consent" data-cms-embed'
            . ' data-cms-embed-src="' . $esc($resolved['src']) . '"'
            . ' data-cms-embed-title="' . $esc($title) . '"'
            . ' data-cms-embed-service="' . $esc($provider['service']) . '"'
            . ' data-cms-embed-category="' . self::CATEGORY . '"'
            . ' data-cms-embed-remember-label="' . $esc($t['remember']) . '">'
            . '<p class="editorjs-embed__consent-title">' . $esc(sprintf($t['title'], $provider['name'])) . '</p>'
            . '<p class="editorjs-embed__consent-text">' . $esc(sprintf($t['text'], $provider['name'] . ' (' . $operator . ')')) . '</p>'
            . '<button type="button" class="editorjs-embed__consent-load" data-cms-embed-load>' . $esc($t['load_' . $provider['kind']]) . '</button>'
            . '<a class="editorjs-embed__consent-link" href="' . $esc($linkUrl) . '" target="_blank" rel="noopener noreferrer">' . $esc($linkText) . '</a>'
            . '</div>'
            . '</div>'
            . ($captionHtml !== '' ? '<figcaption>' . $captionHtml . '</figcaption>' : '')
            . '</figure>';
    }

    /** Skript der Zwei-Klick-Einbettung mit der Freigabeliste, gegen die es jede Adresse vor dem Laden prüft. */
    public static function scriptTag(): string
    {
        return '<script src="' . htmlspecialchars(cms_asset_url('js/cms-embed-consent.js'), ENT_QUOTES, 'UTF-8') . '" data-cms-embed-allowed="'
            . htmlspecialchars((string) json_encode(EmbedProviders::allowedFrames(), JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') . '" defer></script>';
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
     * Gibt die Website Einbettungen dieses Anbieters nur als Link aus (Einstellungen → Performance → Einstellungen, 4.4.0, V44-08)? Gespeicherte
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
