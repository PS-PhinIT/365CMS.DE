<?php
/**
 * Fokuspunkt und Fassungsnummer in der fertigen Seite (4.4.1).
 *
 * Bilder kommen aus Editor, Theme, Feldern und Plugins. Statt jede Ausgabestelle anzupassen, ergänzt diese Klasse die fertige
 * HTML-Antwort der Website (nicht des Adminbereichs):
 * - `<img>` mit Fokuspunkt erhält `--cms-focus: X% Y%`. Regeln mit `object-fit: cover` lesen den Wert über
 *   `object-position: var(--cms-focus, 50% 50%)`; ganz gezeigte Bilder bleiben unberührt.
 * - Adressen ersetzter Dateien erhalten `?v=<Zeit>`, damit Browser nicht die alte Fassung aus dem Cache zeigen.
 *
 * Ohne Fokuspunkt und ohne ersetzte Datei bleibt die Antwort unverändert und kostet einen Cache-Zugriff.
 *
 * @package CMSv2\Core\Http
 */

declare(strict_types=1);

namespace CMS\Http;

use CMS\Services\Media\MediaPresentation;

if (!defined('ABSPATH')) {
    exit;
}

final class MediaOutputRewriter
{
    private const string TAGS = '~<(script|style|textarea|title|template)\b[^>]*+>|<(?:img|source|video|audio|link|a)\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~i';
    /** Jedes Attribut mit Wert in Anführungszeichen; so zählt nie Text, der innerhalb eines anderen Werts steht. */
    private const string ATTRIBUTES = '~((?:\s|/|(?<=["\']))([^\s"\'>/=]++)\s*=\s*)("[^"]*+"|\'[^\']*+\')~';
    private const array URL_ATTRIBUTES = ['src', 'srcset', 'imagesrcset', 'data-src', 'data-srcset', 'poster', 'href'];

    public static function process(string $html): string
    {
        if (!defined('CMS_MODE') || CMS_MODE !== 'web' || !defined('UPLOAD_URL') || !defined('SITE_URL')) {
            return $html;
        }
        try {
            $entries = MediaPresentation::entries();

            return $entries === [] ? $html : self::rewrite($html, (string) UPLOAD_URL, (string) SITE_URL, MediaPresentation::forPath(...));
        } catch (\Throwable) {
            return $html;
        }
    }

    /** @param callable(string): array{f?: string, v?: int} $lookup Pfad unter `uploads/` → Angaben */
    public static function rewrite(string $html, string $uploadUrl, string $siteUrl, callable $lookup): string
    {
        $path = '/' . trim((string) parse_url($uploadUrl, PHP_URL_PATH), '/') . '/';
        if (stripos($html, $path) === false && stripos($html, '/media-file?') === false) {
            return $html;
        }
        $urls = self::urlPattern($path, $uploadUrl, $siteUrl);
        $out = '';
        $pos = 0;
        while (preg_match(self::TAGS, $html, $match, PREG_OFFSET_CAPTURE, $pos) === 1) {
            [$tag, $at] = $match[0];
            $out .= substr($html, $pos, $at - $pos);
            $pos = $at + strlen($tag);
            $raw = strtolower($match[1][0] ?? '');
            if ($raw !== '') {
                // Inhalte von Skripten, Vorlagen und Textfeldern bleiben, wie sie sind.
                $close = stripos($html, '</' . $raw, $pos);
                $close = $close === false ? strlen($html) : $close;
                $out .= $tag . substr($html, $pos, $close - $pos);
                $pos = $close;
                continue;
            }
            $out .= self::rewriteTag($tag, $urls, $lookup);
        }
        if (preg_last_error() !== PREG_NO_ERROR) {
            return $html;
        }

        return $out . substr($html, $pos);
    }

    /** Direkte Adressen unter `uploads/` (Gruppe 1) und die geschützte Auslieferung `/media-file?path=…` (Gruppe 2). */
    private static function urlPattern(string $path, string $uploadUrl, string $siteUrl): string
    {
        $delivery = rtrim((string) parse_url($siteUrl, PHP_URL_PATH), '/') . '/media-file';
        $hosts = array_unique(array_filter([
            strtolower((string) parse_url($uploadUrl, PHP_URL_HOST)),
            strtolower((string) parse_url($siteUrl, PHP_URL_HOST)),
        ]));
        $hosts = implode('|', array_map(static fn (string $host): string => preg_quote($host, '~'), $hosts));

        return '~(?<![^\s"\',])(?:(?:https?:)?//(?:' . ($hosts !== '' ? $hosts : '(?!)') . ')(?::\d+)?)?(?:' . preg_quote($path, '~') . '([^\s"\'<>?#,]++)'
            . '|' . preg_quote($delivery, '~') . '\?(?:[^\s"\'<>#,]*?&(?:amp;)?)?path=([^\s"\'<>#,&]++)[^\s"\'<>#,]*+)(?=[\s"\',]|$)~i';
    }

    /** @param callable(string): array{f?: string, v?: int} $lookup */
    private static function rewriteTag(string $tag, string $urls, callable $lookup): string
    {
        $focus = '';
        $isImage = strncasecmp($tag, '<img', 4) === 0;
        $changed = preg_replace_callback(self::ATTRIBUTES, static function (array $attribute) use ($urls, $lookup, $isImage, &$focus): string {
            if (!in_array(strtolower($attribute[2]), self::URL_ATTRIBUTES, true)) {
                return $attribute[0];
            }

            return $attribute[1] . preg_replace_callback($urls, static function (array $url) use ($lookup, $isImage, &$focus): string {
                $delivered = ($url[2] ?? '') !== '';
                $raw = html_entity_decode($delivered ? $url[2] : $url[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $entry = $lookup($delivered ? urldecode($raw) : rawurldecode($raw));
                if ($isImage && $focus === '') {
                    $focus = (string) ($entry['f'] ?? '');
                }

                return $url[0] . (isset($entry['v']) ? ($delivered ? '&amp;v=' : '?v=') . (int) $entry['v'] : '');
            }, $attribute[3]);
        }, $tag);
        if (!is_string($changed)) {
            return $tag;
        }
        if ($focus === '' || preg_match('/^\d{1,3}% \d{1,3}%$/', $focus) !== 1) {
            return $changed;
        }
        $declaration = '--cms-focus:' . $focus;
        // Vorhandenes style-Attribut ergänzen, sonst eines anlegen; `InlineStyleRewriter` macht daraus eine Klasse (CSP).
        $found = false;
        $styled = preg_replace_callback(self::ATTRIBUTES, static function (array $attribute) use ($declaration, &$found): string {
            if ($found || strtolower($attribute[2]) !== 'style') {
                return $attribute[0];
            }
            $found = true;

            return $attribute[1] . $attribute[3][0] . $declaration . ';' . substr($attribute[3], 1);
        }, $changed);

        return $found && is_string($styled) ? $styled : substr_replace($changed, ' style="' . $declaration . '"', 4, 0);
    }
}
