# 365CMS 4.3: Übernahme offener 4.2.x-Punkte

> **Stand:** 2026-12-10 | **Quellen:** [Audit 4.2.0](../audit/AUDIT-KATALOG-4.2.0.md) (Berichte unter `../audit/audit_2026-11-23/`), [v4.2.X-Katalog](../v4.2.X/CATALOG.md) | **Regel:** [D43-10](DECISIONS.md#d43-10--abnahme-der-offenen-42x-punkte)

Offene Punkte bleiben in der 4.2.x-Linie und werden nicht als 4.3-Funktion umbenannt. Diese Liste legt fest, welche
davon **vor 4.3.0 geschlossen** sein müssen (Gate), welche 4.3 selbst **mit erledigt** (die neue Funktion deckt den
Prüfpunkt ab) und welche **unabhängig** weiterlaufen.

Spalte „Braucht“: was zur Prüfung nötig ist und im Repository allein nicht vorhanden ist.

## Gate vor 4.3.0

**Stand 10.12.2026:** Alle Gate-Punkte sind geprüft. Was noch fehlt, braucht ein echtes Fremdsystem oder einen Schlüssel
des Betreibers und ist in der letzten Spalte benannt.

| Punkt | Stand | Rest | Verweis 4.3 |
|---|---|---|---|
| AP-07.4 | **geschlossen 07.12.2026:** Secrets nie in Logs, Fehlern, Exporten, Sicherungen (statisch und mit Testinstallation, `Redactor`) | Rotation mit echter Schlüsseländerung | V43-05 |
| AP-09.3 | **geschlossen 10.12.2026:** Update mit präparierten Paketen praktisch geprüft; Update-Sperre, CRC32 und Größe je Eintrag, Rückfall bei Fehlern, `db_migration_failures` (TMP-AP09-1 bis 4) | Sicherung vor dem Update (INFO-3) und Wiederherstellung nach Abbruch mitten im Tausch (INFO-4) | V43-03, V43-04 |
| AP-10.2, 10.3, 10.6 | **geschlossen 10.12.2026:** Transaktionen, Sperrfolge, Zähler und Zeitzonen auf MariaDB 10.11 und MySQL 8.0 mit Parallel-Läufen; Befunde TMP-AP10-3 bis 10 behoben | Storno und Gutschrift unter Parallelität, Zähler-Neuberechnung (INFO-3) | V43-02, V43-03 |
| AP-12.7 | **geschlossen 10.12.2026:** Cron und Warteschlangen; Netzfehler bricht den Mail-Stapel ab (TMP-AP12-5), Ereignisse der Community angebunden (TMP-AP12-6) | exponentielle Wartezeit (INFO-5) | V43-03 |
| AP-17.2 | **geschlossen 10.12.2026:** Tracking erst nach Zustimmung, im Browser geprüft (TMP-AP17-5 bis 10) | – | – |
| AP-18.4 | **geschlossen 10.12.2026:** Sicherung und Wiederherstellung praktisch auf MariaDB und MySQL 8.0 (`backup-restore`, TMP-AP18-7) | echtes S3-kompatibles Ziel | V43-01, V43-04 |
| AP-18.5 | **geschlossen 08.12.2026:** Status, Diagnose und Fehlerberichte ohne Datenabfluss | einmal mit echten Logzeilen auf einer Testinstallation | V43-05 |
| AP-20.1 | **geschlossen 07.12.2026:** TLS, Header-Bereinigung, Warteschlange (TMP-AP20-1), Absender nur aus Konfiguration | – | V43-02 |
| AP-20.5 | **geschlossen 10.12.2026:** Zeitlimit und Fehlerfall externer Dienste mit Attrappen; LDAP-Zeitlimit, S3-Zeitlimit nach Nutzlast, Log-Maske (TMP-AP20-3 bis 5) | gemeinsame Maske für Fremdtexte (INFO-3), viele hängende Webhooks | V43-04 |
| 42X-03 | **geschlossen 07.12.2026:** MariaDB-Prüflauf in der CI | – | – |
| 42X-06 | **umgesetzt 08.12.2026 (4.2.9):** Signaturprüfung der Update-Pakete | Ed25519-Schlüssel des Betreibers erzeugen und als Anker hinterlegen | V43-03 |
| AP-16.2 | **geschlossen 08.12.2026:** Bibliotheken mit Upstream abgeglichen (AP16-4) | – | – |

## Durch 4.3 mit erledigt

| Punkt | Inhalt | Wird abgedeckt durch |
|---|---|---|
| AP-12.7 (Teil) | Admin „Jetzt verarbeiten“ ohne Warteschlangen-Sperre | Sperre `mail-queue` ([WORKER-PREFLIGHT.md](WORKER-PREFLIGHT.md#sperrnamen)) |
| AP-09.3 (Teil) | keine Sicherung vor Update (INFO-3), Tausch nicht atomar (INFO-4) | `Preflight::run('update')` warnt, `schema:update --backup` |
| AP-18.4 (Teil) | Sicherung ohne Fehler-Hook | `cms_backup_failed`, Alarm `backup.failed:*` |
| AP-15.2 (Teil), 42X-15 (Teil) | Cron-Fehlerisolierung: in 4.2.15 umgesetzt (07.12.2026); 4.3 ergänzt nur den Alarm | Alarm `cron.callback_failed:<hook>` |

## Unabhängig (blockiert 4.3.0 nicht)

| Punkt | Stand 10.12.2026 | Rest | Braucht |
|---|---|---|---|
| AP-01 | erledigt: alle zehn Prüfpunkte zur Laufzeit (Browser mit virtuellem Authenticator, OIDC-Attrappe, OpenLDAP); acht Befunde behoben (TMP-AP01-1 bis 8) | – | – |
| AP-02.4 | offen | Site-Kontext (Darstellung, keine Datenisolation): Entscheidung | Betreiber |
| AP-06.5–06.7 | 06.6 erledigt (Mitglieder-Kontingent, TMP-AP06-2); 06.7 erledigt bis auf das echte Ziel | 06.5 präparierte Bilder (Animation, 16 Bit) im Browser; echtes S3-Ziel | S3-Ziel |
| AP-08.3–08.8 | erledigt 10.12.2026 mit Anbieter-Attrappe: Zustandswechsel atomar (TMP-AP08-1), keine Rechnung aus Testkäufen (TMP-AP08-2), Webhooks, Test-/Live-Modus | Stripe-Erstattung einer Abo-Folgerechnung, Mollie live; Entscheidungen INFO-1 bis INFO-6 | Anbieter-Sandbox (Stripe, Mollie) |
| AP-11 | erledigt bis auf Browser-Reste: Ereignisse angebunden, Abmeldelink (RFC 8058), Rechte (TMP-AP11-2 bis 4); 11.12 XSS im Browser und 11.13 Last auf MariaDB und MySQL 8.0 erledigt | 11.10 verwaiste Uploads, 11.11 Massenaktionen im Browser; INFO-5 `touchSeen()` (Entscheidung zum Schreibbudget) | Browser |
| AP-12.1–12.6, 12.8, 42X-02 | erledigt 10.12.2026: 42X-02 und 11.13 auf MariaDB und MySQL 8.0; 12.1, 12.3, 12.4, 12.6, 12.8 außerhalb der Community mit Suite `core-performance`, acht Befunde behoben (TMP-AP12-7 bis 14) | 12.2 außerhalb der Community: Index für „Beliebt“ (INFO-11) mit Migration; feste Abfragen je Anfrage bündeln (INFO-12); Speicherbedarf einer einzelnen PDF-Erzeugung; `emailDatabaseBackup()` vor einer Anbindung reparieren (INFO-17) | – |
| AP-13.3 (Rest) | Prüfpunkte erledigt | Optionen ohne Oberfläche (INFO-2 bis 4): Produktentscheidung | Betreiber |
| AP-14.3 | erledigt im Browser (Fehlermeldungen, Pflichtfelder, Zoom 200 %, Fokus; TMP-AP14-5 bis 7) | Bildschirmleser (mit 42X-04) | NVDA/VoiceOver |
| AP-15.2–15.4 | erledigt 08.12.2026 | Semgrep blockierend schalten | – |
| AP-17.5, 17.6 | erledigt: Rechtstext-Hinweis, Pflichtseiten auch im Wartungsmodus erreichbar | Kommentare (INFO-1), Vorbelegung der Profilschalter (INFO-7): Entscheidung | Betreiber |
| AP-19.2–19.4 | erledigt 07.12.2026 | ein Lauf mit Anbieter-Antwort, die Anweisungen einschleust | KI-Anbieter-Attrappe |
| AP-20.2–20.4 | 20.4 erledigt ohne Befund (INFO-7) | 20.2 Zeichensatz, Dubletten, Wiederholbarkeit; 20.3 Feeds/Sitemap; LDAP-Anmeldung auf der Login-Seite (INFO-4): Entscheidung | Testinstallation |
| 42X-01 | erledigt im Core (4.2.11) | Theme-Patch `nachweise/42X-01-cms-phinit.patch` im Theme-Repository einspielen (T1) | externes Theme |
| 42X-04 | automatisch vorbereitet, drei Befunde behoben | Stichprobe mit NVDA und VoiceOver durch einen Menschen | NVDA/VoiceOver |
| 42X-05 | erledigt (4.2.11) | – | – |
| 42X-07 | geklärt (07.12.2026): Umfragen nur vorbereitet, Funktion folgt mit Community P2 | – | – |
| 42X-08 bis 42X-15 | erledigt 08.12.2026, Befunde behoben | Stripe-Abo-Folgerechnung erstatten (42X-13) | Stripe-Sandbox |

## Fortschreibung

- Ein Gate-Punkt gilt als geschlossen, wenn der zugehörige Prüfbericht ihn mit Nachweis als erledigt führt oder der
  Betreiber ein Restrisiko schriftlich annimmt (Eintrag in [DECISIONS.md](DECISIONS.md)).
- Neue Befunde aus 4.3-Arbeit an 4.2-Code werden als 4.2.n-Eintrag im Changelog geführt, wenn sie 4.2.0 betreffen.
