<?php
/**
 * Beitrag, Seite oder Eintrag in einem Release-Paket, mit Deutsch, Englisch und gemeinsamen Angaben (4.5.1).
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

use CMS\Auth;
use CMS\Logger;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftChange;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\PostPublishChecklistService;
use CMS\Services\PostRevisionService;

if (!defined('ABSPATH')) {
    exit;
}

final class ReleasableEntity extends AbstractReleasable
{
    public function lockRow(): void
    {
        [$table] = ContentWorkflow::source($this->type);
        $this->db->execute("SELECT id FROM {$this->db->getPrefix()}{$table} WHERE id = ? FOR UPDATE", [$this->key->id])->fetchAll();
    }

    public function row(): ?array
    {
        [$table, $scope] = ContentWorkflow::source($this->type);
        $row = $this->db->execute("SELECT * FROM {$this->db->getPrefix()}{$table} WHERE id = ?{$scope}", [$this->key->id])->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) && $row['status'] !== ContentStatus::TRASH ? $row : null;
    }

    public function isLive(array $row): bool
    {
        return ContentStatus::isPublishing((string) $row['status']);
    }

    public function refusals(array $row, string $action, int $userId, ?\Closure $can, int $at): array
    {
        $publishedAt = strtotime((string) ($row['published_at'] ?? ''));
        $own = $publishedAt !== false && $publishedAt > time() ? [self::reason(ReleasePreflight::DATE, ReleaseService::text('own_date'))] : [];
        $live = $this->isLive($row);
        if ($action === ReleaseRepository::UNPUBLISH) {
            return [...$own, ...match (true) {
                !$live => [self::reason(ReleasePreflight::NOTHING, ReleaseService::text('nothing_unpublish'))],
                !$this->mayChange($row, $userId, $can) => [self::reason(ReleasePreflight::RIGHT, ReleaseService::text('no_right'))],
                default => [],
            }];
        }

        return [...$own, ...($live ? $this->draftRefusals($userId, $can) : $this->storedRefusals($row, $userId, $can, $at)), ...$this->expiry($row, $live, $at)];
    }

    /**
     * Gründe gegen das Veröffentlichen eines Entwurfs oder eines eingereichten Inhalts.
     *
     * @param array<string, mixed> $row
     * @return list<array{code: string, text: string}>
     */
    private function storedRefusals(array $row, int $userId, ?\Closure $can, int $at): array
    {
        $workflow = ContentWorkflow::instance();
        $id = $this->key->id;
        $pending = $row['status'] === ContentStatus::PENDING;
        $right = $this->provider->canEdit($row, $userId, $can) && $this->withinArea($row, $userId) && (PublishGate::instance()->hasStages($this->type)
            ? $this->mayChange($row, $userId, $can)
            : $workflow->canPublish($this->type, $userId, (int) ($row['author_id'] ?? 0), $can, $pending ? $workflow->lastSubmitterId($this->type, $id) : 0));
        $reasons = $right ? [] : [self::reason(ReleasePreflight::RIGHT, ReleaseService::text($workflow->isSecondPersonRequired() ? 'second_person' : 'no_right'))];
        array_push($reasons, ...$this->approvalRefusals());
        if ($pending && $workflow->withChangedTemplates($this->type, [$id], $userId) !== []) {
            $reasons[] = self::reason(ReleasePreflight::APPROVAL, ContentDraftService::text('bulk_template_one', 1));
        }
        if ($this->draft() !== null) {
            return [...$reasons, self::reason(ReleasePreflight::CONFLICT, ContentDraftService::text('approve_blocked'))];
        }
        // Adresse, Titel und Daten prüft derselbe Weg wie das Speichern.
        $fields = $this->provider->currentFields($this->key) ?? [];
        $change = $this->provider->clean($this->key, $fields, $userId, $fields);
        if (!$change instanceof DraftChange) {
            $reasons[] = self::reason(ReleasePreflight::INVALID, (string) ($change['error'] ?? ''));
        }
        $blocked = $workflow->publishBlocked($this->type, $id, date('Y-m-d H:i:s', $at));
        if ($blocked !== null) {
            $reasons[] = self::reason(ReleasePreflight::INVALID, $blocked['error']);
        }
        $checklist = $this->type === ContentWorkflow::TYPE_POST ? $this->checklist($row) : null;

        return $checklist !== null ? [...$reasons, self::reason(ReleasePreflight::INVALID, $checklist)] : $reasons;
    }

    /** Checkliste wie im Editor und in der Sammelaktion. @param array<string, mixed> $row */
    private function checklist(array $row): ?string
    {
        $categoryId = (int) ($row['category_id'] ?? 0);
        $service = PostPublishChecklistService::getInstance();
        $result = $service->evaluate([
            'featured_image' => (string) ($row['featured_image'] ?? ''),
            'meta_description' => (string) ($row['meta_description'] ?? ''),
            'category_id' => $categoryId > 0 ? $categoryId
                : (int) $this->db->get_var("SELECT MIN(category_id) FROM {$this->db->getPrefix()}post_category_rel WHERE post_id = ?", [$this->key->id]),
            'content' => [(string) ($row['content'] ?? ''), (string) ($row[DraftFields::english('content')] ?? '')],
        ]);

        return $result['passed'] ? null : $service->buildErrorMessage($result);
    }

    /**
     * Ablauf bis zum Zeitpunkt des Pakets; was heute schon vorbei ist, nennt die übrige Prüfung.
     *
     * @param array<string, mixed> $row
     * @return list<array{code: string, text: string}>
     */
    private function expiry(array $row, bool $live, int $at): array
    {
        if (!$live || $at <= time()) {
            return [];
        }
        $fields = $this->targetFields($row);
        $date = trim((string) ($fields['expires_date'] ?? ''));
        $expires = $date !== '' ? strtotime(trim($date . ' ' . ($fields['expires_time'] ?? ''))) : false;

        return $expires !== false && $expires > time() && $expires <= $at ? [self::reason(ReleasePreflight::INVALID, ReleaseService::text('expired'))] : [];
    }

    /** @param array<string, mixed> $row */
    private function mayChange(array $row, int $userId, ?\Closure $can): bool
    {
        return $this->provider->canEdit($row, $userId, $can) && $this->withinArea($row, $userId)
            && ContentWorkflow::canChangePublished($this->type, $userId, (int) ($row['author_id'] ?? 0), $can ?? static fn (string $right): bool => Auth::instance()->hasCapability($right));
    }

    public function addresses(array $row, array $fields, int $at): array
    {
        $live = $this->isLive($row);
        $target = array_replace($row, array_intersect_key($fields, $row), $live ? [] : ['published_at' => date('Y-m-d H:i:s', $at)]);
        $scope = $this->key->type . ':' . ($row['content_type_id'] ?? 0) . ':';
        $addresses = [];
        foreach (['de' => 'slug', 'en' => DraftFields::english('slug')] as $locale => $column) {
            $slug = (string) ($target[$column] ?? '');
            if ($slug !== '') {
                $current = (string) ($row[$column] ?? '');
                $addresses[] = [
                    'scope' => $scope, 'locale' => $locale, 'slug' => $slug, 'current' => $current, 'new' => !$live || $slug !== $current,
                    'path' => TranslationEditorService::getInstance()->path($this->key->type, $target, $locale, $slug),
                ];
            }
        }

        return $addresses;
    }

    protected function publishStored(string $from, int $userId, string $moment): void
    {
        $this->setStatus($from, ContentStatus::PUBLISHED, 'published_at = ?, ', [$moment], $moment);
    }

    protected function withdraw(string $from, int $userId, string $moment): void
    {
        // Das Datum bleibt wie beim Zurücksetzen auf „Entwurf“ in der Liste.
        $this->setStatus($from, ContentStatus::DRAFT, '', [], $moment);
    }

    /** @param list<string|null> $values */
    private function setStatus(string $from, string $to, string $columns, array $values, string $moment): void
    {
        [$table, $scope] = ContentWorkflow::source($this->type);
        $changed = $this->db->execute(
            "UPDATE {$this->db->getPrefix()}{$table} SET {$columns}status = ?, updated_at = ? WHERE id = ? AND status = ?{$scope}",
            [...$values, $to, $moment, $this->key->id, $from]
        )->rowCount();
        if ($changed < 1) {
            throw new ReleaseBlocked(ReleaseService::text('changed'));
        }
    }

    protected function stamp(string $moment): void
    {
        [$table] = ContentWorkflow::source($this->type);
        $this->db->execute("UPDATE {$this->db->getPrefix()}{$table} SET updated_at = ? WHERE id = ?", [$moment, $this->key->id]);
    }

    public function announce(string $action, array $before, int $userId): void
    {
        if (!empty($before['draft'])) {
            // Nachholen und Aufräumen übernimmt der Dienst der Arbeitsfassungen, auch wenn ihm ein anderer Aufruf zuvorkam.
            $this->drafts->find($this->key);

            return;
        }
        $this->announceStatus((string) ($before['status'] ?? ''), $action === ReleaseRepository::UNPUBLISH ? ContentStatus::DRAFT : ContentStatus::PUBLISHED, $userId);
    }

    protected function mayWithdraw(array $row, int $userId, ?\Closure $can): bool
    {
        return $this->mayChange($row, $userId, $can);
    }

    protected function returnRefusal(array $before, int $userId): ?string
    {
        return ContentWorkflow::instance()->publishBlocked($this->type, $this->key->id, date('Y-m-d H:i:s'))['error'] ?? null;
    }

    protected function bringBack(string $from, string $to, ?string $published, int $userId, string $moment): void
    {
        $this->setStatus($from, $to, 'published_at = ?, ', [$published], $moment);
    }

    protected function takeBack(string $from, ?string $published, int $userId, string $moment): void
    {
        $this->setStatus($from, ContentStatus::DRAFT, 'published_at = ?, ', [$published], $moment);
    }

    protected function announceStatus(string $from, string $to, int $userId, string $comment = ''): void
    {
        ContentWorkflow::instance()->announceStatus($this->type, $this->key->id, $from, $to, $userId, $comment);
        if ($this->type === ContentWorkflow::TYPE_POST) {
            try {
                PostRevisionService::getInstance()->record($this->key->id, PostRevisionService::TYPE_MANUAL, $userId > 0 ? $userId : null);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('content.releases')->warning('Version nach einem Release-Paket konnte nicht angelegt werden.', ['post_id' => $this->key->id, 'exception' => $e->getMessage()]);
            }
        }
    }
}
