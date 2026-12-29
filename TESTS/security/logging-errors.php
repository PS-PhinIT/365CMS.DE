<?php
/**
 * Audit 4.2.0 (AP-15, Punkte 15.2–15.4, Nachtrag 08.12.2026): Logging-Stufen, Rotation des PHP-Fehlerlogs, Log-Ansicht
 * bei ungültigem UTF-8, Fehlerbehandlung in der Seiten-Bearbeitung und zentrale Kürzung von IP-Adressen und CSV-Zellen.
 * Ohne Datenbank. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Logger;
use CMS\Services\DataRetentionService;
use CMS\Services\Downloads\DownloadStatsService;
use CMS\Services\SecurityAlertService;
use CMS\Services\SystemService;

/** Ruft eine private Methode eines ohne Konstruktor erzeugten Objekts auf (Singletons mit Datenbank im Konstruktor). */
function ap15_call_private(string $class, string $method, mixed ...$args): mixed
{
    $object = (new ReflectionClass($class))->newInstanceWithoutConstructor();

    return (new ReflectionMethod($class, $method))->invoke($object, ...$args);
}

function ap15_tmp_dir(string $name): string
{
    $dir = sys_get_temp_dir() . '/cms-ap15-' . $name . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);

    return $dir;
}

function ap15_rm_dir(string $dir): void
{
    foreach (glob($dir . '/*') ?: [] as $file) {
        is_dir($file) && !is_link($file) ? ap15_rm_dir($file) : unlink($file);
    }
    rmdir($dir);
}

T::run('AP-15 / 15.3: LOG_LEVEL ohne Rücksicht auf Schreibweise, unbekannte Werte fallen auf den Standard', static function (): void {
    T::same('warning', Logger::resolveMinLevel('WARNING', false), '„WARNING“ (wie in der Logzeile) gilt als warning');
    T::same('error', Logger::resolveMinLevel(' Error ', false), 'Leerraum und gemischte Schreibweise');
    T::same('warning', Logger::resolveMinLevel('warn', false), 'unbekannter Wert → Standard warning (nicht alles bis debug)');
    T::same('debug', Logger::resolveMinLevel('verbose', true), 'unbekannter Wert mit CMS_DEBUG → debug');
    T::same('warning', Logger::resolveMinLevel(null, false), 'nicht gesetzt → warning');
    T::same('notice', Logger::resolveMinLevel('notice', true), 'gültiger Wert hat Vorrang vor CMS_DEBUG');
    $source = (string) file_get_contents(ABSPATH . 'core/Logger.php');
    T::check(str_contains($source, 'self::resolveMinLevel('), 'Konstruktor nutzt resolveMinLevel()');
});

T::run('AP-15 / 15.3: Log-Ansicht zeigt Einträge auch bei ungültigem UTF-8 und Schnitt im Zeichen', static function (): void {
    $dir = ap15_tmp_dir('tail');
    try {
        $file = $dir . '/error.log';
        file_put_contents($file, "[08-Dec-2026 10:00:00 UTC] PHP Warning:  Datei \xE4rger.txt fehlt\n[08-Dec-2026 10:00:01 UTC] PHP Notice:  zweite Zeile\n");
        $lines = ap15_call_private(SystemService::class, 'readLastLogLines', $file, 50);
        T::same(2, count($lines), 'beide Zeilen trotz Latin-1-Byte');
        T::check(str_contains((string) ($lines[1] ?? ''), 'zweite Zeile'), 'zweite Zeile lesbar');

        // Schnitt bei 2 MB mitten in „ä“ (2 Byte): erste, angeschnittene Zeile entfällt, der Rest bleibt.
        $tail = "\n[08-Dec-2026 10:00:02 UTC] PHP Warning:  letzte Zeile\n";
        $max = 2 * 1024 * 1024;
        $prefix = str_repeat('x', 10) . "\n";
        $body = $prefix . str_repeat('ä', intdiv($max, 2) + 5) . $tail;
        $file = $dir . '/gross.log'; // neue Datei: filesize() der ersten ist im Stat-Cache
        file_put_contents($file, $body);
        $lines = ap15_call_private(SystemService::class, 'readLastLogLines', $file, 50);
        T::same(1, count($lines), 'nur die vollständige letzte Zeile');
        T::check(str_contains((string) ($lines[0] ?? ''), 'letzte Zeile'), 'letzte Zeile gelesen');
    } finally {
        ap15_rm_dir($dir);
    }
});

T::run('AP-15 / 15.3: Tageslauf rotiert das PHP-Fehlerlog, danach greift die Frist der Tages-Logdateien', static function (): void {
    $dir = ap15_tmp_dir('rotate');
    $outside = ap15_tmp_dir('outside');
    try {
        $log = $dir . '/error.log';
        file_put_contents($log, "[08-Dec-2026] PHP Warning: x\n");
        T::same(true, DataRetentionService::rotateErrorLog($dir . '/', $log, '2026-12-08'), 'nicht leere Datei wird umbenannt');
        T::check(is_file($dir . '/error-2026-12-08.log') && !is_file($log), 'Ziel error-2026-12-08.log, Quelle weg');
        T::same(1, preg_match('/^[a-z0-9_.-]+-(\d{4}-\d{2}-\d{2})\.log$/', 'error-2026-12-08.log'), 'Name passt auf das Muster der Löschregel');

        file_put_contents($log, "neu\n");
        T::same(false, DataRetentionService::rotateErrorLog($dir, $log, '2026-12-08'), 'zweiter Lauf am selben Tag überschreibt nichts');
        T::same("[08-Dec-2026] PHP Warning: x\n", (string) file_get_contents($dir . '/error-2026-12-08.log'), 'rotierte Datei unverändert');

        file_put_contents($log, '');
        T::same(false, DataRetentionService::rotateErrorLog($dir, $log, '2026-12-09'), 'leere Datei bleibt');

        file_put_contents($outside . '/error.log', "x\n");
        T::same(false, DataRetentionService::rotateErrorLog($dir, $outside . '/error.log', '2026-12-09'), 'Datei außerhalb des Log-Verzeichnisses bleibt');
        T::same(false, DataRetentionService::rotateErrorLog($dir, $log, '../x'), 'ungültiges Datum');

        $source = (string) file_get_contents(ABSPATH . 'core/Services/DataRetentionService.php');
        T::check(preg_match('/if \(!\$countOnly && defined\(\'CMS_ERROR_LOG\'\)\) \{\s*self::rotateErrorLog\(/', $source) === 1, 'pruneLogFiles() rotiert vor dem Löschen, nicht im Trockenlauf');
    } finally {
        ap15_rm_dir($dir);
        ap15_rm_dir($outside);
    }
});

T::run('AP-15 / 15.2: Seiten-Bearbeitung liest Tabellenblöcke ohne „Array to string conversion“', static function (): void {
    $source = (string) file_get_contents(ABSPATH . 'admin/views/pages/edit.php');
    T::check(preg_match('/\$extractEditorPlainText = (static function \(string \$rawContent\): string \{.*?\n\});/s', $source, $m) === 1, 'Hilfsfunktion gefunden');
    $extract = eval('return ' . ($m[1] ?? 'static fn (string $r): string => ""') . ';');
    $warnings = [];
    set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });
    try {
        $text = $extract(json_encode(['blocks' => [
            ['type' => 'table', 'data' => ['withHeadings' => false, 'content' => [['A1', 'B1']]]],
            ['type' => 'paragraph', 'data' => ['text' => 'Absatz']],
        ]]));
    } finally {
        restore_error_handler();
    }
    T::same([], $warnings, 'keine Warnung');
    T::same('Absatz', $text, 'kein „Array“ im Klartext');
});

T::run('AP-15 / 15.4: Warnmail und Sitzungsliste kürzen IP-Adressen zentral (auch verkürztes IPv6)', static function (): void {
    T::same('2001:db8::', ap15_call_private(SecurityAlertService::class, 'maskIpAddress', '2001:db8::1'), 'Warnmail: 2001:db8::1 nicht vollständig');
    T::same('2a01:4f8:c0c::', ap15_call_private(SecurityAlertService::class, 'maskIpAddress', '2a01:4f8:c0c:1234::42'), 'Warnmail: 48 Bit');
    T::same('203.0.113.0', ap15_call_private(SecurityAlertService::class, 'maskIpAddress', '203.0.113.77'), 'Warnmail: IPv4 letztes Oktett');
    T::same('unbekannt', ap15_call_private(SecurityAlertService::class, 'maskIpAddress', 'kein-ip'), 'Warnmail: ungültig');

    require_once ABSPATH . 'admin/modules/seo/PerformanceModule.php';
    T::same('2001:db8::', ap15_call_private('PerformanceModule', 'maskIpAddress', '2001:db8::1'), 'Sitzungsliste: 2001:db8::1 nicht vollständig');
    T::same('198.51.100.0', ap15_call_private('PerformanceModule', 'maskIpAddress', '198.51.100.9'), 'Sitzungsliste: IPv4');
});

T::run('AP-15 / 15.4: Download-Statistik schützt CSV-Zellen einmal und zentral', static function (): void {
    T::same("\t-Rabatt", DownloadStatsService::csvCell('-Rabatt'), 'csvCell() = CsvExchange::sanitizeCell() (kein sichtbares Apostroph)');
    T::same("\t ＝1+1", DownloadStatsService::csvCell(' ＝1+1'), 'auch Leerraum und Vollbreite');
    $source = (string) file_get_contents(ABSPATH . 'core/Services/Downloads/DownloadStatsService.php');
    preg_match('/function csvRows\(.*?\n    \}\n/s', $source, $m);
    T::check(isset($m[0]) && !str_contains($m[0], 'csvCell('), 'csvRows() liefert Rohwerte (Schutz beim Schreiben im Export)');
    T::check(str_contains((string) file_get_contents(ABSPATH . 'admin/modules/downloads/DownloadsModule.php'), 'CsvExchange::sanitizeCell($cell)'), 'Export schützt jede Zelle');
});

T::run('AP-20 / 20.5: Log maskiert Geheimnisse in Fehlertexten externer Dienste (TMP-AP20-5)', static function (): void {
    $mask = static fn (string $text): string => (string) ap15_call_private(Logger::class, 'maskInlineSecrets', $text);
    // Fehlertext, wie ihn eine Gegenstelle im Labor zurückspiegelte (Graph-Token-Endpunkt, HTTP 500).
    $graph = $mask('Microsoft-Graph-Token Fehler (500): Upstream failure. upstream trace: client_secret=LAB-GRAPH-SECRET-91c2 Authorization=-');
    T::check(!str_contains($graph, 'LAB-GRAPH-SECRET-91c2'), 'client_secret=… maskiert', $graph);
    T::check(str_contains($graph, 'Microsoft-Graph-Token Fehler (500): Upstream failure.'), 'übriger Fehlertext bleibt lesbar', $graph);
    foreach ([
        'access_token=eyJhbGciOiJIUzI1NiJ9.abc' => 'eyJhbGciOiJIUzI1NiJ9',
        'refresh_token: 0.AXoA-lab' => '0.AXoA-lab',
        '{"client_secret":"LAB-JSON-SECRET","scope":"x"}' => 'LAB-JSON-SECRET',
        "secret_key='LABS3SECRETabc123'" => 'LABS3SECRETabc123',
        'x_api_key=LABAPIKEY99' => 'LABAPIKEY99',
        'password=geheim' => 'geheim',
        'Bearer sk_test_LABSTRIPE51xyz' => 'sk_test_LABSTRIPE51xyz',
        // Audit 4.3 OPS-02: Basic-Kopfzeile und URL-Zugangsdaten ohne Benutzer.
        'Authorization: Basic dXNlcjpHZWhlaW0tNw==' => 'dXNlcjpHZWhlaW0tNw',
        'redis://:LAB-REDIS-PW@cache:6379' => 'LAB-REDIS-PW',
    ] as $input => $secret) {
        T::check(!str_contains($mask($input), $secret), 'maskiert: ' . $input, $mask($input));
    }
    foreach (['token_endpoint=https://login.microsoftonline.com/x/oauth2/v2.0/token', 'Token-Abruf bei Entra fehlgeschlagen.', 'HTTP 500 nach 20002 ms'] as $plain) {
        T::same($plain, $mask($plain), 'unverändert: ' . $plain);
    }
});

T::run('4.3.11: gleiche Warnungen werden zusammengefasst, Fehler nie', static function (): void {
    $dir = sys_get_temp_dir() . '/cms-log-repeat-' . bin2hex(random_bytes(4)) . '/';
    mkdir($dir);
    $class = new ReflectionClass(Logger::class);
    $logger = $class->newInstanceWithoutConstructor();
    foreach (['logPath' => $dir, 'minLevel' => 'warning', 'channel' => 'probe'] as $name => $value) {
        $class->getProperty($name)->setValue($logger, $value);
    }
    $file = $dir . 'probe-' . date('Y-m-d') . '.log';
    $lines = static fn (string $path): array => is_file($path) ? (array) file($path, FILE_IGNORE_NEW_LINES) : [];

    for ($i = 0; $i < 5; $i++) {
        $logger->warning('Plugin veraltet.');
        $logger->warning('Datei fehlt.', ['path' => 'a.png']);
    }
    $logger->warning('Datei fehlt.', ['path' => 'b.png']);
    $logger->withChannel('zweiter')->warning('Plugin veraltet.');
    T::same(3, count($lines($file)), 'je Meldung und Kontext eine Zeile', implode("\n", $lines($file)));
    T::same(1, count($lines($dir . 'zweiter-' . date('Y-m-d') . '.log')), 'Kanäle zählen getrennt');

    $logger->error('Fehler.');
    $logger->error('Fehler.');
    T::same(5, count($lines($file)), 'Fehler werden immer geschrieben');

    // Letzten Eintrag vor das Zeitfenster legen.
    $state = (array) json_decode((string) file_get_contents($dir . '.repeats.json'), true);
    file_put_contents($dir . '.repeats.json', json_encode(array_map(static fn (array $entry): array => [$entry[0] - 3601, $entry[1]], $state)));
    $logger->warning('Plugin veraltet.');
    $all = $lines($file);
    T::check(str_ends_with((string) end($all), 'Plugin veraltet. (seit dem letzten Eintrag 4-mal wiederholt)'), 'nächster Eintrag nennt die Wiederholungen', (string) end($all));

    file_put_contents($file, '');
    $logger->warning('Plugin veraltet.');
    T::same(1, count($lines($file)), 'nach dem Leeren des Protokolls wieder sichtbar');
    file_put_contents($dir . '.repeats.json', 'kaputt');
    $logger->warning('Plugin veraltet.');
    T::same(2, count($lines($file)), 'beschädigter Stand verhindert keinen Eintrag');

    array_map('unlink', array_merge(glob($dir . '*') ?: [], [$dir . '.repeats.json']));
    rmdir($dir);
});
