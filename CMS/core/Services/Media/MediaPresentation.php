<?php
/**
 * Fokuspunkt und Fassungsnummer von Bildern der Mediathek (V50-16, V50-18, 4.4.1).
 *
 * Beide Angaben stehen bei den übrigen Dateiangaben (`config/media-meta.json`) und wandern deshalb mit Umbenennen,
 * Verschieben, Papierkorb und Export:
 * - `focus`: Stelle in Prozent, die beim Beschneiden durch das Theme sichtbar bleiben soll.
 * - `replaced_at`: Zeitpunkt der letzten Ersetzung. Die Adresse der Datei bleibt gleich, Browser hätten sonst bis zu 31 Tage
 *   das alte Bild. Die Ausgabe hängt deshalb `?v=<Zeit>` an.
 *
 * Gelesen wird je Anfrage nur ein kleiner Auszug aus dem Cache; er gilt, solange sich die Datei nicht ändert.
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

use CMS\CacheManager;
use CMS\Json;

if (!defined('ABSPATH')) {
    exit;
}

final class MediaPresentation
{
    public const META_FOCUS = 'focus';
    public const META_REPLACED = 'replaced_at';
    /** Länger als die längste Browser-Cache-Dauer (31 Tage); danach entfällt der Anhang. */
    private const VERSION_DAYS = 60;
    private const CACHE_KEY = 'media_presentation_v1';

    /** @var array<string, array{f?: string, v?: int}>|null */
    private static ?array $entries = null;

    /**
     * Fokuspunkt prüfen: zwei Zahlen von 0 bis 100. Die Mitte ist der Normalfall und wird nicht gespeichert.
     *
     * @return array{x: int, y: int}|array{}
     */
    public static function normalizeFocus(mixed $focus): array
    {
        if (!is_array($focus) || !is_numeric($focus['x'] ?? null) || !is_numeric($focus['y'] ?? null)) {
            return [];
        }
        $x = (int) round(max(0.0, min(100.0, (float) $focus['x'])));
        $y = (int) round(max(0.0, min(100.0, (float) $focus['y'])));

        return $x === 50 && $y === 50 ? [] : ['x' => $x, 'y' => $y];
    }

    /**
     * Fokuspunkt nach einem Zuschnitt: gleiche Bildstelle, neue Prozentwerte.
     *
     * @param array{x?: int, y?: int} $focus
     * @param array{x: float, y: float, w: float, h: float} $crop in Prozent
     * @return array{x: int, y: int}|array{}
     */
    public static function focusAfterCrop(array $focus, array $crop): array
    {
        if (!isset($focus['x'], $focus['y']) || $crop['w'] <= 0 || $crop['h'] <= 0) {
            return [];
        }

        return self::normalizeFocus([
            'x' => ($focus['x'] - $crop['x']) / $crop['w'] * 100,
            'y' => ($focus['y'] - $crop['y']) / $crop['h'] * 100,
        ]);
    }

    /**
     * Angaben zu einem Pfad unter `uploads/`; erzeugte Größen und Fassungen zählen für ihr Original.
     *
     * @return array{f?: string, v?: int}
     */
    public static function forPath(string $relativePath): array
    {
        $entries = self::entries();
        if ($entries === []) {
            return [];
        }
        // AVIF-Fassungen heißen wie die WebP-Fassungen und haben dieselben möglichen Originale.
        $asWebp = preg_replace('/\.avif$/i', '.webp', $relativePath);
        $candidates = MediaLicenseService::candidatePaths($relativePath);
        if (is_string($asWebp) && $asWebp !== $relativePath) {
            $candidates = array_merge($candidates, MediaLicenseService::candidatePaths($asWebp));
        }
        foreach ($candidates as $candidate) {
            if (isset($entries[$candidate])) {
                return $entries[$candidate];
            }
        }

        return [];
    }

    /** CSS-Wert für `object-position`, z. B. `30% 20%`; leer ohne Fokuspunkt. Auch für Themes. */
    public static function focusForUrl(string $url): string
    {
        if (self::entries() === []) {
            return '';
        }
        $path = MediaLicenseService::relativePathFromUrl($url, (string) UPLOAD_URL, (string) SITE_URL);

        return $path === '' ? '' : (string) (self::forPath($path)['f'] ?? '');
    }

    /** @return array<string, array{f?: string, v?: int}> */
    public static function entries(): array
    {
        if (self::$entries !== null) {
            return self::$entries;
        }
        $file = ABSPATH . 'config/media-meta.json';
        $stat = @stat($file);
        if ($stat === false) {
            return self::$entries = [];
        }
        // Die Datei wird atomar ersetzt: Die Inode ändert sich auch bei gleicher Größe in derselben Sekunde.
        $signature = $stat['mtime'] . '-' . $stat['size'] . '-' . $stat['ino'];
        try {
            $stored = CacheManager::instance()->get(self::CACHE_KEY);
            if (is_array($stored) && ($stored['signature'] ?? '') === $signature && is_array($stored['entries'] ?? null)) {
                return self::$entries = $stored['entries'];
            }
        } catch (\Throwable) {
        }

        self::$entries = self::extract((string) @file_get_contents($file), time());
        try {
            CacheManager::instance()->set(self::CACHE_KEY, ['signature' => $signature, 'entries' => self::$entries], 86400);
        } catch (\Throwable) {
        }

        return self::$entries;
    }

    /** @return array<string, array{f?: string, v?: int}> */
    public static function extract(string $json, int $now): array
    {
        if (!str_contains($json, '"' . self::META_FOCUS . '"') && !str_contains($json, '"' . self::META_REPLACED . '"')) {
            return [];
        }
        $entries = [];
        foreach ((array) (Json::decodeArray($json, [])['files'] ?? []) as $path => $meta) {
            if (!is_array($meta)) {
                continue;
            }
            $entry = [];
            $focus = self::normalizeFocus($meta[self::META_FOCUS] ?? null);
            if ($focus !== []) {
                $entry['f'] = $focus['x'] . '% ' . $focus['y'] . '%';
            }
            $replaced = (int) ($meta[self::META_REPLACED] ?? 0);
            if ($replaced > $now - self::VERSION_DAYS * 86400) {
                $entry['v'] = $replaced;
            }
            if ($entry !== []) {
                $entries[(string) $path] = $entry;
            }
        }

        return $entries;
    }

    public static function reset(): void
    {
        self::$entries = null;
    }
}
