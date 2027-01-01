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
 * oder die Konstante `CMS_LOCK_PATH` (lokaler Speicher, den nur 365CMS nutzt; `flock` ist auf NFS unzuverlässig, und
 * gleichnamige Sperren anderer Software kollidieren). `pruneFree()` löscht dort seit 4.3.3 nur erkennbare
 * 365CMS-Sperrdateien (Audit 4.3 OPS-13). Die Datei enthält als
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
 * - Rechte: Verzeichnis 0775, Dateien 0660, damit Konsole und PHP-FPM unter verschiedenen Benutzern derselben Gruppe
 *   dieselbe Sperre öffnen können, andere Benutzer aber nicht (Leserecht reicht für eine blockierende Lesesperre).
 *   Ältere Dateien mit 0664 zieht der Besitzer beim nächsten acquire() nach.
 * - Symbolische Links, harte Links und Nicht-Dateien anstelle einer Sperrdatei werden abgelehnt (`JobLockException`,
 *   `lock_unavailable`), damit über die Sperre keine fremde Datei überschrieben oder geleert wird.
 * - Audit 4.3 OPS-01 (4.3.3): Ein für alle beschreibbares Sperrverzeichnis (auch mit Sticky-Bit) lehnt acquire() ab
 *   (`JobLockException`, Grund `lock_dir_insecure`); gehört es dem Prozess und hat kein Sticky-Bit, entzieht acquire()
 *   vorher das Schreibrecht für alle (0777 → 0775, 2777 → 2775). Ausnahme: `CMS_LOCK_ALLOW_WORLD_WRITABLE` (true).
 * - Audit 4.3 F7-2 (4.3.3): Den Namen `schema` nutzen das Datenbank-Update, die Wiederherstellung, die automatische
 *   Migration beim Start (`MigrationManager`, `SchemaManager`) und die Diagnose-Aktionen; {@see isHeldHere()}.
 * - Aufräumen: Freie Sperrdateien, die länger als die Frist `lock_files` (Standard 30 Tage) unbenutzt sind, entfernt
 *   die Datenaufbewahrung ({@see pruneFree()}); acquire() erkennt eine dabei entfernte Datei und öffnet neu.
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
    /** Dateinamen der Sperren (NAME_PATTERN plus Endung); `opcache-reset.*` und versteckte 4.2-Dateien passen nicht. */
    private const FILE_PATTERN = '/^[a-z0-9][a-z0-9-]{0,62}\.lock\z/';
    /** Versuche, die Sperrdatei zu öffnen, wenn sie dabei verschwindet oder ersetzt wird (Aufräumen, Audit 4.3 OPS-13). */
    private const MAX_OPEN_ATTEMPTS = 3;
    private const FILE_MODE = 0660;
    private const MAX_TTL_SECONDS = 604800;
    /** Wartezeit vor dem zweiten Versuch: Eine Statusabfrage (`holder()`) hält die Datei kurz geteilt gesperrt. */
    private const RETRY_DELAY_MICROSECONDS = 25000;

    /**
     * Audit 4.3 OPS-13 (4.3.3): Sperrnamen von 365CMS; leere freie Dateien nur mit diesen Namen löscht pruneFree().
     * Neue Core-Sperren hier eintragen (die Suite ops prüft das).
     */
    private const KNOWN_NAMES = ['cron', 'mail-queue', 'update-install', 'backup', 'backup-schedule', 'retention', 'schema', 'community-recount', 'webserver-config', 'critical-css', 'download-sources'];
    /** Dynamische Namen des mitgelieferten Importers (auch bei deaktiviertem Plugin) und seit 4.3.4 der Plätze für Zahlungs-Webhooks. */
    private const KNOWN_PREFIXES = ['cms-importer-', 'payment-webhook-'];
    /** Schlüssel, die writeInfo() schreibt (sortiert): Inhalt einer abgebrochenen 365CMS-Sperre. */
    private const INFO_KEYS = ['host', 'name', 'pid', 'source', 'started_at', 'ttl_seconds'];
    /** Der JSON-Inhalt bleibt unter 400 Bytes; größere Dateien stammen nicht von JobLock. */
    private const MAX_INFO_BYTES = 1024;

    /** Audit 4.3 OPS-01 (4.3.3): Ausnahme für ein für alle beschreibbares Sperrverzeichnis; nur `true` (bool) zählt. */
    public const ALLOW_WORLD_WRITABLE_CONSTANT = 'CMS_LOCK_ALLOW_WORLD_WRITABLE';

    /** @var array<string, bool> Audit 4.3 OPS-13: von Plugins angemeldete Namen (false) und Präfixe (true). */
    private static array $registeredNames = [];

    /** @var array<string, true> Audit 4.3 F7-2: Sperren, die dieser Prozess gerade hält ({@see isHeldHere()}). */
    private static array $heldHere = [];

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
        for ($attempt = 1; ; $attempt++) {
            $handle = self::openLockFile($path);
            if ($handle === null) {
                // Datei zwischen Öffnen und Prüfen verschwunden oder ersetzt: neu öffnen.
                if ($attempt < self::MAX_OPEN_ATTEMPTS) {
                    continue;
                }

                return null;
            }
            if (!self::tryExclusive($handle)) {
                fclose($handle);

                return null;
            }
            if (!self::isUnlinked($handle)) {
                break;
            }
            // Audit 4.3 OPS-13: Die Aufbewahrung (pruneFree) hat die freie Datei zwischen Öffnen und Sperren entfernt.
            // Die Sperre läge auf einer verwaisten Datei, die ein zweiter Prozess nicht mehr sieht; deshalb neu öffnen.
            flock($handle, LOCK_UN);
            fclose($handle);
            if ($attempt >= self::MAX_OPEN_ATTEMPTS) {
                return null;
            }
        }

        $legacyHandle = null;
        $legacyPath = self::legacyPath($name);
        // Audit 4.3 OPS-01: 4.2 legte nie Links an; ein Link an dieser Stelle wird nicht geöffnet.
        if ($legacyPath !== null && is_file($legacyPath) && !is_link($legacyPath)) {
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
        self::$heldHere[$name] = true;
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
        if (is_file($path) && !is_link($path)) {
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
     * Hält dieser Prozess die Sperre gerade? Ohne Dateizugriff (Audit 4.3 F7-2). Damit läuft Code, der `schema` schon
     * hält (Datenbank-Update, Diagnose), durch die Migration, statt sich selbst auszusperren. `DatabaseUpdateRunner::run()`
     * nutzt das bewusst nicht: Eine Wiederherstellung, die `schema` hält, muss ein Update im selben Prozess ablehnen.
     */
    public static function isHeldHere(string $name): bool
    {
        return isset(self::$heldHere[$name]);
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

    /**
     * Alle gehaltenen Sperren im Sperrverzeichnis, nach Name sortiert, ohne Obergrenze (Audit 4.3 OPS-07, Alarm
     * `ops.lock_overdue:<name>`). `[]`, wenn das Verzeichnis fehlt; `null`, wenn es sich nicht lesen lässt (Zustand
     * unbekannt, damit kein Alarm fälschlich entwarnt wird). Wirft nie.
     *
     * @return list<array{name: string, source: string, pid: int, host: string, started_at: int, ttl_seconds: int, overdue: bool, legacy: bool}>|null
     */
    public static function heldLocks(): ?array
    {
        $directory = self::directory();
        if (!is_dir($directory)) {
            return [];
        }
        $entries = @scandir($directory);
        if (!is_array($entries)) {
            return null;
        }
        $held = [];
        foreach ($entries as $entry) {
            if (preg_match(self::FILE_PATTERN, $entry) !== 1) {
                continue;
            }
            try {
                $holder = self::holder(substr($entry, 0, -5));
            } catch (\Throwable) {
                continue;
            }
            if ($holder !== null) {
                $held[] = $holder;
            }
        }

        return $held;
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

    /** Audit 4.3 OPS-01 (4.3.3): `CMS_LOCK_ALLOW_WORLD_WRITABLE` (Shared Hosting ohne gemeinsame Gruppe) gesetzt? */
    public static function worldWritableAllowed(): bool
    {
        return defined(self::ALLOW_WORLD_WRITABLE_CONSTANT) && constant(self::ALLOW_WORLD_WRITABLE_CONSTANT) === true;
    }

    /**
     * Unsicheres Sperrverzeichnis? Audit 4.3 OPS-01: Ist es für alle beschreibbar (o+w, auch mit Sticky-Bit), kann jeder
     * lokale Benutzer Sperrdateien vorab anlegen oder löschen und so den gegenseitigen Ausschluss aushebeln. Seit 4.3.3
     * lehnt acquire() ein solches Verzeichnis ab (`lock_dir_insecure`, {@see worldWritableAllowed()}), `check` sperrt.
     * null = unauffällig, nicht vorhanden oder Windows.
     */
    public static function directoryProblem(?string $directory = null): ?string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return null;
        }
        $directory ??= self::directory();
        clearstatcache(true, $directory);
        $perms = @fileperms($directory);
        if ($perms === false || !is_dir($directory) || ($perms & 0002) === 0) {
            return null;
        }

        return sprintf('für alle beschreibbar (%04o)', $perms & 07777);
    }

    /**
     * Name oder Präfix einer Plugin-Sperre anmelden (Audit 4.3 OPS-13, seit 4.3.3), damit pruneFree() ihre leeren freien
     * Dateien als 365CMS-Sperrdateien erkennt. Präfixe enden auf „-“, etwa `JobLock::registerName('mein-plugin-', true)`.
     * Gilt je Prozess (beim Laden des Plugins aufrufen); abgebrochene Sperren mit JSON-Inhalt erkennt pruneFree() auch ohne.
     *
     * @throws \InvalidArgumentException ungültiger Name bzw. Präfix
     */
    public static function registerName(string $name, bool $prefix = false): void
    {
        $valid = $prefix ? str_ends_with($name, '-') && self::isValidName(rtrim($name, '-')) : self::isValidName($name);
        if (!$valid) {
            throw new \InvalidArgumentException('Ungültiger Sperrname bzw. -präfix (erlaubt: a-z, 0-9, Bindestrich; Präfix endet auf „-“).');
        }
        self::$registeredNames[$name] = $prefix;
    }

    /**
     * Entfernt freie Sperrdateien, die seit `$unusedSeconds` nicht benutzt wurden; nur die Anzahl ({@see pruneFreeReport()}).
     * Wirft nie.
     */
    public static function pruneFree(int $unusedSeconds, bool $countOnly = false): int
    {
        return self::pruneFreeReport($unusedSeconds, $countOnly)['removed'];
    }

    /**
     * Entfernt freie Sperrdateien, die seit `$unusedSeconds` nicht benutzt wurden (Änderungszeit = letztes acquire bzw.
     * release), etwa `cms-importer-<log_id>.lock` (Audit 4.3 OPS-13). Gehaltene Sperren bleiben; gelöscht wird nur unter
     * LOCK_EX und nur, wenn der Pfad noch auf die gesperrte Datei zeigt. Mit `$countOnly` wird nur gezählt (Trockenlauf).
     * Soll unter der Sperre `retention` laufen (Datenaufbewahrung). Wirft nie.
     *
     * Seit 4.3.3 nur erkennbare 365CMS-Sperrdateien: leer mit einem Namen von 365CMS (KNOWN_NAMES, `cms-importer-<id>`, `payment-webhook-<n>`,
     * {@see registerName()}) oder mit dem JSON-Inhalt einer abgebrochenen Sperre (genau die Schlüssel von writeInfo(),
     * passender Name). Andere fällige Dateien bleiben und stehen in `skipped_foreign`/`foreign`. Ein eigenes
     * `CMS_LOCK_PATH` soll trotzdem nur 365CMS nutzen, weil gleichnamige Sperren anderer Software kollidieren.
     *
     * @return array{removed: int, skipped_foreign: int, foreign: list<string>}
     */
    public static function pruneFreeReport(int $unusedSeconds, bool $countOnly = false): array
    {
        $report = ['removed' => 0, 'skipped_foreign' => 0, 'foreign' => []];
        if ($unusedSeconds <= 0) {
            return $report;
        }
        $directory = self::directory();
        $entries = is_dir($directory) ? @scandir($directory) : false;
        if (!is_array($entries)) {
            return $report;
        }
        $cutoff = time() - $unusedSeconds;
        $windows = DIRECTORY_SEPARATOR === '\\';
        foreach ($entries as $entry) {
            if (preg_match(self::FILE_PATTERN, $entry) !== 1) {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            clearstatcache(true, $path);
            if (is_link($path) || !is_file($path) || (int) @filemtime($path) >= $cutoff) {
                continue;
            }
            $handle = @fopen($path, 'r');
            if (!is_resource($handle)) {
                continue;
            }
            if (flock($handle, ($countOnly ? LOCK_SH : LOCK_EX) | LOCK_NB)) {
                $stat = @fstat($handle);
                clearstatcache(true, $path);
                $current = @lstat($path);
                $unused = is_array($stat) && (int) $stat['mtime'] < $cutoff;
                $same = $windows || (is_array($stat) && is_array($current) && self::isRegularFile($current)
                    && self::sameFile($stat, $current) && (int) $stat['nlink'] > 0);
                if ($unused && $same) {
                    // Audit 4.3 OPS-13 (4.3.3): Inhalt unter der Sperre lesen; fremde Dateien bleiben.
                    $content = (string) stream_get_contents($handle, self::MAX_INFO_BYTES + 1);
                    if (!self::isOwnLockFile(substr($entry, 0, -5), $content)) {
                        $report['skipped_foreign']++;
                        $report['foreign'][] = $entry;
                    } elseif ($countOnly || @unlink($path)) {
                        $report['removed']++;
                    }
                }
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }

        return $report;
    }

    /** Audit 4.3 OPS-13: Stammt die freie Datei `<name>.lock` mit diesem Inhalt erkennbar von 365CMS? */
    private static function isOwnLockFile(string $name, string $content): bool
    {
        if (strlen($content) > self::MAX_INFO_BYTES) {
            return false;
        }
        if ($content === '') {
            if (in_array($name, self::KNOWN_NAMES, true) || (self::$registeredNames[$name] ?? null) === false) {
                return true;
            }
            $prefixes = self::KNOWN_PREFIXES;
            foreach (self::$registeredNames as $registered => $isPrefix) {
                if ($isPrefix) {
                    $prefixes[] = $registered;
                }
            }
            foreach ($prefixes as $prefix) {
                if (strlen($name) > strlen($prefix) && str_starts_with($name, $prefix)) {
                    return true;
                }
            }

            return false;
        }
        $data = json_decode($content, true);
        if (!is_array($data)) {
            return false;
        }
        $keys = array_keys($data);
        sort($keys);

        return $keys === self::INFO_KEYS && ($data['name'] ?? null) === $name
            && is_string($data['source']) && is_string($data['host'])
            && is_int($data['pid']) && is_int($data['started_at']) && is_int($data['ttl_seconds']);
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
            unset(self::$heldHere[$this->name]);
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

    /**
     * Sperrdatei öffnen (anlegen). Audit 4.3 OPS-01: Ein symbolischer Link, ein harter Link oder eine Nicht-Datei an der
     * Stelle der Sperrdatei wird abgelehnt, bevor etwas geschrieben wird; die Prüfung vor dem Öffnen verhindert, dass ein
     * hängender Link ein Ziel anlegt, die Prüfung danach einen Tausch dazwischen. PHP kennt kein O_NOFOLLOW: Wird genau
     * in diesem Moment ein hängender Link untergeschoben, entsteht höchstens eine leere Zieldatei.
     *
     * @return resource|null null = die Datei ist beim Öffnen verschwunden oder wurde ersetzt; erneut versuchen
     * @throws JobLockException
     */
    private static function openLockFile(string $path)
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            if (!@mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new JobLockException('Sperrverzeichnis konnte nicht angelegt werden.', $directory);
            }
            @chmod($directory, 0775);
        }
        self::assertSecureDirectory($directory);

        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before !== false && !self::isRegularFile($before)) {
            throw new JobLockException('Sperrdatei ist ein symbolischer Link oder keine reguläre Datei.', $path);
        }
        $handle = @fopen($path, 'c+');
        if (!is_resource($handle)) {
            throw new JobLockException('Sperrdatei konnte nicht geöffnet werden.', $path);
        }
        $opened = @fstat($handle);
        if (!is_array($opened)) {
            fclose($handle);
            throw new JobLockException('Sperrdatei konnte nicht geöffnet werden.', $path);
        }

        if (DIRECTORY_SEPARATOR !== '\\') {
            clearstatcache(true, $path);
            $current = @lstat($path);
            // Verschwunden (pruneFree, Audit 4.3 OPS-13): kein Fehler, sondern neu öffnen.
            if ($current === false || (int) $opened['nlink'] === 0) {
                fclose($handle);

                return null;
            }
            if (!self::isRegularFile($current)) {
                fclose($handle);
                throw new JobLockException('Sperrdatei wurde beim Öffnen durch einen symbolischen Link ersetzt.', $path);
            }
            if ((int) $opened['nlink'] > 1) {
                fclose($handle);
                throw new JobLockException('Sperrdatei ist mehrfach verlinkt (harter Link).', $path);
            }
            if (!self::sameFile($opened, $current) || ($before !== false && !self::sameFile($before, $opened))) {
                fclose($handle);

                return null;
            }
        }

        // Neue Dateien 0660; 0664 aus 4.3.0/4.3.1 nachziehen, wenn der Prozess Besitzer ist (sonst scheitert chmod still).
        // clearstatcache danach, weil chmod den Cache von lstat/fileperms nicht leert.
        if ($before === false || ((int) $opened['mode'] & 0007) !== 0) {
            @chmod($path, self::FILE_MODE);
            clearstatcache(true, $path);
        }

        return $handle;
    }

    /**
     * Audit 4.3 OPS-01 (4.3.3): Für alle beschreibbares Sperrverzeichnis ablehnen. Nur das eigene Verzeichnis ohne
     * Sticky-Bit wird nachgezogen (nur o+w entziehen, setgid bleibt); /tmp, /run/lock und fremde Verzeichnisse nie.
     * Ohne bekannte Benutzerkennung wird nichts geändert, sondern abgelehnt.
     *
     * @throws JobLockException Grund `lock_dir_insecure`
     */
    private static function assertSecureDirectory(string $directory): void
    {
        if (self::directoryProblem($directory) === null || self::worldWritableAllowed()) {
            return;
        }
        clearstatcache(true, $directory);
        $stat = @stat($directory);
        $uid = OpsContext::effectiveUid();
        if (is_array($stat) && ((int) $stat['mode'] & 01000) === 0 && $uid !== null && (int) $stat['uid'] === $uid) {
            @chmod($directory, (int) $stat['mode'] & 07775);
            clearstatcache(true, $directory);
            if (self::directoryProblem($directory) === null) {
                return;
            }
        }

        throw new JobLockException(
            'Sperrverzeichnis ist für alle beschreibbar; andere lokale Benutzer könnten Sperrdateien vorab anlegen oder austauschen.',
            $directory,
            JobLockException::REASON_DIR_INSECURE
        );
    }

    /** @param array<int|string, int> $stat */
    private static function isRegularFile(array $stat): bool
    {
        return ((int) $stat['mode'] & 0170000) === 0100000;
    }

    /**
     * @param array<int|string, int> $a
     * @param array<int|string, int> $b
     */
    private static function sameFile(array $a, array $b): bool
    {
        return (int) $a['dev'] === (int) $b['dev'] && (int) $a['ino'] === (int) $b['ino'];
    }

    /**
     * Wurde die geöffnete Datei inzwischen gelöscht (keine Verzeichnisverweise mehr)?
     *
     * @param resource $handle
     */
    private static function isUnlinked($handle): bool
    {
        $stat = @fstat($handle);

        return is_array($stat) && (int) ($stat['nlink'] ?? 1) === 0;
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
        if (!is_file($path) || is_link($path)) {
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
