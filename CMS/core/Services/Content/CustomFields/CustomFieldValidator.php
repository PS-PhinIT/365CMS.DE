<?php
/**
 * Prüft und normalisiert einen Feldwert nach dem Typ seiner Definition.
 *
 * Dieselbe Prüfung läuft beim Speichern, beim Import und beim Lesen. Ein Wert, der direkt in der Datenbank, durch einen
 * Import oder durch eine neu angelegte Definition mit altem Schlüssel nicht zum Typ passt, gelangt so nie in die Ausgabe.
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

use CMS\Services\PurifierService;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldValidator
{
    /**
     * @return array{value: string|int|float|bool|list<string>|null, error: ?string} `value` null = leer
     */
    public static function normalize(CustomFieldDefinition $field, mixed $raw): array
    {
        if ($field->type === CustomFieldTypes::MULTISELECT) {
            return self::multiselect($field, $raw);
        }
        if ($raw === null) {
            return self::ok(null);
        }
        if (!is_scalar($raw)) {
            return self::fail($field, 'ungültige Eingabe.');
        }
        if ($field->type === CustomFieldTypes::BOOLEAN) {
            return self::ok(in_array($raw, [true, 1, '1', 'true', 'on'], true) ? true : null);
        }

        $value = is_float($raw) ? (string) json_encode($raw) : (string) $raw;
        if (!mb_check_encoding($value, 'UTF-8')) {
            return self::fail($field, 'ungültige Zeichen.');
        }
        $multiline = $field->type === CustomFieldTypes::TEXTAREA || $field->type === CustomFieldTypes::RICHTEXT;
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = trim((string) preg_replace($multiline ? '/[\x00-\x08\x0B-\x1F\x7F]+/u' : '/[\x00-\x1F\x7F]+/u', ' ', $value));
        if ($value === '') {
            return self::ok(null);
        }

        $limit = CustomFieldTypes::hardLimit($field->type);
        if ($field->maxLength > 0 && CustomFieldTypes::hasLength($field->type)) {
            $limit = min($limit, $field->maxLength);
        }
        // Formatierter Text zählt ohne Tags und Entities: Sonst fiele ein zulässig gespeicherter Wert nach dem Bereinigen beim Lesen weg.
        $length = $field->type === CustomFieldTypes::RICHTEXT
            ? (mb_strlen($value) > 8 * CustomFieldTypes::hardLimit(CustomFieldTypes::RICHTEXT) ? PHP_INT_MAX : mb_strlen(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')))
            : mb_strlen($value);
        if ($length > $limit) {
            return self::fail($field, sprintf('höchstens %d Zeichen.', $limit));
        }

        return match ($field->type) {
            CustomFieldTypes::TEXT, CustomFieldTypes::TEXTAREA => self::ok($value),
            CustomFieldTypes::RICHTEXT => self::richtext($value),
            CustomFieldTypes::NUMBER => self::number($field, $value),
            CustomFieldTypes::DATE => self::date($field, $value),
            CustomFieldTypes::URL => self::isWebUrl($value) ? self::ok($value) : self::fail($field, 'bitte eine vollständige Adresse mit http:// oder https:// angeben.'),
            CustomFieldTypes::EMAIL => filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? self::ok($value) : self::fail($field, 'bitte eine gültige E-Mail-Adresse angeben.'),
            CustomFieldTypes::SELECT => isset($field->options[$value]) ? self::ok($value) : self::fail($field, 'der gewählte Wert steht nicht zur Auswahl.'),
            CustomFieldTypes::IMAGE => self::image($field, $value),
            default => self::fail($field, 'unbekannter Feldtyp.'),
        };
    }

    public static function isWebUrl(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true)
            && (string) parse_url($value, PHP_URL_HOST) !== ''
            && preg_match('/[\s"\'<>\\\\]/', $value) !== 1;
    }

    /** @return array{value: list<string>|null, error: ?string} */
    private static function multiselect(CustomFieldDefinition $field, mixed $raw): array
    {
        $selected = [];
        foreach (is_array($raw) ? $raw : [$raw] as $entry) {
            if ($entry === null || $entry === '') {
                continue;
            }
            if (!is_scalar($entry) || !isset($field->options[(string) $entry])) {
                return self::fail($field, 'ein gewählter Wert steht nicht zur Auswahl.');
            }
            $selected[(string) $entry] = true;
        }
        // Reihenfolge der Definition: gleiche Auswahl ergibt immer denselben gespeicherten Wert (Fingerabdruck der Revision).
        $values = array_values(array_filter(array_map('strval', array_keys($field->options)), static fn (string $option): bool => isset($selected[$option])));

        return self::ok($values !== [] ? $values : null);
    }

    /** @return array{value: ?string, error: ?string} */
    private static function richtext(string $value): array
    {
        $html = trim(PurifierService::getInstance()->purify($value));

        return self::ok(trim(strip_tags($html, '<img><hr>')) !== '' ? $html : null);
    }

    /** @return array{value: int|float|null, error: ?string} */
    private static function number(CustomFieldDefinition $field, string $value): array
    {
        $value = str_replace(',', '.', $value);
        if (preg_match('/^-?\d{1,15}(?:\.\d{1,6})?$/', $value) !== 1) {
            return self::fail($field, 'bitte eine Zahl ohne Tausendertrennzeichen angeben.');
        }
        $number = str_contains($value, '.') ? (float) $value : (int) $value;
        if (is_float($number) && floor($number) === $number) {
            $number = (int) $number;
        }
        if ($field->min !== null && $number < $field->min) {
            return self::fail($field, sprintf('mindestens %s.', json_encode($field->min)));
        }
        if ($field->max !== null && $number > $field->max) {
            return self::fail($field, sprintf('höchstens %s.', json_encode($field->max)));
        }

        return self::ok($number);
    }

    /** @return array{value: ?string, error: ?string} */
    private static function date(CustomFieldDefinition $field, string $value): array
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) !== 1 || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return self::fail($field, 'bitte ein gültiges Datum angeben.');
        }

        return self::ok($value);
    }

    /** @return array{value: ?string, error: ?string} */
    private static function image(CustomFieldDefinition $field, string $value): array
    {
        $value = str_starts_with($value, 'uploads/') ? '/' . $value : $value;
        $local = preg_match('#^/(?![/\\\\])[^\s"\'<>\\\\]+$#u', $value) === 1 && preg_match('#(?:^|/)\.\.(?:/|$)#', $value) !== 1;

        return $local || self::isWebUrl($value)
            ? self::ok($value)
            : self::fail($field, 'bitte eine Bildadresse wie /uploads/bild.jpg oder https://… angeben.');
    }

    /**
     * @template T
     * @param T $value
     * @return array{value: T, error: null}
     */
    private static function ok(mixed $value): array
    {
        return ['value' => $value, 'error' => null];
    }

    /** @return array{value: null, error: string} */
    private static function fail(CustomFieldDefinition $field, string $message): array
    {
        return ['value' => null, 'error' => sprintf('Feld „%s“: %s', $field->name, $message)];
    }
}
