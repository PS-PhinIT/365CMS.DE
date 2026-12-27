<?php
/**
 * PDF Service – Dompdf-basierte PDF-Generierung
 *
 * Erstellt PDF-Dokumente aus HTML-Content. Nutzt den bundled
 * Dompdf-Vendor unter CMS/assets/dompdf/ und ist damit
 * unabhängig vom ASSETS/-Verzeichnis (Shared-Hosting-kompatibel).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\VendorRegistry;

if (!defined('ABSPATH')) {
    exit;
}

final class PdfService
{
    private static ?self $instance = null;

    /** Dompdf-Autoloader geladen? */
    private bool $loaded = false;

    /** Audit 4.2.0 (AP-12.6): gleichzeitige PDF-Erzeugungen je Installation (acquireRenderSlot()). */
    public const RENDER_SLOTS = 2;

    /**
     * AP-12 TMP-AP12-14: größter Inhalt (HTML in Byte) für die öffentliche PDF-Ansicht. Dompdf wächst stärker als linear
     * (gemessen 13.12.2026: 140 KB 1,4 s und 54 MB, 300 KB 3,8 s und 86 MB, 600 KB 9,4 s und 150 MB, 1,2 MB 31 s und 284 MB);
     * ohne Grenze hielt ein sehr langer Beitrag einen der beiden Plätze eine halbe Minute und lief in memory_limit.
     */
    public const MAX_PUBLIC_HTML_BYTES = 307200;

    /** AP-12 TMP-AP12-14: Lebensdauer und Höchstzahl erzeugter PDFs unter `cache/pdf/` (cachedPublicPdf()). */
    public const CACHE_TTL = 86400;
    public const CACHE_MAX_FILES = 200;

    /** Standard-Papierformat */
    private string $paperSize = 'A4';

    /** Standard-Orientierung */
    private string $orientation = 'portrait';

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->loadDompdf();
    }

    /**
     * Prüft ob Dompdf verfügbar ist.
     */
    public function isAvailable(): bool
    {
        return $this->loaded && class_exists(\Dompdf\Dompdf::class);
    }

    /**
     * Erzeugt ein PDF aus einem HTML-String und sendet es als Download.
     *
     * @param string $html     Vollständiges HTML (inkl. DOCTYPE)
     * @param string $filename Dateiname für den Download (z. B. "rechnung.pdf")
     * @param bool   $inline   true = im Browser anzeigen, false = Download erzwingen
     */
    public function streamFromHtml(string $html, string $filename = 'document.pdf', bool $inline = false): void
    {
        if (!$this->isAvailable()) {
            throw new \RuntimeException('Dompdf ist nicht verfügbar.');
        }

        $html = $this->localizeSameOriginImages($this->sanitizeHtml($html));

        $dompdf = $this->createInstance();
        $dompdf->loadHtml($html);
        $dompdf->setPaper($this->paperSize, $this->orientation);
        $dompdf->render();

        $disposition = $inline ? 'inline' : 'attachment';
        $dompdf->stream($filename, ['Attachment' => !$inline]);
    }

    /**
     * Audit 4.2.0 (AP-12.6): Platz für eine PDF-Erzeugung. Dompdf braucht für einen langen Beitrag (rund 140 KB Inhalt mit
     * Tabelle) etwa 2 s Rechenzeit und 120 MB Speicher; die öffentliche PDF-Ansicht (`?pdf=1`) kann jeder Besucher beliebig oft
     * parallel anstoßen. Höchstens RENDER_SLOTS Erzeugungen laufen gleichzeitig (Dateisperren unter `cache/`, gelten für alle
     * PHP-Prozesse der Installation).
     *
     * @return resource|true|null Sperre zum Freigeben, true ohne nutzbares `cache/` (keine Begrenzung möglich), null wenn alle
     *                            Plätze belegt sind
     */
    public function acquireRenderSlot(): mixed
    {
        $dir = defined('ABSPATH') ? ABSPATH . 'cache/' : '';
        $opened = false;
        for ($slot = 0; $slot < self::RENDER_SLOTS; $slot++) {
            $handle = $dir !== '' ? @fopen($dir . 'pdf-render-' . $slot . '.lock', 'c') : false;
            if ($handle === false) {
                continue;
            }
            $opened = true;
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            fclose($handle);
        }

        return $opened ? null : true;
    }

    /** @param resource|true|null $slot Rückgabe von acquireRenderSlot() */
    public function releaseRenderSlot(mixed $slot): void
    {
        if (is_resource($slot)) {
            flock($slot, LOCK_UN);
            fclose($slot);
        }
    }

    /**
     * AP-12 TMP-AP12-14: Schlüssel eines erzeugten PDFs aus Titel, Inhalt und Stand dieser Datei (Vorlage, CSS). Eine Änderung
     * am Beitrag ergibt einen neuen Schlüssel; der alte Eintrag läuft nach CACHE_TTL ab.
     */
    public function publicCacheKey(string $title, string $htmlContent): string
    {
        return hash('sha256', $title . "\0" . $htmlContent . "\0" . (string) @filemtime(__FILE__) . "\0" . $this->paperSize . $this->orientation);
    }

    /** Erzeugtes PDF zum Schlüssel, wenn vorhanden und jünger als CACHE_TTL; sonst null. */
    public function cachedPublicPdf(string $key): ?string
    {
        $file = $this->cacheDir() . $key . '.pdf';
        if (!preg_match('/^[a-f0-9]{64}$/', $key) || !is_file($file) || (int) @filemtime($file) < time() - self::CACHE_TTL) {
            return null;
        }
        $pdf = @file_get_contents($file);

        return is_string($pdf) && str_starts_with($pdf, '%PDF-') ? $pdf : null;
    }

    /**
     * Legt ein erzeugtes PDF ab (atomar über eine temporäre Datei) und hält den Ordner bei CACHE_MAX_FILES Dateien: abgelaufene
     * und die ältesten darüber hinaus werden gelöscht.
     */
    public function storePublicPdf(string $key, string $pdf): void
    {
        $dir = $this->cacheDir();
        if (!preg_match('/^[a-f0-9]{64}$/', $key) || $pdf === '' || (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir))) {
            return;
        }
        $tmp = $dir . $key . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $pdf, LOCK_EX) === false || !@rename($tmp, $dir . $key . '.pdf')) {
            @unlink($tmp);

            return;
        }
        $files = glob($dir . '*.pdf') ?: [];
        $ages = [];
        foreach ($files as $file) {
            $ages[$file] = (int) @filemtime($file);
        }
        asort($ages);
        $excess = count($ages) - self::CACHE_MAX_FILES;
        foreach ($ages as $file => $mtime) {
            if ($excess > 0 || $mtime < time() - self::CACHE_TTL) {
                @unlink($file);
                $excess--;
            }
        }
    }

    /** Sendet ein fertiges PDF als Download (gleiche Kopfzeilen für erzeugte und zwischengespeicherte PDFs). */
    public function sendPdf(string $pdf, string $filename): void
    {
        $filename = preg_replace('/[^a-zA-Z0-9_.\-]/', '_', $filename) ?? 'document.pdf';
        if (!headers_sent()) {
            header('Content-Type: application/pdf');
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($pdf));
        }
        echo $pdf;
    }

    private function cacheDir(): string
    {
        return (defined('ABSPATH') ? ABSPATH : sys_get_temp_dir() . '/') . 'cache/pdf/';
    }

    /**
     * Erzeugt ein PDF aus HTML und gibt den Binär-String zurück.
     *
     * @param string $html Vollständiges HTML (inkl. DOCTYPE)
     * @return string PDF-Binärdaten
     */
    public function generateFromHtml(string $html): string
    {
        if (!$this->isAvailable()) {
            throw new \RuntimeException('Dompdf ist nicht verfügbar.');
        }

        $html = $this->localizeSameOriginImages($this->sanitizeHtml($html));

        $dompdf = $this->createInstance();
        $dompdf->loadHtml($html);
        $dompdf->setPaper($this->paperSize, $this->orientation);
        $dompdf->render();

        return $dompdf->output() ?: '';
    }

    /**
     * Erzeugt ein PDF und speichert es als Datei.
     *
     * @param string $html     HTML-Inhalt
     * @param string $filePath Absoluter Zielpfad
     * @return bool Erfolg
     */
    public function saveFromHtml(string $html, string $filePath): bool
    {
        $pdf = $this->generateFromHtml($html);

        $dir = dirname($filePath);
        if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
            return false;
        }

        return file_put_contents($filePath, $pdf) !== false;
    }

    /**
     * Setzt ein einfaches HTML-Template mit CSS zusammen.
     *
     * @param string $title   Dokumenttitel
     * @param string $body    HTML-Body-Content
     * @param string $css     Optionales Inline-CSS
     * @return string Vollständiges HTML-Dokument
     */
    public function wrapTemplate(string $title, string $body, string $css = ''): string
    {
        $safeTitle = htmlspecialchars($title, ENT_QUOTES);
        $defaultCss = '
            body { font-family: DejaVu Sans, sans-serif; font-size: 11pt; color: #1e293b; line-height: 1.6; margin: 2cm; }
            h1 { font-size: 18pt; color: #1e3a5f; margin-bottom: 10pt; }
            h2 { font-size: 14pt; color: #1e3a5f; margin-bottom: 8pt; }
            h3 { font-size: 12pt; margin-bottom: 6pt; }
            table { width: 100%; border-collapse: collapse; margin: 10pt 0; }
            th, td { border: 1px solid #e2e8f0; padding: 6pt 8pt; text-align: left; font-size: 10pt; }
            th { background: #f1f5f9; font-weight: 600; }
            .text-muted { color: #64748b; }
            .text-right { text-align: right; }
            .footer { position: fixed; bottom: 0; left: 0; right: 0; text-align: center; font-size: 8pt; color: #94a3b8; }
        ';

        return '<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <title>' . $safeTitle . '</title>
    <style>' . $defaultCss . $css . '</style>
</head>
<body>
' . $body . '
<div class="footer">' . $safeTitle . ' – Erstellt am ' . date('d.m.Y H:i') . '</div>
</body>
</html>';
    }

    /**
     * Papierformat setzen.
     *
     * @param string $size        z. B. 'A4', 'A3', 'letter'
     * @param string $orientation 'portrait' oder 'landscape'
     */
    public function setPaper(string $size = 'A4', string $orientation = 'portrait'): self
    {
        $this->paperSize   = $size;
        $this->orientation = $orientation;
        return $this;
    }

    // ── Private ────────────────────────────────────────────────────────────

    /**
     * Dompdf über den Assets-Autoloader laden.
     */
    private function loadDompdf(): void
    {
        $this->loaded = VendorRegistry::instance()->loadPackage('dompdf');
    }

    /**
     * Erstellt eine konfigurierte Dompdf-Instanz.
     */
    private function createInstance(): \Dompdf\Dompdf
    {
        $options = new \Dompdf\Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        // chroot nur auf die Verzeichnisse, aus denen localizeSameOriginImages() Bilder zulässt (nicht die ganze
        // Installation): Dateien im privaten Speicher (Standard ABSPATH/private/) bleiben für Dompdf unerreichbar.
        $options->setChroot(self::allowedImageDirectories());

        // Font-Cache im per .htaccess gesperrten cache/-Verzeichnis (data/ ist öffentlich erreichbar)
        $fontCache = ABSPATH . 'cache/dompdf';
        if (!is_dir($fontCache)) {
            @mkdir($fontCache, 0750, true);
        }
        if (is_dir($fontCache) && is_writable($fontCache)) {
            $options->setFontCache($fontCache);
        }
        $options->setTempDir(sys_get_temp_dir());

        return new \Dompdf\Dompdf($options);
    }

    /**
     * Verzeichnisse, aus denen PDFs lokale Bilder lesen dürfen (`uploads/`, `assets/`), als reale Pfade.
     * Zugleich der Dompdf-chroot. Fehlen beide, bleibt ein nicht existierender Pfad, damit Dompdf nichts liest.
     *
     * @return string[]
     */
    private static function allowedImageDirectories(): array
    {
        $dirs = [];
        foreach (['uploads', 'assets'] as $dir) {
            $real = realpath(ABSPATH . $dir);
            if ($real !== false && is_dir($real)) {
                $dirs[] = $real;
            }
        }

        return $dirs !== [] ? $dirs : [rtrim(ABSPATH, '\\/') . DIRECTORY_SEPARATOR . 'uploads'];
    }

    /**
     * Dompdf läuft mit isRemoteEnabled=false (kein SSRF). Bilder der eigenen
     * Installation (SITE_URL/…, /uploads/…, /assets/…) werden deshalb auf lokale
     * Dateipfade innerhalb von uploads/ bzw. assets/ umgeschrieben. Seit 4.3.6 wird
     * jedes andere `<img>` entfernt (vorher blieb es unverändert, und Dompdf löste
     * z. B. `private/…` innerhalb des chroot auf). Erhalten bleiben nur eingebettete
     * Rasterbilder (`data:image/png|jpeg|gif|webp`).
     */
    private function localizeSameOriginImages(string $html): string
    {
        $siteHost = strtolower((string) parse_url(defined('SITE_URL') ? (string) SITE_URL : '', PHP_URL_HOST));
        $allowedDirs = [];
        foreach (self::allowedImageDirectories() as $dir) {
            if (is_dir($dir)) {
                $allowedDirs[] = $dir . DIRECTORY_SEPARATOR;
            }
        }

        $html = preg_replace('/\ssrcset\s*=\s*(["\']).*?\1/is', '', $html) ?? $html;

        return preg_replace_callback(
            '/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/is',
            function (array $match) use ($siteHost, $allowedDirs): string {
                $tag = $match[0];
                if (preg_match('/\ssrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/is', $tag, $src, PREG_OFFSET_CAPTURE) !== 1) {
                    return '';
                }

                $value = '';
                $offset = 0;
                $length = 0;
                foreach ([1, 2, 3] as $group) {
                    if (isset($src[$group]) && $src[$group][1] >= 0) {
                        [$value, $offset] = $src[$group];
                        $length = strlen($value);
                        break;
                    }
                }

                $decoded = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (preg_match('#^data:image/(?:png|jpe?g|gif|webp);base64,[a-z0-9+/=\s]+$#i', $decoded) === 1) {
                    return $tag;
                }

                $localPath = $this->resolveLocalImagePath($decoded, $siteHost, $allowedDirs);
                if ($localPath === null) {
                    return '';
                }

                $replacement = htmlspecialchars($localPath, ENT_QUOTES, 'UTF-8');
                if (isset($src[3]) && $src[3][1] === $offset && $src[3][1] >= 0) {
                    $replacement = '"' . $replacement . '"';
                }

                return substr($tag, 0, $offset) . $replacement . substr($tag, $offset + $length);
            },
            $html
        ) ?? $html;
    }

    /**
     * @param string[] $allowedDirs
     */
    private function resolveLocalImagePath(string $src, string $siteHost, array $allowedDirs): ?string
    {
        $src = trim($src);
        if ($src === '' || str_starts_with($src, 'data:') || $allowedDirs === []) {
            return null;
        }

        $parts = parse_url($src);
        if ($parts === false) {
            return null;
        }

        if (isset($parts['host'])) {
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            if ($siteHost === '' || strtolower((string) $parts['host']) !== $siteHost || !in_array($scheme, ['http', 'https', ''], true)) {
                return null;
            }
        } elseif (isset($parts['scheme'])) {
            return null;
        }

        $path = rawurldecode((string) ($parts['path'] ?? ''));
        if ($path === '' || str_contains($path, "\0")) {
            return null;
        }

        $sitePath = rtrim((string) parse_url(defined('SITE_URL') ? (string) SITE_URL : '', PHP_URL_PATH), '/');
        if ($sitePath !== '' && str_starts_with($path, $sitePath . '/')) {
            $path = substr($path, strlen($sitePath));
        }

        $candidate = realpath(ABSPATH . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR));
        if ($candidate === false || !is_file($candidate)) {
            return null;
        }

        if (!preg_match('/\.(?:png|jpe?g|gif|webp|svg|bmp)$/i', $candidate)) {
            return null;
        }

        // Dompdf braucht ext-gd für PNG/GIF/WebP/BMP und bricht sonst das gesamte
        // Rendering ab; ohne GD bleiben diese Bilder beim bisherigen Platzhalter.
        if (!extension_loaded('gd') && !preg_match('/\.(?:jpe?g|svg)$/i', $candidate)) {
            return null;
        }

        foreach ($allowedDirs as $dir) {
            if (str_starts_with($candidate, $dir)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * HTML-Sanitierung über PurifierService, falls vorhanden.
     */
    private function sanitizeHtml(string $html): string
    {
        if (class_exists(PurifierService::class)) {
            try {
                $purifier = PurifierService::getInstance();
                // Nur Body-Content sanitieren, nicht das gesamte Dokument
                if (preg_match('/<body[^>]*>(.*)<\/body>/si', $html, $matches)) {
                    $cleanBody = $purifier->purify($matches[1], 'hub');
                    return str_replace($matches[1], $cleanBody, $html);
                }
            } catch (\Throwable) {
                // Fallthrough — HTML unverändert nutzen
            }
        }

        return $html;
    }
}
