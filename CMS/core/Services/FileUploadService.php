<?php
/**
 * File Upload Service
 *
 * Interner Upload-Endpunkt-Service für native 365CMS-Uploads.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Logger;
use CMS\Security;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class FileUploadService
{
    private static ?self $instance = null;
    private const MAX_PATH_LENGTH = 240;
    private const MAX_SEGMENTS = 12;
    private const PATH_SEGMENT_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/';

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    /**
     * Verarbeitet einen Upload-Request und gibt einen standardisierten Response zurück.
     *
     * @return array{success:bool,status:int,data:array<string,mixed>}
     */
    public function handleUploadRequest(): array
    {
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return $this->errorResponse(405, 'Ungültige Upload-Anfrage.', 'upload.invalid_method');
        }

        $auth = Auth::instance();
        $isAdmin = $auth->isAdmin();
        $isLoggedIn = $auth->isLoggedIn();

        if (!$isAdmin && !$isLoggedIn) {
            return $this->errorResponse(403, 'Nicht autorisiert.', 'upload.unauthorized');
        }

        $csrfToken = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!Security::instance()->verifyToken($csrfToken, 'media_action')) {
            return $this->errorResponse(403, 'Sicherheitsüberprüfung fehlgeschlagen.', 'upload.invalid_csrf');
        }

        $chunkAction = $_POST['chunk_action'] ?? '';
        if (is_string($chunkAction) && $chunkAction !== '') {
            return $this->handleChunk($chunkAction, (int) ($auth->getCurrentUser()->id ?? 0), $isAdmin);
        }

        $uploadFile = $_FILES['filepond'] ?? $_FILES['file'] ?? null;
        if (!is_array($uploadFile)) {
            return $this->errorResponse(400, 'Keine Datei im Upload-Request gefunden.', 'upload.missing_file');
        }

        $uploadFile = $this->normalizeUploadArray($uploadFile);
        if ($uploadFile === null) {
            return $this->errorResponse(400, 'Die Upload-Datei ist ungültig.', 'upload.invalid_file_payload');
        }

        if (!$this->isUploadedFilePayload($uploadFile)) {
            return $this->errorResponse(400, 'Die Upload-Datei ist unvollständig oder ungültig.', 'upload.invalid_file');
        }

        $target = $this->resolveTarget($isAdmin);
        if (!isset($target['path'])) {
            return $target;
        }

        return $this->store($uploadFile, $target['path'], $target['settings'], $target['user_id'], $isAdmin);
    }

    /**
     * Upload in Teilstücken (4.4.1): `chunk_action` = `start`, `append`, `finish` oder `abort`. Der Abschluss läuft durch dieselbe
     * Prüfung und Ablage wie ein einfacher Upload.
     *
     * @return array{success:bool,status:int,data:array<string,mixed>}
     */
    private function handleChunk(string $action, int $userId, bool $isAdmin): array
    {
        $chunks = Media\ChunkedUploadService::getInstance();
        $text = static fn (string $key): string => is_scalar($_POST[$key] ?? null) ? trim((string) $_POST[$key]) : '';

        if ($action === 'abort') {
            $chunks->abort($userId, $text('upload_id'));

            return $this->chunkResponse(['aborted' => true]);
        }

        if ($action === 'append') {
            $chunk = is_array($_FILES['chunk'] ?? null) ? $this->normalizeUploadArray($_FILES['chunk']) : null;
            if ($chunk === null || $chunk['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($chunk['tmp_name'])) {
                return $this->errorResponse(400, 'Das Teilstück ist nicht angekommen.', 'upload.chunk_missing');
            }
            $result = $chunks->append($userId, $text('upload_id'), max(0, (int) $text('offset')), $chunk['tmp_name'], $text('sha256'));

            return $result instanceof WP_Error ? $this->chunkError($result) : $this->chunkResponse($result);
        }

        // Ziel und Rechte gelten beim Start und noch einmal beim Abschluss (Uploads für Mitglieder können dazwischen aus sein).
        if ($action === 'finish') {
            $finished = $chunks->finish($userId, $text('upload_id'));
            if ($finished instanceof WP_Error) {
                return $this->chunkError($finished);
            }
            try {
                $_POST['target_path'] = $finished['target'];
                $target = $this->resolveTarget($isAdmin);

                return isset($target['path'])
                    ? $this->store($finished['file'], $target['path'], $target['settings'], $userId, $isAdmin)
                    : $target;
            } finally {
                Media\LocalUploadSource::discard($finished['file']['tmp_name']);
            }
        }

        if ($action !== 'start') {
            return $this->errorResponse(400, 'Unbekannte Upload-Aktion.', 'upload.chunk_action');
        }
        // „Datei ersetzen“ der Mediathek überträgt hier nur die Daten; abgeschlossen wird über `/admin/media-edit-api`.
        $replace = $text('purpose') === 'replace';
        if ($replace && (!$isAdmin || !Auth::instance()->hasCapability('manage_media'))) {
            return $this->errorResponse(403, 'Nicht autorisiert.', 'upload.unauthorized');
        }
        $target = $this->resolveTarget($isAdmin);
        if (!isset($target['path'])) {
            return $target;
        }
        $mediaService = MediaService::getInstance();
        $name = $text('name');
        $size = (int) $text('size');
        $limit = Media\ChunkedUploadService::iniBytes((string) $target['settings']['max_upload_size']);
        if (!$mediaService->isAllowedFileName($name, $target['settings'])) {
            return $this->errorResponse(422, 'Dieser Dateityp ist nicht erlaubt.', 'upload.validation_failed', ['error_code' => 'type_not_allowed']);
        }
        if ($limit > 0 && $size > $limit) {
            return $this->errorResponse(422, 'Die Datei ist zu groß. Erlaubt sind höchstens ' . $target['settings']['max_upload_size'] . 'B.', 'upload.validation_failed', ['error_code' => 'size_limit']);
        }
        $quota = $isAdmin ? 0 : Media\MemberUploadQuota::limitBytes();
        $result = $chunks->start(
            $userId,
            ['name' => $name, 'size' => $size, 'target' => $target['path'], 'purpose' => $replace ? 'replace' : 'upload', 'fingerprint' => $text('fingerprint')],
            $isAdmin ? Media\ChunkedUploadService::MAX_OPEN_ADMIN : Media\ChunkedUploadService::MAX_OPEN_MEMBER,
            $quota > 0 ? max(0, $quota - $mediaService->memberUploadBytes($userId)) : -1
        );

        return $result instanceof WP_Error ? $this->chunkError($result) : $this->chunkResponse($result);
    }

    /**
     * @param array<string,mixed> $data
     * @return array{success:bool,status:int,data:array<string,mixed>}
     */
    private function chunkResponse(array $data): array
    {
        return ['success' => true, 'status' => 200, 'data' => $data + ['success' => true, 'new_token' => Security::instance()->generateToken('media_action')]];
    }

    /** @return array{success:bool,status:int,data:array<string,mixed>} */
    private function chunkError(WP_Error $error): array
    {
        $code = $error->get_error_code();
        $status = match ($code) {
            'chunk_offset', 'chunk_incomplete' => 409,
            'chunk_unknown' => 404,
            'chunk_write' => 500,
            'chunk_disk_full' => 507,
            default => 422,
        };
        $response = $this->errorResponse($status, $error->get_error_message(), 'upload.' . $code);
        $response['data'] += ['code' => $code] + $error->get_error_data();

        return $response;
    }

    /**
     * Prüfen und ablegen, gemeinsam für einfache und zusammengesetzte Uploads.
     *
     * @param array<string,mixed> $uploadFile
     * @param array<string,mixed> $validationSettings
     * @return array{success:bool,status:int,data:array<string,mixed>}
     */
    private function store(array $uploadFile, string $targetPath, array $validationSettings, int $userId, bool $isAdmin): array
    {
        $mediaService = MediaService::getInstance();
        $validationResult = $mediaService->validateUploadFile($uploadFile, $validationSettings);
        if ($validationResult instanceof WP_Error) {
            return $this->errorResponse(
                422,
                'Die Upload-Datei erfüllt die Sicherheits- oder Formatregeln nicht.',
                'upload.validation_failed',
                [
                    'error_code' => $validationResult->get_error_code(),
                    'error_message' => $validationResult->get_error_message(),
                    'target_path' => $targetPath,
                ]
            );
        }

        // Audit 4.2.0 AP-06.6: Speicherkontingent je Mitglied, Prüfung und Ablage unter einer Sperre je Mitglied.
        $quotaLock = null;
        if (!$isAdmin) {
            $quotaLimit = Media\MemberUploadQuota::limitBytes();
            if ($quotaLimit > 0) {
                $quotaLock = Media\MemberUploadQuota::lock($userId);
                // Audit 4.3.6 FILES-05: Das Kontingent umfasst auch die Editor.js-Bilder des Mitglieds (editorjs/user-<id>).
                $quotaUsed = $mediaService->memberUploadBytes($userId);
                if (!Media\MemberUploadQuota::allows($quotaUsed, (int) ($uploadFile['size'] ?? 0), $quotaLimit)) {
                    Media\MemberUploadQuota::release($quotaLock);

                    return $this->errorResponse(
                        422,
                        'Dein Speicherplatz für Uploads ist ausgeschöpft (' . intdiv($quotaLimit, 1048576) . ' MB). Lösche nicht mehr benötigte Dateien und versuche es erneut.',
                        'upload.member_quota_exceeded',
                        ['user_id' => $userId, 'used_bytes' => $quotaUsed, 'limit_bytes' => $quotaLimit]
                    );
                }
            }
        }

        try {
            $uploadResult = $mediaService->uploadManagedFile($uploadFile, $targetPath, !$isAdmin);
        } finally {
            Media\MemberUploadQuota::release($quotaLock);
        }

        if ($uploadResult instanceof WP_Error) {
            return $this->errorResponse(
                422,
                'Datei konnte nicht gespeichert werden.',
                'upload.persist_failed',
                [
                    'error_code' => $uploadResult->get_error_code(),
                    'error_message' => $uploadResult->get_error_message(),
                    'target_path' => $targetPath,
                ]
            );
        }

        $filename = (string)($uploadResult['name'] ?? '');
        $relativePath = trim((string)($uploadResult['path'] ?? ''), '/');
        if ($relativePath === '') {
            $relativePath = trim($targetPath . '/' . $filename, '/');
        }

        $parentPath = trim(str_replace('\\', '/', dirname($relativePath)), '/.');
        $mediaDelivery = MediaDeliveryService::getInstance();
        $url = $mediaDelivery->buildAccessUrl($relativePath, true);
        $downloadUrl = $mediaDelivery->buildDeliveryUrl($relativePath, 'attachment');

        return [
            'success' => true,
            'status' => 200,
            'data' => [
                'id' => $relativePath,
                'filename' => $filename,
                'path' => $relativePath,
                'parent_path' => $parentPath,
                'url' => $url,
                'preview_url' => $mediaDelivery->buildPreviewUrl($relativePath),
                'download_url' => $downloadUrl,
                'new_token' => Security::instance()->generateToken('media_action'),
            ],
        ];
    }

    /**
     * Zielordner und Regeln des angemeldeten Kontos. Mitglieder dürfen nur in ihren eigenen Ordner, wenn Uploads für sie an sind.
     *
     * @return array{path: string, user_id: int, settings: array<string,mixed>}|array{success:bool,status:int,data:array<string,mixed>}
     */
    private function resolveTarget(bool $isAdmin): array
    {
        $targetPathRaw = $_POST['target_path'] ?? $_POST['path'] ?? '';
        $targetPathRaw = is_scalar($targetPathRaw) ? (string) $targetPathRaw : '..';
        $targetPath = $this->sanitizePath($targetPathRaw);
        if ($targetPath === null) {
            return $this->errorResponse(400, 'Ungültiger Upload-Pfad.', 'upload.invalid_target_path', ['target_path' => $targetPathRaw]);
        }

        $mediaService = MediaService::getInstance();
        $userId = (int) (Auth::instance()->getCurrentUser()->id ?? 0);
        $settings = $mediaService->getSettings();

        if (!$isAdmin) {
            $memberRoot = 'member/user-' . $userId;

            if ($userId <= 0 || empty($settings['member_uploads_enabled'])) {
                return $this->errorResponse(403, 'Uploads für Mitglieder sind nicht aktiviert.', 'upload.member_disabled', ['user_id' => $userId]);
            }

            if ($targetPath === '') {
                $targetPath = $memberRoot;
            }

            if ($targetPath !== $memberRoot && !str_starts_with($targetPath, $memberRoot . '/')) {
                return $this->errorResponse(403, 'Upload-Ziel liegt außerhalb deines erlaubten Bereichs.', 'upload.member_path_denied', ['user_id' => $userId, 'target_path' => $targetPath]);
            }

        }

        return [
            'path' => $targetPath,
            'user_id' => $userId,
            'settings' => $mediaService->buildUploadValidationSettings($settings, !$isAdmin),
        ];
    }

    private function sanitizePath(string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        $path = str_replace('\\', '/', $path);
        $path = preg_replace('/[\x00-\x1F\x7F]+/u', '', $path) ?? '';
        $path = trim($path, '/');

        if ($path === '' || strlen($path) > self::MAX_PATH_LENGTH) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
        if ($segments === [] || count($segments) > self::MAX_SEGMENTS) {
            return null;
        }

        $normalized = [];
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..' || str_starts_with($segment, '.')) {
                return null;
            }

            if (!preg_match(self::PATH_SEGMENT_PATTERN, $segment)) {
                // 4.4.6: Vorhandene Ordner mit Umlaut oder Leerzeichen aus früheren Versionen lassen sich weiter befüllen.
                $existing = Media\ManagedPath::normalize(implode('/', $segments), (string) UPLOAD_PATH);

                return $existing !== '' && is_dir(rtrim((string) UPLOAD_PATH, '/\\') . DIRECTORY_SEPARATOR . $existing) ? $existing : null;
            }

            $normalized[] = $segment;
        }

        return implode('/', $normalized);
    }

    private function normalizeUploadArray(array $uploadFile): ?array
    {
        $name = $uploadFile['name'] ?? null;
        $tmpName = $uploadFile['tmp_name'] ?? null;
        $error = $uploadFile['error'] ?? null;
        $size = $uploadFile['size'] ?? null;

        if (is_array($name) || is_array($tmpName) || is_array($error) || is_array($size)) {
            return null;
        }

        return [
            'name' => (string) $name,
            'tmp_name' => (string) $tmpName,
            'error' => is_numeric($error) ? (int) $error : UPLOAD_ERR_NO_FILE,
            'size' => is_numeric($size) ? (int) $size : 0,
            'type' => isset($uploadFile['type']) && !is_array($uploadFile['type']) ? (string) $uploadFile['type'] : '',
        ];
    }

    private function isUploadedFilePayload(array $uploadFile): bool
    {
        $tmpName = (string) ($uploadFile['tmp_name'] ?? '');
        $size = (int) ($uploadFile['size'] ?? 0);
        $fileName = trim((string) ($uploadFile['name'] ?? ''));

        if ($fileName === '' || $tmpName === '' || $size <= 0) {
            return false;
        }

        if (!is_uploaded_file($tmpName)) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string,mixed> $context
     * @return array{success:bool,status:int,data:array<string,mixed>}
     */
    private function errorResponse(int $status, string $message, string $action, array $context = []): array
    {
        $this->logFailure($action, $message, $context);

        return [
            'success' => false,
            'status' => $status,
            'data' => [
                'error' => $message,
                'new_token' => Security::instance()->generateToken('media_action'),
            ],
        ];
    }

    /**
     * @param array<string,mixed> $context
     */
    private function logFailure(string $action, string $message, array $context = []): void
    {
        Logger::instance()->withChannel('upload.service')->warning($message, $context);
        AuditLogger::instance()->log(
            AuditLogger::CAT_CONTENT,
            $action,
            $message,
            'file-upload',
            null,
            $context,
            'warning'
        );
    }
}
