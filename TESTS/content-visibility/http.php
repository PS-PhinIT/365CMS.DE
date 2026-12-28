<?php
/**
 * HTTP-Teil der Suite `content-visibility` (Audit 4.3.6, AP-436-05): frische Testinstallation über den eingebauten PHP-Server
 * (Router der Suite `core-performance`), echte Anmeldung als Administrator und Mitglied. Geprüft werden Status und Header:
 *
 *  - CORE-02: private Seite anonym 302 auf den Login, angemeldet 200; Entwurfsseite als Admin 200 mit noindex, sonst 404,
 *    bei der Standard-Permalinkstruktur /blog/%postname%;
 *  - CORE-03: Slug a → b → a über RedirectService::createAutomaticRedirect(): /blog/a liefert 200, keine Schleife;
 *  - CORE-05: 404, 429 der Suche und der Login-Redirect privater Inhalte mit „no-store“ statt öffentlichem max-age;
 *  - CORE-08: /en/<slug> und /en/blog/<slug> bevorzugen den EN-Slug vor dem DE-Slug eines anderen Inhalts;
 *  - CORE-10: Datenbankfehler bei der Seitenabfrage ergibt 503 mit Retry-After statt 404;
 *  - PERF-06: Beitrag, Startseite, /blog, Kategorie- und Schlagwortarchiv mit ETag/Last-Modified und 304, unbekannte Archive
 *    auch bei „If-None-Match: *“ 404; 100 Aufrufe ohne UPDATE je Aufruf;
 *  - PERF-11: öffentliche Antworten ohne „Pragma: no-cache“, Admin weiter mit;
 *  - AIHUB-12: Login, Admin und Mitgliederbereich unter einer Hub-Domain per 301 auf die Hauptdomain.
 *
 * Eingebunden von run.php (nur mit Datenbank). Die Installation und den Aufruf des RedirectService übernimmt site-helper.php
 * in eigenen Prozessen (eigenes ABSPATH).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';

if (!extension_loaded('curl')) {
    T::info('HTTP-Teil übersprungen: curl fehlt');

    return;
}

$cvDbName = TestDatabasePrefix::resolve('cvis_') . getmypid() . '_' . bin2hex(random_bytes(3));
$cvSiteDir = sys_get_temp_dir() . '/cms-content-visibility-' . $cvDbName;
$cvServer = null;
register_shutdown_function(static function () use (&$cvServer, $cvDbName, $cvSiteDir): void {
    if (is_resource($cvServer)) {
        proc_terminate($cvServer);
        proc_close($cvServer);
    }
    try {
        cvAdminPdo()->exec('DROP DATABASE IF EXISTS `' . $cvDbName . '`');
    } catch (\Throwable) {
    }
    cvRemoveTree($cvSiteDir);
});

cvBuildSite($cvSiteDir);
cvAdminPdo()->exec('CREATE DATABASE `' . $cvDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/site-helper.php') . ' install ' . escapeshellarg($cvSiteDir) . ' ' . escapeshellarg($cvDbName) . ' 2>&1', $cvOut, $cvCode);
if ($cvCode !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)', implode("\n", $cvOut));

    return;
}
$cvPdo = cvSitePdo($cvDbName);
cvSeed($cvPdo);
[$cvServer, $cvBase] = cvStartServer($cvSiteDir);
$cvJars = [
    'admin' => cvLogin($cvBase, 'admin', 'Admin-Sicht-2026!x'),
    'member' => cvLogin($cvBase, 'mitglied', 'Mitglied-Sicht-2026!x'),
];

T::run('Anmeldung für Administrator und Mitglied (HTTP-Teil)', static function () use (&$cvJars): void {
    T::check($cvJars['admin'] !== null, 'Administrator angemeldet');
    T::check($cvJars['member'] !== null, 'Mitglied angemeldet');
});

T::run('CORE-02: private Seite und Entwurfsvorschau bei Standard-Permalinkstruktur /blog/%postname%', static function () use ($cvBase, &$cvJars): void {
    $anon = cvRequest($cvBase, '/privat');
    T::same(302, $anon['status'], 'private Seite anonym: 302');
    T::check(str_starts_with(cvHeader($anon, 'location'), '/cms-login?redirect=%2Fprivat'), 'Weiterleitung auf den Login mit Rücksprung', cvHeader($anon, 'location'));
    T::check(str_contains(cvHeader($anon, 'cache-control'), 'no-store'), 'Login-Redirect nicht cachebar (CORE-05)', cvHeader($anon, 'cache-control'));

    foreach (['member' => 'Mitglied', 'admin' => 'Administrator'] as $account => $label) {
        $page = cvRequest($cvBase, '/privat', $cvJars[$account]);
        T::same(200, $page['status'], 'private Seite als ' . $label . ': 200');
        T::check(str_contains($page['body'], 'Mitgliederinhalt Geheim'), 'private Seite als ' . $label . ': Inhalt sichtbar');
    }

    $draft = cvRequest($cvBase, '/entwurfseite', $cvJars['admin']);
    T::same(200, $draft['status'], 'Entwurfsseite als Administrator: 200');
    T::check(str_contains($draft['body'], 'Entwurfsinhalt Vorschau'), 'Entwurfsseite als Administrator: Inhalt sichtbar');
    T::check(str_contains(cvHeader($draft, 'x-robots-tag'), 'noindex'), 'Entwurfsvorschau mit noindex', cvHeader($draft, 'x-robots-tag'));
    T::check(str_contains(cvHeader($draft, 'cache-control'), 'no-store'), 'Entwurfsvorschau nicht cachebar', cvHeader($draft, 'cache-control'));
    T::same(404, cvRequest($cvBase, '/entwurfseite')['status'], 'Entwurfsseite anonym: 404 (kein Hinweis auf den Slug)');
    T::same(404, cvRequest($cvBase, '/entwurfseite', $cvJars['member'])['status'], 'Entwurfsseite als Mitglied ohne Recht: 404');
    T::same(404, cvRequest($cvBase, '/papierkorbseite', $cvJars['admin'])['status'], 'Seite im Papierkorb auch als Administrator: 404');

    $post = cvRequest($cvBase, '/blog/privat-post');
    T::same(302, $post['status'], 'privater Beitrag anonym: 302 (unverändert)');
    T::check(str_contains(cvHeader($post, 'cache-control'), 'no-store'), 'Login-Redirect des privaten Beitrags nicht cachebar (CORE-05)', cvHeader($post, 'cache-control'));
});

T::run('CORE-05/PERF-11: Cache-Header öffentlicher Antworten, Fehler und Weiterleitungen', static function () use ($cvBase, &$cvJars): void {
    $public = cvRequest($cvBase, '/oeffentlich');
    T::same(200, $public['status'], 'öffentliche Seite: 200');
    T::check(str_contains(cvHeader($public, 'cache-control'), 'public, max-age='), 'öffentliche Seite: public mit max-age', cvHeader($public, 'cache-control'));
    foreach (['/oeffentlich', '/', '/blog', '/blog/beitrag-etag'] as $path) {
        $response = cvRequest($cvBase, $path);
        T::same('', cvHeader($response, 'pragma'), 'PERF-11: ' . $path . ' ohne Pragma neben Cache-Control: public');
    }
    $admin = cvRequest($cvBase, '/admin', $cvJars['admin']);
    T::same(200, $admin['status'], 'Admin-Übersicht: 200');
    T::same('no-cache', cvHeader($admin, 'pragma'), 'PERF-11: Admin weiterhin mit Pragma: no-cache');

    $missing = cvRequest($cvBase, '/gibt-es-nicht-12345');
    T::same(404, $missing['status'], '404 für unbekannte Adresse');
    T::check(str_contains(cvHeader($missing, 'cache-control'), 'no-store') && !str_contains(cvHeader($missing, 'cache-control'), 'public'), '404 mit no-store statt öffentlichem max-age', cvHeader($missing, 'cache-control'));
    T::check(!str_contains(cvHeader($missing, 'surrogate-control'), 'max-age'), '404 ohne Surrogate-Control max-age', cvHeader($missing, 'surrogate-control'));

    $last = null;
    for ($i = 0; $i < 32; $i++) {
        $last = cvRequest($cvBase, '/search?q=Firewall');
        if ($last['status'] === 429) {
            break;
        }
    }
    T::same(429, $last['status'] ?? 0, 'Suche nach 30 Anfragen je Minute: 429');
    T::check(str_contains(cvHeader($last, 'cache-control'), 'no-store') && !str_contains(cvHeader($last, 'cache-control'), 'public'), '429 der Suche mit no-store (vorgeschaltete Caches sperren die Such-URL nicht für alle)', cvHeader($last, 'cache-control'));
    T::check(cvHeader($last, 'retry-after') !== '', '429 mit Retry-After');
});

T::run('PERF-06: ETag/Last-Modified und 304 für Beitrag, Startseite, /blog, Kategorie- und Schlagwortarchiv', static function () use ($cvBase, $cvPdo): void {
    foreach (['/blog/beitrag-etag', '/', '/blog', '/category/etag-kategorie', '/tag/etag-schlagwort'] as $path) {
        $first = cvRequest($cvBase, $path);
        T::same(200, $first['status'], $path . ': 200');
        $etag = cvHeader($first, 'etag');
        $lastModified = cvHeader($first, 'last-modified');
        T::check($etag !== '' && $lastModified !== '', $path . ': ETag und Last-Modified gesetzt', $etag . ' | ' . $lastModified);
        if ($etag === '') {
            continue;
        }
        $again = cvRequest($cvBase, $path, null, ['If-None-Match: ' . $etag]);
        T::same(304, $again['status'], $path . ': If-None-Match mit erhaltenem ETag ergibt 304');
        T::same('', $again['body'], $path . ': 304 ohne Inhalt');
        T::same(304, cvRequest($cvBase, $path, null, ['If-Modified-Since: ' . $lastModified])['status'], $path . ': If-Modified-Since ergibt 304');
    }

    // Bedingte Anfragen erst, wenn die Antwort 200 wäre: unbekannte Archive und Seiten bleiben 404, Filter-URLs leiten weiter.
    foreach (['/category/gibtsnicht', '/tag/gibtsnicht', '/category/etag-kategorie?page=99', '/tag/etag-schlagwort?page=99', '/blog?page=99', '/blog?p=99', '/blog?category=gibtsnicht'] as $path) {
        foreach (['If-None-Match: *', 'If-Modified-Since: ' . gmdate('D, d M Y H:i:s', time() + 86400) . ' GMT'] as $condition) {
            $missing = cvRequest($cvBase, $path, null, [$condition]);
            T::same(404, $missing['status'], $path . ' mit „' . strtok($condition, ':') . '“: 404 statt 304');
            T::same('', cvHeader($missing, 'etag'), $path . ': 404 ohne ETag');
        }
    }
    $filter = cvRequest($cvBase, '/blog?category=etag-kategorie', null, ['If-None-Match: *']);
    T::same(301, $filter['status'], '/blog?category=<vorhanden> mit „If-None-Match: *“: 301 auf das Archiv statt 304');
    $archive = cvRequest($cvBase, '/category/etag-kategorie');
    T::same(304, cvRequest($cvBase, '/category/etag-kategorie', null, ['If-None-Match: *'])['status'], 'vorhandenes Archiv mit „If-None-Match: *“: 304');
    T::check(cvHeader($archive, 'etag') !== '' && cvHeader($archive, 'etag') !== cvHeader(cvRequest($cvBase, '/category/etag-kategorie?q=Firewall'), 'etag'), 'Abfrage gehört zum Schlüssel: /category/… und /category/…?q=… mit verschiedenen ETags');
    T::check(cvHeader(cvRequest($cvBase, '/blog'), 'etag') !== cvHeader(cvRequest($cvBase, '/blog?p=2'), 'etag'), '/blog und /blog?p=2 mit verschiedenen ETags');

    $first = cvRequest($cvBase, '/blog/beitrag-etag');
    $cvPdo->exec("UPDATE cms_posts SET content = '{\"blocks\":[{\"type\":\"paragraph\",\"data\":{\"text\":\"Neu\"}}]}', updated_at = DATE_ADD(NOW(), INTERVAL 5 SECOND) WHERE slug = 'beitrag-etag'");
    $changed = cvRequest($cvBase, '/blog/beitrag-etag', null, ['If-None-Match: ' . cvHeader($first, 'etag')]);
    T::same(200, $changed['status'], 'geänderter Beitrag: altes ETag ergibt 200');
    T::check(cvHeader($changed, 'etag') !== cvHeader($first, 'etag'), 'geänderter Beitrag: neues ETag');

    $private = cvRequest($cvBase, '/privat');
    T::same('', cvHeader($private, 'etag'), 'Login-Redirect ohne ETag');

    // Rückmeldung des Kommentarformulars steht einmalig in der Sitzung: kein 304, nicht öffentlich cachebar.
    $postId = (int) $cvPdo->query("SELECT id FROM cms_posts WHERE slug = 'beitrag-etag'")->fetchColumn();
    $jar = (string) tempnam(sys_get_temp_dir(), 'cms-cvis-jar');
    $fresh = cvRequest($cvBase, '/blog/beitrag-etag', $jar);
    $comment = cvRequest($cvBase, '/comments/post', $jar, [], null, null, ['post_id' => (string) $postId, 'csrf_token' => 'ungueltig', 'author' => 'Gast', 'email' => 'gast@example.test', 'comment' => 'Hallo']);
    T::same(302, $comment['status'], 'Kommentar mit ungültigem Token: 302 zurück zum Beitrag');
    $flash = cvRequest($cvBase, '/blog/beitrag-etag', $jar, ['If-None-Match: ' . cvHeader($fresh, 'etag')]);
    T::same(200, $flash['status'], 'Beitrag mit Formular-Rückmeldung: 200 statt 304');
    T::check(str_contains($flash['body'], 'Sicherheitsüberprüfung fehlgeschlagen'), 'Rückmeldung wird angezeigt');
    T::check(str_contains(cvHeader($flash, 'cache-control'), 'private') && cvHeader($flash, 'etag') === '', 'Antwort mit Rückmeldung privat und ohne ETag', cvHeader($flash, 'cache-control'));
    T::same(304, cvRequest($cvBase, '/blog/beitrag-etag', $jar, ['If-None-Match: ' . cvHeader($fresh, 'etag')])['status'], 'danach (Rückmeldung verbraucht) wieder 304');
    @unlink($jar);
});

T::run('PERF-06: Aufrufzähler gepuffert, 100 Aufrufe ohne UPDATE je Aufruf', static function () use ($cvBase, $cvPdo, $cvSiteDir): void {
    $statements = 0;
    for ($i = 0; $i < 100; $i++) {
        $response = cvRequest($cvBase, '/blog/beitrag-zaehler', null, [], 'z' . $i, $cvSiteDir);
        if ($response['status'] !== 200) {
            T::check(false, 'Aufruf ' . $i . ': 200', (string) $response['status']);

            return;
        }
        $statements += count(array_filter($response['log'], static fn (string $sql): bool => preg_match('/^\s*UPDATE\s+cms_posts\s+SET\s+views/i', $sql) === 1));
    }
    T::check($statements <= 1, '100 Aufrufe: höchstens ein Sammel-UPDATE der Aufrufe (' . $statements . ')');

    // Frist abgelaufen: der nächste Aufruf schreibt alle vorgemerkten Aufrufe mit einer Anweisung.
    touch($cvSiteDir . '/cache/post-views.flushed', time() - 3600);
    $flush = cvRequest($cvBase, '/blog/beitrag-zaehler', null, [], 'zflush', $cvSiteDir);
    $updates = array_values(array_filter($flush['log'], static fn (string $sql): bool => preg_match('/^\s*UPDATE\s+cms_posts\s+SET\s+views/i', $sql) === 1));
    T::same(1, count($updates), 'nach Ablauf der Frist: eine Sammelanweisung');
    T::same(101, (int) $cvPdo->query("SELECT views FROM cms_posts WHERE slug = 'beitrag-zaehler'")->fetchColumn(), 'alle 101 Aufrufe gezählt');
    T::same('2020-01-02 03:04:05', (string) $cvPdo->query("SELECT updated_at FROM cms_posts WHERE slug = 'beitrag-zaehler'")->fetchColumn(), 'updated_at bleibt beim Zählen unverändert');
});

T::run('CORE-08: EN-Slug einer Seite hat Vorrang vor dem DE-Slug einer anderen', static function () use ($cvBase): void {
    $en = cvRequest($cvBase, '/en/about');
    T::same(200, $en['status'], '/en/about: 200 (Seite mit slug_en = about), keine Weiterleitung auf die andere Seite');
    T::check(str_contains($en['body'], 'About B Englisch'), '/en/about zeigt die Seite mit slug_en = about');
    $second = cvRequest($cvBase, '/en/zweite');
    T::same(301, $second['status'], '/en/zweite: 301 auf den EN-Slug');
    T::same('/en/about', cvHeader($second, 'location'), '/en/zweite → /en/about (und nicht weiter)');
    $first = cvRequest($cvBase, '/en/about-en');
    T::same(200, $first['status'], '/en/about-en: 200 (EN-Fassung der Seite mit DE-Slug about)');
});

T::run('CORE-08: EN-Slug eines Beitrags hat Vorrang vor dem DE-Slug eines anderen (unabhängig von der ID-Reihenfolge)', static function () use ($cvBase): void {
    $en = cvRequest($cvBase, '/en/blog/news');
    T::same(200, $en['status'], '/en/blog/news: 200 (Beitrag B mit slug_en = news), keine Weiterleitung auf Beitrag A');
    T::check(str_contains($en['body'], 'Post B English') && !str_contains($en['body'], 'Beitrag A Deutsch'), '/en/blog/news zeigt Beitrag B');
    $second = cvRequest($cvBase, '/en/blog/zweiter');
    T::same(301, $second['status'], '/en/blog/zweiter: 301 auf den EN-Slug');
    T::same('/en/blog/news', cvHeader($second, 'location'), '/en/blog/zweiter → /en/blog/news');
    $fallback = cvRequest($cvBase, '/blog/news');
    T::same(301, $fallback['status'], '/blog/news (A auf Deutsch nicht verfügbar): 301 auf die EN-Fassung');
    T::same('/en/blog/news', cvHeader($fallback, 'location'), 'DE→EN-Rückfall wählt den Beitrag mit slug_en = news (B), nicht A');
    T::same(200, cvRequest($cvBase, '/en/blog/news-a-en')['status'], '/en/blog/news-a-en: 200 (Beitrag A)');
});

T::run('CORE-03: Slug a → b → a ohne Weiterleitungsschleife', static function () use ($cvBase, $cvPdo, $cvSiteDir): void {
    T::same(0, cvHelper($cvSiteDir, ['redirect', '/blog/beitrag-2', '/blog/beitrag-2-neu']), 'Regel a → b angelegt');
    $cvPdo->exec("UPDATE cms_posts SET slug = 'beitrag-2-neu' WHERE slug = 'beitrag-2'");
    T::same(301, cvRequest($cvBase, '/blog/beitrag-2')['status'], 'nach a → b: /blog/beitrag-2 leitet um');
    T::same(0, cvHelper($cvSiteDir, ['redirect', '/blog/beitrag-2-neu', '/blog/beitrag-2']), 'Regel b → a angelegt');
    $cvPdo->exec("UPDATE cms_posts SET slug = 'beitrag-2' WHERE slug = 'beitrag-2-neu'");

    $back = cvRequest($cvBase, '/blog/beitrag-2');
    T::same(200, $back['status'], 'nach b → a: /blog/beitrag-2 liefert den Beitrag (200)');
    $old = cvRequest($cvBase, '/blog/beitrag-2-neu');
    T::same(301, $old['status'], '/blog/beitrag-2-neu leitet um');
    T::same('/blog/beitrag-2', cvHeader($old, 'location'), '… direkt auf /blog/beitrag-2');
    T::same(0, (int) $cvPdo->query("SELECT COUNT(*) FROM cms_redirect_rules WHERE source_path = '/blog/beitrag-2' AND is_active = 1")->fetchColumn(), 'keine aktive Regel mit Quelle /blog/beitrag-2');
});

T::run('AIHUB-12: Login, Admin und Mitgliederbereich unter einer Hub-Domain auf der Hauptdomain', static function () use ($cvBase): void {
    $hub = ['Host: hub.example.test'];
    foreach (['/admin' => '/admin', '/admin/posts' => '/admin/posts', '/cms-login?redirect=%2Fmember' => '/cms-login?redirect=%2Fmember', '/member' => '/member', '/member/profile' => '/member/profile', '/dashboard' => '/dashboard', '/en/cms-login' => '/en/cms-login'] as $path => $target) {
        $response = cvRequest($cvBase, $path, null, $hub);
        T::same(301, $response['status'], 'Hub-Domain ' . $path . ': 301');
        T::same('http://127.0.0.1' . $target, cvHeader($response, 'location'), 'Hub-Domain ' . $path . ': auf die Hauptdomain');
    }
    $post = cvRequest($cvBase, '/cms-login', null, $hub, null, null, ['username' => 'x', 'password' => 'y']);
    T::same(308, $post['status'], 'Hub-Domain POST /cms-login: 308 (Methode bleibt)');
    $home = cvRequest($cvBase, '/', null, $hub);
    T::same(302, $home['status'], 'Hub-Domain /: Weiterleitung auf die Hub-Site wie bisher');
    T::same('/mein-hub', cvHeader($home, 'location'), 'Hub-Domain /: Ziel /mein-hub');
    T::same(200, cvRequest($cvBase, '/oeffentlich', null, $hub)['status'], 'übrige Pfade der Hub-Domain wie bisher (200)');
    T::same(200, cvRequest($cvBase, '/cms-login')['status'], 'Hauptdomain: Login unverändert (200)');
});

T::run('CORE-10: Datenbankfehler bei der Seitenabfrage ergibt 503 statt 404', static function () use ($cvBase, $cvPdo): void {
    T::same(200, cvRequest($cvBase, '/oeffentlich')['status'], 'vorher: 200');
    $cvPdo->exec('RENAME TABLE cms_pages TO cms_pages_weg');
    try {
        $response = cvRequest($cvBase, '/oeffentlich');
    } finally {
        $cvPdo->exec('RENAME TABLE cms_pages_weg TO cms_pages');
    }
    T::same(503, $response['status'], 'Tabelle cms_pages fehlt: 503');
    T::check(cvHeader($response, 'retry-after') !== '', '503 mit Retry-After');
    T::check(str_contains(cvHeader($response, 'cache-control'), 'no-store'), '503 nicht cachebar', cvHeader($response, 'cache-control'));
    T::same(200, cvRequest($cvBase, '/oeffentlich')['status'], 'nachher wieder 200');
    T::same(404, cvRequest($cvBase, '/gibt-es-wirklich-nicht')['status'], 'unbekannte Adresse bleibt 404');
});

// ── Hilfsfunktionen ─────────────────────────────────────────────────────────────────────────────────────────────

function cvAdminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function cvSitePdo(string $dbName): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/** Testinstallation wie in `core-performance`: Code per symbolischer Verknüpfung, eigene Ordner für Cache, Logs, Uploads, Konfiguration. */
function cvBuildSite(string $siteDir): void
{
    $source = dirname(__DIR__, 2) . '/CMS';
    cvRemoveTree($siteDir);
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

function cvSeed(\PDO $pdo): void
{
    $hash = password_hash('Mitglied-Sicht-2026!x', PASSWORD_BCRYPT, ['cost' => 4]);
    $pdo->prepare("INSERT INTO cms_users (id, username, email, password, display_name, role, status, created_at) VALUES (50, 'mitglied', 'mitglied@example.test', ?, 'Mitglied', 'member', 'active', NOW())")->execute([$hash]);

    $content = static fn (string $text): string => json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => $text]]]], JSON_UNESCAPED_UNICODE);
    $page = $pdo->prepare('INSERT INTO cms_pages (id, slug, slug_en, title, title_en, content, content_en, status, author_id, created_at, updated_at, published_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(), NOW(), ?)');
    $yesterday = date('Y-m-d H:i:s', time() - 86400);
    $page->execute([101, 'about', 'about-en', 'Über uns A', 'About A Englisch', $content('Seite A'), $content('Page A'), 'published', $yesterday]);
    $page->execute([102, 'zweite', 'about', 'Zweite Seite B', 'About B Englisch', $content('Seite B'), $content('Page B'), 'published', $yesterday]);
    $page->execute([103, 'privat', null, 'Private Seite', null, $content('Mitgliederinhalt Geheim'), null, 'private', $yesterday]);
    $page->execute([104, 'entwurfseite', null, 'Entwurfsseite', null, $content('Entwurfsinhalt Vorschau'), null, 'draft', null]);
    $page->execute([105, 'oeffentlich', null, 'Öffentliche Seite', null, $content('Öffentlicher Inhalt'), null, 'published', $yesterday]);
    $page->execute([106, 'papierkorbseite', null, 'Papierkorbseite', null, $content('Gelöscht'), null, 'trash', null]);

    $post = $pdo->prepare('INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, published_at, created_at, updated_at, views)
        VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, 0)');
    $old = '2020-01-02 03:04:05';
    foreach ([['Beitrag ETag', 'beitrag-etag', 'published'], ['Beitrag Zähler', 'beitrag-zaehler', 'published'], ['Beitrag Zwei', 'beitrag-2', 'published'], ['Privater Beitrag', 'privat-post', 'private']] as [$title, $slug, $status]) {
        $post->execute([$title, $slug, $content('Firewall Regeln ' . $title), 'Auszug ' . $title, $status, $yesterday, $old, $old]);
    }

    // PERF-06: Kategorie- und Schlagwortarchiv mit dem Beitrag „beitrag-etag“.
    $pdo->exec("INSERT INTO cms_post_categories (id, name, slug) VALUES (70, 'ETag Kategorie', 'etag-kategorie')");
    $pdo->exec("INSERT INTO cms_post_tags (id, name, slug) VALUES (70, 'ETag Schlagwort', 'etag-schlagwort')");
    $pdo->exec("UPDATE cms_posts SET category_id = 70 WHERE slug = 'beitrag-etag'");
    $pdo->exec("INSERT INTO cms_post_tag_rel (post_id, tag_id) SELECT id, 70 FROM cms_posts WHERE slug = 'beitrag-etag'");

    // CORE-08 (Beiträge): A hat den DE-Slug „news“ (nur EN-Slug, kein EN-Inhalt: auf Deutsch nicht verfügbar) und die kleinere ID,
    // B den EN-Slug „news“. Ohne Rangfolge träfe /en/blog/news bzw. der DE→EN-Rückfall von /blog/news den Beitrag A.
    $enPost = $pdo->prepare('INSERT INTO cms_posts (title, title_en, slug, slug_en, content, content_en, excerpt, status, author_id, published_at, created_at, updated_at, views)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, 0)');
    $enPost->execute(['News A', null, 'news', 'news-a-en', $content('Beitrag A Deutsch'), null, 'Auszug A', 'published', $yesterday, $old, $old]);
    $enPost->execute(['Zweiter Beitrag B', 'News B Englisch', 'zweiter', 'news', $content('Beitrag B Deutsch'), $content('Post B English'), 'Auszug B', 'published', $yesterday, $old, $old]);

    $settings = json_encode(['content_mode' => 'hub', 'hub_slug' => 'mein-hub', 'hub_domains' => ['hub.example.test']]);
    $pdo->prepare("INSERT INTO cms_site_tables (table_name, table_slug, description, columns_json, rows_json, settings_json) VALUES ('Mein Hub', 'mein-hub', '', '[]', '[]', ?)")->execute([$settings]);
}

/** @return array{0: resource, 1: string} */
function cvStartServer(string $siteDir): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    fclose($probe);
    $env = array_merge(getenv(), ['CMS_PERF_SITE' => $siteDir, 'CMS_PERF_STATS' => $siteDir . '/perf-stats']);
    unset($env['PHP_CLI_SERVER_WORKERS']);
    $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $siteDir, dirname(__DIR__) . '/core-performance/router.php'];
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $siteDir . '/logs/server.log', 'a'], 2 => ['file', $siteDir . '/logs/server.log', 'a']], $pipes, $siteDir, $env);
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(50000);
    }

    return [$process, 'http://127.0.0.1:' . $port];
}

/**
 * @param list<string> $headers
 * @param array<string, string> $post
 * @return array{status: int, headers: array<string, list<string>>, body: string, log: list<string>}
 */
function cvRequest(string $base, string $path, ?string $jar = null, array $headers = [], ?string $perfId = null, ?string $siteDir = null, array $post = []): array
{
    $received = [];
    $ch = curl_init($base . $path);
    $headers[] = 'User-Agent: Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0';
    if ($perfId !== null) {
        $headers[] = 'X-Perf-Id: ' . $perfId;
        @unlink($siteDir . '/perf-stats/' . $perfId . '.json');
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$received): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $received[strtolower(trim($name))][] = trim($value);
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
    $log = [];
    if ($perfId !== null) {
        $file = $siteDir . '/perf-stats/' . $perfId . '.json';
        for ($i = 0; $i < 50 && !is_file($file); $i++) {
            usleep(20000);
        }
        $log = (array) ((json_decode((string) @file_get_contents($file), true) ?: [])['log'] ?? []);
    }

    return ['status' => $status, 'headers' => $received, 'body' => $body, 'log' => $log];
}

/** Letzter Wert eines Antwort-Headers ('' = fehlt). */
function cvHeader(?array $response, string $name): string
{
    $values = $response['headers'][strtolower($name)] ?? [];

    return $values === [] ? '' : (string) end($values);
}

function cvLogin(string $base, string $user, string $password): ?string
{
    $jar = (string) tempnam(sys_get_temp_dir(), 'cms-cvis-jar');
    $form = cvRequest($base, '/cms-login', $jar);
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m) !== 1) {
        return null;
    }
    $result = cvRequest($base, '/cms-login', $jar, [], null, null, ['csrf_token' => $m[1], 'redirect' => '/member', 'username' => $user, 'password' => $password]);

    return $result['status'] === 302 && !str_contains((string) file_get_contents($jar), 'login_error') ? $jar : null;
}

/** @param list<string> $args */
function cvHelper(string $siteDir, array $args): int
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/site-helper.php') . ' ' . escapeshellarg($args[0]) . ' ' . escapeshellarg($siteDir);
    foreach (array_slice($args, 1) as $arg) {
        $command .= ' ' . escapeshellarg($arg);
    }
    exec($command . ' 2>&1', $out, $code);
    if ($code !== 0) {
        T::info('site-helper: ' . implode(' | ', $out));
    }

    return $code;
}

function cvRemoveTree(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        } else {
            cvRemoveTree($path);
        }
    }
    @rmdir($dir);
}
