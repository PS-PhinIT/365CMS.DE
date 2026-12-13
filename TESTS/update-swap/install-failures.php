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

/** @return array<string, string> relativer Pfad => SHA-256 */
function ifRead(string $root): array
{
    $result = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $relative = substr($file->getPathname(), strlen($root) + 1);
        if (!str_starts_with($relative, 'cache/')) {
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

T::finish();
