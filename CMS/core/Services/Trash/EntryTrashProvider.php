<?php
/**
 * Papierkorb-Provider für einen eigenen Inhaltstyp (4.4.0, V44-01), eine Instanz je Typ. Alle Typen teilen sich
 * `content_entries`; die Bedingung auf `content_type_id` trennt sie in jeder Abfrage.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Trash;

use CMS\Database;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeDefinition;

if (!defined('ABSPATH')) {
    exit;
}

final class EntryTrashProvider extends AbstractContentTrashProvider
{
    public function __construct(private readonly ContentTypeDefinition $type, ?Database $db = null)
    {
        parent::__construct($db);
    }

    public function type(): string
    {
        return $this->type->key;
    }

    public function label(): string
    {
        return $this->type->label;
    }

    public function capability(): string
    {
        return $this->type->manageCapability();
    }

    protected function table(): string
    {
        return 'content_entries';
    }

    protected function scopeSql(string $alias = ''): string
    {
        return ' AND ' . $alias . 'content_type_id = ' . $this->type->id;
    }

    protected function slugMaxLength(): int
    {
        return ContentEntryService::SLUG_MAX;
    }

    protected function restorableStatuses(): array
    {
        return ContentStatus::EDITABLE;
    }

    protected function saveHook(): string
    {
        return ContentEntryService::SAVE_HOOK;
    }

    protected function deletedHook(): string
    {
        return ContentEntryService::DELETED_HOOK;
    }

    protected function auditEntity(): string
    {
        return 'content_entries';
    }

    protected function auditNoun(): string
    {
        return $this->type->singular;
    }

    protected function manageUrl(int $id): string
    {
        return $this->type->adminUrl(['status' => 'trash']);
    }

    protected function deleteDependentData(int $id): array
    {
        return [
            'content_entry_revisions' => $this->deleteFrom('content_entry_revisions', 'entry_id = ?', [$id]),
            'content_workflow_events' => $this->deleteFrom('content_workflow_events', 'content_type = ? AND content_id = ?', [$this->type->key, $id]),
            'content_drafts' => ContentDraftRepository::available($this->db) ? (new ContentDraftRepository($this->db))->deleteEntity('content_entry', $id) : 0,
            'content_preview_links' => $this->deleteFrom('content_preview_links', 'content_type = ? AND content_id = ?', [$this->type->key, $id]),
            // 4.5.1: Notizen, Freigabedurchläufe und Einträge in noch offenen Paketen
            ...CollaborationData::deleteContent($this->db, $this->type->key, $id),
        ];
    }
}
