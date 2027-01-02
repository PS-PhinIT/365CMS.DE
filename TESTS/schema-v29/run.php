<?php
/**
 * Schema v29 (Release 4.3.6, AP-436-23): Tabellen `spam_blacklist` und `monitoring_trends` im Kernschema (RACE-06, REFS-25),
 * Indizes für Autorenarchiv, Kommentarliste und Tag-Archiv, Spalte `post_tag_rel.sort_at` und die Datenübernahmen von
 * Services\Schema\SchemaV29 (published_at, Legacy-Schlagwörter, sort_at, Besucherschlüssel statt Sitzungskennung, PRIV-01).
 *
 * Ohne Datenbank: Definitionen, Integritätslisten, Einbindung (MigrationManager, ensureFeatureSchema, DatabaseUpdateRunner),
 * VisitorKey und die Zerlegung der Legacy-Schlagwörter.
 * Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER (MariaDB oder MySQL 8.0): Neuinstallation v29, Update vom ausgelieferten Paket 4.3.5
 * (Schema v28) mit Bestandsdaten, große Tabellen (Aufschub im Web-Request, Nachholen im Datenbank-Update), Idempotenz, und
 * die Fehlerprotokoll-Prüfung für fehlende Tabellen (RACE-06, REFS-25). Datenbanken heißen `<präfix><pid>_…` (Standard `cmsv29`,
 * sonst CMS_TEST_DB_PREFIX) und werden am Ende entfernt.
 *
 * Aufruf: php TESTS/schema-v29/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';
require_once dirname(__DIR__) . '/schema-v27/lib.php';
T::$verbose = in_array('-v', $argv ?? [], true);

$repo = dirname(__DIR__, 2);
$root = $repo . '/CMS/';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root);
}
foreach (['AUTH_KEY' => str_repeat('a', 64), 'SECURE_AUTH_KEY' => str_repeat('b', 64)] as $name => $value) {
    define($name, $value);
}
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = $root . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

use CMS\SchemaManager;
use CMS\Services\Content\PostTags;
use CMS\Services\Schema\SchemaV29;
use CMS\Services\VisitorKey;

$src = static fn (string $file): string => str_replace("\r\n", "\n", (string) file_get_contents($root . $file));
$queries = SchemaManager::getSchemaQueries('cms_', 'utf8mb4');

T::run('Versionsstand', static function () use ($src): void {
    T::check(version_compare(substr(SchemaManager::SCHEMA_VERSION, 1), '29', '>='), 'SchemaManager::SCHEMA_VERSION ist v29 (4.3.6) oder neuer');
    T::same(SchemaManager::SCHEMA_VERSION, \CMS\MigrationManager::SCHEMA_VERSION, 'MigrationManager nennt dieselbe Marke');
});

T::run('Neue Tabellen spam_blacklist und monitoring_trends (RACE-06, REFS-25)', static function () use ($queries): void {
    T::same(['spam_blacklist', 'monitoring_trends'], SchemaManager::FEATURE_TABLES_V29, 'FEATURE_TABLES_V29 enthält genau die zwei Tabellen');
    // Seit 4.4.0 (v30) folgen custom_field_groups und custom_fields (Suite schema-v30), seit 4.5.0 (v31) content_drafts (schema-v31), seit 4.5.1 (v32) sieben Tabellen (schema-v32).
    $after = count(SchemaManager::FEATURE_TABLES_V30) + count(SchemaManager::FEATURE_TABLES_V31) + count(SchemaManager::FEATURE_TABLES_V32) + count(SchemaManager::FEATURE_TABLES_V33) + count(SchemaManager::FEATURE_TABLES_V34) + count(SchemaManager::FEATURE_TABLES_V35) + count(SchemaManager::FEATURE_TABLES_V37) + count(SchemaManager::FEATURE_TABLES_V38);
    T::same(121 + $after, count($queries), '121 Tabellendefinitionen bis v29 (119 bis v28 + 2), dazu die Tabellen ab v30');
    T::same(SchemaManager::FEATURE_TABLES_V29, array_slice(array_keys($queries), -2 - $after, 2), 'Definitionen stehen hinter v28 und vor v30');
    $expected = [
        'spam_blacklist' => [
            'columns' => [['id', 'int unsigned', 'NO', null, true], ['type', 'varchar(20)', 'NO', 'word', false], ['value', 'varchar(255)', 'NO', null, false], ['created_at', 'timestamp', 'YES', 'CURRENT_TIMESTAMP', false]],
            'indexes' => ['idx_type' => ['unique' => false, 'columns' => ['type']], 'uniq_type_value' => ['unique' => true, 'columns' => ['type', 'value']]],
        ],
        'monitoring_trends' => [
            'columns' => [
                ['id', 'bigint unsigned', 'NO', null, true], ['captured_hour', 'datetime', 'NO', null, false], ['captured_at', 'datetime', 'NO', null, false],
                ['response_time_ms', 'int unsigned', 'YES', null, false], ['response_status_code', 'smallint unsigned', 'YES', null, false],
                ['response_has_error', 'tinyint', 'NO', '0', false], ['disk_used_percent', 'decimal(5,2)', 'YES', null, false],
                ['disk_free_bytes', 'bigint unsigned', 'YES', null, false], ['disk_total_bytes', 'bigint unsigned', 'YES', null, false],
                ['cron_last_run_at', 'datetime', 'YES', null, false], ['cron_lag_minutes', 'int unsigned', 'YES', null, false],
                ['created_at', 'timestamp', 'YES', 'CURRENT_TIMESTAMP', false], ['updated_at', 'timestamp', 'YES', 'CURRENT_TIMESTAMP', false],
            ],
            'indexes' => ['idx_captured_at' => ['unique' => false, 'columns' => ['captured_at']], 'uniq_captured_hour' => ['unique' => true, 'columns' => ['captured_hour']]],
        ],
    ];
    foreach ($expected as $table => $spec) {
        $sql = (string) ($queries[$table] ?? '');
        T::check(str_contains($sql, "CREATE TABLE IF NOT EXISTS cms_{$table} ("), "{$table}: idempotentes CREATE mit Präfix");
        T::check(str_contains($sql, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'), "{$table}: InnoDB, utf8mb4, feste Kollation");
        $parsed = v27ParseCreate($sql);
        T::same($spec['columns'], $parsed['columns'], "{$table}: Spalten wie bisher in der bedarfsweisen Anlage (Bestandstabellen bleiben gleich)");
        T::same(['id'], $parsed['primary'], "{$table}: Primärschlüssel id");
        T::same($spec['indexes'], $parsed['indexes'], "{$table}: Indizes");
        T::same(array_column($parsed['columns'], 0), SchemaManager::REQUIRED_COLUMNS[$table] ?? null, "{$table}: REQUIRED_COLUMNS nennt alle Spalten");
    }
});

T::run('Indizes und Spalte sort_at', static function () use ($queries): void {
    $expected = [
        'posts' => ['idx_posts_author_status_published' => ['author_id', 'status', 'published_at']],
        'comments' => ['idx_comments_post_status_date' => ['post_id', 'status', 'post_date']],
        'post_tag_rel' => ['idx_post_tag_rel_tag_sort' => ['tag_id', 'sort_at', 'post_id']],
        // AP-436-13 (THEME-15): Alternativtext der Titelbilder nach Dateipfad; ohne Index ein Vollscan der Mediathek je Bild.
        'media' => ['idx_media_filepath' => ['filepath']],
    ];
    T::same($expected, SchemaV29::DEFERRED_INDEXES, 'SchemaV29::DEFERRED_INDEXES nennt die vier Indizes');
    T::same(['media' => ['idx_media_filepath' => ['filepath' => 191]]], SchemaManager::INDEX_PREFIX_LENGTHS, 'INDEX_PREFIX_LENGTHS: media.filepath mit 191 Zeichen (VARCHAR(500) ganz wären 2.000 Byte)');
    T::same('filepath(191)', SchemaManager::indexColumnsSql('media', 'idx_media_filepath', ['filepath']), 'ADD INDEX der Laufzeitprüfung und des Datenbank-Updates mit Präfixlänge');
    T::same('tag_id, sort_at, post_id', SchemaManager::indexColumnsSql('post_tag_rel', 'idx_post_tag_rel_tag_sort', ['tag_id', 'sort_at', 'post_id']), 'ohne Eintrag: ganze Spalten');
    // PERF-21 (AP-436-04): Autorenarchiv je Sprache auf den generierten Spalten has_locale_* (erst zur Laufzeit angelegt, daher nicht
    // im CREATE und nicht in REQUIRED_INDEXES).
    T::same(['posts' => [
        'idx_posts_author_locale_de' => ['author_id', 'status', 'has_locale_de', 'published_at'],
        'idx_posts_author_locale_en' => ['author_id', 'status', 'has_locale_en', 'published_at'],
    ]], SchemaV29::LOCALE_INDEXES, 'SchemaV29::LOCALE_INDEXES: Autor, Status, Sprache, Datum je Sprache');
    foreach (SchemaV29::LOCALE_INDEXES['posts'] as $name => $columns) {
        T::same(null, SchemaManager::REQUIRED_INDEXES['posts'][$name] ?? null, "{$name} nicht in REQUIRED_INDEXES (Spalten fehlen im CREATE)");
    }
    foreach ($expected as $table => $indexes) {
        $parsed = v27ParseCreate((string) $queries[$table]);
        foreach ($indexes as $name => $columns) {
            T::same($columns, SchemaManager::REQUIRED_INDEXES[$table][$name] ?? null, "REQUIRED_INDEXES: {$table}.{$name}");
            T::same(['unique' => false, 'columns' => explode(', ', SchemaManager::indexColumnsSql($table, $name, $columns))], $parsed['indexes'][$name] ?? null, "CREATE {$table}: {$name} (Neuinstallation)");
        }
    }
    $rel = v27ParseCreate((string) $queries['post_tag_rel']);
    $sortAt = array_values(array_filter($rel['columns'], static fn (array $c): bool => $c[0] === 'sort_at'));
    T::same([['sort_at', 'datetime', 'YES', null, false]], $sortAt, 'post_tag_rel.sort_at DATETIME (seit v30)');
    T::check(in_array('sort_at', SchemaManager::REQUIRED_COLUMNS['post_tag_rel'] ?? [], true), 'REQUIRED_COLUMNS: post_tag_rel.sort_at');
    T::same(5000, SchemaV29::REQUEST_ROW_LIMIT, 'Grenze für den Web-Request: 5 000 Zeilen');
});

T::run('Einbindung (Quelltext)', static function () use ($src): void {
    $migration = $src('core/MigrationManager.php');
    $schema = $src('core/SchemaManager.php');
    $runner = $src('core/DatabaseUpdateRunner.php');
    T::check(str_contains($migration, 'SchemaManager::FEATURE_TABLES_V28, SchemaManager::FEATURE_TABLES_V29, SchemaManager::FEATURE_TABLES_V30, SchemaManager::FEATURE_TABLES_V31, SchemaManager::FEATURE_TABLES_V32, SchemaManager::FEATURE_TABLES_V33, SchemaManager::FEATURE_TABLES_V34, SchemaManager::FEATURE_TABLES_V35, SchemaManager::FEATURE_TABLES_V37, SchemaManager::FEATURE_TABLES_V38) as $featureTable'), 'Update legt die v29-Tabellen über dieselbe Definition an');
    T::check(str_contains($schema, 'self::FEATURE_TABLES_V28, self::FEATURE_TABLES_V29, self::FEATURE_TABLES_V30, self::FEATURE_TABLES_V31, self::FEATURE_TABLES_V32, self::FEATURE_TABLES_V33, self::FEATURE_TABLES_V34, self::FEATURE_TABLES_V35, self::FEATURE_TABLES_V37, self::FEATURE_TABLES_V38) as $table'), 'Laufzeitprüfung legt die v29-Tabellen an');
    T::check(str_contains($runner, 'SchemaManager::FEATURE_TABLES_V29, SchemaManager::FEATURE_TABLES_V30, SchemaManager::FEATURE_TABLES_V31, SchemaManager::FEATURE_TABLES_V32, SchemaManager::FEATURE_TABLES_V33, SchemaManager::FEATURE_TABLES_V34, SchemaManager::FEATURE_TABLES_V35, SchemaManager::FEATURE_TABLES_V37, SchemaManager::FEATURE_TABLES_V38, array_keys(SchemaManager::REQUIRED_COLUMNS)'), 'Datenbank-Update prüft die v29-Tabellen');
    T::check(str_contains($runner, 'SchemaV29::pendingMarkers($this->db) as $marker'), 'Datenbank-Update meldet offene Datenübernahmen');
    T::check(str_contains($migration, '$this->migrate($force);') && str_contains($migration, 'private function migrate(bool $explicit = false): void'), 'MigrationManager reicht „ausdrücklich“ (Reparatur, Datenbank-Update) durch');
    T::check(str_contains($migration, 'SchemaV29::ensureIndexes($this->db, $explicit) + \\CMS\\Services\\Schema\\SchemaV29::migrate($this->db, $explicit)'), 'MigrationManager: Indizes und Übernahmen von v29');
    $v29At = strpos($migration, 'SchemaV29::ensureIndexes');
    T::check($v29At > strpos($migration, 'AlertSchema::migrate') && $v29At < strpos($migration, '$this->saveVersion(self::SCHEMA_VERSION);'), 'MigrationManager: nach capabilities_v28, vor dem Schreiben der Marke');
    T::check(str_contains($migration, "\$this->failures[] = 'schema_v29 '"), 'ein gescheiterter Schritt landet in db_migration_failures');
    T::check(str_contains($migration, "ADD COLUMN `sort_at` DATETIME DEFAULT NULL\""), 'MigrationManager ergänzt post_tag_rel.sort_at');
    T::check(str_contains($migration, "ADD UNIQUE KEY `uniq_type_value` (`type`, `value`)") && strpos($migration, 'DELETE b FROM `{$p}spam_blacklist`') < strpos($migration, 'ADD UNIQUE KEY `uniq_type_value`'), 'Bestandstabelle spam_blacklist: Duplikate entfernen, dann eindeutiger Schlüssel');
    // Der frühere v12-Schritt lief bei jeder Migration über alle Beiträge und stempelte updated_at neu.
    T::check(preg_match('/UPDATE `\{\$p\}posts`\s+SET `published_at`/', $migration) !== 1, 'kein ungebremstes UPDATE posts SET published_at mehr im MigrationManager');
    T::check(str_contains($schema, 'SchemaV29::migrate($this->db, false)'), 'Laufzeitprüfung: Übernahmen nur im Request-Modus');
    T::check(str_contains($schema, 'SchemaV29::mayBuildIndexInRequest($this->db, $tableName, $name)'), 'Laufzeitprüfung: große Indizes nicht im Web-Request');
    T::check(str_contains($schema, "ensureColumnExists(\n            \$this->prefix . 'post_tag_rel',\n            'sort_at',"), 'Laufzeitprüfung ergänzt post_tag_rel.sort_at');
    $v29 = $src('core/Services/Schema/SchemaV29.php');
    T::check(!str_contains($v29, 'Database::instance()'), 'SchemaV29 nutzt nur die übergebene Verbindung (DB-410-02)');
    T::check(str_contains($v29, 'updated_at = updated_at'), 'published_at-Übernahme lässt updated_at unverändert');

    // Die bedarfsweise Anlage nutzt dieselbe Definition wie das Schema (keine zweite, abweichende DDL).
    foreach (['admin/modules/security/AntispamModule.php' => 'spam_blacklist', 'core/Services/MonitoringTrendService.php' => 'monitoring_trends'] as $file => $table) {
        $code = $src($file);
        T::check(str_contains($code, "getSchemaQueries(\$this->prefix, \$charset)['{$table}']") && !str_contains($code, "CREATE TABLE IF NOT EXISTS {\$this->prefix}{$table}"), "{$file}: legt {$table} nur über die Schemadefinition an");
    }
    T::check(str_contains($src('core/Services/AntispamService.php'), 'if (!$this->blacklistTableExists()) {'), 'AntispamService fragt die Sperrliste nur bei vorhandener Tabelle ab (RACE-06)');
    T::check(str_contains($src('admin/modules/system/SystemInfoModule.php'), 'if (!MonitoringTrendService::getInstance()->hasTrendTable()) {'), 'SystemInfoModule liest monitoring_trends nur bei vorhandener Tabelle (REFS-25)');
});

T::run('VisitorKey (PRIV-01)', static function (): void {
    $a = VisitorKey::fromSessionId('abc123DEF456ghi789');
    T::check(VisitorKey::isKey($a), 'Schlüssel hat die Form vk1: + 32 Hex-Zeichen', (string) $a);
    T::same(VisitorKey::LENGTH, strlen((string) $a), 'Länge 36 (passt in session_id VARCHAR(128))');
    T::same($a, VisitorKey::fromSessionId('abc123DEF456ghi789'), 'dieselbe Sitzung ergibt denselben Schlüssel');
    T::check($a !== VisitorKey::fromSessionId('abc123DEF456ghi78X'), 'andere Sitzung, anderer Schlüssel');
    T::check(!str_contains((string) $a, 'abc123DEF456ghi789'), 'die Sitzungskennung steht nicht im Schlüssel');
    T::same($a, VisitorKey::fromSessionId((string) $a), 'ein Schlüssel bleibt unverändert (kein doppeltes Hashen)');
    T::same(null, VisitorKey::fromSessionId(''), 'leere Kennung: null');
    T::same(null, VisitorKey::fromSessionId(null), 'keine Kennung: null');
    // PHP erlaubt in Sitzungskennungen nur a-z A-Z 0-9 , - : keine rohe Kennung kann wie ein Schlüssel aussehen.
    T::check(!VisitorKey::isKey('vk1' . str_repeat('a', 33)), 'rohe Kennung ohne Doppelpunkt ist kein Schlüssel');
    T::check(!VisitorKey::isKey('VK1:' . str_repeat('a', 32)) && !VisitorKey::isKey('vk1:' . str_repeat('A', 32)) && !VisitorKey::isKey('vk1:' . str_repeat('a', 31)), 'Groß-/Kleinschreibung und Länge werden genau geprüft');
    T::same('vk1:' . substr(hash_hmac('sha256', 's1', hash_hkdf('sha256', 'AUTH_KEY=' . str_repeat('a', 64) . "\nSECURE_AUTH_KEY=" . str_repeat('b', 64) . "\n", 32, '365cms-visitor-key-v1')), 0, 32), VisitorKey::fromSessionId('s1'), 'HMAC-SHA256 mit aus AUTH_KEY/SECURE_AUTH_KEY abgeleitetem Schlüssel');
});

T::run('Legacy-Schlagwörter: Zerlegung wie im Beitragseditor', static function (): void {
    $parse = static fn (string $raw): array => array_column(PostTags::parse($raw), 'name', 'slug');
    T::same(['php' => 'PHP', 'web-entwicklung' => 'Web Entwicklung', 'sicherheit' => 'Sicherheit'], $parse(" PHP, php ,Web Entwicklung\nSicherheit,, ,"), 'Komma und Zeilenumbruch trennen, doppelte Slugs nur einmal, Leeres entfällt');
    T::same(['ueberblick' => 'Überblick'], $parse('Überblick'), 'Umschrift wie Slug::fromText()');
    $long = str_repeat('Ä', 150);
    $parsed = $parse($long);
    T::same(100, mb_strlen((string) reset($parsed)), 'Name auf 100 Zeichen gekürzt (post_tags.name VARCHAR(100))');
    T::check(strlen((string) array_key_first($parsed)) <= 100, 'Slug höchstens 100 Zeichen');
    T::same([], $parse(' , ,'), 'nur Trennzeichen: nichts');
    T::same(['C++', 'c'], array_column(PostTags::parse('C++, c, C'), 'name'), 'C++ und C sind zwei Schlagwörter, je Schlagwort gilt der erste Name');
});

T::run('Dokumentation', static function () use ($repo, $queries): void {
    $doc = (string) file_get_contents($repo . '/DOC/core/DATABASE-SCHEMA.md');
    T::check(str_contains($doc, 'The base schema (' . count($queries) . ' tables)'), 'DATABASE-SCHEMA.md nennt die Tabellenzahl');
    T::check(str_contains($doc, '#### Schema v29 (4.3.6)'), 'Schema-Verlauf nennt v29');
    foreach (SchemaV29::MARKERS as $marker) {
        T::check(str_contains($doc, '`' . $marker . '`'), "Marke {$marker} beschrieben");
    }
    foreach (SchemaManager::FEATURE_TABLES_V29 as $table) {
        $row = '';
        foreach (explode("\n", $doc) as $line) {
            if (str_starts_with($line, '| `' . $table . '` |')) {
                $row = $line;
            }
        }
        $cells = array_map('trim', explode('|', trim($row, '|')));
        T::same(implode(', ', SchemaManager::REQUIRED_COLUMNS[$table]), $cells[1] ?? null, "Tabellenzeile {$table} nennt alle Spalten");
        T::same('v29', $cells[3] ?? null, "Tabellenzeile {$table}: Schema v29");
    }
    T::check(!str_contains($doc, '| `spam_blacklist` | `AntispamModule` |') && !str_contains($doc, '| `monitoring_trends` | `MonitoringTrendService` |'), 'nicht mehr unter „Bedarfsweise angelegte Tabellen“');
    T::check(!str_contains($doc, 'TESTS/'), 'keine Testpfade in DOC/');
});

// ----------------------------------------------------------------------------------------------------------------------------
// Gegen MariaDB/MySQL
// ----------------------------------------------------------------------------------------------------------------------------
$host = (string) getenv('CMS_TEST_DB_HOST');
$user = (string) getenv('CMS_TEST_DB_USER');
$pass = (string) getenv('CMS_TEST_DB_PASS');
if ($host === '' || $user === '' || !extension_loaded('pdo_mysql') || !class_exists(ZipArchive::class)) {
    T::run('Neuinstallation und Update gegen MySQL/MariaDB', static function (): void {
        T::info('übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/zip fehlt)');
    });
    T::finish();
}

$pdo = new PDO('mysql:host=' . $host . ';charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
$tmp = sys_get_temp_dir() . '/cms-schema-v29-' . getmypid();
$prefix = TestDatabasePrefix::resolve('cmsv29') . getmypid() . '_';

$copyTree = static function (string $from, string $to): void {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    @mkdir($to, 0755, true);
    foreach ($iterator as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        if ($item->isDir()) {
            @mkdir($target, 0755, true);
        } elseif (!str_contains($target, '/uploads/') && !str_contains($target, '/cache/')) {
            copy($item->getPathname(), $target);
        }
    }
};
$removeTree = static function (string $dir) use (&$removeTree): void {
    foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            is_dir($dir . '/' . $entry) && !is_link($dir . '/' . $entry) ? $removeTree($dir . '/' . $entry) : @unlink($dir . '/' . $entry);
        }
    }
    @rmdir($dir);
};
$run = static function (string $script, array $args): array {
    $env = '';
    foreach (['CMS_TEST_DB_HOST', 'CMS_TEST_DB_USER', 'CMS_TEST_DB_PASS'] as $name) {
        $env .= $name . '=' . escapeshellarg((string) getenv($name)) . ' ';
    }
    $line = (string) shell_exec($env . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
    $decoded = json_decode(trim((string) strrchr("\n" . trim($line), "\n")), true);

    return is_array($decoded) ? $decoded : ['errors' => [trim($line)]];
};
$step = static fn (string $cmsRoot, string $db, string $mode): array => $run(dirname(__DIR__) . '/schema-upgrade/harness.php', [$cmsRoot, $db, $mode]);
$probe = static fn (string $cmsRoot, string $db, string $mode, string $argument = ''): array => $run(__DIR__ . '/probe.php', [$cmsRoot, $db, $mode, $argument]);
$createDb = static function (string $name) use ($pdo): void {
    $pdo->exec("DROP DATABASE IF EXISTS `{$name}`");
    $pdo->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
};
$structure = static function (string $db) use ($pdo): array {
    $rows = [];
    $q = static fn (string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    $s = $pdo->quote($db);
    array_push($rows, ...$q("SELECT CONCAT('T ', TABLE_NAME, ' ', ENGINE) FROM information_schema.TABLES WHERE TABLE_SCHEMA = {$s}"));
    array_push($rows, ...$q("SELECT CONCAT('C ', TABLE_NAME, '.', COLUMN_NAME, ' ', COLUMN_TYPE, ' null=', IS_NULLABLE, ' def=', IFNULL(COLUMN_DEFAULT, '<NULL>'), ' ', EXTRA) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = {$s}"));
    array_push($rows, ...$q("SELECT CONCAT('I ', TABLE_NAME, '.', INDEX_NAME, ' uniq=', 1 - NON_UNIQUE, ' (', GROUP_CONCAT(CONCAT(COLUMN_NAME, IFNULL(CONCAT('(', SUB_PART, ')'), '')) ORDER BY SEQ_IN_INDEX), ')') FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = {$s} GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE"));
    array_push($rows, ...$q("SELECT CONCAT('F ', TABLE_NAME, '.', CONSTRAINT_NAME, ' ', COLUMN_NAME, '->', REFERENCED_TABLE_NAME, '.', REFERENCED_COLUMN_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = {$s} AND REFERENCED_TABLE_NAME IS NOT NULL"));
    // `feature_usage` legt FeatureUsageService bei Bedarf an (kein Teil des Schemas); die Update-Prüfung legt sie mit Bestandsdaten an.
    $rows = array_values(array_filter($rows, static fn (string $row): bool => !str_contains($row, ' cms_feature_usage')));
    sort($rows);

    return $rows;
};
$indexColumns = static function (string $db, string $table, string $index) use ($pdo): array {
    $statement = $pdo->prepare('SELECT LOWER(COLUMN_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX');
    $statement->execute([$db, 'cms_' . $table, $index]);

    return $statement->fetchAll(PDO::FETCH_COLUMN);
};
$markers = static function (string $db) use ($pdo): array {
    return $pdo->query("SELECT option_name FROM `{$db}`.cms_settings WHERE option_name LIKE 'schema\\_v29\\_%' ORDER BY option_name")->fetchAll(PDO::FETCH_COLUMN);
};
$allMarkers = SchemaV29::MARKERS;
sort($allMarkers);
// Zehntausend Zahlen 0 … 9999 ohne rekursive CTE (MySQL begrenzt die Rekursionstiefe auf 1000).
$numbers = '(SELECT a.d + 10 * b.d + 100 * c.d + 1000 * e.d AS n FROM (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) a'
    . ' CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) b'
    . ' CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) c'
    . ' CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) e) seq';

try {
    $copyTree($repo . '/CMS', $tmp . '/current');
    // Ausgangsstand v28: das ausgelieferte Paket 4.3.5 (unter RELEASE/PUBLIC, sonst aus dem Commit, in dem main 4.3.5 trug),
    // geprüft gegen die Prüfsumme des Pakets.
    $package = $repo . '/RELEASE/PUBLIC/core/365cms/365CMS-4.3.5-full.zip';
    $packageSha = '1bbc662976299b3ffb68344b96fa96794366960246d6d83c7ce786f754ab10b6';
    if (!is_file($package) || !hash_equals($packageSha, (string) hash_file('sha256', $package))) {
        @mkdir($tmp, 0755, true);
        $package = $tmp . '/365CMS-4.3.5-full.zip';
        shell_exec('git -C ' . escapeshellarg($repo) . ' show c67fe11c2:RELEASE/PUBLIC/core/365cms/365CMS-4.3.5-full.zip > ' . escapeshellarg($package) . ' 2>/dev/null');
    }
    $old = null;
    $zip = new ZipArchive();
    if (is_file($package) && hash_equals($packageSha, (string) hash_file('sha256', $package)) && $zip->open($package) === true) {
        $zip->extractTo($tmp . '/v435');
        $zip->close();
        $old = is_dir($tmp . '/v435/365CMS-4.3.5/CMS') ? $tmp . '/v435/365CMS-4.3.5/CMS' : null;
    }
    T::run('Server und Ausgangsstand', static function () use ($server, $old): void {
        T::check(true, 'Server: ' . $server);
        if (getenv('CI') === 'true') {
            T::check($old !== null, 'CI: Paket 4.3.5 (Schema v28) vorhanden');
        } elseif ($old === null) {
            T::info('übersprungen: Paket 4.3.5 weder unter RELEASE/PUBLIC noch in der Git-Historie (Update-Prüfungen entfallen)');
        }
    });

    $fresh = $prefix . 'fresh';
    T::run('Neuinstallation v29', static function () use ($createDb, $step, $probe, $tmp, $fresh, $pdo, $indexColumns, $markers, $allMarkers): void {
        $createDb($fresh);
        $install = $step($tmp . '/current', $fresh, 'install');
        T::same([], $install['install_errors'] ?? ['?'], 'alle CREATE-Statements ohne Fehler');
        T::same(SchemaManager::SCHEMA_VERSION, $install['schema'] ?? '', 'Schema-Marke des aktuellen Codes');
        T::same([], $install['errors'] ?? ['?'], 'keine Fehler im Log');
        T::same([], $step($tmp . '/current', $fresh, 'boot')['errors'] ?? ['?'], 'erster Request ohne Fehler');
        $status = $step($tmp . '/current', $fresh, 'status');
        T::same([], $status['missing'] ?? ['?'], 'Integritätsprüfung: nichts fehlt');
        T::same(false, $status['update_required'] ?? null, 'kein Datenbank-Update angeboten');
        T::same($allMarkers, $markers($fresh), 'alle vier Marken der Datenübernahmen gesetzt (leere Tabellen)');
        foreach (SchemaV29::DEFERRED_INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                T::same($columns, $indexColumns($fresh, $table, $name), "Index {$table}.{$name}");
            }
        }
        T::same('191', (string) $pdo->query("SELECT SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = " . $pdo->quote($fresh) . " AND TABLE_NAME = 'cms_media' AND INDEX_NAME = 'idx_media_filepath'")->fetchColumn(), 'media.idx_media_filepath mit Präfix 191');
        T::same(['uniq_type_value'], $pdo->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = " . $pdo->quote($fresh) . " AND TABLE_NAME = 'cms_spam_blacklist' AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'")->fetchAll(PDO::FETCH_COLUMN), 'spam_blacklist: eindeutiger Schlüssel uniq_type_value');
    });

    T::run('RACE-06/REFS-25: kein Datenbankfehler im Protokoll, auch ohne die Tabellen', static function () use ($probe, $tmp, $fresh, $pdo): void {
        $noMissingTable = static fn (array $result): bool => array_filter($result['errors'] ?? ['?'], static fn (string $l): bool => str_contains($l, '42S02') || str_contains($l, "doesn't exist")) === [];
        $antispam = $probe($tmp . '/current', $fresh, 'antispam');
        T::same(['rejected' => false, 'reason' => ''], $antispam['result'] ?? null, 'anonymer Kommentar auf frischer Installation: angenommen');
        T::same([], $antispam['errors'] ?? ['?'], 'Antispam-Prüfung: Fehlerprotokoll leer (Tabelle spam_blacklist vorhanden)');
        $monitor = $probe($tmp . '/current', $fresh, 'monitor');
        T::same(['snapshot' => null, 'trend' => true], $monitor['result'] ?? null, 'Systeminfo/Monitor: kein Snapshot, Trenddaten lesbar');
        T::same([], $monitor['errors'] ?? ['?'], 'Systeminfo/Monitor: Fehlerprotokoll leer (Tabelle monitoring_trends vorhanden)');

        // Sperrliste wirkt weiter.
        $pdo->exec("INSERT INTO `{$fresh}`.cms_spam_blacklist (type, value) VALUES ('word', 'billigpillen')");
        T::same(['rejected' => true, 'reason' => 'blacklist'], $probe($tmp . '/current', $fresh, 'antispam', 'Hier billigpillen kaufen')['result'] ?? null, 'Eintrag der Sperrliste blockiert weiterhin');
        $pdo->exec("INSERT INTO `{$fresh}`.cms_monitoring_trends (captured_hour, captured_at, response_time_ms, response_status_code) VALUES (DATE_FORMAT(NOW(), '%Y-%m-%d %H:00:00'), NOW(), 87, 200)");
        T::same(87, $probe($tmp . '/current', $fresh, 'monitor')['result']['snapshot'] ?? null, 'Systeminfo liest den jüngsten Snapshot aus monitoring_trends');

        // Fehlt die Tabelle (Update ausstehend, von Hand gelöscht), bleibt das Protokoll trotzdem frei von Datenbankfehlern.
        $pdo->exec("DROP TABLE `{$fresh}`.cms_spam_blacklist");
        $pdo->exec("DROP TABLE `{$fresh}`.cms_monitoring_trends");
        $antispam = $probe($tmp . '/current', $fresh, 'antispam', 'Hier billigpillen kaufen');
        T::same(['rejected' => false, 'reason' => ''], $antispam['result'] ?? null, 'ohne Tabelle: keine Sperrliste, Einsendung angenommen');
        T::check($noMissingTable($antispam), 'RACE-06: ohne spam_blacklist kein SQLSTATE[42S02] im Fehlerprotokoll', implode(' | ', $antispam['errors'] ?? []));
        T::same([], $antispam['errors'] ?? ['?'], 'RACE-06: Fehlerprotokoll leer');
        $monitor = $probe($tmp . '/current', $fresh, 'monitor');
        T::check(is_array($monitor['result'] ?? null) && array_key_exists('snapshot', $monitor['result']) && $monitor['result']['snapshot'] === null, 'ohne Tabelle: kein Snapshot');
        T::check($noMissingTable($monitor), 'REFS-25: ohne monitoring_trends kein SQLSTATE[42S02] im Fehlerprotokoll', implode(' | ', $monitor['errors'] ?? []));
        T::same([], $monitor['errors'] ?? ['?'], 'REFS-25: Fehlerprotokoll leer');

    });

    T::run('Neuinstallation: fehlende v29-Tabellen meldet die Integritätsprüfung, das Datenbank-Update legt sie an', static function () use ($step, $tmp, $fresh, $pdo): void {
        $status = $step($tmp . '/current', $fresh, 'status');
        T::same(['table:spam_blacklist', 'table:monitoring_trends'], array_values(array_filter($status['missing'] ?? [], static fn (string $m): bool => str_starts_with($m, 'table:'))), 'table:spam_blacklist und table:monitoring_trends gemeldet');
        $update = $step($tmp . '/current', $fresh, 'update');
        T::check(!empty($update['success']), 'Datenbank-Update meldet Erfolg', (string) ($update['message'] ?? ''));
        T::same([], $step($tmp . '/current', $fresh, 'status')['missing'] ?? ['?'], 'danach fehlt nichts');
    });
    $freshStructure = $structure($fresh);

    if ($old !== null) {
        $seed = static function (string $db) use ($pdo): void {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            $pdo->exec("INSERT INTO `{$db}`.cms_posts (id, title, slug, content, status, author_id, tags, created_at, updated_at, published_at) VALUES
                (101, 'Ohne Datum', 'p-101', '{}', 'published', 1, 'PHP, Sicherheit', '2024-03-01 10:00:00', '2024-05-05 05:05:05', NULL),
                (102, 'Mit Datum', 'p-102', '{}', 'published', 1, 'php\nNeu im Blog, ,', '2024-03-02 10:00:00', '2024-05-06 06:06:06', '2024-04-01 08:00:00'),
                (103, 'Entwurf', 'p-103', '{}', 'draft', 1, 'Entwurfs-Tag', '2024-03-03 10:00:00', '2024-05-07 07:07:07', NULL),
                (104, 'Ohne Tags', 'p-104', '{}', 'published', 1, '', '2024-03-04 10:00:00', '2024-05-08 08:08:08', '2024-04-04 08:00:00')");
            // Vorhandenes Schlagwort (eigener Name) mit Zuordnung zu Beitrag 102: bleibt, wird nicht umbenannt oder verdoppelt.
            $pdo->exec("INSERT INTO `{$db}`.cms_post_tags (id, name, slug, post_count) VALUES (7, 'PHP (Sprache)', 'php', 1)");
            $pdo->exec("INSERT INTO `{$db}`.cms_post_tag_rel (post_id, tag_id) VALUES (102, 7)");
            $pdo->exec("INSERT INTO `{$db}`.cms_page_views (page_slug, session_id, visited_at) VALUES ('a', 'sessAAA111', NOW()), ('b', 'sessAAA111', NOW()), ('c', 'sessBBB222', NOW()), ('d', NULL, NOW()), ('e', '', NOW())");
            $pdo->exec("INSERT INTO `{$db}`.cms_core_web_vitals (page_path, session_id) VALUES ('/a', 'sessAAA111'), ('/b', NULL)");
            // Funktionsnutzung (Tabelle legt FeatureUsageService bei Bedarf an, Definition wie 4.3.5): rohe Kennung, dieselbe Sitzung
            // am selben Tag schon mit Besucherschlüssel (nach dem Update geschrieben), Ersatzkennung ohne Sitzung.
            $pdo->exec("CREATE TABLE IF NOT EXISTS `{$db}`.cms_feature_usage (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, feature_key VARCHAR(190) NOT NULL,
                feature_label VARCHAR(190) NOT NULL, feature_area VARCHAR(50) NOT NULL, route_path VARCHAR(255) NOT NULL, route_group VARCHAR(120) NOT NULL DEFAULT '',
                plugin_slug VARCHAR(120) NULL, user_id INT UNSIGNED NULL, session_id VARCHAR(128) NOT NULL, usage_date DATE NOT NULL,
                use_count INT UNSIGNED NOT NULL DEFAULT 1, first_used_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                last_used_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_feature_session_day (feature_key, session_id, usage_date),
                INDEX idx_area_date (feature_area, usage_date), INDEX idx_route_group (route_group), INDEX idx_user_id (user_id), INDEX idx_last_used_at (last_used_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $usage = $pdo->prepare("INSERT INTO `{$db}`.cms_feature_usage (feature_key, feature_label, feature_area, route_path, user_id, session_id, usage_date, use_count, first_used_at, last_used_at)
                VALUES (?, 'Funktion', 'admin', '/admin/x', ?, ?, '2026-11-30', ?, ?, ?)");
            $usage->execute(['admin.posts', 5, 'sessAAA111', 2, '2026-11-30 08:00:00', '2026-11-30 09:00:00']);
            $usage->execute(['admin.posts', null, VisitorKey::fromSessionId('sessAAA111'), 3, '2026-11-30 10:00:00', '2026-11-30 11:00:00']);
            $usage->execute(['admin.media', 5, 'sessBBB222', 1, '2026-11-30 07:00:00', '2026-11-30 07:30:00']);
            $usage->execute(['admin.media', null, 'fallback-' . str_repeat('0', 40), 4, '2026-11-30 06:00:00', '2026-11-30 06:30:00']);
            // Sperrliste aus der bedarfsweisen Anlage älterer Versionen: ohne eindeutigen Schlüssel, mit Duplikaten.
            $pdo->exec("CREATE TABLE `{$db}`.cms_spam_blacklist (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, type VARCHAR(20) NOT NULL DEFAULT 'word', value VARCHAR(255) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_type (type)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("INSERT INTO `{$db}`.cms_spam_blacklist (type, value) VALUES ('word', 'casino'), ('word', 'casino'), ('email', 'x@spam.test'), ('ip', '198.51.100.7'), ('email', 'x@spam.test')");
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        };
        $snapshot = static function (string $db) use ($pdo): array {
            // Werte als Zeichenkette (mysqlnd liefert Ganzzahlen je nach Treiber als int oder string), NULL bleibt.
            $q = static fn (string $sql): array => array_map(static fn (array $row): array => array_map(static fn ($v) => $v === null ? null : (string) $v, $row), $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC));

            return [
                'posts' => $q("SELECT id, status, published_at, updated_at FROM `{$db}`.cms_posts WHERE id BETWEEN 101 AND 104 ORDER BY id"),
                'tags' => $q("SELECT t.id, t.name, t.slug, t.post_count FROM `{$db}`.cms_post_tags t ORDER BY t.slug"),
                'rel' => $q("SELECT r.post_id, t.slug, r.sort_at FROM `{$db}`.cms_post_tag_rel r JOIN `{$db}`.cms_post_tags t ON t.id = r.tag_id ORDER BY r.post_id, t.slug"),
                'page_views' => $q("SELECT page_slug, session_id FROM `{$db}`.cms_page_views ORDER BY id"),
                'cwv' => $q("SELECT page_path, session_id FROM `{$db}`.cms_core_web_vitals ORDER BY id"),
                'feature_usage' => $q("SELECT feature_key, user_id, session_id, use_count, first_used_at, last_used_at FROM `{$db}`.cms_feature_usage WHERE usage_date = '2026-11-30' ORDER BY feature_key, session_id"),
                'blacklist' => $q("SELECT type, value FROM `{$db}`.cms_spam_blacklist ORDER BY id"),
            ];
        };

        T::run('Update 4.3.5 (v28) → v29 mit Bestandsdaten', static function () use ($createDb, $step, $tmp, $old, $prefix, $pdo, $seed, $snapshot, $structure, $freshStructure, $markers, $allMarkers): void {
            $db = $prefix . 'v435';
            $createDb($db);
            $install = $step($old, $db, 'install');
            T::same([], $install['install_errors'] ?? ['?'], '4.3.5 installiert');
            T::same('v28', $install['schema'] ?? '', 'Ausgangsmarke v28');
            $step($old, $db, 'boot');
            $seed($db);

            $boot = $step($tmp . '/current', $db, 'boot');
            T::same(SchemaManager::SCHEMA_VERSION, $boot['schema'] ?? '', 'erster Request hebt die Marke auf den aktuellen Stand');
            T::same([], $boot['errors'] ?? ['?'], 'automatische Migration ohne Fehler');
            T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM `{$db}`.cms_settings WHERE option_name = 'db_migration_failures'")->fetchColumn(), 'kein gescheiterter Migrationsschritt');
            T::same($allMarkers, $markers($db), 'kleine Tabellen: alle Übernahmen schon beim ersten Request');
            T::same([], $step($tmp . '/current', $db, 'status')['missing'] ?? ['?'], 'Integritätsprüfung: nichts fehlt');

            $data = $snapshot($db);
            // published_at ist seit v30 Ortszeit; der Entwurf ohne Datum übernimmt created_at mit dem Versatz der Sitzung.
            $berlinNow = (new DateTimeZone('Europe/Berlin'))->getOffset(new DateTimeImmutable('now'));
            T::same([
                ['id' => '101', 'status' => 'published', 'published_at' => '2024-03-01 11:00:00', 'updated_at' => '2024-05-05 05:05:05'],
                ['id' => '102', 'status' => 'published', 'published_at' => '2024-04-01 10:00:00', 'updated_at' => '2024-05-06 06:06:06'],
                ['id' => '103', 'status' => 'draft', 'published_at' => null, 'updated_at' => '2024-05-07 07:07:07'],
                ['id' => '104', 'status' => 'published', 'published_at' => '2024-04-04 10:00:00', 'updated_at' => '2024-05-08 08:08:08'],
            ], $data['posts'], 'published_at: veröffentlichter Beitrag erhält created_at, Entwurf nicht; updated_at bleibt überall');
            T::same([
                ['id' => '7', 'name' => 'PHP (Sprache)', 'slug' => 'php', 'post_count' => '2'],
            ], array_values(array_filter($data['tags'], static fn (array $t): bool => $t['slug'] === 'php')), 'vorhandenes Schlagwort php: Name bleibt, Zähler neu (2 Beiträge)');
            T::same(['entwurfs-tag', 'neu-im-blog', 'php', 'sicherheit'], array_column($data['tags'], 'slug'), 'neue Schlagwörter aus posts.tags (auch vom Entwurf, wie im Editor)');
            T::same([
                ['post_id' => '101', 'slug' => 'php', 'sort_at' => '2024-03-01 11:00:00'],
                ['post_id' => '101', 'slug' => 'sicherheit', 'sort_at' => '2024-03-01 11:00:00'],
                ['post_id' => '102', 'slug' => 'neu-im-blog', 'sort_at' => '2024-04-01 10:00:00'],
                ['post_id' => '102', 'slug' => 'php', 'sort_at' => '2024-04-01 10:00:00'],
                ['post_id' => '103', 'slug' => 'entwurfs-tag', 'sort_at' => gmdate('Y-m-d H:i:s', strtotime('2024-03-03 10:00:00 UTC') + $berlinNow)],
            ], $data['rel'], 'Zuordnungen: ohne Duplikat, sort_at = COALESCE(published_at, created_at)');
            $keys = array_column($data['page_views'], 'session_id');
            T::check(VisitorKey::isKey($keys[0]) && $keys[0] === $keys[1] && VisitorKey::isKey($keys[2]) && $keys[2] !== $keys[0], 'page_views: Besucherschlüssel, dieselbe Sitzung gleich, andere verschieden', implode(', ', array_map('strval', $keys)));
            T::same([null, ''], [$keys[3], $keys[4]], 'page_views: NULL und leer bleiben');
            T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM `{$db}`.cms_page_views WHERE session_id LIKE 'sess%'")->fetchColumn(), 'page_views: keine rohe Sitzungskennung mehr');
            T::same([$keys[0], null], array_column($data['cwv'], 'session_id'), 'core_web_vitals: derselbe Schlüssel wie page_views, NULL bleibt');
            T::same([
                ['feature_key' => 'admin.media', 'user_id' => null, 'session_id' => 'fallback-' . str_repeat('0', 40), 'use_count' => '4', 'first_used_at' => '2026-11-30 06:00:00', 'last_used_at' => '2026-11-30 06:30:00'],
                ['feature_key' => 'admin.media', 'user_id' => '5', 'session_id' => (string) $keys[2], 'use_count' => '1', 'first_used_at' => '2026-11-30 07:00:00', 'last_used_at' => '2026-11-30 07:30:00'],
                ['feature_key' => 'admin.posts', 'user_id' => '5', 'session_id' => (string) $keys[0], 'use_count' => '5', 'first_used_at' => '2026-11-30 08:00:00', 'last_used_at' => '2026-11-30 11:00:00'],
            ], $data['feature_usage'], 'feature_usage: Besucherschlüssel (wie page_views), Tageszeile derselben Sitzung zusammengeführt (Zähler addiert), last_used_at unverändert, Ersatzkennung bleibt');
            T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM `{$db}`.cms_feature_usage WHERE session_id LIKE 'sess%'")->fetchColumn(), 'feature_usage: keine rohe Sitzungskennung mehr');
            T::same([['type' => 'word', 'value' => 'casino'], ['type' => 'email', 'value' => 'x@spam.test'], ['type' => 'ip', 'value' => '198.51.100.7']], $data['blacklist'], 'spam_blacklist: Duplikate entfernt, älteste Zeile bleibt');

            $update = $step($tmp . '/current', $db, 'update');
            T::check(!empty($update['success']), 'Datenbank-Update meldet Erfolg', (string) ($update['message'] ?? ''));
            $upgraded = $structure($db);
            T::same([], array_values(array_diff($freshStructure, $upgraded)), 'nichts fehlt gegenüber der Neuinstallation');
            T::same([], array_values(array_diff($upgraded, $freshStructure)), 'nichts Zusätzliches gegenüber der Neuinstallation');

            // Idempotenz: zweites Update und ein Lauf, der alle Marken verloren hat (z. B. Wiederherstellung der settings).
            $step($tmp . '/current', $db, 'update');
            T::same($upgraded, $structure($db), 'zweites Datenbank-Update ändert die Struktur nicht');
            T::same($data, $snapshot($db), 'zweites Datenbank-Update ändert keine Daten');
            $pdo->exec("DELETE FROM `{$db}`.cms_settings WHERE option_name LIKE 'schema\\_v29\\_%'");
            $missing = $step($tmp . '/current', $db, 'status')['missing'] ?? [];
            T::same(array_map(static fn (string $m): string => 'option:' . $m, SchemaV29::MARKERS), $missing, 'ohne Marken: Integritätsprüfung meldet die vier Übernahmen');
            $update = $step($tmp . '/current', $db, 'update');
            T::check(!empty($update['success']), 'Datenbank-Update wiederholt die Übernahmen', (string) ($update['message'] ?? ''));
            T::same($data, $snapshot($db), 'Wiederholung ändert nichts (keine doppelten Schlagwörter, kein doppeltes Hashen)');
            T::same($allMarkers, $markers($db), 'Marken wieder gesetzt');
        });

        T::run('Update 4.3.5 → v29 mit großen Tabellen: Aufschub im Web-Request, Nachholen im Datenbank-Update', static function () use ($createDb, $step, $tmp, $old, $prefix, $pdo, $numbers, $indexColumns, $markers, $allMarkers, $structure, $freshStructure): void {
            $db = $prefix . 'large';
            $createDb($db);
            T::same([], $step($old, $db, 'install')['install_errors'] ?? ['?'], '4.3.5 installiert');
            $step($old, $db, 'boot');
            $rows = SchemaV29::REQUEST_ROW_LIMIT + 250;
            $pdo->exec("INSERT INTO `{$db}`.cms_posts (title, slug, content, status, author_id, tags, created_at, updated_at, published_at)
                SELECT CONCAT('Massen ', n), CONCAT('massen-', n), '{}', 'published', 1, IF(n % 1000 = 0, 'Masse', ''), '2023-01-01 00:00:00' + INTERVAL n MINUTE, '2023-06-01 00:00:00', NULL FROM {$numbers} WHERE n < {$rows}");
            $pdo->exec("INSERT INTO `{$db}`.cms_page_views (page_slug, session_id, visited_at) SELECT 'x', CONCAT('raw', n % 300), NOW() FROM {$numbers} WHERE n < {$rows}");
            $pdo->exec("INSERT INTO `{$db}`.cms_comments (post_id, author, author_email, content, status) VALUES (1, 'A', 'a@example.test', 'Hallo', 'approved')");

            $boot = $step($tmp . '/current', $db, 'boot');
            T::same(SchemaManager::SCHEMA_VERSION, $boot['schema'] ?? '', 'erster Request hebt die Marke auf den aktuellen Stand');
            T::same([], $boot['errors'] ?? ['?'], 'erster Request ohne Fehler (nichts Großes im Web-Request)');
            T::same([], $indexColumns($db, 'posts', 'idx_posts_author_status_published'), 'posts (> 5 000 Zeilen): Index im Web-Request nicht angelegt');
            T::same([[], []], [$indexColumns($db, 'posts', 'idx_posts_author_locale_de'), $indexColumns($db, 'posts', 'idx_posts_author_locale_en')], 'posts (> 5 000 Zeilen): Indizes je Sprache im Web-Request nicht angelegt');
            T::same(['post_id', 'status', 'post_date'], $indexColumns($db, 'comments', 'idx_comments_post_status_date'), 'comments (klein): Index sofort angelegt');
            T::same([SchemaV29::MARKER_TAG_SORT_AT], $markers($db), 'nur die Übernahme der kleinen Tabelle post_tag_rel lief');
            T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM `{$db}`.cms_settings WHERE option_name = 'db_migration_failures'")->fetchColumn(), 'Aufschub ist kein gescheiterter Schritt');
            $status = $step($tmp . '/current', $db, 'status');
            // Seit v37 (4.6.1) wartet bei großen Tabellen auch `access_rule_id` samt Index, seit v38 (4.6.2) die Zeitangabe.
            T::same(['column:posts.access_rule_id', 'column:posts.access_after_days', 'column:posts.access_for_days', 'index:posts.idx_posts_author_status_published', 'index:posts.idx_posts_access_rule', 'index:posts.idx_posts_author_locale_de', 'index:posts.idx_posts_author_locale_en', 'option:schema_v29_published_at', 'option:schema_v29_legacy_tags', 'option:schema_v29_visitor_keys', 'datetime:posts.published_at'], $status['missing'] ?? null, 'Integritätsprüfung meldet Indizes und offene Übernahmen');
            T::same(true, $status['update_required'] ?? null, 'Updates-Seite bietet das Datenbank-Update an');
            T::same($rows, (int) $pdo->query("SELECT COUNT(*) FROM `{$db}`.cms_posts WHERE published_at IS NULL")->fetchColumn(), 'Beiträge im Web-Request nicht angefasst');
            // Ein weiterer Request (Laufzeitprüfung mit neuem Codestand) baut ebenfalls nichts auf großen Tabellen.
            T::same([], $step($tmp . '/current', $db, 'boot')['errors'] ?? ['?'], 'zweiter Request ohne Fehler');
            T::same([], $indexColumns($db, 'posts', 'idx_posts_author_status_published'), 'auch die Laufzeitprüfung legt den Index nicht im Web-Request an');
            T::same([], $indexColumns($db, 'posts', 'idx_posts_author_locale_de'), 'auch die Laufzeitprüfung legt die Indizes je Sprache nicht im Web-Request an');

            $update = $step($tmp . '/current', $db, 'update');
            T::check(!empty($update['success']), 'Datenbank-Update meldet Erfolg', (string) ($update['message'] ?? ''));
            T::same([], $step($tmp . '/current', $db, 'status')['missing'] ?? ['?'], 'danach fehlt nichts');
            T::same($allMarkers, $markers($db), 'alle Marken gesetzt');
            T::same(['author_id', 'status', 'published_at'], $indexColumns($db, 'posts', 'idx_posts_author_status_published'), 'Index im Datenbank-Update angelegt');
            T::same([['author_id', 'status', 'has_locale_de', 'published_at'], ['author_id', 'status', 'has_locale_en', 'published_at']], [$indexColumns($db, 'posts', 'idx_posts_author_locale_de'), $indexColumns($db, 'posts', 'idx_posts_author_locale_en')], 'Indizes je Sprache im Datenbank-Update angelegt');
            T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM `{$db}`.cms_posts WHERE status = 'published' AND published_at IS NULL")->fetchColumn(), 'published_at für alle Beiträge nachgezogen (in Stapeln)');
            T::same(1, (int) $pdo->query("SELECT COUNT(DISTINCT updated_at) FROM `{$db}`.cms_posts WHERE slug LIKE 'massen-%'")->fetchColumn(), 'updated_at unverändert');
            T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM `{$db}`.cms_page_views WHERE session_id NOT LIKE 'vk1:%'")->fetchColumn(), 'alle Sitzungskennungen gehasht (über Stapelgrenzen)');
            T::same(300, (int) $pdo->query("SELECT COUNT(DISTINCT session_id) FROM `{$db}`.cms_page_views")->fetchColumn(), 'Besucherzählung unverändert (300 Sitzungen)');
            $expectedTagged = intdiv($rows - 1, 1000) + 1;
            T::same($expectedTagged, (int) $pdo->query("SELECT COUNT(*) FROM `{$db}`.cms_post_tag_rel r JOIN `{$db}`.cms_post_tags t ON t.id = r.tag_id WHERE t.slug = 'masse' AND r.sort_at IS NOT NULL")->fetchColumn(), 'Legacy-Schlagwörter über Stapelgrenzen übernommen, mit sort_at');
            $upgraded = $structure($db);
            T::same([], array_values(array_diff($freshStructure, $upgraded)), 'nichts fehlt gegenüber der Neuinstallation');
            T::same([], array_values(array_diff($upgraded, $freshStructure)), 'nichts Zusätzliches gegenüber der Neuinstallation');
        });

        T::run('Hilfen für andere Pakete: refreshTagSortAt()', static function () use ($probe, $tmp, $prefix, $pdo): void {
            $db = $prefix . 'v435';
            $pdo->exec("UPDATE `{$db}`.cms_posts SET published_at = '2025-01-01 12:00:00' WHERE id = 101");
            $result = $probe($tmp . '/current', $db, 'refresh_sort', '101');
            T::same([], $result['errors'] ?? ['?'], 'ohne Fehler');
            T::same(['2025-01-01 12:00:00'], array_values(array_unique($pdo->query("SELECT sort_at FROM `{$db}`.cms_post_tag_rel WHERE post_id = 101")->fetchAll(PDO::FETCH_COLUMN))), 'sort_at folgt dem neuen published_at');
            T::same('2024-04-01 10:00:00', (string) $pdo->query("SELECT MIN(sort_at) FROM `{$db}`.cms_post_tag_rel WHERE post_id = 102")->fetchColumn(), 'andere Beiträge unverändert');
        });

        T::run('Rückfall auf den Code von 4.3.5 nach dem Update auf v29', static function () use ($step, $tmp, $old, $prefix, $pdo, $structure): void {
            $db = $prefix . 'v435';
            $upgraded = $structure($db);
            $boot = $step($old, $db, 'boot');
            T::same(SchemaManager::SCHEMA_VERSION, $boot['schema'] ?? '', 'alter Code: Marke bleibt');
            T::same([], $boot['errors'] ?? ['?'], 'alter Code: erster Request ohne Fehler');
            T::same($upgraded, $structure($db), 'alter Code verändert die Struktur nicht');
            $oldUpdate = $step($old, $db, 'update');
            T::check(empty($oldUpdate['success']) && str_contains((string) ($oldUpdate['message'] ?? ''), 'Downgrade'), 'altes Datenbank-Update verweigert den Schema-Downgrade', (string) ($oldUpdate['message'] ?? ''));
            T::same($upgraded, $structure($db), 'altes Datenbank-Update verändert die Struktur nicht');
            T::same([], $step($tmp . '/current', $db, 'status')['missing'] ?? ['?'], 'aktueller Code danach: nichts fehlt');
        });
    }
} finally {
    foreach ($pdo->query("SHOW DATABASES LIKE " . $pdo->quote(str_replace('_', '\\_', $prefix) . '%'))->fetchAll(PDO::FETCH_COLUMN) as $name) {
        $pdo->exec("DROP DATABASE `{$name}`");
    }
    $removeTree($tmp);
}

T::finish();
