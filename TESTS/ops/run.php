<?php
/**
 * Tests für die Betriebssperre `CMS\Ops\JobLock` (4.3, W1.1) und ihre Nutzer (W1.2) ohne Datenbank.
 *
 * Geprüft wird mit echten Kindprozessen (`child.php`), weil `flock` je Prozess bzw. je Dateibeschreibung gilt:
 * belegte Sperre, Freigabe bei Prozessende (SIGKILL), Übergang der 4.2-Sperrdateien, Rechte, `CMS_LOCK_PATH`,
 * unbrauchbares Sperrverzeichnis und die Antwort `lock_active` des Cron-Runners. W1.2: Backup, Wiederherstellung,
 * Offsite-Nachholen, Datenaufbewahrung und Update-Installation bei belegter Sperre; Mail-Knopf und Datenbank-Update
 * per Quelltextprüfung (das Datenbank-Update prüft die Suite schema-upgrade gegen eine echte Datenbank).
 * W1.3: Preflight (Speicher, Erweiterungen, Profil `status`, Wartungssperre, Sicherung, Paketprüfung) ohne Datenbank.
 * W1.4: Redactor, RunResult, OpsContext. W1.5: Anknüpfungen für Alarme (Cron, Backup, Datenbank-Update).
 * Audit 4.3 (4.3.2): Symlinks, harte Links und Rechte 0660 (OPS-01), check mit Sperrverzeichnis, Dateisystem und
 * Besitzern (OPS-07), Aufräumen freier Sperrdateien (OPS-13), gemeinsame
 * Maskierung (OPS-02), Protokoll gescheiterter Prüfungen (OPS-08), busy bei laufendem
 * Core-Update (OPS-11).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/ops/run.php [-v]
 */

declare(strict_types=1);

use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use CMS\Ops\OpsContext;
use CMS\Ops\Preflight;
use CMS\Ops\PreflightReport;
use CMS\Ops\Redactor;
use CMS\Ops\RunResult;
use CMS\Services\Security\UpdateSignatureVerifier;

$opsRoot = sys_get_temp_dir() . '/cms-ops-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($opsRoot . '/cache', 0775, true);
mkdir($opsRoot . '/logs', 0775, true);

define('ABSPATH', $opsRoot . '/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', $opsRoot . '/logs/');

require_once dirname(__DIR__) . '/lib/Mutant.php';
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = dirname(__DIR__, 2) . '/CMS/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        Mutant::load($file);
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';

T::$verbose = in_array('-v', $argv ?? [], true);

/** Laufender Kindprozess mit offener Pipe; schließt STDIN, um ihn zu beenden. */
final class OpsChild
{
    /** @param resource $process @param array<int, resource> $pipes */
    private function __construct(private $process, private array $pipes, public readonly string $firstLine)
    {
    }

    /**
     * Startet `child.php` und liest die erste Ausgabezeile (wartet höchstens 10 s). `$flags`: Schalter für child.php
     * (kommagetrennt, etwa `allow-world-writable`); dann steht `$lockPath` (leer = Standard) immer an vierter Stelle.
     */
    public static function start(string $mode, string $name, string $lockPath = '', string $flags = ''): self
    {
        $command = [PHP_BINARY, __DIR__ . '/child.php', ABSPATH, $mode, $name];
        if ($lockPath !== '' || $flags !== '') {
            $command[] = $lockPath;
        }
        if ($flags !== '') {
            $command[] = $flags;
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Kindprozess nicht startbar.');
        }
        stream_set_blocking($pipes[1], false);
        $line = '';
        $deadline = microtime(true) + 10.0;
        while (!str_contains($line, "\n") && microtime(true) < $deadline) {
            $chunk = fgets($pipes[1]);
            if ($chunk === false || $chunk === '') {
                if (!proc_get_status($process)['running']) {
                    $line .= (string) stream_get_contents($pipes[1]);
                    break;
                }
                usleep(10000);
                continue;
            }
            $line .= $chunk;
        }

        return new self($process, $pipes, trim($line));
    }

    /** Führt einen Kurzbefehl aus (`probe-legacy`, `acquire`, `cron`) und liefert die Ausgabe. */
    public static function once(string $mode, string $name, string $lockPath = '', string $flags = ''): string
    {
        $child = self::start($mode, $name, $lockPath, $flags);
        $child->stop();

        return $child->firstLine;
    }

    public function pid(): int
    {
        return (int) (proc_get_status($this->process)['pid'] ?? 0);
    }

    public function kill(): void
    {
        proc_terminate($this->process, 9);
        $this->close();
    }

    public function stop(): void
    {
        $this->close();
    }

    private function close(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];
        if (is_resource($this->process)) {
            proc_close($this->process);
        }
    }
}

function opsRemove(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($path);
}

register_shutdown_function(static fn () => opsRemove(rtrim(ABSPATH, '/')));

T::run('Namen: nur a-z, 0-9 und Bindestrich, höchstens 63 Zeichen', static function (): void {
    foreach (['cron', 'mail-queue', 'update-install', 'a', str_repeat('a', 63)] as $name) {
        T::check(JobLock::isValidName($name), 'gültig: ' . $name);
    }
    foreach (['', '-cron', 'Cron', 'cron.lock', '../cron', 'cron/x', 'cron lock', str_repeat('a', 64), "cron\n"] as $name) {
        T::check(!JobLock::isValidName($name), 'ungültig: ' . json_encode($name));
        $thrown = false;
        try {
            JobLock::acquire($name);
        } catch (InvalidArgumentException) {
            $thrown = true;
        }
        T::check($thrown, 'acquire() lehnt ungültigen Namen ab: ' . json_encode($name));
    }
    T::same(rtrim(ABSPATH, '/') . '/cache/locks/backup.lock', JobLock::path('backup'), 'Standardpfad cache/locks/<name>.lock');
});

T::run('Im selben Prozess: zweites acquire belegt, release gibt frei, mehrfaches release harmlos', static function (): void {
    $lock = JobLock::acquire('backup', 120, 'cli:test');
    T::check($lock instanceof JobLock, 'erste Sperre genommen');
    T::check(JobLock::acquire('backup') === null, 'zweite Sperre auf denselben Namen ist belegt');
    T::check(JobLock::acquire('schema') instanceof JobLock, 'anderer Name ist unabhängig');
    T::check(JobLock::isHeld('backup'), 'isHeld() meldet die gehaltene Sperre');

    $holder = JobLock::holder('backup');
    T::check(is_array($holder), 'holder() liefert Angaben');
    T::same(getmypid(), $holder['pid'] ?? null, 'holder(): PID dieses Prozesses');
    T::same('cli:test', $holder['source'] ?? null, 'holder(): Quelle');
    T::same(120, $holder['ttl_seconds'] ?? null, 'holder(): Ablauf in Sekunden');
    T::check(($holder['started_at'] ?? 0) >= time() - 5, 'holder(): Startzeit gesetzt');
    T::same(false, $holder['overdue'] ?? null, 'holder(): nicht überfällig');
    T::same(false, $holder['legacy'] ?? null, 'holder(): keine 4.2-Datei');

    $lock->release();
    T::check($lock->isReleased(), 'isReleased() nach release()');
    $lock->release();
    T::same('', (string) file_get_contents(JobLock::path('backup')), 'freigegebene Sperrdatei ist leer (keine alte Quelle)');
    T::check(JobLock::holder('backup') === null, 'holder() nach release(): frei');

    $again = JobLock::acquire('backup');
    T::check($again instanceof JobLock, 'nach release() wieder nehmbar');
    unset($again);
    T::same('', (string) file_get_contents(JobLock::path('backup')), 'Destruktor leert die Sperrdatei wie release()');
    T::check(JobLock::acquire('backup') instanceof JobLock, 'Destruktor gibt die Sperre frei');
});

T::run('Quelle wird bereinigt und gekürzt, Ablauf begrenzt', static function (): void {
    $lock = JobLock::acquire('retention', 0, "admin:<script>alert(1)</script>\n" . str_repeat('x', 100));
    $holder = JobLock::holder('retention');
    $source = (string) ($holder['source'] ?? '');
    T::check(!str_contains($source, '<') && !str_contains($source, "\n"), 'keine Sonderzeichen in der Quelle', $source);
    T::check(strlen($source) <= 64, 'Quelle höchstens 64 Zeichen');
    T::same(1, $holder['ttl_seconds'] ?? null, 'Ablauf mindestens 1 Sekunde');
    $lock?->release();

    $lock = JobLock::acquire('retention', 10_000_000);
    T::same(604800, JobLock::holder('retention')['ttl_seconds'] ?? null, 'Ablauf höchstens 7 Tage');
    $lock?->release();
});

T::run('Überfällige Sperre bleibt gültig und wird als overdue gemeldet', static function (): void {
    $lock = JobLock::acquire('search-index', 1);
    $handle = fopen(JobLock::path('search-index'), 'r+');
    ftruncate($handle, 0);
    fwrite($handle, (string) json_encode(['name' => 'search-index', 'source' => 'cli', 'pid' => 1, 'host' => 'h', 'started_at' => time() - 100, 'ttl_seconds' => 10]));
    fclose($handle);
    $holder = JobLock::holder('search-index');
    T::same(true, $holder['overdue'] ?? null, 'overdue nach Ablauf');
    T::check(JobLock::acquire('search-index') === null, 'Ablauf bricht die Sperre nicht');
    $lock?->release();
});

T::run('Rechte: Verzeichnis 0775, neue Sperrdatei 0660 (Audit 4.3 OPS-01)', static function (): void {
    $old = umask(0022);
    try {
        opsRemove(JobLock::directory());
        $lock = JobLock::acquire('schema');
        T::same('0775', sprintf('%04o', fileperms(JobLock::directory()) & 0777), 'Sperrverzeichnis 0775');
        T::same('0660', sprintf('%04o', fileperms(JobLock::path('schema')) & 0777), 'Sperrdatei 0660');
        $lock?->release();
        // Aus 4.3.0/4.3.1 liegen Dateien mit 0664: Der Besitzer zieht sie beim nächsten acquire() nach.
        file_put_contents(JobLock::path('retention'), '');
        chmod(JobLock::path('retention'), 0664);
        JobLock::acquire('retention')?->release();
        clearstatcache();
        T::same('0660', sprintf('%04o', fileperms(JobLock::path('retention')) & 0777), 'bestehende Sperrdatei 0664 → 0660');
    } finally {
        umask($old);
    }
});

T::run('Audit 4.3 OPS-01: Symlink, harter Link und Nicht-Datei als Sperrdatei werden abgelehnt', static function (): void {
    $dir = JobLock::directory();
    @mkdir($dir, 0775, true);
    $victim = rtrim(ABSPATH, '/') . '/ops01-victim.txt';
    file_put_contents($victim, 'GEHEIM');
    $refused = static function (string $name): ?JobLockException {
        try {
            $lock = JobLock::acquire($name);
            $lock?->release();

            return null;
        } catch (JobLockException $e) {
            return $e;
        }
    };

    @unlink(JobLock::path('backup'));
    symlink($victim, JobLock::path('backup'));
    $e = $refused('backup');
    T::check($e !== null, 'Symlink: JobLockException (lock_unavailable)');
    T::same(JobLock::path('backup'), $e?->path(), 'Ausnahme nennt die Sperrdatei');
    T::same('GEHEIM', file_get_contents($victim), 'Ziel des Symlinks unverändert');
    T::check(JobLock::holder('backup') === null, 'holder() folgt keinem Symlink');
    unlink(JobLock::path('backup'));

    $target = rtrim(ABSPATH, '/') . '/ops01-neu.txt';
    @unlink(JobLock::path('schema'));
    symlink($target, JobLock::path('schema'));
    T::check($refused('schema') !== null, 'hängender Symlink: JobLockException');
    T::check(!file_exists($target), 'hängender Symlink: kein Ziel angelegt');
    unlink(JobLock::path('schema'));

    @unlink(JobLock::path('retention'));
    link($victim, JobLock::path('retention'));
    T::check($refused('retention') !== null, 'harter Link: JobLockException');
    T::same('GEHEIM', file_get_contents($victim), 'harter Link: Datei unverändert');
    unlink(JobLock::path('retention'));

    @unlink(JobLock::path('search-index'));
    mkdir(JobLock::path('search-index'));
    T::check($refused('search-index') !== null, 'Verzeichnis statt Datei: JobLockException');
    rmdir(JobLock::path('search-index'));

    // 4.2-Datei als Symlink wird weder geöffnet noch mitgehalten.
    $legacy = rtrim(ABSPATH, '/') . '/cache/.cron-run.lock';
    @unlink($legacy);
    symlink($victim, $legacy);
    $cron = JobLock::acquire('cron');
    T::check($cron instanceof JobLock, 'Symlink an Stelle der 4.2-Datei: Sperre trotzdem nehmbar');
    $cron?->release();
    T::same('GEHEIM', file_get_contents($victim), '4.2-Symlink: Ziel unverändert');
    unlink($legacy);

    $lock = JobLock::acquire('backup');
    T::check($lock instanceof JobLock, 'danach normale Sperre im Standardverzeichnis');
    $lock?->release();
    @unlink($victim);
});

T::run('Audit 4.3 OPS-01 (4.3.3): für alle beschreibbares Sperrverzeichnis wird gesichert oder abgelehnt', static function (): void {
    $ww = rtrim(ABSPATH, '/') . '/ww-locks';
    mkdir($ww);
    $perm = static function () use ($ww): string {
        clearstatcache();

        return sprintf('%04o', fileperms($ww) & 07777);
    };
    T::same(null, JobLock::directoryProblem($ww), '0775: unauffällig');
    T::same(null, JobLock::directoryProblem($ww . '/fehlt'), 'fehlendes Verzeichnis: kein Befund');
    chmod($ww, 0777);
    T::same('für alle beschreibbar (0777)', JobLock::directoryProblem($ww), 'directoryProblem() meldet o+w');
    T::same('acquired:' . $ww . '/backup.lock', OpsChild::once('acquire', 'backup', $ww), 'eigenes Verzeichnis 0777: Sperre genommen');
    T::same('0775', $perm(), 'eigenes Verzeichnis: o+w entzogen (0777 → 0775)');
    chmod($ww, 02777);
    T::same('acquired:' . $ww . '/backup.lock', OpsChild::once('acquire', 'backup', $ww), 'eigenes Verzeichnis 2777: Sperre genommen');
    T::same('2775', $perm(), 'setgid bleibt (2777 → 2775)');

    chmod($ww, 01777);
    T::same('für alle beschreibbar (1777)', JobLock::directoryProblem($ww), 'auch mit Sticky-Bit');
    T::same('unavailable:' . $ww . ':lock_dir_insecure', OpsChild::once('acquire', 'schema', $ww), 'Sticky-Bit: abgelehnt mit Grund lock_dir_insecure');
    T::same('1777', $perm(), 'Sticky-Bit: Rechte nie geändert');
    T::check(!file_exists($ww . '/schema.lock'), 'Sticky-Bit: keine Sperrdatei angelegt');

    // Im Elternprozess mit dem Standardverzeichnis.
    $default = JobLock::directory();
    @mkdir($default, 0775, true);
    chmod($default, 01777);
    $e = null;
    try {
        JobLock::acquire('schema')?->release();
    } catch (JobLockException $caught) {
        $e = $caught;
    } finally {
        chmod($default, 0775);
    }
    T::same([JobLockException::REASON_DIR_INSECURE, $default], [$e?->reason(), $e?->path()], 'acquire(): JobLockException mit Grund lock_dir_insecure und Verzeichnis');
    T::check(str_contains((string) $e?->advice(), 'chmod o-w') && str_contains((string) $e?->advice(), 'CMS_LOCK_ALLOW_WORLD_WRITABLE'), 'advice(): nennt chmod o-w und die Ausnahme', (string) $e?->advice());
    T::check(!str_contains((string) $e?->advice(), '777'), 'advice(): schlägt nie 777 vor');
    T::same([JobLockException::CODE, true], [(new JobLockException('t', '/x'))->reason(), str_contains((new JobLockException('t', '/x'))->advice(), 'Schreibrechte')], 'Standardgrund lock_unavailable, Hinweis „Schreibrechte“');

    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        chmod($ww, 0777);
        chown($ww, 65534);
        try {
            T::same('unavailable:' . $ww . ':lock_dir_insecure', OpsChild::once('acquire', 'schema', $ww), 'fremder Besitzer: abgelehnt');
            T::same('0777', $perm(), 'fremder Besitzer: Rechte nicht geändert');
        } finally {
            chown($ww, 0);
        }
    } else {
        T::info('nicht root: fremder Besitzer übersprungen');
    }

    chmod($ww, 0777);
    T::same('acquired:' . $ww . '/search-index.lock', OpsChild::once('acquire', 'search-index', $ww, 'allow-world-writable'), 'Ausnahme CMS_LOCK_ALLOW_WORLD_WRITABLE: Sperre genommen');
    T::same('0777', $perm(), 'Ausnahme: nichts geändert');
    chmod($ww, 01777);
    T::same('acquired:' . $ww . '/search-index.lock', OpsChild::once('acquire', 'search-index', $ww, 'allow-world-writable'), 'Ausnahme auch mit Sticky-Bit');

    // Cron-Lauf (Hauptweg für Betreiber): lock_unavailable mit Ursache in der Meldung, ohne 777-Empfehlung.
    $cron = json_decode(OpsChild::once('cron', 'hourly', $ww), true);
    T::same([false, 'lock_unavailable'], [$cron['success'] ?? null, $cron['error_code'] ?? null], 'Cron mit Sticky-Verzeichnis: lock_unavailable (Exit 1)');
    T::check(str_contains((string) ($cron['error'] ?? ''), 'für alle beschreibbar') && str_contains((string) ($cron['error'] ?? ''), 'chmod o-w'), 'Cron-Meldung nennt die Ursache', (string) ($cron['error'] ?? ''));
    chmod($ww, 0775);

    $root = dirname(__DIR__, 2) . '/CMS/';
    T::check(str_contains((string) file_get_contents($root . 'core/Cli/Commands/QueueRunCommand.php'), 'catch (JobLockException $e)'), 'queue:run fängt JobLockException');
    T::check(str_contains((string) file_get_contents($root . 'core/Cli/Commands/CommunityRecountCommand.php'), 'catch (JobLockException $e)'), 'community:recount fängt JobLockException');
    T::check(str_contains((string) file_get_contents($root . 'plugins/cms-importer/includes/class-importer.php'), 'catch (\\CMS\\Ops\\JobLockException $e)'), 'cms-importer step() fängt JobLockException');
    foreach (['core/Services/BackupService.php', 'core/DatabaseUpdateRunner.php', 'core/Services/UpdateService.php', 'admin/modules/system/MailSettingsModule.php', 'core/Cli/Commands/BackupCreateCommand.php', 'core/Cli/Commands/RetentionRunCommand.php', 'admin/modules/legal/DataRetentionModule.php'] as $file) {
        T::check(str_contains((string) file_get_contents($root . $file), '->advice()'), 'Meldung mit Ursache (advice): ' . $file);
    }
});

T::run('Anderer Prozess hält die Sperre; Freigabe bei Prozessende (SIGKILL)', static function (): void {
    $child = OpsChild::start('hold', 'backup');
    try {
        T::same('ready', $child->firstLine, 'Kindprozess hält backup');
        T::check(JobLock::acquire('backup') === null, 'acquire() im Elternprozess: belegt');
        $holder = JobLock::holder('backup');
        T::same($child->pid(), $holder['pid'] ?? null, 'holder() zeigt die PID des Kindprozesses');
        T::same('test:child', $holder['source'] ?? null, 'holder() zeigt die Quelle des Kindprozesses');
        T::same('busy', OpsChild::once('acquire', 'backup'), 'dritter Prozess: belegt');
    } finally {
        $child->kill();
    }

    T::check(JobLock::holder('backup') === null, 'nach SIGKILL: frei, ohne Aufräumen');
    $lock = JobLock::acquire('backup');
    T::check($lock instanceof JobLock, 'nach SIGKILL: wieder nehmbar');
    $lock?->release();
});

T::run('Übergang 4.2: alte Sperrdatei unter cache/ wird respektiert und mitgehalten', static function (): void {
    $legacy = OpsChild::start('hold-legacy', '.cron-run.lock');
    try {
        T::same('ready', $legacy->firstLine, '4.2-Prozess hält cache/.cron-run.lock');
        T::check(JobLock::acquire('cron') === null, 'acquire(cron): belegt durch die alte Datei');
        $holder = JobLock::holder('cron');
        T::same(true, $holder['legacy'] ?? null, 'holder(cron): legacy=true');
        T::same(0, $holder['pid'] ?? null, 'holder(cron): keine PID bekannt');
        $probe = fopen(JobLock::path('cron'), 'r');
        $newFree = flock($probe, LOCK_EX | LOCK_NB);
        if ($newFree) {
            flock($probe, LOCK_UN);
        }
        fclose($probe);
        T::check($newFree, 'neue Sperrdatei bleibt nach dem Fehlschlag frei (keine halbe Sperre)');
        $backup = JobLock::acquire('backup');
        T::check($backup instanceof JobLock, 'acquire(backup) ohne alte Datei unabhängig');
        $backup?->release();
    } finally {
        $legacy->stop();
    }

    $lock = JobLock::acquire('cron');
    T::check($lock instanceof JobLock, 'nach Ende des 4.2-Prozesses: nehmbar');
    T::same('busy', OpsChild::once('probe-legacy', '.cron-run.lock'), '4.2-Code sieht die alte Datei belegt');
    T::same('free', OpsChild::once('probe-legacy', '.cron-mail.lock'), 'andere alte Datei bleibt frei');
    $lock?->release();
    T::same('free', OpsChild::once('probe-legacy', '.cron-run.lock'), 'release() gibt auch die alte Datei frei');

    $mail = OpsChild::start('hold-legacy', '.cron-mail.lock');
    try {
        T::check(JobLock::acquire('mail-queue') === null, 'mail-queue: alte Datei .cron-mail.lock');
    } finally {
        $mail->stop();
    }
    $update = OpsChild::start('hold-legacy', '.update-install.lock');
    try {
        T::check(JobLock::acquire('update-install') === null, 'update-install: alte Datei .update-install.lock');
        T::check(JobLock::acquire('cron') instanceof JobLock, 'cron unabhängig von .update-install.lock');
    } finally {
        $update->stop();
    }
});

T::run('Neue Sperre im Kindprozess blockiert auch die alte Datei für 4.2-Code', static function (): void {
    $child = OpsChild::start('hold', 'mail-queue');
    try {
        T::same('ready', $child->firstLine, 'Kindprozess hält mail-queue');
        T::same('busy', OpsChild::once('probe-legacy', '.cron-mail.lock'), '4.2-Code sieht .cron-mail.lock belegt');
        T::same(false, JobLock::holder('mail-queue')['legacy'] ?? null, 'holder(): über die neue Datei erkannt');
    } finally {
        $child->stop();
    }
});

T::run('CMS_LOCK_PATH legt das Sperrverzeichnis fest', static function (): void {
    $custom = rtrim(ABSPATH, '/') . '/custom-locks/sub';
    $line = OpsChild::once('acquire', 'backup', $custom);
    T::same('acquired:' . $custom . '/backup.lock', $line, 'Sperre unter CMS_LOCK_PATH');
    T::check(is_file($custom . '/backup.lock'), 'Sperrdatei unter CMS_LOCK_PATH angelegt');
    T::check(!is_file(JobLock::directory() . '/backup.lock') || JobLock::directory() !== $custom, 'Standardverzeichnis unberührt');

    $holder = OpsChild::start('hold', 'backup', $custom);
    try {
        T::same('ready', $holder->firstLine, 'Kindprozess hält backup unter CMS_LOCK_PATH');
        T::same('busy', OpsChild::once('acquire', 'backup', $custom), 'gleiches CMS_LOCK_PATH: belegt');
    } finally {
        $holder->stop();
    }
});

T::run('Unbrauchbares Sperrverzeichnis: JobLockException mit Pfad', static function (): void {
    $blocker = rtrim(ABSPATH, '/') . '/not-a-dir';
    file_put_contents($blocker, 'x');
    T::same('unavailable:' . $blocker . '/locks', OpsChild::once('acquire', 'backup', $blocker . '/locks'), 'Verzeichnis nicht anlegbar');

    $exception = new JobLockException('test', '/x/y.lock');
    T::same('/x/y.lock', $exception->path(), 'path() liefert den betroffenen Pfad');
    T::same('lock_unavailable', JobLockException::CODE, 'Fehlercode lock_unavailable');
});

T::run('Cron-Runner: belegte Sperre ergibt lock_active, unbrauchbares Verzeichnis lock_unavailable', static function (): void {
    $child = OpsChild::start('hold', 'cron');
    try {
        T::same('ready', $child->firstLine, 'Kindprozess hält cron');
        $result = json_decode(OpsChild::once('cron', 'hourly'), true);
        T::same(false, $result['success'] ?? null, 'Admin-Lauf scheitert');
        T::same('lock_active', $result['error_code'] ?? null, 'Fehlercode lock_active');
    } finally {
        $child->stop();
    }

    $legacy = OpsChild::start('hold-legacy', '.cron-run.lock');
    try {
        $result = json_decode(OpsChild::once('cron', 'daily'), true);
        T::same('lock_active', $result['error_code'] ?? null, '4.2-Cron hält .cron-run.lock: lock_active');
    } finally {
        $legacy->stop();
    }

    $blocker = rtrim(ABSPATH, '/') . '/not-a-dir-cron';
    file_put_contents($blocker, 'x');
    $child = OpsChild::start('cron', 'hourly', $blocker . '/locks');
    $child->stop();
    $result = json_decode($child->firstLine, true);
    T::same('lock_unavailable', $result['error_code'] ?? null, 'Sperrverzeichnis nicht anlegbar: lock_unavailable');
});

/** Dienst ohne Konstruktor (kein Database::instance()): Die Sperre greift vor jeder Datenbankarbeit. */
function opsBare(string $class): object
{
    return (new ReflectionClass($class))->newInstanceWithoutConstructor();
}

T::run('W1.2: Backup, Wiederherstellung und Offsite-Wiederholung unter der Sperre backup', static function (): void {
    $child = OpsChild::start('hold', 'backup');
    try {
        T::same('ready', $child->firstLine, 'Kindprozess hält backup');
        $backup = opsBare(\CMS\Services\BackupService::class);
        foreach (['createFullBackup', 'createStandaloneDatabaseBackup'] as $method) {
            $result = $backup->{$method}();
            T::same([false, 'lock_active'], [$result['success'] ?? null, $result['error_code'] ?? null], "{$method}(): belegt → lock_active");
            T::check(str_contains((string) ($result['error'] ?? ''), 'läuft bereits seit'), "{$method}(): Meldung mit Startzeit", (string) ($result['error'] ?? ''));
        }
        $message = '';
        try {
            $backup->restoreBackup('full_backup_2026-01-01_00-00-00');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        T::check(str_contains($message, 'Ein Backup oder eine Wiederherstellung läuft bereits'), 'restoreBackup(): belegt → Abbruch vor jeder Änderung', $message);

        $offsite = opsBare(\CMS\Services\Backup\OffsiteBackupService::class);
        (new ReflectionProperty($offsite, 'settingsLoader'))->setValue($offsite, static fn (): array => ['enabled' => true]);
        T::same(['retried' => 0, 'uploaded' => 0, 'skipped' => 'lock_active'], $offsite->retryPending(), 'Offsite-Wiederholung: belegt → übersprungen');
        T::same($child->pid(), JobLock::holder('backup')['pid'] ?? null, 'die Sperre hält weiter der Kindprozess');
    } finally {
        $child->stop();
    }

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/BackupService.php');
    T::check(str_contains($source, '$rollbackBackup = $this->buildFullBackup($backupName);'), 'Rückfallsicherung der Wiederherstellung ohne zweite Sperre (sonst blockiert sie sich selbst)');
});

T::run('Audit 4.3 F7-1: Wiederherstellung nimmt zusätzlich die Sperre schema', static function (): void {
    $backup = opsBare(\CMS\Services\BackupService::class);
    $restore = static function () use ($backup): ?Throwable {
        try {
            $backup->restoreBackup('full_backup_2026-01-01_00-00-00');
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    };
    $child = OpsChild::start('hold', 'schema');
    try {
        T::same('ready', $child->firstLine, 'Kindprozess hält schema (Datenbank-Update läuft)');
        $e = $restore();
        T::same([\CMS\Services\BackupService::RESTORE_LOCK_ACTIVE, true], [$e?->getCode(), str_contains((string) $e?->getMessage(), 'Ein Datenbank-Update läuft bereits')], 'restoreBackup(): schema belegt → Code 75 vor jeder Änderung', (string) $e?->getMessage());
        T::same(null, JobLock::holder('backup'), 'Sperre backup wieder frei');
        T::same($child->pid(), JobLock::holder('schema')['pid'] ?? null, 'schema hält weiter der Kindprozess');
    } finally {
        $child->stop();
    }
    $e = $restore();
    T::check(str_contains((string) $e?->getMessage(), 'nicht gefunden'), 'schema frei: Wiederherstellung läuft bis zur Prüfung der Sicherung', (string) $e?->getMessage());
    T::check(!JobLock::isHeld('schema') && !JobLock::isHeld('backup'), 'beide Sperren nach dem Lauf frei (finally)');

    $child = OpsChild::start('hold', 'backup');
    try {
        $e = $restore();
        T::check(str_contains((string) $e?->getMessage(), 'Ein Backup oder eine Wiederherstellung läuft bereits'), 'backup belegt: Meldung zur Sicherung', (string) $e?->getMessage());
        T::same(false, JobLock::isHeld('schema'), 'backup belegt: schema wird nicht genommen (Reihenfolge backup → schema)');
    } finally {
        $child->stop();
    }

    $runner = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/DatabaseUpdateRunner.php');
    T::check(str_contains($runner, "'Eine Wiederherstellung' : 'Ein Datenbank-Update'"), 'DatabaseUpdateRunner nennt eine laufende Wiederherstellung');
    $command = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Cli/Commands/BackupRestoreCommand.php');
    T::check(str_contains($command, "'schema' => 'Ein Datenbank-Update'"), 'backup:restore prüft schema vor dem Wartungsmodus');
});

T::run('Audit 4.3 F7-2: automatische Migration und Diagnose-Reparatur nur unter der Sperre schema', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    // SQLite-Ersatz wie TESTS/security/migration-failures.php: settings echt, alle anderen Anweisungen nur aufgezeichnet.
    $pdo = new class ('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {
        /** @var list<string> */
        public array $executed = [];

        private static function sqlite(string $sql): string
        {
            return (string) preg_replace('/ON DUPLICATE KEY UPDATE .*$/s', 'ON CONFLICT(option_name) DO UPDATE SET option_value = excluded.option_value', $sql);
        }

        public function exec(string $statement): int|false
        {
            if (str_contains($statement, 'cms_settings') && preg_match('/^\s*(INSERT|UPDATE|DELETE|SELECT|CREATE TABLE cms_settings \()/i', $statement) === 1) {
                return parent::exec(self::sqlite($statement));
            }
            $this->executed[] = $statement;

            return 0;
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return parent::prepare(self::sqlite($query), $options);
        }
    };
    $pdo->exec('CREATE TABLE cms_settings (option_name TEXT PRIMARY KEY, option_value TEXT, autoload INTEGER)');
    // Stand des Codes (seit 4.3.6 v29): „nichts ausstehend“.
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('db_schema_version', '" . \CMS\MigrationManager::SCHEMA_VERSION . "', 0)");
    $db = new class ($pdo) extends \CMS\Database {
        public function __construct(private PDO $sqlite)
        {
        }

        public function getPdo(): PDO
        {
            return $this->sqlite;
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }

        public function tableExists(string $table): bool
        {
            return $table === 'cms_settings';
        }

        public function get_col(string $query, array $params = []): array
        {
            return ['cms_settings'];
        }

        public function get_results(string $query, array $params = []): array
        {
            return [];
        }

        public function get_var(string $query, array $params = []): mixed
        {
            $stmt = $this->sqlite->prepare($query);
            $stmt->execute(array_values($params));

            return $stmt->fetchColumn();
        }
    };
    $marker = static fn (): string => (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'db_schema_version'")->fetchColumn();
    $setMarker = static fn (string $v) => $pdo->exec("UPDATE cms_settings SET option_value = '{$v}' WHERE option_name = 'db_schema_version'");
    $schema = new \CMS\SchemaManager($db);
    $flags = [$schema->getFlagFile(), $schema->getRuntimeFlagFile()];
    $lockFile = JobLock::path('schema');
    $previousLog = ini_set('error_log', '/dev/null');
    try {
        // (1) Nichts ausstehend: kein Zugriff auf die Sperrdatei, keine DDL.
        JobLock::acquire('schema')?->release();
        touch($lockFile, time() - 1000);
        clearstatcache();
        $mtime = filemtime($lockFile);
        (new \CMS\MigrationManager($db))->run();
        foreach ($flags as $flag) {
            @mkdir(dirname($flag), 0775, true);
            file_put_contents($flag, 'x');
        }
        $schema->createTables();
        clearstatcache();
        T::same([[], $mtime], [$pdo->executed, filemtime($lockFile)], 'aktuell: run() und createTables() ohne Sperre und ohne DDL');
        foreach ($flags as $flag) {
            @unlink($flag);
        }

        // (2) Ein anderer Prozess hält schema (Datenbank-Update, Wiederherstellung): nichts migrieren.
        $setMarker('v27');
        $child = OpsChild::start('hold', 'schema');
        try {
            T::same('ready', $child->firstLine, 'Kindprozess hält schema');
            (new \CMS\MigrationManager($db))->run();
            T::same([[], 'v27'], [$pdo->executed, $marker()], 'Start-Migration bei belegter Sperre: übersprungen, Marke bleibt v27');
            try {
                $schema->createTables();
            } catch (Throwable) {
            }
            T::same([[], false], [$pdo->executed, is_file($flags[0])], 'createTables() bei belegter Sperre: keine DDL, keine Flag-Datei');
            $forced = new \CMS\MigrationManager($db);
            $forced->run(true);
            T::check(str_contains(implode(' ', $forced->failures()), 'läuft bereits'), 'erzwungener Lauf meldet „läuft bereits“', T::export($forced->failures()));
            T::check(str_contains(implode(' ', (new \CMS\MigrationManager($db))->repairTables()), 'läuft bereits'), 'repairTables() meldet „läuft bereits“');
            T::same([], $pdo->executed, 'keine Anweisung ausgeführt');
            T::same('skipped', OpsChild::once('migrate', 'auto'), 'dritter Prozess (Start-Migration): übersprungen');
            T::same('ran', OpsChild::once('migrate', 'auto', '', 'no-bootstrap-lock'), 'CMS_SCHEMA_BOOTSTRAP_LOCK = false: Start-Migration ohne Sperre (wie 4.3.2)');
            T::same('skipped', OpsChild::once('migrate', 'repair', '', 'no-bootstrap-lock'), 'CMS_SCHEMA_BOOTSTRAP_LOCK gilt nicht für Reparatur und Diagnose');
        } finally {
            $child->stop();
        }

        // (3) Sperre frei: migriert.
        (new \CMS\MigrationManager($db))->run();
        T::check(count($pdo->executed) > 100 && $marker() === \CMS\MigrationManager::SCHEMA_VERSION, 'Sperre frei: migriert (Marke v28)', (string) count($pdo->executed));
        T::same(null, JobLock::holder('schema'), 'Sperre danach frei');

        // (4) Wer schema schon hält (Datenbank-Update), migriert ohne sich auszusperren.
        $setMarker('v27');
        $lock = JobLock::acquire('schema');
        T::check(JobLock::isHeldHere('schema'), 'isHeldHere(): gehaltene Sperre');
        (new \CMS\MigrationManager($db))->run();
        T::same(\CMS\MigrationManager::SCHEMA_VERSION, $marker(), 'gehaltene Sperre: run() migriert');
        $lock?->release();
        T::same(false, JobLock::isHeldHere('schema'), 'isHeldHere() nach release()');
        $again = JobLock::acquire('schema');
        unset($again);
        T::same(false, JobLock::isHeldHere('schema'), 'isHeldHere() nach dem Destruktor');
    } finally {
        ini_set('error_log', (string) $previousLog);
        foreach ($flags as $flag) {
            @unlink($flag);
        }
    }

    // (5) Diagnose-Aktionen: Sperre vor jeder Änderung, Freigabe in finally.
    $module = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/admin/modules/system/SystemInfoModule.php');
    $create = substr($module, (int) strpos($module, 'public function createMissingTables()'), 2500);
    $repair = substr($module, (int) strpos($module, 'public function repairTables()'), 3500);
    T::check(strpos($create, "acquireSchemaLock('admin:create-tables')") < strpos($create, '$schema->clearFlag();') && str_contains($create, "} finally {\n            \$lock->release();"), 'Diagnose „Fehlende Tabellen erstellen“: Sperre vor clearFlag(), Freigabe in finally');
    T::check(strpos($repair, "acquireSchemaLock('admin:repair-tables')") < strpos($repair, 'CHECK TABLE') && str_contains($repair, "} finally {\n            \$lock->release();"), 'Diagnose „Tabellen reparieren“: Sperre vor CHECK TABLE, Freigabe in finally');
    // 4.3.4: Die Meldung baut der gemeinsame Helfer MigrationManager::acquireSchemaLockForAction() (aus dem Modul verlegt).
    T::check(str_contains($module, 'MigrationManager::acquireSchemaLockForAction(') && str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/MigrationManager.php'), "'error' => JobLock::busyMessage(self::LOCK_NAME, \$activity)"), 'Diagnose meldet die belegte Sperre');
    T::check(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/MigrationManager.php'), 'CMS_SCHEMA_BOOTSTRAP_LOCK'), 'Ausnahme CMS_SCHEMA_BOOTSTRAP_LOCK');
});

// 4.3.4 (Audit 4.3 Rest „REPAIR/OPTIMIZE“, NEW-UM-01): Tabellenwartung in Performance-Modul, Diagnose, SystemService und
// StatusService nur unter der Sperre schema. Belegt: Meldung „läuft bereits“, keine Anweisung an die Datenbank.
T::run('Audit 4.3 Rest: REPAIR/OPTIMIZE TABLE nur unter der Sperre schema (Performance, Diagnose, Dienste)', static function (): void {
    // Datenbank-Ersatz: zählt jeden Zugriff; ein Zugriff bricht mit „stub“ ab (kein echtes OPTIMIZE nötig).
    $db = new class extends \CMS\Database {
        public int $calls = 0;

        public function __construct()
        {
        }

        public function getConnection(): PDO
        {
            $this->calls++;
            throw new RuntimeException('stub');
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }

        public function get_results(string $query, array $params = []): array
        {
            $this->calls++;
            throw new RuntimeException('stub');
        }
    };
    $system = opsBare(\CMS\Services\SystemService::class);
    $status = opsBare(\CMS\Services\StatusService::class);
    foreach ([[$system, 'db'], [$status, 'db']] as [$object, $property]) {
        $reflection = new ReflectionProperty($object, $property);
        $reflection->setValue($object, $db);
    }
    $statusPrefix = new ReflectionProperty($status, 'prefix');
    $statusPrefix->setValue($status, 'cms_');

    $child = OpsChild::start('hold', 'schema');
    try {
        T::same('ready', $child->firstLine, 'Kindprozess hält schema (Datenbank-Update oder Wiederherstellung)');
        $busy = \CMS\MigrationManager::acquireSchemaLockForAction('admin:performance-optimize');
        T::same([false, 'lock_active'], [is_array($busy) ? ($busy['success'] ?? null) : 'JobLock', is_array($busy) ? ($busy['error_code'] ?? '') : ''], 'acquireSchemaLockForAction(): belegt → lock_active');
        T::check(is_array($busy) && str_contains((string) ($busy['error'] ?? ''), 'läuft bereits seit'), 'Meldung „läuft bereits seit …“', T::export($busy));
        foreach (['optimizeTables', 'repairTables'] as $method) {
            $message = '';
            try {
                $system->{$method}();
            } catch (RuntimeException $e) {
                $message = $e->getMessage();
            }
            T::check(str_contains($message, 'läuft bereits'), "SystemService::{$method}(): belegt → Ausnahme „läuft bereits“", $message);
        }
        foreach (['repairDatabase', 'cleanupOverhead'] as $method) {
            $result = $status->{$method}();
            T::same('lock_active', $result instanceof \CMS\WP_Error ? $result->get_error_code() : T::export($result), "StatusService::{$method}(): belegt → WP_Error lock_active");
        }
        T::same(0, $db->calls, 'belegt: kein Zugriff auf die Datenbank (kein REPAIR/OPTIMIZE)');
    } finally {
        $child->stop();
    }

    $lock = \CMS\MigrationManager::acquireSchemaLockForAction('admin:performance-optimize');
    T::check($lock instanceof JobLock, 'Sperre frei: acquireSchemaLockForAction() liefert die Sperre');
    T::check(JobLock::isHeldHere('schema'), 'Sperre gehalten');
    $message = '';
    try {
        $system->optimizeTables();
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }
    T::same('stub', $message, 'gehaltene Sperre (Admin-Aktion): SystemService arbeitet ohne zweiten Sperrversuch');
    $lock instanceof JobLock && $lock->release();
    foreach (['optimizeTables', 'repairTables'] as $method) {
        $message = '';
        try {
            $system->{$method}();
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        T::same(['stub', null], [$message, JobLock::holder('schema')], "SystemService::{$method}(): Sperre frei → läuft, danach wieder freigegeben");
    }
    $result = $status->repairDatabase();
    T::same(['repair_failed', null], [$result instanceof \CMS\WP_Error ? $result->get_error_code() : T::export($result), JobLock::holder('schema')], 'StatusService::repairDatabase(): Sperre frei → läuft (Ersatz-Datenbank meldet Fehler), danach wieder freigegeben');

    // Admin-Aktionen: Sperre vor Vorschau, Snapshot und OPTIMIZE/REPAIR, Freigabe in finally.
    $performance = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/admin/modules/seo/PerformanceModule.php');
    foreach ([['optimizeDatabase', 'admin:performance-optimize', 'optimizeTables($tables)'], ['repairDatabase', 'admin:performance-repair', 'repairTables()']] as [$method, $source, $call]) {
        $start = (int) strpos($performance, 'private function ' . $method . '(): array');
        $body = substr($performance, $start, (int) strpos($performance, "\n    private function ", $start + 10) - $start);
        $lockAt = strpos($body, "acquireSchemaLockForAction('{$source}')");
        T::check($lockAt !== false && $lockAt < strpos($body, 'getDatabaseMetrics()') && $lockAt < strpos($body, 'createDatabaseSnapshot(') && $lockAt < strpos($body, '$this->systemService->' . $call), "Performance {$method}(): Sperre vor Vorschau, Snapshot und {$call}");
        T::check(str_contains($body, "} finally {\n            \$lock->release();"), "Performance {$method}(): Freigabe in finally");
    }
    $module = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/admin/modules/system/SystemInfoModule.php');
    $optimize = substr($module, (int) strpos($module, 'public function optimizeDatabase()'), 2500);
    $lockAt = strpos($optimize, "acquireSchemaLock('admin:optimize-tables')");
    T::check($lockAt !== false && $lockAt < strpos($optimize, 'optimizeTables()') && str_contains($optimize, "} finally {\n            \$lock->release();"), 'Diagnose „Datenbank optimieren“: Sperre vor optimizeTables(), Freigabe in finally');
    T::check(str_contains($module, 'MigrationManager::acquireSchemaLockForAction('), 'Diagnose nutzt den gemeinsamen Helfer');
});

T::run('W1.2: Datenaufbewahrung unter der Sperre retention', static function (): void {
    $child = OpsChild::start('hold', 'retention');
    try {
        T::same('ready', $child->firstLine, 'Kindprozess hält retention');
        $retention = opsBare(\CMS\Services\DataRetentionService::class);
        T::same(null, $retention->runIfFree(), 'runIfFree(): belegt → null (Admin meldet „läuft bereits“)');
        T::same([], $retention->run(), 'run(): belegt → nichts gelöscht');
    } finally {
        $child->stop();
    }
    // Audit 4.3 CLI-07: Sperrdatei nicht anlegbar (an ihrer Stelle liegt ein Verzeichnis, wirkt auch als root) ist kein „läuft bereits“.
    $path = JobLock::path('retention');
    @unlink($path);
    mkdir($path);
    try {
        $retention = opsBare(\CMS\Services\DataRetentionService::class);
        $thrown = null;
        try {
            $retention->runIfFree();
        } catch (JobLockException $e) {
            $thrown = $e;
        }
        T::check($thrown instanceof JobLockException, 'runIfFree(): Sperrdatei nicht anlegbar → JobLockException statt null (nicht „läuft bereits“)');
        T::same([], $retention->run(), 'run(): Sperrdatei nicht anlegbar → nichts gelöscht, keine Ausnahme (Cron)');
    } finally {
        rmdir($path);
    }
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/DataRetentionService.php');
    T::check(str_contains($source, "\$lock = \$this->acquireRetentionLock('rule:' . \$key);"), 'runRule() nimmt dieselbe Sperre');
    $admin = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/admin/modules/legal/DataRetentionModule.php');
    T::check(str_contains($admin, '$result = $this->service->runIfFree();') && substr_count($admin, "__('retention.error.busy')") === 2, 'Admin: „Alle ausführen“ und Einzelregel melden die belegte Sperre');
    T::check(substr_count($admin, "__('retention.error.lock_unavailable')") === 2, 'Admin: „Alle ausführen“ und Einzelregel melden die nicht anlegbare Sperrdatei eigens (CLI-07)');
    foreach (['de', 'en'] as $lang) {
        T::check(str_contains((string) file_get_contents(dirname(__DIR__, 2) . "/CMS/lang/{$lang}.yaml"), '"retention.error.busy":'), "Übersetzung retention.error.busy ({$lang})");
        T::check(str_contains((string) file_get_contents(dirname(__DIR__, 2) . "/CMS/lang/{$lang}.yaml"), '"retention.error.lock_unavailable":'), "Übersetzung retention.error.lock_unavailable ({$lang})");
    }
});

T::run('W1.2: Update-Installation unter der Sperre update-install', static function (): void {
    $update = opsBare(\CMS\Services\UpdateService::class);
    $acquire = new ReflectionMethod($update, 'acquireInstallLock');
    $release = new ReflectionMethod($update, 'releaseInstallLock');

    $lock = $acquire->invoke($update);
    T::check($lock instanceof JobLock, 'frei: Sperre genommen');
    T::check(str_starts_with((string) (JobLock::holder('update-install')['source'] ?? ''), 'update:'), 'Quelle update:<sapi>');
    T::same('busy', OpsChild::once('probe-legacy', '.update-install.lock'), '4.2-Code sieht die alte Datei belegt');
    $release->invoke($update, $lock);
    T::check(JobLock::holder('update-install') === null, 'nach releaseInstallLock() frei');

    foreach (['hold' => 'update-install', 'hold-legacy' => '.update-install.lock'] as $mode => $name) {
        $child = OpsChild::start($mode, $name);
        try {
            $message = '';
            try {
                $acquire->invoke($update);
            } catch (RuntimeException $e) {
                $message = $e->getMessage();
            }
            T::same('Ein anderes Update wird bereits installiert.', $message, "belegt ({$mode}): bekannte Meldung wie in 4.2");
        } finally {
            $child->stop();
        }
    }
});

T::run('W1.2: Admin-Queue und Datenbank-Update nehmen ihre Sperren', static function (): void {
    $mail = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/admin/modules/system/MailSettingsModule.php');
    $lockAt = strpos($mail, "JobLock::acquire('mail-queue'");
    $runAt = strpos($mail, '$this->mailQueue->processDueJobs(');
    T::check($lockAt !== false && $runAt !== false && $lockAt < $runAt, '„Worker jetzt ausführen“: Sperre mail-queue vor processDueJobs()');
    T::check(str_contains($mail, "} finally {\n            \$lock->release();\n        }"), 'Sperre wird auch bei Fehler freigegeben');

    $runner = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/DatabaseUpdateRunner.php');
    $lockAt = strpos($runner, "JobLock::acquire('schema'");
    $repairAt = strpos($runner, '$failures = $this->db->repairTables();');
    T::check($lockAt !== false && $repairAt !== false && $lockAt < $repairAt, 'DatabaseUpdateRunner: Sperre schema vor der Migration');
    T::check(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/CMS/update.php'), "=== 'lock_active' ? 75 : 1"), 'update.php (Konsole): Exit 75 bei belegter Sperre');
});

T::run('Audit 4.3 OPS-13: Aufbewahrung entfernt alte, freie Sperrdateien', static function (): void {
    $old = time() - 40 * 86400;
    foreach (['cms-importer-1', 'cms-importer-2', 'cms-importer-3', 'schema'] as $name) {
        JobLock::acquire($name)?->release();
    }
    foreach (['cms-importer-1', 'cms-importer-2', 'schema'] as $name) {
        touch(JobLock::path($name), $old);
    }
    $dir = JobLock::directory();
    foreach (['opcache-reset.request', 'Fremd.lock', '.cron-run.lock'] as $file) {
        file_put_contents($dir . '/' . $file, '');
        touch($dir . '/' . $file, $old);
    }
    $child = OpsChild::start('hold', 'cms-importer-2');
    try {
        T::same('ready', $child->firstLine, 'Kindprozess hält cms-importer-2');
        touch(JobLock::path('cms-importer-2'), $old);
        T::same(2, JobLock::pruneFree(30 * 86400, true), 'Trockenlauf zählt nur freie, alte Sperrdateien');
        T::check(is_file(JobLock::path('cms-importer-1')) && is_file(JobLock::path('schema')), 'Trockenlauf löscht nichts');
        T::same(2, JobLock::pruneFree(30 * 86400), 'zwei freie, alte Sperrdateien entfernt');
        T::check(!is_file(JobLock::path('cms-importer-1')) && !is_file(JobLock::path('schema')), 'cms-importer-1 und schema entfernt');
        T::check(is_file(JobLock::path('cms-importer-2')) && (JobLock::holder('cms-importer-2')['pid'] ?? 0) === $child->pid(), 'gehaltene Sperre bleibt');
        T::check(is_file(JobLock::path('cms-importer-3')), 'junge Sperrdatei bleibt');
        foreach (['opcache-reset.request', 'Fremd.lock', '.cron-run.lock'] as $file) {
            T::check(is_file($dir . '/' . $file), 'fremde Datei bleibt: ' . $file);
        }
        T::same(0, JobLock::pruneFree(0), 'Frist 0: nichts');
    } finally {
        $child->stop();
    }
    $lock = JobLock::acquire('schema');
    T::check($lock instanceof JobLock && (JobLock::holder('schema')['pid'] ?? 0) === getmypid(), 'entfernte Sperre wird beim nächsten acquire() neu angelegt');
    $lock?->release();

    $isUnlinked = new ReflectionMethod(JobLock::class, 'isUnlinked');
    $probe = $dir . '/nlink-probe.lock';
    $handle = fopen($probe, 'c+');
    T::same(false, $isUnlinked->invoke(null, $handle), 'vorhandene Datei: nicht verwaist');
    unlink($probe);
    T::same(true, $isUnlinked->invoke(null, $handle), 'gelöschte, noch offene Datei: verwaist (acquire öffnet neu)');
    fclose($handle);

    T::same(30, CMS\Services\DataRetentionService::DEFAULT_RETENTION_DAYS['lock_files'] ?? null, 'Regel lock_files: 30 Tage');
    $retention = opsBare(CMS\Services\DataRetentionService::class);
    JobLock::acquire('cms-importer-9')?->release();
    touch(JobLock::path('cms-importer-9'), $old);
    T::same(1, (new ReflectionMethod($retention, 'countBuiltInDue'))->invoke($retention, 'lock_files', 30), 'Trockenlauf der Regel zählt die Datei');
    T::same(1, (new ReflectionMethod($retention, 'runBuiltInRule'))->invoke($retention, 'lock_files', 30), 'Regel entfernt die Datei');
    T::check(!is_file(JobLock::path('cms-importer-9')), 'Datei entfernt');
    foreach (['opcache-reset.request', 'Fremd.lock', '.cron-run.lock', 'cms-importer-3.lock'] as $file) {
        @unlink($dir . '/' . $file);
    }
});

T::run('Audit 4.3 OPS-13 (4.3.3): Aufbewahrung löscht nur Sperrdateien von 365CMS', static function (): void {
    $dir = JobLock::directory();
    $old = time() - 40 * 86400;
    // Vorher: alte freie Reste früherer Tests entfernen, damit die Summen unten genau stimmen.
    JobLock::pruneFree(86400);
    foreach (glob($dir . '/*.lock') ?: [] as $file) {
        if (filemtime($file) < time() - 86400 && JobLock::holder(basename($file, '.lock')) === null) {
            @unlink($file);
        }
    }
    $files = ['other-app', 'foreign-job', 'json-other', 'big', 'schema', 'cms-importer-77', 'ops-test-plugin-5', 'ops-test-unreg', 'ops-test-crash'];
    try {
        file_put_contents($dir . '/other-app.lock', "4711\n");
        file_put_contents($dir . '/foreign-job.lock', '');
        file_put_contents($dir . '/json-other.lock', (string) json_encode(['name' => 'anders', 'source' => '', 'pid' => 1, 'host' => 'h', 'started_at' => 1, 'ttl_seconds' => 1]));
        file_put_contents($dir . '/big.lock', str_repeat('x', 2000));
        JobLock::acquire('schema')?->release();
        JobLock::acquire('cms-importer-77')?->release();
        JobLock::registerName('ops-test-plugin-', true);
        JobLock::acquire('ops-test-plugin-5')?->release();
        JobLock::acquire('ops-test-unreg')?->release();
        // Abgebrochene Sperre: JSON-Inhalt bleibt liegen (Prozess beendet ohne release()).
        $crash = OpsChild::start('hold', 'ops-test-crash');
        T::same('ready', $crash->firstLine, 'Kindprozess hält ops-test-crash');
        $crash->kill();
        T::check(str_contains((string) file_get_contents(JobLock::path('ops-test-crash')), '"name":"ops-test-crash"'), 'abgebrochene Sperre: JSON-Inhalt liegt noch');
        foreach ($files as $name) {
            touch($dir . '/' . $name . '.lock', $old);
        }

        $dry = JobLock::pruneFreeReport(30 * 86400, true);
        $foreign = ['big.lock', 'foreign-job.lock', 'json-other.lock', 'ops-test-unreg.lock', 'other-app.lock'];
        $sorted = $dry['foreign'];
        sort($sorted);
        T::same($foreign, $sorted, 'Trockenlauf: fremde Dateien benannt');
        T::same(['removed' => 4, 'skipped_foreign' => 5], ['removed' => $dry['removed'], 'skipped_foreign' => $dry['skipped_foreign']], 'Trockenlauf: 4 eigene fällig, 5 fremde übersprungen');
        T::same(4, JobLock::pruneFree(30 * 86400), 'vier eigene Sperrdateien entfernt');
        foreach (['schema', 'cms-importer-77', 'ops-test-plugin-5', 'ops-test-crash'] as $name) {
            T::check(!is_file($dir . '/' . $name . '.lock'), 'entfernt: ' . $name . '.lock');
        }
        foreach (['other-app', 'foreign-job', 'json-other', 'big', 'ops-test-unreg'] as $name) {
            T::check(is_file($dir . '/' . $name . '.lock'), 'fremde Datei bleibt: ' . $name . '.lock');
        }
        T::same('4711', trim((string) file_get_contents($dir . '/other-app.lock')), 'Inhalt der fremden Datei unverändert');
        T::check(in_array('other-app.lock', JobLock::pruneFreeReport(30 * 86400)['foreign'], true), 'echter Lauf meldet die fremde Datei');

        $thrown = false;
        try {
            JobLock::registerName('Bad_', true);
        } catch (InvalidArgumentException) {
            $thrown = true;
        }
        T::check($thrown, 'registerName(): ungültiges Präfix abgelehnt');
        $thrown = false;
        try {
            JobLock::registerName('ohne-strich', true);
        } catch (InvalidArgumentException) {
            $thrown = true;
        }
        T::check($thrown, 'registerName(): Präfix muss auf „-“ enden');

        // Regel lock_files der Datenaufbewahrung: fremde Datei wird weder gezählt noch gelöscht.
        $retention = opsBare(CMS\Services\DataRetentionService::class);
        JobLock::acquire('cms-importer-78')?->release();
        touch(JobLock::path('cms-importer-78'), $old);
        touch($dir . '/other-app.lock', $old);
        T::same(1, (new ReflectionMethod($retention, 'countBuiltInDue'))->invoke($retention, 'lock_files', 30), 'Trockenlauf der Regel zählt nur die eigene Datei');
        T::same(1, (new ReflectionMethod($retention, 'runBuiltInRule'))->invoke($retention, 'lock_files', 30), 'Regel entfernt nur die eigene Datei');
        T::check(is_file($dir . '/other-app.lock') && !is_file(JobLock::path('cms-importer-78')), 'fremde Datei bleibt, eigene entfernt');

        // Drift: jeder feste Sperrname im Core ist bekannt.
        $known = (new ReflectionClassConstant(JobLock::class, 'KNOWN_NAMES'))->getValue();
        $names = ['cron', 'mail-queue', CMS\Services\Community\Service\CounterRecount::LOCK];
        $core = dirname(__DIR__, 2) . '/CMS/core';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($core, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match_all("/JobLock::acquire\\('([a-z0-9-]+)'/", (string) file_get_contents($file->getPathname()), $m) > 0) {
                array_push($names, ...$m[1]);
            }
        }
        T::same([], array_values(array_diff(array_unique($names), $known)), 'alle Core-Sperrnamen stehen in KNOWN_NAMES', T::export(array_unique($names)));
    } finally {
        foreach ([...$files, 'cms-importer-78'] as $name) {
            @unlink($dir . '/' . $name . '.lock');
        }
    }
});

T::run('W1.3: Preflight – freier Speicher 0,9 / 1,5 / 3 GB', static function (): void {
    $gb = 1073741824;
    $row = static fn (int|false $free): array => Preflight::diskRow(Preflight::diskRequirement(ABSPATH, $free));
    $pick = static fn (array $r): array => [$r['status'], $r['code']];
    T::same(['blocked', 'disk_low'], $pick($row((int) (0.9 * $gb))), '0,9 GB: blockiert');
    T::same(['warning', 'disk_warning'], $pick($row((int) (1.5 * $gb))), '1,5 GB: Hinweis');
    T::same(['ok', ''], $pick($row(3 * $gb)), '3 GB: ok');
    T::same(['blocked', 'warning', 'ok'], [$row($gb - 1)['status'], $row($gb)['status'], $row(2 * $gb)['status']], 'Grenzen: unter 1 GB blockiert, ab 2 GB ok');
    T::same(['warning', 'disk_warning'], $pick($row(false)), 'nicht ermittelbar: Hinweis');
    T::same(['1,5 GB', 'mind. 1,0 GB'], [$row((int) (1.5 * $gb))['current'], $row($gb)['required']], 'Anzeige wie auf der Update-Seite');
});

T::run('W1.3: Preflight – Erweiterungen und Bericht', static function (): void {
    $rows = Preflight::extensionRows([
        'zip' => ['label' => 'zip', 'required' => true, 'loaded' => false, 'instruction' => 'zip aktivieren.'],
        'gd' => ['label' => 'GD', 'required' => false, 'loaded' => false, 'instruction' => 'GD aktivieren.'],
        'json' => ['label' => 'json', 'required' => true, 'loaded' => true, 'instruction' => ''],
    ]);
    T::same(['blocked', 'warning', 'ok'], array_column($rows, 'status'), 'Pflicht fehlt / empfohlen fehlt / aktiv');
    T::same(['extension_missing', 'extension_recommended', ''], array_column($rows, 'code'), 'Codes der Erweiterungen');

    $report = new PreflightReport('test', [Preflight::maintenanceRow(false), ...$rows]);
    T::same([true, false], [$report->blocked(), $report->toArray()['ready']], 'fehlende Pflicht-Erweiterung blockiert');
    T::same(['PHP-Erweiterung: zip: zip aktivieren.'], $report->blockingMessages(), 'Sperrgrund „Bezeichnung: Anweisung“');
    T::same(['extension_missing', 'extension_recommended'], $report->codes(), 'Codes: sperrende zuerst, info ohne Code');
    $info = new PreflightReport('test', [Preflight::maintenanceRow(false)]);
    T::same([false, [], []], [$info->blocked(), $info->warnings(), $info->codes()], 'info sperrt und warnt nicht');

    $required = array_keys(array_filter(Preflight::extensionRequirements(), static fn (array $e): bool => $e['required']));
    T::same(['pdo', 'pdo_mysql', 'mbstring', 'json', 'zip', 'curl'], $required, 'Pflicht-Erweiterungen wie bis 4.2');
});

T::run('W1.3: Preflight – Profil status, Wartungssperre, Sicherung, Wartungsmodus', static function (): void {
    $status = Preflight::run('status');
    T::same(['php', 'path:cache', 'path:logs'], array_column($status->checks, 'key'), 'Profil status: PHP und Schreibrechte, ohne Datenbank');
    // Die PHP-Zeile hängt von der PHP-Version der Testumgebung ab und wird unten mit festen Werten geprüft.
    $withoutPhp = static fn (PreflightReport $r): array => array_values(array_diff($r->codes(), ['php_version']));
    T::same([], $withoutPhp($status), 'Profil status: Verzeichnisse in Ordnung');
    T::same(['blocked', 'php_version', 'ok'], [Preflight::phpRow('8.4.0')['status'], Preflight::phpRow('8.4.0')['code'], Preflight::phpRow('99.0.0')['status']], 'PHP unter dem Minimum blockiert');
    rename(ABSPATH . 'logs', ABSPATH . 'logs-weg');
    try {
        $missing = Preflight::run('status');
    } finally {
        rename(ABSPATH . 'logs-weg', ABSPATH . 'logs');
    }
    T::same(['path_not_writable'], $withoutPhp($missing), 'fehlendes logs/: blockiert');
    T::check(preg_grep('/^Logs: /', $missing->blockingMessages()) !== [], 'Sperrgrund nennt das Verzeichnis', T::export($missing->blockingMessages()));
    try {
        Preflight::run('unbekannt');
        T::check(false, 'unbekanntes Profil wird abgelehnt');
    } catch (InvalidArgumentException) {
        T::check(true, 'unbekanntes Profil wird abgelehnt');
    }

    $lock = ABSPATH . 'cache/.update.lock';
    T::same(0, Preflight::updateLockUntil($lock), 'ohne Datei keine Wartungssperre');
    file_put_contents($lock, (string) (time() + 300));
    $until = Preflight::updateLockUntil($lock);
    T::check($until > time(), 'gültige Wartungssperre erkannt');
    T::same(['blocked', 'update_in_progress'], [Preflight::updateLockRow($until)['status'], Preflight::updateLockRow($until)['code']], 'Wartungssperre blockiert');
    file_put_contents($lock, (string) (time() - 5));
    T::same(0, Preflight::updateLockUntil($lock), 'abgelaufene Sperre gilt nicht');
    file_put_contents($lock, '');
    T::check(Preflight::updateLockUntil($lock) > time() + 3500, 'leere Datei gilt 60 Minuten');
    file_put_contents($lock, (string) (time() + 86400));
    touch($lock, time() - 3601);
    T::same(0, Preflight::updateLockUntil($lock), 'höchstens 60 Minuten ab Änderungszeit');
    unlink($lock);
    T::same(['ok', ''], [Preflight::updateLockRow(0)['status'], Preflight::updateLockRow(0)['code']], 'keine Sperre: ok');

    // 4.3.4 (Audit 4.2 AP-09.3 INFO-4, NEW-UM-02): Zeile update_swap in general, update und schema.
    $swapRow = static function (string $profile): ?array {
        foreach (Preflight::run($profile)->checks as $row) {
            if ($row['key'] === 'update_swap') {
                return [$row['status'], $row['code']];
            }
        }

        return null;
    };
    foreach (['general', 'update', 'schema'] as $profile) {
        T::same(['ok', ''], $swapRow($profile), 'update_swap im Profil ' . $profile . ': ok ohne Journal und Reste');
    }
    T::same(null, $swapRow('status'), 'Profil status ohne update_swap');
    // Audit 4.3.6 UPD-01: gesicherte angepasste .htaccess (Profile general und update; update speist die Warnzentrale).
    T::same(['ok', ''], [Preflight::htaccessBackupRow([])['status'], Preflight::htaccessBackupRow([])['code']], 'htaccess_backup ohne Sicherung: ok');
    $bak = Preflight::htaccessBackupRow(['.htaccess.bak-4.3.5', '.htaccess.bak-4.3.4']);
    T::same(['warning', 'htaccess_customized', '.htaccess.bak-4.3.5'], [$bak['status'], $bak['code'], $bak['path']], 'htaccess_backup mit Sicherung: Hinweis mit neuester Datei');
    T::check(str_contains($bak['instruction'], 'RewriteBase') && str_contains($bak['instruction'], '.htaccess.bak-4.3.5'), 'Anleitung nennt Datei und Anpassungen');
    $rowOf = static function (string $profile, string $key): ?array {
        foreach (Preflight::run($profile)->checks as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }

        return null;
    };
    T::same('ok', $rowOf('update', 'htaccess_backup')['status'] ?? null, 'Profil update mit htaccess_backup (ohne Sicherung ok)');
    T::same('ok', $rowOf('general', 'htaccess_backup')['status'] ?? null, 'Profil general mit htaccess_backup');
    file_put_contents(ABSPATH . '.htaccess.bak-4.3.5', "RewriteBase /sub/\n");
    T::same(['warning', 'htaccess_customized'], [$rowOf('update', 'htaccess_backup')['status'] ?? null, $rowOf('update', 'htaccess_backup')['code'] ?? null], 'liegt .htaccess.bak-* im CMS-Root: Hinweis im Profil update (Warnzentrale)');
    unlink(ABSPATH . '.htaccess.bak-4.3.5');
    // Audit 4.3.6 UPD-04: Zeile cron_user nur in general (check); ohne Datenbank kein zusätzlicher Fehler.
    T::check($rowOf('general', 'cron_user') !== null && $rowOf('update', 'cron_user') === null, 'cron_user nur im Profil general');
    // 4.3.5: Sicherheits-Audit (Zeile „Reste abgebrochener Updates“) und Konsolenbefehl status (Feld update_leftovers).
    require_once dirname(__DIR__, 2) . '/CMS/admin/modules/security/SecurityAuditModule.php';
    require_once dirname(__DIR__, 2) . '/CMS/includes/functions/escaping.php'; // cms_truncate_text() für die Audit-Zeile
    $audit = static function (): array {
        $module = (new ReflectionClass(\SecurityAuditModule::class))->newInstanceWithoutConstructor();
        $check = (new ReflectionMethod($module, 'buildUpdateLeftoversCheck'))->invoke($module);

        return [$check['name'], $check['status'], $check['detail']];
    };
    $statusLeftovers = static function (): array {
        $command = new \CMS\Cli\Commands\StatusCommand();
        $found = (new ReflectionMethod($command, 'updateLeftovers'))->invoke($command);

        return [$found, (new ReflectionProperty($command, 'warnings'))->getValue($command)];
    };
    T::same(['Reste abgebrochener Updates', 'ok'], array_slice($audit(), 0, 2), 'Sicherheits-Audit ohne Journal und Reste: ok');
    T::same([[], []], $statusLeftovers(), 'status ohne Reste: keine Warnung');
    $auditSource = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/admin/modules/security/SecurityAuditModule.php');
    T::check(str_contains($auditSource, '$checks[] = $this->buildUpdateLeftoversCheck();'), 'Sicherheits-Audit enthält die Zeile „Reste abgebrochener Updates“');
    $statusSource = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Cli/Commands/StatusCommand.php');
    T::check(str_contains($statusSource, "\$data['update_leftovers'] = \$this->section(fn (): array => \$this->updateLeftovers());"), 'status gibt update_leftovers aus');
    $journal = ABSPATH . 'cache/.update-swap.json';
    file_put_contents($journal, '{"format":1}');
    foreach (['general', 'update', 'schema'] as $profile) {
        T::same(['blocked', 'update_interrupted'], $swapRow($profile), 'Tauschjournal blockiert Profil ' . $profile);
    }
    $interrupted = $audit();
    T::check($interrupted[1] === 'critical' && str_contains($interrupted[2], 'update-recover.php'), 'Sicherheits-Audit mit Tauschjournal: kritisch, nennt update-recover.php', T::export($interrupted));
    T::check(str_contains(implode(' ', Preflight::run('update')->blockingMessages()), 'update-recover.php'), 'Sperrgrund nennt update-recover.php');
    unlink($journal);
    $leftover = ABSPATH . 'plugins/365cms_upd_backup_0123456789abcdef';
    mkdir($leftover . '/demo', 0775, true);
    file_put_contents($leftover . '/demo/demo.php', 'x');
    T::same(['ok', ''], $swapRow('general'), 'frischer Rest (unter 6 Stunden): kein Hinweis');
    T::same('ok', $audit()[1], 'Sicherheits-Audit: frischer Rest ohne Hinweis');
    touch($leftover, time() - 7 * 3600);
    T::same(['warning', 'update_leftovers'], $swapRow('general'), 'Rest älter als 6 Stunden: Hinweis');
    $old = $audit();
    T::check($old[1] === 'warning' && str_contains($old[2], 'plugins/365cms_upd_backup_0123456789abcdef'), 'Sicherheits-Audit: Rest älter als 6 Stunden ist eine Warnung mit Namen', T::export($old));
    [$found, $warnings] = $statusLeftovers();
    T::same([['name' => 'plugins/365cms_upd_backup_0123456789abcdef', 'kind' => 'backup', 'age_hours' => 7, 'has_files' => true]], $found, 'status: update_leftovers nennt Rest, Art, Alter und Inhalt');
    T::check(count($warnings) === 1 && str_contains($warnings[0], '1 Arbeitsverzeichnis(se) abgebrochener Updates') && str_contains($warnings[0], '365cms_upd_backup_0123456789abcdef'), 'status: eine Warnung (Ampel mit --exit-on=warning)', T::export($warnings));
    mkdir(ABSPATH . 'plugins/365cms_upd_notes', 0775);
    touch(ABSPATH . 'plugins/365cms_upd_notes', time() - 7 * 3600);
    T::same(1, count(\CMS\Services\UpdateService::findUpdateWorkdirs()), 'nur Namen mit 16 Hex-Zeichen zählen');
    exec('rm -rf ' . escapeshellarg(ABSPATH . 'plugins'));
    T::same(['ok', ''], $swapRow('general'), 'nach dem Aufräumen: ok');
    T::same('ok', $audit()[1], 'Sicherheits-Audit nach dem Aufräumen: ok');

    $now = 1_800_000_000;
    $pick = static fn (array $r): array => [$r['status'], $r['code']];
    T::same(['warning', 'backup_missing'], $pick(Preflight::backupRow(0, $now)), 'keine Sicherung: Hinweis');
    T::same(['warning', 'backup_stale'], $pick(Preflight::backupRow($now - 86401, $now)), 'Sicherung älter als 24 h: Hinweis');
    T::same(['ok', ''], $pick(Preflight::backupRow($now - 3600, $now)), 'frische Sicherung: ok');
    T::same([['info', 'maintenance_off'], ['ok', '']], [$pick(Preflight::maintenanceRow(false)), $pick(Preflight::maintenanceRow(true))], 'Wartungsmodus aus: nur info (kein Dauerhinweis)');
});

T::run('Audit 4.3 OPS-07: check prüft Sperrverzeichnis, laufende Sperren, Dateisystem und Besitzer', static function (): void {
    $keys = array_column(Preflight::run('general')->checks, 'key');
    T::same(['locks', 'lock_running', 'lock_fs', 'owners'], array_values(array_intersect($keys, ['locks', 'lock_running', 'lock_fs', 'owners'])), 'Profil general: neue Zeilen in dieser Reihenfolge');
    T::check(array_search('locks', $keys, true) > array_search('path:assets', $keys, true), 'Sperrverzeichnis nach den Schreibrechten', T::export($keys));
    T::same(['php', 'path:cache', 'path:logs'], array_column(Preflight::run('status')->checks, 'key'), 'Profil status unverändert');
    $row = static fn (array $r): array => [$r['status'], $r['code']];

    $old = umask(0022);
    $d = rtrim(ABSPATH, '/') . '/ops07-locks';
    try {
        opsRemove($d);
        mkdir($d, 0775);
        chmod($d, 0775);
        file_put_contents($d . '/backup.lock', '');
        chmod($d . '/backup.lock', 0660);
        $ok = Preflight::lockDirectoryRow($d);
        T::same([['ok', ''], '0775, 1 Sperrdateien'], [$row($ok), $ok['current']], 'Verzeichnis 0775, Datei 0660: ok', T::export($ok));
        T::check(str_contains($ok['required'], '0660'), 'Vorgabe nennt 0660');
        chmod($d, 0755);
        $narrow = Preflight::lockDirectoryRow($d);
        T::check($row($narrow) === ['warning', 'lock_permissions'] && str_contains($narrow['current'], 'Verzeichnis 0755'), 'Verzeichnis ohne Gruppenschreibrecht: Hinweis', T::export($narrow));
        T::check(str_contains($narrow['instruction'], '0660') && !str_contains($narrow['instruction'], '0664'), 'Anleitung nennt 0660');
        chmod($d, 0777);
        $open = Preflight::lockDirectoryRow($d);
        T::check($row($open) === ['blocked', 'lock_dir_insecure'] && str_contains($open['current'], 'für alle beschreibbar (0777)'), 'Audit 4.3 OPS-01 (4.3.3): für alle beschreibbar blockiert', T::export($open));
        T::check(str_contains($open['instruction'], 'CMS_LOCK_ALLOW_WORLD_WRITABLE') && str_contains($open['instruction'], 'o-w') && !str_contains($open['instruction'], 'chmod 777'), 'Anleitung: o-w und Ausnahme', $open['instruction']);
        T::check(str_contains($open['required'], 'nie für alle beschreibbar'), 'Vorgabe nennt „nie für alle beschreibbar“');
        clearstatcache();
        T::same('0777', sprintf('%04o', fileperms($d) & 07777), 'check ändert nichts');
        $allowed = Preflight::lockDirectoryRow($d, true);
        T::check($row($allowed) === ['warning', 'lock_permissions'] && str_contains($allowed['current'], 'erlaubt über CMS_LOCK_ALLOW_WORLD_WRITABLE'), 'mit Ausnahme: Hinweis lock_permissions', T::export($allowed));
        chmod($d, 01777);
        T::same(['blocked', 'lock_dir_insecure'], $row(Preflight::lockDirectoryRow($d)), 'Sticky-Bit: ebenfalls blockiert');
        chmod($d, 0775);
        chmod($d . '/backup.lock', 0600);
        $file = Preflight::lockDirectoryRow($d);
        T::check($row($file) === ['warning', 'lock_permissions'] && str_contains($file['current'], 'ohne Gruppenschreibrecht: backup.lock'), 'Sperrdatei ohne Gruppenschreibrecht: Hinweis', T::export($file));
        chmod($d . '/backup.lock', 0660);
        $otherGid = function_exists('posix_getgid') ? (posix_getgid() === 0 ? 65534 : 0) : null;
        if ($otherGid !== null && @chgrp($d . '/backup.lock', $otherGid)) {
            clearstatcache();
            $group = Preflight::lockDirectoryRow($d);
            T::check(str_contains($group['current'], 'andere Gruppe: backup.lock'), 'Sperrdatei in anderer Gruppe: Hinweis', T::export($group));
            @chgrp($d . '/backup.lock', (int) filegroup($d));
        } else {
            T::info('Gruppenwechsel nicht möglich, Prüfung übersprungen');
        }
        $missing = Preflight::lockDirectoryRow($d . '/neu');
        T::check($row($missing) === ['ok', ''] && str_contains($missing['current'], 'angelegt'), 'fehlendes Verzeichnis unter beschreibbarem Elternteil: ok', T::export($missing));
        file_put_contents($d . '/datei', 'x');
        T::same(['blocked', 'lock_dir_unusable'], $row(Preflight::lockDirectoryRow($d . '/datei/locks')), 'Pfad unter einer Datei: blockiert');
        T::same(['blocked', 'lock_dir_unusable'], $row(Preflight::lockDirectoryRow($d . '/datei')), 'Datei statt Verzeichnis: blockiert');
        $unusableHint = Preflight::lockDirectoryRow($d . '/datei')['instruction'];
        T::check(str_contains($unusableHint, 'nur 365CMS nutzt') && str_contains($unusableHint, 'lock_files'), 'Audit 4.3 OPS-13: Hinweis verlangt ein Verzeichnis nur für 365CMS', $unusableHint);
    } finally {
        umask($old);
        opsRemove($d);
    }

    $lock = JobLock::acquire('search-index', 1);
    $handle = fopen(JobLock::path('search-index'), 'r+');
    ftruncate($handle, 0);
    fwrite($handle, (string) json_encode(['name' => 'search-index', 'source' => 'cli', 'pid' => 4711, 'host' => 'web1', 'started_at' => time() - 100, 'ttl_seconds' => 10]));
    fclose($handle);
    $running = Preflight::lockRunningRow();
    T::check($row($running) === ['warning', 'lock_overdue'] && str_contains($running['current'], 'search-index seit ') && str_contains($running['current'], '(PID 4711, Host web1)'), 'überfällige Sperre: Hinweis lock_overdue', T::export($running));
    // Audit 4.3 OPS-07 (4.3.3): heldLocks() für den Alarm ops.lock_overdue:<name>.
    $held = JobLock::heldLocks();
    T::same([['search-index', true, 4711]], array_map(static fn (array $h): array => [$h['name'], $h['overdue'], $h['pid']], (array) $held), 'heldLocks(): die gehaltene, überfällige Sperre');
    $lock?->release();
    T::same([], JobLock::heldLocks(), 'heldLocks(): nach release() keine');
    T::same('[]', OpsChild::once('held-locks', '-', rtrim(ABSPATH, '/') . '/held-fehlt'), 'heldLocks(): fehlendes Sperrverzeichnis → [] (Kindprozess mit CMS_LOCK_PATH)');
    T::check(!is_dir(rtrim(ABSPATH, '/') . '/held-fehlt'), 'heldLocks() legt kein Verzeichnis an');
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        $dir = JobLock::directory();
        chmod($dir, 0);
        try {
            T::same(null, JobLock::heldLocks(), 'heldLocks(): Verzeichnis nicht lesbar → null (nichts entwarnen)');
        } finally {
            chmod($dir, 0775);
        }
    } else {
        T::info('root: nicht lesbares Sperrverzeichnis übersprungen');
    }
    $free = Preflight::lockRunningRow();
    T::same([['ok', ''], 'keine'], [$row($free), $free['current']], 'nach release(): keine laufende Sperre');
    $backup = JobLock::acquire('backup', 3600);
    T::check(str_contains(Preflight::lockRunningRow()['current'], 'backup seit '), 'laufende, nicht überfällige Sperre: ok mit Name');
    $backup?->release();

    $base = (string) realpath(rtrim(ABSPATH, '/'));
    $locks = $base . '/cache/locks';
    $nfs = "rootfs / ext4 rw 0 0\nsrv:/x {$base}/cache nfs4 rw 0 0\n";
    $fs = Preflight::lockFilesystemRow($locks, $nfs);
    T::check($row($fs) === ['warning', 'lock_on_network_fs'] && str_contains($fs['current'], 'nfs4 (' . $base . '/cache)'), 'Sperrverzeichnis auf NFS: Hinweis', T::export($fs));
    T::check(str_contains($fs['instruction'], 'CMS_LOCK_PATH'), 'Hinweis empfiehlt CMS_LOCK_PATH');
    T::check(str_contains($fs['instruction'], 'nur 365CMS gehört') && str_contains($fs['instruction'], '/run/lock'), 'Audit 4.3 OPS-13: Hinweis verlangt ein Verzeichnis nur für 365CMS', $fs['instruction']);
    T::same(['ok', 'tmpfs'], [Preflight::lockFilesystemRow($locks, $nfs . "tmpfs {$base}/cache tmpfs rw 0 0\n")['status'], Preflight::lockFilesystemRow($locks, $nfs . "tmpfs {$base}/cache tmpfs rw 0 0\n")['current']], 'darübergelegter Mount gewinnt');
    T::same('ok', Preflight::lockFilesystemRow($locks, "rootfs / ext4 rw 0 0\nsrv:/x {$base}/cachefoo nfs rw 0 0\n")['status'], 'Präfix ohne Trenner trifft nicht');
    $spaced = $base . '/mit leer';
    T::same('cifs', explode(' ', Preflight::lockFilesystemRow($spaced . '/locks', "rootfs / ext4 rw 0 0\n//nas/x " . str_replace(' ', '\\040', $spaced) . " cifs rw 0 0\n")['current'])[0], 'Oktal-Escape im Mountpunkt dekodiert');
    T::same(['info', '', 'nicht ermittelbar'], [Preflight::lockFilesystemRow($locks, false)['status'], Preflight::lockFilesystemRow($locks, false)['code'], Preflight::lockFilesystemRow($locks, false)['current']], 'ohne /proc/mounts: info');
    @mkdir($base . '/nfs-ziel');
    @symlink($base . '/nfs-ziel', $base . '/nfs-link');
    T::same('lock_on_network_fs', Preflight::lockFilesystemRow($base . '/nfs-link/locks', "rootfs / ext4 rw 0 0\nsrv:/x {$base}/nfs-ziel nfs rw 0 0\n")['code'], 'Symlink wird über den existierenden Vorfahren aufgelöst');
    @unlink($base . '/nfs-link');
    @rmdir($base . '/nfs-ziel');

    $owners = ['cache' => ['path' => '/x/cache', 'uid' => 0, 'name' => 'root'], 'uploads' => ['path' => '/x/uploads', 'uid' => 33, 'name' => 'www-data'], 'backups' => ['path' => '/x/backups', 'uid' => null, 'name' => '']];
    $rootOwned = Preflight::ownerRow($owners, 33);
    T::same(['info', '', 'cache: root, uploads: www-data, backups: fehlt', '/x/cache'], [$rootOwned['status'], $rootOwned['code'], $rootOwned['current'], $rootOwned['path']], 'root-eigenes Verzeichnis: nur gemeldet (info), keine Warnung');
    T::same(['ok', ''], $row(Preflight::ownerRow($owners, 0)), 'Prozess als root: ok');
    T::same('ok', Preflight::ownerRow(['cache' => ['path' => '/x/cache', 'uid' => 33, 'name' => 'www-data']], 33)['status'], 'alle www-data: ok');
    T::same('info', Preflight::ownerRow([])['status'], 'nicht ermittelbar: info');
    T::same(['cache', 'uploads', 'backups'], array_keys(Preflight::ownerRequirements()), 'Besitzer von cache, uploads und Sicherungen');
    T::check(!in_array('warning', array_column(array_filter(Preflight::run('general')->checks, static fn (array $r): bool => $r['key'] === 'owners'), 'status'), true), 'owners warnt nie');
});

T::run('Audit 4.3 OPS-08: gescheiterte Einzelprüfung steht im Log-Kanal preflight', static function (): void {
    // Die Suite setzt LOG_LEVEL auf emergency; für diesen Block das Mindest-Level des Loggers anheben.
    $logger = CMS\Logger::instance();
    $prop = new ReflectionProperty(CMS\Logger::class, 'minLevel');
    $before = $prop->getValue($logger);
    $prop->setValue($logger, 'warning');
    $file = LOG_PATH . 'preflight-' . date('Y-m-d') . '.log';
    @unlink($file);
    try {
        Preflight::run('status');
        T::check(!is_file($file), 'ohne gescheiterte Prüfung kein Eintrag');
        $report = Preflight::run('general');
        $failed = array_values(array_filter($report->checks, static fn (array $r): bool => $r['code'] === 'check_failed'));
        T::same(['schema'], array_column($failed, 'key'), 'Vorbedingung: Schema-Prüfung scheitert ohne Datenbank');
        T::same('warning', $failed[0]['status'] ?? null, 'gescheiterte Prüfung bleibt ein Hinweis');
        T::check(str_contains($failed[0]['instruction'] ?? '', 'Log-Kanal preflight'), 'Hinweis nennt den Kanal');
        $log = (string) @file_get_contents($file);
        T::check(str_contains($log, '[WARNING] [preflight]') && str_contains($log, '"check":"schema"') && str_contains($log, '"profile":"general"'), 'Ausnahme protokolliert', $log);
        T::check(str_contains($log, 'Exception: Error: ') && str_contains($log, 'Database.php:'), 'Klasse und Fundstelle der Ausnahme im Log', $log);
        T::same(1, substr_count($log, '[preflight]'), 'genau ein Eintrag je gescheiterter Prüfung');
    } finally {
        $prop->setValue($logger, $before);
        @unlink($file);
    }
});

T::run('W1.3: Paketprüfung und Einbindung in Admin und UpdateService', static function (): void {
    $verifier = new UpdateSignatureVerifier([]);
    $payload = ['update_available' => true, 'latest_version' => '9.9.9', 'sha256' => str_repeat('a', 64), 'signatures' => []];
    $core = Preflight::component('core', $payload, [], $verifier, [], time());
    T::same([true, ['package_signature', 'backup']], [$core['ready'], array_column($core['checks'], 'key')], 'Core-Update: Signatur- und Sicherungszeile, freigegeben');
    $noBackup = Preflight::component('core', $payload, [], $verifier, [], 0);
    T::same([true, 'backup_missing'], [$noBackup['ready'], $noBackup['checks'][1]['code'] ?? ''], 'ohne Sicherung: Hinweis, sperrt nicht');
    T::same([], Preflight::component('core', ['update_available' => false] + $payload, [], $verifier, [], 0)['checks'], 'ohne verfügbares Update keine Zeilen');

    $php = Preflight::component('plugin', ['requires_php' => '99.0.0'], [], null, []);
    T::check(!$php['ready'] && str_contains(implode(' ', $php['blocking_messages']), 'PHP'), 'Paket verlangt neueres PHP: gesperrt');
    $global = Preflight::component('theme', [], ['Cache: Schreibrechte vergeben.'], null, []);
    T::same([false, ['Cache: Schreibrechte vergeben.']], [$global['ready'], $global['blocking_messages']], 'globale Sperrgründe gelten für jedes Paket');
    $target = Preflight::component('plugin', [], [], null, [Preflight::pathRequirement('Plugin-Verzeichnis', ABSPATH . 'fehlt', 'Verzeichnis anlegen.')]);
    T::same([false, ['Plugin-Verzeichnis: Verzeichnis anlegen.']], [$target['ready'], $target['blocking_messages']], 'fehlendes Zielverzeichnis sperrt');
    T::check(!array_key_exists('path', $target['checks'][0] ?? []), 'Paketzeilen ohne Pfad (wie bis 4.2)');

    $module = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/admin/modules/system/UpdatesModule.php');
    T::check(str_contains($module, "Preflight::run('update')") && str_contains($module, "'global' => \$global->toArray(),"), 'Update-Seite nutzt Preflight::run(update)');
    T::check(!str_contains($module, "'PHP-Erweiterung: '") && !str_contains($module, 'function buildComponentPreflight'), 'keine eigenen Prüfungen mehr im Update-Modul');
    $service = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/UpdateService.php');
    T::check(str_contains($service, 'Preflight::extensionRequirements()') && str_contains($service, 'Preflight::diskRequirement('), 'UpdateService nutzt dieselben Prüfungen');
});

T::run('W1.4: Redactor entfernt Secrets und Personenbezug', static function (): void {
    $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJlLXRlc3Q';
    $secrets = ['Smtp-Geheim-17', 'AKIAEXAMPLEKEY01', 'wJalrXUtnFEMIK7MDENG', 'cron-token-4711', $jwt, 'Db-Pass-99', 'max@example.de', '192.168.1.20', '2001:db8::7'];
    $input = [
        'smtp_password' => 'Smtp-Geheim-17',
        'offsite' => ['access_key' => 'AKIAEXAMPLEKEY01', 'secretKey' => 'wJalrXUtnFEMIK7MDENG', 'bucket' => 'sicherung'],
        'url' => 'https://cms.example.test/cron.php?task=all&token=cron-token-4711',
        'note' => 'Authorization: Bearer ' . $jwt,
        'dsn_text' => 'mysql:host=db;dbname=cms;password=Db-Pass-99',
        'contact' => 'Antwort an max@example.de von 192.168.1.20 bzw. 2001:db8::7.',
        'exception' => new RuntimeException('password=Db-Pass-99'),
        'version' => 'MariaDB 10.11.6, Lauf 12:30:45, Version 4.3.0',
        'count' => 3,
    ];
    $json = (string) json_encode(Redactor::redact($input), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    foreach ($secrets as $secret) {
        T::check(!str_contains($json, $secret), 'entfernt: ' . substr($secret, 0, 12) . '…', $json);
    }
    $out = Redactor::redact($input);
    T::same('sicherung', $out['offsite']['bucket'], 'harmlose Werte bleiben');
    T::same('MariaDB 10.11.6, Lauf 12:30:45, Version 4.3.0', $out['version'], 'Versionen und Uhrzeiten sind keine IP-Adressen');
    T::same(['RuntimeException', 3], [$out['exception'], $out['count']], 'Ausnahme nur als Klassenname, Zahlen unverändert');
    T::same('Token [entfernt] gültig', Redactor::redactText('Token ' . $jwt . ' gültig'), 'JWT auch ohne Bearer');
    T::same('https://[entfernt]@example.test/', Redactor::redactText('https://user:pa55@example.test/'), 'Zugangsdaten in URLs');
    T::same('[entfernt] danach', Redactor::redactText("-----BEGIN PRIVATE KEY-----\nMIIabc\n-----END PRIVATE KEY----- danach"), 'PEM-Block');
    T::same(['[entfernt]', '[entfernt]', 'zip', 3], array_values(array_intersect_key(Redactor::redact(['client_ip' => '1', 'user_agent' => 'x', 'description' => 'zip', 'mail_queue' => 3]), array_flip(['client_ip', 'user_agent', 'description', 'mail_queue']))), 'Schlüssel mit Personenbezug, ohne Fehltreffer bei description/mail_queue');
    T::same(['per_address_attempts_kept' => 3, 'ip_attempts' => '[entfernt]', 'ip' => '[entfernt]'], Redactor::redact(['per_address_attempts_kept' => 3, 'ip_attempts' => '203.0.113.66', 'ip' => '203.0.113.66']), 'Zählwert per_address_attempts_kept von user:unlock bleibt ohne Ausnahme im Redactor lesbar (Audit 4.3 CLI-04), ip-Schlüssel nicht');
    T::same(['[entfernt]', '[entfernt]'], array_values(Redactor::redact(['ip_attempts_kept' => 3, 'remote_addr_count' => 1])), 'Audit 4.3 CLI-04: keine Ausnahme mehr für Zählwerte mit ip-Teil im Schlüssel');
    $deep = ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => ['g' => ['h' => ['i' => 'tief']]]]]]]]];
    T::check(!str_contains((string) json_encode(Redactor::redact($deep)), 'tief'), 'Verschachtelung begrenzt');
});

T::run('Audit 4.3 OPS-02: Redactor und Logger maskieren Zugangsdaten mit denselben Mustern', static function (): void {
    $pairs = [
        'db_password=Geheim-1 weiter' => ['db_password=[entfernt] weiter', 'Geheim-1'],
        'client_secret=Geheim-2 weiter' => ['client_secret=[entfernt] weiter', 'Geheim-2'],
        'https://api.example.test/x?access_token=Geheim-3&a=1' => ['https://api.example.test/x?access_token=[entfernt]&a=1', 'Geheim-3'],
        '{"client_secret":"Geheim-4","db_password":"Geheim-5","x":1}' => ['{"client_secret":"[entfernt]","db_password":"[entfernt]","x":1}', 'Geheim-4'],
        '{\"password\":\"Geheim-6\"}' => ['{\"password\":\"[entfernt]\"}', 'Geheim-6'],
        'access_token: Geheim-10' => ['access_token: [entfernt]', 'Geheim-10'],
        'Authorization: Basic dXNlcjpHZWhlaW0tNw==' => ['Authorization: Basic [entfernt]', 'dXNlcjpHZWhlaW0tNw'],
        'Proxy-Authorization: Basic dXNlcjpHZWhlaW0tNw==' => ['Proxy-Authorization: Basic [entfernt]', 'dXNlcjpHZWhlaW0tNw'],
        'redis://:Geheim-8@cache.local:6379/0' => ['redis://[entfernt]@cache.local:6379/0', 'Geheim-8'],
        'redis://:Geheim-8@redis:6379' => ['redis://[entfernt]@redis:6379', 'Geheim-8'],
        "password='Geheim 13'" => ["password='[entfernt]'", 'Geheim'],
        'DB_PASSWORD="Geheim 14"' => ['DB_PASSWORD="[entfernt]"', 'Geheim'],
        'privateKey: Geheim-15' => ['privateKey: [entfernt]', 'Geheim-15'],
    ];
    foreach ($pairs as $input => [$expected, $secret]) {
        T::same($expected, Redactor::redactText($input), 'Redactor: ' . $input);
        $logged = CMS\Logger::maskCredentialsInText($input);
        T::check(!str_contains($logged, $secret), 'Logger: ' . $input, $logged);
    }
    T::same('redis://***@redis:6379', CMS\Logger::maskCredentialsInText('redis://:Geheim-8@redis:6379'), 'Logger: URL-Zugangsdaten ohne Benutzer, Host bleibt');
    foreach (['token_endpoint=https://login.microsoftonline.com/x/oauth2/v2.0/token', 'token_count=5 tokenizer=x mail_queue=3', 'Die Authorization ist fehlgeschlagen.', 'Basic-Paket gebucht', 'MariaDB 10.11.6, Lauf 12:30:45, Version 4.3.0', 'https://example.test:8443/pfad'] as $plain) {
        T::same($plain, Redactor::redactText($plain), 'Redactor unverändert: ' . $plain);
        T::same($plain, CMS\Logger::maskCredentialsInText($plain), 'Logger unverändert: ' . $plain);
    }
    T::same('ssh://git@github.com/x', CMS\Logger::maskCredentialsInText('ssh://git@github.com/x'), 'Logger: URL ohne Passwort bleibt');
    $once = Redactor::redactText('mysql:host=db;dbname=cms;password=Db-Pass-99');
    T::same('mysql:host=db;dbname=cms;password=[entfernt]', $once, 'DSN: Passwort entfernt');
    T::same($once, Redactor::redactText($once), 'Redactor ist idempotent ([entfernt] bleibt)');
    T::same('Authorization: Basic ***', CMS\Logger::maskCredentialsInText('Authorization: Basic ***'), 'Logger ist idempotent');
    $audit = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/AuditLogger.php');
    T::check(str_contains($audit, 'return Logger::maskCredentialsInText($value);'), 'AuditLogger nutzt dieselben Muster');
});

T::run('Audit 4.3.6 UPD-05: Freitext-Maskierung deckt kurze Namen, Kopfzeilen, define() und Token-Formate ab', static function (): void {
    $pairs = [
        'smtp_pass=Geheim-21 weiter' => ['smtp_pass=[entfernt] weiter', 'Geheim-21'],
        'DB_PASS=Geheim-22' => ['DB_PASS=[entfernt]', 'Geheim-22'],
        "define('DB_PASS', 'Geheim-23');" => ["define('DB_PASS', '[entfernt]');", 'Geheim-23'],
        'define("CMS_ENCRYPTION_KEY","base64:Geheim-24")' => ['define("CMS_ENCRYPTION_KEY","[entfernt]")', 'Geheim-24'],
        'pwd: Geheim-25' => ['pwd: [entfernt]', 'Geheim-25'],
        'Cookie: PHPSESSID=Geheim-26; theme=Geheim-26b' => ['Cookie: [entfernt]', 'Geheim-26'],
        'Set-Cookie: sid=Geheim-27; Path=/; HttpOnly' => ['Set-Cookie: [entfernt]', 'Geheim-27'],
        'Stripe-Schlüssel sk_live_51HGeheim28abcdef im Text' => ['Stripe-Schlüssel [entfernt] im Text', 'Geheim28'],
        'rk_test_Geheim29abcdefgh' => ['[entfernt]', 'Geheim29'],
        'Webhook-Secret whsec_Geheim30abcdefgh' => ['Webhook-Secret [entfernt]', 'Geheim30'],
        'Zugang AKIAIOSFODNN7GEHEIM1 aktiv' => ['Zugang [entfernt] aktiv', 'AKIAIOSFODNN7GEHEIM1'],
        'Slack xoxb-1234-Geheim31abc' => ['Slack [entfernt]', 'Geheim31'],
        'otp=123456' => ['otp=[entfernt]', '123456'],
        'hmac=abcdef0123Geheim' => ['hmac=[entfernt]', 'abcdef0123Geheim'],
        '{"pass":"Geheim-32","x":1}' => ['{"pass":"[entfernt]","x":1}', 'Geheim-32'],
        'POST https://hooks.slack.com/services/T000/B000/Geheim33 fehlgeschlagen' => ['POST https://hooks.slack.com/services/[entfernt] fehlgeschlagen', 'Geheim33'],
        'X-Webhook-Signature: t=1700000000,v1=Geheim34' => ['X-Webhook-Signature: [entfernt]', 'Geheim34'],
        'X-Hub-Signature-256: sha256=Geheim35' => ['X-Hub-Signature-256: [entfernt]', 'Geheim35'],
        'api_key Hunter2' => ['api_key [entfernt]', 'Hunter2'],
    ];
    foreach ($pairs as $input => [$expected, $secret]) {
        T::same($expected, Redactor::redactText($input), 'Redactor: ' . $input);
        $logged = CMS\Logger::maskCredentialsInText($input);
        T::check(!str_contains($logged, $secret), 'Logger: ' . $input, $logged);
        T::same($logged, CMS\Logger::maskCredentialsInText($logged), 'Logger idempotent: ' . $input);
    }
    foreach (['bypass=aktiv compass: nord', "define('DB_NAME', 'cms')", 'cache_key abc setting_key xyz', 'Passwort-Richtlinie geändert', 'sk_live ohne Wert'] as $plain) {
        T::same($plain, CMS\Logger::maskCredentialsInText($plain), 'Logger unverändert: ' . $plain);
    }
});

T::run('Audit 4.3.6 UPD-05 (Nachprüfung): Freitext-Namen nach isSensitiveKey(), PHP-Array-Ausgaben, verschachtelte Namen', static function (): void {
    $pairs = [
        'hmac_key=Geheim-50' => 'hmac_key=[entfernt]',
        'otp_code=Geheim-51' => 'otp_code=[entfernt]',
        'mfa_code=Geheim-52 ok' => 'mfa_code=[entfernt] ok',
        'jwt=eyGeheim-53' => 'jwt=[entfernt]',
        '{"jwt":"Geheim-54","otp_code":"Geheim-55"}' => '{"jwt":"[entfernt]","otp_code":"[entfernt]"}',
        'nonce=Geheim-56 csrf=Geheim-57' => 'nonce=[entfernt] csrf=[entfernt]',
        'session_id=Geheim-58 sessionid=Geheim-59' => 'session_id=[entfernt] sessionid=[entfernt]',
        'encryption_key=Geheim-60 license_key=Geheim-61' => 'encryption_key=[entfernt] license_key=[entfernt]',
        'credit_card=Geheim-62' => 'credit_card=[entfernt]',
        "'db_pass' => 'Geheim-63'," => "'db_pass' => '[entfernt]',",
        "[db_pass] => Geheim-64\n[db_host] => localhost" => "[db_pass] => [entfernt]\n[db_host] => localhost",
        '["smtp_password"]=> "Geheim-65"' => '["smtp_password"]=> "[entfernt]"',
        'Fehler: password=Geheim-66' => 'Fehler: password=[entfernt]',
        'status=fehler:smtp_pass=Geheim-67' => 'status=fehler:smtp_pass=[entfernt]',
        'x_sig=Geheim-68 accesskey=Geheim-69' => 'x_sig=[entfernt] accesskey=[entfernt]',
        'cache_key db_password Geheim-70' => 'cache_key db_password [entfernt]',
    ];
    foreach ($pairs as $input => $expected) {
        T::same($expected, Redactor::redactText($input), 'Redactor: ' . $input);
        $logged = CMS\Logger::maskCredentialsInText($input);
        T::check(!preg_match('/Geheim-\d+/', $logged), 'Logger: ' . $input, $logged);
        T::same($logged, CMS\Logger::maskCredentialsInText($logged), 'Logger idempotent: ' . $input);
    }
    foreach (['token_count=5 tokenizer=x', 'cookie_banner: an', 'CMS\\Auth\\Session::start() fehlgeschlagen', 'Authorization: Bearer ***', 'https://example.org/a?b=1', '[db_host] => localhost'] as $plain) {
        T::same($plain, CMS\Logger::maskCredentialsInText($plain), 'Logger unverändert: ' . $plain);
    }
});

T::run('Audit 4.3.6 UPD-05 (Nachprüfung): Freitext-Maskierung in linearer Zeit und ohne Durchlass bei PCRE-Fehlern', static function (): void {
    $secrets = ' smtp_pass=Geheim-80 X-Hub-Signature: Geheim-81 db_password Geheim-82 {"otp_code":"Geheim-83"}';
    foreach (['a-', 'a_', 'A-b_', 'a=', 'a: ', 'x://a:', '[a] => ', '"a":', 'sk_live_'] as $unit) {
        $input = str_repeat($unit, (int) ceil(40000 / strlen($unit))) . $secrets;
        $start = hrtime(true);
        $logged = CMS\Logger::maskCredentialsInText($input);
        $ms = (hrtime(true) - $start) / 1e6;
        T::check($ms < 50, sprintf('40 KB %s… + Geheimnisse: %.1f ms (< 50 ms)', $unit, $ms));
        T::check(!preg_match('/Geheim-\d+/', $logged), sprintf('40 KB %s…: Geheimnisse maskiert', $unit), substr($logged, -160));
    }
    $limit = (string) ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', '1');
    try {
        $failed = CMS\Logger::maskCredentialsInText('Fehler smtp_pass=Geheim-84');
        $redacted = Redactor::redactText('Fehler smtp_pass=Geheim-85');
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
    }
    T::same('***', $failed, 'PCRE-Fehler: ganzer Text wird ersetzt statt unmaskiert weitergegeben');
    T::check(!str_contains($redacted, 'Geheim-85'), 'PCRE-Fehler: Redactor gibt das Geheimnis nicht weiter', $redacted);
});

T::run('W1.4: RunResult – Exitcodes, Ausgabe, Übersetzung alter Rückgaben', static function (): void {
    $exits = [];
    foreach ([RunResult::OK, RunResult::ERROR, RunResult::USAGE, RunResult::BLOCKED, RunResult::DENIED, RunResult::BUSY] as $status) {
        $exits[$status] = (new RunResult($status, $status === RunResult::OK ? '' : 'x'))->exitCode();
    }
    T::same(['ok' => 0, 'error' => 1, 'usage' => 2, 'blocked' => 3, 'denied' => 4, 'busy' => 75], $exits, 'Exitcodes wie in der Konsole');
    try {
        new RunResult('kaputt');
        T::check(false, 'unbekannter Status wird abgelehnt');
    } catch (InvalidArgumentException) {
        T::check(true, 'unbekannter Status wird abgelehnt');
    }

    $pick = static fn (RunResult $r): array => [$r->status, $r->code, $r->exitCode()];
    // CronRunnerService::run()
    T::same(['ok', '', 0], $pick(RunResult::fromLegacy(['success' => true, 'task' => 'all', 'mode' => 'cli', 'source' => 'cli', 'result' => []])), 'Cron erfolgreich');
    T::same(['busy', 'lock_active', 75], $pick(RunResult::fromLegacy(['success' => false, 'task' => 'all', 'error_code' => 'lock_active', 'error' => 'Cron läuft bereits.'])), 'Cron: Sperre belegt → busy');
    T::same(['error', 'lock_unavailable', 1], $pick(RunResult::fromLegacy(['success' => false, 'error_code' => 'lock_unavailable', 'error' => 'Sperrverzeichnis fehlt.'])), 'Cron: Sperrverzeichnis fehlt → error');
    T::same(['busy', 'maintenance', 75], $pick(RunResult::fromLegacy(['success' => false, 'error' => 'maintenance', 'retry_after' => 30])), 'cron.php während eines Core-Updates → busy');
    // DatabaseUpdateRunner::run()
    $downgrade = RunResult::fromLegacy(['success' => false, 'message' => 'Ein Datenbank-Downgrade wird nicht ausgeführt.', 'before' => [], 'after' => []]);
    T::same(['error', 'failed', 1, 'Ein Datenbank-Downgrade wird nicht ausgeführt.'], [...$pick($downgrade), $downgrade->message], 'Datenbank-Update ohne Code → failed mit Meldung');
    T::same(['busy', 'lock_active', 75], $pick(RunResult::fromLegacy(['success' => false, 'error_code' => 'lock_active', 'message' => 'Ein Datenbank-Update läuft bereits.'])), 'Datenbank-Update: Sperre belegt');
    // BackupService::create*()
    $backup = RunResult::fromLegacy(['success' => true, 'name' => 'backup_2026-12-14_031500', 'message' => 'Backup erstellt.'], 1234);
    T::same(['ok', ['name' => 'backup_2026-12-14_031500'], 1234], [$backup->status, $backup->data, $backup->durationMs], 'Backup erfolgreich: Fachdaten ohne success/message');
    $failed = RunResult::fromLegacy(['success' => false, 'error' => 'Speicher voll.']);
    T::same(['error', 'failed', 'Speicher voll.'], [$failed->status, $failed->code, $failed->message], 'Backup-Fehler: Meldung aus error');

    $array = RunResult::fromLegacy(['success' => false, 'error_code' => 'lock_active', 'error' => 'belegt', 'smtp_password' => 'x'])->toArray();
    T::same([[['code' => 'lock_active', 'message' => 'belegt']], '[entfernt]'], [$array['errors'], $array['data']['smtp_password']], 'toArray: errors und redigierte Daten');
    T::same([], RunResult::ok('fertig')->toArray()['errors'], 'Erfolg ohne errors');

    $blocked = RunResult::fromPreflight(new PreflightReport('backup', [Preflight::diskRow(Preflight::diskRequirement(ABSPATH, 1000)), Preflight::backupRow(0, 1)]));
    T::same(['blocked', 'disk_low', 3], $pick($blocked), 'Vorprüfung blockiert → Exit 3 mit erstem Code');
    T::same(1, count($blocked->warnings), 'Hinweise der Vorprüfung werden Warnungen');
});

T::run('Audit 4.3 OPS-11: Vorprüfung mit laufendem Core-Update ergibt busy (Exit 75)', static function (): void {
    $pick = static fn (RunResult $r): array => [$r->status, $r->code, $r->exitCode()];
    $busy = RunResult::fromPreflight(new PreflightReport('schema', [Preflight::diskRow(Preflight::diskRequirement(ABSPATH, 1000)), Preflight::updateLockRow(time() + 600)]));
    T::same(['busy', 'update_in_progress', 75], $pick($busy), 'laufendes Core-Update: busy, Exit 75 wie cli.php');
    T::check(str_contains($busy->message, 'Freier Speicher') && str_contains($busy->message, 'Update-Sperre'), 'alle Sperrgründe bleiben in der Meldung', $busy->message);
    T::same(['blocked', 'disk_low', 3], $pick(RunResult::fromPreflight(new PreflightReport('schema', [Preflight::diskRow(Preflight::diskRequirement(ABSPATH, 1000)), Preflight::updateLockRow(0)]))), 'ohne Update-Sperre bleibt es bei blocked, Exit 3');
});

T::run('W1.4: OpsContext und Audit-Metadaten', static function (): void {
    T::same(null, OpsContext::active(), 'ohne Lauf kein aktiver Kontext');
    T::same(['action' => 'x'], OpsContext::mergeAuditMetadata(['action' => 'x']), 'ohne Kontext bleiben Audit-Metadaten unverändert');
    $context = new OpsContext('cli', "backup:create\n--yes", 'deploy');
    T::same(['source' => 'cli', 'os_user' => 'deploy', 'command' => 'backup:create --yes'], $context->auditMetadata(), 'Quelle, OS-Benutzer, Befehl (Steuerzeichen entfernt)');
    $previous = OpsContext::activate($context);
    try {
        T::same(['source' => 'admin', 'name' => 'b', 'os_user' => 'deploy', 'command' => 'backup:create --yes'], OpsContext::mergeAuditMetadata(['source' => 'admin', 'name' => 'b']), 'aktiver Kontext ergänzt, Werte des Aufrufers haben Vorrang');
    } finally {
        OpsContext::restore($previous);
    }
    T::same(null, OpsContext::active(), 'restore stellt den vorherigen Zustand her');
    try {
        new OpsContext('shell');
        T::check(false, 'unbekannte Quelle wird abgelehnt');
    } catch (InvalidArgumentException) {
        T::check(true, 'unbekannte Quelle wird abgelehnt');
    }
    T::check(OpsContext::forProcess('cron', 'cron:run')->osUser !== '', 'OS-Benutzer des Prozesses ermittelt');

    $audit = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/AuditLogger.php');
    $merge = strpos($audit, '$metadata = OpsContext::mergeAuditMetadata($metadata);');
    $sanitize = strpos($audit, '$metadata = $this->sanitizeMetadata($metadata);');
    T::check($merge !== false && $sanitize !== false && $merge < $sanitize, 'AuditLogger ergänzt den Kontext vor der Bereinigung');
});

T::run('W1.5: Anknüpfungen für Alarme (Cron-Callback, Cron-Lauf, Backup) und Kontext im Cron', static function (): void {
    $seen = [];
    \CMS\Hooks::addAction('cms_cron_callback_failed', static function (string $hook, string $class) use (&$seen): void {
        $seen[] = ['callback', $hook, $class];
    });
    \CMS\Hooks::addAction('cms_cron_run_finished', static function (string $task, bool $success) use (&$seen): void {
        $seen[] = ['run', $task, $success];
    });
    \CMS\Hooks::addAction('cms_backup_failed', static function (string $type, string $code) use (&$seen): void {
        $seen[] = ['backup', $type, $code];
    });
    \CMS\Hooks::addAction('w15_probe_hook', static function (): void {
        throw new DomainException('Callback kaputt, password=geheim');
    });
    \CMS\Hooks::addAction('w15_probe_hook', static function () use (&$seen): void {
        $seen[] = ['zweiter Callback lief'];
    });
    \CMS\Hooks::addAction('cms_cron_callback_failed', static function (): void {
        throw new LogicException('werfender Listener');
    });

    $cron = opsBare(\CMS\Services\CronRunnerService::class);
    $failed = (new ReflectionMethod($cron, 'runCronHookIsolated'))->invoke($cron, 'w15_probe_hook');
    T::same(1, $failed, 'ein Callback fehlgeschlagen');
    T::same([['callback', 'w15_probe_hook', 'DomainException'], ['zweiter Callback lief']], $seen, 'cms_cron_callback_failed mit Hook und Klassenname, ohne Meldungstext; werfender Listener bricht nichts ab');

    $seen = [];
    (new ReflectionMethod($cron, 'recordRunStatus'))->invoke($cron, false, 'daily', 'Fehler');
    T::same([['run', 'daily', false]], $seen, 'cms_cron_run_finished meldet Task und Ergebnis (auch wenn die Einstellungen nicht schreibbar sind)');

    $seen = [];
    $backup = opsBare(\CMS\Services\BackupService::class);
    $report = new ReflectionMethod($backup, 'reportBackupFailure');
    $report->invoke($backup, 'full', ['success' => true, 'name' => 'x']);
    $report->invoke($backup, 'full', ['success' => false, 'error_code' => 'lock_active', 'error' => 'belegt']);
    $report->invoke($backup, 'database', ['success' => false, 'error' => 'Speicher voll']);
    $report->invoke($backup, 'full', ['success' => false, 'error_code' => 'lock_unavailable', 'error' => 'Sperre']);
    T::same([['backup', 'database', 'failed'], ['backup', 'full', 'lock_unavailable']], $seen, 'cms_backup_failed nur bei echtem Fehler, nicht bei belegter Sperre');

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/BackupService.php');
    T::check(str_contains($source, "return \$this->reportBackupFailure('full', \$this->withBackupLock('create-full',") && str_contains($source, "return \$this->reportBackupFailure('database', \$this->withBackupLock('create-database',"), 'beide Backup-Wege melden Fehler');
    $cronSource = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/CronRunnerService.php');
    $activate = strpos($cronSource, "OpsContext::activate(OpsContext::forProcess('cron', 'cron:' . \$task));");
    $restore = strpos($cronSource, "OpsContext::restore(\$previousContext);");
    T::check($activate !== false && $restore !== false && $activate < $restore, 'Cron-Lauf setzt den Kontext cron und stellt ihn wieder her');
    $runner = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/DatabaseUpdateRunner.php');
    T::check(str_contains($runner, "Hooks::doAction('cms_schema_update_failed', \$e::class);"), 'Datenbank-Update: cms_schema_update_failed mit Klassenname');
});

T::run('CronRunnerService nutzt JobLock mit den Namen cron und mail-queue', static function (): void {
    // Auch im Elternprozess laden (Gegenprobe: die Kindprozesse allein melden eine Mutante nicht als angewendet).
    T::check(class_exists(\CMS\Services\CronRunnerService::class), 'CronRunnerService ladbar');
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/CronRunnerService.php');
    T::check(str_contains($source, "RUN_LOCK = 'cron';"), 'Lauf-Sperre heißt cron');
    T::check(str_contains($source, "MAIL_LOCK = 'mail-queue';"), 'Mail-Sperre heißt mail-queue');
    T::check(!str_contains($source, 'flock('), 'kein eigenes flock mehr im Cron-Runner');
});

T::finish();
