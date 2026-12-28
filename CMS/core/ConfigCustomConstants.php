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
 * statt die Konstante still zu verlieren. Ebenso bei Konstanten, die die alte Datei nur unter einer Bedingung oder
 * mehrfach definiert (`if/else`, `?:`, `&&`/`||`, Funktionsrumpf): Übernommen würde sonst nur die erste Fassung ohne
 * Bedingung, aus `if (staging) { …'off' } else { …'enforce' }` würde still `'off'`. Erlaubt sind die Schutzformen
 * `defined('X') || define('X', …);` und `if (!defined('X')) { define('X', …); }` ohne else. `const X = …;` auf oberster
 * Ebene, das die Vorlage nicht kennt, bricht ebenfalls ab. Die Datei hat keine Abhängigkeiten, damit der Installer sie
 * ohne Autoloader einbinden kann. Kommentare im Wert-Ausdruck entfallen (in der einzeiligen Fassung stünde `);` sonst im
 * Kommentar); ergibt eine übernommene Zeile trotzdem kein gültiges PHP, bricht das Schreiben ebenfalls ab.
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
        return self::analyze($content)['defines'];
    }

    /**
     * `define()`-Aufrufe (erste Fassung je Name), Namen mit bedingter oder mehrfacher Definition und `const`-Namen der
     * obersten Ebene.
     *
     * @return array{defines: array<string, string>, conditional: list<string>, repeated: list<string>, consts: list<string>}
     */
    public static function analyze(string $content): array
    {
        $found = [];
        $conditional = [];
        $counts = [];
        try {
            $tokens = token_get_all($content);
        } catch (\Throwable) {
            return ['defines' => [], 'conditional' => [], 'repeated' => [], 'consts' => []];
        }
        [$significant, $position, $nesting] = self::structure($tokens);
        $consts = [];
        foreach ($significant as $n => $index) {
            if (is_array($tokens[$index]) && $tokens[$index][0] === T_CONST && $nesting[$n] === 0
                && !($n > 0 && is_array($tokens[$significant[$n - 1]]) && $tokens[$significant[$n - 1]][0] === T_USE)) {
                foreach (self::constNames($tokens, $significant, $n) as $constName) {
                    $consts[] = $constName;
                }
            }
        }
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || strcasecmp(ltrim($token[1], '\\'), 'define') !== 0) {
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
                // Kommentare im Wert (`define('X', true // Schalter` + Zeilenumbruch + `);`) nicht übernehmen: In der
                // einzeiligen Fassung `defined('X') || define('X', …);` stünde `);` sonst im Kommentar (Parse-Fehler).
                if (is_array($part) && in_array($part[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $value .= ' ';
                    continue;
                }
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
            if ($value === '') {
                continue;
            }
            $counts[$name] = ($counts[$name] ?? 0) + 1;
            if (!self::isUnconditional($tokens, $significant, $nesting, $position[$i], $name)) {
                $conditional[] = $name;
            }
            if (!isset($found[$name])) {
                $found[$name] = $value;
            }
        }

        return [
            'defines' => $found,
            'conditional' => array_values(array_unique($conditional)),
            'repeated' => array_keys(array_filter($counts, static fn (int $n): bool => $n > 1)),
            'consts' => array_values(array_unique($consts)),
        ];
    }

    /**
     * Neue Datei plus Block „Eigene Konstanten“ mit allen Konstanten der alten Datei, die die neue nicht definiert.
     *
     * @return array{content: string, carried: list<string>, error: string}
     */
    public static function merge(string $oldContent, string $newContent): array
    {
        $oldInfo = self::analyze($oldContent);
        $newInfo = self::analyze($newContent);
        $old = $oldInfo['defines'];
        $new = $newInfo['defines'] + array_fill_keys($newInfo['consts'], '');
        $lines = [];
        $carried = [];
        $unsupported = [];
        $conditional = [];
        $broken = [];
        foreach ($old as $name => $value) {
            if (isset($new[$name])) {
                continue;
            }
            if (in_array($name, $oldInfo['conditional'], true) || in_array($name, $oldInfo['repeated'], true)) {
                $conditional[] = $name;
                continue;
            }
            if (preg_match('/\$[A-Za-z_\x80-\xff]/', self::stripStrings($value)) === 1) {
                $unsupported[] = $name;
                continue;
            }
            $line = "defined('" . $name . "') || define('" . $name . "', " . $value . ');';
            if (!self::isParsable("<?php\n" . $line . "\n")) {
                $broken[] = $name;
                continue;
            }
            $lines[] = $line;
            $carried[] = $name;
        }
        $consts = array_values(array_filter($oldInfo['consts'], static fn (string $name): bool => !isset($new[$name])));
        $errors = [];
        if ($unsupported !== []) {
            $errors[] = 'Fehler: Eigene Konstante(n) ' . implode(', ', $unsupported) . ' verwenden Variablen und lassen sich nicht übernehmen; config/app.php wurde nicht neu geschrieben. Wert von Hand als festen Wert eintragen und erneut speichern.';
        }
        if ($conditional !== []) {
            $errors[] = 'Fehler: Eigene Konstante(n) ' . implode(', ', $conditional) . ' werden nur unter einer Bedingung oder mehrfach definiert (if/else, ?:, &&, ||) und lassen sich nicht übernehmen; config/app.php wurde nicht neu geschrieben. Je Konstante eine einzelne define()-Zeile ohne Bedingung eintragen (eine Umgebungsabhängigkeit z. B. im Wert per getenv()) und erneut speichern.';
        }
        if ($broken !== []) {
            $errors[] = 'Fehler: Eigene Konstante(n) ' . implode(', ', $broken) . ' ergeben als einzelne define()-Zeile kein gültiges PHP und lassen sich nicht übernehmen; config/app.php wurde nicht neu geschrieben. Wert als einfachen Ausdruck in einer define()-Zeile eintragen und erneut speichern.';
        }
        if ($consts !== []) {
            $errors[] = 'Fehler: Eigene Konstante(n) ' . implode(', ', $consts) . ' sind mit const deklariert und lassen sich nicht übernehmen; config/app.php wurde nicht neu geschrieben. Als define()-Zeile eintragen und erneut speichern.';
        }
        if ($errors !== []) {
            return ['content' => $newContent, 'carried' => $carried, 'error' => implode(' ', $errors)];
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
     * Ob `$content` sich als PHP parsen lässt (`token_get_all()` mit TOKEN_PARSE, ohne die Datei auszuführen).
     * {@see self::merge()} prüft damit jede übernommene Zeile; Installer und Einstellungsmodul prüfen zusätzlich die
     * fertige `config/app.php` vor dem Schreiben, denn eine nicht parsbare Datei legt jede Seite mit HTTP 500 still.
     */
    public static function isParsable(string $content): bool
    {
        try {
            token_get_all($content, TOKEN_PARSE);
        } catch (\ParseError) {
            return false;
        }

        return true;
    }

    /**
     * Namen, die die alte Datei definiert und die neue nicht. Installer (`InstallerService::createConfigFile()`) und
     * Einstellungsmodul (`SettingsModule::updateConfigFile()`) rufen das als Gegenprobe nach einem fehlerfreien
     * {@see self::merge()} auf und schreiben `config/app.php` nicht, wenn die Liste nicht leer ist ({@see self::lostMessage()}).
     * Wie in {@see self::merge()} gilt eine Konstante der neuen Datei auch als vorhanden, wenn sie dort per `const` auf
     * oberster Ebene deklariert ist (sonst bräche die Gegenprobe ab, obwohl nichts verloren geht).
     *
     * @return list<string>
     */
    public static function missing(string $oldContent, string $newContent): array
    {
        $newInfo = self::analyze($newContent);
        $present = array_merge(array_keys($newInfo['defines']), $newInfo['consts']);

        return array_values(array_diff(array_keys(self::defines($oldContent)), $present));
    }

    /**
     * Meldung, wenn die Gegenprobe {@see self::missing()} Konstanten findet, die beim Neuschreiben verloren gingen.
     *
     * @param list<string> $lost
     */
    public static function lostMessage(array $lost): string
    {
        return 'Fehler: Konstante(n) ' . implode(', ', $lost) . ' würden beim Neuschreiben verloren gehen;'
            . ' config/app.php wurde nicht neu geschrieben, die bisherige Datei bleibt unverändert.';
    }

    /**
     * Bedeutsame Token (ohne Leerraum und Kommentare), Position jedes Tokens in dieser Liste und Schachtelungstiefe je
     * bedeutsamem Token (geschweifte Klammern und alternative Syntax `if (…): … endif;`).
     *
     * @param array<int, mixed> $tokens
     * @return array{0: list<int>, 1: array<int, int>, 2: list<int>}
     */
    private static function structure(array $tokens): array
    {
        $significant = [];
        $position = [];
        foreach ($tokens as $index => $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $position[$index] = count($significant);
            $significant[] = $index;
        }
        $depth = [];
        $level = 0;
        $altOpeners = [];
        foreach ($significant as $n => $index) {
            $token = $tokens[$index];
            $text = is_array($token) ? $token[1] : $token;
            $depth[$n] = $level;
            if ($text === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $level++;
            } elseif ($text === '}') {
                $level = max(0, $level - 1);
            } elseif (isset($altOpeners[$n])) {
                $level++;
            } elseif (is_array($token) && in_array($token[0], [T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH, T_ENDDECLARE], true)) {
                $level = max(0, $level - 1);
            } elseif (is_array($token) && in_array($token[0], [T_IF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH], true)) {
                // Alternative Syntax: `if (…):` öffnet einen Block bis endif (elseif/else setzen ihn nur fort).
                $close = self::matchingParen($tokens, $significant, $n + 1);
                if ($close !== null && isset($significant[$close + 1]) && $tokens[$significant[$close + 1]] === ':') {
                    $altOpeners[$close + 1] = true;
                }
            }
        }

        return [$significant, $position, $depth];
    }

    /**
     * Index (in `$significant`) der schließenden Klammer zur öffnenden an `$open`, sonst null.
     *
     * @param array<int, mixed> $tokens
     * @param list<int>         $significant
     */
    private static function matchingParen(array $tokens, array $significant, int $open): ?int
    {
        if (!isset($significant[$open]) || $tokens[$significant[$open]] !== '(') {
            return null;
        }
        $level = 0;
        for ($n = $open, $total = count($significant); $n < $total; $n++) {
            $text = $tokens[$significant[$n]];
            if ($text === '(') {
                $level++;
            } elseif ($text === ')' && --$level === 0) {
                return $n;
            }
        }

        return null;
    }

    /**
     * Gilt das `define()` an Position `$n` immer (oberste Ebene, eigene Anweisung), höchstens geschützt durch
     * `defined('X') ||`, `!defined('X') &&` oder `if (!defined('X')) { … }` ohne else?
     *
     * @param array<int, mixed> $tokens
     * @param list<int>         $significant
     * @param list<int>         $depth
     */
    private static function isUnconditional(array $tokens, array $significant, array $depth, int $n, string $name): bool
    {
        $text = static fn (int $m): string => isset($significant[$m])
            ? strtolower(ltrim(is_array($tokens[$significant[$m]]) ? $tokens[$significant[$m]][1] : $tokens[$significant[$m]], '\\'))
            : '';
        $isName = static fn (int $m): bool => isset($significant[$m]) && is_array($tokens[$significant[$m]])
            && $tokens[$significant[$m]][0] === T_CONSTANT_ENCAPSED_STRING && self::unquote($tokens[$significant[$m]][1]) === $name;
        $isBoundary = static fn (int $m): bool => $m < 0 || in_array($text($m), [';', '{', '}'], true)
            || (is_array($tokens[$significant[$m]]) && in_array($tokens[$significant[$m]][0], [T_OPEN_TAG, T_CLOSE_TAG], true));
        $statementStart = static function (int $m) use ($isBoundary): int {
            while (!$isBoundary($m - 1)) {
                $m--;
            }

            return $m;
        };
        // `if (!defined('X'))` bzw. `defined('X') ||` / `!defined('X') &&` unmittelbar vor `$end` (exklusiv)?
        $guard = static function (int $start, int $end) use ($text, $isName): bool {
            $parts = [];
            for ($m = $start; $m < $end; $m++) {
                $parts[] = $isName($m) ? 'NAME' : $text($m);
            }

            return in_array($parts, [
                ['defined', '(', 'NAME', ')', '||'],
                ['!', 'defined', '(', 'NAME', ')', '&&'],
            ], true);
        };
        $ifGuard = static function (int $start, int $end) use ($text, $isName): bool {
            $parts = [];
            for ($m = $start; $m < $end; $m++) {
                $parts[] = $isName($m) ? 'NAME' : $text($m);
            }

            return $parts === ['if', '(', '!', 'defined', '(', 'NAME', ')', ')'];
        };

        $close = self::matchingParen($tokens, $significant, $n + 1);
        $end = $significant[$close + 1] ?? null;
        if ($end === null || ($tokens[$end] !== ';' && !(is_array($tokens[$end]) && $tokens[$end][0] === T_CLOSE_TAG))) {
            return false; // `define(…) or …`, `define(…) && define(…)`, Teil eines Ausdrucks
        }
        $after = $close + 2;
        $start = $statementStart($n);
        if ($depth[$n] === 0) {
            if ($start === $n || $guard($start, $n)) {
                return true;
            }

            return $ifGuard($start, $n) && !in_array($text($after), ['else', 'elseif'], true);
        }
        // `if (!defined('X')) { define('X', …); }`: einzige Anweisung im Block, Block auf oberster Ebene, kein else.
        $open = $start - 1;
        if ($depth[$n] !== 1 || $start !== $n || $text($open) !== '{' || $text($after) !== '}' || $depth[$open] !== 0) {
            return false;
        }

        return $ifGuard($statementStart($open), $open) && !in_array($text($after + 1), ['else', 'elseif'], true);
    }

    /**
     * Namen einer `const`-Anweisung (`const A = 1, B = 2;`) ab Position `$n` des Schlüsselworts.
     *
     * @param array<int, mixed> $tokens
     * @param list<int>         $significant
     * @return list<string>
     */
    private static function constNames(array $tokens, array $significant, int $n): array
    {
        $names = [];
        $level = 0;
        $expectName = true;
        for ($m = $n + 1, $total = count($significant); $m < $total; $m++) {
            $token = $tokens[$significant[$m]];
            $text = is_array($token) ? $token[1] : $token;
            if ($expectName && is_array($token) && $token[0] === T_STRING) {
                $names[] = $token[1];
                $expectName = false;
            } elseif (in_array($text, ['(', '[', '{'], true)) {
                $level++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $level--;
            } elseif ($text === ',' && $level === 0) {
                $expectName = true;
            } elseif ($text === ';' && $level === 0) {
                break;
            }
        }

        return $names;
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
