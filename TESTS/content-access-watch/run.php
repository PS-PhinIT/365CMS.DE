<?php
/**
 * Wächter für Plugins und Themes, die Inhalte ohne Zugriffsregeln lesen (Release 4.6.1; T461-89): Erkennung, geprüfte Zeilen, Übersicht
 * unter den Zugriffsregeln, kein Aufwand ohne Regel.
 *
 * Aufruf: php TESTS/content-access-watch/run.php [-v]   (Seitenteil braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

$repo = dirname(__DIR__, 2);
define('ABSPATH', $repo . '/CMS/');
spl_autoload_register(static function (string $class) use ($repo): void {
    $file = $repo . '/CMS/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'CMS\\') && is_file($file)) {
        require_once $file;
    }
});

use CMS\Services\Access\ContentColumnWatch;

T::run('Erkennt gelesenen Text in einer Abfrage', static function (): void {
    $read = static function (string $sql): string {
        $found = (new ReflectionMethod(ContentColumnWatch::class, 'read'))->invoke(null, $sql, 'cms_');

        return implode(',', $found['columns']) . '|' . implode(',', $found['types']) . '|' . ($found['search'] ? 'Suche' : '');
    };
    foreach ([
        'SELECT * FROM cms_posts' => '*|post|',
        'SELECT p.* FROM cms_posts p' => '*|post|',
        'SELECT DISTINCT p.*, u.username FROM `cms_posts` AS `p` JOIN cms_users u ON u.id = p.author_id' => '*|post|',
        'SELECT u.*, p.title FROM cms_posts p JOIN cms_users u ON u.id = p.author_id' => '||',
        'SELECT *, (SELECT COUNT(*) FROM cms_comments c WHERE c.post_id = p.id) AS n FROM cms_posts p' => '*|post|',
        'SELECT COUNT(*) FROM cms_posts' => '||',
        'SELECT id, title, slug FROM cms_posts WHERE status = ?' => '||',
        "SELECT title FROM cms_pages WHERE content <> '' AND content IS NOT NULL" => '||',
        "SELECT `Content` FROM cms_pages" => 'content|page|',
        'SELECT COALESCE(p.content, ?) AS t FROM cms_pages p' => 'content|page|',
        'SELECT content_en FROM cms_content_entries' => 'content_en|entry|',
        'SELECT custom_fields_json FROM cms_content_entries' => 'custom_fields_json|entry|',
        "SELECT t.content FROM cms_content_translations t WHERE t.locale = 'en'" => 'content||',
        'SELECT x.* FROM (SELECT id, content FROM cms_posts) x' => 'content|post|',
        'SELECT x.* FROM (SELECT id FROM cms_posts) x' => '||',
        'SELECT id FROM cms_users UNION ALL SELECT content FROM cms_posts' => 'content|post|',
        'SELECT c.content FROM cms_comments c JOIN cms_posts p ON p.id = c.post_id' => '||',
        'SELECT title AS content FROM cms_posts' => '||',
        "SELECT id FROM cms_posts WHERE title = 'content *'" => '||',
        'SELECT id FROM cms_posts p WHERE p.content LIKE ?' => '||Suche',
        'SELECT id FROM cms_posts WHERE title LIKE ? OR (MATCH(title, content) AGAINST (?))' => '||Suche',
        'SELECT id FROM cms_posts p WHERE /*access*/(1 = 1) AND p.content LIKE ?' => '||',
        'UPDATE cms_posts SET content = ? WHERE id = ?' => '||',
        'INSERT INTO cms_x SELECT content FROM cms_posts' => 'content|post|',
        'SELECT p.content_type_id FROM cms_content_entries p' => '||',
    ] as $sql => $expected) {
        T::same($expected, $read($sql), $sql);
    }
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('accesswatch');
date_default_timezone_set(trim($site->runPhp('CMS\Bootstrap::instance(); echo date_default_timezone_get();')));
// Eigene Kopien: `plugins` und `themes` sind in der Installation Verknüpfungen ins Projekt.
$copy = static function (string $from, string $to) use (&$copy): void {
    mkdir($to, 0755, true);
    foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $entry) {
        is_dir($from . '/' . $entry) ? $copy($from . '/' . $entry, $to . '/' . $entry) : copy($from . '/' . $entry, $to . '/' . $entry);
    }
};
foreach (['plugins', 'themes'] as $dir) {
    if (!is_link($site->dir . '/' . $dir) || !unlink($site->dir . '/' . $dir)) {
        T::check(false, 'Ordner vorbereitet');
        T::finish();
    }
}
mkdir($site->dir . '/plugins/probe', 0755, true);
$copy($repo . '/CMS/themes/cms-default', $site->dir . '/themes/cms-default');
$plugin = $site->dir . '/plugins/probe/probe.php';
file_put_contents($plugin, <<<'PHP'
<?php
/**
 * Plugin Name: Probe
 * Version: 1.0.0
 */
use CMS\Database;

function probe_geprueft(): array
{
    $db = Database::instance();

    return cms_content_access_rows($db->get_results("SELECT p.* FROM {$db->getPrefix()}posts p"), 'post');
}

function probe_statement(bool $check): void
{
    $db = Database::instance();
    $statement = $db->prepare("SELECT content FROM {$db->getPrefix()}posts"); // Stelle D
    $statement->execute();
    $rows = $statement->fetchAll(PDO::FETCH_OBJ);
    $check && cms_content_access_rows($rows, 'post');
}

\CMS\Hooks::addAction('cms_init', static function (): void {
    $mode = (string) ($_GET['probe'] ?? '');
    $db = Database::instance();
    $p = $db->getPrefix();
    if ($mode === 'lesen') {
        $db->get_results("SELECT p.* FROM {$p}posts p"); // Stelle A
        Database::fetchOne("SELECT content FROM {$p}pages"); // Stelle B
        $db->get_col("SELECT id FROM {$p}posts WHERE content LIKE ?", ['%x%']); // Stelle C
        probe_statement(false);
        $db->getPdo()->query("SELECT * FROM {$p}posts")->fetchAll();
    }
    if ($mode === 'kern') {
        CMS\PageManager::instance()->storedPageBySlug('seite'); // Stelle F
        $post = CMS\Services\ContentLocalizationService::getInstance()->localizePost(['id' => (int) $db->get_var("SELECT MIN(id) FROM {$p}posts"), 'title' => 'B1', 'slug' => 'b1'], 'fr'); // Stelle G
    }
    if ($mode === 'geprueft') {
        CMS\PageManager::instance()->getPageBySlug('seite');
        CMS\PageManager::instance()->getRevisions(1);
        CMS\PageManager::instance()->search('Geheimwort');
        CMS\Services\Content\Translation\EnglishTextReader::find('post', (int) $db->get_var("SELECT MIN(id) FROM {$p}posts"));
        cms_content_access(CMS\Services\ContentLocalizationService::getInstance()->localizePost(['id' => (int) $db->get_var("SELECT MAX(id) FROM {$p}posts"), 'title' => 'B3', 'slug' => 'b3'], 'fr'), 'post');
        probe_geprueft();
        $rows = Database::fetchAll("SELECT id, content FROM {$p}posts");
        cms_content_access($rows[0], 'post');
        $page = $db->get_row("SELECT * FROM {$p}pages LIMIT 1");
        \CMS\Router::instance()->prepareRenderableContent((string) $page->content, 'page', (int) $page->id);
        $db->get_results("SELECT * FROM {$p}posts WHERE id = 0");
        $db->get_col("SELECT id FROM {$p}posts p WHERE " . cms_content_access_sql('p') . ' AND p.content LIKE ?', ['%x%']);
        probe_statement(true);
        $db->get_results("SELECT id, title FROM {$p}posts");
    }
    if ($mode === 'falsch') {
        $posts = $db->get_results("SELECT * FROM {$p}posts"); // Stelle E
        $pages = $db->get_results("SELECT * FROM {$p}pages");
        cms_content_access_rows($pages, 'page');
    }
});
PHP);
file_put_contents($site->dir . '/themes/cms-default/functions.php', "\nif ((\$_GET['probe'] ?? '') === 'theme') {\n    \\CMS\\Database::instance()->get_results('SELECT p.* FROM cms_posts p');\n}\n", FILE_APPEND);

$pdo = $site->pdo();
$line = static function (string $mark) use ($plugin): string {
    foreach (file($plugin) ?: [] as $number => $text) {
        if (str_contains($text, '// Stelle ' . $mark)) {
            return 'plugins/probe/probe.php:' . ($number + 1);
        }
    }

    return '';
};
$sites = static function () use ($pdo): array {
    $found = json_decode((string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = '" . ContentColumnWatch::OPTION . "'")->fetchColumn(), true) ?? [];
    ksort($found);

    return array_map(static fn (array $entry): string => implode(',', $entry['columns']), $found);
};
$logFile = $site->dir . '/logs/' . ContentColumnWatch::CHANNEL . '-' . date('Y-m-d') . '.log';
$reset = static function () use ($pdo, $logFile, $site): void {
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = '" . ContentColumnWatch::OPTION . "'");
    is_file($logFile) && unlink($logFile);
    is_file($site->dir . '/logs/.repeats.json') && unlink($site->dir . '/logs/.repeats.json');
};
$pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('content_additional_locales', '[\"fr\"]', 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)");
$pdo->prepare("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('active_plugins', ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)")->execute(['["probe"]']);
$run = static fn (string $code): string => $site->runPhp('CMS\Bootstrap::instance(); require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . ";\n" . $code);
$run('Zugriff::leeren(); $k = Zugriff::kategorie("Technik"); foreach ([1, 2, 3] as $n) { Zugriff::inhalt(["title" => "B" . $n, "slug" => "b" . $n, "category_id" => $k, "tags" => "netz"]); } Zugriff::inhalt(["title" => "Seite", "slug" => "seite"], "pages"); CMS\Database::instance()->execute("INSERT INTO cms_content_translations (entity_type, entity_id, locale, slug, title, content_json, excerpt, status, meta_json, created_at, updated_at, published_at) SELECT \'post\', id, \'fr\', CONCAT(slug, \'-fr\'), title, content, \'\', \'published\', \'{}\', NOW(), NOW(), NOW() FROM cms_posts"); CMS\CacheManager::instance()->clear();');
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$category = (string) $pdo->query('SELECT slug FROM cms_post_categories LIMIT 1')->fetchColumn();

T::run('Ohne Zugriffsregel arbeitet der Wächter nicht', static function () use ($site, $sites, $admin): void {
    T::same(200, $site->request('/?probe=lesen')['status'], 'Seite antwortet');
    T::same([], $sites(), 'nichts gemeldet');
    T::check(!str_contains($site->request('/admin/access-rules', $admin)['body'], 'id="access-sites"'), 'keine Übersicht');
});

$run('$r = Zugriff::regel(["role" => "gibt-es-nicht"], "Nur intern"); CMS\Database::instance()->execute("UPDATE cms_posts SET access_rule_id = ? WHERE slug = ?", [$r, "b2"]); CMS\CacheManager::instance()->clear();');

T::run('Kern und mitgeliefertes Theme lösen keine Meldung aus', static function () use ($site, $admin, $sites, $category): void {
    foreach ([null, $admin] as $jar) {
        foreach (['/', '/blog', '/blog/b1', '/blog/b2', '/seite', '/category/' . $category, '/tag/netz', '/authors', '/search?q=Geheimwort', '/sitemap', '/feed', '/sitemap.xml', '/en/', '/en/blog', '/fr/', '/fr/blog', '/fr/blog/b1-fr', '/gibt-es-nicht'] as $path) {
            T::check($site->request($path, $jar)['status'] < 500, $path . ' antwortet');
        }
    }
    T::same([], $sites(), 'keine Stelle gemeldet');
});

T::run('Geprüfte Zeilen gelten als in Ordnung', static function () use ($site, $sites): void {
    T::same(200, $site->request('/?probe=geprueft')['status'], 'Seite antwortet');
    T::same([], $sites(), 'keine Stelle gemeldet');
});

T::run('T461-89 Mit dem Helfer kein Prüfwort im eigenen Auszug', static function () use ($run): void {
    $output = $run('$db = CMS\Database::instance(); $raw = $db->get_results("SELECT p.* FROM cms_posts p WHERE p.slug = \'b2\'"); $short = static fn (array $rows): string => mb_substr(strip_tags((string) $rows[0]->content), 0, 200); Zugriff::antworte([str_contains($short($raw), "Geheimwort"), str_contains($short(cms_content_access_rows($raw, "post")), "Geheimwort")]);');
    T::same([true, false], json_decode(explode('@@', $output)[1] ?? '', true), 'ohne Helfer steht es darin, mit Helfer nicht');
});

T::run('T461-89 Ungeprüfte Abfragen werden gemeldet', static function () use ($site, $sites, $line, $logFile, $reset): void {
    foreach ([1, 2] as $_) {
        T::same(200, $site->request('/?probe=lesen')['status'], 'Seite antwortet');
    }
    $expected = [$line('D') => 'content', $line('A') => '*', $line('B') => 'content', $line('C') => ContentColumnWatch::SEARCH];
    ksort($expected);
    T::same($expected, $sites(), 'vier Stellen; die Abfrage über PDO bleibt unerkannt');
    $log = (string) file_get_contents($logFile);
    T::same(4, substr_count($log, '[WARNING]'), 'je Stelle eine Zeile am Tag', $log);
    T::check(str_contains($log, 'plugin:probe') && !str_contains($log, 'SELECT'), 'nennt das Plugin, nicht die Abfrage', $log);

    $site->request('/?probe=theme');
    $theme = array_diff_key($sites(), $expected);
    T::check(count($theme) === 1 && str_starts_with((string) array_key_first($theme), 'themes/cms-default/functions.php:') && current($theme) === '*', 'Testtheme mit p.* gemeldet', (string) json_encode($theme));

    $reset();
    $site->request('/?probe=falsch');
    T::same([$line('E') => '*'], $sites(), 'geprüfte Seiten entlasten die Beiträge derselben Funktion nicht');
});

T::run('Lesedienste des Kerns: der Weg für den Kern wird gemeldet, der für Erweiterungen nicht', static function () use ($site, $sites, $line, $reset): void {
    $reset();
    T::same(200, $site->request('/?probe=kern')['status'], 'Seite antwortet');
    $expected = [$line('F') => '*', $line('G') => '*'];
    ksort($expected);
    T::same($expected, $sites(), 'gespeicherte Seite und ungeprüfte Sprachfassung gemeldet');
    $reset();
});

T::run('Übersicht unter den Zugriffsregeln', static function () use ($site, $admin, $line, $sites, $reset): void {
    $site->request('/?probe=lesen');
    $site->request('/?probe=theme');
    $html = $site->request('/admin/access-rules', $admin)['body'];
    foreach (['Diese Erweiterungen lesen Inhalte selbst und können gesperrten Text zeigen.', 'Plugin probe', 'Theme cms-default', $line('A'), 'Suche im Text', 'keine Abfragen direkt über PDO'] as $text) {
        T::check(str_contains($html, $text), $text);
    }
    T::check(!str_contains($html, 'content_access.sites'), 'alle Texte übersetzt');
    $reset();
    $html = $site->request('/admin/access-rules', $admin)['body'];
    T::check(str_contains($html, 'keine Erweiterung aufgefallen') && str_contains($html, 'keine Abfragen direkt über PDO'), 'ohne Fund: Aussage und Grenzen');
    $site->request('/admin/?probe=lesen', $admin);
    T::same([], $sites(), 'in der Verwaltung keine Meldung');
});

T::run('Kosten je Abfrage', static function () use ($run): void {
    $output = $run('$sql = "SELECT p.id, p.title, p.content FROM cms_posts p WHERE p.status = ? " . str_repeat("AND p.author_id <> 12345 ", 30);
        $best = INF; for ($r = 0; $r < 5; $r++) { $s = hrtime(true); for ($i = 0; $i < 5000; $i++) { CMS\Services\Access\ContentColumnWatch::inspect($sql, "cms_"); } $best = min($best, (hrtime(true) - $s) / 5000 / 1000); } Zugriff::antworte($best);');
    $cost = (float) (explode('@@', $output)[1] ?? INF);
    T::info(sprintf('je Abfrage des Kerns auf Inhalte %.2f µs', $cost));
    T::check($cost < 50, 'weit unter der Dauer einer Abfrage', $output);
});

T::run('Protokolle ohne Fehler', static function () use ($site): void {
    T::same([], array_values(preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: []), 'keine PHP-Meldung');
});

T::finish();
