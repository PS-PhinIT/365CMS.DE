<?php
/**
 * Teilmenge der Tabler-Icon-Klassen für den Admin (Audit 4.3.6, PERF-15)
 *
 * `tabler-icons.min.css` beschreibt über 7.000 Symbole (331 KB). Der Admin nutzt davon einige hundert. Neben der
 * vollständigen Datei liegt deshalb `tabler-icons.admin.css` mit den Grundregeln (`.ti`), den Schrift-Teilen
 * (`@font-face`) der genutzten Symbole und je einer Regel für jedes Symbol, das der Code statisch nennt: als
 * Klasse `ti-<name>` oder als Zeichenkette `'<name>'` (Symbolnamen in Menü- und Kachel-Arrays).
 *
 * Die vollständige Datei kommt
 *  - auf Seiten mit Symbolauswahl (Seitenleisten-Editor, Formular-Baukasten) und auf Plugin-Seiten
 *    (`$pageAssets['icons_full']` bzw. {@see requireFull()}),
 *  - wenn die Seitenleiste oder die Kacheln ein Symbol außerhalb der Teilmenge zeigen ({@see fullLinkTag()}),
 *  - im Browser, sobald ein Symbol ohne Glyphe erscheint (`js/admin-icons.js`, Rückfall für Plugins und Daten),
 *  - mit `CMS_DEBUG`, mit `CMS_ASSETS_MINIFIED = false` und solange die Teilmenge nicht zur vollständigen Datei passt
 *    (erste Zeile: Prüfsumme der vollständigen Datei, z. B. nach einem Update der Icon-Bibliothek).
 *
 * Erzeugt wird die Teilmenge mit {@see write()} (zusammen mit {@see AdminAssetMinifier::writeAll()}).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

if (!defined('ABSPATH')) {
    exit;
}

final class AdminIconSubset
{
    /** Vollständige Icon-Klassen (relativ zu ASSETS_PATH). */
    public const FULL = 'tabler-icons/tabler-icons.min.css';

    /** Teilmenge für den Admin (relativ zu ASSETS_PATH). */
    public const SUBSET = 'tabler-icons/tabler-icons.admin.css';

    /** Symbole, die immer enthalten sind (Rückfall-Symbol für Plugin-Menüs ohne eigenes Symbol). */
    public const ALWAYS = [AdminNavigationService::DEFAULT_PLUGIN_ICON];

    private const HEADER_PREFIX = '/* 365CMS: Teilmenge aus tabler-icons.min.css, sha1 ';

    /** Verzeichnisse, die beim Suchen nach Symbolnamen übersprungen werden (Fremdcode, Laufzeitdaten). */
    private const SKIP_DIRS = ['vendor', 'node_modules', 'tabler-icons', 'tabler', 'editorjs', 'uploads', 'cache', 'logs', 'backups', 'lang'];

    private static bool $fullRequired = false;
    private static bool $fullEmitted = false;

    /** @var array<string, array<string, true>> Symbolnamen der Teilmenge je Datei-Stand. */
    private static array $namesCache = [];

    /** @var array<string, bool> */
    private static array $freshCache = [];

    /** Die aktuelle Seite braucht die vollständige Datei (Plugin-Seiten, Symbolauswahl). Vor dem Kopf aufrufen. */
    public static function requireFull(): void
    {
        self::$fullRequired = true;
    }

    /** Nur für Tests: Zustand der Anfrage zurücksetzen. */
    public static function reset(): void
    {
        self::$fullRequired = false;
        self::$fullEmitted = false;
    }

    /**
     * Stylesheet für den Kopf der Admin-Seite (relativ zu ASSETS_PATH).
     *
     * @param bool $full Seite verlangt die vollständige Datei (`$pageAssets['icons_full']`).
     */
    public static function stylesheet(bool $full, string $assetsPath): string
    {
        if ($full || self::$fullRequired || !self::usable($assetsPath)) {
            self::$fullEmitted = true;

            return self::FULL;
        }

        return self::SUBSET;
    }

    /**
     * Tags für den `<head>` der Admin-Seite: Stylesheet der Teilmenge mit der Adresse der vollständigen Datei
     * (`data-cms-icons-full`) und das Rückfall-Skript `js/admin-icons.js`, oder nur die vollständige Datei.
     */
    public static function headTags(bool $full, string $assetsPath): string
    {
        $stylesheet = self::stylesheet($full, $assetsPath);
        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        if ($stylesheet === self::FULL) {
            return '<link rel="stylesheet" href="' . $esc(cms_asset_url(self::FULL)) . '">';
        }

        return '<link rel="stylesheet" href="' . $esc(cms_asset_url(self::SUBSET)) . '" data-cms-icons-full="' . $esc(cms_asset_url(self::FULL)) . '">'
            . "\n    " . '<script src="' . $esc(cms_asset_url('js/admin-icons.js')) . '" defer></script>';
    }

    /** Liefert der Kopf (bisher) die vollständige Datei? */
    public static function fullDelivered(): bool
    {
        return self::$fullEmitted;
    }

    /** Ist das Symbol ohne die vollständige Datei darstellbar? */
    public static function covers(string $name, string $assetsPath): bool
    {
        if (self::$fullEmitted) {
            return true;
        }

        return isset(self::subsetNames($assetsPath)[$name]);
    }

    /**
     * `<link>` auf die vollständige Datei, wenn eines der Symbole nicht in der Teilmenge liegt; höchstens einmal je
     * Anfrage. Im `<body>` ausgegeben, steht das Stylesheet vor dem Symbol und blockiert dessen Darstellung bis zum Laden.
     *
     * @param list<string> $names
     */
    public static function fullLinkTag(array $names, string $assetsPath): string
    {
        if (self::$fullEmitted) {
            return '';
        }
        foreach ($names as $name) {
            if (!self::covers((string) $name, $assetsPath)) {
                self::$fullEmitted = true;
                $url = function_exists('cms_asset_url') ? cms_asset_url(self::FULL) : self::FULL;

                return '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" data-cms-icons-full-loaded>';
            }
        }

        return '';
    }

    /** Teilmenge vorhanden, eingeschaltet und auf dem Stand der vollständigen Datei? */
    public static function usable(string $assetsPath): bool
    {
        if ((defined('CMS_DEBUG') && CMS_DEBUG) || (defined('CMS_ASSETS_MINIFIED') && !constant('CMS_ASSETS_MINIFIED'))) {
            return false;
        }
        $base = rtrim($assetsPath, '/\\') . '/';
        $full = $base . self::FULL;
        $subset = $base . self::SUBSET;
        if (!is_file($full) || !is_file($subset)) {
            return false;
        }
        // Schneller Weg wie bei AdminAssetMinifier::resolve(): Teilmenge nicht älter als die vollständige Datei. Sonst
        // (Update der Bibliothek, Checkout in anderer Reihenfolge) entscheidet die Prüfsumme in der ersten Zeile.
        $fullTime = (int) @filemtime($full);
        $subsetTime = (int) @filemtime($subset);
        if ($subsetTime >= $fullTime) {
            return true;
        }
        $key = $full . '|' . $fullTime . '|' . $subsetTime;
        if (isset(self::$freshCache[$key])) {
            return self::$freshCache[$key];
        }
        $handle = @fopen($subset, 'rb');
        $firstLine = $handle !== false ? rtrim((string) fgets($handle, 512), "\r\n") : '';
        if ($handle !== false) {
            fclose($handle);
        }
        $fullCss = @file_get_contents($full);

        return self::$freshCache[$key] = is_string($fullCss) && $firstLine === self::header($fullCss);
    }

    /** Erste Zeile der Teilmenge: Prüfsumme der vollständigen Datei. */
    public static function header(string $fullCss): string
    {
        return self::HEADER_PREFIX . substr(sha1($fullCss), 0, 16) . ' */';
    }

    /**
     * Symbolname => Codepunkt aus der vollständigen Datei.
     *
     * @return array<string, int>
     */
    public static function iconCodepoints(string $fullCss): array
    {
        preg_match_all('/\.ti-([a-z0-9-]+):before\{content:"\\\\([0-9a-f]+)"\}/i', $fullCss, $matches, PREG_SET_ORDER);
        $icons = [];
        foreach ($matches as $match) {
            $icons[$match[1]] = (int) hexdec($match[2]);
        }

        return $icons;
    }

    /**
     * Symbolnamen, die der Code unter $cmsRoot statisch nennt (sortiert).
     *
     * @param array<string, int> $known Symbolnamen der vollständigen Datei
     * @return list<string>
     */
    public static function usedNames(string $cmsRoot, array $known): array
    {
        $found = array_fill_keys(self::ALWAYS, true);
        $root = rtrim($cmsRoot, '/\\');
        $directories = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
        $filter = new \RecursiveCallbackFilterIterator($directories, static function (\SplFileInfo $file): bool {
            $name = $file->getFilename();
            if ($file->isDir()) {
                return !in_array($name, self::SKIP_DIRS, true);
            }

            return preg_match('/\.(?:php|js|css)$/', $name) === 1 && !str_contains($name, '.min.');
        });
        foreach (new \RecursiveIteratorIterator($filter) as $file) {
            $source = (string) @file_get_contents($file->getPathname());
            // Klassen: ti-<name> (auch in CSS-Selektoren und zusammengesetzten Klassenlisten).
            preg_match_all('/(?<![A-Za-z0-9_-])ti-([a-z0-9]+(?:-[a-z0-9]+)*)/', $source, $classes);
            foreach ($classes[1] as $name) {
                if (isset($known[$name])) {
                    $found[$name] = true;
                }
            }
            if (str_ends_with($file->getFilename(), '.css')) {
                continue;
            }
            // Zeichenketten: 'icon' => 'dashboard', ['name' => 'plug'], { icon: 'eye' } …
            preg_match_all('/[\'"]([a-z0-9]+(?:-[a-z0-9]+)*)[\'"]/', $source, $strings);
            foreach ($strings[1] as $name) {
                if (isset($known[$name])) {
                    $found[$name] = true;
                }
            }
        }
        $names = array_keys(array_intersect_key($found, $known));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Inhalt der Teilmenge: Grundregeln, Schrift-Teile mit mindestens einem genutzten Codepunkt, Symbolregeln.
     *
     * @param list<string> $names
     */
    public static function build(string $fullCss, array $names): string
    {
        $codepoints = self::iconCodepoints($fullCss);
        $wanted = array_flip($names);
        $used = [];
        foreach ($names as $name) {
            if (isset($codepoints[$name])) {
                $used[] = $codepoints[$name];
            }
        }

        $out = '';
        // Lizenzhinweis der Bibliothek (MIT) bleibt erhalten.
        if (preg_match('/^\s*(\/\*!.*?\*\/)/s', $fullCss, $license) === 1) {
            $out .= $license[1] . "\n";
        }
        preg_match_all('/@font-face\{[^}]*\}/', $fullCss, $faces);
        foreach ($faces[0] as $face) {
            if (preg_match('/unicode-range:([^;}]+)/', $face, $range) !== 1 || self::rangeHits($range[1], $used)) {
                $out .= $face;
            }
        }
        if (preg_match('/\.ti\{[^}]*\}/', $fullCss, $base) === 1) {
            $out .= $base[0];
        }
        // Weitere Grundregeln außer Schrift und Symbolen (z. B. Animationen künftiger Versionen) unverändert übernehmen.
        $rest = (string) preg_replace(['/\/\*.*?\*\//s', '/@font-face\{[^}]*\}/', '/\.ti\{[^}]*\}/', '/\.ti-[a-z0-9-]+:before\{content:"[^"]*"\}/'], '', $fullCss);
        $out .= trim($rest);
        preg_match_all('/\.ti-([a-z0-9-]+):before\{content:"[^"]*"\}/', $fullCss, $rules, PREG_SET_ORDER);
        foreach ($rules as $rule) {
            if (isset($wanted[$rule[1]])) {
                $out .= $rule[0];
            }
        }

        return self::header($fullCss) . "\n" . $out . "\n";
    }

    /**
     * Teilmenge aus dem Code unter $cmsRoot neu erzeugen.
     *
     * @return array{names: int, bytes: int, full: int}
     */
    public static function write(string $cmsRoot, string $assetsPath): array
    {
        $base = rtrim($assetsPath, '/\\') . '/';
        $fullCss = (string) file_get_contents($base . self::FULL);
        $names = self::usedNames($cmsRoot, self::iconCodepoints($fullCss));
        $css = self::build($fullCss, $names);
        file_put_contents($base . self::SUBSET, $css);

        return ['names' => count($names), 'bytes' => strlen($css), 'full' => strlen($fullCss)];
    }

    /**
     * Symbolnamen in der ausgelieferten Teilmenge.
     *
     * @return array<string, true>
     */
    private static function subsetNames(string $assetsPath): array
    {
        $file = rtrim($assetsPath, '/\\') . '/' . self::SUBSET;
        $key = $file . '|' . (int) @filemtime($file);
        if (!isset(self::$namesCache[$key])) {
            preg_match_all('/\.ti-([a-z0-9-]+):before\{/', (string) @file_get_contents($file), $matches);
            self::$namesCache[$key] = array_fill_keys($matches[1], true);
        }

        return self::$namesCache[$key];
    }

    /** Liegt einer der Codepunkte in einer `unicode-range`-Angabe (`U+20,U+EA03,U+EA05-EA06`)? */
    private static function rangeHits(string $range, array $codepoints): bool
    {
        foreach (explode(',', $range) as $part) {
            if (preg_match('/^\s*U\+([0-9A-F?]+)(?:-([0-9A-F]+))?\s*$/i', $part, $bounds) !== 1) {
                return true; // unbekannte Schreibweise: Schrift-Teil behalten
            }
            if (str_contains($bounds[1], '?')) {
                $low = (int) hexdec(str_replace('?', '0', $bounds[1]));
                $high = (int) hexdec(str_replace('?', 'F', $bounds[1]));
            } else {
                $low = (int) hexdec($bounds[1]);
                $high = isset($bounds[2]) && $bounds[2] !== '' ? (int) hexdec($bounds[2]) : $low;
            }
            foreach ($codepoints as $codepoint) {
                if ($codepoint >= $low && $codepoint <= $high) {
                    return true;
                }
            }
        }

        return false;
    }
}
