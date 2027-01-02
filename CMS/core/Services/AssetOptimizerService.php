<?php
declare(strict_types=1);

namespace CMS\Services;


if (!defined('ABSPATH')) {
    exit;
}

final class AssetOptimizerService
{
    /** Stand des Verfahrens; ein neuer Wert erzeugt alle Dateien neu. */
    private const REVISION = '2';

    private static ?self $instance = null;
    private array $settingsCache = [];

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    public function getAssetUrl(string $absolutePath, string $publicUrl, string $type, string $fallbackVersion = ''): string
    {
        $type = strtolower($type);
        if (!in_array($type, ['css', 'js'], true) || !is_file($absolutePath) || !$this->isEnabled($type)) {
            return $this->appendVersion($publicUrl, $this->resolveVersion($absolutePath, $fallbackVersion));
        }

        $optimizedPath = $this->buildOptimizedPath($absolutePath, $type);
        $optimizedUrl = $this->buildOptimizedUrl($optimizedPath);
        if ($optimizedPath === '' || $optimizedUrl === '') {
            return $this->appendVersion($publicUrl, $this->resolveVersion($absolutePath, $fallbackVersion));
        }

        if (!is_file($optimizedPath) || (int)filemtime($optimizedPath) < (int)filemtime($absolutePath)) {
            if (\CMS\Http\ReadOnlyMode::active()) {
                return $this->appendVersion($publicUrl, $this->resolveVersion($absolutePath, $fallbackVersion));
            }
            $source = (string)file_get_contents($absolutePath);
            // ES-Module bleiben im Original: Ihre relativen import-Pfade stimmen nur neben der Quelldatei.
            if ($type === 'js' && preg_match('/^\s*(?:import\b(?!\s*\()|export\b)/m', $source) === 1) {
                return $this->appendVersion($publicUrl, $this->resolveVersion($absolutePath, $fallbackVersion));
            }
            $minified = $type === 'css'
                ? AdminAssetMinifier::minifyCss(self::rebaseCssUrls($source, $publicUrl))
                : AdminAssetMinifier::minifyJs($source);
            if (trim($minified) === '') {
                return $this->appendVersion($publicUrl, $this->resolveVersion($absolutePath, $fallbackVersion));
            }

            if (!is_dir(dirname($optimizedPath))) {
                mkdir(dirname($optimizedPath), 0775, true);
            }

            file_put_contents($optimizedPath, $minified, LOCK_EX);
        }

        return $this->appendVersion($optimizedUrl, $this->resolveVersion($optimizedPath, $fallbackVersion));
    }

    private function isEnabled(string $type): bool
    {
        $key = $type === 'css' ? 'perf_minify_css' : 'perf_minify_js';
        if (array_key_exists($key, $this->settingsCache)) {
            return $this->settingsCache[$key] === '1';
        }

        $value = (string) (OptionStore::getInstance()->get($key) ?? '0');

        $this->settingsCache[$key] = $value;
        return $value === '1';
    }

    private function buildOptimizedPath(string $absolutePath, string $type): string
    {
        $mtime = (string)((int)filemtime($absolutePath));
        $hash = substr(hash('sha256', $absolutePath . '|' . $mtime . '|' . self::REVISION), 0, 24);

        return rtrim((string)ABSPATH, '/\\') . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'optimized-assets' . DIRECTORY_SEPARATOR . $hash . '.min.' . $type;
    }

    private function buildOptimizedUrl(string $optimizedPath): string
    {
        $base = rtrim(str_replace('\\', '/', (string)ABSPATH), '/') . '/';
        $path = str_replace('\\', '/', $optimizedPath);
        if (!str_starts_with($path, $base)) {
            return '';
        }

        return rtrim((string)SITE_URL, '/') . '/' . ltrim(substr($path, strlen($base)), '/');
    }

    private function resolveVersion(string $path, string $fallback): string
    {
        $mtime = is_file($path) ? filemtime($path) : false;
        return $mtime !== false ? (string)$mtime : $fallback;
    }

    private function appendVersion(string $url, string $version): string
    {
        if ($version === '') {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . rawurlencode($version);
    }

    /**
     * Die minimierte Datei liegt in einem anderen Ordner: Relative Verweise bekommen den Pfad der Quelle, sonst fehlten Schriften
     * und Bilder. Nur vor dem Minimieren aufrufen (Kommentare stören nicht, sie fallen danach weg).
     */
    public static function rebaseCssUrls(string $css, string $publicUrl): string
    {
        $path = (string) (parse_url($publicUrl, PHP_URL_PATH) ?: '/');
        $base = rtrim(str_replace('\\', '/', dirname($path)), '/') . '/';
        $isRelative = static fn (string $target): bool => $target !== '' && preg_match('~^(?:[a-z][a-z0-9+.-]*:|/|#)~i', $target) !== 1;
        $css = preg_replace_callback(
            '~url\(\s*(["\']?)([^"\')]+)\1\s*\)~i',
            static fn (array $match): string => $isRelative(trim($match[2])) ? 'url(' . $match[1] . $base . trim($match[2]) . $match[1] . ')' : $match[0],
            $css
        ) ?? $css;

        return preg_replace_callback(
            '~(@import\s+)(["\'])([^"\']+)\2~i',
            static fn (array $match): string => $match[1] . $match[2] . ($isRelative($match[3]) ? $base : '') . $match[3] . $match[2],
            $css
        ) ?? $css;
    }
}
