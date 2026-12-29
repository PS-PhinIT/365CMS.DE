<?php
/**
 * Theme-Vertrag über HTTP (Audit 4.3.6, AP-436-12): Standard-Theme cms-default auf einer frischen Testinstallation mit echtem
 * Datenbankserver, Aufrufe über den eingebauten PHP-Server (Router der Suite `core-performance`).
 *
 * Geprüft wird:
 *  - CORE-04: Crawl von `/en/` (Tiefe 3) ohne interne 404 und ohne Weiterleitung; nur Beiträge mit englischer Fassung, Titel
 *    aus `title_en`; Seitenleiste und verwandte Beiträge (auch über Zusatzkategorien) ebenso; Startseite im Landing-Modus,
 *    Rückfallvorlage index.php (/en/authors, /en/sitemap); Kategorielinks mit englischem Slug;
 *  - THEME-11: Standardziele (Startseite, Blog, Suche, Feed, Breadcrumbs) unter `/en` mit Sprachpräfix; Seed-Menüs neuer
 *    Installationen mit präfixfähigen Zielen; gespeicherte Menüs bleiben unverändert;
 *  - THEME-10, THEME-22: keine deutschen Standardtexte in Kopf und Fuß unter `/en` (auch angemeldet);
 *  - REFS-20: mobiles Menü ohne Anmeldung mit genau einem Login-Link, angemeldet ohne Login-Link (auch mit gespeicherten
 *    Anmelde-/Registrieren-Einträgen bestehender Installationen);
 *  - THEME-19: RSS-Symbol im Fuß nur bei aktiven Feeds, unter `/en` der englische Feed;
 *  - THEME-06: Beitrag ohne Kategorie verlinkt kein `/kategorie/blog`;
 *  - THEME-25: Archive mit hreflang-Paar, Meta-Beschreibung (Tag-Beschreibung aus cms_post_tags), og:locale und rel prev/next;
 *  - THEME-12: Legacy-Cookie-Banner mit `hidden` und in der Seitensprache;
 *  - THEME-27: Legacy-Anmeldevorlagen (auth_slug_mode = legacy) in der Seitensprache; /agb im Registrierungsformular nur mit Seite.
 *
 * Aufruf nur über `run.php` (oder direkt): `CMS_TEST_DB_HOST=… CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/theme-contract/http.php`.
 * Ohne Datenbank: Hinweis, Exit 0.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';

T::$verbose = in_array('-v', $argv ?? [], true);

const ADMIN_PASSWORD = 'Admin-Theme-2026!x';

function tcAdminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function tcSitePdo(string $dbName): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function tcRemoveTree(string $dir): void
{
    if ($dir === '' || (!file_exists($dir) && !is_link($dir))) {
        return;
    }
    if (is_link($dir) || is_file($dir)) {
        @unlink($dir);

        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            tcRemoveTree($dir . '/' . $entry);
        }
    }
    @rmdir($dir);
}

/** Testinstallation per symbolischer Verknüpfung (wie `core-performance`): Dateien darin NICHT bearbeiten. */
function tcBuildSite(string $siteDir): void
{
    $source = dirname(__DIR__, 2) . '/CMS';
    tcRemoveTree($siteDir);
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

/** Installer wie `install.php` (Schritt 5) in eigenem Prozess. */
function tcInstallSite(string $siteDir, string $dbName, string $siteUrl): void
{
    define('ABSPATH', $siteDir . '/');
    define('CMS_INSTALLER_RUNNING', true);
    require $siteDir . '/install/InstallerService.php';
    $installer = new \CMS\Install\InstallerService($siteDir);
    $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
    $site = ['site_name' => 'Themetest', 'site_url' => $siteUrl, 'admin_email' => 'admin@example.test'];
    $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
    $pdo = tcSitePdo($dbName);
    $installer->createDatabaseTables($pdo, 'cms_');
    $ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', ADMIN_PASSWORD, 'cms_') === true;
    $ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $installer->getDefaultInstallableCoreModuleStates(), 'classic');
    $installer->initializeLandingPageData($pdo, 'cms_');
    $installer->clearSchemaManagerFlagFile();
    $installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
    exit($ok ? 0 : 1);
}

/** @return array{status: int, body: string, location: string} */
function tcRequest(string $base, string $path, ?string $jar = null, array $post = []): array
{
    $ch = curl_init(str_starts_with($path, 'http') ? $path : $base . $path);
    $headers = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) theme-contract'],
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
            if (stripos($line, 'Location:') === 0) {
                $headers['location'] = trim(substr($line, 9));
            }

            return strlen($line);
        },
    ]);
    if ($jar !== null) {
        curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
    }
    if ($post !== []) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'location' => (string) ($headers['location'] ?? '')];
}

function tcLogin(string $base): ?string
{
    $jar = tempnam(sys_get_temp_dir(), 'cms-theme-jar');
    $form = tcRequest($base, '/cms-login', $jar);
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m) !== 1) {
        return null;
    }
    $result = tcRequest($base, '/cms-login', $jar, ['csrf_token' => $m[1], 'redirect' => '/member', 'username' => 'admin', 'password' => ADMIN_PASSWORD]);

    return $result['status'] === 302 ? $jar : null;
}

/** @return list<string> Ziele aller <a href> (Entities aufgelöst) */
function tcLinks(string $html): array
{
    preg_match_all('/<a\b[^>]*\bhref\s*=\s*"([^"]*)"/i', $html, $m);

    return array_map(static fn (string $href): string => html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $m[1]);
}

/** Interner Pfad (mit Query) eines Links oder null für externe Ziele, Anker und Schemata wie mailto:. */
function tcInternalPath(string $href, string $base, string $fromPath): ?string
{
    $href = trim($href);
    if ($href === '' || str_starts_with($href, '#') || preg_match('#^(mailto|tel|javascript|data):#i', $href) === 1) {
        return null;
    }
    if (str_starts_with($href, $base)) {
        $href = substr($href, strlen($base));
    } elseif (preg_match('#^(https?:)?//#i', $href) === 1) {
        return null;
    }
    if (!str_starts_with($href, '/')) {
        $dir = rtrim(substr($fromPath, 0, (int) strrpos(strtok($fromPath, '?') ?: '/', '/')), '/');
        $href = $dir . '/' . $href;
    }
    $href = (string) preg_replace('/#.*$/', '', $href);

    return $href === '' ? '/' : $href;
}

/** Textinhalt eines Elementbereichs (zwischen zwei Markierungen) ohne Tags. */
function tcSection(string $html, string $startPattern, string $endPattern): string
{
    if (preg_match($startPattern, $html, $s, PREG_OFFSET_CAPTURE) !== 1) {
        return '';
    }
    $start = $s[0][1];
    $rest = substr($html, $start);
    if (preg_match($endPattern, $rest, $e, PREG_OFFSET_CAPTURE, 1) === 1) {
        return substr($rest, 0, $e[0][1]);
    }

    return $rest;
}

/** @return array<string, string> name/property → content der <meta>-Tags */
function tcMeta(string $html): array
{
    $meta = [];
    preg_match_all('/<meta\b[^>]*>/i', $html, $tags);
    foreach ($tags[0] as $tag) {
        if (preg_match('/\b(?:name|property)\s*=\s*"([^"]+)"/i', $tag, $n) === 1 && preg_match('/\bcontent\s*=\s*"([^"]*)"/i', $tag, $c) === 1) {
            $meta[strtolower($n[1])] = html_entity_decode($c[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }

    return $meta;
}

/** @return array<string, string> hreflang → href der <link rel="alternate"> ohne Feed-Links */
function tcHreflang(string $html): array
{
    $result = [];
    preg_match_all('/<link\b[^>]*>/i', $html, $tags);
    foreach ($tags[0] as $tag) {
        if (preg_match('/\brel\s*=\s*"alternate"/i', $tag) === 1 && stripos($tag, 'application/rss+xml') === false
            && preg_match('/\bhreflang\s*=\s*"([^"]+)"/i', $tag, $l) === 1 && preg_match('/\bhref\s*=\s*"([^"]+)"/i', $tag, $h) === 1) {
            $result[strtolower($l[1])] = html_entity_decode($h[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }

    return $result;
}

function tcLinkRel(string $html, string $rel): ?string
{
    preg_match_all('/<link\b[^>]*>/i', $html, $tags);
    foreach ($tags[0] as $tag) {
        if (preg_match('/\brel\s*=\s*"' . preg_quote($rel, '/') . '"/i', $tag) === 1 && preg_match('/\bhref\s*=\s*"([^"]+)"/i', $tag, $h) === 1) {
            return html_entity_decode($h[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }

    return null;
}

/** Setzt eine Option in cms_settings (Einfügen oder Ersetzen). */
function tcSetOption(\PDO $pdo, string $name, string $value): void
{
    $pdo->prepare('DELETE FROM cms_settings WHERE option_name = ?')->execute([$name]);
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute([$name, $value]);
}

if (($argv[1] ?? '') === '--install') {
    tcInstallSite((string) $argv[2], (string) $argv[3], (string) $argv[4]);
}

$host = (string) getenv('CMS_TEST_DB_HOST');
if ($host === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl')) {
    echo '  Theme-Vertrag über HTTP übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)' . PHP_EOL;
    exit(0);
}

$dbName = TestDatabasePrefix::resolve('tcontract_') . getmypid() . '_' . bin2hex(random_bytes(3));
$siteDir = sys_get_temp_dir() . '/cms-theme-contract-' . $dbName;
$server = null;
$jars = [];
register_shutdown_function(static function () use (&$server, &$jars, $dbName, $siteDir): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach ($jars as $jar) {
        @unlink((string) $jar);
    }
    try {
        tcAdminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (\Throwable) {
    }
    tcRemoveTree($siteDir);
});

$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) stream_socket_get_name($probe, false), strrpos((string) stream_socket_get_name($probe, false), ':') + 1);
fclose($probe);
$base = 'http://127.0.0.1:' . $port;

tcBuildSite($siteDir);
tcAdminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --install ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($dbName) . ' ' . escapeshellarg($base), $code);
if ($code !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)');
    T::finish();
}

// ── Inhalte: acht nur-deutsche Beiträge, ein Beitrag mit englischer Fassung, ein Beitrag ohne Kategorie ─────────────────
$pdo = tcSitePdo($dbName);
$pdo->exec("INSERT INTO cms_post_categories (id, name, slug, slug_en, description) VALUES
    (1, 'Technik', 'technik', 'technology', 'Beiträge rund um Technik und Betrieb.'),
    (2, 'Nur Deutsch', 'nur-deutsch', NULL, 'Kategorie ohne englische Beiträge.')");
$pdo->exec("INSERT INTO cms_post_tags (id, name, slug, description, post_count) VALUES (1, 'Sicherheit', 'sicherheit', 'Alles zur Sicherheit.', 10)");
$insert = $pdo->prepare('INSERT INTO cms_posts (id, title, title_en, slug, slug_en, content, content_en, excerpt, excerpt_en, status, author_id, category_id, tags, views, created_at, published_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)');
$now = time();
for ($i = 1; $i <= 8; $i++) {
    $date = date('Y-m-d H:i:s', $now - (20 - $i) * 3600);
    $insert->execute([$i, 'Beitrag ' . $i, null, 'beitrag-' . $i, null, '<p>Deutscher Inhalt ' . $i . '</p>', null, 'Deutsche Kurzfassung ' . $i, null, 'published', $i <= 4 ? 2 : 1, 'Sicherheit', 100 * $i, $date, $date]);
}
// Älter als die deutschen Beiträge: vor 4.3.6 verdrängten diese ihn aus Hero und Liste, Titel kam aus `title`.
$date = date('Y-m-d H:i:s', $now - 40 * 3600);
$insert->execute([9, 'Deutsch EN', 'English Title EN', 'deutsch-en', 'english-en', '<p>Deutscher Inhalt</p>', '<p>English content</p>', 'Deutsche Kurzfassung EN', 'English summary EN', 'published', 1, 'Sicherheit', 5, $date, $date]);
$date = date('Y-m-d H:i:s', $now - 2 * 3600);
$insert->execute([10, 'Ohne Kategorie', null, 'ohne-kategorie', null, '<p>Ohne Kategorie</p>', null, 'Kurzfassung ohne Kategorie', null, 'published', null, '', 1, $date, $date]);
$pdo->exec('INSERT INTO cms_post_category_rel (post_id, category_id) VALUES (1, 2), (2, 2), (3, 2), (4, 2), (5, 1), (6, 1), (7, 1), (8, 1), (9, 1)');
$pdo->exec('INSERT INTO cms_post_tag_rel (post_id, tag_id) VALUES (1, 1), (2, 1), (3, 1), (4, 1), (5, 1), (6, 1), (7, 1), (8, 1), (9, 1)');
// Verwandte Beiträge (CORE-04): Beitrag 11 hat die Hauptkategorie „Werkzeuge“ und gehört nur über post_category_rel zu „Technik“;
// Beitrag 12 hat mit „Technik“ nichts zu tun. Beide mit englischer Fassung und deutschem Titel, der unter /en nicht erscheinen darf.
$pdo->exec("INSERT INTO cms_post_categories (id, name, slug, slug_en, description) VALUES (3, 'Werkzeuge', 'werkzeuge', 'tools', 'Werkzeuge und Skripte.')");
$date = date('Y-m-d H:i:s', $now - 41 * 3600);
$insert->execute([11, 'Zweiter Deutsch EN', 'Related Via Rel EN', 'zweiter-deutsch-en', 'related-via-rel-en', '<p>Zweiter deutscher Inhalt</p>', '<p>Second English content</p>', 'Zweite Kurzfassung', 'Second summary EN', 'published', 3, '', 3, $date, $date]);
$date = date('Y-m-d H:i:s', $now - 42 * 3600);
$insert->execute([12, 'Dritter Deutsch EN', 'Unrelated Tools EN', 'dritter-deutsch-en', 'unrelated-tools-en', '<p>Dritter deutscher Inhalt</p>', '<p>Third English content</p>', 'Dritte Kurzfassung', 'Third summary EN', 'published', 3, '', 2, $date, $date]);
$pdo->exec('INSERT INTO cms_post_category_rel (post_id, category_id) VALUES (11, 3), (11, 1), (12, 3)');
// Formulare und Newsletter (Core) verlinken die Datenschutz-Adresse aus Einstellungen → Formulare wie eingegeben (Vorgabe
// /datenschutz, ohne Seite ein 404); hier eine externe Adresse, damit der Crawl nur Ziele des Themes bewertet.
tcSetOption($pdo, 'forms.privacy_url', 'https://example.org/datenschutz');
// Kategorie-Archiv mit zwei Seiten (rel prev/next): drei Beiträge je Seite.
tcSetOption($pdo, 'posts_per_page', '3');

$env = array_merge(getenv(), ['CMS_PERF_SITE' => $siteDir, 'CMS_PERF_STATS' => $siteDir . '/perf-stats', 'PHP_CLI_SERVER_WORKERS' => '2']);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $siteDir, dirname(__DIR__) . '/core-performance/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $siteDir . '/logs/server.log', 'a'], 2 => ['file', $siteDir . '/logs/server.log', 'a']], $pipes, $siteDir, $env);
for ($i = 0; $i < 100; $i++) {
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if ($socket !== false) {
        fclose($socket);
        break;
    }
    usleep(50000);
}

// Erster Aufruf: Seed-Menüs anlegen (cms_init), Laufzeitschema.
tcRequest($base, '/');

T::run('REFS-20/THEME-11: Seed-Menüs neuer Installationen', static function () use ($pdo, $base): void {
    $menus = [];
    foreach ($pdo->query("SELECT option_name, option_value FROM cms_settings WHERE option_name LIKE 'menu\\_%'")->fetchAll(\PDO::FETCH_KEY_PAIR) as $name => $value) {
        $menus[(string) $name] = json_decode((string) $value, true) ?: [];
    }
    T::check(isset($menus['menu_mobile']), 'Seed-Menü „mobile“ angelegt');
    $loginItems = array_filter($menus['menu_mobile'] ?? [], static fn (array $item): bool => str_contains((string) ($item['url'] ?? ''), 'login'));
    T::check($loginItems === [], 'Mobiles Seed-Menü ohne Eintrag „Anmelden“ (der Kopf gibt die Anmelde-Links selbst aus)', json_encode($menus['menu_mobile'] ?? []));
    foreach ($menus as $name => $items) {
        foreach ($items as $item) {
            $url = (string) ($item['url'] ?? '');
            if (str_starts_with($url, '/') && (empty($item['locale_prefix']) || trim((string) ($item['label_key'] ?? '')) === '')) {
                T::check(false, $name . ': internes Ziel ' . $url . ' ohne Sprachpräfix- und Textkennzeichen (locale_prefix, label_key)');
            }
        }
    }
    // Optionale Seiten der Seed-Menüs (/about, /impressum, /datenschutz) gibt es auf der frischen Installation nicht: nicht verlinken.
    foreach (['/', '/en/'] as $path) {
        $body = tcRequest($base, $path)['body'];
        $missing = array_values(array_filter(tcLinks($body), static fn (string $href): bool => (str_starts_with($href, $base) || str_starts_with($href, '/'))
            && preg_match('#/(?:en/)?(?:about|impressum|datenschutz)(?:$|[?\#])#', $href) === 1));
        T::check($missing === [], $path . ': Seed-Menüs verlinken keine nicht vorhandenen Seiten', implode(', ', $missing));
    }
});

$jars['admin'] = tcLogin($base);

T::run('CORE-04: Crawl von /en/ (Tiefe 3) ohne interne 404 und ohne Weiterleitung', static function () use ($base): void {
    $queue = [['/en/', 0, '']];
    $seen = ['/en/' => true];
    $bad = [];
    $germanLinks = [];
    $visited = 0;
    while ($queue !== [] && $visited < 250) {
        [$path, $depth, $from] = array_shift($queue);
        $page = tcRequest($base, $path);
        $visited++;
        if ($page['status'] !== 200) {
            $bad[] = $path . ' → ' . $page['status'] . ($page['location'] !== '' ? ' (' . $page['location'] . ')' : '') . ' – verlinkt von ' . $from;
            continue;
        }
        $isHtml = str_contains($page['body'], '<html');
        $isEnglish = $isHtml && preg_match('#^/en(/|$|\?)#', $path) === 1;
        if (!$isHtml || $depth >= 3) {
            continue;
        }
        foreach (tcLinks($page['body']) as $href) {
            $target = tcInternalPath($href, $base, $path);
            if ($target === null || preg_match('#^/(?:en/)?(?:admin|member|logout|cms-|uploads/|assets/|themes/|feed)#', $target) === 1) {
                continue;
            }
            // Unter /en nur Ziele in /en (Sprachwechsel ausgenommen: hreflang-Links stehen im <head>, nicht als <a>).
            if ($isEnglish && preg_match('#^/en(/|$|\?)#', $target) !== 1 && !str_starts_with($target, '/comments')) {
                $germanLinks[$target][] = $path;
            }
            if (!isset($seen[$target])) {
                $seen[$target] = true;
                $queue[] = [$target, $depth + 1, $path];
            }
        }
    }
    T::check($visited >= 8, 'Crawl hat ' . $visited . ' Seiten besucht (mindestens Startseite, Blog, Beitrag, Kategorie, Tag, Autor, Suche, Kontakt)');
    T::check($bad === [], 'Alle internen Links unter /en liefern 200', implode("\n        ", array_slice($bad, 0, 30)));
    $report = [];
    foreach ($germanLinks as $target => $from) {
        $report[] = $target . ' (von ' . implode(', ', array_slice(array_unique($from), 0, 3)) . ')';
    }
    T::check($germanLinks === [], 'Seiten unter /en verlinken keine Ziele ohne /en-Präfix', implode("\n        ", array_slice($report, 0, 30)));
});

T::run('CORE-04: /en/ zeigt nur Beiträge mit englischer Fassung und deren englischen Titel', static function () use ($base): void {
    foreach (['/en/', '/en/blog', '/en/blog/english-en', '/en/kategorie/technology', '/en/tag/sicherheit'] as $path) {
        $page = tcRequest($base, $path);
        T::same(200, $page['status'], $path . ': Status 200');
        $main = tcSection($page['body'], '/<main\b/i', '/<\/main>/i');
        T::check(preg_match('/Beitrag \d|Ohne Kategorie|Deutsch EN/', $main) !== 1, $path . ': keine nur-deutschen Beiträge und kein deutscher Titel', preg_match('/.{0,60}(Beitrag \d|Ohne Kategorie|Deutsch EN).{0,60}/s', $main, $m) === 1 ? $m[0] : '');
        if ($path !== '/en/blog/english-en') {
            T::check(str_contains($main, 'English Title EN'), $path . ': EN-Beitrag mit title_en');
        }
    }
    $de = tcRequest($base, '/');
    T::check(str_contains($de['body'], 'Beitrag 8') && !str_contains($de['body'], 'English Title EN'), 'Deutsche Startseite unverändert (deutsche Titel, kein title_en)');
});

T::run('Verifier 4.3.6: Seitenvorlage, Blog-Seitenleiste, Suche, Archivübersicht und Fehlerseite unter /en mit Sprachpräfix', static function () use ($base, $pdo): void {
    $bump = static function () use ($pdo): void {
        $current = (int) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'site_content_version'")->fetchColumn();
        tcSetOption($pdo, 'site_content_version', (string) max(time(), $current + 1));
    };
    $pdo->exec("INSERT INTO cms_pages (title, title_en, slug, slug_en, content, content_en, status) VALUES ('Über uns', 'About us', 'ueber-uns', 'about-us', '<p>Deutscher Seiteninhalt</p>', '<p>English page content</p>', 'published')");
    $bump();
    try {
        $page = tcRequest($base, '/en/about-us');
        T::same(200, $page['status'], '/en/about-us: Status 200');
        $crumb = tcSection($page['body'], '/<nav class="breadcrumb-inner"/i', '/<\/nav>/i');
        T::same([$base . '/en'], tcLinks($crumb), 'page.php: Breadcrumb „Home“ unter /en verlinkt /en', strip_tags($crumb));
        $deCrumb = tcSection(tcRequest($base, '/ueber-uns')['body'], '/<nav class="breadcrumb-inner"/i', '/<\/nav>/i');
        T::same([$base . '/'], tcLinks($deCrumb), 'page.php: deutsche Seite verlinkt weiter die Startseite ohne Präfix');
    } finally {
        $pdo->exec("DELETE FROM cms_pages WHERE slug = 'ueber-uns'");
        $bump();
    }

    $sidebar = tcSection(tcRequest($base, '/en/blog')['body'], '/<aside class="sidebar"/i', '/<\/aside>/i');
    T::check(preg_match('/<form action="([^"]*)" method="GET" role="search">/', $sidebar, $m) === 1 && $m[1] === $base . '/en/search', 'blog.php: Suchformular der Seitenleiste unter /en/blog sendet an /en/search', $m[1] ?? mb_substr($sidebar, 0, 300));
    $deSidebar = tcSection(tcRequest($base, '/blog')['body'], '/<aside class="sidebar"/i', '/<\/aside>/i');
    T::check(str_contains($deSidebar, '<form action="' . $base . '/search" method="GET" role="search">'), 'blog.php: deutsche Seitenleiste sendet weiter an /search');

    $search = tcRequest($base, '/en/search?q=zzqqxx')['body'];
    T::check(str_contains($search, '<form class="search-form" action="' . $base . '/en/search"'), 'search.php: Formular „Suche verfeinern“ unter /en sendet an /en/search');
    $empty = tcSection($search, '/<div class="empty-state[\s"]/i', '/<\/div>/i');
    T::same([$base . '/en/blog'], tcLinks($empty), 'search.php: „Blog durchsuchen“ ohne Treffer verlinkt /en/blog');
    // Seitenlinks der Suche: Der Core übergibt (noch) keine Seitenzahl, die Vorlage wird hier statisch geprüft.
    $searchTemplate = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/themes/cms-default/search.php');
    T::check(!str_contains($searchTemplate, "SITE_URL . '/search'") && substr_count($searchTemplate, "meridian_localized_url('/search' . \$qBase . 'page=' . ") === 3, 'search.php: Seitenlinks über meridian_localized_url() mit Abfrage');

    $overview = tcSection(tcRequest($base, '/en/category?q=zzqqxx')['body'], '/<main\b/i', '/<\/main>/i');
    T::check(preg_match('#href="' . preg_quote($base, '#') . '/en/blog" class="btn-solid[\s"]#', $overview) === 1, 'archive-overview.php: „All articles“ ohne Treffer verlinkt /en/blog', implode(' ', tcLinks($overview)));

    $error = tcRequest($base, '/en/blog', null, ['ohne' => 'token']);
    $actions = tcSection($error['body'], '/<div class="error-actions"/i', '/<\/div>/i');
    T::check($error['status'] >= 400 && in_array($base . '/en', tcLinks($actions), true), 'error.php: „Zur Startseite“ unter /en verlinkt /en', $error['status'] . ' ' . implode(' ', tcLinks($actions)));
});

// Nachprüfung 4.3.6 (CORE-04, THEME-11/27): Die Suche unter /en zeigte den deutschen Titel und Auszug (Treffer nur über title_en
// gefunden, ausgegeben wurde `title`), deutsche Typ-Bezeichnungen und verlinkte Kategorien auf das deutsche Archiv.
T::run('Suche unter /en: englischer Titel und Auszug, englische Typ-Bezeichnung, Kategorie unter /en', static function () use ($base): void {
    $results = static fn (string $html): string => tcSection($html, '/<div class="article-list search-results[\s"]/i', '/<\/main>/i');
    $page = tcRequest($base, '/en/search?q=English+Title&type=posts');
    T::same(200, $page['status'], '/en/search?q=English Title: Status 200');
    $list = $results($page['body']);
    T::check(str_contains($list, 'English Title EN'), 'Treffer zeigt den englischen Titel', mb_substr(trim(strip_tags($list)), 0, 300));
    T::check(!str_contains($list, 'Deutsch EN') && !str_contains($list, 'Deutsche Kurzfassung'), 'kein deutscher Titel und kein deutscher Auszug', mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($list)) ?? ''), 0, 300));
    T::check(str_contains($list, 'English summary EN'), 'englischer Auszug');
    T::check(str_contains($list, '>Post</span>') && !str_contains($list, '>Beitrag</span>'), 'Typ-Bezeichnung „Post“ statt „Beitrag“', mb_substr($list, 0, 400));
    $postLinks = array_values(array_unique(array_filter(tcLinks($list), static fn (string $href): bool => str_contains($href, '/blog/'))));
    T::check($postLinks !== [] && array_filter($postLinks, static fn (string $href): bool => !str_starts_with($href, $base . '/en/blog/')) === [], 'Beitragslinks unter /en/blog/', implode(' ', $postLinks));
    foreach ($postLinks as $href) {
        T::same(200, tcRequest($base, $href)['status'], $href . ': Status 200');
    }

    $category = $results(tcRequest($base, '/en/search?q=Technik&type=categories')['body']);
    $categoryLinks = array_values(array_unique(tcLinks($category)));
    T::same([$base . '/en/category/technology'], $categoryLinks, 'Kategorie-Treffer verlinkt /en/category/<englischer Slug>', mb_substr(trim(strip_tags($category)), 0, 200));
    T::check(str_contains($category, '>Category</span>'), 'Typ-Bezeichnung „Category“');
    T::same(200, tcRequest($base, '/en/category/technology')['status'], '/en/category/technology: Status 200');
    $tag = $results(tcRequest($base, '/en/search?q=Sicherheit&type=tags')['body']);
    T::same([$base . '/en/tag/sicherheit'], array_values(array_unique(tcLinks($tag))), 'Tag-Treffer verlinkt /en/tag/<Slug>');

    // Deutsche Suche unverändert: deutscher Titel, deutsche Bezeichnungen, Archiv ohne Präfix.
    $de = $results(tcRequest($base, '/search?q=Deutsch+EN&type=posts')['body']);
    T::check(str_contains($de, 'Deutsch EN') && str_contains($de, '>Beitrag</span>') && !str_contains($de, 'English Title EN'), 'deutsche Suche: deutscher Titel und „Beitrag“', mb_substr(trim(strip_tags($de)), 0, 200));
    $deCategory = $results(tcRequest($base, '/search?q=Technik&type=categories')['body']);
    T::check(in_array($base . '/category/technik', tcLinks($deCategory), true) && str_contains($deCategory, '>Kategorie</span>'), 'deutsche Suche: Kategorie ohne Präfix, „Kategorie“', implode(' ', tcLinks($deCategory)));
});

T::run('THEME-11: Standardziele unter /en mit Sprachpräfix', static function () use ($base): void {
    $page = tcRequest($base, '/en/blog/english-en');
    $body = $page['body'];
    $header = tcSection($body, '/<header class="site-header/i', '/<\/header>/i');
    T::check(str_contains($header, 'href="' . $base . '/en"') || str_contains($header, 'href="' . $base . '/en/"'), 'Logo verlinkt /en');
    T::check(preg_match('#<form class="header-search-form" action="' . preg_quote($base, '#') . '/en/search"#', $body) === 1, 'Kopf-Suche sendet an /en/search');
    $breadcrumb = tcSection($body, '/<nav class="breadcrumb-inner"/i', '/<\/nav>/i');
    T::check(str_contains($breadcrumb, 'href="' . $base . '/en/blog"'), 'Breadcrumb „Blog“ verlinkt /en/blog', strip_tags($breadcrumb));
    $tag = tcRequest($base, '/en/tag/sicherheit')['body'];
    $tagCrumb = tcSection($tag, '/<nav class="breadcrumb[\s"]/i', '/<\/nav>/i');
    T::check(str_contains($tagCrumb, 'href="' . $base . '/en/blog"') && !str_contains($tagCrumb, 'Tag: '), 'Tag-Breadcrumb mit /en/blog und ohne festes „Tag: “', trim(preg_replace('/\s+/', ' ', strip_tags($tagCrumb)) ?? ''));
    $footer = tcSection(tcRequest($base, '/en/')['body'], '/<footer class="site-footer"/i', '/<\/footer>/i');
    foreach (tcLinks($footer) as $href) {
        $target = tcInternalPath($href, $base, '/en/');
        if ($target !== null && preg_match('#^/(?:en(?:/|$)|feed)#', $target) !== 1) {
            T::check(false, 'Fußlink ohne /en: ' . $target);
        }
    }
    // Deutsche Seite: Ziele ohne Präfix.
    $deHeader = tcSection(tcRequest($base, '/blog/beitrag-1')['body'], '/<header class="site-header/i', '/<\/header>/i');
    T::check(str_contains($deHeader, 'action="' . $base . '/search"'), 'Deutsche Kopf-Suche weiter /search');
});

T::run('THEME-11: gespeicherte Menüs führen auf englischen Seiten zu englischen Zielen (4.4.0)', static function () use ($base, $pdo): void {
    $saved = (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'menu_primary'")->fetchColumn();
    $pdo->prepare("UPDATE cms_settings SET option_value = ? WHERE option_name = 'menu_primary'")->execute([json_encode([
        ['label' => 'Eigener Blog', 'url' => '/blog', 'target' => '_self'],
        ['label' => 'Plugin', 'url' => '/plugin-ohne-englisch', 'target' => '_self'],
    ], JSON_UNESCAPED_UNICODE)]);
    try {
        $header = tcSection(tcRequest($base, '/en/')['body'], '/<nav class="primary-nav"/i', '/<\/nav>/i');
        T::check(preg_match('#href="/en/blog"[^>]*>\s*Eigener Blog#', $header) === 1, 'Gespeicherter Eintrag behält den Text und führt zum englischen Blog', trim(strip_tags($header)));
        T::check(str_contains($header, 'href="/plugin-ohne-englisch"'), 'Ziel ohne englische Fassung bleibt', trim(strip_tags($header)));
        $german = tcSection(tcRequest($base, '/')['body'], '/<nav class="primary-nav"/i', '/<\/nav>/i');
        T::check(str_contains($german, 'href="/blog"'), 'Deutsche Seite unverändert', trim(strip_tags($german)));
    } finally {
        $pdo->prepare("UPDATE cms_settings SET option_value = ? WHERE option_name = 'menu_primary'")->execute([$saved]);
    }
});

T::run('THEME-10/THEME-22: keine deutschen Standardtexte in Kopf und Fuß unter /en', static function () use ($base, &$jars): void {
    $german = ['Rubriken', 'Ressourcen', '>Über<', 'Praxisnahe Guides', 'Aktuelle Themen', 'Startseite', 'Script-Bibliothek', '>Suche<', 'Alle Rechte vorbehalten', '>Logout<', 'Anmelden', 'Abmelden', 'Kategorien'];
    foreach (['Gast' => null, 'Admin' => $jars['admin'] ?? null] as $who => $jar) {
        if ($who === 'Admin' && $jar === null) {
            T::check(false, 'Admin angemeldet');
            continue;
        }
        $body = tcRequest($base, '/en/blog', $jar)['body'];
        $chrome = tcSection($body, '/<header class="site-header/i', '/<main\b/i') . tcSection($body, '/<footer class="site-footer"/i', '/<\/footer>/i');
        $found = array_values(array_filter($german, static fn (string $word): bool => str_contains($chrome, $word)));
        T::check($found === [], $who . ': Kopf und Fuß unter /en ohne deutsche Standardtexte', implode(', ', $found));
    }
    $admin = tcRequest($base, '/blog', $jars['admin'] ?? null)['body'];
    T::check(str_contains($admin, '>Abmelden</button>') || preg_match('/btn-ghost--button">\s*Abmelden/', $admin) === 1, 'Deutscher Kopf angemeldet: „Abmelden“ statt „Logout“');
});

T::run('REFS-20: mobiles Menü mit genau einem Login-Link, angemeldet ohne', static function () use ($base, &$jars): void {
    $mobile = tcSection(tcRequest($base, '/')['body'], '/<div class="mobile-nav-body">/i', '/<div class="mobile-nav-search">|<\/nav>/i');
    T::same(1, substr_count($mobile, '/cms-login'), 'Gast: genau ein Login-Link im mobilen Menü');
    $mobileAdmin = tcSection(tcRequest($base, '/', $jars['admin'] ?? null)['body'], '/<div class="mobile-nav-body">/i', '/<div class="mobile-nav-search">|<\/nav>/i');
    T::same(0, substr_count($mobileAdmin, '/cms-login'), 'Admin: kein Login-Link im mobilen Menü');
});

T::run('REFS-20: gespeicherte Anmelde-/Registrieren-Einträge im mobilen Menü (bestehende Installationen)', static function () use ($base, $pdo, &$jars): void {
    // Bestehende Installationen haben noch den alten Seed-Eintrag „Anmelden“ → /cms-login gespeichert; der Kopf gibt die Links selbst aus.
    $saved = $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'menu_mobile'")->fetchColumn();
    tcSetOption($pdo, 'menu_mobile', (string) json_encode([
        ['label' => 'Anmelden', 'url' => '/cms-login', 'target' => '_self'],
        ['label' => 'Anmelden mit Ziel', 'url' => $base . '/cms-login?redirect=/x', 'target' => '_self'],
        ['label' => 'Registrieren', 'url' => '/cms-register', 'target' => '_self'],
        ['label' => 'Eigener Blog', 'url' => '/blog', 'target' => '_self'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    try {
        $mobile = static fn (?string $jar): string => tcSection(tcRequest($base, '/', $jar)['body'], '/<div class="mobile-nav-body">/i', '/<div class="mobile-nav-search">|<\/nav>/i');
        $guest = $mobile(null);
        T::check(str_contains($guest, 'Eigener Blog'), 'Gast: gespeichertes Menü wird ausgegeben (übrige Einträge unverändert)');
        T::same(1, substr_count($guest, '/cms-login'), 'Gast: genau ein Login-Link im mobilen Menü trotz zwei gespeicherter Anmelde-Einträge');
        T::same(1, substr_count($guest, '/cms-register'), 'Gast: genau ein Registrieren-Link im mobilen Menü');
        $admin = $mobile($jars['admin'] ?? null);
        T::check(str_contains($admin, 'Eigener Blog'), 'Admin: gespeichertes Menü wird ausgegeben');
        T::same(0, substr_count($admin, '/cms-login'), 'Admin: kein Login-Link aus dem gespeicherten Menü');
        T::same(0, substr_count($admin, '/cms-register'), 'Admin: kein Registrieren-Link aus dem gespeicherten Menü');
    } finally {
        if ($saved === false) {
            $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'menu_mobile'");
        } else {
            tcSetOption($pdo, 'menu_mobile', (string) $saved);
        }
    }
});

T::run('CORE-04: Verwandte Beiträge über Zusatzkategorien, Kategorielinks unter /en mit englischem Slug', static function () use ($base): void {
    $page = tcRequest($base, '/en/blog/english-en');
    T::same(200, $page['status'], '/en/blog/english-en: Status 200');
    $related = tcSection($page['body'], '/<section class="related-section"/i', '/<\/section>/i');
    T::check($related !== '', 'Abschnitt „Verwandte Beiträge“ vorhanden');
    T::check(str_contains($related, 'Related Via Rel EN') && str_contains($related, $base . '/en/blog/related-via-rel-en'), 'Beitrag, der nur über post_category_rel zu „Technik“ gehört, erscheint unter den verwandten Beiträgen', trim((string) preg_replace('/\s+/', ' ', strip_tags($related))));
    T::check(!str_contains($related, 'Unrelated Tools EN'), 'Beitrag ohne Bezug zu „Technik“ erscheint nicht (kein Rückfall auf die neuesten Beiträge)');
    foreach (['/en/', '/en/blog/english-en'] as $path) {
        $body = tcRequest($base, $path)['body'];
        $categoryLinks = array_values(array_filter(array_map(static fn (string $href): ?string => tcInternalPath($href, $base, $path), tcLinks($body)), static fn (?string $target): bool => $target !== null && preg_match('#/(?:kategorie|category)/#', $target) === 1));
        $wrong = array_values(array_unique(array_filter($categoryLinks, static fn (string $target): bool => !in_array($target, ['/en/category/technology', '/en/category/tools'], true))));
        T::check(in_array('/en/category/technology', $categoryLinks, true), $path . ': Kategorielink /en/category/technology vorhanden');
        T::check($wrong === [], $path . ': Kategorielinks nur mit englischem Slug (/en/category/<slug_en>)', implode(', ', $wrong));
        $footer = tcSection($body, '/<footer class="site-footer"/i', '/<\/footer>/i');
        T::check(str_contains($footer, 'href="' . $base . '/en/category/technology"') && !str_contains($footer, '/technik'), $path . ': Fuß („Rubriken“) verlinkt /en/category/technology');
    }
});

T::run('CORE-04: Startseite im Landing-Modus mit Beitragsliste unter /en', static function () use ($base, $pdo): void {
    $content = $pdo->query("SELECT id, data FROM cms_landing_sections WHERE type = 'content' ORDER BY id LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
    T::check(is_array($content), 'Landing-Abschnitt „content“ der Installation vorhanden');
    if (!is_array($content)) {
        return;
    }
    $pdo->prepare("DELETE FROM cms_theme_customizations WHERE theme_slug = 'cms-default' AND setting_category = 'homepage' AND setting_key = 'homepage_mode'")->execute();
    $pdo->prepare("INSERT INTO cms_theme_customizations (theme_slug, setting_category, setting_key, setting_value, user_id) VALUES ('cms-default', 'homepage', 'homepage_mode', 'landing', NULL)")->execute();
    $pdo->prepare('UPDATE cms_landing_sections SET data = ? WHERE id = ?')->execute([json_encode(['content_type' => 'posts', 'content_text' => '', 'posts_count' => 20]), (int) $content['id']]);
    try {
        $de = tcSection(tcRequest($base, '/')['body'], '/<main\b/i', '/<\/main>/i');
        T::check(str_contains($de, 'lp-posts-section') && str_contains($de, 'Beitrag 8'), 'Deutsche Startseite im Landing-Modus zeigt die Beitragsliste mit deutschen Beiträgen');
        $page = tcRequest($base, '/en/');
        T::same(200, $page['status'], '/en/ im Landing-Modus: Status 200');
        $main = tcSection($page['body'], '/<main\b/i', '/<\/main>/i');
        T::check(str_contains($main, 'lp-posts-section') && str_contains($main, 'English Title EN'), '/en/ im Landing-Modus: Beitragsliste mit englischem Titel');
        T::check(preg_match('/Beitrag \d|Ohne Kategorie|Deutsch EN/', $main) !== 1, '/en/ im Landing-Modus: keine nur-deutschen Beiträge und keine deutschen Titel', preg_match('/.{0,60}(Beitrag \d|Ohne Kategorie|Deutsch EN).{0,60}/s', $main, $m) === 1 ? $m[0] : '');
        $bad = [];
        foreach (array_unique(array_filter(array_map(static fn (string $href): ?string => tcInternalPath($href, $base, '/en/'), tcLinks($main)))) as $target) {
            if (preg_match('#^/(?:en/)?blog/#', $target) === 1) {
                $status = tcRequest($base, $target)['status'];
                if ($status !== 200 || !str_starts_with($target, '/en/')) {
                    $bad[] = $target . ' → ' . $status;
                }
            }
        }
        T::check($bad === [], '/en/ im Landing-Modus: alle Beitragslinks unter /en/blog/ mit Status 200', implode(', ', $bad));
    } finally {
        $pdo->prepare("DELETE FROM cms_theme_customizations WHERE theme_slug = 'cms-default' AND setting_category = 'homepage' AND setting_key = 'homepage_mode'")->execute();
        $pdo->prepare('UPDATE cms_landing_sections SET data = ? WHERE id = ?')->execute([(string) $content['data'], (int) $content['id']]);
    }
});

T::run('CORE-04: /en/authors und /en/sitemap (Rückfallvorlage, meridian_get_posts) nur mit englischen Beiträgen', static function () use ($base): void {
    $english = false;
    foreach (['/en/authors', '/en/sitemap'] as $path) {
        $page = tcRequest($base, $path);
        T::same(200, $page['status'], $path . ': Status 200');
        $main = tcSection($page['body'], '/<main\b/i', '/<\/main>/i');
        $english = $english || str_contains($main, 'English Title EN');
        T::check(preg_match('/Beitrag \d|Ohne Kategorie|Deutsch EN/', $main) !== 1, $path . ': keine nur-deutschen Beiträge und keine deutschen Titel', preg_match('/.{0,60}(Beitrag \d|Ohne Kategorie|Deutsch EN).{0,60}/s', $main, $m) === 1 ? $m[0] : '');
        $bad = [];
        foreach (array_unique(array_filter(array_map(static fn (string $href): ?string => tcInternalPath($href, $base, $path), tcLinks($page['body'])))) as $target) {
            if (preg_match('#^/(?:en/)?blog/#', $target) === 1) {
                $status = tcRequest($base, $target)['status'];
                if ($status !== 200 || !str_starts_with($target, '/en/')) {
                    $bad[] = $target . ' → ' . $status;
                }
            }
        }
        T::check($bad === [], $path . ': alle Beitragslinks unter /en/blog/ mit Status 200', implode(', ', $bad));
    }
    T::check($english, '/en/authors oder /en/sitemap führt den englischen Beitrag mit title_en');
});

T::run('THEME-19: RSS-Symbol im Fuß nur bei aktiven Feeds, unter /en der englische Feed', static function () use ($base, $pdo): void {
    $footer = static fn (string $path): string => tcSection(tcRequest($base, $path)['body'], '/<footer class="site-footer"/i', '/<\/footer>/i');
    T::check(str_contains($footer('/'), 'href="' . $base . '/feed"'), 'Feeds aktiv: deutscher Fuß verlinkt /feed');
    T::check(str_contains($footer('/en/'), 'href="' . $base . '/feed?lang=en"'), 'Feeds aktiv: englischer Fuß verlinkt /feed?lang=en');
    tcSetOption($pdo, 'feeds.enabled', '0');
    try {
        T::check(!str_contains($footer('/'), '/feed'), 'Feeds aus: kein RSS-Symbol im Fuß');
    } finally {
        $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'feeds.enabled'");
    }
});

T::run('THEME-06: Beitrag ohne Kategorie verlinkt kein /kategorie/blog', static function () use ($base): void {
    $page = tcRequest($base, '/blog/ohne-kategorie');
    T::same(200, $page['status'], 'Beitrag ohne Kategorie: Status 200');
    T::check(!str_contains($page['body'], '/kategorie/blog') && !str_contains($page['body'], '/category/blog'), 'Kein Link auf /kategorie/blog');
    foreach (tcLinks(tcSection($page['body'], '/<main\b/i', '/<\/main>/i')) as $href) {
        $target = tcInternalPath($href, $base, '/blog/ohne-kategorie');
        if ($target !== null && preg_match('#^/(kategorie|category)/#', $target) === 1 && tcRequest($base, $target)['status'] !== 200) {
            T::check(false, 'Kategorielink ' . $target . ' liefert kein 200');
        }
    }
});

T::run('THEME-25: Archive mit hreflang-Paar, Meta-Beschreibung, og:locale und rel prev/next', static function () use ($base): void {
    $cases = [
        // [Pfad, erwartete hreflang (Sprache → Pfad) oder [] wenn keine Gegenseite, Beschreibung enthält, og:locale]
        // Kanonische Archiv-URL der englischen Fassung: Basis `category` und englischer Slug (cms_get_archive_url()).
        ['/kategorie/technik', ['de' => '/kategorie/technik', 'en' => '/en/category/technology', 'x-default' => '/kategorie/technik'], 'Beiträge rund um Technik', 'de_DE'],
        ['/en/kategorie/technology', ['de' => '/kategorie/technik', 'en' => '/en/category/technology', 'x-default' => '/kategorie/technik'], 'Beiträge rund um Technik', 'en_US'],
        ['/kategorie/nur-deutsch', [], 'Kategorie ohne englische Beiträge', 'de_DE'],
        // Beschreibung des Tags aus cms_post_tags (der Router übergibt sie an die Vorlage, bis 4.3.5 fehlte sie: Sprachtext mit dem Namen).
        ['/tag/sicherheit', ['de' => '/tag/sicherheit', 'en' => '/en/tag/sicherheit', 'x-default' => '/tag/sicherheit'], 'Alles zur Sicherheit.', 'de_DE'],
        ['/en/tag/sicherheit', ['de' => '/tag/sicherheit', 'en' => '/en/tag/sicherheit', 'x-default' => '/tag/sicherheit'], 'Alles zur Sicherheit.', 'en_US'],
        ['/blog', ['de' => '/blog', 'en' => '/en/blog', 'x-default' => '/blog'], '', 'de_DE'],
        ['/en/blog', ['de' => '/blog', 'en' => '/en/blog', 'x-default' => '/blog'], '', 'en_US'],
        ['/', ['de' => '/', 'en' => '/en', 'x-default' => '/'], '', 'de_DE'],
        // Autorenseiten gibt es in jeder Sprache (Router antwortet mit 200).
        ['/author/user-1', ['de' => '/author/user-1', 'en' => '/en/author/user-1', 'x-default' => '/author/user-1'], '', 'de_DE'],
    ];
    foreach ($cases as [$path, $hreflang, $description, $ogLocale]) {
        $page = tcRequest($base, $path);
        T::same(200, $page['status'], $path . ': Status 200');
        $head = tcSection($page['body'], '/<head>/i', '/<\/head>/i');
        $alternates = tcHreflang($head);
        $expected = array_map(static fn (string $p): string => $base . $p, $hreflang);
        ksort($expected);
        ksort($alternates);
        T::same($expected, $alternates, $path . ': hreflang ' . ($hreflang === [] ? 'nur ohne Gegenseite leer' : 'de/en/x-default'));
        foreach ($alternates as $lang => $url) {
            T::same(200, tcRequest($base, $url)['status'], $path . ': hreflang ' . $lang . ' antwortet mit 200 (' . $url . ')');
        }
        $meta = tcMeta($head);
        T::check(trim((string) ($meta['description'] ?? '')) !== '', $path . ': Meta-Beschreibung vorhanden');
        if ($description !== '') {
            T::check(str_contains((string) ($meta['description'] ?? ''), $description), $path . ': Beschreibung aus dem Archiv', (string) ($meta['description'] ?? ''));
        }
        T::same($ogLocale, (string) ($meta['og:locale'] ?? ''), $path . ': og:locale');
    }
    foreach (['/tag/sicherheit', '/en/tag/sicherheit'] as $path) {
        T::check(str_contains(tcSection(tcRequest($base, $path)['body'], '/<main\b/i', '/<\/main>/i'), 'Alles zur Sicherheit.'), $path . ': Vorlage zeigt die Tag-Beschreibung');
    }
    $first = tcSection(tcRequest($base, '/kategorie/technik')['body'], '/<head>/i', '/<\/head>/i');
    T::check(tcLinkRel($first, 'next') !== null && tcLinkRel($first, 'prev') === null, 'Kategorie Seite 1: rel=next, kein rel=prev', (string) tcLinkRel($first, 'next'));
    $nextUrl = (string) tcLinkRel($first, 'next');
    if ($nextUrl !== '') {
        $second = tcRequest($base, $nextUrl);
        T::same(200, $second['status'], 'rel=next liefert 200 (' . $nextUrl . ')');
        T::check(tcLinkRel(tcSection($second['body'], '/<head>/i', '/<\/head>/i'), 'prev') !== null, 'Kategorie Seite 2: rel=prev');
    }
    $enTitle = '';
    if (preg_match('#<title>(.*?)</title>#s', tcRequest($base, '/en/blog')['body'], $m) === 1) {
        $enTitle = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    T::check(str_starts_with($enTitle, 'Blog'), '/en/blog: Dokumenttitel über Sprachschlüssel (' . $enTitle . ')');
});

T::run('THEME-12: Legacy-Cookie-Banner mit hidden und in der Seitensprache', static function () use ($base, $pdo): void {
    tcSetOption($pdo, 'core_modules.legal', '0');
    tcSetOption($pdo, 'cookie_consent_enabled', '1');
    try {
        foreach (['/' => ['Wir verwenden Cookies', 'Mehr erfahren', 'Akzeptieren'], '/en/' => ['We use cookies', 'Learn more', 'Accept']] as $path => $texts) {
            $body = tcRequest($base, $path)['body'];
            T::check(preg_match('/<div id="cms-cookie-bar"[^>]*>/', $body, $tag) === 1, $path . ': Legacy-Banner ausgegeben');
            $tagHtml = $tag[0] ?? '';
            T::check(preg_match('/\shidden(\s|>|=)/', $tagHtml) === 1, $path . ': Banner mit hidden ausgeliefert (ohne JavaScript unsichtbar)', $tagHtml);
            T::check(!str_contains($tagHtml, 'display:flex'), $path . ': kein display:flex im style-Attribut', $tagHtml);
            $bar = tcSection($body, '/<div id="cms-cookie-bar"/', '/<script\b/');
            foreach ($texts as $text) {
                T::check(str_contains($bar, $text), $path . ': Text „' . $text . '“');
            }
        }
    } finally {
        $pdo->exec("DELETE FROM cms_settings WHERE option_name IN ('core_modules.legal', 'cookie_consent_enabled')");
    }
});

T::run('THEME-27: Legacy-Anmeldevorlagen in der Seitensprache', static function () use ($base, $pdo): void {
    tcSetOption($pdo, 'cms_loginpage_auth_slug_mode', 'legacy');
    try {
        $germanWords = ['Anmelden', 'Passwort', 'Registrieren', 'Benutzername', 'Zurück', 'vergessen', 'Konto', 'E-Mail-Adresse', 'Nutzungsbedingungen', 'Datenschutzerklärung', 'anzeigen'];
        foreach (['/en/login', '/en/register', '/en/forgot-password'] as $path) {
            $page = tcRequest($base, $path);
            T::same(200, $page['status'], $path . ': Status 200 (Legacy-Vorlage)');
            // HTML-Kommentare der Vorlage sind kein sichtbarer Text.
            $main = (string) preg_replace('/<!--.*?-->/s', '', tcSection($page['body'], '/<main\b/i', '/<\/main>/i'));
            $found = array_values(array_filter($germanWords, static fn (string $word): bool => str_contains($main, $word)));
            T::check($found === [], $path . ': keine deutschen Texte', implode(', ', $found));
        }
        // Nutzungsbedingungen: ohne veröffentlichte Seite /agb kein Link ins 404; mit Seite in der Sprachfassung bzw. der deutschen Seite.
        foreach (['/register', '/en/register'] as $path) {
            $main = tcSection(tcRequest($base, $path)['body'], '/<main\b/i', '/<\/main>/i');
            T::check(!str_contains($main, '/agb'), $path . ': ohne Seite „agb“ kein Link auf /agb');
            T::check(str_contains($main, 'name="terms"'), $path . ': Zustimmung zu den Nutzungsbedingungen weiter abgefragt');
        }
        $pdo->exec("INSERT INTO cms_pages (title, slug, content, status) VALUES ('AGB', 'agb', '<p>Nutzungsbedingungen</p>', 'published')");
        // Direkt geschrieben, also ohne neue Inhaltsversion wie beim Speichern im Admin: Seit cms-default 1.2.0 (PERF-10) liegt die
        // Liste der optionalen Seiten im Cache je CacheManager::siteContentVersion().
        $bumpContentVersion = static function () use ($pdo): void {
            $current = (int) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'site_content_version'")->fetchColumn();
            tcSetOption($pdo, 'site_content_version', (string) max(time(), $current + 1));
        };
        $bumpContentVersion();
        try {
            foreach (['/register', '/en/register'] as $path) {
                $main = tcSection(tcRequest($base, $path)['body'], '/<main\b/i', '/<\/main>/i');
                T::check(str_contains($main, 'href="' . $base . '/agb"'), $path . ': veröffentlichte Seite „agb“ verlinkt (ohne englische Fassung die deutsche Seite)');
            }
            T::same(200, tcRequest($base, '/agb')['status'], '/agb: Status 200');
        } finally {
            $pdo->exec("DELETE FROM cms_pages WHERE slug = 'agb'");
            $bumpContentVersion();
        }
        $de = tcSection(tcRequest($base, '/login')['body'], '/<main\b/i', '/<\/main>/i');
        T::check(str_contains($de, 'Anmelden'), '/login: deutsche Vorlage weiter deutsch');
        T::check(preg_match('/data-label-show="[^"]+"/', $de) === 1, '/login: Passwort-Umschalter mit übersetzbaren data-Attributen');
        $theme = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/themes/cms-default/js/theme.js');
        T::check(!str_contains($theme, "'Passwort anzeigen'") && !str_contains($theme, "'Passwort ausblenden'"), 'theme.js ohne feste deutsche Umschalttexte');
    } finally {
        $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'cms_loginpage_auth_slug_mode'");
    }
});

T::finish();
