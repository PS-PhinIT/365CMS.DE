<?php
declare(strict_types=1);

namespace CMS\Services\Media;

use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * GD-Bildverarbeitung für Uploads: WebP-Begleitdatei, Vorschaubilder, Skalieren auf Maximalmaße.
 *
 * GD verwirft beim Speichern alle Metadaten. Deshalb wird die EXIF-Ausrichtung von JPEG-Dateien nach dem Laden auf die
 * Pixel angewendet (`ImageOrientation`), Maße werden am ausgerichteten Bild gemessen.
 */
final class ImageProcessor
{
    /** libwebp schreibt höchstens 16383 px je Kante; `imagewebp()` meldet darüber trotzdem Erfolg und hinterlässt 0 Byte (TMP-AP06-4). */
    public const WEBP_MAX_DIMENSION = 16383;

    public static function fitsWebp(int $width, int $height): bool
    {
        return $width > 0 && $height > 0 && $width <= self::WEBP_MAX_DIMENSION && $height <= self::WEBP_MAX_DIMENSION;
    }

    public function convertToWebP(string $filePath, int $quality = 85): bool|WP_Error
    {
        if (!file_exists($filePath)) {
            return new WP_Error('file_not_found', 'Datei nicht gefunden');
        }

        if (!extension_loaded('gd')) {
            return new WP_Error('gd_missing', 'GD-Erweiterung ist nicht verfügbar');
        }

        $imageInfo = $this->getImageSize($filePath);
        if ($imageInfo === false) {
            return new WP_Error('invalid_image', 'Ungültige Bilddatei');
        }

        // NEW-AP06-PIXEL-WEBP: Pixelgrenze auch für vorhandene Dateien vor dem Dekodieren prüfen (Derivat-Job, Cron).
        $width = (int) ($imageInfo[0] ?? 0);
        $height = (int) ($imageInfo[1] ?? 0);
        if (!ImagePixelLimit::allows($width, $height)) {
            $this->discardEmptyWebp($filePath);
            return new WP_Error('image_too_large', 'Das Bild hat zu viele Pixel (Grenze: ' . number_format(ImagePixelLimit::maxPixels(), 0, ',', '.') . ').');
        }
        if (!self::fitsWebp($width, $height)) {
            $this->discardEmptyWebp($filePath);
            return new WP_Error('webp_dimensions_exceeded', 'WebP erlaubt höchstens ' . number_format(self::WEBP_MAX_DIMENSION, 0, ',', '.') . ' Pixel Kantenlänge.');
        }

        $mimeType = $imageInfo['mime'] ?? '';
        $source = match ($mimeType) {
            'image/jpeg' => $this->createImageFromJpeg($filePath),
            'image/png' => $this->createImageFromPng($filePath),
            'image/gif' => $this->createImageFromGif($filePath),
            'image/webp' => $this->createImageFromWebp($filePath),
            default => false,
        };

        if ($source === false) {
            return new WP_Error('image_load_failed', 'Bild konnte nicht geladen werden');
        }
        if ($mimeType === 'image/jpeg' && $source instanceof \GdImage) {
            $source = ImageOrientation::orient($source, $filePath);
        }

        $targetPath = preg_replace('/\.[^.]+$/', '.webp', $filePath);
        if ($targetPath === null || $targetPath === '') {
            unset($source);
            return new WP_Error('target_path_invalid', 'WebP-Zielpfad konnte nicht erzeugt werden');
        }

        imagepalettetotruecolor($source);
        imagealphablending($source, true);
        imagesavealpha($source, true);

        $success = $this->writeWebp($source, $targetPath, max(1, min($quality, 100)));
        unset($source);

        if (!$success) {
            if (is_file($targetPath) && (int) filesize($targetPath) === 0) {
                @unlink($targetPath);
            }

            return new WP_Error('webp_conversion_failed', 'WebP-Konvertierung fehlgeschlagen');
        }

        return true;
    }

    /**
     * Entfernt eine leere WebP-Begleitdatei älterer Versionen (TMP-AP06-4), wenn keine neue erzeugt werden kann.
     */
    private function discardEmptyWebp(string $filePath): void
    {
        $targetPath = preg_replace('/\.[^.]+$/', '.webp', $filePath);
        if (!is_string($targetPath) || $targetPath === '' || $targetPath === $filePath) {
            return;
        }
        clearstatcache(true, $targetPath);
        if (is_file($targetPath) && (int) filesize($targetPath) === 0) {
            @unlink($targetPath);
        }
    }

    /**
     * @param array<string, array{0:int,1:int}> $sizes
     * @return array<int, string>|WP_Error
     */
    public function generateThumbnails(string $filePath, array $sizes, int $quality = 85): array|WP_Error
    {
        if (!file_exists($filePath)) {
            return new WP_Error('file_not_found', 'Datei nicht gefunden');
        }

        if (!extension_loaded('gd')) {
            return new WP_Error('gd_missing', 'GD-Erweiterung ist nicht verfügbar');
        }

        $imageInfo = $this->getImageSize($filePath);
        if ($imageInfo === false) {
            return new WP_Error('invalid_image', 'Ungültige Bilddatei');
        }

        if (!ImagePixelLimit::allows((int) ($imageInfo[0] ?? 0), (int) ($imageInfo[1] ?? 0))) {
            return new WP_Error('image_too_large', 'Das Bild hat zu viele Pixel (Grenze: ' . number_format(ImagePixelLimit::maxPixels(), 0, ',', '.') . ').');
        }

        $mimeType = strtolower((string) ($imageInfo['mime'] ?? ''));
        $source = $this->createImageResource($filePath, $mimeType);

        if ($source === false) {
            return new WP_Error('image_load_failed', 'Bild konnte nicht geladen werden');
        }

        $generatedPaths = [];
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);

        foreach ($sizes as $name => $dimensions) {
            $maxWidth = max(1, (int) ($dimensions[0] ?? 0));
            $maxHeight = max(1, (int) ($dimensions[1] ?? 0));
            $thumbnailPath = $this->buildDerivativePath($filePath, (string) $name);

            $resized = $this->createResizedCanvas($source, $sourceWidth, $sourceHeight, $maxWidth, $maxHeight, $mimeType);
            if ($resized === false) {
                continue;
            }

            $saved = $this->writeImageResource($resized, $thumbnailPath, $mimeType, $quality);
            unset($resized);

            if ($saved) {
                $generatedPaths[] = $thumbnailPath;
            }
        }

        unset($source);

        return $generatedPaths;
    }

    public function resizeToFit(string $filePath, int $maxWidth, int $maxHeight, int $quality = 85): bool|WP_Error
    {
        if (!file_exists($filePath)) {
            return new WP_Error('file_not_found', 'Datei nicht gefunden');
        }

        if (!extension_loaded('gd')) {
            return new WP_Error('gd_missing', 'GD-Erweiterung ist nicht verfügbar');
        }

        $imageInfo = $this->getImageSize($filePath);
        if ($imageInfo === false) {
            return new WP_Error('invalid_image', 'Ungültige Bilddatei');
        }

        $sourceWidth = (int) ($imageInfo[0] ?? 0);
        $sourceHeight = (int) ($imageInfo[1] ?? 0);

        if ($sourceWidth <= 0 || $sourceHeight <= 0) {
            return new WP_Error('invalid_image_dimensions', 'Ungültige Bilddimensionen');
        }

        if (!ImagePixelLimit::allows($sourceWidth, $sourceHeight)) {
            return new WP_Error('image_too_large', 'Das Bild hat zu viele Pixel (Grenze: ' . number_format(ImagePixelLimit::maxPixels(), 0, ',', '.') . ').');
        }

        // Maximalmaße gelten für das aufrecht angezeigte Bild (EXIF-Ausrichtung 5–8 vertauscht Breite und Höhe).
        $mimeType = strtolower((string) ($imageInfo['mime'] ?? ''));
        $orientation = $mimeType === 'image/jpeg' ? ImageOrientation::read($filePath) : ImageOrientation::NORMAL;
        if (ImageOrientation::swapsDimensions($orientation)) {
            [$sourceWidth, $sourceHeight] = [$sourceHeight, $sourceWidth];
        }

        if ($sourceWidth <= $maxWidth && $sourceHeight <= $maxHeight) {
            return true;
        }

        $source = $this->createImageResource($filePath, $mimeType, $orientation);
        if ($source === false) {
            return new WP_Error('image_load_failed', 'Bild konnte nicht geladen werden');
        }

        $resized = $this->createResizedCanvas($source, imagesx($source), imagesy($source), $maxWidth, $maxHeight, $mimeType);
        unset($source);

        if ($resized === false) {
            return new WP_Error('image_resize_failed', 'Bild konnte nicht skaliert werden');
        }

        $saved = $this->writeImageResource($resized, $filePath, $mimeType, $quality);
        unset($resized);

        if (!$saved) {
            return new WP_Error('image_save_failed', 'Skaliertes Bild konnte nicht gespeichert werden');
        }

        return true;
    }

    /**
     * Ausschnitt eines Bildes in eine neue Datei schreiben (4.4.1). Format und Transparenz bleiben, die Ausrichtung ist angewendet.
     *
     * @param array{x: float, y: float, w: float, h: float} $area in Prozent
     * @return array{0: int, 1: int}|WP_Error Breite und Höhe des Ausschnitts
     */
    public function crop(string $filePath, string $targetPath, array $area, int $quality = 90): array|WP_Error
    {
        foreach (['x', 'y', 'w', 'h'] as $key) {
            if (!is_finite($area[$key]) || $area[$key] < 0 || $area[$key] > 100) {
                return new WP_Error('invalid_crop', 'Der Ausschnitt ist ungültig.');
            }
        }
        $info = extension_loaded('gd') ? $this->getImageSize($filePath) : false;
        if ($info === false) {
            return new WP_Error('invalid_image', 'Ungültige Bilddatei');
        }
        $mimeType = strtolower((string) ($info['mime'] ?? ''));
        $source = $this->createImageResource($filePath, $mimeType);
        if (!$source instanceof \GdImage) {
            return new WP_Error('image_load_failed', 'Bild konnte nicht geladen werden');
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $left = min($width - 1, (int) round($width * $area['x'] / 100));
        $top = min($height - 1, (int) round($height * $area['y'] / 100));
        $cropWidth = min($width - $left, (int) round($width * $area['w'] / 100));
        $cropHeight = min($height - $top, (int) round($height * $area['h'] / 100));
        if ($cropWidth < 10 || $cropHeight < 10) {
            return new WP_Error('crop_too_small', 'Der Ausschnitt ist zu klein (mindestens 10 × 10 Pixel).');
        }
        if ($cropWidth === $width && $cropHeight === $height) {
            return new WP_Error('crop_full', 'Der Ausschnitt umfasst das ganze Bild.');
        }

        imagepalettetotruecolor($source);
        $canvas = imagecreatetruecolor($cropWidth, $cropHeight);
        if ($canvas === false) {
            return new WP_Error('crop_failed', 'Der Zuschnitt konnte nicht erzeugt werden.');
        }
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 255, 255, 255, 127));
        imagecopy($canvas, $source, 0, 0, $left, $top, $cropWidth, $cropHeight);
        unset($source);

        return $this->writeImageResource($canvas, $targetPath, $mimeType, $quality)
            ? [$cropWidth, $cropHeight]
            : new WP_Error('image_save_failed', 'Der Zuschnitt konnte nicht gespeichert werden.');
    }

    /** Verkleinerte JPEG-Fassung ohne Metadaten als Zeichenkette, z. B. für Bildbeschreibungen; Transparenz wird weiß. */
    public function jpegPreview(string $filePath, int $maxEdge = 1024): string|WP_Error
    {
        $info = extension_loaded('gd') ? $this->getImageSize($filePath) : false;
        $source = $info !== false ? $this->createImageResource($filePath, strtolower((string) ($info['mime'] ?? ''))) : false;
        if (!$source instanceof \GdImage) {
            return new WP_Error('invalid_image', 'Das Bild konnte nicht gelesen werden.');
        }
        $canvas = $this->createResizedCanvas($source, imagesx($source), imagesy($source), $maxEdge, $maxEdge, 'image/jpeg');
        unset($source);
        if (!$canvas instanceof \GdImage) {
            return new WP_Error('resize_failed', 'Das Bild konnte nicht verkleinert werden.');
        }
        ob_start();
        $written = imagejpeg($canvas, null, 82);
        $jpeg = (string) ob_get_clean();

        return $written && $jpeg !== '' ? $jpeg : new WP_Error('image_save_failed', 'Das Bild konnte nicht verkleinert werden.');
    }

    private function getImageSize(string $filePath): array|false
    {
        return $this->runGdOperation(static fn() => getimagesize($filePath));
    }

    /**
     * Bild laden; JPEG wird gemäß EXIF-Ausrichtung gedreht/gespiegelt (`$orientation` null = aus der Datei lesen).
     *
     * @return \GdImage|false
     */
    private function createImageResource(string $filePath, string $mimeType, ?int $orientation = null)
    {
        if (!ImagePixelLimit::allowsFile($filePath)) {
            return false;
        }

        $image = match ($mimeType) {
            'image/jpeg' => $this->createImageFromJpeg($filePath),
            'image/png' => $this->createImageFromPng($filePath),
            'image/gif' => $this->createImageFromGif($filePath),
            'image/webp' => $this->createImageFromWebp($filePath),
            'image/bmp', 'image/x-bmp' => $this->createImageFromBmp($filePath),
            default => false,
        };
        if (!$image instanceof \GdImage) {
            return false;
        }

        return $mimeType === 'image/jpeg'
            ? ImageOrientation::apply($image, $orientation ?? ImageOrientation::read($filePath))
            : $image;
    }

    private function createImageFromJpeg(string $filePath)
    {
        return $this->runGdOperation(static fn() => imagecreatefromjpeg($filePath));
    }

    private function createImageFromPng(string $filePath)
    {
        return $this->runGdOperation(static fn() => imagecreatefrompng($filePath));
    }

    private function createImageFromGif(string $filePath)
    {
        return $this->runGdOperation(static fn() => imagecreatefromgif($filePath));
    }

    private function createImageFromWebp(string $filePath)
    {
        return $this->runGdOperation(static fn() => imagecreatefromwebp($filePath));
    }

    private function createImageFromBmp(string $filePath)
    {
        if (!function_exists('imagecreatefrombmp')) {
            return false;
        }

        return $this->runGdOperation(static fn() => imagecreatefrombmp($filePath));
    }

    private function writeWebp(mixed $source, string $targetPath, int $quality): bool
    {
        $written = $this->runGdOperation(static fn() => imagewebp($source, $targetPath, $quality)) === true;
        clearstatcache(true, $targetPath);

        return $written && is_file($targetPath) && (int) filesize($targetPath) > 0;
    }

    private function writeImageResource(mixed $image, string $targetPath, string $mimeType, int $quality): bool
    {
        return match ($mimeType) {
            'image/jpeg' => $this->runGdOperation(static fn() => imagejpeg($image, $targetPath, max(60, min($quality, 100)))) === true,
            'image/png' => $this->runGdOperation(static fn() => imagepng($image, $targetPath, max(0, min(9, (int) round((100 - max(1, min($quality, 100))) / 10))))) === true,
            'image/gif' => $this->runGdOperation(static fn() => imagegif($image, $targetPath)) === true,
            'image/webp' => self::fitsWebp(imagesx($image), imagesy($image)) && $this->writeWebp($image, $targetPath, max(1, min($quality, 100))),
            'image/bmp', 'image/x-bmp' => function_exists('imagebmp')
                ? $this->runGdOperation(static fn() => imagebmp($image, $targetPath)) === true
                : false,
            default => false,
        };
    }

    private function createResizedCanvas(mixed $source, int $sourceWidth, int $sourceHeight, int $maxWidth, int $maxHeight, string $mimeType)
    {
        if ($sourceWidth <= 0 || $sourceHeight <= 0 || $maxWidth <= 0 || $maxHeight <= 0) {
            return false;
        }

        $scale = min($maxWidth / $sourceWidth, $maxHeight / $sourceHeight, 1);
        $targetWidth = max(1, (int) round($sourceWidth * $scale));
        $targetHeight = max(1, (int) round($sourceHeight * $scale));

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        if ($canvas === false) {
            return false;
        }

        if ($mimeType === 'image/jpeg' || $mimeType === 'image/bmp' || $mimeType === 'image/x-bmp') {
            $background = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $background);
        } else {
            imagealphablending($canvas, false);
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
            imagefill($canvas, 0, 0, $transparent);
            imagesavealpha($canvas, true);
        }

        $resampled = $this->runGdOperation(static fn() => imagecopyresampled(
            $canvas,
            $source,
            0,
            0,
            0,
            0,
            $targetWidth,
            $targetHeight,
            $sourceWidth,
            $sourceHeight
        ));

        if ($resampled !== true) {
            unset($canvas);
            return false;
        }

        return $canvas;
    }

    private function buildDerivativePath(string $filePath, string $suffix): string
    {
        $directory = dirname($filePath);
        $filename = pathinfo($filePath, PATHINFO_FILENAME);
        $extension = pathinfo($filePath, PATHINFO_EXTENSION);

        return $directory . DIRECTORY_SEPARATOR . $filename . '-' . $suffix . ($extension !== '' ? '.' . $extension : '');
    }

    private function runGdOperation(callable $operation): mixed
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
