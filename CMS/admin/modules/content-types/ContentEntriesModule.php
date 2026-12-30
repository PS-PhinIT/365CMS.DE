<?php
declare(strict_types=1);

/**
 * Einträge eigener Inhaltstypen – Admin-Modul (4.4.0, V44-01): Liste, Editor, Freigabe, Fassungen und Papierkorb eines Typs.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Security;
use CMS\Services\AI\AiRoleAccess;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryRevisions;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\ContentEditPermission;
use CMS\Services\ContentTypes\ContentTypeRegistry;
use CMS\Services\SEO\EntrySchema;
use CMS\Services\TranslationStatusService;
use CMS\Services\Trash\TrashConfirmationStore;
use CMS\Services\Trash\TrashListActions;
use CMS\Services\Trash\TrashService;

final class ContentEntriesModule
{
    public const ROUTE = '/admin/content-entries';
    private const PER_PAGE = 50;
    private const FORM_FIELDS = ['title', 'title_en', 'slug', 'slug_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'featured_image', 'status'];

    private ContentEntryRepository $entries;
    private int $userId;
    private bool $canManage;

    public function __construct(private readonly ContentTypeDefinition $type)
    {
        $this->entries = ContentEntryRepository::getInstance();
        $this->userId = ContentEditPermission::currentUserId();
        $this->canManage = ContentEntryService::canManage($type);
    }

    public function type(): ContentTypeDefinition
    {
        return $this->type;
    }

    /** @return array<string, mixed> */
    public function requestContext(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            return ['section' => 'list', 'data' => []];
        }
        if (($_GET['action'] ?? '') === 'edit') {
            $data = $this->editData(is_scalar($_GET['id'] ?? null) ? max(0, (int) $_GET['id']) : 0);
            if ($data === null) {
                $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => 'Diesen Eintrag gibt es nicht, oder dir fehlt das Recht dafür.'];
                header('Location: ' . $this->type->adminUrl(), true, 303);
                exit;
            }

            return $this->editContext($data);
        }

        return ['section' => 'list', 'data' => $this->listData()];
    }

    /** @return array<string, mixed> */
    private function listData(): array
    {
        $status = is_string($_GET['status'] ?? null) && in_array($_GET['status'], [...ContentStatus::EDITABLE, ContentStatus::TRASH], true) ? $_GET['status'] : '';
        $search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
        $author = $this->canManage ? 0 : $this->userId;
        $list = $this->entries->adminList($this->type, ['status' => $status, 'search' => $search, 'author' => $author], is_scalar($_GET['page'] ?? null) ? (int) $_GET['page'] : 1, self::PER_PAGE);

        return [
            'view' => 'list',
            'type' => $this->type,
            'items' => $list['items'],
            'pagination' => ['page' => $list['page'], 'pages' => $list['pages'], 'per_page' => self::PER_PAGE, 'total' => $list['total']],
            'counts' => $this->entries->statusCounts($this->type, $author),
            'status' => $status,
            'search' => $search,
            'can_manage' => $this->canManage,
            'retention_days' => TrashService::getInstance()->retentionDays(),
            'confirmation' => $status === ContentStatus::TRASH ? TrashConfirmationStore::pull($this->confirmationContext()) : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function editData(int $id): ?array
    {
        $entry = $id > 0 ? $this->entries->find($this->type, $id) : ['id' => 0, 'status' => ContentStatus::DRAFT, 'author_id' => $this->userId];
        if ($entry === null || ($id > 0 && !ContentEntryService::canEdit($this->type, $entry, $this->userId))) {
            return null;
        }

        return [
            'view' => 'edit',
            'type' => $this->type,
            'entry' => $entry,
            'edit_version' => $id > 0 ? self::version($entry) : '',
            'revisions' => $id > 0 ? (new ContentEntryRevisions())->list($id) : [],
            'can_publish' => ContentWorkflow::instance()->canPublish($this->type->key, $this->userId, (int) ($entry['author_id'] ?? 0)),
            'is_public' => $id > 0 && $this->type->active && cms_post_is_publicly_visible($entry),
            'schema' => $id > 0 ? EntrySchema::forEntry($this->type, $entry, rtrim((string) SITE_URL, '/') . $this->type->entryPath($entry), 'de', TranslationStatusService::hasBody((string) ($entry['content'] ?? '')) ? '…' : '') : null,
        ];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function editContext(array $data): array
    {
        $aiTasks = $data['ai_tasks'] = AiRoleAccess::tasks();

        return [
            'section' => 'edit',
            'page_title' => $this->type->singular . ((int) $data['entry']['id'] > 0 ? ' bearbeiten' : ' anlegen'),
            'data' => $data,
            'page_assets' => ['js' => [cms_asset_url('js/admin-content-editor.js'), cms_asset_url('js/admin-link-suggestions.js'), ...($aiTasks !== [] ? [cms_asset_url('js/admin-ai-assist.js')] : [])]],
            'template_vars' => ['editorMediaToken' => Security::instance()->generateToken('editorjs_media')],
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post): array
    {
        $id = is_scalar($post['id'] ?? null) ? max(0, (int) $post['id']) : 0;
        $action = $post['_action'] ?? $post['action'] ?? '';

        return match (is_string($action) ? $action : '') {
            'save' => $this->save($id, $post),
            'restore_revision' => ContentEntryService::getInstance()->restoreRevision($this->type, $id, is_scalar($post['revision_id'] ?? null) ? (int) $post['revision_id'] : 0, $this->userId)
                + ['__redirect' => $this->editUrl($id)],
            'workflow' => $this->workflow($id, $post),
            'bulk' => $this->bulk($post),
            'empty_trash' => $this->emptyTrash(!empty($post['confirmed'])),
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
    }

    /** @param array<string, mixed> $entry @param bool $previous wie vor 4.5.0, siehe EditVersionGuard::previous() */
    private static function version(array $entry, bool $previous = false): string
    {
        $values = array_map(static fn (string $column): mixed => $entry[$column] ?? null, [...self::FORM_FIELDS, 'author_id', 'custom_fields_json', 'published_at']);

        return $previous ? EditVersionGuard::previous($values, $entry['custom_fields_json'] ?? null) : EditVersionGuard::fingerprint($values, 'entry:' . (int) $entry['id']);
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function save(int $id, array $post): array
    {
        $save = fn (): array => ContentEntryService::getInstance()->save($this->type, $id, $post, $this->userId);
        $version = function (bool $previous = false) use ($id): string {
            $entry = $this->entries->find($this->type, $id);

            // Fremde Einträge: Die Ablehnung kommt aus save(), nicht von der Konfliktprüfung.
            return $entry !== null && ContentEntryService::canEdit($this->type, $entry, $this->userId) ? self::version($entry, $previous) : '';
        };
        $saved = $id <= 0 ? $save() : EditVersionGuard::guardedSave('entry:' . $id, $post, $version, $save, static fn (): string => $version(true));
        if ($saved['success']) {
            return $saved + ['__redirect' => $this->editUrl((int) $saved['id'])];
        }
        $data = $this->editData($id);
        if ($data === null) {
            return $saved;
        }
        // Eingaben nach einem abgelehnten Speichern behalten.
        foreach (self::FORM_FIELDS as $field) {
            if (is_string($post[$field] ?? null)) {
                $data['entry'][$field] = $post[$field];
            }
        }
        $data['edit_form'] = EditVersionGuard::rejectedForm($post, $saved);
        $data['form'] = [];
        foreach (['published_date', 'published_time', 'featured_image_temp_path'] as $field) {
            $data['form'][$field] = is_string($post[$field] ?? null) ? $post[$field] : '';
        }
        if (is_array($post[CustomFieldService::FIELD_VALUES] ?? null)) {
            $data['entry']['custom_fields_form'] = $post[CustomFieldService::FIELD_VALUES];
        }

        return $saved + ['render_inline' => true, 'runtime_context' => $this->editContext($data)];
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function workflow(int $id, array $post): array
    {
        $entry = $id > 0 ? $this->entries->find($this->type, $id) : null;
        if ($entry === null || !ContentEntryService::canEdit($this->type, $entry, $this->userId)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $workflow = ContentWorkflow::instance();
        $key = $this->type->key;
        $comment = ContentWorkflow::cleanComment(is_string($post['workflow_comment'] ?? null) ? $post['workflow_comment'] : '');
        $result = match ($post['workflow_action'] ?? '') {
            'approve' => EditVersionGuard::ifUnchanged(
                'entry:' . $id,
                is_string($post[EditVersionGuard::FIELD_VERSION] ?? null) ? $post[EditVersionGuard::FIELD_VERSION] : '',
                function () use ($id): string {
                    $stored = $this->entries->find($this->type, $id);

                    // Wartet der Eintrag nicht mehr auf eine Prüfung, meldet das approve().
                    return ($stored['status'] ?? '') === ContentStatus::PENDING ? self::version($stored) : '';
                },
                fn (): array => $workflow->approve($key, $id, $this->userId, $comment)
            ),
            'return' => $workflow->returnToAuthor($key, $id, $this->userId, $comment),
            'submit' => $workflow->submit($key, $id, $this->userId, $comment),
            'comment' => $workflow->addComment($key, $id, $this->userId, $comment),
            'preview_link' => $workflow->createPreviewLink($key, $id, $this->userId),
            'preview_revoke' => ['success' => true, 'message' => $workflow->revokePreviewLinks($key, $id, $this->userId) . ' Vorschau-Link(s) widerrufen.'],
            default => ['success' => false, 'error' => 'Unbekannte Freigabe-Aktion.'],
        };
        if (!empty($result['success']) && !empty($result['url'])) {
            $result['message'] = 'Vorschau-Link (gültig bis ' . (string) ($result['expires_at'] ?? '') . ', wird nur jetzt angezeigt): ' . (string) $result['url'];
        }

        return $result + ['__redirect' => $this->editUrl($id)];
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function bulk(array $post): array
    {
        $action = is_string($post['bulk_action'] ?? null) ? $post['bulk_action'] : '';
        $ids = [];
        $foreignTrash = $denied = 0;
        foreach (array_slice(is_array($post['ids'] ?? null) ? $post['ids'] : [], 0, TrashService::BULK_LIMIT) as $id) {
            $entry = is_scalar($id) && (int) $id > 0 ? $this->entries->find($this->type, (int) $id) : null;
            if ($entry === null) {
                continue;
            }
            if (!ContentEntryService::canEdit($this->type, $entry, $this->userId)) {
                $denied++;
                continue;
            }
            // Hat jemand anderes den eigenen Eintrag entfernt, wäre er nach dem Wiederherstellen ohne Freigabe wieder öffentlich.
            if ($action === 'restore' && !$this->canManage && (int) ($entry['trashed_by'] ?? 0) !== $this->userId) {
                $foreignTrash++;
                continue;
            }
            $ids[] = (int) $id;
        }
        $actions = $this->trashActions();
        $inTrash = in_array($action, ['restore', 'delete_permanently'], true);
        if ($ids === [] && $foreignTrash > 0) {
            return ['success' => false, 'error' => 'Diesen Eintrag hat jemand anderes in den Papierkorb gelegt. Wiederherstellen kann ihn nur, wer alle Einträge verwalten darf.', '__redirect' => $this->listUrl(true)];
        }
        if ($ids === []) {
            return ['success' => false, 'error' => 'Bitte mindestens einen Eintrag auswählen.', '__redirect' => $this->listUrl($inTrash)];
        }
        $result = match ($action) {
            'trash' => $actions->trash($ids, $this->userId),
            'restore' => $actions->restore($ids, $this->userId),
            'delete_permanently' => $this->canManage ? $actions->delete($ids, $this->userId, !empty($post['confirmed'])) : ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'],
            default => ['success' => false, 'error' => 'Bitte eine Aktion wählen.'],
        };
        // Nur die Anzahl: Titel fremder Einträge gehen das Konto nichts an.
        $skipped = $denied + $foreignTrash;
        if ($skipped > 0 && !empty($result['success'])) {
            $result['type'] = 'warning';
            $result['message'] = trim((string) ($result['message'] ?? '')) . ' ' . ($skipped === 1 ? '1 Eintrag' : $skipped . ' Einträge') . ' übergangen: keine Berechtigung.';
        }

        return $result + ['__redirect' => $this->listUrl($inTrash)];
    }

    /** @return array<string, mixed> */
    private function emptyTrash(bool $confirmed): array
    {
        if (!$this->canManage) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $page = fn (): array => $this->entries->adminList($this->type, ['status' => ContentStatus::TRASH], 1, TrashService::EMPTY_BATCH_LIMIT);

        return $this->trashActions()->emptyTrash(array_map(static fn (array $row): int => (int) $row['id'], $page()['items']), $this->userId, $confirmed, static fn (): int => $page()['total'])
            + ['__redirect' => $this->listUrl(true)];
    }

    private function trashActions(): TrashListActions
    {
        return new TrashListActions(ContentTypeRegistry::getInstance()->trashProvider($this->type->key) ?? throw new \RuntimeException('Papierkorb für den Inhaltstyp ist nicht angemeldet.'), $this->confirmationContext());
    }

    private function confirmationContext(): string
    {
        return 'entries_' . $this->type->key;
    }

    private function listUrl(bool $trash): string
    {
        return $this->type->adminUrl($trash ? ['status' => ContentStatus::TRASH] : []);
    }

    private function editUrl(int $id): string
    {
        return $this->type->adminUrl(['action' => 'edit', 'id' => $id]);
    }
}
