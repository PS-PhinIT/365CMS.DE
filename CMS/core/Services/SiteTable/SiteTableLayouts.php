<?php
declare(strict_types=1);

namespace CMS\Services\SiteTable;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tabellenvorlagen und Spaltentypen (4.4.0, V44-12).
 *
 * Gilt nur für Tabellen mit gesetztem `layout_template`. Ohne Vorlage bleibt die Ausgabe wie bisher.
 */
final class SiteTableLayouts
{
    public const TYPES = [
        'text' => 'Text',
        'number' => 'Zahl',
        'price' => 'Preis',
        'date' => 'Datum',
        'image' => 'Bild',
        'link' => 'Link',
        'bool' => 'Ja/Nein',
    ];

    /** Eingabehilfe je Spaltentyp im Editor */
    public const TYPE_HINTS = [
        'number' => '1.234,5',
        'price' => '1.234,50 €',
        'date' => '31.12.2026',
        'image' => '/uploads/bild.jpg | Bildbeschreibung',
        'link' => 'https://… | Linktext',
        'bool' => 'ja oder nein',
    ];

    /**
     * `cards`: am Handy eine Karte je Zeile, sonst waagerecht rollen. `sticky`: erste Spalte steht fest und ist Zeilenkopf.
     * `density`: '', 'compact' oder 'dense'. `settings`: Startwerte im Editor.
     */
    private const LAYOUTS = [
        'products' => ['Produkte und Modelle', [['Bild', 'image'], ['Modell', 'text'], ['Artikelnummer', 'text'], ['Merkmale', 'text'], ['Preis', 'price']], true, false, '', ['enable_search' => true, 'enable_sorting' => true, 'enable_pagination' => false]],
        'services' => ['Leistungen und Preise', [['Leistung', 'text'], ['Beschreibung', 'text'], ['Einheit', 'text'], ['Preis', 'price']], false, false, '', ['enable_search' => false, 'enable_sorting' => false, 'enable_pagination' => false]],
        'directory' => ['Verzeichnisse und Einträge', [['Name', 'text'], ['Kategorie', 'text'], ['Ort', 'text'], ['Kontakt', 'link'], ['Link', 'link']], true, false, '', ['enable_search' => true, 'enable_sorting' => true, 'enable_pagination' => true, 'page_size' => 10]],
        'schedule' => ['Zeit- und Stundenpläne', [['Zeit', 'text'], ['Montag', 'text'], ['Dienstag', 'text'], ['Mittwoch', 'text'], ['Donnerstag', 'text'], ['Freitag', 'text']], false, true, '', ['enable_search' => false, 'enable_sorting' => false, 'enable_pagination' => false]],
        'members' => ['Teilnehmer und Mitglieder', [['Name', 'text'], ['Rolle', 'text'], ['Organisation', 'text'], ['Status', 'text']], false, false, 'compact', ['enable_search' => true, 'enable_sorting' => true, 'enable_pagination' => false]],
        'inventory' => ['Inventar und Sammlungen', [['Nummer', 'text'], ['Bezeichnung', 'text'], ['Standort', 'text'], ['Menge', 'number'], ['Zustand', 'text']], false, false, 'dense', ['enable_search' => true, 'enable_sorting' => true, 'enable_pagination' => true, 'page_size' => 25]],
        'comparison' => ['Vergleiche', [['Merkmal', 'text'], ['Variante A', 'bool'], ['Variante B', 'bool'], ['Variante C', 'bool']], false, true, '', ['enable_search' => false, 'enable_sorting' => false, 'enable_pagination' => false]],
        'statistics' => ['Forschung und Statistik', [['Kennzahl', 'text'], ['Zeitraum', 'text'], ['Wert', 'number'], ['Einheit', 'text'], ['Quelle', 'text']], false, false, '', ['enable_search' => false, 'enable_sorting' => true, 'enable_pagination' => false]],
    ];

    private function __construct()
    {
    }

    /** @return array<string, array{label: string, columns: list<array{label: string, type: string}>, cards: bool, sticky: bool, density: string, settings: array<string, mixed>}> */
    public static function all(): array
    {
        $layouts = [];
        foreach (self::LAYOUTS as $key => [$label, $columns, $cards, $sticky, $density, $settings]) {
            $layouts[$key] = [
                'label' => $label,
                'columns' => array_map(static fn (array $column): array => ['label' => $column[0], 'type' => $column[1]], $columns),
                'cards' => $cards,
                'sticky' => $sticky,
                'density' => $density,
                'settings' => $settings,
            ];
        }

        return $layouts;
    }

    /** @return array{label: string, columns: list<array{label: string, type: string}>, cards: bool, sticky: bool, density: string, settings: array<string, mixed>}|null */
    public static function get(mixed $key): ?array
    {
        return is_string($key) && $key !== '' ? (self::all()[$key] ?? null) : null;
    }

    public static function type(mixed $type): string
    {
        return is_string($type) && isset(self::TYPES[$type]) ? $type : 'text';
    }

    /**
     * Sortierwert einer Zelle, null bei Text, leeren und nicht lesbaren Werten.
     */
    public static function sortValue(string $value, string $type): ?float
    {
        $value = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return match ($type) {
            'number', 'price' => self::parseNumber($value),
            'date' => self::parseDate($value),
            'bool' => match (self::parseBool($value)) {
                true => 1.0,
                false => 0.0,
                null => null,
            },
            default => null,
        };
    }

    /** Erste Zahl im Text, deutsch oder englisch geschrieben: `1.234,50 €`, `1,234.50`, `ab 12,5 %`, `-3`. */
    public static function parseNumber(string $value): ?float
    {
        $value = str_replace(["\u{00A0}", "\u{202F}", "'", '’', '−'], [' ', ' ', '', '', '-'], $value);
        $value = (string) preg_replace('/(?<=\d) (?=\d{3}(?!\d))/', '', $value);
        if (preg_match('/-?\d[\d.,]*/', $value, $match) !== 1) {
            return null;
        }
        $number = rtrim($match[0], '.,');
        $comma = strrpos($number, ',');
        $dot = strrpos($number, '.');
        if ($comma !== false && $dot !== false) {
            $number = $comma > $dot ? str_replace(['.', ','], ['', '.'], $number) : str_replace(',', '', $number);
        } elseif ($comma !== false) {
            $number = substr_count($number, ',') > 1 ? str_replace(',', '', $number) : str_replace(',', '.', $number);
        } elseif (preg_match('/^-?[1-9]\d{0,2}(\.\d{3})+$/', $number) === 1) {
            $number = str_replace('.', '', $number);
        }

        return is_numeric($number) ? (float) $number : null;
    }

    /** `31.12.2026`, `31.12.26`, `2026-12-31`, `12.2026`, `2026`, jeweils auch mit Uhrzeit nach dem Tag; als `JJJJMMTT,hhmm`. */
    public static function parseDate(string $value): ?float
    {
        if (preg_match('/^(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4}|\d{2})(?!\d)(.*)$/s', $value, $m) === 1) {
            [$day, $month, $year, $rest] = [(int) $m[1], (int) $m[2], (int) $m[3] + (strlen($m[3]) === 2 ? 2000 : 0), $m[4]];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})(.*)$/s', $value, $m) === 1) {
            [$year, $month, $day, $rest] = [(int) $m[1], (int) $m[2], (int) $m[3], $m[4]];
        } elseif (preg_match('/^(?:(\d{1,2})[.\/])?(\d{4})$/', $value, $m) === 1) {
            return (int) $m[1] > 12 ? null : (float) ((int) $m[2] * 10000 + (int) $m[1] * 100);
        } else {
            return null;
        }
        if (!checkdate($month, $day, $year)) {
            return null;
        }
        $time = preg_match('/(\d{1,2}):(\d{2})/', $rest, $t) === 1 ? ((int) $t[1] * 100 + (int) $t[2]) / 10000 : 0.0;

        return $year * 10000 + $month * 100 + $day + $time;
    }

    public static function parseBool(string $value): ?bool
    {
        return match (mb_strtolower(trim($value))) {
            'ja', 'yes', 'true', 'wahr', '1', 'x', '✓', '✔' => true,
            'nein', 'no', 'false', 'falsch', '0', '-', '–', '✗', '✘' => false,
            default => null,
        };
    }

    /**
     * Zelle eines Spaltentyps mit eigener Darstellung, null für die übliche Ausgabe.
     */
    public static function renderCell(string $value, string $type, string $locale): ?string
    {
        $value = trim($value);
        if ($value === '' || !in_array($type, ['image', 'link', 'bool'], true)) {
            return null;
        }
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

        if ($type === 'bool') {
            $bool = self::parseBool($value);
            if ($bool === null) {
                return null;
            }
            $label = $locale === 'en' ? ($bool ? 'Yes' : 'No') : ($bool ? 'Ja' : 'Nein');

            return '<span class="cms-site-table__bool cms-site-table__bool--' . ($bool ? 'yes' : 'no') . '"><span aria-hidden="true">' . ($bool ? '✓' : '✗') . '</span> ' . $label . '</span>';
        }

        if (str_contains($value, '<')) {
            return null;
        }
        [$url, $text] = array_map('trim', explode('|', $value, 2) + [1 => '']);
        // Fremde Bilder lüden beim Öffnen der Seite Daten vom fremden Server und werden deshalb zum Link.
        if ($type === 'image' && ($path = self::localPath($url)) !== null) {
            return '<img class="cms-site-table__image" src="' . $escape($path) . '" alt="' . $escape($text) . '" loading="lazy" decoding="async">';
        }
        $href = self::linkTarget($url);
        if ($href === null) {
            return null;
        }
        $label = $text !== '' ? $text : (string) preg_replace('#^(?:https?://(?:www\.)?|mailto:|tel:)|/$#i', '', $url);

        return '<a href="' . $escape($href) . '"' . (preg_match('#^https?://#i', $href) === 1 && self::localPath($href) === null ? ' rel="noopener noreferrer"' : '') . '>' . $escape($label) . '</a>';
    }

    private static function localPath(string $url): ?string
    {
        $site = rtrim((string) SITE_URL, '/') . '/';
        if (str_starts_with($url, $site)) {
            $url = substr($url, strlen($site) - 1);
        }

        return preg_match('#^/(?![/\\\\])[^\s\\\\]*$#', $url) === 1 ? $url : null;
    }

    private static function linkTarget(string $url): ?string
    {
        if (self::localPath($url) !== null || preg_match('~^(?:https?://[^\s/]+\S*|mailto:[^\s@]+@[^\s@]+|tel:[+\d][\d\s()/-]*|#[^\s]+)$~i', $url) === 1) {
            return $url;
        }

        return filter_var($url, FILTER_VALIDATE_EMAIL) !== false ? 'mailto:' . $url : null;
    }
}
