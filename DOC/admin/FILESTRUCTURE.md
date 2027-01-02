# 365CMS Projektdokumentation | Admin: Dateistruktur

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable

## English (summary)

`CMS/admin/` follows a three-layer pattern: **entry files** (`CMS/admin/<page>.php`, one per route, thin controllers with allow-lists and capability checks), **modules** (`CMS/admin/modules/<area>/<Name>Module.php`, business logic and persistence through core services) and **views** (`CMS/admin/views/<area>/*.php`, rendering only). Shared layout and request handling live in `CMS/admin/partials/`; the log sub-routes in `CMS/admin/logs/`; the extension tabs of `/admin/settings` in `CMS/admin/settings-tabs/`. Several entry files are thin wrappers that select a section of a shared controller (`seo-page.php`, `performance-page.php`, `system-monitor-page.php`, `logs-page.php`, `ai-page.php`, `member-dashboard-page.php`) or redirect aliases.

## Deutsch

### Verzeichnisbaum

```text
CMS/admin/
├── index.php                  # Dashboard (/admin)
├── <seite>.php                # ein Einstieg je Route (/admin/<seite>), z. B. pages.php, posts.php, media.php
├── *-page.php                 # gemeinsame Controller für Seitengruppen (siehe unten)
├── logs/                      # /admin/logs/<section>: index, operational, security-audit, php-errors, channels
├── modules/                   # Fachlogik je Bereich
│   ├── comments/  community/  content/  content-types/  custom-fields/  dashboard/  downloads/  feeds/  forms/  hub/
│   ├── knowledgebase/  landing/  legal/  media/  member/  menus/  newsletter/
│   ├── pages/  plugins/  posts/  reusable-blocks/  security/  seo/  settings/  subscriptions/
│   └── system/  tables/  themes/  toc/  translations/  trash/  uploads/  users/
├── partials/                  # header.php, sidebar.php, topbar.php, footer.php,
│                              # sidebar-nav.php, section-page-shell.php, redirect-alias-shell.php,
│                              # post-action-shell.php, command-palette.php (4.5.0),
│                              # plugin-workspace.php (Plugin-Layout-Vertrag, siehe ../plugins/PLUGIN-DEVELOPMENT.md)
├── settings-tabs/             # Erweiterungs-Tabs von /admin/settings: admin-menu.php, feeds.php, security.php, sso.php (Entra ID)
└── views/                     # Darstellung je Bereich (+ views/partials/ für gemeinsame Bausteine)
```

### Gemeinsame Controller

| Controller | Routen (Einstiegsdateien setzen nur die Sektion) |
|---|---|
| `seo-page.php` | `seo-dashboard`, `seo-audit`, `seo-meta`, `seo-social`, `seo-schema`, `seo-sitemap`, `seo-search-engines`, `seo-technical`, `seo-broken-links`, `seo-internal-links`, `analytics` |
| `performance-page.php` | `performance`, `performance-cache`, `-media`, `-database`, `-settings`, `-sessions` |
| `system-monitor-page.php` | `info`, `diagnose`, `monitor-warnings`, `monitor-assets`, `cms-logs`, `monitor-response-time`, `monitor-disk-usage`, `monitor-scheduled-tasks`, `monitor-health-check`, `monitor-email-alerts`, `monitor-cron-status` |
| `logs-page.php` | `logs`, `logs/operational`, `logs/security-audit`, `logs/php-errors`, `logs/channels` |
| `ai-page.php` | `ai-services`, `ai-translation`, `ai-content-creator`, `ai-seo-creator`, `ai-settings` |
| `member-dashboard-page.php` | alle `member-dashboard-*`-Unterseiten |

### Alias- und Spezialeinstiege

| Datei | Zweck |
|---|---|
| `design-settings.php`, `theme-settings.php`, `privacy-requests.php`, `deletion-requests.php`, `support.php`, `system-info.php`, `cms-logs.php` (→ `/admin/logs`) | Weiterleitungen über `redirect-alias-shell.php`; `member-dashboard.php` leitet alte `?section=`-Aufrufe auf die Unterseiten um |
| `ai-translate-editorjs.php`, `ai-generate-seo-metadata.php` | JSON-Endpunkte für den Editor |
| `admin-ui.php` | JSON-Endpunkt der Admin-Shell (`/admin/admin-ui`): Sidebar-Präferenzen, Site-Wechsel, Systemhinweise, Befehlspalette (4.5.0) |
| `post-editor-api.php` | JSON-Endpunkt des Beitragseditors (`/admin/post-editor-api`): Autosave, Revisionen, Vergleich, Wiederherstellen, Bearbeitungssperre |
| `plugin-assignment.php` | *Einstellungen › Plugins › Plugin-Zuweisung* (`/admin/plugin-assignment`), View `views/settings/plugin-assignment.php` |
| `reusable-blocks.php` | *EditorJS Block Vorlagen* (`/admin/reusable-blocks`, Recht `blocks.reusable`), Modul `modules/reusable-blocks/ReusableBlocksModule.php`, Views `views/reusable-blocks/{index,list,edit}.php` |
| `custom-fields.php` | *Eigene Felder* (`/admin/custom-fields`, Recht `manage_settings`), Modul `modules/custom-fields/CustomFieldsModule.php`, Views `views/custom-fields/{index,list,group,field}.php`, Editor-Karte `views/partials/custom-fields-card.php` mit `custom-fields-control.php` je Feld |
| `content-types.php` | *Inhaltstypen* (`/admin/content-types`, Recht `manage_settings`), Modul `modules/content-types/ContentTypesModule.php`, Views `views/content-types/{index,list,type}.php` |
| `content-entries.php` | Einträge eines Inhaltstyps (`/admin/content-entries?type=<schlüssel>`, Rechte `edit_content_<schlüssel>`/`manage_content_<schlüssel>`), Modul `modules/content-types/ContentEntriesModule.php`, Views `views/content-entries/{index,list,edit}.php` |
| `translation-service.php` | JSON-Endpunkt: deutsche Editor-Inhalte mit dem Übersetzungsdienst nach Englisch |
| `link-suggestions.php` | JSON-Endpunkt: Vorschläge für interne Links zum Text im Editor (4.4.2) |
| `content-notes-api.php` | Endpunkt: Notizen und Aufgaben im Editor (4.5.1), Karte `views/partials/content-notes.php` ([pages-posts/NOTES.md](pages-posts/NOTES.md)) |
| `list-views.php` | Endpunkt: Spalten, Vorlieben und gespeicherte Ansichten der Listen (4.5.4), Leiste `views/partials/list-views.php` ([LIST-VIEWS.md](LIST-VIEWS.md)) |
| `accessibility-report.php` | Bericht *Barrierefreiheit prüfen* (4.5.4), Modul `modules/content/AccessibilityModule.php`, View `views/content/accessibility-report.php` ([pages-posts/ACCESSIBILITY-CHECK.md](pages-posts/ACCESSIBILITY-CHECK.md)) |
| `accessibility-check.php` | Endpunkt: Text im Editor auf Barrieren prüfen, Funde ausblenden (4.5.4), Karte `views/partials/accessibility-card.php`, ohne JavaScript `views/content/accessibility-result.php` |
| `content-reviews.php` | Freigaben und Aufgaben (4.5.1, `content.review`), Modul `modules/content/ContentReviewsModule.php`, Views `views/content/reviews.php` und `review.php` ([pages-posts/REVIEWS.md](pages-posts/REVIEWS.md)) |
| `content-releases.php` | Release-Pakete (4.5.1, `content.releases`), Modul `modules/content/ContentReleasesModule.php`, Views `views/content/{releases,release,release-add}.php` ([pages-posts/RELEASES.md](pages-posts/RELEASES.md)) |
| `access-rules.php` | Zugriffsregeln und Vorgaben (4.6.1, `content_access.manage`), Modul `modules/content/AccessRulesModule.php`, Views `views/access/{rules,rule,rule-delete,default}.php`; `confirm.php` (Rückfrage) und `assign.php` (Sammelaktion) nutzen auch Kategorien und Listen, Karte im Editor `views/partials/content-access-card.php` ([pages-posts/ACCESS-RULES.md](pages-posts/ACCESS-RULES.md)) |
| `upload-page.php` | Upload-Seite: Einstellungen und Einladungen (4.5.2, `uploads.settings`, `uploads.invite`), Modul `modules/uploads/UploadPageModule.php`, Views `views/uploads/page-{header,settings,invitations,invitation}.php` ([media/UPLOAD-PAGE.md](media/UPLOAD-PAGE.md)) |
| `upload-inbox.php` | Eingegangene Dateien (4.5.2, `uploads.inbox`), Modul `modules/uploads/UploadInboxModule.php`, Views `views/uploads/{inbox,inbox-detail}.php` ([media/UPLOAD-INBOX.md](media/UPLOAD-INBOX.md)) |
| `ai-assist.php` | JSON-Endpunkt: Kurztext vorschlagen, überarbeiten und übersetzen im Editor eigener Inhaltstypen (4.4.3) |
| `translations.php` | *Übersetzungen* (`/admin/translations`, Recht `manage_translations`), Modul `modules/translations/TranslationsModule.php`, Views `views/content/{translations,translation-edit,translation-languages,translation-texts,translation-terms,translation-hub,translation-service,translation-exchange,translation-glossary}.php` |
| `backup-settings.php` | *Backup-Einstellungen* (`/admin/backup-settings`, Verschlüsselung und S3-Offsite, Recht `backups.offsite`), View `views/system/backup-settings.php` |
| `webhooks.php` | *Webhooks* (`/admin/webhooks`, Recht `webhooks.manage`), View `views/system/webhooks.php` |
| `api-integrations.php` | *API-Integrationen* (`/admin/api-integrations`, Recht `api.manage`, 4.4.0), View `views/system/api-integrations.php` |
| `payments.php` | *Abos › Zahlungen* (`/admin/payments`, Recht `payments.manage`), View `views/subscriptions/payments.php` |
| `error-report.php` | Fehlerbericht speichern |
| `monitor-cron-runner.php` | Cron aus dem Admin auslösen (POST) |

### Schichtenregeln

| Schicht | Darf | Darf nicht |
|---|---|---|
| Einstieg | Zugriff prüfen, Aktion/Ansicht gegen Allowlist normalisieren, Shell konfigurieren | SQL ausführen, HTML erzeugen (außer Fehlerseiten) |
| Modul | Daten laden/speichern über `Database` (Prepared Statements) und Core-Services, Ergebnis-Arrays liefern, protokollieren | Ausgaben erzeugen, `$_GET`/`$_POST` ungeprüft übernehmen |
| View | geprüfte Daten escapen und darstellen, Formulare mit `csrf_token` | Persistenz, Berechtigungsentscheidungen |

Views sind vor Direktaufruf geschützt (`ABSPATH`-Prüfung, teils `guard_constant`).

### Assets des Adminbereichs

`CMS/assets/css/admin*.css`, `CMS/assets/js/admin-*.js` (je Bereich eine Datei, z. B. `admin-media-integrations.js`, `admin-seo-editor.js`), Tabler unter `CMS/assets/tabler/`, Icons unter `CMS/assets/tabler-icons/`. Einbindung über `page_assets` der Shell bzw. `cms_asset_url()`.

Seit 4.0.0 zusätzlich:

| Pfad | Inhalt |
|---|---|
| `CMS/assets/css/admin-tabler.css` | Design-Tokens (`--cms-*`, auf `--tblr-*` abgebildet), Site-Akzente, `@font-face` |
| `CMS/assets/css/admin-shell.css` | Layout-Shell: Seitenleiste, Icon-Leiste, Drawer, Topbar, Site-Umschalter, Benutzerbereich |
| `CMS/assets/css/admin-post-editor.css`, `admin-editor-tools.css`, `admin-plugin-assignment.css` | Beitragseditor, gemeinsame Werkzeuge von Beitrags- und Seiteneditor bzw. Plugin-Zuweisung |
| `CMS/assets/js/admin-shell/` | ES-Module der Shell (`shell.js` als Einstieg, geladen in `partials/footer.php`; Importmap in `partials/header.php`) |
| `CMS/assets/js/post-editor/` | ES-Module des Beitragseditors (`editor.js`, `checklist.js`, `dialog.js`, `focus-mode.js`, `autosave.js`, `content-draft.js`, `revisions.js`, `sponsored.js`) und des Seiteneditors (`page-editor.js`); gemeinsam: `edit-guard.js`, `live-preview.js`, `announcer.js` |
| `CMS/assets/js/admin-plugin-assignment.js` | „Alle“/„Keine“ je Site-Spalte |
| `CMS/assets/fonts/` | lokal ausgelieferte Schriften Inter, Source Serif 4, JetBrains Mono (je mit Lizenzdatei) |

ES-Module werden über `page_assets['modules']` bzw. `$pageAssets['modules']` eingebunden und im Footer als `<script type="module">` geladen, ohne Build-Schritt.

### Verwandte Dokumente

[README.md](README.md) · [PANEL-INTEGRATION.md](PANEL-INTEGRATION.md) · [../CMSFILESTRUCTUR.md](../CMSFILESTRUCTUR.md)
