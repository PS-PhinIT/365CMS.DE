<?php
/**
 * Audit 4.2.0 (AP-05): Sicherheits-Header in zwei Schichten – Core (PHP) und Apache-Fallback (`CMS/.htaccess`).
 * Ohne Datenbank (Quelltext-Verträge). Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

/**
 * Globale Header-Direktiven der .htaccess (ohne `env=`-Bedingung): Name (klein) => [Direktive, Wert].
 *
 * @return array<string, array{0: string, 1: string}>
 */
$ap05Htaccess = static function (): array {
    $rules = [];
    foreach (file(ABSPATH . '.htaccess', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*Header\s+always\s+(set|setifempty)\s+([A-Za-z][A-Za-z-]*)\s+"([^"]*)"\s*$/', $line, $m) === 1) {
            $rules[strtolower($m[2])] = [$m[1], $m[3]];
        }
    }

    return $rules;
};

/**
 * Header, die der Core an mehreren Stellen mit unterschiedlichem oder berechnetem Wert setzt.
 *
 * @return array<string, list<string>> Name (klein) => Werte ('' = berechnet)
 */
$ap05PhpHeaderValues = static function (): array {
    $values = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $path = $file->getPathname();
        if (!str_ends_with($path, '.php') || preg_match('#/(?:vendor|assets|uploads|cache|logs|backups)/#', $path) === 1) {
            continue;
        }
        $source = (string) file_get_contents($path);
        if (preg_match_all('/\bheader\(\s*([\'"])([A-Za-z][A-Za-z-]*):\s*([^\'"]*)/', $source, $matches, PREG_SET_ORDER) < 1) {
            continue;
        }
        foreach ($matches as $m) {
            $values[strtolower($m[2])][] = trim($m[3]);
        }
    }

    return $values;
};

T::run('AP-05 / 05.3: Apache-Fallback überschreibt keine Header, die der Core je Route anders setzt', static function () use ($ap05Htaccess, $ap05PhpHeaderValues): void {
    $rules = $ap05Htaccess();
    $php = $ap05PhpHeaderValues();

    // Feste Erwartung: Newsletter-Vorschau (SAMEORIGIN) und Seiten mit Token in der URL (no-referrer) hängen daran.
    foreach (['x-frame-options', 'referrer-policy'] as $name) {
        T::check(isset($rules[$name]), $name . ' ist in der .htaccess als Fallback gesetzt');
        T::same('setifempty', $rules[$name][0] ?? '', $name . ': Fallback ergänzt nur, überschreibt nicht (`setifempty`)');
        T::check(count(array_unique($php[$name] ?? [])) > 1, $name . ': der Core setzt je Route unterschiedliche Werte');
    }

    // Allgemein: jeder global gesetzte Header, den der Core mit mehreren Werten sendet, darf nicht mit `set` überschrieben werden.
    foreach ($rules as $name => [$directive, $value]) {
        $coreValues = array_values(array_unique($php[$name] ?? []));
        if (count($coreValues) > 1) {
            T::same('setifempty', $directive, $name . ': Core-Werte ' . implode(' | ', $coreValues) . ' brauchen `setifempty`');
        }
    }
});

T::run('AP-05 / 05.3: Core und Apache-Fallback senden dieselben festen Header', static function () use ($ap05Htaccess): void {
    $rules = $ap05Htaccess();
    $security = (string) file_get_contents(ABSPATH . 'core/Security.php');

    foreach (['X-Content-Type-Options' => 'nosniff', 'X-XSS-Protection' => '0', 'Cross-Origin-Opener-Policy' => 'same-origin', 'Cross-Origin-Resource-Policy' => 'same-site'] as $name => $expected) {
        T::same($expected, $rules[strtolower($name)][1] ?? '', $name . ' (.htaccess)');
        T::check(str_contains($security, "header('" . $name . ': ' . $expected . "');"), $name . ' (Security.php) = ' . $expected);
    }

    // Permissions-Policy: gleiche Verbote in beiden Schichten (Apache `always set` ersetzt sonst die Core-Werte).
    $directives = static function (string $value): array {
        $items = array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== '');
        sort($items);

        return array_values($items);
    };
    $found = preg_match("/header\\('Permissions-Policy: ([^']+)'\\);/", $security, $m) === 1;
    T::check($found, 'Permissions-Policy wird im Core gesetzt');
    T::same($directives($rules['permissions-policy'][1] ?? ''), $directives($found ? $m[1] : ''), 'Permissions-Policy: Core und .htaccess stimmen überein');
});

/*
 * Nachtrag 13.12.2026 (Gegenprobe unter Apache 2.4 mit PHP-FPM und Chromium): TMP-AP05-3 bis TMP-AP05-7, INFO-3.
 */

/** Endungen aus einer Alternativgruppe `(?:a|jpe?g|…)` als Liste ausgeschriebener Endungen. */
$ap05Extensions = static function (string $group): array {
    $out = [];
    foreach (explode('|', $group) as $item) {
        $item = strtolower(trim($item));
        if (preg_match('/^([a-z0-9]*)([a-z0-9])\?([a-z0-9]*)$/', $item, $m) === 1) {
            $out[] = $m[1] . $m[3];
            $out[] = $m[1] . $m[2] . $m[3];
        } elseif ($item !== '') {
            $out[] = $item;
        }
    }
    $out = array_values(array_unique($out));
    sort($out);

    return $out;
};

T::run('AP-05 / INFO-3 (entschieden 13.12.2026): CORP `cross-origin` nur für öffentliche Rasterbilder unter uploads/', static function () use ($ap05Htaccess, $ap05Extensions): void {
    $htaccess = (string) file_get_contents(ABSPATH . '.htaccess');
    $rules = $ap05Htaccess();

    // Der Core entscheidet je Antwort (MediaDeliveryService); `set` würde `cross-origin` auf Apache wieder überschreiben.
    T::same(['setifempty', 'same-site'], $rules['cross-origin-resource-policy'] ?? [], 'Globale CORP: `setifempty same-site`');

    T::check(preg_match('/^\s*SetEnvIfNoCase\s+Request_URI\s+"([^"]+)"\s+CMS_PUBLIC_IMAGE_REQUEST=1\s*$/m', $htaccess, $env) === 1, 'SetEnvIf für öffentliche Bilder vorhanden');
    $regex = '~' . str_replace('~', '\~', $env[1] ?? '^$') . '~i';
    foreach (['/uploads/2026/12/bild.png', '/uploads/2026/12/Bild.JPG', '/uploads/a.jpeg', '/uploads/x/y/z.webp', '/uploads/a.avif', '/uploads/a.gif', '/cms/uploads/2026/a.png'] as $uri) {
        T::check(preg_match($regex, $uri) === 1, 'cross-origin für ' . $uri);
    }
    foreach (['/uploads/member/1/a.png', '/uploads/import/a.jpg', '/uploads/a.svg', '/uploads/a.html', '/uploads/a.pdf', '/uploads/a.js', '/uploads/a.png.html', '/uploads/fonts/a.css', '/assets/images/a.png', '/index.php', '/uploads/'] as $uri) {
        T::check(preg_match($regex, $uri) !== 1, 'kein cross-origin für ' . $uri);
    }

    $globalPos = strpos($htaccess, 'Header always setifempty Cross-Origin-Resource-Policy "same-site"');
    $imagePos = strpos($htaccess, 'Header always set Cross-Origin-Resource-Policy "cross-origin" env=CMS_PUBLIC_IMAGE_REQUEST');
    T::check($imagePos !== false && $globalPos !== false && $imagePos > $globalPos, 'Bildregel steht nach der globalen CORP-Regel (spätere Direktive gewinnt)');

    // Gleiche Endungen in Apache, Core (/media-file) und nginx-Beispiel.
    T::check(preg_match('/\\\\\.\(\?:([a-z0-9|?]+)\)\$$/i', $env[1] ?? '', $ext) === 1, 'Endungsgruppe in der SetEnvIf-Regel');
    $apache = $ap05Extensions($ext[1] ?? '');
    $delivery = (string) file_get_contents(ABSPATH . 'core/Services/MediaDeliveryService.php');
    T::check(preg_match('/INLINE_EXTENSIONS = \[([^\]]+)\]/', $delivery, $inline) === 1, 'MediaDeliveryService::INLINE_EXTENSIONS gefunden');
    $core = $ap05Extensions(str_replace(["'", ' ', ','], ['', '', '|'], $inline[1] ?? ''));
    T::same($apache, $core, 'Apache und /media-file: dieselben Bildendungen');
    T::check(preg_match('/if \(\$inline && !\$this->isPrivateMemberPath\(\$relativePath\)\) \{\s*header\(\'Cross-Origin-Resource-Policy: cross-origin\', true\);/', $delivery) === 1,
        'MediaDeliveryService: cross-origin nur für inline ausgelieferte, nicht private Bilder');

    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/INSTALLATION.md');
    preg_match_all('/^location ~\* \^\/uploads\/\.\+\\\\\.\(\?:([a-z0-9|?]+)\)\$ \{\n(?:    [^\n]*\n)*?    add_header Cross-Origin-Resource-Policy "cross-origin" always;/m', $doc, $nginx);
    T::same(2, count($nginx[1]), 'INSTALLATION.md: nginx-Location mit CORP cross-origin in beiden Sprachfassungen');
    foreach ($nginx[1] as $i => $group) {
        T::same($apache, $ap05Extensions($group), 'nginx #' . ($i + 1) . ': dieselben Bildendungen wie Apache');
    }
});

T::run('AP-05 / TMP-AP05-3, TMP-AP05-5: uploads/.htaccess ist für Apache lesbar und doppelt Cache-Control nicht', static function (): void {
    $class = new ReflectionClass(\CMS\Services\MediaService::class);
    $service = $class->newInstanceWithoutConstructor();
    $dir = sys_get_temp_dir() . '/cms-ap05-uploads-' . bin2hex(random_bytes(4));
    mkdir($dir, 0755, true);
    $old = umask(0077);
    try {
        $class->getProperty('uploadPath')->setValue($service, $dir);
        T::same(true, $class->getMethod('syncUploadsProtection')->invoke($service, true), 'Schutzdatei geschrieben');
        $file = $dir . '/.htaccess';
        // Apache liest die Datei selbst; unter PHP-FPM läuft PHP oft unter einem anderen Benutzer.
        T::same('0644', sprintf('%04o', fileperms($file) & 0777), 'uploads/.htaccess: 0644 (auch mit umask 0077)');
        $content = (string) file_get_contents($file);
        T::check(preg_match('/^\s*Header\s+set\s+Cache-Control\s+"public, max-age=\d+/m', $content) === 1, 'Cache-Control mit `Header set` (ersetzt den Wert der Haupt-.htaccess)');
        T::check(preg_match('/^\s*Header\s+always\s+set\s+Cache-Control/m', $content) !== 1, 'kein `Header always set Cache-Control` (zweiter, widersprüchlicher Kopf)');
    } finally {
        umask($old);
        @unlink($dir . '/.htaccess');
        @rmdir($dir);
    }
});

T::run('AP-05 / TMP-AP05-6: Im Debug-Modus (nur Report-Only) ergänzt Apache keine erzwungene Fallback-CSP', static function (): void {
    $htaccess = (string) file_get_contents(ABSPATH . '.htaccess');
    T::check(preg_match('/^\s*Header\s+always\s+setifempty\s+Content-Security-Policy\s+"[^"]+"\s+"expr=-z resp\(\'Content-Security-Policy-Report-Only\'\)"\s*$/m', $htaccess) === 1,
        'CSP-Fallback nur, wenn die Antwort keine Report-Only-CSP trägt');
    $security = (string) file_get_contents(ABSPATH . 'core/Security.php');
    T::check(str_contains($security, "header('Content-Security-Policy-Report-Only: ' . \$reportOnlyCsp);"), 'Core sendet im Debug-Modus Report-Only (Gegenstück der Bedingung)');
});

T::run('AP-05 / TMP-AP05-7: Authorization-Kopf erreicht PHP auch unter PHP-FPM', static function (): void {
    $htaccess = (string) file_get_contents(ABSPATH . '.htaccess');
    $cond = strpos($htaccess, "RewriteCond %{HTTP:Authorization} .\n    RewriteRule ^ - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]");
    T::check($cond !== false, '.htaccess reicht Authorization als HTTP_AUTHORIZATION weiter');
    $firstLast = preg_match('/^\s*RewriteRule\s+\S+\s+\S+\s+\[[^\]]*\bL\b/m', $htaccess, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : PHP_INT_MAX;
    T::check($cond !== false && $cond < $firstLast, 'Regel steht vor der ersten Regel mit [L]');
    $jwt = (string) file_get_contents(ABSPATH . 'core/Services/JwtService.php');
    T::check(str_contains($jwt, "\$_SERVER['REDIRECT_HTTP_AUTHORIZATION']"), 'JwtService liest auch REDIRECT_HTTP_AUTHORIZATION (nach der Umleitung auf index.php)');
});
