<?php
/**
 * PDF der E-Rechnung (4.6.0): PDF/A-3b mit eingebettetem `factur-x.xml` aus PdfService::generateArchival(), XMP mit
 * Erweiterungsschema, Ersatz fehlender Zeichen (T460-41), eingebettete Datei Byte für Byte (T460-43), Zeit und Speicher
 * (T460-80) und der Vertragstest für die benutzten Interna von Cpdf (S460-16).
 *
 * veraPDF und Mustang (T460-42) laufen nur, wenn ein Ordner mit den Prüfwerkzeugen übergeben wird. Er enthält
 * `greenfield-apps-<Version>.jar` und `Mustang-CLI-<Version>.jar`, auch in Unterordnern; `java` muss im Pfad liegen.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis:
 *   php TESTS/einvoice-pdf/run.php [-v] [--werkzeuge=<Ordner>] [--muster=<Ordner>]
 * Statt `--werkzeuge` gilt auch die Umgebungsvariable CMS_EINVOICE_TOOLS. `--muster` behält die erzeugten PDFs.
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
define('SITE_URL', 'http://localhost');

date_default_timezone_set('Europe/Berlin');
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';

use CMS\Services\Payments\InvoiceService as I;
use CMS\Services\PdfService;

T::$verbose = in_array('-v', $argv ?? [], true);

/** Wert eines Schalters `--name=wert`, sonst leer. */
function epOption(string $name): string
{
    foreach ($GLOBALS['argv'] ?? [] as $argument) {
        if (str_starts_with((string) $argument, '--' . $name . '=')) {
            return substr((string) $argument, strlen($name) + 3);
        }
    }

    return '';
}

$epTools = epOption('werkzeuge') !== '' ? epOption('werkzeuge') : (string) getenv('CMS_EINVOICE_TOOLS');
$epKeep = epOption('muster');
$epDir = $epKeep !== '' ? rtrim($epKeep, '/') : sys_get_temp_dir() . '/cms-einvoice-pdf-' . bin2hex(random_bytes(4));
if (!is_dir($epDir) && !mkdir($epDir, 0750, true)) {
    fwrite(STDERR, 'Ordner nicht beschreibbar: ' . $epDir . PHP_EOL);
    exit(1);
}
register_shutdown_function(static function () use ($epDir, $epKeep): void {
    if ($epKeep === '') {
        array_map('unlink', glob($epDir . '/*') ?: []);
        @rmdir($epDir);
    }
});

/** Erfundener Rechnungs-Snapshot, Werte je Fall überschreibbar. */
function epSnapshot(array $changes = []): array
{
    return array_replace_recursive([
        'version' => 1,
        'type' => I::TYPE_INVOICE,
        'number' => 'RE-2027-00042',
        'issued_at' => '2027-01-05 10:00:00',
        'tax_mode' => I::TAX_STANDARD,
        'seller' => [
            'name' => 'Musterverlag Übersee GmbH', 'street' => 'Beispielweg 1', 'zip' => '12345', 'city' => 'Musterstadt', 'country' => 'Deutschland',
            'vat_id' => 'DE123456788', 'email' => 'rechnung@example.org', 'phone' => '+49 30 000000', 'managing_director' => 'Ada Muster',
            'bank_name' => 'Musterbank', 'iban' => 'DE02120300000000202051', 'bic' => 'BYLADEM1001',
        ],
        'customer' => ['company' => 'Beispiel AG', 'name' => 'Jörg Groß', 'street' => 'Probestraße 2', 'zip' => '54321', 'city' => 'Beispielort', 'country' => 'Deutschland'],
        'order' => ['order_number' => 'ORD-2027-7'],
        'service_period' => ['start' => '2027-01-05', 'end' => '2027-02-04'],
        'items' => [['description' => 'Paket „Pro“, monatlich', 'quantity' => 1, 'unit_net' => 100.0, 'tax_rate' => 19.0, 'net' => 100.0]],
        'totals' => ['currency' => 'EUR', 'net' => 100.0, 'tax' => 19.0, 'gross' => 119.0, 'by_rate' => [['rate' => 19.0, 'net' => 100.0, 'tax' => 19.0]]],
        'payment_note' => 'Der Betrag ist bereits bezahlt.',
    ], $changes);
}

/** Erzeugt das PDF und legt es als Muster ab. */
function epMake(string $name, string $html, ?string $xml = null): string
{
    $pdf = PdfService::getInstance()->generateArchival($html, $xml ?? __DIR__ . '/factur-x.xml', PdfService::facturXRdf());
    file_put_contents($GLOBALS['epDir'] . '/' . $name . '.pdf', $pdf);

    return $pdf;
}

/** Objekt mit der Nummer als Text (Kopf und Strom). */
function epObject(string $pdf, int $id): string
{
    $start = strpos($pdf, "\n" . $id . " 0 obj\n");
    $end = $start === false ? false : strpos($pdf, 'endobj', $start);

    return $start === false || $end === false ? '' : substr($pdf, $start, $end - $start);
}

/** Entpackter Strom eines Objekts; die Länge steht im Kopf. */
function epStream(string $object): string
{
    $at = strpos($object, "stream\n");
    if ($at === false || preg_match('#/Length (\d+)#', $object, $length) !== 1) {
        return '';
    }
    $raw = substr($object, $at + 7, (int) $length[1]);

    return str_contains(substr($object, 0, $at), '/FlateDecode') ? (string) gzuncompress($raw) : $raw;
}

/** Folgt dem Katalog bis zur eingebetteten Datei, wie es ein Leseprogramm tut. @return array{spec: string, file: string} */
function epEmbedded(string $pdf): array
{
    $catalog = epObject($pdf, preg_match('#/Root (\d+) 0 R#', $pdf, $root) === 1 ? (int) $root[1] : 0);
    $spec = preg_match('#/AF \[\s*(\d+) 0 R\s*\]#', $catalog, $af) === 1 ? epObject($pdf, (int) $af[1]) : '';
    $file = preg_match('#/EF <<\s*/F (\d+) 0 R#', $spec, $ef) === 1 ? epObject($pdf, (int) $ef[1]) : '';

    return ['spec' => $spec, 'file' => $file];
}

function epXmp(string $pdf): string
{
    return preg_match('#/Metadata (\d+) 0 R#', $pdf, $match) === 1 ? epStream(epObject($pdf, (int) $match[1])) : '';
}

/** Text der Seiten: Dompdf schreibt ihn bei eingebetteten Schriften als UTF-16-Zeichenketten zwischen `BT` und `ET`. */
function epText(string $pdf): string
{
    $text = '';
    preg_match_all('#\n(\d+) 0 obj\n<<[^>]*/Length#', $pdf, $ids);
    foreach ($ids[1] as $id) {
        preg_match_all('#\nBT .*?ET#s', epStream(epObject($pdf, (int) $id)), $blocks);
        foreach ($blocks[0] as $block) {
            preg_match_all('#\(((?:\\\\.|[^\\\\()])*)\)#s', $block, $strings);
            foreach ($strings[1] as $string) {
                $text .= mb_convert_encoding(strtr($string, ['\\\\' => '\\', '\\(' => '(', '\\)' => ')', '\\r' => "\r"]), 'UTF-8', 'UTF-16BE');
            }
        }
    }

    return $text;
}

/** @return list<string> Codepunkte beider Schriftschnitte als Zeichen */
function epFontCharacters(): array
{
    $sets = [];
    foreach (['DejaVuSans', 'DejaVuSans-Bold'] as $font) {
        preg_match_all('/^U (\d+) ;/m', (string) file_get_contents(ABSPATH . 'assets/dompdf/lib/fonts/' . $font . '.ufm'), $matches);
        $sets[] = array_map('intval', $matches[1]);
    }

    return array_map(static fn (int $code): string => mb_chr($code, 'UTF-8'), array_values(array_intersect(...$sets)));
}

T::run('Vertrag mit Cpdf: benutzte Interna von Dompdf (S460-16)', static function (): void {
    T::check(PdfService::getInstance()->isAvailable(), 'Dompdf geladen');
    $signature = static function (string $class, string $method): array {
        $reflection = new ReflectionMethod($class, $method);
        T::check($reflection->isPublic() && !$reflection->isStatic(), $class . '::' . $method . '() ist öffentlich');

        return array_map(static fn (ReflectionParameter $p): string => (string) $p->getType() . ' ' . $p->getName(), $reflection->getParameters());
    };
    T::same(['string filepath', 'string embeddedFilename', 'string description', 'string mimeType', 'array relatedTo'], $signature(Dompdf\Cpdf::class, 'addEmbeddedFile'), 'addEmbeddedFile(): Parameter');
    T::same(['string xmlRDFContents'], $signature(Dompdf\Cpdf::class, 'setAdditionalXmpRdf'), 'setAdditionalXmpRdf(): Parameter');
    T::same([], $signature(Dompdf\Adapter\CPDF::class, 'get_cpdf'), 'get_cpdf(): ohne Parameter');
    T::same([], $signature(Dompdf\Dompdf::class, 'getCanvas'), 'getCanvas(): ohne Parameter');
    $signature(Dompdf\Options::class, 'setIsPdfAEnabled');
    $signature(Dompdf\Options::class, 'setPdfBackend');
    T::check((new ReflectionProperty(Dompdf\Cpdf::class, 'catalogId'))->isPublic(), 'Cpdf::$catalogId ist öffentlich');

    $options = new Dompdf\Options();
    $options->setIsPdfAEnabled(true);
    $options->setDefaultFont('DejaVu Sans');
    $options->setFontCache(is_writable(ABSPATH . 'cache/dompdf') ? ABSPATH . 'cache/dompdf' : sys_get_temp_dir());
    $cpdf = (new Dompdf\Dompdf($options))->getCanvas()->get_cpdf();
    T::check($cpdf instanceof Dompdf\Cpdf, 'Ausgabe über Cpdf');
    T::same(true, $cpdf->pdfa, 'Option schaltet PDF/A ein');
    T::same('catalog', $cpdf->objects[$cpdf->catalogId]['t'] ?? '', '$catalogId zeigt auf den Katalog');
    T::check(!extension_loaded('pdflib') || (new Dompdf\Options())->getPdfBackend() === 'CPDF', 'Vorgabe der Ausgabe ist Cpdf');
    foreach (['DejaVuSans', 'DejaVuSans-Bold'] as $font) {
        $base = ABSPATH . 'assets/dompdf/lib/fonts/' . $font;
        T::check(is_file($base . '.ttf') && is_file($base . '.ufm'), 'Schrift ' . $font . ' mit Zeichentabelle liegt bei');
    }
    $fonts = json_decode((string) file_get_contents(ABSPATH . 'assets/dompdf/lib/fonts/installed-fonts.dist.json'), true);
    T::same(['DejaVuSans', 'DejaVuSans-Bold'], [$fonts['dejavu sans']['normal'] ?? '', $fonts['dejavu sans']['bold'] ?? ''], 'Familie „DejaVu Sans“ verweist auf diese Dateien');
    T::check(is_file(ABSPATH . 'assets/dompdf/lib/res/sRGB2014.icc'), 'Farbprofil liegt bei');
});

T::run('Aufbau: PDF/A-3b, XMP, Anhang mit Name, Datum und Beziehung', static function (): void {
    $xml = $GLOBALS['epDir'] . '/rechnung-pfad.xml';
    copy(__DIR__ . '/factur-x.xml', $xml);
    touch($xml, (int) strtotime('2027-01-05 10:11:12 Europe/Berlin'));
    clearstatcache();
    $pdf = epMake('normalfall', I::renderHtml(epSnapshot()), $xml);
    T::check(str_starts_with($pdf, '%PDF-1.7'), 'PDF 1.7', substr($pdf, 0, 12));
    T::check(str_contains($pdf, '/S /GTS_PDFA1') && str_contains($pdf, '/DestOutputProfile'), 'Farbprofil als OutputIntent');
    preg_match_all('#/BaseFont /([^\s/>]+)#', $pdf, $fonts);
    T::check($fonts[1] !== [] && preg_grep('/^\w{6}\+DejaVuSans(?:-Bold)?$/', $fonts[1], PREG_GREP_INVERT) === [], 'nur DejaVu Sans als Schrift', implode(', ', array_unique($fonts[1])));
    T::check(str_contains($pdf, '/FontFile2'), 'Schriften sind eingebettet');
    T::check(!preg_match('#/(?:JavaScript|JS|Launch|OpenAction|Encrypt)\b#', $pdf), 'keine Skripte, Aktionen, Verschlüsselung');

    ['spec' => $spec, 'file' => $file] = epEmbedded($pdf);
    T::check($spec !== '' && $file !== '', 'Katalog verweist über /AF auf den Anhang');
    T::check(str_contains($spec, '/AFRelationship /Alternative'), 'Beziehung Alternative');
    $name = mb_convert_encoding(PdfService::ARCHIVAL_XML_NAME, 'UTF-16BE', 'UTF-8');
    T::check(str_contains($spec, '/F (' . "\xFE\xFF" . $name . ')') && str_contains($spec, '/UF (' . "\xFE\xFF" . $name . ')'), 'Name factur-x.xml in /F und /UF');
    T::check(!str_contains($pdf, 'rechnung-pfad'), 'der Name der Datei auf dem Server steht nicht im PDF');
    T::check(preg_match('#/EmbeddedFiles \d+ 0 R#', $pdf) === 1 && preg_match('#/Names \[ \(factur-x\.xml\)#', $pdf) === 1, 'Anhang im Namensverzeichnis');
    T::check(preg_match('~/Subtype /text(?:#2F|/)xml~i', $file) === 1, 'MIME-Typ text/xml');
    T::check(preg_match("#/CreationDate \(D:\d{14}\+\d\d'\d\d'\) /ModDate \(D:20270105101112\+01'00'\)#", $file) === 1, 'Erstell- und Änderungsdatum des Anhangs');
    T::same((string) file_get_contents($xml), epStream($file), 'T460-43: eingebettetes XML gleicht der Datei Byte für Byte');

    $xmp = epXmp($pdf);
    $document = new DOMDocument();
    T::check($document->loadXML($xmp, LIBXML_NONET), 'XMP ist wohlgeformt');
    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('pdfaid', 'http://www.aiim.org/pdfa/ns/id/');
    $xpath->registerNamespace('fx', 'urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#');
    $xpath->registerNamespace('s', 'http://www.aiim.org/pdfa/ns/schema#');
    $xpath->registerNamespace('p', 'http://www.aiim.org/pdfa/ns/property#');
    $value = static fn (string $path): string => (string) $xpath->evaluate('string(' . $path . ')');
    T::same(['3', 'B'], [$value('//pdfaid:part'), $value('//pdfaid:conformance')], 'PDF/A-3, Stufe B');
    T::same(['INVOICE', 'factur-x.xml', '1.0', 'EN 16931'], [$value('//fx:DocumentType'), $value('//fx:DocumentFileName'), $value('//fx:Version'), $value('//fx:ConformanceLevel')], 'Factur-X-Angaben');
    T::same(['urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#', 'fx'], [$value('//s:namespaceURI'), $value('//s:prefix')], 'Erweiterungsschema: Namensraum');
    $names = [];
    foreach ($xpath->query('//p:name') ?: [] as $node) {
        $names[] = $node->textContent;
    }
    T::same(['DocumentFileName', 'DocumentType', 'Version', 'ConformanceLevel'], $names, 'Erweiterungsschema beschreibt alle vier Eigenschaften');
    T::check(str_contains(PdfService::facturXRdf('<A&B>'), '&lt;A&amp;B&gt;'), 'Profilname wird maskiert');
});

T::run('T460-41: fehlende Zeichen werden ersetzt und gemeldet', static function (): void {
    $r = static fn (string $text): string => PdfService::replaceMissingGlyphs($text);
    foreach (['Jörg Groß ÄÖÜ ẞ €', 'Ελληνικά ΑΒΓ', 'Київ Россия', 'Zażółć gęślą jaźń', 'İstanbul ğüşıöç', "u\u{308}ber", 'a → b – „c“ …', "Tab\tund\nZeile"] as $text) {
        $lost = false;
        T::same([$text, false], [PdfService::replaceMissingGlyphs($text, $lost), $lost], 'unverändert: ' . trim($text));
    }
    T::same('?? GmbH', $r('中文 GmbH'), 'Chinesisch: ein „?“ je Zeichen');
    T::same('Ada ? Muster', $r("Ada \u{1F469}\u{1F3FD}\u{200D}\u{1F4BB} Muster"), 'zusammengesetztes Emoji: ein „?“');
    T::same('? ?', $r("\u{1F1E9}\u{1F1EA} \u{1F600}"), 'Flagge und Emoji');
    T::same("\u{2764}\u{FE0F}", $r("\u{2764}\u{FE0F}"), 'vorhandenes Symbol bleibt');
    T::same('ab', $r("a\u{0}\u{7}\u{85}b"), 'Steuerzeichen entfallen');
    $lost = false;
    T::same(['ab', false], [PdfService::replaceMissingGlyphs("a\u{E0001}b", $lost), $lost], 'unsichtbares Zeichen entfällt ohne Meldung');
    // Ein Zusatzzeichen direkt hinter `>` darf das Ende des Tags nicht verschlucken, ein vorangestelltes nicht das nächste `<`.
    T::same('<td>?</td>', $r("<td>\u{1F3FD}</td>"), 'Hautfarbe hinter einem Tag');
    T::same('<b>?</b>', $r("<b>\u{D4E}</b>"), 'verbindendes Zeichen vor einem Tag');

    $fields = ['customer' => ['company' => 'Beispiel 株式会社', 'name' => 'Jörg Groß', 'city' => "Ort \u{1F600}", 'vat_id' => null], 'items' => [['description' => 'Paket', 'net' => 1.5], ['description' => '套餐']]];
    T::same(['customer.company', 'customer.city', 'items.1.description'], PdfService::fieldsWithMissingGlyphs($fields), 'betroffene Felder mit Pfad');
    T::same([], PdfService::fieldsWithMissingGlyphs(epSnapshot()), 'Normalfall: kein Feld betroffen');
    T::same([], PdfService::fieldsWithMissingGlyphs(['a' => "x\xFFy"]), 'ungültiges UTF-8 führt zu keinem Abbruch');

    $snapshot = epSnapshot(['customer' => ['company' => "Beispiel 株式会社 \u{1F600}", 'name' => "Анна Ελένη Żółć <b>&\"'", 'city' => 'İzmir']]);
    $pdf = epMake('zeichen-fremd', I::renderHtml($snapshot));
    $text = epText($pdf);
    T::check(str_contains($text, 'Beispiel ???? ?'), 'PDF zeigt den Ersatz', $text);
    T::check(str_contains($text, 'Анна Ελένη Żółć <b>&"\''), 'Kyrillisch, Griechisch, Polnisch und Sonderzeichen stehen im PDF');
    T::check(str_contains(epStream(epEmbedded($pdf)['file']), 'Beispiel 株式会社 😀'), 'das XML im PDF behält das Original');
    T::check(!str_contains($text, "\u{FFFD}") && !preg_match('/[\x{3000}-\x{9FFF}]/u', $text), 'keine Zeichen ohne Glyphe auf den Seiten');

    $entity = epMake('zeichen-entitaet', '<!DOCTYPE html><html><head><title>T' . "\u{1}\u{1F600}" . '</title></head><body style="font-family:DejaVu Sans">A&#128512;B&#x4E2D;C &lt;i&gt; &amp;#128512; &nbsp;&euro;</body></html>');
    $text = epText($entity);
    T::check(str_contains($text, 'A?B?C <i> &#128512;'), 'Entitäten: Zeichen ersetzt, maskierter Text bleibt Text', $text);
    T::check((new DOMDocument())->loadXML(epXmp($entity), LIBXML_NONET) && str_contains(epXmp($entity), "T\u{1F600}"), 'Titel in den Metadaten behält das Original ohne Steuerzeichen');
});

T::run('T460-42: weitere Muster', static function (): void {
    $many = epSnapshot();
    for ($i = 1; $i < 60; $i++) {
        $many['items'][$i] = ['description' => 'Leistung ' . $i . ' ' . str_repeat('Beschreibung ', 20), 'quantity' => 1, 'unit_net' => 1.0, 'tax_rate' => 19.0, 'net' => 1.0];
    }
    $pdf = epMake('mehrseitig', I::renderHtml($many));
    T::check(preg_match_all('#/Type /Page\b#', $pdf) > 3, 'mehrere Seiten');
    epMake('storno', I::renderHtml(epSnapshot(['type' => I::TYPE_CANCELLATION, 'number' => 'ST-2027-00001', 'cancels' => ['number' => 'RE-2027-00042', 'issued_at' => '2027-01-05'], 'reason' => 'Erstattung',
        'items' => [['quantity' => -1, 'net' => -100.0]], 'totals' => ['net' => -100.0, 'tax' => -19.0, 'gross' => -119.0, 'by_rate' => [['net' => -100.0, 'tax' => -19.0]]]])));
    epMake('kleinunternehmer', I::renderHtml(epSnapshot(['tax_mode' => I::TAX_SMALL_BUSINESS])));
    epMake('reverse-charge', I::renderHtml(epSnapshot(['tax_mode' => I::TAX_REVERSE_CHARGE, 'customer' => ['country' => 'Österreich', 'vat_id' => 'ATU12345675']])));
    epMake('link', epWithLink(I::renderHtml(epSnapshot())));

    // Jedes Zeichen, das als vorhanden gilt, muss in beiden Schnitten die PDF/A-Prüfung bestehen.
    $characters = epFontCharacters();
    T::check(count($characters) > 5000, 'Zeichentabelle gelesen', (string) count($characters));
    $visible = array_values(array_filter($characters, static fn (string $c): bool => !in_array($c, ['<', '>', '&'], true)));
    $rows = '';
    foreach (array_chunk($visible, 32) as $chunk) {
        $rows .= '<p>' . implode(' ', $chunk) . ' <b>' . implode(' ', $chunk) . '</b></p>';
    }
    $lost = false;
    T::same([$rows, false], [PdfService::replaceMissingGlyphs($rows, $lost), $lost], 'alle Zeichen der Schrift bleiben unverändert');
    $pdf = epMake('alle-zeichen', '<!DOCTYPE html><html><head><title>Zeichen</title></head><body style="font-family:DejaVu Sans">' . $rows . '</body></html>');
    T::check(strlen($pdf) > 500000, 'Muster mit allen Zeichen erzeugt');
});

/** Link und Bild: beides kommt in Rechnungen nicht vor, darf PDF/A aber nicht brechen. */
function epWithLink(string $html): string
{
    $image = '';
    if (extension_loaded('gd')) {
        $gd = imagecreatetruecolor(8, 8);
        imagesavealpha($gd, true);
        imagefill($gd, 0, 0, (int) imagecolorallocatealpha($gd, 20, 90, 160, 60));
        ob_start();
        imagepng($gd);
        $image = '<img src="data:image/png;base64,' . base64_encode((string) ob_get_clean()) . '" alt="" width="40">';
    }

    return str_replace('</body>', '<p><a href="https://example.org/">Website</a></p>' . $image . '</body>', $html);
}

T::run('Fehlerfälle: lieber keine Datei als eine ungültige', static function (): void {
    $fails = static function (callable $call): string {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e::class;
        }

        return '';
    };
    $service = PdfService::getInstance();
    $html = I::renderHtml(epSnapshot());
    $empty = $GLOBALS['epDir'] . '/leer.xml';
    touch($empty);
    $xml = __DIR__ . '/factur-x.xml';
    T::same(InvalidArgumentException::class, $fails(static fn () => $service->generateArchival($html, $GLOBALS['epDir'] . '/fehlt.xml', PdfService::facturXRdf())), 'XML-Datei fehlt');
    T::same(InvalidArgumentException::class, $fails(static fn () => $service->generateArchival($html, __DIR__, PdfService::facturXRdf())), 'Ordner statt Datei');
    T::same(InvalidArgumentException::class, $fails(static fn () => $service->generateArchival($html, $empty, PdfService::facturXRdf())), 'XML-Datei leer');
    T::same(InvalidArgumentException::class, $fails(static fn () => $service->generateArchival($html, 'data:text/xml,<a/>', PdfService::facturXRdf())), 'nur echte Dateien, keine Stream-Adressen');
    T::same(InvalidArgumentException::class, $fails(static fn () => $service->generateArchival($html, $xml, '<rdf:Description>')), 'XMP nicht wohlgeformt');
    T::same(InvalidArgumentException::class, $fails(static fn () => $service->generateArchival($html, $xml, '')), 'XMP leer');
    T::check($fails(static fn () => $service->generateArchival('<html><body style="font-family:Helvetica">A</body></html>', $xml, PdfService::facturXRdf())) !== '', 'nicht einbettbare Schrift: Abbruch statt ungültigem PDF');
    unlink($empty);
});

T::run('generateFromHtml() bleibt wie in 4.5.4', static function (): void {
    $snapshot = epSnapshot(['customer' => ['company' => 'Beispiel 株式会社']]);
    $html = I::renderHtml($snapshot);
    // Einstellungen von 4.5.4 hier festgehalten: gleiche Ausgabe bis auf Uhrzeit und Kennung der Datei.
    $options = new Dompdf\Options();
    $options->setIsRemoteEnabled(false);
    $options->setIsPhpEnabled(false);
    $options->setIsJavascriptEnabled(false);
    if (is_dir(ABSPATH . 'cache/dompdf') && is_writable(ABSPATH . 'cache/dompdf')) {
        $options->setFontCache(ABSPATH . 'cache/dompdf');
    }
    $options->setTempDir(sys_get_temp_dir());
    $sanitized = (new ReflectionMethod(PdfService::class, 'sanitizeHtml'))->invoke(PdfService::getInstance(), $html);
    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($sanitized);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    $normalize = static fn (string $pdf): string => (string) preg_replace(['#\(D:[^)]*\)#', '#/ID\[[^\]]*\]#'], ['(D)', '/ID'], $pdf);
    $plain = PdfService::getInstance()->generateFromHtml($html);
    T::check($normalize((string) $dompdf->output()) === $normalize($plain), 'gleiche Bytes ohne Uhrzeit und Kennung');
    T::check(!str_contains($plain, 'pdfaid') && !str_contains($plain, '/EmbeddedFile') && !str_contains($plain, '/OutputIntent'), 'kein PDF/A, kein Anhang');
    // Reihenfolge darf nichts ändern: nach einem archivierbaren PDF entsteht wieder ein einfaches.
    epMake('reihenfolge', $html);
    T::check($normalize(PdfService::getInstance()->generateFromHtml($html)) === $normalize($plain), 'auch nach generateArchival() gleich');
});

T::run('T460-80: Zeit und Speicher je PDF', static function (): void {
    $service = PdfService::getInstance();
    $html = I::renderHtml(epSnapshot(['customer' => ['name' => "Ada \u{1F600}"]]));
    $xml = __DIR__ . '/factur-x.xml';
    $rdf = PdfService::facturXRdf();
    $runs = ['plain' => static fn () => $service->generateFromHtml($html), 'archival' => static fn () => $service->generateArchival($html, $xml, $rdf)];
    $time = ['plain' => [], 'archival' => []];
    $memory = ['plain' => 0, 'archival' => 0];
    foreach ($runs as $run) {
        $run();
    }
    // Abwechselnd, damit eine Lastspitze beide trifft; der Median lässt Ausreißer weg.
    for ($i = 0; $i < 100; $i++) {
        foreach ($runs as $name => $run) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $start = hrtime(true);
            $run();
            $time[$name][] = (hrtime(true) - $start) / 1e6;
            $memory[$name] = max($memory[$name], memory_get_peak_usage() - $before);
        }
    }
    sort($time['plain']);
    sort($time['archival']);
    $extraTime = $time['archival'][50] - $time['plain'][50];
    $extraMemory = ($memory['archival'] - $memory['plain']) / 1048576;
    $line = sprintf('einfach %.0f ms, %.1f MB; PDF/A-3 %.0f ms, %.1f MB (Median und Höchstwert aus 100 Läufen)', $time['plain'][50], $memory['plain'] / 1048576, $time['archival'][50], $memory['archival'] / 1048576);
    T::info($line);
    T::check($extraTime <= 50, 'höchstens 50 ms mehr', $line);
    T::check($extraMemory <= 10, 'höchstens 10 MB mehr', $line);
});

T::run('T460-42: veraPDF und Mustang', static function () use ($epTools, $epDir): void {
    if ($epTools === '') {
        T::info('veraPDF und Mustang nicht gelaufen: Ordner mit --werkzeuge=<Ordner> oder CMS_EINVOICE_TOOLS angeben');
        echo '  Hinweis: ohne Prüfwerkzeuge, veraPDF und Mustang sind nicht gelaufen (--werkzeuge=<Ordner>)' . PHP_EOL;

        return;
    }
    $jars = ['veraPDF' => '', 'Mustang' => ''];
    if (is_dir($epTools)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($epTools, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match('/^greenfield-apps-[\d.]+\.jar$/', $file->getFilename()) === 1) {
                $jars['veraPDF'] = $file->getPathname();
            } elseif (preg_match('/^Mustang-CLI-[\d.]+\.jar$/', $file->getFilename()) === 1) {
                $jars['Mustang'] = $file->getPathname();
            }
        }
    }
    if (!T::check($jars['veraPDF'] !== '' && $jars['Mustang'] !== '', 'Ordner enthält veraPDF und Mustang', $epTools)) {
        return;
    }
    $run = static function (array $command) use ($epDir): string {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $epDir);
        if (!is_resource($process)) {
            return '';
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        return $output;
    };
    // Dazu jede Lage aus der Gruppe einvoice mit ihrem geprüften XML.
    require_once dirname(__DIR__) . '/einvoice/cases.php';
    foreach (einvCases() as $name => $snapshot) {
        $xml = dirname(__DIR__) . '/einvoice/fixtures/zugferd/' . $name . '.xml';
        $pdf = epMake('lage-' . $name, I::renderHtml($snapshot), $xml);
        T::check(epStream(epEmbedded($pdf)['file']) === file_get_contents($xml), 'T460-43: ' . $name . ', eingebettetes XML gleicht der Datei');
    }
    $samples = glob($epDir . '/*.pdf') ?: [];
    T::check(count($samples) >= 9 + count(einvCases()), 'Muster vorhanden', (string) count($samples));
    // Gegenprobe: das einfache PDF muss durchfallen, sonst prüft das Werkzeug nichts.
    $plain = $epDir . '/gegenprobe-einfach.pdf';
    file_put_contents($plain, PdfService::getInstance()->generateFromHtml(I::renderHtml(epSnapshot())));
    $report = $run(['java', '-cp', $jars['veraPDF'], 'org.verapdf.apps.GreenfieldCliWrapper', '--flavour', '3b', '--format', 'xml', ...$samples, $plain]);
    $document = new DOMDocument();
    if (!T::check($report !== '' && $document->loadXML($report, LIBXML_NONET), 'veraPDF liefert einen Bericht', substr($report, 0, 300))) {
        return;
    }
    $xpath = new DOMXPath($document);
    foreach ([...$samples, $plain] as $sample) {
        $job = '//job[item/name[contains(., "/' . basename($sample) . '")]]';
        $compliant = $xpath->evaluate('string(' . $job . '/validationReport/@isCompliant)');
        $rules = [];
        foreach ($xpath->query($job . '//rule[@status="failed"]') ?: [] as $rule) {
            $rules[] = $rule->getAttribute('clause') . '-' . $rule->getAttribute('testNumber');
        }
        T::same($sample === $plain ? 'false' : 'true', $compliant, 'veraPDF, PDF/A-3b: ' . basename($sample) . ($rules !== [] ? ' (' . implode(', ', $rules) . ')' : ''));
    }
    unlink($plain);

    // Mustang prüft Anhang, XMP und XML zusammen; ein Muster genügt, weil alle dasselbe XML tragen.
    $report = $run(['java', '-jar', $jars['Mustang'], '--disable-file-logging', '--action', 'validate', '--source', $epDir . '/normalfall.pdf']);
    preg_match_all('#<summary status="(\w+)"#', $report, $status);
    T::check($status[1] !== [] && array_unique($status[1]) === ['valid'], 'Mustang: PDF, XMP und XML gültig', substr($report, 0, 3000));
    $extracted = $epDir . '/mustang.xml';
    $run(['java', '-jar', $jars['Mustang'], '--disable-file-logging', '--action', 'extract', '--source', $epDir . '/zeichen-fremd.pdf', '--out', $extracted]);
    T::same(hash_file('sha256', __DIR__ . '/factur-x.xml'), is_file($extracted) ? hash_file('sha256', $extracted) : '', 'T460-43: Mustang löst dieselben Bytes aus dem PDF');
    @unlink($extracted);
});

T::finish();
