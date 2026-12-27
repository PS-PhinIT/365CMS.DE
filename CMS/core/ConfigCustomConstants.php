<?php
declare(strict_types=1);

namespace CMS;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Audit 4.3.6 UPD-03: Eigene Konstanten einer bestehenden `config/app.php` beim Neuschreiben übernehmen.
 *
 * Installer (Update/Neuinstallation) und Einstellungsmodul (Ersatzvorlage) schreiben `config/app.php` aus einer Vorlage
 * neu. Bis 4.3.5 gingen dabei alle Konstanten verloren, die die Vorlage nicht kennt, etwa `CMS_UPDATE_TRUST_ANCHORS`
 * und `CMS_UPDATE_SIGNATURE_MODE` (der Signaturzwang fiel still weg), `CMS_LOCK_PATH` oder eigene Werte.
 *
 * {@see self::merge()} hängt jede `define()`-Zeile der alten Datei, deren Name die neue Datei nicht definiert, in den
 * markierten Block „Eigene Konstanten“ an (als `defined('X') || define('X', …);` mit dem unveränderten Wert-Ausdruck).
 * Werte mit Variablen (`$x`) lassen sich außerhalb der alten Datei nicht auswerten; dann bricht das Schreiben ab,
 * statt die Konstante still zu verlieren. Die Datei hat keine Abhängigkeiten, damit der Installer sie ohne Autoloader
 * einbinden kann.
 */
final class ConfigCustomConstants
{
    public const BLOCK_START = '// ─── Eigene Konstanten (beim Neuschreiben aus der bisherigen config/app.php übernommen) ───';
    public const BLOCK_END = '// ─── Ende eigene Konstanten ───';

    /**
     * `define()`-Aufrufe mit festem Namen: Name → Wert-Ausdruck (Quelltext des zweiten Arguments, getrimmt). Bei
     * mehrfacher Definition gilt die erste (wie zur Laufzeit).
     *
     * @return array<string, string>
     */
    public static function defines(string $content): array
    {
        $found = [];
        try {
            $tokens = token_get_all($content);
        } catch (\Throwable) {
            return [];
        }
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING || strcasecmp($token[1], 'define') !== 0) {
                continue;
            }
            $previous = self::previousSignificant($tokens, $i);
            if ($previous !== null && (in_array($previous, ['->', '::'], true) || (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR], true)))) {
                continue;
            }
            $j = self::nextSignificant($tokens, $i + 1);
            if ($j === null || $tokens[$j] !== '(') {
                continue;
            }
            $nameIndex = self::nextSignificant($tokens, $j + 1);
            if ($nameIndex === null || !is_array($tokens[$nameIndex]) || $tokens[$nameIndex][0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $comma = self::nextSignificant($tokens, $nameIndex + 1);
            if ($comma === null || $tokens[$comma] !== ',') {
                continue;
            }
            $name = self::unquote($tokens[$nameIndex][1]);
            if ($name === null || preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
                continue;
            }
            // Wert bis zur schließenden Klammer bzw. bis zu einem dritten Argument auf derselben Ebene.
            $depth = 0;
            $value = '';
            for ($k = $comma + 1; $k < $count; $k++) {
                $part = $tokens[$k];
                $text = is_array($part) ? $part[1] : $part;
                if (in_array($text, ['(', '[', '{'], true) || (is_array($part) && in_array($part[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif (in_array($text, [')', ']', '}'], true)) {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                } elseif ($text === ',' && $depth === 0) {
                    break;
                }
                $value .= $text;
            }
            $value = trim($value);
            if ($value !== '' && !isset($found[$name])) {
                $found[$name] = $value;
            }
        }

        return $found;
    }

    /**
     * Neue Datei plus Block „Eigene Konstanten“ mit allen Konstanten der alten Datei, die die neue nicht definiert.
     *
     * @return array{content: string, carried: list<string>, error: string}
     */
    public static function merge(string $oldContent, string $newContent): array
    {
        $old = self::defines($oldContent);
        $new = self::defines($newContent);
        $lines = [];
        $carried = [];
        $unsupported = [];
        foreach ($old as $name => $value) {
            if (isset($new[$name])) {
                continue;
            }
            if (preg_match('/\$[A-Za-z_\x80-\xff]/', self::stripStrings($value)) === 1) {
                $unsupported[] = $name;
                continue;
            }
            $lines[] = "defined('" . $name . "') || define('" . $name . "', " . $value . ');';
            $carried[] = $name;
        }
        if ($unsupported !== []) {
            return [
                'content' => $newContent,
                'carried' => $carried,
                'error' => 'Fehler: Eigene Konstante(n) ' . implode(', ', $unsupported) . ' verwenden Variablen und lassen sich nicht übernehmen; config/app.php wurde nicht neu geschrieben. Wert von Hand als festen Wert eintragen und erneut speichern.',
            ];
        }
        if ($lines === []) {
            return ['content' => $newContent, 'carried' => [], 'error' => ''];
        }

        return [
            'content' => rtrim($newContent, "\n") . "\n\n" . self::BLOCK_START . "\n" . implode("\n", $lines) . "\n" . self::BLOCK_END . "\n",
            'carried' => $carried,
            'error' => '',
        ];
    }

    /**
     * Namen, die die alte Datei definiert und die neue nicht (Gegenprobe nach dem Zusammenführen).
     *
     * @return list<string>
     */
    public static function missing(string $oldContent, string $newContent): array
    {
        return array_values(array_diff(array_keys(self::defines($oldContent)), array_keys(self::defines($newContent))));
    }

    /** @param array<int, mixed> $tokens */
    private static function nextSignificant(array $tokens, int $from): ?int
    {
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    /** @param array<int, mixed> $tokens */
    private static function previousSignificant(array $tokens, int $from): mixed
    {
        for ($i = $from - 1; $i >= 0; $i--) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $tokens[$i];
        }

        return null;
    }

    private static function unquote(string $literal): ?string
    {
        if (strlen($literal) < 2) {
            return null;
        }
        $quote = $literal[0];
        if (($quote !== "'" && $quote !== '"') || $literal[strlen($literal) - 1] !== $quote) {
            return null;
        }
        $inner = substr($literal, 1, -1);

        return $quote === '"' && str_contains($inner, '$') ? null : stripcslashes($inner);
    }

    private static function stripStrings(string $expression): string
    {
        $out = '';
        foreach (token_get_all('<?php ' . $expression . ';') as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }
}
