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

use CMS\Services\Access\AccessBulk;
use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessEditor;
use CMS\Services\Access\AccessSummary;
use CMS\Services\Access\AccessText;
use CMS\Services\AdminLists\ListRegistry;
use CMS\Services\AdminLists\ListStateResolver;
use CMS\Security;
use CMS\Services\AI\AiRoleAccess;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryRevisions;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\ContentEditPermission;
use CMS\Services\ContentTypes\ContentTypeRegistry;
use CMS\Services\Content\Access\BulkRights;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\ReusableBlocks\ReusableBlockService;
use CMS\Services\SEO\EntrySchema;
use CMS\Services\TranslationStatusService;
use CMS\Services\Trash\TrashConfirmationStore;
use CMS\Services\Trash\TrashListActions;
use CMS\Services\Trash\TrashService;

final class ContentEntriesModule
{
    public const ROUTE = '/admin/content-entries';
    private const FORM_FIELDS = ['title', 'title_en', 'slug', 'slug_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'featured_image', 'status'];
    /** Einheiten, die eine Fassung aus dem Verlauf mitbringt; Texte gelten für beide Sprachen */
    private const REVISION_UNITS = ['title', 'content', 'excerpt', 'featured_image', 'custom_fields'];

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
        $listState = ListStateResolver::fromRequest(ListRegistry::CONTENT_ENTRIES . ':' . $this->type->key);
        $status = $listState->filter('status');
        $search = $listState->filter('q');
        $access = AccessSummary::filterOptions() !== [] ? $listState->filter('access') : '';
        $author = $this->canManage ? 0 : $this->userId;
        $scope = RightsScope::visible($this->type->key, 'e');
        $inReview = ContentDraftService::getInstance()->pendingIds('content_entry');
        $counts = $this->entries->statusCounts($this->type, $author, $scope);
        if ($inReview !== []) {
            // Veröffentlichte Einträge, deren Änderung auf eine Freigabe wartet, zählen unter „Zur Prüfung“ mit.
            $counts[ContentStatus::PENDING] = $this->entries->adminList($this->type, ['status' => ContentStatus::PENDING, 'author' => $author, 'in_review' => $inReview, 'scope' => $scope], 1, 1)['total'];
        }
        $list = $this->entries->adminList($this->type, ['in_review' => $inReview, 'status' => $status, 'search' => $search, 'author' => $author, 'scope' => $scope, 'access' => $access], is_scalar($_GET['page'] ?? null) ? (int) $_GET['page'] : 1, $listState->perPage, $listState->sort);

        return [
            'view' => 'list',
            'type' => $this->type,
            'items' => $list['items'],
            'pagination' => ['page' => $list['page'], 'pages' => $list['pages'], 'per_page' => $listState->perPage, 'total' => $list['total']],
            'list_state' => $listState,
            'drafts' => $status === ContentStatus::TRASH ? [] : ContentDraftService::getInstance()->states('content_entry', array_map(static fn (array $row): int => (int) $row['id'], $list['items'])),
            'in_review' => array_fill_keys($inReview, true),
            'counts' => $counts,
            'status' => $status,
            'search' => $search,
            'access_filter' => $access,
            'access_options' => AccessSummary::filterOptions(),
            'access' => AccessSummary::listLabels($this->type->key, $list['items']),
            'can_manage' => $this->canManage,
            'retention_days' => TrashService::getInstance()->retentionDays(),
            'confirmation' => $status === ContentStatus::TRASH ? TrashConfirmationStore::pull($this->confirmationContext()) : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function editData(int $id, ?array $post = null, ?array $result = null): ?array
    {
        $entry = $id > 0 ? $this->entries->stored($this->type, $id) : ['id' => 0, 'status' => ContentStatus::DRAFT, 'author_id' => $this->userId];
        if ($entry === null || ($id > 0 && !ContentEntryService::canEdit($this->type, $entry, $this->userId))) {
            return null;
        }

        return $this->withDraft([
            'view' => 'edit',
            'type' => $this->type,
            'entry' => $entry,
            'stored' => $entry,
            'edit_version' => $id > 0 ? ContentEntryService::version($entry) : '',
            'revisions' => $id > 0 ? (new ContentEntryRevisions())->list($id) : [],
            'can_publish' => ContentWorkflow::instance()->canPublish($this->type->key, $this->userId, (int) ($entry['author_id'] ?? 0)),
            'is_public' => $id > 0 && $this->type->active && cms_post_is_publicly_visible($entry),
            'schema' => $id > 0 ? EntrySchema::forEntry($this->type, $entry, rtrim((string) SITE_URL, '/') . $this->type->entryPath($entry), 'de', TranslationStatusService::hasBody((string) ($entry['content'] ?? '')) ? '…' : '') : null,
        ], $post, $result);
    }

    /**
     * Arbeitsfassung zeigen (4.5.0): ihre Felder statt der veröffentlichten, Status und Termin aus dem Eintrag. `draft_state` bleibt null,
     * wenn es für den Eintrag keine geben kann.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $post abgelehnte Eingaben
     * @param array<string, mixed>|null $result
     * @return array<string, mixed>
     */
    private function withDraft(array $data, ?array $post, ?array $result): array
    {
        $id = (int) $data['entry']['id'];
        // Im Papierkorb nur nach einer Ablehnung: Das Fenster soll nach dem Wiederherstellen weiter in die Arbeitsfassung speichern.
        $state = $id > 0 && ($data['entry']['status'] !== ContentStatus::TRASH || $result !== null) ? (new DraftEditor())->state(new DraftKey('content_entry', $id), $this->userId, $post, $result, row: $data['stored']) : null;
        $data['draft_state'] = $state;
        if ($state !== null) {
            $data['entry'] = ContentFormFields::draftRow($data['entry'], $state['fields']);
            $data['form'] = ['featured_image_temp_path' => (string) ($state['fields']['featured_image_temp_path'] ?? '')];
            $data['revision_question'] = DraftEditor::revisionQuestion($state['changes'], self::REVISION_UNITS);
        }
        $conflict = is_array($result['edit_conflict'] ?? null) ? $result['edit_conflict'] : null;
        $data['edit_guard'] = $conflict !== null ? EditLockService::getInstance()->editorState('content_entry', $id, $this->userId, $post, $conflict, (string) $data['edit_version']) : null;

        return $data;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function editContext(array $data): array
    {
        $aiTasks = $data['ai_tasks'] = AiRoleAccess::tasks();

        return [
            'section' => 'edit',
            'page_title' => $this->type->singular . ((int) $data['entry']['id'] > 0 ? ' bearbeiten' : ' anlegen'),
            'data' => $data,
            'page_assets' => ['css' => [...($data['draft_state'] !== null ? [cms_asset_url('css/admin-editor-tools.css')] : []), cms_asset_url('css/admin-content-notes.css')], 'js' => [cms_asset_url('js/admin-content-editor.js'), cms_asset_url('js/admin-content-notes.js'), cms_asset_url('js/admin-accessibility.js'), cms_asset_url('js/admin-link-suggestions.js'), ...($aiTasks !== [] ? [cms_asset_url('js/admin-ai-assist.js')] : [])]],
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
        $action = is_string($action) ? $action : '';

        return match (DraftEditor::workflowStep($post) !== '' ? 'draft_workflow' : (DraftEditor::revisionId($action) > 0 ? 'draft_revision' : $action)) {
            'draft_workflow' => $this->draftAction($id, $post, fn (DraftKey $key): array => (new DraftEditor())->workflow($key, $post, $this->userId)),
            'draft_discard' => $this->draftAction($id, $post, fn (DraftKey $key): array => (new DraftEditor())->discard($key, $post, $this->userId)),
            'draft_revision' => $this->draftAction($id, $post, fn (DraftKey $key): array => $this->loadRevision($key, DraftEditor::revisionId($action), $post)),
            'save' => $this->save($id, $post),
            'restore_revision' => ContentEntryService::getInstance()->restoreRevision($this->type, $id, is_scalar($post['revision_id'] ?? null) ? (int) $post['revision_id'] : 0, $this->userId)
                + ['__redirect' => $this->editUrl($id)],
            'workflow' => $this->workflow($id, $post),
            'bulk' => $this->bulk($post),
            'empty_trash' => $this->emptyTrash(!empty($post['confirmed'])),
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function save(int $id, array $post): array
    {
        $version = function (bool $previous = false) use ($id): string {
            $entry = $this->entries->stored($this->type, $id);

            // Fremde Einträge: Die Ablehnung kommt aus save(), nicht von der Konfliktprüfung.
            return $entry !== null && ContentEntryService::canEdit($this->type, $entry, $this->userId) ? ContentEntryService::version($entry, $previous) : '';
        };
        $save = fn (array $form): array => ContentEntryService::getInstance()->save($this->type, $id, $form, $this->userId);
        // Karte „Zugriff“ (4.6.1): Die Regel gilt sofort, auch wenn die übrigen Änderungen in die Arbeitsfassung kommen.
        $saved = AccessEditor::save($this->type->key, $id, $post, $this->userId, fn (array $post): array => $id <= 0
            ? DraftEditor::refuseNew('content_entry', $this->type->key, $post, $this->userId) ?? $save(array_diff_key($post, array_flip(DraftEditor::FORM_FIELDS)))
            : (new DraftEditor())->save(new DraftKey('content_entry', $id), $post, $this->userId, static fn (array $form): array => EditVersionGuard::guardedSave('entry:' . $id, $form, $version, static fn (): array => $save($form), static fn (): string => $version(true))), function () use ($id): bool {
                $entry = $this->entries->stored($this->type, $id);

                return $entry !== null && ContentEntryService::canEdit($this->type, $entry, $this->userId);
            });
        if ($saved['success']) {
            return $saved + ['__redirect' => $this->editUrl((int) $saved['id'])];
        }

        return $this->missing($id, $post) ?? $this->rejected($id, $post, $saved);
    }

    /**
     * Endgültig gelöscht, während das Fenster offen war: Das Formular kommt mit allen Eingaben als neuer Eintrag zurück. Mit Bereichsregeln
     * gilt dasselbe für Einträge, die das Konto nicht ansehen darf (4.6.1).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null null: den Eintrag gibt es noch
     */
    private function missing(int $id, array $post): ?array
    {
        $hidden = $id > 0 && FieldGuard::outOfReach($this->userId, $this->type->key, $id);
        if ($id <= 0 || (!$hidden && $this->entries->stored($this->type, $id) !== null)) {
            return null;
        }

        return $this->rejected(0, ['status' => ContentStatus::DRAFT] + $post, $hidden ? FieldGuard::unreachable() : ['success' => false, 'error' => ContentDraftService::text('entry_deleted')]);
    }

    /**
     * Editor mit den Eingaben nach einer Ablehnung.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $saved
     * @param bool $saving false, wenn die abgelehnte Aktion die Eingaben nicht speichern sollte
     * @return array<string, mixed>
     */
    private function rejected(int $id, array $post, array $saved, bool $saving = true): array
    {
        $data = $this->editData($id, $post, $saving || !empty($saved['draft_compare']) ? $saved : null);
        if ($data === null) {
            return $saved + ['__redirect' => $this->type->adminUrl()];
        }
        if ($data['draft_state'] !== null) {
            $post = (new DraftEditor())->formInput(new DraftKey('content_entry', $id), $post, $this->userId, 'de', !empty($saved['draft_stored']), $data['draft_state'])[0];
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

    /**
     * Arbeitsfassung verwerfen oder ersetzen. Nach einer Ablehnung bleiben die Eingaben im Editor.
     *
     * @param array<string, mixed> $post
     * @param \Closure(DraftKey): array<string, mixed> $action
     * @return array<string, mixed>
     */
    private function draftAction(int $id, array $post, \Closure $action): array
    {
        $entry = $id > 0 ? $this->entries->stored($this->type, $id) : null;
        // Nur ein Formular mit Eingaben; der Editor schickt den Titel immer mit.
        if (($entry === null || !ContentEntryService::canEdit($this->type, $entry, $this->userId)) && isset($post['title']) && ($missing = $this->missing($id, $post)) !== null) {
            return $missing;
        }
        if ($entry === null || !ContentEntryService::canEdit($this->type, $entry, $this->userId)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $result = $action(new DraftKey('content_entry', $id));
        if ($result['success']) {
            return array_diff_key($result, ['draft' => 1]) + ['__redirect' => $this->editUrl($id)];
        }

        return $this->rejected($id, $post, $result, isset($result['draft_step']));
    }

    /**
     * Fassung aus dem Verlauf in die Arbeitsfassung laden; der veröffentlichte Eintrag bleibt, wie er ist.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function loadRevision(DraftKey $key, int $revisionId, array $post): array
    {
        $revision = (new ContentEntryRevisions())->find($key->id, $revisionId);
        if ($revision === null) {
            return ['success' => false, 'error' => ContentDraftService::text('revision_missing')];
        }
        $current = (new DraftEditor())->fields($key, $this->userId) ?? ContentDraftService::getInstance()->providerFor($key)?->currentFields($key) ?? [];

        [$fields, $notes] = ContentEntryService::getInstance()->restorable($this->type, $this->entries->stored($this->type, $key->id) ?? [], $revision, $current, $this->userId);

        return (new DraftEditor())->loadRevision($key, $post, $fields, $this->userId, (string) $revision['created_at'], $notes);
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function workflow(int $id, array $post): array
    {
        $entry = $id > 0 ? $this->entries->stored($this->type, $id) : null;
        if ($entry === null || !ContentEntryService::canEdit($this->type, $entry, $this->userId)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        // Der Editor zeigt die Arbeitsfassung, freigegeben würde die gespeicherte (4.5.0).
        $approving = in_array($post['workflow_action'] ?? '', ['approve', 'emergency', 'publish'], true);
        if ($approving && ContentDraftService::getInstance()->find(new DraftKey('content_entry', $id)) !== null) {
            return ['success' => false, 'error' => ContentDraftService::text('approve_blocked'), '__redirect' => $this->editUrl($id)];
        }
        $workflow = ContentWorkflow::instance();
        $key = $this->type->key;
        $comment = ContentWorkflow::cleanComment(is_string($post['workflow_comment'] ?? null) ? $post['workflow_comment'] : '');
        $seen = is_string($post['approval_version'] ?? null) ? $post['approval_version'] : '';
        $result = match ($post['workflow_action'] ?? '') {
            'approve', 'emergency', 'publish' => EditVersionGuard::ifUnchanged(
                'entry:' . $id,
                is_string($post[EditVersionGuard::FIELD_VERSION] ?? null) ? $post[EditVersionGuard::FIELD_VERSION] : '',
                function () use ($id): string {
                    $stored = $this->entries->stored($this->type, $id);

                    // Wartet der Eintrag nicht mehr auf eine Prüfung, meldet das approve().
                    return ($stored['status'] ?? '') === ContentStatus::PENDING ? ReusableBlockService::getInstance()->reviewVersion(ContentEntryService::version($stored), 'content_entry', $id) : '';
                },
                fn (): array => match ($post['workflow_action']) {
                    'emergency' => ApprovalRunService::getInstance()->emergency($key, $id, $this->userId, $seen, $comment),
                    'publish' => ApprovalRunService::getInstance()->publishApproved($key, $id, $this->userId, $seen),
                    default => $workflow->approve($key, $id, $this->userId, $comment, null, $seen),
                }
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
        $chosen = array_slice(is_array($post['ids'] ?? null) ? $post['ids'] : [], 0, TrashService::BULK_LIMIT);
        // 4.6.1: Mit Bereichsregeln überspringt die Aktion, was die Rolle so nicht ändern darf; fehlende Nummern zählen mit.
        $allowed = BulkRights::allowed($this->type->key, $action, array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, $chosen), static fn (int $id): bool => $id > 0))));
        foreach ($chosen as $id) {
            if ($allowed !== null && !in_array(is_scalar($id) ? (int) $id : 0, $allowed, true)) {
                $denied++;
                continue;
            }
            $entry = is_scalar($id) && (int) $id > 0 ? $this->entries->stored($this->type, (int) $id) : null;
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
        if ($ids === [] && $allowed !== null && $denied > 0) {
            return BulkRights::withSkipped(null, $denied) + ['__redirect' => $this->listUrl($inTrash)];
        }
        if ($ids === []) {
            return ['success' => false, 'error' => 'Bitte mindestens einen Eintrag auswählen.', '__redirect' => $this->listUrl($inTrash)];
        }
        if ($action === 'add_to_release') {
            return ReleaseService::choose($this->type->key, $ids);
        }
        if ($action === AccessBulk::ACTION && !array_key_exists(AccessEditor::FIELD, $post)) {
            return AccessBulk::choose($this->type->key, $ids, [
                'action' => self::ROUTE,
                'active_page' => 'content-entries-' . $this->type->key,
                'fields' => ['type' => $this->type->key, 'action' => 'bulk', 'bulk_action' => AccessBulk::ACTION, 'list_query' => is_string($post['list_query'] ?? null) ? $post['list_query'] : ''],
                'cancel' => $this->listUrl(false),
            ]);
        }
        $rule = $action === AccessBulk::ACTION ? AccessSummary::parse($post[AccessEditor::FIELD]) : false;
        $result = match ($action) {
            AccessBulk::ACTION => $rule === false ? ['success' => false, 'error' => AccessText::get('bulk.choose')] : AccessChange::assignMany($this->type->key, $ids, $rule, $this->userId),
            'trash' => $actions->trash($ids, $this->userId),
            'restore' => $actions->restore($ids, $this->userId),
            'delete_permanently' => $this->canManage ? $actions->delete($ids, $this->userId, !empty($post['confirmed'])) : ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'],
            default => ['success' => false, 'error' => 'Bitte eine Aktion wählen.'],
        };
        // Nur die Anzahl: Titel fremder Einträge gehen das Konto nichts an.
        $skipped = $denied + $foreignTrash;
        if ($skipped > 0 && !empty($result['success'])) {
            $result['type'] = 'warning';
            $result['message'] = trim((string) ($result['message'] ?? '')) . ' ' . ($allowed !== null ? BulkRights::skippedNote($skipped) : ($skipped === 1 ? '1 Eintrag' : $skipped . ' Einträge') . ' übergangen: keine Berechtigung.');
        }

        return $result + ['__redirect' => $this->listUrl($inTrash)];
    }

    /** @return array<string, mixed> */
    private function emptyTrash(bool $confirmed): array
    {
        if (!$this->canManage) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $actor = RightsActor::current();
        $scope = ContentRights::restricts($actor, $this->type->key) ? RightsScope::forType($actor, ContentRights::DELETE, $this->type->key, 'e') : null;
        $page = fn (): array => $this->entries->adminList($this->type, ['status' => ContentStatus::TRASH, 'scope' => $scope], 1, TrashService::EMPTY_BATCH_LIMIT);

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
