<?php
/**
 * Standard-Theme cms-default – Barrierefreiheit, Darstellung und Skript (Audit 4.3.6, AP-436-11).
 *
 * Teil 1 (immer, ohne Datenbank): Stile und Skript des Themes.
 *  - theme.js: jeder Selektor des Skripts (#id, .klasse, [data-…]) kommt im Markup des Themes vor (THEME-23); Escape schließt
 *    Suche und Menü nur, wenn sie offen sind (THEME-04); der Sprung zu Ankern verschiebt den Fokus und achtet auf reduzierte
 *    Bewegung (THEME-03).
 *  - style.css: jede #id-Regel hat ein Element (THEME-23), Rahmen der Eingabefelder mindestens 3:1 auch auf --surface-tint
 *    (THEME-08), Umbruch langer Wörter an der Wurzel (body) und schrumpfende Spalten (THEME-13),
 *    Kontrast und Größe des Badges „UPDATE“ (THEME-14), Druckansicht (THEME-24), `color-scheme: light` (THEME-29).
 * Teil 2 (mit MariaDB/MySQL, `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): frische Testinstallation wie `core-performance` (Installer,
 * kleine Datenmenge aus `CoreSiteFixture`, ein Beitrag mit einem 100 Zeichen langen Wort im Titel, in Kategorie, Schlagwort und
 * Autorennamen, ein Kommentar mit langer Adresse in Name und Text, ein Beitrag mit Aktualisierungsdatum, ein Hauptmenü mit
 * Untermenü), Aufruf über den eingebauten PHP-Server. Geprüft wird das ausgelieferte HTML:
 * beschriftete Formularfelder (THEME-05, THEME-09), Laufzeit-CSS des Customizers (THEME-08: eigener Wert für Eingaberahmen,
 * `--rule-heavy` nicht mehr gleich `--rule`), `theme-color` aus dem Customizer und `color-scheme` (THEME-29).
 * Teil 3 (nur mit `node`, Playwright und axe-core, sonst Hinweis): `browser.cjs` lädt die Seiten aus Teil 2 in Chromium und prüft
 * Sprunglink, Escape im Kommentarfeld, Untermenü, Kontraste (berechnet), Reflow bei 320 px, Druckansicht und axe-core.
 *
 *   php TESTS/theme-a11y/run.php [-v]
 *   CMS_TEST_DB_HOST=… CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… NODE_PATH=<mit playwright und axe-core> php TESTS/theme-a11y/run.php
 *   CMS_TEST_THEME_A11Y_KEEP=<Verzeichnis>: gerenderte Seiten dort ablegen (für `node TESTS/theme-a11y/browser.cjs <Verzeichnis>`).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';
require_once dirname(__DIR__) . '/lib/CoreSiteFixture.php';

T::$verbose = in_array('-v', $argv ?? [], true);

const THEME_DIR = __DIR__ . '/../../CMS/themes/cms-default';

if (($argv[1] ?? '') === '--install') {
    installSite((string) $argv[2], (string) $argv[3]);
    exit(0);
}

// ── Teil 1: Skript und Stile ──────────────────────────────────────────────────────────────────────────────────

/** Markup des Themes: alle PHP-Dateien (Vorlagen, Partials, functions.php). */
function themeMarkup(): string
{
    $markup = '';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(THEME_DIR, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (str_ends_with((string) $file, '.php') && !str_contains(str_replace('\\', '/', (string) $file), '/admin/')) {
            $markup .= (string) file_get_contents((string) $file) . "\n";
        }
    }

    return $markup;
}

function themeJs(): string
{
    return (string) preg_replace('~/\*.*?\*/|(?<![:\'"])//[^\n]*~s', '', (string) file_get_contents(THEME_DIR . '/js/theme.js'));
}

T::run('theme.js: jeder Selektor des Skripts kommt im Markup des Themes vor (THEME-23)', static function (): void {
    $js = themeJs();
    $markup = themeMarkup();
    preg_match_all('/(?:\$\$?|querySelector(?:All)?|closest|getElementById|matches)\(\s*([\'"`])(.*?)\1/s', $js, $calls, PREG_SET_ORDER);
    T::check(count($calls) >= 5, 'Selektoren gefunden (' . count($calls) . ')');
    $missing = [];
    foreach ($calls as [, , $selector]) {
        if (preg_match('/^[A-Za-z][\w-]*$/', $selector) === 1 && str_contains($js, 'getElementById(\'' . $selector . '\')')) {
            $selector = '#' . $selector;
        }
        preg_match_all('/#([\w-]+)|\.([\w-]+)|\[(data-[\w-]+|aria-[\w-]+)/', $selector, $tokens, PREG_SET_ORDER);
        foreach ($tokens as $token) {
            if (($token[1] ?? '') !== '') {
                $found = preg_match('/\bid="' . preg_quote($token[1], '/') . '"/', $markup) === 1;
            } elseif (($token[2] ?? '') !== '') {
                $found = preg_match('/class="[^"]*(?<![\w-])' . preg_quote($token[2], '/') . '(?![\w-])/', $markup) === 1;
            } else {
                $found = preg_match('/\s' . preg_quote($token[3], '/') . '[\s=>]/', $markup) === 1;
            }
            if (!$found) {
                $missing[] = $selector . ' (' . $token[0] . ')';
            }
        }
    }
    T::same([], array_values(array_unique($missing)), 'keine Selektoren ohne passendes Markup (toter Code: Dropdown .nav-item.has-dropdown, #site-header, Kopieren, Cookie-Banner, Lesefortschritt)');
    T::check(!str_contains($js, 'dataset.src'), 'kein Nachladen über data-src (das Theme gibt kein data-src aus)');
    T::check(preg_match('/\$\$\(\s*\'\.nav-group\'\s*\)/', $js) === 1, 'Untermenüs: das Skript arbeitet auf .nav-group (Markup des Headers)');
    T::check(str_contains($js, "setAttribute('aria-haspopup'") && str_contains($js, "setAttribute('aria-expanded'"), 'Untermenüs: aria-haspopup und aria-expanded werden am Link des Untermenüs gesetzt');
});

T::run('style.css: jede #id der Selektoren kommt im Markup des Themes oder in einem Kernskript vor (THEME-23)', static function (): void {
    $markup = themeMarkup();
    $coreScripts = '';
    foreach (glob(dirname(THEME_DIR, 2) . '/assets/js/*.js') ?: [] as $file) {
        $coreScripts .= (string) file_get_contents($file) . "\n";
    }
    $ids = [];
    foreach (cssRules((string) file_get_contents(THEME_DIR . '/style.css')) as [$selectors]) {
        foreach ($selectors as $selector) {
            preg_match_all('/#([A-Za-z][\w-]*)/', $selector, $m);
            foreach ($m[1] as $id) {
                $ids[$id] = true;
            }
        }
    }
    T::check($ids !== [], 'style.css: #id-Selektoren gefunden (' . implode(', ', array_keys($ids)) . ')');
    $missing = [];
    foreach (array_keys($ids) as $id) {
        $quoted = preg_quote($id, '/');
        if (preg_match('/\bid="' . $quoted . '"/', $markup) !== 1 && preg_match('/\.id\s*=\s*[\'"]' . $quoted . '[\'"]/', $coreScripts) !== 1) {
            $missing[] = '#' . $id;
        }
    }
    T::same([], $missing, 'keine #id-Regel ohne Element (toter Code wie #readingProgress)');
});

T::run('theme.js: Escape nur bei offenem Menü bzw. offener Suche, Sprunglink mit Fokus und reduzierter Bewegung (THEME-03, THEME-04)', static function (): void {
    $js = themeJs();
    // Globaler Escape-Handler: ruft closeMobileNav()/closeSearch() nur auf, wenn das jeweilige Element offen ist.
    $handler = preg_match("/document\.addEventListener\('keydown'.*?\n    \}\);/s", $js, $m) === 1 ? $m[0] : '';
    T::check($handler !== '', 'globaler keydown-Handler gefunden');
    T::check(str_contains($handler, "mobileNavPanel.classList.contains('is-open')") && str_contains($handler, "headerSearch.classList.contains('is-open')"), 'Escape prüft is-open von Menü und Suche, bevor es schließt und den Fokus zurückgibt');
    $closeSearch = preg_match('/function closeSearch\(.*?\n    \}/s', $js, $m) === 1 ? $m[0] : '';
    T::check(preg_match('/if \(!headerSearch \|\| !headerSearch\.classList\.contains\(\'is-open\'\)\) return;/', $closeSearch) === 1, 'closeSearch() kehrt ohne offene Suche sofort zurück (kein Fokus auf den Suchknopf)');
    T::check(preg_match('/const (\w+) = headerSearch\.contains\(document\.activeElement\);.*?headerSearch\.classList\.remove\(\'is-open\'\);.*?if \(restoreFocus && \1\) searchToggle\.focus\(\);/s', $closeSearch) === 1, 'closeSearch() gibt den Fokus nur an den Suchknopf zurück, wenn er vor dem Schließen in der Suche war (Escape im Kommentarfeld bei offener Suche)');
    // Anker und Sprunglink
    $anchor = preg_match('/\$\$\(\'a\[href\^="#"\]\'\).*?\n    \}\);/s', $js, $m) === 1 ? $m[0] : '';
    T::check($anchor !== '', 'Anker-Handler gefunden');
    T::check(str_contains($anchor, '.focus({ preventScroll: true })'), 'Anker-Handler setzt den Fokus auf das Ziel (preventScroll)');
    T::check(str_contains($anchor, 'history.replaceState'), 'Anker-Handler setzt den Hash per history.replaceState');
    T::check(str_contains($anchor, 'prefersReducedMotion()') && str_contains($js, "matchMedia('(prefers-reduced-motion: reduce)')"), 'Anker-Handler scrollt nur ohne reduzierte Bewegung weich');
});

/**
 * Regeln einer Stylesheet-Datei: [Selektoren, Deklarationen, @media-Bedingung oder ''].
 *
 * @return list<array{0: list<string>, 1: array<string, string>, 2: string}>
 */
function cssRules(string $css): array
{
    $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
    $rules = [];
    $length = strlen($css);
    $media = [];
    $buffer = '';
    for ($i = 0; $i < $length; $i++) {
        $char = $css[$i];
        if ($char === '{') {
            $prelude = trim($buffer);
            $buffer = '';
            if (str_starts_with($prelude, '@')) {
                $media[] = $prelude;
                continue;
            }
            $end = strpos($css, '}', $i);
            $body = substr($css, $i + 1, $end - $i - 1);
            $declarations = [];
            foreach (explode(';', $body) as $declaration) {
                if (str_contains($declaration, ':')) {
                    [$property, $value] = explode(':', $declaration, 2);
                    $declarations[strtolower(trim($property))] = trim($value);
                }
            }
            $rules[] = [array_map('trim', explode(',', $prelude)), $declarations, implode(' ', $media)];
            $i = $end;
        } elseif ($char === '}') {
            array_pop($media);
            $buffer = '';
        } else {
            $buffer .= $char;
        }
    }

    return $rules;
}

/** Variablen des ersten `:root`-Blocks. @return array<string, string> */
function rootVars(array $rules): array
{
    foreach ($rules as [$selectors, $declarations, $media]) {
        if ($selectors === [':root'] && $media === '' && isset($declarations['--ink'])) {
            return $declarations;
        }
    }

    return [];
}

/** @return array{0: float, 1: float, 2: float, 3: float} RGBA 0–255 / Deckkraft 0–1 */
function parseColor(string $value, array $vars = []): array
{
    $value = trim($value);
    for ($depth = 0; $depth < 5 && preg_match('/^var\(\s*(--[\w-]+)\s*(?:,\s*(.+))?\)$/', $value, $m) === 1; $depth++) {
        $value = trim($vars[$m[1]] ?? ($m[2] ?? ''));
    }
    if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value, $m) === 1) {
        $hex = strlen($m[1]) === 3 ? $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2] : $m[1];

        return [(float) hexdec(substr($hex, 0, 2)), (float) hexdec(substr($hex, 2, 2)), (float) hexdec(substr($hex, 4, 2)), 1.0];
    }
    if (preg_match('/^rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)\s*(?:,\s*([\d.]+)\s*)?\)$/', $value, $m) === 1) {
        return [(float) $m[1], (float) $m[2], (float) $m[3], isset($m[4]) ? (float) $m[4] : 1.0];
    }
    throw new RuntimeException('Farbe nicht lesbar: ' . $value);
}

/** Farbe mit Deckkraft über einer deckenden Fläche. */
function composite(array $top, array $bottom): array
{
    $a = $top[3];

    return [$top[0] * $a + $bottom[0] * (1 - $a), $top[1] * $a + $bottom[1] * (1 - $a), $top[2] * $a + $bottom[2] * (1 - $a), 1.0];
}

function contrast(array $a, array $b): float
{
    $luminance = static function (array $c): float {
        $channels = array_map(static function (float $v): float {
            $v /= 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, array_slice($c, 0, 3));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    };
    $la = $luminance($a);
    $lb = $luminance($b);

    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

/** Letzte Deklaration einer Eigenschaft für einen Selektor (Kaskade nach Reihenfolge, ohne @media). */
function lastDeclaration(array $rules, string $selector, array $properties): ?string
{
    $found = null;
    foreach ($rules as [$selectors, $declarations, $media]) {
        if ($media !== '' || !in_array($selector, $selectors, true)) {
            continue;
        }
        foreach ($properties as $property) {
            if (isset($declarations[$property])) {
                $found = $declarations[$property];
            }
        }
    }

    return $found;
}

T::run('style.css: Rahmen der Eingabefelder mindestens 3:1 (THEME-08)', static function (): void {
    $rules = cssRules((string) file_get_contents(THEME_DIR . '/style.css'));
    $vars = rootVars($rules);
    T::check(isset($vars['--input-border']), 'eigene Variable --input-border für Eingaberahmen');
    if (isset($vars['--input-border'])) {
        $border = parseColor($vars['--input-border'], $vars);
        foreach (['--surface', '--ground', '--surface-tint'] as $background) {
            $ratio = contrast($border, parseColor($vars[$background], $vars));
            T::check($ratio >= 3.0, sprintf('--input-border %s gegen %s %s: %.2f:1 (mindestens 3:1)', $vars['--input-border'], $background, $vars[$background], $ratio));
        }
    }
    foreach (['.form-control', '.form-field input', '.form-field textarea'] as $selector) {
        $value = lastDeclaration($rules, $selector, ['border', 'border-color']) ?? '';
        T::check(str_contains($value, 'var(--input-border)'), $selector . ': Rahmen aus var(--input-border) (' . $value . ')');
    }
});

T::run('style.css: lange Wörter brechen um, Spalten schrumpfen (THEME-13)', static function (): void {
    $rules = cssRules((string) file_get_contents(THEME_DIR . '/style.css'));
    $minWidth = [];
    foreach ($rules as [$selectors, $declarations, $media]) {
        if ($media !== '') {
            continue;
        }
        if (($declarations['min-width'] ?? '') === '0') {
            $minWidth = array_merge($minWidth, $selectors);
        }
    }
    // An der Wurzel: body vererbt den Umbruch an jedes Textelement (Titel, Schlagwörter, Kategorien, Autorennamen, Kommentare).
    T::check(lastDeclaration($rules, 'body', ['overflow-wrap']) === 'anywhere', 'body: overflow-wrap: anywhere (lange Wörter und Adressen brechen überall um, nicht nur in Titeln)');
    $normal = [];
    foreach ($rules as [$selectors, $declarations, $media]) {
        foreach (['overflow-wrap', 'word-wrap'] as $property) {
            if ($media === '' && in_array($declarations[$property] ?? '', ['normal', 'initial', 'unset'], true)) {
                $normal = array_merge($normal, $selectors);
            }
        }
    }
    T::same([], $normal, 'keine Regel setzt overflow-wrap wieder auf normal');
    T::same('wrap', lastDeclaration($rules, '.breadcrumb-inner', ['flex-wrap']), '.breadcrumb-inner: flex-wrap: wrap (Glieder rutschen in die nächste Zeile, statt mitten im Wort getrennt zu werden)');
    foreach (['.content-main', '.sidebar', '.breadcrumb-inner .cur', '.comment-body', '.author-box-info'] as $selector) {
        T::check(in_array($selector, $minWidth, true), $selector . ': min-width: 0 (Grid-/Flex-Spalte schrumpft unter die Breite des längsten Worts)');
    }
});

T::run('style.css: Badge „UPDATE“ lesbar (THEME-14)', static function (): void {
    $rules = cssRules((string) file_get_contents(THEME_DIR . '/style.css'));
    $vars = rootVars($rules);
    $color = lastDeclaration($rules, '.meridian-update-badge', ['color']) ?? '';
    $background = lastDeclaration($rules, '.meridian-update-badge', ['background', 'background-color']) ?? '';
    $size = lastDeclaration($rules, '.meridian-update-badge', ['font-size']) ?? '';
    T::check(!str_contains($color, '--ink-ghost'), 'Textfarbe nicht mehr --ink-ghost (' . $color . ')');
    T::check(preg_match('/^([\d.]+)rem$/', $size, $m) === 1 && (float) $m[1] >= 0.7, 'Schriftgröße mindestens .7rem (' . $size . ')');
    foreach (['--ground', '--surface', '--surface-tint'] as $page) {
        $fill = composite(parseColor($background, $vars), parseColor($vars[$page], $vars));
        $ratio = contrast(parseColor($color, $vars), $fill);
        T::check($ratio >= 4.5, sprintf('Kontrast auf %s: %.2f:1 (mindestens 4,5:1)', $page, $ratio));
    }
});

T::run('style.css: Druckansicht und Farbschema (THEME-24, THEME-29)', static function (): void {
    $rules = cssRules((string) file_get_contents(THEME_DIR . '/style.css'));
    $hidden = [];
    $after = false;
    $black = false;
    foreach ($rules as [$selectors, $declarations, $media]) {
        if (!str_contains($media, 'print')) {
            continue;
        }
        if (str_contains((string) ($declarations['display'] ?? ''), 'none')) {
            $hidden = array_merge($hidden, $selectors);
        }
        foreach ($selectors as $selector) {
            if (str_contains($selector, 'a[href^="http"]') && str_contains($selector, '::after') && str_contains((string) ($declarations['content'] ?? ''), 'attr(href)')) {
                $after = true;
            }
        }
        if (in_array('body', $selectors, true) && str_contains((string) ($declarations['color'] ?? ''), '#000') && str_contains((string) ($declarations['background'] ?? ''), '#fff')) {
            $black = true;
        }
    }
    foreach (['.site-header', '.category-bar', '.sidebar', '.share-btn', '.comment-form-wrap', '.site-footer', '#cms-cookie-bar', '#cms-cookie-consent-root', '.scroll-top', '.skip-link', '.mobile-nav-panel'] as $selector) {
        T::check(in_array($selector, $hidden, true), '@media print: ' . $selector . ' ausgeblendet');
    }
    T::check($after, '@media print: Ziel externer Links wird hinter dem Linktext ausgegeben (a[href^="http"]::after mit attr(href))');
    T::check($black, '@media print: schwarzer Text auf weißem Grund');
    $vars = rootVars($rules);
    T::same('light', $vars['color-scheme'] ?? null, ':root { color-scheme: light } (Formularelemente und Bildlaufleisten hell, auch bei dunklem System)');
});

// ── Teil 2: Testinstallation ──────────────────────────────────────────────────────────────────────────────────

$host = (string) getenv('CMS_TEST_DB_HOST');
if ($host === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl')) {
    $why = 'Teil 2 und 3 übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)';
    echo '  ' . $why . PHP_EOL;
    T::info($why);
    T::finish();
}

$dbName = TestDatabasePrefix::resolve('ta11y_') . getmypid() . '_' . bin2hex(random_bytes(3));
$siteDir = sys_get_temp_dir() . '/cms-theme-a11y-' . $dbName;
$pagesDir = (string) getenv('CMS_TEST_THEME_A11Y_KEEP');
$keepPages = $pagesDir !== '';
if (!$keepPages) {
    $pagesDir = $siteDir . '-pages';
}
$server = null;
register_shutdown_function(static function () use (&$server, $dbName, $siteDir, $pagesDir, $keepPages): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    try {
        adminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (\Throwable) {
    }
    removeTree($siteDir);
    if (!$keepPages) {
        removeTree($pagesDir);
    }
});

buildSite($siteDir);
adminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
adminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --install ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($dbName), $code);
if ($code !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)');
    T::finish();
}
$pdo = sitePdo($dbName);
CoreSiteFixture::seed($pdo, 'cms_', ['posts' => 40, 'pages' => 10, 'users' => 20, 'media' => 40, 'comments' => 40, 'orders' => 10, 'submissions' => 10, 'categories' => 6, 'tags' => 20], $siteDir . '/uploads');

// Neuester Beitrag (40) mit einem Wort aus 100 Zeichen im Titel: steht unter „Neueste Beiträge“ in jeder Sidebar (THEME-13).
const LONG_WORD = 'Donaudampfschifffahrtselektrizitätenhauptbetriebswerkbauunterbeamtengesellschaftskapitänsmützenhalt';
$pdo->prepare('UPDATE cms_posts SET title = ? WHERE id = 40')->execute([LONG_WORD]);
// Beitrag 39 mit Aktualisierungsdatum: Badge „UPDATE“ in den Listen (THEME-14).
$pdo->exec('UPDATE cms_posts SET content_updated_at = NOW() WHERE id = 39');
// Hauptmenü mit Untermenü (THEME-23).
$menu = [
    ['label' => 'Startseite', 'url' => '/'],
    ['label' => 'Themen', 'url' => '/blog', 'children' => [['label' => 'Kategorie 1', 'url' => '/kategorie/kategorie-1'], ['label' => 'Kategorie 2', 'url' => '/kategorie/kategorie-2']]],
    ['label' => 'Seite', 'url' => '/seite-1'],
];
$pdo->prepare("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('menu_primary', ?, 1)")->execute([json_encode($menu, JSON_UNESCAPED_UNICODE)]);
$category = (int) $pdo->query('SELECT category_id FROM cms_posts WHERE id = 40')->fetchColumn();
$tag = (int) $pdo->query('SELECT tag_id FROM cms_post_tag_rel WHERE post_id = 40 ORDER BY tag_id LIMIT 1')->fetchColumn();
// Lange Wörter außerhalb der Titel (THEME-13): Kategorie und Schlagwort von Beitrag 40 (Sidebar „Kategorien“, Schlagwort-Wolke,
// Meta der „Neuesten Beiträge“, Schlagwörter und Autorenkasten im Beitrag), Anzeigename seines Autors und ein freigegebener
// Kommentar eines Besuchers mit langer Adresse in Name und Text unter Beitrag 38.
const LONG_CATEGORY = 'Grundstücksverkehrsgenehmigungszuständigkeitsübertragungsverordnungsentwurfsbegründungsabschnitt';
const LONG_TAG = 'Rindfleischetikettierungsüberwachungsaufgabenübertragungsgesetzesnovellierungsentwurfsfassung';
const LONG_AUTHOR = 'Bartholomäusschwarzenbergerhofstetterwaldbrunnerkirchhofmüllergrubenreitersteinbacherhuber';
const LONG_URL = 'https://downloads.example.org/archiv?datei=0123456789abcdef0123456789abcdef0123456789abcdef0123';
$pdo->prepare('UPDATE cms_post_categories SET name = ? WHERE id = ?')->execute([LONG_CATEGORY, $category]);
$pdo->prepare('UPDATE cms_post_tags SET name = ? WHERE id = ?')->execute([LONG_TAG, $tag]);
$pdo->prepare('UPDATE cms_users SET display_name = ? WHERE id = (SELECT author_id FROM (SELECT author_id FROM cms_posts WHERE id = 40) AS p)')->execute([LONG_AUTHOR]);
$pdo->prepare("INSERT INTO cms_comments (post_id, user_id, author, author_email, author_ip, content, status, post_date) VALUES (38, NULL, ?, 'besuch@example.test', '203.0.113.9', ?, 'approved', NOW())")
    ->execute([LONG_URL, 'Mehr dazu unter ' . LONG_URL . ' (Download).']);

[$server, $base] = startServer($siteDir);

/** Seiten der Prüfung: Schlüssel => Pfad. */
$pages = [
    'start' => '/',
    'blog' => '/blog',
    'beitrag' => '/blog/beitrag-38',
    'beitrag-lang' => '/blog/beitrag-40',
    'kategorie' => '/kategorie/kategorie-' . $category,
    'tag' => '/tag/schlagwort-' . $tag,
    'suche' => '/search?q=Betrieb',
    'seite' => '/seite-1',
    'autor' => '/author/1',
];
$html = [];
foreach ($pages as $key => $path) {
    $response = request($base, $path);
    $html[$key] = $response['body'];
    T::check($response['status'] === 200, $path . ': HTTP 200 (' . $response['status'] . ')');
}

/** @return DOMXPath */
function xp(string $html): DOMXPath
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();

    return new DOMXPath($doc);
}

/** Variablen aus `<style id="meridian-custom-vars">`. @return array<string, string> */
function runtimeVars(string $html): array
{
    $vars = [];
    if (preg_match('~<style id="meridian-custom-vars"[^>]*>(.*?)</style>~s', $html, $m) === 1 && preg_match('/:root\s*\{([^}]*)\}/', $m[1], $root) === 1) {
        foreach (explode(';', $root[1]) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $vars[trim($name)] = trim($value);
            }
        }
    }

    return $vars;
}

/**
 * Sichtbare Formularfelder ohne zugänglichen Namen aus einer Beschriftung bzw. ohne `<label>`.
 *
 * @return array{0: list<string>, 1: list<string>} [ohne jeden Namen, ohne <label>]
 */
function unlabelledFields(DOMXPath $x): array
{
    $noName = [];
    $noLabel = [];
    foreach ($x->query('//input[not(@type="hidden") and not(@type="submit") and not(@type="button")] | //textarea | //select') as $field) {
        /** @var DOMElement $field */
        $hidden = $x->query('ancestor-or-self::*[@aria-hidden="true" or contains(concat(" ", normalize-space(@class), " "), " visually-hidden ") or @hidden or @inert]', $field)->length > 0;
        if ($hidden) {
            continue;
        }
        $id = $field->getAttribute('id');
        $labels = $x->query('ancestor::label', $field)->length + ($id !== '' ? $x->query('//label[@for="' . $id . '"]')->length : 0);
        $describe = $field->nodeName . '[name=' . $field->getAttribute('name') . ']';
        if ($labels === 0) {
            $noLabel[] = $describe;
            if (trim($field->getAttribute('aria-label')) === '' && trim($field->getAttribute('aria-labelledby')) === '') {
                $noName[] = $describe;
            }
        }
    }

    return [$noName, $noLabel];
}

T::run('Formularfelder: Kommentarformular mit verknüpften Beschriftungen, Sidebar-Suche benannt (THEME-05, THEME-09)', static function () use ($html): void {
    $x = xp($html['beitrag']);
    $form = $x->query('//form[contains(@action, "/comments/post")]');
    T::same(1, $form->length, 'Beitrag: Kommentarformular vorhanden');
    foreach (['author' => 'input', 'email' => 'input', 'comment' => 'textarea'] as $name => $tag) {
        $field = $x->query('//form[contains(@action, "/comments/post")]//' . $tag . '[@name="' . $name . '"]')->item(0);
        $id = $field instanceof DOMElement ? $field->getAttribute('id') : '';
        T::check($id !== '' && str_ends_with($id, '-38'), $tag . '[name=' . $name . ']: eindeutige id mit Beitrags-ID (' . $id . ')');
        $label = $id !== '' ? $x->query('//label[@for="' . $id . '"]') : null;
        T::check($label !== null && $label->length === 1 && trim($label->item(0)->textContent, " *\n\t") !== '', $tag . '[name=' . $name . ']: genau ein <label for> mit Text');
        T::check($field instanceof DOMElement && $field->hasAttribute('required'), $tag . '[name=' . $name . ']: Pflichtfeld bleibt required');
        T::same(1, $label !== null && $label->length === 1 ? $x->query('.//span[contains(@class,"form-required")][@aria-hidden="true"]', $label->item(0))->length : 0, $tag . '[name=' . $name . ']: Sternchen für Screenreader verborgen (Pflicht über required)');
    }
    [, $noLabel] = unlabelledFields($x);
    T::same([], array_values(array_filter($noLabel, static fn (string $f): bool => !str_starts_with($f, 'input[name=q]'))), 'Beitrag: jedes sichtbare Formularfeld außer der Suche hat ein <label>');

    $x = xp($html['blog']);
    $search = $x->query('//aside[contains(@class,"sidebar")]//input[@type="search"]')->item(0);
    T::check($search instanceof DOMElement && trim($search->getAttribute('aria-label')) !== '', 'Blog: Suchfeld der Sidebar hat einen Namen (aria-label: ' . ($search instanceof DOMElement ? $search->getAttribute('aria-label') : '–') . ')');
    foreach ($html as $key => $page) {
        [$noName] = unlabelledFields(xp($page));
        T::same([], $noName, $key . ': kein sichtbares Formularfeld ohne Namen');
    }
});

T::run('Laufzeit-CSS: eigener Eingaberahmen, --rule-heavy nicht gleich --rule, theme-color und color-scheme (THEME-08, THEME-29)', static function () use ($html, $base, $pdo, $siteDir): void {
    $vars = runtimeVars($html['blog']);
    T::check($vars !== [], 'Laufzeit-CSS (meridian-custom-vars) vorhanden');
    T::check(($vars['--rule-heavy'] ?? '') !== '' && ($vars['--rule-heavy'] ?? '') !== ($vars['--rule'] ?? ''), '--rule-heavy wird nicht mit --rule überschrieben (' . ($vars['--rule-heavy'] ?? '–') . ' / ' . ($vars['--rule'] ?? '–') . ')');
    T::same('#8a887f', $vars['--input-border'] ?? null, 'Standard für --input-border aus dem Customizer: #8a887f');
    $x = xp($html['blog']);
    T::same($vars['--ground'] ?? null, $x->evaluate('string(//meta[@name="theme-color"]/@content)'), 'theme-color = Seitenhintergrund aus dem Customizer');
    T::same('light', $x->evaluate('string(//meta[@name="color-scheme"]/@content)'), '<meta name="color-scheme" content="light">');

    // Angepasste Farben: heller Eingaberahmen wird auf 3:1 abgedunkelt, theme-color folgt dem Seitenhintergrund.
    $insert = $pdo->prepare("INSERT INTO cms_theme_customizations (theme_slug, setting_category, setting_key, setting_value, user_id) VALUES ('cms-default', 'colors', ?, ?, NULL)");
    foreach (['ground_color' => '#eef3f8', 'rule_color' => '#d0d0d0', 'input_border_color' => '#dddddd', 'rule_heavy_color' => '#b0b0b0'] as $key => $value) {
        $insert->execute([$key, $value]);
    }
    clearCache($siteDir);
    $page = request($base, '/blog?farben=1')['body'];
    $vars = runtimeVars($page);
    T::same('#eef3f8', xp($page)->evaluate('string(//meta[@name="theme-color"]/@content)'), 'theme-color folgt dem angepassten Seitenhintergrund');
    T::same('#b0b0b0', $vars['--rule-heavy'] ?? null, '--rule-heavy aus eigenem Customizer-Wert');
    $border = $vars['--input-border'] ?? '';
    T::check($border !== '' && $border !== '#dddddd', 'zu heller Eingaberahmen wird abgedunkelt (' . $border . ')');
    if ($border !== '') {
        foreach (['--surface', '--ground', '--surface-tint'] as $background) {
            $ratio = contrast(parseColor($border), parseColor($vars[$background] ?? '#ffffff'));
            T::check($ratio >= 3.0, sprintf('angepasster Eingaberahmen gegen %s: %.2f:1 (mindestens 3:1)', $background, $ratio));
        }
    }
    $pdo->exec("DELETE FROM cms_theme_customizations WHERE theme_slug = 'cms-default'");

    // Dunklere getönte Fläche (Kommentarformular, Suchkopf der Suchseite) mit dem Standardrahmen: 2,66:1 ohne Abdunkeln.
    $insert->execute(['surface_tint_color', '#e0dfd8']);
    clearCache($siteDir);
    $vars = runtimeVars(request($base, '/blog?farben=2')['body']);
    T::same('#e0dfd8', $vars['--surface-tint'] ?? null, '--surface-tint aus eigenem Customizer-Wert');
    $border = $vars['--input-border'] ?? '';
    T::check($border !== '' && $border !== '#8a887f', 'Standardrahmen wird auf dunklerer getönter Fläche abgedunkelt (' . $border . ')');
    if ($border !== '') {
        foreach (['--surface-tint', '--surface', '--ground'] as $background) {
            $ratio = contrast(parseColor($border), parseColor($vars[$background] ?? '#ffffff'));
            T::check($ratio >= 3.0, sprintf('Eingaberahmen bei getönter Fläche #e0dfd8 gegen %s: %.2f:1 (mindestens 3:1)', $background, $ratio));
        }
    }
    $pdo->exec("DELETE FROM cms_theme_customizations WHERE theme_slug = 'cms-default'");
    clearCache($siteDir);
});

T::run('Ausgabe: Badge „UPDATE“, Untermenü und langer Titel in den Listen (Voraussetzungen der Browser-Prüfung)', static function () use ($html): void {
    T::check(str_contains($html['blog'], 'class="meridian-update-badge"'), 'Blog: Badge „UPDATE“ an Beitrag 39');
    T::check(xp($html['blog'])->query('//header//div[contains(@class,"nav-group")]/div[contains(@class,"nav-dropdown")]/a')->length === 2, 'Header: Untermenü (.nav-group) mit zwei Einträgen');
    foreach (['blog', 'kategorie', 'tag', 'suche', 'beitrag-lang'] as $key) {
        T::check(str_contains($html[$key], LONG_WORD), $key . ': der lange Titel steht auf der Seite');
    }
    $long = ['LONG_CATEGORY' => ['blog', 'kategorie', 'beitrag-lang'], 'LONG_TAG' => ['blog', 'tag', 'beitrag-lang'], 'LONG_AUTHOR' => ['beitrag-lang', 'autor']];
    foreach ($long as $constant => $keys) {
        foreach ($keys as $key) {
            T::check(str_contains($html[$key], htmlspecialchars((string) constant($constant), ENT_QUOTES, 'UTF-8')), $key . ': ' . $constant . ' steht auf der Seite');
        }
    }
    $comment = xp($html['beitrag'])->query('//*[contains(@class,"comment-item")]//*[contains(@class,"comment-name") and normalize-space(.)="' . LONG_URL . '"]');
    T::check($comment->length === 1 && str_contains($html['beitrag'], 'Mehr dazu unter ' . htmlspecialchars(LONG_URL, ENT_QUOTES, 'UTF-8')), 'beitrag: Kommentar mit langer Adresse in Name und Text');
});

// ── Teil 3: Browser ───────────────────────────────────────────────────────────────────────────────────────────

savePages($pagesDir, $pages, $html, $base);
if ($keepPages) {
    T::info('Seiten für browser.cjs: ' . $pagesDir);
}

T::run('Browser (Chromium, Playwright, axe-core): Sprunglink, Escape, Untermenü, Kontraste, 320 px, Druck', static function () use ($pagesDir): void {
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    $probe = $node !== '' ? trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');require(\'axe-core\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) : '';
    if ($probe !== 'ok') {
        T::info('Browser-Prüfung übersprungen: node, Playwright (mit Chromium) und axe-core nötig (NODE_PATH auf das Verzeichnis mit axe-core setzen)');

        return;
    }
    $output = [];
    exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/browser.cjs') . ' ' . escapeshellarg($pagesDir) . ' 2>&1', $output, $code);
    $text = implode("\n", $output);
    if (T::$verbose) {
        echo $text . PHP_EOL;
    }
    T::same(0, $code, 'Browser-Prüfung fehlerfrei: ' . (string) end($output), $text);
});

T::finish();

// ── Hilfsfunktionen ─────────────────────────────────────────────────────────────────────────────────────────────

function adminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function sitePdo(string $dbName): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/**
 * Testinstallation wie in `core-performance`: Verzeichnisse des Repositorys als symbolische Verknüpfung, eigene `cache/`, `logs/`,
 * `uploads/`, `config/` und Kopien von `index.php` und `config.php`. Dateien der Testinstallation NICHT bearbeiten.
 */
function buildSite(string $siteDir): void
{
    $source = dirname(__DIR__, 2) . '/CMS';
    removeTree($siteDir);
    mkdir($siteDir, 0755, true);
    foreach (scandir($source) ?: [] as $entry) {
        if (in_array($entry, ['.', '..', 'cache', 'logs', 'uploads', 'config', 'backups', 'private', 'index.php', 'config.php', 'install.lock'], true)) {
            continue;
        }
        symlink($source . '/' . $entry, $siteDir . '/' . $entry);
    }
    copy($source . '/index.php', $siteDir . '/index.php');
    copy($source . '/config.php', $siteDir . '/config.php');
    foreach (['cache', 'logs', 'uploads', 'config', 'backups', 'private'] as $dir) {
        mkdir($siteDir . '/' . $dir, 0755, true);
    }
    // PHP unter der Mindestversion der gebündelten Bibliotheken: Plattformprüfung des Bootstraps als bestanden vormerken.
    $minPhp = preg_match("/MIN_PHP = '([0-9.]+)'/", (string) file_get_contents($source . '/core/Version.php'), $m) === 1 ? $m[1] : '8.4.1';
    if (version_compare(PHP_VERSION, $minPhp, '<')) {
        $signature = PHP_VERSION . '|' . $minPhp;
        foreach (['mailer', 'mime', 'translation', 'yaml', 'clock', 'egulias-email-validator'] as $package) {
            $manifest = $siteDir . '/assets/' . $package . '/composer.json';
            $signature .= '|' . (is_file($manifest) ? (string) filemtime($manifest) : '-');
        }
        file_put_contents($siteDir . '/cache/platform_ok_' . hash('crc32b', $signature) . '.flag', '');
    }
}

/** Installer wie `install.php` (Schritt 5), in einem eigenen Prozess (`--install`), weil er Konstanten setzt. */
function installSite(string $siteDir, string $dbName): void
{
    define('ABSPATH', $siteDir . '/');
    define('CMS_INSTALLER_RUNNING', true);
    require $siteDir . '/install/InstallerService.php';
    $installer = new \CMS\Install\InstallerService($siteDir);
    $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
    $site = ['site_name' => 'Barrierefreiheit', 'site_url' => 'http://127.0.0.1', 'admin_email' => 'admin@example.test'];
    $modules = $installer->getDefaultInstallableCoreModuleStates();
    $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
    $pdo = sitePdo($dbName);
    $installer->createDatabaseTables($pdo, 'cms_');
    $ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', 'Admin-A11y-2026!x', 'cms_') === true;
    $ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $modules, 'classic');
    $installer->initializeLandingPageData($pdo, 'cms_');
    $installer->clearSchemaManagerFlagFile();
    $installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
    exit($ok ? 0 : 1);
}

/** Zwischenspeicher der Testinstallation leeren (Seiten- und Options-Cache), Plattform-Merker behalten. */
function clearCache(string $siteDir): void
{
    foreach (scandir($siteDir . '/cache') ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..' && !str_starts_with($entry, 'platform_ok_')) {
            removeTree($siteDir . '/cache/' . $entry);
        }
    }
}

/** @return array{0: resource, 1: string} Prozess und Basis-URL */
function startServer(string $siteDir): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    fclose($probe);
    $env = array_merge(getenv(), ['CMS_A11Y_SITE' => $siteDir]);
    unset($env['PHP_CLI_SERVER_WORKERS']);
    $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $siteDir, __DIR__ . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $siteDir . '/logs/server.log', 'a'], 2 => ['file', $siteDir . '/logs/server.log', 'a']], $pipes, $siteDir, $env);
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(50000);
    }

    return [$process, 'http://127.0.0.1:' . $port];
}

/** @return array{status: int, body: string, type: string} */
function request(string $base, string $path): array
{
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) theme-a11y'], CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'type' => $type];
}

/**
 * Seiten und ihre Stylesheets/Skripte für `browser.cjs` ablegen: `manifest.json` mit `pages` (Pfad → Datei) und `files`
 * (Pfad mit Abfrage → [Datei, Typ]). Der Browser lädt alles über Request-Interception, ohne Server.
 */
function savePages(string $dir, array $pages, array $html, string $base): void
{
    removeTree($dir);
    mkdir($dir . '/files', 0700, true);
    $manifest = ['origin' => 'http://127.0.0.1', 'pages' => [], 'files' => []];
    foreach ($pages as $key => $path) {
        file_put_contents($dir . '/' . $key . '.html', $html[$key]);
        $manifest['pages'][$path] = ['file' => $key . '.html', 'key' => $key];
        preg_match_all('/<(?:link|script)\b[^>]*?\b(?:href|src)="([^"]+)"/i', $html[$key], $refs);
        foreach ($refs[1] as $ref) {
            $ref = html_entity_decode($ref, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $parts = parse_url($ref);
            if (($parts['host'] ?? '127.0.0.1') !== '127.0.0.1' || !isset($parts['path'])) {
                continue;
            }
            $local = $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
            if (isset($manifest['files'][$local]) || !preg_match('/\.(css|js|woff2?|svg|png|jpe?g|webp|json)$/i', $parts['path'])) {
                continue;
            }
            $response = request($base, $local);
            if ($response['status'] !== 200) {
                continue;
            }
            $file = 'files/' . sha1($local) . '.' . strtolower(pathinfo($parts['path'], PATHINFO_EXTENSION));
            file_put_contents($dir . '/' . $file, $response['body']);
            $manifest['files'][$local] = [$file, $response['type']];
        }
    }
    file_put_contents($dir . '/manifest.json', json_encode($manifest + ['longWord' => LONG_WORD], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
}

function removeTree(string $dir): void
{
    if ($dir === '' || !file_exists($dir) && !is_link($dir)) {
        return;
    }
    if (is_link($dir) || is_file($dir)) {
        @unlink($dir);

        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            removeTree($dir . '/' . $entry);
        }
    }
    @rmdir($dir);
}
