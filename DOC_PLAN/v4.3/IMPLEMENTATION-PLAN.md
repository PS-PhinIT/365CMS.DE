# 365CMS 4.3: Umsetzungsplan

> **Stand:** 2026-12-14 | **Reihenfolge:** W0 → W1 → (W2 ∥ W3 ∥ W4) → W5 | **Status:** abgeschlossen, ausgeliefert als 4.3.0 (14.12.2026, PR #213)

Alle Arbeitspakete werden in PR #213 umgesetzt, je Paket mit Code, Tests und Doku (`DOC/`), und sind zusammen
**Version 4.3.0** (ein Changelog-Abschnitt). Erst 4.3.1 und folgende sind Fehlerbehebungen zu 4.3.0
([D43-11](DECISIONS.md#d43-11--versionierung)).
Größen: **S** bis 1 Tag, **M** 2–3 Tage, **L** 4–5 Tage (eine Person, inklusive Tests und Doku).

## W0 · Freigabe

| Paket | Inhalt | Ergebnis |
|---|---|---|
| W0.1 | [DECISIONS.md](DECISIONS.md) D43-01 bis D43-06, D43-08 bis D43-10 freigeben | erledigt 14.12.2026: alle beschlossen, dazu D43-11 bis D43-14 |
| W0.2 | Gate-Punkte aus [CARRYOVER-4.2X.md](CARRYOVER-4.2X.md) einplanen (4.2.x-Linie) | erledigt 13.12.2026: alle Gate-Punkte geschlossen |
| W0.3 | 42X-03: MariaDB-Lauf in der CI | erledigt 07.12.2026: CI-Job mit MariaDB 10.11 grün |

## W1 · Betriebsvertrag (V43-03, V43-05)

| Paket | Inhalt | Dateien | Größe | Abhängig |
|---|---|---|---|---|
| W1.1 | `JobLock`, Sperrverzeichnis, Übergang alter Sperrdateien; **erledigt 13.12.2026** | `core/Ops/JobLock.php`, `core/Ops/JobLockException.php`, `CronRunnerService` (der PSR-4-Autoloader findet `CMS\Ops` ohne Änderung) | M | W0 |
| W1.2 | Sperren nachziehen: Admin-Warteschlange, `DatabaseUpdateRunner`, `BackupService` (mit Offsite-Nachholen), `DataRetentionService`, `UpdateService`; `update.php` endet bei belegter Sperre mit 75; **erledigt 14.12.2026** | `MailSettingsModule.php`, `DatabaseUpdateRunner.php`, `BackupService.php`, `OffsiteBackupService.php`, `DataRetentionService.php`, `DataRetentionModule.php`, `UpdateService.php` | M | W1.1 |
| W1.3 | `Preflight` mit Profilen; Update-Prüfungen aus `UpdatesModule` verschieben; Hinweis auf fehlende Sicherung vor dem Core-Update; **erledigt 14.12.2026** | `core/Ops/Preflight.php`, `core/Ops/PreflightReport.php`, `admin/modules/system/UpdatesModule.php`, `UpdateService.php` | M | W1.1 |
| W1.4 | `RunResult`, `OpsContext`, `Redactor`; Audit-Metadaten `source`; **erledigt 14.12.2026** | `core/Ops/*.php`, `AuditLogger.php` (nur Metadaten-Zusammenführung) | M | – |
| W1.5 | Alarm-Anbindung der Cron-Fehlerisolierung (Isolierung selbst seit 4.2.15), Hook `cms_backup_failed`, Audit und Fehlerlog in `DatabaseUpdateRunner`; umgesetzt als Hooks `cms_cron_callback_failed`, `cms_cron_run_finished`, `cms_backup_failed`, `cms_schema_update_failed`, die W3 an den `AlertService` bindet; Cron-Lauf setzt `OpsContext` `cron`; **erledigt 14.12.2026** | `CronRunnerService.php`, `BackupService.php`, `DatabaseUpdateRunner.php` | S | – |

**Gate W1:** Sperr- und Preflight-Fälle aus dem [Testplan](TEST-PLAN.md#sperren-und-vorprüfung-ops) grün; Admin- und
Cron-Verhalten unverändert bis auf die nachgezogenen Sperren.

## W2 · Konsole (V43-01)

| Paket | Inhalt | Größe | Abhängig |
|---|---|---|---|
| W2.0 | `cli.php`, `Application`, `Command`, `Input`/`Output`, Hilfe, Exitcodes, JSON-Rahmen, root-Sperre, `--no-plugins`, `.htaccess`/nginx-Regel, Audit-Rahmen; Doku `DOC/core/CLI.md` vorgezogen; **erledigt 14.12.2026** | L | W1.4 |
| W2.1 | `status`, `check`, `diagnose`, `maintenance:*`, `cache:*`, `cron:*`, `queue:*`; **erledigt 14.12.2026** | M | W2.0, W1.1–W1.3 |
| W2.2 | `schema:*`, `update:check`, `update:preflight`, `backup:create/list/verify/offsite-retry`; `update.php` als Alias (Ausgabe wie 4.2, Audit `cli.schema:update`); **erledigt 14.12.2026** | M | W2.0, W1.2, W1.3 |
| W2.3 | `search:reindex`, `sitemap:regenerate`, `webhooks:deliver`, `retention:run`, `user:*` (Passwort nur über STDIN, `LoginLockoutService`); **erledigt 14.12.2026** | M | W2.0 |
| W2.4 | `backup:restore` (beschlossen, D43-08): Wartungsmodus, Rollback-Snapshot, Sperre in der Ausnahme als Code; **erledigt 14.12.2026** | M | W2.2 |
| W2.5 | Filter `cms_cli_commands`, Plugin-Befehle, Beispiel in der Plugin-Doku; **erledigt 14.12.2026** | S | W2.0 |

**Gate W2:** Konsolen-Fälle grün; `cron.php` und `update.php` verhalten sich für bestehende Aufrufe wie 4.2.0.

## W3 · Alarme (V43-02, V43-04)

| Paket | Inhalt | Größe | Abhängig |
|---|---|---|---|
| W3.0 | Schema v28: `alert_state`, `capabilities_v28`, Integritätsvertrag, Übernahme `security_alerts.last_sent`; `core/Services/Alerts/AlertSchema.php`, Recht nur für `admin`, Aufbewahrungsregel `alert_state` und Kontolöschung mitgezogen; **erledigt 14.12.2026** | M | W0.3 |
| W3.1 | `AlertService`, `Alert`, Entprellung, Budget, Rekursionsschutz, Hooks `cms_alert_raised`/`cms_alert_resolved`, Aufbewahrungsregel (mit W3.0); dazu `AlertOutcome`, `AlertDelivery`, `AlertChannel`, `AlertSettings`, Flatterschutz für neue Phasen unter `error`, stündliche Zusammenfassung im Cron; Suite `alerting`; **erledigt 14.12.2026** | L | W3.0, W1.4 |
| W3.2 | Kanäle Mail (direkt/Warteschlange), Webhook (`alert.raised` registrieren), Admin-Hinweis; `Alerts/Channels/*`, `FeatureHooks/AlertHooks`; Bestätigen auch für entwarnte `error`/`critical`; **erledigt 14.12.2026** | M | W3.1 |
| W3.3 | Quellen mit Ereignis: Cron, Sicherung, Offsite, Update, Schema, Webhook, Sicherheits-Scan (Umstellung `SecurityAlertService`); `Alerts/Sources/EventSources`, neue Hooks für die Entwarnungen; **erledigt 14.12.2026** | M | W3.1, W1.5 |
| W3.4 | Prüfer: `cron.stale`, `backup.stale`, `mail.queue_stale`, `mail.queue_poisoned`, `disk.low`, `schema.pending`; stündlich und `alerts:check`; Schonfrist 24 h nach v28; **erledigt 14.12.2026** | M | W3.1 |
| W3.5 | Admin *Monitoring → Alarme*: Einstellungen, offene Alarme, Bestätigen, Testalarm; Recht `manage_alerts`; **erledigt 14.12.2026** | M | W3.2 |
| W3.6 | Konsolenbefehle `alerts:*` (`alerts:list`, `alerts:test`, `alerts:ack`; `alerts:check` mit W3.4); **erledigt 14.12.2026** | S | W2.0, W3.1 |
| W3.7 | Plugin-Alarmtypen: Plugins melden eigene Typen an (Schlüssel, Bezeichnung, Standard-Schwere, Schwellen); Einstellung unter *Monitoring → Alarme* wie Core-Quellen (D43-09); `Alerts/AlertTypes`, `AlertService::threshold()`, Entwarnung beim Deaktivieren und Löschen; **erledigt 14.12.2026** | M | W3.5 |

**Gate W3:** Alarm-Fälle grün inklusive Redaktion; eine Woche Probebetrieb auf einer Testinstallation ohne
Fehlalarm-Serie.

## W4 · Übernommene 4.2-Reste ([D43-13](DECISIONS.md#d43-13--ldap-anmeldung), [D43-14](DECISIONS.md#d43-14--übernommene-42-reste))

| Paket | Inhalt | Größe | Abhängig |
|---|---|---|---|
| W4.1 | WXR-Import in zeitbegrenzten Schritten (PERF-410-49); Abnahme: 5600 Einträge hinter nginx ohne 504, zweiter Lauf überspringt alle; Plugin `cms-importer` 3.2.0: `start()`/`step()` mit Zeitbudget 20 s (`cms_importer_step_seconds`), Stand nach jedem Eintrag in `import_log`, `importer.js` sendet weiter (busy, drei Wiederholungen), „Fortsetzen“ ohne JavaScript und im Import-Protokoll; gemessen hinter nginx: 2 Anfragen, längste 20,3 s, zweiter Lauf 5600 übersprungen; **erledigt 14.12.2026** | M | – |
| W4.2 | Zahlungen: `livemode`-Prüfung und getrennte Geheimnisse (INFO-1), Erstattung nur aktuelle Periode (INFO-4), Monatsletzter (INFO-6), PDF-Umbruch (INFO-5); `BillingCycle` in Ortszeit, `livemode` passend zum Modus, Erstattung nur bei fehlender neuerer Zahlung, `overflow-wrap: anywhere` im Rechnungs-PDF; **erledigt 14.12.2026** | M | – |
| W4.3 | Zahlung nach Storno: Admin-Hinweis und Alarm `payment.after_cancel` (INFO-3); Bestätigen entwarnt; **erledigt 14.12.2026** | S | W3.1 |
| W4.4 | Webhook-Ziel beim Anlegen prüfen wie bei der Zustellung (INFO-2); `WebhookService::checkTarget()` löst den Host auf, auch beim Ändern der URL; **erledigt 14.12.2026** | S | – |
| W4.5 | LDAP-Anmeldung an `/cms-login`, Einstellung „Im öffentlichen Login anzeigen“ (aus: nur `/cms-login?method=ldap`), Anmeldesperre, Zeitlimit, Audit; Test mit OpenLDAP; `Auth::loginViaLdap()` im IP-Limit `login` und mit der Kontoverzögerung des Passwort-Logins, nur falsche Zugangsdaten zählen, nicht erreichbarer Server nach `LDAP_TIMEOUT` (gemessen 2,0 s bei 2 s); Einstellung `ldap_login_visible`; Suite `ldap-login` gegen `osixia/openldap` (auch in CI); **erledigt 14.12.2026** | M | – |
| W4.6 | Konsolenbefehl `community:recount` mit Sperre und `--dry-run` (AP-10 INFO-3); Transaktion je Thema, Forum und 100 Mitglieder unter den Sperren der Schreibpfade, `--forum`; dabei gefunden: Löschen eines Beitrags ließ Lösung und `has_attachments` stehen (jetzt über `CounterBook`), eine Antwort im wartenden Thema zählte beim Autor sofort und bei der Freigabe erneut; **erledigt 14.12.2026** | S | W2.0, W1.1 |

**Gate W4:** je Paket die Abnahme aus der Spalte Inhalt; LDAP mit echtem OpenLDAP, Zahlungen mit Anbieter-Attrappe.

## W5 · Abnahme und Release

| Paket | Inhalt |
|---|---|
| W5.1 | Gate-Punkte aus [CARRYOVER-4.2X.md](CARRYOVER-4.2X.md) geschlossen oder angenommen; Abgleich 14.12.2026: alle Gate-Punkte geschlossen, Reste mit Paketbezug als erledigt markiert (Sicherung vor dem Update, Storno und Gutschrift unter Parallelität, Zähler-Neuberechnung, Zahlungs-Entscheidungen), offen nur Reste mit Fremdsystem, Mensch oder Betreiberschlüssel; **erledigt 14.12.2026** |
| W5.2 | Laufzeitprüfung auf MariaDB und MySQL 8.0: Upgrade v27 → v28, Konsole Ende-zu-Ende, Alarme mit echtem SMTP-Testserver und Webhook-Empfänger; Suite `release-4.3.0`: 4.2.0 aus dem Git-Tag mit eigenem Installer, Dateien getauscht, danach nur `php cli.php` als eigene Prozesse (Schema, Sicherung, Cron, Konto, Wartung, Alarme), Mails an einen SMTP-Testserver, `alert.raised` an einen Empfänger mit Signaturprüfung, in CI auf MariaDB 10.11 und MySQL 8.0 (Tag V4.2.0 im Abruf); Befund: der erste Prozess nach dem Tausch hebt das Schema schon an, `schema:status` meldete dann „v28 → v28“ und nennt jetzt den offenen Versionsstand; **erledigt 14.12.2026** |
| W5.3 | Doku: `DOC/core/CLI.md` (neu), `DOC/admin/system-settings/MONITORING.md` (Abschnitt Alarme statt E-Mail-Benachrichtigungen), `DOC/core/SERVICES.md`, `DOC/core/HOOKS-REFERENCE.md`, `DOC/core/DATABASE-SCHEMA.md`, `DOC/plugins/PLUGIN-DEVELOPMENT.md` (Befehle und Alarme aus Plugins), `DOC/INSTALLATION.md` (Crontab, nginx), `DOC/FILELIST.md`, `DOC/CMSFILESTRUCTUR.md`; Stand 14.12.2026: die Seiten waren mit den Paketen gewachsen, nachgezogen wurden Abschnitt *Cron und Konsole* mit Crontab, Checkliste und manuellem Update in INSTALLATION, Konsole, Ops und Alarme in FILELIST und SERVICES, MONITORING ohne Zwischenstände, Versionsköpfe auf 4.3.0 (in Entwicklung) und keine Paketkürzel mehr in `DOC/`; **erledigt 14.12.2026** |
| W5.4 | Version 4.3.0 (unsigniert, D43-12), Schema v28 in `Version`, `SchemaManager`, `MigrationManager`, Manifeste; Changelog-Abschnitt 4.3.0 mit Datum des Merges; Releasepaket prüft `.htaccess`-Regel für `cli.php` — **erledigt 14.12.2026:** `Version::CURRENT` 4.3.0 vom 14.12.2026, `CMS/update.json` mit Schema v28 und Release-Text, Changelog ohne Arbeitsvermerk, README und `RELEASE/README-4.3.0.md` (seit 47c15ed05 nicht mehr unter `RELEASE/`: `git show 47c15ed05^:RELEASE/README-4.3.0.md`), Doku-Köpfe ohne „in Entwicklung“. Pakete baut das neue Werkzeug `RELEASE/tools/build-release.php` reproduzierbar aus dem Commit (prüft vorher Version, Manifest, Changelog-Datum, Schema in beiden Managern, README und die `.htaccess`-Regel; baut 4.2.24 bitgleich nach). Suite `release-package` prüft zusätzlich Version im Paket, Manifeste (gleich, Version, Schema des Pakets, `download_url`, Prüfsumme), README, Changelog-Datum sowie `cli.php` und ihre Sperre in `.htaccess` in Update- und Vollpaket |
| W5.5 | Planungsstand: [../STATUS.md](../STATUS.md) und dieser Ordner auf „ausgeliefert“ — **erledigt 14.12.2026:** STATUS.md (Release 4.3.0, Schema v28, Punkte zu 4.3.0 abgehakt), `DOC_PLAN/README.md`, Kopf dieses Ordners und der Spezifikationen, Bereich 6 in v4.1. `RELEASE/PUBLIC/` auf 4.3.0 gebaut mit der neuen Option `build-public.php --keep-catalog` (Plugins und Themes aus dem vorhandenen Stand, Gegenprobe: 4.2.24 bitgleich); hochladen muss der Betreiber |

## Abschätzung

| Welle | Pakete | Summe |
|---|---|---|
| W1 | 5 | ca. 10 Tage |
| W2 | 5 (+ W2.4) | ca. 12 Tage (+3) |
| W3 | 7 | ca. 15 Tage |
| W4 | 6 | ca. 10 Tage |
| W5 | 5 | ca. 6 Tage, ohne Gate-Punkte der 4.2.x-Linie |

W2, W3 und W4 können nach W1 parallel laufen; W3.6 und W4.6 warten auf W2.0, W4.3 auf W3.1.

## Risiken

| Risiko | Wirkung | Gegenmaßnahme |
|---|---|---|
| Sperrverzeichnis nicht für Konsole und PHP-FPM gemeinsam schreibbar | Konsole und Web sperren sich nicht gegenseitig | `check` prüft Besitzer/Rechte; Installationsdoku nennt `umask`/Gruppe |
| Fehlalarme nach dem Update (Cron lief nie, Sicherung nie eingerichtet) | Vertrauensverlust, Alarme werden ignoriert | Prüfer melden nur, wenn die Funktion eingerichtet ist; erste 24 h nach Upgrade nur Admin-Hinweis |
| Mail-Direktversand bei falscher SMTP-Konfiguration hängt | Cron-Lauf überschreitet Budget | Zeitlimit des Mail-Transports, Kanalfehler isoliert |
| Plugins verlassen sich auf altes `cron.php`-Verhalten | Abbruch fremder Jobs | `cron.php` bleibt kompatibel; Änderungen nur intern |
| Webhook-Zustellung hängt am Cron | Alarm kommt spät, wenn Cron steht | `cron.stale` per Mail direkt; `critical` mit sofortigem `deliverDue` |
