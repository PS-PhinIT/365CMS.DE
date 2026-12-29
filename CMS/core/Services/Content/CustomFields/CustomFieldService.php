<?php
/**
 * Eigene Felder an Beiträgen und Seiten (V44-01): Formulareingaben übernehmen, Werte lesen und ausgeben, Text für Suche und
 * Revisionsvergleich, Werte für den Inhaltsaustausch.
 *
 * Regeln:
 * - Werte ohne aktive Definition bleiben beim Speichern, in Revisionen und beim Import erhalten, werden aber nie ausgegeben.
 * - Gelesen wird immer über CustomFieldValidator; `publicValues()` und die Suche berücksichtigen nur öffentliche Felder.
 * - Die Werte gelten für alle Sprachfassungen eines Inhalts (Sprachwerte folgen mit dem Übersetzungsmodell, V44-02).
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldService
{
    public const COLUMN = 'custom_fields_json';
    /** Formularfeld mit den Werten und Kennzeichen „Formular enthält die eigenen Felder“. */
    public const FIELD_VALUES = 'custom_fields';
    public const FIELD_PRESENT = 'custom_fields_present';

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(private ?CustomFieldDefinitionRepository $repository = null)
    {
        $this->repository ??= CustomFieldDefinitionRepository::getInstance();
    }

    // ── Editor ──────────────────────────────────────────────────────────────

    /**
     * Aktive Gruppen mit aktiven Feldern für einen Inhaltstyp.
     *
     * @return list<array{id:int, name:string, fields:list<CustomFieldDefinition>}>
     */
    public function editorGroups(string $contentType): array
    {
        $groups = [];
        foreach ($this->repository->groups() as $group) {
            $fields = array_values(array_filter($group['fields'], static fn (CustomFieldDefinition $field): bool => $field->active && $field->appliesTo($contentType)));
            if ($fields !== []) {
                $groups[] = ['id' => $group['id'], 'name' => $group['name'], 'fields' => $fields];
            }
        }

        return $groups;
    }

    /**
     * Formulareingaben in den gespeicherten Stand übernehmen.
     *
     * Ohne `custom_fields_present=1` (Mitglieder-Entwurf, Plugins, Autosave alter Formulare) und bei unlesbarem Bestand bleibt
     * der gespeicherte Text unverändert. Felder, die das Formular nicht mitschickt, behalten ihren Wert.
     *
     * @param array<string, mixed> $post
     * @param bool $enforceRequired Pflichtfelder prüfen (Einreichen/Veröffentlichen, nicht im Entwurf)
     * @param bool $lenient         ungültige Eingaben überspringen statt ablehnen (Autosave)
     * @return array{json: ?string, error: ?string}
     */
    public function applyInput(string $contentType, array $post, ?string $storedJson, bool $enforceRequired = false, bool $lenient = false): array
    {
        $bag = CustomFieldValueBag::fromJson($storedJson);
        if ((string) (is_scalar($post[self::FIELD_PRESENT] ?? null) ? $post[self::FIELD_PRESENT] : '') !== '1' || !$bag->readable()) {
            return ['json' => $storedJson, 'error' => null];
        }

        $input = is_array($post[self::FIELD_VALUES] ?? null) ? $post[self::FIELD_VALUES] : [];
        foreach ($this->editorGroups($contentType) as $group) {
            foreach ($group['fields'] as $field) {
                if (array_key_exists($field->key, $input)) {
                    $result = CustomFieldValidator::normalize($field, $input[$field->key]);
                    if ($result['error'] === null) {
                        $bag->set($field->key, $result['value']);
                    } elseif (!$lenient) {
                        return ['json' => $storedJson, 'error' => $result['error']];
                    }
                }
                if ($enforceRequired && $field->required && CustomFieldValidator::normalize($field, $bag->get($field->key))['value'] === null) {
                    return ['json' => $storedJson, 'error' => sprintf('Bitte das Pflichtfeld „%s“ ausfüllen.', $field->name)];
                }
            }
        }

        if (!$bag->fits()) {
            return ['json' => $storedJson, 'error' => $lenient ? null : 'Die eigenen Felder sind zusammen zu groß (höchstens 1 MB). Bitte lange Texte kürzen.'];
        }

        return ['json' => $bag->toJson(), 'error' => null];
    }

    /**
     * Werte für das Bearbeitungsformular: gespeicherter Stand, nach abgelehntem Speichern die Eingaben des Formulars.
     *
     * @param array<string, mixed>|null $submitted
     * @return array<string, mixed>
     */
    public function formValues(?string $json, ?array $submitted = null): array
    {
        return array_replace(CustomFieldValueBag::fromJson($json)->all(), $submitted ?? []);
    }

    /** @return list<string> Schlüssel mit Wert, für die es keine Definition an diesem Inhaltstyp gibt (Hinweis im Editor) */
    public function unknownKeys(?string $json, ?string $contentType = null): array
    {
        $known = array_filter($this->repository->fields(), static fn (CustomFieldDefinition $field): bool => $contentType === null || $field->appliesTo($contentType));

        return array_values(array_map('strval', array_keys(array_diff_key(CustomFieldValueBag::fromJson($json)->all(), $known))));
    }

    // ── Ausgabe ─────────────────────────────────────────────────────────────

    /** Geprüfter Wert eines öffentlichen, aktiven Feldes oder null. Mit `$contentType` nur, wenn die Gruppe für ihn gilt. */
    public function publicValue(?string $json, string $key, ?string $contentType = null): string|int|float|bool|array|null
    {
        $field = $this->repository->fields()[$key] ?? null;

        return $field !== null && self::isPublic($field, $contentType)
            ? CustomFieldValidator::stored($field, CustomFieldValueBag::fromJson($json)->get($key))
            : null;
    }

    /**
     * Alle öffentlichen Werte in Anzeigereihenfolge.
     *
     * @return array<string, array{field: CustomFieldDefinition, value: string|int|float|bool|list<string>}>
     */
    public function publicValues(?string $json, ?string $contentType = null): array
    {
        $raw = CustomFieldValueBag::fromJson($json)->all();
        $values = [];
        foreach ($raw === [] ? [] : $this->repository->fields() as $key => $field) {
            if (!self::isPublic($field, $contentType) || !isset($raw[$key])) {
                continue;
            }
            $value = CustomFieldValidator::stored($field, $raw[$key]);
            if ($value !== null) {
                $values[$key] = ['field' => $field, 'value' => $value];
            }
        }

        return $values;
    }

    private static function isPublic(CustomFieldDefinition $field, ?string $contentType): bool
    {
        return $field->active && $field->public && ($contentType === null || $field->appliesTo($contentType));
    }

    /**
     * Escaptes HTML eines geprüften Werts.
     *
     * @param string|int|float|bool|list<string> $value
     */
    public function valueHtml(CustomFieldDefinition $field, string|int|float|bool|array $value, string $locale = 'de'): string
    {
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

        return match ($field->type) {
            // Durch CustomFieldValidator bereits über den Purifier bereinigt.
            CustomFieldTypes::RICHTEXT => (string) $value,
            CustomFieldTypes::TEXTAREA => nl2br($e((string) $value), false),
            CustomFieldTypes::URL => '<a href="' . $e((string) $value) . '" rel="noopener">' . $e((string) preg_replace('#^https?://#i', '', rtrim((string) $value, '/'))) . '</a>',
            CustomFieldTypes::EMAIL => '<a href="mailto:' . $e((string) $value) . '">' . $e((string) $value) . '</a>',
            CustomFieldTypes::IMAGE => '<img src="' . $e((string) $value) . '" alt="" loading="lazy" decoding="async">',
            default => $e($this->valueText($field, $value, $locale)),
        };
    }

    /**
     * Wert als reiner Text (Anzeige, Suche, Revisionsvergleich).
     *
     * @param string|int|float|bool|list<string> $value
     */
    public function valueText(CustomFieldDefinition $field, string|int|float|bool|array $value, string $locale = 'de'): string
    {
        $english = $locale === 'en';

        return match ($field->type) {
            CustomFieldTypes::RICHTEXT => trim(html_entity_decode(strip_tags((string) preg_replace('/<(?:br|\/p|\/li|\/h\d|\/div|\/td)\b[^>]*>/i', '$0 ', (string) $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            CustomFieldTypes::BOOLEAN => $value ? ($english ? 'Yes' : 'Ja') : ($english ? 'No' : 'Nein'),
            CustomFieldTypes::DATE => $english ? (string) $value : date('d.m.Y', (int) strtotime((string) $value)),
            CustomFieldTypes::NUMBER => $english ? CustomFieldValidator::decimal($value) : str_replace('.', ',', CustomFieldValidator::decimal($value)),
            CustomFieldTypes::SELECT => $field->options[(string) $value] ?? (string) $value,
            CustomFieldTypes::MULTISELECT => implode(', ', array_map(static fn (string $entry): string => $field->options[$entry] ?? $entry, (array) $value)),
            default => (string) $value,
        };
    }

    // ── Suche und Revisionen ────────────────────────────────────────────────

    public function hasSearchableFields(): bool
    {
        foreach ($this->repository->fields() as $field) {
            if ($field->active && $field->public && $field->searchable) {
                return true;
            }
        }

        return false;
    }

    /** Text der öffentlichen Felder mit „in der Suche“. */
    public function searchText(?string $json, string $locale = 'de', ?string $contentType = null): string
    {
        $parts = [];
        foreach ($this->publicValues($json, $contentType) as ['field' => $field, 'value' => $value]) {
            if ($field->searchable && $field->type !== CustomFieldTypes::BOOLEAN && $field->type !== CustomFieldTypes::IMAGE) {
                $parts[] = $this->valueText($field, $value, $locale);
            }
        }

        return trim(implode("\n", $parts));
    }

    /**
     * Lesbare Werte aller Felder für den Vergleich zweier Stände, auch interne und solche ohne Definition.
     *
     * @return array<string, array{label:string, text:string}>
     */
    public function describe(?string $json): array
    {
        $bag = CustomFieldValueBag::fromJson($json);
        if (!$bag->readable()) {
            return ['' => ['label' => 'Eigene Felder', 'text' => '(nicht lesbares Format)']];
        }
        $fields = $this->repository->fields();
        $described = [];
        foreach ($bag->all() as $key => $raw) {
            $field = $fields[$key] ?? null;
            $value = $field !== null ? CustomFieldValidator::stored($field, $raw) : null;
            $described[$key] = [
                'label' => $field !== null ? $field->name : $key,
                'text' => $field !== null && $value !== null ? $this->valueText($field, $value) : (is_array($raw) ? implode(', ', $raw) : (string) json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            ];
        }

        return $described;
    }

    // ── Inhaltsaustausch ────────────────────────────────────────────────────

    /** Werte für das Exportpaket: nur Felder mit Definition und „exportierbar“. */
    public function exportJson(?string $json): ?string
    {
        $bag = CustomFieldValueBag::fromJson($json);
        $fields = $this->repository->fields();
        foreach (array_keys($bag->all()) as $key) {
            if (!isset($fields[$key]) || !$fields[$key]->exportable) {
                $bag->set($key, null);
            }
        }

        return $bag->toJson();
    }

    /**
     * Werte aus einem Exportpaket über den Bestand legen. Bekannte Felder werden geprüft (Ungültiges entfällt), Werte ohne
     * Definition bleiben für eine spätere Definition erhalten, Felder außerhalb des Pakets behalten ihren Wert.
     */
    public function importJson(?string $importedJson, ?string $storedJson): ?string
    {
        $stored = CustomFieldValueBag::fromJson($storedJson);
        if (!$stored->readable()) {
            return $storedJson;
        }
        $fields = $this->repository->fields();
        foreach (CustomFieldValueBag::fromJson($importedJson)->all() as $key => $raw) {
            $field = $fields[$key] ?? null;
            $result = $field !== null ? CustomFieldValidator::normalize($field, $raw) : ['value' => $raw, 'error' => null];
            if ($result['error'] === null && $result['value'] !== null) {
                $stored->set($key, $result['value']);
            }
        }

        return $stored->fits() ? $stored->toJson() : $storedJson;
    }
}
