# AP-11 – Community-Modul (Version 4.2.11)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe; erstmals mit MariaDB 10.11 für die Suiten. Maßstab: [Audit-Katalog, AP-11](../AUDIT-KATALOG-4.2.0.md#ap-11-community-modul). Der Bericht betrifft nur AP-11; er ist keine Freigabe des gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Keine eigene Durchsicht des Moduls in diesem Lauf. Mit echter Datenbank laufen alle 24 `community-*`-Suiten grün; ein Datenschutz-Punkt wurde mit Messung bestätigt.

**Nachtrag 07.12.2026:** Umfragen geprüft (42X-07): Im Code gibt es nur Tabellen, Rechte, Export und Löschpfade, keine Funktion zum Anlegen, Abstimmen oder Anzeigen. Ein Befund (TMP-AP11-1, LOW): Die 4.2.0-Ankündigung und die Rechte-Oberfläche versprechen Umfragen, die es nicht gibt. Korrigiert in Oberfläche und Changelog.

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 11.1 Rechte | offen | Suite `community-access` grün (MariaDB). | Nebenwege (Suche, Sitemap, Feeds, Zitate, Mails, Export …) im Einzelnen. |
| 11.2 404 statt 403 | offen | Suiten `community-access`, `community-search-seo` grün. | Zeit- und Längenunterschiede. |
| 11.3 Sanktionen, Raten | offen | Suiten `community-sanctions`, `community-moderation` grün. | Parallele Anfragen über `/forum/api/*`. |
| 11.4 Schreibwege | offen | Suiten `community-captcha`, `community-spam`, `community-content` grün. | Vollständigkeit vor jedem Schreiben (Verschieben). |
| 11.5 Zähler | offen | Suiten `community-db`, `community-repositories` grün. | Abgleich Zählen gegen Summen. |
| 11.6 Datenschutz | ja (Teil) | Löschung mit allen Hooks auf MariaDB gemessen (siehe AP-10, TMP-AP10-2): Community-Tabellen werden bis auf `community_reactions` (Reaktion ohne Beitrag, INFO) geleert; Export und Aufbewahrung in `CommunityPrivacy`, `CommunityRetention`; Suite `community-privacy` grün. | `erase_mode` anonymize/delete im Einzelnen, `ip_hash` nie Klartext. |
| 11.7 Benachrichtigungen | offen | Suite `community-notify` grün. | Mail-Bombing, Rechte zum Zustellzeitpunkt. |
| 11.8 Suche | offen | Suite `community-search-seo` grün. | Rechtefilter vor Treffern, Drosselung. |
| 11.9 JSON-API | offen | Suite `community-api` grün. | Idempotenz, Größen. |
| 11.10 Anhänge | offen | Suite `community-uploads` grün (Pixelgrenze: AP-06). | Verwaiste Uploads, Sandbox-CSP im Browser. |
| 11.11 Moderation | offen | Suite `community-moderation` grün. | Pflichtgründe, Massenaktionen. |
| 11.12 Frontend | offen | Suiten `community-xss`, `community-render`, `community-frontend`, `community-a11y` grün. | Browser-Korpus. |
| 11.13 Leistung | offen | Suite `community-performance` grün (Abfragebudget, EXPLAIN gegen MariaDB). | Große Foren. |
| 11.14 Modul aus | offen | Suite `community-admin` grün. | Provider bei abgeschaltetem Modul. |
| 11.15 Umfragen | offen | Nicht geprüft (Katalog fordert Ende-zu-Ende-Stand, nicht Spekulation). | – |

## Abweichungen

### TMP-AP11-1 · Umfragen angekündigt, aber nicht vorhanden (LOW, umgesetzt)

- **Fundstellen:** `Changelog.md` (Abschnitt 4.2.0: „… Reaktionen, Umfragen, Abos …“); Rechte `poll` und `vote` in `CMS/core/Services/Community/Support/Settings.php:78, 112–116` und in der Rechte-Matrix `CMS/admin/views/community/index.php:475–476, 629`.
- **Ist-Stand:** Tabellen `community_polls`, `community_poll_options`, `community_poll_votes` (Schema v27), Spalte `community_topics.has_poll`, Rechteprüfung über `CommunityAccess::CONTENT_ACTIONS`, Export der eigenen Stimmen und Löschung (`CommunityPrivacy.php:101, 319`), Aufräumen im Papierkorb (`TrashRepository.php:42–44`). Kein Dienst, keine Route, keine Vorlage und kein JavaScript zum Anlegen, Bearbeiten, Abstimmen oder Anzeigen einer Umfrage (Skriptsuche nach `poll`, `community_poll`, `has_poll` in `CMS/`). `has_poll` wird nirgends gesetzt.
- **Auswirkung:** Betreiber vergeben Rechte, die nichts bewirken, und erwarten eine Funktion, die fehlt. Kein Sicherheits- oder Datenrisiko.
- **Korrektur:** Bezeichnungen der beiden Rechte in Deutsch und Englisch als „folgt mit Community P2“ gekennzeichnet; Changelog 4.2.11 stellt die 4.2.0-Ankündigung richtig. Die Funktion selbst bleibt Umfang von Community P2 (WP-C15 in `DOC_PLAN/v4.2/ROADMAP.md`), weil sie Anlegen, Bearbeiten, Abstimmen, Ergebnisse, Ablauf und Oberfläche umfasst und kein Fehler im Vorhandenen ist.
- **Regression:** keine eigene; die Suite `community-settings` prüft die Übersetzungsschlüssel weiter. **Status:** umgesetzt. **Konfidenz:** hoch.

## Testlauf und Übergabe

Alle 24 Suiten `community-*` einzeln im Gesamtlauf mit MariaDB 10.11: 0 fehlgeschlagen. Die Suiten decken die Prüfpunkte weitgehend ab (mit Mutanten); dieser Bericht ersetzt keine Durchsicht der 15 Punkte.

**Offen:** alle Punkte außer 11.6 (Teil) für eine eigene Durchsicht; Browser-Prüfung; Umfragen als Funktion (Community P2).
