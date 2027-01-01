<?php
/**
 * Audit 4.3.6, Paket AP-436-16 (Plugin cms-importer): Bereinigung, Dateierkennung, Schemastand und Schritt-Import.
 * Eingebunden von `run.php` (gemeinsame Umgebung aus `lib.php`, Datenbank wie dort).
 *
 *  - AIHUB-01  „Nur Tabellen löschen“ entfernt nur importierte Tabellen; Hub-Sites, angelegte und kopierte Tabellen bleiben,
 *              der ID-Zähler von site_tables wird nicht zurückgesetzt, der Dialog nennt die Anzahl.
 *  - AIHUB-03  cms_init führt bei gespeichertem Schemastand kein CREATE TABLE, ALTER oder SHOW COLUMNS aus.
 *  - AIHUB-04  WXR mit frühem Inline-SVG (libmagic: image/svg+xml) wird angenommen, echte SVG mit Endung .xml nicht.
 *  - AIHUB-05  „Nur Beiträge“ bzw. „Nur Seiten“ entfernt dieselben abhängigen Zeilen wie „Alle Inhalte“.
 *  - AIHUB-01  (Nachtrag) Eine über den Slug auf eine fremde Tabelle umgebogene Zuordnung gilt nicht als „angelegt“.
 *  - AIHUB-06  Bereinigung neben einem laufenden Schritt wird abgelehnt, Schritte warten während einer Bereinigung, die
 *              Löschanweisungen laufen in einer Transaktion; eine Bereinigung zwischen zwei Schritten beendet offene Imports.
 *  - AIHUB-07  Ein Schritt liest die Datei erst unter der Sperre; Folgeschritte lesen den Zwischenspeicher statt sie neu zu parsen.
 */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Ops\JobLock;
use CMS\Services\OptionStore;

require_once ABSPATH . 'plugins/cms-importer/includes/class-admin.php';

/** Privatmethode des Admin-Singletons aufrufen. */
function aihubAdmin(string $method, mixed ...$args): mixed
{
    $admin = CMS_Importer_Admin::instance();

    return (new ReflectionMethod($admin, $method))->invoke($admin, ...$args);
}

/** Privates Feld des Admin-Singletons lesen. */
function aihubAdminProperty(string $name): mixed
{
    return (new ReflectionProperty(CMS_Importer_Admin::class, $name))->getValue(CMS_Importer_Admin::instance());
}

/** TablePress-Tabelle `$k` als WXR-Eintrag (Spalten Name/Wert, eine Zeile). */
function aihubTableItem(int $k): string
{
    return '<item><title><![CDATA[Import-Tabelle ' . $k . ']]></title><link>https://wp.example.test/?tablepress_table=' . $k . '</link>'
        . '<dc:creator><![CDATA[redaktion]]></dc:creator><guid isPermaLink="false">https://wp.example.test/?p=' . (700 + $k) . '</guid>'
        . '<description></description><content:encoded><![CDATA[[["Name","Wert"],["Zeile ' . $k . '","' . $k . '"]]' . "\n" . ']]></content:encoded>'
        . '<excerpt:encoded><![CDATA[]]></excerpt:encoded><wp:post_id>' . (700 + $k) . '</wp:post_id>'
        . '<wp:post_date><![CDATA[2025-03-0' . $k . ' 10:00:00]]></wp:post_date><wp:post_date_gmt><![CDATA[2025-03-0' . $k . ' 10:00:00]]></wp:post_date_gmt>'
        . '<wp:post_name><![CDATA[import-tabelle-' . $k . ']]></wp:post_name><wp:status><![CDATA[publish]]></wp:status><wp:post_parent>0</wp:post_parent>'
        . '<wp:menu_order>0</wp:menu_order><wp:post_type><![CDATA[tablepress_table]]></wp:post_type><wp:post_password><![CDATA[]]></wp:post_password>'
        . '<wp:postmeta><wp:meta_key><![CDATA[_tablepress_table_options]]></wp:meta_key><wp:meta_value><![CDATA[{"table_head":true}]]></wp:meta_value></wp:postmeta>'
        . '<wp:postmeta><wp:meta_key><![CDATA[_tablepress_export_table_id]]></wp:meta_key><wp:meta_value><![CDATA[' . $k . ']]></wp:meta_value></wp:postmeta>'
        . "</item>\n";
}

/** Beitrag mit TablePress-Shortcode [table id="1" /] als WXR-Eintrag. */
function aihubTablePost(): string
{
    return '<item><title><![CDATA[Mit Tabelle]]></title><link>https://wp.example.test/?p=801</link><dc:creator><![CDATA[redaktion]]></dc:creator>'
        . '<guid isPermaLink="false">https://wp.example.test/?p=801</guid><description></description><content:encoded><![CDATA[<p>Vorher.</p>' . "\n\n" . '[table id="1" /]' . "\n\n" . '<p>Nachher.</p>]]></content:encoded>'
        . '<excerpt:encoded><![CDATA[]]></excerpt:encoded><wp:post_id>801</wp:post_id><wp:post_date><![CDATA[2025-04-01 10:00:00]]></wp:post_date>'
        . '<wp:post_date_gmt><![CDATA[2025-04-01 10:00:00]]></wp:post_date_gmt><wp:post_name><![CDATA[mit-tabelle]]></wp:post_name><wp:status><![CDATA[publish]]></wp:status>'
        . '<wp:post_parent>0</wp:post_parent><wp:menu_order>0</wp:menu_order><wp:post_type><![CDATA[post]]></wp:post_type><wp:post_password><![CDATA[]]></wp:post_password></item>' . "\n";
}

/** Import in einem Stück über den Dienst. */
function aihubImport(string $name, string $xml): array
{
    [, $parsed] = importerFile($name, $xml);

    return (new CMS_Importer_Service())->import($parsed, $name, 0, IMPORTER_OPTIONS + ['convert_table_shortcodes' => true]);
}

/** Zähler der Sitzung (SHOW SESSION STATUS), auch für Anweisungen über Database::query(). */
function aihubSessionCounters(MariaDbTestDatabase $db): array
{
    $out = [];
    foreach ($db->getPdo()->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_create_table', 'Com_alter_table', 'Com_show_fields')")->fetchAll(PDO::FETCH_NUM) as [$name, $value]) {
        $out[$name] = (int) $value;
    }

    return $out;
}

T::run('Audit 4.3.6 AIHUB-01: „Nur Tabellen löschen“ entfernt nur importierte Tabellen, Hub-Sites und IDs bleiben', static function () use ($dbReady): void {
    $page = (string) file_get_contents(ABSPATH . 'plugins/cms-importer/admin/page.php');
    T::check(str_contains($page, "\$cleanup_stats['tables_imported']") && str_contains($page, 'Hub-Sites und im CMS angelegte Tabellen (%d) bleiben erhalten'), 'Dialog nennt die Zahl der importierten Tabellen und dass Hub-Sites bleiben');
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    // Die Bereinigung bis 365CMS 4.3.5 fragte information_schema mit der Konstante DB_NAME; für den Vergleich mit dem alten Stand
    // zeigt sie auf diese Datenbank (der neue Stand nutzt DATABASE()).
    defined('DB_NAME') || define('DB_NAME', $db->databaseName);

    $db->execute("INSERT INTO cms_site_tables (table_name, table_slug, columns_json, rows_json, settings_json) VALUES ('Manuell', 'manuell', '[]', '[]', ?)", [json_encode(['content_mode' => 'table'])]);
    $manualId = $db->lastInsertId();
    $db->execute("INSERT INTO cms_site_tables (table_name, table_slug, columns_json, rows_json, settings_json) VALUES ('Hub Portal', 'hub-portal', '[]', '[]', ?)", [json_encode(['content_mode' => 'hub', 'hub_slug' => 'hub-portal', 'hub_domains' => ['hub.example.test']])]);
    $hubId = $db->lastInsertId();

    $post = aihubTablePost();
    $r = aihubImport('tabellen.xml', str_replace('</channel>', aihubTableItem(1) . aihubTableItem(2) . $post . '</channel>', importerWxr(0)));
    T::same(2, $r['tables_imported'] ?? null, 'zwei TablePress-Tabellen importiert');
    $imported = array_map('intval', $db->get_col("SELECT id FROM cms_site_tables WHERE table_name LIKE 'Import-Tabelle%' ORDER BY id"));
    T::check(count($imported) === 2 && min($imported) > $hubId, 'importierte Tabellen nach Hub-Site angelegt (' . implode(',', $imported) . ')');
    $settings = json_decode((string) $db->get_var('SELECT settings_json FROM cms_site_tables WHERE id = ?', [$imported[0]]), true);
    T::same(['plugin' => 'cms-importer', 'table_slug' => (string) $db->get_var('SELECT table_slug FROM cms_site_tables WHERE id = ?', [$imported[0]])], array_intersect_key((array) ($settings['import_source'] ?? []), ['plugin' => 1, 'table_slug' => 1]), 'Herkunftsmarke import_source mit Slug der Zeile');
    // ACCESS-02: Seit 4.3.6 sind beide Exporte für neue Tabellen aus; der Import schaltet sie nicht ein.
    T::same([false, false], [$settings['allow_export_csv'] ?? null, $settings['allow_export_json'] ?? null], 'importierte Tabelle: CSV- und JSON-Export aus (allow_export_csv/json false)');
    $content = (string) $db->get_var("SELECT content FROM cms_posts WHERE slug = 'mit-tabelle'");
    T::check(preg_match('/\[site-table id=(?:&quot;|\\\\?")' . $imported[0] . '(?:&quot;|\\\\?")\]/', $content) === 1, 'Beitrag verweist per Shortcode auf die importierte Tabelle ' . $imported[0]);

    // Kopie einer importierten Tabelle im CMS (wie TablesModule: settings_json übernommen, neuer Slug): bleibt.
    $db->execute("INSERT INTO cms_site_tables (table_name, table_slug, description, columns_json, rows_json, settings_json)
        SELECT CONCAT(table_name, ' (Kopie)'), CONCAT(table_slug, '-kopie'), description, columns_json, rows_json, settings_json FROM cms_site_tables WHERE id = ?", [$imported[0]]);
    $copyId = $db->lastInsertId();
    // Verlauf der zweiten Tabelle gelöscht: erkannt bleibt sie über die Herkunftsmarke.
    $db->execute("DELETE FROM cms_import_items WHERE target_type = 'site_table' AND target_id = ?", [$imported[1]]);
    $maxBefore = (int) $db->get_var('SELECT MAX(id) FROM cms_site_tables');

    $stats = aihubAdmin('get_cleanup_stats');
    T::check(($stats['tables_imported'] ?? null) === 2 && ($stats['tables'] ?? null) === 5, 'Statistik: 2 importierte von 5 Tabellen (' . json_encode(array_intersect_key($stats, ['tables' => 1, 'tables_imported' => 1])) . ')');

    [$message, $type, $result] = aihubAdmin('cleanup_tables_entries', true);
    T::same('success', $type, 'Bereinigung erfolgreich (' . $message . ')');
    T::same([$manualId, $hubId, $copyId], array_map('intval', $db->get_col('SELECT id FROM cms_site_tables ORDER BY id')), 'übrig: angelegte Tabelle, Hub-Site und Kopie');
    T::same(2, (int) ($result['deleted_tables'] ?? -1), 'zwei importierte Tabellen gelöscht');
    T::same(['hub.example.test'], json_decode((string) $db->get_var('SELECT settings_json FROM cms_site_tables WHERE id = ?', [$hubId]), true)['hub_domains'] ?? null, 'Hub-Site mit Domains unverändert');
    T::same(0, (int) $db->get_var("SELECT COUNT(*) FROM cms_import_items WHERE target_type = 'site_table'"), 'Zuordnungen der gelöschten Tabellen entfernt');
    T::check(str_contains($message, 'Erhalten bleiben 3 weitere Tabellen (Hub-Sites sowie im CMS angelegte oder kopierte Tabellen)'), 'Meldung nennt die erhaltenen Tabellen');

    // Neue Tabelle nach der Bereinigung (auch mit „Zähler zurücksetzen“): keine ID einer gelöschten Tabelle.
    $db->execute("INSERT INTO cms_site_tables (table_name, table_slug, columns_json, rows_json, settings_json) VALUES ('Neu', 'neu', '[]', '[]', '{}')");
    $newId = $db->lastInsertId();
    T::check($newId > $maxBefore, 'neue Tabelle erhält ID ' . $newId . ' (größer als ' . $maxBefore . '), keine wiederverwendete ID');
    T::check(!in_array($newId, $imported, true), 'Shortcode [site-table id=' . $imported[0] . '] im Beitrag zeigt nicht auf die neue Tabelle');

    [$message, $type] = aihubAdmin('cleanup_tables_entries', false);
    T::check($type === 'warning' && str_contains($message, 'keine importierten Tabellen'), 'nichts mehr zu löschen: Hinweis, Hub-Site und angelegte Tabellen bleiben (' . $message . ')');
    T::same(4, (int) $db->get_var('SELECT COUNT(*) FROM cms_site_tables'), 'zweiter Lauf löscht nichts');
});

T::run('Audit 4.3.6 AIHUB-01: Zuordnung auf eine fremde Tabelle umgebogen: gilt nicht mehr als vom Importer angelegt', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    defined('DB_NAME') || define('DB_NAME', $db->databaseName);
    $wxr = str_replace('</channel>', aihubTableItem(1) . '</channel>', importerWxr(0));
    T::same(1, aihubImport('neu-zeiger.xml', $wxr)['tables_imported'] ?? null, 'Tabelle importiert');
    $importedId = (int) $db->get_var("SELECT id FROM cms_site_tables WHERE table_slug = 'import-tabelle-1'");
    T::check($importedId > 0, 'importierte Tabelle ' . $importedId . ' mit Slug import-tabelle-1');

    // Im CMS gelöscht, danach von Hand eine Tabelle mit demselben Slug angelegt (ohne Herkunftsmarke).
    $db->execute('DELETE FROM cms_site_tables WHERE id = ?', [$importedId]);
    $db->execute("INSERT INTO cms_site_tables (table_name, table_slug, columns_json, rows_json, settings_json) VALUES ('Von Hand', 'import-tabelle-1', '[]', '[]', ?)", [json_encode(['content_mode' => 'table'])]);
    $manualId = $db->lastInsertId();

    // Erneuter Import derselben Datei mit „Duplikate überspringen“: die Zuordnung zeigt danach auf die Tabelle von Hand.
    aihubImport('neu-zeiger.xml', $wxr);
    $mapping = $db->get_row("SELECT target_id, target_created FROM cms_import_items WHERE target_type = 'site_table'");
    T::same($manualId, (int) ($mapping->target_id ?? 0), 'Zuordnung zeigt auf die Tabelle von Hand (' . $manualId . ')');
    T::same(0, (int) ($mapping->target_created ?? -1), '... und gilt nicht als vom Importer angelegt (target_created = 0)');
    T::same(0, (int) (aihubAdmin('get_cleanup_stats')['tables_imported'] ?? -1), 'Statistik: keine importierte Tabelle');

    [$message, $type] = aihubAdmin('cleanup_tables_entries', false);
    T::same([$manualId], array_map('intval', $db->get_col('SELECT id FROM cms_site_tables')), '„Nur importierte Tabellen löschen“ lässt die Tabelle von Hand stehen (' . $type . ': ' . $message . ')');

    // store_import_item(): target_created = 1 bleibt nur für dasselbe Ziel.
    $service = new CMS_Importer_Service();
    $store = static fn (int $targetId, int $created) => (new ReflectionMethod($service, 'store_import_item'))->invoke($service, $db, 'cms_', [
        'source_type' => 'wp_post', 'source_wp_id' => 4711, 'target_type' => 'post', 'target_id' => $targetId, 'target_created' => $created,
    ]);
    $created = static fn (): int => (int) $db->get_var("SELECT target_created FROM cms_import_items WHERE source_wp_id = 4711");
    $store(50, 1);
    $store(50, 0);
    T::same(1, $created(), 'gleiches Ziel, erneut als vorhanden gespeichert: bleibt „angelegt“');
    $store(51, 0);
    T::same([51, 0], [(int) $db->get_var('SELECT target_id FROM cms_import_items WHERE source_wp_id = 4711'), $created()], 'anderes, vorhandenes Ziel: nicht mehr „angelegt“');
    T::same(1, (int) $db->get_var('SELECT COUNT(*) FROM cms_import_items WHERE source_wp_id = 4711'), 'eine Zuordnung je Quelle');
});

T::run('Audit 4.3.6 AIHUB-03: kein CREATE TABLE und kein SHOW COLUMNS bei cms_init', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $db = importerDb(); // legt die Tabellen an und speichert den Schemastand
    OptionStore::getInstance()->flush();

    require_once ABSPATH . 'plugins/cms-importer/cms-importer.php';
    Hooks::doAction('plugins_loaded');

    $before = aihubSessionCounters($db);
    Hooks::doAction('cms_init');
    Hooks::doAction('cms_init');
    $after = aihubSessionCounters($db);
    T::same(['Com_alter_table' => 0, 'Com_create_table' => 0, 'Com_show_fields' => 0], array_map(static fn (string $k): int => $after[$k] - $before[$k], array_combine(array_keys($after), array_keys($after))), 'zwei Anfragen (cms_init): 0 CREATE TABLE, 0 ALTER TABLE, 0 SHOW COLUMNS');
    T::same((string) CMS_Importer_DB::SCHEMA_VERSION, CMS_Importer_DB::stored_schema_version(), 'create_tables() hat den Schemastand gespeichert');

    // Stand vor 365CMS 4.3.6 (keine Option) und Tabelle vor 4.3.0: cms_init ergänzt einmal, danach wieder nichts.
    $db->execute('DELETE FROM cms_settings WHERE option_name = ?', [CMS_Importer_DB::SCHEMA_OPTION]);
    $db->getPdo()->exec('ALTER TABLE cms_import_log DROP COLUMN position, DROP COLUMN items, DROP COLUMN state_json');
    $db->flushSchemaCache();
    Hooks::doAction('cms_init');
    $cols = array_map(static fn (object $c): string => $c->Field, $db->get_results('SHOW COLUMNS FROM cms_import_log') ?? []);
    T::check(in_array('state_json', $cols, true) && in_array('position', $cols, true), 'ohne gespeicherten Stand: Spalten ergänzt');
    OptionStore::getInstance()->flush();
    T::same((string) CMS_Importer_DB::SCHEMA_VERSION, CMS_Importer_DB::stored_schema_version(), '... und Stand gespeichert');
    $before = aihubSessionCounters($db);
    Hooks::doAction('cms_init');
    $after = aihubSessionCounters($db);
    T::same(0, array_sum($after) - array_sum($before), 'danach wieder keine Schema-Arbeit');

    // Älterer Stand (Plugin-Update mit höherer SCHEMA_VERSION): einmal migrieren.
    $db->execute('UPDATE cms_settings SET option_value = ? WHERE option_name = ?', ['0', CMS_Importer_DB::SCHEMA_OPTION]);
    $before = aihubSessionCounters($db);
    Hooks::doAction('cms_init');
    $after = aihubSessionCounters($db);
    T::check($after['Com_create_table'] - $before['Com_create_table'] === 3, 'abweichender Stand: create_tables() läuft einmal');
    OptionStore::getInstance()->flush();
    T::same((string) CMS_Importer_DB::SCHEMA_VERSION, CMS_Importer_DB::stored_schema_version(), 'Stand aktualisiert');

    $db->execute('DELETE FROM cms_settings WHERE option_name = ?', [CMS_Importer_DB::SCHEMA_OPTION]);
    Hooks::doAction('plugin_activated', 'cms-importer');
    OptionStore::getInstance()->flush();
    T::same((string) CMS_Importer_DB::SCHEMA_VERSION, CMS_Importer_DB::stored_schema_version(), 'Aktivierung legt an und speichert den Stand');
});

T::run('Audit 4.3.6 AIHUB-04: WXR mit frühem <svg> wird erkannt, echte SVG mit Endung .xml nicht', static function () use ($dbReady): void {
    $dir = UPLOAD_PATH . 'import/';
    $wxr = str_replace('<h2>Abschnitt 1</h2>', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><circle cx="5" cy="5" r="4"/></svg><h2>Abschnitt 1</h2>', importerWxr(3));
    file_put_contents($dir . 'svg-wxr.xml', $wxr);
    file_put_contents($dir . 'grafik.xml', '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>' . "\n");
    file_put_contents($dir . 'rss-svg.xml', '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0"><channel><item><description><![CDATA[<svg xmlns="http://www.w3.org/2000/svg"><rect/></svg>]]></description></item></channel></rss>' . "\n");
    $detected = (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $dir . 'svg-wxr.xml');
    if ($detected !== 'image/svg+xml') {
        T::info('libmagic erkennt die WXR-Probe als ' . $detected . ' (nicht image/svg+xml); die Prüfung läuft trotzdem');
    }
    T::same(null, aihubAdmin('validate_import_payload_file', $dir . 'svg-wxr.xml'), 'WXR mit Inline-SVG im ersten Beitrag: Prüfung bestanden (erkannt: ' . $detected . ')');
    T::check(aihubAdmin('is_allowed_import_mime', $dir . 'svg-wxr.xml', 'xml', 'image/svg+xml') === true, 'Upload-Prüfung (gleiche Methode): image/svg+xml bei WXR-Wurzel zulässig');
    $svg = aihubAdmin('validate_import_payload_file', $dir . 'grafik.xml');
    T::check(is_string($svg) && str_contains($svg, 'image/svg+xml'), 'echte SVG mit Endung .xml: abgewiesen (' . $svg . ')');
    T::check(aihubAdmin('is_allowed_import_mime', $dir . 'rss-svg.xml', 'xml', 'image/svg+xml') === false, 'RSS ohne WordPress-Namensraum mit SVG: nicht als WXR anerkannt');
    // WXR mit DOCTYPE vor der Wurzel und Inline-SVG: die SVG-Ausnahme greift nicht, die DOCTYPE-Sperre (Audit 4.3 REST-09) bleibt.
    $doctype = preg_replace('/^(<\?xml[^>]*\?>\s*)/', "$1<!DOCTYPE rss [<!ENTITY probe \"x\">]>\n", $wxr, 1);
    file_put_contents($dir . 'doctype-svg-wxr.xml', $doctype);
    T::check(str_contains((string) file_get_contents($dir . 'doctype-svg-wxr.xml'), '<!DOCTYPE rss'), 'Probe: WXR mit DOCTYPE und Inline-SVG');
    T::check(aihubAdmin('is_allowed_import_mime', $dir . 'doctype-svg-wxr.xml', 'xml', 'image/svg+xml') === false, 'WXR mit DOCTYPE: image/svg+xml nicht als WXR anerkannt');
    $blocked = aihubAdmin('validate_import_payload_file', $dir . 'doctype-svg-wxr.xml');
    T::check(is_string($blocked) && (str_contains($blocked, 'DOCTYPE') || str_contains($blocked, 'Ungültiger Dateityp')), 'WXR mit DOCTYPE und Inline-SVG: abgewiesen (' . $blocked . ')');
    T::check(aihubAdmin('is_allowed_import_mime', $dir . 'svg-wxr.xml', 'json', 'image/svg+xml') === false, 'image/svg+xml nur für .xml');
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    [$message, $type, $result] = aihubAdmin('process_xml_file', $dir . 'svg-wxr.xml', 'svg-wxr.xml');
    T::check($type === 'success' && !empty($result['done']), 'Ordner-Import der WXR mit SVG läuft durch (' . $message . ')');
    T::same(3, (int) $db->get_var('SELECT COUNT(*) FROM cms_posts'), 'drei Beiträge importiert');
    [$message, $type] = aihubAdmin('process_xml_file', $dir . 'grafik.xml', 'grafik.xml');
    T::check($type === 'error' && str_contains($message, 'Ungültiger Dateityp'), 'Ordner-Import der echten SVG: abgewiesen');
});

T::run('Audit 4.3.6 AIHUB-05: „Nur Beiträge“ und „Nur Seiten“ hinterlassen keine abhängigen Zeilen', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    aihubImport('inhalte.xml', importerWxr(4, 3));
    $postId = (int) $db->get_var('SELECT MIN(id) FROM cms_posts');
    $pageId = (int) $db->get_var('SELECT MIN(id) FROM cms_pages');
    $db->execute("INSERT INTO cms_downloads_items (title, slug) VALUES ('Datei', 'datei')");
    $downloadId = $db->lastInsertId();
    $seed = static function (string $type, int $id) use ($db, $downloadId): void {
        if ($type === 'post') {
            $db->execute("INSERT INTO cms_post_revisions (post_id, title) VALUES (?, 'Alt')", [$id]);
        } else {
            $db->execute("INSERT INTO cms_page_revisions (page_id, title) VALUES (?, 'Alt')", [$id]);
        }
        $db->execute("INSERT INTO cms_media_usage (media_path, content_type, content_id, updated_at) VALUES ('2025/01/bild.jpg', ?, ?, NOW())", [$type, $id]);
        $db->execute('INSERT INTO cms_reusable_block_usage (block_id, content_type, content_id) VALUES (1, ?, ?)', [$type, $id]);
        $db->execute("INSERT INTO cms_content_workflow_events (content_type, content_id, action, created_at) VALUES (?, ?, 'submit', NOW())", [$type, $id]);
        $db->execute("INSERT INTO cms_content_preview_links (content_type, content_id, token_hash, expires_at, created_at) VALUES (?, ?, ?, NOW(), NOW())", [$type, $id, hash('sha256', $type . $id)]);
        $db->execute("INSERT INTO cms_translation_sync (content_type, content_id, locale, source_hash, target_hash, synced_at) VALUES (?, ?, 'en', ?, ?, NOW())", [$type, $id, sha1('a'), sha1('b')]);
        $db->execute("INSERT INTO cms_content_drafts (entity_type, entity_id, fields_json, base_json, editors_json, created_at, updated_at) VALUES (?, ?, '{}', '{}', '[1]', NOW(), NOW())", [$type, $id]);
        $db->execute('INSERT INTO cms_downloads_usage (download_id, content_type, content_id) VALUES (?, ?, ?)', [$downloadId, $type, $id]);
        // 4.5.1: Notiz mit Erwähnung, offener Durchlauf mit Entscheidung, Eintrag in einem Paketentwurf
        $db->execute("INSERT INTO cms_content_notes (content_type, content_id, locale, body, created_at, updated_at) VALUES (?, ?, 'de', 'Bitte prüfen', NOW(), NOW())", [$type, $id]);
        $db->execute('INSERT INTO cms_content_note_mentions (note_id, user_id) VALUES (?, 1)', [$db->lastInsertId()]);
        $db->execute("INSERT INTO cms_content_approval_runs (content_type, content_id, stages_json, editors_json, stage_since, submitted_at) VALUES (?, ?, '[]', '[1]', NOW(), NOW())", [$type, $id]);
        $db->execute("INSERT INTO cms_content_approvals (run_id, position, decision, created_at) VALUES (?, 1, 'approved', NOW())", [$db->lastInsertId()]);
        $db->execute("INSERT INTO cms_content_releases (title, created_at, updated_at) VALUES ('Paket', NOW(), NOW())");
        $db->execute('INSERT INTO cms_content_release_items (release_id, content_type, content_id) VALUES (?, ?, ?)', [$db->lastInsertId(), $type, $id]);
    };
    $seed('post', $postId);
    $seed('page', $pageId);
    $db->execute("INSERT INTO cms_media_usage (media_path, content_type, content_id, updated_at) VALUES ('2025/01/menu.jpg', 'menu', 1, NOW())");
    $dependents = static function (string $type) use ($db): array {
        $out = [];
        foreach (['media_usage', 'reusable_block_usage', 'content_workflow_events', 'content_preview_links', 'translation_sync', 'downloads_usage'] as $table) {
            $out[$table] = (int) $db->get_var("SELECT COUNT(*) FROM cms_{$table} WHERE content_type = ?", [$type]);
        }
        foreach (['content_notes', 'content_approval_runs', 'content_release_items'] as $table) {
            $out[$table] = (int) $db->get_var("SELECT COUNT(*) FROM cms_{$table} WHERE content_type = ?", [$type]);
        }
        foreach (['content_note_mentions' => ['content_notes', 'note_id'], 'content_approvals' => ['content_approval_runs', 'run_id']] as $table => [$parent, $column]) {
            // Ohne zugehörige Zeile zählt der Eintrag bei beiden Typen mit.
            $out[$table] = (int) $db->get_var("SELECT COUNT(*) FROM cms_{$table} x LEFT JOIN cms_{$parent} p ON p.id = x.{$column} WHERE p.id IS NULL OR p.content_type = ?", [$type]);
        }
        $out['content_drafts'] = (int) $db->get_var('SELECT COUNT(*) FROM cms_content_drafts WHERE entity_type = ?', [$type]);
        $out[$type . '_revisions'] = (int) $db->get_var("SELECT COUNT(*) FROM cms_{$type}_revisions");

        return $out;
    };
    T::same(13, array_sum($dependents('post')), 'vorher: 13 abhängige Zeilen je Beitrag');

    [$message, $type, $result] = aihubAdmin('cleanup_posts_entries', false);
    T::same('success', $type, 'Nur Beiträge: erfolgreich (' . $message . ')');
    T::same(array_fill_keys(['media_usage', 'reusable_block_usage', 'content_workflow_events', 'content_preview_links', 'translation_sync', 'downloads_usage', 'content_notes', 'content_approval_runs', 'content_release_items', 'content_note_mentions', 'content_approvals', 'content_drafts', 'post_revisions'], 0), $dependents('post'), 'Nur Beiträge: keine verwaisten Zeilen (Verwendungen, Freigabeverlauf, Vorschau-Links, Übersetzungsstand, Revisionen)');
    T::same(13, array_sum($dependents('page')), 'Nur Beiträge: Zeilen der Seiten unberührt');
    T::same(1, (int) $db->get_var("SELECT COUNT(*) FROM cms_media_usage WHERE content_type = 'menu'"), 'Nur Beiträge: Verwendungen anderer Inhaltstypen unberührt');
    T::same(0, (int) $db->get_var('SELECT COUNT(*) FROM cms_comments'), 'Nur Beiträge: Kommentare entfernt');
    T::check(($result['dependents'] ?? 0) >= 12, 'Ergebnis zählt die abhängigen Zeilen (' . ($result['dependents'] ?? '–') . ')');

    [$message, $type] = aihubAdmin('cleanup_pages_entries', false);
    T::same('success', $type, 'Nur Seiten: erfolgreich (' . $message . ')');
    T::same(array_fill_keys(['media_usage', 'reusable_block_usage', 'content_workflow_events', 'content_preview_links', 'translation_sync', 'downloads_usage', 'content_notes', 'content_approval_runs', 'content_release_items', 'content_note_mentions', 'content_approvals', 'content_drafts', 'page_revisions'], 0), $dependents('page'), 'Nur Seiten: keine verwaisten Zeilen');
    T::same(1, (int) $db->get_var("SELECT COUNT(*) FROM cms_media_usage WHERE content_type = 'menu'"), 'Nur Seiten: Verwendungen anderer Inhaltstypen unberührt');

    // „Alle Inhalte löschen“ nutzt dieselbe Methode für beide Typen.
    aihubImport('inhalte2.xml', importerWxr(2, 2, 0, 'Zweiter'));
    $seed('post', (int) $db->get_var('SELECT MIN(id) FROM cms_posts'));
    $seed('page', (int) $db->get_var('SELECT MIN(id) FROM cms_pages'));
    [$message, $type] = aihubAdmin('cleanup_content_entries', false);
    T::same('success', $type, 'Alle Inhalte: erfolgreich (' . $message . ')');
    T::same(0, array_sum($dependents('post')) + array_sum($dependents('page')), 'Alle Inhalte: keine abhängigen Zeilen von Beiträgen und Seiten');
    T::same(1, (int) $db->get_var("SELECT COUNT(*) FROM cms_media_usage WHERE content_type = 'menu'"), 'Alle Inhalte: Verwendungen anderer Inhaltstypen unberührt');
});

T::run('Audit 4.3.6 AIHUB-06: Bereinigung neben laufendem Schritt abgelehnt, Schritte warten, Transaktion', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    $token = static function (): void {
        $_POST['_cleanup_nonce'] = \CMS\Security::instance()->createNonce('cms-importer-cleanup');
    };
    [$path, $parsed] = importerFile('laeuft.xml', importerWxr(6));
    $service = new CMS_Importer_Service();
    $service->set_clock((new StepClock(1.0))(...));
    $logId = (int) $service->start($parsed, $path, 'laeuft.xml', 0, IMPORTER_OPTIONS)['log_id'];
    $service->step($parsed, $logId, 2.0);
    $postsBefore = (int) $db->get_var('SELECT COUNT(*) FROM cms_posts');
    T::check($postsBefore > 0 && $postsBefore < 6, 'Import offen: ' . $postsBefore . ' von 6 Beiträgen');
    $position = static fn (): int => (int) $db->get_var('SELECT position FROM cms_import_log WHERE id = ?', [$logId]);
    $positionBefore = $position();

    $running = JobLock::acquire('cms-importer-' . $logId, 600, 'test');
    $token();
    [$message, $type] = aihubAdmin('process_admin_request', 'cleanup_posts');
    T::check($type === 'error' && str_contains($message, 'Import ' . $logId . ' läuft gerade'), 'Schritt läuft: Bereinigung abgelehnt (' . $message . ')');
    T::same($postsBefore, (int) $db->get_var('SELECT COUNT(*) FROM cms_posts'), '... und nichts gelöscht');
    $running?->release();

    $cleanup = JobLock::acquire(CMS_Importer_Service::CLEANUP_LOCK, 600, 'test');
    $r = $service->step($parsed, $logId, 2.0);
    T::check(!empty($r['busy']) && !empty($r['error']), 'Bereinigung läuft: Schritt meldet busy (' . ($r['error'] ?? '') . ')');
    T::same($positionBefore, $position(), '... und importiert nichts (Position im Import-Log unverändert)');
    T::same($postsBefore, (int) $db->get_var('SELECT COUNT(*) FROM cms_posts'), '... und legt keinen Beitrag an');
    $token();
    [$message, $type] = aihubAdmin('process_admin_request', 'cleanup_seo');
    T::check($type === 'error' && str_contains($message, 'andere Bereinigung'), 'zweite Bereinigung gleichzeitig: abgelehnt');
    $cleanup?->release();

    $token();
    [$message, $type] = aihubAdmin('process_admin_request', 'cleanup_posts');
    T::same('success', $type, 'ohne laufenden Schritt: Bereinigung läuft (' . $message . ')');
    T::check(!JobLock::isHeld(CMS_Importer_Service::CLEANUP_LOCK), 'Sperre der Bereinigung danach freigegeben');
    T::check(str_contains($message, 'Import ' . $logId) && str_contains($message, 'neu gestartet'), 'Meldung nennt den beendeten offenen Import');
    $r = $service->step($parsed, $logId, 0.0);
    T::check(!empty($r['error']) && empty($r['done']) && str_contains((string) $r['error'], 'neu starten'), 'Schritt nach der Bereinigung: Import beendet, Neustart nötig (' . ($r['error'] ?? '') . ')');
    T::same($positionBefore, $position(), '... und importiert nichts mehr');

    // Transaktion: scheitert eine Löschanweisung, bleibt der Bereich vollständig erhalten.
    aihubImport('tx.xml', importerWxr(3, 2));
    $posts = (int) $db->get_var('SELECT COUNT(*) FROM cms_posts');
    $mappings = (int) $db->get_var("SELECT COUNT(*) FROM cms_import_items WHERE target_type = 'post'");
    $db->failOn = ['/DELETE FROM cms_seo_meta WHERE content_type = \?/'];
    [$message, $type] = aihubAdmin('cleanup_posts_entries', false);
    $db->failOn = [];
    T::same('error', $type, 'Fehler mitten in der Bereinigung: Fehlermeldung');
    T::same([$posts, $mappings], [(int) $db->get_var('SELECT COUNT(*) FROM cms_posts'), (int) $db->get_var("SELECT COUNT(*) FROM cms_import_items WHERE target_type = 'post'")], 'Beiträge und Zuordnungen zurückgenommen (Transaktion)');
    unset($_POST['_cleanup_nonce']);
});

T::run('Audit 4.3.6 AIHUB-06: Bereinigung zwischen zwei Schritten beendet offene Imports, kein Verweis auf gelöschte Tabellen', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    defined('DB_NAME') || define('DB_NAME', $db->databaseName);
    $token = static function (): void {
        $_POST['_cleanup_nonce'] = \CMS\Security::instance()->createNonce('cms-importer-cleanup');
    };
    $wxr = str_replace('</channel>', aihubTableItem(1) . aihubTablePost() . '</channel>', importerWxr(0));
    [$path, $parsed] = importerFile('zwischen.xml', $wxr);
    $service = new CMS_Importer_Service();
    $service->set_clock((new StepClock(1.0))(...));
    $logId = (int) $service->start($parsed, $path, 'zwischen.xml', 0, IMPORTER_OPTIONS + ['convert_table_shortcodes' => true])['log_id'];
    $r = $service->step($parsed, $logId, 1.0);
    T::check(empty($r['done']) && ($r['position'] ?? 0) === 1, 'Schritt 1: nur die Tabelle importiert (Position ' . ($r['position'] ?? '–') . ' von ' . ($r['total'] ?? '–') . ')');
    $tableId = (int) $db->get_var("SELECT id FROM cms_site_tables WHERE table_slug = 'import-tabelle-1'");
    T::check($tableId > 0 && !JobLock::isHeld('cms-importer-' . $logId), 'zwischen zwei Schritten: Tabelle ' . $tableId . ' da, keine Sperre gehalten');

    $token();
    [$message, $type] = aihubAdmin('process_admin_request', 'cleanup_tables');
    T::same('success', $type, 'Bereinigung zwischen zwei Schritten läuft (' . $message . ')');
    T::same(0, (int) $db->get_var('SELECT COUNT(*) FROM cms_site_tables WHERE id = ?', [$tableId]), 'importierte Tabelle gelöscht');
    T::check(str_contains($message, 'Import ' . $logId) && str_contains($message, 'neu gestartet'), 'Meldung nennt den beendeten offenen Import');

    $r = $service->step($parsed, $logId, 0.0);
    T::check(!empty($r['error']) && empty($r['done']) && str_contains((string) $r['error'], 'Import ' . $logId) && str_contains((string) $r['error'], 'neu starten'), 'Schritt 2: verweigert, Import muss neu gestartet werden (' . ($r['error'] ?? json_encode($r)) . ')');
    T::same(0, (int) $db->get_var("SELECT COUNT(*) FROM cms_posts WHERE content LIKE '%site-table%'"), 'kein Beitrag mit [site-table] auf die gelöschte Tabelle');
    T::same(1, (int) $db->get_var('SELECT position FROM cms_import_log WHERE id = ?', [$logId]), 'Position bleibt bei 1');
    [$message, $type] = aihubAdmin('continue_import', $logId);
    T::check($type === 'error' && str_contains($message, 'neu starten'), '„Fortsetzen“ im Protokoll: dieselbe Meldung (' . $message . ')');
    $logs = array_values(array_filter(aihubAdmin('get_recent_logs', 10), static fn (object $log): bool => (int) $log->id === $logId));
    T::check(!empty($logs[0]->aborted), 'Protokoll kennzeichnet den Import als abgebrochen');
    $logPage = (string) file_get_contents(ABSPATH . 'plugins/cms-importer/admin/log.php');
    T::check(str_contains($logPage, '$log->aborted') && str_contains($logPage, 'Abgebrochen'), 'Protokollseite zeigt „Abgebrochen“ statt „Fortsetzen“');
    $page = (string) file_get_contents(ABSPATH . 'plugins/cms-importer/admin/page.php');
    T::check(str_contains($page, 'Offene Imports (unterbrochen oder zwischen zwei Schritten) beendet die Bereinigung'), 'Importseite beschreibt, dass die Bereinigung offene Imports beendet');

    // Ein Import an Position 0 (angelegt, noch nichts importiert) bleibt offen und läuft nach der Bereinigung normal.
    aihubImport('extra.xml', str_replace('</channel>', aihubTableItem(2) . '</channel>', importerWxr(0)));
    $fresh = (int) $service->start($parsed, $path, 'zwischen.xml', 0, IMPORTER_OPTIONS + ['convert_table_shortcodes' => true])['log_id'];
    $token();
    [$message, $type] = aihubAdmin('process_admin_request', 'cleanup_tables');
    T::check($type === 'success' && !str_contains($message, 'Import ' . $fresh), 'Bereinigung: Import ' . $fresh . ' an Position 0 bleibt offen (' . $message . ')');
    $r = $service->step($parsed, $fresh, 0.0);
    T::check(empty($r['error']) && !empty($r['done']), 'Import an Position 0 läuft nach der Bereinigung vollständig');
    $newTable = (int) $db->get_var("SELECT id FROM cms_site_tables WHERE table_name = 'Import-Tabelle 1'");
    $content = (string) $db->get_var("SELECT content FROM cms_posts WHERE slug = 'mit-tabelle'");
    T::check($newTable > 0 && preg_match('/\[site-table id=(?:&quot;|\\\\?")' . $newTable . '(?:&quot;|\\\\?")\]/', $content) === 1, 'Beitrag verweist auf die neu angelegte Tabelle ' . $newTable);
    unset($_POST['_cleanup_nonce']);
});

T::run('Audit 4.3.6 AIHUB-07: Schritt liest die Datei erst unter der Sperre und nur einmal je Import', static function () use ($dbReady): void {
    if (!$dbReady) {
        return;
    }
    $db = importerDb();
    $parses = static fn (): int => property_exists(CMS_Importer_Admin::class, 'step_parse_count') ? (int) aihubAdminProperty('step_parse_count') : -1;
    $dir = UPLOAD_PATH . 'import/';
    file_put_contents($dir . 'einmal.xml', importerWxr(12, 2));
    // Budget 1 s und eine Testuhr, die je Abfrage 1 s vorrückt: ein Eintrag je Schritt.
    $budget = static fn (): float => 1.0;
    Hooks::addFilter('cms_importer_step_seconds', $budget, 99);
    if (property_exists(CMS_Importer_Admin::class, 'import_clock')) {
        (new ReflectionProperty(CMS_Importer_Admin::class, 'import_clock'))->setValue(CMS_Importer_Admin::instance(), (new StepClock(1.0))(...));
    }

    // Erster Schritt über den Ordner-Import (parst einmal, legt den Zwischenspeicher an).
    $start = $parses();
    [$message, $type, $result] = aihubAdmin('process_xml_file', $dir . 'einmal.xml', 'einmal.xml');
    T::same('info', $type, 'erster Schritt: Import läuft (' . $message . ')');
    $logId = (int) ($result['log_id'] ?? 0);
    T::check(glob($dir . '.step-cache/import-' . $logId . '-*.json') !== [], 'Zwischenspeicher für Import ' . $logId . ' angelegt');
    T::check(is_file($dir . '.step-cache/.htaccess'), 'Zwischenspeicher-Ordner gegen Abruf gesperrt (.htaccess)');

    // Zweiter Schritt bei gehaltener Sperre: busy, ohne die Datei zu prüfen oder zu lesen (Datei sogar entfernt).
    $held = JobLock::acquire('cms-importer-' . $logId, 600, 'test');
    rename($dir . 'einmal.xml', $dir . 'einmal.weg');
    $before = $parses();
    [$message, $type, $busy] = aihubAdmin('continue_import', $logId);
    T::check($type === 'error' && !empty($busy['busy']), 'Schritt läuft schon: busy statt Dateifehler (' . $message . ')');
    T::same($before, $parses(), '... und die Datei wurde nicht gelesen');
    rename($dir . 'einmal.weg', $dir . 'einmal.xml');
    touch($dir . 'einmal.xml', (int) filemtime($dir . 'einmal.xml')); // Stand unverändert
    // Dasselbe mit vorhandener Datei und Zwischenspeicher: der Schritt prüft und liest weder Datei noch Zwischenspeicher.
    $loads = static fn (): int => (int) aihubAdminProperty('step_load_count');
    T::check(property_exists(CMS_Importer_Admin::class, 'step_load_count'), 'Zähler der Lesevorgänge je Schritt vorhanden');
    $before = [$loads(), $parses()];
    [$message, $type, $busy] = aihubAdmin('continue_import', $logId);
    T::check($type === 'error' && !empty($busy['busy']), 'Datei vorhanden, Schritt läuft schon: busy (' . $message . ')');
    T::same($before, [$loads(), $parses()], '... ohne Prüfen und Lesen von Datei oder Zwischenspeicher');
    $held?->release();
    [, $type] = aihubAdmin('continue_import', $logId);
    T::check($type !== 'error' && $loads() === $before[0] + 1 && $parses() === $before[1], 'ohne Sperre: ein Lesevorgang aus dem Zwischenspeicher, kein Parsen');

    // Folgeschritte: nur Zwischenspeicher, kein erneutes Parsen.
    $before = $parses();
    $guard = 0;
    do {
        [$message, $type, $result] = aihubAdmin('continue_import', $logId);
    } while ($type === 'info' && ++$guard < 100);
    T::check($type === 'success' && !empty($result['done']), 'Import über Folgeschritte abgeschlossen (' . $message . ', ' . $guard . ' Schritte)');
    T::check($guard >= 1, 'mehrere Folgeschritte');
    T::same($before, $parses(), 'Folgeschritte parsen die Datei nicht erneut (Zwischenspeicher)');
    T::check(($result['total'] ?? 0) === 14 && ($result['imported'] ?? 0) === 13, 'alle 14 Einträge verarbeitet, 13 importiert (ein Entwurf ohne „Entwürfe importieren“)');
    T::same(13, (int) $db->get_var('SELECT COUNT(*) FROM cms_posts') + (int) $db->get_var('SELECT COUNT(*) FROM cms_pages'), '... jeder genau einmal');
    T::same([], glob($dir . '.step-cache/import-' . $logId . '-*') ?: [], 'Zwischenspeicher nach Abschluss entfernt');
    T::same(1, $parses() - $start, 'über den ganzen Import genau ein Lesevorgang');

    // Ohne Zwischenspeicher (gelöscht, geänderte Datei): ein Schritt liest neu; eine geänderte Datei bricht wie bisher ab.
    file_put_contents($dir . 'neu.xml', importerWxr(10));
    [, , $result] = aihubAdmin('process_xml_file', $dir . 'neu.xml', 'neu.xml');
    $logId = (int) ($result['log_id'] ?? 0);
    aihubAdmin('clear_step_cache', $logId);
    $before = $parses();
    [, $type] = aihubAdmin('continue_import', $logId);
    T::check($type !== 'error' && $parses() === $before + 1, 'ohne Zwischenspeicher: einmal neu gelesen');
    file_put_contents($dir . 'neu.xml', importerWxr(11));
    [$message, $type] = aihubAdmin('continue_import', $logId);
    T::check($type === 'error' && str_contains($message, 'geändert'), 'geänderte Datei: Zwischenspeicher passt nicht, Abbruch wie bisher (' . $message . ')');

    // Zwischenspeicher = Parser-Ergebnis (JSON-Rundweg verlustfrei für die Testdatei).
    $parsed = (new CMS_Importer_XML_Parser())->parse($dir . 'einmal.xml');
    T::same($parsed, json_decode((string) json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true), 'JSON-Rundweg liefert das Parser-Ergebnis unverändert');

    // Verlauf löschen entfernt auch den Zwischenspeicher.
    file_put_contents($dir . 'verlauf.xml', importerWxr(10));
    aihubAdmin('process_xml_file', $dir . 'verlauf.xml', 'verlauf.xml');
    T::check(glob($dir . '.step-cache/import-*.json') !== [], 'Zwischenspeicher vorhanden');
    aihubAdmin('cleanup_import_history', false);
    T::same([], glob($dir . '.step-cache/import-*.json') ?: [], '„Importer-Verlauf löschen“ entfernt den Zwischenspeicher');
    Hooks::removeFilter('cms_importer_step_seconds', $budget, 99);
    (new ReflectionProperty(CMS_Importer_Admin::class, 'import_clock'))->setValue(CMS_Importer_Admin::instance(), null);
});
