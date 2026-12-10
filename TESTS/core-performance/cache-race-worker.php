<?php
/**
 * Hilfsprozess für contracts.php (AP-12.4): schreibt oder liest einen CacheManager-Eintrag eine Sekunde lang ohne Pause.
 *
 *   php cache-race-worker.php <CMS-Verzeichnis> <ABSPATH> writer|reader
 *
 * Ausgabe des Lesers: „<Treffer> <Fehlversuche> <HMAC-Alarme>“.
 */

declare(strict_types=1);

[, $cms, $root, $role] = $argv + [null, '', '', ''];
define('ABSPATH', rtrim((string) $root, '/') . '/');
spl_autoload_register(static function (string $class) use ($cms): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = $cms . '/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

$log = ABSPATH . 'race-' . getmypid() . '.log';
ini_set('error_log', $log);
$cache = \CMS\CacheManager::instance();
$value = ['default' => array_fill(0, 6000, str_repeat('x', 40))];
$end = microtime(true) + 1.0;
$hits = $misses = 0;
while (microtime(true) < $end) {
    if ($role === 'writer') {
        $cache->set('race_key', $value, 600);
        continue;
    }
    is_array($cache->get('race_key')) ? $hits++ : $misses++;
}
$alarms = substr_count((string) @file_get_contents($log), 'HMAC-Fehlschlag');
@unlink($log);
echo $hits, ' ', $misses, ' ', $alarms, PHP_EOL;
