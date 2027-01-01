<?php
/**
 * Eingang der Upload-Seite (4.5.2): Dateien übernehmen, herunterladen und als Vorschau zeigen, dazu der Zähler offener Einsendungen.
 *
 * Übernommen wird eine Arbeitskopie im Ordner der Einsendung (`<Name>.take`), das Original bleibt bis zum Ende liegen. Vor dem Ablegen am Ziel
 * steht in `<Name>.adopt`, wonach ein späterer Versuch suchen muss. Bricht PHP zwischen Ablegen und Vermerk ab, findet er die Datei am Ziel
 * wieder und legt sie nicht ein zweites Mal an. Gleichzeitige Klicks trennt die Sperre in UploadRepository::adopt().
 *
 * Rechte prüft der Aufrufer: `uploads.inbox`, beim Übernehmen dazu `manage_media` oder `manage_downloads`.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\AuditLogger;
use CMS\Json;
use CMS\Logger;
use CMS\Services\Downloads\DownloadSecurity;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\Media\ImageMetadataStripper;
use CMS\Services\Media\ImagePixelLimit;
use CMS\Services\Media\ImageProcessor;
use CMS\Services\Media\LocalUploadSource;
use CMS\Services\MediaService;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadInbox
{
    public const ROUTE = '/admin/upload-inbox';
    public const CAPABILITY = 'uploads.inbox';
    public const MEDIA_CAPABILITY = 'manage_media';
    public const DOWNLOAD_CAPABILITY = 'manage_downloads';

    public const MEDIA = 'media';
    public const DOWNLOAD = 'download';

    /** Steht auf 1, solange Einsendungen offen sein können. Ohne diesen Vermerk fragt der Zähler die Datenbank nicht. */
    public const OPEN_OPTION = 'public_uploads_open';

    /** Nur diese Arten bekommen eine Vorschau. */
    public const PREVIEW_MIME = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    private const PREVIEW_EDGE = 800;
    private const MAX_FOLDERS = 300;

    private static ?self $instance = null;
    private static ?int $pending = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self(UploadRepository::getInstance(), MediaService::getInstance(), DownloadService::getInstance());
    }

    public function __construct(private readonly UploadRepository $repository, private readonly MediaService $media, private readonly DownloadService $downloads)
    {
    }

    // ── Zähler ─────────────────────────────────────────────────────────────

    /** Neue Einsendungen für Menü und Dashboard; ohne offene Einsendungen ohne Abfrage. */
    public static function pending(): int
    {
        if (self::$pending !== null) {
            return self::$pending;
        }
        if ((string) get_option(self::OPEN_OPTION, '') !== '1' || !UploadRepository::getInstance()->ready()) {
            return 0;
        }
        $filter = ['status' => UploadRepository::NEW];
        $count = UploadRepository::getInstance()->count($filter);
        if ($count === 0) {
            // Erst den Vermerk löschen, dann noch einmal zählen: So geht keine Einsendung verloren, die gerade dazukommt.
            update_option(self::OPEN_OPTION, '0');
            $count = UploadRepository::getInstance()->count($filter);
            if ($count > 0) {
                self::markOpen();
            }
        }

        return self::$pending = $count;
    }

    /** Nach jeder neuen Einsendung. */
    public static function markOpen(): void
    {
        self::$pending = null;
        update_option(self::OPEN_OPTION, '1');
    }

    /** Zähler dieser Anfrage verwerfen, nach jeder Änderung am Eingang. */
    public static function forgetPending(): void
    {
        self::$pending = null;
    }

    // ── Übernehmen ─────────────────────────────────────────────────────────

    /**
     * Eine Datei in die Medienverwaltung übernehmen. Es gelten deren Dateiarten und Größengrenze.
     *
     * @param string $folder Ordner unter `uploads/`, '' = oberste Ebene
     * @return array{type: string, ref: string, already: bool}|WP_Error `ref` Pfad unter `uploads/`; `already`: war schon übernommen
     */
    public function adoptAsMedia(int $fileId, int $userId, string $folder = ''): array|WP_Error
    {
        $folder = $this->folder($folder);
        if ($folder === null) {
            return self::error('folder');
        }

        return $this->adopt($fileId, $userId, self::MEDIA, $folder, function (array $upload, \Closure $ready) use ($folder): string|WP_Error {
            // Unabhängig von den Einstellungen: Die Datei stammt von einer fremden Person.
            $forced = ['block_dangerous_types' => true, 'validate_image_content' => true, 'strip_exif' => true];
            $valid = $this->media->validateUploadFile($upload, $forced + $this->media->getSettings());
            $problem = $valid instanceof WP_Error ? $valid : $ready();
            if ($problem !== null) {
                return $problem;
            }
            $upload['size'] = (int) filesize($upload['tmp_name']);
            $stored = $this->media->uploadManagedFile($upload, $folder, false, $forced);

            return $stored instanceof WP_Error ? $stored : trim((string) $stored['path'], '/');
        });
    }

    /**
     * Aus einer Datei einen Download im Status Entwurf anlegen. Es gelten die Dateiarten und die Größengrenze der Downloads.
     *
     * @return array{type: string, ref: string, already: bool}|WP_Error `ref` Nummer des Downloads
     */
    public function adoptAsDownload(int $fileId, int $userId): array|WP_Error
    {
        return $this->adopt($fileId, $userId, self::DOWNLOAD, '', function (array $upload, \Closure $ready) use ($userId): string|WP_Error {
            $problem = $ready();
            if ($problem !== null) {
                return $problem;
            }
            $upload['size'] = (int) filesize($upload['tmp_name']);
            $result = $this->downloads->createFromUpload($upload, ['status' => 'draft'], $userId);

            return $result['success'] ? (string) $result['id'] : new WP_Error('upload_download', (string) ($result['error'] ?? ''));
        });
    }

    /**
     * @param \Closure(array<string, mixed>, \Closure(): ?WP_Error): (string|WP_Error) $place legt die Arbeitskopie am Ziel ab; ruft davor die
     *        zweite Angabe auf, die Metadaten entfernt und den Vermerk schreibt
     * @return array{type: string, ref: string, already: bool}|WP_Error
     */
    private function adopt(int $fileId, int $userId, string $type, string $folder, \Closure $place): array|WP_Error
    {
        // Ein geschlossener Tab soll nicht zwischen Ablegen und Vermerk treffen.
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $note = null;
        try {
            $result = $this->repository->adopt($fileId, $userId, function (string $path, array $file) use ($type, $folder, $userId, $place, &$note): array|WP_Error {
                $note = $path . '.adopt';
                $found = $this->recover($note);
                if ($found !== null) {
                    return $found;
                }
                $work = $path . '.take';
                if (!self::workingCopy($path, $work)) {
                    return self::error('copy');
                }
                $ready = function () use ($work, $file, $note, $type, $folder, $userId): ?WP_Error {
                    $problem = self::stripImage($work, (string) $file['extension']);
                    if ($problem !== null) {
                        return $problem;
                    }
                    clearstatcache(true, $work);

                    return $this->writeNote($note, $work, $type, $folder, $userId, (string) $file['original_name']) ? null : self::error('copy');
                };
                try {
                    $ref = $place(['name' => (string) $file['original_name'], 'type' => (string) $file['mime'], 'tmp_name' => $work, 'error' => UPLOAD_ERR_OK, 'size' => (int) $file['size_bytes']], $ready);
                } finally {
                    LocalUploadSource::discard($work);
                    if (is_file($work)) {
                        @unlink($work);
                    }
                }
                if ($ref instanceof WP_Error) {
                    // Am Ziel liegt nichts. Nach einer Ausnahme bleibt der Vermerk dagegen stehen.
                    self::remove($note);

                    return $ref;
                }

                return ['type' => $type, 'ref' => $ref];
            });
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('public.uploads')->error('Datei konnte nicht übernommen werden.', ['file' => $fileId, 'target' => $type, 'exception' => $e::class, 'message' => $e->getMessage()]);

            return self::error('adopt');
        }
        if (!$result instanceof WP_Error && $note !== null) {
            self::remove($note);
            self::forgetPending();
            self::audit('public_uploads.adopted', 'Datei der Upload-Seite übernommen', $fileId, ['target' => $result['type'], 'ref' => $result['ref']]);
        }

        return $result;
    }

    /** Arbeitskopie als zweiter Name derselben Datei; so braucht auch ein großes Video keinen doppelten Platz. */
    private static function workingCopy(string $path, string $work): bool
    {
        self::remove($work);
        if (!(function_exists('link') && @link($path, $work)) && !@copy($path, $work)) {
            self::remove($work);

            return false;
        }
        // recover() erkennt an der Zeit, dass eine gleiche Datei am Ziel aus diesem Versuch stammt.
        @touch($work);

        return LocalUploadSource::trust($work);
    }

    /** Standort, Kameradaten und andere Metadaten aus Bildern entfernen, ohne die Bilddaten zu ändern. */
    private static function stripImage(string $work, string $extension): ?WP_Error
    {
        if (!in_array($extension, ImageMetadataStripper::EXTENSIONS, true)) {
            return null;
        }
        $memory = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($memory > 0 && (int) filesize($work) * 3 + memory_get_usage() > $memory) {
            return self::error('image_heavy');
        }

        return in_array(ImageMetadataStripper::stripFile($work), [ImageMetadataStripper::STATUS_STRIPPED, ImageMetadataStripper::STATUS_CLEAN], true) ? null : self::error('metadata');
    }

    private function writeNote(string $note, string $work, string $type, string $folder, int $userId, string $name): bool
    {
        $isDownload = $type === self::DOWNLOAD;
        $repository = $this->downloads->repository();
        $last = fn (string $table): int => $isDownload && $this->downloads->isAvailable() ? (int) ($repository->fetchOne('SELECT MAX(id) AS id FROM ' . $repository->table($table))['id'] ?? 0) : 0;
        $data = (string) json_encode([
            'type' => $type, 'folder' => $folder, 'time' => (int) filemtime($work), 'sha256' => (string) hash_file('sha256', $work), 'size' => (int) filesize($work),
            'user' => $userId, 'title' => DownloadService::titleFromFilename(DownloadSecurity::safeFilename($name)), 'item' => $last('downloads_items'), 'version' => $last('downloads_versions'),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        return file_put_contents($note, $data, LOCK_EX) === strlen($data);
    }

    /**
     * Ziel eines abgebrochenen Versuchs suchen.
     *
     * @return array{type: string, ref: string}|null null: nichts abgelegt, von vorn beginnen
     */
    private function recover(string $note): ?array
    {
        $data = is_file($note) ? Json::decodeArray((string) file_get_contents($note), []) : [];
        $ref = match ($data['type'] ?? '') {
            self::MEDIA => $this->findMedia($data),
            self::DOWNLOAD => $this->findDownload($data),
            default => '',
        };
        if ($ref !== '') {
            return ['type' => $data['type'], 'ref' => $ref];
        }
        self::remove($note);

        return null;
    }

    /** @param array<string, mixed> $note */
    private function findMedia(array $note): string
    {
        $folder = (string) $note['folder'];
        $root = rtrim(str_replace('\\', '/', (string) UPLOAD_PATH), '/') . '/';
        // Mit „Nach Datum ordnen“ hängt die Medienverwaltung Jahr, Monat und Tag an, soweit sie im Ordner fehlen.
        foreach (['', 'Y/m/d', 'm/d', 'd'] as $date) {
            $path = trim($folder . '/' . ($date !== '' ? date($date, (int) $note['time']) : ''), '/');
            foreach (is_dir($root . $path) ? (scandir($root . $path) ?: []) : [] as $name) {
                $file = $root . ($path !== '' ? $path . '/' : '') . $name;
                if (is_file($file) && filesize($file) === (int) $note['size'] && filemtime($file) >= (int) $note['time'] && hash_file('sha256', $file) === $note['sha256']) {
                    $relative = ltrim($path . '/' . $name, '/');
                    // Der Eintrag in der Medienverwaltung entsteht erst nach dem Verschieben und kann fehlen.
                    $this->media->markAsUploaded($relative);

                    return $relative;
                }
            }
        }

        return '';
    }

    /** @param array<string, mixed> $note */
    private function findDownload(array $note): string
    {
        $repository = $this->downloads->repository();
        $version = $repository->fetchOne('SELECT id, download_id FROM ' . $repository->table('downloads_versions') . ' WHERE id > ? AND sha256 = ? AND created_by = ? ORDER BY id LIMIT 1', [$note['version'], $note['sha256'], $note['user']]);
        if ($version !== null) {
            $id = (int) $version['download_id'];
            if ($repository->currentVersion($id) === null) {
                $repository->makeCurrent($id, (int) $version['id']);
                $this->downloads->syncFileType($id);
            }

            return (string) $id;
        }
        // Abbruch vor der Version: Der leere Entwurf kommt weg, der neue Versuch legt ihn vollständig an.
        $empty = $repository->fetchOne('SELECT i.id FROM ' . $repository->table('downloads_items') . ' i LEFT JOIN ' . $repository->table('downloads_versions') . " v ON v.download_id = i.id
            WHERE i.id > ? AND i.created_by = ? AND i.title = ? AND i.status = 'draft' AND v.id IS NULL ORDER BY i.id LIMIT 1", [$note['item'], $note['user'], $note['title']]);
        if ($empty !== null) {
            $repository->deleteItem((int) $empty['id']);
        }

        return '';
    }

    // ── Zielordner ─────────────────────────────────────────────────────────

    /**
     * Ordner der Medienverwaltung zur Auswahl, ohne Systemordner und ohne die Datumsordner, die das CMS selbst anlegt.
     *
     * @return array<string, string> Pfad => Beschriftung
     */
    public function folders(): array
    {
        $skipDates = !empty($this->media->getSettings()['organize_month_year']);
        $folders = ['' => UploadText::t('public_upload.inbox.folder_root')];
        $walk = function (string $path) use (&$walk, &$folders, $skipDates): void {
            $children = $this->media->getFolders($path);
            foreach ($children instanceof WP_Error ? [] : $children as $child) {
                if (count($folders) >= self::MAX_FOLDERS) {
                    return;
                }
                if (($skipDates && preg_match('/^(?:19|20)\d{2}$/D', $child['name']) === 1) || $this->folder($child['path']) === null) {
                    continue;
                }
                $folders[$child['path']] = $child['path'];
                $walk($child['path']);
            }
        };
        $walk('');

        return $folders;
    }

    /** Geprüfter Zielordner; null bei unbekannten, versteckten und Systemordnern. */
    private function folder(string $folder): ?string
    {
        $folder = trim(str_replace('\\', '/', $folder), '/ ');
        if ($folder === '') {
            return '';
        }
        $valid = strlen($folder) <= 500 && preg_match('#(?:^|/)\.|//|[\x00-\x1F\x7F]#', $folder) === 0 && !$this->media->isInSystemFolder($folder) && $this->media->directoryExists($folder);

        return $valid ? $folder : null;
    }

    // ── Ausgabe ────────────────────────────────────────────────────────────

    /**
     * Gibt es zu dieser Datei eine Vorschau? Zu große Bilder und Funde der Dateiprüfung haben keine.
     *
     * @param array<string, mixed> $file Zeile aus UploadRepository::file()
     */
    public function hasPreview(array $file): bool
    {
        if (!extension_loaded('gd') || !in_array($file['mime'], self::PREVIEW_MIME, true) || $file['scan_result'] === 'infected') {
            return false;
        }
        $path = $this->repository->path($file);
        $size = $path !== null ? @getimagesize($path) : false;
        if ($size === false || $size[0] < 1 || $size[1] < 1 || !ImagePixelLimit::allows($size[0], $size[1])) {
            return false;
        }
        $memory = ini_parse_quantity((string) ini_get('memory_limit'));

        // Je nach PHP zählt der Bildspeicher zum `memory_limit`; gedrehte Bilder brauchen ihn doppelt.
        return $memory <= 0 || !self::gdUsesPhpMemory() || $size[0] * $size[1] * 10 + memory_get_usage() < $memory;
    }

    /** Vorschau als neu berechnetes JPEG, nie die eingesandten Bytes. Kehrt nur zurück, wenn es keine gibt. */
    public function streamPreview(int $fileId): void
    {
        $file = $this->repository->file($fileId);
        $path = $file !== null && $this->hasPreview($file) ? $this->repository->path($file) : null;
        if ($path === null) {
            return;
        }
        self::releaseSession();
        $jpeg = (new ImageProcessor())->jpegPreview($path, self::PREVIEW_EDGE);
        if ($jpeg instanceof WP_Error) {
            return;
        }
        self::headers('image/jpeg', strlen($jpeg), 'inline; filename="vorschau.jpg"');
        echo $jpeg;
        exit;
    }

    /** Eingesandte Datei als Anhang. Kehrt nur zurück, wenn sie nicht mehr im Eingang liegt. */
    public function streamFile(int $fileId): void
    {
        $file = $this->repository->file($fileId);
        $path = $file === null ? null : $this->repository->path($file);
        if ($path === null) {
            return;
        }
        self::audit('public_uploads.file_download', 'Eingesandte Datei heruntergeladen', $fileId, ['submission' => (int) $file['submission_id']]);
        self::releaseSession();
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        self::headers('application/octet-stream', (int) filesize($path), DownloadSecurity::contentDisposition((string) $file['original_name']));
        readfile($path);
        exit;
    }

    private static function headers(string $type, int $length, string $disposition): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $type);
        header('Content-Length: ' . $length);
        header('Content-Disposition: ' . $disposition);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: private, no-store');
        header_remove('Pragma');
        header_remove('Expires');
    }

    /** Eine lange Übertragung soll andere Seiten desselben Kontos nicht aufhalten. */
    private static function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private static function gdUsesPhpMemory(): bool
    {
        return str_contains((string) (gd_info()['GD Version'] ?? ''), 'bundled');
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $context ohne Angaben zur Person */
    public static function audit(string $action, string $description, int $id, array $context = []): void
    {
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, $action, $description, 'public_upload', $id, $context);
        } catch (\Throwable) {
            // Der Vorgang ist erledigt; das Protokoll hält ihn nicht auf.
        }
    }

    private static function remove(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private static function error(string $code): WP_Error
    {
        return new WP_Error('upload_' . $code, UploadText::t('public_upload.error.' . $code));
    }
}
