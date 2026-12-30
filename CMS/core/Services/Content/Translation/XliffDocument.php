<?php
declare(strict_types=1);

namespace CMS\Services\Content\Translation;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * XLIFF 1.2 lesen und schreiben (4.4.2, V50-44), ohne Datenbank.
 *
 * Eine `trans-unit` heißt nach dem Fingerabdruck ihres deutschen Textes. Beim Einlesen zählt deshalb nur, ob der Text heute noch
 * so im Inhalt steht. HTML-Tags stehen als `bpt`/`ept`/`ph` in der Datei; zurück kommen immer die Tags des Originals, nie Markup aus
 * der Datei.
 */
final class XliffDocument
{
    private const int MAX_TAGS = 1_500_000;
    public const string NAMESPACE = 'urn:oasis:names:tc:xliff:document:1.2';
    /** Diese Elemente bleiben ganz: Programmcode, Grafiken und Kommentare sind kein Text. */
    private const string TOKENS = '#(<!--.*?-->|<(script|style|code|kbd|pre|svg|iframe)\b[^>]*>.*?</\2\s*>|</?[a-z][^>]*>)#isu';
    private const array VOID = ['area', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    public static function unitId(string $text, bool $html): string
    {
        return ($html ? 'h' : 't') . substr(hash('sha256', $text), 0, 24);
    }

    // ── Schreiben ───────────────────────────────────────────────────────────

    /**
     * @param list<array{original: string, title: string, units: list<array{id: string, name: string, source: string, html: bool, target: string, state: string, note: string}>}> $files
     */
    public static function write(array $files, string $sourceTag, string $targetTag, string $tool): string
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $add = static function (\DOMNode $parent, string $name, array $attributes = [], string $text = '') use ($dom): \DOMElement {
            $element = $dom->createElementNS(self::NAMESPACE, $name);
            foreach ($attributes as $attribute => $value) {
                $element->setAttribute($attribute, self::xmlText($value));
            }
            if ($text !== '') {
                $element->appendChild($dom->createTextNode(self::xmlText($text)));
            }
            $parent->appendChild($element);

            return $element;
        };
        $inline = static function (\DOMElement $parent, array $tokens) use ($add, $dom): void {
            foreach ($tokens as [$kind, $id, $text]) {
                $kind === 'text' ? $parent->appendChild($dom->createTextNode(self::xmlText($text))) : $add($parent, $kind, ['id' => $id], $text);
            }
        };
        $root = $add($dom, 'xliff', ['version' => '1.2']);
        foreach ($files as $file) {
            $root->appendChild($dom->createTextNode("\n"));
            $element = $add($root, 'file', ['original' => $file['original'], 'source-language' => $sourceTag, 'target-language' => $targetTag, 'datatype' => 'html', 'product-name' => $tool]);
            $add($add($element, 'header'), 'note', [], $file['title']);
            $body = $add($element, 'body');
            foreach ($file['units'] as $unit) {
                $body->appendChild($dom->createTextNode("\n"));
                $node = $add($body, 'trans-unit', ['id' => $unit['id'], 'resname' => $unit['name']]);
                $node->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                $inline($add($node, 'source'), self::tokens($unit['source'], $unit['html']));
                $target = $unit['target'] !== '' ? self::pairTokens($unit['source'], $unit['target'], $unit['html']) : null;
                if ($target !== null) {
                    $inline($add($node, 'target', ['state' => $unit['state']]), $target);
                }
                if ($unit['note'] !== '') {
                    $add($node, 'note', [], $unit['note']);
                }
            }
        }

        return (string) $dom->saveXML();
    }

    // ── Lesen ───────────────────────────────────────────────────────────────

    /**
     * @return list<array{original: string, locale: string, targets: array<string, \DOMElement>}>
     * @throws \InvalidArgumentException mit einer lesbaren Meldung
     */
    public static function read(string $xml, int $maxFiles, int $maxUnits): array
    {
        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        // Nur UTF-8: In einer anderen Kodierung ließe sich eine DOCTYPE vor der Prüfung verstecken.
        if (str_contains($xml, "\0") || !mb_check_encoding($xml, 'UTF-8') || preg_match('/^\s*<\?xml[^>]*\bencoding\s*=\s*["\'](?!utf-8["\'])/i', $xml) === 1) {
            throw new \InvalidArgumentException('Die Datei muss in UTF-8 gespeichert sein.');
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new \InvalidArgumentException('XLIFF-Dateien mit DOCTYPE oder eigenen Entitäten werden nicht angenommen.');
        }
        // Vor dem Lesen: Millionen kleiner Elemente belegten Speicher, den `memory_limit` nicht begrenzt.
        if (substr_count($xml, '<') > self::MAX_TAGS) {
            throw new \InvalidArgumentException('Die Datei enthält zu viele Elemente.');
        }
        $dom = new \DOMDocument();
        $before = libxml_use_internal_errors(true);
        try {
            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
        $root = $loaded ? $dom->documentElement : null;
        if ($root === null || $dom->doctype !== null || $root->localName !== 'xliff') {
            throw new \InvalidArgumentException('Das ist keine lesbare XLIFF-Datei.');
        }
        if (!str_starts_with($root->getAttribute('version'), '1.')) {
            throw new \InvalidArgumentException('Unterstützt wird XLIFF 1.2. Bitte die Datei in diesem Format exportieren.');
        }
        $files = [];
        $count = 0;
        foreach (self::children($root, 'file') as $file) {
            if (count($files) >= $maxFiles) {
                throw new \InvalidArgumentException(sprintf('Die Datei enthält mehr als %d Inhalte.', $maxFiles));
            }
            $targets = [];
            foreach ($file->getElementsByTagNameNS('*', 'trans-unit') as $unit) {
                if (++$count > $maxUnits) {
                    throw new \InvalidArgumentException(sprintf('Die Datei enthält mehr als %d Texte.', $maxUnits));
                }
                $target = self::children($unit, 'target')[0] ?? null;
                // Leere und als „neu“ gekennzeichnete Ziele sind nicht übersetzt.
                if ($target !== null && trim($target->textContent) !== '' && !in_array($target->getAttribute('state'), ['new', 'needs-translation'], true)) {
                    $targets[$unit->getAttribute('id')] = $target;
                }
            }
            $files[] = ['original' => $file->getAttribute('original'), 'locale' => str_replace('_', '-', strtolower($file->getAttribute('target-language'))), 'targets' => $targets];
        }
        if ($files === []) {
            throw new \InvalidArgumentException('Die Datei enthält keine Texte.');
        }

        return $files;
    }

    /** Übersetzung mit den Tags des Originals; null, wenn Formatmarken fehlen, doppelt sind oder vertauscht wurden. */
    public static function render(string $source, bool $html, \DOMElement $target): ?string
    {
        $tags = [];
        foreach (self::tokens($source, $html) as [$kind, $id, $text]) {
            if ($kind !== 'text') {
                $tags[$kind . $id] = $text;
            }
        }
        $result = '';
        $open = [];
        $walk = static function (\DOMNode $node) use (&$walk, &$result, &$tags, &$open, $html): bool {
            foreach ($node->childNodes as $child) {
                if ($child instanceof \DOMText) {
                    $result .= $html ? htmlspecialchars($child->data, ENT_NOQUOTES | ENT_HTML5, 'UTF-8') : $child->data;
                } elseif ($child instanceof \DOMElement && $child->localName === 'mrk') {
                    if (!$walk($child)) {
                        return false;
                    }
                } elseif ($child instanceof \DOMElement) {
                    $id = $child->getAttribute('id');
                    $key = $child->localName . $id;
                    if (!isset($tags[$key])) {
                        return false;
                    }
                    // Marken müssen richtig verschachtelt sein, sonst entstünde kaputtes HTML.
                    if ($child->localName === 'bpt') {
                        $open[] = $id;
                    } elseif ($child->localName === 'ept' && array_pop($open) !== $id) {
                        return false;
                    }
                    $result .= $tags[$key];
                    unset($tags[$key]);
                }
            }

            return true;
        };

        return $walk($target) && $tags === [] ? $result : null;
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /**
     * Text in Textstücke und nummerierte Tags zerlegen.
     *
     * @return list<array{0: 'text'|'bpt'|'ept'|'ph', 1: string, 2: string}> Art, Nummer, Text oder Tag
     */
    private static function tokens(string $text, bool $html): array
    {
        if (!$html) {
            return [['text', '', $text]];
        }
        $parts = preg_split(self::TOKENS, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE);
        if ($parts === false) {
            return [['ph', '1', $text]];
        }
        $tokens = [];
        $open = [];
        $next = 0;
        $position = 0;
        foreach ($parts as [$part, $offset]) {
            // Die innere Gruppe (Elementname) liegt im schon gelesenen Bereich.
            if ($part === '' || $offset < $position) {
                continue;
            }
            $position = $offset + strlen($part);
            if (preg_match('#^(?:<!--|<(?:script|style|code|kbd|pre|svg|iframe)\b[^>]*>.*</)#isu', $part) === 1) {
                $tokens[] = ['ph', (string) ++$next, $part];
            } elseif (preg_match('#^<(/?)([a-z][a-z0-9:-]*)[^>]*?(/?)>$#isu', $part, $match) === 1) {
                $name = strtolower($match[2]);
                if ($match[1] === '' && $match[3] === '' && !in_array($name, self::VOID, true)) {
                    $tokens[] = ['bpt', (string) ++$next, $part];
                    $open[] = [$name, count($tokens) - 1];
                } elseif ($match[1] === '/' && $open !== [] && end($open)[0] === $name) {
                    $tokens[] = ['ept', $tokens[array_pop($open)[1]][1], $part];
                } else {
                    $tokens[] = ['ph', (string) ++$next, $part];
                }
            } else {
                $tokens[] = ['text', '', html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
            }
        }
        // Tags ohne Gegenstück stehen einzeln.
        foreach ($open as [, $index]) {
            $tokens[$index][0] = 'ph';
        }

        return $tokens;
    }

    /**
     * Vorhandene Übersetzung mit den Nummern des Originals; null, wenn ihre Tags nicht zum Original passen.
     *
     * @return list<array{0: string, 1: string, 2: string}>|null
     */
    private static function pairTokens(string $source, string $target, bool $html): ?array
    {
        $tokens = self::tokens($target, $html);
        $signature = static fn (array $list): array => array_values(array_filter($list, static fn (array $token): bool => $token[0] !== 'text'));

        return $signature(self::tokens($source, $html)) === $signature($tokens) ? $tokens : null;
    }

    /** XML 1.0 kennt die meisten Steuerzeichen nicht. */
    private static function xmlText(string $text): string
    {
        return (string) preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($text, 'UTF-8'));
    }

    /** @return list<\DOMElement> */
    private static function children(\DOMElement $element, string $name): array
    {
        $found = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === $name) {
                $found[] = $child;
            }
        }

        return $found;
    }
}
