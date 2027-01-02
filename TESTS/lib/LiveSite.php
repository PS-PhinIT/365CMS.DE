<?php
/**
 * Wegwerf-Installation hinter dem eingebauten PHP-Server (Audit 4.3.6, AP-436-02).
 *
 * Für Prüfungen, die den echten Einstieg per HTTP brauchen: Der Server liefert vorhandene PHP-Dateien (z. B. `orders.php`)
 * direkt aus, wie Apache mit der `.htaccess` des CMS, und gibt alle übrigen Pfade an `index.php` weiter (Front-Controller,
 * kleines Router-Skript unter `private/`).
 * So läuft `orders.php` genau so, wie der Webserver sie startet, also ohne `index.php` davor.
 *
 * Aufbau wie `TESTS/core-performance`: Verzeichnisse des Repositorys als symbolische Verknüpfung (Dateien darin nicht
 * bearbeiten), eigene `cache/`, `logs/`, `uploads/`, `config/`, und Kopien aller Dateien der obersten Ebene (Einstiegsdateien
 * bestimmen Pfade über `__DIR__`). Installation
 * mit dem echten Installer (`InstallerService`, Schritt 5) in einem eigenen Prozess (Konstanten). Datenbank
 * `<präfix>live<pid>_<zufall>` (`CMS_TEST_DB_PREFIX`, sonst `live_`), am Prozessende gelöscht, Server beendet, Verzeichnis
 * entfernt.
 *
 * Verbindung über `CMS_TEST_DB_HOST` (auch `127.0.0.1;port=3307`), `CMS_TEST_DB_USER`, `CMS_TEST_DB_PASS`. Ohne sie:
 * `LiveSite::configured()` ist false, die Suite überspringt den Teil.
 *
 *   $site = LiveSite::start('checkout');
 *   $page = $site->request('/orders.php?plan=1');
 *   $site->pdo()->query('SELECT COUNT(*) FROM cms_orders');
 */

declare(strict_types=1);

require_once __DIR__ . '/TestDatabasePrefix.php';

final class LiveSite
{
    public const ADMIN_USER = 'admin';
    public const ADMIN_PASSWORD = 'Admin-Live-2026!x';
    public const ADMIN_EMAIL = 'admin@example.test';

    /** @var resource|null */
    private $server = null;
    private ?\PDO $sitePdo = null;
    /** @var list<string> */
    private array $jars = [];

    private function __construct(public readonly string $dir, public readonly string $dbName, public readonly string $base)
    {
    }

    public static function configured(): bool
    {
        return (string) getenv('CMS_TEST_DB_HOST') !== '' && (string) getenv('CMS_TEST_DB_USER') !== ''
            && extension_loaded('pdo_mysql') && extension_loaded('curl');
    }

    public static function skipNotice(): string
    {
        return 'übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl fehlt)';
    }

    /** Installation anlegen, Server starten; räumt am Prozessende auf. */
    public static function start(string $label): self
    {
        $dbName = TestDatabasePrefix::resolve('live_') . preg_replace('/[^a-z0-9]/', '', strtolower($label)) . getmypid() . '_' . bin2hex(random_bytes(3));
        $dbName = substr($dbName, 0, 64);
        $dir = sys_get_temp_dir() . '/cms-live-' . $dbName;
        $port = self::freePort();
        $site = new self($dir, $dbName, 'http://127.0.0.1:' . $port);
        register_shutdown_function(static function () use ($site): void {
            $site->stop();
        });
        $site->build();
        self::adminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
        self::adminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --install ' . escapeshellarg($dir) . ' '
            . escapeshellarg($dbName) . ' ' . escapeshellarg($site->base);
        exec($command . ' 2>&1', $output, $code);
        if ($code !== 0) {
            throw new \RuntimeException('Installation gescheitert: ' . implode("\n", $output));
        }
        $site->startServer($port);

        return $site;
    }

    public function stop(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        $this->sitePdo = null;
        foreach ($this->jars as $jar) {
            @unlink($jar);
        }
        $this->jars = [];
        if (getenv('CMS_TEST_LIVE_KEEP') === '1') {
            echo '  Testinstallation bleibt stehen: ' . $this->dir . ' (Datenbank ' . $this->dbName . ')' . PHP_EOL;

            return;
        }
        try {
            self::adminPdo()->exec('DROP DATABASE IF EXISTS `' . $this->dbName . '`');
        } catch (\Throwable) {
        }
        self::removeTree($this->dir);
    }

    public function pdo(): \PDO
    {
        return $this->sitePdo ??= new \PDO(
            'mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $this->dbName . ';charset=utf8mb4',
            (string) getenv('CMS_TEST_DB_USER'),
            (string) getenv('CMS_TEST_DB_PASS'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]
        );
    }

    /** Neue, leere Cookie-Datei (eigene Browser-Sitzung). */
    public function newJar(): string
    {
        $jar = (string) tempnam(sys_get_temp_dir(), 'cms-live-jar');
        $this->jars[] = $jar;

        return $jar;
    }

    /**
     * HTTP-Anfrage ohne Weiterleitungen.
     *
     * @param array<string, string>|null $post
     * @param list<string> $extraHeaders weitere Kopfzeilen, `Name: Wert`
     * @return array{status: int, headers: array<string, list<string>>, body: string, location: string}
     */
    public function request(string $path, ?string $jar = null, ?array $post = null, array $extraHeaders = []): array
    {
        $headers = [];
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) cms-live-site', ...$extraHeaders],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))][] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($jar !== null) {
            curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
        }
        if ($post !== null) {
            curl_setopt_array($ch, [CURLOPT_POST => true, // Dateien (`CURLFile`) gehen als multipart; die Schlüssel sind dann schon ausgeschrieben (`fields[name]`).
                CURLOPT_POSTFIELDS => array_filter($post, static fn (mixed $value): bool => $value instanceof \CURLFile) !== [] ? $post : http_build_query($post)]);
        }
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'location' => (string) ($headers['location'][0] ?? '')];
    }

    /**
     * CSRF-Token aus einem Formular: das erste `name="csrf_token"` nach `$after` (leer: im ganzen Dokument). Angemeldet
     * steht im Theme-Kopf schon das Token des Abmelde-Formulars.
     */
    public static function csrfToken(string $html, string $after = ''): string
    {
        if ($after !== '') {
            $position = strpos($html, $after);
            if ($position === false) {
                return '';
            }
            $html = substr($html, $position);
        }

        return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) === 1 ? html_entity_decode($m[1]) : '';
    }

    /** Token der Aktionen einer Verwaltungsseite; die Leiste „Ansichten“ über einer Liste (4.5.4) hat ein eigenes und steht davor. */
    public static function pageToken(string $html): string
    {
        return self::csrfToken((string) preg_replace('~<form method="post" action="/admin/list-views".*?</form>~s', '', $html));
    }

    /** Anmeldung über `/cms-login`; Cookie-Datei oder null. */
    public function login(string $user, string $password): ?string
    {
        $jar = $this->newJar();
        $form = $this->request('/cms-login', $jar);
        $token = self::csrfToken($form['body']);
        if ($token === '') {
            return null;
        }
        $result = $this->request('/cms-login', $jar, ['csrf_token' => $token, 'redirect' => '/member', 'username' => $user, 'password' => $password]);

        return $result['status'] === 302 && !str_contains((string) file_get_contents($jar), 'login_error') ? $jar : null;
    }

    /** Konto mit Passwort anlegen; ID. */
    public function createUser(string $username, string $password, string $role = 'member', string $email = ''): int
    {
        $email = $email !== '' ? $email : $username . '@example.test';
        $this->pdo()->prepare("INSERT INTO cms_users (username, email, password, display_name, role, status, created_at) VALUES (?, ?, ?, ?, ?, 'active', NOW())")
            ->execute([$username, $email, password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]), ucfirst($username), $role]);

        return (int) $this->pdo()->lastInsertId();
    }

    /** Recht einer Rolle setzen (`role_permissions`) und den Rechte-Cache der Installation leeren. */
    public function grant(string $role, string $capability, bool $granted = true): void
    {
        $this->pdo()->exec('CREATE TABLE IF NOT EXISTS cms_role_permissions (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, role VARCHAR(50) NOT NULL, '
            . 'capability VARCHAR(100) NOT NULL, granted TINYINT(1) NOT NULL DEFAULT 0, UNIQUE KEY uk_role_cap (role, capability)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $this->pdo()->prepare('INSERT INTO cms_role_permissions (role, capability, granted) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE granted = VALUES(granted)')
            ->execute([$role, $capability, $granted ? 1 : 0]);
        foreach (glob($this->dir . '/cache/*') ?: [] as $file) {
            if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
                @unlink($file);
            }
        }
    }

    /** Inhalt des Server-Protokolls und der Fehlerprotokolle der Installation. */
    public function logs(): string
    {
        $text = '';
        foreach (array_merge([$this->dir . '/logs/server.log'], glob($this->dir . '/logs/*.log') ?: []) as $file) {
            $text .= (string) @file_get_contents($file);
        }

        return $text;
    }

    private static function adminPdo(): \PDO
    {
        return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    private static function freePort(): int
    {
        require_once __DIR__ . '/TestPort.php';

        return \TestPort::take();
    }

    private function build(): void
    {
        $source = dirname(__DIR__, 2) . '/CMS';
        self::removeTree($this->dir);
        mkdir($this->dir, 0755, true);
        foreach (scandir($source) ?: [] as $entry) {
            if (in_array($entry, ['.', '..', 'cache', 'logs', 'uploads', 'config', 'backups', 'private', 'install.lock'], true)) {
                continue;
            }
            // Dateien der obersten Ebene als Kopie: Einstiegsdateien bestimmen Pfade über __DIR__, und `.htaccess` u. Ä. dürfen
            // beim Schreiben nie das Repository ändern. Verzeichnisse als Verknüpfung (wie core-performance).
            if (is_file($source . '/' . $entry)) {
                copy($source . '/' . $entry, $this->dir . '/' . $entry);
                continue;
            }
            symlink($source . '/' . $entry, $this->dir . '/' . $entry);
        }
        foreach (['cache', 'logs', 'uploads', 'config', 'backups', 'private'] as $dir) {
            mkdir($this->dir . '/' . $dir, 0755, true);
        }
        // PHP unter der Mindestversion der gebündelten Bibliotheken: Plattformprüfung als bestanden vormerken (wie core-performance).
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

    /** PHP-Code in einem eigenen Prozess mit Konfiguration und Autoloader der Installation (wie `cron.php`); Ausgabe samt Fehlern. */
    public function runPhp(string $code): string
    {
        $script = $this->dir . '/private/live-script.php';
        file_put_contents($script, "<?php\nrequire_once __DIR__ . '/live-prepend.php';\nrequire dirname(__DIR__) . '/config.php';\n"
            . "spl_autoload_register(static function (string \$class): void {\n"
            . "    \$file = dirname(__DIR__) . '/core/' . str_replace('\\\\', '/', substr(\$class, 4)) . '.php';\n"
            . "    if (str_starts_with(\$class, 'CMS\\\\') && is_file(\$file)) {\n        require_once \$file;\n    }\n});\n" . $code);
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
        unlink($script);

        return $output;
    }

    private function startServer(int $port): void
    {
        $env = getenv();
        unset($env['PHP_CLI_SERVER_WORKERS']);
        $env['PHP_CLI_SERVER_WORKERS'] = '2';
        $log = $this->dir . '/logs/server.log';
        // PHP unter der Mindestversion: Versionsschranke für diesen Server herabsetzen (wie core-performance/router.php), als
        // vorangestellte Datei, damit sie auch für direkt ausgelieferte PHP-Dateien wie `orders.php` gilt.
        $prepend = $this->dir . '/private/live-prepend.php';
        file_put_contents($prepend, "<?php\nif (version_compare(PHP_VERSION, '8.4.1', '<') && !defined('CMS_MIN_PHP_VERSION')) {\n    define('CMS_MIN_PHP_VERSION', PHP_VERSION);\n}\n");
        $this->server = proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file=' . $prepend, '-d', 'log_errors=1', '-d', 'error_log=' . $log, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, '-t', $this->dir, $this->writeRouter()],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            $this->dir,
            $env
        );
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('Eingebauter PHP-Server startet nicht');
    }

    /**
     * Router wie die `.htaccess`: vorhandene Dateien liefert der Server selbst aus (PHP-Dateien wie `orders.php` laufen direkt),
     * alles andere geht an `index.php`. Ohne Router würde der eingebaute Server z. B. `/admin/invoices` an `admin/index.php`
     * geben (er sucht `index.php` im nächsthöheren Verzeichnis).
     */
    private function writeRouter(): string
    {
        $router = $this->dir . '/private/live-router.php';
        file_put_contents($router, <<<'PHP'
<?php
require_once __DIR__ . '/live-prepend.php'; // der Server stellt dem Router selbst nichts voran
$root = (string) $_SERVER['DOCUMENT_ROOT'];
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
// wie `RewriteRule ^admin/ index.php` und `^member/ index.php`: diese Bereiche immer über index.php
if ($path !== '/' && is_file($root . $path) && preg_match('#^/(?:admin|member)/#', $path) !== 1) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
chdir($root);
require $root . '/index.php';
PHP);

        return $router;
    }

    /** Installer wie `install.php` (Schritt 5), eigener Prozess. */
    public static function install(string $dir, string $dbName, string $siteUrl): void
    {
        define('ABSPATH', $dir . '/');
        define('CMS_INSTALLER_RUNNING', true);
        require $dir . '/install/InstallerService.php';
        $installer = new \CMS\Install\InstallerService($dir);
        $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
        $site = ['site_name' => 'Live-Test', 'site_url' => $siteUrl, 'admin_email' => self::ADMIN_EMAIL];
        $modules = $installer->getDefaultInstallableCoreModuleStates();
        $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()] + $site);
        $pdo = new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $installer->createDatabaseTables($pdo, 'cms_');
        $ok = $ok === true && $installer->createAdminUser($pdo, self::ADMIN_USER, self::ADMIN_EMAIL, self::ADMIN_PASSWORD, 'cms_') === true;
        $ok = $ok && $installer->createDefaultSettings($pdo, $site['site_name'], $site['admin_email'], 'cms_', $modules, 'classic');
        $installer->initializeLandingPageData($pdo, 'cms_');
        $installer->clearSchemaManagerFlagFile();
        $installer->writeInstallerLockFile(['site_url' => $site['site_url']]);
        exit($ok ? 0 : 1);
    }

    private static function removeTree(string $dir): void
    {
        if ($dir === '' || !file_exists($dir) && !is_link($dir)) {
            return;
        }
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__ && ($argv[1] ?? '') === '--install') {
    LiveSite::install((string) $argv[2], (string) $argv[3], (string) $argv[4]);
}
