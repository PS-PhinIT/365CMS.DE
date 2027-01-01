<?php
/**
 * Beitragsliste einer Kampagne als HTML und Text (4.5.1).
 *
 * Nur Überschriften, Absätze, Listen, Links und Bilder: Der Purifier entfernt Stile, die Gestaltung kommt aus dem Mail-Layout. Bilder
 * sind JPEG-Kopien mit höchstens IMAGE_WIDTH Pixeln Breite unter `uploads/newsletter/`, weil ältere Mailprogramme WebP und AVIF nicht
 * anzeigen. Ohne Bilder bleibt alles lesbar.
 *
 * Filter: `cms_newsletter_digest_html` (HTML der Liste, Beiträge, Auswahl).
 *
 * @package CMS\Services\Newsletter
 */

declare(strict_types=1);

namespace CMS\Services\Newsletter;

use CMS\Hooks;
use CMS\Services\ImageService;
use CMS\Services\MediaDeliveryService;

if (!defined('ABSPATH')) {
    exit;
}

final class NewsletterDigestRenderer
{
    public const IMAGE_WIDTH = 560;
    public const IMAGE_FOLDER = 'newsletter';
    /** Ab dieser Länge folgen nur noch Titel: NewsletterRepository::html() kürzt Inhalte bei 200.000 Zeichen. */
    private const DETAIL_LIMIT = 110000;
    /** Sekunden, die ein Lauf höchstens Bilder umrechnet; danach gilt das Original, soweit es mailtauglich ist. */
    private const IMAGE_SECONDS = 15;

    /**
     * @param array<string, mixed> $config
     * @param list<array<string, mixed>> $posts
     * @return array{html: string, text: string}
     */
    public static function render(array $config, array $posts, int $total): array
    {
        $locale = (string) $config['lang'];
        $posts = array_map(self::prepare(...), $posts);
        $images = $config['images'] && $config['mode'] === 'excerpt' ? self::images($posts) : [];
        $groups = $config['group'] ? self::groups($posts, $locale) : ['' => array_keys($posts)];
        $html = $text = '';
        if ($config['template'] === 'month' && $posts !== []) {
            [$html, $text] = self::summary($posts, $total, $locale);
        }
        $heading = $config['group'] ? 'h3' : 'h2';
        foreach ($groups as $name => $indexes) {
            if ($config['group']) {
                $html .= '<h2>' . self::e((string) $name) . "</h2>\n";
                $text .= mb_strtoupper((string) $name) . "\n\n";
            }
            $open = false;
            foreach ($indexes as $index) {
                $post = $posts[$index];
                $date = NewsletterI18n::date((string) $post['date'], $locale);
                $link = '<a href="' . self::e($post['url']) . '">' . self::e($post['title']) . '</a>';
                $short = $config['mode'] === 'title' || strlen($html) > self::DETAIL_LIMIT;
                if ($short !== $open) {
                    $html .= $short ? "<ul>\n" : "</ul>\n";
                    $open = $short;
                }
                if ($short) {
                    $html .= '<li>' . $link . ($date !== '' ? ' (' . self::e($date) . ')' : '') . "</li>\n";
                    $text .= '- ' . $post['title'] . ($date !== '' ? ' (' . $date . ')' : '') . "\n  " . $post['url'] . "\n";
                    continue;
                }
                $meta = implode(' · ', array_filter([$date, $config['group'] ? '' : $post['category']], static fn (string $part): bool => $part !== ''));
                $html .= "<{$heading}>{$link}</{$heading}>\n"
                    . (isset($images[$index]) ? '<p><a href="' . self::e($post['url']) . '"><img src="' . self::e($images[$index]['src']) . '" alt="' . self::e($post['image_alt'] !== '' ? $post['image_alt'] : $post['title']) . '" width="' . $images[$index]['width'] . '"' . ($images[$index]['height'] > 0 ? ' height="' . $images[$index]['height'] . '"' : '') . "></a></p>\n" : '')
                    . '<p>' . ($meta !== '' ? '<em>' . self::e($meta) . '</em><br>' : '') . ($post['excerpt'] !== '' ? self::e($post['excerpt']) . ' ' : '')
                    . '<a href="' . self::e($post['url']) . '">' . self::e(NewsletterI18n::t('newsletter.digest.read_more', $locale)) . "</a></p>\n";
                $text .= $post['title'] . "\n" . ($meta !== '' ? $meta . "\n" : '') . ($post['excerpt'] !== '' ? $post['excerpt'] . "\n" : '') . $post['url'] . "\n\n";
            }
            if ($open) {
                $html .= "</ul>\n";
                $text .= "\n";
            }
        }
        if ($total > count($posts) && $posts !== []) {
            $more = NewsletterI18n::t('newsletter.digest.more_posts', $locale, $total - count($posts));
            $url = NewsletterI18n::url('/blog', $locale);
            $html .= '<p><a href="' . self::e($url) . '">' . self::e($more) . "</a></p>\n";
            $text .= $more . "\n" . $url . "\n";
        }
        $filtered = Hooks::applyFilters('cms_newsletter_digest_html', $html, $posts, $config);

        return ['html' => is_string($filtered) ? $filtered : $html, 'text' => trim($text)];
    }

    /** Pfad eines Bildes unter `uploads/`, leer bei fremden, geschützten und versteckten Dateien. */
    public static function uploadPath(string $url): string
    {
        $url = trim($url);
        $site = rtrim((string) SITE_URL, '/');
        if (str_starts_with($url, $site . '/')) {
            $url = substr($url, strlen($site));
        }
        if (str_starts_with($url, '/media-file?')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $path = is_string($query['path'] ?? null) ? $query['path'] : '';
        } elseif (str_starts_with(ltrim($url, '/'), 'uploads/')) {
            $path = rawurldecode(substr((string) strtok(ltrim($url, '/'), '?#'), strlen('uploads/')));
        } else {
            return '';
        }
        $path = ltrim(str_replace('\\', '/', $path), '/');

        return preg_match('#(?:^|/)\.|^(?:member|import)/|[\x00-\x1F]#i', $path) === 1 ? '' : $path;
    }

    /** Texte und Adresse so, dass sie weder Platzhalter noch Markierung sein können. */
    private static function prepare(array $post): array
    {
        foreach (['title', 'excerpt', 'category', 'image_alt'] as $field) {
            $post[$field] = NewsletterDigest::inert((string) $post[$field]);
        }
        $post['url'] = str_replace(['{', '}'], ['%7B', '%7D'], (string) $post['url']);

        return $post;
    }

    /** @return array<string, list<int>> Name der Kategorie => Nummern in `$posts`; Beiträge ohne Kategorie zuletzt */
    private static function groups(array $posts, string $locale): array
    {
        $none = NewsletterI18n::t('newsletter.digest.no_category', $locale);
        $groups = $order = [];
        foreach ($posts as $index => $post) {
            $name = $post['category'] !== '' ? $post['category'] : $none;
            $groups[$name][] = $index;
            $order[$name] ??= [$post['category'] === '', (int) $post['category_order'], mb_strtolower($name)];
        }
        uksort($groups, static fn (int|string $a, int|string $b): int => $order[$a] <=> $order[$b]);

        return $groups;
    }

    /** @return array{0: string, 1: string} Zahlen des Monats als HTML und Text */
    private static function summary(array $posts, int $total, string $locale): array
    {
        $lines = [NewsletterI18n::t($total === 1 ? 'newsletter.digest.summary_one' : 'newsletter.digest.summary_many', $locale, $total)];
        foreach (self::groups($posts, $locale) as $name => $indexes) {
            $lines[] = $name . ': ' . count($indexes);
        }
        $top = array_reduce($posts, static fn (?array $best, array $post): ?array => (int) $post['views'] > (int) ($best['views'] ?? 0) ? $post : $best);
        $html = '<p><strong>' . self::e(array_shift($lines)) . "</strong></p>\n";
        $text = NewsletterI18n::t($total === 1 ? 'newsletter.digest.summary_one' : 'newsletter.digest.summary_many', $locale, $total) . "\n";
        if (count($lines) > 1) {
            $html .= '<ul><li>' . implode('</li><li>', array_map(self::e(...), $lines)) . "</li></ul>\n";
            $text .= '- ' . implode("\n- ", $lines) . "\n";
        }
        if ($top !== null && count($posts) > 1) {
            $label = NewsletterI18n::t('newsletter.digest.most_read', $locale);
            $html .= '<p>' . self::e($label) . ' <a href="' . self::e($top['url']) . '">' . self::e($top['title']) . "</a></p>\n";
            $text .= $label . ' ' . $top['title'] . "\n";
        }

        return [$html, $text . "\n"];
    }

    /**
     * @param list<array<string, mixed>> $posts
     * @return array<int, array{src: string, width: int, height: int}>
     */
    private static function images(array $posts): array
    {
        $until = microtime(true) + self::IMAGE_SECONDS;
        $images = $known = [];
        foreach ($posts as $index => $post) {
            $source = trim((string) $post['image']);
            if ($source === '') {
                continue;
            }
            $known[$source] ??= self::image($source, microtime(true) < $until) ?? false;
            if ($known[$source] !== false) {
                $images[$index] = $known[$source];
            }
        }

        return $images;
    }

    /** @return array{src: string, width: int, height: int}|null */
    private static function image(string $source, bool $convert): ?array
    {
        $path = self::uploadPath($source);
        if ($path === '') {
            // Fremde Adresse: Größe unbekannt, nur Formate, die jedes Mailprogramm anzeigt.
            $foreign = !str_starts_with($source, rtrim((string) SITE_URL, '/') . '/') && preg_match('#^https://[^\s{}]+\.(?:jpe?g|png|gif)(?:\?[^\s{}]*)?$#i', $source) === 1;

            return $foreign ? ['src' => $source, 'width' => self::IMAGE_WIDTH, 'height' => 0] : null;
        }
        $path = MediaDeliveryService::getInstance()->findStandIn($path) ?? '';
        $file = rtrim((string) UPLOAD_PATH, '/\\') . '/' . $path;
        if ($path === '' || !is_file($file) || preg_match('/\.(?:jpe?g|png|gif|webp|avif)$/i', $path) !== 1) {
            return null;
        }
        $copy = self::IMAGE_FOLDER . '/' . substr(hash('sha256', $path . '|' . filesize($file) . '|' . filemtime($file)), 0, 24) . '.jpg';
        $target = rtrim((string) UPLOAD_PATH, '/\\') . '/' . $copy;
        if (is_file($target) || ($convert && self::convert($file, $target))) {
            $path = $copy;
            $file = $target;
        } elseif (preg_match('/\.(?:jpe?g|png|gif)$/i', $path) !== 1) {
            return null;
        }
        $size = @getimagesize($file);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return null;
        }
        $width = min(self::IMAGE_WIDTH, $size[0]);
        $url = MediaDeliveryService::getInstance()->buildAccessUrl($path, true);

        return [
            'src' => str_replace(['{', '}'], ['%7B', '%7D'], str_starts_with($url, '/') ? rtrim((string) SITE_URL, '/') . $url : $url),
            'width' => $width,
            'height' => max(1, (int) round($size[1] * $width / $size[0])),
        ];
    }

    /** Verkleinerte JPEG-Kopie; durchsichtige Flächen werden weiß. */
    private static function convert(string $file, string $target): bool
    {
        $folder = dirname($target);
        if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
            return false;
        }
        $temporary = $target . '.' . bin2hex(random_bytes(4)) . '.' . (preg_match('/\.jpe?g$/i', $file) === 1 ? 'jpg' : 'png');
        try {
            if (ImageService::getInstance()->resize($file, self::IMAGE_WIDTH, self::IMAGE_WIDTH * 2, $temporary) === null) {
                return false;
            }
            $image = @imagecreatefromstring((string) file_get_contents($temporary));
            if (!$image instanceof \GdImage) {
                return false;
            }
            $canvas = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
            imagecopy($canvas, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

            return imagejpeg($canvas, $temporary, 80) && rename($temporary, $target);
        } catch (\Throwable) {
            return false;
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function e(int|string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}
