<?php
/**
 * Editor.js-Block „Zeitleiste“ (`timeline`): bis zu 25 Einträge (Jahr/Monat) mit Titel, Text und Medium.
 *
 * Daten:
 * ```
 * {
 *   "title": "Unsere Geschichte",            // optional, reiner Text
 *   "layout": "alternating",                 // alternating | left | horizontal | compact | cards | story
 *   "accent": "theme",                       // theme | blue | green | violet | red | gray
 *   "items": [{
 *     "year": "2019", "month": 3,            // Monat 0 = ohne Monat
 *     "label": "",                           // optional: eigene Bezeichnung statt „März 2019“
 *     "title": "Gründung",                   // reiner Text
 *     "text": "Inline-<b>HTML</b>",          // wie Absätze bereinigt (Inline-Tags, <br>)
 *     "media": { "type": "image", "url": "/uploads/…", "alt": "…", "caption": "…" },  // image | video
 *     "link": "https://…",                   // optional „Mehr erfahren“
 *     "highlight": false,                    // Meilenstein hervorheben
 *     "outlook": false                       // Ausblick: Jahr als „2027+“, als Zukunft abgesetzt
 *   }]
 * }
 * ```
 *
 * Im Frontend entsteht eine semantische Liste (`<ol>` mit `<time>`); Hover-, Fokus- und Scroll-Effekte kommen aus
 * `assets/css/timeline.css` und `assets/js/timeline.js` (nur auf Seiten mit Zeitleiste geladen, siehe
 * `TimelineHooks`). Darstellung ausschließlich über Klassen (CSP: keine style-Attribute).
 *
 * @package CMSv2\Core\Services\Timeline
 */

declare(strict_types=1);

namespace CMS\Services\Timeline;

use CMS\Services\EditorJs\EditorJsHtmlSanitizer;

if (!defined('ABSPATH')) {
    exit;
}

final class TimelineBlock
{
    public const TYPE = 'timeline';
    public const SCRIPT = 'js/editor-blocks/timeline-block.js';
    public const MAX_ITEMS = 25;
    public const LAYOUTS = ['alternating', 'left', 'horizontal', 'compact', 'cards', 'story'];
    public const ACCENTS = ['theme', 'blue', 'green', 'violet', 'red', 'gray'];
    public const MEDIA_TYPES = ['image', 'video'];

    private const MAX_TITLE = 180;
    private const MAX_LABEL = 60;
    private const MAX_ALT = 250;
    private const MAX_TEXT = 6000;
    private const VIDEO_EXTENSIONS = ['mp4', 'webm', 'ogg', 'ogv', 'm4v', 'mov'];

    private const MONTHS = [
        'de' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
    ];

    private const STRINGS = [
        'de' => [
            'region' => 'Zeitleiste',
            'more' => 'Mehr erfahren',
            'empty' => 'Die Zeitleiste hat noch keine Einträge.',
            'milestone' => 'Meilenstein',
            'outlook' => 'Ausblick',
            'video' => 'Ihr Browser kann dieses Video nicht abspielen.',
        ],
        'en' => [
            'region' => 'Timeline',
            'more' => 'Learn more',
            'empty' => 'The timeline has no entries yet.',
            'milestone' => 'Milestone',
            'outlook' => 'Outlook',
            'video' => 'Your browser cannot play this video.',
        ],
    ];

    private static int $instances = 0;
    private static bool $assetsNeeded = false;

    /**
     * @param array<string, mixed> $data
     * @return array{title: string, layout: string, accent: string, items: list<array<string, mixed>>}
     */
    public static function sanitize(array $data): array
    {
        $layout = is_string($data['layout'] ?? null) ? $data['layout'] : '';
        $accent = is_string($data['accent'] ?? null) ? $data['accent'] : '';
        $items = [];

        foreach (is_array($data['items'] ?? null) ? array_values($data['items']) : [] as $item) {
            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
            if (!is_array($item)) {
                continue;
            }
            $clean = self::sanitizeItem($item);
            if ($clean !== null) {
                $items[] = $clean;
            }
        }

        return [
            'title' => self::plain($data['title'] ?? '', self::MAX_TITLE),
            'layout' => in_array($layout, self::LAYOUTS, true) ? $layout : 'alternating',
            'accent' => in_array($accent, self::ACCENTS, true) ? $accent : 'theme',
            'items' => $items,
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
        $lang = self::language();
        $t = self::STRINGS[$lang];

        if ($data['items'] === []) {
            return $preview ? '<div class="cms-timeline-notice" role="note">' . self::esc($t['empty']) . '</div>' : '';
        }

        self::$assetsNeeded = true;
        $uid = 'cms-timeline-' . (++self::$instances);
        $classes = [
            'cms-timeline',
            'cms-timeline--' . $data['layout'],
            'cms-timeline--accent-' . $data['accent'],
        ];
        if ($preview) {
            $classes[] = 'cms-timeline--preview';
        }

        $labelAttr = $data['title'] !== ''
            ? ' aria-labelledby="' . $uid . '-title"'
            : ' aria-label="' . self::esc($t['region']) . '"';

        $html = '<section class="editorjs-block ' . implode(' ', $classes) . '" id="' . $uid . '"'
            . ' data-cms-timeline="' . $data['layout'] . '"' . $labelAttr . '>';
        if ($data['title'] !== '') {
            $html .= '<h3 class="cms-timeline__title" id="' . $uid . '-title">' . self::esc($data['title']) . '</h3>';
        }
        $html .= '<ol class="cms-timeline__list">';

        foreach ($data['items'] as $index => $item) {
            $html .= self::renderItem($item, $uid . '-' . ($index + 1), $index, $lang);
        }

        return $html . '</ol></section>';
    }

    /** Ob auf dieser Seite eine Zeitleiste gerendert wurde (Frontend-Assets nur dann laden). */
    public static function assetsNeeded(): bool
    {
        return self::$assetsNeeded;
    }

    /**
     * Anzeige des Zeitpunkts: eigene Bezeichnung, sonst „März 2019“ bzw. „2019“; als Ausblick mit „+“ („2027+“).
     *
     * @param array<string, mixed> $item bereinigter Eintrag
     */
    public static function dateLabel(array $item, string $lang = 'de'): string
    {
        $label = (string) ($item['label'] ?? '');
        if ($label !== '') {
            return $label;
        }
        $year = (string) ($item['year'] ?? '');
        $month = (int) ($item['month'] ?? 0);
        $names = self::MONTHS[$lang === 'en' ? 'en' : 'de'];

        $suffix = !empty($item['outlook']) && $year !== '' ? '+' : '';
        if ($month >= 1 && $month <= 12) {
            return trim($names[$month - 1] . ' ' . $year) . $suffix;
        }

        return $year . $suffix;
    }

    /**
     * Maschinenlesbarer Zeitpunkt für `<time datetime>` („2019“ oder „2019-03“); leer ohne Jahr.
     *
     * @param array<string, mixed> $item bereinigter Eintrag
     */
    public static function dateTimeAttribute(array $item): string
    {
        $year = (string) ($item['year'] ?? '');
        if ($year === '') {
            return '';
        }
        $month = (int) ($item['month'] ?? 0);

        return str_pad($year, 4, '0', STR_PAD_LEFT) . ($month >= 1 && $month <= 12 ? '-' . str_pad((string) $month, 2, '0', STR_PAD_LEFT) : '');
    }

    /**
     * @param array<string, mixed> $item
     * @return array{year: string, month: int, label: string, title: string, text: string, media: array{type: string, url: string, alt: string, caption: string}, link: string, highlight: bool, outlook: bool}|null
     */
    private static function sanitizeItem(array $item): ?array
    {
        $year = is_scalar($item['year'] ?? null) ? trim((string) $item['year']) : '';
        $year = preg_match('/^\d{1,4}$/', $year) === 1 && (int) $year > 0 ? (string) (int) $year : '';
        $month = is_numeric($item['month'] ?? null) ? (int) $item['month'] : 0;
        $month = $month >= 1 && $month <= 12 && $year !== '' ? $month : 0;

        $text = EditorJsHtmlSanitizer::sanitizeInline(is_string($item['text'] ?? null) ? $item['text'] : '');
        if (self::length($text) > self::MAX_TEXT) {
            // Gekürztes HTML wäre ungültig: zu lange Texte als reinen Text kürzen.
            $text = self::esc(self::cut(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'), self::MAX_TEXT));
        }
        $visible = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (trim(str_replace("\u{00A0}", ' ', $visible)) === '') {
            $text = '';
        }

        $clean = [
            'year' => $year,
            'month' => $month,
            'label' => self::plain($item['label'] ?? '', self::MAX_LABEL),
            'title' => self::plain($item['title'] ?? '', self::MAX_TITLE),
            'text' => $text,
            'media' => self::sanitizeMedia(is_array($item['media'] ?? null) ? $item['media'] : []),
            'link' => self::sanitizeLink(is_string($item['link'] ?? null) ? $item['link'] : ''),
            'highlight' => self::flag($item['highlight'] ?? false),
            'outlook' => self::flag($item['outlook'] ?? false),
        ];

        $hasContent = $clean['year'] !== '' || $clean['label'] !== '' || $clean['title'] !== ''
            || $clean['text'] !== '' || $clean['media']['url'] !== '';

        return $hasContent ? $clean : null;
    }

    /**
     * @param array<string, mixed> $media
     * @return array{type: string, url: string, alt: string, caption: string}
     */
    private static function sanitizeMedia(array $media): array
    {
        $type = is_string($media['type'] ?? null) ? $media['type'] : '';
        $url = self::sanitizeAssetUrl(is_string($media['url'] ?? null) ? $media['url'] : '');
        if (!in_array($type, self::MEDIA_TYPES, true)) {
            $type = $url !== '' ? 'image' : '';
        }
        if ($type === 'video' && $url !== '' && !in_array(self::extension($url), self::VIDEO_EXTENSIONS, true)
            && !str_starts_with($url, '/media-file')) {
            $url = '';
        }
        if ($url === '') {
            $type = '';
        }

        return [
            'type' => $type,
            'url' => $url,
            'alt' => self::plain($media['alt'] ?? '', self::MAX_ALT),
            'caption' => self::plain($media['caption'] ?? '', self::MAX_ALT),
        ];
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function renderItem(array $item, string $id, int $index, string $lang): string
    {
        $t = self::STRINGS[$lang];
        $date = self::dateLabel($item, $lang);
        $datetime = self::dateTimeAttribute($item);
        $media = $item['media'];
        $classes = ['cms-timeline__item', 'cms-timeline__item--' . ($index % 2 === 0 ? 'start' : 'end')];
        if ($item['highlight']) {
            $classes[] = 'cms-timeline__item--highlight';
        }
        if ($item['outlook']) {
            $classes[] = 'cms-timeline__item--outlook';
        }
        if ($media['url'] !== '') {
            $classes[] = 'cms-timeline__item--has-media';
        }

        // Datum neben der Karte: im Layout „abwechselnd“ steht es auf der Gegenseite der Linie.
        $html = '<li class="' . implode(' ', $classes) . '" id="' . $id . '"'
            . ' data-timeline-date="' . self::esc($date) . '" data-timeline-title="' . self::esc($item['title']) . '">';
        $html .= '<span class="cms-timeline__marker" aria-hidden="true"><span class="cms-timeline__dot"></span></span>';
        if ($date !== '') {
            $html .= $datetime !== ''
                ? '<time class="cms-timeline__date" datetime="' . $datetime . '">' . self::esc($date) . '</time>'
                : '<span class="cms-timeline__date">' . self::esc($date) . '</span>';
        }
        $html .= '<article class="cms-timeline__card">';

        // Kennzeichnungen gemeinsam, damit Raster-Layouts sie als eine Zeile platzieren.
        if ($item['highlight'] || $item['outlook']) {
            $html .= '<p class="cms-timeline__badges">';
            if ($item['highlight']) {
                $html .= '<span class="cms-timeline__badge">' . self::esc($t['milestone']) . '</span>';
            }
            if ($item['outlook']) {
                $html .= '<span class="cms-timeline__badge cms-timeline__badge--outlook">' . self::esc($t['outlook']) . '</span>';
            }
            $html .= '</p>';
        }
        if ($item['title'] !== '') {
            $html .= '<h4 class="cms-timeline__heading">' . self::esc($item['title']) . '</h4>';
        }
        if ($media['url'] !== '') {
            $html .= self::renderMedia($media, $t);
        }
        if ($item['text'] !== '') {
            $html .= '<div class="cms-timeline__text">' . $item['text'] . '</div>';
        }
        if ($item['link'] !== '') {
            $external = preg_match('#^https?://#i', $item['link']) === 1 && !self::isOwnUrl($item['link']);
            $html .= '<a class="cms-timeline__link" href="' . self::esc($item['link']) . '"'
                . ($external ? ' target="_blank" rel="noopener noreferrer"' : '') . '>'
                . self::esc($t['more']) . '<span aria-hidden="true"> →</span>'
                . ($item['title'] !== '' ? '<span class="cms-timeline__sr">: ' . self::esc($item['title']) . '</span>' : '')
                . '</a>';
        }

        return $html . '</article></li>';
    }

    /**
     * @param array{type: string, url: string, alt: string, caption: string} $media
     * @param array<string, string> $t
     */
    private static function renderMedia(array $media, array $t): string
    {
        $url = self::deliveryUrl($media['url']);
        if ($url === '') {
            return '';
        }

        $html = '<figure class="cms-timeline__media cms-timeline__media--' . $media['type'] . '">';
        if ($media['type'] === 'video') {
            $html .= '<video class="cms-timeline__video" controls preload="metadata" playsinline src="' . self::esc($url) . '"'
                . ($media['alt'] !== '' ? ' aria-label="' . self::esc($media['alt']) . '"' : '') . '>'
                . self::esc($t['video']) . '</video>';
        } else {
            $img = '<img class="cms-timeline__image" src="' . self::esc($url) . '" alt="' . self::esc($media['alt']) . '" loading="lazy" decoding="async">';
            $html .= '<span class="cms-timeline__frame">' . self::picture($url, $img) . '</span>';
        }
        if ($media['caption'] !== '') {
            $html .= '<figcaption class="cms-timeline__caption">' . self::esc($media['caption']) . '</figcaption>';
        }

        return $html . '</figure>';
    }

    /** Lokale Medien über die Medienauslieferung (geschützte Dateien, AVIF/WebP), sonst die bereinigte URL. */
    private static function deliveryUrl(string $url): string
    {
        try {
            $normalized = trim(\CMS\Services\MediaDeliveryService::getInstance()->normalizeUrl($url, true));
        } catch (\Throwable) {
            $normalized = $url;
        }

        return self::sanitizeAssetUrl($normalized);
    }

    private static function picture(string $url, string $img): string
    {
        try {
            return \CMS\Services\Media\AvifDerivativeService::getInstance()->pictureHtml($url, $img);
        } catch (\Throwable) {
            return $img;
        }
    }

    /** Wie `EditorJsSanitizer::sanitizeAssetUrl()`: Uploads, `/media-file?…` oder absolute http(s)-URLs. */
    private static function sanitizeAssetUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000) {
            return '';
        }
        if (str_starts_with($url, 'media-file?')) {
            $url = '/' . $url;
        }
        if (preg_match('#^/(?:media-file(?:\?[^\s<>"\']*)?|uploads/[A-Za-z0-9._\-/%]+)$#', $url) === 1 && !str_contains($url, '..')) {
            return $url;
        }

        return EditorJsHtmlSanitizer::sanitizeUrl($url, ['http', 'https'], false);
    }

    private static function sanitizeLink(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000 || str_starts_with($url, '//')) {
            return '';
        }

        return EditorJsHtmlSanitizer::sanitizeUrl($url, ['http', 'https', 'mailto', 'tel'], true);
    }

    private static function isOwnUrl(string $url): bool
    {
        $site = defined('SITE_URL') ? (string) parse_url((string) SITE_URL, PHP_URL_HOST) : '';

        return $site !== '' && strcasecmp($site, (string) parse_url($url, PHP_URL_HOST)) === 0;
    }

    private static function extension(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    private static function plain(mixed $value, int $max): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text));

        return self::cut($text, $max);
    }

    private static function cut(string $text, int $max): string
    {
        return function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
    }

    private static function length(string $text): int
    {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    private static function flag(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on'], true);
    }

    private static function language(): string
    {
        return function_exists('cms_plugin_public_language') && cms_plugin_public_language() === 'en' ? 'en' : 'de';
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
