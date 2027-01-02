# 365CMS Projektdokumentation | Admin: Beiträge, Kategorien und Tags

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable
> **Routen:** `/admin/posts`, `/admin/post-categories`, `/admin/post-tags`, `/admin/post-editor-api` (JSON) | **CSRF-Aktionen:** `admin_posts`, `admin_post_editor` (Editor-API)

## English (summary)

Blog posts are managed at `/admin/posts` (`CMS/admin/posts.php` → `CMS/admin/modules/posts/PostsModule.php`, views under `CMS/admin/views/posts/`). Categories (`/admin/post-categories`) and tags (`/admin/post-tags`) reuse the same module.

- Access: `edit_all_posts` (all posts), `edit_own_posts` (own posts only), or `posts.view` (read). Categories and tags require `edit_all_posts`.
- List filters: `status=published|scheduled|pending|draft|private|trash`, `category`, `q`.
- Four-eyes review: status `pending`, "Zur Prüfung einreichen", approve/return with history, preview links, see [REVIEW.md](REVIEW.md).
- POST actions: `save`, `delete`/`trash`, `restore`, `delete_permanently`, `empty_trash`, `bulk`, `save_category`, `delete_category`, `switch_locale`, `copy_de_to_en`, `draft_discard`, `draft_revision`, `workflow`.
- Bulk actions: `delete`/`trash` (move to trash), `restore`, `delete_permanently`, `publish`, `draft`, `set_category`, `clear_category`, `set_author_display_name`, `clear_author_display_name`.
- Scheduling: a published post with `published_at` in the future is listed as *scheduled* and stays hidden from the frontend, archives, search and sitemap until that time (`cms_post_publication_where()`).
- Post templates and their meta fields come from `post_templates` in the active theme's `theme.json`.
- Editor layout: header bar (back link, save state "Gespeichert um HH:MM", focus mode, Vorschau, Speichern/Planen/Veröffentlichen), writing column (category label, serif title, EditorJS; max. width from *Beitrags-Editorbreite*, default 750 px) and a settings column (~300 px). Behaviour lives in ES modules under `CMS/assets/js/post-editor/`, styles in `CMS/assets/css/admin-post-editor.css`. The EditorJS integration and the stored JSON format are unchanged.
- Publish checklist: featured image set, meta description with 120–160 characters, category set. While an item is missing, "Veröffentlichen" and "Planen" stay focusable with `aria-disabled="true"` and open a dialog listing the gaps. The server (`PostPublishChecklistService`) enforces the same rules on publish/schedule, on the bulk action `publish` and when restoring a revision of a scheduled post. Drafts, private posts and updates of already live posts are exempt.
- Focus mode: Ctrl+Shift+F (macOS ⌘+Shift+F) or the header button hides sidebar, topbar and settings column; Escape exits. The state is kept in `sessionStorage` per post.
- Revisions (`cms_post_revisions`, schema v24, `PostRevisionService`): created on manual save, by autosave at most every 10 minutes, on restore and as a baseline; the last 30 per post are kept. "Vergleichen" diffs a revision against its predecessor (title/meta word by word, EditorJS block by block); "Diese Version wiederherstellen" creates a new revision and never deletes history.
- Working copies (4.5.0, `cms_content_drafts`): changes to published, scheduled and private posts can be saved without going live. `save_target=draft` stores the working copy, `save_target=publish` ("Aktualisieren" / "Änderungen veröffentlichen") publishes it. Autosave writes to the working copy. Status, dates and review fields are not part of it.
- Edit lock and conflict check (since 4.4.0, `EditLockService`, also for pages): the editor shows who else has the item open and warns before a newer version is overwritten; see [Gleichzeitiges Bearbeiten](#gleichzeitiges-bearbeiten).
- Live preview (since 4.4.0, `LivePreviewService`, also for pages): the unsaved text next to the editor, rendered by the active theme; see [Live-Vorschau](#live-vorschau).
- JSON endpoint `/admin/post-editor-api` (autosave, edit lock, revision list, compare, working copy compare, restore; CSRF action `admin_post_editor`).
- "Anzeige" disclosure (since 4.3.5): panel *Veröffentlichung*, group "Gesponserter Beitrag (Anzeige)" with label (Anzeige/Werbung/Gesponsert), sponsor name and URL, own disclosure text. Stored in `post_meta_json` under `_cms.sponsored`. Removing it from a published post requires `posts.publish`; every change is written to the audit log (`post.sponsored_changed`). The list has the filter `?sponsored=1`. Output: badge in all post lists and above the title, notice at the start of the content, `rel="sponsored"` (+ `nofollow`) on external links, JSON-LD `sponsor`, RSS title prefix and `<category>`, excluded from `news.xml` by default.

## Deutsch

### Überblick

| Bestandteil | Datei |
|---|---|
| Beiträge | `CMS/admin/posts.php`, `CMS/admin/views/posts/list.php`, `edit.php` |
| Kategorien | `CMS/admin/post-categories.php`, `CMS/admin/views/posts/categories.php` |
| Tags | `CMS/admin/post-tags.php`, `CMS/admin/views/posts/tags.php` |
| Fachlogik | `CMS/admin/modules/posts/PostsModule.php`, `PostsCategoryViewModelBuilder.php` |
| Checkliste & Revisionen | `CMS/core/Services/PostPublishChecklistService.php`, `CMS/core/Services/PostRevisionService.php` |
| Editor-API (JSON) | `CMS/admin/post-editor-api.php` |
| Editor-Oberfläche | `CMS/assets/js/post-editor/` (`editor.js`, `checklist.js`, `dialog.js`, `focus-mode.js`, `autosave.js`, `content-draft.js`, `revisions.js`, `sponsored.js`, `edit-guard.js`, `live-preview.js`, `announcer.js`), `CMS/assets/css/admin-post-editor.css`, `admin-editor-tools.css` |
| Bearbeitungssperre | `CMS/core/Services/Content/EditLockService.php`, `CMS/admin/views/partials/edit-guard.php` |
| Live-Vorschau | `CMS/core/Services/Content/LivePreviewService.php`, `CMS/admin/views/partials/live-preview.php` |
| Frontend | `CMS/core/Routing/PublicRouter.php`, `ThemeArchiveRepository.php`, `PermalinkService.php` |

### Berechtigungen

| Capability | Wirkung |
|---|---|
| `edit_all_posts` | Alle Beiträge sehen und bearbeiten, Kategorien und Tags verwalten |
| `edit_own_posts` | Nur eigene Beiträge (Filter `author_id = <aktueller Benutzer>` in Liste, Bearbeiten und Sammelaktionen) |
| `posts.view` | Lesender Zugriff auf die Liste |

Der Zugriff setzt zusätzlich `isAdmin()` voraus (Admin-Bereich).

### Beitragsliste

- **Statuskacheln:** Gesamt, veröffentlicht, **geplant**, **zur Prüfung** ([REVIEW.md](REVIEW.md)), Entwürfe, privat.
- **Filter:** `?status=` (`published`, `scheduled`, `pending`, `draft`, `private`, `trash`), `?category=<id>`, `?q=` (Titel/Slug). `trash` zeigt den Papierkorb ([TRASH.md](TRASH.md)).
- **Seiten (seit 4.3.6):** Die Liste blättert auf dem Server: 50 Beiträge je Seite (`?per_page=100` oder `200` wählbar), Seitenleiste mit Gesamtzahl unter der Tabelle, `?page=<n>`. Sortiert wird nach Erstellungsdatum, bei gleichem Zeitpunkt nach ID (Papierkorb: Löschzeitpunkt). Seitenzahlen außerhalb des Bereichs zeigen die erste bzw. letzte Seite. Bis 4.3.5 las die Liste fest die neuesten 200 Beiträge und blätterte nur im Browser; ältere Beiträge waren dort nicht erreichbar. Die Sortierung per Spaltenkopf ordnet nur die angezeigte Seite. Ein Wechsel von Status-, Kategorie- oder Anzeigenfilter und die Suche behalten die gewählte Seitengröße und beginnen auf Seite 1.
- Der Kategoriefilter liest erst die Beiträge der Kategorie (Haupt- oder Zusatzkategorie, `UNION` über `idx_category` und die Zuordnungstabelle) und dann deren Zeilen, wie die JSON-Liste `/api/v1/admin/posts`; vorher prüfte er „`category_id = ?` oder `EXISTS …`“ für jeden Beitrag.
- Die Statuskacheln zählen in einer Abfrage (vorher sieben). Die Zeilenaktionen (Bearbeiten, Papierkorb, Wiederherstellen, endgültig löschen) teilen sich ein Formular; die Symbole kommen aus einem SVG-Sprite der Seite.
- „Geplant“ = Status `published` **und** `published_at` liegt in der Zukunft.
- **Filter „Anzeige“** (`?sponsored=1`, seit 4.3.5): nur als Anzeige gekennzeichnete Beiträge. Gekennzeichnete Beiträge tragen in der Liste ein orangefarbenes Badge neben der ID.
- **Sammelaktionen:** `publish`, `draft`, `set_category`, `clear_category`, `set_author_display_name`, `clear_author_display_name`, `delete` bzw. `trash` (in den Papierkorb), in der Papierkorb-Ansicht `restore` und `delete_permanently`.
- `publish` veröffentlicht nur Beiträge, die die [Veröffentlichungs-Checkliste](#veröffentlichungs-checkliste) erfüllen; bereits veröffentlichte oder geplante Beiträge bleiben unverändert erlaubt. Übersprungene Beiträge werden in der Meldung mit Titel genannt.

### Beitragseditor

Zusätzlich zu den Feldern der Seiten (Titel/Slug/Inhalt DE+EN, Status, Beitragsbild, Meta-Titel, Meta-Beschreibung, erweiterte SEO-Felder) bietet der Beitragseditor die folgenden Felder. Wie bei Seiten darf ein DE-Slug seit 4.3.6 nicht mit dem EN-Slug eines anderen Beitrags übereinstimmen (und umgekehrt; Meldung „Dieser Slug ist bereits vergeben.“); unter `/en/…` gewinnt der Beitrag mit passendem EN-Slug. Der Aufrufzähler (`views`) wird gepuffert und höchstens einmal je Minute gesammelt geschrieben; die Zahl in der Liste kann daher kurz nachlaufen, `updated_at` ändert sich dadurch nicht.


| Feld | Hinweis |
|---|---|
| Auszug DE/EN (`excerpt`, `excerpt_en`) | Teaser für Archive, Feeds und Suche |
| Kategorie(n) | Hauptkategorie in `category_id`, weitere Zuordnungen über `cms_post_category_rel` |
| Tags | Kommagetrennt, Zuordnung über `cms_post_tag_rel` |
| Veröffentlichungsdatum (`published_at`) | Zukunftsdatum = geplanter Beitrag |
| „Inhalt aktualisiert am“ (`content_updated_at`) | Sichtbares Aktualisierungsdatum |
| „Gesponserter Beitrag (Anzeige)“ | Kennzeichnung bezahlter oder mit Gegenleistung verbundener Beiträge, siehe [Kennzeichnung „Anzeige“](#kennzeichnung-anzeige) |
| Autor-Anzeigename / -URL | Überschreibt den angezeigten Autor (z. B. Gastautor); URL nur `http`/`https` |
| Beitrags-Template (`post_template`) | Aus `post_templates` der `theme.json` des aktiven Themes, Fallback `default` („Standard“) |
| Template-Metafelder (`post_meta_json`) | Felder, die das gewählte Template in `meta_fields` definiert |
| Kommentare erlauben | Nur wirksam, wenn Kommentare global aktiviert sind |

Sprachumschaltung (`switch_locale`), DE→EN-Kopie (`copy_de_to_en`) und KI-Helfer funktionieren wie bei [Seiten](PAGES.md). Der Editor bietet dieselben Editor.js-Blöcke wie Seiten, darunter „Vorlagen“ ([BLOCK-TEMPLATES.md](BLOCK-TEMPLATES.md)), „Zeitleiste“ ([TIMELINE.md](TIMELINE.md)) und „Vorfallsanzeige“ ([INCIDENTS.md](INCIDENTS.md)). Revisionen, Autosave und die Veröffentlichungs-Checkliste haben im Beitragseditor seit 4.0.0 einen eigenen Ablauf (siehe unten).

### Editor-Layout

| Bereich | Inhalt |
|---|---|
| Kopfleiste | Link „Beiträge“ (zurück zur Liste), Speicherstatus („Gespeichert um HH:MM“ bzw. „Noch nicht gespeichert“), Fokusmodus, „Vorschau“ (nach dem ersten Speichern), „Speichern“, „Planen“ und „Veröffentlichen“. Bereits veröffentlichte Beiträge zeigen stattdessen „Aktualisieren“. |
| Schreibbereich (max. Breite aus *Einstellungen › Beitrags-Editorbreite*, Standard 750 px) | Kategorie-Label, mitwachsender Titel in Source Serif 4, EditorJS. Template-, Auszugs- und SEO-Karten folgen darunter. |
| Einstellungsspalte (ca. 300 px) | Veröffentlichungs-Checkliste, Veröffentlichung, Kategorie, Tags, Beitragsbild, SEO-Beschreibung mit Live-Zeichenzähler, Permalink, Autor, Revisionen |

Unter 1200 px Fensterbreite rückt die Einstellungsspalte unter den Schreibbereich. Das Verhalten steckt in kleinen ES-Modulen unter `CMS/assets/js/post-editor/` (Einstieg `editor.js`, geladen über `$pageAssets['modules']`), die Gestaltung in `CMS/assets/css/admin-post-editor.css`. Die EditorJS-Integration (`admin-content-editor.js`) und das gespeicherte JSON-Format bleiben unverändert.

### Veröffentlichungs-Checkliste

Die Checkliste in der Einstellungsspalte prüft live:

| Punkt | Bedingung | Hinweis bei Fehlen |
|---|---|---|
| Beitragsbild | `featured_image` ist gesetzt | „Beitragsbild fehlt.“ |
| SEO-Beschreibung | `meta_description` hat 120–160 Zeichen (getrimmt, Mehrfach-Leerzeichen zählen einfach) | „Meta-Beschreibung fehlt / zu kurz / zu lang“ mit aktueller Zeichenzahl |
| Kategorie | Hauptkategorie gesetzt | „Kategorie fehlt.“ |

- Solange ein Punkt rot ist, tragen „Veröffentlichen“ und „Planen“ `aria-disabled="true"`, bleiben aber fokussierbar. Ein Klick öffnet einen Warndialog mit den fehlenden Punkten; „Zum ersten fehlenden Feld“ springt direkt dorthin. Sind alle Punkte grün, sind die Buttons normal aktiv.
- „Speichern“ eines Entwurfs bleibt immer möglich. Wird im Statusfeld „Veröffentlicht“ gewählt, gilt die Prüfung auch für „Speichern“.
- **Serverseitig** prüft `PostPublishChecklistService` dieselben Regeln (`PostsModule::save()`), wenn ein Beitrag veröffentlicht oder geplant wird, bei der Sammelaktion `publish` und beim Wiederherstellen einer Revision eines geplanten Beitrags. Abgelehnte Speicherungen melden z. B. „Veröffentlichen nicht möglich, die Veröffentlichungs-Checkliste ist unvollständig.“ mit den fehlenden Punkten als Liste.
- Ausgenommen sind Entwürfe, private Beiträge und Änderungen an bereits live veröffentlichten Beiträgen (kein nachträgliches Sperren bestehender Inhalte).

### Kennzeichnung „Anzeige“

Seit 4.3.5. Im Panel *Veröffentlichung* direkt unter dem Aktualisierungsdatum steht die Gruppe **„Gesponserter Beitrag (Anzeige)“**:

| Feld | Hinweis |
|---|---|
| Als Anzeige kennzeichnen | Schaltet die Kennzeichnung ein; erst dann erscheinen die weiteren Felder. |
| Kennzeichnung | **Anzeige** (Standard), **Werbung** oder **Gesponsert**. Bei „Gesponsert“ erscheint der Hinweis, dass der Begriff auf deutschsprachigen Seiten nach verbreiteter Auffassung oft nicht als deutlich genug gilt. Englisch: *Advertisement*, *Advertising*, *Sponsored*. |
| Auftraggeber (Sponsor) | Optional, höchstens 150 Zeichen, reiner Text. Erscheint im Hinweis am Beitragsanfang und als `sponsor` in den strukturierten Daten. |
| Website des Auftraggebers | Optional, nur `http://`/`https://`, höchstens 500 Zeichen. Eine ungültige Adresse lehnt das Speichern mit einer Meldung ab. Der Link im Hinweis erhält `rel="sponsored noopener nofollow"`. |
| Eigener Hinweistext | Optional, höchstens 300 Zeichen, reiner Text. Leer = Standardtext „Dieser Beitrag entstand in Zusammenarbeit mit …“. |

**Redaktioneller Hinweis.** Kennzeichnen Sie Beiträge, für die es Geld, Produkte oder eine andere Gegenleistung gab. Die Kennzeichnung muss für Leser auf den ersten Blick erkennbar sein; das Theme zeigt sie deshalb über dem Titel, am Inhaltsanfang und in allen Beitragslisten. Information, keine Rechtsberatung.

**Hinweis in der Checkliste.** Enthält der Inhalt (DE oder EN) einen Link mit `rel="sponsored"` (Inline-Link, Linkbeziehung eines Buttons bzw. einer Link-Karte oder `<a rel="sponsored">` im HTML eines HTML-Blocks), der Beitrag ist aber nicht gekennzeichnet, zeigt die Checkliste den Hinweis „Dieser Beitrag enthält Werbelinks. Beitrag als Anzeige kennzeichnen?“ mit einem Sprung zur Gruppe. Der Hinweis blockiert nichts. Seit 4.3.6 bleibt er auch nach dem Laden des Editors stehen, wenn der Link nur im HTML-Block steht, und folgt Eingaben dort sofort.

**Speicherung.** Die Angaben liegen in `post_meta_json` unter dem reservierten Schlüssel `_cms.sponsored` (`v`, `enabled`, `label`, `sponsor_name`, `sponsor_url`, `disclosure`, `set_by`, `set_at`); keine Schemaänderung. `set_by` und `set_at` setzt der Server, sobald sich sichtbare Angaben ändern. Vorlagenfelder dürfen nicht mit `_` beginnen und können den Block deshalb nicht überschreiben.

**Rechte und Protokoll.**

- Setzen und Ändern darf, wer den Beitrag bearbeiten darf.
- Bei veröffentlichten (auch geplanten) Beiträgen darf die Kennzeichnung nur entfernen, wer `posts.publish` hat. Ohne das Recht bleibt sie bestehen, und die Speichermeldung sagt das.
- Jede Änderung schreibt nach dem Speichern einen Audit-Eintrag `post.sponsored_changed` (Kategorie *content*, alte und neue Angaben; Entfernen mit Schwere *warning*).

**Nebenwege.**

| Weg | Verhalten |
|---|---|
| Revisionen | Die Kennzeichnung gehört nicht zur Revision. Wiederherstellen lässt sie unverändert. |
| Autosave | Läuft über denselben Speicherweg und übernimmt die Gruppe. |
| Mitglieder-Entwurf | Kann die Kennzeichnung weder setzen noch entfernen; ein bestehender Block bleibt erhalten. |
| Sammelaktionen | Ändern die Kennzeichnung nicht. |
| Export/Import (Inhaltsaustausch) | `post_meta_json` samt `_cms.sponsored` und `content_updated_at` werden mitgenommen. Beim Import wird der Block geprüft und bereinigt (unbekannte Schlüssel und ungültige Werte fallen weg); `set_by` ist das importierende Konto. Fehlt die Kennzeichnung beim Überschreiben im Datensatz (z. B. älterer Export), entfernt der Import sie nach derselben Regel wie der Editor: bei veröffentlichten Beiträgen nur, wenn das importierende Konto Beiträge veröffentlichen darf, sonst bleibt sie. Ein Datensatz ohne `post_meta_json` oder mit ungültigem JSON lässt sie immer stehen. Jede übernommene Änderung schreibt `post.sponsored_changed` mit `source` = `import`. Bei Seiten wird `_cms` nicht übernommen. |
| Duplizieren | Eine Duplizieren-Funktion für Beiträge gibt es nicht. |
| API | `GET /api/v1/admin/posts` liefert je Beitrag `sponsored` (bool) und `sponsored_label` (`anzeige`, `werbung`, `gesponsert` oder `null`). |

**Ausgabe.**

- **Theme cms-default:** Badge „Anzeige“ (bzw. gewähltes Label) an allen Stellen des Update-Badges (Blogliste, Kachelansicht, Startseite) und über dem Titel der Einzelansicht, kompakt in Seitenleiste, verwandten Beiträgen und auf der 404-Seite; Teaser sind farbig abgesetzt; Hinweiskasten am Inhaltsanfang. Gestaltung siehe [COMPONENTS.md](../../theme/COMPONENTS.md#kennzeichnung-anzeige).
- **Links:** externe Links eines gekennzeichneten Beitrags erhalten beim Ausgeben `rel="sponsored"` und, Einstellung *SEO → Technisches SEO*, `nofollow` (bei neuen Installationen seit 4.5.0 aus, sonst wie bisher an). Das gespeicherte JSON bleibt unverändert.
- **Strukturierte Daten:** `sponsor` (Organization mit Name und Website), sobald ein Auftraggeber eingetragen ist.
- **RSS:** Titel mit Präfix „Anzeige: “ und zusätzliches `<category>` mit dem Label.
- **`news.xml`:** gekennzeichnete Beiträge sind standardmäßig ausgeschlossen (*SEO → Sitemap & robots.txt*); die Hauptsitemap enthält sie weiter.
- **Werbehinweis an Links** (Einstellung *SEO → Technisches SEO*, Standard aus): hinter Links mit `rel="sponsored"` in **nicht** gekennzeichneten Inhalten erscheint „(Werbung)“.

Einstellungen: [SEO.md](../seo/SEO.md#kennzeichnung-anzeige-und-werbelinks).

### Live-Vorschau

Seit 4.4.0, für Beiträge und Seiten. Der Schalter **Live-Vorschau** in der Kopfleiste zeigt den ungespeicherten Text neben dem Editor, auf schmalen Fenstern darüber. Auch ein neuer, noch nie gespeicherter Inhalt lässt sich so ansehen.

- Eine halbe Sekunde nach der letzten Eingabe wird die Vorschau neu aufgebaut; die Leseposition bleibt. **Breite** schaltet zwischen Spalte, verkleinertem Desktop und Smartphone um. Ob die Vorschau offen ist und welche Breite gilt, merkt sich der Browser-Tab.
- Es sind dieselben Theme-Vorlagen und derselbe Renderer wie auf der Website und beim [Vorschau-Link](REVIEW.md#vorschau-link).
- Die Vorschau speichert nichts: keine Revision, kein Autosave, kein Hook, kein Seitenaufruf in der Statistik. Dateien werden nicht verschoben.
- Skripte, Links, Formulare und Inhalte fremder Websites sind in der Vorschau aus (Links öffnet nur Strg+Klick in einem neuen Tab). Bilder von fremden Adressen fehlen dort also, Videos zeigen nur ihre Klickfläche. Elemente, die das Theme erst per Skript einblendet, erscheinen ohne diese Wirkung.
- Mit [Zugriffsregeln](ACCESS-RULES.md#vorschau-als-gast-oder-mit-zugang) wählst du seit 4.6.1, ob die Vorschau die Ansicht der Redaktion, eines Gastes oder einer Person mit Zugang zeigt.
- Schlägt der Aufbau fehl, steht der Grund im Vorschaubereich; die letzte Vorschau und der Text im Editor bleiben.
- Grenzen: 2 MB Text, 1.000 Blöcke, 20 Sekunden.

**Technik:** `POST /preview/live` mit dem Editor-Token und dem Bearbeitungsrecht für den Inhaltstyp. Die Antwort geht in ein `<iframe sandbox="allow-same-origin">` mit eigener Richtlinie ([SECURITY.md](../../core/SECURITY.md)). Themes und Plugins erkennen den Aufruf mit `LivePreviewService::isActive()`.

### Fokusmodus

- Umschalten mit **Strg+Umschalt+F** (macOS: **⌘+Umschalt+F**) oder dem Fokus-Button in der Kopfleiste (`aria-pressed`).
- Blendet Seitenleiste, Topbar und Einstellungsspalte aus; **Escape** beendet den Modus, sofern nicht gerade ein Dialog oder EditorJS-Menü offen ist.
- Der Zustand gilt nur für die aktuelle Bearbeitungssitzung (`sessionStorage` je Beitrag), nicht dauerhaft.

### Links im Editor (Link-Eigenschaften)

Seit 4.3.5 bearbeitet ein Panel „Link-Eigenschaften“ Adresse, Ziel und Linkbeziehung (`rel`) eines Links nachträglich. Es ersetzt das frühere Inline-Werkzeug „Hyperlink“ und die Eingabeaufforderung der Auswahl-Leiste und gilt in allen Textblöcken (Absatz, Überschrift, Liste, Tabelle, Zitat, Hinweis, Bild + Text usw.), in Beiträgen, Seiten, der Wissensdatenbank und allen anderen Editor.js-Editoren.

| Weg | Bedienung |
|---|---|
| Maus | Zeiger kurz (ca. 0,3 s) über einen Link halten. Das Panel erscheint am Link, ohne den Fokus zu nehmen, und schließt, wenn der Zeiger Link und Panel verlässt, oder mit **Escape**; der Cursor bleibt dabei, wo gerade geschrieben wird. |
| Tastatur | Cursor in einen Link setzen: Der Hinweis „Link-Eigenschaften (Strg+K)“ erscheint und wird von Bildschirmlesern angesagt. **Strg+K** (macOS **⌘+K**) öffnet das Panel mit dem Fokus im Feld „Adresse (URL)“. Mit markiertem Text legt Strg+K einen neuen Link an; ohne Link und ohne Markierung öffnet sie seit 4.5.0 die [Befehlspalette](../ADMIN-MENU.md#13-befehlspalette). **Tab** bleibt im Panel, **Enter** in einem Textfeld übernimmt, **Escape** schließt und setzt den Cursor zurück an den Link. Escape blendet auch den Hinweis aus. |
| Touch | Auf einen Link tippen: Der Knopf „Link-Eigenschaften“ (mindestens 44 × 44 px) erscheint, Tippen darauf öffnet das Panel. Das Tippen auf den Link selbst öffnet kein Panel, auch nicht verzögert. Auf schmalen Bildschirmen liegt das Panel am unteren Rand. |
| Auswahl-Leiste | Text markieren und in der Formatierungsleiste „Link“ wählen. In Bereichen mit Editor.js-Inline-Leiste (z. B. Wissensdatenbank) heißt der Knopf ebenfalls „Link“. |

Felder und Schaltflächen:

- **Adresse (URL):** `https://…`, relative Pfade (`/kontakt`, `./datei`, `../ordner`), Abfragen (`?seite=2`), Sprungmarken (`#abschnitt`), `mailto:` und `tel:`. Eine Eingabe wie `example.org/angebot` wird zu `https://example.org/angebot`, `example.com:8080/x` und `localhost:3000` ebenso zu `https://…` (seit 4.3.6; vorher galt `example.com:` als Schema), eine reine E-Mail-Adresse wie `team@example.org` zu `mailto:team@example.org`. Abgelehnt werden `javascript:`, `data:` und andere Schemata, Adressen mit Leerzeichen und Wörter ohne Punkt oder Schrägstrich (`seite`); „Übernehmen“ bleibt dann gesperrt und das Feld ist als ungültig markiert. Neben dem Titel zeigt das Panel „Interner Link“, „Externer Link“, „E-Mail-Link“, „Telefon-Link“ oder „Sprungmarke auf dieser Seite“. Adressen, die der Browser wie `//host` auf einen fremden Host auflöst (`/\host`, `\\host`, mit Tabulator oder Zeilenumbruch dazwischen), gelten als extern und werden als `//host` gespeichert, so wie die Website sie beim Ausgeben bewertet.
- **Titel (optional):** Tooltip des Links, reiner Text, höchstens 160 Zeichen (der Server kürzt längere Titel auch beim Speichern über die Schnittstelle oder beim Import).
- **In neuem Tab öffnen:** setzt `target="_blank"` und dazu immer `noopener noreferrer`. Neue Links und externe Links ohne Angabe sind vorausgewählt; ausgeschaltet wird `target="_self"` gespeichert.
- **Beziehung (rel):** Neue Links beginnen mit „Folgen“, interne immer. Für externe Links sind eine andere Vorauswahl und Domainlisten für „Bezahlt / Werbung“ und „Nicht folgen“ möglich ([SETTINGS.md](SETTINGS.md#voreinstellungen-für-den-block-editor-seit-450), seit 4.5.0); die Vorauswahl folgt der Adresse, bis Du die Beziehung selbst wählst. Vorhandene Links behalten ihre Werte. Schnellwahl „Folgen“, „Nicht folgen“ (`nofollow`), „Bezahlt / Werbung“ (`sponsored`), „Nutzerinhalt“ (`ugc`); die Kontrollkästchen darunter erlauben Kombinationen. Unter „Erweitert“ stehen `noopener`, `noreferrer`, `external`, `author`, `bookmark`, `license`, `tag`. Andere Werte entfernt der Editor beim Speichern. An internen Links weist das Panel darauf hin, dass `nofollow` oder `sponsored` die interne Verlinkung schwächt (erlaubt bleibt es).
- **Übernehmen**, **Link entfernen** (Text bleibt, nur der Link wird aufgehoben) und **Öffnen** (Adresse in neuem Tab, ohne Zugriff auf das Editorfenster). Jede Änderung lässt sich mit **Strg+Z** rückgängig machen.

Linkbeziehung bei Blöcken mit eigener Adresse: Der Block **Button** hat unter seinen Optionen „Linkbeziehung“ mit `nofollow`, `sponsored` und `ugc`; die **Link-Karte** (Link mit Vorschau) bietet dieselben drei Schalter im Block-Menü. Neue Blöcke folgen denselben Voreinstellungen wie neue Links, sobald die Adresse feststeht (seit 4.5.0). Gespeichert wird `data.rel` nur, wenn etwas gewählt ist; ausgegeben wird der Wert vor `noopener noreferrer`. Die automatische Linkregel gekennzeichneter Beiträge (Anzeige) ergänzt `sponsored` unabhängig davon.

### Revisionen und Autosave

| Typ | Anzeige | Entsteht |
|---|---|---|
| `manual` | „Gespeichert“ | bei jedem manuellen Speichern mit geändertem Stand |
| `autosave` | „Autosave“ | durch den Autosave, höchstens alle 10 Minuten je Beitrag |
| `restore` | „Wiederhergestellt“ | bei „Diese Version wiederherstellen“ |
| `baseline` | „Ausgangsstand“ | vor der ersten erfassten Änderung bzw. vor einer Wiederherstellung, falls der aktuelle Stand noch nicht gesichert ist |
| `legacy` | „Ältere Version“ | Revisionen aus Versionen vor 4.0.0 |
| `conflict` | „Konflikt, nicht übernommen“ | wenn ein Speichern an einem Konflikt endet; enthält die eigene, nicht übernommene Fassung |

- Eine Revision enthält Titel, Slugs, Inhalte (Editor.js-JSON) und Auszüge DE/EN, Beitragsbild, Meta-Titel und -Beschreibung, Kategorie, Tags, Autor-Anzeige, Status und Datumswerte des Beitrags sowie Bearbeiter (`created_by`) und Zeitpunkt (`created_at`). Identische Stände werden über einen SHA-1-Fingerabdruck erkannt und nicht doppelt gespeichert.
- Pro Beitrag bleiben die **letzten 30** Revisionen erhalten; ältere werden beim Speichern entfernt. Das gilt auch für Revisionen aus Versionen vor 4.0.0 (bis dahin unbegrenzt): Die erste neue Revision nach dem Update (Speichern, Autosave oder Wiederherstellung) kürzt den Verlauf des Beitrags auf 30 Einträge.
- Seit 4.5.0 steht bei einer Revision ihre Quelle, wenn sie nicht von einer Person stammt: *Quelle: Import*, *API*, *KI* oder *System* (Cron, Konsole). Beim Ausgangsstand vor einem Import heißt es *Ersetzt durch Import*. Ältere Revisionen haben keine Angabe. Seiten, Einträge eigener Inhaltstypen und Sprachfassungen zeigen dieselbe Angabe.
- **Autosave** läuft nur für gespeicherte Beiträge und nur nach Änderungen, höchstens jede Minute. Entwürfe werden selbst gespeichert, die Kopfleiste zeigt „Gespeichert um HH:MM“. Bei veröffentlichten, geplanten und privaten Beiträgen landet der Zwischenstand seit 4.5.0 in der [Arbeitsfassung](#arbeitsfassung) („Arbeitsfassung gesichert um HH:MM“) und nicht mehr als Revision; der Beitrag bleibt unverändert.
- Das Panel **Revisionen** listet Zeitpunkt, Autor und Typ. **Vergleichen** stellt die Revision ihrer Vorgängerversion gegenüber: Titel und Meta-Felder als Wort-Diff, der Editor.js-Inhalt Block für Block mit markierten Ergänzungen und Löschungen.
- **Diese Version wiederherstellen** übernimmt Titel, Inhalte, Auszüge, Beitragsbild, Meta-Felder, Kategorie, Tags und Autor-Anzeige der Revision. Status, Slugs und Datumswerte bleiben unverändert. Vorher wird der aktuelle Stand gesichert; die Wiederherstellung wird als neue Revision abgelegt, es wird nie Historie gelöscht. Existiert die damalige Kategorie nicht mehr, bleibt die aktuelle erhalten. Weitere Kategorien und die Angaben für Suchmaschinen und soziale Netze (Canonical, Robots, OG, Twitter/X, Fokus-Keyphrase) gehören nicht zur Revision und bleiben auf dem aktuellen Stand; das steht vor dem Wiederherstellen in der Rückfrage und danach in der Meldung. Eine Arbeitsfassung bleibt dabei bestehen und steht weiter im Editor; auch das sagen Rückfrage und Meldung. War ein Beitrag früher auf `noindex` gestellt, ist er es nach dem Wiederherstellen also nicht wieder.
- **In die Arbeitsfassung laden** (4.5.0) übernimmt dieselben Angaben bei veröffentlichten, geplanten und privaten Beiträgen in die Arbeitsfassung; Besucher sehen davon nichts, bis du sie veröffentlichst. Die Rückfrage nennt die Änderungen der Arbeitsfassung, die dabei wegfallen können. Nicht gespeicherte Eingaben im Editor gehen verloren. Hat inzwischen jemand Felder geändert, die ersetzt würden, lehnt der Server ab und nennt sie; lade den Editor dann neu. Entspricht die Version der veröffentlichten Fassung, entfällt eine vorhandene Arbeitsfassung.

### Arbeitsfassung

Seit 4.5.0 lassen sich Änderungen an veröffentlichten, geplanten und privaten Beiträgen speichern, ohne dass Besucher sie sehen. Entwürfe und eingereichte Beiträge speichern wie bisher direkt.

| Beitrag | Schaltflächen |
|---|---|
| ohne Arbeitsfassung | **Aktualisieren** (sofort sichtbar, wie bisher), **Als Arbeitsfassung speichern** |
| öffentlich, mit Arbeitsfassung | **Änderungen veröffentlichen**, **Arbeitsfassung speichern** |
| geplant oder privat, mit Arbeitsfassung | **Änderungen übernehmen** (Status und Termin bleiben), **Arbeitsfassung speichern**, **Planen**, **Veröffentlichen** |
| abgelaufen und zum Entwurf zurückgestuft, mit Arbeitsfassung | **Änderungen übernehmen** (es gilt der Status im Editor), **Arbeitsfassung speichern** |

- Gibt es eine Arbeitsfassung, zeigt der Editor sie; ein Hinweis nennt Zeitpunkt, Person und welche Felder der anderen Sprache sie ändert. Dort stehen **Unterschiede ansehen**, **Veröffentlichte Fassung ansehen** und **Verwerfen** (mit Rückfrage). **Vorschau** zeigt dann die gespeicherte Arbeitsfassung in einem neuen Fenster, die **Live-Vorschau** deine Eingaben. Dort legst du auch [Vorschau-Links](REVIEW.md#vorschau-link) zum Weitergeben an und lässt die Änderung [prüfen](REVIEW.md#änderungen-prüfen-lassen). Die Beitragsliste zeigt neben dem Status „Arbeitsfassung“ oder „Änderung in Prüfung“.
- Einen Block, den der Editor nicht kennt, etwa von einem abgeschalteten Plugin, zeigt er als Platzhalter und speichert ihn unverändert mit. Rückgängig, Kopieren, Ausschneiden und Einfügen im selben Editor behalten ihn ebenfalls. Das gilt auch ohne Arbeitsfassung und in Seiten, eigenen Einträgen, Wissensdatenbank und Übersetzungen.
- Ohne Änderung gegenüber der veröffentlichten Fassung entsteht keine Arbeitsfassung. Dass der Editor älteren Text beim Laden umschreibt, zählt nicht als Änderung.
- Status, Veröffentlichungsdatum, geplanter Termin im Redaktionskalender, „Als neu behandeln“ und die Angaben zur Freigabe gehören nicht dazu. Beim Speichern der Arbeitsfassung bleiben sie unverändert, ein Hinweis sagt es; beim Veröffentlichen werden sie in einem Schritt mit gespeichert. Es zählt nur, was du selbst geändert hast: Hat inzwischen jemand den Beitrag zurückgezogen oder den Termin verschoben, bleibt es dabei. Habt ihr beide dieselbe Angabe geändert, zeigt eine Rückfrage beide Werte.
- Bei geplanten Beiträgen erscheint zum Termin die gespeicherte Fassung, nicht die Arbeitsfassung.
- Fehlt eine gewählte Kategorie inzwischen, fällt sie beim Veröffentlichen weg; neue Schlagwörter werden erst dann angelegt. Beides steht vorher im Hinweis.
- **Zu zweit:** Wer die deutsche Ansicht speichert, ersetzt nur deutsche und gemeinsame Angaben, die englische entsprechend. Haben zwei Personen dieselbe Angabe geändert, fragt der Editor je Feld, welcher Text gilt; vorausgewählt ist nichts. Du kannst die Fragen auch nacheinander beantworten, gegebene Antworten bleiben gewählt. Gespeichert wird, sobald alle beantwortet sind. Offene Fragen bleiben auch stehen, wenn du dazwischen eine andere Aktion auslöst oder die Sprache wechselst. Dieselbe Frage kommt, wenn jemand deinen Wert in der Arbeitsfassung auf den veröffentlichten zurückgesetzt oder einen Wert ersetzt hat, den du selbst dort gesichert hast.
- **Ungesehene Änderungen:** Stehen in der Arbeitsfassung Änderungen, die dein Editor noch nicht gezeigt oder im Hinweis genannt hat, auch in der anderen Sprache, wird nicht veröffentlicht. Der Editor nennt sie und klappt die Unterschiede auf; der nächste Klick veröffentlicht. Das gilt auch, wenn die Arbeitsfassung ein Feld auf einen Wert zurücksetzt, den dein Editor noch als veröffentlicht kennt. Beim **Verwerfen** gilt dasselbe.
- **Veröffentlichte Fassung geändert:** Andere Angaben werden still übernommen, auch einzelne eigene Felder. Wurde dasselbe Feld auf beiden Seiten geändert, wählst du zwischen „Arbeitsfassung“ und „Veröffentlichte Fassung“; vorher wird nichts veröffentlicht.
- **Arbeitsfassung weg:** Hat jemand sie verworfen oder veröffentlicht, während dein Fenster offen war, wählst du je Feld zwischen deiner Eingabe und der gespeicherten Fassung. Vorher wird nichts gespeichert.
- **Altes Fenster:** Hast du einen Entwurf offen, den inzwischen jemand veröffentlicht hat, sagt die Rückfrage beim Speichern, wenn der Inhalt dadurch offline ginge. Nach **Veröffentlichen** bleibt er nach der Bestätigung veröffentlicht.
- Eine Auswahl gilt nur für die Werte, die die Rückfrage gezeigt hat. Hat sich einer davon inzwischen geändert oder hast du danach weitergetippt, fragt der Editor noch einmal. Nur „Meine Eingabe“ gilt auch für den weitergetippten Text.
- **Eigene Felder**, die nur eine andere Rolle bearbeitet, bleiben unverändert erhalten. Hat die Arbeitsfassung eines davon geändert, steht im Vergleich „Weitere Felder geändert“ ohne den Wert. Dasselbe gilt für gelöschte Felder, weil sich ihre Rolle nicht mehr feststellen lässt, auch im Versionsvergleich.
- Lehnt der Server das Veröffentlichen ab, etwa wegen der Checkliste, bleiben die Eingaben in der Arbeitsfassung.
- „DE nach EN kopieren“ schreibt in die Arbeitsfassung, wenn es eine gibt, sonst in den Beitrag. Hat jemand die englischen Texte inzwischen geändert oder die Arbeitsfassung, die dein Editor zeigt, verworfen oder veröffentlicht, wird nicht kopiert; deine Eingaben bleiben im Editor. Das gilt auch für Entwürfe und solange eine andere Person den Beitrag bearbeitet. Der ersetzte englische Text eines Beitrags steht in den Versionen.
- **Freigeben** im Bereich *Freigabe* gilt für die gespeicherte Fassung und geht erst, wenn du eine vorhandene Arbeitsfassung übernommen oder verworfen hast.
- Neue Verweise auf Uploads, die noch keinem Inhalt zugeordnet sind (`articles/temp/`, `pages/temp/`, `hub-sites/temp/`, `events/temp/`), lehnt die Arbeitsfassung ab; erlaubt sind sie nur in `articles/temp/`: für Administratoren jede, für Konten mit `content.editors` seit 4.6.1 die selbst hochgeladenen. Beim direkten Speichern gilt das für diese Konten ebenso. Andere Ordner namens „temp“ sind nicht betroffen.
- **Im Umfeld:** Bilder und Blockvorlagen, die nur in der Arbeitsfassung stehen, gelten als verwendet. Im Papierkorb bleibt sie erhalten, endgültiges Löschen entfernt sie. Exportpakete enthalten nur die gespeicherte Fassung, der Bericht nennt die Zahl der Arbeitsfassungen. Importe (Pakete, SEO-CSV, WordPress) schreiben in den Beitrag, lassen die Arbeitsfassung stehen und nennen sie im Bericht.
- **Mitglieder:** Speichert ein Mitglied seinen Entwurf, kommen Angaben, die sein Formular nicht zeigt, aus der Arbeitsfassung der Redaktion, falls es eine gibt.

Alles funktioniert ohne JavaScript. Die Eingabetaste in einem Textfeld speichert die Arbeitsfassung, sie veröffentlicht nicht.

Für Erweiterungen: Das Formular schickt `draft_version` (gelesene Fassung), `draft_read` (Prüfsumme je Feld, daran erkennt der Server eigene Änderungen; ein `+` kennzeichnet Werte, die nur in der Arbeitsfassung stehen), `draft_controls` (Status und Termine beim Öffnen) und `save_target` (`draft` oder `publish`). Die Rückfragen ergänzen `draft_confirm` und `draft_choice_shown` mit den Prüfsummen der gezeigten Werte, dazu `draft_input_shown` mit denen der eigenen Eingaben, ein abgelehntes Verwerfen `draft_compared`. Alle Prüfsummen hängen von einem Schlüssel der Installation und vom Beitrag ab; nachrechnen lassen sie sich nur auf dem Server. Fehlt `draft_version`, speichert der Editor direkt; fehlt eine der anderen Angaben oder ist sie unlesbar, fragt er nach. Die Arbeitsfassung enthält den Text wie die Zeile, auch Blöcke, die der Server nicht kennt; bereinigt wird bei der Ausgabe. Die Anfragen verarbeitet `DraftEditor`, die Speicherung `ContentDraftService` ([SERVICES.md](../../core/SERVICES.md)), Hooks stehen in [HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md).

### Gleichzeitiges Bearbeiten

Seit 4.4.0 schützt der Editor für Beiträge und Seiten davor, dass zwei Personen sich gegenseitig Text überschreiben.

- **Sperre:** Wer den Editor öffnet, hält den Inhalt. Der Browser meldet sich alle 45 Sekunden; nach 150 Sekunden ohne Meldung ist der Inhalt wieder frei. Beim Verlassen des Editors wird er sofort frei. Die Listen zeigen „… bearbeitet gerade“.
- **Zweite Person:** Sie sieht oben im Editor, wer den Inhalt offen hat, und kann übernehmen, neu laden oder zurückgehen. Solange sie nicht übernimmt, läuft bei ihr kein Autosave. Die erste Person bekommt nach einer Übernahme einen Hinweis.
- **Konflikt:** Jedes Speichern nennt die Fassung, mit der der Editor geöffnet wurde. Ist der gespeicherte Stand neuer, wird nichts überschrieben. Der Editor bleibt mit den eigenen Eingaben offen, nennt Person und Zeitpunkt und zeigt die Unterschiede, bei Beiträgen auch in Terminen, Kategorien und SEO-Angaben. „Meine Fassung speichern“ überschreibt dann bewusst.
- **Kein Verlust:** Beim bewussten Überschreiben liegt die ersetzte Fassung in den Revisionen, bei Beiträgen auch die abgewiesene. Eine Bestätigung gilt nur für die gezeigte Fassung; kommt dazwischen eine weitere, fragt der Editor erneut.
- **Sprachen:** Deutsche und englische Texte werden getrennt verglichen. Wer nur die englische Fassung bearbeitet, bekommt keinen Konflikt wegen einer deutschen Änderung. Gemeinsame Angaben wie Status, Kategorie oder Beitragsbild zählen für beide.
- **Ohne JavaScript** wirkt die Konfliktprüfung beim Speichern weiter; nur die laufenden Meldungen entfallen. Bei Beiträgen geht auch **Bearbeitung übernehmen** ohne JavaScript; die Eingaben bleiben dabei im Editor und werden nicht gespeichert. Formulare ohne die Fassungsangabe (ältere Plugins, Import) speichern wie bisher.

Seit 4.4.6 prüfen auch Tabellen, Hub-Sites und ihre Templates, Theme-Menüs, Wissensdatenbank, Block-Vorlagen und Einträge eigener Inhaltstypen beim Speichern, ob der Stand inzwischen geändert wurde. Dort gibt es keine Sperre und keine Gegenüberstellung: Das Formular bleibt mit den Eingaben offen, **Gespeicherten Stand in neuem Tab öffnen** zeigt die fremde Fassung, **Trotzdem speichern** ersetzt sie.

### Notizen und Aufgaben (4.5.1)

Unter dem Editor steht die Karte **Notizen**: Hinweise und Aufgaben für die Redaktion, am ganzen Beitrag oder an einem Block (Blockmenü *Notiz*). Sie erscheinen nicht auf der Website. Alles Weitere steht in [NOTES.md](NOTES.md).

### Release-Pakete (4.5.1)

Beiträge lassen sich aus Editor und Liste in ein Paket aufnehmen und erscheinen dann zusammen mit anderen Inhalten. Solange ein Beitrag zu einem offenen Paket gehört, lässt er sich nicht einzeln veröffentlichen ([RELEASES.md](RELEASES.md)).

### Editor-API (`/admin/post-editor-api`)

| Methode | Aktion | Zweck |
|---|---|---|
| GET | `revisions&post_id=…` | Revisionsliste |
| GET | `compare&post_id=…&revision_id=…` | Vergleich mit der Vorgängerversion |
| GET | `token` | frisches CSRF-Token (nur bei gleicher Herkunft) |
| GET | `draft_compare&post_id=…` | Arbeitsfassung gegen die veröffentlichte Fassung (4.5.0); andere Inhalte mit `content_type`, `content_id` und `content_locale` |
| POST | `autosave` | Autosave mit den Formulardaten des Editors |
| POST | `restore` (`post_id`, `revision_id`, optional `target=draft`) | Version wiederherstellen oder in die Arbeitsfassung laden. Mit `target=draft` gehören `draft_version`, `draft_read` und `edit_session` aus dem Formular dazu; ohne sie ersetzt der Server nichts |
| POST | `draft_preview` (`content_type`, `content_id`, optional `content_locale`, `locale`) | leitet auf eine kurzlebige Vorschau der Arbeitsfassung um (4.5.0); Recht am Inhalt nötig |
| POST | `lock_ping`, `lock_takeover`, `lock_release` (`content_type`, `content_id`) | Bearbeitungssperre verlängern, übernehmen, freigeben |

Voraussetzungen: angemeldet und `isAdmin()`; lesen mit `posts.view`, `edit_own_posts`, `edit_all_posts` oder `posts.edit`, schreiben nur mit einer der Bearbeiten-Capabilities. POST-Aktionen verlangen das CSRF-Token der Aktion `admin_post_editor`. Mit `edit_own_posts` gelten wie im Editor nur eigene Beiträge. Antworten sind JSON (`success`, `error`, ggf. `code: "csrf"`). Autosave und `restore` auf einer überholten Fassung antworten mit HTTP 409 und `code: "edit_conflict"`; hat jemand dieselbe Angabe der Arbeitsfassung geändert oder sie verworfen, mit `code: "draft_conflict"`, `"draft_changed"` oder `"draft_missing"`.

### Kategorien (`/admin/post-categories`)

- Hierarchisch (`parent_id`, `sort_order`), Slugs für DE und EN (`slug`, `slug_en`).
- Aktionen: `save_category`, `delete_category`, `delete_categories_with_replacement`, `bulk_delete_categories`.
- **Ersatzkategorie:** Beim Löschen kann eine Ersatzkategorie gewählt werden; zugeordnete Beiträge und seit 4.6.1 auch Seiten werden umgehängt. Eine hinterlegte `replacement_category_id` erlaubt das gesammelte Löschen markierter Kategorien.
- Bei Neuinstallationen legt das Modul Standard-Kategoriebäume an (u. a. Microsoft‑365-Themen).
- Die Archiv-URL-Basis ist unter *Einstellungen → Inhalte* konfigurierbar (Standard `/kategorie/<slug>` bzw. `/en/category/<slug>`).
- Das Kategoriearchiv zeigt die veröffentlichten Beiträge der Kategorie und ihrer Unterkategorien, als Haupt- oder Zusatzkategorie, neueste zuerst (Veröffentlichungsdatum, ohne Datum das Erstelldatum; bei gleichem Datum der neuere Beitrag zuerst). Seit 4.3.5 liest es dafür nur die Beiträge der Kategorie über die Indizes von `category_id` und `cms_post_category_rel`, nicht mehr alle veröffentlichten Beiträge (50.000 Beiträge: rund 0,6 s weniger je Aufruf).

### Tags (`/admin/post-tags`)

- Aktionen: `save_tag`, `delete_tag`, `bulk_delete_tags`, jeweils optional mit Ersatz-Tag.
- Der Editor sucht ein eingetragenes Schlagwort zuerst nach dem Namen (Groß- und Kleinschreibung egal), dann nach dem Slug und benennt vorhandene nie um. „C“, „C#“ und „C++“ sowie „.NET“ und „NET“ sind eigene Schlagwörter mit eigenen Adressen (`c`, `c-sharp`, `c-plus-plus`); „Azure AD“ und „Azure-AD“ bleiben eines, ebenso „#PowerShell“ und „PowerShell“.
- Archiv-Basis Standard `/tag/<slug>` (DE und EN), konfigurierbar unter *Einstellungen → Inhalte*. Kategorie- und Tag-Basis müssen sich unterscheiden.

### Permalinks

Die Beitrags-URL folgt der Struktur aus *Einstellungen → Inhalte* (`setting_post_permalink_structure`):

| Preset | Struktur |
|---|---|
| `blog` (Standard) | `/blog/%postname%` |
| `slug` | `/%postname%` |
| `year` | `/%year%/%postname%` |
| `dated` | `/%year%/%monthnum%/%day%/%postname%` |
| `custom` | frei, Platzhalter `%year%`, `%monthnum%`, `%day%`, `%postname%` |

### Datenmodell

`cms_posts` (inkl. `title_en`, `slug_en`, `content_en`, `excerpt_en`, `featured_image`, `meta_title`, `meta_description`, `author_display_name`, `author_display_url`, `post_template`, `post_meta_json`, `published_at`, `content_updated_at`; Kennzeichnung „Anzeige“ in `post_meta_json` unter `_cms.sponsored`), `cms_post_categories`, `cms_post_tags`, `cms_post_tag_rel`, `cms_post_category_rel`, `cms_post_revisions` (seit Schema v24 mit `revision_type`, `fingerprint` und den Spalten für Beitragsbild, Meta-Felder, Kategorie, Tags und Autor-Anzeige, siehe [DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md#schema-v24)). Fehlende Spalten ergänzt das Modul in älteren Installationen per `ALTER TABLE`; die Prüfung läuft einmal je Codestand (`runSchemaOnce`), nicht bei jeder Anfrage.

### Gültigkeit: Ablauf und Wiedervorlage

Gilt für Beiträge und Seiten (Panel *Veröffentlichung*, Gruppe „Gültigkeit“) und Wissensdatenbank-Einträge (Seitenspalte des Editors; dort heißt Zurückstufen „inaktiv“):

- **Ablaufdatum** (Datum, optional Uhrzeit): Ist es erreicht, stuft der stündliche Cron einen veröffentlichten Inhalt auf *Entwurf* zurück (Frontend 404, Sitemap und Suche ohne Eintrag, Cache wird geleert). Mit der Einstellung *Beiträge & Sites → Bei Ablauf: „Sichtbar lassen, nur Hinweis“* bleibt er sichtbar. Der Autor erhält einen Hinweis, Hook `cms_content_expired`. Je Lauf werden höchstens 100 Inhalte je Typ verarbeitet; der Rest folgt im nächsten Lauf. Seit 4.4.6 lehnen Editor, Freigabe, Sammelaktion und Redaktionskalender eine Veröffentlichung ab, deren Ablaufdatum schon erreicht ist: Ändere oder leere es zuerst. Gelangt ein abgelaufener Inhalt auf anderem Weg wieder online (Import, Wiederherstellen aus dem Papierkorb), stuft ihn der nächste Lauf erneut zurück; bei „Sichtbar lassen, nur Hinweis“ gilt beides nicht.
- **Wiedervorlage** (Datum): keine Statusänderung. Am Stichtag meldet der tägliche Cron den Inhalt einmal (Hinweis an den Autor, Hook `cms_content_review_due`). „Als geprüft markieren“ setzt die nächste Wiedervorlage auf heute + Intervall (*Beiträge & Sites → Wiedervorlage nach „Geprüft“*, Standard 12 Monate).
- **Antwort im Frontend:** Zurückgestufte, abgelaufene Beiträge und Seiten liefern 404 oder, Einstellung *Antwort für zurückgestufte Inhalte*, **410 Gone** (Suchmaschinen entfernen sie schneller). Für die Wissensdatenbank bleibt es bei 404.
- **Übersicht:** Wiedervorlagen erscheinen im Redaktionskalender (eigene Farbe, nicht verschiebbar), das Dashboard zeigt die Karte **„Fällige Prüfungen“**.

### Hinweise

- Beiträge mit Veröffentlichungsdatum in der Zukunft erscheinen weder im Frontend noch in Archiven, Suche oder Sitemap, bis der Zeitpunkt erreicht ist. Zentral dafür ist der SQL-Helfer `cms_post_publication_where()` (`CMS/includes/functions/options-runtime.php`).
- Gelöschte Beiträge landen im Papierkorb und lassen sich dort wiederherstellen; endgültig gelöscht wird erst über „Endgültig löschen“, „Papierkorb leeren“ oder die automatische Leerung ([TRASH.md](TRASH.md)).
- Aus WordPress importierte Beiträge (Plugin `cms-importer`) können fehlerhafte Slugs enthalten; *Einstellungen → Inhalte → Importierte Slugs reparieren* korrigiert sie.

### Verwandte Dokumente

[PAGES.md](PAGES.md) · [REVIEW.md](REVIEW.md) · [BLOCK-TEMPLATES.md](BLOCK-TEMPLATES.md) · [COMMENTS.md](COMMENTS.md) · [SETTINGS.md](SETTINGS.md) · [../../theme/THEME-DEVELOPMENT.md](../../theme/THEME-DEVELOPMENT.md)
