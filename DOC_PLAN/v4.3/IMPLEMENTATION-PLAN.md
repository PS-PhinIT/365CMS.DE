# 365CMS 4.3: Umsetzungsplan

> **Stand:** 2026-12-13 | **Reihenfolge:** W0 → W1 → (W2 ∥ W3) → W4 | **Status:** in Umsetzung (W1.1 erledigt), Freigabe W0.1 offen

Jedes Arbeitspaket ist ein eigener Pull Request mit Code, Tests, Doku (`DOC/`) und einer eigenen Unterversion im Changelog:
W1.1 ist 4.3.0, die folgenden Pakete zählen in der Reihenfolge ihres Merges weiter (4.3.1, 4.3.2, …).
Größen: **S** bis 1 Tag, **M** 2–3 Tage, **L** 4–5 Tage (eine Person, inklusive Tests und Doku).

## W0 · Freigabe

| Paket | Inhalt | Ergebnis |
|---|---|---|
| W0.1 | [DECISIONS.md](DECISIONS.md) D43-01 bis D43-06, D43-08 bis D43-10 freigeben | Status „beschlossen“ je Zeile |
| W0.2 | Gate-Punkte aus [CARRYOVER-4.2X.md](CARRYOVER-4.2X.md) einplanen (4.2.x-Linie) | Zuordnung zu Patch-Versionen |
| W0.3 | 42X-03: MariaDB-Lauf in der CI | erledigt 07.12.2026: CI-Job mit MariaDB 10.11 grün |

## W1 · Betriebsvertrag (V43-03, V43-05)

| Paket | Inhalt | Dateien | Größe | Abhängig |
|---|---|---|---|---|
| W1.1 | `JobLock`, Sperrverzeichnis, Übergang alter Sperrdateien; **erledigt 13.12.2026 (4.3.0)** | `core/Ops/JobLock.php`, `core/Ops/JobLockException.php`, `CronRunnerService` (der PSR-4-Autoloader findet `CMS\Ops` ohne Änderung) | M | W0 |
| W1.2 | Sperren nachziehen: Admin-Warteschlange, `DatabaseUpdateRunner`, `BackupService`, `DataRetentionService`, `UpdateService` | `MailSettingsModule.php`, `DatabaseUpdateRunner.php`, `BackupService.php`, `DataRetentionService.php`, `UpdateService.php` | M | W1.1 |
| W1.3 | `Preflight` mit Profilen; Update-Prüfungen aus `UpdatesModule` verschieben | `core/Ops/Preflight.php`, `admin/modules/system/UpdatesModule.php` | M | W1.1 |
| W1.4 | `RunResult`, `OpsContext`, `Redactor`; Audit-Metadaten `source` | `core/Ops/*.php`, `AuditLogger.php` (nur Metadaten-Zusammenführung) | M | – |
| W1.5 | Alarm-Anbindung der Cron-Fehlerisolierung (Isolierung selbst seit 4.2.15), Hook `cms_backup_failed`, Audit und Fehlerlog in `DatabaseUpdateRunner` | `CronRunnerService.php`, `BackupService.php`, `DatabaseUpdateRunner.php` | S | – |

**Gate W1:** Sperr- und Preflight-Fälle aus dem [Testplan](TEST-PLAN.md#sperren-und-vorprüfung-ops) grün; Admin- und
Cron-Verhalten unverändert bis auf die nachgezogenen Sperren.

## W2 · Konsole (V43-01)

| Paket | Inhalt | Größe | Abhängig |
|---|---|---|---|
| W2.0 | `cli.php`, `Application`, `Command`, `Input`/`Output`, Hilfe, Exitcodes, JSON-Rahmen, root-Sperre, `--no-plugins`, `.htaccess`/nginx-Regel, Audit-Rahmen | L | W1.4 |
| W2.1 | `status`, `check`, `diagnose`, `maintenance:*`, `cache:*`, `cron:*`, `queue:*` | M | W2.0, W1.1–W1.3 |
| W2.2 | `schema:*`, `update:check`, `update:preflight`, `backup:create/list/verify/offsite-retry`; `update.php` als Alias | M | W2.0, W1.2, W1.3 |
| W2.3 | `search:reindex`, `sitemap:regenerate`, `webhooks:deliver`, `retention:run`, `user:*` | M | W2.0 |
| W2.4 | `backup:restore` (nur wenn D43-08 so beschlossen) | M | W2.2 |
| W2.5 | Filter `cms_cli_commands`, Plugin-Befehle, Beispiel in der Plugin-Doku | S | W2.0 |

**Gate W2:** Konsolen-Fälle grün; `cron.php` und `update.php` verhalten sich für bestehende Aufrufe wie 4.2.0.

## W3 · Alarme (V43-02, V43-04)

| Paket | Inhalt | Größe | Abhängig |
|---|---|---|---|
| W3.0 | Schema v28: `alert_state`, `capabilities_v28`, Integritätsvertrag, Übernahme `security_alerts.last_sent` | M | W0.3 |
| W3.1 | `AlertService`, `Alert`, Entprellung, Budget, Rekursionsschutz, Hooks `cms_alert_raised`/`cms_alert_resolved`, Aufbewahrungsregel | L | W3.0, W1.4 |
| W3.2 | Kanäle Mail (direkt/Warteschlange), Webhook (`alert.raised` registrieren), Admin-Hinweis | M | W3.1 |
| W3.3 | Quellen mit Ereignis: Cron, Sicherung, Offsite, Update, Schema, Webhook, Sicherheits-Scan (Umstellung `SecurityAlertService`) | M | W3.1, W1.5 |
| W3.4 | Prüfer: `cron.stale`, `backup.stale`, `mail.queue_stale`, `mail.queue_poisoned`, `disk.low`; stündlich und `alerts:check` | M | W3.1 |
| W3.5 | Admin *Monitoring → Alarme*: Einstellungen, offene Alarme, Bestätigen, Testalarm; Recht `manage_alerts` | M | W3.2 |
| W3.6 | Konsolenbefehle `alerts:*` | S | W2.0, W3.1 |

**Gate W3:** Alarm-Fälle grün inklusive Redaktion; eine Woche Probebetrieb auf einer Testinstallation ohne
Fehlalarm-Serie.

## W4 · Abnahme und Release

| Paket | Inhalt |
|---|---|
| W4.1 | Gate-Punkte aus [CARRYOVER-4.2X.md](CARRYOVER-4.2X.md) geschlossen oder angenommen |
| W4.2 | Laufzeitprüfung auf MariaDB und MySQL 8.0: Upgrade v27 → v28, Konsole Ende-zu-Ende, Alarme mit echtem SMTP-Testserver und Webhook-Empfänger |
| W4.3 | Doku: `DOC/core/CLI.md` (neu), `DOC/admin/system-settings/MONITORING.md` (Abschnitt Alarme statt E-Mail-Benachrichtigungen), `DOC/core/SERVICES.md`, `DOC/core/HOOKS-REFERENCE.md`, `DOC/core/DATABASE-SCHEMA.md`, `DOC/plugins/PLUGIN-DEVELOPMENT.md` (Befehle und Alarme aus Plugins), `DOC/INSTALLATION.md` (Crontab, nginx), `DOC/FILELIST.md`, `DOC/CMSFILESTRUCTUR.md` |
| W4.4 | Release-Schnitt der Reihe 4.3 (Version der letzten Unterversion), Schema v28 in `Version`, `SchemaManager`, `MigrationManager`, Manifeste; Changelog-Abschnitt des Release-Schnitts; Releasepaket prüft `.htaccess`-Regel für `cli.php` |
| W4.5 | Planungsstand: [../STATUS.md](../STATUS.md) und dieser Ordner auf „ausgeliefert“ |

## Abschätzung

| Welle | Pakete | Summe |
|---|---|---|
| W1 | 5 | ca. 10 Tage |
| W2 | 5 (+ W2.4) | ca. 12 Tage (+3) |
| W3 | 7 | ca. 15 Tage |
| W4 | 5 | ca. 6 Tage, ohne Gate-Punkte der 4.2.x-Linie |

W2 und W3 können nach W1 parallel laufen; W3.6 wartet auf W2.0.

## Risiken

| Risiko | Wirkung | Gegenmaßnahme |
|---|---|---|
| Sperrverzeichnis nicht für Konsole und PHP-FPM gemeinsam schreibbar | Konsole und Web sperren sich nicht gegenseitig | `check` prüft Besitzer/Rechte; Installationsdoku nennt `umask`/Gruppe |
| Fehlalarme nach dem Update (Cron lief nie, Sicherung nie eingerichtet) | Vertrauensverlust, Alarme werden ignoriert | Prüfer melden nur, wenn die Funktion eingerichtet ist; erste 24 h nach Upgrade nur Admin-Hinweis |
| Mail-Direktversand bei falscher SMTP-Konfiguration hängt | Cron-Lauf überschreitet Budget | Zeitlimit des Mail-Transports, Kanalfehler isoliert |
| Plugins verlassen sich auf altes `cron.php`-Verhalten | Abbruch fremder Jobs | `cron.php` bleibt kompatibel; Änderungen nur intern |
| Webhook-Zustellung hängt am Cron | Alarm kommt spät, wenn Cron steht | `cron.stale` per Mail direkt; `critical` mit sofortigem `deliverDue` |
