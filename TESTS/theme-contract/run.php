<?php
/**
 * 365CMS 3.4 – Theme-Vertrag (CSP, Layout-Hooks, Versionen)
 *
 * Aufruf: php TESTS/theme-contract/run.php [weitere Theme-Wurzelverzeichnisse …]
 * Ohne Argumente werden die mitgelieferten Themes unter CMS/themes geprüft, dazu eine Gegenprobe der statischen Prüfung an einem
 * Beispiel-Theme und der Variablenvertrag der Community-Vorlagen (42X-01, siehe DOC/theme/THEME-DEVELOPMENT.md §10), dazu
 * cms-default über HTTP an einer eigenen Testinstallation (http.php, Audit 4.3.6 AP-436-12; braucht CMS_TEST_DB_*).
 */
declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
require ABSPATH . 'core/Hooks.php';

$failures = [];
$fail = static function (string $message) use (&$failures): void {
    $failures[] = $message;
};

// ── 1) Hooks: before_footer/body_end nur einmal pro Request ──────────────────
$calls = [];
\CMS\Hooks::addAction('before_footer', static function () use (&$calls): void { $calls[] = 'before_footer'; });
\CMS\Hooks::addAction('body_end', static function () use (&$calls): void { $calls[] = 'body_end'; });
\CMS\Hooks::addAction('head', static function () use (&$calls): void { $calls[] = 'head'; });
\CMS\Hooks::addAction('head', static function () use (&$calls): void { $calls[] = 'head-first'; }, PHP_INT_MIN);
foreach (['head', 'head', 'before_footer', 'before_footer', 'body_end', 'body_end'] as $tag) {
    \CMS\Hooks::doAction($tag);
}
if ($calls !== ['head-first', 'head', 'head-first', 'head', 'before_footer', 'body_end']) {
    $fail('Hooks: unerwartete Reihenfolge/Anzahl: ' . implode(',', $calls));
}
if (\CMS\Hooks::didAction('body_end') !== 1 || \CMS\Hooks::didAction('unbekannt') !== 0) {
    $fail('Hooks::didAction() liefert falsche Werte.');
}

// ── 2) Themes statisch prüfen ────────────────────────────────────────────────
$roots = array_slice($argv, 1);
if ($roots === []) {
    $roots = [ABSPATH . 'themes'];
}

$read = static fn(string $file): string => is_file($file) ? str_replace("\r\n", "\n", (string) file_get_contents($file)) : '';
$themeCount = 0;

foreach ($roots as $root) {
    foreach (glob(rtrim($root, '/\\') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (!is_file($dir . '/theme.json') || !is_file($dir . '/header.php')) {
            continue;
        }
        $themeCount++;
        $slug = basename($dir);
        $header = $read($dir . '/header.php');
        $footer = $read($dir . '/footer.php');

        if (!str_contains($header, 'cms_csp_runtime_tags')) {
            $fail("$slug: header.php gibt die CSP-Runtime (cms_csp_runtime_tags) nicht aus.");
        }
        if (!str_contains($footer, "doAction('body_end')")) {
            $fail("$slug: footer.php löst body_end nicht vor </body> aus.");
        }

        $definitions = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = (string) $file;
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!in_array($ext, ['php', 'js'], true)) {
                continue;
            }
            $relative = substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', $dir)) + 1);
            // Eigene Tests eines Themes (Wurzelordner tests/) sind keine Vorlagen; ihre Fixtures enthalten absichtlich Inline-Skript
            // (42X-01: 25 Fehlmeldungen gegen cms-phinit). Unterordner gleichen Namens an anderer Stelle bleiben geprüft.
            if (str_starts_with($relative, 'tests/')) {
                continue;
            }
            $code = $read($path);

            if ($ext === 'php') {
                // AP-13.5 (Nachtrag 13.12.2026): Funktionen ohne function_exists()-Schutz je Name in nur einer Datei. Zwei ungeschützte
                // Definitionen können nie zusammen geladen werden (Fatal); cms-default/includes/theme-*.php wiederholte so 843 Zeilen
                // aus functions.php und wurde nirgends eingebunden.
                if (preg_match_all('/^function\s+([A-Za-z0-9_]+)\s*\(/m', $code, $defs) > 0) {
                    foreach ($defs[1] as $name) {
                        if (!str_contains($code, "function_exists('" . $name . "')")) {
                            $definitions[strtolower($name)][] = $relative;
                        }
                    }
                }
                // Rahmen: Der Core rendert header/footer; nur error.php (Fatal-Handler) bindet selbst ein.
                if (!str_contains($relative, '/') && !in_array($relative, ['functions.php', 'header.php', 'footer.php', 'error.php'], true)
                    && preg_match('/^\s*(?:<\?php\s+)?get_(?:header|footer)\(\)\s*;/m', $code) === 1) {
                    $fail("$slug/$relative: Template ruft get_header()/get_footer() selbst auf (doppelter Seitenrahmen).");
                }
                // THEME-02 (4.3.6): auch require/include von header.php/footer.php (cms-default/index.php band beide per require_once
                // ein; /sitemap und /authors fielen auf index.php zurück und hatten zwei Kopf- und Fußbereiche).
                if (!str_contains($relative, '/') && !in_array($relative, ['functions.php', 'header.php', 'footer.php', 'error.php'], true)
                    && preg_match('/\b(?:require|include)(?:_once)?\s*\(?\s*(?:__DIR__\s*\.\s*)?[\'"][^\'"]*\b(?:header|footer)\.php[\'"]/i', $code, $frame) === 1) {
                    $fail("$slug/$relative: Template bindet header.php/footer.php selbst ein (doppelter Seitenrahmen): " . $frame[0]);
                }
                // REFS-26 (4.3.6): Verweise auf Core-Assets müssen auf vorhandene Dateien zeigen (cms-default lud
                // assets/css/local-fonts.css, die keine Komponente erzeugt).
                if (preg_match_all('#(?:ASSETS_PATH\s*\.\s*|cms_asset_url\(\s*)[\'"]([^\'"]+)[\'"]|[\'"][^\'"]*?/assets/([A-Za-z0-9_./-]+\.(?:css|js|woff2?|png|svg|jpe?g|webp|json))#', $code, $assetRefs, PREG_SET_ORDER) > 0) {
                    foreach ($assetRefs as $assetRef) {
                        $assetPath = ltrim((string) (($assetRef[1] ?? '') !== '' ? $assetRef[1] : ($assetRef[2] ?? '')), '/');
                        if ($assetPath !== '' && !is_file(ABSPATH . 'assets/' . $assetPath)) {
                            $fail("$slug/$relative: verweist auf CMS/assets/$assetPath, die Datei gibt es nicht.");
                        }
                    }
                }
                if (preg_match_all('/<(style|script)\b(?![^>]*\bsrc\s*=)/i', $code, $tags, PREG_OFFSET_CAPTURE) > 0) {
                    foreach ($tags[0] as [$tag, $offset]) {
                        $lineStart = strrpos(substr($code, 0, $offset), "\n");
                        $line = ltrim(substr($code, $lineStart === false ? 0 : $lineStart + 1, 200));
                        if (preg_match('#^(\*|//|/\*|\#)#', $line) === 1) {
                            continue; // Kommentar/Doku
                        }
                        $window = substr($code, $offset, 260);
                        $tagEnd = preg_match('/^<(?:style|script)\b(?:\?>|->|<\?|"[^"]*"|\'[^\']*\'|[^>"\'])*?>/i', $window, $tm) === 1 ? $tm[0] : $window;
                        if (stripos($tagEnd, 'nonce') === false && preg_match('/type\s*=\s*["\']?(?:application\/(?:ld\+)?json|text\/template)/i', $tagEnd) !== 1
                            && preg_match('/^<(style|script)\b[^>]*>\s*[\'"]?\s*[,)\]]/i', $window) !== 1) {
                            $fail("$slug/$relative: Inline-Tag ohne CSP-Nonce: " . strtok($window, "\n"));
                        }
                    }
                }
                if (preg_match('/<[a-z][^>]*\son(?:click|change|input|submit|load|error|mouse\w*|key\w*|focus|blur)\s*=\s*["\']/i', $code, $m) === 1) {
                    $fail("$slug/$relative: Inline-Event-Handler (CSP): " . substr($m[0], 0, 80));
                }
                if (preg_match('/href\s*=\s*["\']javascript:/i', $code) === 1) {
                    $fail("$slug/$relative: javascript:-URL (CSP).");
                }
                foreach (['renderAdminSidebar', 'renderAdminSidebarStyles'] as $legacy) {
                    if (preg_match('/(?<!function )\b' . $legacy . '\s*\(/', $code) === 1 && !str_contains($code, "function_exists('$legacy')")) {
                        $fail("$slug/$relative: Aufruf der entfernten Legacy-Admin-API $legacy().");
                    }
                }
            }
            if ($ext === 'js' && preg_match('/\beval\s*\(|new\s+Function\s*\(/', $code) === 1) {
                $fail("$slug/$relative: eval()/new Function() ist unter der CSP blockiert.");
            }
        }

        foreach ($definitions as $name => $where) {
            if (count($where) > 1) {
                $fail("$slug: Funktion $name() ungeschützt mehrfach definiert (" . implode(', ', $where) . '); eine der Dateien wird nie geladen oder endet im Fatal.');
            }
        }

        // THEME-02 (4.3.6): Jede in theme.json unter `templates` genannte Datei existiert; Vorlagen, die der Router ohne
        // eigene Daten rendert (`sitemap`, `authors`), stehen dort, sofern das Theme eine Vorlagenliste führt.
        $themeJson = json_decode($read($dir . '/theme.json'), true);
        if (is_array($themeJson['templates'] ?? null)) {
            foreach ($themeJson['templates'] as $templateName => $templateFile) {
                if (!is_file($dir . '/' . $templateFile)) {
                    $fail("$slug: theme.json nennt Vorlage $templateName ($templateFile), die Datei fehlt.");
                }
            }
            foreach (['sitemap', 'authors'] as $routeTemplate) {
                if (!isset($themeJson['templates'][$routeTemplate]) || !is_file($dir . '/' . $routeTemplate . '.php')) {
                    $fail("$slug: Vorlage $routeTemplate.php fehlt (Router rendert /$routeTemplate; Rückfall index.php).");
                }
            }
        }

        // Versionen synchron
        $version = is_array($themeJson) ? (string) ($themeJson['version'] ?? '') : '';
        if ($version === '') {
            $fail("$slug: theme.json ohne Version.");
            continue;
        }
        if (is_file($dir . '/update.json')) {
            $updateJson = json_decode($read($dir . '/update.json'), true);
            if (!is_array($updateJson)) {
                $fail("$slug: update.json ist kein gültiges JSON.");
            } else {
                if ((string) ($updateJson['version'] ?? '') !== $version) {
                    $fail("$slug: update.json-Version " . ($updateJson['version'] ?? '?') . " ≠ theme.json $version.");
                }
                $requires = (string) ($updateJson['requires_cms'] ?? $updateJson['min_cms_version'] ?? '');
                if ($requires === '' || version_compare($requires, '3.4.00', '<')) {
                    $fail("$slug: update.json verlangt nicht mindestens 365CMS 3.4.00 ('$requires').");
                }
            }
        }
        if (preg_match('/^\s*Version:\s*(\S+)/mi', $read($dir . '/style.css'), $m) === 1 && $m[1] !== $version) {
            $fail("$slug: style.css-Version {$m[1]} ≠ theme.json $version.");
        }
        if (preg_match("/define\\('[A-Z0-9_]+_(?:THEME_)?VERSION',\\s*'([^']+)'/", $read($dir . '/functions.php'), $m) === 1 && $m[1] !== $version) {
            $fail("$slug: functions.php-Versionskonstante {$m[1]} ≠ theme.json $version.");
        }
    }
}

if ($themeCount === 0) {
    $fail('Keine Themes gefunden in: ' . implode(', ', $roots));
}

if (array_slice($argv, 1) === []) {
    // ── 3) Gegenprobe der statischen Prüfung an einem Beispiel-Theme (eigener Prozess) ─────────────────────────────
    // Inline-Skript ohne Nonce in einer Vorlage wird gemeldet, dasselbe in tests/ (Fixtures des Themes) nicht.
    $fixture = sys_get_temp_dir() . '/cms-theme-contract-' . getmypid();
    $files = [
        'probe/theme.json' => '{"name":"Probe","version":"1.0.0"}',
        'probe/header.php' => "<?php cms_csp_runtime_tags(); ?>\n",
        'probe/footer.php' => "<?php \\CMS\\Hooks::doAction('body_end'); ?>\n",
        'probe/partials/box.php' => "<div><script>window.x = 1;</script></div>\n",
        'probe/tests/fixture.php' => "<div><script>window.y = 2;</script></div>\n",
    ];
    foreach ($files as $name => $content) {
        @mkdir(dirname($fixture . '/' . $name), 0777, true);
        file_put_contents($fixture . '/' . $name, $content);
    }
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($fixture) . ' 2>&1', $out, $code);
    $report = implode("\n", $out);
    if ($code !== 1 || !str_contains($report, 'probe/partials/box.php: Inline-Tag ohne CSP-Nonce') || str_contains($report, 'probe/tests/')) {
        $fail("Gegenprobe (Beispiel-Theme): Vorlage gemeldet, tests/ nicht erwartet; Ausgabe:\n" . $report);
    }
    foreach (array_reverse(array_keys($files)) as $name) {
        @unlink($fixture . '/' . $name);
        @rmdir(dirname($fixture . '/' . $name));
    }
    @rmdir($fixture . '/probe');
    @rmdir($fixture);

    // ── 4) Community-Vorlagen: jede im Kopfkommentar dokumentierte Variable ist in jedem Modus gesetzt ─────────────
    // Theme-Overrides (`themes/<slug>/community/<ansicht>.php`) lesen sie ohne isset() (42X-01: cms-phinit las $topic beim
    // neuen Thema und $forum bei der Antwort, beides fehlte). Seiten über das SQLite-Double wie in community-a11y.
    if (!extension_loaded('pdo_sqlite')) {
        echo 'Community-Vorlagen übersprungen: pdo_sqlite fehlt.' . PHP_EOL;
    } else {
        define('CMS_DEBUG', false);
        define('LOG_LEVEL', 'warning');
        define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs-theme-contract-' . getmypid() . '/');
        date_default_timezone_set('Europe/Berlin');
        require_once dirname(__DIR__) . '/lib/Mutant.php';
        spl_autoload_register(static function (string $class): void {
            if (str_starts_with($class, 'CMS\\')) {
                $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
                if (is_file($file)) {
                    Mutant::load($file);
                }
            }
        });
        require_once dirname(__DIR__) . '/lib/CommunityTestDatabase.php';
        require_once dirname(__DIR__) . '/lib/CommunityPages.php';
        require_once ABSPATH . 'assets/autoload.php';

        $documented = static function (string $view) use ($read): array {
            preg_match('#/\*\*.*?\*/#s', $read(ABSPATH . 'views/community/' . $view . '.php'), $doc);
            preg_match_all('/\$([a-z_]+)/', $doc[0] ?? '', $names);

            return array_values(array_diff(array_unique($names[1]), ['e']));
        };
        $w = CommunityPages::create(['topics' => 3, 'replies' => 2]);
        try {
            $long = (int) $w->ids['long'];
            // Profil nur für Konten mit Beiträgen (ProfileService): Zähler für den Autor des langen Themas
            $w->db->stats((int) $w->ids['author'], ['topic_count' => 1, 'post_count' => 21]);
            $requests = [
                ['/forum', null], ['/forum', 'member'], ['/forum/technik', 'member'], ['/forum/thema/' . $long . '-langer-austausch', 'member'],
                ['/forum/neu', null], ['/forum/suche', null], ['/forum/mitglieder/' . (int) $w->ids['author'], null], ['/forum/gibtsnicht', null],
                // Schreibseite in allen Modi: neues Thema, Antwort, Bearbeiten, ohne Konto (nur lesend)
                ['/forum/technik/neues-thema', 'member'], ['/forum/thema/' . $long . '/antworten', 'member'],
                ['/forum/beitrag/' . (int) $w->ids['long_first'] . '/bearbeiten', 'admin'], ['/forum/technik/neues-thema', null],
            ];
            $seen = [];
            foreach ($requests as [$path, $viewer]) {
                $page = $w->request($path, $viewer);
                $seen[$page['view']] = true;
                $missing = array_filter($documented($page['view']), static fn (string $name): bool => !array_key_exists($name, $page['vars']));
                if ($missing !== []) {
                    $fail("Community-Vorlage {$page['view']}.php ($path, " . ($viewer ?? 'Gast') . '): dokumentierte Variablen fehlen: $' . implode(', $', $missing));
                }
            }
            foreach (['index', 'forum', 'topic', 'compose', 'listing', 'search', 'member', 'not-found'] as $view) {
                if (!isset($seen[$view])) {
                    $fail("Community-Vorlage $view.php wurde von keiner Anfrage gerendert (Testaufbau prüfen).");
                }
            }
        } finally {
            $w->close();
        }
    }

    // ── 5) cms-default im Betrieb (Audit 4.3.6, AP-436-12): eigene Testinstallation, Abrufe über HTTP ─────────────
    // /en-Seiten (Crawl, nur Beiträge mit englischer Fassung, Sprachpräfix der Standardziele), Seed-Menüs, Footer-Texte und
    // -Feed, Archiv-Kopfangaben, Legacy-Cookie-Banner und -Anmeldevorlagen. Ohne Datenbank (CMS_TEST_DB_*) übersprungen.
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/http.php'), $httpCode);
    if ($httpCode !== 0) {
        $fail('cms-default über HTTP (http.php): Exit-Code ' . $httpCode);
    }
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    fwrite(STDERR, count($failures) . " Verstoß/Verstöße in $themeCount Theme(s)." . PHP_EOL);
    exit(1);
}

echo "Theme contract tests passed ($themeCount themes)." . PHP_EOL;
