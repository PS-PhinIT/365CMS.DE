<?php
/**
 * Öffentliche Assets: Minimieren von CSS und JavaScript (AssetOptimizerService) und verzögertes Laden im Standard-Theme.
 *
 * Teil 1 (immer): Ausgabe des Minimierers. Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Blog-Übersicht per HTTP.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/frontend-assets/run.php [-v]
 */

declare(strict_types=1);

$work = sys_get_temp_dir() . '/cms-tests-assets-' . getmypid();
mkdir($work . '/themes/t/css', 0777, true);
define('ABSPATH', $work . '/');
define('SITE_URL', 'https://example.test');
$core = dirname(__DIR__, 2) . '/CMS/core/';
require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once $core . 'Http/ReadOnlyMode.php';
require_once $core . 'Services/AdminAssetMinifier.php';
require_once $core . 'Services/AssetOptimizerService.php';

use CMS\Services\AssetOptimizerService;

register_shutdown_function(static function () use ($work): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($work);
});

$optimize = static function (string $type, string $source, string $name = 'css/style') use ($work): array {
    $service = AssetOptimizerService::instance();
    (new ReflectionProperty(AssetOptimizerService::class, 'settingsCache'))->setValue($service, ['perf_minify_css' => '1', 'perf_minify_js' => '1']);
    $file = $work . '/themes/t/' . $name . '.' . $type;
    file_put_contents($file, $source);
    $url = $service->getAssetUrl($file, 'https://example.test/cms/themes/t/' . $name . '.' . $type, $type);
    $path = $work . '/' . ltrim((string) parse_url($url, PHP_URL_PATH), '/');

    return [$url, str_contains($url, '/cache/optimized-assets/') ? (string) file_get_contents($path) : null];
};

T::run('CSS: Rechenausdrücke, Selektoren und Verweise bleiben gültig', static function () use ($optimize): void {
    [, $css] = $optimize('css', "/* Kopf */\n.a { width: calc(100% + 4px); margin: calc(1rem - 2px) }\n.b :hover , .c > .d { color: red ; }\n.e { background: url(../img/x.png) }\n.f { background: url(\"/fest.png\") url('data:image/png;base64,AA=='); content: \"a : b\" }\n@import \"teil.css\";\n@media (min-width: 40rem) and (max-width: 60rem) { .g { top: 0 } }");
    foreach (['calc(100% + 4px)', 'calc(1rem - 2px)', '.b :hover', 'url(/cms/themes/t/css/../img/x.png)', 'url("/fest.png")', "url('data:image/png;base64,AA==')", '"a : b"', '"/cms/themes/t/css/teil.css"', ') and ('] as $needle) {
        T::check(str_contains((string) $css, $needle), 'enthält ' . $needle, (string) $css);
    }
    T::check(!str_contains((string) $css, 'Kopf') && !str_contains((string) $css, "\n."), 'Kommentare und Umbrüche entfernt');
});

T::run('JavaScript: Verhalten bleibt gleich, Module bleiben im Original', static function () use ($optimize, $work): void {
    [, $js] = $optimize('js', "var a = 1 // Kommentar\nvar b = 2\nvar r = /[/'\"]  x/.test(\"/  x\") // Regex\nvar t = `zwei  Leerzeichen\n// kein Kommentar`\nout = [a + b, r, t.length, a + +b]\n", 'skript');
    file_put_contents($work . '/pruef.js', "var out;\n" . $js . "\nconsole.log(JSON.stringify(out));");
    $node = trim((string) shell_exec('command -v node'));
    if ($node !== '') {
        T::same('[3,true,35,3]', trim((string) shell_exec($node . ' ' . escapeshellarg($work . '/pruef.js') . ' 2>&1')), 'ausgeführtes Ergebnis');
    }
    T::check(!str_contains((string) $js, 'Regex'), 'Kommentare entfernt');
    [$url, $module] = $optimize('js', "import { x } from './x.js';\nx();\n", 'modul');
    T::check($module === null && str_contains($url, '/themes/t/modul.js'), 'ES-Modul wird nicht verschoben', $url);
});

if (!LiveSite::configured()) {
    T::info('Teil 2 ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('assets');
T::run('Blog-Übersicht: erstes Bild sofort, weitere verzögert, Schalter wirkt', static function () use ($site): void {
    $pdo = $site->pdo();
    for ($n = 1; $n <= 4; $n++) {
        $pdo->exec("INSERT INTO cms_posts (title, slug, content, status, author_id, featured_image, published_at) VALUES ('Beitrag {$n}', 'beitrag-{$n}', '', 'published', 1, '/assets/images/365CMS.DE-LOGO.png', NOW() - INTERVAL {$n} HOUR)");
    }
    $images = static function () use ($site): array {
        $body = $site->request('/blog')['body'];
        preg_match_all('/<img[^>]*alt="Beitrag \d"[^>]*>/', $body, $matches);

        return $matches[0];
    };
    $list = $images();
    T::same(4, count($list), 'vier Bilder in der Übersicht');
    T::same([true, false, false, false], array_map(static fn (string $image): bool => str_contains($image, 'loading="eager"'), $list), 'nur das erste Bild lädt sofort');
    T::same([false, true, true, true], array_map(static fn (string $image): bool => str_contains($image, 'loading="lazy"'), $list), 'die übrigen laden verzögert');
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'perf_lazy_loading'");
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('perf_lazy_loading', '0', 1)");
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            @unlink($file);
        }
    }
    T::same(0, count(preg_grep('/loading="lazy"/', $images()) ?: []), 'Lazy Loading unter „Performance“ abgeschaltet: gilt auch im Theme');
});

T::finish();
