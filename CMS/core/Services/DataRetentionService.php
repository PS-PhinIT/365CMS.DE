<?php
/**
 * Daten-Aufbewahrung: löscht wachsende Telemetrie- und Protokolldaten nach festen Fristen.
 *
 * Läuft über den täglichen Cron (`cms_cron_daily`). Gelöscht wird in Blöcken, damit große
 * Tabellen nicht minutenlang gesperrt werden. Die Fristen lassen sich per Filter
 * `cms_data_retention_days` anpassen (Wert 0 = Aufbewahrung ohne Löschung).
 *
 * Aktivitäts- und Audit-Protokoll werden standardmäßig nicht gelöscht (Nachweispflicht). Eine Frist
 * lässt sich unter Website-Zustand → Sicherheits-Audit setzen (Optionen `data_retention_activity_log_days`
 * und `data_retention_audit_log_days`); der Filter hat Vorrang. Dort steht seit 4.5.4 auch die Frist für das Protokoll
 * „Als Benutzer ansehen“ (`data_retention_view_as_days`, 180 Tage).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use CMS\Services\Retention\RetentionRule;

if (!defined('ABSPATH')) {
    exit;
}

final class DataRetentionService
{
    /** Standardfristen in Tagen. */
    public const DEFAULT_RETENTION_DAYS = [
        'page_views' => 365,
        'core_web_vitals' => 90,
        'not_found_logs' => RedirectService::NOT_FOUND_LOG_RETENTION_DAYS,
        'log_files' => 30,
        'activity_log' => 0,
        'audit_log' => 0,
        // Audit 4.2.0 (AP-17): Abweisungen von Firewall, Antispam, Formularen und Community mit IP und Browserkennung.
        // Bisher löschte nur die Firewall (7 Tage) und nur, solange sie eingeschaltet war.
        'security_log' => 7,
        // 4.3.0 (Schema v28): entwarnte Alarme; offene Alarme (resolved_at NULL) bleiben.
        'alert_state' => 90,
        // Audit 4.3 OPS-13: freie Sperrdateien unter cache/locks/ (z. B. cms-importer-<log_id>), unbenutzt seit der Frist.
        'lock_files' => 30,
        // Audit 4.3.6 (PRIV-04): abgelaufene Einträge mit IP, Browserkennung oder E-Mail-Adresse. Die Frist zählt hier ab dem
        // Ablauf (Sitzung, Passwort-Link, Bestätigungs-Link) bzw. ab dem Versuch (Anmeldeversuche), siehe EXPIRY_RULES.
        'sessions' => 1,
        'password_resets' => 1,
        'login_attempts' => 2,
        'email_tokens' => 1,
        // 4.5.4 (D45-62): Ansichten samt ihren Aufrufen (`view_as_requests` löscht die Datenbank mit).
        'view_as_sessions' => 180,
    ];

    /**
     * Audit 4.3.6 (PRIV-04): Regeln für abgelaufene Daten. Vorher blieben Sitzungsregister (IP, User-Agent), unbenutzte
     * Passwort-Links (E-Mail) und Anmeldeversuche (Kennung, IP) unbegrenzt bzw. nur zufällig bereinigt.
     *  - `sessions`: Sitzungsregister, `expires_at` älter als die Frist; ohne Ablaufzeit (Altzeilen) `last_activity` älter als
     *    die längste Sitzungsdauer (365 Tage) plus Frist.
     *  - `password_resets`: Passwort-Links, `expires_at` älter als die Frist.
     *  - `login_attempts`: Anmeldeversuche und Ratenlimits, `attempted_at` älter als die Frist. Das längste Sperrfenster ist ein
     *    Tag (Reservierung bei der Registrierung), deshalb mindestens 2 Tage.
     *  - `email_tokens`: offene E-Mail-Änderungen (`pending_email*`) und Bestätigungs-Links (`email_verification_token`/`_expires`)
     *    in `user_meta`, deren Ablaufzeit älter als die Frist ist. Der Bestätigungsstatus selbst bleibt.
     */
    private const EXPIRY_RULES = ['sessions', 'password_resets', 'login_attempts', 'email_tokens'];

    /** Mindestfristen abweichend von 7 Tagen (Audit 4.3.6, PRIV-04). */
    private const MIN_RETENTION_DAYS_BY_KEY = [
        'sessions' => 1,
        'password_resets' => 1,
        'login_attempts' => 2,
        'email_tokens' => 1,
    ];

    /** Längste einstellbare Sitzungsdauer in Tagen (Mitglieder, Auth::getConfiguredSessionLifetimes()). */
    private const MAX_SESSION_LIFETIME_DAYS = 365;

    /** user_meta-Schlüssel mit Ablaufzeit (Unix-Zeit) => Schlüssel, die mit ihr gelöscht werden. */
    private const EMAIL_TOKEN_META = [
        'pending_email_expires' => ['pending_email', 'pending_email_token', 'pending_email_expires'],
        'email_verification_expires' => ['email_verification_token', 'email_verification_expires'],
    ];

    /** Fristen, die zusätzlich über Optionen im Admin gesetzt werden können. */
    public const OPTION_KEYS = [
        'activity_log' => 'data_retention_activity_log_days',
        'audit_log' => 'data_retention_audit_log_days',
        'view_as_sessions' => 'data_retention_view_as_days',
    ];

    /** Mindestfrist für Protokolle, die als Nachweis dienen. */
    public const MIN_LOG_RETENTION_DAYS = 90;

    /** Spalte mit dem Zeitstempel je Tabelle. */
    private const TABLE_DATE_COLUMNS = [
        'page_views' => 'visited_at',
        'core_web_vitals' => 'recorded_at',
        'activity_log' => 'created_at',
        'audit_log' => 'created_at',
        'security_log' => 'created_at',
        'alert_state' => 'resolved_at',
        'view_as_sessions' => 'started_at',
    ];

    public const DELETE_BATCH_SIZE = 5000;
    private const MAX_BATCHES_PER_RUN = 40;

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:8): Nach den garantierten MAX_BATCHES_PER_RUN Blöcken wird weiter
     * gelöscht, solange das Zeitbudget je Tabelle reicht, damit große Rückstände (z. B. page_views auf stark
     * besuchten Seiten) aufgeholt werden. MAX_BATCHES_HARD begrenzt einen Lauf trotzdem (10 Mio. Zeilen).
     */
    public const PRUNE_TIME_BUDGET_SECONDS = 20.0;
    private const MAX_BATCHES_HARD = 2000;

    /** Option mit Zeitpunkt und Ergebnis des letzten Laufs (JSON). */
    public const LAST_RUN_OPTION = 'data_retention_last_run';

    /** Option mit dem letzten Lauf je Regel (JSON: Schlüssel => {at, count, error}), auch für Einzelläufe. */
    public const RULE_RUNS_OPTION = 'data_retention_rule_runs';

    /** Admin-Übersicht aller Regeln. */
    public const ADMIN_PATH = '/admin/data-retention';

    /**
     * Action, an der Funktionsbereiche ihre Regeln anmelden (4.3.4, NEW-BC-01). Sie wird einmal je Prozess vor dem
     * ersten Lesen oder Ausführen der Regeln ausgelöst (`getRules()`, `dryRun()`, `run()`, `runRule()`), damit Admin-Seite,
     * täglicher Cron und `retention:run` auf der Konsole dieselben Regeln sehen. Jeder Verbraucher läuft einzeln
     * abgesichert; Fehler stehen im Log-Kanal `retention`.
     */
    public const REGISTER_ACTION = 'cms_retention_register_rules';

    /** @var array<string, RetentionRule> zusätzliche Regeln der Funktionsbereiche */
    private static array $registeredRules = [];

    /** Wurde `REGISTER_ACTION` in diesem Prozess schon ausgelöst? */
    private static bool $registrationRequested = false;

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly string $prefix;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    /** @return array<string, int> */
    public function getRetentionDays(): array
    {
        $defaults = self::DEFAULT_RETENTION_DAYS;
        foreach (self::OPTION_KEYS as $key => $optionName) {
            $defaults[$key] = $this->readOptionDays($optionName, $defaults[$key]);
        }

        $configured = Hooks::applyFilters('cms_data_retention_days', $defaults);
        $configured = is_array($configured) ? $configured : [];

        $days = [];
        foreach ($defaults as $key => $default) {
            $value = isset($configured[$key]) && is_numeric($configured[$key]) ? (int) $configured[$key] : $default;
            // 0 = deaktiviert; sonst mindestens 7 Tage (Protokolle: 90), damit Fehlkonfigurationen keine frischen Daten löschen.
            $minimum = isset(self::OPTION_KEYS[$key]) ? self::MIN_LOG_RETENTION_DAYS : (self::MIN_RETENTION_DAYS_BY_KEY[$key] ?? 7);
            $days[$key] = $value <= 0 ? 0 : max($minimum, min(3650, $value));
        }

        return $days;
    }

    /**
     * Seit 4.3.0 unter der Sperre `retention`: Läuft schon ein Durchlauf (Cron, Konsole, Admin), liefert der zweite
     * eine leere Liste und protokolliert das; der letzte Lauf bleibt unverändert. Ist die Sperre nicht anlegbar, ebenfalls
     * eine leere Liste, der Fehler steht im Log-Kanal `retention`.
     *
     * @return array<string, int> Anzahl gelöschter Zeilen/Dateien je Bereich
     */
    public function run(): array
    {
        try {
            return $this->runIfFree() ?? [];
        } catch (JobLockException) {
            return [];
        }
    }

    /**
     * Wie `run()`, aber `null`, wenn ein anderer Durchlauf die Sperre hält (Admin unterscheidet so „läuft bereits“ von
     * „nichts zu löschen“).
     *
     * @return array<string, int>|null
     * @throws JobLockException Sperrverzeichnis oder -datei nicht anlegbar (seit 4.3.2; vorher ebenfalls `null`)
     */
    public function runIfFree(): ?array
    {
        $lock = $this->acquireRetentionLock('run');
        if ($lock === null) {
            return null;
        }

        try {
            return $this->runLocked();
        } finally {
            $lock->release();
        }
    }

    /** @return array<string, int> */
    private function runLocked(): array
    {
        $this->requestRuleRegistration();
        $days = $this->getRetentionDays();
        $result = [];
        $errors = [];

        foreach (self::TABLE_DATE_COLUMNS as $table => $column) {
            $result[$table] = $days[$table] > 0 ? $this->pruneTable($table, $column, $days[$table]) : 0;
        }

        $result['not_found_logs'] = 0;
        if ($days['not_found_logs'] > 0) {
            try {
                $result['not_found_logs'] = RedirectService::getInstance()->pruneNotFoundLogs($days['not_found_logs']);
            } catch (\Throwable $e) {
                $this->logFailure('not_found_logs', $e);
                $errors['not_found_logs'] = true;
            }
        }

        $result['log_files'] = $days['log_files'] > 0 ? $this->pruneLogFiles($days['log_files']) : 0;
        $result['lock_files'] = $days['lock_files'] > 0 ? $this->pruneLockFiles($days['lock_files']) : 0;

        foreach (self::EXPIRY_RULES as $key) {
            if ($days[$key] <= 0) {
                $result[$key] = 0;
                continue;
            }
            try {
                $result[$key] = $this->pruneExpired($key, $days[$key]);
            } catch (\Throwable $e) {
                $this->logFailure($key, $e);
                $result[$key] = 0;
                $errors[$key] = true;
            }
        }

        foreach (self::$registeredRules as $key => $rule) {
            try {
                $result[$key] = $rule->prune();
            } catch (\Throwable $e) {
                $this->logFailure($key, $e);
                $result[$key] = 0;
                $errors[$key] = true;
            }
        }

        if (array_sum($result) > 0) {
            Logger::instance()->withChannel('retention')->info('Datenaufbewahrung: alte Einträge entfernt.', $result);
        }

        $this->storeLastRun($result, array_keys($errors));
        $this->storeRuleRuns($result, array_keys($errors));

        return $result;
    }

    /**
     * Führt eine einzelne Regel sofort aus (Übersicht „Jetzt ausführen“) und speichert ihren letzten Lauf.
     *
     * Seit 4.3.0 unter der Sperre `retention`; belegt: `error` mit `busy=true`, nicht anlegbar (seit 4.3.2):
     * `error` mit `lock_unavailable=true`; in beiden Fällen nichts gelöscht.
     *
     * @return array{count:int,error:bool,busy?:bool,lock_unavailable?:bool,advice?:string}|null null = unbekannte Regel
     */
    public function runRule(string $key): ?array
    {
        $rules = $this->getRules();
        if (!isset($rules[$key])) {
            return null;
        }

        try {
            $lock = $this->acquireRetentionLock('rule:' . $key);
        } catch (JobLockException $e) {
            // Audit 4.3 OPS-01 (4.3.3): `advice` nennt die Ursache (auch „für alle beschreibbar“).
            return ['count' => 0, 'error' => true, 'lock_unavailable' => true, 'advice' => $e->advice()];
        }
        if ($lock === null) {
            return ['count' => 0, 'error' => true, 'busy' => true];
        }

        try {
            return $this->runRuleLocked($key, $rules);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array<string, RetentionRule> $rules
     * @return array{count:int,error:bool}
     */
    private function runRuleLocked(string $key, array $rules): array
    {

        $count = 0;
        $error = false;
        try {
            $count = isset(self::DEFAULT_RETENTION_DAYS[$key])
                ? $this->runBuiltInRule($key, (int) ($this->getRetentionDays()[$key] ?? 0))
                : $rules[$key]->prune();
        } catch (\Throwable $e) {
            $this->logFailure($key, $e);
            $error = true;
        }

        if ($count > 0) {
            Logger::instance()->withChannel('retention')->info('Datenaufbewahrung: Regel manuell ausgeführt.', [$key => $count]);
        }

        $this->storeRuleRuns([$key => $count], $error ? [$key] : []);

        return ['count' => $count, 'error' => $error];
    }

    /**
     * Sperre `retention`; `null`, wenn belegt (protokolliert).
     *
     * Audit 4.3 CLI-07: Eine nicht anlegbare Sperrdatei ist kein „läuft bereits“; die Ausnahme geht an den Aufrufer.
     *
     * @throws JobLockException Sperrdatei nicht anlegbar (protokolliert)
     */
    private function acquireRetentionLock(string $source): ?JobLock
    {
        try {
            $lock = JobLock::acquire('retention', 3600, $source);
        } catch (JobLockException $e) {
            Logger::instance()->withChannel('retention')->error('Retention lock could not be opened.', ['path' => $e->path(), 'reason' => $e->reason()]);

            throw $e;
        }
        if ($lock === null) {
            Logger::instance()->withChannel('retention')->info('Datenaufbewahrung läuft bereits; Durchlauf übersprungen.', ['source' => $source]);
        }

        return $lock;
    }

    /**
     * Regel `lock_files`: alte freie Sperrdateien von 365CMS entfernen bzw. zählen. Audit 4.3 OPS-13 (4.3.3): Fremde
     * Dateien im Sperrverzeichnis bleiben; ein echter Lauf nennt sie im Log-Kanal `retention` (nicht als Regelergebnis).
     */
    private function pruneLockFiles(int $retentionDays, bool $countOnly = false): int
    {
        $report = JobLock::pruneFreeReport($retentionDays * 86400, $countOnly);
        if (!$countOnly && $report['skipped_foreign'] > 0) {
            Logger::instance()->withChannel('retention')->warning('Datenaufbewahrung: fremde Dateien im Sperrverzeichnis nicht gelöscht.', [
                'skipped_foreign' => $report['skipped_foreign'],
                'files' => array_slice($report['foreign'], 0, 20),
                'directory' => JobLock::directory(),
            ]);
        }

        return $report['removed'];
    }

    /** Core-Regel (feste Frist dieses Dienstes) statt einer registrierten Regel eines Funktionsbereichs. */
    public function isCoreRule(string $key): bool
    {
        return isset(self::DEFAULT_RETENTION_DAYS[$key]);
    }

    /**
     * Letzter Lauf je Regel. Regeln ohne eigenen Eintrag übernehmen den letzten Gesamtlauf.
     *
     * @return array<string, array{at:string,count:int,error:bool}>
     */
    public function getRuleRuns(): array
    {
        $raw = $this->readOption(self::RULE_RUNS_OPTION);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $runs = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $entry) {
            if (!is_string($key) || !is_array($entry) || !is_string($entry['at'] ?? null)) {
                continue;
            }
            $runs[$key] = [
                'at' => $entry['at'],
                'count' => max(0, (int) ($entry['count'] ?? 0)),
                'error' => !empty($entry['error']),
            ];
        }

        $lastRun = $this->getLastRun();
        foreach ($lastRun['results'] ?? [] as $key => $count) {
            if (is_string($key) && !isset($runs[$key])) {
                $runs[$key] = [
                    'at' => $lastRun['at'],
                    'count' => max(0, (int) $count),
                    'error' => in_array($key, $lastRun['errors'], true),
                ];
            }
        }

        return $runs;
    }

    private function runBuiltInRule(string $key, int $retentionDays): int
    {
        if ($retentionDays <= 0) {
            return 0;
        }

        if (isset(self::TABLE_DATE_COLUMNS[$key])) {
            return $this->pruneTable($key, self::TABLE_DATE_COLUMNS[$key], $retentionDays);
        }

        if (in_array($key, self::EXPIRY_RULES, true)) {
            return $this->pruneExpired($key, $retentionDays);
        }

        return match ($key) {
            'not_found_logs' => RedirectService::getInstance()->pruneNotFoundLogs($retentionDays),
            'log_files' => $this->pruneLogFiles($retentionDays),
            'lock_files' => $this->pruneLockFiles($retentionDays),
            default => 0,
        };
    }

    /**
     * @param array<string, int> $result
     * @param list<string>       $errors
     */
    private function storeRuleRuns(array $result, array $errors): void
    {
        try {
            $raw = $this->readOption(self::RULE_RUNS_OPTION);
            $runs = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            $runs = is_array($runs) ? $runs : [];
            $at = date('c');
            foreach ($result as $key => $count) {
                $runs[$key] = ['at' => $at, 'count' => (int) $count, 'error' => in_array($key, $errors, true)];
            }

            $this->writeOption(self::RULE_RUNS_OPTION, (string) json_encode($runs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            $this->logFailure('rule_runs', $e);
        }
    }

    /**
     * Registriert eine zusätzliche Regel (Formulareingänge, Kommentar-IPs, Papierkorb …).
     * Ein späterer Aufruf mit gleichem Schlüssel ersetzt die Regel.
     */
    public static function registerRule(RetentionRule $rule): void
    {
        if (isset(self::DEFAULT_RETENTION_DAYS[$rule->key])) {
            throw new \InvalidArgumentException('Der Schlüssel ist für eine Core-Regel reserviert: ' . $rule->key);
        }

        self::$registeredRules[$rule->key] = $rule;
    }

    /**
     * Löst einmal je Prozess `REGISTER_ACTION` aus (4.3.4, NEW-BC-01). Vorher meldeten Community, Kommentar-IPs, Mail und
     * Feature-Telemetrie ihre Regeln nur an `cms_init_admin` und `cms_cron_daily` an; `retention:run` auf der Konsole
     * kannte sie deshalb nicht.
     */
    private function requestRuleRegistration(): void
    {
        if (self::$registrationRequested) {
            return;
        }
        self::$registrationRequested = true;
        Hooks::doActionIsolated(self::REGISTER_ACTION, function (\Throwable $e): void {
            $this->logFailure('register_rules', $e);
        });
    }

    /**
     * Alle Regeln (Core-Fristen und registrierte Regeln) für Übersicht und Trockenlauf.
     *
     * @return array<string, RetentionRule>
     */
    public function getRules(): array
    {
        $this->requestRuleRegistration();
        $days = $this->getRetentionDays();
        $securityAuditUrl = '/admin/security-audit';
        $rules = [];
        // Audit 4.3.6 (REFS-09): Bezeichnungen über Sprachschlüssel `retention.rule.<regel>` (vorher deutsche Texte als
        // Schlüssel, die kein Katalog kannte – die englische Oberfläche zeigte sie auf Deutsch). Rückfall: deutscher Text.
        $filterHint = RetentionRule::text('retention.rule.filter_hint', 'Frist per Filter cms_data_retention_days anpassbar.');

        $builtIn = [
            'page_views' => ['Seitenaufrufe (Statistik)', '', ''],
            'core_web_vitals' => ['Core Web Vitals', '', ''],
            'not_found_logs' => ['404-Monitor', '', ''],
            'log_files' => ['Tages-Logdateien', '', ''],
            'lock_files' => ['Freie Sperrdateien', '', ''],
            'activity_log' => ['Aktivitätsprotokoll', '', $securityAuditUrl],
            'audit_log' => ['Audit-Protokoll', '', $securityAuditUrl],
            'view_as_sessions' => ['Protokoll „Als Benutzer ansehen“', 'Ansichten mit Grund und aufgerufenen Wegen.', $securityAuditUrl],
            'security_log' => ['Sicherheitsprotokoll (Firewall, Spam-Abweisungen)', '', ''],
            'alert_state' => ['Entwarnte Alarme', '', ''],
            'sessions' => ['Abgelaufene Sitzungen', 'Sitzungsregister mit IP-Adresse und Browserkennung; Frist ab Ablauf der Sitzung.', ''],
            'password_resets' => ['Abgelaufene Passwort-Links', 'Nicht benutzte Links zum Zurücksetzen des Passworts samt E-Mail-Adresse; Frist ab Ablauf des Links.', ''],
            'login_attempts' => ['Anmeldeversuche und Sperren', 'Fehlversuche und Ratenlimits mit Kennung und IP-Adresse; Frist ab dem Versuch (mindestens 2 Tage, länger als jede Sperre).', ''],
            'email_tokens' => ['Abgelaufene E-Mail-Bestätigungen', 'Offene E-Mail-Änderungen und Bestätigungs-Links im Benutzerkonto; Frist ab Ablauf des Links.', ''],
        ];

        foreach ($builtIn as $key => [$label, $description, $settingsUrl]) {
            $ruleDays = (int) ($days[$key] ?? 0);
            $description = $description !== '' ? RetentionRule::text('retention.rule.' . $key . '_desc', $description) : '';
            if (!isset(self::OPTION_KEYS[$key])) {
                $description = trim($description . ' ' . $filterHint);
            }
            $rules[$key] = new RetentionRule(
                $key,
                RetentionRule::text('retention.rule.' . $key, $label),
                $description,
                static fn (): int => $ruleDays,
                fn (): int => $this->countBuiltInDue($key, $ruleDays),
                static fn (): int => 0,
                $settingsUrl,
            );
        }

        return $rules + self::$registeredRules;
    }

    /**
     * Trockenlauf: Anzahl der Einträge je Regel, die der nächste Lauf entfernen würde.
     *
     * @return array<string, int|null> null = Zählung fehlgeschlagen
     */
    public function dryRun(): array
    {
        $counts = [];
        foreach ($this->getRules() as $key => $rule) {
            try {
                $counts[$key] = $rule->countDue();
            } catch (\Throwable $e) {
                $this->logFailure($key . '.dry_run', $e);
                $counts[$key] = null;
            }
        }

        return $counts;
    }

    /**
     * @return array{at:string,results:array<string,int>,errors:list<string>}|null
     */
    public function getLastRun(): ?array
    {
        $raw = $this->readOption(self::LAST_RUN_OPTION);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded) || !is_string($decoded['at'] ?? null)) {
            return null;
        }

        return [
            'at' => $decoded['at'],
            'results' => array_map('intval', is_array($decoded['results'] ?? null) ? $decoded['results'] : []),
            'errors' => array_values(array_map('strval', is_array($decoded['errors'] ?? null) ? $decoded['errors'] : [])),
        ];
    }

    /**
     * @param array<string, int> $result
     * @param list<string>       $errors
     */
    private function storeLastRun(array $result, array $errors): void
    {
        try {
            $payload = json_encode([
                'at' => date('c'),
                'results' => $result,
                'errors' => $errors,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->writeOption(self::LAST_RUN_OPTION, (string) $payload);
        } catch (\Throwable $e) {
            $this->logFailure('last_run', $e);
        }
    }

    private function countBuiltInDue(string $key, int $retentionDays): int
    {
        if ($retentionDays <= 0) {
            return 0;
        }

        if ($key === 'log_files') {
            return $this->pruneLogFiles($retentionDays, true);
        }
        if ($key === 'lock_files') {
            return $this->pruneLockFiles($retentionDays, true);
        }
        if (in_array($key, self::EXPIRY_RULES, true)) {
            try {
                return $this->pruneExpired($key, $retentionDays, true);
            } catch (\Throwable) {
                return 0;
            }
        }

        $table = $key === 'not_found_logs' ? 'not_found_logs' : $key;
        $column = $key === 'not_found_logs' ? 'last_seen_at' : (self::TABLE_DATE_COLUMNS[$key] ?? null);
        if ($column === null) {
            return 0;
        }

        try {
            return (int) $this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}{$table} WHERE {$column} < (NOW() - INTERVAL ? DAY)",
                [$retentionDays]
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    private function readOption(string $optionName): ?string
    {
        try {
            $value = $this->db->get_var(
                "SELECT option_value FROM {$this->prefix}settings WHERE option_name = ? LIMIT 1",
                [$optionName]
            );
        } catch (\Throwable) {
            return null;
        }

        return is_string($value) ? $value : null;
    }

    private function writeOption(string $optionName, string $value): void
    {
        $existing = $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}settings WHERE option_name = ?",
            [$optionName]
        );
        if ((int) $existing > 0) {
            $this->db->execute(
                "UPDATE {$this->prefix}settings SET option_value = ? WHERE option_name = ?",
                [$value, $optionName]
            );
            return;
        }

        $this->db->execute(
            "INSERT INTO {$this->prefix}settings (option_name, option_value) VALUES (?, ?)",
            [$optionName, $value]
        );
    }

    /**
     * Speichert die im Admin gepflegten Protokollfristen (0 = nie löschen). Seit 4.5.4 bleibt eine nicht übergebene Frist unverändert.
     *
     * @param array<string, int> $days
     * @return array<string, int> gespeicherte Werte
     */
    public function saveLogRetentionDays(array $days): array
    {
        $saved = [];
        foreach (self::OPTION_KEYS as $key => $optionName) {
            if (!isset($days[$key])) {
                continue;
            }
            $value = (int) $days[$key];
            $value = $value <= 0 ? 0 : max(self::MIN_LOG_RETENTION_DAYS, min(3650, $value));
            $existing = $this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}settings WHERE option_name = ?",
                [$optionName]
            );
            if ((int) $existing > 0) {
                $this->db->execute(
                    "UPDATE {$this->prefix}settings SET option_value = ? WHERE option_name = ?",
                    [(string) $value, $optionName]
                );
            } else {
                $this->db->execute(
                    "INSERT INTO {$this->prefix}settings (option_name, option_value) VALUES (?, ?)",
                    [$optionName, (string) $value]
                );
            }
            $saved[$key] = $value;
        }

        return $saved;
    }

    private function readOptionDays(string $optionName, int $default): int
    {
        try {
            $value = $this->db->get_var(
                "SELECT option_value FROM {$this->prefix}settings WHERE option_name = ? LIMIT 1",
                [$optionName]
            );
        } catch (\Throwable) {
            return $default;
        }

        return is_numeric($value) ? (int) $value : $default;
    }

    private function pruneTable(string $table, string $column, int $retentionDays): int
    {
        try {
            return $this->deleteInBatches($table, "{$column} < (NOW() - INTERVAL ? DAY)", [$retentionDays]);
        } catch (\Throwable $e) {
            // Tabelle fehlt (Modul nie aktiv) oder ist gesperrt – beim nächsten Lauf erneut versuchen.
            $this->logFailure($table, $e);
        }

        return 0;
    }

    /**
     * Audit 4.3.6 (PRIV-04): abgelaufene Sitzungen, Passwort-Links, Anmeldeversuche und E-Mail-Bestätigungen löschen bzw. zählen
     * (`$countOnly`). Fehler (Tabelle fehlt) gehen an den Aufrufer.
     */
    private function pruneExpired(string $key, int $retentionDays, bool $countOnly = false): int
    {
        if ($key === 'email_tokens') {
            return $this->pruneEmailTokens($retentionDays, $countOnly);
        }

        [$table, $where, $params] = match ($key) {
            'sessions' => [
                'sessions',
                '(expires_at IS NOT NULL AND expires_at < (NOW() - INTERVAL ? DAY)) OR (expires_at IS NULL AND last_activity < (NOW() - INTERVAL ? DAY))',
                [$retentionDays, $retentionDays + self::MAX_SESSION_LIFETIME_DAYS],
            ],
            'password_resets' => ['password_resets', 'expires_at < (NOW() - INTERVAL ? DAY)', [$retentionDays]],
            'login_attempts' => ['login_attempts', 'attempted_at < (NOW() - INTERVAL ? DAY)', [$retentionDays]],
            default => throw new \InvalidArgumentException('Unbekannte Ablaufregel: ' . $key),
        };

        if ($countOnly) {
            return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}{$table} WHERE {$where}", $params);
        }

        return $this->deleteInBatches($table, $where, $params);
    }

    /**
     * Offene E-Mail-Änderungen und Bestätigungs-Links, deren Ablaufzeit (Unix-Zeit in `user_meta`) älter als die Frist ist; je
     * Konto zählt ein Eintrag. Gelöscht wird in Blöcken je Konto (MySQL erlaubt im DELETE keine Unterabfrage auf dieselbe Tabelle).
     */
    private function pruneEmailTokens(int $retentionDays, bool $countOnly): int
    {
        $cutoff = time() - $retentionDays * 86400;
        $total = 0;
        foreach (self::EMAIL_TOKEN_META as $expiresKey => $metaKeys) {
            $condition = "meta_key = ? AND meta_value <> '' AND CAST(meta_value AS UNSIGNED) < ?";
            if ($countOnly) {
                $total += (int) $this->db->get_var("SELECT COUNT(DISTINCT user_id) FROM {$this->prefix}user_meta WHERE {$condition}", [$expiresKey, $cutoff]);
                continue;
            }
            for ($batch = 0; $batch < self::MAX_BATCHES_PER_RUN; $batch++) {
                $userIds = array_values(array_unique(array_map('intval', $this->db->get_col(
                    "SELECT user_id FROM {$this->prefix}user_meta WHERE {$condition} LIMIT 500",
                    [$expiresKey, $cutoff]
                ))));
                if ($userIds === []) {
                    break;
                }
                $this->db->execute(
                    "DELETE FROM {$this->prefix}user_meta WHERE user_id IN (" . implode(',', $userIds) . ')
                     AND meta_key IN (' . implode(', ', array_fill(0, count($metaKeys), '?')) . ')',
                    $metaKeys
                );
                $total += count($userIds);
                if (count($userIds) < 500) {
                    break;
                }
            }
        }

        return $total;
    }

    /**
     * Löscht Zeilen von `{prefix}{$table}`, die `$where` erfüllen, in Blöcken zu DELETE_BATCH_SIZE.
     *
     * Release-Prüfung 4.1.0 (PERF, batch:8): Mindestens MAX_BATCHES_PER_RUN Blöcke wie bisher, danach weiter,
     * bis PRUNE_TIME_BUDGET_SECONDS verbraucht sind (höchstens MAX_BATCHES_HARD Blöcke). Auch für registrierte
     * Regeln nutzbar (z. B. Mail-Queue und Mail-Protokoll); Fehler werden an den Aufrufer weitergegeben.
     *
     * @param string       $table  Tabellenname ohne Präfix, `[a-z0-9_]`
     * @param string       $where  vertrauenswürdige Bedingung mit Platzhaltern
     * @param list<mixed>  $params Werte der Platzhalter
     */
    public function deleteInBatches(string $table, string $where, array $params = [], ?float $timeBudgetSeconds = null): int
    {
        if (preg_match('/^[a-z0-9_]+$/', $table) !== 1) {
            throw new \InvalidArgumentException('Ungültiger Tabellenname für die Datenaufbewahrung: ' . $table);
        }

        $budget = $timeBudgetSeconds ?? self::PRUNE_TIME_BUDGET_SECONDS;
        $startedAt = microtime(true);
        $deleted = 0;
        $sql = "DELETE FROM {$this->prefix}{$table} WHERE {$where} LIMIT " . self::DELETE_BATCH_SIZE;

        for ($batch = 1; $batch <= self::MAX_BATCHES_HARD; $batch++) {
            $affected = $this->db->execute($sql, $params)->rowCount();
            $deleted += $affected;
            if ($affected < self::DELETE_BATCH_SIZE) {
                break;
            }
            if (!self::shouldContinueBatches($batch, microtime(true) - $startedAt, $budget)) {
                break;
            }
        }

        return $deleted;
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, batch:8): Entscheidet nach einem vollen Block, ob weiter gelöscht wird:
     * immer bis MAX_BATCHES_PER_RUN, danach nur innerhalb des Zeitbudgets und unter MAX_BATCHES_HARD.
     */
    public static function shouldContinueBatches(int $batchesDone, float $elapsedSeconds, float $budgetSeconds = self::PRUNE_TIME_BUDGET_SECONDS): bool
    {
        if ($batchesDone >= self::MAX_BATCHES_HARD) {
            return false;
        }

        return $batchesDone < self::MAX_BATCHES_PER_RUN || $elapsedSeconds < $budgetSeconds;
    }

    /**
     * Entfernt tagesweise Logdateien (`<kanal>-JJJJ-MM-TT.log`) älter als die Frist.
     * Mit `$countOnly` wird nur gezählt (Trockenlauf).
     */
    private function pruneLogFiles(int $retentionDays, bool $countOnly = false): int
    {
        $logPath = defined('LOG_PATH') ? (string) LOG_PATH : (ABSPATH . 'logs/');
        $logPath = rtrim($logPath, '/\\') . DIRECTORY_SEPARATOR;
        if (!is_dir($logPath)) {
            return 0;
        }

        if (!$countOnly && defined('CMS_ERROR_LOG')) {
            self::rotateErrorLog($logPath, (string) CMS_ERROR_LOG, date('Y-m-d'));
        }

        $files = glob($logPath . '*.log');
        if (!is_array($files)) {
            return 0;
        }

        $cutoff = (new \DateTimeImmutable('today'))->modify('-' . $retentionDays . ' days')->format('Y-m-d');
        $deleted = 0;
        foreach ($files as $file) {
            if (preg_match('/^[a-z0-9_.-]+-(\d{4}-\d{2}-\d{2})\.log$/', basename($file), $matches) !== 1) {
                continue;
            }

            if ($matches[1] < $cutoff && is_file($file) && ($countOnly || @unlink($file))) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Audit 4.2.0 (AP-15, 15.3): Das PHP-Fehlerlog (`CMS_ERROR_LOG`, Standard `logs/error.log`) hatte weder Rotation noch
     * Frist und wuchs unbegrenzt. Der Tageslauf benennt es in `<name>-JJJJ-MM-TT.log` um; ab dann gilt die Frist der
     * Tages-Logdateien. PHP öffnet die Datei für jeden Eintrag neu, der nächste Fehler legt sie wieder an.
     * Nur für eine nicht leere Datei direkt im Log-Verzeichnis und nur einmal je Tag (Ziel existiert → nichts tun).
     */
    public static function rotateErrorLog(string $logDir, string $errorLogFile, string $date): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || !is_file($errorLogFile) || is_link($errorLogFile)) {
            return false;
        }

        $name = basename($errorLogFile);
        if (preg_match('/^([a-z0-9_.-]+)\.log$/', $name, $matches) !== 1 || preg_match('/-\d{4}-\d{2}-\d{2}$/', $matches[1]) === 1) {
            return false;
        }

        $dir = realpath(dirname($errorLogFile));
        if ($dir === false || $dir !== realpath(rtrim($logDir, '/\\'))) {
            return false;
        }

        clearstatcache(true, $errorLogFile);
        if ((int) @filesize($errorLogFile) <= 0) {
            return false;
        }

        $target = $dir . DIRECTORY_SEPARATOR . $matches[1] . '-' . $date . '.log';
        if (file_exists($target)) {
            return false;
        }

        return @rename($errorLogFile, $target);
    }

    private function logFailure(string $area, \Throwable $e): void
    {
        Logger::instance()->withChannel('retention')->warning('Datenaufbewahrung fehlgeschlagen.', [
            'area' => $area,
            'exception' => $e,
        ]);
    }
}
