<?php
/**
 * Sicherung und Wiederherstellung gegen eine echte MariaDB/MySQL (Audit 4.2.0, AP-18.4 und AP-06.7).
 *
 * Praktischer Durchlauf von `CMS\Services\BackupService` in eigenen PHP-Prozessen (`harness.php`, je Schritt ein
 * Request): Neuinstallation über `SchemaManager::getSchemaQueries()`, Testdaten mit Umlauten, utf8mb4-Emoji, NULL,
 * Binärdaten (alle 256 Bytewerte), großem Text (2 MB), Zeitstempeln an der Zeitumstellung, generierten Spalten,
 * Fremdschlüssel, Sonderzeichen in Spalten- und Tabellennamen. Danach Datenbank- und Vollbackup ohne und mit
 * Verschlüsselung, `validateBackup()` mit Restore-Dry-Run, Wiederherstellung in eine zweite, leere Datenbank (neu
 * aufgesetzte Instanz, auch mit anderer Sitzungszone), nach Datenänderung in dieselbe Datenbank und aus einer
 * Offsite-Kopie (S3-Ziel als lokales Verzeichnis nachgebildet), jeweils mit Vergleich aller Tabellen (Struktur und
 * Zeilen). Beschädigte, gekürzte, ersetzte und manipulierte Backups, präparierte Datei-Archive, Symlink-Teile (auch verschlüsselt)
 * und ein fehlender Schlüssel werden abgelehnt;
 * die Ziel-Datenbank bleibt dabei unverändert (kein Teil-Restore, notfalls automatischer Rückfall auf den Snapshot).
 * Dazu Ablage außerhalb des Webroots, Schutzdateien, Rechte, Namen und Löschen. Die Offsite-Aufbewahrung prüft TESTS/s3-backup.
 *
 * Optional: läuft nur mit CMS_TEST_DB_HOST und CMS_TEST_DB_USER (Recht CREATE/DROP DATABASE), sonst Hinweis. Datenbanken
 * heißen `cmsbr<pid>_…` bzw. mit CMS_TEST_DB_PREFIX `<präfix><pid>_…`; aufgeräumt werden am Ende nur die mit diesem Anfang.
 *   CMS_TEST_DB_HOST=127.0.0.1 CMS_TEST_DB_USER=root CMS_TEST_DB_PASS=… php TESTS/backup-restore/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';
T::$verbose = in_array('-v', $argv ?? [], true);

$repo = dirname(__DIR__, 2);
$host = (string) getenv('CMS_TEST_DB_HOST');
$user = (string) getenv('CMS_TEST_DB_USER');
$pass = (string) getenv('CMS_TEST_DB_PASS');

if ($host === '' || $user === '' || !extension_loaded('pdo_mysql') || !class_exists(ZipArchive::class) || !extension_loaded('zlib') || !extension_loaded('sodium')) {
    T::run('Sicherung und Wiederherstellung gegen MySQL/MariaDB', static function (): void {
        T::info('übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/zip/zlib/sodium fehlt)');
    });
    T::finish();
}

$admin = new PDO('mysql:host=' . $host . ';charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tmp = sys_get_temp_dir() . '/cms-backup-restore-' . getmypid() . '-' . bin2hex(random_bytes(3));
$root = $tmp . '/cms/';
$backupRoot = $tmp . '/backups/';
$offsiteRoot = $tmp . '/backups-offsite/';
$bucket = $tmp . '/bucket';
$prefix = TestDatabasePrefix::resolve('cmsbr') . getmypid() . '_';
$databases = ['src' => $prefix . 'src', 'dst' => $prefix . 'dst', 'tz' => $prefix . 'tz', 'enc' => $prefix . 'enc', 'off' => $prefix . 'off', 'rot' => $prefix . 'rot'];

$removeTree = static function (string $dir) use (&$removeTree): void {
    foreach (is_dir($dir) && !is_link($dir) ? (scandir($dir) ?: []) : [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? $removeTree($path) : @unlink($path);
        }
    }
    is_link($dir) ? @unlink($dir) : @rmdir($dir);
};
register_shutdown_function(static function () use ($admin, $prefix, $tmp, $removeTree): void {
    foreach ($admin->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN) as $name) {
        if (str_starts_with((string) $name, $prefix)) {
            $admin->exec('DROP DATABASE IF EXISTS `' . str_replace('`', '``', (string) $name) . '`');
        }
    }
    $removeTree($tmp);
});

// Testinstallation: Core aus dem Repository (Symlink), eigene uploads/themes/plugins, Backup-Root außerhalb des CMS-Verzeichnisses.
mkdir($root . 'uploads/2026/12', 0755, true);
mkdir($root . 'themes/br-theme', 0755, true);
mkdir($root . 'plugins/br-plugin', 0755, true);
mkdir($bucket, 0700, true);
symlink($repo . '/CMS/core', $root . 'core');
$files = [
    'uploads/2026/12/bild-äöü.bin' => random_bytes(70000),
    'themes/br-theme/style.css' => "/* Thema 😀 */\n",
    'plugins/br-plugin/br-plugin.php' => "<?php\n// Plugin\n",
];
foreach ($files as $relative => $content) {
    file_put_contents($root . $relative, $content);
}
foreach ($databases as $name) {
    $admin->exec("DROP DATABASE IF EXISTS `{$name}`");
    $admin->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
}

/**
 * Ein Schritt in einem eigenen PHP-Prozess (siehe harness.php).
 *
 * @param array<string, string> $env zusätzliche Umgebungsvariablen (z. B. BR_ENCRYPTION_KEY)
 * @return array<string, mixed>
 */
$step = static function (string $db, string $action, string $name = '', array $options = []) use ($root, $backupRoot, $bucket): array {
    $prefixEnv = '';
    foreach (['CMS_TEST_DB_HOST', 'CMS_TEST_DB_USER', 'CMS_TEST_DB_PASS'] as $variable) {
        $prefixEnv .= $variable . '=' . escapeshellarg((string) getenv($variable)) . ' ';
    }
    foreach ($options['env'] ?? [] as $variable => $value) {
        $prefixEnv .= $variable . '=' . escapeshellarg($value) . ' ';
    }
    $arguments = [$root, $db, $options['backup_root'] ?? $backupRoot, $options['time_zone'] ?? 'Europe/Berlin', $action, $name, $bucket];
    $output = (string) shell_exec($prefixEnv . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/harness.php') . ' '
        . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1');
    $decoded = json_decode(trim((string) strrchr("\n" . trim($output), "\n")), true);

    return is_array($decoded) ? $decoded : ['exception' => 'Ausgabe ohne JSON: ' . substr(trim($output), 0, 2000)];
};

/**
 * Inhalt einer Datenbank: je Tabelle Struktur (SHOW CREATE TABLE ohne AUTO_INCREMENT-Zähler, Spalten-Zeichensatz über COLLATE) und alle Zeilen (in UTC,
 * jeder Wert hexadezimal, NULL unterscheidbar), sortiert. Die Protokollzeilen `backup_log_*` schreibt der Dienst erst
 * nach dem Dump; sie bleiben außen vor.
 *
 * @return array<string, array{create: string, rows: list<string>}>
 */
$snapshot = static function (string $db) use ($host, $user, $pass): array {
    $pdo = new PDO('mysql:host=' . $host . ';dbname=' . $db . ';charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET time_zone = '+00:00'");
    $tables = [];
    foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table, $type]) {
        if ($type !== 'BASE TABLE') {
            continue;
        }
        $quoted = '`' . str_replace('`', '``', (string) $table) . '`';
        $create = (string) $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_NUM)[1];
        $columns = $pdo->query('SHOW COLUMNS FROM ' . $quoted)->fetchAll(PDO::FETCH_COLUMN);
        $select = implode(', ', array_map(static fn (string $c): string => 'HEX(`' . str_replace('`', '``', $c) . '`)', $columns));
        $where = $table === 'cms_settings' ? " WHERE option_name NOT LIKE 'backup\\_log\\_%'" : '';
        $rows = array_map(static fn (array $row): string => (string) json_encode($row), $pdo->query("SELECT {$select} FROM {$quoted}{$where}")->fetchAll(PDO::FETCH_NUM));
        sort($rows);
        // MySQL 8.0 schreibt bei Spalten zusätzlich `CHARACTER SET x` vor dasselbe `COLLATE`, wenn die Standard-Kollation der
        // Datenbank abweicht (Wiederherstellung in eine frisch angelegte Datenbank); Zeichensatz und Kollation sind gleich.
        $create = (string) preg_replace(['/ AUTO_INCREMENT=\d+/', '/ CHARACTER SET \w+ COLLATE /'], ['', ' COLLATE '], $create);
        $tables[(string) $table] = ['create' => $create, 'rows' => $rows];
    }
    ksort($tables);

    return $tables;
};
$compare = static function (array $expected, array $actual, string $label): void {
    T::same(array_keys($expected), array_keys($actual), "{$label}: dieselben Tabellen");
    $structure = $rows = [];
    foreach ($expected as $table => $data) {
        if (($actual[$table]['create'] ?? null) !== $data['create']) {
            $structure[] = $table;
        }
        if (($actual[$table]['rows'] ?? null) !== $data['rows']) {
            $rows[] = $table;
        }
    }
    T::same([], $structure, "{$label}: Struktur aller Tabellen gleich");
    T::same([], $rows, "{$label}: Zeilen aller Tabellen gleich (" . array_sum(array_map(static fn (array $d): int => count($d['rows']), $expected)) . ' Zeilen)');
};
$connect = static fn (string $db): PDO => new PDO('mysql:host=' . $host . ';dbname=' . $db . ';charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$backupDirectories = static fn (string $directory): array => array_map('basename', glob($directory . '*_backup_*', GLOB_ONLYDIR) ?: []);
$fileHashes = static function () use ($root, $files): array {
    $hashes = [];
    foreach (['uploads', 'themes', 'plugins'] as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $hashes[substr($file->getPathname(), strlen($root))] = hash_file('sha256', $file->getPathname());
        }
    }
    ksort($hashes);

    return $hashes;
};
$gunzip = static fn (string $path): string => (string) gzdecode((string) file_get_contents($path));

$bigText = str_repeat("Großer Text mit Umlauten äöüß, Emoji 😀🚀, Anführungszeichen ' \" ` ; -- /* */ \\ \\n und Zeilen\n", 20000);
$binary = implode('', array_map('chr', range(0, 255))) . "\0'\";\\\n\r\x1a";
// Spaltennamen mit Anführungszeichen, Semikolon, Backtick, Backslash und Umlaut (MariaDB erlaubt in Bezeichnern nur BMP-Zeichen).
$specialColumns = ["it's", 'semi;colon', 'dq"uote', 'back`tick', 'Ümlaut é', 'back\\slash'];
$plainBackup = $encryptedBackup = $fullBackup = '';
$source = $sourceEncrypted = $sourceFull = [];

T::run('Installation und Testdaten', static function () use ($step, $databases, $connect, $bigText, $binary, $specialColumns): void {
    $install = $step($databases['src'], 'install');
    T::same([], $install['install_errors'] ?? ['keine Ausgabe: ' . ($install['exception'] ?? '')], 'Neuinstallation ohne Fehler');
    T::same('+01:00', (string) ($install['session_before']['time_zone'] ?? ''), 'Sitzungszone der Quelle: Europe/Berlin im Dezember');
    foreach (['dst', 'tz', 'enc', 'off'] as $target) {
        $result = $step($databases[$target], 'install');
        T::same([], $result['install_errors'] ?? [(string) ($result['exception'] ?? '')], "Zielinstallation {$target} angelegt");
    }

    $pdo = $connect($databases['src']);
    $pdo->exec("SET time_zone = '+01:00'");
    // Zeitstempel in der Sommerzeit und an der Umstellung (29.03.2026, 02:00 → 03:00 MEZ/MESZ).
    $pdo->prepare('INSERT INTO cms_users (username, email, password, display_name, role, created_at, last_login) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute(['jürgen', 'jürgen@example.test', password_hash('x', PASSWORD_DEFAULT), "Jürgen 😀 O'Brien \"\\\"", 'admin', '2026-03-29 01:30:00', '2026-07-01 12:00:00']);
    $userId = (int) $pdo->lastInsertId();
    $post = $pdo->prepare('INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, published_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $post->execute(['Ärger mit Öl 🚀', 'aerger-mit-oel', $bigText, null, 'published', $userId, '2026-12-24 18:00:00']);
    $post->execute(["Zeile1\nZeile2\r\n\tTab; DROP TABLE cms_users; --", 'sql-im-titel', "<p>' OR 1=1; -- \\'</p>", '', 'draft', $userId, null]);
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('br_unicode', 'Grüße 🌍 中文 עברית', 1)");

    // Tabellen eines Plugins: Binärdaten, NULL, generierte Spalte, Fremdschlüssel, Sonderzeichen in Spalten- und Tabellennamen.
    $columns = implode(', ', array_map(static fn (string $c): string => '`' . str_replace('`', '``', $c) . '` VARCHAR(40) NULL', $specialColumns));
    $pdo->exec("CREATE TABLE cms_br_data (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NULL,
        payload BLOB NULL,
        note TEXT NULL COMMENT 'Kommentar mit Ümlaut und ''Apostroph''',
        amount DECIMAL(20,6) NULL,
        ratio DOUBLE NULL,
        happened_at TIMESTAMP NULL DEFAULT NULL,
        local_at DATETIME NULL,
        note_length INT AS (CHAR_LENGTH(note)) VIRTUAL,
        {$columns},
        CONSTRAINT fk_br_data_user FOREIGN KEY (user_id) REFERENCES cms_users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $placeholders = implode(', ', array_fill(0, count($specialColumns), '?'));
    $quotedSpecial = implode(', ', array_map(static fn (string $c): string => '`' . str_replace('`', '``', $c) . '`', $specialColumns));
    $insert = $pdo->prepare("INSERT INTO cms_br_data (id, user_id, payload, note, amount, ratio, happened_at, local_at, {$quotedSpecial}) VALUES (?, ?, ?, ?, ?, ?, ?, ?, {$placeholders})");
    $pdo->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_AUTO_VALUE_ON_ZERO')");
    $insert->execute([0, $userId, $binary, 'Ü', '12345678901234.123456', 0.1, '2026-03-29 03:30:00', '2026-03-29 02:30:00', "'", ';', '"', '`', '😀', '\\']);
    $insert->execute([7, null, null, null, null, null, null, null, null, null, null, null, null, null]);
    $insert->execute([8, $userId, '', '', '0', -0.0, '1970-01-01 01:00:01', '0001-01-01 00:00:00', '', '', '', '', '', '']);
    $pdo->exec("CREATE TABLE `cms_br-extra` (id INT UNSIGNED NOT NULL PRIMARY KEY, `wert ä` VARCHAR(20) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO `cms_br-extra` VALUES (1, 'Bindestrich')");
    T::same(3, (int) $pdo->query('SELECT COUNT(*) FROM cms_br_data')->fetchColumn(), 'Testzeilen angelegt (auch id 0)');
});

T::run('Ablage: außerhalb des Webroots, Schutzdateien, Rechte', static function () use ($step, $databases, $backupRoot, $root): void {
    $list = $step($databases['src'], 'list');
    T::same(false, $list['storage']['inside_webroot'] ?? null, 'CMS_BACKUP_PATH außerhalb des CMS-Verzeichnisses: nicht im Webroot');
    T::same(true, $list['storage']['custom_path'] ?? null, 'eigener Pfad erkannt');
    T::same(0, fileperms($backupRoot) & 0007, 'Backup-Root ohne Rechte für andere Konten (angelegt mit 0750)');
    T::check(str_contains((string) @file_get_contents($backupRoot . '.htaccess'), 'Require all denied') && is_file($backupRoot . 'index.html'), '.htaccess (Require all denied) und leere index.html');

    $default = $step($databases['src'], 'list', '', ['backup_root' => '-']);
    T::same(true, $default['storage']['inside_webroot'] ?? null, 'ohne CMS_BACKUP_PATH: Standardpfad backups/ im Webroot wird als solcher gemeldet');
    T::check(str_contains((string) @file_get_contents($root . 'backups/.htaccess'), 'Require all denied'), 'Standardpfad: Schutzdatei angelegt');
});

T::run('Datenbank-Backup ohne Verschlüsselung', static function () use ($step, $databases, $backupRoot, $snapshot, $gunzip, &$plainBackup, &$source): void {
    $result = $step($databases['src'], 'backup-db');
    $plainBackup = (string) ($result['result']['name'] ?? '');
    T::check(!empty($result['result']['success']), 'createStandaloneDatabaseBackup() erfolgreich', (string) ($result['result']['error'] ?? $result['exception'] ?? ''));
    $source = $snapshot($databases['src']);
    T::check(preg_match('/^database_backup_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(?:-\d{1,2})?$/', $plainBackup) === 1, 'Name aus Zeitstempel (Schutz über Ablageort und Sperre, nicht über den Namen)');
    $manifest = json_decode((string) @file_get_contents($backupRoot . $plainBackup . '/manifest.json'), true) ?: [];
    T::same('database', $manifest['type'] ?? null, 'Manifest: Typ database');
    T::check(strlen((string) ($manifest['checksums']['database']['value'] ?? '')) === 64, 'Manifest: SHA-256 des Dumps');
    T::check(!isset($manifest['encryption']) && str_ends_with((string) ($manifest['database'] ?? ''), '.sql.gz'), 'unverschlüsselt, gzip-komprimiert');
    $dump = $gunzip($backupRoot . $plainBackup . '/' . (string) ($manifest['database'] ?? ''));
    T::check(str_contains($dump, "SET time_zone = '+00:00';"), 'Dump legt die Zone der Zeitstempel fest (UTC)');
    T::check(str_contains($dump, 'CREATE TABLE `cms_br-extra`'), 'Tabelle mit Bindestrich im Namen ist im Dump');
    T::check(str_ends_with($dump, "SET FOREIGN_KEY_CHECKS=1;\n"), 'Dump endet mit der Abschlusszeile');
    preg_match('/^INSERT INTO `cms_br_data` \(([^)]*)\)/m', $dump, $insert);
    T::check(isset($insert[1]) && !str_contains($insert[1], 'note_length') && str_contains($insert[1], "`it's`"), 'generierte Spalte ohne Wert im Dump (berechnet die Datenbank), Sonderzeichen-Spalten gequotet');
});

T::run('Vorprüfung (Preflight) gegen die echte Datenbank (4.3.0, W1.3)', static function () use ($step, $databases): void {
    $result = $step($databases['src'], 'preflight');
    $profiles = (array) ($result['result'] ?? []);
    T::same(['general', 'backup', 'schema', 'update'], array_keys($profiles), 'vier Profile geprüft', (string) ($result['exception'] ?? ''));
    $has = static fn (string $profile, string $entry): bool => in_array($entry, (array) ($profiles[$profile] ?? []), true);
    foreach (['general', 'backup', 'schema', 'update'] as $profile) {
        T::check($has($profile, 'database=ok') && $has($profile, 'update_lock=ok'), $profile . ': Datenbank erreichbar, keine Wartungssperre', T::export($profiles[$profile] ?? []));
        T::check(!in_array('check_failed', (array) ($result['codes'][$profile] ?? ['fehlt']), true), $profile . ': keine Prüfung ist mit einem Fehler abgebrochen', T::export($result['codes'][$profile] ?? null));
    }
    T::check($has('general', 'schema=ok') && $has('backup', 'schema=ok'), 'frisch installiertes Schema gilt als aktuell', T::export([$profiles['general'] ?? [], $profiles['backup'] ?? []]));
    T::check($has('schema', 'backup=ok'), 'Profil schema: das eben erstellte Backup zählt als frische Sicherung', T::export($profiles['schema'] ?? []));
    T::check($has('update', 'maintenance=info') && $has('update', 'signature=info'), 'Profil update: Wartungsmodus und Signatur nur als Hinweis', T::export($profiles['update'] ?? []));
});

T::run('Prüfung mit Restore-Dry-Run', static function () use ($step, $databases, $plainBackup): void {
    $result = $step($databases['src'], 'validate', $plainBackup)['result'] ?? [];
    T::same(0, $result['summary']['blocked_count'] ?? null, 'keine blockierende Prüfung');
    T::same('ok', $result['checks'][1]['status'] ?? null, 'SHA-256 stimmt mit dem Manifest');
    T::same(true, $result['restore_dry_run']['performed'] ?? null, 'Dry-Run in einer temporären Datenbank ausgeführt');
    $tables = array_column($result['restore_dry_run']['tables'] ?? [], 'status', 'table');
    T::same(['cms_users' => 'ok', 'cms_settings' => 'warning', 'cms_pages' => 'ok', 'cms_posts' => 'ok'], $tables, 'Zeilenzahlen wie live (settings: Protokollzeile des Backups kommt erst nach dem Dump)');
});

T::run('Wiederherstellung in eine leere Datenbank (neu aufgesetzte Instanz)', static function () use ($step, $databases, $plainBackup, $snapshot, $compare, $source, $backupRoot): void {
    $result = $step($databases['dst'], 'restore', $plainBackup);
    T::check(!empty($result['result']['success']), 'restoreBackup() erfolgreich', (string) ($result['exception'] ?? ''));
    T::check(is_dir($backupRoot . (string) ($result['result']['rollback_backup'] ?? '-')), 'vorher Rollback-Snapshot angelegt');
    T::same($result['session_before'] ?? null, $result['session_after'] ?? null, 'Sitzung (Zeitzone, sql_mode) nach der Wiederherstellung wie vorher');
    $compare($source, $snapshot($databases['dst']), 'leere Datenbank');
});

T::run('Wiederherstellung mit anderer Sitzungszone (Zeitumstellung, Umzug)', static function () use ($step, $databases, $plainBackup, $snapshot, $compare, $source): void {
    $result = $step($databases['tz'], 'restore', $plainBackup, ['time_zone' => 'Europe/Helsinki']);
    T::same('+02:00', (string) ($result['session_before']['time_zone'] ?? ''), 'Sitzungszone des Ziels +02:00');
    T::check(!empty($result['result']['success']), 'restoreBackup() erfolgreich', (string) ($result['exception'] ?? ''));
    $compare($source, $snapshot($databases['tz']), 'andere Sitzungszone');
});

T::run('Wiederherstellung nach Datenänderung', static function () use ($step, $databases, $plainBackup, $snapshot, $compare, $source, $connect): void {
    $pdo = $connect($databases['src']);
    $pdo->exec("UPDATE cms_posts SET title = 'geändert', content = NULL");
    $pdo->exec('DELETE FROM cms_br_data WHERE id = 7');
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('br_neu', 'nach dem Backup')");
    $pdo->exec('DROP TABLE `cms_br-extra`');
    $result = $step($databases['src'], 'restore', $plainBackup);
    T::check(!empty($result['result']['success']), 'restoreBackup() erfolgreich', (string) ($result['exception'] ?? ''));
    $compare($source, $snapshot($databases['src']), 'nach Datenänderung');
});

// Audit 4.3.6 (PERF-08, Nachprüfung): Web-Requests merken sich tableExists()/columnExists() in cache/db_runtime_exists_*.flag. Die
// Wiederherstellung (auch `cli.php backup:restore` auf der Konsole) muss diesen Stand verwerfen, sonst halten Web-Requests eine
// später hinzugefügte und mit dem Dump verschwundene Spalte bis zu einer Stunde für vorhanden (ensureColumnExists() legt sie nicht
// neu an, Abfragen scheitern mit „Unknown column“).
T::run('Wiederherstellung verwirft den Existenz-Cache der Web-Requests (Audit 4.3.6 PERF-08)', static function () use ($step, $databases, $plainBackup): void {
    $keep = ['env' => ['BR_KEEP_SCHEMA_FLAGS' => '1']];
    $file = (string) ($step($databases['src'], 'schema-cache-file', '', $keep)['file'] ?? '');
    T::check(str_contains($file, '/cache/db_runtime_exists_'), 'Pfad des Existenz-Caches auch auf der Konsole bekannt (' . $file . ')');
    if ($file === '') {
        return;
    }
    file_put_contents($file, (string) json_encode(['t:cms_br_plugin_later' => [true, time()], 'c:cms_br_data.br_later_col' => [true, time()]]));
    $result = $step($databases['src'], 'restore', $plainBackup, $keep);
    T::check(!empty($result['result']['success']), 'restoreBackup() erfolgreich', (string) ($result['exception'] ?? ''));
    clearstatcache();
    $entries = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
    T::check(!isset($entries['t:cms_br_plugin_later']), 'Treffer für eine Tabelle außerhalb des Dumps verworfen', (string) json_encode($entries));
    T::check(!isset($entries['c:cms_br_data.br_later_col']), 'Treffer für eine Spalte außerhalb des Dumps verworfen', (string) json_encode($entries));
    @unlink($file);
});

T::run('Verschlüsseltes Backup', static function () use ($step, $databases, $backupRoot, $snapshot, $compare, $backupDirectories, &$encryptedBackup, &$sourceEncrypted): void {
    T::same(true, $step($databases['src'], 'encrypt-on')['enabled'] ?? null, 'Verschlüsselung eingeschaltet');
    $result = $step($databases['src'], 'backup-db');
    $encryptedBackup = (string) ($result['result']['name'] ?? '');
    T::check(!empty($result['result']['success']), 'verschlüsseltes Backup erstellt', (string) ($result['result']['error'] ?? $result['exception'] ?? ''));
    $sourceEncrypted = $snapshot($databases['src']);
    $manifest = json_decode((string) @file_get_contents($backupRoot . $encryptedBackup . '/manifest.json'), true) ?: [];
    T::same('cmsenc2', $manifest['encryption']['format'] ?? null, 'Manifest: Format cmsenc2');
    $file = $backupRoot . $encryptedBackup . '/' . (string) ($manifest['database'] ?? '');
    $content = (string) @file_get_contents($file);
    T::check(str_ends_with($file, '.sql.gz.enc') && str_starts_with($content, "CMSENC2\0"), 'Datei .sql.gz.enc mit CMSENC2-Kopf');
    T::same([basename($file), 'manifest.json'], array_values(array_diff(scandir($backupRoot . $encryptedBackup) ?: [], ['.', '..'])), 'kein Klartext-Dump neben der verschlüsselten Datei');
    T::check(@gzdecode(substr($content, 8)) === false && !str_contains($content, 'cms_users'), 'Inhalt nicht lesbar');

    $validation = $step($databases['src'], 'validate', $encryptedBackup)['result'] ?? [];
    T::same('ok', array_column($validation['checks'] ?? [], 'status', 'label')['Datenbank-Dump Entschlüsselung'] ?? null, 'validateBackup(): entschlüsselt und authentifiziert');
    T::same(true, $validation['restore_dry_run']['performed'] ?? null, 'Dry-Run mit dem entschlüsselten Dump');

    $restore = $step($databases['enc'], 'restore', $encryptedBackup);
    T::check(!empty($restore['result']['success']), 'Wiederherstellung in eine leere Datenbank', (string) ($restore['exception'] ?? ''));
    $compare($sourceEncrypted, $snapshot($databases['enc']), 'verschlüsselt');
    T::same([], array_values(array_filter(scandir($backupRoot) ?: [], static fn (string $e): bool => str_starts_with($e, '.decrypt-'))), 'entschlüsselte Arbeitskopie gelöscht');

    $before = $snapshot($databases['dst']);
    $count = count($backupDirectories($backupRoot));
    $foreign = $step($databases['dst'], 'restore', $encryptedBackup, ['env' => ['BR_ENCRYPTION_KEY' => str_repeat('f', 64)]]);
    T::check(str_contains((string) ($foreign['exception'] ?? ''), 'Schlüssel'), 'andere Installation ohne den Schlüssel: abgelehnt', (string) json_encode($foreign));
    T::same($before, $snapshot($databases['dst']), 'Ziel-Datenbank unverändert');
    T::same($count, count($backupDirectories($backupRoot)), 'kein Snapshot angelegt (Abbruch vor jeder Änderung)');
});

T::run('Vollbackup mit Dateien (verschlüsselt)', static function () use ($step, $databases, $root, $snapshot, $compare, $connect, $fileHashes, &$fullBackup, &$sourceFull): void {
    $hashes = $fileHashes();
    $result = $step($databases['src'], 'backup-full');
    $fullBackup = (string) ($result['result']['name'] ?? '');
    T::check(!empty($result['result']['success']) && str_ends_with((string) ($result['result']['manifest']['files'] ?? ''), '.zip.enc'), 'createFullBackup(): Datenbank und Dateien verschlüsselt', (string) ($result['result']['error'] ?? $result['exception'] ?? ''));
    $sourceFull = $snapshot($databases['src']);

    file_put_contents($root . 'uploads/2026/12/bild-äöü.bin', 'überschrieben');
    unlink($root . 'themes/br-theme/style.css');
    file_put_contents($root . 'plugins/br-plugin/neu.php', '<?php');
    $connect($databases['src'])->exec("UPDATE cms_users SET display_name = 'geändert'");

    // Audit 4.3 F7-4: Reste eines abgebrochenen Laufs aus 4.3.2 (ohne Punkt, ohne Schutzdateien, 7 Stunden alt).
    $staleStage = '365cms_restore_stage_' . bin2hex(random_bytes(8));
    $staleRollback = '365cms_restore_rollback_' . bin2hex(random_bytes(8));
    mkdir($root . $staleStage . '/uploads/member', 0755, true);
    file_put_contents($root . $staleStage . '/uploads/member/privat.pdf', 'privat');
    mkdir($root . $staleRollback . '/uploads', 0755, true);
    file_put_contents($root . $staleRollback . '/uploads/einzige-kopie.jpg', 'einzige Kopie');
    touch($root . $staleStage, time() - 7 * 3600);
    touch($root . $staleRollback, time() - 7 * 3600);
    T::same(2, $step($databases['src'], 'list')['storage']['restore_leftovers'] ?? null, 'getStorageStatus(): Reste vor der Wiederherstellung gemeldet');

    $restore = $step($databases['src'], 'restore', $fullBackup);
    T::check(!empty($restore['result']['success']) && !empty($restore['result']['restored_files']), 'Datenbank und Dateien wiederhergestellt', (string) ($restore['exception'] ?? ''));
    T::same($hashes, $fileHashes(), 'uploads/themes/plugins byte-gleich, später angelegte Datei entfernt');
    $compare($sourceFull, $snapshot($databases['src']), 'Vollbackup');
    T::check(!file_exists($root . $staleStage), 'Audit 4.3 F7-4: altes Staging-Verzeichnis unter der Sperre gelöscht');
    T::same('einzige Kopie', (string) @file_get_contents($root . $staleRollback . '/uploads/einzige-kopie.jpg'), 'Audit 4.3 F7-4: Rückfall-Verzeichnis mit Inhalt bleibt');
    T::check(str_contains((string) @file_get_contents($root . $staleRollback . '/.htaccess'), 'Require all denied') && is_file($root . $staleRollback . '/index.html'), 'Audit 4.3 F7-4: Rückfall-Verzeichnis nachträglich gesperrt');
    T::same([$staleRollback], array_values(array_filter(scandir($root) ?: [], static fn (string $e): bool => preg_match('/^\.?365cms_restore_/', $e) === 1)), 'keine eigenen Staging-/Rollback-Verzeichnisse zurückgelassen (mit und ohne Punkt)');
    T::same(1, $step($databases['src'], 'list')['storage']['restore_leftovers'] ?? null, 'getStorageStatus(): nur das Rückfall-Verzeichnis bleibt gemeldet');
    exec('rm -rf ' . escapeshellarg($root . $staleRollback));
});

T::run('Offsite-Kopie (S3-Ziel als Verzeichnis nachgebildet) und Wiederherstellung daraus', static function () use ($step, $databases, $bucket, $offsiteRoot, $snapshot, $compare, $plainBackup, &$fullBackup, &$sourceFull): void {
    $upload = $step($databases['src'], 'offsite', $fullBackup);
    T::check(!empty($upload['result']['success']), 'verschlüsseltes Vollbackup hochgeladen', (string) json_encode($upload));
    $objects = glob($bucket . '/backups/site-a/' . $fullBackup . '/*') ?: [];
    T::same(3, count($objects), 'drei Objekte: Dump, Archiv, Manifest');
    foreach ($objects as $object) {
        T::check(basename($object) === 'manifest.json' || str_starts_with((string) file_get_contents($object), "CMSENC2\0"), basename($object) . ': nur verschlüsselt außer Haus');
    }
    T::check(empty($step($databases['src'], 'offsite', $plainBackup)['result']['success']), 'Klartext-Backup wird nicht hochgeladen');

    // Desaster: lokaler Backup-Root verloren, Objekte vom Ziel in einen neuen Root kopiert.
    mkdir($offsiteRoot . $fullBackup, 0750, true);
    foreach ($objects as $object) {
        copy($object, $offsiteRoot . $fullBackup . '/' . basename($object));
    }
    $restore = $step($databases['off'], 'restore', $fullBackup, ['backup_root' => $offsiteRoot]);
    T::check(!empty($restore['result']['success']), 'Wiederherstellung aus der Offsite-Kopie', (string) ($restore['exception'] ?? ''));
    $compare($sourceFull, $snapshot($databases['off']), 'Offsite');
});

T::run('Beschädigte und manipulierte Backups werden abgelehnt (kein Teil-Restore)', static function () use ($step, $databases, $backupRoot, $root, $fileHashes, $snapshot, $backupDirectories, $connect, $gunzip, $plainBackup, $encryptedBackup): void {
    // Ziel weicht vom Backup ab, damit ein Teil-Restore sichtbar würde.
    $connect($databases['dst'])->exec("UPDATE cms_br_data SET note = 'Zielstand'");
    $copy = static function (string $from, string $to) use ($backupRoot): string {
        mkdir($backupRoot . $to, 0755);
        foreach (glob($backupRoot . $from . '/*') ?: [] as $file) {
            copy($file, $backupRoot . $to . '/' . basename($file));
        }

        return $backupRoot . $to . '/';
    };
    $manifestOf = static fn (string $dir): array => json_decode((string) file_get_contents($dir . 'manifest.json'), true) ?: [];
    $rejected = static function (string $name, string $expected, string $label, bool $snapshotAllowed = false) use ($step, $databases, $snapshot, $backupDirectories, $backupRoot): void {
        $before = $snapshot($databases['dst']);
        $count = count($backupDirectories($backupRoot));
        $result = $step($databases['dst'], 'restore', $name);
        T::check(empty($result['result']['success']) && str_contains((string) ($result['exception'] ?? ''), $expected), "{$label}: abgelehnt ({$expected})", (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        T::check($before === $snapshot($databases['dst']), "{$label}: Ziel-Datenbank unverändert");
        if (!$snapshotAllowed) {
            T::same($count, count($backupDirectories($backupRoot)), "{$label}: Abbruch vor dem Snapshot");
        }
    };
    $plainDump = (string) ($manifestOf($backupRoot . $plainBackup . '/')['database'] ?? '');

    $dir = $copy($plainBackup, 'database_backup_2026-01-01_00-00-01');
    $bytes = (string) file_get_contents($dir . $plainDump);
    $bytes[(int) (strlen($bytes) / 2)] = chr(ord($bytes[(int) (strlen($bytes) / 2)]) ^ 0x01);
    file_put_contents($dir . $plainDump, $bytes);
    $rejected('database_backup_2026-01-01_00-00-01', 'SHA-256', 'ein Bit gekippt');
    $validation = $step($databases['dst'], 'validate', 'database_backup_2026-01-01_00-00-01')['result'] ?? [];
    T::same('blocked', $validation['summary']['status'] ?? null, 'validateBackup(): blockiert');

    $dir = $copy($plainBackup, 'database_backup_2026-01-01_00-00-02');
    file_put_contents($dir . $plainDump, substr((string) file_get_contents($dir . $plainDump), 0, (int) (filesize($dir . $plainDump) / 2)));
    $rejected('database_backup_2026-01-01_00-00-02', 'SHA-256', 'gekürzt');

    $dir = $copy($plainBackup, 'database_backup_2026-01-01_00-00-03');
    unlink($dir . 'manifest.json');
    $rejected('database_backup_2026-01-01_00-00-03', 'Wiederherstellung abgebrochen', 'Manifest fehlt');

    $dir = $copy($plainBackup, 'database_backup_2026-01-01_00-00-04');
    unlink($dir . $plainDump);
    $rejected('database_backup_2026-01-01_00-00-04', 'Datenbank-Dump fehlt', 'Dump fehlt');

    // Verschlüsselt: Austausch gegen Klartext bzw. veränderter Inhalt bei passend nachgerechneter Prüfsumme.
    $encryptedDump = (string) ($manifestOf($backupRoot . $encryptedBackup . '/')['database'] ?? '');
    $dir = $copy($encryptedBackup, 'database_backup_2026-01-01_00-00-05');
    copy($backupRoot . $plainBackup . '/' . $plainDump, $dir . $encryptedDump);
    $manifest = $manifestOf($dir);
    $manifest['checksums']['database']['value'] = hash_file('sha256', $dir . $encryptedDump);
    file_put_contents($dir . 'manifest.json', json_encode($manifest));
    $rejected('database_backup_2026-01-01_00-00-05', 'nicht', 'verschlüsselte Datei gegen Klartext getauscht');

    $dir = $copy($encryptedBackup, 'database_backup_2026-01-01_00-00-06');
    $bytes = (string) file_get_contents($dir . $encryptedDump);
    $bytes[strlen($bytes) - 40] = chr(ord($bytes[strlen($bytes) - 40]) ^ 0x01);
    file_put_contents($dir . $encryptedDump, $bytes);
    $manifest = $manifestOf($dir);
    $manifest['checksums']['database']['value'] = hash('sha256', $bytes);
    file_put_contents($dir . 'manifest.json', json_encode($manifest));
    $rejected('database_backup_2026-01-01_00-00-06', 'entschlüsselt', 'verschlüsselt, Inhalt verändert und Prüfsumme nachgerechnet');

    // Vollbackup mit präpariertem Datei-Archiv (Pfad nach außen bzw. Core-Verzeichnis) und passend nachgerechneten Prüfsummen.
    foreach (['09' => ['uploads/../../ausbruch.php', 'unsichere Pfade'], '10' => ['core/Bootstrap.php', 'nicht erlaubte Zielpfade']] as $suffix => [$entry, $reason]) {
        $dir = $copy($plainBackup, 'full_backup_2026-01-01_00-00-' . $suffix);
        $zip = new ZipArchive();
        $zip->open($dir . 'files.zip', ZipArchive::CREATE);
        $zip->addFromString('uploads/ok.txt', 'ok');
        $zip->addFromString($entry, '<?php echo 1;');
        $zip->close();
        $manifest = $manifestOf($dir);
        $manifest['type'] = 'full';
        $manifest['files'] = 'files.zip';
        $manifest['checksums']['files'] = ['algorithm' => 'sha256', 'value' => hash_file('sha256', $dir . 'files.zip')];
        file_put_contents($dir . 'manifest.json', json_encode($manifest));
        $rejected('full_backup_2026-01-01_00-00-' . $suffix, $reason, 'Datei-Archiv mit ' . $entry);
    }
    T::check(!file_exists(dirname($backupRoot) . '/ausbruch.php') && !file_exists(dirname($backupRoot) . '/cms/ausbruch.php'), 'nichts außerhalb der Zielverzeichnisse geschrieben');

    // Audit 4.3 CLI-02: Teile als Symlink nach außerhalb des Backup-Roots (Klartext, verschlüsselt, Datei-Archiv). Die Sicherung
    // gilt als unvollständig; validate blockiert ohne Dry-Run, restore bricht vor dem Snapshot ab.
    $outside = dirname($backupRoot) . '/outside/';
    mkdir($outside, 0755);
    $dir = $copy($plainBackup, 'database_backup_2026-01-01_00-00-11');
    rename($dir . $plainDump, $outside . 'a-' . $plainDump);
    symlink($outside . 'a-' . $plainDump, $dir . $plainDump);
    $rejected('database_backup_2026-01-01_00-00-11', 'symbolischer Link', 'Dump als Symlink nach außen');
    $validation = $step($databases['dst'], 'validate', 'database_backup_2026-01-01_00-00-11')['result'] ?? [];
    T::same(['blocked', 'blocked', []], [$validation['summary']['status'] ?? null, $validation['restore_dry_run']['status'] ?? null, $validation['table_probes'] ?? null], 'Dump als Symlink: validate blockiert, kein Dry-Run, keine Tabellenproben', (string) json_encode($validation, JSON_UNESCAPED_UNICODE));
    $listed = array_column($step($databases['dst'], 'list')['result'] ?? [], 'status', 'name');
    T::same('incomplete', $listed['database_backup_2026-01-01_00-00-11'] ?? null, 'Dump als Symlink: Liste zeigt unvollständig');

    $dir = $copy($encryptedBackup, 'database_backup_2026-01-01_00-00-12');
    rename($dir . $encryptedDump, $outside . 'b-' . $encryptedDump);
    symlink($outside . 'b-' . $encryptedDump, $dir . $encryptedDump);
    $rejected('database_backup_2026-01-01_00-00-12', 'symbolischer Link', 'verschlüsselter Dump als Symlink nach außen');

    $dir = $copy($plainBackup, 'full_backup_2026-01-01_00-00-13');
    $zip = new ZipArchive();
    $zip->open($outside . 'files.zip', ZipArchive::CREATE);
    $zip->addFromString('uploads/ok.txt', 'ok');
    $zip->close();
    symlink($outside . 'files.zip', $dir . 'files.zip');
    $manifest = $manifestOf($dir);
    $manifest['type'] = 'full';
    $manifest['files'] = 'files.zip';
    $manifest['checksums']['files'] = ['algorithm' => 'sha256', 'value' => hash_file('sha256', $outside . 'files.zip')];
    file_put_contents($dir . 'manifest.json', json_encode($manifest));
    $rejected('full_backup_2026-01-01_00-00-13', 'symbolischer Link', 'Datei-Archiv als Symlink nach außen');

    // 4.3.5 (AP-06.5/S7): Eintrag `uploads/x` als Datei und als Verzeichnis (beide Reihenfolgen) lehnt schon die Vorprüfung ab,
    // vor dem Snapshot. Bis 4.3.4 ließ sie das Archiv durch und erst extractTo() scheiterte im Staging.
    $hashes = $fileHashes();
    foreach (['14a' => ['uploads/x', 'uploads/x/y.txt'], '14b' => ['uploads/x/y.txt', 'uploads/x']] as $suffix => $order) {
        $name = 'full_backup_2026-01-01_00-00-' . $suffix;
        $dir = $copy($plainBackup, $name);
        unlink($dir . $plainDump);
        $zip = new ZipArchive();
        $zip->open($dir . 'files.zip', ZipArchive::CREATE);
        $zip->addFromString('uploads/ok.txt', 'ok');
        foreach ($order as $entry) {
            $zip->addFromString($entry, $entry === 'uploads/x' ? 'Datei' : 'unter der Datei');
        }
        $zip->close();
        $manifest = $manifestOf($dir);
        unset($manifest['database'], $manifest['checksums']['database']);
        $manifest['type'] = 'full';
        $manifest['files'] = 'files.zip';
        $manifest['checksums']['files'] = ['algorithm' => 'sha256', 'value' => hash_file('sha256', $dir . 'files.zip')];
        file_put_contents($dir . 'manifest.json', json_encode($manifest));
        $rejected($name, 'Datei und einen Ordner gleichen Namens', 'Datei-Archiv mit Datei/Ordner-Kollision (' . implode(' vor ', $order) . ')');
    }
    T::same($hashes, $fileHashes(), 'Datei/Ordner-Kollision: uploads/themes/plugins unverändert');

    // Audit 4.3 F7-4: Das Entpacken scheitert erst im Staging (Dateiname über 255 Byte, die Vorprüfung lässt das Archiv durch;
    // bis 4.3.4 prüfte dieser Fall eine Datei/Ordner-Kollision, die seit 4.3.5 die Vorprüfung ablehnt). Kein Live-Verzeichnis
    // wird angefasst, kein Arbeitsverzeichnis bleibt liegen.
    $dir = $copy($plainBackup, 'full_backup_2026-01-01_00-00-14');
    unlink($dir . $plainDump);
    $zip = new ZipArchive();
    $zip->open($dir . 'files.zip', ZipArchive::CREATE);
    $zip->addFromString('uploads/ok.txt', 'ok');
    $zip->addFromString('uploads/' . str_repeat('n', 300) . '.txt', 'Name zu lang für das Dateisystem');
    $zip->close();
    $manifest = $manifestOf($dir);
    unset($manifest['database'], $manifest['checksums']['database']);
    $manifest['type'] = 'full';
    $manifest['files'] = 'files.zip';
    $manifest['checksums']['files'] = ['algorithm' => 'sha256', 'value' => hash_file('sha256', $dir . 'files.zip')];
    file_put_contents($dir . 'manifest.json', json_encode($manifest));
    $hashes = $fileHashes();
    $rejected('full_backup_2026-01-01_00-00-14', 'entpackt', 'Datei-Archiv, das sich nicht entpacken lässt', true);
    T::same($hashes, $fileHashes(), 'Entpacken gescheitert: uploads/themes/plugins unverändert');
    T::same([], array_values(array_filter(scandir($root) ?: [], static fn (string $e): bool => preg_match('/^\.?365cms_restore_/', $e) === 1)), 'Entpacken gescheitert: kein Staging- oder Rückfall-Verzeichnis zurückgelassen');

    // Altformat ohne Manifest und Prüfsumme (einzelne SQL-Datei im Backup-Root): gekürzt an einer Anweisungsgrenze und mitten
    // in einer Anweisung. Die Wiederherstellung muss scheitern und den vorherigen Stand zurückspielen.
    $dump = $gunzip($backupRoot . $plainBackup . '/' . $plainDump);
    $cut = (int) strpos($dump, 'DROP TABLE IF EXISTS `cms_posts`;');
    file_put_contents($backupRoot . 'database_2026-01-01_00-00-07.sql', substr($dump, 0, $cut));
    $rejected('database_2026-01-01_00-00-07.sql', 'unvollständig', 'Altformat an einer Anweisungsgrenze gekürzt', true);
    $validation = $step($databases['dst'], 'validate', 'database_2026-01-01_00-00-07.sql')['result'] ?? [];
    T::same('blocked', $validation['restore_dry_run']['status'] ?? null, 'validateBackup(): Dry-Run des gekürzten Dumps blockiert');

    $cut = (int) strpos($dump, 'Großer Text', (int) strpos($dump, 'INSERT INTO `cms_posts`')) + 5000;
    file_put_contents($backupRoot . 'database_2026-01-01_00-00-08.sql', substr($dump, 0, $cut));
    $rejected('database_2026-01-01_00-00-08.sql', 'zurückgespielt', 'Altformat mitten in einer Anweisung gekürzt', true);
});

T::run('Löschen: nur eigene Backups im Backup-Root (lokal keine automatische Aufbewahrung)', static function () use ($step, $databases, $backupRoot, $plainBackup): void {
    mkdir($backupRoot . 'fremde-daten', 0755);
    file_put_contents($backupRoot . 'fremde-daten/bericht.txt', 'nicht vom CMS');
    T::same(false, $step($databases['src'], 'delete', 'fremde-daten')['result'] ?? null, 'fremdes Verzeichnis im Backup-Root wird nicht gelöscht');
    T::check(is_file($backupRoot . 'fremde-daten/bericht.txt'), 'fremde Datei bleibt');
    T::same(false, $step($databases['src'], 'delete', '../cms')['result'] ?? null, 'Pfad außerhalb des Backup-Roots abgelehnt');
    $list = $step($databases['src'], 'list')['result'] ?? [];
    $timestamps = array_column($list, 'timestamp');
    $sorted = $timestamps;
    rsort($sorted);
    T::same($sorted, $timestamps, 'Liste: neueste zuerst');
    T::same(true, $step($databases['src'], 'delete', 'database_backup_2026-01-01_00-00-01')['result'] ?? null, 'eigenes Backup gelöscht');
    T::check(!is_dir($backupRoot . 'database_backup_2026-01-01_00-00-01') && is_dir($backupRoot . $plainBackup), 'nur das gewählte Backup entfernt');
});

T::run('AP-07 Schlüsselwechsel: Einstellungen, TOTP, Webhook-Geheimnis und Sicherung (Audit 4.2, NEW-07-1/2, 4.3.4)', static function () use ($step, $databases, $tmp, $repo): void {
    $audit = (string) file_get_contents($repo . '/CMS/admin/modules/security/SecurityAuditModule.php');
    T::check(str_contains($audit, '$checks[] = $this->buildStoredSecretsKeyCheck();') && str_contains($audit, 'StoredSecretKeyReport::summarize('), 'Sicherheits-Audit enthält die Prüfung „Gespeicherte Geheimnisse und Schlüsselring“');
    // Eigene Datenbank und eigener Backup-Root; Schema-Flags bleiben zwischen den Schritten erhalten (einmalige Start-Migration).
    $db = $databases['rot'];
    $k1 = str_repeat('1', 64);
    $k2 = str_repeat('2', 64);
    $rotRoot = $tmp . '/backups-rot/';
    $run = static function (string $action, string $key, string $previous = '', string $name = '') use ($step, $db, $rotRoot): array {
        return $step($db, $action, $name, ['backup_root' => $rotRoot, 'env' => ['BR_ENCRYPTION_KEY' => $key, 'BR_PREVIOUS_KEYS' => $previous, 'BR_KEEP_SCHEMA_FLAGS' => '1']]);
    };
    $plain = ['settings' => 'smtp-geheim-1', 'mfa' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'webhooks' => 'webhook-geheim-3'];
    $ids = static fn (array $inspect): array => (array) ($inspect['key_ids'] ?? []);

    T::check(empty($run('install', $k1)['exception']), 'Installation mit Schlüssel K1');
    $seed = $run('seed-secrets', $k1);
    T::check(empty($seed['exception']), 'Geheimnisse angelegt', (string) ($seed['exception'] ?? ''));
    $kid1 = (string) ($seed['current_key'] ?? '');
    $before = $run('inspect-secrets', $k1);
    T::same([['settings' => $kid1, 'mfa' => $kid1, 'webhooks' => $kid1], $plain], [$ids($before), $before['plain'] ?? null], 'K1: alle drei Werte mit K1 verschlüsselt und lesbar', (string) ($before['exception'] ?? ''));
    T::same('ok', $before['audit']['status'] ?? null, 'Audit-Prüfung K1: ok', (string) ($before['audit']['detail'] ?? ''));
    T::same(true, $run('encrypt-on', $k1)['enabled'] ?? null, 'Backup-Verschlüsselung an');
    $backup = $run('backup-db', $k1);
    $oldBackup = (string) ($backup['result']['name'] ?? '');
    T::check(!empty($backup['result']['success']), 'verschlüsselte Sicherung mit K1', (string) ($backup['result']['error'] ?? $backup['exception'] ?? ''));

    // Wechsel auf K2, K1 als früherer Schlüssel. Vor der Start-Migration meldet das Audit die alten Werte.
    $pending = $run('inspect-secrets', $k2, $k1);
    $kid2 = (string) ($pending['current_key'] ?? '');
    T::check($kid2 !== '' && $kid2 !== $kid1, 'neuer Schlüssel hat eine andere Schlüssel-ID');
    T::same(['warning', 3, [$kid1 => 3]], [$pending['audit']['status'] ?? null, $pending['report']['total'] ?? null, $pending['report']['previous'] ?? null], 'Audit vor der Start-Migration: 3 Werte brauchen noch K1 (Warnung)', (string) ($pending['audit']['detail'] ?? ''));
    T::check(str_contains((string) ($pending['audit']['detail'] ?? ''), $kid1) && str_contains((string) ($pending['audit']['detail'] ?? ''), 'CMS_ENCRYPTION_KEYS_PREVIOUS'), 'Warnung nennt Schlüssel-ID und CMS_ENCRYPTION_KEYS_PREVIOUS');
    $boot = $run('boot', $k2, $k1);
    T::same(1, count((array) ($boot['flags'] ?? [])), 'Start-Migration gelaufen (Flag gesetzt)', (string) json_encode($boot));
    $after = $run('inspect-secrets', $k2, $k1);
    T::same([['settings' => $kid2, 'mfa' => $kid2, 'webhooks' => $kid2], $plain], [$ids($after), $after['plain'] ?? null], 'nach der Start-Migration: Einstellung, TOTP und Webhook-Geheimnis auf K2, Klartext unverändert');
    T::same('ok', $after['audit']['status'] ?? null, 'Audit nach der Start-Migration: ok', (string) ($after['audit']['detail'] ?? ''));
    T::check(str_contains((string) ($after['audit']['detail'] ?? ''), 'kann geleert werden') && str_contains((string) ($after['audit']['detail'] ?? ''), 'Backups'), 'ok-Meldung: PREVIOUS kann geleert werden, alte Backups brauchen K1 weiter');
    $validate = $run('validate', $k2, $k1, $oldBackup)['result'] ?? [];
    T::same(0, $validate['summary']['blocked_count'] ?? null, 'K1-Sicherung mit K2 + PREVIOUS=K1 prüfbar');

    // Wiederherstellung der K1-Sicherung: das Flag des Schlüsselrings wird vergessen, der nächste Request migriert erneut.
    $restore = $run('restore', $k2, $k1, $oldBackup);
    T::check(!empty($restore['result']['success']), 'Wiederherstellung der Sicherung von vor dem Wechsel', (string) ($restore['exception'] ?? ''));
    $restored = $run('inspect-secrets', $k2, $k1);
    T::same([[], ['settings' => $kid1, 'mfa' => $kid1, 'webhooks' => $kid1]], [$restored['flags'] ?? null, $ids($restored)], 'nach der Wiederherstellung: Flag gelöscht, eingespielte Werte noch auf K1');
    $run('boot', $k2, $k1);
    $again = $run('inspect-secrets', $k2, $k1);
    T::same([['settings' => $kid2, 'mfa' => $kid2, 'webhooks' => $kid2], $plain], [$ids($again), $again['plain'] ?? null], 'nächster Request: alles wieder auf K2');

    // PREVIOUS leeren: alle Geheimnisse bleiben lesbar, nur die alte Sicherung braucht K1.
    $run('boot', $k2);
    $final = $run('inspect-secrets', $k2);
    T::same($plain, $final['plain'] ?? null, 'ohne PREVIOUS: SMTP-Passwort, TOTP und Webhook-Geheimnis lesbar');
    T::same('ok', $final['audit']['status'] ?? null, 'Audit ohne PREVIOUS: ok', (string) ($final['audit']['detail'] ?? ''));
    T::check(!str_contains((string) ($final['audit']['detail'] ?? ''), 'kann geleert werden'), 'ok-Meldung ohne PREVIOUS-Hinweis');
    $blocked = $run('validate', $k2, '', $oldBackup)['result'] ?? [];
    T::check((int) ($blocked['summary']['blocked_count'] ?? 0) > 0 && str_contains((string) json_encode($blocked, JSON_UNESCAPED_UNICODE), $kid1), 'alte Sicherung ohne K1: blockiert, Meldung nennt die Schlüssel-ID', (string) json_encode($blocked['checks'] ?? [], JSON_UNESCAPED_UNICODE));

    // Fehlt ein Schlüssel, den gespeicherte Werte noch brauchen: kritisch (K1-Sicherung eingespielt, PREVIOUS leer).
    $run('restore', $k2, $k1, $oldBackup);
    $missing = $run('inspect-secrets', $k2);
    T::same(['critical', [$kid1 => 3]], [$missing['audit']['status'] ?? null, $missing['report']['missing'] ?? null], 'Audit: Werte mit fehlendem Schlüssel K1 sind kritisch', (string) ($missing['audit']['detail'] ?? ''));
});

T::finish();
