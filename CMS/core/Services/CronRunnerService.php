<?php
declare(strict_types=1);

namespace CMS\Services;

use CMS\Bootstrap;
use CMS\Hooks;
use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use CMS\Ops\OpsContext;
use CMS\Services\Content\ChangeSource;

if (!defined('ABSPATH')) {
    exit;
}

final class CronRunnerService
{
    private static ?self $instance = null;
    private const HOURLY_CRON_EXPRESSION = '0 * * * *';
    private const DAILY_CRON_EXPRESSION = '15 2 * * *';

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:4): getrennte Sperren je Aufgabenfamilie. `cron` schützt Hooks,
     * stündliche, tägliche und Feed-Aufgaben; `mail-queue` nur die Verarbeitung der Mail-Queue. Ist die
     * Lauf-Sperre durch eine lange Aufgabe belegt, verarbeitet ein Mail-Queue-Aufruf trotzdem die Queue.
     * Seit 4.3 (W1.1) benannte Sperren über `JobLock` unter `cache/locks/`; die 4.2-Dateien `cache/.cron-run.lock`
     * und `cache/.cron-mail.lock` prüft `JobLock` für den Übergang mit.
     */
    private const RUN_LOCK = 'cron';
    private const MAIL_LOCK = 'mail-queue';

    /** Anzeigedauer, ab der ein Lauf als überfällig gilt; bricht keine Sperre (siehe `JobLock`). */
    private const LOCK_TTL_SECONDS = [
        self::RUN_LOCK => 3600,
        self::MAIL_LOCK => 900,
    ];

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:2): Zeitbudget je Abschnitt (Mail-Queue, stündlich, täglich) bei Web-Cron,
     * damit max_execution_time (Standard 30 s) die Medien-Budgets der stündlichen Hooks nicht mit einem Fatal Error
     * abbricht. Ein höheres Limit des Servers bleibt erhalten, 0 (unbegrenzt) ebenfalls.
     */
    public const WEB_TIME_LIMIT_SECONDS = 300;

    /**
     * Audit 4.3.6 UPD-04: Zeitpunkt des letzten Laufs als root (Gruppe `cron`; leer = letzter Lauf als anderer Benutzer).
     * Seit 4.4.0 weist `cron.php` einen solchen Aufruf auf der Konsole ab ({@see self::refusesRoot()}), außer mit der
     * Konstante `CMS_CRON_ALLOW_ROOT`. Übrige Läufe als root (Webserver als root, `cli.php --allow-root`) warnen nur.
     */
    public const ROOT_RUN_SETTING = 'last_root_run_at';
    public const HOOK_RAN_AS_ROOT = 'cms_cron_ran_as_root';
    public const HOOK_RAN_AS_USER = 'cms_cron_ran_as_user';

    /** Release-Prüfung 4.1.0 (PERF, batch:2): Ende des aktuellen Zeitbudgets (microtime), null = unbegrenzt. */
    private static ?float $deadline = null;
    /** Hinweis der letzten JobLockException (Audit 4.3 OPS-01) für die Meldung `lock_unavailable`. */
    private string $lastLockAdvice = '';

    /**
     * @return list<string>
     */
    public function getSupportedTasks(): array
    {
        return ['all', 'mail-queue', 'hourly', 'daily', 'feeds', 'cms_cron_mail_queue', 'cms_cron_hourly', 'cms_cron_daily', 'cms_cron_feeds'];
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:2): Verbleibende Sekunden des aktuellen Cron-Zeitbudgets, null = unbegrenzt
     * (CLI oder max_execution_time 0). Hooks mit eigenen Budgets (z. B. Medien-Regeneration) können sich daran halten.
     */
    public static function remainingSeconds(): ?float
    {
        return self::$deadline !== null ? max(0.0, self::$deadline - microtime(true)) : null;
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:2): Neues Zeitbudget für einen Cron-Abschnitt (nur Web-SAPI).
     * Liefert das gesetzte Limit in Sekunden, 0 = unbegrenzt bzw. unverändert.
     */
    public static function resolveWebTimeLimit(int $currentLimit, int $minimum = self::WEB_TIME_LIMIT_SECONDS): int
    {
        return $currentLimit <= 0 ? 0 : max($minimum, $currentLimit);
    }

    private function extendTimeLimitForWeb(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }

        $limit = self::resolveWebTimeLimit((int) ini_get('max_execution_time'));
        if ($limit <= 0) {
            self::$deadline = null;

            return;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit($limit);
        }
        self::$deadline = microtime(true) + $limit;
    }

    /**
     * @param array{task?:mixed,limit?:mixed,force?:mixed,mode?:mixed,source?:mixed} $options
        * @return array{success:bool,task:string,mode:string,source:string,result:array<string,mixed>,error?:string,error_code?:string}
     */
    public function run(array $options = []): array
    {
        // Auch „Jetzt ausführen“ in der Verwaltung ist ein Lauf des Systems, nicht der angemeldeten Person (4.5.0).
        return ChangeSource::during(ChangeSource::SYSTEM, fn (): array => $this->runTask($options));
    }

    /**
     * @param array{task?:mixed,limit?:mixed,force?:mixed,mode?:mixed,source?:mixed} $options
     * @return array{success:bool,task:string,mode:string,source:string,result:array<string,mixed>,error?:string,error_code?:string}
     */
    private function runTask(array $options): array
    {
        $task = $this->normalizeTask($options['task'] ?? 'all');
        $limit = $this->normalizeLimit($options['limit'] ?? null);
        $force = !empty($options['force']);
        $mode = trim((string) ($options['mode'] ?? (PHP_SAPI === 'cli' ? 'cli' : 'web')));
        $mode = $mode !== '' ? $mode : (PHP_SAPI === 'cli' ? 'cli' : 'web');
        $source = trim((string) ($options['source'] ?? 'cron-runner'));
        $source = $source !== '' ? $source : 'cron-runner';

        $result = [
            'mail_queue' => null,
            'mail_queue_after_hourly' => null,
            'hourly' => null,
            'daily' => null,
            'feeds' => null,
            'feed_queue_recovery' => null,
            'feed_queue' => null,
            'hook' => null,
        ];

        $supportedTasks = $this->getSupportedTasks();
        $isGenericCronHook = str_starts_with($task, 'cms_cron_');
        if (!$isGenericCronHook && !in_array($task, $supportedTasks, true)) {
            return [
                'success' => false,
                'task' => $task,
                'mode' => $mode,
                'source' => $source,
                'result' => $result,
                'error_code' => 'invalid_task',
                'error' => 'Unbekannte Cron-Task. Unterstützt werden aktuell "all", "mail-queue", "hourly", "daily", "feeds" und generische "cms_cron_*"-Hooks.',
            ];
        }

        $isMailQueueTask = in_array($task, ['mail-queue', 'cms_cron_mail_queue'], true);
        $isAllTask = $task === 'all';

        // Release-Prüfung 4.1.0 (PERF, batch:2): Web-Cron gegen max_execution_time und Verbindungsabbruch absichern.
        $this->extendTimeLimitForWeb();

        $lockHandle = $this->acquireLock(self::RUN_LOCK, $mode . ':' . $source);
        if ($lockHandle === false) {
            // Sperrdatei nicht anlegbar: nicht als „bereits aktiv“ melden, sonst laufen Aufgaben unbemerkt nie.
            $this->recordRunStatus(false, $task, 'Sperrdatei nicht anlegbar');

            return $this->lockUnavailableResponse($task, $mode, $source, $result);
        }

        if ($lockHandle === null) {
            // Release-Prüfung 4.1.0 (PERF, batch:4): Lange stündliche/tägliche Läufe blockieren die Mail-Queue nicht
            // mehr; ein Mail-Queue-Aufruf verarbeitet die Queue unter eigener Sperre und überspringt den Rest.
            // Direkte Läufe aus dem Admin melden weiterhin „bereits aktiv“, damit keine Teilausführung als Erfolg gilt.
            if (($isMailQueueTask || $isAllTask) && !str_starts_with($mode, 'admin')) {
                return $this->runMailQueueOnly($task, $limit, $force, $mode, $source, $result);
            }

            return $this->lockActiveResponse($task, $mode, $source, $result);
        }

        // 4.3.0 (W1.5): Audit-Einträge während des Laufs tragen Quelle `cron`, OS-Benutzer und Task.
        $previousContext = OpsContext::activate(OpsContext::forProcess('cron', 'cron:' . $task));

        try {
            Bootstrap::instance();
            self::recordRunUser(OpsContext::effectiveUid(), OpsContext::detectOsUser(), $task, $source);

            $queue = MailQueueService::getInstance();
            $settings = SettingsService::getInstance();
            $isHourlyTask = in_array($task, ['hourly', 'cms_cron_hourly'], true);
            $isDailyTask = in_array($task, ['daily', 'cms_cron_daily'], true);
            $isFeedTask = in_array($task, ['feeds', 'cms_cron_feeds'], true);
            $shouldRunLegacyHourlyBridge = $task === 'mail-queue'
                && $settings->getBool('cron', 'mail_queue_triggers_hourly', true);
            $shouldRunLegacyDailyBridge = $task === 'mail-queue'
                && $settings->getBool('cron', 'mail_queue_triggers_daily', true);

            if ($isMailQueueTask || $isAllTask) {
                $result['mail_queue'] = $this->processMailQueueLocked($queue, $limit, $force);

                Hooks::doAction('cms_cron_mail_queue', [
                    'limit' => $limit,
                    'force' => $force,
                    'source' => $source,
                    'mode' => $mode,
                    'mail_queue_already_handled' => true,
                ]);
            }

            if ($isHourlyTask || $isAllTask || $shouldRunLegacyHourlyBridge) {
                $this->extendTimeLimitForWeb();
                $result['hourly'] = $this->runHourlyHooks($settings, $force);
                if ($shouldRunLegacyHourlyBridge && is_array($result['hourly'])) {
                    $result['hourly']['compatibility_mode'] = 'mail_queue_triggers_hourly';
                }
            }

            if ($isDailyTask || $isAllTask || $shouldRunLegacyDailyBridge) {
                $this->extendTimeLimitForWeb();
                $result['daily'] = $this->runDailyHooks($settings, $force);
                if ($shouldRunLegacyDailyBridge && is_array($result['daily'])) {
                    $result['daily']['compatibility_mode'] = 'mail_queue_triggers_daily';
                }
            }

            if (is_array($result['hourly'])
                && !empty($result['hourly']['executed'])
                && ($queue->isEnabled() || $force)) {
                $result['mail_queue_after_hourly'] = $this->processMailQueueLocked($queue, $limit, $force);
            }

            // Die Feed-Abruf-Queue des Cores hängt an `cms_cron_mail_queue`/`cms_cron_hourly` (FeatureHooks\FeedHooks)
            // und setzt hängende Aufträge selbst zurück; `feed_queue*` bleiben für die Ergebnisstruktur erhalten.

            if ($isFeedTask) {
                $result['feeds'] = $this->runFeedCronTask($limit, $force, $mode, $source);
            }

            if ($isGenericCronHook && !in_array($task, ['cms_cron_mail_queue', 'cms_cron_hourly', 'cms_cron_daily', 'cms_cron_feeds'], true)) {
                $result['hook'] = $this->runGenericHook($task, $limit, $force, $mode, $source);
            }

            $success = true;
            if (is_array($result['mail_queue']) && array_key_exists('success', $result['mail_queue'])) {
                $success = $success && !empty($result['mail_queue']['success']);
            }
            if (is_array($result['mail_queue_after_hourly']) && array_key_exists('success', $result['mail_queue_after_hourly'])) {
                $success = $success && !empty($result['mail_queue_after_hourly']['success']);
            }
            if (is_array($result['hourly']) && array_key_exists('success', $result['hourly'])) {
                $success = $success && !empty($result['hourly']['success']);
            }
            if (is_array($result['daily']) && array_key_exists('success', $result['daily'])) {
                $success = $success && !empty($result['daily']['success']);
            }
            if (is_array($result['feeds']) && array_key_exists('success', $result['feeds'])) {
                $success = $success && !empty($result['feeds']['success']);
            }
            if (is_array($result['hook']) && array_key_exists('success', $result['hook'])) {
                $success = $success && !empty($result['hook']['success']);
            }
            if (is_array($result['feed_queue']) && array_key_exists('success', $result['feed_queue'])) {
                $success = $success && !empty($result['feed_queue']['success']);
            }
            if (is_array($result['feed_queue_recovery']) && array_key_exists('success', $result['feed_queue_recovery'])) {
                $success = $success && !empty($result['feed_queue_recovery']['success']);
            }

            $failedSteps = [];
            foreach ($result as $step => $stepResult) {
                if (is_array($stepResult) && array_key_exists('success', $stepResult) && empty($stepResult['success'])) {
                    $failedSteps[] = (string) $step;
                }
            }
            $this->recordRunStatus($success, $task, $failedSteps === [] ? '' : 'Fehlgeschlagene Schritte: ' . implode(', ', $failedSteps));

            return [
                'success' => $success,
                'task' => $task,
                'mode' => $mode,
                'source' => $source,
                'result' => $result,
            ];
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('cron')->error('Cron execution failed.', [
                'exception_class' => get_class($e),
                'exception_message' => $this->truncateForLog($e->getMessage()),
                'file' => $this->truncateForLog($e->getFile(), 220),
                'line' => (int) $e->getLine(),
                'task' => $task,
                'mode' => $mode,
                'source' => $source,
            ]);

            $this->recordRunStatus(false, $task, 'Ausnahme: ' . get_class($e));

            return [
                'success' => false,
                'task' => $task,
                'mode' => $mode,
                'source' => $source,
                'result' => $result,
                'error_code' => 'exception',
                'error' => 'Cron-Lauf fehlgeschlagen. Details wurden intern protokolliert.',
            ];
        } finally {
            OpsContext::restore($previousContext);
            $this->releaseLock($lockHandle);
        }
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:4): Nur die Mail-Queue verarbeiten, während ein anderer Cron-Lauf die
     * Lauf-Sperre hält. Hooks, stündliche und tägliche Aufgaben folgen im nächsten freien Lauf.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function runMailQueueOnly(string $task, ?int $limit, bool $force, string $mode, string $source, array $result): array
    {
        $mailLock = $this->acquireLock(self::MAIL_LOCK, $mode . ':' . $source);
        if ($mailLock === false) {
            return $this->lockUnavailableResponse($task, $mode, $source, $result);
        }
        if ($mailLock === null) {
            return $this->lockActiveResponse($task, $mode, $source, $result);
        }

        try {
            Bootstrap::instance();
            // Verifier 4.3.6 (UPD-04): Auch dieser Lauf legt Dateien an (Queue, Logs, Cache); ein Lauf als root wird wie in run() festgehalten.
            self::recordRunUser(OpsContext::effectiveUid(), OpsContext::detectOsUser(), $task, $source);
            $result['mail_queue'] = MailQueueService::getInstance()->handleCronHook([
                'limit' => $limit,
                'force' => $force,
            ]);

            return [
                'success' => !is_array($result['mail_queue']) || !array_key_exists('success', $result['mail_queue']) || !empty($result['mail_queue']['success']),
                'task' => $task,
                'mode' => $mode,
                'source' => $source,
                'result' => $result,
                'mail_queue_only' => true,
                'notice' => 'Cron-Lauf bereits aktiv: nur die Mail-Queue wurde verarbeitet.',
            ];
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('cron')->error('Cron mail queue run failed.', [
                'exception_class' => get_class($e),
                'exception_message' => $this->truncateForLog($e->getMessage()),
                'task' => $task,
                'mode' => $mode,
                'source' => $source,
            ]);

            return [
                'success' => false,
                'task' => $task,
                'mode' => $mode,
                'source' => $source,
                'result' => $result,
                'error_code' => 'exception',
                'error' => 'Cron-Lauf fehlgeschlagen. Details wurden intern protokolliert.',
            ];
        } finally {
            $this->releaseLock($mailLock);
        }
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:4): Mail-Queue unter der Mail-Sperre verarbeiten. Verarbeitet gerade ein
     * paralleler Aufruf die Queue, wird übersprungen (die Jobs bleiben fällig); ohne anlegbare Sperrdatei wie bisher.
     *
     * @return array<string, mixed>
     */
    private function processMailQueueLocked(MailQueueService $queue, ?int $limit, bool $force): array
    {
        $mailLock = $this->acquireLock(self::MAIL_LOCK, 'cron');
        if ($mailLock === null) {
            return [
                'success' => true,
                'skipped' => true,
                'message' => 'Mail-Queue wird gerade von einem parallelen Cron-Lauf verarbeitet.',
                'worker' => 'cron',
                'claimed' => 0,
                'sent' => 0,
                'retried' => 0,
                'failed_final' => 0,
                'released_stale' => 0,
                'processed' => 0,
            ];
        }

        try {
            return $queue->handleCronHook([
                'limit' => $limit,
                'force' => $force,
            ]);
        } finally {
            $this->releaseLock($mailLock === false ? null : $mailLock);
        }
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function lockUnavailableResponse(string $task, string $mode, string $source, array $result): array
    {
        $lockError = function_exists('__') ? (string) __('cron.runner.lock_unavailable') : '';
        $advice = $this->lastLockAdvice !== '' ? ' ' . $this->lastLockAdvice : '';

        return [
            'success' => false,
            'task' => $task,
            'mode' => $mode,
            'source' => $source,
            'result' => $result,
            'error_code' => 'lock_unavailable',
            'error' => ($lockError !== '' && $lockError !== 'cron.runner.lock_unavailable'
                ? $lockError
                : 'Cron-Sperrdatei konnte nicht angelegt werden. Details wurden intern protokolliert.') . $advice,
        ];
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function lockActiveResponse(string $task, string $mode, string $source, array $result): array
    {
        return [
            'success' => false,
            'task' => $task,
            'mode' => $mode,
            'source' => $source,
            'result' => $result,
            'error_code' => 'lock_active',
            'error' => 'Cron-Lauf bereits aktiv.',
        ];
    }

    /**
     * Letzten Cron-Lauf für Systemhinweise festhalten (Gruppe `cron`: last_run_at/_status/_task/last_error).
     */
    private function recordRunStatus(bool $success, string $task, string $error): void
    {
        try {
            $settings = SettingsService::getInstance();
            $settings->set('cron', 'last_run_at', (string) time());
            $settings->set('cron', 'last_run_status', $success ? 'ok' : 'failed');
            $settings->set('cron', 'last_run_task', $task);
            $settings->set('cron', 'last_error', $success ? '' : $this->truncateForLog($error, 300));
        } catch (\Throwable) {
            // Statusprotokoll darf den Cron-Lauf nie beeinträchtigen.
        }
        // 4.3.0 (W1.5): Anknüpfung für die Alarme `cron.failed:<task>` und deren Entwarnung.
        $this->notify('cms_cron_run_finished', $task, $success);
    }

    /**
     * Audit 4.3.6 UPD-04: Lauf als root festhalten. Als root gehören neu angelegte Dateien (Cache, Sperren, Sicherungen,
     * Logs) root und sind für PHP im Webserver danach nicht mehr schreibbar. Gewarnt wird über Log-Kanal `cron`, Einstellung
     * `cron.last_root_run_at` und Alarm `cron.as_root`; ein späterer Lauf als anderer Benutzer setzt die Warnung zurück.
     * Unbekannte Kennung (null, ohne posix und /proc) ändert nichts.
     */
    public static function recordRunUser(?int $uid, string $user, string $task = 'all', string $source = 'cron-runner'): void
    {
        if ($uid === null) {
            return;
        }
        try {
            $settings = SettingsService::getInstance();
            if ($uid === 0 && !self::rootAllowed()) {
                \CMS\Logger::instance()->withChannel('cron')->warning('Cron läuft als root. Neue Dateien gehören dann root und sind für PHP im Webserver nicht mehr schreibbar. Den Cron in der Crontab des Webserver-Benutzers eintragen (crontab -u <Webserver-Benutzer> -e). Seit 4.4.0 weist cron.php den Aufruf als root ab (Ausnahme: Konstante CMS_CRON_ALLOW_ROOT).', [
                    'task' => $task,
                    'source' => $source,
                ]);
                $settings->set('cron', self::ROOT_RUN_SETTING, (string) time());
                Hooks::doAction(self::HOOK_RAN_AS_ROOT, $task, $source);

                return;
            }
            if ($settings->getString('cron', self::ROOT_RUN_SETTING, '') !== '') {
                $settings->set('cron', self::ROOT_RUN_SETTING, '');
                Hooks::doAction(self::HOOK_RAN_AS_USER, $user);
            }
        } catch (\Throwable) {
            // Die Warnung darf den Cron-Lauf nie beeinträchtigen.
        }
    }

    /** Bewusst als root erlaubt (z. B. Container, in denen auch PHP als root läuft)? */
    public static function rootAllowed(): bool
    {
        return defined('CMS_CRON_ALLOW_ROOT') && constant('CMS_CRON_ALLOW_ROOT') === true;
    }

    /** Muss `cron.php` diesen Aufruf abweisen? Nur Konsole; unbekannte Kennung (null) sperrt nicht. */
    public static function refusesRoot(?int $uid, string $sapi = PHP_SAPI): bool
    {
        return $sapi === 'cli' && $uid === 0 && !self::rootAllowed();
    }

    /**
     * Abgewiesenen Lauf nur in der Datenbank festhalten: Eine Logdatei gehörte sonst root. Der Admin zeigt ihn als
     * gescheiterten Cron-Lauf, `status` und `check` nennen die Ursache.
     */
    public static function recordRefusedRootRun(string $task): void
    {
        self::getInstance()->recordRunStatus(false, $task, 'Als root gestartet und abgewiesen. Den Cron in der Crontab des Webserver-Benutzers eintragen.');
        try {
            SettingsService::getInstance()->set('cron', self::ROOT_RUN_SETTING, (string) time());
        } catch (\Throwable) {
        }
    }

    /** Audit 4.3.6 UPD-04: Unix-Zeit des letzten Cron-Laufs als root, 0 = keiner bzw. seither als anderer Benutzer. */
    public static function lastRootRunAt(): int
    {
        return (int) SettingsService::getInstance()->getString('cron', self::ROOT_RUN_SETTING, '0');
    }

    /** Löst eine Anknüpfung aus; ein werfender Listener bricht den Cron-Lauf nicht ab. */
    private function notify(string $action, mixed ...$args): void
    {
        try {
            Hooks::doAction($action, ...$args);
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('cron')->warning('Cron notification listener failed.', [
                'action' => $action,
                'exception_class' => get_class($e),
            ]);
        }
    }

    private function normalizeTask(mixed $task): string
    {
        $task = strtolower(trim((string) $task));
        if ($task === '' || $task === 'default') {
            return 'all';
        }

        if (str_starts_with($task, 'hook:')) {
            $task = substr($task, 5);
        }

        $task = preg_replace('/[^a-z0-9_-]+/', '', $task) ?? '';

        return $task !== '' ? $task : 'all';
    }

    private function normalizeLimit(mixed $limit): ?int
    {
        if ($limit === null || $limit === '') {
            return null;
        }

        $normalized = filter_var($limit, FILTER_VALIDATE_INT);
        if ($normalized === false) {
            return null;
        }

        return min(100, max(1, (int) $normalized));
    }

    /**
     * Benannte Sperre über `JobLock` (unter `cache/locks/` bzw. `CMS_LOCK_PATH`): unabhängig von sys_get_temp_dir()
     * und open_basedir.
     *
     * @return JobLock|false|null Sperre; false = Sperrdatei nicht anlegbar (protokolliert); null = Sperre belegt
     */
    private function acquireLock(string $lockName, string $source): JobLock|false|null
    {
        $this->lastLockAdvice = '';
        try {
            return JobLock::acquire($lockName, self::LOCK_TTL_SECONDS[$lockName] ?? 3600, $source);
        } catch (JobLockException $e) {
            \CMS\Logger::instance()->withChannel('cron')->error('Cron lock file could not be opened.', [
                'lock' => $lockName,
                'path' => $e->path(),
                'reason' => $e->reason(),
            ]);
            // Audit 4.3 OPS-01 (4.3.3): Meldung mit Ursache (etwa „für alle beschreibbar“), nicht nur „Schreibrechte“.
            $this->lastLockAdvice = $e->advice();

            return false;
        }
    }

    private function releaseLock(JobLock|false|null $lock): void
    {
        if ($lock instanceof JobLock) {
            $lock->release();
        }
    }

    private function runHourlyHooks(SettingsService $settings, bool $forceRun): array
    {
        $scheduleExpression = $this->getHourlyScheduleExpression($settings);
        $cronAdapter = CronExpressionAdapter::getInstance();
        $lastRunRaw = $settings->getString('cron', 'hourly_last_run', '');
        $lastRunTs = $lastRunRaw !== '' ? strtotime($lastRunRaw) : false;
        // Ortszeit: Nach einem Wechsel der Zeitzone kann der letzte Lauf scheinbar in der Zukunft liegen und bremste sonst den nächsten.
        $lastRunTs = $lastRunTs !== false && $lastRunTs > time() ? false : $lastRunTs;
        $isDueResult = $this->resolveHourlyDueState($cronAdapter, $scheduleExpression, $lastRunTs, $forceRun);

        if (!$isDueResult['is_due']) {
            return [
                'success' => true,
                'executed' => false,
                'skipped' => true,
                'reason' => 'Stündlicher Hook ist noch nicht fällig.',
                'last_run' => $lastRunRaw,
                'next_due_in_seconds' => $isDueResult['next_due_in_seconds'],
                'schedule_expression' => $scheduleExpression,
                'scheduler' => $isDueResult['scheduler'],
            ];
        }

        // Release-Prüfung 4.1.0 (PERF, batch:2): Zeitpunkt vor den Hooks festhalten. Bricht ein Hook mit einem Fatal
        // Error (z. B. max_execution_time) ab, gilt der Lauf trotzdem als erfolgt; sonst liefe die ganze stündliche
        // Kette über die Mail-Queue-Brücke jede Minute erneut.
        $executedAt = date('Y-m-d H:i:s');
        $settings->set('cron', 'hourly_last_run', $executedAt, false, 0);

        $failedCallbacks = $this->runCronHookIsolated('cms_cron_hourly');
        if ($failedCallbacks > 0) {
            return [
                'success' => false,
                'executed' => true,
                'skipped' => false,
                'executed_at' => $executedAt,
                'failed_callbacks' => $failedCallbacks,
                'error' => 'Stündlicher Hook: ' . $failedCallbacks . ' Callback(s) fehlgeschlagen. Details wurden intern protokolliert.',
                'schedule_expression' => $scheduleExpression,
                'scheduler' => $isDueResult['scheduler'],
                'next_due_in_seconds' => $this->computeNextDueInSeconds($cronAdapter, $scheduleExpression, time()),
            ];
        }

        return [
            'success' => true,
            'executed' => true,
            'skipped' => false,
            'executed_at' => $executedAt,
            'schedule_expression' => $scheduleExpression,
            'scheduler' => $isDueResult['scheduler'],
            'next_due_in_seconds' => $this->computeNextDueInSeconds($cronAdapter, $scheduleExpression, time()),
        ];
    }

    /**
     * Audit 4.2.0 (42X-15): Jeder Listener eines Cron-Hooks läuft einzeln abgesichert. Wirft einer, laufen die übrigen
     * weiter (vorher brach der erste werfende Listener den ganzen Hook ab, stündlich sogar den restlichen Lauf); der
     * Fehler wird protokolliert und der Schritt als fehlgeschlagen gemeldet.
     *
     * @return int Anzahl der gescheiterten Listener
     */
    private function runCronHookIsolated(string $hook): int
    {
        $failed = 0;
        Hooks::doActionIsolated($hook, function (\Throwable $e) use ($hook, &$failed): void {
            ++$failed;
            \CMS\Logger::instance()->withChannel('cron')->warning('Cron hook callback failed.', [
                'hook' => $hook,
                'exception_class' => get_class($e),
                'exception_message' => $this->truncateForLog($e->getMessage()),
            ]);
            // 4.3.0 (W1.5): Anknüpfung für den Alarm `cron.callback_failed:<hook>`; nur Hook-Name und Klassenname.
            $this->notify('cms_cron_callback_failed', $hook, $e::class);
        });
        // 4.3.0 (W3.3): Ende des Hooks mit Anzahl gescheiterter Listener; 0 entwarnt `cron.callback_failed:<hook>`.
        $this->notify('cms_cron_hook_finished', $hook, $failed);

        return $failed;
    }

    private function getHourlyScheduleExpression(SettingsService $settings): string
    {
        $configured = trim($settings->getString('cron', 'hourly_expression', self::HOURLY_CRON_EXPRESSION));

        return $configured !== '' ? $configured : self::HOURLY_CRON_EXPRESSION;
    }

    /**
     * @return array{is_due:bool,next_due_in_seconds:?int,scheduler:string}
     */
    private function resolveHourlyDueState(CronExpressionAdapter $adapter, string $expression, int|false $lastRunTs, bool $forceRun): array
    {
        if ($forceRun) {
            return [
                'is_due' => true,
                'next_due_in_seconds' => 0,
                'scheduler' => 'forced',
            ];
        }

        if ($adapter->isLibraryAvailable() && $adapter->isValid($expression)) {
            if ($lastRunTs === false) {
                return [
                    'is_due' => true,
                    'next_due_in_seconds' => 0,
                    'scheduler' => 'poliander-cron',
                ];
            }

            $nextRun = $adapter->getNextRunTimestamp($expression, (int) $lastRunTs);
            if ($nextRun === null) {
                return [
                    'is_due' => true,
                    'next_due_in_seconds' => null,
                    'scheduler' => 'fallback-interval',
                ];
            }

            $remaining = max(0, $nextRun - time());
            return [
                'is_due' => $remaining === 0,
                'next_due_in_seconds' => $remaining,
                'scheduler' => 'poliander-cron',
            ];
        }

        if ($lastRunTs === false) {
            return [
                'is_due' => true,
                'next_due_in_seconds' => null,
                'scheduler' => 'fallback-interval',
            ];
        }

        $ageSeconds = max(0, time() - (int) $lastRunTs);
        return [
            'is_due' => $ageSeconds >= 3600,
            'next_due_in_seconds' => max(0, 3600 - $ageSeconds),
            'scheduler' => 'fallback-interval',
        ];
    }

    private function computeNextDueInSeconds(CronExpressionAdapter $adapter, string $expression, int $anchorTimestamp): ?int
    {
        if ($adapter->isLibraryAvailable() && $adapter->isValid($expression)) {
            $nextRun = $adapter->getNextRunTimestamp($expression, $anchorTimestamp);
            if ($nextRun !== null) {
                return max(0, $nextRun - time());
            }
        }

        return 3600;
    }

    private function runDailyHooks(SettingsService $settings, bool $forceRun): array
    {
        $scheduleExpression = $this->getDailyScheduleExpression($settings);
        $cronAdapter = CronExpressionAdapter::getInstance();
        $lastRunRaw = $settings->getString('cron', 'daily_last_run', '');
        $lastRunTs = $lastRunRaw !== '' ? strtotime($lastRunRaw) : false;
        // Ortszeit: Nach einem Wechsel der Zeitzone kann der letzte Lauf scheinbar in der Zukunft liegen und bremste sonst den nächsten.
        $lastRunTs = $lastRunTs !== false && $lastRunTs > time() ? false : $lastRunTs;
        $isDueResult = $this->resolveDailyDueState($cronAdapter, $scheduleExpression, $lastRunTs, $forceRun);

        if (!$isDueResult['is_due']) {
            return [
                'success' => true,
                'executed' => false,
                'skipped' => true,
                'reason' => 'Täglicher Hook ist noch nicht fällig.',
                'last_run' => $lastRunRaw,
                'next_due_in_seconds' => $isDueResult['next_due_in_seconds'],
                'schedule_expression' => $scheduleExpression,
                'scheduler' => $isDueResult['scheduler'],
            ];
        }

        // Release-Prüfung 4.1.0 (PERF, batch:2): wie stündlich vor den Hooks festhalten (Fatal Error oder Ausnahme
        // führen nicht mehr zur Wiederholung jede Minute, sondern zum nächsten regulären Termin).
        $executedAt = date('Y-m-d H:i:s');
        $settings->set('cron', 'daily_last_run', $executedAt, false, 0);

        $failedCallbacks = $this->runCronHookIsolated('cms_cron_daily');
        if ($failedCallbacks > 0) {
            return [
                'success' => false,
                'executed' => true,
                'skipped' => false,
                'failed_callbacks' => $failedCallbacks,
                'error' => 'Täglicher Hook: ' . $failedCallbacks . ' Callback(s) fehlgeschlagen. Details wurden intern protokolliert.',
                'schedule_expression' => $scheduleExpression,
                'scheduler' => $isDueResult['scheduler'],
            ];
        }

        return [
            'success' => true,
            'executed' => true,
            'skipped' => false,
            'executed_at' => $executedAt,
            'schedule_expression' => $scheduleExpression,
            'scheduler' => $isDueResult['scheduler'],
            'next_due_in_seconds' => $this->computeNextDailyDueInSeconds($cronAdapter, $scheduleExpression, time()),
        ];
    }

    private function getDailyScheduleExpression(SettingsService $settings): string
    {
        $configured = trim($settings->getString('cron', 'daily_expression', self::DAILY_CRON_EXPRESSION));

        return $configured !== '' ? $configured : self::DAILY_CRON_EXPRESSION;
    }

    /**
     * @return array{is_due:bool,next_due_in_seconds:?int,scheduler:string}
     */
    private function resolveDailyDueState(CronExpressionAdapter $adapter, string $expression, int|false $lastRunTs, bool $forceRun): array
    {
        if ($forceRun) {
            return [
                'is_due' => true,
                'next_due_in_seconds' => 0,
                'scheduler' => 'forced',
            ];
        }

        if ($adapter->isLibraryAvailable() && $adapter->isValid($expression)) {
            if ($lastRunTs === false) {
                return [
                    'is_due' => true,
                    'next_due_in_seconds' => 0,
                    'scheduler' => 'poliander-cron',
                ];
            }

            $nextRun = $adapter->getNextRunTimestamp($expression, (int) $lastRunTs);
            if ($nextRun === null) {
                return [
                    'is_due' => true,
                    'next_due_in_seconds' => null,
                    'scheduler' => 'fallback-interval',
                ];
            }

            $remaining = max(0, $nextRun - time());
            return [
                'is_due' => $remaining === 0,
                'next_due_in_seconds' => $remaining,
                'scheduler' => 'poliander-cron',
            ];
        }

        if ($lastRunTs === false) {
            return [
                'is_due' => true,
                'next_due_in_seconds' => null,
                'scheduler' => 'fallback-interval',
            ];
        }

        $ageSeconds = max(0, time() - (int) $lastRunTs);
        return [
            'is_due' => $ageSeconds >= 86400,
            'next_due_in_seconds' => max(0, 86400 - $ageSeconds),
            'scheduler' => 'fallback-interval',
        ];
    }

    private function computeNextDailyDueInSeconds(CronExpressionAdapter $adapter, string $expression, int $anchorTimestamp): ?int
    {
        if ($adapter->isLibraryAvailable() && $adapter->isValid($expression)) {
            $nextRun = $adapter->getNextRunTimestamp($expression, $anchorTimestamp);
            if ($nextRun !== null) {
                return max(0, $nextRun - time());
            }
        }

        return 86400;
    }

    private function runGenericHook(string $hookName, ?int $limit, bool $forceRun, string $mode, string $source): array
    {
        Hooks::doAction($hookName, [
            'limit' => $limit,
            'force' => $forceRun,
            'source' => $source,
            'mode' => $mode,
        ]);

        return [
            'success' => true,
            'executed' => true,
            'hook' => $hookName,
        ];
    }

    private function runFeedCronTask(?int $limit, bool $forceRun, string $mode, string $source): array
    {
        try {
            $context = ['force' => $forceRun];
            if ($limit !== null && $limit > 0) {
                $context['limit'] = $limit;
            }
            $feedResult = \CMS\Services\FeatureHooks\FeedHooks::runCron($context);

            return [
                'success' => !isset($feedResult['error']),
                'executed' => !empty($feedResult['executed']),
                'mode' => 'feed-cron-task',
                'source' => $source,
                'result' => $feedResult,
            ];
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('cron')->warning('Cron feed task failed.', [
                'exception' => $e,
                'mode' => $mode,
                'source' => $source,
            ]);

            return [
                'success' => false,
                'executed' => false,
                'mode' => 'feed-cron-task',
                'source' => $source,
                'error' => 'Feed-Cron fehlgeschlagen. Details wurden intern protokolliert.',
            ];
        }
    }

    private function truncateForLog(string $value, int $limit = 400): string
    {
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');
        if ($value === '') {
            return '';
        }

        if (function_exists('mb_substr')) {
            return (string) mb_substr($value, 0, $limit, 'UTF-8');
        }

        return substr($value, 0, $limit);
    }
}