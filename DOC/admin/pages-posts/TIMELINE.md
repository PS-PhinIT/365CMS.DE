# 365CMS Projektdokumentation | Editor.js-Block „Zeitleiste“

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** veröffentlicht
> **Editor.js-Block:** „Zeitleiste“ (`timeline`) | **Service:** `CMS\Services\Timeline\TimelineBlock` | **Hooks:** `CMS\Services\FeatureHooks\TimelineHooks`

## English (summary)

The Editor.js block **"Zeitleiste"** (`timeline`) shows a chronology of up to **25 entries** per block in posts and pages. Each entry has a year and an optional month (or a custom label such as "Spring 2020"), a title, a text with inline formatting, an optional medium (image via upload or media library, or a video file), an optional "learn more" link, a milestone flag and an outlook flag (shows the year as "2030+" with an "Outlook" badge and a dashed, forward-looking style). Six layouts: vertical alternating (date on the opposite side of the line), vertical left-aligned, horizontal (interactive time axis with a detail panel), compact (résumé-style list with a date column and small thumbnails), cards (responsive grid with a date header and running number) and story (large magazine panels: image on one half, alternating sides, the year as a large outline that fills on hover). Hovering or focusing an entry highlights it: the other entries fade back, the marker pulses, the card lifts, the date becomes an accent pill and the image zooms. With JavaScript, vertical timelines fade in while scrolling and fill the line up to the middle of the viewport; the horizontal layout turns into tabs (mouse hover, focus, tap, arrow keys, Home/End). Without JavaScript the full content stays readable. Data is sanitized on save and render (`TimelineBlock::sanitize()`), markup uses classes only (CSP, no `style` attributes); `css/timeline.css` and `js/timeline.js` are only loaded on pages that render a timeline.

## Deutsch

### Einfügen

Im Beitrags- oder Seiteneditor über die Blockauswahl *Layout & Spezial → Zeitleiste*, über das **+**-Menü (`/` tippen) oder die Schnellleiste. Ein neuer Block startet mit einem Eintrag für das aktuelle Jahr.

### Einstellungen des Blocks

| Feld | Inhalt |
|---|---|
| Überschrift | optional, erscheint über der Zeitleiste und benennt sie für Screenreader |
| Darstellung | **Vertikal, abwechselnd** (Karten links/rechts der Linie, Datum groß auf der Gegenseite; mobil einspaltig), **Vertikal, linksbündig**, **Horizontal (Zeitachse)**, **Kompakt (Liste)**, **Kacheln (Raster)**, **Großformat (Story)**, siehe unten |
| Akzentfarbe | Theme-Farbe (Standard) oder Blau, Grün, Violett, Rot, Grau |

### Einträge (höchstens 25)

| Feld | Inhalt |
|---|---|
| Jahr / Monat | Jahr 1–9999, Monat optional; Anzeige z. B. „März 2019“ bzw. „2019“, im HTML als `<time datetime="2019-03">` |
| Eigene Bezeichnung | ersetzt die Anzeige von Jahr/Monat, z. B. „Frühjahr 2020“ oder „Heute“ |
| Meilenstein hervorheben | gefüllter Marker, Akzentrahmen und Kennzeichnung „Meilenstein“ |
| Als Ausblick (Zukunft) anzeigen | Blick nach vorn: das Jahr erscheint als „2030+“ (mit Monat „März 2030+“), dazu die Kennzeichnung „Ausblick“; Karte, Marker und Datum sind gestrichelt abgesetzt. Eine eigene Bezeichnung wird unverändert angezeigt. Mit „Meilenstein“ kombinierbar |
| Titel | reiner Text, bis 180 Zeichen |
| Text | Fett, kursiv, unterstrichen, Zeilenumbrüche (Enter); eingefügter Text wird ohne Formatierung übernommen |
| Medium | *Kein Medium*, *Bild* (Hochladen oder „Aus Mediathek“, URL, Alternativtext, Bildunterschrift) oder *Video* (Videodatei MP4, WebM, OGG oder MOV hochladen bzw. URL) |
| Link „Mehr erfahren“ | optional; externe Links öffnen in einem neuen Tab |

Einträge lassen sich auf- und zuklappen, verschieben (↑/↓), duplizieren und löschen. **Nach Datum sortieren** ordnet aufsteigend, ein zweiter Klick absteigend; Einträge ohne Jahr bleiben am Ende. **Vorschau anzeigen** rendert den Block mit dem Frontend-Renderer und den Frontend-Effekten.

### Die sechs Darstellungen

| Darstellung | Wofür | Aussehen |
|---|---|---|
| Vertikal, abwechselnd | Firmen- oder Projektgeschichte | Linie in der Mitte, Karten wechseln die Seite, Datum groß gegenüber |
| Vertikal, linksbündig | schmale Inhaltsbereiche | Linie links, Medium ab Tablet links neben dem Text |
| Horizontal (Zeitachse) | wenige Einträge auf einen Blick | Zeitachse mit Markern, darunter die Detailansicht des gewählten Eintrags |
| Kompakt (Liste) | viele Einträge, Lebenslauf, Changelog | Datumsspalte links, schmale Linie, Einträge ohne Kartenrahmen, Medium als Vorschaubild rechts; beim Überfahren hinterlegt |
| Kacheln (Raster) | Übersicht, Meilenstein-Galerie | Karten im Raster (je nach Breite 1–4 Spalten) mit Datumskopf und laufender Nummer, Bild oben; beim Überfahren füllt sich der Kopf in der Akzentfarbe |
| Großformat (Story) | wenige, bildstarke Einträge | Panel mit Bild auf der einen und Text auf der anderen Hälfte, jeder zweite Eintrag gespiegelt; die Jahreszahl steht groß als Kontur und füllt sich beim Überfahren (Meilensteine gefüllt) |

Meilenstein und Ausblick sind in allen Darstellungen gekennzeichnet; in den Kacheln erhält ein Ausblick einen schraffierten Datumskopf.

### Darstellung im Frontend

- **Überfahren oder Fokus:** Die übrigen Einträge treten zurück (nur Geräte mit Maus), der Marker pulsiert, die Karte hebt sich mit Akzentrahmen, das Datum wird zur Akzentfläche, das Bild zoomt.
- **Vertikal, Kompakt, Kacheln und Großformat mit JavaScript:** Einträge blenden beim Scrollen ein (abwechselnd von links und rechts), die Linie füllt sich bis zur Bildschirmmitte, durchlaufene Marker werden gefüllt.
- **Horizontal mit JavaScript:** Zeitachse mit Markern; Überfahren mit der Maus, Fokus oder Antippen zeigt den Eintrag in der Detailansicht (mit Medium links und Text rechts ab Tablet-Breite). Pfeiltasten, Pos1 und Ende wechseln den Eintrag, Vor/Zurück-Schaltflächen helfen auf Touch-Geräten. Laufende Videos pausieren beim Wechsel.
- **Ohne JavaScript:** vertikal die vollständige Liste, horizontal eine waagerecht scrollbare Kartenreihe.
- **Ausblick:** gestrichelte Karte mit leichtem Verlauf, hohler gestrichelter Marker (horizontal auch auf der Zeitachse) und Datum mit „+“.
- **Bewegung reduzieren** (`prefers-reduced-motion`) schaltet Animationen ab; beim Drucken erscheinen alle Einträge untereinander.

### Technik

| Teil | Datei |
|---|---|
| Sanitizer und Renderer | `CMS/core/Services/Timeline/TimelineBlock.php` (`sanitize()`, `render()`, Kontext `frontend`/`preview`) |
| Registrierung, Frontend-Assets | `CMS/core/Services/FeatureHooks/TimelineHooks.php` (EditorJsBlockRegistry; `css/timeline.css` im `<head>`, `js/timeline.js` in `body_end`, nur auf Seiten mit Zeitleiste) |
| Editor-Tool | `CMS/assets/js/editor-blocks/timeline-block.js`, Oberfläche `CMS/assets/css/timeline-editor.css` |
| Frontend | `CMS/assets/css/timeline.css`, `CMS/assets/js/timeline.js` (`window.CmsTimeline.init(element)`) |

Upload und Mediathek kommen aus dem Editor: Blöcke, die sich mit `media: true` an `window.CMS_EDITORJS_BLOCKS` anmelden, erhalten in `config` den Bild- und Datei-Upload (`imageUploader`, `fileUploader`) und die Mediathek-Auswahl (`openImageLibrary`) von `editor-init.js`.

Im Editor (seit 4.3.6): Ein Block kann in der Anmeldung eine Funktion `normalize` mitgeben (`window.CMS_EDITORJS_BLOCKS.push({ name, toolClass, normalize })`, auch als `definition.normalize`). `editor-init.js` ruft sie für gespeicherte Inhalte beim Laden und für Blöcke aus der Block-Zwischenablage auf, bevor das Tool die Daten sieht. Zeitleiste und Vorfallsanzeige bereinigen damit ihre Textfelder mit denselben Inline-Regeln wie Absätze (`window.CmsEditorSanitize.html()`); HTML wird nur in einem inerten Dokument geparst, sodass `onerror`- oder andere Ereignis-Attribute aus fremden Daten im Editor nicht ausgeführt werden.

Bereinigung: höchstens 25 Einträge; leere Einträge entfallen. Titel, Bezeichnungen, Alternativtexte und Bildunterschriften als reiner Text, der Text mit den Inline-Regeln des Editors (`EditorJsHtmlSanitizer::sanitizeInline()`), Medien nur aus `/uploads/…`, `/media-file?…` oder http(s), Videos nur als Videodatei, Links nur http(s), `mailto:`, `tel:` oder relativ. Die Ausgabe nutzt ausschließlich Klassen (CSP ohne `style`-Attribute).

Automatisierte Tests: Suite „editorjs-blocks“ des Testverzeichnisses (Bereinigung, Ausgabe, Registrierung).

[POSTS.md](POSTS.md) · [PAGES.md](PAGES.md) · [BLOCK-TEMPLATES.md](BLOCK-TEMPLATES.md) · [../../core/SERVICES.md](../../core/SERVICES.md)
