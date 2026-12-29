<?php
/**
 * Ladeverhalten öffentlicher Seiten (4.4.0, V44-08 und V50-64).
 *
 * Teil 1 ohne Datenbank: kritisches CSS (Auswahl der Regeln, Merkmale, Vollständigkeit je Seite), Nachbearbeitung der fertigen Seite
 * (Stylesheets, Skripte, Lazy Loading, Videos, Vorab-Laden), Schriftauswahl, erlaubte Adressen für Vorabrufe.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation; Einstellungen, Erzeugung, Auslieferung, Einbettungen,
 * Vorabrufe ohne Zählung und ohne Aktion, Aufbewahrung.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/page-loading/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$tmp = sys_get_temp_dir() . '/cms-page-loading-' . getmypid();
define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://example.test/sub');
define('CMS_LOCK_PATH', $tmp . '/locks');
define('LOG_PATH', $tmp . '/logs/');
define('LOG_LEVEL', 'emergency');
define('CMS_DEBUG', false);
T::$verbose = in_array('-v', $argv ?? [], true);

spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Http\PrefetchRequest;
use CMS\Http\PublicPageOptimizer;
use CMS\Services\LocalFontStyles;
use CMS\Services\Performance\CriticalCssReducer;
use CMS\Services\Performance\CriticalCssService;

$tokens = static fn (string ...$names): array => array_fill_keys($names, true);

T::run('Kritisches CSS: nur sicher unbenutzte Regeln entfallen', static function () use ($tokens): void {
    $reduce = static fn (string $css, array $have, array $keep = []): string => (string) (CriticalCssReducer::reduce($css, $have, $keep)['css'] ?? 'null');
    $have = $tokens('html', 'body', 'a', 'div', '.card', '.md:flex', '#top');
    foreach ([
        ['.card{color:red}.foo{color:blue}', '.card{color:red}', 'Klasse'],
        ['.foo,.card>a{x:y}', '.foo,.card>a{x:y}', 'ein Selektor der Liste genügt, die Liste bleibt ganz'],
        ['.card .foo{x:y}#top a{x:y}#weg{x:y}', '#top a{x:y}', 'jedes Merkmal zählt'],
        ['nav{x:y}DIV{x:y}', 'DIV{x:y}', 'Elementnamen ohne Groß-/Kleinschreibung'],
        [':root{--a:1}*{x:y}::selection{x:y}[data-x]{x:y}', ':root{--a:1}*{x:y}::selection{x:y}[data-x]{x:y}', 'ohne Merkmal bleibt'],
        ['.card:not(.foo){x:y}.card:is(.a,.b){x:y}', '.card:not(.foo){x:y}.card:is(.a,.b){x:y}', 'Klammern zählen nicht'],
        ['a[href="x,.foo{"]{x:y}', 'a[href="x,.foo{"]{x:y}', 'Zeichenkette mit Sonderzeichen'],
        ['.md\:flex{x:y}.lg\:flex{x:y}', '.md\:flex{x:y}', 'Escapes'],
        ['.\31 0{x:y}', '.\31 0{x:y}', 'Hex-Escape bleibt'],
        ['@media (min-width:1px){.foo{x:y}.card{x:y}}@media print{.card{x:y}}@media print,screen{.card{x:y}}', '@media (min-width:1px){.card{x:y}}@media print,screen{.card{x:y}}', '@media, Druck entfällt'],
        ['@layer a,b;@layer b{.foo{x:y}}@supports (x:y){.foo{x:y}}', '@layer a,b;@layer b{}', 'Ebenen behalten ihre Reihenfolge'],
        ['@keyframes auf{to{x:y}}@keyframes zu{to{x:y}}.card{animation:auf 1s}', '@keyframes auf{to{x:y}}.card{animation:auf 1s}', 'nur benutzte Animation'],
        ['@font-face{font-family:"Eins";src:url(a)}@font-face{font-family:Zwei;src:url(b)}.card{font-family:"Eins"}', '@font-face{font-family:"Eins";src:url(a)}.card{font-family:"Eins"}', 'nur benutzte Schrift'],
        ['.nav.is-open{x:y}.card.is-open{x:y}.card.active{x:y}', '.card.is-open{x:y}.card.active{x:y}', 'Zustandsklassen'],
        ['.card{& .foo{x:y}color:red}', '.card{& .foo{x:y}color:red}', 'verschachtelte Regel bleibt ganz'],
        ['@charset "utf-8";.card{content:"}"}', '.card{content:"}"}', 'Klammer in Zeichenkette'],
    ] as [$css, $expected, $label]) {
        T::same($expected, $reduce($css, $have), $label);
    }
    T::same('.menu-haupt{x:y}', $reduce('.menu-haupt{x:y}.andere{x:y}', $have, ['.menu-*']), 'Ausnahmeliste');
    foreach (['@import "a.css";.card{x:y}', '.card{x:y', '.card{x:y}}', '.card{content:"</style>"}'] as $bad) {
        T::same('null', $reduce($bad, $have), 'ungeeignet: ' . $bad);
    }
    $result = CriticalCssReducer::reduce('.foo .bar,.card .baz{x:y}.qux,.card{x:y}', $have);
    T::same(['.foo', '.baz'], $result['missing'] ?? null, 'je entfallenem Selektor ein fehlendes Merkmal');
});

T::run('Alle eigenen Stylesheets sind lesbar; mit allen Merkmalen bleibt jede Regel', static function (): void {
    foreach ([...glob(ABSPATH . 'assets/css/*.css') ?: [], ...glob(ABSPATH . 'themes/*/style.css') ?: []] as $file) {
        if (str_ends_with($file, '.min.css')) {
            continue;
        }
        $css = CMS\Services\AdminAssetMinifier::minifyCss((string) file_get_contents($file));
        $first = CriticalCssReducer::reduce($css, []);
        if ($first === null) {
            T::check(preg_match('~@import~i', $css) === 1, basename($file) . ' lesbar');
            continue;
        }
        // So lange fehlende Merkmale ergänzen, bis nichts mehr fehlt: Übrig bleibt die ganze Datei ohne Druckregeln.
        $have = [];
        for ($i = 0; $i < 60 && ($missing = (array) (CriticalCssReducer::reduce($css, $have)['missing'] ?? [])) !== []; $i++) {
            $have += array_fill_keys($missing, true);
        }
        $full = CriticalCssReducer::reduce($css, $have);
        T::check(($full['missing'] ?? ['x']) === [] && strlen($first['css']) <= strlen($full['css'] ?? ''), basename($file) . ': vollständig bei allen Merkmalen');
    }
});

$root = $tmp . '/root/';
mkdir($root . 'assets/css', 0775, true);
mkdir($root . 'uploads', 0775, true);
file_put_contents($root . 'assets/css/a.css', '.card{color:red;background:url(../img/x.png)}.foo{color:blue}' . str_repeat('.weg{color:blue}', 50));
file_put_contents($root . 'assets/css/b.css', '.card{color:green}');
file_put_contents($root . 'uploads/fremd.css', '.x{}');
$service = new CriticalCssService($tmp . '/critical');
$page = static fn (string $body, string $head = ''): string => '<!DOCTYPE html><html><head>' . $head . '</head><body>' . $body . '</body></html>';
$optimizer = static fn (array $options = [], bool $anonymous = true, string $theme = 'cms-default', ?CriticalCssService $critical = null, ?Closure $minify = null): PublicPageOptimizer => new PublicPageOptimizer(
    $options + PublicPageOptimizer::OPTIONS, $theme, 'home', $anonymous, $root, 'https://example.test/sub', 'example.test', '/sub/aktuell', $critical, $minify
);

T::run('Kritisches CSS: erfassen, erzeugen, je Seite nur bei Vollständigkeit', static function () use ($page, $optimizer, $service, $root): void {
    $on = ['perf_critical_css' => '1'];
    $links = '<link rel="stylesheet" href="https://example.test/sub/assets/css/a.css?v=1"><link rel="stylesheet" href="/sub/assets/css/b.css">';
    $html = $page('<div class="card">x</div>', $links);
    T::same($html, $optimizer($on, false, 'cms-default', $service)->optimize($html, 'N'), 'angemeldet: unverändert');
    T::same(false, $service->hasPending(), 'angemeldet: nichts erfasst');
    $optimizer($on, true, 'cms-default', $service)->optimize($html, 'N', 404);
    T::same(false, $service->hasPending(), 'Fehlerseite: nichts erfasst');
    T::same($html, $optimizer($on, true, 'cms-default', $service)->optimize($html, 'N'), 'erster Besuch: nur erfasst, Seite unverändert');
    T::same(true, $service->hasPending(), 'erfasst');
    T::same(['busy' => false, 'templates' => 1, 'sheets' => 2, 'skipped' => 0], $service->generate(), 'zwei Kurzfassungen');
    T::same(false, $service->hasPending(), 'verarbeitet');

    $out = $optimizer($on, true, 'cms-default', $service)->optimize($html, 'N');
    T::check(str_contains($out, '<style data-cms-critical nonce="N">.card{color:red;background:url(/sub/assets/css/../img/x.png)}</style>'), 'Kurzfassung mit Nonce und vollständigem Bildpfad', $out);
    T::check(str_contains($out, '</style><link rel="stylesheet" href="https://example.test/sub/assets/css/a.css?v=1" media="print" data-cms-late-css><noscript><link rel="stylesheet" href="https://example.test/sub/assets/css/a.css?v=1"></noscript>'), 'volle Datei direkt dahinter, mit Rückfall ohne Skript');
    T::check(strpos($out, 'color:red') < strpos($out, 'a.css?v=1') && strpos($out, 'a.css?v=1') < strpos($out, 'color:green'), 'Reihenfolge der Dateien bleibt');
    T::same(1, substr_count($out, 'addEventListener("load"'), 'Ladeskript einmal');
    T::check(str_contains($optimizer($on, false, 'cms-default', $service)->optimize($html, 'N'), 'data-cms-critical'), 'gilt auch angemeldet');
    T::same($html, $optimizer($on, true, 'fremdes-theme', $service)->optimize($html, 'N'), 'fremdes Theme ohne Freigabe: unverändert');

    $other = $page('<div class="card"><i class="foo"></i></div>', $links);
    $out = $optimizer($on, true, 'cms-default', $service)->optimize($other, 'N');
    T::check(!str_contains($out, 'color:red') && str_contains($out, 'color:green'), 'Seite mit neuer Klasse: diese Datei lädt normal, die andere bleibt gekürzt');
    $service->generate();
    T::check(str_contains($optimizer($on, true, 'cms-default', $service)->optimize($other, 'N'), '.foo{color:blue}'), 'nach dem nächsten Lauf enthalten');
    T::check(str_contains($optimizer($on, true, 'cms-default', $service)->optimize($html, 'N'), 'color:red'), 'erste Seite weiter abgedeckt');

    foreach (['media="print"', 'title="Alternativ"', 'disabled'] as $attribute) {
        $special = $page('<div class="card">', '<link rel="stylesheet" href="/sub/assets/css/b.css" ' . $attribute . '>');
        T::same($special, $optimizer($on, true, 'cms-default', $service)->optimize($special, 'N'), 'unverändert: ' . $attribute);
    }
    file_put_contents($root . 'assets/css/b.css', '.card{color:black}/* neu */');
    clearstatcache();
    T::check(!str_contains($optimizer($on, true, 'cms-default', $service)->optimize($html, 'N'), 'color:green'), 'geänderte Datei: alte Kurzfassung gilt nicht mehr');
    T::check($service->clear() > 0 && $service->overview() === [], 'verwerfen');
});

T::run('Stylesheets verkleinern: nur eigene Dateien', static function () use ($page, $optimizer): void {
    $seen = [];
    $minify = static function (string $file, string $url) use (&$seen): string {
        $seen[] = $url;

        return 'https://example.test/sub/cache/optimized-assets/' . str_repeat('a', 24) . '.min.css?v=1';
    };
    $head = '<link rel="stylesheet" href="/sub/assets/css/a.css?v=2" media="print"><link rel="stylesheet" href="https://cdn.example/a.css"><link rel="stylesheet" href="/sub/uploads/fremd.css">'
        . '<link rel="stylesheet" href="/sub/assets/../uploads/fremd.css"><link rel="preload" href="/sub/assets/css/a.css">';
    $out = $optimizer(['perf_minify_css' => '1'], true, 'x', null, $minify)->optimize($page('', $head), 'N');
    T::same(['/sub/assets/css/a.css'], $seen, 'nur das eigene Stylesheet');
    T::check(str_contains($out, 'aaa.min.css?v=1"') && str_contains($out, 'media="print"') && str_contains($out, 'cdn.example/a.css'), 'Adresse ersetzt, Medium bleibt');
    $optimizer([], true, 'x', null, $minify)->optimize($page('', $head), 'N');
    T::same(1, count($seen), 'ausgeschaltet: nichts');
});

T::run('Skripte verzögern: nur freigegebene, Einwilligung und Sicherheit gehen vor', static function () use ($page, $optimizer): void {
    $scripts = [
        '<script src="/plugins/chat/a.js" defer></script>',
        '<script type="module" src="/plugins/chat/b.js"></script>',
        '<script src="/assets/js/theme.js" defer></script>',
        '<script type="text/plain" data-category="marketing" src="/plugins/chat/c.js"></script>',
        '<script src="/assets/js/cookieconsent-init.js" defer></script>',
        '<script nonce="N">var chat = "<script src=/plugins/chat/x.js>";</script>',
    ];
    $out = $optimizer(['perf_delay_js' => "plugins/chat\ncookieconsent", 'perf_delay_js_timeout' => '7'])->optimize($page(implode('', $scripts)), 'N');
    T::check(str_contains($out, '<script src="/plugins/chat/a.js" defer type="text/cms-delayed" data-cms-type="">'), 'Skript verzögert');
    T::check(str_contains($out, 'src="/plugins/chat/b.js" type="text/cms-delayed" data-cms-type="module"'), 'Modul merkt sich seinen Typ');
    foreach ([2, 3, 4, 5] as $i) {
        T::check(str_contains($out, $scripts[$i]), 'unverändert: ' . substr($scripts[$i], 0, 60));
    }
    T::check(preg_match('~<script nonce="N">\(function.*7000\).*</script></body>~s', $out) === 1, 'Lader mit Nonce und Wartezeit vor </body>');
    $plain = $page(implode('', $scripts));
    T::same($plain, $optimizer()->optimize($plain, 'N'), 'ohne Liste unverändert');
});

T::run('Lazy Loading: überall an oder überall aus', static function () use ($page, $optimizer): void {
    $img = static fn (int $i, string $extra = ''): string => '<img src="/b' . $i . '.jpg"' . $extra . '>';
    $body = implode('', array_map($img, range(1, 5))) . $img(6, ' loading="eager"') . $img(7, ' fetchpriority="high"') . '<img src="data:x" />'
        . '<iframe src="/k"></iframe><video src="/a.mp4" preload="metadata" poster="/p.jpg"></video><video src="/b.mp4"></video><video src="/c.mp4" autoplay muted></video><noscript><img src="/n.jpg"></noscript>';
    $out = $optimizer()->optimize($page($body), 'N');
    T::check(str_contains($out, $img(3)) && str_contains($out, $img(4, ' loading="lazy"')) && str_contains($out, $img(5, ' loading="lazy"')), 'ab dem vierten Bild ohne eigene Angabe');
    T::check(str_contains($out, $img(6, ' loading="eager"')) && str_contains($out, $img(7, ' fetchpriority="high"')) && str_contains($out, '<img src="data:x" />') && str_contains($out, '<noscript><img src="/n.jpg">'), 'eigene Angaben bleiben');
    T::check(str_contains($out, '<iframe src="/k" loading="lazy">'), 'Rahmen');
    T::check(str_contains($out, '<video src="/a.mp4" poster="/p.jpg" preload="none">') && str_contains($out, '<video src="/b.mp4" preload="metadata">') && str_contains($out, '<video src="/c.mp4" autoplay muted>'), 'Videos');
    $out = $optimizer(['perf_lazy_loading' => '0'])->optimize($page('<img loading="lazy" src="/a.jpg" alt=\'loading="lazy"\'><iframe src="/k" loading=lazy></iframe><video src="/a.mp4"></video>'), 'N');
    T::check(str_contains($out, '<img src="/a.jpg" alt=\'loading="lazy"\'><iframe src="/k"></iframe><video src="/a.mp4">'), 'ausgeschaltet: Angabe überall entfernt, Texte bleiben', $out);
});

T::run('Vorab laden: nur Seiten ohne Folgen, nur ohne Anmeldung', static function () use ($page, $optimizer): void {
    $on = ['perf_prefetch' => '1'];
    $body = '<a href="/sub/blog/eins">1</a><a href="https://example.test/sub/kontakt">2</a><a href="/sub/blog/eins#c">1</a><a href="/sub/aktuell">selbst</a><a href="#x">a</a><a href="/sub/logout">x</a>'
        . '<a href="/sub/blog/drei" rel="nofollow">x</a><a href="/sub/blog?page=2">x</a><a href="https://fremd.test/a">x</a><a href="/anderswo">x</a><a href="/sub/en/order">x</a><a href="/sub/datei" download>x</a><a href="/sub/neu" target="_blank">x</a>';
    $out = $optimizer($on)->optimize($page($body), 'N');
    T::check(str_contains($out, '<script type="speculationrules" nonce="N">{"prefetch":[{"source":"list","urls":["/sub/blog/eins","/sub/kontakt"],"eagerness":"moderate"}]}</script></body>'), 'zwei Adressen', substr($out, -300));
    T::check(!str_contains($optimizer($on, false)->optimize($page($body), 'N'), 'speculationrules'), 'angemeldet: keine Regeln');
    T::check(!str_contains($optimizer()->optimize($page($body), 'N'), 'speculationrules'), 'ab Werk aus');
    foreach (['', '/', '/blog/orders-in-der-praxis', '/en/community/topic/12-titel', '/downloads', '/downloads/werkzeug', '/kb/admin-rechte'] as $path) {
        T::same(true, PrefetchRequest::isSafePath($path), 'erlaubt: ' . $path);
    }
    foreach (['/logout', '/en/logout', '/Logout', '/%6cogout', '/member/profile', '/admin', '/order', '/orders.php', '/download/werkzeug', '/community/thema/3/ungelesen', '/en/community/attachment/9',
        '/newsletter/confirm/abc', '/en/newsletter/unsubscribe/x', '/cms-login', '/mfa-setup', '/search', '/api/v1/status', '/feed', '/media-file', '/preview/x', '/site-table/export/1/csv'] as $path) {
        T::same(false, PrefetchRequest::isSafePath($path), 'gesperrt: ' . $path);
    }
    T::same([true, true, false, false], [PrefetchRequest::isPrefetch(['HTTP_SEC_PURPOSE' => 'prefetch;prerender']), PrefetchRequest::isPrefetch(['HTTP_X_MOZ' => 'prefetch']), PrefetchRequest::isPrefetch([]), PrefetchRequest::isPrefetch(['HTTP_SEC_PURPOSE' => ''])], 'Kopfzeilen');
});

T::run('Schriften: Schnitte, Zeichensätze, Pfade', static function (): void {
    $face = static fn (string $subset, string $weight, string $file): string => "/* {$subset} */\n@font-face {\n  font-family: 'Inter';\n  font-weight: {$weight};\n  src: url('{$file}') format('woff2');\n}\n";
    $css = $face('latin', '400', 'a.woff2') . $face('latin', 'bold', 'b.woff2') . $face('latin-ext', '400', 'c.woff2') . $face('latin', '100 900', 'v.woff2');
    $files = static fn (array $weights, array $subsets, string $source = ''): string => implode('', preg_match_all('~/f/(\w)\.woff2~', LocalFontStyles::select($source ?: $css, $weights, $subsets, '/f/'), $m) ? $m[1] : []);
    T::same(['abcv', 'bv', 'abv', 'acv'], [$files([], []), $files(['700'], []), $files([], ['latin']), $files(['400'], [])], 'Auswahl; variable Schrift deckt ihren Bereich ab');
    T::same('a', $files(['900'], [], $face('latin', '400', 'a.woff2')), 'kein Treffer: Familie bleibt vollständig');
    T::same('', LocalFontStyles::select('@font-face{src:url(a)}</style>', [], [], '/'), 'kein Ausbruch aus dem <style>');
    T::same([[], [], ['400']], [LocalFontStyles::choice('', ['400', '700']), LocalFontStyles::choice('400,700', ['400', '700']), LocalFontStyles::choice('400,x', ['400', '700'])], 'alles oder nichts = keine Einschränkung');
});

$clean = static function (string $dir) use (&$clean): void {
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
        is_dir($dir . '/' . $entry) ? $clean($dir . '/' . $entry) : unlink($dir . '/' . $entry);
    }
    rmdir($dir);
};
$clean($tmp);

if (!LiveSite::configured()) {
    T::info('Teil 2 ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('loading');
$jar = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$save = static function (string $page, string $anchor, array $values) use ($site, $jar): string {
    $html = $site->request($page, $jar)['body'];
    $site->request($page, $jar, ['csrf_token' => LiveSite::csrfToken($html, $anchor)] + $values);

    return $site->request($page, $jar)['body'];
};
$loading = static fn (array $values): string => $save('/admin/performance-settings', 'id="ladeverhalten"', $values + ['action' => 'save_loading_settings', 'perf_delay_js_timeout' => '5', 'perf_embeds_mode' => 'click']);
$blocks = json_encode(['blocks' => [
    ['type' => 'paragraph', 'data' => ['text' => 'Text <a href="/logout">Abmelden</a> <a href="/blog">Blog</a>']],
    ['type' => 'embed', 'data' => ['service' => 'youtube', 'source' => 'https://www.youtube.com/watch?v=abcdefghijk', 'embed' => 'https://www.youtube.com/embed/abcdefghijk', 'width' => 640, 'height' => 360, 'caption' => 'Mein Film']],
]]);
$site->pdo()->prepare("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at) VALUES ('Eins', 'eins', ?, 'published', 1, NOW() - INTERVAL 1 DAY)")->execute([$blocks]);
$post = (string) $site->pdo()->query("SELECT slug FROM cms_posts WHERE slug = 'eins'")->fetchColumn();

T::run('Installation: Einstellungen und kritisches CSS', static function () use ($site, $jar, $loading, $save): void {
    $before = $site->request('/')['body'];
    T::check(!str_contains($before, 'data-cms-critical') && !str_contains($before, 'speculationrules') && !str_contains($before, 'cms-delayed'), 'ab Werk alles aus');
    T::check(str_contains($loading(['perf_critical_css_keep' => '.a b']), '„.a b“ ist ungültig'), 'ungültige Ausnahme abgelehnt');
    T::check(str_contains($loading(['perf_delay_js' => 'x"><script>']), 'ist ungültig'), 'ungültiger Skriptteil abgelehnt');
    $page = $loading(['perf_critical_css' => '1', 'perf_critical_css_keep' => ".menu-*\r\n#x"]);
    T::check(str_contains($page, 'Performance-Einstellungen gespeichert.') && str_contains($page, 'Noch keine Seite erfasst'), 'gespeichert, Stand sichtbar');
    T::same(".menu-*\n#x", (string) $site->pdo()->query("SELECT option_value FROM cms_settings WHERE option_name = 'perf_critical_css_keep'")->fetchColumn(), 'Ausnahmen je Zeile');
    $site->request('/');
    $site->request('/blog/eins');
    T::check(str_contains($save('/admin/performance-settings', 'id="kritisches-css"', ['action' => 'generate_critical_css']), 'Kritisches CSS für'), 'Knopf erzeugt Kurzfassungen');
    $response = $site->request('/');
    $html = $response['body'];
    preg_match("~'nonce-([^']+)'~", $response['headers']['content-security-policy'][0] ?? '', $nonce);
    T::check(str_contains($html, '<style data-cms-critical nonce="' . ($nonce[1] ?? '?') . '">'), 'Startseite mit Kurzfassung und gültiger Nonce');
    preg_match_all('~<style data-cms-critical[^>]*>(.*?)</style>~s', $html, $critical);
    $bytes = strlen(implode('', $critical[1]));
    T::check($bytes > 5000 && $bytes < 60000, 'deutlich kleiner als das volle CSS', (string) $bytes);
    T::check(preg_match('~<link rel="stylesheet" href="[^"]*themes/cms-default/style\.css[^"]*" media="print" data-cms-late-css>~', $html) === 1, 'volles Stylesheet danach');
    $member = $site->request('/member', $jar);
    T::check(!str_contains($member['body'], 'data-cms-critical'), 'Mitgliederbereich unverändert');
});

T::run('Installation: Cron erzeugt neue Kurzfassungen', static function () use ($site, $save): void {
    $save('/admin/performance-settings', 'id="kritisches-css"', ['action' => 'clear_critical_css']);
    T::check(!str_contains($site->request('/')['body'], 'data-cms-critical'), 'verworfen: normal geladen');
    $site->runPhp("CMS\\Bootstrap::instance(); CMS\\Hooks::doAction('cms_cron_hourly');");
    T::check(str_contains($site->request('/')['body'], 'data-cms-critical'), 'nach dem stündlichen Lauf wieder da');
});

T::run('Installation: Einbettungen und verzögerte Skripte', static function () use ($site, $loading): void {
    T::check(str_contains($site->request('/blog/eins')['body'], 'data-cms-embed-src='), 'Zwei-Klick-Platzhalter');
    $site->request('/admin/performance-settings');
    $loading(['perf_embeds_link_only[0]' => 'vimeo']);
    T::check(str_contains($site->request('/blog/eins')['body'], 'data-cms-embed-src='), 'anderer Anbieter: Platzhalter bleibt');
    $loading(['perf_embeds_mode' => 'link', 'perf_delay_js' => 'themes/cms-default/js/theme.js']);
    $html = $site->request('/blog/eins')['body'];
    T::check(!str_contains($html, 'data-cms-embed-src=') && !str_contains($html, 'cms-embed-consent.js') && str_contains($html, 'Video auf YouTube öffnen') && str_contains($html, 'Mein Film'), 'nur Link, ohne Skript');
    T::check(str_contains($html, 'type="text/cms-delayed"') && preg_match("~js/theme\\.js[^>]*type=\"text/cms-delayed\"~", $html) === 1, 'Theme-Skript verzögert', implode("\n", preg_match_all('~<script[^>]*src=[^>]*>~', $html, $m) ? $m[0] : []));
});

T::run('Gate: Vorabruf löst nichts aus und zählt nicht', static function () use ($site, $jar, $loading): void {
    $prefetch = static fn (string $path, ?string $with = null): array => $site->request($path, $with, null, ['Sec-Purpose: prefetch', 'Purpose: prefetch']);
    $loading(['perf_prefetch' => '1']);
    $html = $site->request('/blog/eins')['body'];
    preg_match('~<script type="speculationrules"[^>]*>(.*?)</script>~s', $html, $rules);
    $urls = json_decode($rules[1] ?? '', true)['prefetch'][0]['urls'] ?? [];
    T::check(in_array('/blog', $urls, true) && !in_array('/logout', $urls, true) && preg_grep('~admin|login|member|register|order|search~', $urls) === [], 'nur ungefährliche Adressen', implode(' ', $urls));
    foreach ($urls as $url) {
        $status = $prefetch($url)['status'];
        T::check($status < 400, 'abrufbar: ' . $url, (string) $status);
    }
    T::check(!str_contains($site->request('/blog/eins', $jar)['body'], 'speculationrules'), 'angemeldet: keine Regeln');

    $site->pdo()->exec("INSERT INTO cms_redirect_rules (source_path, site_scope, target_url, redirect_type, is_active, hits) VALUES ('/alt', '', '/blog', 301, 1, 0)");
    $count = static fn (): array => array_map('intval', [
        $site->pdo()->query("SELECT hits FROM cms_redirect_rules WHERE source_path = '/alt'")->fetchColumn(),
        $site->pdo()->query("SELECT COUNT(*) FROM cms_not_found_logs")->fetchColumn(),
        $site->pdo()->query("SELECT COUNT(*) FROM cms_page_views")->fetchColumn(),
    ]);
    $start = $count();
    T::same(301, $prefetch('/alt')['status'], 'Weiterleitung antwortet');
    T::same(404, $prefetch('/gibt-es-nicht')['status'], '404 antwortet');
    T::same($start, $count(), 'Weiterleitung, 404-Monitor und Seitenaufrufe zählen nicht');
    $site->request('/alt');
    $site->request('/gibt-es-nicht');
    $after = $count();
    T::same([$start[0] + 1, $start[1] + 1], [$after[0], $after[1]], 'der echte Aufruf zählt');

    foreach (['/logout', '/en/logout', '/member', '/download/x', '/order', '/search', '/newsletter/confirm/x'] as $path) {
        $response = $prefetch($path, $path === '/logout' ? $jar : null);
        T::same([503, ''], [$response['status'], $response['body']], 'abgelehnt: ' . $path);
    }
    T::same(200, $site->request('/admin', $jar)['status'], 'Vorabruf von /logout meldet nicht ab');
    $loading([]);
    T::check($prefetch('/search')['status'] !== 503, 'ausgeschaltet: keine Sperre');
});

T::run('Installation: Lazy Loading, lokale Schriften, Aufbewahrung', static function () use ($site, $jar, $save): void {
    $set = $site->pdo()->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)');
    mkdir($site->dir . '/uploads/fonts', 0775, true);
    file_put_contents($site->dir . '/uploads/fonts/inter.css', "/* latin */\n@font-face{font-family:'Inter';font-weight:400;src:url('inter-400.woff2') format('woff2')}\n/* latin */\n@font-face{font-family:'Inter';font-weight:700;src:url('inter-700.woff2') format('woff2')}");
    file_put_contents($site->dir . '/uploads/fonts/inter-400.woff2', 'x');
    $site->pdo()->exec("INSERT INTO cms_custom_fonts (name, slug, format, file_path, css_path) VALUES ('Inter', 'inter', 'woff2', 'uploads/fonts/inter-400.woff2', 'uploads/fonts/inter.css')");
    foreach (['privacy_use_local_fonts' => '1', 'font_body' => 'inter', 'font_heading' => 'inter'] as $key => $value) {
        $set->execute([$key, $value]);
    }
    $html = $site->request('/')['body'];
    T::check(str_contains($html, '<style id="cms-local-fonts" nonce="') && str_contains($html, '/uploads/fonts/inter-700.woff2') && !str_contains($html, 'inter.css'), 'Schriften in einem Block statt als Datei');
    T::check(str_contains($html, 'rel="preload" href="' . $site->base . '/uploads/fonts/inter-400.woff2"'), 'Vorladen des Hauptschnitts');
    $page = $save('/admin/font-manager', 'data-font-manager-form="save-assignments"', ['action' => 'save', 'heading_font' => 'inter', 'body_font' => 'inter', 'font_size' => '16', 'line_height' => '1.6', 'use_local_fonts' => '1', 'font_weights[0]' => '700', 'font_subsets[0]' => 'latin']);
    T::check(preg_match('~name="font_weights\[\]" value="700" checked~', $page) === 1 && preg_match('~name="font_weights\[\]" value="400" checked~', $page) !== 1, 'Auswahl im Font Manager');
    $html = $site->request('/')['body'];
    T::check(str_contains($html, 'inter-700.woff2') && !str_contains($html, 'inter-400.woff2'), 'nur der gewählte Schnitt, kein unnötiges Vorladen');

    $id = (int) $site->pdo()->query("SELECT id FROM cms_posts WHERE slug = 'eins'")->fetchColumn();
    for ($i = 0; $i < 8; $i++) {
        $site->pdo()->prepare("INSERT INTO cms_post_revisions (post_id, title, content) VALUES (?, 'R', '')")->execute([$id]);
    }
    $run = 'CMS\\Services\\FeatureHooks\\SystemFeatureHooks::registerRetentionRules(); $r = CMS\\Services\\DataRetentionService::getInstance(); ';
    $out = $site->runPhp($run . 'echo json_encode([$r->runRule("revisions")["count"], $r->runRule("cache_files")["count"]]);');
    T::check(str_contains($out, '[0,0]'), 'ab Werk aus', $out);
    $page = $save('/admin/performance-database', 'id="regelmaessig"', ['action' => 'save_retention_settings', 'perf_retention_revisions' => '5', 'perf_retention_cache' => '1']);
    T::check(str_contains($page, '<option value="5" selected>'), 'gespeichert');
    T::check(str_contains($site->request('/admin/data-retention', $jar)['body'], 'die neuesten 5 je Inhalt'), 'Übersicht nennt die Anzahl statt Tage');
    // Erst nach dem Speichern: Geänderte Einstellungen leeren den Cache.
    $site->runPhp("CMS\\CacheManager::instance()->set('alt', 'x', 1); CMS\\CacheManager::instance()->set('neu', 'x', 999999);");
    foreach (['alt', 'neu'] as $key) {
        touch($site->dir . '/cache/' . hash('sha512', $key) . '.cache', time() - 90000);
    }
    $expired = $site->dir . '/cache/' . hash('sha512', 'alt') . '.cache';
    $raw = explode(':', (string) file_get_contents($expired), 2);
    file_put_contents($expired, $raw[0] . ':' . base64_encode(json_encode(['v' => 'x', 'e' => time() - 90000])));
    touch($expired, time() - 90000);
    $out = $site->runPhp($run . 'echo json_encode([$r->runRule("revisions")["count"], $r->runRule("cache_files")["count"]]);');
    T::check(str_contains($out, '[3,1]'), 'drei Revisionen, eine abgelaufene Datei', $out);
    T::check(!is_file($expired) && is_file($site->dir . '/cache/' . hash('sha512', 'neu') . '.cache'), 'gültiger Eintrag bleibt');
    T::check(!str_contains($site->logs(), 'PHP Fatal') && !str_contains($site->logs(), 'PHP Warning') && !str_contains($site->logs(), 'PublicPageOptimizer:'), 'keine PHP-Fehler', substr($site->logs(), -600));
});

T::finish();
