<?php
declare(strict_types=1);

// Teil von release-4.4.6: Sicherung und Wiederherstellung, Installer, Verhalten ohne Datenbank, Aufbewahrung, Plugins und Themes.

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446betrieb');
$pdo = $site->pdo();
$dir = $site->dir;

// Themes und Plugins als echte Ordner: Wiederherstellung und Plugin-Tests schreiben dorthin, die Verknüpfungen zeigen ins Repository.
foreach (['themes', 'plugins'] as $entry) {
    unlink($dir . '/' . $entry);
    mkdir($dir . '/' . $entry, 0755);
}
exec('cp -r ' . escapeshellarg(dirname(__DIR__, 3) . '/CMS/themes/cms-default') . ' ' . escapeshellarg($dir . '/themes/cms-default'));

/** @return array{0: int, 1: array<string, mixed>, 2: string} Exitcode, JSON, STDERR */
$cli = static function (string $arguments, string $script = 'cli.php') use ($dir): array {
    $process = proc_open('exec ' . escapeshellarg(PHP_BINARY) . ' ' . $script . ' ' . $arguments, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $dir);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    return [proc_close($process), (array) json_decode($out, true), $err . $out];
};
$write = static function (string $path, string $content): void {
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }
    file_put_contents($path, $content);
};
$checksOf = static function (array $verify): array {
    $checks = [];
    array_walk_recursive($verify, static function (mixed $value, string|int $key) use (&$checks): void {
        if ($key === 'label') {
            $checks[] = (string) $value;
        }
    });

    return $checks;
};

$private = $dir . '/private/';
$files = ['downloads/2026/handbuch.pdf', 'invoices/2026/re-1.pdf', 'forms/uploads/anlage.txt', 'community/bild.webp', 'trash/media/alt.jpg'];
$full = '';

T::run('Vollsicherung enthält private Dateien, eine Wiederherstellung bringt sie zurück', static function () use ($cli, $write, $dir, $private, $files, $checksOf, &$full): void {
    foreach ($files as $file) {
        $write($private . $file, 'Inhalt ' . $file);
    }
    $write($private . 'exchange/lauf.json', 'Arbeitsdatei');
    $write($private . 'invoices/privacy-exports/auskunft.zip', 'kurzlebig');
    [$code, $created, $text] = $cli('backup:create --json --allow-root');
    T::same(0, $code, 'Sicherung erstellt', $text);
    $full = (string) ($created['data']['backup'] ?? $created['data']['name'] ?? '');
    $manifest = (array) json_decode((string) file_get_contents($dir . '/backups/' . $full . '/manifest.json'), true);
    $zip = new ZipArchive();
    T::same(true, $zip->open($dir . '/backups/' . $full . '/' . ($manifest['private'] ?? '-')), 'eigener Archivteil', (string) json_encode($manifest));
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = (string) $zip->getNameIndex($i);
    }
    T::same([], array_diff($files, $names), 'alle Bereiche im Archiv');
    T::same([], array_values(preg_grep('/exchange|privacy-exports|live-/', $names) ?: []), 'Arbeitsdateien und kurzlebige Auskünfte nicht im Archiv');
    T::same(hash_file('sha256', $dir . '/backups/' . $full . '/' . $manifest['private']), $manifest['checksums']['private']['value'] ?? null, 'Prüfsumme im Manifest');

    [$code, $verify, $text] = $cli('backup:verify ' . $full . ' --json --allow-root');
    T::same(0, $code, 'Prüfung bestanden', $text);
    T::check(in_array('Private Dateien Struktur', $checksOf($verify), true) || str_contains($text, 'Private Dateien'), 'Prüfung nennt die privaten Dateien', $text);

    foreach ($files as $file) {
        unlink($private . $file);
    }
    exec('rm -r ' . escapeshellarg($private . 'trash') . ' ' . escapeshellarg($private . 'community'));
    file_put_contents($private . 'downloads/neu.txt', 'nach der Sicherung');
    [$code, $restored, $text] = $cli('backup:restore ' . $full . ' --yes --json --allow-root');
    T::same([0, true], [$code, $restored['data']['restored_private'] ?? null], 'Wiederherstellung', $text);
    $actual = array_map(static fn (string $file): string => (string) @file_get_contents($private . $file), $files);
    T::same(array_map(static fn (string $file): string => 'Inhalt ' . $file, $files), $actual, 'alle privaten Dateien zurück');
    T::same([false, 'Arbeitsdatei', 'kurzlebig'], [is_file($private . 'downloads/neu.txt'), file_get_contents($private . 'exchange/lauf.json'), @file_get_contents($private . 'invoices/privacy-exports/auskunft.zip')], 'Bereich ersetzt, Ausnahmen unberührt');
    T::same([true, true], [is_file($private . 'downloads/.htaccess'), is_file($private . 'community/.htaccess')], 'Zugriffssperre in den Bereichen');
    exec('find ' . escapeshellarg($dir) . ' -name "*365cms_restore_*"', $leftovers);
    T::same([], $leftovers, 'keine Arbeitsordner übrig');
});

T::run('Bereiche im privaten Speicher: keine Arbeitsordner, keine Überschneidung', static function () use ($site): void {
    $output = $site->runPhp('echo implode(",", CMS\Services\Backup\PrivateBackupAreas::filter(["downloads", "downloads/intern", "produkte", "exchange", "exchange/x", "forms/uploads", "forms", "../config", "privacy", 7]));');
    T::same('downloads,produkte,forms/uploads', trim($output), 'gefilterte Liste');
});

T::run('Privater Speicher außerhalb des CMS-Ordners, verlinkter Bereich, verschlüsselt', static function () use ($cli, $write, $dir, $site): void {
    $outside = $dir . '/ausserhalb';
    $write($outside . '/invoices/re-2.pdf', 'Rechnung');
    $write($dir . '/speicher/handbuch.pdf', 'Handbuch');
    symlink($dir . '/speicher', $outside . '/downloads');
    $write($outside . '/newsletter/geheim.pdf', 'im Arbeitsbereich');
    $config = (string) file_get_contents($dir . '/config/app.php');
    file_put_contents($dir . '/config/app.php', str_replace('declare(strict_types=1);', "declare(strict_types=1);\ndefine('CMS_PRIVATE_PATH', '" . $outside . "');", $config));
    try {
        $site->runPhp('CMS\Services\BackupService::getInstance()->setEncryptionEnabled(true); $s = CMS\Services\Downloads\DownloadSettings::getInstance(); $s->save(["storage_area" => "newsletter"] + $s->all());');
        [$code, $created, $text] = $cli('backup:create --json --allow-root');
        $name = (string) ($created['data']['backup'] ?? $created['data']['name'] ?? '');
        T::check($code === 0 && str_contains($text, 'Speicherordner newsletter'), 'Downloads in einem Arbeitsbereich werden als nicht gesichert gemeldet', $code . ' ' . $text);
        $manifest = (array) json_decode((string) file_get_contents($dir . '/backups/' . $name . '/manifest.json'), true);
        T::check(str_ends_with((string) ($manifest['private'] ?? ''), '.zip.enc'), 'privater Teil verschlüsselt', (string) ($manifest['private'] ?? ''));
        T::same(0, $cli('backup:verify ' . $name . ' --json --allow-root')[0], 'Prüfung bestanden');
        unlink($outside . '/invoices/re-2.pdf');
        file_put_contents($dir . '/speicher/handbuch.pdf', 'überschrieben');
        [$code, , $text] = $cli('backup:restore ' . $name . ' --yes --json --allow-root');
        T::same([0, 'Rechnung', 'Handbuch', true], [$code, @file_get_contents($outside . '/invoices/re-2.pdf'), file_get_contents($dir . '/speicher/handbuch.pdf'), is_link($outside . '/downloads')], 'im Ziel wiederhergestellt, Link erhalten', $text);
    } finally {
        $site->runPhp('CMS\Services\BackupService::getInstance()->setEncryptionEnabled(false); $s = CMS\Services\Downloads\DownloadSettings::getInstance(); $s->save(["storage_area" => "downloads"] + $s->all());');
        file_put_contents($dir . '/config/app.php', $config);
        exec('rm -r ' . escapeshellarg($outside) . ' ' . escapeshellarg($dir . '/speicher'));
    }
});

T::run('Sicherung ohne privaten Teil (vor 4.4.6) lässt den privaten Speicher stehen und sagt es', static function () use ($cli, $dir, $private, $files, &$full): void {
    $old = 'full_backup_2026-01-01_00-00-00';
    exec('cp -r ' . escapeshellarg($dir . '/backups/' . $full) . ' ' . escapeshellarg($dir . '/backups/' . $old));
    $path = $dir . '/backups/' . $old . '/manifest.json';
    $manifest = (array) json_decode((string) file_get_contents($path), true);
    unlink($dir . '/backups/' . $old . '/' . $manifest['private']);
    unset($manifest['private'], $manifest['private_areas'], $manifest['checksums']['private']);
    $manifest['name'] = $old;
    file_put_contents($path, json_encode($manifest));
    [$code, , $text] = $cli('backup:verify ' . $old . ' --json --allow-root');
    T::check($code === 0 && str_contains($text, 'vor 4.4.6'), 'Prüfung warnt, sperrt aber nicht', $code . ' ' . $text);
    file_put_contents($private . 'downloads/bleibt.txt', 'x');
    [$code, $restored, $text] = $cli('backup:restore ' . $old . ' --yes --json --allow-root');
    T::same([0, false, true, true], [$code, $restored['data']['restored_private'] ?? null, is_file($private . 'downloads/bleibt.txt'), is_file($private . $files[0])], 'private Dateien unverändert', $text);
    T::check(str_contains($text, 'privaten Speichers nicht'), 'Hinweis in der Antwort', $text);
    unlink($private . 'downloads/bleibt.txt');
});

T::run('Symbolische Links: gemeldet, nach der Wiederherstellung wieder da', static function () use ($cli, $write, $dir): void {
    $target = $dir . '/private/live-linkziel';
    $write($target . '/film.mp4', 'Film');
    $write($dir . '/uploads/2026/a.txt', 'a');
    symlink($target, $dir . '/uploads/2026/extern');
    [$code, $created, $text] = $cli('backup:create --json --allow-root');
    $name = (string) ($created['data']['backup'] ?? $created['data']['name'] ?? '');
    T::check($code === 0 && str_contains($text, 'uploads/2026/extern'), 'backup:create nennt den Link', $code . ' ' . $text);
    [$code, , $text] = $cli('backup:verify ' . $name . ' --json --allow-root');
    T::check($code === 0 && str_contains($text, 'extern'), 'backup:verify nennt den Link', $code . ' ' . $text);
    [$code, , $text] = $cli('backup:restore ' . $name . ' --yes --json --allow-root');
    T::same([0, true, 'Film'], [$code, is_link($dir . '/uploads/2026/extern'), @file_get_contents($dir . '/uploads/2026/extern/film.mp4')], 'Link und Inhalt dahinter erhalten', $text);
    unlink($dir . '/uploads/2026/extern');
});

T::run('Dateinamen, die sich nur in der Schreibweise unterscheiden, bleiben wiederherstellbar', static function () use ($cli, $write, $dir, $site): void {
    $names = ['Foto.png', 'foto.png', "\u{E4}.txt", "a\u{308}.txt"];
    foreach ($names as $name) {
        $write($dir . '/uploads/namen/' . $name, 'Inhalt ' . bin2hex($name));
    }
    if (count(array_unique(array_map(static fn (string $name): string => (string) file_get_contents($dir . '/uploads/namen/' . $name), $names))) !== 4) {
        T::info('übersprungen: Dateisystem unterscheidet die Namen nicht');

        return;
    }
    [$code, $created, $text] = $cli('backup:create --json --allow-root');
    $name = (string) ($created['data']['backup'] ?? $created['data']['name'] ?? '');
    exec('rm -r ' . escapeshellarg($dir . '/uploads/namen'));
    [$code, , $text] = $cli('backup:restore ' . $name . ' --yes --json --allow-root');
    T::same([0, array_map(static fn (string $file): string => 'Inhalt ' . bin2hex($file), $names)], [$code, array_map(static fn (string $file): string => (string) @file_get_contents($dir . '/uploads/namen/' . $file), $names)], 'alle vier Dateien zurück', $text);
    $output = $site->runPhp('
        $service = CMS\Services\BackupService::getInstance();
        $path = tempnam(sys_get_temp_dir(), "zip");
        $check = static function (array $entries, ?array $folding) use ($service, $path): string {
            $zip = new ZipArchive();
            $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            foreach ($entries as $entry) { $zip->addFromString($entry, $entry); }
            $zip->close();
            $zip->open($path);
            (new ReflectionProperty($service, "nameFolding"))->setValue($service, $folding === null ? [] : [rtrim(ABSPATH, "/") => $folding]);
            $result = (new ReflectionMethod($service, "inspectRestoreArchive"))->invoke($service, $zip);
            $zip->close();

            return $result["valid"] ? "ja" : "nein";
        };
        $case = ["uploads/B.txt", "uploads/b.txt"];
        $unicode = ["uploads/\u{E4}.txt", "uploads/a\u{308}.txt"];
        echo implode(" ", [$check($case, null), $check($case, ["case" => true, "unicode" => false]), $check($unicode, ["case" => true, "unicode" => false]), $check($unicode, ["case" => false, "unicode" => true]), $check(["uploads/x", "uploads/x/y.txt"], null)]);
        unlink($path);
    ');
    T::same('ja nein ja nein nein', trim($output), 'abgelehnt nur, was im Zieldateisystem zusammenfällt, und Datei/Ordner-Kollisionen');
});

T::run('Adminseite: privater Teil als eigener Download', static function () use ($site, &$full): void {
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $page = $site->request('/admin/backups', $jar);
    T::same(200, $page['status'], 'Seite Sicherungen');
    T::check(str_contains($page['body'], 'Ohne private Dateien'), 'alte Sicherung gekennzeichnet');
    T::same(1, preg_match('#name="csrf_token" value="([^"]+)">\s*<input type="hidden" name="action" value="download">\s*<input type="hidden" name="download_token" value="([^"]+)">\s*<button[^>]*>Privat</button>#', $page['body'], $match), 'Schaltfläche „Privat“');
    $download = $site->request('/admin/backups', $jar, ['csrf_token' => $match[1] ?? '', 'action' => 'download', 'download_token' => $match[2] ?? '']);
    T::check($download['status'] === 200 && str_starts_with($download['body'], 'PK'), 'Archiv wird ausgeliefert', $download['status'] . ' ' . $download['location']);
    // Hinweise beim Erstellen und Einspielen von Hand stehen in der Meldung.
    symlink('/nicht-da', $site->dir . '/uploads/extern-admin');
    $before = glob($site->dir . '/backups/*', GLOB_ONLYDIR) ?: [];
    $send = static fn (array $fields): array => $site->request('/admin/backups', $jar, ['csrf_token' => LiveSite::csrfToken($site->request('/admin/backups', $jar)['body'])] + $fields);
    $created = $send(['action' => 'create_full']);
    $page = $site->request('/admin/backups', $jar)['body'];
    T::check(str_contains($page, 'uploads/extern-admin') && str_contains($page, 'alert-warning'), 'ausgelassener Link in der Meldung', $created['status'] . substr(strip_tags((string) strstr($page, 'class="alert')), 0, 400));
    $new = basename((string) (array_values(array_diff(glob($site->dir . '/backups/*', GLOB_ONLYDIR) ?: [], $before))[0] ?? ''));
    unlink($site->dir . '/private/invoices/2026/re-1.pdf');
    $restored = $send(['action' => 'restore', 'backup_name' => $new]);
    T::same([true, true], [is_file($site->dir . '/private/invoices/2026/re-1.pdf'), is_link($site->dir . '/uploads/extern-admin')], 'Wiederherstellung im Adminbereich', (string) $restored['status']);
    unlink($site->dir . '/uploads/extern-admin');
});

T::run('Abgebrochene Wiederherstellung sperrt, wird gemeldet und lässt sich nachholen', static function () use ($cli, $dir, $site, $pdo): void {
    $pdo->exec('CREATE TABLE cms_abbruchtest (id INT PRIMARY KEY, inhalt TEXT)');
    $insert = $pdo->prepare('INSERT INTO cms_abbruchtest VALUES ' . implode(',', array_fill(0, 500, '(?, ?)')));
    for ($i = 0; $i < 16; $i++) {
        $values = [];
        for ($k = 0; $k < 500; $k++) {
            array_push($values, $i * 500 + $k, str_repeat('Zeile ', 60));
        }
        $insert->execute($values);
    }
    [$code, $created, $text] = $cli('backup:create --database-only --json --allow-root');
    if ($code !== 0) {
        [$code, $created, $text] = $cli('backup:create --json --allow-root');
    }
    $name = (string) ($created['data']['backup'] ?? $created['data']['name'] ?? '');
    T::same(0, $code, 'Sicherung erstellt', $text);

    $journal = $dir . '/cache/.restore-journal.json';
    $process = proc_open('exec ' . escapeshellarg(PHP_BINARY) . ' cli.php backup:restore ' . escapeshellarg($name) . ' --yes --json --allow-root', [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $dir);
    for ($i = 0; $i < 60000 && !is_file($journal); $i++) {
        usleep(500);
        clearstatcache();
    }
    usleep(20000);
    proc_terminate($process, 9);
    proc_close($process);
    clearstatcache();
    if (!is_file($journal)) {
        T::check(false, 'Import war schneller als der Abbruch');

        return;
    }
    $rollback = (string) (json_decode((string) file_get_contents($journal), true)['rollback_backup'] ?? '');
    T::check(is_dir($dir . '/backups/' . $rollback), 'Merker nennt den Sicherungs-Snapshot', $rollback);

    // Ablauf der Update-Sperre: Bis 4.4.5 war die halbe Datenbank danach wieder online.
    @unlink($dir . '/cache/.update.lock');
    foreach (['/', '/admin', '/api/v1/content/posts', '/orders.php', '/cron.php', '/update.php'] as $path) {
        $response = $site->request($path);
        T::same([503, true], [$response['status'], isset($response['headers']['retry-after'])], $path . ' gesperrt', substr($response['body'], 0, 200));
    }
    foreach (['cron.php --json', 'update.php --allow-root'] as $command) {
        T::same(75, $cli(substr((string) strstr($command, ' '), 1), (string) strtok($command, ' '))[0], $command . ' gesperrt');
    }
    [$code, $locked] = $cli('cache:clear --json --allow-root');
    T::same([75, 'restore_interrupted'], [$code, $locked['errors'][0]['code'] ?? $locked['error_code'] ?? null], 'andere Befehle gesperrt', (string) json_encode($locked));
    // Ungünstigster Stand: Einstellungen und Konten fehlen noch.
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec('DROP TABLE IF EXISTS cms_settings, cms_users');
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    [$code, , $text] = $cli('status --json --allow-root');
    T::check($code === 0 && str_contains($text, $rollback) && str_contains($text, 'backup:restore'), 'status meldet Abbruch, Snapshot und Ausweg', $code . ' ' . substr($text, 0, 600));

    $before = glob($dir . '/backups/*', GLOB_ONLYDIR);
    [$code, , $text] = $cli('backup:restore ' . $name . ' --yes --json --allow-root');
    T::same([0, false, 8000], [$code, is_file($journal), (int) $pdo->query('SELECT COUNT(*) FROM cms_abbruchtest')->fetchColumn()], 'zweiter Lauf stellt alles her', $text);
    T::same($before, glob($dir . '/backups/*', GLOB_ONLYDIR), 'kein Snapshot vom halben Stand, der erste bleibt');
    $cli('maintenance:off --json --allow-root');
    T::same(200, $site->request('/')['status'], 'Website wieder erreichbar');
    $pdo->exec('DROP TABLE cms_abbruchtest');
});

T::run('retention:run nennt für jede Regel eine Zahl', static function () use ($cli): void {
    foreach (['--dry-run ', ''] as $flag) {
        [$code, $result, $text] = $cli('retention:run ' . $flag . '--json --allow-root');
        $rules = array_column((array) ($result['data']['rules'] ?? []), 'count', 'rule');
        T::same(0, $code, 'Lauf ' . $flag, substr($text, 0, 400));
        foreach (['password_resets', 'email_tokens', 'community.ip_hash'] as $rule) {
            T::check(is_int($rules[$rule] ?? null), $flag . $rule, json_encode($rules[$rule] ?? null) ?: '');
        }
    }
});

T::run('Plugins: Abhängigkeiten beim Abschalten, Sicherheitsscan', static function () use ($site, $write, $dir): void {
    $header = static fn (string $name, string $extra = ''): string => "<?php\n/**\n * Plugin Name: {$name}\n * Version: 1.0\n{$extra} */\nif (!defined('ABSPATH')) { exit; }\n";
    $write($dir . '/plugins/dep-basis/dep-basis.php', $header('Basis'));
    $write($dir . '/plugins/dep-nutzer/dep-nutzer.php', $header('Nutzer', " * Requires Plugins: dep-basis\n"));
    $sources = [
        'kommentar' => '// ERP-System (v2)' . "\n" . '$text = "Das System (v2)";',
        'javascript' => 'function scan_js(): void { ?><script>/a/.exec("a");</script><?php }',
        'methode' => 'final class ScanTest { public function exec(): int { return 1; } public function &system(): array { static $a = []; return $a; } } function scan_m(object $p): void { $p -> exec(); $p?->exec(); }',
        'fremd' => 'function scan_f(): void { \Fremd\exec("x"); }',
        'system' => 'function scan_a(): void { system("true"); }',
        'global' => 'function scan_b(): void { \system /* x */ ("true"); }',
        'eval' => 'function scan_c(): void { eval("1;"); }',
        'backtick' => 'function scan_d(): string { return (string) `true`; }',
    ];
    foreach ($sources as $name => $source) {
        $write($dir . "/plugins/scan-{$name}/scan-{$name}.php", $header('Scan') . $source . "\n");
    }
    $output = $site->runPhp('
        $manager = CMS\PluginManager::instance();
        $out = [];
        foreach (' . var_export(array_keys($sources), true) . ' as $name) {
            $result = $manager->activatePlugin("scan-" . $name);
            $out[$name] = $result === true ? "ja" : (str_contains((string) $result, "Sicherheitswarnung") ? "nein" : (string) $result);
        }
        $out[] = $manager->activatePlugin("dep-nutzer");
        $out[] = $manager->activatePlugin("dep-basis");
        $out[] = $manager->activatePlugin("dep-nutzer");
        $out[] = $manager->deactivatePlugin("dep-basis");
        $out[] = $manager->pausePlugin("dep-basis");
        $out[] = $manager->pausePlugin("dep-nutzer");
        $out[] = $manager->pausePlugin("dep-basis");
        $out[] = $manager->resumePlugin("dep-nutzer");
        $out[] = $manager->resumePlugin("dep-basis");
        $out[] = $manager->resumePlugin("dep-nutzer");
        $out[] = $manager->deactivatePlugin("dep-nutzer");
        $out[] = $manager->deactivatePlugin("dep-basis");
        foreach ($manager->getActivePlugins() as $slug) { $manager->deactivatePlugin($slug); }
        echo "\n" . json_encode($out, JSON_UNESCAPED_UNICODE);
    ');
    $result = (array) json_decode((string) strrchr($output, "\n"), true);
    T::same(['kommentar' => 'ja', 'javascript' => 'ja', 'methode' => 'ja', 'fremd' => 'ja', 'system' => 'nein', 'global' => 'nein', 'eval' => 'nein', 'backtick' => 'nein'], array_filter($result, 'is_string', ARRAY_FILTER_USE_KEY), 'nur echte Aufrufe abgelehnt', $output);
    $missing = 'Fehlende Abhängigkeit(en): dep-basis. Bitte zuerst aktivieren.';
    $needed = 'Wird benötigt von: dep-nutzer. Bitte zuerst deaktivieren.';
    T::same([$missing, true, true, $needed, $needed, true, true, 'Pausierte Abhängigkeit(en): dep-basis. Bitte zuerst fortsetzen.', true, true, true, true], array_values(array_filter($result, 'is_int', ARRAY_FILTER_USE_KEY)), 'Basis-Plugin erst nach dem abhängigen abschaltbar', $output);
});

T::run('Themes: verlangte CMS-Version', static function () use ($site, $dir): void {
    exec('cp -r ' . escapeshellarg($dir . '/themes/cms-default') . ' ' . escapeshellarg($dir . '/themes/zu-neu'));
    $manifest = (array) json_decode((string) file_get_contents($dir . '/themes/zu-neu/theme.json'), true);
    $switch = static function (mixed $requirement) use ($site, $dir, $manifest): string {
        file_put_contents($dir . '/themes/zu-neu/theme.json', json_encode(['slug' => 'zu-neu', 'requires_cms' => $requirement] + $manifest));

        return trim($site->runPhp('echo CMS\ThemeManager::instance()->switchTheme("zu-neu") === true ? "ja" : CMS\ThemeManager::instance()->switchTheme("zu-neu");'));
    };
    $refused = $switch('>=99.0.0');
    T::check(str_starts_with($refused, 'Benötigt 365CMS 99.0.0 oder höher.'), 'zu neues Theme abgelehnt', $refused);
    T::same('', trim($site->runPhp('echo CMS\ThemeManager::instance()->getActiveThemeSlug() === "zu-neu" ? "gewechselt" : "";')), 'aktives Theme unverändert');
    T::same(['ja', 'ja'], [$switch('>=4.0'), $switch('beliebig')], 'passende und unlesbare Angaben erlaubt');
    $site->runPhp('CMS\ThemeManager::instance()->switchTheme("cms-default");');
});

T::run('Gescheiterte Erstinstallation hinterlässt keinen Ordner', static function () use ($site, $dir): void {
    $zip = new ZipArchive();
    $good = $dir . '/private/live-gut.zip';
    $zip->open($good, ZipArchive::CREATE);
    $zip->addFromString('erstplugin/erstplugin.php', "<?php\n/**\n * Plugin Name: Erst\n * Version: 1.0.0\n */\n");
    $zip->close();
    file_put_contents($dir . '/private/live-kaputt.zip', substr((string) file_get_contents($good), 0, 60));
    $output = $site->runPhp('
        eval(\'namespace CMS\Http; final class Client { public static string $file = ""; private static ?self $i = null; public static function getInstance(): self { return self::$i ??= new self(); }
            public function get(string $url, array $options = []): array { return ["success" => true, "status" => 200, "body" => (string) file_get_contents(self::$file), "headers" => [], "contentType" => "application/zip"]; }
            public static function resolveHostAddresses(string $host): array { return ["93.184.216.34"]; } public static function isNonPublicIp(string $ip): bool { return false; } public static function clearResolvedHostCache(): void {} }\');
        $out = [];
        foreach (["kaputt", "gut"] as $package) {
            CMS\Http\Client::$file = ABSPATH . "private/live-" . $package . ".zip";
            $result = CMS\Services\UpdateService::getInstance()->downloadAndInstallUpdate("https://365cms.de/marketplace/plugins/erstplugin.zip", hash_file("sha256", CMS\Http\Client::$file), PLUGIN_PATH . "erstplugin/", "plugin", "erstplugin", "1.0.0");
            clearstatcache();
            $out[] = [!empty($result["success"]), is_dir(PLUGIN_PATH . "erstplugin")];
        }
        echo "\n" . json_encode($out);
    ');
    T::same([[false, false], [true, true]], json_decode((string) strrchr($output, "\n"), true), 'zweiter Versuch gelingt', $output);
    mkdir($dir . '/plugins/leer-geblieben');
    $installed = $site->runPhp('require ABSPATH . "admin/modules/plugins/PluginMarketplaceModule.php"; echo implode(",", (new ReflectionMethod("PluginMarketplaceModule", "getInstalledSlugs"))->invoke(new PluginMarketplaceModule()));');
    T::check(str_contains($installed, 'erstplugin') && !str_contains($installed, 'leer-geblieben'), 'leerer Ordner gilt nicht als installiert', $installed);
    $site->runPhp('require ABSPATH . "admin/modules/plugins/PluginMarketplaceModule.php"; (new PluginMarketplaceModule())->installPlugin("leer-geblieben");');
    clearstatcache();
    T::same([false, true], [is_dir($dir . '/plugins/leer-geblieben'), is_dir($dir . '/plugins/erstplugin')], 'liegen gebliebener leerer Ordner sperrt nicht mehr');
});

$config = $dir . '/config/app.php';
T::run('Plugin mit ausgefallener eigener Datenbank: Fehler des Plugins, nicht des CMS', static function () use ($site): void {
    $output = $site->runPhp('
        CMS\Database::instance();
        try { new PDO("mysql:host=127.0.0.1;port=1;dbname=x", "x", "x", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); } catch (PDOException $e) {}
        $lost = new PDOException("weg"); $lost->errorInfo = ["HY000", 4031, "weg"];
        $out = [CMS\Database::isConnectionFailure($e), CMS\Database::isConnectionFailure($lost)];
        $killer = CMS\Database::instance()->getPdo();
        try { $killer->exec("KILL CONNECTION_ID()"); } catch (PDOException) {}
        try { $killer->query("SELECT 1"); } catch (PDOException) {}
        $out[] = CMS\Database::isConnectionFailure($lost);
        echo "\n" . json_encode($out);
    ');
    T::same([false, false, true], json_decode((string) strrchr($output, "\n"), true), 'nur der Ausfall der CMS-Datenbank zählt', $output);
});

T::run('Datenbank nicht erreichbar: 503 mit Retry-After statt leerer 500', static function () use ($site, $cli, $config): void {
    $original = (string) file_get_contents($config);
    $offline = preg_replace("/define\('DB_HOST',\s*'[^']*'\)/", "define('DB_HOST', '127.0.0.1;port=1')", $original);
    file_put_contents($config, $offline . "define('CMS_CRON_ALLOW_ROOT', true);\n");
    sleep(3); // OPcache prüft Dateien nur alle zwei Sekunden
    $marker = strlen($site->logs());
    try {
        foreach (['/', '/blog', '/cms-login', '/admin', '/api/v1/content/posts', '/orders.php', '/cron.php', '/update.php'] as $path) {
            $response = $site->request($path);
            T::same([503, true, true], [$response['status'], isset($response['headers']['retry-after']), str_contains(implode(',', $response['headers']['cache-control'] ?? []), 'no-store')], $path);
            T::check($response['body'] !== '' && !str_contains($response['body'], '127.0.0.1;') && !str_contains($response['body'], (string) getenv('CMS_TEST_DB_USER') . "'"), $path . ' mit Text, ohne Zugangsdaten');
        }
        foreach (['--status --allow-root', '--allow-root'] as $arguments) {
            [$code, $result, $text] = $cli($arguments, 'update.php');
            T::same([1, false, 'bootstrap_failed'], [$code, $result['success'] ?? null, $result['error_code'] ?? null], 'update.php ' . $arguments, $text);
        }
        [$code, , $text] = $cli('--allow-root', 'cron.php');
        T::check($code === 1 && str_contains($text, 'Datenbank'), 'cron.php ohne --json nennt den Grund', $code . ' ' . $text);
    } finally {
        file_put_contents($config, $original);
        sleep(3);
    }
    T::same(200, $site->request('/')['status'], 'danach wieder 200');
    T::same([], array_values(preg_grep('/PHP Fatal/', explode("\n", substr($site->logs(), $marker))) ?: []), 'kein ungefangener Abbruch');
    foreach (glob($site->dir . '/logs/*.log') ?: [] as $log) {
        file_put_contents($log, ''); // Die Meldungen über den Ausfall sind gewollt.
    }
});

// ── Installer ────────────────────────────────────────────────────────────────

$db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $site->dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
$post = static function (string $step, string $jar, array $fields) use ($site): array {
    $token = LiveSite::csrfToken($site->request('/install.php?step=' . $step, $jar)['body']);

    return $site->request('/install.php?step=' . $step, $jar, ['csrf_token' => $token, 'step' => $step] + $fields);
};
$databaseStep = static fn (string $jar, array $data, array $extra = []): array => $post('2', $jar, ['test_db' => '1', 'reinstall_flag' => '0'] + $extra + $data);
$siteStep = static fn (string $jar, string $url): array => $post('3', $jar, ['site_config' => '1', 'site_name' => 'Neu', 'site_url' => $url, 'admin_email' => 'neu@example.test']);
$finish = static function (string $jar) use ($post): array {
    $post('4', $jar, ['admin_layout' => '1', 'admin_menu_profile' => 'classic']);

    return $post('5', $jar, ['install' => '1', 'admin_username' => 'inhaber', 'admin_email' => 'neu@example.test', 'admin_password' => LiveSite::ADMIN_PASSWORD, 'admin_password_confirm' => LiveSite::ADMIN_PASSWORD]);
};
$uninstall = static function (bool $emptyDatabase) use ($dir, $config, $pdo): void {
    @unlink($config);
    @unlink($dir . '/config/install.lock');
    foreach (glob($dir . '/cache/db_*.flag') ?: [] as $flag) {
        unlink($flag);
    }
    if ($emptyDatabase) {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $pdo->exec("DROP TABLE `{$table}`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
};

T::run('Installer: vorhandene Tabellen nur mit ausdrücklicher Bestätigung löschen', static function () use ($site, $pdo, $db, $databaseStep, $siteStep, $finish, $uninstall, $config): void {
    $pdo->exec('CREATE TABLE cms_fremd (id INT)');
    $pdo->exec('INSERT INTO cms_fremd VALUES (7)');
    $uninstall(false);
    $jar = $site->newJar();
    $answer = $databaseStep($jar, $db);
    T::check($answer['status'] === 200 && str_contains($answer['body'], 'Tabellen mit dem Präfix cms_') && str_contains($answer['body'], 'CMS_ENCRYPTION_KEY'), 'Schritt 2 hält an und nennt den Umzugsweg', (string) $answer['status']);
    $answer = $databaseStep($site->newJar(), $db, ['confirm_delete' => '1']);
    T::same(200, $answer['status'], 'Bestätigung ohne vorher gezeigte Warnung zählt nicht');
    $other = $databaseStep($site->newJar(), ['db_prefix' => 'neu_'] + $db);
    T::same([302, 7], [$other['status'], (int) $pdo->query('SELECT id FROM cms_fremd')->fetchColumn()], 'anderes Präfix läuft durch, Tabelle steht');
    // Bestätigt für cms_, dann Wechsel auf ein anderes belegtes Präfix: erneut fragen.
    $pdo->exec('CREATE TABLE zwei_x (id INT)');
    T::same(302, $databaseStep($jar, $db, ['confirm_delete' => '1'])['status'], 'mit Bestätigung weiter');
    T::same(200, $databaseStep($jar, ['db_prefix' => 'zwei_'] + $db, ['confirm_delete' => '1'])['status'], 'andere Datenbankangaben: erneut fragen');
    T::same(302, $databaseStep($jar, ['db_prefix' => 'zwei_'] + $db, ['confirm_delete' => '1'])['status'], 'auch dort bestätigbar');
    // Schritt 5 prüft selbst: Tabellen, die erst nach Schritt 2 entstanden, bleiben.
    $late = $site->newJar();
    $databaseStep($late, ['db_prefix' => 'drei_'] + $db);
    $siteStep($late, $site->base);
    $pdo->exec('CREATE TABLE drei_x (id INT)');
    $answer = $finish($late);
    T::check($answer['status'] === 200 && str_contains($answer['body'], 'nicht bestätigt') && !is_file($config), 'Schritt 5 ohne Bestätigung schreibt nichts', (string) $answer['status']);
    T::same(1, count($pdo->query("SHOW TABLES LIKE 'drei\\_x'")->fetchAll()), 'Tabelle steht noch');
    $databaseStep($jar, $db);
    $databaseStep($jar, $db, ['confirm_delete' => '1']);
    $siteStep($jar, $site->base);
    $answer = $finish($jar);
    T::same([302, 0], [$answer['status'], count($pdo->query("SHOW TABLES LIKE 'cms\\_fremd'")->fetchAll())], 'bestätigt: Neuinstallation', substr(strip_tags($answer['body']), -400));
});

T::run('Installer: Unterordner und Adresse mit Pfad ablehnen', static function () use ($site, $dir, $db, $databaseStep, $siteStep, $uninstall): void {
    $uninstall(true);
    symlink($dir, $dir . '/unterordner');
    $page = $site->request('/unterordner/install.php');
    unlink($dir . '/unterordner');
    T::check(str_contains($page['body'], 'Unterordner nicht möglich') && preg_match('/<button[^>]*disabled[^>]*>\s*Weiter/', $page['body']) === 1, 'Schritt 1 hält im Unterordner an', (string) $page['status']);
    T::check(!str_contains($site->request('/install.php')['body'], 'Unterordner nicht möglich'), 'oberste Ebene ohne Hinweis');
    $jar = $site->newJar();
    $databaseStep($jar, $db);
    $answer = $siteStep($jar, $site->base . '/cms');
    T::check($answer['status'] === 200 && str_contains($answer['body'], 'keinen Unterordner'), 'Schritt 3 lehnt eine Adresse mit Pfad ab', (string) $answer['status']);
    T::same(302, $siteStep($jar, $site->base)['status'], 'Adresse ohne Pfad gelingt');
});

T::run('Installer: fehlende Rechte und Fehler in Schritt 5 sperren nicht aus', static function () use ($site, $pdo, $dir, $config, $db, $databaseStep, $siteStep, $finish, $uninstall): void {
    $uninstall(true);
    $user = 'cmst_' . bin2hex(random_bytes(5));
    $password = " ge'h\\eim ";
    $hosts = ['127.0.0.1', 'localhost', '%'];
    $admin = new PDO('mysql:host=' . $db['db_host'] . ';charset=utf8mb4', $db['db_user'], $db['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $grant = static function (string $rights) use ($admin, $user, $hosts, $db): void {
        foreach ($hosts as $host) {
            $admin->exec("GRANT {$rights} ON `{$db['db_name']}`.* TO '{$user}'@'{$host}'");
        }
    };
    try {
        foreach ($hosts as $host) {
            $admin->exec("CREATE USER '{$user}'@'{$host}' IDENTIFIED BY " . $admin->quote($password));
        }
        $grant('SELECT, INSERT, UPDATE, DELETE');
    } catch (PDOException) {
        T::info('übersprungen: Testkonto darf keine Datenbankkonten anlegen');

        return;
    }
    try {
        $account = ['db_user' => $user, 'db_pass' => $password] + $db;
        $jar = $site->newJar();
        $answer = $databaseStep($jar, $account);
        T::check($answer['status'] === 200 && str_contains($answer['body'], 'Recht CREATE'), 'Schritt 2 nennt das fehlende Recht', (string) $answer['status']);
        $grant('ALL PRIVILEGES');
        T::same(302, $databaseStep($jar, $account)['status'], 'mit Rechten weiter');
        $siteStep($jar, $site->base);
        foreach ($hosts as $host) {
            $admin->exec("REVOKE CREATE ON `{$db['db_name']}`.* FROM '{$user}'@'{$host}'");
        }
        $answer = $finish($jar);
        T::check($answer['status'] === 200 && str_contains($answer['body'], 'nicht angelegt'), 'Schritt 5 meldet den Fehler', (string) $answer['status']);
        T::same([false, []], [is_file($config), glob($dir . '/config/app.backup-*') ?: []], 'Konfiguration zurückgenommen');
        T::check(in_array($site->request('/')['status'], [302, 503], true) && $pdo->query('SHOW TABLES')->fetchAll() === [], 'Startseite legt nichts an');
        $grant('ALL PRIVILEGES');
        $answer = $finish($jar);
        T::same(302, $answer['status'], 'Wiederholung in derselben Sitzung gelingt', substr(strip_tags($answer['body']), -400));
        T::same(['inhaber'], $pdo->query('SELECT username FROM cms_users')->fetchAll(PDO::FETCH_COLUMN), 'nur das gewählte Konto');
        T::same(200, $site->request('/')['status'], 'Website läuft, Passwort mit Leerzeichen am Rand unverändert übernommen');
        $written = (string) file_get_contents($config);
        file_put_contents($config, str_replace("'SITE_URL_PATH', '/'", "'SITE_URL_PATH', '/cms/'", $written));
        $output = $site->runPhp('require_once ABSPATH . "install/InstallerService.php"; $s = new CMS\Install\InstallerService(rtrim(ABSPATH, "/")); $c = $s->parseExistingConfig(); $c["smtp_pass"] = " ge heim "; echo json_encode($s->updateConfigFile($c, []));');
        $rewritten = (string) file_get_contents($config);
        file_put_contents($config, $written);
        T::check(str_contains($rewritten, "'SITE_URL_PATH', '/cms/'") && preg_match("/'SMTP_PASS',\s+' ge heim '/", $rewritten) === 1 && str_contains($rewritten, "' ge\\'h\\\\eim '"), 'Neuschreiben erhält Unterordner und Geheimnisse', $output);

        // Neuinstallation über den Bestand scheitert nach dem Leeren: gleiche Sitzung darf weiter, andere nicht.
        $owner = $site->login('inhaber', LiveSite::ADMIN_PASSWORD);
        array_map('unlink', glob($dir . '/config/app.backup-*') ?: []);
        T::check(is_string($owner) && $owner !== '', 'Anmeldung mit dem gewählten Konto');
        $reauth = $site->request('/install.php?step=2', $owner);
        $site->request('/install.php?step=2', $owner, ['csrf_token' => LiveSite::csrfToken($reauth['body']), 'installer_reauth' => '1', 'reauth_password' => LiveSite::ADMIN_PASSWORD, 'reinstall' => '1']);
        $databaseStep($owner, $account, ['reinstall_flag' => '1']);
        T::same(302, $databaseStep($owner, $account, ['reinstall_flag' => '1', 'confirm_delete' => '1'])['status'], 'Neuinstallation über den Bestand bestätigt');
        $siteStep($owner, $site->base);
        foreach ($hosts as $host) {
            $admin->exec("REVOKE CREATE ON `{$db['db_name']}`.* FROM '{$user}'@'{$host}'");
        }
        $answer = $finish($owner);
        T::check($answer['status'] === 200 && str_contains($answer['body'], 'in diesem Browser wiederholen'), 'Fehler nach dem Leeren nennt den Ausweg', $answer['status'] . substr(strip_tags($answer['body']), -500));
        T::same([false, 1], [is_file($config), count(glob($dir . '/config/app.backup-*') ?: [])], 'keine Konfiguration ohne Konten, Sicherungskopie bleibt');
        T::same(403, $site->request('/install.php?step=2')['status'], 'fremde Sitzung bleibt ausgesperrt');
        T::same([], $pdo->query('SHOW TABLES')->fetchAll(), 'kein Standard-Admin durch Seitenaufrufe');
        $grant('ALL PRIVILEGES');
        T::same(302, $finish($owner)['status'], 'Wiederholung in derselben Sitzung');
        T::same(['inhaber'], $pdo->query('SELECT username FROM cms_users')->fetchAll(PDO::FETCH_COLUMN), 'genau ein Konto');
        array_map('unlink', glob($dir . '/config/app.backup-*') ?: []);
        $site->request('/');

        // Recht CREATE nachträglich entzogen, alle Tabellen da: gilt als fertig, kein neuer Versuch jede Minute.
        foreach ($hosts as $host) {
            $admin->exec("REVOKE CREATE ON `{$db['db_name']}`.* FROM '{$user}'@'{$host}'");
        }
        foreach (glob($dir . '/cache/db_*.flag') ?: [] as $flag) {
            unlink($flag);
        }
        $site->request('/');
        T::same([1, 0], [count(glob($dir . '/cache/db_schema_v[0-9]*.flag') ?: []), count(glob($dir . '/cache/db_runtime_retry_*.flag') ?: [])], 'vollständiges Schema ohne Recht CREATE gilt als fertig');
        $grant('ALL PRIVILEGES');

        // Tabellen fehlen, Rechte auch: Der Core darf das Schema nicht als fertig vormerken.
        foreach ($hosts as $host) {
            $admin->exec("REVOKE CREATE ON `{$db['db_name']}`.* FROM '{$user}'@'{$host}'");
        }
        $pdo->exec('DROP TABLE cms_password_history');
        foreach (glob($dir . '/cache/db_*.flag') ?: [] as $flag) {
            unlink($flag);
        }
        $site->request('/');
        T::same([], glob($dir . '/cache/db_schema_v[0-9]*.flag'), 'unvollständiges Schema nicht als fertig vorgemerkt');
        $grant('ALL PRIVILEGES');
        touch((string) (glob($dir . '/cache/db_runtime_retry_*.flag')[0] ?? $dir . '/cache/fehlt'), time() - 120);
        $site->request('/');
        T::same([1, 1], [count(glob($dir . '/cache/db_schema_v[0-9]*.flag') ?: []), count($pdo->query("SHOW TABLES LIKE 'cms\\_password\\_history'")->fetchAll())], 'später selbst nachgeholt');
    } finally {
        foreach ($hosts as $host) {
            $admin->exec("DROP USER IF EXISTS '{$user}'@'{$host}'");
        }
    }
    foreach (glob($dir . '/logs/*.log') ?: [] as $log) {
        file_put_contents($log, implode("\n", preg_grep('/CREATE command denied|SchemaManager/', explode("\n", (string) file_get_contents($log)), PREG_GREP_INVERT) ?: []));
    }
});

$assertCleanLogs($site);
