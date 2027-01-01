<?php
/**
 * Upload in Teilstücken (V50-17, 4.4.1): Dateien über den PHP-Grenzen `upload_max_filesize` und `post_max_size`.
 *
 * Der Browser zerlegt die Datei, der Server hängt die Teilstücke im privaten Speicher aneinander (`private/upload-parts`,
 * von außen nicht abrufbar). Erst die vollständige Datei läuft durch dieselbe Prüfung und Ablage wie jeder andere Upload
 * (`FileUploadService::store()`); vorher liegt nichts unter `uploads/`.
 *
 * - Ein Vorgang gehört einem Konto. Andere Konten sehen ihn nicht, auch nicht mit der Kennung.
 * - Seit 4.5.2 kann statt des Kontos ein allgemeiner Eigentümer stehen (`$owner`, letzter Parameter), zum Beispiel die zufällige Kennung
 *   eines Gasts der Upload-Seite. Mit `$owner` zählt die Kontonummer nicht, und die Wege für Konten sehen den Vorgang nicht.
 * - Der Server kennt als Einziger den Stand: Ein Teilstück muss genau am Ende der bisherigen Datei ansetzen, sonst nennt die
 *   Antwort die richtige Stelle. So lässt sich ein abgebrochener Upload fortsetzen, ohne dass Teile doppelt landen.
 * - Größe, Endung, Kontingent und freier Platz werden schon beim Start geprüft, damit nichts umsonst übertragen wird.
 * - Liegengebliebene Vorgänge verschwinden nach 24 Stunden (stündlicher Cron und jeder neue Start).
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

use CMS\Services\PrivateStorageService;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class ChunkedUploadService
{
    public const STORAGE_AREA = 'upload-parts';
    public const EXPIRES_AFTER = 86400;
    private const int IDLE_AFTER = 900;
    /** Offene Vorgänge je Konto. */
    public const MAX_OPEN_ADMIN = 20;
    public const MAX_OPEN_MEMBER = 5;
    private const MAX_CHUNK = 8 * 1024 * 1024;
    private const MIN_CHUNK = 64 * 1024;
    /** Platz für Formularfelder und Multipart-Rahmen neben dem Teilstück. */
    private const REQUEST_OVERHEAD = 64 * 1024;

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(private readonly ?string $directory = null)
    {
    }

    /** Größe eines Teilstücks, die diese PHP-Installation in einer Anfrage annimmt. */
    public static function chunkSize(?string $uploadMax = null, ?string $postMax = null): int
    {
        $limit = self::MAX_CHUNK;
        $upload = self::iniBytes($uploadMax ?? (string) ini_get('upload_max_filesize'));
        $post = self::iniBytes($postMax ?? (string) ini_get('post_max_size'));
        if ($upload > 0) {
            $limit = min($limit, $upload);
        }
        if ($post > 0) {
            $limit = min($limit, $post - self::REQUEST_OVERHEAD);
        }

        return max(self::MIN_CHUNK, $limit);
    }

    /** `8M`, `1G`, `512K` oder Byte; 0 = ohne Grenze. */
    public static function iniBytes(string $value): int
    {
        if (preg_match('/^\s*(\d+)\s*([KMG]?)/i', $value, $match) !== 1) {
            return 0;
        }

        return (int) $match[1] * match (strtoupper($match[2])) {
            'G' => 1024 ** 3,
            'M' => 1024 ** 2,
            'K' => 1024,
            default => 1,
        };
    }

    /**
     * Vorgang anlegen oder einen offenen für dieselbe Datei fortsetzen.
     *
     * @param array{name: string, size: int, target: string, purpose?: string, fingerprint?: string} $file
     * @param int $openLimit höchstens so viele offene Vorgänge des Kontos
     * @param int $quotaLeft freies Kontingent in Byte, -1 = ohne Grenze; offene Vorgänge werden angerechnet
     * @param string $owner allgemeiner Eigentümer `[A-Za-z0-9_-]{1,64}` statt des Kontos, '' = Konto
     * @return array{id: string, offset: int, size: int, chunk_size: int}|WP_Error
     */
    public function start(int $userId, array $file, int $openLimit = self::MAX_OPEN_ADMIN, int $quotaLeft = -1, string $owner = ''): array|WP_Error
    {
        $name = trim((string) $file['name']);
        $size = (int) $file['size'];
        if (!self::isOwner($userId, $owner) || $name === '' || strlen($name) > 255 || $size <= 0) {
            return new WP_Error('chunk_invalid', 'Die Angaben zur Datei sind unvollständig.');
        }
        $this->cleanupExpired();

        $lock = $this->lock($userId, $owner);
        try {
            $entry = [
                'user_id' => $owner !== '' ? 0 : $userId,
                'name' => $name,
                'size' => $size,
                'target' => (string) $file['target'],
                'purpose' => (string) ($file['purpose'] ?? 'upload'),
                'fingerprint' => self::fingerprint((string) ($file['fingerprint'] ?? '')),
            ] + ($owner !== '' ? ['owner' => $owner] : []);
            $open = $this->openUploads($userId, $owner);
            foreach ($open as $id => $known) {
                if ($entry['fingerprint'] !== '' && array_intersect_key($known, $entry) == $entry) {
                    return ['id' => $id, 'offset' => $this->received($id), 'size' => $size, 'chunk_size' => self::chunkSize()];
                }
            }
            $full = static fn (array $open): bool => count($open) >= max(1, $openLimit)
                || ($quotaLeft >= 0 && array_sum(array_column($open, 'size')) + $size > $quotaLeft);
            // Unterbrochene Uploads weichen neuen, der älteste zuerst; sonst blockierten sie das Konto bis zu 24 Stunden.
            if ($full($open)) {
                foreach ($this->idleUploads(array_keys($open)) as $id) {
                    $this->remove($id);
                    unset($open[$id]);
                    if (!$full($open)) {
                        break;
                    }
                }
            }
            if (count($open) >= max(1, $openLimit)) {
                return new WP_Error('chunk_too_many', 'Es laufen schon zu viele Uploads. Warte, bis einer fertig ist. Unterbrochene Uploads geben nach 15 Minuten ihren Platz frei.');
            }
            if ($quotaLeft >= 0 && array_sum(array_column($open, 'size')) + $size > $quotaLeft) {
                return new WP_Error('chunk_quota', 'Dein Speicherplatz für Uploads reicht für diese Datei nicht aus.');
            }
            $free = @disk_free_space($this->directory());
            if (is_float($free) && $free < $size * 1.05) {
                return new WP_Error('chunk_disk_full', 'Auf dem Server ist nicht genug Platz für diese Datei.');
            }

            $id = bin2hex(random_bytes(16));
            $entry['created'] = time();
            $json = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($json)
                || @file_put_contents($this->partFile($id), '') === false
                || @file_put_contents($this->infoFile($id), $json, LOCK_EX) === false) {
                $this->remove($id);

                return new WP_Error('chunk_write', 'Der Upload konnte nicht vorbereitet werden.');
            }
            @chmod($this->partFile($id), 0600);
            @chmod($this->infoFile($id), 0600);

            return ['id' => $id, 'offset' => 0, 'size' => $size, 'chunk_size' => self::chunkSize()];
        } finally {
            MemberUploadQuota::release($lock);
        }
    }

    /**
     * Teilstück anhängen.
     *
     * @param string $sha256 Prüfsumme des Teilstücks vom Browser (nur bei https verfügbar), leer = ohne Vergleich
     * @return array{offset: int, size: int, complete: bool}|WP_Error bei `chunk_offset` nennt `get_error_data()['offset']` den Stand
     */
    public function append(int $userId, string $id, int $offset, string $chunkPath, string $sha256 = '', string $owner = ''): array|WP_Error
    {
        $entry = $this->entry($userId, $id, $owner);
        if ($entry === null) {
            return self::unknown();
        }
        $length = is_file($chunkPath) ? (int) filesize($chunkPath) : 0;
        if ($length <= 0 || $length > self::MAX_CHUNK) {
            return new WP_Error('chunk_size', 'Das Teilstück ist leer oder zu groß.');
        }
        if ($sha256 !== '' && !hash_equals(strtolower($sha256), (string) hash_file('sha256', $chunkPath))) {
            return new WP_Error('chunk_hash', 'Das Teilstück ist beschädigt angekommen.');
        }

        // Nie neu anlegen: Ein gleichzeitiger Abschluss oder Abbruch hat die Datei schon entfernt.
        $target = @fopen($this->partFile($id), 'r+b');
        if ($target === false) {
            return self::unknown();
        }
        try {
            if (!flock($target, LOCK_EX)) {
                return new WP_Error('chunk_write', 'Das Teilstück konnte nicht gespeichert werden.');
            }
            // Während des Wartens auf die Sperre kann der Vorgang abgebrochen worden sein.
            if (!is_file($this->infoFile($id))) {
                return self::unknown();
            }
            $received = (int) (fstat($target)['size'] ?? 0);
            if ($offset !== $received) {
                return new WP_Error('chunk_offset', 'Das Teilstück passt nicht an diese Stelle.', ['offset' => $received]);
            }
            if ($received + $length > $entry['size']) {
                return new WP_Error('chunk_overflow', 'Es kamen mehr Daten an als angekündigt.');
            }
            $source = @fopen($chunkPath, 'rb');
            if ($source === false) {
                return new WP_Error('chunk_write', 'Das Teilstück konnte nicht gelesen werden.');
            }
            fseek($target, $received);
            $written = stream_copy_to_stream($source, $target);
            fclose($source);
            if ($written !== $length || !fflush($target)) {
                // Halbes Teilstück zurücknehmen, damit der Browser es noch einmal schicken kann.
                ftruncate($target, $received);

                return new WP_Error('chunk_write', 'Das Teilstück konnte nicht gespeichert werden.');
            }
            $received += $length;

            return ['offset' => $received, 'size' => $entry['size'], 'complete' => $received === $entry['size']];
        } finally {
            flock($target, LOCK_UN);
            fclose($target);
        }
    }

    /**
     * Vollständige Datei zur Prüfung und Ablage übernehmen. Der Vorgang endet damit, auch wenn die Datei abgelehnt wird; der
     * Aufrufer verwirft sie dann mit `LocalUploadSource::discard()`.
     *
     * @return array{file: array{name: string, type: string, tmp_name: string, error: int, size: int}, target: string, purpose: string}|WP_Error
     */
    public function finish(int $userId, string $id, string $purpose = 'upload', string $owner = ''): array|WP_Error
    {
        $entry = $this->entry($userId, $id, $owner);
        if ($entry === null || $entry['purpose'] !== $purpose) {
            return self::unknown();
        }
        $received = $this->received($id);
        if ($received !== $entry['size']) {
            return new WP_Error('chunk_incomplete', 'Der Upload ist noch nicht vollständig.', ['offset' => $received]);
        }
        // Umbenennen beendet den Vorgang: Ein zweiter gleichzeitiger Abschluss findet keine Datei mehr.
        $assembled = $this->directory() . 'done-' . $id . '.tmp';
        if (!@rename($this->partFile($id), $assembled)) {
            return self::unknown();
        }
        @unlink($this->infoFile($id));
        if (!LocalUploadSource::trust($assembled)) {
            @unlink($assembled);

            return new WP_Error('chunk_write', 'Der Upload konnte nicht abgeschlossen werden.');
        }
        // Die Ablage vergleicht Änderungszeiten von Bild und Fassungen; maßgeblich ist der Abschluss, nicht der erste Teil.
        @touch($assembled);

        return [
            'file' => ['name' => $entry['name'], 'type' => '', 'tmp_name' => $assembled, 'error' => UPLOAD_ERR_OK, 'size' => $entry['size']],
            'target' => $entry['target'],
            'purpose' => $entry['purpose'],
        ];
    }

    public function abort(int $userId, string $id, string $owner = ''): bool
    {
        if ($this->entry($userId, $id, $owner) === null) {
            return false;
        }
        $this->remove($id);

        return true;
    }

    /**
     * Stand eines eigenen Vorgangs, ohne ihn zu beenden (4.5.2). `path` ist die Datei mit den bisher angekommenen Daten.
     *
     * @return array{name: string, size: int, received: int, target: string, purpose: string, path: string, idle: bool}|null unbekannt oder fremd;
     *         `idle`: seit 15 Minuten ohne neue Daten, zählt in reservedBytes() nur mit dem, was da ist
     */
    public function inspect(int $userId, string $id, string $owner = ''): ?array
    {
        $entry = $this->entry($userId, $id, $owner);

        return $entry === null ? null : [
            'name' => $entry['name'],
            'size' => $entry['size'],
            'received' => $this->received($id),
            'target' => $entry['target'],
            'purpose' => $entry['purpose'],
            'path' => $this->partFile($id),
            'idle' => $this->isIdle($id),
        ];
    }

    /**
     * Speicher, den offene Vorgänge eines Zwecks noch belegen werden (4.5.2): bei laufenden die angekündigte Größe, bei unterbrochenen nur, was
     * schon da ist. So blockiert niemand mit bloßen Ankündigungen den Platz der anderen.
     */
    public function reservedBytes(string $purpose): int
    {
        $bytes = 0;
        foreach (glob($this->directory() . '*.json') ?: [] as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            if (!is_array($data) || ($data['purpose'] ?? '') !== $purpose) {
                continue;
            }
            $id = pathinfo($file, PATHINFO_FILENAME);
            $received = $this->received($id);
            $bytes += $this->isIdle($id) ? $received : max($received, (int) ($data['size'] ?? 0));
        }

        return $bytes;
    }

    /** Vorgänge ohne neue Daten seit 24 Stunden löschen. */
    public function cleanupExpired(?int $now = null): int
    {
        $before = ($now ?? time()) - self::EXPIRES_AFTER;
        $removed = 0;
        $files = array_merge(...array_map(fn (string $type): array => glob($this->directory() . '*.' . $type) ?: [], ['part', 'json', 'tmp']));
        foreach ($files as $file) {
            $id = pathinfo($file, PATHINFO_FILENAME);
            // Die Angaben ändern sich nach dem Start nicht; das Alter bestimmt die Datei mit den Daten.
            $reference = str_ends_with($file, '.json') && is_file($this->partFile($id)) ? $this->partFile($id) : $file;
            clearstatcache(true, $reference);
            if ((int) @filemtime($reference) < $before && @unlink($file)) {
                $removed++;
            }
        }
        // Sperrdateien allgemeiner Eigentümer: Jeder Gast hat eine eigene, sie würden sich sonst sammeln.
        foreach (glob($this->directory() . 'owner-*.lock') ?: [] as $file) {
            clearstatcache(true, $file);
            $handle = (int) @filemtime($file) < $before ? @fopen($file, 'c') : false;
            if ($handle !== false) {
                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    @unlink($file);
                }
                fclose($handle);
            }
        }

        return $removed;
    }

    /** Kennung einer Datei in der gespeicherten Schreibweise; '' gilt nie als dieselbe Datei. */
    public static function fingerprint(string $value): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', $value), 0, 80);
    }

    /** Verzeichnis im privaten Speicher, auch für Zwischendateien des Zuschnitts. */
    public function directory(): string
    {
        return $this->directory !== null
            ? rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR
            : PrivateStorageService::getInstance()->path(self::STORAGE_AREA);
    }

    /** @return array{user_id: int, name: string, size: int, target: string, purpose: string, fingerprint: string, owner?: string}|null */
    private function entry(int $userId, string $id, string $owner = ''): ?array
    {
        if (!self::isOwner($userId, $owner) || preg_match('/^[a-f0-9]{32}$/', $id) !== 1 || !is_file($this->partFile($id))) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($this->infoFile($id)), true);
        if (!is_array($data) || !hash_equals((string) ($data['owner'] ?? ''), $owner) || ($owner === '' && (int) ($data['user_id'] ?? 0) !== $userId)) {
            return null;
        }

        return [
            'user_id' => $owner !== '' ? 0 : $userId,
            'name' => (string) ($data['name'] ?? ''),
            'size' => (int) ($data['size'] ?? 0),
            'target' => (string) ($data['target'] ?? ''),
            'purpose' => (string) ($data['purpose'] ?? 'upload'),
            'fingerprint' => (string) ($data['fingerprint'] ?? ''),
        ] + ($owner !== '' ? ['owner' => $owner] : []);
    }

    /** @return array<string, array{user_id: int, name: string, size: int, target: string, purpose: string, fingerprint: string, owner?: string}> */
    private function openUploads(int $userId, string $owner = ''): array
    {
        $open = [];
        foreach (glob($this->directory() . '*.json') ?: [] as $file) {
            $id = pathinfo($file, PATHINFO_FILENAME);
            $entry = $this->entry($userId, $id, $owner);
            if ($entry !== null) {
                $open[$id] = $entry;
            }
        }

        return $open;
    }

    /**
     * Vorgänge ohne neue Daten seit 15 Minuten, der älteste zuerst.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    private function idleUploads(array $ids): array
    {
        $times = [];
        foreach ($ids as $id) {
            clearstatcache(true, $this->partFile($id));
            $time = (int) @filemtime($this->partFile($id));
            if ($time < time() - self::IDLE_AFTER) {
                $times[$id] = $time;
            }
        }
        asort($times);

        return array_map('strval', array_keys($times));
    }

    private function isIdle(string $id): bool
    {
        clearstatcache(true, $this->partFile($id));

        return (int) @filemtime($this->partFile($id)) < time() - self::IDLE_AFTER;
    }

    private function received(string $id): int
    {
        clearstatcache(true, $this->partFile($id));

        return (int) (@filesize($this->partFile($id)) ?: 0);
    }

    private function remove(string $id): void
    {
        @unlink($this->infoFile($id));
        @unlink($this->partFile($id));
    }

    /** @return resource|null */
    private function lock(int $userId, string $owner = '')
    {
        $file = $this->directory() . ($owner !== '' ? 'owner-' . hash('sha256', $owner) : 'user-' . $userId) . '.lock';
        $handle = @fopen($file, 'c');
        if ($handle === false) {
            return null;
        }
        flock($handle, LOCK_EX);
        if ($owner !== '') {
            @touch($file);
        }

        return $handle;
    }

    private static function isOwner(int $userId, string $owner): bool
    {
        return $owner !== '' ? preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $owner) === 1 : $userId > 0;
    }

    private function partFile(string $id): string
    {
        return $this->directory() . $id . '.part';
    }

    private function infoFile(string $id): string
    {
        return $this->directory() . $id . '.json';
    }

    private static function unknown(): WP_Error
    {
        return new WP_Error('chunk_unknown', 'Dieser Upload ist nicht mehr bekannt. Bitte starte ihn neu.');
    }
}
