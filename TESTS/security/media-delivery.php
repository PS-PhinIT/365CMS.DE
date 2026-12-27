<?php
/**
 * Audit 4.2.0 (FOLGEAUDIT AP-06, TMP-AP06-5): Antwortlänge der Medienauslieferung `/media-file`. Ohne Datenbank.
 * Wird von TESTS/security/run.php eingebunden.
 *
 * Bisher ergab eine leere Datei ohne Range-Header `Content-Length: 1` mit leerem Körper (Browser brachen mit
 * ERR_CONTENT_LENGTH_MISMATCH ab). Geprüft werden `MediaDeliveryService::responseWindow()`, das Zusammenspiel mit
 * `parseRangeHeader()` und – soweit `proc_open` verfügbar ist – eine echte Antwort über den eingebauten PHP-Server.
 */

declare(strict_types=1);

use CMS\Services\MediaDeliveryService;
use CMS\WP_Error;

T::run('TMP-AP06-5: Antwortfenster der Medienauslieferung (leere Datei, ganze Datei, Bereiche)', static function (): void {
    T::check(method_exists(MediaDeliveryService::class, 'responseWindow'), 'MediaDeliveryService::responseWindow() vorhanden');
    if (!method_exists(MediaDeliveryService::class, 'responseWindow')) {
        return;
    }

    T::same(['start' => 0, 'end' => -1, 'length' => 0, 'partial' => false], MediaDeliveryService::responseWindow(0, ['start' => 0, 'end' => 0]), 'leere Datei: Länge 0, keine Teilantwort (bisher 1)');
    T::same(['start' => 0, 'end' => 4, 'length' => 5, 'partial' => false], MediaDeliveryService::responseWindow(5, []), '5 Byte ohne Range: ganze Datei');
    T::same(['start' => 0, 'end' => 4, 'length' => 5, 'partial' => false], MediaDeliveryService::responseWindow(5, ['start' => 0, 'end' => 4]), '5 Byte, Bereich 0-4: ganze Datei, keine Teilantwort');
    T::same(['start' => 1, 'end' => 2, 'length' => 2, 'partial' => true], MediaDeliveryService::responseWindow(5, ['start' => 1, 'end' => 2]), 'Bereich 1-2: zwei Byte, Teilantwort');
    T::same(['start' => 3, 'end' => 4, 'length' => 2, 'partial' => true], MediaDeliveryService::responseWindow(5, ['start' => 3, 'end' => 4]), 'Bereich 3-4: Teilantwort am Ende');
    T::same(['start' => 3, 'end' => 4, 'length' => 2, 'partial' => true], MediaDeliveryService::responseWindow(5, ['start' => 3, 'end' => 99]), 'Ende über die Datei hinaus wird begrenzt');

    $service = (new ReflectionClass(MediaDeliveryService::class))->newInstanceWithoutConstructor();
    $parse = \Closure::bind(fn (string $header, int $size): array|WP_Error => $this->parseRangeHeader($header, $size), $service, MediaDeliveryService::class);
    $range = $parse('', 0);
    T::check(is_array($range) && MediaDeliveryService::responseWindow(0, $range)['length'] === 0, 'leere Datei ohne Range-Header: Content-Length 0');
    $notSatisfiable = $parse('bytes=0-', 0);
    T::check($notSatisfiable instanceof WP_Error && $notSatisfiable->get_error_code() === 'range_not_satisfiable', 'leere Datei mit „bytes=0-“: 416 wie bisher');
    $suffix = $parse('bytes=-2', 5);
    T::check(is_array($suffix) && MediaDeliveryService::responseWindow(5, $suffix) === ['start' => 3, 'end' => 4, 'length' => 2, 'partial' => true], '„bytes=-2“ auf 5 Byte: letzte zwei Byte');

    $source = (string) file_get_contents(ABSPATH . 'core/Services/MediaDeliveryService.php');
    T::check(str_contains($source, "header('Content-Length: ' . \$contentLength);") && str_contains($source, '$window = self::responseWindow($filesize, $range);'), 'handleRequest() nimmt die Länge aus responseWindow()');
    T::check(preg_match('/if \(\$contentLength > 0\) \{\s*\$this->streamFile\(/', $source) === 1, 'handleRequest() streamt nur bei Länge > 0');
});

T::run('TMP-AP06-5: leere Datei über /media-file mit Content-Length: 0 (eingebauter PHP-Server)', static function (): void {
    if (!function_exists('proc_open') || !function_exists('fsockopen')) {
        T::info('proc_open/fsockopen fehlt: Laufzeitprüfung übersprungen');

        return;
    }

    $dir = sys_get_temp_dir() . '/cms-media-delivery-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir . '/uploads/2026', 0777, true);
    file_put_contents($dir . '/uploads/2026/leer.txt', '');
    file_put_contents($dir . '/uploads/2026/fuenf.txt', 'abcde');
    $port = random_int(20000, 39999);
    file_put_contents($dir . '/router.php', '<?php
declare(strict_types=1);
define("ABSPATH", ' . var_export(ABSPATH, true) . ');
define("UPLOAD_PATH", ' . var_export($dir . '/uploads/', true) . ');
define("UPLOAD_URL", "http://127.0.0.1:' . $port . '/uploads");
define("SITE_URL", "http://127.0.0.1:' . $port . '");
define("CMS_DEBUG", false);
define("LOG_LEVEL", "emergency");
define("LOG_PATH", ' . var_export($dir . '/logs/', true) . ');
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, "CMS\\\\")) {
        return;
    }
    $file = ABSPATH . "core/" . str_replace("\\\\", "/", substr($class, 4)) . ".php";
    if (is_file($file)) {
        require $file;
    }
});
\CMS\Services\MediaDeliveryService::getInstance()->handleRequest();
');

    $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $dir . '/server.log', 'a'], 2 => ['file', $dir . '/server.log', 'a']], $pipes, $dir);
    $request = static function (string $path, string $extra = '') use ($port): ?array {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 2.0);
        if ($socket === false) {
            return null;
        }
        stream_set_timeout($socket, 5);
        fwrite($socket, "GET /media-file?path=" . rawurlencode($path) . " HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n" . $extra . "\r\n");
        $raw = (string) stream_get_contents($socket);
        fclose($socket);
        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $headers = [];
        foreach (array_slice(explode("\r\n", $head), 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower(trim($name))] = trim($value);
        }

        return ['status' => (int) (explode(' ', $head)[1] ?? 0), 'headers' => $headers, 'body' => $body];
    };

    try {
        $ready = false;
        for ($i = 0; $i < 50 && !$ready; $i++) {
            usleep(100_000);
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($probe !== false) {
                fclose($probe);
                $ready = true;
            }
        }
        if (!is_resource($process) || !$ready) {
            T::info('PHP-Server nicht gestartet: Laufzeitprüfung übersprungen');

            return;
        }

        $empty = $request('2026/leer.txt');
        T::check($empty !== null && $empty['status'] === 200, 'leere Datei: Status 200');
        T::same('0', $empty['headers']['content-length'] ?? null, 'leere Datei: Content-Length 0 (bisher 1)');
        T::same('', $empty['body'] ?? null, 'leere Datei: leerer Körper');
        T::check(!isset($empty['headers']['content-range']), 'leere Datei: kein Content-Range');

        $five = $request('2026/fuenf.txt');
        T::check($five !== null && $five['status'] === 200 && ($five['headers']['content-length'] ?? '') === '5' && $five['body'] === 'abcde', 'Gegenprobe 5 Byte: Content-Length 5, ganze Datei');
        $part = $request('2026/fuenf.txt', "Range: bytes=1-2\r\n");
        T::check($part !== null && $part['status'] === 206 && ($part['headers']['content-range'] ?? '') === 'bytes 1-2/5' && $part['body'] === 'bc', 'Bereich 1-2: 206, „bc“');
        $unsatisfiable = $request('2026/leer.txt', "Range: bytes=0-\r\n");
        T::check($unsatisfiable !== null && $unsatisfiable['status'] === 416, 'leere Datei mit Range: 416');
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
        exec('rm -rf ' . escapeshellarg($dir));
    }
});
