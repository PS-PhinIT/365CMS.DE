# 365CMS Projektdokumentation | Admin: Seiten

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable
> **Route:** `/admin/pages` | **Capability:** `manage_pages` | **CSRF-Aktion:** `admin_pages`

## English (summary)

Static pages are managed at `/admin/pages` (entry `CMS/admin/pages.php`, logic in `CMS/admin/modules/pages/PagesModule.php`, views `CMS/admin/views/pages/list.php` and `edit.php`). The entry is rendered through the shared section shell (`CMS/admin/partials/section-page-shell.php`) which handles CSRF, flash messages and Post/Redirect/Get.

- Views: `list` (default) and `edit` (`?action=edit&id=<id>`, optional `&lang=en`).
- POST actions: `save`, `delete`/`trash`, `restore`, `delete_permanently`, `empty_trash`, `bulk`, `switch_locale`, `copy_de_to_en`, `draft_discard`, `draft_revision`, `edit_takeover`, `workflow`.
- Working copies (4.5.0): published, scheduled and private pages can be edited without going live, as for posts ([POSTS.md](POSTS.md#arbeitsfassung)). Pages have no autosave.
- Bulk actions: `delete`/`trash` (move to trash), `restore`, `delete_permanently`, `publish`, `draft`, `set_category`, `clear_category` (max. 200 IDs per request).
- Bilingual content: `title`/`title_en`, `slug`/`slug_en`, `content`/`content_en` (Editor.js JSON).
- Revisions are stored in `cms_page_revisions` and displayed as a field diff in the editor.
- Optional AI helpers (translation, SEO metadata) appear only when the `ai_services` module and the matching features are enabled.

## Deutsch

### Überblick

Die Seitenverwaltung pflegt statische Inhalte wie „Über uns“, Leistungsseiten oder Landing-Unterseiten. Seiten sind, anders als Beiträge, nicht datiert, haben keine Tags und erscheinen nicht in Archiven. Sie können aber einer Kategorie zugeordnet werden (dieselbe Tabelle `cms_post_categories` wie bei Beiträgen).

| Bestandteil | Datei |
|---|---|
| Einstieg / Controller | `CMS/admin/pages.php` |
| Fachlogik | `CMS/admin/modules/pages/PagesModule.php` |
| Listenansicht | `CMS/admin/views/pages/list.php` |
| Editor | `CMS/admin/views/pages/edit.php` |
| Gemeinsame Editor-Partials | `CMS/admin/views/partials/content-*.php`, `featured-image-picker.php`, `edit-guard.php`, `live-preview.php` ([Live-Vorschau](POSTS.md#live-vorschau)) |
| Editor-Oberfläche | `CMS/assets/js/post-editor/page-editor.js`, `edit-guard.js`, `live-preview.js`, `CMS/assets/css/admin-editor-tools.css` |
| Request-Shell | `CMS/admin/partials/section-page-shell.php` |
| Frontend-Ausgabe | `CMS/core/PageManager.php`, `CMS/core/Routing/PublicRouter.php` |

### Aufruf und Berechtigung

- Zugriff nur für Administratoren mit Capability `manage_pages` (`cms_admin_pages_can_access()`); andernfalls Umleitung auf `/`.
- Der Link „KI-Einstellungen“ im Editor erscheint nur mit `manage_settings` und wenn die Adminseite `ai-settings` im Modul-Manager aktiviert ist.

### Listenansicht (`/admin/pages`)

- **Filter:** `?status=published|pending|draft|private|trash`, `?category=<id>`, Suche über `?q=`. Unbekannte Werte werden verworfen. `trash` zeigt den Papierkorb ([TRASH.md](TRASH.md)).
- **Seiten der Liste (seit 4.3.6):** 50 Seiten je Listenseite (`?per_page=100` oder `200`), Seitenleiste mit Gesamtzahl, `?page=<n>`; sortiert nach Erstellungsdatum und ID. Bis 4.3.5 zeigte die Liste höchstens die neuesten 200 Seiten. Filter und Suche behalten die gewählte Seitengröße. Die Statuskacheln zählen in einer Abfrage, die Zeilenaktionen teilen sich ein Formular.
- **Sammelaktionen:** Auswahl per Checkbox, dann `bulk_action`:
  - `publish` / `draft`: Status setzen
  - `set_category` / `clear_category`: Kategorie zuweisen bzw. entfernen
  - `delete` / `trash`: in den Papierkorb verschieben
  - `restore`, `delete_permanently`: in der Papierkorb-Ansicht wiederherstellen bzw. endgültig löschen
- Es werden maximal **200 IDs** pro Anfrage verarbeitet; nicht existierende IDs werden übersprungen.

### Editor (`/admin/pages?action=edit[&id=…][&lang=en]`)

| Feld | Hinweis |
|---|---|
| Titel / Slug (DE, EN) | Slug wird bei leerem Feld aus dem Titel erzeugt; EN-Slug ist optional (`NULL`, wenn leer). Seit 4.3.6 darf ein DE-Slug nicht mit dem EN-Slug einer anderen Seite übereinstimmen (und umgekehrt); das Speichern meldet dann „Dieser Slug ist bereits vergeben.“ |
| Inhalt (DE, EN) | Editor.js-JSON. Der lokale Editor.js-Runtime wird über `EditorJsService::getPageAssets()` geladen; schlägt die Initialisierung fehl, greift ein clientseitiger Fallback. |
| Status | `draft`, `published`, `private`. Standardwert aus *Einstellungen → Inhalte* (`setting_page_default_status`). |
| Titel ausblenden (`hide_title`) | Unterdrückt die H1 im Theme. |
| Titel im Inhaltsverzeichnis (`show_title_toc`) | Nimmt den Seitentitel als ersten TOC-Eintrag auf. |
| Kategorie | Optional, aus `cms_post_categories`. |
| Beitragsbild | Medienauswahl über `featured-image-picker.php`; Referenzen werden normalisiert. |
| Meta-Titel / Meta-Beschreibung | Direkt in der Seite gespeichert; Platzhalter wie `%title%` oder `%%sitename%%` werden seit 3.4.08 bei der Ausgabe aufgelöst. |
| Erweiterte SEO-Felder | Fokus-Keyphrase, Keywords, Canonical, Robots (index/follow), Open Graph, Twitter Card, Schema-Typ (Standard `WebPage`), Sitemap-Priorität/-Frequenz, Hreflang-Gruppe: nur sichtbar, wenn das Modul `seo` aktiv ist (`admin-seo-editor.js`). |
| „Inhalt aktualisiert am“ | Optionales Datum/Uhrzeit (`content_updated_at`) für die sichtbare Aktualisierungsangabe. |
| Seitenvorlage (`page_template`) | Auswahl aus `page_templates` der `theme.json` des aktiven Themes (Fallback „Standard“). Zusatzfelder der gewählten Vorlage werden vor dem Speichern validiert und als JSON in `page_meta_json` abgelegt; inaktive Vorlagen-Panels sind deaktiviert. Formulare ohne Vorlagenfeld (ältere Plugins) lassen Vorlage und Zusatzfelder unverändert. Änderungen erzeugen eine Revision und erscheinen im Revisionsvergleich. |

**Seitenvorlagen:** `PageTemplateService` akzeptiert nur registrierte Vorlagen-IDs und vorhandene PHP-Dateien im Theme-Hauptverzeichnis. Zusatzfelder, einschließlich `array-of-objects` mit höchstens 20 Einträgen, werden vor Datenbankänderungen validiert; ungültige JSON-Werte, nicht erlaubte URLs und ungültige Werte führen zu einem sichtbaren Fehler. Inaktive Panels und Controls sind deaktiviert, damit gleichnamige Felder keine aktiven Werte überschreiben. Nicht gespeicherte Werte bleiben bei Sprachwechsel und Fehleranzeige erhalten; ältere Requests ohne `page_template` bewahren die vorhandene Auswahl und Metadaten.

**Arbeitsfassung (4.5.0):** Änderungen an veröffentlichten, geplanten und privaten Seiten kannst du mit **Als Arbeitsfassung speichern** ablegen, ohne dass Besucher sie sehen; **Änderungen veröffentlichen** übernimmt sie. Schaltflächen, Rückfragen und Vergleich arbeiten wie bei Beiträgen, siehe [POSTS.md](POSTS.md#arbeitsfassung). Für Seiten gilt außerdem:

- Zur Arbeitsfassung gehören Seitenvorlage samt Zusatzfeldern, Kategorie, Seitenbild, „Titel ausblenden“ und „Titel im Inhaltsverzeichnis“. Ein geänderter Slug gilt erst nach dem Veröffentlichen; dann entsteht auch die Weiterleitung.
- Seiten werden nicht automatisch gespeichert. Die Arbeitsfassung entsteht nur mit der Schaltfläche.
- **In die Arbeitsfassung laden** im Bereich der Versionen übernimmt Titel, Inhalte, Seitenvorlage und eigene Felder einer früheren Version. Alle übrigen Angaben bleiben, auch Slug, Status und Termine.
- Schreibt der Bereich *Rechtstexte* eine zugeordnete Seite neu, bleibt die Arbeitsfassung bestehen. Hast du denselben Inhalt geändert, fragt der Editor vor dem Veröffentlichen, welcher gilt.
- Die Seitenliste zeigt das Kennzeichen „Arbeitsfassung“ oder „Änderung in Prüfung“. Vorschau und Freigabe beschreibt [REVIEW.md](REVIEW.md#änderungen-prüfen-lassen).

**Sprachumschaltung:** Der Button „DE/EN“ sendet `switch_locale:de|en`. Die Seite wird *ohne Speichern* mit den aktuellen Formularwerten in der anderen Sprache neu gerendert, damit keine Eingaben verloren gehen.

**DE → EN kopieren** (`copy_de_to_en`): Übernimmt Titel und Inhalt der deutschen Fassung in die englischen Felder. Editor.js-Block-IDs werden dabei entfernt, damit es keine doppelten IDs gibt. Die Seite muss vorher gespeichert sein. Mit Arbeitsfassung landet die Kopie dort. Seit 4.5.0 wird nicht kopiert, solange eine andere Person die Seite bearbeitet oder wenn jemand die englischen Texte seit dem Öffnen geändert hat; deine Eingaben bleiben stehen.

**Revisionen:** Bei jedem Speichern entsteht ein Eintrag in `cms_page_revisions`. Der Editor zeigt die letzten Revisionen mit Autor, Zeitpunkt, geänderten Feldern und einer Gegenüberstellung „Aktuell / Revision“ (Text-Diff bzw. Block-Zusammenfassung für Editor.js-Inhalte).

**Weiterleitung nach Slug-Änderung:** Seit 4.4.6 entsteht sie nur, wenn die Seite vorher veröffentlicht war. Entwürfe belegen ihre alte Adresse nicht mehr.

**Gleichzeitiges Bearbeiten:** Bearbeitungssperre und Konfliktwarnung arbeiten wie bei Beiträgen, siehe [POSTS.md](POSTS.md#gleichzeitiges-bearbeiten). Die abgewiesene Fassung bleibt im Editor stehen; beim bewussten Überschreiben liegt die ersetzte Fassung in den Revisionen der Seite. „Bearbeitung übernehmen“ geht seit 4.5.0 auch ohne JavaScript, die Eingaben bleiben dabei stehen.

**Notizen und Aufgaben (4.5.1):** Die Karte **Notizen** unter dem Editor arbeitet wie bei Beiträgen, siehe [NOTES.md](NOTES.md).

**KI-Helfer (optional):**
- Übersetzung (`/admin/ai-translate-editorjs`, Token `admin_ai_editorjs_translation`): nur, wenn das Core-Modul `ai_services` aktiv ist.
- SEO-Metadaten (`/admin/ai-generate-seo-metadata`, Token `admin_ai_seo_metadata`): nur, wenn `ai_services_enabled`, `ai_seo_meta_enabled` und `ai_editorjs_enabled` aktiv sind und der aktive Provider für die Editor-Sprache freigegeben ist. Andernfalls zeigt der Editor einen Hinweis (z. B. „Die Sprache EN ist für den aktiven AI-Provider nicht freigegeben“).

### POST-Aktionen

| `action` | Wirkung | Weiterleitung |
|---|---|---|
| `save` | Validiert und speichert, legt Revision an | `/admin/pages?action=edit&id=<id>[&lang=en]` |
| `switch_locale:<de\|en>` | Rendert den Editor inline in der Zielsprache | keine (Inline-Render) |
| `copy_de_to_en` | Kopiert DE-Inhalte nach EN, mit Arbeitsfassung in diese | Editor in EN |
| `draft_discard` | Arbeitsfassung verwerfen (4.5.0) | Editor |
| `draft_workflow` | Arbeitsfassung einreichen, freigeben, zurückgeben oder zurückziehen, Vorschau-Links anlegen und widerrufen (4.5.0); der Schritt steht im gleichnamigen Feld | Editor |
| `draft_revision:<id>` | Frühere Version in die Arbeitsfassung laden (4.5.0) | Editor |
| `edit_takeover` | Bearbeitungssperre übernehmen, ohne zu speichern (4.5.0) | keine (Inline-Render) |
| `delete` / `trash` | Verschiebt die Seite in den Papierkorb | Liste mit vorherigem Statusfilter |
| `restore` / `delete_permanently` | Papierkorb: wiederherstellen bzw. endgültig löschen (bei verwendeten Inhalten mit Bestätigung) | Liste mit vorherigem Statusfilter |
| `empty_trash` | Papierkorb der Seiten leeren | `/admin/pages?status=trash` |
| `workflow` | Freigabe-Aktionen (Einreichen, Freigeben, Zurückgeben, Kommentar, Vorschau-Link), siehe [REVIEW.md](REVIEW.md) | Editor bzw. Liste |
| `bulk` | Sammelaktion (siehe oben) | `/admin/pages` |

Alle Formulare tragen das CSRF-Token der Aktion `admin_pages`. Bei Validierungsfehlern bleibt der Editor mit den eingegebenen Werten geöffnet und zeigt die Fehlerdetails an (`render_inline`). Nicht-skalare Eingaben werden mit Ausnahme des explizit validierten `page_meta`-Arrays zurückgewiesen.

### Datenmodell

- Tabelle `cms_pages` (Präfix aus `config/app.php`): `id`, `title`, `title_en`, `slug`, `slug_en`, `content`, `content_en`, `status`, `hide_title`, `show_title_toc`, `category_id`, `featured_image`, `meta_title`, `meta_description`, `content_updated_at`, `author_id`, Zeitstempel; lokale Erweiterung: `page_template` (VARCHAR 80), `page_meta_json` (TEXT).
- Revisionen: `cms_page_revisions`.
- SEO-Zusatzfelder: über `SEOService`/`SeoAnalysisService` (Meta-Speicher des SEO-Moduls).
- Details: [../../core/DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md).

### Frontend

Veröffentlichte Seiten werden über `PublicRouter` unter `/<slug>` bzw. `/en/<slug_en>` ausgeliefert. Seit 4.3.6 gelten für Seiten bei jeder Permalink-Struktur (auch der Standard-Struktur `/blog/%postname%`) dieselben Regeln wie für Beiträge (`Routing\ContentVisibility`):

- **Privat:** angemeldete Benutzer sehen die Seite; Anonyme erhalten 302 auf den Login mit Rücksprung (`/cms-login?redirect=…`, nicht cachebar). Bis 4.3.5 lieferten private Seiten außerhalb von `/%postname%` auch für Angemeldete 404.
- **Entwurf, geplant, eingereicht:** Vorschau für Autor, Administratoren und Rolle mit `manage_pages`, mit `X-Robots-Tag: noindex, nofollow` und `Cache-Control: private, no-store`; alle anderen erhalten 404.
- **Veröffentlicht mit Termin in der Zukunft (4.6.1):** Die Seite erscheint erst zum Termin, auch in Suche, Sitemap, Tabellen, `llms.txt`, API, Rechtstext-, Anmelde- und Kassenlinks, als Kontaktseite und im Theme. Bis dahin gilt sie wie ein Entwurf. Die Seitenliste zeigt „Erscheint am …“. Beim Update auf 4.6.1 nennt die Vorprüfung unter „Updates“ betroffene Seiten, zugeordnete Rechts- und Anmeldeseiten einzeln, bis keine davon mehr auf ihren Termin wartet. Wer einen Entwurf mit künftigem Termin veröffentlicht, veröffentlicht sofort.
- **Alte Adressen (4.6.1):** Eine gespeicherte Weiterleitung nennt ihr Ziel nur, wenn der Inhalt öffentlich ist. Bei privaten Inhalten führt sie Gäste zur Anmeldung, bei geplanten und Entwürfen antwortet sie mit 404.
- **Papierkorb:** immer 404.
- **EN-Slug:** Unter `/en/<slug>` gewinnt die Seite, deren EN-Slug passt, vor einer Seite mit gleichlautendem DE-Slug, unabhängig von der Reihenfolge in der Datenbank.
- **Datenbankfehler:** Scheitert die Abfrage der Seite an der Datenbank, antwortet der Router mit 503 und `Retry-After` statt 404, damit Suchmaschinen die Adresse nicht als entfernt werten. `PageManager::search()` liefert für leere Suchbegriffe seit 3.4.06 keine Treffer mehr. `PageManager::deletePage()` (Plugin-API) verschiebt seit 4.1.0 in den Papierkorb, mit denselben Hooks wie die Admin-Aktion; bis dahin löschte die Methode direkt ohne Papierkorb und Aufräumen. Shortcodes wie `[site-table id="…"]` und `[hub-site id="…"]` im Inhalt werden von `SiteTableService` ersetzt.

Bei `ThemeManager::render('page', …)` löst `PageTemplateService` die gespeicherte ID auf und stellt validierte Zusatzfelder unter `page['meta']` bereit. Unbekannte/fehlende Vorlagen, etwa nach einem Theme-Wechsel, fallen mit Protokollierung auf das Standardlayout zurück. Explizite Plugin-Template-Overrides bleiben bestehen. Schema und Revisions-Snapshots enthalten die Felder `page_template` und `page_meta_json`; Bestandsinstallationen erhalten idempotente Kompatibilitätsmigrationen.

### Status „Zur Prüfung“ und Gültigkeit

- **Status `pending`:** Wer `pages.publish` nicht besitzt (oder bei aktivem Vier-Augen-Prinzip keine eigene Seite freigeben darf), speichert „Veröffentlichen“, „Planen“ oder „Privat“ als Einreichung; der Bereich *Freigabe* im Editor bietet Freigeben/Zurückgeben, Verlauf und Vorschau-Link ([REVIEW.md](REVIEW.md)). Eingereichte Seiten sind nie öffentlich; Frontend und Sitemap fragen weiter `status = 'published'` ab.
- **Gültigkeit:** Panel *Veröffentlichung* → Gruppe „Gültigkeit“ mit **Ablaufdatum** (`expires_at`, stündlicher Cron stuft auf Entwurf zurück oder markiert nur; Frontend 404 oder 410 Gone) und **Wiedervorlage** (`review_due_at`, täglicher Hinweis an den Autor, „Als geprüft markieren“). Einstellungen unter *Einstellungen → Beiträge & Sites*; Ablauf und Hooks (`cms_content_expired`, `cms_content_review_due`) siehe [POSTS.md](POSTS.md#gültigkeit-ablauf-und-wiedervorlage) und [EDITORIAL-CALENDAR.md](EDITORIAL-CALENDAR.md).
- **Statuswechsel:** Jeder Statuswechsel beim Speichern, Freigeben oder per Sammelaktion löst `cms_content_status_changed` (`$type, $id, $from, $to, $userId`) aus; daraus entstehen die Webhook-Ereignisse `content.published` und `content.submitted` ([../system-settings/WEBHOOKS.md](../system-settings/WEBHOOKS.md)).
- **Links bearbeiten:** Adresse, neuer Tab und Linkbeziehung (`nofollow`, `sponsored`, `ugc` u. a.) über das Panel „Link-Eigenschaften“: Zeiger über den Link halten, **Strg+K** (macOS **⌘+K**) mit dem Cursor im Link oder „Link“ in der Auswahl-Leiste; Button und Link-Karte haben eine eigene „Linkbeziehung“ (seit 4.3.5, Bedienung in [POSTS.md](POSTS.md#links-im-editor-link-eigenschaften), Voreinstellungen für neue Links und Blöcke in [SETTINGS.md](SETTINGS.md#voreinstellungen-für-den-block-editor-seit-450)).
- **Block „Vorlagen“:** Seiten können wiederverwendbare Bausteine einbinden ([BLOCK-TEMPLATES.md](BLOCK-TEMPLATES.md)).
- **Block „Video“:** Videos fremder Anbieter und eigene Dateien mit Untertiteln ([VIDEO.md](VIDEO.md)).
- **Block „Zeitleiste“:** Chronologie mit bis zu 25 Einträgen (Jahr/Monat, Text, Bild oder Video) und Hover-Effekten ([TIMELINE.md](TIMELINE.md)).
- **Block „Vorfallsanzeige“:** Zeitstrahl für Störungen, Ausfälle, Sicherheitslücken, Wartungen und Updates eines Anbieters (Cloud, On-Premises, hybrid) mit Zeitraum, Schweregrad, Status, betroffenen Diensten, Ursache laut Hersteller und Behörde, CVE/CVSS, Links und Verlauf; Filter im Frontend ([INCIDENTS.md](INCIDENTS.md)).
- **Rechtstext-Seiten:** Seiten, die unter *Einstellungen → Rechtstexte* einem Bereich (Impressum, Datenschutz, AGB, Widerruf) zugeordnet sind, erhalten beim Speichern dieses Bereichs dessen Text als Inhalt (seit 4.2.22; Titel, Adresse und Status bleiben, vorher entsteht eine Revision). Änderungen am Inhalt solcher Seiten deshalb im Rechtstext vornehmen, sonst überschreibt das nächste Speichern sie ([../legal/LEGAL.md](../legal/LEGAL.md)).

### Fehlerbilder

| Meldung | Ursache |
|---|---|
| „Die angeforderte Seite existiert nicht mehr.“ | ID wurde gelöscht; Liste neu laden. |
| „Bitte die Seite zuerst speichern, bevor Inhalte nach EN kopiert werden.“ | `copy_de_to_en` auf neuer Seite. |
| „Unbekannte Bulk-Aktion für Seiten.“ | Manipulierter oder veralteter Request. |

### Verwandte Dokumente

[POSTS.md](POSTS.md) · [REVIEW.md](REVIEW.md) · [BLOCK-TEMPLATES.md](BLOCK-TEMPLATES.md) · [SETTINGS.md](SETTINGS.md) · [TOC.md](TOC.md) · [TABLES.md](TABLES.md) · [../seo/SEO.md](../seo/SEO.md)
