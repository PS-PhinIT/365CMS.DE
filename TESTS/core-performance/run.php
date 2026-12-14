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
 * `CMS_TEST_PERF_SCALE` (Standard 1) skaliert die Datenmenge; die Budgets hängen nicht von ihr ab.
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
        ['Startseite', '/', null, 22, 200],
        ['Blog', '/blog', null, 21, 200],
        ['Blog Seite 50', '/blog?page=50', null, 21, 200],
        ['Beitrag', '/blog/beitrag-4000', null, 25, 200],
        ['Seite', '/seite-5', null, 22, 200],
        ['Kategorie', '/kategorie/kategorie-3', null, 23, 200],
        ['Schlagwort', '/tag/schlagwort-5', null, 22, 200],
        ['Autor', '/author/admin', null, 25, 200],
        ['Suche', '/search?q=Technik', null, 29, 200],
        ['Suche ohne Treffer', '/search?q=xyznichtda', null, 27, 200],
        ['404', '/gibt-es-nicht-12345', null, 22, 404],
        ['RSS-Feed', '/feed', null, 10, 200],
        ['HTML-Sitemap', '/sitemap', null, 24, 200],
        ['Mitglied: Übersicht', '/member/dashboard', 'member', 47, 200],
        ['Mitglied: Profil', '/member/profile', 'member', 24, 200],
        ['Mitglied: Benachrichtigungen', '/member/notifications', 'member', 25, 200],
        ['Mitglied: Abo', '/member/subscription', 'member', 28, 200],
        ['Mitglied: Rechnungen', '/member/invoices', 'member', 24, 200],
        ['Mitglied: Dateien', '/member/media', 'member', 24, 200],
        ['Admin: Übersicht', '/admin', 'admin', 59, 200],
        ['Admin: Beiträge', '/admin/posts', 'admin', 35, 200],
        ['Admin: Seiten', '/admin/pages', 'admin', 34, 200],
        ['Admin: Benutzer', '/admin/users', 'admin', 40, 200],
        ['Admin: Medien', '/admin/media', 'admin', 19, 200],
        ['Admin: Medienordner', '/admin/media?path=2025/03', 'admin', 25, 200],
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
        // Zähler der Status-Reiter über der Seitenliste (je Status eine Zählung).
        'SELECT COUNT(*) FROM cms_pages WHERE status = ?' => PHP_INT_MAX,
        'SELECT COUNT(*) FROM cms_posts p WHERE p.status = ?' => PHP_INT_MAX,
        // Einzelne Einstellungen mit autoload = 0: die Schalter einer Seite, je Schlüssel einmal (Benutzerliste:
        // Mitgliederbereich und Abo-Sichtbarkeit). Die Versionsstände je Anfrage kommen seit 4.2.12 aus dem Options-Cache
        // (vorher Grenze 6). Eine Abfrage je Listenzeile überschreitet die Grenze.
        'SELECT option_value FROM cms_settings WHERE option_name = ? LIMIT N' => 3,
    ][$pattern] ?? N_PLUS_ONE_MAX;
}

if (($argv[1] ?? '') === '--install') {
    installSite((string) $argv[2], (string) $argv[3]);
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

$dbName = TestDatabasePrefix::resolve('cperf_') . getmypid();
$siteDir = sys_get_temp_dir() . '/cms-core-performance-' . getmypid();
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
adminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
adminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --install ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($dbName), $code);
if ($code !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)');
    T::finish();
}
$scale = max(0.05, (float) (getenv('CMS_TEST_PERF_SCALE') ?: 1));
$sizes = array_map(static fn (int $n): int => max(10, (int) round($n * $scale)), CoreSiteFixture::DEFAULT_SIZES);
$sizes['media'] = max(500, $sizes['media']);
$seeded = CoreSiteFixture::seed(sitePdo($dbName), 'cms_', $sizes, $siteDir . '/uploads');
// Medien-Verwendungsindex als aufgebaut markieren und füllen wie nach dem Lauf unter Medien → Werkzeuge (Ordneransicht nutzt ihn).
seedMediaUsage(sitePdo($dbName), $seeded);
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
        $repeats = array_filter(patterns($page['log']), static fn (int $count, string $pattern): bool => $count > repeatLimit($pattern), ARRAY_FILTER_USE_BOTH);
        T::check($repeats === [], $label . ': kein Abfragemuster öfter als ' . N_PLUS_ONE_MAX . ' mal', implode("\n", array_map(static fn (string $sql, int $n): string => $n . ' × ' . substr($sql, 0, 200), array_keys($repeats), $repeats)));
        $ddl = array_values(array_filter($page['log'], static fn (string $sql): bool => preg_match('/^\s*(CREATE|ALTER|DROP|SHOW\s+(FULL\s+)?(COLUMNS|INDEX))\b/i', $sql) === 1));
        T::check($page['ddl'] === 0, $label . ': keine Schema-Arbeit im Dauerbetrieb (' . $page['ddl'] . ' laut Server)', implode("\n", array_map(static fn (string $sql): string => substr(preg_replace('/\s+/', ' ', $sql) ?? '', 0, 160), $ddl)));
        T::info(sprintf('%-30s %3d Abfragen (Budget %d)', $label, $questions, $budget));
    }
    T::info('Summe aller Seiten: ' . $total . ' Abfragen');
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

// AP-12.2: Startseite „Beliebt“ (INFO-11) und die Listen und Zähler im Adminbereich lasen vor 4.2.12 die ganze Tabelle und sortierten
// sie (EXPLAIN: type ALL, „Using filesort“), weil views, created_at, status und last_login keinen Index hatten. Die Anweisungen
// sind die der Seiten (allgemeines Abfrageprotokoll des Servers, Werte eingesetzt); die Indizes stehen in SchemaManager::REQUIRED_INDEXES.
T::run('Indizes für Startseite „Beliebt“ und Admin-Listen: EXPLAIN ohne Vollscan und ohne Sortierung (AP-12.2)', static function () use ($dbName): void {
    $now = date('Y-m-d H:i:s');
    $checks = [
        // [Bezeichnung, Anweisung, Alias der Haupttabelle, sortiert die Anweisung (ORDER BY … LIMIT)]
        ['Startseite „Beliebt“ (themes/cms-default/home.php)', "SELECT p.*, COALESCE(NULLIF(p.author_display_name, ''), NULLIF(u.display_name, ''), u.username) AS author_name, c.name AS category_name, c.slug AS category_slug FROM cms_posts p LEFT JOIN cms_users u ON p.author_id = u.id LEFT JOIN cms_post_categories c ON p.category_id = c.id WHERE (p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= '{$now}')) AND p.id NOT IN (1, 2, 3, 4, 5, 6) ORDER BY p.views DESC LIMIT 3", 'p', true],
        ['Admin: Beiträge (PostsModule)', "SELECT p.id, p.title, p.status, p.created_at, u.display_name AS author, c.name AS category_name, tu.display_name AS trashed_by_name FROM cms_posts p LEFT JOIN cms_users u ON p.author_id = u.id LEFT JOIN cms_post_categories c ON p.category_id = c.id LEFT JOIN cms_users tu ON p.trashed_by = tu.id WHERE p.status <> 'trash' ORDER BY p.created_at DESC LIMIT 200", 'p', true],
        // Bei 2.000 Benutzern sortiert der Optimierer lieber im Speicher (Kostenwahl, mit und ohne Index); geprüft wird deshalb an
        // einer Kopie mit 20-facher Zeilenzahl und denselben Indizes (CREATE TABLE … LIKE), wie sie eine große Installation hat.
        ['Admin: Benutzer, Seite 8, 40.000 Benutzer (UserService)', 'SELECT u.*, (SELECT COUNT(*) FROM cms_user_group_members ugm WHERE ugm.user_id = u.id) AS group_count FROM cms_perf_users_x20 u ORDER BY u.created_at DESC LIMIT 25 OFFSET 175', 'u', true],
        ['Admin: Formulareingänge (FormSubmissionService)', "SELECT s.*, f.title AS form_title, (SELECT COUNT(*) FROM cms_form_submission_files sf WHERE sf.submission_id = s.id) AS file_count FROM cms_form_submissions s LEFT JOIN cms_form_forms f ON f.id = s.form_id WHERE 1=1 AND s.status <> 'trash' ORDER BY s.created_at DESC, s.id DESC LIMIT 25 OFFSET 0", 's', true],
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
    $mysql = !str_contains((string) $pdo->query('SELECT VERSION()')->fetchColumn(), 'MariaDB');
    foreach ($checks as [$label, $sql, $alias, $sorted]) {
        // MySQL 8.0 verbindet die Formulareingänge mit den zwei Formularen der Testinstallation per Hash-Join und sortiert danach
        // (Kostenwahl bei zwei Formularen); auf MySQL nur als Hinweis, offen im AP-12-Bericht (12.2).
        if ($mysql && str_starts_with($label, 'Admin: Formulareingänge')) {
            $plan = $pdo->query('EXPLAIN ' . $sql)->fetchAll(\PDO::FETCH_ASSOC);
            T::info($label . ' (MySQL): ' . (string) json_encode(array_map(static fn (array $r): string => $r['table'] . ':' . $r['type'] . ':' . ($r['key'] ?? '-'), $plan)));
            continue;
        }
        $plan = $pdo->query('EXPLAIN ' . $sql)->fetchAll(\PDO::FETCH_ASSOC);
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
        symlink($source . '/' . $entry, $siteDir . '/' . $entry);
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
    $pdo->prepare("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('media_usage_index_built_at', ?, 1)")->execute([$now]);
}

/** @return array{0: resource, 1: string} Prozess und Basis-URL */
function startServer(string $siteDir, int $workers = 1): array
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
    $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $siteDir, __DIR__ . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $siteDir . '/logs/server.log', 'a'], 2 => ['file', $siteDir . '/logs/server.log', 'a']], $pipes, $siteDir, $env);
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
    $data = ['questions' => 0, 'ddl' => 0, 'log' => []];
    if ($perfId !== null) {
        $file = $stats . '/' . $perfId . '.json';
        for ($i = 0; $i < 50 && !is_file($file); $i++) {
            usleep(20000);
        }
        $data = json_decode((string) @file_get_contents($file), true) ?: $data;
    }

    return ['status' => $status, 'questions' => (int) $data['questions'], 'ddl' => (int) ($data['ddl'] ?? 0), 'log' => (array) $data['log'], 'body' => $body];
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

    return $page['questions'] - count($occasional);
}

function patternReport(array $log): string
{
    $lines = [];
    foreach (patterns($log) as $pattern => $count) {
        $lines[] = str_pad((string) $count, 3, ' ', STR_PAD_LEFT) . '  ' . substr($pattern, 0, 180);
    }

    return implode("\n", $lines);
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
