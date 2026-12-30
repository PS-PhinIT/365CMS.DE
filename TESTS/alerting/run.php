<?php
/**
 * Tests der Alarmierung (4.3.0, W3.1 bis W3.6): `CMS\Services\Alerts\AlertService` mit Entprellung, Mail-Budget,
 * Rekursionsschutz, Redaktion, Hooks und `alert_state`; Kanäle (W3.2); Quellen mit Ereignis und Sicherheits-Scan (W3.3);
 * Prüfer und `alerts:check` (W3.4); Seite *Monitoring → Alarme* über `AlertAdmin` (W3.5);
 * `alerts:list`, `alerts:test`, `alerts:ack` (W3.6); Entwarnen von Hand mit `alerts:resolve` und auf der Seite (Audit 4.3 ALERT-05).
 *
 * Ohne Datenbank laufen die Prüfungen von Schlüssel, Quelle, Schwere und Einstellungen sowie die Quelltextprüfungen;
 * alle Abläufe von `raise()` laufen gegen MariaDB/MySQL (`CMS_TEST_DB_HOST`, `CMS_TEST_DB_USER`, `CMS_TEST_DB_PASS`),
 * weil der Dienst auf `INSERT IGNORE`, `FIELD()` und bedingte `UPDATE` setzt. Gleichzeitige Meldungen prüft die Suite
 * mit echten Kindprozessen (`child.php`).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/alerting/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

require_once dirname(__DIR__) . '/lib/Mutant.php';
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        Mutant::load($file);
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';

use CMS\Hooks;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertAdmin;
use CMS\Services\Alerts\AlertChannel;
use CMS\Services\Alerts\AlertDelivery;
use CMS\Services\Alerts\AlertOutcome;
use CMS\Services\Alerts\AlertSchema;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;
use CMS\Services\Alerts\AlertTypes;
use CMS\Services\Alerts\Channels\AdminNoticeChannel;
use CMS\Services\Alerts\Channels\MailChannel;
use CMS\Services\Alerts\Channels\WebhookChannel;
use CMS\Services\Alerts\Sources\AlertCheck;
use CMS\Services\Alerts\Sources\AlertChecks;
use CMS\Services\Alerts\Sources\BackupStaleCheck;
use CMS\Services\Alerts\Sources\CronStaleCheck;
use CMS\Services\Alerts\Sources\DiskSpaceCheck;
use CMS\Services\Alerts\Sources\EventSources;
use CMS\Services\Alerts\Sources\LockOverdueCheck;
use CMS\Services\Alerts\Sources\MailQueueCheck;
use CMS\Services\Alerts\Sources\SchemaPendingCheck;
use CMS\Services\DataRetentionService;
use CMS\Services\FeatureHooks\AlertHooks;
use CMS\Services\SecurityAlertService;
use CMS\Services\Webhooks\WebhookService;

T::$verbose = in_array('-v', $argv ?? [], true);

/** Kanal für die Tests: zeichnet Zustellungen auf, kann scheitern oder werfen. */
final class RecordingChannel implements AlertChannel
{
    /** @var list<AlertDelivery> */
    public array $deliveries = [];
    /** @var (\Closure(AlertDelivery): void)|null */
    public ?\Closure $onDeliver = null;

    public function __construct(
        private readonly string $name,
        public string $mode = 'ok',
        private readonly string $minSeverity = 'info',
        private readonly bool $resolved = true,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function wants(AlertDelivery $delivery, AlertSettings $settings): bool
    {
        if ($delivery->isResolved() && !$this->resolved) {
            return false;
        }

        return AlertService::severityRank($delivery->alert->severity) >= AlertService::severityRank($this->minSeverity);
    }

    public function deliver(AlertDelivery $delivery, AlertSettings $settings): bool
    {
        if ($this->mode === 'throw') {
            throw new RuntimeException('SMTP-Fehler: Passwort hunter2 an mail.example.org abgelehnt');
        }
        $this->deliveries[] = $delivery;
        if ($this->onDeliver !== null) {
            ($this->onDeliver)($delivery);
        }

        return $this->mode === 'ok';
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map(static fn (AlertDelivery $d): string => $d->kind . ':' . $d->alert->key, $this->deliveries);
    }
}

/** Testumgebung: Datenbank mit `settings` und `alert_state`, Uhr, Kanäle, aufgezeichnetes Audit. */
final class AlertFixture
{
    public int $time;
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>, 3: string}> */
    public array $audit = [];
    public RecordingChannel $notice;
    public RecordingChannel $webhook;
    public RecordingChannel $mail;
    public AlertService $service;
    /** Alarmtypen der Plugins (W3.7): `plugin:shop:sync` mit Schwelle `max_age` (Minuten, 5 bis 1 440, Standard 60). */
    public AlertTypes $types;

    /** @param array<string, string> $settings */
    public function __construct(public readonly MariaDbTestDatabase $db, array $settings = [], ?array $channels = null)
    {
        $this->time = gmmktime(10, 0, 0, 12, 7, 2026);
        foreach ($settings as $name => $value) {
            $db->execute('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', [$name, $value]);
        }
        $this->notice = new RecordingChannel('admin_notice', 'ok', 'warning', false);
        $this->webhook = new RecordingChannel('webhook', 'ok', 'warning', false);
        $this->mail = new RecordingChannel('mail', 'ok', 'warning');
        $this->types = new AlertTypes(static fn (): array => [shopAlertType()]);
        $this->service = $this->service($channels ?? [$this->notice, $this->webhook, $this->mail]);
    }

    /** @param list<AlertChannel> $channels */
    public function service(array $channels): AlertService
    {
        return new AlertService(
            $this->db,
            new AlertSettings($this->db),
            $channels,
            fn (): int => $this->time,
            function (string $action, string $description, array $metadata, string $severity): void {
                $this->audit[] = [$action, $description, $metadata, $severity];
            },
            $this->types
        );
    }

    public function minutes(int $minutes): void
    {
        $this->time += 60 * $minutes;
    }

    public function now(): string
    {
        return gmdate('Y-m-d H:i:s', $this->time);
    }

    public function row(string $key): ?object
    {
        return $this->db->get_row('SELECT * FROM cms_alert_state WHERE alert_key = ?', [$key]);
    }

    public function raise(string $key, string $severity = 'error', string $source = 'cron', array $context = [], string $title = 'Cron-Lauf fehlgeschlagen'): AlertOutcome
    {
        return $this->service->raise(new Alert($key, $source, $severity, $title, 'Der Lauf ist abgebrochen.', $context));
    }
}

/** Alarmtyp `plugin:shop:sync` des Test-Plugins „shop“ (W3.7). */
function shopAlertType(array $override = []): array
{
    return $override + [
        'key' => 'plugin:shop:sync',
        'label' => 'Shop-Abgleich',
        'description' => 'Abgleich mit dem Warenwirtschaftssystem',
        'severity' => 'warning',
        'thresholds' => ['max_age' => ['label' => 'Höchstalter', 'unit' => 'min', 'default' => 60, 'min' => 5, 'max' => 1440]],
    ];
}

/** Neue Testdatenbank mit `settings` und `alert_state` (wie `SchemaManager::getSchemaQueries()`). */
function alertDatabase(): MariaDbTestDatabase
{
    $db = MariaDbTestDatabase::create('+00:00');
    $queries = CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
    $db->execute($queries['settings']);
    $db->execute($queries['alert_state']);

    return $db;
}

/** Mail-Kanal mit aufgezeichneten Sende- und Einstellwegen. */
final class MailProbe
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: array<string, string>}> Weg, Empfänger, Betreff, Text, Kopfzeilen */
    public array $calls = [];
    public bool $directOk = true;
    public bool $queueOk = true;
    public bool $queueEnabled = true;
    /** @var list<string> Empfänger, an die jeder Weg scheitert */
    public array $failFor = [];
    public MailChannel $channel;

    public function __construct()
    {
        $record = function (string $way): \Closure {
            return function (string $to, string $subject, string $body, array $headers) use ($way): bool {
                $this->calls[] = [$way, $to, $subject, $body, $headers];

                return !in_array($to, $this->failFor, true) && ($way === 'direct' ? $this->directOk : $this->queueOk);
            };
        };
        $this->channel = new MailChannel($record('direct'), $record('queue'), fn (): bool => $this->queueEnabled, 'Testseite', 'https://cms.example.test');
    }

    /** @return list<string> Weg:Empfänger */
    public function ways(): array
    {
        return array_map(static fn (array $c): string => $c[0] . ':' . $c[1], $this->calls);
    }
}

function alertDelivery(string $key, string $severity, string $source = 'cron', string $kind = AlertDelivery::RAISED, array $context = [], int $suppressed = 0, string $resolved = ''): AlertDelivery
{
    return new AlertDelivery($kind, new Alert($key, $source, $severity, 'Titel ' . $key, 'Text des Alarms.', $context), '2026-12-07 02:15:04', 3, $suppressed, $resolved);
}

function mailSettings(array $extra = []): AlertSettings
{
    return new AlertSettings(null, $extra + ['monitor_email_notifications_enabled' => '1', 'monitor_alert_email' => 'ops@example.org, team@example.org']);
}

$root = dirname(__DIR__, 2);
$source = static fn (string $relative): string => (string) file_get_contents($root . '/' . $relative);

// ── Ohne Datenbank ────────────────────────────────────────────────────────────────────────────────

T::run('Schlüssel, Quelle, Schwere', static function (): void {
    foreach (['cron.failed:daily', 'cron.stale', 'backup.failed:full', 'webhook.endpoint_disabled:12', 'disk.low', 'system.test', 'cron.callback_failed:cms_cron_daily', 'payment.after_cancel:ord-2026.1'] as $key) {
        T::check(AlertService::validKey($key), 'gültig: ' . $key);
    }
    foreach (['', 'cron', 'Cron.failed', 'cron.failed:', 'cron.failed:a b', '1cron.x', 'cron..x', 'cron.failed:' . str_repeat('a', 61), "cron.stale\n", 'plugin:shop', 'plugin:Shop:sync', 'plugin:shop:Sync', 'plugin:shop:1sync', 'plugin:shop:sync:', 'plugin::sync', 'cron.x:' . str_repeat('a', 55) . '.' . str_repeat('b', 60)] as $key) {
        T::check(!AlertService::validKey($key), 'ungültig: ' . json_encode($key));
    }
    T::check(!AlertService::validKey('a' . str_repeat('b', 59) . '.' . str_repeat('c', 60)), 'über 120 Zeichen abgelehnt');
    T::check(AlertService::validKey('a' . str_repeat('b', 58) . '.' . str_repeat('c', 60)), 'genau 120 Zeichen angenommen');
    foreach (['cron', 'backup', 'offsite', 'update', 'schema', 'mail_queue', 'security', 'webhook', 'system', 'payment', 'plugin:shop', 'plugin:my-plugin_2'] as $src) {
        T::check(AlertService::validSource($src), 'Quelle ' . $src);
    }
    foreach (['', 'plugin:', 'plugin:Shop', 'plugin:' . str_repeat('a', 34), 'mail', 'Cron', 'plugin:-x'] as $src) {
        T::check(!AlertService::validSource($src), 'Quelle abgelehnt: ' . json_encode($src));
    }
    T::same(['info', 'warning', 'error', 'critical'], AlertService::SEVERITIES, 'Schweren wie AuditLogger');
    T::same([0, 1, 2, 3, -1], array_map([AlertService::class, 'severityRank'], ['info', 'warning', 'error', 'critical', 'fatal']), 'Rangfolge');
});

T::run('Ausnahmen nur als Klasse und Code', static function (): void {
    $e = new PDOException("SQLSTATE[28000]: Access denied for user 'cms'@'10.0.0.5' (using password: YES)");
    $context = Alert::exceptionContext($e, 'Backup Disk/Low!');
    T::same(['exception' => 'PDOException', 'error_code' => 'backup_disk_low_'], $context, 'Klasse und bereinigter Code, keine Meldung');
    T::same('unknown', Alert::exceptionContext($e, '')['error_code'], 'leerer Code → unknown');
    T::same(60, strlen(Alert::exceptionContext($e, str_repeat('x', 80))['error_code']), 'Code höchstens 60 Zeichen');
});

T::run('Einstellungen: Standard, Grenzen, Sicherheits-Cooldown', static function (): void {
    $defaults = new AlertSettings(null, []);
    T::same([30, 60, 240, 1440], array_map(static fn (string $s): int => $defaults->cooldownMinutes($s), ['critical', 'error', 'warning', 'info']), 'Cooldown-Standard je Schwere');
    T::same(240, $defaults->cooldownMinutes('unbekannt'), 'unbekannte Schwere wie warning');
    T::same(180, $defaults->cooldownMinutes('warning', 'security.bruteforce'), 'security.*: 180 min wie 4.2');
    T::same(['warning', 'warning', 20, true], [$defaults->minSeverity('mail'), $defaults->minSeverity('webhook'), $defaults->maxMailsPerHour(), $defaults->sendResolved()], 'Mindestschwere, Budget, Entwarnung');

    $set = new AlertSettings(null, [
        'alerts.cooldown_minutes.critical' => '1', 'alerts.cooldown_minutes.error' => '20000', 'alerts.cooldown_minutes.warning' => 'x',
        'alerts.cooldown_minutes.info' => ' 90 ', 'alerts.mail_min_severity' => 'ERROR', 'alerts.webhook_min_severity' => 'fatal',
        'alerts.max_mails_per_hour' => '0', 'alerts.send_resolved' => '0', 'security_alert_cooldown_minutes' => '5',
    ]);
    T::same([5, 10080, 240, 90], array_map(static fn (string $s): int => $set->cooldownMinutes($s), ['critical', 'error', 'warning', 'info']), 'Cooldown begrenzt auf 5 bis 10 080, ungültig → Standard');
    T::same(15, $set->cooldownMinutes('critical', 'security.firewall'), 'security.*: mindestens 15 min');
    T::same(['error', 'warning', 1, false], [$set->minSeverity('mail'), $set->minSeverity('webhook'), $set->maxMailsPerHour(), $set->sendResolved()], 'Groß-/Kleinschreibung, ungültig → warning, Budget ≥ 1, Entwarnung aus');
    T::same(500, (new AlertSettings(null, ['alerts.max_mails_per_hour' => '9999']))->maxMailsPerHour(), 'Budget höchstens 500');
    T::same(60, (new AlertSettings(null, ['alerts.cooldown_minutes.error' => '-5']))->cooldownMinutes('error'), 'negativer Wert → Standard');
});

T::run('Einbindung (Quelltext)', static function () use ($source): void {
    $bootstrap = $source('CMS/core/Bootstrap.php');
    $flush = "Hooks::addAction('cms_cron_hourly', static function (): void {\n            Services\\Alerts\\AlertService::instance()->flushSuppressed();\n        }, 60);";
    T::check(str_contains($bootstrap, $flush), 'Bootstrap: flushSuppressed() stündlich');
    T::check(strpos($bootstrap, $flush) > strpos($bootstrap, 'SecurityAlertService::getInstance()->runScheduledScan();'), 'nach dem Sicherheits-Scan registriert');
    $service = $source('CMS/core/Services/Alerts/AlertService.php');
    T::check(!str_contains($service, 'getMessage()'), 'AlertService gibt nie Ausnahmemeldungen weiter');
    T::check(str_contains($service, "Logger::instance()->withChannel('alerts')"), 'Protokoll im Kanal alerts');
});

T::run('Mail-Kanal: Empfänger, Schalter, Mindestschwere', static function (): void {
    $list = new AlertSettings(null, ['monitor_alert_email' => " A@example.org, b@example.org;c@example.org\nd@example.org e@example.org f@example.org, a@example.org kaputt"]);
    T::same(['a@example.org', 'b@example.org', 'c@example.org', 'd@example.org', 'e@example.org'], MailChannel::recipients($list), 'bis zu fünf gültige Adressen, ohne Doppelte, klein geschrieben');
    T::same([], MailChannel::recipients(new AlertSettings(null, ['monitor_alert_email' => 'kaputt, @x'])), 'keine gültige Adresse');
    T::same(['a@example.org', 'b@example.org'], MailChannel::recipients(new AlertSettings(null, ['monitor_alert_email' => 'a@example.org, A@example.org, b@example.org'])), 'Doppelte (auch in anderer Schreibweise) nur einmal');
    $mail = (new MailProbe())->channel;
    T::check($mail->wants(alertDelivery('cron.stale', 'warning'), mailSettings()), 'an, Empfänger, warning: ja');
    T::check(!$mail->wants(alertDelivery('cron.stale', 'info'), mailSettings()), 'info unter der Mindestschwere');
    T::check(!$mail->wants(alertDelivery('cron.stale', 'critical'), mailSettings(['monitor_email_notifications_enabled' => '0'])), 'Monitoring-Mails aus: nein');
    T::check(!$mail->wants(alertDelivery('cron.stale', 'critical'), mailSettings(['monitor_alert_email' => ''])), 'ohne Empfänger: nein');
    T::check(!$mail->wants(alertDelivery('security.firewall', 'warning', 'security'), mailSettings()), 'security ohne security_email_notifications_enabled: nein');
    T::check($mail->wants(alertDelivery('security.firewall', 'warning', 'security'), mailSettings(['security_email_notifications_enabled' => '1'])), 'security mit beiden Schaltern: ja');
    T::check(!$mail->wants(alertDelivery('cron.stale', 'warning'), mailSettings(['alerts.mail_min_severity' => 'error'])), 'Mindestschwere error: warning nein');
    T::check($mail->wants(alertDelivery('cron.stale', 'error'), mailSettings(['alerts.mail_min_severity' => 'error'])), 'Mindestschwere error: error ja');
});

T::run('Mail-Kanal: direkt, Warteschlange, Rückfall', static function (): void {
    $p = new MailProbe();
    T::check($p->channel->deliver(alertDelivery('backup.failed:full', 'critical'), mailSettings()), 'critical zugestellt');
    T::same(['direct:ops@example.org', 'direct:team@example.org'], $p->ways(), 'critical: direkt an jede Adresse');
    $p->calls = [];
    $p->channel->deliver(alertDelivery('backup.failed:full', 'error'), mailSettings());
    T::same(['direct:ops@example.org', 'direct:team@example.org'], $p->ways(), 'error: direkt');
    $p->calls = [];
    $p->directOk = false;
    T::check($p->channel->deliver(alertDelivery('backup.failed:full', 'error'), mailSettings()), 'Direktversand scheitert, Warteschlange nimmt an');
    T::same(['direct:ops@example.org', 'queue:ops@example.org', 'direct:team@example.org', 'queue:team@example.org'], $p->ways(), 'einmal eingestellt je Adresse');
    $p->calls = [];
    $p->directOk = true;
    $p->channel->deliver(alertDelivery('backup.stale', 'warning'), mailSettings());
    T::same(['queue:ops@example.org', 'queue:team@example.org'], $p->ways(), 'warning: Warteschlange');
    $p->calls = [];
    $p->queueOk = false;
    $p->channel->deliver(alertDelivery('backup.stale', 'warning'), mailSettings());
    T::same(['queue:ops@example.org', 'direct:ops@example.org', 'queue:team@example.org', 'direct:team@example.org'], $p->ways(), 'Einstellen scheitert: direkt');
    $p->calls = [];
    $p->queueOk = true;
    $p->queueEnabled = false;
    $p->channel->deliver(alertDelivery('backup.stale', 'warning'), mailSettings());
    T::same(['direct:ops@example.org', 'direct:team@example.org'], $p->ways(), 'Warteschlange aus: direkt');
    $p->calls = [];
    $p->queueEnabled = true;
    $p->directOk = false;
    T::check(!$p->channel->deliver(alertDelivery('mail.queue_stale', 'warning', 'mail_queue'), mailSettings()), 'mail.* aus der Warteschlange: Direktversand scheitert → nicht zugestellt');
    T::same(['direct:ops@example.org', 'direct:team@example.org'], $p->ways(), 'mail.* nie über die Warteschlange, auch nicht als Rückfall');
    $p->calls = [];
    $p->channel->deliver(alertDelivery('mail.other', 'warning', 'system'), mailSettings());
    T::same('queue', $p->calls[0][0], 'mail.* aus anderer Quelle: Warteschlange wie üblich');
    $p->calls = [];
    $p->directOk = true;
    $p->channel->deliver(alertDelivery('schema.failed', 'critical', 'schema', AlertDelivery::RESOLVED), mailSettings());
    T::same('direct', $p->calls[0][0], 'Entwarnung: direkt');
    $p->calls = [];
    $p->channel->deliver(alertDelivery('backup.stale', 'warning', 'backup', AlertDelivery::RESOLVED), mailSettings());
    T::same('direct', $p->calls[0][0], 'Entwarnung immer direkt, unabhängig von der Schwere');
    $p->calls = [];
    $p->failFor = ['team@example.org'];
    T::check($p->channel->deliver(alertDelivery('cron.stale', 'error'), mailSettings()), 'eine Adresse erreicht, die zweite nicht: zugestellt');
    $p->failFor = ['ops@example.org'];
    T::check($p->channel->deliver(alertDelivery('cron.stale', 'error'), mailSettings()), 'erste scheitert, zweite erreicht: zugestellt');
    $p->failFor = [];
    $p->calls = [];
    $p->directOk = false;
    $p->queueOk = false;
    T::check(!$p->channel->deliver(alertDelivery('cron.stale', 'error'), mailSettings()), 'alles scheitert: false');
    $p->directOk = true;
    $p->calls = [];
    $p->channel->deliver(alertDelivery('cron.stale', 'error'), mailSettings(['monitor_alert_email' => 'eins@example.org,kaputt']));
    T::same(['direct:eins@example.org'], $p->ways(), 'nur gültige Adressen');
    T::same(['X-365CMS-Alert' => 'cron.stale'], $p->calls[0][4], 'Kopfzeile mit Schlüssel');
});

T::run('Mail-Kanal: Betreff und Text', static function (): void {
    $p = new MailProbe();
    $delivery = alertDelivery('backup.failed:full', 'error', 'backup', AlertDelivery::RAISED, ['type' => 'full', 'retry' => true, 'missing' => null, 'list' => ['a', 'b'], 'size' => 12], 2);
    T::same('[365CMS][Fehler] Titel backup.failed:full – Testseite', $p->channel->subject($delivery), 'Betreff mit Schwere und Site-Name');
    T::same([
        'Titel backup.failed:full', '', 'Text des Alarms.', '', 'Schwere: Fehler', 'Quelle: backup', 'Schlüssel: backup.failed:full',
        'Aufgetreten seit: 2026-12-07 02:15:04 UTC', 'Anzahl in dieser Phase: 3', 'Seit der letzten Meldung: 2× unterdrückt', '', 'Kontext:',
        '  type: full', '  retry: ja', '  missing: –', '  list: ["a","b"]', '  size: 12', '', 'Alarmübersicht: https://cms.example.test/admin/monitor-email-alerts', '',
    ], explode("\n", $p->channel->body($delivery)), 'Text: Klartext mit Phase, Zählern, Kontext und Link');
    T::check(!str_contains($p->channel->body(alertDelivery('cron.stale', 'error')), 'unterdrückt'), 'ohne unterdrückte Wiederholungen keine Zeile');
    $resolved = alertDelivery('schema.failed', 'critical', 'schema', AlertDelivery::RESOLVED, ['x' => 1], 0, 'Datenbank-Update erfolgreich.');
    T::same('[365CMS][Entwarnung] Titel schema.failed – Testseite', $p->channel->subject($resolved), 'Betreff der Entwarnung');
    $body = $p->channel->body($resolved);
    T::check(str_starts_with($body, "Entwarnung: Titel schema.failed\n\nDatenbank-Update erfolgreich.\n\nSchwere: Kritisch\n"), 'Text der Entwarnung');
    T::check(!str_contains($body, 'Kontext:'), 'Entwarnung ohne Kontext');
    T::check(str_contains($p->channel->body(alertDelivery('schema.failed', 'critical', 'schema', AlertDelivery::RESOLVED)), "\n\nDer Zustand ist behoben.\n"), 'Entwarnung ohne Text: Standardsatz');
    T::same('[365CMS][Hinweis] Titel disk.low – Testseite', $p->channel->subject(alertDelivery('disk.low', 'info')), 'info: Hinweis');
});

T::run('Webhook-Kanal: Auswahl, Nutzlast, sofortige Zustellung', static function (): void {
    $dispatched = [];
    $deliveredNow = [];
    $batch = false;
    $subscribed = true;
    $queued = 1;
    $channel = new WebhookChannel(
        static function (string $event, array $payload) use (&$dispatched, &$queued): int {
            $dispatched[] = [$event, $payload];

            return $queued;
        },
        static function (float $budget) use (&$deliveredNow): void {
            $deliveredNow[] = $budget;
        },
        static function () use (&$batch): bool {
            return $batch;
        },
        static function () use (&$subscribed): bool {
            return $subscribed;
        },
        'https://example.org',
        '4.3.0'
    );
    $settings = new AlertSettings(null, []);
    T::check($channel->wants(alertDelivery('backup.failed:full', 'warning'), $settings), 'warning: ja');
    T::check(!$channel->wants(alertDelivery('backup.failed:full', 'info'), $settings), 'info: nein');
    T::check(!$channel->wants(alertDelivery('webhook.endpoint_disabled:3', 'critical', 'webhook'), $settings), 'Quelle webhook: nie per Webhook');
    T::check(!$channel->wants(alertDelivery('backup.failed:full', 'critical', 'backup', AlertDelivery::RESOLVED), $settings), 'Entwarnung: nein');
    T::check(!$channel->wants(alertDelivery('backup.failed:full', 'warning'), new AlertSettings(null, ['alerts.webhook_min_severity' => 'critical'])), 'Mindestschwere critical');
    $subscribed = false;
    T::check(!$channel->wants(alertDelivery('backup.failed:full', 'critical'), $settings), 'ohne abonnierten Empfänger: nein');
    $subscribed = true;

    T::check($channel->deliver(alertDelivery('backup.failed:full', 'error', 'backup', AlertDelivery::RAISED, ['type' => 'full', 'error_code' => 'disk_low'], 2), $settings), 'eingestellt');
    T::same(json_encode([['alert.raised', [
        'alert' => [
            'key' => 'backup.failed:full', 'source' => 'backup', 'severity' => 'error', 'title' => 'Titel backup.failed:full', 'message' => 'Text des Alarms.',
            'first_raised_at' => '2026-12-07T02:15:04+00:00', 'occurrences' => 3, 'suppressed_since_last' => 2, 'context' => (object) ['type' => 'full', 'error_code' => 'disk_low'],
        ],
        'site' => ['url' => 'https://example.org', 'cms_version' => '4.3.0'],
    ]]]), json_encode($dispatched), 'Nutzlast nach Spezifikation');
    T::check($dispatched[0][1]['alert']['context'] instanceof stdClass, 'Kontext als Objekt');
    T::same('{}', json_encode($channel->payload(alertDelivery('cron.stale', 'error'))['alert']['context']), 'leerer Kontext als Objekt');
    T::same([], $deliveredNow, 'error: keine sofortige Zustellung');
    $channel->deliver(alertDelivery('disk.low', 'critical', 'system'), $settings);
    T::same([], $deliveredNow, 'critical im Web: keine sofortige Zustellung');
    $batch = true;
    $channel->deliver(alertDelivery('disk.low', 'critical', 'system'), $settings);
    T::same([5.0], $deliveredNow, 'critical in Cron oder Konsole: sofort mit 5 s Budget');
    $queued = 0;
    T::check(!$channel->deliver(alertDelivery('disk.low', 'critical', 'system'), $settings), 'kein Empfänger eingestellt: false');
    T::same([5.0], $deliveredNow, 'ohne Zustellung nichts zu senden');
});

T::run('Admin-Hinweis-Kanal, Registrierung', static function (): void {
    $cleared = 0;
    $channel = new AdminNoticeChannel(static function () use (&$cleared): void {
        $cleared++;
    });
    $settings = new AlertSettings(null, []);
    T::check($channel->wants(alertDelivery('cron.stale', 'warning'), $settings) && !$channel->wants(alertDelivery('cron.stale', 'info'), $settings), 'ab warning');
    T::check(!$channel->wants(alertDelivery('cron.stale', 'critical', 'cron', AlertDelivery::RESOLVED), $settings), 'keine Entwarnung');
    T::check($channel->deliver(alertDelivery('cron.stale', 'warning'), $settings) && $cleared === 1, 'Zustellung verwirft den Hinweis-Cache');
    T::same(['admin_notice', 'webhook', 'mail'], array_map(static fn (AlertChannel $c): string => $c->name(), AlertService::defaultChannels()), 'Kanäle des Cores in fester Reihenfolge');

    $lifecycle = static fn (): array => [count(Hooks::getCallbacks('plugin_deactivated', 'action')), count(Hooks::getCallbacks('plugin_deleted', 'action'))];
    [$deactivated, $deleted] = $lifecycle();
    AlertHooks::register();
    T::same([$deactivated + 1, $deleted + 1], $lifecycle(), 'W3.7: Listener an plugin_deactivated und plugin_deleted');
    T::same(['plugin_deactivated', 'plugin_deleted'], array_keys(AlertHooks::PLUGIN_LIFECYCLE), 'genau diese Plugin-Ereignisse');
    $manager = (string) file_get_contents(ABSPATH . 'core/PluginManager.php');
    T::check(str_contains($manager, "Hooks::doAction('plugin_deactivated', \$plugin);") && str_contains($manager, "Hooks::doAction('plugin_deleted', \$plugin);"), 'PluginManager löst beide Ereignisse aus');
    T::check(str_contains($manager, 'AlertHooks::resolvePlugin($pluginSlug, Services\\FeatureHooks\\AlertHooks::PLUGIN_AUTO_DISABLED)'), 'Audit 4.3 ALERT-05: loadPlugins() entwarnt automatisch deaktivierte Plugins');
    T::same('Alarm ausgelöst', WebhookService::events()['alert.raised'] ?? null, 'Webhook-Ereignis alert.raised über cms_webhook_event');
    $checks = (new ReflectionProperty(CMS\Services\AdminNoticeService::class, 'registeredChecks'))->getValue();
    T::check(isset($checks['Alarme']), 'Hinweis-Prüfung „Alarme“ registriert');
    T::same(null, $checks['Alarme'](), 'ohne Datenbank: kein Hinweis, keine Ausnahme');
    T::check(in_array(AlertHooks::class, (new ReflectionClassConstant(CMS\Services\FeatureHooks\Registry::class, 'FEATURES'))->getValue(), true), 'AlertHooks in der Registry');
});

T::run('Quellen mit Ereignis: Auslöser (Quelltext)', static function () use ($source): void {
    $cron = $source('CMS/core/Services/CronRunnerService.php');
    T::check(str_contains($cron, "\$this->notify('cms_cron_run_finished', \$task, \$success);"), 'Cron: cms_cron_run_finished');
    T::check(str_contains($cron, "\$this->notify('cms_cron_callback_failed', \$hook, \$e::class);"), 'Cron: cms_cron_callback_failed');
    $finished = strpos($cron, "\$this->notify('cms_cron_hook_finished', \$hook, \$failed);");
    T::check($finished !== false && $finished > strpos($cron, 'Hooks::doActionIsolated($hook,'), 'Cron: cms_cron_hook_finished nach dem Hook mit Anzahl');
    $backup = $source('CMS/core/Services/BackupService.php');
    T::check(str_contains($backup, "\\CMS\\Hooks::doAction('cms_backup_created', \$backupName, \$type);"), 'Sicherung: cms_backup_created mit Typ');
    T::check(str_contains($backup, "\\CMS\\Hooks::doAction('cms_backup_failed', \$type, "), 'Sicherung: cms_backup_failed');
    $update = $source('CMS/core/Services/UpdateService.php');
    T::same(2, substr_count($update, "\$this->setCache(\$cacheKey, \$result);\n                \$this->notifyCoreChecked(\$result);") + substr_count($update, "\$this->setCache(\$cacheKey, \$result);\n        \$this->notifyCoreChecked(\$result);"), 'Update: frische Prüfung (Marketplace, GitHub) meldet cms_update_core_checked');
    T::same(1, substr_count($update, "if (\$cached !== null) {\n            return \$cached;\n        }"), 'Update: Ergebnis aus dem Cache meldet nichts');
    T::check(str_contains($update, "if (\$message !== self::INSTALL_LOCK_BUSY_MESSAGE) {\n            \$this->notify('cms_update_install_failed', \$action, (string) (\$context['type'] ?? ''));"), 'Update: failInstallResult() meldet, belegte Sperre nicht');
    T::check(str_contains($update, "\$this->notify('cms_update_install_failed', 'updates.install.integrity_mismatch', \$type);"), 'Update: Prüfsummenfehler meldet');
    T::check(str_contains($update, "\$this->notify('cms_update_installed', \$type, \$name, \$version);"), 'Update: cms_update_installed');
    $runner = $source('CMS/core/DatabaseUpdateRunner.php');
    T::check(str_contains($runner, "Hooks::doAction('cms_schema_updated', (string) (\$before['installed_schema_version'] ?? ''), SchemaManager::SCHEMA_VERSION);"), 'Schema: cms_schema_updated');
    T::check(str_contains($runner, "Hooks::doAction('cms_schema_update_failed', \$e::class);"), 'Schema: cms_schema_update_failed');
    T::check(str_contains($source('CMS/core/Services/FeatureHooks/AlertHooks.php'), 'EventSources::register();'), 'AlertHooks registriert die Quellen');
    $security = $source('CMS/core/Services/SecurityAlertService.php');
    T::check(str_contains($security, '$this->reportSnapshot($snapshot, $config, AlertService::instance());'), 'Sicherheits-Scan meldet an den AlertService');
    foreach (['MailService', 'MailQueueService', 'dispatchAlertMail', 'isSuppressedByCooldown', 'getMessage()'] as $gone) {
        T::check(!str_contains($security, $gone), 'Sicherheits-Scan ohne ' . $gone);
    }
    T::check(!str_contains($security, 'filter_var($recipient, FILTER_VALIDATE_EMAIL)'), 'Audit 4.3 ALERT-04: Empfängerliste nicht als eine Adresse geprüft');
});

T::run('Quellen mit Ereignis: Registrierung', static function (): void {
    $before = [];
    $hooks = ['cms_cron_run_finished', 'cms_cron_callback_failed', 'cms_cron_hook_finished', 'cms_backup_failed', 'cms_backup_created', 'cms_backup_offsite_failed', 'cms_backup_offsite_uploaded', 'cms_update_core_checked', 'cms_update_install_failed', 'cms_update_installed', 'cms_schema_update_failed', 'cms_schema_updated', 'cms_webhook_endpoint_disabled', 'cms_webhook_endpoint_enabled', 'cms_webhook_endpoint_deleted'];
    $count = static fn (string $hook): int => count(Hooks::getCallbacks($hook, 'action'));
    foreach ($hooks as $hook) {
        $before[$hook] = $count($hook);
    }
    $sources = new EventSources(static fn (): AlertService => throw new RuntimeException('nicht aufgerufen'));
    EventSources::register($sources);
    foreach ($hooks as $hook) {
        T::same($before[$hook] + 1, $count($hook), 'ein Listener an ' . $hook);
    }
    // Ohne erreichbaren Dienst: kein Wurf, keine Wirkung.
    $sources->cronRunFinished('daily', false);
    $sources->schemaUpdated('27', '28');
    T::check(true, 'Dienst wirft: Listener werfen nicht');
});

T::run('Prüfer: Einstellungen, Zeitplan-Intervall, Befehl alerts:check', static function (): void {
    $settings = new AlertSettings(null, []);
    T::same([26, 30, null], [$settings->backupMaxAgeHours(), $settings->mailQueueMaxAgeMinutes(), $settings->quietUntil()], 'Standard: 26 h, 30 min, ohne Marker keine Schonfrist');
    $settings = new AlertSettings(null, ['alerts.backup_max_age_hours' => '0', 'alerts.mail_queue_max_age_minutes' => '99999', AlertSchema::MARKER => '2026-12-07 10:00:00']);
    T::same([1, 1440, gmmktime(10, 0, 0, 12, 8, 2026)], [$settings->backupMaxAgeHours(), $settings->mailQueueMaxAgeMinutes(), $settings->quietUntil()], 'Grenzen; Schonfrist bis Marker + 24 h (UTC)');
    T::same(null, (new AlertSettings(null, [AlertSchema::MARKER => '2026-12-07 10:00:00x']))->quietUntil(), 'ungültiger Marker: keine Schonfrist');
    $settings = new AlertSettings(null, ['alerts.backup_max_age_hours' => '99999', 'alerts.mail_queue_max_age_minutes' => '1']);
    T::same([720, 5], [$settings->backupMaxAgeHours(), $settings->mailQueueMaxAgeMinutes()], 'Grenzen: höchstens 720 h, mindestens 5 min');
    T::same([7200, 3600], [CronStaleCheck::MIN_THRESHOLD_SECONDS, CronStaleCheck::DEFAULT_INTERVAL_SECONDS], 'Grenze mindestens 2 h, Intervall ohne Zeitplan 1 h');
    T::same(['cron.stale', 'backup.stale', 'mail.queue_stale', 'mail.queue_poisoned', 'schema.pending'], AlertService::QUIET_KEYS, 'Schonfrist für die Prüfer außer disk.low');
    // Audit 4.3 OPS-07 (4.3.3): Schwelle ops.lock_overdue in Prozent, 0 = aus, sonst 100 bis 1000.
    T::same([200, 0, 100, 1000, 200, 150], array_map(static fn (string $v): int => (new AlertSettings(null, ['alerts.lock_overdue_percent' => $v]))->lockOverduePercent(), ['', '0', '50', '99999', 'abc', ' 150 ']), 'alerts.lock_overdue_percent: Standard 200, 0 = aus, Grenzen 100 bis 1000');
    T::same(200, (new AlertSettings(null, []))->lockOverduePercent(), 'ohne Einstellung: 200 %');
    T::same('ops.lock_overdue:backup', LockOverdueCheck::key('backup'), 'Schlüssel ops.lock_overdue:<name>');
    $long = str_repeat('a', 54) . '-xyz-1';
    $longKey = LockOverdueCheck::key(str_repeat('a', 57) . '-xyzab');
    T::check(AlertService::validKey($longKey) && strlen(substr($longKey, strlen('ops.lock_overdue:'))) === 60, 'Name mit 63 Zeichen: gültiger Schlüssel, Suffix 60 Zeichen', $longKey);
    T::same($longKey, LockOverdueCheck::key(str_repeat('a', 57) . '-xyzab'), 'gekürzter Schlüssel ist stabil');
    T::check(LockOverdueCheck::key(str_repeat('b', 51) . '-1234567890a') !== LockOverdueCheck::key(str_repeat('b', 51) . '-1234567890b'), 'gleicher Anfang, anderer Name: anderer Schlüssel');
    T::same('ops.lock_overdue:' . $long, LockOverdueCheck::key($long), 'bis 60 Zeichen ungekürzt');

    if (!class_exists(\Poliander\Cron\CronExpression::class)) {
        require_once ABSPATH . 'assets/cron/CronExpression.php';
    }
    $now = gmmktime(10, 17, 0, 12, 7, 2026);
    $interval = static fn (string $expression): int => CronStaleCheck::scheduleInterval($expression, CMS\Services\CronExpressionAdapter::getInstance(), $now);
    T::same([3600, 21600, 86400, 300, 3600, 3600], [$interval('0 * * * *'), $interval('0 */6 * * *'), $interval('0 3 * * *'), $interval('*/5 * * * *'), $interval('kaputt'), $interval('')], 'Intervall aus dem Zeitplan (stündlich, 6 h, täglich, 5 min, ungültig, leer)');
    T::same(86400, $interval('0 3 * * 1'), 'wöchentlich: höchstens 24 h');

    $command = static function (?array $results): array {
        $cmd = new CMS\Cli\Commands\AlertsCheckCommand(static fn (): ?array => $results);
        $out = fopen('php://memory', 'w+');
        $result = $cmd->execute(CMS\Cli\Input::parse(['alerts:check'], static fn (): array => []), new CMS\Cli\Output(CMS\Cli\Output::QUIET, $out, $out));

        return [$result->exitCode(), $result->code, $result->message, $result->data];
    };
    T::same(true, (new CMS\Cli\Commands\AlertsCheckCommand())->writes(), 'alerts:check schreibt (Audit)');
    T::check(array_key_exists('alerts:check', CMS\Cli\Application::coreCommands()), 'alerts:check ist ein Core-Befehl');
    T::same([3, 'schema_pending'], array_slice($command(null), 0, 2), 'ohne alert_state: Exit 3, schema_pending');
    T::same([0, '', 'Keine Auffälligkeiten.'], array_slice($command(['cron.stale' => 'resolved', 'disk.low' => 'skipped']), 0, 3), 'nichts gemeldet: Exit 0');
    [$exit, $code, $message, $data] = $command(['cron.stale' => 'raised', 'disk.low' => 'raised', 'schema.pending' => 'waiting']);
    T::same([0, 'Gemeldet: cron.stale, disk.low.', ['cron.stale', 'disk.low']], [$exit, $message, $data['raised']], 'gemeldete Schlüssel in Meldung und Daten');
    [$exit, $code, $message] = $command(['cron.stale' => 'resolved', 'mail_queue' => 'failed']);
    T::same([1, 'check_failed', 'Prüfer gescheitert: mail_queue (Log-Kanal alerts).'], [$exit, $code, $message], 'gescheiterter Prüfer: Exit 1');
});

T::run('Prüfer: Einbindung (Quelltext)', static function () use ($source): void {
    $bootstrap = $source('CMS/core/Bootstrap.php');
    $checks = "Hooks::addAction('cms_cron_hourly', static function (): void {\n            Services\\Alerts\\Sources\\AlertChecks::create()->run();\n        }, 55);";
    T::check(str_contains($bootstrap, $checks), 'Bootstrap: Prüfer stündlich, Priorität 55');
    $hooks = $source('CMS/core/Services/FeatureHooks/AlertHooks.php');
    $cronCheck = strpos($hooks, 'self::CRON_STALE_CHECK_NAME,');
    T::check($cronCheck !== false && $cronCheck < strpos($hooks, 'AdminNoticeChannel::CHECK_NAME,'), 'Admin-Aufrufe prüfen cron.stale vor dem Hinweis „Alarme“');
    T::check(str_contains($hooks, 'CronStaleCheck::create()->run($alerts);'), 'mit dem echten Prüfer');
    $defaults = $source('CMS/core/Services/Alerts/Sources/AlertChecks.php');
    foreach (['CronStaleCheck::create()', 'BackupStaleCheck::create($settings)', 'MailQueueCheck::create($db, $settings)', 'DiskSpaceCheck::create()', 'SchemaPendingCheck::create($db)', 'LockOverdueCheck::create($settings)'] as $check) {
        T::check(str_contains($defaults, $check), 'Standard-Prüfer: ' . $check);
    }
});


T::run('Alarm-Seite: Einstellungen aus dem Formular', static function (): void {
    T::same([
        'alerts.backup_max_age_hours' => '26',
        'alerts.cooldown_minutes.critical' => '30',
        'alerts.cooldown_minutes.error' => '60',
        'alerts.cooldown_minutes.info' => '1440',
        'alerts.cooldown_minutes.warning' => '240',
        'alerts.lock_overdue_percent' => '200',
        'alerts.mail_min_severity' => 'warning',
        'alerts.mail_queue_max_age_minutes' => '30',
        'alerts.max_mails_per_hour' => '20',
        'alerts.send_resolved' => '0',
        'alerts.webhook_min_severity' => 'warning',
    ], AlertSettings::sanitize([]), 'leeres Formular: Standardwerte, Entwarnung aus (Checkbox fehlt)');
    $values = AlertSettings::sanitize([
        'alerts_mail_min_severity' => 'error', 'alerts_webhook_min_severity' => 'loud',
        'alerts_cooldown_minutes_critical' => '1', 'alerts_cooldown_minutes_error' => '99999', 'alerts_cooldown_minutes_warning' => '-5', 'alerts_cooldown_minutes_info' => ['x'],
        'alerts_max_mails_per_hour' => '501', 'alerts_backup_max_age_hours' => '48', 'alerts_mail_queue_max_age_minutes' => '4', 'alerts_send_resolved' => '1',
        'alerts.mail_budget' => '99', 'monitor_alert_email' => 'x@example.org',
    ]);
    T::same(['error', 'warning', '5', '10080', '240', '1440', '500', '48', '5', '1'], [
        $values['alerts.mail_min_severity'], $values['alerts.webhook_min_severity'], $values['alerts.cooldown_minutes.critical'], $values['alerts.cooldown_minutes.error'],
        $values['alerts.cooldown_minutes.warning'], $values['alerts.cooldown_minutes.info'], $values['alerts.max_mails_per_hour'], $values['alerts.backup_max_age_hours'],
        $values['alerts.mail_queue_max_age_minutes'], $values['alerts.send_resolved'],
    ], 'Grenzen, unbekannte Schwere → warning, kein Array, keine fremden Optionen');
    T::same(11, count($values), 'nur die elf Optionen der Seite');
    T::same(['0', '100', '1000', '200'], array_map(static fn (string $v): string => AlertSettings::sanitize(['alerts_lock_overdue_percent' => $v])['alerts.lock_overdue_percent'], ['0', '50', '5000', 'x']), 'Audit 4.3 OPS-07: Sperre überfällig ab 0 (aus) oder 100 bis 1000 %');
    $settings = new AlertSettings(null, ['alerts.mail_min_severity' => 'critical', 'alerts.cooldown_minutes.error' => '90', 'alerts.send_resolved' => '0']);
    T::same(['critical', '90', '0'], [$settings->formValues()['alerts.mail_min_severity'], $settings->formValues()['alerts.cooldown_minutes.error'], $settings->formValues()['alerts.send_resolved']], 'Formular zeigt die wirksamen Werte');
    T::same(false, $settings->save(['alerts.max_mails_per_hour' => '5']), 'ohne Datenbank: nicht gespeichert');
    T::same(['', 'a@example.org', 'a@example.org, b@example.org, c@example.org, d@example.org, e@example.org'], [
        AlertSettings::normalizeRecipients('  '), AlertSettings::normalizeRecipients(' a@example.org '), AlertSettings::normalizeRecipients('a@example.org;b@example.org c@example.org,,d@example.org, e@example.org'),
    ], 'Empfänger: leer, eine, fünf mit Komma, Semikolon und Leerzeichen');
    T::same([null, null], [AlertSettings::normalizeRecipients('a@example.org, b@example.org, c@example.org, d@example.org, e@example.org, f@example.org'), AlertSettings::normalizeRecipients('a@example.org, kaputt')], 'sechs Adressen oder eine ungültige: abgelehnt');
});

T::run('Alarm-Seite: Ansicht (gerendert)', static function (): void {
    $render = static function (array $alerts): string {
        if (!defined('CMS_ADMIN_SYSTEM_VIEW')) {
            define('CMS_ADMIN_SYSTEM_VIEW', true);
        }
        $data = ['alerts' => $alerts, 'email_alerts' => ['monitor_alert_email' => 'a@example.org, b@example.org'], 'security_alerts' => []];
        $alert = null;
        $csrfToken = 'tok"en';
        $activePage = 'monitor-email-alerts';
        ob_start();
        try {
            require ABSPATH . 'admin/views/system/email-alerts.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    };
    $row = ['alert_key' => 'cron.failed:daily', 'source' => 'cron', 'severity' => 'error', 'title' => '<script>x</script>', 'message' => 'Text & "Zitat"',
        'first_raised_at' => '2026-12-07 10:00:00', 'last_raised_at' => '2026-12-07 11:00:00', 'occurrences' => 3, 'suppressed_count' => 2,
        'resolved_at' => null, 'acknowledged_at' => null];
    $resolved = ['alert_key' => 'disk.low', 'severity' => 'critical', 'title' => 'Speicher', 'resolved_at' => '2026-12-07 12:00:00', 'acknowledged_at' => '2026-12-07 12:05:00'] + $row;
    $base = ['available' => true, 'can_manage' => true, 'alerts' => [$row, $resolved], 'settings' => (new AlertSettings(null, []))->formValues(),
        'quiet_until' => '2026-12-08 09:00 UTC', 'recipients' => 2, 'severity_labels' => AlertAdmin::SEVERITY_LABELS];
    $html = $render($base);
    T::check(!str_contains($html, '<script>x</script>') && str_contains($html, '&lt;script&gt;x&lt;/script&gt;') && str_contains($html, 'Text &amp; &quot;Zitat&quot;'), 'Titel und Text maskiert');
    T::same(1, substr_count($html, 'value="acknowledge_alert"'), 'Bestätigen nur für den unbestätigten Alarm');
    T::same(1, substr_count($html, 'value="resolve_alert"'), 'Audit 4.3 ALERT-05: Entwarnen nur für den offenen Alarm');
    T::check(str_contains($html, 'name="alert_key" value="cron.failed:daily"') && str_contains($html, 'value="tok&quot;en"'), 'Schlüssel und CSRF-Token im Formular (maskiert)');
    T::check(str_contains($html, '2 unterdrückt') && str_contains($html, 'entwarnt 2026-12-07 12:00:00') && str_contains($html, 'bestätigt 2026-12-07 12:05:00'), 'Anzahl, Entwarnung, Bestätigung');
    T::check(str_contains($html, 'Schonfrist nach dem Upgrade bis 2026-12-08 09:00 UTC'), 'Schonfrist angezeigt');
    T::check(str_contains($html, 'name="alerts_cooldown_minutes_error" value="60"') && str_contains($html, '<option value="warning" selected>'), 'Einstellungen mit wirksamen Werten');
    T::check(str_contains($html, 'name="test_email_recipient" value="a@example.org"'), 'Testmail an die erste Adresse');
    T::same(0, substr_count($html, '<fieldset disabled') + substr_count($html, ' disabled>'), 'mit Recht: nichts gesperrt');
    $html = $render(['can_manage' => false] + $base);
    T::same([0, 0], [substr_count($html, 'value="acknowledge_alert"'), substr_count($html, 'value="resolve_alert"')], 'ohne Recht: kein Bestätigen, kein Entwarnen');
    T::same(3, substr_count($html, ' disabled>'), 'ohne Recht: Einstellungen, Testalarm und E-Mail-Konfiguration gesperrt (Audit 4.3 ALERT-07)');
    T::check(preg_match('/value="save_monitoring_alerts">\s*<fieldset disabled>/', $html) === 1, 'ohne Recht: Empfänger und Schwellen gesperrt (Audit 4.3 ALERT-07)');
    T::same(2, substr_count($html, 'Ändern erfordert das Recht <code>manage_alerts</code>'), 'Hinweis auf das Recht auch bei Empfänger und Schwellen');
    T::check(str_contains($html, 'Ändern erfordert das Recht <code>manage_alerts</code>'), 'Hinweis auf das Recht');
    $html = $render(['available' => false, 'alerts' => []] + $base);
    T::check(str_contains($html, 'nach dem Datenbank-Update auf Schema v28 verfügbar') && !str_contains($html, '<table'), 'vor v28: Hinweis statt Tabelle');
    T::same(1, substr_count($html, ' disabled>'), 'vor v28: nur der Testalarm gesperrt');
    $html = $render(['alerts' => [], 'quiet_until' => null] + $base);
    T::check(str_contains($html, 'Keine offenen oder unbestätigten Alarme.') && !str_contains($html, 'Schonfrist nach'), 'leer, ohne Schonfrist');
    T::check(str_contains($html, 'Kein aktives Plugin meldet Alarmtypen an') && !str_contains($html, 'save_plugin_alert_types'), 'ohne Plugin-Typen: Hinweis statt Formular');

    $pluginTypes = ['shop' => [
        ['key' => 'plugin:shop:sync', 'label' => 'Abgleich <i>', 'description' => 'Text & mehr', 'default_severity' => 'warning', 'enabled' => true, 'severity' => 'error',
            'thresholds' => ['max_age' => ['label' => 'Höchstalter', 'unit' => 'min', 'default' => 60, 'min' => 5, 'max' => 1440, 'value' => 90]]],
        ['key' => 'plugin:shop:api', 'label' => 'API', 'description' => '', 'default_severity' => 'error', 'enabled' => false, 'severity' => 'error', 'thresholds' => []],
    ]];
    $html = $render(['plugin_types' => $pluginTypes] + $base);
    T::same(1, substr_count($html, 'value="save_plugin_alert_types"'), 'ein Formular für die Plugin-Typen');
    T::check(str_contains($html, 'Plugin <code>shop</code>') && str_contains($html, 'Abgleich &lt;i&gt;') && str_contains($html, '<code>plugin:shop:sync</code> · Text &amp; mehr'), 'Plugin, Bezeichnung und Beschreibung maskiert');
    T::check(str_contains($html, 'name="plugin_alert[plugin:shop:sync][enabled]" value="1" checked') && str_contains($html, 'name="plugin_alert[plugin:shop:api][enabled]" value="1" aria-label'), 'Ein/Aus nach Einstellung');
    T::check(str_contains($html, '<option value="error" selected>Fehler</option>') && str_contains($html, '<option value="warning">Warnung (Standard)</option>') && str_contains($html, '<option value="error" selected>Fehler (Standard)</option>'), 'Schwere gewählt, Standard markiert');
    T::check(str_contains($html, 'type="number" min="5" max="1440" name="plugin_alert[plugin:shop:sync][threshold][max_age]" value="90"') && str_contains($html, 'Höchstalter (min), 5 bis 1440'), 'Schwelle mit Grenzen und Wert');
    T::check(str_contains($html, 'id="fld-pa-plugin-shop-sync-max_age"') && str_contains($html, 'for="fld-pa-plugin-shop-sync-max_age"'), 'Feld-ID ohne Doppelpunkt, Label verknüpft');
    T::same(1, substr_count($html, '<span class="text-secondary">–</span>'), 'Typ ohne Schwellen: Strich');
    T::same(0, substr_count($html, ' disabled>'), 'mit Recht: Plugin-Formular offen');
    T::same(4, substr_count($render(['plugin_types' => $pluginTypes, 'can_manage' => false] + $base), ' disabled>'), 'ohne Recht: auch das Plugin-Formular gesperrt');
});

T::run('Alarm-Seite: Einbindung (Quelltext)', static function () use ($source): void {
    $page = $source('CMS/admin/system-monitor-page.php');
    T::check(str_contains($page, "'email-alerts' => ['save_monitoring_alerts', 'send_monitoring_test_email', 'save_alert_settings', 'acknowledge_alert', 'resolve_alert', 'send_test_alert', 'save_plugin_alert_types'],"), 'Aktionen der Seite');
    T::check(str_contains($page, "'save_alert_settings' => 'manage_alerts',") && str_contains($page, "'acknowledge_alert' => 'manage_alerts',") && str_contains($page, "'resolve_alert' => 'manage_alerts',") && str_contains($page, "'send_test_alert' => 'manage_alerts',") && str_contains($page, "'save_plugin_alert_types' => 'manage_alerts',"), 'Aktionen verlangen manage_alerts');
    T::check(str_contains($page, "'save_monitoring_alerts' => 'manage_alerts',"), 'Audit 4.3 ALERT-07: Empfänger und Schwellen verlangen manage_alerts');
    T::check(!str_contains($page, "'send_monitoring_test_email' => "), 'Test-E-Mail ohne zusätzliches Recht');
    T::check(str_contains($page, "'page_title' => 'Monitoring · Alarme',"), 'Seitentitel');
    T::check(str_contains($page, "&& (\$capability === null || \\CMS\\Auth::instance()->hasCapability(\$capability));"), 'Recht der Aktion wird geprüft');
    $module = $source('CMS/admin/modules/system/SystemInfoModule.php');
    T::check(str_contains($module, "\$recipients = AlertSettings::normalizeRecipients(\$settings['monitor_alert_email']);"), 'Empfänger beim Speichern geprüft');
    foreach (["'save_alert_settings' => AlertAdmin::create()->saveSettings(\$post),", "'acknowledge_alert' => AlertAdmin::create()->acknowledge(\$post),", "'resolve_alert' => AlertAdmin::create()->resolve(\$post),", "'send_test_alert' => AlertAdmin::create()->sendTest(\$post),", "'save_plugin_alert_types' => AlertAdmin::create()->savePluginTypes(\$post),", "'alerts' => AlertAdmin::create()->overview(),"] as $needle) {
        T::check(str_contains($module, $needle), 'Modul: ' . $needle);
    }
    $view = $source('CMS/admin/views/system/email-alerts.php');
    T::same(7, substr_count($view, 'name="csrf_token"'), 'jedes Formular mit CSRF-Token (sieben Formulare, seit 4.3.3 mit Entwarnen)');
    T::check(str_contains($view, 'data-confirm-text="Entwarnen"') && !str_contains($view, 'onsubmit'), 'Audit 4.3 ALERT-05: Entwarnen mit Rückfrage über data-confirm (CSP)');
    T::check(!str_contains($view, 'method="get"'), 'keine Aktion per GET');
    T::check(str_contains($source('CMS/admin/views/system/subnav.php'), "['slug' => 'monitor-email-alerts', 'label' => 'Alarme', 'url' => '/admin/monitor-email-alerts']"), 'Unternavigation „Alarme“');
});

T::run('Plugin-Alarmtypen: Anmeldung und Prüfung', static function (): void {
    $types = static fn (array $entries): AlertTypes => new AlertTypes(static fn (): array => $entries);
    $valid = $types([shopAlertType(), 'plugin:blog:spam' => ['label' => 'Spam-Welle', 'description' => '<b>Viele</b>   Spam-Kommentare'], shopAlertType(['key' => 'plugin:shop:api', 'label' => 'API-Fehler', 'severity' => 'error', 'thresholds' => []])]);
    T::same(['plugin:blog:spam', 'plugin:shop:api', 'plugin:shop:sync'], array_keys($valid->all()), 'nach Slug und Bezeichnung sortiert; Schlüssel auch aus dem Index');
    T::same(['key' => 'plugin:blog:spam', 'slug' => 'blog', 'type' => 'spam', 'label' => 'Spam-Welle', 'description' => 'Viele Spam-Kommentare', 'severity' => 'warning', 'thresholds' => []], $valid->get('plugin:blog:spam'), 'Standard-Schwere warning, Beschreibung ohne HTML');
    T::same(['label' => 'Höchstalter', 'unit' => 'min', 'default' => 60, 'min' => 5, 'max' => 1440], $valid->get('plugin:shop:sync:eu')['thresholds']['max_age'] ?? null, 'get() mit Zusatz hinter dem Typ');
    T::same([null, null, []], [$valid->get('plugin:shop:none'), $valid->get('cron.stale'), $valid->rejected()], 'unbekannt und Core: null; nichts verworfen');

    $cases = [
        'bad1' => [['key' => 'plugin:Shop:x', 'label' => 'X'], 'invalid_key'],
        'bad2' => [['key' => 'cron.stale', 'label' => 'X'], 'invalid_key'],
        'bad3' => [['key' => 'plugin:shop:a', 'label' => '  '], 'missing_label'],
        'bad4' => [['key' => 'plugin:shop:b', 'label' => str_repeat('L', 81)], 'missing_label'],
        'bad5' => [['key' => 'plugin:shop:c', 'label' => 'X', 'severity' => 'fatal'], 'invalid_severity'],
        'bad6' => [['key' => 'plugin:shop:d', 'label' => 'X', 'thresholds' => array_fill_keys(['a', 'b', 'c', 'd', 'e', 'f'], ['label' => 'S', 'default' => 1])], 'invalid_thresholds'],
        'bad7' => [['key' => 'plugin:shop:e', 'label' => 'X', 'thresholds' => ['Max' => ['label' => 'S', 'default' => 1]]], 'invalid_threshold'],
        'bad8' => [['key' => 'plugin:shop:f', 'label' => 'X', 'thresholds' => ['max' => ['label' => 'S', 'default' => 1, 'min' => 2]]], 'invalid_threshold'],
        'bad9' => [['key' => 'plugin:shop:g', 'label' => 'X', 'thresholds' => ['max' => ['label' => 'S', 'default' => 9, 'max' => 8]]], 'invalid_threshold'],
        'bad10' => [['key' => 'plugin:shop:h', 'label' => 'X', 'thresholds' => ['max' => ['label' => 'S', 'default' => '5']]], 'invalid_threshold'],
        'bad11' => [['key' => 'plugin:shop:i', 'label' => 'X', 'thresholds' => ['max' => ['label' => 'S', 'default' => 0, 'min' => -1]]], 'invalid_threshold'],
        'bad12' => [['key' => 'plugin:shop:j', 'label' => 'X', 'thresholds' => ['max' => ['label' => 'S', 'default' => 1, 'max' => 10000001]]], 'invalid_threshold'],
        'bad13' => [['key' => 'plugin:shop:k', 'label' => 'X', 'thresholds' => ['max' => ['default' => 1]]], 'invalid_threshold'],
        'bad14' => [['key' => 'plugin:shop:l', 'label' => 'X', 'thresholds' => 'max'], 'invalid_thresholds'],
        'bad15' => [['key' => 'plugin:shop:m', 'label' => 'X', 'thresholds' => ['max' => 5]], 'invalid_threshold'],
        'bad16' => [['key' => 'plugin:shop:n', 'label' => 'X', 'thresholds' => ['max' => ['label' => 'S', 'default' => 1, 'min' => '0']]], 'invalid_threshold'],
        'bad17' => [['key' => 'plugin:shop:o', 'label' => 'X', 'thresholds' => ['max' => ['label' => 'S', 'default' => 1, 'max' => 9.5]]], 'invalid_threshold'],
    ];
    $rejected = $types(array_merge(array_map(static fn (array $case): array => $case[0], array_values($cases)), ['kaputt', shopAlertType(), shopAlertType(['label' => 'Doppelt'])]))->rejected();
    $expected = [];
    foreach (array_values($cases) as $case) {
        $expected[$case[0]['key']] = $case[1];
    }
    T::same($expected + ['17' => 'not_an_array', 'plugin:shop:sync' => 'duplicate'], $rejected, 'jeder ungültige Eintrag mit Grund');
    $logged = [];
    $logging = new AlertTypes(static fn (): array => ['kaputt', shopAlertType()], static function (array $rejected) use (&$logged): void {
        $logged[] = $rejected;
    });
    $logging->all();
    $logging->all();
    $logging->rejected();
    T::same([['0' => 'not_an_array']], $logged, 'verworfene Einträge einmal je Anfrage protokolliert');
    $quiet = [];
    $clean = new AlertTypes(static fn (): array => [shopAlertType()], static function (array $rejected) use (&$quiet): void {
        $quiet[] = $rejected;
    });
    $clean->all();
    T::same([], $quiet, 'ohne Verworfene kein Log-Eintrag');
    $edge = $types([shopAlertType(['thresholds' => ['a' => ['label' => 'S', 'default' => 0, 'min' => 0, 'max' => 0], 'b' => ['label' => 'S', 'default' => 10000000, 'min' => 10000000], 'c' => ['label' => 'S', 'default' => 3], 'd' => ['label' => 'S', 'default' => 3], 'e' => ['label' => 'S', 'default' => 3]]]), ['key' => 'plugin:shop:z', 'label' => str_repeat('L', 80)]]);
    T::same([[], 2, 10000000, ['label' => 'S', 'unit' => '', 'default' => 3, 'min' => 0, 'max' => 10000000]], [$edge->rejected(), count($edge->all()), $edge->get('plugin:shop:sync')['thresholds']['b']['max'], $edge->get('plugin:shop:sync')['thresholds']['c']], 'Grenzen: fünf Schwellen, 0 und 10 000 000, 80 Zeichen; Standard-Grenzen');

    $many = [];
    for ($i = 0; $i <= AlertTypes::MAX_TYPES; $i++) {
        $many[] = ['key' => 'plugin:p' . $i . ':t', 'label' => 'T' . $i];
    }
    $limited = $types($many);
    T::same([100, ['100' => 'too_many']], [count($limited->all()), $limited->rejected()], 'höchstens 100 Typen');
    $throwing = new AlertTypes(static function (): array {
        throw new RuntimeException('kaputt');
    });
    T::same([[], ['filter' => 'filter_failed']], [$throwing->all(), $throwing->rejected()], 'Filter wirft: keine Typen');
    $scalar = new AlertTypes(static fn (): string => 'x');
    T::same([[], ['filter' => 'not_an_array']], [$scalar->all(), $scalar->rejected()], 'Filter liefert kein Array');

    $filter = static function (mixed $types): array {
        $types = is_array($types) ? $types : [];
        $types[] = shopAlertType();

        return $types;
    };
    Hooks::addFilter(AlertTypes::FILTER, $filter);
    try {
        T::same(['plugin:shop:sync'], array_keys((new AlertTypes())->all()), 'Standard: Filter cms_alert_types');
    } finally {
        Hooks::removeFilter(AlertTypes::FILTER, $filter);
    }
    T::same([], (new AlertTypes())->all(), 'ohne Plugin: keine Typen');

    foreach (['plugin:shop:sync' => 'plugin:shop:sync', 'plugin:shop:sync:eu.1' => 'plugin:shop:sync', 'plugin:my-shop_2:a1' => 'plugin:my-shop_2:a1', 'plugin:shop' => null, 'plugin:Shop:sync' => null, 'cron.stale' => null, 'xplugin:shop:sync' => null, 'plugin:shop:1x' => null] as $key => $base) {
        T::same($base, AlertTypes::baseKey($key), 'baseKey ' . $key);
    }
    T::same('alerts.plugin.my-shop.sync.', AlertTypes::optionPrefix('plugin:my-shop:sync'), 'Präfix der Einstellungen');

    $posted = ['plugin_alert' => [
        'plugin:shop:sync' => ['enabled' => '1', 'severity' => 'critical', 'threshold' => ['max_age' => '2']],
        'plugin:shop:api' => ['severity' => 'loud'],
        'plugin:other:x' => ['enabled' => '1'],
    ]];
    T::same([
        'alerts.plugin.blog.spam.enabled' => '0', 'alerts.plugin.blog.spam.severity' => 'warning',
        'alerts.plugin.shop.api.enabled' => '0', 'alerts.plugin.shop.api.severity' => 'error',
        'alerts.plugin.shop.sync.enabled' => '1', 'alerts.plugin.shop.sync.severity' => 'critical', 'alerts.plugin.shop.sync.threshold.max_age' => '5',
    ], $valid->sanitize($posted), 'Formular: nur angemeldete Typen, Schwere sonst Standard, Schwelle auf die Untergrenze');
    foreach (['99999' => '1440', '1440' => '1440', ' 30 ' => '30', 'abc' => '60', '-5' => '60', '123456789' => '60', '' => '60'] as $input => $stored) {
        T::same($stored, $valid->sanitize(['plugin_alert' => ['plugin:shop:sync' => ['threshold' => ['max_age' => (string) $input]]]])['alerts.plugin.shop.sync.threshold.max_age'], 'Schwelle ' . json_encode((string) $input));
    }
    T::same('60', $valid->sanitize(['plugin_alert' => ['plugin:shop:sync' => ['threshold' => ['max_age' => ['5']]]]])['alerts.plugin.shop.sync.threshold.max_age'], 'Schwelle als Array: Standard');
    T::same('0', $valid->sanitize(['plugin_alert' => 'x'])['alerts.plugin.shop.sync.enabled'], 'kaputtes Formular: aus');
    T::same([], $types([])->sanitize($posted), 'ohne Typen: nichts zu speichern');

    $settings = new AlertSettings(null, ['alerts.plugin.shop.sync.enabled' => '0', 'alerts.plugin.shop.sync.severity' => ' Critical ', 'alerts.plugin.shop.sync.threshold.max_age' => '3', 'alerts.plugin.shop.api.severity' => 'loud', 'alerts.plugin.shop.api.threshold.n' => '2000', 'alerts.plugin.shop.x.threshold.n' => 'zehn']);
    T::same([false, true], [$settings->pluginEnabled('plugin:shop:sync'), $settings->pluginEnabled('plugin:shop:api')], 'Ein/Aus, Standard an');
    T::same(['critical', 'error'], [$settings->pluginSeverity('plugin:shop:sync', 'warning'), $settings->pluginSeverity('plugin:shop:api', 'error')], 'Schwere eingestellt oder Standard');
    T::same([5, 1440, 60, 60], [$settings->pluginThreshold('plugin:shop:sync', 'max_age', 60, 5, 1440), $settings->pluginThreshold('plugin:shop:api', 'n', 60, 5, 1440), $settings->pluginThreshold('plugin:shop:x', 'n', 60, 5, 1440), $settings->pluginThreshold('plugin:shop:none', 'n', 60, 5, 1440)], 'Schwelle in Grenzen, sonst Standard');
});

// ── Mit Datenbank ─────────────────────────────────────────────────────────────────────────────────

if (!MariaDbTestDatabase::configured()) {
    T::info(MariaDbTestDatabase::skipNotice());
    T::finish();
}

T::run('erster raise(): Zustellung, Zeile, Audit, Hook', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $hooked = [];
    $hook = static function (Alert $alert, AlertOutcome $outcome) use (&$hooked): void {
        $hooked[] = [$alert->key, $outcome];
    };
    Hooks::addAction('cms_alert_raised', $hook);
    try {
        T::same(AlertOutcome::Delivered, $f->raise('cron.failed:daily', 'error', 'cron', ['task' => 'daily', 'error_code' => 'callback_failed']), 'Delivered');
    } finally {
        Hooks::removeAction('cms_alert_raised', $hook);
    }
    $row = $f->row('cron.failed:daily');
    T::same(['cron', 'error', 'Cron-Lauf fehlgeschlagen', 'Der Lauf ist abgebrochen.', 1, 0], [$row->source, $row->severity, $row->title, $row->message, (int) $row->occurrences, (int) $row->suppressed_count], 'Zeile mit Quelle, Schwere, Texten, Zählern');
    T::same([$f->now(), $f->now(), $f->now(), null, null, null], [$row->first_raised_at, $row->last_raised_at, $row->last_sent_at, $row->resolved_at, $row->acknowledged_at, $row->acknowledged_by], 'Zeiten in UTC, offen, unbestätigt');
    T::same('{"task":"daily","error_code":"callback_failed"}', $row->context_json, 'Kontext als JSON');
    T::same('admin_notice,webhook,mail', $row->last_channels, 'Kanäle in Reihenfolge');
    T::same([['raised:cron.failed:daily'], ['raised:cron.failed:daily'], ['raised:cron.failed:daily']], [$f->notice->keys(), $f->webhook->keys(), $f->mail->keys()], 'alle Kanäle über der Schwelle');
    $delivery = $f->mail->deliveries[0];
    T::same([$f->now(), 1, 0], [$delivery->firstRaisedAt, $delivery->occurrences, $delivery->suppressedSinceLast], 'Zustellung mit Phase und Zählern');
    T::same([['cron.failed:daily', AlertOutcome::Delivered]], $hooked, 'Hook cms_alert_raised mit Alarm und Ergebnis');
    T::same(1, count($f->audit), 'ein Audit-Eintrag');
    [$action, $description, $metadata, $severity] = $f->audit[0];
    T::same(['alerts.raised', 'Alarm zugestellt: Cron-Lauf fehlgeschlagen', 'warning'], [$action, $description, $severity], 'Audit alerts.raised, ab error Schwere warning');
    T::same(['alert' => 'cron.failed:daily', 'alert_source' => 'cron', 'alert_severity' => 'error', 'channels' => ['admin_notice', 'webhook', 'mail'], 'suppressed_since_last' => 0], $metadata, 'Audit-Metadaten');

    T::same(AlertOutcome::Delivered, $f->raise('disk.low', 'info', 'system'), 'info: zugestellt (Kanäle entscheiden)');
    T::same([1, 1, 1], [count($f->notice->deliveries), count($f->webhook->deliveries), count($f->mail->deliveries)], 'info unter der Schwelle aller Kanäle');
    T::same(null, $f->row('disk.low')->last_channels, 'kein Kanal → last_channels leer');
    T::same('info', $f->audit[1][3], 'Audit unter error: info');
});

T::run('Wiederholung im Cooldown, Ablauf, Schwere steigt', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $f->raise('backup.failed:full', 'warning', 'backup');
    $sentAt = $f->now();
    $f->minutes(10);
    T::same(AlertOutcome::Suppressed, $f->raise('backup.failed:full', 'warning', 'backup'), 'Wiederholung nach 10 min: unterdrückt');
    $f->minutes(10);
    T::same(AlertOutcome::Suppressed, $f->raise('backup.failed:full', 'warning', 'backup'), 'zweite Wiederholung: unterdrückt');
    $row = $f->row('backup.failed:full');
    T::same([3, 2, $sentAt, $f->now()], [(int) $row->occurrences, (int) $row->suppressed_count, $row->last_sent_at, $row->last_raised_at], 'occurrences 3, suppressed_count 2, last_sent_at unverändert');
    T::same(1, count($f->mail->deliveries), 'keine weitere Mail');
    T::same(1, count($f->audit), 'kein Audit für unterdrückte Wiederholungen');

    $f->time = strtotime($sentAt . ' UTC') + 240 * 60;
    T::same(AlertOutcome::Suppressed, $f->raise('backup.failed:full', 'warning', 'backup'), 'genau am Ende des Cooldowns: noch unterdrückt');
    $f->time++;
    T::same(AlertOutcome::Delivered, $f->raise('backup.failed:full', 'warning', 'backup'), 'Cooldown abgelaufen: zugestellt');
    T::same(3, $f->mail->deliveries[1]->suppressedSinceLast, '„3× seit letzter Meldung“');
    T::same(5, $f->mail->deliveries[1]->occurrences, 'occurrences der Phase');
    T::same(0, (int) $f->row('backup.failed:full')->suppressed_count, 'Zähler zurückgesetzt');
    T::same(3, $f->audit[1][2]['suppressed_since_last'], 'Audit nennt die unterdrückten Wiederholungen');

    $f->minutes(5);
    T::same(AlertOutcome::Suppressed, $f->raise('backup.failed:full', 'warning', 'backup'), 'wieder im Cooldown');
    $f->minutes(1);
    T::same(AlertOutcome::Delivered, $f->raise('backup.failed:full', 'error', 'backup'), 'Schwere steigt im Cooldown: sofort');
    T::same(['error', 1], [$f->mail->deliveries[2]->alert->severity, $f->mail->deliveries[2]->suppressedSinceLast], 'Zustellung mit neuer Schwere und dem unterdrückten Aufruf');
    $f->minutes(1);
    T::same(AlertOutcome::Suppressed, $f->raise('backup.failed:full', 'warning', 'backup'), 'danach warning: unterdrückt');
    T::same('error', $f->row('backup.failed:full')->severity, 'Schwere bleibt das Maximum der offenen Phase');
    $f->minutes(61);
    T::same(AlertOutcome::Delivered, $f->raise('backup.failed:full', 'warning', 'backup'), 'Cooldown der höheren Schwere (60 min) gilt');
    T::same('error', $f->mail->deliveries[3]->alert->severity, 'Zustellung mit der gespeicherten Schwere');
    T::same(AlertOutcome::Delivered, $f->raise('backup.failed:full', 'critical', 'backup'), 'critical über error: sofort');
    T::same(AlertOutcome::Suppressed, $f->raise('backup.failed:full', 'critical', 'backup'), 'gleiche Schwere noch einmal: unterdrückt');

    $g = new AlertFixture(alertDatabase(), ['alerts.cooldown_minutes.warning' => '15']);
    $g->raise('cron.stale', 'warning');
    $g->minutes(15);
    T::same(AlertOutcome::Suppressed, $g->raise('cron.stale', 'warning'), 'eingestellter Cooldown 15 min: nach 15 min noch unterdrückt');
    $g->time++;
    T::same(AlertOutcome::Delivered, $g->raise('cron.stale', 'warning'), 'eingestellter Cooldown abgelaufen');
});

T::run('resolve(): Entwarnung, neue Phase, Flatterschutz', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $resolvedHooks = [];
    $hook = static function (string $key) use (&$resolvedHooks): void {
        $resolvedHooks[] = $key;
    };
    Hooks::addAction('cms_alert_resolved', $hook);
    try {
        $f->raise('schema.failed', 'critical', 'schema');
        $f->service->acknowledge('schema.failed', 1);
        $f->minutes(3);
        $f->service->resolve('schema.failed', "Datenbank-Update erfolgreich.\nVersion v28.\x07");
        $row = $f->row('schema.failed');
        T::same($f->now(), $row->resolved_at, 'resolved_at gesetzt');
        T::same(['raised:schema.failed', 'resolved:schema.failed'], $f->mail->keys(), 'Entwarnungsmail nach Zustellung (critical)');
        T::same("Datenbank-Update erfolgreich.\nVersion v28.", $f->mail->deliveries[1]->resolvedMessage, 'Text der Entwarnung');
        T::same(['raised:schema.failed'], $f->webhook->keys(), 'Kanal ohne Entwarnung: nichts');
        T::same(['schema.failed'], $resolvedHooks, 'Hook cms_alert_resolved');
        $f->service->resolve('schema.failed');
        T::same([2, 1], [count($f->mail->deliveries), count($resolvedHooks)], 'zweite Entwarnung: nichts');
        $f->service->resolve('schema.unbekannt');
        $f->service->resolve('kein schlüssel');
        T::same(1, count($resolvedHooks), 'unbekannter oder ungültiger Schlüssel: nichts');

        $f->minutes(2);
        T::same(AlertOutcome::Delivered, $f->raise('schema.failed', 'critical', 'schema'), 'neue Phase ab error: sofort, auch im Cooldown');
        $row = $f->row('schema.failed');
        T::same([$f->now(), 1, 0, null, null, null], [$row->first_raised_at, (int) $row->occurrences, (int) $row->suppressed_count, $row->acknowledged_at, $row->acknowledged_by, $row->resolved_at], 'neue Phase: Beginn, Zähler und Bestätigung zurückgesetzt');

        $f->raise('mail.queue_poisoned', 'warning', 'mail_queue');
        $f->minutes(30);
        $f->service->resolve('mail.queue_poisoned');
        T::same(['raised:schema.failed', 'resolved:schema.failed', 'raised:schema.failed', 'raised:mail.queue_poisoned'], $f->mail->keys(), 'warning: keine Entwarnungsmail');
        $f->minutes(30);
        T::same(AlertOutcome::Suppressed, $f->raise('mail.queue_poisoned', 'warning', 'mail_queue'), 'neue Phase warning im Cooldown der letzten Zustellung: nur gezählt (Flatterschutz)');
        $row = $f->row('mail.queue_poisoned');
        T::same([null, 1, 1], [$row->resolved_at, (int) $row->occurrences, (int) $row->suppressed_count], 'Phase offen, Wiederholung gezählt');
        $f->service->resolve('mail.queue_poisoned');
        $f->minutes(181);
        T::same(AlertOutcome::Delivered, $f->raise('mail.queue_poisoned', 'warning', 'mail_queue'), 'neue Phase nach Ablauf: zugestellt');
    } finally {
        Hooks::removeAction('cms_alert_resolved', $hook);
    }

    $g = new AlertFixture(alertDatabase(), ['alerts.send_resolved' => '0']);
    $g->raise('update.failed', 'error', 'update');
    $g->service->resolve('update.failed');
    T::same(['raised:update.failed'], $g->mail->keys(), 'alerts.send_resolved = 0: keine Entwarnungsmail');

    $h = new AlertFixture(alertDatabase());
    $h->raise('cron.failed:daily', 'error');
    $h->service->resolve('cron.failed:daily');
    $h->minutes(1);
    $h->db->execute("UPDATE cms_alert_state SET severity = 'error' WHERE alert_key = 'cron.failed:daily'");
    T::same(AlertOutcome::Delivered, $h->raise('cron.failed:daily', 'error'), 'neue Phase');
    $h->db->execute('UPDATE cms_alert_state SET last_sent_at = ? WHERE alert_key = ?', [gmdate('Y-m-d H:i:s', $h->time - 3600), 'cron.failed:daily']);
    $h->service->resolve('cron.failed:daily');
    T::same(['raised:cron.failed:daily', 'resolved:cron.failed:daily', 'raised:cron.failed:daily'], $h->mail->keys(), 'letzte Zustellung vor Beginn der Phase: keine Entwarnungsmail');
});

T::run('acknowledge(), openAlerts()', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $f->raise('cron.stale', 'error');
    $f->minutes(1);
    $f->raise('disk.low', 'critical', 'system', ['free_bytes' => 900, 'path' => '/var/www']);
    $f->minutes(1);
    $f->raise('offsite.failed', 'error', 'offsite');
    $f->service->resolve('offsite.failed');
    T::same(['disk.low', 'cron.stale'], array_column($f->service->openAlerts(), 'alert_key'), 'offene Alarme, zuletzt ausgelöste zuerst; entwarnte fehlen');
    T::same(['disk.low'], array_column($f->service->openAlerts(1), 'alert_key'), 'Grenze');
    $open = $f->service->openAlerts()[0];
    T::same([['free_bytes' => 900, 'path' => '/var/www'], 1, 0, null], [$open['context'], $open['occurrences'], $open['suppressed_count'], $open['acknowledged_by']], 'Kontext dekodiert, Zahlen als int');
    T::check(!array_key_exists('context_json', $open), 'ohne context_json');

    T::check($f->service->acknowledge('disk.low', 7), 'bestätigt');
    T::check(!$f->service->acknowledge('disk.low', 8), 'zweites Bestätigen: false');
    T::same(['7', $f->now()], [(string) $f->row('disk.low')->acknowledged_by, $f->row('disk.low')->acknowledged_at], 'Konto und Zeit');
    T::check($f->service->acknowledge('offsite.failed', 7), 'entwarnter Alarm mit error: bestätigbar (Hinweis bleibt bis zur Bestätigung)');
    $f->raise('mail.queue_poisoned', 'warning', 'mail_queue');
    $f->service->resolve('mail.queue_poisoned');
    T::check(!$f->service->acknowledge('mail.queue_poisoned', 7), 'entwarnter Alarm mit warning: false (Hinweis schon weg)');
    T::check(!$f->service->acknowledge('gibt.esnicht', 7), 'unbekannt: false');
    T::check(!$f->service->acknowledge('ungültig', 7), 'ungültiger Schlüssel: false');
    T::check($f->service->acknowledge('cron.stale', null), 'ohne Konto (Konsole)');
    T::same(null, $f->row('cron.stale')->acknowledged_by, 'acknowledged_by leer');
    $ack = array_values(array_filter($f->audit, static fn (array $a): bool => $a[0] === 'alerts.acknowledged'));
    T::same(['disk.low', 'offsite.failed', 'cron.stale'], array_map(static fn (array $a): string => $a[2]['alert'], $ack), 'Audit je Bestätigung');
    T::same(['alerts.acknowledged', 'Alarm bestätigt: disk.low', ['alert' => 'disk.low'], 'info'], $ack[0], 'Audit-Eintrag');
    $f->minutes(1);
    $f->raise('disk.low', 'critical', 'system');
    T::check($f->row('disk.low')->acknowledged_at !== null, 'Wiederholung in der Phase lässt die Bestätigung stehen');
});

T::run('Audit 4.3 ALERT-01: Eskalation hebt die Bestätigung auf', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $f->raise('disk.low', 'warning', 'system');
    T::check($f->service->acknowledge('disk.low', 7), 'warning bestätigt');
    $f->minutes(1);
    $f->raise('disk.low', 'warning', 'system');
    $f->raise('disk.low', 'info', 'system');
    T::same('7', (string) $f->row('disk.low')->acknowledged_by, 'gleiche oder niedrigere Schwere: Bestätigung bleibt');
    $f->minutes(1);
    $sent = count($f->mail->keys());
    $f->raise('disk.low', 'critical', 'system');
    $row = $f->row('disk.low');
    T::same(['critical', null, null, null], [$row->severity, $row->acknowledged_at, $row->acknowledged_by, $row->resolved_at], 'critical: offen und wieder unbestätigt');
    T::same($sent + 1, count($f->mail->keys()), 'Eskalation wird zugestellt');
    T::same(['disk.low'], array_column(array_filter($f->service->openAlerts(), static fn (array $a): bool => $a['acknowledged_at'] === null), 'alert_key'), 'erscheint wieder unter den unbestätigten offenen Alarmen');
    T::check($f->service->acknowledge('disk.low', 8), 'eskalierter Alarm erneut bestätigbar');
    T::same('8', (string) $f->row('disk.low')->acknowledged_by, 'neue Bestätigung');
});

T::run('flushSuppressed(): Zusammenfassung nach dem Cooldown', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $f->raise('cron.failed:daily', 'error');
    $f->raise('cron.stale', 'error');
    $f->raise('mail.queue_stale', 'error', 'mail_queue');
    for ($i = 0; $i < 3; $i++) {
        $f->minutes(5);
        $f->raise('cron.failed:daily', 'error');
    }
    $f->raise('mail.queue_stale', 'error', 'mail_queue');
    $f->service->resolve('mail.queue_stale');
    T::same(0, $f->service->flushSuppressed(), 'im Cooldown: nichts');
    $f->minutes(46);
    T::same(1, $f->service->flushSuppressed(), 'nach 61 min: eine Zusammenfassung (ohne Wiederholung und entwarnte nicht)');
    $last = $f->mail->deliveries[count($f->mail->deliveries) - 1];
    T::same(['cron.failed:daily', 3, 4], [$last->alert->key, $last->suppressedSinceLast, $last->occurrences], 'Zusammenfassung mit Anzahl');
    T::same([$f->now(), 0], [$f->row('cron.failed:daily')->last_sent_at, (int) $f->row('cron.failed:daily')->suppressed_count], 'last_sent_at neu, Zähler 0');
    T::same(0, $f->service->flushSuppressed(), 'zweiter Aufruf: nichts');
    T::same('alerts.raised', $f->audit[count($f->audit) - 1][0], 'Audit für die Zusammenfassung');
});

T::run('Mail-Budget: 1 000 Aufrufe, 50 Schlüssel', static function (): void {
    $f = new AlertFixture(alertDatabase());
    for ($i = 0; $i < 1000; $i++) {
        $f->raise('cron.failed:task' . ($i % 50), 'error');
        if ($i % 20 === 19) {
            $f->time++;
        }
    }
    T::same(15, count($f->mail->deliveries), 'höchstens 15 Mails je Stunde (20 minus Reserve 5 für critical, Audit 4.3 ALERT-06)');
    T::same(50, count($f->notice->deliveries), 'Admin-Hinweis für alle 50 Schlüssel');
    T::same(50, count($f->webhook->deliveries), 'Webhook für alle 50 Schlüssel');
    $hour = gmdate('Y-m-d H', $f->time);
    T::same($hour . '|15', $f->db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.mail_budget'"), 'Budget-Zähler');
    T::same($hour . '|35', $f->db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.mail_budget_dropped'"), 'unterdrückte Mails gezählt');
    T::same('admin_notice,webhook', $f->row('cron.failed:task49')->last_channels, 'über dem Budget: ohne mail');
    T::same(950, (int) $f->db->get_var('SELECT SUM(suppressed_count) FROM cms_alert_state'), 'Wiederholungen gezählt');

    $f->time = gmmktime(11, 0, 0, 12, 7, 2026);
    $f->raise('cron.failed:neu', 'error');
    T::same(16, count($f->mail->deliveries), 'neue Stunde: Budget wieder frei');
    T::same(gmdate('Y-m-d H', $f->time) . '|1', $f->db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.mail_budget'"), 'Zähler der neuen Stunde');

    $g = new AlertFixture(alertDatabase(), ['alerts.max_mails_per_hour' => '2']);
    foreach (['a', 'b', 'c'] as $k) {
        $g->raise('cron.failed:' . $k, 'error');
    }
    T::same(2, count($g->mail->deliveries), 'eingestelltes Budget 2');
    $g->service->resolve('cron.failed:a');
    T::same(2, count($g->mail->deliveries), 'Entwarnungsmail zählt ebenfalls gegen das Budget');
});

T::run('Mail-Budget: Reserve für critical (Audit 4.3 ALERT-06)', static function (): void {
    T::same([0, 0, 1, 5, 125], [
        (new AlertSettings(null, ['alerts.max_mails_per_hour' => '1']))->criticalMailReserve(),
        (new AlertSettings(null, ['alerts.max_mails_per_hour' => '3']))->criticalMailReserve(),
        (new AlertSettings(null, ['alerts.max_mails_per_hour' => '4']))->criticalMailReserve(),
        (new AlertSettings(null, []))->criticalMailReserve(),
        (new AlertSettings(null, ['alerts.max_mails_per_hour' => '500']))->criticalMailReserve(),
    ], 'Reserve ein Viertel (abgerundet), unter 4 keine');

    $f = new AlertFixture(alertDatabase());
    for ($i = 0; $i < 20; $i++) {
        $f->raise('cron.failed:t' . $i, 'error');
    }
    T::same(15, count($f->mail->deliveries), 'error: höchstens Budget minus Reserve');
    T::same(AlertOutcome::Delivered, $f->raise('backup.failed:full', 'critical', 'backup'), 'critical zugestellt');
    T::same('raised:backup.failed:full', $f->mail->keys()[15] ?? null, 'critical nutzt die Reserve');
    T::same('admin_notice,webhook,mail', $f->row('backup.failed:full')->last_channels, 'critical mit Mail');
    foreach (['c1', 'c2', 'c3', 'c4', 'c5'] as $k) {
        $f->raise('backup.failed:' . $k, 'critical', 'backup');
    }
    T::same(20, count($f->mail->deliveries), 'critical bis zum vollen Budget');
    T::same('admin_notice,webhook', $f->row('backup.failed:c5')->last_channels, 'Gesamtbudget bleibt hart');
    $hour = gmdate('Y-m-d H', $f->time);
    T::same([$hour . '|20', $hour . '|6'], [
        $f->db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.mail_budget'"),
        $f->db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.mail_budget_dropped'"),
    ], 'gemeinsamer Zähler; verworfen: fünf error und ein critical');

    $h = new AlertFixture(alertDatabase());
    for ($i = 0; $i < 15; $i++) {
        $h->raise('cron.failed:t' . $i, 'error');
    }
    $h->raise('backup.failed:full', 'critical', 'backup');
    T::same(16, count($h->mail->deliveries), '15 error und ein critical');
    $h->service->resolve('cron.failed:t0');
    T::same(16, count($h->mail->deliveries), 'Entwarnung nutzt die Reserve nicht');
});

T::run('Kanalfehler stoppen die anderen nicht', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $f->mail->mode = 'throw';
    $f->notice->mode = 'fail';
    $service = $f->service([$f->mail, $f->notice, $f->webhook]);
    T::same(AlertOutcome::Delivered, $service->raise(new Alert('backup.failed:database', 'backup', 'error', 'Datenbanksicherung fehlgeschlagen', 'Abbruch.')), 'Delivered trotz werfendem Mail-Kanal');
    T::same([0, 1, 1], [count($f->mail->deliveries), count($f->notice->deliveries), count($f->webhook->deliveries)], 'Webhook und Admin-Hinweis trotzdem');
    T::same('webhook', $f->service->state('backup.failed:database')['last_channels'], 'nur erfolgreiche Kanäle');
    T::same(['webhook'], $f->audit[0][2]['channels'], 'Audit nennt nur erfolgreiche Kanäle');
    $log = (string) @file_get_contents(LOG_PATH . 'cms-' . date('Y-m-d') . '.log');
    T::check(!str_contains($log, 'hunter2'), 'Ausnahmemeldung des Kanals nicht im Log');

    $wants = new class () implements AlertChannel {
        public function name(): string
        {
            return 'mail';
        }

        public function wants(AlertDelivery $delivery, AlertSettings $settings): bool
        {
            throw new LogicException('kaputt');
        }

        public function deliver(AlertDelivery $delivery, AlertSettings $settings): bool
        {
            return true;
        }
    };
    $second = $f->service([$wants, $f->webhook]);
    T::same(AlertOutcome::Delivered, $second->raise(new Alert('cron.stale', 'cron', 'error', 'Cron steht', '')), 'werfendes wants(): übrige Kanäle laufen');
    T::same(2, count($f->webhook->deliveries), 'Webhook erhalten');
    T::same('2026-12-07 10|1', $db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.mail_budget'"), 'Budget erst nach wants() verbraucht (nur die Mail des ersten Alarms)');
});

T::run('Rekursionsschutz: Hook und Kanal rufen raise()', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $nested = [];
    $hook = static function (Alert $alert) use ($f, &$nested): void {
        $nested[] = $f->service->raise(new Alert('system.nested', 'system', 'error', 'Verschachtelt', ''));
        throw new RuntimeException('Hook wirft');
    };
    Hooks::addAction('cms_alert_raised', $hook);
    try {
        T::same(AlertOutcome::Delivered, $f->raise('cron.stale', 'error'), 'äußerer Alarm zugestellt, werfender Hook ohne Folgen');
    } finally {
        Hooks::removeAction('cms_alert_raised', $hook);
    }
    T::same([AlertOutcome::Rejected], $nested, 'verschachtelter Aufruf verworfen');
    T::same(null, $f->row('system.nested'), 'keine Zeile für den verschachtelten Alarm');

    $f->notice->onDeliver = static function () use ($f, &$nested): void {
        $nested[] = $f->service->raise(new Alert('mail.failed', 'mail_queue', 'critical', 'Mail gescheitert', ''));
        $f->service->resolve('cron.stale');
        $nested[] = $f->service->flushSuppressed();
    };
    $f->raise('disk.low', 'critical', 'system');
    T::same([AlertOutcome::Rejected, AlertOutcome::Rejected, 0], $nested, 'aus einem Kanal: raise() verworfen, flushSuppressed() tut nichts');
    T::same(null, $f->row('cron.stale')->resolved_at, 'resolve() aus einem Kanal verworfen');
    $f->notice->onDeliver = null;
    T::same(AlertOutcome::Delivered, $f->raise('cron.failed:daily', 'error'), 'danach wieder normal (Zähler zurückgesetzt)');
    $resolveHook = static function () use ($f, &$nested): void {
        $nested[] = $f->service->raise(new Alert('system.loop', 'system', 'error', 'Schleife', ''));
    };
    Hooks::addAction('cms_alert_resolved', $resolveHook);
    try {
        $f->service->resolve('cron.failed:daily');
    } finally {
        Hooks::removeAction('cms_alert_resolved', $resolveHook);
    }
    T::same(AlertOutcome::Rejected, $nested[3], 'raise() aus cms_alert_resolved verworfen');
});

T::run('Redaktion von Titel, Text und Kontext', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.c2lnbmF0dXJlLXdlcnQ';
    $context = [
        'password' => 'hunter2', 'smtp_host' => 'mail.example.org', 'api_key' => 'k-123', 'session' => 'abc', 'auth_token' => 't',
        'cookie' => 'c', 'recipient_email' => 'ops@example.org', 'client_ip' => '203.0.113.9', 'user_agent' => 'Mozilla', 'iban' => 'DE02',
        'dsn' => 'mysql:host=db', 'authorization' => 'Basic x',
        'endpoint' => 'https://user:geheim@hooks.example.org/x', 'note' => 'Bearer abc.def.ghi und ' . $jwt,
        'from' => 'Kontakt admin@example.org von 198.51.100.7 und 2001:db8::1', 'version' => '10.11.6', 'time' => '12:30:45',
        'list' => ['a', 'admin@example.org', ['zu tief']], 'deep' => ['x' => ['y' => 1]],
        'exception' => new RuntimeException('SELECT * FROM users WHERE password = "geheim"'),
    ];
    $raised = $f->service->raise(new Alert('backup.failed:full', 'backup', 'error', 'Mail an admin@example.org gescheitert', "Server 203.0.113.9 antwortet nicht.\nKopfzeile: Bearer xyz123", $context));
    T::same(AlertOutcome::Delivered, $raised, 'zugestellt');
    $row = $f->row('backup.failed:full');
    $stored = json_decode((string) $row->context_json, true);
    foreach (['password', 'smtp_host', 'api_key', 'session', 'auth_token', 'cookie', 'recipient_email', 'client_ip', 'user_agent', 'iban', 'dsn', 'authorization'] as $key) {
        T::same('[entfernt]', $stored[$key] ?? null, 'Schlüssel ersetzt: ' . $key);
    }
    T::same('https://[entfernt]@hooks.example.org/x', $stored['endpoint'], 'Zugangsdaten in URL');
    T::same('Bearer [entfernt] und [entfernt]', $stored['note'], 'Bearer und JWT');
    T::same('Kontakt [entfernt] von [entfernt] und [entfernt]', $stored['from'], 'E-Mail, IPv4, IPv6');
    T::same(['10.11.6', '12:30:45'], [$stored['version'], $stored['time']], 'Versionsnummer und Uhrzeit bleiben');
    T::same(['a', '[entfernt]'], $stored['list'], 'Liste redigiert, dritte Ebene entfernt');
    T::same([], $stored['deep'], 'Tiefe 3 entfernt');
    T::same('RuntimeException', $stored['exception'], 'Ausnahme nur als Klasse');
    T::same('Mail an [entfernt] gescheitert', $row->title, 'Titel redigiert');
    T::same("Server [entfernt] antwortet nicht.\nKopfzeile: Bearer [entfernt]", $row->message, 'Text redigiert');
    $serialized = (string) $row->title . $row->message . $row->context_json . serialize($f->mail->deliveries[0]) . json_encode($f->audit);
    foreach (['hunter2', 'mail.example.org', 'ops@example.org', '203.0.113.9', 'geheim', 'admin@example.org', '198.51.100.7', $jwt, 'xyz123', 'SELECT'] as $secret) {
        T::check(!str_contains($serialized, $secret), 'nirgends enthalten: ' . $secret);
    }

    $f->service->raise(new Alert('cron.stale:redactor', 'cron', 'error', 'Nur der Redactor', '', ['phone' => '+49 30 1234', 'recipient' => 'Team Betrieb', 'remote_addr' => 'x', 'customer_phone_number' => '1']));
    T::same(['phone' => '[entfernt]', 'recipient' => '[entfernt]', 'remote_addr' => '[entfernt]', 'customer_phone_number' => '[entfernt]'], json_decode((string) $f->row('cron.stale:redactor')->context_json, true), 'Schlüssel aus dem Redactor (Telefon, Empfänger, remote_addr) ebenfalls ersetzt');
    $f->service->resolve('cron.stale:redactor', 'Behoben, Rückfrage an ops@example.org oder 203.0.113.9.');
    T::same('Behoben, Rückfrage an [entfernt] oder [entfernt].', $f->mail->deliveries[count($f->mail->deliveries) - 1]->resolvedMessage, 'Text der Entwarnung redigiert');
    $f->service->raise(new Alert('cron.stale:long', 'cron', 'error', 'Lang', ''));
    $f->service->resolve('cron.stale:long', str_repeat('x', 2100));
    T::same(2000, strlen($f->mail->deliveries[count($f->mail->deliveries) - 1]->resolvedMessage), 'Text der Entwarnung auf 2 000 Zeichen gekürzt');

    $many = [];
    for ($i = 0; $i < 30; $i++) {
        $many['k' . $i] = $i;
    }
    $f->service->raise(new Alert('cron.stale', 'cron', 'error', 'Cron steht', '', $many));
    T::same(array_slice($many, 0, 20), json_decode((string) $f->row('cron.stale')->context_json, true), 'höchstens 20 Schlüssel, die ersten bleiben');
    $f->service->raise(new Alert('disk.low', 'system', 'error', 'Speicher knapp', '', ['long' => str_repeat('ä', 250), 'short' => str_repeat('ä', 200), 'float' => 1.5, 'flag' => false, 'none' => null]));
    $stored = json_decode((string) $f->row('disk.low')->context_json, true);
    T::same([200, str_repeat('ä', 200), 1.5, false, null], [mb_strlen($stored['long']), $stored['short'], $stored['float'], $stored['flag'], $stored['none']], 'Zeichenkette auf 200 Zeichen gekürzt, Skalare bleiben');
});

T::run('Audit 4.3 ALERT-02: Titel und Text nach der Redaktion gekürzt', static function (): void {
    $f = new AlertFixture(alertDatabase());
    // Unabhängig vom Standard des Servers: strikter Modus, in dem ein zu langer Titel das UPDATE scheitern lässt.
    $f->db->execute("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    $title = str_repeat('T', 143) . ' a@b.de';
    $message = str_repeat('m', 1990) . ' a@b.de';
    T::same([150, 1997], [mb_strlen($title), mb_strlen($message)], 'Eingabe innerhalb der Grenzen');
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('cron.stale', 'cron', 'error', $title, $message)), 'genau 150 Zeichen mit Redaktion angenommen');
    T::same(mb_substr(str_repeat('T', 143) . ' [entfernt]', 0, 150), $f->mail->deliveries[0]->alert->title, 'Titel der Zustellung nach der Redaktion auf 150 Zeichen gekürzt');
    T::same(2000, mb_strlen($f->mail->deliveries[0]->alert->message), 'Text nach der Redaktion auf 2 000 Zeichen gekürzt');
    T::check(!str_contains($f->mail->deliveries[0]->alert->title . $f->mail->deliveries[0]->alert->message, 'a@b.de'), 'erst redigiert, dann gekürzt');
    $f->minutes(1);
    T::same(AlertOutcome::Suppressed, $f->service->raise(new Alert('cron.stale', 'cron', 'error', $title, $message)), 'Wiederholung in der offenen Phase nicht abgelehnt');
    T::same(2, (int) $f->row('cron.stale')->occurrences, 'Wiederholung gezählt');
    $f->minutes(1);
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('cron.stale', 'cron', 'critical', $title, '')), 'Eskalation zugestellt');
    T::same(2, count($f->mail->deliveries), 'Eskalation auch per Mail');
    $f->service->resolve('cron.stale');
    $f->minutes(120);
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('cron.stale', 'cron', 'error', $title, '')), 'neue Phase nach Entwarnung zugestellt');
    T::same(null, $f->row('cron.stale')->resolved_at, 'Phase wieder offen');
    T::same(150, mb_strlen((string) $f->row('cron.stale')->title), 'gespeicherter Titel 150 Zeichen');
});

T::run('Ablehnung ohne Ausnahme', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $cases = [
        'ungültiger Schlüssel' => new Alert('Cron failed', 'cron', 'error', 'Titel', ''),
        'unbekannte Quelle' => new Alert('cron.stale', 'mail', 'error', 'Titel', ''),
        'unbekannte Schwere' => new Alert('cron.stale', 'cron', 'fatal', 'Titel', ''),
        'leerer Titel' => new Alert('cron.stale', 'cron', 'error', " \n ", ''),
        'zu langer Titel' => new Alert('cron.stale', 'cron', 'error', str_repeat('T', 151), ''),
        'zu langer Text' => new Alert('cron.stale', 'cron', 'error', 'Titel', str_repeat('m', 2001)),
    ];
    foreach ($cases as $label => $alert) {
        T::same(AlertOutcome::Rejected, $f->service->raise($alert), $label . ': Rejected');
    }
    T::same(0, (int) $f->db->get_var('SELECT COUNT(*) FROM cms_alert_state'), 'keine Zeile');
    T::same([0, []], [count($f->mail->deliveries), $f->audit], 'keine Zustellung, kein Audit');
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('cron.stale', 'cron', 'error', str_repeat('ä', 150), str_repeat('m', 2000))), 'genau 150 und 2 000 Zeichen angenommen');
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('plugin:shop:sync', 'plugin:shop', 'warning', "Zwei\nZeilen  Titel", "\x07Text\r\nmit Umbruch ")), 'Plugin-Alarmtyp angenommen');
    T::same(['Zwei Zeilen Titel', "Text\nmit Umbruch"], [$f->row('plugin:shop:sync')->title, $f->row('plugin:shop:sync')->message], 'Titel einzeilig, Text ohne Steuerzeichen');

    $f->db->execute('DROP TABLE cms_alert_state');
    T::same(AlertOutcome::Rejected, $f->raise('cron.stale'), 'Tabelle fehlt: Rejected statt Ausnahme');
    $f->service->resolve('cron.stale');
    T::same([false, [], 0], [$f->service->acknowledge('cron.stale', 1), $f->service->openAlerts(), $f->service->flushSuppressed()], 'acknowledge, openAlerts, flushSuppressed ohne Tabelle: ohne Ausnahme');
});

T::run('Admin-Hinweis aus alert_state', static function (): void {
    $f = new AlertFixture(alertDatabase());
    T::same(null, AdminNoticeChannel::notice($f->db), 'keine Alarme: kein Hinweis');
    $f->raise('disk.low', 'info', 'system');
    T::same(null, AdminNoticeChannel::notice($f->db), 'info: kein Hinweis');
    $f->raise('backup.stale', 'warning', 'backup', [], 'Sicherung zu alt');
    T::same(['id' => 'alerts', 'severity' => 'warning', 'title' => 'Warnung: Sicherung zu alt', 'text' => 'Warnung: 1.', 'url' => '/admin/monitor-email-alerts', 'link_label' => 'Alarme ansehen'], AdminNoticeChannel::notice($f->db), 'ein Alarm: Schwere als Text, gelb');
    $f->service->resolve('backup.stale');
    T::same(null, AdminNoticeChannel::notice($f->db), 'warning entwarnt: weg');
    $f->minutes(1);
    $f->raise('schema.failed', 'critical', 'schema', [], 'Datenbank-Update fehlgeschlagen');
    $f->service->resolve('schema.failed');
    T::same('Kritisch: Datenbank-Update fehlgeschlagen (entwarnt)', AdminNoticeChannel::notice($f->db)['title'], 'critical entwarnt: bleibt bis zur Bestätigung');
    $f->minutes(1);
    $f->raise('cron.failed:daily', 'error');
    $f->minutes(1);
    $f->raise('mail.queue_poisoned', 'warning', 'mail_queue', [], 'Vergiftete Mails');
    $notice = AdminNoticeChannel::notice($f->db);
    T::same(['danger', '3 unbestätigte Alarme', 'Kritisch: 1 · Fehler: 1 · Warnung: 1. Zuerst: Datenbank-Update fehlgeschlagen (entwarnt).'], [$notice['severity'], $notice['title'], $notice['text']], 'mehrere: rot, Anzahl je Schwere, schwerster zuerst');
    $f->service->acknowledge('schema.failed', 1);
    T::same('danger', AdminNoticeChannel::notice($f->db)['severity'], 'error ohne critical: ebenfalls rot');
    $f->service->acknowledge('cron.failed:daily', 1);
    T::same(['warning', 'Warnung: Vergiftete Mails'], [AdminNoticeChannel::notice($f->db)['severity'], AdminNoticeChannel::notice($f->db)['title']], 'bestätigte fallen weg');
    $f->service->acknowledge('mail.queue_poisoned', 1);
    T::same(null, AdminNoticeChannel::notice($f->db), 'alle bestätigt: kein Hinweis');
});

T::run('Ende zu Ende: Mail und Webhook über den AlertService', static function (): void {
    $db = alertDatabase();
    $queries = CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
    $db->execute($queries['webhook_endpoints']);
    $db->execute($queries['webhook_deliveries']);
    $db->execute("INSERT INTO cms_webhook_endpoints (name, url, events_json, secret_encrypted, is_active, consecutive_failures, created_by, created_at, updated_at)
                  VALUES ('Chat', 'https://hooks.example.org/in', ?, 'geheim', 1, 0, 1, NOW(), NOW())", [json_encode(['alert.raised'])]);
    $sent = [];
    $webhooks = new WebhookService($db, static fn (string $p): string => $p, static fn (string $v): string => $v, static function (string $url, array $headers, string $body) use (&$sent): array {
        $sent[] = json_decode($body, true);

        return ['success' => true, 'status' => 200];
    });
    $batch = true;
    $webhook = new WebhookChannel(
        static fn (string $event, array $payload): int => $webhooks->dispatch($event, $payload),
        static function (float $budget) use ($webhooks): void {
            $webhooks->deliverDue(20, $budget);
        },
        static fn (): bool => $batch,
        static function () use ($webhooks): bool {
            foreach ($webhooks->endpoints() as $endpoint) {
                if ($endpoint['is_active'] && in_array('alert.raised', $endpoint['events'], true)) {
                    return true;
                }
            }

            return false;
        },
        'https://cms.example.test',
        '4.3.0'
    );
    $mail = new MailProbe();
    $f = new AlertFixture($db, ['monitor_email_notifications_enabled' => '1', 'monitor_alert_email' => 'ops@example.org']);
    $f->service = $f->service([new AdminNoticeChannel(static function (): void {
    }), $webhook, $mail->channel]);
    AlertHooks::register();

    $outcome = $f->service->raise(new Alert('disk.low', 'system', 'critical', 'Speicher fast voll', 'Nur noch 0,9 GB frei auf 203.0.113.9.', ['free_bytes' => 900000000, 'smtp_password' => 'hunter2', 'contact' => 'admin@example.org']));
    T::same(AlertOutcome::Delivered, $outcome, 'zugestellt');
    T::same('admin_notice,webhook,mail', $f->row('disk.low')->last_channels, 'alle drei Kanäle');
    T::same(1, count($sent), 'critical im Cron: Webhook sofort gesendet');
    T::same(['alert.raised', 'disk.low', 'critical', 1], [$sent[0]['event'], $sent[0]['data']['alert']['key'], $sent[0]['data']['alert']['severity'], $sent[0]['data']['alert']['occurrences']], 'Webhook-Rahmen und Alarm');
    T::same(['direct:ops@example.org'], $mail->ways(), 'Mail direkt');
    $everything = json_encode($sent) . json_encode($mail->calls);
    foreach (['hunter2', 'admin@example.org', '203.0.113.9'] as $secret) {
        T::check(!str_contains($everything, $secret), 'weder in Mail noch Webhook: ' . $secret);
    }
    T::check(str_contains($everything, '[entfernt]'), 'ersetzt durch [entfernt]');

    $outcome = $f->service->raise(new Alert('webhook.endpoint_disabled:1', 'webhook', 'warning', 'Webhook abgeschaltet', ''));
    T::same([AlertOutcome::Delivered, 'admin_notice,mail'], [$outcome, $f->row('webhook.endpoint_disabled:1')->last_channels], 'Quelle webhook: ohne Webhook-Kanal');
    T::same(1, (int) $db->get_var('SELECT COUNT(*) FROM cms_webhook_deliveries'), 'keine Zustellung für alert.raised aus der Quelle webhook');

    $db->execute('UPDATE cms_webhook_endpoints SET is_active = 0');
    $f->service->raise(new Alert('cron.stale', 'cron', 'error', 'Cron steht', ''));
    T::same('admin_notice,mail', $f->row('cron.stale')->last_channels, 'ohne aktiven Empfänger: Webhook unbeteiligt');
    $log = (string) @file_get_contents(LOG_PATH . 'cms-' . date('Y-m-d') . '.log');
    T::check(!str_contains($log, 'Alarm-Kanal webhook hat nicht zugestellt'), 'kein Fehlschlag im Protokoll');
});

T::run('gleichzeitige Meldungen: genau eine Zustellung', static function (): void {
    $db = alertDatabase();
    $dir = sys_get_temp_dir() . '/cms-alerting-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir);
    $time = gmmktime(10, 0, 0, 12, 7, 2026);
    $run = static function (string $key, int $count) use ($db, $dir, $time): array {
        @unlink($dir . '/start');
        @unlink($dir . '/log');
        $processes = [];
        for ($i = 0; $i < $count; $i++) {
            $processes[] = proc_open([PHP_BINARY, __DIR__ . '/child.php', $db->databaseName, $key, $dir . '/start', $dir . '/log', (string) $time], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }
        usleep(400000);
        touch($dir . '/start');
        $outcomes = [];
        foreach ($processes as $i => $process) {
            $outcomes[] = trim((string) stream_get_contents($pipes[$i][1])) . trim((string) stream_get_contents($pipes[$i][2]));
            proc_close($process);
        }
        sort($outcomes);

        return [$outcomes, count(file($dir . '/log') ?: [])];
    };
    [$outcomes, $deliveries] = $run('cron.failed:race', 8);
    T::same(array_merge(['delivered'], array_fill(0, 7, 'suppressed')), $outcomes, 'neuer Schlüssel: einer zugestellt, sieben unterdrückt');
    T::same(1, $deliveries, 'genau eine Zustellung');
    T::same([8, 7], [(int) $db->get_var("SELECT occurrences FROM cms_alert_state WHERE alert_key = 'cron.failed:race'"), (int) $db->get_var("SELECT suppressed_count FROM cms_alert_state WHERE alert_key = 'cron.failed:race'")], 'alle Meldungen gezählt');

    $db->execute("UPDATE cms_alert_state SET resolved_at = '2026-12-07 09:00:00', last_sent_at = '2026-12-07 06:00:00' WHERE alert_key = 'cron.failed:race'");
    [$outcomes, $deliveries] = $run('cron.failed:race', 8);
    T::same([1, 'delivered'], [$deliveries, $outcomes[0]], 'neue Phase: genau eine Zustellung');
    $db->execute("UPDATE cms_alert_state SET last_sent_at = '2026-12-07 06:00:00', suppressed_count = 0 WHERE alert_key = 'cron.failed:race'");
    [$outcomes, $deliveries] = $run('cron.failed:race', 8);
    T::same([1, 'delivered'], [$deliveries, $outcomes[0]], 'Cooldown abgelaufen: genau eine Zustellung');
    $db->execute("UPDATE cms_alert_state SET severity = 'warning' WHERE alert_key = 'cron.failed:race'");
    [$outcomes, $deliveries] = $run('cron.failed:race', 8);
    T::same([1, 'delivered'], [$deliveries, $outcomes[0]], 'Schwere steigt: genau eine Zustellung');
    shell_exec('rm -rf ' . escapeshellarg($dir));
});

T::run('Übernahme aus 4.2: keine sofortige Sicherheitsmail', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $f->time = gmmktime(10, 0, 0, 12, 7, 2026);
    // 4.2 schrieb sent_at mit date() in der Installationszeitzone: 10:30 Berlin = 09:30 UTC, eine halbe Stunde vor jetzt.
    $db->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('security_alerts.last_sent', ?, 0)", ['json:' . json_encode(['bruteforce' => ['sent_at' => '2026-12-07 10:30:00', 'count' => 30]])]);
    AlertSchema::migrate($db, 'Europe/Berlin');
    $title = AlertSchema::SECURITY_TYPES['bruteforce'];
    T::same(AlertOutcome::Suppressed, $f->service->raise(new Alert('security.bruteforce', 'security', 'warning', $title, '30 Fehlversuche')), 'erster Scan nach dem Update: nur gezählt');
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('security.antispam', 'security', 'warning', AlertSchema::SECURITY_TYPES['antispam'], 'Spitze')), 'Art ohne frühere Mail: zugestellt');
    T::same(['raised:security.antispam'], $f->mail->keys(), 'keine Mail für security.bruteforce');
    $f->time = gmmktime(12, 30, 0, 12, 7, 2026);
    T::same(0, $f->service->flushSuppressed(), 'genau 180 min nach der letzten Mail aus 4.2: noch nichts');
    $f->time++;
    T::same(1, $f->service->flushSuppressed(), 'nach dem Cooldown (180 min ab 09:30 UTC): Zusammenfassung');
    T::same(['raised:security.antispam', 'raised:security.bruteforce'], $f->mail->keys(), 'dann genau eine Mail');
});

T::run('Aufbewahrung: entwarnte Zeile nach 90 Tagen gelöscht', static function (): void {
    $db = alertDatabase();
    $insert = static function (string $key, ?string $resolvedAt) use ($db): void {
        $db->execute("INSERT INTO cms_alert_state (alert_key, source, severity, title, first_raised_at, last_raised_at, resolved_at) VALUES (?, 'system', 'error', 'T', '2020-01-01 00:00:00', '2020-01-01 00:00:00', ?)", [$key, $resolvedAt]);
    };
    $insert('cron.old', gmdate('Y-m-d H:i:s', time() - 91 * 86400));
    $insert('cron.recent', gmdate('Y-m-d H:i:s', time() - 89 * 86400));
    $insert('cron.open', null);
    $retention = (new ReflectionClass(DataRetentionService::class))->newInstanceWithoutConstructor();
    (function (MariaDbTestDatabase $db): void {
        $this->db = $db;
        $this->prefix = 'cms_';
    })->call($retention, $db);
    $deleted = (fn (): int => $this->runBuiltInRule('alert_state', 90))->call($retention);
    T::same(1, $deleted, 'eine Zeile gelöscht');
    T::same(['cron.open', 'cron.recent'], array_map('strval', $db->get_col('SELECT alert_key FROM cms_alert_state ORDER BY alert_key')), 'offene und jüngere entwarnte Zeile bleiben');
});

T::run('Quellen mit Ereignis: Alarm und Entwarnung je Quelle', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $s = new EventSources(static fn (): AlertService => $f->service);
    $open = static fn (string $key): bool => $f->row($key) !== null && $f->row($key)->resolved_at === null;
    $state = static function (string $key) use ($f): array {
        $row = $f->row($key);

        return $row === null ? [] : [$row->source, $row->severity, $row->resolved_at === null ? 'offen' : 'entwarnt'];
    };

    $s->cronRunFinished('daily', false);
    T::same(['cron', 'error', 'offen'], $state('cron.failed:daily'), 'cron.failed:<task> error');
    T::same('Cron-Lauf „daily“ fehlgeschlagen', $f->row('cron.failed:daily')->title, 'Titel mit Task');
    T::same('{"task":"daily"}', $f->row('cron.failed:daily')->context_json, 'Kontext: Task');
    $s->cronRunFinished('hourly', true);
    T::same(true, $open('cron.failed:daily'), 'Erfolg einer anderen Task entwarnt nicht');
    $s->cronRunFinished('daily', 'true');
    T::same(true, $open('cron.failed:daily'), 'nur true (bool) gilt als Erfolg');
    $s->cronRunFinished('daily', true);
    T::same(['cron', 'error', 'entwarnt'], $state('cron.failed:daily'), 'nächster erfolgreicher Lauf entwarnt');
    T::same(['raised:cron.failed:daily', 'resolved:cron.failed:daily'], $f->mail->keys(), 'Mail: Alarm und Entwarnung');
    T::check(str_contains($f->mail->deliveries[1]->resolvedMessage, '„daily“ ist wieder erfolgreich'), 'Entwarnungstext');
    $s->cronRunFinished('', false);
    T::same(['cron', 'error', 'offen'], $state('cron.failed:all'), 'leere Task: all');

    $s->cronCallbackFailed('Plugin Hook/Ä', RuntimeException::class);
    T::same(['cron', 'warning', 'offen'], $state('cron.callback_failed:plugin_hook'), 'Hook-Name als Schlüsselteil normalisiert');
    T::same('{"hook":"plugin_hook","exception":"RuntimeException"}', $f->row('cron.callback_failed:plugin_hook')->context_json, 'Kontext: Hook und Klasse');
    $s->cronCallbackFailed('cms_cron_hourly', 'keine Klasse; DROP');
    T::same('{"hook":"cms_cron_hourly","exception":"unknown"}', $f->row('cron.callback_failed:cms_cron_hourly')->context_json, 'ungültiger Klassenname: unknown');
    $s->cronHookFinished('cms_cron_hourly', 1);
    T::same(true, $open('cron.callback_failed:cms_cron_hourly'), 'Lauf mit Fehler entwarnt nicht');
    $s->cronHookFinished('cms_cron_hourly', 0);
    T::same(false, $open('cron.callback_failed:cms_cron_hourly'), 'fehlerfreier Lauf entwarnt');
    T::same(true, $open('cron.callback_failed:plugin_hook'), 'andere Hooks bleiben offen');
    $s->cronCallbackFailed(str_repeat('x', 80), 'E');
    T::check($f->row('cron.callback_failed:' . str_repeat('x', 60)) !== null, 'Schlüsselteil auf 60 Zeichen gekürzt');

    $s->backupFailed('full', 'zip_failed');
    T::same(['backup', 'error', 'offen'], $state('backup.failed:full'), 'backup.failed:<typ> error');
    T::same('{"type":"full","error_code":"zip_failed"}', $f->row('backup.failed:full')->context_json, 'Kontext: Typ und Fehlercode');
    $s->backupCreated('backup_x', 'database');
    T::same(true, $open('backup.failed:full'), 'Sicherung eines anderen Typs entwarnt nicht');
    $s->backupCreated('backup_x');
    T::same(true, $open('backup.failed:full'), 'ohne Typ (alter Aufruf) keine Entwarnung');
    $s->backupCreated('backup_x', 'full');
    T::same(false, $open('backup.failed:full'), 'nächste Sicherung des Typs entwarnt');

    $s->offsiteFailed('backup_2026-12-07_full', 'Zugang verweigert: secret_key=abc');
    T::same(['offsite', 'error', 'offen'], $state('offsite.failed'), 'offsite.failed error');
    T::check(!str_contains($f->row('offsite.failed')->context_json . $f->row('offsite.failed')->message, 'abc'), 'Fehlertext des Ziels nicht im Alarm');
    $s->offsiteUploaded('backup_2026-12-07_full', 1024);
    T::same(false, $open('offsite.failed'), 'Upload entwarnt');

    $s->coreUpdateChecked(['update_available' => true, 'critical' => true, 'latest_version' => '4.3.1', 'current_version' => '4.3.0']);
    T::same(['update', 'critical', 'offen'], $state('update.critical'), 'update.critical critical');
    T::same('Kritisches Core-Update 4.3.1 verfügbar', $f->row('update.critical')->title, 'Titel mit Version');
    $s->coreUpdateChecked('kein Array');
    T::same(true, $open('update.critical'), 'kein Array: nichts');
    $s->coreUpdateChecked(['update_available' => true, 'critical' => false, 'latest_version' => '4.3.2']);
    T::same(false, $open('update.critical'), 'nicht mehr kritisch: entwarnt');
    $s->coreUpdateChecked(['update_available' => true, 'critical' => true, 'latest_version' => '<script>', 'current_version' => 'v4.3.0']);
    T::same('{"latest_version":"unbekannt","current_version":"4.3.0"}', $f->row('update.critical')->context_json, 'Versionen geprüft');
    $s->coreUpdateChecked(['update_available' => false, 'critical' => true]);
    T::same(false, $open('update.critical'), 'installiert ≥ angeboten: entwarnt');

    $s->updateInstallFailed('updates.install.failed', 'plugin');
    T::same(['update', 'error', 'offen'], $state('update.failed'), 'update.failed error');
    T::same('{"type":"plugin","action":"updates.install.failed"}', $f->row('update.failed')->context_json, 'Kontext: Typ und Aktion');
    $s->updateInstalled('plugin', 'demo', '1.2.0');
    T::same(false, $open('update.failed'), 'nächste Installation entwarnt');

    $s->schemaUpdateFailed(PDOException::class);
    T::same(['schema', 'critical', 'offen'], $state('schema.failed'), 'schema.failed critical');
    T::same('{"exception":"PDOException"}', $f->row('schema.failed')->context_json, 'Kontext: Klasse');
    $s->schemaUpdated('27', '28');
    T::same(false, $open('schema.failed'), 'erfolgreicher Lauf entwarnt');

    $s->webhookEndpointDisabled(3, '20 Fehlschläge in Folge.');
    T::same(['webhook', 'warning', 'offen'], $state('webhook.endpoint_disabled:3'), 'webhook.endpoint_disabled:<id> warning');
    T::same('{"endpoint_id":3,"reason":"20 Fehlschläge in Folge."}', $f->row('webhook.endpoint_disabled:3')->context_json, 'Kontext: ID und Grund');
    $s->webhookEndpointDisabled(0, 'x');
    $s->webhookEndpointDisabled('abc', 'x');
    T::same(0, (int) $f->db->get_var("SELECT COUNT(*) FROM cms_alert_state WHERE alert_key = 'webhook.endpoint_disabled:0'"), 'ungültige ID: nichts');
    $s->webhookEndpointBack(4);
    T::same(true, $open('webhook.endpoint_disabled:3'), 'anderer Empfänger entwarnt nicht');
    $s->webhookEndpointBack(3);
    T::same(false, $open('webhook.endpoint_disabled:3'), 'wieder aktiv: entwarnt');
});

T::run('Quellen mit Ereignis: ohne alert_state und ohne Dienst', static function (): void {
    $db = MariaDbTestDatabase::create('+00:00');
    $db->execute(CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4')['settings']);
    $f = new AlertFixture($db);
    $ticks = 0;
    $f->service = new AlertService($db, new AlertSettings($db), [$f->notice, $f->mail], static function () use (&$ticks): int {
        ++$ticks;

        return gmmktime(10, 0, 0, 12, 7, 2026);
    }, static function (): void {
    });
    T::same(false, $f->service->available(), 'available(): Tabelle fehlt');
    $s = new EventSources(static fn (): AlertService => $f->service);
    $s->cronRunFinished('daily', false);
    $s->cronRunFinished('daily', true);
    $s->schemaUpdateFailed(PDOException::class);
    T::same([[], []], [$f->notice->deliveries, $f->mail->deliveries], 'vor dem Datenbank-Update: nichts zugestellt');
    T::same(0, $ticks, 'raise() gar nicht erst versucht (sonst Fehler im Protokoll bei jedem Cron-Lauf)');
    $db->execute(CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4')['alert_state']);
    T::same(true, $f->service->available(), 'available(): Tabelle da');
    $s->cronRunFinished('daily', false);
    T::same(['raised:cron.failed:daily'], $f->mail->keys(), 'danach zugestellt');
    $throwing = new EventSources(static fn (): AlertService => throw new RuntimeException('kaputt'));
    $throwing->schemaUpdateFailed(PDOException::class);
    T::check(true, 'Dienst wirft: kein Wurf');
});

T::run('Quellen Ende zu Ende: Webhook-Empfänger abgeschaltet und wieder aktiv', static function (): void {
    $db = alertDatabase();
    $queries = CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
    $db->execute($queries['webhook_endpoints']);
    $db->execute($queries['webhook_deliveries']);
    $db->execute("INSERT INTO cms_webhook_endpoints (name, url, events_json, secret_encrypted, is_active, consecutive_failures, created_by, created_at, updated_at)
                  VALUES ('Chat', 'https://hooks.example.org/in', ?, 'geheim', 1, ?, 1, NOW(), NOW() - INTERVAL 2 DAY)", [json_encode(['user.registered']), WebhookService::MAX_CONSECUTIVE_FAILURES - 1]);
    $webhooks = new WebhookService($db, static fn (string $p): string => $p, static fn (string $v): string => $v, static fn (string $url, array $headers, string $body): array => ['success' => false, 'status' => 500, 'error' => 'HTTP 500']);
    $f = new AlertFixture($db);
    $instance = new ReflectionProperty(AlertService::class, 'instance');
    $instance->setValue(null, $f->service);
    try {
        T::check(Hooks::getCallbacks('cms_webhook_endpoint_disabled', 'action') !== [], 'Listener registriert (AlertHooks)');
        T::same(1, $webhooks->dispatch('user.registered', ['id' => 7]), 'eine Zustellung angelegt');
        $id = (int) $db->get_var('SELECT id FROM cms_webhook_deliveries');
        $webhooks->deliver($id);
        $endpointId = (int) $db->get_var('SELECT id FROM cms_webhook_endpoints');
        T::same(0, (int) $db->get_var('SELECT is_active FROM cms_webhook_endpoints'), 'Empfänger abgeschaltet');
        $row = $f->row('webhook.endpoint_disabled:' . $endpointId);
        T::same(['webhook', 'warning', null], $row === null ? [] : [$row->source, $row->severity, $row->resolved_at], 'Alarm aus dem echten Abschalten');
        T::same(['raised:webhook.endpoint_disabled:' . $endpointId], $f->notice->keys(), 'Admin-Hinweis zugestellt');
        $webhooks->updateEndpoint($endpointId, 'Chat', 'https://hooks.example.org/in', ['user.registered'], false);
        T::same(null, $f->row('webhook.endpoint_disabled:' . $endpointId)->resolved_at, 'von Hand deaktiviert: bleibt offen');
        $webhooks->updateEndpoint($endpointId, 'Chat', 'https://hooks.example.org/in', ['user.registered'], true);
        T::check($f->row('webhook.endpoint_disabled:' . $endpointId)->resolved_at !== null, 'wieder eingeschaltet: entwarnt');

        $f->service->raise(new Alert('webhook.endpoint_disabled:' . $endpointId, 'webhook', 'warning', 'Webhook-Empfänger abgeschaltet', ''));
        $f->service->raise(new Alert('webhook.endpoint_disabled:' . ($endpointId + 100), 'webhook', 'warning', 'Webhook-Empfänger abgeschaltet', ''));
        T::same(false, $webhooks->deleteEndpoint($endpointId + 100), 'unbekannter Empfänger: nichts gelöscht');
        T::same(null, $f->row('webhook.endpoint_disabled:' . ($endpointId + 100))->resolved_at, 'und nichts entwarnt');
        T::same(true, $webhooks->deleteEndpoint($endpointId), 'gelöscht');
        T::check($f->row('webhook.endpoint_disabled:' . $endpointId)->resolved_at !== null, 'gelöschter Empfänger: entwarnt');
    } finally {
        $instance->setValue(null, null);
    }
});

T::run('Audit 4.3 ALERT-03: sofortige Webhook-Zustellung schaltet Empfänger ab, Alarm kommt an', static function (): void {
    $db = alertDatabase();
    $queries = CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4');
    $db->execute($queries['webhook_endpoints']);
    $db->execute($queries['webhook_deliveries']);
    $endpoint = static function (int $failures) use ($db): int {
        $db->execute("INSERT INTO cms_webhook_endpoints (name, url, events_json, secret_encrypted, is_active, consecutive_failures, created_by, created_at, updated_at)
                      VALUES ('Chat', 'https://hooks.example.org/in', ?, 'geheim', 1, ?, 1, NOW(), NOW() - INTERVAL 2 DAY)", [json_encode(['alert.raised']), $failures]);

        return (int) $db->get_var('SELECT MAX(id) FROM cms_webhook_endpoints');
    };
    $status = 410;
    $webhooks = new WebhookService($db, static fn (string $p): string => $p, static fn (string $v): string => $v, static function (string $url, array $headers, string $body) use (&$status): array {
        return ['success' => false, 'status' => $status, 'error' => 'HTTP ' . $status];
    });
    $webhook = new WebhookChannel(
        static fn (string $event, array $payload): int => $webhooks->dispatch($event, $payload),
        static function (float $budget) use ($webhooks): void {
            $webhooks->deliverDue(20, $budget);
        },
        static fn (): bool => true,
        static function () use ($webhooks): bool {
            foreach ($webhooks->endpoints() as $endpoint) {
                if ($endpoint['is_active'] && in_array('alert.raised', $endpoint['events'], true)) {
                    return true;
                }
            }

            return false;
        },
        'https://cms.example.test',
        '4.3.2'
    );
    $f = new AlertFixture($db);
    $f->service = $f->service([$f->notice, $webhook]);
    $instance = new ReflectionProperty(AlertService::class, 'instance');
    $instance->setValue(null, $f->service);
    $state = static function (int $id) use ($f): array {
        $row = $f->row('webhook.endpoint_disabled:' . $id);

        return $row === null ? [] : [$row->source, $row->severity, $row->resolved_at];
    };
    try {
        T::check(Hooks::getCallbacks('cms_webhook_endpoint_disabled', 'action') !== [], 'Listener registriert (AlertHooks)');
        $gone = $endpoint(0);
        T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('disk.low', 'system', 'critical', 'Speicher fast voll', '')), 'critical-Alarm zugestellt');
        T::same([0, 'Empfänger meldet 410 Gone.'], [(int) $db->get_var('SELECT is_active FROM cms_webhook_endpoints WHERE id = ?', [$gone]), (string) $db->get_var('SELECT disabled_reason FROM cms_webhook_endpoints WHERE id = ?', [$gone])], '410: Empfänger bei der sofortigen Zustellung abgeschaltet');
        T::same(['webhook', 'warning', null], $state($gone), '410: Alarm trotz Abschaltung im critical-Alarm');
        T::same(['raised:disk.low', 'raised:webhook.endpoint_disabled:' . $gone], $f->notice->keys(), '410: Admin-Hinweis für beide Alarme');

        $status = 500;
        $failing = $endpoint(WebhookService::MAX_CONSECUTIVE_FAILURES - 1);
        T::same(AlertOutcome::Delivered, $f->raise('update.critical', 'critical', 'update'), 'zweiter critical-Alarm zugestellt');
        T::same('20 Fehlschläge in Folge.', (string) $db->get_var('SELECT disabled_reason FROM cms_webhook_endpoints WHERE id = ?', [$failing]), '20. Fehlschlag: Empfänger abgeschaltet');
        T::same(['webhook', 'warning', null], $state($failing), '20. Fehlschlag: Alarm kommt an');
    } finally {
        $instance->setValue(null, null);
    }

    // Bündelung: eine sofortige Zustellung je Alarm bzw. je Lauf von flushSuppressed().
    $now = [];
    $counting = new WebhookChannel(
        static fn (string $event, array $payload): int => 1,
        static function (float $budget) use (&$now): void {
            $now[] = $budget;
        },
        static fn (): bool => true,
        static fn (): bool => true,
        'https://cms.example.test',
        '4.3.2'
    );
    $g = new AlertFixture(alertDatabase());
    $g->service = $g->service([$counting]);
    $g->raise('disk.low', 'critical', 'system');
    $g->raise('schema.failed', 'critical', 'schema');
    T::same([5.0, 5.0], $now, 'je critical-Alarm eine sofortige Zustellung nach dem Alarm');
    $g->minutes(1);
    $g->raise('disk.low', 'critical', 'system');
    $g->raise('schema.failed', 'critical', 'schema');
    T::same([5.0, 5.0], $now, 'Wiederholung im Cooldown: nichts');
    $g->minutes(30);
    $now = [];
    T::same(2, $g->service->flushSuppressed(), 'zwei Zusammenfassungen');
    T::same([5.0], $now, 'eine sofortige Zustellung je Lauf');

    // Eine werfende Aufgabe ändert das Ergebnis nicht, bleibt nicht im Puffer und wird protokolliert.
    // Die Suite läuft mit LOG_LEVEL emergency; für diesen Teil schreibt der Logger ab `error` in einen eigenen Ordner.
    $logger = CMS\Logger::instance();
    $logPath = new ReflectionProperty(CMS\Logger::class, 'logPath');
    $minLevel = new ReflectionProperty(CMS\Logger::class, 'minLevel');
    $previous = [$logPath->getValue($logger), $minLevel->getValue($logger)];
    $logDir = sys_get_temp_dir() . '/cms-alerting-log-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '/';
    mkdir($logDir);
    $logPath->setValue($logger, $logDir);
    $minLevel->setValue($logger, 'error');
    $alertsLog = static fn (): string => (string) @file_get_contents($logDir . 'alerts-' . date('Y-m-d') . '.log');
    try {
        $ran = 0;
        $h = new AlertFixture(alertDatabase());
        $h->notice->onDeliver = static function () use (&$ran): void {
            AlertService::afterDispatch('test.throws', static function () use (&$ran): void {
                $ran++;
                throw new RuntimeException('kaputt-geheim');
            });
        };
        T::same(AlertOutcome::Delivered, $h->raise('cron.stale', 'error'), 'werfende Aufgabe: weiter Delivered');
        T::same(1, $ran, 'Aufgabe lief nach dem Alarm');
        $log = $alertsLog();
        T::check(str_contains($log, '[ERROR] [alerts] Nachgelagerte Aufgabe test.throws ist gescheitert (RuntimeException).'), 'werfende Aufgabe: Eintrag im Kanal alerts mit Aufgabe und Ausnahmeklasse');
        T::same(1, substr_count($log, 'Nachgelagerte Aufgabe'), 'genau ein Eintrag');
        T::check(!str_contains($log, 'kaputt-geheim'), 'Ausnahmemeldung nicht im Log');
        $h->notice->onDeliver = null;
        T::same(AlertOutcome::Delivered, $h->raise('cron.failed:daily', 'error'), 'nächster Alarm normal');
        T::same(1, $ran, 'Puffer leer: Aufgabe nicht noch einmal');
        T::same(1, substr_count($alertsLog(), 'Nachgelagerte Aufgabe'), 'kein weiterer Eintrag');
        AlertService::afterDispatch('test.now', static function () use (&$ran): void {
            $ran += 10;
            throw new LogicException('kaputt-geheim');
        });
        T::same(11, $ran, 'ohne laufenden Alarm: sofort ausgeführt, wirft nicht');
        T::check(str_contains($alertsLog(), 'Nachgelagerte Aufgabe test.now ist gescheitert (LogicException).'), 'ohne laufenden Alarm: ebenfalls protokolliert');
        T::check(!str_contains($alertsLog(), 'kaputt-geheim'), 'auch dort ohne Ausnahmemeldung');
    } finally {
        $logPath->setValue($logger, $previous[0]);
        $minLevel->setValue($logger, $previous[1]);
        array_map('unlink', glob($logDir . '*') ?: []);
        @rmdir($logDir);
    }
});

T::run('Sicherheits-Scan über den AlertService', static function (): void {
    $f = new AlertFixture(alertDatabase(), ['monitor_email_notifications_enabled' => '1', 'security_email_notifications_enabled' => '1', 'monitor_alert_email' => 'ops@example.org']);
    $scanner = (new ReflectionClass(SecurityAlertService::class))->newInstanceWithoutConstructor();
    $audit = [];
    $auditor = static function (string $action, string $description, array $metadata, string $severity) use (&$audit): void {
        $audit[] = [$action, $metadata, $severity];
    };
    $config = ['enabled' => true, 'pipeline_enabled' => true, 'recipient' => 'ops@example.org', 'bruteforce_threshold' => 15, 'antispam_threshold' => 10, 'firewall_threshold' => 10, 'window_minutes' => 60];
    $snapshot = static fn (int $brute, int $spam, int $fw): array => [
        'window_minutes' => 60,
        'bruteforce' => ['count' => $brute, 'samples' => [['ip' => '203.0.113.0', 'hits' => $brute, 'last_event' => '2026-12-07 09:59:00']]],
        'antispam' => ['count' => $spam, 'reason_counts' => ['honeypot' => $spam], 'samples' => [['ip' => '198.51.100.0', 'reason' => 'honeypot', 'source' => 'comments', 'path' => '/kontakt', 'last_event' => '2026-12-07 09:58:00']]],
        'firewall' => ['count' => $fw, 'samples' => [['ip' => '2001:db8::', 'action' => 'blocked', 'rule' => 'sqli#1', 'path' => '/wp-login.php', 'last_event' => '2026-12-07 09:57:00']]],
    ];

    $summary = $scanner->reportSnapshot($snapshot(30, 2, 10), $config, $f->service, $auditor);
    T::same([true, ['bruteforce', 'firewall'], ['bruteforce', 'firewall'], [], []], [$summary['success'], $summary['alerts_triggered'], $summary['alerts_sent'], $summary['alerts_suppressed'], $summary['alerts_rejected']], 'Schwelle erreicht (auch genau gleich): gemeldet und zugestellt');
    T::same('Security-Alarm ausgelöst.', $summary['message'], 'Meldung');
    $row = $f->row('security.bruteforce');
    T::same(['security', 'warning', 'Login-Brute-Force'], [$row->source, $row->severity, $row->title], 'security.<art>: Quelle, Schwere, Titel wie in der Übernahme');
    T::same('{"count":30,"threshold":15,"window_minutes":60}', $row->context_json, 'Kontext: Treffer, Schwelle, Fenster');
    T::check(str_starts_with($row->message, 'Login-Brute-Force: 30 Treffer in 60 Minuten (Schwelle 15).'), 'Text: Treffer, Fenster, Schwelle');
    T::check(str_contains($f->row('security.firewall')->message, '- Beispiel · blocked · sqli#1 · /wp-login.php'), 'Text: Beispiele');
    $texts = $row->message . $f->row('security.firewall')->message;
    foreach (['203.0.113', '2001:db8'] as $ip) {
        T::check(!str_contains($texts, $ip), 'keine (auch gekürzte) IP-Adresse: ' . $ip);
    }
    T::check(str_contains($row->message, '- eine Adresse · 30 Versuche · zuletzt 2026-12-07 09:59:00'), 'Brute-Force-Beispiel ohne Adresse');
    T::check(!str_contains($texts, '[entfernt]'), 'nichts musste der Redactor entfernen');
    T::same(null, $f->row('security.antispam'), 'unter der Schwelle: kein Alarm');
    T::same([['security.alerts.sent', ['types' => ['bruteforce', 'firewall'], 'window_minutes' => 60], 'warning']], $audit, 'Audit-Alias security.alerts.sent');
    T::same(['raised:security.bruteforce', 'raised:security.firewall'], $f->mail->keys(), 'Mail je Art');

    $f->minutes(60);
    $summary = $scanner->reportSnapshot($snapshot(40, 2, 11), $config, $f->service, $auditor);
    T::same([[], ['bruteforce', 'firewall']], [$summary['alerts_sent'], $summary['alerts_suppressed']], 'nächster Scan im Cooldown (180 min): nur gezählt');
    T::same('Schwellenwert überschritten; Meldung im Cooldown nur gezählt.', $summary['message'], 'Meldung im Cooldown');
    T::same(1, count($audit), 'kein weiteres Audit');

    $f->minutes(60);
    $scanner->reportSnapshot($snapshot(3, 2, 11), $config, $f->service, $auditor);
    T::check($f->row('security.bruteforce')->resolved_at !== null, 'Fenster ohne Überschreitung: entwarnt');
    T::same(null, $f->row('security.firewall')->resolved_at, 'andere Art bleibt offen');
    T::same(2, count($f->mail->deliveries), 'Entwarnung einer Warnung ohne Mail');
    $f->minutes(30);
    $summary = $scanner->reportSnapshot($snapshot(16, 2, 11), $config, $f->service, $auditor);
    T::same(['bruteforce'], array_values(array_intersect($summary['alerts_suppressed'], ['bruteforce'])), 'neue Phase im Cooldown: Flatterschutz');
    $f->minutes(61);
    $summary = $scanner->reportSnapshot($snapshot(16, 2, 11), $config, $f->service, $auditor);
    T::same(['bruteforce', 'firewall'], $summary['alerts_sent'], 'nach dem Cooldown wieder zugestellt');

    $f->db->execute('ALTER TABLE cms_alert_state DROP COLUMN suppressed_count');
    $summary = $scanner->reportSnapshot($snapshot(30, 2, 0), $config, $f->service, $auditor);
    T::same([false, ['bruteforce'], 'Security-Alarm konnte nicht gemeldet werden.'], [$summary['success'], $summary['alerts_rejected'], $summary['message']], 'Fehler im AlertService: abgelehnt');
    T::same(['security.alerts.send_failed', ['types' => ['bruteforce'], 'window_minutes' => 60], 'error'], end($audit), 'Audit-Alias security.alerts.send_failed');

    $fresh = new AlertFixture(MariaDbTestDatabase::create('+00:00'));
    $summary = $scanner->reportSnapshot($snapshot(30, 30, 30), $config, $fresh->service, $auditor);
    T::same([false, [], 'Alarme sind erst nach dem Datenbank-Update verfügbar.'], [$summary['success'], $summary['alerts_triggered'], $summary['message']], 'ohne alert_state: nichts gemeldet');
});

T::run('Audit 4.3 ALERT-04: Security-Alarmierung mit mehreren Empfängern aktiv', static function (): void {
    $db = alertDatabase();
    $scanner = (new ReflectionClass(SecurityAlertService::class))->newInstanceWithoutConstructor();
    foreach (['db' => $db, 'prefix' => 'cms_', 'logger' => CMS\Logger::instance()->withChannel('security.alerts')] as $name => $value) {
        (new ReflectionProperty(SecurityAlertService::class, $name))->setValue($scanner, $value);
    }
    $config = static function (array $values) use ($db, $scanner): array {
        foreach ($values as $name => $value) {
            $db->execute('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', [$name, $value]);
        }

        return (new ReflectionMethod(SecurityAlertService::class, 'getConfiguration'))->invoke($scanner);
    };
    $config(['monitor_email_notifications_enabled' => '1', 'security_email_notifications_enabled' => '1']);
    $cases = [
        'ops@example.org' => [true, 'eine Adresse'],
        'ops@example.org, team@example.org' => [true, 'zwei Adressen wie gespeichert: aktiv'],
        'a@example.org; b@example.org c@example.org' => [true, 'Semikolon und Leerzeichen'],
        'kaputt' => [false, 'ungültige Adresse: inaktiv'],
        '' => [false, 'ohne Empfänger: inaktiv'],
        'kaputt, ops@example.org' => [true, 'Altwert: wie der Mail-Kanal an die gültige Adresse'],
    ];
    foreach ($cases as $recipient => [$enabled, $label]) {
        $c = $config(['monitor_alert_email' => $recipient]);
        T::same($enabled, $c['enabled'], $label);
        T::same(MailChannel::recipients(new AlertSettings(null, ['monitor_alert_email' => $recipient])) !== [], $c['enabled'], 'wie der Mail-Kanal: ' . json_encode($recipient));
    }
    $c = $config(['monitor_alert_email' => 'ops@example.org, team@example.org']);
    T::same('ops@example.org, team@example.org', $c['recipient'], 'roher Empfänger bleibt');
    T::same(false, $config(['security_email_notifications_enabled' => '0'])['enabled'], 'ohne Security-Schalter inaktiv');
});

T::run('Prüfer cron.stale: Grenze, Intervall, nie gelaufen, Entwarnung', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $lastRun = 0;
    $interval = 3600;
    $check = new CronStaleCheck(static function () use (&$lastRun): int {
        return $lastRun;
    }, static function () use (&$interval): int {
        return $interval;
    }, fn (): int => $f->time);
    T::same(['cron.stale' => 'skipped'], $check->run($f->service), 'Cron lief nie: nichts');
    T::same(null, $f->row('cron.stale'), 'keine Zeile');
    $lastRun = $f->time - 7200;
    T::same(['cron.stale' => 'resolved'], $check->run($f->service), 'genau 2 h: noch kein Alarm');
    $lastRun = $f->time - 7201;
    T::same(['cron.stale' => 'raised'], $check->run($f->service), 'über 2 h: Alarm');
    $row = $f->row('cron.stale');
    T::same(['cron', 'error', 'Cron läuft nicht'], [$row->source, $row->severity, $row->title], 'cron.stale error');
    T::same(json_encode(['last_run_at' => gmdate('Y-m-d H:i:s', $f->time - 7201), 'age_minutes' => 120, 'threshold_minutes' => 120]), $row->context_json, 'Kontext: letzter Lauf (UTC), Alter, Grenze');
    T::check(str_contains($row->message, 'Seit 120 Minuten kein Cron-Lauf'), 'Text mit Alter');
    T::same(['raised:cron.stale'], $f->mail->keys(), 'Mail (error, direkt)');
    $interval = 3 * 3600;
    T::same(['cron.stale' => 'resolved'], $check->run($f->service), 'Zeitplan alle 3 h: Grenze 6 h');
    $lastRun = $f->time - 4 * 3600;
    T::same(['cron.stale' => 'resolved'], $check->run($f->service), 'vier Stunden bei 3-h-Zeitplan: noch kein Alarm (doppeltes Intervall)');
    $lastRun = $f->time - 6 * 3600 - 1;
    T::same(['cron.stale' => 'raised'], $check->run($f->service), 'über 6 h: Alarm');
    (new EventSources(static fn (): AlertService => $f->service))->cronRunFinished('mail-queue', true);
    T::check($f->row('cron.stale')->resolved_at !== null, 'jeder Cron-Lauf entwarnt (auch eine andere Task)');
    T::same('resolved:cron.stale', end($f->mail->deliveries)->kind . ':' . end($f->mail->deliveries)->alert->key, 'Entwarnungsmail (error)');
});

T::run('Prüfer backup.stale: nur mit Sicherung, Grenze, Einstellung, Entwarnung', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $latest = 0;
    $values = [];
    $check = new BackupStaleCheck(static function () use (&$latest): int {
        return $latest;
    }, new AlertSettings(null, $values), fn (): int => $f->time);
    T::same(['backup.stale' => 'skipped'], $check->run($f->service), 'keine Sicherung: nichts (nicht eingerichtet)');
    $latest = $f->time - 26 * 3600;
    T::same(['backup.stale' => 'resolved'], $check->run($f->service), 'genau 26 h: kein Alarm');
    $latest = $f->time - 26 * 3600 - 1;
    T::same(['backup.stale' => 'raised'], $check->run($f->service), 'über 26 h: Alarm');
    $row = $f->row('backup.stale');
    T::same(['backup', 'warning', 'Letzte Sicherung zu alt'], [$row->source, $row->severity, $row->title], 'backup.stale warning');
    T::same(json_encode(['last_backup_at' => gmdate('Y-m-d H:i:s', $latest), 'age_hours' => 26, 'max_age_hours' => 26]), $row->context_json, 'Kontext');
    $loose = new BackupStaleCheck(static fn (): int => $latest, new AlertSettings(null, ['alerts.backup_max_age_hours' => '48']), fn (): int => $f->time);
    T::same(['backup.stale' => 'resolved'], $loose->run($f->service), 'Grenze 48 h: entwarnt');
    $check->run($f->service);
    T::same(null, $f->row('backup.stale')->resolved_at, 'wieder gemeldet');
    (new EventSources(static fn (): AlertService => $f->service))->backupCreated('backup_x', 'database');
    T::check($f->row('backup.stale')->resolved_at !== null, 'neue Sicherung entwarnt sofort');
});

T::run('Prüfer backup.stale mit Zeitplan: je Plan, nie gelaufen, Entwarnung, Prüfung', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $plans = ['full' => ['overdue' => true, 'due_at' => $f->time - 30000, 'latest' => 0]];
    $check = new BackupStaleCheck(static fn (): int => $f->time - 90 * 86400, new AlertSettings(null, []), fn (): int => $f->time, static function () use (&$plans): array {
        return $plans;
    });
    $f->raise('backup.stale', 'warning', 'backup');
    T::same(['backup.stale:full' => 'raised'], $check->run($f->service), 'nur der Plan zählt, auch ohne jede Sicherung');
    T::check($f->row('backup.stale')->resolved_at !== null, 'die feste Grenze gilt nicht mehr');
    T::check(str_contains($f->row('backup.stale:full')->message, 'Bisher gibt es noch keine.'), 'Text nennt „noch keine“', $f->row('backup.stale:full')->message);
    $sources = new EventSources(static fn (): AlertService => $f->service);
    $sources->backupCreated('x', 'database');
    T::same(null, $f->row('backup.stale:full')->resolved_at, 'Datenbanksicherung entwarnt den Vollplan nicht');
    $sources->backupCreated('x', 'full');
    T::check($f->row('backup.stale:full')->resolved_at !== null, 'Vollsicherung entwarnt sofort');
    $check->run($f->service);
    $plans = [];
    T::same(['backup.stale' => 'raised'], $check->run($f->service), 'Plan aus: wieder feste Grenze');
    T::check($f->row('backup.stale:full')->resolved_at !== null, 'Alarm des ausgeschalteten Plans ist entwarnt');
    $sources->backupVerified('x', false);
    T::same('error', $f->row('backup.verify_failed')->severity, 'gescheiterte Prüfung meldet');
    $sources->backupVerified('x', true);
    T::check($f->row('backup.verify_failed')->resolved_at !== null, 'bestandene Prüfung entwarnt');
});

T::run('Prüfer Mail-Warteschlange: hängend und vergiftet', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $check = new MailQueueCheck($db, new AlertSettings(null, []));
    $db->execute('DROP TABLE IF EXISTS cms_mail_queue');
    T::same(['mail.queue_stale' => 'skipped', 'mail.queue_poisoned' => 'skipped'], $check->run($f->service), 'ohne Tabelle: nichts');
    $db->execute(CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4')['mail_queue']);
    $insert = static function (string $status, ?string $available, string $created = 'NOW()', ?string $category = null, string $updated = 'NOW()') use ($db): void {
        $db->execute("INSERT INTO cms_mail_queue (recipient, subject, body, status, available_at, error_category, created_at, updated_at)
                      VALUES ('a@example.org', 'S', 'B', ?, " . ($available ?? 'NULL') . ", ?, {$created}, {$updated})", [$status, $category]);
    };
    $insert('pending', 'NOW() - INTERVAL 29 MINUTE');
    $insert('pending', 'NOW() + INTERVAL 2 HOUR', 'NOW() - INTERVAL 3 HOUR');
    $insert('sent', 'NOW() - INTERVAL 5 HOUR');
    $insert('failed', 'NULL', 'NOW()', 'stale_lock', 'NOW() - INTERVAL 8 DAY');
    $insert('failed', 'NULL', 'NOW()', 'smtp');
    T::same(['mail.queue_stale' => 'resolved', 'mail.queue_poisoned' => 'resolved'], $check->run($f->service), 'nichts über der Grenze: entwarnt');
    $insert('pending', 'NOW() - INTERVAL 31 MINUTE');
    $insert('pending', null, 'NOW() - INTERVAL 45 MINUTE');
    T::same(['mail.queue_stale' => 'raised', 'mail.queue_poisoned' => 'resolved'], $check->run($f->service), 'seit über 30 min fällig: Alarm');
    $row = $f->row('mail.queue_stale');
    T::same(['mail_queue', 'error', 'Mail-Warteschlange hängt'], [$row->source, $row->severity, $row->title], 'mail.queue_stale error, Quelle mail_queue');
    T::same(['due' => 2, 'age_minutes' => 45, 'threshold_minutes' => 30], json_decode($row->context_json, true), 'zwei fällige (ohne available_at zählt created_at), älteste 45 min');
    $tight = new MailQueueCheck($db, new AlertSettings(null, ['alerts.mail_queue_max_age_minutes' => '60']));
    T::same('resolved', $tight->run($f->service)['mail.queue_stale'], 'Grenze 60 min: entwarnt');
    $insert('failed', 'NULL', 'NOW()', 'stale_lock', 'NOW() - INTERVAL 6 DAY');
    T::same('raised', $check->run($f->service)['mail.queue_poisoned'], 'aufgegebener Eintrag der letzten 7 Tage: Alarm');
    $row = $f->row('mail.queue_poisoned');
    T::same(['mail_queue', 'warning', ['count' => 1, 'window_days' => 7]], [$row->source, $row->severity, json_decode($row->context_json, true)], 'nur der Eintrag im Fenster, nur stale_lock');
    $db->execute("DELETE FROM cms_mail_queue WHERE error_category = 'stale_lock'");
    $db->execute("UPDATE cms_mail_queue SET status = 'sent' WHERE status = 'pending'");
    T::same(['mail.queue_stale' => 'resolved', 'mail.queue_poisoned' => 'resolved'], $check->run($f->service), 'abgearbeitet: beide entwarnt');
    T::check($f->row('mail.queue_stale')->resolved_at !== null && $f->row('mail.queue_poisoned')->resolved_at !== null, 'Zeilen entwarnt');
});

T::run('Prüfer disk.low: Grenzen, knapperes Volume, Eskalation', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $volumes = [];
    $check = new DiskSpaceCheck(static function () use (&$volumes): array {
        return $volumes;
    });
    $gb = 1073741824;
    $volumes = ['cms' => false, 'backups' => null];
    T::same(['disk.low' => 'skipped'], $check->run($f->service), 'nicht lesbar: nichts');
    $volumes = ['cms' => 2.0 * $gb];
    T::same(['disk.low' => 'resolved'], $check->run($f->service), 'genau 2 GB (float wie disk_free_space()): kein Alarm');
    $volumes = ['cms' => 5 * $gb, 'backups' => 2 * $gb - 1];
    T::same(['disk.low' => 'raised'], $check->run($f->service), 'Backup-Volume unter 2 GB: Alarm');
    $row = $f->row('disk.low');
    T::same(['system', 'warning', ['volume' => 'backups', 'free_bytes' => 2 * $gb - 1, 'threshold_bytes' => 2 * $gb]], [$row->source, $row->severity, json_decode($row->context_json, true)], 'warning, knapperes Volume');
    T::check(str_contains($row->message, '„backups“') && str_contains($row->message, '(Grenze 2,0 GB)'), 'Text mit Volume und Grenze');
    $volumes = ['cms' => $gb, 'backups' => false];
    $check->run($f->service);
    T::same('warning', $f->row('disk.low')->severity, 'genau 1 GB: noch warning');
    $volumes = ['cms' => $gb - 1, 'backups' => 3 * $gb];
    $check->run($f->service);
    T::same(['critical', 1024 ** 3], [$f->row('disk.low')->severity, json_decode($f->row('disk.low')->context_json, true)['threshold_bytes']], 'unter 1 GB: critical');
    T::same(['raised:disk.low', 'raised:disk.low'], $f->mail->keys(), 'Eskalation sofort zugestellt (1 GB im Cooldown nur gezählt)');
    $volumes = ['cms' => 10 * $gb];
    $check->run($f->service);
    T::check($f->row('disk.low')->resolved_at !== null, 'genug frei: entwarnt');
});

T::run('Audit 4.3 OPS-07: Prüfer ops.lock_overdue: Grenze, Faktor, Entwarnung, Abschalten', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $holders = [];
    $pct = 200;
    $check = new LockOverdueCheck(static function () use (&$holders): ?array {
        return $holders;
    }, static function () use (&$pct): int {
        return $pct;
    }, fn (): int => $f->time);
    $holder = static fn (string $name, int $ttl, int $startedAt): array => ['name' => $name, 'source' => 'cron:cli', 'pid' => 4711, 'host' => 'web1', 'started_at' => $startedAt, 'ttl_seconds' => $ttl, 'overdue' => true, 'legacy' => false];
    T::same('locks', $check->name(), 'Kurzname locks');

    $holders = null;
    T::same(['ops.lock_overdue' => 'skipped'], $check->run($f->service), 'Sperrverzeichnis nicht lesbar: übersprungen');
    $holders = [];
    T::same(['ops.lock_overdue' => 'resolved'], $check->run($f->service), 'keine Sperre gehalten');
    $holders = [$holder('backup', 7200, $f->time - 14400)];
    T::same(['ops.lock_overdue' => 'resolved'], $check->run($f->service), 'genau 200 %: noch nicht überfällig');
    T::same(null, $f->row('ops.lock_overdue:backup'), 'kein Alarm');
    $holders = [$holder('backup', 7200, $f->time - 14401), $holder('cron', 3600, 0)];
    T::same(['ops.lock_overdue:backup' => 'raised'], $check->run($f->service), 'über 200 %: Alarm; Sperre ohne Startzeit (4.2) zählt nicht');
    $row = $f->row('ops.lock_overdue:backup');
    $context = json_decode((string) $row->context_json, true);
    T::same(['system', 'warning', 'Sperre „backup“ überfällig'], [$row->source, $row->severity, $row->title], 'warning, Quelle system, Titel');
    T::same(['backup', 4711, 'web1', 240, 120, 240], [$context['lock'] ?? null, $context['pid'] ?? null, $context['host'] ?? null, $context['held_minutes'] ?? null, $context['ttl_minutes'] ?? null, $context['threshold_minutes'] ?? null], 'Kontext: Name, PID, Host, Minuten');
    T::check(str_contains($row->message, 'Sperren werden nie nach Zeit gebrochen') && str_contains($row->message, 'php CMS/cli.php check'), 'Text: nie gebrochen, Hinweis auf check', $row->message);
    T::same(['raised:ops.lock_overdue:backup'], $f->mail->keys(), 'Mail versandt');

    $pct = 100;
    $holders = [$holder('backup', 7200, $f->time - 14401), $holder('mail-queue', 900, $f->time - 901)];
    T::same(['ops.lock_overdue:backup' => 'raised', 'ops.lock_overdue:mail-queue' => 'raised'], $check->run($f->service), 'Faktor 100 %: mail-queue nach 901 s überfällig');

    $f->raise('ops.lockxoverdue:x', 'warning', 'system');
    $f->raise('cron.failed:x');
    $holders = [$holder('backup', 7200, $f->time - 10)];
    T::same(['ops.lock_overdue:backup' => 'resolved', 'ops.lock_overdue:mail-queue' => 'resolved', 'ops.lock_overdue' => 'resolved'], $check->run($f->service), 'neuer Lauf bzw. frei: beide entwarnt');
    T::check($f->row('ops.lock_overdue:backup')->resolved_at !== null && $f->row('ops.lock_overdue:mail-queue')->resolved_at !== null, 'entwarnt in alert_state');
    T::check($f->row('ops.lockxoverdue:x')->resolved_at === null && $f->row('cron.failed:x')->resolved_at === null, 'fremde Schlüssel bleiben offen (LIKE mit Escape)');

    $holders = [$holder('backup', 7200, $f->time - 20000)];
    $check->run($f->service);
    $pct = 0;
    T::same(['ops.lock_overdue:backup' => 'resolved', 'ops.lock_overdue' => 'skipped'], $check->run($f->service), 'abgeschaltet (0): offene Alarme entwarnt');
    T::check($f->row('ops.lock_overdue:backup')->resolved_at !== null, 'Alarm entwarnt');

    $pct = 200;
    $check->run($f->service);
    T::same(['ops.lock_overdue:backup'], $f->service->openKeys('ops.lock_overdue:'), 'openKeys(): nur passende offene Schlüssel');
    T::same([], $f->service->openKeys('kaputt%'), 'openKeys(): ungültiges Präfix');
});

/**
 * Ergebnis von DatabaseUpdateRunner::getStatus() für die Prüfer-Tests (Audit 4.3 CLI-06).
 *
 * @param list<string> $missing
 * @return array<string, mixed>
 */
function schemaStatus(string $schema, string $version, bool $schemaRequired, bool $versionRequired, bool $downgrade = false, array $missing = []): array
{
    return [
        'installed_version' => $version,
        'target_version' => CMS\Version::CURRENT,
        'installed_schema_version' => $schema,
        'target_schema_version' => CMS\SchemaManager::SCHEMA_VERSION,
        'schema_update_required' => $schemaRequired,
        'version_update_required' => $versionRequired,
        'downgrade_detected' => $downgrade,
        'schema_missing' => $missing,
    ];
}

T::run('Prüfer schema.pending: eine Stunde Wartezeit, Entwarnung', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $current = schemaStatus(CMS\SchemaManager::SCHEMA_VERSION, CMS\Version::CURRENT, false, false);
    $status = schemaStatus('v27', '4.2.9', true, true);
    $check = new SchemaPendingCheck($db, static function () use (&$status): array {
        return $status;
    }, fn (): int => $f->time);
    $since = static fn (): ?string => ($v = $db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.schema_pending_since'")) === null ? null : (string) $v;
    T::same(['schema.pending' => 'waiting'], $check->run($f->service), 'erster Lauf: merkt sich den Zeitpunkt');
    T::same((string) $f->time, $since(), 'alerts.schema_pending_since = jetzt');
    $f->minutes(59);
    T::same(['schema.pending' => 'waiting'], $check->run($f->service), 'nach 59 min: noch kein Alarm');
    $f->minutes(1);
    T::same(['schema.pending' => 'raised'], $check->run($f->service), 'nach 60 min: Alarm');
    $row = $f->row('schema.pending');
    T::same(['schema', 'warning', 'Datenbank-Update ausstehend', [
        'state' => 'pending',
        'installed_schema' => 'v27',
        'target_schema' => CMS\SchemaManager::SCHEMA_VERSION,
        'installed_version' => '4.2.9',
        'target_version' => CMS\Version::CURRENT,
        'missing_count' => 0,
        'pending_minutes' => 60,
    ]], [$row->source, $row->severity, $row->title, json_decode($row->context_json, true)], 'schema.pending warning mit Ständen');
    T::check(str_contains((string) $row->message, 'Das Datenbank-Update auf ' . CMS\SchemaManager::SCHEMA_VERSION . ' steht seit 60 Minuten aus (installiert: v27)'), 'Schema hinter dem Code: bisheriger Text', (string) $row->message);
    $status = $current;
    T::same(['schema.pending' => 'resolved'], $check->run($f->service), 'Schema aktuell: entwarnt');
    T::same(null, $since(), 'Zeitpunkt gelöscht');
    $status = schemaStatus('kaputt; DROP', '<b>', true, true);
    $check->run($f->service);
    $db->execute("UPDATE cms_settings SET option_value = ? WHERE option_name = 'alerts.schema_pending_since'", [(string) ($f->time + 999)]);
    $check->run($f->service);
    T::same((string) $f->time, $since(), 'Zeitpunkt in der Zukunft: neu gesetzt');
    $f->minutes(61);
    $check->run($f->service);
    $context = json_decode($f->row('schema.pending')->context_json, true);
    T::same(['unbekannt', 'unbekannt'], [$context['installed_schema'], $context['installed_version']], 'ungültiger Stand: unbekannt');
    (new EventSources(static fn (): AlertService => $f->service))->schemaUpdated('v27', 'v28');
    T::check($f->row('schema.pending')->resolved_at !== null, 'gelungenes Datenbank-Update entwarnt sofort');

    $runner = new CMS\DatabaseUpdateRunner($db);
    T::same(null, $runner->pendingSchemaVersion(), 'ohne gespeicherten Stand: nichts');
    $db->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('db_schema_version', 'v27', 1)");
    T::same('v27', $runner->pendingSchemaVersion(), 'v27 gespeichert: ausstehend');
    $db->execute("UPDATE cms_settings SET option_value = ? WHERE option_name = 'db_schema_version'", [CMS\SchemaManager::SCHEMA_VERSION]);
    T::same(null, $runner->pendingSchemaVersion(), 'Ziel erreicht: nichts');
});

T::run('Audit 4.3 CLI-06: Prüfer schema.pending meldet offenen Versionsstand, unvollständiges Schema und Downgrade', static function (): void {
    $runner = CMS\DatabaseUpdateRunner::class;
    T::same(
        [$runner::STATE_CURRENT, $runner::STATE_PENDING, $runner::STATE_PENDING, $runner::STATE_DOWNGRADE],
        [
            $runner::updateState(schemaStatus('v28', '4.3.3', false, false)),
            $runner::updateState(schemaStatus('v28', '4.3.1', false, true)),
            $runner::updateState(schemaStatus('v28', '4.3.3', true, false, false, ['table:foo'])),
            $runner::updateState(schemaStatus('v29', '9.9.9', true, false, true)),
        ],
        'updateState(): aktuell, Version offen, Schema offen, Downgrade geht vor'
    );

    $db = alertDatabase();
    $f = new AlertFixture($db);
    $target = CMS\SchemaManager::SCHEMA_VERSION;
    $status = schemaStatus($target, '4.3.1', false, true);
    $check = new SchemaPendingCheck($db, static function () use (&$status): array {
        return $status;
    }, fn (): int => $f->time);
    $since = static fn (): ?string => ($v = $db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.schema_pending_since'")) === null ? null : (string) $v;

    T::same(['schema.pending' => 'waiting'], $check->run($f->service), 'nur Installationsversion offen: Wartezeit beginnt');
    $f->minutes(60);
    T::same(['schema.pending' => 'raised'], $check->run($f->service), 'nur Installationsversion offen: nach 60 min Alarm');
    $row = $f->row('schema.pending');
    $context = json_decode($row->context_json, true);
    T::same(['warning', 'Datenbank-Update ausstehend', 'pending', '4.3.1', CMS\Version::CURRENT, $target], [$row->severity, $row->title, $context['state'] ?? null, $context['installed_version'] ?? null, $context['target_version'] ?? null, $context['installed_schema'] ?? null], 'Versionsstand: warning mit Versionen im Kontext');
    T::check(str_contains((string) $row->message, 'Version ' . CMS\Version::CURRENT) && str_contains((string) $row->message, 'schema:update') && str_contains((string) $row->message, 'installiert: 4.3.1'), 'Versionsstand: Text nennt Zielversion und schema:update', (string) $row->message);

    $status = schemaStatus($target, CMS\Version::CURRENT, false, false);
    T::same(['schema.pending' => 'resolved'], $check->run($f->service), 'Schema und Version aktuell: entwarnt');
    T::check($f->row('schema.pending')->resolved_at !== null && $since() === null, 'entwarnt, Zeitpunkt gelöscht');

    $f->minutes(1);
    $status = schemaStatus($target, '9.9.9', false, false, true);
    T::same(['schema.pending' => 'waiting'], $check->run($f->service), 'Downgrade: Wartezeit beginnt (bisher entwarnt)');
    $f->minutes(60);
    T::same(['schema.pending' => 'raised'], $check->run($f->service), 'Downgrade: nach 60 min Alarm');
    $row = $f->row('schema.pending');
    T::same(['Datenbank neuer als der Code', 'downgrade', '9.9.9'], [$row->title, json_decode($row->context_json, true)['state'] ?? null, json_decode($row->context_json, true)['installed_version'] ?? null], 'Downgrade: eigener Titel und Zustand');
    T::check(str_contains((string) $row->message, 'neuer als dieser Core (Version ' . CMS\Version::CURRENT), 'Downgrade: Text nennt den Core', (string) $row->message);

    $status = schemaStatus($target, CMS\Version::CURRENT, false, false);
    $check->run($f->service);
    $f->minutes(1);
    $status = schemaStatus($target, CMS\Version::CURRENT, true, false, false, ['table:foo', 'column:bar.baz (Kommentar/Kollation)', '<script>', 'table:b']);
    $check->run($f->service);
    $f->minutes(60);
    T::same(['schema.pending' => 'raised'], $check->run($f->service), 'unvollständiges Schema: nach 60 min Alarm');
    $row = $f->row('schema.pending');
    T::same(4, json_decode($row->context_json, true)['missing_count'] ?? null, 'unvollständiges Schema: Anzahl fehlender Elemente');
    T::check(str_contains((string) $row->message, 'unvollständig') && str_contains((string) $row->message, 'table:foo, column:bar.baz (Kommentar/Kollation), unbekannt)') && !str_contains((string) $row->message, 'table:b'), 'unvollständiges Schema: höchstens drei Elemente im Text, fremde Zeichen ersetzt', (string) $row->message);

    // Echte Bewertung über create(): gleiches Schema, Installationsversion daneben (bisher „aktuell“ entwarnt).
    $real = alertDatabase();
    $g = new AlertFixture($real);
    $real->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('db_schema_version', ?, 1), ('installed_cms_schema_version', ?, 1), ('installed_cms_version', '9.9.9', 1)", [$target, $target]);
    T::same(['schema.pending' => 'waiting'], SchemaPendingCheck::create($real)->run($g->service), 'Core-Downgrade bei gleichem Schema: nicht entwarnt');
    $real->execute("UPDATE cms_settings SET option_value = '4.3.1' WHERE option_name = 'installed_cms_version'");
    $real->execute("DELETE FROM cms_settings WHERE option_name = 'alerts.schema_pending_since'");
    T::same(['schema.pending' => 'waiting'], SchemaPendingCheck::create($real)->run($g->service), 'Installationsversion hinter dem Code bei gleichem Schema: nicht entwarnt');
});

T::run('Prüfer: Läufer und Schonfrist nach dem Upgrade', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db, [AlertSchema::MARKER => gmdate('Y-m-d H:i:s', gmmktime(9, 0, 0, 12, 7, 2026))]);
    $failing = new class implements AlertCheck {
        public function name(): string
        {
            return 'kaputt';
        }

        public function run(AlertService $alerts): array
        {
            throw new RuntimeException('geheim');
        }
    };
    $cron = new CronStaleCheck(fn (): int => $f->time - 3 * 3600, static fn (): int => 3600, fn (): int => $f->time);
    $disk = new DiskSpaceCheck(static fn (): array => ['cms' => 100]);
    $results = (new AlertChecks($f->service, [$failing, $cron, $disk]))->run();
    T::same(['kaputt' => 'failed', 'cron.stale' => 'raised', 'disk.low' => 'raised'], $results, 'gescheiterter Prüfer stoppt die übrigen nicht');
    T::same(['raised:cron.stale', 'raised:disk.low'], $f->notice->keys(), 'Admin-Hinweis für beide');
    T::same(['raised:disk.low'], $f->mail->keys(), 'Schonfrist (24 h nach v28): cron.stale ohne Mail, disk.low mit');
    T::same('admin_notice', $f->row('cron.stale')->last_channels, 'cron.stale nur über den Admin-Hinweis');
    $f->minutes(30);
    T::same(['cron.stale' => 'raised'], (new AlertChecks($f->service, [$cron]))->run(), 'Wiederholung im Cooldown');
    T::same(1, (int) $f->row('cron.stale')->suppressed_count, 'unterdrückt gezählt');
    $f->minutes(31);
    T::same(1, $f->service->flushSuppressed(), 'Zusammenfassung nach dem Cooldown');
    T::same(['raised:disk.low'], $f->mail->keys(), 'auch die Zusammenfassung in der Schonfrist ohne Mail');
    T::same('admin_notice', $f->row('cron.stale')->last_channels, 'Zusammenfassung nur über den Admin-Hinweis');
    $f->time = gmmktime(9, 0, 0, 12, 8, 2026) - 60;
    (new AlertChecks($f->service, [$cron]))->run();
    T::same(['raised:disk.low'], $f->mail->keys(), 'eine Minute vor dem Ende der Schonfrist: ohne Mail');
    $f->minutes(61);
    (new AlertChecks($f->service, [$cron]))->run();
    T::same(['raised:disk.low', 'raised:cron.stale'], $f->mail->keys(), 'nach der Schonfrist (24 h) und dem Cooldown: mit Mail');

    $edge = new AlertFixture(alertDatabase(), [AlertSchema::MARKER => gmdate('Y-m-d H:i:s', gmmktime(10, 0, 0, 12, 6, 2026))]);
    $edge->raise('cron.stale', 'error', 'cron');
    T::same(['raised:cron.stale'], $edge->mail->keys(), 'genau 24 h nach dem Marker: Schonfrist vorbei');

    $fresh = new AlertFixture(MariaDbTestDatabase::create('+00:00'));
    T::same(null, (new AlertChecks($fresh->service, [$cron]))->run(), 'ohne alert_state: null');
});


T::run('Alarm-Seite: Übersicht, Bestätigen, Testalarm, Recht', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $canManage = true;
    $audit = [];
    $admin = new AlertAdmin($f->service, new AlertSettings($db), static function () use (&$canManage): bool {
        return $canManage;
    }, static fn (): ?int => 7, fn (): int => $f->time, static function (string $action, string $text, array $meta, string $severity) use (&$audit): void {
        $audit[] = [$action, $severity];
    });

    $f->raise('cron.failed:daily', 'error');
    $f->raise('backup.stale', 'warning', 'backup');
    $f->raise('disk.low', 'critical', 'system');
    $f->raise('offsite.failed', 'error', 'offsite');
    $f->service->resolve('offsite.failed', 'ok');
    $f->raise('cron.callback_failed:x', 'warning');
    $f->service->resolve('cron.callback_failed:x', 'ok');
    $overview = $admin->overview();
    T::same(true, $overview['available'] && $overview['can_manage'], 'verfügbar, Recht vorhanden');
    T::same(['disk.low', 'cron.failed:daily', 'backup.stale', 'offsite.failed'], array_column($overview['alerts'], 'alert_key'), 'offene nach Schwere, dann entwarnte Fehler ohne Bestätigung; entwarnte Warnung fehlt');
    T::same(null, $overview['quiet_until'], 'ohne Marker keine Schonfrist');

    T::same(['success' => false, 'error' => 'Unbekannter Alarm.'], $admin->acknowledge(['alert_key' => "disk.low\n"]), 'ungültiger Schlüssel');
    T::same(['success' => false, 'error' => 'Unbekannter Alarm.'], $admin->acknowledge(['alert_key' => ['disk.low']]), 'Array statt Schlüssel');
    T::same(true, $admin->acknowledge(['alert_key' => 'offsite.failed'])['success'], 'entwarnten Fehler bestätigen');
    T::same(7, $f->row('offsite.failed')->acknowledged_by === null ? null : (int) $f->row('offsite.failed')->acknowledged_by, 'bestätigt von Konto 7');
    T::same(false, $admin->acknowledge(['alert_key' => 'offsite.failed'])['success'], 'zweites Mal: schon bestätigt');
    T::same(['disk.low', 'cron.failed:daily', 'backup.stale'], array_column($admin->overview()['alerts'], 'alert_key'), 'bestätigter entwarnter Fehler verschwindet');

    $canManage = false;
    $denied = ['success' => false, 'error' => 'Für Alarme fehlt das Recht „manage_alerts“.'];
    T::same([$denied, $denied, $denied], [$admin->acknowledge(['alert_key' => 'disk.low']), $admin->saveSettings(['alerts_max_mails_per_hour' => '5']), $admin->sendTest(['test_severity' => 'warning'])], 'ohne manage_alerts: alles verweigert');
    T::same(null, $f->row('disk.low')->acknowledged_at, 'nichts bestätigt');
    T::same(false, $admin->overview()['can_manage'], 'Übersicht ohne Recht: nur ansehen');
    $canManage = true;

    T::same(['success' => true, 'message' => 'Alarm-Einstellungen gespeichert.'], $admin->saveSettings(['alerts_max_mails_per_hour' => '5', 'alerts_mail_min_severity' => 'error']), 'Einstellungen speichern');
    T::same(['5', 'error', '0'], [(new AlertSettings($db))->raw('alerts.max_mails_per_hour'), (new AlertSettings($db))->raw('alerts.mail_min_severity'), (new AlertSettings($db))->raw('alerts.send_resolved')], 'in settings gespeichert');
    T::same(['alerts.settings_saved', 'warning'], $audit[count($audit) - 1], 'Audit mit warning');
    T::same(['success' => true, 'message' => 'Alarm-Einstellungen gespeichert.'], $admin->saveSettings(['alerts_max_mails_per_hour' => '6', 'alerts_send_resolved' => '1']), 'zweites Speichern');
    T::same(['6', '1', 'warning'], [(new AlertSettings($db))->raw('alerts.max_mails_per_hour'), (new AlertSettings($db))->raw('alerts.send_resolved'), (new AlertSettings($db))->raw('alerts.mail_min_severity')], 'überschrieben (ON DUPLICATE KEY)');

    T::same(['success' => false, 'error' => 'Bitte eine Schwere für den Testalarm wählen.'], $admin->sendTest(['test_severity' => 'loud']), 'Testalarm ohne gültige Schwere');
    $before = count($f->mail->deliveries);
    $result = $admin->sendTest(['test_severity' => 'error']);
    T::same(true, $result['success'], 'Testalarm (error) zugestellt');
    T::check(str_contains($result['message'], 'Zugestellt über: admin_notice, webhook, mail.'), 'Meldung nennt die Kanäle: ' . $result['message']);
    T::same(['raised:system.test', 'resolved:system.test'], array_slice($f->mail->keys(), $before), 'Mail: Alarm und Entwarnung');
    $row = $f->row('system.test');
    T::same(['system', 'error', 'Testalarm', '{"origin":"admin"}'], [$row->source, $row->severity, $row->title, $row->context_json], 'Zeile system.test');
    T::check($row->resolved_at !== null && $row->acknowledged_at === null, 'sofort entwarnt, Hinweis bleibt bis zur Bestätigung');
    T::check(in_array('system.test', array_column($admin->overview()['alerts'], 'alert_key'), true), 'Übersicht zeigt den Testalarm zum Bestätigen');
    $result = $admin->sendTest(['test_severity' => 'warning']);
    T::same(true, $result['success'], 'zweiter Testalarm (warning) gleich danach: neue Phase, kein Cooldown');
    T::same(1, (int) $f->row('system.test')->occurrences, 'neue Zeile');
    T::same(['raised:system.test', 'resolved:system.test', 'raised:system.test'], array_slice($f->mail->keys(), $before), 'warning: ohne Entwarnungsmail');

    $quiet = new AlertAdmin($f->service, new AlertSettings(null, [AlertSchema::MARKER => '2026-12-07 09:00:00']), static fn (): bool => true, static fn (): ?int => null, fn (): int => $f->time);
    T::same('2026-12-08 09:00 UTC', $quiet->overview()['quiet_until'], 'Schonfrist in der Übersicht');
    $after = new AlertAdmin($f->service, new AlertSettings(null, [AlertSchema::MARKER => '2026-12-06 10:00:00']), static fn (): bool => true, static fn (): ?int => null, fn (): int => $f->time);
    T::same(null, $after->overview()['quiet_until'], 'abgelaufene Schonfrist nicht mehr angezeigt');
    T::same(AlertOutcome::Rejected, $f->service->sendTest('warning', 'web'), 'Testalarm nur aus admin oder cli');
    $live = new AlertSettings($db);
    T::same('6', $live->raw('alerts.max_mails_per_hour'), 'gelesen');
    $live->save(['alerts.max_mails_per_hour' => '7']);
    T::same('7', $live->raw('alerts.max_mails_per_hour'), 'nach save() neu gelesen');

    $broken = new AlertFixture(alertDatabase());
    $brokenAdmin = new AlertAdmin($broken->service, new AlertSettings(null, []), static fn (): bool => true, static fn (): ?int => null, fn (): int => $f->time);
    $broken->db->execute('ALTER TABLE cms_alert_state DROP COLUMN suppressed_count');
    T::same(['success' => false, 'error' => 'Der Testalarm wurde nicht zugestellt. Bitte den Log-Kanal „alerts“ prüfen.'], $brokenAdmin->sendTest(['test_severity' => 'warning']), 'Testalarm scheitert: Fehlermeldung');

    $fresh = new AlertFixture(MariaDbTestDatabase::create('+00:00'));
    $none = new AlertAdmin($fresh->service, new AlertSettings(null, []), static fn (): bool => true, static fn (): ?int => null, fn (): int => $f->time);
    T::same([false, []], [$none->overview()['available'], $none->overview()['alerts']], 'ohne alert_state: nicht verfügbar');
    T::same(['success' => false, 'error' => 'Alarme sind erst nach dem Datenbank-Update auf v28 verfügbar.'], $none->sendTest(['test_severity' => 'warning']), 'Testalarm ohne alert_state');
});

T::run('Plugin-Alarme: raise, Ein/Aus, Schwere, Schwelle, Entwarnung', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $raise = static fn (string $key, string $source = 'plugin:shop', string $severity = 'warning'): AlertOutcome => $f->service->raise(new Alert($key, $source, $severity, 'Abgleich hängt', 'Seit 2 h kein Abgleich.'));
    T::same(AlertOutcome::Delivered, $raise('plugin:shop:sync'), 'angemeldeter Typ angenommen');
    T::same(AlertOutcome::Delivered, $raise('plugin:shop:sync:eu'), 'mit Zusatz hinter dem Typ');
    T::same(['plugin:shop', 'warning'], [$f->row('plugin:shop:sync')->source, $f->row('plugin:shop:sync:eu')->severity], 'Quelle und Schwere gespeichert');
    $count = (int) $db->get_var('SELECT COUNT(*) FROM cms_alert_state');
    foreach ([
        'Core-Schlüssel unter Plugin-Quelle' => ['disk.low', 'plugin:shop'],
        'unbekannter Typ' => ['plugin:shop:other', 'plugin:shop'],
        'fremde Plugin-Quelle' => ['plugin:shop:sync', 'plugin:blog'],
        'Core-Quelle mit Plugin-Typ' => ['plugin:shop:sync', 'system'],
        'Typ eines anderen Plugins' => ['plugin:blog:sync', 'plugin:blog'],
    ] as $label => [$key, $source]) {
        T::same(AlertOutcome::Rejected, $raise($key, $source), $label . ': Rejected');
    }
    T::same($count, (int) $db->get_var('SELECT COUNT(*) FROM cms_alert_state'), 'abgelehnte ohne Zeile');

    $settings = new AlertSettings($db);
    $settings->save(['alerts.plugin.shop.sync.severity' => 'critical', 'alerts.plugin.shop.sync.threshold.max_age' => '3']);
    $f->service = $f->service([$f->notice, $f->webhook, $f->mail]);
    T::same(AlertOutcome::Delivered, $raise('plugin:shop:sync:us', 'plugin:shop', 'info'), 'eingestellte Schwere');
    T::same('critical', $f->row('plugin:shop:sync:us')->severity, 'Schwere aus den Einstellungen ersetzt die des Plugins');
    T::same([5, 5, null, null, null], [$f->service->threshold('plugin:shop:sync', 'max_age'), $f->service->threshold('plugin:shop:sync:eu', 'max_age'), $f->service->threshold('plugin:shop:sync', 'other'), $f->service->threshold('plugin:shop:none', 'max_age'), $f->service->threshold('disk.low', 'max_age')], 'threshold(): Untergrenze, mit Zusatz; unbekannt null');
    $settings->save(['alerts.plugin.shop.sync.threshold.max_age' => '90']);
    T::same(90, $f->service([])->threshold('plugin:shop:sync', 'max_age'), 'threshold(): eingestellter Wert');
    $settings->save(['alerts.plugin.shop.sync.threshold.max_age' => 'x']);
    T::same(60, $f->service([])->threshold('plugin:shop:sync', 'max_age'), 'threshold(): sonst Standard');
    T::same($f->types, $f->service->types(), 'types() liefert die Registry');
    T::same($f->types, $f->service->onlyChannels(['mail'])->types(), 'onlyChannels() behält die Registry');

    $settings->save(['alerts.plugin.shop.sync.enabled' => '0']);
    $f->service = $f->service([$f->notice, $f->webhook, $f->mail]);
    T::same(AlertOutcome::Rejected, $raise('plugin:shop:sync:jp'), 'ausgeschalteter Typ: Rejected');
    T::same(null, $f->row('plugin:shop:sync:jp'), 'ohne Zeile');
    $settings->save(['alerts.plugin.shop.sync.enabled' => '1']);
    $f->service = $f->service([$f->notice, $f->webhook, $f->mail]);

    $f->raise('cron.stale');
    $before = count($f->mail->deliveries);
    T::same(0, $f->service->resolveSource('cron'), 'nur Plugin-Quellen');
    T::same(0, $f->service->resolveSource('plugin:blog'), 'Quelle ohne offene Alarme');
    T::same(3, $f->service->resolveSource('plugin:shop', 'Plugin deaktiviert.'), 'drei offene Alarme entwarnt');
    T::same(null, $f->row('cron.stale')->resolved_at, 'Core-Alarm bleibt offen');
    T::check($f->row('plugin:shop:sync')->resolved_at !== null && $f->row('plugin:shop:sync:us')->resolved_at !== null, 'Plugin-Alarme entwarnt');
    T::same(['resolved:plugin:shop:sync:us'], array_slice($f->mail->keys(), $before), 'Entwarnungsmail nur für den kritischen Alarm');
    T::same(0, $f->service->resolveSource('plugin:shop'), 'zweites Mal: nichts mehr offen');

    T::same(AlertOutcome::Delivered, $raise('plugin:shop:sync'), 'erneut ausgelöst');
    T::same([0, 0, 0], [AlertHooks::resolvePlugin(['shop'], 'x', $f->service), AlertHooks::resolvePlugin('', 'x', $f->service), AlertHooks::resolvePlugin('blog', 'x', $f->service)], 'resolvePlugin: kein Slug, leer, ohne offene Alarme');
    T::same(1, AlertHooks::resolvePlugin('Shop', AlertHooks::PLUGIN_LIFECYCLE['plugin_deactivated'], $f->service), 'resolvePlugin: Slug in Kleinbuchstaben');
    T::same(0, AlertHooks::resolvePlugin('shop', 'x', (new AlertFixture(MariaDbTestDatabase::create('+00:00')))->service), 'vor v28: 0 ohne Ausnahme');

    $db->execute('ALTER TABLE cms_alert_state CHANGE source herkunft VARCHAR(40)');
    T::same(0, $f->service->resolveSource('plugin:shop'), 'kaputte Tabelle: 0 ohne Ausnahme');
});

T::run('Audit 4.3 ALERT-08: Obergrenze von alert_state', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $plugin = static fn (string $key): AlertOutcome => $f->service->raise(new Alert($key, 'plugin:shop', 'warning', 'Abgleich hängt', 'x'));
    $rows = static fn (): int => (int) $f->db->get_var('SELECT COUNT(*) FROM cms_alert_state');
    $stateFull = static fn (): array => array_values(array_filter($f->audit, static fn (array $a): bool => $a[0] === 'alerts.state_full'));
    T::same(1000, AlertService::MAX_STATE_ROWS, 'Obergrenze 1 000 Zeilen');
    T::same(AlertOutcome::Delivered, $plugin('plugin:shop:sync'), 'Plugin-Alarm angenommen');
    $values = [];
    for ($i = 1; $i <= 998; $i++) {
        $values[] = "('cron.failed:t{$i}', 'cron', 'warning', 'T', '{$f->now()}', '{$f->now()}')";
    }
    $f->db->execute('INSERT INTO cms_alert_state (alert_key, source, severity, title, first_raised_at, last_raised_at) VALUES ' . implode(', ', $values));
    T::same(999, $rows(), '999 Zeilen');

    T::same(AlertOutcome::Delivered, $plugin('plugin:shop:sync:neu'), 'bei 999 Zeilen: neuer Plugin-Schlüssel angenommen');
    T::same(1000, $rows(), 'genau 1 000 Zeilen erlaubt');
    T::same(AlertOutcome::Rejected, $plugin('plugin:shop:sync:voll'), 'bei 1 000 Zeilen: neuer Plugin-Schlüssel abgelehnt');
    T::same([null, 1000], [$f->row('plugin:shop:sync:voll'), $rows()], 'keine Zeile angelegt');
    T::same([['alerts.state_full', 'Alarmtabelle voll: neuer Plugin-Alarm verworfen (plugin:shop:sync:voll)', ['alert' => 'plugin:shop:sync:voll', 'alert_source' => 'plugin:shop', 'rows' => 1000, 'limit' => 1000], 'warning']], $stateFull(), 'Audit alerts.state_full');
    T::same(AlertOutcome::Rejected, $plugin('plugin:shop:sync:voll2'), 'zweiter neuer Schlüssel in derselben Stunde: abgelehnt');
    T::same(1, count($stateFull()), 'Audit höchstens einmal je Stunde');
    T::same(gmdate('Y-m-d H', $f->time) . '|1', $f->db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.state_full'"), 'Stundenzähler');
    $f->minutes(60);
    T::same(AlertOutcome::Rejected, $plugin('plugin:shop:sync:voll3'), 'nächste Stunde: weiter abgelehnt');
    T::same(2, count($stateFull()), 'nächste Stunde: neues Audit');

    T::same(AlertOutcome::Suppressed, $plugin('plugin:shop:sync'), 'vorhandener Schlüssel: Wiederholung trotz voller Tabelle');
    T::same(2, (int) $f->row('plugin:shop:sync')->occurrences, 'Wiederholung gezählt');
    $f->service->resolve('plugin:shop:sync:neu');
    $outcome = $plugin('plugin:shop:sync:neu');
    T::check($outcome !== AlertOutcome::Rejected, 'vorhandener Schlüssel: neue Phase trotz voller Tabelle (' . $outcome->value . ')');
    T::same(null, $f->row('plugin:shop:sync:neu')->resolved_at, 'Phase wieder offen');
    T::same(AlertOutcome::Delivered, $f->raise('cron.failed:neu'), 'Core-Schlüssel nicht begrenzt');
    T::same(1001, $rows(), 'Core-Alarme dürfen darüber hinaus');
    $f->db->execute("DELETE FROM cms_alert_state WHERE alert_key IN ('cron.failed:t1', 'cron.failed:t2')");
    T::same(AlertOutcome::Delivered, $plugin('plugin:shop:sync:wieder'), 'unter 1 000 Zeilen: wieder angenommen');
});

T::run('Alarm-Seite: Plugin-Alarmtypen', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $canManage = true;
    $audit = [];
    $admin = new AlertAdmin($f->service, new AlertSettings($db), static function () use (&$canManage): bool {
        return $canManage;
    }, static fn (): ?int => 7, fn (): int => $f->time, static function (string $action, string $text, array $meta, string $severity) use (&$audit): void {
        $audit[] = [$action, $severity, $meta];
    });
    $expected = ['shop' => [[
        'key' => 'plugin:shop:sync', 'label' => 'Shop-Abgleich', 'description' => 'Abgleich mit dem Warenwirtschaftssystem', 'default_severity' => 'warning',
        'enabled' => true, 'severity' => 'warning',
        'thresholds' => ['max_age' => ['label' => 'Höchstalter', 'unit' => 'min', 'default' => 60, 'min' => 5, 'max' => 1440, 'value' => 60]],
    ]]];
    T::same($expected, $admin->overview()['plugin_types'], 'Übersicht: Typen nach Plugin mit Standardwerten');
    T::same(['success' => true, 'message' => 'Plugin-Alarmtypen gespeichert.'], $admin->savePluginTypes(['plugin_alert' => ['plugin:shop:sync' => ['severity' => 'error', 'threshold' => ['max_age' => '120']]]]), 'speichern');
    $saved = ['alerts.plugin.shop.sync.enabled' => '0', 'alerts.plugin.shop.sync.severity' => 'error', 'alerts.plugin.shop.sync.threshold.max_age' => '120'];
    T::same(['alerts.plugin_types_saved', 'warning', $saved], $audit[0] ?? null, 'Audit mit den gespeicherten Werten');
    $expected['shop'][0] = array_replace($expected['shop'][0], ['enabled' => false, 'severity' => 'error']);
    $expected['shop'][0]['thresholds']['max_age']['value'] = 120;
    $fresh = new AlertAdmin($f->service, new AlertSettings($db), static fn (): bool => true, static fn (): ?int => null, fn (): int => $f->time);
    T::same($expected, $fresh->overview()['plugin_types'], 'Übersicht zeigt die gespeicherten Werte');
    T::same(AlertOutcome::Rejected, $f->service([])->raise(new Alert('plugin:shop:sync', 'plugin:shop', 'warning', 'T', '')), 'ausgeschaltet gespeichert: Rejected');

    $canManage = false;
    T::same(['success' => false, 'error' => 'Für Alarme fehlt das Recht „manage_alerts“.'], $admin->savePluginTypes(['plugin_alert' => ['plugin:shop:sync' => ['enabled' => '1']]]), 'ohne manage_alerts verweigert');
    T::same('0', (new AlertSettings($db))->raw('alerts.plugin.shop.sync.enabled'), 'nichts geändert');
    $canManage = true;

    $f->types = new AlertTypes(static fn (): array => []);
    $empty = new AlertAdmin($f->service([]), new AlertSettings($db), static fn (): bool => true, static fn (): ?int => null, fn (): int => $f->time);
    T::same([[], ['success' => false, 'error' => 'Kein Plugin meldet Alarmtypen an.']], [$empty->overview()['plugin_types'], $empty->savePluginTypes([])], 'ohne Typen: leer, nichts zu speichern');
    $f->types = new AlertTypes(static fn (): array => [shopAlertType()]);
    $broken = new AlertAdmin($f->service([]), new AlertSettings(null, []), static fn (): bool => true, static fn (): ?int => null, fn (): int => $f->time);
    T::same(['success' => false, 'error' => 'Plugin-Alarmtypen konnten nicht gespeichert werden. Bitte Logs prüfen.'], $broken->savePluginTypes([]), 'Speichern scheitert: Fehlermeldung');
});

T::run('W4.3: Alarm payment.after_cancel, Bestätigen entwarnt', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $payment = ['order_id' => 42, 'order_number' => 'BST202511-0042', 'provider' => 'stripe', 'amount_cents' => 119900, 'currency' => 'EUR'];
    T::same(AlertOutcome::Delivered, CMS\Services\Payments\PaymentService::raiseAfterCancel($payment, $f->service), 'Alarm ausgelöst');
    $row = $f->row('payment.after_cancel:42');
    T::same(['payment', 'warning', 'Zahlung nach Storno: Bestellung BST202511-0042'], [$row->source, $row->severity, $row->title], 'Quelle, Schwere, Titel');
    T::check(str_contains($row->message, 'über 1.199,00 EUR eingegangen (stripe)') && str_contains($row->message, 'beim Anbieter erstatten'), 'Text nennt Betrag, Anbieter und die Erstattung: ' . $row->message);
    T::same(['order_id' => 42, 'provider' => 'stripe', 'amount_cents' => 119900, 'currency' => 'EUR'], json_decode((string) $row->context_json, true), 'Kontext ohne Personendaten');
    T::same([['raised:payment.after_cancel:42'], ['raised:payment.after_cancel:42'], ['raised:payment.after_cancel:42']], [$f->notice->keys(), $f->webhook->keys(), $f->mail->keys()], 'Admin-Hinweis, Webhook, Mail');
    T::check(str_contains((string) (AdminNoticeChannel::notice($f->db)['title'] ?? ''), 'Zahlung nach Storno'), 'Admin-Hinweis zeigt den Alarm');
    T::same('Zahlung nach Storno: Bestellung #7', (function () use ($f): string {
        CMS\Services\Payments\PaymentService::raiseAfterCancel(['order_id' => 7, 'order_number' => '', 'provider' => 'mollie', 'amount_cents' => 5, 'currency' => 'EUR'], $f->service);

        return (string) $f->row('payment.after_cancel:7')->title;
    })(), 'ohne Bestellnummer: ID im Titel');

    T::same(true, $f->service->acknowledge('payment.after_cancel:42', 3), 'bestätigt');
    T::check($f->row('payment.after_cancel:42')->resolved_at !== null, 'Bestätigen entwarnt (keine eigene Entwarnung)');
    T::same(false, $f->service->acknowledge('payment.after_cancel:42', 3), 'zweites Mal: nichts mehr offen');
    T::same(['payment.after_cancel:7'], array_column($f->service->pendingAlerts(10), 'alert_key'), 'nur der andere Alarm steht noch aus');
    $f->raise('cron.stale', 'warning');
    $f->service->acknowledge('cron.stale', 3);
    T::same(null, $f->row('cron.stale')->resolved_at, 'andere Schlüssel bleiben nach dem Bestätigen offen');
    T::same(['payment.after_cancel', 'payment.unexpected_renewal', 'payment.recurring_open', 'payment.refund_unmatched'], AlertService::RESOLVE_ON_ACK, 'nur die Alarme zu offenen Fällen beim Zahlungsanbieter');

    $none = new AlertFixture(MariaDbTestDatabase::create('+00:00'));
    T::same(AlertOutcome::Rejected, CMS\Services\Payments\PaymentService::raiseAfterCancel($payment, $none->service), 'vor v28: kein Alarm, keine Ausnahme');
});

T::run('Audit 4.3 REST-02: Alarme payment.after_cancel mit Abo und payment.unexpected_renewal', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $payment = ['order_id' => 50, 'order_number' => 'BST202511-0050', 'provider' => 'stripe', 'amount_cents' => 1199, 'currency' => 'EUR',
        'subscription_id' => 'sub_Storno1', 'subscription_cancelled' => true];
    T::same(AlertOutcome::Delivered, CMS\Services\Payments\PaymentService::raiseAfterCancel($payment, $f->service), 'Alarm ausgelöst');
    $row = $f->row('payment.after_cancel:50');
    T::check(str_contains($row->message, 'Abo sub_Storno1 wurde beim Anbieter beendet'), 'Text nennt das beendete Abo: ' . $row->message);
    T::same(['subscription_id' => 'sub_Storno1', 'subscription_cancelled' => true], array_intersect_key((array) json_decode((string) $row->context_json, true), ['subscription_id' => 1, 'subscription_cancelled' => 1]), 'Kontext mit Abo-ID und Ergebnis');
    CMS\Services\Payments\PaymentService::raiseAfterCancel(['order_id' => 51, 'subscription_cancelled' => false] + $payment, $f->service);
    T::check(str_contains($f->row('payment.after_cancel:51')->message, 'konnte nicht beendet werden'), 'nicht beendet: Text sagt es');

    $renewal = ['provider' => 'stripe', 'subscription_id' => 'sub_Fremd9', 'reason' => 'unknown', 'amount_cents' => 1199, 'currency' => 'EUR'];
    T::same(AlertOutcome::Delivered, CMS\Services\Payments\PaymentService::raiseUnexpectedRenewal($renewal, $f->service), 'Alarm unerwartete Verlängerung ausgelöst');
    $row = $f->row('payment.unexpected_renewal:sub_fremd9');
    T::same(['payment', 'warning', 'Abbuchung ohne Abo: sub_Fremd9'], [$row->source, $row->severity, $row->title], 'Schlüssel in Kleinbuchstaben, Quelle, Schwere, Titel');
    T::check(str_contains($row->message, '11,99 EUR') && str_contains($row->message, 'nicht bekannt ist'), 'Text nennt Betrag und Grund: ' . $row->message);
    T::same('sub_Fremd9', json_decode((string) $row->context_json, true)['subscription_id'] ?? '', 'Kontext mit Original-ID');
    CMS\Services\Payments\PaymentService::raiseUnexpectedRenewal(['subscription_id' => 'tr_Ä/x', 'reason' => 'cancelled'] + $renewal, $f->service);
    T::check($f->row('payment.unexpected_renewal:tr___x') !== null && str_contains($f->row('payment.unexpected_renewal:tr___x')->message, 'gekündigt ist'), 'fremde Zeichen im Schlüssel ersetzt, Grund gekündigt');
    T::same(true, $f->service->acknowledge('payment.unexpected_renewal:sub_fremd9', 3), 'bestätigt');
    T::check($f->row('payment.unexpected_renewal:sub_fremd9')->resolved_at !== null, 'Bestätigen entwarnt');
});

T::run('Konsole alerts:list, alerts:test, alerts:ack', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $run = static function (CMS\Cli\Command $command, array $argv): array {
        $out = fopen('php://memory', 'w+');
        try {
            $result = $command->execute(CMS\Cli\Input::parse($argv, static fn (): array => $command->options()), new CMS\Cli\Output(CMS\Cli\Output::QUIET, $out, $out));
        } catch (CMS\Cli\UsageException $e) {
            return [2, $e->getMessage(), []];
        }

        return [$result->exitCode(), $result->code !== '' ? $result->code : $result->message, $result->data];
    };
    $service = static fn (): AlertService => $f->service;
    $list = new CMS\Cli\Commands\AlertsListCommand($service);
    $test = new CMS\Cli\Commands\AlertsTestCommand($service);
    $ack = new CMS\Cli\Commands\AlertsAckCommand($service);
    T::same([false, true, true], [$list->writes(), $test->writes(), $ack->writes()], 'list liest, test und ack schreiben');
    foreach (['alerts:list', 'alerts:test', 'alerts:ack', 'alerts:resolve'] as $name) {
        T::check(array_key_exists($name, CMS\Cli\Application::coreCommands()), $name . ' ist ein Core-Befehl');
    }

    T::same([0, 'Keine Alarme.', ['count' => 0, 'alerts' => []]], $run($list, ['alerts:list']), 'leer');
    $f->raise('cron.failed:daily', 'error');
    $f->minutes(1);
    $f->raise('backup.stale', 'warning', 'backup');
    $f->raise('offsite.failed', 'error', 'offsite');
    $f->service->resolve('offsite.failed', 'ok');
    [$exit, $message, $data] = $run($list, ['alerts:list']);
    T::same([0, '3 Alarm(e), zuerst: cron.failed:daily (error).', ['cron.failed:daily', 'backup.stale', 'offsite.failed']], [$exit, $message, array_column($data['alerts'], 'alert')], 'wie die Seite: offene, dann unbestätigte entwarnte Fehler');
    T::same(CMS\Cli\Commands\AlertsListCommand::FIELDS, array_keys($data['alerts'][0]), 'feste Felder, ohne Kontext und Bestätiger');
    T::same(['cron.failed:daily', 'backup.stale'], array_column($run($list, ['alerts:list', '--open'])[2]['alerts'], 'alert'), '--open: nur offene');
    T::same(['backup.stale'], array_column($run($list, ['alerts:list', '--source=backup'])[2]['alerts'], 'alert'), '--source');
    T::same(['cron.failed:daily'], array_column($run($list, ['alerts:list', '--limit=1'])[2]['alerts'], 'alert'), '--limit');
    T::same(2, $run($list, ['alerts:list', '--source=chat'])[0], 'unbekannte Quelle: Exit 2');
    T::same([2, 2, 0], [$run($list, ['alerts:list', '--limit=0'])[0], $run($list, ['alerts:list', '--limit=501'])[0], $run($list, ['alerts:list', '--limit=500'])[0]], '--limit 1 bis 500');
    T::same(0, $run($list, ['alerts:list', '--source=plugin:shop'])[0], 'Plugin-Quelle erlaubt');

    T::same(2, $run($ack, ['alerts:ack', 'Kaputt'])[0], 'ack: ungültiger Schlüssel → Exit 2');
    T::same([1, 'not_found'], array_slice($run($ack, ['alerts:ack', 'disk.low']), 0, 2), 'ack: unbekannt → Exit 1');
    T::same([0, 'Alarm bestätigt: offsite.failed.'], array_slice($run($ack, ['alerts:ack', 'offsite.failed']), 0, 2), 'ack: entwarnter Fehler');
    T::same([null, false], [$f->row('offsite.failed')->acknowledged_by, $f->row('offsite.failed')->acknowledged_at === null], 'Konsole: ohne Konto bestätigt');
    T::same([1, 'not_found'], array_slice($run($ack, ['alerts:ack', 'offsite.failed']), 0, 2), 'ack: zweites Mal → Exit 1');

    T::same(2, $run($test, ['alerts:test', '--severity=loud'])[0], 'test: ungültige Schwere → Exit 2');
    T::same(2, $run($test, ['alerts:test', '--channel=sms'])[0], 'test: unbekannter Kanal → Exit 2');
    $before = count($f->mail->deliveries);
    [$exit, $message, $data] = $run($test, ['alerts:test']);
    T::same([0, 'Testalarm (warning) zugestellt über: admin_notice, webhook, mail; entwarnt.', ['admin_notice', 'webhook', 'mail']], [$exit, $message, $data['channels']], 'test: alle Kanäle, Standard warning');
    T::same('{"origin":"cli"}', $f->row('system.test')->context_json, 'Herkunft cli');
    [$exit, $message, $data] = $run($test, ['alerts:test', '--channel=mail, admin,mail', '--severity=critical']);
    T::same([0, ['admin_notice', 'mail'], 'critical'], [$exit, $data['channels'], $data['severity']], 'test: nur admin und mail, doppelt einmal');
    T::same(['raised:system.test', 'raised:system.test', 'resolved:system.test'], array_slice($f->mail->keys(), $before), 'Mails: warning ohne, critical mit Entwarnung');
    T::same(['raised:system.test'], array_values(array_filter($f->webhook->keys(), static fn (string $key): bool => str_ends_with($key, 'system.test'))), 'Webhook nur beim ersten Test');
    $quiet = new AlertFixture(alertDatabase(), [], [new RecordingChannel('webhook', 'ok', 'critical', false), new RecordingChannel('mail', 'ok', 'warning')]);
    [$exit, $code, $data] = $run(new CMS\Cli\Commands\AlertsTestCommand(static fn (): AlertService => $quiet->service), ['alerts:test', '--channel=webhook']);
    T::same([1, 'not_delivered', []], [$exit, $code, $data['channels']], 'test: Kanal will die Schwere nicht → Exit 1');

    $fresh = new AlertFixture(MariaDbTestDatabase::create('+00:00'));
    $none = static fn (): AlertService => $fresh->service;
    foreach ([[new CMS\Cli\Commands\AlertsListCommand($none), ['alerts:list']], [new CMS\Cli\Commands\AlertsTestCommand($none), ['alerts:test']], [new CMS\Cli\Commands\AlertsAckCommand($none), ['alerts:ack', 'disk.low']]] as [$command, $argv]) {
        T::same([3, 'schema_pending'], array_slice($run($command, $argv), 0, 2), $argv[0] . ' vor v28: Exit 3');
    }
});

T::run('Audit 4.3 ALERT-05: Entwarnen von Hand (alerts:resolve, Monitoring → Alarme)', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $f->types = new AlertTypes(static fn (): array => [shopAlertType(['severity' => 'error'])]);
    $f->service = $f->service([$f->notice, $f->webhook, $f->mail]);
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('plugin:shop:sync', 'plugin:shop', 'error', 'Abgleich hängt', '')), 'Plugin-Alarm zugestellt');
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('plugin:shop:sync:eu', 'plugin:shop', 'error', 'Abgleich hängt', '')), 'zweiter Plugin-Alarm zugestellt');
    $f->raise('cron.failed:daily', 'error');
    $f->raise('disk.low', 'warning', 'system');
    // Plugin ohne Alarmtypen (bis 4.3.1 beim Laden deaktiviert): die Zeilen bleiben offen.
    $f->types = new AlertTypes(static fn (): array => []);
    $f->service = $f->service([$f->notice, $f->webhook, $f->mail]);
    $resolvedKeys = [];
    $hook = static function (string $key) use (&$resolvedKeys): void {
        $resolvedKeys[] = $key;
    };
    Hooks::addAction('cms_alert_resolved', $hook);
    try {
        T::same(true, $f->service->resolveManually('plugin:shop:sync', 7, 'admin'), 'verwaister Plugin-Alarm von Hand entwarnt');
        $row = $f->row('plugin:shop:sync');
        T::same([$f->now(), $f->now(), '7'], [$row->resolved_at, $row->acknowledged_at, (string) $row->acknowledged_by], 'entwarnt und zugleich bestätigt (Konto 7)');
        $last = $f->mail->deliveries[count($f->mail->deliveries) - 1];
        T::same(['resolved:plugin:shop:sync', AlertService::MANUAL_RESOLVE_MESSAGES['admin']], [$last->kind . ':' . $last->alert->key, $last->resolvedMessage], 'Entwarnungsmail mit dem Text „Von Hand entwarnt …“');
        T::same([], array_values(array_filter($f->webhook->keys(), static fn (string $key): bool => str_starts_with($key, 'resolved:'))), 'Webhook ohne Entwarnung');
        T::same(['plugin:shop:sync'], $resolvedKeys, 'Hook cms_alert_resolved');
        T::same(['alerts.resolved_manually', 'Alarm von Hand entwarnt: plugin:shop:sync', ['alert' => 'plugin:shop:sync', 'origin' => 'admin'], 'warning'], $f->audit[count($f->audit) - 1], 'Audit alerts.resolved_manually');
        T::check(!in_array('plugin:shop:sync', array_column($f->service->pendingAlerts(100), 'alert_key'), true), 'nicht mehr unter den offenen Alarmen');
        T::same([false, false, false, false], [
            $f->service->resolveManually('plugin:shop:sync', 7, 'admin'),
            $f->service->resolveManually('gibt.esnicht', 7, 'admin'),
            $f->service->resolveManually('kaputt!', 7, 'admin'),
            $f->service->resolveManually('disk.low', 7, 'web'),
        ], 'schon entwarnt, unbekannt, ungültig, fremde Herkunft: false');
        T::same(null, $f->row('disk.low')->resolved_at, 'disk.low bleibt offen');
        $f->raise('cron.stale', 'error');
        T::same([true, false], [$f->service->resolve('cron.stale'), $f->service->resolve('cron.stale')], 'resolve() liefert true nur beim Entwarnen');
        T::same(true, $f->service->acknowledge('disk.low', 5), 'disk.low vorher bestätigt');
        T::same(true, $f->service->resolveManually('disk.low', 7, 'admin'), 'bestätigten offenen Alarm entwarnen');
        T::same('5', (string) $f->row('disk.low')->acknowledged_by, 'bestehende Bestätigung bleibt');
        $f->minutes(1);
        $f->raise('disk.low', 'warning', 'system');
        T::same([null, null], [$f->row('disk.low')->resolved_at, $f->row('disk.low')->acknowledged_at], 'besteht der Zustand weiter: neue Phase, offen und unbestätigt');
    } finally {
        Hooks::removeAction('cms_alert_resolved', $hook);
    }

    // Seit 4.3.3 zählt resolveSource() nur wirklich entwarnte Alarme.
    T::same(1, $f->service->resolveSource('plugin:shop', 'Plugin deaktiviert.'), 'resolveSource(): nur der noch offene Alarm zählt');

    $off = new AlertFixture(alertDatabase(), ['alerts.send_resolved' => '0']);
    $off->raise('update.failed', 'error', 'update');
    T::same(true, $off->service->resolveManually('update.failed', null, 'cli'), 'ohne Entwarnungsmail: entwarnt');
    T::same([], array_values(array_filter($off->mail->keys(), static fn (string $key): bool => str_starts_with($key, 'resolved:'))), 'alerts.send_resolved = 0: keine Entwarnungsmail');
    T::same([null, false], [$off->row('update.failed')->acknowledged_by, $off->row('update.failed')->acknowledged_at === null], 'Konsole: ohne Konto bestätigt');

    // Seite Monitoring → Alarme
    $canManage = true;
    $admin = new AlertAdmin($f->service, new AlertSettings($db), static function () use (&$canManage): bool {
        return $canManage;
    }, static fn (): ?int => 7, fn (): int => $f->time, static function (): void {
    });
    $result = $admin->resolve(['alert_key' => 'cron.failed:daily']);
    T::check($result['success'] === true && str_starts_with($result['message'] ?? '', 'Alarm entwarnt und bestätigt: cron.failed:daily.'), 'Seite: entwarnt', T::export($result));
    T::same(['success' => false, 'error' => 'Der Alarm ist nicht mehr offen (schon entwarnt oder unbekannt).'], $admin->resolve(['alert_key' => 'cron.failed:daily']), 'Seite: zweites Mal');
    T::same(['success' => false, 'error' => 'Unbekannter Alarm.'], $admin->resolve(['alert_key' => ['x']]), 'Seite: Array statt Schlüssel');
    $f->raise('backup.stale', 'warning', 'backup');
    $canManage = false;
    T::same(['success' => false, 'error' => 'Für Alarme fehlt das Recht „manage_alerts“.'], $admin->resolve(['alert_key' => 'backup.stale']), 'Seite: ohne manage_alerts verweigert');
    T::same(null, $f->row('backup.stale')->resolved_at, 'ohne Recht bleibt der Alarm offen');

    // Konsole alerts:resolve
    $run = static function (CMS\Cli\Command $command, array $argv): array {
        $out = fopen('php://memory', 'w+');
        try {
            $result = $command->execute(CMS\Cli\Input::parse($argv, static fn (): array => $command->options()), new CMS\Cli\Output(CMS\Cli\Output::QUIET, $out, $out));
        } catch (CMS\Cli\UsageException $e) {
            return [2, $e->getMessage(), []];
        }

        return [$result->exitCode(), $result->code !== '' ? $result->code : $result->message, $result->data];
    };
    $cmd = new CMS\Cli\Commands\AlertsResolveCommand(static fn (): AlertService => $f->service);
    T::same([true, true], [$cmd->writes(), array_key_exists('alerts:resolve', CMS\Cli\Application::coreCommands())], 'alerts:resolve schreibt und ist ein Core-Befehl');
    $f->types = new AlertTypes(static fn (): array => [shopAlertType(['severity' => 'error'])]);
    $f->service = $f->service([$f->notice, $f->webhook, $f->mail]);
    $f->minutes(1);
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('plugin:shop:sync:eu', 'plugin:shop', 'error', 'Abgleich hängt', '')), 'Plugin-Alarm erneut gemeldet');
    foreach ([['alerts:resolve'], ['alerts:resolve', 'backup.stale', '--source=plugin:shop'], ['alerts:resolve', 'Kaputt'], ['alerts:resolve', '--source=cron']] as $argv) {
        T::same(2, $run($cmd, $argv)[0], implode(' ', $argv) . ': Exit 2');
    }
    T::same('Genau eins angeben: <schlüssel> oder --source=plugin:<slug>.', $run($cmd, ['alerts:resolve'])[1], 'ohne Schlüssel und Quelle: Meldung');
    T::same([1, 'not_found'], array_slice($run($cmd, ['alerts:resolve', 'gibt.esnicht']), 0, 2), 'unbekannt: Exit 1');
    [$exit, $message, $data] = $run($cmd, ['alerts:resolve', '--source=plugin:shop']);
    T::same([0, 1, ['plugin:shop:sync:eu'], 'plugin:shop'], [$exit, $data['count'] ?? null, $data['alerts'] ?? null, $data['source'] ?? null], '--source: offene Alarme der Quelle entwarnt', $message);
    $row = $f->row('plugin:shop:sync:eu');
    T::same([null, false, false], [$row->acknowledged_by, $row->acknowledged_at === null, $row->resolved_at === null], 'Konsole: entwarnt und ohne Konto bestätigt');
    T::same([1, 'not_found'], array_slice($run($cmd, ['alerts:resolve', '--source=plugin:shop']), 0, 2), '--source zweites Mal: Exit 1');
    [$exit, $message, $data] = $run($cmd, ['alerts:resolve', 'backup.stale']);
    T::same([0, ['count' => 1, 'alerts' => ['backup.stale']]], [$exit, $data], 'Schlüssel: entwarnt');
    T::check(str_starts_with($message, 'Alarm entwarnt und bestätigt: backup.stale.'), 'Schlüssel: Meldung', $message);
    T::same(['resolved' => 2], $cmd->auditMetadata(CMS\Ops\RunResult::ok('', ['count' => 2])), 'Audit-Metadaten: Anzahl');
    $fresh = new AlertFixture(MariaDbTestDatabase::create('+00:00'));
    T::same([3, 'schema_pending'], array_slice($run(new CMS\Cli\Commands\AlertsResolveCommand(static fn (): AlertService => $fresh->service), ['alerts:resolve', 'disk.low']), 0, 2), 'vor v28: Exit 3');
});

// Als letzter Block: setzt PLUGIN_PATH für den Rest des Prozesses und die Singletons von PluginManager und Datenbank.
T::run('Plugin-Alarme: automatische Deaktivierung beim Laden entwarnt (Audit 4.3 ALERT-05)', static function (): void {
    $db = alertDatabase();
    $db->execute(CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4')['audit_log']);
    $f = new AlertFixture($db);
    $f->types = new AlertTypes(static fn (): array => [shopAlertType(), shopAlertType(['key' => 'plugin:broken:sync', 'severity' => 'critical'])]);
    $f->service = $f->service([$f->notice, $f->webhook, $f->mail]);
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('plugin:shop:sync', 'plugin:shop', 'warning', 'Abgleich hängt', '')), 'Alarm des Plugins shop');
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('plugin:broken:sync', 'plugin:broken', 'warning', 'Abgleich hängt', '')), 'kritischer Alarm des Plugins broken');
    T::same(AlertOutcome::Delivered, $f->raise('cron.stale'), 'Core-Alarm');
    $db->execute("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('active_plugins', ?, 1)", [json_encode(['shop', 'broken'])]);

    // „shop“ ohne Ordner (Startdatei fehlt), „broken“ wirft beim Laden.
    $dir = sys_get_temp_dir() . '/cms-alert05-' . getmypid() . '/';
    mkdir($dir . 'broken', 0777, true);
    file_put_contents($dir . 'broken/broken.php', "<?php\nthrow new RuntimeException('kaputt');\n");
    defined('PLUGIN_PATH') || define('PLUGIN_PATH', $dir);
    $previous = [];
    foreach ([[CMS\Database::class, $db], [AlertService::class, $f->service], [CMS\Services\OptionStore::class, null], [CMS\PluginManager::class, null]] as [$class, $value]) {
        $property = new ReflectionProperty($class, 'instance');
        $previous[] = [$property, $property->getValue()];
        $property->setValue(null, $value);
    }
    try {
        T::same($dir, PLUGIN_PATH, 'Pluginordner der Probe');
        CMS\PluginManager::instance()->loadPlugins();
        // Seit 4.4.3 (V50-56) pausiert ein Ladefehler das Plugin, statt es auszuschalten.
        T::same('["broken"]', (string) $db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'active_plugins'"), 'Startdatei fehlt: deaktiviert; Ladefehler: bleibt eingeschaltet');
        T::same(['broken'], array_keys(CMS\PluginGuard::paused()), 'Ladefehler: pausiert');
        T::check($f->row('plugin:shop:sync')->resolved_at !== null, 'Startdatei fehlt: Alarm entwarnt');
        T::check($f->row('plugin:broken:sync')->resolved_at !== null, 'Ladefehler: Alarm entwarnt');
        T::same(null, $f->row('cron.stale')->resolved_at, 'Core-Alarm bleibt offen');
        T::same(0, $f->service->resolveSource('plugin:shop'), 'nichts mehr offen');
        $last = $f->mail->deliveries[count($f->mail->deliveries) - 1];
        T::same(['resolved:plugin:broken:sync', AlertHooks::PLUGIN_PAUSED], [$last->kind . ':' . $last->alert->key, $last->resolvedMessage], 'Entwarnungsmail für den kritischen Alarm mit Grund');
    } finally {
        foreach ($previous as [$property, $value]) {
            $property->setValue(null, $value);
        }
        @unlink($dir . 'broken/broken.php');
        @rmdir($dir . 'broken');
        @rmdir($dir);
    }
});

T::run('Audit 4.3.6 UPD-04: Alarm cron.as_root bei Cron-Lauf als root, Entwarnung beim nächsten Lauf als anderer Benutzer', static function (): void {
    $f = new AlertFixture(alertDatabase());
    $s = new EventSources(static fn (): AlertService => $f->service);
    $s->cronRanAsRoot('all', 'cron.php');
    $row = $f->row('cron.as_root');
    T::same(['cron', 'warning', null], [$row?->source, $row?->severity, $row?->resolved_at], 'cron.as_root offen, warning, Quelle cron');
    T::check(str_contains((string) $row?->message, 'crontab -u <Webserver-Benutzer> -e') && str_contains((string) $row?->message, 'CMS_CRON_ALLOW_ROOT'), 'Text nennt Crontab des Webserver-Benutzers und die Sperre ab 4.4');
    T::same('{"task":"all","source":"cron.php"}', $row?->context_json, 'Kontext: Task und Quelle');
    $s->cronRanAsUser('www-data');
    T::check($f->row('cron.as_root')?->resolved_at !== null, 'Lauf als www-data entwarnt');
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/Alerts/Sources/EventSources.php');
    T::check(str_contains($source, "Hooks::addAction('cms_cron_ran_as_root', \$sources->cronRanAsRoot(...));") && str_contains($source, "Hooks::addAction('cms_cron_ran_as_user', \$sources->cronRanAsUser(...));"), 'Quellen hängen an cms_cron_ran_as_root/_user');
});

T::finish();
