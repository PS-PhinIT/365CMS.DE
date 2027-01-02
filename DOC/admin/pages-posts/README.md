# 365CMS Projektdokumentation | Admin: Seiten & Beiträge

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable

## English (summary)

This folder documents the sidebar entry **Pages & Posts** (*Seiten & Beiträge*, group *Inhalte*). All screens are rendered through the shared admin section shell and follow the same contract: capability check → CSRF token per page → normalized input → module method → flash message → Post/Redirect/Get.

## Deutsch

### Menüpunkte und Dokumente

| Menüpunkt | Route | Capability | Dokument |
|---|---|---|---|
| Seiten | `/admin/pages` | `manage_pages` | [PAGES.md](PAGES.md) |
| Beiträge | `/admin/posts` | `edit_all_posts` / `edit_own_posts` / `posts.view` | [POSTS.md](POSTS.md) |
| EditorJS Block Vorlagen | `/admin/reusable-blocks` | `blocks.reusable` | [BLOCK-TEMPLATES.md](BLOCK-TEMPLATES.md) |
| Inhaltstypen | `/admin/content-types`, `/admin/content-entries?type=…` | `manage_settings`, je Typ `edit_content_…`/`manage_content_…` | [CONTENT-TYPES.md](CONTENT-TYPES.md) |
| Eigene Felder | `/admin/custom-fields` | `manage_settings` | [CUSTOM-FIELDS.md](CUSTOM-FIELDS.md) |
| Editor.js-Block „Video“ | Beitrags- und Seiteneditor | wie der Editor | [VIDEO.md](VIDEO.md) |
| Editor.js-Block „Zeitleiste“ | Beitrags- und Seiteneditor | wie der Editor | [TIMELINE.md](TIMELINE.md) |
| Editor.js-Block „Vorfallsanzeige“ | Beitrags- und Seiteneditor | wie der Editor | [INCIDENTS.md](INCIDENTS.md) |
| Freigabe (Vier-Augen-Prinzip) | `/admin/posts`, `/admin/pages`, `/preview/<token>` | `posts.publish` / `pages.publish` | [REVIEW.md](REVIEW.md) |
| Notizen und Aufgaben (4.5.1) | im Beitrags-, Seiten-, Eintrags- und Übersetzungseditor | Bearbeitungsrecht am Inhalt | [NOTES.md](NOTES.md) |
| Freigaben und Aufgaben (4.5.1) | `/admin/content-reviews` | `content.review` | [REVIEWS.md](REVIEWS.md) |
| Release-Pakete (4.5.1) | `/admin/content-releases` | `content.releases` | [RELEASES.md](RELEASES.md) |
| Zugriffsregeln (4.6.1) | `/admin/access-rules`, Karte „Zugriff“ im Beitrags-, Seiten- und Eintragseditor | `content_access.manage`, am Inhalt das Bearbeitungsrecht | [ACCESS-RULES.md](ACCESS-RULES.md) |
| Barrierefreiheit prüfen (4.5.4) | `/admin/accessibility-report`, Karte im Beitrags-, Seiten- und Eintragseditor | Bearbeitungsrecht am Inhalt | [ACCESSIBILITY-CHECK.md](ACCESSIBILITY-CHECK.md) |
| Kategorien | `/admin/post-categories` | `edit_all_posts` | [POSTS.md](POSTS.md#kategorien-adminpost-categories) |
| Tags | `/admin/post-tags` | `edit_all_posts` | [POSTS.md](POSTS.md#tags-adminpost-tags) |
| Kommentare | `/admin/comments` | `comments.view` / `.moderate` / `.delete` | [COMMENTS.md](COMMENTS.md) |
| Inhaltsverzeichnis | `/admin/table-of-contents` | `manage_settings` | [TOC.md](TOC.md) |
| Hub-Sites | `/admin/hub-sites` | `manage_settings` | [HUBSITES.md](HUBSITES.md) |
| Tabellen | `/admin/site-tables` | `manage_settings` | [TABLES.md](TABLES.md) |
| Einstellungen | `/admin/settings?tab=content` | `manage_settings` | [SETTINGS.md](SETTINGS.md) |
| Redaktionskalender | `/admin/editorial-calendar` | `view_editorial_calendar` | [EDITORIAL-CALENDAR.md](EDITORIAL-CALENDAR.md) |
| Knowledgebase | `/admin/knowledgebase` | `manage_knowledgebase` | [KNOWLEDGEBASE.md](KNOWLEDGEBASE.md) |
| Formulare, Eingänge | `/admin/forms`, `/admin/form-submissions` | `manage_forms`, `view_form_submissions` | [FORMS.md](FORMS.md) |
| Newsletter | `/admin/newsletter` | `manage_newsletter` | [NEWSLETTER.md](NEWSLETTER.md) |
| Papierkorb | `/admin/trash` | `manage_trash` | [TRASH.md](TRASH.md) |
| Letzte Änderungen | `/admin/content-changes` | `edit_all_posts` / `manage_pages` | [CHANGES.md](CHANGES.md) |
| Übersetzungen | `/admin/translations` | `manage_translations` | [TRANSLATIONS.md](TRANSLATIONS.md) |

### Gemeinsames Verhalten

- **Request-Shell:** `CMS/admin/partials/section-page-shell.php` lädt Modul und View, prüft das CSRF-Token (`csrf_action` je Seite), speichert Meldungen als Flash in der Session und leitet nach erfolgreichem POST weiter (PRG). Bei Validierungsfehlern wird der Editor inline mit den Eingaben erneut gerendert.
- **Mehrsprachigkeit:** Seiten, Beiträge, Kategorien und Tags führen deutsche und englische Felder (`*_en`). Der Editor wechselt über `?lang=en` bzw. den DE/EN-Schalter.
- **Editor:** Editor.js (lokal unter `CMS/assets/editorjs/`), alternativ SunEditor (siehe [SETTINGS.md](SETTINGS.md)).
- **Editor.js-Blöcke:** Gespeichert werden die Blocktypen aus `EditorJsSanitizer::ALLOWED_TYPES` (u. a. Absatz, Überschrift, Liste, Zitat, Hinweis, Tabelle, Bild, Galerie, Karussell, Bild + Text, Embed, Spalten, Akkordeon, Abstand, Button, Code, HTML) und die über `EditorJsBlockRegistry` angemeldeten Core-Blöcke „Download“ (`download`), „Formular“ (`form`), „Vorlagen“ (`reusableBlock`), „Zeitleiste“ (`timeline`) und „Vorfallsanzeige“ (`incidents`). Andere Typen verwirft der Server beim Speichern. Die Schnellleiste gruppiert die Blöcke in *Text*, *Medien* und *Layout & Spezial*; Rechtstexte unter *Einstellungen → Rechtstexte* nutzen dieselben Blöcke ([../legal/LEGAL.md](../legal/LEGAL.md)).
- **Beitragseditor:** Kopfleiste mit Autosave-Status, Schreibbereich und Einstellungsspalte, Veröffentlichungs-Checkliste, Fokusmodus und Revisionen mit Vergleich/Wiederherstellen, siehe [POSTS.md](POSTS.md#editor-layout).
- **Shortcodes im Inhalt:** `[site-table id="…"]`, `[table id="…"]`, `[hub-site id="…"]`.
- **Audit:** Speichern, Löschen und Sammelaktionen werden über `AuditLogger` bzw. den Logger-Kanal des Moduls protokolliert.

### Verwandte Bereiche

- SEO-Felder im Editor: [../seo/SEO.md](../seo/SEO.md)
- Medien und Beitragsbilder: [../media/MEDIA.md](../media/MEDIA.md)
- KI-Übersetzung und SEO-Metadaten: [../ai/AI-SERVICES.md](../ai/AI-SERVICES.md)
- Ablauf von Entwurf bis Veröffentlichung: [REVIEW.md](REVIEW.md) und [EDITORIAL-CALENDAR.md](EDITORIAL-CALENDAR.md)
