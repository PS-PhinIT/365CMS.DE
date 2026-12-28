<?php
/**
 * Audit 4.3.6 REFS-24 (AP-436-05): keine Core-Sonderwege für Plugins und Themes, die es weder im Repository noch im
 * Marktplatz gibt; stattdessen generische Erweiterungspunkte.
 *
 *  - Filter `cms_csrf_exempt_public_routes`: CSRF-freie Plugin-Route nur mit Prüfung durch das Plugin (Verhalten);
 *  - Filter `cms_plugin_admin_page_fallback`: Plugin-Adminseite ohne eigenen Menüeintrag (Verhalten);
 *  - Quelltextprüfung: jedes `class_exists()`/`function_exists()` und jede globale Plugin-Klasse (`\CMS_…::class`) im Core
 *    nennt einen Bezeichner, den CMS/ oder ein Paket unter RELEASE/PUBLIC definiert (Ausnahmen: PHP-Erweiterungen);
 *    jeder Filter, den der Core registriert, wird irgendwo angewendet.
 *
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Router;
use CMS\Routing\AdminRouter;

T::run('REFS-24: CSRF-freie Plugin-Routen nur über den Filter und mit Prüfung durch das Plugin', static function (): void {
    $router = (new ReflectionClass(Router::class))->newInstanceWithoutConstructor();
    $check = new ReflectionMethod(Router::class, 'isPluginVerifiedPublicRequest');
    T::same('cms_csrf_exempt_public_routes', Router::CSRF_EXEMPT_ROUTES_FILTER, 'Filtername');
    T::check($check->invoke($router, '/lizenzen', 'POST') === false, 'ohne registrierten Filter: keine Ausnahme');

    $calls = [];
    $filter = static function (array $routes) use (&$calls): array {
        $routes[] = ['path' => '/lizenzen/', 'verify' => static function (string $uri, string $method) use (&$calls): bool {
            $calls[] = $method . ' ' . $uri;

            return ($_POST['signatur'] ?? '') === 'gültig';
        }];
        $routes[] = ['path' => '/', 'verify' => static fn (): bool => true];
        $routes[] = ['path' => '/kaputt', 'verify' => static function (): bool {
            throw new RuntimeException('Prüfer defekt');
        }];
        $routes[] = ['path' => '/weich', 'verify' => static fn (): string => 'ja'];
        $routes[] = ['path' => '/ohne-pruefer'];

        return $routes;
    };
    Hooks::addFilter(Router::CSRF_EXEMPT_ROUTES_FILTER, $filter);
    try {
        $_POST = ['signatur' => 'gültig'];
        T::check($check->invoke($router, '/lizenzen', 'POST') === true, 'Route des Plugins mit gültiger Signatur: ausgenommen');
        T::same(['POST /lizenzen'], $calls, 'Prüfer erhält Pfad und Methode');
        T::check($check->invoke($router, '/lizenzen/eu-vergleich', 'POST') === false, 'nur der genannte Pfad, keine Unterpfade');
        T::check($check->invoke($router, '/andere', 'POST') === false, 'andere Pfade unverändert');
        $_POST = ['signatur' => 'falsch'];
        T::check($check->invoke($router, '/lizenzen', 'POST') === false, 'Signatur ungültig: CSRF-Prüfung des Cores bleibt');
        T::check($check->invoke($router, '/', 'POST') === false, 'Startseite lässt sich nicht ausnehmen');
        T::check($check->invoke($router, '/kaputt', 'POST') === false, 'Ausnahme im Prüfer: nicht ausgenommen');
        T::check($check->invoke($router, '/weich', 'POST') === false, 'Prüfer muss genau true liefern');
        T::check($check->invoke($router, '/ohne-pruefer', 'POST') === false, 'Eintrag ohne Prüfer wird ignoriert');
    } finally {
        $_POST = [];
        Hooks::removeFilter(Router::CSRF_EXEMPT_ROUTES_FILTER, $filter);
    }
});

T::run('REFS-24: Plugin-Adminseite ohne Menüeintrag über den Filter cms_plugin_admin_page_fallback', static function (): void {
    $router = (new ReflectionClass(AdminRouter::class))->newInstanceWithoutConstructor();
    $resolve = new ReflectionMethod(AdminRouter::class, 'resolvePluginAdminFallback');
    T::same('cms_plugin_admin_page_fallback', AdminRouter::PLUGIN_ADMIN_FALLBACK_FILTER, 'Filtername');
    T::same(null, $resolve->invoke($router, 'cms-365netm365azure', 'azure-dashboard'), 'früherer M365-Sonderweg: ohne Plugin kein Treffer');

    $render = static fn (): string => 'ok';
    $filter = static function (mixed $fallback, string $plugin, string $page) use ($render): mixed {
        if ($plugin === 'mein-plugin' && $page === 'bericht') {
            return ['title' => 'Bericht', 'callback' => $render];
        }
        if ($plugin === 'mein-plugin' && $page === 'kaputt') {
            return ['title' => 'Kaputt', 'callback' => 'gibt_es_nicht_12345'];
        }

        return $fallback;
    };
    Hooks::addFilter(AdminRouter::PLUGIN_ADMIN_FALLBACK_FILTER, $filter, 10);
    try {
        T::same(['title' => 'Bericht', 'callback' => $render], $resolve->invoke($router, 'mein-plugin', 'bericht'), 'Seite aus dem Filter');
        T::same(null, $resolve->invoke($router, 'mein-plugin', 'kaputt'), 'nicht aufrufbarer Rückruf wird verworfen');
        T::same(null, $resolve->invoke($router, 'mein-plugin', 'andere'), 'andere Seiten unverändert');
    } finally {
        Hooks::removeFilter(AdminRouter::PLUGIN_ADMIN_FALLBACK_FILTER, $filter, 10);
    }
});

T::run('REFS-24: Core prüft nur Klassen und Funktionen, die CMS oder ein Marktplatzpaket definiert', static function (): void {
    $root = dirname(ABSPATH) . '/';
    $sources = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $sources[substr($file->getPathname(), strlen($root))] = (string) file_get_contents($file->getPathname());
        }
    }
    $packages = [];
    foreach (glob($root . 'RELEASE/PUBLIC/{plugins,themes}/*/*.zip', GLOB_BRACE) ?: [] as $zipFile) {
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            continue;
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_ends_with($name, '.php')) {
                $packages[basename($zipFile) . '#' . $name] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();
    }
    if (!T::check($packages !== [], 'Marktplatzpakete unter RELEASE/PUBLIC lesbar (' . count($packages) . ' PHP-Dateien)')) {
        return;
    }

    $classes = [];
    $functions = [];
    $applied = [];
    foreach ($sources + $packages as $source) {
        if (preg_match_all('/\b(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/', $source, $m) > 0) {
            foreach ($m[1] as $name) {
                $classes[strtolower($name)] = true;
            }
        }
        if (preg_match_all('/\bfunction\s+&?\s*([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $source, $m) > 0) {
            foreach ($m[1] as $name) {
                $functions[strtolower($name)] = true;
            }
        }
        if (preg_match_all('/\b(?:applyFilters|apply_filters)\(\s*([\'"])([^\'"]+)\1/', $source, $m) > 0) {
            foreach ($m[2] as $name) {
                $applied[$name] = true;
            }
        }
    }

    // PHP-Erweiterungen und SAPI-Funktionen, die es im Testprozess nicht geben muss.
    $platform = ['apcu_cache_info', 'apcu_clear_cache', 'apcu_delete', 'apcu_enabled', 'apcu_fetch', 'apcu_store', 'apcuiterator',
        'fastcgi_finish_request', 'litespeed_finish_request', 'getloadavg', 'imageavif', 'cms\\ops\\'];
    // Audit 4.3.6 REFS-13 (AP-436-21): Sicherheits-Audit des Kontakt-Plugins, wird dort entfernt.
    $foreignPending = ['cms_contact_frontend' => 'admin/modules/security/SecurityAuditModule.php'];

    $missing = [];
    foreach ($sources as $file => $source) {
        if (str_starts_with($file, 'CMS/assets/')) {
            continue;
        }
        $code = (string) preg_replace('~/\*.*?\*/|(?<![:\'"])//[^\n]*~s', '', $source);
        preg_match_all('/\b(class_exists|function_exists|interface_exists)\(\s*(?:\'([^\']+)\'|"([^"]+)"|\\\\?([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::class)/', $code, $hits, PREG_SET_ORDER);
        preg_match_all('/\\\\(CMS_[A-Za-z0-9_]+)::class/', $code, $globalRefs, PREG_SET_ORDER);
        foreach ($globalRefs as $ref) {
            $hits[] = ['', 'class_exists', '', '', $ref[1]];
        }
        foreach ($hits as $hit) {
            $id = ltrim(str_replace('\\\\', '\\', ($hit[2] ?? '') ?: (($hit[3] ?? '') ?: ($hit[4] ?? ''))), '\\');
            $lower = strtolower($id);
            if (in_array($lower, $platform, true) || (isset($foreignPending[$lower]) && str_ends_with($file, $foreignPending[$lower]))) {
                continue;
            }
            if ($hit[1] === 'function_exists') {
                $known = function_exists($id) || isset($functions[$lower]);
            } else {
                $short = substr($lower, (int) strrpos('\\' . $lower, '\\'));
                $known = class_exists($id, false) || interface_exists($id, false) || isset($classes[$short]);
            }
            if (!$known) {
                $missing[] = $id . ' (' . $file . ')';
            }
        }
    }
    $missing = array_values(array_unique($missing));
    T::same([], $missing, 'keine Prüfung auf Klassen oder Funktionen, die weder CMS noch ein Marktplatzpaket definiert');

    $unapplied = [];
    foreach ($sources as $file => $source) {
        if (!str_starts_with($file, 'CMS/core/')) {
            continue;
        }
        preg_match_all('/Hooks::addFilter\(\s*([\'"])([^\'"]+)\1/', $source, $m);
        foreach ($m[2] as $tag) {
            if (!isset($applied[$tag])) {
                $unapplied[] = $tag . ' (' . $file . ')';
            }
        }
    }
    T::same([], array_values(array_unique($unapplied)), 'jeder vom Core registrierte Filter wird angewendet (kein totes phinit_head_meta_data)');

    $code = '';
    foreach ($sources as $file => $source) {
        if (!str_starts_with($file, 'CMS/assets/')) {
            $code .= (string) preg_replace('~/\*.*?\*/|(?<![:\'"])//[^\n]*~s', '', $source);
        }
    }
    foreach (['CMS_M365LIC_', 'CMS_M365Azure_', 'CMS_M365Landing_', 'CMS_M365MATRICES_', 'phinit_head_meta_data', 'phinit_customizer', 'phinit_format_date', 'phinit_reading_time', 'phinit_toggle_favorite', 'phinit_favorite_'] as $identifier) {
        T::check(!str_contains($code, $identifier), 'Sonderweg entfernt: ' . $identifier);
    }
});
