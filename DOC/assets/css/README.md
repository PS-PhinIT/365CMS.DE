# Interne CSS-Assets

> **Stand:** 2027-01-02 | **Version:** 4.5.4 | **Status:** Stable
> **English summary:** `CMS/assets/css/` holds internal 365CMS stylesheets for the admin, system pages and member area, no third-party library. Details in German below.

## Kurzbeschreibung

Der Ordner `CMS/assets/css/` enthält **keine Drittanbieter-Bibliothek**, sondern interne 365CMS-Stylesheets für Backend- und Systemoberflächen.

## Quellordner

- `CMS/assets/css/`

## Verwendung in 365CMS

- systemeigene Styles für Admin- und Funktionsbereiche
- ergänzend zu Framework-Bundles wie `tabler/`
- vollständige Dateiliste mit Anzahl: [../../CMSFILESTRUCTUR.md](../../CMSFILESTRUCTUR.md#assets)

| Gruppe | Dateien |
|---|---|
| Admin-Grundgerüst | `admin-tabler.css` (Design-Tokens `--cms-*`, Schriften), `admin-shell.css` (Layout), `admin.css` |
| Editor-Oberfläche (4.3.6) | `editor-ui.css`: Rahmen, Schnellleiste und Statuszeile des Editors, eigene Block-Tools, Mediathek-Auswahl, Einbettungen, Panel „Link-Eigenschaften“; lädt `EditorJsAssetService` mit jedem Editor (Admin und Mitgliederbereich) |
| Admin-Bereiche | `admin-*.css` je Seite, z. B. `admin-post-editor.css`, `admin-editor-tools.css`, `admin-editorial-calendar.css`, `admin-forms.css`, `admin-newsletter.css`, `admin-sidebar-editor.css` |
| Öffentliche Inhalte | `editorjs-content.css` (Editor.js-Blöcke), `hub-sites.css`, `downloads.css`, `feeds.css`, `forms-public.css`, `knowledgebase-public.css`, `knowledgebase-tooltip.css`, `newsletter-public.css`, `community.css`, `captcha.css`, `upload-page.css`, `cms-cookie-consent.css`, `cms-cookie-page.css`, `a11y-contrast.css` |
| Mitgliederbereich | `member-dashboard.css`, `member-newsletter.css`, `cms-mfa.css` |
| Editor.js-Block „Zeitleiste“ (4.2.21) | `timeline.css` (Frontend und Editor-Vorschau: sechs Darstellungen, Hover-/Fokus-Hervorhebung), `timeline-editor.css` (Bearbeitungsoberfläche im Editor) |
| Editor.js-Block „Vorfallsanzeige“ (4.2.23) | `incidents.css` (Frontend und Editor-Vorschau: Zeitstrahl, Kompakt, Kacheln, Farben je Schweregrad), `incidents-editor.css` (Bearbeitungsoberfläche im Editor) |

## Ladeverhalten der Block-Styles

- `timeline.css` und `incidents.css` lädt der Core nur auf Seiten, die den Block ausgeben (`TimelineHooks`, `IncidentHooks`: im `<head>`, sonst spätestens in `body_end`). Die Editor-Vorschau nutzt dieselben Dateien.
- `timeline-editor.css` und `incidents-editor.css` laden die Tool-Skripte `js/editor-blocks/timeline-block.js` bzw. `incident-block.js` selbst, sobald der Block im Editor erscheint.
- Alle Block-Styles kommen ohne `style`-Attribute im Markup aus (CSP); Farben folgen den Design-Tokens des aktiven Themes mit Rückfallwerten.

## Website / GitHub

- Website: –
- GitHub: –