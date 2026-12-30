<?php
declare(strict_types=1);

namespace CMS\Services;

use CMS\Auth;
use CMS\Contracts\LoggerInterface;
use CMS\Json;
use CMS\Logger;
use CMS\Services\Media\ImageMetadataStripper;
use CMS\Services\Media\ImageOrientation;
use CMS\Services\Media\ImageProcessor;
use CMS\Services\Media\MediaRepository;
use CMS\Services\Media\UploadHandler;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

class MediaService {

    private const BLOCKED_UPLOAD_EXTENSIONS = ['svg'];
    private const FEATURED_REPLACEMENT_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico'];
    private const DERIVATIVE_PROCESSING_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:5): Obergrenze wie ThumbnailRegenerationService::MAX_IMAGES (20 000).
     * Bisher kappte die Sammlung still bei 5 000 Originalen, die Hinweisanzeige rechnete aber mit 20 000.
     */
    private const DERIVATIVE_CANDIDATE_MAX = 20000;

    /** Release-Prüfung 4.1.0 (PERF, batch:5): Gültigkeit des Request-Zwischenspeichers der Kandidatenliste (Sekunden). */
    private const DERIVATIVE_CANDIDATE_MEMO_TTL = 10;

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:5): Kandidatenliste je Limit, damit die Medien-Werkzeuge (Thumbnails und
     * AVIF) den Upload-Baum pro Aufruf nur einmal durchlaufen. Upload und Löschen verwerfen den Eintrag.
     *
     * @var array<int, array{at:int, paths:list<string>}>
     */
    private array $derivativeCandidateMemo = [];
    private const DUPLICATE_EXAMPLES = 3;
    private const DUPLICATE_HASH_MAX_BYTES = 268435456;
    private const DEFAULT_PUBLIC_UPLOAD_CACHE_TTL = 604800;
    private const PUBLIC_UPLOAD_CACHE_TTL_OPTIONS = [259200, 604800, 2678400];

    private static array $instances = [];
    private const ATOMIC_FILE_MODE = 0640;
    /**
     * uploads/.htaccess liest der Webserver selbst. Unter Apache mit PHP-FPM läuft PHP oft unter einem anderen
     * Benutzer als Apache; mit 0640 verweigert Apache dann jede Datei unter uploads/ (403, AH00529).
     */
    private const UPLOADS_HTACCESS_MODE = 0644;
    /**
     * Kennzeile der erzeugten uploads/.htaccess (Audit 4.3.6 FILES-03/FILES-04). Fehlt sie (mitgelieferte Datei, ältere
     * Fassung nach einem Update), schreibt der Konstruktor die Datei einmal neu; sonst nur das Speichern der Einstellungen.
     */
    public const UPLOADS_POLICY_MARKER = '# 365CMS uploads-policy v2';
    /** Endungen, die unter uploads/ nie ausgeliefert werden (wie die mitgelieferte CMS/uploads/.htaccess). */
    private const UPLOADS_DENIED_EXTENSIONS = 'php[0-9]?|phtml|phar|shtml|cgi|pl|py|sh|bash|ksh|zsh|asp|aspx|jsp|jspx|js[pm]|war';
    private const PUBLIC_MEDIA_FILE_MODE = 0644;
    private const PRIVATE_MEDIA_FILE_MODE = 0640;

    private string $uploadPath;
    private string $uploadUrl;
    private string $metaFile;
    private string $settingsFile;
    /** Aufgelöste Einstellungen für isAllowedFileName()/validateLocalFile() ohne eigene Vorgabe (je Instanz gemerkt). */
    private ?array $localValidationSettings = null;
    private LoggerInterface $logger;
    private MediaRepository $repository;
    private UploadHandler $uploadHandler;
    private ImageProcessor $imageProcessor;

    // Standard folders that cannot be deleted
    private $systemFolders = ['themes', 'plugins', 'assets', 'fonts', 'dl-manager', 'form-uploads', 'member'];

    public static function getInstance(string $customRoot = ''): self {
        $key = $customRoot !== '' ? $customRoot : '__default__';

        if (!isset(self::$instances[$key])) {
            self::$instances[$key] = new self($customRoot);
        }

        return self::$instances[$key];
    }

    /**
     * Parse ini size string to bytes
     */
    private function parseSize(string $size): int {
        $unit = preg_replace('/[^bkmgtpezy]/i', '', $size);
        $size = preg_replace('/[^0-9\.]/', '', $size);
        if ($unit) {
            return (int) round((float) $size * pow(1024, stripos('bkmgtpezy', $unit[0])));
        }
        return (int) round((float) $size);
    }

    public function __construct(string $customRoot = '') {
        $this->uploadPath = $customRoot ? rtrim($customRoot, '/\\') : rtrim(UPLOAD_PATH, '/\\');
        $this->uploadUrl = rtrim(UPLOAD_URL, '/\\');
        
        // Correct URL if custom root is inside uploads
        if ($customRoot && strpos($customRoot, UPLOAD_PATH) === 0) {
            $relativePath = str_replace(UPLOAD_PATH, '', $customRoot);
            $relativePath = str_replace('\\', '/', $relativePath); // ensuring forward slashes for URL
            $relativePath = ltrim($relativePath, '/');
            $this->uploadUrl .= '/' . $relativePath;
        }

        $this->settingsFile = ABSPATH . 'config/media-settings.json';
        $this->metaFile = ABSPATH . 'config/media-meta.json';
        $this->logger = Logger::instance()->withChannel('media.service');

        $this->repository = new MediaRepository($this->uploadPath, $this->uploadUrl, $this->metaFile, $this->systemFolders, $this->logger);
        $this->imageProcessor = new ImageProcessor();
        $this->uploadHandler = new UploadHandler(
            $this->uploadPath,
            $this->repository,
            $this->imageProcessor,
            \Closure::fromCallable([$this, 'validateUploadFile']),
            $this->logger
        );

        // Audit 4.3.6 FILES-04: Die Schutzdatei wird nicht mehr bei jeder Instanziierung neu geschrieben, sondern beim
        // Speichern der Medien- bzw. Leistungs-Einstellungen. Hier nur noch lesend: Fehlt die Kennzeile der aktuellen
        // Fassung (frische Installation mit der mitgelieferten Datei, ältere Fassung nach einem Update), einmal angleichen.
        if (!$this->uploadsProtectionIsCurrent()) {
            $protectionResult = $this->syncUploadDirectoryPolicy();
            if ($protectionResult instanceof WP_Error) {
                $this->logger->warning('Upload-Verzeichnis-Schutz konnte beim Initialisieren nicht synchronisiert werden.', [
                    'error_code' => $protectionResult->get_error_code(),
                    'error_message' => $protectionResult->get_error_message(),
                ]);
            }
        }
    }

    /** Trägt uploads/.htaccess die Kennzeile der aktuellen Fassung? Nur lesend, ohne Datenbankzugriff. */
    private function uploadsProtectionIsCurrent(): bool
    {
        $content = @file_get_contents($this->uploadPath . DIRECTORY_SEPARATOR . '.htaccess', false, null, 0, 512);

        return is_string($content) && str_starts_with($content, self::UPLOADS_POLICY_MARKER . "\n");
    }

    /**
     * Get All Categories
     */
    public function getCategories(): array {
        return $this->repository->getCategories();
    }

    /**
     * Add Category
     */
    public function addCategory(string $name, string $slug = ''): bool|WP_Error {
        return $this->repository->addCategory($name, $slug);
    }

    /**
     * Delete Category
     */
    public function deleteCategory(string $slug): bool|WP_Error {
        return $this->repository->deleteCategory($slug);
    }

    /**
     * Assign Category to File
     */
    public function assignCategory(string $filePath, string $categorySlug): bool|WP_Error {
        return $this->repository->assignCategory($filePath, $categorySlug);
    }

    /**
     * @param array<int, string> $tags
     */
    public function assignTags(string $filePath, array $tags, string $mode = 'replace'): bool|WP_Error {
        return $this->repository->assignTags($filePath, $tags, $mode);
    }

    private function getDefaultSettings(): array {
        return [
            'max_upload_size' => '64M',
            'allowed_types' => ['image', 'document', 'video', 'audio', 'archive'],
            'auto_webp' => true,
            // 4.1.0 (2a): AVIF zusätzlich zu WebP (Standard aus; wirkt nur nach erfolgreicher Probe-Kodierung).
            'auto_avif' => false,
            'avif_quality' => \CMS\Services\Media\AvifDerivativeService::DEFAULT_QUALITY,
            'avif_speed' => \CMS\Services\Media\AvifDerivativeService::DEFAULT_SPEED,
            'strip_exif' => true,
            'jpeg_quality' => 85,
            'max_width' => 2560,
            'max_height' => 2560,
            'organize_month_year' => false,
            'sanitize_filenames' => true,
            'unique_filenames' => true,
            'lowercase_filenames' => false,
            'member_uploads_enabled' => false,
            'member_max_upload_size' => '5M',
            'member_allowed_types' => ['image', 'document'],
            'member_delete_own' => false,
            'generate_thumbnails' => false,
            'thumb_small_w' => 150,
            'thumb_small_h' => 150,
            'thumb_medium_w' => 300,
            'thumb_medium_h' => 300,
            'thumb_large_w' => 1024,
            'thumb_large_h' => 1024,
            'thumb_banner_w' => 1200,
            'thumb_banner_h' => 400,
            'block_dangerous_types' => true,
            'validate_image_content' => true,
            'require_login_for_upload' => true,
            'protect_uploads_dir' => true,
        ];
    }

    private function getTypeMap(): array {
        return [
            'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico'],
            'video' => ['mp4', 'webm', 'ogg', 'mov', 'avi', 'mkv', 'vtt'],
            'audio' => ['mp3', 'wav', 'aac', 'flac', 'm4a'],
            'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'rtf', 'csv'],
            'archive' => ['zip', 'rar', '7z', 'tar', 'gz'],
            'plugin' => ['zip'],
            'theme' => ['zip']
        ];
    }

    /**
     * @param array<int, string> $groups
     * @return array<int, string>
     */
    private function expandTypeGroups(array $groups): array
    {
        $typeMap = $this->getTypeMap();
        $extensions = [];

        foreach ($groups as $group) {
            foreach ($typeMap[$group] ?? [] as $extension) {
                $extensions[$extension] = true;
            }
        }

        return array_keys($extensions);
    }

    private function sanitizeSizeSetting(string $size, string $fallback): string {
        $normalized = strtoupper(str_replace(' ', '', trim($size)));
        // Bare number without unit → treat as MB (matches what the admin form sends)
        if (preg_match('/^\d+(?:\.\d+)?$/', $normalized)) {
            $normalized .= 'M';
        }
        return preg_match('/^\d+(?:\.\d+)?(?:B|K|KB|M|MB|G|GB)$/', $normalized) ? $normalized : $fallback;
    }

    private function normalizeBooleanSetting(array $settings, string $key, bool $fallback): bool {
        if (!array_key_exists($key, $settings)) {
            return $fallback;
        }

        $value = $settings[$key];

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }

            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }

        return !empty($value);
    }

    private function getSettingValue(array $settings, array $keys, mixed $fallback): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $settings)) {
                return $settings[$key];
            }
        }

        return $fallback;
    }

    /**
     * @param array<int,string> $rawValues
     * @param array<int,string> $allowedExtensions
     * @return array<int,string>
     */
    private function normalizeAllowedTypeSelection(array $rawValues, array $allowedExtensions): array
    {
        $typeMap = $this->getTypeMap();
        $allowedLookup = array_fill_keys($allowedExtensions, true);
        $normalized = [];

        foreach ($rawValues as $value) {
            $value = strtolower(trim((string) $value));
            if ($value === '') {
                continue;
            }

            if (isset($allowedLookup[$value])) {
                $normalized[$value] = true;
                continue;
            }

            foreach ($typeMap[$value] ?? [] as $extension) {
                if (isset($allowedLookup[$extension])) {
                    $normalized[$extension] = true;
                }
            }
        }

        return array_keys($normalized);
    }

    private function normalizeSettings(array $settings): array {
        $defaults = $this->getDefaultSettings();
        $allTypes = $this->expandTypeGroups(['image', 'video', 'audio', 'document', 'archive']);
        $memberTypes = $this->expandTypeGroups(['image', 'document']);

        $allowedTypes = $this->normalizeAllowedTypeSelection(
            array_map('strval', (array) $this->getSettingValue($settings, ['allowed_types'], $defaults['allowed_types'])),
            $allTypes
        );
        if ($allowedTypes === []) {
            $allowedTypes = $defaults['allowed_types'];
        }

        $memberAllowedTypes = $this->normalizeAllowedTypeSelection(
            array_map('strval', (array) $this->getSettingValue($settings, ['member_allowed_types'], $defaults['member_allowed_types'])),
            $memberTypes
        );
        if ($memberAllowedTypes === []) {
            $memberAllowedTypes = $memberTypes;
        }

        return array_merge($defaults, [
            'max_upload_size' => $this->sanitizeSizeSetting((string) $this->getSettingValue($settings, ['max_upload_size'], $defaults['max_upload_size']), $defaults['max_upload_size']),
            'allowed_types' => $allowedTypes,
            'auto_webp' => $this->normalizeBooleanSetting($settings, 'auto_webp', (bool) $defaults['auto_webp']),
            'auto_avif' => $this->normalizeBooleanSetting($settings, 'auto_avif', (bool) $defaults['auto_avif']),
            'avif_quality' => max(1, min(100, (int) $this->getSettingValue($settings, ['avif_quality'], $defaults['avif_quality']))),
            'avif_speed' => max(0, min(10, (int) $this->getSettingValue($settings, ['avif_speed'], $defaults['avif_speed']))),
            'strip_exif' => $this->normalizeBooleanSetting($settings, 'strip_exif', (bool) $defaults['strip_exif']),
            'jpeg_quality' => max(60, min(100, (int) $this->getSettingValue($settings, ['jpeg_quality'], $defaults['jpeg_quality']))),
            'max_width' => max(1, min(8000, (int) $this->getSettingValue($settings, ['max_width'], $defaults['max_width']))),
            'max_height' => max(1, min(8000, (int) $this->getSettingValue($settings, ['max_height'], $defaults['max_height']))),
            'organize_month_year' => $this->normalizeBooleanSetting($settings, 'organize_month_year', (bool) $defaults['organize_month_year']),
            'sanitize_filenames' => $this->normalizeBooleanSetting($settings, array_key_exists('sanitize_filenames', $settings) ? 'sanitize_filenames' : 'sanitize_filename', (bool) $defaults['sanitize_filenames']),
            'unique_filenames' => $this->normalizeBooleanSetting($settings, array_key_exists('unique_filenames', $settings) ? 'unique_filenames' : 'unique_filename', (bool) $defaults['unique_filenames']),
            'lowercase_filenames' => $this->normalizeBooleanSetting($settings, array_key_exists('lowercase_filenames', $settings) ? 'lowercase_filenames' : 'lowercase_filename', (bool) $defaults['lowercase_filenames']),
            'member_uploads_enabled' => $this->normalizeBooleanSetting($settings, 'member_uploads_enabled', (bool) $defaults['member_uploads_enabled']),
            'member_max_upload_size' => $this->sanitizeSizeSetting((string) $this->getSettingValue($settings, ['member_max_upload_size'], $defaults['member_max_upload_size']), $defaults['member_max_upload_size']),
            'member_allowed_types' => $memberAllowedTypes,
            'member_delete_own' => $this->normalizeBooleanSetting($settings, 'member_delete_own', (bool) $defaults['member_delete_own']),
            'generate_thumbnails' => $this->normalizeBooleanSetting($settings, 'generate_thumbnails', (bool) $defaults['generate_thumbnails']),
            'thumb_small_w' => max(50, min(4000, (int) $this->getSettingValue($settings, ['thumb_small_w', 'thumbnail_small_w'], $defaults['thumb_small_w']))),
            'thumb_small_h' => max(50, min(4000, (int) $this->getSettingValue($settings, ['thumb_small_h', 'thumbnail_small_h'], $defaults['thumb_small_h']))),
            'thumb_medium_w' => max(50, min(4000, (int) $this->getSettingValue($settings, ['thumb_medium_w', 'thumbnail_medium_w'], $defaults['thumb_medium_w']))),
            'thumb_medium_h' => max(50, min(4000, (int) $this->getSettingValue($settings, ['thumb_medium_h', 'thumbnail_medium_h'], $defaults['thumb_medium_h']))),
            'thumb_large_w' => max(50, min(6000, (int) $this->getSettingValue($settings, ['thumb_large_w', 'thumbnail_large_w'], $defaults['thumb_large_w']))),
            'thumb_large_h' => max(50, min(6000, (int) $this->getSettingValue($settings, ['thumb_large_h', 'thumbnail_large_h'], $defaults['thumb_large_h']))),
            'thumb_banner_w' => max(50, min(6000, (int) $this->getSettingValue($settings, ['thumb_banner_w', 'thumbnail_banner_w'], $defaults['thumb_banner_w']))),
            'thumb_banner_h' => max(50, min(6000, (int) $this->getSettingValue($settings, ['thumb_banner_h', 'thumbnail_banner_h'], $defaults['thumb_banner_h']))),
            'block_dangerous_types' => $this->normalizeBooleanSetting($settings, 'block_dangerous_types', (bool) $defaults['block_dangerous_types']),
            'validate_image_content' => $this->normalizeBooleanSetting($settings, 'validate_image_content', (bool) $defaults['validate_image_content']),
            'require_login_for_upload' => $this->normalizeBooleanSetting($settings, 'require_login_for_upload', (bool) $defaults['require_login_for_upload']),
            'protect_uploads_dir' => $this->normalizeBooleanSetting($settings, 'protect_uploads_dir', (bool) $defaults['protect_uploads_dir']),
        ]);
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    public function buildUploadValidationSettings(array $settings, bool $memberContext = false): array
    {
        $normalized = $this->normalizeSettings($settings);

        if (!$memberContext) {
            return $normalized;
        }

        $normalized['max_upload_size'] = (string) ($normalized['member_max_upload_size'] ?? $normalized['max_upload_size']);
        $normalized['allowed_types'] = array_values(array_map('strval', (array) ($normalized['member_allowed_types'] ?? $normalized['allowed_types'])));

        return $normalized;
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private function buildFeaturedReplacementValidationSettings(array $settings): array
    {
        $normalized = $this->buildUploadValidationSettings($settings);
        $normalized['allowed_types'] = self::FEATURED_REPLACEMENT_IMAGE_EXTENSIONS;
        $normalized['block_dangerous_types'] = true;
        $normalized['validate_image_content'] = true;

        return $normalized;
    }

    private function getDangerousExtensions(): array {
        return [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phps', 'phpt', 'phtml', 'phar', 'shtml', 'htaccess', 'htpasswd',
            'exe', 'com', 'bat', 'cmd', 'ps1', 'sh', 'pl', 'py', 'cgi', 'jar', 'msi', 'vbs', 'scr', 'dll', 'asp', 'aspx', 'jsp', 'jspx'
        ];
    }

    private function getAllowedMimeMap(): array {
        return [
            'jpg'  => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png'  => ['image/png'],
            'gif'  => ['image/gif'],
            'webp' => ['image/webp'],
            'bmp'  => ['image/bmp', 'image/x-bmp'],
            'ico'  => ['image/x-icon', 'image/vnd.microsoft.icon'],
            'mp4'  => ['video/mp4', 'video/x-m4v'],
            'webm' => ['video/webm'],
            'ogg'  => ['video/ogg', 'audio/ogg', 'application/ogg'],
            'mov'  => ['video/quicktime'],
            'avi'  => ['video/avi', 'video/x-msvideo'],
            'mkv'  => ['video/x-matroska'],
            'vtt'  => ['text/vtt', 'text/plain'],
            'mp3'  => ['audio/mpeg', 'audio/mp3'],
            'wav'  => ['audio/wav', 'audio/x-wav'],
            'aac'  => ['audio/aac', 'audio/x-aac', 'audio/x-hx-aac-adts'],
            'flac' => ['audio/flac', 'audio/x-flac'],
            'm4a'  => ['audio/m4a', 'audio/x-m4a', 'audio/mp4'],
            'pdf'  => ['application/pdf'],
            'doc'  => ['application/msword'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'xls'  => ['application/vnd.ms-excel'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'ppt'  => ['application/vnd.ms-powerpoint'],
            'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
            'txt'  => ['text/plain'],
            'rtf'  => ['text/rtf', 'application/rtf', 'text/richtext'],
            'csv'  => ['text/csv', 'text/plain', 'application/csv'],
            'zip'  => ['application/zip', 'application/x-zip-compressed', 'application/x-zip'],
            'rar'  => ['application/x-rar-compressed', 'application/vnd.rar', 'application/x-rar'],
            '7z'   => ['application/x-7z-compressed'],
            'tar'  => ['application/x-tar'],
            'gz'   => ['application/gzip', 'application/x-gzip'],
        ];
    }

    private function detectUploadedMimeType(string $tmpName, bool $preferImageInspection = false): string
    {
        if ($tmpName === '' || !is_file($tmpName)) {
            return '';
        }

        if ($preferImageInspection) {
            $imageMime = $this->detectActualImageMimeType($tmpName);
            if ($imageMime !== '') {
                return $imageMime;
            }
        }

        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $realMime = finfo_file($finfo, $tmpName);
                unset($finfo);

                if (is_string($realMime) && trim($realMime) !== '') {
                    return strtolower(trim($realMime));
                }
            }
        }

        return '';
    }

    private function detectActualImageMimeType(string $tmpName): string
    {
        if ($tmpName === '' || !is_file($tmpName)) {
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

    /**
     * @return array{ext: string}|WP_Error
     */
    private function validateFile(array $file, array $settings): array|WP_Error {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return new WP_Error('upload_error', 'File upload error code: ' . (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE));
        }

        $fileName = trim((string) ($file['name'] ?? ''));
        $tmpName = (string) ($file['tmp_name'] ?? '');
        $fileSize = (int) ($file['size'] ?? 0);

        if ($fileName === '' || $tmpName === '' || !is_file($tmpName)) {
            return new WP_Error('invalid_upload', 'Ungültige Upload-Datei.');
        }

        if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmpName) && !Media\LocalUploadSource::isTrusted($tmpName)) {
            return new WP_Error('invalid_upload_source', 'Upload-Quelle wurde nicht als HTTP-Dateiupload erkannt.');
        }

        $maxSize = $this->parseSize((string) ($settings['max_upload_size'] ?? '64M'));
        if ($fileSize > $maxSize) {
            return new WP_Error('size_limit', 'Datei ist zu groß. Maximum: ' . ($settings['max_upload_size'] ?? '64M'));
        }
        // 4.4.1: Mit Teilstücken gelten die PHP-Grenzen nicht mehr. Bilder werden aber im Speicher bereinigt; zu große brächen
        // dabei mit einem Fatal Error ab und lägen dann mit GPS-Daten im Ordner.
        $memory = Media\ChunkedUploadService::iniBytes((string) ini_get('memory_limit'));
        if ($memory > 0 && $fileSize > 16 * 1048576 && $fileSize * 3 > $memory
            && $this->isImageExtension(strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION)))) {
            return new WP_Error('image_too_heavy', sprintf('Für Bilder reicht der Arbeitsspeicher von PHP nur bis etwa %d MB.', max(16, intdiv($memory, 3 * 1048576))));
        }

        return $this->validateFileTypeAndContent($fileName, $tmpName, $settings);
    }

    /**
     * Endungs-Whitelist, Sperrlisten, MIME-Abgleich und Bildprüfung – gemeinsam für HTTP-Uploads und
     * bereits auf dem Server liegende Dateien (Content-Exchange-Import).
     *
     * @return array{ext: string}|WP_Error
     */
    private function validateFileTypeAndContent(string $fileName, string $tmpName, array $settings): array|WP_Error {
        $extensionCheck = $this->validateFileExtension($fileName, $settings);
        if ($extensionCheck instanceof WP_Error) {
            return $extensionCheck;
        }
        $ext = $extensionCheck;

        $allowedMimeMap = $this->getAllowedMimeMap();
        if (isset($allowedMimeMap[$ext])) {
            $realMime = $this->detectUploadedMimeType($tmpName, $this->isImageExtension($ext));

            if ($realMime !== '' && !in_array($realMime, $allowedMimeMap[$ext], true)) {
                return new WP_Error('mime_mismatch', sprintf('MIME-Typ "%s" passt nicht zur Dateiendung ".%s". Upload abgebrochen.', $realMime, $ext));
            }
        }

        // Dekompressionsbombe: Maße stehen im Dateikopf, die Prüfung kostet kein Dekodieren.
        if ($this->isImageExtension($ext) && !Media\ImagePixelLimit::allowsFile($tmpName)) {
            return new WP_Error('image_too_large', sprintf('Das Bild hat zu viele Pixel (Grenze: %s).', number_format(Media\ImagePixelLimit::maxPixels(), 0, ',', '.')));
        }

        if (($settings['validate_image_content'] ?? false) && $this->isImageExtension($ext) && $this->readImageSize($tmpName, 'upload_validation') === null) {
            return new WP_Error('invalid_image', 'Die Datei enthält keine gültigen Bilddaten.');
        }

        return ['ext' => $ext];
    }

    /**
     * @return string|WP_Error geprüfte Endung (kleingeschrieben) oder Ablehnungsgrund
     */
    private function validateFileExtension(string $fileName, array $settings): string|WP_Error {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if ($ext === '') {
            return new WP_Error('missing_extension', 'Die Datei hat keine erlaubte Dateiendung.');
        }

        if (in_array($ext, self::BLOCKED_UPLOAD_EXTENSIONS, true)) {
            return new WP_Error('type_blocked', 'SVG-Uploads sind aus Sicherheitsgründen deaktiviert.');
        }

        $allowedGroups = array_map('strval', (array) ($settings['allowed_types'] ?? $this->expandTypeGroups(['image', 'document'])));
        $typeMap = $this->getTypeMap();

        if (($settings['block_dangerous_types'] ?? false) && in_array($ext, $this->getDangerousExtensions(), true)) {
            return new WP_Error('dangerous_type', 'Gefährlicher Dateityp wurde blockiert: ' . $ext);
        }

        // Doppelendungen wie „shell.php.jpg“ blockieren: Apache-Setups mit AddHandler führen
        // solche Dateien sonst trotz harmloser Endung als PHP aus.
        if ($settings['block_dangerous_types'] ?? false) {
            $innerParts = array_slice(explode('.', strtolower(basename($fileName))), 1, -1);
            foreach ($innerParts as $innerPart) {
                if (in_array($innerPart, $this->getDangerousExtensions(), true)) {
                    return new WP_Error('dangerous_type', 'Gefährliche Doppelendung wurde blockiert: ' . $innerPart);
                }
            }
        }

        $isAllowed = in_array($ext, $allowedGroups, true);
        if (!$isAllowed) {
            foreach ($allowedGroups as $group) {
                if (isset($typeMap[$group]) && in_array($ext, $typeMap[$group], true)) {
                    $isAllowed = true;
                    break;
                }
            }
        }

        if (!$isAllowed) {
            return new WP_Error('type_not_allowed', 'Dateityp nicht erlaubt: ' . $ext);
        }

        return $ext;
    }

    /**
     * Öffentliche, zentrale Upload-Validierung für alle Datei-Upload-Endpunkte.
     *
     * @param array<string,mixed> $file
     * @param array<string,mixed>|null $settings
     * @return array{ext:string}|WP_Error
     */
    public function validateUploadFile(array $file, ?array $settings = null): array|WP_Error
    {
        $resolvedSettings = $settings !== null
            ? $this->normalizeSettings($settings)
            : $this->getSettings();

        return $this->validateFile($file, $resolvedSettings);
    }

    /**
     * Prüft eine bereits auf dem Server liegende Datei (z. B. aus einem entpackten Import-Archiv) wie einen Upload:
     * Endungs-Whitelist, MIME-Abgleich, Bildprüfung. Die Größengrenze des Uploads gilt hier nicht.
     * Sperrlisten und Bildprüfung sind unabhängig von den Einstellungen aktiv, weil die Quelle fremd sein kann.
     *
     * @param array<string,mixed>|null $settings
     * @return array{ext:string}|WP_Error
     */
    public function validateLocalFile(string $absolutePath, string $fileName, ?array $settings = null): array|WP_Error
    {
        if ($absolutePath === '' || trim($fileName) === '' || !is_file($absolutePath)) {
            return new WP_Error('invalid_upload', 'Ungültige Datei.');
        }

        return $this->validateFileTypeAndContent(trim($fileName), $absolutePath, $this->resolveLocalValidationSettings($settings));
    }

    /**
     * Endungsprüfung ohne Dateiinhalt (Whitelist `allowed_types`, Sperrlisten, Doppelendungen).
     *
     * @param array<string,mixed>|null $settings
     */
    public function isAllowedFileName(string $fileName, ?array $settings = null): bool
    {
        return !($this->validateFileExtension(trim($fileName), $this->resolveLocalValidationSettings($settings)) instanceof WP_Error);
    }

    /**
     * Liegt der Pfad in einem Systemordner? Anders als isProtectedPath() entscheidet allein das erste Segment.
     */
    public function isInSystemFolder(string $relativePath): bool
    {
        $first = strtolower((string) strtok(trim(str_replace('\\', '/', $relativePath), '/'), '/'));

        // `import` ist das Arbeitsverzeichnis des Importers und kein Medienordner.
        return $first !== '' && in_array($first, array_merge($this->systemFolders, ['import']), true);
    }

    /**
     * @param array<string,mixed>|null $settings
     * @return array<string,mixed>
     */
    private function resolveLocalValidationSettings(?array $settings): array
    {
        if ($settings === null && $this->localValidationSettings !== null) {
            return $this->localValidationSettings;
        }

        $resolved = $settings !== null ? $this->normalizeSettings($settings) : $this->getSettings();
        $resolved['block_dangerous_types'] = true;
        $resolved['validate_image_content'] = true;
        if ($settings === null) {
            // Sonst läse jede Dateiprüfung einer Schleife (Content-Exchange) die Einstellungsdatei erneut.
            $this->localValidationSettings = $resolved;
        }

        return $resolved;
    }

    private function isImageExtension(string $ext): bool {
        return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico'], true);
    }

    private function buildThumbnailSizes(array $settings): array {
        return [
            'small' => [(int)$settings['thumb_small_w'], (int)$settings['thumb_small_h']],
            'medium' => [(int)$settings['thumb_medium_w'], (int)$settings['thumb_medium_h']],
            'large' => [(int)$settings['thumb_large_w'], (int)$settings['thumb_large_h']],
            'banner' => [(int)$settings['thumb_banner_w'], (int)$settings['thumb_banner_h']],
        ];
    }

    private function getGeneratedVariantPaths(string $fullPath): array {
        $variants = [];
        $info = pathinfo($fullPath);
        $extension = $info['extension'] ?? '';
        if ($extension === '') {
            return $variants;
        }

        foreach (array_keys($this->buildThumbnailSizes($this->getSettings())) as $name) {
            $variants[] = $info['dirname'] . DIRECTORY_SEPARATOR . $info['filename'] . '-' . $name . '.' . $extension;
        }

        return $variants;
    }

    private function normalizeManagedRelativePath(string $path): string
    {
        $path = Media\ManagedPath::normalize($path, $this->uploadPath);
        // „./member/…“ zeigte auf dieselbe Datei, umginge aber Prüfungen auf den ersten Ordner.
        if (in_array('.', explode('/', $path), true)) {
            return '';
        }

        return $path;
    }

    /**
     * @param array<int,string> $prefixes
     * @return list<string>
     */
    private function normalizeManagedRelativePrefixes(array $prefixes): array
    {
        $normalizedPrefixes = [];

        foreach ($prefixes as $prefix) {
            $normalizedPrefix = $this->normalizeManagedRelativePath((string) $prefix);
            if ($normalizedPrefix !== '') {
                $normalizedPrefixes[$normalizedPrefix] = true;
            }
        }

        return array_keys($normalizedPrefixes);
    }

    /**
     * @param array<int,string> $prefixes
     */
    private function pathMatchesManagedPrefixes(string $relativePath, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($relativePath === $prefix || str_starts_with($relativePath, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int,string> $prefixes
     * @return list<string>
     */
    private function normalizeFilenamePrefixes(array $prefixes): array
    {
        $normalizedPrefixes = [];

        foreach ($prefixes as $prefix) {
            $normalizedPrefix = trim((string) $prefix);
            if ($normalizedPrefix !== '' && strlen($normalizedPrefix) <= 120 && preg_match('/^[A-Za-z0-9._-]+$/', $normalizedPrefix) === 1) {
                $normalizedPrefixes[$normalizedPrefix] = true;
            }
        }

        return array_keys($normalizedPrefixes);
    }

    /**
     * @param array<int,string> $prefixes
     */
    private function filenameMatchesPrefixes(string $filename, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($filename, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function containsHiddenManagedSegment(string $relativePath): bool
    {
        foreach (explode('/', trim($relativePath, '/')) as $segment) {
            if ($segment !== '' && str_starts_with($segment, '.')) {
                return true;
            }
        }

        return false;
    }

    private function resolveManagedMediaFileMode(string $relativePath): int
    {
        $normalizedPath = $this->normalizeManagedRelativePath($relativePath);
        if ($normalizedPath === '' || $this->containsHiddenManagedSegment($normalizedPath) || $this->pathMatchesManagedPrefixes($normalizedPath, ['member'])) {
            return self::PRIVATE_MEDIA_FILE_MODE;
        }

        return self::PUBLIC_MEDIA_FILE_MODE;
    }

    private function applyManagedMediaFileMode(string $absolutePath, string $relativePath): void
    {
        if (!is_file($absolutePath)) {
            return;
        }

        @chmod($absolutePath, $this->resolveManagedMediaFileMode($relativePath));
    }

    private function absoluteManagedPathToRelativePath(string $absolutePath): string
    {
        $normalizedRoot = rtrim(str_replace('\\', '/', $this->uploadPath), '/') . '/';
        $normalizedPath = str_replace('\\', '/', $absolutePath);

        if (!str_starts_with($normalizedPath, $normalizedRoot)) {
            return '';
        }

        return $this->normalizeManagedRelativePath(substr($normalizedPath, strlen($normalizedRoot)));
    }

    private function applyManagedMediaFileModeByAbsolutePath(string $absolutePath): void
    {
        $relativePath = $this->absoluteManagedPathToRelativePath($absolutePath);
        if ($relativePath === '') {
            return;
        }

        $this->applyManagedMediaFileMode($absolutePath, $relativePath);
    }

    private function applyGeneratedImageFileModes(string $absolutePath): void
    {
        $paths = [$absolutePath];
        $webpPath = preg_replace('/\.[^.]+$/', '.webp', $absolutePath);
        if (is_string($webpPath) && $webpPath !== '' && $webpPath !== $absolutePath) {
            $paths[] = $webpPath;
        }

        foreach ($this->getGeneratedVariantPaths($absolutePath) as $variantPath) {
            $paths[] = $variantPath;
        }

        // 4.1.0 (2a): AVIF-Fassungen des Originals und der Größen
        foreach (array_merge([$absolutePath], $this->getGeneratedVariantPaths($absolutePath)) as $avifSource) {
            $avifPath = \CMS\Services\Media\AvifDerivativeService::derivativePath($avifSource, 'avif');
            if ($avifPath !== '' && is_file($avifPath)) {
                $paths[] = $avifPath;
            }
        }

        foreach (array_unique($paths) as $path) {
            $this->applyManagedMediaFileModeByAbsolutePath($path);
        }
    }

    /**
     * Belegter Speicher eines Mitglieds für das Upload-Kontingent: eigener Upload-Ordner `member/user-<id>` und der Ordner
     * der Editor.js-Bilder `editorjs/user-<id>` (Audit 4.3.6 FILES-05).
     */
    public function memberUploadBytes(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        return $this->managedDirectoryBytes('member/user-' . $userId)
            + $this->managedDirectoryBytes(EditorJs\EditorJsMediaPolicy::memberTargetPath($userId));
    }

    /**
     * Eigene Uploads eines Mitglieds für die Selbstauskunft (4.4.5): Dateien aus denselben Ordnern, die für das Kontingent zählen.
     *
     * @return list<array{path:string,size:int,modified:string}>
     */
    public function memberUploads(int $userId): array
    {
        $files = [];
        foreach ($userId > 0 ? ['member/user-' . $userId, EditorJs\EditorJsMediaPolicy::memberTargetPath($userId)] : [] as $folder) {
            $absolutePath = $this->resolveManagedAbsolutePath($folder);
            if (!is_string($absolutePath) || !is_dir($absolutePath)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($absolutePath, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile() && !$file->isLink() && !str_starts_with($file->getFilename(), '.')) {
                    $files[] = [
                        'path' => $folder . '/' . str_replace('\\', '/', ltrim(substr($file->getPathname(), strlen($absolutePath)), '/\\')),
                        'size' => (int) $file->getSize(),
                        'modified' => date('c', (int) $file->getMTime()),
                    ];
                }
            }
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $files;
    }

    /** Belegter Speicher eines verwalteten Ordners in Byte (Kontingent der Mitglieder-Uploads); 0 bei ungültigem Pfad. */
    public function managedDirectoryBytes(string $relativePath): int
    {
        $absolutePath = $this->resolveManagedAbsolutePath($relativePath);

        return $absolutePath instanceof WP_Error ? 0 : Media\MemberUploadQuota::directoryBytes($absolutePath);
    }

    private function resolveManagedAbsolutePath(string $relativePath): string|WP_Error
    {
        $normalizedRelativePath = $this->normalizeManagedRelativePath($relativePath);
        if ($normalizedRelativePath === '') {
            return new WP_Error('invalid_target_path', 'Der Medienpfad ist ungültig.');
        }

        $absolutePath = rtrim($this->uploadPath, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalizedRelativePath);
        $normalizedRoot = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $this->uploadPath), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $normalizedAbsolute = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $absolutePath);

        if (!str_starts_with($normalizedAbsolute, $normalizedRoot)) {
            return new WP_Error('invalid_target_path', 'Der Medienpfad liegt außerhalb des Upload-Verzeichnisses.');
        }

        return $absolutePath;
    }

    /**
     * @param array<string,mixed> $file
     */
    private function writeReplacementImage(array $file, string $sourceExtension, string $targetAbsolutePath, string $targetExtension, int $quality): bool
    {
        $sourcePath = (string) ($file['tmp_name'] ?? '');
        if ($sourcePath === '' || !is_file($sourcePath) || !is_readable($sourcePath)) {
            return false;
        }

        if ($sourceExtension === $targetExtension) {
            return $this->moveIncomingReplacementFile($sourcePath, $targetAbsolutePath);
        }

        if (!in_array($targetExtension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true)) {
            return false;
        }

        $image = $this->loadGdImage($sourcePath, $sourceExtension);
        if (!$image instanceof \GdImage) {
            return false;
        }

        try {
            return $this->saveReplacementGdImage($image, $targetAbsolutePath, $targetExtension, $quality);
        } finally {
            unset($image);
        }
    }

    private function moveIncomingReplacementFile(string $sourcePath, string $targetPath): bool
    {
        if (is_uploaded_file($sourcePath)) {
            return move_uploaded_file($sourcePath, $targetPath);
        }

        if (Media\LocalUploadSource::isTrusted($sourcePath)) {
            return Media\LocalUploadSource::move($sourcePath, $targetPath);
        }

        if (PHP_SAPI !== 'cli') {
            return false;
        }

        if (@rename($sourcePath, $targetPath)) {
            return true;
        }

        if (!@copy($sourcePath, $targetPath)) {
            return false;
        }

        if (!@unlink($sourcePath)) {
            @unlink($targetPath);
            return false;
        }

        return true;
    }

    private function saveReplacementGdImage(\GdImage $image, string $targetPath, string $extension, int $quality): bool
    {
        $this->prepareGdImageAlpha($image);

        return match (strtolower($extension)) {
            'jpg', 'jpeg' => imagejpeg($image, $targetPath, $quality),
            'png' => imagepng($image, $targetPath, max(0, min(9, (int) round((100 - $quality) / 10)))),
            'gif' => imagegif($image, $targetPath),
            'webp' => $this->writeGdWebp($image, $targetPath, $quality),
            'bmp' => function_exists('imagebmp') ? imagebmp($image, $targetPath) : false,
            default => false,
        };
    }

    /**
     * TMP-AP06-4: `imagewebp()` meldet über 16383 px Kantenlänge Erfolg und schreibt 0 Byte. Nur eine nicht leere Datei gilt als
     * geschrieben; eine leere wird entfernt, damit der Aufrufer die Sicherung zurückspielt.
     */
    private function writeGdWebp(\GdImage $image, string $path, int $quality): bool
    {
        if (!function_exists('imagewebp') || !ImageProcessor::fitsWebp(imagesx($image), imagesy($image))) {
            return false;
        }
        $written = imagewebp($image, $path, $quality);
        clearstatcache(true, $path);
        if (!$written || !is_file($path) || (int) filesize($path) <= 0) {
            @unlink($path);

            return false;
        }

        return true;
    }

    private function restoreManagedReplacementBackup(?string $backupPath, string $targetAbsolutePath): void
    {
        if ($backupPath === null || !is_file($backupPath)) {
            return;
        }

        if (is_file($targetAbsolutePath)) {
            @unlink($targetAbsolutePath);
        }

        @rename($backupPath, $targetAbsolutePath);
    }

    /**
     * Erzeugte Fassungen eines Bildes: Größen (`-small` …) sowie WebP und AVIF des Originals und der Größen. Selbst hochgeladene
     * Dateien mit passendem Namen gehören nicht dazu. Anders als beim Löschen zählen auch veraltete Fassungen.
     *
     * @return array{files: list<string>, sizes: list<string>, webp: bool, avif: bool}
     */
    private function existingDerivatives(string $absolutePath): array
    {
        $found = ['files' => [], 'sizes' => [], 'webp' => false, 'avif' => false];
        $stem = pathinfo($absolutePath, PATHINFO_FILENAME);
        foreach (Media\AvifDerivativeService::getInstance()->sizePaths($absolutePath, false) as $index => $sizePath) {
            $candidates = $index > 0 ? ['size' => $sizePath] : [];
            foreach (['webp', 'avif'] as $format) {
                $candidates[$format] = Media\AvifDerivativeService::derivativePath($sizePath, $format);
            }
            foreach ($candidates as $kind => $candidate) {
                if ($candidate === '' || $candidate === $absolutePath || in_array($candidate, $found['files'], true) || !is_file($candidate)) {
                    continue;
                }
                $relative = $this->absoluteManagedPathToRelativePath($candidate);
                if ($relative === '' || trim((string) ($this->repository->getFileMeta($relative)['uploaded_at'] ?? '')) !== '') {
                    continue;
                }
                $found['files'][] = $candidate;
                if ($kind === 'size') {
                    $found['sizes'][] = substr(pathinfo($candidate, PATHINFO_FILENAME), strlen($stem) + 1);
                } else {
                    $found[$kind] = true;
                }
            }
        }

        return $found;
    }

    /**
     * Nach dem Ersetzen dieselben Fassungen aus dem neuen Bild erzeugen, unabhängig davon, ob die Automatik gerade an ist.
     *
     * @param array{files: list<string>, sizes: list<string>, webp: bool, avif: bool} $previous
     * @param array<string, mixed> $settings
     */
    private function rebuildDerivatives(string $absolutePath, string $relativePath, array $previous, array $settings): void
    {
        $sizes = array_intersect_key($this->buildThumbnailSizes($settings), array_flip($previous['sizes']));
        if ($sizes !== []) {
            $result = $this->imageProcessor->generateThumbnails($absolutePath, $sizes, max(60, min(100, (int) ($settings['jpeg_quality'] ?? 85))));
            if ($result instanceof WP_Error) {
                $this->logger->warning('Bildgrößen konnten nach dem Ersetzen nicht neu erzeugt werden.', [
                    'path' => $relativePath,
                    'error_code' => $result->get_error_code(),
                ]);
            }
        }
        if ($previous['webp']) {
            $this->processImageDerivativeJobItem($relativePath, true, false);
        }
        if ($previous['avif'] || !empty($settings['auto_avif'])) {
            $this->generateUploadAvifDerivatives($absolutePath, ['auto_avif' => true] + $settings);
        }
        $this->applyGeneratedImageFileModes($absolutePath);
    }

    /** Gleiches Seitenverhältnis (Abweichung bis 1 %): Der Fokuspunkt passt dann weiterhin. */
    private static function sameAspectRatio(?array $before, ?array $after): bool
    {
        $before = [(int) ($before[0] ?? 0), (int) ($before[1] ?? 0)];
        $after = [(int) ($after[0] ?? 0), (int) ($after[1] ?? 0)];
        if (min($before) <= 0 || min($after) <= 0) {
            return false;
        }

        return abs(($before[0] / $before[1]) / ($after[0] / $after[1]) - 1) <= 0.01;
    }

    /**
     * Beliebige Datei der Mediathek durch eine neue Fassung ersetzen (V50-18). Name und Adresse bleiben, alle Verweise gelten
     * weiter. Bilder dürfen das Format wechseln, andere Dateien brauchen dieselbe Endung.
     *
     * @param array<string,mixed> $file
     * @return array<string,mixed>|WP_Error
     */
    public function replaceLibraryFile(array $file, string $relativePath): array|WP_Error
    {
        $path = $this->normalizeManagedRelativePath($relativePath);
        $absolute = $path !== '' ? $this->resolveManagedAbsolutePath($path) : new WP_Error('invalid_target_path', '');
        if ($absolute instanceof WP_Error || !is_file($absolute) || $this->isProtectedPath($path)) {
            return new WP_Error('invalid_target_path', 'Die Datei wurde nicht gefunden.');
        }
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if ($this->isImageExtension($extension)) {
            return $this->replaceManagedFile($file, $path);
        }

        $newExtension = strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if ($newExtension !== $extension) {
            return new WP_Error('extension_mismatch', sprintf('Die neue Datei muss dieselbe Endung haben (.%s).', $extension));
        }
        $settings = $this->buildUploadValidationSettings($this->getSettings());
        $validation = $this->validateFile($file, ['block_dangerous_types' => true] + $settings);
        if ($validation instanceof WP_Error) {
            return $validation;
        }

        // Erst neben die alte Datei legen, dann umbenennen: Zu keinem Zeitpunkt fehlt die Datei oder ist halb geschrieben.
        $incoming = dirname($absolute) . DIRECTORY_SEPARATOR . '.replace-' . bin2hex(random_bytes(8)) . '.tmp';
        if (!$this->moveIncomingReplacementFile((string) ($file['tmp_name'] ?? ''), $incoming) || !@rename($incoming, $absolute)) {
            @unlink($incoming);

            return new WP_Error('replacement_write_failed', 'Die neue Datei konnte nicht gespeichert werden.');
        }
        @touch($absolute);
        $this->applyManagedMediaFileMode($absolute, $path);
        $this->syncReplacedFileMeta($path, (string) ($file['name'] ?? basename($path)), false);

        return [
            'path' => $path,
            'name' => basename($path),
            'url' => MediaDeliveryService::getInstance()->buildAccessUrl($path, true),
            'preview_url' => MediaDeliveryService::getInstance()->buildPreviewUrl($path),
            'rebuilt_sizes' => 0,
        ];
    }

    /**
     * Zuschnitt eines Bildes (V50-16): als neue Datei daneben oder anstelle des Originals.
     *
     * @param array{x: float, y: float, w: float, h: float} $area Ausschnitt in Prozent des aufrecht gezeigten Bildes
     * @return array<string,mixed>|WP_Error
     */
    public function cropLibraryImage(string $relativePath, array $area, bool $replace): array|WP_Error
    {
        $path = $this->normalizeManagedRelativePath($relativePath);
        $absolute = $path !== '' ? $this->resolveManagedAbsolutePath($path) : new WP_Error('invalid_target_path', '');
        if ($absolute instanceof WP_Error || !is_file($absolute) || $this->isProtectedPath($path)) {
            return new WP_Error('invalid_target_path', 'Die Datei wurde nicht gefunden.');
        }
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            return new WP_Error('invalid_target_type', 'Dieses Bildformat lässt sich nicht zuschneiden.');
        }
        if ($extension === 'gif' && Media\AvifDerivativeService::isAnimatedGif($absolute)) {
            return new WP_Error('animated', 'Animierte GIFs lassen sich nicht zuschneiden, die Animation ginge verloren.');
        }

        $settings = $this->getSettings();
        $quality = max(60, min(100, (int) ($settings['jpeg_quality'] ?? 85)));
        $temporary = Media\ChunkedUploadService::getInstance()->directory() . 'crop-' . bin2hex(random_bytes(16)) . '.tmp';
        $cropped = $this->imageProcessor->crop($absolute, $temporary, $area, max(90, $quality));
        if ($cropped instanceof WP_Error || !Media\LocalUploadSource::trust($temporary)) {
            @unlink($temporary);

            return $cropped instanceof WP_Error ? $cropped : new WP_Error('crop_failed', 'Der Zuschnitt konnte nicht gespeichert werden.');
        }
        $meta = $this->repository->getFileMeta($path);
        $focus = Media\MediaPresentation::focusAfterCrop((array) ($meta[Media\MediaPresentation::META_FOCUS] ?? []), $area);
        $file = ['name' => basename($path), 'type' => '', 'tmp_name' => $temporary, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($temporary)];
        try {
            if ($replace) {
                $result = $this->replaceManagedFile($file, $path);
            } else {
                $file['name'] = pathinfo($path, PATHINFO_FILENAME) . '-zuschnitt.' . $extension;
                $folder = str_contains($path, '/') ? dirname($path) : '';
                // Neben das Original, unter eigenem Namen, unabhängig von Datumsordnern.
                $result = $this->uploadManagedFile($file, $folder, false, ['organize_month_year' => false, 'unique_filenames' => true]);
            }
        } finally {
            Media\LocalUploadSource::discard($temporary);
        }
        if ($result instanceof WP_Error) {
            return $result;
        }
        $keep = $replace ? [] : array_intersect_key($meta, array_flip(['category', 'tags', Media\MediaLicenseService::META_KEY]));
        $this->repository->mergeFileMeta((string) $result['path'], $keep + [Media\MediaPresentation::META_FOCUS => $focus !== [] ? $focus : null]);

        return $result + ['width' => $cropped[0], 'height' => $cropped[1]];
    }

    /** Verkleinertes JPEG für die Bildbeschreibung. Dateien von Mitgliedern verlassen den Server dafür nie. */
    public function imageForDescription(string $relativePath): string|WP_Error
    {
        $path = $this->normalizeManagedRelativePath($relativePath);
        $absolute = $path !== '' ? $this->resolveManagedAbsolutePath($path) : new WP_Error('invalid_target_path', '');
        if ($absolute instanceof WP_Error || !is_file($absolute) || $this->isProtectedPath($path)) {
            return new WP_Error('invalid_target_path', 'Die Datei wurde nicht gefunden.');
        }
        // Bilder aus dem Editor der Mitglieder liegen unter `editorjs/user-<id>/`.
        if (preg_match('#^(?:member|editorjs/user-\d+)(?:/|$)#i', $path) === 1 || $this->isInSystemFolder($path)) {
            return new WP_Error('private_file', 'Für Dateien von Mitgliedern und Systemordner gibt es keine Vorschläge.');
        }

        return $this->imageProcessor->jpegPreview($absolute);
    }

    /** @return array{x: int, y: int}|array{} */
    public function getFocus(string $relativePath): array
    {
        return Media\MediaPresentation::normalizeFocus(
            $this->repository->getFileMeta($this->normalizeManagedRelativePath($relativePath))[Media\MediaPresentation::META_FOCUS] ?? null
        );
    }

    /** Eine auf anderem Weg abgelegte Datei (Import) als Original kennzeichnen, damit sie nicht als erzeugte Fassung gilt. */
    public function markAsUploaded(string $relativePath): bool
    {
        return $this->repository->mergeFileMeta($this->normalizeManagedRelativePath($relativePath), ['uploaded_at' => date('c')]);
    }

    /** Fokuspunkt speichern; die Bildmitte entfernt ihn. */
    public function setFocus(string $relativePath, mixed $focus): bool
    {
        $path = $this->normalizeManagedRelativePath($relativePath);
        if ($path === '' || !$this->repository->pathExists($path)) {
            return false;
        }
        $focus = Media\MediaPresentation::normalizeFocus($focus);

        return $this->repository->mergeFileMeta($path, [Media\MediaPresentation::META_FOCUS => $focus !== [] ? $focus : null]);
    }

    private function syncReplacedFileMeta(string $relativePath, string $originalName, bool $keepFocus = true): void
    {
        $normalizedPath = $this->normalizeManagedRelativePath($relativePath);
        if ($normalizedPath === '') {
            return;
        }

        $existingMeta = $this->repository->getFileMeta($normalizedPath);
        $currentUser = Auth::getCurrentUser();
        $uploadedBy = (string) ($currentUser->username ?? $currentUser->email ?? 'system');
        $uploaderId = isset($currentUser->id) ? (int) $currentUser->id : null;
        $category = (string) ($existingMeta['category'] ?? $this->repository->detectSystemCategory($normalizedPath) ?? '');

        // Nur die Upload-Felder ersetzen; weitere Angaben der Datei (Kategorie, Tags, Lizenz) bleiben erhalten.
        $this->repository->mergeFileMeta($normalizedPath, [
            'uploaded_at' => date('c'),
            'uploaded_by' => function_exists('mb_substr') ? mb_substr($uploadedBy, 0, 120, 'UTF-8') : substr($uploadedBy, 0, 120),
            'uploader_id' => $uploaderId,
            'original_name' => function_exists('mb_substr') ? mb_substr($originalName, 0, 180, 'UTF-8') : substr($originalName, 0, 180),
            'category' => $category,
            Media\MediaPresentation::META_REPLACED => time(),
        ] + ($keepFocus ? [] : [Media\MediaPresentation::META_FOCUS => null]));
    }


    public function syncUploadDirectoryPolicy(): bool|WP_Error
    {
        $settings = $this->getSettings();

        return $this->syncUploadsProtection((bool) ($settings['protect_uploads_dir'] ?? true));
    }

    /**
     * Schreibt uploads/.htaccess nur, wenn sich der Inhalt ändert (Audit 4.3.6 FILES-04). Ohne Schutz bleibt die Sperre
     * für Skripte und versteckte Dateien stehen; entfernt werden nur die erzeugten Kopf- und Cache-Regeln.
     */
    private function syncUploadsProtection(bool $enabled): bool|WP_Error {
        $htaccessPath = $this->uploadPath . DIRECTORY_SEPARATOR . '.htaccess';
        $content = $this->buildUploadsProtectionContent($enabled);

        if (is_file($htaccessPath) && !is_link($htaccessPath)) {
            $current = @file_get_contents($htaccessPath);
            if (is_string($current) && hash_equals(hash('sha256', $content), hash('sha256', $current))) {
                return true;
            }
        }

        if (!$this->writeFileAtomically($htaccessPath, $content, self::UPLOADS_HTACCESS_MODE)) {
            return new WP_Error(
                $enabled ? 'protection_write_failed' : 'protection_remove_failed',
                $enabled ? 'Upload-Verzeichnis-Schutz konnte nicht geschrieben werden.' : 'Upload-Verzeichnis-Schutz konnte nicht entfernt werden.'
            );
        }

        return true;
    }

    /**
     * Inhalt der uploads/.htaccess (Audit 4.3.6 FILES-03, FILES-06): Grundlage ist die mitgelieferte CMS/uploads/.htaccess
     * (ohne MultiViews, Sperre für Skript-Endungen und versteckte Dateien ohne Rücksicht auf Groß-/Kleinschreibung,
     * Ausweichregel ohne mod_authz_core). Mit Schutz kommen `Content-Disposition: attachment` für alles außer Bildern und
     * die Cache-Regeln für Bilder dazu; auch die Bildregel beachtet die Groß-/Kleinschreibung nicht (`foto.JPG`).
     */
    private function buildUploadsProtectionContent(bool $enabled): string
    {
        $content = self::UPLOADS_POLICY_MARKER . "\n"
            . "# Erzeugt von 365CMS (MediaService). Wird beim Speichern der Medien-Einstellungen neu geschrieben.\n"
            . "# Uploads are public media, never executable application code.\n"
            . "Options -Indexes -MultiViews -ExecCGI\n"
            . "\n"
            . "# Deny hidden files and common server-side/script formats, even if a handler\n"
            . "# is configured for them by the hosting environment.\n"
            . "<FilesMatch \"(?i)^(?:\\..*|.*\\.(?:" . self::UPLOADS_DENIED_EXTENSIONS . "))$\">\n"
            . "    <IfModule mod_authz_core.c>\n"
            . "        Require all denied\n"
            . "    </IfModule>\n"
            . "    <IfModule !mod_authz_core.c>\n"
            . "        Order Allow,Deny\n"
            . "        Deny from all\n"
            . "    </IfModule>\n"
            . "</FilesMatch>\n";

        if (!$enabled) {
            return $content;
        }

        $cachePolicy = $this->resolvePublicUploadCachePolicy();
        $cacheTtl = (int) ($cachePolicy['ttl'] ?? self::DEFAULT_PUBLIC_UPLOAD_CACHE_TTL);
        $cacheHeader = !empty($cachePolicy['enabled'])
            ? 'public, max-age=' . $cacheTtl . ', s-maxage=' . $cacheTtl . ', stale-while-revalidate=60, stale-if-error=300'
            : 'public, no-cache, must-revalidate, max-age=0';
        $expiresRule = !empty($cachePolicy['enabled'])
            ? 'access plus ' . $cacheTtl . ' seconds'
            : 'access plus 0 seconds';

        return $content
            . "\n"
            . "<IfModule mod_headers.c>\n"
            . "    Header always set X-Content-Type-Options \"nosniff\"\n"
            . "    Header always set Content-Disposition \"attachment\"\n"
            . "</IfModule>\n"
            . "<FilesMatch \"(?i)\\.(avif|bmp|gif|ico|jpe?g|png|webp)$\">\n"
            . "    <IfModule mod_headers.c>\n"
            . "        Header always unset Content-Disposition\n"
            . "        Header always set Content-Disposition \"inline\"\n"
            // `Header set` (nicht `always`): ersetzt den Wert der Haupt-.htaccess in derselben Tabelle; mit
            // `always` sendete Apache zwei widersprüchliche Cache-Control-Köpfe (TMP-AP05-5).
            . "        Header set Cache-Control \"" . $cacheHeader . "\"\n"
            . "        Header always set Vary \"Accept-Encoding\"\n"
            . "    </IfModule>\n"
            . "    <IfModule mod_expires.c>\n"
            . "        ExpiresActive On\n"
            . "        ExpiresDefault \"" . $expiresRule . "\"\n"
            . "    </IfModule>\n"
            . "</FilesMatch>\n";
    }

    /** @return array{enabled:bool,ttl:int} */
    private function resolvePublicUploadCachePolicy(): array
    {
        $enabled = true;
        $ttl = self::DEFAULT_PUBLIC_UPLOAD_CACHE_TTL;

        try {
            $db = \CMS\Database::instance();
            $rows = $db->get_results(
                "SELECT option_name, option_value FROM {$db->getPrefix()}settings WHERE option_name IN ('perf_browser_cache', 'perf_browser_cache_ttl')"
            ) ?: [];

            foreach ($rows as $row) {
                $name = (string) ($row->option_name ?? '');
                $value = (string) ($row->option_value ?? '');

                if ($name === 'perf_browser_cache') {
                    $enabled = $value !== '0';
                }

                if ($name === 'perf_browser_cache_ttl') {
                    $configuredTtl = (int) $value;
                    if (in_array($configuredTtl, self::PUBLIC_UPLOAD_CACHE_TTL_OPTIONS, true)) {
                        $ttl = $configuredTtl;
                    }
                }
            }
        } catch (\Throwable) {
            return ['enabled' => $enabled, 'ttl' => $ttl];
        }

        return ['enabled' => $enabled, 'ttl' => $ttl];
    }

    private function reEncodeImage(string $path, string $ext, int $quality): bool {
        if (!function_exists('imagejpeg')) {
            return false;
        }

        $ext = strtolower($ext);
        $image = $this->loadGdImage($path, $ext);

        if ($image === false) {
            return false;
        }

        $this->prepareGdImageAlpha($image);
        $saved = match ($ext) {
            'jpg', 'jpeg' => imagejpeg($image, $path, $quality),
            'png' => imagepng($image, $path, max(0, min(9, (int)round((100 - $quality) / 10)))),
            'gif' => imagegif($image, $path),
            'webp' => $this->writeGdWebp($image, $path, $quality),
            'bmp' => function_exists('imagebmp') ? imagebmp($image, $path) : false,
            default => false,
        };

        unset($image);
        return $saved;
    }

    /**
     * Bestimmte Clipboard-/Browser-Uploads lassen sich via GD laden und zu WebP wandeln,
     * hinterlassen aber trotzdem ein Original, das einzelne Browser nicht mehr sauber
     * rendern. Für klassische Browserformate schreiben wir das gespeicherte Original daher
     * einmal als saubere Datei neu (aufrecht gedreht, Transparenz erhalten, ohne Metadaten).
     * WebP und JPEG/PNG, die GD nicht neu kodieren kann, verlieren ihre Metadaten verlustfrei.
     *
     * @param array<string,mixed> $settings
     */
    private function repairUploadedBrowserImage(string $absolutePath, string $storedName, array $settings): void
    {
        if (empty($settings['strip_exif'])) {
            return;
        }

        $extension = strtolower((string) pathinfo($storedName, PATHINFO_EXTENSION));
        if (!in_array($extension, ImageMetadataStripper::EXTENSIONS, true)) {
            return;
        }

        if (!is_file($absolutePath) || !is_readable($absolutePath) || !is_writable($absolutePath)) {
            return;
        }

        $quality = max(60, min(100, (int) ($settings['jpeg_quality'] ?? 85)));
        if ($extension !== 'webp' && $this->reEncodeImage($absolutePath, $extension, $quality)) {
            return;
        }

        $this->stripImageMetadataLosslessly($absolutePath, $settings);
    }

    /**
     * `strip_exif` für originalerhaltende Uploads (Mediathek, Mitgliederbereich, Bildersatz, Bilder im Editor):
     * EXIF/GPS, XMP, IPTC und Kommentare entfernen, ohne neu zu kodieren. Die Bilddaten bleiben unverändert, eine
     * gesetzte Ausrichtung bleibt als einziges Tag stehen (Media\ImageMetadataStripper).
     *
     * @param array<string,mixed> $settings
     */
    private function stripImageMetadataLosslessly(string $absolutePath, array $settings): void
    {
        if (empty($settings['strip_exif'])) {
            return;
        }

        $extension = strtolower((string) pathinfo($absolutePath, PATHINFO_EXTENSION));
        if (!in_array($extension, ImageMetadataStripper::EXTENSIONS, true) || !is_file($absolutePath)) {
            return;
        }

        $status = ImageMetadataStripper::stripFile($absolutePath);
        if ($status === ImageMetadataStripper::STATUS_FAILED || $status === ImageMetadataStripper::STATUS_UNSUPPORTED) {
            $this->logger->warning('Bild-Metadaten konnten nach dem Upload nicht entfernt werden.', [
                'path' => $absolutePath,
                'status' => $status,
            ]);
        }
    }

    /**
     * GD schreibt den Alphakanal von PNG nur mit `imagesavealpha(true)`; Standard ist `false`, ein RGBA-PNG würde
     * deckend. Palettenbilder behalten ihren transparenten Index ohnehin.
     */
    private function prepareGdImageAlpha(\GdImage $image): void
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function processManagedImageUpload(string $absolutePath, string $storedName, array $settings, bool $preserveOriginalImage = true): void
    {
        $extension = strtolower((string) pathinfo($storedName, PATHINFO_EXTENSION));
        if (!$this->isImageExtension($extension) || !is_file($absolutePath)) {
            return;
        }

        $quality = max(60, min(100, (int) ($settings['jpeg_quality'] ?? 85)));

        if ($preserveOriginalImage) {
            $this->stripImageMetadataLosslessly($absolutePath, $settings);
        } else {
            $this->repairUploadedBrowserImage($absolutePath, $storedName, $settings);

            $maxWidth = max(1, (int) ($settings['max_width'] ?? 2560));
            $maxHeight = max(1, (int) ($settings['max_height'] ?? 2560));

            $resizeResult = $this->imageProcessor->resizeToFit($absolutePath, $maxWidth, $maxHeight, $quality);
            if ($resizeResult instanceof WP_Error) {
                $this->logger->warning('Originalbild konnte nach dem Upload nicht auf Maximalmaße skaliert werden.', [
                    'path' => $absolutePath,
                    'error_code' => $resizeResult->get_error_code(),
                    'error_message' => $resizeResult->get_error_message(),
                ]);
            }
        }

        if (!$preserveOriginalImage && !empty($settings['generate_thumbnails'])) {
            $thumbnailResult = $this->imageProcessor->generateThumbnails($absolutePath, $this->thumbnailSizesFor($absolutePath, $settings), $quality);
            if ($thumbnailResult instanceof WP_Error) {
                $this->logger->warning('Bild-Thumbnails konnten nach dem Upload nicht erzeugt werden.', [
                    'path' => $absolutePath,
                    'error_code' => $thumbnailResult->get_error_code(),
                    'error_message' => $thumbnailResult->get_error_message(),
                ]);
            }
        }

        if (!empty($settings['auto_webp'])) {
            $this->generateUploadWebpDerivative($absolutePath, $quality);
        }
        $this->generateUploadAvifDerivatives($absolutePath, $settings);

        $this->applyGeneratedImageFileModes($absolutePath);
    }

    /**
     * 4.1.0 (2a): AVIF nach WebP – je Bildgröße, nur behalten, wenn kleiner (AvifDerivativeService).
     *
     * @param array<string, mixed> $settings
     */
    private function generateUploadAvifDerivatives(string $absolutePath, array $settings): void
    {
        if (empty($settings['auto_avif']) || !is_file($absolutePath)) {
            return;
        }
        // Release-Prüfung 4.1.0 (PERF-410-48): Die AVIF-Kodierung aller Größen ist der teuerste Schritt des Uploads.
        // Wo die Antwort vorab beendet werden kann (FPM, LiteSpeed), läuft sie danach; sonst wie bisher sofort.
        if (PHP_SAPI !== 'cli' && (function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request'))) {
            self::$deferredAvifPaths[$absolutePath] = true;
            if (!self::$deferredAvifRegistered) {
                self::$deferredAvifRegistered = true;
                register_shutdown_function(function (): void {
                    $this->runDeferredAvifGeneration();
                });
            }

            return;
        }
        $this->generateAvifNow($absolutePath);
    }

    /** @var array<string, true> */
    private static array $deferredAvifPaths = [];
    private static bool $deferredAvifRegistered = false;

    private function runDeferredAvifGeneration(): void
    {
        if (self::$deferredAvifPaths === []) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        @ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(max(120, (int) ini_get('max_execution_time')));
        }
        foreach (array_keys(self::$deferredAvifPaths) as $path) {
            $this->generateAvifNow($path);
        }
        self::$deferredAvifPaths = [];
    }

    private function generateAvifNow(string $absolutePath): void
    {
        if (!is_file($absolutePath)) {
            return;
        }
        try {
            $avif = \CMS\Services\Media\AvifDerivativeService::getInstance();
            if ($avif->isSupported()) {
                $avif->generateForImage($absolutePath);
                $this->applyGeneratedImageFileModes($absolutePath);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('AVIF-Fassungen konnten nach dem Upload nicht erzeugt werden.', [
                'path' => $absolutePath,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    private function generateUploadWebpDerivative(string $absolutePath, int $quality): void
    {
        if (!is_file($absolutePath) || !is_readable($absolutePath)) {
            return;
        }

        $extension = strtolower((string) pathinfo($absolutePath, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif'], true)) {
            return;
        }

        $webpPath = preg_replace('/\.[^.]+$/', '.webp', $absolutePath);
        if (!is_string($webpPath) || $webpPath === '' || $webpPath === $absolutePath) {
            return;
        }

        clearstatcache(true, $absolutePath);
        $sourceSize = (int) (filesize($absolutePath) ?: 0);

        clearstatcache(true, $webpPath);
        if (is_file($webpPath) && (int) (filesize($webpPath) ?: 0) === 0) {
            // TMP-AP06-4: leere Begleitdatei aus älteren Versionen entfernen, sonst gilt sie als vorhanden.
            @unlink($webpPath);
        }
        if (is_file($webpPath)) {
            $webpTime = (int) (filemtime($webpPath) ?: 0);
            $sourceTime = (int) (filemtime($absolutePath) ?: 0);
            if ($webpTime >= $sourceTime) {
                $existingWebpSize = (int) (filesize($webpPath) ?: 0);
                if ($sourceSize > 0 && $existingWebpSize > 0 && $existingWebpSize >= $sourceSize) {
                    @unlink($webpPath);
                }

                return;
            }
        }

        $webpResult = $this->imageProcessor->convertToWebP($absolutePath, $quality);
        if ($webpResult instanceof WP_Error) {
            $this->logger->warning('WebP-Begleitdatei konnte nach dem Upload nicht erzeugt werden.', [
                'path' => $absolutePath,
                'error_code' => $webpResult->get_error_code(),
                'error_message' => $webpResult->get_error_message(),
            ]);

            return;
        }

        clearstatcache(true, $webpPath);
        $webpSize = is_file($webpPath) ? (int) (filesize($webpPath) ?: 0) : 0;
        if ($sourceSize > 0 && $webpSize > 0 && $webpSize >= $sourceSize) {
            @unlink($webpPath);
        }
    }

    private function readImageSize(string $path, string $context = 'image'): ?array
    {
        $result = $this->runImageOperation('getimagesize', $path, $context, static fn (): array|false => getimagesize($path));

        return is_array($result) ? $result : null;
    }

    private function loadGdImage(string $path, string $ext): \GdImage|false
    {
        $loader = match ($ext) {
            'jpg', 'jpeg' => 'imagecreatefromjpeg',
            'png' => 'imagecreatefrompng',
            'gif' => 'imagecreatefromgif',
            'webp' => 'imagecreatefromwebp',
            'bmp' => 'imagecreatefrombmp',
            default => null,
        };

        if ($loader === null || !function_exists($loader) || !is_file($path) || !is_readable($path)) {
            return false;
        }

        if (!Media\ImagePixelLimit::allowsFile($path)) {
            return false;
        }

        $result = $this->runImageOperation($loader, $path, 'reencode', static fn () => $loader($path));
        if (!$result instanceof \GdImage) {
            return false;
        }

        // GD verwirft die EXIF-Daten beim Speichern: Ausrichtung vorher auf die Pixel anwenden (nur JPEG).
        return in_array($ext, ['jpg', 'jpeg'], true) ? ImageOrientation::orient($result, $path) : $result;
    }

    private function runImageOperation(string $operation, string $path, string $context, callable $callback): mixed
    {
        $warning = null;

        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });

        try {
            $result = $callback();
        } finally {
            restore_error_handler();
        }

        if (($result === false || $result === null) && $warning !== null) {
            $this->logger->warning('Medien-Bildoperation fehlgeschlagen.', [
                'operation' => $operation,
                'path' => $path,
                'context' => $context,
                'warning' => $warning,
            ]);
        }

        return $result;
    }

    /**
     * Get Media Settings
     * 
     * @return array
     */
    public function getSettings(): array {
        $defaults = $this->getDefaultSettings();

        if (!file_exists($this->settingsFile)) {
            return $defaults;
        }

        $content = file_get_contents($this->settingsFile);
        if (!$content) {
            return $defaults;
        }

        $settings = Json::decodeArray($content, []);
        return $this->normalizeSettings(is_array($settings) ? $settings : []);
    }

    /**
     * Save Media Settings
     * 
     * @param array $settings
     * @return bool|WP_Error
     */
    public function saveSettings(array $settings): bool|WP_Error {
        $settings = $this->normalizeSettings($settings);
        $protectionResult = $this->syncUploadsProtection((bool)($settings['protect_uploads_dir'] ?? false));
        if ($protectionResult instanceof WP_Error) {
            return $protectionResult;
        }
        
        $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return new WP_Error('json_error', 'Invalid settings data');
        }

        if (!$this->writeFileAtomically($this->settingsFile, $json . "\n")) {
            return new WP_Error('write_error', 'Could not write settings file');
        }
        $this->localValidationSettings = null;

        return true;
    }

    /**
     * List items in a directory
     * 
     * @param string $path Relative path from UPLOAD_PATH
     * @return array|WP_Error Array of items or WP_Error on failure
     */
    public function getItems(string $path = ''): array|WP_Error {
        return $this->repository->getItems($path);
    }

    /**
     * Audit 4.2.0 (AP-12.3): nur die Unterordner eines Ordners, ohne Dateien zu lesen.
     *
     * @return list<array{name: string, path: string}>|WP_Error
     */
    public function getFolders(string $path = ''): array|WP_Error {
        return $this->repository->getFolders($path);
    }

    /**
     * Read-only recursive inventory of managed media files.
     *
     * The result is intentionally capped so admin analysis views stay bounded
     * even on large installations.
     *
     * @return list<array<string,mixed>>
     */
    public function collectManagedFileInventory(int $limit = 5000): array
    {
        $limit = max(1, min(10000, $limit));
        $inventory = [];
        foreach ($this->iterateManagedFiles() as $item) {
            $inventory[] = $item;
            if (count($inventory) >= $limit) {
                break;
            }
        }

        return $inventory;
    }

    /**
     * Alle Originale ohne Obergrenze (4.4.6, Export). Erzeugte Größen sowie WebP- und AVIF-Fassungen neben ihrem Original
     * zählen nicht mit; selbst hochgeladene Dateien mit solchen Namen schon.
     *
     * @return \Generator<int, array<string,mixed>>
     */
    public function iterateOriginalFiles(): \Generator
    {
        $root = rtrim($this->uploadPath, '/\\') . DIRECTORY_SEPARATOR;
        foreach ($this->iterateManagedFiles(false) as $item) {
            $absolutePath = $root . $item['path'];
            if ($item['uploaded_at'] === ''
                && (Media\AvifDerivativeService::isGeneratedSize($absolutePath) || Media\AvifDerivativeService::isCompanionFormat($absolutePath))) {
                continue;
            }
            yield $item;
        }
    }

    /** @return \Generator<int, array<string,mixed>> */
    private function iterateManagedFiles(bool $withUrls = true): \Generator
    {
        $root = rtrim($this->uploadPath, '/\\');

        if (!is_dir($root) || !is_readable($root)) {
            return;
        }

        $meta = $this->repository->loadMeta();

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
        } catch (\Throwable $exception) {
            $this->logger->warning('Medien-Inventur konnte nicht initialisiert werden.', [
                'exception' => $exception->getMessage(),
            ]);

            return;
        }

        $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';

        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo || !$item->isFile()) {
                continue;
            }

            $absolutePath = $item->getPathname();
            if (!is_readable($absolutePath)) {
                continue;
            }

            $normalizedAbsolutePath = str_replace('\\', '/', $absolutePath);
            if (!str_starts_with($normalizedAbsolutePath, $normalizedRoot)) {
                continue;
            }

            $relativePath = ltrim(substr($normalizedAbsolutePath, strlen($normalizedRoot)), '/');
            $normalizedPath = $this->normalizeManagedRelativePath($relativePath);
            if ($normalizedPath === '') {
                continue;
            }

            $metaData = is_array($meta['files'][$normalizedPath] ?? null) ? $meta['files'][$normalizedPath] : [];
            $category = (string) ($metaData['category'] ?? $this->repository->detectSystemCategory($normalizedPath) ?? '');
            $size = $item->getSize();
            $modified = $item->getMTime();

            yield [
                'name' => basename($normalizedPath),
                'path' => $normalizedPath,
                'url' => $withUrls ? $this->repository->buildPublicUrl($normalizedPath) : '',
                'preview_url' => $withUrls ? $this->repository->buildPreviewUrl($normalizedPath) : '',
                'type' => strtolower((string) pathinfo($normalizedPath, PATHINFO_EXTENSION)),
                'size' => $size >= 0 ? (int) $size : 0,
                'modified' => $modified > 0 ? (int) $modified : null,
                'category' => $category,
                'tags' => array_values(array_filter(array_map('strval', (array) ($metaData['tags'] ?? [])))),
                'uploaded_at' => trim((string) ($metaData['uploaded_at'] ?? '')),
                'uploaded_by' => trim((string) ($metaData['uploaded_by'] ?? '')),
                'original_name' => trim((string) ($metaData['original_name'] ?? '')),
                'is_system' => $this->repository->isSystemPath($normalizedPath),
            ];
        }
    }

    /**
     * Findet eine bereits verwaltete Datei mit identischem Inhalt zu einer eingehenden Upload-Datei.
     *
     * Der Pfad bleibt bewusst read-only: Es wird nichts verschoben, gelöscht oder umgeschrieben. Aufrufer
     * können die gefundene Medienreferenz direkt wiederverwenden und dadurch doppelte physische Dateien
     * vermeiden.
     *
     * @param array<string,mixed> $file
     * @param array<int,string> $candidatePrefixes Relative Ordnerpräfixe, die durchsucht werden sollen. Leer = alle verwalteten Dateien.
     * @param array<int,string> $excludedPrefixes Relative Ordnerpräfixe, die übersprungen werden sollen.
     * @param array<int,string> $candidateFilenamePrefixes Optionale Dateinamenspräfixe für zusätzliche Eingrenzung.
     * @return array{name:string,path:string,size:int,type:string}|null
     */
    public function findManagedDuplicateForUpload(array $file, array $candidatePrefixes = [], array $excludedPrefixes = [], array $candidateFilenamePrefixes = []): ?array
    {
        $sourcePath = (string) ($file['tmp_name'] ?? '');
        if ($sourcePath === '' || !is_file($sourcePath) || !is_readable($sourcePath)) {
            return null;
        }

        $sourceSize = filesize($sourcePath);
        if ($sourceSize === false || $sourceSize <= 0 || $sourceSize > self::DUPLICATE_HASH_MAX_BYTES) {
            return null;
        }

        $sourceHash = @hash_file('sha256', $sourcePath);
        if (!is_string($sourceHash) || $sourceHash === '') {
            return null;
        }

        $root = rtrim($this->uploadPath, '/\\');
        if (!is_dir($root) || !is_readable($root)) {
            return null;
        }

        $candidatePrefixes = $this->normalizeManagedRelativePrefixes($candidatePrefixes);
        $excludedPrefixes = $this->normalizeManagedRelativePrefixes($excludedPrefixes);
        $candidateFilenamePrefixes = $this->normalizeFilenamePrefixes($candidateFilenamePrefixes);
        $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
        } catch (\Throwable $exception) {
            $this->logger->warning('Medien-Duplikatsuche konnte nicht initialisiert werden.', [
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }

        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo || !$item->isFile() || !$item->isReadable()) {
                continue;
            }

            $absolutePath = $item->getPathname();
            $normalizedAbsolutePath = str_replace('\\', '/', $absolutePath);
            if (!str_starts_with($normalizedAbsolutePath, $normalizedRoot)) {
                continue;
            }

            $relativePath = ltrim(substr($normalizedAbsolutePath, strlen($normalizedRoot)), '/');
            $normalizedPath = $this->normalizeManagedRelativePath($relativePath);
            if ($normalizedPath === '' || $this->containsHiddenManagedSegment($normalizedPath)) {
                continue;
            }

            if ($this->pathMatchesManagedPrefixes($normalizedPath, $excludedPrefixes)) {
                continue;
            }

            if ($candidatePrefixes !== [] && !$this->pathMatchesManagedPrefixes($normalizedPath, $candidatePrefixes)) {
                continue;
            }

            if ($candidateFilenamePrefixes !== [] && !$this->filenameMatchesPrefixes(basename($normalizedPath), $candidateFilenamePrefixes)) {
                continue;
            }

            if ((int) $item->getSize() !== (int) $sourceSize) {
                continue;
            }

            $candidateHash = @hash_file('sha256', $absolutePath);
            if (!is_string($candidateHash) || !hash_equals($sourceHash, $candidateHash)) {
                continue;
            }

            $mimeType = function_exists('mime_content_type') ? @mime_content_type($absolutePath) : '';

            return [
                'name' => basename($normalizedPath),
                'path' => $normalizedPath,
                'size' => (int) $sourceSize,
                'type' => is_string($mimeType) ? $mimeType : '',
            ];
        }

        return null;
    }

    /**
     * Create a new folder
     */
    public function createFolder(string $name, string $parentPath = ''): bool|WP_Error {
        return $this->uploadHandler->createFolder($parentPath, $name);
    }

    /**
     * Upload a file. Liefert nur den gespeicherten Dateinamen (öffentliche Signatur); den Pfad samt Datumsordner
     * (`organize_month_year`) liefert uploadFileDetailed().
     */
    public function uploadFile(array $file, string $targetPath = '', ?array $validationSettings = null, bool $preserveOriginalImage = false): string|WP_Error {
        $result = $this->uploadFileDetailed($file, $targetPath, $validationSettings, $preserveOriginalImage);

        return $result instanceof WP_Error ? $result : (string) ($result['name'] ?? '');
    }

    /**
     * Upload mit den Prüfregeln des Aufrufers (Editor.js, Theme-Logo). Ergebnis wie UploadHandler::uploadFile(): `path` ist
     * der tatsächliche Ablagepfad relativ zu uploads/, mit Datumsordner, wenn `organize_month_year` gilt; `size` ist die
     * Größe nach dem Entfernen der Metadaten.
     *
     * Audit 4.3.6 FILES-01: Vorher wurde der Pfad aus Ziel und Dateiname neu gebaut, ohne Datumsordner. EXIF/GPS-Entfernung,
     * WebP/AVIF-Fassungen und Dateimodus liefen dann ins Leere, und Editor.js speicherte eine URL ohne Datumsordner (404).
     *
     * @param array<string,mixed> $file
     * @return array<string,mixed>|WP_Error
     */
    public function uploadFileDetailed(array $file, string $targetPath = '', ?array $validationSettings = null, bool $preserveOriginalImage = false): array|WP_Error
    {
        // Release-Prüfung 4.1.0 (PERF, batch:5): neue Datei, gemerkte Kandidatenliste verwerfen.
        $this->derivativeCandidateMemo = [];
        $settings = $this->getSettings();
        $result = $this->uploadHandler->uploadFile(
            $file,
            $targetPath,
            false,
            $validationSettings
        );
        if ($result instanceof WP_Error) {
            return $result;
        }

        $storedName = (string) ($result['name'] ?? '');
        $storedRelativePath = trim(str_replace('\\', '/', (string) ($result['path'] ?? '')), '/');
        if ($storedRelativePath === '') {
            $storedRelativePath = trim(($targetPath !== '' ? trim($targetPath, '/\\') . '/' : '') . $storedName, '/');
        }
        $result['path'] = $storedRelativePath;
        $storedAbsolutePath = rtrim($this->uploadPath, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storedRelativePath);

        $this->postProcessStoredUpload($storedAbsolutePath, $storedName, $settings, $preserveOriginalImage);

        clearstatcache(true, $storedAbsolutePath);
        if (is_file($storedAbsolutePath)) {
            $result['size'] = (int) filesize($storedAbsolutePath);
        }

        return $result;
    }

    /** Schritte nach dem Ablegen einer Editor.js-/Logo-Datei: Metadaten, WebP/AVIF-Fassungen, Dateimodus. */
    private function postProcessStoredUpload(string $storedAbsolutePath, string $storedName, array $settings, bool $preserveOriginalImage): void
    {
        if ($preserveOriginalImage) {
            $this->stripImageMetadataLosslessly($storedAbsolutePath, $settings);
        } else {
            $this->repairUploadedBrowserImage($storedAbsolutePath, $storedName, $settings);
        }

        if (!empty($settings['auto_webp'])) {
            $quality = max(60, min(100, (int) ($settings['jpeg_quality'] ?? 85)));
            $this->generateUploadWebpDerivative($storedAbsolutePath, $quality);
        }
        $this->generateUploadAvifDerivatives($storedAbsolutePath, $settings);

        $this->applyGeneratedImageFileModes($storedAbsolutePath);
    }

    /**
     * Reparatur nach Audit 4.3.6 FILES-01: Bis 4.3.5 speicherte Editor.js bei eingeschalteten Datumsordnern die URL
     * `<ziel>/<name>`, die Datei lag aber unter `<ziel>/JJJJ/MM/TT/<name>` (ohne Entfernen der Metadaten und ohne
     * WebP/AVIF). Gibt es zum verwiesenen, fehlenden Pfad genau eine solche Datei, wird sie an den verwiesenen Pfad
     * verschoben (die gespeicherten Inhalte bleiben unverändert gültig) und wie ein neuer Upload nachbearbeitet.
     *
     * Wird die Datei im Datumsordner oder eine ihrer erzeugten Fassungen selbst irgendwo verwendet (`$referencedSet`,
     * z. B. ein Upload ab 4.3.6 mit gleichem Namen wie eine früher gelöschte Datei, ein über die Bildauswahl eingefügter
     * Datumspfad oder ein von einem Mitglied gesetzter Verweis auf den Ordner eines anderen Kontos), bleibt sie liegen:
     * Das Verschieben würde diese Verwendung zerstören. Status dann `referenced`.
     *
     * Status: `exists` (Pfad vorhanden), `not_found`, `ambiguous` (mehrere Datumsordner), `referenced` (Kandidat selbst
     * verwendet), `would_repair` (Trockenlauf), `repaired`, `failed`.
     *
     * @param array<string, mixed> $referencedSet alle verwiesenen Pfade relativ zu uploads/ als Schlüssel (media_usage)
     * @return array{status:string, path:string, from?:string, candidates?:list<string>, referenced?:list<string>, message?:string}
     */
    public function repairMisplacedDatedUpload(string $referencedPath, array $referencedSet, bool $dryRun = false): array
    {
        $path = $this->normalizeManagedRelativePath($referencedPath);
        if ($path === '' || $this->containsHiddenManagedSegment($path)) {
            return ['status' => 'not_found', 'path' => $path];
        }
        if ($this->pathExists($path)) {
            return ['status' => 'exists', 'path' => $path];
        }

        $directory = trim(str_replace('\\', '/', dirname($path)), './');
        $name = basename($path);
        $root = rtrim($this->uploadPath, '/\\');
        $escape = static fn (string $value): string => (string) preg_replace('/[*?\[\]\\\\]/', '\\\\$0', $value);
        $pattern = $escape($root . '/' . ($directory !== '' ? $directory . '/' : ''))
            . '[0-9][0-9][0-9][0-9]/[0-9][0-9]/[0-9][0-9]/' . $escape($name);
        $candidates = [];
        foreach (glob($pattern, GLOB_NOSORT) ?: [] as $candidate) {
            if (is_file($candidate) && !is_link($candidate)) {
                $candidates[] = ltrim(str_replace('\\', '/', substr($candidate, strlen($root))), '/');
            }
        }
        sort($candidates);
        if ($candidates === []) {
            return ['status' => 'not_found', 'path' => $path];
        }
        if (count($candidates) > 1) {
            return ['status' => 'ambiguous', 'path' => $path, 'candidates' => $candidates];
        }
        $from = $candidates[0];
        $inUse = [];
        $fromDirectory = dirname($from);
        [$fromBase] = \CMS\Services\Trash\MediaTrashProvider::splitFilename(basename($from));
        foreach (array_merge([basename($from)], array_map(static fn (string $suffix): string => $fromBase . $suffix, \CMS\Services\Trash\MediaTrashProvider::companionSuffixes(basename($from)))) as $movedName) {
            if (isset($referencedSet[$fromDirectory . '/' . $movedName])) {
                $inUse[] = $fromDirectory . '/' . $movedName;
            }
        }
        if ($inUse !== []) {
            return ['status' => 'referenced', 'path' => $path, 'from' => $from, 'referenced' => $inUse];
        }
        if ($dryRun) {
            return ['status' => 'would_repair', 'path' => $path, 'from' => $from];
        }

        $moved = $this->moveFile($from, $path);
        if ($moved instanceof WP_Error) {
            return ['status' => 'failed', 'path' => $path, 'from' => $from, 'message' => $moved->get_error_message()];
        }

        $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        $this->derivativeCandidateMemo = [];
        $this->postProcessStoredUpload($absolute, $name, $this->getSettings(), $this->isImageExtension(strtolower((string) pathinfo($name, PATHINFO_EXTENSION))));

        return ['status' => 'repaired', 'path' => $path, 'from' => $from];
    }

    /**
     * Verwalteter Medien-Upload für Bibliothek und Member-Bereich.
     * Wendet Pfad-Organisation, Dateinamensregeln, Maximalmaße und Thumbnails an.
     *
     * @param array<string,mixed> $file
     * @param array<string,mixed> $overrides abweichende Einstellungen des CMS selbst, z. B. ohne Datumsordner
     * @return array<string,mixed>|WP_Error
     */
    public function uploadManagedFile(array $file, string $targetPath = '', bool $memberContext = false, array $overrides = []): array|WP_Error
    {
        $settings = $overrides + $this->buildUploadValidationSettings($this->getSettings(), $memberContext);
        $result = $this->uploadHandler->uploadFile($file, $targetPath, false, $settings);

        if ($result instanceof WP_Error) {
            return $result;
        }

        $storedRelativePath = trim((string) ($result['path'] ?? ''), '/');
        if ($storedRelativePath === '') {
            $storedRelativePath = trim(($targetPath !== '' ? trim($targetPath, '/\\') . '/' : '') . (string) ($result['name'] ?? ''), '/');
            $result['path'] = $storedRelativePath;
        }

        $storedAbsolutePath = rtrim($this->uploadPath, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storedRelativePath);
        $this->processManagedImageUpload($storedAbsolutePath, (string) ($result['name'] ?? basename($storedRelativePath)), $settings, true);
        $this->applyManagedMediaFileMode($storedAbsolutePath, $storedRelativePath);

        // strip_exif kann die Datei verkleinert haben.
        clearstatcache(true, $storedAbsolutePath);
        if (isset($result['size']) && is_file($storedAbsolutePath)) {
            $result['size'] = (int) filesize($storedAbsolutePath);
        }

        return $result;
    }

    /**
     * Ersetzt eine bestehende Bilddatei unter derselben Medien-Referenz.
     * Dadurch bleiben alle Verwendungen in Beiträgen und Seiten unverändert gültig.
     *
     * @param array<string,mixed> $file
     * @return array<string,mixed>|WP_Error
     */
    public function replaceManagedFile(array $file, string $targetRelativePath): array|WP_Error
    {
        $normalizedTargetPath = $this->normalizeManagedRelativePath($targetRelativePath);
        if ($normalizedTargetPath === '') {
            return new WP_Error('invalid_target_path', 'Der Zielpfad für den Bildersatz ist ungültig.');
        }

        $targetExtension = strtolower((string) pathinfo($normalizedTargetPath, PATHINFO_EXTENSION));
        if (!$this->isImageExtension($targetExtension)) {
            return new WP_Error('invalid_target_type', 'Es können nur vorhandene Bilddateien ersetzt werden.');
        }

        $settings = $this->buildFeaturedReplacementValidationSettings($this->getSettings());
        $validation = $this->validateFile($file, $settings);
        if ($validation instanceof WP_Error) {
            return $validation;
        }

        $sourceExtension = strtolower((string) ($validation['ext'] ?? ''));
        if (!$this->isImageExtension($sourceExtension)) {
            return new WP_Error('invalid_replacement_type', 'Bitte eine gültige Bilddatei zum Ersetzen hochladen.');
        }

        $targetAbsolutePath = $this->resolveManagedAbsolutePath($normalizedTargetPath);
        if ($targetAbsolutePath instanceof WP_Error) {
            return $targetAbsolutePath;
        }

        $targetDirectory = dirname($targetAbsolutePath);
        if (!is_dir($targetDirectory) && !@mkdir($targetDirectory, 0755, true) && !is_dir($targetDirectory)) {
            return new WP_Error('target_dir_missing', 'Das Zielverzeichnis für den Bildersatz konnte nicht erstellt werden.');
        }

        if (!is_writable($targetDirectory)) {
            return new WP_Error('target_dir_not_writable', 'Das Zielverzeichnis für den Bildersatz ist nicht beschreibbar.');
        }

        $backupPath = null;
        if (is_file($targetAbsolutePath)) {
            $backupPath = $targetAbsolutePath . '.replace.' . str_replace('.', '', uniqid('', true));
            if (!@rename($targetAbsolutePath, $backupPath)) {
                return new WP_Error('backup_failed', 'Die bestehende Bilddatei konnte vor dem Ersetzen nicht gesichert werden.');
            }
        }

        // 4.4.1 (V50-18): Bis 4.4.0 zeigten erzeugte Größen nach dem Ersetzen weiter das alte Bild, ebenso WebP und AVIF, wenn
        // die Automatik aus war. Vorhandene Fassungen vorher merken und nach dem Ersetzen aus dem neuen Bild neu erzeugen.
        $previous = $this->existingDerivatives($targetAbsolutePath);
        $previousSize = $backupPath !== null ? $this->readImageSize($backupPath, 'replace') : null;

        try {
            $quality = max(60, min(100, (int) ($settings['jpeg_quality'] ?? 85)));
            $replacementStored = $this->writeReplacementImage($file, $sourceExtension, $targetAbsolutePath, $targetExtension, $quality);
            if (!$replacementStored) {
                $this->restoreManagedReplacementBackup($backupPath, $targetAbsolutePath);

                return new WP_Error('replacement_write_failed', 'Die neue Bilddatei konnte nicht gespeichert werden.');
            }

            // Fassungen gelten nur, wenn sie nicht älter als das Original sind.
            @touch($targetAbsolutePath);
            clearstatcache(true, $targetAbsolutePath);
            $this->applyManagedMediaFileMode($targetAbsolutePath, $normalizedTargetPath);
            foreach ($previous['files'] as $derivative) {
                @unlink($derivative);
            }
            // AVIF erst nach den Größen, sonst fehlten deren Fassungen.
            $this->processManagedImageUpload($targetAbsolutePath, basename($normalizedTargetPath), ['auto_avif' => false] + $settings, true);
            $this->rebuildDerivatives($targetAbsolutePath, $normalizedTargetPath, $previous, $settings);
            $this->syncReplacedFileMeta(
                $normalizedTargetPath,
                (string) ($file['name'] ?? basename($normalizedTargetPath)),
                self::sameAspectRatio($previousSize, $this->readImageSize($targetAbsolutePath, 'replace'))
            );
            $this->derivativeCandidateMemo = [];

            if ($backupPath !== null && is_file($backupPath)) {
                @unlink($backupPath);
            }

            return [
                'path' => $normalizedTargetPath,
                'name' => basename($normalizedTargetPath),
                'url' => MediaDeliveryService::getInstance()->buildAccessUrl($normalizedTargetPath, true),
                'preview_url' => MediaDeliveryService::getInstance()->buildPreviewUrl($normalizedTargetPath),
                'rebuilt_sizes' => count($previous['sizes']),
            ];
        } catch (\Throwable $exception) {
            $this->restoreManagedReplacementBackup($backupPath, $targetAbsolutePath);
            $this->logger->warning('Bildersatz in der Medienverwaltung fehlgeschlagen.', [
                'path' => $normalizedTargetPath,
                'exception' => $exception->getMessage(),
            ]);

            return new WP_Error('replacement_failed', 'Die Bilddatei konnte nicht ersetzt werden.');
        }
    }

    /**
     * Ensure a custom category exists (creates it if missing).
     * Returns the slug on success.
     */
    public function ensureCategory(string $name, string $slug): string
    {
        return $this->repository->ensureCategory($name, $slug);
    }

    /**
     * Move a file to a new relative path inside the upload directory.
     * Updates meta (keeps category, uploader etc.) and updates thumbnail variants.
     * Returns the new relative path (forward slashes) or WP_Error.
     */
    public function moveFile(string $relativeOldPath, string $relativeNewPath): string|WP_Error
    {
        $result = $this->uploadHandler->moveFile($relativeOldPath, $relativeNewPath);
        return $result instanceof WP_Error ? $result : trim(str_replace('\\', '/', $relativeNewPath), '/');
    }

    public function pathExists(string $relativePath): bool
    {
        return $this->repository->pathExists($relativePath);
    }

    public function directoryExists(string $relativePath): bool
    {
        return $this->repository->isDirectory($relativePath);
    }

    public function isProtectedPath(string $relativePath): bool
    {
        return $this->repository->isSystemPath($relativePath);
    }

    /**
     * Delete an item (file or folder)
     */
    public function deleteItem(string $path): bool|WP_Error {
        // Release-Prüfung 4.1.0 (PERF, batch:5): gelöschte Datei, gemerkte Kandidatenliste verwerfen.
        $this->derivativeCandidateMemo = [];
        // 4.1.0 (2a): erzeugte Fassungen (Größen, WebP, AVIF) eines Bildes mit entfernen. Vor dem Löschen ermitteln,
        // weil dafür Zeitstempel und Metadaten der Quelle gebraucht werden.
        $derivatives = $this->collectDerivativesForDeletion($path);

        $result = $this->uploadHandler->deleteItem($path);
        if ($result !== true) {
            return $result;
        }

        foreach ($derivatives as $derivative) {
            if (is_file($derivative) && @unlink($derivative)) {
                $relative = $this->absoluteManagedPathToRelativePath($derivative);
                if ($relative !== '') {
                    $this->repository->purgeMetaForPath($relative);
                }
            }
        }

        return true;
    }

    /**
     * @return list<string> absolute Pfade
     */
    private function collectDerivativesForDeletion(string $path): array
    {
        $normalized = $this->normalizeManagedRelativePath($path);
        if ($normalized === '') {
            return [];
        }
        $absolute = $this->resolveManagedAbsolutePath($normalized);
        if ($absolute instanceof WP_Error || !is_file($absolute)) {
            return [];
        }

        try {
            return \CMS\Services\Media\AvifDerivativeService::getInstance()->derivativesToDelete(
                $absolute,
                function (string $candidate): bool {
                    $relative = $this->absoluteManagedPathToRelativePath($candidate);

                    // Eigenständig hochgeladene Dateien haben eigene Metadaten (uploaded_at) und bleiben stehen.
                    return $relative === '' || trim((string) ($this->repository->getFileMeta($relative)['uploaded_at'] ?? '')) !== '';
                }
            );
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Rename an item
     */
    public function renameItem(string $oldPath, string $newName): bool|WP_Error {
        return $this->uploadHandler->renameItem($oldPath, $newName);
    }

    /** Name nach dem Umbenennen; weicht ab, wenn der gewünschte Name Umlaute, Leerzeichen oder Sonderzeichen enthält (4.4.6). */
    public function renameTargetName(string $path, string $newName): string|WP_Error
    {
        return $this->uploadHandler->renameTargetName($path, $newName);
    }

    /**
     * Build a read-only duplicate map for the provided managed media paths.
     *
     * Files are grouped by byte size first and only same-sized candidates are
     * hashed with SHA-256. This keeps the library view deterministic without
     * hashing every visible file unnecessarily.
     *
     * @param array<int, string> $relativePaths
     * @return array<string, array{group_id:string,hash:string,short_hash:string,duplicate_count:int,duplicate_paths:list<string>,size:int}>
     */
    public function buildDuplicateHashMap(array $relativePaths): array
    {
        $candidatesBySize = [];
        $seenPaths = [];

        foreach ($relativePaths as $relativePath) {
            $normalizedPath = $this->normalizeManagedRelativePath((string) $relativePath);
            if ($normalizedPath === '' || isset($seenPaths[$normalizedPath])) {
                continue;
            }
            $seenPaths[$normalizedPath] = true;

            $absolutePath = $this->resolveManagedAbsolutePath($normalizedPath);
            if ($absolutePath instanceof WP_Error || !is_file($absolutePath) || !is_readable($absolutePath)) {
                continue;
            }

            $fileSize = filesize($absolutePath);
            if ($fileSize === false || $fileSize < 0) {
                continue;
            }

            if ($fileSize > self::DUPLICATE_HASH_MAX_BYTES) {
                continue;
            }

            $candidatesBySize[(string) $fileSize][] = [
                'path' => $normalizedPath,
                'absolute_path' => $absolutePath,
                'size' => (int) $fileSize,
            ];
        }

        $duplicates = [];
        $groupNumber = 0;

        foreach ($candidatesBySize as $candidates) {
            if (count($candidates) < 2) {
                continue;
            }

            $candidatesByHash = [];
            foreach ($candidates as $candidate) {
                $hash = @hash_file('sha256', (string) $candidate['absolute_path']);
                if (!is_string($hash) || $hash === '') {
                    continue;
                }

                $candidatesByHash[$hash][] = $candidate;
            }

            foreach ($candidatesByHash as $hash => $hashGroup) {
                if (count($hashGroup) < 2) {
                    continue;
                }

                $groupNumber++;
                $examples = array_column(array_slice($hashGroup, 0, self::DUPLICATE_EXAMPLES + 1), 'path');

                foreach ($hashGroup as $candidate) {
                    $path = (string) $candidate['path'];
                    $duplicates[$path] = [
                        'group_id' => 'sha256-' . $groupNumber,
                        'hash' => $hash,
                        'short_hash' => substr($hash, 0, 12),
                        'duplicate_count' => count($hashGroup),
                        // Nur Beispiele: Die volle Liste je Datei wüchse quadratisch und sprengt bei vielen gleichen Dateien den Speicher.
                        'duplicate_paths' => array_slice(array_values(array_diff($examples, [$path])), 0, self::DUPLICATE_EXAMPLES),
                        'size' => (int) $candidate['size'],
                    ];
                }
            }
        }

        return $duplicates;
    }

    /**
     * Collect managed source images that can be processed in a chunked derivative job.
     *
     * Generated thumbnail variants are skipped to avoid recursive `-small-small` files.
     * The result is intentionally capped so the job state stays small and predictable.
     *
     * @return list<string>
     */
    public function collectImageDerivativeProcessingCandidates(int $limit = 1000): array
    {
        $limit = max(1, min(self::DERIVATIVE_CANDIDATE_MAX, $limit));
        $memo = $this->derivativeCandidateMemo[$limit] ?? null;
        if ($memo !== null && time() - $memo['at'] <= self::DERIVATIVE_CANDIDATE_MEMO_TTL) {
            return $memo['paths'];
        }

        $root = rtrim($this->uploadPath, '/\\');
        if (!is_dir($root) || !is_readable($root)) {
            return [];
        }

        $paths = [];
        $fileMeta = $this->repository->loadMeta()['files'];

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
        } catch (\Throwable $exception) {
            $this->logger->warning('Medien-Derivat-Kandidaten konnten nicht gelesen werden.', [
                'exception' => $exception->getMessage(),
            ]);

            return [];
        }

        foreach ($iterator as $item) {
            if (count($paths) >= $limit) {
                break;
            }

            if (!$item instanceof \SplFileInfo || !$item->isFile()) {
                continue;
            }

            $absolutePath = $item->getPathname();
            // Release-Prüfung 4.1.0 (PERF, batch:5): Endung und Derivat-Namen zuerst prüfen (reine Zeichenkettenprüfung),
            // is_readable() nur noch für echte Kandidaten statt für jede der 6 bis 7 Derivatdateien je Original.
            $extension = strtolower((string) pathinfo($absolutePath, PATHINFO_EXTENSION));
            if (!in_array($extension, self::DERIVATIVE_PROCESSING_IMAGE_EXTENSIONS, true) || $this->isGeneratedDerivativeVariant($absolutePath, $fileMeta)) {
                continue;
            }

            if (!is_readable($absolutePath)) {
                continue;
            }

            $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';
            $normalizedAbsolutePath = str_replace('\\', '/', $absolutePath);
            if (!str_starts_with($normalizedAbsolutePath, $normalizedRoot)) {
                continue;
            }

            $relativePath = ltrim(substr($normalizedAbsolutePath, strlen($normalizedRoot)), '/');
            $normalizedPath = $this->normalizeManagedRelativePath($relativePath);
            if ($normalizedPath === '') {
                continue;
            }

            $paths[] = $normalizedPath;
        }

        sort($paths, SORT_NATURAL);

        $paths = array_values(array_unique($paths));
        $this->derivativeCandidateMemo[$limit] = ['at' => time(), 'paths' => $paths];

        return $paths;
    }

    /**
     * Process one image derivative job item. Designed for small chunks to avoid timeouts.
     *
     * @return array{path:string,status:string,detail:string,webp:string,thumbnails:string}
     */
    public function processImageDerivativeJobItem(string $relativePath, bool $generateWebp, bool $generateThumbnails): array
    {
        $normalizedPath = $this->normalizeManagedRelativePath($relativePath);
        if ($normalizedPath === '') {
            return [
                'path' => '',
                'status' => 'failed',
                'detail' => 'Ungültiger Medienpfad.',
                'webp' => 'skipped',
                'thumbnails' => 'skipped',
            ];
        }

        if (!$generateWebp && !$generateThumbnails) {
            return [
                'path' => $normalizedPath,
                'status' => 'skipped',
                'detail' => 'Keine Derivat-Aktion ausgewählt.',
                'webp' => 'skipped',
                'thumbnails' => 'skipped',
            ];
        }

        $absolutePath = $this->resolveManagedAbsolutePath($normalizedPath);
        if ($absolutePath instanceof WP_Error || !is_file($absolutePath) || !is_readable($absolutePath)) {
            return [
                'path' => $normalizedPath,
                'status' => 'failed',
                'detail' => 'Datei nicht lesbar oder nicht vorhanden.',
                'webp' => 'skipped',
                'thumbnails' => 'skipped',
            ];
        }

        $extension = strtolower((string) pathinfo($absolutePath, PATHINFO_EXTENSION));
        if (!in_array($extension, self::DERIVATIVE_PROCESSING_IMAGE_EXTENSIONS, true) || $this->isGeneratedDerivativeVariant($absolutePath)) {
            return [
                'path' => $normalizedPath,
                'status' => 'skipped',
                'detail' => 'Nicht unterstütztes Bild oder bereits erzeugtes Derivat.',
                'webp' => 'skipped',
                'thumbnails' => 'skipped',
            ];
        }

        $settings = $this->getSettings();
        $quality = max(60, min(100, (int) ($settings['jpeg_quality'] ?? 85)));
        $webpStatus = 'skipped';
        $thumbnailStatus = 'skipped';
        $errors = [];

        if ($generateThumbnails) {
            $thumbnailResult = $this->imageProcessor->generateThumbnails($absolutePath, $this->thumbnailSizesFor($absolutePath, $settings), $quality);
            if ($thumbnailResult instanceof WP_Error) {
                $thumbnailStatus = 'failed';
                $errors[] = 'Thumbnails: ' . $thumbnailResult->get_error_message();
            } else {
                $thumbnailStatus = 'done';
            }
        }

        if ($generateWebp) {
            if ($extension === 'webp') {
                $webpStatus = 'skipped';
            } else {
                // 4.3.7: auch die erzeugten Größen (neue Vorschaubilder machen deren WebP-Fassungen ungültig) und nur
                // behalten, was kleiner ist; eine größere WebP-Datei lieferte <picture> sonst statt des Originals aus.
                $webpSources = array_filter(
                    array_merge([$absolutePath], $this->getGeneratedVariantPaths($absolutePath)),
                    static fn (string $file): bool => is_file($file)
                );
                foreach ($webpSources as $webpSource) {
                    $webpResult = $this->createSmallerWebp($webpSource, $quality);
                    if ($webpResult instanceof WP_Error) {
                        $webpStatus = 'failed';
                        $errors[] = 'WebP: ' . $webpResult->get_error_message();
                        break;
                    }
                    if ($webpResult) {
                        $webpStatus = 'done';
                    }
                }
            }
        }

        $this->applyGeneratedImageFileModes($absolutePath);

        if ($errors !== []) {
            $this->logger->warning('Medien-Derivat-Job konnte ein Bild nicht vollständig verarbeiten.', [
                'path' => $normalizedPath,
                'errors' => $errors,
            ]);

            return [
                'path' => $normalizedPath,
                'status' => 'failed',
                'detail' => implode('; ', array_slice($errors, 0, 2)),
                'webp' => $webpStatus,
                'thumbnails' => $thumbnailStatus,
            ];
        }

        $didWork = $webpStatus === 'done' || $thumbnailStatus === 'done';

        return [
            'path' => $normalizedPath,
            'status' => $didWork ? 'processed' : 'skipped',
            'detail' => $didWork ? 'Derivate erzeugt.' : 'Keine passende Derivat-Aktion notwendig.',
            'webp' => $webpStatus,
            'thumbnails' => $thumbnailStatus,
        ];
    }

    /**
     * 4.1.0 (2a): AVIF für ein Originalbild und seine erzeugten Größen (Auftrag „AVIF nachgenerieren“).
     *
     * @return array{path:string, status:string, detail:string, created:int}
     *   status `processed` (mindestens eine Datei erzeugt), `skipped` oder `failed`
     */
    public function processAvifJobItem(string $relativePath): array
    {
        $normalizedPath = $this->normalizeManagedRelativePath($relativePath);
        $absolutePath = $normalizedPath !== '' ? $this->resolveManagedAbsolutePath($normalizedPath) : new WP_Error('invalid_path', '');
        if ($absolutePath instanceof WP_Error || !is_file($absolutePath) || !is_readable($absolutePath)) {
            return ['path' => $normalizedPath, 'status' => 'failed', 'detail' => 'Datei nicht lesbar oder nicht vorhanden.', 'created' => 0];
        }
        if ($this->isGeneratedDerivativeVariant($absolutePath)) {
            return ['path' => $normalizedPath, 'status' => 'skipped', 'detail' => 'Erzeugte Größe.', 'created' => 0];
        }

        $results = \CMS\Services\Media\AvifDerivativeService::getInstance()->generateForImage($absolutePath);
        $this->applyGeneratedImageFileModes($absolutePath);
        $created = count(array_filter($results, static fn (string $status): bool => $status === \CMS\Services\Media\AvifDerivativeService::STATUS_CREATED));
        $failed = count(array_filter($results, static fn (string $status): bool => $status === \CMS\Services\Media\AvifDerivativeService::STATUS_FAILED));

        if ($failed > 0 && $created === 0) {
            return ['path' => $normalizedPath, 'status' => 'failed', 'detail' => 'AVIF-Kodierung fehlgeschlagen.', 'created' => 0];
        }

        return [
            'path' => $normalizedPath,
            'status' => $created > 0 ? 'processed' : 'skipped',
            'detail' => $created > 0 ? 'AVIF erzeugt.' : 'Bereits vorhanden, nicht kleiner oder nicht unterstützt.',
            'created' => $created,
        ];
    }

    /** WebP-Fassung einer Datei; true = geschrieben, false = verworfen (nicht kleiner, animiertes GIF). */
    private function createSmallerWebp(string $absolutePath, int $quality): bool|WP_Error
    {
        $webpPath = \CMS\Services\Media\AvifDerivativeService::derivativePath($absolutePath, 'webp');
        if ($webpPath === '' || (strtolower((string) pathinfo($absolutePath, PATHINFO_EXTENSION)) === 'gif'
            && \CMS\Services\Media\AvifDerivativeService::isAnimatedGif($absolutePath))) {
            return false;
        }
        $result = $this->imageProcessor->convertToWebP($absolutePath, $quality);
        if ($result instanceof WP_Error) {
            return $result;
        }
        clearstatcache(true, $webpPath);
        clearstatcache(true, $absolutePath);
        if ((int) filesize($webpPath) >= (int) filesize($absolutePath)) {
            @unlink($webpPath);

            return false;
        }

        return true;
    }

    /** 4.3.7: Dateimodus eines Bildes und seiner Fassungen setzen (WebP-Massenkonvertierung). */
    public function applyImageFileModes(string $relativePath): void
    {
        $absolutePath = $this->resolveManagedAbsolutePath($this->normalizeManagedRelativePath($relativePath));
        if (is_string($absolutePath) && is_file($absolutePath)) {
            $this->applyGeneratedImageFileModes($absolutePath);
        }
    }

    /** 4.3.7: Kategorie, Schlagwörter und Hochlader auf einen neuen Dateinamen übertragen (Datei wird nicht bewegt). */
    public function moveFileMeta(string $oldRelativePath, string $newRelativePath): void
    {
        $this->repository->renameMetaPath($oldRelativePath, $newRelativePath);
    }

    /** @param array<string, array<string, mixed>>|null $fileMeta schon geladene Metadaten je Datei */
    private function isGeneratedDerivativeVariant(string $path, ?array $fileMeta = null): bool
    {
        if (!Media\AvifDerivativeService::isGeneratedSize($path)) {
            return false;
        }

        return !$this->isUploadedOriginal($path, $fileMeta);
    }

    /**
     * Selbst hochgeladen, erkennbar am Zeitpunkt des Uploads; erzeugte Fassungen haben keinen.
     *
     * @param array<string, array<string, mixed>>|null $fileMeta
     */
    private function isUploadedOriginal(string $absolutePath, ?array $fileMeta = null): bool
    {
        $relative = $this->absoluteManagedPathToRelativePath($absolutePath);
        $meta = $fileMeta !== null ? (array) ($fileMeta[$relative] ?? []) : $this->repository->getFileMeta($relative);

        return $relative !== '' && trim((string) ($meta['uploaded_at'] ?? '')) !== '';
    }

    /**
     * Vorschaugrößen ohne solche, deren Dateiname schon einer hochgeladenen Datei gehört: Ein neues „sommer.jpg“ überschriebe
     * sonst das vorhandene „sommer-banner.jpg“ (4.4.6).
     *
     * @param array<string, mixed> $settings
     * @return array<string, array{0:int,1:int}>
     */
    private function thumbnailSizesFor(string $absolutePath, array $settings): array
    {
        $extension = (string) pathinfo($absolutePath, PATHINFO_EXTENSION);
        $stem = substr($absolutePath, 0, -strlen($extension) - 1);

        return array_filter(
            $this->buildThumbnailSizes($settings),
            function (string $name) use ($stem, $extension): bool {
                $target = $stem . '-' . $name . '.' . $extension;

                return !is_file($target) || !$this->isUploadedOriginal($target);
            },
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Get disk usage
     */
    public function getDiskUsage(): array {
        return $this->repository->getDiskUsage();
    }

    public function formatSize(int $bytes): string {
        return $this->repository->formatSize($bytes);
    }

    /**
     * M-07: Konvertiert ein Bild (JPG/PNG/GIF) in WebP und speichert die neue Datei.
     *
     * Voraussetzungen: PHP-GD-Extension mit WebP-Support.
     * Gibt den Pfad zur WebP-Datei zurück oder null bei Fehler/nicht unterstützt.
     *
     * @param  string $sourcePath  Absoluter Pfad zur Quelldatei (bereits gespeichert)
     * @param  string $ext         Dateiendung (jpg|jpeg|png|gif)
     * @param  int    $quality     WebP-Qualität 0–100 (Standard: 82)
     * @return string|null         Absoluter Pfad zur .webp-Datei oder null
     */
    public function convertToWebP(string $sourcePath, string $ext, int $quality = 82): ?string
    {
        $result = $this->imageProcessor->convertToWebP($sourcePath, $quality);
        if ($result instanceof WP_Error) {
            return null;
        }

        $webpPath = preg_replace('/\.' . preg_quote($ext, '/') . '$/i', '.webp', $sourcePath);
        return is_string($webpPath) ? $webpPath : null;
    }

    private function writeFileAtomically(string $path, string $content, int $mode = self::ATOMIC_FILE_MODE): bool
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return false;
        }

        $tempPath = tempnam($directory, 'cmsmedia_');
        if ($tempPath === false) {
            return false;
        }

        $expectedHash = hash('sha512', $content);

        if (file_put_contents($tempPath, $content, LOCK_EX) === false) {
            @unlink($tempPath);
            return false;
        }

        $tempHash = @hash_file('sha512', $tempPath);
        if ($tempHash === false || !hash_equals($expectedHash, $tempHash)) {
            @unlink($tempPath);
            return false;
        }

        if (@rename($tempPath, $path)) {
            @chmod($path, $mode);
            $finalHash = @hash_file('sha512', $path);

            return $finalHash !== false && hash_equals($expectedHash, $finalHash);
        }

        $backupPath = null;
        if (is_file($path)) {
            $backupPath = $path . '.swap.' . str_replace('.', '', uniqid('', true));
            if (!@rename($path, $backupPath)) {
                @unlink($tempPath);
                return false;
            }
        }

        if (!@rename($tempPath, $path)) {
            if ($backupPath !== null && is_file($backupPath)) {
                @rename($backupPath, $path);
            }

            @unlink($tempPath);
            return false;
        }

        if ($backupPath !== null && is_file($backupPath)) {
            @unlink($backupPath);
        }

        @chmod($path, $mode);
        $finalHash = @hash_file('sha512', $path);

        return $finalHash !== false && hash_equals($expectedHash, $finalHash);
    }
}
