<?php
/**
 * Upload-Logik für Editor.js Medien-Requests.
 *
 * @package CMSv2\Services
 */

declare(strict_types=1);

namespace CMS\Services\EditorJs;

use CMS\Logger;
use CMS\Services\Media\MemberUploadQuota;
use CMS\Services\MediaDeliveryService;
use CMS\Services\MediaService;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorJsUploadService
{
    /** Bereich => Ordner unter uploads/; ohne Slug liegen Bilder bis zum Speichern in dessen Unterordner „temp“ */
    public const BASE_FOLDERS = ['post' => 'articles', 'page' => 'pages', 'hub' => 'hub-sites', 'events' => 'events'];

    private const FEATURED_IMAGE_FILENAME_PREFIX = 'ArtikelRahmen_';

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $files
     * @return array{success:int,file?:array<string,mixed>,message?:string}
     */
    public function uploadFile(string $fieldName, bool $imagesOnly, string $targetPath = 'editorjs', array $post = [], array $files = [], bool $memberContext = false, int $quotaUserId = 0): array
    {
        $file = $files[$fieldName] ?? null;
        if (!is_array($file) || $file === []) {
            return [
                'success' => 0,
                'message' => 'Keine Datei empfangen.',
            ];
        }

        $targetPath = $this->resolveRequestedTargetPath($post, $targetPath);

        return $this->storeUploadedFile($file, $imagesOnly, $targetPath, $memberContext, $quotaUserId);
    }

    /**
     * @param array<string,mixed> $post
     */
    public function resolveRequestedTargetPath(array $post = [], string $defaultTargetPath = 'editorjs'): string
    {
        $defaultTargetPath = trim(str_replace('\\', '/', $defaultTargetPath), '/');
        if ($defaultTargetPath === '') {
            $defaultTargetPath = 'editorjs';
        }

        $contentType = isset(self::BASE_FOLDERS[(string) ($post['content_type'] ?? '')])
            ? (string) $post['content_type']
            : '';

        if ($contentType === '') {
            return $defaultTargetPath;
        }

        $folderSlug = $this->sanitizeFolderSegment((string) ($post['content_slug'] ?? ''));
        if ($folderSlug === '') {
            $folderSlug = $this->sanitizeFolderSegment((string) ($post['content_slug_fallback'] ?? ''));
        }
        if ($folderSlug === '') {
            $folderSlug = $this->sanitizeFolderSegment((string) ($post['content_title'] ?? ''));
        }
        if ($folderSlug === '') {
            $folderSlug = $this->sanitizeFolderSegment((string) ($post['content_title_fallback'] ?? ''));
        }

        $baseFolder = self::BASE_FOLDERS[$contentType];
        if ($folderSlug !== '') {
            return $baseFolder . '/' . $folderSlug;
        }

        $draftKey = $this->sanitizeFolderSegment((string) ($post['draft_key'] ?? ''));
        if ($draftKey !== '') {
            return $baseFolder . '/temp/' . $draftKey;
        }

        if ($contentType === 'events') {
            return $baseFolder;
        }

        return $defaultTargetPath;
    }

    /**
     * Prüfregeln eines Editor.js-Uploads: die gespeicherten Medien-Einstellungen (Typen, Größe, Sperrlisten), für Mitglieder
     * mit deren Typen und Größe. Audit 4.3 QUER-03: Vorher galten nur zwei Schlüssel, alles andere kam aus den
     * Werkseinstellungen (alle Typgruppen, 64M), unabhängig von der Konfiguration unter *Medien → Einstellungen*.
     *
     * @return array<string,mixed>
     */
    public function validationSettings(bool $memberContext = false): array
    {
        $media = MediaService::getInstance();

        return array_merge($media->buildUploadValidationSettings($media->getSettings(), $memberContext), [
            'sanitize_filenames' => true,
            'unique_filenames' => true,
        ]);
    }

    /**
     * `$quotaUserId` > 0: Upload eines Mitglieds, der auf dessen Speicherkontingent zählt (Audit 4.3.6 FILES-05). Prüfung und
     * Ablage laufen wie in FileUploadService unter der Sperre je Mitglied; gezählt werden `member/user-<id>` und
     * `editorjs/user-<id>`, bei `fetch_image` mit der Größe der heruntergeladenen Datei.
     *
     * @param array<string,mixed> $file
     * @return array{success:int,file?:array<string,mixed>,message?:string,code?:string}
     */
    public function storeUploadedFile(array $file, bool $imagesOnly, string $targetPath = 'editorjs', bool $memberContext = false, int $quotaUserId = 0): array
    {
        if ($imagesOnly) {
            $file = $this->normalizeImageUploadFile($file);
        }

        $extension = strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));

        if ($imagesOnly && !$this->isAllowedImageExtension($extension)) {
            return [
                'success' => 0,
                'message' => 'Nur Bilddateien sind erlaubt.',
            ];
        }

        $validationSettings = $this->validationSettings($memberContext);
        $mediaService = MediaService::getInstance();

        $quotaLock = null;
        if ($quotaUserId > 0) {
            $quotaLimit = MemberUploadQuota::limitBytes();
            if ($quotaLimit > 0) {
                $quotaLock = MemberUploadQuota::lock($quotaUserId);
                $quotaUsed = $mediaService->memberUploadBytes($quotaUserId);
                $incoming = (int) ($file['size'] ?? 0);
                $tmpName = (string) ($file['tmp_name'] ?? '');
                if ($tmpName !== '' && is_file($tmpName)) {
                    $incoming = max($incoming, (int) filesize($tmpName));
                }
                if (!MemberUploadQuota::allows($quotaUsed, $incoming, $quotaLimit)) {
                    MemberUploadQuota::release($quotaLock);
                    Logger::instance()->withChannel('editorjs.upload')->warning('Editor.js-Upload: Speicherkontingent des Mitglieds ausgeschöpft', [
                        'user_id' => $quotaUserId,
                        'used_bytes' => $quotaUsed,
                        'limit_bytes' => $quotaLimit,
                    ]);

                    return [
                        'success' => 0,
                        'code' => 'upload.member_quota_exceeded',
                        'message' => 'Dein Speicherplatz für Uploads ist ausgeschöpft (' . intdiv($quotaLimit, 1048576) . ' MB). Lösche nicht mehr benötigte Dateien und versuche es erneut.',
                    ];
                }
            }
        }

        try {
            $storedFile = $mediaService->uploadFileDetailed($file, trim($targetPath, '/'), $validationSettings, $imagesOnly);
        } finally {
            MemberUploadQuota::release($quotaLock);
        }

        if ($storedFile instanceof \CMS\WP_Error) {
            Logger::instance()->withChannel('editorjs.upload')->warning('Editor.js-Upload wurde abgelehnt', [
                'error_code' => $storedFile->get_error_code(),
                'error_message' => $this->sanitizeLogMessage($storedFile->get_error_message()),
                'target_path' => trim($targetPath, '/'),
            ]);

            return [
                'success' => 0,
                'message' => 'Datei konnte nicht hochgeladen werden. Bitte Dateityp, Größe und Bildinhalt prüfen.',
            ];
        }

        return [
            'success' => 1,
            'file' => $this->buildExistingFilePayload((string) ($storedFile['path'] ?? '')),
        ];
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $files
     * @param string $accountFolder temporärer Ordner eines Kontos ohne Administratorrolle (4.6.1); dann ohne Suche nach gleichen Bildern
     * @return array{success:int,file?:array<string,mixed>,message?:string,temp_path?:string,target_folder?:string,is_temp?:bool,expected_folder?:string,reused_existing?:bool}
     */
    public function uploadFeaturedImage(array $post = [], array $files = [], string $accountFolder = ''): array
    {
        $file = $files['image'] ?? null;
        if (!is_array($file) || $file === []) {
            return [
                'success' => 0,
                'message' => 'Keine Bilddatei empfangen.',
            ];
        }

        $contentType = in_array($post['content_type'] ?? '', ['post', 'page'], true)
            ? (string) $post['content_type']
            : 'post';

        $slug = $this->sanitizeFolderSegment((string) ($post['slug'] ?? ''));
        if ($slug === '') {
            $slug = $contentType === 'page' ? 'seitenbild' : 'artikelbild';
        }

        $baseFolder = $contentType === 'page' ? 'pages' : 'articles';
        $isNew = $accountFolder !== '' || !empty($post['is_new']);
        $subFolder = $isNew ? 'temp' : $slug;
        $targetPath = $accountFolder !== '' ? $accountFolder : $baseFolder . '/' . $subFolder;

        $file = $this->normalizeImageUploadFile($file);
        $extension = strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (!$this->isAllowedImageExtension($extension)) {
            return [
                'success' => 0,
                'message' => 'Nur Bilddateien sind erlaubt.',
            ];
        }

        $file['name'] = self::FEATURED_IMAGE_FILENAME_PREFIX . $slug . ($extension !== '' ? '.' . $extension : '');

        $mediaService = MediaService::getInstance();
        $existingDuplicate = $accountFolder !== '' ? null : $mediaService->findManagedDuplicateForUpload(
            $file,
            ['articles', 'pages'],
            ['articles/temp', 'pages/temp'],
            [self::FEATURED_IMAGE_FILENAME_PREFIX]
        );

        if ($existingDuplicate !== null) {
            $relativePath = trim((string) ($existingDuplicate['path'] ?? ''), '/');
            if ($relativePath !== '') {
                $mediaService->ensureCategory('PhinIT-Cover', 'phinit-cover');
                $mediaService->assignCategory($relativePath, 'phinit-cover');

                return [
                    'success' => 1,
                    'file' => $this->buildExistingFilePayload($relativePath),
                    'temp_path' => '',
                    'target_folder' => trim(str_replace('\\', '/', dirname($relativePath)), '/.'),
                    'is_temp' => false,
                    'expected_folder' => $baseFolder . '/' . $slug,
                    'reused_existing' => true,
                ];
            }
        }

        $result = $this->storeUploadedFile($file, true, $targetPath);

        if ($result['success'] === 1 && isset($result['file']['url'])) {
            $mediaService->ensureCategory('PhinIT-Cover', 'phinit-cover');

            $relativePath = $this->extractRelativeMediaPath((string) $result['file']['url']);

            if ($relativePath !== '') {
                $mediaService->assignCategory($relativePath, 'phinit-cover');
            }

            $result['temp_path'] = $relativePath;
            $result['target_folder'] = $targetPath;
            $result['is_temp'] = $isNew;
            $result['expected_folder'] = $baseFolder . '/' . $slug;
        }

        return $result;
    }

    private function isAllowedImageExtension(string $extension): bool
    {
        return in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico'], true);
    }

    /**
     * @param array<string,mixed> $file
     * @return array<string,mixed>
     */
    private function normalizeImageUploadFile(array $file): array
    {
        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_file($tmpName)) {
            return $file;
        }

        $detectedExtension = $this->detectImageExtensionFromFile($tmpName, (string) ($file['type'] ?? ''));
        if ($detectedExtension === '') {
            return $file;
        }

        $currentName = trim((string) ($file['name'] ?? ''));
        $currentBaseName = pathinfo($currentName !== '' ? $currentName : 'clipboard-image', PATHINFO_FILENAME);
        $currentBaseName = trim((string) $currentBaseName, " \t\n\r\0\x0B.-");
        if ($currentBaseName === '') {
            $currentBaseName = 'clipboard-image';
        }

        $file['name'] = $currentBaseName . '.' . $detectedExtension;

        return $file;
    }

    private function detectImageExtensionFromFile(string $tmpName, string $reportedMime = ''): string
    {
        $mimeCandidates = [];

        $detectedImageMime = $this->detectActualImageMimeType($tmpName);
        if ($detectedImageMime !== '') {
            $mimeCandidates[] = $detectedImageMime;
        }

        $reportedMime = strtolower(trim($reportedMime));
        if ($reportedMime !== '') {
            $mimeCandidates[] = $reportedMime;
        }

        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detectedMime = finfo_file($finfo, $tmpName);
                unset($finfo);

                if (is_string($detectedMime) && trim($detectedMime) !== '') {
                    $mimeCandidates[] = strtolower(trim($detectedMime));
                }
            }
        }

        foreach ($mimeCandidates as $mimeType) {
            $extension = match ($mimeType) {
                'image/jpeg', 'image/jpg', 'image/pjpeg' => 'jpg',
                'image/png', 'image/x-png' => 'png',
                'image/gif' => 'gif',
                'image/webp' => 'webp',
                'image/bmp', 'image/x-bmp', 'image/x-ms-bmp', 'image/ms-bmp' => 'bmp',
                'image/x-icon', 'image/vnd.microsoft.icon' => 'ico',
                default => '',
            };

            if ($extension !== '') {
                return $extension;
            }
        }

        return '';
    }

    private function detectActualImageMimeType(string $tmpName): string
    {
        if (!is_file($tmpName)) {
            return '';
        }

        if (function_exists('exif_imagetype')) {
            $imageType = @exif_imagetype($tmpName);
            if (is_int($imageType)) {
                $mimeType = image_type_to_mime_type($imageType);
                if (is_string($mimeType) && trim($mimeType) !== '') {
                    return strtolower(trim($mimeType));
                }
            }
        }

        $imageInfo = @getimagesize($tmpName);
        if (is_array($imageInfo) && isset($imageInfo['mime']) && is_string($imageInfo['mime']) && trim($imageInfo['mime']) !== '') {
            return strtolower(trim($imageInfo['mime']));
        }

        return '';
    }

    private function sanitizeFolderSegment(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/i', '-', $value) ?? '';
        $value = trim($value, '-');

        if ($value === '') {
            return '';
        }

        return function_exists('mb_substr')
            ? mb_substr($value, 0, 80)
            : substr($value, 0, 80);
    }

    private function sanitizeLogMessage(string $message): string
    {
        $message = str_replace(["\r", "\n", "\0"], ' ', $message);
        $message = preg_replace('/\s+/u', ' ', $message) ?? $message;

        return function_exists('mb_substr') ? mb_substr(trim($message), 0, 300) : substr(trim($message), 0, 300);
    }

    /**
     * @return array{url:string,name:string,size:int,extension:string}
     */
    private function buildExistingFilePayload(string $relativePath): array
    {
        $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
        if ($relativePath === '' || str_contains($relativePath, '..') || preg_match('/[\x00-\x1F\x7F]/', $relativePath) === 1) {
            return [
                'url' => '',
                'name' => '',
                'size' => 0,
                'extension' => '',
            ];
        }

        $fullPath = rtrim((string) UPLOAD_PATH, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        $mediaDelivery = MediaDeliveryService::getInstance();
        $accessUrl = $this->toRelativeMediaUrl($mediaDelivery->buildAccessUrl($relativePath, true));

        return [
            'url' => $accessUrl,
            'name' => basename($relativePath),
            'size' => is_file($fullPath) ? (int) filesize($fullPath) : 0,
            'extension' => strtolower((string) pathinfo($relativePath, PATHINFO_EXTENSION)),
        ];
    }

    private function toRelativeMediaUrl(string $url): string
    {
        $trimmedUrl = trim($url);
        if ($trimmedUrl === '') {
            return '';
        }

        $parts = parse_url($trimmedUrl);
        if (!is_array($parts)) {
            return $trimmedUrl;
        }

        $path = (string) ($parts['path'] ?? '');
        $uploadPath = '/' . trim((string) (parse_url((string) UPLOAD_URL, PHP_URL_PATH) ?? 'uploads'), '/');
        if ($path === '' || ($path !== '/media-file' && !str_starts_with($path, '/uploads/') && !str_starts_with($path, $uploadPath . '/'))) {
            return $trimmedUrl;
        }

        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
        $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#' . $parts['fragment'] : '';

        return $path . $query . $fragment;
    }

    private function extractRelativeMediaPath(string $url): string
    {
        $trimmedUrl = trim($url);
        if ($trimmedUrl === '') {
            return '';
        }

        $parts = parse_url($trimmedUrl);
        if (!is_array($parts)) {
            return '';
        }

        $path = (string) ($parts['path'] ?? '');
        if ($path === '/media-file') {
            $query = [];
            parse_str((string) ($parts['query'] ?? ''), $query);
            $relativePath = trim(str_replace('\\', '/', (string) ($query['path'] ?? '')), '/');
            return str_contains($relativePath, '..') ? '' : $relativePath;
        }

        if (str_starts_with($path, '/uploads/')) {
            $relativePath = ltrim(substr($path, strlen('/uploads/')), '/');
            return str_contains($relativePath, '..') ? '' : trim($relativePath, '/');
        }

        $uploadUrl = rtrim((string) (defined('UPLOAD_URL') ? UPLOAD_URL : ''), '/');
        if ($uploadUrl !== '' && str_starts_with($trimmedUrl, $uploadUrl)) {
            $relativePath = ltrim(substr($trimmedUrl, strlen($uploadUrl)), '/');
            return str_contains($relativePath, '..') ? '' : trim($relativePath, '/');
        }

        return '';
    }
}