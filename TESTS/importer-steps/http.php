<?php
/**
 * Abnahme W4.1 (4.3.0, PERF-410-49): WXR-Import mit 5.600 Einträgen hinter nginx ohne 504, zweiter Lauf überspringt alle.
 * Nicht Teil von `run-all.php` (braucht Docker mit dem Abbild `nginx:alpine` und MariaDB/MySQL wie `run.php`).
 *
 * Aufbau: `php -S` mit `front.php` (Admin-Pfade des Importers) hinter nginx (`proxy_read_timeout`, wie ein Proxy vor
 * PHP-FPM). Der Client sendet wie `importer.js`: `start`, dann `step`, bis `done`.
 *
 *  A  nginx mit 60 s (Standard von nginx), Schrittbudget 20 s (Standard des Importers): 5.600 Einträge ohne 504, jede
 *     Antwort unter 60 s; zweiter Import derselben Datei überspringt alle 5.600.
 *  B  Gegenprobe mit kurzer Grenze (nginx 10 s, Schrittbudget 4 s): der Import in einem Stück (wie vor 4.3.0) endet mit 504,
 *     schrittweise laufen alle Anfragen durch.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis (Variablen wie `run.php`):
 *   php TESTS/importer-steps/http.php [-v]   (CMS_TEST_IMPORT_ITEMS, Standard 5600)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once __DIR__ . '/lib.php';

T::$verbose = in_array('-v', $argv ?? [], true);

$items = (int) (getenv('CMS_TEST_IMPORT_ITEMS') ?: 5600);
$docker = trim((string) shell_exec('docker image inspect nginx:alpine --format ok 2>/dev/null'));
if (!MariaDbTestDatabase::configured() || $docker !== 'ok') {
    T::info('übersprungen: braucht MariaDB/MySQL (CMS_TEST_DB_*) und Docker mit nginx:alpine');
    T::finish();
}

/** Freier Port auf 127.0.0.1. */
function httpPort(): int
{
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($s, false), strrpos((string) stream_socket_get_name($s, false), ':') + 1);
    fclose($s);

    return $port;
}

function httpWait(int $port): void
{
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($c) {
            fclose($c);

            return;
        }
        usleep(100000);
    }
    throw new RuntimeException('Port ' . $port . ' nicht erreichbar');
}

/**
 * `php -S` mit front.php gegen die Datenbank `$dbName` hinter nginx mit `$timeout` Sekunden.
 *
 * @return array{url: string, stop: Closure(): void}
 */
function httpStack(string $dbName, int $timeout, float $stepSeconds): array
{
    global $siteDir;
    $phpPort = httpPort();
    $env = getenv() + ['CMS_IMPORT_SITE_DIR' => $siteDir, 'CMS_IMPORT_DB' => $dbName, 'CMS_IMPORT_STEP_SECONDS' => (string) $stepSeconds];
    $env['CMS_IMPORT_SITE_DIR'] = $siteDir;
    $env['CMS_IMPORT_DB'] = $dbName;
    $env['CMS_IMPORT_STEP_SECONDS'] = (string) $stepSeconds;
    $php = proc_open([PHP_BINARY, '-d', 'max_execution_time=30', '-S', '127.0.0.1:' . $phpPort, __DIR__ . '/front.php'], [1 => ['file', $siteDir . '/logs/php-s.log', 'a'], 2 => ['file', $siteDir . '/logs/php-s.log', 'a']], $pipes, null, $env);
    httpWait($phpPort);

    $nginxPort = httpPort();
    $conf = $siteDir . '/nginx-' . $nginxPort . '.conf';
    file_put_contents($conf, "server {\n  listen 127.0.0.1:{$nginxPort};\n  location / {\n    proxy_pass http://127.0.0.1:{$phpPort};\n"
        . "    proxy_read_timeout {$timeout}s;\n    proxy_send_timeout {$timeout}s;\n    client_max_body_size 64m;\n  }\n}\n");
    chmod($conf, 0644);
    $name = 'cms-importer-nginx-' . $nginxPort;
    shell_exec('docker run -d --rm --name ' . escapeshellarg($name) . ' --network host -v ' . escapeshellarg($conf) . ':/etc/nginx/conf.d/default.conf:ro nginx:alpine 2>&1');
    httpWait($nginxPort);

    return [
        'url' => 'http://127.0.0.1:' . $nginxPort . '/',
        'stop' => static function () use ($php, $name): void {
            shell_exec('docker rm -f ' . escapeshellarg($name) . ' >/dev/null 2>&1');
            proc_terminate($php);
            proc_close($php);
        },
    ];
}

/** @return array{status: int, seconds: float, body: array<string, mixed>|null} */
function httpPost(string $url, array $query): array
{
    $form = ['skip_duplicates' => '1', 'import_drafts' => '1', 'import_custom_types' => '1', 'generate_report' => '1', 'convert_table_shortcodes' => '1'];
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => http_build_query($form),
        'timeout' => 300, 'ignore_errors' => true,
    ]]);
    $t = microtime(true);
    $raw = @file_get_contents($url . '?' . http_build_query($query), false, $ctx);
    $seconds = microtime(true) - $t;
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }

    return ['status' => $status, 'seconds' => $seconds, 'body' => is_string($raw) ? json_decode($raw, true) : null];
}

/**
 * Import wie importer.js: start, dann step bis done.
 *
 * @return array{responses: list<array{status: int, seconds: float}>, result: array<string, mixed>|null}
 */
function httpImport(string $url, string $file): array
{
    $responses = [];
    $r = httpPost($url, ['action' => 'start', 'file' => $file]);
    $responses[] = ['status' => $r['status'], 'seconds' => $r['seconds']];
    $result = $r['body']['result'] ?? null;
    $guard = 0;
    while ($r['status'] === 200 && is_array($result) && ($result['done'] ?? true) === false && $guard++ < 500) {
        $r = httpPost($url, ['action' => 'step', 'log_id' => (int) $result['log_id']]);
        $responses[] = ['status' => $r['status'], 'seconds' => $r['seconds']];
        $result = $r['body']['result'] ?? null;
    }
    if ($r['status'] !== 200 || empty($r['body']['success'])) {
        T::info('letzte Antwort: HTTP ' . $r['status'] . ' ' . json_encode($r['body']));
    }

    return ['responses' => $responses, 'result' => $result];
}

$posts = (int) round($items * 0.9);
$xml = importerWxr($posts, $items - $posts);

T::run('A: ' . $items . ' Einträge hinter nginx (60 s), Schrittbudget 20 s', static function () use ($xml, $items): void {
    $db = importerDb();
    importerFile('gross.xml', $xml);
    $stack = httpStack($db->databaseName, 60, 20.0);
    try {
        $first = httpImport($stack['url'], 'gross.xml');
        $statuses = array_count_values(array_map(static fn (array $r): int => $r['status'], $first['responses']));
        $times = array_map(static fn (array $r): float => $r['seconds'], $first['responses']);
        T::info(sprintf('erster Import: %d Anfragen, Status %s, längste %.2f s, gesamt %.1f s', count($times), json_encode($statuses), max($times), array_sum($times)));
        T::same([200 => count($times)], $statuses, 'alle Anfragen HTTP 200 (kein 504)');
        T::check(max($times) < 60, sprintf('jede Antwort unter 60 s (längste %.2f s)', max($times)));
        T::check(count($times) >= 2 || $items < 2000, 'mehr als eine Anfrage (Schritte)');
        $result = $first['result'] ?? [];
        T::check(!empty($result['done']) && ($result['imported'] ?? 0) === $items && ($result['errors'] ?? 1) === 0, 'abgeschlossen: ' . ($result['imported'] ?? '?') . ' importiert, ' . ($result['errors'] ?? '?') . ' Fehler');
        T::check(!empty($result['meta_report_download_url']), 'Bericht-Link in der letzten Antwort');

        $second = httpImport($stack['url'], 'gross.xml');
        $times2 = array_map(static fn (array $r): float => $r['seconds'], $second['responses']);
        $result2 = $second['result'] ?? [];
        T::info(sprintf('zweiter Import: %d Anfragen, längste %.2f s', count($times2), max($times2)));
        T::check(!empty($result2['done']) && ($result2['imported'] ?? 1) === 0 && ($result2['skipped'] ?? 0) === $items, 'zweiter Import: alle ' . $items . ' übersprungen (' . ($result2['imported'] ?? '?') . '/' . ($result2['skipped'] ?? '?') . ')');
        T::same($posts = (int) round($items * 0.9), (int) $db->get_var('SELECT COUNT(*) FROM cms_posts'), 'Beiträge genau einmal');
    } finally {
        ($stack['stop'])();
    }
});

T::run('B: Gegenprobe nginx 10 s, Schrittbudget 4 s', static function () use ($xml, $items): void {
    $db = importerDb();
    importerFile('gross.xml', $xml);
    $stack = httpStack($db->databaseName, 10, 4.0);
    try {
        $whole = httpPost($stack['url'], ['action' => 'whole', 'file' => 'gross.xml']);
        T::info(sprintf('in einem Stück: HTTP %d nach %.1f s', $whole['status'], $whole['seconds']));
        T::same(504, $whole['status'], 'Import in einem Stück (wie vor 4.3.0): 504 Gateway Timeout');
    } finally {
        ($stack['stop'])();
    }
    $db = importerDb();
    $stack = httpStack($db->databaseName, 10, 4.0);
    try {
        $steps = httpImport($stack['url'], 'gross.xml');
        $statuses = array_count_values(array_map(static fn (array $r): int => $r['status'], $steps['responses']));
        $times = array_map(static fn (array $r): float => $r['seconds'], $steps['responses']);
        T::info(sprintf('schrittweise: %d Anfragen, längste %.2f s', count($times), max($times)));
        T::same([200 => count($times)], $statuses, 'schrittweise: alle Anfragen HTTP 200');
        T::check(!empty($steps['result']['done']) && ($steps['result']['imported'] ?? 0) === $items, 'schrittweise: alle ' . $items . ' importiert');
    } finally {
        ($stack['stop'])();
    }
});

T::finish();
