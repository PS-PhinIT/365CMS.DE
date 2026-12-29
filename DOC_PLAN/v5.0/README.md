# 365CMS 5.0: Funktionsliste

> **Stand:** 2026-12-29 | **Ziel:** 5.0.0 | **Status:** Vorbereitung, noch keine Zusage | **Voraussetzung:** 4.4 und 4.5

Abgleich mit anderen CMS (WordPress, Drupal, TYPO3, Joomla, Craft, Statamic, Kirby, Contao, Ghost, Umbraco, Strapi, Directus,
Payload, Sanity, Webflow, Wix, Squarespace) und mit verbreiteten Plugins für SEO, Formulare, Shop, Mitglieder, Kurse, Termine,
Sicherheit, Cache, Backup, Statistik, Newsletter, Einwilligung, Suche, Sprachen, Tabellen, Social und KI. Was 4.4 oder 4.5
schon enthält, steht hier nicht noch einmal.

**Beleglage:** Die Funktionen der anderen Produkte stammen überwiegend aus Suchzusammenfassungen der Herstellerseiten, einzelne aus
Fachwissen. „Fehlt“ heißt: keine Fundstelle im Code. Vor dem Start eines Bereichs ist beides im Detail zu prüfen.

**Aufwand:** S, M, L, XL (grob). **Einordnung:** *5.0* = Core 5.0.0, *5.x* = späterer Core, *Modul* = offizielles Paket im Marketplace.

## Leitidee

5.0 macht aus dem CMS eine Plattform: Inhalte lassen sich je Website, Bereich und Mitgliedschaft trennen, Abläufe ohne Code
verbinden und größere Funktionen als offizielle Module nachrüsten. Es bleibt bei normalem Hosting mit PHP und MySQL oder MariaDB, ohne
Node.js, Composer auf dem Server oder Dauerprozesse.

## 1. Fundament (zuerst, weil spätere Änderungen teuer sind)

| ID | Funktion | Bestand | Vorbild | Aufwand | Einordnung |
|---|---|---|---|---|---|
| V50-01 | Echte Multisite: Domain, Inhalte, Medien, Menüs, Theme und Rechte je Website, gemeinsame Benutzer | MultiSites trennt nur die Darstellung | Craft, TYPO3, WordPress | XL | 5.0, Entscheidung D50-01 |
| V50-02 | Rechte je Bereich, Kategorie, Inhaltstyp und Feld | alle oder eigene Inhalte | Contao, Directus | L | 5.0 |
| V50-03 | Zugriffsregeln für Inhalte: Rolle, Gruppe, Paket; Teaser; Sichtbarkeit je Block. Gelten auch in Suche, Feed, API und Sitemap | nur bei Downloads | MemberPress, Ghost | L | 5.0 |
| V50-04 | Arbeitsfassung neben der veröffentlichten Fassung | nur Revisionen | Directus, TYPO3 | L | 5.0 |
| V50-05 | Register der Aktionen (Name, Eingaben, Recht), genutzt von Befehlspalette, Automationen, API und KI | – | WordPress Abilities API | L | 5.0 |
| V50-06 | Seiten-Cache auf dem Server mit Vorladen und gezielter Leerung; Nonces, Formular-Token und Einwilligung ausgenommen | nur HTTP-Header und Datencache | WP Rocket, Statamic, Drupal | L | 5.0 |

## 2. Redaktion und Zusammenarbeit

| ID | Funktion | Bestand | Vorbild | Aufwand | Einordnung |
|---|---|---|---|---|---|
| V50-07 | Bearbeitungssperre und Konfliktwarnung | nur bei eigenen Typen | Payload, WordPress | M | 5.0 |
| V50-08 | Notizen am Block, Erwähnungen, Aufgaben | Kommentar im Freigabeverlauf | WordPress, Sanity | L | 5.0 |
| V50-09 | Release-Pakete: mehrere Inhalte gemeinsam prüfen, planen, veröffentlichen | Planung je Inhalt | Sanity, Strapi | L | 5.0 |
| V50-10 | Mehrstufige Freigabe (z. B. Fach, Recht) | eine Stufe | TYPO3, Joomla | M | 5.0 |
| V50-11 | Befehlspalette (Strg+K) | – | WordPress | S | 5.0 |
| V50-12 | Gespeicherte Listenansichten, Spaltenwahl | feste Filter | Ghost, Payload | M | 5.0 |
| V50-13 | Barrierefreiheits-Prüfer im Editor und Bericht über die Website | Alt-Text-Hinweise | Editoria11y, Wix | M | 5.0 |
| V50-14 | Als Benutzer ansehen, nur lesend, mit Protokoll | – | TYPO3 | M | 5.0 |
| V50-15 | Gleichzeitiges Schreiben | – | Directus | XL | nicht geplant: braucht Dauerverbindungen |

## 3. Medien

| ID | Funktion | Bestand | Vorbild | Aufwand | Einordnung |
|---|---|---|---|---|---|
| V50-16 | Fokuspunkt und Zuschnitt in der Mediathek | Zuschnitt nur im Block | Craft | M | 5.0 |
| V50-17 | Upload in Teilstücken über PHP-Grenzen hinaus | – | Kirby | M | 5.0 |
| V50-18 | Datei ersetzen, Verweise bleiben | Umschreiben vorhanden | Sanity | S | 5.0 |
| V50-19 | Alternativtexte per KI als Vorschlag | KI-Dienste vorhanden | ShortPixel, Drupal | S | 5.0 |
| V50-20 | Medien auf S3 oder CDN | S3 nur für Backups | Craft, Strapi | L | 5.x |

## 4. Mitglieder, Verkauf, Recht

| ID | Funktion | Bestand | Vorbild | Aufwand | Einordnung |
|---|---|---|---|---|---|
| V50-21 | Zeitversetzte Freigabe und Ablauf von Inhalten je Mitglied | – | MemberPress | M | 5.0, nach V50-03 |
| V50-22 | Gutscheine und Testphasen | – | MemberPress | M | 5.0 |
| V50-23 | E-Rechnung (XRechnung, ZUGFeRD) | PDF-Rechnung | – | L | 5.0; Fristen ab 2027/2028 prüfen |
| V50-24 | Firmenkonten mit Unterkonten, Geschenk-Abos | Gruppenpakete | MemberPress, Ghost | L | 5.x |
| V50-25 | Digitale Produkte mit Lizenzschlüssel | Downloads, Bestellungen | EDD | L | Modul |
| V50-26 | Shop mit Varianten, Lager, Versand, Steuern | – | WooCommerce, Shopware | XL | Modul |
| V50-27 | Kurse, Quiz, Fortschritt, Zertifikate | – | LearnDash, Tutor LMS | XL | Modul |
| V50-28 | Einwilligungsnachweis mit Bannerfassung | nur Newsletter | Real Cookie Banner | M | 5.0 |
| V50-29 | Google Consent Mode v2 | – | Borlabs | S | 5.0 |

**Nicht bis 5.0 warten:** Widerrufsbutton mit Eingangsbestätigung (seit 19.06.2026 für Online-Verträge mit Verbrauchern
vorgeschrieben) und Kündigungsbutton ohne Anmeldung (§ 312k BGB). Heute verlinkt `orders.php` nur eine Seite, die Kündigung
liegt im Mitgliederbereich. Betrifft Betreiber, die Pakete an Verbraucher verkaufen; die Rechtsfrage gehört anwaltlich geprüft.
Vorschlag: mit V44-10 in 4.4 (D50-02).

## 5. Automation, Newsletter, Statistik

| ID | Funktion | Bestand | Vorbild | Aufwand | Einordnung |
|---|---|---|---|---|---|
| V50-30 | Regeln: Auslöser, Bedingung, Aktion, Wartezeit; feste Aktionsliste, kein Code | Hooks, Webhooks | Uncanny Automator, Directus Flows | L | 5.0 |
| V50-31 | Eingehende Webhooks, mehr ausgehende Ereignisse | 9 Ereignisse | Strapi | M | 5.0 |
| V50-32 | Neue Beiträge als Newsletter, Willkommensserien, dynamische Segmente | feste Segmente | MailPoet, FluentCRM | M | 5.0 |
| V50-33 | Rückläufer automatisch verarbeiten | nur Import | FluentCRM | M | 5.0 |
| V50-34 | Eigene Statistik ohne Cookies: Herkunft, Kampagnen, Ziele, Bericht per Mail | Aufrufe mit Einwilligung | Burst, Koko | L | 5.0 |
| V50-35 | Speichern und fortsetzen, Berechnung und Zahlung in Formularen | Zahlungsanbieter vorhanden | Gravity Forms | L | 5.0 |
| V50-36 | Umfragen mit Auswertung | nur Forum | Gravity Forms | M | 5.0 |
| V50-37 | A/B-Tests, Exit-Intent | – | Webflow, OptinMonster | L | 5.x |
| V50-38 | Kontaktakte und CRM | – | FluentCRM, HubSpot | XL | Modul |

## 6. SEO, Suche, Sprachen, Daten

| ID | Funktion | Bestand | Vorbild | Aufwand | Einordnung |
|---|---|---|---|---|---|
| V50-39 | Vorschläge für interne Links, verwaiste Inhalte | Liste ohne interne Links | AIOSEO, Yoast | M | 5.0 |
| V50-40 | Strukturierte Daten für Standorte, Termine, Stellen, Produkte aus Feldern | sechs Typen | Rank Math | M | 5.0 |
| V50-41 | Schalter je KI-Crawler, `llms.txt` | robots.txt frei | Yoast | S | 5.0 |
| V50-42 | Filtersuche nach Typ, Kategorie, Datum und Feld | – | FacetWP | L | 5.0 |
| V50-43 | Livesuche, Synonyme, Gewichtung | Index, Nulltreffer-Bericht | SearchWP | M | 5.0 |
| V50-44 | Fachglossar und XLIFF für Übersetzungen | – | WPML | M | 5.0 |
| V50-45 | Tabellen: XLSX- und regelmäßiger URL-Import, Diagramme | CSV in 4.4 | TablePress, wpDataTables | M | 5.0 |
| V50-46 | Search-Console-Daten, PDF-Inhalte in der Suche, Übersetzungsspeicher | – | Rank Math, SearchWP | L | 5.x |

## 7. Bereiche und Verbreitung

| ID | Funktion | Bestand | Vorbild | Aufwand | Einordnung |
|---|---|---|---|---|---|
| V50-47 | Veranstaltungen mit Anmeldung und iCal | Plugin vorhanden, Abgleich offen | The Events Calendar | L | 5.0 (iCal im Core), Rest Modul |
| V50-48 | Karriereseite mit Bewerbung | Formular und Typen aus 4.4 | WP Job Manager | M | 5.0 als Vorlage |
| V50-49 | Karte mit mehreren Standorten (OpenStreetMap, erst nach Einwilligung) | Google Maps mit Zwei-Klick | WP Go Maps | M | 5.0 |
| V50-50 | Teilen-Leiste ohne Tracking, Kurzlinks, QR-Codes, Artikel als PDF | Bausteine vorhanden | Shariff, TYPO3 | S | 5.0 |
| V50-51 | Automatisch auf Mastodon und Bluesky veröffentlichen | – | Blog2Social | M | 5.0; LinkedIn als Modul |
| V50-52 | ActivityPub | – | Ghost, WordPress | L | 5.x |
| V50-53 | Buchung, Verzeichnisse, Helpdesk | Plugins vorhanden | Amelia, GeoDirectory, Fluent Support | XL | Modul |

## 8. Sicherheit, Betrieb, Entwicklung, KI

| ID | Funktion | Bestand | Vorbild | Aufwand | Einordnung |
|---|---|---|---|---|---|
| V50-54 | Dateiprüfung gegen Prüfsummen des Release | – | Wordfence | M | 5.0 |
| V50-55 | Bekannte Geräte, Mail bei neuer Anmeldung, Sperre geleakter Passwörter (abschaltbar) | – | Solid Security, Wordfence | M | 5.0 |
| V50-56 | Fehlerschutz: defektes Plugin pausieren, Notzugang per Mail | nur für Updates | WordPress | M | 5.0 |
| V50-57 | Automatische Core-Updates | manuell | Joomla | L | 5.0, erst mit signierten Paketen (D50-03) |
| V50-58 | Umzugsassistent; Backup auf SFTP und WebDAV | Backup, S3 | UpdraftPlus, Duplicator | L | 5.0 |
| V50-59 | Testumgebung mit ausgewähltem Zurückspielen, inkrementelle Backups | – | WP Staging | XL | 5.x |
| V50-60 | Einstellungen als Dateien mit Vergleich, Rezepte im Installer („Firmenseite“, „Blog“, „Portal“) | Austausch von Typen und Feldern | Drupal | L | 5.0 |
| V50-61 | Stückliste der Bibliotheken (SBOM), Meldeweg nach Cyber Resilience Act | Inventar vorhanden | – | S | 5.0; Einstufung rechtlich klären |
| V50-62 | MCP-Server für KI-Assistenten, ab Werk aus, zuerst nur lesend | – | Strapi, Directus | L | 5.0, nach V44-04 und V50-05 |
| V50-63 | GraphQL, Redis, CDN-Adresse, Advisory-Feed für Plugins | – | Craft, LiteSpeed | L | 5.x oder Modul |
| V50-64 | Seiten vorab laden (Speculation Rules) | – | WordPress | S | 5.0 |

Nicht geplant: Live-Chat, Heatmaps, eigene Malware-Signaturen, Banner nach IAB TCF und Websites aus einem Prompt. Gründe: Dauerprozesse,
Datenschutz, nicht leistbare Dauerpflege oder schwache Ergebnisse. Matomo deckt Heatmaps über die vorhandene Anbindung ab.

## Reihenfolge

| Stufe | Inhalt |
|---|---|
| 5.0 A | Fundament V50-01 bis V50-06 |
| 5.0 B | Mitglieder und Automation: V50-21, V50-22, V50-28 bis V50-33 |
| 5.0 C | Redaktion und Medien: V50-07 bis V50-19 |
| 5.0 D | Suche, SEO, Sprachen, Statistik, Betrieb: übrige Punkte mit *5.0* |
| Danach | Module Shop, Kurse, Helpdesk, CRM, Buchung |

Das ist mehr, als ein einzelnes Release tragen sollte. Sinnvoll sind Vorabfassungen je Stufe; 5.0.0 erscheint nach A und B, C und D
können als 5.1 und 5.2 folgen (D50-04).

## Entscheidungen

| ID | Frage | Empfehlung |
|---|---|---|
| D50-01 | Soll Multisite Daten trennen? | ja, mit `site_id` und gemeinsamen Benutzern; sonst als Nichtziel festschreiben |
| D50-02 | Widerrufs- und Kündigungsfunktion | mit V44-10 in 4.4 vorziehen |
| D50-03 | Pakete signieren | ja, der Betreiber braucht dafür einen Ed25519-Schlüssel; Voraussetzung für automatische Updates |
| D50-04 | Umfang von 5.0.0 | Stufen A und B, dann 5.1 und 5.2 |
| D50-05 | Shop und Kurse | offizielle Module, nicht im Core |
