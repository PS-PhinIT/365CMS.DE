<?php
/**
 * A46-0-17: Mehrere Aufrufe speichern gleichzeitig denselben Schlüssel im Update-Cache. Jeder gelingt, der Schlüssel steht einmal in der
 * Tabelle, und weder der Server noch das CMS protokollieren einen Fehler. Braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER.
 *
 *   php TESTS/update-swap/cache-race.php [-v]   (läuft auch als Teil von TESTS/update-swap/run.php)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('updcache');

T::run('A46-0-17 Gleichzeitiges Speichern', static function () use ($site): void {
    $pdo = $site->pdo();
    $site->request('/');
    $insert = $pdo->prepare("INSERT INTO cms_cache (cache_key, cache_value, expires_at) VALUES (?, '[]', '2020-01-01 00:00:00')");
    for ($i = 0; $i < 60; $i++) {
        $insert->execute(['alt_' . $i]);
    }
    $frame = str_replace('echo file_get_contents(__FILE__);', '/*CODE*/', $site->runPhp('echo file_get_contents(__FILE__);'));
    $begin = microtime(true) + 2;
    $processes = [];
    for ($number = 0; $number < 8; $number++) {
        $file = "{$site->dir}/private/cache-{$number}.php";
        file_put_contents($file, str_replace('/*CODE*/', "ini_set('error_log', '/dev/stderr');
            \$service = CMS\\Services\\UpdateService::getInstance();
            \$set = new ReflectionMethod(\$service, 'setCache');
            while (microtime(true) < {$begin}) { usleep(100); }
            \$ok = 0;
            for (\$i = 0; \$i < 40; \$i++) { \$ok += (int) \$set->invoke(\$service, 'gemeinsam_' . (\$i % 4), ['von' => {$number}, 'runde' => \$i], \$i % 7 === 0 ? -5 : 600); }
            echo '@@' . \$ok . '@@';", $frame));
        $processes[] = [proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
    }
    $saved = $errors = [];
    foreach ($processes as [$process, $pipes]) {
        $saved[] = (int) (explode('@@', (string) stream_get_contents($pipes[1]))[1] ?? -1);
        $errors[] = (string) stream_get_contents($pipes[2]);
        proc_close($process);
    }
    T::same(array_fill(0, 8, 40), $saved, 'jeder Aufruf speichert');
    T::same('', trim(implode("\n", array_filter($errors))), 'kein Fehler im Protokoll des Servers');
    $log = implode('', array_map(static fn (string $file): string => (string) file_get_contents($file), glob($site->dir . '/logs/*.log') ?: []));
    T::check(!str_contains($log, 'Update cache entry') && !str_contains($log, 'Duplicate entry'), 'und keiner im Protokoll des CMS', substr($log, -600));
    T::check((int) $pdo->query("SELECT COUNT(*) FROM cms_cache WHERE cache_key LIKE 'gemeinsam\\_%'")->fetchColumn() <= 4, 'höchstens ein Eintrag je Schlüssel');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_cache WHERE cache_key LIKE 'alt\\_%'")->fetchColumn(), 'abgelaufene Einträge sind weg');

    $read = $site->runPhp("\$service = CMS\\Services\\UpdateService::getInstance(); \$call = static fn (string \$name, mixed ...\$args): mixed => (new ReflectionMethod(\$service, \$name))->invoke(\$service, ...\$args);
        \$call('setCache', 'einzeln', ['a' => 1]); \$call('setCache', 'einzeln', ['a' => 2]); echo '@@' . json_encode(\$call('getCache', 'einzeln')) . '@@';");
    T::same(['a' => 2], json_decode(explode('@@', $read)[1] ?? '', true), 'der letzte Wert gilt');
});

$site->stop();
T::finish('update-swap/cache-race');
