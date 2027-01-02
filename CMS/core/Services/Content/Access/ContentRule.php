<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eine Bereichsregel (4.6.1), wie sie in `role_content_rules` steht. Ist ein Wert nicht lesbar, deckt die Regel nichts ab, zählt aber als
 * vorhanden: Ein Schaden an den Daten schränkt ein und öffnet nie.
 */
final readonly class ContentRule
{
    public const MODE_ALL = 'all';
    public const MODE_SELECTED = 'selected';

    /**
     * @param list<string> $actions samt `view`, sobald eine andere Aktion außer `create` dabei ist
     * @param list<string>|null $locales null = alle Sprachen
     * @param list<string>|null $fields null = alle Feldgruppen
     * @param list<int> $categoryIds gewählte Kategorien ohne Unterkategorien
     */
    private function __construct(
        public int $id,
        public string $role,
        public string $contentType,
        public string $name,
        public string $categoryMode,
        public bool $includeChildren,
        public bool $includeUncategorized,
        public bool $ownOnly,
        public array $actions,
        public ?array $locales,
        public ?array $fields,
        public int $version,
        public array $categoryIds,
        public bool $valid,
        public string $updatedAt,
    ) {
    }

    /** @param list<int> $categoryIds */
    public static function fromRow(object $row, array $categoryIds): self
    {
        $mode = (string) $row->category_mode;
        $locales = self::names($row->locales_json);
        $fields = self::names($row->fields_json);

        return new self(
            (int) $row->id,
            (string) $row->role,
            (string) $row->content_type,
            (string) $row->name,
            $mode,
            (int) $row->include_children === 1,
            (int) $row->include_uncategorized === 1,
            // Jeder andere Wert als 0 schränkt ein.
            (int) $row->own_only !== 0,
            self::withView(array_values(array_intersect(ContentRights::ACTIONS, array_map(trim(...), explode(',', (string) $row->actions))))),
            $locales === false ? [] : $locales,
            $fields === false ? [] : $fields,
            (int) $row->version,
            $categoryIds,
            $locales !== false && $fields !== false && in_array($mode, [self::MODE_ALL, self::MODE_SELECTED], true),
            (string) $row->updated_at,
        );
    }

    /**
     * Jede Aktion außer „anlegen“ schließt „ansehen“ ein.
     *
     * @param list<string> $actions
     * @return list<string>
     */
    public static function withView(array $actions): array
    {
        return array_diff($actions, [ContentRights::CREATE]) === [] || in_array(ContentRights::VIEW, $actions, true) ? $actions : [ContentRights::VIEW, ...$actions];
    }

    /**
     * Erlaubt die Regel Aktion, Sprache und Feldgruppe? Sprache und Feld begrenzen nur Anlegen, Bearbeiten und Veröffentlichen.
     *
     * @return string|null Kennung des Grunds, null = erlaubt
     */
    public function refusal(string $action, ?string $locale, ?string $fieldGroup): ?string
    {
        if (!in_array($action, $this->actions, true)) {
            return RightsDecision::ACTION;
        }
        if (!in_array($action, ContentRights::WRITING, true)) {
            return null;
        }
        if ($locale !== null && $this->locales !== null && !in_array($locale, $this->locales, true)) {
            return RightsDecision::LOCALE;
        }

        return $fieldGroup === null || $this->writes($fieldGroup) ? null : RightsDecision::FIELD;
    }

    /** `custom` erlaubt alle Gruppen eigener Felder, `custom:<slug>` eine. */
    public function writes(string $fieldGroup): bool
    {
        return $this->fields === null || in_array($fieldGroup, $this->fields, true)
            || (str_starts_with($fieldGroup, ContentRights::FIELD_CUSTOM . ':') && in_array(ContentRights::FIELD_CUSTOM, $this->fields, true));
    }

    /** @return list<string>|null|false null = ohne Einschränkung, false = nicht lesbar */
    private static function names(?string $json): array|null|false
    {
        if ($json === null) {
            return null;
        }
        $names = json_decode($json, true);

        return is_array($names) && array_is_list($names) && array_filter($names, is_string(...)) === $names ? $names : false;
    }
}
