<?php
/**
 * Eigene Felder an Beiträgen und Seiten (V44-01): Formulareingaben übernehmen, Werte lesen und ausgeben, Text für Suche und
 * Revisionsvergleich, Werte für den Inhaltsaustausch.
 *
 * Regeln:
 * - Werte ohne aktive Definition bleiben beim Speichern, in Revisionen und beim Import erhalten, werden aber nie ausgegeben.
 * - Gelesen wird immer über CustomFieldValidator; `publicValues()` und die Suche berücksichtigen nur öffentliche Felder.
 * - Felder, die durch Ort (CustomFieldLocation) oder Bedingung (FieldConditions) ausgeblendet sind, behalten ihren gespeicherten
 *   Wert, sind nie Pflicht und werden nicht ausgegeben (V44-09).
 * - Die Werte gelten für alle Sprachfassungen eines Inhalts (Sprachwerte folgen mit dem Übersetzungsmodell, V44-02).
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\FieldConditions;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldService
{
    public const COLUMN = 'custom_fields_json';
    /** Formularfeld mit den Werten und Kennzeichen „Formular enthält die eigenen Felder“. */
    public const FIELD_VALUES = 'custom_fields';
    public const FIELD_PRESENT = 'custom_fields_present';
    /** Vorlage des Inhalts, wenn das Formular selbst keine Vorlagenauswahl hat. */
    public const FIELD_TEMPLATE = 'custom_fields_template';
    /** Rolle für `applyInput()`: Felder aller Rollen, etwa wenn die Werte schon geprüft in einer Arbeitsfassung stehen (4.5.0) */
    public const ALL_ROLES = '*';
    /** Rolle aus `actingAs()` */
    private static ?string $actingRole = null;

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
     * Aktive Gruppen mit aktiven Feldern für einen Inhaltstyp, mit `$role` nur die Gruppen für diese Rolle.
     *
     * @return list<array{id:int, name:string, locations:array{categories:list<string>, templates:list<string>, roles:list<string>}, fields:list<CustomFieldDefinition>}>
     */
    public function editorGroups(string $contentType, ?string $role = null): array
    {
        $groups = [];
        foreach ($this->repository->groups() as $group) {
            if (!CustomFieldLocation::matches($group['locations'], ['categories' => null, 'template' => null], $role)) {
                continue;
            }
            $fields = array_values(array_filter($group['fields'], static fn (CustomFieldDefinition $field): bool => $field->active && $field->appliesTo($contentType)));
            if ($fields !== []) {
                $groups[] = ['id' => $group['id'], 'name' => $group['name'], 'locations' => $group['locations'], 'fields' => $fields];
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
     * @param ?string $role         Rolle des Kontos; Vorgabe: angemeldetes Konto; `ALL_ROLES`: ohne Beschränkung auf eine Rolle
     * @return array{json: ?string, error: ?string}
     */
    public function applyInput(string $contentType, array $post, ?string $storedJson, bool $enforceRequired = false, bool $lenient = false, ?string $role = null): array
    {
        $bag = CustomFieldValueBag::fromJson($storedJson);
        if ((string) (is_scalar($post[self::FIELD_PRESENT] ?? null) ? $post[self::FIELD_PRESENT] : '') !== '1' || !$bag->readable()) {
            return ['json' => $storedJson, 'error' => null];
        }

        $input = is_array($post[self::FIELD_VALUES] ?? null) ? $post[self::FIELD_VALUES] : [];
        $fields = array_merge(...array_column($this->editorGroups($contentType, $role === self::ALL_ROLES ? null : ($role ?? self::currentRole())), 'fields'));
        $fields = array_values(array_filter($fields, static fn (CustomFieldDefinition $field): bool => CustomFieldTypes::hasValue($field->type)));
        $before = $bag->all();
        $errors = [];
        foreach ($fields as $field) {
            if (array_key_exists($field->key, $input)) {
                $result = CustomFieldValidator::normalize($field, $input[$field->key]);
                if ($result['error'] === null) {
                    $bag->set($field->key, $result['value']);
                } else {
                    $errors[$field->key] = $result['error'];
                }
            }
        }

        // Erst mit allen Eingaben steht fest, welche Felder sichtbar sind.
        $visible = $this->visibleFields($contentType, CustomFieldLocation::context($contentType, $post + self::templateFallback($contentType, $post)), $bag->all());
        foreach ($fields as $field) {
            if (!($visible[$field->key] ?? true)) {
                $bag->set($field->key, $before[$field->key] ?? null);
                continue;
            }
            if (isset($errors[$field->key]) && !$lenient) {
                return ['json' => $storedJson, 'error' => $errors[$field->key]];
            }
            if ($enforceRequired && $field->required && CustomFieldValidator::normalize($field, $bag->get($field->key), true)['value'] === null) {
                return ['json' => $storedJson, 'error' => sprintf('Bitte das Pflichtfeld „%s“ ausfüllen.', $field->name)];
            }
        }

        if (!$bag->fits()) {
            return ['json' => $storedJson, 'error' => $lenient ? null : 'Die eigenen Felder sind zusammen zu groß (höchstens 1 MB). Bitte lange Texte kürzen.'];
        }

        return ['json' => $bag->toJson(), 'error' => null];
    }

    /**
     * Name des ersten leeren Pflichtfelds eines gespeicherten Inhalts oder null (4.4.4, Sammel-Veröffentlichen).
     *
     * @param array<string, mixed> $row Zeile mit `id`, `category_id`, Vorlage und `custom_fields_json`
     */
    public function missingRequired(string $contentType, array $row): ?string
    {
        $bag = CustomFieldValueBag::fromJson(isset($row['custom_fields_json']) ? (string) $row['custom_fields_json'] : null);
        $visible = $this->visibleFields($contentType, CustomFieldLocation::context($contentType, $row), $bag->all());
        foreach (array_merge(...array_column($this->editorGroups($contentType, self::currentRole()), 'fields')) as $field) {
            if ($field->required && CustomFieldTypes::hasValue($field->type) && ($visible[$field->key] ?? true)
                && CustomFieldValidator::normalize($field, $bag->get($field->key), true)['value'] === null) {
                return $field->name;
            }
        }

        return null;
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

    /**
     * Feldwerte zum Vergleichen (4.5.0): Eingabe und gespeicherter Wert ergeben dasselbe, leere Felder entfallen.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function comparable(string $contentType, array $values): array
    {
        foreach ($values === [] ? [] : $this->valueFields($contentType) as $field) {
            if (array_key_exists($field->key, $values)) {
                $result = CustomFieldValidator::normalize($field, $values[$field->key]);
                $values[$field->key] = $result['error'] === null ? $result['value'] : $values[$field->key];
            }
        }

        return array_filter($values, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /**
     * Eingaben ohne Felder, die das angemeldete Konto nicht bearbeiten darf (4.5.0).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function permittedInput(string $contentType, array $input): array
    {
        return array_intersect_key($input, array_column($this->valueFields($contentType, self::currentRole()), 'key', 'key'));
    }

    /**
     * Werte, die das angemeldete Konto nicht sehen darf (4.5.0). Offen sind nur Felder, deren Gruppe für seine Rolle gilt, auch wenn Feld
     * oder Gruppe abgeschaltet sind. Bei einem gelöschten Feld weiß niemand mehr, für wen es gedacht war.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function hiddenValues(array $values): array
    {
        foreach ($values === [] ? [] : $this->repository->groups() as $group) {
            if (CustomFieldLocation::matches($group['locations'], ['categories' => null, 'template' => null], self::currentRole())) {
                $values = array_diff_key($values, array_column($group['fields'], 'key', 'key'));
            }
        }

        return $values;
    }

    /**
     * Unterschiede zweier Stände (4.5.0) für das angemeldete Konto. Von Feldern, die es nicht sehen darf, steht nur da, dass sie sich
     * unterscheiden.
     *
     * @return list<array{key: string, label: string, before: string, after: string}>
     */
    public function changes(string $contentType, ?string $beforeJson, ?string $afterJson): array
    {
        [$before, $after] = [$this->describe($beforeJson), $this->describe($afterJson)];
        [$old, $new] = array_map($this->formValues(...), [$beforeJson, $afterJson]);
        $hidden = $this->hiddenValues($old + $new);
        $formal = $this->formalChanges($contentType, $old, $new, $before, $after);
        $changes = [];
        $hiddenChange = false;
        foreach ($after + $before as $key => $field) {
            $change = ['key' => (string) $key, 'label' => 'Feld: ' . $field['label'], 'before' => $before[$key]['text'] ?? '', 'after' => $after[$key]['text'] ?? ''];
            if ($change['before'] === $change['after']) {
                if (!isset($formal[$key])) {
                    continue;
                }
                [$change['before'], $change['after']] = ['', (string) __('content_drafts.diff.formal')];
            }
            if (array_key_exists($key, $hidden)) {
                $hiddenChange = true;
            } else {
                $changes[] = $change;
            }
        }

        return $hiddenChange ? [...$changes, ['key' => '', 'label' => 'Eigene Felder', 'before' => '', 'after' => (string) __('content_drafts.hidden_fields')]] : $changes;
    }

    /**
     * Felder, deren Wert sich unterscheidet, obwohl ihr lesbarer Text gleich ist, etwa durch Fettschrift (4.5.0).
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @param array<string, array{label: string, text: string}> $before aus `describe()`
     * @param array<string, array{label: string, text: string}> $after
     * @return array<array-key, string> Schlüssel => Name
     */
    public function formalChanges(string $contentType, array $old, array $new, array $before, array $after): array
    {
        [$old, $new] = [$this->comparable($contentType, $old), $this->comparable($contentType, $new)];

        // Lose verglichen: In der Datenbank steht 5, aus dem Formular kommt „5“.
        $changed = array_filter(array_keys($old + $new), static fn (int|string $key): bool => ($old[$key] ?? null) != ($new[$key] ?? null) && ($before[$key]['text'] ?? '') === ($after[$key]['text'] ?? ''));
        $fields = $changed !== [] ? $this->repository->fields() : [];

        return array_combine($changed, array_map(static fn (int|string $key): string => isset($fields[$key]) ? $fields[$key]->name : (string) $key, $changed));
    }

    /**
     * Geprüfte Werte samt Leerungen (4.5.0): Ein geleertes Feld steht mit leerem Wert da, sonst gälte es als „nicht angefasst“.
     *
     * @param array<string, mixed> $touched Felder, die Eingabe oder früherer Stand nennen
     * @return array<string, mixed>
     */
    public function valuesWithBlanks(string $contentType, ?string $json, array $touched): array
    {
        $values = $this->formValues($json);
        $known = array_column($this->valueFields($contentType), 'key', 'key');

        return $values + array_fill_keys(array_keys(array_intersect_key($touched, $known)), '');
    }

    /**
     * Gespeicherter Stand mit anderen Werten; leere entfernen das Feld. Unlesbarer Bestand bleibt, wie er ist.
     *
     * @param array<string, mixed> $values
     */
    public function withValues(?string $json, array $values): ?string
    {
        $bag = CustomFieldValueBag::fromJson($json);
        if (!$bag->readable()) {
            return $json;
        }
        foreach ($values as $key => $value) {
            $bag->set((string) $key, $value === '' || $value === [] ? null : $value);
        }

        return $bag->toJson();
    }

    /**
     * Gespeicherter Stand mit den Werten einer Arbeitsfassung und den Eingaben darüber, als Grundlage für `applyInput()` (4.5.0). Werte
     * anderer Rollen kommen so aus der Fassung, und geprüft wird danach nur, was die eigene Rolle bearbeitet.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $draft Feldwerte der Fassung mit `custom_fields`; null: keine Fassung, der Stand bleibt
     */
    public function draftJson(string $contentType, array $post, ?string $storedJson, ?array $draft): ?string
    {
        if ($draft === null) {
            return $storedJson;
        }
        $values = is_array($draft[self::FIELD_VALUES] ?? null) ? $draft[self::FIELD_VALUES] : [];

        return $this->applyInput($contentType, $post, $this->withValues($storedJson, $values), false, true, self::ALL_ROLES)['json'];
    }

    /** @return list<CustomFieldDefinition> aktive Felder mit Wert, mit `$role` nur die dieser Rolle */
    private function valueFields(string $contentType, ?string $role = null): array
    {
        $fields = array_merge(...array_column($this->editorGroups($contentType, $role), 'fields'));

        return array_values(array_filter($fields, static fn (CustomFieldDefinition $field): bool => CustomFieldTypes::hasValue($field->type)));
    }

    /** @return array<string, string> Standardwerte für einen neuen Inhalt */
    public function defaults(string $contentType): array
    {
        $defaults = [];
        foreach ($this->editorGroups($contentType) as $group) {
            foreach ($group['fields'] as $field) {
                if ($field->text('default') !== '') {
                    $defaults[$field->key] = $field->text('default');
                }
            }
        }

        return $defaults;
    }

    /**
     * Welche aktiven Felder eines Inhalts sind nach Ort und Bedingung sichtbar? Ein Feld einer nicht passenden Gruppe zählt für
     * die Bedingungen anderer Felder als leer.
     *
     * @param array{categories: ?list<int>, template: ?string} $context
     * @param array<string, mixed> $values
     * @return array<string, bool>
     */
    public function visibleFields(?string $contentType, array $context, array $values): array
    {
        $visible = [];
        $conditions = [];
        $relevant = false;
        foreach ($this->repository->groups() as $group) {
            $matches = CustomFieldLocation::matches($group['locations'], $context);
            foreach ($group['fields'] as $field) {
                if (!$field->active || ($contentType !== null && !$field->appliesTo($contentType))) {
                    continue;
                }
                if (!$matches) {
                    $visible[$field->key] = false;
                    unset($values[$field->key]);
                    continue;
                }
                $conditions[$field->key] = $field->conditions();
                $relevant = $relevant || $conditions[$field->key] !== null;
            }
        }

        return $visible + ($relevant ? FieldConditions::visible($conditions, $values) : array_map(static fn (): bool => true, $conditions));
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private static function templateFallback(string $contentType, array $post): array
    {
        return is_string($post[self::FIELD_TEMPLATE] ?? null) ? [$contentType . '_template' => $post[self::FIELD_TEMPLATE]] : [];
    }

    /**
     * Ohne Anmeldung mit den Feldern einer Rolle arbeiten: Im Cron handelt ein Release-Paket für das Konto, das den Termin gesetzt hat (4.5.1).
     *
     * @internal
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function actingAs(string $role, \Closure $work): mixed
    {
        [$before, self::$actingRole] = [self::$actingRole, $role];
        try {
            return $work();
        } finally {
            self::$actingRole = $before;
        }
    }

    private static function currentRole(): ?string
    {
        if (self::$actingRole !== null) {
            return self::$actingRole;
        }
        try {
            $role = \CMS\Auth::instance()->getCurrentUser()->role ?? null;
        } catch (\Throwable) {
            $role = null;
        }

        return is_string($role) && $role !== '' ? $role : null;
    }

    /** @return list<string> Schlüssel mit Wert, für die es keine Definition an diesem Inhaltstyp gibt (Hinweis im Editor) */
    public function unknownKeys(?string $json, ?string $contentType = null): array
    {
        $known = array_filter($this->repository->fields(), static fn (CustomFieldDefinition $field): bool => $contentType === null || $field->appliesTo($contentType));

        return array_values(array_map('strval', array_keys(array_diff_key(CustomFieldValueBag::fromJson($json)->all(), $known))));
    }

    // ── Ausgabe ─────────────────────────────────────────────────────────────

    /**
     * Geprüfter Wert eines öffentlichen, sichtbaren Feldes oder null. Mit `$contentType` nur, wenn die Gruppe für ihn gilt.
     *
     * @param array<string, mixed> $row Zeile des Inhalts mit Kategorie und Vorlage, soweit vorhanden
     */
    public function publicValue(?string $json, string $key, ?string $contentType = null, array $row = [], string $locale = 'de'): string|int|float|bool|array|null
    {
        $entry = $this->publicValues($json, $contentType, $row, $locale, $key)[$key] ?? null;

        return $entry !== null ? $this->themeValue($entry['field'], $entry['value'], $locale) : null;
    }

    /**
     * Alle öffentlichen Werte in Anzeigereihenfolge. Verweise auf nicht öffentliche Ziele fehlen.
     *
     * @param array<string, mixed> $row Zeile des Inhalts mit Kategorie und Vorlage, soweit vorhanden
     * @param ?string $only nur dieses Feld prüfen und zurückgeben
     * @return array<string, array{field: CustomFieldDefinition, value: string|int|float|bool|list<string>}>
     */
    public function publicValues(?string $json, ?string $contentType = null, array $row = [], string $locale = 'de', ?string $only = null): array
    {
        $raw = CustomFieldValueBag::fromJson($json)->all();
        if ($raw === [] || ($only !== null && !isset($raw[$only]))) {
            return [];
        }
        $visible = $this->visibleFields($contentType, CustomFieldLocation::context($contentType, $row), $raw);
        $values = [];
        foreach ($this->repository->fields() as $key => $field) {
            if (($only !== null && $key !== $only) || !self::isPublic($field, $contentType) || !isset($raw[$key]) || !($visible[$key] ?? true)) {
                continue;
            }
            $value = CustomFieldValidator::stored($field, $raw[$key]);
            if ($value !== null && CustomFieldTypes::isReference($field->type)) {
                $public = array_map('strval', array_keys(CustomFieldReferences::getInstance()->links((array) $value, $locale)));
                $value = is_array($value) ? ($public !== [] ? $public : null) : ($public[0] ?? null);
            }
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
     * Wert für Themes: beim Seitenlink die Adresse, sonst der gespeicherte Wert.
     *
     * @param string|int|float|bool|list<string> $value
     */
    public function themeValue(CustomFieldDefinition $field, string|int|float|bool|array $value, string $locale = 'de'): string|int|float|bool|array|null
    {
        return $field->type === CustomFieldTypes::PAGE_LINK
            ? (CustomFieldReferences::getInstance()->links([(string) $value], $locale)[(string) $value]['url'] ?? null)
            : $value;
    }

    /**
     * Escaptes HTML eines geprüften Werts.
     *
     * @param string|int|float|bool|list<string> $value
     */
    public function valueHtml(CustomFieldDefinition $field, string|int|float|bool|array $value, string $locale = 'de'): string
    {
        return CustomFieldRenderer::html($field, $value, $locale);
    }

    /**
     * Wert als reiner Text (Anzeige, Suche).
     *
     * @param string|int|float|bool|list<string> $value
     */
    public function valueText(CustomFieldDefinition $field, string|int|float|bool|array $value, string $locale = 'de'): string
    {
        return CustomFieldRenderer::text($field, $value, $locale);
    }

    /**
     * Liste der Gruppen mit „Automatisch unter dem Inhalt“ als HTML.
     *
     * @param array<string, array{field: CustomFieldDefinition, value: string|int|float|bool|list<string>}> $values
     */
    public function listHtml(array $values, string $locale = 'de'): string
    {
        return CustomFieldRenderer::list($values, $this->repository->fields(), $locale);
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

    /** Text der öffentlichen Felder mit „in der Suche“. @param array<string, mixed> $row */
    public function searchText(?string $json, string $locale = 'de', ?string $contentType = null, array $row = []): string
    {
        $parts = [];
        foreach ($this->publicValues($json, $contentType, $row, $locale) as ['field' => $field, 'value' => $value]) {
            if ($field->searchable && CustomFieldTypes::isSearchable($field->type)) {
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
                'text' => $field !== null && $value !== null ? CustomFieldRenderer::text($field, $value, 'de', true) : (is_array($raw) ? implode(', ', $raw) : (string) json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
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
            } elseif (CustomFieldTypes::isReference($fields[$key]->type)) {
                $bag->set($key, self::mapReferences($bag->get($key), static fn (string $reference): ?string => CustomFieldReferences::getInstance()->portable($reference)));
            }
        }

        return $bag->toJson();
    }

    /**
     * Werte aus einem Exportpaket über den Bestand legen. Bekannte Felder werden geprüft (Ungültiges entfällt), Werte ohne
     * Definition bleiben für eine spätere Definition erhalten, Felder außerhalb des Pakets behalten ihren Wert. Benutzer folgen
     * der Zuordnung der Autoren; ohne Zuordnung entfällt der Verweis, statt auf ein fremdes Konto zu zeigen.
     */
    public function importJson(?string $importedJson, ?string $storedJson, ?ImportContext $context = null): ?string
    {
        $stored = CustomFieldValueBag::fromJson($storedJson);
        if (!$stored->readable()) {
            return $storedJson;
        }
        $fields = $this->repository->fields();
        foreach (CustomFieldValueBag::fromJson($importedJson)->all() as $key => $raw) {
            $field = $fields[$key] ?? null;
            if ($field?->type === CustomFieldTypes::USER) {
                $raw = self::mapReferences($raw, static function (string $reference) use ($context): ?string {
                    $mapped = (int) ($context->authorMap[(int) substr($reference, 5)] ?? 0);

                    return $mapped > 0 ? 'user:' . $mapped : null;
                });
            }
            $result = $field !== null ? CustomFieldValidator::normalize($field, $raw) : ['value' => $raw, 'error' => null];
            if ($result['error'] === null && $result['value'] !== null) {
                $stored->set($key, $result['value']);
            }
        }

        return $stored->fits() ? $stored->toJson() : $storedJson;
    }

    /** @param callable(string): ?string $map */
    private static function mapReferences(mixed $value, callable $map): string|array|null
    {
        if (!is_array($value)) {
            return is_string($value) ? $map($value) : null;
        }
        $mapped = array_values(array_filter(array_map(static fn (mixed $entry): ?string => is_string($entry) ? $map($entry) : null, $value)));

        return $mapped !== [] ? $mapped : null;
    }
}
