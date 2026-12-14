<?php
/**
 * Kindprozess der Suite `alerting`: meldet einen Alarm über eine eigene Datenbankverbindung, sobald die Startdatei
 * existiert, und gibt das Ergebnis aus (`delivered`, `suppressed`, `rejected`). Der Kanal schreibt je Zustellung
 * eine Zeile in die Protokolldatei.
 *
 * Aufruf: php child.php <datenbank> <schlüssel> <startdatei> <protokolldatei> <unix-zeit>
 */

declare(strict_types=1);

[, $database, $key, $startFile, $logFile, $time] = $argv;

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';

use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertChannel;
use CMS\Services\Alerts\AlertDelivery;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;

$db = new MariaDbTestDatabase(MariaDbTestDatabase::connect($database), $database);
$channel = new class ($logFile) implements AlertChannel {
    public function __construct(private readonly string $logFile)
    {
    }

    public function name(): string
    {
        return 'admin_notice';
    }

    public function wants(AlertDelivery $delivery, AlertSettings $settings): bool
    {
        return true;
    }

    public function deliver(AlertDelivery $delivery, AlertSettings $settings): bool
    {
        file_put_contents($this->logFile, getmypid() . ' ' . $delivery->alert->key . "\n", FILE_APPEND | LOCK_EX);

        return true;
    }
};
$service = new AlertService($db, new AlertSettings($db), [$channel], static fn (): int => (int) $time, static function (): void {
});

$deadline = microtime(true) + 10.0;
while (!is_file($startFile) && microtime(true) < $deadline) {
    usleep(1000);
}
echo $service->raise(new Alert($key, 'system', 'error', 'Gleichzeitiger Alarm', 'Zwei Läufe melden denselben Zustand.'))->value, "\n";
