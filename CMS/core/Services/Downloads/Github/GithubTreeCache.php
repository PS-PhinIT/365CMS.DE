<?php
/**
 * Zwischenspeicher der Bäume (4.5.3): `private/download-sources/<Verbindung>.json.gz` mit Pfad, Art, Größe und Prüfsumme.
 *
 * Er gehört nicht ins Backup, verschwindet mit der Verbindung und nach 30 Tagen ohne Nutzung. Fehlt er, ist er beschädigt oder gehört er
 * zu einem anderen Stand, liefert load() null, und der Abgleich lädt neu.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Services\PrivateStorageService;

if (!defined('ABSPATH')) {
    exit;
}

final class GithubTreeCache
{
    public const AREA = 'download-sources';
    public const MAX_DAYS = 30;
    private const VERSION = 1;
    private const MAX_BYTES = 67108864;

    private readonly string $directory;

    /** @param string|null $directory eigener Ort (Tests), null = privater Speicher */
    public function __construct(?string $directory = null)
    {
        $this->directory = $directory !== null ? rtrim($directory, '/\\') . DIRECTORY_SEPARATOR : PrivateStorageService::getInstance()->path(self::AREA);
    }

    /** @param int $repoId Kennung des Repositorys; ein fremder Baum gilt nie */
    public function save(int $sourceId, int $repoId, GithubTree $tree): bool
    {
        $entries = [];
        foreach ($tree->raw() as $path => $entry) {
            $entries[] = [(string) $path, ...$entry];
        }
        $json = json_encode(['version' => self::VERSION, 'repo_id' => $repoId, 'tree_sha' => $tree->treeSha, 'sub_path' => $tree->subPath, 'root_sha' => $tree->rootSha, 'entries' => $entries], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $packed = is_string($json) ? gzencode($json, 6) : false;
        if ($packed === false) {
            return false;
        }
        $temp = $this->directory . $sourceId . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, $packed) !== strlen($packed) || !@chmod($temp, 0640) || !@rename($temp, $this->file($sourceId))) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    /**
     * @param string|null $treeSha erwarteter Stand, null = letzter gespeicherter (nur zum Ansehen)
     * @param string|null $subPath erwarteter Unterordner, null = beliebig
     */
    public function load(int $sourceId, int $repoId, ?string $treeSha = null, ?string $subPath = null): ?GithubTree
    {
        $file = $this->file($sourceId);
        $json = is_file($file) ? @gzdecode((string) @file_get_contents($file), self::MAX_BYTES) : false;
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || ($data['version'] ?? 0) !== self::VERSION || ($data['repo_id'] ?? 0) !== $repoId
            || !is_string($data['tree_sha'] ?? null) || !is_string($data['root_sha'] ?? null) || !is_string($data['sub_path'] ?? null) || !is_array($data['entries'] ?? null)
            || ($treeSha !== null && $data['tree_sha'] !== $treeSha) || ($subPath !== null && $data['sub_path'] !== $subPath)
        ) {
            return null;
        }
        $entries = [];
        foreach ($data['entries'] as $entry) {
            if (!is_array($entry) || count($entry) !== 4 || !is_string($entry[0]) || !GithubAddress::isPath($entry[0]) || !GithubTree::isKind($entry[1]) || !is_int($entry[2]) || !GithubClient::isSha($entry[3])) {
                return null;
            }
            $entries[$entry[0]] = [$entry[1], $entry[2], $entry[3]];
        }
        @touch($file);

        return new GithubTree($data['tree_sha'], $data['sub_path'], $data['root_sha'], $entries);
    }

    public function delete(int $sourceId): void
    {
        $file = $this->file($sourceId);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Entfernt Bäume, die länger als `$days` niemand gelesen hat, und Reste abgebrochener Schreibvorgänge.
     *
     * @return int Zahl der entfernten Bäume
     */
    public function prune(int $days = self::MAX_DAYS, ?int $now = null): int
    {
        $now ??= time();
        $removed = 0;
        foreach (scandir($this->directory) ?: [] as $name) {
            $file = $this->directory . $name;
            $tree = preg_match('/^\d+\.json\.gz\z/', $name) === 1;
            if (!is_file($file) || (!$tree && !str_ends_with($name, '.tmp')) || (int) @filemtime($file) >= $now - ($tree ? $days * 86400 : 3600)) {
                continue;
            }
            $removed += @unlink($file) && $tree ? 1 : 0;
        }

        return $removed;
    }

    private function file(int $sourceId): string
    {
        if ($sourceId < 1) {
            throw new \InvalidArgumentException('Ungültige Verbindung.');
        }

        return $this->directory . $sourceId . '.json.gz';
    }
}
