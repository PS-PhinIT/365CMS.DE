<?php
/**
 * Tests für die EditorJsBlockRegistry (Render-Kontext für Frontend und Editor-Vorschau) ohne Datenbank.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/editorjs-blocks/run.php [-v]
 */

declare(strict_types=1);

use CMS\Services\EditorJs\EditorJsBlockRegistry;

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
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

T::$verbose = in_array('-v', $argv ?? [], true);

EditorJsBlockRegistry::register(
    'probeBlock',
    'Probe',
    'js/editor-blocks/probe-block.js',
    static fn (array $data): array => ['ref' => (int) ($data['ref'] ?? 0)],
    static fn (array $data, array $tunes, array $context): string => $context['mode'] . ':' . $data['ref'] . ':' . count($tunes)
);

T::run('Render-Kontext', static function (): void {
    T::same('frontend:7:0', EditorJsBlockRegistry::render('probeBlock', ['ref' => 7]), 'ohne Kontext wird für das Frontend gerendert');
    T::same('preview:7:1', EditorJsBlockRegistry::render('probeBlock', ['ref' => 7], ['align' => 'left'], ['mode' => 'preview']), 'Editor-Vorschau erhält mode=preview');
    T::same('frontend:7:0', EditorJsBlockRegistry::render('probeBlock', ['ref' => 7], [], ['mode' => '<script>']), 'unbekannter Modus fällt auf frontend zurück');
    T::same('', EditorJsBlockRegistry::render('unknownBlock', ['ref' => 7], [], ['mode' => 'preview']), 'unbekannter Typ liefert kein HTML');
});

T::run('Ältere Render-Callbacks', static function (): void {
    EditorJsBlockRegistry::register('legacyBlock', 'Alt', '', static fn (array $data): array => $data, static fn (array $data): string => 'legacy');
    T::same('legacy', EditorJsBlockRegistry::render('legacyBlock', [], [], ['mode' => 'preview']), 'Callback mit nur einem Parameter funktioniert weiter');
    T::same(['js/editor-blocks/probe-block.js'], EditorJsBlockRegistry::scripts(), 'Blöcke ohne Skript erscheinen nicht in der Skriptliste');
});

T::run('Sanitizer vor der Vorschau', static function (): void {
    $clean = EditorJsBlockRegistry::sanitize('probeBlock', ['ref' => '12abc', 'html' => '<b>x</b>']);
    T::same(['ref' => 12], $clean, 'Sanitizer verwirft unbekannte Felder');
    T::same('preview:12:0', EditorJsBlockRegistry::render('probeBlock', $clean, [], ['mode' => 'preview']), 'bereinigte Daten werden gerendert');
    T::same([], EditorJsBlockRegistry::sanitize('unknownBlock', ['ref' => 1]), 'unbekannter Typ liefert leere Daten');
});

T::run('Download-Block: vier Templates und Bereinigung', static function (): void {
    $renderer = \CMS\Services\Downloads\DownloadRenderer::class;
    $settings = \CMS\Services\Downloads\DownloadSettings::class;

    T::same(['compact', 'card', 'featured', 'button'], $settings::TEMPLATES, 'vier Templates');
    foreach ($settings::TEMPLATES as $template) {
        T::check(is_file(ABSPATH . 'views/partials/download/' . $template . '.php'), 'Partial für „' . $template . '“ vorhanden');
        T::same($template, $renderer::sanitizeBlock(['downloadIds' => [3], 'template' => $template])['template'], 'Template „' . $template . '“ bleibt erhalten');
    }

    T::same([4, 9, 2], $renderer::sanitizeBlock(['downloadIds' => ['4', 9, 0, -1, 'x', 2, 9], 'template' => 'compact'])['downloadIds'], 'Kompakt: mehrere gültige IDs, ohne Dubletten');
    foreach (['card', 'featured', 'button'] as $template) {
        T::same([4], $renderer::sanitizeBlock(['downloadIds' => [4, 9], 'template' => $template])['downloadIds'], '„' . $template . '“: nur ein Download');
    }

    $clean = $renderer::sanitizeBlock([
        'downloadIds' => [7],
        'template' => 'button',
        'version' => '../1.0',
        'url' => 'https://example.org/x.zip',
        'options' => [
            'showSize' => '0',
            'showProperties' => ['plattform', 'Bad Key', 'plattform', '<b>', 7],
            'buttonLabel' => "<b>Jetzt</b>\nladen",
            'path' => '/etc/passwd',
        ],
    ]);
    T::same(['downloadIds', 'version', 'template', 'options'], array_keys($clean), 'nur Referenzen und Optionen, keine Pfade oder URLs');
    T::same('latest', $clean['version'], 'ungültige Version fällt auf latest zurück');
    T::same(false, $clean['options']['showSize'], 'Schalter werden zu bool');
    T::same(['plattform'], $clean['options']['showProperties'], 'nur gültige Eigenschaftsschlüssel, ohne Dubletten');
    T::check(!str_contains($clean['options']['buttonLabel'], '<') && !str_contains($clean['options']['buttonLabel'], "\n"), 'Button-Text ohne HTML und Zeilenumbruch');
    T::check(!array_key_exists('path', $clean['options']), 'unbekannte Optionen werden verworfen');
});

T::run('Download-Block: neue Eigenschaftsfelder', static function (): void {
    $settings = \CMS\Services\Downloads\DownloadSettings::class;
    $fields = [['key' => 'plattform', 'label' => 'Plattform', 'type' => 'select', 'options' => ['Windows', 'Linux']]];

    [$next, $key] = $settings::appendPropertyField($fields, 'Geprüft am', 'date');
    T::same('geprueft_am', $key, 'Schlüssel aus der Bezeichnung (Umlaute umschrieben)');
    T::same(['key' => 'geprueft_am', 'label' => 'Geprüft am', 'type' => 'date', 'options' => []], $next[1], 'Feld wird angehängt');
    T::same($next, $settings::normalizePropertyFields($next), 'Ergebnis besteht die Normalisierung der Einstellungen');

    [$same, $existing] = $settings::appendPropertyField($fields, 'plattform', 'text');
    T::same(['plattform', 1, 'select'], [$existing, count($same), $same[0]['type']], 'vorhandenes Feld wird wiederverwendet, nicht überschrieben');

    T::same('', $settings::appendPropertyField($fields, '123', 'text')[1], 'Bezeichnung ohne Buchstaben am Anfang wird abgelehnt');
    T::same('gr_masse', $settings::appendPropertyField($fields, 'Gr. & Maße!', 'text')[1], 'Sonderzeichen landen nicht im Schlüssel');
    T::same('', $settings::appendPropertyField($fields, '<script>', 'text')[1], 'reines Markup ergibt kein Feld');
    T::same('', $settings::appendPropertyField($fields, 'Auswahl', 'select')[1], 'Auswahlfelder nur über die Einstellungen');
    T::same('text', $settings::appendPropertyField($fields, 'Hinweis', 'bogus')[0][1]['type'], 'unbekannter Typ wird zu text');

    $full = [];
    for ($i = 0; $i < 50; $i++) {
        $full[] = ['key' => 'f' . $i, 'label' => 'F' . $i, 'type' => 'text', 'options' => []];
    }
    [$capped, $none] = $settings::appendPropertyField($full, 'Noch eins', 'text');
    T::same(['', 50], [$none, count($capped)], 'höchstens 50 Felder');
});

T::run('Zeitleiste: Bereinigung', static function (): void {
    $block = \CMS\Services\Timeline\TimelineBlock::class;

    $items = [];
    for ($i = 0; $i < 40; $i++) {
        $items[] = ['year' => (string) (1990 + $i), 'title' => 'Eintrag ' . $i];
    }
    $clean = $block::sanitize(['items' => $items, 'layout' => 'diagonal', 'accent' => 'pink', 'title' => '<b>Geschichte</b>']);
    T::same(25, count($clean['items']), 'höchstens 25 Einträge');
    T::same(['alternating', 'theme', 'Geschichte'], [$clean['layout'], $clean['accent'], $clean['title']], 'unbekanntes Layout/Farbe fallen zurück, Titel ohne HTML');
    T::same(['title', 'layout', 'accent', 'items'], array_keys($block::sanitize(['foo' => 'bar'])), 'nur bekannte Felder');
    foreach (['alternating', 'left', 'horizontal', 'compact', 'cards', 'story'] as $layout) {
        T::same($layout, $block::sanitize(['layout' => $layout])['layout'], 'Layout „' . $layout . '“ wird übernommen');
    }

    $item = $block::sanitize(['items' => [[
        'year' => ' 2019 ',
        'month' => '3',
        'label' => "Frühjahr\n<i>2019</i>",
        'title' => 'Müller & Co. <script>x</script>',
        'text' => '<b>fett</b> <img src=x onerror=alert(1)><a href="javascript:alert(1)">x</a><br>neu',
        'media' => ['type' => 'image', 'url' => '/uploads/2019/bild.jpg', 'alt' => '<b>Alt</b>', 'caption' => 'Foto'],
        'link' => 'javascript:alert(1)',
        'highlight' => '1',
        'outlook' => 'true',
        'evil' => 'x',
    ]]])['items'][0];
    T::same(['year', 'month', 'label', 'title', 'text', 'media', 'link', 'highlight', 'outlook'], array_keys($item), 'Eintrag: nur bekannte Felder');
    T::same(['2019', 3, 'Frühjahr 2019', 'Müller & Co. x'], [$item['year'], $item['month'], $item['label'], $item['title']], 'Jahr, Monat, Bezeichnung und Titel als reiner Text');
    T::check(!str_contains($item['text'], '<img') && !str_contains($item['text'], 'javascript:') && !str_contains($item['text'], 'onerror'), 'Text ohne Bild, Skript-URL und Event-Handler');
    T::check(str_contains($item['text'], '<b>fett</b>') && str_contains($item['text'], '<br'), 'Inline-Formatierung und Zeilenumbruch bleiben');
    T::same(['image', '/uploads/2019/bild.jpg', 'Alt', 'Foto'], array_values($item['media']), 'Bild mit Alternativtext');
    T::same(['', true, true], [$item['link'], $item['highlight'], $item['outlook']], 'Skript-Link verworfen, Meilenstein und Ausblick als bool');
    T::same(false, $block::sanitize(['items' => [['year' => '2030', 'outlook' => 'ja']]])['items'][0]['outlook'], 'unbekannter Wert für Ausblick gilt als aus');

    $odd = $block::sanitize(['items' => [
        ['year' => '20190', 'month' => 13, 'title' => 'A'],
        ['year' => '', 'month' => 5, 'title' => 'B'],
        ['year' => '1999', 'media' => ['type' => 'video', 'url' => '/uploads/clip.exe']],
        ['year' => '2001', 'media' => ['type' => 'video', 'url' => '/uploads/clip.mp4']],
        ['year' => '2002', 'media' => ['type' => 'image', 'url' => '/uploads/../config.php']],
        ['year' => '2003', 'media' => ['url' => 'https://example.org/a.png'], 'link' => '/ueber-uns'],
        ['title' => '', 'text' => '<br>&nbsp;'],
        'kein Array',
    ]])['items'];
    T::same(6, count($odd), 'leere Einträge und Nicht-Arrays werden verworfen');
    T::same(['', 0], [$odd[0]['year'], $odd[0]['month']], 'ungültiges Jahr und Monat werden geleert');
    T::same(0, $odd[1]['month'], 'Monat ohne Jahr entfällt');
    T::same(['', ''], [$odd[2]['media']['type'], $odd[2]['media']['url']], 'Video nur mit Videodatei');
    T::same('video', $odd[3]['media']['type'], 'MP4 als Video');
    T::same('', $odd[4]['media']['url'], 'Pfad mit .. wird verworfen');
    T::same(['image', '/ueber-uns'], [$odd[5]['media']['type'], $odd[5]['link']], 'Medium ohne Typ gilt als Bild, relativer Link bleibt');

    $long = $block::sanitize(['items' => [['year' => '2020', 'text' => '<b>' . str_repeat('ä', 7000) . '</b>']]])['items'][0]['text'];
    T::check(mb_strlen($long) <= 6000 && !str_contains($long, '<'), 'zu langer Text wird als reiner Text gekürzt');
});

T::run('Zeitleiste: Ausgabe', static function (): void {
    $block = \CMS\Services\Timeline\TimelineBlock::class;

    T::same('', $block::render(['items' => []]), 'ohne Einträge im Frontend keine Ausgabe');
    T::check(str_contains($block::render(['items' => []], [], ['mode' => 'preview']), 'cms-timeline-notice'), 'Vorschau zeigt einen Hinweis');
    T::check(!$block::assetsNeeded(), 'ohne gerenderte Zeitleiste keine Frontend-Assets');

    $html = $block::render([
        'title' => 'Unsere "Geschichte" & mehr',
        'layout' => 'horizontal',
        'accent' => 'green',
        'items' => [
            ['year' => '2019', 'month' => 3, 'title' => 'Gründung', 'text' => 'Start', 'highlight' => true, 'link' => 'https://example.org/x'],
            ['year' => '2021', 'label' => 'Sommer 2021', 'media' => ['type' => 'video', 'url' => '/uploads/clip.webm', 'alt' => 'Clip']],
            ['title' => 'Ohne Datum', 'media' => ['type' => 'image', 'url' => '/uploads/a.jpg', 'alt' => 'Team "A"']],
            ['year' => '2030', 'title' => 'Nächste Schritte', 'outlook' => true],
        ],
    ]);
    T::check($block::assetsNeeded(), 'gerenderte Zeitleiste fordert Frontend-Assets an');
    T::check(str_contains($html, 'cms-timeline--horizontal') && str_contains($html, 'cms-timeline--accent-green') && str_contains($html, 'data-cms-timeline="horizontal"'), 'Layout und Farbe als Klassen');
    T::check(!str_contains($html, 'style='), 'keine style-Attribute (CSP)');
    T::check(str_contains($html, 'Unsere &quot;Geschichte&quot; &amp; mehr') && str_contains($html, 'aria-labelledby="'), 'Überschrift escaped und als Name der Region');
    T::check(str_contains($html, '<time class="cms-timeline__date" datetime="2019-03">März 2019</time>'), 'Monat und Jahr mit maschinenlesbarem Datum');
    T::check(str_contains($html, 'datetime="2021">Sommer 2021</time>'), 'eigene Bezeichnung mit Jahr als datetime');
    T::same(4, substr_count($html, '<li class="cms-timeline__item'), 'vier Einträge');
    T::check(str_contains($html, 'cms-timeline__item--highlight') && str_contains($html, 'cms-timeline__badge'), 'Meilenstein hervorgehoben');
    T::check(str_contains($html, 'target="_blank" rel="noopener noreferrer"'), 'externer Link öffnet in neuem Tab');
    T::check(str_contains($html, '<video class="cms-timeline__video" controls preload="metadata" playsinline src="/uploads/clip.webm" aria-label="Clip">'), 'Video mit Bedienelementen');
    T::check(str_contains($html, 'alt="Team &quot;A&quot;" loading="lazy"'), 'Bild mit escaptem Alternativtext und Lazy Loading');
    T::check(str_contains($html, 'cms-timeline__item--start') && str_contains($html, 'cms-timeline__item--end'), 'abwechselnde Seiten');
    T::same('', $block::dateTimeAttribute(['year' => '', 'month' => 4]), 'ohne Jahr kein datetime');
    T::same('0800-12', $block::dateTimeAttribute(['year' => '800', 'month' => 12]), 'Jahr wird für datetime vierstellig');
    T::same('December 1999', $block::dateLabel(['year' => '1999', 'month' => 12], 'en'), 'englische Monatsnamen');

    // Ausblick: Jahr plus Zukunft
    T::check(str_contains($html, '<time class="cms-timeline__date" datetime="2030">2030+</time>'), 'Ausblick zeigt das Jahr als „2030+“');
    T::same(1, substr_count($html, 'cms-timeline__item--outlook'), 'nur der Ausblick-Eintrag trägt die Ausblick-Klasse');
    T::check(str_contains($html, '<span class="cms-timeline__badge cms-timeline__badge--outlook">Ausblick</span>'), 'Ausblick-Badge');
    T::same('März 2027+', $block::dateLabel(['year' => '2027', 'month' => 3, 'outlook' => true]), 'Ausblick mit Monat');
    T::same('Ab 2028', $block::dateLabel(['year' => '2028', 'label' => 'Ab 2028', 'outlook' => true]), 'eigene Bezeichnung ohne „+“');
    T::same('', $block::dateLabel(['year' => '', 'outlook' => true]), 'ohne Jahr kein einzelnes „+“');
    $both = $block::render(['items' => [['year' => '2031', 'title' => 'Ziel', 'highlight' => true, 'outlook' => true]]]);
    T::check(str_contains($both, 'cms-timeline__item--highlight') && str_contains($both, 'cms-timeline__item--outlook'), 'Meilenstein und Ausblick kombinierbar');
    T::check(str_contains($both, '<p class="cms-timeline__badges"><span class="cms-timeline__badge">Meilenstein</span><span class="cms-timeline__badge cms-timeline__badge--outlook">Ausblick</span></p>'), 'beide Kennzeichnungen in einer gemeinsamen Zeile');
    T::check(!str_contains($block::render(['items' => [['year' => '2020', 'title' => 'X']]]), 'cms-timeline__badges'), 'ohne Kennzeichnung keine leere Badge-Zeile');
    T::same('Dec 2031+', str_replace('December', 'Dec', $block::dateLabel(['year' => '2031', 'month' => 12, 'outlook' => true], 'en')), 'Ausblick auch englisch mit „+“');
});

T::run('Zeitleiste: Registrierung und Assets', static function (): void {
    \CMS\Services\FeatureHooks\TimelineHooks::register();
    T::check(EditorJsBlockRegistry::has('timeline'), 'Block „timeline“ ist registriert');
    T::same('Zeitleiste', EditorJsBlockRegistry::label('timeline'), 'Bezeichnung für Revisionen');
    T::check(in_array('js/editor-blocks/timeline-block.js', EditorJsBlockRegistry::scripts(), true), 'Tool-Skript wird im Editor geladen');
    foreach (['js/editor-blocks/timeline-block.js', 'js/timeline.js', 'css/timeline.css', 'css/timeline-editor.css'] as $asset) {
        T::check(is_file(ABSPATH . 'assets/' . $asset), 'Asset ' . $asset . ' vorhanden');
    }
    $tool = (string) file_get_contents(ABSPATH . 'assets/js/editor-blocks/timeline-block.js');
    foreach (['compact', 'cards', 'story'] as $layout) {
        T::check(str_contains($tool, "['" . $layout . "', "), 'Editor bietet die Darstellung „' . $layout . '“ an');
    }
    $css = (string) file_get_contents(ABSPATH . 'assets/css/timeline.css');
    foreach (['compact', 'cards', 'story'] as $layout) {
        T::check(str_contains($css, '.cms-timeline--' . $layout . ' '), 'timeline.css gestaltet „' . $layout . '“');
    }
    T::check(str_contains($tool, 'var MAX_ITEMS = 25;') && str_contains($tool, "name: 'timeline'") && str_contains($tool, 'media: true'), 'Editor-Tool: 25 Einträge, Name und Medienzugriff');
    $init = (string) file_get_contents(ABSPATH . 'assets/js/editor-init.js');
    T::check(str_contains($init, 'block.media === true') && str_contains($init, 'openImageLibrary'), 'editor-init.js reicht Upload und Mediathek an Blöcke mit media: true weiter');
    $hooks = (string) file_get_contents(ABSPATH . 'core/Services/FeatureHooks/Registry.php');
    T::check(str_contains($hooks, 'TimelineHooks::class'), 'Funktionsbereich ist in der Hook-Registry eingetragen');
});

T::run('Blockauswahl des Editors', static function (): void {
    // Die Auswahl im Beitrags-/Seiteneditor ist eine feste Liste; Core-Blöcke müssen dort eingetragen sein.
    $source = (string) file_get_contents(ABSPATH . 'assets/js/admin-content-editor.js');
    T::check(str_contains($source, "block: 'download'"), 'Download steht in der Blockauswahl');
    T::check(str_contains($source, "block: 'form'"), 'Formular steht in der Blockauswahl');
    T::check(str_contains($source, "block: 'timeline'"), 'Zeitleiste steht in der Blockauswahl');
});

T::finish();
