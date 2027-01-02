# 365CMS: Admin: Suchindex

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable

## English (summary)

*Search index* (`/admin/search-index`, capability `manage_search_index`; sidebar group *Werkzeuge* in the Classic profile, tile on *Konfiguration* in Structured) shows the index status per
content language, rebuilds the index in batches (the frontend keeps searching the old index until the rebuild is
finished) and evaluates anonymous search terms (top terms, terms without results). Hub sites are not indexed.

## Deutsch

### Reiter

| Reiter | Inhalt |
|---|---|
| Status | Je Sprache und Inhaltstyp: Dokumente im Index, letzter Aufbau, Hinweis „Neuaufbau empfohlen“. *Neu aufbauen* startet den Neuaufbau mit Fortschritt und Abbrechen |
| Suchbegriffe | Häufigste Begriffe und Begriffe ohne Treffer je Zeitraum und Sprache |
| Einstellungen | Protokollierung der Suchbegriffe an/aus, Aufbewahrung der Tageswerte (7–3650 Tage, Standard 365) |

### Neuaufbau

- Läuft als `BatchJobService`-Auftrag (`search_index_rebuild`) über `/admin/search-index-api`, je Schritt höchstens
  50 Dokumente, in eine Aufbau-Datei. Erst nach dem letzten Stapel ersetzt sie den aktiven Index.
- Änderungen während des Neuaufbaus gehen nicht verloren; Sammelaktionen und erreichte Veröffentlichungszeitpunkte
  gleicht ein stündlicher Abgleich nach.
- Indexiert wird, was die Such-Provider liefern: veröffentlichte Seiten und Beiträge je Sprache, nicht im Papierkorb
  ([CONTENT-TYPE-PROVIDERS.md](../../core/CONTENT-TYPE-PROVIDERS.md)).
- **Konsole (seit 4.3.0):** `php CMS/cli.php search:reindex [--max-seconds=<s>]` startet denselben Auftrag oder setzt
  einen laufenden fort, auch einen aus dem Admin. Mit `--max-seconds` endet der Lauf nach dem Budget sauber (Warnung
  `budget_exhausted`, Exit-Code 0), der nächste Aufruf macht weiter. Er setzt denselben Auftrag mit seinen
  Aufbau-Dateien fort; nur ein neuer Auftrag verwirft Reste abgebrochener Läufe. Einzelheiten in
  [../../core/CLI.md](../../core/CLI.md#suche-sitemap-und-webhooks).

### Seitensuche und Index

Seit 4.3.6 grenzt der Index die Seitensuche `/search` für Seiten und Beiträge ein: Die Datenbank liest nur die Zeilen,
deren Wörter im Index jeden Suchbegriff enthalten, dazu Inhalte, die in den letzten zwei Stunden veröffentlicht wurden
(geplante Beiträge kommen erst mit dem stündlichen Abgleich in den Index). Welche Treffer erscheinen und in welcher
Reihenfolge, bestimmt weiter der sichtbare Text; solange der Index aktuell ist, ändert er die Ergebnisse nicht, nur den
Aufwand. Dafür vergleicht die Vorauswahl gefaltet (klein, ohne Akzente, `ß` als `ss`) und nimmt Titel, ganzen Auszug und Inhalt
auf. Speichern im Admin aktualisiert den Index sofort; Änderungen ohne Hook (z. B. direkt in der Datenbank) findet die
Suche erst nach dem stündlichen Abgleich oder einem Neuaufbau.

Seit 4.4.6 zeigt die Seitensuche Kategorien und Schlagwörter nur, wenn ihr Archiv in der Sprache mindestens einen öffentlichen
Beitrag hat (bei Kategorien auch in Unterkategorien), und Seiten nur in Sprachen, in denen es sie gibt.

- Ohne Index (noch nie aufgebaut, Datei fehlt) oder wenn ein Begriff mehr als 5.000 Dokumente trifft, durchsucht die Suche
  die Tabellen wie bisher. Dann gilt ein Zeitlimit je Abfrage (Standard 1.500 ms, Filter
  `cms_search_scan_time_limit_ms`; MySQL `MAX_EXECUTION_TIME`, MariaDB `max_statement_time`) und höchstens zwei solche
  Durchläufe gleichzeitig (Filter `cms_search_scan_concurrency`, Sperrdateien `cache/search-scan-<n>.lock`; eine weitere
  Anfrage wartet bis zu 2 s). Läuft das Limit ab oder wird kein Platz frei, fehlen die Treffer dieser Quelle; das
  Protokoll nennt dann `search:reindex`.
- Groß-/Kleinschreibung, Akzente (`cafe` = `Café`, `senor` = `Señor`), Umlaute und ihre Umschreibung in beide Richtungen
  (`Müller` = `Mueller`) und `ß`/`ss` (`Straßenbau` = `STRASSENBAU`) gelten als gleich, mit und ohne Index.
- Nach einem Upgrade auf 4.3.6 einmal *Neu aufbauen* bzw. `php CMS/cli.php search:reindex` ausführen. Indizes aus älteren
  Versionen enthalten lange Auszüge nur gekürzt; der Reiter *Status* zeigt sie als „Neuaufbau nötig“, und die Seitensuche
  liest bis zum Neuaufbau die Tabellen wie ohne Index (Info `cms_format` in der Indexdatei, aktuell `3`).
- Seit 4.6.1 stehen Titel, Auszug und freie Felder getrennt vom Text im Index (`cms_format` `3`). Gesperrter Text zählt nur für
  Personen mit Zugriff. Ein Index mit `2` bleibt in Gebrauch; „Neuaufbau nötig“ erscheint erst, wenn es Zugriffsregeln gibt.

### Suchbegriff-Statistik

Gespeichert werden nur normalisierter Begriff, Sprache, Trefferzahl und Zeitpunkt, keine IP, keine Benutzer-ID,
keine Session, kein User-Agent. Begriffe, die wie E-Mail-Adressen oder lange Ziffernfolgen aussehen, sowie Anfragen von
Bots und Prefetches werden nicht gespeichert. Die Rohdaten (`search_queries`) werden täglich je Tag, Sprache und
Begriff in `search_term_daily` verdichtet und gelöscht; die Aufbewahrung der Tageswerte steht auch unter
*Einstellungen → Löschfristen* (Regel `search_terms`).

### Dateien

`CMS/admin/search-index.php`, `CMS/admin/search-index-api.php`, `CMS/admin/views/system/search-index*.php`,
`CMS/core/Services/Search/SearchIndexService.php`, `CMS/core/Services/Search/SearchTermStatsService.php`
