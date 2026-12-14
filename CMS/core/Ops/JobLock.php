<?php
declare(strict_types=1);

namespace CMS\Ops;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Benannte Betriebssperre für Cron, Konsole und Admin (4.3, W1.1).
 *
 * Technik: `flock(LOCK_EX | LOCK_NB)` auf `<Sperrverzeichnis>/<name>.lock`. Das Sperrverzeichnis ist `cache/locks/`
 * oder die Konstante `CMS_LOCK_PATH` (lokaler Speicher; `flock` ist auf NFS unzuverlässig). Die Datei enthält als
 * JSON Name, Quelle, PID, Host, Startzeit und Ablauf; der Inhalt dient nur der Anzeige („läuft seit …“).
 *
 * - Freigabe mit `release()`, beim Zerstören des Objekts oder mit dem Prozessende (das Betriebssystem gibt `flock`
 *   frei). Eine abgebrochene Sperre bleibt deshalb nie wirksam liegen. Das Ergebnis von `acquire()` muss in einer
 *   Variablen gehalten werden, sonst ist die Sperre sofort wieder frei.
 * - `ttlSeconds` bricht keine Sperre: Solange der Prozess lebt, gilt sie. Der Wert zeigt nur, ab wann ein Lauf als
 *   überfällig gilt (`holder()['overdue']`).
 * - Übergang von 4.2: Hält ein 4.2-Prozess die alte Sperrdatei unter `cache/` (`.cron-run.lock`, `.cron-mail.lock`,
 *   `.update-install.lock`), gilt die Sperre als belegt. Umgekehrt hält `acquire()` die alte Datei mit, damit auch
 *   4.2-Code (etwa nach einem Rückfall) die Sperre respektiert.
 * - Rechte: Verzeichnis 0775, Dateien 0664, damit Konsole und PHP-FPM unter verschiedenen Benutzern derselben Gruppe
 *   dieselbe Sperre öffnen können.
 *
 * ```php
 * $lock = JobLock::acquire('backup', ttlSeconds: 3600, source: 'cli');   // null, wenn belegt
 * if ($lock === null) { ... }
 * try { ... } finally { $lock->release(); }
 * ```
 */
final class JobLock
{
    /** Sperrdateien aus 4.2 unter `cache/`, die für den Übergang mitgeprüft und mitgehalten werden. */
    private const LEGACY_FILES = [
        'cron' => '.cron-run.lock',
        'mail-queue' => '.cron-mail.lock',
        'update-install' => '.update-install.lock',
    ];

    /** `\z` statt `$`: `$` ließe einen abschließenden Zeilenumbruch durch. */
    private const NAME_PATTERN = '/^[a-z0-9][a-z0-9-]{0,62}\z/';
    private const MAX_TTL_SECONDS = 604800;
    /** Wartezeit vor dem zweiten Versuch: Eine Statusabfrage (`holder()`) hält die Datei kurz geteilt gesperrt. */
    private const RETRY_DELAY_MICROSECONDS = 25000;

    /** @var resource|null */
    private $handle;

    /** @var resource|null */
    private $legacyHandle;

    /**
     * @param resource $handle
     * @param resource|null $legacyHandle
     */
    private function __construct(private readonly string $name, $handle, $legacyHandle)
    {
        $this->handle = $handle;
        $this->legacyHandle = $legacyHandle;
    }

    public function __destruct()
    {
        $this->release();
    }

    private function __clone()
    {
    }

    /**
     * Sperre nehmen, ohne zu warten.
     *
     * @return self|null `null`, wenn ein anderer Prozess (oder eine andere Sperre dieses Prozesses) sie hält
     * @throws JobLockException Sperrverzeichnis oder -datei nicht anlegbar
     * @throws \InvalidArgumentException ungültiger Name
     */
    public static function acquire(string $name, int $ttlSeconds = 3600, string $source = ''): ?self
    {
        self::assertName($name);
        $path = self::path($name);
        $handle = self::openLockFile($path);

        if (!self::tryExclusive($handle)) {
            fclose($handle);

            return null;
        }

        $legacyHandle = null;
        $legacyPath = self::legacyPath($name);
        if ($legacyPath !== null && is_file($legacyPath)) {
            $legacy = @fopen($legacyPath, 'r');
            if (is_resource($legacy)) {
                if (!self::tryExclusive($legacy)) {
                    fclose($legacy);
                    flock($handle, LOCK_UN);
                    fclose($handle);

                    return null;
                }
                $legacyHandle = $legacy;
            }
        }

        $lock = new self($name, $handle, $legacyHandle);
        $lock->writeInfo($ttlSeconds, $source);

        return $lock;
    }

    /**
     * Wer hält die Sperre? `null`, wenn sie frei ist. Sonst die Angaben aus der Sperrdatei (soweit lesbar) mit
     * `overdue` (Lauf länger als sein `ttl_seconds`) und `legacy` (gehalten über die alte 4.2-Datei).
     *
     * @return array{name: string, source: string, pid: int, host: string, started_at: int, ttl_seconds: int, overdue: bool, legacy: bool}|null
     */
    public static function holder(string $name): ?array
    {
        self::assertName($name);
        $path = self::path($name);
        $info = null;
        if (is_file($path)) {
            $handle = @fopen($path, 'r');
            if (is_resource($handle)) {
                if (flock($handle, LOCK_SH | LOCK_NB)) {
                    flock($handle, LOCK_UN);
                } else {
                    $info = self::decodeInfo($name, (string) stream_get_contents($handle), false);
                }
                fclose($handle);
            }
        }

        if ($info === null) {
            $legacyPath = self::legacyPath($name);
            if ($legacyPath !== null && self::isFileHeld($legacyPath)) {
                $info = self::decodeInfo($name, '', true);
            }
        }

        return $info;
    }

    public static function isHeld(string $name): bool
    {
        return self::holder($name) !== null;
    }

    /**
     * Meldung für Admin und Konsole: „<Was> läuft bereits seit TT.MM.JJJJ HH:MM.“ Ohne bekannte Startzeit (4.2-Sperre)
     * entfällt die Zeitangabe.
     */
    public static function busyMessage(string $name, string $what): string
    {
        $holder = self::holder($name);
        $startedAt = (int) ($holder['started_at'] ?? 0);

        return $what . ' läuft bereits' . ($startedAt > 0 ? ' seit ' . date('d.m.Y H:i', $startedAt) : '') . '.';
    }

    /** Sperrverzeichnis ohne abschließenden Trenner: `CMS_LOCK_PATH` oder `<ABSPATH>/cache/locks`. */
    public static function directory(): string
    {
        $configured = defined('CMS_LOCK_PATH') ? trim((string) constant('CMS_LOCK_PATH')) : '';
        $directory = $configured !== '' ? $configured : rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'locks';

        return rtrim($directory, '/\\');
    }

    public static function path(string $name): string
    {
        self::assertName($name);

        return self::directory() . DIRECTORY_SEPARATOR . $name . '.lock';
    }

    public static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function isReleased(): bool
    {
        return !is_resource($this->handle);
    }

    /** Sperre freigeben; mehrfacher Aufruf ist harmlos. */
    public function release(): void
    {
        if (is_resource($this->legacyHandle)) {
            flock($this->legacyHandle, LOCK_UN);
            fclose($this->legacyHandle);
        }
        $this->legacyHandle = null;

        if (is_resource($this->handle)) {
            // Inhalt leeren, solange die Sperre noch gehalten wird: Eine freie Sperre zeigt keine alte Quelle an.
            @ftruncate($this->handle, 0);
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
        }
        $this->handle = null;
    }

    private static function assertName(string $name): void
    {
        if (!self::isValidName($name)) {
            throw new \InvalidArgumentException('Ungültiger Sperrname (erlaubt: a-z, 0-9, Bindestrich, höchstens 63 Zeichen).');
        }
    }

    private static function legacyPath(string $name): ?string
    {
        $file = self::LEGACY_FILES[$name] ?? null;

        return $file === null ? null : rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $file;
    }

    /** @return resource */
    private static function openLockFile(string $path)
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            if (!@mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new JobLockException('Sperrverzeichnis konnte nicht angelegt werden.', $directory);
            }
            @chmod($directory, 0775);
        }

        $existed = is_file($path);
        $handle = @fopen($path, 'c+');
        if (!is_resource($handle)) {
            throw new JobLockException('Sperrdatei konnte nicht geöffnet werden.', $path);
        }
        if (!$existed) {
            @chmod($path, 0664);
        }

        return $handle;
    }

    /** @param resource $handle */
    private static function tryExclusive($handle): bool
    {
        if (flock($handle, LOCK_EX | LOCK_NB)) {
            return true;
        }
        usleep(self::RETRY_DELAY_MICROSECONDS);

        return flock($handle, LOCK_EX | LOCK_NB);
    }

    private static function isFileHeld(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }
        $handle = @fopen($path, 'r');
        if (!is_resource($handle)) {
            return false;
        }
        $free = flock($handle, LOCK_SH | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return !$free;
    }

    private function writeInfo(int $ttlSeconds, string $source): void
    {
        $now = time();
        $ttl = max(1, min(self::MAX_TTL_SECONDS, $ttlSeconds));
        $host = (string) (gethostname() ?: '');
        $info = [
            'name' => $this->name,
            'source' => substr((string) preg_replace('/[^A-Za-z0-9:._\/-]+/', '', $source), 0, 64),
            'pid' => (int) getmypid(),
            'host' => substr((string) preg_replace('/[^A-Za-z0-9._-]+/', '', $host), 0, 64),
            'started_at' => $now,
            'ttl_seconds' => $ttl,
        ];

        if (!is_resource($this->handle)) {
            return;
        }
        // Inhalt nur zur Anzeige: Scheitert das Schreiben, bleibt die Sperre trotzdem gültig.
        @ftruncate($this->handle, 0);
        @rewind($this->handle);
        @fwrite($this->handle, (string) json_encode($info, JSON_UNESCAPED_SLASHES));
        @fflush($this->handle);
    }

    /**
     * @return array{name: string, source: string, pid: int, host: string, started_at: int, ttl_seconds: int, overdue: bool, legacy: bool}
     */
    private static function decodeInfo(string $name, string $raw, bool $legacy): array
    {
        $data = json_decode($raw, true);
        $data = is_array($data) ? $data : [];
        $startedAt = (int) ($data['started_at'] ?? 0);
        $ttl = (int) ($data['ttl_seconds'] ?? 0);

        return [
            'name' => $name,
            'source' => (string) ($data['source'] ?? ''),
            'pid' => (int) ($data['pid'] ?? 0),
            'host' => (string) ($data['host'] ?? ''),
            'started_at' => $startedAt,
            'ttl_seconds' => $ttl,
            'overdue' => $startedAt > 0 && $ttl > 0 && time() > $startedAt + $ttl,
            'legacy' => $legacy,
        ];
    }
}
