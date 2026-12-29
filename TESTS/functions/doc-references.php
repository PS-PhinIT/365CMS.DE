<?php
/**
 * Dokumentationsverweise (Prüfbereich „Fehlende oder falsche Verweise“): Datei-Inventare, Tabellenzahl,
 * Veröffentlichungsdatum, PHP-Mindestversion und relative Markdown-Links der Übersichtsdokumente gegen den
 * tatsächlichen Dateibestand. Ohne Datenbank.
 * Wird von TESTS/functions/run.php eingebunden.
 */

declare(strict_types=1);

/** Liest eine Datei relativ zum Repository-Wurzelverzeichnis. */
function docRefRead(string $relative): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
}

/**
 * Namen der direkten Einträge eines Verzeichnisses (ohne Punkt-Einträge).
 *
 * @return list<string>
 */
function docRefEntries(string $relative, bool $directories, string $suffix = ''): array
{
    $base = dirname(__DIR__, 2) . '/' . $relative;
    $names = [];
    foreach (scandir($base) ?: [] as $name) {
        if ($name[0] === '.' || is_dir($base . '/' . $name) !== $directories) {
            continue;
        }
        if ($suffix === '' || str_ends_with($name, $suffix)) {
            $names[] = $name;
        }
    }

    return $names;
}

/** Prüft, dass ein Pfad existiert und jedes Segment exakt so geschrieben ist (auch auf Dateisystemen ohne Groß-/Kleinschreibung). */
function docRefPathExists(string $absolute): bool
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

T::run('Doku: Tabellenzahl, Veröffentlichungsdatum und PHP-Mindestversion', static function (): void {
    $tables = count(\CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4'));
    $schemaDoc = docRefRead('DOC/core/DATABASE-SCHEMA.md');
    T::check(
        str_contains($schemaDoc, 'The base schema (' . $tables . ' tables)'),
        'DATABASE-SCHEMA.md nennt die Tabellenzahl aus SchemaManager::getSchemaQueries()',
        'erwartet: ' . $tables
    );
    $v25 = count(\CMS\SchemaManager::FEATURE_TABLES);
    T::check(
        str_contains($schemaDoc, 'the ' . $v25 . ' feature tables'),
        'DATABASE-SCHEMA.md nennt die Zahl der FEATURE_TABLES',
        'erwartet: ' . $v25
    );

    $manifest = json_decode(docRefRead('CMS/update.json'), true);
    $released = (string) ($manifest['released'] ?? '');
    $minPhp = (string) ($manifest['min_php'] ?? '');
    T::check($released !== '' && $minPhp !== '', 'CMS/update.json enthält released und min_php');

    // Die README beschreibt das Produkt; Versionen und Neuerungen stehen nur im Changelog. Fremde Versionen (PHP, MySQL) und der
    // Lizenzhinweis zu früheren Fassungen bleiben.
    $current = (string) ($manifest['version'] ?? '');
    foreach (['README.md', 'DOC/README.md'] as $file) {
        $readme = str_replace('Versions up to 4.2.0 were published under different terms.', '', docRefRead($file));
        T::check($current !== '' && !str_contains($readme, $current) && !str_contains($readme, $released)
            && preg_match('/\b(?:Release|Version|Since|Seit|seit)\s+[*`]{0,2}[1-9]\.\d+(?:\.\d+)?/', $readme) !== 1, $file . ' nennt keine Version und keine Neuerungen');
    }

    foreach (['DOC/core/STATUS.md' => 'Release `' . $released . '`', 'DOC/core/CORE-CLASSES.md' => "RELEASE_DATE = '" . $released . "'",
        'DOC/admin/system-settings/UPDATES.md' => '"released": "' . $released . '"'] as $file => $needle) {
        T::check(str_contains(docRefRead($file), $needle), $file . ' nennt das Veröffentlichungsdatum aus update.json', $needle);
    }

    foreach (['README.md' => 'PHP `' . $minPhp . '+`', 'DOC/README.md' => 'PHP ' . $minPhp . '+',
        'DOC/core/ARCHITECTURE.md' => 'PHP ≥ ' . $minPhp . ' (`CMS_MIN_PHP_VERSION`)',
        'DOC/workflow/UPDATE-DEPLOYMENT-WORKFLOW.md' => 'PHP **' . $minPhp . '+**'] as $file => $needle) {
        T::check(str_contains(docRefRead($file), $needle), $file . ' nennt die PHP-Mindestversion aus update.json', $needle);
    }
});

T::run('Doku: Datei-Inventare nennen die vorhandenen Module, Services, Stylesheets und Skripte', static function (): void {
    $inventory = docRefRead('DOC/CMSFILESTRUCTUR.md');
    $fileList = docRefRead('DOC/FILELIST.md');
    $adminTree = docRefRead('DOC/admin/FILESTRUCTURE.md');
    $services = docRefRead('DOC/core/SERVICES.md');

    foreach (docRefEntries('CMS/admin/modules', true) as $module) {
        T::check(str_contains($inventory, '`' . $module . '`'), 'CMSFILESTRUCTUR.md nennt das Admin-Modul ' . $module);
        T::check(str_contains($fileList, '`' . $module . '`'), 'FILELIST.md nennt das Admin-Modul ' . $module);
        T::check(str_contains($adminTree, ' ' . $module . '/'), 'admin/FILESTRUCTURE.md nennt das Admin-Modul ' . $module);
    }

    foreach (docRefEntries('CMS/core/Services', true) as $namespace) {
        T::check(str_contains($inventory, '`' . $namespace . '/`'), 'CMSFILESTRUCTUR.md nennt den Service-Ordner ' . $namespace);
        T::check(str_contains($services, '`' . $namespace . '\\`'), 'SERVICES.md nennt den Namespace ' . $namespace);
    }
    foreach (docRefEntries('CMS/core/Services', false, '.php') as $file) {
        $class = substr($file, 0, -4);
        T::check(str_contains($inventory, '`' . $class . '`'), 'CMSFILESTRUCTUR.md nennt den Service ' . $class);
        T::check(str_contains($services, '`' . $class), 'SERVICES.md nennt den Service ' . $class);
    }

    // Minifizierte Fassungen (*.min.css/*.min.js, Audit 4.3.6 PERF-15) sind erzeugte Begleiter einer Quelle: Das Inventar
    // nennt die Quelle und die Regel, nicht jede .min-Datei; zu jeder .min-Datei muss die Quelle vorhanden und genannt sein.
    $isMin = static fn (string $name): bool => preg_match('/\.min\.(?:css|js)$/', $name) === 1;
    $sourceOf = static fn (string $name): string => (string) preg_replace('/\.min\.(css|js)$/', '.$1', $name);
    $minified = [];
    $styles = docRefEntries('CMS/assets/css', false, '.css');
    $scripts = docRefEntries('CMS/assets/js', false, '.js');
    foreach (['CMS/assets/css' => $styles, 'CMS/assets/js' => $scripts] as $dir => $names) {
        foreach (array_filter($names, $isMin) as $name) {
            $minified[] = $dir . '/' . $name;
        }
    }
    $styles = array_values(array_filter($styles, static fn (string $name): bool => !$isMin($name)));
    $scripts = array_values(array_filter($scripts, static fn (string $name): bool => !$isMin($name)));
    foreach (array_merge($styles, $scripts) as $asset) {
        T::check(str_contains($inventory, '- `' . $asset . '`'), 'CMSFILESTRUCTUR.md nennt ' . $asset);
    }
    $modules = 0;
    foreach (docRefEntries('CMS/assets/js', true) as $folder) {
        T::check(str_contains($inventory, '- `' . $folder . '/`:'), 'CMSFILESTRUCTUR.md nennt den ES-Modul-Ordner ' . $folder);
        $folderScripts = docRefEntries('CMS/assets/js/' . $folder, false, '.js');
        foreach (array_filter($folderScripts, $isMin) as $name) {
            $minified[] = 'CMS/assets/js/' . $folder . '/' . $name;
        }
        $modules += count(array_filter($folderScripts, static fn (string $name): bool => !$isMin($name)));
    }
    foreach ($minified as $file) {
        T::check(is_file(dirname(__DIR__, 2) . '/' . $sourceOf($file)), $file . ': Quelle ' . basename($sourceOf($file)) . ' vorhanden');
    }
    if ($minified !== []) {
        T::check(str_contains($inventory, '`*.min.css`') && str_contains($inventory, '`*.min.js`'), 'CMSFILESTRUCTUR.md beschreibt die minifizierten Fassungen (*.min.css, *.min.js)');
    }
    T::check(
        str_contains($inventory, '| ' . count($styles) . ' stylesheets |')
            && str_contains($inventory, '| ' . count($scripts) . ' scripts + ' . $modules . ' ES modules'),
        'CMSFILESTRUCTUR.md nennt die Zahl der Stylesheets, Skripte und ES-Module',
        count($styles) . ' / ' . count($scripts) . ' + ' . $modules
    );

    // Im Inventar genannte Wurzeldateien und Stylesheets/Skripte müssen vorhanden sein.
    if (preg_match('/Verified files in `CMS\/`:\n\n((?:- `[^`]+`\n)+)/', $inventory, $match) === 1) {
        preg_match_all('/- `([^`]+)`/', $match[1], $rootFiles);
        foreach ($rootFiles[1] as $rootFile) {
            T::check(is_file(ABSPATH . $rootFile), 'CMSFILESTRUCTUR.md: Wurzeldatei ' . $rootFile . ' ist vorhanden');
        }
    } else {
        T::check(false, 'CMSFILESTRUCTUR.md enthält die Liste der Wurzeldateien');
    }
    T::check(!str_contains($inventory, 'CMS/db/') && !str_contains($fileList, 'CMS/db/'), 'Inventare nennen kein Verzeichnis CMS/db/');

    // Vorgabe des Projektinhabers (2026-11-23): Die Dokumentation nennt keine Test-Suiten. Kein Markdown-Dokument unter DOC/
    // und nicht die README.md enthält einen Pfad des Testverzeichnisses („TESTS/…“).
    $root = dirname(__DIR__, 2);
    $documents = ['README.md'];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/DOC', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && str_ends_with($file->getFilename(), '.md')) {
            $documents[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($documents);
    $naming = array_values(array_filter($documents, static fn (string $doc): bool => str_contains(docRefRead($doc), 'TESTS/')));
    T::check(count($documents) > 100, 'Dokumente unter DOC/ gefunden', (string) count($documents));
    T::same([], $naming, 'kein Dokument nennt Pfade des Testverzeichnisses (TESTS/…)');
});

T::run('Doku: relative Markdown-Links der Übersichtsdokumente', static function (): void {
    $root = dirname(__DIR__, 2);
    $files = ['README.md', 'DOC/README.md', 'DOC/INSTALLATION.md', 'DOC/FILELIST.md', 'DOC/FILESTRUCTUR.md', 'DOC/CMSFILESTRUCTUR.md',
        'DOC/admin/FILESTRUCTURE.md', 'DOC/core/SERVICES.md', 'DOC/core/DATABASE-SCHEMA.md', 'DOC/core/STATUS.md',
        'DOC/core/CORE-CLASSES.md', 'DOC/core/ARCHITECTURE.md', 'DOC/assets/README.md', 'DOC/assets/ASSET.md'];
    $checked = 0;
    foreach ($files as $file) {
        // Codeblöcke und Code-Spans enthalten keine Links.
        $text = (string) preg_replace('/```.*?```|`[^`\n]*`/s', '', docRefRead($file));
        preg_match_all('/\]\(([^)\s]+)\)/', $text, $links);
        foreach ($links[1] as $target) {
            if (preg_match('/^(?:[a-z][a-z0-9+.-]*:|#|\/\/)/i', $target) === 1) {
                continue;
            }
            $path = rawurldecode((string) preg_replace('/[#?].*$/', '', $target));
            $absolute = str_starts_with($path, '/') ? $root . $path : $root . '/' . dirname($file) . '/' . $path;
            $resolved = [];
            foreach (explode('/', $absolute) as $segment) {
                if ($segment === '..') {
                    array_pop($resolved);
                } elseif ($segment !== '' && $segment !== '.') {
                    $resolved[] = $segment;
                }
            }
            $checked++;
            T::check(docRefPathExists('/' . implode('/', $resolved)), $file . ': Linkziel ' . $target . ' ist vorhanden');
        }
    }
    T::check($checked > 50, 'Links wurden gefunden', (string) $checked);
});

T::run('Doku: Verweise auf Ordner im Repository-Wurzelverzeichnis (Audit 4.3.6 DEPS-03, REFS-23)', static function (): void {
    $root = dirname(__DIR__, 2);
    $documents = ['README.md'];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/DOC', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && str_ends_with($file->getFilename(), '.md')) {
            $documents[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($documents);

    // Ordner, die die Doku als Quell-/Staging-Ort nennt, die aber nicht (mehr) im Repository liegen. Eine Zeile, die sie
    // nennt, muss das sagen (früher, nicht mehr, privat …); sonst sucht der Leser vergeblich danach.
    $external = array_values(array_filter(['CMS_ASSETS', 'ASSETS', '.github/deps'], static fn (string $dir): bool => !is_dir($root . '/' . $dir)));
    T::check($external !== [], 'mindestens ein externer Ordner ist zu prüfen', implode(', ', $external));
    // Nur Formulierungen, die den Ordner selbst als außerhalb des Repositorys beschreiben. „nicht im Repository-Ordner
    // `ASSETS/`“, „not the repository `ASSETS/` folder“ oder „keine automatische Runtime“ beschreiben ihn als vorhanden.
    $marker = '/früher|nicht mehr|privat(?:e|es|en)? (?:Repository|Asset-Repository|`CMS_ASSETS)|nicht Teil|gehören nicht'
        . '|nicht (?:mehr )?im Repository(?!-)|aus dem Repository entfernt|formerly|no longer|private (?:asset )?repository'
        . '|not part of|removed from the repository/iu';
    foreach ([
        'nicht im Repository-Ordner `ASSETS/`',
        'not the repository `ASSETS/` folder',
        'der Top-Level-Ordner `ASSETS/` sind keine automatische Runtime',
        'the top-level `ASSETS/` folder are not automatic runtime',
        'private Notizen liegen in `ASSETS/`',
    ] as $phrase) {
        T::check(preg_match($marker, $phrase) !== 1, 'Markierung greift nicht bei „' . $phrase . '“');
    }
    $unmarked = [];
    foreach ($documents as $document) {
        foreach (preg_split('/\R/', docRefRead($document)) ?: [] as $number => $line) {
            foreach ($external as $dir) {
                if (preg_match('#`/?' . preg_quote($dir, '#') . '(?:/[^`]*)?`#', $line) === 1 && preg_match($marker, $line) !== 1) {
                    $unmarked[] = $document . ':' . ($number + 1) . ' (' . $dir . ')';
                }
            }
        }
    }
    T::same([], $unmarked, 'jede Nennung von ' . implode(', ', $external) . ' sagt, dass der Ordner nicht (mehr) im Repository liegt');

    $assets = docRefRead('DOC/assets/README.md');
    T::check(!str_contains($assets, 'stehen in `.github/deps'), 'DOC/assets/README.md: Stände stehen nicht mehr „in `.github/deps/…`“');
    T::check(preg_match('/(?<!früher )Build-Skript in `\.github\/deps\/`/u', $assets) !== 1, 'DOC/assets/README.md: kein „Build-Skript in `.github/deps/`“ als vorhanden');

    // Der lokal gebaute Link-Build ist keinem Upstream-Build zuzuordnen; nachprüfbar ist nur seine dokumentierte Prüfsumme.
    $hash = hash_file('sha256', ABSPATH . 'assets/editorjs/link.umd.js');
    T::check(str_contains(docRefRead('DOC/assets/editorjs/README.md'), 'SHA-256 `' . $hash . '`'), 'DOC/assets/editorjs/README.md nennt die SHA-256 von link.umd.js', (string) $hash);
});
