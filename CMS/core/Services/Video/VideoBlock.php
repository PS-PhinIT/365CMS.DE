<?php
/**
 * Editor.js-Block „Video“ (4.4.0, V44-14).
 *
 * Zwei Quellen:
 * - `url`: Video eines Anbieters aus `EmbedProviders`, als Zwei-Klick-Platzhalter (`EmbedConsent`). Vor dem Klick gibt es keine
 *   Verbindung zum Anbieter; das Vorschaubild kommt aus der eigenen Mediathek.
 * - `file`: eigene Datei aus der Mediathek als `<video>` mit Vorschaubild und Untertiteln (WebVTT).
 *
 * Dateien, Vorschaubilder und Untertitel sind immer eigene Medien; Adressen fremder Hosts fallen weg. Darstellung nur über
 * Klassen und das `<canvas>` für das Seitenverhältnis (CSP: keine style-Attribute). Stylesheet: `css/editorjs-content.css`.
 *
 * @package CMSv2\Core\Services\Video
 */

declare(strict_types=1);

namespace CMS\Services\Video;

use CMS\Services\EditorJs\EditorJsHtmlSanitizer;
use CMS\Services\EditorJs\EmbedConsent;
use CMS\Services\EditorJs\EmbedProviders;

if (!defined('ABSPATH')) {
    exit;
}

final class VideoBlock
{
    public const TYPE = 'video';
    public const SCRIPT = 'js/editor-blocks/video-block.js';

    /** Format => Breite, Höhe und Klasse. `auto` richtet sich nach dem Anbieter bzw. der Datei. */
    public const RATIOS = [
        '16:9' => [640, 360, 'editorjs-video--wide'],
        '9:16' => [360, 640, 'editorjs-video--tall'],
        '1:1' => [480, 480, 'editorjs-video--square'],
    ];

    public const VIDEO_EXTENSIONS = ['mp4', 'webm', 'ogg', 'ogv', 'm4v', 'mov'];
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];
    public const MAX_TRACKS = 10;
    private const MAX_TITLE = 200;

    private const STRINGS = [
        'de' => [
            'video' => 'Video', 'download' => 'Dein Browser spielt dieses Video nicht ab. Video herunterladen',
            'empty' => 'Noch kein Video gewählt. Adresse einfügen oder eine Datei aus der Mediathek wählen.',
            'unknown' => 'Diese Adresse lässt sich nicht einbetten. Auf der Website erscheint ein Link.',
        ],
        'en' => [
            'video' => 'Video', 'download' => 'Your browser cannot play this video. Download the video',
            'empty' => 'No video selected yet.',
            'unknown' => 'This address cannot be embedded. The website shows a link instead.',
        ],
    ];

    /**
     * @param array<string, mixed> $data
     * @return array{source: string, url: string, start: int, file: string, ratio: string, title: string, caption: string, poster: string, tracks: list<array{url: string, lang: string, label: string}>}
     */
    public static function sanitize(array $data): array
    {
        $text = static fn (string $key): string => is_scalar($data[$key] ?? null) ? trim((string) $data[$key]) : '';
        $url = $text('url');
        // Einbettungscode statt Adresse: nur das Ziel des iframes übernehmen.
        if (preg_match('/<iframe\b[^>]*?\ssrc\s*=\s*(["\'])(.*?)\1/is', $url, $frame) === 1) {
            $url = html_entity_decode($frame[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $url = str_starts_with($url, '//') ? 'https:' . $url : $url;
        }
        $url = strlen($url) <= 4000 ? EditorJsHtmlSanitizer::sanitizeUrl($url, ['http', 'https'], false) : '';
        $file = self::ownMedia($text('file'), self::VIDEO_EXTENSIONS);
        $tracks = [];
        foreach (is_array($data['tracks'] ?? null) ? $data['tracks'] : [] as $track) {
            if (!is_array($track) || count($tracks) >= self::MAX_TRACKS) {
                continue;
            }
            $trackUrl = self::ownMedia(is_string($track['url'] ?? null) ? $track['url'] : '', ['vtt']);
            if ($trackUrl === '') {
                continue;
            }
            $lang = is_string($track['lang'] ?? null) ? trim($track['lang']) : '';
            $tracks[] = [
                'url' => $trackUrl,
                'lang' => preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/', $lang) === 1 ? $lang : 'de',
                'label' => self::plain($track['label'] ?? '', 60),
            ];
        }
        $source = $text('source');

        return [
            'source' => in_array($source, ['url', 'file'], true) ? $source : ($file !== '' && $url === '' ? 'file' : 'url'),
            'url' => $url,
            'start' => EmbedProviders::seconds($text('start')),
            'file' => $file,
            'ratio' => isset(self::RATIOS[$text('ratio')]) ? $text('ratio') : 'auto',
            'title' => self::plain($data['title'] ?? '', self::MAX_TITLE),
            'caption' => EditorJsHtmlSanitizer::sanitizeInline($text('caption')),
            'poster' => self::ownMedia($text('poster'), self::IMAGE_EXTENSIONS),
            'tracks' => $tracks,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $tunes
     * @param array{mode?: string} $context
     */
    public static function render(array $data, array $tunes = [], array $context = []): string
    {
        $data = self::sanitize($data);
        $preview = ($context['mode'] ?? 'frontend') === 'preview';
        $t = self::STRINGS[function_exists('cms_plugin_public_language') && cms_plugin_public_language() === 'en' ? 'en' : 'de'];
        if ($data[$data['source'] === 'file' ? 'file' : 'url'] === '') {
            return $preview ? '<p class="editorjs-video-notice" role="note">' . self::esc($t['empty']) . '</p>' : '';
        }

        return $data['source'] === 'file' ? self::renderFile($data, $t) : self::renderEmbed($data, $t, $preview);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $t
     */
    private static function renderEmbed(array $data, array $t, bool $preview): string
    {
        $resolved = EmbedConsent::resolvePage($data['url'], $data['start']);
        $title = $data['title'] !== '' ? $data['title'] : self::plain($data['caption'], self::MAX_TITLE);
        if ($resolved === null) {
            return ($preview ? '<p class="editorjs-video-notice" role="note">' . self::esc($t['unknown']) . '</p>' : '')
                . '<div class="editorjs-block editorjs-embed editorjs-embed--link-only"><a href="' . self::esc($data['url'])
                . '" target="_blank" rel="noopener noreferrer">' . self::esc($title !== '' ? $title : $data['url']) . '</a></div>';
        }

        [$width, $height, $class] = self::RATIOS[$data['ratio'] !== 'auto' ? $data['ratio'] : (EmbedProviders::isPortrait($data['url']) ? '9:16' : '16:9')];

        return EmbedConsent::placeholder(
            $resolved,
            $data['url'],
            $title !== '' ? $title : $t['video'],
            $width,
            $height,
            $data['caption'],
            self::deliveryUrl($data['poster']),
            'editorjs-video ' . $class
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $t
     */
    private static function renderFile(array $data, array $t): string
    {
        $url = self::deliveryUrl($data['file']);
        $poster = self::deliveryUrl($data['poster']);
        $html = '<figure class="editorjs-block editorjs-video editorjs-video--file' . ($data['ratio'] !== 'auto' ? ' ' . self::RATIOS[$data['ratio']][2] : '') . '">'
            . '<video class="editorjs-video__player" controls playsinline preload="' . ($poster !== '' ? 'none' : 'metadata') . '"'
            // Der Zeitanker lässt den Browser an dieser Stelle beginnen (Media Fragments).
            . ' src="' . self::esc($url . ($data['start'] > 0 ? '#t=' . $data['start'] : '')) . '"'
            . ($poster !== '' ? ' poster="' . self::esc($poster) . '"' : '')
            . ($data['title'] !== '' ? ' aria-label="' . self::esc($data['title']) . '"' : '') . '>';
        foreach ($data['tracks'] as $index => $track) {
            $html .= '<track kind="captions" src="' . self::esc(self::deliveryUrl($track['url'])) . '" srclang="' . self::esc($track['lang']) . '" label="'
                . self::esc($track['label'] !== '' ? $track['label'] : self::languageName($track['lang'])) . '"' . ($index === 0 ? ' default' : '') . '>';
        }

        return $html . '<a href="' . self::esc($url) . '">' . self::esc($t['download']) . '</a></video>'
            . ($data['caption'] !== '' ? '<figcaption>' . $data['caption'] . '</figcaption>' : '') . '</figure>';
    }

    private static function languageName(string $lang): string
    {
        $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayName($lang, $lang) : '';
        $name = $name !== '' && $name !== $lang ? $name : (['de' => 'Deutsch', 'en' => 'English', 'fr' => 'français', 'es' => 'español', 'it' => 'italiano'][$lang] ?? $lang);

        return mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($name, 1, null, 'UTF-8');
    }

    /**
     * Eigene Mediendatei als Pfad: `/uploads/…` oder `/media-file?…`, auch als volle Adresse dieser Website. Sonst leer.
     *
     * @param list<string> $extensions
     */
    private static function ownMedia(string $url, array $extensions): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000) {
            return '';
        }
        $url = self::ownPath($url);
        if (str_starts_with($url, 'media-file?')) {
            $url = '/' . $url;
        }
        // Dateinamen mit Umlauten oder Leerzeichen stehen in der Mediathek unkodiert.
        $url = (string) preg_replace_callback('/[^\x21-\x7E]/', static fn (array $m): string => rawurlencode($m[0]), $url);
        if (preg_match('#^/(?:media-file\?[^\s<>"\'\\\\]+|uploads/[^\s<>"\'\\\\?\#]+)$#', $url) !== 1 || str_contains(rawurldecode($url), '..')) {
            return '';
        }
        $path = $url;
        if (str_starts_with($url, '/media-file')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $path = is_string($query['path'] ?? null) ? $query['path'] : '';
        }

        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $extensions, true) ? $url : '';
    }

    private static function ownPath(string $url): string
    {
        $site = strtolower((string) parse_url(defined('SITE_URL') ? (string) SITE_URL : '', PHP_URL_HOST));
        if ($site === '' || preg_match('#^https?://([^/?\#:]+)(?::\d+)?(/.*)$#i', $url, $m) !== 1) {
            return $url;
        }
        $bare = static fn (string $host): string => (string) preg_replace('/^www\./', '', strtolower($host));

        return $bare($m[1]) === $bare($site) ? $m[2] : $url;
    }

    /**
     * Adresse über die Medienauslieferung (geschützte Dateien). Als Pfad: Untertitel lädt der Browser nur vom selben Host, und die
     * Website kann unter mehreren Namen laufen.
     */
    private static function deliveryUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }
        try {
            return self::ownPath(trim(\CMS\Services\MediaDeliveryService::getInstance()->normalizeUrl($url, true))) ?: $url;
        } catch (\Throwable) {
            return $url;
        }
    }

    private static function plain(mixed $value, int $max): string
    {
        $text = html_entity_decode(strip_tags(is_scalar($value) ? (string) $value : ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text)), 0, $max, 'UTF-8');
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
