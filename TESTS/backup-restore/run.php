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
$databases = ['src' => $prefix . 'src', 'dst' => $prefix . 'dst', 'tz' => $prefix . 'tz', 'enc' => $prefix . 'enc', 'off' => $prefix . 'off', 'rot' => $prefix . 'rot',
    'shr' => $prefix . 'shr', 'lnk' => $prefix . 'lnk'];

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
    $arguments = [$options['root'] ?? $root, $db, $options['backup_root'] ?? $backupRoot, $options['time_zone'] ?? 'Europe/Berlin', $action, $name, $bucket];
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
// Eigener Dump ohne `cms_br-extra`: Für Tabellennamen mit Bindestrich erkennt der DDL-Hook (SchemaTrackingPdo) keine Tabelle und
// verwirft den ganzen Cache; mit nur bindestrichfreien Namen kürzt er gezielt die Tabellen des Dumps. Die Einträge unten
// verschwinden dann nur durch flushSchemaCache() in restoreDatabaseDump() (der Test schlägt ohne diesen Aufruf fehl).
T::run('Wiederherstellung verwirft den Existenz-Cache der Web-Requests (Audit 4.3.6 PERF-08)', static function () use ($step, $databases, $plainBackup, $connect): void {
    $keep = ['env' => ['BR_KEEP_SCHEMA_FLAGS' => '1']];
    $file = (string) ($step($databases['src'], 'schema-cache-file', '', $keep)['file'] ?? '');
    T::check(str_contains($file, '/cache/db_runtime_exists_'), 'Pfad des Existenz-Caches auch auf der Konsole bekannt (' . $file . ')');
    if ($file === '') {
        return;
    }
    $connect($databases['src'])->exec('DROP TABLE IF EXISTS `cms_br-extra`');
    $backup = $step($databases['src'], 'backup-db');
    $dedicated = (string) ($backup['result']['name'] ?? '');
    T::check(!empty($backup['result']['success']) && $dedicated !== '', 'eigenes Backup ohne Tabelle mit Bindestrich erstellt', (string) ($backup['result']['error'] ?? $backup['exception'] ?? ''));

    file_put_contents($file, (string) json_encode(['t:cms_br_plugin_later' => [true, time()], 'c:cms_br_data.br_later_col' => [true, time()]]));
    $result = $step($databases['src'], 'restore', $dedicated, $keep);
    T::check(!empty($result['result']['success']), 'restoreBackup() erfolgreich', (string) ($result['exception'] ?? ''));
    clearstatcache();
    $entries = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
    T::check(!isset($entries['t:cms_br_plugin_later']), 'Treffer für eine Tabelle außerhalb des Dumps verworfen', (string) json_encode($entries));
    T::check(!isset($entries['c:cms_br_data.br_later_col']), 'Treffer für eine Spalte außerhalb des Dumps verworfen', (string) json_encode($entries));
    @unlink($file);

    // Ausgangsstand für die folgenden Tests (mit `cms_br-extra`) wiederherstellen, eigenes Backup entfernen.
    $back = $step($databases['src'], 'restore', $plainBackup);
    T::check(!empty($back['result']['success']), 'Ausgangsstand wiederhergestellt', (string) ($back['exception'] ?? ''));
    T::same(true, $step($databases['src'], 'delete', $dedicated)['result'] ?? null, 'eigenes Backup gelöscht');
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

T::run('Beschädigte und manipulierte Backups werden abgelehnt (kein Teil-Restore)', static function () use ($step, $databases, $backupRoot, $root, $fileHashes, $snapshot, $backupDirectories, $connect, $gunzip, $plainBackup, $encryptedBackup, $tmp): void {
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

    // 4.3.6 (FILES-07): Namen, die sich nur in Groß-/Kleinschreibung oder in der Unicode-Form (NFC/NFD) unterscheiden, würden
    // sich auf APFS, NTFS oder casefold-ext4 gegenseitig überschreiben; die Vorprüfung lehnt sie dort vor dem Snapshot ab. Seit
    // 4.4.6 entscheidet das Zieldateisystem; ein solches stellt BR_FOLDING nach (der Gegenfall steht in release-4.4.6).
    putenv('BR_FOLDING=1');
    foreach (['15a' => ['uploads/Bild.txt', 'uploads/bild.txt'], '15b' => ["uploads/\u{00E4}.txt", "uploads/a\u{0308}.txt"], '15c' => ['uploads/Ordner/x.txt', 'uploads/ORDNER']] as $suffix => $pair) {
        $name = 'full_backup_2026-01-01_00-00-' . $suffix;
        $dir = $copy($plainBackup, $name);
        unlink($dir . $plainDump);
        $zip = new ZipArchive();
        $zip->open($dir . 'files.zip', ZipArchive::CREATE);
        $zip->addFromString('uploads/ok.txt', 'ok');
        foreach ($pair as $entry) {
            $zip->addFromString($entry, $entry);
        }
        $zip->close();
        $manifest = $manifestOf($dir);
        unset($manifest['database'], $manifest['checksums']['database']);
        $manifest['type'] = 'full';
        $manifest['files'] = 'files.zip';
        $manifest['checksums']['files'] = ['algorithm' => 'sha256', 'value' => hash_file('sha256', $dir . 'files.zip')];
        file_put_contents($dir . 'manifest.json', json_encode($manifest));
        $rejected($name, 'Groß-/Kleinschreibung und Unicode-Schreibweise', 'FILES-07: Datei-Archiv mit ' . implode(' und ', array_map('rawurlencode', $pair)));
    }
    putenv('BR_FOLDING');
    T::same($hashes, $fileHashes(), 'FILES-07: uploads/themes/plugins unverändert');
    $extract = $step($databases['dst'], 'verify-extract');
    T::same('ok', $extract['intact'] ?? null, 'FILES-07: unveränderte Einträge bestehen die Nachprüfung', (string) ($extract['exception'] ?? ''));
    T::check(str_contains((string) ($extract['crc'] ?? ''), 'CRC32'), 'FILES-07: gleiche Größe, anderer Inhalt → CRC32-Abweichung', (string) ($extract['crc'] ?? ''));
    T::check(str_contains((string) ($extract['size'] ?? ''), 'nicht vollständig entpackt'), 'FILES-07: andere Größe → abgelehnt', (string) ($extract['size'] ?? ''));
    T::check(str_contains((string) ($extract['missing'] ?? ''), 'uploads/a.txt'), 'FILES-07: fehlende Datei → abgelehnt', (string) ($extract['missing'] ?? ''));
    $aborted = $step($databases['dst'], 'verify-extract', 'throw');
    T::check(str_contains((string) ($aborted['exception'] ?? ''), 'absichtlicher Abbruch'), 'verify-extract: Abbruch nach dem Anlegen des Arbeitsverzeichnisses simuliert', (string) json_encode($aborted, JSON_UNESCAPED_UNICODE));
    T::same([false, false], [is_dir((string) ($extract['work'] ?? '-')) || (string) ($extract['work'] ?? '') === '', is_dir((string) ($aborted['work'] ?? '-')) || (string) ($aborted['work'] ?? '') === ''], 'verify-extract: Arbeitsverzeichnis im Temp-Verzeichnis nach Erfolg und nach Abbruch entfernt');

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

    // 4.3.6 (FILES-07, Verifier 06.6): Ein gespeicherter Eintrag mit falscher CRC32 übersteht extractTo() (libzip meldet keinen
    // Fehler); erst die Nachprüfung der entpackten Einträge in restoreFilesArchive() bricht ab. Ohne den Aufruf von
    // assertExtractedRestoreEntries() nach extractTo() würde der manipulierte Inhalt eingespielt.
    $dir = $copy($plainBackup, 'full_backup_2026-01-01_00-00-16');
    unlink($dir . $plainDump);
    $zip = new ZipArchive();
    $zip->open($dir . 'files.zip', ZipArchive::CREATE);
    $zip->addFromString('uploads/ok.txt', 'ok');
    $zip->addFromString('uploads/crc-pruefung.txt', 'Original-Inhalt A');
    $zip->setCompressionName('uploads/crc-pruefung.txt', ZipArchive::CM_STORE);
    $zip->close();
    $archive = (string) file_get_contents($dir . 'files.zip');
    T::same(1, substr_count($archive, 'Original-Inhalt A'), 'CRC-Fall: Eintrag unkomprimiert im Archiv');
    file_put_contents($dir . 'files.zip', str_replace('Original-Inhalt A', 'Original-Inhalt X', $archive));
    $probe = new ZipArchive();
    $probe->open($dir . 'files.zip');
    $probeDir = $tmp . '/crc-probe';
    T::same(true, $probe->extractTo($probeDir), 'CRC-Fall: extractTo() meldet trotz falscher CRC32 Erfolg (Voraussetzung des Falls)');
    $probe->close();
    exec('rm -rf ' . escapeshellarg($probeDir));
    $manifest = $manifestOf($dir);
    unset($manifest['database'], $manifest['checksums']['database']);
    $manifest['type'] = 'full';
    $manifest['files'] = 'files.zip';
    $manifest['checksums']['files'] = ['algorithm' => 'sha256', 'value' => hash_file('sha256', $dir . 'files.zip')];
    file_put_contents($dir . 'manifest.json', json_encode($manifest));
    $hashes = $fileHashes();
    $rejected('full_backup_2026-01-01_00-00-16', 'CRC32', 'FILES-07: Datei-Archiv mit falscher CRC32 eines Eintrags (erst nach dem Entpacken erkennbar)', true);
    T::same($hashes, $fileHashes(), 'CRC-Abweichung: uploads/themes/plugins unverändert');
    T::check(!is_file($root . 'uploads/crc-pruefung.txt'), 'CRC-Abweichung: manipulierte Datei nicht eingespielt');
    T::same([], array_values(array_filter(scandir($root) ?: [], static fn (string $e): bool => preg_match('/^\.?365cms_restore_/', $e) === 1)), 'CRC-Abweichung: kein Staging- oder Rückfall-Verzeichnis zurückgelassen');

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

// 4.3.6 (INJECT-01, INJECT-02, INJECT-03): Zwei Installationen und eine fremde Anwendung in derselben Datenbank. `cms_` ist diese
// Installation; `cms2_posts`, `cmsx_test` und `cmsxposts` passen auf das unmaskierte Muster `cms_%`, `fremd_daten` auf keins.
T::run('4.3.6 INJECT-01/02/03: gemeinsame Datenbank – Sicherung, Wiederherstellung und Wartung nur mit eigenem Präfix', static function () use ($step, $databases, $connect, $tmp, $gunzip): void {
    $db = $databases['shr'];
    $shrRoot = $tmp . '/backups-shr/';
    $run = static fn (string $action, string $name = ''): array => $step($db, $action, $name, ['backup_root' => $shrRoot]);
    $install = $run('install');
    T::same([], $install['install_errors'] ?? [(string) ($install['exception'] ?? '')], 'Installation cms_ angelegt');
    $pdo = $connect($db);
    $pdo->exec('CREATE TABLE fremd_daten (id INT PRIMARY KEY, wert VARCHAR(40)) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO fremd_daten VALUES (1, 'vor der Sicherung')");
    $pdo->exec('CREATE TABLE cms2_posts (id INT PRIMARY KEY, title VARCHAR(40)) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO cms2_posts VALUES (1, 'zweite Installation')");
    $pdo->exec('CREATE TABLE cmsxposts (id INT PRIMARY KEY) ENGINE=InnoDB');
    // MyISAM mit gelöschten Zeilen: data_free > 0 (Kandidat für OPTIMIZE und „Overhead bereinigen“).
    $digits = '(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
    foreach (['cmsx_test', 'cms_br_myisam'] as $table) {
        $pdo->exec("CREATE TABLE {$table} (id INT PRIMARY KEY, pad VARCHAR(200)) ENGINE=MyISAM");
        $pdo->exec("INSERT INTO {$table} SELECT a.n * 10 + b.n + 1, REPEAT('x', 200) FROM {$digits} a, {$digits} b");
        $pdo->exec("DELETE FROM {$table} WHERE id % 2 = 0");
    }
    // Eigene Tabelle mit Backtick im Namen (INJECT-03: Bezeichner mit verdoppelten Backticks).
    $pdo->exec('CREATE TABLE `cms_br``tick` (id INT PRIMARY KEY) ENGINE=InnoDB');
    $foreignTables = ['cms2_posts', 'cmsx_test', 'cmsxposts', 'fremd_daten'];
    $foreignState = static function () use ($pdo, $foreignTables): array {
        $state = [];
        foreach ($foreignTables as $table) {
            $state[$table] = [
                (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $pdo->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1]),
                $pdo->query('SELECT * FROM `' . $table . '` ORDER BY id')->fetchAll(PDO::FETCH_NUM),
            ];
        }

        return $state;
    };
    $sorted = static function (array $values): array {
        sort($values);

        return $values;
    };

    $backup = $run('backup-db');
    $name = (string) ($backup['result']['name'] ?? '');
    T::check(!empty($backup['result']['success']), 'Sicherung erstellt', (string) ($backup['result']['error'] ?? $backup['exception'] ?? ''));
    $manifest = json_decode((string) @file_get_contents($shrRoot . $name . '/manifest.json'), true) ?: [];
    $dump = $gunzip($shrRoot . $name . '/' . (string) ($manifest['database'] ?? ''));
    preg_match_all('/^DROP TABLE IF EXISTS `((?:[^`]|``)+)`;$/m', $dump, $matches);
    $dropped = array_map(static fn (string $t): string => str_replace('``', '`', $t), $matches[1]);
    T::same([], array_values(array_filter($dropped, static fn (string $t): bool => !str_starts_with($t, 'cms_'))), 'INJECT-01: Dump enthält nur Tabellen mit dem Präfix cms_', implode(', ', $dropped));
    foreach ($foreignTables as $table) {
        T::check(!str_contains($dump, '`' . $table . '`'), "INJECT-01: {$table} fehlt im Dump (weder DROP noch Daten)");
    }
    T::check(in_array('cms_br`tick', $dropped, true) && in_array('cms_br_myisam', $dropped, true) && in_array('cms_users', $dropped, true), 'INJECT-01: eigene Tabellen vollständig im Dump (auch Backtick im Namen, MyISAM)');

    // Nach der Sicherung schreiben die fremden Anwendungen weiter; die Wiederherstellung darf das nicht zurücksetzen.
    $pdo->exec("INSERT INTO fremd_daten VALUES (2, 'nach der Sicherung')");
    $pdo->exec("UPDATE cms2_posts SET title = 'nach der Sicherung'");
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('br_shr_after', '1')");
    $before = $foreignState();
    $restore = $run('restore', $name);
    T::check(!empty($restore['result']['success']), 'Wiederherstellung erfolgreich', (string) ($restore['exception'] ?? ''));
    T::same([], $restore['result']['skipped_tables'] ?? null, 'neue Sicherung: nichts zu überspringen');
    T::same($before, $foreignState(), 'INJECT-01: fremde Tabellen nach der Wiederherstellung unverändert (Zeile von nach der Sicherung bleibt)');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_settings WHERE option_name = 'br_shr_after'")->fetchColumn(), 'eigene Tabellen auf den Stand der Sicherung zurückgesetzt');

    // Sicherung bis 4.3.5 (Altformat) mit fremden Tabellen: eigene Tabellen werden eingespielt, fremde übersprungen und gemeldet.
    $legacyDump = str_replace(
        "SET FOREIGN_KEY_CHECKS=1;\n",
        "-- Table: `fremd_daten`\nDROP TABLE IF EXISTS `fremd_daten`;\nCREATE TABLE `fremd_daten` (id INT PRIMARY KEY, wert VARCHAR(40)) ENGINE=InnoDB;\nINSERT INTO `fremd_daten` (`id`, `wert`) VALUES (1, 'aus der alten Sicherung');\n\n"
        . "-- Table: `cms2_posts`\nDROP TABLE IF EXISTS `cms2_posts`;\nCREATE TABLE `cms2_posts` (id INT PRIMARY KEY) ENGINE=InnoDB;\n\nSET FOREIGN_KEY_CHECKS=1;\n",
        $dump
    );
    T::check(str_contains($legacyDump, 'aus der alten Sicherung'), 'Altformat-Dump mit fremden Tabellen vorbereitet');
    file_put_contents($shrRoot . 'database_2026-02-02_00-00-01.sql', $legacyDump);
    $validation = $run('validate', 'database_2026-02-02_00-00-01.sql')['result'] ?? [];
    T::same(['cms2_posts', 'fremd_daten'], $sorted((array) ($validation['restore_dry_run']['skipped_tables'] ?? [])), 'INJECT-01: Prüfung meldet die fremden Tabellen im Dry-Run', (string) json_encode($validation['restore_dry_run'] ?? null, JSON_UNESCAPED_UNICODE));
    T::same('warning', $validation['restore_dry_run']['status'] ?? null, 'INJECT-01: Dry-Run mit fremden Tabellen nur als Warnung');
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('br_shr_after', '2')");
    $before = $foreignState();
    $legacy = $run('restore', 'database_2026-02-02_00-00-01.sql');
    T::check(!empty($legacy['result']['success']), 'INJECT-01: alte Sicherung mit fremden Tabellen bleibt wiederherstellbar', (string) ($legacy['exception'] ?? ''));
    T::same(['cms2_posts', 'fremd_daten'], $sorted((array) ($legacy['result']['skipped_tables'] ?? [])), 'INJECT-01: übersprungene fremde Tabellen gemeldet');
    T::same($before, $foreignState(), 'INJECT-01: fremde Tabellen aus der alten Sicherung nicht eingespielt');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_settings WHERE option_name = 'br_shr_after'")->fetchColumn(), 'eigene Tabellen aus der alten Sicherung eingespielt');

    // Dump aus einem anderen Werkzeug oder von Hand bearbeitet (mysqldump --databases schreibt USE): Mehrtabellen-UPDATE mit
    // JOIN, Kommentar zwischen INSERT und INTO, ALTER TABLE … RENAME TO, bedingter Kommentar mitten in DROP, USE. Bis zur
    // Nachprüfung von AP-436-06 liefen diese Anweisungen, weil die Erkennung nur den Anfang der Anweisung ansah.
    $neighbour = $db . '_nachbar';
    $pdo->exec("CREATE DATABASE `{$neighbour}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $toolDump = str_replace(
        "SET FOREIGN_KEY_CHECKS=1;\n",
        "UPDATE `cms_settings` JOIN `fremd_daten` ON 1 = 1 SET `fremd_daten`.`wert` = 'über JOIN geändert';\n"
        . "INSERT /* Kommentar */ INTO `fremd_daten` VALUES (9, 'über Kommentar eingeschleust');\n"
        . "CREATE TABLE `cms_br_rename` (id INT PRIMARY KEY) ENGINE=InnoDB;\n"
        . "ALTER TABLE `cms_br_rename` RENAME TO `fremd_umbenannt`;\n"
        . "DROP /*!32312 TEMPORARY*/ TABLE IF EXISTS `fremd_daten`;\n"
        . "USE `{$neighbour}`;\n"
        . "CREATE TABLE `cms_br_use` (id INT PRIMARY KEY) ENGINE=InnoDB;\n\n"
        . "SET FOREIGN_KEY_CHECKS=1;\n",
        $dump
    );
    file_put_contents($shrRoot . 'database_2026-02-02_00-00-02.sql', $toolDump);
    $before = $foreignState();
    $tool = $run('restore', 'database_2026-02-02_00-00-02.sql');
    T::check(!empty($tool['result']['success']), 'INJECT-01: Dump eines anderen Werkzeugs wiederhergestellt', (string) ($tool['exception'] ?? ''));
    T::same(['USE ' . $neighbour, 'fremd_daten', 'fremd_umbenannt'], $sorted((array) ($tool['result']['skipped_tables'] ?? [])), 'INJECT-01: UPDATE … JOIN, INSERT /* … */ INTO, ALTER … RENAME TO, DROP /*!…*/ und USE übersprungen und gemeldet');
    T::same($before, $foreignState(), 'INJECT-01: fremde Tabellen unverändert (kein UPDATE über JOIN, kein eingeschleuster INSERT, kein DROP)');
    $tablesOf = static fn (string $schema): array => $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($schema) . " AND TABLE_NAME IN ('cms_br_use', 'cms_br_rename', 'fremd_umbenannt') ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    T::same([[], ['cms_br_rename', 'cms_br_use']], [$tablesOf($neighbour), $tablesOf($db)], 'INJECT-01: USE wechselt die Datenbank nicht, die eigene Tabelle wird nicht umbenannt');
    $pdo->exec('DROP TABLE IF EXISTS cms_br_use, cms_br_rename');
    $pdo->exec("DROP DATABASE `{$neighbour}`");

    // Wartung: OPTIMIZE, REPAIR, Tabellenzählung, Overhead und Kennzahlen nur für eigene Tabellen. Eine kaputte fremde View
    // brachte StatusService::repairDatabase() bis 4.3.5 den Fehler „Fehler bei fremd_view“ ein.
    // Die Wiederherstellung hat cms_br_myisam neu angelegt: erneut Zeilen löschen (data_free > 0); ANALYZE aktualisiert die
    // Kennzahlen, die MySQL 8 in information_schema zwischenspeichert.
    $pdo->exec('DELETE FROM cms_br_myisam WHERE id % 3 = 0');
    $pdo->query('ANALYZE TABLE cms_br_myisam, cmsx_test')->fetchAll();
    $pdo->exec('CREATE TABLE fremd_basis (id INT PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('CREATE VIEW fremd_view AS SELECT id FROM fremd_basis');
    $pdo->exec('DROP TABLE fremd_basis');
    $own = array_values(array_filter($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN), static fn (string $t): bool => str_starts_with($t, 'cms_')));
    $maintenance = $run('maintenance');
    T::check(!isset($maintenance['exception']), 'Wartung ohne Ausnahme', (string) ($maintenance['exception'] ?? ''));
    $foreignKeys = array_merge($foreignTables, ['fremd_view']);
    foreach (['optimize' => 'optimizeTables()', 'repair' => 'repairTables()'] as $key => $label) {
        $keys = (array) ($maintenance[$key] ?? []);
        T::same([], array_values(array_intersect($keys, $foreignKeys)), "INJECT-02: SystemService::{$label} ohne fremde Tabellen", implode(', ', $keys));
        T::check(in_array('br_myisam', $keys, true) && in_array('users', $keys, true) && in_array('br`tick', $keys, true), "INJECT-02: SystemService::{$label} mit allen eigenen Tabellen (auch unter MySQL 8)", implode(', ', $keys));
    }
    T::same(count($own), $maintenance['cms_tables'] ?? null, 'INJECT-02: Zahl der CMS-Tabellen ohne fremde Tabellen');
    T::same(count($own), $maintenance['performance']['table_count'] ?? null, 'INJECT-02: Performance-Kennzahlen zählen nur eigene Tabellen');
    T::same([], array_values(array_intersect((array) ($maintenance['performance']['names'] ?? []), $foreignKeys)), 'INJECT-02: Wartungsvorschau ohne fremde Tabellen');
    T::check(is_array($maintenance['status_repair'] ?? null) && !isset($maintenance['status_repair']['error']) && ($maintenance['status_repair']['errors'] ?? null) === [], 'INJECT-03: StatusService::repairDatabase() ohne Fehler (fremde View nicht geprüft, Backtick-Name gequotet)', (string) json_encode($maintenance['status_repair'] ?? null, JSON_UNESCAPED_UNICODE));
    $reference = (array) ($maintenance['status_reference'] ?? []);
    T::check(($reference['all_overhead'] ?? 0) > ($reference['own_overhead'] ?? 0) && ($reference['all_size'] ?? 0) > ($reference['own_size'] ?? 0), 'Vergleichswerte: fremde Tabellen tragen Overhead und Größe bei', (string) json_encode($reference));
    T::same([$reference['own_overhead'] ?? -1, $reference['own_size'] ?? -1], [$maintenance['status_check']['overhead'] ?? null, $maintenance['status_check']['size'] ?? null], 'INJECT-02/03: Systemstatus summiert Overhead und Größe nur über eigene Tabellen', (string) json_encode($maintenance['status_check'] ?? null));
    $optimized = (array) ($maintenance['status_overhead']['optimized'] ?? []);
    T::check(in_array('cms_br_myisam', $optimized, true) && array_intersect($optimized, $foreignKeys) === [], 'INJECT-03: cleanupOverhead() optimiert nur eigene Tabellen mit Overhead', (string) json_encode($maintenance['status_overhead'] ?? null, JSON_UNESCAPED_UNICODE));
    T::same($before, $foreignState(), 'fremde Tabellen nach der Wartung unverändert');
    $pdo->exec('DROP VIEW fremd_view');
});

// 4.3.6 (CORE-06, INJECT-04): Datenbankschicht gegen die echte Datenbank.
T::run('4.3.6 CORE-06/INJECT-04: affected_rows() und LIKE unter NO_BACKSLASH_ESCAPES', static function () use ($step, $databases, $tmp): void {
    $result = $step($databases['shr'], 'db-layer', '', ['backup_root' => $tmp . '/backups-shr/']);
    T::check(!isset($result['exception']), 'Schritt ohne Ausnahme', (string) ($result['exception'] ?? ''));
    T::same([
        'update_two' => 2, 'delete_existing' => 1, 'delete_missing' => 0, 'execute_update' => 1, 'after_select' => 1, 'query_delete' => 1, 'execute_delete_missing' => 0, 'execute_select' => 3,
    ], $result['affected'] ?? null, 'CORE-06: affected_rows() nach update(), delete(), execute() und query(); ein Lesehelfer dazwischen ändert nichts, ein SELECT über execute() setzt dessen rowCount()');
    T::same(['created' => true, 'delete_existing' => true, 'delete_missing' => false, 'left' => 0], $result['landing'] ?? null, 'CORE-06: LandingRepository::deleteFeature() meldet das Löschen richtig');
    T::same(2, $result['orphans'] ?? null, 'CORE-06: StatusService::cleanupOrphans() zählt die gelöschten Zeilen');
    T::same(false, $result['session_nbe'] ?? null, 'INJECT-04: Verbindung des CMS ohne NO_BACKSLASH_ESCAPES');
    T::same([1, 0, 0], $result['nbe_escape_bang'] ?? null, "INJECT-04: cms_escape_like(\$wert, '!') mit ESCAPE '!' wirkt unter NO_BACKSLASH_ESCAPES");
    T::same([1, 0, 0], $result['nbe_database_escape'] ?? null, "INJECT-04: Database::escapeLike() mit ESCAPE '!' wirkt unter NO_BACKSLASH_ESCAPES");
    T::same(['mode' => false, 'like' => [1, 0, 0]], $result['nbe_after_init'] ?? null, 'INJECT-04: Init-Befehl der Verbindung nimmt NO_BACKSLASH_ESCAPES heraus, cms_escape_like() mit Backslash wirkt wieder');
    T::info('ohne Init-Befehl unter NO_BACKSLASH_ESCAPES (je nach Server): ' . json_encode($result['nbe_before'] ?? null));
});

// 4.3.6 (FILES-02): uploads/ als Symlink auf separaten Speicher. Nach der Wiederherstellung bleibt der Link, der Inhalt im
// Linkziel entspricht der Sicherung. Bis 4.3.5 war uploads/ danach ein lokaler Ordner und der externe Speicher abgehängt.
T::run('4.3.6 FILES-02: symlinktes uploads/ bleibt nach der Wiederherstellung ein Symlink', static function () use ($step, $databases, $tmp, $repo, $connect): void {
    $lnkRoot = $tmp . '/cms-link/';
    $external = $tmp . '/ext-uploads';
    $lnkBackups = $tmp . '/backups-lnk/';
    mkdir($lnkRoot . 'themes/lnk-theme', 0755, true);
    mkdir($lnkRoot . 'plugins', 0755, true);
    mkdir($external . '/2026/12', 0755, true);
    symlink($repo . '/CMS/core', $lnkRoot . 'core');
    symlink($external, $lnkRoot . 'uploads');
    file_put_contents($external . '/a.txt', 'Original A');
    file_put_contents($external . '/2026/12/bild.bin', random_bytes(5000));
    file_put_contents($lnkRoot . 'themes/lnk-theme/style.css', '/* vorher */');
    // Rest einer früher gescheiterten Wiederherstellung im Linkziel: kann die einzige Kopie eines älteren Stands sein. Bis zur
    // Nachprüfung von AP-436-06 schob der Tausch ihn in das neue Rückfall-Verzeichnis und löschte ihn mit diesem.
    $strandedRollback = '.365cms_restore_rollback_' . bin2hex(random_bytes(8));
    mkdir($external . '/' . $strandedRollback . '/content/uploads-alt', 0700, true);
    file_put_contents($external . '/' . $strandedRollback . '/content/uploads-alt/einzige-kopie.txt', 'einzige Kopie');
    $run = static fn (string $action, string $name = ''): array => $step($databases['lnk'], $action, $name, ['root' => $lnkRoot, 'backup_root' => $lnkBackups]);
    $tree = static function (string $dir): array {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[substr($file->getPathname(), strlen($dir))] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    };

    T::same([], $run('install')['install_errors'] ?? ['Installation fehlgeschlagen'], 'Installation mit symlinktem uploads/');
    $expected = $tree($external);
    $backup = $run('backup-full');
    $name = (string) ($backup['result']['name'] ?? '');
    T::check(!empty($backup['result']['success']), 'Vollbackup über den Symlink erstellt', (string) ($backup['result']['error'] ?? $backup['exception'] ?? ''));

    file_put_contents($external . '/a.txt', 'geändert');
    file_put_contents($external . '/b.txt', 'nach der Sicherung angelegt');
    file_put_contents($lnkRoot . 'themes/lnk-theme/style.css', '/* nachher */');
    $restore = $run('restore', $name);
    T::check(!empty($restore['result']['success']) && !empty($restore['result']['restored_files']), 'Wiederherstellung erfolgreich', (string) ($restore['exception'] ?? ''));
    clearstatcache();
    T::check(is_link($lnkRoot . 'uploads') && readlink($lnkRoot . 'uploads') === $external, 'FILES-02: uploads/ ist weiter ein Symlink auf den externen Speicher');
    T::same($expected, $tree($external), 'FILES-02: Inhalt im Linkziel entspricht der Sicherung (geänderte Datei zurück, neue Datei entfernt)');
    T::same('/* vorher */', (string) @file_get_contents($lnkRoot . 'themes/lnk-theme/style.css'), 'themes/ (kein Link) wie bisher wiederhergestellt');
    $leftovers = static fn (string $dir): array => array_values(array_filter(scandir($dir) ?: [], static fn (string $e): bool => preg_match('/^\.?365cms_restore_/', $e) === 1));
    T::same([[$strandedRollback], []], [$leftovers($external), $leftovers($lnkRoot)], 'FILES-02: keine Arbeitsverzeichnisse dieses Laufs im Linkziel oder im CMS-Verzeichnis zurückgelassen, der ältere Rest bleibt');
    T::same('einzige Kopie', (string) @file_get_contents($external . '/' . $strandedRollback . '/content/uploads-alt/einzige-kopie.txt'), 'FILES-02: älteres Rückfall-Verzeichnis im Linkziel unangetastet (nicht verschoben, nicht gelöscht)');

    // Link ohne gültiges Ziel: Abbruch vor Snapshot und Datenbank, nichts geändert.
    $pdo = $connect($databases['lnk']);
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('br_lnk_marker', '1')");
    unlink($lnkRoot . 'uploads');
    symlink($tmp . '/gibt-es-nicht', $lnkRoot . 'uploads');
    $snapshots = count(glob($lnkBackups . '*_backup_*', GLOB_ONLYDIR) ?: []);
    $dangling = $run('restore', $name);
    T::check(empty($dangling['result']['success']) && str_contains((string) ($dangling['exception'] ?? ''), 'symbolischer Link ohne gültiges Verzeichnis'), 'FILES-02: Link ohne Ziel → Abbruch mit Meldung', (string) json_encode($dangling, JSON_UNESCAPED_UNICODE));
    T::same([1, $snapshots], [(int) $pdo->query("SELECT COUNT(*) FROM cms_settings WHERE option_name = 'br_lnk_marker'")->fetchColumn(), count(glob($lnkBackups . '*_backup_*', GLOB_ONLYDIR) ?: [])], 'FILES-02: Datenbank unverändert, kein Snapshot angelegt');
    T::check(is_link($lnkRoot . 'uploads') && readlink($lnkRoot . 'uploads') === $tmp . '/gibt-es-nicht', 'FILES-02: Link unverändert');

    // Platzprüfung des Linkziels vor Snapshot und Datenbank: Rechenweg (entpackte Größe je Verzeichnis aus der Archivprüfung) …
    $space = $run('linked-space');
    T::check(!isset($space['exception']), 'Platzprüfung: Schritt ohne Ausnahme', (string) ($space['exception'] ?? ''));
    T::same(['uploads' => 11, 'themes' => 5], $space['bytes_plain'] ?? null, 'FILES-02: Archivprüfung liefert die entpackte Größe je Zielverzeichnis');
    T::same(['uploads' => 11, 'plugins' => 3], $space['bytes_wrapped'] ?? null, 'FILES-02: … auch unter einem Wrapper-Ordner');
    T::check(str_contains((string) ($space['too_big'] ?? ''), 'Nicht genug freier Speicherplatz im Linkziel von uploads'), 'FILES-02: Inhalt größer als der freie Platz im Linkziel → abgelehnt', (string) ($space['too_big'] ?? ''));
    T::same('ok', $space['fits'] ?? null, 'FILES-02: kleiner Inhalt → angenommen');
    T::same(true, $space['precheck_passes_size'] ?? null, 'FILES-02: Vorprüfung übergibt die Größe aus der Archivprüfung (Quelltext)');

    // … und durchgehend: Linkziel auf einem kleinen eigenen Dateisystem (/dev/shm, im Container 64 MB). Der Inhalt passt dort
    // nicht hinein; die Wiederherstellung muss vor Snapshot und Datenbank abbrechen. Bis zur Nachprüfung lief die Platzprüfung
    // erst nach dem Einspielen der Datenbank („Datenbank wiederhergestellt, das Datei-Archiv nicht“).
    $small = '/dev/shm';
    $smallFree = is_dir($small) && is_writable($small) ? (float) @disk_free_space($small) : 0.0;
    $sameDevice = @stat($small)['dev'] ?? null;
    if ($smallFree <= 0 || $smallFree > 512 * 1024 * 1024 || $sameDevice === (@stat($tmp)['dev'] ?? null) || (float) @disk_free_space($tmp) < 4 * $smallFree) {
        T::info('Platzprüfung durchgehend nicht geprüft: kein kleines eigenes Dateisystem unter /dev/shm (frei: ' . (int) $smallFree . ' Byte); Rechenweg oben geprüft');

        return;
    }
    $smallTarget = $small . '/br-lnk-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($smallTarget, 0755);
    file_put_contents($smallTarget . '/vorher.txt', 'vorher');
    try {
        unlink($lnkRoot . 'uploads');
        symlink($smallTarget, $lnkRoot . 'uploads');
        $bigName = 'full_backup_2026-01-02_00-00-01';
        $bigDir = $lnkBackups . $bigName . '/';
        mkdir($bigDir, 0755);
        foreach (glob($lnkBackups . $name . '/*') ?: [] as $file) {
            copy($file, $bigDir . basename($file));
        }
        $manifest = json_decode((string) file_get_contents($bigDir . 'manifest.json'), true) ?: [];
        $filesName = basename((string) ($manifest['files'] ?? ''));
        T::check(str_ends_with($filesName, '.zip') && is_file($bigDir . $filesName), 'Vollbackup ohne Verschlüsselung (Archiv austauschbar)', $filesName);
        $sparse = $tmp . '/gross.bin';
        $handle = fopen($sparse, 'wb');
        ftruncate($handle, (int) $smallFree + 4 * 1024 * 1024);
        fclose($handle);
        $zip = new ZipArchive();
        $zip->open($bigDir . $filesName, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('uploads/a.txt', 'Original A');
        $zip->addFile($sparse, 'uploads/gross.bin');
        $zip->close();
        unlink($sparse);
        $manifest['checksums']['files'] = ['algorithm' => 'sha256', 'value' => hash_file('sha256', $bigDir . $filesName)];
        file_put_contents($bigDir . 'manifest.json', json_encode($manifest));
        $snapshots = count(glob($lnkBackups . '*_backup_*', GLOB_ONLYDIR) ?: []);
        $full = $run('restore', $bigName);
        T::check(empty($full['result']['success']) && str_contains((string) ($full['exception'] ?? ''), 'Nicht genug freier Speicherplatz im Linkziel von uploads'), 'FILES-02: Linkziel zu klein → Abbruch mit Meldung', (string) json_encode($full, JSON_UNESCAPED_UNICODE));
        T::same([1, $snapshots], [(int) $pdo->query("SELECT COUNT(*) FROM cms_settings WHERE option_name = 'br_lnk_marker'")->fetchColumn(), count(glob($lnkBackups . '*_backup_*', GLOB_ONLYDIR) ?: [])], 'FILES-02: Linkziel zu klein → Datenbank unverändert, kein Snapshot angelegt');
        T::same(['vorher.txt'], array_values(array_diff(scandir($smallTarget) ?: [], ['.', '..'])), 'FILES-02: Linkziel zu klein → Inhalt im Linkziel unverändert');
    } finally {
        exec('rm -rf ' . escapeshellarg($smallTarget));
    }
});

T::finish();
