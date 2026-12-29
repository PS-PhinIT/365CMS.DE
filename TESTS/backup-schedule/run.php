<?php
/**
 * Zeitgesteuerte Sicherungen (4.4.0, V44-07).
 *
 * Teil 1 ohne Datenbank: Termine (täglich, wöchentlich, monatlich, Monatsende, Zeitumstellung), Nachholen, Versuche je Termin,
 * belegte Sperre, Prüfung vor dem Aufräumen, Aufbewahrung, wöchentliche Prüfung, Überfälligkeit, Formularprüfung.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation; Karte im Admin, echter Lauf mit Sicherung,
 * Prüfung und Aufräumen, stündlicher Cron.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/backup-schedule/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$locks = sys_get_temp_dir() . '/cms-backup-schedule-' . getmypid();
define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_LOCK_PATH', $locks);
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
define('LOG_LEVEL', 'emergency');
define('CMS_DEBUG', false);
date_default_timezone_set('Europe/Berlin');
T::$verbose = in_array('-v', $argv ?? [], true);

spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Hooks;
use CMS\Ops\JobLock;
use CMS\Services\Backup\BackupScheduleService;

/** Sicherungen im Speicher mit den Methoden, die der Zeitplan nutzt. */
final class FakeBackups
{
    /** @var array<string, array{type: string, at: int, origin: string}> */
    public array $items = [];
    public string $next = 'ok';
    public string $validation = 'ok';
    public string $dryRun = 'ok';
    public bool $performed = true;
    /** @var list<string> */
    public array $calls = [];

    public function __construct(public int $time)
    {
    }

    public function createBackupWithOrigin(string $type, string $origin): array
    {
        $this->calls[] = $type;
        if ($this->next === 'throw') {
            throw new RuntimeException('geheimes Detail');
        }
        if ($this->next !== 'ok') {
            return ['success' => false, 'error' => 'Grund', 'error_code' => $this->next];
        }
        $name = $type . '_backup_' . date('Y-m-d_H-i-s', $this->time);
        $this->items[$name] = ['type' => $type, 'at' => $this->time, 'origin' => $origin];

        return ['success' => true, 'name' => $name];
    }

    public function validateBackup(string $name, bool $dryRun = false): array
    {
        $this->calls[] = ($dryRun ? 'probe:' : 'validate:') . $name;
        $blocked = $this->validation === 'blocked' || ($dryRun && $this->dryRun === 'blocked');

        return [
            'summary' => ['status' => $blocked ? 'blocked' : 'warning'],
            'checks' => $this->validation === 'blocked' ? [['label' => 'SHA-256', 'status' => 'blocked', 'detail' => 'weicht ab']] : [],
            'restore_dry_run' => ['performed' => $dryRun && $this->performed, 'status' => $dryRun ? $this->dryRun : 'skipped', 'message' => 'Dump defekt'],
        ];
    }

    public function backupsByOrigin(string $origin, string $type): array
    {
        return array_map(static fn (array $i): int => $i['at'], array_filter($this->items, static fn (array $i): bool => $i['origin'] === $origin && $i['type'] === $type));
    }

    public function latestByType(): array
    {
        $latest = ['full' => 0, 'database' => 0];
        foreach ($this->items as $item) {
            $latest[$item['type']] = max($latest[$item['type']], $item['at']);
        }

        return $latest;
    }

    public function deleteBackup(string $name): bool
    {
        unset($this->items[$name]);

        return true;
    }
}

final class ScheduleFixture
{
    /** @var array<string, mixed> */
    public array $store = [];
    public FakeBackups $backups;
    public BackupScheduleService $service;
    public bool $disk = true;

    /** @param array<string, array<string, int|string>> $plans */
    public function __construct(string $now, array $plans = [], bool $verify = false, bool $fullCliOnly = false, bool $isCli = true)
    {
        $this->backups = new FakeBackups((int) strtotime($now));
        $this->store['plans'] = $plans + ['verify_weekly' => $verify, 'full_cli_only' => $fullCliOnly];
        $this->service = new BackupScheduleService(
            $this->backups,
            fn (string $key): mixed => $this->store[$key] ?? null,
            function (string $key, mixed $value): bool {
                $this->store[$key] = $value;

                return true;
            },
            fn (): int => $this->backups->time,
            fn (): bool => $this->disk,
            $isCli,
        );
    }

    /** @return list<string> Art:Status je Ergebnis */
    public function at(string $time): array
    {
        $this->backups->time = (int) strtotime($time);

        return array_map(static fn (array $r): string => $r['type'] . ':' . $r['status'], $this->service->runDue('test')['results']);
    }
}

$plan = static fn (string $frequency, string $time = '02:30', array $extra = []): array => $extra + ['frequency' => $frequency, 'time' => $time, 'weekday' => 1, 'day' => 1, 'keep_last' => 0, 'keep_days' => 0, 'since' => 1];
$slot = static fn (array $plan, string $now, int $direction): string => date('D Y-m-d H:i', (int) BackupScheduleService::slot($plan, (int) strtotime($now), $direction));
$events = [];
Hooks::addAction('cms_backup_failed', static function (mixed $type = '', mixed $code = '') use (&$events): void {
    $events[] = 'failed:' . $type . ':' . $code;
});
Hooks::addAction('cms_backup_verified', static function (mixed $name = '', mixed $ok = false) use (&$events): void {
    $events[] = 'verified:' . ($ok ? 'ok' : 'failed');
});

T::run('Termine: täglich, wöchentlich, monatlich, Monatsende, Zeitumstellung', static function () use ($plan, $slot): void {
    $daily = $plan('daily');
    T::same('Wed 2026-12-30 02:30', $slot($daily, '2026-12-30 02:30:00', -1), 'genau zur Uhrzeit fällig');
    T::same('Tue 2026-12-29 02:30', $slot($daily, '2026-12-30 02:29:59', -1), 'davor gilt der Vortag');
    T::same('Thu 2026-12-31 02:30', $slot($daily, '2026-12-30 02:30:00', 1), 'nächster Termin liegt nach jetzt');
    $weekly = $plan('weekly', '03:00', ['weekday' => 7]);
    T::same(['Sun 2026-12-27 03:00', 'Sun 2027-01-03 03:00'], [$slot($weekly, '2026-12-30 12:00', -1), $slot($weekly, '2026-12-30 12:00', 1)], 'wöchentlich, über den Jahreswechsel');
    $monthly = $plan('monthly', '03:00', ['day' => 31]);
    T::same(['Sun 2027-02-28 03:00', 'Wed 2027-03-31 03:00'], [$slot($monthly, '2027-03-10 12:00', -1), $slot($monthly, '2027-03-10 12:00', 1)], 'Tag 31: im Februar der letzte');
    T::same('Sun 2027-03-28 03:30', $slot($daily, '2027-03-28 12:00', -1), 'fehlende Stunde (Sommerzeit): eine Stunde später');
    T::same('Mon 2027-03-29 02:30', $slot($daily, '2027-03-28 12:00', 1), 'am Folgetag wieder zur gewählten Uhrzeit');
    T::same('Sat 2026-10-24 02:30', $slot($daily, '2026-10-25 01:00', -1), 'Winterzeit');
    T::same(null, BackupScheduleService::slot($plan('off'), time(), 1), 'aus: kein Termin');
});

T::run('Lauf: einmal je Termin, verpasste Termine einmal nachholen', static function () use ($plan): void {
    $f = new ScheduleFixture('2026-12-30 02:00', ['database' => $plan('daily', '02:30', ['since' => strtotime('2026-12-30 01:00')])]);
    T::same([], $f->at('2026-12-30 02:15'), 'vor dem ersten Termin: nichts');
    T::same(['database:ok'], $f->at('2026-12-30 03:00'), 'erster Lauf nach der Uhrzeit');
    T::same([], $f->at('2026-12-30 04:00'), 'derselbe Termin läuft nicht zweimal');
    T::same(['database:ok'], $f->at('2027-01-05 14:00'), 'sechs ausgefallene Termine: ein Lauf');
    T::same([], $f->at('2027-01-05 15:00'), 'danach Ruhe bis zum nächsten Termin');
    T::same(['database:ok'], $f->at('2027-01-06 03:00'), 'nächster Termin');
    T::same([], (new ScheduleFixture('2026-12-30 12:00'))->at('2026-12-30 12:00'), 'ohne Plan passiert nichts');
});

T::run('Fehler: höchstens drei Versuche je Termin, belegte Sperre zählt nicht, Abbruch zählt', static function () use ($plan, &$events): void {
    $f = new ScheduleFixture('2026-12-30 03:00', ['full' => $plan('daily')]);
    $f->backups->next = 'lock_active';
    T::same(['full:busy'], $f->at('2026-12-30 03:00'), 'andere Sicherung läuft');
    $run = $f->service->runDue();
    T::same([false, true, 'lock_active'], [$run['success'], $run['busy'], $run['error_code']], 'Ergebnis nennt „belegt“');
    $f->backups->next = 'throw';
    T::same([['full:failed'], ['full:failed'], ['full:failed'], []], [$f->at('2026-12-30 04:00'), $f->at('2026-12-30 05:00'), $f->at('2026-12-30 06:00'), $f->at('2026-12-30 07:00')], 'drei Versuche, dann Pause');
    T::check(!str_contains(json_encode($f->store), 'geheimes Detail'), 'Ausnahmetext steht nicht im Stand');
    $f->backups->next = 'ok';
    T::same(['full:ok'], $f->at('2026-12-31 03:00'), 'nächster Termin versucht es wieder');

    $f = new ScheduleFixture('2026-12-30 03:00', ['full' => $plan('daily')]);
    $f->store['state'] = ['full' => ['slot' => strtotime('2026-12-30 02:30'), 'attempts' => 2, 'status' => 'running', 'attempt_at' => strtotime('2026-12-30 03:00')]];
    T::same('aborted', $f->service->overview()['plans']['full']['status'], 'Lauf ohne Ergebnis gilt als abgebrochen');
    T::same(['full:ok'], $f->at('2026-12-30 05:00'), 'dritter Versuch');

    $events = [];
    $f = new ScheduleFixture('2026-12-30 03:00', ['database' => $plan('daily')]);
    $f->disk = false;
    T::same(['database:failed'], $f->at('2026-12-30 03:00'), 'zu wenig Speicher');
    T::same([[], ['failed:database:disk_low']], [$f->backups->calls, $events], 'ohne Sicherungsversuch, mit Meldung');

    $lock = JobLock::acquire(BackupScheduleService::LOCK, 60, 'test');
    $second = null;
    $process = proc_open([PHP_BINARY, '-r', 'define("ABSPATH", $argv[1]); define("CMS_LOCK_PATH", $argv[2]); foreach (["JobLockException", "JobLock"] as $c) { require ABSPATH . "core/Ops/" . $c . ".php"; } echo CMS\Ops\JobLock::acquire("backup-schedule") === null ? "busy" : "free";', ABSPATH, CMS_LOCK_PATH], [1 => ['pipe', 'w']], $pipes);
    $second = stream_get_contents($pipes[1]);
    proc_close($process);
    $lock?->release();
    T::same('busy', $second, 'zweiter Prozess findet die Sperre belegt');
});

T::run('Aufbewahrung: erst prüfen, nur geplante Sicherungen, die jüngste gute bleibt', static function () use ($plan, &$events): void {
    $f = new ScheduleFixture('2026-12-01 03:00', ['database' => $plan('daily', '02:30', ['keep_last' => 2])]);
    $f->backups->items = [
        'von-hand' => ['type' => 'database', 'at' => strtotime('2025-01-01'), 'origin' => ''],
        'voll' => ['type' => 'full', 'at' => strtotime('2025-01-01'), 'origin' => 'schedule'],
    ];
    foreach (['01', '02', '03'] as $day) {
        $f->at("2026-12-{$day} 03:00");
    }
    T::same(['von-hand', 'voll', 'database_backup_2026-12-02_03-00-00', 'database_backup_2026-12-03_03-00-00'], array_keys($f->backups->items), 'letzte zwei; andere Art und von Hand erstellte bleiben');
    $events = [];
    $f->backups->validation = 'blocked';
    T::same(['database:failed'], $f->at('2026-12-04 03:00'), 'Prüfung sperrt');
    T::same(['failed:database:verify_failed'], $events, 'Meldung');
    T::same('Die Sicherung ist nicht einspielbar. SHA-256: weicht ab', $f->service->overview()['plans']['database']['error'], 'Karte nennt den Grund');
    T::check(isset($f->backups->items['database_backup_2026-12-02_03-00-00'], $f->backups->items['database_backup_2026-12-03_03-00-00']), 'nach gescheiterter Prüfung wird nichts gelöscht');

    $f = new ScheduleFixture('2026-12-01 03:00', ['database' => $plan('monthly', '02:30', ['keep_days' => 7])]);
    $f->at('2026-12-01 03:00');
    $f->at('2027-01-01 03:00');
    T::same(['database_backup_2027-01-01_03-00-00'], array_keys($f->backups->items), 'nach Alter');
    $f = new ScheduleFixture('2026-12-01 03:00', ['database' => $plan('daily')]);
    foreach (range(10, 14) as $day) {
        $f->at("2026-12-{$day} 03:00");
    }
    T::same(5, count($f->backups->items), '0 und 0: nichts löschen');
});

T::run('Wöchentliche Prüfung und Vollsicherung nur über die Konsole', static function () use ($plan, &$events): void {
    $events = [];
    $f = new ScheduleFixture('2026-12-01 03:00', ['database' => $plan('daily')], verify: true);
    T::same(['database:ok', 'verify:ok'], $f->at('2026-12-01 03:00'), 'erste Prüfung nach der ersten Sicherung');
    T::same(['database:ok'], $f->at('2026-12-07 03:00'), 'vor Ablauf der Woche nicht');
    $f->backups->dryRun = 'warning';
    $f->backups->performed = false;
    T::same(['database:ok', 'verify:partial'], $f->at('2026-12-08 03:00'), 'ohne CREATE DATABASE: nur Dateien geprüft');
    $f->backups->dryRun = 'blocked';
    T::same(['database:ok', 'verify:failed'], $f->at('2026-12-15 03:00'), 'Probe-Wiederherstellung sperrt');
    T::same('Dump defekt', $f->service->overview()['verify']['error'], 'Grund');
    T::same(['verified:ok', 'verified:ok', 'verified:failed'], $events, 'Ereignisse');

    $plans = ['database' => $plan('daily'), 'full' => $plan('daily')];
    T::same(['database:ok'], (new ScheduleFixture('2026-12-01 03:00', $plans, false, true, false))->at('2026-12-01 03:00'), 'Web-Cron lässt die Vollsicherung aus');
    T::same(['database:ok', 'full:ok'], (new ScheduleFixture('2026-12-01 03:00', $plans, false, true, true))->at('2026-12-01 03:00'), 'Konsole erstellt sie');
});

T::run('Überfälligkeit: am Termin gemessen, auch ohne jede Sicherung', static function () use ($plan): void {
    $f = new ScheduleFixture('2026-12-30 08:29', ['full' => $plan('weekly', '02:30', ['weekday' => 3, 'since' => strtotime('2026-12-29')])]);
    T::same(false, $f->service->health()['full']['overdue'], 'innerhalb von sechs Stunden');
    $f->backups->time = strtotime('2026-12-30 08:31');
    T::same(['overdue' => true, 'due_at' => strtotime('2026-12-30 02:30'), 'latest' => 0], $f->service->health()['full'], 'nie gelaufen: überfällig');
    $f->backups->items['hand'] = ['type' => 'full', 'at' => strtotime('2026-12-30 08:00'), 'origin' => ''];
    T::same(false, $f->service->health()['full']['overdue'], 'Sicherung von Hand zählt');
    $f->backups->time = strtotime('2027-01-05 23:00');
    T::same(false, $f->service->health()['full']['overdue'], 'sechs Tage alt bei wöchentlichem Plan: in Ordnung');
    $f = new ScheduleFixture('2026-12-30 12:00', ['database' => $plan('daily')]);
    $f->backups->items['v'] = ['type' => 'full', 'at' => strtotime('2026-12-30 05:00'), 'origin' => ''];
    T::same(['database' => false], array_map(static fn (array $h): bool => $h['overdue'], $f->service->health()), 'Vollsicherung deckt die Datenbank ab');
    T::same([], (new ScheduleFixture('2026-12-30 12:00'))->service->health(), 'ohne Plan leer');
});

T::run('Formular: Grenzen, Einschalten ohne Nachholen', static function (): void {
    $form = [];
    foreach (['database', 'full'] as $type) {
        $form += [$type . '_frequency' => 'daily', $type . '_time' => '02:30', $type . '_weekday' => '1', $type . '_day' => '1', $type . '_keep_last' => '5', $type . '_keep_days' => '0'];
    }
    $f = new ScheduleFixture('2026-12-30 12:00');
    foreach (['full_time' => '24:00', 'full_frequency' => 'hourly', 'full_day' => '32', 'database_keep_last' => '-1', 'full_weekday' => ['x']] as $field => $bad) {
        T::same(false, $f->service->saveSettings([$field => $bad] + $form)['success'], 'abgelehnt: ' . $field);
    }
    T::same('off', $f->service->settings()['plans']['full']['frequency'], 'nichts gespeichert');
    T::same(true, $f->service->saveSettings($form)['success'], 'gültig');
    T::same([], $f->at('2026-12-30 13:00'), 'der Termin von heute früh wird nicht nachgeholt');
    $f->service->saveSettings(['database_keep_last' => '9'] + $form);
    T::same([9, strtotime('2026-12-30 12:00')], [$f->service->settings()['plans']['database']['keep_last'], $f->service->settings()['plans']['database']['since']], 'nur Aufbewahrung geändert: Plan läuft weiter');
    T::same(['database:ok', 'full:ok'], $f->at('2026-12-31 03:00'), 'erster Termin');
});

foreach (glob($locks . '/*') ?: [] as $file) {
    @unlink($file);
}
@unlink($locks . '/.htaccess');
@rmdir($locks);

if (!LiveSite::configured()) {
    T::info('Teil 2 ' . LiveSite::skipNotice());
    T::finish();
}

T::run('Installation: Karte, echter Lauf, Prüfung, Aufräumen, Cron', static function (): void {
    $site = LiveSite::start('bsched');
    file_put_contents($site->dir . '/uploads/bild.txt', 'Inhalt');
    $jar = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $page = $site->request('/admin/backup-settings', $jar)['body'];
    T::check(str_contains($page, 'id="backup-schedule"') && substr_count($page, 'Noch nicht gelaufen.') === 2, 'Karte „Zeitplan“ mit zwei Plänen');
    $form = ['action' => 'save_schedule', 'verify_weekly' => '1'];
    foreach (['database' => '1', 'full' => '1'] as $type => $keep) {
        $form += [$type . '_frequency' => 'daily', $type . '_time' => '00:00', $type . '_weekday' => '1', $type . '_day' => '1', $type . '_keep_last' => $keep, $type . '_keep_days' => '0'];
    }
    $post = static function (array $values) use ($site, $jar): string {
        $page = $site->request('/admin/backup-settings', $jar)['body'];
        $site->request('/admin/backup-settings', $jar, ['csrf_token' => LiveSite::csrfToken($page, 'id="backup-schedule"')] + $values);

        return $site->request('/admin/backup-settings', $jar)['body'];
    };
    T::check(str_contains($post(['full_day' => '40'] + $form), 'Tag im Monat muss zwischen 1 und 31 liegen'), 'ungültiger Tag wird abgelehnt');
    T::check(str_contains($post($form), 'Zeitplan gespeichert.'), 'gespeichert');
    T::same('1', (string) $site->pdo()->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'backup.schedule.updated'")->fetchColumn(), 'Audit-Eintrag');

    // Termin von heute 0 Uhr freigeben: Plan gilt seit gestern.
    $due = <<<'PHP'
        date_default_timezone_set('Europe/Berlin');
        CMS\Services\FeatureHooks\BackupOffsiteHooks::register();
        $settings = CMS\Services\SettingsService::getInstance();
        $plans = $settings->get('backup_schedule', 'plans');
        foreach (['database', 'full'] as $type) {
            $plans[$type]['since'] = strtotime('yesterday 12:00') - 86400;
        }
        $settings->set('backup_schedule', 'plans', $plans);
        PHP;
    $out = $site->runPhp($due . 'CMS\Services\BackupService::getInstance()->createStandaloneDatabaseBackup(); echo json_encode(CMS\Services\Backup\BackupScheduleService::getInstance()->runDue());');
    $run = json_decode((string) strrchr("\n" . $out, "\n"), true);
    T::same([true, ['database:ok', 'full:ok', 'verify:ok']], [$run['success'] ?? null, array_map(static fn (array $r): string => $r['type'] . ':' . $r['status'], $run['results'] ?? [])], 'beide Sicherungen erstellt und geprüft', substr($out, 0, 600));
    $dirs = static fn (): array => array_map('basename', glob($site->dir . '/backups/*_backup_*') ?: []);
    T::same(3, count($dirs()), 'zwei geplante und eine von Hand');
    $page = $site->request('/admin/backup-settings', $jar)['body'];
    T::same(3, substr_count(substr($page, (int) strpos($page, 'id="backup-schedule"')), '>Erfolgreich<'), 'Karte zeigt beide Läufe und die Prüfung');

    // Nächster Termin über den Hook des stündlichen Cron; die alten geplanten Sicherungen weichen.
    $before = $dirs();
    sleep(1);
    $site->runPhp($due . '$settings->set("backup_schedule", "state", ["verify" => ["attempt_at" => time()]]); CMS\Hooks::doAction("cms_cron_hourly");');
    $after = $dirs();
    T::same([3, 1], [count($after), count(array_intersect($before, $after))], 'neue geplante Sicherungen, die von Hand erstellte bleibt');
    T::check(!str_contains($site->logs(), 'PHP Fatal') && !str_contains($site->logs(), 'PHP Warning'), 'keine PHP-Fehler', substr($site->logs(), -400));
});

T::finish();
