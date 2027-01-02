# 365CMS: Admin: Downloads

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable

## English (summary)

Downloads are managed under *Media → Downloads* (`/admin/downloads`, capability `manage_downloads`; `view_download_stats` alone shows the statistics). Files live in private storage and are delivered only through `/download/<slug>[/<version>]`. Posts and pages embed downloads with the Editor.js block “Download” (templates Compact, Card, Featured). Data of the former plugin cms-downloads is migrated automatically.

Since 4.5.2 the public page under `/downloads` (overview, categories, single pages) has its own switch under *Settings → Public downloads page*:

- **On, visible to everyone** is the default and works as before.
- **Signed-in users only** sends guests to the login and back. The access rule of each download still applies. The sitemap lists nothing.
- **Off** returns the same 404 for existing and missing entries. Menus, the sitemap, blocks and the Broken Link Checker no longer point to `/downloads`. Blocks in posts and pages keep working and load the file directly from `/download/<slug>`.

Links typed into content, hub sites or theme settings by hand stay as they are; the Broken Link Checker reports them.

Since 4.5.3 a download has a download image and up to 20 screenshots (section *Images*), and a category can have an image. Images come from the media library or are uploaded, with alternative texts and captions in German and English. The order is download image, category image, file type icon. Featured boxes, the single page and the share preview always use the image; cards and the overview only with *Images on cards* (off by default). Screenshots appear as a gallery on the single page. Images are visible to everyone, even for downloads restricted to members.

## Deutsch

### Bereiche

| Bereich | Adresse | Inhalt |
|---|---|---|
| Liste | `/admin/downloads` | Filter (Status, Kategorie, Zugriff, Dateityp), Suche, Sammelaktionen (Status, Kategorie, Zugriff, Papierkorb, Wiederherstellen, endgültig löschen); Spalten mit aktueller Version, Downloads gesamt / 30 Tage und Anzahl der Verwendungen |
| Neuer Download | `?action=new` | mit Datei, externem Link oder zunächst ohne Version |
| Bearbeiten | `?action=edit&id=<id>&section=…` | Abschnitte **Allgemein**, **Bilder**, **Versionen**, **Eigenschaften**, **Zugriff**, **Statistik**, **Verwendung**, **SEO**: jeder mit eigenem Formular |
| Statistik | `?tab=stats` | Abrufe 30/90/365 Tage als Balken, Top-Downloads, Quellseiten, CSV-Export (`?export=csv&period=…[&id=…]`, Zellen mit Formelschutz über `CsvExchange::sanitizeCell()`) |
| Kategorien | `?tab=categories` | Anlegen, Bearbeiten, Ausblenden, Löschen, Kategoriebild |
| GitHub | `?tab=connections` | Kategorien mit Repositorys bei GitHub verbinden und abgleichen (4.5.3), siehe [DOWNLOADS-GITHUB.md](DOWNLOADS-GITHUB.md) |
| Einstellungen | `?tab=settings` | Öffentliche Download-Seite (Schalter, Sichtbarkeit), Standard-Template, Bilder auf Karten, Archivseite, Menüpunkt, erlaubte Dateitypen, Höchstgröße, Speicherbereich, Standard-Zugriff, externe Domains, Grenzwert, Zählregeln, Aufbewahrung, Eigenschaftsfelder |

### Versionen

Jeder Download hat genau eine aktuelle Version (eindeutiger Index). SHA-256 und Größe berechnet der Server beim Hochladen. Eine Version ist entweder eine Datei im privaten Speicher oder ein externer Link. Die aktuelle Version lässt sich nicht löschen; ältere Versionen bleiben über `/download/<slug>/<version>` erreichbar, solange sie existieren.

### Bilder (seit 4.5.3)

Im Abschnitt *Bilder* bekommt ein Download ein Download-Bild und bis zu 20 Screenshots, in den Kategorien jede Kategorie ein Kategoriebild. Du wählst aus der Medienverwaltung (Recht `media.view`) oder lädst hoch (Recht `media.upload`). Möglich sind JPEG, PNG, GIF, WebP und AVIF; die Art erkennt das CMS am Inhalt, Angaben der Kamera entfernt es. Hochgeladene Bilder liegen in der Medienverwaltung unter `download-bilder`. Bilder von fremden Servern zeigt die Website nicht, der Editor weist darauf hin. PHP nimmt je Formular höchstens `max_file_uploads` Dateien an (Vorgabe 20, Download-Bild und Screenshots zusammen); sind es mehr, speichert der Editor nichts und nennt den Grund, ohne JavaScript steht der Hinweis nach dem Speichern. Weist der Server das Formular ab, bleiben Texte und Reihenfolge stehen, nur die Dateien wählst Du neu.

**Bilder kann jeder sehen, auch bei Downloads nur für Mitglieder.** Lade nichts hoch, was vertraulich ist.

| Stelle | Bild |
|---|---|
| Hervorgehoben, Einzelseite, Teilen-Vorschau (`og:image`) | Download-Bild, sonst Kategoriebild, sonst Symbol (Vorschau: Standardbild der Website) |
| Karte, Übersicht, Kategorieseite | ebenso, aber nur mit *Einstellungen → Bilder auf Karten* (ab Werk aus), sonst das Symbol |
| Kompakt, Schaltfläche | nie |

- **Texte:** Alternativtext je Sprache, bei Screenshots auch eine Bildunterschrift. Fehlt der englische Text, steht auf der englischen Seite der deutsche, mit `lang="de"`. Ein fehlender Alternativtext ist ein Hinweis im Editor und verhindert nichts; *Nur Schmuck* schaltet ihn ab. Ein Kategoriebild hat immer `alt=""`.
- **Reihenfolge:** über die Pfeile oder die Nummer. Steht eine Nummer zweimal da, steht das nach oben geschobene Bild vor dem bisherigen.
- **Galerie:** Die Einzelseite zeigt die Screenshots als Galerie mit PhotoSwipe, getrennt vom Download-Bild und von den Bildern der Beschreibung. Ohne JavaScript oder mit ausgeschaltetem PhotoSwipe öffnet jede Vorschau das große Bild.
- **Medienverwaltung:** „Verwendet in“ nennt Download-Bild, Screenshots und Kategoriebild. Ein verwendetes Bild lässt sich dort wie jedes andere nicht umbenennen. Nach *Ersetzen* zeigt die Website das neue Bild, die Umstellung auf WebP zieht die Verweise nach.
- **Löschen:** Wird ein Download oder eine Kategorie gelöscht, bleiben die Dateien in der Medienverwaltung.

Im Code: `Downloads\DownloadImageService`. `adoptLocalFile()` übernimmt ein geprüftes Bild aus einer lokalen Datei (höchstens 10 MB) als Download-Bild oder Screenshot. Die Website fragt Screenshots und Kategoriebilder erst ab, wenn es einmal welche gab (Option `downloads_images_used`).

### Eigene Felder und Sprachen

Gilt eine Feldgruppe für Downloads, steht im Abschnitt *Allgemein* die Karte *Eigene Felder* ([CUSTOM-FIELDS.md](../pages-posts/CUSTOM-FIELDS.md)); die Einzelseite gibt öffentliche Felder unter der Beschreibung aus, bei Besuchern ohne Zugriff auf den Download nicht. Übersetzungen entstehen unter *Werkzeuge → Übersetzungen* ([TRANSLATIONS.md](../pages-posts/TRANSLATIONS.md)).

### Zugriff

`public`, `logged_in`, `roles` (gewählte Rollen) oder `member` (aktive Mitgliedschaft, optional bestimmte Pakete). Besucher ohne Zugriff sehen in Block und Einzelseite ein Schloss und einen Hinweis, nie eine Datei-Adresse; die Auslieferung leitet zur Anmeldung um bzw. antwortet mit 403. Wer `manage_downloads` hat, hat immer Zugriff. Wird ein Paket deaktiviert oder gelöscht, bleibt die Beschränkung bestehen; der Editor zeigt es weiter angehakt mit „(deaktiviert)“ bzw. „(nicht vorhanden)“, bis Du es selbst abwählst (seit 4.4.6). Ohne Auswahl genügt jede aktive Mitgliedschaft. Filter: `cms_download_access`.

### Öffentliche Download-Seite (seit 4.5.2)

Unter *Einstellungen → Öffentliche Download-Seite* schaltest Du Übersicht, Kategorien und Einzelseiten unter `/downloads` ein oder aus. `/download/<slug>` liefert in jedem Fall weiter aus, nach der Zugriffsregel des Downloads.

| Einstellung | Übersicht, Kategorien, Einzelseiten | Menü, Sitemap | Block in Beiträgen und Seiten |
|---|---|---|---|
| an, *Alle* (Vorgabe) | für alle sichtbar | enthalten | Links „Alle Versionen“, „Änderungsprotokoll“ und „Ältere Versionen“ führen zur Einzelseite |
| an, *Nur Angemeldete* | Gäste melden sich an und kehren zurück; danach gilt die Regel des einzelnen Downloads | im Menü ja, in der Sitemap nichts | wie oben |
| aus | 404, gleich für vorhandene und fehlende Einträge, auch für Administratoren | nichts | lädt direkt, ohne Links zur Einzelseite |

Ist die Seite ausgeschaltet, gilt außerdem:

- Menüpunkte mit einem Ziel unter `/downloads` erscheinen nicht, Unterpunkte mit anderem Ziel rücken nach. Das gespeicherte Menü bleibt unverändert und ist nach dem Einschalten wieder vollständig.
- Weiterleitungen auf eine Adresse unter `/downloads` ruhen. Die frühere Plugin-Adresse `/downloads/file/<slug>` führt weiter zur Datei.
- Nach einer Anmeldung für einen geschützten Download geht es direkt zur Datei.
- Von Hand eingetragene Links in Texten, Hub-Sites und Theme-Einstellungen bleiben stehen. Der Broken Link Checker meldet sie und schlägt, wenn möglich, die Datei vor.

Beim Umschalten leert das CMS den Seiten- und Objektcache, die gespeicherten Feeds und die Sitemaps. Browser von Gästen können eine Seite noch zeigen, bis die eingestellte HTML-Cache-Dauer abgelaufen ist. Im Code: `Downloads\DownloadPage`, Hook `cms_download_page_changed`.

### Auslieferung und Zählung

- Nur über `/download/<slug>[/<version>]`: realpath-geprüft aus dem privaten Speicher, `Content-Disposition: attachment`, Range (206), `X-Robots-Tag: noindex`. Die frühere Plugin-Adresse `/downloads/file/<slug>` leitet per 301 um.
- Externe Ziele: optional Hinweisseite mit 15 Minuten gültigem, signiertem Link; Domains lassen sich einschränken.
- Gezählt wird ohne Personendaten: keine IP, Bot-Filter, Zusammenfassen wiederholter Abrufe über einen Schlüssel-Hash (nach 24 h gelöscht), Quellseite nur als signierter Typ/ID-Parameter aus dem Block. Rohzeilen werden täglich zu Tageswerten verdichtet; die Aufbewahrungsregel `downloads.events` löscht sie nach der eingestellten Frist (*Löschfristen*).

Seit 4.4.6 stehen veröffentlichte, für alle freigegebene Downloads ohne `noindex` samt Übersicht in der Sitemap (`plugins.xml`).

### Editor.js-Block „Download“

Im Beitrags- und Seiteneditor einfügen über **+ Block hinzufügen**, die Schnellleiste (Gruppe *Medien*), das „+“ zwischen zwei Blöcken oder das „+“-Menü von Editor.js (dort am Ende der Liste; Filter „Download“). Tab **Aus Downloads wählen** (Suche, Kategorie, Dateityp, Zugriff; Mehrfachauswahl nur im Template Kompakt) oder **Hochladen** (Recht `upload_downloads`): legt aus Datei, Titel, Kurzbeschreibung, Kategorie und Version einen vollständigen Download an und füllt die Eigenschaftsfelder aus *Downloads → Einstellungen*. Mit `manage_downloads` lassen sich dabei über **+ Neue Eigenschaft** weitere Eigenschaftsfelder anlegen (Bezeichnung, Typ, Wert; Auswahlfelder nur in den Einstellungen), sie stehen danach allen Downloads zur Verfügung. Version „immer aktuell“ oder fest (bei Downloads aus GitHub sind nur Releases fest; ein früher gewählter Stand folgt dem heutigen, der Editor zeigt das an), Button-Text, Template (vier Layouts), Sichtbarkeit der Angaben und der Eigenschaften (Block-Menü). Gespeichert werden nur Referenzen und Anzeigeoptionen. Die Vorschau rendert der Server mit denselben Templates wie das Frontend. Nicht verfügbare Downloads (Entwurf, archiviert, Papierkorb, ohne Version) blendet das Frontend aus; der Editor zeigt einen Hinweis, die Veröffentlichungs-Checkliste meldet sie.

### Downloads aus GitHub auf der Website (seit 4.5.3)

Verbundene Downloads zeigen in Übersicht, Einzelseite und den Layouts Kompakt, Karte und Hervorgehoben „Quelle: GitHub, {Repository}“ mit einem normalen Link ohne `nofollow`. Statt „Link“ steht dort die Art: Ordner, Projekt oder die Endung der Datei. „Neu“ entfällt, stattdessen steht „Aktualisiert am“ mit dem Datum der Version. Das Layout Schaltfläche bleibt ohne Quelle.

- Die Quelle erscheint nur, solange die gezeigte Version in das verbundene Repository führt. Setzt du einen anderen Link, steht dort wieder „Link“.
- Bei geschützten Downloads sehen nur Besucher mit Zugriff Name und Link der Quelle. Für alle anderen ersetzt das CMS in den Änderungen der Versionen Adressen bei GitHub und den Namen des Repositorys durch „…“. Titel, Kurztext und Beschreibung ändert es nicht.
- Ist die Download-Seite ausgeschaltet, zeigt der Block Bild und Quelle ohne Link zur Einzelseite.
- Strukturierte Daten nennen die Quelle als `isBasedOn`, auch nur mit Zugriff.
- Seitenaufrufe fragen GitHub nie ab. Die Herkunft kommt je Seite oder Block in einer Abfrage der Datenbank, und erst, wenn es auf der Website einmal eine Verbindung gab (Option `downloads_sources_used`).

### Templates und Theme-Overrides

| Template | Core-Partial | Theme-Override |
|---|---|---|
| Kompakt | `CMS/views/partials/download/compact.php` | `themes/<slug>/partials/download/compact.php` |
| Karte | `CMS/views/partials/download/card.php` | `themes/<slug>/partials/download/card.php` |
| Hervorgehoben | `CMS/views/partials/download/featured.php` | `themes/<slug>/partials/download/featured.php` |
| Schaltfläche (nur Button mit Dateiname und Größe, für Fließtext) | `CMS/views/partials/download/button.php` | `themes/<slug>/partials/download/button.php` |
| Archiv, Einzelseite, Hinweisseite | `CMS/views/downloads/{archive,single,external}.php` | `themes/<slug>/downloads/<name>.php` |

Partials erhalten `$downloads`, `$download` (View-Modell aus `DownloadRenderer::viewModel()`), `$options`, `$template` und `$mode`. Seit 4.5.2 sagt `has_page`, ob es die Einzelseite gibt; ohne sie enthält `single_url` die Adresse der Datei (bei gesperrten Downloads nichts) und `category_url` ist leer. Seit 4.5.3 kommen dazu: `image_url` (Bild nach der Rangfolge), `image_alt`, `image_alt_lang` (Sprache, wenn der Text aus der anderen Sprache stammt), `show_image` (Bild auf Karten zeigen) und auf der Einzelseite `screenshots`. `cover_url` bleibt das eigene Bild des Downloads. `source` (`name` und `url` der Quelle bei GitHub, sonst `null`) und `date_text` (Datum oder „Aktualisiert am …“) gelten für Downloads aus GitHub; bei ihnen nennt `ext_label` die Art, `ext` bleibt `link`. Die Zeile „Quelle“ liefert `DownloadRenderer::sourceLine($download)`. Eigene Vorlagen laufen unverändert weiter; sie zeigen die Galerie mit `DownloadRenderer::gallery($download['screenshots'])` und das Bild einer Karte samt Symbol als Ersatz mit `DownloadRenderer::thumbnail($download)`. Stile: `assets/css/downloads.css` (Design-Tokens des Themes).

### Übernahme aus cms-downloads

`PluginMigration\DownloadsPluginMigrator` übernimmt Kategorien, Downloads (je eine aktuelle Version mit SHA-256, Zähler als Basiswert), den Plugin-Typ als Schlagwort und die Einstellungen, idempotent über `legacy_id`. Öffentliche Dateien bleiben unter `uploads/downloads/`; Dateien von Downloads mit Anmeldepflicht werden in den privaten Speicher verschoben. Danach wird das Plugin deaktiviert und `/admin/plugins/cms-downloads/…` leitet auf `/admin/downloads` um.

### Verwandte Dokumente

[MEDIA.md](MEDIA.md) · [../../core/SERVICES.md](../../core/SERVICES.md) · [../../core/CONTENT-TYPE-PROVIDERS.md](../../core/CONTENT-TYPE-PROVIDERS.md) · [../../INSTALLATION.md](../../INSTALLATION.md)
