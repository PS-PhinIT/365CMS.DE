<?php
/**
 * Tabellenvorlagen (4.4.0, V44-12), Teil der Suite `site-tables`.
 *
 * `golden-tables.html` ist die Ausgabe des Renderers von 4.3.9: Tabellen ohne Vorlage müssen sie byteweise treffen, auch nach
 * Öffnen und Speichern im Admin. `SITE_TABLES_GOLDEN=write` schreibt die Datei neu; nur mit dem Renderer von 4.3.9 sinnvoll.
 */

declare(strict_types=1);

use CMS\Database;
use CMS\Services\SiteTable\SiteTableLayouts;
use CMS\Services\SiteTable\SiteTableRepository;
use CMS\Services\SiteTable\SiteTableTableRenderer;
use CMS\Services\SiteTable\SiteTableTemplateRegistry;

/** @return array<string, array{name: string, description: string, columns: list<array<string, string>>, rows: list<array<string, string>>, settings: array<string, mixed>}> */
function legacyTables(): array
{
    $columns = [['label' => 'Name', 'type' => 'text'], ['label' => 'Preis', 'type' => 'text'], ['label' => 'Datum', 'type' => 'text']];
    $rows = [
        ['Name' => 'Äpfel & <strong>Birnen</strong>', 'Preis' => '1.234,50 €', 'Datum' => '01.12.2025'],
        ['Name' => '<a href="https://example.org/">Link</a>', 'Preis' => '9,90 €', 'Datum' => '2026-01-02'],
        ['Name' => "Zwei\nZeilen", 'Preis' => '', 'Datum' => 'ja'],
    ];
    $many = [];
    for ($i = 1; $i <= 30; $i++) {
        $many[] = ['Name' => 'Zeile ' . $i, 'Preis' => (string) $i, 'Datum' => ''];
    }
    $on = ['content_mode' => 'table', 'responsive' => true, 'enable_search' => true, 'enable_sorting' => true, 'enable_pagination' => true, 'page_size' => 10];

    return [
        'alles an' => ['name' => 'Alles an', 'description' => 'Mit <em>Text</em>', 'columns' => $columns, 'rows' => $rows, 'settings' => ['style_theme' => 'stripe', 'caption' => 'Unterschrift', 'allow_export_csv' => true, 'highlight_rows' => true] + $on],
        'viele Zeilen' => ['name' => 'Viele', 'description' => '', 'columns' => $columns, 'rows' => $many, 'settings' => ['style_theme' => 'cell-border', 'aria_label' => 'Lang'] + $on],
        'ohne Funktionen' => ['name' => 'Schlicht', 'description' => '', 'columns' => $columns, 'rows' => $rows, 'settings' => ['content_mode' => 'table', 'enable_search' => false, 'enable_sorting' => false, 'enable_pagination' => false]],
        'alte Einstellungen' => ['name' => 'Alt', 'description' => '', 'columns' => $columns, 'rows' => [], 'settings' => []],
    ];
}

function renderSiteTable(int $id, array $table): string
{
    (new ReflectionProperty(SiteTableTableRenderer::class, 'frontendScriptIncluded'))->setValue(null, false);
    if (property_exists(SiteTableTableRenderer::class, 'stylesheetIncluded')) {
        (new ReflectionProperty(SiteTableTableRenderer::class, 'stylesheetIncluded'))->setValue(null, false);
    }
    $html = (new SiteTableTableRenderer(new SiteTableTemplateRegistry(new SiteTableRepository(Database::instance(), 'cms_'))))->renderTable($id, $table);

    return (string) preg_replace('/(site-tables\.(?:js|css))\?[^"]*/', '$1', $html);
}

function legacyGolden(callable $table): string
{
    $html = '';
    $id = 100;
    foreach (legacyTables() as $name => $data) {
        $html .= "<!-- {$name} -->\n" . renderSiteTable(++$id, $table($id, $data)) . "\n";
    }

    return $html;
}

function runLayoutTests(): void
{
    T::run('V44-12: Tabellen ohne Vorlage sind byteweise wie in 4.3.9, auch nach Öffnen und Speichern', static function (): void {
        $golden = (string) file_get_contents(__DIR__ . '/golden-tables.html');
        siteTablesDatabase();
        T::same($golden, legacyGolden(static fn (int $id, array $table): array => $table), 'Renderer');

        $db = siteTablesDatabase();
        $module = new TablesModule();
        $saved = legacyGolden(static function (int $id, array $table) use ($db, $module): array {
            $settings = $table['settings'];
            $db->execute('INSERT INTO cms_site_tables (id, table_name, table_slug, description, columns_json, rows_json, settings_json) VALUES (?, ?, ?, ?, ?, ?, ?)', [$id, $table['name'], 't' . $id, $table['description'], json_encode($table['columns']), json_encode($table['rows']), json_encode($settings)]);
            $data = $module->getEditData($id)['table'];
            T::same('', $data['settings']['layout_template'], $table['name'] . ': „Bisheriges Layout“ vorgewählt');
            $post = ['id' => $id, 'table_name' => $data['table_name'], 'description' => $table['description'], 'columns_json' => json_encode($data['columns']), 'rows_json' => json_encode($data['rows'])];
            foreach ($data['settings'] as $key => $value) {
                if (is_scalar($value) && $value !== false) {
                    $post['setting_' . $key] = (string) $value;
                }
            }
            T::same(true, $module->save($post)['success'], $table['name'] . ': gespeichert');
            $row = $db->get_row('SELECT * FROM cms_site_tables WHERE id = ?', [$id]);

            return ['name' => $row->table_name, 'description' => $table['description'], 'columns' => json_decode($row->columns_json, true), 'rows' => json_decode($row->rows_json, true), 'settings' => ($settings === [] ? [] : json_decode($row->settings_json, true))];
        });
        T::same($golden, $saved, 'nach Öffnen und Speichern');
    });

    T::run('4.5.1: Platzhalter wie „Spalte 1“ erscheinen nicht auf der Website', static function (): void {
        siteTablesDatabase();
        $off = ['content_mode' => 'table', 'enable_search' => false, 'enable_sorting' => false, 'enable_pagination' => false];
        $table = static fn (array $labels, array $settings): array => ['name' => 'T', 'description' => '',
            'columns' => array_map(static fn (string $label): array => ['label' => $label, 'type' => 'text'], $labels),
            'rows' => [array_combine(array_map(static fn (string $l, int $i): string => $l === '' ? (string) $i : $l, $labels, array_keys($labels)), array_map(static fn (int $i): string => 'Wert ' . $i, array_keys($labels)))],
            'settings' => $settings];

        $all = renderSiteTable(1, $table(['Spalte 1', 'Spalte 2', 'Spalte 1 2'], $off));
        T::check(!str_contains($all, 'Spalte') && !str_contains($all, '<thead') && str_contains($all, '<tbody>'), 'nur Platzhalter: keine Kopfzeile', $all);
        T::same([3, 1], [substr_count($all, 'data-label=""'), substr_count($all, 'Wert 2')], 'Zellen bleiben vollständig');
        $mixed = renderSiteTable(1, $table(['Name', 'Spalte 2'], $off));
        T::check(str_contains($mixed, '<thead><tr><th scope="col">Name</th><th scope="col"></th></tr></thead>') && !str_contains($mixed, 'Spalte'), 'gemischt: nur der Platzhalter bleibt leer', $mixed);
        $sort = renderSiteTable(1, $table(['Spalte 1', 'Spalte 2'], ['enable_sorting' => true] + $off));
        T::check(substr_count($sort, 'data-site-table-sort=') === 2 && str_contains($sort, 'aria-label="Nach Spalte 2 sortieren"') && !str_contains($sort, '>Spalte'), 'Sortierung: Pfeile mit Namen für Vorleseprogramme', $sort);
        $layout = renderSiteTable(1, $table(['Spalte 1', 'Preis'], ['layout_template' => 'products'] + $off));
        T::check(str_contains($layout, 'data-label=""') && str_contains($layout, 'data-label="Preis"') && !str_contains($layout, 'Spalte'), 'Vorlage: Karten ohne Platzhalter', $layout);
        $empty = renderSiteTable(1, $table(['', ''], $off));
        T::check(!str_contains($empty, 'Spalte'), 'leerer Name ergibt keinen Platzhalter', $empty);
        foreach (['Spalte 1' => true, 'Column 12' => true, ' Spalte 3 ' => true, 'Spalte' => false, 'Spalte 1 Preis' => false, 'Spalte A' => false, 'Spalte 2026' => false, '1. Spalte' => false] as $label => $expected) {
            T::same($expected, SiteTableTableRenderer::isPlaceholderLabel($label), 'Platzhalter? ' . $label);
        }
    });

    T::run('V44-12: Spaltentypen lesen Zahlen, Daten und Ja/Nein', static function (): void {
        foreach (['1.234,50 €' => 1234.5, '1,234.50' => 1234.5, '9,90 €' => 9.9, '1.234' => 1234.0, '1.5' => 1.5, '0.125' => 0.125, '1 234,5' => 1234.5, 'ab 12,5 %' => 12.5, '-3' => -3.0, "1'000" => 1000.0, '1,234,567' => 1234567.0, 'auf Anfrage' => null, '' => null] as $text => $number) {
            T::same($number, SiteTableLayouts::sortValue((string) $text, 'price'), 'Zahl „' . $text . '“');
        }
        foreach (['31.12.2026' => 20261231.0, '1.2.26' => 20260201.0, '2026-12-31' => 20261231.0, '12.2026' => 20261200.0, '2026' => 20260000.0, '31.02.2026' => null, 'bald' => null] as $text => $date) {
            T::same($date, SiteTableLayouts::sortValue((string) $text, 'date'), 'Datum „' . $text . '“');
        }
        T::check(SiteTableLayouts::parseDate('01.02.2026 9:30') < SiteTableLayouts::parseDate('01.02.2026 10:00'), 'Uhrzeit zählt mit');
        T::same([true, false, null], array_map(SiteTableLayouts::parseBool(...), ['Ja', 'nein', 'teilweise']), 'Ja/Nein');
    });

    T::run('V44-12: Vorlagen – Zellen, Sicherheit und Seitengröße', static function (): void {
        siteTablesDatabase();
        $render = static fn (string $layout, array $columns, array $rows, array $settings = []): string => renderSiteTable(200, ['name' => 'T', 'columns' => array_map(static fn (string $label, string $type): array => ['label' => $label, 'type' => $type], array_keys($columns), $columns), 'rows' => $rows, 'settings' => ['layout_template' => $layout, 'content_mode' => 'table', 'responsive' => true] + $settings]);

        $html = $render('products', ['Bild' => 'image', 'Link' => 'link', 'Preis' => 'price', 'Da' => 'bool', 'Text' => 'text'], [
            ['Bild' => '/uploads/a.jpg | Ein "Bild"', 'Link' => 'https://example.org/x | Mehr <', 'Preis' => '1.234,50 €', 'Da' => 'ja', 'Text' => 'A & B'],
            ['Bild' => 'https://fremd.example/b.jpg', 'Link' => 'info@example.org', 'Preis' => 'auf Anfrage', 'Da' => 'nein', 'Text' => '<script>alert(1)</script>ok'],
            ['Bild' => 'javascript:alert(1)', 'Link' => 'javascript:alert(1)', 'Preis' => '', 'Da' => 'teils', 'Text' => ''],
            ['Bild' => '//fremd.example/c.jpg', 'Link' => '/kontakt', 'Preis' => '5', 'Da' => '', 'Text' => ''],
        ]);
        T::check(str_contains($html, '<img class="cms-site-table__image" src="/uploads/a.jpg" alt="Ein &quot;Bild&quot;"'), 'eigenes Bild mit Beschreibung');
        T::same(1, substr_count($html, '<img'), 'fremde Bilder werden nicht geladen');
        T::check(str_contains($html, '<a href="https://fremd.example/b.jpg" rel="noopener noreferrer">fremd.example/b.jpg</a>'), 'fremdes Bild als Link');
        T::check(str_contains($html, '<a href="mailto:info@example.org">info@example.org</a>') && str_contains($html, '<a href="/kontakt">/kontakt</a>'), 'E-Mail und interner Link');
        T::check(!str_contains($html, 'href="javascript') && !str_contains($html, '<script>alert') && !str_contains($html, 'href="//'), 'keine Skripte und fremden Schemata');
        T::check(str_contains($html, 'data-sort="1234.5">1.234,50 €</td>') && preg_match('/data-label="Preis" data-col-index="3">auf Anfrage/', $html) === 1, 'Preis mit Sortierwert, Text ohne');
        T::check(str_contains($html, '✓</span> Ja</span>') && str_contains($html, '✗</span> Nein</span>') && str_contains($html, '>teils</td>'), 'Ja/Nein als Zeichen mit Text');
        T::check(str_contains($html, 'cms-site-table-wrap--cards') && str_starts_with($html, '<link rel="stylesheet" href="https://cms.test/assets/css/site-tables.css">'), 'Karten am Handy, eigenes Stylesheet');
        T::check(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/CMS/assets/css/site-tables.css'), 'thead th:has(.cms-site-table__sort[aria-label]) { display: none; }'), 'Karten: keine Sortierpfeile ohne Beschriftung');

        $html = $render('comparison', ['Merkmal' => 'text', 'A' => 'bool'], [['Merkmal' => 'WLAN', 'A' => 'ja']], ['source_note' => 'Amt <b>X</b>']);
        T::check(str_contains($html, '<th scope="row" class="cms-site-table__cell cms-site-table__cell--primary" data-label="Merkmal" data-col-index="1">WLAN</th>'), 'erste Spalte ist Zeilenkopf');
        T::check(str_contains($html, '<p class="cms-site-table-source">Quelle: Amt &lt;b&gt;X&lt;/b&gt;</p>'), 'Quellenzeile, maskiert');

        $rows = array_map(static fn (int $i): array => ['N' => (string) $i], range(1, 12));
        T::check(str_contains($render('directory', ['N' => 'number'], $rows, ['enable_pagination' => true, 'page_size' => 5]), '&quot;paginationEnabled&quot;:true,&quot;pageSize&quot;:5,'), '„Zeilen pro Seite“ unter 20 wirkt mit Vorlage');
        T::check(!str_contains($render('unbekannt', ['N' => 'number'], $rows), 'cms-site-table-wrap--layout'), 'unbekannte Vorlage: bisheriges Layout');
        foreach (SiteTableLayouts::all() as $key => $layout) {
            $html = $render($key, array_column($layout['columns'], 'type', 'label'), [array_fill_keys(array_column($layout['columns'], 'label'), '1')], $layout['settings']);
            T::same(count($layout['columns']), substr_count($html, 'data-label='), $layout['label'] . ': alle Startspalten');
        }
    });

    T::run('V44-12: Speichern und CSV-Import', static function (): void {
        $db = siteTablesDatabase();
        $module = new TablesModule();
        $columns = [['label' => 'Artikel', 'type' => 'text'], ['label' => 'Preis', 'type' => 'price'], ['label' => 'X', 'type' => 'boese']];
        $post = ['table_name' => 'P', 'columns_json' => json_encode($columns), 'rows_json' => json_encode([['Artikel' => 'Alt', 'Preis' => '1', 'X' => '']]), 'setting_layout_template' => 'products', 'setting_source_note' => ' Eigene <i>Daten</i> '];
        $id = (int) $module->save($post)['id'];
        $table = $module->getEditData($id)['table'];
        T::same(['text', 'price', 'text'], array_column($table['columns'], 'type'), 'Typen gespeichert, unbekannter wird Text');
        T::same(['products', 'Eigene Daten'], [$table['settings']['layout_template'], $table['settings']['source_note']], 'Vorlage und Quelle');
        $module->save(['id' => $id, 'setting_layout_template' => '../x'] + $post);
        $row = $db->get_row('SELECT columns_json, settings_json FROM cms_site_tables WHERE id = ?', [$id]);
        T::check(json_decode($row->settings_json)->layout_template === '' && !str_contains($row->columns_json, 'price'), 'ohne gültige Vorlage keine Typen');

        T::same([['A', 'B'], [['1', ''], ['x;y', '=2']]], \CMS\Services\CsvExchange::parseTable("\xEF\xBB\xBFA;B;\r\n1\r\n\r\n\"x;y\";\"\t=2\";zu viel\r\n", 25, 250), 'CSV: BOM, Leerzeilen, fehlende und überzählige Zellen, Formelschutz');
        T::same([['Größe'], [['Süß']]], \CMS\Services\CsvExchange::parseTable("Gr\xF6\xDFe\nS\xFC\xDF", 25, 250), 'CSV aus Excel (Windows-1252)');
        foreach (['leer' => '', 'zu viele Zeilen' => "A\n1\n2\n3", 'zu viele Spalten' => 'A;B;C'] as $label => $csv) {
            $error = '';
            try {
                \CMS\Services\CsvExchange::parseTable($csv, 2, 2);
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
            T::check($error !== '', 'CSV ' . $label . ': Meldung');
        }
    });
}
