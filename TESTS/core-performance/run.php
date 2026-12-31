<?php
/**
 * Abfragebudgets des CMS außerhalb der Community auf echter MariaDB/MySQL (Audit 4.2.0, AP-12.1 und 12.3).
 *
 * Legt eine frische Testinstallation an (Installer wie `install.php`, Schritt 5), füllt sie mit einer gewachsenen Datenmenge
 * (`TESTS/lib/CoreSiteFixture.php`: 5.000 Beiträge, 300 Seiten, 2.000 Benutzer, 10.000 Mediendateien, 20.000 Kommentare,
 * 1.000 Bestellungen, 3.000 Formulareingänge) und ruft die Seiten über den eingebauten PHP-Server auf, mit echtem Login für
 * Mitglied und Administrator. Der Router (`router.php`) zählt jede Anweisung der Anfrage am Server (`Questions`, auch DDL über
 * `getPdo()->exec()`) und hält die SQL-Texte fest. Gemessen wird der zweite Aufruf (warme Zwischenspeicher, Schema-Prüfungen
 * erledigt), wie im Dauerbetrieb.
 *
 * Geprüft wird je Seite:
 *  - Abfragen höchstens BUDGET (gemessener Stand 10.12.2026 als Obergrenze: eine neue Abfrage lässt die Suite scheitern, eine
 *    eingesparte darf das Budget senken);
 *  - kein Muster öfter als N_PLUS_ONE_MAX mal (N+1: dieselbe Abfrage je Zeile einer Liste);
 *  - keine Schema-Arbeit im Dauerbetrieb (CREATE, ALTER, SHOW COLUMNS/INDEX);
 *  - Folgeseiten einer Liste brauchen nicht mehr Abfragen als die erste.
 *
 * Vorher laufen die Prüfungen ohne Datenbankserver aus `contracts.php` (SQLite-Attrappen, Dateisystem). Der Teil mit Budgets
 * läuft nur mit Datenbank (sonst Hinweis, Exit 0):
 *
 *   CMS_TEST_DB_HOST='127.0.0.1;port=3306' CMS_TEST_DB_USER=root CMS_TEST_DB_PASS=… php TESTS/core-performance/run.php [-v]
 *
 * `CMS_TEST_PERF_SCALE` (Standard 1) skaliert die Datenmenge. Die Budgets hängen nicht von ihr ab, mit einer Ausnahme: Stapelabfragen
 * mit fester Stapelgröße (`batchedLookups()`, z. B. der Verwendungsindex der Mediathek mit 200 Pfaden je Abfrage) zählen als eine
 * Abfrage, wenn alle Stapel bis auf den letzten voll sind. Ihre Zahl wächst mit der Datenmenge (Medienordner mit 4.160 Dateien bei
 * Faktor 10: 21 statt 3 Stapel, Audit 4.2 NEW-02); ein Rückfall auf eine Abfrage je Zeile fällt als nicht voller Stapel auf.
 *
 * Lasttest (Audit 4.2 AP-12, Lasttest außerhalb der Community): Mit `CMS_TEST_LOAD=1` folgt ein paralleler Lauf über die wichtigsten
 * Seiten (eingebauter PHP-Server mit 8 Prozessen, `CMS_TEST_LOAD_REQUESTS` Aufrufe je Seite, Standard 40, davon 8 gleichzeitig) mit
 * p95-Grenzen je Seite (`CMS_TEST_LOAD_P95_FRONTEND`, Standard 2000 ms; `CMS_TEST_LOAD_P95_ADMIN`, Standard 4000 ms). Ohne
 * `CMS_TEST_PERF_SCALE` gilt dann Faktor 10 (50.000 Beiträge, 30.000 Formulareingänge). Die Zeiten des eingebauten Servers sind
 * Vergleichswerte; harte Prüfungen bleiben Abfragezahl und EXPLAIN. Nicht Teil von `run-all.php`-Läufen ohne die Variable:
 *
 *   CMS_TEST_LOAD=1 CMS_TEST_DB_HOST=… CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/core-performance/run.php
 *
 * Zeilenaktionen der Admin-Listen im echten Browser (Audit 4.3.6): `row-actions.cjs` mit node und Playwright (Chromium), sonst Hinweis.
 *
 * Die Testinstallation (`<temp>/cms-core-performance-<präfix><pid>-<zufall>`, Datenbank gleichen Namens) verlinkt `admin/`, `core/`,
 * `includes/` usw. per symbolischer Verknüpfung in dieses Repository: Dateien darin NICHT bearbeiten, das ändert den Arbeitsbaum.
 * Für Messungen mit geändertem Code `CMS_TEST_PERF_COPY=1` setzen (echte Kopie statt Verknüpfungen) und mit `CMS_TEST_PERF_KEEP=1`
 * stehen lassen. Der Zufallsanteil trennt parallele Läufe auch dort, wo jeder Prozess dieselbe PID hat (Container: PID 1).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';
require_once dirname(__DIR__) . '/lib/CoreSiteFixture.php';

T::$verbose = in_array('-v', $argv ?? [], true);

/** Höchstzahl gleicher Abfragemuster je Seite (Werte als Platzhalter). */
const N_PLUS_ONE_MAX = 4;

/**
 * Seiten und Budgets: [Bezeichnung, Pfad, Konto (null = Gast), Budget (Anweisungen je Anfrage), erwarteter Status].
 * Vorher-Werte aus der Messung vom 10.12.2026 stehen im AP-12-Bericht (Nachtrag, Tabelle „Abfragen je Seite“). Am 13.12.2026
 * gesenkt (AP-12 INFO-12): Versionsstände von Wissensdatenbank, Newsletter und integrierten Plugins kommen aus dem Options-Cache,
 * die Tabellenprüfung des Newsletters läuft einmal je Codestand (Frontend 3 bis 4, Adminbereich 10 Abfragen weniger).
 *
 * @return list<array{0: string, 1: string, 2: ?string, 3: int, 4: int}>
 */
function pages(): array
{
    return [
        // AP-436-13 (PERF-10, gemessen 27.12.2026): das Theme prüft optionale Seiten (Impressum, Datenschutz, Über uns) mit einer
        // zwischengespeicherten Abfrage statt getPageBySlug() je Slug: 3 Abfragen weniger je Gastseite. Der Beitrag liest dafür das
        // öffentliche Autorenprofil (THEME-21, 2 Abfragen): 25 → 24. /sitemap mit eigener Vorlage: 24 → 18.
        // AP-436-04 (PERF-19/20/21) spart auf Blog, Schlagwort und Autor je eine weitere Abfrage; beide Einsparungen addieren sich.
        ['Startseite', '/', null, 19, 200],
        ['Blog', '/blog', null, 17, 200],
        ['Blog Seite 50', '/blog?page=50', null, 17, 200],
        ['Beitrag', '/blog/beitrag-4000', null, 24, 200],
        ['Seite', '/seite-5', null, 19, 200],
        ['Kategorie', '/kategorie/kategorie-3', null, 20, 200],
        ['Schlagwort', '/tag/schlagwort-5', null, 18, 200],
        ['Autor', '/author/user-1', null, 21, 200],
        ['Suche', '/search?q=Technik', null, 26, 200],
        ['Suche ohne Treffer', '/search?q=xyznichtda', null, 24, 200],
        ['404', '/gibt-es-nicht-12345', null, 19, 404],
        ['RSS-Feed', '/feed', null, 10, 200],
        ['HTML-Sitemap', '/sitemap', null, 18, 200],
        // AP-436-13 (THEME-02): eigene Vorlage statt index.php mit Startseiten-Listen.
        ['Autorenübersicht', '/authors', null, 16, 200],
        ['Mitglied: Übersicht', '/member/dashboard', 'member', 35, 200],
        ['Mitglied: Profil', '/member/profile', 'member', 24, 200],
        ['Mitglied: Benachrichtigungen', '/member/notifications', 'member', 25, 200],
        ['Mitglied: Abo', '/member/subscription', 'member', 28, 200],
        ['Mitglied: Rechnungen', '/member/invoices', 'member', 24, 200],
        ['Mitglied: Dateien', '/member/media', 'member', 24, 200],
        ['Admin: Übersicht', '/admin', 'admin', 40, 200],
        ['Admin: Beiträge', '/admin/posts', 'admin', 29, 200],
        ['Admin: Seiten', '/admin/pages', 'admin', 29, 200],
        ['Admin: Benutzer', '/admin/users', 'admin', 40, 200],
        ['Admin: Medien', '/admin/media', 'admin', 19, 200],
        // Stapelabfragen des Verwendungsindex zählen als eine (batchSummary(), Audit 4.2 NEW-02): 25 → 23 (gemessen 27.12.2026).
        ['Admin: Medienordner', '/admin/media?path=2025/03', 'admin', 23, 200],
        ['Admin: Bestellungen', '/admin/orders', 'admin', 26, 200],
        ['Admin: Formulare', '/admin/forms', 'admin', 26, 200],
        ['Admin: Formulareingänge', '/admin/form-submissions', 'admin', 21, 200],
        ['Admin: Kommentare', '/admin/comments', 'admin', 19, 200],
    ];
}

/** Folgeseiten, die nicht mehr Abfragen brauchen dürfen als die erste Seite: [Bezeichnung, erste Seite, Folgeseite, Konto]. */
function pagedLists(): array
{
    return [
        ['Admin: Benutzer', '/admin/users', '/admin/users?page=20', 'admin'],
        // Audit 4.3.6 (PERF-03): Beiträge, Seiten und Kommentare seitenweise wie die Benutzerliste.
        ['Admin: Beiträge', '/admin/posts', '/admin/posts?page=50', 'admin'],
        ['Admin: Seiten', '/admin/pages', '/admin/pages?page=5', 'admin'],
        ['Admin: Kommentare', '/admin/comments', '/admin/comments?page=300', 'admin'],
        // Audit 4.3.6 (PERF-03, PERF-13, Nachprüfung): Bestellungen, Hub-Sites und Tabellen lasen fest die neuesten 200 Einträge.
        ['Admin: Bestellungen', '/admin/orders', '/admin/orders?page=10', 'admin'],
        ['Admin: Hub-Sites', '/admin/hub-sites', '/admin/hub-sites?page=2', 'admin'],
        ['Admin: Tabellen', '/admin/site-tables', '/admin/site-tables?page=2', 'admin'],
        ['Blog', '/blog', '/blog?page=50', null],
        ['Kategorie', '/kategorie/kategorie-3', '/kategorie/kategorie-3?page=20', null],
    ];
}

/**
 * Muster mit eigener Obergrenze statt N_PLUS_ONE_MAX, mit Grund. Es sind Abfragen je Einstellung, Einstellungsgruppe oder Status,
 * nicht je Listenzeile; ihre Zahl hängt nicht von der Datenmenge ab. PHP_INT_MAX steht für Muster, deren Zahl die Seite selbst
 * festlegt (Gruppen, Status-Reiter).
 */
function repeatLimit(string $pattern): int
{
    return [
        // SettingsService::getGroup(): eine Abfrage je Gruppe und Anfrage (Gruppen der Admin-Seiten), gemerkt je Anfrage.
        'SELECT option_name, option_value FROM cms_settings WHERE option_name LIKE ? ORDER BY option_name ASC' => PHP_INT_MAX,
        // Einzelne Einstellungen mit autoload = 0: die Schalter einer Seite, je Schlüssel einmal (Benutzerliste:
        // Mitgliederbereich und Abo-Sichtbarkeit). Die Versionsstände je Anfrage kommen seit 4.2.12 aus dem Options-Cache
        // (vorher Grenze 6). Eine Abfrage je Listenzeile überschreitet die Grenze.
        'SELECT option_value FROM cms_settings WHERE option_name = ? LIMIT N' => 3,
    ][$pattern] ?? N_PLUS_ONE_MAX;
}

/** Abfragen des CSV-Exports ohne die Stapel (Anmeldung, Rechte, Einstellungen, Audit-Eintrag; gemessen 27.12.2026). */
const CSV_EXPORT_BASE = 10;

/** Gleichzeitige Aufrufe und Prozesse des eingebauten Servers im Lasttest. */
const LOAD_CONCURRENCY = 8;

/**
 * Seiten des Lasttests: [Pfad, Konto, Grenze (frontend, admin oder info = nur Hinweis), erlaubte Status].
 * Der Medienordner ist ohne Seitenaufteilung (FOLGEAUDIT-AP-12 INFO-13, UI-Entscheidung offen): Faktor 10 = 4.160 Dateien, 41 MB
 * HTML, p95 rund 7 s; deshalb nur Hinweis. Ebenso die Suchen (LIKE über Titel, Auszug und Inhalt, jede Zeile wird gelesen; die
 * Kategoriesuche liest seit 4.3.5 nur die Beiträge der Kategorie): bei Faktor 10 unter Last p95 mehrere Sekunden, offen. Die Suche
 * drosselt viele Aufrufe einer Adresse bewusst (429).
 *
 * @return list<array{0: string, 1: ?string, 2: string, 3: list<int>}>
 */
function loadPages(): array
{
    return [
        ['/', null, 'frontend', [200]],
        ['/blog', null, 'frontend', [200]],
        ['/blog?page=50', null, 'frontend', [200]],
        ['/blog/beitrag-4000', null, 'frontend', [200]],
        ['/kategorie/kategorie-3', null, 'frontend', [200]],
        ['/kategorie/kategorie-9', null, 'frontend', [200]],
        ['/kategorie/kategorie-3?page=20', null, 'frontend', [200]],
        ['/tag/schlagwort-5', null, 'frontend', [200]],
        ['/kategorie/kategorie-3?q=Nummer+12', null, 'info', [200]],
        ['/search?q=Technik', null, 'info', [200, 429]],
        ['/gibt-es-nicht-12345', null, 'frontend', [404]],
        ['/feed', null, 'frontend', [200]],
        ['/sitemap', null, 'frontend', [200]],
        ['/member/dashboard', 'member', 'admin', [200]],
        ['/admin', 'admin', 'admin', [200]],
        ['/admin/posts', 'admin', 'admin', [200]],
        ['/admin/users', 'admin', 'admin', [200]],
        ['/admin/orders', 'admin', 'admin', [200]],
        ['/admin/form-submissions', 'admin', 'admin', [200]],
        ['/admin/form-submissions?status=new', 'admin', 'admin', [200]],
        ['/admin/comments', 'admin', 'admin', [200]],
        ['/admin/media?path=2025/03', 'admin', 'info', [200]],
    ];
}

if (($argv[1] ?? '') === '--install') {
    installSite((string) $argv[2], (string) $argv[3]);
    exit(0);
}
if (($argv[1] ?? '') === '--save-hook') {
    runSaveHook((string) $argv[2], (int) $argv[4]);
    exit(0);
}
if (($argv[1] ?? '') === '--cron-daily') {
    runDailyCron((string) $argv[2]);
    exit(0);
}
if (($argv[1] ?? '') === '--db-update-v29') {
    exit(runSchemaV29Update((string) $argv[2]));
}
if (($argv[1] ?? '') === '--cli') {
    cliTask((string) $argv[2], (string) $argv[3], array_slice($argv, 4));
    exit(0);
}

// Ohne Datenbankserver: Sprachkatalog-Cache, Rechte je Rolle, Verschiebe-Ziele, Kategorie-Zahlen (läuft immer).
require __DIR__ . '/contracts.php';

$host = (string) getenv('CMS_TEST_DB_HOST');
if ($host === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl')) {
    $why = 'übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)';
    echo '  ' . $why . PHP_EOL;
    T::info($why);
    T::finish();
}

// Audit 4.2 NEW-03: Präfix, PID und Zufall, damit parallele oder stehengelassene Läufe (Container: immer PID 1) sich nicht
// gegenseitig die Installation überschreiben oder löschen.
$dbName = TestDatabasePrefix::resolve('cperf_') . getmypid() . '_' . bin2hex(random_bytes(3));
$siteDir = sys_get_temp_dir() . '/cms-core-performance-' . $dbName;
$server = null;
register_shutdown_function(static function () use (&$server, $dbName, $siteDir): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (getenv('CMS_TEST_PERF_KEEP') === '1') {
        echo '  Testinstallation bleibt stehen: ' . $siteDir . ' (Datenbank ' . $dbName . ')' . PHP_EOL;

        return;
    }
    try {
        adminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (\Throwable) {
    }
    removeTree($siteDir);
});

$started = microtime(true);
buildSite($siteDir);
// Audit 4.3.6 (PERF-08): Laufzeit-Flags einer früheren Installation in derselben Datenbank (Neuinstallation). Der Installer muss sie
// verwerfen; geprüft im Test „Existenz-Cache: Neuinstallation …“.
file_put_contents($siteDir . '/cache/db_runtime_exists_cms_staleinstall.flag', (string) json_encode(['t:cms_posts' => [false, time()], 'c:cms_posts.title' => [false, time()]]));
file_put_contents($siteDir . '/cache/db_runtime_orders_module_cms_stale.flag', '');
adminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
adminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --install ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($dbName), $code);
if ($code !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)');
    T::finish();
}
$loadTest = getenv('CMS_TEST_LOAD') === '1';
$scale = max(0.05, (float) (getenv('CMS_TEST_PERF_SCALE') ?: ($loadTest ? 10 : 1)));
$sizes = array_map(static fn (int $n): int => max(10, (int) round($n * $scale)), CoreSiteFixture::DEFAULT_SIZES);
$sizes['media'] = max(500, $sizes['media']);
$seeded = CoreSiteFixture::seed(sitePdo($dbName), 'cms_', $sizes, $siteDir . '/uploads');
// Medien-Verwendungsindex als aufgebaut markieren und füllen wie nach dem Lauf unter Medien → Werkzeuge (Ordneransicht nutzt ihn).
seedMediaUsage(sitePdo($dbName), $seeded);
// Schema v29 wie nach dem Datenbank-Update: Die Fixture schreibt nach der Installation, die Übernahmen (published_at, Freitext-Schlagwörter,
// post_tag_rel.sort_at) holt bei mehr als 5 000 Zeilen erst das ausdrückliche Update nach (bei kleineren Tabellen schon der erste Aufruf).
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --db-update-v29 ' . escapeshellarg($siteDir), $v29Code);
T::same(0, $v29Code, 'Schema v29: Indizes und Datenübernahmen wie im Datenbank-Update erledigt');
// AP-436-13: Ausgangslage für die Theme-Prüfungen (vor dem ersten Aufruf, damit kein Zwischenspeicher ältere Werte hält).
prepareThemeChecks(sitePdo($dbName), $siteDir);
// Audit 4.3.6 (PERF-03): Tabellen und Hub-Sites für die seitenweisen Listen (mehr als 50 je Liste, die Fixture legt keine an).
seedSiteTables(sitePdo($dbName), 120, 110);
T::info(sprintf('Testinstallation: %d Beiträge, %d Seiten, %d Benutzer, %d Medien, %d Kommentare in %.1f s', $seeded['posts'], $seeded['pages'], $seeded['users'], $seeded['media'], $seeded['comments'], microtime(true) - $started));

[$server, $base] = startServer($siteDir);
$stats = $siteDir . '/perf-stats';
$jars = [];

T::run('Anmeldung für Mitglied und Administrator', static function () use ($base, &$jars): void {
    $jars['admin'] = login($base, 'admin', 'Admin-Perf-2026!x');
    $jars['member'] = login($base, 'user41', 'Test-Passwort-2026!');
    T::check($jars['admin'] !== null, 'Administrator angemeldet');
    T::check($jars['member'] !== null, 'Mitglied angemeldet');
});

T::run('Abfragen je Seite: Budget, kein N+1, keine Schema-Arbeit (zweiter Aufruf)', static function () use ($base, $stats, &$jars): void {
    $total = 0;
    foreach (pages() as [$label, $path, $account, $budget, $status]) {
        $jar = $account !== null ? ($jars[$account] ?? null) : null;
        if ($account !== null && $jar === null) {
            T::check(false, $label . ': Konto ' . $account . ' nicht angemeldet');
            continue;
        }
        request($base, $path, $jar, $stats, null);
        $page = request($base, $path, $jar, $stats, 'p' . md5($path . $account));
        T::same($status, $page['status'], $label . ': Status ' . $status);
        $questions = budgetQuestions($page);
        $total += $questions;
        T::check($questions <= $budget, $label . ': ' . $questions . ' Abfragen (Budget ' . $budget . ')', patternReport($page['log']));
        $batches = batchSummary($page['log']);
        T::check($batches['problems'] === [], $label . ': Stapelabfragen voll (höchstens der letzte Stapel kleiner)', implode("\n", $batches['problems']));
        foreach ($batches['families'] as $family => [$statements, $values]) {
            if ($statements > 1) {
                T::info(sprintf('%-30s %s: %d Stapel für %d Werte (als eine Abfrage gezählt)', $label, $family, $statements, $values));
            }
        }
        $repeats = array_filter(patterns($batches['log']), static fn (int $count, string $pattern): bool => $count > repeatLimit($pattern), ARRAY_FILTER_USE_BOTH);
        T::check($repeats === [], $label . ': kein Abfragemuster öfter als ' . N_PLUS_ONE_MAX . ' mal', implode("\n", array_map(static fn (string $sql, int $n): string => $n . ' × ' . substr($sql, 0, 200), array_keys($repeats), $repeats)));
        $ddl = array_values(array_filter($page['log'], static fn (string $sql): bool => preg_match('/^\s*(CREATE|ALTER|DROP|SHOW\s+(FULL\s+)?(COLUMNS|INDEX))\b/i', $sql) === 1));
        T::check($page['ddl'] === 0, $label . ': keine Schema-Arbeit im Dauerbetrieb (' . $page['ddl'] . ' laut Server)', implode("\n", array_map(static fn (string $sql): string => substr(preg_replace('/\s+/', ' ', $sql) ?? '', 0, 160), $ddl)));
        // Audit 4.3.6 (PERF-08): Existenzprüfungen für Tabellen und Spalten kommen nach dem ersten Aufruf aus dem Cache bzw. dem
        // Schemastand, nicht je Seitenaufruf aus information_schema.
        $schemaQueries = array_values(array_filter($page['log'], static fn (string $sql): bool => stripos($sql, 'information_schema') !== false));
        T::check($schemaQueries === [], $label . ': keine information_schema-Abfrage im Dauerbetrieb (' . count($schemaQueries) . ')', implode("\n", array_map(static fn (string $sql): string => substr(preg_replace('/\s+/', ' ', $sql) ?? '', 0, 160), $schemaQueries)));
        T::info(sprintf('%-30s %3d Abfragen (Budget %d)', $label, $questions, $budget));
    }
    T::info('Summe aller Seiten: ' . $total . ' Abfragen');
});

// AP-436-13 (Audit 4.3.6): Ausgabe des Standard-Themes am echten Seitenaufruf. Die Ausgangslage legt prepareThemeChecks() an.
T::run('Theme cms-default: Rahmen, Auszüge, Autor, Logo, Titelbild, Newsletter, Seitenabfragen (Audit 4.3.6, AP-436-13)', static function () use ($base, $stats, $dbName): void {
    $pages = [];
    foreach (themeCheckPaths() as $path) {
        request($base, $path, null, $stats, null);
        $pages[$path] = request($base, $path, null, $stats, 't' . md5($path));
    }

    // THEME-02: /sitemap und /authors haben eigene Vorlagen; index.php band header.php und footer.php ein zweites Mal ein.
    foreach (['/', '/blog', '/sitemap', '/authors', '/blog/beitrag-4000'] as $path) {
        $body = $pages[$path]['body'];
        T::same(200, $pages[$path]['status'], $path . ': Status 200');
        T::same(1, substr_count($body, '<footer class="site-footer"'), $path . ': genau ein Seitenfuß');
        T::same(1, substr_count($body, '<header class="site-header'), $path . ': genau ein Seitenkopf');
        preg_match_all('/\sid="([^"]+)"/', $body, $ids);
        $duplicates = array_keys(array_filter(array_count_values($ids[1]), static fn (int $n): bool => $n > 1));
        T::check($duplicates === [], $path . ': keine doppelten id-Attribute', implode(', ', $duplicates));
    }
    foreach (['/sitemap', '/authors'] as $path) {
        T::same(1, preg_match_all('/<h1[\s>]/', $pages[$path]['body']), $path . ': genau eine h1');
    }
    T::check(preg_match('#<title>Seitenübersicht\b#u', $pages['/sitemap']['body']) === 1, '/sitemap: Titel nennt die Seitenübersicht');
    T::check(preg_match('#<title>Autorinnen und Autoren\b#u', $pages['/authors']['body']) === 1, '/authors: Titel nennt die Autorenübersicht');
    T::check(str_contains($pages['/sitemap']['body'], '/blog/beitrag-5000') && str_contains($pages['/sitemap']['body'], '/seite-5"'), '/sitemap listet Beiträge und Seiten');
    T::check(str_contains($pages['/authors']['body'], '/author/user-2"') && str_contains($pages['/authors']['body'], 'Mitglied 2<'), '/authors listet Autorinnen und Autoren mit Profil-Link');

    // THEME-16: Login-Namen erscheinen nicht als Autor (user30 hat keinen Anzeigenamen und schrieb Beitrag 5000, das Titelthema
    // der Startseite). Startseite und /authors fragt das Theme selbst ab; Blog, Einzelbeitrag, Autorenseite und Feed liefert der
    // Core (ThemeRouter, MemberService, FeedService), der bis 4.3.5 auf den Login-Namen zurückfiel.
    foreach (['/', '/authors', '/blog', '/blog/beitrag-5000', '/author/user-30', '/feed'] as $path) {
        T::same(200, $pages[$path]['status'], $path . ': Status 200');
        T::check(!str_contains($pages[$path]['body'], 'user30'), $path . ': Login-Name „user30“ erscheint nicht als Autor');
    }
    T::check(preg_match('#<div class="meta-author">\s*<div class="avatar-xs">RE</div>\s*Redaktion#', $pages['/']['body']) === 1, 'Startseite: ohne Anzeigenamen „Redaktion“');
    $authorPage = $pages['/author/user-30']['body'];
    T::check(preg_match('#<h1[^>]*>\s*Redaktion\s*</h1>#', $authorPage) === 1 && preg_match('#<title>Redaktion\b#u', $authorPage) === 1, '/author/user-30: Überschrift und Titel „Redaktion“');
    T::check(preg_match('#<div class="name">Redaktion</div>#', $pages['/blog/beitrag-5000']['body']) === 1, '/blog/beitrag-5000: Autor „Redaktion“ in der Autorenzeile');
    T::check(str_contains($pages['/feed']['body'], '<author>Redaktion</author>'), '/feed: Autor „Redaktion“');

    // THEME-01: Auszüge sind Text: kein Editor.js-JSON (Beitrag 5000 ohne Auszug), Sonderzeichen einmal escapt (Beitrag 4989).
    foreach (['/', '/blog'] as $path) {
        $body = $pages[$path]['body'];
        T::check(!str_contains($body, '{&quot;time') && !str_contains($body, '&quot;blocks&quot;') && !str_contains($body, '{"time"'), $path . ': kein Editor.js-JSON im Auszug');
        T::check(!str_contains($body, '&amp;amp;') && !str_contains($body, '&amp;quot;') && !str_contains($body, '&amp;lt;'), $path . ': nichts doppelt escapt');
    }
    T::check(str_contains($pages['/blog']['body'], 'Tom &amp; Jerry sagen &quot;Hallo&quot;'), '/blog: Auszug mit &, Anführungszeichen einmal escapt');
    // Beiträge der Startseiten-Liste (4988) und des Kartenrasters (4984) ohne eigenen Auszug: der Auszug kommt aus dem Editor.js-Inhalt
    // (home.php: `$post->excerpt ?: meridian_excerpt($post->content)`). Bis 1.1.1 stand dort das JSON ({&quot;time…).
    $home = $pages['/']['body'];
    $listExcerpt = preg_match('#/blog/beitrag-4988".*?<div class="art-excerpt">(.*?)</div>#s', $home, $m) === 1 ? trim($m[1]) : '';
    $cardExcerpt = preg_match('#/blog/beitrag-4984".*?<p>(.*?)</p>#s', $home, $m) === 1 ? trim($m[1]) : '';
    foreach (['Artikelliste (4988)' => [$listExcerpt, 'Beitrag 4988'], 'Kartenraster (4984)' => [$cardExcerpt, 'Beitrag 4984']] as $label => [$excerpt, $heading]) {
        T::check(str_starts_with($excerpt, $heading . ' Dieser Absatz beschreibt'), 'Startseite, ' . $label . ': Auszug ohne eigenen Auszug ist Text aus dem Inhalt', $excerpt);
        T::check(!str_contains($excerpt, '{') && !str_contains($excerpt, '&quot;') && !str_contains($excerpt, '<'), 'Startseite, ' . $label . ': kein Editor.js-JSON, kein Markup', $excerpt);
    }

    // THEME-07: leerer Logo-Text (im Customizer gespeichert) zeigt den Seitennamen statt eines leeren Logos.
    T::check(str_contains($pages['/']['body'], '<span class="logo-word">Leistungstest</span>'), 'Logo zeigt bei leerem Logo-Text den Seitennamen');
    T::check(preg_match('/class="site-logo" aria-label="[^"]*Leistungstest/', $pages['/']['body']) === 1, 'Logo-Link nennt den Seitennamen');

    // THEME-15: Titelbild mit srcset aus erzeugten Größen, Alternativtext aus der Mediathek, hohe Ladepriorität.
    $single = $pages['/blog/beitrag-4000']['body'];
    $hero = preg_match('#<picture[^>]*>.*?</picture>#s', $single, $m) === 1 ? $m[0] : '';
    T::check(str_contains($hero, 'srcset="') && str_contains($hero, '-small.jpg 400w'), 'Beitrag: Titelbild mit srcset', $hero);
    T::check(str_contains($hero, 'alt="Alternativtext 8000"'), 'Beitrag: Alternativtext aus der Mediathek', $hero);
    T::check(str_contains($hero, 'fetchpriority="high"') && !str_contains($hero, 'loading="lazy"'), 'Beitrag: Titelbild ohne lazy, mit fetchpriority="high"', $hero);
    // Der Alternativtext wird je Bildpfad gelesen (meridian_media_alt_text, gemerkt bis zur nächsten Änderung der Seite). Ohne Index
    // auf media.filepath las jede dieser Abfragen nach einer Änderung die ganze Mediathek (EXPLAIN: type ALL).
    $altSql = 'SELECT alt_text FROM cms_media WHERE filepath = ? LIMIT 1';
    T::check(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/CMS/themes/cms-default/functions.php'), '"SELECT alt_text FROM {$db->getPrefix()}media WHERE filepath = ? LIMIT 1"'), 'meridian_media_alt_text() nutzt die geprüfte Anweisung');
    $plan = explainRows(sitePdo($dbName), $altSql, [CoreSiteFixture::mediaPath(8000)]);
    $mediaRow = array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === 'cms_media'))[0] ?? [];
    T::check(($mediaRow['type'] ?? 'ALL') !== 'ALL' && ($mediaRow['key'] ?? null) === 'idx_media_filepath', 'Alternativtext nach Pfad: über idx_media_filepath, kein Vollscan (' . ($mediaRow['type'] ?? '?') . ', ' . ($mediaRow['key'] ?? 'kein Index') . ')', (string) json_encode($plan));

    // THEME-21: kein erfundener Biografietext im Autorenkasten.
    T::check(!str_contains($single, 'Konzipiert, verdichtet und veröffentlicht'), 'Beitrag: keine erfundene Autorenbiografie');

    // THEME-20: das Newsletter-Widget führt auf die Anmeldeseite, nicht in die Registrierung.
    T::check(preg_match('#class="newsletter-widget__button" href="[^"]*/newsletter"#', $pages['/']['body']) === 1, 'Startseite: Newsletter-Widget verlinkt /newsletter');
    T::check(preg_match('#<form[^>]*action="[^"]*/register#', $pages['/']['body']) !== 1, 'Startseite: kein Newsletter-Formular an die Registrierung');

    // PERF-10: optionale Seiten (Impressum, Datenschutz, Über uns) ohne getPageBySlug() je Slug (SELECT * mit Inhalt).
    foreach ($pages as $path => $page) {
        $full = array_values(array_filter($page['log'], static fn (string $sql): bool => preg_match('/^\s*SELECT \* FROM cms_pages WHERE \(?slug/i', $sql) === 1));
        $allowed = in_array($path, ['/seite-5', '/gibt-es-nicht-12345'], true) ? 1 : 0; // die Seite selbst bzw. die Slug-Suche des Routers
        T::check(count($full) <= $allowed, $path . ': höchstens ' . $allowed . ' Seitenabfrage nach Slug mit allen Spalten (' . count($full) . ')', implode("\n", $full));
    }
});

// Audit 4.3.6 (PERF-08): Der requestübergreifende Existenz-Cache darf keine Fehlanzeige über Schemaarbeit mit getPdo()->exec()
// (ohne Database::noteWrite()) hinweg behalten. Erster Entwurf: Bei der Installation legte SchemaManager::ensurePostLocaleColumns()
// die Spalten has_locale_* an, sah sie danach als fehlend und ließ die Indizes idx_status_locale_* weg (Kategoriearchiv ab
// Faktor 5 ohne Index, Option posts_locale_columns = 0).
T::run('Existenz-Cache: Einträge stimmen mit der Datenbank, Schemaarbeit der Installation vollständig (Audit 4.3.6 PERF-08)', static function () use ($dbName, $siteDir): void {
    $files = glob($siteDir . '/cache/db_runtime_exists_*.flag') ?: [];
    T::same(1, count($files), 'eine Cache-Datei der Existenzprüfungen unter cache/');
    $entries = $files !== [] ? json_decode((string) file_get_contents($files[0]), true) : null;
    T::check(is_array($entries) && $entries !== [], 'Cache-Datei enthält Einträge');
    $pdo = sitePdo($dbName);
    $wrong = [];
    foreach (is_array($entries) ? $entries : [] as $key => $entry) {
        if ($key === '_flushed') {
            // Zeitpunkt der letzten Bereinigung (Schutz vor veralteten Rückschreibungen), kein Eintrag.
            continue;
        }
        if (preg_match('/^t:([A-Za-z0-9_]+)$/', (string) $key, $m) === 1) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $stmt->execute([$m[1]]);
        } elseif (preg_match('/^c:([A-Za-z0-9_]+)\.([A-Za-z0-9_]+)$/', (string) $key, $m) === 1) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $stmt->execute([$m[1], $m[2]]);
        } else {
            $wrong[] = $key . ' (Schlüssel)';
            continue;
        }
        if (((int) $stmt->fetchColumn() > 0) !== (bool) ($entry[0] ?? null)) {
            $wrong[] = $key . ' => ' . json_encode($entry);
        }
    }
    T::same([], $wrong, 'jeder Eintrag (' . count(is_array($entries) ? $entries : []) . ') entspricht der Datenbank');
    $indexes = array_unique(array_column($pdo->query("SHOW INDEX FROM cms_posts WHERE Key_name LIKE 'idx_status_locale%'")->fetchAll(\PDO::FETCH_ASSOC), 'Key_name'));
    sort($indexes);
    T::same(['idx_status_locale_de', 'idx_status_locale_en'], array_values($indexes), 'Installation legt idx_status_locale_de und _en an');
    T::same('1', (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'posts_locale_columns'")->fetchColumn(), 'Option posts_locale_columns = 1');
});

// Audit 4.3.6 (PERF-08, Nachprüfung): Der Cache wurde nur im Web-Request bereinigt. persistentSchemaCacheFile() lieferte auf der
// Konsole '' – DDL aus Cron oder Konsole (`backup:restore`, Plugin-Updates) und flushSchemaCache() ließen die Datei der Web-Requests
// unverändert, Fehlanzeigen blieben fünf Minuten, Treffer eine Stunde stehen. Und cleanDatabase() des Installers löscht die Tabellen
// über eine eigene Verbindung, ohne cache/db_runtime_*.flag zu verwerfen.
T::run('Existenz-Cache: DDL und flushSchemaCache() auf der Konsole wirken auf Web-Requests, Neuinstallation verwirft alte Flags (Audit 4.3.6 PERF-08)', static function () use ($dbName, $base, $siteDir): void {
    T::check(!is_file($siteDir . '/cache/db_runtime_exists_cms_staleinstall.flag'), 'Installer: Existenz-Cache einer früheren Installation verworfen (cache/db_runtime_exists_*.flag)');
    T::check(!is_file($siteDir . '/cache/db_runtime_orders_module_cms_stale.flag'), 'Installer: Laufzeit-Flags einer früheren Installation verworfen (cache/db_runtime_*.flag)');

    $probe = static function () use ($base): array {
        $response = request($base, '/__perf/schema-exists?t[]=cms_exp_plugin&c[]=cms_posts.exp_col', null, '', null);
        $decoded = json_decode($response['body'], true);

        return is_array($decoded) ? $decoded : ['error' => substr($response['body'], 0, 300)];
    };
    $entries = static function () use ($siteDir): array {
        $merged = [];
        foreach (glob($siteDir . '/cache/db_runtime_exists_*.flag') ?: [] as $file) {
            $merged += (array) json_decode((string) file_get_contents($file), true);
        }

        return $merged;
    };
    $expect = static fn (bool $table, bool $column): array => ['t:cms_exp_plugin' => $table, 'c:cms_posts.exp_col' => $column];
    $foreign = sitePdo($dbName);
    $foreign->exec('DROP TABLE IF EXISTS cms_exp_plugin');

    T::same($expect(false, false), $probe(), 'Web: Tabelle und Spalte fehlen');
    $cached = $entries();
    T::same([false, false], [$cached['t:cms_exp_plugin'][0] ?? null, $cached['c:cms_posts.exp_col'][0] ?? null], 'Web: Fehlanzeigen in der Cache-Datei');

    // Konsole: Plugin-Tabelle und Spalte über getPdo()->exec() (ohne flushSchemaCache()).
    $out = cliTaskRun($siteDir, 'exec', ['CREATE TABLE cms_exp_plugin (id INT UNSIGNED NOT NULL PRIMARY KEY)', 'ALTER TABLE cms_posts ADD COLUMN exp_col INT NULL']);
    T::same('ok', $out['status'] ?? $out, 'Konsole: CREATE TABLE und ALTER TABLE über getPdo()->exec()');
    $cached = $entries();
    T::check(!isset($cached['t:cms_exp_plugin']) && !isset($cached['c:cms_posts.exp_col']), 'Konsole: Fehlanzeigen aus der Cache-Datei der Web-Requests entfernt', json_encode($cached) ?: '');
    T::same($expect(true, true), $probe(), 'Web: neue Tabelle und Spalte sofort sichtbar');

    // Eigene Verbindung (z. B. phpMyAdmin, Installer): erst flushSchemaCache() auf der Konsole macht die Änderung sichtbar.
    $foreign->exec('DROP TABLE cms_exp_plugin');
    $foreign->exec('ALTER TABLE cms_posts DROP COLUMN exp_col');
    T::same($expect(true, true), $probe(), 'Web: Änderung über eine fremde Verbindung bleibt bis zum Leeren im Cache (dokumentierte Grenze)');
    $out = cliTaskRun($siteDir, 'flush', []);
    T::same('ok', $out['status'] ?? $out, 'Konsole: Database::flushSchemaCache()');
    $cached = $entries();
    T::check(!isset($cached['t:cms_exp_plugin']) && !isset($cached['c:cms_posts.exp_col']), 'Konsole: flushSchemaCache() leert die Cache-Datei der Web-Requests', json_encode($cached) ?: '');
    T::same($expect(false, false), $probe(), 'Web: gelöschte Tabelle und Spalte nach flushSchemaCache() auf der Konsole fehlen');

    // Gleichzeitigkeit: Ein Request, der information_schema vor einer Schemaänderung eines anderen Prozesses gelesen hat, schreibt
    // sein Ergebnis nicht mehr zurück (vorher: veraltete Fehlanzeige bis zu fünf Minuten).
    $race = cliTaskRun($siteDir, 'race', []);
    T::same(false, $race['control_result'] ?? null, 'Wettlauf (Kontrolle): fehlende Tabelle ohne parallele Änderung gemeldet');
    T::same([false], $race['control_entry'] ?? null, 'Wettlauf (Kontrolle): Fehlanzeige ohne parallele Änderung gemerkt');
    T::same(false, $race['late_result'] ?? null, 'Wettlauf: Abfrage vor dem parallelen CREATE TABLE meldet die Tabelle als fehlend');
    T::same(null, array_key_exists('late_entry', $race) ? $race['late_entry'] : 'fehlt', 'Wettlauf: diese Fehlanzeige wird nach dem parallelen CREATE TABLE nicht gemerkt');
    T::same(true, $race['late_fresh'] ?? null, 'Wettlauf: nächster Request sieht die Tabelle');
    T::same(false, $race['deleted_file_exists'] ?? null, 'Wettlauf: Datei während der Abfrage gelöscht (Reparatur) – nicht mit dem alten Stand neu angelegt');
});

T::run('Folgeseiten einer Liste: nicht mehr Abfragen als die erste Seite', static function () use ($base, $stats, &$jars): void {
    foreach (pagedLists() as [$label, $first, $next, $account]) {
        $jar = $account !== null ? ($jars[$account] ?? null) : null;
        request($base, $next, $jar, $stats, null);
        $a = request($base, $first, $jar, $stats, 'f' . md5($first));
        $b = request($base, $next, $jar, $stats, 'n' . md5($next));
        T::check(budgetQuestions($b) <= budgetQuestions($a), $label . ': erste Seite ' . budgetQuestions($a) . ', Folgeseite ' . budgetQuestions($b) . ' Abfragen (nicht mehr)', patternReport($b['log']));
    }
});

// Audit 4.3.6 (PERF-03, PERF-13, CORE-13): Beiträge, Seiten und Kommentare lasen vor 4.3.6 fest die neuesten 200 Einträge und
// blätterten nur im Browser darin; ?page wurde ignoriert, ältere Einträge waren unerreichbar. Die Kommentarliste war mit 200
// Zeilen und je Aktion einem Inline-SVG 2,5 MB groß. Eine riesige Seitenzahl in der Benutzerliste (?page=1e20) ergab einen
// Float-Offset (PHP 8.5: „not representable as an int“).
/*
 * Live-Audit 31.12.2026: Auf englischen Seiten suchte MenuLocalizer jeden Menülink ohne eigene Fassung einzeln als Hub-Site, je Menü erneut
 * (26 zusätzliche Abfragen bei 17 Links). Die Zahl der Abfragen darf nicht von der Zahl der Links abhängen, die Ziele bleiben gleich.
 */
T::run('Menüs in weiteren Sprachen: Abfragen unabhängig von der Zahl der Links, Ziele richtig', static function () use ($base, $stats, $dbName, $siteDir): void {
    $pdo = sitePdo($dbName);
    $menus = $pdo->query("SELECT option_name, option_value FROM cms_settings WHERE option_name LIKE 'menu\\_%'")->fetchAll(\PDO::FETCH_KEY_PAIR);
    $locales = $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'content_additional_locales'")->fetchColumn();
    $store = $pdo->prepare('UPDATE cms_settings SET option_value = ? WHERE option_name = ?');
    $forget = static fn (): array => array_map('unlink', array_filter(glob($siteDir . '/cache/*') ?: [], 'is_file'));
    $menu = static fn (array $paths): string => (string) json_encode(array_map(static fn (string $path): array => ['label' => 'Ziel ' . $path, 'url' => $path], $paths));

    $insert = $pdo->prepare("INSERT INTO cms_site_tables (table_name, table_slug, description, columns_json, rows_json, settings_json, created_at, updated_at) VALUES (?, ?, '', '[]', '[]', ?, NOW(), NOW())");
    $translate = $pdo->prepare("INSERT INTO cms_content_translations (site_id, entity_type, entity_id, locale, title, content_json, status, created_at, updated_at) VALUES (1, 'hub_site', ?, 'fr', '', ?, 'published', NOW(), NOW())");
    $hubs = [];
    for ($i = 1; $i <= 12; $i++) {
        $insert->execute(['Menü-Hub ' . $i, 'menue-hub-' . $i, json_encode(['content_mode' => 'hub', 'hub_slug' => 'menue-hub-' . $i, 'hub_template' => 'general-it', 'hub_hero_title' => 'Hub ' . $i] + ($i % 2 === 1 ? ['hub_hero_title_en' => 'Hub no. ' . $i] : []))]);
        $hubs[$i] = (int) $pdo->lastInsertId();
        if ($i % 3 === 0) {
            $translate->execute([$hubs[$i], json_encode([sha1('Hub ' . $i) => 'Hub numéro ' . $i])]);
        }
    }
    // Englische Fassungen für ein Kategorie- und ein Schlagwortarchiv.
    $english = $pdo->query("(SELECT id FROM cms_posts WHERE status = 'published' AND title_en IS NULL AND category_id = (SELECT id FROM cms_post_categories WHERE slug = 'kategorie-3') ORDER BY id LIMIT 20)
        UNION (SELECT p.id FROM cms_posts p INNER JOIN cms_post_tag_rel r ON r.post_id = p.id INNER JOIN cms_post_tags t ON t.id = r.tag_id WHERE t.slug = 'schlagwort-5' AND p.status = 'published' AND p.title_en IS NULL ORDER BY p.id LIMIT 20)")->fetchAll(\PDO::FETCH_COLUMN);
    T::check(count($english) >= 20, 'Beiträge für die englischen Archive vorhanden');
    $pdo->exec('UPDATE cms_posts SET title_en = title, content_en = content WHERE id IN (' . implode(',', $english) . ')');
    $pdo->prepare("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('content_additional_locales', '[\"fr\"]', 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)")->execute();

    try {
        $small = ['/', '/blog', '/menue-hub-1', '/menue-hub-3', '/fehlt-1', '/fehlt-2'];
        $large = array_merge($small, array_map(static fn (int $i): string => '/menue-hub-' . $i, range(2, 12)), array_map(static fn (int $i): string => '/fehlt-' . $i, range(3, 12)), ['/Menue-Hub-5']);
        $counts = [];
        foreach (['klein' => $small, 'groß' => $large] as $size => $paths) {
            foreach (array_keys($menus) as $option) {
                if ($option !== 'menu_custom_locations') {
                    $store->execute([$menu($paths), $option]);
                }
            }
            $forget();
            foreach (['/blog', '/en', '/en/blog', '/en/category/kategorie-3', '/en/tag/schlagwort-5', '/en/authors', '/fr/blog'] as $path) {
                request($base, $path, null, $stats, null);
                $page = request($base, $path, null, $stats, 'm' . md5($size . $path));
                T::same(200, $page['status'], $path . ' (' . $size . '): Status 200');
                $counts[$path][$size] = budgetQuestions($page);
                $repeats = array_filter(patterns($page['log']), static fn (int $count, string $pattern): bool => $count > 2 && preg_match('/site_tables|cms_pages|content_translations WHERE .*entity_id = /', $pattern) === 1, ARRAY_FILTER_USE_BOTH);
                T::check($repeats === [], $path . ' (' . $size . '): keine Abfrage je Menülink', implode("\n", array_map(static fn (string $sql, int $n): string => $n . ' × ' . substr($sql, 0, 160), array_keys($repeats), $repeats)));
                if ($size === 'klein' || !in_array($path, ['/en/blog', '/fr/blog'], true)) {
                    continue;
                }
                $locale = substr($path, 1, 2);
                for ($i = 1; $i <= 12; $i++) {
                    $translated = $locale === 'en' ? $i % 2 === 1 : $i % 3 === 0;
                    $found = preg_match_all('~href="(?:https?://[^/"]+)?(/(?:[a-z]{2}/)?menue-hub-' . $i . ')"~', $page['body'], $links);
                    T::check($found > 0 && array_unique($links[1]) === [($translated ? '/' . $locale : '') . '/menue-hub-' . $i], $path . ': Hub-Site ' . $i . ($translated ? ' in der Sprache' : ' auf Deutsch') . ' verlinkt', implode(', ', array_unique($links[1])));
                    T::check(!str_contains($page['body'], '/' . $locale . '/fehlt-' . $i . '"'), $path . ': unbekanntes Ziel ' . $i . ' bleibt unverändert');
                }
                T::check(str_contains($page['body'], ($locale === 'en' ? '/en' : '') . '/Menue-Hub-5"'), $path . ': andere Schreibweise des Slugs wie bisher aufgelöst');
            }
        }
        foreach ($counts as $path => $count) {
            T::same($count['klein'], $count['groß'], $path . ': gleich viele Abfragen mit 6 und 28 Links je Menü');
        }
        T::info('Abfragen mit großen Menüs: ' . implode(', ', array_map(static fn (string $path, array $count): string => $path . ' ' . $count['groß'], array_keys($counts), $counts)));
    } finally {
        foreach ($menus as $option => $value) {
            $store->execute([$value, $option]);
        }
        $pdo->exec('UPDATE cms_posts SET title_en = NULL, content_en = NULL WHERE id IN (' . implode(',', $english) . ')');
        $locales === false ? $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'content_additional_locales'") : $store->execute([$locales, 'content_additional_locales']);
        $pdo->exec("DELETE FROM cms_content_translations WHERE entity_type = 'hub_site' AND entity_id IN (" . implode(',', $hubs) . ')');
        $pdo->exec('DELETE FROM cms_site_tables WHERE id IN (' . implode(',', $hubs) . ')');
        $forget();
    }
});

T::run('Admin-Listen seitenweise auf dem Server: Seite 2, letzte Seite, Gesamtzahl, Seitengröße (Audit 4.3.6 PERF-03, PERF-13, CORE-13)', static function () use ($dbName, $base, $stats, $siteDir, &$jars): void {
    $pdo = sitePdo($dbName);
    $jar = $jars['admin'] ?? null;
    $idPattern = '/name="ids\[\]" value="(\d+)"/';
    $ids = static function (string $body) use (&$idPattern): array {
        return preg_match_all($idPattern, $body, $m) > 0 ? array_map('intval', $m[1]) : [];
    };
    $pager = static function (string $body): array {
        $attr = static fn (string $name): int => preg_match('/data-list-pagination[^>]*\bdata-' . $name . '="(\d+)"/', $body, $m) === 1 ? (int) $m[1] : 0;

        return ['page' => $attr('page'), 'pages' => $attr('pages'), 'total' => $attr('total')];
    };
    $lists = [
        // [Pfad, Gesamtzahl laut Datenbank, älteste ID nach der Sortierung der Liste]
        ['/admin/posts', "SELECT COUNT(*) FROM cms_posts WHERE status <> 'trash'", "SELECT id FROM cms_posts WHERE status <> 'trash' ORDER BY created_at ASC, id ASC LIMIT 1"],
        ['/admin/pages', "SELECT COUNT(*) FROM cms_pages WHERE status <> 'trash'", "SELECT id FROM cms_pages WHERE status <> 'trash' ORDER BY created_at ASC, id ASC LIMIT 1"],
        ['/admin/comments', "SELECT COUNT(*) FROM cms_comments WHERE status <> 'spam'", "SELECT id FROM cms_comments WHERE status <> 'spam' ORDER BY post_date ASC, id ASC LIMIT 1"],
        // Nachprüfung: Bestellungen (vorher fest die neuesten 200 von 1.000), Hub-Sites und Tabellen (vorher fest LIMIT 200).
        ['/admin/orders', 'SELECT COUNT(*) FROM cms_orders', 'SELECT id FROM cms_orders ORDER BY created_at ASC, id ASC LIMIT 1', '/<tr data-order-id="(\d+)"/'],
        ['/admin/hub-sites', "SELECT COUNT(*) FROM cms_site_tables WHERE settings_json LIKE '%\"content_mode\":\"hub\"%' AND trashed_at IS NULL", "SELECT id FROM cms_site_tables WHERE settings_json LIKE '%\"content_mode\":\"hub\"%' AND trashed_at IS NULL ORDER BY updated_at ASC, id ASC LIMIT 1", '/data-site-table-id="(\d+)"/'],
        ['/admin/site-tables', "SELECT COUNT(*) FROM cms_site_tables WHERE settings_json NOT LIKE '%\"content_mode\":\"hub\"%' AND trashed_at IS NULL", "SELECT id FROM cms_site_tables WHERE settings_json NOT LIKE '%\"content_mode\":\"hub\"%' AND trashed_at IS NULL ORDER BY updated_at ASC, id ASC LIMIT 1", '/data-site-table-id="(\d+)"/'],
    ];
    foreach ($lists as $list) {
        [$path, $countSql, $oldestSql] = $list;
        $idPattern = $list[3] ?? '/name="ids\[\]" value="(\d+)"/';
        $total = (int) $pdo->query($countSql)->fetchColumn();
        $oldest = (int) $pdo->query($oldestSql)->fetchColumn();
        $first = request($base, $path, $jar, '', null);
        $second = request($base, $path . '?page=2', $jar, '', null);
        T::same([200, 200], [$first['status'], $second['status']], $path . ': Seite 1 und 2 mit Status 200');
        $a = $ids($first['body']);
        $b = $ids($second['body']);
        T::same(50, count($a), $path . ': 50 Einträge auf Seite 1 (Standard)');
        T::check($b !== [] && array_intersect($a, $b) === [], $path . '?page=2: andere Einträge als Seite 1', 'Seite 1: ' . implode(',', array_slice($a, 0, 10)) . "\nSeite 2: " . implode(',', array_slice($b, 0, 10)));
        $info = $pager($first['body']);
        T::same($total, $info['total'], $path . ': Gesamtzahl in der Seitenleiste wie in der Datenbank');
        T::same((int) ceil($total / 50), $info['pages'], $path . ': Seitenzahl aus Gesamtzahl und 50 je Seite');
        $last = request($base, $path . '?page=' . max(1, $info['pages']), $jar, '', null);
        T::check(in_array($oldest, $ids($last['body']), true), $path . ': letzte Seite enthält den ältesten Eintrag (#' . $oldest . ')');
        T::check(str_contains($first['body'], '?page=2'), $path . ': Seitenleiste verlinkt Seite 2');
        $wide = request($base, $path . '?per_page=100&page=2', $jar, '', null);
        $c = $ids($wide['body']);
        // Bis 100 Einträge gibt es keine Seite 2: Die Liste zeigt dann Seite 1 mit allen Einträgen (CMS_TEST_PERF_SCALE <= 0,33).
        $expectedWide = $total > 100 ? min(100, $total - 100) : $total;
        T::check(count($c) === $expectedWide && ($total <= 100 || array_intersect($c, $a) === []), $path . '?per_page=100&page=2: ' . ($total > 100 ? 'Einträge ab dem 101.' : 'Seite 1 mit allen Einträgen') . ' (' . count($c) . ' von erwartet ' . $expectedWide . ')');
        $beyond = request($base, $path . '?page=99999999999999999999', $jar, '', null);
        T::same($pager($beyond['body'])['pages'], $pager($beyond['body'])['page'], $path . '?page=99999999999999999999: letzte Seite statt leerer Liste');
        $kb = (int) (strlen($first['body']) / 1024);
        $elements = preg_match_all('/<[a-zA-Z][a-zA-Z0-9-]*/', $first['body']);
        T::info(sprintf('%-16s %d Einträge, Seite 1: %d KB, %d Elemente, %d Inline-SVG', $path, $total, $kb, $elements, substr_count($first['body'], '<svg')));
    }

    // PERF-13: Moderationsliste unter 500 KB und 8.000 Elementen, Symbole als Sprite (<use>) statt je Aktion als Pfad.
    $comments = request($base, '/admin/comments', $jar, '', null);
    $elements = preg_match_all('/<[a-zA-Z][a-zA-Z0-9-]*/', $comments['body']);
    T::check(strlen($comments['body']) < 500 * 1024, '/admin/comments: HTML unter 500 KB (' . (int) (strlen($comments['body']) / 1024) . ' KB)');
    T::check($elements < 8000, '/admin/comments: unter 8.000 Elemente (' . $elements . ')');
    T::check(str_contains($comments['body'], '<use href="#cms-li-') && substr_count($comments['body'], '<symbol id="cms-li-') >= 1, '/admin/comments: Zeilensymbole aus dem Sprite');
    T::check(substr_count($comments['body'], '<form') < 10, '/admin/comments: kein Formular je Zeilenaktion (' . substr_count($comments['body'], '<form') . ' Formulare)');

    // PERF-13 (Nachprüfung): Bestellungen waren mit 200 Zeilen und einem Inline-SVG je Zeile rund 1,2 MB groß.
    $ordersPage = request($base, '/admin/orders', $jar, '', null);
    T::check(strlen($ordersPage['body']) < 400 * 1024, '/admin/orders: HTML unter 400 KB (' . (int) (strlen($ordersPage['body']) / 1024) . ' KB)');
    T::check(substr_count($ordersPage['body'], '<use href="#cms-li-dots"') === 50, '/admin/orders: Aktionssymbol je Zeile aus dem Sprite (' . substr_count($ordersPage['body'], '<use href="#cms-li-dots"') . ')');
    T::check(preg_match('/data-assign-order="[^"]*customer_email/', $ordersPage['body']) !== 1, '/admin/orders: „Paket zuweisen“ trägt nur Benutzer und Paket, nicht die ganze Bestellung samt Kontaktdaten');

    // CORE-13: riesige oder exponentielle Seitenzahl in der Benutzerliste ohne PHP-Warnung, letzte Seite statt Float-Offset.
    $logFiles = static function () use ($siteDir): string {
        $text = '';
        foreach (array_merge([$siteDir . '/logs/server.log'], glob($siteDir . '/logs/*.log') ?: [], glob($siteDir . '/logs/*/*.log') ?: []) as $file) {
            $text .= (string) @file_get_contents($file);
        }

        return $text;
    };
    $before = substr_count($logFiles(), 'not representable');
    $users = (int) $pdo->query('SELECT COUNT(*) FROM cms_users')->fetchColumn();
    foreach (['/admin/users?page=1e20', '/admin/users?page=99999999999999999999', '/admin/users?page=-5', '/admin/users?page=abc'] as $path) {
        $page = request($base, $path, $jar, '', null);
        T::same(200, $page['status'], $path . ': Status 200');
        T::check(!preg_match('/(Warning|Deprecated|Fatal error)\b.*?(representable|offset|page)/i', $page['body']), $path . ': keine PHP-Meldung in der Ausgabe');
        $info = $pager($page['body']);
        $expected = str_contains($path, '-5') || str_contains($path, 'abc') ? 1 : (int) ceil($users / 25);
        T::same($expected, $info['page'], $path . ': Seite ' . $expected . ' von ' . $info['pages']);
    }
    T::same($before, substr_count($logFiles(), 'not representable'), 'Benutzerliste: keine Warnung „not representable as an int“ im Protokoll');

    // CORE-13 (Nachprüfung): Die Begrenzung des Offsets begrenzte erst auch das LIMIT auf 1.000. UserService::getAllUsers()
    // (öffentliche API, getUsers(['limit' => 9999])) lieferte damit bei mehr als 1.000 Benutzern still nur 1.000.
    $extra = max(0, 1100 - $users);
    for ($i = 0; $i < $extra; $i += 500) {
        $rows = [];
        for ($j = $i; $j < min($extra, $i + 500); $j++) {
            $rows[] = sprintf("('core13_%d', 'core13_%d@example.test', '-', 'Core13 %d', 'member', 'active')", $j, $j, $j);
        }
        $pdo->exec('INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES ' . implode(', ', $rows));
    }
    try {
        $all = (int) $pdo->query('SELECT COUNT(*) FROM cms_users')->fetchColumn();
        $out = cliTaskRun($siteDir, 'all-users', []);
        T::same(min(9999, $all), $out['count'] ?? $out, 'UserService::getAllUsers(): alle ' . $all . ' Benutzer (nicht bei 1.000 gekappt)');
    } finally {
        $pdo->exec("DELETE FROM cms_users WHERE username LIKE 'core13\\_%'");
    }
});

// Audit 4.3.6 (PERF-03, PERF-13, Nachprüfung): Die Zeilenaktionen von Beiträgen, Seiten und Kommentaren laufen über ein gemeinsames
// Formular je Liste; Aktion und ID schreibt erst ein Klick-Handler hinein. Statische Prüfungen zählten nur Formulare. Hier klickt ein
// echter Browser (Playwright, Chromium) Zeile N an, bestätigt den Dialog, und die Datenbank muss genau diesen einen Eintrag geändert
// haben. Außerdem setzte der Filter der Beitragsliste eine gewählte Seitengröße (100/200) auf 50 zurück.
T::run('Zeilenaktionen der Admin-Listen im Browser: Papierkorb, Wiederherstellen, Löschen, Kommentarstatus, Seitengröße beim Filtern (Audit 4.3.6 PERF-03, PERF-13)', static function () use ($dbName, $siteDir): void {
    exec('node -e ' . escapeshellarg("require('playwright').chromium.executablePath()") . ' 2>&1', $ignored, $code);
    if ($code !== 0) {
        T::info('übersprungen: node mit playwright nicht gefunden (NODE_PATH)');

        return;
    }
    $pdo = sitePdo($dbName);
    $statuses = static fn (string $table): array => array_map('strval', $pdo->query('SELECT id, status FROM cms_' . $table)->fetchAll(\PDO::FETCH_KEY_PAIR));
    $diff = static function (array $before, array $after): array {
        $changes = [];
        foreach (array_keys($before + $after) as $id) {
            if (($before[$id] ?? null) !== ($after[$id] ?? null)) {
                $changes[(int) $id] = $after[$id] ?? 'gelöscht';
            }
        }
        ksort($changes);

        return $changes;
    };
    [$browserServer, $browserBase] = startServer($siteDir, 4);
    $run = static function (string $step, string $id = '') use ($browserBase): array {
        $command = 'node ' . escapeshellarg(__DIR__ . '/row-actions.cjs') . ' ' . escapeshellarg($browserBase) . ' admin ' . escapeshellarg('Admin-Perf-2026!x')
            . ' ' . escapeshellarg($step) . ($id !== '' ? ' ' . escapeshellarg($id) : '') . ' 2>&1';
        $output = trim((string) shell_exec($command));
        $decoded = json_decode((string) substr((string) strrchr("\n" . $output, "\n"), 1), true);
        $result = is_array($decoded) ? $decoded : ['abort' => substr($output, 0, 2000)];
        T::check(!isset($result['abort']), $step . ': Browser-Schritt ausgeführt', (string) ($result['abort'] ?? ''));
        T::same([], $result['errors'] ?? [], $step . ': keine JavaScript-Fehler auf der Seite');

        return $result;
    };
    try {
        // Beitrag: Zeile 3 auf Seite 2 in den Papierkorb, wiederherstellen, einen anderen endgültig löschen.
        $before = $statuses('posts');
        $r = $run('posts-trash');
        $target = (int) ($r['target'] ?? 0);
        T::same([$target => 'trash'], $diff($before, $statuses('posts')), 'Beiträge: genau der angeklickte Beitrag #' . $target . ' (Zeile 3, Seite 2) liegt im Papierkorb');
        $original = (string) ($before[$target] ?? '');
        $before = $statuses('posts');
        $run('posts-restore', (string) $target);
        T::same([$target => $original], $diff($before, $statuses('posts')), 'Beiträge: genau #' . $target . ' wiederhergestellt (Status „' . $original . '“)');
        $r = $run('posts-trash');
        $second = (int) ($r['target'] ?? 0);
        $before = $statuses('posts');
        $run('posts-delete', (string) $second);
        T::same([$second => 'gelöscht'], $diff($before, $statuses('posts')), 'Beiträge: genau #' . $second . ' aus dem Papierkorb endgültig gelöscht');

        // Seite: Zeile 2 auf Seite 2 in den Papierkorb.
        $before = $statuses('pages');
        $r = $run('pages-trash');
        $target = (int) ($r['target'] ?? 0);
        T::same([$target => 'trash'], $diff($before, $statuses('pages')), 'Seiten: genau die angeklickte Seite #' . $target . ' (Zeile 2, Seite 2) liegt im Papierkorb');

        // Kommentare: Statusaktion aus dem Zeilenmenü und Löschen mit Bestätigung.
        $before = $statuses('comments');
        $r = $run('comments-status');
        $target = (int) ($r['target'] ?? 0);
        T::same([$target => (string) ($r['status'] ?? '?')], $diff($before, $statuses('comments')), 'Kommentare: nur #' . $target . ' (Zeile 3, Seite 2) hat den Status „' . (string) ($r['status'] ?? '?') . '“');
        $before = $statuses('comments');
        $r = $run('comments-delete');
        $target = (int) ($r['target'] ?? 0);
        T::same([$target => 'gelöscht'], $diff($before, $statuses('comments')), 'Kommentare: genau #' . $target . ' (Zeile 4, Seite 2) gelöscht');

        // Seitengröße bleibt beim Wechsel des Statusfilters erhalten.
        $r = $run('filters-per-page');
        foreach (['posts' => 'Beiträge', 'pages' => 'Seiten'] as $key => $label) {
            $query = [];
            parse_str((string) parse_url((string) ($r[$key] ?? ''), PHP_URL_QUERY), $query);
            T::same(['draft', '100'], [$query['status'] ?? null, $query['per_page'] ?? null], $label . ': Statusfilter behält ?per_page=100 (' . (string) ($r[$key] ?? '') . ')');
        }
    } finally {
        proc_terminate($browserServer);
        proc_close($browserServer);
    }
});

// AP-12.2: Startseite „Beliebt“ (INFO-11) und die Listen und Zähler im Adminbereich lasen vor 4.2.12 die ganze Tabelle und sortierten
// sie (EXPLAIN: type ALL, „Using filesort“), weil views, created_at, status und last_login keinen Index hatten. Die Anweisungen
// sind die der Seiten (allgemeines Abfrageprotokoll des Servers, Werte eingesetzt); die Indizes stehen in SchemaManager::REQUIRED_INDEXES.
T::run('Indizes für Startseite „Beliebt“ und Admin-Listen: EXPLAIN ohne Vollscan und ohne Sortierung (AP-12.2)', static function () use ($dbName, $base, $stats, &$jars): void {
    $now = date('Y-m-d H:i:s');
    $checks = [
        // [Bezeichnung, Anweisung, Alias der Haupttabelle, sortiert die Anweisung (ORDER BY … LIMIT)]
        ['Startseite „Beliebt“ (themes/cms-default/home.php)', "SELECT p.*, COALESCE(NULLIF(p.author_display_name, ''), NULLIF(u.display_name, ''), u.username) AS author_name, c.name AS category_name, c.slug AS category_slug FROM cms_posts p LEFT JOIN cms_users u ON p.author_id = u.id LEFT JOIN cms_post_categories c ON p.category_id = c.id WHERE (p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= '{$now}')) AND p.id NOT IN (1, 2, 3, 4, 5, 6) ORDER BY p.views DESC LIMIT 3", 'p', true],
        // Bei 2.000 Benutzern sortiert der Optimierer lieber im Speicher (Kostenwahl, mit und ohne Index); geprüft wird deshalb an
        // einer Kopie mit 20-facher Zeilenzahl und denselben Indizes (CREATE TABLE … LIKE), wie sie eine große Installation hat.
        ['Admin: Benutzer, Seite 8, 40.000 Benutzer (UserService)', 'SELECT u.*, (SELECT COUNT(*) FROM cms_user_group_members ugm WHERE ugm.user_id = u.id) AS group_count FROM cms_perf_users_x20 u ORDER BY u.created_at DESC LIMIT 25 OFFSET 175', 'u', true],
        ['Admin-Übersicht: aktive Benutzer (DashboardService)', "SELECT COUNT(*) FROM cms_users WHERE status = 'active'", 'cms_users', false],
        ['Admin-Übersicht: heute angemeldet', 'SELECT COUNT(*) FROM cms_users WHERE last_login >= CURDATE() AND last_login < CURDATE() + INTERVAL 1 DAY', 'cms_users', false],
        ['Admin-Übersicht: heute registriert', 'SELECT COUNT(*) FROM cms_users WHERE created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY', 'cms_users', false],
        ['Admin-Übersicht: neu in 30 Tagen', 'SELECT COUNT(*) FROM cms_users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)', 'cms_users', false],
    ];
    $pdo = sitePdo($dbName);
    $pdo->exec('DROP TABLE IF EXISTS cms_perf_users_x20');
    $pdo->exec('CREATE TABLE cms_perf_users_x20 LIKE cms_users');
    $pdo->exec('INSERT INTO cms_perf_users_x20 SELECT * FROM cms_users');
    $pdo->exec("INSERT INTO cms_perf_users_x20 (username, email, password, display_name, role, status, created_at)
        SELECT CONCAT('x', u.id, '_', n.n), CONCAT('x', u.id, '_', n.n, '@example.test'), u.password, u.display_name, u.role, u.status, u.created_at - INTERVAL n.n DAY
        FROM cms_users u CROSS JOIN (SELECT id AS n FROM cms_users ORDER BY id LIMIT 19) n");
    $pdo->query('ANALYZE TABLE cms_posts, cms_users, cms_form_submissions, cms_perf_users_x20')->fetchAll();
    // Audit 4.2 AP-12.2 (Rest MySQL 8.0): Die Liste der Formulareingänge kommt aus dem Protokoll der Seite (Anweisung des Codes, nicht
    // abgeschrieben), ohne und mit Statusfilter. Vor 4.3.5 verband sie die Formulare per LEFT JOIN; MySQL 8.0 wählte bei bis zu drei
    // Formularen (frische Installation: zwei) einen Hash-Join über alle Eingänge mit Sortierung (EXPLAIN s: ALL, filesort).
    // Audit 4.3.6 (PERF-03): Beitragsliste aus dem Protokoll der Seite (seitenweise, LIMIT … OFFSET); vorher fest abgeschrieben mit
    // LIMIT 200. idx_posts_created enthält die ID (InnoDB), deshalb auch mit p.id als Gleichstand-Regel ohne Sortierung. Tiefe Seiten
    // (großer OFFSET) darf der Optimierer per Vollscan lesen; das prüft der Test nicht.
    foreach (['/admin/posts' => 'cms_posts p'] as $path => $table) {
        $page = request($base, $path, $jars['admin'] ?? null, $stats, 'x' . md5($path));
        $logged = array_values(array_filter(array_map(static fn (string $sql): string => (string) preg_replace('/\s+/', ' ', $sql), $page['log']), static fn (string $sql): bool => str_contains($sql, 'FROM ' . $table . ' ') && str_contains($sql, 'ORDER BY p.created_at DESC, p.id DESC LIMIT')));
        T::check(count($logged) === 1, 'Admin: ' . $path . ': Listenabfrage im Protokoll der Seite (' . count($logged) . ')');
        if ($logged !== []) {
            $checks[] = ['Admin: ' . $path . ' (Listenabfrage)', $logged[0], 'p', true];
        }
    }
    foreach (['/admin/form-submissions' => [], '/admin/form-submissions?status=new' => ['new']] as $path => $params) {
        $page = request($base, $path, $jars['admin'] ?? null, $stats, 'x' . md5($path));
        $logged = array_values(array_filter($page['log'], static fn (string $sql): bool => str_contains($sql, 'FROM cms_form_submissions s') && str_contains($sql, 'ORDER BY s.created_at DESC')));
        T::check(count($logged) === 1, 'Admin: Formulareingänge ' . $path . ': Listenabfrage im Protokoll der Seite (' . count($logged) . ')');
        if ($logged !== []) {
            $checks[] = ['Admin: Formulareingänge ' . $path . ' (FormSubmissionService::list)', $logged[0], 's', true, $params];
        }
    }
    foreach ($checks as $check) {
        [$label, $sql, $alias, $sorted] = $check;
        $plan = explainRows($pdo, $sql, $check[4] ?? []);
        $row = array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === $alias))[0] ?? [];
        $detail = json_encode($plan, JSON_UNESCAPED_UNICODE);
        T::check(($row['type'] ?? 'ALL') !== 'ALL' && ($row['key'] ?? null) !== null, $label . ': über einen Index (' . ($row['type'] ?? '?') . ', ' . ($row['key'] ?? 'kein Index') . ')', (string) $detail);
        if ($sorted) {
            T::check(!str_contains((string) ($row['Extra'] ?? ''), 'filesort'), $label . ': Reihenfolge aus dem Index, keine Sortierung', (string) $detail);
        }
    }
    $pdo->exec('DROP TABLE cms_perf_users_x20');
    // Die Anweisungen oben müssen die des Codes bleiben (sonst prüft der Test etwas anderes).
    $root = dirname(__DIR__, 2) . '/CMS';
    T::check(str_contains((string) file_get_contents($root . '/themes/cms-default/home.php'), 'ORDER BY p.views DESC'), 'home.php sortiert „Beliebt“ nach p.views');
    T::check(str_contains((string) file_get_contents($root . '/core/Services/DashboardService.php'), 'WHERE last_login >= CURDATE() AND last_login < CURDATE() + INTERVAL 1 DAY'), 'DashboardService zählt „heute“ als Bereich (kein DATE() auf der Spalte)');
    $formService = (string) file_get_contents($root . '/core/Services/Forms/FormSubmissionService.php');
    $listMethod = preg_match('/public function list\(.*?\n    }\n/s', $formService, $m) === 1 ? $m[0] : '';
    T::check($listMethod !== '' && !str_contains($listMethod, 'LEFT JOIN {$this->formsTable}'), 'FormSubmissionService::list() liest Formulartitel ohne LEFT JOIN (Hash-Join auf MySQL 8.0)');
});

// Audit 4.2 NEW-01 (Lasttest): Das Kategoriearchiv prüfte vor 4.3.5 „Haupt- ODER Zusatzkategorie“ per OR mit EXISTS für jeden
// veröffentlichten Beitrag (EXPLAIN: p über idx_status_published, DEPENDENT SUBQUERY auf post_category_rel, filesort); bei 50.000
// Beiträgen 1,2 s je Aufruf, unter Last p95 8,7 s. Jetzt erst die Beiträge der Kategorie über idx_category und idx_category_id.
T::run('Kategoriearchiv: EXPLAIN liest nur die Beiträge der Kategorie (Audit 4.2 NEW-01)', static function () use ($dbName, $base, $stats, $scale, $siteDir): void {
    $pdo = sitePdo($dbName);
    $pdo->query('ANALYZE TABLE cms_posts, cms_post_category_rel')->fetchAll();
    // Kategorie und Unterkategorien wie ThemeArchiveRepository::getCategoryArchiveIds().
    $ids = [(int) $pdo->query("SELECT id FROM cms_post_categories WHERE slug = 'kategorie-3'")->fetchColumn()];
    for ($level = $ids; $level !== [];) {
        $level = array_map('intval', $pdo->query('SELECT id FROM cms_post_categories WHERE parent_id IN (' . implode(',', $level) . ')')->fetchAll(\PDO::FETCH_COLUMN));
        $ids = array_merge($ids, $level);
    }
    // Gleiche Beiträge in gleicher Reihenfolge wie die frühere Abfrage (OR EXISTS über alle veröffentlichten Beiträge), hier direkt
    // in SQL; p.id DESC als Gleichstand-Regel ist neu (vorher bei gleichem Datum zufällig).
    $perPage = (int) ($pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'posts_per_page'")->fetchColumn() ?: 10);
    $perPage = ctype_digit((string) $perPage) && $perPage > 0 ? min(100, $perPage) : 10;
    $childIds = [(int) $pdo->query("SELECT id FROM cms_post_categories WHERE slug = 'kategorie-9'")->fetchColumn()];
    foreach ([['/kategorie/kategorie-3', $ids, 1, ''], ['/kategorie/kategorie-3?page=20', $ids, 20, ''], ['/kategorie/kategorie-9', $childIds, 1, ''], ['/kategorie/kategorie-3?q=Nummer+12', $ids, 1, 'Nummer 12']] as [$path, $catIds, $pageNo, $q]) {
        $in = implode(',', array_map('intval', $catIds));
        $search = $q !== '' ? ' AND (p.title LIKE ? OR p.excerpt LIKE ? OR p.content LIKE ?)' : '';
        $reference = $pdo->prepare("SELECT p.slug FROM cms_posts p WHERE p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= NOW()) AND p.has_locale_de = 1
            AND (p.category_id IN ({$in}) OR EXISTS (SELECT 1 FROM cms_post_category_rel pcr WHERE pcr.post_id = p.id AND pcr.category_id IN ({$in}))){$search}
            ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC LIMIT {$perPage} OFFSET " . (($pageNo - 1) * $perPage));
        $reference->execute($q !== '' ? array_fill(0, 3, '%' . $q . '%') : []);
        $expected = $reference->fetchAll(\PDO::FETCH_COLUMN);
        $body = request($base, $path, null, '', null)['body'];
        preg_match_all('#/blog/(beitrag-\d+)#', $body, $m);
        $shown = array_values(array_intersect(array_values(array_unique($m[1])), $expected));
        T::check($expected !== [] && $shown === $expected, $path . ': dieselben ' . count($expected) . ' Beiträge in derselben Reihenfolge wie die bisherige Abfrage', 'erwartet ' . implode(',', $expected) . "\nangezeigt " . implode(',', array_values(array_unique($m[1]))));
    }
    foreach (['/kategorie/kategorie-3', '/kategorie/kategorie-3?page=20'] as $path) {
        // Seit 4.3.10 steht die Gesamtzahl im Übersichts-Cache: leeren, sonst fehlt die Zählung im Protokoll.
        @unlink($siteDir . '/cache/' . hash('sha512', 'theme_archive_list_counts') . '.cache');
        $page = request($base, $path, null, $stats, 'k' . md5($path));
        T::same(200, $page['status'], $path . ': Status 200');
        $logged = array_values(array_filter($page['log'], static fn (string $sql): bool => str_contains($sql, 'post_category_rel') && preg_match('/^\s*SELECT\s+(\/\*\+[^*]*\*\/\s*)?(STRAIGHT_JOIN\s+)?(COUNT\(\*\)|p\.\*)/', $sql) === 1));
        T::check(count($logged) === 2, $path . ': Zählung und Liste im Protokoll der Seite (' . count($logged) . ')');
        foreach ($logged as $sql) {
            $kind = preg_match('/^\s*SELECT\s+(\/\*\+[^*]*\*\/\s*)?(STRAIGHT_JOIN\s+)?COUNT\(\*\)/', $sql) === 1 ? 'Zählung' : 'Liste';
            // Ohne Suchbegriff sind alle Platzhalter Kategorie-IDs: je Teilabfrage zweimal (Haupt- und Zusatzkategorie).
            $placeholders = substr_count($sql, '?');
            if (!T::check($placeholders > 0 && $placeholders % (2 * count($ids)) === 0, $path . ' ' . $kind . ': Platzhalter je Teilabfrage für ' . count($ids) . ' Kategorien zweimal (' . $placeholders . ')')) {
                continue;
            }
            $plan = explainRows($pdo, $sql, array_merge(...array_fill(0, intdiv($placeholders, count($ids)), $ids)));
            $detail = (string) json_encode($plan, JSON_UNESCAPED_UNICODE);
            $dependent = array_filter($plan, static fn (array $r): bool => str_contains(strtoupper((string) ($r['select_type'] ?? '')), 'DEPENDENT'));
            T::check($dependent === [], $path . ' ' . $kind . ': keine abhängige Unterabfrage je Beitrag', $detail);
            $scans = array_filter($plan, static fn (array $r): bool => in_array($r['table'] ?? '', ['p', 'cms_posts', 'cms_post_category_rel'], true) && ($r['type'] ?? '') === 'ALL');
            T::check($scans === [], $path . ' ' . $kind . ': Beiträge und Zuordnungen ohne Vollscan', $detail);
            // Beiträge der Kategorie über idx_category; die Zuordnungstabelle über einen ihrer Indizes (bei kleinem Anteil der
            // Kategorie liest der Optimierer lieber den abdeckenden Index unique_post_category ganz als idx_category_id plus Zeile).
            $byTable = static fn (string $table): array => array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === $table));
            T::check(in_array('idx_category', array_column($byTable('cms_posts'), 'key'), true), $path . ' ' . $kind . ': Beiträge der Kategorie über idx_category', $detail);
            $rel = $byTable('cms_post_category_rel');
            T::check($rel !== [] && array_intersect(array_column($rel, 'key'), ['idx_category_id', 'unique_post_category']) !== [], $path . ' ' . $kind . ': Zusatzkategorien über einen Index der Zuordnungstabelle', $detail);
            // Beitragszeilen nur über den Primärschlüssel (Kategorie zuerst), ganz aus einem Index ohne Zeilenzugriff
            // (idx_status_locale_*: Status, Sprache, Veröffentlichungsdatum, ID) oder – Teil „ohne Veröffentlichungsdatum“ der
            // Liste – über beide Spalten von idx_status_published (status = …, published_at IS NULL). Vorher: alle veröffentlichten
            // Beiträge über idx_status_published (nur status) bzw. einen anderen Index mit EXISTS je Zeile.
            $p = array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === 'p'));
            $rowAccess = static fn (array $r): bool => in_array($r['type'], ['eq_ref', 'const'], true)
                || preg_match('/(^|;\s*)Using index($|;)/', (string) ($r['Extra'] ?? '')) === 1
                || (($r['key'] ?? '') === 'idx_status_published' && substr_count((string) ($r['ref'] ?? ''), 'const') === 2);
            // Bei kleiner Datenmenge darf der Optimierer die veröffentlichten Beiträge über den Status lesen (MySQL 8.0 bei 5.000
            // Beiträgen); verbindlich ab Faktor 5, darunter Hinweis. Die Form der Abfrage prüfen die Punkte oben.
            $rowsOk = $p !== [] && array_reduce($p, static fn (bool $ok, array $r): bool => $ok && $rowAccess($r), true);
            if ($scale >= 5) {
                T::check($rowsOk, $path . ' ' . $kind . ': Beitragszeilen nur über den Primärschlüssel oder ganz aus einem Index', $detail);
            } elseif (!$rowsOk) {
                T::info($path . ' ' . $kind . ': Beitragszeilen über ' . implode(', ', array_map(static fn (array $r): string => $r['type'] . ' ' . ($r['key'] ?? '-'), $p)) . ' (Faktor ' . $scale . ', erst ab Faktor 5 geprüft)');
            }
        }
    }
});

// 4.3.5 (offener Punkt aus AP-434-06): Kategorie-Feed (/feed?category=…) und der Kategoriefilter der Admin-Beitragsliste
// (/api/v1/admin/posts?category=…) prüften wie früher das Kategoriearchiv „category_id … OR EXISTS …“ für jeden Beitrag. Jetzt
// dieselbe Form wie im Archiv: erst die Beiträge der Kategorie (UNION über idx_category und idx_category_id), dann die Zeilen.
T::run('Kategorie-Feed und Admin-Beitragsliste nach Kategorie: EXPLAIN liest nur die Beiträge der Kategorie (4.3.5)', static function () use ($dbName, $base, $stats, $scale, &$jars): void {
    $pdo = sitePdo($dbName);
    $pdo->query('ANALYZE TABLE cms_posts, cms_post_category_rel')->fetchAll();
    $categoryId = (int) $pdo->query("SELECT id FROM cms_post_categories WHERE slug = 'kategorie-3'")->fetchColumn();
    $ids = [$categoryId];
    for ($level = $ids; $level !== [];) {
        $level = array_map('intval', $pdo->query('SELECT id FROM cms_post_categories WHERE parent_id IN (' . implode(',', $level) . ')')->fetchAll(\PDO::FETCH_COLUMN));
        $ids = array_merge($ids, $level);
    }
    $plans = static function (array $logged, array $values, string $label) use ($pdo, $scale): void {
        foreach ($logged as $sql) {
            $placeholders = substr_count($sql, '?');
            $params = array_slice(array_merge($values, array_fill(0, max(0, $placeholders - count($values)), 25)), 0, $placeholders);
            $plan = explainRows($pdo, $sql, $params);
            $detail = (string) json_encode($plan, JSON_UNESCAPED_UNICODE);
            $kind = preg_match('/^\s*SELECT\s+COUNT\(\*\)/', $sql) === 1 ? 'Zählung' : 'Liste';
            T::check(array_filter($plan, static fn (array $r): bool => str_contains(strtoupper((string) ($r['select_type'] ?? '')), 'DEPENDENT')) === [], $label . ' ' . $kind . ': keine abhängige Unterabfrage je Beitrag', $detail);
            T::check(array_filter($plan, static fn (array $r): bool => in_array($r['table'] ?? '', ['p', 'cms_posts', 'cms_post_category_rel'], true) && ($r['type'] ?? '') === 'ALL') === [], $label . ' ' . $kind . ': Beiträge und Zuordnungen ohne Vollscan', $detail);
            $byTable = static fn (string $table): array => array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === $table));
            T::check(in_array('idx_category', array_column($byTable('cms_posts'), 'key'), true), $label . ' ' . $kind . ': Beiträge der Kategorie über idx_category', $detail);
            T::check(array_intersect(array_column($byTable('cms_post_category_rel'), 'key'), ['idx_category_id', 'unique_post_category']) !== [], $label . ' ' . $kind . ': Zusatzkategorien über einen Index der Zuordnungstabelle', $detail);
            $p = array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === 'p'));
            // Wie beim Kategoriearchiv verbindlich ab Faktor 5; bei kleiner Datenmenge darf der Optimierer anders beginnen.
            $rowsOk = $p !== [] && array_reduce($p, static fn (bool $ok, array $r): bool => $ok && in_array($r['type'], ['eq_ref', 'const'], true), true);
            if ($scale >= 5) {
                T::check($rowsOk, $label . ' ' . $kind . ': Beitragszeilen nur über den Primärschlüssel (Kategorie zuerst)', $detail);
            } elseif (!$rowsOk) {
                T::info($label . ' ' . $kind . ': Beitragszeilen über ' . implode(', ', array_map(static fn (array $r): string => $r['type'] . ' ' . ($r['key'] ?? '-'), $p)) . ' (Faktor ' . $scale . ', erst ab Faktor 5 geprüft)');
            }
        }
    };

    // Feed: dieselben Beiträge wie die frühere Abfrage (Sortierschlüssel in derselben Folge; gleiche Zeitpunkte dürfen tauschen).
    $in = implode(',', $ids);
    $reference = $pdo->query("SELECT p.slug, COALESCE(p.published_at, p.created_at) AS sort_at FROM cms_posts p WHERE p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= NOW()) AND p.has_locale_de = 1
        AND (p.category_id IN ({$in}) OR EXISTS (SELECT 1 FROM cms_post_category_rel pcr WHERE pcr.post_id = p.id AND pcr.category_id IN ({$in})))
        ORDER BY sort_at DESC, p.id DESC LIMIT 25")->fetchAll(\PDO::FETCH_KEY_PAIR);
    $feed = request($base, '/feed?category=kategorie-3', null, $stats, 'feedcat' . bin2hex(random_bytes(3)));
    T::same(200, $feed['status'], 'Kategorie-Feed: Status 200');
    preg_match_all('#<link>[^<]*/blog/(beitrag-\d+)</link>#', $feed['body'], $m);
    $shown = array_values(array_unique($m[1]));
    $shownKeys = array_map(static fn (string $slug): string => (string) $pdo->query("SELECT COALESCE(published_at, created_at) FROM cms_posts WHERE slug = " . $pdo->quote($slug))->fetchColumn(), $shown);
    T::check(count($reference) > 0 && $shownKeys === array_values($reference) && array_diff($shown, array_keys($reference)) === [], 'Kategorie-Feed: dieselben ' . count($reference) . ' Beiträge in derselben Reihenfolge wie die bisherige Abfrage', 'erwartet ' . implode(',', array_keys($reference)) . "\nangezeigt " . implode(',', $shown));
    $feedSql = array_values(array_filter($feed['log'], static fn (string $sql): bool => str_contains($sql, 'post_category_rel') && preg_match('/^\s*SELECT\s+(STRAIGHT_JOIN\s+)?p\.\*/', $sql) === 1));
    if (T::check(count($feedSql) === 1, 'Kategorie-Feed: Abfrage im Protokoll (' . count($feedSql) . ')')) {
        T::check(!str_contains($feedSql[0], 'EXISTS'), 'Kategorie-Feed: ohne EXISTS', $feedSql[0]);
        $plans($feedSql, array_merge($ids, $ids), 'Kategorie-Feed');
    }

    // Admin-Beitragsliste (JSON) mit Kategoriefilter: Anzahl und Reihenfolge wie die frühere Abfrage.
    $expectedTotal = (int) $pdo->query("SELECT COUNT(*) FROM cms_posts p WHERE p.status != 'trash'
        AND (p.category_id = {$categoryId} OR EXISTS (SELECT 1 FROM cms_post_category_rel pcr WHERE pcr.post_id = p.id AND pcr.category_id = {$categoryId}))")->fetchColumn();
    // Seite 2: ohne gleiche Zeitpunkte (geplante Beiträge mit created_at = Zeitpunkt der Befüllung stehen auf Seite 1).
    $expectedIds = $pdo->query("SELECT p.id FROM cms_posts p WHERE p.status != 'trash'
        AND (p.category_id = {$categoryId} OR EXISTS (SELECT 1 FROM cms_post_category_rel pcr WHERE pcr.post_id = p.id AND pcr.category_id = {$categoryId}))
        ORDER BY p.created_at DESC LIMIT 20 OFFSET 20")->fetchAll(\PDO::FETCH_COLUMN);
    $expectedIds = array_map('intval', $expectedIds);
    $api = request($base, '/api/v1/admin/posts?category=' . $categoryId . '&page=2&limit=20', $jars['admin'] ?? null, $stats, 'apicat' . bin2hex(random_bytes(3)));
    $json = json_decode($api['body'], true);
    T::same(200, $api['status'], 'Admin-Beitragsliste nach Kategorie: Status 200');
    T::same($expectedTotal, (int) ($json['total'] ?? -1), 'Admin-Beitragsliste nach Kategorie: gleiche Gesamtzahl wie die bisherige Abfrage');
    $rows = is_array($json['data'] ?? null) ? $json['data'] : [];
    T::same($expectedIds, array_map('intval', array_column($rows, 'id')), 'Admin-Beitragsliste nach Kategorie, Seite 2: dieselben Beiträge in derselben Reihenfolge');
    $inCategory = $rows === [] ? 0 : (int) $pdo->query('SELECT COUNT(*) FROM cms_posts p WHERE p.id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ")
        AND (p.category_id = {$categoryId} OR EXISTS (SELECT 1 FROM cms_post_category_rel pcr WHERE pcr.post_id = p.id AND pcr.category_id = {$categoryId}))")->fetchColumn();
    T::same(count($rows), $inCategory, 'Admin-Beitragsliste nach Kategorie: nur Beiträge der Kategorie (Haupt- oder Zusatzkategorie)');
    $apiSql = array_values(array_filter($api['log'], static fn (string $sql): bool => str_contains($sql, 'post_category_rel') && preg_match('/^\s*SELECT\s+(COUNT\(\*\)|p\.id, p\.title)/', $sql) === 1));
    if (T::check(count($apiSql) === 2, 'Admin-Beitragsliste nach Kategorie: Zählung und Liste im Protokoll (' . count($apiSql) . ')')) {
        $plans($apiSql, [$categoryId, $categoryId], 'Admin-Beitragsliste');
    }

    // Audit 4.3.6 (PERF-09): Die HTML-Liste /admin/posts?category=… prüfte noch „category_id = ? OR EXISTS …“ für jeden Beitrag;
    // jetzt dieselbe Form wie die JSON-Liste. Gleiche Beiträge und Gesamtzahl wie die frühere Abfrage, Plan ohne EXISTS/OR.
    $expectedHtml = array_map('intval', $pdo->query("SELECT p.id FROM cms_posts p WHERE p.status <> 'trash'
        AND (p.category_id = {$categoryId} OR EXISTS (SELECT 1 FROM cms_post_category_rel pcr WHERE pcr.post_id = p.id AND pcr.category_id = {$categoryId}))
        ORDER BY p.created_at DESC, p.id DESC LIMIT 50 OFFSET 50")->fetchAll(\PDO::FETCH_COLUMN));
    $html = request($base, '/admin/posts?category=' . $categoryId . '&page=2', $jars['admin'] ?? null, $stats, 'htmlcat' . bin2hex(random_bytes(3)));
    T::same(200, $html['status'], 'Admin-Beitragsliste (HTML) nach Kategorie: Status 200');
    preg_match_all('/name="ids\[\]" value="(\d+)"/', $html['body'], $hm);
    T::same($expectedHtml, array_map('intval', $hm[1]), 'Admin-Beitragsliste (HTML) nach Kategorie, Seite 2: dieselben Beiträge in derselben Reihenfolge');
    T::check(preg_match('/data-list-pagination[^>]*data-total="' . $expectedTotal . '"/', $html['body']) === 1, 'Admin-Beitragsliste (HTML) nach Kategorie: Gesamtzahl ' . $expectedTotal);
    $htmlSql = array_values(array_filter($html['log'], static fn (string $sql): bool => str_contains($sql, 'post_category_rel') && preg_match('/^\s*SELECT\s+(COUNT\(\*\)|p\.id, p\.title)/', $sql) === 1));
    if (T::check(count($htmlSql) === 2, 'Admin-Beitragsliste (HTML) nach Kategorie: Zählung und Liste im Protokoll (' . count($htmlSql) . ')')) {
        foreach ($htmlSql as $sql) {
            T::check(!str_contains(strtoupper($sql), 'EXISTS') && preg_match('/category_id\s*=\s*\?\s+OR\b/i', $sql) !== 1, 'Admin-Beitragsliste (HTML): ohne EXISTS und ohne OR über die Kategorie', $sql);
        }
        $plans($htmlSql, [$categoryId, $categoryId], 'Admin-Beitragsliste (HTML)');
    }
});

// 4.3.6 (AP-436-04): Blog, Archive und Schlagwörter (Seitenaufteilung, Sortierung, Abfrageform, Speicher).
require __DIR__ . '/archives.php';

// Audit 4.2 AP-12.2 (Rest): Der CSV-Export blätterte vor 4.3.5 mit LIMIT 500 OFFSET n durch alle Eingänge. Jeder Stapel las alle
// vorherigen Zeilen erneut (quadratisch; 150.000 Eingänge auf MySQL 8.0: über 200 s ohne Ausgabe), und Eingänge, die während des
// Exports hinzukamen oder gelöscht wurden, verschoben die Stapel (doppelte oder fehlende Zeilen). Jetzt über (created_at, id).
T::run('CSV-Export Formulareingänge: Keyset statt OFFSET (Audit 4.2 AP-12.2)', static function () use ($dbName, $base, $stats, &$jars): void {
    $expected = array_map('intval', sitePdo($dbName)->query("SELECT id FROM cms_form_submissions WHERE status <> 'trash' ORDER BY created_at DESC, id DESC")->fetchAll(\PDO::FETCH_COLUMN));
    $started = microtime(true);
    $page = request($base, '/admin/form-submissions?export=csv', $jars['admin'] ?? null, $stats, 'csv' . md5((string) count($expected)));
    $seconds = microtime(true) - $started;
    T::same(200, $page['status'], 'CSV-Export: Status 200');
    $handle = fopen('php://temp', 'w+b');
    fwrite($handle, (string) preg_replace('/^\xEF\xBB\xBF/', '', $page['body']));
    rewind($handle);
    $header = fgetcsv($handle, null, ';', '"', '');
    $ids = [];
    while (($row = fgetcsv($handle, null, ';', '"', '')) !== false) {
        if ($row !== [null]) {
            $ids[] = (int) $row[0];
        }
    }
    fclose($handle);
    T::check(is_array($header) && count($header) >= 7, 'CSV-Export: Kopfzeile mit Spalten');
    T::same(count($expected), count($ids), 'CSV-Export: alle ' . count($expected) . ' Eingänge außerhalb des Papierkorbs');
    T::same(count($ids), count(array_unique($ids)), 'CSV-Export: keine ID doppelt');
    T::check($ids === $expected, 'CSV-Export: Reihenfolge wie die Liste (Datum, dann ID absteigend)');
    $offsets = array_values(array_filter($page['log'], static fn (string $sql): bool => str_contains($sql, 'cms_form_submissions') && preg_match('/\bOFFSET\s+[1-9]/i', $sql) === 1));
    T::check($offsets === [], 'CSV-Export: kein OFFSET über die Eingänge (' . count($offsets) . ' Anweisungen)', implode("\n", array_map(static fn (string $sql): string => substr((string) preg_replace('/\s+/', ' ', $sql), 0, 200), array_slice($offsets, 0, 3))));
    // Ein Stapel je 500 Eingänge, dazu die leere Abfrage nach einem vollen letzten Stapel; der Rest wie eine Seite des Adminbereichs.
    $batches = intdiv(count($expected), 500) + 1;
    $budget = CSV_EXPORT_BASE + $batches;
    T::check(budgetQuestions($page) <= $budget, 'CSV-Export: ' . budgetQuestions($page) . ' Abfragen (Budget ' . CSV_EXPORT_BASE . ' + ' . $batches . ' Stapel)', patternReport($page['log']));
    T::info(sprintf('CSV-Export: %d Eingänge, %d Abfragen, %.2f s, %d KB', count($ids), budgetQuestions($page), $seconds, (int) (strlen($page['body']) / 1024)));
});

// Audit 4.2 AP-12 (Lasttest außerhalb der Community): parallele Aufrufe gegen die skalierte Installation, p95 je Seite. Vor 4.3.5
// lag das Kategoriearchiv bei Faktor 10 unter 8 parallelen Aufrufen bei p95 8,7 s (NEW-01).
T::run('Lasttest: parallele Aufrufe, p95 je Seite (CMS_TEST_LOAD=1, Audit 4.2 AP-12)', static function () use ($loadTest, $siteDir, $scale, &$jars): void {
    if (!$loadTest) {
        T::info('übersprungen: CMS_TEST_LOAD=1 nicht gesetzt (Lasttest mit Faktor 10 dauert mehrere Minuten)');

        return;
    }
    $perPage = max(8, (int) (getenv('CMS_TEST_LOAD_REQUESTS') ?: 40));
    $limits = ['frontend' => (int) (getenv('CMS_TEST_LOAD_P95_FRONTEND') ?: 2000), 'admin' => (int) (getenv('CMS_TEST_LOAD_P95_ADMIN') ?: 4000)];
    [$loadServer, $loadBase] = startServer($siteDir, LOAD_CONCURRENCY, true);
    try {
        T::info(sprintf('Lasttest: Faktor %s, %d Aufrufe je Seite, %d gleichzeitig, Grenzen p95 Frontend %d ms, Adminbereich %d ms', (string) $scale, $perPage, LOAD_CONCURRENCY, $limits['frontend'], $limits['admin']));
        foreach (loadPages() as [$path, $account, $kind, $statuses]) {
            $jar = $account !== null ? ($jars[$account] ?? null) : null;
            request($loadBase, $path, $jar, '', null);
            $result = loadRun($loadBase, $path, $jar, $perPage, LOAD_CONCURRENCY);
            $unexpected = array_diff_key($result['codes'], array_flip($statuses));
            T::check($unexpected === [], $path . ': Status ' . implode('/', $statuses), (string) json_encode($result['codes']));
            $line = sprintf('%-28s p50 %5d ms, p95 %5d ms, max %5d ms, %6d KB, %s', $path, $result['p50'], $result['p95'], $result['max'], $result['kb'], (string) json_encode($result['codes']));
            if ($kind === 'info') {
                T::info($line . ' (nur Hinweis)');
                continue;
            }
            T::check($result['p95'] <= $limits[$kind], sprintf('%s: p95 %d ms (Grenze %d ms)', $path, $result['p95'], $limits[$kind]), $line);
            T::info($line);
        }
    } finally {
        proc_terminate($loadServer);
        proc_close($loadServer);
    }
});

// Audit 4.3.6 (AP-436-14): Beitragsseite mit 3.000 Kommentaren. PERF-07: vorher alle Kommentare in einer Seite (2 MB HTML), jetzt
// 50 je Seite über ?cpage=N, Liste über idx_comments_post_status_date (Schema v29) ohne Sortierung. PERF-23: Beitragsbild und erstes
// Inhaltsbild hatten beide fetchpriority="high". PERF-25: editorjs-content.css stand auf jeder Seite. PERF-26: PhotoSwipe-Module
// ohne Version. PERF-14: Inline-CSP-Laufzeit mit Kommentaren (7,8 KB je Seite).
T::run('Beitragsseite: Kommentare seitenweise, ein Bild mit Vorrang, Stylesheet und Skripte nach Bedarf (PERF-07, -14, -23, -25, -26)', static function () use ($dbName, $base, $stats, &$jars): void {
    $pdo = sitePdo($dbName);
    $postId = (int) $pdo->query("SELECT id FROM cms_posts WHERE slug = 'beitrag-4000'")->fetchColumn();
    $have = (int) $pdo->query("SELECT COUNT(*) FROM cms_comments WHERE post_id = {$postId} AND status = 'approved'")->fetchColumn();
    $rows = [];
    for ($i = $have; $i < 3000; $i++) {
        $rows[] = sprintf("(%d, NULL, 'Leser %d', 'leser%d@example.test', '203.0.113.0', 'Kommentar Nummer %d zum Beitrag, mit etwas Text.', 'approved', '%s')", $postId, $i, $i, $i, date('Y-m-d H:i:s', time() - 7 * 86400 + $i * 60));
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        $pdo->exec('INSERT INTO cms_comments (post_id, user_id, author, author_email, author_ip, content, status, post_date) VALUES ' . implode(', ', $chunk));
    }
    $total = (int) $pdo->query("SELECT COUNT(*) FROM cms_comments WHERE post_id = {$postId} AND status = 'approved'")->fetchColumn();
    $pdo->query('ANALYZE TABLE cms_comments')->fetchAll();
    $pages = (int) ceil($total / 50);
    $items = static fn (string $html): int => substr_count($html, '<article class="comment-item"');

    request($base, '/blog/beitrag-4000', null, $stats, null);
    $page = request($base, '/blog/beitrag-4000', null, $stats, 'cm' . md5('first'));
    T::same(200, $page['status'], 'Beitrag: Status 200');
    T::same(50, $items($page['body']), 'Beitrag mit ' . $total . ' Kommentaren: 50 auf der ersten Seite');
    T::check(str_contains($page['body'], '(' . $total . ')'), 'Überschrift nennt alle ' . $total . ' Kommentare');
    T::check(str_contains($page['body'], 'cpage=2#comments'), 'Verweis auf die nächste Kommentarseite');
    T::check(strlen($page['body']) < 400_000, sprintf('HTML %d KB (unter 400 KB)', intdiv(strlen($page['body']), 1024)));
    $last = request($base, '/blog/beitrag-4000?cpage=' . $pages, null, '', null);
    T::same($total - ($pages - 1) * 50, $items($last['body']), 'letzte Kommentarseite (' . $pages . ') mit dem Rest');
    T::check(str_contains($last['body'], 'cpage=' . ($pages - 1) . '#comments') && !str_contains($last['body'], 'cpage=' . ($pages + 1)), 'letzte Seite: zurück, kein Weiter');
    T::same($items($last['body']), $items(request($base, '/blog/beitrag-4000?cpage=999999', null, '', null)['body']), 'Seitenzahl über dem Ende zeigt die letzte Seite');

    // Erste und letzte Seite: über einen Index, ohne Sortierung. Für die erste Seite eines Beitrags mit sehr vielen Kommentaren
    // wählt MariaDB je nach Statistik auch idx_post_date (Index in Datumsreihenfolge, endet nach 50 Treffern); später
    // idx_comments_post_status_date (Schema v29).
    foreach (['/blog/beitrag-4000' => $page, '/blog/beitrag-4000?cpage=' . $pages => request($base, '/blog/beitrag-4000?cpage=' . $pages, null, $stats, 'cm' . md5('last'))] as $label => $logged) {
        $list = array_values(array_filter($logged['log'], static fn (string $sql): bool => str_contains($sql, 'FROM cms_comments') && str_contains($sql, "status = 'approved'") && str_contains($sql, 'ORDER BY post_date')));
        if (!T::check(count($list) === 1 && str_contains($list[0], 'LIMIT'), $label . ': Kommentarliste mit LIMIT im Protokoll der Seite (' . count($list) . ')')) {
            continue;
        }
        $plan = explainRows($pdo, $list[0], [$postId]);
        $detail = (string) json_encode($plan, JSON_UNESCAPED_UNICODE);
        $ids = array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === 'cms_comments'))[0] ?? [];
        $rows = array_values(array_filter($plan, static fn (array $r): bool => ($r['table'] ?? '') === 'c'))[0] ?? [];
        T::check(in_array($ids['key'] ?? '', ['idx_comments_post_status_date', 'idx_post_date'], true) && ($ids['type'] ?? 'ALL') !== 'ALL', $label . ': IDs der Seite über einen Index (' . ($ids['key'] ?? '-') . ')', $detail);
        T::check(($rows['key'] ?? '') === 'PRIMARY', $label . ': Kommentarzeilen über den Primärschlüssel', $detail);
        T::check(!str_contains($detail, 'filesort') && !str_contains($detail, 'index_merge'), $label . ': keine Sortierung, kein Index-Merge', $detail);
    }

    // PERF-23: Beitragsbild als Hero mit Vorrang, das Inhaltsbild lädt lazy.
    T::same(1, substr_count($page['body'], 'fetchpriority="high"'), 'genau ein Bild mit fetchpriority="high" (Beitragsbild)');
    $contentImage = preg_match('~<img[^>]+src="[^"]*bild-\d+[^"]*"[^>]*>~', (string) (explode('<div class="post-body post-body--detail"', $page['body'], 2)[1] ?? ''), $m) === 1 ? $m[0] : '';
    T::check($contentImage !== '' && str_contains($contentImage, 'loading="lazy"') && !str_contains($contentImage, 'fetchpriority'), 'Inhaltsbild lädt lazy ohne fetchpriority', $contentImage);

    // PERF-25: editorjs-content.css nur auf Seiten mit Editor-Inhalt.
    T::check(str_contains($page['body'], 'editorjs-content.css'), 'Beitrag bindet editorjs-content.css ein');
    T::check(str_contains(request($base, '/seite-5', null, '', null)['body'], 'editorjs-content.css'), 'Seite bindet editorjs-content.css ein');
    foreach (['/', '/blog', '/kategorie/kategorie-3', '/tag/schlagwort-5', '/sitemap'] as $path) {
        T::check(!str_contains(request($base, $path, null, '', null)['body'], 'editorjs-content.css'), $path . ': ohne editorjs-content.css (kein Editor-Inhalt)');
    }

    // Nachprüfung PERF-25: Inhalt, der früher erst nach dem Kopf gerendert wurde (Knowledgebase-Eintrag, Autorenprofil), bindet
    // Stylesheet und kritische Regeln im <head> ein; vorher nur das Stylesheet am Seitenende, ohne die kritischen Regeln.
    $head = static fn (string $html): string => (string) strstr($html, '</head>', true);
    $styled = static fn (string $html): bool => str_contains($html, 'editorjs-content.css') && str_contains($html, 'id="cms-editorjs-critical-css"');
    $section = (string) json_encode(['time' => 1733800000000, 'blocks' => [['id' => 'k1', 'type' => 'paragraph', 'data' => ['text' => 'Abschnitt mit Editor-Inhalt.']]], 'version' => '2.31.0']);
    $pdo->prepare("INSERT INTO cms_kb_entries (title, keyword, slug, excerpt, content, is_active) VALUES ('Stilprobe', 'Stilprobebegriff', 'stilprobe', 'Kurz', ?, 1)")->execute([$section]);
    $structuredData = $pdo->query("SELECT setting_value FROM cms_kb_settings WHERE setting_key = 'enable_structured_data'")->fetchColumn();
    try {
        $kb = request($base, '/kb/stilprobe', null, '', null);
        T::same(200, $kb['status'], '/kb/stilprobe: Status 200');
        T::check($styled($head($kb['body'])), 'Knowledgebase-Eintrag: editorjs-content.css und kritische Regeln im <head>');
        // Ohne strukturierte Daten rendert vor dem Kopf sonst nichts die Bereiche (die JSON-LD-Ausgabe tat es nebenbei).
        $pdo->exec("INSERT INTO cms_kb_settings (setting_key, setting_value) VALUES ('enable_structured_data', '0') ON DUPLICATE KEY UPDATE setting_value = '0'");
        $kb = request($base, '/kb/stilprobe', null, '', null);
        T::check(str_contains($kb['body'], 'Abschnitt mit Editor-Inhalt.') && $styled($head($kb['body'])), 'Knowledgebase-Eintrag ohne strukturierte Daten: editorjs-content.css und kritische Regeln im <head>');
    } finally {
        $pdo->exec("DELETE FROM cms_kb_entries WHERE slug = 'stilprobe'");
        $pdo->exec("DELETE FROM cms_kb_settings WHERE setting_key = 'enable_structured_data'");
        if ($structuredData !== false) {
            $pdo->prepare("INSERT INTO cms_kb_settings (setting_key, setting_value) VALUES ('enable_structured_data', ?)")->execute([$structuredData]);
        }
    }
    // Profiltexte sind standardmäßig nur für angemeldete Mitglieder sichtbar.
    $author = request($base, '/author/user2', $jars['member'] ?? null, '', null);
    T::same(200, $author['status'], '/author/user2: Status 200');
    T::check(str_contains($author['body'], 'Kurzprofil von Mitglied 2') && $styled($head($author['body'])), 'Autorenprofil mit Profiltext: editorjs-content.css und kritische Regeln im <head>');
    $bootstrap = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Bootstrap.php');
    $fallback = substr($bootstrap, (int) strpos($bootstrap, "Hooks::addAction('body_end', static function () use (&\$editorJsContentStylesState"), 600);
    T::check(str_contains($fallback, '$printEditorJsContentStyles();') && str_contains(substr($bootstrap, (int) strpos($bootstrap, '$printEditorJsContentStyles = static function'), 2000), 'id="cms-editorjs-critical-css"'),
        'Rückfall am Seitenende gibt die kritischen Regeln mit aus');

    // Nachprüfung PERF-23: Seite mit Seitenbild als Hero und Inhaltsbild hat ebenfalls nur ein Bild mit Vorrang.
    $heroImage = (string) $pdo->query("SELECT featured_image FROM cms_posts WHERE slug = 'beitrag-4000'")->fetchColumn();
    $pdo->prepare("UPDATE cms_pages SET featured_image = ? WHERE slug = 'seite-5'")->execute([$heroImage]);
    try {
        $pageHtml = request($base, '/seite-5', null, '', null)['body'];
        T::check(str_contains($pageHtml, 'page-hero__media'), 'Seite mit Seitenbild als Hero');
        T::same(1, substr_count($pageHtml, 'fetchpriority="high"'), 'Seite: genau ein Bild mit fetchpriority="high" (Seitenbild)');
        $pageContentImage = preg_match('~<img[^>]+src="[^"]*bild-\d+[^"]*"[^>]*>~', (string) (explode('<div class="post-body page-content">', $pageHtml, 2)[1] ?? ''), $m) === 1 ? $m[0] : '';
        T::check($pageContentImage !== '' && str_contains($pageContentImage, 'loading="lazy"') && !str_contains($pageContentImage, 'fetchpriority'), 'Seite: Inhaltsbild lädt lazy ohne fetchpriority', $pageContentImage);
    } finally {
        $pdo->exec("UPDATE cms_pages SET featured_image = NULL WHERE slug = 'seite-5'");
    }

    // PERF-26: PhotoSwipe-Init mit Version der Bibliothek, die Module übernehmen sie.
    $init = preg_match('~<script type="module" src="([^"]*photoswipe-init\.js[^"]*)"~', $page['body'], $m) === 1 ? html_entity_decode($m[1]) : '';
    T::check(preg_match('~[?&]pswp=\d+~', $init) === 1, 'photoswipe-init.js trägt die Version der Bibliothek (pswp)', $init);
    $initSource = request($base, '/assets/js/photoswipe-init.js', null, '', null)['body'];
    T::check(str_contains($initSource, "import(libraryUrl('photoswipe-lightbox.esm.min.js'))") && str_contains($initSource, "import(libraryUrl('photoswipe.esm.min.js'))")
        && str_contains($initSource, "libraryUrl('photoswipe.css')") && str_contains($initSource, "searchParams.get('pswp')"), 'Module und CSS werden mit ?v=<Version> geladen');

    // PERF-14: Inline-CSP-Laufzeit ohne Kommentare und Einrückung.
    $runtime = preg_match('~<script id="cms-csp-runtime"[^>]*>(.*?)</script>~s', $page['body'], $m) === 1 ? $m[1] : '';
    T::check($runtime !== '' && strlen($runtime) < 5000 && !str_contains($runtime, '/*') && preg_match('~^\s*//~m', $runtime) !== 1, sprintf('Inline-CSP-Laufzeit %d Byte, ohne Kommentare', strlen($runtime)));
});

// Audit 4.3.6 (PERF-24, PERF-16): Feed, API und Beitrag laden nur den Katalog der Seitensprache (vorher immer de und en, ausgelöst
// durch die Löschfrist-Bezeichnungen in cms_init) und kein Carbon (vorher diffForHumans() in time_ago(), rund 70 Dateien).
T::run('Sprachkatalog nur der benutzten Sprache, kein Carbon (PERF-24, PERF-16)', static function () use ($base, $stats): void {
    // Die API antwortet ohne Anmeldung mit 401; geprüft wird, was die Anfrage bis dahin lädt.
    foreach (['/feed' => 200, '/api/v1/pages' => 401, '/blog/beitrag-4000' => 200, '/' => 200] as $path => $status) {
        request($base, $path, null, $stats, null);
        $page = request($base, $path, null, $stats, 'l' . md5($path));
        T::same($status, $page['status'], $path . ': Status ' . $status);
        T::check(!in_array('en', $page['locales'], true), $path . ': kein englischer Katalog (geladen: ' . (implode(', ', $page['locales']) ?: 'keiner') . ')');
        T::same(0, $page['carbon'], $path . ': keine Carbon-Datei eingebunden');
    }
});

// Audit 4.3.6 (PERF-22, CORE-11): Die Seitensuche las alle Beiträge per LIKE (ohne Treffer: ganze Tabelle, 60.000 Beiträge 2,2 s).
// Mit Suchindex prüft LIKE nur die Kandidaten des Index; ohne Index Zeitlimit je Anweisung. ß/ss und ae/ä finden einander.
T::run('Seitensuche: Vorauswahl aus dem Suchindex, Zeitlimit ohne Index, ß/ss und Umschreibungen (PERF-22, CORE-11)', static function () use ($dbName, $base, $stats, $siteDir): void {
    $pdo = sitePdo($dbName);
    $posts = (int) $pdo->query('SELECT COUNT(*) FROM cms_posts')->fetchColumn();
    $columns = array_values(array_diff($pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_posts' AND EXTRA NOT LIKE '%GENERATED%' ORDER BY ORDINAL_POSITION")->fetchAll(\PDO::FETCH_COLUMN), ['id']));
    $clone = static function (string $slug, string $title, string $text, string $publishedAt, string $excerpt = '') use ($pdo, $columns): void {
        $content = (string) json_encode(['time' => 1733800000000, 'blocks' => [['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE);
        $overrides = ['slug' => $slug, 'title' => $title, 'content' => $content, 'excerpt' => $excerpt, 'status' => 'published', 'published_at' => $publishedAt, 'created_at' => $publishedAt, 'trashed_at' => null, 'planned_at' => null];
        $select = implode(', ', array_map(static fn (string $c): string => array_key_exists($c, $overrides) ? ':' . $c : '`' . $c . '`', $columns));
        $stmt = $pdo->prepare('INSERT INTO cms_posts (`' . implode('`, `', $columns) . "`) SELECT {$select} FROM cms_posts WHERE slug = 'beitrag-10'");
        $stmt->execute(array_intersect_key($overrides, array_flip($columns)));
    };
    $old = date('Y-m-d H:i:s', time() - 400 * 86400);
    $clone('test-strassenbau', 'Planung im Straßenbau', 'Die Baustelle an der Hauptstraße betreut das Team von Frau Müller.', $old);
    // Nachprüfung PERF-22/CORE-11: Akzente in beide Richtungen, Umlaut als Umschreibung im Text, Wort nur hinten im langen Auszug.
    $clone('test-cafe', 'Besuch im Café', 'Señor Núñez empfiehlt die Crème brûlée an der Façade.', $old);
    $clone('test-cafebar', 'Die Cafe-Bar am Hafen', 'Geöffnet ab acht.', $old);
    $clone('test-mueller', 'Sprechstunde', 'Rückfragen beantwortet Herr Mueller aus dem Bauamt.', $old);
    $clone('test-auszug', 'Langer Auszug', 'Kurzer Inhalt.', $old, str_repeat('Ein Satz als Füllung für den Auszug. ', 12) . 'Am Ende steht der Zitronenfalter.');
    $accentCases = [
        'cafe' => 'test-cafe', 'café' => 'test-cafebar', 'Señor' => 'test-cafe', 'senor' => 'test-cafe', 'facade' => 'test-cafe', 'brulee' => 'test-cafe',
        'Müller' => 'test-mueller', 'Mueller' => 'test-strassenbau', 'Zitronenfalter' => 'test-auszug',
    ];
    $slugs = static function (string $html): array {
        preg_match_all('#/blog/([a-z0-9-]+)#', $html, $m);

        return array_values(array_unique($m[1]));
    };
    // Eigene Suchanfragen über dem Limit der Seitensuche (30 je Minute und IP): Zähler vor jeder Anfrage leeren.
    $find = static function (string $q) use ($pdo, $base, $slugs): array {
        $pdo->exec("DELETE FROM cms_login_attempts WHERE action LIKE '%search%'");

        return $slugs(request($base, '/search?q=' . rawurlencode($q), null, '', null)['body']);
    };

    // Ohne Suchindex: LIKE über alle Zeilen, mit Zeitlimit; ß/ss und ue/ü.
    foreach (['STRASSENBAU', 'strassenbau', 'Hauptstrasse', 'Mueller'] as $q) {
        T::check(in_array('test-strassenbau', $slugs(request($base, '/search?q=' . rawurlencode($q), null, '', null)['body']), true), 'ohne Index: „' . $q . '“ findet „Straßenbau … Hauptstraße … Müller“ (CORE-11)');
    }
    foreach ($accentCases as $q => $slug) {
        T::check(in_array($slug, $find($q), true), 'ohne Index: „' . $q . '“ findet ' . $slug);
    }
    $scan = request($base, '/search?q=xyznichtda', null, $stats, 's' . md5('scan'));
    $hinted = array_filter($scan['log'], static fn (string $sql): bool => str_contains($sql, 'FROM cms_posts') && (str_contains($sql, 'MAX_EXECUTION_TIME(') || str_contains($sql, 'max_statement_time=')));
    T::check($hinted !== [], 'ohne Index: Beitragssuche mit Zeitlimit je Anweisung (MAX_EXECUTION_TIME bzw. max_statement_time)');
    $technikBefore = $slugs(request($base, '/search?q=Technik', null, '', null)['body']);

    // Suchindex aufbauen wie `search:reindex` auf der Konsole (eigene Kopie von cli.php: bestimmt die Konfiguration über __DIR__).
    if (is_link($siteDir . '/cli.php')) {
        unlink($siteDir . '/cli.php');
        copy(dirname(__DIR__, 2) . '/CMS/cli.php', $siteDir . '/cli.php');
    }
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($siteDir . '/cli.php') . ' search:reindex --allow-root 2>&1', $output, $code);
    if (!T::check($code === 0, 'Suchindex aufgebaut (search:reindex)', implode("\n", array_slice($output, -10)))) {
        return;
    }

    request($base, '/search?q=xyznichtda', null, $stats, null);
    $indexed = request($base, '/search?q=xyznichtda', null, $stats, 's' . md5('index'));
    T::same(200, $indexed['status'], 'mit Index: Suche ohne Treffer, Status 200');
    T::check($scan['scan_rows'] - $indexed['scan_rows'] >= 0.8 * $posts, sprintf('mit Index: Beitragstabelle nicht mehr durchsucht (%d statt %d gelesene Zeilen, %d Beiträge)', $indexed['scan_rows'], $scan['scan_rows'], $posts));
    T::check($indexed['sql_ms'] < 100, sprintf('mit Index: SQL %.1f ms (unter 100 ms; ohne Index %.1f ms)', $indexed['sql_ms'], $scan['sql_ms']));
    T::check(budgetQuestions($indexed) <= 27, 'mit Index: ' . budgetQuestions($indexed) . ' Abfragen (Budget 27)', patternReport($indexed['log']));
    T::info(sprintf('Suche ohne Treffer: ohne Index %.1f ms SQL, %d Zeilen; mit Index %.1f ms SQL, %d Zeilen', $scan['sql_ms'], $scan['scan_rows'], $indexed['sql_ms'], $indexed['scan_rows']));

    T::same($technikBefore, $slugs(request($base, '/search?q=Technik', null, '', null)['body']), 'mit Index: „Technik“ liefert dieselben Treffer in derselben Reihenfolge');
    foreach (['STRASSENBAU', 'Straßenbau', 'hauptstrasse', 'Mueller', 'Müller', 'baustell'] as $q) {
        T::check(in_array('test-strassenbau', $slugs(request($base, '/search?q=' . rawurlencode($q), null, '', null)['body']), true), 'mit Index: „' . $q . '“ findet den Beitrag');
    }
    foreach ($accentCases as $q => $slug) {
        T::check(in_array($slug, $find($q), true), 'mit Index: „' . $q . '“ findet ' . $slug);
    }
    // Ohne Inhalts-Hook veröffentlicht (z. B. geplant): bis zum stündlichen Abgleich nicht im Index, trotzdem gefunden.
    $clone('test-frisch', 'Frisch veröffentlicht', 'Ein Zebrastreifenprojekt ohne Indexeintrag.', date('Y-m-d H:i:s', time() - 600));
    T::check(in_array('test-frisch', $slugs(request($base, '/search?q=Zebrastreifenprojekt', null, '', null)['body']), true), 'mit Index: frisch veröffentlichter Beitrag ohne Indexeintrag gefunden');
    $pdo->exec("DELETE FROM cms_posts WHERE slug IN ('test-strassenbau', 'test-frisch', 'test-cafe', 'test-cafebar', 'test-mueller', 'test-auszug')");
});

// Audit 4.3.6 (PERF-04): 1.000 Glossar-Einträge (Begriff und zwei Synonyme) machten einen Beitrag rund 200 ms langsamer (Regex je
// Eintrag, Begriff und Textsegment) und jede Frontend-Seite zählte die Einträge. Jetzt Begriffsliste je KB-Stand aus dem Cache und
// Regex nur für Begriffe, die im Inhalt vorkommen. Nachprüfung: Der KB-Stand (Aggregatabfrage über alle aktiven Einträge, bei
// 10.000 Einträgen rund 20 ms) lief noch auf jeder Seite; jetzt aus dem Cache, Schreibwege im Admin verwerfen ihn sofort.
T::run('Glossar-Verlinkung mit 1.000 Einträgen: Beitrag höchstens 30 ms langsamer, nicht mehr Abfragen (PERF-04)', static function () use ($dbName, $base, $stats, &$jars): void {
    $pdo = sitePdo($dbName);
    $path = '/blog/beitrag-4000';
    $median = static function () use ($base, $path): float {
        request($base, $path, null, '', null);
        $times = [];
        for ($i = 0; $i < 7; $i++) {
            $started = microtime(true);
            request($base, $path, null, '', null);
            $times[] = (microtime(true) - $started) * 1000;
        }
        sort($times);

        return $times[3];
    };
    // Speichern wie im Admin (Knowledgebase → Eintrag bearbeiten), damit die Schreibwege des Repositorys greifen.
    $save = static function (array $fields) use ($base, &$jars): int {
        $url = '/admin/knowledgebase?section=edit' . (($fields['entry_id'] ?? 0) > 0 ? '&id=' . (int) $fields['entry_id'] : '');
        $form = request($base, $url, $jars['admin'], '', null);
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m) !== 1) {
            return 0;
        }
        $result = request($base, $url, $jars['admin'], '', null, $fields + ['csrf_token' => html_entity_decode($m[1]), 'action' => 'save_entry', 'entry_id' => 0,
            'excerpt' => '', 'synonyms' => '', 'is_active' => '1', 'is_whole_word' => '1', 'is_case_sensitive' => '0', 'priority' => '100', 'max_links_per_page' => '1']);

        return $result['status'];
    };
    $versionQueries = static fn (array $page): int => count(array_filter($page['log'], static fn (string $sql): bool => str_contains($sql, 'CRC32(') && str_contains($sql, 'kb_entries')));
    request($base, $path, null, $stats, null);
    $before = request($base, $path, null, $stats, 'kb' . md5('before'));
    $msBefore = $median();

    $rows = [];
    for ($i = 1; $i <= 1000; $i++) {
        $rows[] = sprintf("('Fachbegriff %d', 'Fachbegriff%d', 'fachbegriff-%d', 'Kurzbeschreibung %d', 'Synonym%da, Synonym%db', 1)", $i, $i, $i, $i, $i, $i);
    }
    $pdo->exec('INSERT INTO cms_kb_entries (title, keyword, slug, excerpt, synonyms, is_active) VALUES ' . implode(', ', $rows));
    try {
        T::check(in_array($save(['title' => 'Hervorhebung', 'keyword' => 'Hervorhebung', 'slug' => 'hervorhebung', 'excerpt' => 'Betonte Textstelle', 'synonyms' => 'Betonung']), [302, 303], true), 'Eintrag „Hervorhebung“ im Admin angelegt');
        $entryId = (int) $pdo->query("SELECT id FROM cms_kb_entries WHERE slug = 'hervorhebung'")->fetchColumn();
        $after = request($base, $path, null, $stats, 'kb' . md5('after'));
        T::check(str_contains($after['body'], '/kb/hervorhebung'), 'Begriff „Hervorhebung“ im Beitrag verlinkt (auch die 1.000 per SQL angelegten Einträge sind im Stand)');
        T::same(1, $versionQueries($after), 'nach dem Speichern: KB-Stand einmal neu bestimmt');
        $msAfter = $median();
        T::check($msAfter - $msBefore <= 30, sprintf('Beitrag %.1f ms statt %.1f ms (höchstens 30 ms langsamer)', $msAfter, $msBefore));
        $warm = request($base, $path, null, $stats, 'kb' . md5('warm'));
        T::check(budgetQuestions($warm) <= budgetQuestions($before), 'Abfragen ' . budgetQuestions($warm) . ' (ohne Einträge ' . budgetQuestions($before) . ')', patternReport($warm['log']));
        T::same(0, $versionQueries($warm), 'Folgeaufruf: KB-Stand aus dem Cache, keine Aggregatabfrage über alle Einträge');
        $home = request($base, '/', null, $stats, 'kb' . md5('home'));
        T::same(0, $versionQueries($home), 'Startseite: keine Aggregatabfrage über alle Einträge');

        // Änderungen im Admin wirken sofort (Schreibwege verwerfen den gespeicherten Stand).
        T::check(in_array($save(['entry_id' => $entryId, 'title' => 'Hervorhebung', 'keyword' => 'Hervorhebung', 'slug' => 'hervorhebung', 'is_active' => '0']), [302, 303], true), 'Eintrag im Admin deaktiviert');
        T::check(!str_contains(request($base, $path, null, '', null)['body'], '/kb/hervorhebung'), 'deaktivierter Eintrag sofort nicht mehr verlinkt');
        T::check(in_array($save(['entry_id' => $entryId, 'title' => 'Hervorhebung', 'keyword' => 'Praxis', 'slug' => 'praxis-begriff']), [302, 303], true), 'Eintrag im Admin geändert und aktiviert');
        $changed = request($base, $path, null, '', null)['body'];
        T::check(str_contains($changed, '/kb/praxis-begriff'), 'geänderter Begriff sofort verlinkt');

        // Änderungen direkt in der Datenbank (ohne Repository): nach Ablauf des gespeicherten Stands (höchstens 60 s).
        $repository = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/Knowledgebase/Repository/EntryRepository.php');
        T::check(preg_match('/LINKING_VERSION_TTL = (\d+);/', $repository, $m) === 1 && (int) $m[1] > 0 && (int) $m[1] <= 60
            && str_contains($repository, '$cache->set($this->linkingVersionCacheKey(), $version, $ttl);'), 'KB-Stand höchstens 60 s im Cache (Änderungen ohne Repository)');
        $linker = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/Knowledgebase/Service/Linker.php');
        T::check(str_contains($linker, '$entryCount = $enableFullBuffer ? EntryRepository::instance()->countActiveEntries() : 0;'), 'Anzahl der Einträge nur für den Vollpuffer');
    } finally {
        $pdo->exec("DELETE FROM cms_kb_entries WHERE slug LIKE 'fachbegriff-%' OR slug IN ('hervorhebung', 'praxis-begriff')");
    }
});

// AP-12.8: Lighthouse mobil gegen dieselbe Installation (nur mit node, Playwright, Lighthouse und chrome-launcher, sonst Hinweis).
T::run('Frontend mobil (Lighthouse): Leistung und Layoutstabilität im Standard-Theme', static function () use ($siteDir): void {
    $probe = 'node -e ' . escapeshellarg("require.resolve('playwright');require.resolve('chrome-launcher');require.resolve('lighthouse/package.json')") . ' 2>&1';
    exec($probe, $ignored, $code);
    if ($code !== 0) {
        T::info('übersprungen: node mit playwright, chrome-launcher und lighthouse nicht gefunden (NODE_PATH)');

        return;
    }
    $min = (int) (getenv('CMS_TEST_LIGHTHOUSE_MIN') ?: 90);
    [$browserServer, $browserBase] = startServer($siteDir, 4);
    try {
        $paths = ['/', '/blog/beitrag-4000', '/seite-5', '/kategorie/kategorie-3'];
        // Forum nur, wenn die Community in der Testinstallation aktiv ist (frische Installation: Modul aus).
        if (request($browserBase, '/forum', null, '', null)['status'] === 200) {
            $paths[] = '/forum';
        }
        $cmd = 'node ' . escapeshellarg(__DIR__ . '/browser.cjs') . ' ' . escapeshellarg($browserBase) . ' ' . $min . ' ' . implode(' ', array_map('escapeshellarg', $paths)) . ' 2>/dev/null';
        $result = json_decode((string) shell_exec($cmd), true);
    } finally {
        proc_terminate($browserServer);
        proc_close($browserServer);
    }
    if (!is_array($result) || isset($result['abort'])) {
        T::check(false, 'Lighthouse lief durch', is_array($result) ? (string) $result['abort'] : 'keine Ausgabe');

        return;
    }
    foreach ($result['rows'] as $row) {
        T::check($row['error'] === '', $row['path'] . ': ohne Laufzeitfehler', $row['error']);
        T::check($row['score'] >= $min, sprintf('%s: Leistung mobil %d (mindestens %d)', $row['path'], $row['score'], $min));
        T::check($row['cls'] <= 0.1, sprintf('%s: CLS %.3f (höchstens 0,1)', $row['path'], $row['cls']));
        $weights = [];
        foreach ($row['weights'] as $kind => $kb) {
            $weights[] = $kind . ' ' . $kb . ' KB';
        }
        T::info(sprintf('%-24s Leistung %3d, LCP %s, TBT %s, blockierend %d, %s', $row['path'], $row['score'], $row['lcp'], $row['tbt'], $row['blocking'], implode(', ', $weights)));
    }
});

T::finish();

// ── Hilfsfunktionen ─────────────────────────────────────────────────────────────────────────────────────────────

/** Gastseiten der Theme-Prüfungen (AP-436-13). */
function themeCheckPaths(): array
{
    return ['/', '/blog', '/blog/beitrag-4000', '/blog/beitrag-5000', '/author/user-30', '/feed', '/seite-5', '/kategorie/kategorie-3', '/tag/schlagwort-5', '/search?q=Technik', '/gibt-es-nicht-12345', '/sitemap', '/authors'];
}

/**
 * Ausgangslage für die Theme-Prüfungen (AP-436-13): Beiträge 5000 (Titelthema), 4988 (Artikelliste) und 4984 (Kartenraster der
 * Startseite) ohne Auszug (Editor.js-Inhalt), Beitrag 4989 mit Sonderzeichen im Auszug, Beitrag 5000 vom Autor ohne Anzeigenamen
 * (user30), leerer Logo-Text im Customizer, Titelbild von Beitrag 4000 in 1600 × 900 mit erzeugten Größen (`-small`, `-medium`)
 * wie nach dem Upload. Reihenfolge der Startseite bei Faktor 1: 5000, dann 4989 … 4985 (Liste), 4984 … 4982 (Karten); 4990 bis
 * 4999 sind Entwurf, geplant oder im Papierkorb (CoreSiteFixture).
 */
function prepareThemeChecks(\PDO $pdo, string $siteDir): void
{
    $pdo->exec("UPDATE cms_posts SET excerpt = '' WHERE id IN (5000, 4988, 4984)");
    $pdo->prepare('UPDATE cms_posts SET excerpt = ? WHERE id = 4989')->execute(['Tom & Jerry sagen "Hallo" <b>laut</b>']);
    $pdo->exec("UPDATE cms_users SET display_name = '' WHERE id = 30");
    $pdo->exec('UPDATE cms_posts SET author_id = 30 WHERE id = 5000');
    $pdo->prepare('INSERT INTO cms_theme_customizations (theme_slug, setting_category, setting_key, setting_value) VALUES (?, ?, ?, ?)')
        ->execute(['cms-default', 'header', 'logo_text', '']);

    $original = $siteDir . '/uploads/' . CoreSiteFixture::mediaPath(8000);
    if (!function_exists('imagecreatetruecolor')) {
        return;
    }
    foreach (['' => 1600, '-small' => 400, '-medium' => 800] as $suffix => $width) {
        $image = imagecreatetruecolor($width, (int) round($width * 9 / 16));
        imagefill($image, 0, 0, imagecolorallocate($image, 40, 90, 140));
        imagejpeg($image, $suffix === '' ? $original : preg_replace('/\.jpg$/', $suffix . '.jpg', $original), 70);
        imagedestroy($image);
    }
    touch($original, time() - 60);
}

function adminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function sitePdo(string $dbName): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/**
 * Testinstallation ohne Kopie des Codes: Verzeichnisse und Dateien des Repositorys als symbolische Verknüpfung, eigene `cache/`,
 * `logs/`, `uploads/`, `config/` und eigene Kopien von `index.php` und `config.php` (beide bestimmen Pfade über `__DIR__`).
 * Wer in der Testinstallation Code ändert, ändert das Repository. Mit `CMS_TEST_PERF_COPY=1` eine echte Kopie (Messungen mit
 * geändertem Code, Audit 4.2 NEW-03).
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
        if (getenv('CMS_TEST_PERF_COPY') === '1') {
            copyTree($source . '/' . $entry, $siteDir . '/' . $entry);
        } else {
            symlink($source . '/' . $entry, $siteDir . '/' . $entry);
        }
    }
    copy($source . '/index.php', $siteDir . '/index.php');
    copy($source . '/config.php', $siteDir . '/config.php');
    foreach (['cache', 'logs', 'uploads', 'config', 'backups', 'private', 'perf-stats'] as $dir) {
        mkdir($siteDir . '/' . $dir, 0755, true);
    }

    // Testumgebung mit PHP unter der Mindestversion der gebündelten Bibliotheken: die Plattformprüfung des Bootstraps
    // (`Bootstrap::validateBundledPhpPlatform()`) als bestanden vormerken, gleiche Signatur wie dort. Gemessen werden Abfragen.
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
    $site = ['site_name' => 'Leistungstest', 'site_url' => 'http://127.0.0.1', 'admin_email' => 'admin@example.test'];
    $modules = $installer->getDefaultInstallableCoreModuleStates();
    $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
    $pdo = sitePdo($dbName);
    $installer->createDatabaseTables($pdo, 'cms_');
    $ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', 'Admin-Perf-2026!x', 'cms_') === true;
    $ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $modules, 'classic');
    $installer->initializeLandingPageData($pdo, 'cms_');
    $installer->clearSchemaManagerFlagFile();
    $installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
    exit($ok ? 0 : 1);
}

/** Klassen und Konfiguration der Testinstallation in diesem Prozess laden (für Hilfsaufrufe ohne Webserver). */
function bootSite(string $siteDir): void
{
    define('ABSPATH', $siteDir . '/');
    if (version_compare(PHP_VERSION, '8.4.1', '<')) {
        define('CMS_MIN_PHP_VERSION', PHP_VERSION);
    }
    require_once $siteDir . '/config.php';
    spl_autoload_register(static function (string $class) use ($siteDir): void {
        if (str_starts_with($class, 'CMS\\')) {
            $file = $siteDir . '/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });
}

/**
 * Indizes und Datenübernahmen von Schema v29 wie im ausdrücklichen Datenbank-Update (`MigrationManager`, `$explicit = true`).
 * Gibt 0 zurück, wenn alle Marken gesetzt und alle Indizes vorhanden sind.
 */
function runSchemaV29Update(string $siteDir): int
{
    bootSite($siteDir);
    $db = \CMS\Database::instance();
    $result = \CMS\Services\Schema\SchemaV29::ensureIndexes($db, true) + \CMS\Services\Schema\SchemaV29::migrate($db, true);
    $failed = array_filter($result, static fn (string $outcome): bool => !in_array($outcome, ['done', 'already', 'created'], true));
    if ($failed !== [] || \CMS\Services\Schema\SchemaV29::pendingMarkers($db) !== []) {
        fwrite(STDERR, json_encode($result, JSON_UNESCAPED_UNICODE) . PHP_EOL);

        return 1;
    }

    return 0;
}

/**
 * Hook `cms_after_post_save` im Prozess der Testinstallation (Konfiguration und Klassen der Installation, eigene Verbindung), wie
 * nach dem Speichern im Beitragseditor. Für die Pflege von `post_tag_rel.sort_at` (4.3.6, PERF-18).
 */
function runSaveHook(string $siteDir, int $postId): void
{
    bootSite($siteDir);
    \CMS\Services\FeatureHooks\FeedHooks::register();
    \CMS\Hooks::doAction('cms_after_post_save', $postId, [], []);
}

/**
 * Täglicher Cron (`cms_cron_daily`) mit den Rückrufen aus FeedHooks im Prozess der Testinstallation: Abgleich von published_at und
 * post_tag_rel.sort_at (4.3.6, CORE-07, PERF-18).
 */
function runDailyCron(string $siteDir): void
{
    bootSite($siteDir);
    \CMS\Services\FeatureHooks\FeedHooks::register();
    \CMS\Hooks::doAction('cms_cron_daily');
}

/**
 * Schritte wie auf der Konsole (`cli.php`, Cron) in einem eigenen Prozess gegen die Testinstallation (Audit 4.3.6).
 *   exec <sql…>  Database::instance()->getPdo()->exec() je Anweisung (PERF-08)
 *   flush        Database::instance()->flushSchemaCache()
 *   race         Wettlauf zwischen einer Existenzprüfung (Web-Request nachgebildet) und einer Schemaänderung bzw. dem Löschen der
 *                Cache-Datei durch einen anderen Prozess, während die Prüfung information_schema liest
 *   all-users    Anzahl aus UserService::getAllUsers() (CORE-13: öffentliche API, bis zu 9.999 Benutzer)
 * Ausgabe: eine JSON-Zeile.
 *
 * @param list<string> $args
 */
function cliTask(string $siteDir, string $action, array $args): void
{
    define('ABSPATH', $siteDir . '/');
    if (version_compare(PHP_VERSION, '8.4.1', '<')) {
        define('CMS_MIN_PHP_VERSION', PHP_VERSION);
    }
    require_once $siteDir . '/config.php';
    require_once $siteDir . '/core/autoload.php';
    $db = \CMS\Database::instance();
    $out = ['status' => 'ok'];
    if ($action === 'exec') {
        foreach ($args as $sql) {
            $db->getPdo()->exec($sql);
        }
    } elseif ($action === 'flush') {
        $db->flushSchemaCache();
    } elseif ($action === 'race') {
        // Existenzprüfung wie im Web-Request (Cache an); `$during` läuft, nachdem information_schema geantwortet hat.
        $web = static fn (): \CMS\Database => new class () extends \CMS\Database {
            public ?\Closure $during = null;

            public function __construct()
            {
                (new \ReflectionMethod(\CMS\Database::class, 'connect'))->invoke($this);
            }

            protected function persistentSchemaCacheEnabled(): bool
            {
                return true;
            }

            public function get_var(string $query, array $params = []): mixed
            {
                $value = parent::get_var($query, $params);
                if ($this->during !== null && str_contains($query, 'information_schema')) {
                    $during = $this->during;
                    $this->during = null;
                    $during();
                }

                return $value;
            }
        };
        $file = (string) (new \ReflectionMethod(\CMS\Database::class, 'persistentSchemaCacheFile'))->invoke($db);
        $entry = static function (string $key) use ($file): ?array {
            clearstatcache();
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
            $value = is_array($data) ? ($data[$key] ?? null) : null;

            return is_array($value) ? [(bool) $value[0]] : null;
        };
        $db->getPdo()->exec('DROP TABLE IF EXISTS cms_race_control');
        $db->getPdo()->exec('DROP TABLE IF EXISTS cms_race_late');
        $db->getPdo()->exec('DROP TABLE IF EXISTS cms_race_deleted');

        $control = $web();
        $out['control_result'] = $control->tableExists('cms_race_control');
        $out['control_entry'] = $entry('t:cms_race_control');

        $late = $web();
        $late->tableExists('cms_posts');
        $late->during = static function () use ($db): void {
            $db->getPdo()->exec('CREATE TABLE cms_race_late (id INT UNSIGNED NOT NULL PRIMARY KEY)');
        };
        $out['late_result'] = $late->tableExists('cms_race_late');
        $out['late_entry'] = $entry('t:cms_race_late');
        $out['late_fresh'] = $web()->tableExists('cms_race_late');

        $deleted = $web();
        $deleted->tableExists('cms_posts');
        $deleted->during = static function () use ($file): void {
            @unlink($file);
        };
        $deleted->tableExists('cms_race_deleted');
        clearstatcache();
        $out['deleted_file_exists'] = is_file($file);

        $db->getPdo()->exec('DROP TABLE IF EXISTS cms_race_late');
    } elseif ($action === 'all-users') {
        $out['count'] = count(\CMS\Services\UserService::getInstance()->getAllUsers());
    }
    echo json_encode($out) . PHP_EOL;
}

/** @param list<string> $args @return array<string, mixed> */
function cliTaskRun(string $siteDir, string $action, array $args): array
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --cli ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($action)
        . ($args !== [] ? ' ' . implode(' ', array_map('escapeshellarg', $args)) : '') . ' 2>&1';
    $output = trim((string) shell_exec($command));
    $decoded = json_decode((string) substr((string) strrchr("\n" . $output, "\n"), 1), true);

    return is_array($decoded) ? $decoded : ['status' => 'Ausgabe ohne JSON: ' . substr($output, 0, 1000)];
}

/** Tabellen (content_mode table) und Hub-Sites (content_mode hub) mit verteilten Änderungszeitpunkten. */
function seedSiteTables(\PDO $pdo, int $tables, int $hubs): void
{
    $rows = [];
    $base = time() - 86400 * 400;
    for ($i = 1; $i <= $tables + $hubs; $i++) {
        $hub = $i > $tables;
        $settings = $hub ? ['content_mode' => 'hub', 'hub_slug' => 'hub-site-' . $i, 'hub_template' => 'general-it'] : ['content_mode' => 'table'];
        // Je zwei Einträge mit gleichem Zeitpunkt: die ID entscheidet (stabile Seitengrenzen).
        $at = date('Y-m-d H:i:s', $base + intdiv($i, 2) * 3600);
        $rows[] = [($hub ? 'Hub ' : 'Tabelle ') . $i, $hub ? null : 'tabelle-' . $i, 'Beschreibung ' . $i, '[{"label":"A","type":"text"}]', '[["x"]]', (string) json_encode($settings), $at, $at];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        $pdo->prepare('INSERT INTO cms_site_tables (table_name, table_slug, description, columns_json, rows_json, settings_json, created_at, updated_at) VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?)')))
            ->execute(array_merge(...$chunk));
    }
}

/**
 * Verwendungsindex der Medien wie nach dem Neuaufbau: je Beitrag und Seite die Verwendung des Beitragsbilds und des Bildes im
 * Inhalt (Pfade aus der Fixture), dazu der Zeitstempel des Aufbaus.
 *
 * @param array<string, int> $sizes
 */
function seedMediaUsage(\PDO $pdo, array $sizes): void
{
    $rows = [];
    $now = date('Y-m-d H:i:s');
    for ($i = 1; $i <= $sizes['posts']; $i++) {
        $rows[] = [CoreSiteFixture::mediaPath(($i * 7) % $sizes['media']), 'post', $i, 'featured', $now];
        $rows[] = [CoreSiteFixture::mediaPath(($i * 7) % $sizes['media']), 'post', $i, 'content', $now];
    }
    for ($i = 1; $i <= $sizes['pages']; $i++) {
        $rows[] = [CoreSiteFixture::mediaPath($i % $sizes['media']), 'page', $i, 'content', $now];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        $pdo->prepare('INSERT IGNORE INTO cms_media_usage (media_path, content_type, content_id, context, updated_at) VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?)')))
            ->execute(array_merge(...$chunk));
    }
    $pdo->prepare("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('media_usage_index_built_at', ?, 1), ('media_usage_index_scope', ?, 1)")->execute([$now, \CMS\Services\Media\MediaUsageIndex::SCOPE]);
}

/**
 * EXPLAIN einer protokollierten Anweisung mit ihren Platzhalterwerten.
 *
 * @param list<mixed> $params
 * @return list<array<string, mixed>>
 */
function explainRows(\PDO $pdo, string $sql, array $params): array
{
    $statement = $pdo->prepare('EXPLAIN ' . $sql);
    // Ganzzahlen als INT binden (LIMIT ? im Kategorie-Feed; als String gebunden wäre LIMIT '25' ein Syntaxfehler).
    foreach (array_values($params) as $index => $value) {
        $statement->bindValue($index + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
    }
    $statement->execute();

    return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * Lastlauf: `$count` Aufrufe einer Seite, je `$concurrency` gleichzeitig (curl_multi), Zeiten in Millisekunden.
 *
 * @return array{p50: int, p95: int, max: int, kb: int, codes: array<int, int>}
 */
function loadRun(string $base, string $path, ?string $jar, int $count, int $concurrency): array
{
    $multi = curl_multi_init();
    $queued = 0;
    $active = 0;
    $times = [];
    $codes = [];
    $bytes = 0;
    $add = static function () use ($multi, $base, $path, $jar, $count, &$queued, &$active): void {
        if ($queued >= $count) {
            return;
        }
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) core-performance-load']]);
        if ($jar !== null) {
            curl_setopt($ch, CURLOPT_COOKIEFILE, $jar);
        }
        curl_multi_add_handle($multi, $ch);
        $queued++;
        $active++;
    };
    for ($i = 0; $i < $concurrency; $i++) {
        $add();
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.05);
        while (($info = curl_multi_info_read($multi)) !== false) {
            $ch = $info['handle'];
            $times[] = (int) round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $codes[$code] = ($codes[$code] ?? 0) + 1;
            $bytes = strlen((string) curl_multi_getcontent($ch));
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
            $active--;
            $add();
        }
    } while ($running > 0 || $active > 0);
    curl_multi_close($multi);
    sort($times);
    $n = count($times);

    return [
        'p50' => $n > 0 ? $times[intdiv($n, 2)] : 0,
        'p95' => $n > 0 ? $times[min($n - 1, (int) ceil($n * 0.95) - 1)] : 0,
        'max' => $n > 0 ? $times[$n - 1] : 0,
        'kb' => (int) ($bytes / 1024),
        'codes' => $codes,
    ];
}

/** @return array{0: resource, 1: string} Prozess und Basis-URL */
function startServer(string $siteDir, int $workers = 1, bool $opcache = false): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($probe, false), strrpos((string) stream_socket_get_name($probe, false), ':') + 1);
    fclose($probe);
    $env = array_merge(getenv(), ['CMS_PERF_SITE' => $siteDir, 'CMS_PERF_STATS' => $siteDir . '/perf-stats']);
    // Ein Prozess für das Zählen (Questions je Verbindung); der Browser-Teil braucht mehrere, sonst hält eine leere
    // Vorab-Verbindung von Chrome den einzigen Prozess fest und die Seite stockt.
    unset($env['PHP_CLI_SERVER_WORKERS']);
    if ($workers > 1) {
        $env['PHP_CLI_SERVER_WORKERS'] = (string) $workers;
    }
    // Lasttest: OPcache wie im Betrieb (sonst übersetzt jeder Aufruf den ganzen Code neu); die Zählläufe brauchen es nicht.
    $command = $opcache ? [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-S', '127.0.0.1:' . $port, '-t', $siteDir, __DIR__ . '/router.php'] : [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $siteDir, __DIR__ . '/router.php'];
    // 4.3.6 (PERF-19): Speichergrenze des Servers wie im Betrieb (z. B. 128M), Standard: die des Testprozesses.
    $memoryLimit = (string) getenv('CMS_TEST_PERF_MEMORY_LIMIT');
    if ($memoryLimit !== '') {
        array_splice($command, 1, 0, ['-d', 'memory_limit=' . $memoryLimit]);
    }
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $siteDir . '/logs/server.log', 'a'], 2 => ['file', $siteDir . '/logs/server.log', 'a']], $pipes, $siteDir, $env);
    $base = 'http://127.0.0.1:' . $port;
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(50000);
    }

    return [$process, $base];
}

/**
 * @return array{status: int, questions: int, ddl: int, log: list<string>, body: string}
 */
function request(string $base, string $path, ?string $jar, string $stats, ?string $perfId, array $post = []): array
{
    $ch = curl_init($base . $path);
    $headers = ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) core-performance'];
    if ($perfId !== null) {
        $headers[] = 'X-Perf-Id: ' . $perfId;
        @unlink($stats . '/' . $perfId . '.json');
    }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false]);
    if ($jar !== null) {
        curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
    }
    if ($post !== []) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $data = ['questions' => 0, 'ddl' => 0, 'log' => [], 'memory_peak' => 0];
    if ($perfId !== null) {
        $file = $stats . '/' . $perfId . '.json';
        for ($i = 0; $i < 50 && !is_file($file); $i++) {
            usleep(20000);
        }
        $data = json_decode((string) @file_get_contents($file), true) ?: $data;
    }

    return ['status' => $status, 'questions' => (int) $data['questions'], 'ddl' => (int) ($data['ddl'] ?? 0), 'log' => (array) $data['log'], 'body' => $body,
        'sql_ms' => (float) ($data['sql_ms'] ?? 0), 'scan_rows' => (int) ($data['scan_rows'] ?? 0), 'locales' => (array) ($data['locales'] ?? []), 'carbon' => (int) ($data['carbon'] ?? 0),
        'memory_peak' => (int) ($data['memory_peak'] ?? 0)];
}

/** Anmeldung über das Formular `/cms-login`; Cookie-Datei oder null. */
function login(string $base, string $user, string $password): ?string
{
    $jar = tempnam(sys_get_temp_dir(), 'cms-perf-jar');
    $form = request($base, '/cms-login', $jar, '', null);
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m) !== 1) {
        return null;
    }
    $result = request($base, '/cms-login', $jar, '', null, ['csrf_token' => $m[1], 'redirect' => '/member', 'username' => $user, 'password' => $password]);

    return $result['status'] === 302 && !str_contains((string) file_get_contents($jar), 'login_error') && str_contains((string) file_get_contents($jar), "\t") ? $jar : null;
}

/**
 * Abfragemuster (Zeichenketten und Zahlen als Platzhalter) mit Anzahl.
 *
 * @param list<string> $log
 * @return array<string, int>
 */
function patterns(array $log): array
{
    $counts = [];
    foreach ($log as $sql) {
        $pattern = preg_replace(["/'(?:[^'\\\\]|\\\\.)*'/", '/\b\d+\b/', '/\s+/'], ['?', 'N', ' '], trim($sql)) ?? $sql;
        $counts[$pattern] = ($counts[$pattern] ?? 0) + 1;
    }
    arsort($counts);

    return $counts;
}

/** @param list<string> $log */
/**
 * Abfragen einer Anfrage ohne die zufällige Aufräumabfrage der Anmeldedrosselung: `Security::checkDbRateLimit()` löscht
 * bei etwa jeder 20. Anfrage alte Einträge aus `login_attempts`. Mitgezählt machte sie das Budget zum Glücksspiel
 * (Suche ohne Treffer: 28 statt 27 in rund 5 % der Läufe).
 *
 * @param array{questions: int, log: list<string>} $page
 */
function budgetQuestions(array $page): int
{
    $occasional = array_filter($page['log'], static fn (string $sql): bool => preg_match('/^\s*DELETE FROM \S*login_attempts WHERE attempted_at < \?/i', $sql) === 1);

    return $page['questions'] - count($occasional) - batchSummary($page['log'])['extra'];
}

/**
 * Stapelabfragen mit fester Stapelgröße (Audit 4.2 NEW-02): [Muster (Gruppe 1 = Name der Familie), Stapelgröße]. Ihre Zahl wächst
 * mit der Datenmenge (z. B. Dateien eines Medienordners), nicht mit der Zahl der Listenzeilen einer Seite.
 *
 * @return list<array{0: string, 1: int}>
 */
function batchedLookups(): array
{
    return [
        // DatabaseMediaUsageStore::rowsForPaths() (CHUNK = 200): Verwendungen aller Dateien des Medienordners.
        ['/^\s*SELECT media_path, content_type, content_id, context FROM (cms_media_usage) WHERE media_path IN \(([?,\s]*)\)/', 200],
        // ContentTableReferenceExtractor::describeMany() (500 je Abfrage): Titel der verwendenden Beiträge und Seiten.
        ['/^\s*SELECT id, title, slug FROM (cms_posts|cms_pages) WHERE id IN \(([?,\s]*)\)/', 500],
    ];
}

/**
 * Stapelabfragen einer Anfrage: Stapel je Familie, Zahl der zusätzlichen Stapel (zählen nicht gegen das Budget), Verstöße (mehr als
 * ein nicht voller Stapel = keine Stapelung, sondern Abfragen je Zeile) und das Protokoll mit einem Stapel je gültiger Familie.
 *
 * @param list<string> $log
 * @return array{extra: int, problems: list<string>, families: array<string, array{0: int, 1: int}>, log: list<string>}
 */
function batchSummary(array $log): array
{
    $members = [];
    foreach ($log as $index => $sql) {
        foreach (batchedLookups() as [$regex, $chunk]) {
            if (preg_match($regex, $sql, $m) === 1) {
                $members[$m[1]][] = [$index, substr_count($m[2], '?'), $chunk];
                break;
            }
        }
    }
    $extra = 0;
    $problems = [];
    $families = [];
    $drop = [];
    foreach ($members as $family => $statements) {
        $sizes = array_column($statements, 1);
        $chunk = $statements[0][2];
        $notFull = count(array_filter($sizes, static fn (int $size): bool => $size !== $chunk));
        $families[$family] = [count($statements), array_sum($sizes)];
        if ($notFull > 1) {
            $problems[] = $family . ': ' . $notFull . ' von ' . count($statements) . ' Stapeln nicht voll (' . $chunk . '), Größen ' . implode(', ', $sizes);
            continue;
        }
        $extra += count($statements) - 1;
        foreach (array_slice($statements, 1) as [$index]) {
            $drop[$index] = true;
        }
    }

    return ['extra' => $extra, 'problems' => $problems, 'families' => $families, 'log' => array_values(array_diff_key($log, $drop))];
}

function patternReport(array $log): string
{
    $lines = [];
    foreach (patterns($log) as $pattern => $count) {
        $lines[] = str_pad((string) $count, 3, ' ', STR_PAD_LEFT) . '  ' . substr($pattern, 0, 180);
    }

    return implode("\n", $lines);
}

function copyTree(string $source, string $target): void
{
    if (is_link($source) || is_file($source)) {
        copy($source, $target);

        return;
    }
    mkdir($target, 0755, true);
    foreach (scandir($source) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            copyTree($source . '/' . $entry, $target . '/' . $entry);
        }
    }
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
