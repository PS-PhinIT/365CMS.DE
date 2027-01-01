# 365CMS Projektdokumentation | Admin: Medien

> **Stand:** 2027-01-01 | **Version:** 4.5.3 | **Status:** Stable

## English (summary)

This folder documents the admin area **Media** (*Medienverwaltung*). All entries open tabs of the single route `/admin/media`; see [MEDIA.md](MEDIA.md).

## Deutsch

| Menüpunkt | URL | Beschreibung |
|---|---|---|
| Medien | `/admin/media` | Bibliothek mit Ordnern, Filtern, Upload und Sammelaktionen |
| Beitrags- & Site-Medien | `/admin/media?tab=featured` | Als Beitragsbild genutzte Dateien, zentral ersetzen |
| Medien-Check | `/admin/media?tab=check` | Inhalte ohne oder mit defektem Beitragsbild |
| Kategorien | `/admin/media?tab=categories` | Eigene Medienkategorien |
| Einstellungen | `/admin/media?tab=settings` | Upload-Grenzen, Bildverarbeitung, Sicherheit, Mitglieder-Uploads |

Weitere medienbezogene Seiten:

- `/admin/performance-media`: Bildoptimierung und Speicherstatistik ([../performance/PERFORMANCE.md](../performance/PERFORMANCE.md))
- `/admin/media-tools`: Vorschaubilder, AVIF, Verwendungsindex und Urheberangaben ([MEDIA-TOOLS.md](MEDIA-TOOLS.md))
- `/admin/monitor-disk-usage`: Speichernutzung ([../diagnose/DIAGNOSE.md](../diagnose/DIAGNOSE.md))
- Mitglieder-Medien unter `/member/media` ([../../member/MEMBER-ROUTES.md](../../member/MEMBER-ROUTES.md))

Downloads (eigene Route `/admin/downloads`): [DOWNLOADS.md](DOWNLOADS.md), Abgleich mit GitHub (seit 4.5.3): [DOWNLOADS-GITHUB.md](DOWNLOADS-GITHUB.md). Upload-Seite mit Zugängen und Einladungen (eigene Route `/admin/upload-page`, seit 4.5.2): [UPLOAD-PAGE.md](UPLOAD-PAGE.md). Dateien von der Upload-Seite (eigene Route `/admin/upload-inbox`, seit 4.5.2): [UPLOAD-INBOX.md](UPLOAD-INBOX.md). Ausführliche Beschreibung des Upload- und Bildpfads: [MEDIA.md](MEDIA.md).

Der 4.2.0-Vertrag ist: erhaltene Originale verlieren Metadaten ohne Bild-Neukodierung (`ImageMetadataStripper`), neu kodierte JPEG-Fassungen wenden alle acht EXIF-Ausrichtungen an (`ImageOrientation`) und GD-Speicherpfade erhalten Alpha über `imagesavealpha(true)`. Der Vertrag ist durch automatische Tests abgesichert.
