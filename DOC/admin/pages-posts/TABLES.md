# 365CMS Projektdokumentation | Admin: Tabellen (Site Tables)

> **Stand:** 2026-12-29 | **Version:** 4.3.10 | **Status:** Stable
> **Route:** `/admin/site-tables` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_tables`

## English (summary)

Reusable data tables are managed at `/admin/site-tables` (`CMS/admin/site-tables.php` → `CMS/admin/modules/tables/TablesModule.php` → `CMS/admin/views/tables/list.php`, `edit.php`, `settings.php`). Tables are stored in `cms_site_tables` (`columns_json`, `rows_json`, `settings_json`) and embedded with `[site-table id="…"]` or `[table id="…"]`. Optional exports are served at `GET /site-table/export/:id/:format`.

- Views: `list`, `edit`, `settings`. Actions: `save`, `delete`, `duplicate`, `save_settings`.
- Limits: 25 columns, 250 rows, 5000 characters per cell, payload max. 100 KB (columns) / 500 KB (rows).

## Deutsch

### Überblick

| Bestandteil | Datei |
|---|---|
| Einstieg | `CMS/admin/site-tables.php` |
| Modul | `CMS/admin/modules/tables/TablesModule.php` |
| Views | `CMS/admin/views/tables/list.php`, `edit.php`, `settings.php` |
| Rendering | `CMS/core/Services/SiteTableService.php`, `SiteTable/SiteTableTableRenderer.php`, `SiteTableDisplaySettings.php`, `SiteTableContentSource.php` |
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

### Optionen je Tabelle

| Schlüssel | Standard | Bedeutung |
|---|---|---|
| `style_theme` | `default` | `default`, `stripe`, `hover`, `cell-border` |
| `responsive`, `caption`, `aria_label` | – | Barrierefreiheit und mobile Darstellung |
| `enable_search`, `enable_sorting`, `enable_pagination`, `page_size` | an, an, an, 10 | Interaktive Funktionen (Grid.js-basierte Darstellung im Theme) |
| `highlight_rows` | aus | Zeilen hervorheben |
| `allow_export_csv` / `allow_export_json` | aus / aus | Download-Buttons; Export über `/site-table/export/<id>/<csv\|json>` (siehe „Export“; einen Excel-Export gibt es nicht; die frühere, stets ausgeschaltete Option `allow_export_excel` ist seit 4.2.13 entfernt). Seit 4.3.6 ist auch der CSV-Export für neue Tabellen und für Tabellen ohne gespeicherten Schalter aus, ebenso für Tabellen, die der WordPress-Importer (`cms-importer`) aus TablePress übernimmt |
| `custom_css` | leer | Zusätzliche Styles für diese Tabelle |
| `content_source_enabled`, `content_source_mode` (`items`), `content_source_item_keys`, `content_source_category_id` | aus | Tabelle aus CMS-Inhalten (z. B. Beiträge einer Kategorie) füllen |

### Export

`GET /site-table/export/<id>/csv` bzw. `/json` liefert die Tabelle als Datei (CSV mit Semikolon und BOM, Zellen gegen
Formel-Injection entschärft; JSON mit `columns` und `rows`). Voraussetzungen:

- Der Schalter `allow_export_csv` bzw. `allow_export_json` der Tabelle ist an.
- Die Tabelle ist öffentlich eingebunden: als Shortcode in einem veröffentlichten Beitrag oder einer veröffentlichten Seite
  (Status `published`, Veröffentlichungsdatum erreicht, nicht im Papierkorb; deutsche oder englische Fassung), in einem aktiven
  Wissensdatenbank-Eintrag, in einer Hub-Site oder in einer anderen Tabelle, die selbst öffentlich eingebunden ist. Tabellen,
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
