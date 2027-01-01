# 365CMS Projektdokumentation | Admin: Tabellen (Site Tables)

> **Stand:** 2027-01-01 | **Version:** 4.5.3 | **Status:** Stable
> **Route:** `/admin/site-tables` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_tables`

## English (summary)

Reusable data tables are managed at `/admin/site-tables` (`CMS/admin/site-tables.php` → `CMS/admin/modules/tables/TablesModule.php` → `CMS/admin/views/tables/list.php`, `edit.php`, `settings.php`). Tables are stored in `cms_site_tables` (`columns_json`, `rows_json`, `settings_json`) and embedded with `[site-table id="…"]` or `[table id="…"]`. Optional exports are served at `GET /site-table/export/:id/:format`.

- Views: `list`, `edit`, `settings`. Actions: `save`, `delete`, `duplicate`, `import_csv`, `save_settings`.
- Since 4.4.0: eight layout templates with column types (`SiteTable\SiteTableLayouts`); tables without a template keep their markup.
- Limits: 25 columns, 250 rows, 5000 characters per cell, payload max. 100 KB (columns) / 500 KB (rows).

## Deutsch

### Überblick

| Bestandteil | Datei |
|---|---|
| Einstieg | `CMS/admin/site-tables.php` |
| Modul | `CMS/admin/modules/tables/TablesModule.php` |
| Views | `CMS/admin/views/tables/list.php`, `edit.php`, `settings.php` |
| Rendering | `CMS/core/Services/SiteTableService.php`, `SiteTable/SiteTableTableRenderer.php`, `SiteTableLayouts.php` (Vorlagen und Spaltentypen), `SiteTableDisplaySettings.php`, `SiteTableContentSource.php` |
| Export-Route | `ThemeRouter::streamSiteTableExport()` → `GET /site-table/export/:id/:format` (Sichtbarkeit: `SiteTable/SiteTableExportGuard.php`) |

### Ansichten und Aktionen

| URL / `action` | Wirkung |
|---|---|
| `/admin/site-tables` | Liste mit Suche; seit 4.3.6 seitenweise (50 je Seite, `?per_page=100` oder `200`, `?page=<n>`, Suche `?q=` bleibt beim Blättern erhalten), sortiert nach Änderungsdatum und ID. Bis 4.3.5 höchstens die 200 zuletzt geänderten Tabellen |
| `/admin/site-tables?action=edit[&id=…]` | Tabelle anlegen/bearbeiten (visueller Spalten-/Zeilen-Editor; Zeilen per Ziehen oder per Tastatur mit dem Griff ⇅ und Pfeil hoch/runter sortierbar) |
| `/admin/site-tables?action=settings` | Globale Darstellungseinstellungen |
| `save` | Tabelle speichern (Slug wird eindeutig aus dem Namen erzeugt) |
| `duplicate` | Kopie anlegen |
| `delete` | Tabelle löschen |
| `import_csv` | CSV-Datei in den Editor laden (seit 4.4.0); gespeichert wird erst mit `save` |
| `save_settings` | Darstellungseinstellungen speichern |

### Grenzen

| Wert | Grenze |
|---|---|
| Name | 150 Zeichen |
| Beschreibung | 1000 Zeichen |
| Spalten | 25 (Spaltenbezeichnung max. 80 Zeichen) |
| Zeilen | 250 |
| Zelle | 5000 Zeichen, eingeschränktes HTML (Links, Hervorhebungen) |
| JSON-Payload | 100 000 Byte Spalten, 500 000 Byte Zeilen |

**Spalten ohne Überschrift (seit 4.5.1):** Leere Spaltennamen speichert der Editor als Platzhalter „Spalte 1“, „Spalte 2“ und so weiter. Die Website, die Kartenansicht auf schmalen Bildschirmen und der öffentliche CSV-Export zeigen diese Platzhalter nicht. Hat keine Spalte eine eigene Überschrift, entfällt die Kopfzeile. Bei eingeschalteter Sortierung bleiben dort nur die Pfeile. Im JSON-Export stehen die Namen weiter, weil sie dort die Werte benennen.

Eine zu lange Zelle lehnt das Speichern mit Zeile und Spalte ab; gekürzt wird nichts. Zur Prüfung auf fremde Änderungen siehe [POSTS.md](POSTS.md#gleichzeitiges-bearbeiten).

### Optionen je Tabelle

| Schlüssel | Standard | Bedeutung |
|---|---|---|
| `style_theme` | `default` | `default`, `stripe`, `hover`, `cell-border` |
| `responsive`, `caption`, `aria_label` | – | Barrierefreiheit und mobile Darstellung |
| `enable_search`, `enable_sorting`, `enable_pagination`, `page_size` | an, an, an, 10 | Interaktive Funktionen (Grid.js-basierte Darstellung im Theme) |
| `highlight_rows` | aus | Zeilen hervorheben |
| `allow_export_csv` / `allow_export_json` | aus / aus | Download-Buttons; Export über `/site-table/export/<id>/<csv\|json>` (siehe „Export“; einen Excel-Export gibt es nicht; die frühere, stets ausgeschaltete Option `allow_export_excel` ist seit 4.2.13 entfernt). Seit 4.3.6 ist auch der CSV-Export für neue Tabellen und für Tabellen ohne gespeicherten Schalter aus, ebenso für Tabellen, die der WordPress-Importer (`cms-importer`) aus TablePress übernimmt |
| `layout_template` | leer | Vorlage, siehe unten; leer = bisheriges Layout (seit 4.4.0) |
| `source_note` | leer | Quellenzeile unter der Tabelle, nur mit Vorlage |
| `custom_css` | leer | Zusätzliche Styles für diese Tabelle |
| `content_source_enabled`, `content_source_mode` (`items`), `content_source_item_keys`, `content_source_category_id` | aus | Tabelle aus CMS-Inhalten (z. B. Beiträge einer Kategorie) füllen |

### Vorlagen und Spaltentypen (seit 4.4.0)

Ohne Vorlage bleibt die Ausgabe byteweise wie bisher. Mit Vorlage lädt die Seite zusätzlich `assets/css/site-tables.css`, und die
Stile `stripe`, `hover` und `cell-border` wirken auf jeder Seite, nicht nur in Hub-Sites.

| `layout_template` | Vorlage | Besonderheit |
|---|---|---|
| `products` | Produkte und Modelle | am Handy eine Karte je Zeile |
| `services` | Leistungen und Preise | Preis rechts |
| `directory` | Verzeichnisse und Einträge | Karten am Handy, seitenweise |
| `schedule` | Zeit- und Stundenpläne | erste Spalte steht fest, keine Sortierung |
| `members` | Teilnehmer und Mitglieder | kompakt |
| `inventory` | Inventar und Sammlungen | dicht, seitenweise |
| `comparison` | Vergleiche | erste Spalte steht fest, Ja/Nein als Zeichen mit Text |
| `statistics` | Forschung und Statistik | Zahlen rechts, Quellenzeile |

Startspalten und passende Schalter legt der Editor nur in einer leeren Tabelle an.

| Spaltentyp | Eingabe | Ausgabe und Sortierung |
|---|---|---|
| `number`, `price` | `1.234,50 €`, `1,234.50` | rechtsbündig, sortiert nach dem Zahlenwert |
| `date` | `31.12.2026`, `2026-12-31`, `12.2026`, `2026`, mit Uhrzeit | sortiert nach dem Datum |
| `image` | `/uploads/bild.jpg \| Beschreibung` | eigenes Bild; fremde Adressen werden zum Link, damit beim Öffnen keine Daten abfließen |
| `link` | `https://… \| Linktext`, E-Mail-Adresse, `tel:` | Link |
| `bool` | `ja`, `nein`, `x`, `1`, `0` | ✓ Ja / ✗ Nein, auf Englisch Yes / No |

Leere und nicht lesbare Werte stehen beim Sortieren am Ende. „Zeilen pro Seite“ gilt mit Vorlage ab 5; ohne Vorlage bleibt es bei
mindestens 20.

### CSV-Import (seit 4.4.0)

Im Editor eine Datei wählen und *In den Editor laden*. Die erste Zeile enthält die Spaltennamen. „Ersetzen“ übernimmt nur die Datei,
„Behalten und neue anhängen“ ordnet Spalten nach dem Namen zu und ergänzt neue. Semikolon, Komma und Tab sowie UTF-8, UTF-16 und
Windows-1252 werden erkannt, höchstens 512 KB. Es gelten die Grenzen oben.

### Export

`GET /site-table/export/<id>/csv` bzw. `/json` liefert die Tabelle als Datei (CSV mit Semikolon und BOM, Zellen gegen
Formel-Injection entschärft; JSON mit `columns` und `rows`). Voraussetzungen:

- Der Schalter `allow_export_csv` bzw. `allow_export_json` der Tabelle ist an.
- Die Tabelle ist öffentlich eingebunden: als Shortcode in einem veröffentlichten Beitrag oder einer veröffentlichten Seite
  (Status `published`, Veröffentlichungsdatum erreicht, nicht im Papierkorb), in einem Eintrag eines aktiven eigenen
  Inhaltstyps, in einem aktiven Wissensdatenbank-Eintrag, in einer veröffentlichten Fassung dieser Inhalte in einer
  eingeschalteten Sprache, in einem aktiven wiederverwendbaren Block, der selbst öffentlich eingebunden ist (seit 4.4.6), in einer Hub-Site oder in einer anderen Tabelle, die selbst öffentlich eingebunden ist. Tabellen,
  die nur in Entwürfen, geplanten oder gelöschten Inhalten stehen oder gar nicht eingebunden sind, liefern anonym und für
  Mitglieder `404`.
- Administratoren mit `manage_settings` (wie die Verwaltung der Seitentabellen) laden jede Tabelle herunter; diese Antwort
  trägt `Cache-Control: private, no-store`.

Format und Export-Schalter prüft `SiteTableService::streamExportById()` zuerst
(`SiteTableTableRenderer::isExportEnabled()`, ohne Datenbankzugriff). Erst wenn der Export eingeschaltet ist, sucht die
Einbindungsprüfung (`SiteTableExportGuard`) per `LIKE` in Beiträgen, Seiten, Wissensdatenbank und Tabellen. Anfragen auf
Tabellen mit abgeschaltetem Export oder mit unbekanntem Format enden ohne diese Suche mit `404`.

Bis 4.3.5 brach jeder Export mit HTTP 500 ab (die Slug-Funktion war als nicht aufrufbares Array-Callable übergeben).

### Einbindung

```text
[site-table id="7"]
[table id="7"]
```

Beide Schreibweisen sind gleichwertig. Verschachtelte Tabellen werden durch einen Render-Stack gegen Endlosschleifen geschützt. Hub-Sites (siehe [HUBSITES.md](HUBSITES.md)) nutzen dieselbe Tabelle, werden aber über `[hub-site id="…"]` eingebunden.

### Verwandte Dokumente

[HUBSITES.md](HUBSITES.md) · [PAGES.md](PAGES.md)
