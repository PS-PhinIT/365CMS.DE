<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\SEO\SeoSitemapService;
use CMS\Services\SEOService;

if (!defined('ABSPATH')) {
    exit;
}

/** `sitemap:regenerate` (4.3.0): Sitemap-Bundle neu schreiben wie *SEO → Sitemap & robots.txt → Neu generieren*. */
final class SitemapRegenerateCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Sitemap-Dateien neu erzeugen';
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditCategory(): string
    {
        return 'setting';
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $seo = SEOService::getInstance();
        if ($seo->saveSitemapBundle()) {
            // Audit 4.3.6 PERF-01: bei nicht beschreibbarem Web-Root unter cache/sitemap-bundle.
            $files = self::writtenFiles(SeoSitemapService::savedBundleDirectory() ?? ABSPATH);

            return RunResult::ok('Sitemap neu erzeugt (' . count($files) . ' Dateien).', ['files' => $files]);
        }
        $reason = trim((string) $seo->getLastSitemapError());

        return RunResult::failure(RunResult::ERROR, 'sitemap_failed', 'Die Sitemap ließ sich nicht schreiben (Schreibrechte und Zielverzeichnis prüfen)' . ($reason !== '' ? ': ' . mb_substr($reason, 0, 240) : '.'));
    }

    /**
     * Dateinamen und Größen des Bundles in $webRoot (Web-Root oder cache/sitemap-bundle), ohne Pfad.
     *
     * @return list<array{file: string, size_bytes: int}>
     */
    public static function writtenFiles(string $webRoot): array
    {
        $files = [];
        // Audit 4.3.6 PERF-01: einschließlich nummerierter Teile (posts-1.xml, posts-2.xml …).
        foreach (SeoSitemapService::bundleFiles($webRoot) as $file) {
            $path = rtrim($webRoot, '/\\') . DIRECTORY_SEPARATOR . $file;
            if (is_file($path)) {
                $files[] = ['file' => $file, 'size_bytes' => (int) filesize($path)];
            }
        }

        return $files;
    }
}
