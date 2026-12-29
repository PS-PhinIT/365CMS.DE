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

use CMS\Services\Content\CustomFields\CustomFieldService;

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('cms_custom_fields')) {
/**
 * Alle öffentlichen Felder mit Wert in Anzeigereihenfolge.
 *
 * @param array<string,mixed>|object $content
 * @return array<string, array{label:string, type:string, value:string|int|float|bool|list<string>, html:string}> Schlüssel => Feld
 */
function cms_custom_fields(array|object $content, ?string $locale = null): array {
    try {
        $service = CustomFieldService::getInstance();
        $locale = $locale ?? cms_sponsored_request_locale();
        $fields = [];
        foreach ($service->publicValues(cms_custom_fields_json($content), cms_custom_fields_type($content)) as $key => ['field' => $field, 'value' => $value]) {
            $fields[$key] = ['label' => $field->name, 'type' => $field->type, 'value' => $value, 'html' => $service->valueHtml($field, $value, $locale)];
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
        return CustomFieldService::getInstance()->publicValue(cms_custom_fields_json($content), $key, cms_custom_fields_type($content)) ?? $default;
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
    return cms_custom_fields($content, $locale)[$key]['html'] ?? '';
}
}

if (!function_exists('cms_custom_fields_html')) {
/**
 * Beschreibungsliste (`<dl class="cms-custom-fields">`) der Gruppen mit „Automatisch unter dem Inhalt“ oder `''`.
 *
 * @param array<string,mixed>|object $content
 */
function cms_custom_fields_html(array|object $content, ?string $locale = null): string {
    try {
        $service = CustomFieldService::getInstance();
        $locale = $locale ?? cms_sponsored_request_locale();
        $values = array_filter(
            $service->publicValues(cms_custom_fields_json($content), cms_custom_fields_type($content)),
            static fn (array $entry): bool => $entry['field']->autoDisplay
        );
        if ($values === []) {
            return '';
        }
        $html = '<dl class="cms-custom-fields">';
        foreach ($values as $key => ['field' => $field, 'value' => $value]) {
            $html .= '<div class="cms-custom-fields__item cms-custom-fields__item--' . htmlspecialchars($field->type, ENT_QUOTES, 'UTF-8') . '" data-field="' . htmlspecialchars((string) $key, ENT_QUOTES, 'UTF-8') . '">'
                . '<dt>' . htmlspecialchars($field->name, ENT_QUOTES, 'UTF-8') . '</dt>'
                . '<dd>' . $service->valueHtml($field, $value, $locale) . '</dd></div>';
        }
        $html .= '</dl>';
        $filtered = \CMS\Hooks::applyFilters('cms_custom_fields_html', $html, $values, $content, $locale);

        return is_string($filtered) ? $filtered : $html;
    } catch (\Throwable) {
        return '';
    }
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

    return null;
}
}
