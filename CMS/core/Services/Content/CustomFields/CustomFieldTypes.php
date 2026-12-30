<?php
/**
 * Erlaubte Typen eigener Felder (V44-01). Die Liste steht ausschließlich im Code: Definitionen in der Datenbank wählen nur
 * eine dieser Kennungen und können weder Klassen noch Funktionen oder Renderer benennen (DOC_PLAN/v4/4.4-SECURITY.md).
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldTypes
{
    public const TEXT = 'text';
    public const TEXTAREA = 'textarea';
    public const RICHTEXT = 'richtext';
    public const NUMBER = 'number';
    public const BOOLEAN = 'boolean';
    public const DATE = 'date';
    public const URL = 'url';
    public const EMAIL = 'email';
    public const SELECT = 'select';
    public const MULTISELECT = 'multiselect';
    public const IMAGE = 'image';
    // V44-09, Stufe 1
    public const RANGE = 'range';
    public const RADIO = 'radio';
    public const BUTTON_GROUP = 'button_group';
    public const COLOR = 'color';
    public const TIME = 'time';
    public const DATETIME = 'datetime';
    public const FILE = 'file';
    public const GALLERY = 'gallery';
    public const EMBED = 'embed';
    public const ICON = 'icon';
    public const PHONE = 'phone';
    public const MESSAGE = 'message';
    public const TAB = 'tab';
    public const ACCORDION = 'accordion';
    // V44-09, Stufe 2
    public const CONTENT = 'content';
    public const PAGE_LINK = 'page_link';
    public const RELATION = 'relation';
    public const TAXONOMY = 'taxonomy';
    public const USER = 'user';
    public const FORM = 'form';
    public const TABLE = 'table';

    /** Gruppen der Typauswahl im Admin: Überschrift => Kennung => Bezeichnung. @var array<string, array<string, string>> */
    public const CATALOG = [
        'Text' => [
            self::TEXT => 'Text (einzeilig)',
            self::TEXTAREA => 'Text (mehrzeilig)',
            self::RICHTEXT => 'Formatierter Text (HTML)',
            self::EMAIL => 'E-Mail-Adresse',
            self::PHONE => 'Telefonnummer',
            self::URL => 'Webadresse',
        ],
        'Zahl und Zeit' => [
            self::NUMBER => 'Zahl',
            self::RANGE => 'Bereich (Schieberegler)',
            self::DATE => 'Datum',
            self::TIME => 'Uhrzeit',
            self::DATETIME => 'Datum mit Uhrzeit',
        ],
        'Auswahl' => [
            self::BOOLEAN => 'Ja/Nein',
            self::SELECT => 'Auswahl (ein Wert)',
            self::MULTISELECT => 'Auswahl (mehrere Werte)',
            self::RADIO => 'Optionsfelder (ein Wert)',
            self::BUTTON_GROUP => 'Schaltergruppe (ein Wert)',
            self::COLOR => 'Farbe',
            self::ICON => 'Symbol',
        ],
        'Medien' => [
            self::IMAGE => 'Bild',
            self::GALLERY => 'Galerie',
            self::FILE => 'Datei',
            self::EMBED => 'Einbettung (Video oder Karte)',
        ],
        'Verweise' => [
            self::CONTENT => 'Inhalt',
            self::PAGE_LINK => 'Seitenlink',
            self::RELATION => 'Verknüpfung (mehrere Inhalte)',
            self::TAXONOMY => 'Kategorie oder Schlagwort',
            self::USER => 'Benutzer',
            self::FORM => 'Formular',
            self::TABLE => 'Tabelle',
        ],
        'Aufbau des Editors' => [
            self::MESSAGE => 'Hinweis (nur im Editor)',
            self::TAB => 'Reiter',
            self::ACCORDION => 'Akkordeon',
        ],
    ];

    /** Mehrere Einträge je Feld; der gespeicherte Wert ist eine Liste. */
    public const MAX_ITEMS = 100;

    public static function label(string $type): string
    {
        foreach (self::CATALOG as $types) {
            if (isset($types[$type])) {
                return $types[$type];
            }
        }

        return $type;
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::CATALOG)));
    }

    public static function isValid(string $type): bool
    {
        return in_array($type, self::all(), true);
    }

    public static function hasOptions(string $type): bool
    {
        return $type === self::MULTISELECT || self::isSingleChoice($type);
    }

    /** Auswahl genau eines hinterlegten Werts; die Typen unterscheiden sich nur in der Darstellung. */
    public static function isSingleChoice(string $type): bool
    {
        return in_array($type, [self::SELECT, self::RADIO, self::BUTTON_GROUP], true);
    }

    public static function isNumeric(string $type): bool
    {
        return $type === self::NUMBER || $type === self::RANGE;
    }

    /** Hinweis, Reiter und Akkordeon gliedern nur; sie haben keinen Wert. */
    public static function hasValue(string $type): bool
    {
        return !in_array($type, [self::MESSAGE, self::TAB, self::ACCORDION], true);
    }

    /** Reiter und Akkordeon fassen die folgenden Felder zusammen. */
    public static function isSection(string $type): bool
    {
        return $type === self::TAB || $type === self::ACCORDION;
    }

    /** Verweise auf Inhalte, Begriffe, Konten und Tabellen (`typ:id`, siehe CustomFieldReferences). */
    public static function isReference(string $type): bool
    {
        return in_array($type, [self::CONTENT, self::PAGE_LINK, self::RELATION, self::TAXONOMY, self::USER, self::TABLE], true);
    }

    /** Der gespeicherte Wert ist eine Liste. */
    public static function isList(string $type): bool
    {
        return in_array($type, [self::MULTISELECT, self::GALLERY, self::RELATION, self::TAXONOMY, self::USER], true);
    }

    /** Typen, deren Verweise sich auf Quellen (Inhaltstypen bzw. Kategorien/Schlagwörter) beschränken lassen. */
    public static function hasSources(string $type): bool
    {
        return in_array($type, [self::CONTENT, self::PAGE_LINK, self::RELATION, self::TAXONOMY], true);
    }

    public static function hasPlaceholder(string $type): bool
    {
        return in_array($type, [self::TEXT, self::TEXTAREA, self::NUMBER, self::URL, self::EMAIL, self::PHONE], true);
    }

    public static function hasAffix(string $type): bool
    {
        return in_array($type, [self::TEXT, self::NUMBER, self::RANGE], true);
    }

    public static function hasDefault(string $type): bool
    {
        return self::hasValue($type) && !self::isReference($type)
            && !in_array($type, [self::RICHTEXT, self::MULTISELECT, self::GALLERY, self::IMAGE, self::FILE, self::EMBED, self::FORM], true);
    }

    /** Typen, deren Text die Suche aufnehmen darf. */
    public static function isSearchable(string $type): bool
    {
        return self::hasValue($type) && !in_array($type, [self::BOOLEAN, self::IMAGE, self::GALLERY, self::COLOR, self::ICON, self::EMBED, self::FORM], true);
    }

    /** Typen, für die eine Höchstlänge einstellbar ist. */
    public static function hasLength(string $type): bool
    {
        return in_array($type, [self::TEXT, self::TEXTAREA, self::RICHTEXT], true);
    }

    /** Obergrenze der Zeichen je Typ, unabhängig von der Definition. */
    public static function hardLimit(string $type): int
    {
        return match ($type) {
            self::RICHTEXT => 50000,
            self::TEXTAREA => 20000,
            self::EMAIL => 254,
            self::PHONE => 40,
            self::URL, self::EMBED => 2000,
            default => 500,
        };
    }
}
