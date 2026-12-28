<?php
/**
 * Audit 4.3.6 DEPS-02: Dompdf liest keine Bilder aus dem privaten Speicher (`ABSPATH/private/…`).
 *
 * Zwei Schichten: `localizeSameOriginImages()` entfernt jedes `<img>`, das nicht auf eine Datei unter `uploads/` oder
 * `assets/` zeigt, und der Dompdf-chroot umfasst nur noch diese beiden Verzeichnisse statt der ganzen Installation.
 * Legt kurzzeitig `CMS/private/cms-test-…/` und `CMS/uploads/cms-test-….png` an und räumt sie wieder ab.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('Audit 4.3.6 DEPS-02: PDF bettet keine Bilder aus private/ ein, Bilder aus uploads/ weiter', static function (): void {
    if (!is_file(ABSPATH . 'assets/dompdf/src/Dompdf.php') || !function_exists('imagecreatetruecolor')) {
        T::info('Dompdf oder GD fehlt – übersprungen');

        return;
    }
    $pdf = \CMS\Services\PdfService::getInstance();
    if (!$pdf->isAvailable()) {
        T::info('Dompdf nicht ladbar – übersprungen');

        return;
    }

    $token = 'cms-test-' . bin2hex(random_bytes(4));
    $privateCreated = !is_dir(ABSPATH . 'private');
    $privateDir = ABSPATH . 'private/' . $token;
    $uploadFile = ABSPATH . 'uploads/' . $token . '.png';
    @mkdir($privateDir, 0755, true);
    $image = imagecreatetruecolor(40, 40);
    imagefilledrectangle($image, 0, 0, 39, 39, (int) imagecolorallocate($image, 200, 30, 30));
    imagepng($image, $privateDir . '/secret.png');
    imagepng($image, $uploadFile);

    $images = static fn (string $bytes): int => substr_count($bytes, '/Subtype /Image');
    $render = static fn (string $body): string => $pdf->generateFromHtml($pdf->wrapTemplate('Probe', '<p>Text</p>' . $body));

    // Im Web-Request ist das Arbeitsverzeichnis CMS/ (index.php); relative Pfade löst Dompdf dagegen auf.
    $cwd = (string) getcwd();
    chdir(ABSPATH);
    try {
        T::same(0, $images($render('')), 'Ausgangslage: ohne <img> kein Bild im PDF');
        foreach ([
            'relativ' => 'private/' . $token . '/secret.png',
            'dot' => './private/' . $token . '/secret.png',
            'absolut' => '/private/' . $token . '/secret.png',
        ] as $label => $src) {
            T::same(0, $images($render('<img src="' . $src . '" alt="a">')), 'privates Bild (' . $label . ': ' . $src . ') wird nicht eingebettet');
        }
        T::check($images($render('<img src="/uploads/' . $token . '.png" alt="a">')) >= 1, 'Bild aus /uploads/ wird weiter eingebettet');

        // Nachprüfung: `src=` in einem anderen Attributwert ist kein src, und das Ersetzen bricht nicht aus `alt` aus.
        $localize = new ReflectionMethod(\CMS\Services\PdfService::class, 'localizeSameOriginImages');
        $attributesOf = static function (string $html): array {
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
            $result = [];
            foreach ($document->querySelectorAll('img') as $img) {
                $attributes = [];
                foreach ($img->attributes as $attribute) {
                    $attributes[$attribute->name] = $attribute->value;
                }
                ksort($attributes);
                $result[] = $attributes;
            }

            return $result;
        };
        $upload = '/uploads/' . $token . '.png';
        $localUpload = (string) realpath($uploadFile);
        $alt = 'a src=' . $upload . ' width=900 style=border:9px';
        T::same(
            [['alt' => $alt, 'src' => $localUpload]],
            $attributesOf($localize->invoke($pdf, '<img alt="' . $alt . '" src="' . $upload . '">')),
            'alt mit „src=…“: genau alt und src, alt unverändert, src lokalisiert'
        );
        T::same(
            [['alt' => $alt, 'src' => $localUpload]],
            $attributesOf($localize->invoke($pdf, (string) (new ReflectionMethod(\CMS\Services\PdfService::class, 'sanitizeHtml'))->invoke($pdf, '<img alt="' . $alt . '" src="' . $upload . '">'))),
            'dasselbe nach dem Purifier (Speicherpfad von generateFromHtml)'
        );
        T::same(
            [],
            $attributesOf($localize->invoke($pdf, '<img alt="x src=' . $upload . '" src="/private/' . $token . '/secret.png">')),
            'src aus dem alt-Text macht ein privates Bild nicht zulässig'
        );
        T::same(
            [['alt' => "q'r", 'src' => $localUpload, 'title' => 't>u']],
            $attributesOf($localize->invoke($pdf, "<IMG title='t>u' SRC=" . $upload . ' src="/private/x.png" srcset="/private/y.png 2x" alt="q\'r"/>')),
            'Großschreibung, Werte ohne Anführungszeichen, doppeltes src (das erste gilt), srcset entfällt'
        );

        // chroot direkt, ohne die Lokalisierung: Dompdf darf den Dateipfad im privaten Speicher nicht öffnen.
        $create = new ReflectionMethod(\CMS\Services\PdfService::class, 'createInstance');
        $dompdf = $create->invoke($pdf);
        $chroot = (array) $dompdf->getOptions()->getChroot();
        $root = rtrim((string) realpath(ABSPATH), DIRECTORY_SEPARATOR);
        T::check(!in_array($root, array_map(static fn ($dir): string => rtrim((string) $dir, DIRECTORY_SEPARATOR), $chroot), true), 'chroot umfasst nicht die ganze Installation', implode(', ', $chroot));
        T::same([realpath(ABSPATH . 'uploads'), realpath(ABSPATH . 'assets')], array_values($chroot), 'chroot = uploads/ und assets/');
        $dompdf->loadHtml('<html><body><p>x</p><img src="' . realpath($privateDir . '/secret.png') . '"></body></html>');
        $dompdf->render();
        T::same(0, $images((string) $dompdf->output()), 'Dompdf öffnet den absoluten Pfad im privaten Speicher nicht (chroot)');
    } finally {
        chdir($cwd);
        @unlink($privateDir . '/secret.png');
        @rmdir($privateDir);
        if ($privateCreated) {
            @rmdir(ABSPATH . 'private');
        }
        @unlink($uploadFile);
    }
});
