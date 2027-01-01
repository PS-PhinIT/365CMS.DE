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
        // admin/ ist die Oberfläche (die nie eingebundenen includes/theme-*.php sind seit 4.2.13 entfernt, AP-13.5)
        if ($entry->getExtension() !== 'php' || str_contains($path, '/cms-default/admin/')) {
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

T::run('AP-13 / 13.3 (13.12.2026, INFO-3): jede Customizer-Option in theme.json hat ein Feld in der Oberfläche', static function (): void {
    $themeDir = ABSPATH . 'themes/cms-default/';
    $json = json_decode((string) file_get_contents($themeDir . 'theme.json'), true);
    $sections = is_array($json['customization'] ?? null) ? $json['customization'] : [];
    $ui = (function () use ($themeDir): array {
        return require $themeDir . 'admin/customizer/config.php';
    })();
    // Bewusst ohne Feld: layout.show_sidebar ist nur Rückfall für früher gespeicherte Werte (functions.php).
    $intentional = ['layout.show_sidebar'];
    $missing = [];
    foreach ($sections as $section => $definition) {
        foreach (array_keys(is_array($definition['settings'] ?? null) ? $definition['settings'] : []) as $key) {
            if (!isset($ui[$section]['sections'][$key]) && !in_array($section . '.' . $key, $intentional, true)) {
                $missing[] = $section . '.' . $key;
            }
        }
    }
    T::same([], $missing, 'Optionen aus theme.json ohne Feld im Customizer');
    T::check(!isset($sections['contact']), 'theme.json ohne Abschnitt „contact“ (Kontaktangaben liegen in Einstellungen › Allgemein)');
    T::same('checkbox', $ui['footer']['sections']['show_footer_menu_area']['type'] ?? null, 'footer.show_footer_menu_area als Schalter');
    foreach (['widget_title', 'widget_desc', 'widget_btn_text'] as $key) {
        T::check(isset($ui['newsletter']['sections'][$key]), 'newsletter.' . $key . ' im Customizer');
    }
});

T::run('AP-13 / 13.3 (13.12.2026, INFO-2): Kontaktangaben haben Oberfläche und Schreiber', static function (): void {
    $module = (string) file_get_contents(ABSPATH . 'admin/modules/settings/SettingsModule.php');
    $view = (string) file_get_contents(ABSPATH . 'admin/views/settings/general.php');
    foreach (['contact_email', 'contact_email_display', 'contact_phone', 'contact_address', 'contact_hours'] as $key) {
        // E-Mail-Felder laufen seit 4.4.4 über eine Variable, damit Ungültiges den alten Wert behält.
        T::check(preg_match("/(?:'" . $key . "'\s*=>|\\\$contactEmail(?:Display)? =)\s*self::contact(?:Email|Text)\(\\\$post\['" . $key . "'\]/", $module) === 1, $key . ': wird beim Speichern bereinigt geschrieben');
        T::check(preg_match("/'" . $key . "'\s*=>\s*\\\$settings\['" . $key . "'\]/", $module) === 1, $key . ': in getData()');
        T::check(str_contains($view, 'name="' . $key . '"') && str_contains($view, 'for="fld-' . $key . '"'), $key . ': Feld mit Beschriftung in Einstellungen › Allgemein');
    }
    T::check(preg_match("/SETTINGS_KEYS = \[.*'contact_email', 'contact_email_display', 'contact_phone', 'contact_address', 'contact_hours'/s", $module) === 1, 'Kontakt-Schlüssel werden geladen (SETTINGS_KEYS)');

    require_once ABSPATH . 'admin/modules/settings/SettingsModule.php';
    $email = [\CMS\Admin\Modules\Settings\SettingsModule::class, 'contactEmail'];
    $text = [\CMS\Admin\Modules\Settings\SettingsModule::class, 'contactText'];
    if (!class_exists(\CMS\Admin\Modules\Settings\SettingsModule::class, false)) {
        foreach (get_declared_classes() as $class) {
            if (str_ends_with($class, '\\SettingsModule') || $class === 'SettingsModule') {
                $email = [$class, 'contactEmail'];
                $text = [$class, 'contactText'];
            }
        }
    }
    T::same('kontakt@example.test', $email(' kontakt@example.test '), 'gültige Adresse bleibt (ohne Leerraum)');
    T::same('', $email('kein-mail"><script>'), 'ungültige Adresse wird leer');
    T::same('', $email(['a@b.de']), 'Array wird leer');
    T::same('+49 30 123', $text("+49\t30\n<b>123</b>", 60, false), 'Telefon: Tags weg, Leerraum einzeilig');
    T::same("Straße 1\n12345 Ort", $text("Straße 1\r\n12345\t<b>Ort</b>\x07", 500, true), 'Anschrift: Zeilenumbruch bleibt, Tags und Steuerzeichen weg');
    T::same(500, mb_strlen($text(str_repeat('ä', 900), 500, true)), 'Anschrift auf 500 Zeichen begrenzt');
});

T::run('AP-13 / 13.3 (13.12.2026, INFO-3): Knowledgebase-Schalter „strukturierte Daten“ hat Oberfläche', static function (): void {
    $repo = (string) file_get_contents(ABSPATH . 'core/Services/Knowledgebase/Repository/EntryRepository.php');
    T::check(substr_count($repo, "'enable_structured_data',") >= 2, 'enable_structured_data als Schalter des Reiters „Allgemein“ gespeichert');
    $view = (string) file_get_contents(ABSPATH . 'admin/views/knowledgebase/settings.php');
    T::check(str_contains($view, "\$kbSwitch('enable_structured_data'"), 'Schalter in den Knowledgebase-Einstellungen');
    foreach (['de', 'en'] as $lang) {
        T::check(str_contains((string) file_get_contents(ABSPATH . 'lang/' . $lang . '.yaml'), '"knowledgebase.admin.set_structured_data":'), 'Sprachschlüssel ' . $lang);
    }
});

T::run('AP-13 / 13.3 (13.12.2026): Plugin cms-importer setzt allow_export_excel nicht mehr; Version überall gleich (3.2.6 seit 4.5.1)', static function (): void {
    $dir = ABSPATH . 'plugins/cms-importer/';
    T::check(!str_contains((string) file_get_contents($dir . 'includes/class-xml-parser.php'), 'allow_export_excel'), 'Tabellen-Import ohne allow_export_excel');
    $main = (string) file_get_contents($dir . 'cms-importer.php');
    $update = json_decode((string) file_get_contents($dir . 'update.json'), true);
    preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $main, $h);
    preg_match("/define\('CMS_IMPORTER_VERSION', '([^']+)'\)/", $main, $c);
    T::same('3.2.6', $h[1] ?? null, 'Plugin-Kopf 3.2.6');
    T::same('3.2.6', $c[1] ?? null, 'Konstante 3.2.6');
    T::same('3.2.6', $update['version'] ?? null, 'update.json 3.2.6');
    T::check(isset($update['changelog']['3.1.1'], $update['changelog']['3.2.0'], $update['changelog']['3.2.1'], $update['changelog']['3.2.2'], $update['changelog']['3.2.3'], $update['changelog']['3.2.4'], $update['changelog']['3.2.5'], $update['changelog']['3.2.6']), 'Changelog-Einträge 3.1.1 und 3.2.0 bis 3.2.6');
    $docs = ['DOC/admin/plugins/PLUGINS.md', 'DOC/core/STATUS.md'];
    foreach ($docs as $doc) {
        $text = (string) file_get_contents(dirname(ABSPATH) . '/' . $doc);
        T::check(str_contains($text, '3.2.6') && !preg_match('/cms-importer`? (\()?3\.(?:1\.1|2\.0|2\.[12345])/', $text), $doc . ': Version 3.2.6');
    }
});
