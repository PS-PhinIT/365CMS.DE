<?php
/**
 * Minifizierte Fassungen der eigenen Admin-Stylesheets und -Skripte (Audit 4.3.6, PERF-15)
 *
 * Neben jeder Quelle aus {@see PATTERNS} liegt eine Datei `*.min.css` bzw. `*.min.js`; beide sind im Repository und im
 * Release-Paket. {@see cms_asset_url()} liefert die `.min`-Fassung aus, solange sie zur Quelle passt: Die erste Zeile
 * nennt die Prüfsumme der Quelle. Wer eine Quelle auf dem Server ändert, bekommt bis zum nächsten Erzeugen automatisch
 * wieder die Quelle ausgeliefert; mit CMS_DEBUG ebenfalls.
 *
 * Die Verfahren entfernen nur Kommentare und Leerraum. Zeilenumbrüche in Skripten bleiben, wo die automatische
 * Semikolon-Einfügung (ASI) von ihnen abhängen kann; Zeichenketten, Template-Literale und reguläre Ausdrücke bleiben
 * unverändert. Bezeichner werden nicht umbenannt.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

if (!defined('ABSPATH')) {
    exit;
}

final class AdminAssetMinifier
{
    /** Quellen relativ zu ASSETS_PATH; ES-Module gehören nicht dazu (ihre import-Pfade nennen die Quelldateien). */
    public const PATTERNS = [
        'css/admin*.css',
        'css/editor-ui.css',
        'js/admin*.js',
        'js/editor-*.js',
        'js/editor-blocks/*.js',
    ];

    private const HEADER_PREFIX = '/* 365CMS: minifiziert aus ';

    /** Schlüsselwörter, nach denen ein `/` einen regulären Ausdruck beginnt. */
    private const REGEX_KEYWORDS = ['return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await'];

    /** @var array<string, bool> Ergebnis der Prüfsummenprüfung je Datei (nur, wenn die Änderungszeit nicht reicht). */
    private static array $freshCache = [];

    /** Gehört der Pfad (relativ zu ASSETS_PATH) zu den minifizierten Quellen? */
    public static function covers(string $relativePath): bool
    {
        $path = ltrim(str_replace('\\', '/', $relativePath), '/');
        if (str_contains($path, '.min.') || preg_match('/\.(?:css|js)$/', $path) !== 1) {
            return false;
        }
        foreach (self::PATTERNS as $pattern) {
            if (fnmatch($pattern, $path, FNM_PATHNAME)) {
                return true;
            }
        }

        return false;
    }

    /** `css/admin.css` → `css/admin.min.css` */
    public static function minPath(string $relativePath): string
    {
        return (string) preg_replace('/\.(css|js)$/', '.min.$1', $relativePath);
    }

    /**
     * Pfad, der ausgeliefert wird: die `.min`-Fassung, wenn es eine passende gibt, sonst die Quelle.
     */
    public static function resolve(string $relativePath, string $assetsPath): string
    {
        if ((defined('CMS_DEBUG') && CMS_DEBUG) || (defined('CMS_ASSETS_MINIFIED') && !constant('CMS_ASSETS_MINIFIED'))) {
            return $relativePath;
        }
        if (!self::covers($relativePath)) {
            return $relativePath;
        }
        $base = rtrim($assetsPath, '/\\') . '/';
        $source = $base . ltrim($relativePath, '/');
        $minified = self::minPath($source);
        if (!is_file($minified) || !is_file($source)) {
            return $relativePath;
        }
        // Schneller Weg: .min nicht älter als die Quelle. Sonst (Checkout in anderer Reihenfolge, Quelle geändert)
        // entscheidet die Prüfsumme in der ersten Zeile.
        if ((int) @filemtime($minified) >= (int) @filemtime($source) || self::isFresh($source, $minified)) {
            return self::minPath($relativePath);
        }

        return $relativePath;
    }

    /** Passt die `.min`-Datei zur Quelle (Prüfsumme in der ersten Zeile)? */
    public static function isFresh(string $sourceFile, string $minFile): bool
    {
        $key = $sourceFile . '|' . (int) @filemtime($sourceFile) . '|' . (int) @filemtime($minFile);
        if (isset(self::$freshCache[$key])) {
            return self::$freshCache[$key];
        }
        $handle = @fopen($minFile, 'rb');
        $firstLine = $handle !== false ? (string) fgets($handle, 512) : '';
        if ($handle !== false) {
            fclose($handle);
        }
        $source = @file_get_contents($sourceFile);

        return self::$freshCache[$key] = is_string($source) && rtrim($firstLine, "\r\n") === self::header(basename($sourceFile), $source);
    }

    /** Erste Zeile der `.min`-Datei: Name und Prüfsumme der Quelle. */
    public static function header(string $fileName, string $source): string
    {
        return self::HEADER_PREFIX . $fileName . ', sha1 ' . substr(sha1($source), 0, 16) . ' */';
    }

    /** Inhalt der `.min`-Datei für eine Quelle. */
    public static function build(string $relativePath, string $source): string
    {
        $body = str_ends_with($relativePath, '.css') ? self::minifyCss($source) : self::minifyJs($source);

        return self::header(basename($relativePath), $source) . "\n" . $body . "\n";
    }

    /**
     * Alle Quellen unter $assetsPath (relativ, sortiert).
     *
     * @return list<string>
     */
    public static function sources(string $assetsPath): array
    {
        $base = rtrim($assetsPath, '/\\') . '/';
        $files = [];
        foreach (self::PATTERNS as $pattern) {
            foreach (glob($base . $pattern) ?: [] as $file) {
                $relative = substr($file, strlen($base));
                if (self::covers($relative)) {
                    $files[$relative] = true;
                }
            }
        }
        $list = array_keys($files);
        sort($list, SORT_STRING);

        return $list;
    }

    /**
     * Erzeugt alle `.min`-Dateien und die Icon-Teilmenge ({@see AdminIconSubset}) neu (Entwicklung, vor dem
     * Release-Schnitt; nach jeder Änderung an einer Quelle).
     *
     * @return array<string, array{source: int, minified: int}>
     */
    public static function writeAll(string $assetsPath): array
    {
        $base = rtrim($assetsPath, '/\\') . '/';
        $result = [];
        foreach (self::sources($assetsPath) as $relative) {
            $source = (string) file_get_contents($base . $relative);
            $minified = self::build($relative, $source);
            file_put_contents($base . self::minPath($relative), $minified);
            $result[$relative] = ['source' => strlen($source), 'minified' => strlen($minified)];
        }
        // Teilmenge der Icon-Klassen aus den Symbolnamen im Code (CMS/ = Elternverzeichnis von assets/).
        if (is_file($base . AdminIconSubset::FULL)) {
            $icons = AdminIconSubset::write(dirname($base), $base);
            $result[AdminIconSubset::SUBSET] = ['source' => $icons['full'], 'minified' => $icons['bytes']];
        }

        return $result;
    }

    /** CSS: Kommentare und überflüssigen Leerraum entfernen; Zeichenketten, url() und Escapes bleiben. */
    public static function minifyCss(string $css): string
    {
        $out = '';
        $length = strlen($css);
        $pendingSpace = false;
        $last = '';            // letztes ausgegebenes Zeichen mit Bedeutung für die Leerraum-Regeln
        $prelude = '';         // Text seit dem letzten { } ; auf der aktuellen Ebene
        $blocks = [];          // true = Block mit Deklarationen
        $afterPropertyColon = false;
        $sawColonInDeclaration = false;

        $emit = static function (string $text, string $lastChar) use (&$out, &$pendingSpace, &$last, &$prelude): void {
            if ($pendingSpace) {
                $first = $text[0];
                if ($out !== '' && !in_array($last, ['{', '}', ';', ',', ':'], true) && !in_array($first, ['{', '}', ';', ','], true)) {
                    $out .= ' ';
                    $prelude .= ' ';
                }
                $pendingSpace = false;
            }
            $out .= $text;
            $prelude .= $text;
            $last = $lastChar;
        };

        for ($i = 0; $i < $length; $i++) {
            $char = $css[$i];

            if ($char === '/' && ($css[$i + 1] ?? '') === '*') {
                $end = strpos($css, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
                $pendingSpace = true;
                continue;
            }
            if ($char === ' ' || $char === "\t" || $char === "\n" || $char === "\r" || $char === "\f") {
                $pendingSpace = true;
                continue;
            }
            if ($char === '"' || $char === "'") {
                $j = $i + 1;
                while ($j < $length && $css[$j] !== $char) {
                    $j += $css[$j] === '\\' ? 2 : 1;
                }
                $emit(substr($css, $i, $j - $i + 1), 'q');
                $i = $j;
                continue;
            }
            if ($char === '\\') {
                $emit(substr($css, $i, 2), 'e');
                $i++;
                continue;
            }
            if (($char === 'u' || $char === 'U') && strncasecmp(substr($css, $i, 4), 'url(', 4) === 0
                && ($i === 0 || preg_match('/[\w-]/', $css[$i - 1]) !== 1)) {
                $j = $i + 4;
                while ($j < $length && trim($css[$j]) === '') {
                    $j++;
                }
                if ($j < $length && $css[$j] !== '"' && $css[$j] !== "'") {
                    $close = strpos($css, ')', $j);
                    $close = $close === false ? $length - 1 : $close;
                    $emit('url(' . trim(substr($css, $j, $close - $j)) . ')', ')');
                    $i = $close;
                    continue;
                }
            }

            if ($char === '{') {
                $selector = ltrim($prelude);
                $blocks[] = preg_match('/^@(?:media|supports|container|layer|document|scope|starting-style|keyframes|-webkit-keyframes)\b/i', $selector) !== 1;
                $pendingSpace = false;
                $out = rtrim($out);
                $emit('{', '{');
                $prelude = '';
                $sawColonInDeclaration = false;
                continue;
            }
            if ($char === '}') {
                $pendingSpace = false;
                if (str_ends_with($out, ';') && !str_ends_with($out, '\\;')) {
                    $out = substr($out, 0, -1);
                }
                array_pop($blocks);
                $emit('}', '}');
                $prelude = '';
                $sawColonInDeclaration = false;
                continue;
            }
            if ($char === ';') {
                $pendingSpace = false;
                $emit(';', ';');
                $prelude = '';
                $sawColonInDeclaration = false;
                continue;
            }
            if ($char === ':' && $blocks !== [] && end($blocks) === true && !$sawColonInDeclaration) {
                // Doppelpunkt nach dem Eigenschaftsnamen: Leerraum danach entfällt (Selektoren in verschachtelten
                // Regeln haben nach ihrem Doppelpunkt nie Leerraum, davor bleibt er erhalten).
                $sawColonInDeclaration = true;
                $emit(':', ':');
                continue;
            }
            $emit($char, $char);
        }

        return trim($out);
    }

    /**
     * JavaScript (klassische Skripte): Kommentare und Leerraum entfernen. Ein Zeilenumbruch bleibt, außer die Zeile endet
     * mit `{ ( [ , ;` oder die nächste beginnt mit `} ) ]` – dort ändert das Zusammenziehen die ASI nicht.
     */
    public static function minifyJs(string $js): string
    {
        $out = '';
        $length = strlen($js);
        $pendingSpace = false;
        $pendingNewline = false;
        $lastKind = '';        // '', 'word', 'punct', 'value'
        $lastWord = '';
        $lastPunct = '';
        $templateStack = [];   // Klammertiefe je offenem ${ … }

        $isWord = static fn (string $c): bool => $c !== '' && (ctype_alnum($c) || $c === '_' || $c === '$' || $c === '\\' || ord($c) >= 0x80);

        $separate = static function (string $next) use (&$out, &$pendingSpace, &$pendingNewline, $isWord): void {
            if ($out === '') {
                $pendingSpace = $pendingNewline = false;

                return;
            }
            $prev = $out[strlen($out) - 1];
            if ($pendingNewline) {
                if (!in_array($prev, ['{', '(', '[', ',', ';'], true) && !in_array($next, ['}', ')', ']'], true)) {
                    $out .= "\n";
                }
            } elseif ($pendingSpace) {
                $pair = $prev . $next;
                if (($isWord($prev) && $isWord($next))
                    || in_array($pair, ['++', '--', '+-', '-+', '//', '/*', '*/', '<!', '->', '?.', '..', '=>', '=='], true)
                    || (ctype_digit($prev) && $next === '.')) {
                    $out .= ' ';
                }
            }
            $pendingSpace = $pendingNewline = false;
        };

        $regexAllowed = static function () use (&$lastKind, &$lastWord, &$lastPunct): bool {
            if ($lastKind === '') {
                return true;
            }
            if ($lastKind === 'value') {
                return false;
            }
            if ($lastKind === 'word') {
                return in_array($lastWord, self::REGEX_KEYWORDS, true);
            }

            return !in_array($lastPunct, [')', ']'], true);
        };

        // Template-Literal ab Position $i (nach ` oder nach dem } eines ${…}) bis ` oder ${ kopieren.
        $copyTemplate = static function (int $i) use ($js, $length, &$out, &$templateStack): int {
            $j = $i;
            while ($j < $length) {
                $c = $js[$j];
                if ($c === '\\') {
                    $j += 2;
                    continue;
                }
                if ($c === '`') {
                    $out .= substr($js, $i, $j - $i + 1);

                    return $j;
                }
                if ($c === '$' && ($js[$j + 1] ?? '') === '{') {
                    $out .= substr($js, $i, $j - $i + 2);
                    $templateStack[] = 0;

                    return $j + 1;
                }
                $j++;
            }
            $out .= substr($js, $i);

            return $length;
        };

        for ($i = 0; $i < $length; $i++) {
            $char = $js[$i];
            $next = $js[$i + 1] ?? '';

            if ($char === "\n" || $char === "\r") {
                $pendingNewline = true;
                continue;
            }
            if ($char === ' ' || $char === "\t" || $char === "\f" || $char === "\v") {
                $pendingSpace = true;
                continue;
            }
            if ($char === '/' && $next === '/') {
                $end = strpos($js, "\n", $i);
                $i = $end === false ? $length : $end - 1;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $end = strpos($js, '*/', $i + 2);
                $comment = $end === false ? substr($js, $i) : substr($js, $i, $end + 2 - $i);
                if (str_contains($comment, "\n") || str_contains($comment, "\r")) {
                    $pendingNewline = true;
                } else {
                    $pendingSpace = true;
                }
                $i = $end === false ? $length : $end + 1;
                continue;
            }

            $separate($char);

            if ($char === '"' || $char === "'") {
                $j = $i + 1;
                while ($j < $length && $js[$j] !== $char) {
                    $j += $js[$j] === '\\' ? 2 : 1;
                }
                $out .= substr($js, $i, $j - $i + 1);
                $i = $j;
                $lastKind = 'value';
                continue;
            }
            if ($char === '`') {
                $out .= '`';
                $i = $copyTemplate($i + 1);
                $lastKind = ($templateStack !== [] && str_ends_with($out, '${')) ? 'punct' : 'value';
                $lastPunct = '{';
                continue;
            }
            if ($char === '/' && $regexAllowed()) {
                $j = $i + 1;
                $inClass = false;
                while ($j < $length) {
                    $c = $js[$j];
                    if ($c === '\\') {
                        $j += 2;
                        continue;
                    }
                    if ($c === '[') {
                        $inClass = true;
                    } elseif ($c === ']') {
                        $inClass = false;
                    } elseif ($c === '/' && !$inClass) {
                        break;
                    } elseif ($c === "\n") {
                        break;
                    }
                    $j++;
                }
                $j++;
                while ($j < $length && ctype_alpha($js[$j])) {
                    $j++;
                }
                $out .= substr($js, $i, $j - $i);
                $i = $j - 1;
                $lastKind = 'value';
                continue;
            }
            if ($isWord($char) || ($char === '.' && ctype_digit($next))) {
                $j = $i + 1;
                while ($j < $length && ($isWord($js[$j]) || ($js[$j] === '.' && ctype_digit($char)))) {
                    $j++;
                }
                $word = substr($js, $i, $j - $i);
                $out .= $word;
                $i = $j - 1;
                $lastKind = 'word';
                $lastWord = $word;
                continue;
            }
            if ($char === '{' && $templateStack !== []) {
                $templateStack[count($templateStack) - 1]++;
            }
            if ($char === '}' && $templateStack !== []) {
                if ($templateStack[count($templateStack) - 1] === 0) {
                    array_pop($templateStack);
                    $out .= '}';
                    $i = $copyTemplate($i + 1);
                    $lastKind = ($templateStack !== [] && str_ends_with($out, '${')) ? 'punct' : 'value';
                    $lastPunct = '{';
                    continue;
                }
                $templateStack[count($templateStack) - 1]--;
            }
            $out .= $char;
            $lastKind = 'punct';
            $lastPunct = $char;
        }

        return trim($out);
    }
}
