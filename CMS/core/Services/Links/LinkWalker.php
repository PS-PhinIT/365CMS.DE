<?php
/**
 * Links in einem gespeicherten Inhalt finden und ersetzen (4.4.0, V44-15): Editor.js-JSON, HTML, Einstellungen von Hub-Sites.
 *
 * Suchen und Ersetzen laufen über denselben Weg, damit nur ersetzt wird, was der Bericht auch zeigt. Ohne Änderung kommt der
 * Text unverändert zurück.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkWalker
{
    /** Block Editor: `url` ist nur bei der Schaltfläche ein Link, sonst eine Bild- oder Videoadresse. */
    public const CONTENT = 'content';
    /** Karten und Einstellungen einer Hub-Site: jedes Feld `url`, `…_url` und `…_link` ist ein Link. */
    public const SETTINGS = 'settings';

    private const URL_LINK_BLOCKS = ['button'];
    private const FILE_KEYS = ['url', 'src', 'file', 'poster'];
    private const MAX_DEPTH = 32;

    private bool $changed = false;

    /** @param \Closure(string $url, string $text): ?string $visit neue Adresse oder null */
    private function __construct(private readonly \Closure $visit, private readonly string $mode)
    {
    }

    /** @param \Closure(string $url, string $text): ?string $visit neue Adresse oder null */
    public static function walk(string $value, \Closure $visit, string $mode = self::CONTENT): string
    {
        if (trim($value) === '') {
            return $value;
        }
        $walker = new self($visit, $mode);
        $result = $walker->text($value, 0);

        return $walker->changed ? $result : $value;
    }

    private function text(string $value, int $depth): string
    {
        $trimmed = ltrim($value);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            // Objekte statt Arrays: Sonst würde aus einem leeren `{}` beim Speichern `[]`.
            $decoded = json_decode($value);
            if (is_object($decoded) || is_array($decoded)) {
                $before = $this->changed;
                $this->changed = false;
                $decoded = $this->node($decoded, '', $depth + 1);
                $changed = $this->changed;
                $this->changed = $before || $changed;

                return $changed ? (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) : $value;
            }
        }

        return $this->html($value);
    }

    private function node(object|array $node, string $block, int $depth): object|array
    {
        if ($depth > self::MAX_DEPTH) {
            return $node;
        }
        if (is_object($node) && is_string($node->type ?? null) && isset($node->data)) {
            $block = $node->type;
        }
        foreach ($node as $key => $value) {
            if (is_object($value) || is_array($value)) {
                $new = $this->node($value, $block, $depth + 1);
            } elseif (is_string($value) && $value !== '') {
                $new = $this->field((string) $key, $value, $block, $depth, $node);
            } else {
                continue;
            }
            if (is_object($node)) {
                $node->{$key} = $new;
            } else {
                $node[$key] = $new;
            }
        }

        return $node;
    }

    private function field(string $key, string $value, string $block, int $depth, object|array $owner): string
    {
        if (str_ends_with($key, '_json')) {
            return $this->text($value, $depth);
        }
        $isLink = $key === 'link' || $key === 'href' || str_ends_with($key, '_link') || str_ends_with($key, '_href')
            || ($key === 'url' && (in_array($block, self::URL_LINK_BLOCKS, true) || $this->mode === self::SETTINGS))
            || (str_ends_with($key, '_url') && $this->mode === self::SETTINGS);
        if ($isLink) {
            $label = '';
            foreach (['title', 'label', 'text', 'name'] as $candidate) {
                $text = is_object($owner) ? ($owner->{$candidate} ?? null) : ($owner[$candidate] ?? null);
                if (is_string($text) && $text !== '') {
                    $label = $text;
                    break;
                }
            }

            return $this->visit($value, $label);
        }
        // Eigene Dateien (Bilder, Videos, Anhänge) werden im Dateisystem geprüft; fremde Bildadressen sind keine Links.
        if (in_array($key, self::FILE_KEYS, true) && LinkTarget::parse($value)?->kind === LinkTarget::FILE) {
            return $this->visit($value, '');
        }

        return $this->html($value);
    }

    private function html(string $html): string
    {
        if (stripos($html, '<a') === false && stripos($html, '<img') === false) {
            return $html;
        }

        return (string) (preg_replace_callback(
            '~<(a|img)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>(?:(?=(.{0,400}?)</a>))?~is',
            function (array $tag): string {
                $isImage = strtolower($tag[1]) === 'img';
                $attributes = (string) preg_replace_callback(
                    $isImage ? '~(\ssrc\s*=\s*)(["\'])(.*?)\2~is' : '~(\shref\s*=\s*)(["\'])(.*?)\2~is',
                    function (array $attribute) use ($tag, $isImage): string {
                        $url = html_entity_decode($attribute[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        if ($isImage && LinkTarget::parse($url)?->kind !== LinkTarget::FILE) {
                            return $attribute[0];
                        }
                        $new = $this->visit($url, $isImage ? '' : (string) ($tag[3] ?? ''));

                        return $new === $url ? $attribute[0] : $attribute[1] . $attribute[2] . htmlspecialchars($new, ENT_QUOTES, 'UTF-8') . $attribute[2];
                    },
                    $tag[2],
                    1
                );

                return $attributes === $tag[2] ? $tag[0] : '<' . $tag[1] . $attributes . '>';
            },
            $html
        ) ?? $html);
    }

    private function visit(string $url, string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $new = ($this->visit)($url, mb_substr($text, 0, 150));
        if ($new === null || $new === $url) {
            return $url;
        }
        $this->changed = true;

        return $new;
    }
}
