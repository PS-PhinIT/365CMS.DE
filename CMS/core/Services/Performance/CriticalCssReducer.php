<?php
declare(strict_types=1);

namespace CMS\Services\Performance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Kürzt ein Stylesheet auf die Regeln, die ein Dokument braucht (4.4.0, V44-08).
 *
 * Grundlage sind die Merkmale des Dokuments: Elementnamen (`nav`), Klassen (`.card`) und IDs (`#top`). Eine Regel entfällt nur,
 * wenn jedem ihrer Selektoren mindestens ein Merkmal fehlt. Attribut- und Pseudo-Selektoren sowie alles in Klammern
 * (`:not(…)`, `:is(…)`) zählen nicht als Merkmal; was sich nicht sicher lesen lässt, bleibt.
 *
 * Zu jedem entfallenen Selektor nennt das Ergebnis ein fehlendes Merkmal. Enthält eine Seite keines davon, passt auf ihr keiner
 * der entfallenen Selektoren: Die Kurzfassung ist dann für diese Seite vollständig.
 */
final class CriticalCssReducer
{
    /** Zustände, die Skripte erst im Browser setzen; Selektoren damit bleiben immer. */
    public const STATE_PATTERNS = [
        '.is-*', '.has-*', '.js', '.js-*', '.no-js', '.active', '.open', '.show', '.shown', '.hidden', '.visible', '.sticky', '.scrolled',
        '.loaded', '.loading', '.collapsed', '.expanded', '.current', '.selected', '.disabled', '.dark', '.light', '.dark-mode',
        // Diese Elemente hat jede Seite.
        'html', 'body',
    ];

    /** @var array<string, true> */
    private array $missing = [];
    /** @var array<string, true> */
    private array $used = [];
    private string $keepPattern;

    /**
     * @param array<string, mixed> $tokens Merkmale des Dokuments als Schlüssel
     * @param list<string> $keep weitere Muster (`.name`, `#name`, `element`, `*` als Platzhalter)
     */
    private function __construct(private readonly array $tokens, array $keep)
    {
        $parts = array_map(
            static fn (string $pattern): string => str_replace('\*', '.*', preg_quote($pattern, '~')),
            array_merge(self::STATE_PATTERNS, $keep)
        );
        $this->keepPattern = '~^(?:' . implode('|', $parts) . ')$~D';
    }

    /**
     * @param array<string, mixed> $tokens
     * @param list<string> $keep
     * @return array{css: string, missing: list<string>, used: list<string>}|null null = Datei ungeeignet, normal laden
     */
    public static function reduce(string $css, array $tokens, array $keep = []): ?array
    {
        // `</` könnte das <style>-Element schließen.
        if (str_contains($css, '</') || preg_match('~@(?:import|namespace)\b~i', $css) === 1) {
            return null;
        }
        $reducer = new self($tokens, $keep);
        $nodes = $reducer->nodes($css);
        if ($nodes === null) {
            return null;
        }

        // Schriften und Animationen nur, wenn eine verbliebene Regel ihren Namen nennt.
        $rules = '';
        foreach ($nodes as $node) {
            $rules .= $node['name'] === null ? $node['css'] : '';
        }
        $out = '';
        foreach ($nodes as $node) {
            if ($node['name'] === null || $node['name'] === '' || stripos($rules, $node['name']) !== false) {
                $out .= $node['css'];
            }
        }

        return ['css' => $out, 'missing' => array_map('strval', array_keys($reducer->missing)), 'used' => array_map('strval', array_keys($reducer->used))];
    }

    /**
     * Regeln einer Ebene. `name` = nur bei Verwendung behalten.
     *
     * @return list<array{css: string, name: ?string}>|null null = nicht lesbar
     */
    private function nodes(string $css): ?array
    {
        $nodes = [];
        $length = strlen($css);
        $pos = 0;
        while ($pos < $length) {
            $end = self::findEnd($css, $pos, ['{', ';', '}']);
            if ($end === null) {
                return trim(substr($css, $pos)) === '' ? $nodes : null;
            }
            if ($css[$end] === '}') {
                return null;
            }
            $prelude = trim(substr($css, $pos, $end - $pos));
            if ($css[$end] === ';') {
                if ($prelude !== '' && stripos($prelude, '@charset') !== 0) {
                    $nodes[] = ['css' => $prelude . ';', 'name' => null];
                }
                $pos = $end + 1;
                continue;
            }
            $close = self::findEnd($css, $end + 1, ['}']);
            if ($close === null || $prelude === '') {
                return null;
            }
            $body = substr($css, $end + 1, $close - $end - 1);
            $pos = $close + 1;

            if ($prelude[0] !== '@') {
                if (trim($body) !== '' && $this->matches($prelude)) {
                    $nodes[] = ['css' => $prelude . '{' . $body . '}', 'name' => null];
                }
                continue;
            }

            preg_match('~^@([a-z-]+)\s*(.*)$~is', $prelude, $match);
            $rule = strtolower($match[1] ?? '');
            $condition = trim($match[2] ?? '');
            if ($rule === 'page' || ($rule === 'media' && preg_match('~^(?:only\s+)?print\b[^,]*$~i', $condition) === 1)) {
                continue;
            }
            if (in_array($rule, ['media', 'supports', 'layer', 'container', 'starting-style'], true)) {
                $inner = $this->nodes($body);
                if ($inner === null) {
                    return null;
                }
                $innerCss = implode('', array_column($inner, 'css'));
                // Eine leere Ebene legt weiterhin die Reihenfolge der Ebenen fest.
                if ($innerCss !== '' || $rule === 'layer') {
                    $nodes[] = ['css' => $prelude . '{' . $innerCss . '}', 'name' => null];
                }
                continue;
            }
            $name = null;
            if ($rule === 'keyframes' || $rule === '-webkit-keyframes') {
                $name = trim($condition, "\"' ");
            } elseif ($rule === 'font-face') {
                $name = preg_match('~font-family\s*:\s*(["\']?)([^;"\'}]+)\1~i', $body, $family) === 1 ? trim($family[2]) : '';
            }
            $nodes[] = ['css' => $prelude . '{' . $body . '}', 'name' => $name];
        }

        return $nodes;
    }

    /**
     * Nächstes Zeichen aus `$stops` auf der Ebene von `$pos`; Zeichenketten, Klammern, Escapes und Blöcke werden übersprungen.
     *
     * @param list<string> $stops
     */
    private static function findEnd(string $css, int $pos, array $stops): ?int
    {
        $length = strlen($css);
        $round = 0;
        $curly = 0;
        while ($pos < $length) {
            $pos += strcspn($css, "\\\"'()[]{};/", $pos);
            if ($pos >= $length) {
                return null;
            }
            $char = $css[$pos];
            if ($char === '\\') {
                $pos += 2;
                continue;
            }
            if ($char === '/') {
                if (($css[$pos + 1] ?? '') === '*') {
                    $end = strpos($css, '*/', $pos + 2);
                    if ($end === false) {
                        return null;
                    }
                    $pos = $end + 2;
                    continue;
                }
                $pos++;
                continue;
            }
            if ($char === '"' || $char === "'") {
                for ($pos++; $pos < $length && $css[$pos] !== $char; $pos++) {
                    if ($css[$pos] === '\\') {
                        $pos++;
                    }
                }
                $pos++;
                continue;
            }
            if ($round === 0 && $curly === 0 && in_array($char, $stops, true)) {
                return $pos;
            }
            if ($char === '(' || $char === '[') {
                $round++;
            } elseif ($char === ')' || $char === ']') {
                $round = max(0, $round - 1);
            } elseif ($char === '{' && $round === 0) {
                $curly++;
            } elseif ($char === '}' && $round === 0) {
                $curly--;
            }
            $pos++;
        }

        return null;
    }

    private function matches(string $prelude): bool
    {
        $missing = [];
        $matches = false;
        foreach (self::splitSelectors($prelude) as $selector) {
            $absent = null;
            foreach (self::selectorTokens($selector) as $token) {
                if (isset($this->tokens[$token])) {
                    $this->used[$token] = true;
                } elseif ($absent === null && preg_match($this->keepPattern, $token) !== 1) {
                    $absent = $token;
                }
            }
            if ($absent === null) {
                $matches = true;
            } else {
                $missing[$absent] = true;
            }
        }
        if (!$matches) {
            $this->missing += $missing;
        }

        return $matches;
    }

    /** @return list<string> */
    private static function splitSelectors(string $prelude): array
    {
        $parts = [];
        $start = 0;
        $depth = 0;
        for ($i = 0, $length = strlen($prelude); $i < $length; $i++) {
            $char = $prelude[$i];
            if ($char === '\\') {
                $i++;
            } elseif ($char === '"' || $char === "'") {
                $end = strpos($prelude, $char, $i + 1);
                $i = $end === false ? $length : $end;
            } elseif ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = substr($prelude, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $parts[] = substr($prelude, $start);

        return $parts;
    }

    /**
     * Merkmale, die ein Element auf dem Weg zum Treffer haben muss; leer = unbekannt oder allgemein, die Regel bleibt.
     *
     * @return list<string>
     */
    public static function selectorTokens(string $selector): array
    {
        $tokens = [];
        $length = strlen($selector);
        $ident = '~\G(?:[a-zA-Z0-9_\-\x80-\xff]|\\\\[^0-9a-fA-F\s])+~';
        for ($i = 0; $i < $length;) {
            $char = $selector[$i];
            if ($char === '[' || $char === '(') {
                $close = $char === '[' ? ']' : ')';
                $depth = 0;
                for (; $i < $length; $i++) {
                    if ($selector[$i] === '\\') {
                        $i++;
                    } elseif ($selector[$i] === '"' || $selector[$i] === "'") {
                        $end = strpos($selector, $selector[$i], $i + 1);
                        if ($end === false) {
                            return [];
                        }
                        $i = $end;
                    } elseif ($selector[$i] === $char) {
                        $depth++;
                    } elseif ($selector[$i] === $close && --$depth === 0) {
                        break;
                    }
                }
                $i++;
                continue;
            }
            if ($char === ':') {
                $i += ($selector[$i + 1] ?? '') === ':' ? 2 : 1;
                $i += strspn($selector, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_', $i);
                continue;
            }
            if ($char === '\\' || $char === '|') {
                return [];
            }
            $prefix = $char === '.' || $char === '#' ? $char : '';
            $i += $prefix === '' ? 0 : 1;
            if (preg_match($ident, $selector, $match, 0, $i) === 1) {
                $i += strlen($match[0]);
                // Escape mit Hexadezimalziffern (`\31 0`) wird nicht aufgelöst.
                if (($selector[$i] ?? '') === '\\') {
                    return [];
                }
                $name = (string) preg_replace('~\\\\(.)~s', '$1', $match[0]);
                $tokens[] = $prefix === '' ? strtolower($name) : $prefix . $name;
                continue;
            }
            if ($prefix !== '') {
                return [];
            }
            $i++;
        }

        return $tokens;
    }
}
