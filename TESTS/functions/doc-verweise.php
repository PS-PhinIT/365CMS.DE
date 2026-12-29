<?php
/**
 * Audit 4.3.6 (AP-436-22, Prüfbereich „Verweise“): Dokumentation und Verweise gegen den Code.
 * Hook-Abgleich, Kopfzeilen der Admin-Dokumente (Route, Capability, CSRF-Aktion), Prüfpunkte des Sicherheits-Audits,
 * Konfigurationskonstanten, Verzeichnisse in STRUCTURE.md, Changelog-Format und Stand in DEVLIST.md, Lebenszyklus im
 * Plugin-Leitfaden, relative Links und Anker über DOC/ und DOC_PLAN/ sowie Doku-Pfade in Code-Kommentaren und Suiten.
 * Ohne Datenbank. Wird von TESTS/functions/run.php eingebunden.
 */

declare(strict_types=1);

function docVerweiseRoot(): string
{
    return dirname(__DIR__, 2);
}

function docVerweiseRead(string $relative): string
{
    return (string) file_get_contents(docVerweiseRoot() . '/' . $relative);
}

/**
 * Dateien unter einem Verzeichnis des Repositorys (relativ zur Wurzel), gefiltert nach Endungen.
 *
 * @param list<string> $extensions
 * @param list<string> $skipPrefixes
 * @return list<string>
 */
function docVerweiseFiles(string $directory, array $extensions, array $skipPrefixes = []): array
{
    $root = docVerweiseRoot();
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || !in_array(strtolower($file->getExtension()), $extensions, true)) {
            continue;
        }
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        foreach ($skipPrefixes as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                continue 2;
            }
        }
        $files[] = $relative;
    }
    sort($files);

    return $files;
}

/** Anker einer Überschrift wie auf GitHub: klein, ohne Satzzeichen, Leerzeichen als Bindestrich. */
function docVerweiseSlug(string $heading): string
{
    $heading = (string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $heading);
    $heading = strip_tags(str_replace('`', '', $heading));
    $heading = mb_strtolower(trim($heading));
    $heading = (string) preg_replace('/[^\p{L}\p{N}\s_-]/u', '', $heading);

    return (string) preg_replace('/\s/u', '-', $heading);
}

/**
 * Anker eines Markdown-Dokuments (Überschriften außerhalb von Codeblöcken, doppelte mit -1, -2 …, dazu <a id/name>).
 *
 * @return list<string>
 */
function docVerweiseAnchors(string $absolute): array
{
    static $cache = [];
    if (isset($cache[$absolute])) {
        return $cache[$absolute];
    }
    $text = (string) preg_replace('/^```.*?^```/ms', '', (string) file_get_contents($absolute));
    $anchors = [];
    $counts = [];
    foreach (explode("\n", $text) as $line) {
        if (preg_match('/^#{1,6}\s+(.*?)\s*#*\s*$/', $line, $match) === 1) {
            $slug = docVerweiseSlug($match[1]);
            $counts[$slug] = isset($counts[$slug]) ? $counts[$slug] + 1 : 0;
            $anchors[] = $counts[$slug] === 0 ? $slug : $slug . '-' . $counts[$slug];
        }
        if (preg_match_all('/<a\s+(?:name|id)="([^"]+)"/', $line, $ids) > 0) {
            array_push($anchors, ...$ids[1]);
        }
    }

    return $cache[$absolute] = $anchors;
}

/**
 * Prüft die relativen Links (und Anker auf Markdown-Dokumente) eines Dokuments; liefert die defekten Linkziele.
 * `$file` ist relativ zur Wurzel oder absolut; Links mit führendem `/` gelten relativ zu `$root` (Standard: Repository).
 *
 * @return array{0:int, 1:list<string>}
 */
function docVerweiseBrokenLinks(string $file, ?string $root = null): array
{
    $root ??= docVerweiseRoot();
    $absoluteFile = str_starts_with($file, '/') ? $file : $root . '/' . $file;
    // Codeblöcke und Code-Spans enthalten keine Links.
    $text = (string) preg_replace('/```.*?```|`[^`\n]*`/s', '', (string) file_get_contents($absoluteFile));
    preg_match_all('/\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $text, $links);
    $checked = 0;
    $broken = [];
    foreach ($links[1] as $target) {
        // Externe Ziele, Protokolle und Fließtext, der nur wie ein Link aussieht (z. B. ein Regex `[^"']+`).
        if (preg_match('/^(?:[a-z][a-z0-9+.-]*:|\/\/)/i', $target) === 1 || preg_match('/[\[\]^"\'<>{}|\\\\]/', $target) === 1) {
            continue;
        }
        $checked++;
        $fragment = '';
        $path = $target;
        if (($hash = strpos($target, '#')) !== false) {
            $fragment = rawurldecode(substr($target, $hash + 1));
            $path = substr($target, 0, $hash);
        }
        $path = rawurldecode((string) preg_replace('/\?.*$/', '', $path));
        $absolute = $path === '' ? $absoluteFile : (str_starts_with($path, '/') ? $root . $path : dirname($absoluteFile) . '/' . $path);
        $resolved = [];
        foreach (explode('/', str_replace('\\', '/', $absolute)) as $segment) {
            if ($segment === '..') {
                array_pop($resolved);
            } elseif ($segment !== '' && $segment !== '.') {
                $resolved[] = $segment;
            }
        }
        $resolvedPath = '/' . implode('/', $resolved);
        if (!docRefPathExistsExact($resolvedPath)) {
            $broken[] = $target;
            continue;
        }
        if ($fragment !== '' && is_file($resolvedPath) && str_ends_with($resolvedPath, '.md')
            && !in_array($fragment, docVerweiseAnchors($resolvedPath), true)) {
            $broken[] = $target . ' (Anker fehlt)';
        }
    }

    return [$checked, $broken];
}

/** Pfad vorhanden, jedes Segment in exakter Schreibweise (auch auf Dateisystemen ohne Groß-/Kleinschreibung). */
function docRefPathExistsExact(string $absolute): bool
{
    $current = '';
    foreach (explode('/', trim($absolute, '/')) as $segment) {
        if (!in_array($segment, scandir($current === '' ? '/' : $current) ?: [], true)) {
            return false;
        }
        $current .= '/' . $segment;
    }

    return true;
}

/**
 * Wert einer Klassenkonstante aus dem Quelltext (`const NAME = 'wert'`) der Datei, in der die Klasse liegt.
 *
 * @param array<string, string> $classFiles Kurzname → Pfad
 */
function docVerweiseConstant(string $class, string $constant, string $currentFile, array $classFiles): ?string
{
    $file = in_array($class, ['self', 'static'], true) ? $currentFile : ($classFiles[$class] ?? null);
    if ($file === null) {
        return null;
    }
    $source = docVerweiseRead($file);
    if (preg_match('/const\s+(?:string\s+)?' . preg_quote($constant, '/') . "\\s*=\\s*'([^']+)'/", $source, $match) === 1) {
        return $match[1];
    }

    return null;
}

/** git und die Historie des Repositorys sind verfügbar (im Docker-Image der Tests fehlt git). */
function docVerweiseGitAvailable(): bool
{
    static $git = null;
    if ($git === null) {
        $output = [];
        $code = 1;
        @exec('git -C ' . escapeshellarg(docVerweiseRoot()) . ' rev-parse --git-dir 2>/dev/null', $output, $code);
        $git = $code === 0;
    }

    return $git;
}

/**
 * Archivierte Verweise `git show <commit>:<pfad>` in einem Text: Liste der Verweise, die es im genannten Commit nicht gibt.
 * Ohne git (z. B. im Docker-Image) bleibt die Liste leer; der Aufrufer meldet das als Hinweis.
 *
 * @return array{0:int, 1:list<string>, 2:bool}
 */
function docVerweiseArchivedMissing(string $text): array
{
    preg_match_all('/`git show ([0-9a-f]{7,40}\^?):([A-Za-z0-9_.\/<>-]+)`/', $text, $matches, PREG_SET_ORDER);
    $git = docVerweiseGitAvailable();
    $missing = [];
    foreach ($matches as [$full, $revision, $path]) {
        if (!$git || str_contains($path, '<')) {
            continue;
        }
        $output = [];
        $code = 1;
        exec('git -C ' . escapeshellarg(docVerweiseRoot()) . ' cat-file -e ' . escapeshellarg($revision . ':' . $path) . ' 2>/dev/null', $output, $code);
        if ($code !== 0) {
            $missing[] = $full;
        }
    }

    return [count($matches), $missing, $git];
}

/**
 * Konstanten, die ein PHP-Quelltext mit einem echten `define('NAME', …)` festlegt. Text in Zeichenketten und Heredocs
 * (z. B. die Vorlagen für config/app.php) zählt nicht.
 *
 * @return list<string>
 */
function docVerweiseDefinedConstants(string $source): array
{
    $tokens = array_values(array_filter(
        token_get_all($source),
        static fn (mixed $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
    ));
    $constants = [];
    foreach ($tokens as $index => $token) {
        if (is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === 'define' && ($tokens[$index + 1] ?? null) === '('
            && is_array($tokens[$index + 2] ?? null) && $tokens[$index + 2][0] === T_CONSTANT_ENCAPSED_STRING
            && preg_match('/^([\'"])([A-Z][A-Z0-9_]+)\1$/', $tokens[$index + 2][1], $name) === 1) {
            $constants[] = $name[2];
        }
    }

    return array_values(array_unique($constants));
}

/** Pfad ohne `.` und `..` (Segmente mit `/` getrennt). */
function docVerweiseNormalizePath(string $path): string
{
    $resolved = [];
    foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
        if ($segment === '..') {
            array_pop($resolved);
        } elseif ($segment !== '' && $segment !== '.') {
            $resolved[] = $segment;
        }
    }

    return implode('/', $resolved);
}

/**
 * Code einer Admin-Route: Einstiegsdatei `CMS/admin/<slug>.php` (bzw. `<slug>/index.php`, `/admin` → `index.php`) und
 * die Dateien, die sie einbindet: gemeinsame Rahmen (`*-page.php`, `*-shell.php`), Module (`modules/**`, auch über den
 * Klassennamen `…Module`) und Ansichten (`views/**`). Allgemeine Layout-Teile (Kopf, Seitenleiste, Fuß) zählen nicht,
 * sie nennen die Werte aller Seiten. Leere Liste, wenn es keine Einstiegsdatei gibt (z. B. Alt-Route des Routers).
 *
 * @return list<string> Pfade relativ zur Wurzel
 */
function docVerweiseAdminRouteFiles(string $route): array
{
    $root = docVerweiseRoot();
    static $modules = null;
    if ($modules === null) {
        $modules = [];
        foreach (docVerweiseFiles('CMS/admin/modules', ['php']) as $file) {
            $modules[basename($file, '.php')] = $file;
        }
    }
    $slug = trim(substr((string) preg_replace('/[?#].*$/', '', $route), strlen('/admin')), '/');
    $queue = [];
    foreach ($slug === '' ? ['CMS/admin/index.php'] : ['CMS/admin/' . $slug . '.php', 'CMS/admin/' . $slug . '/index.php'] as $candidate) {
        if (is_file($root . '/' . $candidate)) {
            $queue[] = $candidate;
            break;
        }
    }
    $allowed = '#^CMS/admin/(?:(?:partials/)?[a-z0-9-]+-(?:page|shell)\.php|modules/.+|views/.+|logs/.+)$#';
    $seen = [];
    while ($queue !== []) {
        $file = array_shift($queue);
        if (isset($seen[$file])) {
            continue;
        }
        $seen[$file] = true;
        $source = docVerweiseRead($file);
        $directory = dirname($file);
        preg_match_all("/'(\/?[A-Za-z0-9_.\/-]+\.php)'/", $source, $paths);
        foreach ($paths[1] as $path) {
            foreach ([$directory, dirname($directory), 'CMS/admin'] as $base) {
                $candidate = docVerweiseNormalizePath($base . '/' . $path);
                if (preg_match($allowed, $candidate) === 1 && is_file($root . '/' . $candidate)) {
                    $queue[] = $candidate;
                    break;
                }
            }
        }
        preg_match_all('/\b([A-Z][A-Za-z0-9]*Module)\b/', $source, $classes);
        foreach ($classes[1] as $class) {
            if (isset($modules[$class])) {
                $queue[] = $modules[$class];
            }
        }
    }

    return array_keys($seen);
}

/**
 * Prüft eine Kopfzeile `> **Route:** … | **Capability:** … | **CSRF-Aktion:** …` gegen den Code: jede Route gibt es
 * (Einstiegsdatei oder im Code genannt, z. B. als Alt-Route), und jede Capability und CSRF-Aktion steht im Code der
 * genannten Routen (Einstieg und Rahmen, siehe docVerweiseAdminRouteFiles()), nicht nur irgendwo unter CMS/.
 *
 * @return array{0:int, 1:list<string>} Anzahl geprüfter Werte, Abweichungen
 */
function docVerweiseHeaderMismatches(string $line, string $allCode): array
{
    $routes = [];
    $values = [];
    foreach (explode('|', $line) as $cell) {
        if (preg_match('/\*\*([^*]+)\*\*\s*(.*)$/u', trim($cell, " >\t"), $match) !== 1) {
            continue;
        }
        preg_match_all('/`([^`]+)`/', $match[2], $found);
        foreach ($found[1] as $value) {
            if (str_starts_with($match[1], 'Rout')) {
                if (!str_starts_with($value, '/admin')) {
                    continue;
                }
                // `/admin/logs/{a,b}` steht für mehrere Routen.
                if (preg_match('/^(.*)\{([^}]+)\}$/', $value, $braces) === 1) {
                    foreach (explode(',', $braces[2]) as $part) {
                        $routes[] = $braces[1] . $part;
                    }
                } else {
                    $routes[] = $value;
                }
            } elseif (str_starts_with($match[1], 'Capabilit') || str_starts_with($match[1], 'CSRF')) {
                $values[] = [rtrim($match[1], ': '), $value];
            }
        }
    }

    $checked = 0;
    $mismatches = [];
    $routeCode = '';
    foreach ($routes as $route) {
        $checked++;
        $files = docVerweiseAdminRouteFiles($route);
        $slug = substr($route, strlen('/admin/'));
        if ($files === [] && !str_contains($allCode, "'" . $route . "'") && !str_contains($allCode, "'/" . $slug . "'") && !str_contains($allCode, "'" . $slug . "'")) {
            $mismatches[] = 'Route ' . $route;
        }
        foreach ($files as $file) {
            $routeCode .= docVerweiseRead($file) . "\n";
        }
    }
    if ($values !== [] && $routeCode === '') {
        $mismatches[] = 'keine Einstiegsdatei für ' . implode(', ', $routes);
    }
    foreach ($values as [$label, $value]) {
        $checked++;
        if ($routeCode !== '' && !str_contains($routeCode, "'" . $value . "'")) {
            $mismatches[] = $label . ' ' . $value;
        }
    }

    return [$checked, $mismatches];
}

T::run('AP-436-22 / REFS-01: jeder im Code ausgelöste Hook steht in der Hook-Referenz', static function (): void {
    $files = docVerweiseFiles('CMS', ['php'], ['CMS/assets/']);
    $classFiles = [];
    foreach ($files as $file) {
        $classFiles[basename($file, '.php')] = $file;
    }

    $fired = [];
    $prefixes = [];
    $unresolved = [];
    $pattern = '/(?:Hooks::(?:doAction|doActionIsolated|applyFilters)|\bdo_action|\bapply_filters)\(\s*'
        . '(?:\'([A-Za-z0-9_.\/-]+)\'(\s*\.)?|([A-Za-z_\\\\]+)::([A-Z][A-Z0-9_]*)\b(\[)?)/';
    foreach ($files as $file) {
        if (preg_match_all($pattern, docVerweiseRead($file), $matches, PREG_SET_ORDER) === 0) {
            continue;
        }
        foreach ($matches as $match) {
            if (($match[1] ?? '') !== '') {
                if (($match[2] ?? '') !== '') {
                    $prefixes[$match[1]] = $file;
                } else {
                    $fired[$match[1]] = $file;
                }
                continue;
            }
            $class = substr((string) strrchr('\\' . $match[3], '\\'), 1);
            if (($match[5] ?? '') === '[') {
                // Konstante als Liste (z. B. ContentWorkflow::SAVE_HOOKS): alle Werte der Liste.
                $source = docVerweiseRead(in_array($class, ['self', 'static'], true) ? $file : ($classFiles[$class] ?? $file));
                if (preg_match('/const\s+(?:array\s+)?' . preg_quote($match[4], '/') . '\s*=\s*\[(.*?)\];/s', $source, $list) === 1) {
                    preg_match_all("/=>\\s*'([a-z0-9_]+)'/", $list[1], $values);
                    foreach ($values[1] as $value) {
                        $fired[$value] = $file;
                    }
                    continue;
                }
            }
            $value = docVerweiseConstant($class, $match[4], $file, $classFiles);
            if ($value === null) {
                $unresolved[] = $file . ': ' . $match[3] . '::' . $match[4];
            } else {
                $fired[$value] = $file;
            }
        }
    }

    T::check(count($fired) > 100, 'ausgelöste Hooks gefunden', (string) count($fired));
    T::same([], $unresolved, 'alle Hook-Konstanten sind auflösbar');
    T::check(isset($fired['hub_deleted']), 'hub_deleted wird über HubSiteTrashProvider::DELETED_HOOK erkannt');

    $reference = docVerweiseRead('DOC/core/HOOKS-REFERENCE.md');
    preg_match_all('/`([a-z][A-Za-z0-9_.\/<>-]*)`/', $reference, $documented);
    $documentedNames = array_flip($documented[1]);
    $missing = [];
    foreach ($fired as $hook => $file) {
        if (!isset($documentedNames[$hook])) {
            $missing[] = $hook . ' (' . $file . ')';
        }
    }
    T::same([], $missing, 'HOOKS-REFERENCE.md nennt jeden ausgelösten Hook');

    // Dynamische Namen (`'cms_init_' . $mode`) stehen mit Platzhalter in der Referenz (`cms_init_<modus>`).
    foreach ($prefixes as $prefix => $file) {
        T::check(preg_match('/`' . preg_quote($prefix, '/') . '<[a-z]+>/', $reference) === 1, 'HOOKS-REFERENCE.md nennt den dynamischen Hook ' . $prefix . '<…> (' . $file . ')');
    }

    // Die Zeile beschreibt Typ und Parameter so, wie HubSiteTrashProvider den Hook auslöst (nur die ID).
    $provider = docVerweiseRead('CMS/core/Services/Trash/HubSiteTrashProvider.php');
    T::check(str_contains($provider, 'Hooks::doAction(self::DELETED_HOOK, $id);'), 'HubSiteTrashProvider löst hub_deleted mit der ID aus');
    T::check(preg_match('/^\| `hub_deleted` \| Action \| `int \$id`/m', $reference) === 1, 'Zeile hub_deleted: Action mit int $id');

    // „seit“ nennt die erste Version, die den Hook auslöst: V4.0.0 (Papierkorb, HubSiteTrashProvider), nicht erst 4.1.x.
    // Die Entfernung der Medienverwendungen (MediaFeatureHooks) kam erst mit 4.1.3 dazu.
    T::check(preg_match('/^\| `hub_deleted` \| Action \| `int \$id`; seit (\d+\.\d+\.\d+):.*seit 4\.1\.3 .*`MediaFeatureHooks`/m', $reference, $since) === 1, 'Zeile hub_deleted nennt Einführung und seit 4.1.3 die Medienverwendungen');
    $since = $since[1] ?? '';
    T::same('4.0.0', $since, 'Zeile hub_deleted: seit 4.0.0');
    [$english] = explode("\n## Deutsch", $reference, 2);
    T::check(str_contains($english, 'The action `hub_deleted` (since ' . $since . ', `int $id`'), 'englische Zusammenfassung nennt dieselbe Version für hub_deleted');
    if (docVerweiseGitAvailable()) {
        // Gegen die Historie: erster Versions-Tag, dessen HubSiteTrashProvider hub_deleted auslöst.
        $tags = [];
        exec('git -C ' . escapeshellarg(docVerweiseRoot()) . ' tag --list "V*" 2>/dev/null', $tags);
        $tags = array_values(array_filter($tags, static fn (string $tag): bool => preg_match('/^V\d+\.\d+\.\d+$/', $tag) === 1));
        usort($tags, static fn (string $a, string $b): int => version_compare(substr($a, 1), substr($b, 1)));
        $first = null;
        foreach ($tags as $tag) {
            $source = [];
            exec('git -C ' . escapeshellarg(docVerweiseRoot()) . ' show ' . escapeshellarg($tag . ':CMS/core/Services/Trash/HubSiteTrashProvider.php') . ' 2>/dev/null', $source);
            if (str_contains(implode("\n", $source), "DELETED_HOOK = 'hub_deleted'")) {
                $first = substr($tag, 1);
                break;
            }
        }
        if ($first === null) {
            T::info('keine Versions-Tags mit HubSiteTrashProvider: Einführung von hub_deleted nicht gegen die Historie geprüft');
        } elseif ('V' . $first === $tags[0]) {
            // Kein älterer Tag ohne den Hook vorhanden: Die Historie belegt nur, dass er spätestens hier existierte.
            T::check(version_compare($since, $first, '<='), 'hub_deleted: „seit“ liegt nicht nach dem ältesten Versions-Tag V' . $first, $since);
            T::info('ältester Versions-Tag V' . $first . ' enthält hub_deleted schon: Einführung nicht genauer gegen die Historie geprüft');
        } else {
            T::same($first, $since, 'hub_deleted: „seit“ ist der erste Versions-Tag, der den Hook auslöst');
        }
    } else {
        T::info('git nicht verfügbar: Einführung von hub_deleted nicht gegen die Versions-Tags geprüft');
    }
});

T::run('AP-436-22 / REFS-02: englische Zusammenfassung der Hook-Referenz nennt die Hooks aus 4.3.x', static function (): void {
    $reference = docVerweiseRead('DOC/core/HOOKS-REFERENCE.md');
    [$english, $german] = array_pad(explode("\n## Deutsch", $reference, 2), 2, '');
    T::check($german !== '', 'HOOKS-REFERENCE.md hat einen deutschen Teil');
    T::check(!str_contains($english, 'in 4.2.x'), 'Zusammenfassung beschreibt nicht mehr den Stand „in 4.2.x“');

    // Jeder Hook, den die deutsche Tabelle als neu oder geändert in 4.3.x kennzeichnet, steht auch in der Zusammenfassung.
    preg_match_all('/^\| `([a-z][a-z0-9_]+)` \|(.*)$/m', $german, $rows, PREG_SET_ORDER);
    $marked = [];
    foreach ($rows as $row) {
        if (preg_match('/\b(?:seit|Seit|ab|neu in) 4\.3\.\d/u', $row[2]) === 1) {
            $marked[] = $row[1];
        }
    }
    T::check(count($marked) >= 20, 'Hooks mit 4.3.x-Kennzeichnung gefunden', (string) count($marked));
    $missing = array_values(array_filter($marked, static fn (string $hook): bool => !str_contains($english, '`' . $hook . '`')));
    T::same([], $missing, 'Zusammenfassung nennt alle in 4.3.x neuen oder geänderten Hooks');
    foreach (['cms_post_sponsorship', 'cms_sponsored_badge_html', 'cms_link_rel_policy', 'cms_alert_types', 'cms_cli_commands', 'hub_deleted'] as $hook) {
        T::check(str_contains($english, '`' . $hook . '`'), 'Zusammenfassung nennt ' . $hook);
    }
});

T::run('AP-436-22 / REFS-03: STRUCTURE.md nennt nur vorhandene Verzeichnisse, Bibliotheken unter CMS/assets/', static function (): void {
    $structure = docVerweiseRead('DOC/core/STRUCTURE.md');
    T::check(!is_dir(docVerweiseRoot() . '/CMS/vendor'), 'CMS/vendor/ gibt es nicht (Bibliotheken seit 4.3.4 unter CMS/assets/)');
    T::check(!str_contains($structure, 'CMS/vendor/') && preg_match('/^\| `vendor\/` \|/m', $structure) === 0, 'STRUCTURE.md nennt kein CMS/vendor/');
    foreach (glob(docVerweiseRoot() . '/CMS/assets/{dompdf*,sabberworm-php-css-parser}', GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $library) {
        T::check(str_contains($structure, '`' . basename($library) . '/`'), 'STRUCTURE.md nennt die Dompdf-Bibliothek ' . basename($library));
    }

    T::check(preg_match('/### Einordnung in `CMS\/`\n\n(.*?)\n\n/s', $structure, $table) === 1, 'Tabelle „Einordnung in CMS/“ gefunden');
    preg_match_all('/^\| `([a-z\/-]+)\/` \| ([^|]*) \| ([^|]*) \|$/m', $table[1] ?? '', $rows, PREG_SET_ORDER);
    T::check(count($rows) >= 15, 'Verzeichniszeilen gefunden', (string) count($rows));
    foreach ($rows as [, $directory, $content, $writable]) {
        // Laufzeitverzeichnisse (beschreibbar) und Verzeichnisse nur auf dem Marketplace-Host entstehen erst beim Betrieb.
        if (str_contains($writable, '**ja**')) {
            continue;
        }
        T::check(is_dir(docVerweiseRoot() . '/CMS/' . $directory), 'STRUCTURE.md: Verzeichnis CMS/' . $directory . '/ ist im Repository vorhanden');
    }
});

T::run('AP-436-22 / REFS-04: DEVLIST schreibt das Changelog-Format vor, das Changelog.md verwendet', static function (): void {
    $devlist = docVerweiseRead('DOC/DEVLIST.md');
    $changelog = docVerweiseRead('Changelog.md');
    T::check(!str_contains($devlist, '### vX.Y.Z'), 'DEVLIST.md verlangt keine Überschrift `### vX.Y.Z — …`');
    T::check(substr_count($devlist, '`## [X.Y.Z] - YYYY-MM-DD`') >= 2, 'DEVLIST.md (EN und DE) verlangt `## [X.Y.Z] - YYYY-MM-DD`');

    preg_match_all('/^## \[(\d+\.\d+\.\d+)\] - (\d{4}-\d{2}-\d{2})$/m', $changelog, $headings);
    T::check(count($headings[0]) > 40, 'Changelog.md: Versionsüberschriften im vorgeschriebenen Format', (string) count($headings[0]));
    T::same(0, preg_match_all('/^### v\d/m', $changelog), 'Changelog.md hat keine Überschriften `### vX.Y.Z`');
    $manifest = json_decode(docVerweiseRead('CMS/update.json'), true);
    T::check(
        str_contains($changelog, "\n## [" . ($manifest['version'] ?? '') . '] - ' . ($manifest['released'] ?? '') . "\n"),
        'oberste Version aus update.json steht im vorgeschriebenen Format in Changelog.md'
    );

    // Die Unterabschnitte, die DEVLIST nennt, sind genau die, die Changelog.md verwendet.
    preg_match_all('/^### (\S+)$/m', $changelog, $sections);
    foreach (array_unique($sections[1]) as $section) {
        T::check(str_contains($devlist, '`### ' . $section . '`'), 'DEVLIST.md nennt den Changelog-Unterabschnitt ' . $section);
    }
});

T::run('AP-436-22 / REFS-05: DEVLIST Abschnitt 31 und Statusseite führen Konsole und Alarme als ausgeliefert, keine CI', static function (): void {
    $root = docVerweiseRoot();
    $devlist = docVerweiseRead('DOC/DEVLIST.md');
    T::check(preg_match('/^## 31\..*?(?=^## |\z)/ms', $devlist, $section) === 1, 'DEVLIST.md hat Abschnitt 31');
    $section = $section[0] ?? '';
    T::check(is_file($root . '/CMS/cli.php') && is_dir($root . '/CMS/core/Services/Alerts'), 'Konsole und Alarme sind ausgeliefert');
    foreach (['Planning, not released', 'Planung, nicht veröffentlicht', 'neither exists in `CMS/`', 'beides gibt es in `CMS/` nicht'] as $claim) {
        T::check(!str_contains($section, $claim), 'Abschnitt 31 behauptet nicht: ' . $claim);
    }
    foreach (['core/CLI.md', 'admin/system-settings/MONITORING.md', 'run-all.php', '4.3.0', '4.3.5'] as $needle) {
        T::check(substr_count($section, $needle) >= 2, 'Abschnitt 31 (EN und DE) nennt ' . $needle);
    }

    $status = docVerweiseRead('DOC/core/STATUS.md');
    T::check(!str_contains($status, 'geplant für 4.3.0'), 'DOC/core/STATUS.md führt Konsole und Alarme nicht mehr als geplant');

    // Ohne CI-Workflow behauptet kein Dokument, Tests liefen in der CI.
    if (!is_dir($root . '/.github/workflows')) {
        $claims = [];
        foreach (array_merge(['README.md'], docVerweiseFiles('DOC', ['md'])) as $doc) {
            if (preg_match('/\b(?:tests? (?:run|runs) in CI|laufen in der CI|in der CI ausgeführt)/i', docVerweiseRead($doc)) === 1) {
                $claims[] = $doc;
            }
        }
        T::same([], $claims, 'kein Dokument behauptet automatisierte Tests in einer CI (kein .github/workflows/)');
    }
});

T::run('AP-436-22 / REFS-06: Plugin-Leitfaden beschreibt keinen ZIP-Upload mehr', static function (): void {
    $manager = docVerweiseRead('CMS/core/PluginManager.php');
    T::check(str_contains($manager, '@deprecated 4.3.4') && str_contains($manager, 'Die Installation per ZIP-Upload wird nicht mehr unterstützt'), 'PluginManager::installPlugin() lehnt jeden Aufruf ab');
    $guide = docVerweiseRead('DOC/plugins/LEITFADEN.md');
    T::check(!str_contains($guide, 'ZIP prüfen und entpacken') && preg_match('/^\| Hochladen \|/m', $guide) === 0, 'Lebenszyklus nennt kein Hochladen per ZIP');
    T::check(preg_match('/^\| Bereitstellen \| Dateisystem\/Marketplace \| .*`CMS\/plugins\/<slug>\/`.*ZIP-Upload seit 4\.3\.4 entfernt.*\(\.\.\/admin\/plugins\/PLUGINS\.md#bereitstellen\)/m', $guide) === 1, 'Lebenszyklus: Bereitstellen über Dateisystem/Marketplace mit Verweis auf PLUGINS.md');
    $plugins = docVerweiseRead('DOC/admin/plugins/PLUGINS.md');
    T::check(str_contains($plugins, "\n### Bereitstellen\n") && str_contains($plugins, 'keinen ZIP-Upload'), 'PLUGINS.md beschreibt das Bereitstellen ohne ZIP-Upload (deutsch)');
});

T::run('AP-436-22 / REFS-07: Kopfzeilen der Admin-Dokumente (Route, Capability, CSRF-Aktion) passen zum Code', static function (): void {
    $code = '';
    foreach (docVerweiseFiles('CMS', ['php'], ['CMS/assets/']) as $file) {
        $code .= docVerweiseRead($file) . "\n";
    }
    $checked = 0;
    $mismatches = [];
    foreach (docVerweiseFiles('DOC', ['md']) as $doc) {
        foreach (array_slice(explode("\n", docVerweiseRead($doc)), 0, 6) as $line) {
            if (!str_starts_with($line, '> **Rout')) {
                continue;
            }
            [$count, $found] = docVerweiseHeaderMismatches($line, $code);
            $checked += $count;
            foreach ($found as $mismatch) {
                $mismatches[] = $doc . ': ' . $mismatch;
            }
        }
    }
    T::check($checked > 150, 'Kopfzeilenwerte geprüft', (string) $checked);
    T::same([], $mismatches, 'jede Route der Kopfzeilen gibt es, jede Capability und CSRF-Aktion steht im Code ihrer Routen');

    // Gegenprobe: eine CSRF-Aktion oder Capability, die es im Code gibt, aber nicht auf der genannten Seite, fällt auf.
    T::check(str_contains(docVerweiseRead('CMS/admin/settings.php'), "'admin_settings'"), 'admin_settings ist die CSRF-Aktion der Einstellungsseite');
    $header = '> **Route:** `/admin/modules` | **Capability:** `manage_settings` | **CSRF-Aktion:** `%s`';
    T::same([3, []], docVerweiseHeaderMismatches(sprintf($header, 'admin_modules'), $code), 'Gegenprobe: /admin/modules mit admin_modules passt');
    T::same([3, ['CSRF-Aktion admin_settings']], docVerweiseHeaderMismatches(sprintf($header, 'admin_settings'), $code), 'Gegenprobe: /admin/modules mit der fremden Aktion admin_settings wird gemeldet');
    T::same([2, ['Capability payments.manage']], docVerweiseHeaderMismatches('> **Route:** `/admin/modules` | **Capability:** `payments.manage`', $code), 'Gegenprobe: fremde Capability payments.manage wird gemeldet');
    T::same([3, ['CSRF-Aktion admin_settings']], docVerweiseHeaderMismatches('> **Routen:** `/admin/logs/{operational,channels}` | **CSRF-Aktion:** `admin_settings`', $code), 'Gegenprobe: Routen in geschweiften Klammern werden einzeln aufgelöst');
    T::same([1, ['Route /admin/gibt-es-nicht']], docVerweiseHeaderMismatches('> **Route:** `/admin/gibt-es-nicht`', $code), 'Gegenprobe: unbekannte Route wird gemeldet');

    $entry = docVerweiseRead('CMS/admin/site-tables.php');
    T::check(str_contains($entry, "verifyToken(\$postToken, 'admin_tables')") && str_contains($entry, "generateToken('admin_tables')"), 'site-tables.php prüft und erzeugt das Token admin_tables');
    T::check(str_contains(docVerweiseRead('DOC/admin/pages-posts/TABLES.md'), '**CSRF-Aktion:** `admin_tables`'), 'TABLES.md nennt die CSRF-Aktion admin_tables');
});

T::run('AP-436-22 / REFS-08: jeder Prüfpunkt des Sicherheits-Audits ist dokumentiert', static function (): void {
    $module = docVerweiseRead('CMS/admin/modules/security/SecurityAuditModule.php');
    preg_match_all("/(?:\\\$name = |buildCheck\\(\\s*)'([^']+)'/", $module, $names);
    $names = array_values(array_unique(array_map(static fn (string $name): string => rtrim($name, ' ('), $names[1])));
    T::check(count($names) >= 18, 'Prüfpunkte im SecurityAuditModule gefunden', (string) count($names));

    $doc = docVerweiseRead('DOC/admin/security/SECURITY-AUDIT.md');
    preg_match_all('/^\| ([^|]+) \|/m', $doc, $rows);
    $normalize = static fn (string $text): string => (string) preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower(str_replace('`', '', $text)));
    $documented = array_map($normalize, $rows[1]);
    $missing = [];
    foreach ($names as $name) {
        $needle = $normalize($name);
        $found = false;
        foreach ($documented as $row) {
            if ($row !== '' && (str_contains($row, $needle) || str_contains($needle, $row))) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            $missing[] = $name;
        }
    }
    T::same([], $missing, 'SECURITY-AUDIT.md hat eine Zeile je Prüfpunkt');

    T::check(preg_match('/^\| Reste abgebrochener Updates \| Seit 4\.3\.5\.(?=.*6 Stunden)(?=.*`update_swap`)(?=.*update-recover\.php)(?=.*nach Prüfung löschen).*\(\.\.\/system-settings\/UPDATES\.md#abbruch-und-wiederherstellung\)/m', $doc) === 1, 'Zeile „Reste abgebrochener Updates“ mit Schwelle, Bewertung, Behebung und Verweis');
    [$english] = explode("\n## Deutsch", $doc, 2);
    T::check(str_contains($english, 'Since 4.3.5') && str_contains($english, 'aborted updates'), 'englische Einleitung nennt die Prüfung seit 4.3.5');
});

T::run('AP-436-22 / REFS-17: Konfigurationskonstanten aus dem Code sind dokumentiert', static function (): void {
    $read = [];
    $defined = [];
    foreach (docVerweiseFiles('CMS', ['php'], ['CMS/assets/']) as $file) {
        $source = docVerweiseRead($file);
        preg_match_all("/defined\\(\\s*'([A-Z][A-Z0-9_]+)'/", $source, $matches);
        foreach ($matches[1] as $constant) {
            $read[$constant] = $file;
        }
        if ($file !== 'CMS/config/app.php') {
            foreach (docVerweiseDefinedConstants($source) as $constant) {
                $defined[$constant] = true;
            }
        }
    }
    // Vorlagen für config/app.php (Heredoc in SettingsModule, Zeichenketten im InstallerService) definieren nichts.
    T::same([], docVerweiseDefinedConstants(docVerweiseRead('CMS/admin/modules/settings/SettingsModule.php')), 'Vorlage in SettingsModule zählt nicht als Definition im Code');
    T::same([], docVerweiseDefinedConstants(docVerweiseRead('CMS/install/InstallerService.php')), 'Vorlage im InstallerService zählt nicht als Definition im Code');
    T::same(['CMS_MODE'], docVerweiseDefinedConstants("<?php\ndefine('CMS_MODE', 'web');\n\$t = <<<PHP\ndefine('SITE_URL_PATH', '/');\nPHP;\n\$u = 'define(\\'DB_HOST\\', 1);';\n"), 'Gegenprobe: nur echte define()-Aufrufe zählen');
    // Keine Konfiguration: Laufzeit-Schalter der Einstiegsdateien, Wächter der Admin-Views (über 'guard_constant' gesetzt),
    // Konstanten fremder Plugins und PHP-Erweiterungen.
    $notConfiguration = ['CMS_AJAX_REQUEST', 'CMS_ADMIN_AI_VIEW', 'CMS_ADMIN_MEMBER_VIEW', 'CMS_ADMIN_PERFORMANCE_VIEW',
        'CMS_CONTACT_PLUGIN_DIR', 'CMS_VENDOR_PATH', 'LDAP_OPT_TIMEOUT'];
    $documentation = '';
    foreach (docVerweiseFiles('DOC', ['md']) as $doc) {
        $documentation .= docVerweiseRead($doc);
    }
    $missing = [];
    foreach ($read as $constant => $file) {
        if (isset($defined[$constant]) || in_array($constant, $notConfiguration, true)
            || preg_match('/^(?:CMS|DB|LOG|SEO|SMTP|LDAP|JWT|SITE|AUTH|SECURE|NONCE)_/', $constant) !== 1) {
            continue;
        }
        // Eine Familie kann als `PRÄFIX_*` dokumentiert sein (z. B. `SMTP_*`).
        $family = substr($constant, 0, (int) strpos($constant, '_') + 1) . '*';
        if (preg_match('/\\b' . $constant . '\\b/', $documentation) !== 1 && !str_contains($documentation, '`' . $family . '`')) {
            $missing[] = $constant . ' (' . $file . ')';
        }
    }
    T::same([], $missing, 'jede Konfigurationskonstante, die der Code abfragt, ist unter DOC/ beschrieben');

    $installation = docVerweiseRead('DOC/INSTALLATION.md');
    foreach (['CMS_DEBUG_LOG_ALL_QUERIES', 'DB_COLLATE', 'SITE_URL_PATH'] as $constant) {
        T::same(2, preg_match_all('/^\| `' . $constant . '` \|/m', $installation), 'INSTALLATION.md: Zeile ' . $constant . ' in der englischen und der deutschen Konstantentabelle');
    }
    T::check(str_contains($installation, 'personal data') && str_contains($installation, 'personenbezogene Daten'), 'Warnung vor personenbezogenen Daten im Query-Log (EN und DE)');
});

T::run('AP-436-22 / REFS-16: relative Links und Anker in DOC/ und DOC_PLAN/ führen auf vorhandene Ziele', static function (): void {
    $checked = 0;
    $broken = [];
    foreach (array_merge(docVerweiseFiles('DOC', ['md']), docVerweiseFiles('DOC_PLAN', ['md'])) as $doc) {
        [$count, $targets] = docVerweiseBrokenLinks($doc);
        $checked += $count;
        foreach ($targets as $target) {
            $broken[] = $doc . ' → ' . $target;
        }
    }
    T::check($checked > 1500, 'relative Links gefunden', (string) $checked);
    T::same([], $broken, 'kein relativer Link und kein Anker ins Leere');

    // Die Prüfung erkennt fehlende Ziele und Anker (Gegenprobe mit einem erfundenen Dokument). Die Probe liegt in einem
    // eigenen Temp-Verzeichnis, nie im Checkout: der darf schreibgeschützt sein, und ein abgebrochener Lauf hinterlässt
    // dort keine Datei mit absichtlich defekten Links.
    $probeRoot = sys_get_temp_dir() . '/doc-verweise-probe-' . getmypid() . '-' . bin2hex(random_bytes(4));
    try {
        T::check(@mkdir($probeRoot . '/v4.2', 0700, true), 'Temp-Verzeichnis für die Gegenprobe angelegt');
        file_put_contents($probeRoot . '/v4.2/README.md', "# Vorhanden\n");
        file_put_contents($probeRoot . '/probe.md', "# Probe\n\n## Teil A\n\n[ok](#teil-a) [fehlt](#teil-b) [da](v4.2/README.md#vorhanden) [weg](v4.2/ROADMAP.md) [Wurzel](/v4.2/README.md) [Code](`x`)\n");
        T::same([5, ['#teil-b (Anker fehlt)', 'v4.2/ROADMAP.md']], docVerweiseBrokenLinks($probeRoot . '/probe.md', $probeRoot), 'Gegenprobe: fehlender Anker und fehlende Datei werden gemeldet');
    } finally {
        @unlink($probeRoot . '/probe.md');
        @unlink($probeRoot . '/v4.2/README.md');
        @rmdir($probeRoot . '/v4.2');
        @rmdir($probeRoot);
    }
    T::check(!is_dir($probeRoot) && glob(docVerweiseRoot() . '/DOC_PLAN/.link-probe-*') === [], 'Gegenprobe hinterlässt keine Dateien');

    // GAP-REFS#7: Die Beispiel-Registry liegt unter RELEASE/PUBLIC/plugins/index.json, nicht unter CMS/marketplace/.
    $marketplace = docVerweiseRead('DOC/admin/plugins/MARKETPLACE.md');
    T::check(!str_contains($marketplace, 'CMS/marketplace/plugins/index.json'), 'MARKETPLACE.md nennt keine Registry unter CMS/marketplace/');
    T::check(str_contains($marketplace, '`RELEASE/PUBLIC/plugins/index.json`') && is_file(docVerweiseRoot() . '/RELEASE/PUBLIC/plugins/index.json'), 'MARKETPLACE.md verweist auf die vorhandene Registry RELEASE/PUBLIC/plugins/index.json');

    // Archivierte Planungsdokumente werden über den Git-Stand vor 7070b4eaf zitiert; jeder zitierte Stand existiert.
    $archived = 0;
    $archivedMissing = [];
    $gitAvailable = false;
    foreach (array_merge(docVerweiseFiles('DOC', ['md']), docVerweiseFiles('DOC_PLAN', ['md'])) as $doc) {
        [$count, $missing, $gitAvailable] = docVerweiseArchivedMissing(docVerweiseRead($doc));
        $archived += $count;
        foreach ($missing as $reference) {
            $archivedMissing[] = $doc . ': ' . $reference;
        }
    }
    T::check($archived >= 30, 'archivierte Verweise (git show) gefunden', (string) $archived);
    if ($gitAvailable) {
        T::same([], $archivedMissing, 'jeder archivierte Verweis existiert im genannten Commit');
    } else {
        T::info('git nicht verfügbar: archivierte Verweise (git show …) nicht gegen die Historie geprüft');
    }
    T::check(str_contains(docVerweiseRead('DOC_PLAN/v4/4.3-CARRYOVER-4.2X.md'), '`git show 7070b4eaf^:DOC_PLAN/audit/AUDIT-KATALOG-4.2.0.md`'), 'CARRYOVER-4.2X.md zitiert den Audit-Katalog 4.2.0 über git show');
});

T::run('AP-436-22 / REFS-22: Doku-Pfade in Code-Kommentaren und Suiten existieren', static function (): void {
    $root = docVerweiseRoot();
    $files = array_merge(
        docVerweiseFiles('CMS', ['php', 'js', 'css', 'json', 'md', 'yaml'], ['CMS/assets/dompdf', 'CMS/assets/sabberworm-php-css-parser']),
        docVerweiseFiles('TESTS', ['php', 'js', 'mjs', 'json', 'md'])
    );
    $checked = 0;
    $archived = 0;
    $missing = [];
    foreach ($files as $file) {
        $source = docVerweiseRead($file);
        if (preg_match_all('/(`git show [0-9a-f]{7,40}\^?:)?((?<![A-Za-z0-9_])DOC(?:_PLAN)?\/[A-Za-z0-9_.\/-]+\.md)/', $source, $matches, PREG_SET_ORDER) === 0) {
            continue;
        }
        foreach ($matches as $match) {
            $checked++;
            if ($match[1] !== '') {
                // Archivierter Stand: muss im genannten Commit vorhanden sein (nur prüfbar, wenn git verfügbar ist).
                $archived++;
                [, $archivedMissing] = docVerweiseArchivedMissing($match[0] . '`');
                foreach ($archivedMissing as $reference) {
                    $missing[] = $file . ': ' . $reference;
                }
                continue;
            }
            if (!docRefPathExistsExact($root . '/' . $match[2])) {
                $missing[] = $file . ': ' . $match[2];
            }
        }
    }
    T::check($checked > 80, 'Doku-Pfade gefunden', (string) $checked);
    T::same([], array_values(array_unique($missing)), 'jeder genannte Pfad DOC/… bzw. DOC_PLAN/… existiert');
    if ($archived > 0 && !docVerweiseGitAvailable()) {
        T::info('git nicht verfügbar: ' . $archived . ' archivierte Pfade (git show …) in Code-Kommentaren und Suiten nicht gegen die Historie geprüft');
    }
});
