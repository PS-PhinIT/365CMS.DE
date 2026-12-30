<?php
/**
 * Feste Auswahl von Symbolen für den Feldtyp „Symbol“ (V44-09). Gespeichert wird der Name; das SVG kommt immer aus dieser Liste,
 * nie aus der Datenbank, und nimmt die Textfarbe an.
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldIcons
{
    /** @var array<string, string> Name => Bezeichnung */
    public const NAMES = [
        'check' => 'Haken', 'x' => 'Kreuz', 'plus' => 'Plus', 'info' => 'Info', 'alert' => 'Warnung', 'star' => 'Stern', 'heart' => 'Herz',
        'bolt' => 'Blitz', 'shield' => 'Schild', 'lock' => 'Schloss', 'key' => 'Schlüssel', 'user' => 'Person', 'users' => 'Personen',
        'building' => 'Gebäude', 'home' => 'Haus', 'map-pin' => 'Ort', 'globe' => 'Weltkugel', 'mail' => 'Brief', 'phone' => 'Telefon',
        'message' => 'Sprechblase', 'calendar' => 'Kalender', 'clock' => 'Uhr', 'file' => 'Datei', 'folder' => 'Ordner', 'download' => 'Herunterladen',
        'link' => 'Verknüpfung', 'image' => 'Bild', 'video' => 'Video', 'cloud' => 'Wolke', 'server' => 'Server', 'code' => 'Code', 'settings' => 'Regler',
        'chart' => 'Diagramm', 'cart' => 'Einkaufswagen', 'tag' => 'Etikett', 'truck' => 'Lieferwagen',
    ];

    private const PATHS = [
        'check' => '<path d="M5 12l5 5L20 7"/>',
        'x' => '<path d="M6 6l12 12M18 6L6 18"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
        'alert' => '<path d="M12 4l9 16H3z"/><path d="M12 10v4M12 17h.01"/>',
        'star' => '<path d="M12 3.5l2.6 5.3 5.9.9-4.2 4.1 1 5.8-5.3-2.8-5.3 2.8 1-5.8-4.2-4.1 5.9-.9z"/>',
        'heart' => '<path d="M12 20l-7.5-7.4a4.8 4.8 0 0 1 7-6.6l.5.6.5-.6a4.8 4.8 0 0 1 7 6.6z"/>',
        'bolt' => '<path d="M13 3v7h6l-8 11v-7H5z"/>',
        'shield' => '<path d="M12 3l7 3v5c0 5-3 8-7 10-4-2-7-5-7-10V6z"/>',
        'lock' => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'key' => '<circle cx="8" cy="15" r="4"/><path d="M11 12l8-8M16 7l3 3"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M5 21v-1a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v1"/>',
        'users' => '<circle cx="9" cy="8" r="4"/><path d="M2 21v-1a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v1M16 4.5a4 4 0 0 1 0 7M19 14.5a6 6 0 0 1 3 5.5v1"/>',
        'building' => '<path d="M5 21V4a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v17M15 9h3a1 1 0 0 1 1 1v11M3 21h18M8 7h4M8 11h4M8 15h4"/>',
        'home' => '<path d="M4 11l8-7 8 7M6 10v10h12V10M10 20v-6h4v6"/>',
        'map-pin' => '<path d="M12 21s-7-6-7-11a7 7 0 0 1 14 0c0 5-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
        'phone' => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/>',
        'message' => '<path d="M4 5h16v11H9l-5 4z"/><path d="M8 9h8M8 12h5"/>',
        'calendar' => '<rect x="4" y="5" width="16" height="16" rx="2"/><path d="M16 3v4M8 3v4M4 11h16"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/>',
        'file' => '<path d="M14 3v5h5M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/>',
        'folder' => '<path d="M4 5h5l2 3h9v10a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2z"/>',
        'download' => '<path d="M12 4v11M7 11l5 5 5-5M4 20h16"/>',
        'link' => '<path d="M10 14a4 4 0 0 0 6 0l3-3a4 4 0 0 0-6-6l-1 1M14 10a4 4 0 0 0-6 0l-3 3a4 4 0 0 0 6 6l1-1"/>',
        'image' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.5"/><path d="M4 18l6-6 4 4 2-2 5 5"/>',
        'video' => '<rect x="3" y="6" width="12" height="12" rx="2"/><path d="M15 10l6-3v10l-6-3z"/>',
        'cloud' => '<path d="M7 18a4 4 0 0 1 0-8 6 6 0 0 1 11.5 1.5A3.3 3.3 0 0 1 18 18z"/>',
        'server' => '<rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/>',
        'code' => '<path d="M8 7l-5 5 5 5M16 7l5 5-5 5M14 4l-4 16"/>',
        'settings' => '<path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/>',
        'chart' => '<path d="M4 20h16M7 16v-5M12 16V6M17 16v-8"/>',
        'cart' => '<circle cx="8" cy="20" r="1.5"/><circle cx="17" cy="20" r="1.5"/><path d="M3 4h2l2.5 12H18l2-9H6"/>',
        'tag' => '<path d="M4 4h7l9 9-7 7-9-9z"/><path d="M8 8h.01"/>',
        'truck' => '<path d="M3 6h11v11H3zM14 10h4l3 3v4h-7"/><circle cx="7" cy="18" r="2"/><circle cx="17" cy="18" r="2"/>',
    ];

    /** SVG des Symbols; ohne `$title` für Vorleseprogramme unsichtbar. Unbekannter Name: leer. */
    public static function svg(string $name, string $title = '', int $size = 24): string
    {
        if (!isset(self::PATHS[$name])) {
            return '';
        }
        $label = $title !== '' ? ' role="img" aria-label="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"' : ' aria-hidden="true"';

        return '<svg class="cms-field-icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false"' . $label . '>'
            . self::PATHS[$name] . '</svg>';
    }
}
