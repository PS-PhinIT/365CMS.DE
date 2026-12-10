# 365CMS 4.3: Entscheidungen

> **Stand:** 2026-12-07 | **Status:** Vorschläge, Freigabe durch den Betreiber offen

Jede Entscheidung hat einen Vorschlag mit Begründung. Freigabe heißt: Vorschlag übernehmen oder Alternative wählen
und hier vermerken. Erst danach beginnt die zugehörige Welle im [Umsetzungsplan](IMPLEMENTATION-PLAN.md). Die
früheren Entscheidungen zu Custom Fields, N-Sprachen, Live Preview und Managed API liegen in
[../v4.4/DECISIONS.md](../v4.4/DECISIONS.md).

| ID | Thema | Vorschlag (Kurzform) | Status |
|---|---|---|---|
| D43-01 | Konsolenbefehle | `bereich:aktion`, Exit 0/1/2/3/4/75, Text + `--json` | Vorschlag |
| D43-02 | Konsolenrechte und Audit | OS-Benutzer = Berechtigung; Audit mit `source=cli` in `metadata`; kein root | Vorschlag |
| D43-03 | Secret-Eingabe | nur STDIN (`--password-stdin`), keine Umgebungsvariablen, keine Datei-Deskriptoren | Vorschlag |
| D43-04 | Alarmereignis | Schlüssel + Schwere (4 Stufen) + Quelle; Zustand in einer Tabelle, keine Verlaufstabelle | Vorschlag |
| D43-05 | Alarmkanäle und Berechtigung | Mail (direkt ab `error`), Webhook `alert.raised`, Admin-Hinweis; Recht `manage_alerts` | Vorschlag |
| D43-06 | Worker-Vertrag | `flock`-Sperren unter `cache/locks/`, gemeinsamer Preflight, `RunResult` | Vorschlag |
| D43-07 | 4.4-Grenze | keine 4.4-Schemaänderung in 4.3 | beschlossen (23.11.2026) |
| D43-08 | Update und Wiederherstellung über die Konsole | Core-Install nein; `backup:restore` als COULD | Vorschlag |
| D43-09 | Alarmquellen im Umfang | alle Quellen aus [ALERTING.md](ALERTING.md#quellen) außer Plugins; Plugins über Hook | Vorschlag |
| D43-10 | Abnahme der offenen 4.2.x-Punkte | Release-Gate nur für sicherheits- und datenrelevante Reste | Vorschlag |

## D43-01 · Konsolenbefehle

- **Frage:** Namensschema, Exitcodes, Ausgabeformat.
- **Optionen:** (a) WP-CLI-artig mit Leerzeichen (`cache clear`); (b) `bereich:aktion` wie Symfony/Laravel;
  (c) einzelne Skripte je Aufgabe wie heute (`cron.php`, `update.php`).
- **Vorschlag:** (b). Eindeutig zu parsen, gut in Hilfeausgaben zu gruppieren, Plugins bekommen einen eigenen Bereich.
  Exitcodes 0/1/2/3/4/75 ([CLI.md](CLI.md#exitcodes)); 75 übernimmt die bestehende Bedeutung aus `cron.php`.
  JSON mit festem Rahmen; Text für Menschen.
- **Folge:** `cron.php` und `update.php` bleiben als kompatible Einstiege bestehen.

## D43-02 · Konsolenrechte und Audit

- **Frage:** Wer darf die Konsole nutzen, wie wird das nachvollzogen?
- **Optionen:** (a) Anmeldung mit CMS-Konto (Passwort/Token) in der Konsole; (b) OS-Benutzer genügt, Audit mit
  OS-Benutzer; (c) wie (b) plus Pflicht-Konto-ID per Option.
- **Vorschlag:** (b). Wer die Konsole starten kann, liest auch `config/app.php`; eine CMS-Anmeldung wäre nur
  Schein-Sicherheit und bräuchte ein gespeichertes Secret. Lauf als root wird verweigert (`--allow-root`).
  `source=cli`, `os_user`, `command` gehen in `metadata` des Audit-Eintrags, ohne neue Spalte.
- **Folge:** Die Protokollansicht erhält einen Filter „Quelle“ über `metadata` (JSON-Suche, nur Anzeige).

## D43-03 · Secret-Eingabe

- **Optionen:** (a) STDIN; (b) Umgebungsvariable (`CMS_PASSWORD`); (c) Datei-Deskriptor (`--password-fd=3`).
- **Vorschlag:** nur (a). Umgebungsvariablen erscheinen in `/proc/<pid>/environ` und in Prozess-Dumps;
  Datei-Deskriptoren sind für Betreiber ungewohnt und unter Windows nicht verfügbar. Im Terminal Eingabe ohne Echo.

## D43-04 · Alarmereignis

- **Optionen für die Ablage:** (a) nur Zustand je Schlüssel (`alert_state`); (b) Zustand plus Verlaufstabelle;
  (c) nur Logdateien.
- **Vorschlag:** (a). Einzelne Vorkommen stehen schon im Audit-Log und im Logger-Kanal `alerts`. Eine
  Verlaufstabelle wächst ohne Obergrenze und braucht eigene Fristen.
- **Schweregrade:** `info`, `warning`, `error`, `critical`, wie im Audit-Log.
- **Namen:** Webhook-Ereignis `alert.raised`, Hook `cms_alert_raised` (und `cms_alert_resolved`).

## D43-05 · Alarmkanäle und Berechtigung

- **Optionen für Mail:** (a) immer über die Warteschlange; (b) immer direkt; (c) ab `error` direkt, sonst
  Warteschlange.
- **Vorschlag:** (c). Die Warteschlange hat keine Priorität und kann selbst die Ursache sein.
- **Oberfläche:** bestehende Seite *Monitoring → E-Mail-Benachrichtigungen* (`/admin/monitor-email-alerts`) wird zu
  *Monitoring → Alarme* erweitert, statt eine zweite Seite *System → Alerting* zu schaffen.
- **Recht:** neues `manage_alerts` (Core-Schema `manage_*`), Ansehen mit `manage_system`.
- **Externe Senken** (Chat-Dienste, Pager): nicht im Core; Webhook `alert.raised` oder Plugin über
  `cms_alert_raised`.

## D43-06 · Worker-Vertrag

- **Optionen für Sperren:** (a) `flock` auf Dateien; (b) Datenbank-`GET_LOCK`; (c) Sperrzeilen mit Ablauf (wie
  `BatchJobService`).
- **Vorschlag:** (a) für Läufe, weil der Betriebssystem-Kern die Sperre bei Prozessende freigibt und Cron das schon
  so macht; (b) bleibt für Feed- und Newsletter-Abschnitte, (c) für schrittweise Batch-Jobs im Web. Warnung bei NFS.
- **Preflight:** eine Implementierung für Admin, Konsole und Cron; die privaten Update-Prüfungen aus
  `UpdatesModule` wandern dorthin.

## D43-07 · 4.4-Grenze

Beschlossen am 23.11.2026: keine Custom-Field-, Sprach-, Vorschau- oder Integrationsschema-Migration in 4.3. Schema
v28 enthält nur `alert_state` und das Recht `manage_alerts`.

## D43-08 · Update und Wiederherstellung über die Konsole

- **Optionen:** (a) Core-Update-Installation und Wiederherstellung über die Konsole; (b) nur Wiederherstellung;
  (c) keins von beiden, nur Vorprüfung und Status.
- **Vorschlag:** (c) als MUST, `backup:restore` als COULD in Welle W2.4. Core-Installation über die Konsole bräuchte
  Schreibrechte des OS-Benutzers auf den Code und eine zweite Tauschlogik neben `UpdateService`; das Risiko
  (Besitzerwechsel, halbe Installation) ist größer als der Nutzen. Wiederherstellung ist der Notfallweg, wenn das
  Web nicht mehr läuft; sie nutzt `BackupService::restoreBackup()` mit dessen Rückfallsicherung und setzt vorher
  den Wartungsmodus.

## D43-09 · Alarmquellen im Umfang

- **Vorschlag:** Alle Quellen aus [ALERTING.md](ALERTING.md#quellen) in 4.3. Einer davon braucht einen kleinen Eingriff in
  4.2-Code: Hook `cms_backup_failed` in `BackupService`; `doActionIsolated` im Cron ist seit 4.2.15 vorhanden. Plugins melden über
  `AlertService::raise()` mit Quelle `plugin:<slug>`.

## D43-10 · Abnahme der offenen 4.2.x-Punkte

- **Frage:** Welche offenen Punkte aus Audit 4.2.0 und [v4.2.X-Katalog](../v4.2.X/CATALOG.md) müssen vor 4.3.0
  geschlossen sein?
- **Vorschlag:** Gate nur für Punkte mit Sicherheits-, Datenverlust- oder Datenschutzbezug und für Punkte, die 4.3
  selbst berührt (Sperren, Sicherung, Update, Cron, Mail). Alles andere bleibt in der 4.2.x-Linie und blockiert
  4.3.0 nicht. Liste: [CARRYOVER-4.2X.md](CARRYOVER-4.2X.md).
