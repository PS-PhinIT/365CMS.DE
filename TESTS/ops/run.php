<?php
/**
 * Tests für die Betriebssperre `CMS\Ops\JobLock` (4.3, W1.1) und ihre Nutzer (W1.2) ohne Datenbank.
 *
 * Geprüft wird mit echten Kindprozessen (`child.php`), weil `flock` je Prozess bzw. je Dateibeschreibung gilt:
 * belegte Sperre, Freigabe bei Prozessende (SIGKILL), Übergang der 4.2-Sperrdateien, Rechte, `CMS_LOCK_PATH`,
 * unbrauchbares Sperrverzeichnis und die Antwort `lock_active` des Cron-Runners. W1.2: Backup, Wiederherstellung,
 * Offsite-Nachholen, Datenaufbewahrung und Update-Installation bei belegter Sperre; Mail-Knopf und Datenbank-Update
 * per Quelltextprüfung (das Datenbank-Update prüft die Suite schema-upgrade gegen eine echte Datenbank).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/ops/run.php [-v]
 */

declare(strict_types=1);

use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;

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

    /** Startet `child.php` und liest die erste Ausgabezeile (wartet höchstens 10 s). */
    public static function start(string $mode, string $name, string $lockPath = ''): self
    {
        $command = [PHP_BINARY, __DIR__ . '/child.php', ABSPATH, $mode, $name];
        if ($lockPath !== '') {
            $command[] = $lockPath;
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
    public static function once(string $mode, string $name, string $lockPath = ''): string
    {
        $child = self::start($mode, $name, $lockPath);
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

T::run('Rechte: Verzeichnis 0775, neue Sperrdatei 0664', static function (): void {
    $old = umask(0022);
    try {
        opsRemove(JobLock::directory());
        $lock = JobLock::acquire('schema');
        T::same('0775', sprintf('%04o', fileperms(JobLock::directory()) & 0777), 'Sperrverzeichnis 0775');
        T::same('0664', sprintf('%04o', fileperms(JobLock::path('schema')) & 0777), 'Sperrdatei 0664');
        $lock?->release();
    } finally {
        umask($old);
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
    T::check(str_contains($source, '$rollbackBackup = $this->buildFullBackup();'), 'Rückfallsicherung der Wiederherstellung ohne zweite Sperre (sonst blockiert sie sich selbst)');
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
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/DataRetentionService.php');
    T::check(str_contains($source, "\$lock = \$this->acquireRetentionLock('rule:' . \$key);"), 'runRule() nimmt dieselbe Sperre');
    $admin = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/admin/modules/legal/DataRetentionModule.php');
    T::check(str_contains($admin, '$result = $this->service->runIfFree();') && substr_count($admin, "__('retention.error.busy')") === 2, 'Admin: „Alle ausführen“ und Einzelregel melden die belegte Sperre');
    foreach (['de', 'en'] as $lang) {
        T::check(str_contains((string) file_get_contents(dirname(__DIR__, 2) . "/CMS/lang/{$lang}.yaml"), '"retention.error.busy":'), "Übersetzung retention.error.busy ({$lang})");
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

T::run('CronRunnerService nutzt JobLock mit den Namen cron und mail-queue', static function (): void {
    // Auch im Elternprozess laden (Gegenprobe: die Kindprozesse allein melden eine Mutante nicht als angewendet).
    T::check(class_exists(\CMS\Services\CronRunnerService::class), 'CronRunnerService ladbar');
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/CronRunnerService.php');
    T::check(str_contains($source, "RUN_LOCK = 'cron';"), 'Lauf-Sperre heißt cron');
    T::check(str_contains($source, "MAIL_LOCK = 'mail-queue';"), 'Mail-Sperre heißt mail-queue');
    T::check(!str_contains($source, 'flock('), 'kein eigenes flock mehr im Cron-Runner');
});

T::finish();
