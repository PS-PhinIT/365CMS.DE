<?php
/**
 * Wegwerf-Installation mit eingebautem PHP-Server für HTTP-Tests (Audit 4.3.6, AP-436-09), nach dem Muster von
 * `core-performance` und `sponsored-content`: Code als symbolische Verknüpfungen, eigene `cache/`, `logs/`, `uploads/`, `config/`,
 * frische Datenbank über den echten Installer, Server mit dem zählenden Router aus `core-performance` (Kopfzeile `X-Perf-Id`
 * schreibt Abfragezahl und SQL-Texte nach `perf-stats/<id>.json`).
 *
 *   if (ThrowawaySite::available()) {
 *       $site = ThrowawaySite::create('st', 'Admin-Pass-2026!x');
 *       $r = $site->request('/site-table/export/1/csv');
 *   }
 *
 * Datenbank und Verzeichnis werden am Prozessende entfernt (`CMS_TEST_SITE_KEEP=1` lässt beides stehen), der Server beendet.
 * Verbindung über `CMS_TEST_DB_HOST`, `CMS_TEST_DB_USER`, `CMS_TEST_DB_PASS`; Präfix der Datenbank über `CMS_TEST_DB_PREFIX`.
 * Der Installer läuft in einem eigenen Prozess (`php ThrowawaySite.php --install <dir> <db> <passwort>`), weil er `ABSPATH`
 * auf das Testverzeichnis setzt.
 */

declare(strict_types=1);

require_once __DIR__ . '/TestDatabasePrefix.php';

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__ && ($argv[1] ?? '') === '--install') {
    ThrowawaySite::installInProcess((string) $argv[2], (string) $argv[3], (string) $argv[4]);
}

final class ThrowawaySite
{
    public string $dir;
    public string $dbName;
    public string $base = '';
    public \PDO $pdo;
    /** @var resource|null */
    private $server = null;

    public static function available(): bool
    {
        return (string) getenv('CMS_TEST_DB_HOST') !== '' && (string) getenv('CMS_TEST_DB_USER') !== ''
            && extension_loaded('pdo_mysql') && extension_loaded('curl');
    }

    public static function skipNotice(): string
    {
        return 'HTTP-Teil übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)';
    }

    /** Legt Verzeichnis, Datenbank und Installation an und startet den Server. */
    public static function create(string $tag, string $adminPassword): self
    {
        $site = new self();
        $site->dbName = TestDatabasePrefix::resolve('tws_') . $tag . getmypid() . '_' . bin2hex(random_bytes(3));
        $site->dir = sys_get_temp_dir() . '/cms-site-' . $site->dbName;
        register_shutdown_function([$site, 'destroy']);

        $site->build();
        self::adminPdo()->exec('CREATE DATABASE `' . $site->dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --install ' . escapeshellarg($site->dir) . ' '
            . escapeshellarg($site->dbName) . ' ' . escapeshellarg($adminPassword), $code);
        if ($code !== 0) {
            throw new RuntimeException('Installer der Testinstallation fehlgeschlagen (Exit ' . $code . ')');
        }
        $site->pdo = new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $site->dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $site->start();

        return $site;
    }

    public static function adminPdo(): \PDO
    {
        return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    public function destroy(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        if (getenv('CMS_TEST_SITE_KEEP') === '1') {
            echo '  Testinstallation bleibt stehen: ' . $this->dir . ' (Datenbank ' . $this->dbName . ')' . PHP_EOL;

            return;
        }
        try {
            self::adminPdo()->exec('DROP DATABASE IF EXISTS `' . $this->dbName . '`');
        } catch (\Throwable) {
        }
        self::removeTree($this->dir);
    }

    /**
     * @param array<string, string> $post
     * @param list<string> $headers
     * @return array{status: int, body: string, headers: string}
     */
    public function request(string $path, ?string $jar = null, array $post = [], array $headers = []): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => array_merge(['User-Agent: Mozilla/5.0 (X11; Linux x86_64) cms-throwaway-site'], $headers),
            CURLOPT_TIMEOUT => 60,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($jar !== null) {
            curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
        }
        if ($post !== []) {
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => array_filter($post, is_object(...)) !== [] ? $post : http_build_query($post)]);
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        return ['status' => $status, 'body' => (string) substr($raw, $headerSize), 'headers' => (string) substr($raw, 0, $headerSize)];
    }

    /** Anmeldung über `/cms-login`; liefert die Cookie-Datei oder null. */
    public function login(string $user, string $password): ?string
    {
        $jar = (string) tempnam(sys_get_temp_dir(), 'cms-site-jar');
        $form = $this->request('/cms-login', $jar);
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m) !== 1) {
            return null;
        }
        $result = $this->request('/cms-login', $jar, ['csrf_token' => $m[1], 'redirect' => '/member', 'username' => $user, 'password' => $password]);

        return $result['status'] === 302 && !str_contains((string) file_get_contents($jar), 'login_error') ? $jar : null;
    }

    /** Legt ein aktives Konto an und liefert dessen ID. */
    public function addUser(string $username, string $email, string $password, string $role = 'member', string $displayName = ''): int
    {
        $this->pdo->prepare("INSERT INTO cms_users (username, email, password, display_name, role, status, created_at) VALUES (?, ?, ?, ?, ?, 'active', NOW())")
            ->execute([$username, $email, password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]), $displayName !== '' ? $displayName : $username, $role]);

        return (int) $this->pdo->lastInsertId();
    }

    /** Abfragezahl und SQL-Texte einer Anfrage mit Kopfzeile `X-Perf-Id: <id>`. */
    public function perfStats(string $perfId): array
    {
        $file = $this->dir . '/perf-stats/' . $perfId . '.json';
        for ($i = 0; $i < 50 && !is_file($file); $i++) {
            usleep(20000);
        }

        return is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
    }

    /** Einstellungs- und Seitencaches leeren (nach Änderungen direkt in der Datenbank). */
    public function clearCache(): void
    {
        if (!is_dir($this->dir . '/cache')) {
            return;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir . '/cache', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file->isFile() && !str_starts_with($file->getFilename(), 'platform_ok_')) {
                @unlink($file->getPathname());
            }
        }
    }

    public static function installInProcess(string $siteDir, string $dbName, string $adminPassword): never
    {
        define('ABSPATH', $siteDir . '/');
        define('CMS_INSTALLER_RUNNING', true);
        require $siteDir . '/install/InstallerService.php';
        $installer = new \CMS\Install\InstallerService($siteDir);
        $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
        $site = ['site_name' => 'Wegwerf-Test', 'site_url' => 'http://127.0.0.1', 'admin_email' => 'admin@example.test'];
        $modules = $installer->getDefaultInstallableCoreModuleStates();
        $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
        $pdo = new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $installer->createDatabaseTables($pdo, 'cms_');
        $ok = $ok === true && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', $adminPassword, 'cms_') === true;
        $ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $modules, 'classic');
        $installer->initializeLandingPageData($pdo, 'cms_');
        $installer->clearSchemaManagerFlagFile();
        $installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
        exit($ok ? 0 : 1);
    }

    private function build(): void
    {
        $source = dirname(__DIR__, 2) . '/CMS';
        self::removeTree($this->dir);
        mkdir($this->dir, 0755, true);
        foreach (scandir($source) ?: [] as $entry) {
            if (in_array($entry, ['.', '..', 'cache', 'logs', 'uploads', 'config', 'backups', 'private', 'index.php', 'config.php', 'install.lock'], true)) {
                continue;
            }
            symlink($source . '/' . $entry, $this->dir . '/' . $entry);
        }
        copy($source . '/index.php', $this->dir . '/index.php');
        copy($source . '/config.php', $this->dir . '/config.php');
        foreach (['cache', 'logs', 'uploads', 'config', 'backups', 'private', 'perf-stats'] as $dir) {
            mkdir($this->dir . '/' . $dir, 0755, true);
        }
        $minPhp = preg_match("/MIN_PHP = '([0-9.]+)'/", (string) file_get_contents($source . '/core/Version.php'), $m) === 1 ? $m[1] : '8.4.1';
        if (version_compare(PHP_VERSION, $minPhp, '<')) {
            $signature = PHP_VERSION . '|' . $minPhp;
            foreach (['mailer', 'mime', 'translation', 'yaml', 'clock', 'egulias-email-validator'] as $package) {
                $manifest = $this->dir . '/assets/' . $package . '/composer.json';
                $signature .= '|' . (is_file($manifest) ? (string) filemtime($manifest) : '-');
            }
            file_put_contents($this->dir . '/cache/platform_ok_' . hash('crc32b', $signature) . '.flag', '');
        }
    }

    private function start(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        $env = array_merge(getenv(), ['CMS_PERF_SITE' => $this->dir, 'CMS_PERF_STATS' => $this->dir . '/perf-stats', 'PHP_CLI_SERVER_WORKERS' => '4']);
        $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $this->dir, dirname(__DIR__) . '/core-performance/router.php'];
        $this->server = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->dir . '/logs/server.log', 'a'], 2 => ['file', $this->dir . '/logs/server.log', 'a']], $pipes, $this->dir, $env);
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(50000);
        }
        $this->base = 'http://127.0.0.1:' . $port;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } else {
                self::removeTree($path);
            }
        }
        @rmdir($dir);
    }
}
