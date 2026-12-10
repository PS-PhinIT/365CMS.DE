<?php
/**
 * Audit 4.2.0 (AP-13, Punkt 13.3, Nachtrag 08.12.2026): Einstellungen mit modul-eigenem Speicherweg haben Leser und
 * Oberfläche. Performance-Seite zeigt WebP/EXIF aus den Medien-Einstellungen, tote Optionen bleiben entfernt, jede
 * Customizer-Option des Standard-Themes wird gelesen. Ohne Datenbank. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-13 / 13.3: Performance → Medien zeigt WebP/EXIF aus den Medien-Einstellungen, nicht den alten Spiegel', static function (): void {
    require_once ABSPATH . 'admin/modules/seo/PerformanceModule.php';
    $apply = new ReflectionMethod('PerformanceModule', 'applyMediaUploadFlags');
    $stored = ['perf_webp_uploads' => '1', 'perf_strip_exif' => '1', 'perf_lazy_loading' => '1'];
    $result = $apply->invoke(null, $stored, ['auto_webp' => false, 'strip_exif' => false]);
    T::same(['perf_webp_uploads' => '0', 'perf_strip_exif' => '0', 'perf_lazy_loading' => '1'], $result, 'gespeicherter Spiegel „an“, Medien „aus“ → Anzeige „aus“');
    T::same($stored, $apply->invoke(null, $stored, []), 'Medien-Einstellungen ohne die Schlüssel → gespeicherte Werte bleiben');

    $source = (string) file_get_contents(ABSPATH . 'admin/modules/seo/PerformanceModule.php');
    preg_match('/private function getSettings\(\): array\s*\{.*?\n    \}\n/s', $source, $m);
    $body = $m[0] ?? '';
    T::check(str_contains($body, 'self::applyMediaUploadFlags($settings, MediaService::getInstance()->getSettings())'), 'getSettings() übernimmt die Medien-Werte');
    T::check(!str_contains($body, 'foundKeys'), 'nicht nur, wenn der Spiegel noch nie gespeichert wurde');
});

T::run('AP-13 / 13.3: tote Option allow_export_excel (kein Excel-Export) ist entfernt', static function (): void {
    foreach (['admin/modules/tables/TablesModule.php', 'core/Services/SiteTable/SiteTableTemplateRegistry.php', 'core/Services/SiteTable/SiteTableTableRenderer.php'] as $file) {
        T::check(!str_contains((string) file_get_contents(ABSPATH . $file), 'allow_export_excel'), $file . ': ohne allow_export_excel');
    }
    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/admin/pages-posts/TABLES.md');
    T::check(!str_contains($doc, '<csv\|json\|excel>'), 'Doku verspricht keinen Excel-Export');
});

T::run('AP-13 / 13.3: jede Customizer-Option in theme.json des Standard-Themes hat einen Leser', static function (): void {
    $themeDir = ABSPATH . 'themes/cms-default/';
    $config = json_decode((string) file_get_contents($themeDir . 'theme.json'), true);
    $sections = is_array($config['customization'] ?? null) ? $config['customization'] : [];
    T::check($sections !== [], 'theme.json hat Customizer-Abschnitte');

    $code = '';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($themeDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $entry) {
        $path = str_replace('\\', '/', $entry->getPathname());
        // admin/ ist die Oberfläche, includes/theme-*.php wird nicht eingebunden (doppelte Hilfsfunktionen)
        if ($entry->getExtension() !== 'php' || str_contains($path, '/cms-default/admin/') || str_contains($path, '/cms-default/includes/')) {
            continue;
        }
        $code .= (string) file_get_contents($entry->getPathname());
    }

    $missing = [];
    foreach ($sections as $section => $definition) {
        foreach (array_keys(is_array($definition['settings'] ?? null) ? $definition['settings'] : []) as $key) {
            if (!str_contains($code, "'" . $key . "'")) {
                $missing[] = $section . '.' . $key;
            }
        }
    }
    T::same([], $missing, 'Optionen ohne Leser im Theme');
});
