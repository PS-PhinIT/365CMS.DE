<?php
/**
 * Tests der Alarmierung (4.3.0, W3.1): `CMS\Services\Alerts\AlertService` mit Entprellung, Mail-Budget,
 * Rekursionsschutz, Redaktion, Hooks und `alert_state`.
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
use CMS\Services\Alerts\AlertChannel;
use CMS\Services\Alerts\AlertDelivery;
use CMS\Services\Alerts\AlertOutcome;
use CMS\Services\Alerts\AlertSchema;
use CMS\Services\Alerts\AlertService;
use CMS\Services\Alerts\AlertSettings;
use CMS\Services\Alerts\Channels\AdminNoticeChannel;
use CMS\Services\Alerts\Channels\MailChannel;
use CMS\Services\Alerts\Channels\WebhookChannel;
use CMS\Services\DataRetentionService;
use CMS\Services\FeatureHooks\AlertHooks;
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
            }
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
    foreach (['', 'cron', 'Cron.failed', 'cron.failed:', 'cron.failed:a b', '1cron.x', 'cron..x', 'cron.failed:' . str_repeat('a', 61), "cron.stale\n", 'plugin:shop:sync', 'cron.x:' . str_repeat('a', 55) . '.' . str_repeat('b', 60)] as $key) {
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

    AlertHooks::register();
    T::same('Alarm ausgelöst', WebhookService::events()['alert.raised'] ?? null, 'Webhook-Ereignis alert.raised über cms_webhook_event');
    $checks = (new ReflectionProperty(CMS\Services\AdminNoticeService::class, 'registeredChecks'))->getValue();
    T::check(isset($checks['Alarme']), 'Hinweis-Prüfung „Alarme“ registriert');
    T::same(null, $checks['Alarme'](), 'ohne Datenbank: kein Hinweis, keine Ausnahme');
    T::check(in_array(AlertHooks::class, (new ReflectionClassConstant(CMS\Services\FeatureHooks\Registry::class, 'FEATURES'))->getValue(), true), 'AlertHooks in der Registry');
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
    T::same(['alert_key' => 'cron.failed:daily', 'alert_source' => 'cron', 'alert_severity' => 'error', 'channels' => ['admin_notice', 'webhook', 'mail'], 'suppressed_since_last' => 0], $metadata, 'Audit-Metadaten');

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
    T::same(['disk.low', 'offsite.failed', 'cron.stale'], array_map(static fn (array $a): string => $a[2]['alert_key'], $ack), 'Audit je Bestätigung');
    T::same(['alerts.acknowledged', 'Alarm bestätigt: disk.low', ['alert_key' => 'disk.low'], 'info'], $ack[0], 'Audit-Eintrag');
    $f->minutes(1);
    $f->raise('disk.low', 'critical', 'system');
    T::check($f->row('disk.low')->acknowledged_at !== null, 'Wiederholung in der Phase lässt die Bestätigung stehen');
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
    T::same(20, count($f->mail->deliveries), 'höchstens 20 Mails je Stunde');
    T::same(50, count($f->notice->deliveries), 'Admin-Hinweis für alle 50 Schlüssel');
    T::same(50, count($f->webhook->deliveries), 'Webhook für alle 50 Schlüssel');
    $hour = gmdate('Y-m-d H', $f->time);
    T::same($hour . '|20', $f->db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.mail_budget'"), 'Budget-Zähler');
    T::same($hour . '|30', $f->db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.mail_budget_dropped'"), 'unterdrückte Mails gezählt');
    T::same('admin_notice,webhook', $f->row('cron.failed:task49')->last_channels, 'über dem Budget: ohne mail');
    T::same(950, (int) $f->db->get_var('SELECT SUM(suppressed_count) FROM cms_alert_state'), 'Wiederholungen gezählt');

    $f->time = gmmktime(11, 0, 0, 12, 7, 2026);
    $f->raise('cron.failed:neu', 'error');
    T::same(21, count($f->mail->deliveries), 'neue Stunde: Budget wieder frei');
    T::same(gmdate('Y-m-d H', $f->time) . '|1', $f->db->get_var("SELECT option_value FROM cms_settings WHERE option_name = 'alerts.mail_budget'"), 'Zähler der neuen Stunde');

    $g = new AlertFixture(alertDatabase(), ['alerts.max_mails_per_hour' => '2']);
    foreach (['a', 'b', 'c'] as $k) {
        $g->raise('cron.failed:' . $k, 'error');
    }
    T::same(2, count($g->mail->deliveries), 'eingestelltes Budget 2');
    $g->service->resolve('cron.failed:a');
    T::same(2, count($g->mail->deliveries), 'Entwarnungsmail zählt ebenfalls gegen das Budget');
});

T::run('Kanalfehler stoppen die anderen nicht', static function (): void {
    $db = alertDatabase();
    $f = new AlertFixture($db);
    $f->mail->mode = 'throw';
    $f->notice->mode = 'fail';
    $service = $f->service([$f->mail, $f->notice, $f->webhook]);
    T::same(AlertOutcome::Delivered, $service->raise(new Alert('backup.failed:database', 'backup', 'error', 'Datenbanksicherung fehlgeschlagen', 'Abbruch.')), 'Delivered trotz werfendem Mail-Kanal');
    T::same([0, 1, 1], [count($f->mail->deliveries), count($f->notice->deliveries), count($f->webhook->deliveries)], 'Webhook und Admin-Hinweis trotzdem');
    T::same('webhook', $f->row('backup.failed:database')->last_channels, 'nur erfolgreiche Kanäle');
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
    T::same(AlertOutcome::Delivered, $f->service->raise(new Alert('disk.low', 'plugin:shop', 'warning', "Zwei\nZeilen  Titel", "\x07Text\r\nmit Umbruch ")), 'Plugin-Quelle angenommen');
    T::same(['Zwei Zeilen Titel', "Text\nmit Umbruch"], [$f->row('disk.low')->title, $f->row('disk.low')->message], 'Titel einzeilig, Text ohne Steuerzeichen');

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

T::finish();
