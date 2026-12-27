<?php
/**
 * Audit 4.3.6 FILES-03, FILES-04, FILES-06: erzeugte uploads/.htaccess. Ohne Datenbank. Wird von TESTS/security/run.php
 * eingebunden.
 *
 * Gemessen vor 4.3.6: MediaService ersetzte die mitgelieferte, strengere CMS/uploads/.htaccess bei jeder Instanziierung
 * (neuer Inode je Konstruktion) durch eine Fassung ohne `(?i)`, ohne Sperre versteckter Dateien, ohne `-MultiViews` und
 * ohne Ausweichregel; `shell.PHP`, `x.Phtml`, `.user.ini` und `.hidden.txt` fielen durch. Ohne Schutz wurde die Datei
 * gelöscht. Großgeschriebene Bildendungen (`IMG_0001.JPG`) bekamen `Content-Disposition: attachment` und keinen Bild-Cache.
 */

declare(strict_types=1);

use CMS\Services\MediaService;

/** Muster der FilesMatch-Blöcke einer .htaccess als PHP-Regex (Apache nutzt PCRE; `(?i)` gilt wie in PHP). */
$uhFilesMatch = static function (string $content): array {
    preg_match_all('/<FilesMatch\s+"([^"]+)">/', $content, $m);

    return array_map(static fn (string $pattern): string => '~' . str_replace('~', '\~', $pattern) . '~', $m[1]);
};
/** Abschnitt eines FilesMatch-Blocks (bis zum schließenden Tag). */
$uhBlock = static function (string $content, int $index): string {
    $offset = -1;
    for ($i = 0; $i <= $index; $i++) {
        $offset = strpos($content, '<FilesMatch', $offset + 1);
        if ($offset === false) {
            return '';
        }
    }
    $end = strpos($content, '</FilesMatch>', $offset);

    return $end === false ? '' : substr($content, $offset, $end - $offset);
};
$uhService = static function (string $dir): MediaService {
    $class = new ReflectionClass(MediaService::class);
    $service = $class->newInstanceWithoutConstructor();
    $class->getProperty('uploadPath')->setValue($service, $dir);

    return $service;
};
$uhTempDir = static function (): string {
    $dir = sys_get_temp_dir() . '/cms-436-uploads-' . bin2hex(random_bytes(4));
    mkdir($dir, 0755, true);

    return $dir;
};
$uhCleanup = static function (string $dir): void {
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    @rmdir($dir);
};

T::run('Audit 4.3.6 FILES-03/FILES-06: erzeugte uploads/.htaccess sperrt wie die mitgelieferte, Bildregel ohne Groß-/Kleinschreibung', static function () use ($uhFilesMatch, $uhBlock, $uhService): void {
    $build = (new ReflectionClass(MediaService::class))->getMethod('buildUploadsProtectionContent');
    $shipped = (string) file_get_contents(ABSPATH . 'uploads/.htaccess');
    foreach (['mit Schutz' => true, 'ohne Schutz' => false] as $label => $enabled) {
        $content = (string) $build->invoke($uhService(sys_get_temp_dir()), $enabled);
        T::check(str_starts_with($content, MediaService::UPLOADS_POLICY_MARKER . "\n"), $label . ': Kennzeile der Fassung');
        T::check(preg_match('/^Options\s+(?=.*-Indexes)(?=.*-MultiViews)(?=.*-ExecCGI).*$/m', $content) === 1, $label . ': Options -Indexes -MultiViews -ExecCGI');
        $patterns = $uhFilesMatch($content);
        $deny = $patterns[0] ?? '~^$~';
        foreach (['shell.PHP', 'x.Phtml', 'a.php5', 'a.PHAR', 'x.cgi', '.user.ini', '.hidden.txt', '.htaccess', 'b.JSP'] as $name) {
            T::check(preg_match($deny, $name) === 1, $label . ': gesperrt ' . $name);
        }
        foreach (['bild.jpg', 'foto.JPG', 'doku.pdf', 'php-handbuch.pdf', 'a.php.png'] as $name) {
            T::check(preg_match($deny, $name) !== 1, $label . ': nicht gesperrt ' . $name);
        }
        $denyBlock = $uhBlock($content, 0);
        T::check(str_contains($denyBlock, '<IfModule mod_authz_core.c>') && str_contains($denyBlock, 'Require all denied')
            && str_contains($denyBlock, '<IfModule !mod_authz_core.c>') && str_contains($denyBlock, 'Deny from all'), $label . ': Ausweichregel ohne mod_authz_core');
        // Dieselbe Sperre wie die mitgelieferte Datei.
        T::same($uhFilesMatch($shipped)[0] ?? null, $deny, $label . ': Sperrmuster gleich CMS/uploads/.htaccess');
    }

    $enabled = (string) $build->invoke($uhService(sys_get_temp_dir()), true);
    $image = $uhFilesMatch($enabled)[1] ?? '~^$~';
    foreach (['IMG_0001.JPG', 'foto.jpg', 'a.JPEG', 'b.Png', 'c.WEBP', 'd.avif', 'e.GIF', 'f.ico', 'g.BMP'] as $name) {
        T::check(preg_match($image, $name) === 1, 'Bildregel (inline, Cache) greift für ' . $name);
    }
    foreach (['a.pdf', 'b.svg', 'c.JPG.php'] as $name) {
        T::check(preg_match($image, $name) !== 1, 'Bildregel greift nicht für ' . $name);
    }
    T::check(str_contains($uhBlock($enabled, 1), 'Header always set Content-Disposition "inline"') && str_contains($uhBlock($enabled, 1), 'Header set Cache-Control'), 'Bildregel: inline und Cache-Control');
    $disabled = (string) $build->invoke($uhService(sys_get_temp_dir()), false);
    T::check(!str_contains($disabled, 'Content-Disposition') && !str_contains($disabled, 'Cache-Control'), 'ohne Schutz: keine erzeugten Kopf- und Cache-Regeln');

    // CMS/.htaccess: Cache-Regel für Bilder ebenfalls ohne Rücksicht auf Groß-/Kleinschreibung.
    $main = (string) file_get_contents(ABSPATH . '.htaccess');
    T::check(preg_match('/<FilesMatch "(\(\?i\)[^"]*jpg[^"]*)">/', $main, $m) === 1, 'CMS/.htaccess: Bild-Cache-Regel mit (?i)');
    $mainImage = '~' . ($m[1] ?? '^$') . '~';
    T::check(preg_match($mainImage, 'IMG_0001.JPG') === 1 && preg_match($mainImage, 'logo.SVG') === 1 && preg_match($mainImage, 'a.css') !== 1, 'CMS/.htaccess: IMG_0001.JPG bekommt den Bild-Cache');
});

T::run('Audit 4.3.6 FILES-04: uploads/.htaccess wird nur bei Änderung geschrieben, nicht bei jeder Instanziierung', static function () use ($uhService, $uhTempDir, $uhCleanup): void {
    $dir = $uhTempDir();
    $file = $dir . '/.htaccess';
    try {
        // Ältere erzeugte Fassung (4.3.5) wird beim ersten Konstruieren einmal ersetzt.
        file_put_contents($file, "Options -Indexes\n<FilesMatch \"\\.(php[0-9]?|phtml)$\">\n    Require all denied\n</FilesMatch>\n");
        new MediaService($dir);
        clearstatcache();
        T::check(str_starts_with((string) file_get_contents($file), MediaService::UPLOADS_POLICY_MARKER . "\n"), 'ältere Fassung beim ersten Start angeglichen');
        touch($file, time() - 3600);
        clearstatcache();
        $before = [fileinode($file), filemtime($file)];
        new MediaService($dir);
        new MediaService($dir);
        clearstatcache();
        T::same($before, [fileinode($file), filemtime($file)], 'zwei weitere Instanzen: Inode und mtime unverändert');
        T::same([], glob($dir . '/cmsmedia_*') ?: [], 'keine Zwischendateien im Upload-Ordner');

        $service = $uhService($dir);
        $sync = (new ReflectionClass(MediaService::class))->getMethod('syncUploadsProtection');
        $current = (string) file_get_contents($file);
        T::same(true, $sync->invoke($service, true), 'Abgleich mit gleichem Inhalt gelingt');
        clearstatcache();
        T::same($before, [fileinode($file), filemtime($file)], 'gleicher Inhalt: nicht neu geschrieben');
        T::same($current, (string) file_get_contents($file), 'Inhalt unverändert');

        // Schutz ausschalten löscht nichts, entfernt nur die erzeugten Kopf- und Cache-Regeln.
        T::same(true, $sync->invoke($service, false), 'Schutz aus');
        clearstatcache();
        T::check(is_file($file), 'uploads/.htaccess bleibt bestehen');
        $off = (string) file_get_contents($file);
        T::check(str_contains($off, 'Require all denied') && str_contains($off, '-MultiViews') && !str_contains($off, 'Content-Disposition'), 'Sperre bleibt, Kopfregeln entfernt');
    } finally {
        $uhCleanup($dir);
    }

    // Mitgelieferte Datei ohne Kennzeile (frische Installation): einmal durch die vollständige Fassung ersetzt.
    $dir = $uhTempDir();
    try {
        copy(ABSPATH . 'uploads/.htaccess', $dir . '/.htaccess');
        new MediaService($dir);
        $content = (string) file_get_contents($dir . '/.htaccess');
        T::check(str_starts_with($content, MediaService::UPLOADS_POLICY_MARKER . "\n") && str_contains($content, 'Content-Disposition "inline"'), 'frische Installation: vollständige Fassung geschrieben');
    } finally {
        $uhCleanup($dir);
    }

    $source = (string) file_get_contents(ABSPATH . 'core/Services/MediaService.php');
    $ctor = substr($source, (int) strpos($source, 'public function __construct('), 2600);
    T::check(str_contains($ctor, 'if (!$this->uploadsProtectionIsCurrent()) {'), 'Konstruktor schreibt nur ohne aktuelle Kennzeile');
});
