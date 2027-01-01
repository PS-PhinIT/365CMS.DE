<?php
/**
 * Audit 4.2.0 (AP-05): Sicherheits-Header in zwei Schichten – Core (PHP) und Apache-Fallback (`CMS/.htaccess`).
 * Ohne Datenbank (Quelltext-Verträge). Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

/**
 * Alle `Header`-Direktiven der .htaccess mit ihrem Bereich (4.5.1: eigene Abschnitte für Apache und LiteSpeed).
 *
 * @return list<array{server: string, files: string, action: string, name: string, value: string, condition: string}>
 *         server: 'apache' (`<IfModule !LiteSpeed>`), 'litespeed' (`<IfModule LiteSpeed>`) oder 'alle'; files: Muster von `<FilesMatch>`
 */
$ap05Directives = static function (): array {
    $directives = [];
    $stack = [];
    foreach (file(ABSPATH . '.htaccess', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if (preg_match('/^<\/\w+>$/', $line) === 1) {
            array_pop($stack);
        } elseif (preg_match('/^<(\w+)\s+(.*)>$/', $line, $m) === 1) {
            $stack[] = [strtolower($m[1]), trim($m[2], '"')];
        } elseif (preg_match('/^Header\s+(?:always\s+)?(\w+)\s+([A-Za-z-]+)(?:\s+"([^"]*)")?(?:\s+(?:"(expr=[^"]*)"|(env=\S+)))?$/', $line, $m) === 1) {
            $server = 'alle';
            $files = '';
            foreach ($stack as [$container, $argument]) {
                $server = $container === 'ifmodule' ? (['!LiteSpeed' => 'apache', 'LiteSpeed' => 'litespeed'][$argument] ?? $server) : $server;
                $files = $container === 'filesmatch' ? $argument : $files;
            }
            $directives[] = ['server' => $server, 'files' => $files, 'action' => strtolower($m[1]), 'name' => strtolower($m[2]), 'value' => $m[3] ?? '', 'condition' => ($m[4] ?? '') . ($m[5] ?? '')];
        } elseif (str_starts_with($line, 'Header')) {
            throw new RuntimeException('Header-Direktive nicht lesbar: ' . $line);
        }
    }

    return $directives;
};

/**
 * Globale Vorgaben für Apache (ohne `env=`-Bedingung, CSP und HSTS mit eigener Bedingung gesondert geprüft): Name (klein) => [Direktive, Wert].
 *
 * @return array<string, array{0: string, 1: string}>
 */
$ap05Htaccess = static function () use ($ap05Directives): array {
    $rules = [];
    foreach ($ap05Directives() as $d) {
        if ($d['server'] !== 'litespeed' && $d['files'] === '' && in_array($d['action'], ['set', 'setifempty'], true) && !str_starts_with($d['condition'], 'env=') && !str_contains($d['condition'], 'reqenv(')) {
            $rules[$d['name']] = [$d['action'], $d['value']];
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

T::run('4.5.1: Apache ergänzt Header nur, wenn die Antwort noch keinen hat (PHP-FPM und mod_php)', static function () use ($ap05Directives): void {
    $names = [];
    foreach ($ap05Directives() as $d) {
        if ($d['server'] !== 'apache') {
            continue;
        }
        $names[$d['name']] = true;
        T::same('setifempty', $d['action'], $d['name'] . ': `setifempty`');
        // `always` sieht nur die Kopfzeilen von PHP-FPM; was mod_php setzt, zeigt erst resp(). Sonst steht der Header doppelt da.
        $own = "-z resp('" . $d['name'] . "')";
        T::check(str_contains(strtolower($d['condition']), $own), $d['name'] . ': Bedingung ' . $own, $d['condition']);
        T::check(!str_contains($d['condition'], '||') || str_contains($d['condition'], "(%{REQUEST_STATUS} -ne 304 || -z resp('Cross-Origin-Opener-Policy'))"), $d['name'] . ': keine gelockerte Bedingung', $d['condition']);
    }
    $names = array_keys($names);
    sort($names);
    T::same(['content-security-policy', 'cross-origin-opener-policy', 'cross-origin-resource-policy', 'permissions-policy', 'referrer-policy', 'strict-transport-security',
        'x-content-type-options', 'x-frame-options', 'x-xss-protection'], $names, 'alle neun Sicherheits-Header haben eine Vorgabe');

    // Eine 304 des Core ohne CSP darf keine CSP ohne Nonce bekommen: Der Browser übernähme sie in die gespeicherte Seite.
    $general = array_values(array_filter($ap05Directives(), static fn (array $d): bool => $d['server'] === 'apache' && $d['name'] === 'content-security-policy' && str_contains($d['value'], "script-src 'self'")));
    T::same(1, count($general), 'eine allgemeine CSP');
    T::check(str_contains($general[0]['condition'] ?? '', "(%{REQUEST_STATUS} -ne 304 || -z resp('Cross-Origin-Opener-Policy'))"), 'keine allgemeine CSP für 304 des Core', $general[0]['condition'] ?? '');
    $order = array_column(array_filter($ap05Directives(), static fn (array $d): bool => $d['server'] === 'apache'), 'name');
    T::check(array_search('cross-origin-opener-policy', $order, true) > array_search('content-security-policy', array_reverse($order, true), true), 'COOP steht hinter der CSP (Kennzeichen für Antworten des Core)');
});

T::run('4.5.1: LiteSpeed bekommt kein `setifempty`, statische Dateien dieselben Vorgaben, Core-Werte bleiben', static function () use ($ap05Directives, $ap05PhpHeaderValues): void {
    $all = $ap05Directives();
    $apache = [];
    $litespeed = [];
    $known = ['set', 'append', 'merge', 'add', 'unset'];
    foreach ($all as $d) {
        if ($d['server'] === 'apache') {
            $apache[$d['name']][] = $d['value'];
            continue;
        }
        T::check(in_array($d['action'], $known, true), 'LiteSpeed kennt „' . $d['action'] . '“ (' . $d['name'] . ')');
        T::check(!str_starts_with($d['condition'], 'expr='), $d['name'] . ': keine Bedingung mit expr= außerhalb des Apache-Abschnitts');
        if ($d['server'] === 'litespeed') {
            $litespeed[] = $d;
        }
    }
    $find = static fn (string $name): array => array_values(array_filter($litespeed, static fn (array $d): bool => $d['name'] === $name && $d['action'] === 'set'));
    T::same(1, count(array_filter($litespeed, static fn (array $d): bool => $d['action'] === 'unset' && $d['name'] === 'setifempty' && $d['files'] === '')), 'Sicherheitsnetz entfernt „setifempty“');

    $php = $ap05PhpHeaderValues();
    foreach ($apache as $name => $values) {
        $set = $find($name);
        T::same([], array_diff($values, array_column($set, 'value')), $name . ': Werte wie unter Apache');
        // `set` überschreibt Core-Werte: erlaubt nur für feste Werte; alles andere ausschließlich für statische Dateien.
        foreach ($set as $d) {
            if ($d['files'] === '') {
                T::same(1, count(array_unique($php[$name] ?? [])), $name . ': ohne FilesMatch nur, wenn der Core immer denselben Wert sendet');
                T::check(!in_array($name, ['x-frame-options', 'referrer-policy', 'content-security-policy', 'cross-origin-resource-policy', 'strict-transport-security'], true), $name . ': nie für Antworten des Core');
            }
        }
    }

    $patterns = array_values(array_unique(array_filter(array_column($litespeed, 'files'))));
    T::same(1, count($patterns), 'ein FilesMatch im LiteSpeed-Abschnitt');
    $regex = '~' . str_replace('~', '\~', $patterns[0] ?? '^$') . '~';
    foreach (['admin.css', 'admin.js', 'x.mjs', 'logo.png', 'BILD.JPG', 'a.webp', 'a.avif', 'a.svg', 'a.ico', 'a.woff2', 'a.ttf', 'a.pdf', 'a.mp4', 'a.mp3', 'a.zip', 'seite.html', 'robots.txt', 'theme.json', 'a.xml', 'a.docx'] as $file) {
        T::check(preg_match($regex, $file) === 1, 'Vorgaben für ' . $file);
    }
    foreach (['index.php', 'orders.php', 'install.php', 'media-file', 'admin', '', 'a.css.php', 'php', 'css'] as $file) {
        T::check(preg_match($regex, $file) !== 1, 'keine Vorgaben für „' . $file . '“');
    }

    // Spätere Direktive gewinnt: Uploads ohne Skripte, öffentliche Bilder und Schriften `cross-origin`.
    $csp = $find('content-security-policy');
    T::same(['', 'env=CMS_UPLOAD_REQUEST'], array_column($csp, 'condition'), 'CSP: erst allgemein, dann Uploads');
    T::check(str_contains($csp[1]['value'] ?? '', "script-src 'none'"), 'Upload-CSP ohne Skripte');
    $corp = array_map(static fn (array $d): array => [$d['value'], $d['condition']], $find('cross-origin-resource-policy'));
    T::same([['same-site', ''], ['cross-origin', 'env=CMS_FONT_REQUEST'], ['cross-origin', 'env=CMS_PUBLIC_IMAGE_REQUEST']], $corp, 'CORP: same-site, danach die Ausnahmen');
    T::same(['env=HTTPS'], array_column($find('strict-transport-security'), 'condition'), 'HSTS nur über HTTPS');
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
    $imagePos = strrpos($htaccess, 'Header always set Cross-Origin-Resource-Policy "cross-origin" env=CMS_PUBLIC_IMAGE_REQUEST');
    T::check($imagePos !== false && $globalPos !== false && $imagePos > $globalPos, 'Bildregel steht nach der globalen CORP-Regel (spätere Direktive gewinnt)');

    // Gleiche Endungen in Apache, Core (/media-file) und nginx-Beispiel.
    T::check(preg_match('/\\\\\.\(\?:([a-z0-9|?]+)\)\$$/i', $env[1] ?? '', $ext) === 1, 'Endungsgruppe in der SetEnvIf-Regel');
    $apache = $ap05Extensions($ext[1] ?? '');
    $delivery = (string) file_get_contents(ABSPATH . 'core/Services/MediaDeliveryService.php');
    T::check(preg_match('/INLINE_EXTENSIONS = \[([^\]]+)\]/', $delivery, $inline) === 1, 'MediaDeliveryService::INLINE_EXTENSIONS gefunden');
    $core = $ap05Extensions(str_replace(["'", ' ', ','], ['', '', '|'], $inline[1] ?? ''));
    T::same($apache, $core, 'Apache und /media-file: dieselben Bildendungen');
    T::check(preg_match('/if \(\$inline && !\$this->isPrivateMemberPath\(\$relativePath\) && !headers_sent\(\)\) \{\s*header\(\'Cross-Origin-Resource-Policy: cross-origin\', true\);/', $delivery) === 1,
        'MediaDeliveryService: cross-origin nur für inline ausgelieferte, nicht private Bilder');
    T::check(strpos($delivery, 'Cross-Origin-Resource-Policy: cross-origin') < strpos($delivery, '->sendConditionalHeaders('), 'MediaDeliveryService: CORP auch in der 304-Antwort');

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
    T::check(preg_match('/^\s*Header\s+always\s+setifempty\s+Content-Security-Policy\s+"default-src \'self\'; script-src \'self\';[^"]+"\s+"expr=[^"]*&& -z resp\(\'Content-Security-Policy-Report-Only\'\)"\s*$/m', $htaccess) === 1,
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
