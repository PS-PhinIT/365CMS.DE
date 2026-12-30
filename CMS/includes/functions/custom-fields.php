<?php
declare(strict_types=1);

/**
 * Kernhelfer für eigene Felder an Beiträgen und Seiten (4.4.0, V44-01). Themes und Plugins lesen die Werte nur über diese
 * Funktionen: Sie liefern ausschließlich aktive, öffentliche Felder und prüfen jeden Wert gegen seine Definition.
 *
 * Erwartet eine Zeile mit `custom_fields_json` (z. B. `$post` oder `$page` aus dem Router); ohne die Spalte gibt es keine Werte.
 *
 * Filter: `cms_custom_fields_html` (`string $html, array $values, array|object $content, string $locale`); Rückgabe ist HTML
 * und muss escaped sein.
 */

use CMS\Services\Content\CustomFields\CustomFieldReferences;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('cms_custom_fields')) {
/**
 * Alle öffentlichen Felder mit Wert in Anzeigereihenfolge.
 *
 * @param array<string,mixed>|object $content
 * Verweise (4.4.0, V44-09) nennen ihre öffentlichen Ziele zusätzlich unter `links`.
 *
 * @return array<string, array{label:string, type:string, value:string|int|float|bool|list<string>|null, html:string, links?:list<array{type:string, id:int, title:string, url:string}>}> Schlüssel => Feld
 */
function cms_custom_fields(array|object $content, ?string $locale = null): array {
    try {
        $service = CustomFieldService::getInstance();
        $locale = $locale ?? cms_sponsored_request_locale();
        $fields = [];
        foreach (cms_custom_fields_values($content, $locale) as $key => ['field' => $field, 'value' => $value]) {
            $fields[$key] = ['label' => $field->name, 'type' => $field->type, 'value' => $service->themeValue($field, $value, $locale), 'html' => $service->valueHtml($field, $value, $locale)];
            if (CustomFieldTypes::isReference($field->type)) {
                $fields[$key]['links'] = array_values(CustomFieldReferences::getInstance()->links((array) $value, $locale));
            }
        }

        return $fields;
    } catch (\Throwable) {
        return [];
    }
}
}

if (!function_exists('cms_custom_field')) {
/**
 * Roher, geprüfter Wert eines Feldes oder `$default`. Vor der Ausgabe escapen oder `cms_custom_field_html()` verwenden.
 *
 * @param array<string,mixed>|object $content
 */
function cms_custom_field(array|object $content, string $key, mixed $default = null): mixed {
    try {
        return CustomFieldService::getInstance()->publicValue(cms_custom_fields_json($content), $key, cms_custom_fields_type($content), (array) $content, cms_sponsored_request_locale()) ?? $default;
    } catch (\Throwable) {
        return $default;
    }
}
}

if (!function_exists('cms_custom_field_html')) {
/**
 * Ausgabefertiges HTML eines Feldes (escaped, Links und Bilder als Element) oder `''`.
 *
 * @param array<string,mixed>|object $content
 */
function cms_custom_field_html(array|object $content, string $key, ?string $locale = null): string {
    try {
        $locale = $locale ?? cms_sponsored_request_locale();
        $entry = cms_custom_fields_values($content, $locale, $key)[$key] ?? null;

        return $entry !== null ? CustomFieldService::getInstance()->valueHtml($entry['field'], $entry['value'], $locale) : '';
    } catch (\Throwable) {
        return '';
    }
}
}

if (!function_exists('cms_custom_fields_html')) {
/**
 * Beschreibungsliste (`<dl class="cms-custom-fields">`) der Gruppen mit „Automatisch unter dem Inhalt“ oder `''`. Mit Reitern oder
 * Akkordeons ist es ein `<div class="cms-custom-fields">` mit einem Abschnitt je Gliederungsfeld.
 *
 * @param array<string,mixed>|object $content
 */
function cms_custom_fields_html(array|object $content, ?string $locale = null): string {
    try {
        $service = CustomFieldService::getInstance();
        $locale = $locale ?? cms_sponsored_request_locale();
        $values = array_filter(cms_custom_fields_values($content, $locale), static fn (array $entry): bool => $entry['field']->autoDisplay);
        $html = $values !== [] ? $service->listHtml($values, $locale) : '';
        if ($html === '') {
            return '';
        }
        $filtered = \CMS\Hooks::applyFilters('cms_custom_fields_html', $html, $values, $content, $locale);

        return is_string($filtered) ? $filtered : $html;
    } catch (\Throwable) {
        return '';
    }
}
}

if (!function_exists('cms_custom_fields_values')) {
/**
 * Geprüfte öffentliche Werte samt Definition (intern; Themes verwenden `cms_custom_fields()`).
 *
 * @param array<string,mixed>|object $content
 * @return array<string, array{field: \CMS\Services\Content\CustomFields\CustomFieldDefinition, value: string|int|float|bool|list<string>}>
 */
function cms_custom_fields_values(array|object $content, string $locale, ?string $only = null): array {
    return CustomFieldService::getInstance()->publicValues(cms_custom_fields_json($content), cms_custom_fields_type($content), (array) $content, $locale, $only);
}
}

if (!function_exists('cms_custom_fields_json')) {
/** @param array<string,mixed>|object $content */
function cms_custom_fields_json(array|object $content): ?string {
    $json = is_array($content) ? ($content[CustomFieldService::COLUMN] ?? null) : ($content->{CustomFieldService::COLUMN} ?? null);

    return is_string($json) && $json !== '' ? $json : null;
}
}

if (!function_exists('cms_custom_fields_type')) {
/**
 * Inhaltstyp einer Zeile, damit Felder einer nicht mehr zugeordneten Gruppe nicht erscheinen; null = nicht erkennbar.
 *
 * @param array<string,mixed>|object $content
 */
function cms_custom_fields_type(array|object $content): ?string {
    $row = is_array($content) ? $content : get_object_vars($content);
    if ((int) ($row['content_type_id'] ?? 0) > 0) {
        return \CMS\Services\Content\Types\ContentTypeRepository::getInstance()->find((int) $row['content_type_id'])?->key;
    }
    foreach (['post' => ['post_template', 'post_meta_json'], 'page' => ['page_template', 'page_meta_json']] as $type => $columns) {
        foreach ($columns as $column) {
            if (array_key_exists($column, $row)) {
                return $type;
            }
        }
    }

    // Downloads und Wissensdatenbank (4.4.0): an Spalten, die nur sie haben.
    return match (true) {
        array_key_exists('access_level', $row) && array_key_exists('cover_media', $row) => 'download',
        array_key_exists('keyword', $row) && array_key_exists('tooltip_text', $row) => 'kb_entry',
        default => null,
    };
}
}
