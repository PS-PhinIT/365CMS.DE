# 365CMS: Admin: Papierkorb

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable

## English (summary)

Deleted pages, posts, media files, hub sites, downloads, forms, form submissions, knowledge base entries and community topics go to the trash first. The central
page *Tools → Trash* (`/admin/trash`, capability `manage_trash` plus the capability of each content type) lists every
type with counts, search, restore, permanent deletion, “empty trash” per type and the period for automatic emptying
(0 = never). Items that are still in use (e.g. media embedded in content) need an explicit confirmation before they
are deleted permanently. Trashed items are no longer public; restore re-adds them (slug or domain conflicts are
resolved and reported).

## Deutsch

### Was landet im Papierkorb?

| Typ | Löschen in … | Hinweise |
|---|---|---|
| Seiten, Beiträge | Listen unter Seiten bzw. Beiträge (Filter „Papierkorb“) | Vorheriger Status wird gemerkt; der Slug wird freigegeben (Original in `trash_slug`/`trash_slug_en`, Platzhalter `__trashed-<id>`) und ist sofort neu vergebbar. Ausnahme: Slugs weiterer Sprachen (Französisch usw.) bleiben reserviert, bis der Inhalt wiederhergestellt oder endgültig gelöscht ist; die Meldung „vergeben“ nennt seit 4.4.6 den Papierkorb als Grund; beim Wiederherstellen gilt der Original-Slug, bei Konflikt `<slug>-2`, `-3` … (neue Adresse wird gemeldet) |
| Medien | Mediathek (Einzel- und Sammelaktion) | Datei samt Vorschaubildern wandert in den privaten Speicher `trash/media/`; Ordner werden dateiweise verschoben. Wird eine Datei noch verwendet, fragt die Mediathek vorher nach und nennt die Fundorte, auch in Arbeitsfassungen (4.5.1) |
| Hub-Sites | Hub-Sites → Aktionen | Sofort weder per Adresse noch per Domain erreichbar; beim Wiederherstellen inzwischen vergebene Domains werden entfernt und gemeldet |
| Downloads, Formulare, Formulareingänge, Knowledgebase-Einträge (Newsletter-Abonnenten werden bewusst endgültig gelöscht oder abgemeldet) | jeweilige Verwaltung | über die Inhaltstyp-Provider der Bereiche |
| Community-Themen (seit 4.2.0) | Forum bzw. *Community → Themen* | Provider `CommunityContentProvider`, Typ `community_topic`, nur für Administratoren; Wiederherstellen korrigiert die Zähler, endgültiges Löschen räumt Beiträge, Anhänge, Suchindex und Verweise in Blöcken zu 100 auf ([../community/README.md](../community/README.md)) |

Weitere Bereiche erscheinen automatisch, sobald sie einen Papierkorb-Provider registrieren (siehe
[CONTENT-TYPE-PROVIDERS.md](../../core/CONTENT-TYPE-PROVIDERS.md)).

### Zentrale Seite `/admin/trash`

- Reiter je Typ mit Anzahl; Suche, Seitenblättern (50 je Seite).
- Je Eintrag *Wiederherstellen* und *Endgültig löschen*, dazu Sammelaktionen und *Papierkorb leeren* je Typ.
- Einträge, die noch verwendet werden (z. B. Medien in Beiträgen, als Impressum zugeordnete Seiten), werden nicht
  stillschweigend gelöscht: Die Seite listet sie mit den Fundstellen auf und löscht erst nach ausdrücklicher
  Bestätigung.
- **Automatisch leeren:** Frist in Tagen (0 = nie, Standard 30). Der tägliche Cron löscht ältere Einträge endgültig;
  noch verwendete Medien bleiben erhalten. Die Regel erscheint auch unter *Einstellungen → Löschfristen*.

Rechte: `manage_trash` und je Typ die Capability des Bereichs (z. B. `manage_pages`, `manage_media`). Alle Aktionen
werden im Audit-Log protokolliert (`trash.*`, `hub_sites.*`).
