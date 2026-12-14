# 365CMS 4.3: Alerting

> **Stand:** 2026-12-07 | **Katalog:** V43-02, V43-04, V43-05 | **Ersetzt:** Abschnitt 6b in [../v4.1/06-CLI-ALERTING.md](../v4.1/06-CLI-ALERTING.md) | **Status:** Spezifikation, Freigabe über [D43-04, D43-05, D43-09](DECISIONS.md) | **Ausgeliefert:** 4.3.0 (14.12.2026)

## Begriffe

| Begriff | Bedeutung |
|---|---|
| Alarm | ein Zustand, der eine Reaktion des Betreibers braucht (Cron steht, Sicherung fehlgeschlagen, …) |
| Schlüssel | stabiler Bezeichner eines Alarms, z. B. `cron.failed:daily`; gleiche Ursache = gleicher Schlüssel |
| Auslösen (`raise`) | Quelle meldet den Zustand; kann beliebig oft passieren |
| Zustellen | Versand über Kanäle; höchstens einmal je Cooldown und Schlüssel |
| Entwarnen (`resolve`) | Quelle meldet, dass der Zustand vorbei ist |
| Bestätigen (`acknowledge`) | ein Mensch hat den Alarm gesehen; Admin-Hinweis verschwindet, Zustand bleibt bis zur Entwarnung |

Namen (aufgelöster Widerspruch zwischen STATUS und 4.1-Spezifikation): **Webhook-Ereignis `alert.raised`**,
**PHP-Hook `cms_alert_raised`** (Action) und `cms_alert_resolved`.

## Schnittstelle

```php
namespace CMS\Services\Alerts;

final class AlertService
{
    public const SEVERITIES = ['info', 'warning', 'error', 'critical']; // wie AuditLogger

    /** Meldet einen Zustand. Gibt zurück, ob zugestellt, unterdrückt oder abgelehnt wurde. */
    public function raise(Alert $alert): AlertOutcome;

    /** Entwarnung; Zustellung „behoben“ nur, wenn vorher zugestellt wurde und der Kanal das wünscht. */
    public function resolve(string $key, string $message = ''): void;

    public function acknowledge(string $key, ?int $userId): bool;

    /** Stündlich: Zusammenfassungen für unterdrückte Wiederholungen nach Ablauf des Cooldowns. */
    public function flushSuppressed(): int;

    /** @return list<array<string, mixed>> offene Alarme (nicht entwarnt), neueste zuerst */
    public function openAlerts(int $limit = 50): array;
}

final class Alert
{
    public function __construct(
        public readonly string $key,       // ^[a-z][a-z0-9_]*\.[a-z0-9_]+(?::[a-z0-9_.-]{1,60})?$, max. 120 Zeichen
        public readonly string $source,    // cron, backup, offsite, update, schema, mail_queue, security, webhook, system, plugin:<slug>
        public readonly string $severity,  // info|warning|error|critical
        public readonly string $title,     // eine Zeile, max. 150 Zeichen, ohne Personenbezug
        public readonly string $message,   // Klartext, max. 2 000 Zeichen
        public readonly array $context = [], // nur Skalare, siehe „Kontext“
    ) {}
}
```

Ein ungültiger Schlüssel, eine unbekannte Schwere oder ein zu langer Text führt nicht zur Ausnahme beim Aufrufer:
`raise()` protokolliert im Kanal `alerts` und gibt `AlertOutcome::Rejected` zurück. Alarmierung darf die Quelle nie
zum Absturz bringen; `raise()` fängt alle eigenen Fehler.

## Ablauf von `raise()`

1. Prüfen und normalisieren (Schlüssel, Schwere, Längen), Kontext durch `Redactor`.
2. `alert_state` lesen und schreiben in einem Schritt (`INSERT … ON DUPLICATE KEY UPDATE`): `last_raised_at`,
   `occurrences + 1`, Schwere auf das Maximum der offenen Phase; war der Alarm entwarnt, beginnt eine neue Phase
   (`first_raised_at = jetzt`, `resolved_at = NULL`, `acknowledged_at = NULL`, `suppressed_count = 0`).
3. Zustellen, wenn **eine** Bedingung gilt: neue Phase; Schwere gestiegen; `last_sent_at` älter als der Cooldown
   der Schwere. Sonst `suppressed_count + 1` und Ende. Umgesetzt (W3.1) mit Flatterschutz: Eine neue Phase mit
   `warning`/`info` innerhalb des Cooldowns der letzten Zustellung wird nur gezählt, ab `error` geht sie sofort hinaus.
   Damit gilt auch der aus 4.2 übernommene Cooldown der Sicherheitsmails (entwarnte Zeilen aus `capabilities_v28`).
4. Globales Budget prüfen: höchstens `alerts.max_mails_per_hour` (Standard 20) Alarm-Mails je Stunde. Darüber
   werden Mails unterdrückt und gezählt; Webhook und Admin-Hinweis laufen weiter.
5. Kanäle in fester Reihenfolge: Admin-Hinweis, Webhook, Mail. Fehler eines Kanals stoppen die anderen nicht.
6. `last_sent_at`, `suppressed_count = 0`, `last_channels` setzen; `cms_alert_raised` auslösen (mit Ergebnis) und
   Audit `alerts.raised` (Kategorie `system`, ab `error` Schwere `warning`).

Gleichzeitige Läufe (Cron und Admin) können denselben Alarm melden; der Datenbankschritt 2 entscheidet über die
Zustellung, indem nur der Lauf zustellt, dessen `UPDATE … WHERE last_sent_at IS NULL OR last_sent_at < ?` eine Zeile
ändert. Umgesetzt (W3.1) ohne Transaktion: Wege, die sofort zustellen (neue Zeile, neue Phase ab `error`, gestiegene
Schwere), setzen `last_sent_at` im selben Statement, das über sie entscheidet (`INSERT IGNORE`, `UPDATE … WHERE
resolved_at IS NOT NULL`, `UPDATE … WHERE FIELD(severity, …) < ?`); alle übrigen gehen über das bedingte `UPDATE`.

Umsetzung W3.1 (`CMS/core/Services/Alerts/`): `AlertOutcome` ist ein Enum (`Delivered`, `Suppressed`, `Rejected`),
Kanäle implementieren `AlertChannel` (`name()`, `wants()`, `deliver()`) und erhalten ein `AlertDelivery` (Art
`raised`/`resolved`, Phase, Anzahl, unterdrückte Wiederholungen). Quelle zusätzlich `payment` (W4.3). Das Mail-Budget
zählt atomar in `settings` (`alerts.mail_budget`, Wert `Y-m-d H|n` in UTC), über dem Budget `alerts.mail_budget_dropped`.
Schlüssel und Plugin-Quellen werden mit `\z` geprüft (ein abschließender Zeilenumbruch gilt nicht).

## Schweregrade, Cooldown, Schwellen

| Schwere | Cooldown (Standard) | Mail (Standard) | Webhook (Standard) | Admin-Hinweis |
|---|---|---|---|---|
| `critical` | 30 min | ja, direkt | ja | rot, bis bestätigt |
| `error` | 60 min | ja, direkt | ja | rot, bis bestätigt |
| `warning` | 240 min | ja, Warteschlange | ja | gelb, bis bestätigt oder entwarnt |
| `info` | 1 440 min | nein | nein | nein |

Cooldowns und Mindestschwere je Kanal sind einstellbar (Einstellungen unten). Mails mit `critical`/`error` gehen
direkt über `MailService::sendPlainDetailed`, weil die Warteschlange selbst Ursache des Alarms sein kann und keine
Priorität kennt. Scheitert der Direktversand, wird einmal in die Warteschlange eingestellt.

## Kanäle

| Kanal | Umsetzung | Rekursionsschutz |
|---|---|---|
| Mail | Empfänger aus `monitor_alert_email` (vorhandene Einstellung, wird zu einer Liste mit bis zu 5 Adressen erweitert). Betreff `[365CMS][<Schwere>] <Titel> – <Site-Name>`, Klartext, Link zur Alarmübersicht. Keine HTML-Mail, keine Anhänge | Alarme der Quelle `mail_queue` mit Schlüssel `mail.*` gehen nur direkt, nie über die Warteschlange |
| Webhook | `WebhookService::dispatch('alert.raised', $payload)`; Ereignis über `cms_webhook_event` registriert; Signatur, Wiederholungen und Abschaltung wie alle Webhooks. Für `critical` im Cron- oder Konsolenlauf direkt danach `deliverDue()` mit 5 s Budget | Alarme der Quelle `webhook` werden nicht per Webhook verteilt |
| Admin-Hinweis | `AdminNoticeService::registerCheck('alerts', …)` liest offene, unbestätigte Alarme aus `alert_state`; Link „Bestätigen“ (CSRF) | – |
| Hook | `cms_alert_raised` (`Alert $alert, AlertOutcome $outcome`), `cms_alert_resolved` (`string $key`) für Plugins (z. B. Chat-Dienste) | Plugins dürfen in diesen Hooks nicht `raise()` aufrufen; ein Rekursionszähler verwirft verschachtelte Aufrufe über Tiefe 1 |

Umsetzung W3.2: Kanäle unter `Alerts/Channels/`, registriert über `FeatureHooks\AlertHooks` (Filter `cms_webhook_event`,
Hinweis-Prüfung „Alarme“). Der Webhook-Kanal übernimmt nur, wenn ein aktiver Empfänger `alert.raised` abonniert hat;
`first_raised_at` ist UTC (`+00:00`). Weil der Admin-Hinweis für `error`/`critical` bis zur Bestätigung bleibt, lässt sich ein
entwarnter Alarm dieser Schweren noch bestätigen.

Webhook-Nutzlast:

```json
{
  "event": "alert.raised",
  "alert": {
    "key": "backup.failed:full",
    "source": "backup",
    "severity": "error",
    "title": "Vollsicherung fehlgeschlagen",
    "message": "Die geplante Vollsicherung wurde abgebrochen (Speicher unter 1 GB).",
    "first_raised_at": "2026-12-07T02:15:04+01:00",
    "occurrences": 3,
    "suppressed_since_last": 2,
    "context": {"type": "full", "error_code": "disk_low"}
  },
  "site": {"url": "https://example.org", "cms_version": "4.3.0"}
}
```

## Kontext

- Erlaubt sind Skalare (Zeichenketten bis 200 Zeichen, Zahlen, Wahrheitswerte) und Listen davon, höchstens 20
  Schlüssel, Tiefe 2.
- Schlüssel, die auf `password`, `pass`, `secret`, `token`, `key`, `authorization`, `cookie`, `session`, `dsn`,
  `smtp`, `iban`, `email`, `mail`, `ip`, `user_agent` enden oder sie enthalten, werden durch `[entfernt]` ersetzt.
- Werte werden zusätzlich auf Muster geprüft (Bearer-Token, `-----BEGIN`, JWT, Zugangsdaten in URLs
  `https://user:pass@`, E-Mail-Adressen, IPv4/IPv6) und ersetzt.
- Ausnahmen werden nur mit Klassenname und einem festen Fehlercode übergeben, nie mit `getMessage()` (Meldungen
  können SQL, Pfade oder Daten enthalten).

## Quellen

Für jede Quelle: Schlüssel, Schwere, Auslöser (Code-Stelle 4.2.0) und Entwarnung.

| Schlüssel | Schwere | Auslöser | Entwarnung |
|---|---|---|---|
| `cron.failed:<task>` | error | `CronRunnerService::run()` endet mit `success=false` (Status in `cron.last_status`) | nächster erfolgreicher Lauf derselben Task |
| `cron.stale` | error | Prüfer: `cron.last_run_at` älter als 2 × Intervall von `hourly` (Standard 2 h) | nächster Lauf |
| `cron.callback_failed:<hook>` | warning | einzelner Callback wirft (Isolierung seit 4.2.15, `CronRunnerService::runCronHookIsolated()`), Hook-Name ohne Argumente | nächster fehlerfreier Lauf des Hooks |
| `backup.failed:<typ>` | error | neuer Hook `cms_backup_failed` in `BackupService` (heute nur Logger) | nächste erfolgreiche Sicherung des Typs (`cms_backup_created`) |
| `backup.stale` | warning | Prüfer: letzte Sicherung älter als `alerts.backup_max_age_hours` (Standard 26 h; nur wenn mindestens eine Sicherung existiert oder ein Zeitplan eingerichtet ist) | neue Sicherung |
| `offsite.failed` | error | Hook `cms_backup_offsite_failed` (`OffsiteBackupService::fail()`) | `cms_backup_offsite_uploaded` |
| `update.critical` | critical | `UpdateService::checkCoreUpdates()` liefert `critical` | installierte Version ≥ angebotene |
| `update.failed` | error | `failInstallResult()` | nächste erfolgreiche Installation |
| `schema.pending` | warning | `DatabaseUpdateRunner::getStatus()` meldet ausstehendes Update länger als 1 h nach Core-Install | Schema aktuell |
| `schema.failed` | critical | `DatabaseUpdateRunner::run()` scheitert | erfolgreicher Lauf |
| `mail.queue_stale` | error | Prüfer: ältester `pending`-Eintrag mit `available_at <= jetzt` älter als `alerts.mail_queue_max_age_minutes` (Standard 30) | Prüfer findet nichts mehr |
| `mail.queue_poisoned` | warning | Einträge als vergiftet markiert (`releaseStaleProcessingJobs`) | Zähler 0 |
| `security.bruteforce`, `security.antispam`, `security.firewall` | warning | `SecurityAlertService::runScheduledScan()` (Schwellen bleiben dort) | Fenster ohne Überschreitung |
| `webhook.endpoint_disabled:<id>` | warning | Hook `cms_webhook_endpoint_disabled` | Endpunkt wieder aktiv |
| `disk.low` | warning / critical | Prüfer: freier Speicher unter 2 GB (warning) bzw. 1 GB (critical) – dieselben Grenzen wie die Update-Vorprüfung | über der Grenze |
| `payment.after_cancel:<bestellung>` | warning | Zahlung trifft nach Storno der Bestellung ein (`PaymentService`, Ereignis bisher nur `ignored`); dazu Admin-Hinweis, Erstattung manuell (D43-14). Umgesetzt W4.3: Ereignis `failed` mit Hinweis, Alarm nach dem Commit, auch bei einem parallelen Storno | Admin bestätigt (`AlertService::RESOLVE_ON_ACK`) |
| `system.test` | wie gewählt | `alerts:test`, Schaltfläche „Testalarm“ | sofort entwarnt |
| `plugin:<slug>:<typ>` | Standard des Typs | angemeldeter Plugin-Alarmtyp (siehe unten) | wie vom Plugin gemeldet |

Umsetzung W3.3: `Alerts/Sources/EventSources` hängt an den Hooks der Auslöser. Für die Entwarnungen kamen
`cms_cron_hook_finished` (Hook, Anzahl gescheiterter Listener), `cms_update_core_checked` (nur frische Prüfungen, nicht aus
dem Cache), `cms_update_install_failed`/`cms_update_installed`, `cms_schema_updated`, `cms_webhook_endpoint_enabled` und
`cms_webhook_endpoint_deleted` hinzu; `cms_backup_created` übergibt den Typ. `update.critical` wird entwarnt, sobald eine
frische Prüfung kein kritisches Update mehr meldet (auch wenn das Angebot nur nicht mehr als kritisch markiert ist). Ein
Prüfsummenfehler beim Update zählt zu `update.failed`, eine belegte Installationssperre nicht. Vor dem Datenbank-Update auf
v28 (`AlertService::available()` false) tun die Quellen nichts. Der Sicherheits-Scan läuft unabhängig vom Mail-Schalter
und meldet über `SecurityAlertService::reportSnapshot()`; die Texte enthalten keine (auch keine gekürzten) IP-Adressen.

Prüfer (`Sources/*Check.php`) laufen stündlich im Cron (`cms_cron_hourly`) und über `cli.php alerts:check`. Sie
dürfen höchstens 2 s brauchen und nur zählende Abfragen ausführen.

Umsetzung W3.4: `Alerts/Sources/AlertChecks` führt die Prüfer (`AlertCheck`) stündlich mit Priorität 55 aus, also vor
`flushSuppressed()` (60); jeder Prüfer läuft in eigenem `try`/`catch`, ein Fehler erscheint im Log-Kanal `alerts` nur mit
der Ausnahmeklasse. `cron.stale` prüft zusätzlich jede Admin-Anfrage (Hinweis-Prüfung „Alarme: Cron-Ausfall“ vor dem Hinweis
„Alarme“, 5 min Cache), denn ein stehender Cron kann sich nicht selbst melden; das Intervall kommt aus
`cron.hourly_expression` (Abstand zweier Läufe, höchstens 24 h). `backup.stale` meldet nur, wenn es mindestens eine
Sicherung gibt; ein Zeitplan allein genügt nicht, weil der Core keinen Sicherungs-Zeitplan kennt. `mail.queue_poisoned`
zählt Einträge mit `error_category = stale_lock` der letzten 7 Tage. `disk.low` nimmt das knappere von CMS- und
Sicherungs-Volume. `schema.pending` liest nur die gespeicherten Schema-Stände
(`DatabaseUpdateRunner::pendingSchemaVersion()`, ohne Migrationen) und merkt sich den ersten Befund in
`alerts.schema_pending_since`; nach 1 h wird gemeldet. **Schonfrist:** In den ersten 24 h nach dem Schritt
`capabilities_v28` gehen die Prüfer-Schlüssel außer `disk.low` nur an den Admin-Hinweis (`AlertService::QUIET_KEYS`),
auch Zusammenfassungen und Entwarnungen. Ein Upgrade soll nicht wegen Altlasten mailen.

### Plugin-Alarmtypen (beschlossen 14.12.2026, D43-09)

Plugins melden ihre Alarmtypen über den Filter `cms_alert_types` an: Schlüssel (`plugin:<slug>:<typ>`), Bezeichnung,
Standard-Schwere und optionale Schwellen (Name, Einheit, Standardwert, Grenzen). *Monitoring → Alarme* zeigt sie in
einem eigenen Abschnitt je Plugin mit Ein/Aus, Schwere und Schwellen wie die Core-Quellen; die Werte liegen in
`settings` unter `alerts.plugin.<slug>.<typ>.*`. `AlertService::raise()` lehnt Plugin-Schlüssel ab, die nicht
angemeldet oder abgeschaltet sind, und liefert dem Plugin die eingestellten Schwellen über `AlertService::threshold()`.
Ein deaktiviertes Plugin verschwindet aus der Oberfläche; seine offenen Alarme werden entwarnt.

Umsetzung W3.7: Die Registry ist `Alerts\AlertTypes`. Sie liest den Filter einmal je Anfrage, verwirft ungültige
Einträge (Schlüssel, Bezeichnung über 80 Zeichen, Schwere, mehr als fünf Schwellen, Schwellen außerhalb 0 bis
10 000 000 oder mit `min` > `default` > `max`, Doppelte, mehr als 100 Typen) und vermerkt sie im Log-Kanal `alerts`.
Ein Plugin-Schlüssel darf hinter dem Typ einen Zusatz tragen (`plugin:shop:sync:eu`); Ein/Aus, Schwere und Schwellen
gelten für den Typ. `raise()` lehnt unter einer Plugin-Quelle Core-Schlüssel ab, ebenso unbekannte und abgeschaltete
Typen und Typen unter fremder Quelle; die eingestellte Schwere ersetzt die gemeldete. Neu sind
`AlertService::threshold($schlüssel, $name)` und `resolveSource('plugin:<slug>')`; `FeatureHooks\AlertHooks` hängt
diese an `plugin_deactivated` und `plugin_deleted`. Da ein deaktiviertes Plugin den Filter nicht mehr bedient, fehlt
es danach in der Oberfläche von selbst; seine Einstellungen bleiben in `settings` für eine spätere Aktivierung.

## Übergang von `SecurityAlertService`

- Scan, Schwellen, Fenster und Einstellungen (`security_alert_*`) bleiben. Nur Zustellung und Cooldown wandern in
  den `AlertService`; `security_alert_cooldown_minutes` wird zum Cooldown der drei Sicherheitsschlüssel.
- `monitor_email_notifications_enabled` und `security_email_notifications_enabled` schalten weiterhin den Mail-Kanal
  für System- bzw. Sicherheitsquellen.
- `security_alerts.last_sent` wird beim Upgrade einmal in `alert_state` übernommen, damit nach dem Update nicht
  sofort alle Sicherheitsmails erneut kommen.
- Audit-Aktionen `security.alerts.sent`/`send_failed` bleiben als Alias erhalten, bis 4.4.

## Einstellungen

Seite *Monitoring → E-Mail-Benachrichtigungen* (`/admin/monitor-email-alerts`) wird zu *Monitoring → Alarme*; die
Route bleibt, ein Abschnitt „Offene Alarme“ kommt hinzu.

| Schlüssel (`settings`) | Standard | Bedeutung |
|---|---|---|
| `monitor_alert_email` | leer | Empfänger, bis zu 5 Adressen, Komma-getrennt |
| `alerts.mail_min_severity` | `warning` | Mindestschwere für Mail |
| `alerts.webhook_min_severity` | `warning` | Mindestschwere für Webhook |
| `alerts.cooldown_minutes.<schwere>` | 30 / 60 / 240 / 1440 | Cooldown je Schwere |
| `alerts.max_mails_per_hour` | 20 | globales Mail-Budget |
| `alerts.send_resolved` | `1` | Entwarnungsmail für zuvor zugestellte `error`/`critical` |
| `alerts.backup_max_age_hours` | 26 | Schwelle `backup.stale` |
| `alerts.mail_queue_max_age_minutes` | 30 | Schwelle `mail.queue_stale` |

Berechtigung: Ansehen mit `manage_system`, Ändern und Bestätigen mit `manage_alerts` (neu, Standard nur Rolle
`admin`; [D43-05](DECISIONS.md#d43-05--alarmkanäle-und-berechtigung)).

Umsetzung W3.5: Die Logik liegt in `Alerts\AlertAdmin`, das Admin-Modul ruft sie nur auf. Ansehen ist abweichend an
den Zugang aller Monitoring-Seiten gebunden (Admin mit `manage_settings`); einen eigenen Zugang mit `manage_system` nur
für diese Seite gibt es nicht. Ändern, Bestätigen und Testalarm verlangen zusätzlich `manage_alerts`, geprüft an der
Aktion und noch einmal in `AlertAdmin`; ohne das Recht sind die Formulare gesperrt. Die Liste zeigt dieselben Alarme
wie der Admin-Hinweis (offene und unbestätigte entwarnte `error`/`critical`). Der Testalarm `system.test` löscht vor
dem Auslösen seine alte Zeile, damit jeder Test eine neue Phase beginnt und nicht im Cooldown zurückgehalten wird.
`monitor_alert_email` wird beim Speichern geprüft (höchstens fünf gültige Adressen); die Test-E-Mail geht an die erste.

## Aufbewahrung

Entwarnte Alarme werden nach 90 Tagen aus `alert_state` gelöscht (neue Regel `alert_state` im
`DataRetentionService`, über `cms_data_retention_days` änderbar). Offene Alarme bleiben.
