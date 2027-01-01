<?php
/**
 * Texte von GitHub als reiner Text (4.5.3, S454-07): Beschreibung, README und Änderungen eines Releases. Kein HTML, keine Links, keine
 * Bilder, keine unsichtbaren Zeichen. Die Ausgabe maskiert trotzdem.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\PlainText;
use CMS\Services\PublicUpload\UploadText;
use CMS\Vendor\League\CommonMark\Environment\Environment;
use CMS\Vendor\League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use CMS\Vendor\League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use CMS\Vendor\League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use CMS\Vendor\League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use CMS\Vendor\League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use CMS\Vendor\League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use CMS\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use CMS\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use CMS\Vendor\League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use CMS\Vendor\League\CommonMark\Extension\Table\Table;
use CMS\Vendor\League\CommonMark\Extension\Table\TableExtension;
use CMS\Vendor\League\CommonMark\Node\Block\Paragraph;
use CMS\Vendor\League\CommonMark\Node\Inline\Newline;
use CMS\Vendor\League\CommonMark\Node\Node;
use CMS\Vendor\League\CommonMark\Node\StringContainerInterface;
use CMS\Vendor\League\CommonMark\Parser\MarkdownParser;
use CMS\VendorRegistry;

if (!defined('ABSPATH')) {
    exit;
}

final class GithubText
{
    public const EXCERPT = 600;
    /** Länge der Änderungen einer Version, wie in DownloadService */
    public const NOTES = 20000;
    private const README_BYTES = 32768;
    private const NOTES_BYTES = 65536;
    /** Ab so viel Text endet der Anfang der README an der nächsten Überschrift. */
    private const ENOUGH = 80;

    private function __construct()
    {
    }

    /** Einzeiliger Text: Beschreibung, Name eines Releases oder einer Datei */
    public static function line(string $text, int $max = self::EXCERPT): string
    {
        return self::cut(self::squash(PlainText::stripTags(UploadText::clean($text, 20000))), $max);
    }

    /**
     * Anfang einer README als Kurztext. Überschriften, Code, Tabellen und reine Linkzeilen entfallen.
     *
     * @param string $license SPDX-Kennung aus dem Repository; ohne sie bleibt der Kurztext leer (D45-82)
     */
    public static function excerpt(string $readme, string $license, int $max = self::EXCERPT): string
    {
        return $license === '' ? '' : self::readme($readme, $max);
    }

    /** Wie excerpt(), ohne Blick auf die Lizenz; nur für die Auswertung, nicht für die Website. */
    public static function readme(string $readme, int $max = self::EXCERPT): string
    {
        $text = self::source($readme, self::README_BYTES);
        $text = (string) preg_replace('/\A---\n.*?\n---(?:\n|\z)/s', '', $text);
        $text = (string) preg_replace('~<(script|style|svg|picture)\b.*?(?:</\1\s*>|\z)~is', '', $text);
        if (trim($text) === '') {
            return '';
        }
        if (!class_exists(MarkdownParser::class)) {
            VendorRegistry::instance()->loadAssetsAutoloader();
        }
        $environment = new Environment(['max_nesting_level' => 50, 'max_delimiters_per_line' => 500]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $result = '';
        try {
            self::walk((new MarkdownParser($environment))->parse($text), $result);
        } catch (\Throwable) {
            return '';
        }

        return self::cut(self::squash(PlainText::stripTags(UploadText::clean($result, 20000))), $max);
    }

    /** Änderungen eines Releases: Zeilen und Listen bleiben, Auszeichnung, Bilder und HTML entfallen. Adressen bleiben als Text stehen. */
    public static function notes(string $markdown, int $max = self::NOTES): string
    {
        $text = self::source($markdown, self::NOTES_BYTES);
        $text = (string) preg_replace('~<(script|style|svg|picture)\b.*?(?:</\1\s*>|\z)~is', '', $text);
        $text = (string) preg_replace([
            '/!\[[^\]\n]{0,500}\](?:\([^)\n]{0,2000}\)|\[[^\]\n]{0,200}\])/',   // Bilder
            '/(?<!\\\\)\[([^\]\n]{1,500})\](?:\([^)\n]{0,2000}\)|\[[^\]\n]{0,200}\])/',     // Links
            '/^ {0,3}\[[^\]\n]{1,200}\]:[^\n]*$/m',                                  // Ziele von Links
            '~<(https?://[^>\s]+)>~i',
            '/^ {0,3}(?:```|~~~)[^\n]*$/m',
            '/^ {0,3}#{1,6}[ \t]+(.*?)[ \t]*#*$/m',
            '/^(\s*)[*+][ \t]+/m',
            '/(\*\*|__)(?=\S)([^\n]{1,1000}?)(?<=\S)\1/',
            '/`([^`\n]{1,500})`/',
        ], ['', '$1', '', '$1', '', '$1', '$1- ', '$2', '$1'], $text);
        $text = html_entity_decode(PlainText::stripTags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = UploadText::clean(PlainText::stripTags($text), $max, true);
        $text = (string) preg_replace(['/[ \t]+$/m', '/\n{3,}/'], ['', "\n\n"], $text);

        return self::cut(trim($text), $max);
    }

    /**
     * Bilder, die eine README zeigt, als Pfade im Repository. Adressen auf anderen Servern entfallen.
     *
     * @param string $path Pfad der README
     * @param string $name `besitzer/repository`
     * @return list<string>
     */
    public static function images(string $readme, string $path, string $name): array
    {
        $text = self::source($readme, self::README_BYTES * 8);
        preg_match_all('~!\[[^\]\n]{0,500}\]\(\s*<?([^\s)>]{1,1000})|<img\b[^>]{0,2000}?\bsrc\s*=\s*["\']?([^"\'\s>]{1,1000})|^ {0,3}\[[^\]\n]{1,200}\]:\s*<?([^\s>]{1,1000})~im', $text, $found, PREG_SET_ORDER);
        $base = str_contains($path, '/') ? dirname($path) : '';
        $images = [];
        foreach ($found as $match) {
            $url = html_entity_decode((string) end($match), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $url = (string) preg_replace('/[?#].*\z/s', '', $url);
            if (preg_match('~^(?:https?:)?//~i', $url) === 1) {
                $own = '~^(?:https?:)?//(?:raw\.githubusercontent\.com/' . preg_quote($name, '~') . '|(?:www\.)?github\.com/' . preg_quote($name, '~') . '/(?:raw|blob))/(?:refs/heads/)?[^/]+/(.+)\z~i';
                if (preg_match($own, $url, $match) !== 1) {
                    continue;
                }
                $url = '/' . $match[1];
            } elseif (preg_match('~^[a-z][a-z0-9+.-]*:~i', $url) === 1) {
                continue;
            }
            $resolved = self::resolvePath($base, rawurldecode($url));
            if ($resolved !== '' && GithubAddress::isPath($resolved)) {
                $images[$resolved] = true;
            }
        }

        return array_map('strval', array_keys($images));
    }

    /**
     * Lizenz aus der Antwort des Repositorys. `NOASSERTION` heißt: Es gibt eine Datei, aber GitHub erkennt die Lizenz nicht.
     *
     * @return string SPDX-Kennung oder leer
     */
    public static function license(mixed $license): string
    {
        $id = is_array($license) ? trim((string) (is_scalar($license['spdx_id'] ?? null) ? $license['spdx_id'] : '')) : '';

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9.+-]{0,99}\z/', $id) === 1 && strtoupper($id) !== 'NOASSERTION' ? $id : '';
    }

    /** @return list<string> Themen als Schlagwörter, höchstens 20 */
    public static function topics(mixed $topics): array
    {
        $topics = array_filter(is_array($topics) ? $topics : [], static fn (mixed $topic): bool => is_string($topic) && preg_match('/^[a-z0-9][a-z0-9-]{0,49}\z/', $topic) === 1);

        return array_slice(array_values(array_unique($topics)), 0, 20);
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    private static function source(string $text, int $bytes): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub(mb_strcut($text, 0, $bytes, 'UTF-8'), 'UTF-8'));

        return (string) preg_replace('/<!--.*?(?:-->|\z)/s', '', ltrim($text, "\u{FEFF}"));
    }

    /** @return bool false = genug Text, nicht weiterlesen */
    private static function walk(Node $node, string &$result): bool
    {
        foreach ($node->children() as $child) {
            if ($child instanceof Heading) {
                if (mb_strlen(trim($result)) >= self::ENOUGH) {
                    return false;
                }
                continue;
            }
            if ($child instanceof FencedCode || $child instanceof IndentedCode || $child instanceof Table) {
                continue;
            }
            if ($child instanceof HtmlBlock) {
                $html = (string) preg_replace('~<h([1-6])\b.*?(?:</h\1\s*>|\z)~is', ' ', $child->getLiteral());
                $html = (string) preg_replace('~<a\b[^>]*>\s*(?:<img\b[^>]*>\s*)*</a\s*>~i', ' ', $html);
                $text = html_entity_decode(strip_tags((string) preg_replace('~<(?:br|/p|/div|/li|/td)\b[^>]*>~i', ' $0', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $result .= ' ' . self::withoutAddresses($text);
            } elseif ($child instanceof Paragraph) {
                $own = '';
                $linked = '';
                self::inline($child, $own, $linked, false);
                // Abzeichen und Zeilen, die nur aus Links bestehen, sagen ohne Links nichts.
                if (preg_match('/[\p{L}\p{N}]/u', self::withoutAddresses($own)) === 1) {
                    $result .= ($child->parent() instanceof ListItem ? ' • ' : ' ') . self::withoutAddresses($linked);
                }
            } elseif (!self::walk($child, $result)) {
                return false;
            }
            if (mb_strlen($result) > 4 * self::EXCERPT) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string $own Text außerhalb von Links
     * @param string $all ganzer Text
     */
    private static function inline(Node $node, string &$own, string &$all, bool $inLink): void
    {
        foreach ($node->children() as $child) {
            if ($child instanceof Image || $child instanceof HtmlInline) {
                continue;
            }
            if ($child instanceof Newline || $child instanceof StringContainerInterface) {
                $text = $child instanceof Newline ? ' ' : $child->getLiteral();
                $all .= $text;
                $own .= $inLink ? '' : $text;
                continue;
            }
            self::inline($child, $own, $all, $inLink || $child instanceof Link);
        }
    }

    private static function withoutAddresses(string $text): string
    {
        return (string) preg_replace(['~\b(?:https?://|www\.)\S+~i', '/(?<![\w:]):[a-z][a-z0-9_+-]+:(?!\w)/', '/\[!(?:NOTE|TIP|IMPORTANT|WARNING|CAUTION)\]/', '/\(\s*\)/'], '', $text);
    }

    private static function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function cut(string $text, int $max): string
    {
        if (mb_strlen($text, 'UTF-8') <= $max) {
            return $text;
        }
        $part = mb_substr($text, 0, $max - 1, 'UTF-8');
        $shorter = (string) preg_replace('/\s+\S*\z/u', '', $part);

        return rtrim(mb_strlen($shorter, 'UTF-8') >= $max * 0.8 ? $shorter : $part, " \n\t,;:•–-") . '…';
    }

    private static function resolvePath(string $base, string $path): string
    {
        $parts = str_starts_with($path, '/') || $base === '' ? [] : explode('/', $base);
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                if ($parts === []) {
                    return '';
                }
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }
}
