<?php
/**
 * Warnung bei direktem Zugriff auf die englischen Spalten und Helfer dafür (4.5.0, V45-EN; T450-80 bis T450-82).
 *
 *   php TESTS/locale-columns/run.php
 *   php TESTS/locale-columns/run.php --write    core-list.json an gesunkene Zahlen angleichen (erhöht nie; ohne Datei neu anlegen)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

$repo = dirname(__DIR__, 2);

// ── Positivliste der Stellen, die die Spalten noch nennen ────────────────────

T::run('T450-82: Positivliste wächst nicht', static function () use ($repo, $argv): void {
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/CMS', FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($repo . '/CMS/')));
        // Fremdbibliotheken sowie die Community: Deren Tabellen haben eigene Spalten gleichen Namens, die bleiben.
        if ($file->getExtension() !== 'php' || preg_match('#^(?:assets|vendor|cache|logs|uploads)/|/community/|/Community/#', $path) === 1) {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        if (preg_match('/(?:title|slug|content|excerpt)_en/', $source) !== 1) {
            continue;
        }
        $count = 0;
        foreach (PhpToken::tokenize($source) as $token) {
            if (!$token->is([T_COMMENT, T_DOC_COMMENT])) {
                $count += (int) preg_match_all('/(?<![a-z0-9_])(?:title|slug|content|excerpt)_en(?![a-z0-9_])/', $token->text);
            }
        }
        if ($count > 0) {
            $found[$path] = $count;
        }
    }
    ksort($found);
    $listFile = __DIR__ . '/core-list.json';
    $list = is_file($listFile) ? json_decode((string) file_get_contents($listFile), true) : $found;
    if (in_array('--write', $argv ?? [], true)) {
        $list = array_filter(array_map(static fn (string $path, int $count): array => [$path, min($count, $found[$path] ?? 0)], array_keys($list), $list), static fn (array $row): bool => $row[1] > 0);
        $list = array_column($list, 1, 0);
        file_put_contents($listFile, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }
    $more = $less = [];
    foreach ($found + $list as $path => $_) {
        $difference = ($found[$path] ?? 0) - ($list[$path] ?? 0);
        if ($difference > 0) {
            $more[$path] = '+' . $difference;
        } elseif ($difference < 0) {
            $less[$path] = $difference;
        }
    }
    T::same([], $more, 'keine neuen Stellen; Texte über EnglishTextReader und EnglishTextWriter lesen und schreiben');
    T::same([], $less, 'Liste ist aktuell; nach dem Abbau von Stellen mit --write kürzen');
    // Erhöht in 4.6.1: nur Namen von Formularfeldern und Schlüssel schon gelesener Zeilen, keine neue Abfrage auf die Spalten.
    $raised = [
        'admin/modules/pages/PagesModule.php' => 'Blockregeln und Feldschutz vergleichen gespeicherte und neue Werte über den Feldnamen',
        'admin/modules/posts/PostsModule.php' => 'wie PagesModule, dazu Kopieren nach Englisch und frühere Versionen',
        'admin/views/pages/edit.php' => 'Blockregeln im geladenen Text, Sperre des Formularfelds',
        'admin/views/posts/edit.php' => 'wie pages/edit.php',
        'core/Services/Access/AccessExchange.php' => 'Import: Schlüssel der Datensätze',
        'core/Services/Access/BlockRules.php' => 'Schlüssel für den Vergleich der Blockregeln bei Vorlagen',
        'core/Services/Content/Access/FieldGroups.php' => 'Zuordnung der Formularfelder zu Feldgruppen',
        'core/Services/Content/Access/FieldGuard.php' => 'Feldname in der Zuordnung',
        'core/Services/Content/Access/FieldLocks.php' => 'Formularfelder, die „Deutsch nach Englisch kopieren“ schreibt',
        'core/Services/Content/Types/ContentEntryService.php' => 'Formularwerte eines Eintrags',
        'core/Services/Exchange/TranslationExchange.php' => 'Schlüssel für den Vergleich der Blockregeln',
        'core/Services/Media/TemporaryUploads.php' => 'Formularfelder, die Dateien nennen',
        'core/Services/ReusableBlocks/ReusableBlockService.php' => 'eigene Tabelle der Vorlagen, kein Typ von EnglishTextReader',
    ];
    T::same([], array_keys(array_diff_key($raised, $list)), 'jede begründete Datei steht in der Liste');
    T::same(['themes/cms-default/functions.php'], array_values(preg_grep('#^(?:themes|plugins)/#', array_keys($found))), 'Theme und Importer: nur noch die Archivdaten des Routers');
    T::same(1, $found['themes/cms-default/functions.php'] ?? 0, 'Theme: genau eine Stelle');
});

// ── Reine Funktionen ─────────────────────────────────────────────────────────

$roots = sys_get_temp_dir() . '/cms-locale-columns-' . getmypid();
define('ABSPATH', $repo . '/CMS/');
define('PLUGIN_PATH', $roots . '/plugins/');
define('THEME_PATH', $roots . '/themes/');
spl_autoload_register(static function (string $class) use ($repo): void {
    $file = $repo . '/CMS/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'CMS\\') && is_file($file)) {
        require_once $file;
    }
});

use CMS\Database;
use CMS\PluginGuard;
use CMS\Services\Content\Translation\EnglishTextReader;
use CMS\Services\ContentLocalizationService;
use CMS\Services\Schema\LocaleColumnWatch;

T::run('Zuordnung von Dateien zu Plugin und Theme', static function () use ($roots, $repo): void {
    T::same(['type' => 'plugin', 'slug' => 'shop', 'file' => 'src/A.php'], PluginGuard::ownerFromPath($roots . '/plugins/shop/src/A.php'), 'Plugin');
    T::same(['type' => 'theme', 'slug' => 'mein-theme', 'file' => 'functions.php'], PluginGuard::ownerFromPath($roots . '/themes/Mein-Theme/functions.php'), 'Theme');
    T::same(['type' => 'theme', 'slug' => 'x', 'file' => 'a/b.php'], PluginGuard::ownerFromPath(str_replace('/', '\\', $roots . '/themes/x/a/b.php')), 'Schreibweise mit Backslash');
    T::same([null, null, null], array_map(PluginGuard::ownerFromPath(...), [$repo . '/CMS/core/Router.php', $roots . '/themes-alt/x/a.php', '']), 'Kern, ähnlicher Ordner, ohne Datei');
    T::same(null, PluginGuard::slugFromPath($roots . '/themes/x/a.php'), 'slugFromPath() nennt weiterhin nur Plugins');
});

T::run('Schreibende Anweisungen erkennen', static function (): void {
    $read = ['SELECT 1', "  select * FROM cms_posts WHERE title = '; DELETE FROM x'", '(SELECT 1) UNION (SELECT 2)', "/* Hinweis */ -- Zeile\n# noch eine\nSELECT 1", 'SHOW TABLES', 'DESCRIBE cms_posts', 'EXPLAIN SELECT 1',
        'WITH a AS (SELECT 1) SELECT REPLACE(x, 1, 2), updated_at FROM a FOR UPDATE', "SET NAMES 'utf8mb4'", "SET time_zone = '+01:00'", 'SET STATEMENT max_statement_time=2 FOR SELECT 1', 'SELECT `; drop` FROM t;', 'START TRANSACTION', 'START/* */TRANSACTION READ ONLY', "SELECT 'INTO', 'OUTFILE'", "SELECT 1 -- INTO OUTFILE", 'COMMIT', 'SELECT GET_LOCK(?, 0)'];
    $write = ['INSERT INTO t VALUES (1)', "\n\tupdate t SET a = 1", 'DELETE FROM t', 'REPLACE INTO t VALUES (1)', 'CREATE TABLE t (a INT)', 'ALTER TABLE t ADD b INT', 'DROP TABLE t', 'RENAME TABLE a TO b', 'TRUNCATE t', 'LOAD DATA INFILE "x" INTO TABLE t',
        '/* x */ DELETE FROM t', '/*! DELETE FROM t */', '/*M! DELETE FROM t */', 'SELECT 1; DELETE FROM t', "SELECT 1 /* ' */; DELETE FROM t /* ' */", 'COMMIT; DROP TABLE t', "SELECT 1 INTO OUTFILE '/x'", 'SELECT /*! SLEEP(1) INTO OUTFILE */ 1',
        'WITH a AS (SELECT 1) DELETE FROM t', 'SET GLOBAL read_only = 0', 'SET @@global.read_only = 0', "SET PASSWORD = 'x'", 'SET STATEMENT max_statement_time=2 FOR DELETE FROM t', 'CALL p()', 'GRANT ALL ON *.* TO x', 'OPTIMIZE TABLE t', 'ANALYZE DELETE FROM t', '', '???',
        "SELECT 1 INTO/* */OUTFILE '/x'", "SELECT 1 INTO -- x\n DUMPFILE '/x'", 'SET/**/STATEMENT max_statement_time=2 FOR/**/DELETE FROM t', 'WITH a AS (SELECT 1 AS b) UPDATE (t, a) SET t.c = 1', 'START SLAVE', 'START GROUP_REPLICATION'];
    T::same([], array_values(array_filter($read, Database::isWriteStatement(...))), 'lesend');
    T::same([], array_values(array_filter($write, static fn (string $sql): bool => !Database::isWriteStatement($sql))), 'schreibend oder unbekannt');
    T::same(['SELECT', 'INSERT', '', ''], array_map(Database::statementKeyword(...), ["/* a */(select 1)", ' insert into t', '', '/*! DROP TABLE t */']), 'erstes Schlüsselwort');
    T::check(Database::isWriteStatement("SELECT '" . str_repeat("a''", 400000) . "'; DELETE FROM t"), 'sehr langer Wert');
});

T::run('Spalten in einer Abfrage erkennen', static function (): void {
    $columns = static fn (string $sql): array => (new ReflectionMethod(LocaleColumnWatch::class, 'columns'))->invoke(null, $sql, 'cms_');
    foreach ([
        'SELECT title_en, slug_en FROM cms_posts' => ['slug_en', 'title_en'],
        'SELECT `p`.`Title_EN` FROM `cms_pages` AS `p`' => ['title_en'],
        'SELECT c.slug_en, p.excerpt_en FROM cms_posts p JOIN cms_post_categories c ON c.id = p.category_id' => ['excerpt_en'],
        'SELECT c.slug_en FROM cms_posts p, cms_post_categories c' => [],
        'SELECT c.slug AS slug_en FROM cms_posts p JOIN cms_post_categories c ON 1' => [],
        "SELECT id FROM cms_posts WHERE title = 'content_en'" => [],
        'UPDATE cms_content_entries SET content_en = ? WHERE id = ?' => ['content_en'],
        'INSERT INTO `cms_posts` (`title`, `title_en`) VALUES (?, ?)' => ['title_en'],
        'ALTER TABLE cms_posts ADD COLUMN slug_en VARCHAR(255)' => ['slug_en'],
        'SELECT trash_slug_en, has_locale_en FROM cms_posts' => [],
        'SELECT ' . EnglishTextReader::columns('post', 'p', ['title', 'excerpt', 'status']) . ' FROM cms_posts p' => [],
        'SELECT ' . EnglishTextReader::columns('post', 'p', ['title']) . ', p.title_en FROM cms_posts p' => ['title_en'],
        'SELECT 1 FROM cms_posts p WHERE ' . LocaleColumnWatch::mark(ContentLocalizationService::postLocaleAvailabilityExpression('en', 'p')) => [],
        'SELECT 1 FROM cms_pages WHERE ' . LocaleColumnWatch::mark(ContentLocalizationService::pageLocaleAvailabilityExpression('en')) => [],
    ] as $sql => $expected) {
        T::same($expected, $columns($sql), $sql);
    }
    T::check(!str_contains(ContentLocalizationService::postLocaleAvailabilityExpression('en', 'p'), '/*'), 'Definition der generierten Spalten ohne Kennzeichnung');
    foreach ([static fn () => EnglishTextReader::columns('post', 'p; DROP'), static fn () => EnglishTextReader::columns('post', 'p', ['a b']), static fn () => EnglishTextReader::columns('download', 'p'), static fn () => EnglishTextReader::match('post', 'content', 'x')] as $call) {
        try {
            $call();
            T::check(false, 'ungültiger Aufruf angenommen');
        } catch (InvalidArgumentException) {
            T::check(true, 'ungültiger Aufruf abgelehnt');
        }
    }
});

T::run('Kosten je Abfrage', static function (): void {
    $sql = 'SELECT p.id, p.title, p.slug, p.excerpt FROM cms_posts p WHERE p.status = ? AND p.has_locale_de = 1 ' . str_repeat('AND p.author_id <> 12345 ', 30);
    $time = static function (callable $run): float {
        $best = INF;
        for ($round = 0; $round < 5; $round++) {
            $start = hrtime(true);
            for ($i = 0; $i < 20000; $i++) {
                $run();
            }
            $best = min($best, (hrtime(true) - $start) / 20000 / 1000);
        }

        return $best;
    };
    $empty = $time(static fn (): bool => $sql !== '');
    $miss = $time(static fn (): bool => str_contains($sql, '_en')) - $empty;
    $other = $time(static fn () => LocaleColumnWatch::inspect($sql . ' AND p.has_locale_en = 1', 'cms_')) - $empty;
    T::info(sprintf('je Abfrage ohne „_en“ %.3f µs, mit „_en“ ohne Spalte %.3f µs', $miss, $other));
    T::check($miss < 5 && $other < 50, 'weit unter der Dauer einer Abfrage', sprintf('%.3f / %.3f µs', $miss, $other));
});

// ── Laufende Website ─────────────────────────────────────────────────────────

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('a450en');
// Tage zählen in der Zeitzone der Website; in UTC gerechnet scheiterte der Tageswechsel zwischen 23 und 24 Uhr.
date_default_timezone_set(trim($site->runPhp('CMS\Bootstrap::instance(); echo date_default_timezone_get();')));
$pdo = $site->pdo();

/** Plugins und Themes als eigene Kopien, damit ihre Dateien unter dem Ordner der Installation liegen. */
$copy = static function (string $from, string $to) use (&$copy): void {
    mkdir($to, 0755, true);
    foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $entry) {
        is_dir($from . '/' . $entry) ? $copy($from . '/' . $entry, $to . '/' . $entry) : copy($from . '/' . $entry, $to . '/' . $entry);
    }
};
foreach (['plugins/cms-importer', 'themes/cms-default'] as $dir) {
    unlink($site->dir . '/' . dirname($dir));
    $copy($repo . '/CMS/' . $dir, $site->dir . '/' . $dir);
}
$probe = $site->dir . '/plugins/en-probe/en-probe.php';
mkdir(dirname($probe));
file_put_contents($probe, <<<'PHP'
<?php
/**
 * Plugin Name: EN-Probe
 * Version: 1.0.0
 */
use CMS\Database;
use CMS\Services\Content\Translation\EnglishTextReader;
use CMS\Services\Content\Translation\EnglishTextWriter;

\CMS\Hooks::addAction('cms_init', static function (): void {
    $mode = (string) ($_GET['probe'] ?? '');
    $db = Database::instance();
    $posts = $db->getPrefix() . 'posts';
    if ($mode === 'lesen') {
        for ($i = 0; $i < 3; $i++) {
            $db->get_var("SELECT title_en FROM {$posts} WHERE slug <> 'GEHEIMWERT' AND title = ?", ['GEHEIMPARAMETER']); // Stelle A
        }
        Database::fetchAll("SELECT p.slug_en, p.content_en FROM {$posts} p WHERE 1 = 0"); // Stelle B
        $db->update('posts', ['excerpt_en' => 'GEHEIMTEXT'], ['id' => 0]); // Stelle C
        array_map([$db, 'get_var'], ["SELECT COUNT(excerpt_en) FROM {$posts}"]); // Stelle D
    }
    if ($mode === 'rollback') {
        $db->getPdo()->beginTransaction();
        $id = $db->insert('settings', ['option_name' => 'en_probe_weg', 'option_value' => '1']);
        $db->get_var("SELECT content_en FROM {$posts} LIMIT 1"); // Stelle E
        $last = (int) $db->get_var('SELECT LAST_INSERT_ID()');
        $db->update('posts', ['title_en' => 'x'], ['id' => 0]); // Stelle G
        $next = $db->insert('settings', ['option_name' => 'en_probe_weg2', 'option_value' => '1']);
        $nextLast = $db->lastInsertId();
        $db->getPdo()->rollBack();
        exit(json_encode([$id > 0 && $id === $last, $next > $id && $next === $nextLast]));
    }
    if ($mode === 'offen') {
        $db->getPdo()->beginTransaction();
        $db->get_var("SELECT slug_en FROM {$posts} LIMIT 1"); // Stelle F
        exit('offen');
    }
    if ($mode === 'erlaubt') {
        $db->get_results('SELECT ' . EnglishTextReader::columns('post', 'p', ['title', 'slug', 'excerpt']) . " FROM {$posts} p");
        $db->get_results("SELECT * FROM {$posts}");
        $db->get_results('SELECT c.slug_en FROM ' . $db->getPrefix() . "post_categories c JOIN {$posts} p ON p.category_id = c.id");
        \CMS\PageManager::instance()->getPageBySlug('about-us', 'en');
        $id = EnglishTextWriter::insert('post', ['title' => 'Helfer', 'slug' => 'helfer', 'content' => 'DE', 'status' => 'draft', 'author_id' => 1], ['title' => 'Helper', 'slug' => 'helper', 'content' => 'EN']);
        $first = EnglishTextReader::find('post', $id, ['title', 'slug', 'content', 'excerpt'], ['status']);
        EnglishTextWriter::update('post', $id, ['title' => 'Helper 2', 'slug' => '']);
        $mirrored = $db->get_col('SELECT CONCAT_WS("|", t.locale, t.title, COALESCE(t.slug, "")) FROM ' . $db->getPrefix() . "content_translations t JOIN {$posts} p ON p.id = t.entity_id AND p.updated_at = t.updated_at WHERE t.entity_type = 'post' AND p.id = ? ORDER BY t.locale", [$id]);
        exit(json_encode([$mirrored, $first === ['id' => $id, 'english' => ['title' => 'Helper', 'slug' => 'helper', 'content' => 'EN', 'excerpt' => ''], 'status' => 'draft'],
            EnglishTextReader::find('post', $id)['english'], EnglishTextReader::match('post', 'title', 'Helper 2', ['slug'], 5) === [['id' => $id, 'english' => ['title' => 'Helper 2'], 'slug' => 'helfer']],
            EnglishTextReader::find('post', 99999), EnglishTextReader::match('page', 'slug', ''), EnglishTextReader::publishedPageSlugs(['ueber-uns', 'about-us', 'fehlt'])], JSON_FORCE_OBJECT));
    }
});
PHP);
file_put_contents($site->dir . '/themes/cms-default/functions.php', "\nif ((\$_GET['probe'] ?? '') === 'theme') {\n    \\CMS\\Database::instance()->get_var('SELECT title_en FROM cms_pages LIMIT 1');\n}\n", FILE_APPEND);

$line = static function (string $mark) use ($probe): int {
    foreach (file($probe) ?: [] as $number => $text) {
        if (str_contains($text, '// Stelle ' . $mark)) {
            return $number + 1;
        }
    }

    return 0;
};
$option = static function (string $name) use ($pdo): mixed {
    $statement = $pdo->prepare('SELECT option_value FROM cms_settings WHERE option_name = ?');
    $statement->execute([$name]);

    return json_decode((string) $statement->fetchColumn(), true);
};
$set = static fn (string $name, mixed $value) => $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')->execute([$name, json_encode($value), $name === LocaleColumnWatch::OPTION ? 0 : 1]);
$sites = static fn (): array => array_keys($option(LocaleColumnWatch::OPTION) ?? []);
$logFile = $site->dir . '/logs/schema.deprecated-' . date('Y-m-d') . '.log';
$log = static fn (): array => is_file($logFile) ? file($logFile, FILE_IGNORE_NEW_LINES) ?: [] : [];
$reset = static function () use ($pdo, $logFile, $site): void {
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = '" . LocaleColumnWatch::OPTION . "'");
    @unlink($logFile);
    @unlink($site->dir . '/logs/.repeats.json');
};

$pdo->exec("INSERT INTO cms_post_categories (name, slug, slug_en) VALUES ('Technik', 'technik', 'technology')");
$pdo->exec("INSERT INTO cms_posts (title, title_en, slug, slug_en, content, content_en, excerpt, excerpt_en, status, author_id, category_id, tags, published_at, created_at, updated_at) VALUES
    ('Erster Beitrag', 'First post', 'erster', 'first', '<p>Text</p>', '<p>Text EN</p>', 'Kurz', 'Short', 'published', 1, 1, 'netz', '2026-01-02 10:00:00', '2026-01-02 10:00:00', '2026-01-02 10:00:00'),
    ('Nur deutsch', '', 'deutsch', NULL, '<p>Text</p>', '', '', '', 'published', 1, 1, 'netz', '2026-01-03 10:00:00', '2026-01-03 10:00:00', '2026-01-03 10:00:00')");
$pdo->exec("INSERT INTO cms_pages (title, title_en, slug, slug_en, content, content_en, status, author_id, published_at) VALUES
    ('Über uns', 'About us', 'ueber-uns', 'about-us', '<p>Seite</p>', '<p>Page</p>', 'published', 1, NOW()), ('Nur Adresse', '', 'nur-adresse', 'only-slug', '<p>Seite</p>', '', 'published', 1, NOW())");
$set('active_plugins', ['cms-importer', 'en-probe']);
$site->runPhp('\CMS\CacheManager::instance()->clear();');
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);

T::run('T450-82: Kern und Theme cms-default lösen keine Meldung aus', static function () use ($site, $admin, $sites, $log): void {
    foreach (['', '/en'] as $locale) {
        foreach (['/', '/blog', $locale === '' ? '/blog/erster' : '/blog/first', $locale === '' ? '/ueber-uns' : '/about-us', $locale === '' ? '/category/technik' : '/category/technology',
            '/category', '/tag', '/author/user-1', '/authors', '/sitemap', '/search?q=Text', '/gibt-es-nicht'] as $path) {
            $status = $site->request($locale . $path)['status'];
            T::check($status === 200 || ($path === '/gibt-es-nicht' && $status === 404) || ($status === 404 && $path === '/author/user-1') || $status === 301, $locale . $path . ' antwortet', (string) $status);
        }
    }
    foreach (['/admin/posts', '/admin/pages', '/admin/translations', '/admin/diagnose', '/feed', '/sitemap.xml'] as $path) {
        T::check($site->request($path, $admin)['status'] < 400, $path . ' antwortet');
    }
    T::same([[], []], [$sites(), $log()], 'keine Stelle gemeldet');
    $map = $site->request('/en/sitemap')['body'];
    T::check(str_contains($map, 'About us') && str_contains($map, 'First post') && !str_contains($map, 'Nur deutsch') && !str_contains($map, 'only-slug'), 'Übersicht /en/sitemap: nur Inhalte mit englischem Text');
});

T::run('Helfer für Plugins: lesen und schreiben ohne Meldung', static function () use ($site, $sites, $pdo): void {
    $answer = json_decode($site->request('/?probe=erlaubt')['body'], true);
    T::same([['de|Helfer|helfer', 'en|Helper 2|'], true, ['title' => 'Helper 2', 'slug' => '', 'content' => 'EN', 'excerpt' => ''], true, null, [], ['de' => ['ueber-uns' => true], 'en' => ['ueber-uns' => true, 'about-us' => true]]], $answer, 'Spiegel sofort angeglichen, Ergebnisse');
    T::same(null, $pdo->query("SELECT slug_en FROM cms_posts WHERE slug = 'helfer'")->fetchColumn(), 'leere Adresse wird NULL');
    T::same([], $sites(), 'keine Stelle gemeldet');
});

T::run('T450-80: ein Eintrag je Stelle und Tag, ohne SQL', static function () use ($site, $sites, $log, $line, $option, $set): void {
    $file = 'plugins/en-probe/en-probe.php:';
    $expected = array_map(static fn (string $mark): string => $file . $line($mark), ['A', 'B', 'C', 'D']);
    foreach ([1, 2, 3] as $_) {
        T::same(200, $site->request('/?probe=lesen')['status'], 'Seite antwortet');
    }
    T::same($expected, $sites(), 'vier Stellen');
    T::same(4, count($log()), 'vier Zeilen trotz drei Aufrufen', implode("\n", $log()));
    $text = implode("\n", $log());
    T::check(str_contains($text, 'plugin:en-probe') && str_contains($text, 'title_en') && str_contains($text, '[WARNING]'), 'nennt Plugin und Spalte', $text);
    T::check(preg_match('/SELECT|UPDATE|WHERE|GEHEIM/', $text . json_encode($option(LocaleColumnWatch::OPTION))) === 0, 'weder Abfrage noch Werte', $text);
    T::same(['content_en', 'slug_en'], $option(LocaleColumnWatch::OPTION)[$expected[1]]['columns'] ?? null, 'Spalten der Stelle');

    T::same(200, $site->request('/?probe=theme')['status'], 'Theme antwortet');
    $theme = array_values(array_diff($sites(), $expected));
    T::check(count($theme) === 1 && str_starts_with($theme[0], 'themes/cms-default/functions.php:'), 'Theme gemeldet', implode(', ', $theme));
    T::check(str_contains(implode("\n", $log()), 'theme:cms-default'), 'Protokoll nennt das Theme');

    // Der nächste Tag: dieselben Stellen ergeben wieder je eine Zeile, der erste Tag bleibt vermerkt.
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $set(LocaleColumnWatch::OPTION, array_map(static fn (array $entry): array => ['first' => $yesterday, 'last' => $yesterday] + $entry, $option(LocaleColumnWatch::OPTION)));
    @unlink($site->dir . '/logs/.repeats.json');
    $before = count($log());
    $site->request('/?probe=lesen');
    $site->request('/?probe=lesen');
    T::same($before + 4, count($log()), 'am nächsten Tag je eine neue Zeile');
    $entry = $option(LocaleColumnWatch::OPTION)[$expected[0]];
    T::same([$yesterday, date('Y-m-d')], [$entry['first'], $entry['last']], 'erster und letzter Tag');
});

T::run('Übersicht unter Diagnose', static function () use ($site, $admin, $line): void {
    $body = $site->request('/admin/diagnose', $admin)['body'];
    T::check(str_contains($body, 'Veralteter Zugriff auf englische Texte') && str_contains($body, 'plugins/en-probe/en-probe.php:' . $line('A')) && str_contains($body, 'Theme cms-default'), 'Fundstellen sichtbar');
});

T::run('T450-81: Rollback nimmt den Eintrag nicht mit, lastInsertId() bleibt richtig', static function () use ($site, $sites, $line, $option, $reset): void {
    $reset();
    T::same([true, true], json_decode($site->request('/?probe=rollback')['body'], true), 'lastInsertId() nach der gemeldeten Abfrage');
    T::same(array_map(static fn (string $mark): string => 'plugins/en-probe/en-probe.php:' . $line($mark), ['E', 'G']), $sites(), 'Einträge vorhanden');
    T::same(null, $option('en_probe_weg'), 'Transaktion zurückgenommen');
    $reset();
    T::same('offen', $site->request('/?probe=offen')['body'], 'offene Transaktion stört nicht');
    T::same([], $sites(), 'nichts in eine fremde Transaktion geschrieben');
});

T::run('Übersicht hält höchstens 200 Stellen', static function () use ($site, $sites, $log, $set, $line, $reset): void {
    $entries = static function (int $count, string $day): array {
        $all = [];
        for ($i = 1; $i <= $count; $i++) {
            $all["plugins/x/a.php:{$i}"] = ['owner' => 'plugin:x', 'file' => 'plugins/x/a.php', 'line' => $i, 'columns' => ['title_en'], 'first' => $day, 'last' => $day];
        }

        return $all;
    };
    $reset();
    $set(LocaleColumnWatch::OPTION, $entries(200, date('Y-m-d')));
    $site->request('/?probe=lesen');
    T::same([200, 0], [count($sites()), count($log())], 'voll mit Stellen von heute: nichts verdrängt, nichts protokolliert');
    $set(LocaleColumnWatch::OPTION, $entries(200, date('Y-m-d', strtotime('-2 days'))));
    $site->request('/?probe=lesen');
    T::same([200, 4], [count($sites()), count($log())], 'ältere Stellen weichen');
    T::check(in_array('plugins/en-probe/en-probe.php:' . $line('A'), $sites(), true), 'neue Stelle steht darin');
    $set(LocaleColumnWatch::OPTION, $entries(3, date('Y-m-d', strtotime('-40 days'))));
    $site->request('/?probe=lesen');
    T::same(4, count($sites()), 'nach 30 Tagen ohne Zugriff entfallen Stellen');
    $set(LocaleColumnWatch::OPTION, 'kaputt');
    $site->request('/?probe=lesen');
    T::same(4, count($sites()), 'unlesbarer Stand wird ersetzt');
    $reset();
});

T::run('T450-82: Importer schreibt Englisch über den Helfer, ohne Meldung', static function () use ($site, $admin, $sites, $pdo): void {
    $item = static fn (int $id, string $type, string $slug, string $path): string => "<item><title>T {$slug}</title><link>https://alt.example.test{$path}</link><dc:creator>r</dc:creator><guid isPermaLink=\"false\">https://alt.example.test/?p={$id}</guid>"
        . "<content:encoded><![CDATA[<p>Text {$slug}</p>]]></content:encoded><wp:post_id>{$id}</wp:post_id><wp:post_date>2024-03-05 10:11:12</wp:post_date><wp:post_name>{$slug}</wp:post_name><wp:status>publish</wp:status><wp:post_type>{$type}</wp:post_type></item>";
    $file = (string) tempnam(sys_get_temp_dir(), 'wxr');
    file_put_contents($file, '<?xml version="1.0" encoding="UTF-8" ?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>A</title>'
        . '<wp:wxr_version>1.2</wp:wxr_version><wp:base_blog_url>https://alt.example.test</wp:base_blog_url>' . $item(1, 'post', 'bericht', '/2024/03/bericht/') . $item(2, 'post', 'bericht-en', '/en/2024/03/bericht-en/')
        . $item(3, 'page', 'seite', '/seite/') . $item(4, 'page', 'seite-en', '/en/seite-en/') . $item(5, 'post', 'solo', '/en/2024/03/solo/') . '</channel></rss>');
    $route = '/admin/plugins/cms-importer/cms-importer-import';
    $send = static function (array $post) use ($site, $admin, $route): array {
        preg_match('/name="_nonce"\s+value="([^"]+)"/', $site->request($route, $admin)['body'], $m);

        return json_decode($site->request($route, $admin, ['_nonce' => html_entity_decode($m[1] ?? '')] + $post, ['X-Requested-With: XMLHttpRequest'])['body'], true) ?? [];
    };
    $upload = $send(['cms_action' => 'cms_importer_upload_only', 'wxr_file' => new CURLFile($file, 'text/xml', 'export.xml')]);
    unlink($file);
    foreach ([1, 2] as $round) {
        $result = $send(['cms_action' => 'cms_importer_folder_import', 'import_file' => (string) ($upload['filename'] ?? ''), 'import_source' => 'uploads', 'skip_duplicates' => '1']);
        T::check(!empty($result['success']) && !empty($result['result']['done']), 'Import ' . $round, (string) json_encode($result, JSON_UNESCAPED_UNICODE));
    }
    $rows = static fn (string $table): array => $pdo->query("SELECT slug, title, COALESCE(slug_en, '-') AS s, title_en AS t, content_en <> '' AS c FROM cms_{$table} WHERE created_at LIKE '2024%' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    T::same([['bericht', 'T bericht', 'bericht-en', 'T bericht-en', 1], ['solo', '', 'solo', 'T solo', 1]], array_map(static fn (array $row): array => [...array_slice($row, 0, 4), (int) $row[4]], $rows('posts')), 'Beiträge');
    T::same([['seite', 'T seite', 'seite-en', 'T seite-en', 1]], array_map(static fn (array $row): array => [...array_slice($row, 0, 4), (int) $row[4]], $rows('pages')), 'Seite');
    T::same(['T bericht-en', 'T seite-en', 'T solo'], $pdo->query("SELECT title FROM cms_content_translations WHERE locale = 'en' AND title LIKE 'T %' ORDER BY title")->fetchAll(PDO::FETCH_COLUMN), 'Spiegel sofort vorhanden');
    $site->request('/admin/plugins/cms-importer', $admin);
    T::same([], $sites(), 'keine Stelle gemeldet');
});

T::run('Protokolle ohne Fehler', static function () use ($site): void {
    T::same([], array_values(preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: []), 'keine PHP-Meldung');
});

T::finish();
