<?php
/**
 * Symbole der Admin-Listen als SVG-Sprite (Audit 4.3.6, PERF-13).
 *
 * Vorher stand jedes Aktionssymbol als vollständiges Inline-SVG in jeder Zeile (Kommentarliste: 1.201 SVGs, rund 505 KB je
 * Seite). Jetzt steht jedes Symbol einmal als `<symbol>` im Sprite der Seite; die Zeilen verweisen mit
 * `<svg><use href="#cms-li-…"/></svg>` darauf. Das ist ein Verweis innerhalb des Dokuments: keine Inline-Styles, keine
 * externen Ressourcen, die CSP bleibt unverändert.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

if (!defined('ABSPATH')) {
    exit;
}

final class AdminListIcons
{
    /** Präfix der Symbol-IDs im Dokument. */
    public const PREFIX = 'cms-li-';

    /** Pfade der Symbole (Tabler-Icons, 24×24, Strich). */
    private const PATHS = [
        'edit' => '<path d="M16.474 5.408a2.077 2.077 0 1 1 2.937 2.937l-9.19 9.19a6 6 0 0 1 -2.52 1.51l-2.093 .698l.698 -2.093a6 6 0 0 1 1.51 -2.52z"/><path d="M14.474 7.408l2.118 2.118"/>',
        'eye' => '<path d="M10 12a2 2 0 1 0 4 0a2 2 0 0 0 -4 0"/><path d="M21 12c-2.4 4 -5.4 6 -9 6c-3.6 0 -6.6 -2 -9 -6c2.4 -4 5.4 -6 9 -6c3.6 0 6.6 2 9 6"/>',
        'pencil' => '<path d="M7 7h-1a2 2 0 0 0 -2 2v9a2 2 0 0 0 2 2h9a2 2 0 0 0 2 -2v-1"/><path d="M20.385 6.585a2.1 2.1 0 0 0 -2.97 -2.97l-8.415 8.385v3h3l8.385 -8.415z"/><path d="M16 5l3 3"/>',
        'trash' => '<path d="M4 7l16 0"/><path d="M10 11l0 6"/><path d="M14 11l0 6"/><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12"/><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3"/>',
        'trash-x' => '<path d="M4 7h16"/><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12"/><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3"/><path d="M10 12l4 4m0 -4l-4 4"/>',
        'restore' => '<path d="M9 14l-4 -4l4 -4"/><path d="M5 10h11a4 4 0 1 1 0 8h-1"/>',
        'check' => '<path d="M5 12l5 5l10 -10"/>',
        'ban' => '<path d="M12 12m-9 0a9 9 0 1 0 18 0a9 9 0 1 0 -18 0"/><path d="M5.7 5.7l12.6 12.6"/>',
        'alert' => '<path d="M12 9v4"/><path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636 -2.87l-8.106 -13.536a1.914 1.914 0 0 0 -3.274 0z"/><path d="M12 16h.01"/>',
        'message' => '<path d="M3 20l1.3 -3.9c-2.324 -3.437 -1.426 -7.872 2.1 -10.374c3.526 -2.501 8.59 -2.296 11.845 .48c3.255 2.777 3.695 7.266 1.029 10.501c-2.666 3.235 -7.615 4.215 -11.574 2.293l-4.7 1"/>',
        'dots' => '<circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/><circle cx="12" cy="5" r="1"/>',
    ];

    private function __construct()
    {
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::PATHS);
    }

    /**
     * Sprite mit den genannten Symbolen (Standard: alle), einmal je Seite vor der Liste auszugeben.
     *
     * @param list<string> $names
     */
    public static function sprite(array $names = []): string
    {
        $names = $names === [] ? self::names() : array_values(array_filter($names, static fn (string $name): bool => isset(self::PATHS[$name])));
        $symbols = '';
        foreach ($names as $name) {
            $symbols .= '<symbol id="' . self::PREFIX . $name . '" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
                . self::PATHS[$name] . '</g></symbol>';
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" class="position-absolute" aria-hidden="true" focusable="false">' . $symbols . '</svg>';
    }

    /** Verweis auf ein Symbol des Sprites (unbekannte Namen: `message`). */
    public static function icon(string $name, string $class = 'icon'): string
    {
        $name = isset(self::PATHS[$name]) ? $name : 'message';

        return '<svg class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" width="24" height="24" aria-hidden="true" focusable="false"><use href="#' . self::PREFIX . $name . '"/></svg>';
    }
}
