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

T::run('Vorfallsanzeige: Bereinigung', static function (): void {
    $block = \CMS\Services\Incident\IncidentBlock::class;

    $defaults = $block::sanitize(['foo' => 'bar', 'layout' => 'diagonal', 'order' => 'random', 'timezone' => 'Mars/Base']);
    T::same(['title', 'provider', 'layout', 'order', 'timezone', 'showFilter', 'items'], array_keys($defaults), 'nur bekannte Felder');
    T::same(['timeline', 'desc', 'Europe/Berlin', true], [$defaults['layout'], $defaults['order'], $defaults['timezone'], $defaults['showFilter']], 'unbekannte Werte fallen zurück, Filter standardmäßig an');
    T::same(false, $block::sanitize(['showFilter' => false])['showFilter'], 'Filter abschaltbar');
    foreach (['timeline', 'compact', 'cards'] as $layout) {
        T::same($layout, $block::sanitize(['layout' => $layout])['layout'], 'Layout „' . $layout . '“ wird übernommen');
    }

    $items = [];
    for ($i = 0; $i < 70; $i++) {
        $items[] = ['title' => 'Vorfall ' . $i];
    }
    T::same(50, count($block::sanitize(['items' => $items])['items']), 'höchstens 50 Vorfälle');

    $item = $block::sanitize(['items' => [[
        'title' => 'Exchange <script>x</script>Online',
        'start' => '2026-12-13T08:30:00',
        'end' => '2026-12-13 11:45',
        'status' => 'resolved',
        'type' => 'dataBreach',
        'severity' => 'critical',
        'environment' => 'onprem',
        'services' => "Exchange Online; Teams,\nTeams, <b>Outlook</b>",
        'regions' => 'EU',
        'reference' => 'EX123456',
        'impact' => '<b>fett</b><img src=x onerror=alert(1)><a href="javascript:alert(1)">x</a>',
        'causeVendor' => 'Konfiguration',
        'authority' => 'BSI',
        'causeAuthority' => '<i>Warnstufe 3</i>',
        'workaround' => 'Neustart',
        'cves' => 'cve-2026-12345, CVE-2026-12345 CVE-26-1 foo CVE-2025-1234567',
        'cvss' => '9,8',
        'cvssVector' => 'cvss:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H',
        'exploited' => '1',
        'fixedIn' => 'KB5034441',
        'links' => [['label' => 'Status', 'url' => 'https://status.example.org'], ['label' => 'X', 'url' => 'javascript:alert(1)'], ['url' => '//evil.example'], ['label' => 'Intern', 'url' => '/status']],
        'updates' => [['time' => '2026-12-13T09:10', 'status' => 'identified', 'text' => 'Ursache <b>gefunden</b><script>x</script>'], ['time' => 'gestern', 'status' => 'bogus', 'text' => ''], 'kein Array'],
        'evil' => 'x',
    ]]])['items'][0];
    T::same(['title', 'start', 'end', 'status', 'type', 'severity', 'environment', 'services', 'regions', 'reference', 'impact', 'causeVendor', 'authority', 'causeAuthority', 'workaround', 'cves', 'cvss', 'cvssVector', 'exploited', 'fixedIn', 'links', 'updates'], array_keys($item), 'Vorfall: nur bekannte Felder');
    T::same('Exchange xOnline', $item['title'], 'Name als reiner Text');
    T::same(['2026-12-13T08:30', '2026-12-13T11:45'], [$item['start'], $item['end']], 'Zeitpunkte normalisiert (Sekunden und Leerzeichen)');
    T::same(['resolved', 'dataBreach', 'critical', 'onprem'], [$item['status'], $item['type'], $item['severity'], $item['environment']], 'Status, Art, Schweregrad und Betrieb');
    T::same(['Exchange Online', 'Teams', 'Outlook'], $item['services'], 'Dienste aus Text, ohne Doppelte und ohne HTML');
    T::check(str_contains($item['impact'], '<b>fett</b>') && !str_contains($item['impact'], '<img') && !str_contains($item['impact'], 'javascript:'), 'Auswirkung: Inline-Formatierung ja, Bild und Skript-URL nein');
    T::same('<i>Warnstufe 3</i>', $item['causeAuthority'], 'Bewertung der Behörde mit Inline-Formatierung');
    T::same(['CVE-2026-12345', 'CVE-2025-1234567'], $item['cves'], 'nur gültige CVE-Kennungen, großgeschrieben, ohne Doppelte');
    T::same(['9.8', 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H', true, 'KB5034441'], [$item['cvss'], $item['cvssVector'], $item['exploited'], $item['fixedIn']], 'CVSS (Komma als Dezimalzeichen), Vektor, Ausnutzung, Patch');
    T::same([['label' => 'Status', 'url' => 'https://status.example.org'], ['label' => 'Intern', 'url' => '/status']], $item['links'], 'Links: Skript-URL und protokollrelative URL verworfen');
    T::same(1, count($item['updates']), 'Verlauf: leere Meldungen und Nicht-Arrays verworfen');
    T::check($item['updates'][0]['status'] === 'identified' && str_contains($item['updates'][0]['text'], '<b>gefunden</b>') && !str_contains($item['updates'][0]['text'], 'script'), 'Verlauf: Status und bereinigter Text');

    $odd = $block::sanitize(['items' => [
        ['title' => 'A', 'start' => '2026-02-30T10:00', 'end' => '2026-12-13T25:00', 'cvss' => '11', 'cvssVector' => 'AV:N"><script>'],
        ['title' => 'B', 'start' => '2026-12-13', 'status' => 'bogus', 'type' => 'bogus', 'severity' => 'bogus', 'environment' => 'mars', 'exploited' => 'ja'],
        ['title' => '', 'impact' => '<br>&nbsp;'],
        'kein Array',
    ]])['items'];
    T::same(2, count($odd), 'leere Vorfälle und Nicht-Arrays werden verworfen');
    T::same(['', '2026-12-13', '', ''], [$odd[0]['start'], $odd[0]['end'], $odd[0]['cvss'], $odd[0]['cvssVector']], 'ungültiges Datum leer, ungültige Uhrzeit fällt auf das Datum zurück, CVSS über 10 und fremder Vektor verworfen');
    T::same(['2026-12-13', 'investigating', 'outage', 'medium', '', false], [$odd[1]['start'], $odd[1]['status'], $odd[1]['type'], $odd[1]['severity'], $odd[1]['environment'], $odd[1]['exploited']], 'nur Datum bleibt, unbekannte Auswahlwerte fallen zurück');

    $long = $block::sanitize(['items' => [['title' => 'X', 'impact' => '<b>' . str_repeat('ä', 5000) . '</b>']]])['items'][0]['impact'];
    T::check(mb_strlen($long) <= 4000 && !str_contains($long, '<'), 'zu langer Text wird als reiner Text gekürzt');
});

T::run('Vorfallsanzeige: Ausgabe', static function (): void {
    $block = \CMS\Services\Incident\IncidentBlock::class;

    T::same('', $block::render(['items' => []]), 'ohne Einträge im Frontend keine Ausgabe');
    T::check(str_contains($block::render(['items' => []], [], ['mode' => 'preview']), 'cms-incidents-notice'), 'Vorschau zeigt einen Hinweis');
    T::check(!$block::assetsNeeded(), 'ohne gerenderte Vorfallsanzeige keine Frontend-Assets');

    $html = $block::render([
        'title' => 'Störungen "M365" & mehr',
        'provider' => 'Microsoft',
        'layout' => 'cards',
        'items' => [
            ['title' => 'Alt', 'start' => '2026-07-01', 'type' => 'vulnerability', 'severity' => 'critical', 'environment' => 'onprem', 'status' => 'investigating',
                'cves' => ['CVE-2026-1234'], 'cvss' => '9.8', 'exploited' => true, 'authority' => 'BSI'],
            ['title' => 'Neu', 'start' => '2026-12-13T08:30', 'end' => '2026-12-14T11:45', 'status' => 'resolved', 'severity' => 'high', 'environment' => 'cloud',
                'services' => ['Exchange Online'], 'impact' => 'Mails <b>verzögert</b>', 'causeVendor' => 'Konfiguration', 'causeAuthority' => 'Bewertung', 'authority' => 'CISA',
                'links' => [['label' => 'Status', 'url' => 'https://status.example.org']],
                'updates' => [['time' => '2026-12-13T09:00', 'status' => 'identified', 'text' => 'Ursache gefunden']]],
            ['title' => 'Sommer', 'start' => '2026-07-15T10:00', 'end' => '2026-07-15T10:20', 'type' => 'maintenance', 'severity' => 'info', 'status' => 'scheduled'],
        ],
    ]);
    T::check($block::assetsNeeded(), 'gerenderte Vorfallsanzeige fordert Frontend-Assets an');
    T::check(!str_contains($html, 'style='), 'keine style-Attribute (CSP)');
    T::check(str_contains($html, 'cms-incidents--cards') && str_contains($html, 'data-cms-incidents-filter="1"'), 'Layout als Klasse, Filter angefordert');
    T::check(str_contains($html, 'Störungen &quot;M365&quot; &amp; mehr') && str_contains($html, 'aria-labelledby="'), 'Überschrift escaped und als Name der Region');
    T::check(str_contains($html, '<span class="cms-incidents__provider-label">Anbieter:</span> Microsoft'), 'Anbieter');
    preg_match_all('/<h4 class="cms-incidents__heading"[^>]*>([^<]+)</', $html, $headings);
    T::same(['Neu', 'Sommer', 'Alt'], $headings[1], 'standardmäßig neueste zuerst');
    T::check(str_contains($html, '<time class="cms-incidents__start" datetime="2026-12-13T08:30+01:00">13.12.2026, 08:30 Uhr</time>'), 'Beginn mit Offset im Winter (MEZ)');
    T::check(str_contains($html, 'datetime="2026-07-15T10:00+02:00"') && str_contains($html, '<span class="cms-incidents__zone">MESZ</span>'), 'Sommerzeit: Offset +02:00 und MESZ');
    T::check(str_contains($html, 'Dauer: 1 Tg. 3 Std. 15 Min.') && str_contains($html, 'Dauer: 20 Min.'), 'Dauer über Tage und in Minuten');
    T::check(str_contains($html, '<time class="cms-incidents__start" datetime="2026-07-01">01.07.2026</time>') && str_contains($html, '<span class="cms-incidents__open">andauernd</span>'), 'nur Datum, ohne Ende: andauernd');
    T::check(str_contains($html, 'cms-incidents__badge--severity-critical">Kritisch</span>') && str_contains($html, 'cms-incidents__badge--exploited">Aktiv ausgenutzt</span>'), 'Schweregrad und aktive Ausnutzung');
    T::check(str_contains($html, '>Sicherheitslücke</span>') && str_contains($html, '>On-Premises</span>') && str_contains($html, '>Cloud</span>') && str_contains($html, '>Wartung</span>') && str_contains($html, '>Geplant</span>'), 'Art, Betrieb und Status als Kennzeichnung');
    T::check(str_contains($html, 'href="https://www.cve.org/CVERecord?id=CVE-2026-1234" target="_blank" rel="noopener noreferrer">CVE-2026-1234'), 'CVE verlinkt auf cve.org in neuem Tab');
    T::check(str_contains($html, 'cms-incidents__cvss--critical">9.8 <span class="cms-incidents__cvss-rating">(kritisch)</span>'), 'CVSS mit Einstufung');
    T::check(str_contains($html, '<dt>Bewertung laut Behörde (CISA)</dt><dd>Bewertung</dd>') && str_contains($html, '<dt>Behörde</dt><dd>BSI</dd>'), 'Behörde mit und ohne Bewertung');
    T::check(str_contains($html, '<dt>Ursache laut Hersteller</dt><dd>Konfiguration</dd>') && str_contains($html, 'Mails <b>verzögert</b>'), 'Ursache laut Hersteller und Auswirkung');
    T::check(str_contains($html, '<details class="cms-incidents__updates">') && str_contains($html, 'Ursache erkannt</span>'), 'Verlauf als aufklappbare Liste');
    T::check(str_contains($html, 'href="https://status.example.org" target="_blank" rel="noopener noreferrer">Status'), 'externer Link in neuem Tab');
    T::check(str_contains($html, 'data-active="1"') && str_contains($html, 'data-active="0"') && str_contains($html, 'cms-incidents__item--active'), 'offene und abgeschlossene Vorfälle unterscheidbar');

    $asc = $block::render(['order' => 'asc', 'timezone' => 'UTC', 'showFilter' => false, 'items' => [['title' => 'B', 'start' => '2026-12-02T10:00'], ['title' => 'A', 'start' => '2026-12-01T10:00'], ['title' => 'Ohne']]]);
    preg_match_all('/<h4 class="cms-incidents__heading"[^>]*>([^<]+)</', $asc, $ascHeadings);
    T::same(['A', 'B', 'Ohne'], $ascHeadings[1], 'älteste zuerst, ohne Beginn am Ende');
    T::check(str_contains($asc, 'datetime="2026-12-01T10:00+00:00"') && str_contains($asc, '>UTC</span>') && !str_contains($asc, 'data-cms-incidents-filter'), 'UTC und Filter abgeschaltet');
    $manual = $block::render(['order' => 'manual', 'items' => [['title' => 'B', 'start' => '2026-12-02'], ['title' => 'A', 'start' => '2026-12-01']]]);
    preg_match_all('/<h4 class="cms-incidents__heading"[^>]*>([^<]+)</', $manual, $manualHeadings);
    T::same(['B', 'A'], $manualHeadings[1], 'Reihenfolge im Editor');

    T::same('', $block::duration('2026-12-13T10:00', '2026-12-13T09:00'), 'Ende vor Beginn: keine Dauer');
    T::same('', $block::duration('2026-12-13', '2026-12-14'), 'ohne Uhrzeit keine Dauer');
    T::same('2 h 5 min', $block::duration('2026-12-13T10:00', '2026-12-13T12:05', 'UTC', 'en'), 'englische Dauer');
    T::same(['', 'none', 'low', 'medium', 'high', 'critical'], array_map([$block, 'cvssRating'], ['', '0.0', '3.9', '4.0', '8.9', '9.0']), 'CVSS-Einstufung nach den Grenzen von FIRST');
    T::same('', $block::normalizeDateTime('1969-12-31'), 'Jahre vor 1970 werden verworfen');
});

T::run('Vorfallsanzeige: Registrierung und Assets', static function (): void {
    \CMS\Services\FeatureHooks\IncidentHooks::register();
    T::check(EditorJsBlockRegistry::has('incidents'), 'Block „incidents“ ist registriert');
    T::same('Vorfallsanzeige', EditorJsBlockRegistry::label('incidents'), 'Bezeichnung für Revisionen');
    T::check(in_array('js/editor-blocks/incident-block.js', EditorJsBlockRegistry::scripts(), true), 'Tool-Skript wird im Editor geladen');
    foreach (['js/editor-blocks/incident-block.js', 'js/incidents.js', 'css/incidents.css', 'css/incidents-editor.css'] as $asset) {
        T::check(is_file(ABSPATH . 'assets/' . $asset), 'Asset ' . $asset . ' vorhanden');
    }
    $tool = (string) file_get_contents(ABSPATH . 'assets/js/editor-blocks/incident-block.js');
    T::check(str_contains($tool, 'var MAX_ITEMS = 50;') && str_contains($tool, "name: 'incidents'"), 'Editor-Tool: 50 Vorfälle und Name');
    foreach (\CMS\Services\Incident\IncidentBlock::TYPES as $type) {
        T::check(str_contains($tool, "['" . $type . "', "), 'Editor bietet die Art „' . $type . '“ an');
    }
    foreach (array_merge(\CMS\Services\Incident\IncidentBlock::STATUSES, \CMS\Services\Incident\IncidentBlock::SEVERITIES, \CMS\Services\Incident\IncidentBlock::LAYOUTS) as $value) {
        T::check(str_contains($tool, "['" . $value . "', "), 'Editor bietet „' . $value . '“ an');
    }
    $css = (string) file_get_contents(ABSPATH . 'assets/css/incidents.css');
    foreach (['timeline', 'compact', 'cards'] as $layout) {
        T::check(str_contains($css, '.cms-incidents--' . $layout . ' '), 'incidents.css gestaltet „' . $layout . '“');
    }
    foreach (\CMS\Services\Incident\IncidentBlock::SEVERITIES as $severity) {
        T::check(str_contains($css, '.cms-incidents__item--severity-' . $severity . ' '), 'incidents.css färbt den Schweregrad „' . $severity . '“');
    }
    T::check(str_contains($css, '.cms-incidents__item[hidden]'), 'gefilterte Vorfälle bleiben ausgeblendet');
    $hooks = (string) file_get_contents(ABSPATH . 'core/Services/FeatureHooks/Registry.php');
    T::check(str_contains($hooks, 'IncidentHooks::class'), 'Funktionsbereich ist in der Hook-Registry eingetragen');
    $seo = (string) file_get_contents(ABSPATH . 'assets/js/admin-seo-editor.js');
    T::check(str_contains($seo, "case 'incidents':"), 'SEO-Analyse liest die Texte der Vorfallsanzeige');
});

T::run('Blockauswahl des Editors', static function (): void {
    // Die Auswahl im Beitrags-/Seiteneditor ist eine feste Liste; Core-Blöcke müssen dort eingetragen sein.
    $source = (string) file_get_contents(ABSPATH . 'assets/js/admin-content-editor.js');
    T::check(str_contains($source, "block: 'download'"), 'Download steht in der Blockauswahl');
    T::check(str_contains($source, "block: 'form'"), 'Formular steht in der Blockauswahl');
    T::check(str_contains($source, "block: 'timeline'"), 'Zeitleiste steht in der Blockauswahl');
    T::check(str_contains($source, "block: 'incidents'"), 'Vorfallsanzeige steht in der Blockauswahl');
});

T::run('Embed-Bildunterschrift: Enter legt einen Absatz an (Audit 4.2 AP-16.3 INFO-6)', static function (): void {
    // Verhalten im Browser: TESTS/editorjs-blocks/browser/run.js, Abschnitt „Embed-Bildunterschrift: Enter“ (braucht Chromium).
    $source = (string) file_get_contents(ABSPATH . 'assets/js/editor-init.js');
    $start = strpos($source, 'function createEmbedCaptionEnterHandler(');
    T::check($start !== false, 'editor-init.js hat einen eigenen Enter-Handler für die Bildunterschrift von Embeds');
    $body = $start === false ? '' : substr($source, $start, (int) strpos($source, "\n    }\n", $start) - $start);
    T::check(str_contains($body, "closest('.embed-tool__caption')"), 'greift nur in der Bildunterschrift eines Embeds');
    T::check(str_contains($body, 'event.shiftKey') && str_contains($body, 'event.isComposing'), 'Shift+Enter und IME-Komposition bleiben beim Editor');
    T::check(str_contains($body, 'event.preventDefault()') && str_contains($body, 'event.stopPropagation()'), 'Editor.js-Handler (split) wird nicht erreicht');
    T::check(str_contains($body, 'editor.blocks.insert(undefined, {}, undefined, index + 1, true)'), 'neuer Standardblock direkt hinter dem Embed');
    T::check(preg_match("/holder\\.addEventListener\\('keydown', embedCaptionEnterHandler, true\\)/", $source) === 1, 'in der Capture-Phase am Holder gebunden');
    T::check(preg_match("/holder\\.removeEventListener\\('keydown', embedCaptionEnterHandler, true\\)/", $source) === 1, 'destroy() löst den Handler wieder');
});

T::run('Sanitizer: Rohtext-Hüllen und Idempotenz, unabhängig von libxml (Audit 4.3.6 XSS-01)', static function (): void {
    $sanitizer = \CMS\Services\EditorJs\EditorJsHtmlSanitizer::class;
    T::check(true, 'PHP ' . PHP_VERSION . ', libxml ' . LIBXML_DOTTED_VERSION);
    $payloads = ['<img src=x onerror=alert(1)>', '<script>alert(1)</script>', '<meta http-equiv="refresh" content="0;url=https://example.org/">'];
    $wrappers = ['xmp', 'noembed', 'noframes', 'title', 'textarea', 'noscript', 'template', 'style'];
    foreach (['sanitizeInline', 'sanitizeRawBlock'] as $method) {
        foreach ($wrappers as $wrapper) {
            foreach ($payloads as $payload) {
                $out = $sanitizer::$method('A<' . $wrapper . '>' . $payload . '</' . $wrapper . '>B');
                T::same('AB', $out, $method . ': <' . $wrapper . '> wird samt Inhalt verworfen (' . substr($payload, 0, 12) . '…)');
            }
        }
        $out = $sanitizer::$method('A<plaintext><img src=x onerror=alert(1)>');
        T::same('A', $out, $method . ': <plaintext> verwirft den Rest, ohne die interne Hülle (</body>) auszugeben');
        $out = $sanitizer::$method('A<noembed><xmp><img src=x onerror=alert(document.domain)><meta http-equiv="refresh" content="3;url=https://example.org/phish"></xmp></noembed>B');
        T::same('AB', $out, $method . ': verschachtelte Hüllen (Profil-Bio aus dem Befund) bleiben leer');
    }
    $iframe = $sanitizer::sanitizeRawBlock('<iframe src="https://example.org/"><img src=x onerror=alert(1)></iframe>');
    T::check(str_contains($iframe, '<iframe src="https://example.org/"') && !str_contains($iframe, '<img') && !str_contains($iframe, 'onerror'), 'Rohtext-Inhalt eines erlaubten <iframe> wird nicht übernommen');
    T::same('', $sanitizer::sanitizeInline('<iframe src="https://example.org/"><img src=x onerror=alert(1)></iframe>'), 'Inline: ausgepacktes <iframe> lässt keinen Rohtext zurück');

    $inputs = [
        'A<xmp><img src=x onerror=alert(1)></xmp>B',
        '<p>Hallo <b>Welt</b> &amp; &lt;x&gt; ä ö ü €' . "\u{00A0}" . 'x</p>',
        '<a href="https://example.org/?a=1&b=2" title="t &quot;x">Link</a> und <a href="/intern">intern</a>',
        "<pre>\n\nzwei Umbrüche</pre>",
        "<pre>\nein Umbruch</pre>",
        '<table><caption>Titel</caption><tr><td colspan=2>a</td></tr></table>',
        '<table><caption>&lt;b&gt;',
        '<li><table><li></ol><td></address>',
        '<li>x<dl></dt>y<li>"',
        '<p><marquee><table>z',
        'x<h1><td><strong><h2>y</strong>',
        '<h2>a <article>b<h2>c',
        'a</div></body><b>b</b>',
        '<svg><p>x</p></svg>y',
        '<ul><li>a<li>b</ul><span style="color:#f00">rot</span>',
        '<img src="/a.png" alt="a<b" width="20"><code class="language-php">&lt;?php</code>',
    ];
    foreach (['sanitizeInline', 'sanitizeRawBlock'] as $method) {
        foreach ($inputs as $input) {
            $once = $sanitizer::$method($input);
            T::same($once, $sanitizer::$method($once), $method . ' ist idempotent: ' . json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    T::same("<pre>\n\nzwei Umbrüche</pre>", $sanitizer::sanitizeRawBlock("<pre>\n\nzwei Umbrüche</pre>"), 'führender Umbruch im <pre> bleibt erhalten');
    T::same('<b>fett</b> &amp; <a href="/x">Link</a>', $sanitizer::sanitizeInline('<b>fett</b> &amp; <a href="/x">Link</a>'), 'bereinigter Inhalt kommt byte-gleich zurück');

    // Speicherpfad: Editor.js-JSON (Beiträge, Profil-Bio) speichert die Payloads nicht.
    $json = (string) json_encode(['blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'Hallo <noembed><xmp><img src=x onerror=alert(1)></xmp></noembed>Ende']],
        ['type' => 'raw', 'data' => ['html' => '<div>R<xmp><script>alert(1)</script></xmp></div>']],
    ]]);
    $stored = (new \CMS\Services\EditorJs\EditorJsSanitizer())->sanitize($json);
    T::check(!str_contains($stored, 'onerror') && !str_contains($stored, '<script') && !str_contains($stored, '<img'), 'EditorJsSanitizer speichert keinen Rohtext-Payload', $stored);

    $source = (string) file_get_contents(ABSPATH . 'core/Services/EditorJs/EditorJsHtmlSanitizer.php');
    T::check(!str_contains($source, 'loadHTML(') && str_contains($source, 'Dom\\HTMLDocument'), 'Sanitizer nutzt den HTML5-Parser statt \\DOMDocument::loadHTML');
});

T::run('Sanitizer: tiefe Verschachtelung kostet keine Sekunden (Audit 4.3.6 XSS-01, Nachprüfung)', static function (): void {
    $sanitizer = \CMS\Services\EditorJs\EditorJsHtmlSanitizer::class;
    $guard = \CMS\Services\Content\HtmlNestingGuard::class;
    $limit = $guard::MAX_DEPTH;

    // Tiefe des Baums, den der HTML5-Parser aus einer (bereinigten, also flachen) Ausgabe aufbaut.
    $depthOf = static function (string $html): int {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body></body></html>', LIBXML_NOERROR);
        $document->body->innerHTML = $html;
        $max = 0;
        $walk = static function (\Dom\Node $node, int $depth) use (&$walk, &$max): void {
            $max = max($max, $depth);
            foreach ($node->childNodes as $child) {
                if ($child instanceof \Dom\Element) {
                    $walk($child, $depth + 1);
                }
            }
        };
        $walk($document->body, 0);

        return $max;
    };
    $timed = static function (callable $call): array {
        $start = hrtime(true);
        $result = $call();

        return [$result, (hrtime(true) - $start) / 1e9];
    };

    $n = 50000;
    $cases = [];
    foreach (['div', 'blockquote'] as $tag) {
        $cases[$tag . ' geschlossen'] = str_repeat('<' . $tag . '>', $n) . 'tief' . str_repeat('</' . $tag . '>', $n);
        $cases[$tag . ' offen'] = str_repeat('<' . $tag . '>', $n) . 'tief';
    }
    foreach ($cases as $label => $input) {
        foreach (['sanitizeRawBlock', 'sanitizeInline'] as $method) {
            [$out, $seconds] = $timed(static fn (): string => $sanitizer::$method($input));
            T::check($seconds < 1.0, $method . ', ' . $n . ' × ' . $label . ': unter 1 s', sprintf('%.2f s', $seconds));
            T::check(str_contains($out, 'tief'), $method . ', ' . $label . ': der Text bleibt erhalten');
            T::check($depthOf($out) <= $limit, $method . ', ' . $label . ': Ausgabe höchstens ' . $limit . ' Ebenen tief', (string) $depthOf($out));
            T::same($out, $sanitizer::$method($out), $method . ', ' . $label . ': idempotent');
        }
    }

    // Speicherpfad wie die Profil-Bio (EditorJsSanitizer, Raw-Block und Absatz) und Render-Pfad (sanitizeRawBlock).
    $json = (string) json_encode(['blocks' => [
        ['type' => 'raw', 'data' => ['html' => str_repeat('<div>', $n) . 'x']],
        ['type' => 'paragraph', 'data' => ['text' => str_repeat('<span><div>', intdiv($n, 2)) . 'y']],
    ]]);
    [$stored, $seconds] = $timed(static fn (): string => (new \CMS\Services\EditorJs\EditorJsSanitizer())->sanitize($json));
    T::check($seconds < 1.0, 'EditorJsSanitizer::sanitize mit ' . strlen($json) . ' Byte tiefem JSON: unter 1 s', sprintf('%.2f s', $seconds));
    $blocks = json_decode($stored, true)['blocks'] ?? [];
    $raw = (string) ($blocks[0]['data']['html'] ?? '');
    T::check($raw !== '' && $depthOf($raw) <= $limit, 'gespeicherter Raw-Block ist höchstens ' . $limit . ' Ebenen tief');
    [, $seconds] = $timed(static fn (): string => $sanitizer::sanitizeRawBlock($raw));
    T::check($seconds < 0.2, 'erneutes Bereinigen beim Rendern ist schnell', sprintf('%.3f s', $seconds));

    // Normale Inhalte bleiben unberührt: 300 Ebenen (unter der Grenze) kommen byte-gleich zurück.
    $moderate = str_repeat('<div>', 300) . 'x' . str_repeat('</div>', 300);
    T::same($moderate, $sanitizer::sanitizeRawBlock($moderate), '300 verschachtelte <div> bleiben unverändert');
    T::check(!$guard::exceeds($moderate) && $guard::estimate($moderate) === 300, 'Schätzung für wohlgeformtes HTML ist exakt');
    $sloppy = str_repeat('<ul><li>a<li>b</ul><p>c<p>d<table><tr><td>e<td>f<tr><td>g</table>', 200);
    T::check(!$guard::exceeds($sloppy), 'nicht geschlossene <p>/<li>/<td> zählen nicht als Verschachtelung', (string) $guard::estimate($sloppy));

    // Umgehungen der Schätzung: der Parser baut hier tatsächlich tiefe Bäume.
    $bypasses = [
        'End-Tag im Kommentar' => str_repeat('<div><!--</div>-->', 2000),
        'End-Tag im Attributwert' => str_repeat('<div title="a>b</div>">', 2000),
        'End-Tag im Rohtext' => str_repeat('<div><textarea></div></textarea>', 2000),
        'unpassendes End-Tag' => str_repeat('<div></span>', 2000),
        'Formatierung um Block' => str_repeat('<b><div></b>', 2000),
        'li/dt/option' => str_repeat('<option><dt><li>', 2000),
        'HTML-Tags in MathML' => '<math>' . str_repeat('<hr>', 2000),
        'Self-Closing in HTML' => str_repeat('<div/>', 2000),
        'select und textarea' => '<select><textarea></textarea>' . str_repeat('<div>', 2000),
        'Script-Escape' => '<script><!--<script></script>' . str_repeat('<div>', 2000),
        'wiederhergestellte Formatierung' => str_repeat('<div><b t=1></div>', 1000) . str_repeat('<div><b t=2></div>', 1000),
    ];
    foreach ($bypasses as $label => $input) {
        $actual = $depthOf($input);
        T::check($guard::estimate($input) * 2 + 8 >= $actual, 'Schätzung liegt nicht unter der Parser-Tiefe: ' . $label, $guard::estimate($input) . ' / ' . $actual);
        [$out, $seconds] = $timed(static fn (): string => $sanitizer::sanitizeRawBlock(str_repeat($input, 10)));
        T::check($seconds < 1.0 && $depthOf($out) <= $limit, 'sanitizeRawBlock bleibt schnell und flach: ' . $label, sprintf('%.2f s', $seconds));
    }

    // Eigenschaftstest (fester Seed): wiederholte Muster aus Tags, die der Parser selbst schließt, verwirft oder
    // umhängt. Die Schätzung darf höchstens um Faktor 2 (vom Parser eingefügte Elemente) unter der Tiefe liegen;
    // rebuild() liefert nie mehr als doppelt so tiefe Bäume wie erlaubt.
    $vocabulary = ['<div>', '</div>', '<span>', '</span>', '<b>', '</b>', '<i>', '</i>', '<a href=x>', '</a>', '<p>', '</p>',
        '<li>', '</li>', '<ul>', '</ul>', '<table>', '</table>', '<td>', '<tr>', '</td>', '</tr>', '<tbody>', '</tbody>',
        '<select>', '</select>', '<svg>', '</svg>', '<math>', '</math>', '<path/>', '<foreignObject>', '<mi>', '<textarea>',
        '</textarea>', '<style>', '</style>', '<script>', '</script>', '<!--', '-->', '<form>', '</form>', '<button>',
        '<h1>', '</h1>', '<h2>', '<template>', '</template>', '<object>', '</object>', '<x/>', '<div/>', '</x>',
        '<b title="a>b</div>">', '<![CDATA[', ']]>', '<option>', '<optgroup>', '<dd>', '<dt>', '<rp>', '<ruby>', 'x',
        '<xmp>', '</xmp>', '<iframe>', '</iframe>', '<noscript>', '<body>', '</body>', '<caption>', '<colgroup>', '<col>',
        '<image>', '<input>', '<nobr>', '<font color=red>', '<b t=1>', '<b t=2>', '<!x>', '</ x>', '<?x>', '<marquee>',
        '<br>', '</br>', '<hr>', '<blockquote>', '<desc>', '<label>', '<th>', '</ol>', '<dl>', '<rb>', '<rt>'];
    mt_srand(4361);
    $worstEstimate = 0;
    $worstRebuild = 0;
    for ($round = 0; $round < 400; $round++) {
        $unit = '';
        for ($k = mt_rand(1, 8); $k > 0; $k--) {
            $unit .= $vocabulary[mt_rand(0, count($vocabulary) - 1)];
        }
        $input = $vocabulary[mt_rand(0, count($vocabulary) - 1)] . str_repeat($unit, 60) . 'x';
        $worstEstimate = max($worstEstimate, $depthOf($input) - (2 * $guard::estimate($input) + 8));
        $worstRebuild = max($worstRebuild, $depthOf($guard::rebuild($input, 20)) - 48);
    }
    T::check($worstEstimate <= 0, 'Eigenschaftstest: Parser-Tiefe ≤ 2 × Schätzung + 8 (400 Muster)', (string) $worstEstimate);
    T::check($worstRebuild <= 0, 'Eigenschaftstest: rebuild(…, 20) ergibt höchstens 48 Ebenen (400 Muster)', (string) $worstRebuild);

    T::same('<div><p>a<span>b</span></p></div><iframe src="x"></iframe>c', $guard::rebuild('<div><p>a<span>b</div><iframe src="x"><img src=y></iframe>c<!--k--><script>alert(1)</script>', 10), 'rebuild schließt explizit, verwirft Kommentare und Rohtext');
    T::same('<div><div>xyz</div>w</div>', $guard::rebuild('<div><div><div><div>x</div>y</div>z</div>w', 2), 'rebuild verwirft Elemente unterhalb der Grenze, ihr Text bleibt');
});

T::run('Kopfzeile der Tabelle mit scope, Dateiname als Bildunterschrift (4.5.0)', static function (): void {
    $table = static fn (array $data): string => \CMS\Services\EditorJsRenderer::getInstance()->render(['blocks' => [['type' => 'table', 'data' => $data]]]);
    $rows = [['Kopf', 'Wert'], ['a', 'b']];
    T::check(str_contains($table(['withHeadings' => true, 'content' => $rows]), '<tr><th scope="col">Kopf</th><th scope="col">Wert</th></tr><tr><td>a</td><td>b</td></tr>'), 'nur die Kopfzeile trägt scope');
    T::check(!str_contains($table(['content' => $rows]), 'scope='), 'ohne Kopfzeile unverändert');

    $rule = \CMS\Services\EditorJsRenderer::isGeneratedFilenameCaption(...);
    foreach ([['Mein-Bild_01', '/uploads/mein-bild_01.jpg', true], ['mein bild 01.jpg', '/uploads/mein-bild_01.jpg?v=1', true], ['Büro', '/uploads/B%C3%BCro.png', true], ['Team im Büro', '/uploads/buero.png', false], ['', '/uploads/a.png', false], ['a', '', false]] as [$caption, $url, $expected]) {
        T::same($expected, $rule($caption, $url), "„{$caption}“ zu {$url}");
    }
});

T::run('Eigener Alternativtext bei Bild und Karussell, Titel der Datei (4.5.4, T454-28)', static function (): void {
    $save = static fn (string $type, array $data): array => (array) (json_decode((new \CMS\Services\EditorJs\EditorJsSanitizer())->sanitize((string) json_encode(['blocks' => [['type' => $type, 'data' => $data]]])), true)['blocks'][0]['data'] ?? []);
    $show = static fn (string $type, array $data): string => \CMS\Services\EditorService::getInstance()->renderContent((string) json_encode(['blocks' => [['type' => $type, 'data' => $data]]]));
    $image = ['file' => ['url' => '/uploads/sofa.jpg'], 'caption' => 'Unser <b>Sofa</b>'];

    T::check(str_contains($show('image', $image), 'alt="Unser Sofa"'), 'ohne Angabe gilt die Bildunterschrift');
    T::check(!array_key_exists('alt', $save('image', $image)) && !array_key_exists('alt', $save('image', $image + ['alt' => "  \n "])), 'ohne Angabe entsteht kein Feld');
    $own = $save('image', $image + ['alt' => " Graues \n Sofa & <i>Tisch</i> unter <5 Lampen "]);
    T::same('Graues Sofa & Tisch unter <5 Lampen', $own['alt'] ?? null, 'gespeichert wird reiner Text in einer Zeile');
    $html = $show('image', $own);
    T::check(str_contains($html, 'alt="Graues Sofa &amp; Tisch unter &lt;5 Lampen"') && str_contains($html, '<figcaption>Unser <b>Sofa</b></figcaption>'), 'eigener Alternativtext, Unterschrift bleibt', $html);
    T::check(str_contains($show('image', ['file' => ['url' => '/uploads/sofa.jpg'], 'caption' => 'sofa.jpg', 'alt' => 'Sofa']), 'alt="Sofa"'), 'auch wenn die Unterschrift der Dateiname ist');
    T::check(str_contains($show('image', ['file' => ['url' => '/uploads/sofa.jpg'], 'caption' => '', 'alt' => 'x"><script>']), 'alt="x&quot;&gt;&lt;script&gt;"'), 'Sonderzeichen sind maskiert');
    T::same(500, mb_strlen((string) ($save('image', $image + ['alt' => str_repeat('ä', 900)])['alt'] ?? '')), 'höchstens 500 Zeichen');
    T::same('Nur alt', $save('image', ['file' => ['url' => '/uploads/a.jpg'], 'caption' => '', 'alt' => 'Nur alt'])['alt'] ?? null, 'Speichern behält das Feld auch bei leerer Unterschrift');
    $old = $save('image', ['file' => ['url' => '/uploads/a.jpg'], 'alt' => 'Nur alt']);
    T::same(['Nur alt', null], [$old['caption'] ?? null, $old['alt'] ?? null], 'übernommene Blöcke ohne das Feld „caption“ behalten ihre Unterschrift');
    $plain = \CMS\Services\EditorService::getInstance()->renderContent('<p>a</p><img src="/uploads/a.jpg" alt="Aus HTML">');
    T::check(str_contains($plain, 'alt="Aus HTML"') && str_contains($plain, '<figcaption>Aus HTML</figcaption>'), 'Bilder aus HTML erscheinen wie bisher', $plain);

    $slides = [['url' => '/uploads/a.jpg', 'caption' => 'Eins'], ['url' => '/uploads/b.jpg', 'caption' => '', 'alt' => 'Zwei & mehr']];
    T::same($slides, $save('carousel', $slides), 'Karussell: gespeichert wird der Alternativtext nur, wo er angegeben ist');
    $html = $show('carousel', $slides);
    T::check(str_contains($html, 'src="/uploads/a.jpg" alt=""') && str_contains($html, 'src="/uploads/b.jpg" alt="Zwei &amp; mehr"'), 'Karussell: Ausgabe mit und ohne Angabe', $html);

    $file = ['file' => ['url' => '/uploads/plan.pdf', 'name' => 'plan.pdf']];
    T::check(str_contains($show('attaches', $file + ['title' => '']), '>plan.pdf</a>'), 'Datei ohne Titel zeigt ihren Namen');
    T::check(str_contains($show('attaches', ['file' => ['url' => '/uploads/plan.pdf'], 'title' => ' ']), '>Download</a>'), 'sonst „Download“');
    T::check(str_contains($show('attaches', $file + ['title' => 'Der Plan']), '>Der Plan</a>'), 'Titel wie bisher');

    $texts = [];
    \CMS\Services\Content\Translation\EditorJsTextMap::map(['blocks' => [['type' => 'image', 'data' => $own], ['type' => 'carousel', 'data' => $slides]]], static function (string $text, bool $html) use (&$texts): string {
        $texts[] = [$text, $html];

        return $text;
    });
    T::same([['Unser <b>Sofa</b>', true], ['Graues Sofa & Tisch unter <5 Lampen', false], ['Eins', true], ['Zwei & mehr', false]], $texts, 'Übersetzung erfasst den Alternativtext als reinen Text');
});

T::run('Ausgabe ist mit und ohne Block-Kennungen gleich (4.5.0)', static function (): void {
    $text = static fn (string $value): array => ['type' => 'paragraph', 'data' => ['text' => $value]];
    $blocks = [
        ['type' => 'header', 'data' => ['text' => 'Kapitel', 'level' => 2]], $text('Absatz mit <a href="/x">Link</a>'),
        ['type' => 'header', 'data' => ['text' => 'Kapitel', 'level' => 2]],
        ['type' => 'list', 'data' => ['style' => 'unordered', 'items' => [['content' => 'Eins', 'items' => [['content' => 'Zwei', 'items' => []]]]]]],
        ['type' => 'checklist', 'data' => ['items' => [['text' => 'Punkt', 'checked' => true]]]],
        ['type' => 'quote', 'data' => ['text' => 'Zitat', 'caption' => 'Quelle']], ['type' => 'warning', 'data' => ['title' => 'Achtung', 'message' => 'Text']],
        ['type' => 'code', 'data' => ['code' => 'echo 1;']], ['type' => 'raw', 'data' => ['html' => '<p>roh</p>']],
        ['type' => 'table', 'data' => ['withHeadings' => true, 'content' => [['A'], ['b']]]], ['type' => 'table', 'data' => ['content' => [['c']]]],
        ['type' => 'image', 'data' => ['file' => ['url' => '/uploads/a.jpg'], 'caption' => 'Bild']],
        ['type' => 'imageGallery', 'data' => ['images' => [['url' => '/uploads/a.jpg', 'caption' => 'a'], ['url' => '/uploads/b.jpg']], 'urls' => ['/uploads/a.jpg']]],
        ['type' => 'carousel', 'data' => ['items' => [['url' => '/uploads/a.jpg', 'caption' => 'Karussell']]]],
        ['type' => 'columns', 'data' => ['cols' => [['blocks' => [$text('links')]], ['blocks' => [$text('rechts')]]]]],
        ['type' => 'mediaText', 'data' => ['url' => '/uploads/a.jpg', 'text' => 'Text', 'heading' => 'Kopf']],
        ['type' => 'button', 'data' => ['text' => 'Los', 'link' => '/los']], ['type' => 'callout', 'data' => ['title' => 'Hinweis', 'message' => 'Text']],
        ['type' => 'codeTabs', 'data' => ['tabs' => [['label' => 'PHP', 'code' => '1'], ['label' => 'JS', 'code' => '2']]]],
        ['type' => 'details', 'data' => ['summary' => 'Mehr', 'content' => 'Text']], ['type' => 'delimiter', 'data' => []],
        ['type' => 'accordion', 'data' => ['settings' => ['blockCount' => 1], 'title' => 'Klappe']], $text('im Akkordeon'),
        ['type' => 'incidents', 'data' => ['title' => 'Störungen', 'items' => [['title' => 'A', 'status' => 'resolved', 'date' => '2026-01-01']]]],
        ['type' => 'timeline', 'data' => ['title' => 'Verlauf', 'items' => [['title' => 'Start', 'date' => '2026-01-01', 'text' => 'Text']]]],
        ['type' => 'unbekannt', 'data' => ['text' => 'x']],
    ];
    $number = 0;
    $label = static function (array $blocks) use (&$label, &$number): array {
        foreach ($blocks as &$block) {
            $block = ['id' => sprintf('blk%07d', ++$number)] + $block;
            foreach ($block['data']['cols'] ?? [] as $index => $column) {
                $block['data']['cols'][$index]['blocks'] = $label($column['blocks']);
            }
        }

        return $blocks;
    };
    // Element-IDs zählen über Aufrufe im selben Prozess weiter; hier beginnt jede Ausgabe bei ihrer ersten Nummer.
    $render = static function (array $blocks): string {
        $renderer = (new ReflectionClass(\CMS\Services\EditorJsRenderer::class))->newInstanceWithoutConstructor();

        return (string) preg_replace('/([0-9a-f]{12}|cms-incidents|cms-timeline)-\d+/', '$1-N', $renderer->render(['blocks' => $blocks]));
    };
    $plain = $render($blocks);
    $labelled = $render($label($blocks));
    T::check(strlen($plain) > 2000 && $number > count($blocks), 'alle Blöcke ausgegeben, auch verschachtelte mit Kennung (' . $number . ')');
    T::same($plain, $labelled, 'byteweise gleich');
    T::check(!str_contains($labelled, 'blk0000'), 'keine Kennung in der Ausgabe');
});

T::run('Aufbereitete Texte werden gemerkt (A45-0-Z5-02)', static function (): void {
    $normalize = CMS\Services\EditorJs\EditorJsContentNormalizer::normalize(...);
    $memo = new ReflectionProperty(CMS\Services\EditorJs\EditorJsContentNormalizer::class, 'memo');
    $text = static fn (int $number): string => (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Text ' . $number]]]]);
    $first = $normalize($text(1));
    $changed = $normalize($text(1));
    $changed['blocks'][0]['data']['text'] = 'verändert';
    T::same($first, $normalize($text(1)), 'wer das Ergebnis ändert, ändert nicht das gemerkte');
    for ($number = 0; $number < 40; $number++) {
        T::same('Text ' . $number, $normalize($text($number))['blocks'][0]['data']['text'] ?? null, 'Text ' . $number . ' behält sein eigenes Ergebnis');
    }
    T::same(16, count($memo->getValue()), 'höchstens 16 Texte bleiben im Speicher');
    T::same(['blocks' => []], $normalize(''), 'leerer Text');
});

T::run('HTML-Altinhalt: Bilder in Absätzen bleiben sichtbar', static function (): void {
    $render = static fn (string $html): string => \CMS\Services\EditorJsRenderer::getInstance()->render(\CMS\Services\EditorJs\EditorJsContentNormalizer::normalize($html));
    $img = static fn (string $name): string => '<img src="/uploads/' . $name . '.jpg" loading="lazy" decoding="async">';
    foreach ([
        'allein' => ['<p><img src="/uploads/a.jpg"></p>', "<p>{$img('a')}</p>"],
        'mit Text' => ['<p class="x">Vor <img src="/uploads/a.jpg"> und <em>danach</em></p>', "<p>Vor {$img('a')} und <em>danach</em></p>"],
        'im Link' => ['<p><a href="/ziel"><img src="/uploads/a.jpg"></a> Text</p>', "<p><a href=\"/ziel\">{$img('a')}</a> Text</p>"],
        'mehrere' => ['<p><img src="/uploads/a.jpg"><br>Mitte <img src="/uploads/b.jpg"></p>', "<p>{$img('a')}<br>Mitte {$img('b')}</p>"],
        'gefiltert' => ['<p><script>x()</script><img src="/uploads/a.jpg" onerror="x()" style="color:red"></p>', "<p>{$img('a')}</p>"],
        'WordPress' => ['<!-- wp:paragraph --><p>Vor <img src="/uploads/a.jpg"></p><!-- /wp:paragraph -->', "<p>Vor {$img('a')}</p>"],
    ] as $name => [$html, $expected]) {
        $output = $render('<h2>Davor</h2>' . $html . '<p>Zuletzt</p>');
        T::check(preg_match('~Davor.*' . preg_quote($expected, '~') . '.*Zuletzt~s', $output) === 1, $name, $output);
    }
    T::same($render('<p>Nur Text</p>'), $render('<p>Nur Text<img src="javascript:x()"></p>'), 'unzulässige Adresse: Absatz wie ohne Bild');
});

T::run('Große HTML-Altinhalte: Die Zeit wächst mit der Länge', static function (): void {
    $seconds = static function (int $times): float {
        $html = str_repeat('<h2>A</h2><p>B</p><ul><li>c</li></ul>', $times);
        $before = getrusage();
        \CMS\Services\EditorJs\EditorJsContentNormalizer::normalize($html);
        $after = getrusage();

        return $after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec'] + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1e6;
    };
    $seconds(100);
    $small = $seconds(2500);
    $large = $seconds(10000);
    T::check($large < 8 * max($small, 0.05), 'vierfache Länge, höchstens achtfache Rechenzeit', sprintf('%.2f s und %.2f s', $small, $large));
});

T::finish();
