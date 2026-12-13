<?php
/**
 * Audit 4.2.0 (AP-18, Punkt 18.1, Nachtrag 13.12.2026): Das nginx-Beispiel in DOC/INSTALLATION.md muss sich laden
 * lassen und dieselben Pfade sperren bzw. dieselben Header setzen wie die .htaccess unter Apache. Gemessen mit nginx und
 * PHP-FPM: Der unquotierte Ausdruck `[a-f0-9]{24}` ließ `nginx -t` scheitern, `/admin/` lieferte eine leere Seite
 * (direkt ausgeführtes `admin/index.php`), `/member/` 403, Wurzeldateien (`config.php`, `README.md`),
 * Paket-Metadaten unter `assets/` und `.PhP` in Uploads gingen durch, Uploads kamen ohne `nosniff` und ohne CSP.
 * Prüft beide Sprachfassungen; ist `nginx` installiert, lädt es die Beispiele zusätzlich mit `nginx -t`.
 * Ohne Datenbank. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

/**
 * Blöcke ```nginx der Installationsanleitung, getrennt nach Sprachfassung (Reihenfolge wie im Text).
 *
 * @return array<string, list<string>>
 */
function nginxDocBlocks(): array
{
    $doc = (string) file_get_contents(dirname(ABSPATH) . '/DOC/INSTALLATION.md');
    $start = strpos($doc, '### Nginx');
    $second = $start === false ? false : strpos($doc, '### Nginx', $start + 10);
    $end = $second === false ? false : strpos($doc, "\n---", $second);
    if ($start === false || $second === false || $end === false) {
        return [];
    }
    $sections = ['en' => substr($doc, $start, $second - $start), 'de' => substr($doc, $second, $end - $second)];
    $blocks = [];
    foreach ($sections as $lang => $text) {
        preg_match_all('/```nginx\n(.*?)```/s', $text, $matches);
        $blocks[$lang] = $matches[1];
    }

    return $blocks;
}

/** Regulärer Ausdruck der ersten `location ~`/`~*`-Zeile, deren Text $needle enthält, als PCRE (Groß-/Kleinschreibung wie nginx). */
function nginxLocationRegex(string $block, string $needle): ?string
{
    foreach (explode("\n", $block) as $line) {
        if (str_contains($line, $needle) && preg_match('/^location (~\*?) ("[^"]+"|\S+) \{/', trim($line), $m) === 1) {
            return '~' . str_replace('~', '\~', trim($m[2], '"')) . '~' . ($m[1] === '~*' ? 'i' : '');
        }
    }

    return null;
}

T::run('AP-18 / 18.1: nginx-Beispiel lädt und entspricht der .htaccess (Pfade, Header)', static function (): void {
    $blocks = nginxDocBlocks();
    T::same(['en', 'de'], array_keys($blocks), 'INSTALLATION.md: nginx-Abschnitt in beiden Sprachfassungen');
    foreach ($blocks as $lang => $list) {
        T::same(4, count($list), $lang . ': vier nginx-Blöcke (Routing, Sperren, statische 404, Komprimierung/Cache)');
        $all = implode("\n", $list);
        foreach (explode("\n", $all) as $line) {
            if (preg_match('/^\s*location ~\*? (\S+) \{/', $line, $m) === 1 && !str_starts_with($m[1], '"')) {
                T::check(!str_contains($m[1], '{') && !str_contains($m[1], '}'), $lang . ': Ausdruck mit geschweiften Klammern steht in Anführungszeichen', $m[1]);
            }
        }
        $routing = nginxLocationRegex($list[0] ?? '', 'admin|member');
        foreach (['/admin', '/admin/', '/admin/posts', '/admin/index.php', '/member/', '/member/profile'] as $path) {
            T::check($routing !== null && preg_match($routing, $path) === 1, $lang . ': ' . $path . ' läuft über den Router');
        }
        T::check($routing !== null && preg_match($routing, '/administration-hilfe') !== 1, $lang . ': /administration-hilfe nicht betroffen');
        T::check(str_contains($list[0] ?? '', 'rewrite ^ /index.php last;'), $lang . ': Admin/Mitglieder per rewrite auf index.php');
        $private = $list[1] ?? '';
        $root = nginxLocationRegex($private, 'composer');
        T::check($root !== null, $lang . ': Regel für Wurzeldateien wie in .htaccess');
        foreach (['/config.php', '/composer.json', '/COMPOSER.LOCK', '/package-lock.json', '/README.md', '/Changelog.md', '/phpunit.xml.dist'] as $path) {
            T::check($root !== null && preg_match($root, $path) === 1, $lang . ': sperrt ' . $path);
        }
        foreach (['/index.php', '/cron.php', '/update.json', '/admin/README.md', '/themes/x/composer.json'] as $path) {
            T::check($root !== null && preg_match($root, $path) !== 1, $lang . ': lässt ' . $path . ' durch (nur Wurzel, wie .htaccess)');
        }
        $meta = nginxLocationRegex($private, '^/assets/.*\.(?:inc');
        foreach (['/assets/htmlpurifier/HTMLPurifier/ConfigSchema/schema.ser', '/assets/Carbon/composer.json', '/assets/yaml/README.MD', '/assets/x/phpstan.neon'] as $path) {
            T::check($meta !== null && preg_match($meta, $path) === 1, $lang . ': sperrt ' . $path);
        }
        foreach (['/assets/css/admin.css', '/assets/js/admin.js', '/assets/fonts/inter.woff2', '/assets/images/logo.png'] as $path) {
            T::check($meta !== null && preg_match($meta, $path) !== 1, $lang . ': lässt ' . $path . ' durch');
        }
        $scripts = nginxLocationRegex($private, 'phtml');
        T::check($scripts !== null && preg_match($scripts, '/uploads/2026/x.PhP') === 1 && preg_match($scripts, '/assets/x/Y.PHAR') === 1, $lang . ': Skriptendungen in uploads/ und assets/ ohne Rücksicht auf Groß-/Kleinschreibung');

        // Uploads: jede Location, die Dateien unter /uploads/ ausliefert, setzt nosniff und eine CSP ohne Skripte.
        foreach ([$list[2] ?? '', $list[3] ?? ''] as $index => $block) {
            preg_match_all('/^location ~\*? \S*uploads\S* \{\n(.*?)^\}/ms', $block, $locations);
            T::check($locations[1] !== [], $lang . ': Block ' . ($index + 3) . ' enthält eine Upload-Location');
            foreach ($locations[1] as $body) {
                T::check(str_contains($body, 'add_header X-Content-Type-Options "nosniff" always;'), $lang . ': Upload-Location setzt nosniff');
                T::check(preg_match('/add_header Content-Security-Policy "[^"]*script-src \'none\'[^"]*" always;/', $body) === 1, $lang . ': Upload-Location setzt eine CSP ohne Skripte');
            }
        }
    }

    // Laden mit nginx -t (nur wenn nginx installiert ist): beide Varianten (statische 404 bzw. Cache) je Sprache.
    $nginx = trim((string) shell_exec('command -v nginx 2>/dev/null'));
    if ($nginx === '' || !function_exists('proc_open') || !is_file('/etc/nginx/mime.types')) {
        T::info('nginx nicht installiert: Laden mit nginx -t übersprungen');

        return;
    }
    $dir = sys_get_temp_dir() . '/cms-nginx-test-' . bin2hex(random_bytes(4));
    mkdir($dir . '/logs', 0700, true);
    foreach ($blocks as $lang => $list) {
        $uploadsGeneric = '';
        if (preg_match('/^# Uploads.*?\nlocation ~ \^\/uploads\/ \{.*?^\}\n/ms', $list[2] ?? '', $m) === 1) {
            $uploadsGeneric = $m[0];
        }
        $variants = [
            'statische 404' => ($list[0] ?? '') . ($list[1] ?? '') . ($list[2] ?? ''),
            'Komprimierung und Cache' => ($list[0] ?? '') . ($list[1] ?? '') . ($list[3] ?? '') . $uploadsGeneric,
        ];
        foreach ($variants as $variant => $locations) {
            $conf = $dir . '/nginx-' . $lang . '-' . md5($variant) . '.conf';
            file_put_contents($conf, "error_log {$dir}/logs/error.log;\npid {$dir}/nginx.pid;\nevents {}\nhttp {\n include /etc/nginx/mime.types;\n"
                . " client_body_temp_path {$dir}/b; proxy_temp_path {$dir}/p; fastcgi_temp_path {$dir}/f; uwsgi_temp_path {$dir}/u; scgi_temp_path {$dir}/s;\n"
                . " access_log off;\n server {\n  listen 127.0.0.1:65031;\n  root " . ABSPATH . ";\n  index index.php;\n"
                . $locations . "\n  location ~ \\.php\$ { try_files \$uri =404; fastcgi_pass 127.0.0.1:65032; }\n }\n}\n");
            $process = proc_open([$nginx, '-t', '-q', '-p', $dir, '-c', $conf], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);
            T::check($code === 0, $lang . ': nginx -t lädt das Beispiel (' . $variant . ')', mb_substr(trim($output), 0, 300));
        }
    }
    foreach (glob($dir . '/{,logs/}*', GLOB_BRACE) ?: [] as $file) {
        is_file($file) && @unlink($file);
    }
    @rmdir($dir . '/logs');
    foreach (['b', 'p', 'f', 'u', 's'] as $sub) {
        @rmdir($dir . '/' . $sub);
    }
    @rmdir($dir);
});
