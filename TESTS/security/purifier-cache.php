<?php
/**
 * Audit 4.3.6 DEPS-01: Der HTMLPurifier-Definitionscache liegt nur im CMS-Cache (`ABSPATH/cache/htmlpurifier`).
 * Ist er dort nicht nutzbar, fällt `PurifierService` nicht mehr auf ein gemeinsames Temp-Verzeichnis zurück, in dem ein
 * anderer lokaler Benutzer eine manipulierte Definition (`.ser`, per `unserialize()` gelesen) ablegen könnte.
 *
 * Ablauf in Kindprozessen (ABSPATH ist eine Konstante): Ein Schein-ABSPATH, dessen `cache` eine Datei ist (das
 * Cache-Verzeichnis lässt sich nicht anlegen, auch nicht als root), und ein TMPDIR mit einem fremden, weltbeschreibbaren
 * `365cms-htmlpurifier/HTML`. Danach wird unter dem vorhersagbaren Dateinamen eine Definition mit `<script>` abgelegt.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('Audit 4.3.6 DEPS-01: Purifier-Cache nur im CMS-Cache, kein Rückfall auf ein fremdes Temp-Verzeichnis', static function (): void {
    $base = sys_get_temp_dir() . '/cms-purifier-cache-' . bin2hex(random_bytes(4));
    $fakeRoot = $base . '/abs/';
    $tmpDir = $base . '/tmp';
    $foreign = $tmpDir . '/365cms-htmlpurifier';
    @mkdir($fakeRoot, 0755, true);
    @mkdir($foreign . '/HTML', 0777, true);
    @chmod($tmpDir, 01777);
    @chmod($foreign, 0777);
    @chmod($foreign . '/HTML', 0777);
    file_put_contents($fakeRoot . 'cache', 'kein Verzeichnis');

    $cmsRoot = ABSPATH;
    $child = $base . '/child.php';
    file_put_contents($child, '<?php
declare(strict_types=1);
define("ABSPATH", ' . var_export($fakeRoot, true) . ');
define("CMS_DEBUG", false);
define("LOG_LEVEL", "emergency");
define("LOG_PATH", ' . var_export($base . '/logs/', true) . ');
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, "CMS\\\\")) { return; }
    $file = ' . var_export($cmsRoot, true) . ' . "core/" . str_replace("\\\\", "/", substr($class, 4)) . ".php";
    if (is_file($file)) { require $file; }
});
require_once ' . var_export($cmsRoot . 'assets/htmlpurifier/HTMLPurifier.auto.php', true) . ';
$mode = $argv[1] ?? "run";
if ($mode === "trusted") {
    // Angreifer: eine Definition, die <script> erlaubt
    $config = HTMLPurifier_Config::createDefault();
    $config->set("Cache.DefinitionImpl", null);
    $config->set("HTML.Trusted", true);
    echo serialize($config->getHTMLDefinition());
    exit(0);
}
$service = CMS\Services\PurifierService::getInstance();
$out = $service->purify("<p>x</p><script>alert(1)</script><img src=\"x\" alt=\"x\">");
$purifier = (new ReflectionMethod(CMS\Services\PurifierService::class, "getPurifier"))->invoke($service, "default");
$config = $purifier->config;
echo json_encode([
    "cacheDir" => (new ReflectionProperty(CMS\Services\PurifierService::class, "cacheDir"))->getValue($service),
    "impl" => $config->get("Cache.DefinitionImpl"),
    "serializerPath" => $config->get("Cache.SerializerPath"),
    "key" => $config->version . "," . $config->getBatchSerial("HTML") . "," . $config->get("HTML.DefinitionRev") . ".ser",
    "out" => $out,
]);
');

    $run = static function (string $mode) use ($child, $tmpDir, $base): array {
        $env = ['TMPDIR' => $tmpDir, 'PATH' => (string) getenv('PATH')];
        $process = proc_open([PHP_BINARY, $child, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $base, $env);
        if (!is_resource($process)) {
            return ['', 'proc_open fehlgeschlagen'];
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return [$stdout, $stderr];
    };

    try {
        [$first, $firstErr] = $run('run');
        $result = json_decode($first, true);
        T::check(is_array($result), 'Kindprozess liefert ein Ergebnis', $first . $firstErr);
        if (!is_array($result)) {
            return;
        }

        T::check(!str_contains((string) $result['cacheDir'], $tmpDir), 'cacheDir zeigt nicht ins Temp-Verzeichnis', (string) $result['cacheDir']);
        T::same('', (string) $result['cacheDir'], 'ohne beschreibbares ABSPATH/cache/htmlpurifier gibt es kein Cache-Verzeichnis');
        T::same(null, $result['impl'], 'Cache.DefinitionImpl ist null (kein Cache)');
        T::check(!str_contains((string) ($result['serializerPath'] ?? ''), $tmpDir), 'Cache.SerializerPath zeigt nicht ins Temp-Verzeichnis');
        T::check(!str_contains($firstErr, 'mkdir()'), 'mkdir() schreibt keine Warnung', $firstErr);
        T::check(!str_contains((string) $result['out'], '<script'), 'Skript wird entfernt (Ausgangslage)', (string) $result['out']);
        T::same([], glob($foreign . '/HTML/*.ser') ?: [], 'nichts wird in das fremde Verzeichnis geschrieben');

        // Angreifer legt unter dem vorhersagbaren Namen eine Definition mit <script> ab bzw. ersetzt die vorhandene.
        [$trusted] = $run('trusted');
        T::check(str_starts_with($trusted, 'O:'), 'manipulierte Definition erzeugt');
        file_put_contents($foreign . '/HTML/' . basename((string) $result['key']), $trusted);
        @chmod($foreign . '/HTML/' . basename((string) $result['key']), 0666);

        [$second, $secondErr] = $run('run');
        $after = json_decode($second, true);
        T::check(is_array($after), 'zweiter Lauf liefert ein Ergebnis', $second . $secondErr);
        if (is_array($after)) {
            T::same($result['out'], $after['out'], 'die abgelegte .ser-Datei verändert die Ausgabe von purify() nicht');
            T::check(!str_contains((string) $after['out'], '<script'), 'kein <script> nach Manipulation', (string) $after['out']);
        }
    } finally {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($base);
    }
});
