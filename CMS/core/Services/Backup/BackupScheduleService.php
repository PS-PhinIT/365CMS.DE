<?php
declare(strict_types=1);

namespace CMS\Services\Backup;

use CMS\Hooks;
use CMS\Logger;
use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use CMS\Ops\Preflight;
use CMS\Services\BackupService;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Zeitgesteuerte Sicherungen (4.4.0, V44-07): je ein Plan für Datenbank und Vollsicherung (aus, täglich, wöchentlich,
 * monatlich) mit Uhrzeit und Tag in Ortszeit.
 *
 * - Auslöser: `cms_cron_hourly` (Priorität 90, nach den übrigen Aufgaben) und `cli.php backup:run-due`.
 * - Ein verpasster Termin wird einmal nachgeholt, auch wenn mehrere ausgefallen sind: Es zählt nur der jüngste.
 *   Ein gescheiterter oder abgebrochener Lauf wird höchstens {@see MAX_ATTEMPTS}-mal je Termin versucht.
 * - Jede geplante Sicherung wird geprüft (Manifest, SHA-256, Entschlüsselung, wichtige Tabellen). Erst danach greift die
 *   lokale Aufbewahrung; sie löscht nur geplante Sicherungen (`origin` = `schedule` im Manifest) und nie die jüngste gute.
 * - Einmal in der Woche folgt eine Probe-Wiederherstellung der jüngsten geplanten Sicherung in eine temporäre Datenbank.
 *
 * Einstellungen und Stand liegen in der Gruppe `backup_schedule`. Speicher, Backup-Dienst und Uhr sind für Tests ersetzbar.
 */
final class BackupScheduleService
{
    public const SETTINGS_GROUP = 'backup_schedule';
    /** Kennzeichen im Manifest geplanter Sicherungen. */
    public const ORIGIN = 'schedule';
    public const LOCK = 'backup-schedule';
    public const TYPES = ['database' => 'Datenbank', 'full' => 'Vollsicherung'];
    public const FREQUENCIES = ['off' => 'Aus', 'daily' => 'Täglich', 'weekly' => 'Wöchentlich', 'monthly' => 'Monatlich'];
    public const WEEKDAYS = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'];
    public const MAX_ATTEMPTS = 3;
    /** So lange nach dem Termin gilt eine fehlende Sicherung noch nicht als überfällig (drei Versuche im Stundentakt). */
    public const GRACE_SECONDS = 21600;
    private const VERIFY_INTERVAL_SECONDS = 604800;
    /** `since` = Zeitpunkt, ab dem der Plan gilt: Beim Einschalten wird kein früherer Termin nachgeholt. */
    private const PLAN_DEFAULTS = [
        'database' => ['frequency' => 'off', 'time' => '02:30', 'weekday' => 1, 'day' => 1, 'keep_last' => 14, 'keep_days' => 0, 'since' => 0],
        'full' => ['frequency' => 'off', 'time' => '03:30', 'weekday' => 7, 'day' => 1, 'keep_last' => 4, 'keep_days' => 0, 'since' => 0],
    ];

    private static ?self $instance = null;

    /** @var \Closure(string): mixed */
    private readonly \Closure $read;
    /** @var \Closure(string, mixed): bool */
    private readonly \Closure $write;
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    /** @var \Closure(): bool */
    private readonly \Closure $diskOk;

    /**
     * @param object|null $backups `BackupService` oder Double mit denselben Methoden
     * @param (\Closure(string): mixed)|null $read Einstellung lesen
     * @param (\Closure(string, mixed): bool)|null $write Einstellung schreiben
     * @param (\Closure(): int)|null $clock
     * @param (\Closure(): bool)|null $diskOk genug freier Speicher im Sicherungsverzeichnis
     */
    public function __construct(
        private readonly ?object $backups = null,
        ?\Closure $read = null,
        ?\Closure $write = null,
        ?\Closure $clock = null,
        ?\Closure $diskOk = null,
        private readonly bool $isCli = PHP_SAPI === 'cli',
    ) {
        $this->read = $read ?? static fn (string $key): mixed => SettingsService::getInstance()->get(self::SETTINGS_GROUP, $key);
        $this->write = $write ?? static fn (string $key, mixed $value): bool => SettingsService::getInstance()->set(self::SETTINGS_GROUP, $key, $value);
        $this->clock = $clock ?? static fn (): int => time();
        $this->diskOk = $diskOk ?? fn (): bool => Preflight::diskRequirement($this->backups()->getBackupRoot())['met'] !== false;
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function backups(): object
    {
        return $this->backups ?? BackupService::getInstance();
    }

    // ── Einstellungen ───────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{plans: array<string, array<string, int|string>>, full_cli_only: bool, verify_weekly: bool} */
    public function settings(): array
    {
        $stored = ($this->read)('plans');
        $stored = is_array($stored) ? $stored : [];
        $plans = [];
        foreach (self::PLAN_DEFAULTS as $type => $defaults) {
            $plans[$type] = self::normalizePlan((array) ($stored[$type] ?? []), $defaults);
        }

        return [
            'plans' => $plans,
            'full_cli_only' => !empty($stored['full_cli_only']),
            'verify_weekly' => (bool) ($stored['verify_weekly'] ?? true),
        ];
    }

    /**
     * @param array<string, mixed> $input Formularfelder `<typ>_<feld>`, `full_cli_only`, `verify_weekly`
     * @return array{success: bool, message?: string, error?: string}
     */
    public function saveSettings(array $input): array
    {
        $current = $this->settings();
        $now = ($this->clock)();
        $values = ['full_cli_only' => !empty($input['full_cli_only']), 'verify_weekly' => !empty($input['verify_weekly'])];
        foreach (self::TYPES as $type => $label) {
            $raw = [];
            foreach (['frequency', 'time', 'weekday', 'day', 'keep_last', 'keep_days'] as $field) {
                $value = $input[$type . '_' . $field] ?? null;
                $raw[$field] = is_scalar($value) ? trim((string) $value) : '';
            }
            if (!isset(self::FREQUENCIES[$raw['frequency']])) {
                return ['success' => false, 'error' => $label . ': Bitte einen gültigen Rhythmus wählen.'];
            }
            if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $raw['time']) !== 1) {
                return ['success' => false, 'error' => $label . ': Bitte die Uhrzeit als HH:MM angeben.'];
            }
            foreach (['weekday' => [1, 7, 'Wochentag'], 'day' => [1, 31, 'Tag im Monat'], 'keep_last' => [0, 365, 'Anzahl'], 'keep_days' => [0, 3650, 'Tage']] as $field => [$min, $max, $name]) {
                if (preg_match('/^\d{1,4}$/D', $raw[$field]) !== 1 || (int) $raw[$field] < $min || (int) $raw[$field] > $max) {
                    return ['success' => false, 'error' => sprintf('%s: %s muss zwischen %d und %d liegen.', $label, $name, $min, $max)];
                }
            }
            $plan = self::normalizePlan($raw, self::PLAN_DEFAULTS[$type]);
            $old = $current['plans'][$type];
            $changed = false;
            foreach (['frequency', 'time', 'weekday', 'day'] as $field) {
                $changed = $changed || $plan[$field] !== $old[$field];
            }
            $plan['since'] = $changed ? $now : (int) $old['since'];
            $values[$type] = $plan;
        }
        if (!($this->write)('plans', $values)) {
            return ['success' => false, 'error' => 'Der Zeitplan konnte nicht gespeichert werden.'];
        }

        return ['success' => true, 'message' => 'Zeitplan gespeichert.'];
    }

    /**
     * @param array<string, mixed> $plan
     * @param array<string, int|string> $defaults
     * @return array<string, int|string>
     */
    private static function normalizePlan(array $plan, array $defaults): array
    {
        $int = static fn (string $key, int $min, int $max): int => is_numeric($plan[$key] ?? null)
            ? max($min, min($max, (int) $plan[$key]))
            : (int) $defaults[$key];
        $frequency = (string) ($plan['frequency'] ?? '');
        $time = (string) ($plan['time'] ?? '');

        return [
            'frequency' => isset(self::FREQUENCIES[$frequency]) ? $frequency : (string) $defaults['frequency'],
            'time' => preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) === 1 ? $time : (string) $defaults['time'],
            'weekday' => $int('weekday', 1, 7),
            'day' => $int('day', 1, 31),
            'keep_last' => $int('keep_last', 0, 365),
            'keep_days' => $int('keep_days', 0, 3650),
            'since' => $int('since', 0, PHP_INT_MAX),
        ];
    }

    // ── Termine ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Letzter Termin bis einschließlich `$now` (`$direction` -1) oder nächster danach (1); null bei ausgeschaltetem Plan.
     * Ein Tag, den der Monat nicht hat, meint den Monatsletzten. Fehlt die Uhrzeit an einem Tag (Zeitumstellung), gilt die
     * Stunde danach.
     *
     * @param array<string, int|string> $plan
     */
    public static function slot(array $plan, int $now, int $direction): ?int
    {
        if ($plan['frequency'] === 'off') {
            return null;
        }
        $today = (new \DateTimeImmutable('now', new \DateTimeZone(date_default_timezone_get())))->setTimestamp($now);
        [$hour, $minute] = array_map('intval', explode(':', (string) $plan['time']));
        for ($offset = 0; $offset <= 62; $offset++) {
            $day = $today->modify(($direction * $offset) . ' days');
            $matches = match ($plan['frequency']) {
                'weekly' => (int) $day->format('N') === (int) $plan['weekday'],
                'monthly' => (int) $day->format('j') === min((int) $plan['day'], (int) $day->format('t')),
                default => true,
            };
            if (!$matches) {
                continue;
            }
            $slot = $day->setTime($hour, $minute)->getTimestamp();
            if ($direction < 0 ? $slot <= $now : $slot > $now) {
                return $slot;
            }
        }

        return null;
    }

    /** @param array<string, int|string> $plan jüngster Termin seit dem Einschalten; null = noch keiner */
    private static function dueSlot(array $plan, int $now): ?int
    {
        $slot = self::slot($plan, $now, -1);

        return $slot !== null && $slot > (int) $plan['since'] ? $slot : null;
    }

    /** @return array<string, array<string, mixed>> Stand je Art und `verify` */
    private function state(): array
    {
        $state = ($this->read)('state');

        return is_array($state) ? array_filter($state, 'is_array') : [];
    }

    /** @param array<string, mixed> $values */
    private function remember(string $key, array $values): void
    {
        $state = $this->state();
        $state[$key] = $values + ($state[$key] ?? []);
        ($this->write)('state', $state);
    }

    // ── Lauf ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Fällige Sicherungen erstellen, prüfen und aufräumen.
     *
     * @return array{success: bool, busy: bool, error_code: string, error: string, results: list<array<string, mixed>>}
     */
    public function runDue(string $source = 'cron'): array
    {
        $settings = $this->settings();
        $empty = ['success' => true, 'busy' => false, 'error_code' => '', 'error' => '', 'results' => []];
        if (array_unique(array_column($settings['plans'], 'frequency')) === ['off']) {
            return $empty;
        }
        try {
            $lock = JobLock::acquire(self::LOCK, 14400, $source);
        } catch (JobLockException $e) {
            Logger::instance()->withChannel('backup')->error('Backup schedule lock could not be opened.', ['path' => $e->path(), 'reason' => $e->reason()]);

            return ['success' => false, 'error_code' => 'lock_unavailable', 'error' => 'Die Sperrdatei für den Zeitplan konnte nicht angelegt werden. ' . $e->advice()] + $empty;
        }
        if ($lock === null) {
            return ['success' => false, 'busy' => true, 'error_code' => 'lock_active', 'error' => JobLock::busyMessage(self::LOCK, 'Eine geplante Sicherung')] + $empty;
        }

        try {
            $results = [];
            foreach ($settings['plans'] as $type => $plan) {
                $result = $this->runPlan($type, $plan, $settings['full_cli_only']);
                if ($result !== null) {
                    $results[] = $result;
                }
            }
            if ($settings['verify_weekly']) {
                $verified = $this->verifyWeekly();
                if ($verified !== null) {
                    $results[] = $verified;
                }
            }
        } finally {
            $lock->release();
        }

        $failed = array_values(array_filter($results, static fn (array $row): bool => $row['status'] === 'failed'));
        $busy = array_values(array_filter($results, static fn (array $row): bool => $row['status'] === 'busy'));
        $first = $failed[0] ?? $busy[0] ?? null;

        return [
            'success' => $first === null,
            'busy' => $failed === [] && $busy !== [],
            'error_code' => (string) ($first['error_code'] ?? ''),
            'error' => (string) ($first['error'] ?? ''),
            'results' => $results,
        ];
    }

    /**
     * @param array<string, int|string> $plan
     * @return array<string, mixed>|null null = nicht fällig
     */
    private function runPlan(string $type, array $plan, bool $fullCliOnly): ?array
    {
        $now = ($this->clock)();
        $slot = self::dueSlot($plan, $now);
        $previous = $this->state()[$type] ?? [];
        $sameSlot = (int) ($previous['slot'] ?? 0) === $slot;
        $attempts = $sameSlot ? (int) ($previous['attempts'] ?? 0) : 0;
        if ($slot === null || ($sameSlot && (($previous['status'] ?? '') === 'ok' || $attempts >= self::MAX_ATTEMPTS))) {
            return null;
        }
        if ($type === 'full' && $fullCliOnly && !$this->isCli) {
            return null;
        }

        // Vor dem Lauf festhalten: Bricht der Prozess ab (Zeitlimit, Speicher), zählt der Versuch trotzdem.
        $this->remember($type, ['slot' => $slot, 'attempts' => $attempts + 1, 'status' => 'running', 'attempt_at' => $now, 'error' => '']);
        $result = $this->createAndVerify($type);
        if ($result['status'] === 'busy') {
            $this->remember($type, $previous + ['slot' => 0, 'attempts' => 0, 'status' => '', 'attempt_at' => 0, 'error' => '']);

            return ['type' => $type] + $result;
        }
        $finished = ['status' => $result['status'], 'error' => $result['error']];
        if ($result['status'] === 'ok') {
            $finished += ['success_at' => ($this->clock)(), 'name' => $result['name']];
        }
        $this->remember($type, $finished);
        $result['deleted'] = $result['status'] === 'ok' ? $this->applyRetention($type, $plan, $result['name']) : [];

        return ['type' => $type] + $result;
    }

    /** @return array{status: string, name: string, error_code: string, error: string} */
    private function createAndVerify(string $type): array
    {
        $fail = static fn (string $code, string $error, string $name = ''): array => ['status' => $code === 'lock_active' ? 'busy' : 'failed', 'name' => $name, 'error_code' => $code, 'error' => $error];
        $name = '';
        try {
            if (!($this->diskOk)()) {
                Hooks::doAction('cms_backup_failed', $type, 'disk_low');

                return $fail('disk_low', 'Zu wenig freier Speicher im Sicherungsverzeichnis.');
            }
            if (!$this->isCli && function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            $created = $this->backups()->createBackupWithOrigin($type, self::ORIGIN);
            if (empty($created['success'])) {
                return $fail((string) ($created['error_code'] ?? 'backup_failed'), (string) ($created['error'] ?? 'Sicherung fehlgeschlagen.'));
            }
            $name = (string) $created['name'];
            $problem = self::blockedReason($this->backups()->validateBackup($name));
            if ($problem === '') {
                return ['status' => 'ok', 'name' => $name, 'error_code' => '', 'error' => ''];
            }
            Hooks::doAction('cms_backup_failed', $type, 'verify_failed');

            return $fail('verify_failed', 'Die Sicherung ist nicht einspielbar. ' . $problem, $name);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->error('Geplante Sicherung gescheitert.', ['type' => $type, 'exception' => $e]);

            return $fail('backup_failed', 'Die geplante Sicherung ist gescheitert. Details stehen im Log-Kanal „backup“.', $name);
        }
    }

    /** Erster Grund, aus dem eine Prüfung sperrt; leer = einspielbar (Warnungen sperren nicht). */
    private static function blockedReason(array $validation): string
    {
        if (($validation['summary']['status'] ?? 'blocked') !== 'blocked') {
            return '';
        }
        foreach ((array) ($validation['checks'] ?? []) as $check) {
            if (($check['status'] ?? '') === 'blocked') {
                return trim((string) ($check['label'] ?? '') . ': ' . (string) ($check['detail'] ?? ''), ' :');
            }
        }
        $dryRun = (array) ($validation['restore_dry_run'] ?? []);

        return ($dryRun['status'] ?? '') === 'blocked' ? (string) ($dryRun['message'] ?? '') : 'Eine wichtige Tabelle fehlt im Dump.';
    }

    /**
     * Lokale Aufbewahrung: „letzte N“ und „nicht älter als D Tage“ (0 = aus), nur geplante Sicherungen dieser Art. Die eben
     * geprüfte Sicherung bleibt immer.
     *
     * @param array<string, int|string> $plan
     * @return list<string> gelöschte Sicherungen
     */
    private function applyRetention(string $type, array $plan, string $verified): array
    {
        $deleted = [];
        $victims = OffsiteBackupService::retentionVictims(
            $this->backups()->backupsByOrigin(self::ORIGIN, $type),
            (int) $plan['keep_last'],
            (int) $plan['keep_days'],
            ($this->clock)(),
            $verified
        );
        foreach ($victims as $name) {
            if ($this->backups()->deleteBackup($name)) {
                $deleted[] = $name;
            } else {
                Logger::instance()->withChannel('backup')->warning('Geplante Sicherung konnte nicht aufgeräumt werden.', ['backup' => $name]);
            }
        }
        if ($deleted !== []) {
            Logger::instance()->withChannel('backup')->info('Alte geplante Sicherungen entfernt.', ['type' => $type, 'deleted' => $deleted]);
        }

        return $deleted;
    }

    /** @return array<string, mixed>|null null = noch keine Woche her oder nichts zu prüfen */
    private function verifyWeekly(): ?array
    {
        $now = ($this->clock)();
        $state = $this->state();
        if ($now - (int) ($state['verify']['attempt_at'] ?? 0) < self::VERIFY_INTERVAL_SECONDS) {
            return null;
        }
        $candidates = $this->backups()->backupsByOrigin(self::ORIGIN, 'database') + $this->backups()->backupsByOrigin(self::ORIGIN, 'full');
        arsort($candidates);
        $name = (string) (array_key_first($candidates) ?? '');
        if ($name === '') {
            return null;
        }
        $this->remember('verify', ['attempt_at' => $now, 'status' => 'running', 'name' => $name, 'error' => '']);
        try {
            $validation = $this->backups()->validateBackup($name, true);
            $problem = self::blockedReason($validation);
            // Ohne das Recht CREATE DATABASE bleibt es bei der Prüfung der Dateien. Der Status taugt nicht als Kennzeichen: Eine
            // Warnung meldet der Trockenlauf auch bei Zeilenzahlen, die sich seit der Sicherung geändert haben.
            $partial = $problem === '' && empty($validation['restore_dry_run']['performed']);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup')->error('Wöchentliche Prüfung gescheitert.', ['backup' => $name, 'exception' => $e]);
            $problem = 'Die Prüfung ist gescheitert. Details stehen im Log-Kanal „backup“.';
            $partial = false;
        }
        $status = $problem !== '' ? 'failed' : ($partial ? 'partial' : 'ok');
        $this->remember('verify', ['status' => $status, 'error' => $problem]);
        Hooks::doAction('cms_backup_verified', $name, $problem === '');

        return ['type' => 'verify', 'status' => $status, 'name' => $name, 'error_code' => $problem !== '' ? 'verify_failed' : '', 'error' => $problem, 'deleted' => []];
    }

    // ── Auskunft ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Überfälligkeit je eingeschaltetem Plan; leer, wenn kein Plan läuft. Überfällig ist ein Plan, wenn sechs Stunden nach
     * dem Termin keine Sicherung seither vorliegt, auch wenn noch nie eine lief. Eine Vollsicherung deckt die Datenbank mit
     * ab, von Hand erstellte Sicherungen zählen mit.
     *
     * @return array<string, array{overdue: bool, due_at: int, latest: int}>
     */
    public function health(): array
    {
        $now = ($this->clock)();
        $health = [];
        $latest = null;
        foreach ($this->settings()['plans'] as $type => $plan) {
            if ($plan['frequency'] === 'off') {
                continue;
            }
            $latest ??= $this->backups()->latestByType();
            $last = $type === 'database' ? max($latest['database'], $latest['full']) : $latest['full'];
            // Der jüngste Termin, dessen Schonfrist abgelaufen ist.
            $slot = self::dueSlot($plan, $now - self::GRACE_SECONDS);
            $health[$type] = ['overdue' => $slot !== null && $last < $slot, 'due_at' => (int) $slot, 'latest' => $last];
        }

        return $health;
    }

    /**
     * Daten für die Karte „Zeitplan“.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $settings = $this->settings();
        $state = $this->state();
        $now = ($this->clock)();
        $running = JobLock::isHeld(self::LOCK);
        $plans = [];
        foreach ($settings['plans'] as $type => $plan) {
            $row = $state[$type] ?? [];
            $status = (string) ($row['status'] ?? '');
            // Ohne gehaltene Sperre lief kein Prozess zu Ende: abgebrochen.
            if ($status === 'running' && !$running) {
                $status = 'aborted';
            }
            $slot = self::dueSlot($plan, $now);
            $open = $slot !== null && ((int) ($row['slot'] ?? 0) !== $slot
                || ($status !== 'ok' && (int) ($row['attempts'] ?? 0) < self::MAX_ATTEMPTS));
            $plans[$type] = $plan + [
                'label' => self::TYPES[$type],
                'status' => $status,
                'attempt_at' => (int) ($row['attempt_at'] ?? 0),
                'success_at' => (int) ($row['success_at'] ?? 0),
                'name' => (string) ($row['name'] ?? ''),
                'error' => (string) ($row['error'] ?? ''),
                'next_at' => self::slot($plan, $now, 1),
                'pending' => $open,
            ];
        }

        return [
            'plans' => $plans,
            'full_cli_only' => $settings['full_cli_only'],
            'verify_weekly' => $settings['verify_weekly'],
            'verify' => ($state['verify'] ?? []) + ['attempt_at' => 0, 'status' => '', 'name' => '', 'error' => ''],
        ];
    }
}
