<?php
declare(strict_types=1);

namespace CMS\Services\Alerts;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Ops\Redactor;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Zentrale Alarmierung (4.3.0, W3.1; V43-02, V43-04): Zustand je Schlüssel in `alert_state`, Entprellung über
 * Cooldowns, globales Mail-Budget, Kanäle in fester Reihenfolge und Hooks für Plugins.
 *
 * Ablauf von `raise()`:
 * 1. Prüfen und normalisieren (Schlüssel, Quelle, Schwere, Längen); Titel, Text und Kontext durch den `Redactor`,
 *    danach auf 150 bzw. 2 000 Zeichen gekürzt (Audit 4.3 ALERT-02).
 * 2. `alert_state` schreiben: neue Zeile oder neue Phase (war entwarnt) oder Wiederholung der offenen Phase
 *    (`occurrences + 1`, Schwere steigt nur).
 * 3. Zustellen, wenn die Schwere gestiegen ist, eine neue Phase mit `error`/`critical` beginnt oder die letzte
 *    Zustellung älter als der Cooldown ist. Eine neue Phase mit `warning`/`info` innerhalb des Cooldowns der letzten
 *    Zustellung wird nur gezählt (Flatterschutz; so gilt auch der aus 4.2 übernommene Cooldown der Sicherheitsmails).
 *    Gleichzeitige Läufe entscheiden über ein bedingtes `UPDATE`: nur der Lauf, der die Zeile ändert, stellt zu.
 * 4. Kanäle in der Reihenfolge der Liste (Admin-Hinweis, Webhook, Mail); Mails zählen gegen
 *    `alerts.max_mails_per_hour`, ein Viertel davon (abgerundet) bleibt `critical`-Alarmen vorbehalten; über dem Budget
 *    verworfene Mails werden nicht nachgeholt (Audit 4.3 ALERT-06). Fehler eines Kanals stoppen die anderen nicht.
 *    Arbeit eines Kanals, die selbst Alarme auslösen kann (sofortige Webhook-Zustellung), läuft über
 *    `afterDispatch()` erst nach dem geschützten Abschnitt (Audit 4.3 ALERT-03).
 *    Eine gescheiterte Mail holt der stündliche Lauf einmal nach (4.4.6).
 * 5. `last_channels` setzen, Hook `cms_alert_raised` (`Alert`, `AlertOutcome`), Audit `alerts.raised`.
 *
 * `raise()` wirft nie: ungültige Alarme, verschachtelte Aufrufe (ein Hook ruft `raise()`) und interne Fehler enden
 * mit `AlertOutcome::Rejected` und einem Eintrag im Log-Kanal `alerts`. Alle Zeiten in UTC.
 */
final class AlertService
{
    public const SEVERITIES = ['info', 'warning', 'error', 'critical'];
    public const SOURCES = ['cron', 'backup', 'offsite', 'update', 'schema', 'mail_queue', 'security', 'webhook', 'system', 'payment', 'downloads'];
    /** Core: `bereich.name[:teil]`; Plugins (W3.7): `plugin:<slug>:<typ>[:teil]`, siehe {@see AlertTypes}. */
    public const KEY_PATTERN = '/^(?:[a-z][a-z0-9_]*\.[a-z0-9_]+|plugin:[a-z0-9][a-z0-9_-]{0,32}:[a-z][a-z0-9_]{0,40})(?::[a-z0-9_.-]{1,60})?\z/';
    /**
     * Schlüssel ohne eigene Entwarnung (W4.3): Das Bestätigen entwarnt sie, etwa `payment.after_cancel:<bestellung>`,
     * den nur der Admin nach der Erstattung beim Anbieter erledigen kann.
     */
    public const RESOLVE_ON_ACK = ['payment.after_cancel', 'payment.unexpected_renewal', 'payment.recurring_open', 'payment.refund_unmatched'];
    public const PLUGIN_SOURCE_PATTERN = '/^plugin:[a-z0-9][a-z0-9_-]{0,32}\z/';
    public const MAX_KEY_LENGTH = 120;
    public const MAX_TITLE_LENGTH = 150;
    public const MAX_MESSAGE_LENGTH = 2000;
    public const MAX_CONTEXT_KEYS = 20;
    public const MAX_CONTEXT_STRING = 200;
    public const MAIL_CHANNEL = 'mail';
    public const MAIL_BUDGET_OPTION = 'alerts.mail_budget';
    public const MAIL_DROPPED_OPTION = 'alerts.mail_budget_dropped';
    /** Audit 4.3 ALERT-08: Obergrenze von `alert_state`; ab hier nimmt `raise()` keine neuen Schlüssel der Quelle `plugin:*` an. */
    public const MAX_STATE_ROWS = 1000;
    /** Stundenzähler „Stunde|1“: Audit `alerts.state_full` höchstens einmal je Stunde (UTC). */
    public const STATE_FULL_OPTION = 'alerts.state_full';
    public const HOOK_RAISED = 'cms_alert_raised';
    public const HOOK_RESOLVED = 'cms_alert_resolved';
    public const ADMIN_NOTICE_CHANNEL = 'admin_notice';
    /** (4.4.6) Letzter Eintrag in `last_channels`: Mail gescheitert, wird nachgeholt bzw. auch beim zweiten Mal gescheitert. */
    private const MAIL_FAILED = self::MAIL_CHANNEL . '!';
    private const MAIL_GIVEN_UP = self::MAIL_CHANNEL . '!!';
    /** Schlüssel des Testalarms (*Website-Zustand → Alarme*, `alerts:test`). */
    public const TEST_KEY = 'system.test';
    /** Audit 4.3 ALERT-05: Text der Entwarnungsmail beim Entwarnen von Hand (Herkunft → Text). */
    public const MANUAL_RESOLVE_MESSAGES = [
        'admin' => 'Von Hand entwarnt auf Website-Zustand → Alarme. Der Zustand wurde dabei nicht geprüft; besteht er weiter, meldet die Quelle ihn erneut.',
        'cli' => 'Von Hand entwarnt über die Konsole (alerts:resolve). Der Zustand wurde dabei nicht geprüft; besteht er weiter, meldet die Quelle ihn erneut.',
    ];

    /**
     * Schlüssel der Prüfer, die in den ersten 24 h nach dem Upgrade auf v28 nur als Admin-Hinweis zugestellt werden
     * (W3.4; ein Cron, der nie lief, oder eine nie eingerichtete Sicherung soll nach dem Update nicht sofort mailen).
     * `disk.low` gehört nicht dazu: knapper Speicher ist kein Fehlalarm des Updates.
     */
    public const QUIET_KEYS = ['cron.stale', 'backup.stale', 'mail.queue_stale', 'mail.queue_poisoned', 'schema.pending'];

    /** Schlüsselteile, deren Werte im Kontext immer entfernt werden (zusätzlich zum `Redactor`). */
    private const REDACTED_KEY_PARTS = [
        'password', 'pass', 'secret', 'token', 'key', 'authorization', 'cookie', 'session', 'dsn', 'smtp', 'iban',
        'email', 'mail', 'ip', 'user_agent', 'useragent',
    ];

    private static ?self $instance = null;

    /** Tiefe laufender `raise()`/`resolve()`/`flushSuppressed()`-Aufrufe über alle Instanzen (Rekursionsschutz für Hooks und Kanäle). */
    private static int $depth = 0;

    /**
     * Audit 4.3 ALERT-03: Aufgaben der Kanäle, die erst laufen, wenn kein `raise()`/`resolve()`/`flushSuppressed()` mehr
     * läuft (Name → Aufgabe; gleicher Name nur einmal je äußerem Aufruf).
     *
     * @var array<string, \Closure(): void>
     */
    private static array $afterDispatch = [];

    private readonly string $table;
    private readonly \Closure $clock;
    private readonly \Closure $audit;
    private readonly AlertTypes $types;

    /**
     * @param list<AlertChannel> $channels
     * @param (\Closure(): int)|null $clock Unix-Zeit (Tests)
     * @param (\Closure(string, string, array<string, mixed>, string): void)|null $audit Aktion, Text, Metadaten, Schwere
     * @param AlertTypes|null $types Alarmtypen der Plugins; Standard: Filter `cms_alert_types`
     */
    public function __construct(
        private readonly Database $db,
        private readonly AlertSettings $settings,
        private readonly array $channels = [],
        ?\Closure $clock = null,
        ?\Closure $audit = null,
        ?AlertTypes $types = null,
    ) {
        $this->types = $types ?? new AlertTypes();
        $this->table = $db->getPrefix() . AlertSchema::TABLE;
        $this->clock = $clock ?? static fn (): int => time();
        $this->audit = $audit ?? static function (string $action, string $description, array $metadata, string $severity): void {
            AuditLogger::instance()->log(AuditLogger::CAT_SYSTEM, $action, $description, 'alert', null, $metadata, $severity);
        };
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            $db = Database::instance();
            self::$instance = new self($db, new AlertSettings($db), self::defaultChannels());
        }

        return self::$instance;
    }

    /** Alarmtypen der Plugins (W3.7). */
    public function types(): AlertTypes
    {
        return $this->types;
    }

    /**
     * Eingestellte Schwelle eines Plugin-Alarmtyps (W3.7): Wert aus *Website-Zustand → Alarme* in den Grenzen des Typs, sonst
     * dessen Standard; null für unbekannte Typen oder Schwellen.
     */
    public function threshold(string $key, string $name): ?int
    {
        $base = AlertTypes::baseKey($key);
        $definition = $base !== null ? ($this->types->get($base)['thresholds'][$name] ?? null) : null;
        if ($definition === null) {
            return null;
        }

        return $this->settings->pluginThreshold($base, $name, $definition['default'], $definition['min'], $definition['max']);
    }

    /**
     * Entwarnt alle offenen Alarme einer Plugin-Quelle (`plugin:<slug>`), etwa wenn das Plugin deaktiviert oder gelöscht
     * wird; Anzahl der offenen Alarme, die entwarnt wurden (höchstens 500 je Aufruf). Seit 4.3.3 zählen nur Aufrufe, die
     * wirklich entwarnt haben (Audit 4.3 ALERT-05).
     */
    public function resolveSource(string $source, string $message = ''): int
    {
        $count = 0;
        foreach ($this->openKeysOfSource($source) as $key) {
            $count += $this->resolve($key, $message) ? 1 : 0;
        }

        return $count;
    }

    /** @return list<string> offene Schlüssel einer Plugin-Quelle, höchstens 500 */
    private function openKeysOfSource(string $source): array
    {
        if (preg_match(self::PLUGIN_SOURCE_PATTERN, $source) !== 1) {
            return [];
        }
        try {
            $keys = $this->db->get_col("SELECT alert_key FROM {$this->table} WHERE source = ? AND resolved_at IS NULL ORDER BY alert_key ASC LIMIT 500", [$source]);
        } catch (\Throwable $e) {
            $this->log('error', 'Entwarnung der Quelle fehlgeschlagen ({exception}).', ['exception' => $e::class]);

            return [];
        }

        return array_values(array_map('strval', $keys));
    }

    /**
     * Kopie, die nur über die genannten Kanäle zustellt (gleiche Datenbank, Einstellungen, Uhr und Audit), etwa für
     * `alerts:test --channel=`.
     *
     * @param list<string> $names Kanalnamen wie {@see AlertChannel::name()}
     */
    public function onlyChannels(array $names): self
    {
        $channels = array_values(array_filter($this->channels, static fn (AlertChannel $channel): bool => in_array($channel->name(), $names, true)));

        return new self($this->db, $this->settings, $channels, $this->clock, $this->audit, $this->types);
    }

    /**
     * Kanäle des Cores in fester Reihenfolge: Admin-Hinweis, Webhook, Mail.
     *
     * @return list<AlertChannel>
     */
    public static function defaultChannels(): array
    {
        return [Channels\AdminNoticeChannel::create(), Channels\WebhookChannel::create(), Channels\MailChannel::create()];
    }

    public static function severityRank(string $severity): int
    {
        $rank = array_search($severity, self::SEVERITIES, true);

        return $rank === false ? -1 : (int) $rank;
    }

    /** Meldet einen Zustand. Wirft nie. */
    public function raise(Alert $alert): AlertOutcome
    {
        if (self::$depth > 0) {
            $this->log('warning', 'Verschachtelter Alarm verworfen (raise() aus einem Alarm-Hook oder Kanal).', ['key' => self::safeKey($alert->key)]);

            return AlertOutcome::Rejected;
        }
        self::$depth++;
        try {
            $normalized = $this->normalize($alert);
            if (is_string($normalized)) {
                $this->log('warning', 'Alarm abgelehnt: {reason}', ['reason' => $normalized, 'key' => self::safeKey($alert->key)]);

                return AlertOutcome::Rejected;
            }

            return $this->record($normalized);
        } catch (\Throwable $e) {
            $this->log('error', 'Alarm konnte nicht verarbeitet werden ({exception}).', ['exception' => $e::class, 'key' => self::safeKey($alert->key)]);

            return AlertOutcome::Rejected;
        } finally {
            self::leave();
        }
    }

    /**
     * Führt eine Aufgabe aus, sobald kein `raise()`/`resolve()`/`flushSuppressed()` mehr läuft (sofort, wenn keiner
     * läuft). Gedacht für Kanäle, deren Arbeit selbst Alarme auslösen kann (sofortige Webhook-Zustellung, Audit 4.3
     * ALERT-03); eine Aufgabe gleichen Namens läuft je äußerem Aufruf nur einmal, die erste gewinnt. Wirft nie, Fehler
     * gehen in den Log-Kanal `alerts`.
     *
     * @internal nur für die Kanäle des Cores
     * @param \Closure(): void $task
     */
    public static function afterDispatch(string $name, \Closure $task): void
    {
        if (self::$depth > 0) {
            self::$afterDispatch[$name] ??= $task;

            return;
        }
        self::runAfterDispatch($name, $task);
    }

    /** Verlässt den geschützten Abschnitt; der äußerste Aufruf arbeitet danach die Aufgaben aus {@see afterDispatch()} ab. */
    private static function leave(): void
    {
        self::$depth--;
        if (self::$depth > 0) {
            return;
        }
        while (self::$afterDispatch !== []) {
            $name = (string) array_key_first(self::$afterDispatch);
            $task = self::$afterDispatch[$name];
            // Vor dem Aufruf entfernen: löst die Aufgabe selbst einen Alarm aus, plant dessen Kanal neu ein.
            unset(self::$afterDispatch[$name]);
            self::runAfterDispatch($name, $task);
        }
    }

    private static function runAfterDispatch(string $name, \Closure $task): void
    {
        try {
            $task();
        } catch (\Throwable $e) {
            try {
                Logger::instance()->withChannel('alerts')->log('error', 'Nachgelagerte Aufgabe {task} ist gescheitert ({exception}).', ['task' => $name, 'exception' => $e::class]);
            } catch (\Throwable) {
                // Protokollierung darf die Quelle nie zum Absturz bringen.
            }
        }
    }

    /**
     * Entwarnung. Zustellung „behoben“ nur nach einer Zustellung in dieser Phase, ab `error` und mit `alerts.send_resolved`.
     * Liefert seit 4.3.3 true, wenn dieser Aufruf entwarnt hat (Audit 4.3 ALERT-05; bisher ohne Rückgabewert).
     */
    public function resolve(string $key, string $message = ''): bool
    {
        if (self::$depth > 0 || !self::validKey($key)) {
            return false;
        }
        $resolved = false;
        self::$depth++;
        try {
            $row = $this->row($key);
            if ($row === null || $row->resolved_at !== null) {
                return false;
            }
            $now = $this->now();
            $statement = $this->db->execute("UPDATE {$this->table} SET resolved_at = ? WHERE alert_key = ? AND resolved_at IS NULL", [$now, $key]);
            if ($statement->rowCount() !== 1) {
                return false;
            }
            $resolved = true;

            $alert = self::alertFromRow($row);
            $sentInPhase = $row->last_sent_at !== null && (string) $row->last_sent_at >= (string) $row->first_raised_at;
            if ($sentInPhase && self::severityRank($alert->severity) >= 2 && $this->settings->sendResolved()) {
                $resolvedMessage = mb_substr(Redactor::redactText(self::oneParagraph($message)), 0, self::MAX_MESSAGE_LENGTH);
                $this->dispatch(new AlertDelivery(AlertDelivery::RESOLVED, $alert, (string) $row->first_raised_at, (int) $row->occurrences, 0, $resolvedMessage));
            }

            Hooks::doActionIsolated(self::HOOK_RESOLVED, $this->hookErrorHandler(self::HOOK_RESOLVED), $key);
        } catch (\Throwable $e) {
            $this->log('error', 'Entwarnung fehlgeschlagen ({exception}).', ['exception' => $e::class, 'key' => self::safeKey($key)]);
        } finally {
            self::leave();
        }

        return $resolved;
    }

    /**
     * Audit 4.3 ALERT-05: entwarnt einen offenen Alarm von Hand (Seite „Entwarnen“, `alerts:resolve`) und bestätigt ihn
     * zugleich; true, wenn dieser Aufruf entwarnt hat. Entwarnungsmail wie bei {@see resolve()} mit dem Text aus
     * {@see MANUAL_RESOLVE_MESSAGES}. Der Hook `cms_alert_resolved` läuft dabei noch vor der Bestätigung. Eine bestehende
     * Bestätigung bleibt; der Zustand selbst wird nicht geprüft.
     *
     * @param 'admin'|'cli' $origin
     */
    public function resolveManually(string $key, ?int $userId, string $origin): bool
    {
        $message = self::MANUAL_RESOLVE_MESSAGES[$origin] ?? null;
        if ($message === null || !$this->resolve($key, $message)) {
            return false;
        }
        try {
            // Nur die eben entwarnte Phase bestätigen: eine inzwischen neu begonnene Phase hat resolved_at = NULL.
            $this->db->execute(
                "UPDATE {$this->table} SET acknowledged_at = ?, acknowledged_by = ?
                 WHERE alert_key = ? AND acknowledged_at IS NULL AND resolved_at IS NOT NULL",
                [$this->now(), $userId !== null && $userId > 0 ? $userId : null, $key]
            );
        } catch (\Throwable $e) {
            $this->log('error', 'Bestätigung beim Entwarnen fehlgeschlagen ({exception}).', ['exception' => $e::class, 'key' => self::safeKey($key)]);
        }
        $this->audit('alerts.resolved_manually', 'Alarm von Hand entwarnt: ' . $key, ['alert' => $key, 'origin' => $origin], 'warning');

        return true;
    }

    /**
     * Audit 4.3 ALERT-05: entwarnt alle offenen Alarme einer Plugin-Quelle von Hand (höchstens 500 je Aufruf), etwa
     * Alarme, die bis 4.3.1 beim Deaktivieren eines Plugins durch das CMS offen blieben.
     *
     * @param 'admin'|'cli' $origin
     * @return list<string> entwarnte Schlüssel
     */
    public function resolveSourceManually(string $source, ?int $userId, string $origin): array
    {
        $resolved = [];
        foreach ($this->openKeysOfSource($source) as $key) {
            if ($this->resolveManually($key, $userId, $origin)) {
                $resolved[] = $key;
            }
        }

        return $resolved;
    }

    /**
     * Bestätigt einen noch unbestätigten Alarm: offen, oder entwarnt mit `error`/`critical` (deren Admin-Hinweis bleibt bis
     * zur Bestätigung); true, wenn dieser Aufruf ihn bestätigt hat.
     */
    public function acknowledge(string $key, ?int $userId): bool
    {
        if (!self::validKey($key)) {
            return false;
        }
        try {
            $statement = $this->db->execute(
                "UPDATE {$this->table} SET acknowledged_at = ?, acknowledged_by = ?
                 WHERE alert_key = ? AND acknowledged_at IS NULL AND (resolved_at IS NULL OR severity IN ('error', 'critical'))",
                [$this->now(), $userId !== null && $userId > 0 ? $userId : null, $key]
            );
            if ($statement->rowCount() !== 1) {
                return false;
            }
            $this->audit('alerts.acknowledged', 'Alarm bestätigt: ' . $key, ['alert' => $key], 'info');
            if (in_array(explode(':', $key, 2)[0], self::RESOLVE_ON_ACK, true)) {
                $this->resolve($key, 'Vom Admin bestätigt.');
            }

            return true;
        } catch (\Throwable $e) {
            $this->log('error', 'Bestätigung fehlgeschlagen ({exception}).', ['exception' => $e::class, 'key' => self::safeKey($key)]);

            return false;
        }
    }

    /**
     * Stündlich: stellt für offene Alarme mit unterdrückten Wiederholungen nach Ablauf des Cooldowns eine
     * Zusammenfassung zu („n× seit letzter Meldung“). Seit 4.4.6 holt sie danach gescheiterte Alarm-Mails einmal nach.
     *
     * @return int Anzahl zugestellter Zusammenfassungen
     */
    public function flushSuppressed(int $limit = 200): int
    {
        if (self::$depth > 0) {
            return 0;
        }
        self::$depth++;
        $delivered = 0;
        try {
            // Vor den Zusammenfassungen lesen: Was dabei neu scheitert, folgt erst im nächsten Lauf.
            $failedMails = $this->db->get_results(
                "SELECT * FROM {$this->table} WHERE resolved_at IS NULL AND acknowledged_at IS NULL AND last_channels LIKE ?
                 ORDER BY last_raised_at ASC LIMIT " . max(1, min(1000, $limit)),
                ['%' . self::MAIL_FAILED]
            );
            $rows = $this->db->get_results(
                "SELECT * FROM {$this->table} WHERE resolved_at IS NULL AND suppressed_count > 0
                 ORDER BY last_raised_at ASC LIMIT " . max(1, min(1000, $limit))
            );
            foreach ($rows as $row) {
                $alert = self::alertFromRow($row);
                $threshold = $this->cooldownThreshold($alert);
                $claim = $this->db->execute(
                    "UPDATE {$this->table} SET last_sent_at = ?, suppressed_count = 0
                     WHERE alert_key = ? AND resolved_at IS NULL AND suppressed_count > 0
                       AND (last_sent_at IS NULL OR last_sent_at < ?)",
                    [$this->now(), $alert->key, $threshold]
                );
                if ($claim->rowCount() !== 1) {
                    continue;
                }
                $delivery = new AlertDelivery(AlertDelivery::RAISED, $alert, (string) $row->first_raised_at, (int) $row->occurrences, (int) $row->suppressed_count);
                $this->finish($delivery, ...$this->dispatch($delivery));
                $delivered++;
            }
            foreach ($failedMails as $row) {
                $this->retryMail($row);
            }
        } catch (\Throwable $e) {
            $this->log('error', 'Zusammenfassungen fehlgeschlagen ({exception}).', ['exception' => $e::class]);
        } finally {
            self::leave();
        }

        return $delivered;
    }

    /**
     * Stellt eine gescheiterte Alarm-Mail einmal nach (4.4.6), allein über den Mail-Kanal: Admin-Hinweis und Webhook gingen schon
     * hinaus. Ist das Stundenbudget verbraucht, folgt sie im nächsten Lauf.
     */
    private function retryMail(object $row): void
    {
        $alert = self::alertFromRow($row);
        $delivery = new AlertDelivery(AlertDelivery::RAISED, $alert, (string) $row->first_raised_at, (int) $row->occurrences, 0);
        $channel = array_find($this->channels, static fn (AlertChannel $channel): bool => $channel->name() === self::MAIL_CHANNEL);
        if ($channel === null || $this->quiet($alert->key) || !$channel->wants($delivery, $this->settings) || !$this->takeFromMailBudget($delivery)) {
            return;
        }
        $marked = (string) $row->last_channels;
        // Nur der Lauf, der die Kennzeichnung ändert, sendet; eine Zusammenfassung von eben hat last_sent_at schon verschoben.
        $claim = $this->db->execute(
            "UPDATE {$this->table} SET last_channels = ? WHERE alert_key = ? AND resolved_at IS NULL AND last_channels = ? AND last_sent_at <=> ?",
            [$marked . '!', $alert->key, $marked, $row->last_sent_at]
        );
        if ($claim->rowCount() !== 1) {
            return;
        }
        try {
            $sent = $channel->deliver($delivery, $this->settings);
        } catch (\Throwable $e) {
            $sent = false;
            $this->log('error', 'Alarm-Kanal {channel} ist gescheitert ({exception}).', ['channel' => self::MAIL_CHANNEL, 'exception' => $e::class, 'key' => $alert->key]);
        }
        if ($sent) {
            $this->db->execute("UPDATE {$this->table} SET last_channels = ? WHERE alert_key = ? AND last_channels = ?", [rtrim($marked, '!'), $alert->key, $marked . '!']);
        }
        $this->audit(
            'alerts.mail_retried',
            ($sent ? 'Alarm-Mail nachgeholt: ' : 'Alarm-Mail auch beim zweiten Versuch nicht zugestellt: ') . $alert->title,
            ['alert' => $alert->key, 'alert_source' => $alert->source, 'alert_severity' => $alert->severity],
            $sent ? 'info' : 'warning'
        );
    }

    /**
     * Offene (nicht entwarnte) Alarme, zuletzt ausgelöste zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function openAlerts(int $limit = 50): array
    {
        try {
            $rows = $this->db->get_results(
                "SELECT * FROM {$this->table} WHERE resolved_at IS NULL ORDER BY last_raised_at DESC, alert_key ASC LIMIT " . max(1, min(500, $limit))
            );
        } catch (\Throwable) {
            return [];
        }

        return array_map(self::rowToArray(...), $rows);
    }

    /**
     * Schlüssel offener Alarme mit dem Präfix `<basis>:` (Audit 4.3 OPS-07), etwa `ops.lock_overdue:`; nach Schlüssel
     * sortiert, höchstens 500. Ungültiges Präfix oder Fehler: `[]`.
     *
     * @return list<string>
     */
    public function openKeys(string $prefix, int $limit = 500): array
    {
        if (preg_match('/^[a-z][a-z0-9_]*\.[a-z0-9_]+:\z/', $prefix) !== 1) {
            return [];
        }
        try {
            $keys = $this->db->get_col(
                "SELECT alert_key FROM {$this->table} WHERE resolved_at IS NULL AND alert_key LIKE ? ESCAPE '!' ORDER BY alert_key ASC LIMIT " . max(1, min(500, $limit)),
                [str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix) . '%']
            );
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_map('strval', $keys));
    }

    /**
     * Alarme für die Übersicht und den Admin-Hinweis: offene sowie entwarnte `error`/`critical`, die noch niemand
     * bestätigt hat. Offene zuerst, dann nach Schwere und letzter Auslösung.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingAlerts(int $limit = 100): array
    {
        try {
            $rows = $this->db->get_results(
                "SELECT * FROM {$this->table}
                 WHERE resolved_at IS NULL OR (acknowledged_at IS NULL AND severity IN ('error', 'critical'))
                 ORDER BY resolved_at IS NULL DESC, FIELD(severity, 'info', 'warning', 'error', 'critical') DESC, last_raised_at DESC, alert_key ASC
                 LIMIT " . max(1, min(500, $limit))
            );
        } catch (\Throwable) {
            return [];
        }

        return array_map(self::rowToArray(...), $rows);
    }

    /**
     * Zustand eines Schlüssels (wie in {@see openAlerts()}) oder null.
     *
     * @return array<string, mixed>|null
     */
    public function state(string $key): ?array
    {
        if (!self::validKey($key)) {
            return null;
        }
        try {
            $row = $this->db->get_row("SELECT * FROM {$this->table} WHERE alert_key = ?", [$key]);
        } catch (\Throwable) {
            return null;
        }

        return $row !== null ? self::rowToArray($row) : null;
    }

    /**
     * Testalarm `system.test` in der gewählten Schwere: beginnt immer eine neue Phase (die alte Zeile wird gelöscht,
     * sonst hielte der Cooldown eine Wiederholung zurück), wird zugestellt und sofort entwarnt. `$origin`: `admin`
     * oder `cli`.
     */
    public function sendTest(string $severity, string $origin): AlertOutcome
    {
        if (!in_array($severity, self::SEVERITIES, true) || !in_array($origin, ['admin', 'cli'], true)) {
            return AlertOutcome::Rejected;
        }
        try {
            $this->db->execute("DELETE FROM {$this->table} WHERE alert_key = ?", [self::TEST_KEY]);
        } catch (\Throwable $e) {
            $this->log('error', 'Testalarm fehlgeschlagen ({exception}).', ['exception' => $e::class]);

            return AlertOutcome::Rejected;
        }
        $outcome = $this->raise(new Alert(
            self::TEST_KEY,
            'system',
            $severity,
            'Testalarm',
            $origin === 'cli'
                ? 'Testalarm von der Konsole (php cli.php alerts:test). Kommt diese Nachricht an, funktioniert der Kanal; der Alarm wird sofort entwarnt.'
                : 'Testalarm aus Website-Zustand → Alarme. Kommt diese Nachricht an, funktioniert der Kanal; der Alarm wird sofort entwarnt.',
            ['origin' => $origin]
        ));
        $this->resolve(self::TEST_KEY, 'Testalarm beendet.');

        return $outcome;
    }

    /** @return array<string, mixed> */
    private static function rowToArray(object $row): array
    {
        $entry = (array) $row;
        $context = json_decode((string) ($entry['context_json'] ?? ''), true);
        $entry['context'] = is_array($context) ? $context : [];
        unset($entry['context_json']);
        // `last_channels` nennt nach außen nur erfolgreiche Kanäle.
        $channels = explode(',', (string) ($entry['last_channels'] ?? ''));
        $sent = array_diff($channels, [self::MAIL_FAILED, self::MAIL_GIVEN_UP]);
        $entry['mail_failed'] = $sent !== $channels;
        $entry['last_channels'] = implode(',', $sent) ?: null;
        foreach (['occurrences', 'suppressed_count'] as $int) {
            $entry[$int] = (int) $entry[$int];
        }
        $entry['acknowledged_by'] = $entry['acknowledged_by'] !== null ? (int) $entry['acknowledged_by'] : null;

        return $entry;
    }

    /**
     * true, wenn `alert_state` existiert. Quellen fragen das vor `raise()`/`resolve()`, damit vor dem Datenbank-Update
     * auf v28 nicht jeder Cron-Lauf einen Fehler ins Log schreibt (ein Treffer wird je Anfrage gemerkt).
     */
    public function available(): bool
    {
        try {
            return $this->db->tableExists($this->table);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Prüft einen Schlüssel nach `KEY_PATTERN` und Länge (`\z`: ein abschließender Zeilenumbruch gilt nicht). */
    public static function validKey(string $key): bool
    {
        return strlen($key) <= self::MAX_KEY_LENGTH && preg_match(self::KEY_PATTERN, $key) === 1;
    }

    public static function validSource(string $source): bool
    {
        return in_array($source, self::SOURCES, true) || preg_match(self::PLUGIN_SOURCE_PATTERN, $source) === 1;
    }

    /**
     * Normalisierter und redigierter Alarm oder der Ablehnungsgrund.
     */
    private function normalize(Alert $alert): Alert|string
    {
        if (!self::validKey($alert->key)) {
            return 'invalid_key';
        }
        if (!self::validSource($alert->source)) {
            return 'invalid_source';
        }
        if (!in_array($alert->severity, self::SEVERITIES, true)) {
            return 'invalid_severity';
        }
        $severity = $alert->severity;
        $pluginType = AlertTypes::baseKey($alert->key);
        if ($pluginType !== null || str_starts_with($alert->source, 'plugin:')) {
            // W3.7: Plugins melden nur angemeldete, eingeschaltete Typen unter ihrer eigenen Quelle.
            $type = $pluginType !== null ? $this->types->get($pluginType) : null;
            if ($type === null) {
                return $pluginType === null ? 'plugin_key_required' : 'plugin_type_unknown';
            }
            if ($alert->source !== 'plugin:' . $type['slug']) {
                return 'plugin_source_mismatch';
            }
            if (!$this->settings->pluginEnabled($pluginType)) {
                return 'plugin_type_disabled';
            }
            $severity = $this->settings->pluginSeverity($pluginType, $type['severity']);
        }
        $title = trim((string) preg_replace('/\s+/u', ' ', $alert->title));
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE_LENGTH) {
            return $title === '' ? 'empty_title' : 'title_too_long';
        }
        $message = self::oneParagraph($alert->message);
        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            return 'message_too_long';
        }

        // Audit 4.3 ALERT-02: Der Redactor kann verlängern (`[entfernt]` ist länger als z. B. „::1“); erst redigieren,
        // dann kürzen, sonst scheitert das UPDATE von `title VARCHAR(150)` unter striktem sql_mode.
        return new Alert(
            $alert->key,
            $alert->source,
            $severity,
            mb_substr(Redactor::redactText($title), 0, self::MAX_TITLE_LENGTH),
            mb_substr(Redactor::redactText($message), 0, self::MAX_MESSAGE_LENGTH),
            self::normalizeContext($alert->context)
        );
    }

    private function record(Alert $alert): AlertOutcome
    {
        $now = $this->now();
        $rank = self::severityRank($alert->severity);
        $context = $alert->context === [] ? null : json_encode($alert->context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        // Jeder Weg, der sofort zustellt, beansprucht die Zustellung im selben Statement, das ihn entscheidet; sonst
        // könnte ein paralleler Lauf mit dem bedingten Anspruch unten dazwischenkommen.
        $claimed = false;
        $suppressedSinceLast = 0;

        $before = $this->row($alert->key);
        // Audit 4.3 ALERT-08: Ein Plugin mit Schlüsselzusatz je Objekt soll die Tabelle nicht unbegrenzt füllen.
        // Vorhandene Schlüssel und Core-Alarme laufen weiter.
        if ($before === null && str_starts_with($alert->source, 'plugin:') && $this->stateFull($alert)) {
            return AlertOutcome::Rejected;
        }
        if ($before === null) {
            $inserted = $this->db->execute(
                "INSERT IGNORE INTO {$this->table} (alert_key, source, severity, title, message, context_json,
                    first_raised_at, last_raised_at, last_sent_at, occurrences, suppressed_count)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0)",
                [$alert->key, $alert->source, $alert->severity, $alert->title, $alert->message, $context, $now, $now, $now]
            );
            $claimed = $inserted->rowCount() === 1;
            $before = $claimed ? null : $this->row($alert->key);
        }

        if (!$claimed && $before !== null) {
            $newPhase = false;
            if ($before->resolved_at !== null) {
                // War entwarnt: neue Phase. Nur der Lauf, der resolved_at zurücksetzt, beginnt sie; ab `error` stellt
                // er sofort zu, darunter gilt der Cooldown der letzten Zustellung (Flatterschutz).
                $sentAt = $rank >= 2 ? ', last_sent_at = ?' : '';
                $reopened = $this->db->execute(
                    "UPDATE {$this->table} SET source = ?, severity = ?, title = ?, message = ?, context_json = ?,
                        first_raised_at = ?, last_raised_at = ?, occurrences = 1, suppressed_count = 0,
                        acknowledged_at = NULL, acknowledged_by = NULL, resolved_at = NULL{$sentAt}
                     WHERE alert_key = ? AND resolved_at IS NOT NULL",
                    array_merge(
                        [$alert->source, $alert->severity, $alert->title, $alert->message, $context, $now, $now],
                        $rank >= 2 ? [$now] : [],
                        [$alert->key]
                    )
                );
                $newPhase = $reopened->rowCount() === 1;
                $claimed = $newPhase && $rank >= 2;
            }
            if (!$newPhase) {
                // Offene Phase: die Schwere steigt nur; der Lauf, der sie anhebt, stellt sofort zu. Audit 4.3 ALERT-01: Eine
                // Eskalation hebt die Bestätigung auf, sonst bliebe der schwerere Alarm ohne Admin-Hinweis und unbestätigbar.
                $claimed = $this->db->execute(
                    "UPDATE {$this->table} SET severity = ?, last_sent_at = ?, suppressed_count = 0, acknowledged_at = NULL, acknowledged_by = NULL
                     WHERE alert_key = ? AND resolved_at IS NULL AND FIELD(severity, 'info', 'warning', 'error', 'critical') < ?",
                    [$alert->severity, $now, $alert->key, $rank + 1]
                )->rowCount() === 1;
                $suppressedSinceLast = $claimed ? (int) $before->suppressed_count : 0;
                $this->db->execute(
                    "UPDATE {$this->table} SET source = ?, title = ?, message = ?, context_json = ?, last_raised_at = ?,
                        occurrences = occurrences + 1
                     WHERE alert_key = ?",
                    [$alert->source, $alert->title, $alert->message, $context, $now, $alert->key]
                );
            }
        }

        $row = $this->row($alert->key);
        if ($row === null) {
            throw new \RuntimeException('alert_state-Zeile fehlt nach dem Schreiben.');
        }
        // Die gespeicherte Schwere kann höher sein als die gemeldete (Maximum der offenen Phase).
        $current = new Alert($alert->key, $alert->source, (string) $row->severity, $alert->title, $alert->message, $alert->context);

        if (!$claimed) {
            $suppressedSinceLast = (int) $row->suppressed_count;
            $claim = $this->db->execute(
                "UPDATE {$this->table} SET last_sent_at = ?, suppressed_count = 0
                 WHERE alert_key = ? AND (last_sent_at IS NULL OR last_sent_at < ?)",
                [$now, $alert->key, $this->cooldownThreshold($current)]
            );
            if ($claim->rowCount() !== 1) {
                $this->db->execute("UPDATE {$this->table} SET suppressed_count = suppressed_count + 1 WHERE alert_key = ?", [$alert->key]);

                return AlertOutcome::Suppressed;
            }
        }

        $delivery = new AlertDelivery(AlertDelivery::RAISED, $current, (string) $row->first_raised_at, (int) $row->occurrences, $suppressedSinceLast);
        $this->finish($delivery, ...$this->dispatch($delivery));

        return AlertOutcome::Delivered;
    }

    /**
     * Gibt die Zustellung an alle Kanäle, die sie wollen.
     *
     * @return array{0: list<string>, 1: list<string>} erfolgreiche und gescheiterte Kanäle; wer die Zustellung nicht will oder über dem
     *                                                 Mail-Budget liegt, steht in keiner Liste
     */
    private function dispatch(AlertDelivery $delivery): array
    {
        $succeeded = [];
        $failed = [];
        foreach ($this->channels as $channel) {
            $name = 'unbekannt';
            try {
                $name = $channel->name();
                if ($name !== self::ADMIN_NOTICE_CHANNEL && $this->quiet($delivery->alert->key)) {
                    continue;
                }
                if (!$channel->wants($delivery, $this->settings)) {
                    continue;
                }
                if ($name === self::MAIL_CHANNEL && !$this->consumeMailBudget($delivery)) {
                    $this->log('warning', 'Alarm-Mail über dem Stundenbudget unterdrückt.', ['key' => $delivery->alert->key, 'severity' => $delivery->alert->severity]);
                    continue;
                }
                if ($channel->deliver($delivery, $this->settings)) {
                    $succeeded[] = $name;
                } else {
                    $failed[] = $name;
                    $this->log('warning', 'Alarm-Kanal {channel} hat nicht zugestellt.', ['channel' => $name, 'key' => $delivery->alert->key]);
                }
            } catch (\Throwable $e) {
                $failed[] = $name;
                $this->log('error', 'Alarm-Kanal {channel} ist gescheitert ({exception}).', ['channel' => $name, 'exception' => $e::class, 'key' => $delivery->alert->key]);
            }
        }

        return [$succeeded, $failed];
    }

    /** Schonfrist nach dem Upgrade: Schlüssel aus {@see QUIET_KEYS} nur an den Admin-Hinweis. */
    private function quiet(string $key): bool
    {
        if (!in_array($key, self::QUIET_KEYS, true)) {
            return false;
        }
        $until = $this->settings->quietUntil();

        return $until !== null && ($this->clock)() < $until;
    }

    /**
     * @param list<string> $channels
     * @param list<string> $failed
     */
    private function finish(AlertDelivery $delivery, array $channels, array $failed): void
    {
        $alert = $delivery->alert;
        $marked = in_array(self::MAIL_CHANNEL, $failed, true) ? [...$channels, self::MAIL_FAILED] : $channels;
        $this->db->execute(
            "UPDATE {$this->table} SET last_channels = ? WHERE alert_key = ?",
            [$marked === [] ? null : substr(implode(',', $marked), -60), $alert->key]
        );
        Hooks::doActionIsolated(self::HOOK_RAISED, $this->hookErrorHandler(self::HOOK_RAISED), $alert, AlertOutcome::Delivered);
        $this->audit(
            'alerts.raised',
            ($channels !== [] ? 'Alarm zugestellt: ' : 'Alarm nicht zugestellt: ') . $alert->title,
            [
                // Nicht „alert_key“: Der Redactor maskiert Felder, die auf „key“ enden.
                'alert' => $alert->key,
                'alert_source' => $alert->source,
                'alert_severity' => $alert->severity,
                'channels' => $channels,
                'suppressed_since_last' => $delivery->suppressedSinceLast,
            ] + ($failed !== [] ? ['failed_channels' => $failed] : []),
            self::severityRank($alert->severity) >= 2 ? 'warning' : 'info'
        );
    }

    /**
     * Verbraucht eine Mail aus dem Budget der laufenden Stunde (UTC); über dem Budget zählt `alerts.mail_budget_dropped`.
     * Audit 4.3 ALERT-06: Die Reserve ({@see AlertSettings::criticalMailReserve()}) nutzen nur Alarme mit `critical`;
     * alle anderen Mails und Entwarnungen enden beim Budget minus Reserve. Verworfene Mails werden nicht nachgeholt.
     */
    private function consumeMailBudget(AlertDelivery $delivery): bool
    {
        if ($this->takeFromMailBudget($delivery)) {
            return true;
        }
        $this->bumpHourCounter(self::MAIL_DROPPED_OPTION, gmdate('Y-m-d H', ($this->clock)()), null);

        return false;
    }

    private function takeFromMailBudget(AlertDelivery $delivery): bool
    {
        $hour = gmdate('Y-m-d H', ($this->clock)());
        $limit = $this->settings->maxMailsPerHour();
        if ($delivery->isResolved() || $delivery->alert->severity !== 'critical') {
            $limit -= $this->settings->criticalMailReserve();
        }

        return $this->bumpHourCounter(self::MAIL_BUDGET_OPTION, $hour, $limit);
    }

    /**
     * Zähler „Stunde|Anzahl“ in `settings` atomar erhöhen; false, wenn `$limit` in dieser Stunde erreicht ist.
     */
    private function bumpHourCounter(string $option, string $hour, ?int $limit): bool
    {
        $settings = $this->db->getPrefix() . 'settings';
        $this->db->execute("INSERT IGNORE INTO {$settings} (option_name, option_value, autoload) VALUES (?, '', 0)", [$option]);
        $statement = $this->db->execute(
            "UPDATE {$settings}
                SET option_value = CASE WHEN LEFT(option_value, 13) = ?
                    THEN CONCAT(?, '|', CAST(SUBSTRING(option_value, 15) AS UNSIGNED) + 1)
                    ELSE CONCAT(?, '|1') END
              WHERE option_name = ? AND (LEFT(option_value, 13) <> ? OR CAST(SUBSTRING(option_value, 15) AS UNSIGNED) < ?)",
            [$hour, $hour, $hour, $option, $hour, $limit ?? PHP_INT_MAX]
        );

        return $statement->rowCount() === 1;
    }

    /**
     * Audit 4.3 ALERT-08: true, wenn `alert_state` die Obergrenze erreicht hat (gezählt werden alle Zeilen, auch
     * entwarnte); meldet das im Log (jedes Mal) und im Audit (einmal je Stunde).
     */
    private function stateFull(Alert $alert): bool
    {
        $rows = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table}");
        if ($rows < self::MAX_STATE_ROWS) {
            return false;
        }
        $this->log('warning', 'Alarm abgelehnt: {reason}', ['reason' => 'state_full', 'key' => $alert->key, 'rows' => $rows, 'limit' => self::MAX_STATE_ROWS]);
        if ($this->bumpHourCounter(self::STATE_FULL_OPTION, gmdate('Y-m-d H', ($this->clock)()), 1)) {
            $this->audit(
                'alerts.state_full',
                'Alarmtabelle voll: neuer Plugin-Alarm verworfen (' . $alert->key . ')',
                ['alert' => $alert->key, 'alert_source' => $alert->source, 'rows' => $rows, 'limit' => self::MAX_STATE_ROWS],
                'warning'
            );
        }

        return true;
    }

    private function cooldownThreshold(Alert $alert): string
    {
        return gmdate('Y-m-d H:i:s', ($this->clock)() - 60 * $this->settings->cooldownMinutes($alert->severity, $alert->key));
    }

    private function row(string $key): ?object
    {
        return $this->db->get_row("SELECT * FROM {$this->table} WHERE alert_key = ?", [$key]);
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', ($this->clock)());
    }

    private static function alertFromRow(object $row): Alert
    {
        $context = json_decode((string) ($row->context_json ?? ''), true);

        return new Alert(
            (string) $row->alert_key,
            (string) $row->source,
            (string) $row->severity,
            (string) $row->title,
            (string) ($row->message ?? ''),
            is_array($context) ? $context : []
        );
    }

    /**
     * Skalare und Listen davon, höchstens 20 Schlüssel, Tiefe 2, Zeichenketten bis 200 Zeichen; sensible Schlüssel
     * und Werte ersetzt, Objekte (auch Ausnahmen) als Klassenname.
     *
     * @param array<mixed> $context
     * @return array<string, mixed>
     */
    private static function normalizeContext(array $context, int $depth = 1): array
    {
        $normalized = [];
        foreach ($context as $key => $value) {
            if (count($normalized) >= self::MAX_CONTEXT_KEYS) {
                break;
            }
            $name = (string) $key;
            if (is_string($key) && self::redactedContextKey($key)) {
                $normalized[$name] = Redactor::REMOVED;
                continue;
            }
            if (is_array($value)) {
                if ($depth >= 2) {
                    continue;
                }
                $normalized[$name] = self::normalizeContext($value, $depth + 1);
                continue;
            }
            $normalized[$name] = match (true) {
                is_string($value) => mb_substr(Redactor::redactText($value), 0, self::MAX_CONTEXT_STRING),
                is_int($value), is_float($value), is_bool($value), $value === null => $value,
                is_object($value) => $value::class,
                default => get_debug_type($value),
            };
        }

        return $normalized;
    }

    private static function redactedContextKey(string $key): bool
    {
        if (Redactor::isRedactedKey($key)) {
            return true;
        }
        $normalized = strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key) ?? $key);
        $parts = array_filter(explode('_', trim(preg_replace('/[^a-z0-9]+/', '_', $normalized) ?? $normalized, '_')));
        $joined = implode('_', $parts);
        foreach (self::REDACTED_KEY_PARTS as $part) {
            if (in_array($part, $parts, true) || str_ends_with($joined, $part) || (str_contains($part, '_') && str_contains($joined, $part))) {
                return true;
            }
        }

        return false;
    }

    /** Klartext ohne Steuerzeichen (Zeilenumbrüche bleiben), getrimmt. */
    private static function oneParagraph(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return trim((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $text));
    }

    private static function safeKey(string $key): string
    {
        return self::validKey($key) ? $key : '[ungültig]';
    }

    /** @return \Closure(\Throwable, callable): void */
    private function hookErrorHandler(string $hook): \Closure
    {
        return function (\Throwable $e) use ($hook): void {
            $this->log('warning', 'Callback an {hook} ist gescheitert ({exception}).', ['hook' => $hook, 'exception' => $e::class]);
        };
    }

    /** @param array<string, mixed> $metadata */
    private function audit(string $action, string $description, array $metadata, string $severity): void
    {
        try {
            ($this->audit)($action, $description, $metadata, $severity);
        } catch (\Throwable) {
            // Audit darf die Alarmierung nicht stoppen.
        }
    }

    /** @param array<string, mixed> $context */
    private function log(string $level, string $message, array $context = []): void
    {
        try {
            Logger::instance()->withChannel('alerts')->log($level, $message, $context);
        } catch (\Throwable) {
            // Protokollierung darf die Quelle nie zum Absturz bringen.
        }
    }
}
