# 365CMS Planungsstand

> **Stand:** 2027-01-02 | **Letzter Stand auf `main`:** 4.6.0 (Schema v36) | **Als Nächstes:** 4.6.1 Rechte und Zugriffsregeln abnehmen und ausliefern, gebaut mit Schema v37 ([v4/4.6-README.md](v4/4.6-README.md))

Dieses Dokument ist die zentrale Statusquelle für alle Pläne und Spezifikationen unter `DOC_PLAN/`.
Historische Entwurfs-, PR- und Zielversionsangaben in den Unterlagen beschreiben ihren damaligen Stand;
sie dürfen nicht als aktueller Auslieferungsstatus gelesen werden.

## Gesamtstatus

| Bereich | Status am 28.12.2026 | Nächster Umfang |
|---|---|---|
| Operative Workflows | ✅ auf 4.3.0 abgeglichen | Nur bei Produktänderungen fortschreiben |
| Admin-Menü/Profile | ✅ ausgeliefert | Regressionsprüfung bei neuen Admin-Seiten |
| Integrierte Plugins | ✅ 4.0.0-Parität hergestellt | Abweichungen nur als neue Anforderung behandeln |
| v4.1 Bereiche 1–5 | ✅ in 4.1.0 ausgeliefert | v26 bleibt historische Schema-Basis |
| v4.1 Bereich 6: CLI/Alerting | ✅ in 4.3.0 ausgeliefert (14.12.2026, PR #213): Konsole, Sperren, Vorprüfung, Alarme, Schema v28 | Fehlerbehebungen ab 4.3.1 |
| Audit 4.3.x | ✅ 47 Befunde ([v4/4.3-AUDIT.md](v4/4.3-AUDIT.md)); die sechs „mittel“ in 4.3.1 (20.12.2026, PR #216), „niedrig“ und Hinweise in 4.3.2 (22.12.2026, PR #220), die für 4.4 vorgemerkten Teile, offenen Fragen und fehlenden Tests in 4.3.3 (27.12.2026) | Restpunkte des Betriebs (Abschnitt 5 und 7 des Katalogs) |
| Übernommene 4.2-Reste | ✅ in 4.3.0 ausgeliefert: WXR-Import in Schritten, Zahlungen, Webhook-Ziel, PDF-Umbruch, LDAP-Anmeldung, `community:recount` | Reste mit Fremdsystem, Mensch oder Betreiberschlüssel nach [v4/4.3-CARRYOVER-4.2X.md](v4/4.3-CARRYOVER-4.2X.md) |
| Audit 4.2.0 (AP-01 bis AP-20) | ✅ alle Prüfpunkte geprüft, Befunde behoben und mit 4.2.21 ausgeliefert (13.12.2026); Gate vor 4.3.0 geschlossen | Reste mit Fremdsystem, Mensch oder Betreiberentscheidung nach [v4/4.3-CARRYOVER-4.2X.md](v4/4.3-CARRYOVER-4.2X.md) |
| Community P1 | ✅ in 4.2.0 ausgeliefert, Schema v27; Abnahme 42X-01 bis 42X-15 abgeschlossen | Screenreader-Stichprobe (42X-04), Theme-Patch im externen Theme (42X-01) |
| Community P2/P3 | 🟡 offen | Siehe Community-Roadmap |
| Freigabe-Ablauf (Inhaltsplattform A) | ✅ in 4.1.0 ausgeliefert | Wartung und Erweiterung |
| Felder/Typen (Inhaltsplattform B) | ✅ in 4.4.0: eigene Felder (32 Typen) und eigene Inhaltstypen | Stufe 3 (Wiederholung, Gruppe) in einem eigenen Release |
| Ergänzungen 4.4.0 vom 29.12.2026 | ✅ in 4.4.0: Performance, Mehrsprachigkeit, Formulare, Backups, Feldtypen, Tabellenvorlagen, Editor-Namen, Broken Link Checker, Video ([v4/4.4-CATALOG.md](v4/4.4-CATALOG.md#v44-06--fehler-aus-der-bestandsprüfung)) | – |
| Release 4.5.0 | ✅ in 4.5.0 ausgeliefert (31.12.2026), Schema v31: Arbeitsfassung für Beiträge, Seiten, eigene Einträge, Wissensdatenbank und Sprachfassungen mit Vorschau und Freigabe, Freigabepflicht, Befehlspalette, Warnung bei `*_en`; dazu Voreinstellungen für den Block-Editor ([v4/4.5-README.md](v4/4.5-README.md)) | Kleine Funde aus dem Audit in 4.5.1 behoben |
| Release 4.5.1 | ✅ in 4.5.1 ausgeliefert (01.01.2027), Schema v32: Notizen und Aufgaben, mehrstufige Freigabe, Arbeitsseite, Release-Pakete; dazu Broken Link Checker, Mehrfachauswahl, Newsletter aus Beiträgen, Schutz eigener Dateien beim Update ([v4/4.5-README.md](v4/4.5-README.md)) | 4.5.2 |
| Release 4.5.2 | ✅ in 4.5.2 ausgeliefert (01.01.2027), Schema v33: Download-Seite schaltbar, Upload-Seite mit Eingang, Seite „Cookies und Dienste“ ([v4/4.5-AUDIT.md](v4/4.5-AUDIT.md#stufe-452)) | 4.5.3 |
| Release 4.5.3 | ✅ in 4.5.3 ausgeliefert (01.01.2027), Schema v34: Bilder für Downloads, Abgleich mit öffentlichen Repositorys auf GitHub ([v4/4.5-AUDIT.md](v4/4.5-AUDIT.md#stufe-453)) | 4.5.4 |
| Release 4.5.4 | ✅ in 4.5.4 ausgeliefert (02.01.2027), Schema v35: Listenansichten, Prüfer für Barrierefreiheit, „Als Benutzer ansehen“ ([v4/4.5-AUDIT.md](v4/4.5-AUDIT.md#stufe-454)) | 4.6.0 |
| Release 4.6.0 | ✅ in 4.6.0 ausgeliefert (02.01.2027), Schema v36: E-Rechnung als ZUGFeRD und XRechnung, ab Werk aus ([v4/4.6-AUDIT.md](v4/4.6-AUDIT.md#stufe-460)) | Rechtslage an den Originalen |
| Release 4.6.1 | 🟡 gebaut und gegengeprüft (02.01.2027), noch nicht ausgeliefert, Schema v37: Rechte in der Redaktion, Termine für Seiten, Zugriffsregeln für Inhalte und Blöcke ([v4/4.6-AUDIT.md](v4/4.6-AUDIT.md#stufe-461)) | Z9, Z10, Auslieferung |
| Releases 4.6.2 und 4.6.3 | 🔴 geplant, Spezifikation vom 02.01.2027 ([v4/4.6-README.md](v4/4.6-README.md)): zeitversetzte Freigabe, Gutscheine | Frage Nr. 6 an den Betreiber |
| Releases 4.7 bis 4.9 | 🔴 geplant: Funktionen aus dem Vergleich mit anderen CMS, schrittweise verteilt ([v4/4.5-ROADMAP.md](v4/4.5-ROADMAP.md)) | Entscheidungen D50-01, D50-03, D50-05 |
| Release 5.0: visueller Seiten-Baukasten | 🔴 für 5.0.0 bis 5.x vorgemerkt ([v5/5.0-BAUKASTEN.md](v5/5.0-BAUKASTEN.md)) | Entscheidungen DBK-01 bis DBK-06 |
| Releases 6.x | 🔴 vorgemerkt ([v6/README.md](v6/README.md)) | Entscheidungen D60-01 bis D60-05 |
| Zwischenaudit je Version | ✅ für 4.4 und 4.5 abgeschlossen ([ZWISCHENAUDIT.md](ZWISCHENAUDIT.md)) | 4.6.0 abgeschlossen, 4.6.1 mit Z1 bis Z8, offen 4.6.2 und 4.6.3 ([v4/4.6-AUDIT.md](v4/4.6-AUDIT.md)) |
| Audit-Läufe zu 4.4 | ✅ je Thema ein Lauf, A1 bis A10 fertig, Korrekturen bis 4.4.6 ausgeliefert ([v4/4.4-AUDIT-PLAN.md](v4/4.4-AUDIT-PLAN.md)) | – |
| Mehrsprachigkeit (Inhaltsplattform C) | ✅ in 4.4.0 | Formulare, Newsletter und Feeds nur bei Bedarf |
| Live Editor Preview | ✅ in 4.4.0 | – |
| Managed Public API | ✅ in 4.4.0, nur lesend | Schreibende Endpunkte nach Bedarf |
| Link-Eigenschaften im Editor, Kennzeichnung „Anzeige“ | ✅ in 4.3.5 ausgeliefert (27.12.2026, [v4/4.3.5-README.md](v4/4.3.5-README.md), Schema bleibt v28); Entscheidungen D435-01 … D435-22 angenommen | Kennzeichnung für Seiten (Dienst vorbereitet), Bildschirmleser-Stichprobe des Link-Panels |
| Audit 4.3.x (4.3.6) | ✅ in 4.3.6 ausgeliefert (28.12.2026, [v4/4.3.6-README.md](v4/4.3.6-README.md), Schema v29): alle 179 Befunde aus dem Katalog [v4/4.3.6-AUDIT.md](v4/4.3.6-AUDIT.md) in AP-436-01 … AP-436-23 umgesetzt; Entscheidungen F8-1, F8-3 … F8-13 wie vorgeschlagen | für 4.4 vorgemerkt: Sperre von `cron.php` als root, globale Zeitzone, KI für Redakteure |

## Noch offene Punkte

### Release 4.3.0

- [x] Spezifikation von Konsole, Alarmen, Betriebsvertrag, Schema v28, Sicherheit, Tests und Umsetzungsplan
  ([v4/4.3-README.md](v4/4.3-README.md), 07.12.2026).
- [x] Entscheidungen D43-01 bis D43-06 und D43-08 bis D43-10 freigeben, dazu D43-11 bis D43-14
  ([v4/4.3-DECISIONS.md](v4/4.3-DECISIONS.md), 14.12.2026). Alles in PR #213 ist 4.3.0; ab 4.3.1 Fehlerbehebungen.
- [x] Übernommene 4.2-Reste in 4.3.0: WXR-Import in Schritten, LDAP-Anmeldung, Zahlungs-Hinweise, Webhook-Ziel,
  PDF-Umbruch, `community:recount` (Welle W4).
- [x] Zentrale CLI `CMS/cli.php` mit sicher freigegebenen Unterbefehlen (Wellen W1, W2).
- [x] Echtzeit-Alerting: Webhook-Ereignis `alert.raised`, Hook `cms_alert_raised` (Welle W3).
- [x] Gemeinsame Sperren, Vorprüfung und Laufergebnisse für Konsole, Cron und Admin (Welle W1).
- [x] Automatisierte Tests, Dokumentation und Release-Nachweise für alle Punkte: Laufzeitprüfung 4.2.0 → 4.3.0 auf MariaDB 10.11
  und MySQL 8.0 (Suite `release-4.3.0`), Doku unter `DOC/`, Pakete und Release-Notiz unter `RELEASE/` (Welle W5).
- [x] **4.3.0 ausgeliefert** (14.12.2026, unsigniert). Der Marketplace-Upload `RELEASE/PUBLIC/` steht auf 4.3.0 (Plugins und
  Themes unverändert, `build-public.php --keep-catalog`); hochladen muss ihn der Betreiber.
- [x] Gate-Punkte aus der 4.2.x-Linie geschlossen ([v4/4.3-CARRYOVER-4.2X.md](v4/4.3-CARRYOVER-4.2X.md), 10.12.2026);
  offen bleibt nur der Ed25519-Schlüssel des Betreibers für 42X-06 (4.2.21 bis 4.2.24 bewusst unsigniert, Entscheidung 13.12.2026;
  4.3.0 ebenfalls unsigniert, Entscheidung 14.12.2026).

### Release 4.3.1 bis 4.3.3

- [x] Audit 4.3.x: Katalog mit 47 Befunden, davon 6 „mittel“, 0 hoch, 0 kritisch ([v4/4.3-AUDIT.md](v4/4.3-AUDIT.md), 15.12.2026).
- [x] **4.3.1 ausgeliefert** (20.12.2026, unsigniert, PR #216): AP-431-01 … 06 mit Regressionstests, Schema unverändert v28.
  Der Marketplace-Upload `RELEASE/PUBLIC/` steht auf 4.3.1; hochladen muss ihn der Betreiber.
- [x] **4.3.2 ausgeliefert** (22.12.2026, unsigniert, PR #220): AP-432-01 … 04 (Befunde „niedrig“ und Hinweise) mit Regressionstests und den fehlenden Testfällen aus dem Katalog, Schema unverändert v28.
  Der Marketplace-Upload `RELEASE/PUBLIC/` steht auf 4.3.2 (cms-importer 3.2.1); hochladen muss ihn der Betreiber.
- [x] **4.3.3 ausgeliefert** (27.12.2026, unsigniert): AP-433-01 … 04 mit den für 4.4 vorgemerkten Teilen aus dem Audit 4.3, den offenen Fragen aus Abschnitt 7 und den fehlenden Testfällen, je mit Regressionstest; Schema unverändert v28.
  Der Marketplace-Upload `RELEASE/PUBLIC/` steht auf 4.3.3 (cms-importer 3.2.2 im Core-Paket); hochladen muss ihn der Betreiber.
- [x] Restpunkte nach 4.3.3 ([v4/4.3-AUDIT.md](v4/4.3-AUDIT.md), Abschnitt 5): REPAIR/OPTIMIZE ohne Sperre `schema` und `createDefaultAdmin()` bei gleichzeitigem Erststart erledigt mit 4.3.4 (AP-434-05, Suiten `ops` und `schema-upgrade`); die Sperrrichtlinie im Verzeichnis bleibt Sache des Betriebs.

### Release 4.3.4

- [x] **4.3.4 ausgeliefert** (27.12.2026, unsigniert): AP-434-01 … 07 mit den Restpunkten aus dem Audit von 4.2.0 (Medien und Archive, Fremdtexte und Webhooks, Schlüsselwechsel, Rollen-Hooks und KI, CSV- und Feed-Importe, Abbruch im Update-Tausch, Barrierefreiheit und Moderation), je mit Regressionstest; dazu aktualisierte und bereinigte Bibliotheken (alle unter `CMS/assets/`, kein `CMS/vendor/` mehr), Schema unverändert v28. Abgleich der Reste in [v4/4.3-CARRYOVER-4.2X.md](v4/4.3-CARRYOVER-4.2X.md).
  Der Marketplace-Upload `RELEASE/PUBLIC/` steht auf 4.3.4, die Core-Pakete liegen seitdem nur noch unter `RELEASE/PUBLIC/core/365cms/`; hochladen muss ihn der Betreiber.
- [x] Lücken aus der Nachprüfung von 4.3.4 mit 4.3.5 schließen ([v4/4.3-CARRYOVER-4.2X.md](v4/4.3-CARRYOVER-4.2X.md#mit-435-geschlossen)): feste Theme-Texte (AP-14.5), umgekehrte Kollision im Content-Import, Audit-Zeile für Update-Reste, Entra `error[]`, Cache des `AdminNoticeService`, Abfragemuster in `ApiRouter`/`FeedService`, zwei Reste zu WCAG 1.4.12.

### Release 4.3.5

- [x] **4.3.5 ausgeliefert** (27.12.2026, unsigniert): Link-Eigenschaften im Editor und Kennzeichnung „Anzeige“ für Beiträge ([v4/4.3.5-README.md](v4/4.3.5-README.md), Entscheidungen D435-01 … D435-22), die Lücken aus der Nachprüfung von 4.3.4 (siehe oben), Leistung von Kategoriearchiv und Formulareingängen (AP-434-06), Archivprüfung für Update, Sicherung und Doku-Sync sowie die wiederhergestellten Werkzeuge unter `RELEASE/tools/`; Schema unverändert v28.
  Der Marketplace-Upload `RELEASE/PUBLIC/` steht auf 4.3.5; hochladen muss ihn der Betreiber.
- [ ] Offen über 4.3.5 hinaus: Bildschirmleser-Stichprobe (42X-04, AP-14.3, Link-Panel), Kategoriezählung auf MySQL 8.0 ab rund 25.000 Beiträgen und Kategoriefilter im Redaktionskalender, Seitenaufteilung des Medienordners (INFO-13), Suchen unter Last und Lauf hinter nginx/PHP-FPM, Kennzeichnung „Anzeige“ für Seiten (Changelog 4.3.5, „Bekannte offene Punkte“).

### Audit 4.3.x (4.3.6)

- [x] Audit über die Linie 4.3.x am Stand 4.3.5 ([v4/4.3.6-AUDIT.md](v4/4.3.6-AUDIT.md), 27.12.2026): zwölf Bereiche und sechs Nachprüfungen, 208 Meldungen, 9 widerlegt, 20 Duplikate, 179 bestätigte Befunde (0 kritisch, 4 hoch, 26 mittel, 75 niedrig, 74 Hinweise).
- [x] Entscheidungen des Betreibers: Schema v29 nur hinzufügend (F8-1); F8-3 … F8-13 wie im Katalog vorgeschlagen.
- [x] AP-436-23 (Schema, Basis) umgesetzt und zuerst zusammengeführt.
- [x] Pakete „hoch“ umgesetzt: AP-436-01 … AP-436-04 (AUTH-01, RACE-01, PERF-01, PERF-19).
- [x] Pakete „mittel“ umgesetzt: AP-436-05 … AP-436-16.
- [x] Pakete „niedrig“ und Hinweise umgesetzt: AP-436-17 … AP-436-22.
- [x] Nachprüfung und Korrekturen der zusammengeführten Pakete (`073e443ab` … `1fb8009ad`).
- [x] Gesamtlauf aller Suiten auf MariaDB 10.11 und MySQL 8.0.

### Release 4.3.7

- [x] **4.3.7** (28.12.2026, unsigniert): WebP-Massenkonvertierung unter Performance → Medien-Optimierung korrigiert und in Batches aufgeteilt, Funktionsprüfung der Bereiche Medien und Performance, ohne Schemaänderung (v29).
  Der Marketplace-Upload `RELEASE/PUBLIC/` steht auf 4.3.7; hochladen muss ihn der Betreiber.
- [ ] WebP-Fassungen der Bildgrößen (`-small` … `-banner`) schon beim Upload erzeugen.

### Release 4.3.6

- [x] **4.3.6 ausgeliefert** (28.12.2026, unsigniert): alle 179 Befunde aus dem Audit der Linie 4.3.x ([v4/4.3.6-README.md](v4/4.3.6-README.md)), Theme `cms-default` 1.2.0, Schema v29 (Tabellen `spam_blacklist` und `monitoring_trends`, Spalte `post_tag_rel.sort_at`, Indizes, einmalige Datenübernahmen).
- [x] Advisory-Gegencheck gegen die GitHub-Advisory-Datenbank (F8-2): erledigt am 28.12.2026, kein gebündeltes Paket betroffen ([v4/4.3.6-ADVISORIES.md](v4/4.3.6-ADVISORIES.md)).
- [ ] Offen über 4.3.6 hinaus: siehe [v4/4.3.6-README.md](v4/4.3.6-README.md#offene-probleme-aus-der-umsetzung) und Changelog 4.3.6, „Bekannte offene Punkte“; mit 4.4.0 erledigt: harte Sperre von `cron.php` als root (F8-5), globale Zeitzone (F8-4); mit 4.4.3 erledigt: KI-Funktionen für weitere Rollen (F8-8).

### Inhaltsplattform

- [x] Teil B: Feldgruppen und wiederverwendbare Feldtypen für bestehende Inhaltstypen (Beiträge, Seiten; 29.12.2026, Suite `custom-fields`).
- [x] Teil B: Eigene Inhaltstypen mit Editor, Routing, Vorlagen, Papierkorb, Suche und Austausch (29.12.2026, Suite `content-entries`).
- [ ] Teil B: Offene Entscheidungen zu Code-/UI-Definitionen und Kommentaren festlegen.
- [x] Teil C: Sprachmodell und Migration von festen `*_en`-Spalten auf beliebige Sprachen.
- [x] Teil C: Sprachverwaltung, Routing, Sitemaps, Suche und Übersetzungsstatus je Sprache.
- [x] Teil C: Downloads und Knowledgebase mehrsprachig und mit eigenen Feldern (29.12.2026, Suite `feature-translations`).
- [ ] Teil C: Formulare, Newsletter und Feeds nur bei Bedarf migrieren.

Diese Punkte sind für 4.4 in [v4/4.4-README.md](v4/4.4-README.md) zusammengeführt.

### Release 4.4.0

- [x] W1: Custom Fields für Beiträge und Seiten, Schema v30 (29.12.2026); Gate geprüft mit den Suiten `custom-fields` und `schema-v30`.
- [x] W2: Eigene Inhaltstypen mit Custom Fields (29.12.2026); Gate geprüft mit der Suite `content-entries`.
- [x] Bestandsprüfung für die Ergänzungen vom 29.12.2026: Befunde in [v4/4.4-CATALOG.md](v4/4.4-CATALOG.md#v44-06--fehler-aus-der-bestandsprüfung).
- [x] E1: Fehler aus der Bestandsprüfung beheben (V44-06). Sieben Punkte sind mit 4.3.10 erledigt ([PR 247](https://github.com/PS-PhinIT/365CMS.DE/pull/247)); Nr. 16 ist im 4.4-Zweig behoben, Nr. 14 wandert zu V44-05; 15 ist eingegrenzt (D44-34), 17 behoben (29.12.2026).
- [x] E2: Backup-Zeitplan (V44-07), Performance mit kritischem CSS (V44-08) und Vorab-Laden (V50-64) (29.12.2026); Gates geprüft mit den Suiten `backup-schedule` und `page-loading` und Bildvergleichen im Browser.
- [x] E3: Feldtypen Stufe 1 und 2 (V44-09), Formularvorlagen, -mails, Widerruf und Kündigung (V44-10) (29.12.2026); Gates geprüft mit den Suiten `custom-fields` und `forms` und im Browser. Offen für den Betreiber: anwaltliche Prüfung der Rechtstexte.
- [x] E4: Tabellenvorlagen mit CSV-Import (V44-12, V44-06 Nr. 8) und Editor-Namen (V44-13) erledigt (29.12.2026, Suite `site-tables`); Video (V44-14) erledigt (Suite `video`); Broken Link Checker (V44-15, V44-06 Nr. 9) erledigt (Suite `link-checker`).
- [x] W3: Sprachmodell mit weiteren Sprachen, SEO je Sprache und Ausgabe erledigt (V44-02, V44-11.1, V44-06 Nr. 4, 29.12.2026; Suite `translations` mit Französisch und Italienisch); Menüs, Begriffe, Hub-Sites und Einträge erledigt (V44-11.2/.3, Suite `translation-texts`); DeepL und Google Translate erledigt (V44-11.4/.5, Suite `translation-service`; echte Anfragen mit gültigem Schlüssel stehen aus); Zeitzone (V44-05, V44-06 Nr. 14) und Datumsformat im Theme erledigt (Suite `site-timezone`); KI-Crawler und `llms.txt` erledigt (V50-41, Suite `ai-crawlers`).
- [x] Live-Splitscreen-Vorschau im Redaktionseditor (Welle W4, 29.12.2026).
- [x] Managed Public REST API mit Client Credentials/API-Keys und OpenAPI (Welle W5, 29.12.2026, Suite `public-api`).
- [x] W6: Downloads und Wissensdatenbank, Abnahme A9 und Paket 4.4.0 (29.12.2026; [Ergebnis](v4/4.4-AUDIT-PLAN.md#ergebnis-a9)). Veröffentlichung durch den Betreiber.
- [x] Vorgriffe auf 5.0 in 4.4.0: V50-64 erledigt; Widerrufs- und Kündigungsfunktion mit E3 erledigt; V50-41 erledigt; V50-07 erledigt (29.12.2026, Suite `edit-lock`) ([v4/4.4-ROADMAP.md](v4/4.4-ROADMAP.md#vorgriffe-auf-50)).
- [x] 4.4.1 Medien: Fokuspunkt und Zuschnitt, Upload in Teilstücken, Datei ersetzen, Alternativtext-Vorschläge (V50-16 bis V50-19, 29.12.2026, Suite `media-editing`). Offen: Vorschläge mit einem echten KI-Anbieter prüfen.
- [x] 4.4.2 SEO und Sprachen: Google Consent Mode v2, strukturierte Daten aus Feldern, interne Linkvorschläge, Fachglossar und XLIFF (V50-29, V50-39, V50-40, V50-44, 30.12.2026, Suiten `analytics-consent`, `entry-schema`, `internal-links`, `translation-exchange`). Offen: Test für Rich-Suchergebnisse an einer öffentlichen Seite, XLIFF-Rundlauf mit einem Übersetzungsprogramm.
- [x] 4.4.3 Sicherheit: Fehlerschutz mit abgesichertem Modus, Dateiprüfung, bekannte Geräte und geleakte Passwörter, Stückliste, KI-Hilfe für weitere Rollen, LDAP-Verzögerung (V50-54, V50-55, V50-56, V50-61, F8-8, 30.12.2026, Suiten `plugin-guard`, `file-integrity`, `known-devices`, `sbom`, `ai-role-access`). Offen: Einstufung nach dem Cyber Resilience Act (rechtlich), Abfrage bei Have I Been Pwned an einer echten Installation, LDAP-Anmeldung gegen ein echtes Verzeichnis.
- [x] 4.4.4 Audit A3 bis A5: Funktionen, Lücken, Verweise (30.12.2026, Suite `release-4.4.4`, [Ergebnis](v4/4.4-AUDIT-PLAN.md#ergebnis-a3-bis-a5)).
- [x] 4.4.5 Audit A6 bis A8: Variablen und Konfiguration, Leistung, Best Practice (30.12.2026, Suite `release-4.4.5`, [Ergebnis](v4/4.4-AUDIT-PLAN.md#ergebnis-a6-bis-a8)).
- [x] 4.4.6 Audit A10: zweiter Durchgang über alle Bereiche, 160 bestätigte Funde (30.12.2026, Suite `release-4.4.6`, [Ergebnis](v4/4.4-AUDIT-PLAN.md#ergebnis-a10)).

### Releases 4.5 bis 5.0

Stufen und Abnahme: [v4/4.5-ROADMAP.md](v4/4.5-ROADMAP.md).

- [x] Spezifikation für 4.5.0 bis 4.5.2: Umfang, Datenmodell, Entscheidungen, Sicherheit, Tests ([v4/4.5-README.md](v4/4.5-README.md), 30.12.2026).
- [x] Entscheidungen für 4.5.0: Freigabepflicht und Downloads (D45-51, D45-52, 30.12.2026).
- [x] Voreinstellungen für den Block-Editor unter Einstellungen → Inhalte; neue Links stehen auf „Folgen“ (4.5.0, 31.12.2026).
- [x] Offene Fragen zu 4.5.1, zur Upload-Seite und zur fremden Ansicht beantwortet (D45-58 bis D45-65, 31.12.2026, [v4/4.5-DECISIONS.md](v4/4.5-DECISIONS.md)).
- [x] Offene Fragen zum Abgleich mit GitHub (4.5.3) beantwortet (D45-82 bis D45-84, 31.12.2026, [v4/4.5-DECISIONS.md](v4/4.5-DECISIONS.md)).
- [x] Öffentliche Download-Seite mit Schalter und öffentliche Upload-Seite als 4.5.2 eingeplant (V45-DL, V45-UP, D45-53 bis D45-57, 31.12.2026).
- [x] Bilder für Downloads und Abgleich mit öffentlichen Repositorys auf GitHub als 4.5.3 eingeplant (V45-BILD, V45-GH, D45-66 bis D45-81, 31.12.2026).
- [x] Downloads vorgezogen: öffentliche Download- und Upload-Seite wird 4.5.2, Bilder und GitHub 4.5.3, Listenansichten, Barrierefreiheit und fremde Ansicht 4.5.4 (Wunsch vom 01.01.2027).
- [x] Abschluss-Audit 4.5.0, Läufe Z1 bis Z9: kein kritischer oder hoher Fund, alle mittleren behoben ([v4/4.5-AUDIT.md](v4/4.5-AUDIT.md#stufe-450), 31.12.2026).
- [x] **4.5.0 ausgeliefert** (31.12.2026, Schema v31, unsigniert), Abnahme Z10 im [Protokoll](v4/4.5-AUDIT.md#stufe-450).
- [x] 4.5.1: kleine Funde aus dem Audit zu 4.5.0 (Z2-01, Z2-02, Z2-05, Z3-01, Z3-02, Z5-01, Z5-06).
- [x] 4.5.1: Notizen und Aufgaben an Inhalten und Blöcken (V50-08), gebaut und gegengeprüft.
- [x] 4.5.1: Mehrstufige Freigabe (V50-10), gebaut und gegengeprüft.
- [x] 4.5.1: Arbeitsseite „Freigaben und Aufgaben“, gebaut und gegengeprüft (01.01.2027).
- [x] 4.5.1: Release-Pakete mit Zeitplan, Rücknahme und Alarm (V50-09), gebaut und gegengeprüft; nach der Planung geänderte Inhalte erscheinen erst nach neuem Planen (01.01.2027). Bekannte Grenzen stehen in [v4/4.5-README.md](v4/4.5-README.md#bekannte-grenzen-von-freigabe-notizen-und-paketen-in-451).
- [ ] Mit Freigabestufen gibt es den Status „Privat“ nicht; die letzte Freigabe müsste den gewünschten Status kennen (Fund vom 01.01.2027).
- [ ] Notizen: Wer seine Mitteilung löscht, kann zu derselben Notiz eine zweite Mail erhalten (Fund vom 01.01.2027).
- [x] 4.5.1: Broken Link Checker instand setzen, Archivseiten aufnehmen, interne Links auf fehlerhafte Slugs prüfen (V45-LINK, 01.01.2027).
- [x] 4.5.1: Mehrfachauswahl in Adminlisten wie Broken Link Checker, Plugins und Themes (V45-MEHR, 01.01.2027).
- [x] 4.5.1: Updates lassen selbst angelegte Ordner und Dateien stehen, zum Beispiel `DOC` im Root (V45-UPD, 01.01.2027).
- [x] 4.5.1: Landingpage von alten Vorgabewerten befreit, Adminseite ohne vorausgefüllte Felder (V45-LAND, 01.01.2027).
- [x] 4.5.1: Aufruf über Hub-Domains, MultiSites-Domains und andere Aliasnamen lädt Styles, Skripte, Bilder und Formulare; `www.` gilt bei Hub-Domains mit (V45-HOST, 01.01.2027).
- [x] 4.5.1: Platzhalter wie „Spalte 1“ erscheinen bei Tabellen nicht mehr auf der Website (01.01.2027).
- [x] 4.5.1: `.htaccess` mit eigenem Abschnitt für LiteSpeed; statische Dateien erhalten dort die Sicherheits-Header, `setifempty` erscheint nicht mehr als Kopfzeile (01.01.2027).
- [x] **4.5.1 ausgeliefert** (01.01.2027, Schema v32, unsigniert), Abschluss-Audit und Abnahme im [Protokoll](v4/4.5-AUDIT.md#stufe-451).
- [ ] Nach der Auslieferung von 4.5.1 auf einer Website mit LiteSpeed die Kopfzeilen statischer Dateien gegenprüfen.
- [ ] Zwei Administratoren können sich im selben Moment gegenseitig löschen; eine Prüfung auf den letzten Administrator fehlt (Fund vom 01.01.2027).
- [x] 4.5.1: Newsletter zeigt das Standard-Thema nicht mehr doppelt (01.01.2027).
- [x] 4.5.1: Newsletter-Kampagnen aus Beiträgen mit fertigen Vorlagen (V45-NEWS, 01.01.2027).
- [x] 4.5.1: Der Nur-Text-Teil aller Mails nennt die Adressen der Links (01.01.2027).
- [x] 4.5.1: Fünf Layouts für Newsletter-Seiten und Mails (V45-NLAY, 01.01.2027).
- [x] 4.5.1: Rückfrage vor dem Löschen auch ohne JavaScript bei Feed-Quellen, Feed-Artikeln, Benutzern und Kommentaren (ältere Sammelaktionen).
- [ ] Broken Link Checker: Forum als Quelle und Ziel aufnehmen (später).
- [x] Live-Audit vom 31.12.2026, bis zu 18 Abfragen je Seite für Menülinks auf englischen Übersichtsseiten: Der Kern ist seit 4.5.0 korrigiert. Nachmessung am 01.01.2027 mit eigenem Theme und Plugins auf Blog, Startseite, Schlagwort, Seite, Suche und Downloads: keine Abfrage je Menülink. Auch mit 4.4.6 ließ es sich dort nicht nachstellen.
- [x] Vor dem Bau von 4.5.3 das Verhalten von GitHub messen; was offenblieb, steht dabei ([v4/4.5-ARCHITECTURE.md](v4/4.5-ARCHITECTURE.md#vor-dem-bau-messen), 01.01.2027).
- [x] 4.5.2: Öffentliche Download-Seite ausschaltbar oder nur für Angemeldete (V45-DL, ausgeliefert 01.01.2027).
- [x] 4.5.2: Öffentliche Upload-Seite mit vier Zugängen, Einladungen und Seite „Eingegangene Dateien“ (V45-UP, ausgeliefert 01.01.2027).
- [x] 4.5.2: Seite „Cookies und Dienste“ unter `/cookies` statt `/cookie-einstellungen`, auch ohne Banner mit Angaben (V45-COOKIE, ausgeliefert 01.01.2027).
- [x] 4.5.2: Abnahme Z10 und Auslieferung (01.01.2027).
- [ ] `Router::redirect()` lässt bei einer Installation im Unterordner den Ordner weg (A45-2-05; der Aufbau ist laut Dokumentation nicht unterstützt).
- [x] 4.5.3: Bilder für Downloads, Kategorien und Karten (V45-BILD), gebaut und gegengeprüft (01.01.2027).
- [x] 4.5.3: Abgleich mit öffentlichen Repositorys auf GitHub (V45-GH), gebaut und gegengeprüft (01.01.2027).
- [x] 4.5.3: Audit-Läufe Z1 bis Z8 ([v4/4.5-AUDIT.md](v4/4.5-AUDIT.md#stufe-453), 01.01.2027).
- [x] 4.5.3: Läufe Z9 und Z10, Auslieferung (01.01.2027).
- [x] 4.5.3: Abruf gegen das echte GitHub geprüft (01.01.2027). Umbenennung, erreichte Grenzen und ein eigener Zugangsschlüssel sind dort nicht geprüft.
- [x] 4.5.3: Zwei Installationen mit verschiedenem Präfix in einer Datenbank; feste Namen von Fremdschlüsseln verhinderten dort einzelne Tabellen (01.01.2027).
- [x] 4.5.3: Das Datenbank-Update ergänzt auch fehlende Spalten mit Ziffern im Namen, zum Beispiel `upload_files.sha256` (01.01.2027).
- [ ] Ist die einzige Rolle eines Downloads gelöscht, lehnt der Editor das Speichern ab (Fund vom 01.01.2027).
- [x] 4.5.4: Listenansichten für sieben Listen (V50-12), gebaut und gegengeprüft (02.01.2027).
- [x] 4.5.4: Prüfer für Barrierefreiheit im Editor und als Bericht, Alternativtext in Bild und Karussell (V50-13), gebaut und gegengeprüft (02.01.2027).
- [x] 4.5.4: „Als Benutzer ansehen“ mit Schreibsperre und Protokoll (V50-14), gebaut und gegengeprüft (02.01.2027).
- [x] 4.5.4: Audit-Läufe Z1 bis Z8 ([v4/4.5-AUDIT.md](v4/4.5-AUDIT.md#stufe-454), 02.01.2027).
- [x] 4.5.4: Läufe Z9 und Z10, Auslieferung (02.01.2027).
- [ ] *SEO-Dashboard* bei sehr vielen Beiträgen beschleunigen, zum Beispiel mit den Zahlen aus dem Bericht *Barrierefreiheit prüfen* (A45-4-19).
- [ ] Reines HTML: Bilder in Listenpunkten, Zitaten und Überschriften fehlen auf der Website, `<figure><a><img>` verliert den Link (Fund vom 02.01.2027, auch in älteren Versionen).
- [ ] KI-Übersetzung mit `skip_html_blocks`: prüfen, ob sie Absätze mit Bild aus reinem HTML überspringt (Fund vom 02.01.2027).
- [ ] `content-drafts`: Die Prüfung „genug Abläufe“ hängt am Zeitfenster und scheitert auf ausgelasteten Maschinen.
- [x] Spezifikation für 4.6.0 bis 4.6.3: Umfang, Datenmodell, Entscheidungen, Sicherheit, Tests, Auditprotokoll ([v4/4.6-README.md](v4/4.6-README.md), 02.01.2027).
- [ ] 4.6: offene Fragen an den Betreiber ([v4/4.6-DECISIONS.md](v4/4.6-DECISIONS.md#offen-für-den-betreiber)). 4.6.0 ist nach den Empfehlungen zu Nr. 1 und 2 gebaut, 4.6.1 nach denen zu Nr. 3 bis 5; offen ist Nr. 6 vor 4.6.2.
- [ ] 4.6.0: Rechtslage zur E-Rechnung an den Originalen prüfen, L1 bis L23 ([v4/4.6-CATALOG.md](v4/4.6-CATALOG.md#rechtslage)). Die Seiten waren am 02.01.2027 nicht erreichbar. Ausgeliefert nach der Vorgabe des Betreibers, fertige Versionen ohne Rückfrage zu übernehmen; die Funktion ist ab Werk aus. Vor dem Einschalten steuerlich prüfen lassen. Typcode 384 für das Storno steuerlich bestätigen lassen (L17).
- [x] 4.6.0: Betreiber auf die Fristen hinweisen, in Verwaltung und Hilfe ([E-INVOICES.md](../DOC/admin/subscription/E-INVOICES.md#fristen), 02.01.2027).
- [x] 4.6.0: E-Rechnung als ZUGFeRD und XRechnung gebaut (V50-23), Schema v36 (02.01.2027, Gruppen `einvoice`, `einvoice-pdf`, `invoices`, `invoice-admin`, `checkout-business`, `schema-v36`).
- [x] 4.6.0: Läufe Z1 bis Z8 ([v4/4.6-AUDIT.md](v4/4.6-AUDIT.md#stufe-460), 02.01.2027).
- [x] 4.6.0: Läufe Z9 und Z10, Auslieferung (02.01.2027).
- [x] 4.6.1: Gleichzeitiges Anlegen desselben Eintrags in `UpdateService::setCache()` ohne Fehlermeldung (A46-0-17, 02.01.2027, Gruppe `update-swap`).
- [ ] 4.6.0: Muster mit der amtlichen Prüfkonfiguration der KoSIT prüfen, sobald sie erreichbar ist.
- [ ] 4.6.0: Entscheiden, ob ein Telefon aus der Karte „E-Rechnung“ auch bei ausgeschalteter E-Rechnung auf dem PDF steht (A46-0-04).
- [ ] Steuersatz an der Bestellung speichern, damit Kleinstbeträge bis 1,00 Euro den richtigen Satz nennen (A46-0-05, auch in älteren Versionen).
- [x] Verlängerungen: Der Leistungszeitraum endet am Tag vor dem Folgetermin, auch wenn der Anbieter eine Uhrzeit meldet (02.01.2027).
- [ ] Verlängerungen: Wird die Rechnung später von Hand erstellt, richtet sich der Zeitraum nach dem Zahlungsdatum (Fund vom 02.01.2027).
- [ ] Übrige Texte der Kasse übersetzen; bisher gibt es nur die Felder zur E-Rechnung auf Englisch.
- [ ] Nach XRechnung 4.0 und der nächsten Fassung von ZUGFeRD die Regelstände erneuern, dabei griechische USt-IdNr. erneut prüfen (A46-0-03).
- [x] 4.6.1: Rechte je Bereich, Kategorie, Sprache und Feld (V50-02), Schema v37, gebaut und gegengeprüft (02.01.2027, Gruppen `content-rights`, `content-rights-fields`, `-paths`, `-admin`, `-bypass`, `content-editors`, `schema-v37`).
- [x] 4.6.1: Zugriffsregeln für Inhalte und Blöcke, gemeinsame Prüfung der Mitgliedschaft (V50-03), gebaut und gegengeprüft (02.01.2027, Gruppen `content-access`, `content-access-output`, `-channels`, `-theme`, `-blocks`, `-admin`, `-exchange`, `-preview`, `-watch`, `-guard`, `-attacks`).
- [x] 4.6.1: Termine für Seiten und sofortige Aktualisierung zum Termin (B46-05, B46-06, 02.01.2027, Gruppe `publication-window`).
- [ ] 4.6.2: Zeitversetzte Freigabe, Pause, Testphase ohne Zahlungsmittel (V50-21, V50-22), Schema v38.
- [ ] 4.6.3: Gutscheine, Testphase mit Zahlungsmittel (V50-22), Schema v39. Die Testphase wartet auf die rechtliche Prüfung der Kasse.
- [x] 4.6.1: Läufe Z1 bis Z8 ([v4/4.6-AUDIT.md](v4/4.6-AUDIT.md#stufe-461), 02.01.2027).
- [ ] 4.6.1: Läufe Z9 und Z10, Auslieferung. Dazu gehören Kernversion und `update.json`, `min_cms_version` des Themes cms-default 1.3.6, die volle Testreihe und das JSON-Beispiel in `UPDATES.md`. Der Text für das Changelog steht in [v4/4.6-README.md](v4/4.6-README.md#changelog-entwurf-461).
- [ ] 4.6.1: Angabe für nicht frei zugängliche Inhalte in den strukturierten Daten mit der aktuellen Dokumentation der Suchmaschine vergleichen (Z4).
- [ ] 4.6.1: Abfragen in der Suche, auf Listen als Administrator und bei eigenen Feldern unter die Grenze bringen (A46-1-17); eine Abfrage mehr auf Adressen der Redaktion für Rollen ohne `content.editors` (A46-1-06).
- [ ] 4.6.1: `/admin/diagnose` ohne Fehler 500, wenn das Konto der Datenbank keine Tabellen anlegen darf (A46-1-25; ob ältere Versionen betroffen sind, ist nicht geprüft).
- [ ] 4.6.1: Nach einem Konflikt mit gesperrten Feldern im Hinweis erklären, welcher Stand gilt.
- [ ] 4.6.1: Speicherkontingent für Uploads von Rollen mit `content.editors`.
- [ ] 4.6.1: Eine Adresse, die ein fremder Inhalt im Papierkorb belegt, meldet dessen Vorhandensein ohne Titel. Entscheiden, ob das so bleibt.
- [ ] Meldungen in Beiträgen und Seiten, die noch „Sie“ sagen, auf „Du“ umstellen (auch in älteren Versionen).
- [ ] Block-Editor: Direkt nach Enter getippte Zeichen können verloren gehen (auch in älteren Versionen).
- [ ] 4.6.2 und 4.6.3: je Stufe Läufe Z1 bis Z10 und Abnahme ([v4/4.6-AUDIT.md](v4/4.6-AUDIT.md)).
- [ ] Der Bestellablauf berechnet für Österreich und die Schweiz denselben Steuersatz wie für Deutschland (Fund B46-03 vom 02.01.2027, nicht Teil von 4.6).
- [ ] 4.7: Formulare, Bereiche, Vorlagen.
- [ ] 4.8: Automation, Newsletter, Statistik.
- [ ] 4.9: Suche, Daten, Betrieb, Multisite.
- [ ] 5.0.0 bis 5.x: visueller Seiten-Baukasten ([v5/5.0-BAUKASTEN.md](v5/5.0-BAUKASTEN.md)); mit 5.0.0 entfallen Altspalten und abgekündigte Schnittstellen.
- [ ] 6.0.0 bis 6.5: Plattform mit begrenzten Rechten für Erweiterungen, KI-Agenten, persönlichen Inhalten, Medienarchiv und Portalen ([v6/6.0-FUNKTIONEN.md](v6/6.0-FUNKTIONEN.md)).
- [ ] Vor jeder Version: [Zwischenaudit](ZWISCHENAUDIT.md) Z1 bis Z10.

### Community nach P1

- [ ] P2: Umfragen, ähnliche Themen, E-Mail-Digests, Erwähnungen, Lesezeichen und Ignorieren/Online-Status.
- [ ] P2: Verwarnungsoberfläche sowie Zusammenführen/Teilen von Themen.
- [ ] P3: Erweiterungen aus dem Community-Plan, nach gesonderter Priorisierung.
- [x] Integration in ein externes Theme und Prüfung gegen das reale Theme (42X-01, 08.12.2026);
  den Theme-Patch spielt der Betreiber selbst im Theme-Repository ein.
- [x] Lasttest mit 10.000 Themen und 500.000 Beiträgen auf MariaDB (42X-02, Suite `community-load`).
- [x] MariaDB-Prüfung in der CI (42X-03).
- [ ] Manuelles Screenreader-Sampling mit NVDA und VoiceOver (42X-04, Protokollvorlage vorhanden).

## Statusregeln

- `✅ ausgeliefert` bedeutet im bezeichneten Release vorhanden; offene Folgearbeiten bleiben separat offen.
- `🟡 offen/verschoben` bedeutet geplant, aber nicht Bestandteil des letzten Release.
- `🔴 nicht begonnen` bedeutet: keine produktive Teilimplementierung vorhanden.
- Historische Dokumente behalten ihre damalige Zielversion, kennzeichnen diese aber ausdrücklich als Baseline.
- Feature-Matrizen beschreiben Anforderungen und Plugin-Parität; ihre letzte Spalte ist nur mit expliziter Kennzeichnung ein Core-Lieferstatus.

## Detailquellen

- [v4.1 Übersicht](v4/4.1-README.md) und [v4.1 Fortschritt](v4/4.1-PROGRESS.md)
- Community-Roadmap (archiviert: `git show 7070b4eaf^:DOC_PLAN/v4.2/ROADMAP.md`) und [Community-Übersicht](v4/4.2-README.md)
- [Roadmap Inhaltsplattform](ROADMAP-CONTENT-PLATFORM.md)
- [Release 4.3](v4/4.3-README.md)
- [Release 4.3.5: Link-Eigenschaften und Kennzeichnung „Anzeige“](v4/4.3.5-README.md)
- [Release 4.3.6: Audit über die Linie 4.3.x](v4/4.3.6-README.md) und [Katalog](v4/4.3.6-AUDIT.md)
- [Release 4.4](v4/4.4-README.md)
- [Admin-Menü-Profile](ADMIN-MENU-PROFILE.md)
