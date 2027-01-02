# Editor.js

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **English summary:** Editor.js is the block editor for content editing in 365CMS, including the custom block tools. Details in German below.

## Kurzbeschreibung

`Editor.js` ist der blockbasierte Editor für moderne Inhaltsbearbeitung in 365CMS.

## Quellordner

- Originalquelle: offizieller Build `dist/editorjs.umd.js` aus npm `@editorjs/editorjs@2.31.7` (das Quellarchiv `editor.js-2.31.7.zip` liegt nur im privaten Asset-Repository `CMS_ASSETS/` und enthält kein `dist/`)
- Runtime-Ziel: `CMS/assets/editorjs/editorjs.umd.js`

## Verwendung in 365CMS

- Asset-Management in `CMS/core/Services/EditorJsService.php` und `CMS/core/Services/EditorJs/EditorJsAssetService.php`
- Rendering in `CMS/core/Services/EditorJsRenderer.php`
- Editoren: Seiten, Beiträge, Hub-Sites, Wissensdatenbank, EditorJS Block Vorlagen und seit 4.2.17 die Rechtstexte unter *Einstellungen → Rechtstexte* (seit 4.2.22 mit denselben Blöcken wie Seiten)
- Ausgabe über Theme-/Frontend-Integration

## Verfügbare Tools

- Aktive Page/Post-Basis-Tools: `paragraph`, `header`, `list` (inkl. `checklist`-Style), `image`, `quote`, `code`, `table`, `delimiter` mit `line`/`dash`/`star`-Varianten und `spacer` mit `10px`, `15px`, `25px`, `40px`, `60px`, `75px`, `100px`, `150px` und `200px` in der Auswahl.
- Zusätzlich aktivierte lokale Erweiterungen: `embed`, `linkTool`, `attaches`, `warning`, `alert`, `raw`, `accordion`, `imageGallery`, `mediaText` sowie Inline-Tools `inlineCode`, `underline`, `strikethrough`, `cmsLink` (Link-Eigenschaften, seit 4.3.5 statt `hyperlink`), `marker`, `spoiler`, `textColor`.
- Produktive Editor-Plugins: `editorjs-undo` für Undo/Redo inkl. Toolbar-Buttons und `editorjs-drag-drop` für Block-Reordering per Drag&Drop. Beide werden lokal als UMD-Dateien geladen und defensiv initialisiert.
- Der Admin-Editor bietet eine WordPress/Gutenberg-ähnlichere Oberfläche: Commandbar mit Block-Inserter, Undo/Redo, Breitenmodus und gruppierte Blockkarten für Text, Medien sowie Layout/Spezialblöcke. Aktive Blocktools sind in der Page/Post-GUI und im generischen `EditorJsAssetService` als Schnellwerkzeuge erreichbar; optionale Inline-Erweiterungen liegen in der Textformatierungsbubble bzw. in den nativen EditorJS-Tune-Menüs.
- Hinweis-/Warnboxen werden seit `3.0.15` über das lokale `CmsWarningTool` gerendert: Titel und Inhalt sind contenteditable, unterstützen sichere Inline-Formatierungen und können als `Info`, `Warnung`, `Erfolg` oder `Kritisch` gespeichert werden.
- Nachtrag 19.05.2026: Die lokale Tool-Schicht unterstützt Read-only-Kontexte defensiver, sodass Vorschau- und geschützte Ansichten nicht mehr von editierbaren UI-Annahmen abhängen.
- Der Core wird bytegleich aus dem offiziellen 2.31.7-Build in `CMS/assets/editorjs/editorjs.umd.js` bereitgestellt. Der bisherige 2.31.6-Core war ebenfalls unverändert; lokale 365CMS-Anpassungen stecken ausschließlich in den Plugin-Bundles (z. B. lokal gebautes `delimiter.umd.js`) und in `CMS/assets/js/editor-init.js`, die vom Core-Update unberührt bleiben.
- Die Page/Post-Tools werden als lokale UMD-Dateien aus `CMS/assets/editorjs/` geladen: Core, Basis-Tools und stabile Erweiterungen werden deterministisch vor `CMS/assets/js/editor-init.js` eingebunden.
- `CMS/assets/js/editor-init.js` ist nur noch die 365CMS-Factory/Normalizer-Schicht: Sie verdrahtet die UMD-Globals (`Paragraph`, `Header`, `EditorjsList`, `ImageTool`, `Quote`, `CodeTool`, `Table`, `Delimiter`, `Embed`, `LinkTool`, `AttachesTool`, `Warning`, `RawTool`, `Accordion`/`AccordionBlock`, `CmsImageGalleryTool`, `InlineCode`, `Underline`, `Strikethrough`, `CmsLinkInlineTool`, `TgSpoilerEditorJS`, `ColorPlugin`) sowie lokale Factory-Tools wie `CmsMarkerTool` und die Plugin-Globals (`Undo`, `DragDrop`) mit Upload-, Save-, History- und Legacy-Datenkompatibilität.
- `link.umd.js` ist lokal gebaut (Basis `@editorjs/link` ≈ 2.6.2, keinem npm-Build exakt zuzuordnen; Quelle und Build-Weg liegen nicht im Repository). Prüfbar ist nur die ausgelieferte Datei: 30 601 Bytes, SHA-256 `1a373ccc1789178fe0c3a8629f5407ffecadf8687f5234b0d2151ee350527dcf`. Ein automatischer Test vergleicht die Datei mit diesem Wert; wer sie ändert, trägt hier den neuen Wert ein.
- `link.umd.js`, `image.umd.js` und `attaches.umd.js` sind gegenüber dem npm-Build lokal angepasst: Der mitgebündelte `@codexteam/ajax`-Shim ermittelt das globale Objekt über `globalThis` statt `new Function("return this")`, und der `setImmediate`-Polyfill führt keine String-Callbacks mehr aus. Damit laufen sie unter der Produktiv-CSP (kein `unsafe-eval`, Trusted Types) ohne `securitypolicyviolation`. Beim Aktualisieren eines dieser Pakete die Anpassung erneut anwenden; die automatischen CSP-Tests schlagen sonst fehl.
- Plugin-Registrierung ist defensiv: optionale Tools werden nur aktiviert, wenn ihr lokales UMD-Global tatsächlich vorhanden ist. Dadurch gibt es keine toten Toolbar-Buttons und keine parallelen Modul-/Eval-Loader.

## Core-Blöcke aus der `EditorJsBlockRegistry`

Neben den Upstream-Tools bringt der Core eigene Blöcke mit. Jeder Block registriert in `CMS\Services\EditorJs\EditorJsBlockRegistry` einen Typ, eine Bezeichnung, ein Tool-Skript unter `CMS/assets/js/editor-blocks/`, einen Sanitizer und einen Renderer; `EditorJsSanitizer::isAllowedType()` lässt registrierte Typen zu. `EditorJsAssetService` lädt bei registrierten Blöcken zuerst `js/editor-blocks/block-preview.js` (Server-Vorschau `window.CMSBlockPreview`), dann die Tool-Skripte und danach `js/editor-init.js`.

| Typ | Bezeichnung | Server | Tool-Skript | Frontend-Assets |
|---|---|---|---|---|
| `download` | Download | `Downloads\DownloadRenderer` (`DownloadHooks`) | `download-block.js` | `css/downloads.css` |
| `form` | Formular | `Forms\FormBlock` (`FormHooks`) | `form-block.js` | `css/forms-public.css`, `js/forms-public.js` |
| `reusableBlock` | Vorlagen | `ReusableBlocks\ReusableBlock` (`ReusableBlockHooks`) | `reusable-block.js` | Blöcke der Vorlage |
| `video` | Video (seit 4.4.0) | `Video\VideoBlock` (`VideoHooks`) | `video-block.js` | `css/editorjs-content.css`, `js/cms-embed-consent.js` |
| `timeline` | Zeitleiste (seit 4.2.21) | `Timeline\TimelineBlock` (`TimelineHooks`) | `timeline-block.js`, lädt `css/timeline-editor.css` | `css/timeline.css`, `js/timeline.js` |
| `incidents` | Vorfallsanzeige (seit 4.2.23) | `Incident\IncidentBlock` (`IncidentHooks`) | `incident-block.js`, lädt `css/incidents-editor.css` | `css/incidents.css`, `js/incidents.js` |

- **Zeitleiste:** bis 25 Einträge mit Jahr, Monat oder eigener Bezeichnung, Titel, formatiertem Text, Bild oder Video, Link, Meilenstein und Option „Ausblick“; sechs Darstellungen (abwechselnd, linksbündig, horizontal, kompakt, Kacheln, Großformat). Bedienung: [../../admin/pages-posts/TIMELINE.md](../../admin/pages-posts/TIMELINE.md).
- **Vorfallsanzeige:** Zeitstrahl für Ausfälle, Beeinträchtigungen, Sicherheitsvorfälle und -lücken, Datenschutzvorfälle, Wartungen, Updates und Ankündigungen eines Anbieters (Cloud, On-Premises, hybrid). Bis 50 Vorfälle je Block, je Vorfall bis 20 Dienste, 20 CVE-Kennungen, 6 Links und 20 Statusmeldungen; Darstellungen Zeitstrahl, Kompakt, Kacheln; Zeitzone MEZ/MESZ oder UTC; optionale Filterleiste im Frontend. Bedienung: [../../admin/pages-posts/INCIDENTS.md](../../admin/pages-posts/INCIDENTS.md).
- `timeline.css`/`timeline.js` und `incidents.css`/`incidents.js` lädt der Core nur auf Seiten, die den Block ausgeben; die Editor-Vorschau nutzt dieselben Dateien. Fehlt ein Tool-Skript (unvollständiges Deployment), rendert der Block gespeicherte Inhalte weiter.
- Der Server bereinigt die Blockdaten beim Speichern und beim Ausgeben; die Ausgabe nutzt nur Klassen und `data-*`-Attribute, keine `style`-Attribute (CSP).

## WordPress-like Block-/Blockly-Verhalten

Der Admin-Editor ist als redaktioneller Block-Canvas konzipiert, nicht als technischer JSON-Editor. Das Verhalten orientiert sich an Gutenberg-/WordPress-Mustern, bleibt aber vollständig EditorJS-basiert:

- **Block-Inserter:** Blöcke werden über gruppierte Karten eingefügt (`Text`, `Medien`, `Layout`, `Spezial`) statt über eine lange technische Tool-Liste.
- **Commandbar:** Häufige Aktionen wie Einfügen, Undo/Redo und Breitenmodus sind direkt oberhalb des Canvas erreichbar.
- **Drag & Drop:** `editorjs-drag-drop` übernimmt Block-Reordering; der Save-Pfad bleibt bei strukturierter EditorJS-JSON-Ausgabe.
- **Undo/Redo:** `editorjs-undo` ergänzt die gewohnte Redaktionskorrektur ohne zusätzliche Serverzustände.
- **Breitenmodus und Canvas-Typografie:** Der Editor kann kompakter oder breiter wirken und übernimmt relevante Theme-Typografie für eine näher am Frontend liegende Bearbeitungsansicht.
- **Read-only-fähige Tools:** Vorschau- und geschützte Kontexte initialisieren Tools defensiv, damit reine Ansichten nicht durch editierbare UI-Annahmen brechen.

Damit entsteht ein WordPress-ähnliches Blockgefühl, während Sanitizer, Renderer und Theme-CSS weiterhin den sicheren 365CMS-Datenvertrag erzwingen.

## Save-/Render-/Sanitizer-Vertrag

- Neue und bestehende Blöcke werden serverseitig über `EditorJsSanitizer` validiert/sanitized; unbekannte oder ungültige Typen werden verworfen.
- Das Frontend rendert über `EditorJsRenderer` typ-spezifisch und sanitizt Inline-/Raw-Inhalte erneut.
- Nachtrag 25.05.2026: `EditorJsSanitizer` normalisiert Spacer-Höhen aus Presets und Pixelwerten in einen begrenzten Bereich bis `200px`; `10px`, `150px` und `200px` sind explizit im Client, Sanitizer und Public-Renderer erlaubt. Ungültige Werte fallen auf sichere Defaults zurück.
- Spacer-Blöcke werden im Public-HTML mit kontrolliertem `data-height`, `role="presentation"` und `aria-hidden="true"` ausgegeben; der zentrale Purifier erlaubt diese Attribute, damit Themes die gespeicherte Höhe per CSS-Fallback sichtbar abbilden können.
- Das globale Public-Stylesheet `CMS/assets/css/editorjs-content.css` lädt im Frontend seit `3.0.21` nicht mehr render-blockierend: `CMS/core/Bootstrap.php` injiziert einen kleinen Inline-Basisstil für Blöcke, Medien, Tabellen und Spacer und lädt die vollständige CSS anschließend per `preload`/`onload` mit `noscript`-Fallback nach.
- Seit 4.3.6 nur noch auf Seiten, die Editor.js-Inhalt ausgeben (Einzelbeitrag, Seite, Hub-Seite …), nicht mehr auf Startseite, Blogliste, Archiven, Suche oder Sitemap. Beitrag, Seite, Knowledgebase-Eintrag und Autorenprofil rendern ihren Inhalt vor dem `<head>`, sodass Datei und kritische Inline-Regeln (`<style id="cms-editorjs-critical-css">`) im Kopf stehen. Wird Inhalt erst nach dem `<head>` gerendert (eigene Vorlagen), setzt der Core beides am Seitenende (`body_end`) nach. Themes, die Editor.js-Markup selbst ausgeben, erzwingen die Datei mit dem Filter `cms_editorjs_content_styles` (`true`).
- Bilder im Inhalt: Den Vorrang (`loading="eager" fetchpriority="high"`) bekommen die ersten `perf_lazy_loading_eager_images` Bilder des Inhalts (Standard 1). Zeigt das Theme `cms-default` ein Beitrags- oder Seitenbild als Hero, lädt es alle Inhaltsbilder verzögert (`EditorJsRenderer::withoutEagerImages()` in `blog-single.php` und `page.php`), damit nur ein Bild je Seite Vorrang hat.
- Stylesheet nur bei Editor-Inhalt (4.3.6): `editorjs-content.css` und die kritischen Regeln stehen nur auf Seiten, die Editor-Inhalt rendern (`EditorJsRenderer::hasRenderedContent()`). Wer Editor.js nur rendert, um Text daraus zu gewinnen (Auszüge auf Karten, Meta-Beschreibungen), ruft den Renderer in `EditorJsRenderer::withoutContentMark(fn () => …)` auf; so wie `meridian_excerpt()` in `cms-default`. Sonst bänden Startseite, Blogliste und Archive das Stylesheet ein.
- Themes, die eigene Rich-Content-Abstände setzen, müssen `.editorjs-spacer[data-height]` aus generischen Absatz-/Block-Margins ausnehmen und die Höhe explizit über `height`/`min-height` oder eine CSS-Variable respektieren.
- Bild- und Galerieblöcke behalten Darstellungsoptionen wie Ausrichtung, Größe, Skalierungsmodus, Maxhöhe, Rahmen, Hintergrund, Rundung und Schatten über normalisierte Datenattribute, damit Themes gezielt stylen können, ohne unsichere HTML-Fragmente zu übernehmen.
- Hinweis-/Warnboxen speichern `variant`, `title` und `message`; Titel und Nachricht laufen durch denselben Inline-Sanitizer wie Textblöcke, sodass erlaubte Markups wie `<strong>`, `<em>`, `<u>`, `<code>`, sichere Links und Spoiler erhalten bleiben.
- Delimiter-Blöcke speichern nur erlaubte Stilwerte (`line`, `dash`, `star`) sowie begrenzte Linienbreiten/-stärken; Link- und Strikethrough-Inline-Markups werden client- und serverseitig auf sichere Tags, `href`-Schemata sowie `target`/`rel`-Tokens reduziert.
- Legacy-Inhalte (JSON-String, HTML-Fallback, Plaintext) werden clientseitig in `editor-init.js` rückwärtskompatibel in Blockdaten normalisiert.
- Bild-Uploads laufen weiterhin über den bestehenden `/api/media?action=upload_image`-Flow inkl. CSRF-Header; normale Bildblöcke können zusätzlich die vorhandene Mediathek-Auswahl (`list_images`) nutzen und übernehmen URL sowie vorhandene Caption/Alt-Beschreibung in die Vorschau. Reine Dateinamen werden nicht mehr als sichtbare Caption/Alt-Text vorbelegt.
- Page-/Post-Uploads reichen den Editor-Kontext (`content_type`, Slug-/Titel-Fallbacks, `draft_key`) an `/api/media` weiter, damit Bilder direkt in `uploads/articles/...`, `uploads/pages/...` oder temporäre Draft-Ordner einsortiert werden.
- Die lokalen 365CMS-Tools definieren ergänzende Editor.js-Client-Sanitizer, Paste-Substitutionen für Bilder/Bild-URLs sowie Read-only-Support; serverseitige Validierung bleibt verbindlich.
- Die lokale Galerie unterstützt Mehrfachupload, Mediathek-Auswahl, Caption-Pflege, stabile Bilddaten-Normalisierung und Sortierung per `Hoch`/`Runter`, ohne zusätzliche SortableJS-Abhängigkeit. Beim Admin-Reload dedupliziert der Client parallel vorhandene `images`-/`urls`-Legacy-Felder nach URL, damit Galeriebilder nach erneutem Speichern nicht anwachsen.
- Medienblock-Eigenschaften für `image`, `imageGallery` und `mediaText` werden im Admin als dezente linke Properties-Leiste gerendert. Sie liegen dadurch nicht mehr als Overlay über Bildvorschau oder Textfläche und bleiben auf mobilen Viewports gestapelt bedienbar.
- **Alternativtext (4.5.4):** `image` und `carousel` haben ein eigenes Feld `alt` (reiner Text, höchstens 500 Zeichen, gleiche Grenze in `EditorJsSanitizer::ALT_MAX_LENGTH` und `IMAGE_ALT_MAX_LENGTH`). Gespeichert wird es nur mit Inhalt. Ohne Angabe gilt beim Bild wie bisher die Bildunterschrift, beim Karussell `alt=""`. Wählst du ein anderes Bild, leert sich das Feld. Bei Bildern aus HTML oder WordPress-Blöcken bleibt `alt` die Bildunterschrift. Ein Absatz mit Bildern aus solchem HTML wird als HTML-Block ausgegeben (`EditorJsContentNormalizer`), mit Text und Links in ihrer Reihenfolge und dem Filter für HTML-Blöcke; gespeicherte Inhalte ändern sich dadurch nicht. Das Karussell zeigt der Editor seitdem mit seinen Bildern (`CmsCarouselTool`, nicht in der Blockauswahl); bearbeitbar sind nur die Alternativtexte.
- `mediaText`/Text+Bild-Blöcke bieten eine Option „Dezenter Rahmen“. Aktivierte Rahmen werden mit 1px Kontur, maximal 2px Rundung und konsistentem 10px Abstand oben/unten im Admin und Public-Renderer ausgegeben.
- `mediaText`/Text+Bild-Blöcke unterstützen zusätzlich eine optionale Überschrift sowie getrennte Abstände oberhalb und unterhalb des Blocks. Die optionale Überschrift wird semantisch als H4 gerendert und nutzt in Admin-Vorschau sowie Public-Ausgabe den H4-Maßstab. Ist „Dezenter Rahmen“ aktiv, wird sie als angedocktes Band am oberen Rahmen gerendert.
- Bildskalierungs-Nachtrag 25.05.2026: Normale Bildblöcke speichern `imageFit` und `maxHeight` über kontrollierte Auswahlwerte; Text+Bild-Blöcke speichern `imageFit`. Erlaubt sind `contain`, `cover`, `fill`, `scale-down` und `none`, Maxhöhen sind auf sichere Presets bis `1000px` begrenzt und werden im Public-Renderer sowie in Admin-/Public-CSS konsistent angewendet.
- Clipboard-Nachtrag 25.05.2026: Wird im Textbereich eines `mediaText`-/Text+Bild-Blocks kombinierter Inhalt aus Bild und formatiertem Text eingefügt, übernimmt der Block beides im selben Datensatz. Bilddateien aus der Zwischenablage laufen durch den normalen Upload, HTML-`img`-Quellen werden als sichere URL gesetzt und der Textteil wird ohne das Bild in den Contentbereich eingefügt.
- Audit-Nachtrag 25.05.2026: HTML-Zwischenablagen, die ein eingebettetes `data:image/...;base64,...` statt eines echten Clipboard-Files liefern, werden für `mediaText` nun in sichere `File`-Objekte konvertiert und über denselben Uploadpfad verarbeitet. Erlaubt bleiben ausschließlich die EditorJS-Bildtypen bis 25 MB.
- Audit-Nachtrag 25.05.2026: Das alte externe `ImageGallery`-Bundle wird nicht mehr geladen, weil die aktive Galerie ausschließlich über das lokale `CmsImageGalleryTool` läuft. Datei-Anhänge besitzen jetzt neben `uploadByFile` auch ein explizites `uploadByUrl`; MediaText-Überschriften nutzen PHP-seitig einen `mb_substr`-Fallback.
- Audit-Abschluss 25.05.2026: Core-Factory, Tool-/Asset-Registry, Upload-Vertrag, Persistenz, Cleanup und Public-Rendering wurden erneut vollständig abgeglichen. Die interne `editor-init.js` Runtime-/Debug-Version wurde auf den aktuellen Core-Stand `3.3.17` gehoben, damit Browser- und Diagnose-Ausgaben keine veraltete Audit-Version mehr melden.
- Public-Fix 25.05.2026 (`3.3.26`): `mediaText`-Abstände oben/unten setzen neben den blockeigenen Variablen auch robuste Klassen wie `editorjs-media-text--spacing-top-30` und `editorjs-media-text--spacing-bottom-30`. Core-Critical-CSS und `editorjs-content.css` nehmen MediaText aus den pauschalen `.editorjs-block + .editorjs-block`-/`:first-child`-Nullabständen aus; der Normalizer liest die Klassen als Fallback, falls `style` oder `data-spacing-*` in Theme-/Sanitizer-Pfaden reduziert wurden.
- Große Seiten und Beiträge werden im Admin seit `3.3.10` ressourcenschonender geöffnet: Bildvorschauen, Galerietumbnails und Mediathek-Kacheln nutzen `loading="lazy"`/`decoding="async"`, identische Preview-URLs werden nicht erneut zugewiesen, Offscreen-Blöcke werden per `content-visibility` geschont und die eigene Inline-Einfüge-UI erzeugt ab sehr vielen Blöcken keine zusätzlichen Zwischenbutton-/Hover-Overlay-Massen mehr.
- Native EditorJS-Zahnrad-/Popover-Menüs besitzen im Admin eine hohe Stacking-Ebene mit sichtbarem Overflow im Editor-Rahmen. Dadurch bleiben Block-Einstellungen auch bei langen Medien-/Textstrecken vor nachfolgenden Blöcken anklickbar.
- Asset-Bereinigung 25.05.2026: Der Runtime-Ordner `CMS/assets/editorjs/` enthält nur noch registrierte Core-/Tool-/Tune-/Plugin-Bundles. Nicht geladene Bundles wie `checklist.umd.js`, `carousel.umd.js`, `columns.umd.js`, der alte `editorjs.mjs`-Duplicate sowie Cropper-/Drawing-Dateien wurden entfernt. Public-Renderer und Sanitizer behalten Legacy-Support für alte gespeicherte Carousel-/Columns-/Drawing-Daten, laden dafür aber keine Editor-GUI-Bundles mehr.
- UX-Feinschliff 25.05.2026: Blockrahmen im Admin erscheinen nur beim Hover; Fokus/Selection bleiben mit minimalem Hintergrund sichtbar. Dadurch ähnelt der Editor-Canvas stärker der Public-Ausgabe und behält dennoch genug Orientierung für längere Inhalte.
- Audit-Nachtrag 25.05.2026: `createCmsEditor()` reicht `onReady`, `onChange` und `onError` konsistent durch. Der generische `EditorJsAssetService` synchronisiert Hidden-JSON nicht erst beim Submit, sondern auch bei Editor-Änderungen, und zerstört die Instanz bei `pagehide` defensiv.
- Audit-Nachtrag 25.05.2026 (`3.3.21`): Der generische `EditorJsAssetService` und das Page/Post-Binding übergeben nun explizite `onReady`-Callbacks an `createCmsEditor()`. Damit ist der Constructor-Vertrag aus Holder, Daten, Tools, `onReady`, `onChange` und `onError` in allen EditorJS-Einstiegspunkten konsistent verdrahtet.
- Paste-Fix 25.05.2026 (`3.3.22`): Reiner formatierter HTML-Inhalt im Textbereich eines `mediaText`-/Text+Bild-Blocks wird nun direkt an der Cursorposition eingefügt. Listen, Absätze und erlaubte Inline-Formatierungen bleiben im bestehenden Block erhalten; nur externe Block-Editables ohne eigenen Handler nutzen weiterhin den generischen strukturierten Paste-Pfad.
- Audit-Fix 25.05.2026 (`3.3.23`): Der Page/Post-Submit wartet jetzt vor jedem Editor-Save zuerst auf ausstehende Lazy-Bindings. Das gilt auch, wenn für einen Hidden-/Sprach-Editor noch keine EditorJS-Instanz im lokalen Registry-Objekt existiert, aber bereits eine Aktivierung, Kopie oder Übersetzungsübernahme läuft.
- Public-Fix 25.05.2026 (`3.3.24`): Der Renderer blendet bereits gespeicherte dateinamenartige Captions bei Bild-, Galerie- und Carousel-Blöcken aus, damit Grafik-/Dateinamen nicht mehr als sichtbare Bildunterschrift erscheinen.
- Audit-Fix 25.05.2026 (`3.3.25`): `linkTool` sendet den `X-CSRF-Token` nun auch bei Metadaten-GETs an `/api/media?action=fetch_link`; außerdem erkennt der Content-Normalizer bereits gerendertes `.editorjs-media-text`- und `.editorjs-gallery`-HTML, damit doppelte Render-/Theme-Pipelines Bild+Text/Galerien nicht mehr in Einzelblöcke zerlegen.
- Audit-Fix 25.05.2026 (`3.3.27`): `createCmsEditor()` serialisiert debounced `onChange`-Saves nun über eine interne Queue. Änderungen, die während eines laufenden `editor.save()` eintreffen, werden nach dem aktuellen Save erneut gespeichert; dadurch kann ein langsamer älterer Save keinen neueren Hidden-JSON-Stand mehr überschreiben. `destroy()` fängt zusätzlich asynchrone Rejections ab, damit Pagehide-/Unmount-Cleanup keine unbehandelten Promise-Rejections erzeugt.
- Audit-Fix 25.05.2026 (`3.3.31`): Der LinkTool-Metadatenpfad liest bei GET-Requests jetzt auch die Query-Parameter des EditorJS-Plugins aus. Checklisten werden im Admin nicht mehr zu normalen Listen zurückgespeichert; `[x]`/`[ ]`-Präfixe bleiben als `meta.checked` erhalten, und Legacy-`checklist`-Blöcke werden in Normalizer/Sanitizer als kanonische `list`-Payloads mit `style: checklist` erhalten. Der generische `EditorJsAssetService` schreibt dynamische Holder-, Upload- und Tokenwerte in Inline-Scripten als JSON-Literale, damit HTML- und JavaScript-Kontext sauber getrennt bleiben.

## Link-Eigenschaften (seit 4.3.5)

`CMS/assets/js/editor-link-properties.js` (lädt vor `editor-init.js`, auch über `EditorJsAssetService`) ersetzt das Plugin `editorjs-hyperlink` (`hyperlink.umd.js`, entfernt) und die Eingabeaufforderung der Auswahl-Leiste. Bedienung: [../../admin/pages-posts/POSTS.md](../../admin/pages-posts/POSTS.md#links-im-editor-link-eigenschaften).

- `createCmsEditor()` bindet das Panel je Holder nach `onReady` (nicht im Read-only-Modus) und löst es in `destroy()`. Öffnen per Hover (Verzögerung 300 ms), **Strg/Cmd+K** (Capture-Listener am Holder vor den Editor.js-Kürzeln; ohne Link und ohne Auswahl bleibt die Taste unberührt), Touch-Knopf und Auswahl-Leiste (`admin-content-editor.js`). Das Inline-Werkzeug `cmsLink` (`window.CmsLinkInlineTool`) öffnet dasselbe Panel; die Wissensdatenbank nutzt es statt des Core-Werkzeugs `link`, dessen Sanitize-Regel (`rel: "nofollow"`, `target: "_blank"`) sonst `sponsored`, `ugc` und `target="_self"` in Tabellen und Listen verwirft.
- Panel (`role="dialog"`, `aria-modal="false"`, `data-mutation-free`): Adresse, Titel, „In neuem Tab öffnen“, Schnellwahl und Kontrollkästchen für `rel`, Hinweise zu internen Links, „Übernehmen“, „Link entfernen“, „Öffnen“. Änderungen laufen über das DOM des Blocks und `dispatchChange()`, sind also mit `editorjs-undo` rückgängig zu machen.
- Sicherheit: DOM nur über `createElement`, `textContent`, `setAttribute`; kein `innerHTML`, keine `style`-Attribute (Position per CSSOM), kein `eval`. Adressen prüft dieselbe Funktion wie der Client-Sanitizer (`sanitizeEditableUrl`); „Öffnen“ nutzt `noopener,noreferrer`. Getestet unter erzwungener Produktiv-CSP mit Trusted Types.
- Client-Sanitizer (`getLinkSanitizeRule()` in `editor-init.js`, auch `window.CmsEditorLinkRel.sanitizeRule()`): `href` nur mit erlaubtem Schema, `title`, `target` nur `_blank`/`_self`, `rel` gefiltert auf die Allowlist `CMS\Services\Content\LinkRelPolicy::ALLOWED_REL` (`nofollow sponsored ugc noopener noreferrer external author bookmark license tag`). Serverseitig gilt weiter `EditorJsSanitizer`/`EditorJsHtmlSanitizer`.
- Blöcke mit eigener Adresse: `button` und `linkTool` speichern optional `data.rel` (nur `nofollow`, `sponsored`, `ugc`; `LinkRelPolicy::blockRel()`), der Renderer setzt es vor `noopener noreferrer`. Ohne `data.rel` bleibt die Ausgabe byte-gleich. Der Button zeigt die Auswahl unter seinen Optionen, die Link-Karte im Block-Menü.
- Bestehende Inhalte mit Markup des alten Plugins (`<a href target rel>`) rendern und bearbeiten sich unverändert; eine Migration gibt es nicht.
- Seit 4.3.6 (Audit 4.3.6, AJS-08/AJS-09): Das Panel ergänzt `host:port` (`example.com:8080/x`, `localhost:3000`) zu `https://…` und eine reine E-Mail-Adresse zu `mailto:…`. Es lehnt Adressen mit Leerraum und Wörter ohne Schema, Punkt oder führendes `/ ./ ../ # ?` ab (`aria-invalid`, „Übernehmen“ gesperrt). `sanitizeEditableUrl()` (`window.CmsEditorLinkRel.sanitizeUrl`) speichert `/\host` und `\\host` als `//host`. Die Anzeige „Interner/Externer Link“ entfernt wie der Browser Tabulator und Zeilenumbrüche und liest `\` als `/`, wie `LinkRelPolicy::isExternal()`.

## Zugriffsregel am Block (seit 4.6.1)

`CMS/assets/js/editor-access-rules.js` lädt vor `editor-init.js` und fügt das Tune `cmsAccess` hinzu. Aktiv ist es, wenn der Rahmen des Editors `data-editorjs-access-rules` trägt (`CMS\Services\Access\BlockRules::editorAttributes()`) oder der geladene Text schon eine Blockregel hat. Sonst bleibt das Blockmenü, wie es ist.

- Blockmenü „Sichtbar für“ öffnet ein `<dialog>` mit Auswahlfeld und Wirkung („Nur für“, „Nicht für“). Das Schloss am Block ist ein Knopf mit dem Namen der Regel als Text und öffnet denselben Dialog. Änderungen sagt ein Bereich mit `role="status"` an.
- Die Regel geht beim Kopieren, Einfügen, Umwandeln, bei Rückgängig und in die englische Fassung mit. Enter in einem Block mit Regel gibt sie an den neuen Block weiter. Die Löschtaste verbindet keine Blöcke mit verschiedenen Regeln.
- Spalten und andere Blöcke ohne Werkzeug zeigen ihre Regel am Platzhalter und lassen sich dort ändern. Bei Akkordeon und Spalten nennt das Schloss, dass die Regel auch für den Inhalt gilt.
- „In normale Blöcke umwandeln“ überträgt die Regel des Vorlagen-Blocks auf jeden Block. Stehen in der Vorlage andere Regeln, bleibt sie eine Vorlage.
- `window.CmsEditorAccessRules`: `create(holder, data, helpers)` für `createCmsEditor()`, `carry(tunes)` für das Übernehmen gespeicherter Angaben.

Bedeutung und Rechte: [../../core/CONTENT-ACCESS.md](../../core/CONTENT-ACCESS.md#blöcke).

## Voreinstellungen (seit 4.5.0)

Gespeichert in `setting_editor_defaults`, Bedienung in [SETTINGS.md](../../admin/pages-posts/SETTINGS.md#voreinstellungen-für-den-block-editor-seit-450).

- `CMS\Services\EditorJs\EditorDefaults` kennt Felder, erlaubte Werte und Werkseinstellung. `clientAttribute()` liefert `data-cms-editor-defaults` mit JSON, bei Werkseinstellung nichts. Das Attribut steht im Adminbereich am `<body>`, bei `EditorJsAssetService::render()` am Umschlag des Editors. Kein Inline-Script, keine CSP-Ausnahme.
- JSON: nur Abweichungen von der Werkseinstellung, `rel`, `newTab`, `sponsored`, `untrusted`, `gap` und `blocks` (Startwerte je Werkzeug).
- `window.CmsEditorLinkProperties.defaultRel(href)` liefert die Beziehung für einen neuen Link (`''`, `nofollow`, `sponsored`, `ugc` oder eine Kombination), `defaults()` die gelesenen Vorgaben. Eigene Oberflächen, die Links setzen, nutzen `defaultRel()`.
- `window.cmsEditorNewBlockData(type, data)` ergänzt Startwerte für einen neuen Block. Eine geänderte Vorgabe geht dem gleichnamigen Wert in `data` vor. Das Einfügen über Editor.js selbst (Menü, `/`, Umwandeln) nutzt die Vorgaben ohne weiteren Aufruf: Ein Block ohne Daten gilt als neu, geladene Blöcke tragen immer ihre Werte.
- `button` und `linkTool` kennen das Feld `target`. Gespeichert wird nur `_self`; ohne das Feld öffnen http(s)-Adressen in einem neuen Tab.
- `button` nimmt neben vollständigen Adressen Wege der eigenen Website an (`/kontakt`, `#anker`). `//host` und `/\host` bleiben gesperrt (`EditorJsHtmlSanitizer::sanitizeButtonUrl()`).
- Der Abstand zwischen Blöcken erscheint im Editor über die Klasse `cms-editor-gap--*` am Holder. „Eng“ entspricht dort der Grunddarstellung.

## Oberfläche, Tastatur und Konsole (seit 4.3.6)

- Stylesheet: Rahmen, Schnellleiste, Statuszeile, eigene Block-Tools, Mediathek-Auswahl, Einbettungen und Link-Panel stehen in `CMS/assets/css/editor-ui.css` (bis 4.3.5 in `admin.css`). `EditorJsAssetService` lädt die Datei mit jedem Editor: im Admin über `getPageAssets()`, sonst über `render()`. Damit ist auch der Biografie-Editor im Mitgliederbereich gestaltet, der `admin.css` nicht lädt. Die Zeilen der Linkbeziehung im Panel sind mindestens 24 px hoch (WCAG 2.2, 2.5.8).
- Mediathek-Auswahl (`image`, `imageGallery`, `mediaText`): Enter oder Leertaste auf „Aus Mediathek wählen“ und anderen Knöpfen der Tools lösen den Knopf aus, statt in Editor.js einen neuen Absatz anzulegen (`bindToolKeyboardIsolation()`). Der Dialog setzt den Fokus beim Öffnen auf „Schließen“, hält Tab und Shift+Tab im Dialog, schließt mit Escape und gibt den Fokus an den Auslöser zurück, auch wenn die Mediathek nicht lädt.
- Dialog „Änderungen verwerfen?“ (Beitrag und Seite, `admin-content-editor.js`): Fokus beim Öffnen auf „Abbrechen“, Tab bleibt im Dialog, Escape schließt; der Fokus geht an „Zurück zur Liste“ zurück.
- Blockdaten von Zeitleiste und Vorfallsanzeige: Die Blöcke melden eine Funktion `normalize` an (`window.CMS_EDITORJS_BLOCKS.push({ …, normalize })`), die `normalizeBlock()` beim Laden und Einfügen aus der Block-Zwischenablage aufruft. Textfelder laufen durch `window.CmsEditorSanitize.html()` (dieselben Inline-Regeln wie Absätze); Leer-Prüfungen parsen in einem inerten Dokument.
- Konsole: `info`/`log`-Meldungen von `editor-init.js` und `admin-content-editor.js` nur mit `data-cms-debug` am `<body>` (Admin- und Mitgliederbereich setzen es bei `CMS_DEBUG`). Warnungen und Fehler bleiben.

## Bekannte Grenzen

- Das Inhaltsverzeichnis entsteht aus `header`-Blöcken und ihren Ankern im Frontend-Kontext; Themes müssen finale Sanitizer-Stufen so verdrahten, dass Heading-IDs erhalten bleiben oder danach stabil neu gesetzt werden. Einen eigenen ToC-Editorblock gibt es nicht.
- Externe Embed-Provider werden aus Sicherheitsgründen als sichere Link-Embeds (statt unsandboxed iFrame-HTML) ausgegeben.
- Enter in der Bildunterschrift eines Embed-Blocks: Editor.js 2.31.7 (unverändert in 2.32.0-rc.7, Embed 2.8.0) teilt dort den Block. Bei frisch eingefügten Embeds endet das mit dem Fehler „Failed to execute 'appendChild' on 'Node'“, sonst wandert der Rest der Bildunterschrift in einen neuen Absatz und markierter Text geht verloren. Seit 4.3.4 fängt `createCmsEditor()` die Taste in der Capture-Phase am Holder ab und legt wie am Blockende einen leeren Absatz hinter dem Embed an; die Bildunterschrift bleibt unverändert, Shift+Enter und IME-Eingaben bleiben beim Editor. Beim nächsten Core-Update (2.32.0 final) prüfen, ob der Kernfehler behoben ist und der Workaround entfallen kann.
- Fallback-Textareas in Page/Post-Edit-Views sind hidden/disabled und werden nur eingeblendet, wenn die EditorJS-Initialisierung oder Readiness wirklich fehlschlägt.

## Sicherheits- und Betriebsvertrag

- Gebündelte Core-Version: `Editor.js 2.31.7` (Upstream-Stand 2026-10-04: `v2.31.7`).
- 2.31.7 löst `onChange` jetzt auch bei Änderungen nativer `<select>`-Felder aus. Die Eigenschaften-Selects der lokalen Tools (`image`, `imageGallery`, `mediaText`, Spacer) synchronisierten bisher nur über den eigenen `change`-Listener am Holder (`createCmsEditor()`); beide Wege laufen in denselben entprellten `syncEditorChange()` und erzeugen keinen doppelten Save. Der Holder-Listener bleibt für Checkboxen und Eingabefelder nötig.
- Fremd-HTML aus der Zwischenablage und aus Altbeständen (`htmlToBlocks()`, `stripTags()` in `editor-init.js`) wird seit 4.3.4 in einem eigenen HTML-Dokument ohne Browsing-Kontext geparst (`document.implementation.createHTMLDocument()`): Bilder laden dort nicht, Handler wie `<img onerror>` laufen nicht, auch wenn Trusted Types oder CSP fehlen. Vorher geschah das in einem losgelösten `<div>` der Seite; abgefangen hat es nur die Trusted-Types-Standardrichtlinie (DOMPurify).
- Gespeicherte Editor.js-JSON-Payloads werden serverseitig über `CMS\Services\EditorJs\EditorJsSanitizer` bereinigt; Client-Sanitizer der Tools sind nur Ergänzung.
- Inline-HTML und Raw-Blöcke laufen über `CMS\Services\EditorJs\EditorJsHtmlSanitizer`: keine Event-Attribute, keine `javascript:`-Links, kontrollierte Link-/Asset-Schemata und strikt erlaubte Tags.
- Seit 4.3.6 parst `EditorJsHtmlSanitizer` mit dem HTML5-Parser von PHP (`Dom\HTMLDocument`) statt mit `\DOMDocument::loadHTML()`. Das Ergebnis hängt damit nicht mehr von der libxml-Version ab. Rohtext-Hüllen (`xmp`, `noembed`, `noframes`, `plaintext`, `title`, dazu `template`, `frameset`, `frame`) werden samt Inhalt verworfen, der Inhalt eines erlaubten `<iframe>` ebenfalls. Vorher gab die alte API auf libxml ab 2.14 den Inhalt solcher Hüllen unescaped aus, sodass z. B. `<xmp><img onerror=…></xmp>` beim Speichern als aktives Markup in der Datenbank landete (die Ausgabe bereinigte es erneut).
- Die Bereinigung ist idempotent: Ein zweiter Durchlauf ändert ein bereinigtes Ergebnis nicht. Baut der Parser die Ausgabe beim erneuten Lesen anders auf (Tabellen-„Foster Parenting“, ausgepackte Elemente, verschachtelte Überschriften), bereinigt der Sanitizer sie erneut, bis sie stabil ist. Ein führender Zeilenumbruch in `<pre>` bleibt erhalten. Typografische Unterschiede gegenüber älteren Ständen: geschützte Leerzeichen erscheinen als `&nbsp;`, Tabellen bekommen ein `<tbody>`.
- Der Frontend-Renderer sanitizt Raw-Blöcke erneut vor der Ausgabe, damit ältere oder importierte Inhalte nicht ungefiltert gerendert werden.
- Verschachtelungsgrenze (seit 4.3.6): Der HTML5-Parser wird bei tief verschachtelten Block-Elementen mehr als quadratisch langsam (40 000 verschachtelte `<div>` kosten rund 2 s, beim Speichern wie bei jedem Rendern). `EditorJsHtmlSanitizer` schätzt die Tiefe deshalb vorab in einem linearen Durchlauf ohne Parser (`CMS\Services\Content\HtmlNestingGuard`). Die Schätzung erkennt Tags wie der HTML5-Tokenizer (auch `>` und End-Tags in Attributwerten, Kommentaren und Rohtext) und zählt ein End-Tag nur, wenn es das oberste offene Element sicher schließt; Elemente, die der Parser selbst schließt (`<p>`, `<li>`, `<td>` …), zählen nicht doppelt. Liegt sie über **512 Ebenen**, wird das Fragment vor dem Parsen wohlgeformt neu geschrieben: jedes Element explizit geschlossen, Elemente unterhalb von Ebene 256 entfallen (ihr Text bleibt), Kommentare und Rohtext-Elemente entfallen samt Inhalt. Liegt auch das bereinigte Ergebnis noch über 512 Ebenen, wird es als reiner Text gespeichert bzw. ausgegeben. Normale Inhalte, auch schlampig geschlossenes HTML, bleiben weit unter der Grenze und unverändert. Dieselbe Vorprüfung gilt für die Linkregel (`LinkRelPolicy::transformAnchors()`/`insertAfterAnchors()`): Zu tiefes HTML wird vorher ebenso neu geschrieben und in dieser Form ausgegeben; Links oberhalb von Ebene 256 bekommen `sponsored`, Links darunter bleiben nur als Text stehen, sodass kein Werbelink ohne Kennzeichnung ausgeliefert wird.
- Editor.js-Media-Requests bleiben login-/capability- und CSRF-geschützt; technische Fehlerdetails werden serverseitig geloggt und nicht als JSON-Fehlermeldung ausgegeben.
- Bildpicker und Remote-Bildimport erlauben nur Formate, die die zentrale Medienvalidierung als sichere Bild-Uploads unterstützt (`jpg`, `jpeg`, `png`, `gif`, `webp`, `bmp`, `ico`). SVG und AVIF bleiben im Editor.js-Picker/Remote-Import deaktiviert, solange die zentrale Upload-/Derivative-Pipeline sie nicht vollständig validiert.
- Legacy-/Fallback-Submits nach `editor.save()` nutzen native Submitter bzw. `requestSubmit()` statt direkter `form.submit()`-Bypässe.

## Website / GitHub

- Website: https://editorjs.io/
- GitHub: https://github.com/codex-team/editor.js

### Plugin-Upstreams (Stand 2026-10-04)

| Runtime-Datei | npm-Paket | GitHub |
|---|---|---|
| `paragraph.umd.js` | [`@editorjs/paragraph`](https://www.npmjs.com/package/@editorjs/paragraph) | https://github.com/editor-js/paragraph |
| `header.umd.js` | [`@editorjs/header`](https://www.npmjs.com/package/@editorjs/header) | https://github.com/editor-js/header |
| `editorjs-list.umd.js` | [`@editorjs/list`](https://www.npmjs.com/package/@editorjs/list) | https://github.com/editor-js/list |
| `image.umd.js` | [`@editorjs/image`](https://www.npmjs.com/package/@editorjs/image) | https://github.com/editor-js/image |
| `quote.umd.js` | [`@editorjs/quote`](https://www.npmjs.com/package/@editorjs/quote) | https://github.com/editor-js/quote |
| `code.umd.js` | [`@editorjs/code`](https://www.npmjs.com/package/@editorjs/code) | https://github.com/editor-js/code |
| `table.umd.js` | [`@editorjs/table`](https://www.npmjs.com/package/@editorjs/table) | https://github.com/editor-js/table |
| `delimiter.umd.js` | [`@coolbytes/editorjs-delimiter`](https://www.npmjs.com/package/@coolbytes/editorjs-delimiter) | https://github.com/CoolBytesIN/editorjs-delimiter |
| `embed.umd.js` | [`@editorjs/embed`](https://www.npmjs.com/package/@editorjs/embed) | https://github.com/editor-js/embed |
| `link.umd.js` | [`@editorjs/link`](https://www.npmjs.com/package/@editorjs/link) | https://github.com/editor-js/link |
| `attaches.umd.js` | [`@editorjs/attaches`](https://www.npmjs.com/package/@editorjs/attaches) | https://github.com/editor-js/attaches |
| `warning.umd.js` | [`@editorjs/warning`](https://www.npmjs.com/package/@editorjs/warning) | https://github.com/editor-js/warning |
| `alert.umd.js` | [`editorjs-alert`](https://www.npmjs.com/package/editorjs-alert) | https://github.com/vishaltelangre/editorjs-alert |
| `raw.umd.js` | [`@editorjs/raw`](https://www.npmjs.com/package/@editorjs/raw) | https://github.com/editor-js/raw |
| `inline-code.umd.js` | [`@editorjs/inline-code`](https://www.npmjs.com/package/@editorjs/inline-code) | https://github.com/editor-js/inline-code |
| `underline.umd.js` | [`@editorjs/underline`](https://www.npmjs.com/package/@editorjs/underline) | https://github.com/editor-js/underline |
| `strikethrough.umd.js` | [`@sotaproject/strikethrough`](https://www.npmjs.com/package/@sotaproject/strikethrough) | https://github.com/sotaproject/strikethrough |
| `text-color.umd.js` | [`editorjs-text-color-plugin`](https://www.npmjs.com/package/editorjs-text-color-plugin) | https://github.com/flaming-cl/editorjs-text-color-plugin |
| `spoiler.umd.js` | [`@iizotikov/editor-js-tg-spoiler`](https://www.npmjs.com/package/@iizotikov/editor-js-tg-spoiler) | https://github.com/izotikov/editor-js-tg-spoiler |
| `anchor.umd.js` | [`@coolbytes/editorjs-anchor`](https://www.npmjs.com/package/@coolbytes/editorjs-anchor) | https://github.com/CoolBytesIN/editorjs-anchor |
| `alignment-tune.umd.js` | [`editorjs-text-alignment-blocktune`](https://www.npmjs.com/package/editorjs-text-alignment-blocktune) | https://github.com/kaaaaaaaaaaai/editorjs-alignment-blocktune |
| `indent-tune.umd.js` | [`editorjs-indent-tune`](https://www.npmjs.com/package/editorjs-indent-tune) | https://github.com/sebmeister2077/editorjs-indent-tune |
| `text-variant-tune.umd.js` | [`@editorjs/text-variant-tune`](https://www.npmjs.com/package/@editorjs/text-variant-tune) | https://github.com/editor-js/text-variant-tune |
| `accordion.umd.js` | [`editorjs-collapsible-block`](https://www.npmjs.com/package/editorjs-collapsible-block) | https://github.com/sebmeister2077/editorjs-accordion |
| `undo.umd.js` | [`editorjs-undo`](https://www.npmjs.com/package/editorjs-undo) | https://github.com/kommitters/editorjs-undo |
| `drag-drop.umd.js` | [`editorjs-drag-drop`](https://www.npmjs.com/package/editorjs-drag-drop) | https://github.com/kommitters/editorjs-drag-drop |

Hinweis: `delimiter.umd.js` stammt aus `@coolbytes/editorjs-delimiter` (Varianten `line`/`dash`/`star`), nicht aus `@editorjs/delimiter`; die Datei entspricht dem npm-Build 1.0.4 (`dist/bundle.js` ohne `sourceMappingURL`-Kommentar) bis auf die Standard-Linienbreite (35 statt 25, Abgleich 08.12.2026); `editor-init.js` setzt `defaultLineWidth: 35` ohnehin selbst. Ebenso stammt `anchor.umd.js` aus `@coolbytes/editorjs-anchor` 1.0.8 (unverändert), nicht aus `editorjs-anchor`.