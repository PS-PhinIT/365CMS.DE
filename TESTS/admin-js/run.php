<?php
/**
 * Admin-Editor-JavaScript und Admin-Assets (Audit 4.3.6, AP-436-19): Prüfungen ohne Browser und ohne Datenbank.
 *
 * Das Verhalten im Browser (Tastatur, Fokus, Konsolenausgaben, Darstellung im Mitgliederbereich, Bereinigung der
 * Blockdaten, Adressen im Link-Panel, Fehlerwege beim Import/Export) prüft `node TESTS/admin-js/browser/run.js`
 * (Chromium; mit `--min` gegen die minifizierten Fassungen). Hier stehen die Teile, die sich ohne Browser prüfen lassen:
 * welche Dateien der Server ausliefert, Regelgleichheit Client/Server und die minifizierten Fassungen (PERF-15).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/admin-js/run.php [-v] [--write-min]
 *   --write-min  erzeugt alle .min-Dateien neu (vor dem Commit nach einer Änderung an einer Quelle)
 */

declare(strict_types=1);

use CMS\Services\AdminAssetMinifier;

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('ASSETS_PATH', ABSPATH . 'assets/');
define('SITE_URL', '');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once ABSPATH . 'includes/functions/options-runtime.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (in_array('--write-min', $argv ?? [], true)) {
    foreach (AdminAssetMinifier::writeAll(ASSETS_PATH) as $file => $size) {
        printf("%-48s %8d -> %8d Byte\n", $file, $size['source'], $size['minified']);
    }
    exit(0);
}

$read = static fn (string $path): string => (string) file_get_contents(ABSPATH . $path);

/** Regeln (Selektorliste => Rumpf) eines Stylesheets, Kommentare entfernt, @media-Blöcke flach. */
$cssRules = static function (string $css): array {
    $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER);
    $rules = [];
    foreach ($matches as $match) {
        $rules[] = [trim((string) preg_replace('/^@[^{]*\{/', '', trim($match[1]))), $match[2]];
    }

    return $rules;
};

T::run('AJS-02: Editor-Stylesheet editor-ui.css wird mit jedem Editor ausgeliefert', static function () use ($read, $cssRules): void {
    T::check(is_file(ASSETS_PATH . 'css/editor-ui.css'), 'CMS/assets/css/editor-ui.css ist vorhanden');
    $service = new \CMS\Services\EditorJs\EditorJsAssetService();
    $urls = $service->getPageAssets()['css'];
    T::check(array_filter($urls, static fn (string $url): bool => str_contains($url, 'css/editor-ui.')) !== [], 'getPageAssets() nennt editor-ui.css (Admin)', implode(', ', $urls));

    // Mitgliederbereich: render() gibt die Tags selbst aus; der Kopf lädt admin.css nicht.
    ob_start();
    $html = $service->render('bio', '', ['context' => 'member_bio']);
    $html = (string) ob_get_clean() . $html;
    T::check(preg_match('#<link rel="stylesheet" href="[^"]*css/editor-ui\.(?:min\.)?css#', $html) === 1, 'render() gibt <link> auf editor-ui.css aus (Mitgliederbereich)');
    $memberHead = $read('member/partials/header.php');
    T::check(!str_contains(substr($memberHead, 0, (int) strpos($memberHead, '</head>')), "css/admin.css"), 'Kopf des Mitgliederbereichs lädt admin.css nicht (deshalb eigenes Editor-Stylesheet)');

    $editorUi = $read('assets/css/editor-ui.css');
    $admin = $read('assets/css/admin.css');
    foreach (['.editorjs-wrap {', '.editorjs-toolbar {', '.cms-link-props {', '.cms-editorjs-media-picker {', '.cms-link-props__check {'] as $selector) {
        T::check(str_contains($editorUi, "\n" . $selector), $selector . ' steht in editor-ui.css');
    }
    $editorSelector = '/^(?:\.editorjs-|\.cms-editorjs-|\.cms-link-props|\.cms-embed-|\.ce-|\.cdx-|\.codex-editor|\.image-tool|\.link-tool|\.embed-tool)/';
    $leftovers = [];
    foreach ($cssRules($admin) as [$selectors]) {
        foreach (explode(',', $selectors) as $selector) {
            if (preg_match($editorSelector, trim($selector)) === 1) {
                $leftovers[] = trim($selector);
            }
        }
    }
    T::same([], $leftovers, 'admin.css enthält keine Regeln der Editor-Oberfläche mehr (sonst fehlen sie im Mitgliederbereich)');
});

T::run('AJS-11: Zeilen der Linkbeziehung mindestens 24 px', static function () use ($read): void {
    $css = $read('assets/css/editor-ui.css');
    T::check(preg_match('/\.cms-link-props__check \{[^}]*min-height: 24px;[^}]*margin: 0;/', $css) === 1, '.cms-link-props__check: min-height 24px, kein Außenabstand (Abstand der Kästchen ≥ 24 px)');
});

T::run('AJS-03: Client und Server erkennen sponsored-Links im HTML gleich', static function () use ($read): void {
    preg_match('#/(<a\\\\b\[\^>\]\*\\\\brel[^/]+)/i#', $read('assets/js/post-editor/sponsored.js'), $client);
    preg_match("#preg_match\\('/(<a\\\\b.*?)/i', \\\$value\\)#", $read('core/Services/PostPublishChecklistService.php'), $server);
    T::check(($client[1] ?? '') !== '', 'sponsored.js prüft HTML in Textfeldern (HTML-Block)');
    T::same(str_replace("\\'", "'", $server[1] ?? 'server'), $client[1] ?? 'client', 'dieselbe Regel wie PostPublishChecklistService::valueHasSponsoredLink()');
    T::check(str_contains($read('assets/js/post-editor/sponsored.js'), "holder.addEventListener('input', scheduleLinkHint)"), 'Eingaben im HTML-Block aktualisieren den Hinweis');
});

T::run('AJS-10: Debug-Schalter nur mit CMS_DEBUG', static function () use ($read): void {
    foreach (['admin/partials/header.php', 'member/partials/header.php'] as $file) {
        T::check(str_contains($read($file), "<?= defined('CMS_DEBUG') && CMS_DEBUG ? ' data-cms-debug=\"1\"' : '' ?>"), $file . ': data-cms-debug am <body> nur bei CMS_DEBUG');
    }
    foreach (['assets/js/editor-init.js', 'assets/js/admin-content-editor.js'] as $file) {
        $source = $read($file);
        preg_match_all('/console\.(?:log|info|debug)\(/', $source, $calls);
        T::check(str_contains($source, "hasAttribute('data-cms-debug')"), $file . ' fragt den Debug-Schalter ab');
        T::check(count($calls[0]) <= 2, $file . ': Status-Meldungen nur an den Stellen hinter dem Schalter (' . count($calls[0]) . ')');
    }
});

T::run('AJS-01: Zeitleiste und Vorfallsanzeige melden eine Normalisierung an', static function () use ($read): void {
    foreach (['timeline' => 'timeline-block.js', 'incidents' => 'incident-block.js'] as $name => $file) {
        $source = $read('assets/js/editor-blocks/' . $file);
        T::check(preg_match("/CMS_EDITORJS_BLOCKS\\.push\\(\\{ name: '" . $name . "'.*?normalize: normalize \\}\\);/", $source) === 1, $file . ': normalize in der Registrierung');
        T::check(str_contains($source, 'createHTMLDocument') && !str_contains($source, "var probe = document.createElement('div');"), $file . ': HTML-Prüfung im inerten Dokument');
    }
    T::check(str_contains($read('assets/js/editor-init.js'), 'function normalizeRegistryBlockData('), 'editor-init.js wendet die Normalisierung beim Laden und Einfügen an');
});

T::run('AJS-12: Fehlermeldungen im Taxonomie-Panel als Text', static function () use ($read): void {
    $source = $read('assets/js/admin.js');
    T::check(!str_contains($source, "formError.innerHTML"), 'admin.js setzt formError nicht per innerHTML');
    T::check(str_contains($source, 'function setErrorLines('), 'Zeilen über Textknoten und <br>');
});

T::run('PERF-15: minifizierte Fassungen der Admin-Assets', static function () use ($read): void {
    $sources = AdminAssetMinifier::sources(ASSETS_PATH);
    T::check(count($sources) >= 60, 'Quellen gefunden (' . count($sources) . ')');
    foreach (['css/admin.css', 'css/editor-ui.css', 'js/editor-init.js', 'js/admin-content-editor.js', 'js/editor-link-properties.js', 'js/editor-blocks/timeline-block.js'] as $expected) {
        T::check(in_array($expected, $sources, true), $expected . ' wird minifiziert');
    }
    $saved = 0;
    $total = 0;
    foreach ($sources as $relative) {
        $source = (string) file_get_contents(ASSETS_PATH . $relative);
        $minFile = ASSETS_PATH . AdminAssetMinifier::minPath($relative);
        $current = is_file($minFile) ? (string) file_get_contents($minFile) : '';
        // Gleich der neu erzeugten Fassung: Quelle und .min sind auf demselben Stand (sonst --write-min vergessen).
        T::same(AdminAssetMinifier::build($relative, $source), $current, AdminAssetMinifier::minPath($relative) . ' passt zur Quelle');
        T::check(AdminAssetMinifier::isFresh(ASSETS_PATH . $relative, $minFile), $relative . ': Prüfsumme in der ersten Zeile');
        $saved += strlen($source) - strlen($current);
        $total += strlen($source);
    }
    T::check($total > 0 && $saved / $total > 0.25, sprintf('mindestens 25 %% kleiner (%.0f %%)', $total > 0 ? 100 * $saved / $total : 0));
    T::check(!in_array('js/post-editor/editor.js', $sources, true) && AdminAssetMinifier::covers('js/admin.js') && !AdminAssetMinifier::covers('js/admin.min.js'), 'ES-Module und .min-Dateien selbst sind ausgenommen');

    // Release-Paket: build-release.php packt den Stand aus `git archive`; die .min-Dateien müssen versioniert sein.
    $root = dirname(ABSPATH);
    exec('git -C ' . escapeshellarg($root) . ' ls-files -- CMS/assets 2>/dev/null', $tracked, $code);
    if ($code === 0 && $tracked !== []) {
        $tracked = array_flip($tracked);
        $missing = array_values(array_filter($sources, static fn (string $relative): bool => !isset($tracked['CMS/assets/' . AdminAssetMinifier::minPath($relative)])));
        T::same([], $missing, 'jede .min-Datei ist versioniert (git archive nimmt sie ins Release-Paket)');
    } else {
        T::info('kein Git-Stand – Versionierung der .min-Dateien nicht geprüft');
    }
});

T::run('PERF-15: cms_asset_url() liefert die passende .min-Fassung', static function () use ($read): void {
    $tmp = sys_get_temp_dir() . '/cms-admin-js-' . bin2hex(random_bytes(4)) . '/';
    mkdir($tmp . 'css', 0777, true);
    mkdir($tmp . 'js', 0777, true);
    try {
        $source = ".a {\n    color: red;\n}\n";
        file_put_contents($tmp . 'css/admin-probe.css', $source);
        T::same('css/admin-probe.css', AdminAssetMinifier::resolve('css/admin-probe.css', $tmp), 'ohne .min: Quelle');
        file_put_contents($tmp . 'css/admin-probe.min.css', AdminAssetMinifier::build('css/admin-probe.css', $source));
        touch($tmp . 'css/admin-probe.css', time() - 60);
        touch($tmp . 'css/admin-probe.min.css', time());
        T::same('css/admin-probe.min.css', AdminAssetMinifier::resolve('css/admin-probe.css', $tmp), '.min neuer als die Quelle: .min');
        touch($tmp . 'css/admin-probe.min.css', time() - 120);
        T::same('css/admin-probe.min.css', AdminAssetMinifier::resolve('css/admin-probe.css', $tmp), '.min älter, aber Prüfsumme passt (Checkout-Reihenfolge): .min');
        file_put_contents($tmp . 'css/admin-probe.css', $source . ".b { color: blue; }\n");
        touch($tmp . 'css/admin-probe.css', time());
        T::same('css/admin-probe.css', AdminAssetMinifier::resolve('css/admin-probe.css', $tmp), 'Quelle auf dem Server geändert: Quelle statt veralteter .min');
        file_put_contents($tmp . 'css/other.css', $source);
        file_put_contents($tmp . 'css/other.min.css', 'x');
        T::same('css/other.css', AdminAssetMinifier::resolve('css/other.css', $tmp), 'Dateien außerhalb der Liste bleiben unberührt');
    } finally {
        exec('rm -rf ' . escapeshellarg($tmp));
    }

    $function = $read('includes/functions/options-runtime.php');
    T::check(preg_match('/function cms_asset_url\(.*?AdminAssetMinifier::resolve\(/s', $function) === 1, 'cms_asset_url() fragt AdminAssetMinifier::resolve()');
    T::check(str_contains($read('assets/js/editor-blocks/download-block.js'), 'download-block(?:\\.min)?\\.js'), 'download-block.js findet sein Skript-Tag auch als .min');
});

T::run('PERF-15: Minifizierer – Grenzfälle', static function (): void {
    $js = "var a = b\n(c)\nvar r = /\\/\\/[a-z]*/g; // Kommentar\nvar t = `x \${ {a: 1}.a } // kein Kommentar`;\nreturn\nx\na = b + +c - -d\n";
    $min = AdminAssetMinifier::minifyJs($js);
    T::check(str_contains($min, "b\n(c)"), 'Zeilenumbruch vor ( bleibt (ASI)', $min);
    T::check(str_contains($min, '/\\/\\/[a-z]*/g'), 'regulärer Ausdruck mit // bleibt', $min);
    T::check(str_contains($min, '`x ${{a:1}.a} // kein Kommentar`'), 'Text im Template-Literal bleibt (auch „//“), der Ausdruck in ${…} wird wie Code behandelt', $min);
    T::check(str_contains($min, "return\nx"), 'return und Ausdruck in getrennten Zeilen bleiben getrennt', $min);
    T::check(str_contains($min, 'b+ +c- -d'), 'kein ++ / -- aus + + und - -', $min);
    T::check(!str_contains($min, 'Kommentar;') && !str_contains($min, '// Kommentar'), 'Zeilenkommentar entfernt', $min);

    $css = "/* x */\n.a , .b > .c :hover {\n  color : red ;\n  background: url( 'a b.png' ) ;\n  width: calc(1px + 2px);\n}\n@media (max-width: 10px) {\n  .d { margin: 0 }\n}\n";
    $min = AdminAssetMinifier::minifyCss($css);
    T::same(".a,.b > .c :hover{color :red;background:url( 'a b.png' );width:calc(1px + 2px)}@media (max-width:10px){.d{margin:0}}", $min, 'CSS: Leerraum um { } ; , entfernt, Nachfahren-Kombinator und calc() bleiben');
});

T::finish();
