<?php
/**
 * Unveränderliche Definition eines eigenen Feldes (Zeile aus `custom_fields` samt Zustand seiner Gruppe).
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldDefinition
{
    /**
     * @param array<string, string> $options Wert => Bezeichnung (nur Auswahlfelder)
     * @param list<string>          $targets Inhaltstypen der Gruppe
     * @param bool                  $active  Feld und Gruppe aktiv; `$ownActive` nur der Schalter des Feldes
     */
    public function __construct(
        public readonly int $id,
        public readonly int $groupId,
        public readonly string $key,
        public readonly string $name,
        public readonly string $type,
        public readonly string $helpText = '',
        public readonly bool $required = false,
        public readonly int $maxLength = 0,
        public readonly ?float $min = null,
        public readonly ?float $max = null,
        public readonly array $options = [],
        public readonly int $sortOrder = 0,
        public readonly bool $public = true,
        public readonly bool $searchable = false,
        public readonly bool $exportable = true,
        public readonly bool $active = true,
        public readonly array $targets = [],
        public readonly bool $autoDisplay = false,
        public readonly bool $ownActive = true,
    ) {
    }

    /**
     * @param array<string, mixed> $row   Zeile aus `custom_fields`
     * @param array<string, mixed> $group normalisierte Gruppe aus dem Repository
     */
    public static function fromRow(array $row, array $group): self
    {
        $rules = json_decode((string) ($row['rules_json'] ?? ''), true);
        $rules = is_array($rules) ? $rules : [];
        $options = [];
        foreach ((array) json_decode((string) ($row['options_json'] ?? ''), true) as $option) {
            if (is_array($option) && is_string($option['value'] ?? null) && $option['value'] !== '') {
                $options[$option['value']] = is_string($option['label'] ?? null) && $option['label'] !== '' ? $option['label'] : $option['value'];
            }
        }

        return new self(
            (int) $row['id'],
            (int) $row['group_id'],
            (string) $row['field_key'],
            (string) $row['name'],
            (string) $row['type'],
            (string) ($row['help_text'] ?? ''),
            !empty($rules['required']),
            max(0, (int) ($rules['max_length'] ?? 0)),
            is_numeric($rules['min'] ?? null) ? (float) $rules['min'] : null,
            is_numeric($rules['max'] ?? null) ? (float) $rules['max'] : null,
            $options,
            (int) ($row['sort_order'] ?? 0),
            !empty($row['is_public']),
            !empty($row['is_searchable']),
            !empty($row['is_exportable']),
            !empty($row['is_active']) && !empty($group['is_active']),
            $group['targets'] ?? [],
            ($group['display'] ?? '') === CustomFieldDefinitionRepository::DISPLAY_AFTER_CONTENT,
            !empty($row['is_active']),
        );
    }

    public function appliesTo(string $contentType): bool
    {
        return in_array($contentType, $this->targets, true);
    }

    /** @return array<string, int|float|bool> Regeln für `rules_json` und den Export */
    public function rules(): array
    {
        return array_filter([
            'required' => $this->required,
            'max_length' => $this->maxLength,
            'min' => $this->min,
            'max' => $this->max,
        ], static fn (mixed $value): bool => $value !== null && $value !== false && $value !== 0);
    }
}
