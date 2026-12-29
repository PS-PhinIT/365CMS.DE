<?php
/**
 * Feldgruppen und Felder lesen und pflegen (`custom_field_groups`, `custom_fields`, Schema v30).
 *
 * Schlüssel sind über alle Gruppen eindeutig. Schlüssel und Typ eines Feldes stehen nach dem Anlegen fest: Gespeicherte
 * Werte hängen am Schlüssel und sind nach dem Typ geprüft. Löschen entfernt nur die Definition, nie Werte an Inhalten.
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

use CMS\Database;
use CMS\Logger;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Slug;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldDefinitionRepository
{
    /** Kerntypen, an die sich Gruppen binden lassen; samt eigenen Inhaltstypen: targets(). @var array<string, string> */
    public const TARGETS = ['post' => 'Beiträge', 'page' => 'Seiten'];

    /** Bereiche mit eigener Tabelle (4.4.0): Felder ja, aber weder Kategorie- und Vorlagenbedingungen noch Ziel von Verknüpfungen. */
    public const FEATURE_TARGETS = ['download' => 'Downloads', 'kb_entry' => 'Wissensdatenbank'];

    public const DISPLAY_NONE = 'none';
    public const DISPLAY_AFTER_CONTENT = 'after_content';
    public const DISPLAYS = [
        self::DISPLAY_NONE => 'Nur über das Theme',
        self::DISPLAY_AFTER_CONTENT => 'Automatisch unter dem Inhalt',
    ];

    public const MAX_OPTIONS = 100;

    /** Spaltennamen der Inhalte: als Feldschlüssel gesperrt, damit Vorlagen und Schnittstellen sie nicht verwechseln. */
    private const RESERVED_KEYS = [
        'id', 'type', 'title', 'slug', 'content', 'excerpt', 'status', 'author', 'author_id', 'category', 'category_id', 'tags',
        'views', 'featured_image', 'meta_title', 'meta_description', 'post_template', 'page_template', 'post_meta_json',
        'page_meta_json', 'custom_fields_json', 'created_at', 'updated_at', 'published_at', 'planned_at', 'expires_at',
        'review_due_at', 'content_updated_at', 'trashed_at', 'trashed_by', 'previous_status', 'hide_title', 'allow_comments',
        'locale', 'url', 'v', 'fields',
    ];

    private static ?self $instance = null;

    /** @var array<int, array<string, mixed>>|null Gruppen-ID => Gruppe mit `fields` */
    private ?array $groups = null;

    private Database $db;
    private string $groupTable;
    private string $fieldTable;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->groupTable = $this->db->getPrefix() . 'custom_field_groups';
        $this->fieldTable = $this->db->getPrefix() . 'custom_fields';
    }

    public function forget(): void
    {
        $this->groups = null;
        CustomFieldReferences::getInstance()->forget();
    }

    /** @return array<string, string> Typ => Bezeichnung, wo sich Gruppen anzeigen lassen; auch inaktive Inhaltstypen */
    public static function targets(): array
    {
        return self::contentTargets() + self::FEATURE_TARGETS;
    }

    /** @return array<string, string> Beiträge, Seiten und eigene Inhaltstypen: mögliche Ziele einer Verknüpfung */
    public static function contentTargets(): array
    {
        $targets = self::TARGETS;
        foreach (ContentTypeRepository::getInstance()->all() as $type) {
            $targets[$type->key] ??= $type->label;
        }

        return $targets;
    }

    // ── Lesen ───────────────────────────────────────────────────────────────

    /**
     * Alle Gruppen samt Feldern in Anzeigereihenfolge.
     *
     * @return array<int, array{id:int, name:string, slug:string, targets:list<string>, display:string, locations:array{categories:list<string>, templates:list<string>, roles:list<string>}, sort_order:int, is_active:bool, fields:list<CustomFieldDefinition>}>
     */
    public function groups(): array
    {
        if ($this->groups !== null) {
            return $this->groups;
        }

        $groups = [];
        try {
            foreach ($this->db->get_results("SELECT * FROM {$this->groupTable} ORDER BY sort_order ASC, name ASC, id ASC") as $row) {
                $settings = json_decode((string) ($row->settings_json ?? ''), true);
                $display = is_array($settings) ? (string) ($settings['display'] ?? '') : '';
                $groups[(int) $row->id] = [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'slug' => (string) $row->slug,
                    'targets' => self::normalizeTargets(json_decode((string) ($row->target_types_json ?? ''), true)),
                    'display' => isset(self::DISPLAYS[$display]) ? $display : self::DISPLAY_NONE,
                    'locations' => CustomFieldLocation::normalize(is_array($settings) ? ($settings['locations'] ?? null) : null),
                    'sort_order' => (int) $row->sort_order,
                    'is_active' => !empty($row->is_active),
                    'fields' => [],
                ];
            }
            foreach ($groups === [] ? [] : $this->db->get_results("SELECT * FROM {$this->fieldTable} ORDER BY sort_order ASC, id ASC") as $row) {
                $groupId = (int) $row->group_id;
                if (isset($groups[$groupId])) {
                    $groups[$groupId]['fields'][] = CustomFieldDefinition::fromRow((array) $row, $groups[$groupId]);
                }
            }
        } catch (\Throwable $e) {
            // Tabellen fehlen (Datenbank-Update steht aus): Inhalte bleiben ohne eigene Felder benutzbar.
            Logger::instance()->withChannel('content.custom_fields')->warning('Definitionen der eigenen Felder nicht lesbar.', ['exception' => $e->getMessage()]);

            return $this->groups = [];
        }

        return $this->groups = $groups;
    }

    /** @return array<string, mixed>|null */
    public function group(int $id): ?array
    {
        return $this->groups()[$id] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function groupBySlug(string $slug): ?array
    {
        foreach ($this->groups() as $group) {
            if ($group['slug'] === $slug) {
                return $group;
            }
        }

        return null;
    }

    /** @return array<string, CustomFieldDefinition> Schlüssel => Definition, auch inaktive */
    public function fields(): array
    {
        $fields = [];
        foreach ($this->groups() as $group) {
            foreach ($group['fields'] as $field) {
                $fields[$field->key] = $field;
            }
        }

        return $fields;
    }

    public function field(int $id): ?CustomFieldDefinition
    {
        foreach ($this->fields() as $field) {
            if ($field->id === $id) {
                return $field;
            }
        }

        return null;
    }

    // ── Schreiben ───────────────────────────────────────────────────────────

    /**
     * @param array{name?:mixed, slug?:mixed, targets?:mixed, display?:mixed, locations?:mixed, sort_order?:mixed, is_active?:mixed} $input
     * @return array{success:bool, id?:int, error?:string}
     */
    public function saveGroup(int $id, array $input): array
    {
        $existing = $id > 0 ? $this->group($id) : null;
        if ($id > 0 && $existing === null) {
            return self::error('Diese Feldgruppe gibt es nicht mehr.');
        }
        $name = self::line($input['name'] ?? '', 150);
        if ($name === '') {
            return self::error('Bitte einen Namen für die Feldgruppe angeben.');
        }
        $targets = self::normalizeTargets($input['targets'] ?? []);
        if ($targets === []) {
            return self::error('Bitte mindestens einen Inhaltstyp auswählen.');
        }

        $display = self::line($input['display'] ?? '', 20);
        $locations = CustomFieldLocation::normalize($input['locations'] ?? null);
        $values = [
            'name' => $name,
            'target_types_json' => json_encode($targets, JSON_THROW_ON_ERROR),
            'settings_json' => json_encode(
                ['display' => isset(self::DISPLAYS[$display]) ? $display : self::DISPLAY_NONE] + ($locations !== CustomFieldLocation::EMPTY ? ['locations' => $locations] : []),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            ),
            'sort_order' => self::sortOrder($input['sort_order'] ?? 0),
            'is_active' => empty($input['is_active']) ? 0 : 1,
        ];
        if ($existing === null) {
            $values['slug'] = $this->freeGroupSlug(self::line($input['slug'] ?? '', 90) ?: $name);
        }

        return $this->write('custom_field_groups', $id, $values);
    }

    /**
     * @param array<string, mixed> $input name, key, type, help_text, required, max_length, min, max, options, sort_order,
     *                                    is_public, is_searchable, is_exportable, is_active und die Angaben aus
     *                                    CustomFieldSettings::KEYS; `options` als Text (`wert|Bezeichnung`
     *                                    je Zeile) oder Zuordnung Wert => Bezeichnung
     * @return array{success:bool, id?:int, error?:string}
     */
    public function saveField(int $id, int $groupId, array $input): array
    {
        $existing = $id > 0 ? $this->field($id) : null;
        if ($id > 0 && $existing === null) {
            return self::error('Dieses Feld gibt es nicht mehr.');
        }
        $groupId = $existing?->groupId ?? $groupId;
        if ($this->group($groupId) === null) {
            return self::error('Diese Feldgruppe gibt es nicht mehr.');
        }
        $name = self::line($input['name'] ?? '', 150);
        if ($name === '') {
            return self::error('Bitte eine Bezeichnung für das Feld angeben.');
        }

        $key = $existing?->key;
        $type = $existing?->type;
        if ($existing === null) {
            $key = strtolower(self::line($input['key'] ?? '', 80));
            $key = $key !== '' ? $key : self::keyFromName($name);
            $error = $this->keyError($key);
            if ($error !== null) {
                return self::error($error);
            }
            $type = self::line($input['type'] ?? '', 30);
            if (!CustomFieldTypes::isValid($type)) {
                return self::error('Bitte einen gültigen Feldtyp wählen.');
            }
        }

        $options = [];
        if (CustomFieldTypes::hasOptions((string) $type)) {
            $options = self::parseOptions($input['options'] ?? '');
            if ($options === []) {
                return self::error('Bitte mindestens eine Auswahlmöglichkeit angeben (eine je Zeile).');
            }
            if (count($options) > self::MAX_OPTIONS) {
                return self::error(sprintf('Höchstens %d Auswahlmöglichkeiten je Feld.', self::MAX_OPTIONS));
            }
        }

        $rules = [];
        if (!empty($input['required']) && $type !== CustomFieldTypes::BOOLEAN && CustomFieldTypes::hasValue((string) $type)) {
            $rules['required'] = true;
        }
        if (CustomFieldTypes::hasLength((string) $type) && (int) self::line($input['max_length'] ?? '', 10) > 0) {
            $rules['max_length'] = min(CustomFieldTypes::hardLimit((string) $type), (int) self::line($input['max_length'], 10));
        }
        if (CustomFieldTypes::isNumeric((string) $type)) {
            foreach (['min' => 'Mindestwert', 'max' => 'Höchstwert'] as $rule => $label) {
                $value = str_replace(',', '.', self::line($input[$rule] ?? '', 30));
                if ($value === '') {
                    continue;
                }
                if (preg_match('/^-?\d{1,15}(\.\d{1,6})?$/', $value) !== 1) {
                    return self::error($label . ': bitte eine Zahl angeben.');
                }
                $rules[$rule] = (float) $value;
            }
            if (isset($rules['min'], $rules['max']) && $rules['min'] > $rules['max']) {
                return self::error('Der Mindestwert darf nicht über dem Höchstwert liegen.');
            }
            if ($type === CustomFieldTypes::RANGE && !isset($rules['min'], $rules['max'])) {
                return self::error('Ein Schieberegler braucht Mindest- und Höchstwert.');
            }
        }

        $extra = CustomFieldSettings::normalize((string) $type, (string) $key, $input);
        if ($extra['error'] !== null) {
            return self::error($extra['error']);
        }
        $settings = $extra['settings'];
        if (isset($settings['default'])) {
            $draft = new CustomFieldDefinition(
                0, $groupId, (string) $key, 'Standardwert', (string) $type,
                maxLength: $rules['max_length'] ?? 0, min: $rules['min'] ?? null, max: $rules['max'] ?? null, options: $options, settings: $settings
            );
            $default = CustomFieldValidator::normalize($draft, $settings['default']);
            if ($default['error'] !== null) {
                return self::error(str_replace('Feld „Standardwert“', 'Standardwert', $default['error']));
            }
            if ($default['value'] === null) {
                unset($settings['default']);
            }
        }

        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
        $values = [
            'group_id' => $groupId,
            'name' => $name,
            'help_text' => self::line($input['help_text'] ?? '', 255) ?: null,
            'rules_json' => $rules !== [] ? json_encode($rules, $flags) : null,
            'options_json' => $options !== []
                ? json_encode(array_map(static fn (int|string $value, string $label): array => ['value' => (string) $value, 'label' => $label], array_keys($options), $options), $flags)
                : null,
            'settings_json' => $settings !== [] ? json_encode($settings, $flags) : null,
            'sort_order' => self::sortOrder($input['sort_order'] ?? 0),
            'is_public' => empty($input['is_public']) ? 0 : 1,
            'is_searchable' => empty($input['is_searchable']) ? 0 : 1,
            'is_exportable' => empty($input['is_exportable']) ? 0 : 1,
            'is_active' => empty($input['is_active']) ? 0 : 1,
        ];
        if ($existing === null) {
            $values += ['field_key' => $key, 'type' => $type];
        }

        return $this->write('custom_fields', $id, $values);
    }

    public function deleteField(int $id): bool
    {
        $deleted = $this->db->execute("DELETE FROM {$this->fieldTable} WHERE id = ?", [$id])->rowCount() > 0;
        $this->forget();

        return $deleted;
    }

    /** Gruppe samt Felddefinitionen löschen; die Werte an den Inhalten bleiben. */
    public function deleteGroup(int $id): bool
    {
        // Zuerst die Felder: Bricht der zweite Schritt ab, bleibt eine leere Gruppe statt verwaister Felder mit belegtem Schlüssel.
        $this->db->execute("DELETE FROM {$this->fieldTable} WHERE group_id = ?", [$id]);
        $deleted = $this->db->execute("DELETE FROM {$this->groupTable} WHERE id = ?", [$id])->rowCount() > 0;
        $this->forget();

        return $deleted;
    }

    /** Meldung, warum ein Schlüssel nicht verwendbar ist, sonst null. */
    public function keyError(string $key): ?string
    {
        if (preg_match(CustomFieldValueBag::KEY_PATTERN, $key) !== 1) {
            return 'Der Schlüssel darf nur Kleinbuchstaben, Ziffern und Unterstriche enthalten und muss mit einem Buchstaben beginnen (höchstens 60 Zeichen).';
        }
        if (in_array(preg_replace('/_en$/', '', $key), self::RESERVED_KEYS, true)) {
            return sprintf('Der Schlüssel „%s“ ist für das CMS reserviert.', $key);
        }
        if (isset($this->fields()[$key])) {
            return sprintf('Der Schlüssel „%s“ ist bereits vergeben.', $key);
        }

        return null;
    }

    /** @return array<string, string> Wert => Bezeichnung */
    public static function parseOptions(mixed $raw): array
    {
        $pairs = [];
        if (is_array($raw)) {
            foreach ($raw as $value => $label) {
                $pairs[] = [(string) $value, is_scalar($label) ? (string) $label : ''];
            }
        } else {
            foreach (preg_split('/\R/u', is_scalar($raw) ? (string) $raw : '') ?: [] as $line) {
                $pairs[] = array_pad(explode('|', $line, 2), 2, '');
            }
        }

        $options = [];
        foreach ($pairs as [$value, $label]) {
            $value = self::line($value, 100);
            if ($value !== '' && !isset($options[$value])) {
                $options[$value] = self::line($label, 150) ?: $value;
            }
        }

        return $options;
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $values
     * @return array{success:bool, id?:int, error?:string}
     */
    private function write(string $table, int $id, array $values): array
    {
        try {
            if ($id > 0) {
                $ok = $this->db->update($table, $values, ['id' => $id]);
            } else {
                $id = (int) $this->db->insert($table, $values);
                $ok = $id > 0;
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.custom_fields')->warning('Definition konnte nicht gespeichert werden.', ['table' => $table, 'exception' => $e->getMessage()]);
            $ok = false;
        }
        $this->forget();

        return $ok ? ['success' => true, 'id' => $id] : self::error('Speichern fehlgeschlagen. Bitte erneut versuchen.');
    }

    private function freeGroupSlug(string $source): string
    {
        $base = mb_substr(Slug::fromText($source), 0, 90) ?: 'feldgruppe';
        $slug = $base;
        for ($n = 2; $this->groupBySlug($slug) !== null; $n++) {
            $slug = $base . '-' . $n;
        }

        return $slug;
    }

    private static function keyFromName(string $name): string
    {
        $key = trim(str_replace('-', '_', Slug::fromText($name)), '_');

        return substr(preg_match('/^[a-z]/', $key) === 1 ? $key : 'feld_' . $key, 0, 60);
    }

    /** @return list<string> */
    private static function normalizeTargets(mixed $targets): array
    {
        return array_values(array_intersect(array_keys(self::targets()), is_array($targets) ? array_filter($targets, 'is_string') : []));
    }

    private static function sortOrder(mixed $value): int
    {
        return max(-100000, min(100000, is_scalar($value) ? (int) $value : 0));
    }

    private static function line(mixed $value, int $max): string
    {
        $value = is_scalar($value) ? (string) $value : '';

        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)), 0, $max);
    }

    /** @return array{success:false, error:string} */
    private static function error(string $message): array
    {
        return ['success' => false, 'error' => $message];
    }
}
