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

    /** 4.6.0: Name der eingebetteten Rechnungsdaten, von Factur-X fest vorgegeben (PDF-Anhang und XMP müssen übereinstimmen). */
    public const ARCHIVAL_XML_NAME = 'factur-x.xml';

    /** 4.6.0: Ersatz für Zeichen ohne Glyphe im archivierbaren PDF. */
    private const MISSING_GLYPH = '?';

    /** @var array<int, true>|null Codepunkte, die DejaVu Sans normal und fett enthält (supportedCodepoints()) */
    private static ?array $codepoints = null;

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
     * 4.6.0: PDF/A-3b mit eingebetteten Rechnungsdaten (ZUGFeRD/Factur-X) als Binär-String. Aussehen wie bei
     * generateFromHtml(); dazu Farbprofil, eingebettete Schriften, XMP und der Anhang `factur-x.xml` mit der Beziehung
     * „Alternative“. Erstell- und Änderungsdatum des Anhangs sind die der Datei.
     *
     * Das HTML darf nur die Schriftfamilie „DejaVu Sans“ in den Schnitten normal und fett benutzen; andere Schriften kann
     * Dompdf nicht einbetten und bricht ab. Zeichen ohne Glyphe stehen im PDF als „?“ – betroffene Felder nennt
     * fieldsWithMissingGlyphs().
     *
     * Die Aufrufe an Cpdf sind Interna von Dompdf; TESTS/einvoice-pdf hält sie fest.
     *
     * @param string $html    Vollständiges HTML (inkl. DOCTYPE)
     * @param string $xmlPath Absoluter Pfad der fertigen XML-Datei; ihr Inhalt wird Byte für Byte eingebettet
     * @param string $xmpRdf  Ein oder mehrere `rdf:Description`-Elemente, z. B. aus facturXRdf()
     * @throws \InvalidArgumentException XML-Datei nicht lesbar oder leer, XMP-Angaben nicht wohlgeformt
     * @throws \RuntimeException         Dompdf fehlt oder liefert kein PDF
     */
    public function generateArchival(string $html, string $xmlPath, string $xmpRdf): string
    {
        if (!$this->isAvailable()) {
            throw new \RuntimeException('Dompdf ist nicht verfügbar.');
        }
        $xmlFile = realpath($xmlPath);
        if ($xmlFile === false || !is_file($xmlFile) || !is_readable($xmlFile) || (int) filesize($xmlFile) === 0) {
            throw new \InvalidArgumentException('Die XML-Datei für das PDF fehlt oder ist leer.');
        }
        self::assertWellFormedRdf($xmpRdf);

        $html = self::replaceMissingGlyphsInHtml($this->sanitizeHtml(mb_scrub($html, 'UTF-8')));
        $html = $this->localizeSameOriginImages($html);

        $dompdf = $this->createInstance(true);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper($this->paperSize, $this->orientation);
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        if (!$canvas instanceof \Dompdf\Adapter\CPDF) {
            throw new \RuntimeException('PDF/A braucht die Ausgabe über Cpdf.');
        }
        $cpdf = $canvas->get_cpdf();
        $cpdf->setAdditionalXmpRdf("\n" . trim($xmpRdf));
        $cpdf->addEmbeddedFile($xmlFile, self::ARCHIVAL_XML_NAME, 'Rechnungsdaten im Format Factur-X', 'text/xml', [$cpdf->catalogId => 'Alternative']);

        $pdf = (string) $dompdf->output();
        if (!str_starts_with($pdf, '%PDF-')) {
            throw new \RuntimeException('Dompdf hat kein PDF geliefert.');
        }

        return $pdf;
    }

    /**
     * 4.6.0: XMP-Angaben für generateArchival(): Factur-X-Eigenschaften samt Erweiterungsschema. PDF/A verlangt das Schema,
     * weil die Eigenschaften nicht zum Standardumfang von XMP gehören.
     *
     * @param string $conformanceLevel Profil in der Schreibweise von Factur-X, z. B. „EN 16931“
     */
    public static function facturXRdf(string $conformanceLevel = 'EN 16931'): string
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $properties = '';
        foreach ([
            'DocumentFileName' => 'name of the embedded XML invoice file',
            'DocumentType' => 'INVOICE',
            'Version' => 'The actual version of the Factur-X XML schema',
            'ConformanceLevel' => 'The conformance level of the embedded Factur-X data',
        ] as $name => $description) {
            $properties .= '<rdf:li rdf:parseType="Resource"><pdfaProperty:name>' . $name . '</pdfaProperty:name>'
                . '<pdfaProperty:valueType>Text</pdfaProperty:valueType><pdfaProperty:category>external</pdfaProperty:category>'
                . '<pdfaProperty:description>' . $description . '</pdfaProperty:description></rdf:li>' . "\n";
        }

        return '<rdf:Description xmlns:fx="urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#" rdf:about="">' . "\n"
            . '<fx:DocumentType>INVOICE</fx:DocumentType>' . "\n"
            . '<fx:DocumentFileName>' . self::ARCHIVAL_XML_NAME . '</fx:DocumentFileName>' . "\n"
            . '<fx:Version>1.0</fx:Version>' . "\n"
            . '<fx:ConformanceLevel>' . $e($conformanceLevel) . '</fx:ConformanceLevel>' . "\n"
            . '</rdf:Description>' . "\n"
            . '<rdf:Description xmlns:pdfaExtension="http://www.aiim.org/pdfa/ns/extension/" xmlns:pdfaSchema="http://www.aiim.org/pdfa/ns/schema#"'
            . ' xmlns:pdfaProperty="http://www.aiim.org/pdfa/ns/property#" rdf:about="">' . "\n"
            . '<pdfaExtension:schemas><rdf:Bag><rdf:li rdf:parseType="Resource">' . "\n"
            . '<pdfaSchema:schema>Factur-X PDFA Extension Schema</pdfaSchema:schema>' . "\n"
            . '<pdfaSchema:namespaceURI>urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#</pdfaSchema:namespaceURI>' . "\n"
            . '<pdfaSchema:prefix>fx</pdfaSchema:prefix>' . "\n"
            . '<pdfaSchema:property><rdf:Seq>' . "\n" . $properties . '</rdf:Seq></pdfaSchema:property>' . "\n"
            . '</rdf:li></rdf:Bag></pdfaExtension:schemas>' . "\n"
            . '</rdf:Description>';
    }

    /**
     * 4.6.0: Felder mit Zeichen, die generateArchival() nicht darstellen kann. Verschachtelte Felder werden mit Punkten
     * benannt, z. B. `customer.name` oder `items.0.description`. Die Werte selbst werden nicht zurückgegeben (Protokoll).
     *
     * @param array<array-key, mixed> $fields z. B. `seller`, `customer` und `items` aus dem Snapshot einer Rechnung
     * @return list<string>
     */
    public static function fieldsWithMissingGlyphs(array $fields): array
    {
        $names = [];
        foreach ($fields as $name => $value) {
            if (is_array($value)) {
                foreach (self::fieldsWithMissingGlyphs($value) as $child) {
                    $names[] = $name . '.' . $child;
                }
            } elseif (is_string($value)) {
                $lost = false;
                self::replaceMissingGlyphs(mb_scrub($value, 'UTF-8'), $lost);
                if ($lost) {
                    $names[] = (string) $name;
                }
            }
        }

        return $names;
    }

    /**
     * 4.6.0: Ersetzt Zeichen ohne Glyphe in DejaVu Sans durch „?“, ein zusammengesetztes Zeichen (z. B. ein Emoji mit
     * Hautfarbe) nur einmal. Steuerzeichen und unsichtbare Formatzeichen ohne Glyphe entfallen ohne Ersatz.
     *
     * @param bool $lost wird true, sobald sichtbarer Text verloren geht
     */
    public static function replaceMissingGlyphs(string $text, bool &$lost = false): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x{9F}]/u', '', $text) ?? '';
        if (preg_match_all('/[^\x00-\x7F]/u', $text, $matches) < 1) {
            return $text;
        }
        $supported = self::supportedCodepoints();
        $missing = [];
        foreach (array_unique($matches[0]) as $char) {
            if (!isset($supported[(int) mb_ord($char, 'UTF-8')])) {
                $missing[$char] = true;
            }
        }
        if ($missing === []) {
            return $text;
        }

        // Nur Folgen außerhalb von ASCII: sonst könnte ein Zeichen wie `<` zu einem zusammengesetzten Zeichen zählen und
        // mit ihm verschwinden.
        return preg_replace_callback('/[^\x00-\x7F]+/u', static function (array $run) use ($missing, &$lost): string {
            return preg_replace_callback('/\X/u', static function (array $cluster) use ($missing, &$lost): string {
                $kept = '';
                foreach (mb_str_split($cluster[0], 1, 'UTF-8') as $char) {
                    if (!isset($missing[$char])) {
                        $kept .= $char;
                    } elseif (preg_match('/^[\p{Cf}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]$/u', $char) === 1) {
                        continue;
                    } elseif (preg_match('/^\p{M}$/u', $char) === 1 && $kept !== '') {
                        // Zusatzzeichen ohne Glyphe: Der Grundbuchstabe bleibt lesbar.
                        $lost = true;
                    } else {
                        $lost = true;

                        return self::MISSING_GLYPH;
                    }
                }

                return $kept;
            }, $run[0]) ?? '';
        }, $text) ?? '';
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

    /** Wie replaceMissingGlyphs() für den Inhalt von `<body>`; als Entität geschriebene Zeichen zählen mit. */
    private static function replaceMissingGlyphsInHtml(string $html): string
    {
        $start = preg_match('/<body[^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE) === 1 ? (int) $match[0][1] : 0;
        // Der Titel steht nur in den Metadaten und braucht keine Glyphen, Steuerzeichen wären dort aber ungültiges XML.
        $head = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', substr($html, 0, $start)) ?? '';
        $body = preg_replace_callback('/&#?[a-z0-9]+;/i', static function (array $entity): string {
            $char = html_entity_decode($entity[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return preg_match('/^[^\x00-\x7F]+$/u', $char) === 1 ? $char : $entity[0];
        }, substr($html, $start)) ?? '';

        return $head . self::replaceMissingGlyphs($body);
    }

    /**
     * Codepunkte, die DejaVu Sans normal und fett enthält (Zeichentabellen `.ufm` aus dem mitgelieferten Dompdf).
     *
     * @return array<int, true>
     */
    private static function supportedCodepoints(): array
    {
        if (self::$codepoints !== null) {
            return self::$codepoints;
        }
        $common = null;
        foreach (['DejaVuSans', 'DejaVuSans-Bold'] as $font) {
            $table = (string) @file_get_contents(ABSPATH . 'assets/dompdf/lib/fonts/' . $font . '.ufm');
            if (preg_match_all('/^U (\d+) ;/m', $table, $matches) < 1) {
                throw new \RuntimeException('Die Zeichentabelle der Schrift ' . $font . ' fehlt.');
            }
            $codepoints = array_fill_keys(array_map('intval', $matches[1]), true);
            $common = $common === null ? $codepoints : array_intersect_key($common, $codepoints);
        }

        return self::$codepoints = $common;
    }

    /** @throws \InvalidArgumentException */
    private static function assertWellFormedRdf(string $xmpRdf): void
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument();
            $valid = trim($xmpRdf) !== ''
                && $document->loadXML('<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">' . $xmpRdf . '</rdf:RDF>', LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$valid) {
            throw new \InvalidArgumentException('Die XMP-Angaben für das PDF sind nicht wohlgeformt.');
        }
    }

    /**
     * Erstellt eine konfigurierte Dompdf-Instanz.
     *
     * @param bool $archival 4.6.0: PDF/A-3b (Ausgabe über Cpdf, DejaVu Sans als Grundschrift)
     */
    private function createInstance(bool $archival = false): \Dompdf\Dompdf
    {
        $options = new \Dompdf\Options();
        if ($archival) {
            $options->setPdfBackend('CPDF');
            $options->setIsPdfAEnabled(true);
            $options->setDefaultFont('DejaVu Sans');
        }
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
     *
     * Die Attribute jedes `<img>` werden wie vom HTML5-Tokenizer der Reihe nach gelesen
     * (Werte werden verbraucht, nie nach `src=` durchsucht) und das Tag daraus neu
     * geschrieben: jedes Attribut einmal, Werte in `"` escaped, `srcset` entfällt. So
     * kann Text in `alt` oder `title` (z. B. `alt="a src=/uploads/x.png width=900"`)
     * weder als `src` gelten noch beim Ersetzen zu eigenen Attributen werden.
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

        $out = '';
        $pos = 0;
        while (preg_match('/<img(?=[\t\n\f\r \/>])/i', $html, $match, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $start = (int) $match[0][1];
            $out .= substr($html, $pos, $start - $pos);
            $parsed = self::parseTagAttributes($html, $start + 4);
            if ($parsed === null) {
                // Tag ohne `>` bis zum Ende: der Parser verwirft es, hier ebenso.
                return $out;
            }
            [$attributes, $pos] = $parsed;
            $out .= $this->localizeImageTag($attributes, $siteHost, $allowedDirs);
        }

        return $out . substr($html, $pos);
    }

    /**
     * @param list<array{0:string,1:?string}> $attributes Name (klein) und Rohwert (null ohne Wert)
     * @param string[] $allowedDirs
     */
    private function localizeImageTag(array $attributes, string $siteHost, array $allowedDirs): string
    {
        $clean = [];
        foreach ($attributes as [$name, $value]) {
            // Doppelte Attribute: das erste gilt (wie im Parser). Unübliche Namen entfallen.
            if (isset($clean[$name]) || $name === 'srcset' || preg_match('/^[a-z_:][a-z0-9_:.-]*$/', $name) !== 1) {
                continue;
            }
            $clean[$name] = $value === null ? null : html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $src = trim((string) ($clean['src'] ?? ''));
        if ($src === '') {
            return '';
        }
        if (preg_match('#^data:image/(?:png|jpe?g|gif|webp);base64,[a-z0-9+/=\s]+$#i', $src) !== 1) {
            $localPath = $this->resolveLocalImagePath($src, $siteHost, $allowedDirs);
            if ($localPath === null) {
                return '';
            }
            $clean['src'] = $localPath;
        }

        $tag = '<img';
        foreach ($clean as $name => $value) {
            $tag .= ' ' . $name . ($value === null ? '' : '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"');
        }

        return $tag . ' />';
    }

    /**
     * Attribute eines Start-Tags ab `$i` (hinter dem Tag-Namen) wie im HTML5-Tokenizer: Name bis Leerraum, `/`, `>`
     * oder `=`; Wert in `"`, `'` oder ohne Anführungszeichen bis Leerraum oder `>`.
     *
     * @return array{0:list<array{0:string,1:?string}>,1:int}|null Attribute und Position hinter `>`; null ohne `>`
     */
    private static function parseTagAttributes(string $html, int $i): ?array
    {
        $whitespace = " \t\n\f\r";
        $length = strlen($html);
        $attributes = [];
        while (true) {
            $i += strspn($html, $whitespace . '/', $i);
            if ($i >= $length) {
                return null;
            }
            if ($html[$i] === '>') {
                return [$attributes, $i + 1];
            }

            // Das erste Zeichen gehört immer zum Namen (auch `=`, `"`, `'`).
            $nameLength = 1 + strcspn($html, $whitespace . '/>=', $i + 1);
            $name = strtolower(substr($html, $i, $nameLength));
            $i += $nameLength;
            $i += strspn($html, $whitespace, $i);
            if ($i >= $length) {
                return null;
            }
            if ($html[$i] !== '=') {
                $attributes[] = [$name, null];
                continue;
            }
            $i++;
            $i += strspn($html, $whitespace, $i);
            if ($i >= $length) {
                return null;
            }
            $quote = $html[$i];
            if ($quote === '"' || $quote === "'") {
                $close = strpos($html, $quote, $i + 1);
                if ($close === false) {
                    return null;
                }
                $attributes[] = [$name, substr($html, $i + 1, $close - $i - 1)];
                $i = $close + 1;
            } else {
                $valueLength = strcspn($html, $whitespace . '>', $i);
                $attributes[] = [$name, substr($html, $i, $valueLength)];
                $i += $valueLength;
            }
        }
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
