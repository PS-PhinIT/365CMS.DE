# 365CMS 4.4: Lieferplan

> **Stand:** 2026-12-29 | **Voraussetzung:** 4.3.0 mit CLI und Alerting

## W0 – Architekturfreigabe

- `DECISIONS.md` vollständig entscheiden.
- Schema-Pilot in temporärer Installation testen.
- Security- und CSP-Threat-Model abnehmen.
- `TESTS/run-all.php`-Discovery für neue Suiten vorbereiten.

**Gate:** keine Admin-Maske vor freigegebenem Definitions-, Locale-, Scope- und
Preview-Vertrag.

## W1 – Feld- und Typ-Grundlage

1. Felddefinitionen, Gruppen, Validierung und Versionierung.
2. `custom_fields_json` für Beiträge und Seiten.
3. Admin-Editor für Gruppe/Feld.
4. Revision, Suche und Exchange.

**Gate:** ein Page-/Post-Feld bleibt bei Speichern, Revision, Export, Import,
Suche, Trash und Restore erhalten.

**Stand 29.12.2026: umgesetzt**, Gate über HTTP an einer Wegwerf-Installation geprüft (Suiten `custom-fields`, `schema-v30`).
Festlegungen: Schlüssel und Typ sind nach dem Anlegen unveränderlich; Löschen einer Definition löscht keine Werte; Werte gelten
bis W3 für alle Sprachen. Offen: Pflichtfelder bei Mehrfachaktion und Freigabe, Wiederherstellen einer Seitenrevision (gibt es
im Core für Seiten nicht, nur den Vergleich).

## W2 – Content Types und Integrationsprovider

1. Definition eigener Typen.
2. generische Admin-Liste/Editor.
3. Routing, Theme-Fallback, Archiv/Einzelansicht.
4. ContentTypeProvider für Trash, Suche, Exchange und Sitemap.

**Gate:** ein Testtyp läuft durch denselben Lebenszyklus wie ein Core-Typ, ohne
Sonderfälle in `TrashService`, `ContentExchangeService` oder `SearchIndexService`.

**Stand 29.12.2026: umgesetzt**, Gate über HTTP an einer Wegwerf-Installation geprüft (Suite `content-entries`).
Festlegungen: Schlüssel eines Typs unveränderlich; zwei Rechte je Typ; Texte bis W3 in DE/EN-Spalten; ein geänderter
Adressanfang legt keine Weiterleitungen an. Nicht enthalten: Taxonomien, Kommentare, Ablaufdaten, Redaktionskalender, SEO-Felder
je Eintrag, Feeds, IndexNow ([CONTENT-TYPES.md](../../DOC/admin/pages-posts/CONTENT-TYPES.md#grenzen)).

## Ergänzungswellen vom 29.12.2026

Empfohlene Reihenfolge: E1, E2, E3, W3, E4, W4, W5, W6. Nach jeder Welle Abnahme.

| Welle | Inhalt | Gate |
|---|---|---|
| E1 | Fehler im Bestand (V44-06) | jeder Fehler hat einen Test, der vorher fehlschlägt; Tabellen verlieren keine Zelle |
| E2 | Backup-Zeitplan (V44-07), Performance mit kritischem CSS (V44-08) | ein geplanter Lauf erzeugt, prüft und räumt auf; Gate aus V44-08 |
| E3 | Feldtypen Stufe 1 und 2 (V44-09), Formulare (V44-10) | jeder Typ übersteht Speichern, Revision, Export, Import und Suche; jede Vorlage lässt sich absenden |
| E4 | Tabellenvorlagen, Editor-Namen, Video, Broken Link Checker (V44-12 bis V44-15) | HTML bestehender Tabellen unverändert; keine Verbindung zu Videoanbietern vor dem Klick; kein Fehlalarm auf Core-Seiten |

E1 enthält von V44-06 Punkt 4 nur die gleiche Bedingung für hreflang und Sitemap; Metadaten je Sprache kommen mit W3.

## W3 – Übersetzungsmodell

1. Locale-Registry und `TranslationRepository`.
2. Dual-read/dual-write für DE/EN.
3. Migration vorhandener Werte.
4. Routing, Suche, Sitemap, API und SEO.
5. AI- und Translation-Status-Adapter.
6. SEO je Sprache, Menüs, Taxonomien, DeepL und Google Translate (V44-11).

**Gate:** DE/EN-Ausgabe bleibt byte-/URL-kompatibel; mindestens FR und IT werden
Ende-zu-Ende geprüft.

## W4 – Live Preview

1. Preview-DTO und Größenlimits.
2. serverseitiger Rendering-Endpunkt.
3. iframe-/CSP-Vertrag.
4. Split-View, Debounce, Abort, Fokus/Reflow und Fehlerfall.
5. Parität mit Vollvorschau und gespeichertem Theme.

**Gate:** identische Core-Blöcke rendern in Voll- und Live-Preview gleich; keine
Persistenz- oder externe Nebenwirkung.

## W5 – Managed API

1. Client-/Secret-Registry und Admin.
2. Scope-Resolver und Client Credentials.
3. read-first Public-Endpoints.
4. OpenAPI-Generation.
5. optionale, begrenzte Schreibendpunkte mit Idempotency.

**Gate:** Scope-Matrix, Token-Revocation, Rate-Limits, Secret-Handling, Locale-
Fallback und öffentliche Inhalte werden ohne Browser-Session geprüft.

## W6 – Downloads, Knowledgebase und Abschluss

1. Custom Fields/Translations auf Downloads und KB erweitern.
2. Migration weiterer Bereiche nur nach Bedarfsliste.
3. Zeitzone der Website global anwenden (V44-05, aus Audit 4.3.6 CORE-09/F8-4):
   `date_default_timezone_set()` und `Database::syncSessionTimeZone()` im
   Bootstrap, Migration und Upgrade-Hinweis.
4. v4.4.0-Paket, Changelog, Doku, Performance- und Sicherheitsabnahme.

## Empfohlene Releasegrenze

**MVP 4.4.0:**

- Custom Fields auf Posts/Pages;
- eigene Inhaltstypen;
- N-Sprachen für Posts/Pages und Sitemap/API;
- Live Preview;
- read-only Managed API + OpenAPI;
- Integrationsschlüssel/Client Credentials;
- Ergänzungen V44-06 bis V44-15;
- Vorgriffe auf 5.0 aus der Tabelle unten.

**4.4.x/4.5 bei Bedarf:**

- Custom Fields/Translations auf jedem weiteren Domain-Typ;
- GraphQL;
- Schreibzugriff für dynamisch definierte Typen;
- relationale Feldtypen (Automationen: 4.8).

## Vorgriffe auf 5.0

Auftrag vom 29.12.2026. Vollständige Verteilung: [Weg bis 5.0](../v4.5/README.md).

| In | Punkt | Umfang | Gate |
|---|---|---|---|
| E2 | V50-64 | Seiten vorab laden, nur für anonyme Besucher; Bestellung, Konto, Admin und Abmelden ausgenommen | kein Vorabruf löst eine Aktion oder Zählung aus |
| E3 | Recht | Widerrufs- und Kündigungsfunktion ohne Anmeldung mit Eingangsbestätigung (V44-10) | Absenden ohne Konto erzeugt Vorgang und Bestätigung; Texte vor Veröffentlichung anwaltlich prüfen |
| W3 | V50-41 | Schalter je KI-Crawler, `llms.txt` | `robots.txt` enthält genau die gewählten Regeln, eigene Zeilen bleiben |
| W4 | V50-07 | Bearbeitungssperre und Konfliktwarnung für Beiträge und Seiten | zwei gleichzeitige Bearbeiter verlieren keinen Text |
| 4.4.1 | V50-16 bis V50-19 | Fokuspunkt, Upload in Teilstücken, Datei ersetzen, Alternativtext-Vorschläge | Verweise und Bildgrößen stimmen nach dem Ersetzen |
| 4.4.2 | V50-29, V50-39, V50-40, V50-44 | Consent Mode, interne Linkvorschläge, strukturierte Daten aus Feldern, Fachglossar und XLIFF | Gültigkeit der strukturierten Daten im Test geprüft |
| 4.4.3 | V50-54, V50-55, V50-56, V50-61 | Dateiprüfung, neue Geräte und geleakte Passwörter, Fehlerschutz, Stückliste | ein defektes Plugin sperrt den Admin nicht aus |

E2 und W3 bis W5 berücksichtigen außerdem die [Vorbereitungen für spätere Versionen](../v4.5/README.md#was-44-schon-vorbereitet).
