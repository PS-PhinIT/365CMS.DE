<?php
declare(strict_types=1);

/**
 * Eigene Inhaltstypen – Admin-Modul (4.4.0, V44-01): Typen anlegen, ändern, abschalten und löschen.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\CacheManager;
use CMS\Services\Content\CustomFields\CustomFieldDefinition;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\SEO\EntrySchema;

final class ContentTypesModule
{
    public const ROUTE = '/admin/content-types';
    public const FIELDS = ['key', 'label', 'singular', 'label_en', 'singular_en', 'description', 'description_en', 'route_prefix', 'icon', 'per_page'];
    public const FLAGS = ['content', 'excerpt', 'image', 'archive', 'search', 'sitemap', 'is_active'];

    private ContentTypeRepository $repository;

    public function __construct(?ContentTypeRepository $repository = null)
    {
        $this->repository = $repository ?? ContentTypeRepository::getInstance();
    }

    /** @return array<string, mixed> */
    public function getListData(): array
    {
        return ['view' => 'list', 'types' => $this->repository->all(), 'counts' => $this->repository->entryCounts()];
    }

    /** @return array<string, mixed>|null null = Typ existiert nicht */
    public function getTypeData(int $id): ?array
    {
        $type = $id > 0 ? $this->repository->find($id) : null;
        if ($id > 0 && $type === null) {
            return null;
        }
        $values = $type === null
            ? array_fill_keys(self::FIELDS, '') + array_fill_keys(self::FLAGS, true) + ['id' => 0]
            : [
                'id' => $type->id, 'key' => $type->key, 'label' => $type->label, 'singular' => $type->singular, 'label_en' => $type->labelEn,
                'singular_en' => $type->singularEn, 'description' => $type->description, 'description_en' => $type->descriptionEn,
                'route_prefix' => $type->routePrefix, 'icon' => $type->icon, 'per_page' => $type->perPage,
                'content' => $type->hasContent, 'excerpt' => $type->hasExcerpt, 'image' => $type->hasImage, 'archive' => $type->hasArchive,
                'search' => $type->searchable, 'sitemap' => $type->inSitemap, 'is_active' => $type->active, 'schema' => $type->schema,
            ];
        if ($type === null) {
            $values['per_page'] = 12;
        }

        return [
            'view' => 'type',
            'values' => $values,
            'type' => $type,
            'entries' => $type !== null ? (int) ($this->repository->entryCounts()[$type->id] ?? 0) : 0,
            'field_groups' => $type !== null ? $this->repository->fieldGroupNames($type->key) : [],
            'schema_fields' => $type !== null ? array_filter(
                CustomFieldDefinitionRepository::getInstance()->fields(),
                static fn (CustomFieldDefinition $field): bool => $field->active && $field->public && $field->appliesTo($type->key)
            ) : [],
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post): array
    {
        $id = is_scalar($post['id'] ?? null) ? max(0, (int) $post['id']) : 0;

        return match ($post['action'] ?? '') {
            'save' => $this->save($id, $post),
            'delete' => $this->delete($id, !empty($post['confirmed'])),
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function save(int $id, array $post): array
    {
        $schema = is_array($post['schema'] ?? null) ? $post['schema'] : null;
        if ($schema !== null) {
            // Das Formular zeigt die Angaben aller Arten; gespeichert wird nur die gewählte.
            $kind = is_string($schema['type'] ?? null) ? $schema['type'] : '';
            $post['schema'] = EntrySchema::normalize(['type' => $kind, 'map' => $schema['map'][$kind] ?? [], 'fixed' => $schema['fixed'][$kind] ?? []]);
        }
        $saved = $this->repository->save($id, $post);
        if (!$saved['success']) {
            $data = $this->getTypeData($id);
            if ($data === null) {
                return ['success' => false, 'error' => $saved['error']];
            }
            // Eingaben im Formular behalten; der Schlüssel eines vorhandenen Typs steht fest.
            foreach (self::FIELDS as $field) {
                if (is_scalar($post[$field] ?? null) && !($field === 'key' && $id > 0)) {
                    $data['values'][$field] = (string) $post[$field];
                }
            }
            foreach (self::FLAGS as $flag) {
                $data['values'][$flag] = !empty($post[$flag]);
            }
            $data['values']['schema'] = $post['schema'] ?? [];

            return ['success' => false, 'error' => $saved['error'], 'render_inline' => true, 'runtime_context' => ['section' => 'type', 'data' => $data]];
        }

        $type = $this->repository->find((int) $saved['id']);
        $this->changed($id > 0 ? 'content_type.updated' : 'content_type.created', (int) $saved['id'], (string) $type?->label);

        return [
            'success' => true,
            'message' => $id > 0 ? 'Inhaltstyp gespeichert.' : 'Inhaltstyp angelegt. Eigene Felder dafür legst du unter „Eigene Felder“ an.',
            '__redirect' => self::ROUTE . '?action=type&id=' . (int) $saved['id'],
        ];
    }

    /** @return array<string, mixed> */
    private function delete(int $id, bool $confirmed): array
    {
        $type = $this->repository->find($id);
        if ($type !== null && !$confirmed) {
            return ['success' => false, 'error' => 'Bitte das Löschen bestätigen.', '__redirect' => self::ROUTE . '?action=type&id=' . $id];
        }
        $deleted = $this->repository->delete($id);
        if (!$deleted['success']) {
            return ['success' => false, 'error' => $deleted['error'] ?? 'Löschen fehlgeschlagen.', '__redirect' => self::ROUTE . ($type !== null ? '?action=type&id=' . $id : '')];
        }
        $this->changed('content_type.deleted', $id, (string) $type?->label);

        return ['success' => true, 'message' => 'Inhaltstyp gelöscht.'];
    }

    private function changed(string $action, int $id, string $label): void
    {
        try {
            CacheManager::instance()->clearAll();
        } catch (\Throwable) {
        }
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, $action, sprintf('Inhaltstyp: #%d %s', $id, $label), 'content_type', $id, [], 'info');
        } catch (\Throwable) {
        }
    }
}
