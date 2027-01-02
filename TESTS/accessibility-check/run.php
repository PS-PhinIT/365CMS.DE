<?php
/**
 * Prüfer für Barrierefreiheit, Kern (4.5.4, V50-13, T454-20 bis T454-29).
 *
 * Teil 1 ohne Datenbank: die 13 Regeln mit Treffer und Gegenbeispiel, Fingerabdruck, Blöcke aus Plugins, Grenzen.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Durchgang, Sprachfassungen, Ausblenden, Rechte, Hooks, SEO-Auswertung.
 * Teil 3 (ebenso): Karte im Editor und Bericht über HTTP ohne JavaScript, dann `browser.cjs` mit Playwright bei 390 und 1280 Pixeln
 * (`NODE_PATH`; axe über `CMS_TEST_AXE`, Bilder nach `CMS_TEST_SHOTS`).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/accessibility-check/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://www.example.test');
define('SITE_URL_PATH', '/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
T::$verbose = in_array('-v', $argv ?? [], true);

spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Accessibility\AccessibilityChecker;
use CMS\Services\Accessibility\AccessibilityRules;
use CMS\Services\Accessibility\CheckResult;
use CMS\Services\EditorJs\EditorJsBlockRegistry;

/** @param list<array<string, mixed>> $blocks */
$json = static fn (array $blocks): string => (string) json_encode(['blocks' => $blocks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$block = static fn (string $type, array $data, string $id = ''): array => ($id !== '' ? ['id' => $id] : []) + ['type' => $type, 'data' => $data];
$text = static fn (string $html): array => $block('paragraph', ['text' => $html]);
$head = static fn (string $html, int $level): array => $block('header', ['text' => $html, 'level' => $level]);
$picture = static fn (string $url, string $caption = '', string $alt = ''): array => $block('image', ['file' => ['url' => $url], 'caption' => $caption] + ($alt !== '' ? ['alt' => $alt] : []));
$check = static fn (string $content, int $level = 1): CheckResult => (new AccessibilityChecker())->check($content, 'de', 'content', $level);
$rules = static fn (CheckResult $result): array => array_map(static fn ($finding): string => $finding->rule, $result->findings);
$of = static fn (array $blocks, int $level = 1): array => $rules($check($json($blocks), $level));
$raw = static fn (string $html): array => $of([$block('raw', ['html' => $html])], 0);

$executed = 0;
EditorJsBlockRegistry::register('wetterPlugin', 'Wetter', 'js/wetter.js', static fn (array $data): array => $data, static function () use (&$executed): string {
    $executed++;

    return '<h4>Wetter</h4><img src="/uploads/w.png">';
});

T::run('T454-20 Jede Regel mit Treffer und Gegenbeispiel', static function () use ($of, $raw, $text, $head, $picture, $block): void {
    $table = static fn (bool $headings): array => $block('table', ['withHeadings' => $headings, 'content' => [['Ort', 'Preis'], ['Bonn', '5 €']]]);
    $video = static fn (string $caption): array => $block('embed', ['service' => 'youtube', 'source' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'embed' => 'https://www.youtube.com/embed/dQw4w9WgXcQ', 'caption' => $caption]);
    $long = 'https://www.example.org/ein/sehr/langer/pfad/zur/seite';
    $anchor = static fn (string $value, string $name): array => ['type' => 'paragraph', 'data' => ['text' => $name], 'tunes' => ['anchor' => $value]];
    $cases = [
        'image-alt-missing' => [
            [$of([$picture('/uploads/sofa.jpg')]), 'Bild ohne Unterschrift'],
            [$of([$block('imageGallery', ['images' => [['file' => ['url' => '/uploads/a.jpg'], 'caption' => ''], ['file' => ['url' => '/uploads/b.jpg'], 'caption' => 'Ein Sofa']]])]), 'eines von zwei Galeriebildern'],
            [$of([$block('mediaText', ['file' => ['url' => '/uploads/sofa.jpg'], 'alt' => '', 'text' => 'Text'])]), 'Bild + Text'],
            [$of([$block('carousel', [['url' => '/uploads/a.jpg', 'caption' => 'Ein Sofa']])]), 'Karussell: die Unterschrift ersetzt den Alternativtext nicht'],
            [$raw('<p><img src="/uploads/a.jpg" alt=""></p>'), 'HTML-Block'],
        ],
        'image-alt-filename' => [
            [$of([$picture('/uploads/sofa.jpg', '', 'IMG_2041.jpg')]), 'Dateiname als Alternativtext'],
            [$of([$block('mediaText', ['file' => ['url' => '/uploads/IMG_2041.jpg'], 'alt' => 'IMG_2041', 'text' => 'Text'])]), 'Alternativtext gleicht dem Dateinamen der Kamera'],
        ],
        'image-link-alt' => [[$raw('<a href="/sofa"><img src="/uploads/sofa.jpg"></a>'), 'Link nur aus Bild']],
        'link-empty' => [[$of([$text('Text <a href="/a"> </a> Ende')]), 'Leerzeichen'], [$raw('<a href="/a">&nbsp;<br></a>'), 'geschütztes Leerzeichen']],
        'link-generic' => [[$of([$text('Preise findest du <a href="/preise">hier</a>.')]), 'hier'], [$of([$text('<a href="/preise">Mehr …</a>')]), 'Mehr …'], [$of([$text('<a href="/prices">» <b>Read</b> more</a>')]), 'englisch, mit Formatierung']],
        'link-raw-url' => [[$of([$text('<a href="' . $long . '">' . $long . '</a>')]), 'lange Adresse']],
        'heading-skip' => [[$of([$head('Start', 2), $head('Zu tief', 4)]), 'H2, H4'], [$of([$head('Zu tief', 3)]), 'erste Überschrift unter dem Titel']],
        'heading-h1' => [[$of([$head('Noch ein Titel', 1)]), 'H1 im Inhalt']],
        'heading-empty' => [[$raw('<h2>&nbsp;</h2><p>Text</p>'), 'H2 ohne Text']],
        'table-no-header' => [[$of([$table(false)]), 'Tabellenblock'], [$raw('<table><tr><td>a</td></tr></table>'), 'HTML-Block']],
        'embed-no-caption' => [[$of([$video('')]), 'Video ohne Unterschrift'], [$raw('<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>'), 'HTML-Block'], [$of([$block('embed', ['service' => 'x', 'source' => 'https://unbekannt.example/v/1', 'embed' => ''])]), 'anderer Anbieter']],
        'duplicate-id' => [[$of([$anchor('preise', 'Eins'), $anchor('preise', 'Zwei'), $anchor('preise', 'Drei')]), 'Sprungmarke dreimal, ein Fund']],
        'details-summary' => [[$of([$block('accordion', ['title' => '', 'settings' => ['blockCount' => 1]]), $text('Inhalt')]), 'Akkordeon ohne Titel'], [$of([$block('accordion', ['settings' => ['blockCount' => 1]]), $text('Inhalt')]), 'Akkordeon mit vorgegebenem Titel']],
    ];
    T::same(array_keys(AccessibilityRules::SEVERITIES), array_keys($cases), 'alle 13 Regeln haben einen Fall');
    foreach ($cases as $rule => $hits) {
        foreach ($hits as [$found, $label]) {
            T::same([$rule], $found, $rule . ': ' . $label);
        }
    }
    $clean = [
        'Bild mit Unterschrift' => $of([$picture('/uploads/sofa.jpg', 'Graues Sofa')]),
        'Bild mit Alternativtext' => $of([$picture('/uploads/sofa.jpg', '', 'Graues Sofa')]),
        'Bild mit Dateiname als Unterschrift und eigenem Alternativtext' => $of([$picture('/uploads/sofa.jpg', 'sofa.jpg', 'Graues Sofa')]),
        'Karussell mit Alternativtext' => $of([$block('carousel', [['url' => '/uploads/a.jpg', 'caption' => '', 'alt' => 'Graues Sofa']])]),
        'Zeichnung' => $of([$block('drawingTool', ['canvasImages' => [['src' => '/uploads/z.png']]])]),
        'verlinktes Bild mit Alternativtext' => $raw('<a href="/sofa"><img src="/uploads/sofa.jpg" alt="Zum Sofa"></a>'),
        'Bild ohne Alternativtext neben dem Linktext' => $raw('<a href="/sofa"><img src="/uploads/sofa.jpg"> Unser Sofa</a>'),
        'Link mit Text' => $of([$text('Zu den <a href="/preise">Preisen</a>, mehr dazu <a href="/p">hier im Glossar</a>')]),
        'kurze Adresse' => $of([$text('<a href="https://example.org">https://example.org</a>')]),
        'Überschriften der Reihe nach' => $of([$head('A', 2), $head('B', 3), $head('C', 4), $head('D', 2)]),
        'unbekannte Ebene darüber' => $of([$head('A', 4)], 0),
        'Ebenen, die der Renderer vorgibt' => $of([$block('mediaText', ['file' => ['url' => '/uploads/sofa.jpg'], 'alt' => 'Graues Sofa', 'heading' => 'Kopf', 'text' => 'Text']), $block('prosCons', ['title' => 'Urteil', 'pros' => ['gut'], 'cons' => ['teuer']]), $head('B', 2)]),
        'Tabelle mit Kopfzeile' => $of([$table(true)]),
        'Video mit Unterschrift' => $of([$video('Aufbau des Sofas')]),
        'Einbettung mit Titel im HTML-Block' => $raw('<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" title="Aufbau des Sofas"></iframe>'),
        'anderer Anbieter mit Unterschrift' => $of([$block('embed', ['service' => 'x', 'source' => 'https://unbekannt.example/v/1', 'embed' => '', 'caption' => 'Der Aufbau'])]),
        'verschiedene Sprungmarken' => $of([$anchor('a', 'Eins'), $anchor('b', 'Zwei')]),
        'Akkordeon mit Titel' => $of([$block('accordion', ['title' => 'Lieferzeiten', 'settings' => ['blockCount' => 1]]), $text('Inhalt')]),
        'Akkordeon ohne Inhalt zeigt die Website nicht' => $of([$block('accordion', ['title' => ''])]),
        'Datei ohne Titel' => $of([$block('attaches', ['file' => ['url' => '/uploads/plan.pdf', 'name' => 'plan.pdf'], 'title' => ''])]),
        'Abstand, Trenner, Code' => $of([$block('spacer', ['height' => 40]), $block('delimiter', []), $block('code', ['code' => '<img src=x>'])]),
        'leerer Inhalt' => $of([]),
    ];
    foreach ($clean as $label => $found) {
        T::same([], $found, 'kein Fund: ' . $label);
    }
});

T::run('T454-21 Dateiname als Unterschrift', static function () use ($of, $picture, $block): void {
    T::same(['image-alt-filename'], $of([$picture('/uploads/2026/mein-sofa_01.jpg', 'mein sofa 01')]), 'nur diese Regel, nicht auch „ohne Alternativtext“');
    T::same(['image-alt-filename', 'image-alt-missing'], $of([$block('carousel', [['url' => '/uploads/a-1.jpg', 'caption' => 'a-1.jpg'], ['url' => '/uploads/b.jpg', 'caption' => '']])]), 'im Karussell je Bild');
    $mitAlt = static fn (string $datei, string $alt): array => $of([$block('mediaText', ['file' => ['url' => '/uploads/' . $datei], 'alt' => $alt, 'text' => 'Text'])]);
    T::same([[], [], []], [$mitAlt('logo.png', 'Logo'), $mitAlt('mein-sofa.jpg', 'Mein Sofa'), $mitAlt('sommerfest-2026.jpg', 'Sommerfest 2026')], 'eine Beschreibung ist kein Fehler, nur weil die Datei gleich heißt');
});

T::run('Eingebetteter Rahmen mit Unterschrift im HTML-Block', static function () use ($raw): void {
    $rahmen = '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>';
    T::same([[], ['embed-no-caption']], [$raw("<figure>{$rahmen}<figcaption>Aufbau in zwei Minuten</figcaption></figure>"), $raw("<figure>{$rahmen}</figure>")], 'die Unterschrift der umgebenden Abbildung zählt');
});

T::run('T454-29 Zeit wächst nur mit der Zahl der Bilder', static function () use ($check, $json, $block): void {
    $galerie = static fn (int $zahl): string => $json([$block('imageGallery', ['images' => array_map(static fn (int $i): array => ['url' => "/uploads/foto-{$i}.jpg", 'caption' => ''], range(1, $zahl))])]);
    $dauer = static function (string $inhalt) use ($check): float {
        $start = hrtime(true);
        $check($inhalt);

        return (hrtime(true) - $start) / 1e9;
    };
    $dauer($galerie(10));
    $zeit = $dauer($galerie(3000));
    T::check($zeit < 1.5, 'Galerie mit 3.000 Bildern ohne Unterschrift', round($zeit, 2) . ' s');
});

T::run('T454-22 Aufklappblock ohne Beschriftung', static function () use ($of, $check, $json, $block): void {
    T::same(['details-summary'], $of([$block('details', ['summary' => '', 'content' => 'Text'])]), 'Fund, obwohl die Ausgabe „Details“ zeigt');
    T::same([], $of([$block('details', ['summary' => 'Lieferzeiten', 'content' => 'Text'])]), 'mit Beschriftung keiner');
    T::same('Text', $check($json([$block('details', ['summary' => '', 'content' => 'Text'])]))->findings[0]->excerpt, 'der Auszug nennt den Inhalt');
});

T::run('T454-23 HTML, WordPress und defekte Blöcke wie auf der Website', static function () use ($check, $rules, $json, $block, $text): void {
    $html = '<h2>Kapitel</h2><p>Text <a href="/a">hier</a></p><h4>Tief</h4><table><tr><td>a</td></tr></table><figure><img src="/uploads/a.jpg"></figure>';
    $found = $rules($check($html));
    sort($found);
    T::same(['heading-skip', 'image-alt-missing', 'link-generic', 'table-no-header'], $found, 'HTML-Inhalt');
    T::same([], $rules($check('Nur Text mit 3 < 4 und & Zeichen')), 'einfacher Text');
    $wordpress = "<!-- wp:heading {\"level\":2} -->\n<h2>Kapitel</h2>\n<!-- /wp:heading -->\n<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"/uploads/b.jpg\" alt=\"\"/></figure>\n<!-- /wp:image -->\n<!-- wp:heading {\"level\":4} -->\n<h4>Tief</h4>\n<!-- /wp:heading -->";
    T::same(['image-alt-missing', 'heading-skip'], $rules($check($wordpress)), 'übernommener WordPress-Inhalt');
    T::same(['image-alt-missing'], $rules($check('<!-- wp:image --><figure class="wp-block-image"><img src="/uploads/b.jpg" alt="Sofa"/></figure><!-- /wp:image --><!-- wp:image --><figure class="wp-block-image"><img src="/uploads/c.jpg"/></figure><!-- /wp:image -->')), 'nur das zweite Bild');
    $broken = (string) json_encode(['blocks' => [['type' => 'paragraph'], ['data' => 'x'], null, 'Text', ['name' => ' image ', 'data' => ['url' => '/uploads/c.jpg']], ['type' => 'table', 'data' => ['content' => 'kaputt']], $text('<a href="/a">hier</a>')]]);
    T::same(['image-alt-missing', 'link-generic'], $rules($check($broken)), 'defekte Blöcke halten die Prüfung nicht auf');
    T::same([], $rules($check('{"blocks":[{"type":"image","data":{')), 'abgeschnittenes JSON zeigt die Website als Text');
    T::same([], $rules($check('{"blocks":"x"}')), 'blocks ist keine Liste');
    // Was die Website entfernt, ist kein Fund.
    T::same([], $rules($check($json([$block('raw', ['html' => '<button></button><script>document.write("<img src=x>")</script><a href="javascript:x"></a>'])]))), 'Entferntes zählt nicht');
});

T::run('T454-24 Blöcke aus Plugins', static function () use ($check, $json, $block, $head, $rules, &$executed): void {
    $plugin = $block('wetterPlugin', ['ort' => 'Bonn']);
    $result = $check($json([
        $head('Eins', 2), $plugin, $head('Danach', 4),
        $block('columns', ['cols' => [['blocks' => [$plugin]], ['blocks' => [$block('image', ['file' => ['url' => '/uploads/c.jpg']])]]]]),
        $block('accordion', ['title' => 'Klappe', 'settings' => ['blockCount' => 1]]), $plugin,
        $block('accordion', ['title' => 'Eigener Inhalt', 'content' => ['blocks' => [$plugin]]]),
    ]));
    T::same(0, $executed, 'nicht ausgeführt');
    T::same(['wetterPlugin' => 4], $result->unchecked, 'einzeln, in Spalte, unter und in einem Akkordeon gezählt');
    T::same(4, $result->uncheckedBlocks(), 'Anzahl');
    T::same(['image-alt-missing'], $rules($result), 'der Rest ist geprüft; nach dem Block ist die Ebene der Überschrift unbekannt');
    T::same(3, $result->findings[0]->blockIndex, 'Fund in der Spalte nennt den Block der obersten Ebene');
    EditorJsBlockRegistry::register('reusableBlock', 'Vorlage', '', static fn (array $data): array => $data, static fn (): string => '<img src="/uploads/x.png">');
    T::same([0, []], [($template = $check($json([$block('reusableBlock', ['block_id' => 7])])))->uncheckedBlocks(), $rules($template)], 'Vorlagen sind eigene Inhalte und zählen hier nicht');
});

T::run('T454-26 Fingerabdruck', static function () use ($check, $json, $picture, $text, $block): void {
    $prints = static fn (array $blocks, string $locale = 'de', string $field = 'content'): array => array_map(static fn ($finding): string => $finding->fingerprint, (new AccessibilityChecker())->check($json($blocks), $locale, $field)->findings);
    $one = $picture('/uploads/a.jpg');
    $two = $picture('/uploads/b.jpg');
    [$first] = $prints([$one]);
    T::same([$first], $prints([$text('Neu davor'), $text('Noch einer'), $one]), 'verschobener Block behält ihn');
    T::same([$first], $prints([$block('columns', ['cols' => [['blocks' => [$one]]]])]), 'auch in einer Spalte');
    T::check($prints([$two]) !== [$first], 'anderes Bild, anderer Fingerabdruck');
    T::check($prints([$one], 'en') !== [$first] && $prints([$one], 'de', 'custom_fields') !== [$first], 'Sprache und Feld gehören dazu');
    $same = $prints([$one, $two, $one]);
    T::check($same[0] === $first && count(array_unique($same)) === 3, 'gleiche Funde sind nummeriert');
    T::same(40, strlen($first), 'passt in die Spalte');
    T::same(['a' => 1], ['a' => $check($json([$text('x'), ['id' => 'block-00001'] + $one]))->findings[0]->blockIndex], 'Blocknummer ab 0');
    T::same('block-00001', $check($json([$text('x'), ['id' => 'block-00001'] + $one]))->findings[0]->blockId, 'Kennung des Blocks');
});

T::run('T454-29 Grenzen', static function () use ($check, $json, $picture, $text, $block, $head): void {
    $large = $check($json([$text(str_repeat('a', AccessibilityChecker::MAX_BYTES))]));
    T::same([[], 1, true], [$large->findings, $large->uncheckedBlocks(), $large->truncated], 'über 2 MB: nicht geprüft und so gemeldet');
    $start = microtime(true);
    $many = $check($json(array_fill(0, 1200, $picture('/uploads/a.jpg'))));
    T::same([200, 200, true], [count($many->findings), $many->uncheckedBlocks(), $many->truncated], 'höchstens 1.000 Blöcke und 200 Funde');
    T::check(microtime(true) - $start < AccessibilityChecker::MAX_SECONDS + 1, 'in der Zeitgrenze', sprintf('%.2f s', microtime(true) - $start));
    T::same(1000, $check($json(array_fill(0, 1000, $text('Text'))))->truncated ? 0 : 1000, '1.000 Blöcke gehen ganz durch');
    $nested = $text('innen');
    for ($i = 0; $i < 40; $i++) {
        $nested = $block('columns', ['cols' => [['blocks' => [$nested]]]]);
    }
    T::check($check($json([$nested]))->truncated, 'zu tiefe Verschachtelung bricht ab');
    $start = microtime(true);
    $deep = $check($json([$block('raw', ['html' => str_repeat('<div>', 20000) . '<img src="/uploads/a.jpg">'])]));
    T::check(microtime(true) - $start < 2.0, 'tiefes HTML ist schnell abgehandelt', sprintf('%.2f s', microtime(true) - $start));
    T::check(mb_strlen($check($json([$head(str_repeat('ä', 400), 1)]))->findings[0]->excerpt) <= 190, 'Auszug passt in die Spalte');
});

T::run('S452-07 Der Prüfer ruft keine Adresse ab', static function () use ($check, $json, $picture, $text, $block): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    stream_set_blocking($server, false);
    $ziel = 'http://' . stream_socket_get_name($server, false);
    $check($json([
        $text('<a href="' . $ziel . '/a">hier</a>'), $picture($ziel . '/b.jpg'), $block('carousel', [['url' => $ziel . '/c.jpg', 'caption' => '']]),
        $block('embed', ['service' => 'youtube', 'source' => $ziel . '/d', 'embed' => $ziel . '/e', 'caption' => '']),
        $block('raw', ['html' => '<img src="' . $ziel . '/f.jpg"><iframe src="' . $ziel . '/g"></iframe><video src="' . $ziel . '/h.mp4"></video>']),
    ]));
    $check('<p><a href="' . $ziel . '/i"><img src="' . $ziel . '/j.jpg"></a></p>');
    $lesen = [$server];
    $keine = null;
    T::same(0, stream_select($lesen, $keine, $keine, 0, 200000), 'keine Verbindung zu Bild, Link, Einbettung oder Video');
    fclose($server);
});

T::run('Bilder für die SEO-Auswertung', static function () use ($json, $picture, $text, $block): void {
    $images = static fn (string $content): array => array_values((new AccessibilityChecker())->images($content));
    T::same([3, 2], $images($json([$text('Text'), $picture('/uploads/a.jpg'), $picture('/uploads/b.jpg', 'Ein Sofa'), $block('raw', ['html' => '<img src="/uploads/c.jpg">'])])), 'Blöcke');
    T::same([2, 1], $images('<p><img src="/uploads/a.jpg" alt="Sofa"><img src="/uploads/b.jpg"></p>'), 'HTML');
    T::same([2, 1], $images('<h2>Sofas</h2><p>Text <img src="/uploads/a.jpg" alt="Sofa"></p><p><img src="/uploads/b.jpg"></p>'), 'HTML mit anderem Inhalt daneben');
    T::same([1, 0], $images($json([$block('raw', ['html' => '<a href="/a"><img src="/uploads/b.jpg"> Unser Sofa</a>'])])), 'Bild neben Linktext fehlt kein Text');
    T::same([0, 0], $images($json([$text('Nur Text')])), 'ohne Bild');
    T::same([0, 0], $images(''), 'leer');
});

T::run('Texte und Gründe', static function (): void {
    foreach (['de', 'en'] as $locale) {
        $yaml = (string) file_get_contents(ABSPATH . 'lang/' . $locale . '.yaml');
        $missing = array_filter(
            ['notice', ...array_map(static fn (string $rule): string => 'rule.' . $rule, array_keys(AccessibilityRules::SEVERITIES)), ...array_map(static fn (string $rule): string => 'help.' . $rule, array_keys(AccessibilityRules::SEVERITIES)), ...array_map(static fn (string $reason): string => 'reason.' . $reason, AccessibilityRules::IGNORE_REASONS)],
            static fn (string $key): bool => substr_count($yaml, '  "accessibility.' . $key . '": "') !== 1
        );
        T::same([], array_values($missing), 'alle Texte einmal in ' . $locale . '.yaml');
    }
    T::check(str_contains((string) file_get_contents(ABSPATH . 'lang/de.yaml'), 'Das ist eine Prüfhilfe für Inhalte. Sie findet nur einen Teil möglicher Barrieren und ist kein Nachweis, dass deine Website gesetzliche Vorgaben erfüllt.'), 'fester Hinweis wörtlich');
    T::same([['decorative', 'solved', 'false_alarm'], ['solved', 'false_alarm'], AccessibilityRules::IGNORE_REASONS], [array_keys(AccessibilityRules::ignoreReasons(AccessibilityRules::IMAGE_ALT_MISSING)), array_keys(AccessibilityRules::ignoreReasons(AccessibilityRules::TABLE_NO_HEADER)), array_keys(AccessibilityRules::ignoreReasons())], '„Schmuckbild“ gibt es nur bei Bildern');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}
require __DIR__ . '/datenbank.php';
require __DIR__ . '/alternativtext.php';
require __DIR__ . '/oberflaeche.php';
T::finish();
