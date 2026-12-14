# 365CMS 4.3: Entscheidungen

> **Stand:** 2026-12-14 | **Status:** alle Entscheidungen vom Betreiber beschlossen (14.12.2026)

Jede Entscheidung hat einen Vorschlag mit Begründung. Freigabe heißt: Vorschlag übernehmen oder Alternative wählen
und hier vermerken. Am 14.12.2026 hat der Betreiber alle offenen Punkte beschlossen; Abweichungen vom Vorschlag stehen
bei der jeweiligen Entscheidung unter **Beschluss**. Umsetzung im [Umsetzungsplan](IMPLEMENTATION-PLAN.md). Die
früheren Entscheidungen zu Custom Fields, N-Sprachen, Live Preview und Managed API liegen in
[../v4.4/DECISIONS.md](../v4.4/DECISIONS.md).

| ID | Thema | Vorschlag (Kurzform) | Status |
|---|---|---|---|
| D43-01 | Konsolenbefehle | `bereich:aktion`, Exit 0/1/2/3/4/75, Text + `--json` | beschlossen (14.12.2026) |
| D43-02 | Konsolenrechte und Audit | OS-Benutzer = Berechtigung; Audit mit `source=cli` in `metadata`; kein root | beschlossen (14.12.2026) |
| D43-03 | Secret-Eingabe | nur STDIN (`--password-stdin`), keine Umgebungsvariablen, keine Datei-Deskriptoren | beschlossen (14.12.2026) |
| D43-04 | Alarmereignis | Schlüssel + Schwere (4 Stufen) + Quelle; Zustand in einer Tabelle, keine Verlaufstabelle | beschlossen (14.12.2026) |
| D43-05 | Alarmkanäle und Berechtigung | Mail (direkt ab `error`), Webhook `alert.raised`, Admin-Hinweis; Recht `manage_alerts` | beschlossen (14.12.2026) |
| D43-06 | Worker-Vertrag | `flock`-Sperren unter `cache/locks/`, gemeinsamer Preflight, `RunResult` | beschlossen (14.12.2026) |
| D43-07 | 4.4-Grenze | keine 4.4-Schemaänderung in 4.3 | beschlossen (23.11.2026) |
| D43-08 | Update und Wiederherstellung über die Konsole | Core-Install nein; `backup:restore` in 4.3.0 | beschlossen (14.12.2026) |
| D43-09 | Alarmquellen im Umfang | alle Quellen aus [ALERTING.md](ALERTING.md#quellen); Plugins über Hook **und eigene Alarmtypen in der Oberfläche** | beschlossen (14.12.2026), abweichend |
| D43-10 | Abnahme der offenen 4.2.x-Punkte | Release-Gate nur für sicherheits- und datenrelevante Reste | beschlossen (14.12.2026) |
| D43-11 | Versionierung | alles in PR #213 ist 4.3.0; 4.3.1 und folgende sind Fehlerbehebungen zu 4.3.0 | beschlossen (14.12.2026) |
| D43-12 | Paketsignatur | 4.3.0 unsigniert wie 4.2.x | beschlossen (14.12.2026) |
| D43-13 | LDAP-Anmeldung | in 4.3.0 an `/cms-login` anbinden; Sichtbarkeit im Login per Einstellung | beschlossen (14.12.2026) |
| D43-14 | Übernommene 4.2-Reste | WXR-Import in Schritten, Zahlungs-Hinweise, Webhook-Ziel, PDF-Umbruch, Community-Zähler in 4.3.0 | beschlossen (14.12.2026) |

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
- **Beschluss (14.12.2026):** wie vorgeschlagen; `backup:restore` gehört fest zu 4.3.0 (W2.4).

## D43-09 · Alarmquellen im Umfang

- **Vorschlag:** Alle Quellen aus [ALERTING.md](ALERTING.md#quellen) in 4.3. Einer davon braucht einen kleinen Eingriff in
  4.2-Code: Hook `cms_backup_failed` in `BackupService`; `doActionIsolated` im Cron ist seit 4.2.15 vorhanden. Plugins melden über
  `AlertService::raise()` mit Quelle `plugin:<slug>`.
- **Beschluss (14.12.2026), abweichend:** alle Core-Quellen wie vorgeschlagen, zusätzlich eine Oberfläche für Plugins:
  Plugins melden eigene Alarmtypen an (Schlüssel, Bezeichnung, Standard-Schwere, optionale Schwellen); sie erscheinen
  unter *Monitoring → Alarme* mit Ein/Aus, Schwere und Schwellen wie die Core-Quellen (W3.7).

## D43-10 · Abnahme der offenen 4.2.x-Punkte

- **Frage:** Welche offenen Punkte aus Audit 4.2.0 und [v4.2.X-Katalog](../v4.2/CATALOG.md) müssen vor 4.3.0
  geschlossen sein?
- **Vorschlag:** Gate nur für Punkte mit Sicherheits-, Datenverlust- oder Datenschutzbezug und für Punkte, die 4.3
  selbst berührt (Sperren, Sicherung, Update, Cron, Mail). Alles andere bleibt in der 4.2.x-Linie und blockiert
  4.3.0 nicht. Liste: [CARRYOVER-4.2X.md](CARRYOVER-4.2X.md).

## D43-11 · Versionierung

- **Beschluss (14.12.2026):** Alles, was in PR #213 umgesetzt wird, ist zusammen Version 4.3.0 (ein Changelog-Abschnitt
  4.3.0). Erst 4.3.1 und folgende sind Fehlerbehebungen zu 4.3.0. Damit entfällt die Zählung je Arbeitspaket.

## D43-12 · Paketsignatur

- **Beschluss (14.12.2026):** 4.3.0 wird unsigniert ausgeliefert wie 4.2.0 bis 4.2.24. Die Signaturprüfung (42X-06)
  bleibt im Code; der Ed25519-Anker folgt, wenn der Betreiber den Schlüssel erzeugt.

## D43-13 · LDAP-Anmeldung

- **Ausgang:** `AuthManager::authenticateViaLdap()` hat keinen Aufrufer; erreichbar ist nur die Erstsynchronisierung
  (Audit 4.2.0, AP-20 INFO-4).
- **Beschluss (14.12.2026):** In 4.3.0 an `/cms-login` anbinden. Neue Einstellung „Im öffentlichen Login anzeigen“:
  **an** zeigt die Seite „Mit Firmenkonto anmelden“ wie den Microsoft-Knopf; **aus** zeigt keinen Hinweis, die
  LDAP-Anmeldung ist dann nur über den nicht verlinkten Aufruf `/cms-login?method=ldap` erreichbar. Die lokale Anmeldung
  bleibt unverändert; Anmeldesperre, Zeitlimit und Audit gelten wie dort (W4.5).

## D43-14 · Übernommene 4.2-Reste

- **Beschluss (14.12.2026):** In 4.3.0 umgesetzt (W4), nicht als spätere Fixes:
  - PERF-410-49: WXR-Import in zeitbegrenzte Schritte (Versatz je Eintrag, Fortschritt im selben Import-Log, Oberfläche
    sendet automatisch weiter, zweiter Lauf überspringt Vorhandenes).
  - Zahlungen AP-08 INFO-1: `livemode` des Stripe-Ereignisses muss zum Modus passen; gleiche Webhook-Geheimnisse in
    Test- und Live-Feld werden abgelehnt.
  - INFO-3: Zahlung nach Storno erzeugt Admin-Hinweis und Alarm `payment.after_cancel` (warning); Erstattung bleibt manuell.
  - INFO-4: Eine Erstattung beendet das Abo nur, wenn die erstattete Bestellung die aktuelle Periode bezahlt hat.
  - INFO-6: Periodenende am Monatsletzten (31.01. → 28./29.02.).
  - INFO-5: Lange Wörter im Rechnungs-PDF werden umgebrochen.
  - INFO-2: Webhook-Ziel wird beim Anlegen mit derselben Prüfung wie bei der Zustellung abgelehnt.
  - AP-10 INFO-3: Konsolenbefehl `community:recount` mit Sperre und `--dry-run`.
