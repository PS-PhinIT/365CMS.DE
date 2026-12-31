<?php
/**
 * Ausgabe eigener Felder: escaptes HTML je Typ, reiner Text (Suche, Revisionsvergleich) und die Liste unter dem Inhalt (V44-09,
 * bis dahin Teil von CustomFieldService).
 *
 * Erwartet Werte, die CustomFieldValidator geprüft hat. Verweise erscheinen nur, wenn das Ziel öffentlich sichtbar ist;
 * `$internal` (Revisionsvergleich) nennt auch nicht öffentliche Ziele.
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

use CMS\Services\EditorJs\EditorJsBlockFacts;
use CMS\Services\EditorJs\EmbedConsent;
use CMS\Services\Forms\FormBlock;
use CMS\Services\SiteTableService;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldRenderer
{
    /** @param string|int|float|bool|list<string> $value */
    public static function html(CustomFieldDefinition $field, string|int|float|bool|array $value, string $locale = 'de'): string
    {
        $text = is_array($value) ? '' : (string) $value;

        return match ($field->type) {
            // Durch CustomFieldValidator bereits über den Purifier bereinigt.
            CustomFieldTypes::RICHTEXT => $text,
            CustomFieldTypes::TEXTAREA => nl2br(self::e($text), false),
            CustomFieldTypes::URL => '<a href="' . self::e($text) . '" rel="noopener">' . self::e((string) preg_replace('#^https?://#i', '', rtrim($text, '/'))) . '</a>',
            CustomFieldTypes::EMAIL => '<a href="mailto:' . self::e($text) . '">' . self::e($text) . '</a>',
            CustomFieldTypes::PHONE => '<a href="tel:' . self::e((string) preg_replace('/(?!^\+)\D+/', '', (string) preg_replace('/\(0\)/', '', $text))) . '">' . self::e($text) . '</a>',
            CustomFieldTypes::IMAGE => self::image($text),
            CustomFieldTypes::GALLERY => '<ul class="cms-custom-fields__gallery">' . implode('', array_map(static fn (string $image): string => '<li>' . self::image($image) . '</li>', (array) $value)) . '</ul>',
            CustomFieldTypes::FILE => '<a href="' . self::e($text) . '">' . self::e(self::fileName($text)) . '</a>',
            CustomFieldTypes::COLOR => '<svg class="cms-field-color" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><rect width="16" height="16" rx="3" fill="' . self::e($text) . '"/></svg> ' . self::e($text),
            CustomFieldTypes::ICON => CustomFieldIcons::svg($text, $locale === 'en' ? '' : (CustomFieldIcons::NAMES[$text] ?? '')),
            CustomFieldTypes::DATE, CustomFieldTypes::TIME, CustomFieldTypes::DATETIME => '<time datetime="' . self::e($text) . '">' . self::e(self::text($field, $value, $locale)) . '</time>',
            CustomFieldTypes::EMBED => self::embed($field, $text),
            CustomFieldTypes::FORM => FormBlock::render(['form' => $text, 'showHeading' => false]),
            CustomFieldTypes::TABLE => self::table($text, $locale),
            CustomFieldTypes::CONTENT, CustomFieldTypes::PAGE_LINK, CustomFieldTypes::RELATION, CustomFieldTypes::TAXONOMY, CustomFieldTypes::USER => self::links($field, (array) $value, $locale),
            default => self::e(self::text($field, $value, $locale)),
        };
    }

    /**
     * Wert als reiner Text.
     *
     * @param bool $internal für Vergleiche: mit allem, was sonst nicht im Text steht, etwa Linkziele (4.5.0)
     * @param string|int|float|bool|list<string> $value
     */
    public static function text(CustomFieldDefinition $field, string|int|float|bool|array $value, string $locale = 'de', bool $internal = false): string
    {
        $english = $locale === 'en';
        if (CustomFieldTypes::isReference($field->type)) {
            $references = CustomFieldReferences::getInstance();

            return implode(', ', $internal
                ? array_map(static fn (string $reference): string => $references->label($reference), (array) $value)
                : array_map(static fn (array $link): string => $link['title'], array_values($references->links((array) $value, $locale))));
        }

        $text = match ($field->type) {
            CustomFieldTypes::RICHTEXT => $internal ? EditorJsBlockFacts::readable((string) preg_replace('/<(?:br|\/p|\/li|\/h\d|\/div|\/td)\b[^>]*>/i', '$0 ', (string) $value)) : trim(html_entity_decode(strip_tags((string) preg_replace('/<(?:br|\/p|\/li|\/h\d|\/div|\/td)\b[^>]*>/i', '$0 ', (string) $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            CustomFieldTypes::BOOLEAN => $value ? ($english ? 'Yes' : 'Ja') : ($english ? 'No' : 'Nein'),
            CustomFieldTypes::DATE => $english ? (string) $value : date('d.m.Y', (int) strtotime((string) $value)),
            CustomFieldTypes::TIME => $english ? (string) $value : $value . ' Uhr',
            CustomFieldTypes::DATETIME => $english ? str_replace('T', ' ', (string) $value) : date('d.m.Y, H:i', (int) strtotime((string) $value)) . ' Uhr',
            CustomFieldTypes::NUMBER, CustomFieldTypes::RANGE => $english ? CustomFieldValidator::decimal($value) : str_replace('.', ',', CustomFieldValidator::decimal($value)),
            CustomFieldTypes::SELECT, CustomFieldTypes::RADIO, CustomFieldTypes::BUTTON_GROUP => $field->options[(string) $value] ?? (string) $value,
            CustomFieldTypes::MULTISELECT => implode(', ', array_map(static fn (string $entry): string => $field->options[$entry] ?? $entry, (array) $value)),
            CustomFieldTypes::GALLERY => implode("\n", (array) $value),
            CustomFieldTypes::FILE => $internal ? (string) $value : self::fileName((string) $value),
            CustomFieldTypes::ICON => CustomFieldIcons::NAMES[(string) $value] ?? (string) $value,
            default => (string) $value,
        };

        return trim($field->text('prefix') . ' ' . $text . ' ' . $field->text('suffix'));
    }

    /**
     * Liste der Werte (`cms_custom_fields_html()`). Reiter werden zu Abschnitten mit Überschrift, Akkordeons zu aufklappbaren
     * Abschnitten; ohne beides bleibt es bei einer einzelnen `<dl>`.
     *
     * @param array<string, array{field: CustomFieldDefinition, value: string|int|float|bool|list<string>}> $values
     * @param iterable<CustomFieldDefinition> $definitions alle Felder in Anzeigereihenfolge
     */
    public static function list(array $values, iterable $definitions, string $locale = 'de'): string
    {
        $sections = [['', null, '']];
        $groupId = 0;
        foreach ($definitions as $field) {
            if ($field->groupId !== $groupId && $sections[array_key_last($sections)][1] !== null) {
                $sections[] = ['', null, ''];
            }
            $groupId = $field->groupId;
            if (CustomFieldTypes::isSection($field->type)) {
                if ($field->active && $field->public && $field->autoDisplay) {
                    $sections[] = [$field->type, $field, ''];
                }
            } elseif (isset($values[$field->key])) {
                $html = self::html($field, $values[$field->key]['value'], $locale);
                if ($html !== '') {
                    $sections[array_key_last($sections)][2] .= '<div class="cms-custom-fields__item cms-custom-fields__item--' . self::e($field->type) . '" data-field="' . self::e($field->key) . '">'
                        . '<dt>' . self::e($field->name) . '</dt><dd>' . $html . '</dd></div>';
                }
            }
        }

        $sections = array_values(array_filter($sections, static fn (array $section): bool => $section[2] !== ''));
        if ($sections === []) {
            return '';
        }
        if (count($sections) === 1 && $sections[0][1] === null) {
            return '<dl class="cms-custom-fields">' . $sections[0][2] . '</dl>';
        }
        $html = '<div class="cms-custom-fields">';
        foreach ($sections as [$type, $field, $items]) {
            $list = '<dl class="cms-custom-fields__list">' . $items . '</dl>';
            $html .= match ($type) {
                CustomFieldTypes::ACCORDION => '<details class="cms-custom-fields__section"><summary>' . self::e($field->name) . '</summary>' . $list . '</details>',
                CustomFieldTypes::TAB => '<section class="cms-custom-fields__section"><h3>' . self::e($field->name) . '</h3>' . $list . '</section>',
                default => $list,
            };
        }

        return $html . '</div>';
    }

    /** @param list<string> $references */
    private static function links(CustomFieldDefinition $field, array $references, string $locale): string
    {
        $items = array_map(
            static fn (array $link): string => $link['url'] !== '' ? '<a href="' . self::e($link['url']) . '">' . self::e($link['title']) . '</a>' : self::e($link['title']),
            array_values(CustomFieldReferences::getInstance()->links($references, $locale))
        );
        if ($field->type === CustomFieldTypes::RELATION && $items !== []) {
            return '<ul class="cms-custom-fields__links"><li>' . implode('</li><li>', $items) . '</li></ul>';
        }

        return implode(', ', $items);
    }

    private static function table(string $reference, string $locale): string
    {
        $link = CustomFieldReferences::getInstance()->links([$reference], $locale)[$reference] ?? null;

        return $link !== null ? SiteTableService::getInstance()->renderTableById($link['id']) : '';
    }

    private static function embed(CustomFieldDefinition $field, string $url): string
    {
        $resolved = EmbedConsent::resolvePage($url);

        return $resolved !== null
            ? EmbedConsent::placeholder($resolved, $url, $field->name, 640, 360)
            : '<a href="' . self::e($url) . '" rel="noopener">' . self::e((string) preg_replace('#^https?://#i', '', rtrim($url, '/'))) . '</a>';
    }

    private static function image(string $address): string
    {
        return '<img src="' . self::e($address) . '" alt="" loading="lazy" decoding="async">';
    }

    private static function fileName(string $address): string
    {
        $path = (string) parse_url($address, PHP_URL_PATH);
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
        // Ausgabe über den Medien-Endpunkt: /media-file?path=ordner/datei.pdf
        $name = rawurldecode(basename(is_string($query['path'] ?? null) && $query['path'] !== '' ? $query['path'] : $path));

        return $name !== '' && mb_check_encoding($name, 'UTF-8') ? $name : $address;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
