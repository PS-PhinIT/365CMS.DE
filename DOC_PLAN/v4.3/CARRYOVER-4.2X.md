# 365CMS 4.3: Übernahme offener 4.2.x-Punkte

> **Stand:** 2026-12-08 | **Quellen:** [Audit 4.2.0](../audit/AUDIT-KATALOG-4.2.0.md) (Berichte unter `../audit/audit_2026-11-23/`), [v4.2.X-Katalog](../v4.2.X/CATALOG.md) | **Regel:** [D43-10](DECISIONS.md#d43-10--abnahme-der-offenen-42x-punkte)

Offene Punkte bleiben in der 4.2.x-Linie und werden nicht als 4.3-Funktion umbenannt. Diese Liste legt fest, welche
davon **vor 4.3.0 geschlossen** sein müssen (Gate), welche 4.3 selbst **mit erledigt** (die neue Funktion deckt den
Prüfpunkt ab) und welche **unabhängig** weiterlaufen.

Spalte „Braucht“: was zur Prüfung nötig ist und im Repository allein nicht vorhanden ist.

## Gate vor 4.3.0

| Punkt | Inhalt (offen) | Warum Gate | Braucht | Verweis 4.3 |
|---|---|---|---|---|
| AP-07.4 | Secrets nie in Logs, Fehlern, Exporten, Sicherungen | `Redactor`, Diagnose und Alarme bauen darauf auf | – (statisch + Testinstallation) | V43-05 |
| AP-09.3 | Schema-Update nach Code-Tausch, Sicherung vorher, nutzbarer Zustand nach Fehler; atomarer Tausch mit präpariertem Paket; Aktivierungsrechte der Plugins | `update:preflight`, `schema:update --backup`, Alarm `schema.failed` | präpariertes Update-Paket | V43-03, V43-04 |
| AP-10.2, 10.3, 10.6 | Transaktionen und Sperrfolge, atomare Zähler, Zeitzonen; MySQL 8; Parallel-Läufe | Schema v28 und `alert_state`-Schreibweg; Sperren | MySQL 8.0, Parallel-Last | V43-02, V43-03 |
| AP-12.7 | Cron und Warteschlangen: Überlappung, Batchgröße, Backoff, Laufzeit, Ausfall | Kern von V43-03 | Testinstallation | V43-03 |
| AP-17.2 | Consent: Tracking erst nach Zustimmung | Datenschutz | Browser | – |
| AP-18.4 | Sicherung und Wiederherstellung praktisch getestet, Offsite, Update-Rückfall | `backup:*`-Befehle, Alarm `backup.*` | Testinstallation, S3-kompatibles Ziel | V43-01, V43-04 |
| AP-18.5 | Monitoring-, Status- und Fehlerberichte ohne Datenabfluss | `status`, `diagnose`, Alarme | – | V43-05 |
| AP-20.1 | **geschlossen 07.12.2026:** TLS (AP-16, Schein-SMTP-Server), Header-Bereinigung, Warteschlange (TMP-AP20-1), Absender nur aus Konfiguration | Mail-Kanal der Alarme | – | V43-02 |
| AP-20.5 | Externe Dienste: Zeitlimit, Fehlerfall, isolierter Ausfall | Alarmquellen (Offsite, Update-Server) | S3-, Update-Endpunkt-Attrappe | V43-04 |
| 42X-03 | **geschlossen 07.12.2026:** MariaDB-Prüflauf in der CI (Job „Test-Suiten mit MariaDB 10.11“, grün) | Schema v28 wird auf MariaDB abgenommen | – | – |
| 42X-06 | Signierte Update-Pakete (Entscheidung, ob 4.2.x oder 4.3) | `update:preflight` prüft Signatur, sobald vorhanden | Schlüsselverteilung | V43-03 |
| AP-16.2 | **geschlossen 08.12.2026:** alle Bibliotheken mit Upstream abgeglichen; Abweichungen dokumentiert, falsches Paket im Manifest für `anchor.umd.js` korrigiert (AP16-4) | Lieferkette | – | – |

## Durch 4.3 mit erledigt

| Punkt | Inhalt | Wird abgedeckt durch |
|---|---|---|
| AP-12.7 (Teil) | Admin „Jetzt verarbeiten“ ohne Warteschlangen-Sperre | Sperre `mail-queue` ([WORKER-PREFLIGHT.md](WORKER-PREFLIGHT.md#sperrnamen)) |
| AP-09.3 (Teil) | keine Sicherung vor Update | `Preflight::run('update')` warnt, `schema:update --backup` |
| AP-18.4 (Teil) | Sicherung ohne Fehler-Hook | `cms_backup_failed`, Alarm `backup.failed:*` |
| AP-15.2 (Teil), 42X-15 (Teil) | Cron-Fehlerisolierung: in 4.2.15 umgesetzt (07.12.2026); 4.3 ergänzt nur den Alarm | Alarm `cron.callback_failed:<hook>` |

## Unabhängig (blockiert 4.3.0 nicht)

| Punkt | Inhalt | Braucht |
|---|---|---|
| AP-01.1, 01.3, 01.4, 01.5, 01.7, 01.9 | Sitzung, Passwort-Rehash im Wettlauf, MFA, Passkey, LDAP, E-Mail-Änderung im Laufzeittest | Browser mit virtuellem Authenticator, LDAP-Testserver |
| AP-02.4 | Site-Kontext (Darstellung, keine Datenisolation): Entscheidung | Betreiber |
| AP-06.5–06.7 | präparierte Archive und Bilder, Kontingente, Sicherungen | Testinstallation |
| AP-08.3–08.8 | Abos, Rechnungen unter Last, Bestellnummer, Zeitzonen, Test-/Live-Modus | Anbieter-Sandbox (Stripe, Mollie) |
| AP-11 | Community-Durchsicht (alle Punkte außer 11.6) | Testinstallation, Browser |
| AP-12.1–12.6, 12.8, 42X-02 | Abfragebudget, EXPLAIN, Cache, Last mit 10 000 Themen / 500 000 Beiträgen; Community-Pläne auf MySQL 8 (AP-12, INFO-4) | MariaDB/MySQL mit Lastdaten |
| AP-13.3 (Rest) | 13.1, 13.6 und Hook-Listener erledigt (07.12.2026); offen nur Einstellungen mit modul-eigenem Speicherweg | – (statisch) |
| AP-14.3 | `role=alert`, Pflichtfelder, Zoom 200 %, Fokusrahmen | Browser, Bildschirmleser |
| AP-15.2–15.4 | Fehlerbehandlung (Vorlagen, Router), Logging-Stufen und Rotation, Struktur; 15.7 erledigt (07.12.2026), Semgrep noch nicht blockierend | – (statisch) |
| AP-17.5, 17.6 | Rechtstext-Generator, Erreichbarkeit der Pflichtseiten | Testinstallation |
| AP-19.2–19.4 | erledigt 07.12.2026 (Quoten-Deadlock TMP-AP19-1 behoben); offen nur ein Lauf mit Anbieter-Antwort, die Anweisungen einschleust | KI-Anbieter-Attrappe |
| AP-20.2–20.4 | Importe, Feeds/Sitemap, Downloads | Testinstallation |
| 42X-01 | Integration in das externe `cms-phinit`-Theme | externes Theme |
| 42X-04 | Screenreader-Sampling | NVDA/VoiceOver |
| 42X-05 | Bild-Einbettung im Community-Editor | Browser |
| 42X-07 | geklärt (07.12.2026): Umfragen nur vorbereitet, Funktion folgt mit Community P2 | – |
| 42X-08 bis 42X-14 | Regressionsmatrix: automatisch abgedeckt und in der CI mit MariaDB grün (07.12.2026), kein Befund; offen nur 42X-11 Pfadvergleich Original/Derivat | Testinstallation (42X-11) |

## Fortschreibung

- Ein Gate-Punkt gilt als geschlossen, wenn der zugehörige Prüfbericht ihn mit Nachweis als erledigt führt oder der
  Betreiber ein Restrisiko schriftlich annimmt (Eintrag in [DECISIONS.md](DECISIONS.md)).
- Neue Befunde aus 4.3-Arbeit an 4.2-Code werden als 4.2.n-Eintrag im Changelog geführt, wenn sie 4.2.0 betreffen.
