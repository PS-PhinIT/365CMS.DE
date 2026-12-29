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

    /** @var array<string, string> Kennung => Bezeichnung im Admin */
    public const LABELS = [
        self::TEXT => 'Text (einzeilig)',
        self::TEXTAREA => 'Text (mehrzeilig)',
        self::RICHTEXT => 'Formatierter Text (HTML)',
        self::NUMBER => 'Zahl',
        self::BOOLEAN => 'Ja/Nein',
        self::DATE => 'Datum',
        self::URL => 'Webadresse',
        self::EMAIL => 'E-Mail-Adresse',
        self::SELECT => 'Auswahl (ein Wert)',
        self::MULTISELECT => 'Auswahl (mehrere Werte)',
        self::IMAGE => 'Bild (Adresse aus der Mediathek)',
    ];

    public static function isValid(string $type): bool
    {
        return isset(self::LABELS[$type]);
    }

    public static function hasOptions(string $type): bool
    {
        return $type === self::SELECT || $type === self::MULTISELECT;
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
            self::URL => 2000,
            default => 500,
        };
    }
}
