<?php
/**
 * Sitemap-Service auf Basis von melbahja/seo.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\VendorRegistry;
use Melbahja\Seo\Sitemap\IndexBuilder;
use Melbahja\Seo\Sitemap\LinksBuilder;
use Melbahja\Seo\Sitemap\NewsBuilder;
use Melbahja\Seo\Sitemap\OutputMode;

if (!defined('ABSPATH')) {
    exit;
}

VendorRegistry::instance()->loadPackage('melbahja-seo');

final class SitemapService
{
    /**
     * Audit 4.3.6 PERF-01: Höchstzahl URLs je Teil-Sitemap. `LinksBuilder` bricht danach mit „The maximum urls has been
     * exhausted“ ab; bisher scheiterte damit ab 25.001 Beiträgen (oder Bildern) das ganze Bundle. Größere Listen werden
     * jetzt in `posts-1.xml`, `posts-2.xml` … geteilt, alle im Index.
     */
    public const MAX_URLS_PER_FILE = 25000;

    /** Teil-Sitemaps, die geteilt werden dürfen (Basisname ohne `.xml`), in der Reihenfolge des Index. */
    public const SPLITTABLE_SECTIONS = ['pages', 'posts', 'en-pages', 'en-posts', 'plugins', 'images'];

    /** @var array<string, iterable<array<string, mixed>>> Abschnitte weiterer Sprachen (`fr-pages`, `fr-posts` …, 4.4.0) */
    private array $localizedSections = [];

    private string $baseUrl;
    private string $saveDir;
    private int $maxUrlsPerFile;

    /** @var iterable<array<string, mixed>> */
    private iterable $pages = [];

    /** @var iterable<array<string, mixed>> */
    private iterable $posts = [];

    /** @var iterable<array<string, mixed>> */
    private iterable $englishPages = [];

    /** @var iterable<array<string, mixed>> */
    private iterable $englishPosts = [];

    /** @var iterable<array<string, mixed>> */
    private iterable $images = [];

    /** @var iterable<array<string, mixed>> */
    private iterable $news = [];

    /** @var iterable<array<string, mixed>> */
    private iterable $plugins = [];

    /** @var list<string> Dateien des letzten generate() (Teil-Sitemaps in Index-Reihenfolge, zuletzt sitemap.xml). */
    private array $writtenFiles = [];

    private string $newsPublicationName = '365CMS';
    private string $newsLanguage = 'de';
    private OutputMode $outputMode;

    public function __construct(string $baseUrl, string $saveDir, int $maxUrlsPerFile = self::MAX_URLS_PER_FILE)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->saveDir = rtrim($saveDir, DIRECTORY_SEPARATOR);
        // Das Sitemap-Protokoll erlaubt höchstens 50.000 URLs je Datei.
        $this->maxUrlsPerFile = max(1, min(50000, $maxUrlsPerFile));
        $this->outputMode = $this->resolveOutputMode();
    }

    /**
     * Teilbare Abschnitte einschließlich der eingeschalteten weiteren Sprachen, in der Reihenfolge des Index.
     *
     * @param list<string>|null $locales ohne Angabe die eingeschalteten Sprachen
     * @return list<string>
     */
    public static function sections(?array $locales = null): array
    {
        $sections = [];
        foreach (self::SPLITTABLE_SECTIONS as $section) {
            $sections[] = $section;
            if ($section === 'en-posts') {
                foreach ($locales ?? LocaleRegistry::additional() as $locale) {
                    array_push($sections, $locale . '-pages', $locale . '-posts');
                }
            }
        }

        return $sections;
    }

    /** Alle möglichen Abschnitte, damit auch Dateien einer abgeschalteten Sprache zum Bundle zählen und verschwinden. */
    private static function knownSections(): array
    {
        return self::sections(array_values(array_diff(array_keys(LocaleRegistry::KNOWN), LocaleRegistry::COLUMN_LOCALES)));
    }

    /**
     * Ist $fileName eine Datei des Sitemap-Bundles (`sitemap.xml`, `news.xml`, `posts.xml`, `posts-2.xml` …)?
     */
    public static function isBundleFileName(string $fileName): bool
    {
        if ($fileName === 'sitemap.xml' || $fileName === 'news.xml') {
            return true;
        }

        $sections = implode('|', array_map(static fn(string $section): string => preg_quote($section, '/'), self::knownSections()));

        return preg_match('/^(?:' . $sections . ')(?:-[1-9][0-9]{0,4})?\.xml$/', $fileName) === 1;
    }

    /**
     * Dateien des Sitemap-Bundles in $dir (ohne Pfad), Index zuerst, Teil-Sitemaps in natürlicher Reihenfolge.
     *
     * @return list<string>
     */
    public static function listBundleFiles(string $dir): array
    {
        $dir = rtrim($dir, '/\\');
        $files = [];
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.xml') ?: [] as $path) {
            $name = basename($path);
            if (is_file($path) && self::isBundleFileName($name)) {
                $files[] = $name;
            }
        }

        $order = array_flip(array_merge(['sitemap'], self::knownSections(), ['news']));
        usort($files, static function (string $left, string $right) use ($order): int {
            $parse = static function (string $name) use ($order): array {
                $base = substr($name, 0, -4);
                $part = 0;
                if (!isset($order[$base]) && preg_match('/^(.+)-([0-9]+)$/', $base, $m) === 1) {
                    $base = $m[1];
                    $part = (int) $m[2];
                }

                return [$order[$base] ?? PHP_INT_MAX, $part];
            };

            return $parse($left) <=> $parse($right);
        });

        return $files;
    }

    /**
     * Dateien, die der letzte Aufruf von generate() geschrieben hat (ohne Pfad, sitemap.xml zuletzt).
     *
     * @return list<string>
     */
    public function getWrittenFiles(): array
    {
        return $this->writtenFiles;
    }

    /**
     * Registriert statische Seiten für `pages.xml`.
     *
     * @param iterable<string|array<string, mixed>> $urls
     */
    public function generatePages(iterable $urls): void
    {
        $this->pages = $this->normalizeItems(
            $urls,
            fn(string|array $item): array => $this->normalizePageItem($item)
        );
    }

    /**
     * Registriert Beiträge für `posts.xml`.
     *
     * @param iterable<array<string, mixed>> $posts
     */
    public function generatePosts(iterable $posts): void
    {
        $this->posts = $this->normalizeItems(
            $posts,
            fn(array $item): array => $this->normalizePostItem($item)
        );
    }

    /**
     * Registriert englische Seiten für `en-pages.xml`.
     *
     * @param iterable<string|array<string, mixed>> $urls
     */
    public function generateEnglishPages(iterable $urls): void
    {
        $this->englishPages = $this->normalizeItems(
            $urls,
            fn(string|array $item): array => $this->normalizePageItem($item)
        );
    }

    /**
     * Registriert englische Beiträge für `en-posts.xml`.
     *
     * @param iterable<array<string, mixed>> $posts
     */
    public function generateEnglishPosts(iterable $posts): void
    {
        $this->englishPosts = $this->normalizeItems(
            $posts,
            fn(array $item): array => $this->normalizePostItem($item)
        );
    }

    /**
     * Registriert Seiten und Beiträge einer weiteren Sprache für `<sprache>-pages.xml` und `<sprache>-posts.xml` (4.4.0).
     *
     * @param iterable<array<string, mixed>> $pages
     * @param iterable<array<string, mixed>> $posts
     */
    public function generateLocalized(string $locale, iterable $pages, iterable $posts): void
    {
        $this->localizedSections[$locale . '-pages'] = $this->normalizeItems($pages, fn(string|array $item): array => $this->normalizePageItem($item));
        $this->localizedSections[$locale . '-posts'] = $this->normalizeItems($posts, fn(array $item): array => $this->normalizePostItem($item));
    }

    /**
     * Registriert Bild-URLs für `images.xml`.
     *
     * @param iterable<array<string, mixed>> $items
     */
    public function generateImages(iterable $items): void
    {
        $this->images = $this->normalizeItems(
            $items,
            fn(array $item): array => $this->normalizeImageItem($item)
        );
    }

    /**
     * Registriert News-Artikel für `news.xml`.
     *
     * @param iterable<array<string, mixed>> $articles
     */
    public function generateNews(iterable $articles, string $pubName = '365CMS', string $lang = 'de'): void
    {
        $this->newsPublicationName = trim($pubName) !== '' ? trim($pubName) : '365CMS';
        $this->newsLanguage = trim($lang) !== '' ? trim($lang) : 'de';
        $this->news = $this->normalizeItems(
            $articles,
            fn(array $item): array => $this->normalizeNewsItem($item)
        );
    }

    /**
     * Registriert öffentliche Plugin-Seiten für `plugins.xml`.
     *
     * @param iterable<string|array<string, mixed>> $urls
     */
    public function generatePlugins(iterable $urls): void
    {
        $this->plugins = $this->normalizeItems(
            $urls,
            fn(string|array $item): array => $this->normalizePageItem($item)
        );
    }

    /**
     * Schreibt die registrierten Sitemap-Dateien und erzeugt automatisch `sitemap.xml`.
     *
     * Audit 4.3.6 PERF-01: Die Einträge werden als Strom gelesen (Generatoren der Aufrufer laden blockweise) und direkt in die
     * Teil-Sitemaps geschrieben. Je Abschnitt höchstens `maxUrlsPerFile` URLs je Datei; reicht eine Datei, heißt sie wie bisher
     * (`posts.xml`), sonst `posts-1.xml`, `posts-2.xml` … Der Index nennt genau die geschriebenen Dateien und ist nie leer.
     *
     * @throws \RuntimeException
     */
    public function generate(): void
    {
        $this->ensureSaveDirectory();
        $this->deleteExistingTargets();
        $this->writtenFiles = [];

        $sections = [
            'pages' => [$this->pages, false],
            'posts' => [$this->posts, false],
            'en-pages' => [$this->englishPages, false],
            'en-posts' => [$this->englishPosts, false],
            ...array_map(static fn (iterable $items): array => [$items, false], $this->localizedSections),
            'plugins' => [$this->plugins, false],
            'images' => [$this->images, true],
        ];

        $written = [];
        try {
            foreach ($sections as $section => [$items, $withImages]) {
                array_push($written, ...$this->writeSection($section, $items, $withImages));
            }

            $newsFile = $this->writeNews();
            if ($newsFile !== null) {
                $written[] = $newsFile;
            }

            if ($written === []) {
                // Ohne Inhalte wenigstens die Startseite, damit der Index nie leer ist.
                $written = $this->writeSection('pages', [$this->normalizePageItem('/')], false);
            }

            $index = new IndexBuilder(
                baseUrl: $this->baseUrl,
                filePath: $this->saveDir . DIRECTORY_SEPARATOR . 'sitemap.xml',
                maxUrls: 50000,
                options: ['indent' => ' ', 'date_format' => 'c'],
                mode: $this->outputMode,
            );
            foreach ($written as $file) {
                $index->addSitemap($file);
            }
            if ($index->render() !== true) {
                throw new \RuntimeException('Sitemap-Index konnte nicht geschrieben werden.');
            }
        } catch (\Throwable $e) {
            // Halbe Bundles nicht liegen lassen: deleteExistingTargets() hat das Ziel vorher geleert, alles hier ist neu.
            foreach (self::listBundleFiles($this->saveDir) as $file) {
                @unlink($this->saveDir . DIRECTORY_SEPARATOR . $file);
            }
            throw $e instanceof \RuntimeException ? $e : new \RuntimeException($e->getMessage(), 0, $e);
        }

        $written[] = 'sitemap.xml';
        foreach ($written as $file) {
            if (!is_file($this->saveDir . DIRECTORY_SEPARATOR . $file)) {
                throw new \RuntimeException('Erwartete Sitemap-Datei fehlt: ' . $file);
            }
        }

        $this->writtenFiles = $written;
    }

    /**
     * Schreibt einen Abschnitt in Teile zu höchstens `maxUrlsPerFile` URLs.
     *
     * @param iterable<array<string, mixed>> $items
     * @return list<string> geschriebene Dateinamen
     */
    private function writeSection(string $section, iterable $items, bool $withImages): array
    {
        $parts = [];
        $builder = null;
        $count = 0;

        foreach ($items as $item) {
            if ($builder === null || $count >= $this->maxUrlsPerFile) {
                if ($builder !== null) {
                    $this->renderPart($builder, $section, count($parts));
                }
                $parts[] = $section . '-' . (count($parts) + 1) . '.xml';
                $builder = $this->createLinksBuilder(end($parts), $withImages);
                $count = 0;
            }

            $builder->loc((string) $item['url']);
            $this->applyCommonMapOptions($builder, $item);
            if ($withImages) {
                $imageOptions = array_filter([
                    'title' => $item['title'] ?? null,
                    'caption' => $item['caption'] ?? null,
                    'license' => $item['license'] ?? null,
                    'geo_location' => $item['geo_location'] ?? null,
                ], static fn(mixed $value): bool => is_string($value) && trim($value) !== '');
                $builder->image((string) $item['image'], $imageOptions);
            }
            $count++;
        }

        if ($builder === null) {
            return [];
        }
        $this->renderPart($builder, $section, count($parts));

        if (count($parts) === 1) {
            // Ein Teil: bisheriger Name (posts.xml), Suchmaschinen kennen ihn.
            $single = $section . '.xml';
            if (!@rename($this->saveDir . DIRECTORY_SEPARATOR . $parts[0], $this->saveDir . DIRECTORY_SEPARATOR . $single)) {
                throw new \RuntimeException('Sitemap-Datei konnte nicht umbenannt werden: ' . $single);
            }

            return [$single];
        }

        return $parts;
    }

    private function createLinksBuilder(string $fileName, bool $withImages): LinksBuilder
    {
        return new LinksBuilder(
            baseUrl: $this->baseUrl,
            filePath: $this->saveDir . DIRECTORY_SEPARATOR . $fileName,
            maxUrls: $this->maxUrlsPerFile,
            mode: $this->outputMode,
            options: ['images' => $withImages, 'indent' => ' ', 'date_format' => 'c'],
        );
    }

    private function renderPart(LinksBuilder $builder, string $section, int $partNumber): void
    {
        if ($builder->render() !== true) {
            throw new \RuntimeException('Teil-Sitemap konnte nicht geschrieben werden: ' . $section . '-' . $partNumber . '.xml');
        }
    }

    /** News-Sitemap (Google News: höchstens 1.000 Artikel der letzten zwei Tage, daher eine Datei). */
    private function writeNews(): ?string
    {
        $builder = null;
        foreach ($this->news as $article) {
            if ($builder === null) {
                $builder = new NewsBuilder(
                    baseUrl: $this->baseUrl,
                    filePath: $this->saveDir . DIRECTORY_SEPARATOR . 'news.xml',
                    maxUrls: $this->maxUrlsPerFile,
                    mode: $this->outputMode,
                    options: ['indent' => ' ', 'date_format' => 'c'],
                );
                $builder->setPublication($this->newsPublicationName, $this->newsLanguage);
            }

            $builder->loc((string) $article['url']);
            $this->applyCommonMapOptions($builder, $article);
            $builder->news([
                'name' => $this->newsPublicationName,
                'language' => $this->newsLanguage,
                'publication_date' => (string) $article['publication_date'],
                'title' => (string) $article['title'],
            ]);
        }

        if ($builder === null) {
            return null;
        }
        if ($builder->render() !== true) {
            throw new \RuntimeException('Teil-Sitemap konnte nicht geschrieben werden: news.xml');
        }

        return 'news.xml';
    }

    /**
     * @param string|array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function normalizePageItem(string|array $item): array
    {
        if (is_string($item)) {
            $item = ['url' => $item];
        }

        return [
            'url' => $this->normalizeUrl((string) ($item['url'] ?? '')),
            'lastmod' => $this->normalizeDate($item['lastmod'] ?? $item['updated_at'] ?? date('c')),
            'priority' => $this->normalizePriority($item['priority'] ?? 0.8),
            'changefreq' => $this->normalizeChangeFreq((string) ($item['changefreq'] ?? 'weekly')),
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function normalizePostItem(array $item): array
    {
        return [
            'url' => $this->normalizeUrl((string) ($item['url'] ?? '')),
            'lastmod' => $this->normalizeDate($item['lastMod'] ?? $item['lastmod'] ?? $item['updated_at'] ?? date('c')),
            'priority' => $this->normalizePriority($item['priority'] ?? 0.8),
            'changefreq' => $this->normalizeChangeFreq((string) ($item['changefreq'] ?? 'weekly')),
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function normalizeImageItem(array $item): array
    {
        $url = $this->normalizeUrl((string) ($item['url'] ?? ''));
        $image = $this->normalizeUrl((string) ($item['image'] ?? $item['image_url'] ?? ''));

        if ($image === '') {
            throw new \RuntimeException('Für Image-Sitemaps ist `image` bzw. `image_url` erforderlich.');
        }

        return [
            'url' => $url,
            'image' => $image,
            'lastmod' => $this->normalizeDate($item['lastmod'] ?? $item['updated_at'] ?? date('c')),
            'priority' => $this->normalizePriority($item['priority'] ?? 0.7),
            'changefreq' => $this->normalizeChangeFreq((string) ($item['changefreq'] ?? 'monthly')),
            'title' => trim((string) ($item['title'] ?? '')),
            'caption' => trim((string) ($item['caption'] ?? '')),
            'license' => trim((string) ($item['license'] ?? '')),
            'geo_location' => trim((string) ($item['geo_location'] ?? '')),
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function normalizeNewsItem(array $item): array
    {
        $title = trim((string) ($item['title'] ?? ''));
        if ($title === '') {
            throw new \RuntimeException('Für News-Sitemaps ist `title` erforderlich.');
        }

        return [
            'url' => $this->normalizeUrl((string) ($item['url'] ?? '')),
            'title' => $title,
            'publication_date' => $this->normalizeDate($item['publication_date'] ?? $item['updated_at'] ?? date('c')),
            'lastmod' => $this->normalizeDate($item['lastmod'] ?? $item['updated_at'] ?? date('c')),
            'priority' => $this->normalizePriority($item['priority'] ?? 0.9),
            'changefreq' => $this->normalizeChangeFreq((string) ($item['changefreq'] ?? 'daily')),
        ];
    }

    /**
     * @param object $map
     * @param array<string, mixed> $item
     */
    private function applyCommonMapOptions(object $map, array $item): void
    {
        if (!empty($item['lastmod'])) {
            $map->lastMod((string) $item['lastmod']);
        }

        if (!empty($item['priority'])) {
            $map->priority((float) $item['priority']);
        }

        if (!empty($item['changefreq'])) {
            $map->changeFreq((string) $item['changefreq']);
        }
    }

    private function ensureSaveDirectory(): void
    {
        if (is_dir($this->saveDir)) {
            if (!is_writable($this->saveDir)) {
                throw new \RuntimeException('Sitemap-Zielverzeichnis ist nicht beschreibbar: ' . $this->saveDir);
            }
            return;
        }

        if (!mkdir($this->saveDir, 0755, true) && !is_dir($this->saveDir)) {
            throw new \RuntimeException('Sitemap-Zielverzeichnis konnte nicht erstellt werden: ' . $this->saveDir);
        }
    }

    private function deleteExistingTargets(): void
    {
        foreach (self::listBundleFiles($this->saveDir) as $file) {
            $path = $this->saveDir . DIRECTORY_SEPARATOR . $file;
            if (is_file($path) && !unlink($path)) {
                throw new \RuntimeException('Vorhandene Sitemap-Datei konnte nicht ersetzt werden: ' . $path);
            }
        }
    }

    private function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            throw new \RuntimeException('Sitemap-Einträge benötigen eine URL.');
        }

        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        if ($url === '/') {
            return $this->baseUrl . '/';
        }

        return $this->baseUrl . '/' . ltrim($url, '/');
    }

    private function normalizeDate(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_W3C);
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return date(DATE_W3C, (int) $value);
        }

        $stringValue = trim((string) $value);
        if ($stringValue === '') {
            return date(DATE_W3C);
        }

        if ($stringValue === '0000-00-00 00:00:00' || $stringValue === '0000-00-00') {
            return date(DATE_W3C);
        }

        $timestamp = strtotime($stringValue);
        if ($timestamp === false) {
            return date(DATE_W3C);
        }

        return date(DATE_W3C, $timestamp);
    }

    private function normalizePriority(mixed $value): float
    {
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }

        if ($value === '' || $value === null) {
            return 0.8;
        }

        $priority = (float) $value;
        if ($priority < 0.0) {
            return 0.0;
        }

        if ($priority > 1.0) {
            return 1.0;
        }

        return $priority;
    }

    private function normalizeChangeFreq(string $value): string
    {
        $allowed = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];
        $normalized = strtolower(trim($value));

        if (!in_array($normalized, $allowed, true)) {
            return 'weekly';
        }

        return $normalized;
    }

    /**
     * Normalisiert lazy (Audit 4.3.6 PERF-01): Generatoren der Aufrufer werden erst beim Schreiben gelesen, ungültige
     * Einträge übersprungen.
     *
     * @template TInput
     * @param iterable<TInput> $items
     * @param callable(TInput): array<string, mixed> $normalizer
     * @return \Generator<int, array<string, mixed>>
     */
    private function normalizeItems(iterable $items, callable $normalizer): \Generator
    {
        foreach ($items as $item) {
            try {
                $normalized = $normalizer($item);
            } catch (\Throwable) {
                continue;
            }

            yield $normalized;
        }
    }

    private function resolveOutputMode(): OutputMode
    {
        $tempDir = sys_get_temp_dir();

        if ($this->isDifferentWindowsVolume($tempDir, $this->saveDir)) {
            return OutputMode::FILE;
        }

        return OutputMode::TEMP;
    }

    private function isDifferentWindowsVolume(string $sourcePath, string $targetPath): bool
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            return false;
        }

        $sourceVolume = $this->extractWindowsVolume($sourcePath);
        $targetVolume = $this->extractWindowsVolume($targetPath);

        return $sourceVolume !== ''
            && $targetVolume !== ''
            && strcasecmp($sourceVolume, $targetVolume) !== 0;
    }

    private function extractWindowsVolume(string $path): string
    {
        if (preg_match('/^[A-Za-z]:/', $path, $matches) !== 1) {
            return '';
        }

        return strtoupper($matches[0]);
    }
}