# 365CMS 4.3: Spezifikation Echtzeit-Alerting (V43-02, V43-04, V43-05)

> **Stand:** 2026-12-08 | **Ausgangsbasis:** 4.2.0 / Schema v27 | **Ziel:** 4.3.0 / Schema v28 | **Status:** Spezifikation freigegeben, Umsetzung offen
> **Ersetzt:** Abschnitt 6b der historischen [v4.1-Spezifikation](../v4.1/06-CLI-ALERTING.md)
> **Entscheidungen:** [DECISIONS.md](DECISIONS.md) D43-04, D43-05, D43-07

## English (summary)

One `AlertService` receives normalised alert events from cron, backup, offsite upload, update check, security scan,
mail queue, webhooks, disk and schema checks. Each event has a stable key, a severity (`info`, `warning`,
`critical`), a redacted context and a source. `alert_state` (schema v28) de-duplicates per key, applies a cooldown per
severity, counts suppressed repeats and records resolution and acknowledgement. Channels are e-mail (mail queue, direct
fallback), signed webhooks (`alert.raised`, `alert.resolved`) and a persistent admin notice. The existing
`SecurityAlertService` becomes a source instead of mailing on its own.

## Deutsch

### 1. Abgleich mit dem 4.2.0-Code

| Vorhanden | Ort | Verhältnis zu 4.3 |
|---|---|---|
| Sicherheits-Sammelmail mit Schwellen, Fenster und Cooldown (Brute Force, Antispam, Firewall) | `CMS/core/Services/SecurityAlertService.php` (Einstellungsgruppe `security_alerts`, Cooldown-Standard 180 min, Empfänger `monitor_alert_email`) | wird **Quelle**: `runScheduledScan()` ruft `AlertService::raise()` statt `dispatchAlertMail()`; Schwellen und Oberfläche bleiben |
| Admin-Hinweise (Cron, Backup, Core-/Plugin-Updates), 5-min-Cache | `AdminNoticeService` mit `registerCheck()` und `makeNotice()` (`info`/`warning`/`danger`) | Kanal „Admin“ registriert einen Check `alerts`, der offene, unbestätigte Alerts anzeigt |
| Signierte ausgehende Webhooks mit Wiederholung und automatischer Deaktivierung | `WebhookService::EVENTS`, `dispatch()`, Filter `cms_webhook_event`, Aktion `cms_webhook_endpoint_disabled` | zwei neue Ereignisse `alert.raised`, `alert.resolved`; `cms_webhook_endpoint_disabled` wird Quelle |
| Offsite-Fehler als Webhook | Ereignis `backup.offsite_failed` | bleibt; zusätzlich Alert `backup.offsite_failed` |
| Mail-Warteschlange mit Statistik | `MailQueueService::getStats()`, `enqueuePlainStrict()` | Kanal und Quelle (`mail.queue_stuck`) |
| Laufstatus des Cron | `CronRunnerService::recordRunStatus()` | Quelle `cron.failed:<task>` |

Es entsteht **kein** zweites Monitoring-System: Alerting bündelt vorhandene Signale und stellt sie zu.

### 2. Ereignis

```php
namespace CMS\Services\Alerts;

final class AlertEvent
{
    public function __construct(
        public readonly string $key,        // z. B. "cron.failed:daily"
        public readonly string $severity,   // info | warning | critical
        public readonly string $source,     // cron | backup | offsite | update | security | mail | webhook | disk | schema | test | <plugin-slug>
        public readonly string $title,      // kurz, ohne Personendaten
        public readonly string $message,    // ein bis drei Sätze
        public readonly array  $context = [] // wird vor Speicherung und Versand redigiert (§6)
    ) {}
}

AlertService::getInstance()->raise(AlertEvent $event): AlertOutcome;   // sent | suppressed | below_threshold | disabled | invalid
AlertService::getInstance()->resolve(string $key, string $note = ''): bool;
AlertService::getInstance()->acknowledge(string $key, int $userId): bool;
```

- **Schlüssel:** `^[a-z0-9_-]+(\.[a-z0-9_-]+)+(:[a-z0-9_.-]{1,40})?$`, höchstens 120 Zeichen. Der Teil nach `:` trennt
  Ausprägungen (Aufgabe, Endpunkt-ID), nie Personendaten oder IP-Adressen.
- **Schwere:** `info` < `warning` < `critical`. Zuordnung zu Admin-Hinweisen: `info`→`info`, `warning`→`warning`,
  `critical`→`danger`.
- **Hooks:** Aktion `cms_alert_raised(array $event, string $outcome)` nach der Entscheidung, Aktion
  `cms_alert_resolved(string $key, array $state)`, Filter `cms_alert_event(array $event)` darf nur Schwere erhöhen oder
  das Ereignis verwerfen (gleiche Regel wie Sicherheitsfilter aus AP-09: Filter verschärfen, lockern nie still).

### 3. Quellen 4.3.0 (V43-04)

| Schlüssel | Schwere | Auslöser (vorhandene Stelle) | Entwarnung |
|---|---|---|---|
| `cron.failed:<task>` | warning, ab 3. Fehlschlag in Folge critical | `CronRunnerService::recordRunStatus(false, …)` | nächster erfolgreicher Lauf derselben Aufgabe |
| `cron.stale` | warning > 2 h, critical > 24 h ohne erfolgreichen Lauf | Prüfung bei `system:health`, im Admin-Check und am Ende jedes Cron-Laufs | erfolgreicher Lauf |
| `backup.failed` | critical | `BackupService::createFullBackup()`/`createStandaloneDatabaseBackup()` mit Fehler | nächstes erfolgreiches Backup |
| `backup.stale` | warning | letztes Backup älter als Einstellung (Standard 7 Tage) | neues Backup |
| `backup.offsite_failed` | warning, nach Ausschöpfen der Wiederholungen critical | `OffsiteBackupService::uploadBackup()`/`retryPending()` | erfolgreicher Upload |
| `update.core_available` | info; critical, wenn das Manifest den Eintrag als Sicherheitsupdate kennzeichnet | `UpdateService::checkCoreUpdates()` | installierte Version ≥ angebotene |
| `security.bruteforce`, `security.antispam`, `security.firewall` | warning | `SecurityAlertService::runScheduledScan()` (vorhandene Schwellen) | Fenster ohne Überschreitung |
| `mail.queue_stuck` | warning > 30 min, critical > 4 h älteste fällige Nachricht | Cron-Mailschritt, `system:health` | Warteschlange leer bzw. jünger als Schwelle |
| `webhook.endpoint_disabled:<id>` | warning | Aktion `cms_webhook_endpoint_disabled` | Endpunkt wieder aktiv |
| `disk.low` | warning < 10 %, critical < 3 % oder < 500 MB frei auf dem Laufzeitdatenträger | `system:health`, täglicher Cron | Schwelle wieder unterschritten |
| `schema.drift` | critical | `DatabaseUpdateRunner::missingSchemaElements()` nicht leer | Schema vollständig |
| `alerts.test` | info | `alerts:test`, Knopf in der Oberfläche | sofort |

Totmann-Problem: Läuft der Cron gar nicht, kann er `cron.stale` nicht melden. Abhilfe in 4.3: Prüfung im Admin-Check
(sichtbar beim nächsten Login) und `php CMS/cli.php system:health --json` für externes Monitoring mit Exitcode. Ein
Herzschlag an einen externen Dienst ist **nicht** Teil von 4.3.

### 4. Zustand und Deduplizierung (Schema v28)

```sql
CREATE TABLE IF NOT EXISTS {p}alert_state (
    alert_key          VARCHAR(120)  NOT NULL,
    source             VARCHAR(40)   NOT NULL,
    severity           VARCHAR(10)   NOT NULL,
    title              VARCHAR(190)  NOT NULL,
    first_raised_at    DATETIME      NOT NULL,
    last_raised_at     DATETIME      NOT NULL,
    last_sent_at       DATETIME      NULL,
    raised_count       INT UNSIGNED  NOT NULL DEFAULT 1,
    suppressed_count   INT UNSIGNED  NOT NULL DEFAULT 0,
    resolved_at        DATETIME      NULL,
    acknowledged_at    DATETIME      NULL,
    acknowledged_by    INT UNSIGNED  NULL,
    last_context_json  TEXT          NULL,
    PRIMARY KEY (alert_key),
    KEY idx_open (resolved_at, severity),
    KEY idx_last_raised (last_raised_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

- **Zeitspalten in UTC**, von PHP gesetzt (`gmdate('Y-m-d H:i:s')`), nie `NOW()`: `Database` setzt `time_zone` auf den
  PHP-Offset (`CMS/core/Database.php:110`), Vergleiche mit `NOW()` wären bei Sommerzeitwechseln falsch (vgl. AP-10.6).
- **Ablauf `raise()`:** Schlüssel prüfen → Kontext redigieren → `INSERT … ON DUPLICATE KEY UPDATE` (atomar,
  `raised_count + 1`, `resolved_at = NULL`) → Cooldown prüfen (`last_sent_at` + Cooldown der aktuellen Schwere
  > jetzt **und** Schwere nicht gestiegen) → bei Unterdrückung `suppressed_count + 1`, sonst Kanäle bedienen,
  `last_sent_at` setzen, `suppressed_count = 0`. Eine **Erhöhung** der Schwere umgeht den Cooldown.
- **Cooldown-Standard:** `info` 240 min, `warning` 60 min, `critical` 15 min; einstellbar je Schwere (5–1440 min).
  Nach dem Cooldown enthält die nächste Meldung „trat seit der letzten Meldung n× auf“.
- **Globale Bremse:** höchstens 30 Mails je Stunde über alle Schlüssel; darüber wird pro Stunde eine Sammelmail mit
  den Schlüsseln und Zählern versandt. Webhooks unterliegen der Wiederholungslogik von `WebhookService`.
- **Aufbewahrung:** gelöste Zeilen nach 90 Tagen löschen (neue Regel `alert_state` in `DataRetentionService`, Batch über
  `deleteInBatches()`).
- **Wiedereintritt:** `raise()` setzt ein Prozess-Flag; Fehler beim Zustellen erzeugen nur einen Log-Eintrag, nie einen
  weiteren Alert (keine Schleife Mail-Queue ↔ `mail.queue_stuck`).

### 5. Kanäle (D43-05)

| Kanal | Zustellung | Schwelle (Standard) | Fehlerverhalten |
|---|---|---|---|
| E-Mail | `MailQueueService::enqueuePlainStrict()` an die Empfängerliste (`alerting_recipients`, Standard: bisher `monitor_alert_email`, sonst Admin-Adresse) | warning | Warteschlange aus oder älteste fällige Nachricht > 30 min: Direktversand über `MailService` für `critical`; Fehler nur protokollieren |
| Webhook | `WebhookService::dispatch('alert.raised' \| 'alert.resolved', $payload)` | warning | Wiederholung und Deaktivierung wie alle Webhooks; ein Alert über einen deaktivierten Endpunkt geht nicht an diesen Endpunkt |
| Admin | `AdminNoticeService::registerCheck('alerts', …)`: offene, nicht bestätigte Alerts ≥ Schwelle | info | Hinweis bleibt bis „Bestätigen“ (`acknowledge()`, CSRF-Aktion `alerts_ack`) oder Entwarnung |

Entwarnungen (`resolve()`) gehen nur an Kanäle, die sie aktiviert haben (Standard: Webhook ja, Mail nein, Admin
entfernt den Hinweis).

Webhook-Nutzlast `alert.raised`:

```json
{ "event": "alert.raised", "key": "backup.failed", "severity": "critical", "source": "backup",
  "title": "Backup fehlgeschlagen", "message": "…", "raised_count": 3, "suppressed_count": 2,
  "first_raised_at": "2026-12-08T02:15:04Z", "last_raised_at": "2026-12-08T03:15:02Z",
  "context": { "type": "full", "error_code": "zip_failed" }, "site": "https://example.org" }
```

### 6. Redaktion (V43-05)

`CMS\Services\Alerts\AlertRedactor::redact(array $context): array` gilt für Speicherung, Mail, Webhook, Admin und
CLI-Ausgabe:

- nur skalare Werte und Listen skalarer Werte, Tiefe ≤ 2, höchstens 20 Schlüssel, JSON ≤ 4 KB;
- Schlüssel, die auf `pass|secret|token|key|auth|cookie|signature|session|credential|dsn` passen → `***`;
- Werte, die wie JWT, `Bearer …`, AWS-Schlüssel (`AKIA…`), private Schlüssel (`-----BEGIN`) oder URL mit
  Zugangsdaten (`scheme://user:pass@`) aussehen → `***`; Abfrageparameter in URLs werden entfernt;
- E-Mail-Adressen maskiert (`a***@example.org`), IP-Adressen gekürzt wie `SecurityAlertService::maskIpAddress()`;
- absolute Pfade unterhalb `ABSPATH` werden relativ, Pfade außerhalb auf den Dateinamen gekürzt;
- Zeichenketten auf 200 Zeichen gekürzt, Steuerzeichen entfernt (Log-/Mail-Header-Injection).

Ausnahmetexte (`$e->getMessage()`) gehen **nicht** ungeprüft in den Kontext, sondern als `error_code` plus gekürzte,
redigierte Meldung.

### 7. Einstellungen und Rechte

- Admin-Seite *System → Alerting* (`/admin/alerting`, Einstieg `CMS/admin/alerting.php`, Modul
  `admin/modules/system/AlertingModule.php`): Kanäle an/aus, Schwelle je Kanal, Empfänger, Cooldowns, Entwarnungen,
  Testalarm, Liste offener Alerts mit „Bestätigen“ und „Als gelöst markieren“.
- Capability `alerts.manage`: nur `admin` erhält sie bei der Migration (gleiche Regel wie `webhooks.manage`,
  `CMS/core/MigrationManager.php:311`); delegierbar über `DelegatedAdminAccess::PAGES` wie die anderen Betriebsseiten.
- Einstellungsgruppe `alerting` im `settings`-Speicher; einmalige Übernahme von `monitor_alert_email` und
  `monitor_email_notifications_enabled` aus `security_alerts`. Die Sicherheitsschwellen bleiben in `security_alerts`.
- Sprachschlüssel unter `alerting.*` in `de.yaml` und `en.yaml`.

### 8. Dateien und Inventar

| Datei | Inhalt |
|---|---|
| `CMS/core/Services/Alerts/AlertService.php` | `raise()`, `resolve()`, `acknowledge()`, Cooldown, Bremse |
| `CMS/core/Services/Alerts/AlertEvent.php`, `AlertOutcome.php` | Wertobjekte |
| `CMS/core/Services/Alerts/AlertRedactor.php` | §6 |
| `CMS/core/Services/Alerts/AlertStateRepository.php` | Zugriff auf `alert_state` |
| `CMS/core/Services/Alerts/Channels/{Mail,Webhook,AdminNotice}Channel.php` | Kanäle mit gemeinsamer Schnittstelle |
| `CMS/core/Services/Alerts/AlertSources.php` | Anbindung der Quellen aus §3 über vorhandene Hooks bzw. Aufrufe |
| `CMS/core/SchemaManager.php`, `MigrationManager.php` | Tabelle, `REQUIRED_*`, Capability, Schema v28 |
| `DOC/core/HOOKS-REFERENCE.md`, `DOC/core/DATABASE-SCHEMA.md`, `DOC/core/SERVICES.md`, `DOC/admin/…` | Inventar |
| `TESTS/alerting/run.php`, `TESTS/schema-v28/run.php` | siehe [TEST-PLAN.md](TEST-PLAN.md) |
