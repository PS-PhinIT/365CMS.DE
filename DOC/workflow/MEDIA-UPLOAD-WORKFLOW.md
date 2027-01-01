# 365CMS Projektdokumentation | Workflow: Medien-Upload
> **Stand:** 2027-01-01 | **Version:** 4.5.1 | **Status:** Stable | **Statusquelle:** [STATUS.md](../../DOC_PLAN/STATUS.md)
> **Quellen:** `CMS/admin/media.php`, `CMS/admin/modules/media/MediaModule.php`, `CMS/core/Services/MediaService.php`, `CMS/core/Services/Media/UploadHandler.php`, `CMS/core/Services/Media/ImageProcessor.php`, `CMS/core/Services/Media/ImageOrientation.php`, `CMS/core/Services/Media/ImageMetadataStripper.php`, `CMS/core/Services/FileUploadService.php`, `CMS/core/Services/MediaDeliveryService.php`, `CMS/core/Services/EditorJsService.php`

## English (summary)

There are three upload entry points: the admin media library (`/admin/media`, form POST), the generic JSON endpoint `POST /api/upload` (CSRF action `media_action`, field `file` or `filepond`, optional `target_path`) and the Editor.js endpoint `/api/media` (token `editorjs_media`). All of them end in `MediaService` → `UploadHandler`: extension allowlist, dangerous-extension block, `finfo` MIME check, image decoding, filename sanitising/uniqueness, then `ImageProcessor` (resize, WebP, optional AVIF, thumbnails). `strip_exif` removes EXIF/GPS, XMP and IPTC on every path: originals that are preserved (media library, member uploads, replace, Editor.js images) are cleaned without re-encoding (`ImageMetadataStripper`), the others are re-encoded with GD. The EXIF orientation is applied to every GD output (`ImageOrientation`), PNG transparency is kept. Members may upload only when `member_uploads_enabled` is on, only below `member/user-<id>/`, with their own size/type limits and, since 4.2.6, a storage quota per member (`CMS_MEMBER_UPLOAD_QUOTA_MB`, default 200 MB). Exception since 4.3.1: images inserted through a WYSIWYG profile field (`/api/media`) go to `editorjs/user-<id>/`, which is public, follow the same size/type limits and do not count towards the quota. Protected files are served via `GET /media-file`.

## Deutsch

### Einstiegspunkte

| Weg | Wer | Schutz | Ziel |
|---|---|---|---|
| `/admin/media` (Bibliothek, Upload-Formular) | Administrator | Admin-Shell, CSRF der Medienseite | frei wählbarer Ordner unter `CMS/uploads/` |
| `POST /api/upload` | angemeldet | CSRF `media_action` (Feld `csrf_token` oder Header `X-CSRF-Token`) | `target_path`/`path`; Mitglieder nur `member/user-<id>/…` |
| `GET/POST /api/media` | Editor.js im Admin; Mitglieder über ein WYSIWYG-Profilfeld | Token `editorjs_media` | Upload, Bibliothek, Remote-Bild; Mitglieder seit 4.3.1 nur Bilder (Upload oder per Adresse), nur bei `member_uploads_enabled`, Ablage öffentlich unter `editorjs/user-<id>/` |

### Ablauf `POST /api/upload`

1. Methode muss `POST` sein (`405 upload.invalid_method`).
2. Angemeldet? (`403 upload.unauthorized`)
3. CSRF `media_action` gültig? (`403 upload.invalid_csrf`)
4. Datei in `$_FILES['filepond']` oder `$_FILES['file']` (`400 upload.missing_file` / `upload.invalid_file`).
5. `target_path` bereinigen (`400 upload.invalid_target_path` bei `..`, versteckten Segmenten usw.).
6. **Nicht-Admins:** `member_uploads_enabled` muss aktiv sein (`403 upload.member_disabled`); leerer Pfad → `member/user-<id>`; anderer Pfad → `403 upload.member_path_denied`. Es gelten `member_max_upload_size` (Standard `5M`) und `member_allowed_types` (`image`, `document`).
7. Validierung (`MediaService::validateUploadFile()`), sonst `422 upload.validation_failed`.
8. **Nicht-Admins, seit 4.2.6:** Speicherkontingent je Mitglied (`CMS_MEMBER_UPLOAD_QUOTA_MB`, Standard 200 MB, `0` = kein Limit). Belegter Platz unter `member/user-<id>/` plus neue Datei darf das Kontingent nicht überschreiten, sonst `422 upload.member_quota_exceeded`. Prüfung und Ablage laufen unter einer Dateisperre je Mitglied, damit parallele Uploads das Kontingent nicht gemeinsam überschreiten.
9. Speichern (`uploadManagedFile()`), sonst `422 upload.persist_failed`.
10. Erfolg `200`:

```json
{
  "id": "2026/10/bild.webp",
  "filename": "bild.webp",
  "path": "2026/10/bild.webp",
  "parent_path": "2026/10",
  "url": "https://example.com/uploads/2026/10/bild.webp",
  "preview_url": "…",
  "download_url": "https://example.com/media-file?path=…&disposition=attachment",
  "new_token": "<neues media_action-Token>"
}
```

Fehler liefern `{"error":"…","new_token":"…"}` und werden über den Logger protokolliert. Das zurückgegebene Token immer für den nächsten Upload verwenden.

### Upload in Teilstücken

Seit 4.4.1 nimmt `POST /api/upload` große Dateien in Teilen an (`window.cmsUploadFile()` in `CMS/assets/js/upload-chunks.js`). Jede Anfrage trägt `chunk_action` und das aktuelle Token; jede Antwort enthält ein neues.

| `chunk_action` | Felder | Antwort |
|---|---|---|
| `start` | `name`, `size`, `path`, `fingerprint` (optional) | `id`, `offset`, `chunk_size`; bei bekannter `fingerprint` der Stand des offenen Uploads |
| `append` | `upload_id`, `offset`, `chunk` (Datei), `sha256` (optional) | `offset`, `complete`; `409` mit dem richtigen `offset`, wenn das Teilstück nicht passt |
| `finish` | `upload_id` | wie beim einfachen Upload |
| `abort` | `upload_id` | – |

- Beim Start werden Endung, Größe, Zielordner, Kontingent und freier Speicherplatz geprüft. Offen sind je Konto höchstens 20 Uploads, für Mitglieder 5; offene Uploads zählen zum Kontingent. Fehlt der Platz, weichen Uploads ohne neue Daten seit 15 Minuten, der älteste zuerst.
- Die Teile liegen unter `upload-parts/` im privaten Speicher. Ein Upload gehört dem Konto, das ihn begonnen hat.
- Uploads der öffentlichen Upload-Seite (seit 4.5.2) nutzen denselben Weg unter einem allgemeinen Eigentümer: dem Konto oder einer zufälligen Kennung
  aus der Sitzung. Abgeschlossene Einsendungen liegen unter `public-uploads/` im privaten Speicher, nicht in der Medienverwaltung.
- Beim Abschluss gelten Rechte und Ziel erneut, dann folgen dieselben Prüfungen wie oben ab Schritt 7. Eine abgelehnte Datei wird gelöscht.
- Nach 24 Stunden ohne neue Daten entfernt der stündliche Cron den Rest.

### Validierungsregeln (Admin-Upload)

| Prüfung | Regel |
|---|---|
| Batch (ohne JavaScript) | max. 20 Dateien, max. 100 MB gesamt, Dateiname max. 180 Zeichen |
| Größe | `max_upload_size` (Standard `64M`, 1–2048 MB); die PHP-Grenzen (`upload_max_filesize`, `post_max_size`) gelten nur je Teilstück |
| Typgruppen | `allowed_types` (`image`, `document`, `archive`, `video`, `audio`) |
| Gefährliche Endungen | `php`, `php3`–`php5`, `phtml`, `phar`, `exe`, `com`, `bat`, `cmd`, `ps1`, `sh`, `pl`, `cgi`, `jar`, `msi`, `vbs`, `scr`, `dll`, `asp`, `aspx`, `jspx` (bei `block_dangerous_types`) |
| Inhalt | MIME via `finfo` passend zur Endung; Bilder werden dekodiert (`validate_image_content`) |
| Dateiname | `sanitize_filenames`, `unique_filenames`, optional `lowercase_filenames`; Ablage in `JJJJ/MM` bei `organize_month_year` |

### Nachverarbeitung

Metadaten entfernen (`strip_exif`; auch bei erhaltenen Originalen ohne Neukodierung, siehe [MEDIA.md](../admin/media/MEDIA.md), Abschnitt „Metadaten, Ausrichtung und Transparenz“). `ImageProcessor` wendet alle acht EXIF-Ausrichtungen an, erhält PNG-Transparenz und skaliert auf `max_width`/`max_height` (Standard 2560 px), JPEG-Qualität (85), WebP-Variante (`auto_webp`; WebP erlaubt höchstens 16.383 px je Kante, größere Bilder erhalten keine WebP-Fassung und der Upload protokolliert `webp_dimensions_exceeded`), optional AVIF-Fassung (`auto_avif`, `AvifDerivativeService`; entsteht nach der Antwort, wo der Server das erlaubt) und Vorschaubilder (`generate_thumbnails`: 150×150, 300×300, 1024×1024, 1200×400). Bestehende Dateien lassen sich nachträglich über den Verarbeitungsjob der Medienseite bearbeiten (Modi `all`, `webp`, `thumbnails`; 5 Dateien je Schritt, max. 1000 Kandidaten).

### Auslieferung

- Öffentliche Dateien: direkt unter `/uploads/…`; `protect_uploads_dir` schreibt eine `.htaccess` (kein Directory-Listing, `nosniff`, Download-Disposition für Nicht-Bilder, Sperre für Skripte und versteckte Dateien ohne Rücksicht auf Groß-/Kleinschreibung), seit 4.3.6 nur bei geändertem Inhalt; ist die Option aus, bleibt die Sperre bestehen. Unter nginx gleichwertige Regeln selbst setzen.
- Geschützte/Mitgliederdateien: `GET /media-file?path=<relativ>&disposition=inline|attachment` prüft Pfad, Lesbarkeit und bei `member/user-<id>/…` Eigentümer oder Admin. Leere Dateien werden mit `Content-Length: 0` ausgeliefert.

### Medien im Inhalt verwenden

1. Bild hochladen (Bibliothek oder direkt im Editor-Bildblock).
2. Alt-Text in der Bibliothek pflegen (Sammelaktion `alt_text_update`, max. 255 Zeichen).
3. Als Beitragsbild wählen oder im Editor einfügen.
4. *Datei ersetzen* tauscht den Inhalt, alle Verweise bleiben gültig.
5. Vor dem Löschen Nutzung prüfen (`usage_filter=used`, Tab „Beitrags- & Site-Medien“).

### Bekannter Hinweis

Das Mitglieder-Medienmodul unter `/member/media` erzeugt sein Upload-Token mit der Aktion `media_action`, die `/api/upload` prüft (siehe [member/MEMBER-SECURITY.md](../member/MEMBER-SECURITY.md)). Uploads mit Doppelendungen wie `datei.php.jpg` werden abgelehnt.

## Verwandte Dokumente

- [admin/media/MEDIA.md](../admin/media/MEDIA.md) · [admin/media/README.md](../admin/media/README.md)
- [core/API-REFERENCE.md](../core/API-REFERENCE.md) · [core/SECURITY.md](../core/SECURITY.md)
- [CONTENT-MANAGEMENT-WORKFLOW.md](CONTENT-MANAGEMENT-WORKFLOW.md)
