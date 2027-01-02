<?php
/**
 * Angaben je Feld aus `custom_fields.settings_json` (V44-09): Breite, Platzhalter, Vor- und Nachsatz, Standardwert, Schrittweite,
 * Hinweistext, erlaubte Quellen, Mehrfachauswahl und bedingte Anzeige.
 *
 * `normalize()` prüft Eingaben beim Speichern und beim Import, `read()` den Bestand: Unbekanntes und Beschädigtes entfällt.
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

use CMS\Services\FieldConditions;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldSettings
{
    /** Breite in Prozent => Spalten im Editor (von 12) */
    public const WIDTHS = [25 => 3, 33 => 4, 50 => 6, 66 => 8, 75 => 9, 100 => 12];

    public const TAXONOMIES = ['category' => 'Kategorien', 'tag' => 'Schlagwörter'];

    private const TEXTS = ['placeholder' => 150, 'prefix' => 50, 'suffix' => 50, 'default' => 2000, 'message' => 2000];
    public const KEYS = ['width', 'placeholder', 'prefix', 'suffix', 'default', 'message', 'step', 'sources', 'multiple', 'conditions', 'teaser'];

    /** @return array<string, mixed> */
    public static function read(string $json): array
    {
        $raw = $json !== '' ? json_decode($json, true) : null;
        if (!is_array($raw)) {
            return [];
        }
        $settings = [];
        foreach (self::TEXTS as $key => $max) {
            if (is_string($raw[$key] ?? null) && $raw[$key] !== '') {
                $settings[$key] = mb_substr($raw[$key], 0, $max);
            }
        }
        if (is_int($raw['width'] ?? null) && isset(self::WIDTHS[$raw['width']])) {
            $settings['width'] = $raw['width'];
        }
        if (is_numeric($raw['step'] ?? null) && (float) $raw['step'] > 0) {
            $settings['step'] = (float) $raw['step'];
        }
        if (!empty($raw['multiple'])) {
            $settings['multiple'] = true;
        }
        // 4.6.1: Wert auch zeigen, wenn eine Zugriffsregel den Text sperrt (ContentAccess::redact()).
        if (!empty($raw['teaser'])) {
            $settings['teaser'] = true;
        }
        $sources = is_array($raw['sources'] ?? null) ? array_values(array_filter($raw['sources'], 'is_string')) : [];
        if ($sources !== []) {
            $settings['sources'] = $sources;
        }
        $conditions = FieldConditions::normalize($raw['conditions'] ?? null);
        if ($conditions !== null) {
            $settings['conditions'] = $conditions;
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $input Formular oder Importdatensatz, siehe KEYS
     * @return array{settings: array<string, mixed>, error: ?string}
     */
    public static function normalize(string $type, string $key, array $input): array
    {
        $settings = [];
        $text = static fn (string $name, bool $multiline = false): string => self::text($input[$name] ?? '', self::TEXTS[$name], $multiline);

        $width = is_scalar($input['width'] ?? null) ? (int) $input['width'] : 0;
        if (isset(self::WIDTHS[$width]) && !CustomFieldTypes::isSection($type)) {
            $settings['width'] = $width;
        }
        if (CustomFieldTypes::hasPlaceholder($type)) {
            $settings['placeholder'] = $text('placeholder');
        }
        if (CustomFieldTypes::hasAffix($type)) {
            $settings['prefix'] = $text('prefix');
            $settings['suffix'] = $text('suffix');
        }
        if (CustomFieldTypes::hasDefault($type)) {
            $settings['default'] = $text('default', $type === CustomFieldTypes::TEXTAREA);
        }
        if ($type === CustomFieldTypes::MESSAGE) {
            $settings['message'] = $text('message', true);
            if ($settings['message'] === '') {
                return ['settings' => [], 'error' => 'Bitte den Text des Hinweises angeben.'];
            }
        }
        if (CustomFieldTypes::isNumeric($type)) {
            $step = str_replace(',', '.', self::text($input['step'] ?? '', 30));
            if ($step !== '') {
                if (preg_match('/^\d{1,9}(\.\d{1,6})?$/', $step) !== 1 || (float) $step <= 0) {
                    return ['settings' => [], 'error' => 'Schrittweite: bitte eine Zahl größer als 0 angeben.'];
                }
                $settings['step'] = (float) $step;
            }
        }
        if (CustomFieldTypes::hasSources($type)) {
            $allowed = $type === CustomFieldTypes::TAXONOMY ? self::TAXONOMIES : CustomFieldDefinitionRepository::contentTargets();
            $settings['sources'] = array_values(array_intersect(array_map('strval', array_keys($allowed)), is_array($input['sources'] ?? null) ? array_filter($input['sources'], 'is_string') : []));
        }
        if ($type === CustomFieldTypes::TAXONOMY || $type === CustomFieldTypes::USER) {
            $settings['multiple'] = !empty($input['multiple']);
        }
        if (!CustomFieldTypes::isSection($type)) {
            $settings['teaser'] = !empty($input['teaser']);
        }
        if (!CustomFieldTypes::isSection($type)) {
            $conditions = FieldConditions::normalize($input['conditions'] ?? null);
            if ($conditions !== null) {
                $conditions['rules'] = array_values(array_filter($conditions['rules'], static fn (array $rule): bool => $rule['field'] !== $key));
                $settings['conditions'] = $conditions['rules'] !== [] ? $conditions : null;
            }
        }

        return ['settings' => array_filter($settings, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== [] && $value !== false), 'error' => null];
    }

    private static function text(mixed $value, int $max, bool $multiline = false): string
    {
        $value = is_scalar($value) ? str_replace(["\r\n", "\r"], "\n", (string) $value) : '';
        $pattern = $multiline ? '/[\x00-\x08\x0B-\x1F\x7F]+/u' : '/[\x00-\x1F\x7F]+/u';
        // Vor- und Nachsatz behalten Leerzeichen am Rand nicht; die Ausgabe setzt einen Abstand.
        return mb_substr(trim((string) preg_replace($pattern, ' ', $value)), 0, $max);
    }
}
