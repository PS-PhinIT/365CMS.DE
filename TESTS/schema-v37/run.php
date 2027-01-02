<?php
/**
 * Schema v37 (Release 4.6.1; T461-95, T461-99, S461-22): Tabellen der Bereichsregeln und Zugriffsregeln, `access_rule_id` samt Index,
 * Merker, Recht `content.editors`. Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: Neuinstallation und Update eines v36-Stands ergeben dieselbe
 * Struktur, ein zweiter Lauf ändert nichts, vor dem Datenbank-Update arbeitet alles wie in 4.6.0, eine Sicherung von v36 lässt sich einspielen.
 *
 * Aufruf: php TESTS/schema-v37/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$repo = dirname(__DIR__, 2);
define('ABSPATH', $repo . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\SchemaManager;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Schema\SchemaV29;
use CMS\Services\Schema\SchemaV37;
use CMS\Services\Schema\SchemaV38;

T::$verbose = in_array('-v', $argv ?? [], true);
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
const V37_TABLES = ['role_content_rules', 'role_content_rule_categories', 'access_rules', 'access_rule_conditions'];

T::run('Definitionen', static function () use ($queries): void {
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '37', '>='), 'Marke ist mindestens v37');
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
    T::check(count($queries) >= 158, 'mindestens 158 Tabellen', (string) count($queries));
    T::same(V37_TABLES, SchemaManager::FEATURE_TABLES_V37, 'vier Tabellen');
    foreach (SchemaV37::COLUMNS as $table => $columns) {
        preg_match_all('/^\s+([a-z0-9_]+) ([A-Z].*?),?$/m', $queries[$table], $found);
        $late = count(SchemaV38::COLUMNS[$table] ?? []); // v38 (4.6.2) hängt weitere Spalten an.
        T::same($columns, array_slice(array_combine($found[1], $found[2]), -1 - $late, 1), "{$table}: dieselbe Spalte am Ende des Stands v37");
        T::check(str_contains($queries[$table], SchemaV37::INDEXES[$table] . ' (access_rule_id)'), "{$table}: Index");
        T::check(in_array('access_rule_id', SchemaManager::REQUIRED_COLUMNS[$table], true), "{$table}: Integritätsprüfung kennt die Spalte");
        T::same(['access_rule_id'], SchemaManager::REQUIRED_INDEXES[$table][SchemaV37::INDEXES[$table]] ?? null, "{$table}: und den Index");
    }
    foreach (V37_TABLES as $table) {
        preg_match_all('/^\s+([a-z0-9_]+) [A-Z]/m', $queries[$table], $found);
        T::same([], array_diff($found[1], SchemaManager::REQUIRED_COLUMNS[$table] ?? [], ['id']), "{$table}: alle Spalten in der Integritätsprüfung");
    }
});

T::run('Listen an den übrigen Stellen', static function (): void {
    $source = static fn (string $file): string => (string) file_get_contents(ABSPATH . $file);
    T::check(str_contains($source('core/DatabaseUpdateRunner.php'), 'FEATURE_TABLES_V37') && str_contains($source('core/MigrationManager.php'), 'SchemaV37::migrate('), 'Datenbank-Update und Migration');
    foreach (V37_TABLES as $table) {
        T::check(str_contains($source('core/Services/SystemService.php'), "'{$table}'"), "Systemstatus nennt {$table}");
    }
    foreach (['access_rules', 'role_content_rules'] as $table) {
        T::same(['created_at', 'updated_at'], \CMS\Services\SiteTimeZone::LOCAL_COLUMNS[$table] ?? null, "{$table}: Ortszeit wird umgerechnet");
    }
});

T::run('Dokumentation', static function () use ($repo, $queries): void {
    $doc = (string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)') && str_contains($doc, '#### Schema v37 (4.6.1)'), 'DATABASE-SCHEMA.md nennt Tabellenzahl und v37');
    foreach ([...V37_TABLES, ...array_keys(SchemaV37::COLUMNS)] as $table) {
        preg_match('/^\| `' . $table . '` \|([^|]*)\|/m', $doc, $row);
        preg_match_all('/^\s+([a-z0-9_]+) [A-Z]/m', $queries[$table], $names);
        T::same(implode(', ', $names[1]), trim($row[1] ?? ''), "{$table}: Tabellenzeile nennt alle Spalten");
    }
});
if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('schemav37');
$pdo = $site->pdo();
$one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp("require_once dirname(__DIR__) . '/includes/functions.php'; ini_set('error_log', '/dev/null');\n" . $code);
    $data = json_decode($output, true);
    T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 800));

    return $data;
};
/** Struktur der ganzen Datenbank. Bei `posts` ohne Position: Die erzeugten Sprachspalten kommen zur Laufzeit dazu, nach dem Update also davor. */
$structure = static function () use ($pdo, $site): array {
    $parts = [];
    foreach ([
        'SELECT CONCAT(TABLE_NAME, ".", COLUMN_NAME) AS name, IF(TABLE_NAME = "cms_posts", 0, ORDINAL_POSITION) AS pos, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, pos, COLUMN_NAME',
        'SELECT TABLE_NAME AS t, INDEX_NAME AS i, NON_UNIQUE AS n, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE ORDER BY 1, 2',
        'SELECT TABLE_NAME AS t, ENGINE AS e, TABLE_COLLATION AS c, TABLE_COMMENT AS k FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY 1',
    ] as $sql) {
        $read = $pdo->prepare($sql);
        $read->execute([$site->dbName]);
        $parts[] = $read->fetchAll();
    }

    return $parts;
};
$clearCache = static function () use ($site): void {
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
};
$marker = static fn (string $version): int|false => $pdo->exec("UPDATE cms_settings SET option_value = '{$version}' WHERE option_name = 'db_schema_version'");
$stored = static fn (): mixed => $one("SELECT option_value FROM cms_settings WHERE option_name = 'db_schema_version'");
/** Stand vor dem Datenbank-Update; an denselben Tabellen auch ohne die Spalten von v38, die dahinter stehen. */
$drop = static function () use ($pdo): void {
    foreach (V37_TABLES as $table) {
        $pdo->exec("DROP TABLE cms_{$table}");
    }
    foreach (SchemaV37::INDEXES as $table => $index) {
        $pdo->exec("ALTER TABLE cms_{$table} DROP INDEX {$index}, DROP COLUMN access_rule_id" . implode('', array_map(static fn (string $column): string => ", DROP COLUMN {$column}", array_keys(SchemaV38::COLUMNS[$table] ?? []))));
    }
};
$insert = static function (string $table, array $values) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$rule = static fn (array $values = []): int => $insert('role_content_rules', $values + ['role' => 'editor', 'content_type' => 'post', 'name' => 'Ressort', 'category_mode' => 'selected', 'actions' => 'view,edit', 'created_at' => '2027-01-01 10:00:00', 'updated_at' => '2027-01-01 10:00:00']);
$flag = static fn (string $option): mixed => $one("SELECT option_value FROM cms_settings WHERE option_name = '{$option}'");
$update = '$db = CMS\Database::instance(); $r = new CMS\DatabaseUpdateRunner($db); ';

T::run('Neuinstallation und Update von v36', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored, $run, $one, $drop, $insert, $update): void {
    $site->request('/');
    $fresh = $structure();
    T::same(SchemaManager::SCHEMA_VERSION, $stored(), 'Neuinstallation: aktuelle Marke');
    T::same([0, 0, 0, 0, 0], array_map(static fn (string $table): int => (int) $one("SELECT COUNT(*) FROM cms_{$table}"), [...V37_TABLES, "settings WHERE option_name LIKE 'content\\_a%\\_rules\\_used'"]), 'ab Werk keine Regeln und keine Merker');

    $category = $insert('post_categories', ['name' => 'News', 'slug' => 'news-37']);
    $post = $insert('posts', ['title' => 'Alt', 'slug' => 'alt-37', 'content' => '', 'status' => 'published', 'author_id' => 1, 'category_id' => $category, 'published_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
    $drop();
    $rows = static fn (): array => [$pdo->query("SELECT * FROM cms_posts WHERE id = {$post}")->fetch(), $pdo->query("SELECT * FROM cms_post_categories WHERE id = {$category}")->fetch()];
    $before = $rows();
    $settings = $one('SELECT COUNT(*) FROM cms_settings');
    $marker('v36');
    $clearCache();
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die ersten Aufrufe nach dem Update laden');
    T::same($fresh, $structure(), 'Struktur nach dem Update wie bei der Neuinstallation');
    T::same([SchemaManager::SCHEMA_VERSION, $settings], [$stored(), $one('SELECT COUNT(*) FROM cms_settings')], 'Marke gehoben, keine neuen Einstellungen');
    $after = $rows();
    ksort($after[0]);
    $expected = ['access_rule_id' => null, 'access_after_days' => null, 'access_for_days' => null] + $before[0];
    ksort($expected);
    T::same([$expected, $before[1] + ['access_rule_id' => null]], $after, 'vorhandene Inhalte unverändert, sie erben');

    $again = $update . '$runs = [CMS\Services\Schema\SchemaV37::migrate($db, false), CMS\Services\Schema\SchemaV37::migrate($db, true)];
        $missing = $r->missingSchemaElements(); $result = $r->run(); $status = $r->getStatus();
        echo json_encode([$runs, $missing, $result["success"], $status["schema_update_required"], $status["schema_missing"]]);';
    T::same([[[], []], [], true, false, []], $run($again), 'zweiter Lauf ändert nichts');
    T::same($fresh, $structure(), 'Struktur unverändert');

    $pdo->exec('ALTER TABLE cms_pages DROP INDEX idx_pages_access_rule');
    $pdo->exec('ALTER TABLE cms_role_content_rules DROP COLUMN fields_json');
    $pdo->exec('DROP TABLE cms_access_rule_conditions');
    $missing = $run($update . 'echo json_encode($r->missingSchemaElements());');
    sort($missing);
    T::same(['column:role_content_rules.fields_json', 'index:pages.idx_pages_access_rule', 'table:access_rule_conditions'], $missing, 'Integritätsprüfung nennt genau, was fehlt');
    T::same(true, $run($update . 'echo json_encode($r->run()["success"]);'), 'Datenbank-Update ohne Fehler');
    $names = static fn (array $all): array => array_map(static fn (array $part): array => array_map(static fn (array $row): array => array_diff_key($row, ['pos' => 1]), array_values($part)), $all);
    $sorted = static function (array $all): array {
        usort($all[0], static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $all;
    };
    T::same($sorted($names($fresh)), $sorted($names($structure())), 'danach vollständig');
});

T::run('Eindeutige Schlüssel', static function () use ($pdo, $insert, $rule): void {
    $fails = static function (Closure $work): bool {
        try {
            $work();
        } catch (PDOException $e) {
            return (int) $e->errorInfo[1] === 1062;
        }

        return false;
    };
    $id = $rule();
    $access = $insert('access_rules', ['name' => 'Mitglieder', 'created_at' => '2027-01-01 10:00:00', 'updated_at' => '2027-01-01 10:00:00']);
    $insert('access_rule_conditions', ['rule_id' => $access, 'kind' => 'login']);
    $insert('role_content_rule_categories', ['rule_id' => $id, 'category_id' => 7]);
    T::same([true, false, true, true, true], [
        $fails(static fn () => $rule()),
        $fails(static fn () => $rule(['content_type' => 'page'])),
        $fails(static fn () => $insert('role_content_rule_categories', ['rule_id' => $id, 'category_id' => 7])),
        $fails(static fn () => $insert('access_rules', ['name' => 'Mitglieder', 'created_at' => '2027-01-01 10:00:00', 'updated_at' => '2027-01-01 10:00:00'])),
        $fails(static fn () => $insert('access_rule_conditions', ['rule_id' => $access, 'kind' => 'login'])),
    ], 'Name je Rolle und Typ, Kategorie je Regel, Name der Zugriffsregel, Bedingung je Regel');
    foreach (V37_TABLES as $table) {
        $pdo->exec("DELETE FROM cms_{$table}");
    }
});

T::run('T461-99 Merker passen nicht: Alarm, das Datenbank-Update setzt sie neu', static function () use ($pdo, $run, $rule, $flag, $update, $insert): void {
    $state = $update . '$check = CMS\Services\Alerts\Sources\RuleFlagCheck::create($db); $got = $check->run(CMS\Services\Alerts\AlertService::instance());
        echo json_encode([$r->missingSchemaElements(), $got["content.rule_flags"], (int) $db->get_var("SELECT COUNT(*) FROM {$db->getPrefix()}alert_state WHERE alert_key = \'content.rule_flags\' AND resolved_at IS NULL AND severity = \'critical\'")]);';
    $first = $run($state);
    T::same([[], 0], [$first[0], $first[2]], 'ohne Regeln stimmt alles');
    $id = $rule();
    $second = $run($state);
    T::same(['option:' . RuleFlags::AREA_RULES], $second[0], 'Regel ohne Merker: das Datenbank-Update steht aus');
    T::check($second[1] !== $first[1] && $second[2] === 1, 'Alarm ausgelöst', (string) json_encode([$first, $second]));
    T::same(true, $run($update . 'echo json_encode($r->run()["success"]);'), 'Datenbank-Update');
    T::same(['1', [], $first[1], 0], [$flag(RuleFlags::AREA_RULES), ...$run($state)], 'Merker an, Alarm beendet');
    $pdo->exec("DELETE FROM cms_role_content_rules WHERE id = {$id}");
    $run($update . 'echo json_encode($r->run()["success"]);');
    T::same('0', $flag(RuleFlags::AREA_RULES), 'ohne Regel wieder aus');
    $post = $insert('posts', ['title' => 'Verweis', 'slug' => 'verweis-37', 'content' => '', 'status' => 'draft', 'author_id' => 1, 'access_rule_id' => 99]);
    $run($update . 'echo json_encode($r->run()["success"]);');
    T::same(['1', 99], [$flag(RuleFlags::ACCESS_RULES), (int) $pdo->query("SELECT access_rule_id FROM cms_posts WHERE id = {$post}")->fetchColumn()], 'ein Verweis auf eine fehlende Regel hält den Merker an und bleibt stehen');
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$post}");
    $run($update . 'echo json_encode($r->run()["success"]);');
    T::same('0', $flag(RuleFlags::ACCESS_RULES), 'ohne Verweis wieder aus');
});

T::run('Große Tabellen: erst im Datenbank-Update', static function () use ($site, $pdo, $run, $drop, $structure, $marker, $clearCache): void {
    $admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $pages = static fn (): array => [$site->request('/admin/posts', $admin)['status'], $site->request('/admin/pages', $admin)['status']];
    $pages();
    $fresh = $structure(); // nach den Aufrufen: Manche Tabelle entsteht erst mit ihrer Seite.
    $drop();
    $digits = '(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, status, author_id) SELECT 'X', CONCAT('viele-', a.n, b.n, c.n, d.n), '', 'draft', 1 FROM {$digits} a, {$digits} b, {$digits} c, {$digits} d LIMIT " . (SchemaV29::REQUEST_ROW_LIMIT + 1));
    $pdo->query('ANALYZE TABLE cms_posts')->fetchAll();
    $marker('v36');
    $clearCache();
    $log = strlen($site->logs());
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die Website lädt');
    T::check(!preg_match('/access_rule|role_content_rule/', substr($site->logs(), $log)), 'ohne Fehler im Protokoll', substr($site->logs(), $log));
    T::same([200, 200], $pages(), 'die Verwaltung auch');
    $result = $run('$db = CMS\Database::instance(); echo json_encode([CMS\Services\Schema\SchemaV37::migrate($db, false), CMS\Services\Schema\SchemaV37::migrate($db, true), CMS\Services\Schema\SchemaV37::migrate($db, true)]);');
    T::same([['posts.access_rule_id' => 'deferred'], ['posts.access_rule_id' => 'done', 'posts.idx_posts_access_rule' => 'done'], []], $result, 'im Aufruf der Website aufgeschoben, im Update ergänzt');
    $run('echo json_encode(CMS\Services\Schema\SchemaV38::migrate(CMS\Database::instance(), true));'); // Die Spalten von v38 folgen in einem eigenen Schritt.
    $pdo->exec("DELETE FROM cms_posts WHERE slug LIKE 'viele-%'");
    T::same($fresh, $structure(), 'vollständige Struktur');
});

T::run('T461-95 Vor dem Datenbank-Update: Website und Verwaltung wie in 4.6.0', static function () use ($site, $drop, $structure, $run, $update): void {
    $admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $paths = ['/', '/alt-37', '/blog', '/login', '/sitemap.xml', '/feed', '/search?q=alt', '/member', '/admin', '/admin/posts', '/admin/posts?action=edit&id=1', '/admin/pages', '/admin/post-categories', '/admin/roles', '/admin/content-reviews', '/admin/accessibility-report', '/admin/trash'];
    $pages = static fn (): array => array_combine($paths, array_map(static fn (string $path): int => $site->request($path, $admin)['status'], $paths));
    $before = $pages();
    $fresh = $structure();
    $drop();
    T::same($before, $pages(), 'dieselben Antworten ohne Tabellen und Spalten');
    T::same([], array_filter($before, static fn (int $status): bool => $status >= 500), 'nirgends ein Fehler 500');
    T::same([true, 0], $run('$a = CMS\Services\Content\Access\RightsActor::forRole("editor", 5); $s = CMS\Services\Content\Access\RightsSubject::load("post", 1);
        echo json_encode([CMS\Services\Content\Access\ContentRights::decide($a, "edit", $s)->allowed, count(CMS\Services\Content\Access\ContentRuleRepository::getInstance()->all())]);'), 'Rechte ohne Regeln');
    T::same(true, $run($update . 'echo json_encode($r->run()["success"]);'), 'Datenbank-Update');
    T::same($fresh, $structure(), 'wieder dieselbe Struktur');
});

T::run('S461-22 Sicherung: v37 vollständig, v36 eingespielt', static function () use ($site, $pdo, $run, $drop, $structure, $clearCache, $marker, $stored, $rule, $insert, $flag, $update): void {
    $backup = static fn (): string => (string) ($run('$r = CMS\Services\BackupService::getInstance()->createStandaloneDatabaseBackup(); echo json_encode($r["name"] ?? "");'));
    $restore = static fn (string $name): mixed => $run('echo json_encode(!empty(CMS\Services\BackupService::getInstance()->restoreBackup(' . var_export($name, true) . ')["success"]));');
    $rows = static fn (): array => array_map(static fn (string $table): array => $pdo->query("SELECT * FROM cms_{$table} ORDER BY 1, 2")->fetchAll(), V37_TABLES);
    $fresh = $structure();
    $drop();
    $marker('v36');
    $older = $backup();
    $run($update . 'echo json_encode($r->run()["success"]);');

    $category = (int) $pdo->query("SELECT id FROM cms_post_categories WHERE slug = 'news-37'")->fetchColumn();
    $new = $insert('post_categories', ['name' => 'Neu', 'slug' => 'neu-37']);
    $keep = $rule();
    $insert('role_content_rule_categories', ['rule_id' => $keep, 'category_id' => $category]);
    $insert('role_content_rule_categories', ['rule_id' => $keep, 'category_id' => $new]);
    $rule(['content_type' => 'gibt_es_nicht', 'name' => 'Typ']);
    $rule(['role' => 'rolle-weg', 'name' => 'Rolle']);
    $access = $insert('access_rules', ['name' => 'Mitglieder', 'created_at' => '2027-01-01 10:00:00', 'updated_at' => '2027-01-01 10:00:00']);
    $insert('access_rule_conditions', ['rule_id' => $access, 'kind' => 'login']);
    $pdo->exec("UPDATE cms_posts SET access_rule_id = {$access} WHERE slug = 'alt-37'");
    $run('CMS\Services\Content\Access\RuleFlags::recount(CMS\Database::instance()); echo json_encode(true);');
    $saved = $rows();
    $current = $backup();
    foreach (V37_TABLES as $table) {
        $pdo->exec("DELETE FROM cms_{$table}");
    }
    T::same([true, $saved], [$restore($current), $rows()], 'Sicherung von v37: Regeln und Bedingungen kommen zurück');
    T::same([$access, '1', '1'], [(int) $pdo->query("SELECT access_rule_id FROM cms_posts WHERE slug = 'alt-37'")->fetchColumn(), $flag(RuleFlags::AREA_RULES), $flag(RuleFlags::ACCESS_RULES)], 'Verweis und Merker auch');

    T::same(true, $restore($older), 'Sicherung von v36 eingespielt');
    $clearCache();
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die Website lädt');
    T::same([$fresh, SchemaManager::SCHEMA_VERSION], [$structure(), $stored()], 'danach vollständige Struktur und aktuelle Marke');
    T::same([[[$keep, 'editor']], [[$keep, $category]]], [
        $pdo->query('SELECT id, role FROM cms_role_content_rules')->fetchAll(PDO::FETCH_NUM),
        $pdo->query('SELECT rule_id, category_id FROM cms_role_content_rule_categories')->fetchAll(PDO::FETCH_NUM),
    ], 'Regeln für fehlende Rollen und Typen sowie Zuordnungen zu fehlenden Kategorien sind entfernt');
    T::same(['1', '1'], [$flag(RuleFlags::AREA_RULES), $flag(RuleFlags::ACCESS_RULES)], 'die Merker folgen den Tabellen');
    T::same([], $run($update . 'echo json_encode($r->missingSchemaElements());'), 'nichts fehlt');
});

T::run('Recht content.editors', static function () use ($run): void {
    T::same([true, [], true], $run('$all = ["editor", "author", "member", "moderator", "subscriber", "contributor"];
        echo json_encode([cms_load_role_capabilities("admin")["content.editors"] ?? false, array_values(array_filter($all, static fn (string $role): bool => !empty(cms_load_role_capabilities($role)["content.editors"]))),
        in_array("content.editors", (new ReflectionClass(CMS\Services\UserService::class))->getConstant("REGISTRATION_BLOCKED_CAPABILITIES"), true)]);'), 'nur Admins haben es; für die Registrierung gesperrt');
});

T::run('Update von v25 in einem Lauf', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored, $drop): void {
    $fresh = $structure();
    $drop();
    $marker('v25');
    $clearCache();
    T::same(200, $site->request('/')['status'], 'die Website lädt');
    T::same([$fresh, SchemaManager::SCHEMA_VERSION], [$structure(), $stored()], 'vollständige Struktur und aktuelle Marke');
    T::check(preg_match('/PHP (Fatal error|Warning|Deprecated)|Uncaught/', $site->logs()) !== 1, 'Server-Protokoll ohne PHP-Fehler', substr($site->logs(), -1500));
});

$site->stop();
T::finish('schema-v37');
