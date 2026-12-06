<?php
/**
 * Audit 4.2.0 (AP-20, Punkt 20.2): Alle CSV-Exporte schützen Zellen über CsvExchange::sanitizeCell() gegen Formel-Injection,
 * auch bei führenden Leerzeichen und Vollbreiten-Zeichen. Vorher prüften die Exporte für Formulareinsendungen,
 * Newsletter-Abonnenten und Download-Statistik nur das erste Zeichen. Ohne Datenbank.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-20 / 20.2: CsvExchange::sanitizeCell entschärft Formeln in allen Schreibweisen', static function (): void {
    foreach (['=1+1', '+1', '-2+3', '@SUM(A1)', " =HYPERLINK(\"https://evil.test\")", "\t=1", "\r=1", "\n=1", '＝1+1', '＋1', '－1', '＠SUM(A1)', '  ＝1'] as $value) {
        $cell = \CMS\Services\CsvExchange::sanitizeCell($value);
        T::check(str_starts_with($cell, "\t"), 'entschärft: ' . json_encode($value, JSON_UNESCAPED_UNICODE), json_encode($cell, JSON_UNESCAPED_UNICODE));
    }
    foreach (['Name', 'a=b', '42', 'max@example.test', ''] as $value) {
        T::same($value, \CMS\Services\CsvExchange::sanitizeCell($value), 'unverändert: ' . json_encode($value));
    }
});

T::run('AP-20 / 20.2: CSV-Exporte nutzen die zentrale Prüfung statt eigener Varianten', static function (): void {
    $files = [
        'admin/modules/forms/FormSubmissionsModule.php',
        'admin/modules/newsletter/NewsletterModule.php',
        'admin/modules/downloads/DownloadsModule.php',
        'core/Services/SiteTable/SiteTableTableRenderer.php',
        'core/Services/CsvExchange.php',
    ];
    foreach ($files as $file) {
        $source = (string) file_get_contents(ABSPATH . $file);
        T::check(str_contains($source, 'sanitizeCell('), $file . ': nutzt sanitizeCell()');
        T::check(preg_match('/in_array\(\$\w+\[0\],\s*\[\'=\'|preg_match\(\'\/\^\[=\+/', $source) !== 1, $file . ': keine eigene Erstzeichen-Prüfung');
    }

    // Jede Datei mit fputcsv() ist oben erfasst oder hat eine eigene, gleichwertige Prüfung (OrdersModule).
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $entry) {
        $path = str_replace('\\', '/', substr($entry->getPathname(), strlen(ABSPATH)));
        if ($entry->getExtension() !== 'php' || str_starts_with($path, 'assets/') || str_starts_with($path, 'vendor/')) {
            continue;
        }
        if (str_contains((string) file_get_contents($entry->getPathname()), 'fputcsv(')) {
            $found[] = $path;
        }
    }
    sort($found);
    $known = array_merge($files, ['admin/modules/subscriptions/OrdersModule.php']);
    sort($known);
    T::same($known, $found, 'alle CSV-Schreiber bekannt');

    $orders = (string) file_get_contents(ABSPATH . 'admin/modules/subscriptions/OrdersModule.php');
    T::check(str_contains($orders, "preg_match('/^\\s*([=\\+\\-@\\t\\r\\n]|[＝＋－＠])/u'"), 'OrdersModule: gleichwertige Prüfung wie CsvExchange');
});
