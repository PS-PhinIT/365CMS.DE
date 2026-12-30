<?php
/**
 * Schrittweiser WXR-Import (4.3.0, W4.1, PERF-410-49): `CMS_Importer_Service::start()`/`step()` gegen MariaDB/MySQL mit dem
 * vollständigen Schema (`SchemaManager::getSchemaQueries()`) und den Tabellen des Plugins.
 *
 * Geprüft wird: Schritte enden am Zeitbudget (Testuhr), mindestens ein Eintrag je Schritt, Position und Zähler stehen nach
 * jedem Eintrag im selben Import-Log, Zähler und Meta-Bericht über alle Schritte stimmen mit einem Lauf in einem Stück überein,
 * ein abgeschlossener Import liefert sein Ergebnis erneut, ein zweiter Schritt desselben Imports ist belegt (`busy`),
 * eine geänderte Datei bricht ab, ein abgebrochener Schritt setzt an der gespeicherten Position fort (auch ohne „Duplikate
 * überspringen“ ohne Dublette bei Beiträgen, Seiten und TablePress-Tabellen samt [site-table]-Verweisen, Audit 4.3 REST-06),
 * jeder Eintrag entsteht mit Schlagwörtern, SEO-Metadaten und Zuordnung in einer Transaktion (Audit 4.3 REST-06 B, 4.3.3),
 * und ein zweiter
 * Import derselben Datei überspringt alles. Die Abnahme mit 5.600 Einträgen (`CMS_TEST_IMPORT_ITEMS`, Standard 5600)
 * misst Lesen und Schritte: kein Schritt über dem Budget (Standard 20 s) plus einem Eintrag.
 *
 * Ohne Datenbank laufen nur die Quelltextprüfungen. Aufruf aus dem Repository-Wurzelverzeichnis:
 *   php TESTS/importer-steps/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once __DIR__ . '/lib.php';

use CMS\Database;
use CMS\Hooks;

T::$verbose = in_array('-v', $argv ?? [], true);

/** Uhr für `set_clock()`: jeder Aufruf rückt um `$tick` Sekunden vor. */
final class StepClock
{
    public float $now = 1000.0;

    public function __construct(public float $tick = 1.0)
    {
    }

    public function __invoke(): float
    {
        $this->now += $this->tick;

        return $this->now;
    }
}

/** @return array<string, mixed> */
function importerLogRow(Database $db, int $logId): array
{
    return (array) $db->get_row('SELECT * FROM cms_import_log WHERE id = ?', [$logId]);
}

/** Inhalte, die ein Import angelegt hat (Vergleich zweier Läufe). */
function importerContent(Database $db): array
{
    $posts = $db->get_results('SELECT slug, title, status FROM cms_posts ORDER BY slug') ?? [];
    $pages = $db->get_results('SELECT slug, title, status FROM cms_pages ORDER BY slug') ?? [];
    $comments = (int) $db->get_var('SELECT COUNT(*) FROM cms_comments');

    return [
        'posts' => array_map(static fn (object $r): array => (array) $r, $posts),
        'pages' => array_map(static fn (object $r): array => (array) $r, $pages),
        'comments' => $comments,
        'items' => (int) $db->get_var('SELECT COUNT(*) FROM cms_import_items'),
        'meta' => (int) $db->get_var('SELECT COUNT(*) FROM cms_import_meta'),
    ];
}

const IMPORTER_OPTIONS = ['download_images' => false];

$dbReady = MariaDbTestDatabase::configured();
if (!$dbReady) {
    T::info(MariaDbTestDatabase::skipNotice());
}

T::run('Schritte: Budget, Position im Import-Log, Ergebnis wie in einem Stück', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $xml = importerWxr(40, 6, 3);

    // Vergleich: derselbe Import in einem Stück (import()).
    $db = importerDb();
    [$path, $parsed] = importerFile('stueck.xml', $xml);
    $whole = (new CMS_Importer_Service())->import($parsed, 'stueck.xml', 1, IMPORTER_OPTIONS);
    T::check(!empty($whole['done']) && $whole['total'] === 49, 'import() in einem Stück: alle 49 Einträge (' . json_encode(array_intersect_key($whole, ['total' => 1, 'error' => 1])) . ')');
    $wholeContent = importerContent($db);
    T::check(count($wholeContent['posts']) === 43 && count($wholeContent['pages']) === 6, 'in einem Stück: 40 Beiträge, 3 Termine, 6 Seiten angelegt');
    T::check($wholeContent['comments'] === 13, 'in einem Stück: 13 Kommentare');

    // Schrittweise: Uhr rückt je Abfrage 1 s vor, Budget 3 s → ein paar Einträge je Schritt.
    $db = importerDb();
    [$path, $parsed] = importerFile('schritte.xml', $xml);
    $service = new CMS_Importer_Service();
    $clock = new StepClock(1.0);
    $service->set_clock($clock(...));
    $started = $service->start($parsed, $path, 'schritte.xml', 1, IMPORTER_OPTIONS);
    T::same(['total' => 49, 'position' => 0, 'done' => false], array_intersect_key($started, ['total' => 1, 'position' => 1, 'done' => 1]), 'start(): 49 Einträge, Position 0, nichts importiert');
    $logId = (int) $started['log_id'];
    T::same(0, (int) $db->get_var('SELECT COUNT(*) FROM cms_posts'), 'start() importiert noch nichts');
    $row = importerLogRow($db, $logId);
    T::check((int) $row['items'] === 49 && (int) $row['position'] === 0 && $row['finished_at'] === null, 'Import-Log: items 49, position 0, offen');

    $steps = 0;
    $positions = [];
    do {
        $result = $service->step($parsed, $logId, 3.0);
        $steps++;
        if (empty($result['done'])) {
            $positions[] = $result['position'];
            $row = importerLogRow($db, $logId);
            if ((int) $row['position'] !== $result['position'] || (int) $row['imported'] !== $result['imported']) {
                T::check(false, 'Import-Log nach Schritt ' . $steps . ': position/imported wie die Antwort');
            }
        }
    } while (empty($result['done']) && empty($result['error']) && $steps < 200);
    T::check(empty($result['error']), 'kein Fehler in den Schritten');
    T::check($steps > 5, 'mehrere Schritte (' . $steps . ')');
    $increments = [];
    $prev = 0;
    foreach ($positions as $pos) {
        $increments[] = $pos - $prev;
        $prev = $pos;
    }
    T::check($increments !== [] && max($increments) <= 3 && min($increments) >= 1, 'je Schritt 1 bis 3 Einträge bei 3 s Budget und 1 s je Uhrabfrage (' . implode(',', array_unique($increments)) . ')');

    $comparable = static fn (array $r): array => array_diff_key($r, ['log_id' => 1, 'meta_report' => 1]);
    T::same($comparable($whole), $comparable($result), 'Ergebnis schrittweise = Ergebnis in einem Stück (ohne log_id, Berichtspfad)');
    T::same($wholeContent, importerContent($db), 'angelegte Inhalte, Kommentare, Zuordnungen und Meta-Zeilen gleich');
    $row = importerLogRow($db, $logId);
    T::check($row['finished_at'] !== null && (int) $row['position'] === 49 && (int) $row['total'] === 49 && (int) $row['imported'] === $result['imported'], 'Import-Log abgeschlossen mit Zählern');
    T::check(is_string($result['meta_report']) && $result['meta_report'] !== '' && is_file($result['meta_report']), 'Meta-Bericht am Ende geschrieben');
    $report = (string) @file_get_contents((string) $result['meta_report']);
    T::check(substr_count($report, 'legacy_field_') >= 3, 'Bericht enthält die unbekannten Felder aller Schritte');
    T::same(3, $result['meta_keys'], 'meta_keys: 3 Felder über alle Schritte');

    $again = $service->step($parsed, $logId, 3.0);
    T::same($result, $again, 'abgeschlossener Import: step() liefert das gespeicherte Ergebnis erneut');
    T::same($wholeContent, importerContent($db), '... und importiert nichts doppelt');

    // Zweiter Import derselben Datei (schrittweise) überspringt alles.
    $second = new CMS_Importer_Service();
    $second->set_clock((new StepClock(1.0))(...));
    $s2 = $second->start($parsed, $path, 'schritte.xml', 1, IMPORTER_OPTIONS);
    $guard = 0;
    do {
        $r2 = $second->step($parsed, (int) $s2['log_id'], 3.0);
    } while (empty($r2['done']) && empty($r2['error']) && ++$guard < 500);
    T::check($r2['imported'] === 0 && $r2['skipped'] === 49 && $r2['errors'] === 0, 'zweiter Lauf: 0 importiert, 49 übersprungen (' . $r2['imported'] . '/' . $r2['skipped'] . '/' . $r2['errors'] . ')');
    T::same($wholeContent['posts'], importerContent($db)['posts'], 'zweiter Lauf legt keine Beiträge an');
    T::same(49, array_sum($r2['skip_reasons']), 'Gründe des Überspringens über alle Schritte gezählt (' . json_encode($r2['skip_reasons']) . ')');
});

T::run('Schritte: mindestens ein Eintrag, Budget 0, Filter, Uhr', static function () use ($dbReady): void {
    $service = new CMS_Importer_Service();
    T::same(20.0, $service->step_seconds(), 'Standardbudget 20 s');
    Hooks::addFilter('cms_importer_step_seconds', static fn (): float => 0.2);
    T::same(1.0, $service->step_seconds(), 'Filter unter 1 s: mindestens 1 s');
    Hooks::addFilter('cms_importer_step_seconds', static fn (): float => 45.0, 20);
    T::same(45.0, $service->step_seconds(), 'Filter 45 s');
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    [$path, $parsed] = importerFile('klein.xml', importerWxr(5));
    $clock = new StepClock(100.0); // jede Uhrabfrage überschreitet das Budget
    $service->set_clock($clock(...));
    $s = $service->start($parsed, $path, 'klein.xml', 0, IMPORTER_OPTIONS);
    $r = $service->step($parsed, (int) $s['log_id'], 1.0);
    T::same(1, $r['processed'], 'Budget sofort verbraucht: trotzdem genau ein Eintrag');
    T::same(1, $r['position'], 'Position 1');
    $r = $service->step($parsed, (int) $s['log_id'], 0.0);
    T::check(!empty($r['done']) && $r['total'] === 5, 'Budget 0: Rest in einem Schritt');
    [$pathTypes, $parsedTypes] = importerFile('typen.xml', importerWxr(2, 1, 2));
    $s = $service->start($parsedTypes, $pathTypes, 'typen.xml', 0, ['import_custom_types' => false] + IMPORTER_OPTIONS);
    T::same(3, $s['total'], 'weitere Inhaltstypen aus: 2 Beiträge und 1 Seite in der Liste, 2 Termine nicht');
    $r = $service->step($parsedTypes, (int) $s['log_id'], 0.0);
    T::check(!empty($r['done']) && $r['total'] === 3 && ($r['others_imported'] ?? -1) === 0, 'weitere Inhaltstypen aus: kein Termin importiert');
    $s = $service->start($parsedTypes, $pathTypes, 'typen.xml', 0, IMPORTER_OPTIONS);
    T::same(5, $s['total'], 'weitere Inhaltstypen an (Standard): 5 Einträge');
    $whole = (new CMS_Importer_Service())->import($parsedTypes, 'typen.xml', 0, ['import_custom_types' => false] + IMPORTER_OPTIONS);
    T::same(3, $whole['total'] ?? null, 'import() in einem Stück übernimmt die Optionen (weitere Inhaltstypen aus: 3 Einträge)');
    $service->set_clock(null);
    $s = $service->start($parsed, $path, 'klein.xml', 0, IMPORTER_OPTIONS);
    $r = $service->step($parsed, (int) $s['log_id']);
    T::check(!empty($r['done']), 'echte Uhr, Standardbudget: 5 Einträge in einem Schritt');
    unset($db);
});

T::run('Schritte: belegt, unbekannt, geänderte Datei, Fortsetzen nach Abbruch', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    [$path, $parsed] = importerFile('sperre.xml', importerWxr(12));
    $service = new CMS_Importer_Service();
    $service->set_clock((new StepClock(1.0))(...));
    $s = $service->start($parsed, $path, 'sperre.xml', 0, IMPORTER_OPTIONS);
    $logId = (int) $s['log_id'];

    $held = \CMS\Ops\JobLock::acquire('cms-importer-' . $logId, 600, 'test');
    T::check($held !== null, 'Sperre des Imports im Test gehalten');
    $r = $service->step($parsed, $logId, 3.0);
    T::check(!empty($r['busy']) && !empty($r['error']) && $r['log_id'] === $logId, 'zweiter Schritt während eines laufenden: busy');
    T::same(0, (int) importerLogRow($db, $logId)['position'], 'belegt: Position unverändert');
    $held?->release();
    $r = $service->step($parsed, $logId, 3.0);
    T::check(empty($r['error']) && $r['position'] > 0, 'nach Freigabe läuft der Schritt');

    T::check(!empty($service->step($parsed, 999999, 3.0)['error']), 'unbekannter Import: Fehler');
    T::same(null, $service->step_info(999999), 'step_info: unbekannt = null');
    $info = $service->step_info($logId);
    T::same(['file' => $path, 'filename' => 'sperre.xml', 'position' => $r['position'], 'total' => 12, 'finished' => false], $info, 'step_info: Datei, Name, Position, Anzahl, offen');

    [, $changed] = importerFile('sperre2.xml', importerWxr(13));
    $r2 = $service->step($changed, $logId, 3.0);
    T::check(!empty($r2['error']) && str_contains((string) $r2['error'], 'geändert'), 'geänderte Datei (13 statt 12 Einträge): Fehler');
    T::same($r['position'], (int) importerLogRow($db, $logId)['position'], 'geänderte Datei: Position unverändert');

    // Abbruch mitten im Schritt (Fehler nach dem dritten gespeicherten Zustand): der nächste Schritt setzt dort fort.
    $before = (int) importerLogRow($db, $logId)['position'];
    $db->failOn = ['/UPDATE cms_import_log\s+SET position/'];
    $thrown = false;
    $fresh = new CMS_Importer_Service();
    $fresh->set_clock((new StepClock(1.0))(...));
    try {
        $fresh->step($parsed, $logId, 3.0);
    } catch (\Throwable) {
        $thrown = true;
    }
    $db->failOn = [];
    T::check($thrown, 'Schritt bricht beim Speichern des Zustands ab');
    T::same($before, (int) importerLogRow($db, $logId)['position'], 'Position bleibt beim letzten gespeicherten Stand');
    $resume = new CMS_Importer_Service();
    $resume->set_clock((new StepClock(1.0))(...));
    $guard = 0;
    do {
        $r = $resume->step($parsed, $logId, 3.0);
    } while (empty($r['done']) && empty($r['error']) && ++$guard < 5000);
    T::check(!empty($r['done']) && $r['total'] === 12, 'neue Instanz setzt fort und schließt ab (total 12, ' . ($r['error'] ?? '') . ')');
    T::same(12, (int) $db->get_var('SELECT COUNT(*) FROM cms_posts'), 'jeder Beitrag genau einmal (der abgebrochene Eintrag ist nicht doppelt)');
    // Der Eintrag des abgebrochenen Schritts war schon angelegt, sein Zählerstand aber nicht gespeichert: beim Wiederholen
    // erkennt die Zuordnung ihn als vorhanden.
    T::check($r['imported'] === 11 && $r['skipped'] === 1 && $r['errors'] === 0, 'Zähler: 11 importiert, 1 beim Wiederholen übersprungen (' . $r['imported'] . '/' . $r['skipped'] . '/' . $r['errors'] . ')');
});

T::run('Audit 4.3 REST-06: Fortsetzen nach Abbruch ohne „Duplikate überspringen“ legt keine Dublette an', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $opts = ['download_images' => false, 'skip_duplicates' => false];
    // Abbruch nach dem angelegten Eintrag, aber vor dem Speichern der Position; danach mit neuer Instanz bis zum Ende.
    $abortAndResume = static function (MariaDbTestDatabase $db, string $file, string $xml) use ($opts): array {
        [$path, $parsed] = importerFile($file, $xml);
        $service = new CMS_Importer_Service();
        $service->set_clock((new StepClock(1.0))(...));
        $logId = (int) $service->start($parsed, $path, $file, 0, $opts)['log_id'];
        $service->step($parsed, $logId, 3.0);
        $before = (int) importerLogRow($db, $logId)['position'];
        $db->failOn = ['/UPDATE cms_import_log\s+SET position/'];
        $thrown = false;
        $fresh = new CMS_Importer_Service();
        $fresh->set_clock((new StepClock(1.0))(...));
        try {
            $fresh->step($parsed, $logId, 3.0);
        } catch (\Throwable) {
            $thrown = true;
        }
        $db->failOn = [];
        T::check($thrown, $file . ': Schritt bricht beim Speichern des Zustands ab');
        T::same($before, (int) importerLogRow($db, $logId)['position'], $file . ': Position bleibt beim letzten gespeicherten Stand');
        $resume = new CMS_Importer_Service();
        $resume->set_clock((new StepClock(1.0))(...));
        $guard = 0;
        do {
            $r = $resume->step($parsed, $logId, 3.0);
        } while (empty($r['done']) && empty($r['error']) && ++$guard < 5000);
        T::check(!empty($r['done']), $file . ': Import schließt ab (' . ($r['error'] ?? '') . ')');

        return $r;
    };

    $db = importerDb();
    $r = $abortAndResume($db, 'ohne-dubletten.xml', importerWxr(12));
    T::same(12, (int) $db->get_var('SELECT COUNT(*) FROM cms_posts'), 'Beiträge: jeder genau einmal');
    T::same(0, (int) $db->get_var("SELECT COUNT(*) FROM cms_posts WHERE slug REGEXP '-[0-9]+-[0-9]+$'"), 'Beiträge: kein Slug mit Zählerzusatz (post-4-2)');
    T::same(0, (int) $db->get_var("SELECT COUNT(*) FROM cms_posts p WHERE NOT EXISTS (SELECT 1 FROM cms_import_items i WHERE i.target_type = 'post' AND i.target_id = p.id AND i.target_created = 1)"), 'Beiträge: jeder mit Zuordnung (Aufräumen findet alle)');
    T::check($r['imported'] === 11 && $r['skipped'] === 1 && $r['errors'] === 0, 'Beiträge: 11 importiert, 1 beim Wiederholen übersprungen (' . $r['imported'] . '/' . $r['skipped'] . '/' . $r['errors'] . ')');
    T::same(1, (int) ($r['skip_reasons']['Bereits in diesem Import angelegt'] ?? 0), 'Beiträge: Grund „Bereits in diesem Import angelegt“');
    T::same(4, (int) $db->get_var('SELECT COUNT(*) FROM cms_comments'), 'Kommentare: je Beitrag mit Kommentar genau einer');

    $db = importerDb();
    $r = $abortAndResume($db, 'ohne-dubletten-seiten.xml', importerWxr(0, 6));
    T::same(6, (int) $db->get_var('SELECT COUNT(*) FROM cms_pages'), 'Seiten: jede genau einmal');
    T::same(0, (int) $db->get_var("SELECT COUNT(*) FROM cms_pages WHERE slug REGEXP '-[0-9]+-[0-9]+$'"), 'Seiten: kein Slug mit Zählerzusatz');
    T::check($r['imported'] === 5 && $r['skipped'] === 1 && $r['errors'] === 0, 'Seiten: 5 importiert, 1 beim Wiederholen übersprungen (' . $r['imported'] . '/' . $r['skipped'] . '/' . $r['errors'] . ')');

    // Audit 4.3 REST-06: TablePress-Tabellen stehen in der Liste vor den Beiträgen; der Abbruch trifft also eine Tabelle. Jeder
    // Beitrag verweist mit [table id="k" /] auf eine Tabelle und muss nach dem Fortsetzen auf die zuerst angelegte zeigen.
    $db = importerDb();
    $xml = importerWxr(0);
    $tables = '';
    $posts = '';
    for ($k = 1; $k <= 4; $k++) {
        $tables .= '<item><title><![CDATA[Tabelle ' . $k . ']]></title><link>https://wp.example.test/?tablepress_table=' . $k . '</link>'
            . '<dc:creator><![CDATA[redaktion]]></dc:creator><guid isPermaLink="false">https://wp.example.test/?p=' . (500 + $k) . '</guid>'
            . '<description></description><content:encoded><![CDATA[[["Name","Wert"],["Zeile ' . $k . '","' . $k . '"]]' . "\n" . ']]></content:encoded>'
            . '<excerpt:encoded><![CDATA[]]></excerpt:encoded><wp:post_id>' . (500 + $k) . '</wp:post_id>'
            . '<wp:post_date><![CDATA[2025-01-0' . $k . ' 10:00:00]]></wp:post_date><wp:post_date_gmt><![CDATA[2025-01-0' . $k . ' 10:00:00]]></wp:post_date_gmt>'
            . '<wp:post_name><![CDATA[tabelle-' . $k . ']]></wp:post_name><wp:status><![CDATA[publish]]></wp:status><wp:post_parent>0</wp:post_parent>'
            . '<wp:menu_order>0</wp:menu_order><wp:post_type><![CDATA[tablepress_table]]></wp:post_type><wp:post_password><![CDATA[]]></wp:post_password>'
            . '<wp:postmeta><wp:meta_key><![CDATA[_tablepress_table_options]]></wp:meta_key><wp:meta_value><![CDATA[{"table_head":true}]]></wp:meta_value></wp:postmeta>'
            . '<wp:postmeta><wp:meta_key><![CDATA[_tablepress_export_table_id]]></wp:meta_key><wp:meta_value><![CDATA[' . $k . ']]></wp:meta_value></wp:postmeta>'
            . "</item>\n";
        $posts .= '<item><title><![CDATA[Mit Tabelle ' . $k . ']]></title><link>https://wp.example.test/?p=' . (600 + $k) . '</link>'
            . '<dc:creator><![CDATA[redaktion]]></dc:creator><guid isPermaLink="false">https://wp.example.test/?p=' . (600 + $k) . '</guid>'
            . '<description></description><content:encoded><![CDATA[<p>Vor der Tabelle.</p>' . "\n\n" . '[table id="' . $k . '" /]' . "\n\n" . '<p>Danach.</p>]]></content:encoded>'
            . '<excerpt:encoded><![CDATA[]]></excerpt:encoded><wp:post_id>' . (600 + $k) . '</wp:post_id>'
            . '<wp:post_date><![CDATA[2025-02-0' . $k . ' 10:00:00]]></wp:post_date><wp:post_date_gmt><![CDATA[2025-02-0' . $k . ' 10:00:00]]></wp:post_date_gmt>'
            . '<wp:post_name><![CDATA[mit-tabelle-' . $k . ']]></wp:post_name><wp:status><![CDATA[publish]]></wp:status><wp:post_parent>0</wp:post_parent>'
            . '<wp:menu_order>0</wp:menu_order><wp:post_type><![CDATA[post]]></wp:post_type><wp:post_password><![CDATA[]]></wp:post_password>'
            . "</item>\n";
    }
    $r = $abortAndResume($db, 'ohne-dubletten-tabellen.xml', str_replace('</channel>', $tables . $posts . '</channel>', $xml));
    T::same(['Tabelle 1', 'Tabelle 2', 'Tabelle 3', 'Tabelle 4'], array_map(static fn (object $row): string => (string) $row->table_name, $db->get_results('SELECT table_name FROM cms_site_tables ORDER BY table_name') ?? []), 'Tabellen: jede genau einmal');
    T::check($r['imported'] === 7 && $r['skipped'] === 1 && $r['errors'] === 0, 'Tabellen: 7 importiert (3 Tabellen, 4 Beiträge), 1 beim Wiederholen übersprungen (' . $r['imported'] . '/' . $r['skipped'] . '/' . $r['errors'] . ')');
    T::same(['Bereits in diesem Import angelegt' => 1], $r['skip_reasons'] ?? null, 'Tabellen: Grund „Bereits in diesem Import angelegt“');
    $original = [];
    foreach ($db->get_results('SELECT MIN(id) AS id, table_name FROM cms_site_tables GROUP BY table_name') ?? [] as $row) {
        $original[(int) substr((string) $row->table_name, strlen('Tabelle '))] = (int) $row->id;
    }
    $mapped = [];
    foreach ($db->get_results("SELECT source_reference, target_id FROM cms_import_items WHERE target_type = 'site_table' AND target_created = 1") ?? [] as $row) {
        $mapped[(int) $row->source_reference] = (int) $row->target_id;
    }
    ksort($mapped);
    ksort($original);
    T::same($original, $mapped, 'Tabellen: Zuordnung zeigt auf die zuerst angelegte Tabelle');
    $resolved = [];
    foreach ($db->get_results("SELECT slug, content FROM cms_posts WHERE slug LIKE 'mit-tabelle-%' ORDER BY slug") ?? [] as $row) {
        $resolved[(int) substr((string) $row->slug, strlen('mit-tabelle-'))] = preg_match('/\[site-table id=(?:&quot;|\\\\?")(\d+)(?:&quot;|\\\\?")\]/', (string) $row->content, $m) === 1 ? (int) $m[1] : 0;
    }
    ksort($resolved);
    T::same($original, $resolved, 'Beiträge: [site-table id] verweist auf die zuerst angelegte Tabelle (auch für die beim Fortsetzen übersprungene)');
});

T::run('Audit 4.3 REST-06 (B): Inhalt, Metadaten und Zuordnung je Eintrag in einer Transaktion', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $opts = ['download_images' => false, 'skip_duplicates' => false];
    $count = static fn (MariaDbTestDatabase $db, string $sql): int => (int) $db->get_var($sql);
    $start = static function (string $file, string $xml, array $options) : array {
        [$path, $parsed] = importerFile($file, $xml);
        $service = new CMS_Importer_Service();
        $service->set_clock((new StepClock(1.0))(...));
        $logId = (int) $service->start($parsed, $path, $file, 0, $options)['log_id'];

        return [$parsed, $logId];
    };
    $finish = static function (array $parsed, int $logId): array {
        $service = new CMS_Importer_Service();
        $service->set_clock((new StepClock(1.0))(...));
        $guard = 0;
        do {
            $r = $service->step($parsed, $logId, 3.0);
        } while (empty($r['done']) && empty($r['error']) && ++$guard < 5000);

        return $r;
    };
    $leftovers = static fn (MariaDbTestDatabase $db, string $type): array => [
        $count($db, 'SELECT COUNT(*) FROM cms_' . $type . 's'),
        $count($db, 'SELECT COUNT(*) FROM cms_import_items'),
        $count($db, 'SELECT COUNT(*) FROM cms_post_tag_rel'),
        $count($db, "SELECT COUNT(*) FROM cms_seo_meta WHERE content_type = '" . $type . "'"),
    ];
    $mappingInsert = '/INSERT INTO `cms_import_items`/';

    // (a) Harter Abbruch (Fatal Error) zwischen Beitrag und Zuordnung: nichts bleibt, Fortsetzen legt jeden Beitrag einmal an.
    $db = importerDb();
    [$parsed, $logId] = $start('atomar.xml', importerWxr(3), $opts);
    $db->throwOn = [$mappingInsert => new \Error('Testabbruch')];
    $thrown = false;
    try {
        $aborted = new CMS_Importer_Service();
        $aborted->set_clock((new StepClock(1.0))(...));
        $aborted->step($parsed, $logId, 0.0);
    } catch (\Error) {
        $thrown = true;
    }
    $db->throwOn = [];
    T::check($thrown, 'Schritt bricht beim Speichern der Zuordnung hart ab');
    T::same([0, 0, 0, 0], $leftovers($db, 'post'), 'nach dem Abbruch: kein Beitrag, keine Zuordnung, keine Schlagwort-Zuordnung, keine SEO-Metadaten');
    $r = $finish($parsed, $logId);
    T::same(3, $count($db, 'SELECT COUNT(*) FROM cms_posts'), 'Fortsetzen: drei Beiträge');
    T::same(0, $count($db, "SELECT COUNT(*) FROM cms_posts WHERE slug REGEXP '-[0-9]+-[0-9]+$'"), 'Fortsetzen: kein Slug mit Zählerzusatz (post-1-2)');
    T::same(0, $count($db, "SELECT COUNT(*) FROM cms_posts p WHERE NOT EXISTS (SELECT 1 FROM cms_import_items i WHERE i.target_type = 'post' AND i.target_id = p.id AND i.target_created = 1)"), 'Fortsetzen: jeder Beitrag mit Zuordnung');
    T::same([3, 0, 0], [$r['imported'] ?? null, $r['skipped'] ?? null, $r['errors'] ?? null], 'Fortsetzen: 3 importiert, nichts übersprungen, keine Fehler');

    // (f) Beitrag und Zuordnung liefen in derselben Transaktion, ohne DDL darin; (g) davor eine Anweisung über Database
    // (Verbindungsprüfung vor BEGIN, außerhalb der Transaktion).
    $postInsert = null;
    foreach ($db->log as $i => $sql) {
        if (preg_match('/INSERT INTO `cms_posts`/', $sql) === 1) {
            $postInsert = $i;
        }
    }
    $mapping = null;
    foreach ($db->log as $i => $sql) {
        if ($postInsert !== null && $i > $postInsert && preg_match($mappingInsert, $sql) === 1) {
            $mapping = $i;
            break;
        }
    }
    T::check($postInsert !== null && $mapping !== null && $db->txAt($postInsert) && $db->txAt($mapping), 'Beitrag und Zuordnung innerhalb einer Transaktion');
    T::check($postInsert !== null && trim($db->log[$postInsert - 1] ?? '') === 'SELECT 1' && !$db->txAt($postInsert - 1), 'vor BEGIN eine Anweisung über Database außerhalb der Transaktion (Verbindungsprüfung)');
    $ddlInTx = array_values(array_filter(array_keys($db->log), static fn (int $i): bool => $db->txAt($i) && preg_match('/^\s*(ALTER|CREATE|DROP|SHOW|TRUNCATE|RENAME)\b/i', $db->log[$i]) === 1));
    T::same([], array_map(static fn (int $i): string => $db->log[$i], $ddlInTx), 'keine Schemaanweisung innerhalb einer Transaktion (beendete sie implizit)');

    // (b) Fehler beim Speichern der Zuordnung: Beitrag zurückgenommen, als Fehler gezählt, nicht als importiert.
    $db = importerDb();
    [$parsed, $logId] = $start('atomar-b.xml', importerWxr(3), $opts);
    $db->failOn = [$mappingInsert];
    $one = new CMS_Importer_Service();
    $one->set_clock((new StepClock(1.0))(...));
    $r = $one->step($parsed, $logId, 0.5);
    $db->failOn = [];
    T::same([1, 0, 1], [$r['position'] ?? null, $r['imported'] ?? null, $r['errors'] ?? null], 'Zuordnung scheitert: Eintrag verarbeitet, 0 importiert, 1 Fehler');
    T::same([0, 0, 0, 0], $leftovers($db, 'post'), 'Zuordnung scheitert: Beitrag, Schlagwörter und SEO-Metadaten zurückgenommen');
    $finish($parsed, $logId);
    T::same([2, 0], [$count($db, 'SELECT COUNT(*) FROM cms_posts'), $count($db, "SELECT COUNT(*) FROM cms_posts p WHERE NOT EXISTS (SELECT 1 FROM cms_import_items i WHERE i.target_type = 'post' AND i.target_id = p.id)")], 'übrige Beiträge mit Zuordnung angelegt');

    // (c) Seiten.
    $db = importerDb();
    [$parsed, $logId] = $start('atomar-c.xml', importerWxr(0, 2), $opts);
    $db->failOn = [$mappingInsert];
    $one = new CMS_Importer_Service();
    $one->set_clock((new StepClock(1.0))(...));
    $r = $one->step($parsed, $logId, 0.5);
    $db->failOn = [];
    T::same([0, 1], [$r['imported'] ?? null, $r['errors'] ?? null], 'Seite: Zuordnung scheitert, 1 Fehler');
    $left = $leftovers($db, 'page');
    T::same([0, 0, 0], [$left[0], $left[1], $left[3]], 'Seite, SEO-Metadaten und Zuordnung zurückgenommen');

    // (d) TablePress-Tabelle.
    $db = importerDb();
    $table = '<item><title><![CDATA[Tabelle 1]]></title><link>https://wp.example.test/?tablepress_table=1</link>'
        . '<dc:creator><![CDATA[redaktion]]></dc:creator><guid isPermaLink="false">https://wp.example.test/?p=501</guid>'
        . '<description></description><content:encoded><![CDATA[[["Name","Wert"],["Zeile 1","1"]]' . "\n" . ']]></content:encoded>'
        . '<excerpt:encoded><![CDATA[]]></excerpt:encoded><wp:post_id>501</wp:post_id>'
        . '<wp:post_date><![CDATA[2025-01-01 10:00:00]]></wp:post_date><wp:post_date_gmt><![CDATA[2025-01-01 10:00:00]]></wp:post_date_gmt>'
        . '<wp:post_name><![CDATA[tabelle-1]]></wp:post_name><wp:status><![CDATA[publish]]></wp:status><wp:post_parent>0</wp:post_parent>'
        . '<wp:menu_order>0</wp:menu_order><wp:post_type><![CDATA[tablepress_table]]></wp:post_type><wp:post_password><![CDATA[]]></wp:post_password>'
        . '<wp:postmeta><wp:meta_key><![CDATA[_tablepress_export_table_id]]></wp:meta_key><wp:meta_value><![CDATA[1]]></wp:meta_value></wp:postmeta>'
        . "</item>\n";
    [$parsed, $logId] = $start('atomar-d.xml', str_replace('</channel>', $table . '</channel>', importerWxr(0)), $opts);
    $db->failOn = [$mappingInsert];
    $r = $finish($parsed, $logId);
    $db->failOn = [];
    T::same([0, 0, 0, 1], [$count($db, 'SELECT COUNT(*) FROM cms_site_tables'), $count($db, 'SELECT COUNT(*) FROM cms_import_items'), $r['imported'] ?? null, $r['errors'] ?? null], 'Tabelle: Zuordnung scheitert, Tabelle zurückgenommen, 1 Fehler');

    // (e) Kommentare: Der erste Lauf legt den Kommentar nicht an; im zweiten Lauf (Beiträge über die Zuordnung übersprungen)
    // scheitert nur die Zuordnung des Kommentars. Der Kommentar bleibt nicht ohne Zuordnung stehen, der dritte Lauf legt ihn
    // genau einmal an.
    $db = importerDb();
    $xml = importerWxr(3);
    $db->failOn = ['/INSERT INTO `cms_comments`/'];
    $finish(...$start('kommentar.xml', $xml, $opts));
    $db->failOn = [];
    T::same([3, 0], [$count($db, 'SELECT COUNT(*) FROM cms_posts'), $count($db, 'SELECT COUNT(*) FROM cms_comments')], 'erster Lauf: drei Beiträge, Kommentar gescheitert');
    $withDuplicates = ['download_images' => false, 'skip_duplicates' => true];
    $db->failOn = [$mappingInsert];
    $r = $finish(...$start('kommentar.xml', $xml, $withDuplicates));
    $db->failOn = [];
    T::same([0, 1], [$count($db, 'SELECT COUNT(*) FROM cms_comments'), $r['errors'] ?? null], 'zweiter Lauf: Zuordnung des Kommentars scheitert, Kommentar zurückgenommen, 1 Fehler');
    $finish(...$start('kommentar.xml', $xml, $withDuplicates));
    T::same([1, 1], [$count($db, 'SELECT COUNT(*) FROM cms_comments'), $count($db, "SELECT COUNT(*) FROM cms_import_items WHERE target_type = 'comment'")], 'dritter Lauf: Kommentar genau einmal, mit Zuordnung');
    // Zieladresse des Kommentars: ?comment=<id> lässt die Beitragsseite die Kommentarseite wählen, auf der er steht (ab Position 51
    // nicht mehr Seite 1); nur „#comment-<id>“ landete oben auf Seite 1.
    $commentId = (int) $db->get_var('SELECT id FROM cms_comments LIMIT 1');
    $commentTarget = (string) $db->get_var("SELECT target_url FROM cms_import_items WHERE target_type = 'comment'");
    T::check($commentId > 0 && str_ends_with($commentTarget, '?comment=' . $commentId . '#comment-' . $commentId) && substr_count($commentTarget, '?') === 1, 'Kommentar-Ziel: Beitragsadresse mit ?comment=<id>#comment-<id>', $commentTarget);
});

T::run('Oberfläche: importer.js sendet weiter, wartet bei busy, wiederholt Fehler (Browser)', static function (): void {
    $js = ABSPATH . 'plugins/cms-importer/assets/js/importer.js';
    $source = (string) file_get_contents($js);
    T::check(str_contains($source, "fd.append('cms_action', 'cms_importer_import_step');") && str_contains($source, 'result.done === false && result.log_id'), 'Quelltext: Schritt-Aktion und Bedingung done === false');
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    $probe = $node !== '' ? trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) : '';
    if ($probe !== 'ok') {
        T::info('Browserteil übersprungen: node mit playwright nicht verfügbar');

        return;
    }
    $out = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/ui.cjs') . ' ' . escapeshellarg($js) . ' 2>&1'), true);
    if (!T::check(is_array($out) && !isset($out['exception']), 'Browserlauf ohne Ausnahme', is_array($out) ? (string) ($out['exception'] ?? '') : 'keine JSON-Ausgabe')) {
        return;
    }
    $actions = static fn (array $case): array => array_map(static fn (array $r): string => $r['action'] . ($r['log_id'] !== null ? '#' . $r['log_id'] : ''), $case['requests']);
    $nonces = static fn (array $case): array => array_values(array_unique(array_map(static fn (array $r): ?string => $r['nonce'], $case['requests'])));
    $step = 'cms_importer_import_step#7';

    $ok = $out['ok'];
    T::same(array_merge(['cms_importer_folder_import'], array_fill(0, 8, $step)), $actions($ok), 'Erfolg: Import, dann 8 Schritte (busy, 502, Netzfehler, 10, 503, Netzfehler, 20, fertig; Fehlerzähler nach Fortschritt wieder 0)');
    T::same(['N-123'], $nonces($ok), 'jeder Schritt mit der Nonce des Formulars');
    $waits = array_map(static fn (int $ms): bool => $ms >= 3000, $ok['gaps']);
    T::check($waits === [false, true, true, true, false, true, true, false], 'Wartezeit 3 s nach busy und Fehlern, sofort nach Fortschritt (' . implode(',', $ok['gaps']) . ' ms)');
    T::same(['Importiere… 0 von 30 Einträgen', 'Importiere… 10 von 30 Einträgen', 'Importiere… 20 von 30 Einträgen'], $ok['labels'], 'Fortschrittsanzeige: Position von Gesamt');
    T::same([['text' => 'Import abgeschlossen: 30 importiert, 0 übersprungen, 0 Fehler.', 'className' => 'ci-notice ci-notice--success']], $ok['notices'], 'Erfolg: ein Abschlusshinweis');
    T::check($ok['progressHidden'] === true && $ok['reloaded'] === true, 'Erfolg: Fortschritt ausgeblendet, Seite neu geladen');
    T::check(in_array(true, array_map(static fn (string $l): bool => str_contains($l, 'Import abgeschlossen: 30 importiert'), $ok['console']), true), 'Zusammenfassung des letzten Schritts protokolliert');

    $fail = $out['fail'];
    T::same(array_merge(['cms_importer_folder_import'], array_fill(0, 4, $step)), $actions($fail), 'Fehler: ein Schritt und drei Wiederholungen, dann Schluss');
    T::same([['text' => 'Import bei 0 von 30 Einträgen unterbrochen (HTTP 504). Fortsetzen im Import-Protokoll; ein erneuter Import derselben Datei überspringt bereits importierte Einträge.', 'className' => 'ci-notice ci-notice--error']], $fail['notices'], 'Fehler: Fehlerhinweis nennt Stand und Ausweg');
    T::check($fail['reloaded'] === false && $fail['progressHidden'] === true, 'Fehler: kein Neuladen, Fortschritt ausgeblendet');
    T::check(in_array(true, array_map(static fn (string $l): bool => str_contains($l, 'Import bei 0 von 30 Einträgen unterbrochen'), $fail['console']), true), 'Fehler: Stand protokolliert');

    $error = $out['error'];
    T::same(['cms_importer_folder_import', $step, $step], $actions($error), 'Fehlermeldung des Servers (geänderte Datei): keine Wiederholung');
    T::check($error['reloaded'] === false && in_array(true, array_map(static fn (string $l): bool => str_contains($l, 'geändert'), $error['console']), true), 'Fehlermeldung protokolliert, kein Neuladen');
});

T::run('Admin: Fortsetzen über continue_import() (AJAX und Formular)', static function () use ($dbReady): void {
    require_once ABSPATH . 'plugins/cms-importer/includes/class-admin.php';
    $admin = CMS_Importer_Admin::instance();
    $call = static fn (string $method, mixed ...$args): array => (new ReflectionMethod($admin, $method))->invoke($admin, ...$args);

    [$msg, $type, $result] = $call('import_step_response', ['done' => false, 'log_id' => 4, 'position' => 120, 'total' => 5600, 'imported' => 100, 'skipped' => 15, 'errors' => 5]);
    T::same('info', $type, 'Zwischenstand: Typ info');
    T::same('Import läuft: 120 von 5600 Einträgen verarbeitet (100 importiert, 15 übersprungen, 5 Fehler). Der nächste Schritt startet automatisch.', $msg, 'Zwischenstand: Meldung mit Position und Zählern');
    T::same(4, $result['log_id'], 'Zwischenstand: Ergebnis mit log_id');
    T::same(['Kein Import angegeben.', 'error', null], $call('continue_import', 0), 'log_id 0: Fehler');
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    T::check(str_contains($call('continue_import', 4711)[0], 'gibt es nicht'), 'unbekannter Import: Fehler');

    [$path, $parsed] = importerFile('admin.xml', importerWxr(6));
    $service = new CMS_Importer_Service();
    $logId = (int) $service->start($parsed, $path, 'admin.xml', 0, IMPORTER_OPTIONS)['log_id'];
    [$msg, $type, $result] = $call('continue_import', $logId);
    T::check($type === 'success' && str_starts_with($msg, 'Import abgeschlossen: 6 importiert') && !empty($result['done']), 'continue_import(): liest die Datei aus dem Import-Log und schließt ab (' . $msg . ')');
    T::check(str_contains((string) ($result['meta_report_download_url'] ?? ''), 'log_id=' . $logId), 'Abschluss mit Bericht-Link');
    unlink($path);
    [$msg2, $type2, $result2] = $call('continue_import', $logId);
    T::check($type2 === 'success' && ($result2['imported'] ?? null) === 6, 'abgeschlossen: Ergebnis erneut, auch ohne Datei');

    // Datei weg vor dem Abschluss.
    [$path, $parsed] = importerFile('weg.xml', importerWxr(4));
    $logId = (int) $service->start($parsed, $path, 'weg.xml', 0, IMPORTER_OPTIONS)['log_id'];
    unlink($path);
    T::check(str_contains($call('continue_import', $logId)[0], 'nicht mehr vorhanden'), 'Datei gelöscht: Fehler statt Import');

    // Datei zwischen zwei Schritten geleert: Prüfung der Importdatei wie beim Start.
    [$path, $parsed] = importerFile('leer.xml', importerWxr(4));
    $logId = (int) $service->start($parsed, $path, 'leer.xml', 0, IMPORTER_OPTIONS)['log_id'];
    file_put_contents($path, '');
    [$msg, $type] = $call('continue_import', $logId);
    T::check($type === 'error' && str_contains($msg, 'leer oder beschädigt'), 'geleerte Datei: Prüfung wie beim Start (' . $msg . ')');

    // Pfad außerhalb der Import-Ordner (manipulierter Zustand): wird nicht gelesen.
    $outside = sys_get_temp_dir() . '/cms-importer-outside-' . getmypid() . '.xml';
    file_put_contents($outside, importerWxr(4));
    $parsedOutside = (new CMS_Importer_XML_Parser())->parse($outside);
    $logId = (int) $service->start($parsedOutside, $outside, 'outside.xml', 0, IMPORTER_OPTIONS)['log_id'];
    [$msg, $type] = $call('continue_import', $logId);
    @unlink($outside);
    T::check($type === 'error' && str_contains($msg, 'nicht mehr vorhanden'), 'Pfad außerhalb von uploads/import: abgelehnt');
    T::same(0, (int) importerLogRow($db, $logId)['position'], '... und nichts importiert');

    // Pfad mit ../ aus dem Import-Ordner hinaus.
    file_put_contents(UPLOAD_PATH . 'flucht.xml', importerWxr(4));
    $logId = (int) $service->start($parsedOutside, UPLOAD_PATH . 'import/../flucht.xml', 'flucht.xml', 0, IMPORTER_OPTIONS)['log_id'];
    T::same('error', $call('continue_import', $logId)[1], 'Pfad mit ../ aus dem Import-Ordner: abgelehnt');
});

T::run('Bilder: nach der harten Grenze des Schritts bleiben sie extern verlinkt', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    importerDb();
    $xml = str_replace('<p>Zweiter Absatz.</p>', '<p><img src="https://bilder.invalid/foto.jpg" alt=""></p>', importerWxr(3));
    [$path, $parsed] = importerFile('bilder.xml', $xml);
    $service = new CMS_Importer_Service();
    $service->set_clock((new StepClock(100.0))(...)); // jede Uhrabfrage liegt hinter beiden Grenzen
    $s = $service->start($parsed, $path, 'bilder.xml', 0, ['download_images' => true]);
    $guard = 0;
    do {
        $r = $service->step($parsed, (int) $s['log_id'], 1.0);
    } while (empty($r['done']) && empty($r['error']) && ++$guard < 50);
    T::check(!empty($r['done']) && $r['imported'] === 3, 'drei Beiträge importiert, je Schritt einer');
    T::same(3, $r['images_deferred'], 'alle drei Bilder zurückgestellt, kein Abruf (harte Grenze = 2 × Budget überschritten)');
    T::same(0, $r['images_downloaded'], 'nichts heruntergeladen');

    // Gestörter Host über Schritte hinweg: zwei Fehlschläge (je ein Eintrag und Schritt), danach wird der Host übersprungen.
    importerDb();
    $xml = str_replace('<p>Zweiter Absatz.</p>', '<p><img src="https://kaputt.invalid/foto.jpg" alt=""></p>', importerWxr(3));
    [$path, $parsed] = importerFile('host.xml', $xml);
    $service = new CMS_Importer_Service();
    $service->set_clock((new StepClock(0.6))(...)); // ein Eintrag je Schritt, harte Grenze nicht erreicht
    $s = $service->start($parsed, $path, 'host.xml', 0, ['download_images' => true]);
    $steps = 0;
    do {
        $r = $service->step($parsed, (int) $s['log_id'], 1.0);
        $steps++;
    } while (empty($r['done']) && empty($r['error']) && $steps < 50);
    T::same(3, $steps, 'drei Schritte zu je einem Eintrag');
    T::same(1, $r['images_deferred'], 'dritter Schritt: Host nach zwei Fehlschlägen übersprungen (Zähler je Host über Schritte erhalten)');
    T::same(0, $r['images_downloaded'], 'nichts heruntergeladen');
});

T::run('Import-Protokoll: Stand und Fortsetzen für offene Imports', static function (): void {
    $render = static function (array $log_entries): string {
        $message = null;
        $nonce_download = 'D';
        $nonce_cleanup = 'C';
        $nonce_continue = 'N-FORT';
        $cleanup_stats = [];
        ob_start();
        include ABSPATH . 'plugins/cms-importer/admin/log.php';

        return (string) ob_get_clean();
    };
    $base = ['filename' => 'a.xml', 'import_type' => 'mixed', 'total' => 3, 'imported' => 3, 'skipped' => 0, 'errors' => 0, 'images_downloaded' => 0, 'started_at' => '2026-12-01 10:00:00', 'meta_report_path' => null];
    $html = $render([(object) ($base + ['id' => 7, 'finished_at' => null, 'position' => 3, 'items' => 10])]);
    T::check(str_contains($html, 'Bei 3 von 10'), 'offener schrittweiser Import: Stand „Bei 3 von 10“');
    T::check(preg_match('#<form method="post" action="/admin/plugins/cms-importer/cms-importer-import"[^>]*>\s*<input type="hidden" name="_nonce" value="N-FORT">\s*<input type="hidden" name="continue_log_id" value="7">#', $html) === 1, 'Formular „Fortsetzen“ mit Nonce und Import-ID auf die Import-Seite');
    $html = $render([(object) ($base + ['id' => 8, 'finished_at' => null, 'position' => 0, 'items' => 0])]);
    T::check(str_contains($html, 'Läuft…') && !str_contains($html, 'continue_log_id'), 'Import ohne Schritte (vor 4.3.0): „Läuft…“, kein Fortsetzen');
    $html = $render([(object) ($base + ['id' => 9, 'finished_at' => '2026-12-01 10:05:00', 'position' => 10, 'items' => 10])]);
    T::check(str_contains($html, '2026-12-01 10:05') && !str_contains($html, 'continue_log_id'), 'abgeschlossen: Ende statt Fortsetzen');

    $page = (string) file_get_contents(ABSPATH . 'plugins/cms-importer/admin/page.php');
    T::check(str_contains($page, "isset(\$result['done']) && !\$result['done'] && !empty(\$result['log_id'])") && str_contains($page, 'name="continue_log_id"'), 'Import-Seite ohne JavaScript: Knopf „Import fortsetzen“');
    $admin = (string) file_get_contents(ABSPATH . 'plugins/cms-importer/includes/class-admin.php');
    T::check(str_contains($admin, "case 'cms_importer_import_step':\n                    \$this->handle_ajax_import_step();"), 'AJAX-Aktion cms_importer_import_step registriert');
    T::check(str_contains($admin, "['success' => false, 'error' => \$message, 'busy' => !empty(\$result['busy'])]"), 'AJAX-Schritt meldet busy an die Oberfläche');
    T::check(str_contains($admin, "} elseif (isset(\$_POST['continue_log_id'])) {\n                [\$message, \$msg_type, \$result] = \$this->is_valid_request_token((string) (\$_POST['_nonce'] ?? ''), 'cms-importer-upload')"), 'Formular-Fortsetzen prüft die Nonce');
});

T::run('Tabelle von vor 4.3.0: Spalten werden ergänzt', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    $db->getPdo()->exec('ALTER TABLE cms_import_log DROP COLUMN position, DROP COLUMN items, DROP COLUMN state_json');
    $service = new CMS_Importer_Service();
    T::same(null, $service->step_info(1), 'ohne Spalten: step_info null statt Ausnahme');
    CMS_Importer_DB::create_tables();
    $cols = array_map(static fn (object $c): string => $c->Field, $db->get_results('SHOW COLUMNS FROM cms_import_log') ?? []);
    T::check(in_array('position', $cols, true) && in_array('items', $cols, true) && in_array('state_json', $cols, true), 'create_tables(): position, items, state_json ergänzt');
    CMS_Importer_DB::create_tables();
    T::check(true, 'zweiter Aufruf ohne Fehler');
});

// Audit 4.3.6 (AP-436-16): Bereinigung, Dateierkennung, Schemastand, Schritt-Import unter der Sperre.
require __DIR__ . '/audit436.php';

T::run('Abnahme: ' . ((int) (getenv('CMS_TEST_IMPORT_ITEMS') ?: 5600)) . ' Einträge in Schritten, zweiter Lauf überspringt alles', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $n = (int) (getenv('CMS_TEST_IMPORT_ITEMS') ?: 5600);
    $budget = (float) (getenv('CMS_TEST_IMPORT_BUDGET') ?: 20);
    $db = importerDb();
    $posts = (int) round($n * 0.9);
    $t = microtime(true);
    [$path, $parsed] = importerFile('gross.xml', importerWxr($posts, $n - $posts));
    $parseSeconds = microtime(true) - $t;
    T::info(sprintf('%d Einträge, Datei %.1f MB, Lesen %.2f s', $n, filesize($path) / 1048576, $parseSeconds));

    $run = static function () use ($parsed, $path, $budget, $parseSeconds): array {
        $service = new CMS_Importer_Service();
        $s = $service->start($parsed, $path, 'gross.xml', 1, IMPORTER_OPTIONS);
        $times = [];
        $guard = 0;
        do {
            $t = microtime(true);
            $r = $service->step($parsed, (int) $s['log_id'], $budget);
            $times[] = microtime(true) - $t;
        } while (empty($r['done']) && empty($r['error']) && ++$guard < 5000);

        return [$r, $times];
    };
    [$first, $times] = $run();
    T::check(empty($first['error']) && $first['total'] === $n, 'erster Lauf: alle ' . $n . ' Einträge (' . ($first['error'] ?? '') . ')');
    T::check($first['imported'] === $n && $first['errors'] === 0, 'erster Lauf: ' . $first['imported'] . ' importiert, ' . $first['errors'] . ' Fehler');
    T::info(sprintf('erster Lauf: %d Schritte, längster %.2f s, gesamt %.1f s (je Schritt kommt das Lesen der Datei, %.2f s, hinzu)', count($times), max($times), array_sum($times), $parseSeconds));
    T::check(max($times) < $budget + 5, sprintf('kein Schritt deutlich über dem Budget (%.2f s bei %.0f s)', max($times), $budget));
    [$second, $times2] = $run();
    T::check($second['imported'] === 0 && $second['skipped'] === $n && $second['errors'] === 0, 'zweiter Lauf: alle ' . $n . ' übersprungen (' . $second['imported'] . '/' . $second['skipped'] . '/' . $second['errors'] . ')');
    T::info(sprintf('zweiter Lauf: %d Schritte, längster %.2f s, gesamt %.1f s', count($times2), max($times2), array_sum($times2)));
    T::same($posts, (int) $db->get_var('SELECT COUNT(*) FROM cms_posts'), 'Beiträge genau einmal angelegt');
});

T::finish();
