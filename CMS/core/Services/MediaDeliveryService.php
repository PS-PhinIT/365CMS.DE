<?php
declare(strict_types=1);

namespace CMS\Services;

use CMS\Auth;
use CMS\CacheManager;
use CMS\Database;
use CMS\Logger;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class MediaDeliveryService
{
    private const INLINE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'avif'];
    private const STREAM_CHUNK_BYTES = 8192;
    private const DEFAULT_PUBLIC_CACHE_TTL = 604800;
    private const PUBLIC_CACHE_TTL_OPTIONS = [259200, 604800, 2678400];
    private const DIRECT_UPLOAD_FILE_MODE = 0644;

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    public function buildAccessUrl(string $relativePath, bool $preferInline = false): string
    {
        $normalizedPath = $this->normalizeRelativePath($relativePath);
        if ($normalizedPath === '') {
            return rtrim((string) UPLOAD_URL, '/');
        }

        if ($this->isPrivateMemberPath($normalizedPath)) {
            return $this->buildDeliveryUrl($normalizedPath, $preferInline ? 'inline' : 'attachment');
        }

        if ($this->containsHiddenSegment($normalizedPath)) {
            return $this->buildDeliveryUrl($normalizedPath, 'inline');
        }

        $this->ensureDirectUploadFileReadable($normalizedPath);

        return $this->buildDirectUploadUrl($normalizedPath);
    }

    public function buildPreviewUrl(string $relativePath): string
    {
        $normalizedPath = $this->normalizeRelativePath($relativePath);
        if ($normalizedPath === '') {
            return $this->buildAccessUrl($relativePath, true);
        }

        if ($this->isInlineSafePath($normalizedPath)) {
            return $this->buildDeliveryUrl($normalizedPath, 'inline');
        }

        return $this->buildAccessUrl($normalizedPath, true);
    }

    public function buildDeliveryUrl(string $relativePath, string $disposition = 'attachment'): string
    {
        $normalizedPath = $this->normalizeRelativePath($relativePath);
        $query = http_build_query([
            'path' => $normalizedPath,
            'disposition' => $disposition === 'inline' ? 'inline' : 'attachment',
        ]);

        return rtrim((string) SITE_URL, '/') . '/media-file?' . $query;
    }

    public function normalizeUrl(string $url, bool $preferInline = false): string
    {
        $trimmedUrl = trim($url);
        if ($trimmedUrl === '') {
            return '';
        }

        $deliveryPrefix = rtrim((string) SITE_URL, '/') . '/media-file';
        if (str_starts_with($trimmedUrl, $deliveryPrefix)) {
            $queryString = (string) (parse_url($trimmedUrl, PHP_URL_QUERY) ?? '');
            parse_str($queryString, $query);
            $relativePath = $this->normalizeRelativePath((string) ($query['path'] ?? ''));
            $disposition = strtolower(trim((string) ($query['disposition'] ?? 'attachment')));

            if ($relativePath === '') {
                return $trimmedUrl;
            }

            if (
                !$preferInline
                && $disposition === 'attachment'
                && !$this->isInlineSafePath($relativePath)
            ) {
                return $trimmedUrl;
            }

            if (
                $this->isPrivateMemberPath($relativePath)
                || $this->containsHiddenSegment($relativePath)
            ) {
                return $trimmedUrl;
            }

            return $this->buildAccessUrl($relativePath, $preferInline);
        }

        $uploadPrefix = rtrim((string) UPLOAD_URL, '/');
        if (!str_starts_with($trimmedUrl, $uploadPrefix)) {
            return $trimmedUrl;
        }

        $relativePath = ltrim(substr($trimmedUrl, strlen($uploadPrefix)), '/');
        $relativePath = implode('/', array_map('rawurldecode', explode('/', $relativePath)));

        return $this->buildAccessUrl($relativePath, $preferInline);
    }

    public function normalizeAdminVisibleUrl(string $url): string
    {
        $trimmedUrl = trim($url);
        if ($trimmedUrl === '') {
            return '';
        }

        $deliveryPrefix = rtrim((string) SITE_URL, '/') . '/media-file';
        if (!str_starts_with($trimmedUrl, $deliveryPrefix)) {
            $uploadPrefix = rtrim((string) UPLOAD_URL, '/');
            $relativePath = '';

            if (str_starts_with($trimmedUrl, $uploadPrefix)) {
                $relativePath = ltrim(substr($trimmedUrl, strlen($uploadPrefix)), '/');
            } elseif (str_starts_with($trimmedUrl, '/uploads/')) {
                $relativePath = ltrim(substr($trimmedUrl, strlen('/uploads/')), '/');
            }

            $relativePath = $this->normalizeRelativePath(implode('/', array_map('rawurldecode', explode('/', $relativePath))));
            if ($relativePath === '') {
                return $this->normalizeUrl($trimmedUrl, true);
            }

            if ($this->containsHiddenSegment($relativePath)) {
                return $trimmedUrl;
            }

            return $this->buildDeliveryUrl($relativePath, $this->isInlineSafePath($relativePath) ? 'inline' : 'attachment');
        }

        $queryString = (string) (parse_url($trimmedUrl, PHP_URL_QUERY) ?? '');
        parse_str($queryString, $query);
        $relativePath = $this->normalizeRelativePath((string) ($query['path'] ?? ''));

        if (
            $relativePath === ''
            || $this->isPrivateMemberPath($relativePath)
            || $this->containsHiddenSegment($relativePath)
        ) {
            return $trimmedUrl;
        }

        return $this->buildDeliveryUrl($relativePath, $this->isInlineSafePath($relativePath) ? 'inline' : 'attachment');
    }

    public function handleRequest(): void
    {
        $path = \CMS\Http\Request::stringFromGet('path');
        $disposition = strtolower(trim(\CMS\Http\Request::stringFromGet('disposition', 'attachment')));
        $requestedInline = $disposition === 'inline';

        if (trim($path) === '') {
            $this->deny(404, 'Die angeforderte Datei wurde nicht gefunden.', false);
        }

        $relativePath = $this->normalizeRelativePath($path);
        if ($relativePath === '' || str_contains($relativePath, '..')) {
            $this->deny(400, 'Ungültiger Medienpfad.');
        }

        if ($this->containsHiddenSegment($relativePath)) {
            $this->deny(403, 'Der angeforderte Medienpfad ist nicht freigegeben.');
        }

        $requestedRelativePath = $relativePath;
        $resolvedPath = $this->resolveReadableMediaPath($relativePath);
        if ($resolvedPath instanceof WP_Error) {
            if ($resolvedPath->get_error_code() === 'invalid_media_path') {
                $this->deny(403, $resolvedPath->get_error_message());
            }

            $this->deny(404, 'Die angeforderte Datei wurde nicht gefunden.');
        }

        $relativePath = (string) ($resolvedPath['relative_path'] ?? '');
        $absolutePath = (string) ($resolvedPath['absolute_path'] ?? '');

        if ($requestedRelativePath !== $relativePath) {
            Logger::instance()->withChannel('media.delivery')->notice('Medienauslieferung mit Dateifallback aufgelöst.', [
                'requested_path' => $requestedRelativePath,
                'resolved_path' => $relativePath,
            ]);
        }

        if ($this->isPrivateMemberPath($relativePath) && !$this->canAccessPrivateMemberPath($relativePath)) {
            $this->deny(403, 'Kein Zugriff auf diese Datei.');
        }

        $inline = $requestedInline && $this->isInlineSafePath($relativePath);
        $cacheProfile = $this->isPrivateMemberPath($relativePath) ? 'private' : $this->resolvePublicCacheProfile();
        $cacheManager = CacheManager::instance();
        $isPublicCacheProfile = in_array($cacheProfile, ['public', 'public_no_cache'], true);
        $cacheTtl = $cacheProfile === 'public'
            ? $this->resolvePublicCacheTtl($inline)
            : 300;
        $cacheManager->sendResponseHeaders($cacheProfile, $cacheTtl);

        $mimeType = $this->detectMimeType($absolutePath);
        $filename = basename($absolutePath);
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- Pfad per realpath auf das Upload-Verzeichnis begrenzt (resolveAbsolutePath)
        $filesize = (int) filesize($absolutePath);
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- Pfad per realpath auf das Upload-Verzeichnis begrenzt (resolveAbsolutePath)
        $lastModified = filemtime($absolutePath) ?: time();

        // Öffentliche Rasterbilder dürfen fremde Websites laden (Newsletter, Webmail, sandboxed
        // Mail-Vorschau im Admin); gleiche Regel wie CMS/.htaccess für uploads/. Private Dateien,
        // Anhänge und alle übrigen Typen behalten `same-site` aus dem Core. Vor der 304-Antwort (4.5.1): Der Browser
        // übernimmt deren Header und sperrte das Bild sonst nach der ersten Nachfrage.
        if ($inline && !$this->isPrivateMemberPath($relativePath) && !headers_sent()) {
            header('Cross-Origin-Resource-Policy: cross-origin', true);
        }

        if ($isPublicCacheProfile && !headers_sent()) {
            header_remove('Vary');
            header('Vary: Accept-Encoding');

            if (!$cacheManager->sendConditionalHeaders('media:' . $relativePath . ':' . ($inline ? 'inline' : 'attachment'), $lastModified)) {
                exit;
            }
        }

        $range = $this->parseRangeHeader((string) ($_SERVER['HTTP_RANGE'] ?? ''), $filesize);

        if ($range instanceof WP_Error) {
            if (!headers_sent()) {
                http_response_code(416);
                header('Content-Range: bytes */' . $filesize);
            }

            $this->deny(416, $range->get_error_message());
        }

        $window = self::responseWindow($filesize, $range);
        $rangeStart = $window['start'];
        $rangeEnd = $window['end'];
        $contentLength = $window['length'];
        $isPartial = $window['partial'];

        if (!headers_sent()) {
            if ($isPartial) {
                http_response_code(206);
            }

            header('Content-Type: ' . $mimeType);
            header('X-Content-Type-Options: nosniff');
            header('Accept-Ranges: bytes');
            header('Content-Length: ' . $contentLength);
            if (!$isPublicCacheProfile) {
                header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
            }
            header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $this->buildSafeFilename($filename) . '"');

            if ($isPartial) {
                header('Content-Range: bytes ' . $rangeStart . '-' . $rangeEnd . '/' . $filesize);
            }
        }

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
            exit;
        }

        // Zugriffsprüfung ist erledigt: Session-Lock vor dem (ggf. langen) Streamen freigeben,
        // sonst blockieren große Downloads/Video-Ranges alle weiteren Requests derselben Sitzung.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // Lazy Session (index.php) puffert die Ausgabe – Dateien nicht im Speicher sammeln.
        if (defined('CMS_SESSION_DEFERRED')) {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
        }

        if ($contentLength > 0) {
            $this->streamFile($absolutePath, $rangeStart, $rangeEnd);
        }
        exit;
    }

    /**
     * Antwortfenster für Datei und Range: leere Dateien haben Länge 0 und nie `Content-Range` (TMP-AP06-5).
     *
     * @param array{start?:int,end?:int} $range
     * @return array{start:int,end:int,length:int,partial:bool}
     */
    public static function responseWindow(int $filesize, array $range): array
    {
        if ($filesize <= 0) {
            return ['start' => 0, 'end' => -1, 'length' => 0, 'partial' => false];
        }

        $start = max(0, (int) ($range['start'] ?? 0));
        $end = min((int) ($range['end'] ?? ($filesize - 1)), $filesize - 1);
        $length = $end >= $start ? $end - $start + 1 : 0;

        return ['start' => $start, 'end' => $end, 'length' => $length, 'partial' => $start > 0 || $end < $filesize - 1];
    }

    private function buildDirectUploadUrl(string $relativePath): string
    {
        $segments = array_map(static fn(string $segment): string => rawurlencode($segment), explode('/', $relativePath));
        return rtrim((string) UPLOAD_URL, '/') . '/' . implode('/', $segments);
    }

    private function ensureDirectUploadFileReadable(string $relativePath): void
    {
        if (\CMS\Http\ReadOnlyMode::active()) {
            return;
        }
        $absolutePath = $this->resolveAbsolutePath($relativePath);
        if ($absolutePath instanceof WP_Error || !is_file($absolutePath)) {
            return;
        }

        $permissions = @fileperms($absolutePath);
        if ($permissions !== false && ($permissions & 0004) === 0004) {
            return;
        }

        @chmod($absolutePath, self::DIRECT_UPLOAD_FILE_MODE);
    }

    private function normalizeRelativePath(string $relativePath): string
    {
        $clean = trim(str_replace('\\', '/', $relativePath), '/');
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', '', $clean) ?? '';
        $clean = preg_replace('#/+#', '/', $clean) ?? '';
        return trim($clean, '/');
    }

    private function containsHiddenSegment(string $relativePath): bool
    {
        foreach (explode('/', $relativePath) as $segment) {
            if ($segment !== '' && str_starts_with($segment, '.')) {
                return true;
            }
        }

        return false;
    }

    private function resolveAbsolutePath(string $relativePath): string|WP_Error
    {
        $relativePath = $this->normalizeRelativePath($relativePath);
        if ($relativePath === ''
            || str_starts_with($relativePath, '/')
            || preg_match('/^[A-Za-z]:/', $relativePath) === 1
            || preg_match('#(?:^|/)\.\.?(?:/|$)#', $relativePath) === 1
        ) {
            return new WP_Error('invalid_media_path', 'Der Medienpfad ist ungültig.');
        }

        $absolutePath = rtrim((string) UPLOAD_PATH, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        $uploadRoot = realpath(rtrim((string) UPLOAD_PATH, '/\\'));
        $parent = realpath(dirname($absolutePath));

        if ($uploadRoot === false || $parent === false) {
            return new WP_Error('invalid_media_path', 'Der Medienpfad liegt außerhalb des Upload-Verzeichnisses.');
        }

        $normalizedRoot = rtrim(str_replace('\\', '/', $uploadRoot), '/') . '/';
        $normalizedParent = rtrim(str_replace('\\', '/', $parent), '/') . '/';
        if ($normalizedParent !== $normalizedRoot && !str_starts_with($normalizedParent, $normalizedRoot)) {
            return new WP_Error('invalid_media_path', 'Der Medienpfad liegt außerhalb des Upload-Verzeichnisses.');
        }

        return $absolutePath;
    }

    /**
     * @return array{relative_path:string,absolute_path:string}|WP_Error
     */
    private function resolveReadableMediaPath(string $relativePath): array|WP_Error
    {
        $relativePath = $this->normalizeRelativePath($relativePath);
        $primaryAbsolutePath = $this->resolveAbsolutePath($relativePath);
        if ($primaryAbsolutePath instanceof WP_Error) {
            return $primaryAbsolutePath;
        }

        foreach ($this->buildReadablePathCandidates($relativePath) as $candidatePath) {
            $candidateAbsolutePath = $this->resolveAbsolutePath($candidatePath);
            if ($candidateAbsolutePath instanceof WP_Error) {
                continue;
            }

            if ($this->isReadableFile($candidateAbsolutePath)) {
                return [
                    'relative_path' => $candidatePath,
                    'absolute_path' => $candidateAbsolutePath,
                ];
            }

            $caseInsensitiveMatch = $this->resolveCaseInsensitivePath($candidatePath);
            if ($caseInsensitiveMatch !== null) {
                return $caseInsensitiveMatch;
            }
        }

        foreach ($this->alternativeFormats($relativePath) as $candidatePath) {
            $candidateAbsolutePath = $this->resolveAbsolutePath($candidatePath);
            if (is_string($candidateAbsolutePath) && $this->isReadableFile($candidateAbsolutePath)) {
                return [
                    'relative_path' => $candidatePath,
                    'absolute_path' => $candidateAbsolutePath,
                ];
            }
        }

        return new WP_Error('media_not_found', 'Die angeforderte Datei wurde nicht gefunden.');
    }

    /**
     * Vorhandene Fassung für ein fehlendes Bild: genau die Datei, die `/media-file` stattdessen ausliefert.
     *
     * @return string|null Pfad relativ zu uploads/, null ohne Ersatz
     */
    public function findStandIn(string $relativePath): ?string
    {
        $resolved = $this->resolveReadableMediaPath($relativePath);

        return $resolved instanceof WP_Error ? null : $resolved['relative_path'];
    }

    /**
     * 4.3.11: Hat die WebP-Konvertierung `bild.png` durch `bild.webp` ersetzt, zeigen ältere Verweise weiter auf die PNG-Datei.
     * JPG, PNG und GIF weichen deshalb auf WebP aus. WebP und AVIF weichen auf das Originalformat aus, aber nur, wenn es
     * genau eines gibt (gleichnamige Dateien mit verschiedenen Endungen können verschiedene Bilder sein).
     *
     * @return list<string>
     */
    private function alternativeFormats(string $relativePath): array
    {
        $alternatives = [];
        foreach ($this->buildReadablePathCandidates($relativePath) as $candidate) {
            $extension = (string) pathinfo($candidate, PATHINFO_EXTENSION);
            if ($extension === '') {
                continue;
            }
            $stem = substr($candidate, 0, -strlen($extension));
            if (in_array(strtolower($extension), ['jpg', 'jpeg', 'png', 'gif'], true)) {
                $alternatives[] = $stem . 'webp';
                continue;
            }
            if (!in_array(strtolower($extension), ['webp', 'avif'], true)) {
                continue;
            }
            $found = [];
            foreach (['jpg', 'jpeg', 'png', 'gif'] as $original) {
                $absolutePath = $this->resolveAbsolutePath($stem . $original);
                if (is_string($absolutePath) && $this->isReadableFile($absolutePath)) {
                    $found[] = $stem . $original;
                }
            }
            if (count($found) === 1) {
                $alternatives[] = $found[0];
            }
        }

        return $alternatives;
    }

    private function isReadableFile(string $absolutePath): bool
    {
        clearstatcache(true, $absolutePath);
        return is_file($absolutePath) && is_readable($absolutePath);
    }

    /**
     * @return list<string>
     */
    private function buildReadablePathCandidates(string $relativePath): array
    {
        $relativePath = $this->normalizeRelativePath($relativePath);
        if ($relativePath === '') {
            return [];
        }

        $pathInfo = pathinfo($relativePath);
        $filename = (string) ($pathInfo['filename'] ?? '');
        $extension = (string) ($pathInfo['extension'] ?? '');
        $dirname = (string) ($pathInfo['dirname'] ?? '');
        $prefix = ($dirname !== '' && $dirname !== '.') ? $dirname . '/' : '';

        $candidates = [$relativePath];

        if (
            $filename !== ''
            && preg_match('/^(.*)-\d{2,5}x\d{2,5}$/i', $filename, $matches) === 1
            && !empty($matches[1])
        ) {
            $baseFilename = trim((string) $matches[1]);
            if ($baseFilename !== '') {
                $candidates[] = $prefix . $baseFilename . ($extension !== '' ? '.' . $extension : '');
            }
        }

        if (
            $filename !== ''
            && preg_match('/^(.*)-scaled$/i', $filename, $matches) === 1
            && !empty($matches[1])
        ) {
            $baseFilename = trim((string) $matches[1]);
            if ($baseFilename !== '') {
                $candidates[] = $prefix . $baseFilename . ($extension !== '' ? '.' . $extension : '');
            }
        }

        return array_values(array_unique(array_filter($candidates, static fn(string $value): bool => $value !== '')));
    }

    /**
     * @return array{relative_path:string,absolute_path:string}|null
     */
    private function resolveCaseInsensitivePath(string $relativePath): ?array
    {
        $relativePath = $this->normalizeRelativePath($relativePath);
        if ($relativePath === '') {
            return null;
        }

        $pathInfo = pathinfo($relativePath);
        $basename = (string) ($pathInfo['basename'] ?? '');
        if ($basename === '') {
            return null;
        }

        $dirname = (string) ($pathInfo['dirname'] ?? '');
        $directoryPath = ($dirname !== '' && $dirname !== '.') ? $dirname : '';

        $absoluteDirectory = $directoryPath === ''
            ? rtrim((string) UPLOAD_PATH, '/\\')
            : $this->resolveAbsolutePath($directoryPath);

        if (!is_string($absoluteDirectory) || !is_dir($absoluteDirectory)) {
            return null;
        }

        $entries = scandir($absoluteDirectory);
        if (!is_array($entries) || $entries === []) {
            return null;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            if (strcasecmp($entry, $basename) !== 0) {
                continue;
            }

            $resolvedRelativePath = ($directoryPath !== '' ? $directoryPath . '/' : '') . $entry;
            $resolvedAbsolutePath = $this->resolveAbsolutePath($resolvedRelativePath);
            if (!is_string($resolvedAbsolutePath) || !$this->isReadableFile($resolvedAbsolutePath)) {
                continue;
            }

            return [
                'relative_path' => $resolvedRelativePath,
                'absolute_path' => $resolvedAbsolutePath,
            ];
        }

        return null;
    }

    /**
     * Private Bereiche: Mitglieder-Uploads (nur Eigentümer/Admin) und Importer-Quelldateien
     * unter `import/` (nur Admin). Vergleich ohne Groß-/Kleinschreibung, damit Hosts mit
     * case-insensitivem Dateisystem die Prüfung nicht per `Member/…` umgehen lassen.
     */
    private function isPrivateMemberPath(string $relativePath): bool
    {
        $path = strtolower($relativePath);

        return $path === 'member' || str_starts_with($path, 'member/')
            || $path === 'import' || str_starts_with($path, 'import/');
    }

    private function canAccessPrivateMemberPath(string $relativePath): bool
    {
        // „Als Benutzer ansehen“ (4.5.4): private Dateien bleiben zu, auch die des angesehenen Kontos.
        if (\CMS\Http\ReadOnlyMode::active()) {
            return false;
        }
        $auth = Auth::instance();
        if (!$auth->isLoggedIn()) {
            return false;
        }

        if ($auth->isAdmin()) {
            return true;
        }

        $currentUser = Auth::getCurrentUser();
        $userId = (int) ($currentUser->id ?? 0);
        if ($userId <= 0) {
            return false;
        }

        $path = strtolower($relativePath);
        $memberPrefix = 'member/user-' . $userId;
        return $path === $memberPrefix || str_starts_with($path, $memberPrefix . '/');
    }

    private function isInlineSafePath(string $relativePath): bool
    {
        $extension = strtolower((string) pathinfo($relativePath, PATHINFO_EXTENSION));
        return in_array($extension, self::INLINE_EXTENSIONS, true);
    }

    private function resolvePublicCacheProfile(): string
    {
        try {
            $value = OptionStore::getInstance()->get('perf_browser_cache');

            return (string) $value === '0' ? 'public_no_cache' : 'public';
        } catch (\Throwable) {
            return 'public';
        }
    }

    private function resolvePublicCacheTtl(bool $inline): int
    {
        $ttl = self::DEFAULT_PUBLIC_CACHE_TTL;

        try {
            $db = Database::instance();
            $rows = $db->get_results(
                "SELECT option_name, option_value FROM {$db->getPrefix()}settings WHERE option_name IN ('perf_browser_cache', 'perf_browser_cache_ttl')"
            ) ?: [];

            $configuredTtl = $ttl;

            foreach ($rows as $row) {
                $name = (string) ($row->option_name ?? '');
                $value = (string) ($row->option_value ?? '');

                if ($name === 'perf_browser_cache') {
                    continue;
                }

                if ($name === 'perf_browser_cache_ttl') {
                    $configuredTtl = (int) $value;
                }
            }

            if ($configuredTtl > 0) {
                $ttl = $configuredTtl;
            }
        } catch (\Throwable) {
            return $ttl;
        }

        return in_array($ttl, self::PUBLIC_CACHE_TTL_OPTIONS, true)
            ? $ttl
            : self::DEFAULT_PUBLIC_CACHE_TTL;
    }

    private function detectMimeType(string $absolutePath): string
    {
        $mimeType = $this->detectActualImageMimeType($absolutePath);

        if ($mimeType === '' && function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = finfo_file($finfo, $absolutePath);
                unset($finfo);
                $mimeType = is_string($detected) ? $detected : '';
            }
        }

        if ($mimeType === '' && function_exists('mime_content_type')) {
            $detected = mime_content_type($absolutePath);
            $mimeType = is_string($detected) ? $detected : '';
        }

        return $mimeType !== '' ? $mimeType : 'application/octet-stream';
    }

    private function detectActualImageMimeType(string $absolutePath): string
    {
        if (!is_file($absolutePath)) {
            return '';
        }

        if (function_exists('exif_imagetype')) {
            $imageType = @exif_imagetype($absolutePath);
            if (is_int($imageType)) {
                $mimeType = image_type_to_mime_type($imageType);
                if (is_string($mimeType) && trim($mimeType) !== '') {
                    return strtolower(trim($mimeType));
                }
            }
        }

        $imageInfo = @getimagesize($absolutePath);
        if (is_array($imageInfo) && isset($imageInfo['mime']) && is_string($imageInfo['mime']) && trim($imageInfo['mime']) !== '') {
            return strtolower(trim($imageInfo['mime']));
        }

        return '';
    }

    /**
     * @return array{start:int,end:int}|WP_Error
     */
    private function parseRangeHeader(string $rangeHeader, int $filesize): array|WP_Error
    {
        if ($filesize < 0) {
            $filesize = 0;
        }

        $defaultRange = ['start' => 0, 'end' => max(0, $filesize - 1)];
        $rangeHeader = trim($rangeHeader);
        if ($rangeHeader === '') {
            return $defaultRange;
        }

        if (!str_starts_with(strtolower($rangeHeader), 'bytes=')) {
            return new WP_Error('invalid_range_header', 'Ungültiger Range-Header.');
        }

        $rangeSpec = trim(substr($rangeHeader, 6));
        if ($rangeSpec === '' || str_contains($rangeSpec, ',')) {
            return new WP_Error('invalid_range_header', 'Mehrere Byte-Bereiche werden nicht unterstützt.');
        }

        if (!preg_match('/^(\d*)-(\d*)$/', $rangeSpec, $matches)) {
            return new WP_Error('invalid_range_header', 'Ungültiger Range-Header.');
        }

        $startRaw = $matches[1] ?? '';
        $endRaw = $matches[2] ?? '';

        if ($startRaw === '' && $endRaw === '') {
            return new WP_Error('invalid_range_header', 'Ungültiger Range-Header.');
        }

        if ($filesize === 0) {
            return new WP_Error('range_not_satisfiable', 'Die angeforderte Byte-Range ist für diese Datei nicht verfügbar.');
        }

        if ($startRaw === '') {
            $suffixLength = (int) $endRaw;
            if ($suffixLength <= 0) {
                return new WP_Error('range_not_satisfiable', 'Die angeforderte Byte-Range ist für diese Datei nicht verfügbar.');
            }

            $suffixLength = min($suffixLength, $filesize);
            return [
                'start' => max(0, $filesize - $suffixLength),
                'end' => $filesize - 1,
            ];
        }

        $start = (int) $startRaw;
        $end = $endRaw === '' ? ($filesize - 1) : (int) $endRaw;

        if ($start < 0 || $start >= $filesize || $end < $start) {
            return new WP_Error('range_not_satisfiable', 'Die angeforderte Byte-Range ist für diese Datei nicht verfügbar.');
        }

        return [
            'start' => $start,
            'end' => min($end, $filesize - 1),
        ];
    }

    private function streamFile(string $absolutePath, int $start, int $end): void
    {
        $handle = fopen($absolutePath, 'rb');
        if (!is_resource($handle)) {
            $this->deny(500, 'Die Datei konnte nicht gelesen werden.');
        }

        $output = fopen('php://output', 'wb');
        if (!is_resource($output)) {
            fclose($handle);
            $this->deny(500, 'Die Datei konnte nicht gelesen werden.');
        }

        try {
            if ($start > 0 && fseek($handle, $start) !== 0) {
                $this->deny(500, 'Die Datei konnte nicht gelesen werden.');
            }

            $bytesRemaining = max(0, $end - $start + 1);
            while ($bytesRemaining > 0 && !feof($handle)) {
                $chunkSize = min(self::STREAM_CHUNK_BYTES, $bytesRemaining);
                $buffer = fread($handle, $chunkSize);
                if ($buffer === false) {
                    $this->deny(500, 'Die Datei konnte nicht gelesen werden.');
                }

                if ($buffer === '') {
                    break;
                }

                if (fwrite($output, $buffer) === false) {
                    $this->deny(500, 'Die Datei konnte nicht gelesen werden.');
                }

                flush();
                $bytesRemaining -= strlen($buffer);
            }
        } finally {
            fclose($output);
            fclose($handle);
        }
    }

    private function buildSafeFilename(string $filename): string
    {
        $safe = preg_replace('~[\x00-\x1F\x7F"\\\\/]+~u', '_', $filename) ?? 'download';
        return $safe !== '' ? $safe : 'download';
    }

    private function deny(int $status, string $message, bool $logRequest = true): void
    {
        if ($logRequest) {
            Logger::instance()->withChannel('media.delivery')->warning('Medienauslieferung abgelehnt.', [
                'status' => $status,
                'message' => $message,
                'path' => \CMS\Http\Request::stringFromGet('path'),
            ]);
        }

        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $this->buildPublicErrorMessage($status);
        exit;
    }

    private function buildPublicErrorMessage(int $status): string
    {
        return match ($status) {
            400 => 'Ungültige Medienanfrage.',
            403 => 'Kein Zugriff auf diese Datei.',
            404 => 'Die angeforderte Datei wurde nicht gefunden.',
            416 => 'Die angeforderte Byte-Range ist nicht verfügbar.',
            default => 'Die Medienanfrage konnte nicht verarbeitet werden.',
        };
    }
}