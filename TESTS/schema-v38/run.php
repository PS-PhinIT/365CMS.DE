<?php
/**
 * Schema v38 (Release 4.6.2; T462-01, T462-02, T462-46): Tabelle `trial_uses`, Zeitangabe an den Inhalten, Beginn und Pause der Abos,
 * Zuordnung des Pakets an Gruppen, Testtage. Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: Neuinstallation und Update eines v37-Stands ergeben
 * dieselbe Struktur, auch gegen SubscriptionManager::createTables() und aus einem abgebrochenen Update; ein zweiter Lauf ändert nichts,
 * vor dem Datenbank-Update arbeitet alles wie in 4.6.1, eine Sicherung von v37 lässt sich einspielen.
 *
 * Aufruf: php TESTS/schema-v38/run.php [-v]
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
use CMS\Services\Schema\SchemaV29;
use CMS\Services\Schema\SchemaV38;

T::$verbose = in_array('-v', $argv ?? [], true);
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
/** Alle neuen Elemente so, wie die Integritätsprüfung sie nennt. */
const V38_ELEMENTS = [
    'column:content_entries.access_after_days', 'column:content_entries.access_for_days',
    'column:pages.access_after_days', 'column:pages.access_for_days',
    'column:posts.access_after_days', 'column:posts.access_for_days',
    'column:subscription_plans.trial_days', 'column:user_groups.plan_since',
    'column:user_subscriptions.access_since', 'column:user_subscriptions.paused_at',
    'index:user_subscriptions.idx_plan_since', 'table:trial_uses',
];

T::run('Definitionen', static function () use ($queries): void {
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '38', '>='), 'Marke ist mindestens v38');
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
    T::check(count($queries) >= 159, 'mindestens 159 Tabellen', (string) count($queries));
    T::same(['trial_uses'], SchemaManager::FEATURE_TABLES_V38, 'eine Tabelle');
    foreach (SchemaV38::COLUMNS as $table => $columns) {
        preg_match_all('/^\s+([a-z0-9_]+) ([A-Z].*?),?$/m', $queries[$table], $found);
        T::same($columns, array_slice(array_combine($found[1], $found[2]), -count($columns)), "{$table}: dieselben Spalten am Ende");
        T::same([], array_diff(array_keys($columns), SchemaManager::REQUIRED_COLUMNS[$table] ?? []), "{$table}: Integritätsprüfung kennt sie");
    }
    foreach (SchemaV38::INDEXES as $table => $indexes) {
        foreach ($indexes as $index => $fields) {
            T::check(str_contains($queries[$table], $index . ' (' . implode(', ', $fields) . ')') && (SchemaManager::REQUIRED_INDEXES[$table][$index] ?? null) === $fields, "{$table}.{$index}: in CREATE und Integritätsprüfung");
        }
    }
    preg_match_all('/^\s+([a-z0-9_]+) [A-Z]/m', $queries['trial_uses'], $found);
    T::same($found[1], SchemaManager::REQUIRED_COLUMNS['trial_uses'], 'trial_uses: alle Spalten in der Integritätsprüfung');
});

T::run('Listen an den übrigen Stellen', static function (): void {
    $source = static fn (string $file): string => (string) file_get_contents(ABSPATH . $file);
    T::check(str_contains($source('core/DatabaseUpdateRunner.php'), 'FEATURE_TABLES_V38') && str_contains($source('core/MigrationManager.php'), 'SchemaV38::migrate('), 'Datenbank-Update und Migration');
    T::check(str_contains($source('core/Services/SystemService.php'), "'trial_uses'") && str_contains($source('core/Services/Media/MediaReferenceRewriter.php'), "'trial_uses'"), 'Systemstatus und Medienverweise');
    $local = \CMS\Services\SiteTimeZone::LOCAL_COLUMNS;
    T::same([['closed_at', 'converted_at', 'ends_at', 'reminded_at', 'started_at'], ['plan_since'], []], [$local['trial_uses'] ?? null, $local['user_groups'] ?? null, array_diff(['access_since', 'paused_at'], $local['user_subscriptions'] ?? [])], 'Ortszeiten werden umgerechnet');
});

T::run('Dokumentation', static function () use ($repo, $queries): void {
    $doc = (string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)') && str_contains($doc, '#### Schema v38 (4.6.2)'), 'DATABASE-SCHEMA.md nennt Tabellenzahl und v38');
    foreach (['trial_uses', ...array_keys(SchemaV38::COLUMNS)] as $table) {
        preg_match('/^\| `' . $table . '` \|([^|]*)\|/m', $doc, $row);
        preg_match_all('/^\s+([a-z0-9_]+) [A-Z]/m', $queries[$table], $names);
        T::same(implode(', ', $names[1]), trim($row[1] ?? ''), "{$table}: Tabellenzeile nennt alle Spalten");
    }
});
if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('schemav38');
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
/** Stand vor dem Datenbank-Update. */
$drop = static function () use ($pdo): void {
    $pdo->exec('DROP TABLE cms_trial_uses');
    $pdo->exec('ALTER TABLE cms_user_subscriptions DROP INDEX idx_plan_since');
    foreach (SchemaV38::COLUMNS as $table => $columns) {
        $pdo->exec("ALTER TABLE cms_{$table} " . implode(', ', array_map(static fn (string $column): string => "DROP COLUMN {$column}", array_keys($columns))));
    }
};
$insert = static function (string $table, array $values) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$update = '$db = CMS\Database::instance(); $r = new CMS\DatabaseUpdateRunner($db); ';
$missing = static function () use ($run, $update): array {
    $found = $run($update . 'echo json_encode($r->missingSchemaElements());');
    sort($found);

    return $found;
};
$trial = static fn (array $values = []): int => $insert('trial_uses', $values + ['plan_id' => 1, 'started_at' => '2027-01-01 10:00:00', 'ends_at' => '2027-01-15 10:00:00']);
$names = static function (array $all): array { // ohne Reihenfolge der Spalten
    $all[0] = array_map(static fn (array $row): array => array_diff_key($row, ['pos' => 1]), $all[0]);
    usort($all[0], static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

    return $all;
};

T::run('T462-01 Neuinstallation und Update von v37', static function () use ($site, $pdo, $structure, $clearCache, $marker, $stored, $run, $one, $drop, $insert, $update, $missing): void {
    $site->request('/');
    $fresh = $structure();
    T::same([SchemaManager::SCHEMA_VERSION, 0], [$stored(), (int) $one('SELECT COUNT(*) FROM cms_trial_uses')], 'Neuinstallation: aktuelle Marke, keine Testphasen');

    $plan = $insert('subscription_plans', ['name' => 'Gold', 'slug' => 'gold-38', 'price_monthly' => '9.90']);
    $ids = [
        'posts' => $insert('posts', ['title' => 'Alt', 'slug' => 'alt-38', 'content' => '', 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']),
        'pages' => $insert('pages', ['title' => 'Alt', 'slug' => 'alt-seite-38', 'content' => '', 'status' => 'published', 'author_id' => 1, 'updated_at' => '2026-12-01 10:00:00']),
        'subscription_plans' => $plan,
        'user_groups' => $insert('user_groups', ['name' => 'Team', 'slug' => 'team-38', 'plan_id' => $plan, 'updated_at' => '2026-12-01 10:00:00']),
        'user_subscriptions' => $insert('user_subscriptions', ['user_id' => 1, 'plan_id' => $plan, 'status' => 'active', 'start_date' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']),
    ];
    $insert('user_subscriptions', ['user_id' => 1, 'plan_id' => $plan, 'status' => 'trial', 'start_date' => '2026-01-01 10:00:00', 'end_date' => '2026-01-15 10:00:00']);
    $insert('user_subscriptions', ['user_id' => 1, 'plan_id' => $plan, 'status' => 'suspended', 'start_date' => '2026-01-01 10:00:00']);
    $drop();
    $rows = static function () use ($pdo, $ids): array {
        $all = [];
        foreach ($ids as $table => $id) {
            $all[$table] = $pdo->query("SELECT * FROM cms_{$table} WHERE id = {$id}")->fetch();
            ksort($all[$table]);
        }
        $all['rest'] = $pdo->query("SELECT status, start_date, end_date FROM cms_user_subscriptions ORDER BY id")->fetchAll();

        return $all;
    };
    $before = $rows();
    $settings = $one('SELECT COUNT(*) FROM cms_settings');
    $marker('v37');
    $clearCache();
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die ersten Aufrufe nach dem Update laden');
    T::same($fresh, $structure(), 'Struktur nach dem Update wie bei der Neuinstallation');
    T::same([SchemaManager::SCHEMA_VERSION, $settings], [$stored(), $one('SELECT COUNT(*) FROM cms_settings')], 'Marke gehoben, keine neuen Einstellungen');
    foreach (SchemaV38::COLUMNS as $table => $columns) {
        if (isset($before[$table])) {
            $before[$table] += array_fill_keys(array_keys($columns), $table === 'subscription_plans' ? 0 : null);
            ksort($before[$table]);
        }
    }
    T::same($before, $rows(), 'vorhandene Inhalte, Abos, Gruppen und Pakete unverändert, ohne Zeitangabe und ohne Testtage');

    $again = $update . '$runs = [CMS\Services\Schema\SchemaV38::migrate($db, false), CMS\Services\Schema\SchemaV38::migrate($db, true)];
        $missing = $r->missingSchemaElements(); $result = $r->run(); $status = $r->getStatus();
        echo json_encode([$runs, $missing, $result["success"], $status["schema_update_required"], $status["schema_missing"]]);';
    T::same([[[], []], [], true, false, []], $run($again), 'zweiter Lauf ändert nichts');
    T::same($fresh, $structure(), 'Struktur unverändert');

    $drop();
    T::same(V38_ELEMENTS, $missing(), 'die Integritätsprüfung nennt jedes neue Element');
    T::same(true, $run($update . 'echo json_encode($r->run()["success"]);'), 'Datenbank-Update ohne Fehler');
    T::same($fresh, $structure(), 'danach vollständig');
});

T::run('T462-01 Abgebrochenes Update: Jeder Zwischenstand wird vollständig', static function () use ($site, $pdo, $structure, $names, $drop, $run, $update, $marker, $clearCache, $queries): void {
    $fresh = $structure();
    $steps = [];
    foreach (SchemaV38::COLUMNS as $table => $columns) {
        foreach ($columns as $column => $definition) {
            $steps[] = "ALTER TABLE cms_{$table} ADD COLUMN {$column} {$definition}";
        }
    }
    array_unshift($steps, $queries['trial_uses']);
    $steps[] = 'ALTER TABLE cms_user_subscriptions ADD INDEX idx_plan_since (plan_id, status, access_since)';
    foreach ([1, 2, 4, 8, 10, count($steps) - 1] as $i => $done) {
        $drop();
        foreach (array_slice($steps, 0, $done) as $step) {
            $pdo->exec($step);
        }
        if ($i % 2 === 0) {
            $marker('v37');
            $clearCache();
            T::same(200, $site->request('/')['status'], "nach {$done} Schritten: die Website lädt");
        } else {
            T::same(true, $run($update . 'echo json_encode($r->run()["success"]);'), "nach {$done} Schritten: Datenbank-Update");
        }
        T::same($fresh, $structure(), "nach {$done} Schritten: vollständige Struktur");
    }
    // Einzelne Spalten, die nicht am Ende fehlen, kommen ebenfalls zurück.
    $pdo->exec('ALTER TABLE cms_user_subscriptions DROP COLUMN access_since');
    $pdo->exec('ALTER TABLE cms_trial_uses DROP COLUMN reminded_at, DROP INDEX idx_trial_uses_open');
    T::same(true, $run($update . 'echo json_encode($r->run()["success"]);'), 'Datenbank-Update');
    T::same($names($fresh)[0], $names($structure())[0], 'alle Spalten wieder da');
    T::same([], $run($update . 'echo json_encode($r->missingSchemaElements());'), 'nichts fehlt');
    $drop();
    T::same(true, $run($update . 'echo json_encode($r->run()["success"]);'), 'Ausgangsstand');
    T::same($fresh, $structure(), 'wie zuvor');
});

T::run('T462-02 Tabellen aus SubscriptionManager::createTables()', static function () use ($pdo, $run, $insert, $one): void {
    $tables = ['user_group_members', 'user_subscriptions', 'user_groups', 'subscription_usage', 'subscription_plans'];
    $keep = [];
    foreach ($tables as $table) {
        $pdo->exec("RENAME TABLE cms_{$table} TO alt_{$table}");
    }
    $result = $run('$db = CMS\Database::instance(); $m = CMS\SubscriptionManager::instance(); $m->createTables();
        $missing = []; foreach (CMS\Services\Schema\SchemaV38::COLUMNS as $table => $columns) { foreach (array_keys($columns) as $column) { if (!$db->columnExists($db->getPrefix() . $table, $column)) { $missing[] = $table . "." . $column; } } }
        $r = new CMS\DatabaseUpdateRunner($db); $r->run();
        $db->insert("subscription_plans", ["name" => "Neu", "slug" => "neu-38", "price_monthly" => 5]);
        $ok = $m->assignSubscription(1, (int) $db->get_var("SELECT id FROM {$db->getPrefix()}subscription_plans LIMIT 1"));
        $m->createTables();
        echo json_encode([$missing, $ok, $m->getUserSubscription(1)->status ?? null, count(CMS\Services\Access\Membership::forUser(1)), CMS\Services\Schema\SchemaV38::migrate($db, true)]);');
    T::same([[], true, 'active', 1, []], $result, 'die neuen Spalten sind da, Zuweisen und Lesen arbeiten');
    T::check($one('SELECT access_since FROM cms_user_subscriptions LIMIT 1') !== null, 'der Beginn steht in der neuen Zeile');
    foreach (array_reverse($tables) as $table) {
        $keep[] = $table;
    }
    foreach ($tables as $table) {
        $pdo->exec("DROP TABLE cms_{$table}");
    }
    foreach ($keep as $table) {
        $pdo->exec("RENAME TABLE alt_{$table} TO cms_{$table}");
    }
});

T::run('T462-46 Eindeutige Schlüssel von trial_uses', static function () use ($pdo, $trial, $one): void {
    $fails = static function (Closure $work): bool {
        try {
            $work();
        } catch (PDOException $e) {
            return (int) $e->errorInfo[1] === 1062;
        }

        return false;
    };
    $key = hash('sha256', 'a');
    $trial(['person_key' => $key, 'user_id' => 5]);
    T::same([true, true, false, false, false], [
        $fails(static fn () => $trial(['person_key' => $key, 'user_id' => 6])),
        $fails(static fn () => $trial(['person_key' => hash('sha256', 'b'), 'user_id' => 5])),
        $fails(static fn () => $trial(['person_key' => hash('sha256', 'c'), 'user_id' => 7])),
        $fails(static fn () => $trial()),
        $fails(static fn () => $trial()),
    ], 'ein Postfach und ein Konto nur einmal; geleerte Zeilen stören nicht');
    T::same(4, (int) $one('SELECT COUNT(*) FROM cms_trial_uses'), 'Zeilen');
    $pdo->exec('DELETE FROM cms_trial_uses');
});

T::run('Große Tabellen: erst im Datenbank-Update', static function () use ($site, $pdo, $run, $drop, $structure, $marker, $clearCache): void {
    $admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $paths = ['/admin/posts', '/admin/pages', '/admin/packages', '/admin/orders', '/admin/groups', '/admin/users', '/member', '/member/subscription'];
    $pages = static fn (): array => array_map(static fn (string $path): int => $site->request($path, $admin)['status'], $paths);
    $before = $pages();
    $fresh = $structure(); // nach den Aufrufen: Manche Tabelle entsteht erst mit ihrer Seite.
    $drop();
    $digits = '(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
    $limit = SchemaV29::REQUEST_ROW_LIMIT + 1;
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, status, author_id) SELECT 'X', CONCAT('viele-', a.n, b.n, c.n, d.n), '', 'draft', 1 FROM {$digits} a, {$digits} b, {$digits} c, {$digits} d LIMIT {$limit}");
    $pdo->exec("INSERT INTO cms_user_subscriptions (user_id, plan_id, status, start_date, end_date) SELECT 99999, 1, 'expired', '2020-01-01', '2020-02-01' FROM {$digits} a, {$digits} b, {$digits} c, {$digits} d LIMIT {$limit}");
    $pdo->query('ANALYZE TABLE cms_posts, cms_user_subscriptions')->fetchAll();
    $marker('v37');
    $clearCache();
    $log = strlen($site->logs());
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die Website lädt');
    T::same($before, $pages(), 'Verwaltung und Mitgliederbereich auch');
    T::check(!preg_match('/access_since|paused_at|access_after_days|plan_since|trial_/', substr($site->logs(), $log)), 'ohne Fehler im Protokoll', substr($site->logs(), $log));
    $result = $run('$db = CMS\Database::instance(); echo json_encode([CMS\Services\Schema\SchemaV38::migrate($db, false), CMS\Services\Schema\SchemaV38::migrate($db, true), CMS\Services\Schema\SchemaV38::migrate($db, true)]);');
    $big = ['posts.access_after_days', 'posts.access_for_days', 'user_subscriptions.access_since', 'user_subscriptions.paused_at'];
    T::same([array_fill_keys($big, 'deferred'), array_fill_keys([...$big, 'user_subscriptions.idx_plan_since'], 'done'), []], $result, 'im Aufruf der Website aufgeschoben, im Update ergänzt');
    $pdo->exec("DELETE FROM cms_posts WHERE slug LIKE 'viele-%'");
    $pdo->exec('DELETE FROM cms_user_subscriptions WHERE user_id = 99999');
    T::same($fresh, $structure(), 'vollständige Struktur');
});

T::run('Vor dem Datenbank-Update: Website, Verwaltung und Abos wie in 4.6.1', static function () use ($site, $drop, $structure, $run, $update): void {
    $admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $paths = ['/', '/alt-38', '/alt-seite-38', '/blog', '/login', '/register', '/sitemap.xml', '/feed', '/search?q=alt', '/member', '/member/subscription', '/member/profile', '/admin', '/admin/posts', '/admin/posts?action=edit&id=1', '/admin/pages', '/admin/pages?action=edit&id=1', '/admin/packages', '/admin/orders', '/admin/groups', '/admin/users', '/admin/content-access', '/admin/trash', '/admin/data-requests'];
    $pages = static fn (): array => array_combine($paths, array_map(static fn (string $path): int => $site->request($path, $admin)['status'], $paths));
    $before = $pages();
    $fresh = $structure();
    $drop();
    $log = strlen($site->logs());
    T::same($before, $pages(), 'dieselben Antworten ohne Tabelle und Spalten');
    T::same([], array_filter($before, static fn (int $status): bool => $status >= 500), 'nirgends ein Fehler 500');
    T::check(!preg_match('/access_since|paused_at|access_after_days|access_for_days|plan_since|trial_/', substr($site->logs(), $log)), 'ohne Fehler im Protokoll', substr($site->logs(), $log, 1500));
    $work = '$db = CMS\Database::instance(); $m = CMS\SubscriptionManager::instance(); $p = $db->getPrefix(); $plan = (int) $db->get_var("SELECT id FROM {$p}subscription_plans WHERE slug = \'gold-38\'");
        $db->execute("DELETE FROM {$p}user_subscriptions WHERE user_id = 1");
        $first = $m->assignSubscription(1, $plan, "monthly"); $second = $m->assignSubscription(1, $plan, "yearly");
        $id = (int) $m->getUserSubscription(1)->subscription_id;
        $pause = $m->pauseSubscription($id)["success"] ?? null;
        $open = CMS\Services\Access\Membership::forUser(1);
        $end = $m->endSubscription($id)["success"];
        echo json_encode([$first, $second, $pause, count($open), $end, $m->getUserSubscription(1)->status ?? null, (int) $db->get_var("SELECT COUNT(*) FROM {$p}user_subscriptions WHERE user_id = 1")]);';
    T::same([true, true, false, 1, true, null, 2], $run($work), 'Zuweisen, Wechseln und Beenden arbeiten; eine Pause wird abgelehnt');
    T::same(true, $run($update . 'echo json_encode($r->run()["success"]);'), 'Datenbank-Update');
    T::same($fresh, $structure(), 'wieder dieselbe Struktur');
});

T::run('Sicherung: v38 vollständig, v37 eingespielt', static function () use ($site, $pdo, $run, $drop, $structure, $clearCache, $marker, $stored, $insert, $trial, $one, $update): void {
    $backup = static fn (): string => (string) ($run('$r = CMS\Services\BackupService::getInstance()->createStandaloneDatabaseBackup(); echo json_encode($r["name"] ?? "");'));
    $restore = static fn (string $name): mixed => $run('echo json_encode(!empty(CMS\Services\BackupService::getInstance()->restoreBackup(' . var_export($name, true) . ')["success"]));');
    $fresh = $structure();
    $old = $insert('user_subscriptions', ['user_id' => 1, 'plan_id' => 1, 'status' => 'trial', 'start_date' => '2027-01-01 10:00:00', 'end_date' => '2027-01-15 10:00:00']);
    $drop();
    $marker('v37');
    $older = $backup();
    $run($update . 'echo json_encode($r->run()["success"]);');

    $user = $insert('users', ['username' => 'neu38', 'email' => 'neu38@example.test', 'password' => 'x', 'display_name' => 'Neu']);
    $new = $insert('user_subscriptions', ['user_id' => $user, 'plan_id' => 1, 'status' => 'trial', 'start_date' => '2027-01-01 10:00:00', 'access_since' => '2026-11-01 10:00:00', 'paused_at' => '2027-01-02 10:00:00']);
    $trial(['person_key' => hash('sha256', 'alt'), 'user_id' => 1, 'subscription_id' => $old]);
    $trial(['person_key' => hash('sha256', 'neu'), 'user_id' => $user, 'subscription_id' => $new]);
    $pdo->exec("UPDATE cms_posts SET access_after_days = 7, access_for_days = 30 WHERE slug = 'alt-38'");
    $pdo->exec("UPDATE cms_subscription_plans SET trial_days = 14 WHERE slug = 'gold-38'");
    $pdo->exec("UPDATE cms_user_groups SET plan_since = '2026-12-24 08:00:00' WHERE slug = 'team-38'");
    $state = static fn (): array => [
        $pdo->query('SELECT * FROM cms_trial_uses ORDER BY id')->fetchAll(), $pdo->query('SELECT id, access_since, paused_at FROM cms_user_subscriptions ORDER BY id')->fetchAll(),
        $one("SELECT CONCAT(access_after_days, '/', access_for_days) FROM cms_posts WHERE slug = 'alt-38'"), $one("SELECT trial_days FROM cms_subscription_plans WHERE slug = 'gold-38'"), $one("SELECT plan_since FROM cms_user_groups WHERE slug = 'team-38'"),
    ];
    $saved = $state();
    $current = $backup();
    $pdo->exec('DELETE FROM cms_trial_uses');
    $pdo->exec('UPDATE cms_user_subscriptions SET access_since = NULL, paused_at = NULL');
    $pdo->exec('UPDATE cms_posts SET access_after_days = NULL, access_for_days = NULL');
    T::same([true, $saved], [$restore($current), $state()], 'Sicherung von v38: Testphasen, Beginn, Pause, Zeitangabe und Testtage kommen zurück');

    T::same(true, $restore($older), 'Sicherung von v37 eingespielt');
    $clearCache();
    T::same([200, 200], [$site->request('/')['status'], $site->request('/')['status']], 'die Website lädt');
    T::same([$fresh, SchemaManager::SCHEMA_VERSION], [$structure(), $stored()], 'danach vollständige Struktur und aktuelle Marke');
    $left = $pdo->query('SELECT person_key, user_id, subscription_id, closed_at IS NULL AS open FROM cms_trial_uses ORDER BY id')->fetchAll();
    T::same([
        ['person_key' => hash('sha256', 'alt'), 'user_id' => 1, 'subscription_id' => $old, 'open' => 1],
        ['person_key' => hash('sha256', 'neu'), 'user_id' => null, 'subscription_id' => null, 'open' => 0],
    ], $left, 'Verweise auf fehlende Konten sind gelöst, der Prüfwert des Postfachs bleibt');
    T::same([], $run($update . 'echo json_encode($r->missingSchemaElements());'), 'nichts fehlt');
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
T::finish('schema-v38');
