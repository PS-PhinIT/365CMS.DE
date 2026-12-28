<?php
/**
 * Sitemap und SEO-Dienste (Audit 4.3.6, Paket AP-436-03: PERF-01, PERF-12, PERF-17, CORE-12).
 *
 * Ohne Datenbank (läuft immer):
 *  - `SitemapService` teilt Abschnitte über der Höchstzahl URLs je Datei in `posts-1.xml`, `posts-2.xml` …, ein Teil behält
 *    den bisherigen Namen, der Index nennt genau die geschriebenen Dateien und ist nie leer (PERF-01);
 *  - Linkscan findet interne Links in Editor.js-JSON (Blocktexte und Link-Felder, Raw-HTML auch in Großbuchstaben), Bildadressen
 *    in `url` zählen nicht als Link, Altinhalte in HTML wie bisher (PERF-17);
 *  - unter dem alten Namen eines geteilten Abschnitts (`posts.xml`) steht ein Index der Teile, keine leere Liste (PERF-01);
 *  - Canonical-Pfade ohne doppelte und abschließende Schrägstriche (CORE-12).
 *
 * Mit Datenbank (`CMS_TEST_DB_HOST`, `CMS_TEST_DB_USER`, `CMS_TEST_DB_PASS`): frische Testinstallation wie in der Suite
 * `core-performance` (Installer, `TESTS/lib/CoreSiteFixture.php` mit 28.400 Beiträgen, davon rund 25.500 öffentlich), eingebauter
 * PHP-Server mit dem zählenden Router der Suite `core-performance` (`CMS_PERF_PHP_XML=1`: XML-Dateien über das CMS, wie ein
 * Webserver ohne Regel für statische Dateien):
 *  - /sitemap.xml: Index mit mindestens zwei Beitragsteilen, alle öffentlichen Beiträge genau einmal, zweiter Aufruf ohne
 *    Neuaufbau (wenige Abfragen, Datei unverändert), verwaiste Arbeitsverzeichnisse entfernt (PERF-01);
 *  - gescheiterter Aufbau: nie leerer Index mit 200, sondern letzte gültige Fassung bzw. 503 mit Retry-After, kein neuer Versuch
 *    je Anfrage (PERF-01);
 *  - `/posts.xml` bei geteiltem Abschnitt: Index der Teile; `/posts-1axml` und ähnliche Adressen: 404 (PERF-01);
 *  - Web-Root für den Server nicht beschreibbar (als root: Server per `setpriv` als www-data): Bundle unter cache/sitemap-bundle,
 *    zweiter Abruf und Teil-Sitemaps ohne Neuaufbau; cache/ nicht beschreibbar: Fehlversuch-Marker im Web-Root (PERF-01);
 *  - Cache-Header aus einem Profil (Expires = max-age = Surrogate-Control, kein Pragma), ETag/Last-Modified, 304 (PERF-12);
 *  - Broken-Link-Scan meldet den Link auf /blog/gibt-es-nicht aus einem Editor.js-Absatz mit Quelle content, aber keinen Link
 *    auf einen bestehenden älteren Beitrag (PERF-17);
 *  - Canonical bei abschließendem und doppeltem Schrägstrich, Archiv-Basis und Slug der anderen Sprache, Beiträge ohne
 *    Seitenparameter (CORE-12).
 *
 *   CMS_TEST_DB_HOST='127.0.0.1;port=3306' CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/sitemap/run.php [-v]
 *
 * Die Testinstallation (`<temp>/cms-sitemap-<präfix><pid>-<zufall>`, Datenbank gleichen Namens) verlinkt den Code dieses
 * Repositorys per symbolischer Verknüpfung; sie und die Datenbank werden am Ende entfernt (`CMS_TEST_PERF_KEEP=1` lässt sie stehen).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';
require_once dirname(__DIR__) . '/lib/CoreSiteFixture.php';

T::$verbose = in_array('-v', $argv ?? [], true);

/** Beiträge der Fixture: 90 % veröffentlicht, also rund 25.560 öffentliche Beiträge (über der Grenze von 25.000 je Datei). */
const SITEMAP_FIXTURE_POSTS = 28400;

if (($argv[1] ?? '') === '--install') {
    installSite((string) $argv[2], (string) $argv[3]);
    exit(0);
}
if (($argv[1] ?? '') === '--helper') {
    runHelper((string) $argv[2], (string) $argv[3]);
    exit(0);
}

$repoCms = dirname(__DIR__, 2) . '/CMS/';

// ─── Teil 1: ohne Datenbank ────────────────────────────────────────────────────────────────────────────────────────────────

(static function () use ($repoCms): void {
    if (!defined('ABSPATH')) {
        define('ABSPATH', $repoCms);
    }
    if (!defined('SITE_URL')) {
        define('SITE_URL', 'https://example.test');
    }
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'CMS\\')) {
            $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });
})();

T::run('PERF-01: SitemapService teilt Abschnitte über der Höchstzahl URLs je Datei', static function (): void {
    $dir = sys_get_temp_dir() . '/cms-sitemap-unit-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir, 0755, true);
    try {
        $service = new \CMS\Services\SitemapService('https://example.test', $dir, 3);
        $service->generatePages([['url' => '/a'], ['url' => '/b']]);
        $service->generatePosts((static function (): \Generator {
            for ($i = 1; $i <= 7; $i++) {
                yield ['url' => '/blog/b-' . $i, 'lastmod' => '2026-01-01 10:00:00'];
            }
        })());
        $service->generateImages((static function (): \Generator {
            for ($i = 1; $i <= 4; $i++) {
                yield ['url' => '/blog/b-' . $i, 'image' => '/uploads/b' . $i . '.jpg'];
            }
        })());
        $service->generate();

        $files = array_map('basename', glob($dir . '/*.xml') ?: []);
        sort($files);
        T::same(['images-1.xml', 'images-2.xml', 'pages.xml', 'posts-1.xml', 'posts-2.xml', 'posts-3.xml', 'sitemap.xml'], $files, 'sieben Beiträge bei drei je Datei: posts-1 … posts-3, vier Bilder: images-1/2, Seiten in einer Datei: pages.xml');
        $index = (string) file_get_contents($dir . '/sitemap.xml');
        preg_match_all('#<loc>([^<]+)</loc>#', $index, $m);
        T::same(['https://example.test/pages.xml', 'https://example.test/posts-1.xml', 'https://example.test/posts-2.xml', 'https://example.test/posts-3.xml', 'https://example.test/images-1.xml', 'https://example.test/images-2.xml'], $m[1], 'Index nennt genau die geschriebenen Teile in Reihenfolge');
        $locs = [];
        foreach (['posts-1.xml', 'posts-2.xml', 'posts-3.xml'] as $part) {
            preg_match_all('#<loc>([^<]+)</loc>#', (string) file_get_contents($dir . '/' . $part), $pm);
            T::check(count($pm[1]) <= 3, $part . ': höchstens drei URLs (' . count($pm[1]) . ')');
            array_push($locs, ...$pm[1]);
        }
        T::same(array_map(static fn (int $i): string => 'https://example.test/blog/b-' . $i, range(1, 7)), $locs, 'alle sieben Beiträge genau einmal, Reihenfolge erhalten');
        T::check(str_contains((string) file_get_contents($dir . '/images-2.xml'), 'xmlns:image='), 'Bildteile mit Bild-Namensraum');
        T::same(['sitemap.xml', 'pages.xml', 'posts-1.xml', 'posts-2.xml', 'posts-3.xml', 'images-1.xml', 'images-2.xml'], \CMS\Services\SitemapService::listBundleFiles($dir), 'listBundleFiles(): Index zuerst, Teile in natürlicher Reihenfolge');

        // Neuer Lauf mit weniger Beiträgen: alte Teile verschwinden, ein Teil heißt wieder posts.xml.
        $again = new \CMS\Services\SitemapService('https://example.test', $dir, 3);
        $again->generatePosts([['url' => '/blog/x'], ['url' => '/blog/y']]);
        $again->generate();
        T::same(['sitemap.xml', 'posts.xml'], \CMS\Services\SitemapService::listBundleFiles($dir), 'zweiter Lauf: posts.xml, keine verwaisten Teile');
        T::same(['posts.xml', 'sitemap.xml'], $again->getWrittenFiles(), 'getWrittenFiles()');

        // Ohne Einträge: Index mit der Startseite, nie leer.
        $empty = new \CMS\Services\SitemapService('https://example.test', $dir, 3);
        $empty->generate();
        T::check(str_contains((string) file_get_contents($dir . '/sitemap.xml'), '<loc>https://example.test/pages.xml</loc>'), 'ohne Einträge: Index nennt pages.xml (Startseite), nicht leer');

        // Standard: 25.000 URLs je Datei (Grenze von LinksBuilder), 25.001 Einträge = zwei Teile.
        T::same(25000, \CMS\Services\SitemapService::MAX_URLS_PER_FILE, 'Standardgrenze 25.000 URLs je Datei');
        $big = new \CMS\Services\SitemapService('https://example.test', $dir);
        $big->generatePosts((static function (): \Generator {
            for ($i = 1; $i <= 25001; $i++) {
                yield ['url' => '/blog/p-' . $i, 'lastmod' => '2026-01-01'];
            }
        })());
        $big->generate();
        T::same(['sitemap.xml', 'posts-1.xml', 'posts-2.xml'], \CMS\Services\SitemapService::listBundleFiles($dir), '25.001 Beiträge: posts-1.xml und posts-2.xml (vorher SitemapException „maximum urls“)');
        T::same(1, substr_count((string) file_get_contents($dir . '/posts-2.xml'), '<loc>'), 'posts-2.xml enthält den 25.001. Beitrag');
    } finally {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
});

T::run('PERF-01: Dateinamen des Bundles', static function (): void {
    foreach (['sitemap.xml', 'posts.xml', 'posts-1.xml', 'posts-12.xml', 'en-posts-2.xml', 'images-3.xml', 'pages-1.xml', 'plugins.xml', 'news.xml'] as $name) {
        T::check(\CMS\Services\SitemapService::isBundleFileName($name), $name . ' gehört zum Bundle');
    }
    foreach (['news-1.xml', 'posts-0.xml', 'posts-01.xml', 'posts-a.xml', 'foo.xml', '../posts.xml', 'posts.xml.bak', 'sitemap-1.xml'] as $name) {
        T::check(!\CMS\Services\SitemapService::isBundleFileName($name), $name . ' gehört nicht zum Bundle');
    }
});

T::run('PERF-17: Linkscan liest Editor.js-JSON (Blocktexte und Link-Felder)', static function (): void {
    $class = new \ReflectionClass(\CMS\Services\SeoBrokenLinkService::class);
    $service = $class->newInstanceWithoutConstructor();
    $extract = $class->getMethod('extractInternalPathsFromContent');
    $json = json_encode(['time' => 1, 'blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'Siehe <a href="/blog/alt">alt</a> und <a href="https://fremd.example/x">fremd</a>']],
        ['type' => 'list', 'data' => ['items' => [['content' => 'Punkt <a href="/seite-1/">eins</a>', 'items' => []]]]],
        ['type' => 'linkTool', 'data' => ['link' => '/blog/karte', 'meta' => ['title' => 'Karte']]],
        ['type' => 'image', 'data' => ['file' => ['url' => '/blog/kein-link.jpg']]],
    ]]);
    // Gegenprobe aus dem Befund: die bisherige Regex findet im gespeicherten JSON nichts.
    T::same(0, preg_match_all('/<a\b[^>]*href=["\']([^"\']+)["\']/i', (string) $json), 'Regex auf rohem JSON: 0 Treffer (Ausgangslage)');
    $paths = $extract->invoke($service, (string) $json);
    sort($paths);
    T::same(['/blog/alt', '/blog/karte', '/seite-1'], $paths, 'Editor.js: Absatz, Liste und Link-Karte, ohne fremde Links und Dateien');
    T::same(['/blog/html'], $extract->invoke($service, '<p><a class="x" href="/blog/html">HTML</a></p>'), 'Altinhalt in HTML wie bisher');
    T::same([], $extract->invoke($service, '{kein json'), 'ungültiges JSON ohne Fehler');

    // Nachprüfung: Raw-HTML in Großbuchstaben wird gelesen (bisher str_contains('<a')), Bildadressen in `url` zählen nicht als
    // Link (bisher jedes `url` außerhalb von `file`), der Button-Link schon.
    T::same(['/raw-link'], $extract->invoke($service, (string) json_encode(['blocks' => [['type' => 'raw', 'data' => ['html' => '<P><A HREF="/raw-link">Roh</A></P>']]]])), 'Raw-Block mit <A HREF="/raw-link">');
    T::same([], $extract->invoke($service, (string) json_encode(['blocks' => [['type' => 'linkTool', 'data' => ['link' => '', 'meta' => ['title' => 'T', 'image' => ['url' => '/media/thumb/5']]]]]])), 'Link-Karte: meta.image.url ist kein Link');
    T::same([], $extract->invoke($service, (string) json_encode(['blocks' => [['type' => 'image', 'data' => ['url' => '/medien/bild-123', 'caption' => 'Bild']]]])), 'Alt-Bildblock: data.url ist kein Link');
    T::same([], $extract->invoke($service, (string) json_encode(['blocks' => [['type' => 'carousel', 'data' => [['url' => '/media-file?id=7', 'caption' => 'x']]]]])), 'Karussell: url ist kein Link');
    $mixed = $extract->invoke($service, (string) json_encode(['blocks' => [
        ['type' => 'button', 'data' => ['url' => '/kontakt', 'text' => 'Kontakt']],
        ['type' => 'linkTool', 'data' => ['link' => '/blog/karte', 'meta' => ['image' => ['url' => '/media/thumb/5']]]],
        ['type' => 'columns', 'data' => ['cols' => [['blocks' => [['type' => 'image', 'data' => ['url' => '/medien/bild-9', 'caption' => 'Siehe <a href="/blog/in-spalte">hier</a>']]]]]]],
    ]]));
    sort($mixed);
    T::same(['/blog/in-spalte', '/blog/karte', '/kontakt'], $mixed, 'Button-url und Link-Karte zählen, Bildadressen (auch in Spalten) nicht, Links in Bildunterschriften schon');
});

T::run('PERF-01: alter Name eines geteilten Abschnitts liefert einen Index der Teile statt einer leeren Liste', static function (): void {
    $dir = sys_get_temp_dir() . '/cms-sitemap-split-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir, 0755, true);
    try {
        $writer = new \CMS\Services\SitemapService('https://example.test', $dir, 2);
        $writer->generatePosts([['url' => '/blog/a'], ['url' => '/blog/b'], ['url' => '/blog/c']]);
        $writer->generateEnglishPosts([['url' => '/en/blog/a']]);
        $writer->generate();
        T::same(['sitemap.xml', 'posts-1.xml', 'posts-2.xml', 'en-posts.xml'], \CMS\Services\SitemapService::listBundleFiles($dir), 'Ausgangslage: posts geteilt, en-posts nicht');

        $class = new \ReflectionClass(\CMS\Services\SEO\SeoSitemapService::class);
        $seo = $class->newInstanceWithoutConstructor();
        $respond = $class->getMethod('respondFromDirectory');
        $posts = $respond->invoke($seo, $dir, 'posts.xml');
        T::same(200, $posts['status'], '/posts.xml: 200');
        T::check(str_contains($posts['body'], '<sitemapindex') && !str_contains($posts['body'], '<urlset'), '/posts.xml: Sitemap-Index, keine (leere) URL-Liste', $posts['body']);
        preg_match_all('#<loc>([^<]+)</loc>#', $posts['body'], $m);
        T::same(['https://example.test/posts-1.xml', 'https://example.test/posts-2.xml'], $m[1], '/posts.xml nennt posts-1.xml und posts-2.xml');
        T::check(substr_count($posts['body'], '<lastmod>') === 2, 'mit lastmod je Teil');
        $images = $respond->invoke($seo, $dir, 'images.xml');
        T::check($images['status'] === 200 && str_contains($images['body'], '<urlset') && !str_contains($images['body'], '<loc>'), 'Abschnitt ohne Einträge und ohne Teile: weiterhin leere Liste');
        T::same('https://example.test/en/blog/a', preg_match('#<loc>([^<]+)</loc>#', $respond->invoke($seo, $dir, 'en-posts.xml')['body'], $em) === 1 ? $em[1] : '', 'ungeteilter Abschnitt: Datei selbst (en-posts-Teile zählen nicht zu posts)');
        T::same(404, $respond->invoke($seo, $dir, 'posts-3.xml')['status'], 'nicht vorhandener Teil: 404');
    } finally {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
});

T::run('CORE-12: Canonical-Pfad ohne doppelte und abschließende Schrägstriche', static function (): void {
    $cases = ['/' => '/', '' => '/', '//' => '/', '/blog/beitrag-3/' => '/blog/beitrag-3', '/blog//beitrag-3' => '/blog/beitrag-3', '/seite-5///' => '/seite-5', '/en/' => '/en'];
    foreach ($cases as $input => $expected) {
        T::same($expected, \CMS\Services\SEO\SeoHeadRenderer::normalizeCanonicalPath((string) $input), var_export($input, true) . ' → ' . $expected);
    }
});

// ─── Teil 2: Testinstallation ──────────────────────────────────────────────────────────────────────────────────────────────

$host = (string) getenv('CMS_TEST_DB_HOST');
if ($host === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl')) {
    $why = 'Teil mit Datenbank übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)';
    echo '  ' . $why . PHP_EOL;
    T::info($why);
    T::finish();
}

$dbName = TestDatabasePrefix::resolve('smap_') . getmypid() . '_' . bin2hex(random_bytes(3));
$siteDir = sys_get_temp_dir() . '/cms-sitemap-' . $dbName;
$servers = [];
register_shutdown_function(static function () use (&$servers, $dbName, $siteDir): void {
    foreach ($servers as $server) {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
    }
    if (getenv('CMS_TEST_PERF_KEEP') === '1') {
        echo '  Testinstallation bleibt stehen: ' . $siteDir . ' (Datenbank ' . $dbName . ')' . PHP_EOL;

        return;
    }
    try {
        adminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (\Throwable) {
    }
    removeTree($siteDir);
});

$started = microtime(true);
buildSite($siteDir);
adminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
adminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --install ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($dbName), $code);
if ($code !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)');
    T::finish();
}
$seeded = CoreSiteFixture::seed(sitePdo($dbName), 'cms_', ['posts' => SITEMAP_FIXTURE_POSTS, 'pages' => 30, 'users' => 50, 'media' => 500, 'comments' => 100, 'orders' => 10, 'submissions' => 10], $siteDir . '/uploads');
$pdo = sitePdo($dbName);
$publicPosts = $pdo->query("SELECT slug FROM cms_posts WHERE status = 'published' AND (published_at IS NULL OR published_at <= NOW())")->fetchAll(\PDO::FETCH_COLUMN);
T::info(sprintf('Testinstallation: %d Beiträge (%d öffentlich), %d Seiten in %.1f s', $seeded['posts'], count($publicPosts), $seeded['pages'], microtime(true) - $started));

$stats = $siteDir . '/perf-stats';
[$server, $base] = startServer($siteDir, ['CMS_PERF_PHP_XML' => '1']);
$servers[] = $server;

T::run('PERF-01: /sitemap.xml mit über 25.000 Beiträgen – Index mit Teilen, alle URLs, kein Neuaufbau beim zweiten Aufruf', static function () use ($base, $stats, $siteDir, $publicPosts): void {
    T::check(count($publicPosts) > 25000, 'Fixture: mehr als 25.000 öffentliche Beiträge (' . count($publicPosts) . ')');
    // Verwaistes Arbeitsverzeichnis eines abgebrochenen Laufs.
    $orphan = $siteDir . '/cache/sitemap-build-abgebrochen';
    @mkdir($orphan, 0755, true);
    file_put_contents($orphan . '/posts.xml', '<urlset/>');
    touch($orphan, time() - 7200);

    $t0 = microtime(true);
    $first = http($base, '/sitemap.xml', [], 'first', $stats);
    T::info(sprintf('erster Aufruf (Aufbau): %.2f s, %d Abfragen', microtime(true) - $t0, $first['questions']));
    T::same(200, $first['status'], 'erster Aufruf: 200');
    preg_match_all('#<loc>[^<]*/([a-z-]+(?:-\d+)?\.xml)</loc>#', $first['body'], $m);
    $parts = $m[1];
    T::check($parts !== [], 'Index nicht leer', substr($first['body'], 0, 400));
    $postParts = array_values(array_filter($parts, static fn (string $p): bool => preg_match('/^posts-\d+\.xml$/', $p) === 1));
    T::check(count($postParts) >= 2, 'mindestens zwei Beitragsteile im Index (' . implode(', ', $postParts) . ')', $first['body']);
    T::check(!in_array('posts.xml', $parts, true), 'kein ungeteiltes posts.xml im Index');
    T::check(count(array_filter($parts, static fn (string $p): bool => preg_match('/^images-\d+\.xml$/', $p) === 1)) >= 2, 'Bilder ebenfalls geteilt (' . implode(', ', $parts) . ')');

    $locs = [];
    foreach ($postParts as $part) {
        $response = http($base, '/' . $part);
        T::same(200, $response['status'], $part . ': 200');
        $count = preg_match_all('#<loc>[^<]*/blog/([^<]+)</loc>#', $response['body'], $pm);
        T::check($count > 0 && $count <= 25000, $part . ': ' . $count . ' URLs (höchstens 25.000)');
        array_push($locs, ...$pm[1]);
    }
    $expected = $publicPosts;
    sort($expected);
    $actual = $locs;
    sort($actual);
    T::check($actual === $expected, 'alle ' . count($expected) . ' öffentlichen Beiträge genau einmal in den Teilen (' . count($actual) . ')', 'fehlen: ' . implode(', ', array_slice(array_diff($expected, $actual), 0, 10)) . "\ndoppelt: " . (count($actual) - count(array_unique($actual))));

    clearstatcache();
    $mtime = (int) filemtime($siteDir . '/sitemap.xml');
    sleep(1);
    $second = http($base, '/sitemap.xml', [], 'second', $stats);
    T::same(200, $second['status'], 'zweiter Aufruf: 200');
    T::same($first['body'], $second['body'], 'zweiter Aufruf: derselbe Index');
    clearstatcache();
    T::same($mtime, (int) filemtime($siteDir . '/sitemap.xml'), 'zweiter Aufruf: sitemap.xml nicht neu geschrieben');
    $sitemapQueries = array_filter($second['log'], static fn (string $sql): bool => str_contains($sql, 'cms_posts') || str_contains($sql, 'seo_meta'));
    T::check($sitemapQueries === [] && $second['questions'] <= 20, 'zweiter Aufruf ohne Neuaufbau: ' . $second['questions'] . ' Abfragen, keine auf Beiträge', implode("\n", $second['log']));
    T::check(!is_dir($orphan), 'verwaistes Arbeitsverzeichnis cache/sitemap-build-* entfernt');
    T::same([], glob($siteDir . '/cache/sitemap-build-*') ?: [], 'keine Arbeitsverzeichnisse übrig');
    T::same(404, http($base, '/posts-99.xml')['status'], 'nicht vorhandener Teil: 404');
});

T::run('PERF-12: Sitemap-Antwort mit einheitlichen Cache-Headern, ETag, Last-Modified und 304', static function () use ($base, $siteDir): void {
    $response = http($base, '/sitemap.xml');
    $h = $response['headers'];
    T::same(200, $response['status'], 'Status 200');
    $cacheControl = implode(', ', $h['cache-control'] ?? []);
    T::check(preg_match('/(^|[ ,])max-age=3600\b/', $cacheControl) === 1 && preg_match('/s-maxage=3600\b/', $cacheControl) === 1, 'Cache-Control mit max-age=3600 und s-maxage=3600 (' . $cacheControl . ')');
    $expires = strtotime((string) ($h['expires'][0] ?? ''));
    $date = strtotime((string) ($h['date'][0] ?? '')) ?: time();
    T::check($expires !== false && abs(($expires - $date) - 3600) <= 60, 'Expires entspricht max-age (' . ($h['expires'][0] ?? '–') . ')');
    T::check(str_contains(implode(',', $h['surrogate-control'] ?? []), 'max-age=3600'), 'Surrogate-Control max-age=3600 (' . implode(',', $h['surrogate-control'] ?? []) . ')');
    T::check(!isset($h['pragma']), 'kein Pragma: no-cache (' . implode(',', $h['pragma'] ?? []) . ')');
    T::check(count($h['cache-control'] ?? []) === 1, 'genau ein Cache-Control-Header');
    $etag = (string) ($h['etag'][0] ?? '');
    $lastModified = (string) ($h['last-modified'][0] ?? '');
    T::check($etag !== '', 'ETag gesetzt (' . $etag . ')');
    clearstatcache();
    T::same(gmdate('D, d M Y H:i:s', (int) filemtime($siteDir . '/sitemap.xml')) . ' GMT', $lastModified, 'Last-Modified aus dem mtime der Bundle-Datei');
    $conditional = http($base, '/sitemap.xml', ['If-None-Match: ' . $etag]);
    T::same(304, $conditional['status'], 'If-None-Match: 304');
    T::same('', $conditional['body'], '304 ohne Inhalt');
    T::same(304, http($base, '/sitemap.xml', ['If-Modified-Since: ' . $lastModified])['status'], 'If-Modified-Since: 304');
    T::same(200, http($base, '/sitemap.xml', ['If-None-Match: "anders"'])['status'], 'anderer ETag: 200');
    $part = http($base, '/posts-2.xml', []);
    T::check(isset($part['headers']['etag']) && str_contains(implode(',', $part['headers']['cache-control'] ?? []), 'max-age=3600'), 'Teil-Sitemap mit denselben Cache-Headern');
});

T::run('PERF-01: gescheiterter Aufbau – letzte gültige Fassung, sonst 503 mit Retry-After, kein Versuch je Anfrage', static function () use ($base, $siteDir, $stats, &$servers): void {
    $goodIndex = (string) file_get_contents($siteDir . '/sitemap.xml');
    // Nach einer Inhaltsänderung verwirft das CMS das Bundle; die alte Fassung bleibt unter cache/sitemap-last.
    helper($siteDir, 'invalidate');
    clearstatcache();
    T::check(!is_file($siteDir . '/sitemap.xml') && !is_file($siteDir . '/posts-1.xml'), 'Bundle im Web-Root verworfen');
    T::check(is_file($siteDir . '/cache/sitemap-last/sitemap.xml') && is_file($siteDir . '/cache/sitemap-last/posts-2.xml'), 'letzte gültige Fassung unter cache/sitemap-last');

    // Server, dessen Aufbau scheitert: kein beschreibbares temporäres Verzeichnis für die Teil-Sitemaps.
    [$broken, $brokenBase] = startServer($siteDir, ['CMS_PERF_PHP_XML' => '1'], ['-d', 'sys_temp_dir=' . $siteDir . '/gibt-es-nicht']);
    $servers[] = $broken;
    $failed = http($brokenBase, '/sitemap.xml', [], 'broken1', $stats);
    T::same(200, $failed['status'], 'Aufbau scheitert, letzte gültige Fassung: 200');
    T::same($goodIndex, $failed['body'], 'Inhalt = letzte gültige Fassung (kein leerer Index)');
    T::same(200, http($brokenBase, '/posts-2.xml')['status'], 'Teil der letzten Fassung: 200');
    $marker = json_decode((string) @file_get_contents($siteDir . '/cache/sitemap-failed.json'), true);
    T::same('failed', $marker['state'] ?? null, 'Fehlversuch-Marker gesetzt');
    $again = http($brokenBase, '/sitemap.xml', [], 'broken2', $stats);
    $rebuild = array_filter($again['log'], static fn (string $sql): bool => str_contains($sql, 'cms_posts'));
    T::check($again['status'] === 200 && $rebuild === [], 'zweite Anfrage in der Sperrzeit: kein neuer Aufbau (' . $again['questions'] . ' Abfragen)', implode("\n", $again['log']));

    // Ohne letzte gültige Fassung: 503 mit Retry-After statt 200 mit leerem Index.
    removeTree($siteDir . '/cache/sitemap-last');
    $unavailable = http($brokenBase, '/sitemap.xml');
    T::same(503, $unavailable['status'], 'ohne gespeicherte Fassung: 503');
    $retry = (int) ($unavailable['headers']['retry-after'][0] ?? 0);
    T::check($retry > 0 && $retry <= 900, 'Retry-After gesetzt (' . $retry . ' s)');
    T::check(!str_contains($unavailable['body'], '<sitemapindex'), 'kein (leerer) Sitemap-Index im Inhalt');
    T::check(str_contains(implode(',', $unavailable['headers']['cache-control'] ?? []), 'no-cache'), '503 nicht öffentlich zwischengespeichert');

    // Nach der Sperrzeit (Marker gealtert) baut der funktionierende Server wieder auf.
    $marker['at'] = time() - 3600;
    file_put_contents($siteDir . '/cache/sitemap-failed.json', json_encode($marker));
    $rebuilt = http($base, '/sitemap.xml');
    T::check($rebuilt['status'] === 200 && str_contains($rebuilt['body'], 'posts-2.xml'), 'nach der Sperrzeit: neuer Aufbau, 200 mit Teilen');
    T::check(!is_file($siteDir . '/cache/sitemap-failed.json'), 'Marker nach erfolgreichem Aufbau entfernt');
});

T::run('PERF-01: alter Name eines geteilten Abschnitts und Routen nur mit echtem Dateinamen', static function () use ($base): void {
    $posts = http($base, '/posts.xml');
    T::same(200, $posts['status'], '/posts.xml bei geteiltem Abschnitt: 200');
    T::check(str_contains($posts['body'], '<sitemapindex') && !str_contains($posts['body'], '<urlset'), '/posts.xml: Index der Teile statt leerer URL-Liste', substr($posts['body'], 0, 300));
    T::check(str_contains($posts['body'], '/posts-1.xml</loc>') && str_contains($posts['body'], '/posts-2.xml</loc>'), '/posts.xml nennt posts-1.xml und posts-2.xml');
    $images = http($base, '/images.xml');
    T::check($images['status'] === 200 && str_contains($images['body'], '/images-1.xml</loc>'), '/images.xml: Index der Bildteile');
    // Router::matchRoute() maskiert den Punkt in '/posts-:part.xml' nicht.
    foreach (['/posts-1axml', '/posts-1.xmlx', '/sitemapaxml', '/pagesXxml'] as $path) {
        $response = http($base, $path);
        T::check($response['status'] === 404 && !str_contains($response['body'], '<urlset') && !str_contains($response['body'], '<sitemapindex'), $path . ': 404 ohne Sitemap-Inhalt (' . $response['status'] . ')');
    }
    T::same(200, http($base, '/posts-1.xml')['status'], '/posts-1.xml weiterhin 200');
    T::same(200, http($base, '/sitemap.xml?x=1')['status'], '/sitemap.xml mit Abfrageparameter: 200');
});

T::run('PERF-01: Web-Root nicht beschreibbar – Bundle unter cache/sitemap-bundle, kein Neuaufbau je Anfrage', static function () use ($base, $siteDir, $stats, &$servers): void {
    // Ohne gespeicherte Fassung (wie die Nachprüfung: Web-Root schreibgeschützt, cache/ beschreibbar).
    helper($siteDir, 'invalidate');
    removeTree($siteDir . '/cache/sitemap-last');
    removeTree($siteDir . '/cache/sitemap-bundle');
    @unlink($siteDir . '/cache/sitemap-failed.json');
    $restricted = startRestrictedServer($siteDir, 'webroot', ['CMS_PERF_PHP_XML' => '1']);
    if ($restricted === null) {
        T::info('übersprungen: Server ohne Schreibrecht auf den Web-Root nicht startbar (als root ohne setpriv)');

        return;
    }
    [$server, $roBase, $restore] = $restricted;
    $servers[] = $server;
    $isBuild = static fn (string $sql): bool => str_contains($sql, 'cms_posts') || str_contains($sql, 'cms_pages');
    try {
        $t0 = microtime(true);
        $first = http($roBase, '/sitemap.xml', [], 'ro1', $stats);
        T::info(sprintf('Web-Root schreibgeschützt, erster Aufruf (Aufbau): %.2f s, %d Abfragen', microtime(true) - $t0, $first['questions']));
        T::check($first['status'] === 200, 'erster Aufruf: 200 (' . $first['status'] . ')', substr((string) @file_get_contents($siteDir . '/logs/server.log'), -3000));
        T::check(str_contains($first['body'], '/posts-2.xml</loc>'), 'Index mit Teilen', substr($first['body'], 0, 300));
        clearstatcache();
        T::check(!is_file($siteDir . '/sitemap.xml'), 'Web-Root unverändert (für den Server nicht beschreibbar)');
        T::check(is_file($siteDir . '/cache/sitemap-bundle/sitemap.xml') && is_file($siteDir . '/cache/sitemap-bundle/posts-2.xml'), 'Bundle unter cache/sitemap-bundle gespeichert');

        $t0 = microtime(true);
        $second = http($roBase, '/sitemap.xml', [], 'ro2', $stats);
        T::info(sprintf('zweiter Aufruf: %.2f s, %d Abfragen', microtime(true) - $t0, $second['questions']));
        T::same([200, $first['body']], [$second['status'], $second['body']], 'zweiter Aufruf: derselbe Index');
        T::same([], array_values(array_filter($second['log'], $isBuild)), 'zweiter Aufruf ohne Neuaufbau (keine Abfrage auf Beiträge oder Seiten)');
        $part = http($roBase, '/posts-2.xml', [], 'ro3', $stats);
        T::check($part['status'] === 200 && substr_count($part['body'], '<loc>') > 0, '/posts-2.xml: 200 mit URLs');
        T::same([], array_values(array_filter($part['log'], $isBuild)), '/posts-2.xml ohne Neuaufbau');
        T::check(isset($part['headers']['etag'], $part['headers']['last-modified']), 'ETag und Last-Modified aus der Datei unter cache/');

        // Inhaltsänderung: das Bundle unter cache/ wird zur letzten gültigen Fassung, der nächste Abruf baut einmal neu auf.
        helper($siteDir, 'invalidate');
        clearstatcache();
        T::check(!is_dir($siteDir . '/cache/sitemap-bundle') && is_file($siteDir . '/cache/sitemap-last/sitemap.xml'), 'Verwerfen: cache/sitemap-bundle → cache/sitemap-last');
        $rebuilt = http($roBase, '/sitemap.xml', [], 'ro4', $stats);
        T::check($rebuilt['status'] === 200 && array_filter($rebuilt['log'], $isBuild) !== [], 'nach dem Verwerfen: ein neuer Aufbau');
        clearstatcache();
        T::check(is_file($siteDir . '/cache/sitemap-bundle/sitemap.xml') && !is_dir($siteDir . '/cache/sitemap-last'), 'neues Bundle unter cache/, letzte Fassung entfernt');
        T::same([], array_values(array_filter(http($roBase, '/sitemap.xml', [], 'ro5', $stats)['log'], $isBuild)), 'danach wieder ohne Neuaufbau');
    } finally {
        proc_terminate($server);
        $restore();
    }

    // Wieder beschreibbarer Web-Root: der Aufbau landet dort, das Bundle unter cache/ wird entfernt.
    helper($siteDir, 'invalidate');
    removeTree($siteDir . '/cache/sitemap-last');
    T::same(200, http($base, '/sitemap.xml')['status'], 'Web-Root beschreibbar: 200');
    clearstatcache();
    T::check(is_file($siteDir . '/sitemap.xml') && !is_dir($siteDir . '/cache/sitemap-bundle'), 'Bundle wieder im Web-Root, cache/sitemap-bundle entfernt');
});

T::run('PERF-01: cache/ nicht beschreibbar – Fehlversuch-Marker im Web-Root, kein Versuch je Anfrage', static function () use ($base, $siteDir, $stats, &$servers): void {
    helper($siteDir, 'invalidate');
    removeTree($siteDir . '/cache/sitemap-last');
    @unlink($siteDir . '/cache/sitemap-failed.json');
    // Dauerhaft scheiternder Aufbau: ein Verzeichnis belegt den Namen pages.xml.
    mkdir($siteDir . '/pages.xml');
    $restricted = startRestrictedServer($siteDir, 'cache', ['CMS_PERF_PHP_XML' => '1']);
    if ($restricted === null) {
        removeTree($siteDir . '/pages.xml');
        T::info('übersprungen: Server ohne Schreibrecht auf cache/ nicht startbar (als root ohne setpriv)');

        return;
    }
    [$server, $ccBase, $restore] = $restricted;
    $servers[] = $server;
    $isBuild = static fn (string $sql): bool => str_contains($sql, 'cms_posts') || str_contains($sql, 'cms_pages');
    try {
        $first = http($ccBase, '/sitemap.xml', [], 'cc1', $stats);
        T::check(array_filter($first['log'], $isBuild) !== [], 'erster Aufruf versucht den Aufbau');
        T::check($first['status'] === 503, 'Aufbau scheitert, keine gültige Fassung: 503 (' . $first['status'] . ')', substr((string) @file_get_contents($siteDir . '/logs/server.log'), -3000));
        clearstatcache();
        $marker = json_decode((string) @file_get_contents($siteDir . '/.sitemap-failed.json'), true);
        T::same('failed', $marker['state'] ?? null, 'Fehlversuch-Marker im Web-Root (.sitemap-failed.json)');
        T::check(is_array($marker) && !array_key_exists('error', $marker), 'Marker im Web-Root ohne Fehlertext');
        foreach (['cc2', 'cc3'] as $id) {
            $again = http($ccBase, '/sitemap.xml', [], $id, $stats);
            T::same([], array_values(array_filter($again['log'], $isBuild)), $id . ': kein neuer Aufbau in der Sperrzeit');
            $retry = (int) ($again['headers']['retry-after'][0] ?? 0);
            T::check($again['status'] === 503 && $retry > 60 && $retry <= 900, $id . ': 503 mit Retry-After aus dem Marker (' . $retry . ' s)');
        }
    } finally {
        proc_terminate($server);
        $restore();
        removeTree($siteDir . '/pages.xml');
        @unlink($siteDir . '/.sitemap-failed.json');
        @unlink($siteDir . '/.sitemap.lock');
    }

    T::same(200, http($base, '/sitemap.xml')['status'], 'danach (Verzeichnis entfernt, Marker gelöscht): 200');
    clearstatcache();
    T::check(is_file($siteDir . '/sitemap.xml'), 'Bundle wieder im Web-Root');
});

T::run('PERF-17: Broken-Link-Scan meldet Links aus Editor.js-Inhalten', static function () use ($dbName, $siteDir): void {
    $pdo = sitePdo($dbName);
    $content = json_encode(['time' => 1, 'version' => '2.31.0', 'blocks' => [
        ['id' => 'a1', 'type' => 'paragraph', 'data' => ['text' => 'Siehe <a href="/blog/gibt-es-nicht">verschwunden</a> und <a href="/blog/beitrag-5">ältere Folge</a>.']],
    ]], JSON_UNESCAPED_UNICODE);
    $pdo->prepare("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at, created_at, updated_at) VALUES (?, ?, ?, 'published', 1, NOW(), NOW(), NOW())")
        ->execute(['Linkprüfung Editor.js', 'linkpruefung-editorjs', $content]);
    // Der verlinkte Beitrag gehört nicht zu den 1.000 zuletzt geänderten (bisher die einzige Quelle bekannter Pfade).
    $pdo->exec("UPDATE cms_posts SET updated_at = '2020-01-01 00:00:00' WHERE slug = 'beitrag-5'");
    $report = helper($siteDir, 'scan');
    $findings = (array) ($report['raw_findings'] ?? []);
    $byPath = [];
    foreach ($findings as $finding) {
        $byPath[(string) ($finding['target_path'] ?? $finding['path'] ?? '')] = $finding;
    }
    T::check(isset($byPath['/blog/gibt-es-nicht']), 'Befund für /blog/gibt-es-nicht', json_encode(array_keys($byPath)));
    $finding = $byPath['/blog/gibt-es-nicht'] ?? [];
    T::same(1, (int) ($finding['source_counts']['content'] ?? 0), 'Quelle content (source_counts)');
    $source = (array) (($finding['sources'] ?? [])[0] ?? []);
    T::same(['content', 'Linkprüfung Editor.js'], [$source['kind'] ?? null, $source['label'] ?? null], 'Quelle: Inhalt „Linkprüfung Editor.js“');
    T::check(!isset($byPath['/blog/beitrag-5']), 'bestehender älterer Beitrag nicht als defekt gemeldet');
    $sitemapFalse = array_filter(array_keys($byPath), static fn (string $p): bool => preg_match('#^/blog/beitrag-\d+$#', $p) === 1);
    T::same([], array_values($sitemapFalse), 'keine bestehenden Beiträge aus der Sitemap als defekt gemeldet');
    T::check((int) ($report['source_occurrences']['content'] ?? 0) >= 1, 'Quellen-Treffer content ≥ 1');
});

T::run('CORE-12: Canonical aus Permalink bzw. normalisiertem Pfad', static function () use ($base, $dbName): void {
    $pdo = sitePdo($dbName);
    $pdo->exec("UPDATE cms_post_categories SET slug_en = 'category-three' WHERE slug = 'kategorie-3'");
    $canonical = static function (string $path) use ($base): array {
        $response = http($base, $path);
        $href = preg_match('#<link rel="canonical" href="([^"]+)"#', $response['body'], $m) === 1 ? html_entity_decode($m[1]) : '';

        return [$response['status'], (string) preg_replace('#^https?://[^/]+#', '', $href)];
    };
    foreach ([
        '/blog/beitrag-3' => '/blog/beitrag-3',
        '/blog/beitrag-3/' => '/blog/beitrag-3',
        '/seite-5/' => '/seite-5',
        '/kategorie/kategorie-3/' => '/kategorie/kategorie-3',
        '/kategorie/category-three' => '/kategorie/kategorie-3',
        '/category/kategorie-3' => '/kategorie/kategorie-3',
        '/tag/schlagwort-5/' => '/tag/schlagwort-5',
        '/kategorie/kategorie-3?page=2' => '/kategorie/kategorie-3?page=2',
        // Nachprüfung: einzelne Beiträge sind nicht paginiert, ?page=N und ?p=N erzeugen keine eigene Variante.
        '/blog/beitrag-3?page=2' => '/blog/beitrag-3',
        '/blog/beitrag-3?p=3' => '/blog/beitrag-3',
        '/blog/beitrag-4/?page=9' => '/blog/beitrag-4',
        // Seiten können paginierte Listenblöcke enthalten: der Seitenparameter bleibt (Entscheidung, siehe SEO.md).
        '/seite-5?page=7' => '/seite-5?page=7',
    ] as $path => $expected) {
        [$status, $href] = $canonical($path);
        T::same([200, $expected], [$status, $href], $path . ' → Canonical ' . $expected);
    }
    // Doppelter Schrägstrich: entweder kein Treffer (404 ohne Canonical) oder Canonical ohne doppelten Schrägstrich.
    foreach (['/blog//beitrag-3', '//seite-5'] as $path) {
        [$status, $href] = $canonical($path);
        T::check($status !== 200 || ($href !== '' && !str_contains($href, '//')), $path . ': Canonical ohne doppelten Schrägstrich (' . $status . ', ' . $href . ')');
    }
});

T::finish();

// ─── Hilfsfunktionen ───────────────────────────────────────────────────────────────────────────────────────────────────────

function adminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function sitePdo(string $dbName): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/** Testinstallation wie in der Suite `core-performance`: Code per symbolischer Verknüpfung, eigene Schreibverzeichnisse. */
function buildSite(string $siteDir): void
{
    $source = dirname(__DIR__, 2) . '/CMS';
    removeTree($siteDir);
    mkdir($siteDir, 0755, true);
    foreach (scandir($source) ?: [] as $entry) {
        if (in_array($entry, ['.', '..', 'cache', 'logs', 'uploads', 'config', 'backups', 'private', 'index.php', 'config.php', 'install.lock'], true)) {
            continue;
        }
        symlink($source . '/' . $entry, $siteDir . '/' . $entry);
    }
    copy($source . '/index.php', $siteDir . '/index.php');
    copy($source . '/config.php', $siteDir . '/config.php');
    foreach (['cache', 'logs', 'uploads', 'config', 'backups', 'private', 'perf-stats'] as $dir) {
        mkdir($siteDir . '/' . $dir, 0755, true);
    }
}

/** Installer wie `install.php` (Schritt 5), in einem eigenen Prozess (`--install`), weil er Konstanten setzt. */
function installSite(string $siteDir, string $dbName): void
{
    define('ABSPATH', $siteDir . '/');
    define('CMS_INSTALLER_RUNNING', true);
    require $siteDir . '/install/InstallerService.php';
    $installer = new \CMS\Install\InstallerService($siteDir);
    $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
    $site = ['site_name' => 'Sitemap-Test', 'site_url' => 'http://127.0.0.1', 'admin_email' => 'admin@example.test'];
    $modules = $installer->getDefaultInstallableCoreModuleStates();
    $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
    $pdo = sitePdo($dbName);
    $installer->createDatabaseTables($pdo, 'cms_');
    $ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', 'Admin-Sitemap-2026!x', 'cms_') === true;
    $ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $modules, 'classic');
    $installer->initializeLandingPageData($pdo, 'cms_');
    $installer->clearSchemaManagerFlagFile();
    $installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
    exit($ok ? 0 : 1);
}

/** Aktion im geladenen CMS der Testinstallation (eigener Prozess, wie die Konsole): invalidate | scan. */
function runHelper(string $siteDir, string $action): void
{
    define('CMS_CLI_RUNNING', true);
    chdir($siteDir);
    require $siteDir . '/config.php';
    spl_autoload_register(static function (string $class) use ($siteDir): void {
        if (str_starts_with($class, 'CMS\\')) {
            $file = $siteDir . '/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });
    \CMS\Bootstrap::instance();
    $result = [];
    if ($action === 'invalidate') {
        \CMS\Services\SEOService::getInstance()->invalidateSavedSitemaps();
    } elseif ($action === 'scan') {
        $run = \CMS\Services\SeoBrokenLinkService::getInstance()->runScan('manual');
        $result = (array) \CMS\Services\SettingsService::getInstance()->get('seo_broken_links', 'report', []);
        $result['run'] = $run;
    }
    echo "\n@@RESULT@@" . json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** @return array<string, mixed> */
function helper(string $siteDir, string $action): array
{
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --helper ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($action) . ' 2>&1');
    $pos = strrpos($output, '@@RESULT@@');
    if ($pos === false) {
        T::check(false, 'Hilfsprozess ' . $action . ' lieferte kein Ergebnis', substr($output, 0, 2000));

        return [];
    }

    return (array) json_decode(substr($output, $pos + 10), true);
}

/**
 * Server, dessen PHP-Prozess $readOnly nicht beschreiben darf: 'webroot' (Web-Root schreibgeschützt, cache/ beschreibbar) oder
 * 'cache' (cache/ schreibgeschützt, Web-Root beschreibbar). Läuft die Suite als root (Docker), startet der Server per `setpriv`
 * als www-data und die beschreibbaren Verzeichnisse gehören www-data; sonst werden die Rechte per chmod entzogen.
 *
 * @param array<string, string> $extraEnv
 * @return array{0: resource, 1: string, 2: \Closure(): void}|null [Prozess, Basis-URL, Rechte zurücksetzen]
 */
function startRestrictedServer(string $siteDir, string $readOnly, array $extraEnv = []): ?array
{
    $locked = $readOnly === 'webroot' ? $siteDir : $siteDir . '/cache';
    if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
        chmod($locked, 0555);
        [$process, $url] = startServer($siteDir, $extraEnv);

        return [$process, $url, static function () use ($locked): void {
            chmod($locked, 0755);
        }];
    }

    $setpriv = trim((string) shell_exec('command -v setpriv 2>/dev/null'));
    $user = posix_getpwnam('www-data') ?: posix_getpwnam('nobody');
    if ($setpriv === '' || !is_array($user)) {
        return null;
    }
    $owner = (int) $user['uid'] . ':' . (int) $user['gid'];
    $writable = ['logs', 'perf-stats', 'uploads'];
    if ($readOnly === 'webroot') {
        $writable[] = 'cache';
    }
    foreach ($writable as $dir) {
        exec('chown -R ' . escapeshellarg($owner) . ' ' . escapeshellarg($siteDir . '/' . $dir));
    }
    // config/app.php ist 0640 (Installer): lesbar über die Gruppe.
    foreach (['config', 'private'] as $dir) {
        exec('chgrp -R ' . (int) $user['gid'] . ' ' . escapeshellarg($siteDir . '/' . $dir));
    }
    if ($readOnly === 'cache') {
        // Nur das Verzeichnis selbst (Einträge sind Verknüpfungen auf den Code).
        chown($siteDir, (int) $user['uid']);
        exec('chown -R 0:0 ' . escapeshellarg($siteDir . '/cache'));
    }
    [$process, $url] = startServer($siteDir, $extraEnv, [], [$setpriv, '--reuid=' . (int) $user['uid'], '--regid=' . (int) $user['gid'], '--clear-groups']);

    return [$process, $url, static function () use ($siteDir, $writable): void {
        chown($siteDir, 0);
        foreach (array_merge($writable, ['cache', 'config', 'private']) as $dir) {
            exec('chown -R 0:0 ' . escapeshellarg($siteDir . '/' . $dir));
        }
        foreach (['/.sitemap.lock', '/.sitemap-failed.json'] as $file) {
            if (is_file($siteDir . $file)) {
                chown($siteDir . $file, 0);
            }
        }
    }];
}

/**
 * @param array<string, string> $extraEnv
 * @param list<string> $phpArgs
 * @param list<string> $prefix Befehl vor PHP (z. B. setpriv)
 * @return array{0: resource, 1: string}
 */
function startServer(string $siteDir, array $extraEnv = [], array $phpArgs = [], array $prefix = []): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    fclose($probe);
    $env = array_merge(getenv(), ['CMS_PERF_SITE' => $siteDir, 'CMS_PERF_STATS' => $siteDir . '/perf-stats'], $extraEnv);
    unset($env['PHP_CLI_SERVER_WORKERS']);
    $command = array_merge($prefix, [PHP_BINARY], $phpArgs, ['-S', '127.0.0.1:' . $port, '-t', $siteDir, dirname(__DIR__) . '/core-performance/router.php']);
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $siteDir . '/logs/server.log', 'a'], 2 => ['file', $siteDir . '/logs/server.log', 'a']], $pipes, $siteDir, $env);
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(50000);
    }

    return [$process, 'http://127.0.0.1:' . $port];
}

/**
 * @param list<string> $headers
 * @return array{status: int, headers: array<string, list<string>>, body: string, questions: int, log: list<string>}
 */
function http(string $base, string $path, array $headers = [], ?string $perfId = null, string $stats = ''): array
{
    $ch = curl_init($base . $path);
    $headers[] = 'User-Agent: Mozilla/5.0 (X11; Linux x86_64) sitemap-suite';
    if ($perfId !== null) {
        $headers[] = 'X-Perf-Id: ' . $perfId;
        @unlink($stats . '/' . $perfId . '.json');
    }
    $responseHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PATH_AS_IS => true,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))][] = trim($value);
            }

            return strlen($line);
        },
    ]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $data = ['questions' => 0, 'log' => []];
    if ($perfId !== null) {
        $file = $stats . '/' . $perfId . '.json';
        for ($i = 0; $i < 100 && !is_file($file); $i++) {
            usleep(20000);
        }
        $data = json_decode((string) @file_get_contents($file), true) ?: $data;
    }

    return ['status' => $status, 'headers' => $responseHeaders, 'body' => $body, 'questions' => (int) ($data['questions'] ?? 0), 'log' => (array) ($data['log'] ?? [])];
}

function removeTree(string $dir): void
{
    if ($dir === '' || !file_exists($dir) && !is_link($dir)) {
        return;
    }
    if (is_link($dir) || is_file($dir)) {
        @unlink($dir);

        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            removeTree($dir . '/' . $entry);
        }
    }
    @rmdir($dir);
}
