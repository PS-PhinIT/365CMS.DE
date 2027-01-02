<?php
/**
 * Sprachfassung aus `content_translations` in einem Release-Paket (4.5.1).
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

use CMS\Database;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentEntryRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class ReleasableTranslation extends AbstractReleasable
{
    private readonly TranslationEditorService $editor;

    public function __construct(Database $db, string $type, DraftKey $key)
    {
        parent::__construct($db, $type, $key);
        $this->editor = TranslationEditorService::getInstance();
    }

    public function lockRow(): void
    {
        $this->db->execute(
            "SELECT id FROM {$this->db->getPrefix()}" . TranslationRepository::TABLE . ' WHERE entity_type = ? AND entity_id = ? AND locale = ? FOR UPDATE',
            [$this->key->type, $this->key->id, $this->key->locale]
        )->fetchAll();
    }

    public function row(): ?array
    {
        $row = $this->provider->row($this->key);
        if ($row !== null && $this->key->type === 'content_entry' && ContentEntryRepository::getInstance()->typeOf($this->key->id)?->key !== $this->type) {
            return null;
        }

        return $row !== null && ($row['entity']['status'] ?? '') !== 'trash' ? $row : null;
    }

    public function isLive(array $row): bool
    {
        return ($row['status'] ?? '') === TranslationRepository::PUBLISHED;
    }

    public function refusals(array $row, string $action, int $userId, ?\Closure $can, int $at): array
    {
        $right = $this->mayPublish($row, $userId, $can, $action === ReleaseRepository::UNPUBLISH);
        $denied = $right ? [] : [self::reason(ReleasePreflight::RIGHT, ReleaseService::text('no_right'))];
        if ($action === ReleaseRepository::UNPUBLISH) {
            return $this->isLive($row) ? $denied : [self::reason(ReleasePreflight::NOTHING, ReleaseService::text('nothing_unpublish'))];
        }
        if ($this->isLive($row)) {
            return $this->draftRefusals($userId, $can);
        }
        $blocked = $this->editor->publishBlocked($this->key->type, $this->key->id, $this->key->locale, $userId);

        return [...$denied, ...$this->approvalRefusals(), ...($blocked !== null ? [self::reason(ReleasePreflight::INVALID, $blocked['error'])] : [])];
    }

    /** @param array<string, mixed> $row */
    private function mayPublish(array $row, int $userId, ?\Closure $can, bool $withdraw): bool
    {
        $authorId = (int) ($row['entity']['author_id'] ?? 0);

        return $this->provider->canEdit($row, $userId, $can) && $this->withinArea($row, $userId) && ($withdraw || PublishGate::instance()->hasStages($this->type)
            ? PublishGate::instance()->hasRight($this->type, $userId, $authorId, $can)
            : $this->editor->canPublish($this->key->type, (array) $row['entity'], $userId, $can));
    }

    public function addresses(array $row, array $fields, int $at): array
    {
        $slug = (string) ($fields['slug'] ?? $row['slug'] ?? '');
        $current = (string) ($row['slug'] ?? '');

        return $slug === '' ? [] : [[
            'scope' => $this->key->type . ':' . (int) ($row['entity']['content_type_id'] ?? 0) . ':', 'locale' => $this->key->locale,
            'slug' => $slug, 'current' => $current, 'new' => !$this->isLive($row) || $slug !== $current,
            'path' => $this->editor->path($this->key->type, (array) $row['entity'], $this->key->locale, $slug),
        ]];
    }

    protected function publishStored(string $from, int $userId, string $moment): void
    {
        $this->editor->writeRelease($this->key->type, $this->key->id, $this->key->locale, true, $moment, $userId);
    }

    protected function withdraw(string $from, int $userId, string $moment): void
    {
        $this->editor->writeRelease($this->key->type, $this->key->id, $this->key->locale, false, $moment, $userId);
    }

    protected function stamp(string $moment): void
    {
        $this->db->execute(
            "UPDATE {$this->db->getPrefix()}" . TranslationRepository::TABLE . ' SET updated_at = ? WHERE entity_type = ? AND entity_id = ? AND locale = ?',
            [$moment, $this->key->type, $this->key->id, $this->key->locale]
        );
    }

    protected function origin(array $row): array
    {
        return ['source' => [$row['source_locale'] ?? null, $row['source_version'] ?? null]];
    }

    /** Sonst gälte der alte Text als Übersetzung des heutigen Originals. */
    protected function restoreOrigin(array $before): void
    {
        if (is_array($before['source'] ?? null)) {
            $this->db->execute(
                "UPDATE {$this->db->getPrefix()}" . TranslationRepository::TABLE . ' SET source_locale = ?, source_version = ? WHERE entity_type = ? AND entity_id = ? AND locale = ?',
                [...array_values($before['source']), $this->key->type, $this->key->id, $this->key->locale]
            );
        }
    }

    protected function mayWithdraw(array $row, int $userId, ?\Closure $can): bool
    {
        return $this->mayPublish($row, $userId, $can, true);
    }

    protected function returnRefusal(array $before, int $userId): ?string
    {
        return $this->editor->publishBlocked($this->key->type, $this->key->id, $this->key->locale, $userId)['error'] ?? null;
    }

    protected function bringBack(string $from, string $to, ?string $published, int $userId, string $moment): void
    {
        $this->editor->writeRelease($this->key->type, $this->key->id, $this->key->locale, true, $published ?? $moment, $userId);
        $this->stamp($moment);
    }

    protected function takeBack(string $from, ?string $published, int $userId, string $moment): void
    {
        $this->withdraw($from, $userId, $moment);
    }

    protected function announceStatus(string $from, string $to, int $userId, string $comment = ''): void
    {
        $this->editor->announceRelease($this->key->type, $this->key->id, $this->key->locale, $userId);
    }

    public function announce(string $action, array $before, int $userId): void
    {
        if (!empty($before['draft'])) {
            $this->drafts->find($this->key);

            return;
        }
        $this->editor->announceRelease($this->key->type, $this->key->id, $this->key->locale, $userId);
        if ($action === ReleaseRepository::PUBLISH && ApprovalStages::isActive($this->type)) {
            ContentWorkflow::instance()->recordDraftEvent($this->type, $this->key->id, ContentWorkflow::ACTION_APPROVED, $userId, '', $this->key->locale);
        }
    }
}
