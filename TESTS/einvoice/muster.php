<?php
/**
 * Schreibt die Muster unter fixtures/ neu. Danach muss abnahme.php mit den amtlichen Prüfregeln laufen, sonst belegen die Muster nichts.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/einvoice/muster.php
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use CMS\Services\Payments\EInvoice\CiiBuilder;
use CMS\Services\Payments\EInvoice\EInvoiceProfile;

$files = [];
foreach (EInvoiceProfile::FORMATS as $format) {
    foreach (einvCases() as $name => $snapshot) {
        $files[$format . '/' . $name . '.xml'] = CiiBuilder::build($snapshot, $format);
    }
}
foreach (array_keys(einvCounterSamples()) as $name) {
    $files['ungueltig/' . $name . '.xml'] = einvCounterSample($name);
}

$changed = 0;
foreach ($files as $file => $xml) {
    $path = __DIR__ . '/fixtures/' . $file;
    if (!is_file($path) || file_get_contents($path) !== $xml) {
        file_put_contents($path, $xml);
        echo '  neu   ' . $file . PHP_EOL;
        $changed++;
    }
}
foreach (glob(__DIR__ . '/fixtures/*/*.xml') ?: [] as $path) {
    $file = basename(dirname($path)) . '/' . basename($path);
    if (!isset($files[$file])) {
        echo '  ohne Lage, bitte löschen: ' . $file . PHP_EOL;
    }
}
echo count($files) . ' Muster, ' . $changed . ' geändert.' . ($changed > 0 ? ' Jetzt TESTS/einvoice/abnahme.php ausführen.' : '') . PHP_EOL;
