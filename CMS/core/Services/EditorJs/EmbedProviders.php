<?php
/**
 * Anbieter für Einbettungen (4.4.0, V44-14): einzige Quelle für Erkennung, Ausgabe, `frame-src`, die Prüfung im Browser
 * (`js/cms-embed-consent.js` liest sie aus `data-cms-embed-allowed`) und die Dienste im Cookie-Manager.
 *
 * Jede Adresse wird aus geprüften Bestandteilen neu zusammengesetzt, nie durchgereicht: Kennung, Startzeit und die
 * datensparsamste Variante des Anbieters (YouTube ohne Cookies, Vimeo `dnt`, Wistia `doNotTrack`, PeerTube ohne P2P).
 *
 * PeerTube und SharePoint laufen auf eigenen Hosts. Sie gelten nur, wenn sie unter *Einstellungen → Performance → Einstellungen →
 * Ladeverhalten* eingetragen sind; ihre Hosts kommen erst dann in `frame-src`.
 *
 * @package CMSv2\Services
 */

declare(strict_types=1);

namespace CMS\Services\EditorJs;

if (!defined('ABSPATH')) {
    exit;
}

final class EmbedProviders
{
    /**
     * Anzeigename, Betreiber für den Hinweis, Dienst-Slug im Cookie-Manager, Art (Beschriftung) und erlaubte iframe-Ziele
     * (Origin und Pfad; der Ausdruck läuft unverändert in PHP und JavaScript).
     *
     * @var array<string, array{name: string, operator: string, service: string, kind: string, frames: list<array{0: string, 1: string}>}>
     */
    public const CATALOG = [
        'youtube' => ['name' => 'YouTube', 'operator' => 'Google Ireland Limited', 'service' => 'youtube', 'kind' => 'video',
            'frames' => [['https://www.youtube-nocookie.com', '^/embed/[A-Za-z0-9_-]{6,20}$']]],
        'vimeo' => ['name' => 'Vimeo', 'operator' => 'Vimeo.com, Inc.', 'service' => 'vimeo', 'kind' => 'video',
            'frames' => [['https://player.vimeo.com', '^/video/[0-9]{1,12}$']]],
        'gmaps' => ['name' => 'Google Maps', 'operator' => 'Google Ireland Limited', 'service' => 'google_maps', 'kind' => 'map',
            'frames' => [['https://www.google.com', '^/maps/embed(?:/v1/(?:place|view|directions|search|streetview))?$']]],
        'dailymotion' => ['name' => 'Dailymotion', 'operator' => 'Dailymotion SA', 'service' => 'dailymotion', 'kind' => 'video',
            'frames' => [['https://geo.dailymotion.com', '^/player\.html$']]],
        'twitch' => ['name' => 'Twitch', 'operator' => 'Twitch Interactive, Inc.', 'service' => 'twitch', 'kind' => 'video',
            'frames' => [['https://player.twitch.tv', '^/$'], ['https://clips.twitch.tv', '^/embed$']]],
        'wistia' => ['name' => 'Wistia', 'operator' => 'Wistia, Inc.', 'service' => 'wistia', 'kind' => 'video',
            'frames' => [['https://fast.wistia.net', '^/embed/iframe/[a-z0-9]{8,12}$']]],
        'loom' => ['name' => 'Loom', 'operator' => 'Loom, Inc.', 'service' => 'loom', 'kind' => 'video',
            'frames' => [['https://www.loom.com', '^/embed/[a-f0-9]{32}$']]],
        'tiktok' => ['name' => 'TikTok', 'operator' => 'TikTok Technology Limited', 'service' => 'tiktok', 'kind' => 'video',
            'frames' => [['https://www.tiktok.com', '^/player/v1/[0-9]{8,25}$']]],
        'facebook' => ['name' => 'Facebook', 'operator' => 'Meta Platforms Ireland Limited', 'service' => 'facebook_video', 'kind' => 'video',
            'frames' => [['https://www.facebook.com', '^/plugins/video\.php$']]],
        'peertube' => ['name' => 'PeerTube', 'operator' => '', 'service' => 'peertube', 'kind' => 'video', 'frames' => []],
        'sharepoint' => ['name' => 'Microsoft Stream (SharePoint)', 'operator' => 'Microsoft Ireland Operations Limited', 'service' => 'ms_stream', 'kind' => 'video', 'frames' => []],
    ];

    /** Pfade der Anbieter auf eigenen Hosts. */
    private const OWN_HOST_PATHS = [
        'peertube' => '^/(?:videos|video-playlists)/embed/[A-Za-z0-9-]{8,64}$',
        'sharepoint' => '^/(?:[A-Za-z0-9._~%-]+/)*_layouts/15/embed\.aspx$',
    ];

    /** Einstellungen mit den eigenen Hosts, je Zeile einer. */
    public const HOST_OPTIONS = ['peertube' => 'embed_peertube_hosts', 'sharepoint' => 'embed_sharepoint_hosts'];

    public const MAX_OWN_HOSTS = 20;

    /**
     * Dienste für den Cookie-Manager (`CookieManagerModule::CURATED_SERVICES`).
     *
     * @var array<string, array{name: string, provider: string, category_slug: string, description: string, patterns: list<string>}>
     */
    public const COOKIE_SERVICES = [
        'youtube' => ['name' => 'YouTube', 'provider' => 'Google', 'category_slug' => 'external_media', 'description' => 'Eingebettete YouTube-Videos.', 'patterns' => ['youtube.com/embed', 'youtu.be/', 'youtube-nocookie.com']],
        'vimeo' => ['name' => 'Vimeo', 'provider' => 'Vimeo', 'category_slug' => 'external_media', 'description' => 'Eingebettete Vimeo-Videos.', 'patterns' => ['player.vimeo.com', 'vimeo.com']],
        'google_maps' => ['name' => 'Google Maps', 'provider' => 'Google', 'category_slug' => 'external_media', 'description' => 'Karten und Standort-Einbindungen.', 'patterns' => ['maps.googleapis.com', 'www.google.com/maps/embed', 'google.com/maps/embed']],
        'dailymotion' => ['name' => 'Dailymotion', 'provider' => 'Dailymotion', 'category_slug' => 'external_media', 'description' => 'Eingebettete Dailymotion-Videos.', 'patterns' => ['geo.dailymotion.com', 'dailymotion.com/embed']],
        'twitch' => ['name' => 'Twitch', 'provider' => 'Twitch', 'category_slug' => 'external_media', 'description' => 'Eingebettete Twitch-Kanäle, Videos und Clips.', 'patterns' => ['player.twitch.tv', 'clips.twitch.tv']],
        'wistia' => ['name' => 'Wistia', 'provider' => 'Wistia', 'category_slug' => 'external_media', 'description' => 'Eingebettete Wistia-Videos.', 'patterns' => ['fast.wistia.net', 'fast.wistia.com']],
        'loom' => ['name' => 'Loom', 'provider' => 'Loom', 'category_slug' => 'external_media', 'description' => 'Eingebettete Loom-Aufnahmen.', 'patterns' => ['loom.com/embed']],
        'tiktok' => ['name' => 'TikTok', 'provider' => 'TikTok', 'category_slug' => 'external_media', 'description' => 'Eingebettete TikTok-Videos.', 'patterns' => ['tiktok.com/player', 'tiktok.com/embed']],
        'facebook_video' => ['name' => 'Facebook-Videos', 'provider' => 'Meta', 'category_slug' => 'external_media', 'description' => 'Eingebettete Facebook-Videos.', 'patterns' => ['facebook.com/plugins/video.php']],
        'peertube' => ['name' => 'PeerTube', 'provider' => 'Betreiber der jeweiligen Instanz', 'category_slug' => 'external_media', 'description' => 'Eingebettete Videos freigegebener PeerTube-Instanzen.', 'patterns' => ['/videos/embed/', '/video-playlists/embed/']],
        'ms_stream' => ['name' => 'Microsoft Stream (SharePoint)', 'provider' => 'Microsoft', 'category_slug' => 'external_media', 'description' => 'Eingebettete Videos aus Microsoft 365.', 'patterns' => ['/_layouts/15/embed.aspx']],
    ];

    /** Origins der festen Anbieter für `frame-src`. @return list<string> */
    public static function frameSources(): array
    {
        $origins = [];
        foreach (self::CATALOG as $provider) {
            foreach ($provider['frames'] as [$origin]) {
                $origins[] = $origin;
            }
        }

        return $origins;
    }

    /** Origins der eingetragenen eigenen Hosts für `frame-src`. @return list<string> */
    public static function ownFrameSources(): array
    {
        return array_map(static fn (string $host): string => 'https://' . $host, array_values(array_unique(array_merge(self::hosts('peertube'), self::hosts('sharepoint')))));
    }

    /** Freigabeliste für die Prüfung im Browser. @return list<array{0: string, 1: string}> */
    public static function allowedFrames(): array
    {
        $frames = array_merge(...array_column(self::CATALOG, 'frames'));
        foreach (self::OWN_HOST_PATHS as $provider => $path) {
            foreach (self::hosts($provider) as $host) {
                $frames[] = ['https://' . $host, $path];
            }
        }

        return $frames;
    }

    /** Eingetragene Hosts eines Anbieters. @return list<string> */
    public static function hosts(string $provider): array
    {
        $option = self::HOST_OPTIONS[$provider] ?? '';
        if ($option === '' || !function_exists('get_option')) {
            return [];
        }

        return self::parseHosts($provider, (string) get_option($option, ''))['hosts'];
    }

    /**
     * Liest Hosts aus einem Textfeld, je Zeile einen; eine ganze Adresse wird auf ihren Host gekürzt.
     *
     * @return array{hosts: list<string>, invalid: list<string>}
     */
    public static function parseHosts(string $provider, string $text): array
    {
        $hosts = [];
        $invalid = [];
        foreach (preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            $host = strtolower((string) preg_replace('#^https://#i', '', $entry));
            $host = (string) preg_replace('#[/?\#].*$#s', '', $host);
            $valid = strlen($host) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $host) === 1
                && ($provider !== 'sharepoint' || preg_match('/^[a-z0-9-]+\.sharepoint\.(?:com|us|cn|de)$/', $host) === 1);
            if ($valid) {
                $hosts[$host] = true;
            } else {
                $invalid[] = $entry;
            }
        }

        return ['hosts' => array_map('strval', array_keys($hosts)), 'invalid' => $invalid];
    }

    /**
     * Erkennt den Anbieter einer Adresse und baut die datensparsame iframe-Adresse.
     *
     * @param bool $pages auch Adressen aus der Adresszeile oder dem Teilen-Dialog, nicht nur Einbettungsadressen
     * @param int $start Startzeit in Sekunden; 0 übernimmt die Startzeit der Adresse
     * @return array{provider: string, src: string}|null
     */
    public static function resolve(string $url, bool $pages = false, int $start = 0): ?array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 4000 || preg_match('/[\s"\'<>\\\\]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        if (!is_array($parts) || ($scheme !== 'https' && !($pages && $scheme === 'http')) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        $rawQuery = (string) ($parts['query'] ?? '');
        parse_str($rawQuery, $parsed);
        $query = array_filter($parsed, 'is_string');
        $site = (string) preg_replace('/^(?:www|m)\./', '', $host);

        $match = match (true) {
            in_array($site, ['youtube.com', 'youtu.be', 'youtube-nocookie.com'], true) => ['youtube', self::youtube($site, $path, $query, $pages, $start)],
            $host === 'player.vimeo.com', $site === 'vimeo.com' => ['vimeo', self::vimeo($host, $path, $query, (string) ($parts['fragment'] ?? ''), $pages, $start)],
            $host === 'www.google.com', $host === 'maps.google.com' => ['gmaps', $scheme === 'https' ? self::maps($path, $query, $rawQuery) : null],
            in_array($site, ['dailymotion.com', 'geo.dailymotion.com', 'dai.ly'], true) => ['dailymotion', self::dailymotion($site, $path, $query, $pages, $start)],
            in_array($site, ['twitch.tv', 'player.twitch.tv', 'clips.twitch.tv'], true) => ['twitch', self::twitch($site, $path, $query, $pages, $start)],
            preg_match('/(?:^|\.)wistia\.(?:com|net)$/', $host) === 1 => ['wistia', self::wistia($path, $query, $pages, $start)],
            $site === 'loom.com' => ['loom', self::loom($path, $query, $pages, $start)],
            $site === 'tiktok.com' => ['tiktok', self::tiktok($path, $pages)],
            $site === 'facebook.com' => ['facebook', self::facebook($path, $query, $pages, $start)],
            in_array($host, self::hosts('peertube'), true) => ['peertube', self::peertube($host, $path, $query, $pages, $start)],
            in_array($host, self::hosts('sharepoint'), true) => ['sharepoint', self::sharepoint($host, $path, $query)],
            default => ['', null],
        };

        return $match[1] !== null ? ['provider' => $match[0], 'src' => $match[1]] : null;
    }

    /** Hochformat laut Adresse: Shorts, Reels und TikTok. */
    public static function isPortrait(string $url): bool
    {
        return preg_match('#^https?://(?:(?:www|m)\.)?(?:youtube\.com/shorts/|facebook\.com/reel/|tiktok\.com/)#i', trim($url)) === 1;
    }

    /** Sekunden aus „90“, „90s“, „1m30s“, „1h2m3s“, „1:30“ oder „1:02:03“; 0, wenn nichts davon passt. */
    public static function seconds(string $value): int
    {
        $value = strtolower(trim($value));
        if (preg_match('/^(?:(\d{1,2}):)?(\d{1,3}):([0-5]\d)$/', $value, $m) === 1) {
            return min(359999, (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3]);
        }
        if ($value === '' || preg_match('/^(?:(\d{1,2})h)?(?:(\d{1,4})m)?(?:(\d{1,6})(?:\.\d+)?s?)?$/', $value, $m) !== 1) {
            return 0;
        }

        return min(359999, (int) ($m[1] ?? 0) * 3600 + (int) ($m[2] ?? 0) * 60 + (int) ($m[3] ?? 0));
    }

    /** @param array<string, string> $query */
    private static function youtube(string $site, string $path, array $query, bool $pages, int $start): ?string
    {
        $id = '';
        $list = preg_match('/^[A-Za-z0-9_-]{10,64}$/', $query['list'] ?? '') === 1 ? $query['list'] : '';
        if ($site !== 'youtu.be' && preg_match('#^/embed/([A-Za-z0-9_-]{6,20})/?$#', $path, $m) === 1) {
            $id = $m[1];
            if ($id !== 'videoseries') {
                $list = '';
            }
        } elseif ($pages) {
            if ($site === 'youtu.be') {
                $id = trim($path, '/');
            } elseif ($path === '/watch') {
                $id = $query['v'] ?? '';
            } elseif (preg_match('#^/(?:shorts|live)/([A-Za-z0-9_-]+)/?$#', $path, $m) === 1) {
                $id = $m[1];
            } elseif ($path === '/playlist') {
                $id = 'videoseries';
            }
            if ($id !== 'videoseries' && !str_starts_with($list, 'PL')) {
                // Automatische Mixe (RD…) und persönliche Listen (WL, LL) lassen sich nicht einbetten.
                $list = '';
            }
        }
        if (preg_match('/^[A-Za-z0-9_-]{6,20}$/', $id) !== 1 || ($id === 'videoseries' && $list === '')) {
            return null;
        }

        return self::build('https://www.youtube-nocookie.com/embed/' . $id, [
            'list' => $list,
            'start' => $start ?: self::seconds($query['start'] ?? ($pages ? $query['t'] ?? '' : '')),
        ]);
    }

    /** @param array<string, string> $query */
    private static function vimeo(string $host, string $path, array $query, string $fragment, bool $pages, int $start): ?string
    {
        $hash = $query['h'] ?? '';
        if ($host === 'player.vimeo.com') {
            $found = preg_match('#^/video/(\d{1,12})/?$#', $path, $m) === 1;
        } else {
            $found = $pages && preg_match('#^/(?:channels/[A-Za-z0-9_-]+/|groups/[A-Za-z0-9_-]+/videos/|(?:showcase|album)/\d+/video/)?(\d{1,12})(?:/([A-Za-z0-9]{1,32}))?/?$#', $path, $m) === 1;
            $hash = $m[2] ?? $hash;
        }
        if (!$found) {
            return null;
        }
        $start = $start ?: (preg_match('/^t=([0-9hms]+)$/', $fragment, $time) === 1 ? self::seconds($time[1]) : 0);

        return self::build('https://player.vimeo.com/video/' . $m[1], ['h' => preg_match('/^[A-Za-z0-9]{1,32}$/', $hash) === 1 ? $hash : '', 'dnt' => 1])
            . ($start > 0 ? '#t=' . $start . 's' : '');
    }

    /** @param array<string, string> $query */
    private static function maps(string $path, array $query, string $rawQuery): ?string
    {
        // Nur die Zeichen, die Maps-Einbettungen verwenden (pb-Kette mit „!“, Embed-API mit key/q/center/zoom).
        if (preg_match('#^/maps/embed(/v1/(?:place|view|directions|search|streetview))?/?$#', $path, $m) !== 1
            || $rawQuery === '' || strlen($rawQuery) > 2000 || preg_match('/^[A-Za-z0-9!._~%:*+,;=&@\/-]+$/', $rawQuery) !== 1
            || (($m[1] ?? '') === '' && !isset($query['pb']))) {
            return null;
        }

        return 'https://www.google.com/maps/embed' . ($m[1] ?? '') . '?' . $rawQuery;
    }

    /** @param array<string, string> $query */
    private static function dailymotion(string $site, string $path, array $query, bool $pages, int $start): ?string
    {
        $id = match (true) {
            $site === 'geo.dailymotion.com' => preg_match('#^/player(?:/[A-Za-z0-9]+)?\.html$#', $path) === 1 ? $query['video'] ?? '' : '',
            preg_match('#^/embed/video/([A-Za-z0-9]+)/?$#', $path, $m) === 1 => $m[1],
            $pages && $site === 'dai.ly' => trim($path, '/'),
            $pages && preg_match('#^/video/([A-Za-z0-9]+)(?:_[^/]*)?/?$#', $path, $m) === 1 => $m[1],
            default => '',
        };

        return preg_match('/^[A-Za-z0-9]{5,20}$/', $id) === 1
            ? self::build('https://geo.dailymotion.com/player.html', ['video' => $id, 'startTime' => $start ?: self::seconds($query['startTime'] ?? $query['start'] ?? '')])
            : null;
    }

    /** @param array<string, string> $query */
    private static function twitch(string $site, string $path, array $query, bool $pages, int $start): ?string
    {
        $video = $channel = $clip = '';
        if ($site === 'player.twitch.tv') {
            $video = $query['video'] ?? '';
            $channel = $query['channel'] ?? '';
        } elseif ($site === 'clips.twitch.tv') {
            $clip = $path === '/embed' ? $query['clip'] ?? '' : ($pages ? trim($path, '/') : '');
        } elseif ($pages && preg_match('#^/videos/(\d+)/?$#', $path, $m) === 1) {
            $video = $m[1];
        } elseif ($pages && preg_match('#^/[A-Za-z0-9_]+/clip/([A-Za-z0-9_-]+)/?$#', $path, $m) === 1) {
            $clip = $m[1];
        } elseif ($pages && preg_match('#^/([A-Za-z0-9_]+)/?$#', $path, $m) === 1
            && !in_array(strtolower($m[1]), ['directory', 'downloads', 'jobs', 'login', 'signup', 'settings', 'subscriptions', 'search', 'store', 'turbo', 'videos', 'wallet'], true)) {
            $channel = $m[1];
        }

        $target = match (true) {
            preg_match('/^v?(\d{5,15})$/', $video, $m) === 1 => ['https://player.twitch.tv/', ['video' => $m[1], 'time' => self::twitchTime($start ?: self::seconds($query['t'] ?? $query['time'] ?? ''))]],
            preg_match('/^[A-Za-z0-9_]{3,25}$/', $channel) === 1 => ['https://player.twitch.tv/', ['channel' => strtolower($channel)]],
            preg_match('/^[A-Za-z0-9_-]{5,100}$/', $clip) === 1 => ['https://clips.twitch.tv/embed', ['clip' => $clip]],
            default => null,
        };
        $own = self::siteHost();
        if ($target === null || $own === '') {
            return null;
        }

        // Twitch spielt nur auf den Hosts ab, die als `parent` genannt sind; ohne Angabe startet der Player von selbst.
        return self::build($target[0], $target[1] + ['autoplay' => 'false']) . '&parent=' . $own
            . '&parent=' . (str_starts_with($own, 'www.') ? substr($own, 4) : 'www.' . $own);
    }

    private static function twitchTime(int $seconds): string
    {
        return $seconds > 0 ? intdiv($seconds, 3600) . 'h' . intdiv($seconds % 3600, 60) . 'm' . ($seconds % 60) . 's' : '';
    }

    /** @param array<string, string> $query */
    private static function wistia(string $path, array $query, bool $pages, int $start): ?string
    {
        if (preg_match('#^/embed/iframe/([a-z0-9]{8,12})/?$#', $path, $m) !== 1 && !($pages && preg_match('#^/(?:medias|embed/medias)/([a-z0-9]{8,12})/?$#', $path, $m) === 1)) {
            return null;
        }

        return self::build('https://fast.wistia.net/embed/iframe/' . $m[1], ['doNotTrack' => 'true', 'time' => $start ?: self::seconds($query['time'] ?? '')]);
    }

    /** @param array<string, string> $query */
    private static function loom(string $path, array $query, bool $pages, int $start): ?string
    {
        return preg_match('#^/' . ($pages ? '(?:embed|share)' : 'embed') . '/(?:[A-Za-z0-9-]+-)?([a-f0-9]{32})/?$#', $path, $m) === 1
            ? self::build('https://www.loom.com/embed/' . $m[1], ['t' => $start ?: self::seconds($query['t'] ?? '')])
            : null;
    }

    private static function tiktok(string $path, bool $pages): ?string
    {
        return preg_match('#^/(?:player/v1|embed(?:/v[123])?)/(\d{8,25})/?$#', $path, $m) === 1
            || ($pages && preg_match('#^/@[A-Za-z0-9._-]+/video/(\d{8,25})/?$#', $path, $m) === 1)
            ? 'https://www.tiktok.com/player/v1/' . $m[1]
            : null;
    }

    /** @param array<string, string> $query */
    private static function facebook(string $path, array $query, bool $pages, int $start): ?string
    {
        if ($path === '/plugins/video.php') {
            $target = parse_url($query['href'] ?? '');
            if (!is_array($target) || preg_match('/^(?:(?:www|m)\.)?facebook\.com$/i', (string) ($target['host'] ?? '')) !== 1) {
                return null;
            }
            $path = (string) ($target['path'] ?? '');
            parse_str((string) ($target['query'] ?? ''), $inner);
            $start = $start ?: self::seconds($query['t'] ?? '');
            $query = array_filter($inner, 'is_string');
        } elseif (!$pages) {
            return null;
        }

        $video = match (true) {
            preg_match('#^/watch/?$#', $path) === 1 && preg_match('/^\d{5,25}$/', $query['v'] ?? '') === 1 => '/watch/?v=' . $query['v'],
            preg_match('#^/reel/(\d{5,25})/?$#', $path, $m) === 1 => '/reel/' . $m[1] . '/',
            preg_match('#^/([A-Za-z0-9.]{2,80})/videos/(?:[^/]+/)?(\d{5,25})/?$#', $path, $m) === 1 => '/' . $m[1] . '/videos/' . $m[2] . '/',
            default => '',
        };

        return $video !== ''
            ? self::build('https://www.facebook.com/plugins/video.php', ['href' => rawurlencode('https://www.facebook.com' . $video), 'show_text' => 'false', 't' => $start])
            : null;
    }

    /** @param array<string, string> $query */
    private static function peertube(string $host, string $path, array $query, bool $pages, int $start): ?string
    {
        if (preg_match('#^/(videos|video-playlists)/embed/([A-Za-z0-9-]{8,64})/?$#', $path, $m) === 1) {
            [$kind, $id] = [$m[1], $m[2]];
        } elseif ($pages && preg_match('#^/(?:w|videos/watch)/(p/|playlist/)?([A-Za-z0-9-]{8,64})/?$#', $path, $m) === 1) {
            [$kind, $id] = [$m[1] !== '' ? 'video-playlists' : 'videos', $m[2]];
        } else {
            return null;
        }
        $start = $start ?: self::seconds($query['start'] ?? '');

        // Mit P2P sähen andere Zuschauer die IP-Adresse des Besuchers.
        return self::build('https://' . $host . '/' . $kind . '/embed/' . $id, ['start' => $start > 0 ? $start . 's' : '', 'p2p' => '0']);
    }

    /** @param array<string, string> $query */
    private static function sharepoint(string $host, string $path, array $query): ?string
    {
        $lower = array_change_key_case($query);
        if (preg_match('#' . self::OWN_HOST_PATHS['sharepoint'] . '#', $path) !== 1 || str_contains($path, '..')
            || preg_match('/^\{?([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\}?$/i', $lower['uniqueid'] ?? '', $m) !== 1) {
            return null;
        }

        return self::build('https://' . $host . $path, ['UniqueId' => strtolower($m[1])]);
    }

    /**
     * Hängt Parameter an; leere Werte und 0 fallen weg. Die Werte sind bereits geprüft bzw. kodiert.
     *
     * @param array<string, int|string> $parameters
     */
    private static function build(string $base, array $parameters): string
    {
        $pairs = [];
        foreach ($parameters as $name => $value) {
            if ($value !== '' && $value !== 0) {
                $pairs[] = $name . '=' . $value;
            }
        }

        return $base . ($pairs !== [] ? '?' . implode('&', $pairs) : '');
    }

    private static function siteHost(): string
    {
        $host = strtolower((string) parse_url(defined('SITE_URL') ? (string) SITE_URL : '', PHP_URL_HOST));

        return preg_match('/^[a-z0-9.-]+$/', $host) === 1 ? $host : '';
    }
}
