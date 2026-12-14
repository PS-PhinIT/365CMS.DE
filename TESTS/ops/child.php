<?php
/**
 * Kindprozess der Suite `ops`: hält eine Sperre in einem eigenen Prozess oder prüft sie von dort aus.
 *
 * Aufruf: php child.php <abspath> <modus> <name> [CMS_LOCK_PATH]
 *
 * - `hold`: `JobLock::acquire(<name>)`, meldet `ready` bzw. `busy` und hält die Sperre, bis STDIN schließt.
 * - `hold-legacy`: hält die 4.2-Datei `cache/<name>` mit `flock` (wie ein 4.2-Prozess), bis STDIN schließt.
 * - `probe-legacy`: versucht die 4.2-Datei `cache/<name>` zu sperren und meldet `free` oder `busy`.
 * - `acquire`: einmal `JobLock::acquire(<name>)`; meldet `acquired:<pfad>`, `busy` oder `unavailable:<pfad>`.
 * - `cron`: `CronRunnerService::run(['task' => <name>, 'mode' => 'admin'])` und gibt das Ergebnis als JSON aus.
 *
 * Erbt `CMS_TEST_MUTANT` vom Elternprozess und lädt dieselben Mutanten.
 */

declare(strict_types=1);

$abspath = rtrim((string) ($argv[1] ?? ''), '/') . '/';
$mode = (string) ($argv[2] ?? '');
$name = (string) ($argv[3] ?? '');
$lockPath = (string) ($argv[4] ?? '');

define('ABSPATH', $abspath);
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'warning');
define('LOG_PATH', $abspath . 'logs/');
if ($lockPath !== '') {
    define('CMS_LOCK_PATH', $lockPath);
}
ini_set('error_log', '/dev/null');

require_once dirname(__DIR__) . '/lib/Mutant.php';
Mutant::$requireApplied = false;
$core = dirname(__DIR__, 2) . '/CMS/core/';
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = $core . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            Mutant::load($file);
        }
    }
});

$wait = static function (): void {
    fflush(STDOUT);
    fgets(STDIN);
};

switch ($mode) {
    case 'hold':
        $lock = \CMS\Ops\JobLock::acquire($name, 60, 'test:child');
        echo $lock !== null ? "ready\n" : "busy\n";
        $wait();
        break;

    case 'hold-legacy':
        @mkdir($abspath . 'cache', 0775, true);
        $handle = fopen($abspath . 'cache/' . $name, 'c');
        echo $handle !== false && flock($handle, LOCK_EX | LOCK_NB) ? "ready\n" : "busy\n";
        $wait();
        break;

    case 'probe-legacy':
        $handle = @fopen($abspath . 'cache/' . $name, 'c');
        $free = $handle !== false && flock($handle, LOCK_EX | LOCK_NB);
        echo $free ? "free\n" : "busy\n";
        break;

    case 'acquire':
        try {
            $lock = \CMS\Ops\JobLock::acquire($name, 60, 'test:child');
            echo $lock !== null ? 'acquired:' . \CMS\Ops\JobLock::path($name) . "\n" : "busy\n";
        } catch (\CMS\Ops\JobLockException $e) {
            echo 'unavailable:' . $e->path() . "\n";
        }
        break;

    case 'cron':
        $result = \CMS\Services\CronRunnerService::getInstance()->run(['task' => $name, 'mode' => 'admin', 'source' => 'ops-test']);
        echo json_encode([
            'success' => $result['success'] ?? null,
            'error_code' => $result['error_code'] ?? null,
        ]) . "\n";
        break;

    default:
        fwrite(STDERR, "unbekannter Modus\n");
        exit(2);
}
