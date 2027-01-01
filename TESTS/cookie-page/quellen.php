<?php
/** Teil von cookie-page: Die Liste der eigenen Cookies gegen den Quelltext (T452-83). Ohne Datenbank. */

declare(strict_types=1);

T::run('T452-83: Jedes Cookie und jeder Speicherzugriff im Quelltext steht in der Liste', static function (): void {
    $cms = dirname(__DIR__, 2) . '/CMS/';
    defined('ABSPATH') || define('ABSPATH', $cms);
    require_once $cms . 'core/Services/Cookies/CoreCookies.php';
    $php = $js = $arguments = [];
    $directory = new RecursiveDirectoryIterator($cms, FilesystemIterator::SKIP_DOTS);
    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator($directory, static fn (SplFileInfo $file): bool => !($file->isDir() && preg_match('#^(?:cache|logs|uploads|data|backups)$#', $file->getFilename()) === 1)));
    foreach ($files as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($cms)));
        // Die verkleinerten Fassungen stammen aus der Datei daneben.
        if (!in_array($file->getExtension(), ['php', 'js'], true) || (str_ends_with($path, '.min.js') && is_file($cms . substr($path, 0, -7) . '.js'))) {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        if ($file->getExtension() === 'php') {
            $code = '';
            foreach (PhpToken::tokenize($source) as $token) {
                $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text;
            }
            if (preg_match('/(?<![\w>:$])set(?:raw)?cookie\s*\(|[\'"]Set-Cookie:/i', $code) === 1) {
                $php[] = $path;
                preg_match_all('/(?<![\w>:$])set(?:raw)?cookie\s*\(\s*([^,]+),/', $code, $calls);
                array_push($arguments, ...array_map(static fn (string $argument): string => $path . ' ' . trim($argument), $calls[1]));
            }
            $source = $code;
        }
        if (preg_match('/document\.cookie\b|\b(?:local|session)Storage\b|\bindexedDB\b|\bcookieStore\b/', $source) === 1) {
            $js[] = $path;
        }
    }
    // Liest nur, zeigt Texte darüber oder enthält die Liste selbst.
    $mentions = ['core/Services/Cookies/CoreCookies.php', 'core/Services/Cookies/CookieInventory.php'];
    $found = array_values(array_diff(array_unique([...$php, ...$js]), $mentions));
    $known = [...array_keys(CMS\Services\Cookies\CoreCookies::SOURCES), ...CMS\Services\Cookies\CoreCookies::ADMIN_SOURCES];
    sort($found);
    sort($known);
    T::check(count($php) >= 4 && count($js) >= 10, 'die Suche findet die Stellen', count($php) . '/' . count($js));
    T::same([], array_values(array_diff($found, $known)), 'neue Stellen: Eintrag in CoreCookies ergänzen, damit die Cookie-Seite stimmt');
    T::same([], array_values(array_diff($known, $found)), 'keine veralteten Stellen');

    // Auch ein weiteres Cookie in einer schon bekannten Datei fällt auf.
    $arguments = array_values(array_unique($arguments));
    sort($arguments);
    T::same([
        "core/Auth.php self::DEVICE_COOKIE_NAME", 'core/Auth.php session_name()', 'core/Services/Security/KnownDeviceService.php self::COOKIE',
        "index.php 'cms_device'", 'index.php session_name()', "install/InstallerController.php 'cms_device'", 'install/InstallerController.php session_name()',
    ], $arguments, 'setcookie() setzt nur die bekannten Namen');
    $writes = [];
    foreach (['assets/js/cookieconsent-init.js', 'assets/js/cms-analytics.js', 'assets/js/cms-embed-consent.js', 'assets/js/community/compose.js', 'themes/cms-default/functions.php'] as $path) {
        preg_match_all('/document\.cookie\s*=\s*([^;+]+?)\s*\+|(?:localStorage|storage)\.setItem\(([^,]+),/', (string) file_get_contents($cms . $path), $calls);
        foreach (array_filter([...$calls[1], ...$calls[2]]) as $name) {
            $writes[] = $name;
        }
    }
    $writes = array_values(array_unique($writes));
    sort($writes);
    T::same(["'cc_cookie='", "'cms_cookie_consent'", 'localKey', 'name', 'probe'], $writes, 'öffentliche Skripte schreiben nur die bekannten Namen (name = Löschen, probe = sofort entfernter Versuch)');

    foreach (CMS\Services\Cookies\CoreCookies::SOURCES as $path => $names) {
        $source = (string) file_get_contents($cms . $path);
        foreach ($names as $name) {
            $needle = $name === CMS\Services\Cookies\CoreCookies::SESSION_COOKIE ? 'session_name()' : rtrim($name, '*');
            T::check(str_contains($source, $needle), "{$path} setzt {$name}");
        }
    }
});
