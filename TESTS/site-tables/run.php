<?php
/**
 * Seitentabellen und Hub-Sites (Audit 4.3.6, AP-436-09).
 *
 * Teil 1 (MariaDB/MySQL über `CMS_TEST_DB_*`, im Prozess, echte CREATE-Texte aus `SchemaManager`):
 * - ACCESS-02: Sichtbarkeitsprüfung des Exports (`SiteTableExportGuard`): veröffentlichte Seiten und Beiträge, Entwürfe,
 *   geplante Inhalte, Papierkorb, Wissensdatenbank, Verschachtelung in Tabellen und Hub-Sites, ID-Präfixe, Zyklen.
 * - AIHUB-02: Inhaltsaustausch „überschreiben“ behält die Domains der bestehenden Hub-Site; ungültige JSON-Felder lassen den
 *   Datensatz scheitern, das Ziel bleibt unverändert.
 * - AIHUB-13: Zuordnung Domain → Hub-Site als Autoload-Option: fremder Host ohne Abfrage auf `site_tables`, Hub-Host ohne
 *   Vollscan der großen JSON-Spalten; Neuaufbau nach Inhaltsversion, Verwerfen und Höchstalter.
 *
 * Teil 2 (Wegwerf-Installation mit eingebautem PHP-Server, `ThrowawaySite`):
 * - ACCESS-01: `GET /site-table/export/<id>/csv|json` liefert 200 mit Inhalt (vorher 500, TypeError).
 * - ACCESS-02: nur öffentlich eingebundene Tabellen anonym; Entwurf, nicht eingebunden → 404; Administrator darf
 *   (nicht zwischenspeicherbar); CSV-Export ist ohne gespeicherten Schalter aus.
 * - AIHUB-13: Anfrage mit fremdem Host-Header fragt `site_tables` nicht ab (Abfrage-Log des Servers).
 *
 * - Tabellenvorlagen, Spaltentypen und CSV-Import (`layouts.php`, V44-12).
 *
 * Ohne `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER` überspringt sich die Suite (Hinweis, Exit 0).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/site-tables/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
define('SITE_URL', 'https://cms.test');

require_once dirname(__DIR__) . '/lib/Mutant.php';
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        Mutant::load($file);
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';
require_once dirname(__DIR__) . '/lib/ThrowawaySite.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once ABSPATH . 'includes/functions.php';
require_once ABSPATH . 'admin/modules/tables/TablesModule.php';
require_once __DIR__ . '/layouts.php';

use CMS\CacheManager;
use CMS\Database;
use CMS\SchemaManager;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\ContentTypes\ImportResult;
use CMS\Services\Exchange\HubSiteExchangeProvider;
use CMS\Services\OptionStore;
use CMS\Services\SiteTable\SiteTableExportGuard;
use CMS\Services\SiteTable\SiteTableRepository;

T::$verbose = in_array('-v', $argv ?? [], true);

if (!MariaDbTestDatabase::configured()) {
    T::info(MariaDbTestDatabase::skipNotice());
    T::finish();
}

/** Frische Datenbank mit den Tabellen der Suite; setzt die Database-Instanz und leert den OptionStore. */
function siteTablesDatabase(): MariaDbTestDatabase
{
    $db = MariaDbTestDatabase::create();
    $queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
    foreach (['settings', 'users', 'posts', 'pages', 'site_tables', 'kb_entries', 'post_categories'] as $table) {
        $db->getPdo()->exec($queries[$table]);
    }
    (new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);
    OptionStore::getInstance()->flush();

    return $db;
}

/** @param array<string, mixed> $settings */
function siteTable(Database $db, int $id, string $name, array $settings = [], array $rows = [], string $description = '', ?string $trashedAt = null): void
{
    $db->execute(
        'INSERT INTO cms_site_tables (id, table_name, table_slug, description, columns_json, rows_json, settings_json, trashed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $name, 'tabelle-' . $id, $description, json_encode([['label' => 'Name'], ['label' => 'Preis']]), json_encode($rows, JSON_UNESCAPED_UNICODE), json_encode($settings, JSON_UNESCAPED_UNICODE), $trashedAt]
    );
}

function editorJs(string $text): string
{
    return (string) json_encode(['time' => 1, 'blocks' => [['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function sitePost(Database $db, string $table, int $id, string $content, string $status = 'published', ?string $publishedAt = null, ?string $trashedAt = null, string $contentEn = ''): void
{
    $publishedAt ??= date('Y-m-d H:i:s', time() - 3600);
    $db->execute(
        "INSERT INTO cms_{$table} (id, title, slug, content, content_en, status, author_id, published_at, trashed_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)",
        [$id, ucfirst($table) . ' ' . $id, $table . '-' . $id, $content, $contentEn, $status, $publishedAt, $trashedAt]
    );
}

// ───────────────────────────── Teil 1 ─────────────────────────────

T::run('ACCESS-02: Export nur für Tabellen in öffentlich sichtbaren Inhalten', static function (): void {
    $db = siteTablesDatabase();
    $future = date('Y-m-d H:i:s', time() + 7 * 86400);
    foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 14, 15, 16] as $id) {
        siteTable($db, $id, 'Tabelle ' . $id);
    }
    // 1: veröffentlichte Seite (Editor.js, maskierte Anführungszeichen).
    sitePost($db, 'pages', 1, editorJs('Preise: [site-table id="1"]'));
    // 2: nur in einem Entwurf, 3: nur in einem geplanten Beitrag, 4: nur in einer Seite im Papierkorb.
    sitePost($db, 'posts', 2, editorJs('[site-table id="2"]'), 'draft');
    sitePost($db, 'posts', 3, editorJs('[table id=3 /]'), 'published', $future);
    sitePost($db, 'pages', 4, '<p>[site-table id=4]</p>', 'published', null, date('Y-m-d H:i:s'));
    // 5: nirgends eingebunden; 6: veröffentlichter Beitrag nur in der englischen Fassung (HTML, Kurzform).
    sitePost($db, 'posts', 6, '<p>ohne Tabelle</p>', 'published', null, null, '<p>[table id=6 /]</p>');
    // 7: in Tabelle 1 verschachtelt (öffentlich), 8: in Tabelle 5 verschachtelt (nicht öffentlich).
    $db->execute('UPDATE cms_site_tables SET rows_json = ? WHERE id = 1', [json_encode([['Name' => 'Mehr', 'Preis' => '[site-table id="7"]']])]);
    $db->execute('UPDATE cms_site_tables SET description = ? WHERE id = 5', ['Siehe [site-table id="8"]']);
    // 9: Hub-Site selbst; 10: in einer Hub-Site eingebettet; 11: aktiver Wissensdatenbank-Eintrag; 12: inaktiver Eintrag.
    $db->execute('UPDATE cms_site_tables SET settings_json = ? WHERE id = 9', [json_encode(['content_mode' => 'hub', 'hub_slug' => 'hub-9'])]);
    siteTable($db, 20, 'Hub mit Tabelle', ['content_mode' => 'hub'], [['title' => 'Karte', 'summary' => '[site-table id="10"]']]);
    $db->execute("INSERT INTO cms_kb_entries (title, keyword, slug, content, is_active) VALUES ('KB', 'kb', 'kb', ?, 1)", [editorJs('[site-table id="11"]')]);
    $db->execute("INSERT INTO cms_kb_entries (title, keyword, slug, content, is_active) VALUES ('KB2', 'kb2', 'kb2', ?, 0)", [editorJs('[site-table id="12"]')]);
    // 14: ein Beitrag bindet Tabelle 140 ein (ID-Präfix, keine Einbindung von 14); 15/16: Zyklus ohne öffentlichen Fundort.
    sitePost($db, 'posts', 14, editorJs('[site-table id="140"]'));
    $db->execute('UPDATE cms_site_tables SET description = ? WHERE id = 15', ['[site-table id="16"]']);
    $db->execute('UPDATE cms_site_tables SET description = ? WHERE id = 16', ['[site-table id="15"]']);

    $guard = new SiteTableExportGuard($db, 'cms_');
    $expected = [1 => true, 2 => false, 3 => false, 4 => false, 5 => false, 6 => true, 7 => true, 8 => false, 9 => true, 10 => true, 11 => true, 12 => false, 14 => false, 15 => false, 16 => false, 99 => false];
    $actual = [];
    foreach (array_keys($expected) as $id) {
        $actual[$id] = (new SiteTableExportGuard($db, 'cms_'))->isPubliclyEmbedded($id);
    }
    T::same($expected, $actual, 'öffentlich: veröffentlichte Seite/Beitrag (auch EN), verschachtelt, Hub, aktive Wissensdatenbank; sonst nicht');

    // Geplanter Beitrag erscheint mit Erreichen des Datums.
    $db->execute('UPDATE cms_posts SET published_at = ? WHERE id = 3', [date('Y-m-d H:i:s', time() - 60)]);
    T::check($guard->isPubliclyEmbedded(3) === true, 'geplanter Beitrag nach Erreichen des Datums: Tabelle öffentlich');
    // Tabelle im Papierkorb: nie öffentlich.
    $db->execute('UPDATE cms_site_tables SET trashed_at = NOW() WHERE id = 1');
    T::check((new SiteTableExportGuard($db, 'cms_'))->isPubliclyEmbedded(1) === false, 'Tabelle im Papierkorb: nicht öffentlich');
    T::same([3, 7], SiteTableExportGuard::embeddedIds('a [table id=3 /] b {"t":"[site-table id=\"7\"]"} c [site-table id=&quot;3&quot;]'), 'Erkennung: Kurzform, JSON- und HTML-maskiert, ohne Doppelte');
});

T::run('AIHUB-02: „Überschreiben“ behält die Domains der Ziel-Hub-Site; ungültiges JSON ändert nichts', static function (): void {
    $db = siteTablesDatabase();
    $db->execute(
        "INSERT INTO cms_site_tables (id, table_name, table_slug, description, columns_json, rows_json, settings_json) VALUES (5, 'Mein Hub', 'mein-hub', '', '[]', ?, ?)",
        [json_encode([['title' => 'Alt']]), json_encode(['content_mode' => 'hub', 'hub_slug' => 'mein-hub', 'hub_domains' => ['hub.example.de'], 'hub_badge' => 'alt'])]
    );
    $provider = new HubSiteExchangeProvider();
    $record = [
        'id' => 77, 'table_name' => 'Mein Hub (neu)', 'table_slug' => 'mein-hub', 'description' => 'neu',
        'columns_json' => '[]', 'rows_json' => json_encode([['title' => 'Neu']]),
        'settings_json' => json_encode(['content_mode' => 'hub', 'hub_slug' => 'mein-hub', 'hub_domains' => ['staging.example.de'], 'hub_badge' => 'neu']),
    ];
    $result = $provider->import($record, new ImportContext(ImportContext::STRATEGY_OVERWRITE, 1));
    T::same(ImportResult::UPDATED, $result->status, 'Status updated');
    $row = $db->execute('SELECT table_name, rows_json, settings_json FROM cms_site_tables WHERE id = 5')->fetch(PDO::FETCH_ASSOC);
    $settings = json_decode((string) $row['settings_json'], true);
    T::same(['hub.example.de'], $settings['hub_domains'] ?? null, 'Domain der Ziel-Installation bleibt erhalten', (string) $row['settings_json']);
    T::same('neu', $settings['hub_badge'] ?? null, 'übrige Einstellungen aus dem Paket übernommen');
    T::check(str_contains((string) $result->message, 'staging.example.de'), 'Meldung nennt die nicht übernommene Paket-Domain');
    $repo = new SiteTableRepository($db, 'cms_');
    T::same(5, (int) ($repo->getHubTableByDomain('hub.example.de')['id'] ?? 0), 'Domain liefert weiter die Hub-Site');

    // Neu angelegte Hub-Site (anderer Slug): keine Domains aus dem Paket.
    $created = $provider->import(['slug_ignored' => 1, 'table_slug' => 'zweiter-hub'] + $record, new ImportContext(ImportContext::STRATEGY_OVERWRITE, 1));
    T::same(ImportResult::CREATED, $created->status, 'zweiter Hub angelegt');
    $createdSettings = json_decode((string) $db->get_var('SELECT settings_json FROM cms_site_tables WHERE id = ?', [$created->newId]), true);
    T::same([], $createdSettings['hub_domains'] ?? null, 'neuer Eintrag ohne Domains');

    // Kaputtes rows_json / settings_json: FAILED, Ziel unverändert.
    $before = $db->execute('SELECT table_name, rows_json, settings_json, columns_json FROM cms_site_tables WHERE id = 5')->fetch(PDO::FETCH_ASSOC);
    foreach (['rows_json' => '{kaputt', 'columns_json' => '"nur ein String"', 'settings_json' => '[[['] as $field => $broken) {
        $bad = $provider->import([$field => $broken] + $record, new ImportContext(ImportContext::STRATEGY_OVERWRITE, 1));
        T::same(ImportResult::FAILED, $bad->status, $field . ' ungültig: Status failed');
    }
    $after = $db->execute('SELECT table_name, rows_json, settings_json, columns_json FROM cms_site_tables WHERE id = 5')->fetch(PDO::FETCH_ASSOC);
    T::same($before, $after, 'Ziel nach fehlgeschlagenen Importen unverändert');

    // NULL im Paket (so exportiert) bleibt erlaubt.
    $null = $provider->import(['columns_json' => null] + $record, new ImportContext(ImportContext::STRATEGY_OVERWRITE, 1));
    T::same(ImportResult::UPDATED, $null->status, 'columns_json NULL: weiterhin importierbar');
});

T::run('Tabellen-Editor: Zellen bleiben, wenn der Server einen Spaltennamen ändert', static function (): void {
    require_once ABSPATH . 'admin/modules/tables/TablesModule.php';
    $module = (new ReflectionClass(TablesModule::class))->newInstanceWithoutConstructor();
    $long = str_repeat('Langer Name ', 10);
    $columns = [['label' => 'Preis <b>netto</b>'], ['label' => $long], ['label' => 'Menge'], ['label' => ''], ['label' => ' Rand '], ['label' => 'A'], ['label' => 'A 7'], ['label' => 'A']];
    $row = ['Preis <b>netto</b>' => '10', $long => 'lang', 'Menge' => '3', '' => 'leer', ' Rand ' => 'r', 'A' => 'a', 'A 7' => 'a7'];
    $normalized = (new ReflectionMethod(TablesModule::class, 'normalizeColumns'))->invoke($module, $columns);
    $rows = (new ReflectionMethod(TablesModule::class, 'normalizeRows'))->invoke($module, [$row], $normalized['columns'], ...(isset($normalized['sources']) ? [$normalized['sources']] : []));
    $labels = array_column($normalized['columns'], 'label');
    T::same(['10', 'lang', '3', 'leer', 'r', 'a', 'a7', 'a'], array_values($rows['rows'][0] ?? []), 'jede Zelle steht weiter in ihrer Spalte');
    T::same(count($columns), count(array_unique($labels)), 'Spaltennamen sind eindeutig', implode(' | ', $labels));
    T::same($labels, array_map(strval(...), array_keys($rows['rows'][0] ?? [])), 'Zeilen nutzen die gespeicherten Spaltennamen');
});

T::run('ACCESS-02: Export-Schalter und Format vor der Einbindungsprüfung (keine LIKE-Suche für abgeschaltete Exporte)', static function (): void {
    $db = siteTablesDatabase();
    siteTable($db, 1, 'Ohne Export');
    siteTable($db, 2, 'CSV aus, JSON an', ['allow_export_csv' => false, 'allow_export_json' => true]);
    siteTable($db, 3, 'Beide an', ['allow_export_csv' => true, 'allow_export_json' => true]);
    (new ReflectionProperty(\CMS\Services\SiteTableService::class, 'instance'))->setValue(null, null);
    $service = \CMS\Services\SiteTableService::getInstance();
    $contentScans = static function (int $from) use ($db): array {
        return array_values(array_filter(
            array_slice($db->log, $from),
            static fn (string $sql): bool => preg_match('/\bFROM cms_(posts|pages|kb_entries)\b/', $sql) === 1
        ));
    };

    foreach ([[1, 'csv', 'Standard (Export aus)'], [1, 'json', 'Standard (Export aus)'], [2, 'csv', 'CSV-Schalter aus'], [2, 'CSV', 'CSV-Schalter aus, Großschreibung'], [3, 'xml', 'unbekanntes Format'], [3, '', 'leeres Format']] as [$id, $format, $label]) {
        $from = count($db->log);
        T::check($service->streamExportById($id, $format) === false, 'Tabelle ' . $id . ', ' . $label . ': kein Export (404)');
        $scans = $contentScans($from);
        T::same([], $scans, 'Tabelle ' . $id . ', ' . $label . ': keine Abfrage auf Beiträge, Seiten oder Wissensdatenbank');
    }

    // Eingeschalteter Export einer nicht eingebundenen Tabelle: die Einbindungsprüfung läuft weiter (anonym 404).
    $from = count($db->log);
    T::check($service->streamExportById(2, 'json') === false, 'JSON an, nicht eingebunden: anonym kein Export');
    T::check(count($contentScans($from)) >= 2, 'JSON an: Einbindungsprüfung sucht in Beiträgen und Seiten', implode("\n", array_slice($db->log, $from)));
    (new ReflectionProperty(\CMS\Services\SiteTableService::class, 'instance'))->setValue(null, null);
});

/** Zahl der Anweisungen auf site_tables seit `$from` und ob eine davon die großen JSON-Spalten liest. */
function siteTableQueries(MariaDbTestDatabase $db, int $from): array
{
    $hits = array_values(array_filter(array_slice($db->log, $from), static fn (string $sql): bool => str_contains($sql, 'site_tables')));

    return [count($hits), $hits];
}

T::run('AIHUB-13: Zuordnung Domain → Hub-Site ohne Abfrage je fremdem Host', static function (): void {
    $db = siteTablesDatabase();
    siteTable($db, 3, 'Hub A', ['content_mode' => 'hub', 'hub_slug' => 'hub-a', 'hub_domains' => ['https://Hub.Example.de/', 'www.hub-a.test']], [['title' => str_repeat('groß ', 2000)]]);
    siteTable($db, 4, 'Normale Tabelle', ['content_mode' => 'table', 'hub_domains' => ['falsch.example']]);
    siteTable($db, 5, 'Hub im Papierkorb', ['content_mode' => 'hub', 'hub_domains' => ['papierkorb.example']], [], '', date('Y-m-d H:i:s'));

    // Erste Anfrage baut die Zuordnung auf: eine schmale Abfrage, gespeichert als Autoload-Option.
    $start = count($db->log);
    $repo = new SiteTableRepository($db, 'cms_');
    T::same(null, $repo->getHubTableIdByDomain('random.example'), 'fremder Host: keine Hub-Site');
    [$count, $sql] = siteTableQueries($db, $start);
    T::same(1, $count, 'Aufbau: eine Abfrage');
    T::check(!str_contains($sql[0] ?? '', 'rows_json') && !str_contains($sql[0] ?? '', 'columns_json'), 'Aufbau liest nur id und settings_json', $sql[0] ?? '');
    $stored = json_decode((string) $db->get_var("SELECT option_value FROM cms_settings WHERE option_name = ? AND autoload = 1", [SiteTableRepository::HUB_DOMAIN_MAP_OPTION]), true);
    T::same(['hub.example.de' => 3, 'www.hub-a.test' => 3], $stored['map'] ?? null, 'gespeicherte Zuordnung (normalisiert, ohne Tabellen und Papierkorb)');

    // Nächste Anfrage (neues Repository, OptionStore neu geladen): fremde Hosts und Hub-Host ohne Abfrage auf site_tables.
    OptionStore::getInstance()->flush();
    $start = count($db->log);
    $repo = new SiteTableRepository($db, 'cms_');
    foreach (['random.example', 'scanner.invalid', 'falsch.example', 'papierkorb.example'] as $host) {
        T::same(null, $repo->getHubTableIdByDomain($host), $host . ': keine Hub-Site');
    }
    T::same(3, $repo->getHubTableIdByDomain('HUB.example.de'), 'Hub-Host: ID aus der Zuordnung');
    T::same(0, siteTableQueries($db, $start)[0], 'keine Abfrage auf site_tables für fremde Hosts und die Hub-Erkennung');
    $start = count($db->log);
    $table = $repo->getHubTableByDomain('hub.example.de');
    $table2 = $repo->getHubTableByDomain('www.hub-a.test');
    // 4.5.1: dieselbe Domain mit und ohne www; andere Unterdomains und die Hauptdomain bleiben außen vor.
    T::same(3, $repo->getHubTableIdByDomain('www.hub.example.de'), 'www-Variante einer eingetragenen Domain');
    T::same(3, (int) ($repo->getHubTableByDomain('hub-a.test')['id'] ?? 0), 'Domain ohne www, eingetragen mit www');
    T::same(null, $repo->getHubTableIdByDomain('www.www.hub.example.de'), 'doppeltes www gilt nicht');
    T::same(null, $repo->getHubTableIdByDomain('x.hub.example.de'), 'andere Unterdomain gilt nicht');
    T::same([3, 3], [(int) ($table['id'] ?? 0), (int) ($table2['id'] ?? 0)], 'Hub-Seite lädt die Zeile');
    [$count, $sql] = siteTableQueries($db, $start);
    T::check($count === 1 && str_contains($sql[0], 'WHERE id = ?'), 'genau eine Abfrage über die ID (kein Vollscan aller Hubs)', implode(' | ', $sql));

    // Verwerfen (Hub-Site gespeichert) → Neuaufbau mit neuer Domain.
    $db->execute('UPDATE cms_site_tables SET settings_json = ? WHERE id = 4', [json_encode(['content_mode' => 'hub', 'hub_domains' => ['neu.example']])]);
    SiteTableRepository::forgetHubDomainMap($db);
    T::same(4, (new SiteTableRepository($db, 'cms_'))->getHubTableIdByDomain('neu.example'), 'nach forgetHubDomainMap(): neue Domain erkannt');

    // Inhaltsversion (schreibende Admin-Anfrage) → Neuaufbau.
    $db->execute('UPDATE cms_site_tables SET settings_json = ? WHERE id = 4', [json_encode(['content_mode' => 'hub', 'hub_domains' => ['neuer.example']])]);
    OptionStore::getInstance()->flush();
    T::same(4, (new SiteTableRepository($db, 'cms_'))->getHubTableIdByDomain('neu.example'), 'ohne Signal: gespeicherte Zuordnung gilt weiter');
    $db->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('site_content_version', ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", [(string) (time() + 5)]);
    T::check(CacheManager::siteContentVersion() > 0, 'Inhaltsversion gesetzt');
    T::same(4, (new SiteTableRepository($db, 'cms_'))->getHubTableIdByDomain('neuer.example'), 'neue Inhaltsversion: Zuordnung neu aufgebaut');

    // Veraltete Zuordnung: die Zeile trägt die Domain nicht mehr → keine Hub-Seite.
    $db->execute('UPDATE cms_site_tables SET settings_json = ? WHERE id = 4', [json_encode(['content_mode' => 'hub', 'hub_domains' => []])]);
    OptionStore::getInstance()->flush();
    T::same(null, (new SiteTableRepository($db, 'cms_'))->getHubTableByDomain('neuer.example'), 'veraltete Zuordnung liefert keine Hub-Seite');

    // Höchstalter: älter als HUB_DOMAIN_MAP_TTL → Neuaufbau.
    $stored = json_decode((string) $db->get_var('SELECT option_value FROM cms_settings WHERE option_name = ?', [SiteTableRepository::HUB_DOMAIN_MAP_OPTION]), true);
    $stored['built_at'] = time() - SiteTableRepository::HUB_DOMAIN_MAP_TTL - 1;
    $db->execute('UPDATE cms_settings SET option_value = ? WHERE option_name = ?', [json_encode($stored), SiteTableRepository::HUB_DOMAIN_MAP_OPTION]);
    T::same(null, (new SiteTableRepository($db, 'cms_'))->getHubTableIdByDomain('neuer.example'), 'abgelaufene Zuordnung neu aufgebaut');
});

// ───────────────────────────── Teil 2: Wegwerf-Installation ─────────────────────────────

if (!ThrowawaySite::available()) {
    T::info(ThrowawaySite::skipNotice());
    T::finish();
}

runLayoutTests();

$adminPassword = 'Admin-Tabellen-2026!x';
$site = ThrowawaySite::create('st', $adminPassword);
$p = $site->pdo;
$insertTable = $p->prepare('INSERT INTO cms_site_tables (id, table_name, table_slug, description, columns_json, rows_json, settings_json) VALUES (?, ?, ?, ?, ?, ?, ?)');
$columns = json_encode([['label' => 'Produkt'], ['label' => 'Preis']]);
$rows = json_encode([['Produkt' => 'Kaffee', 'Preis' => '3,20'], ['Produkt' => '=SUMME(A1)', 'Preis' => '1']], JSON_UNESCAPED_UNICODE);
$exportOn = json_encode(['content_mode' => 'table', 'allow_export_csv' => true, 'allow_export_json' => true]);
foreach ([[1, 'Öffentliche Preisliste'], [2, 'Entwurfstabelle'], [3, 'Interne Preisliste']] as [$id, $name]) {
    $insertTable->execute([$id, $name, 'tabelle-' . $id, '', $columns, $rows, $exportOn]);
}
// 4: veröffentlicht eingebunden, aber ohne gespeicherten Export-Schalter (Standard seit 4.3.6: CSV aus).
$insertTable->execute([4, 'Ohne Schalter', 'tabelle-4', '', $columns, $rows, json_encode(['content_mode' => 'table'])]);
$insertPost = $p->prepare("INSERT INTO cms_pages (title, slug, content, status, author_id, published_at, created_at, updated_at) VALUES (?, ?, ?, ?, 1, NOW() - INTERVAL 1 HOUR, NOW(), NOW())");
$insertPost->execute(['Preise', 'preise', editorJs('Unsere Preise: [site-table id="1"] und [site-table id="4"]'), 'published']);
$p->prepare("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at, created_at, updated_at) VALUES ('Entwurf', 'entwurf', ?, 'draft', 1, NULL, NOW(), NOW())")
    ->execute([editorJs('[site-table id="2"]')]);
$site->clearCache();

T::run('E2E ACCESS-01: CSV- und JSON-Export einer veröffentlichten Tabelle liefern 200 mit Inhalt', static function () use ($site): void {
    $page = $site->request('/preise');
    T::check($page['status'] === 200 && str_contains($page['body'], '/site-table/export/1/csv') && str_contains($page['body'], '/site-table/export/1/json'), 'Seite zeigt die Export-Links', (string) $page['status']);
    T::check(!str_contains($page['body'], '/site-table/export/4/csv'), 'Tabelle ohne gespeicherten Schalter: kein CSV-Link (Standard aus)');

    $csv = $site->request('/site-table/export/1/csv');
    T::same(200, $csv['status'], 'CSV: HTTP 200 (vorher 500)', substr($csv['body'], 0, 300));
    T::check(stripos($csv['headers'], 'Content-Type: text/csv') !== false && str_contains($csv['headers'], '.csv"'), 'CSV: Typ und Dateiname', $csv['headers']);
    T::check(str_contains($csv['body'], 'Produkt;Preis') && str_contains($csv['body'], 'Kaffee;3,20'), 'CSV: Kopf und Zeilen', $csv['body']);
    T::check(str_contains($csv['body'], "\t=SUMME(A1)"), 'CSV: Formel-Injection entschärft');

    $json = $site->request('/site-table/export/1/json');
    T::same(200, $json['status'], 'JSON: HTTP 200');
    $data = json_decode($json['body'], true);
    T::same('Kaffee', $data['rows'][0]['Produkt'] ?? null, 'JSON: Zeilen', substr($json['body'], 0, 300));
    T::same(404, $site->request('/site-table/export/1/xml')['status'], 'unbekanntes Format: 404');
    T::same(404, $site->request('/site-table/export/4/csv')['status'], 'ohne gespeicherten CSV-Schalter: 404');
});

T::run('E2E ACCESS-02: Entwurf und nicht eingebundene Tabellen anonym 404, für Administratoren abrufbar', static function () use ($site, $adminPassword): void {
    foreach ([2 => 'nur im Entwurf', 3 => 'nirgends eingebunden', 999 => 'unbekannt'] as $id => $label) {
        T::same(404, $site->request('/site-table/export/' . $id . '/csv')['status'], 'anonym, ' . $label . ': 404');
    }
    $member = $site->addUser('leser', 'leser@example.test', 'Leser-Passwort-2026!x');
    T::check($member > 0, 'Mitglied angelegt');
    $memberJar = $site->login('leser', 'Leser-Passwort-2026!x');
    T::check($memberJar !== null, 'Anmeldung als Mitglied');
    T::same(404, $site->request('/site-table/export/3/csv', $memberJar)['status'], 'Mitglied, nicht eingebunden: 404');

    $jar = $site->login('admin', $adminPassword);
    T::check($jar !== null, 'Anmeldung als Administrator');
    $admin = $site->request('/site-table/export/3/csv', $jar);
    T::same(200, $admin['status'], 'Administrator: nicht eingebundene Tabelle abrufbar');
    T::check(stripos($admin['headers'], 'Cache-Control: private, no-store') !== false, 'Antwort für Administratoren nicht zwischenspeicherbar', $admin['headers']);
});

T::run('E2E V44-12: CSV in den Editor laden, speichern, ausgeben', static function () use ($site, $adminPassword): void {
    $jar = (string) $site->login('admin', $adminPassword);
    $file = tempnam(sys_get_temp_dir(), 'csv');
    file_put_contents($file, "Produkt;Preis;Neu\nTee;12,50 €;ja\n");
    $upload = static function (array $fields) use ($site, $jar, $file): string {
        $token = LiveSite::csrfToken($site->request('/admin/site-tables?action=edit&id=1', $jar)['body'], 'id="tableForm"');
        $site->request('/admin/site-tables', $jar, ['csrf_token' => $token, 'csv_file' => new CURLFile($file, 'text/csv', 'preise.csv')] + $fields);

        return $site->request('/admin/site-tables?action=edit&id=1', $jar)['body'];
    };
    $before = $site->pdo->query('SELECT rows_json FROM cms_site_tables WHERE id = 1')->fetchColumn();
    $html = $upload(['action' => 'import_csv', 'id' => '1', 'table_name' => 'Öffentliche Preisliste', 'csv_mode' => 'append', 'setting_layout_template' => 'products', 'columns_json' => json_encode([['label' => 'Produkt', 'type' => 'text'], ['label' => 'Preis', 'type' => 'price']]), 'rows_json' => (string) $before]);
    preg_match('/id="rowsJsonInput" value="([^"]*)"/', $html, $match);
    $rows = json_decode(html_entity_decode($match[1] ?? ''), true);
    T::same(['Kaffee', 'Tee', 'ja'], [$rows[0]['Produkt'] ?? null, $rows[2]['Produkt'] ?? null, $rows[2]['Neu'] ?? null], 'neue Zeilen angehängt, neue Spalte ergänzt');
    T::check(str_contains($html, '1 Zeilen aus der CSV-Datei geladen') && str_contains($html, '<option value="products" selected>'), 'Meldung und gewählte Vorlage');
    T::same($before, $site->pdo->query('SELECT rows_json FROM cms_site_tables WHERE id = 1')->fetchColumn(), 'gespeichert ist noch nichts');
    unlink($file);
});

T::run('E2E AIHUB-13: fremder Host-Header ohne Abfrage auf site_tables', static function () use ($site): void {
    $site->pdo->prepare('INSERT INTO cms_site_tables (id, table_name, table_slug, description, columns_json, rows_json, settings_json) VALUES (10, ?, ?, ?, ?, ?, ?)')
        ->execute(['Mein Hub', 'mein-hub', 'Hub-Beschreibung', '[]', json_encode([['title' => 'Karte', 'summary' => str_repeat('Text ', 500)]]), json_encode(['content_mode' => 'hub', 'hub_slug' => 'mein-hub', 'hub_domains' => ['hub.example.test']])]);
    $site->clearCache();
    // Erste Anfrage baut die Zuordnung auf.
    $site->request('/', null, [], ['Host: warmup.example', 'X-Perf-Id: warm']);
    $site->perfStats('warm');
    foreach (['random.example', 'scanner.invalid'] as $n => $host) {
        $site->request('/', null, [], ['Host: ' . $host, 'X-Perf-Id: fremd' . $n]);
        $stats = $site->perfStats('fremd' . $n);
        $hits = array_values(array_filter((array) ($stats['log'] ?? []), static fn (string $sql): bool => str_contains($sql, 'site_tables')));
        T::check(($stats['log'] ?? null) !== null, $host . ': Abfrage-Log vorhanden');
        T::same([], $hits, $host . ': keine Abfrage auf site_tables');
    }
    $hub = $site->request('/', null, [], ['Host: hub.example.test', 'X-Perf-Id: hub']);
    $stats = $site->perfStats('hub');
    $scans = array_values(array_filter((array) ($stats['log'] ?? []), static fn (string $sql): bool => str_contains($sql, 'site_tables') && !str_contains($sql, 'id = ?') && !str_contains($sql, 'table_slug = ?')));
    T::check(str_contains($hub['body'], 'Mein Hub') || preg_match('#^Location: /mein-hub\s*$#mi', $hub['headers']) === 1, 'Hub-Domain wird erkannt (Hub-Site bzw. Weiterleitung auf ihre Adresse)', (string) $hub['status'] . ' ' . $hub['headers']);
    T::same([], $scans, 'Hub-Domain: kein Vollscan der Hub-Zeilen');
});

T::finish();
