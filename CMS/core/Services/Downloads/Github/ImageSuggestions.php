<?php
/**
 * Bilder aus dem verbundenen Repository als Vorschlag für Download-Bild und Screenshots (4.5.3, S454-11 bis S454-13).
 *
 * Vorschau und Übernahme laufen über den eigenen Server. Angenommen werden nur Pfade, die als Bild im gespeicherten Baum stehen. Die Vorschau
 * ist ein neu berechnetes kleines Bild; Kopien entstehen erst bei adopt(). Rechte prüft der Aufrufer (`manage_downloads`), adopt() zusätzlich
 * `media.upload`.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 *
 * @phpstan-import-type Source from SourceRepository
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\AuditLogger;
use CMS\Services\Downloads\DownloadImageService;
use CMS\Services\Media\ImagePixelLimit;
use CMS\Services\PrivateStorageService;

if (!defined('ABSPATH')) {
    exit;
}

final class ImageSuggestions
{
    /** Längste Seite der Vorschau */
    public const PREVIEW_PIXELS = 320;

    private readonly SourceService $service;

    public function __construct(?SourceService $service = null)
    {
        $this->service = $service ?? new SourceService();
    }

    /** Verbindung, aus der ein Download seine Bilder bekommen kann; null = nicht verbunden */
    public function sourceOf(int $downloadId): ?int
    {
        $sources = $this->service->repository();

        return $sources->isAvailable() ? $sources->itemByDownload($downloadId)['source_id'] ?? null : null;
    }

    /**
     * Vorschläge, zuerst die Bilder der README
     *
     * @return list<array{path: string, name: string, size: int}>
     * @throws SourceException|GithubException
     */
    public function find(int $downloadId): array
    {
        $ready = $this->open($downloadId);
        $images = [];
        $readme = $ready['tree']->readme($ready['folder']);
        if ($readme !== null) {
            try {
                $images = GithubText::images($ready['client']->readme($ready['source']['name'], $ready['commit'], $readme), $readme['path'], $ready['source']['name']);
            } catch (GithubException) {
                // Ohne README bleiben die Bilder aus dem Ordner.
            }
        }

        return array_map(static fn (array $entry): array => ['path' => $entry['path'], 'name' => $entry['name'], 'size' => $entry['size']], $ready['tree']->images($ready['folder'], $images));
    }

    /**
     * Kleines Vorschaubild, mit GD neu berechnet
     *
     * @return array{contents: string, mime: string}
     * @throws SourceException|GithubException
     */
    public function preview(int $downloadId, string $path): array
    {
        $ready = $this->open($downloadId);

        return $this->withFile($ready, $path, static function (string $file): array {
            $image = @imagecreatefromstring((string) file_get_contents($file));
            if (!$image instanceof \GdImage) {
                throw new GithubException('image_type');
            }
            $width = imagesx($image);
            $height = imagesy($image);
            $scale = min(1.0, self::PREVIEW_PIXELS / max($width, $height));
            $small = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
            imagealphablending($small, false);
            imagesavealpha($small, true);
            imagecopyresampled($small, $image, 0, 0, 0, 0, imagesx($small), imagesy($small), $width, $height);
            ob_start();
            imagepng($small);

            return ['contents' => (string) ob_get_clean(), 'mime' => 'image/png'];
        });
    }

    /**
     * Gewählte Bilder in die Medienverwaltung kopieren. Ein abgelehntes Bild hält die übrigen nicht auf.
     *
     * @param string $cover Pfad für das Download-Bild, leer = keines
     * @param list<string> $screenshots Pfade für Screenshots
     * @return array{added: int, errors: list<string>}
     * @throws SourceException|GithubException
     */
    public function adopt(int $downloadId, string $cover, array $screenshots, int $userId): array
    {
        if (!DownloadImageService::mayUpload()) {
            return ['added' => 0, 'errors' => [(string) __('downloads.images.error.no_upload_right')]];
        }
        $ready = $this->open($downloadId);
        // Vor jedem Kopieren: noch da, öffentlich und dasselbe Repository?
        $repository = $this->service->verify($ready['source'], $ready['client']);
        $ready['source']['name'] = $repository['name'];

        $wanted = array_map(static fn (string $path): array => [$path, DownloadImageService::SCREENSHOT], array_slice(array_values(array_unique($screenshots)), 0, GithubTree::MAX_IMAGES));
        if ($cover !== '') {
            array_unshift($wanted, [$cover, DownloadImageService::COVER]);
        }
        $added = 0;
        $errors = [];
        foreach ($wanted as [$path, $target]) {
            try {
                $url = GithubAddress::fileUrl($ready['source']['name'], $ready['source']['branch'], $path);
                $result = $this->withFile($ready, $path, static fn (string $file): array => DownloadImageService::getInstance()->adoptLocalFile($downloadId, $file, basename($path), $target, [], $userId, $url));
                if ($result['success']) {
                    $added++;
                } else {
                    $errors[] = basename($path) . ': ' . ($result['error'] ?? '');
                }
            } catch (GithubException $e) {
                $errors[] = basename($path) . ': ' . $e->getMessage();
            }
        }
        if ($added > 0) {
            AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'downloads.source.images', 'Bilder aus GitHub übernommen', 'download', $downloadId, ['count' => $added, 'repository' => $ready['source']['name'], 'user_id' => $userId]);
        }

        return ['added' => $added, 'errors' => $errors];
    }

    /**
     * @return array{source: Source, client: GithubClient, tree: GithubTree, commit: string, folder: string}
     * @throws SourceException|GithubException
     */
    private function open(int $downloadId): array
    {
        $item = $this->service->repository()->isAvailable() ? $this->service->repository()->itemByDownload($downloadId) : null;
        if ($item === null || $item['source_id'] === null) {
            throw new SourceException('not_found');
        }
        $source = $this->service->find($item['source_id']);
        $client = $this->service->open();
        ['tree' => $tree, 'commit' => $commit] = $this->service->content($source, $client);
        $folder = match ($item['kind']) {
            GithubTree::FOLDER => $item['path'],
            GithubTree::FILE => str_contains($item['path'], '/') ? dirname($item['path']) : '',
            default => '',
        };
        if (!$tree->hasFolder($folder)) {
            throw new SourceException('target_missing');
        }

        return ['source' => $source, 'client' => $client, 'tree' => $tree, 'commit' => $commit['commit_sha'], 'folder' => $folder];
    }

    /**
     * Bild laden, prüfen und als Datei im privaten Ordner bereitstellen
     *
     * @template T
     * @param array{source: Source, client: GithubClient, tree: GithubTree, commit: string, folder: string} $ready
     * @param \Closure(string): T $work
     * @return T
     * @throws GithubException
     */
    private function withFile(array $ready, string $path, \Closure $work): mixed
    {
        $entry = $ready['tree']->entry($path);
        if ($entry === null || $entry['kind'] !== GithubTree::FILE || !GithubTree::isImage($entry['name'])) {
            throw new GithubException('file_missing');
        }
        if ($entry['size'] > GithubTree::MAX_IMAGE_BYTES) {
            throw new GithubException('file_too_large');
        }
        $image = $ready['client']->image($ready['source']['name'], $ready['commit'], $entry);
        $file = PrivateStorageService::getInstance()->path('exchange') . 'github-' . bin2hex(random_bytes(16)) . '.tmp';
        try {
            if (@file_put_contents($file, $image['contents']) !== strlen($image['contents'])) {
                throw new GithubException('file_missing');
            }
            // Ohne lesbare Maße gäbe es keine Grenze beim Laden.
            [$width, $height] = @getimagesize($file) ?: [0, 0];
            if ($width < 1 || $height < 1) {
                throw new GithubException('image_type');
            }
            if (!ImagePixelLimit::allows($width, $height)) {
                throw new GithubException('image_pixels');
            }

            return $work($file);
        } finally {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
