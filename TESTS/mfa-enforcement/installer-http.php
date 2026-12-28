<?php
/**
 * Audit 4.3.6 UPD-02 über HTTP: install.php einer bestehenden Installation, echte Anfragen an den eingebauten PHP-Server.
 *
 * Legt eine Testinstallation an (Installer wie `install.php`, Schritt 5), meldet den Admin über `/cms-login` an und prüft:
 * ohne Anmeldung gesperrt, MFA-Zwang leitet zur Einrichtung um (auch `?step=update`), Schritte 2 bis 5 verlangen das
 * Passwort (auch `step` im POST-Körper, ohne Bestätigung keine Verarbeitung), falsches Passwort, richtiges Passwort öffnet
 * Schritt 2 für dieses Konto, andere Sitzung muss erneut bestätigen.
 *
 * Aufruf (über TESTS/mfa-enforcement/run.php): php TESTS/mfa-enforcement/installer-http.php [-v]
 * Ohne Datenbank (CMS_TEST_DB_HOST/CMS_TEST_DB_USER) oder curl: Hinweis, Exit 0.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';

T::$verbose = in_array('-v', $argv ?? [], true);

const INSTALLER_HTTP_ADMIN_PASSWORD = 'Admin-Inst-2026!x';

if (($argv[1] ?? '') === '--install') {
    installerHttpInstall((string) $argv[2], (string) $argv[3]);
    exit(0);
}
if (($argv[1] ?? '') === '--mfa-roles') {
    installerHttpChild((string) $argv[2]);
    \CMS\Services\SettingsService::getInstance()->set('mfa_policy', 'enforced_roles', (string) $argv[3]);
    exit(0);
}
if (($argv[1] ?? '') === '--count-users') {
    installerHttpChild((string) $argv[2]);
    echo (int) \CMS\Database::instance()->get_var('SELECT COUNT(*) FROM ' . \CMS\Database::instance()->getPrefix() . 'users');
    exit(0);
}

if ((string) getenv('CMS_TEST_DB_HOST') === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl')) {
    T::info('übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)');
    T::finish();
}

$dbName = TestDatabasePrefix::resolve('mfainst_') . 'inst' . getmypid();
$siteDir = sys_get_temp_dir() . '/cms-installer-http-' . getmypid();
$server = null;
register_shutdown_function(static function () use (&$server, $dbName, $siteDir): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    try {
        installerHttpAdminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (\Throwable) {
    }
    installerHttpRemoveTree($siteDir);
});

installerHttpBuildSite($siteDir);
installerHttpAdminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
installerHttpAdminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --install ' . escapeshellarg($siteDir) . ' ' . escapeshellarg($dbName), $code);
if ($code !== 0) {
    T::check(false, 'Testinstallation angelegt (Installer)');
    T::finish();
}

$port = installerHttpFreePort();
$base = 'http://127.0.0.1:' . $port;
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $siteDir, $siteDir . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $siteDir . '/logs/server.log', 'a'], 2 => ['file', $siteDir . '/logs/server.log', 'a']], $pipes, $siteDir, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '2']));
for ($i = 0; $i < 100; $i++) {
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if ($socket !== false) {
        fclose($socket);
        break;
    }
    usleep(50000);
}

$child = static function (string ...$args) use ($siteDir): string {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $output, $code);

    return $code === 0 ? implode("\n", $output) : 'Fehler ' . $code . ': ' . implode("\n", $output);
};
$isReauth = static fn (array $r): bool => str_contains($r['body'], '<title>Neuinstallation bestätigen</title>') && str_contains($r['body'], 'name="reauth_password"');
$csrf = static fn (array $r): string => preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $m) === 1 ? $m[1] : '';
$isDatabaseStep = static fn (array $r): bool => $r['status'] === 200 && str_contains($r['body'], 'name="db_host"') && !str_contains($r['body'], 'name="reauth_password"');

T::run('Audit 4.3.6 UPD-02 (HTTP): ohne Anmeldung gesperrt, mit MFA-Zwang Umleitung zur Einrichtung', static function () use ($base, $siteDir, $child): void {
    $anon = installerHttpJar();
    $r = installerHttpRequest($base, '/install.php', $anon);
    T::check($r['status'] === 403 && !str_contains($r['body'], 'name="reauth_password"'), 'ohne Anmeldung: 403, keine Passwortabfrage', $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 200));
    $r = installerHttpRequest($base, '/install.php?step=2', $anon);
    T::check($r['status'] === 403 && !str_contains($r['body'], 'name="db_host"'), 'ohne Anmeldung: Schritt 2 gesperrt', (string) $r['status']);

    $jar = installerHttpJar();
    T::check(installerHttpLogin($base, $jar), 'Admin angemeldet');
    T::same('', $child('--mfa-roles', $siteDir, '["admin"]'), 'MFA-Zwang für Admins eingeschaltet');
    foreach (['/install.php', '/install.php?step=update', '/install.php?step=2'] as $path) {
        $r = installerHttpRequest($base, $path, $jar);
        T::check(in_array($r['status'], [302, 303], true) && str_contains($r['location'], '/mfa-setup'), $path . ': Admin ohne zweiten Faktor wird zur Einrichtung umgeleitet (bis 4.3.5 Zugriff)', $r['status'] . ' ' . $r['location']);
    }
    T::same('', $child('--mfa-roles', $siteDir, '[]'), 'MFA-Zwang wieder aus');
    $r = installerHttpRequest($base, '/install.php?step=update', $jar);
    T::check($r['status'] === 200 && !str_contains($r['body'], 'name="reauth_password"'), 'ohne MFA-Zwang: Update-Schritt ohne Passwortabfrage', (string) $r['status']);
});

T::run('Audit 4.3.6 UPD-02 (HTTP): Neuinstallation (Schritte 2 bis 5) nur nach Passwortbestätigung', static function () use ($base, $siteDir, $child, $isReauth, $csrf, $isDatabaseStep): void {
    $jar = installerHttpJar();
    T::check(installerHttpLogin($base, $jar), 'Admin angemeldet');
    $users = $child('--count-users', $siteDir);
    T::check(ctype_digit($users) && (int) $users >= 1, 'Konten vorhanden', $users);

    $r = installerHttpRequest($base, '/install.php', $jar);
    T::check($r['status'] === 200 && !$isReauth($r), 'Schritt 1 (Begrüßung): ohne Passwortabfrage', (string) $r['status']);
    foreach (['2', '3', '4', '5'] as $step) {
        $r = installerHttpRequest($base, '/install.php?step=' . $step, $jar);
        T::check($r['status'] === 403 && $isReauth($r) && !str_contains($r['body'], 'name="db_host"'), 'GET Schritt ' . $step . ': 403 mit Passwortabfrage (bis 4.3.5 Formular der Neuinstallation)', (string) $r['status']);
    }
    $token = $csrf($r);
    T::check($token !== '', 'Formular-Token im Passwortformular');

    // Schritt 5 (Admin anlegen, Datenbank leeren) direkt per POST-Körper, ohne Bestätigung: nichts wird verarbeitet.
    $r = installerHttpRequest($base, '/install.php', $jar, ['csrf_token' => $token, 'step' => '5', 'admin_username' => 'neu', 'admin_email' => 'neu@example.test', 'admin_password' => 'Neu-Passwort-2026!', 'admin_password_confirm' => 'Neu-Passwort-2026!', 'clear_database' => '1']);
    T::check($r['status'] === 403 && $isReauth($r), 'POST step=5 im Körper ohne Bestätigung: 403 mit Passwortabfrage', (string) $r['status']);
    T::same($users, $child('--count-users', $siteDir), 'POST step=5: Konten unverändert');

    $r = installerHttpRequest($base, '/install.php?step=2', $jar, ['csrf_token' => $csrf($r), 'step' => '2', 'installer_reauth' => '1', 'reauth_password' => 'falsch']);
    T::check($r['status'] === 403 && $isReauth($r) && str_contains($r['body'], 'error-box'), 'falsches Passwort: 403, Fehlermeldung, weiter gesperrt', (string) $r['status']);
    $r = installerHttpRequest($base, '/install.php?step=2', $jar);
    T::check($isReauth($r), 'nach falschem Passwort: Schritt 2 weiter gesperrt');

    $r = installerHttpRequest($base, '/install.php?step=2', $jar, ['csrf_token' => 'ungültig', 'step' => '2', 'installer_reauth' => '1', 'reauth_password' => INSTALLER_HTTP_ADMIN_PASSWORD]);
    T::check($r['status'] === 403 && $isReauth($r), 'richtiges Passwort mit falschem Formular-Token: keine Bestätigung', (string) $r['status']);

    $form = installerHttpRequest($base, '/install.php?step=2', $jar);
    $r = installerHttpRequest($base, '/install.php?step=2', $jar, ['csrf_token' => $csrf($form), 'step' => '2', 'installer_reauth' => '1', 'reauth_password' => INSTALLER_HTTP_ADMIN_PASSWORD]);
    T::check(in_array($r['status'], [302, 303], true) && str_contains($r['location'], 'step=2'), 'richtiges Passwort: Weiterleitung zu Schritt 2', $r['status'] . ' ' . $r['location']);
    $r = installerHttpRequest($base, '/install.php?step=2', $jar);
    T::check($isDatabaseStep($r), 'nach Bestätigung: Schritt 2 (Datenbank) erreichbar', $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 200));

    // Eine zweite Sitzung desselben Admins muss selbst bestätigen.
    $other = installerHttpJar();
    T::check(installerHttpLogin($base, $other), 'zweite Sitzung angemeldet');
    $r = installerHttpRequest($base, '/install.php?step=2', $other);
    T::check($r['status'] === 403 && $isReauth($r), 'zweite Sitzung: Schritt 2 verlangt das Passwort', (string) $r['status']);
    T::same($users, $child('--count-users', $siteDir), 'Konten am Ende unverändert');
});

T::run('Audit 4.3.6 UPD-02 (HTTP): Serverprotokoll ohne PHP-Fehler', static function () use ($siteDir): void {
    $log = (string) @file_get_contents($siteDir . '/logs/server.log');
    T::check(preg_match('/PHP (Fatal error|Warning|Parse error)/', $log) !== 1, 'keine Fatal/Warning im Serverprotokoll', substr($log, -2000));
});

T::finish();

// ── Hilfen ───────────────────────────────────────────────────────────────────────────────────────────────────────

function installerHttpAdminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/** Testinstallation: Code als symbolische Verknüpfung, Einstiegsdateien als Kopie (ihr __DIR__ ist die Testinstallation). */
function installerHttpBuildSite(string $siteDir): void
{
    $source = dirname(__DIR__, 2) . '/CMS';
    installerHttpRemoveTree($siteDir);
    mkdir($siteDir, 0755, true);
    $copies = ['index.php', 'config.php', 'install.php'];
    foreach (scandir($source) ?: [] as $entry) {
        if (in_array($entry, ['.', '..', 'cache', 'logs', 'uploads', 'config', 'backups', 'private', 'install.lock', ...$copies], true)) {
            continue;
        }
        symlink($source . '/' . $entry, $siteDir . '/' . $entry);
    }
    foreach ($copies as $file) {
        copy($source . '/' . $file, $siteDir . '/' . $file);
    }
    foreach (['cache', 'logs', 'uploads', 'config', 'backups', 'private'] as $dir) {
        mkdir($siteDir . '/' . $dir, 0755, true);
    }
    $minPhp = preg_match("/MIN_PHP = '([0-9.]+)'/", (string) file_get_contents($source . '/core/Version.php'), $m) === 1 ? $m[1] : '8.4.1';
    if (version_compare(PHP_VERSION, $minPhp, '<')) {
        $signature = PHP_VERSION . '|' . $minPhp;
        foreach (['mailer', 'mime', 'translation', 'yaml', 'clock', 'egulias-email-validator'] as $package) {
            $manifest = $siteDir . '/assets/' . $package . '/composer.json';
            $signature .= '|' . (is_file($manifest) ? (string) filemtime($manifest) : '-');
        }
        file_put_contents($siteDir . '/cache/platform_ok_' . hash('crc32b', $signature) . '.flag', '');
    }
    // Router: /install.php an den Installer, alles andere an index.php (wie die mitgelieferte .htaccess).
    file_put_contents($siteDir . '/router.php', <<<'PHP'
        <?php
        declare(strict_types=1);
        $site = __DIR__;
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $file = realpath($site . $path);
        if ($file !== false && is_file($file) && !str_ends_with($file, '.php')) {
            return false;
        }
        if (version_compare(PHP_VERSION, '8.4.1', '<')) {
            define('CMS_MIN_PHP_VERSION', PHP_VERSION);
        }
        chdir($site);
        $entry = $path === '/install.php' ? 'install.php' : 'index.php';
        $_SERVER['SCRIPT_NAME'] = '/' . $entry;
        $_SERVER['SCRIPT_FILENAME'] = $site . '/' . $entry;
        require $site . '/' . $entry;
        PHP);
}

/** Installer wie `install.php` (Schritt 5), in einem eigenen Prozess, weil er Konstanten setzt. */
function installerHttpInstall(string $siteDir, string $dbName): void
{
    define('ABSPATH', $siteDir . '/');
    define('CMS_INSTALLER_RUNNING', true);
    require $siteDir . '/install/InstallerService.php';
    $installer = new \CMS\Install\InstallerService($siteDir);
    $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
    $site = ['site_name' => 'Installer-Test', 'site_url' => 'http://127.0.0.1', 'admin_email' => 'admin@example.test'];
    $modules = $installer->getDefaultInstallableCoreModuleStates();
    $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
    $pdo = new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $installer->createDatabaseTables($pdo, 'cms_');
    $ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', INSTALLER_HTTP_ADMIN_PASSWORD, 'cms_') === true;
    $ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $modules, 'classic');
    $installer->initializeLandingPageData($pdo, 'cms_');
    $installer->clearSchemaManagerFlagFile();
    $installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
    exit($ok ? 0 : 1);
}

/** Kindprozess mit geladener Testinstallation (Einstellungen setzen, Konten zählen). */
function installerHttpChild(string $siteDir): void
{
    define('ABSPATH', $siteDir . '/');
    if (version_compare(PHP_VERSION, '8.4.1', '<')) {
        define('CMS_MIN_PHP_VERSION', PHP_VERSION);
    }
    chdir($siteDir);
    require $siteDir . '/config.php';
    require_once $siteDir . '/core/autoload.php';
}

function installerHttpFreePort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    return (int) substr($name, strrpos($name, ':') + 1);
}

/** Cookie-Datei im Arbeitsverzeichnis der Testinstallation (wird am Ende mit ihr entfernt). */
function installerHttpJar(): string
{
    return (string) tempnam(sys_get_temp_dir() . '/cms-installer-http-' . getmypid() . '/logs', 'jar');
}

/**
 * @param array<string, string> $post
 * @return array{status: int, location: string, body: string}
 */
function installerHttpRequest(string $base, string $path, string $jar, array $post = []): array
{
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) installer-http'],
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_COOKIEJAR => $jar,
    ]);
    if ($post !== []) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $location = (string) (curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '');
    curl_close($ch);

    return ['status' => $status, 'location' => $location, 'body' => $body];
}

function installerHttpLogin(string $base, string $jar): bool
{
    $form = installerHttpRequest($base, '/cms-login', $jar);
    preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m);
    $r = installerHttpRequest($base, '/cms-login', $jar, ['csrf_token' => $m[1] ?? '', 'username' => 'admin', 'password' => INSTALLER_HTTP_ADMIN_PASSWORD]);

    return in_array($r['status'], [302, 303], true) && !str_contains($r['location'], 'cms-login');
}

function installerHttpRemoveTree(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        @unlink($dir);

        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) && !is_link($path) ? installerHttpRemoveTree($path) : @unlink($path);
    }
    @rmdir($dir);
}
