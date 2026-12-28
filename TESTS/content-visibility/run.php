<?php
/**
 * Sichtbarkeit geplanter Beiträge außerhalb der Beitragsseiten (Audit 4.3, AP-431-03: QUER-01, QUER-04), dazu seit Audit 4.3.6
 * (AP-436-05) EN-Slugs (CORE-08: Rangfolge in PageManager, Eindeutigkeit über beide Spalten) und der HTTP-Teil `http.php`
 * (private Seiten, Entwurfsvorschau, Cache-Header, ETag, Weiterleitungen, Hub-Domains).
 *
 * Ein geplanter Beitrag ist `published` mit `published_at` in der Zukunft. Geprüft wird gegen MariaDB/MySQL mit den echten
 * CREATE-Texten aus `SchemaManager`, dass die Wissensdatenbank ihn weder in „Verwandte Artikel“ (Relevanzabfrage mit
 * MySQL-Funktionen) noch im Rückfallzweig zeigt; dazu, dass er nach Erreichen des Datums erscheint. Die Merkliste prüft die
 * Suite `member-area` (SQLite-Attrappe).
 *
 * Ohne `CMS_TEST_DB_HOST`, `CMS_TEST_DB_USER` (und `CMS_TEST_DB_PASS`) überspringt sich die Suite (Hinweis, Exit 0).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/content-visibility/run.php [-v]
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

use CMS\Database;
use CMS\PageManager;
use CMS\SchemaManager;
use CMS\Services\Knowledgebase\Repository\EntryRepository;

T::$verbose = in_array('-v', $argv ?? [], true);

if (!MariaDbTestDatabase::configured()) {
    T::info(MariaDbTestDatabase::skipNotice());
    T::finish();
}

/** Frische Datenbank mit Beitragstabellen; liefert die Verbindung. */
function visibilityDatabase(): MariaDbTestDatabase
{
    $db = MariaDbTestDatabase::create();
    $queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
    foreach (['posts', 'post_categories', 'post_tags', 'post_tag_rel'] as $table) {
        $db->getPdo()->exec($queries[$table]);
    }
    (new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);

    return $db;
}

function visibilityPost(Database $db, int $id, string $title, string $publishedAt, string $status = 'published'): void
{
    $db->execute(
        "INSERT INTO cms_posts (id, title, slug, content, excerpt, status, author_id, published_at, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?)",
        [$id, $title, 'beitrag-' . $id, '{"blocks":[{"type":"paragraph","data":{"text":"Firewall Regeln einrichten"}}]}', 'Firewall Regeln', $status, $publishedAt, $publishedAt, $publishedAt]
    );
}

T::run('Audit 4.3 QUER-01: Wissensdatenbank „Verwandte Artikel“ ohne geplante Beiträge', static function (): void {
    $db = visibilityDatabase();
    $repo = (new ReflectionClass(EntryRepository::class))->newInstanceWithoutConstructor();
    $past = date('Y-m-d H:i:s', time() - 86400);
    $future = date('Y-m-d H:i:s', time() + 7 * 86400);
    visibilityPost($db, 1, 'Firewall Regeln im Alltag', $past);
    visibilityPost($db, 2, 'Firewall Regeln unter Sperrfrist', $future);
    visibilityPost($db, 3, 'Firewall Regeln als Entwurf', $past, 'draft');

    $related = $repo->getRelatedPosts(['title' => 'Firewall Regeln', 'keywords' => 'Firewall, Regeln'], 'de', 4);
    T::same([1], array_map(static fn (array $p): int => (int) $p['id'], $related), 'Relevanzabfrage: nur der veröffentlichte Beitrag');

    $fallback = $repo->getRelatedPosts([], 'de', 4);
    T::same([1], array_map(static fn (array $p): int => (int) $p['id'], $fallback), 'Rückfallzweig (ohne Suchbegriffe): kein geplanter Beitrag, obwohl er der neueste ist');

    $db->execute('UPDATE cms_posts SET published_at = ? WHERE id = 2', [date('Y-m-d H:i:s', time() - 60)]);
    $after = array_map(static fn (array $p): int => (int) $p['id'], $repo->getRelatedPosts([], 'de', 4));
    sort($after);
    T::same([1, 2], $after, 'nach Erreichen des Datums: sichtbar');
});

T::run('Audit 4.3.6 CORE-08: getPageBySlug(en) bevorzugt den EN-Slug, unabhängig von der Zeilenreihenfolge', static function (): void {
    foreach (['A zuerst' => [1, 2], 'B zuerst' => [2, 1]] as $label => [$idA, $idB]) {
        $db = MariaDbTestDatabase::create();
        $db->getPdo()->exec(SchemaManager::getSchemaQueries('cms_', 'utf8mb4')['pages']);
        (new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);
        $insert = $db->getPdo()->prepare("INSERT INTO cms_pages (id, slug, slug_en, title, content, status) VALUES (?, ?, ?, ?, 'x', 'published')");
        $insert->execute([$idA, 'about', 'about-en', 'Seite A']);
        $insert->execute([$idB, 'zweite', 'about', 'Seite B']);
        $manager = (new ReflectionClass(PageManager::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(PageManager::class, 'db'))->setValue($manager, $db);
        (new ReflectionProperty(PageManager::class, 'prefix'))->setValue($manager, 'cms_');
        T::same('Seite B', $manager->getPageBySlug('about', 'en')['title'] ?? null, $label . ': /en/about trifft die Seite mit slug_en = about');
        T::same('Seite B', $manager->getPageBySlug('zweite', 'en')['title'] ?? null, $label . ': DE-Slug unter /en weiterhin gefunden');
        T::same('Seite A', $manager->getPageBySlug('about', 'de')['title'] ?? null, $label . ': /about (DE) trifft die Seite mit slug = about');
        $db->dispose();
    }
});

T::run('Audit 4.3.6 CORE-08: Eindeutigkeit des Slugs prüft auch den EN-Slug anderer Seiten und Beiträge', static function (): void {
    $db = MariaDbTestDatabase::create();
    $queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
    $db->getPdo()->exec($queries['pages']);
    $db->getPdo()->exec($queries['posts']);
    $db->getPdo()->exec("INSERT INTO cms_pages (id, slug, slug_en, title, content, status) VALUES (1, 'zweite', 'about', 'B', 'x', 'published')");
    $db->getPdo()->exec("INSERT INTO cms_posts (id, slug, slug_en, title, content, status, author_id) VALUES (1, 'beitrag-b', 'news', 'B', 'x', 'published', 1)");
    foreach ([['PagesModule', 'admin/modules/pages/PagesModule.php', 'about', 'zweite'], ['PostsModule', 'admin/modules/posts/PostsModule.php', 'news', 'beitrag-b']] as [$class, $file, $takenEn, $ownSlug]) {
        require_once ABSPATH . $file;
        $module = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($class, 'db'))->setValue($module, $db);
        (new ReflectionProperty($class, 'prefix'))->setValue($module, 'cms_');
        $taken = new ReflectionMethod($class, 'isSlugTaken');
        $short = (new ReflectionClass($class))->getShortName();
        T::check($taken->invoke($module, $takenEn, 0) === true, $short . ': DE-Slug „' . $takenEn . '“ ist als EN-Slug eines anderen Datensatzes vergeben');
        T::check($taken->invoke($module, $takenEn, 1) === false, $short . ': der eigene EN-Slug zählt nicht');
        T::check($taken->invoke($module, $ownSlug, 0) === true, $short . ': DE-Slug wie bisher geprüft');
        T::check($taken->invoke($module, 'frei', 0) === false, $short . ': freier Slug');
    }
    $db->dispose();
});

T::run('Audit 4.3.6 AIHUB-12: Weiterleitungsziel auf die Hauptdomain ohne doppelten Basispfad (Installation im Unterordner)', static function (): void {
    $target = static fn (string $uri, string $siteUrl, string $sitePath = '/'): string => CMS\Router::requestTargetRelativeToSite($uri, $siteUrl, $sitePath);
    T::same('/admin', $target('/cms/admin', 'https://haupt.example/cms', '/cms'), 'SITE_URL_PATH /cms: /cms/admin → /admin (Location https://haupt.example/cms/admin)');
    T::same('/admin', $target('/cms/admin', 'https://haupt.example/cms'), 'Basispfad nur in SITE_URL: ebenfalls entfernt');
    T::same('/cms-login?redirect=%2Fmember', $target('/cms/cms-login?redirect=%2Fmember', 'https://haupt.example/cms', '/cms'), 'Abfrage bleibt erhalten');
    T::same('/', $target('/cms', 'https://haupt.example/cms', '/cms'), 'nur der Basispfad: /');
    T::same('/cmsfoo/admin', $target('/cmsfoo/admin', 'https://haupt.example/cms', '/cms'), 'nur das Präfix als ganzes Segment');
    T::same('/admin/cms/x', $target('/admin/cms/x', 'https://haupt.example/cms', '/cms'), 'Hub-Domain im Wurzelverzeichnis: Pfad unverändert');
    T::same('/admin?x=1', $target('/admin?x=1', 'https://haupt.example', '/'), 'Installation im Wurzelverzeichnis: unverändert');
    T::same('/', $target('//boese.example/x', 'https://haupt.example', '/'), '//host ergibt /');
    T::same('/', $target("/admin\r\nX: y", 'https://haupt.example', '/'), 'Zeilenumbruch ergibt /');
    $router = (string) file_get_contents(ABSPATH . 'core/Router.php');
    T::same(2, substr_count($router, "header('Location: ' . \$siteUrl . self::requestTargetRelativeToSite("), 'Hub-Domain und www-Alias bilden das Ziel gleich (Quelltext)');
    T::check(!str_contains($router, "\$siteUrl . \$requestUri"), 'kein Anhängen der rohen REQUEST_URI an SITE_URL mehr (Quelltext)');
});

require __DIR__ . '/http.php';

T::finish();
