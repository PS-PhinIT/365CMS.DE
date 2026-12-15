<?php
/**
 * Sichtbarkeit geplanter Beiträge außerhalb der Beitragsseiten (Audit 4.3, AP-431-03: QUER-01, QUER-04).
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

T::finish();
