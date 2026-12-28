<?php
/**
 * Lineare Vorprüfung der Verschachtelungstiefe von HTML-Fragmenten (Audit 4.3.6, XSS-01).
 *
 * Der HTML5-Parser von PHP (`Dom\HTMLDocument`, lexbor) wird bei tief verschachtelten Block-Elementen mehr als
 * quadratisch langsam: 40 000 verschachtelte `<div>` kosten rund 2 s, 60 000 rund 6 s. Jede Prüfung „Element im
 * Gültigkeitsbereich?“ läuft dabei über den ganzen Stapel offener Elemente. Diese Klasse schätzt die Tiefe vorab in
 * einem Durchlauf über den Text ab, ohne Baum, damit Aufrufer tiefe Fragmente gar nicht erst parsen.
 *
 * Die Schätzung liegt höchstens um Faktor 2 (vom Parser selbst eingefügte Elemente wie `<tbody>`/`<tr>`) unter der
 * Tiefe, die der Parser tatsächlich aufbaut (geprüft mit einem Eigenschaftstest in der Suite `editorjs-blocks`):
 * - Tags, Attribute (auch `>` und `</div>` in Attributwerten), Kommentare, Bogus-Kommentare und DOCTYPE werden wie
 *   vom HTML5-Tokenizer erkannt. Rohtext-/RCDATA-Elemente (`style`, `xmp`, `iframe`, `noembed`, `noframes`,
 *   `textarea`, `title`, `script`) werden bis zu ihrem End-Tag übersprungen, `plaintext` bis zum Ende.
 * - Jedes Start-Tag zählt +1, außer leeren Elementen (`br`, `img` …) und Tags, die der Parser im `<body>`-Kontext
 *   verwirft (`html`, `head`, `body`, `frameset`, `frame`). Auch `<div/>` zählt: im HTML-Inhalt schließt `/>` nichts.
 * - Abgezogen wird nur, was der Parser sicher schließt: ein End-Tag für das oberste offene Element (darüber dürfen
 *   nur Formatierungs-Elemente wie `b`, `i`, `a` liegen, die gezählt bleiben, weil der Parser sie wiederherstellt),
 *   ein offenes `<p>` vor einem Block-Element, das vorige `<li>`, `<dd>`/`<dt>`, `<option>` und Zelle/Zeile/Bereich
 *   einer Tabelle. Jedes andere End-Tag ändert die Schätzung nicht (der Parser schließt dann eher mehr als weniger).
 * - In SVG/MathML wird nur einfacher Fremdinhalt verfolgt (`/>` schließt, End-Tag muss passen). Bei HTML-Tags und
 *   Integrationspunkten im Fremdinhalt, unpassenden End-Tags, Rohtext/SVG in `<select>` (dort verwirft der Parser
 *   Tags) und bei `<script>` mit `<!--` zählt der Rest konservativ: jedes Start-Tag +1, kein End-Tag.
 *
 * Schlampiges HTML mit vielen nie geschlossenen Elementen wird damit eher zu tief geschätzt. Die Grenze liegt
 * deshalb mit 512 bewusst weit über allem, was ein Editor erzeugt (gleicher Wert wie der Parser von Chromium), und
 * Aufrufer verwerfen zu tiefe Fragmente nicht, sondern schreiben sie mit `rebuild()` wohlgeformt und flach neu.
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

if (!defined('ABSPATH')) {
    exit;
}

final class HtmlNestingGuard
{
    /** Höchste geschätzte Verschachtelungstiefe, die Sanitizer und Link-Regel noch parsen. */
    public const MAX_DEPTH = 512;

    private const WHITESPACE = " \t\n\f\r";

    /** Leere Elemente (der Parser schließt sie sofort; `keygen` zählt zur Sicherheit mit). */
    private const VOID = [
        'area' => true, 'base' => true, 'basefont' => true, 'bgsound' => true, 'br' => true, 'col' => true,
        'embed' => true, 'hr' => true, 'image' => true, 'img' => true, 'input' => true, 'link' => true,
        'meta' => true, 'param' => true, 'source' => true, 'track' => true, 'wbr' => true,
    ];

    /** Start- und End-Tags, die der Parser im `<body>`-Kontext immer verwirft. */
    private const IGNORED = ['html' => true, 'head' => true, 'body' => true, 'frameset' => true, 'frame' => true];

    /** Formatierungs-Elemente (Liste der aktiven Formatierungen im HTML5-Parser). */
    private const FORMATTING = [
        'a' => true, 'b' => true, 'big' => true, 'code' => true, 'em' => true, 'font' => true, 'i' => true,
        'nobr' => true, 's' => true, 'small' => true, 'strike' => true, 'strong' => true, 'tt' => true, 'u' => true,
    ];

    /** Rohtext/RCDATA im HTML-Inhalt: Inhalt ist Text bis zum passenden End-Tag. */
    private const RAW_TEXT = [
        'style' => true, 'xmp' => true, 'iframe' => true, 'noembed' => true, 'noframes' => true,
        'textarea' => true, 'title' => true,
    ];

    /** Start-Tags, die ein offenes `<p>` schließen („close a p element“). */
    private const P_CLOSERS = [
        'address' => true, 'article' => true, 'aside' => true, 'blockquote' => true, 'center' => true,
        'details' => true, 'dialog' => true, 'dir' => true, 'div' => true, 'dl' => true, 'fieldset' => true,
        'figcaption' => true, 'figure' => true, 'footer' => true, 'header' => true, 'hgroup' => true,
        'main' => true, 'menu' => true, 'nav' => true, 'ol' => true, 'p' => true, 'search' => true,
        'section' => true, 'summary' => true, 'ul' => true, 'h1' => true, 'h2' => true, 'h3' => true,
        'h4' => true, 'h5' => true, 'h6' => true, 'pre' => true, 'listing' => true, 'form' => true, 'li' => true,
        'dd' => true, 'dt' => true, 'table' => true, 'hr' => true, 'xmp' => true,
    ];

    /**
     * Start-Tags, mit denen der Parser SVG/MathML verlässt oder HTML-Regeln anwendet (Breakout-Tags,
     * Integrationspunkte). Danach zählt der Rest konservativ.
     */
    private const FOREIGN_EXIT = [
        'b' => true, 'big' => true, 'blockquote' => true, 'body' => true, 'br' => true, 'center' => true,
        'code' => true, 'dd' => true, 'div' => true, 'dl' => true, 'dt' => true, 'em' => true, 'embed' => true,
        'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true, 'h5' => true, 'h6' => true, 'head' => true,
        'hr' => true, 'i' => true, 'img' => true, 'li' => true, 'listing' => true, 'menu' => true, 'meta' => true,
        'nobr' => true, 'ol' => true, 'p' => true, 'pre' => true, 'ruby' => true, 's' => true, 'small' => true,
        'span' => true, 'strong' => true, 'strike' => true, 'sub' => true, 'sup' => true, 'table' => true,
        'tt' => true, 'u' => true, 'ul' => true, 'var' => true, 'font' => true,
        'foreignobject' => true, 'desc' => true, 'title' => true,
        'mi' => true, 'mo' => true, 'mn' => true, 'ms' => true, 'mtext' => true, 'annotation-xml' => true,
    ];

    private const CELL = ['td' => true, 'th' => true];
    private const SECTION = ['tbody' => true, 'thead' => true, 'tfoot' => true];

    /** Liegt die geschätzte Verschachtelungstiefe über `$limit`? Läuft in linearer Zeit, ohne zu parsen. */
    public static function exceeds(string $html, int $limit = self::MAX_DEPTH): bool
    {
        return self::estimate($html, $limit + 1) > $limit;
    }

    /**
     * Geschätzte Verschachtelungstiefe: Obergrenze der Tiefe, die der HTML5-Parser aufbaut, bis auf Elemente, die
     * er selbst einfügt (`<tbody>`, `<tr>`, wiederhergestellte Formatierungen). Bricht ab, sobald `$stopAt` erreicht
     * ist.
     */
    public static function estimate(string $html, int $stopAt = PHP_INT_MAX): int
    {
        $length = strlen($html);
        $state = self::newState();
        $max = 0;
        $i = 0;

        while ($i < $length) {
            $depth = count($state['stack']);
            $inForeign = $depth > 0 && $state['foreign'][$depth - 1];
            $token = self::nextToken($html, $i, $length, $inForeign);
            if ($token === null) {
                break;
            }
            [$type, $name, $lt, $i, $selfClosing] = $token;
            if ($type === 'other') {
                continue;
            }
            $isEnd = $type === 'end';

            if ($inForeign) {
                if ($isEnd) {
                    if ($name !== $state['stack'][$depth - 1]) {
                        return max($max, self::crude($html, $i, $depth, $stopAt));
                    }
                    self::remove($state, $depth - 1);
                    continue;
                }
                if (isset(self::FOREIGN_EXIT[$name])) {
                    return max($max, self::crude($html, $lt, $depth, $stopAt));
                }
                if ($selfClosing) {
                    continue;
                }
                self::push($state, $name, true);
            } elseif ($isEnd) {
                if (!isset(self::IGNORED[$name]) && !isset(self::VOID[$name])) {
                    self::closeEnd($state, $name);
                }
                continue;
            } else {
                if (isset(self::IGNORED[$name]) || isset(self::VOID[$name])) {
                    continue;
                }
                $isForeignRoot = $name === 'svg' || $name === 'math';
                $isRaw = isset(self::RAW_TEXT[$name]) || $name === 'script' || $name === 'plaintext';
                if (($isRaw || $isForeignRoot) && ($state['count']['select'] ?? 0) > 0) {
                    // In <select> verwirft der Parser diese Tags; der Tokenizer wechselt dann nicht in den Rohtext.
                    return max($max, self::crude($html, $lt, $depth, $stopAt));
                }
                self::closeBeforeStart($state, $name);
                if ($isForeignRoot && $selfClosing) {
                    continue;
                }
                self::push($state, $name, $isForeignRoot);
                if ($name === 'plaintext') {
                    return max($max, count($state['stack']));
                }
                if ($isRaw) {
                    $close = self::rawTextEnd($html, $name, $i, $length);
                    if ($name === 'script' && str_contains(substr($html, $i, $close - $i), '<!--')) {
                        // Script-Daten mit `<!--` haben eigene Escape-Zustände: Rest konservativ zählen.
                        return max($max, self::crude($html, $i, count($state['stack']), $stopAt));
                    }
                    $i = $close;
                }
            }

            $max = max($max, count($state['stack']));
            if ($max >= $stopAt) {
                return $max;
            }
        }

        return $max;
    }

    /**
     * Schreibt ein Fragment wohlgeformt neu: jedes Element wird explizit geschlossen, Elemente tiefer als
     * `$maxDepth` entfallen (ihr Text bleibt), Kommentare, `<script>`, `<style>` und andere Rohtext-Elemente
     * entfallen samt Inhalt (ein `<iframe>` bleibt leer erhalten). Attribute und Text bleiben byte-gleich.
     *
     * Der HTML5-Parser baut aus dieser Ausgabe höchstens wenige Ebenen mehr auf (z. B. `<tbody>`), egal wie
     * verschachtelt die Eingabe war. Für die Sicherheit ist die Ausgabe nicht gedacht: sie muss weiter bereinigt
     * werden.
     */
    public static function rebuild(string $html, int $maxDepth): string
    {
        $length = strlen($html);
        /** @var list<string> $stack */
        $stack = [];
        /** @var list<string> $dropped Elemente unterhalb der Grenze (nicht ausgegeben), damit ihre End-Tags entfallen */
        $dropped = [];
        $foreignOpen = 0;
        $out = '';
        $i = 0;

        while ($i < $length) {
            $from = $i;
            $token = self::nextToken($html, $i, $length, $foreignOpen > 0);
            if ($token === null) {
                $out .= str_replace('<', '&lt;', substr($html, $from));
                break;
            }
            [$type, $name, $lt, $i, $selfClosing] = $token;
            $out .= substr($html, $from, $lt - $from);
            if ($type === 'other' || isset(self::IGNORED[$name])) {
                continue;
            }

            if ($type === 'end') {
                if ($dropped !== [] && $dropped[count($dropped) - 1] === $name) {
                    array_pop($dropped); // End-Tag eines entfallenen Elements
                    continue;
                }
                $keys = array_keys($stack, $name, true);
                $k = $keys === [] ? count($stack) : $keys[count($keys) - 1];
                if ($k < count($stack)) {
                    $dropped = []; // lagen im geschlossenen Element
                }
                while (count($stack) > $k) {
                    $out .= self::closeTag(array_pop($stack), $foreignOpen);
                }
                continue;
            }

            $tag = substr($html, $lt, $i - $lt);
            if ($selfClosing) {
                $tag = substr($tag, 0, -2) . '>';
            }
            if (isset(self::RAW_TEXT[$name]) || $name === 'script' || $name === 'plaintext') {
                $close = $name === 'plaintext' ? $length : self::rawTextEnd($html, $name, $i, $length);
                $end = $close < $length ? self::tagEnd($html, $close + 2 + strlen($name), $length) : null;
                if ($name === 'iframe' && count($stack) < $maxDepth) {
                    $out .= $tag . '</iframe>';
                }
                $i = $end === null ? $length : $end[0];
                continue;
            }
            if (isset(self::VOID[$name])) {
                // Im SVG/MathML-Fragment sind auch `br`, `img` … Fremd-Elemente und bleiben ohne End-Tag offen.
                $out .= $foreignOpen > 0 ? $tag . '</' . $name . '>' : $tag;
                continue;
            }

            if ($foreignOpen === 0 && $dropped === []) {
                // Wie der Parser: offenes <p>, voriges <li>/<dd>/<dt>/<option>, Zelle/Zeile vor neuer schließen.
                while ($stack !== [] && self::closesTop($name, $stack[count($stack) - 1])) {
                    $out .= self::closeTag(array_pop($stack), $foreignOpen);
                }
            }
            if (count($stack) >= $maxDepth) {
                if (!$selfClosing || $foreignOpen === 0) {
                    $dropped[] = $name;
                }
                continue;
            }
            if ($foreignOpen > 0 && $selfClosing) {
                $out .= $tag . '</' . $name . '>';
                continue;
            }
            $out .= $tag;
            $stack[] = $name;
            if ($name === 'svg' || $name === 'math') {
                $foreignOpen++;
            }
        }

        while ($stack !== []) {
            $out .= self::closeTag(array_pop($stack), $foreignOpen);
        }

        return $out;
    }

    private static function closeTag(string $name, int &$foreignOpen): string
    {
        if ($name === 'svg' || $name === 'math') {
            $foreignOpen--;
        }

        return '</' . $name . '>';
    }

    /** Schließt der Parser das oberste offene Element `$top` vor dem Start-Tag `$name`? */
    private static function closesTop(string $name, string $top): bool
    {
        return match ($top) {
            'p' => isset(self::P_CLOSERS[$name]),
            'li' => $name === 'li',
            'dd', 'dt' => $name === 'dd' || $name === 'dt',
            'option' => $name === 'option' || $name === 'optgroup',
            'td', 'th' => isset(self::CELL[$name]) || $name === 'tr' || isset(self::SECTION[$name]),
            'tr' => $name === 'tr' || isset(self::SECTION[$name]),
            'tbody', 'thead', 'tfoot' => isset(self::SECTION[$name]),
            default => false,
        };
    }

    /**
     * Nächstes Token ab `$i` wie im HTML5-Tokenizer (Datenzustand): Start-/End-Tag samt Attributen, sonst
     * Kommentar, Bogus-Kommentar, DOCTYPE, CDATA (`other`). Text dazwischen wird übersprungen.
     *
     * @return array{0:string,1:string,2:int,3:int,4:bool}|null [Typ, Name, Beginn `<`, Position danach, Self-Closing]
     */
    private static function nextToken(string $html, int $i, int $length, bool $inForeign): ?array
    {
        while (true) {
            $lt = strpos($html, '<', $i);
            if ($lt === false || $lt + 1 >= $length) {
                return null;
            }
            $next = $html[$lt + 1];

            if ($next === '!') {
                if (substr_compare($html, '<!--', $lt, 4) === 0) {
                    return ['other', '', $lt, self::commentEnd($html, $lt + 4, $length), false];
                }
                if ($inForeign && substr_compare($html, '<![CDATA[', $lt, 9) === 0) {
                    $end = strpos($html, ']]>', $lt + 9);
                    return ['other', '', $lt, $end === false ? $length : $end + 3, false];
                }
                return ['other', '', $lt, self::afterGt($html, $lt + 2, $length), false];
            }
            if ($next === '?') {
                return ['other', '', $lt, self::afterGt($html, $lt + 2, $length), false];
            }

            $isEnd = $next === '/';
            $nameStart = $isEnd ? $lt + 2 : $lt + 1;
            if ($nameStart >= $length) {
                return null;
            }
            if (!ctype_alpha($html[$nameStart])) {
                if ($isEnd) {
                    // `</>` wird verworfen, `</1…>` ist ein Bogus-Kommentar bis `>`.
                    $end = $html[$nameStart] === '>' ? $nameStart + 1 : self::afterGt($html, $nameStart, $length);
                    return ['other', '', $lt, $end, false];
                }
                $i = $lt + 1;
                continue;
            }

            $nameLength = strcspn($html, self::WHITESPACE . '/>', $nameStart);
            $name = strtolower(substr($html, $nameStart, $nameLength));
            $tagEnd = self::tagEnd($html, $nameStart + $nameLength, $length);
            if ($tagEnd === null) {
                return null; // Tag bis zum Ende offen: der Tokenizer verwirft es.
            }

            return [$isEnd ? 'end' : 'start', $name, $lt, $tagEnd[0], $tagEnd[1]];
        }
    }

    /** @return array{stack:list<string>,foreign:list<bool>,count:array<string,int>,blocks:list<int>} */
    private static function newState(): array
    {
        return [
            'stack' => [],    // offene Elemente (Namen in Kleinbuchstaben)
            'foreign' => [],  // SVG/MathML-Eintrag
            'count' => [],    // Anzahl je Name im Stapel
            'blocks' => [],   // Indizes der Einträge, die keine Formatierungs-Elemente sind
        ];
    }

    /**
     * @param array{stack:list<string>,foreign:list<bool>,count:array<string,int>,blocks:list<int>} $state
     */
    private static function push(array &$state, string $name, bool $foreign): void
    {
        if (!isset(self::FORMATTING[$name]) || $foreign) {
            $state['blocks'][] = count($state['stack']);
        }
        $state['stack'][] = $name;
        $state['foreign'][] = $foreign;
        $state['count'][$name] = ($state['count'][$name] ?? 0) + 1;
    }

    /**
     * Entfernt den Eintrag `$k`. Über ihm liegen nur Formatierungs-Elemente, die Indizes in `blocks` bleiben gültig.
     *
     * @param array{stack:list<string>,foreign:list<bool>,count:array<string,int>,blocks:list<int>} $state
     */
    private static function remove(array &$state, int $k): void
    {
        $name = $state['stack'][$k];
        if ($state['blocks'] !== [] && $state['blocks'][count($state['blocks']) - 1] === $k) {
            array_pop($state['blocks']);
        }
        if ($k === count($state['stack']) - 1) {
            array_pop($state['stack']);
            array_pop($state['foreign']);
        } else {
            array_splice($state['stack'], $k, 1);
            array_splice($state['foreign'], $k, 1);
        }
        $state['count'][$name]--;
    }

    /**
     * Index des obersten Eintrags, der kein Formatierungs-Element ist (darüber nur Formatierungs-Elemente), wenn
     * sein Name in `$names` steht; sonst -1.
     *
     * @param array{stack:list<string>,foreign:list<bool>,count:array<string,int>,blocks:list<int>} $state
     * @param array<string,bool> $names
     */
    private static function topBlock(array $state, array $names): int
    {
        if ($state['blocks'] === []) {
            return -1;
        }
        $k = $state['blocks'][count($state['blocks']) - 1];

        return isset($names[$state['stack'][$k]]) ? $k : -1;
    }

    /**
     * Elemente, die der Parser vor einem Start-Tag sicher schließt: `<p>` vor Block-Elementen, das vorige `<li>`,
     * `<dd>`/`<dt>`, `<option>`, Tabellenzelle/-zeile/-bereich. Nur wenn das Element oben liegt (darüber höchstens
     * Formatierungs-Elemente); sonst bleibt es gezählt.
     *
     * @param array{stack:list<string>,foreign:list<bool>,count:array<string,int>,blocks:list<int>} $state
     */
    private static function closeBeforeStart(array &$state, string $name): void
    {
        if ($name === 'option' || $name === 'optgroup') {
            $top = count($state['stack']) - 1;
            if ($top >= 0 && $state['stack'][$top] === 'option') {
                self::remove($state, $top);
            }
        }
        if ($name === 'li' && ($k = self::topBlock($state, ['li' => true])) >= 0) {
            self::remove($state, $k);
        }
        if (($name === 'dd' || $name === 'dt') && ($k = self::topBlock($state, ['dd' => true, 'dt' => true])) >= 0) {
            self::remove($state, $k);
        }
        if (isset(self::CELL[$name]) || $name === 'tr' || isset(self::SECTION[$name])) {
            if (($k = self::topBlock($state, self::CELL)) >= 0) {
                self::remove($state, $k);
            }
        }
        if (($name === 'tr' || isset(self::SECTION[$name])) && ($k = self::topBlock($state, ['tr' => true])) >= 0) {
            self::remove($state, $k);
        }
        if (isset(self::SECTION[$name]) && ($k = self::topBlock($state, self::SECTION)) >= 0) {
            self::remove($state, $k);
        }
        if (isset(self::P_CLOSERS[$name]) && ($k = self::topBlock($state, ['p' => true])) >= 0) {
            self::remove($state, $k);
        }
    }

    /**
     * End-Tag im HTML-Inhalt: schließt den Eintrag nur, wenn über ihm höchstens Formatierungs-Elemente liegen (die
     * gezählt bleiben, weil der Parser sie wiederherstellt). `</tr>`, `</tbody>` und `</table>` schließen zusätzlich
     * offene Zellen/Zeilen/Bereiche darüber. Sonst bleibt die Schätzung unverändert.
     *
     * @param array{stack:list<string>,foreign:list<bool>,count:array<string,int>,blocks:list<int>} $state
     */
    private static function closeEnd(array &$state, string $name): void
    {
        if (($state['count'][$name] ?? 0) === 0) {
            return;
        }

        $through = match (true) {
            $name === 'tr' => self::CELL,
            isset(self::SECTION[$name]) => self::CELL + ['tr' => true],
            $name === 'table' => self::CELL + self::SECTION + ['tr' => true, 'caption' => true, 'colgroup' => true],
            default => [],
        };
        if ($through !== []) {
            // Höchstens vier Ebenen (Bereich, Zeile, Zelle, Beschriftung): begrenzt die Arbeit je End-Tag.
            $j = count($state['blocks']) - 1;
            for ($steps = 0; $j >= 0 && $steps < 4 && isset($through[$state['stack'][$state['blocks'][$j]]]); $steps++) {
                $j--;
            }
            if ($j >= 0 && $state['stack'][$state['blocks'][$j]] === $name) {
                for ($n = count($state['blocks']) - $j; $n > 0; $n--) {
                    self::remove($state, $state['blocks'][count($state['blocks']) - 1]);
                }
            }
            return;
        }

        $top = count($state['stack']) - 1;
        if ($state['stack'][$top] === $name) {
            self::remove($state, $top);
            return;
        }

        $block = $state['blocks'] === [] ? -1 : $state['blocks'][count($state['blocks']) - 1];
        if (!isset(self::FORMATTING[$name])) {
            if ($block >= 0 && $state['stack'][$block] === $name) {
                self::remove($state, $block);
            }
            return;
        }

        $above = array_keys(array_slice($state['stack'], $block + 1), $name, true);
        if ($above !== []) {
            self::remove($state, $block + 1 + $above[count($above) - 1]);
        }
    }

    /**
     * Konservativer Rest: jedes Start-Tag zählt, kein End-Tag. Auch `<br>` oder `<img>` zählen, weil sie im
     * SVG/MathML-Fragment Fremd-Elemente sind, die offen bleiben.
     */
    private static function crude(string $html, int $offset, int $depth, int $stopAt): int
    {
        $count = preg_match_all('/<[a-zA-Z]/', $html, $matches, 0, $offset);

        return $count === false ? $stopAt : min($stopAt, $depth + $count);
    }

    /**
     * Ende eines Tags ab dem Zeichen nach dem Namen, wie im HTML5-Tokenizer (Attribute, Werte in `"`/`'`).
     *
     * @return array{0:int,1:bool}|null Position nach `>` und Self-Closing-Flag; null bei Ende ohne `>`
     */
    private static function tagEnd(string $html, int $i, int $length): ?array
    {
        while (true) {
            $i += strspn($html, self::WHITESPACE, $i);
            if ($i >= $length) {
                return null;
            }
            $char = $html[$i];
            if ($char === '>') {
                return [$i + 1, false];
            }
            if ($char === '/') {
                if ($i + 1 < $length && $html[$i + 1] === '>') {
                    return [$i + 2, true];
                }
                $i++;
                continue;
            }

            // Attributname: das erste Zeichen gehört immer dazu (auch `=`, `"`, `'`).
            $i++;
            $i += strcspn($html, self::WHITESPACE . '/>=', $i);
            $i += strspn($html, self::WHITESPACE, $i);
            if ($i >= $length) {
                return null;
            }
            if ($html[$i] !== '=') {
                continue;
            }
            $i++;
            $i += strspn($html, self::WHITESPACE, $i);
            if ($i >= $length) {
                return null;
            }
            $quote = $html[$i];
            if ($quote === '"' || $quote === "'") {
                $close = strpos($html, $quote, $i + 1);
                if ($close === false) {
                    return null;
                }
                $i = $close + 1;
            } elseif ($quote !== '>') {
                $i += strcspn($html, self::WHITESPACE . '>', $i);
            }
        }
    }

    /** Position nach dem Kommentarende (`-->`, `--!>`, auch `<!-->` und `<!--->`) oder Textende. */
    private static function commentEnd(string $html, int $i, int $length): int
    {
        if ($i < $length && $html[$i] === '>') {
            return $i + 1;
        }
        if ($i + 1 < $length && $html[$i] === '-' && $html[$i + 1] === '>') {
            return $i + 2;
        }
        // Erstes `-->` oder `--!>` (ein Suchlauf, damit viele Kommentare linear bleiben).
        if (preg_match('/--!?>/', $html, $match, PREG_OFFSET_CAPTURE, $i) !== 1) {
            return $length;
        }

        return (int) $match[0][1] + strlen($match[0][0]);
    }

    private static function afterGt(string $html, int $i, int $length): int
    {
        $gt = strpos($html, '>', $i);

        return $gt === false ? $length : $gt + 1;
    }

    /** Anfang des passenden End-Tags (`</name` + Leerraum, `/` oder `>`) oder Textende. */
    private static function rawTextEnd(string $html, string $name, int $i, int $length): int
    {
        if (preg_match('~</' . preg_quote($name, '~') . '[\t\n\f\r />]~i', $html, $match, PREG_OFFSET_CAPTURE, $i) === 1) {
            return (int) $match[0][1];
        }

        return $length;
    }
}
