<?php
/**
 * Freier Port auf 127.0.0.1 für einen Testserver.
 *
 * Der Port bleibt bis zum Ende des Prozesses reserviert, auch bevor der Server ihn belegt. Ohne die Reservierung bekamen zwei
 * gleichzeitig laufende Suiten denselben Port, und die eine fragte die Installation der anderen ab. Der Bereich liegt unter dem,
 * aus dem Linux Ports für ausgehende Verbindungen nimmt.
 */

declare(strict_types=1);

final class TestPort
{
    private const FROM = 20000;
    private const TO = 32000;

    /** @var array<string, resource> gesperrte Dateien dieses Prozesses */
    private static array $locks = [];

    public static function take(): int
    {
        for ($i = 0; $i < 500; $i++) {
            $port = random_int(self::FROM, self::TO);
            $file = sys_get_temp_dir() . '/cms-test-port-' . $port . '.lock';
            $lock = isset(self::$locks[$file]) ? false : @fopen($file, 'c');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                continue;
            }
            // Hat der vorige Besitzer die Datei gerade gelöscht, gilt die Sperre nichts mehr.
            clearstatcache(true, $file);
            $probe = @fileinode($file) === fstat($lock)['ino'] ? @stream_socket_server('tcp://127.0.0.1:' . $port) : false;
            if ($probe === false) {
                fclose($lock);
                continue;
            }
            fclose($probe);
            if (self::$locks === []) {
                $pid = getmypid();
                register_shutdown_function(static function () use ($pid): void {
                    if (getmypid() === $pid) {
                        array_map(unlink(...), array_filter(array_keys(self::$locks), is_file(...)));
                    }
                });
            }
            self::$locks[$file] = $lock;

            return $port;
        }
        throw new \RuntimeException('Kein freier Port für den Testserver gefunden');
    }
}
