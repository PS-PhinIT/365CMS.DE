# 365CMS 4.3: Architektur

> **Stand:** 2026-12-07 | **Basis:** 4.2.0 / Schema v27 | **Ziel:** 4.3.0 / Schema v28 | **Status:** Planung, umsetzungsreif nach Freigabe der [Entscheidungen](DECISIONS.md)

4.3 ergänzt drei Bausteine: eine zentrale Konsole (`CMS/cli.php`), einen gemeinsamen Betriebsvertrag für Sperren,
Vorprüfung und Laufergebnis (`CMS\Ops\*`) und einen Alarmdienst (`CMS\Services\Alerts\*`). Alle drei nutzen die
vorhandenen Dienste. Neue Fachlogik entsteht nur dort, wo 4.2.0 nachweislich eine Lücke hat (siehe
[Ist-Stand](#ist-stand-420)).

## Zielbild

```text
            ┌──────────────┐   ┌──────────────┐   ┌─────────────────────┐
 Aufrufer   │  cli.php     │   │  cron.php    │   │ Admin (Module, POST)│
            └──────┬───────┘   └──────┬───────┘   └──────────┬──────────┘
                   │ Command          │ Task                  │ Aktion
                   ▼                  ▼                       ▼
            ┌───────────────────────────────────────────────────────────┐
 Vertrag    │ CMS\Ops: Preflight · JobLock · RunResult · OpsContext     │
            └───────────────────────────────────────────────────────────┘
                   │                  │                       │
                   ▼                  ▼                       ▼
 Dienste    CronRunnerService · MailQueueService · BackupService · OffsiteBackupService
            DatabaseUpdateRunner · UpdateService · CacheManager · DataRetentionService
            SearchIndexService · SecurityAlertService · UserService
                   │ Fehler, Schwellen, Zustandswechsel
                   ▼
            ┌───────────────────────────────────────────────────────────┐
 Alarm      │ AlertService::raise()/resolve() → alert_state (v28)       │
            │   Kanäle: Mail · Webhook `alert.raised` · Admin-Hinweis   │
            │   Hook: `cms_alert_raised`                                │
            └───────────────────────────────────────────────────────────┘
```

## Komponenten

| Komponente | Pfad (neu) | Aufgabe |
|---|---|---|
| Einstieg | `CMS/cli.php` | SAPI-Sperre, Update-Sperre, Bootstrap im Modus `cli`, Übergabe an `Application` |
| `CMS\Cli\Application` | `CMS/core/Cli/Application.php` | Argumente parsen, Befehl auflösen, globale Optionen, Ausgabe, Exitcode |
| `CMS\Cli\Command` | `CMS/core/Cli/Command.php` | Schnittstelle: `name()`, `description()`, `options()`, `writes(): bool`, `destructive(): bool`, `run(Input, Output): RunResult` |
| `CMS\Cli\Input`, `Output` | `CMS/core/Cli/` | Optionen, STDIN (Passwort), Text-/JSON-Ausgabe; Fortschritt nur nach STDERR |
| Core-Befehle | `CMS/core/Cli/Commands/*.php` | dünne Adapter auf vorhandene Dienste ([CLI.md](CLI.md)) |
| `CMS\Ops\JobLock` | `CMS/core/Ops/JobLock.php` | benannte `flock`-Sperren unter `cache/locks/`, Ablauf und Besitzer ([WORKER-PREFLIGHT.md](WORKER-PREFLIGHT.md)) |
| `CMS\Ops\Preflight` | `CMS/core/Ops/Preflight.php` | gemeinsame Vorprüfungen (PHP, Erweiterungen, Schreibrechte, Speicher, Schema, Wartungs-/Update-Sperre) |
| `CMS\Ops\RunResult` | `CMS/core/Ops/RunResult.php` | einheitliches Ergebnis: Status, Code, Meldung, Daten, Warnungen, Dauer |
| `CMS\Ops\OpsContext` | `CMS/core/Ops/OpsContext.php` | Quelle (`cli`, `cron`, `admin`, `web`), OS-Benutzer, Befehl; ergänzt Audit-Metadaten |
| `CMS\Ops\Redactor` | `CMS/core/Ops/Redactor.php` | entfernt Secrets und Personenbezug aus Kontext und Diagnose (V43-05) |
| `CMS\Services\Alerts\AlertService` | `CMS/core/Services/Alerts/AlertService.php` | `raise()`, `resolve()`, `acknowledge()`, Entprellung, Kanalverteilung ([ALERTING.md](ALERTING.md)) |
| `CMS\Services\Alerts\Alert` | `CMS/core/Services/Alerts/Alert.php` | unveränderliches Ereignisobjekt |
| Kanäle | `CMS/core/Services/Alerts/Channels/{Mail,Webhook,AdminNotice}Channel.php` | Zustellung je Kanal mit Schwelle und Rekursionsschutz |
| Alarmquellen | `CMS/core/Services/Alerts/Sources/*.php` | Prüfer für Zustände ohne eigenes Ereignis (Backup-Alter, Warteschlangen-Alter, Cron-Ausfall) |
| Admin | `CMS/admin/monitor-email-alerts.php` (erweitert) | Kanäle, Schwellen, offene Alarme, Bestätigen, Testalarm |

Namensräume folgen dem vorhandenen Autoloader (`CMS\Services\*` unter `core/Services/`); für `CMS\Cli` und `CMS\Ops`
wird die Zuordnung `core/Cli/` bzw. `core/Ops/` ergänzt. Keine neue Bibliothek.

## Ladeweg der Konsole

1. `cli.php` prüft als erste Anweisung `PHP_SAPI === 'cli'`; sonst `http_response_code(404)` und Ende, noch vor
   `config.php`. Zusätzlich sperren `.htaccess` und das nginx-Beispiel die Datei. `cron.php` und `update.php` haben
   einen geprüften Web-Modus (Token bzw. Admin mit MFA) und bleiben deshalb erreichbar.
2. Läuft ein Core-Update (`cache/.update.lock`, TTL 300 s), endet jeder Befehl außer `status` mit Exitcode 75 –
   dieselbe Regel wie `cron.php` (Zeilen 7–36), `index.php` und `orders.php`.
3. `config.php` meldet zu altes PHP, fehlende `config/app.php` oder Platzhalter bereits heute auf STDERR mit Exit 1.
4. `Bootstrap` im Modus `cli`: keine Sitzung (`Security::init` entfällt), kein Router, kein Theme. Plugins laden wie
   in `cron.php`; mit `--no-plugins` setzt `cli.php` die Konstante `CMS_CLI_NO_PLUGINS`, die `Bootstrap` vor dem
   Plugin-Laden prüft (Rettungsweg, wenn ein Plugin die Installation lahmlegt).
5. `Application` löst den Befehl auf, prüft Optionen, ruft bei schreibenden Befehlen `Preflight` und `JobLock`, führt
   aus, schreibt Audit und gibt das `RunResult` als Text oder JSON aus.

## Verhältnis zu `cron.php` und `update.php`

| Einstieg | 4.2.0 | 4.3.0 |
|---|---|---|
| `cron.php` (CLI) | eigene Argumente, keine Authentifizierung, Exit 0/1/75 | bleibt aufrufkompatibel; intern dieselbe `JobLock`/`RunResult`-Logik wie `cli.php cron:run`. Bestehende Crontab-Zeilen laufen unverändert |
| `cron.php` (Web) | Token (`mail.queue_cron_token`), GET/HEAD | unverändert; Abfrage-Token über HTTP bleibt Warnung |
| `update.php` (CLI) | `--status`/`--dry-run` = Status, sonst Lauf; keine Sperre, kein Audit | wird zum Alias von `cli.php schema:status` bzw. `schema:update`; erhält Sperre und Audit |
| `update.php` (Web) | Admin, `manage_settings`, MFA, CSRF | unverändert, nutzt aber dieselbe Sperre wie die Konsole |

## Ist-Stand 4.2.0

Nachgeprüft am 07.12.2026 gegen den Code (Zeilenangaben relativ zu `CMS/`):

| Thema | Befund | Folge für 4.3 |
|---|---|---|
| Konsole | keine `cli.php`, kein `getopt`, kein `CMS\Cli` | neu |
| Cron-Sperren | `flock` auf `cache/.cron-run.lock` und `cache/.cron-mail.lock` (`CronRunnerService.php:24–25, 464–484`) | in `JobLock` überführen, Dateinamen bleiben lesbar |
| Mail-Warteschlange im Admin | „Jetzt verarbeiten“ ruft `processDueJobs(…, 'admin-manual', true)` ohne `.cron-mail.lock` (`MailSettingsModule.php:413`) | Sperre nachziehen (Doppelversand-Risiko) |
| Datenbank-Update | `DatabaseUpdateRunner::run()` ohne Sperre und Audit, Fehler nur `error_log` (`DatabaseUpdateRunner.php:82, 127`) | Sperre, Audit, Alarm |
| Backup | keine Sperre, kein Fehler-Hook, kein gespeicherter Fehlerdatensatz; Erfolg: Hook `cms_backup_created` | Sperre, Hook `cms_backup_failed`, Alarm |
| Core-Update | `flock` auf `cache/.update-install.lock`, Wartungssperre `cache/.update.lock`; keine Sicherung vor dem Update; Schema-Update nach Core-Install nicht automatisch | Preflight schlägt Sicherung vor; Schema-Status nach Install prüfen |
| Cron-Fehler | seit 4.2.15 je Listener über `Hooks::doActionIsolated()` (vorher brach eine Ausnahme stündlich den Lauf, täglich den ganzen Hook ab); Fehler nur im Log und als „Fehlgeschlagene Schritte“, kein Alarm | Fehlerisolierung je Callback, Alarm je Task |
| Sicherheitsalarme | `SecurityAlertService`: eigene Schwellen, Cooldown in `security_alerts.last_sent`, nur Mail | wird Quelle von `AlertService`, Einstellungen bleiben |
| Admin-Hinweise | `AdminNoticeService` berechnet bei jedem Lesen (Cache 300 s), nichts persistent | Alarmkanal „Admin-Hinweis“ liest `alert_state` |
| Webhooks | Ereignisnamen erweiterbar über `cms_webhook_event` (Muster erlaubt `alert.raised`); Zustellung nur über Cron (`deliverDue`, 20 s) | Kanal „Webhook“ |
| Audit | `AuditLogger::log(category, action, description, entityType, entityId, metadata, severity)`; keine Quellenspalte | Quelle in `metadata` (D43-02) |

## Grenzen

- Keine zweite Warteschlange, kein Daemon, kein Dauerprozess: alle Läufe bleiben kurz und sperrbar.
- Kein Umbau von Cron-Zeitplänen (`cron.hourly_expression`, `cron.daily_expression`).
- Keine 4.4-Vorarbeiten im Schema (Custom Fields, Sprachen, Vorschau, API-Schlüssel), siehe [D43-07](DECISIONS.md#d43-07--44-grenze).
- Plugins erweitern Befehle und Alarmquellen nur über Filter und Hooks; Core-Befehle sind nicht überschreibbar.
