<?php
/**
 * Bilder der Downloads (4.5.3): Download-Bild, Kategoriebild und Screenshots mit Reihenfolge und Texten.
 *
 * Jedes Bild liegt in der Medienverwaltung und wird als `/uploads/…` gespeichert. Hochgeladene und übernommene Dateien prüft
 * {@see MediaService}: Art nach dem Inhalt, kein SVG, Pixelgrenze, ohne Kameradaten. Die Rechte `media.view` und `media.upload`
 * prüft der Aufrufer und gibt das Ergebnis mit; der Abgleich mit GitHub läuft ohne angemeldete Person.
 *
 * Die Website fragt Screenshots und Kategoriebilder erst ab, wenn es einmal welche gab ({@see self::isUsed()}).
 *
 * @package CMSv2\Core\Services\Downloads
 */

declare(strict_types=1);

namespace CMS\Services\Downloads;

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Database;
use CMS\Logger;
use CMS\Services\Media\ChunkedUploadService;
use CMS\Services\Media\LocalUploadSource;
use CMS\Services\MediaService;
use CMS\Services\PrivateStorageService;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class DownloadImageService
{
    public const TABLE = 'downloads_images';
    public const COVER = 'cover';
    public const SCREENSHOT = 'screenshot';
    public const MAX_SCREENSHOTS = 20;
    /** Grenze für Bilder aus fremder Quelle ({@see self::adoptLocalFile()}). */
    public const MAX_ADOPT_BYTES = 10 * 1024 * 1024;
    /** Ordner in der Medienverwaltung. `uploads/downloads` gehört den Dateien des früheren Plugins. */
    public const FOLDER = 'download-bilder';
    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];
    public const LOCALES = ['de', 'en'];
    public const MAX_ALT = 300;
    public const MAX_CAPTION = 500;
    /** Autoload-Option: Es gibt oder gab Screenshots oder Kategoriebilder. */
    public const USED_OPTION = 'downloads_images_used';

    /** Gelten unabhängig von den Einstellungen der Medienverwaltung. */
    private const UPLOAD_RULES = ['block_dangerous_types' => true, 'validate_image_content' => true, 'strip_exif' => true, 'unique_filenames' => true];
    private const MIME_EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif'];

    private static ?self $instance = null;

    private ?bool $available = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    // ── Zustand und Rechte ───────────────────────────────────────────────────

    /** Sind Tabelle und Spalten da? Vor dem Datenbank-Update auf Schema v34 nicht. */
    public function isAvailable(): bool
    {
        if ($this->available === null) {
            $db = Database::instance();
            $prefix = $db->getPrefix();
            try {
                $this->available = DownloadRepository::getInstance()->isAvailable()
                    && $db->tableExists($prefix . self::TABLE)
                    && $db->columnExists($prefix . 'downloads_items', 'cover_texts_json')
                    && $db->columnExists($prefix . 'downloads_items', 'cover_source_url')
                    && $db->columnExists($prefix . 'downloads_terms', 'image_media');
            } catch (\Throwable) {
                $this->available = false;
            }
        }

        return $this->available;
    }

    /** Ohne Screenshots und Kategoriebilder stellt die Website keine Abfrage mehr als vor 4.5.3. */
    public static function isUsed(): bool
    {
        return function_exists('get_option') && (string) get_option(self::USED_OPTION, '') === '1';
    }

    public static function maySelect(): bool
    {
        return self::hasCapability('media.view');
    }

    public static function mayUpload(): bool
    {
        return self::hasCapability('media.upload');
    }

    private static function hasCapability(string $capability): bool
    {
        try {
            return Auth::instance()->hasCapability($capability);
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Lesen ────────────────────────────────────────────────────────────────

    /**
     * Screenshots eines Downloads in ihrer Reihenfolge.
     *
     * @return list<array{id:int,path:string,width:int,height:int,is_decorative:bool,texts:array{alt:array{de:string,en:string},caption:array{de:string,en:string}},source_url:string,sort_order:int}>
     */
    public function screenshots(int $downloadId): array
    {
        if ($downloadId <= 0 || !$this->isAvailable()) {
            return [];
        }

        return array_map(self::hydrate(...), Database::instance()->get_results(
            'SELECT id, path, width, height, is_decorative, texts_json, source_url, sort_order FROM ' . $this->table() . ' WHERE download_id = ? ORDER BY sort_order ASC, id ASC',
            [$downloadId]
        ));
    }

    /**
     * Texte zum Download-Bild.
     *
     * @param array<string,mixed> $item Zeile des Downloads
     * @return array{alt:array{de:string,en:string},decorative:bool}
     */
    public static function coverTexts(array $item): array
    {
        $data = self::decode($item['cover_texts_json'] ?? null);

        return ['alt' => self::texts($data['alt'] ?? null, self::MAX_ALT), 'decorative' => !empty($data['decorative'])];
    }

    /**
     * Text in der gewünschten Sprache. Fehlt er, gilt der deutsche, sonst der englische; `lang` nennt dann dessen Sprache.
     *
     * @param array<string,string> $texts
     * @return array{text:string,lang:string}
     */
    public static function localizedText(array $texts, string $locale): array
    {
        foreach (array_unique([$locale, ...self::LOCALES]) as $candidate) {
            if (($texts[$candidate] ?? '') !== '') {
                return ['text' => (string) $texts[$candidate], 'lang' => $candidate === $locale ? '' : $candidate];
            }
        }

        return ['text' => '', 'lang' => ''];
    }

    /** Liegt das Bild auf einem fremden Server? Solche Bilder zeigt die Website nicht. */
    public static function isForeign(string $path): bool
    {
        return $path !== '' && DownloadRenderer::coverUrl($path) === '';
    }

    // ── Speichern aus der Verwaltung ─────────────────────────────────────────

    /**
     * Ganzes Formular „Bilder“ eines Downloads. Entweder wird alles übernommen oder nichts.
     *
     * @param array<string,mixed> $input `cover_media`, `cover_remove`, `cover_alt[de|en]`, `cover_decorative`,
     *                                   `shots[<id>][sort|alt_de|alt_en|caption_de|caption_en|decorative|remove]`, `new_paths` (ein Pfad je Zeile),
     *                                   `file_count` (Zahl der gewählten Dateien, zählt nur das Skript)
     * @param array<string,mixed> $files `cover_file`, `shot_files[]`
     * @return array{success:bool,error?:string,added?:int,notice?:string}
     */
    public function saveForm(int $downloadId, array $input, array $files, int $userId, bool $maySelect, bool $mayUpload): array
    {
        $item = $this->item($downloadId);
        if (is_string($item)) {
            return self::failure($item);
        }
        $current = [];
        foreach ($this->screenshots($downloadId) as $position => $shot) {
            $current[$shot['id']] = $shot + ['position' => $position + 1];
        }

        // Erst vollständig prüfen, dann Dateien ablegen, zuletzt schreiben.
        $rows = [];
        $removed = [];
        foreach (is_array($input['shots'] ?? null) ? $input['shots'] : [] as $id => $fields) {
            $id = (int) $id;
            // Nur Bilder dieses Downloads: Eine fremde Nummer im Formular ändert nichts.
            if (!isset($current[$id]) || !is_array($fields)) {
                return self::failure('not_found');
            }
            if (!empty($fields['remove'])) {
                $removed[] = $id;
                continue;
            }
            $sort = self::scalar($fields['sort'] ?? '');
            $sort = $sort !== '' ? max(1, min(999, (int) $sort)) : $current[$id]['position'];
            $rows[$id] = [
                'sort' => $sort,
                // Nach oben geschoben steht das Bild vor dem bisherigen Inhaber der Nummer, nach unten geschoben dahinter.
                'direction' => $sort <=> $current[$id]['position'],
                'is_decorative' => !empty($fields['decorative']) ? 1 : 0,
                'texts_json' => self::encodeShotTexts([
                    'alt' => ['de' => $fields['alt_de'] ?? '', 'en' => $fields['alt_en'] ?? ''],
                    'caption' => ['de' => $fields['caption_de'] ?? '', 'en' => $fields['caption_en'] ?? ''],
                ]),
            ];
        }

        $newPaths = [];
        foreach (preg_split('/\R/', is_string($input['new_paths'] ?? null) ? $input['new_paths'] : '') ?: [] as $line) {
            if (trim($line) !== '') {
                $newPaths[] = trim($line);
            }
        }
        $uploads = self::uploadList($files['shot_files'] ?? null);
        $coverUploads = self::uploadList($files['cover_file'] ?? null);
        // PHP verwirft Dateien über `max_file_uploads` ohne Meldung. Was das Skript gezählt hat, aber nicht ankam, fehlt deshalb.
        $arrived = count($uploads) + count($coverUploads);
        $fileLimit = (int) ini_get('max_file_uploads');
        $lost = max(0, (int) self::scalar($input['file_count'] ?? '') - $arrived);
        $added = count($newPaths) + count($uploads) + $lost;
        if ($added > 0 && count($current) - count($removed) + $added > self::MAX_SCREENSHOTS) {
            return self::failure('too_many', (string) self::MAX_SCREENSHOTS);
        }
        if (($uploads !== [] || $coverUploads !== []) && !$mayUpload) {
            return self::failure('no_upload_right');
        }
        if ($lost > 0) {
            return self::failure($arrived > 0 ? 'too_many_files' : 'upload_failed', (string) $fileLimit);
        }

        $oldCover = (string) ($item['cover_media'] ?? '');
        $cover = trim(array_key_exists('cover_media', $input) ? self::scalar($input['cover_media']) : $oldCover);
        // „Entfernen“ gilt dem bisherigen Bild; ein gleichzeitig gewähltes neues bleibt.
        $cover = !empty($input['cover_remove']) && $cover === $oldCover ? '' : $cover;
        if ($coverUploads === [] && $cover !== '' && $cover !== $oldCover) {
            if (!$maySelect) {
                return self::failure('no_view_right');
            }
            $checked = $this->checkPath($cover);
            if (!$checked['success']) {
                return $checked;
            }
            $cover = $checked['path'];
        }
        $pending = [];
        foreach ($newPaths as $path) {
            if (!$maySelect) {
                return self::failure('no_view_right');
            }
            $checked = $this->checkPath($path);
            if (!$checked['success']) {
                return $checked;
            }
            $pending[] = ['path' => $checked['path'], 'width' => $checked['width'], 'height' => $checked['height']];
        }
        foreach ([...$coverUploads, ...$uploads] as $file) {
            $problem = $this->uploadProblem($file);
            if ($problem !== null) {
                return $problem;
            }
        }

        $stored = [];
        foreach ([...$coverUploads, ...$uploads] as $index => $file) {
            $result = $this->store($file);
            if (!$result['success']) {
                $this->discard($stored);

                return $result;
            }
            $stored[] = $result['path'];
            if ($index < count($coverUploads)) {
                $cover = $result['path'];
            } else {
                $pending[] = ['path' => $result['path'], 'width' => $result['width'], 'height' => $result['height']];
            }
        }

        $coverData = [
            'cover_media' => $cover,
            'cover_texts_json' => $cover === '' ? null : self::encodeCoverTexts([
                'alt' => is_array($input['cover_alt'] ?? null) ? $input['cover_alt'] : [], 'decorative' => !empty($input['cover_decorative']),
            ]),
        ] + ($cover !== $oldCover ? ['cover_source_url' => ''] : []);

        $error = $this->write($downloadId, static function (Database $db, string $table, array $ids) use ($rows, $removed, $pending, $coverData, $userId, $downloadId): ?string {
            // Ein zweites Fenster kann inzwischen Bilder hinzugefügt oder entfernt haben.
            if ($pending !== [] && count(array_diff($ids, $removed)) + count($pending) > self::MAX_SCREENSHOTS) {
                return 'too_many';
            }
            foreach ($removed as $id) {
                $db->execute("DELETE FROM {$table} WHERE id = ? AND download_id = ?", [$id, $downloadId]);
            }
            $order = [];
            foreach (array_values(array_diff($ids, $removed)) as $index => $id) {
                $order[$id] = [$rows[$id]['sort'] ?? $index + 1, $rows[$id]['direction'] ?? 0, $index];
            }
            asort($order);
            $position = 0;
            foreach (array_keys($order) as $id) {
                $position++;
                $set = isset($rows[$id]) ? ['texts_json' => $rows[$id]['texts_json'], 'is_decorative' => $rows[$id]['is_decorative']] : [];
                if (!$db->update(self::TABLE, $set + ['sort_order' => $position], ['id' => $id, 'download_id' => $downloadId])) {
                    return 'save_failed';
                }
            }
            foreach ($pending as $image) {
                self::insertShot($db, $downloadId, $image, ++$position, $userId);
            }

            return DownloadRepository::getInstance()->updateItem($downloadId, $coverData + ($userId > 0 ? ['updated_by' => $userId] : [])) ? null : 'save_failed';
        });
        if ($error !== null) {
            $this->discard($stored);

            return self::failure($error, (string) self::MAX_SCREENSHOTS);
        }
        $this->changed($downloadId, $userId, $pending !== []);

        $maybeLost = $fileLimit > 0 && $arrived >= $fileLimit && self::scalar($input['file_count'] ?? '') === '';

        return ['success' => true, 'added' => count($pending)]
            + ($maybeLost ? ['notice' => sprintf((string) __('downloads.images.file_limit'), $fileLimit)] : []);
    }

    /**
     * Kategoriebild setzen, hochladen oder entfernen. Ein Kategoriebild ist Schmuck und hat keinen Alternativtext.
     *
     * @param array<string,mixed>|null $file Eintrag aus $_FILES
     * @return array{success:bool,error?:string}
     */
    public function saveCategoryImage(int $categoryId, string $path, ?array $file, bool $remove, int $userId, bool $maySelect, bool $mayUpload): array
    {
        $repo = DownloadRepository::getInstance();
        $term = $this->isAvailable() ? $repo->findTerm($categoryId) : null;
        if ($term === null) {
            return self::failure($this->isAvailable() ? 'category_not_found' : 'unavailable');
        }
        $old = (string) ($term['image_media'] ?? '');
        $path = trim($path);
        $path = $remove && $path === $old ? '' : $path;
        $uploads = self::uploadList($file);
        $stored = [];
        if ($uploads !== []) {
            if (!$mayUpload) {
                return self::failure('no_upload_right');
            }
            $result = $this->uploadProblem($uploads[0]) ?? $this->store($uploads[0]);
            if (!$result['success']) {
                return $result;
            }
            $path = $result['path'];
            $stored = [$path];
        } elseif ($path !== '' && $path !== $old) {
            if (!$maySelect) {
                return self::failure('no_view_right');
            }
            $checked = $this->checkPath($path);
            if (!$checked['success']) {
                return $checked;
            }
            $path = $checked['path'];
        }
        if ($path === $old) {
            return ['success' => true];
        }
        if (!$repo->updateTerm($categoryId, ['image_media' => $path])) {
            $this->discard($stored);

            return self::failure('save_failed');
        }
        if ($path !== '') {
            self::markUsed();
        }
        AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'downloads.category.image', $path !== '' ? 'Kategoriebild gesetzt' : 'Kategoriebild entfernt', 'download_category', $categoryId, ['user_id' => $userId]);
        DownloadService::getInstance()->afterCategorySave($categoryId);

        return ['success' => true];
    }

    // ── Einzelne Bilder setzen (Abgleich mit GitHub, Übernahmen) ─────────────

    /**
     * Download-Bild setzen; `''` entfernt es.
     *
     * @param array{alt?:array<string,string>,decorative?:bool} $texts
     * @return array{success:bool,error?:string,path?:string}
     */
    public function setCover(int $downloadId, string $path, array $texts = [], int $userId = 0, string $sourceUrl = ''): array
    {
        $item = $this->item($downloadId);
        if (is_string($item)) {
            return self::failure($item);
        }
        if ($path !== '') {
            $checked = $this->checkPath($path);
            if (!$checked['success']) {
                return $checked;
            }
            $path = $checked['path'];
        }
        $ok = DownloadRepository::getInstance()->updateItem($downloadId, [
            'cover_media' => $path,
            'cover_texts_json' => $path !== '' ? self::encodeCoverTexts($texts) : null,
            'cover_source_url' => $path !== '' ? self::sourceUrl($sourceUrl) : '',
        ] + ($userId > 0 ? ['updated_by' => $userId] : []));
        if (!$ok) {
            return self::failure('save_failed');
        }
        $this->changed($downloadId, $userId, false);

        return ['success' => true, 'path' => $path];
    }

    /**
     * Screenshot am Ende anfügen.
     *
     * @param array{alt?:array<string,string>,caption?:array<string,string>,decorative?:bool} $texts
     * @return array{success:bool,error?:string,id?:int,path?:string}
     */
    public function addScreenshot(int $downloadId, string $path, array $texts = [], int $userId = 0, string $sourceUrl = ''): array
    {
        $item = $this->item($downloadId);
        if (is_string($item)) {
            return self::failure($item);
        }
        $checked = $this->checkPath($path);
        if (!$checked['success']) {
            return $checked;
        }
        $id = 0;
        $error = $this->write($downloadId, static function (Database $db, string $table, array $ids) use ($checked, $texts, $userId, $sourceUrl, $downloadId, &$id): ?string {
            if (count($ids) >= self::MAX_SCREENSHOTS) {
                return 'too_many';
            }
            $last = (int) $db->get_var("SELECT COALESCE(MAX(sort_order), 0) FROM {$table} WHERE download_id = ?", [$downloadId]);
            $id = self::insertShot($db, $downloadId, $checked, $last + 1, $userId, $texts, $sourceUrl);

            return null;
        });
        if ($error !== null) {
            return self::failure($error, (string) self::MAX_SCREENSHOTS);
        }
        $this->changed($downloadId, $userId, true);

        return ['success' => true, 'id' => $id, 'path' => $checked['path']];
    }

    /**
     * Bild aus einer lokalen Datei übernehmen, etwa aus einem Abruf von GitHub (S454-11): höchstens 10 MB, Endung nach dem
     * Inhalt, kein SVG, Pixelgrenze, ohne Kameradaten. Die Datei selbst bleibt liegen; der Aufrufer räumt sie weg.
     *
     * @param string $target {@see self::COVER} oder {@see self::SCREENSHOT}
     * @param array{alt?:array<string,string>,caption?:array<string,string>,decorative?:bool} $texts
     * @return array{success:bool,error?:string,path?:string,id?:int}
     */
    public function adoptLocalFile(int $downloadId, string $localFile, string $fileName, string $target, array $texts = [], int $userId = 0, string $sourceUrl = ''): array
    {
        if (!in_array($target, [self::COVER, self::SCREENSHOT], true)) {
            throw new \InvalidArgumentException('Ziel des Bildes ist unbekannt.');
        }
        $item = $this->item($downloadId);
        if (is_string($item)) {
            return self::failure($item);
        }
        if ($target === self::SCREENSHOT && count($this->screenshots($downloadId)) >= self::MAX_SCREENSHOTS) {
            return self::failure('too_many', (string) self::MAX_SCREENSHOTS);
        }
        clearstatcache(true, $localFile);
        $size = is_link($localFile) || !is_file($localFile) ? 0 : (int) filesize($localFile);
        if ($size <= 0) {
            return self::failure('upload_failed');
        }
        if ($size > self::MAX_ADOPT_BYTES) {
            return self::failure('too_large', DownloadSecurity::formatBytes(self::MAX_ADOPT_BYTES));
        }
        $info = @getimagesize($localFile);
        $extension = self::MIME_EXTENSIONS[(string) ($info['mime'] ?? '')] ?? '';
        if ($extension === '') {
            return self::failure('type');
        }
        $work = '';
        try {
            $work = PrivateStorageService::getInstance()->path('exchange') . bin2hex(random_bytes(16)) . '.' . $extension;
            if (!@copy($localFile, $work) || !LocalUploadSource::trust($work)) {
                return self::failure('upload_failed');
            }
            $name = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo(basename(str_replace('\\', '/', $fileName)), PATHINFO_FILENAME)) ?? '';
            $file = ['name' => (trim(substr($name, 0, 80), '-') ?: 'download-bild') . '.' . $extension, 'type' => (string) $info['mime'], 'tmp_name' => $work, 'error' => UPLOAD_ERR_OK, 'size' => $size];
            $stored = $this->uploadProblem($file) ?? $this->store($file);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('downloads')->error('Bild konnte nicht übernommen werden.', ['id' => $downloadId, 'exception' => $e::class, 'message' => $e->getMessage()]);

            return self::failure('upload_failed');
        } finally {
            if ($work !== '') {
                LocalUploadSource::discard($work);
                if (is_file($work)) {
                    @unlink($work);
                }
            }
        }
        if (!$stored['success']) {
            return $stored;
        }
        $result = $target === self::COVER
            ? $this->setCover($downloadId, $stored['path'], $texts, $userId, $sourceUrl)
            : $this->addScreenshot($downloadId, $stored['path'], $texts, $userId, $sourceUrl);
        if (!$result['success']) {
            $this->discard([$stored['path']]);
        }

        return $result;
    }

    /**
     * Ein Bild aus der Medienverwaltung prüfen: eigener Pfad, vorhandene Datei, Bild nach Endung und Inhalt.
     *
     * @return array{success:true,path:string,width:int,height:int}|array{success:false,error:string}
     */
    public function checkPath(string $path): array
    {
        $path = trim($path);
        $base = DownloadRenderer::siteBase();
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        if (preg_match('#^(?:https?:)?//#i', $path) === 1) {
            return self::failure('foreign');
        }
        if (!str_starts_with($path, '/uploads/') || DownloadService::normalizeCover($path) === null) {
            return self::failure('path');
        }
        $relative = substr($path, strlen('/uploads/'));
        $segments = explode('/', $relative);
        if (array_filter($segments, static fn (string $part): bool => $part === '' || $part[0] === '.') !== []
            || strtolower($segments[0]) === 'member' || MediaService::getInstance()->isInSystemFolder($relative)) {
            return self::failure('path');
        }
        if (!in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
            return self::failure('type');
        }
        $root = realpath((string) UPLOAD_PATH);
        $file = $root !== false ? realpath($root . '/' . $relative) : false;
        if ($file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
            return self::failure('missing');
        }
        $info = @getimagesize($file);
        if (!is_array($info) || !isset(self::MIME_EXTENSIONS[(string) ($info['mime'] ?? '')])) {
            return self::failure('type');
        }

        return ['success' => true, 'path' => $path, 'width' => (int) $info[0], 'height' => (int) $info[1]];
    }

    // ── Intern ───────────────────────────────────────────────────────────────

    private function table(): string
    {
        return Database::instance()->getPrefix() . self::TABLE;
    }

    /** @return array<string,mixed>|string Zeile oder Name des Fehlers */
    private function item(int $downloadId): array|string
    {
        if (!$this->isAvailable()) {
            return 'unavailable';
        }
        $item = DownloadRepository::getInstance()->findItem($downloadId);
        if ($item === null) {
            return 'download_not_found';
        }

        return (string) $item['status'] === 'trash' ? 'in_trash' : $item;
    }

    /**
     * Schreiben unter der Sperre des Downloads, damit zwei Anfragen zusammen nie über die Höchstzahl kommen.
     *
     * @param \Closure(Database, string, list<int>): ?string $work bekommt die vorhandenen Nummern in ihrer Reihenfolge
     * @return string|null Name des Fehlers
     */
    private function write(int $downloadId, \Closure $work): ?string
    {
        $db = Database::instance();
        $table = $this->table();
        $pdo = $db->getPdo();
        $own = !$pdo->inTransaction();
        try {
            $own && $pdo->beginTransaction();
            $error = 'download_not_found';
            if ($db->get_var("SELECT id FROM {$db->getPrefix()}downloads_items WHERE id = ? FOR UPDATE", [$downloadId]) !== null) {
                $error = $work($db, $table, array_map('intval', $db->get_col("SELECT id FROM {$table} WHERE download_id = ? ORDER BY sort_order ASC, id ASC", [$downloadId])));
            }
            if ($own) {
                $error === null ? $pdo->commit() : $pdo->rollBack();
            }

            return $error;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::instance()->withChannel('downloads')->error('Bilder konnten nicht gespeichert werden.', ['id' => $downloadId, 'exception' => $e::class, 'message' => $e->getMessage()]);

            return 'save_failed';
        }
    }

    /**
     * @param array{path:string,width:int,height:int} $image
     * @param array<string,mixed> $texts
     */
    private static function insertShot(Database $db, int $downloadId, array $image, int $position, int $userId, array $texts = [], string $sourceUrl = ''): int
    {
        $id = $db->insert(self::TABLE, [
            'download_id' => $downloadId,
            'path' => $image['path'],
            'width' => $image['width'],
            'height' => $image['height'],
            'is_decorative' => !empty($texts['decorative']) ? 1 : 0,
            'texts_json' => self::encodeShotTexts($texts),
            'source_url' => self::sourceUrl($sourceUrl),
            'sort_order' => $position,
            'created_by' => $userId > 0 ? $userId : null,
        ]);
        if (!is_int($id) || $id <= 0) {
            throw new \RuntimeException('Screenshot wurde nicht gespeichert.');
        }

        return $id;
    }

    private function changed(int $downloadId, int $userId, bool $screenshots): void
    {
        if ($screenshots) {
            self::markUsed();
        }
        DownloadService::getInstance()->afterImageChange($downloadId, $userId);
    }

    private static function markUsed(): void
    {
        if (!self::isUsed()) {
            update_option(self::USED_OPTION, '1');
        }
    }

    /**
     * Prüfen, bevor die erste Datei abgelegt wird.
     *
     * @param array<string,mixed> $file
     * @return array{success:false,error:string}|null
     */
    private function uploadProblem(array $file): ?array
    {
        $settings = MediaService::getInstance()->getSettings();
        $limit = DownloadSecurity::formatBytes(ChunkedUploadService::iniBytes((string) ($settings['max_upload_size'] ?? '')));
        $code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
            // Hier hat PHP abgelehnt: Dessen Grenze liegt unter der aus den Einstellungen.
            return self::failure('too_large', DownloadSecurity::formatBytes(DownloadSettings::serverUploadLimit()));
        }
        if ($code !== UPLOAD_ERR_OK || !is_file((string) ($file['tmp_name'] ?? ''))) {
            return self::failure('upload_failed');
        }
        if (!in_array(strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
            return self::failure('type');
        }
        $valid = MediaService::getInstance()->validateUploadFile($file, self::UPLOAD_RULES + $settings);

        return $valid instanceof WP_Error ? self::mediaFailure($valid, $limit) : null;
    }

    /**
     * @param array<string,mixed> $file
     * @return array{success:true,path:string,width:int,height:int}|array{success:false,error:string}
     */
    private function store(array $file): array
    {
        $stored = MediaService::getInstance()->uploadManagedFile($file, self::FOLDER, false, self::UPLOAD_RULES);
        if ($stored instanceof WP_Error) {
            return self::mediaFailure($stored, '');
        }
        $path = '/uploads/' . trim((string) $stored['path'], '/');
        $checked = $this->checkPath($path);
        if (!$checked['success']) {
            $this->discard([$path]);
        }

        return $checked;
    }

    /** @param list<string> $paths eben abgelegte Dateien, die nicht gebraucht werden */
    private function discard(array $paths): void
    {
        foreach ($paths as $path) {
            MediaService::getInstance()->deleteItem(substr($path, strlen('/uploads/')));
        }
    }

    /** @return array{success:false,error:string} */
    private static function mediaFailure(WP_Error $error, string $limit): array
    {
        return match ((string) $error->get_error_code()) {
            'size_limit', 'file_too_large' => self::failure('too_large', $limit),
            'image_too_large', 'image_too_heavy' => self::failure('too_many_pixels'),
            'type_not_allowed', 'type_blocked', 'dangerous_type', 'missing_extension', 'mime_mismatch', 'invalid_image', 'extension_mismatch' => self::failure('type'),
            default => self::failure('upload_failed'),
        };
    }

    /** @return array{success:false,error:string} */
    private static function failure(string $name, string $value = ''): array
    {
        $key = match ($name) {
            'unavailable' => 'downloads.error.unavailable',
            'download_not_found' => 'downloads.error.not_found',
            'category_not_found' => 'downloads.error.category_not_found',
            'in_trash' => 'downloads.error.in_trash',
            'save_failed' => 'downloads.error.save_failed',
            'upload_failed' => 'downloads.error.upload_failed',
            default => 'downloads.images.error.' . $name,
        };
        $text = (string) __($key);

        return ['success' => false, 'error' => str_contains($text, '%s') ? sprintf($text, $value) : $text];
    }

    /**
     * Dateien aus einem einzelnen oder mehrfachen Dateifeld, ohne leere Einträge.
     *
     * @return list<array<string,mixed>>
     */
    private static function uploadList(mixed $field): array
    {
        if (!is_array($field) || !isset($field['name'])) {
            return [];
        }
        $files = [];
        foreach (is_array($field['name']) ? array_keys($field['name']) : [null] as $key) {
            $file = [];
            foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $part) {
                $value = $key === null ? ($field[$part] ?? '') : ($field[$part][$key] ?? '');
                $file[$part] = is_scalar($value) ? $value : '';
            }
            if ((int) $file['error'] !== UPLOAD_ERR_NO_FILE) {
                $files[] = $file;
            }
        }

        return $files;
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function sourceUrl(string $url): string
    {
        $url = trim($url);

        return strlen($url) <= 500 && preg_match('#^https://[^\s"\'<>]+$#i', $url) === 1 ? $url : '';
    }

    /** @return array{de:string,en:string} */
    private static function texts(mixed $texts, int $max): array
    {
        $result = [];
        foreach (self::LOCALES as $locale) {
            $value = is_array($texts) ? ($texts[$locale] ?? '') : '';
            $result[$locale] = DownloadService::plainText(self::scalar($value), $max);
        }

        return $result;
    }

    /** @param array<string,mixed> $texts */
    private static function encodeCoverTexts(array $texts): ?string
    {
        $alt = array_filter(self::texts($texts['alt'] ?? null, self::MAX_ALT), static fn (string $text): bool => $text !== '');
        $data = ($alt !== [] ? ['alt' => $alt] : []) + (!empty($texts['decorative']) ? ['decorative' => true] : []);

        return $data !== [] ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null;
    }

    /** @param array<string,mixed> $texts */
    private static function encodeShotTexts(array $texts): ?string
    {
        $data = [];
        foreach (['alt' => self::MAX_ALT, 'caption' => self::MAX_CAPTION] as $kind => $max) {
            $values = array_filter(self::texts($texts[$kind] ?? null, $max), static fn (string $text): bool => $text !== '');
            if ($values !== []) {
                $data[$kind] = $values;
            }
        }

        return $data !== [] ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null;
    }

    /** @return array<string,mixed> */
    private static function decode(mixed $json): array
    {
        $data = is_string($json) && $json !== '' ? json_decode($json, true) : null;

        return is_array($data) ? $data : [];
    }

    /** @return array<string,mixed> */
    private static function hydrate(object $row): array
    {
        $texts = self::decode($row->texts_json ?? null);

        return [
            'id' => (int) $row->id,
            'path' => (string) $row->path,
            'width' => (int) $row->width,
            'height' => (int) $row->height,
            'is_decorative' => (int) $row->is_decorative === 1,
            'texts' => ['alt' => self::texts($texts['alt'] ?? null, self::MAX_ALT), 'caption' => self::texts($texts['caption'] ?? null, self::MAX_CAPTION)],
            'source_url' => (string) $row->source_url,
            'sort_order' => (int) $row->sort_order,
        ];
    }
}
