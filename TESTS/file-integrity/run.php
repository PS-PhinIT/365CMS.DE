<?php
/**
 * Dateiprüfung gegen die Prüfsummen des Release (4.4.3, V50-54).
 *
 * Teil 1 an einem erzeugten Verzeichnis ohne Datenbank, Teil 2 mit `CMS_TEST_DB_*`: speichern, übernehmen, Alarm, Adminseite, Konsole.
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

use CMS\Services\Security\FileIntegrityService;

$work = sys_get_temp_dir() . '/cms-file-integrity-' . getmypid();
register_shutdown_function(static function () use ($work): void {
    foreach (is_dir($work) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) : [] as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    @rmdir($work);
});

/** Kleine Installation mit Liste, wie build-release.php sie schreibt. */
function integritySite(string $root, string $version = '9.8.7'): void
{
    $files = [
        'index.php' => 'index', '.htaccess' => 'regeln', 'install.php' => 'installer', 'install/a.php' => 'a', 'LICENSE' => 'MIT',
        'core/Version.php' => 'version', 'core/A.php' => 'A', 'admin/index.php' => 'admin', 'assets/x.js' => 'x', 'assets/lib/ä b.js' => 'umlaut',
        'plugins/cms-importer/update.json' => '{"version":"1.0.0"}', 'plugins/cms-importer/cms-importer.php' => 'plugin',
        'themes/cms-default/update.json' => '{"version":"2.0.0"}', 'themes/cms-default/index.php' => 'theme',
    ];
    $list = '';
    foreach ($files as $path => $content) {
        @mkdir(dirname($root . '/' . $path), 0755, true);
        file_put_contents($root . '/' . $path, $content);
        $list .= hash('sha256', $content) . '  ' . $path . "\n";
    }
    file_put_contents($root . '/core/checksums.sha256', $list . "# plugins/cms-importer 1.0.0\n# themes/cms-default 2.0.0\n" . '# 365CMS ' . $version . "\n");
    @mkdir($root . '/uploads/2026', 0755, true);
    file_put_contents($root . '/uploads/2026/bild.png', 'png');
    file_put_contents($root . '/uploads/.htaccess', 'deny');
    file_put_contents($root . '/config.php', 'config');
}

T::run('Unveränderte Installation', static function () use ($work): void {
    integritySite($work . '/a');
    $service = new FileIntegrityService($work . '/a', $work . '/a/uploads', '9.8.7');
    $result = $service->scan();
    T::same(['ok', 14, 0], [$result['state'], $result['files'], array_sum($result['counts'])], 'alle Dateien geprüft, nichts auffällig', T::export($result));
    unlink($work . '/a/install.php');
    unlink($work . '/a/install/a.php');
    T::same('ok', $service->scan()['state'], 'entfernter Installer zählt nicht');
    T::same('version', (new FileIntegrityService($work . '/a', null, '9.8.8'))->scan()['state'], 'Liste einer anderen Version');
    T::same('no_list', (new FileIntegrityService($work . '/leer', null, '9.8.7'))->scan()['state'], 'ohne Liste');
});

T::run('Abweichungen', static function () use ($work): void {
    $root = $work . '/b';
    integritySite($root);
    file_put_contents($root . '/core/A.php', 'A geändert');
    unlink($root . '/admin/index.php');
    file_put_contents($root . '/core/shell.php', 'x');
    file_put_contents($root . '/wp-login.php', 'x');
    file_put_contents($root . '/assets/lib/.htaccess', 'x');
    file_put_contents($root . '/assets/lib/notiz.txt', 'x');
    file_put_contents($root . '/uploads/2026/bild.PHP', 'x');
    file_put_contents($root . '/uploads/2026/a.phtml', 'x');
    $service = new FileIntegrityService($root, $root . '/uploads', '9.8.7');
    $result = $service->scan();
    T::same('changed', $result['state'], 'Abweichungen');
    T::same(['core/A.php'], $result['items']['changed'], 'geändert');
    T::same(['admin/index.php'], $result['items']['missing'], 'fehlt');
    T::same(['assets/lib/.htaccess', 'core/shell.php', 'wp-login.php'], $result['items']['unexpected'], 'fremde ausführbare Dateien; Textdatei und config.php nicht');
    T::same(['uploads/2026/a.phtml', 'uploads/2026/bild.PHP'], $result['items']['uploads'], 'Upload-Ordner');
    $accepted = ['core/A.php' => hash('sha256', 'A geändert'), 'admin/index.php' => '-', 'core/shell.php' => hash('sha256', 'x'), 'uploads/2026/a.phtml' => hash('sha256', 'x')];
    $rest = $service->scan($accepted);
    T::same([0, 0, 2, 1], array_values($rest['counts']), 'übernommene Änderungen zählen nicht');
    file_put_contents($root . '/core/A.php', 'noch einmal');
    T::same(['core/A.php'], $service->scan($accepted)['items']['changed'], 'bis sich die Datei erneut ändert');
});

T::run('Mitgelieferte Plugins und Themes in anderer Fassung', static function () use ($work): void {
    $root = $work . '/c';
    integritySite($root);
    file_put_contents($root . '/themes/cms-default/index.php', 'angepasst');
    $service = new FileIntegrityService($root, $root . '/uploads', '9.8.7');
    T::same(['themes/cms-default/index.php'], $service->scan()['items']['changed'], 'gleiche Fassung: Änderung gemeldet');
    file_put_contents($root . '/themes/cms-default/update.json', '{"version":"2.1.0"}');
    unlink($root . '/plugins/cms-importer/update.json');
    unlink($root . '/plugins/cms-importer/cms-importer.php');
    rmdir($root . '/plugins/cms-importer');
    $result = $service->scan();
    T::same(['ok', ['plugins/cms-importer', 'themes/cms-default']], [$result['state'], $result['separate']], 'andere Fassung oder gelöscht: nicht verglichen');
});

T::run('Getarnte Änderungen', static function () use ($work): void {
    $root = $work . '/e';
    integritySite($root);
    $service = new FileIntegrityService($root, $root . '/uploads', '9.8.7');
    file_put_contents($root . '/plugins/cms-importer/update.json', '{"version":"1.0.0"} ');
    file_put_contents($root . '/plugins/cms-importer/cms-importer.php', 'Hintertür');
    T::same([['plugins/cms-importer/update.json', 'plugins/cms-importer/cms-importer.php'], []], [$service->scan()['items']['changed'], $service->scan()['separate']], 'geänderte Versionsdatei blendet das Plugin nicht aus');
    file_put_contents($root . '/plugins/cms-importer/update.json', '{"version":"egal"}');
    T::same([], $service->scan()['separate'], 'ungültige Version ebenso wenig');

    $root = $work . '/f';
    integritySite($root);
    $service = new FileIntegrityService($root, $root . '/uploads', '9.8.7');
    file_put_contents($root . '/.user.ini', 'auto_prepend_file=uploads/x.jpg');
    file_put_contents($root . '/uploads/2026/.htaccess', "Options -Indexes\nAddHandler application/x-httpd-php .jpg\n");
    symlink(sys_get_temp_dir(), $root . '/core/x');
    symlink(sys_get_temp_dir(), $root . '/uploads/y');
    $result = $service->scan();
    T::same([['.user.ini', 'core/x'], ['uploads/2026/.htaccess', 'uploads/y']], [$result['items']['unexpected'], $result['items']['uploads']], '.user.ini, .htaccess mit Handler und Verknüpfungen auf Ordner');
    T::same([0, 1], array_slice(array_values($service->scan(['.user.ini' => hash('sha256', 'auto_prepend_file=uploads/x.jpg'), 'core/x' => 'link:' . sys_get_temp_dir(), 'uploads/y' => 'link:/anderswo', 'uploads/2026/.htaccess' => hash_file('sha256', $root . '/uploads/2026/.htaccess')])['counts']), 2), 'übernommen; anderes Ziel der Verknüpfung zählt neu');
    unlink($root . '/core/x');
    unlink($root . '/uploads/y');
    file_put_contents($root . '/uploads/2026/.htaccess', (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/uploads/.htaccess') . "\nOptions -Indexes -MultiViews -ExecCGI\nphp_flag engine off\nSetHandler none\n");
    T::same([], $service->scan()['items']['uploads'], 'Schutzregeln des CMS sind unauffällig');
    foreach (['Options +ExecCGI', 'options ExecCGI', 'SetHandler application/x-httpd-php', 'AddType application/x-httpd-php .png', 'php_value auto_prepend_file x.jpg'] as $line) {
        file_put_contents($root . '/uploads/2026/.htaccess', $line . "\n");
        T::same(['uploads/2026/.htaccess'], $service->scan()['items']['uploads'], $line);
    }
});

T::run('Prüfsummenliste gegen den veröffentlichten Wert', static function () use ($work): void {
    $service = new FileIntegrityService($work . '/a', null, '9.8.7');
    $url = '';
    $answer = static function (int $status, string $body) use (&$url): Closure {
        return static function (string $asked) use (&$url, $status, $body): array {
            $url = $asked;

            return ['success' => $status === 200, 'status' => $status, 'body' => $body];
        };
    };
    $hash = hash_file('sha256', $work . '/a/core/checksums.sha256');
    T::same('match', $service->verifyList($answer(200, $hash . "\n")), 'gleich');
    T::check(str_starts_with($url, 'https://') && str_ends_with($url, '/core/365cms/checksums/9.8.7.txt'), 'Adresse', $url);
    T::same('mismatch', $service->verifyList($answer(200, str_repeat('0', 64))), 'verändert');
    T::same(['unavailable', 'unavailable'], [$service->verifyList($answer(404, '')), $service->verifyList($answer(200, '<html>'))], 'nicht abrufbar oder keine Prüfsumme');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('integrity');
$pdo = $site->pdo();

T::run('Speichern, übernehmen, Alarm', static function () use ($site, $pdo, $work): void {
    $root = $work . '/d';
    integritySite($root);
    file_put_contents($root . '/core/shell.php', 'x');
    $code = static fn (string $php): mixed => json_decode($site->runPhp('$s = new CMS\Services\Security\FileIntegrityService(' . var_export($root, true) . ', ' . var_export($root . '/uploads', true) . ", '9.8.7');\n" . $php), true);
    $run = 'echo json_encode($s->run()["state"]);';
    $alert = static fn (): array => $pdo->query("SELECT severity, resolved_at IS NULL AS open FROM cms_alert_state WHERE alert_key = 'security.files_changed'")->fetch(PDO::FETCH_NUM) ?: [];
    T::same('changed', $code($run), 'Abweichung');
    T::same(['critical', 1], $alert(), 'Alarm offen, fremde Datei kritisch');
    T::same([0, 1], $code('echo json_encode([$s->accept(["index.php", "../x"]), $s->accept(["core/shell.php"])]);'), 'nur gemeldete Dateien lassen sich übernehmen');
    T::same(['critical', 0], $alert(), 'Alarm entwarnt');
    T::same('ok', $code('echo json_encode($s->lastResult()["state"]);'), 'Ergebnis neu gespeichert');
    T::same(['changed', []], $code('$s->resetAccepted(); echo json_encode([$s->lastResult()["state"], $s->accepted()]);'), 'zurückgesetzt');

    unlink($root . '/core/shell.php');
    $fetch = 'static fn (string $url): array => ["success" => true, "status" => 200, "body" => str_repeat("0", 64)]';
    T::same(['list_mismatch', 'mismatch'], $code('$r = $s->run(true, ' . $fetch . '); echo json_encode([$r["state"], $r["list"]]);'), 'gefälschte Liste');
    T::same(['critical', 1], $alert(), 'Alarm offen');
    T::same('list_mismatch', $code($run), 'der tägliche Lauf ohne Netz entwarnt nicht');
    T::same(['critical', 1], $alert(), 'Alarm bleibt offen');
    file_put_contents($root . '/core/checksums.sha256', "\n", FILE_APPEND);
    T::same('ok', $code($run), 'neue Liste: wieder normal');
});

T::run('Adminseite und Konsole ohne Liste (Git-Checkout)', static function () use ($site, $pdo): void {
    $pdo->exec("DELETE FROM cms_settings WHERE option_name LIKE 'file_integrity%'");
    $site->request('/');
    $admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $page = $site->request('/admin/security-audit', $admin);
    T::check($page['status'] === 200 && str_contains($page['body'], 'Noch nicht geprüft'), 'Karte im Sicherheits-Audit');
    $form = ['csrf_token' => LiveSite::csrfToken($page['body'], 'file-integrity'), 'action' => 'verify_files'];
    T::same(302, $site->request('/admin/security-audit', $admin, $form)['status'], 'geprüft');
    T::check(str_contains($site->request('/admin/security-audit', $admin)['body'], 'hat keine Prüfsummenliste'), 'Hinweis statt Fehler');
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($site->dir . '/cli.php') . ' files:verify --json --allow-root 2>/dev/null', $out, $exit);
    T::same([0, 'no_list'], [$exit, json_decode(implode("\n", $out), true)['data']['state'] ?? null], 'files:verify');
    // Meldungen eines gespeicherten Ergebnisses werden maskiert.
    $pdo->prepare("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('file_integrity_result', ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)")
        ->execute([json_encode(['state' => 'changed', 'version' => '9.8.7', 'files' => 3, 'counts' => ['unexpected' => 1], 'items' => ['unexpected' => ['core/"><b>x.php']], 'separate' => [], 'truncated' => false, 'checked_at' => time()])]);
    $body = $site->request('/admin/security-audit', $admin)['body'];
    T::check(str_contains($body, 'core/&quot;&gt;&lt;b&gt;x.php') && !str_contains($body, '"><b>x.php'), 'Dateinamen maskiert');
});

T::finish();
