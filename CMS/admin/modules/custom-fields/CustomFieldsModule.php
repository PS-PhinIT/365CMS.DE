<?php
declare(strict_types=1);

/**
 * Eigene Felder – Admin-Modul (4.4.0, V44-01): Feldgruppen und Felder für Beiträge und Seiten pflegen.
 *
 * Datenzugriff über CustomFieldDefinitionRepository. Löschen entfernt nur Definitionen; gespeicherte Werte bleiben an den
 * Inhalten und erscheinen wieder, wenn ein Feld mit demselben Schlüssel und passendem Typ angelegt wird.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\CacheManager;
use CMS\Database;
use CMS\Http\BulkAction;
use CMS\Services\Content\CustomFields\CustomFieldDefinition;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\CustomFields\CustomFieldLocation;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\Content\CustomFields\CustomFieldValidator;
use CMS\Services\UserService;
use CMS\ThemeManager;

final class CustomFieldsModule
{
    public const ROUTE = '/admin/custom-fields';
    public const ACTIONS = ['save_group', 'delete_group', 'save_field', 'delete_field', 'bulk_groups', 'bulk_fields'];
    private const REINDEX_HINT = ' Damit die Suche den neuen Stand kennt, bitte unter „Suchindex“ neu aufbauen.';

    /** Formularwerte der Angaben aus CustomFieldSettings. */
    private const EMPTY_SETTINGS = [
        'width' => '', 'placeholder' => '', 'prefix' => '', 'suffix' => '', 'default' => '', 'message' => '', 'step' => '',
        'sources' => [], 'multiple' => false, 'teaser' => false, 'conditions' => [],
    ];

    private CustomFieldDefinitionRepository $repository;

    public function __construct(?CustomFieldDefinitionRepository $repository = null)
    {
        $this->repository = $repository ?? CustomFieldDefinitionRepository::getInstance();
    }

    /** @param array<string, string|int|null> $query */
    public static function url(array $query = []): string
    {
        $query = array_filter($query, static fn ($value): bool => $value !== null && $value !== '' && $value !== 0);

        return self::ROUTE . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    /** @return array<string, mixed> */
    public function getListData(): array
    {
        return ['view' => 'list', 'groups' => $this->repository->groups(), 'bulk' => self::groupBulkAction()];
    }

    /** @return array<string, mixed>|null null = Gruppe existiert nicht */
    public function getGroupData(int $id): ?array
    {
        $group = $id > 0 ? $this->repository->group($id) : [
            'id' => 0, 'name' => '', 'slug' => '', 'targets' => ['post'], 'display' => CustomFieldDefinitionRepository::DISPLAY_NONE,
            'locations' => CustomFieldLocation::EMPTY, 'sort_order' => 0, 'is_active' => true, 'fields' => [],
        ];

        return $group !== null ? ['view' => 'group', 'group' => $group, 'places' => self::places(), 'bulk' => self::fieldBulkAction()] : null;
    }

    /** @return array<string, mixed>|null null = Feld oder Gruppe existiert nicht */
    public function getFieldData(int $id, int $groupId): ?array
    {
        $field = $id > 0 ? $this->repository->field($id) : null;
        $group = $this->repository->group($field?->groupId ?? $groupId);
        if ($group === null || ($id > 0 && $field === null)) {
            return null;
        }

        return [
            'view' => 'field',
            'group' => $group,
            'values' => $field !== null ? self::fieldValues($field) : [
                'id' => 0, 'name' => '', 'key' => '', 'type' => 'text', 'help_text' => '', 'required' => false, 'max_length' => '',
                'min' => '', 'max' => '', 'options' => '', 'sort_order' => (count($group['fields']) + 1) * 10,
                'is_public' => true, 'is_searchable' => false, 'is_exportable' => true, 'is_active' => true,
            ] + self::EMPTY_SETTINGS,
            'condition_fields' => $this->conditionFields($field->key ?? ''),
            'usage' => $field !== null ? $this->usage($field->key) : 0,
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post): array
    {
        $action = is_string($post['action'] ?? null) ? $post['action'] : '';
        if (!in_array($action, self::ACTIONS, true)) {
            return ['success' => false, 'error' => 'Unbekannte Aktion.'];
        }
        $id = is_scalar($post['id'] ?? null) ? max(0, (int) $post['id']) : 0;
        $groupId = is_scalar($post['group_id'] ?? null) ? max(0, (int) $post['group_id']) : 0;

        return match ($action) {
            'save_group' => $this->saveGroup($id, $post),
            'save_field' => $this->saveField($id, $groupId, $post),
            'delete_group' => $this->deleteGroup($id),
            'delete_field' => $this->deleteField($id),
            'bulk_groups' => $this->bulkGroups($post),
            'bulk_fields' => $this->bulkFields($post),
        };
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function saveGroup(int $id, array $post): array
    {
        $result = $this->repository->saveGroup($id, $post);
        if (!$result['success']) {
            $data = $this->getGroupData($id) ?? (array) $this->getGroupData(0);
            foreach (['name', 'display', 'sort_order'] as $key) {
                $data['group'][$key] = is_scalar($post[$key] ?? null) ? (string) $post[$key] : '';
            }
            $data['group']['locations'] = is_array($post['locations'] ?? null) ? $post['locations'] : [];
            $data['group']['targets'] = is_array($post['targets'] ?? null) ? $post['targets'] : [];
            $data['group']['is_active'] = !empty($post['is_active']);

            return $this->inline($result, $data);
        }
        $groupId = (int) ($result['id'] ?? 0);
        $this->changed($id > 0 ? 'custom_field_group.update' : 'custom_field_group.create', 'custom_field_groups', $groupId, (string) ($this->repository->group($groupId)['name'] ?? ''));

        return [
            'success' => true,
            'message' => $id > 0 ? 'Feldgruppe gespeichert.' . self::REINDEX_HINT : 'Feldgruppe angelegt. Jetzt die ersten Felder hinzufügen.',
            '__redirect' => self::url(['action' => 'group', 'id' => $groupId]),
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function saveField(int $id, int $groupId, array $post): array
    {
        $before = $id > 0 ? $this->repository->field($id) : null;
        $result = $this->repository->saveField($id, $groupId, $post);
        if (!$result['success']) {
            $data = $this->getFieldData($id, $groupId);
            if ($data === null) {
                return $result + ['__redirect' => self::url()];
            }
            foreach ($data['values'] as $key => $value) {
                if (is_bool($value)) {
                    $data['values'][$key] = !empty($post[$key]);
                } elseif (is_array($value)) {
                    $data['values'][$key] = is_array($post[$key] ?? null) ? $post[$key] : [];
                } elseif ($key !== 'id' && ($id === 0 || ($key !== 'key' && $key !== 'type'))) {
                    $data['values'][$key] = is_scalar($post[$key] ?? null) ? (string) $post[$key] : '';
                }
            }

            return $this->inline($result, $data);
        }

        $field = $this->repository->field((int) ($result['id'] ?? 0));
        $this->changed($id > 0 ? 'custom_field.update' : 'custom_field.create', 'custom_fields', (int) ($result['id'] ?? 0), $field->key ?? '');
        $searchable = static fn (?CustomFieldDefinition $definition): bool => $definition !== null && $definition->active && $definition->public && $definition->searchable;
        // Bei durchsuchbaren Feldern ändern auch neue Regeln oder Auswahltexte den Indextext.
        $reindex = $before !== null && ($searchable($before) || $searchable($field));

        return [
            'success' => true,
            'message' => ($id > 0 ? 'Feld gespeichert.' : 'Feld angelegt.') . ($reindex ? self::REINDEX_HINT : ''),
            '__redirect' => self::url(['action' => 'group', 'id' => $field->groupId ?? $groupId]),
        ];
    }

    /** @return array<string, mixed> */
    private function deleteGroup(int $id): array
    {
        $group = $this->repository->group($id);
        if ($group === null || !$this->repository->deleteGroup($id)) {
            return ['success' => false, 'error' => 'Diese Feldgruppe gibt es nicht mehr.', '__redirect' => self::url()];
        }
        $this->changed('custom_field_group.delete', 'custom_field_groups', $id, $group['name']);

        return ['success' => true, 'message' => 'Feldgruppe gelöscht. Gespeicherte Werte bleiben an den Inhalten erhalten.' . self::REINDEX_HINT, '__redirect' => self::url()];
    }

    /** @return array<string, mixed> */
    private function deleteField(int $id): array
    {
        $field = $this->repository->field($id);
        if ($field === null || !$this->repository->deleteField($id)) {
            return ['success' => false, 'error' => 'Dieses Feld gibt es nicht mehr.', '__redirect' => self::url()];
        }
        $this->changed('custom_field.delete', 'custom_fields', $id, $field->key);

        return [
            'success' => true,
            'message' => 'Feld gelöscht. Gespeicherte Werte bleiben an den Inhalten erhalten.' . ($field->searchable ? self::REINDEX_HINT : ''),
            '__redirect' => self::url(['action' => 'group', 'id' => $field->groupId]),
        ];
    }

    /** 4.5.1: Mehrfachauswahl der Feldgruppen. */
    public static function groupBulkAction(): BulkAction
    {
        return new BulkAction('fieldGroupsBulk', [
            'delete' => [
                'label' => 'Löschen', 'danger' => true, 'question' => ['Eine Feldgruppe löschen?', '%d Feldgruppen löschen?'],
                'done' => ['Eine Feldgruppe gelöscht.' . self::REINDEX_HINT, '%d Feldgruppen gelöscht.' . self::REINDEX_HINT],
                'warning' => 'Die Gruppen und ihre Felder werden gelöscht. Gespeicherte Werte bleiben an den Inhalten, erscheinen aber weder im Editor noch auf der Website.',
            ],
        ]);
    }

    /** 4.5.1: Mehrfachauswahl der Felder einer Gruppe. */
    public static function fieldBulkAction(): BulkAction
    {
        return new BulkAction('fieldsBulk', [
            'delete' => [
                'label' => 'Löschen', 'done' => ['Ein Feld gelöscht.', '%d Felder gelöscht.'], 'danger' => true,
                'question' => ['Ein Feld löschen?', '%d Felder löschen?'],
                'warning' => 'Gespeicherte Werte bleiben an den Inhalten, erscheinen aber weder im Editor noch auf der Website.',
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function bulkGroups(array $post): array
    {
        return self::groupBulkAction()->handle($post, fn (string $id): array => $this->deleteGroup((int) $id), [
            'name' => fn (string $id): string => (string) ($this->repository->group((int) $id)['name'] ?? ''),
            'preview' => fn (array $ids): array => ['columns' => [], 'rows' => array_map(function (string $id): array {
                $group = $this->repository->group((int) $id);
                $fields = array_map(static fn (CustomFieldDefinition $field): string => $field->name, $group['fields'] ?? []);

                return [
                    'id' => $id,
                    'cells' => [(string) ($group['name'] ?? $id)],
                    'skip' => $group === null ? 'nicht mehr vorhanden.' : '',
                    'notes' => [$fields === [] ? 'Ohne Felder.' : 'Felder: ' . implode(', ', $fields)],
                ];
            }, $ids)],
        ]);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function bulkFields(array $post): array
    {
        $searchable = false;
        // Zurück zur Gruppe, von deren Seite die Auswahl kam.
        $first = is_array($post['ids'] ?? null) ? reset($post['ids']) : '';
        $groupId = $this->repository->field(is_string($first) ? (int) $first : 0)->groupId ?? 0;
        $result = self::fieldBulkAction()->handle($post, function (string $id) use (&$searchable): array {
            $before = $this->repository->field((int) $id);
            $deleted = $this->deleteField((int) $id);
            $searchable = $searchable || (!empty($deleted['success']) && $before !== null && $before->searchable);

            return $deleted;
        }, [
            'name' => fn (string $id): string => $this->repository->field((int) $id)->name ?? '',
            'back' => $groupId > 0 ? self::url(['action' => 'group', 'id' => $groupId]) : self::url(),
        ]);
        if ($searchable) {
            $result['message'] .= self::REINDEX_HINT;
        }

        return $result;
    }

    /**
     * Eingaben nicht verlieren: Formular mit den gesendeten Werten erneut anzeigen.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function inline(array $result, array $data): array
    {
        return $result + ['render_inline' => true, 'runtime_context' => ['section' => $data['view'], 'data' => $data]];
    }

    /** @return array<string, mixed> */
    private static function fieldValues(CustomFieldDefinition $field): array
    {
        $options = [];
        foreach ($field->options as $value => $label) {
            $options[] = (string) $value === $label ? $label : $value . '|' . $label;
        }
        $number = static fn (?float $value): string => $value !== null ? str_replace('.', ',', CustomFieldValidator::decimal($value)) : '';

        return [
            'id' => $field->id, 'name' => $field->name, 'key' => $field->key, 'type' => $field->type, 'help_text' => $field->helpText,
            'required' => $field->required, 'max_length' => $field->maxLength > 0 ? $field->maxLength : '',
            'min' => $number($field->min), 'max' => $number($field->max), 'options' => implode("\n", $options),
            'sort_order' => $field->sortOrder, 'is_public' => $field->public, 'is_searchable' => $field->searchable,
            'is_exportable' => $field->exportable, 'is_active' => $field->ownActive,
        ] + ['step' => $number($field->settings['step'] ?? null)] + $field->settings + self::EMPTY_SETTINGS;
    }

    /** @return array<string, string> Felder mit Wert, auf die sich eine Bedingung beziehen kann */
    private function conditionFields(string $ownKey): array
    {
        $fields = [];
        foreach ($this->repository->groups() as $group) {
            foreach ($group['fields'] as $field) {
                if ($field->key !== $ownKey && CustomFieldTypes::hasValue($field->type)) {
                    $fields[$field->key] = $group['name'] . ': ' . $field->name;
                }
            }
        }

        return $fields;
    }

    /** @return array{categories: array<string, string>, templates: array<string, string>, roles: array<string, string>} */
    private static function places(): array
    {
        $places = ['categories' => [], 'templates' => [], 'roles' => []];
        try {
            $db = Database::instance();
            foreach ($db->get_results("SELECT id, name FROM {$db->getPrefix()}post_categories ORDER BY name ASC LIMIT 500") ?: [] as $row) {
                $places['categories']['category:' . (int) $row->id] = (string) $row->name;
            }
            foreach (UserService::getInstance()->getAvailableRoles() as $role => $label) {
                $places['roles'][(string) $role] = (string) $label;
            }
            $manifest = json_decode((string) file_get_contents(rtrim(ThemeManager::instance()->getThemePath(), '\\/') . '/theme.json'), true);
            foreach (['post_templates' => 'Beitrag', 'page_templates' => 'Seite'] as $key => $kind) {
                foreach (is_array($manifest[$key] ?? null) ? $manifest[$key] : [] as $template) {
                    $id = is_array($template) && is_string($template['id'] ?? null) ? $template['id'] : '';
                    if ($id !== '') {
                        $label = $kind . ': ' . (is_string($template['label'] ?? null) ? $template['label'] : $id);
                        // Dieselbe Kennung kann es für Beiträge und Seiten geben, etwa „default“.
                        $places['templates'][$id] = isset($places['templates'][$id]) ? $places['templates'][$id] . ' / ' . $label : $label;
                    }
                }
            }
        } catch (\Throwable) {
            // Ohne lesbares Theme oder Tabelle fehlt nur die jeweilige Auswahl.
        }

        return $places;
    }

    /** Beiträge, Seiten und Einträge mit einem Wert für diesen Schlüssel. */
    private function usage(string $key): int
    {
        $db = Database::instance();
        $like = '%"' . addcslashes($key, '\\%_') . '":%';
        $count = 0;
        foreach (['posts', 'pages', 'content_entries'] as $table) {
            $count += (int) $db->get_var('SELECT COUNT(*) FROM ' . $db->getPrefix() . $table . ' WHERE ' . CustomFieldService::COLUMN . ' LIKE ?', [$like]);
        }

        return $count;
    }

    private function changed(string $action, string $entity, int $id, string $name): void
    {
        try {
            // Definitionen bestimmen die Ausgabe auf bereits zwischengespeicherten Seiten.
            CacheManager::instance()->clearAll();
        } catch (\Throwable) {
        }
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, $action, sprintf('Eigene Felder: #%d %s', $id, $name), $entity, $id, [], 'info');
        } catch (\Throwable) {
        }
    }
}
