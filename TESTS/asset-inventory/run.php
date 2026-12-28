<?php
/**
 * Inventar der Seite /admin/monitor-assets (`CMS\AssetInventory`): Es nennt jede Bibliothek unter CMS/assets/ mit dem
 * Stand aus DOC/assets/README.md und jedes eigene Editor.js-Modul. Ohne Datenbank und Netzwerk.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/asset-inventory/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');

require dirname(__DIR__) . '/lib/TestRunner.php';
require ABSPATH . 'core/Version.php';
require ABSPATH . 'core/AssetInventory.php';
require ABSPATH . 'core/Services/AdminAssetMinifier.php';

$rows = \CMS\AssetInventory::all();

T::run('Inventar: jede Zeile hat vorhandene Datei, Version und GitHub-Link', static function () use ($rows): void {
    foreach ($rows as $row) {
        T::check($row['available'], $row['name'] . ': ' . $row['path'] . ' ist vorhanden');
        T::check($row['version'] !== '', $row['name'] . ' hat eine Version');
        T::check(str_starts_with($row['url'], 'https://github.com/'), $row['name'] . ' verweist auf GitHub');
        if ($row['own']) {
            T::same('https://github.com/PS-PhinIT/365CMS.DE', $row['url'], $row['name'] . ' verweist auf das 365CMS-Repository');
        }
    }
});

T::run('Inventar: eigene Editor-Module nennen die ausgelieferte .min-Fassung (Audit 4.3.6, PERF-15)', static function () use ($rows): void {
    foreach ($rows as $row) {
        if (!$row['own']) {
            T::same(0, $row['minified'], $row['name'] . ': Fremdpaket ohne eigene .min-Angabe');
            continue;
        }
        $minFile = ABSPATH . 'assets/' . \CMS\Services\AdminAssetMinifier::minPath($row['path']);
        T::check(is_file($minFile), $row['name'] . ': ' . \CMS\Services\AdminAssetMinifier::minPath($row['path']) . ' vorhanden');
        T::same(is_file($minFile) ? (int) filesize($minFile) : -1, $row['minified'], $row['name'] . ': Größe der .min-Fassung');
        T::check($row['minified'] > 0 && $row['minified'] < $row['size'], $row['name'] . ': .min kleiner als die Quelle');
    }
});

T::run('Inventar: aus css/, js/ und fonts/ stehen nur eigene Module in der Liste', static function () use ($rows): void {
    foreach ($rows as $row) {
        T::check($row['own'] || preg_match('#^(css|js|fonts)/#', $row['path']) !== 1, $row['path']);
    }
});

T::run('Inventar: kein Paket und kein Editor.js-Skript fehlt', static function () use ($rows): void {
    $paths = array_column($rows, 'path');
    foreach (glob(ABSPATH . 'assets/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $name = basename($dir);
        if (in_array($name, ['css', 'js', 'fonts', 'images', 'tntsearchhelper'], true)) {
            continue; // eigene Dateien; tntsearchhelper gehört zur Zeile teamtnt/tntsearch
        }
        T::check(array_filter($paths, static fn(string $path): bool => str_starts_with($path, $name . '/')) !== [], 'assets/' . $name . ' steht im Inventar');
    }
    foreach (['editorjs/*.js', 'js/editor-blocks/*-block.js'] as $pattern) {
        foreach (glob(ABSPATH . 'assets/' . $pattern) ?: [] as $file) {
            $path = substr($file, strlen(ABSPATH . 'assets/'));
            T::check(in_array($path, $paths, true), $path . ' steht im Inventar');
        }
    }
});

T::run('Inventar: Versionen wie in DOC/assets/README.md', static function () use ($rows): void {
    $documented = [];
    foreach (file(dirname(ABSPATH) . '/DOC/assets/README.md') ?: [] as $line) {
        if (preg_match('/^\| [^|]+ \| `([^`]+)`[^|]* \| `CMS\/assets\/[^|]*\| ([^|]+) \|/', $line, $m) === 1
            && preg_match('/\d+(?:\.\d+)+/', $m[2], $version) === 1) {
            $documented[$m[1]] = $version[0];
        }
    }
    T::check(count($documented) >= 70, 'Komponenten aus der Doku gelesen (' . count($documented) . ')');
    $listed = [];
    foreach ($rows as $row) {
        preg_match('/\d+(?:\.\d+)+/', $row['version'], $version);
        $listed[$row['name']] = $version[0] ?? '';
    }
    foreach ($documented as $name => $version) {
        T::same($version, $listed[$name] ?? '', $name . ' ' . $version);
    }
});

T::run('Inventar: Lizenz und Website wie in DOC/assets/README.md, jede Zeile hat Kategorie und Zweck', static function () use ($rows): void {
    $listed = array_column($rows, null, 'name');
    foreach (file(dirname(ABSPATH) . '/DOC/assets/README.md') ?: [] as $line) {
        if (preg_match('/^\| [^|]+ \| `([^`]+)`[^|]* \| `CMS\/assets\/[^|]*\| [^|]+ \| [^|]+ \| ([^|]+?) \| \[[^\]]+\]\((https?:[^)]+)\) \|/', $line, $m) === 1) {
            T::same([$m[2], $m[3]], [$listed[$m[1]]['license'] ?? '', $listed[$m[1]]['website'] ?? ''], $m[1] . ': Lizenz und Website');
        }
    }
    foreach ($rows as $row) {
        T::check($row['category'] !== '' && $row['purpose'] !== '' && $row['size'] > 0, $row['name'] . ': Kategorie, Zweck und Größe');
        T::check($row['used_by'] !== '', $row['name'] . ': Verwendet von');
    }
});

T::run('Inventar: Upstream-Stand wie in DOC/assets/README.md, PHP-Pakete laden, Anpassungen beschrieben', static function () use ($rows): void {
    $listed = array_column($rows, null, 'name');
    foreach (file(dirname(ABSPATH) . '/DOC/assets/README.md') ?: [] as $line) {
        if (preg_match('/^\| [^|]+ \| `([^`]+)`[^|]* \| `CMS\/assets\/[^|]*\| ([^|]+) \| (\d+(?:\.\d+)+)[^|]* \|/', $line, $m) === 1) {
            T::same($m[3], $listed[$m[1]]['upstream'] ?? '', $m[1] . ': Upstream-Stand');
            if (str_contains($m[2], 'angepasst') || str_contains($m[2], 'lokal gebaut')) {
                T::check(($listed[$m[1]]['change'] ?? '') !== '', $m[1] . ': Anpassung beschrieben');
            }
        }
    }
    foreach ($rows as $row) {
        $isPhp = !$row['own'] && (str_ends_with($row['path'], '/') || str_ends_with($row['path'], '.php'))
            && glob(ABSPATH . 'assets/' . rtrim($row['path'], '/') . '{,/*,/*/*,/*/*/*}/*.php', GLOB_BRACE) !== [] && !in_array($row['name'], ['@tabler/core', '@tabler/icons-webfont', 'photoswipe', 'dompurify', 'suneditor'], true);
        if ($isPhp) {
            T::same(true, $row['loadable'], $row['name'] . ' lädt');
        }
    }
});

T::run('Inventar: nicht lesbare Ordner und verwaiste Symlinks brechen die Größenermittlung nicht ab', static function (): void {
    $size = new ReflectionMethod(\CMS\AssetInventory::class, 'size');
    $dir = sys_get_temp_dir() . '/cms-asset-inventory-' . bin2hex(random_bytes(4));
    mkdir($dir . '/lesbar', 0700, true);
    mkdir($dir . '/gesperrt', 0700, true);
    file_put_contents($dir . '/lesbar/a.txt', str_repeat('a', 10));
    file_put_contents($dir . '/gesperrt/b.txt', str_repeat('b', 5));
    symlink($dir . '/fehlt.txt', $dir . '/lesbar/verwaist.txt');
    try {
        T::same(15, $size->invoke(null, $dir), 'verwaister Symlink zählt nicht, der Rest wird summiert');
        chmod($dir . '/gesperrt', 0000);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            T::info('Ordner ohne Leserecht: als root nicht prüfbar (root liest ihn trotzdem)');
        } else {
            T::same(10, $size->invoke(null, $dir), 'Ordner ohne Leserecht wird übersprungen statt eine Ausnahme zu werfen');
        }
    } finally {
        @chmod($dir . '/gesperrt', 0700);
        @unlink($dir . '/gesperrt/b.txt');
        @rmdir($dir . '/gesperrt');
        @unlink($dir . '/lesbar/verwaist.txt');
        @unlink($dir . '/lesbar/a.txt');
        @rmdir($dir . '/lesbar');
        @rmdir($dir);
    }
});

T::run('Bibliotheken: keine Entwicklerdateien im Webroot (Audit 4.3.6 DEPS-04)', static function (): void {
    $assets = ABSPATH . 'assets/';
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($assets, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($assets)));
        if (preg_match('#(^|/)bin/[^/]+\.php$#i', $path) === 1 || preg_match('#(^|/)phpunit(\.dist)?\.xml(\.dist)?$#i', $path) === 1) {
            $found[] = $path;
        }
    }
    T::same([], $found, 'unter CMS/assets keine */bin/*.php und kein phpunit.xml*');

    // Paket-Doku der PDF-Bibliotheken (README, CHANGELOG, RELEASE, UPGRADING, composer.json) wird nicht mit ausgeliefert.
    $docs = [];
    foreach (['dompdf', 'dompdf-php-font-lib', 'dompdf-php-svg-lib', 'masterminds-html5', 'sabberworm-php-css-parser'] as $package) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($assets . $package, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (preg_match('/^(README|CHANGELOG|RELEASE|UPGRADING)(\.md|\.txt)?$|^composer\.(json|lock)$/i', $file->getFilename()) === 1) {
                $docs[] = $package . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($assets . $package . '/')));
            }
        }
        $licenses = glob($assets . $package . '/{LICENSE,LICENSE.*,COPYING*}', GLOB_BRACE) ?: [];
        T::check($licenses !== [], $package . ': Lizenzdatei bleibt erhalten');
    }
    sort($docs);
    T::same([], $docs, 'keine Paket-Doku unter dompdf*, masterminds-html5, sabberworm-php-css-parser');
    T::check(is_file($assets . 'dompdf/VERSION'), 'dompdf/VERSION bleibt (liest Dompdf zur Laufzeit)');
});

T::finish();
