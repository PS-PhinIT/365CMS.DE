<?php
/**
 * Alle Wege, die der Kern per GET (und damit HEAD) anbietet (4.5.0), und die Dateien hinter `/admin/:page`. Neue Wege fallen hier auf und
 * werden bewusst eingetragen: Ein GET darf nichts ändern. Diese Liste ist die Grundlage für alles, was nur lesend erlaubt wird.
 *
 * Neuer oder entfallener Weg: Zeile in `get-routes.txt` ergänzen oder löschen.
 */

declare(strict_types=1);

T::run('GET-Routen des Kerns entsprechen der gepflegten Liste', static function (): void {
    $core = dirname(__DIR__, 2) . '/CMS/';
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($core . 'core', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        // Weg als Ausdruck aus dem Quelltext: Konstanten und Muster der Sprachen bleiben lesbar. Eine Methode als Variable kann GET sein.
        preg_match_all('/add(?:Yielding)?Route\(\s*(\'[A-Z]+\'|\$\w+)\s*,\s*((?:[^,()]|\([^()]*\))+),/', (string) file_get_contents($file->getPathname()), $calls, PREG_SET_ORDER);
        foreach ($calls as [, $method, $path]) {
            if ($method === "'GET'" || $method[0] === '$') {
                $found[] = trim($path);
            }
        }
    }
    foreach (glob($core . 'admin/*.php') ?: [] as $file) {
        $found[] = '/admin/' . basename($file, '.php');
    }
    $found = array_values(array_unique($found));
    $known = array_values(array_filter(array_map('trim', file(__DIR__ . '/get-routes.txt') ?: []), static fn (string $line): bool => $line !== '' && $line[0] !== '#'));
    sort($found);
    sort($known);
    T::check(count($found) > 200, 'Wege gefunden (' . count($found) . ')');
    T::same([], array_values(array_diff($found, $known)), 'kein neuer Weg ohne Eintrag');
    T::same([], array_values(array_diff($known, $found)), 'kein Eintrag ohne Weg');
});
