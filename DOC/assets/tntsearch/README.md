# TNTSearch

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Stable
> **English summary:** TNTSearch provides the full-text search of 365CMS. Details in German below.

## Kurzbeschreibung

`TNTSearch` stellt die Volltextsuche von 365CMS bereit.

## Quellordner

- `CMS/assets/tntsearchhelper/`
- `CMS/assets/tntsearchsrc/`

## Verwendung in 365CMS

- direkte Nutzung in `CMS/core/Services/SearchService.php` (`search()`, `searchAll()`, Plugin-Indizes über `search_register_indices`)
- Die Seitensuche `/search` nutzt seit 3.4.06 `CMS/core/Services/SiteSearchService.php` (alle Suchbegriffe müssen im sichtbaren Text vorkommen, Sortierung nach Relevanz oder Datum). Treffer und Reihenfolge bestimmt weiterhin sie, nicht der TNTSearch-Index: Dieser enthält das Editor.js-JSON und verknüpft Suchbegriffe mit ODER.
- Seit 4.3.6 nutzt die Seitensuche den Index für Seiten und Beiträge als Vorauswahl (`SearchService::documentCandidateIds()`): Die Wortliste liefert die Dokumente, deren Wörter jeden Suchbegriff enthalten (auch gestemmt, mit Umlaut- und ß/ss-Varianten); nur diese Zeilen liest die Datenbank, dazu Inhalte der letzten zwei Stunden, die der Index noch nicht kennt. Ohne Index oder bei mehr als 5.000 Kandidaten durchsucht sie die Tabelle wie bisher, dann mit Zeitlimit je Abfrage ([../../admin/system-settings/SEARCH-INDEX.md](../../admin/system-settings/SEARCH-INDEX.md#seitensuche-und-index)).

## Website / GitHub

- Website: https://packagist.org/packages/teamtnt/tntsearch
- GitHub: https://github.com/teamtnt/tntsearch