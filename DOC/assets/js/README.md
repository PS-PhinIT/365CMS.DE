# Interne JavaScript-Assets

> **Stand:** 2027-01-02 | **Version:** 4.5.4 | **Status:** Stable
> **English summary:** `CMS/assets/js/` holds internal 365CMS scripts for the admin, frontend helpers and integrations (plus ES modules without a build step). Details in German below.

## Kurzbeschreibung

Der Ordner `CMS/assets/js/` enthält interne 365CMS-Skripte für Admin, Frontend-Helfer und Integrationen.

## Quellordner

- `CMS/assets/js/`

## Verwendung in 365CMS

- u. a. `photoswipe-init.js`, `editor-init.js`, `site-tables.js`
- zentrale Ergänzung zu externen Bibliotheken
- ES-Module ohne Build-Schritt in `admin-shell/`, `captcha/`, `community/`, `editor-blocks/`, `member/` und `post-editor/`; vollständige Dateiliste: [../../CMSFILESTRUCTUR.md](../../CMSFILESTRUCTUR.md#assets)

## Editor.js-Blöcke (`editor-blocks/`)

Die Core-Blöcke registrieren sich serverseitig in `EditorJsBlockRegistry` (Sanitizer, Renderer, Tool-Skript). `EditorJsAssetService` lädt die Tool-Skripte nach den Editor.js-Bundles und `editor-blocks/block-preview.js`, vor `editor-init.js`.

| Datei | Block (`type`) | Hinweise |
|---|---|---|
| `download-block.js` | Download (`download`) | |
| `form-block.js` | Formular (`form`) | |
| `reusable-block.js` | Vorlagen (`reusableBlock`) | |
| `video-block.js` | Video (`video`, 4.4.0) | Anbieter oder eigene Datei, Untertitel; Vorschau ohne Verbindung zum Anbieter |
| `timeline-block.js` | Zeitleiste (`timeline`, 4.2.21) | bis 25 Einträge; lädt `css/timeline-editor.css` |
| `incident-block.js` | Vorfallsanzeige (`incidents`, 4.2.23) | bis 50 Vorfälle je Block, je Vorfall bis 6 Links und 20 Statusmeldungen; lädt `css/incidents-editor.css` |

Frontend-Skripte der Blöcke, nur auf Seiten mit dem jeweiligen Block geladen (`TimelineHooks`, `IncidentHooks`):

- `timeline.js`: Einblenden beim Scrollen und Fortschrittslinie bei vertikalen Darstellungen; horizontale Darstellung als Zeitachse mit Tabs (Maus, Fokus, Antippen, Pfeiltasten, Pos1/Ende). Ohne JavaScript bleibt die Zeitleiste lesbar. API: `window.CmsTimeline.init([wurzel])`.
- `incidents.js`: Filterleiste nach Schweregrad, Art, Status und „nur offene Vorfälle“ mit Zähler (`aria-live`), wenn der Block `data-cms-incidents-filter="1"` trägt; ausgeblendet wird über das `hidden`-Attribut. Ohne JavaScript bleibt die Liste vollständig. API: `window.CmsIncidents.init([wurzel])`.

Beide Skripte setzen Laufzeitwerte über das CSSOM und nie als `style`-Attribut (CSP).

## Admin-Helfer

- `admin-sidebar-editor.js`: Editor der Admin-Seitenleiste (Profil „Eigenes Layout“ unter *Einstellungen › Admin-Menü*, siehe [../../admin/ADMIN-MENU.md](../../admin/ADMIN-MENU.md)); nicht verwechseln mit `admin-menu-editor.js` (Menüs des Themes)
- `admin-link-suggestions.js`: Karte *Passende interne Links* in den Editoren (4.4.2); schickt den Text an `POST /admin/link-suggestions` und setzt einen gewählten Link in den Editor, gespeichert wird erst mit dem Inhalt
- `admin-accessibility.js`: Karte *Barrierefreiheit* in den Editoren und Fortschritt des Durchgangs im Bericht (4.5.4).
- `admin-content-notes.js`: Karte *Notizen* in den Editoren (4.5.1); legt Notizen über `POST /admin/content-notes-api` an, ohne den Inhalt zu speichern, und zeigt die Markierungen am Rand. Das Blockmenü *Notiz* kommt aus `editor-init.js` ([../../admin/pages-posts/NOTES.md](../../admin/pages-posts/NOTES.md))
- `admin-ai-assist.js`: KI-Hilfe im Editor eigener Inhaltstypen (4.4.3); ruft `POST /admin/ai-assist` auf und setzt den Vorschlag ins Formular, gespeichert wird erst mit dem Eintrag.
- `admin-bulk.js`: Mehrfachauswahl in Listen (4.5.1): *Alle auf dieser Seite auswählen*, Zahl und Sperre von *Anwenden*; ohne Skript bleibt die Auswahl nutzbar ([../../admin/BULK-ACTIONS.md](../../admin/BULK-ACTIONS.md))
- `admin-landing-page.js`: Landingpage (4.5.1): *Wählen* öffnet die Farbwahl und trägt erst nach der Auswahl einen Wert ein; ohne Skript schreibst du den Farbwert ins Feld
- `admin-batch-runner.js`: Browser-Gegenstück zu `BatchJobService`: `window.cmsBatchRunner.create({ container, endpoint, token, stepAction, cancelAction, extra, onDone, onProgress })`, danach `runner.start(jobId)`. Ruft die Schritte nacheinander auf, zeigt den Fortschritt und kann pausieren, fortsetzen und abbrechen (Bestätigung über `cmsConfirm`)
- `cmsToast(type, message, { timeout })`: kurze Rückmeldung unten rechts (`success`, `info`, `warning`, `danger`; `aria-live`), definiert in `admin/partials/footer.php`
- `editor-blocks/block-preview.js`: Server-Vorschau für Core-Blöcke aus der `EditorJsBlockRegistry`: `window.CMSBlockPreview.render(type, data, tunes)` liefert ein Promise mit dem HTML (Kontext `preview`). Holt das CSRF-Token selbst und erneuert es nach Ablauf einmal. Wird in Beitrags- und Seiteneditor nur geladen, wenn Blöcke registriert sind, und zwar vor deren Tool-Skripten (`editor-blocks/<block>.js`)

## CSP-Infrastruktur

- `cms-csp-runtime.js`: Trusted-Types-`default`-Policy (DOMPurify) und Style-Nonce für dynamisch erzeugte `<style>`-Elemente; wird über `cms_csp_runtime_tags()` als erstes Script im `<head>` geladen (siehe [../dompurify/README.md](../dompurify/README.md)); im Frontend inline, seit 4.3.6 ohne Kommentare und Einrückung (rund 4,5 statt 7,8 KB je HTML-Antwort); das Kürzen arbeitet zeilenweise, darum gibt `cms_csp_runtime_tags()` die Datei ungekürzt aus, sobald eine Codezeile einen Backtick (Template-Literal) enthält oder mit `\` endet (mehrzeilige Zeichenkette) – Backticks in der Datei daher nur in Kommentarzeilen
- `cms-inline-actions.js`: CSP-konformer Ersatz für Inline-Event-Handler in Admin und Member-Bereich:
  - `data-cms-confirm="Text"` (Klick/Submit nur nach Bestätigung)
  - `data-cms-confirm-modal` + `data-cms-confirm-title|message|text|class` (cmsConfirm-Modal, danach Formular absenden)
  - `data-cms-call="fn"` + `data-cms-call-args='[…]'`, `data-cms-call-context="form|element"`, `data-cms-call-on="click|change"` (nur freigegebene Funktionen aus der `CALLABLE`-Liste)
  - `data-cms-enter-call="fn"`, `data-cms-sync-target="id"`
- `tabler-bootstrap-bridge.js`: setzt `window.bootstrap` auf `window.tabler.bootstrap` (Tabler 1.4); direkt nach `tabler.min.js` laden
- `cms-analytics.js`: consent-gesteuerter Loader mit Google Consent Mode v2 (4.4.2) für GA4/Matomo (Kategorie *analytics*) sowie GTM/Meta Pixel (*marketing*); Konfiguration aus `#cms-analytics-config` (`SeoAnalyticsRenderer`), CSP-Hosts nur für konfigurierte Anbieter (`Security::allowCspSources()` im Hook `cms_csp_prepare`)

## Website / GitHub

- Website: –
- GitHub: –