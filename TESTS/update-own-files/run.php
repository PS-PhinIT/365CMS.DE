<?php
/**
 * Eigene Dateien überstehen Updates (4.5.1).
 *
 * Das echte UpdateService::downloadAndInstallUpdate() und update-recover.php laufen gegen Wegwerf-Installationen (Worker aus
 * TESTS/update-swap/install-failures.php, ohne Netz und Datenbank). Geprüft wird, was im CMS-Verzeichnis stehen bleibt, was in
 * backups/update-dateien/ landet, und dass ein Abbruch beim Sichern nichts verliert. Die Fälle mit SIGKILL brauchen strace.
 *
 *   php TESTS/update-own-files/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';

T::$verbose = in_array('-v', $argv ?? [], true);
define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'CMS\\') && is_file($file)) {
        require_once $file;
    }
});

use CMS\Services\BackupService;
use CMS\Services\Update\OwnFileKeeper;
use CMS\Services\UpdateService;

const OWN_WORKER = __DIR__ . '/../update-swap/install-failures.php';
const STORE = 'backups/update-dateien/';

/** Neues Arbeitsverzeichnis mit site/CMS und logs; wird am Ende gelöscht. */
function ownTemp(): string
{
    $dir = (string) realpath(sys_get_temp_dir()) . '/cms-own-files-' . bin2hex(random_bytes(4));
    mkdir($dir . '/site/CMS/cache', 0755, true);
    mkdir($dir . '/logs');
    register_shutdown_function(static function () use ($dir): void {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    });

    return $dir;
}

/** @param array<string, string> $files */
function ownWrite(string $root, array $files): void
{
    foreach ($files as $path => $content) {
        is_dir(dirname($root . '/' . $path)) || mkdir(dirname($root . '/' . $path), 0755, true);
        file_put_contents($root . '/' . $path, $content);
    }
}

/** @return array<string, string> Pfad => Inhalt; in der Ablage steht `*` für den Namen des Ordners. Ohne cache/, Beigaben der Ablage und die Klasse im Testpaket. */
function ownRead(string $root): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $item) {
        $path = substr($item->getPathname(), strlen($root) + 1);
        $path = (string) preg_replace('~^' . STORE . '[^/]+/~', STORE . '*/', $path);
        if (!str_starts_with($path, 'cache/') && !str_starts_with($path, 'core/Services/') && preg_match('~^' . STORE . '(?:\.htaccess|index\.html|\*/(?:inhalt\.json|LIESMICH\.txt))$~', $path) !== 1) {
            $files[$path] = $item->isLink() ? '-> ' . readlink($item->getPathname()) : (string) file_get_contents($item->getPathname());
        }
    }
    ksort($files);

    return $files;
}

/** @param array<string, string> $files */
function ownZip(string $file, array $files, string $prefix = 'CMS/'): string
{
    $zip = new ZipArchive();
    $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $path => $content) {
        $zip->addFromString($prefix . $path, $content);
    }
    $zip->close();

    return $file;
}

/** Prüfsummenliste, wie RELEASE/tools/build-release.php sie schreibt. @param array<string, string> $files */
function ownList(array $files, string $version): array
{
    $list = '';
    foreach ($files as $path => $content) {
        $list .= hash('sha256', $content) . '  ' . $path . "\n";
    }

    return $files + ['core/checksums.sha256' => $list . '# 365CMS ' . $version . "\n"];
}

/** Startet den Worker, auf Wunsch mit SIGKILL beim N-ten rename(). @param array<string, mixed> $job @return array<string, mixed> */
function ownRun(string $dir, array $job, int $killAt = 0): array
{
    $strace = $killAt > 0 ? 'strace -f -qq -o /dev/null -e trace=rename,renameat,renameat2 -e inject=rename,renameat,renameat2:signal=KILL:when=' . $killAt . ' ' : '';
    $job += ['root' => $dir . '/site/CMS', 'logs' => $dir . '/logs', 'package' => $dir . '/package.zip', 'paths' => true];
    $output = (string) shell_exec($strace . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(OWN_WORKER) . ' --worker ' . escapeshellarg(base64_encode((string) json_encode($job))) . ' 2>/dev/null');

    return (array) json_decode($output, true);
}

/** @return list<string> */
function ownLeftovers(string $directory): array
{
    return array_values(array_filter(scandir($directory) ?: [], static fn (string $name): bool => str_starts_with($name, '365cms_upd_')));
}

// Ausgelieferte Dateien der alten und der neuen Version; die Liste im neuen Paket spielt für das Update keine Rolle.
$old = [
    'index.php' => 'index alt', 'core/Version.php' => '4.2.0', 'core/Weg.php' => 'entfällt', 'admin/a.php' => 'admin alt', 'assets/app.css' => 'css alt', 'lang/de.yaml' => 'de',
    'plugins/cms-importer/cms-importer.php' => 'importer alt', 'themes/cms-default/style.css' => 'stil alt', 'themes/cms-default/theme.json' => '{}',
];
$new = [
    'index.php' => 'index neu', 'core/Version.php' => '4.2.1', 'core/Services/Update/OwnFileKeeper.php' => (string) @file_get_contents(ABSPATH . 'core/Services/Update/OwnFileKeeper.php'),
    'admin/a.php' => 'admin neu', 'assets/app.css' => 'css neu', 'lang/de.yaml' => 'de',
    'plugins/cms-importer/cms-importer.php' => 'importer neu', 'themes/cms-default/style.css' => 'stil neu', 'themes/cms-default/theme.json' => '{}',
];
$rootFiles = [
    'DOC/a.txt' => 'eigen', 'doc/b.md' => 'eigen', 'data/c.csv' => 'eigen', 'vendor/meins/d.php' => 'eigen', 'mein-ordner/tief/e.txt' => 'eigen', 'eigene-datei.html' => 'eigen',
    'README.md' => 'eigen', 'CHANGELOG.md' => 'eigen', 'default.php' => 'eigen', 'media-proxy.php' => 'eigen', 'update.json' => '{"meins":1}',
    'uploads/eigen/f.jpg' => 'eigen', 'plugins/fremd/fremd.php' => 'eigen', 'themes/meins/style.css' => 'eigen', 'config/app.php' => 'eigen',
];
$newFiles = array_diff_key($new, ['core/Services/Update/OwnFileKeeper.php' => true]);

T::run('Core-Update: eigene Einträge im CMS-Verzeichnis und in uploads/ bleiben', static function () use ($old, $new, $newFiles, $rootFiles): void {
    $dir = ownTemp();
    ownWrite($dir . '/site/CMS', ownList($old, '4.2.0') + $rootFiles);
    ownWrite($dir . '/site', ['DOC/oben.txt' => 'eigen', 'doc/oben.md' => 'eigen', 'andere/x.txt' => 'eigen']);
    ownZip($dir . '/package.zip', $new);
    $result = ownRun($dir, ['mode' => 'install'])['result'] ?? [];
    T::check(!empty($result['success']), 'Update erfolgreich', (string) ($result['message'] ?? ''));
    $expected = $newFiles + $rootFiles;
    ksort($expected);
    T::same($expected, ownRead($dir . '/site/CMS'), 'neuer Core, alles Eigene unverändert, nichts unnötig gesichert');
    T::same(['.', '..', 'CMS', 'DOC', 'andere', 'doc'], scandir($dir . '/site'), 'Ordner neben dem CMS-Verzeichnis unangetastet, keine Arbeitsordner');
    T::check(str_contains((string) ($result['message'] ?? ''), 'sind geblieben: CHANGELOG.md, DOC, README.md, data'), 'Meldung nennt die Einträge', (string) ($result['message'] ?? ''));
});

T::run('Dateien aus dem Paket liegen nie in der Zukunft', static function () use ($old, $new): void {
    // OPcache übergeht solche Dateien; ein am Tag der Veröffentlichung eingespieltes Update lief dadurch stundenlang ohne ihn.
    $dir = ownTemp();
    ownWrite($dir . '/site/CMS', ownList($old, '4.2.0'));
    ownZip($dir . '/package.zip', $new);
    $zip = new ZipArchive();
    $zip->open($dir . '/package.zip');
    $zip->setMtimeName('CMS/index.php', time() + 86400 * 2);
    $zip->setMtimeName('CMS/core/Version.php', time() + 86400 * 2);
    $zip->setMtimeName('CMS/admin/a.php', 1700000000);
    $zip->close();
    $result = ownRun($dir, ['mode' => 'install'])['result'] ?? [];
    T::check(!empty($result['success']), 'Update erfolgreich', (string) ($result['message'] ?? ''));
    clearstatcache();
    foreach (['index.php', 'core/Version.php'] as $path) {
        T::check(filemtime($dir . '/site/CMS/' . $path) <= time(), $path . ': Zeit auf jetzt gesetzt');
    }
    T::same(1700000000, filemtime($dir . '/site/CMS/admin/a.php'), 'vergangene Zeit bleibt');
});

T::run('Core-Update: Eigenes in ersetzten Ordnern wird gesichert', static function () use ($old, $new, $newFiles): void {
    $dir = ownTemp();
    $cms = $dir . '/site/CMS';
    ownWrite($cms, ['themes/cms-default/style.css' => 'stil angepasst', 'admin/a.php' => 'admin neu'] + ownList($old, '4.2.0') + [
        'assets/logo.png' => 'logo', 'assets/.htaccess' => 'regel', 'admin/eigenes.php' => '<?php', 'admin/eigenes.php.gesichert' => 'gleicher Name', 'lang/xx.yaml' => 'xx',
        'themes/cms-default/mein/g.css' => 'g', 'plugins/cms-importer/daten/h.json' => 'h',
    ]);
    $hasLink = @symlink('../uploads', $cms . '/assets/link');
    ownZip($dir . '/package.zip', $new);
    $result = ownRun($dir, ['mode' => 'install'])['result'] ?? [];
    T::check(!empty($result['success']), 'Update erfolgreich', (string) ($result['message'] ?? ''));
    $expected = $newFiles + [
        STORE . '*/eigene/assets/logo.png' => 'logo', STORE . '*/eigene/assets/.htaccess.gesichert' => 'regel', STORE . '*/eigene/admin/eigenes.php.gesichert' => '<?php',
        STORE . '*/eigene/admin/eigenes.php.gesichert-2' => 'gleicher Name', STORE . '*/eigene/lang/xx.yaml' => 'xx', STORE . '*/eigene/themes/cms-default/mein/g.css' => 'g',
        STORE . '*/eigene/plugins/cms-importer/daten/h.json' => 'h', STORE . '*/geaendert/themes/cms-default/style.css' => 'stil angepasst',
    ] + ($hasLink ? [STORE . '*/eigene/assets/link' => '-> ../uploads'] : []);
    ksort($expected);
    T::same($expected, ownRead($cms), 'Eigenes und Geändertes in der Ablage, nicht im neuen Core; unveränderte alte Dateien nicht');
    T::same([], ownLeftovers($dir . '/site'), 'kein Rollback-Verzeichnis übrig');

    $folders = OwnFileKeeper::folders($cms);
    $folder = $folders[0] ?? ['name' => '', 'path' => '?', 'own' => [], 'changed' => [], 'bytes' => 0, 'from_version' => '', 'to_version' => '', 'list' => false, 'review' => true];
    T::same([1, ['themes/cms-default/style.css'], true, false], [count($folders), $folder['changed'], $folder['list'], $folder['review']], 'Verzeichnis der Sicherung');
    T::check(preg_match('/^\d{4}-\d\d-\d\d_\d{6}_365CMS-4\.2\.0_[0-9a-f]{16}$/', $folder['name']) === 1 && $folder['to_version'] === '4.2.1', 'Ordnername nennt Zeit und Version, endet zufällig', $folder['name']);
    T::check(str_contains((string) ($result['message'] ?? ''), $folder['path']), 'Meldung nennt den Ordner', (string) ($result['message'] ?? ''));
    T::check(str_contains((string) @file_get_contents($cms . '/' . STORE . '.htaccess'), 'Require all denied') && is_file($cms . '/' . STORE . 'index.html'), 'Ablage gesperrt');
    T::check(is_file($cms . '/' . $folder['path'] . '/LIESMICH.txt'), 'Hinweis liegt bei');

    // Ein zweites Update fasst die Ablage nicht an.
    ownWrite($cms, ownList($newFiles, '4.2.1'));
    ownRun($dir, ['mode' => 'install']);
    T::same($expected, ownRead($cms), 'nächstes Update lässt die Ablage stehen und sichert nichts doppelt');

    $service = (new ReflectionClass(BackupService::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($service, 'backupRootPath'))->setValue($service, $cms . '/backups/');
    T::same([], $service->listBackups(), 'Ablage erscheint nicht als Backup und wird nicht mit alten Backups gelöscht');
});

T::run('Core-Update ohne Dateiliste (bis 4.4.2): vorsichtig sichern', static function () use ($old, $new, $newFiles): void {
    $dir = ownTemp();
    ownWrite($dir . '/site/CMS', $old + ['assets/logo.png' => 'logo']);
    ownZip($dir . '/package.zip', $new);
    $result = ownRun($dir, ['mode' => 'install'])['result'] ?? [];
    $expected = $newFiles + [STORE . '*/eigene/assets/logo.png' => 'logo', STORE . '*/eigene/core/Weg.php.gesichert' => 'entfällt'];
    foreach (['index.php', 'core/Version.php', 'admin/a.php', 'assets/app.css', 'plugins/cms-importer/cms-importer.php', 'themes/cms-default/style.css'] as $path) {
        $expected[STORE . '*/geaendert/' . $path . (str_ends_with($path, '.php') ? '.gesichert' : '')] = $old[$path];
    }
    ksort($expected);
    T::same($expected, ownRead($dir . '/site/CMS'), 'alles, was nicht gleich im neuen Stand liegt, ist gesichert');
    T::check(str_contains((string) ($result['message'] ?? ''), 'keine Dateiliste'), 'Meldung nennt den Grund', (string) ($result['message'] ?? ''));
});

T::run('Früher ausgelieferte Einträge: entfernt nur mit Beleg', static function () use ($old, $new): void {
    $dir = ownTemp();
    $cms = $dir . '/site/CMS';
    ownWrite($cms, ownList($old, '4.2.0') + ['update.json' => '{"slug":"365cms-core","type":"core","version":"4.3.0"}', 'vendor/autoload.php' => 'nicht der alte Ordner']);
    T::same(['vendor'], UpdateService::findOwnRootEntries($cms), 'update.json des Cores ist nicht eigen, unbekanntes vendor/ schon');
    ownZip($dir . '/package.zip', $new + ['core/core-root-entries.json' => '{"entries":["index.php"],"obsolete":["vendor","update.json","data"]}']);
    ownWrite($cms, ['data/x.csv' => 'eigen']);
    ownRun($dir, ['mode' => 'install']);
    $after = ownRead($cms);
    T::same([false, true, true], [isset($after['update.json']), isset($after['vendor/autoload.php']), isset($after['data/x.csv'])], 'obsolete im Paket löscht nichts ohne Beleg');
    T::same([], array_values(array_filter(array_keys($after), static fn (string $path): bool => str_starts_with($path, STORE))), 'update.json des Cores gilt nicht als eigene Datei');

    // Der echte alte Ordner vendor/ (Pakete bis 4.3.3) liegt nicht im Repository; hier nur die Gegenprobe mit gleicher Dateizahl.
    $root = $dir . '/alt';
    $files = [];
    for ($i = 0; $i < 326; $i++) {
        $files['vendor/p' . $i . '.php'] = 'p' . $i;
    }
    ownWrite($root, $files);
    T::same(['vendor'], UpdateService::findOwnRootEntries($root), 'gleiche Dateizahl, anderer Inhalt: eigen');
});

T::run('Sichern scheitert: Der alte Stand bleibt liegen', static function () use ($old, $new): void {
    $dir = ownTemp();
    $cms = $dir . '/site/CMS';
    ownWrite($cms, ownList($old, '4.2.0') + ['assets/logo.png' => 'logo', rtrim(STORE, '/') => 'Datei statt Ordner']);
    ownZip($dir . '/package.zip', $new);
    $result = ownRun($dir, ['mode' => 'install'])['result'] ?? [];
    $left = ownLeftovers($dir . '/site');
    T::check(!empty($result['success']) && count($left) === 1, 'Update steht, Rollback-Verzeichnis bleibt', (string) ($result['message'] ?? ''));
    T::same('logo', @file_get_contents($dir . '/site/' . ($left[0] ?? '') . '/root/assets/logo.png'), 'eigene Datei darin erhalten');
    T::check($left !== [] && str_contains((string) ($result['message'] ?? ''), $left[0]), 'Meldung nennt das Verzeichnis', (string) ($result['message'] ?? ''));
    T::check(!is_file($cms . '/cache/.update-swap.json'), 'kein offenes Tauschjournal');
});

T::run('Plugin-Update: Eigenes im Plugin-Ordner wird gesichert', static function () use ($old): void {
    $dir = ownTemp();
    $cms = $dir . '/site/CMS';
    ownWrite($cms, ownList($old, '4.2.0') + ['plugins/cms-importer/daten/h.json' => 'h']);
    ownZip($dir . '/package.zip', ['cms-importer.php' => 'importer neu'], 'cms-importer/');
    $result = ownRun($dir, ['mode' => 'plugin', 'slug' => 'cms-importer'])['result'] ?? [];
    $after = ownRead($cms);
    T::check(!empty($result['success']), 'Update erfolgreich', (string) ($result['message'] ?? ''));
    T::same(['importer neu', 'h'], [$after['plugins/cms-importer/cms-importer.php'] ?? null, $after[STORE . '*/eigene/plugins/cms-importer/daten/h.json'] ?? null], 'neue Fassung aktiv, eigene Datei gesichert');
    T::same(1, count(array_filter(array_keys($after), static fn (string $path): bool => str_starts_with($path, STORE))), 'unveränderte Plugin-Datei laut Liste nicht gesichert');
    T::same([], ownLeftovers($cms . '/plugins'), 'kein Rollback-Verzeichnis übrig');
});

T::run('Abbruch beim Sichern: update-recover.php --forward verliert nichts', static function () use ($old, $new, $newFiles): void {
    if (PHP_OS_FAMILY !== 'Linux' || trim((string) shell_exec('command -v strace 2>/dev/null')) === '') {
        T::info('übersprungen: braucht Linux und strace');

        return;
    }
    $own = ['assets/eins.txt' => '1', 'assets/zwei.txt' => '2', 'themes/cms-default/drei.txt' => '3'];
    $recover = (string) file_get_contents(ABSPATH . 'update-recover.php');
    for ($n = 12, $hit = false; $n <= 40 && !$hit; $n++) {
        $dir = ownTemp();
        $cms = $dir . '/site/CMS';
        ownWrite($cms, ownList($old + ['update-recover.php' => $recover], '4.2.0') + $own);
        ownZip($dir . '/package.zip', $new + ['update-recover.php' => $recover]);
        ownRun($dir, ['mode' => 'install'], $n);
        $saved = count(glob($cms . '/' . STORE . '*/eigene/*/*.txt') ?: []);
        $hit = $saved === 1 && is_file($cms . '/cache/.update-swap.json');
    }
    if (!T::check($hit, 'Abbruch nach der ersten gesicherten Datei erreicht')) {
        return;
    }
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cms . '/update-recover.php') . ' --rollback --allow-root 2>&1', $refused, $exit);
    T::check($exit !== 0, 'Rückfall nach fertigem Tausch abgelehnt', implode(' ', $refused));
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cms . '/update-recover.php') . ' --forward --allow-root 2>&1', $output, $exit);
    T::same(0, $exit, 'Wiederherstellung erfolgreich');
    T::check(str_contains(implode(' ', $output), 'eigene Dateien aus ersetzten Ordnern liegen jetzt in'), 'Ausgabe nennt die Ablage', implode(' ', $output));
    $expected = $newFiles + ['update-recover.php' => $recover];
    foreach ($own as $path => $content) {
        $expected[STORE . '*/eigene/' . $path] = $content;
    }
    ksort($expected);
    T::same($expected, ownRead($cms), 'neuer Stand vollständig, alle eigenen Dateien gesichert');
    T::same([], ownLeftovers($dir . '/site'), 'Arbeitsordner entfernt');
});

T::run('Abbruch mitten im Tausch und beim Löschen: --forward verliert keine Einstiegsdatei und sichert nichts doppelt', static function () use ($old, $new): void {
    if (PHP_OS_FAMILY !== 'Linux' || trim((string) shell_exec('command -v strace 2>/dev/null')) === '') {
        T::info('übersprungen: braucht Linux und strace');

        return;
    }
    $recover = (string) file_get_contents(ABSPATH . 'update-recover.php');
    // Zweites rename() = erster Eintrag nach dem Tauschjournal; index.php ist dann noch nicht ins Rollback kopiert.
    $dir = ownTemp();
    $cms = $dir . '/site/CMS';
    ownWrite($cms, ['index.php' => 'index angepasst'] + ownList($old + ['update-recover.php' => $recover], '4.2.0'));
    ownZip($dir . '/package.zip', $new + ['update-recover.php' => $recover]);
    ownRun($dir, ['mode' => 'install'], 2);
    T::check(is_file($cms . '/cache/.update-swap.json') && file_get_contents($cms . '/index.php') === 'index angepasst', 'Abbruch vor dem Tausch der Einstiegsdateien');
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cms . '/update-recover.php') . ' --forward --allow-root 2>&1', $output, $exit);
    $after = ownRead($cms);
    T::same([0, 'index neu', 'index angepasst'], [$exit, $after['index.php'] ?? null, $after[STORE . '*/geaendert/index.php.gesichert'] ?? null], 'angepasste index.php gesichert, neue aktiv');

    // Abbruch beim Löschen des alten Stands: Die Dateiliste ist dann womöglich schon weg.
    $dir = ownTemp();
    $cms = $dir . '/site/CMS';
    ownWrite($cms, ownList($old + ['update-recover.php' => $recover], '4.2.0') + ['assets/eins.txt' => '1']);
    ownZip($dir . '/package.zip', $new + ['update-recover.php' => $recover]);
    $job = ['mode' => 'install', 'root' => $cms, 'logs' => $dir . '/logs', 'package' => $dir . '/package.zip', 'paths' => true];
    shell_exec('strace -f -qq -o /dev/null -e trace=unlink,unlinkat -e inject=unlink,unlinkat:signal=KILL:when=3 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(OWN_WORKER) . ' --worker ' . escapeshellarg(base64_encode((string) json_encode($job))) . ' 2>/dev/null');
    @unlink((glob($dir . '/site/365cms_upd_backup_*/*/core/checksums.sha256') ?: [''])[0]);
    T::check(is_file($cms . '/cache/.update-swap.json') && count(OwnFileKeeper::folders($cms)) === 1, 'Abbruch beim Löschen erreicht, Sicherung fertig');
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cms . '/update-recover.php') . ' --forward --allow-root 2>&1', $output, $exit);
    T::same([0, 1, []], [$exit, count(OwnFileKeeper::folders($cms)), ownLeftovers($dir . '/site')], 'keine zweite Ablage mit altem Core, Arbeitsordner entfernt');
});

T::run('Ablage: gültige Sperrdatei bleibt unberührt, Verknüpfung behält ihr Ziel, Pipe hält nicht an', static function (): void {
    $dir = ownTemp();
    $cms = $dir . '/site/CMS';
    ownWrite($dir, ['aussen/geheim.txt' => 'aussen']);
    ownWrite($cms, ['alt/a.txt' => 'a', '.htaccess' => 'regel', 'alt/.htaccess' => 'andere Regel']);
    OwnFileKeeper::store($cms, $cms . '/alt', ['own' => ['a.txt'], 'changed' => []]);
    $guard = $cms . '/' . STORE . '.htaccess';
    touch($guard, 1000000);
    $links = @symlink($dir . '/aussen', $cms . '/alt/link');
    if (function_exists('posix_mkfifo')) {
        posix_mkfifo($cms . '/alt/rohr', 0600);
    }
    $found = OwnFileKeeper::collect($cms . '/alt', $cms, []);
    T::same(['.htaccess'], $found['changed'], '.htaccess ohne .htaccess.bak-* wird gesichert');
    $folder = OwnFileKeeper::store($cms, $cms . '/alt', $found);
    clearstatcache();
    T::same(1000000, filemtime($guard), 'Sperrdatei nicht neu geschrieben');
    T::check(!$links || (readlink($cms . '/' . $folder['path'] . '/eigene/link') === $dir . '/aussen' && is_file($dir . '/aussen/geheim.txt')), 'Ziel der Verknüpfung unangetastet');
    ownWrite($cms, ['alt/.htaccess' => 'andere Regel', '.htaccess.bak-4.5.1' => 'andere Regel']);
    T::same([], OwnFileKeeper::collect($cms . '/alt', $cms, [])['changed'], 'mit .htaccess.bak-* nicht doppelt');
});

T::run('Update-Seite zeigt eigene Einträge und Sicherungen', static function () use ($old): void {
    $dir = ownTemp();
    $cms = $dir . '/site/CMS';
    ownWrite($cms, $old + ['DOC/a.txt' => 'x', '<b>.txt' => 'x', '.htaccess.bak-4.5.0' => 'x', 'uploads/a.jpg' => 'x', 'quelle/alt.css' => 'x',
        'sitemap.xml' => 'x', 'posts-2.xml' => 'x', 'fr-pages.xml' => 'x', '.sitemap.lock' => '', 'preise.xml' => 'x']);
    T::same(['<b>.txt', 'DOC', 'preise.xml', 'quelle'], UpdateService::findOwnRootEntries($cms), 'nur eigene Einträge, ohne Laufzeitordner, .htaccess-Sicherung und die Sitemaps des CMS');

    OwnFileKeeper::store($cms, $cms . '/quelle', ['own' => ['alt.css'], 'changed' => []], 'assets/', ['label' => '365CMS-4.5.1', 'list' => true]);
    $folder = OwnFileKeeper::folders($cms)[0];
    $manifest = $cms . '/' . $folder['path'] . '/' . OwnFileKeeper::MANIFEST;
    file_put_contents($manifest, (string) json_encode(['created_at' => time() - 91 * 86400] + (array) json_decode((string) file_get_contents($manifest), true)));

    $view = (string) file_get_contents(ABSPATH . 'admin/views/system/updates.php');
    $part = explode('<!-- Plugin-Updates -->', explode('<!-- Eigene Dateien (4.5.1) -->', $view)[1] ?? '')[0];
    file_put_contents($dir . '/teil.php', $part);
    $data = ['own_entries' => UpdateService::findOwnRootEntries($cms), 'own_folders' => OwnFileKeeper::folders($cms)];
    ob_start();
    include $dir . '/teil.php';
    $html = (string) ob_get_clean();
    T::check(str_contains($html, '>DOC</code>') && str_contains($html, '&lt;b&gt;.txt') && !str_contains($html, '<b>'), 'Einträge genannt und maskiert', $html);
    T::check(str_contains($html, $folder['path']) && str_contains($html, 'assets/alt.css'), 'Sicherung mit Ordner und Datei');
    T::check(str_contains($html, 'Älter als 90 Tage'), 'Hinweis zum Aufräumen nach 90 Tagen');
    $module = (string) file_get_contents(ABSPATH . 'admin/modules/system/UpdatesModule.php');
    T::check(str_contains($module, "'own_entries' => UpdateService::findOwnRootEntries()") && str_contains($module, "'own_folders' => OwnFileKeeper::folders("), 'Modul liefert beide Listen');
});

T::finish();
