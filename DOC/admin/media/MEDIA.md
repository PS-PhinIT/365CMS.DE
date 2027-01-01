# 365CMS Projektdokumentation | Admin: Medienverwaltung

> **Stand:** 2027-01-01 | **Version:** 4.5.3 | **Status:** Stable
> **Route:** `/admin/media` | **Capability:** `manage_media` | **CSRF-Aktion:** `admin_media`

## English (summary)

The media manager at `/admin/media` (`CMS/admin/media.php` → `CMS/admin/modules/media/MediaModule.php`) is a file-system based library under `CMS/uploads/` with metadata (categories, tags, alt texts) in `CMS/config/media-meta.json` and settings in `CMS/config/media-settings.json`.

- Tabs: `library` (default), `featured`, `check`, `categories`, `settings`.
- Actions: `upload`, `replace_item`, `replace_items`, `create_folder`, `rename_item`, `move_item`, `delete_item`, `bulk_items`, `assign_category`, `add_category`, `delete_category`, `save_settings`, `start/process/cancel_media_processing_job`.
- Upload batch without JavaScript: max. 20 files and 100 MB per request, file names max. 180 characters. Raster images above 50 megapixels are rejected before decoding (`ImagePixelLimit`, constant `CMS_MAX_IMAGE_PIXELS`); member uploads via `/api/upload` and images members insert through Editor.js (`/api/media`, folder `editorjs/user-<id>`) share one storage quota (`CMS_MEMBER_UPLOAD_QUOTA_MB`, default 200 MB; Editor.js images count since 4.3.6).
- Delivery of protected files goes through `GET /media-file?path=…` (`MediaDeliveryService`); empty files are sent with `Content-Length: 0` (since 4.3.4). Hidden paths are never delivered; the exception for old elFinder thumbnails (`.elfinder/.tmb/`) was removed in 4.3.6.
- `protect_uploads_dir` writes `uploads/.htaccess` only when its content changes (since 4.3.6, no longer on every `MediaService` instantiation). It keeps the rules of the shipped file (`-MultiViews`, scripts and hidden files denied case-insensitively, fallback without `mod_authz_core`); turning the option off keeps those rules and removes only the generated header and cache rules. The image rule is case-insensitive (`IMG_0001.JPG` is shown inline and cached).
- Editor.js uploads with date folders (`organize_month_year`) return the real path since 4.3.6; `php cli.php media:repair-paths [--dry-run]` moves files misplaced by 4.3.5 and earlier to the path the content references.
- `strip_exif` (default on) removes EXIF/GPS, XMP, IPTC and comments from JPEG, PNG and WebP on every upload path. Preserved originals (library, member uploads, replace, Editor.js images) are cleaned without re-encoding (`ImageMetadataStripper`, encoded pixels unchanged, ICC profile and orientation retained); other JPEG/PNG paths may re-encode with GD, while WebP is still cleaned without re-encoding. Every GD output applies JPEG EXIF orientation (`ImageOrientation`, all eight values) and keeps alpha. GD's EXIF reader is JPEG-only.
- Optional AVIF derivatives (`auto_avif`, `AvifDerivativeService`) with `<picture>` output (`display: contents`), deleting an image also removes its generated sizes/WebP/AVIF, and a persistent usage index (`media_usage`, `MediaUsageIndex`, extensible via `cms_register_media_reference_extractors`).
- Since 4.4.1: focal point and cropping per image, *Replace file* for every file type (name, address and references stay; sizes, WebP and AVIF are rebuilt; the website appends `?v=<time>` for 60 days so browsers fetch the new file), uploads in parts beyond the PHP limits, and optional AI suggestions for alternative texts (off by default).

## Deutsch

### Architektur

| Schicht | Datei | Aufgabe |
|---|---|---|
| Einstieg | `CMS/admin/media.php` | Aktions-Allowlist, Upload-Grenzen, Tab-Routing |
| Modul | `CMS/admin/modules/media/MediaModule.php` | Listen, Filter, Dateiaktionen, Einstellungen, Verarbeitungsjobs |
| Views | `CMS/admin/views/media/library.php`, `featured.php`, `check.php`, `categories.php`, `settings.php` | Tabs |
| Services | `CMS/core/Services/MediaService.php` (Fassade), `Media/MediaRepository.php`, `Media/UploadHandler.php`, `Media/ImageProcessor.php` | Dateisystem, Metadaten, Upload-Validierung, Bildverarbeitung |
| Bildmetadaten | `Media/ImageOrientation.php`, `Media/ImageMetadataStripper.php` | EXIF-Ausrichtung für GD-Ausgaben, `strip_exif` ohne Neukodierung |
| Nutzung | `CMS/core/Services/MediaUsageService.php` (Fassade), `Media/MediaUsageIndex.php`, `Media/MediaReferenceExtractor.php`, `Media/MediaUsageRebuildService.php`, `Media/Usage/*` | Wo wird eine Datei verwendet (Verwendungsnachweis über alle Inhaltsarten) |
| AVIF | `Media/AvifDerivativeService.php`, `Media/AvifRegenerationService.php` | AVIF-Fassungen erzeugen, prüfen und nachgenerieren |
| Auslieferung | `CMS/core/Services/MediaDeliveryService.php` → `GET /media-file` | Geschützte Dateien, Member-Uploads; Byte-Bereiche (`Range`), leere Dateien mit `Content-Length: 0` |
| Upload-API | `ApiRouter`: `POST /api/upload`, `GET\|POST /api/media` | Editor- und Plugin-Uploads. `/api/media` prüft seit 4.3.1 gegen die gespeicherten Medien-Einstellungen (vorher gegen die Werkseinstellungen) |
| Metadaten | `CMS/config/media-meta.json` | Kategorien, Tags, Alt-Texte. Schreibzugriffe laufen über `MediaRepository::updateMeta()` unter einer Dateisperre (`media-meta.json.lock`), damit sich parallele Uploads, Papierkorb und Import nicht gegenseitig überschreiben. Je Datei: `getFileMeta()`, `setFileMeta()` (ersetzen/entfernen), `mergeFileMeta()` (einzelne Felder). |
| Fokuspunkt, Ersetzung | `Media/MediaPresentation.php`, `CMS/core/Http/MediaOutputRewriter.php` | Felder `focus` und `replaced_at` der Dateiangaben; Ausgabe in der fertigen Seite |
| Teilstücke | `Media/ChunkedUploadService.php`, `Media/LocalUploadSource.php`, `CMS/assets/js/upload-chunks.js` | Upload über die PHP-Grenzen hinaus |
| Bearbeiten | `CMS/admin/media-edit-api.php`, `CMS/assets/js/admin-media-edit.js` | Dialoge „Bild bearbeiten“ und „Datei ersetzen“ |
| Vorschläge | `Media/AltTextSuggestionService.php` | Alternativtext durch den eingerichteten KI-Anbieter |
| Einstellungen | `CMS/config/media-settings.json` | siehe Tab „Einstellungen“ |

### Tab „Bibliothek“ (`library`)

- **Navigation:** Ordnerbaum über `?path=`; Ansicht `?view=list|grid`.
- **Seiten:** 100 Dateien je Seite, wählbar 50 oder 200 (`page`, `per_page`, seit 4.4.6). Ordner stehen auf der ersten Seite.
  Kennzahlen, Filter und Dublettenhinweise gelten für den ganzen Ordner, *Alle auf dieser Seite auswählen* nur für die Seite.
- **Ordnernamen:** Neue Namen bestehen aus Buchstaben ohne Umlaute, Ziffern, Punkt, Strich und Unterstrich; „Größe & Maße“ wird
  zu `Groesse-Masse`. Vorhandene Ordner mit Umlaut oder Leerzeichen lassen sich seit 4.4.6 öffnen, umbenennen und löschen.
- **Filter:** Suche `q` (max. 120 Zeichen), `file_type` (`image`, `document`, `video`, `audio`, `archive`, `other`), `extension`, `size_filter` (`tiny` … `huge`), `modified_filter` (`today`, `7d`, `30d`, `year`), `usage_filter` (`used`, `unused`), `category`, `orphan_days` (0/30/90/180/365 Tage ungenutzt).
- **Ordner `member/`:** enthält Uploads von Mitgliedern. Das Öffnen verlangt eine Bestätigung (`confirm_member=1`).
- **Einzelaktionen:** Upload, [Bild bearbeiten](#bild-bearbeiten), [Datei ersetzen](#datei-ersetzen), Umbenennen, Verschieben, Löschen (in den Papierkorb, [../pages-posts/TRASH.md](../pages-posts/TRASH.md)), Kategorie zuweisen.
- **Umbenennen und Verschieben:** Erzeugte Größen, WebP- und AVIF-Fassungen wandern mit. Dateien, die laut Verwendungsindex in Inhalten stehen (oder Ordner mit solchen Dateien), lassen sich nicht umbenennen oder verschieben, weil die Verweise sonst ins Leere zeigen würden (seit 4.1.6).
- **Sammelaktionen (`bulk_items`):** `delete`, `move`, `assign_category`, `tag_add`, `tag_replace`, `tag_remove`, `tag_clear` (max. 20 Tags à 40 Zeichen), `alt_text_update` (max. 255 Zeichen je Datei).

### Bild bearbeiten

*Aktionen → Bild bearbeiten* (seit 4.4.1) öffnet einen Dialog mit zwei Bereichen. Alles lässt sich mit Maus, Finger, Tastatur und über Zahlenfelder einstellen.

**Alternativtext und Fokuspunkt.** Der Fokuspunkt ist die Stelle, die sichtbar bleibt, wenn das Theme ein Bild beschneidet, z. B. in Kacheln und Titelbildern. Er steht als `focus` (Prozent von links und oben) in `media-meta.json` und wandert mit Umbenennen, Verschieben, Papierkorb und Export. Die Mitte ist der Normalfall und wird nicht gespeichert.

Auf der Website erhält das `<img>` die Eigenschaft `--cms-focus`. Das Standard-Theme und die Inhaltsblöcke werten sie aus. Eigene Themes ergänzen ihre Regeln:

```css
.meine-kachel img { object-fit: cover; object-position: var(--cms-focus, 50% 50%); }
```

Für Hintergrundbilder liefert `CMS\Services\Media\MediaPresentation::focusForUrl($url)` den Wert, z. B. `30% 20%`, sonst einen leeren Text. Die REST-API nennt ihn je Datei als `focus`.

**Zuschneiden.** Ausschnitt frei oder in festem Seitenverhältnis. Das Ergebnis liegt als neue Datei neben dem Original (`name-zuschnitt.jpg`, mit Kategorie, Tags, Lizenz und Alternativtext) oder ersetzt es überall. Möglich für JPEG, PNG, WebP und unbewegte GIFs, mindestens 10 × 10 Pixel. Ein vorhandener Fokuspunkt wird umgerechnet.

**Vorschlag erzeugen.** Erscheint nur, wenn *Einstellungen → KI-Einstellungen → Alternativtexte für Bilder vorschlagen* an ist und der aktive Anbieter Bilder verarbeiten darf ([../ai/AI-SERVICES.md](../ai/AI-SERVICES.md)). Übertragen wird eine Fassung mit höchstens 1024 Pixeln Kantenlänge ohne Metadaten, Dateiname und Pfad. Der Text landet nur im Feld; gespeichert wird er mit *Speichern*. Dateien unter `member/` und `editorjs/user-<id>/` und in Systemordnern sind ausgeschlossen.

### Datei ersetzen

*Aktionen → Datei ersetzen* (seit 4.4.1 für alle Dateien, vorher nur für Beitragsbilder) tauscht den Inhalt aus. Name, Adresse, Alternativtext, Kategorie, Tags und Lizenz bleiben, alle Verweise gelten weiter.

- **Bilder** dürfen das Format wechseln: Ein PNG für `foto.jpg` wird als JPEG gespeichert. Andere Dateien brauchen dieselbe Endung.
- **Bildgrößen, WebP und AVIF** entstehen aus dem neuen Bild neu, und zwar dieselben Fassungen wie zuvor, auch wenn die Automatik inzwischen aus ist. Selbst hochgeladene Dateien mit ähnlichem Namen bleiben unberührt. Eine per FTP kopierte `foto.webp` neben `foto.jpg` gilt dagegen als Fassung des Bildes, auch in der Ausgabe, und wird ersetzt.
- **Browser-Cache:** Die Website hängt 60 Tage lang `?v=<Zeit>` an die Adresse. Das gilt für Bilder, Videos und Links in Seiten; fest verdrahtete Hintergrundbilder in Stylesheets zeigen das neue Bild erst nach Ablauf der Cache-Dauer.
- **Maße:** Inhaltsblöcke merken sich Breite und Höhe. Ändert sich das Seitenverhältnis, gelten die Maße der neuen Datei; ein Fokuspunkt wird dann entfernt.
- Die alte Datei lässt sich nicht wiederherstellen.

### Große Dateien

Dateien über der PHP-Grenze (`upload_max_filesize`, `post_max_size`) überträgt der Browser in Teilstücken von höchstens 8 MB. Es gilt nur noch `max_upload_size` (bis 2048 MB), bei Mitgliedern `member_max_upload_size` und das Speicherkontingent. Reißt die Verbindung ab, sendet der Browser mehrmals nach. Dieselbe Datei erneut zu wählen, setzt den Upload bis zu 24 Stunden lang fort. Unvollständige Uploads liegen im privaten Speicher und werden danach gelöscht. Ablauf und Prüfungen: [../../workflow/MEDIA-UPLOAD-WORKFLOW.md](../../workflow/MEDIA-UPLOAD-WORKFLOW.md#upload-in-teilstücken).

Bilder werden im Arbeitsspeicher bereinigt. Reicht `memory_limit` dafür nicht, lehnt das CMS sie mit einem Hinweis ab.

### Verwendungsnachweis

Spalte „Verwendet in“, Filter `usage_filter` und die Löschwarnung im Papierkorb lesen aus dem dauerhaften
Verwendungsindex (Tabelle `media_usage`), sobald er einmal vollständig aufgebaut ist (*Medien-Werkzeuge →
Verwendungsindex neu aufbauen*). Erfasst werden Beiträge und Seiten (Beitragsbild, Inhalt DE/EN, Auszug; bei Editor.js
getrennt nach Galerie- und Anhang-Blöcken), Hub-Sites (Einstellungen, Karten), Downloads (Download-Bild, Beschreibungen, seit 4.5.3 Screenshots und Kategoriebilder),
Formulare (Felder, Einstellungen) und die Einstellungen des aktiven Themes („Design“). Seit 4.4.6 kommen dazu: Social-Bilder
(Open Graph, X) von Beiträgen und Seiten, die Landing Page, Logo und Favicon, Organisationslogo, Standard-Social-Bild und das
Logo des Mitgliederbereichs. Einen Index aus einer früheren Version ergänzt das CMS beim ersten Zugriff um diese Fundorte. Erzeugte Größen und WebP/AVIF-
Fassungen zählen für ihr Original. Bis zum ersten Aufbau sucht die Mediathek wie bisher nur in Beiträgen und Seiten und
weist beim Filtern darauf hin; eigene Einträge, Wissensdatenbank, Downloads und deren Arbeitsfassungen zählen seit 4.5.1 mit, sobald sie einmal
gespeichert wurden. Danach hält jedes Speichern den Index aktuell. Die Extraktion übernimmt `Media\MediaUsageIndex` mit `Media\MediaPathNormalizer` (erkannt werden `/uploads/…`, absolute URLs der eigenen Domain, `/media-file?path=…`, `srcset` und CSS-`url()`; fremde Domains zählen nie) und je Inhaltsart einem `Media\MediaReferenceExtractor` (`Usage/ContentTableReferenceExtractor`, `DownloadReferenceExtractor`, `DownloadCategoryReferenceExtractor`, `FormReferenceExtractor`, `HubSiteReferenceExtractor`, `ThemeReferenceExtractor`). Kontexte der Tabelle `media_usage`: `content`, `content_en`, `featured`, `gallery`, `attachment`, `setting`. Weitere Inhaltsarten melden Plugins über
die Action `cms_register_media_reference_extractors` an (`$index->register(new MeinExtractor())`).

#### Bilder in Inhalten: AVIF, WebP und `<picture>`

Ist „AVIF zusätzlich erzeugen“ (`auto_avif`) an, legt der Upload nach der WebP-Fassung je Bildgröße (Original, `-small`, `-medium`, `-large`, `-banner`) eine AVIF-Datei an (`Media\AvifDerivativeService`). Sie bleibt nur, wenn sie kleiner ist als die WebP-Fassung derselben Größe; Bilder über 25 Megapixel werden übersprungen. Beim Speichern prüft eine Probe-Kodierung, ob GD wirklich AVIF schreiben kann (Option `media_capabilities`). Bestehende Bilder holt die Karte „AVIF nachgenerieren“ unter *Medien-Werkzeuge* nach (`Media\AvifRegenerationService`, Auftrag `media_avif`, [MEDIA-TOOLS.md](MEDIA-TOOLS.md)). Nach jeder erzeugten Fassung läuft die Action `cms_media_derivative_created`.

Editor.js-Bild, Galerie und Medien-Text sowie die `<picture>`-Vorlagen von `cms-default` geben `<picture>` aus, sobald eine AVIF- oder WebP-Fassung existiert: zuerst `<source type="image/avif">`, dann `<source type="image/webp">`, danach das ursprüngliche `<img>` als Rückfall, nur für tatsächlich vorhandene, nicht leere Dateien. Das gilt auch für bestehende WebP-Fassungen (`auto_webp` ist standardmäßig an). Für `<picture>` gilt `display: contents` (`editorjs-content.css`), damit das Layout unverändert bleibt. **Hinweis für eigene Theme-Regeln:** Kindselektoren wie `figure > img` greifen nicht mehr, weil `<img>` nun in `<picture>` steht; Nachfahren-Selektoren (`figure img`) wirken weiter.

**WebP-Grenze 16.383 px:** WebP speichert höchstens 16.383 Pixel je Kante. Für breitere oder höhere Bilder entsteht keine WebP-Fassung; der Upload protokolliert die Warnung „WebP-Begleitdatei konnte nach dem Upload nicht erzeugt werden.“ mit `error_code` `webp_dimensions_exceeded`, der Verarbeitungsjob meldet WebP als fehlgeschlagen, und *Einstellungen → Performance → Medien-Optimierung* zählt solche Dateien bei der WebP-Umwandlung als fehlgeschlagen. Original und Vorschaubilder werden wie bisher ausgeliefert. Bis 4.3.3 legte GD in diesem Fall eine leere `.webp`-Datei an, die Inhalte und Theme als Quelle ausgaben (Browser zeigten ein kaputtes Bild). Seit 4.3.4 werden leere WebP-Dateien nie als `<source>` oder Theme-Quelle ausgegeben, nicht als Vergleichsgröße für AVIF genutzt und beim nächsten Upload- oder Verarbeitungslauf ersetzt bzw. entfernt. Die WebP-Erzeugung prüft vor dem Dekodieren außerdem die Pixelgrenze (`CMS_MAX_IMAGE_PIXELS`), auch für Dateien, die schon vor dieser Grenze hochgeladen oder per Sicherung bzw. FTP abgelegt wurden.

**Bildersatz mit WebP-Ziel:** Wird eine WebP-Datei durch ein Bild ersetzt, das nicht als WebP gespeichert werden kann (z. B. über 16.383 px Kantenlänge), lehnt *Ersetzen* den Ersatz mit „Die neue Bilddatei konnte nicht gespeichert werden.“ ab und das bisherige Bild bleibt erhalten (bis 4.3.3 wurde es durch eine leere Datei ersetzt).

**Löschen:** Wird eine Datei noch verwendet, auch nur in einer Arbeitsfassung, nennt die Mediathek seit 4.5.1 die Inhalte und verschiebt sie erst nach einer zweiten Bestätigung; das gilt ebenso für Ordner und die Sammelaktion. *Löschen* in der Mediathek verschiebt das Bild in den Papierkorb und nimmt die erzeugten Fassungen mit: Größen (`-small` …), WebP und AVIF. Dateien gleichen Namens, die selbst hochgeladen wurden, bleiben stehen. Eigene Bilder mit Endungen wie `-banner` oder `-large` gelten seit 4.4.6 auch beim Löschen, Umbenennen und Verschieben des gleichnamigen Bildes, bei der Bildverarbeitung und im Export als Original. Der Verwendungsindex erfasst die Fassungen über ihr Original (nur, wenn das Original existiert).

### Tab „Beitrags- & Site-Medien“ (`featured`)

Listet alle Dateien, die als Beitragsbild von Seiten oder Beiträgen genutzt werden, mit Anzahl der Verwendungen und fehlenden Dateien. Filter `usage_scope` = `all` | `posts` | `pages`. Von hier aus kann ein Bild für alle Verwendungen ersetzt werden; nach dem Ersetzen wird die Datei hervorgehoben (`?highlight=…&replaced=1`).

### Tab „Medien-Check“ (`check`)

Nur lesend: zeigt Beiträge und Seiten **ohne** Beitragsbild oder mit **defekter** Medienreferenz und verlinkt in den passenden Editor bzw. Ersetzen-Dialog.

### Tab „Kategorien“ (`categories`)

Eigene Kategorien anlegen/löschen (Name und Slug max. 80 Zeichen). Systemkategorien (`themes`, `plugins`, `assets`, `fonts`, `dl-manager`, `form-uploads`, `member`) sind geschützt.

Seit 4.5.1 löschst Du mehrere Kategorien auf einmal (`bulk_categories`, [Mehrfachauswahl](../BULK-ACTIONS.md)). System-Kategorien sind gesperrt.

### Tab „Einstellungen“ (`settings`)

| Gruppe | Option | Standard |
|---|---|---|
| Upload | `max_upload_size` | `64M` (1–2048 MB) |
| | `allowed_types` | `image`, `document`, `archive`, `video`, `audio` |
| Dateinamen | `sanitize_filenames`, `unique_filenames`, `lowercase_filenames` | an, an, aus |
| Ablage | `organize_month_year` (Unterordner `JJJJ/MM/TT`, auch für Editor.js-Uploads und Theme-Logos) | aus |
| Bilder | `auto_webp` (WebP-Variante; nicht für Bilder mit mehr als 16.383 px Kantenlänge, siehe unten), `strip_exif`, `jpeg_quality` (60–100), `max_width`/`max_height` (bis 8000 px) | an, an, 85, 2560/2560 |
| | `auto_avif` (AVIF zusätzlich erzeugen), `avif_quality` (1–100), `avif_speed` (0–10) | aus, 50, 6 |
| Vorschaubilder | `generate_thumbnails`; Größen small 150×150, medium 300×300, large 1024×1024, banner 1200×400 | aus |
| Sicherheit | `block_dangerous_types`, `validate_image_content`, `require_login_for_upload`, `protect_uploads_dir` | alle an |
| Mitglieder | `member_uploads_enabled`, `member_max_upload_size` (`5M`), `member_allowed_types` (`image`, `document`), `member_delete_own` | aus |

`protect_uploads_dir` schreibt eine `.htaccess` in `CMS/uploads/` (Apache). Grundlage ist die mitgelieferte `CMS/uploads/.htaccess`: `Options -Indexes -MultiViews -ExecCGI` und `Require all denied` für versteckte Dateien (`.user.ini`, `.hidden.txt` …) und Skriptendungen (`php*`, `phtml`, `phar`, `shtml`, `cgi`, `pl`, `py`, `sh`, `asp`, `jsp` u. a.) ohne Rücksicht auf Groß-/Kleinschreibung (`shell.PHP`), mit Ausweichregel für Apache ohne `mod_authz_core`. Dazu kommen `X-Content-Type-Options: nosniff`, Download-Disposition für alle Nicht-Bilddateien und Inline-Auslieferung mit Cache-Header (Browser-Cache aus *Einstellungen → Performance → Einstellungen*) für Bildformate; auch die Bildregel beachtet die Groß-/Kleinschreibung nicht (`IMG_0001.JPG` wird angezeigt statt heruntergeladen). Die Datei wird mit den Rechten `0644` geschrieben (mit `0640` beantwortete Apache unter PHP-FPM jede Upload-Datei mit 403). Seit 4.3.6 schreibt das CMS die Datei nur noch, wenn sich ihr Inhalt ändert: beim Speichern der Medien-Einstellungen und der Browser-Cache-Einstellungen unter *Performance*. Die erste Zeile `# 365CMS uploads-policy v2` kennzeichnet die aktuelle Fassung; fehlt sie (frische Installation mit der mitgelieferten Datei, ältere Fassung nach einem Update), gleicht die erste Anfrage, die `MediaService` lädt (Mediathek, Editor.js, Uploads, Cron), sie einmal an. Bis 4.3.5 wurde die Datei bei jeder Instanziierung von `MediaService` neu geschrieben und ersetzte dabei die strengere mitgelieferte Fassung. Wird die Option deaktiviert, bleibt die Datei mit der Sperre für Skripte und versteckte Dateien bestehen; entfernt werden nur die erzeugten Kopf- und Cache-Regeln (bis 4.3.5 wurde die Datei gelöscht). Unter nginx müssen gleichwertige Regeln in der Serverkonfiguration gesetzt werden. Öffentliche Rasterbilder unter `uploads/` und über `/media-file` senden `Cross-Origin-Resource-Policy: cross-origin` (für Newsletter und Webmail), alle anderen Dateien `same-site`.

### Metadaten, Ausrichtung und Transparenz

`strip_exif` („Metadaten entfernen (EXIF, GPS, XMP, IPTC)“, Standard an; in *Einstellungen → Performance → Medien-Optimierung* als `perf_strip_exif`) gilt für JPEG, PNG und WebP auf allen Upload-Wegen. Wie entfernt wird, hängt davon ab, ob der Weg das Original erhält:

| Upload-Weg | Original | Mit `strip_exif` |
|---|---|---|
| Mediathek (`uploadManagedFile()`), Mitgliederbereich (`FileUploadService`), Bild ersetzen (`replaceManagedFile()`), Editor.js-Bildblock (`uploadFileDetailed(…, true)`) | bleibt erhalten | Metadaten werden ohne Neukodierung entfernt (`Media\ImageMetadataStripper`). Die komprimierten Bilddaten bleiben Byte für Byte gleich, Qualität und Farbtiefe ändern sich nicht. |
| Theme-Logos (`uploadFileDetailed($file, 'theme-logos')`), Editor.js-Dateianhänge und andere Aufrufe von `uploadFile()`/`uploadFileDetailed()` ohne Originalschutz | wird neu geschrieben | JPEG und PNG werden mit GD neu kodiert (aufrecht gedreht, Transparenz erhalten, ohne Metadaten). WebP sowie JPEG/PNG, die GD nicht lesen oder schreiben kann, werden wie oben ohne Neukodierung bereinigt. |

`ImageMetadataStripper` arbeitet an JPEG-Markern und PNG-/WebP-Blöcken statt mit GD. Entfernt werden EXIF (Kamera, Aufnahmezeit, GPS, eingebettetes Vorschaubild), XMP, IPTC, Kommentare, PNG-Textblöcke (`tEXt`, `zTXt`, `iTXt`, `tIME`, `eXIf`) und Daten nach JPEG-EOI, PNG-IEND oder dem RIFF-Block. Darstellungsrelevant bleiben ICC-Farbprofil, Gamma/Farbraum, Pixeldichte, Alphakanal, Animation und die **komprimierten Bilddaten selbst**. Bei einer Ausrichtung 2–8 wird aus dem EXIF nur ein minimales Ausrichtungs-Tag wieder eingesetzt, damit das nicht neu kodierte Original weiter aufrecht dargestellt werden kann. Urheber und Copyright liest die Vorbelegung (`UploadHandler`) vor der Bereinigung aus. Ist `strip_exif` aus, bleiben erhaltene Originale unverändert.

**Ausrichtung:** GD verwirft beim Kodieren alle Metadaten. Vor jedem Neukodieren, Skalieren und vor dem Erzeugen von WebP-, AVIF- und Vorschaubildern wendet `Media\ImageOrientation` die EXIF-Ausrichtung eines **JPEG** auf die Pixel an. `read()` prüft die JPEG-Signatur und nutzt `exif_read_data`, daher nur mit `ext-exif`; ohne Erweiterung oder bei Fehlern gilt Orientierung 1. `apply()` bildet alle acht Werte ab, einschließlich horizontaler/vertikaler Spiegelungen und der Drehungen; Werte 5–8 tauschen Breite und Höhe. Hochformat-Fotos erscheinen dadurch in allen neu kodierten Fassungen aufrecht und ihre Maximalmaße gelten nach der Korrektur. `ImageService`, `ImageProcessor` und `AvifDerivativeService` verwenden denselben Dienst. GD bzw. `exif_read_data` lesen in diesem Weg weder PNG-`eXIf` noch WebP-EXIF; dort kann nur das unbehandelte, erhaltene Original auf sein Ausrichtungs-Tag vertrauen.

**Farbprofil:** Nur die ohne Neukodierung bereinigten Originale behalten das ICC-Profil. GD schreibt keine Profile: Neu kodierte Originale (zweite Tabellenzeile) und alle Derivate (WebP, AVIF, Vorschaubilder) enthalten keins und werden als sRGB dargestellt; Bilder in einem größeren Farbraum (z. B. Display P3) können dort blasser wirken.

**Transparenz:** Vor dem Speichern setzt die Verarbeitung `imagesavealpha(true)`; der gemeinsame Neu-Kodierpfad deaktiviert zusätzlich `imagealphablending`. RGBA-PNGs wie Logos bleiben transparent, auch nach Drehen, Skalieren oder Bildersatz. Halbtransparente Pixel bleiben erhalten; Palettenbilder behalten ihren transparenten Index. Dasselbe Alpha-Setup wird beim WebP-/AVIF-Derivat angewendet.

### Nachträgliche Bildverarbeitung

Über die Jobs `start_media_processing_job` / `process_media_processing_job` / `cancel_media_processing_job` können bestehende Bilder nachträglich verarbeitet werden. Modi: `all`, `webp`, `thumbnails`. Der Job arbeitet in Schritten zu 5 Dateien, höchstens 1000 Kandidaten und überspringt Dateien über 1 MB. Fortschritt wird per AJAX abgefragt; ein Abbruch ist jederzeit möglich. Alle Vorschaubilder nach geänderten Größen neu erzeugen, mit Fortschritt und Fortsetzung im Cron, geht unter *Medien → Medien-Werkzeuge* ([MEDIA-TOOLS.md](MEDIA-TOOLS.md)); dort stehen auch die Schalter für Urheberangaben.

### Upload-Prüfung

1. Größe je Datei (`max_upload_size`). Ohne JavaScript zusätzlich Anzahl (≤ 20), Gesamtgröße (≤ 100 MB) und Dateinamenslänge (≤ 180) je Anfrage. Für Mitglieder-Uploads über `/api/upload` zusätzlich das Speicherkontingent je Mitglied (`Media\MemberUploadQuota`, Konstante `CMS_MEMBER_UPLOAD_QUOTA_MB` in `config/app.php`, Standard 200 MB, `0` = ohne Grenze; Prüfung und Ablage unter einer Sperre je Mitglied, seit 4.2.6). Bilder, die Mitglieder über ein WYSIWYG-Profilfeld einfügen (`/api/media`), liegen seit 4.3.1 öffentlich unter `editorjs/user-<id>/`; es gelten `member_uploads_enabled`, `member_max_upload_size` und `member_allowed_types`. Seit 4.3.6 zählen sie zum selben Kontingent: Belegt sind `member/user-<id>` und `editorjs/user-<id>` zusammen, sowohl bei `/api/upload` als auch bei `upload_image` und `fetch_image` (Bild per URL, mit der Größe der heruntergeladenen Datei); Prüfung und Ablage laufen unter derselben Sperre je Mitglied. Über dem Kontingent antwortet `/api/media` mit `success: 0`, `code: upload.member_quota_exceeded` und einer Meldung mit der Grenze.
2. Erweiterung gegen `allowed_types`; gefährliche Endungen (`php`, `php3`–`php5`, `phtml`, `phar`, `exe`, `com`, `bat`, `cmd`, `ps1`, `sh`, `pl`, `cgi`, `jar`, `msi`, `vbs`, `scr`, `dll`, `asp`, `aspx`, `jspx`) werden abgelehnt, solange `block_dangerous_types` aktiv ist.
3. MIME-Typ via `finfo` gegen die Erweiterung; Bilder werden bei `validate_image_content` dekodiert. Vorher prüft `Media\ImagePixelLimit` die Bildmaße im Dateikopf: Rasterbilder über 50 Megapixel werden abgelehnt (Schutz vor Dekompressionsbomben, Konstante `CMS_MAX_IMAGE_PIXELS` in `config/app.php`, mindestens 1 Megapixel, seit 4.2.6). Dieselbe Prüfung läuft in allen Bild-Ladern (`ImageProcessor`, `ImageService`, `MediaService`).
4. Dateiname bereinigen und eindeutig machen (bei JPEG, PNG, GIF und WebP gilt der Dateistamm als belegt, wenn im Ordner schon ein Bild eines dieser Formate mit gleichem Stamm liegt: `urlaub.jpg` neben `urlaub.webp` wird zu `urlaub-1.jpg`, weil die WebP-Begleitdatei sonst das vorhandene WebP-Original überschriebe; ohne `unique_filenames` wird der Upload abgelehnt), dann Bildverarbeitung (Metadaten entfernen und EXIF-Ausrichtung anwenden, siehe „Metadaten, Ausrichtung und Transparenz“; skalieren, WebP, Thumbnails).

### Editor.js-Uploads und Datumsordner

Editor.js-Bilder (Bildblock, Bild per URL, Beitragsbild), Editor.js-Dateianhänge und Theme-Logos laufen über `MediaService::uploadFileDetailed()`. Das Ergebnis enthält den tatsächlichen Ablagepfad (`path`), bei eingeschaltetem `organize_month_year` mit Datumsordner `JJJJ/MM/TT`, und die Größe nach dem Entfernen der Metadaten. Metadaten, WebP-/AVIF-Fassungen und Dateirechte werden auf diese Datei angewendet, und Editor.js speichert ihre URL. `uploadFile()` bleibt für Plugins erhalten und liefert weiter nur den Dateinamen.

Bis 4.3.5 baute `uploadFile()` den Pfad ohne Datumsordner neu zusammen: Die Datei lag unter `<ziel>/JJJJ/MM/TT/<name>`, behielt EXIF/GPS, bekam keine WebP-/AVIF-Fassung, und im Inhalt stand `<ziel>/<name>` (404, Größe 0). Betroffen sind nur Installationen mit eingeschaltetem `organize_month_year`. Die Reparatur `php cli.php media:repair-paths` ([CLI](../../core/CLI.md)) nutzt den Verwendungsindex (`media_usage`, vorher unter *Medien → Medien-Werkzeuge* neu aufbauen): Für jeden verwiesenen, fehlenden Pfad unter `editorjs/`, `articles/`, `pages/`, `hub-sites/`, `events/` und `theme-logos/` sucht sie genau eine gleichnamige Datei in einem Datumsordner darunter, verschiebt sie an den verwiesenen Pfad (Metadaten und erzeugte Fassungen ziehen mit) und holt Metadaten-Entfernung, WebP und AVIF nach. Inhalte werden nicht geändert. Mehrdeutige Fälle (mehrere Datumsordner) bleiben liegen und werden gemeldet. Ebenso bleibt eine Datei im Datumsordner liegen, die selbst oder mit einer ihrer erzeugten Fassungen im Verwendungsindex steht: Ab 4.3.6 speichern Uploads den Datumspfad, und bis 4.3.5 fügte die Bildauswahl ihn ebenfalls in Inhalte ein. Ein alter Verweis gleichen Namens (häufig bei Editor.js-Namen wie `image.png`) oder ein Verweis auf den Ordner eines anderen Kontos würde sonst diese Datei an sich ziehen und die richtige Stelle auf 404 setzen. Solche Fälle meldet die Reparatur als „im Datumsordner selbst verwendet“; den alten Verweis von Hand prüfen. `--dry-run` zeigt nur die Treffer. Ein erneuter Lauf verschiebt nichts mehr; mehrdeutige, selbst verwendete und fehlende Pfade werden erneut gemeldet.

### Auslieferung geschützter Dateien

`GET /media-file?path=<relativ>&disposition=inline|attachment` prüft Pfad (keine `..`, keine versteckten Segmente; die Ausnahme für alte elFinder-Vorschaubilder unter `.elfinder/.tmb/` ist seit 4.3.6 entfernt, ein verbliebener Ordner `uploads/.elfinder` erscheint in der Sicherheitsprüfung als Altbestand), Lesbarkeit und, für `member/user-<id>/…`, dass der angemeldete Benutzer Eigentümer oder Administrator ist. Der alte Endpunkt `/media-proxy.php` leitet weiter.

### Verwandte Dokumente

[README.md](README.md) · [../performance/PERFORMANCE.md](../performance/PERFORMANCE.md)

### Tests

Automatische Tests prüfen unter anderem alle acht EXIF-Orientierungen, den JPEG/PNG/WebP-Verlustfrei-Stripper, JPEG-only-EXIF-Lesen, ICC-/Ausrichtungserhalt, Pixelbytegleichheit, Uploadpfade und Alpha nach Neu-Kodierung, Skalierung, Rotation und Bildersatz.
