<?php
declare(strict_types=1);

/**
 * Eingegangene Dateien (4.5.2): Liste, Einsendung und Aktionen. Übernehmen, Vorschau und Auslieferung liegen in UploadInbox.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Http\BulkAction;
use CMS\Http\ListPagination;
use CMS\Services\ContentEditPermission;
use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadInbox;
use CMS\Services\PublicUpload\UploadInvitationService;
use CMS\Services\PublicUpload\UploadRepository;
use CMS\Services\PublicUpload\UploadText;
use CMS\WP_Error;

final class UploadInboxModule
{
    private const PER_PAGE = 25;
    private const INVITATIONS = 200;
    private const FILES_FORM = 'uploadFiles';

    private readonly UploadRepository $repository;
    private readonly UploadInbox $inbox;

    public function __construct()
    {
        $this->repository = UploadRepository::getInstance();
        $this->inbox = UploadInbox::getInstance();
    }

    public static function text(string $key, array $replace = []): string
    {
        return UploadText::t('public_upload.inbox.' . $key, null, $replace);
    }

    public static function canTake(string $target): bool
    {
        return Auth::instance()->hasCapability($target === UploadInbox::MEDIA ? UploadInbox::MEDIA_CAPABILITY : UploadInbox::DOWNLOAD_CAPABILITY);
    }

    public static function detailUrl(int $id): string
    {
        return UploadInbox::ROUTE . '?id=' . $id;
    }

    /** @param array<string, mixed> $query */
    public function stream(array $query): void
    {
        $preview = !isset($query['file']);
        $id = self::number($query, $preview ? 'preview' : 'file');
        if ($id > 0 && $this->repository->ready()) {
            $preview ? $this->inbox->streamPreview($id) : $this->inbox->streamFile($id);
        }
        if ($preview) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: private, no-store');
            exit;
        }
        $this->leave(self::text('file_missing'));
    }

    /** @return array<string, mixed> */
    public function requestContext(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            return ['data' => []];
        }
        if (!$this->repository->ready()) {
            return ['data' => ['ready' => false]];
        }
        if (!isset($_GET['id'])) {
            return ['data' => $this->listData($_GET)];
        }
        $submission = $this->repository->find(self::number($_GET, 'id'));
        if ($submission === null) {
            $this->leave(self::text('missing'));
        }

        return [
            'section' => 'detail',
            'view_file' => dirname(__DIR__, 2) . '/views/uploads/inbox-detail.php',
            'page_title' => self::text('detail_title', ['{reference}' => (string) $submission['reference']]),
            'data' => $this->detailData($submission),
        ];
    }

    private function leave(string $message): never
    {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => $message];
        header('Location: ' . UploadInbox::ROUTE, true, 303);
        exit;
    }

    // ── Ansichten ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $query @return array<string, mixed> */
    private function listData(array $query): array
    {
        $filter = [
            'status' => in_array($query['status'] ?? null, UploadRepository::STATUSES, true) ? (string) $query['status'] : '',
            'access_mode' => in_array($query['access'] ?? null, PublicUploadSettings::ACCESS_MODES, true) ? (string) $query['access'] : '',
            'invitation_id' => self::number($query, 'invitation'),
            'search' => mb_substr(trim(self::string($query, 'q')), 0, 100),
        ];
        $pagination = ListPagination::resolve($this->repository->count($filter), max(1, self::number($query, 'page')), self::PER_PAGE);
        $invitations = UploadInvitationService::getInstance();
        $labels = array_column($invitations->list(self::INVITATIONS), 'label', 'id');
        if ($filter['invitation_id'] > 0 && !isset($labels[$filter['invitation_id']])) {
            $labels[$filter['invitation_id']] = (string) ($invitations->find($filter['invitation_id'])['label'] ?? '#' . $filter['invitation_id']);
        }
        $items = $this->repository->list($filter, self::PER_PAGE, $pagination['offset']);

        return [
            'ready' => true,
            'items' => $items,
            'counts' => $this->repository->statusCounts(),
            'filter' => $filter,
            'invitations' => $labels,
            'pagination' => $pagination,
            'scanner' => UploadRepository::scannerActive(),
            'bulk' => self::bulkAction(),
            'folders' => $items !== [] && self::canTake(UploadInbox::MEDIA) ? $this->inbox->folders() : [],
        ];
    }

    /** @param array<string, mixed> $submission @return array<string, mixed> */
    private function detailData(array $submission): array
    {
        $files = array_map(function (array $file) use ($submission): array {
            $row = $file + ['reference' => $submission['reference']];
            $row['open'] = $this->repository->path($row) !== null;
            $row['preview'] = $row['open'] && $this->inbox->hasPreview($row);
            $row['may_adopt'] = $row['open'] && UploadRepository::mayAdopt((string) $file['scan_result']);

            return $row;
        }, $submission['files']);
        $open = array_filter($files, static fn (array $file): bool => $file['open']) !== [];

        return [
            'ready' => true,
            'submission' => $submission,
            'files' => $files,
            'open' => $open,
            'adoptable' => array_filter($files, static fn (array $file): bool => $file['may_adopt']) !== [],
            'scanner' => UploadRepository::scannerActive(),
            'folders' => $open && self::canTake(UploadInbox::MEDIA) ? $this->inbox->folders() : [],
            'form' => self::FILES_FORM,
            'is_admin' => Auth::instance()->isAdmin(),
        ];
    }

    // ── Aktionen ───────────────────────────────────────────────────────────

    public static function bulkAction(): BulkAction
    {
        $done = static fn (string $name): array => [self::text($name . '_one'), self::text($name . '_many')];
        $actions = [];
        foreach ([UploadInbox::MEDIA, UploadInbox::DOWNLOAD] as $target) {
            if (self::canTake($target)) {
                $actions[$target] = ['label' => self::text('take_' . $target), 'done' => $done('taken'), 'max' => 25];
            }
        }

        return new BulkAction('uploadInboxBulk', $actions + [
            'reject' => ['label' => self::text('reject'), 'done' => $done('rejected'), 'question' => $done('reject_question'), 'warning' => self::text('reject_warning'), 'submit' => self::text('reject'), 'danger' => true],
            'delete' => ['label' => self::text('delete'), 'done' => $done('deleted'), 'question' => $done('delete_question'), 'warning' => self::text('delete_warning'), 'submit' => self::text('delete'), 'danger' => true],
        ]);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post): array
    {
        if (!Auth::instance()->hasCapability(UploadInbox::CAPABILITY)) {
            return ['success' => false, 'error' => self::text('forbidden')];
        }
        if (!$this->repository->ready()) {
            return ['success' => false, 'error' => self::text('not_ready')];
        }

        return match (self::string($post, 'action')) {
            'bulk' => $this->handleSubmissions($post),
            'files' => $this->handleFiles($post),
            'scan' => $this->handleScan(self::number($post, 'submission_id')),
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function handleSubmissions(array $post): array
    {
        $folder = self::string($post, 'folder');
        $single = self::string($post, 'from') === 'detail' && is_array($post['ids'] ?? null) && count($post['ids']) === 1;
        $options = [
            'name' => fn (string $id): string => (string) ($this->repository->find((int) $id)['reference'] ?? ''),
            'preview' => fn (array $ids, string $action): array => $this->confirmRows($ids, $action, $single),
        ];
        if ($single) {
            $id = self::number(['id' => reset($post['ids'])], 'id');
            // Nach dem Löschen gibt es die Einsendung nicht mehr.
            $options['back'] = self::string($post, 'bulk_action') === 'delete' && self::string($post, 'bulk_confirmed') === '1' ? UploadInbox::ROUTE : self::detailUrl($id);
        }

        return self::bulkAction()->handle($post, fn (string $id, string $action): array => match ($action) {
            UploadInbox::MEDIA, UploadInbox::DOWNLOAD => $this->takeSubmission((int) $id, $action, $folder),
            'reject' => $this->reject((int) $id),
            default => $this->delete((int) $id),
        }, $options);
    }

    /**
     * @param list<string> $ids
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function confirmRows(array $ids, string $action, bool $single): array
    {
        $rows = [];
        foreach ($ids as $id) {
            $submission = $this->repository->find((int) $id);
            $row = ['id' => $id, 'cells' => [(string) ($submission['reference'] ?? $id), $submission === null ? '' : self::sender($submission), implode(', ', array_column($submission['files'] ?? [], 'original_name'))]];
            if ($submission === null) {
                $row['skip'] = self::text('missing');
            } elseif ($action === 'reject' && $submission['status'] !== UploadRepository::NEW) {
                $row['skip'] = self::text('reject_status');
            }
            $rows[] = $row + ($single ? ['fields' => ['from' => 'detail']] : []);
        }

        return ['columns' => [self::text('col_submission'), self::text('col_sender'), self::text('col_files')], 'rows' => $rows];
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function handleFiles(array $post): array
    {
        $submissionId = self::number($post, 'submission_id');
        $folder = self::string($post, 'folder');
        $actions = [];
        foreach ([UploadInbox::MEDIA, UploadInbox::DOWNLOAD] as $target) {
            if (self::canTake($target)) {
                $actions[$target] = ['label' => self::text('take_' . $target), 'done' => [self::text('file_taken_one'), self::text('file_taken_many')]];
            }
        }
        $names = array_column($this->repository->filesOf($submissionId), 'original_name', 'id');

        return (new BulkAction(self::FILES_FORM, $actions))->handle($post, function (string $id, string $target) use ($names, $folder): array {
            if (!isset($names[(int) $id])) {
                return ['success' => false, 'error' => self::text('file_missing')];
            }
            $result = $this->take((int) $id, $target, $folder);

            return $result instanceof WP_Error ? ['success' => false, 'error' => $result->get_error_message()] : ['success' => true];
        }, ['name' => static fn (string $id): string => (string) ($names[(int) $id] ?? ''), 'back' => self::detailUrl($submissionId)]);
    }

    /** @return array<string, mixed> */
    private function handleScan(int $submissionId): array
    {
        $submission = $this->repository->find($submissionId);
        $back = ['__redirect' => $submission === null ? UploadInbox::ROUTE : self::detailUrl($submissionId)];
        if ($submission === null || !UploadRepository::scannerActive()) {
            return ['success' => false, 'error' => self::text($submission === null ? 'missing' : 'no_scanner')] + $back;
        }
        if ($submission['status'] !== UploadRepository::NEW) {
            return ['success' => false, 'error' => self::text('rescan_done')] + $back;
        }
        $this->repository->scan($submissionId);

        return ['success' => true, 'message' => self::text('rescanned')] + $back;
    }

    /** @return array{type: string, ref: string, already: bool}|WP_Error */
    private function take(int $fileId, string $target, string $folder): array|WP_Error
    {
        $userId = ContentEditPermission::currentUserId();

        return match (true) {
            !self::canTake($target) => new WP_Error('upload_forbidden', self::text('forbidden')),
            $target === UploadInbox::MEDIA => $this->inbox->adoptAsMedia($fileId, $userId, $folder),
            default => $this->inbox->adoptAsDownload($fileId, $userId),
        };
    }

    /** Alle offenen Dateien einer Einsendung. @return array<string, mixed> */
    private function takeSubmission(int $id, string $target, string $folder): array
    {
        $open = array_filter($this->repository->filesOf($id), static fn (array $file): bool => $file['stored_name'] !== '');
        $errors = $open === [] ? [self::text('nothing_open')] : [];
        foreach ($open as $file) {
            $result = $this->take((int) $file['id'], $target, $folder);
            if ($result instanceof WP_Error) {
                $errors[] = $file['original_name'] . ': ' . $result->get_error_message();
            }
        }

        return $errors === [] ? ['success' => true] : ['success' => false, 'error' => implode(' ', $errors)];
    }

    /** @return array<string, mixed> */
    private function reject(int $id): array
    {
        $result = $this->repository->reject($id, ContentEditPermission::currentUserId());
        if ($result instanceof WP_Error) {
            return ['success' => false, 'error' => $result->get_error_message()];
        }
        UploadInbox::forgetPending();
        UploadInbox::audit('public_uploads.rejected', 'Einsendung der Upload-Seite abgelehnt', $id);

        return ['success' => true];
    }

    /** @return array<string, mixed> */
    private function delete(int $id): array
    {
        if (!$this->repository->delete($id)) {
            return ['success' => false, 'error' => self::text('delete_failed')];
        }
        UploadInbox::forgetPending();
        UploadInbox::audit('public_uploads.deleted', 'Einsendung der Upload-Seite gelöscht', $id);

        return ['success' => true];
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $submission */
    public static function sender(array $submission): string
    {
        foreach (['sender_name', 'user_name', 'sender_email'] as $field) {
            if ((string) ($submission[$field] ?? '') !== '') {
                return (string) $submission[$field];
            }
        }

        return self::text('sender_none');
    }

    public static function filesLabel(int $count, int $bytes): string
    {
        return self::text($count === 1 ? 'files_one' : 'files_many', ['{count}' => (string) $count, '{size}' => UploadText::bytes($bytes)]);
    }

    /** @param array<array-key, mixed> $values */
    private static function string(array $values, string $key): string
    {
        return is_string($values[$key] ?? null) ? $values[$key] : '';
    }

    /** @param array<array-key, mixed> $values */
    private static function number(array $values, string $key): int
    {
        return preg_match(BulkAction::IDS, self::string($values, $key)) === 1 ? (int) $values[$key] : 0;
    }
}
