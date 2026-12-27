<?php
/**
 * 365CMS-Konsole (4.3): php cli.php <befehl> [argumente] [optionen]
 *
 * Nur für die Kommandozeile. Im Web antwortet die Datei mit 404 ohne Inhalt, noch bevor die Konfiguration geladen wird;
 * `.htaccess` und das nginx-Beispiel sperren sie zusätzlich. Startet ein anderes PHP-Binary sie auf der Kommandozeile
 * (php-cgi), endet sie mit einer Zeile auf STDERR und Exit 1. Übersicht der Befehle: php cli.php help
 *
 * @package 365CMS
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    // Audit 4.3 OPS-05: Ohne REQUEST_METHOD ist es kein Web-Aufruf, sondern ein anderes PHP-Binary auf der
    // Kommandozeile (etwa php-cgi im Cron): sichtbar scheitern statt stumm mit Exit 0. STDERR gibt es nur in der CLI-SAPI.
    if (!isset($_SERVER['REQUEST_METHOD'])) {
        @file_put_contents('php://stderr', '365CMS-Konsole kann nicht starten: cli.php läuft nur mit dem CLI-Binary von PHP (aktiv: ' . PHP_SAPI . '). Im Cron z. B. /usr/bin/php8.4 statt php-cgi verwenden.' . PHP_EOL);
        exit(1);
    }
    exit;
}

// Update-Sperre wie in cron.php: Während eines Core-Updates kann die Installation unvollständig sein, deshalb hier
// ohne core/, Autoloader und Datenbank. Exit 75 = später erneut versuchen.
(static function (array $args): void {
    // 4.3.4 (Audit 4.2 AP-09.3 INFO-4): Tauschjournal eines abgebrochenen Core-Updates = Sperre ohne Ablauf, bis
    // `php CMS/update-recover.php` den halb getauschten Stand auflöst.
    $swapPending = is_file(__DIR__ . '/cache/.update-swap.json');
    $lockFile = __DIR__ . '/cache/.update.lock';
    $lockMtime = is_file($lockFile) ? (int) @filemtime($lockFile) : 0;
    if ($lockMtime <= 0 && !$swapPending) {
        return;
    }
    $lockUntil = (int) trim((string) @file_get_contents($lockFile, false, null, 0, 32));
    $lockUntil = $lockUntil > 0 ? min($lockUntil, $lockMtime + 3600) : $lockMtime + 3600;
    if ($lockUntil <= time() && !$swapPending) {
        return;
    }
    $message = $swapPending
        ? 'Update unterbrochen – Wiederherstellung erforderlich: php CMS/update-recover.php (Status), dann --rollback oder --forward.'
        : 'Ein Core-Update läuft, bitte später erneut versuchen.';
    if (in_array('--json', $args, true)) {
        echo json_encode([
            'command' => '',
            'status' => 'busy',
            'exit_code' => 75,
            'message' => $message,
            'data' => new stdClass(),
            'warnings' => [],
            'errors' => [['code' => $swapPending ? 'update_interrupted' : 'update_in_progress', 'message' => $message]],
            'duration_ms' => 0,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
    } else {
        fwrite(STDERR, '365CMS: ' . $message . PHP_EOL);
    }
    exit(75);
})(array_slice($_SERVER['argv'] ?? [], 1));

if (!defined('CMS_CLI_RUNNING')) {
    define('CMS_CLI_RUNNING', true);
}

require_once __DIR__ . '/config.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'CMS\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/core/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

exit(\CMS\Cli\Application::create()->run(array_values(array_map('strval', $_SERVER['argv'] ?? ['cli.php']))));
