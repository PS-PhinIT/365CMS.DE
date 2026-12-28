# 365CMS 4.3.6: Audit über die Linie 4.3.x

> **Stand:** 2026-12-27 | **Ausgangsbasis:** 4.3.5 / Schema v28 / `main` = `c67fe11c2` | **Zielversion:** 4.3.6 / Schema v29 vorgeschlagen (F8-1) | **Status:** Audit abgeschlossen, Umsetzung läuft

Dieser Ordner enthält das Audit der gesamten Linie 4.3.x am Stand 4.3.5, einschließlich des Vorzeige-Themes
`cms-default`. Geprüft wurden:
- Sicherheit, Fehler und Best Practice;
- bekannte Lücken der Bibliotheken;
- Umgehung und Einschleusen;
- Leistung, Funktion und Verweise.

Maßgeblich für das Verhalten bleiben Code und `DOC/`.

[AUDIT-4.3.6.md](AUDIT-4.3.6.md) enthält:
- Vorgehen in 18 Prüfrunden;
- Ergebnis;
- alle Befunde mit Fundstelle, Ablauf, Beleg, Fix und Test;
- Arbeitspakete AP-436-01 … AP-436-23;
- geprüft ohne Befund, widerlegte Befunde und offene Fragen.

## Ergebnis in Kürze

208 gemeldete Befunde aus zwölf Bereichen und sechs Nachprüfungen. 9 sind widerlegt, 20 Duplikate sind zusammengeführt. Es bleiben **179 bestätigte Befunde**:

| Schwere | Anzahl |
|---|---:|
| kritisch | 0 |
| hoch | 4 |
| mittel | 26 |
| niedrig | 75 |
| Hinweis | 74 |

Die vier Befunde „hoch“:
- **AUTH-01:** MFA-Zwang umgangen bei Konten, deren einziger Faktor ein Passkey ist.
- **RACE-01:** Checkout `orders.php` ohne Bootstrap und Sitzung; niemand kann bestellen.
- **PERF-01:** Sitemap-Index ab 25.000 URLs leer, Neuaufbau bei jedem Aufruf.
- **PERF-19:** Schlagwort-Übersicht mit HTTP 500 ab etwa 55.000 Beiträgen.

**Alle bestätigten Befunde werden in 4.3.6 umgesetzt**, jede Schwere einschließlich der Hinweise.

## Arbeitspakete

23 Pakete für die parallele Umsetzung in getrennten Worktrees, nach Schwere geordnet. AP-436-23 bündelt alle Schemaänderungen und wird zuerst zusammengeführt. Regeln für gemeinsam berührte Dateien und die Zusammenführungsreihenfolge stehen im Katalog, Abschnitt 5.

| Paket | Inhalt | Befunde |
|---|---|---:|
| AP-436-01 | Anmeldung: MFA-Zwang für Passkey-Konten, Passkey-Registrierung, Login-Weiterleitung | 5 |
| AP-436-02 | Checkout `orders.php` und Rechnungsrechte | 3 |
| AP-436-03 | Sitemap und SEO-Dienste | 4 |
| AP-436-04 | Blog, Archive und Schlagwörter | 8 |
| AP-436-05 | Router, Sichtbarkeit, Weiterleitungen, Cache-Header | 10 |
| AP-436-06 | Sicherung, Datenbankwartung, Datenbankschicht | 7 |
| AP-436-07 | Core-Update, Installer, Betrieb, Release-Werkzeuge | 11 |
| AP-436-08 | Medien und Uploads | 8 |
| AP-436-09 | Site-Tables, Hub-Sites, Nachrichten, API | 7 |
| AP-436-10 | Datenschutz | 8 |
| AP-436-11 | `cms-default`: Barrierefreiheit, Darstellung, Skript | 10 |
| AP-436-12 | `cms-default`: Sprache `/en`, Navigation, Standardtexte | 10 |
| AP-436-13 | `cms-default`: Vorlagen, Bilder, Auszüge, Theme-Version | 13 |
| AP-436-14 | Suche, Autolinker, Kommentare, Frontend-Ladeleistung | 10 |
| AP-436-15 | Admin-Listen, Dashboard, Benutzerliste | 5 |
| AP-436-16 | Plugin `cms-importer` | 6 |
| AP-436-17 | Missbrauchsschutz: Ratenlimits, Newsletter, E-Mail-Änderung, Captcha | 7 |
| AP-436-18 | KI-Dienste | 6 |
| AP-436-19 | Admin-Editor JavaScript und Admin-Assets | 13 |
| AP-436-20 | Sanitizer, Bibliotheken, PDF | 6 |
| AP-436-21 | System, Einstellungen, Hooks, toter Code, Sprachkataloge | 9 |
| AP-436-22 | Dokumentation und Verweise | 11 |
| AP-436-23 | Datenbankschema v29 (Basis) | 2 |

## Offen

- Entscheidungen F8-1 und F8-3 … F8-13 des Betreibers. Bis dahin setzen die Pakete den im Katalog genannten Vorschlag um.
- Gegencheck gegen die GitHub-Advisory-Datenbank vor der Auslieferung (F8-2).
- Umsetzung der Pakete, je mit Regressionstest. Danach Gesamtlauf auf MariaDB 10.11 und MySQL 8.0, Changelog und Upgrade-Notiz.
- Für Changelog und Upgrade-Notiz 4.3.6 vorgemerkt (Abschlussprüfung, N2/N4):
  - Das Update auf 4.3.6 führt noch der Updater von 4.3.5 aus. Der Schutz aus UPD-01 und FILES-08 greift dabei noch nicht: `.well-known/`, `robots.txt`, `.user.ini`, Verifizierungsdateien und eigene Ordner im CMS-Verzeichnis werden gelöscht, eine angepasste `.htaccess` wird ohne `.htaccess.bak-*` überschrieben, Staging- und Rollback-Verzeichnis sind während des Updates ungesperrt. Hinweis: vorher sichern, danach zurückkopieren (steht in `DOC/admin/system-settings/UPDATES.md` und `DOC/INSTALLATION.md`).
  - Theme `cms-default` 1.2.0 (THEME-26): `CMS/themes/cms-default/update.json` ist schon angehoben. Core-Version, `CMS/update.json`, `Changelog.md` und `RELEASE/README-*` sind unverändert; unter `RELEASE/` sind nur `build-public.php` und `build-release.php` geändert (UPD-08/09).
