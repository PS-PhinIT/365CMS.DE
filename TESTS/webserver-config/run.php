<?php
/**
 * Webserver & .htaccess (4.3.8, Diagnose → Webserver).
 *
 * Teil 1 ohne Server: Prüfer, Korrekturen, Regelauswertung, Vorlagen, Hoster-Daten.
 * Teil 2 mit Apache (`apache2`/`httpd` im PATH, sonst übersprungen): Meldet der Prüfer genau dann einen Fehler, wenn Apache
 * mit 500 antwortet, und verschwindet der 500 nach der Korrektur?
 * Teil 3 per HTTP an einer Wegwerf-Installation (`CMS_TEST_DB_*`): Adminseite, Beheben, Zurücksetzen, Wiederherstellen,
 * Live-Prüfung; mit Apache und `php-fpm` zusätzlich Selbsttest mit Zurücknehmen, mit nginx die mitgelieferten nginx-Regeln.
 *
 * Aufruf: php TESTS/webserver-config/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once __DIR__ . '/ServerProcess.php';
T::$verbose = in_array('-v', $argv ?? [], true);

use CMS\Services\WebServer\HosterCatalog;
use CMS\Services\WebServer\HtaccessInspector;
use CMS\Services\WebServer\RewriteRuleSet;
use CMS\Services\WebServer\WebServerConfigService;
use CMS\Services\WebServer\WebServerDetector;

$root = dirname(__DIR__, 2) . '/CMS/';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root);
}
foreach (['WebServerDetector', 'HtaccessInspector', 'RewriteRuleSet', 'HosterCatalog', 'WebServerConfigService'] as $class) {
    require_once $root . 'core/Services/WebServer/' . $class . '.php';
}

$inspector = new HtaccessInspector();
$fpm = ['sapi' => 'fpm-fcgi', 'server' => 'apache', 'area' => 'other'];
$errors = static fn (string $content, array $context = []): array => array_values(array_filter($inspector->inspect($content, $context + $fpm), static fn (array $i): bool => $i['severity'] === 'error'));
$shipped = (string) file_get_contents($root . '.htaccess');

/**
 * Name => [Inhalt, erwarteter Code oder '' (kein Fehler), automatisch lösbar, antwortet Apache mit 500?]
 */
$cases = [
    'mitgelieferte Datei' => [$shipped, '', true, false],
    'leer' => ['', '', true, false],
    'Kommentar mit Fortsetzung' => ["# a \\\nKeineDirektive x\nOptions -Indexes\n", '', true, false],
    'Fortsetzungszeile' => ["RewriteEngine On\nRewriteRule ^a$ \\\n  /b.txt [L]\n", '', true, false],
    'Anführungszeichen und Leerzeichen' => ["RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} \"bad bot\" [NC,OR]\nRewriteCond %{HTTP_USER_AGENT} foo\\ bar\nRewriteRule \"^a b$\" - [F]\n", '', true, false],
    'Flags mit Werten' => ["RewriteEngine On\nRewriteRule ^x$ /y.txt [R=301,L,E=A:1,CO=n:v:localhost]\n", '', true, false],
    'If und FilesMatch' => ["<If \"%{REQUEST_URI} =~ m#^/x#\">\nHeader set X-A \"1\"\n</If>\n<FilesMatch \"(?i)\\.(?:bak|old)$\">\nRequire all denied\n</FilesMatch>\n", '', true, false],
    'IfModule php_value' => ["<IfModule mod_php.c>\nphp_value memory_limit 256M\n</IfModule>\n", '', true, false],
    'RequireAll' => ["<RequireAll>\nRequire all granted\nRequire not ip 203.0.113.7\n</RequireAll>\n", '', true, false],
    'BOM' => ["\xEF\xBB\xBFOptions -Indexes\n", 'bom', true, true],
    'UTF-16' => ["\xFF\xFEO\0p\0t\0i\0o\0n\0s\0", 'encoding', false, true],
    'Bereich nicht geschlossen' => ["<IfModule mod_rewrite.c>\nRewriteEngine On\n", 'container_unclosed', true, false],
    'innerer Bereich nicht geschlossen' => ["<IfModule mod_headers.c>\n    <FilesMatch \"\\.css$\">\n        Header set X-A 1\n</IfModule>\nOptions -Indexes\n", 'container_unclosed', true, true],
    'zwei Bereiche nicht geschlossen' => ["<IfModule mod_headers.c>\n<IfModule mod_expires.c>\nExpiresActive On\n", 'container_unclosed', true, false],
    'FilesMatch nicht geschlossen' => ["<FilesMatch \"x\">\nRequire all denied\n", 'container_unclosed', true, true],
    'Brotli-Stufe (bis 4.3.7 mitgeliefert)' => ["<IfModule mod_brotli.c>\nBrotliCompressionQuality 6\n</IfModule>\n", 'server_directive', true, true],
    'Bereich zu viel geschlossen' => ["Options -Indexes\n</IfModule>\n", 'container_stray', true, true],
    'Klammer fehlt' => ["<IfModule mod_headers.c\nHeader set X-A 1\n</IfModule>\n", 'container_bracket', true, true],
    'Directory' => ["<Directory /tmp>\nRequire all denied\n</Directory>\nOptions -Indexes\n", 'server_container', true, true],
    'Location verschachtelt' => ["<IfModule mod_headers.c>\n<Location /x>\nHeader set X-A 1\n</Location>\n</IfModule>\n", 'server_container', true, true],
    'ServerName' => ["ServerName example.org\n", 'server_directive', true, true],
    'AllowOverride' => ["AllowOverride All\n", 'server_directive', true, true],
    'Schreibfehler' => ["RewritEngine On\nRewriteRule ^a$ - [F]\n", 'directive_typo', true, true],
    'Konfliktmarke' => ["<<<<<<< HEAD\nOptions -Indexes\n=======\nOptions -MultiViews\n>>>>>>> main\n", 'merge_marker', true, true],
    'Options gemischt' => ["Options FollowSymLinks -Indexes\n", 'options_mixed', true, true],
    'Options unbekannt' => ["Options +Foo\n", 'options_unknown', false, true],
    'php_value ohne mod_php' => ["php_value memory_limit 256M\nphp_flag display_errors off\n", 'php_value', true, true],
    'Flags mit Leerzeichen' => ["RewriteEngine On\nRewriteRule ^a$ /b.txt [R=301, L]\n", 'rewrite_flag_space', true, true],
    'Flags ohne Klammern' => ["RewriteEngine On\nRewriteRule ^a$ /b.txt L\n", 'rewrite_flags', true, true],
    'Flag unbekannt' => ["RewriteEngine On\nRewriteRule ^a$ /b.txt [XYZ]\n", 'rewrite_flags', false, true],
    'RewriteRule unvollständig' => ["RewriteEngine On\nRewriteRule ^a$\n", 'rewrite_args', false, true],
    'zu viele Angaben' => ["RewriteEngine On\nRewriteRule ^a b$ /c.txt [L]\n", 'rewrite_args', false, true],
    'Regex ungültig' => ["RewriteEngine On\nRewriteRule ^(a$ - [F]\n", 'regex', false, true],
    'FilesMatch ungültig' => ["<FilesMatch \"(a\">\nRequire all denied\n</FilesMatch>\n", 'regex', false, true],
    'SetEnvIf ungültig' => ["SetEnvIf User-Agent \"(a\" x\n", 'regex', false, true],
];

T::run('Prüfer: Fehler erkennen und beheben', static function () use ($cases, $errors, $inspector, $fpm): void {
    foreach ($cases as $name => [$content, $code, $solvable]) {
        $found = $errors($content);
        if ($code === '') {
            T::same([], $found, $name . ': keine Fehler');
            T::same($content, $inspector->repair($content, $fpm)['content'], $name . ': bleibt unverändert');
            continue;
        }
        T::check(in_array($code, array_column($found, 'code'), true), $name . ': gemeldet als ' . $code, json_encode($found, JSON_UNESCAPED_UNICODE) ?: '');
        $repaired = $inspector->repair($content, $fpm);
        T::same($solvable, $errors($repaired['content']) === [], $name . ': ' . ($solvable ? 'lässt sich beheben' : 'bleibt gemeldet'));
        T::same($repaired['content'], $inspector->repair($repaired['content'], $fpm)['content'], $name . ': zweiter Durchlauf ändert nichts');
    }
});

T::run('Prüfer: Umgebung und Inhalt', static function () use ($inspector, $errors): void {
    $codes = static fn (string $content, array $context): array => array_column($inspector->inspect($content, $context), 'code');
    $php = "php_value memory_limit 256M\n";
    T::same([], $codes($php, ['sapi' => 'apache2handler', 'server' => 'apache']), 'php_value mit mod_php erlaubt');
    T::same([], $codes($php, ['sapi' => 'litespeed', 'server' => 'litespeed']), 'php_value unter LiteSpeed erlaubt');
    T::same(['rewrite_engine_missing'], $codes("RewriteRule ^a$ - [F]\n", []), 'Regeln ohne RewriteEngine On');
    // 4.5.1: LiteSpeed kennt `setifempty` nicht; OpenLiteSpeed wertet `Header` in .htaccess nicht aus.
    $header = "<IfModule mod_headers.c>\n    Header always setifempty X-Frame-Options \"DENY\"\n</IfModule>\n";
    T::same(['header_setifempty'], $codes($header, ['server' => 'litespeed']), 'setifempty unter LiteSpeed gemeldet');
    T::same(['header_setifempty'], $codes("Header setifempty X-A \"1\"\n", ['server' => 'litespeed']), 'setifempty ohne always gemeldet');
    foreach (['apache', 'openlitespeed', 'nginx_apache', ''] as $server) {
        T::same([], $codes($header, ['server' => $server]), 'setifempty ohne Meldung: ' . ($server ?: 'nicht erkannt'));
    }
    $scoped = $inspector->repair($header, ['server' => 'litespeed'])['content'];
    T::check(str_contains($scoped, "    <IfModule !LiteSpeed>\n        Header always setifempty X-Frame-Options \"DENY\"\n    </IfModule>\n"), 'Korrektur lässt die Zeile nur für Apache gelten', $scoped);
    T::same([], $codes($scoped, ['server' => 'litespeed']), 'nach der Korrektur keine Meldung');
    T::same([[2], []], [$inspector->unscopedSetIfEmpty($header), $inspector->unscopedSetIfEmpty($scoped)], 'Zeilennummern für das Sicherheits-Audit');
    T::same([], array_values(array_filter($codes((string) file_get_contents(ABSPATH . '.htaccess'), ['area' => 'root', 'server' => 'litespeed']), static fn (string $code): bool => $code === 'header_setifempty')), 'mitgelieferte .htaccess passt zu LiteSpeed');
    T::same("RewriteEngine On\nRewriteRule ^a$ - [F]\n", $inspector->repair("RewriteRule ^a$ - [F]\n")['content'], 'RewriteEngine On ergänzt');
    T::same(['rewrite_base'], $codes("RewriteEngine On\nRewriteBase /alt/\n", ['area' => 'root', 'base' => '/']), 'falsche RewriteBase');
    $fixed = $inspector->repair("Order deny,allow\nDeny from all\n")['content'];
    T::check($inspector->deniesDirectory($fixed) && str_contains($fixed, '    Deny from all'), 'Sperre von Apache 2.2 umgestellt', $fixed);
    T::same('legacy_access', $codes("Order deny,allow\nDeny from all\nAllow from 192.0.2.1\n", [])[0] ?? '', 'Ausnahmen gemeldet');
    T::same("Order deny,allow\nDeny from all\nAllow from 192.0.2.1\n", $inspector->repair("Order deny,allow\nDeny from all\nAllow from 192.0.2.1\n")['content'], 'Ausnahmen nicht automatisch umgestellt');
    T::check($errors("AddHandler application/x-httpd-php .jpg\n", ['area' => 'uploads'])[0]['code'] === 'upload_handler', 'Code-Ausführung im Upload-Ordner ist ein Fehler');
    T::same(['image_handler'], $codes("AddType application/x-httpd-php .jpg\n", ['area' => 'other']), 'Bilder als PHP gemeldet');
    T::same([], $codes("AddHandler application/x-httpd-php84 .php\n", ['area' => 'root']), 'PHP-Version des Hosters bleibt');
    T::same(['php_prepend'], $codes("php_value auto_prepend_file /x.php\n", ['sapi' => 'apache2handler']), 'auto_prepend_file gemeldet');
    T::check(!$inspector->deniesDirectory("<Files \"x\">\nRequire all denied\n</Files>\n"), 'Sperre einer einzelnen Datei zählt nicht');
    T::check(!$inspector->deniesDirectory("# Require all denied\n"), 'Kommentar zählt nicht');
});

// ── Apache starten ──
$apache = ServerProcess::apacheBinary();
if ($apache === '') {
    T::info('Vergleich mit Apache übersprungen: apache2/httpd nicht gefunden');
} else {
    T::run('Prüfer gegen Apache', static function () use ($cases, $inspector, $fpm): void {
        $dir = sys_get_temp_dir() . '/cms-htaccess-' . bin2hex(random_bytes(4));
        mkdir($dir, 0755);
        try {
            $number = 0;
            $folders = [];
            foreach ($cases as $name => [$content, , $solvable, $fails]) {
                $folder = 'c' . ++$number;
                foreach (['', 'r'] as $suffix) {
                    mkdir($dir . '/' . $folder . $suffix);
                    file_put_contents($dir . '/' . $folder . $suffix . '/t.txt', 'ok');
                }
                file_put_contents($dir . '/' . $folder . '/.htaccess', $content);
                file_put_contents($dir . '/' . $folder . 'r/.htaccess', $inspector->repair($content, $fpm)['content']);
                $folders[$folder] = [$name, $fails, $solvable];
            }
            $server = ServerProcess::apache($dir);
            foreach ($folders as $folder => [$name, $fails, $solvable]) {
                T::same($fails, $server->status('/' . $folder . '/t.txt') === 500, $name . ': Apache antwortet ' . ($fails ? 'mit 500' : 'ohne 500'));
                T::same(!$solvable, $server->status('/' . $folder . 'r/t.txt') === 500, $name . ': nach der Korrektur ' . ($solvable ? 'kein' : 'weiter') . ' 500');
            }
        } finally {
            ($server ?? null)?->stop();
            ServerProcess::removeTree($dir);
        }
    });

    T::run('4.5.1: Sicherheits-Header der mitgelieferten .htaccess unter Apache', static function () use ($shipped): void {
        $dir = sys_get_temp_dir() . '/cms-htaccess-header-' . bin2hex(random_bytes(4));
        $fpmBinary = ServerProcess::fpmBinary();
        $fpmServer = null;
        $server = null;
        try {
            foreach (['', '/assets', '/uploads'] as $folder) {
                mkdir($dir . $folder, 0755);
            }
            file_put_contents($dir . '/.htaccess', $shipped);
            foreach (['/assets/a.css', '/assets/a.png', '/uploads/a.png', '/uploads/a.html'] as $file) {
                file_put_contents($dir . $file, 'x');
            }
            file_put_contents($dir . '/core.php', "<?php\nheader('X-Frame-Options: SAMEORIGIN');\nheader('Referrer-Policy: no-referrer');\nheader('Cross-Origin-Resource-Policy: cross-origin');\nheader('Cross-Origin-Opener-Policy: same-origin');\n"
                . "if (isset(\$_GET['code'])) {\n    http_response_code((int) \$_GET['code']);\n}\nif (!isset(\$_GET['ohne'])) {\n    header(\"Content-Security-Policy\" . (isset(\$_GET['debug']) ? '-Report-Only' : '') . \": default-src 'none'\");\n}\n");
            $fpmServer = $fpmBinary !== '' ? ServerProcess::fpm($fpmBinary) : null;
            $server = ServerProcess::apache($dir, $fpmServer?->port ?? 0);
            $headers = static function (string $path, array $request = []) use ($server): array {
                $found = [];
                $curl = curl_init($server->base . $path);
                curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => $request, CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$found): int {
                    if (str_contains($line, ':')) {
                        [$name, $value] = explode(':', $line, 2);
                        $found[strtolower($name)][] = trim($value);
                    }

                    return strlen($line);
                }]);
                curl_exec($curl);

                return ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE)] + $found;
            };
            $variable = ['x-frame-options' => 'DENY', 'referrer-policy' => 'strict-origin-when-cross-origin'];
            $fixed = ['x-content-type-options' => 'nosniff', 'x-xss-protection' => '0', 'cross-origin-opener-policy' => 'same-origin', 'permissions-policy' => 'camera=(), microphone=(), geolocation=(), payment=()'];
            foreach (['/assets/a.css' => ["script-src 'self'", 'same-site'], '/assets/a.png' => ["script-src 'self'", 'same-site'], '/uploads/a.png' => ["script-src 'none'", 'cross-origin'], '/uploads/a.html' => ["script-src 'none'", 'same-site']] as $path => [$csp, $corp]) {
                $first = $headers($path);
                T::same(200, $first['status'], $path . ': Status');
                foreach ([$path => $first, $path . ' (304)' => $headers($path, ['If-None-Match: ' . ($first['etag'][0] ?? '')])] as $label => $got) {
                    foreach ($variable + $fixed + ['cross-origin-resource-policy' => $corp] as $name => $value) {
                        T::same([$value], $got[$name] ?? [], $label . ': ' . $name);
                    }
                    T::check(count($got['content-security-policy'] ?? []) === 1 && str_contains($got['content-security-policy'][0], $csp), $label . ': eine CSP mit ' . $csp);
                    T::check(!isset($got['setifempty']) && !isset($got['strict-transport-security']), $label . ': kein „setifempty“, kein HSTS ohne HTTPS');
                }
            }
            T::same(['max-age=31536000; includeSubDomains; preload'], $headers('/assets/a.css', ['X-Forwarded-Proto: https'])['strict-transport-security'] ?? [], 'HSTS über HTTPS');
            if ($fpmServer === null) {
                T::info('Header von PHP übersprungen: php-fpm nicht gefunden');

                return;
            }
            foreach (['/core.php', '/core.php?code=404', '/core.php?code=500', '/core.php?debug=1', '/core.php?code=304&ohne=1', '/core.php?ohne=1'] as $path) {
                $got = $headers($path);
                T::same([['SAMEORIGIN'], ['no-referrer'], ['cross-origin'], ['same-origin'], ['nosniff']],
                    [$got['x-frame-options'] ?? [], $got['referrer-policy'] ?? [], $got['cross-origin-resource-policy'] ?? [], $got['cross-origin-opener-policy'] ?? [], $got['x-content-type-options'] ?? []], $path . ': Werte der Anwendung bleiben, jeder Header einmal');
                $expected = match (true) {
                    str_contains($path, 'debug'), str_contains($path, '304') => 0,
                    default => 1,
                };
                T::same($expected, count($got['content-security-policy'] ?? []), $path . ': Anzahl erzwungener CSP');
            }
        } finally {
            $server?->stop();
            $fpmServer?->stop();
            ServerProcess::removeTree($dir);
        }
    });
}

T::run('Haupt-.htaccess: fehlende Regeln ergänzen', static function () use ($shipped, $inspector, $errors): void {
    $service = new WebServerConfigService();
    $class = new ReflectionClass($service);
    $require = static fn (string $content): array => $class->getMethod('requirements')->invoke($service, ['area' => 'root'], $content);
    $complete = static fn (string $content): string => $class->getMethod('completeRoot')->invoke($service, $content)[0];
    $codes = static fn (string $content): array => array_values(array_diff(array_column($require($content), 'code'), ['headers']));
    T::same([], $require($shipped), 'mitgelieferte Datei ist vollständig');
    T::same($shipped, $complete($shipped), 'mitgelieferte Datei bleibt unverändert');

    $rules = 0;
    foreach (explode("\n", $shipped) as $row) {
        if (preg_match('/^\s*RewriteRule\s.*\[F,L,NC\]$/', $row) !== 1) {
            continue;
        }
        $rules++;
        $broken = str_replace($row . "\n", '', $shipped);
        if ($codes($broken) === []) {
            // Zweite Sperre für denselben Pfad (z. B. .git): die andere Regel greift weiter.
            T::check(str_contains($row, '.git'), 'Regel ohne eigene Wirkung: ' . trim($row));
            continue;
        }
        T::same([], $codes($complete($broken)), 'wieder vollständig ohne ' . trim($row));
    }
    T::check($rules >= 14, 'alle Sperrregeln geprüft', (string) $rules);

    foreach ([
        'leer' => '',
        'nur Weiterleitung auf HTTPS' => "RewriteEngine On\nRewriteCond %{HTTPS} off\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]\n",
        'fremdes CMS' => "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n</IfModule>\n# END WordPress\n",
        'Sperre auskommentiert' => str_replace('    RewriteRule ^(?:config|core|', '    # RewriteRule ^(?:config|core|', $shipped),
        'frühe Ausnahme hebelt die Sperren aus' => str_replace("    RewriteBase /\n", "    RewriteBase /\n    RewriteRule ^config/ - [L]\n", $shipped),
    ] as $name => $content) {
        T::check($codes($content) !== [], $name . ': unvollständig gemeldet');
        $result = $complete($content);
        T::same([], $codes($result), $name . ': vollständig nach der Korrektur');
        T::same([], $errors($result, ['area' => 'root', 'base' => '/']), $name . ': ohne Syntaxfehler');
        T::same($result, $complete($result), $name . ': zweiter Durchlauf ändert nichts');
        foreach (array_filter(array_map('trim', explode("\n", $content))) as $row) {
            if (!str_contains($result, $row)) {
                T::check(false, $name . ': eigene Zeile fehlt', $row);
            }
        }
        $set = RewriteRuleSet::fromHtaccess($result, $inspector);
        T::check(!$set->denies('cache/optimized-assets/' . str_repeat('a', 24) . '.min.css'), $name . ': optimierte CSS-Dateien bleiben öffentlich');
        T::check(!$set->denies('uploads/2026/bild.jpg') && !$set->denies('assets/css/main.css'), $name . ': Bilder und CSS bleiben öffentlich');
    }
});

T::run('Vorlagen, Erkennung, Hoster', static function () use ($root, $shipped, $inspector): void {
    $templates = $root . 'core/Services/WebServer/templates/';
    T::same($shipped, (string) file_get_contents($templates . 'htaccess.txt'), 'templates/htaccess.txt entspricht CMS/.htaccess (nach Änderungen kopieren)');
    $nginx = (string) file_get_contents($templates . 'nginx.conf.txt');
    preg_match_all('/```nginx\n(.*?)```/s', (string) file_get_contents(dirname($root) . '/DOC/INSTALLATION.md'), $blocks);
    T::same(8, count($blocks[1]), 'nginx-Abschnitte in DOC/INSTALLATION.md');
    foreach (array_slice($blocks[1], 4) as $index => $block) {
        T::check(str_contains($nginx, trim($block)), 'nginx-Vorlage enthält Abschnitt ' . ($index + 1) . ' der Anleitung');
    }

    foreach ([
        [['SERVER_SOFTWARE' => 'Apache/2.4.58 (Ubuntu)'], 'fpm-fcgi', 'apache'], [['SERVER_SOFTWARE' => 'LiteSpeed'], 'litespeed', 'litespeed'],
        [['SERVER_SOFTWARE' => 'LiteSpeed', 'LSWS_EDITION' => 'Openlitespeed 1.8.1'], 'litespeed', 'openlitespeed'], [['SERVER_SOFTWARE' => 'nginx/1.24.0'], 'fpm-fcgi', 'nginx'],
        [['SERVER_SOFTWARE' => 'Microsoft-IIS/10.0'], 'cgi-fcgi', 'iis'], [['SERVER_SOFTWARE' => 'Caddy/v2.8'], 'fpm-fcgi', 'caddy'], [[], 'apache2handler', 'apache'],
        [['SERVER_SOFTWARE' => 'PHP/8.4.1 (Development Server)'], 'cli-server', ''], [[], 'cli', ''],
    ] as [$server, $sapi, $expected]) {
        T::same($expected, WebServerDetector::detect($server, $sapi)['key'], 'Erkennung: ' . ($server['SERVER_SOFTWARE'] ?? $sapi));
    }

    $service = new WebServerConfigService();
    $class = new ReflectionClass($service);
    $merge = static fn (?string $xml): string => $class->getMethod('mergedWebConfig')->invoke($service, $xml);
    $open = static function (string $xml) use ($class, $service): array {
        $rules = RewriteRuleSet::fromWebConfig($class->getMethod('loadXml')->invoke($service, $xml));

        return array_merge(array_keys($class->getMethod('openPaths')->invoke($service, $rules)), $class->getMethod('brokenRoutes')->invoke($service, $rules));
    };
    T::same([], $open($merge(null)), 'neue web.config ist vollständig');
    $own = '<?xml version="1.0"?><configuration><appSettings><add key="a" value="b"/></appSettings><system.webServer><rewrite><rules><rule name="Eigene"><match url="^alt$"/><action type="Redirect" url="/neu"/></rule></rules></rewrite></system.webServer></configuration>';
    T::check($open($own) !== [], 'eigene web.config: fehlende Regeln gemeldet');
    $merged = $merge($own);
    T::same([], $open($merged), 'eigene web.config: ergänzt');
    T::check(str_contains($merged, 'name="Eigene"') && str_contains($merged, 'key="a"'), 'eigene web.config: eigene Angaben bleiben');
    T::same($merged, $merge($merged), 'zweiter Durchlauf ändert nichts');
    T::same(null, $class->getMethod('loadXml')->invoke($service, '<!DOCTYPE x [<!ENTITY a "b">]><configuration/>'), 'web.config mit DOCTYPE wird abgelehnt');

    foreach (['hostinger', 'ionos', 'hetzner', 'siteground', 'strato', 'hosteurope', 'domainfactory'] as $key) {
        T::check(isset(HosterCatalog::all()[$key]), 'Hoster vorhanden: ' . $key);
    }
    foreach (HosterCatalog::all() as $key => $entry) {
        T::check(count($entry['tips']) >= 3 && $entry['panel'] !== '', $key . ': Kundencenter und mindestens drei Tipps');
        foreach ($entry['tips'] as $tip) {
            if (!str_starts_with($tip['source'], 'https://') || $tip['title'] === '' || mb_strlen($tip['text']) > 260) {
                T::check(false, $key . ': Tipp ohne Quelle oder zu lang', $tip['title']);
            }
        }
    }
});

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('webserver');
$token = static function (LiveSite $site, string $jar): string {
    return LiveSite::csrfToken($site->request('/admin/webserver', $jar)['body'], 'value="live_check"') ?: LiveSite::csrfToken(strstr($site->request('/admin/webserver', $jar)['body'], 'admin-redesign-header') ?: '');
};
$post = static function (LiveSite $site, string $jar, array $data) use ($token): string {
    $response = $site->request('/admin/webserver', $jar, $data + ['csrf_token' => $token($site, $jar)]);
    T::same([303, '/admin/webserver'], [$response['status'], (string) parse_url($response['location'], PHP_URL_PATH)], 'Aktion „' . $data['action'] . '“ leitet zurück');
    $body = $site->request('/admin/webserver', $jar)['body'];

    return preg_match('/<div class="alert alert-(?:success|danger|warning)[^>]*>.*?<\/div>\s*(?:<\/div>)*/s', $body, $m) === 1 ? html_entity_decode(strip_tags($m[0])) : $body;
};

T::run('Adminseite: Rechte und Anzeige', static function () use ($site, $post): void {
    T::check($site->request('/admin/webserver')['status'] === 302, 'ohne Anmeldung kein Zugriff');
    $site->createUser('mitglied', 'Mitglied-2026!x');
    $member = $site->login('mitglied', 'Mitglied-2026!x');
    T::check($member !== null && $site->request('/admin/webserver', $member)['status'] === 302, 'Mitglied hat keinen Zugriff');
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $page = $site->request('/admin/webserver', $jar);
    T::same(200, $page['status'], 'Seite lädt');
    foreach (['Webserver &amp; .htaccess', 'Ordner mit eigener .htaccess', '/config/', '/uploads/', 'Tipps für den Hoster', 'nicht erkannt'] as $text) {
        T::check(str_contains($page['body'], $text), 'Seite zeigt „' . $text . '“');
    }
    $site->request('/admin/webserver', $jar, ['action' => 'save_hoster', 'hoster' => 'strato', 'csrf_token' => 'falsch']);
    T::check(!str_contains($site->request('/admin/webserver', $jar)['body'], 'PHP Boost'), 'ohne gültiges Token ändert sich nichts');
    $post($site, $jar, ['action' => 'save_hoster', 'hoster' => 'strato']);
    T::check(str_contains($site->request('/admin/webserver', $jar)['body'], 'PHP Boost'), 'Tipps des gewählten Hosters');
    T::check(str_contains($post($site, $jar, ['action' => 'save_server', 'server' => 'unsinn']), 'nicht gespeichert'), 'unbekannter Webserver abgelehnt');
    T::check(str_contains($post($site, $jar, ['action' => 'fix', 'file' => '../../etc/x']), 'gehört nicht zu den geprüften'), 'fremder Pfad abgelehnt');
    T::check(str_contains($post($site, $jar, ['action' => 'restore', 'backup' => '../../config/app']), 'Unbekannte Sicherung'), 'fremde Sicherung abgelehnt');
});

T::run('Anlegen, Beheben, Wiederherstellen', static function () use ($site, $post): void {
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    @unlink($site->dir . '/logs/.htaccess');
    T::check(str_contains($site->request('/admin/webserver', $jar)['body'], 'value="logs"'), 'fehlende Datei wird zum Anlegen angeboten');
    $post($site, $jar, ['action' => 'fix', 'file' => 'logs']);
    T::check(str_contains((string) @file_get_contents($site->dir . '/logs/.htaccess'), 'Require all denied'), 'logs/.htaccess angelegt');
    file_put_contents($site->dir . '/config/.htaccess', "# leer\n");
    file_put_contents($site->dir . '/uploads/.htaccess', "Options -Indexes\n");
    $custom = "RewriteEngine On\nRewriteRule ^alt$ /neu [R=301, L]\nphp_value memory_limit 256M\n";
    file_put_contents($site->dir . '/.htaccess', $custom);
    mkdir($site->dir . '/uploads/2026');
    file_put_contents($site->dir . '/uploads/2026/.htaccess', "AddHandler application/x-httpd-php .jpg\n");
    $page = html_entity_decode($site->request('/admin/webserver', $jar)['body']);
    foreach (['sperrt den Ordner nicht', 'sperrt Skripte im Upload-Ordner nicht', 'Leerzeichen in den Flags', 'Sperre fehlt', 'typisches Zeichen für Schadcode'] as $text) {
        T::check(str_contains($page, $text), 'gemeldet: ' . $text);
    }
    $message = $post($site, $jar, ['action' => 'fix_all']);
    T::check(str_contains($message, 'Dateien wurden angepasst'), 'alles behoben', $message);
    $fixed = (string) file_get_contents($site->dir . '/.htaccess');
    T::check(str_contains($fixed, 'RewriteRule ^alt$ /neu [R=301,L]') && str_contains($fixed, WebServerConfigService::BLOCK_NOTE), 'eigene Regel korrigiert, Sperren ergänzt', $fixed);
    T::check(str_contains((string) file_get_contents($site->dir . '/config/.htaccess'), 'Require all denied'), 'config/ wieder gesperrt');
    T::check(str_contains((string) file_get_contents($site->dir . '/uploads/.htaccess'), 'FilesMatch'), 'uploads/ wieder geschützt');
    T::check(str_starts_with((string) file_get_contents($site->dir . '/uploads/2026/.htaccess'), '# 365CMS deaktiviert: AddHandler'), 'Handler in uploads/2026 abgeschaltet');
    $body = $site->request('/admin/webserver', $jar)['body'];
    T::check(!str_contains($body, 'value="fix_all"'), 'danach ist nichts mehr offen');

    $backups = glob($site->dir . '/private/' . WebServerConfigService::BACKUP_AREA . '/*.json') ?: [];
    $find = static function (string $key) use (&$backups): string {
        foreach ($backups as $file) {
            if ((json_decode((string) file_get_contents($file), true)['key'] ?? '') === $key) {
                return basename($file, '.json');
            }
        }

        return '';
    };
    $post($site, $jar, ['action' => 'restore', 'backup' => $find('root')]);
    T::same($custom, (string) file_get_contents($site->dir . '/.htaccess'), 'alte Haupt-.htaccess wiederhergestellt');
    $post($site, $jar, ['action' => 'restore', 'backup' => $find('logs')]);
    T::check(!is_file($site->dir . '/logs/.htaccess'), 'angelegte Datei wieder entfernt');
    $post($site, $jar, ['action' => 'reset', 'file' => 'root']);
    T::same((string) file_get_contents(ABSPATH . '.htaccess'), (string) file_get_contents($site->dir . '/.htaccess'), 'Auslieferungsstand eingesetzt');
    $post($site, $jar, ['action' => 'fix', 'file' => 'logs']);
    T::same([], glob($site->dir . '/{,*/}.htaccess.tmp-*', GLOB_BRACE) ?: [], 'keine Reste von Zwischendateien');
});

T::run('Live-Prüfung ohne Sperren (PHP-Server)', static function () use ($site, $post): void {
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $message = $post($site, $jar, ['action' => 'live_check']);
    T::check(str_contains($message, 'geschützte Ordner sind über den Browser erreichbar'), 'offene Ordner erkannt', $message);
    T::same([], glob($site->dir . '/*/365cms-probe-*') ?: [], 'Testdateien entfernt');
});

T::run('nginx, IIS und Caddy auswählen', static function () use ($site, $post): void {
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    foreach (['nginx' => 'try_files $uri', 'caddy' => 'php_fastcgi', 'iis' => '365CMS 01'] as $server => $text) {
        $post($site, $jar, ['action' => 'save_server', 'server' => $server]);
        T::check(str_contains(html_entity_decode($site->request('/admin/webserver', $jar)['body']), $text), $server . ': passende Regeln angezeigt');
    }
    $post($site, $jar, ['action' => 'fix', 'file' => 'webconfig']);
    T::check(is_file($site->dir . '/web.config'), 'web.config angelegt');
    T::check(!str_contains($site->request('/admin/webserver', $jar)['body'], 'value="webconfig"'), 'web.config danach vollständig');
    unlink($site->dir . '/web.config');
    $post($site, $jar, ['action' => 'save_server', 'server' => '']);
});

$phpFpm = ServerProcess::fpmBinary();
if ($apache === '' || $phpFpm === '') {
    T::info('Betrieb unter Apache/nginx übersprungen: apache2 oder php-fpm nicht gefunden');
} else {
    $fpmServer = ServerProcess::fpm($phpFpm);
    $useBase = static function (string $base) use ($site): LiveSite {
        $config = $site->dir . '/config/app.php';
        file_put_contents($config, preg_replace("/define\('SITE_URL',\s*'[^']*'\)/", "define('SITE_URL', '" . $base . "')", (string) file_get_contents($config)));
        $class = new ReflectionClass(LiveSite::class);
        $copy = $class->newInstanceWithoutConstructor();
        $class->getConstructor()->invoke($copy, $site->dir, $site->dbName, $base);

        return $copy;
    };

    T::run('Betrieb unter Apache mit PHP-FPM', static function () use ($site, $useBase, $post, $fpmServer): void {
        $server = ServerProcess::apache($site->dir, $fpmServer->port);
        try {
            $web = $useBase($server->base);
            $jar = (string) $web->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
            T::check(str_contains($web->request('/admin/webserver', $jar)['body'], 'erkannt: Apache'), 'Apache erkannt');
            $message = $post($web, $jar, ['action' => 'live_check']);
            T::check(str_contains($message, 'Alle geprüften Ordner sind gesperrt'), 'Live-Prüfung: alles gesperrt', $message);

            // Eigene, unvollständige Datei: Beheben und danach echte Antworten prüfen.
            file_put_contents($site->dir . '/.htaccess', "RewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule ^(.*)$ index.php [L,QSA]\n");
            file_put_contents($site->dir . '/cache/offen.txt', 'x');
            T::same(200, $web->request('/cache/offen.txt')['status'], 'vorher offen');
            $message = $post($web, $jar, ['action' => 'fix', 'file' => 'root']);
            T::check(str_contains($message, 'wurde angepasst') && !str_contains($message, 'Selbsttest war nicht möglich'), 'behoben mit Selbsttest', $message);
            T::same(403, $web->request('/cache/offen.txt')['status'], 'danach gesperrt');
            T::same(200, $web->request('/')['status'], 'Startseite antwortet');

            // Eine Sicherung, mit der Apache nicht läuft, wird nach dem Selbsttest zurückgenommen.
            $good = (string) file_get_contents($site->dir . '/.htaccess');
            $folder = $site->dir . '/private/' . WebServerConfigService::BACKUP_AREA . '/';
            file_put_contents($folder . '20260101_000000_000000_abcdef.json', json_encode(['key' => 'root', 'file' => '/.htaccess', 'content' => base64_encode("KaputteDirektive\n")]));
            $message = $post($web, $jar, ['action' => 'restore', 'backup' => '20260101_000000_000000_abcdef']);
            T::check(str_contains($message, 'zurückgenommen'), 'fehlerhafte Fassung zurückgenommen', $message);
            T::same($good, (string) file_get_contents($site->dir . '/.htaccess'), 'vorherige Fassung wieder in Kraft');
            T::same(200, $web->request('/')['status'], 'Website läuft weiter');
        } finally {
            $server->stop();
        }
    });

    $nginx = ServerProcess::find('nginx');
    if ($nginx === '') {
        T::info('nginx-Regeln übersprungen: nginx nicht gefunden');
    } else {
        T::run('Betrieb unter nginx mit den mitgelieferten Regeln', static function () use ($site, $useBase, $post, $fpmServer, $nginx): void {
            $rules = (string) file_get_contents(ABSPATH . 'core/Services/WebServer/templates/nginx.conf.txt');
            foreach (['ohne Regeln' => "location / { try_files \$uri /index.php?\$query_string; }\nlocation ~ ^/(?:admin|member)(?:/|\$) { rewrite ^ /index.php last; }", 'mit Regeln' => $rules] as $name => $config) {
                $server = ServerProcess::nginx($nginx, $site->dir, $config, $fpmServer->port);
                try {
                    $web = $useBase($server->base);
                    $jar = (string) $web->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
                    T::check(str_contains($web->request('/admin/webserver', $jar)['body'], 'erkannt: nginx'), $name . ': nginx erkannt');
                    $message = $post($web, $jar, ['action' => 'live_check']);
                    T::check(str_contains($message, $name === 'mit Regeln' ? 'Alle geprüften Ordner sind gesperrt' : 'über den Browser erreichbar'), $name . ': Live-Prüfung', $message);
                } finally {
                    $server->stop();
                }
            }
        });
    }
    $fpmServer->stop();
}

T::run('PHP-Fehler', static function () use ($site): void {
    preg_match_all('/^.*PHP (?:Warning|Fatal|Deprecated|Notice|Parse).*$/m', $site->logs(), $m);
    T::same([], $m[0], 'keine PHP-Meldungen im Protokoll');
});

T::finish();
