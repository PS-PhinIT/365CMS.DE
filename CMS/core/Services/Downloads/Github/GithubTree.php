<?php
/**
 * Vollständiger Inhalt eines Repositorys oder Unterordners zu einem Stand (4.5.3). Einen unvollständigen Baum gibt es nicht: Der Abruf
 * endet dann mit `tree_incomplete` (GithubClient::tree()).
 *
 * @package CMSv2\Core\Services\Downloads\Github
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

if (!defined('ABSPATH')) {
    exit;
}

final class GithubTree
{
    public const FOLDER = 'folder';
    public const FILE = 'file';
    /** Sichtbar, aber nicht wählbar */
    public const LINK = 'link';
    public const SUBMODULE = 'submodule';
    private const KINDS = [self::FOLDER, self::FILE, self::LINK, self::SUBMODULE];

    public const MAX_IMAGES = 12;
    public const MAX_IMAGE_BYTES = 10485760;
    /** Kleinere Dateien sind Symbole oder Zeigerdateien von Git LFS. */
    private const MIN_IMAGE_BYTES = 512;
    private const IMAGE = '/\.(?:png|jpe?g|webp|gif|avif)\z/i';
    private const READMES = ['readme.md', 'readme.markdown', 'readme.mdown', 'readme.txt', 'readme'];

    /**
     * @param string $treeSha Baum des Commits
     * @param string $subPath gelesener Unterordner, leer = ganzes Repository
     * @param string $rootSha Prüfsumme des Unterordners; ohne Unterordner gleich `$treeSha`
     * @param array<int|string, array{0: string, 1: int, 2: string}> $entries Pfad ab der Wurzel des Repositorys => Art, Größe, Prüfsumme
     */
    public function __construct(
        public readonly string $treeSha,
        public readonly string $subPath,
        public readonly string $rootSha,
        private readonly array $entries
    ) {
    }

    /** Ein Eintrag aus der Antwort von GitHub oder aus dem Zwischenspeicher, null = unbrauchbar */
    public static function kind(string $mode, string $type): ?string
    {
        return match (true) {
            $type === 'tree' => self::FOLDER,
            $type === 'commit' => self::SUBMODULE,
            $type === 'blob' && $mode === '120000' => self::LINK,
            $type === 'blob' => self::FILE,
            default => null,
        };
    }

    /** Bild nach der Endung, ohne SVG. Den Inhalt prüft GithubClient::image(). */
    public static function isImage(string $name): bool
    {
        return preg_match(self::IMAGE, $name) === 1;
    }

    public static function isKind(mixed $kind): bool
    {
        return in_array($kind, self::KINDS, true);
    }

    /** @return array<int|string, array{0: string, 1: int, 2: string}> */
    public function raw(): array
    {
        return $this->entries;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /** @return array{path: string, name: string, kind: string, size: int, sha: string}|null */
    public function entry(string $path): ?array
    {
        return isset($this->entries[$path]) ? self::describe($path, $this->entries[$path]) : null;
    }

    /** Ist der Ordner im gelesenen Teil? Der gelesene Unterordner selbst zählt dazu. */
    public function hasFolder(string $path): bool
    {
        return $path === $this->subPath || ($this->entries[$path][0] ?? '') === self::FOLDER;
    }

    /**
     * Inhalt eines Ordners, Ordner zuerst, dann nach Namen.
     *
     * @return list<array{path: string, name: string, kind: string, size: int, sha: string}>
     */
    public function children(string $folder): array
    {
        $prefix = $folder === '' ? '' : $folder . '/';
        $found = [];
        foreach ($this->entries as $path => $entry) {
            $path = (string) $path;
            if (str_starts_with($path, $prefix) && !str_contains(substr($path, strlen($prefix)), '/')) {
                $found[] = self::describe($path, $entry);
            }
        }
        usort($found, static fn (array $a, array $b): int => ($a['kind'] !== self::FOLDER) <=> ($b['kind'] !== self::FOLDER) ?: strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['name'], $b['name']));

        return $found;
    }

    /**
     * README direkt im Ordner
     *
     * @return array{path: string, name: string, kind: string, size: int, sha: string}|null
     */
    public function readme(string $folder): ?array
    {
        $found = [];
        foreach ($this->children($folder) as $entry) {
            $rank = array_search(strtolower($entry['name']), self::READMES, true);
            if ($entry['kind'] === self::FILE && $rank !== false) {
                $found[$rank] ??= $entry;
            }
        }
        ksort($found);

        return $found === [] ? null : reset($found);
    }

    /**
     * Vorschläge für Bilder: erst die aus der README, dann die aus dem Ordner, je näher, desto früher.
     *
     * @param list<string> $fromReadme Pfade aus GithubText::images()
     * @return list<array{path: string, name: string, kind: string, size: int, sha: string}>
     */
    public function images(string $folder, array $fromReadme = [], int $max = self::MAX_IMAGES): array
    {
        $paths = array_fill_keys($fromReadme, true);
        $prefix = $folder === '' ? '' : $folder . '/';
        $inside = [];
        foreach ($this->entries as $path => $entry) {
            $path = (string) $path;
            if ($entry[0] === self::FILE && str_starts_with($path, $prefix) && self::isImage($path)) {
                $inside[$path] = substr_count($path, '/');
            }
        }
        uksort($inside, static fn (int|string $a, int|string $b): int => $inside[$a] <=> $inside[$b] ?: strnatcasecmp((string) $a, (string) $b));
        $images = [];
        $seen = [];
        foreach ($paths + $inside as $path => $unused) {
            $entry = $this->entry((string) $path);
            if ($entry === null || $entry['kind'] !== self::FILE || !self::isImage($entry['name'])
                || $entry['size'] < self::MIN_IMAGE_BYTES || $entry['size'] > self::MAX_IMAGE_BYTES || isset($seen[$entry['sha']])
            ) {
                continue;
            }
            $seen[$entry['sha']] = true;
            $images[] = $entry;
            if (count($images) >= $max) {
                break;
            }
        }

        return $images;
    }

    /**
     * @param array{0: string, 1: int, 2: string} $entry
     * @return array{path: string, name: string, kind: string, size: int, sha: string}
     */
    private static function describe(string $path, array $entry): array
    {
        $slash = strrpos($path, '/');

        return ['path' => $path, 'name' => $slash === false ? $path : substr($path, $slash + 1), 'kind' => $entry[0], 'size' => $entry[1], 'sha' => $entry[2]];
    }
}
