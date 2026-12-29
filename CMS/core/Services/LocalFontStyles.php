<?php
declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Lokale Schriften im Kopf der Website (seit 4.4.0 zusammen in einem `<style>`-Block statt einer CSS-Datei je Familie, V44-08).
 *
 * Schnitte und Zeichensätze lassen sich im Font Manager einschränken (`font_weights`, `font_subsets`, leer = alle).
 */
final class LocalFontStyles
{
    public const WEIGHTS = ['100', '200', '300', '400', '500', '600', '700', '800', '900'];
    public const SUBSETS = ['latin' => 'Latein', 'latin-ext' => 'Latein erweitert (z. B. Polnisch, Türkisch, Tschechisch)'];

    /**
     * Preload- und Style-Angaben für die gewünschten Schriften.
     *
     * @param list<string> $slugs
     */
    public static function render(array $slugs, string $nonceAttribute): string
    {
        $slugs = self::cleanSlugs($slugs);
        $options = OptionStore::getInstance()->getMany(['font_heading', 'font_body', 'font_weights', 'font_subsets']);
        if ($slugs === []) {
            $slugs = self::cleanSlugs([(string) ($options['font_heading'] ?? ''), (string) ($options['font_body'] ?? '')]);
        }
        if ($slugs === []) {
            return '';
        }
        $weights = self::choice((string) ($options['font_weights'] ?? ''), self::WEIGHTS);
        $subsets = self::choice((string) ($options['font_subsets'] ?? ''), array_keys(self::SUBSETS));

        $db = Database::instance();
        $rows = $db->get_results(
            "SELECT slug, css_path, file_path FROM {$db->getPrefix()}custom_fonts WHERE slug IN (" . implode(',', array_fill(0, count($slugs), '?')) . ") AND css_path IS NOT NULL AND css_path != ''",
            $slugs
        ) ?: [];
        $fonts = [];
        foreach ($rows as $row) {
            $fonts[(string) $row->slug] = [ltrim(str_replace('\\', '/', (string) $row->css_path), '/'), ltrim(str_replace('\\', '/', (string) $row->file_path), '/')];
        }

        $preload = '';
        $css = '';
        foreach ($slugs as $slug) {
            [$cssPath, $filePath] = $fonts[$slug] ?? ['', ''];
            if (!self::isManagedPath($cssPath, 'css') || !is_file(ABSPATH . $cssPath)) {
                continue;
            }
            $base = self::url('uploads/fonts/');
            $family = self::select((string) file_get_contents(ABSPATH . $cssPath), $weights, $subsets, $base);
            $css .= $family;
            // Primärschnitt (latin, normal, 400) vorladen, solange die Auswahl ihn enthält.
            if (self::isManagedPath($filePath, 'woff2') && is_file(ABSPATH . $filePath) && str_contains($family, basename($filePath))) {
                $preload .= '<link rel="preload" href="' . htmlspecialchars(self::url($filePath), ENT_QUOTES, 'UTF-8') . '" as="font" type="font/woff2" crossorigin>' . "\n";
            }
        }

        return $preload . ($css !== '' ? '<style id="cms-local-fonts" ' . $nonceAttribute . '>' . $css . '</style>' . "\n" : '');
    }

    /**
     * `@font-face`-Blöcke einer Familie nach Schnitt und Zeichensatz auswählen und die Dateipfade vervollständigen. Bliebe nichts
     * übrig, gilt die Auswahl für diese Familie nicht.
     *
     * @param list<string> $weights leer = alle
     * @param list<string> $subsets leer = alle
     */
    public static function select(string $css, array $weights, array $subsets, string $baseUrl): string
    {
        if (str_contains($css, '</') || preg_match_all('~(?:/\*\s*([a-z0-9 -]{1,40}?)\s*\*/\s*)?@font-face\s*\{([^{}]*)\}~i', $css, $matches, PREG_SET_ORDER) < 1) {
            return '';
        }
        $all = '';
        $chosen = '';
        foreach ($matches as $match) {
            $body = (string) preg_replace_callback(
                '~url\(\s*(["\']?)([^"\')]+)\1\s*\)~i',
                static fn (array $url): string => 'url("' . (preg_match('~^(?:[a-z][a-z0-9+.-]*:|/)~i', $url[2]) === 1 ? $url[2] : $baseUrl . $url[2]) . '")',
                $match[2]
            );
            $block = '@font-face{' . trim((string) preg_replace('/\s+/', ' ', $body)) . '}';
            $all .= $block;
            $subset = strtolower(trim($match[1]));
            if (($subsets === [] || $subset === '' || !isset(self::SUBSETS[$subset]) || in_array($subset, $subsets, true)) && self::hasWeight($match[2], $weights)) {
                $chosen .= $block;
            }
        }

        return $chosen !== '' ? $chosen : $all;
    }

    /** @param list<string> $weights */
    private static function hasWeight(string $body, array $weights): bool
    {
        if ($weights === []) {
            return true;
        }
        $value = preg_match('~font-weight\s*:\s*([^;]+)~i', $body, $match) === 1 ? strtr(strtolower(trim($match[1])), ['normal' => '400', 'bold' => '700']) : '400';
        if (preg_match('~^(\d+)(?:\s+(\d+))?$~', $value, $range) !== 1) {
            return true;
        }
        foreach ($weights as $weight) {
            if ((int) $weight >= (int) $range[1] && (int) $weight <= (int) ($range[2] ?? $range[1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gespeicherte Auswahl (Komma-Liste) auf erlaubte Werte begrenzen; vollständig oder leer = keine Einschränkung.
     *
     * @param list<string> $allowed
     * @return list<string>
     */
    public static function choice(string $stored, array $allowed): array
    {
        $values = array_values(array_intersect(array_map('strval', $allowed), array_map('trim', explode(',', $stored))));

        return count($values) === count($allowed) ? [] : $values;
    }

    /**
     * @param list<mixed> $slugs
     * @return list<string>
     */
    private static function cleanSlugs(array $slugs): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (mixed $slug): string => (string) preg_replace('/[^a-z0-9_-]/i', '', (string) $slug), $slugs))));
    }

    /** Nur Dateien direkt unter uploads/fonts/ – Werte aus der Datenbank nie ungeprüft als Pfad verwenden. */
    private static function isManagedPath(string $path, string $extension): bool
    {
        return preg_match('#^uploads/fonts/[A-Za-z0-9._-]+\.' . $extension . '$#D', $path) === 1 && !str_contains($path, '..');
    }

    private static function url(string $path): string
    {
        return function_exists('cms_runtime_base_url') ? cms_runtime_base_url($path) : rtrim((string) SITE_URL, '/') . '/' . $path;
    }
}
