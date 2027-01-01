<?php
/**
 * Farben des Newsletters: Akzentfarbe (Einstellung, sonst Theme) und Grundfarben aus dem aktiven Theme, geprüft auf Lesbarkeit.
 *
 * Text und Links erreichen auf ihrer Fläche mindestens 4,5:1 (WCAG 1.4.3). Reicht eine Farbe nicht, wird sie schrittweise
 * abgedunkelt oder aufgehellt; der Farbton bleibt.
 *
 * @package CMS\Services\Newsletter
 */

declare(strict_types=1);

namespace CMS\Services\Newsletter;

use CMS\Services\ThemeCustomizer;

if (!defined('ABSPATH')) {
    exit;
}

final class NewsletterColors
{
    /** Ohne Farbe in Einstellungen und Theme. */
    public const FALLBACK_ACCENT = '#1f5f8b';
    /** Dunkle Kopffläche des Layouts „Kontrast“ und Fläche dunkler Mails. */
    public const BAND = '#15171a';
    public const DARK_SURFACE = '#1d1f22';

    /** Farbfelder gängiger Themes: eigene Bezeichnung => mögliche Schlüssel im Bereich `colors`. */
    private const THEME_KEYS = [
        'accent' => ['accent_color', 'primary_color', 'accent', 'primary'],
        'ground' => ['ground_color', 'background_color', 'background', 'bg_color'],
        'surface' => ['surface_color', 'card_background', 'surface'],
        'tint' => ['surface_tint_color'],
        'ink' => ['ink_color', 'text_color', 'text'],
        'muted' => ['ink_muted_color', 'muted_color'],
        'rule' => ['rule_color', 'border_color'],
    ];
    private const NEUTRAL = ['accent' => '', 'ground' => '#f6f6f4', 'surface' => '#ffffff', 'tint' => '#efefec', 'ink' => '#1a1b1e', 'muted' => '#5c5f66', 'rule' => '#dcdcd7'];

    /** `#rgb` oder `#rrggbb` als `#rrggbb` in Kleinbuchstaben, sonst ''. */
    public static function hex(mixed $value): string
    {
        $hex = is_string($value) ? strtolower(ltrim(trim($value), '#')) : '';
        if (preg_match('/^[0-9a-f]{3}$/', $hex) === 1) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        return preg_match('/^[0-9a-f]{6}$/', $hex) === 1 ? '#' . $hex : '';
    }

    public static function luminance(string $hex): float
    {
        $sum = 0.0;
        foreach ([1 => 0.2126, 3 => 0.7152, 5 => 0.0722] as $offset => $weight) {
            $channel = hexdec(substr($hex, $offset, 2)) / 255;
            $sum += $weight * ($channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4);
        }

        return $sum;
    }

    public static function contrast(string $a, string $b): float
    {
        $one = self::luminance($a);
        $two = self::luminance($b);

        return (max($one, $two) + 0.05) / (min($one, $two) + 0.05);
    }

    /**
     * Farbe, die auf allen Flächen lesbar ist: auf hellem Grund abgedunkelt, auf dunklem aufgehellt.
     *
     * @param list<string> $backgrounds
     */
    public static function readable(string $color, array $backgrounds, float $minimum = 4.5): string
    {
        $target = array_sum(array_map(self::luminance(...), $backgrounds)) / max(1, count($backgrounds)) > 0.18 ? 0 : 255;
        for ($step = 0; $step <= 20; $step++) {
            $mixed = self::mix($color, $target, $step / 20);
            if (array_all($backgrounds, static fn (string $background): bool => self::contrast($mixed, $background) >= $minimum)) {
                return $mixed;
            }
        }

        return $target === 0 ? '#000000' : '#ffffff';
    }

    /**
     * Gefüllte Fläche (Knopf) und die Schrift darauf. Mittlere Töne werden für weiße Schrift abgedunkelt, helle behalten ihre
     * Farbe und bekommen schwarze Schrift.
     *
     * @return array{0: string, 1: string} Fläche, Schrift
     */
    public static function fill(string $color): array
    {
        return self::luminance($color) < 0.42 ? [self::readable($color, ['#ffffff']), '#ffffff'] : [$color, '#000000'];
    }

    /**
     * Rand einer gefüllten Fläche: Hebt sie sich selbst mit 3:1 ab, ihre eigene Farbe, sonst eine dunklere bzw. hellere Stufe
     * (WCAG 1.4.11). Ohne ihn verschwände ein weißer Knopf auf weißem Grund.
     *
     * @param list<string> $backgrounds
     */
    public static function edge(string $fill, array $backgrounds): string
    {
        return self::readable($fill, $backgrounds, 3.0);
    }

    /** Akzentfarbe: Einstellung, sonst die des Themes. */
    public static function accent(): string
    {
        return self::hex(NewsletterSettings::get('accent_color')) ?: (self::palette()['accent'] ?: self::FALLBACK_ACCENT);
    }

    /**
     * Grundfarben des aktiven Themes (Customizer bzw. theme.json), was fehlt aus einer neutralen Reihe.
     *
     * @return array{accent: string, ground: string, surface: string, tint: string, ink: string, muted: string, rule: string, dark: bool}
     */
    public static function palette(): array
    {
        $palette = self::NEUTRAL;
        try {
            $colors = ThemeCustomizer::instance()->getCategory('colors');
        } catch (\Throwable) {
            $colors = [];
        }
        foreach (self::THEME_KEYS as $name => $keys) {
            foreach ($keys as $key) {
                $value = self::hex($colors[$key] ?? '');
                if ($value !== '') {
                    $palette[$name] = $value;
                    break;
                }
            }
        }

        return $palette + ['dark' => self::luminance($palette['surface']) < 0.18];
    }

    /**
     * Farben einer Mail: Flächen und Text für hell und dunkel. Ist das Theme dunkel, bleibt die Mail trotzdem hell; dunkle
     * Postfächer bekommen die dunkle Reihe.
     *
     * @return array<string, string>
     */
    public static function mail(string $accent): array
    {
        $theme = self::palette();
        $base = self::luminance($theme['ground']) > 0.4 && self::luminance($theme['surface']) > 0.4 ? $theme : self::NEUTRAL;
        $surfaces = [$base['ground'], $base['surface'], $base['tint']];
        [$fill, $onFill] = self::fill($accent);

        return [
            'ground' => $base['ground'],
            'surface' => $base['surface'],
            'tint' => $base['tint'],
            'ink' => self::readable($base['ink'], $surfaces, 7.0),
            'muted' => self::readable($base['muted'], $surfaces),
            'rule' => $base['rule'],
            'link' => self::readable($accent, $surfaces),
            'fill' => $fill,
            'on_fill' => $onFill,
            'band' => self::BAND,
            'band_accent' => self::readable($accent, [self::BAND, self::DARK_SURFACE]),
            'dark_ground' => '#121315',
            'dark_surface' => self::DARK_SURFACE,
            'dark_ink' => '#ecebe8',
            'dark_muted' => '#b3b2ad',
            'dark_rule' => '#3b3d41',
            'dark_link' => self::readable($accent, [self::DARK_SURFACE, '#121315', '#26282c']),
        ];
    }

    /**
     * Regeln für die öffentlichen Seiten: nur die Akzentfarbe in geprüften Abstufungen. Grund, Text und Linien kommen in
     * `newsletter-public.css` aus den Variablen des Themes.
     */
    public static function css(string $accent): string
    {
        $theme = self::palette();
        $light = $theme['dark'] ? ['#ffffff'] : [$theme['ground'], $theme['surface'], $theme['tint']];
        $dark = $theme['dark'] ? [$theme['ground'], $theme['surface'], $theme['tint']] : [self::DARK_SURFACE, '#26282c'];
        $darkText = self::readable($accent, $dark);
        $lightText = $theme['dark'] ? $darkText : self::readable($accent, $light);
        [$fill, $onFill] = self::fill($theme['dark'] ? $darkText : $accent);
        [$darkFill, $onDarkFill] = self::fill($darkText);
        $band = self::readable($accent, [self::BAND]);
        $vars = [
            'text' => $lightText, 'text-dark' => $darkText, 'fill' => $fill, 'on-fill' => $onFill, 'fill-dark' => $darkFill, 'on-fill-dark' => $onDarkFill,
            'edge' => self::edge($fill, $theme['dark'] ? $dark : $light), 'edge-dark' => self::edge($darkFill, $dark),
            'band' => $band, 'on-band' => self::contrast($band, '#000000') >= 4.5 ? '#000000' : '#ffffff',
        ];
        $css = '';
        foreach ($vars as $name => $value) {
            $css .= '--nl-accent-' . $name . ':' . $value . ';';
        }

        return ':root{' . $css . '}';
    }

    private static function mix(string $color, int $target, float $share): string
    {
        $mixed = '#';
        foreach ([1, 3, 5] as $offset) {
            $channel = hexdec(substr($color, $offset, 2));
            $mixed .= sprintf('%02x', (int) round($channel + ($target - $channel) * $share));
        }

        return $mixed;
    }
}
