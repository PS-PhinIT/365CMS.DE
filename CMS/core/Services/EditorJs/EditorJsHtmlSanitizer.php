<?php
/**
 * Zentrale HTML-Sanitizing-Helfer für Editor.js Inhalte.
 *
 * @package CMSv2\Services
 */

declare(strict_types=1);

namespace CMS\Services\EditorJs;

use CMS\Services\Content\HtmlNestingGuard;
use CMS\Services\Content\LinkRelPolicy;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorJsHtmlSanitizer
{
    /** @var array<string,bool> */
    private const BLOCKED_TAGS = [
        'script' => true,
        'style' => true,
        'object' => true,
        'embed' => true,
        'form' => true,
        'input' => true,
        'button' => true,
        'textarea' => true,
        'select' => true,
        'option' => true,
        'noscript' => true,
        'svg' => true,
        'math' => true,
        'meta' => true,
        'link' => true,
        'base' => true,
        // Rohtext-/RCDATA-Hüllen: ihr Inhalt ist nie Markup, darf aber beim Auspacken nicht als Markup zurückkommen.
        'xmp' => true,
        'noembed' => true,
        'noframes' => true,
        'plaintext' => true,
        'title' => true,
        'template' => true,
        'frameset' => true,
        'frame' => true,
    ];

    /** @var array<string,bool> */
    private const INLINE_TAGS = [
        'a' => true,
        'b' => true,
        'strong' => true,
        'i' => true,
        'em' => true,
        'u' => true,
        's' => true,
        'strike' => true,
        'del' => true,
        'code' => true,
        'mark' => true,
        'font' => true,
        'sub' => true,
        'sup' => true,
        'br' => true,
        'span' => true,
    ];

    /** @var array<string,bool> */
    private const RAW_BLOCK_TAGS = [
        'p' => true,
        'div' => true,
        'span' => true,
        'a' => true,
        'strong' => true,
        'b' => true,
        'em' => true,
        'i' => true,
        'u' => true,
        's' => true,
        'strike' => true,
        'del' => true,
        'code' => true,
        'mark' => true,
        'font' => true,
        'sub' => true,
        'sup' => true,
        'br' => true,
        'ul' => true,
        'ol' => true,
        'li' => true,
        'h1' => true,
        'h2' => true,
        'h3' => true,
        'h4' => true,
        'h5' => true,
        'h6' => true,
        'blockquote' => true,
        'pre' => true,
        'hr' => true,
        'figure' => true,
        'figcaption' => true,
        'table' => true,
        'thead' => true,
        'tbody' => true,
        'tr' => true,
        'td' => true,
        'th' => true,
        'img' => true,
        'iframe' => true,
    ];

    private const HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

    /** Link-`title` ist reiner Text mit höchstens 160 Zeichen (Sicherheitsvertrag, gleich wie im Editor-Panel). */
    private const LINK_TITLE_MAX_LENGTH = 160;

    /** Höchstzahl der Durchläufe, bis die Ausgabe stabil ist (siehe sanitizeFragment()). */
    private const MAX_PASSES = 4;

    public static function sanitizeInline(string $html): string
    {
        return self::sanitizeFragment($html, self::INLINE_TAGS, false);
    }

    public static function sanitizeRawBlock(string $html): string
    {
        return self::sanitizeFragment($html, self::RAW_BLOCK_TAGS, true);
    }

    /**
     * @param string[] $allowedSchemes
     */
    public static function sanitizeUrl(string $url, array $allowedSchemes = ['http', 'https', 'mailto', 'tel'], bool $allowRelative = true, bool $allowDataImage = false): string
    {
        $url = trim($url);
        if ($url === '' || str_contains($url, "\r") || str_contains($url, "\n") || str_contains($url, "\0")) {
            return '';
        }

        if ($allowDataImage && preg_match('#^data:image/(?:png|gif|jpe?g|webp|bmp|x-icon|vnd\.microsoft\.icon);base64,[a-z0-9+/=\s]+$#i', $url) === 1) {
            return preg_replace('/\s+/', '', $url) ?? '';
        }

        if ($allowRelative && preg_match('~^(?:/|\./|\.\./|#)[^\s<>"\']*$~', $url) === 1) {
            return $url;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, $allowedSchemes, true) ? $url : '';
    }

    /**
     * Ziel eines Buttons: vollständige Adresse oder Weg auf der eigenen Website (`/kontakt`, `#anker`). Eine Angabe wie
     * `//host` oder `/\host` zeigt auf einen fremden Server und bleibt gesperrt.
     */
    public static function sanitizeButtonUrl(string $url): string
    {
        $url = trim($url);
        if (preg_match('~^(?:/(?![/\\\\])|#)[^\s<>"\'\\\\\x00-\x1F]*$~D', $url) === 1) {
            return $url;
        }

        return self::sanitizeUrl($url, ['http', 'https', 'mailto', 'tel'], false);
    }

    public static function plainText(string $value): string
    {
        return trim(strip_tags($value));
    }

    /**
     * Parst das Fragment mit dem HTML5-Parser (`Dom\HTMLDocument`, Fragment-Kontext `<body>`) und serialisiert es mit
     * dem HTML5-Serializer. Anders als die alte libxml-API (`\DOMDocument::loadHTML`), deren Verhalten bei Rohtext-
     * Elementen (`xmp`, `noembed`, `noframes`, `plaintext`, `title`) je nach libxml-Version wechselt, ist das Ergebnis
     * spec-konform und unabhängig von libxml.
     *
     * Die Ausgabe ist idempotent: `sanitize(sanitize(x)) === sanitize(x)`. Entfernte oder ausgepackte Elemente, das
     * „Foster Parenting“ bei Tabellen und falsch verschachtelte Überschriften können einen Baum ergeben, den der Parser
     * beim erneuten Lesen anders aufbaut. Weicht die Ausgabe von der Eingabe ab, wird sie deshalb erneut bereinigt, bis
     * sie stabil ist. Bereits bereinigte Inhalte (Render-Pfade) brauchen so nur einen Durchlauf.
     *
     * Verschachtelungstiefe (Audit 4.3.6, XSS-01): Der Parser wird bei tief verschachtelten Block-Elementen mehr als
     * quadratisch langsam (40 000 `<div>` ≈ 2 s). Liegt die in linearer Zeit geschätzte Tiefe über
     * `HtmlNestingGuard::MAX_DEPTH` (512), wird das Fragment vor dem Parsen wohlgeformt neu geschrieben; Elemente
     * unterhalb von Ebene 256 entfallen, ihr Text bleibt. Liegt auch das Ergebnis noch darüber, wird es reiner Text.
     *
     * @param array<string,bool> $allowedTags
     */
    private static function sanitizeFragment(string $html, array $allowedTags, bool $allowRichBlocks): string
    {
        if (trim($html) === '') {
            return '';
        }

        if (!class_exists(\Dom\HTMLDocument::class)) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8');
        }

        $input = HtmlNestingGuard::exceeds($html)
            ? HtmlNestingGuard::rebuild($html, intdiv(HtmlNestingGuard::MAX_DEPTH, 2))
            : $html;
        $output = null;
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $next = self::sanitizePass($input, $allowedTags, $allowRichBlocks);
            if ($next === $input) {
                $output = $next;
                break;
            }
            $input = $next;
        }
        // Nicht stabil geworden (nur bei konstruierten Eingaben denkbar): als reinen Text ausgeben.
        $output ??= self::textOnly($input);

        // Ein zweiter Aufruf darf nicht neu schreiben (Idempotenz) und der Render-Pfad nicht tiefer parsen.
        return HtmlNestingGuard::exceeds($output) ? self::flatText($output) : $output;
    }

    /**
     * HTML in Text und Tags zerlegt, gelesen mit demselben Parser wie die Ausgabe, aber ohne etwas auszusortieren (4.5.0). Wer zeigen will,
     * was auf der Website stehen wird, darf Tags nicht mit eigenen Mustern suchen: „<!-->“ und „<a/href=…>“ liest der Parser anders.
     *
     * @return list<array{text: string}|array{tag: string, attributes: array<string, string>}> schließende Tags als „/a“
     */
    public static function tokens(string $html): array
    {
        if (!str_contains($html, '<')) {
            return $html !== '' ? [['text' => html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')]] : [];
        }
        $tokens = [];
        $collect = static function (\Dom\Node $node) use (&$collect, &$tokens): void {
            foreach ($node->childNodes as $child) {
                if ($child instanceof \Dom\Text) {
                    $last = array_key_last($tokens);
                    if ($last !== null && isset($tokens[$last]['text'])) {
                        $tokens[$last]['text'] .= $child->data;
                    } else {
                        $tokens[] = ['text' => $child->data];
                    }
                } elseif ($child instanceof \Dom\Element) {
                    $attributes = [];
                    foreach ($child->attributes as $attribute) {
                        $attributes[strtolower($attribute->name)] = $attribute->value;
                    }
                    $tag = strtolower($child->localName);
                    // Der Inhalt von `template` hängt nicht im Baum.
                    $tokens[] = ['tag' => $tag, 'attributes' => $attributes + ($tag === 'template' ? ['content' => $child->innerHTML] : [])];
                    if ($child->hasChildNodes()) {
                        $collect($child);
                        $tokens[] = ['tag' => '/' . $tag, 'attributes' => []];
                    }
                }
            }
        };
        try {
            $body = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body></body></html>', LIBXML_NOERROR)->body;
            $body->innerHTML = HtmlNestingGuard::exceeds($html) ? HtmlNestingGuard::rebuild($html, intdiv(HtmlNestingGuard::MAX_DEPTH, 2)) : $html;
            $collect($body);
        } catch (\Throwable) {
            // Lieber alles wörtlich zeigen als etwas verschweigen.
            return [['text' => $html]];
        }

        return $tokens;
    }

    /** Text ohne Parser (für zu tief verschachtelte Fragmente), escaped wie vom HTML5-Serializer. */
    private static function flatText(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text);

        return trim(str_replace("\u{00A0}", '&nbsp;', htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8')));
    }

    /** Textinhalt des Fragments, escaped wie vom HTML5-Serializer (damit ebenfalls idempotent). */
    private static function textOnly(string $html): string
    {
        try {
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body></body></html>', LIBXML_NOERROR);
            $root = $document->body;
            if ($root === null) {
                return '';
            }
            $root->innerHTML = $html;
            $text = (string) $root->textContent;
        } catch (\Throwable) {
            $text = strip_tags($html);
        }

        return trim(str_replace("\u{00A0}", '&nbsp;', htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8')));
    }

    /**
     * @param array<string,bool> $allowedTags
     */
    private static function sanitizePass(string $html, array $allowedTags, bool $allowRichBlocks): string
    {
        if (trim($html) === '') {
            return '';
        }

        try {
            $document = \Dom\HTMLDocument::createFromString(
                '<!DOCTYPE html><html><head></head><body></body></html>',
                LIBXML_NOERROR
            );
            $root = $document->body;
            if ($root === null) {
                return '';
            }

            // Fragment-Parser mit <body> als Kontext: verirrte </div>, </body> o. Ä. verlassen den Container nicht.
            $root->innerHTML = $html;
            self::sanitizeChildren($root, $allowedTags, $allowRichBlocks);

            return trim($root->innerHTML);
        } catch (\Throwable) {
            return self::textOnly($html);
        }
    }

    /**
     * @param array<string,bool> $allowedTags
     */
    private static function sanitizeChildren(\Dom\Node $node, array $allowedTags, bool $allowRichBlocks): void
    {
        $children = [];
        foreach ($node->childNodes as $childNode) {
            $children[] = $childNode;
        }

        foreach ($children as $childNode) {
            if ($childNode instanceof \Dom\Comment || $childNode instanceof \Dom\ProcessingInstruction || $childNode instanceof \Dom\DocumentType) {
                $node->removeChild($childNode);
                continue;
            }

            if (!$childNode instanceof \Dom\Element) {
                continue;
            }

            self::sanitizeElement($childNode, $allowedTags, $allowRichBlocks);
        }
    }

    /**
     * @param array<string,bool> $allowedTags
     */
    private static function sanitizeElement(\Dom\Element $element, array $allowedTags, bool $allowRichBlocks): void
    {
        $tagName = strtolower($element->localName);

        // Fremde Namensräume (SVG/MathML-Inhalt) und gesperrte Elemente samt Inhalt verwerfen.
        if ($element->namespaceURI !== self::HTML_NAMESPACE || isset(self::BLOCKED_TAGS[$tagName])) {
            self::removeElement($element);
            return;
        }

        // Der Inhalt eines <iframe> ist Rohtext ohne Bedeutung (der Browser zeigt `src`); er wird nie übernommen.
        if ($tagName === 'iframe') {
            while ($element->firstChild !== null) {
                $element->removeChild($element->firstChild);
            }
        }

        self::sanitizeChildren($element, $allowedTags, $allowRichBlocks);

        if (!isset($allowedTags[$tagName])) {
            self::unwrapElement($element);
            return;
        }

        self::sanitizeAttributes($element, $tagName, $allowRichBlocks);

        if ($tagName === 'pre') {
            self::protectLeadingNewline($element);
        }
    }

    /**
     * Der HTML5-Parser verwirft einen Zeilenumbruch direkt nach `<pre>`, der Serializer schreibt ihn aber nicht doppelt.
     * Beginnt der Inhalt mit einem Umbruch, wird deshalb einer vorangestellt, sonst ginge er bei jedem erneuten
     * Bereinigen verloren (Idempotenz).
     */
    private static function protectLeadingNewline(\Dom\Element $element): void
    {
        $element->normalize();
        $first = $element->firstChild;
        if ($first instanceof \Dom\Text && str_starts_with($first->data, "\n")) {
            $first->data = "\n" . $first->data;
        }
    }

    private static function sanitizeAttributes(\Dom\Element $element, string $tagName, bool $allowRichBlocks): void
    {
        $originalAttributes = [];
        foreach ($element->attributes as $attribute) {
            $originalAttributes[strtolower($attribute->name)] = $attribute->value;
        }

        while ($element->attributes->length > 0) {
            $element->removeAttributeNode($element->attributes->item(0));
        }

        if ($tagName === 'a') {
            $href = self::sanitizeUrl((string) ($originalAttributes['href'] ?? ''));
            if ($href === '') {
                self::unwrapElement($element);
                return;
            }

            $element->setAttribute('href', $href);
            $title = trim(mb_substr(self::plainText((string) ($originalAttributes['title'] ?? '')), 0, self::LINK_TITLE_MAX_LENGTH));
            if ($title !== '') {
                $element->setAttribute('title', $title);
            }

            $target = strtolower(trim((string) ($originalAttributes['target'] ?? '')));
            if (!in_array($target, ['_blank', '_self'], true)) {
                $target = '';
            }
            if (preg_match('#^https?://#i', $href) === 1 && $target === '') {
                $target = '_blank';
            }
            if ($target !== '') {
                $element->setAttribute('target', $target);
            }

            $rel = self::sanitizeRelAttribute((string) ($originalAttributes['rel'] ?? ''), $target === '_blank');
            if ($rel !== '') {
                $element->setAttribute('rel', $rel);
            }

            return;
        }

        if (in_array($tagName, ['s', 'strike', 'del'], true)) {
            $classes = preg_split('/\s+/', (string) ($originalAttributes['class'] ?? '')) ?: [];
            if (in_array('cdx-strikethrough', $classes, true) || in_array('cdx-strikethroughs', $classes, true)) {
                $element->setAttribute('class', 'cdx-strikethrough');
            }

            return;
        }

        if ($tagName === 'span') {
            $classes = preg_split('/\s+/', (string) ($originalAttributes['class'] ?? '')) ?: [];
            if (in_array('tg-spoiler', $classes, true)) {
                $element->setAttribute('class', 'tg-spoiler');
            }

            // Bewusst weiter als style-Attribut: Text- und Markerfarben wählen Redakteure frei (Farbwähler des
            // textColor-Tools), dafür gibt es keine feste Klassenliste. Die Produktiv-CSP blockiert das Attribut
            // (style-src-attr); vollständige HTML-Antworten wandelt CMS\Http\InlineStyleRewriter in Nonce-Klassen um.
            // Nur color/background-color mit geprüften Werten (sanitizeColorStyle) bleiben erhalten.
            $style = self::sanitizeColorStyle((string) ($originalAttributes['style'] ?? ''));
            if ($style !== '') {
                $element->setAttribute('style', $style);
            }

            return;
        }

        if ($tagName === 'font') {
            $color = self::sanitizeColorValue((string) ($originalAttributes['color'] ?? ''));
            if ($color !== '') {
                $element->setAttribute('color', $color);
            }

            return;
        }

        if ($tagName === 'code') {
            $class = (string) ($originalAttributes['class'] ?? '');
            if (preg_match('/\blanguage-[a-z0-9_+\-#]+\b/i', $class, $match) === 1) {
                $element->setAttribute('class', strtolower($match[0]));
            }

            return;
        }

        if (!$allowRichBlocks) {
            return;
        }

        if ($tagName === 'img') {
            $src = self::sanitizeUrl((string) ($originalAttributes['src'] ?? ''), ['http', 'https'], true, false);
            if ($src === '') {
                self::removeElement($element);
                return;
            }

            $element->setAttribute('src', $src);
            foreach (['alt', 'title'] as $attributeName) {
                $value = self::plainText((string) ($originalAttributes[$attributeName] ?? ''));
                if ($value !== '') {
                    $element->setAttribute($attributeName, $value);
                }
            }
            self::setIntegerAttribute($element, $originalAttributes, 'width', 1, 4096);
            self::setIntegerAttribute($element, $originalAttributes, 'height', 1, 4096);
            $element->setAttribute('loading', 'lazy');
            $element->setAttribute('decoding', 'async');
            return;
        }

        if ($tagName === 'iframe') {
            $src = self::sanitizeUrl((string) ($originalAttributes['src'] ?? ''), ['https'], false, false);
            if ($src === '') {
                self::removeElement($element);
                return;
            }

            $element->setAttribute('src', $src);
            $title = self::plainText((string) ($originalAttributes['title'] ?? ''));
            $element->setAttribute('title', $title !== '' ? $title : 'Eingebetteter Inhalt');
            self::setIntegerAttribute($element, $originalAttributes, 'width', 1, 4096);
            self::setIntegerAttribute($element, $originalAttributes, 'height', 1, 4096);
            $element->setAttribute('loading', 'lazy');
            $element->setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
            $element->setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
            return;
        }

        if (in_array($tagName, ['td', 'th'], true)) {
            self::setIntegerAttribute($element, $originalAttributes, 'colspan', 1, 12);
            self::setIntegerAttribute($element, $originalAttributes, 'rowspan', 1, 12);
            return;
        }

        if ($tagName === 'ol') {
            self::setIntegerAttribute($element, $originalAttributes, 'start', 1, 10000);
            $type = (string) ($originalAttributes['type'] ?? '');
            if (in_array($type, ['1', 'a', 'A', 'i', 'I'], true)) {
                $element->setAttribute('type', $type);
            }
        }
    }

    /** @param array<string,string> $attributes */
    private static function setIntegerAttribute(\Dom\Element $element, array $attributes, string $name, int $min, int $max): void
    {
        $value = (int) ($attributes[$name] ?? 0);
        if ($value < $min || $value > $max) {
            return;
        }

        $element->setAttribute($name, (string) $value);
    }

    private static function sanitizeColorValue(string $value): string
    {
        $color = trim($value);
        if ($color === '') {
            return '';
        }

        if (preg_match('/^#[0-9a-f]{3,8}$/i', $color) === 1) {
            return $color;
        }

        if (preg_match('/^rgba?\(\s*(?:\d{1,3}\s*,\s*){2}\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)$/i', $color) === 1) {
            return $color;
        }

        if (preg_match('/^var\(--[a-z0-9_-]+\)$/i', $color) === 1) {
            return $color;
        }

        return '';
    }

    private static function sanitizeColorStyle(string $style): string
    {
        $declarations = [];
        foreach (explode(';', $style) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $property = strtolower(trim($parts[0]));
            if (!in_array($property, ['color', 'background-color'], true)) {
                continue;
            }

            $color = self::sanitizeColorValue($parts[1]);
            if ($color !== '') {
                $declarations[] = $property . ': ' . $color;
            }
        }

        return implode('; ', $declarations);
    }

    /** `rel` über die gemeinsame Allowlist (`LinkRelPolicy::ALLOWED_REL`, enthält `sponsored` und `ugc`). */
    private static function sanitizeRelAttribute(string $rel, bool $forceBlankSafety): string
    {
        return LinkRelPolicy::normalizeRel($rel, $forceBlankSafety);
    }

    private static function unwrapElement(\Dom\Element $element): void
    {
        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }

        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }

    private static function removeElement(\Dom\Element $element): void
    {
        if ($element->parentNode !== null) {
            $element->parentNode->removeChild($element);
        }
    }
}
