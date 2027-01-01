<?php
/**
 * Audit 4.2.0 (AP-09, Punkt 09.3): Ein gescheitertes Core-Update hinterlässt eine unveränderte, nutzbare Installation.
 *
 * Geprüft wird das echte UpdateService::downloadAndInstallUpdate() gegen eine Wegwerf-Installation; ersetzt sind nur der
 * Transport (CMS\Http\Client liefert die Paketdatei aus dem Test), AuditLogger und die Datenbank. Jedes Szenario läuft in
 * einem eigenen Prozess, weil ABSPATH und die Dateigrößen-Grenze (RLIMIT_FSIZE) je Prozess gelten.
 *
 *  - TMP-AP09-1: Scheitert das Schreiben der Update-Sperre, bleibt keine leere Sperrdatei zurück (sonst 60 Minuten 503).
 *  - TMP-AP09-2: Ein unvollständig entpacktes Paket (Dateigrößen-Grenze wie bei vollem Datenträger, CRC-Fehler im Archiv)
 *    wird nicht getauscht; ZipArchive::extractTo() meldet in beiden Fällen Erfolg.
 *  - TMP-AP09-3: Nach vollständiger Wiederherstellung bleibt kein leeres Rollback-Verzeichnis liegen; eine schreibgeschützte
 *    Einstiegsdatei führt nicht zu einer falschen Meldung „Wiederherstellung unvollständig“ (nur als root mit chattr).
 *  - 4.3.4 INFO-4: Abbruch mitten im Core-Tausch (SIGKILL über strace): Tauschjournal, Einstiegsdateien sperren ohne
 *    Ablauf, `update-recover.php --rollback/--forward` ohne Core, Sperre update-install, präpariertes Journal.
 *  - 4.3.4 NEW-UM-02: Abbruch beim Plugin-Update: kein `365cms_upd_*` in der Plugin-/Theme-Liste, der nächste Lauf
 *    schiebt das Plugin zurück und räumt auf. Die strace-Fälle laufen nur unter Linux mit strace (sonst Hinweis).
 *  - Audit 4.3.6 FILES-08: Staging- und Rollback-Verzeichnisse tragen schon während des Updates eine Sperre (.htaccess).
 *
 *   php TESTS/update-swap/install-failures.php [-v]   (läuft auch als Teil von TESTS/update-swap/run.php)
 */

declare(strict_types=1);

/* ------------------------------------------------------------------ Unterprozess */

if (($argv[1] ?? '') === '--worker') {
    $job = json_decode((string) base64_decode((string) ($argv[2] ?? ''), true), true);
    if (!is_array($job)) {
        fwrite(STDERR, 'Ungültiger Auftrag.' . PHP_EOL);
        exit(2);
    }
    ifWorker($job);
    exit(0);
}

/**
 * Transport-Attrappe, vor dem Autoloader definiert: liefert die Paketdatei des Auftrags, löst jeden Host öffentlich auf.
 */
function ifDefineTransport(): void
{
    eval(<<<'PHP'
        namespace CMS\Http;
        final class Client
        {
            public static string $file = '';
            private static ?self $instance = null;
            public static function getInstance(): self { return self::$instance ??= new self(); }
            public function get(string $url, array $options = []): array
            {
                return ['success' => true, 'status' => 200, 'body' => (string) file_get_contents(self::$file), 'headers' => [], 'contentType' => 'application/zip'];
            }
            public static function resolveHostAddresses(string $host): array { return ['93.184.216.34']; }
            public static function isNonPublicIp(string $ip): bool { return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false; }
            public static function clearResolvedHostCache(): void {}
        }
        PHP);
}

/** @param array<string, mixed> $job */
function ifWorker(array $job): void
{
    define('ABSPATH', rtrim((string) $job['root'], '/') . '/');
    define('CMS_DEBUG', false);
    define('LOG_LEVEL', 'emergency');
    define('LOG_PATH', (string) $job['logs'] . '/');
    define('CMS_VERSION', '4.2.0');
    if (!empty($job['paths'])) {
        define('PLUGIN_PATH', ABSPATH . 'plugins/');
        define('THEME_PATH', ABSPATH . 'themes/');
    }
    ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    ifDefineTransport();
    $repoCore = dirname(__DIR__, 2) . '/CMS/core/';
    spl_autoload_register(static function (string $class) use ($repoCore): void {
        if (str_starts_with($class, 'CMS\\')) {
            $file = $repoCore . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
    \CMS\Http\Client::$file = (string) ($job['package'] ?? '');

    $recorder = new class extends \CMS\AuditLogger {
        public function __construct()
        {
        }

        public function log(string $category, string $action, string $description, string $entityType = '', ?int $entityId = null, array $metadata = [], string $severity = 'info'): void
        {
        }
    };
    (new ReflectionProperty(\CMS\AuditLogger::class, 'instance'))->setValue(null, $recorder);
    $db = new class extends \CMS\Database {
        public function __construct()
        {
        }

        public function insert(string $table, array $data): int|bool
        {
            return 1;
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            throw new \RuntimeException('keine Datenbank im Test');
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }
    };
    $service = (new ReflectionClass(\CMS\Services\UpdateService::class))->newInstanceWithoutConstructor();
    \Closure::bind(function () use ($db): void {
        $this->db = $db;
        $this->httpClient = \CMS\Http\Client::getInstance();
    }, $service, \CMS\Services\UpdateService::class)();

    if (isset($job['fsize'])) {
        // Dateigrößen-Grenze wie ein voller Datenträger: write() scheitert (EFBIG), statt den Prozess zu beenden.
        pcntl_signal(SIGXFSZ, SIG_IGN);
        posix_setrlimit(POSIX_RLIMIT_FSIZE, (int) $job['fsize'], (int) $job['fsize']);
    }

    $out = [];
    if ($job['mode'] === 'lock') {
        try {
            (new ReflectionMethod($service, 'setMaintenanceLock'))->invoke($service);
            $out['error'] = '';
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
        }
    } elseif ($job['mode'] === 'install') {
        $out['result'] = $service->downloadAndInstallUpdate(
            'https://365cms.de/marketplace/core/365cms/365CMS-4.2.1-update.zip',
            (string) hash_file('sha256', (string) $job['package']),
            ABSPATH,
            'core',
            '365CMS',
            '4.2.1'
        );
    } elseif ($job['mode'] === 'plugin') {
        $out['result'] = $service->downloadAndInstallUpdate(
            'https://365cms.de/marketplace/plugins/' . (string) $job['slug'] . '.zip',
            (string) hash_file('sha256', (string) $job['package']),
            ABSPATH . 'plugins/' . (string) $job['slug'],
            'plugin',
            (string) $job['slug'],
            '2.0.0'
        );
    } elseif ($job['mode'] === 'list') {
        // Plugin- und Theme-Liste wie in der Verwaltung (ohne Datenbank: Instanzen ohne Konstruktor).
        $plugins = (new ReflectionClass(\CMS\PluginManager::class))->newInstanceWithoutConstructor();
        $themes = (new ReflectionClass(\CMS\ThemeManager::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(\CMS\ThemeManager::class, 'activeTheme'))->setValue($themes, '');
        $out['plugins'] = array_keys($plugins->getAvailablePlugins());
        $out['themes'] = array_values(array_map(static fn (array $theme): string => (string) ($theme['folder'] ?? ''), $themes->getAvailableThemes()));
    } elseif ($job['mode'] === 'swap') {
        try {
            (new ReflectionMethod($service, 'swapDirectoryContentsWithRollback'))->invoke($service, (string) $job['source'], rtrim(ABSPATH, '/'), (string) $job['backup'], 'core');
            $out['error'] = '';
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
        }
    }
    clearstatcache();
    $out['lock_exists'] = file_exists(ABSPATH . 'cache/.update.lock');
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/* ------------------------------------------------------------------ Hauptprozess */

require_once dirname(__DIR__) . '/lib/TestRunner.php';

T::$verbose = in_array('-v', $argv ?? [], true);

/** @return array<string, mixed> */
function ifRun(array $job, string $prefix = ''): array
{
    $command = $prefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --worker ' . escapeshellarg(base64_encode((string) json_encode($job)));
    $output = (string) shell_exec($command . ' 2>&1');
    $data = json_decode($output, true);
    if (!is_array($data)) {
        throw new RuntimeException('Worker lieferte kein JSON: ' . substr($output, 0, 500));
    }

    return $data;
}

function ifTemp(): string
{
    $dir = sys_get_temp_dir() . '/cms-update-failures-' . bin2hex(random_bytes(4));
    mkdir($dir . '/site/CMS', 0755, true);
    mkdir($dir . '/logs', 0755, true);
    register_shutdown_function(static function () use ($dir): void {
        if (PHP_OS_FAMILY !== 'Windows') {
            @shell_exec('chattr -R -i ' . escapeshellarg($dir) . ' 2>/dev/null; chmod -R u+w ' . escapeshellarg($dir) . ' 2>/dev/null');
        }
        ifRemove($dir);
    });

    return $dir;
}

function ifRemove(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            ifRemove($path . '/' . $entry);
        }
    }
    @rmdir($path);
}

/** @param array<string, string> $files */
function ifTree(string $root, array $files): void
{
    foreach ($files as $path => $content) {
        @mkdir(dirname($root . '/' . $path), 0755, true);
        file_put_contents($root . '/' . $path, $content);
    }
}

/** @return array<string, string> relativer Pfad => SHA-256 (ohne cache/ und die Ablage eigener Dateien, siehe TESTS/update-own-files) */
function ifRead(string $root): array
{
    $result = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $relative = substr($file->getPathname(), strlen($root) + 1);
        if (!str_starts_with($relative, 'cache/') && !str_starts_with($relative, 'backups/update-dateien/')) {
            $result[$relative] = (string) hash_file('sha256', $file->getPathname());
        }
    }
    ksort($result);

    return $result;
}

/** @return list<string> Einträge neben der Installation (Staging, Rollback) */
function ifLeftovers(string $siteParent): array
{
    return array_values(array_filter(scandir($siteParent) ?: [], static fn (string $entry): bool => str_starts_with($entry, '365cms_upd_')));
}

/** @param array<string, string> $files */
function ifZip(string $file, array $files): void
{
    $zip = new ZipArchive();
    $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $path => $content) {
        $zip->addFromString('CMS/' . $path, $content);
        $zip->setCompressionName('CMS/' . $path, ZipArchive::CM_DEFLATE);
    }
    $zip->close();
}

/** Komprimierte Daten eines Eintrags beschädigen; das Inhaltsverzeichnis (Größe, CRC) bleibt. */
function ifCorrupt(string $file, string $entry): void
{
    $raw = (string) file_get_contents($file);
    $pos = 0;
    while (($pos = strpos($raw, "PK\x03\x04", $pos)) !== false) {
        $nameLength = unpack('v', substr($raw, $pos + 26, 2))[1];
        $extraLength = unpack('v', substr($raw, $pos + 28, 2))[1];
        if (substr($raw, $pos + 30, $nameLength) === $entry) {
            $start = $pos + 30 + $nameLength + $extraLength + 8;
            for ($i = 0; $i < 32; $i++) {
                $raw[$start + $i] = chr(ord($raw[$start + $i]) ^ 0x5A);
            }
            file_put_contents($file, $raw);

            return;
        }
        $pos += 4;
    }
    throw new RuntimeException('Eintrag nicht gefunden: ' . $entry);
}

$installed = [
    'index.php' => 'alt-index',
    'update.php' => 'alt-update',
    'core/Version.php' => '4.2.0',
    'core/Database.php' => 'alt-database',
    'plugins/cms-importer/cms-importer.php' => 'importer-alt',
    'config/app.php' => 'zugangsdaten',
];
// Zufallsdaten lassen sich kaum komprimieren: die Datei ist auch im Archiv groß.
$package = [
    'index.php' => 'neu-index',
    'update.php' => 'neu-update',
    'core/Version.php' => '4.2.1',
    'core/Database.php' => str_repeat('<?php // neu' . "\n", 200),
    'core/Blob.php' => bin2hex(random_bytes(150000)),
    'plugins/cms-importer/cms-importer.php' => 'importer-neu',
];
$hasLimits = function_exists('posix_setrlimit') && function_exists('pcntl_signal') && defined('SIGXFSZ') && PHP_OS_FAMILY !== 'Windows';

T::run('TMP-AP09-1: gescheiterte Update-Sperre hinterlässt keine leere Sperrdatei', static function () use ($hasLimits): void {
    if (!$hasLimits) {
        T::info('übersprungen: posix_setrlimit/pcntl fehlen');

        return;
    }
    $dir = ifTemp();
    mkdir($dir . '/site/CMS/cache', 0755, true);
    $out = ifRun(['mode' => 'lock', 'root' => $dir . '/site/CMS', 'logs' => $dir . '/logs', 'fsize' => 0]);
    T::check(str_contains((string) $out['error'], 'Update-Sperre konnte nicht gesetzt werden'), 'Schreibfehler wird gemeldet', (string) $out['error']);
    T::check($out['lock_exists'] === false, 'keine (leere) Sperrdatei zurückgelassen, die Seite steht nicht 60 Minuten auf 503');
});

T::run('Grundfall: vollständiges Paket wird installiert', static function () use ($installed, $package): void {
    $dir = ifTemp();
    ifTree($dir . '/site/CMS', $installed);
    ifZip($dir . '/package.zip', $package);
    $out = ifRun(['mode' => 'install', 'root' => $dir . '/site/CMS', 'logs' => $dir . '/logs', 'package' => $dir . '/package.zip']);
    T::check(!empty($out['result']['success']), 'Update erfolgreich', (string) ($out['result']['message'] ?? ''));
    T::same(hash('sha256', $package['core/Blob.php']), ifRead($dir . '/site/CMS')['core/Blob.php'] ?? null, 'große Datei vollständig installiert');
    T::same(hash('sha256', 'zugangsdaten'), ifRead($dir . '/site/CMS')['config/app.php'] ?? null, 'config/ bleibt');
    T::same([], ifLeftovers($dir . '/site'), 'kein Staging- oder Rollback-Verzeichnis übrig');
});

T::run('TMP-AP09-2: unvollständig entpacktes Paket (Dateigrößen-Grenze) wird nicht getauscht', static function () use ($installed, $package, $hasLimits): void {
    if (!$hasLimits) {
        T::info('übersprungen: posix_setrlimit/pcntl fehlen');

        return;
    }
    $dir = ifTemp();
    ifTree($dir . '/site/CMS', $installed);
    ifZip($dir . '/package.zip', $package);
    $before = ifRead($dir . '/site/CMS');
    // Grenze oberhalb der Paketgröße (Download in die Temp-Datei klappt), unterhalb der entpackten core/Blob.php.
    $limit = max((int) filesize($dir . '/package.zip') + 4096, 220000);
    $out = ifRun(['mode' => 'install', 'root' => $dir . '/site/CMS', 'logs' => $dir . '/logs', 'package' => $dir . '/package.zip', 'fsize' => $limit]);
    T::check(empty($out['result']['success']), 'Update wird abgebrochen', (string) ($out['result']['message'] ?? ''));
    T::same($before, ifRead($dir . '/site/CMS'), 'Installation unverändert (keine gekürzte Datei getauscht)');
    T::check($out['lock_exists'] === false, 'keine Update-Sperre zurückgelassen');
    T::same([], ifLeftovers($dir . '/site'), 'kein Staging- oder Rollback-Verzeichnis übrig');
});

T::run('TMP-AP09-2: Paket mit beschädigtem Eintrag (CRC) wird nicht getauscht', static function () use ($installed, $package): void {
    $dir = ifTemp();
    ifTree($dir . '/site/CMS', $installed);
    ifZip($dir . '/package.zip', $package);
    ifCorrupt($dir . '/package.zip', 'CMS/core/Database.php');
    $before = ifRead($dir . '/site/CMS');
    $out = ifRun(['mode' => 'install', 'root' => $dir . '/site/CMS', 'logs' => $dir . '/logs', 'package' => $dir . '/package.zip']);
    T::check(empty($out['result']['success']), 'Update wird abgebrochen (Prüfsumme des Pakets passt, Inhalt nicht)', (string) ($out['result']['message'] ?? ''));
    T::same($before, ifRead($dir . '/site/CMS'), 'Installation unverändert');
    T::same([], ifLeftovers($dir . '/site'), 'kein Staging- oder Rollback-Verzeichnis übrig');
});

// Schreibschutz greift für root nicht: dann den Worker ohne CAP_DAC_OVERRIDE/CAP_FOWNER starten (setpriv), sonst überspringen.
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
$dropCaps = $isRoot ? (trim((string) shell_exec('command -v setpriv 2>/dev/null')) !== '' ? 'setpriv --bounding-set -dac_override,-dac_read_search,-fowner ' : null) : '';

T::run('TMP-AP09-3: gescheiterter Tausch (plugins/ schreibgeschützt) räumt das Rollback-Verzeichnis ab', static function () use ($installed, $package, $dropCaps): void {
    if ($dropCaps === null || PHP_OS_FAMILY === 'Windows') {
        T::info('übersprungen: als root ohne setpriv bzw. unter Windows');

        return;
    }
    $dir = ifTemp();
    ifTree($dir . '/site/CMS', $installed);
    ifTree($dir . '/source', $package);
    $before = ifRead($dir . '/site/CMS');
    chmod($dir . '/site/CMS/plugins', 0555);
    $out = ifRun(['mode' => 'swap', 'root' => $dir . '/site/CMS', 'logs' => $dir . '/logs', 'source' => $dir . '/source', 'backup' => $dir . '/site/365cms_upd_backup_test'], $dropCaps);
    chmod($dir . '/site/CMS/plugins', 0755);
    T::check($out['error'] !== '' && !str_contains((string) $out['error'], 'unvollständig'), 'Tausch scheitert, Wiederherstellung vollständig', (string) $out['error']);
    T::same($before, ifRead($dir . '/site/CMS'), 'Installation unverändert');
    T::same([], ifLeftovers($dir . '/site'), 'kein leeres Rollback-Verzeichnis zurückgelassen');
});

T::run('Audit 4.3.6 FILES-08: Core-Rollback mit .htaccess im Plan ist während des Tauschs gesperrt (alter Stand in root/)', static function (): void {
    if (!function_exists('posix_mkfifo') || !function_exists('proc_open') || PHP_OS_FAMILY === 'Windows') {
        T::info('übersprungen: posix_mkfifo/proc_open fehlen');

        return;
    }
    // Echter Fall: CMS/.htaccess existiert und das Paket bringt eine eigene mit, `.htaccess` steht also unter `copied`. Bis
    // 4.3.6 entfiel damit die Sperre des Rollback-Verzeichnisses, und install.php, update.php, admin/ der alten Fassung
    // lagen ungesperrt neben dem CMS-Verzeichnis. Beobachtet wird mitten im Tausch: root/index.php im Container ist eine
    // FIFO; die Kopie der großen index.php blockiert dort, bis der Test liest (nach .htaccess, admin/, core/).
    $dir = ifTemp();
    $cms = $dir . '/site/CMS';
    $oldHtaccess = "RewriteEngine On\n# eigene Regel des Betreibers\n";
    ifTree($cms, [
        '.htaccess' => $oldHtaccess,
        'index.php' => str_repeat('alt-index ', 200000),
        'install.php' => 'alt-install',
        'admin/a.php' => 'alt-admin',
        'core/Version.php' => '4.3.5',
        'config/app.php' => 'zugangsdaten',
    ]);
    ifTree($dir . '/source', [
        '.htaccess' => "RewriteEngine On\n# Fassung des Pakets\n",
        'index.php' => 'neu-index',
        'install.php' => 'neu-install',
        'admin/a.php' => 'neu-admin',
        'core/Version.php' => '4.3.6',
    ]);
    $container = $dir . '/site/365cms_upd_backup_0123456789abcdef';
    mkdir($container . '/root', 0755, true);
    posix_mkfifo($container . '/root/index.php', 0600);
    $job = ['mode' => 'swap', 'root' => $cms, 'logs' => $dir . '/logs', 'source' => $dir . '/source', 'backup' => $container];
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', base64_encode((string) json_encode($job))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    // Lesen und Schreiben: öffnet unter Linux ohne zu warten, auch wenn der Worker die FIFO nie öffnet.
    $fifo = fopen($container . '/root/index.php', 'r+');
    stream_set_blocking($fifo, false);
    $observed = null;
    $deadline = microtime(true) + 30;
    while (microtime(true) < $deadline) {
        $read = [$fifo];
        $write = $except = null;
        if (stream_select($read, $write, $except, 0, 200000) > 0) {
            clearstatcache();
            $observed = [
                'container' => array_values(array_diff(scandir($container) ?: [], ['.', '..'])),
                'guard' => (string) @file_get_contents($container . '/.htaccess'),
                'old_htaccess' => (string) @file_get_contents($container . '/root/.htaccess'),
                'old_admin' => (string) @file_get_contents($container . '/root/admin/a.php'),
                'target_htaccess' => (string) @file_get_contents($cms . '/.htaccess'),
            ];
            break;
        }
        if (!proc_get_status($process)['running']) {
            break;
        }
    }
    // Worker weiterlaufen lassen: FIFO leeren, bis er fertig ist.
    while (proc_get_status($process)['running'] && microtime(true) < $deadline + 30) {
        $read = [$fifo];
        $write = $except = null;
        if (stream_select($read, $write, $except, 0, 100000) > 0) {
            fread($fifo, 1 << 16);
        }
    }
    fclose($fifo);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $out = json_decode($output, true);

    T::check($observed !== null, 'Tausch erreicht die Kopie von index.php in root/ des Rollback-Containers', substr($output, 0, 300));
    $observed ??= ['container' => [], 'guard' => '', 'old_htaccess' => '', 'old_admin' => '', 'target_htaccess' => ''];
    T::same("Require all denied\n", $observed['guard'], 'während des Tauschs: Sperre im Rollback-Container, obwohl .htaccess im Plan steht');
    T::same(['.htaccess', 'root'], $observed['container'], 'während des Tauschs: Container enthält nur Sperre und root/');
    T::same($oldHtaccess, $observed['old_htaccess'], 'während des Tauschs: alte .htaccess unverändert in root/');
    T::same('alt-admin', $observed['old_admin'], 'während des Tauschs: altes admin/ in root/');
    T::same("RewriteEngine On\n# Fassung des Pakets\n", $observed['target_htaccess'], 'während des Tauschs: neue .htaccess im CMS-Verzeichnis');
    T::same('', (string) ($out['error'] ?? 'kein JSON'), 'Tausch danach erfolgreich');
    T::same([], ifLeftovers($dir . '/site'), 'Rollback-Container nach dem Tausch entfernt');
    T::same(['neu-index', 'neu-install'], [(string) @file_get_contents($cms . '/index.php'), (string) @file_get_contents($cms . '/install.php')], 'neue Fassung installiert');
});

T::run('TMP-AP09-3: schreibgeschützte Einstiegsdatei meldet keine unvollständige Wiederherstellung', static function () use ($installed, $package, $isRoot): void {
    if (!$isRoot || trim((string) shell_exec('command -v chattr 2>/dev/null')) === '') {
        T::info('übersprungen: braucht root und chattr');

        return;
    }
    $dir = ifTemp();
    ifTree($dir . '/site/CMS', $installed);
    ifTree($dir . '/source', $package);
    $before = ifRead($dir . '/site/CMS');
    exec('chattr +i ' . escapeshellarg($dir . '/site/CMS/update.php') . ' 2>&1', $chattrOutput, $chattrExit);
    if ($chattrExit !== 0) {
        T::info('übersprungen: Dateisystem unterstützt chattr +i nicht');

        return;
    }
    $out = ifRun(['mode' => 'swap', 'root' => $dir . '/site/CMS', 'logs' => $dir . '/logs', 'source' => $dir . '/source', 'backup' => $dir . '/site/365cms_upd_backup_test']);
    exec('chattr -i ' . escapeshellarg($dir . '/site/CMS/update.php'));
    T::check($out['error'] !== '' && !str_contains((string) $out['error'], 'unvollständig'), 'Fehler ohne falsche Meldung „Wiederherstellung unvollständig“', (string) $out['error']);
    T::same($before, ifRead($dir . '/site/CMS'), 'Installation unverändert');
    T::same([], ifLeftovers($dir . '/site'), 'kein Recovery-Verzeichnis zurückgelassen');
});

/* ------------------------------------------------------------------ 4.3.4: Abbruch mitten im Tausch (strace) */

$repoCms = dirname(__DIR__, 2) . '/CMS/';
$hasStrace = PHP_OS_FAMILY === 'Linux' && trim((string) shell_exec('command -v strace 2>/dev/null')) !== '';

/**
 * Worker unter strace starten; der N-te rename()-Aufruf beendet ihn mit SIGKILL (wie ein OOM-Kill oder Neustart).
 *
 * @return int Exitcode des Workers (137 = SIGKILL)
 */
function ifKillAtRename(array $job, int $n): int
{
    $command = 'strace -f -qq -o /dev/null -e trace=rename,renameat,renameat2 -e inject=rename,renameat,renameat2:signal=KILL:when=' . $n
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --worker ' . escapeshellarg(base64_encode((string) json_encode($job)))
        . ' >/dev/null 2>&1; echo $?';

    return (int) trim((string) shell_exec($command));
}

/** @return array{exit: int, out: string} */
function ifPhp(string $script, array $args = []): array
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
    foreach ($args as $arg) {
        $command .= ' ' . escapeshellarg($arg);
    }
    exec($command . ' 2>&1', $lines, $exit);
    clearstatcache();

    return ['exit' => $exit, 'out' => implode("\n", $lines)];
}

$coreInstalled = [
    'update.php' => 'alt-update',
    'admin/a.php' => 'alt',
    'core/Version.php' => '4.2.0',
    'core/Database.php' => 'alt-db',
    'includes/x.php' => 'alt',
    'vendor/v.php' => 'alt',
    'plugins/cms-importer/i.php' => 'alt',
    'plugins/eigen/e.php' => 'eigen',
    'themes/t/t.php' => 'alt',
    'config/app.php' => 'zugangsdaten',
];
$corePackage = [
    // update-recover.php --forward sichert damit eigene Dateien aus dem alten Stand (4.5.1).
    'core/Services/Update/OwnFileKeeper.php' => (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/Update/OwnFileKeeper.php'),
    'update.php' => 'neu-update',
    'admin/a.php' => 'neu',
    'core/Version.php' => '4.2.1',
    'core/Database.php' => 'neu-db',
    'core/Neu.php' => 'neu',
    'includes/x.php' => 'neu',
    'vendor/v.php' => 'neu',
    'plugins/cms-importer/i.php' => 'neu',
    'themes/t/t.php' => 'neu',
];

/**
 * Wegwerf-Installation mit den echten Dateien index.php und update-recover.php, Core-Update per SIGKILL beim N-ten
 * rename() abbrechen. Liefert Verzeichnis, Stand vorher und Paketstand (ohne cache/).
 *
 * @return array{dir: string, cms: string, before: array<string, string>, after: array<string, string>, exit: int}
 */
function ifInterruptedCoreUpdate(array $installed, array $package, string $repoCms, int $n): array
{
    $dir = ifTemp();
    $cms = $dir . '/site/CMS';
    $index = (string) file_get_contents($repoCms . 'index.php');
    $recover = (string) file_get_contents($repoCms . 'update-recover.php');
    ifTree($cms, $installed + ['index.php' => $index, 'update-recover.php' => $recover, 'cache/.keep' => '']);
    // Paket: neue Fassungen; index.php und update-recover.php als echte Dateien (mit Kennzeichen), damit beide Stände laufen.
    $packageFiles = $package + ['index.php' => $index . "\n// neu\n", 'update-recover.php' => $recover . "\n// neu\n"];
    ifZip($dir . '/package.zip', $packageFiles);
    $before = ifRead($cms);
    $expected = ['config/app.php' => $before['config/app.php'], 'plugins/eigen/e.php' => $before['plugins/eigen/e.php']];
    foreach ($packageFiles as $path => $content) {
        $expected[$path] = hash('sha256', $content);
    }
    ksort($expected);
    $exit = ifKillAtRename(['mode' => 'install', 'root' => $cms, 'logs' => $dir . '/logs', 'package' => $dir . '/package.zip'], $n);

    return ['dir' => $dir, 'cms' => $cms, 'before' => $before, 'after' => $expected, 'exit' => $exit];
}

T::run('INFO-4: Abbruch mitten im Core-Tausch – Journal, Sperre ohne Ablauf, update-recover.php', static function () use ($coreInstalled, $corePackage, $repoCms, $hasStrace): void {
    if (!$hasStrace) {
        T::info('übersprungen: braucht Linux und strace (z. B. mit dem PHP des Hosts ausführen)');

        return;
    }
    // N=3: nur admin/ weggeschoben; N=9: admin/ neu, core/ und der Rest weggeschoben; N=12: core/ und index.php neu,
    // Plugins/Themes noch im Rollback; N=14: Abbruch beim rename() einer Einstiegsdatei, deren Kopie schon gesichert ist.
    foreach ([3, 9, 12, 14] as $n) {
        foreach (['--rollback', '--forward'] as $action) {
            $case = ifInterruptedCoreUpdate($coreInstalled, $corePackage, $repoCms, $n);
            $cms = $case['cms'];
            $label = 'SIGKILL beim ' . $n . '. rename(), ' . $action . ': ';
            T::same(137, $case['exit'], $label . 'Worker per SIGKILL beendet');
            T::check(is_file($cms . '/cache/.update-swap.json'), $label . 'Tauschjournal cache/.update-swap.json liegt vor');
            T::check(count(ifLeftovers($case['dir'] . '/site')) >= 1, $label . 'Rollback-/Staging-Verzeichnis liegt (noch) neben der Installation');
            // Audit 4.3.6 FILES-08: Arbeitsverzeichnisse sind schon während des Tauschs gesperrt (ohne .htaccess im Plan).
            foreach (ifLeftovers($case['dir'] . '/site') as $leftover) {
                T::same("Require all denied\n", (string) @file_get_contents($case['dir'] . '/site/' . $leftover . '/.htaccess'), $label . 'FILES-08: ' . preg_replace('/[0-9a-f]{16}$/', '*', $leftover) . ' gesperrt');
            }

            // Wartungssperre abgelaufen (wie nach 5 Minuten): die Einstiegsdatei sperrt trotzdem, ohne den Core zu laden.
            file_put_contents($cms . '/cache/.update.lock', (string) (time() - 10));
            touch($cms . '/cache/.update.lock', time() - 400);
            $entry = is_file($cms . '/index.php') ? ifPhp($cms . '/index.php') : ['exit' => -1, 'out' => 'index.php fehlt'];
            T::same(75, $entry['exit'], $label . 'index.php endet mit Exit 75 trotz abgelaufener .update.lock', $entry['out']);
            T::check(str_contains($entry['out'], 'update-recover.php'), $label . 'Hinweis nennt update-recover.php', $entry['out']);

            $status = ifPhp($cms . '/update-recover.php', ['--status', '--allow-root']);
            T::same(0, $status['exit'], $label . '--status ändert nichts und endet mit 0', $status['out']);
            T::check(is_file($cms . '/cache/.update-swap.json'), $label . 'Journal nach --status unverändert vorhanden');

            $run = ifPhp($cms . '/update-recover.php', [$action, '--allow-root']);
            T::same(0, $run['exit'], $label . 'Wiederherstellung erfolgreich', $run['out']);
            T::same($action === '--rollback' ? $case['before'] : $case['after'], ifRead($cms), $label . ($action === '--rollback' ? 'Stand vor dem Update' : 'Stand des Pakets'));
            clearstatcache();
            T::check(!is_file($cms . '/cache/.update-swap.json') && !is_file($cms . '/cache/.update.lock'), $label . 'Journal und Wartungssperre entfernt');
            T::same([], ifLeftovers($case['dir'] . '/site'), $label . 'keine Staging-/Rollback-Verzeichnisse übrig');
            $again = ifPhp($cms . '/update-recover.php', ['--allow-root']);
            T::check($again['exit'] === 0 && str_contains($again['out'], 'Nichts zu tun'), $label . 'zweiter Aufruf: nichts zu tun', $again['out']);
        }
    }

    // Neuer Update-Versuch bei liegendem Journal wird abgelehnt.
    $case = ifInterruptedCoreUpdate($coreInstalled, $corePackage, $repoCms, 6);
    $snapshot = ifRead($case['cms']);
    $retry = ifRun(['mode' => 'install', 'root' => $case['cms'], 'logs' => $case['dir'] . '/logs', 'package' => $case['dir'] . '/package.zip']);
    T::check(empty($retry['result']['success']) && str_contains((string) ($retry['result']['message'] ?? ''), 'update-recover.php'), 'neues Core-Update bei liegendem Journal abgelehnt', (string) ($retry['result']['message'] ?? ''));
    T::same($snapshot, ifRead($case['cms']), 'abgelehnter Versuch ändert nichts');

    // Sperre update-install belegt (Update-Prozess lebt noch): Exit 75, nichts geändert.
    @mkdir($case['cms'] . '/cache/locks', 0755, true);
    $holder = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "ok\n"; fflush(STDOUT); fgets(STDIN);', $case['cms'] . '/cache/locks/update-install.lock'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    $busy = ifPhp($case['cms'] . '/update-recover.php', ['--rollback', '--allow-root']);
    fwrite($pipes[0], "\n");
    fclose($pipes[0]);
    fclose($pipes[1]);
    proc_close($holder);
    T::same(75, $busy['exit'], 'belegte Sperre update-install: Exit 75', $busy['out']);
    T::same($snapshot, ifRead($case['cms']), 'belegte Sperre: nichts geändert');
    T::check(is_file($case['cms'] . '/cache/.update-swap.json'), 'belegte Sperre: Journal bleibt');

    // Präpariertes Journal: Pfade außerhalb, fremdes Präfix, Laufzeitpfad im Plan → Exit 1, nichts geändert.
    $journalFile = $case['cms'] . '/cache/.update-swap.json';
    $original = (string) file_get_contents($journalFile);
    $journal = json_decode($original, true);
    $outside = $case['dir'] . '/outside';
    mkdir($outside . '/core', 0755, true);
    file_put_contents($outside . '/core/x.php', 'fremd');
    $mutations = [
        'Rollback-Verzeichnis außerhalb (../)' => ['backup' => $case['cms'] . '/../../outside'],
        'Rollback-Verzeichnis mit fremdem Präfix' => ['backup' => $case['dir'] . '/site/fremd_0123456789abcdef'],
        'root/ eines Containers mit fremdem Präfix' => ['backup' => $case['dir'] . '/site/fremd_0123456789abcdef/root'],
        'root/ eines Containers außerhalb' => ['backup' => $outside . '/root'],
        'Staging außerhalb' => ['stage' => $outside, 'source' => $outside],
        'Ziel ist nicht dieses CMS-Verzeichnis' => ['target' => $outside],
        'Planeintrag mit ..' => ['plan' => ['backup' => ['../outside'], 'copied' => [], 'movein' => []]],
        'Laufzeitpfad config im Plan' => ['plan' => ['backup' => ['config'], 'copied' => [], 'movein' => ['config']]],
        'Phase swapped (nur --forward erlaubt)' => ['phase' => 'swapped'],
        'unbekanntes Format' => ['format' => 2],
    ];
    $tree = static fn (): array => [ifRead($case['cms']), ifRead($outside), ifLeftovers($case['dir'] . '/site')];
    $state = $tree();
    foreach ($mutations as $title => $change) {
        file_put_contents($journalFile, (string) json_encode(array_replace($journal, $change), JSON_UNESCAPED_SLASHES));
        $crafted = ifPhp($case['cms'] . '/update-recover.php', ['--rollback', '--allow-root']);
        T::same(1, $crafted['exit'], 'präpariertes Journal (' . $title . '): Exit 1', $crafted['out']);
        T::same($state, $tree(), 'präpariertes Journal (' . $title . '): nichts geändert');
    }
    file_put_contents($journalFile, $original);
    $final = ifPhp($case['cms'] . '/update-recover.php', ['--rollback', '--allow-root']);
    T::same(0, $final['exit'], 'mit echtem Journal danach wiederherstellbar', $final['out']);
    T::same($case['before'], ifRead($case['cms']), 'Stand vor dem Update');
});

T::run('INFO-4: halber Rückfall im Updater (Einstiegsdatei schon aus der Kopie zurück) – update-recover.php --rollback schließt ab', static function () use ($repoCms): void {
    // Stand nach dem Rückfall in UpdateService::swapDirectoryContentsWithRollback(): rename(Ziel → Staging) für index.php
    // scheiterte, rename(Kopie → Ziel) gelang und überschrieb die neue Datei; core/ ist zurück, die neue Fassung liegt im
    // Staging. Das Journal blieb liegen (rollbackFailures). Kein strace nötig: Der Zustand wird direkt hergestellt.
    // Journal bis 4.3.5: `backup` = Container; seit 4.3.6 (FILES-08): `backup` = <Container>/root, der Container trägt die Sperre.
    foreach (['bis 4.3.5' => '', 'seit 4.3.6' => '/root'] as $layout => $rootDir) {
        $dir = ifTemp();
        $site = $dir . '/site';
        $cms = $site . '/CMS';
        $before = ['index.php' => 'alt-index', 'core/Version.php' => '4.2.0', 'config/app.php' => 'zugangsdaten'];
        ifTree($cms, $before + ['update-recover.php' => (string) file_get_contents($repoCms . 'update-recover.php'), 'cache/.keep' => '']);
        $expected = ifRead($cms);
        $container = $site . '/365cms_upd_backup_' . bin2hex(random_bytes(8));
        $stage = $site . '/365cms_upd_stage_' . bin2hex(random_bytes(8));
        mkdir($container . $rootDir, 0755, true);
        if ($rootDir !== '') {
            file_put_contents($container . '/.htaccess', "Require all denied\n");
        }
        ifTree($stage . '/CMS', ['core/Version.php' => '4.2.1']);
        file_put_contents($cms . '/cache/.update-swap.json', (string) json_encode([
            'format' => 1, 'phase' => 'swapping', 'pid' => 0, 'host' => '', 'started_at' => date('c'),
            'from_version' => '4.2.0', 'to_version' => '4.2.1',
            'target' => $cms, 'source' => $stage . '/CMS', 'stage' => $stage, 'backup' => $container . $rootDir, 'lock_file' => '',
            'plan' => ['backup' => ['core'], 'copied' => ['index.php'], 'movein' => ['core', 'index.php']],
        ], JSON_UNESCAPED_SLASHES));

        $status = ifPhp($cms . '/update-recover.php', ['--status', '--allow-root']);
        T::check($status['exit'] === 0 && str_contains($status['out'], 'index.php: alt, Kopie schon zurückgeschoben'), $layout . ': --status nennt die Einstiegsdatei als bereits zurückgeschoben', $status['out']);

        $run = ifPhp($cms . '/update-recover.php', ['--rollback', '--allow-root']);
        T::same(0, $run['exit'], $layout . ': --rollback endet erfolgreich statt „Einstiegsdatei nicht wiederherstellbar“', $run['out']);
        T::same($expected, ifRead($cms), $layout . ': Stand vor dem Update');
        clearstatcache();
        T::check(!is_file($cms . '/cache/.update-swap.json'), $layout . ': Journal entfernt (Website wieder erreichbar)');
        T::same([], ifLeftovers($site), $layout . ': keine Staging-/Rollback-Verzeichnisse übrig (Container samt Sperre entfernt)');
    }

    // Gegenprobe: Fehlt die Einstiegsdatei im Ziel ganz, bleibt es ein Fehler, und das Journal bleibt liegen.
    $dir = ifTemp();
    $site = $dir . '/site';
    $cms = $site . '/CMS';
    ifTree($cms, ['core/Version.php' => '4.2.0', 'update-recover.php' => (string) file_get_contents($repoCms . 'update-recover.php'), 'cache/.keep' => '']);
    $backup = $site . '/365cms_upd_backup_' . bin2hex(random_bytes(8));
    $stage = $site . '/365cms_upd_stage_' . bin2hex(random_bytes(8));
    mkdir($backup, 0755);
    mkdir($stage . '/CMS', 0755, true);
    file_put_contents($cms . '/cache/.update-swap.json', (string) json_encode([
        'format' => 1, 'phase' => 'swapping', 'pid' => 0, 'host' => '', 'started_at' => date('c'),
        'from_version' => '4.2.0', 'to_version' => '4.2.1',
        'target' => $cms, 'source' => $stage . '/CMS', 'stage' => $stage, 'backup' => $backup, 'lock_file' => '',
        'plan' => ['backup' => [], 'copied' => ['index.php'], 'movein' => ['index.php']],
    ], JSON_UNESCAPED_SLASHES));
    $missing = ifPhp($cms . '/update-recover.php', ['--rollback', '--allow-root']);
    T::check($missing['exit'] === 1 && str_contains($missing['out'], 'Einstiegsdatei nicht wiederherstellbar: index.php'), 'Einstiegsdatei weder im Ziel noch in Kopie oder Staging: Fehler', $missing['out']);
    T::check(is_file($cms . '/cache/.update-swap.json'), 'Journal bleibt in diesem Fall liegen');
});

T::run('NEW-UM-02: Abbruch beim Plugin-Update – kein Rest in der Plugin-Liste, nächster Lauf stellt wieder her', static function () use ($hasStrace): void {
    if (!$hasStrace) {
        T::info('übersprungen: braucht Linux und strace (z. B. mit dem PHP des Hosts ausführen)');

        return;
    }
    $header = static fn (string $name, string $version): string => "<?php\n/**\n * Plugin Name: " . $name . "\n * Version: " . $version . "\n */\n";
    $dir = ifTemp();
    $cms = $dir . '/site/CMS';
    ifTree($cms, [
        'plugins/demo-plugin/demo-plugin.php' => $header('Demo', '1.0.0'),
        'plugins/other-plugin/other-plugin.php' => $header('Other', '1.0.0'),
        'themes/demo-theme/style.css' => "/*\nTheme Name: Demo\nVersion: 1.0.0\n*/\n",
        'cache/.keep' => '',
    ]);
    $demoBefore = ifRead($cms . '/plugins/demo-plugin');
    $zipPlugin = static function (string $file, string $slug, string $content): void {
        $zip = new ZipArchive();
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($slug . '/' . $slug . '.php', $content);
        $zip->close();
    };
    $zipPlugin($dir . '/demo.zip', 'demo-plugin', $header('Demo', '2.0.0'));
    $zipPlugin($dir . '/other.zip', 'other-plugin', $header('Other', '2.0.0'));

    // SIGKILL beim 2. rename(): altes Plugin liegt im Rollback-Verzeichnis, das neue noch im Staging.
    $exit = ifKillAtRename(['mode' => 'plugin', 'slug' => 'demo-plugin', 'root' => $cms, 'logs' => $dir . '/logs', 'package' => $dir . '/demo.zip', 'paths' => true], 2);
    T::same(137, $exit, 'Worker per SIGKILL beendet');
    T::check(!is_dir($cms . '/plugins/demo-plugin'), 'plugins/demo-plugin fehlt nach dem Abbruch (Ausgangslage)');
    T::check(count(ifLeftovers($cms . '/plugins')) >= 1, 'Rest des Updaters liegt in plugins/');
    // Audit 4.3.6 FILES-08: Staging (neues Plugin) und Rollback (altes Plugin) waren schon beim Abbruch per .htaccess gesperrt.
    foreach (ifLeftovers($cms . '/plugins') as $leftover) {
        T::same("Require all denied\n", (string) @file_get_contents($cms . '/plugins/' . $leftover . '/.htaccess'), 'FILES-08: ' . preg_replace('/[0-9a-f]{16}$/', '*', $leftover) . ' während des Updates gesperrt');
    }
    T::same(2, count(ifLeftovers($cms . '/plugins')), 'Staging und Rollback liegen beim Abbruch in plugins/');

    // Dazu ein Rest im Layout bis 4.3.3 (Container = altes Plugin-Verzeichnis mit Kopfzeile „Plugin Name:“ direkt darin):
    // So sah jeder abgebrochene Plugin-Tausch bis 4.3.3 aus; er erschien als eigenes, aktivierbares Plugin.
    ifTree($cms . '/plugins/365cms_upd_backup_0a1b2c3d4e5f6071', ['legacy-plugin.php' => $header('Legacy', '1.0.0')]);
    $list = ifRun(['mode' => 'list', 'root' => $cms, 'logs' => $dir . '/logs', 'paths' => true]);
    T::same([], array_values(array_filter((array) $list['plugins'], static fn (string $slug): bool => str_starts_with($slug, '365cms_upd_'))), 'Plugin-Liste enthält keinen Eintrag 365cms_upd_*', implode(', ', (array) $list['plugins']));
    T::check(in_array('other-plugin', (array) $list['plugins'], true), 'übrige Plugins bleiben gelistet');

    // Theme-Rest (Layout seit 4.3.4: Container mit Unterordner <slug>) wird ebenfalls nicht als Theme gelistet.
    ifTree($cms . '/themes/365cms_upd_backup_0123456789abcdef/demo-theme', ['style.css' => "/*\nTheme Name: Demo alt\n*/\n"]);
    ifTree($cms . '/themes/365cms_upd_stage_0123456789abcdef', ['style.css' => "/*\nTheme Name: Stage\n*/\n"]);
    $list = ifRun(['mode' => 'list', 'root' => $cms, 'logs' => $dir . '/logs', 'paths' => true]);
    T::same(['demo-theme'], (array) $list['themes'], 'Theme-Liste enthält keinen Eintrag 365cms_upd_*');

    // Nächster Update-Lauf (anderes Plugin): fehlendes Plugin zurückgeschoben, keine Reste.
    $next = ifRun(['mode' => 'plugin', 'slug' => 'other-plugin', 'root' => $cms, 'logs' => $dir . '/logs', 'package' => $dir . '/other.zip', 'paths' => true]);
    T::check(!empty($next['result']['success']), 'nächstes Plugin-Update erfolgreich', (string) ($next['result']['message'] ?? ''));
    T::same($demoBefore, is_dir($cms . '/plugins/demo-plugin') ? ifRead($cms . '/plugins/demo-plugin') : [], 'plugins/demo-plugin 1.0.0 wiederhergestellt');
    T::check(is_file($cms . '/plugins/legacy-plugin/legacy-plugin.php'), 'Rest im alten Layout als plugins/legacy-plugin zurückgeschoben');
    T::same([], ifLeftovers($cms . '/plugins'), 'keine 365cms_upd_* in plugins/');
    // themes/demo-theme existiert: Der Rollback-Rest mit Inhalt bleibt (nie blind löschen), der Staging-Rest geht.
    T::same(['365cms_upd_backup_0123456789abcdef'], ifLeftovers($cms . '/themes'), 'themes/: Staging-Rest gelöscht, Rollback-Rest mit Inhalt behalten');
    T::check(is_file($cms . '/themes/365cms_upd_backup_0123456789abcdef/.htaccess'), 'behaltener Theme-Rest per .htaccess gesperrt');
    // Fehlt das Theme, schiebt der nächste Lauf es aus dem Rest zurück.
    ifRemove($cms . '/themes/demo-theme');
    $next = ifRun(['mode' => 'plugin', 'slug' => 'other-plugin', 'root' => $cms, 'logs' => $dir . '/logs', 'package' => $dir . '/other.zip', 'paths' => true]);
    T::check(!empty($next['result']['success']), 'Lauf mit Theme-Rest erfolgreich', (string) ($next['result']['message'] ?? ''));
    T::check(is_file($cms . '/themes/demo-theme/style.css') && str_contains((string) file_get_contents($cms . '/themes/demo-theme/style.css'), 'Demo alt'), 'fehlendes Theme aus dem Rest zurückgeschoben');
    T::same([], ifLeftovers($cms . '/themes'), 'danach keine 365cms_upd_* in themes/');
    T::same(hash('sha256', $header('Other', '2.0.0')), ifRead($cms . '/plugins/other-plugin')['other-plugin.php'] ?? null, 'anderes Plugin aktualisiert');

    // Rest im Layout bis 4.3.3 (Container = altes Plugin-Verzeichnis) wird ebenfalls zurückgeschoben.
    ifRemove($cms . '/plugins/demo-plugin');
    ifTree($cms . '/plugins/365cms_upd_backup_fedcba9876543210', ['demo-plugin.php' => $header('Demo', '1.0.0')]);
    $next = ifRun(['mode' => 'plugin', 'slug' => 'other-plugin', 'root' => $cms, 'logs' => $dir . '/logs', 'package' => $dir . '/other.zip', 'paths' => true]);
    T::check(!empty($next['result']['success']), 'Lauf mit Rest im alten Layout erfolgreich', (string) ($next['result']['message'] ?? ''));
    T::same($demoBefore, is_dir($cms . '/plugins/demo-plugin') ? ifRead($cms . '/plugins/demo-plugin') : [], 'altes Layout: plugins/demo-plugin wiederhergestellt');
    T::same([], ifLeftovers($cms . '/plugins'), 'altes Layout: keine Reste');

    // Rollback-Rest mit Inhalt, dessen Ziel existiert: nie blind löschen, sondern behalten und sperren.
    ifTree($cms . '/plugins/365cms_upd_backup_00112233445566aa/demo-plugin', ['demo-plugin.php' => $header('Demo', '0.9.0')]);
    $next = ifRun(['mode' => 'plugin', 'slug' => 'other-plugin', 'root' => $cms, 'logs' => $dir . '/logs', 'package' => $dir . '/other.zip', 'paths' => true]);
    T::check(!empty($next['result']['success']), 'Lauf mit nicht zurückschiebbarem Rest erfolgreich', (string) ($next['result']['message'] ?? ''));
    T::check(is_file($cms . '/plugins/365cms_upd_backup_00112233445566aa/demo-plugin/demo-plugin.php'), 'Rest mit Inhalt bleibt erhalten');
    T::check(is_file($cms . '/plugins/365cms_upd_backup_00112233445566aa/.htaccess'), 'Rest mit Inhalt per .htaccess gesperrt');
    T::same($demoBefore, ifRead($cms . '/plugins/demo-plugin'), 'vorhandenes Plugin nicht überschrieben');
});

T::finish();
