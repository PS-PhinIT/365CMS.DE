# 365CMS Projektdokumentation | INDEX
> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable | **Schema:** v38

## Table of contents | Inhaltsverzeichnis

- [Start here](#start-here--einstieg)
- [Files in DOC/](#files-in-doc--dateien-in-doc)
- [Installation and operation](#installation-and-operation--installation-und-betrieb)
- [Core](#core--kernsystem)
- [Admin](#admin--admin-bereich)
- [AI](#ai--ki-dienste)
- [Member](#member--mitgliederbereich)
- [Themes](#themes--theme-entwicklung)
- [Plugins](#plugins--plugin-entwicklung)
- [Assets](#assets--bibliotheken-und-eigene-assets)
- [Workflows](#workflows--abläufe)
- [Status, releases and audits](#status-releases-and-audits--stand-releases-und-audits)
- [Further admin documents](#further-admin-documents--weitere-admin-dokumente)

---

## Start here | Einstieg

**English**

This index lists every document under `DOC/`. The current version is `4.6.1` (access rules for content and blocks, editorial areas per role, scheduled pages; 4.6.0: e-invoices as ZUGFeRD and XRechnung, business details at checkout, cancel and reissue; 4.5.4: saved list views, accessibility check in the editor and as a report, read-only view as user with a log; 4.5.3: images and screenshots for downloads, sync of download categories with public GitHub repositories; 4.5.2: public upload page with invitations and inbox, download page can be switched off, new page “Cookies and services”; 4.5.1: release packages, multi-stage approval and notes for teams, bulk actions in lists, newsletters from posts, updates keep your own files; 4.5.0: working drafts and approval for published content, command palette (Ctrl+K), defaults for the block editor; 4.4.6: second large audit with 160 fixes, full backups including private files, colour in the admin area; 4.4.5: performance with large data sets, user groups with many members, privacy and accessibility; 4.4.4: audit fixes: settings, mail delivery, bulk actions, GDPR requests and English member pages; 4.4.3: plugin crash protection with safe mode, file integrity check, known devices and leaked passwords, SBOM and AI assistance for more roles; 4.4.2: consent mode, structured data from fields, internal link suggestions, translation glossary and XLIFF; 4.4.1: media library with focal point, cropping, file replacement and chunked upload; 4.4.0: custom fields and content types, further languages, live preview, managed API, backup schedule, broken link checker; 4.3.11: references to missing images, repeated log warnings; 4.3.10: corrections and hardening; 4.3.9: database maintenance and capacity check; 4.3.8: web server and `.htaccess` check; 4.3.7: corrected bulk WebP conversion; 4.3.6: all findings of the audit of the 4.3.x line; since 4.3.0 console `cli.php`, shared locks, alerts; schema `v30`). Runtime code lives in [`CMS/`](../CMS/). The overview with the recommended reading order is [README.md](README.md).

**Deutsch**

Dieser Index führt jedes Dokument unter `DOC/`. Aktuell ist Version `4.6.1` (Zugriffsregeln für Inhalte und Blöcke, Bereiche für Rollen in der Redaktion, Termine bei Seiten; 4.6.0: E-Rechnungen als ZUGFeRD und XRechnung, Angaben für Unternehmen in der Kasse, „Stornieren und neu ausstellen“; 4.5.4: gespeicherte Listenansichten, Prüfung auf Barrieren im Editor und als Bericht, „Als Benutzer ansehen“ mit Protokoll; 4.5.3: eigene Bilder und Screenshots für Downloads, Abgleich von Download-Kategorien mit öffentlichen Repositorys auf GitHub; 4.5.2: öffentliche Upload-Seite mit Einladungen und Eingang, Download-Seite abschaltbar, neue Seite „Cookies und Dienste“; 4.5.1: Release-Pakete, mehrstufige Freigabe und Notizen für Teams, Mehrfachauswahl in Listen, Newsletter aus Beiträgen, Updates lassen eigene Dateien stehen; 4.5.0: Arbeitsfassungen und Freigabe für veröffentlichte Inhalte, Befehlspalette mit Strg+K, Voreinstellungen für den Block-Editor; 4.4.6: zweites großes Audit mit 160 Korrekturen, Vollsicherung mit privaten Dateien, Farbe im Adminbereich; 4.4.5: Leistung mit großen Datenmengen, Benutzergruppen mit vielen Mitgliedern, Datenschutz und Barrierefreiheit; 4.4.4: Korrekturen aus den Audit-Läufen: Einstellungen, Mailversand, Sammelaktionen, DSGVO-Anträge und englische Mitgliederseiten; 4.4.3: Fehlerschutz für Plugins mit abgesichertem Modus, Dateiprüfung, bekannte Geräte und geleakte Passwörter, Stückliste und KI-Hilfe für weitere Rollen; 4.4.2: Consent Mode, strukturierte Daten aus Feldern, interne Linkvorschläge, Fachglossar und XLIFF; 4.4.1: Mediathek mit Fokuspunkt, Zuschnitt, Ersetzen und Upload in Teilstücken; 4.4.0: eigene Felder und Inhaltstypen, weitere Sprachen, Live-Vorschau, verwaltete API, Zeitplan für Sicherungen, Broken Link Checker; 4.3.11: Verweise auf fehlende Bilder, wiederholte Warnungen im Protokoll; 4.3.10: Korrekturen und Absicherung; 4.3.9: Datenbank-Wartung und Kapazitätsprüfung; 4.3.8: Prüfung von Webserver und `.htaccess`; 4.3.7: korrigierte WebP-Massenkonvertierung; 4.3.6: alle Befunde aus dem Audit der Linie 4.3.x; seit 4.3.0 Konsole `cli.php`, gemeinsame Sperren, Alarme; Schema `v30`). Der Code liegt in [`CMS/`](../CMS/). Den Überblick mit Lesereihenfolge enthält [README.md](README.md).

| Task / Aufgabe | Start / Einstieg | Next / danach |
|---|---|---|
| Install 365CMS / installieren | [INSTALLATION.md](INSTALLATION.md) | [workflow/UPDATE-DEPLOYMENT-WORKFLOW.md](workflow/UPDATE-DEPLOYMENT-WORKFLOW.md) |
| Update / aktualisieren | [admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md) | [admin/system-settings/BACKUP.md](admin/system-settings/BACKUP.md) |
| Run the site in the admin / Website im Admin betreiben | [admin/README.md](admin/README.md) | [admin/GUIDE.md](admin/GUIDE.md) |
| Edit content / Inhalte pflegen | [admin/pages-posts/README.md](admin/pages-posts/README.md) | [workflow/CONTENT-MANAGEMENT-WORKFLOW.md](workflow/CONTENT-MANAGEMENT-WORKFLOW.md) |
| Member area / Mitgliederbereich | [member/README.md](member/README.md) | [member/COMMUNITY.md](member/COMMUNITY.md) |
| Develop a theme / Theme entwickeln | [theme/LEITFADEN.md](theme/LEITFADEN.md) | [theme/THEME-DEVELOPMENT.md](theme/THEME-DEVELOPMENT.md) |
| Develop a plugin / Plugin entwickeln | [plugins/LEITFADEN.md](plugins/LEITFADEN.md) | [plugins/PLUGIN-DEVELOPMENT.md](plugins/PLUGIN-DEVELOPMENT.md) |
| Understand the core / Kern verstehen | [core/ARCHITECTURE.md](core/ARCHITECTURE.md) | [DEVLIST.md](DEVLIST.md) |
| Hooks | [core/HOOKS-REFERENCE.md](core/HOOKS-REFERENCE.md) | [core/API-REFERENCE.md](core/API-REFERENCE.md) |
| Security (CSRF, XSS, CSP) / Sicherheit | [core/SECURITY.md](core/SECURITY.md) | [member/MEMBER-SECURITY.md](member/MEMBER-SECURITY.md) |
| Login / reset / registration branding | [admin/themes-design/CMS-LOGINPAGE.md](admin/themes-design/CMS-LOGINPAGE.md) | |
| Mail / SMTP / Graph | [admin/system-settings/MAIL.md](admin/system-settings/MAIL.md) | |
| Enable or disable modules / Module schalten | [admin/system-settings/MODULES.md](admin/system-settings/MODULES.md) | |
| AI services / KI-Dienste | [ai/AI-SERVICES.md](ai/AI-SERVICES.md) | [admin/system-settings/AI-SERVICES.md](admin/system-settings/AI-SERVICES.md) |
| Libraries and assets / Bibliotheken und Assets | [assets/README.md](assets/README.md) | [assets/ASSET.md](assets/ASSET.md) |
| Known gaps / bekannte Lücken | [core/STATUS.md](core/STATUS.md) | [../Changelog.md](../Changelog.md) |

---

## Files in DOC/ | Dateien in DOC/

| Document / Dokument | Purpose / Zweck |
|---|---|
| [README.md](README.md) | Overview and reading order / Überblick und Lesereihenfolge |
| [INDEX.md](INDEX.md) | This index / dieser Index |
| [INSTALLATION.md](INSTALLATION.md) | Requirements, installer, configuration, web server, update packages / Voraussetzungen, Installer, Konfiguration, Webserver, Update-Pakete |
| [DEVLIST.md](DEVLIST.md) | Developer reference: platform, contracts, pitfalls / Entwicklerreferenz |
| [FILELIST.md](FILELIST.md) | Runtime structure map / Strukturkarte der Runtime |
| [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md) | File inventory of `CMS/` with counts / Dateiinventar von `CMS/` |
| [FILESTRUCTUR.md](FILESTRUCTUR.md) | Repository and documentation layout / Aufbau von Repository und Doku |
| [../README.md](../README.md) | Root README |
| [../Changelog.md](../Changelog.md) | Changelog (leading file for release changes / führende Datei für Release-Änderungen) |

---

## Installation and operation | Installation und Betrieb

| Document / Dokument | Purpose / Zweck |
|---|---|
| [INSTALLATION.md](INSTALLATION.md) | Installation, configuration constants, Apache/nginx, update packages |
| [workflow/UPDATE-DEPLOYMENT-WORKFLOW.md](workflow/UPDATE-DEPLOYMENT-WORKFLOW.md) | Update and deployment step by step / Update und Deployment Schritt für Schritt |
| [admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md) | Admin page *Updates*, `update.json`, checksum and signature check |
| [admin/system-settings/BACKUP.md](admin/system-settings/BACKUP.md) | Backups, offsite copies, restore |
| [admin/system-settings/MONITORING.md](admin/system-settings/MONITORING.md) | Monitoring |
| [admin/system-settings/SYSTEM.md](admin/system-settings/SYSTEM.md) | General settings, cron |
| [core/CLI.md](core/CLI.md) | Console `php CMS/cli.php` for operators and scripts / Konsole für Betrieb und Skripte |

---

## Core | Kernsystem

**English**

Core documents describe bootstrap, routing, schema, services, hooks, APIs and security.

**Deutsch**

Die Core-Dokumente beschreiben Bootstrap, Routing, Schema, Services, Hooks, APIs und Sicherheit.

| Document / Dokument | Purpose / Zweck |
|---|---|
| [core/README.md](core/README.md) | Core documentation entry |
| [core/ARCHITECTURE.md](core/ARCHITECTURE.md) | Bootstrap, routing, services, modules |
| [core/CORE-CLASSES.md](core/CORE-CLASSES.md) | Central core classes |
| [core/DATABASE-SCHEMA.md](core/DATABASE-SCHEMA.md) | Base schema and module tables for schema `v37`; the definitions in `SchemaManager.php` are authoritative |
| [core/HOOKS-REFERENCE.md](core/HOOKS-REFERENCE.md) | Actions, filters, integration points |
| [core/API-REFERENCE.md](core/API-REFERENCE.md) | Technical interfaces |
| [core/SERVICES.md](core/SERVICES.md) | Service layer |
| [core/CONTENT-TYPE-PROVIDERS.md](core/CONTENT-TYPE-PROVIDERS.md) | Content type providers for trash, export/import and search |
| [core/CONTENT-ACCESS.md](core/CONTENT-ACCESS.md) | Access rules for content: service, output paths, helpers for themes and plugins, filter |
| [core/SECURITY.md](core/SECURITY.md) | Core security model |
| [core/STATUS.md](core/STATUS.md) | Implementation and operations status, open items |
| [core/STRUCTURE.md](core/STRUCTURE.md) | Core structure notes |
| [core/CLI.md](core/CLI.md) | Console `cli.php` (4.3.0): options, exit codes, JSON output, audit / Konsole |

---

## Admin | Admin-Bereich

**English**

Admin docs follow `CMS/admin/` (entry PHP files, `modules/`, `views/`, `partials/`). Login branding is `/admin/cms-loginpage`, runtime logs are `/admin/cms-logs`.

**Deutsch**

Die Admin-Dokumente folgen `CMS/admin/` (PHP-Einstiege, `modules/`, `views/`, `partials/`). Das Branding der Anmeldeseiten liegt unter `/admin/cms-loginpage`, die Laufzeitlogs unter `/admin/cms-logs`.

| Document / Dokument | Purpose / Zweck |
|---|---|
| [admin/README.md](admin/README.md) | Navigation (sidebar profiles, admin shell) and area overview |
| [admin/ADMIN-MENU.md](admin/ADMIN-MENU.md) | Admin menu: profiles Classic/Structured/Custom, page catalogue, sidebar editor, tile pages, plugin menu placement |
| [admin/GUIDE.md](admin/GUIDE.md) | Operator guide |
| [admin/FILESTRUCTURE.md](admin/FILESTRUCTURE.md) | Admin file structure and routing |
| [admin/PANEL-INTEGRATION.md](admin/PANEL-INTEGRATION.md) | Custom admin page integration |
| [admin/ADMIN-API-AJAX.md](admin/ADMIN-API-AJAX.md) | Admin API / AJAX (incl. `/admin/admin-ui`, `/admin/post-editor-api`) |
| [admin/LIST-VIEWS.md](admin/LIST-VIEWS.md) | Saved views, sorting and columns of the admin lists (4.5.4) |
| [admin/pages-posts/ACCESSIBILITY-CHECK.md](admin/pages-posts/ACCESSIBILITY-CHECK.md) | Accessibility check for content: editor card and report (4.5.4) |
| [admin/PRUEF-CHECKLISTE.md](admin/PRUEF-CHECKLISTE.md) | Admin review checklist |

### Admin areas | Teilbereiche

| Area / Bereich | Document / Dokument |
|---|---|
| Dashboard | [admin/dashboard/README.md](admin/dashboard/README.md) |
| Pages & posts (editor, publish checklist, revisions: [POSTS.md](admin/pages-posts/POSTS.md)) | [admin/pages-posts/README.md](admin/pages-posts/README.md) |
| Media | [admin/media/README.md](admin/media/README.md) |
| Users & groups | [admin/users-groups/README.md](admin/users-groups/README.md) |
| Auth settings | [admin/users-groups/AUTH-SETTINGS.md](admin/users-groups/AUTH-SETTINGS.md) |
| View the website as a member (4.5.4) / Als Benutzer ansehen | [admin/users-groups/VIEW-AS.md](admin/users-groups/VIEW-AS.md) |
| Themes & design | [admin/themes-design/README.md](admin/themes-design/README.md) |
| CMS login page | [admin/themes-design/CMS-LOGINPAGE.md](admin/themes-design/CMS-LOGINPAGE.md) |
| Plugins, plugin assignment per site | [admin/plugins/PLUGINS.md](admin/plugins/PLUGINS.md) |
| SEO | [admin/seo/SEO.md](admin/seo/SEO.md) |
| Broken link checker | [admin/seo/BROKEN-LINKS.md](admin/seo/BROKEN-LINKS.md) |
| Internal links | [admin/seo/INTERNAL-LINKS.md](admin/seo/INTERNAL-LINKS.md) |
| Legal | [admin/legal/README.md](admin/legal/README.md) |
| Security | [admin/security/README.md](admin/security/README.md) |
| Login thresholds and lockout | [admin/security/LOGIN-THRESHOLDS.md](admin/security/LOGIN-THRESHOLDS.md) |
| Sign-in with Microsoft Entra ID (SSO, 4.1.0) | [admin/security/SSO-ENTRA.md](admin/security/SSO-ENTRA.md) |
| Access rules: who may read content, preview as guest, limits (4.6.1) / Zugriffsregeln für Inhalte | [admin/pages-posts/ACCESS-RULES.md](admin/pages-posts/ACCESS-RULES.md) |
| Four-eyes review, preview links | [admin/pages-posts/REVIEW.md](admin/pages-posts/REVIEW.md) |
| EditorJS block templates | [admin/pages-posts/BLOCK-TEMPLATES.md](admin/pages-posts/BLOCK-TEMPLATES.md) |
| Content types | [admin/pages-posts/CONTENT-TYPES.md](admin/pages-posts/CONTENT-TYPES.md) |
| Custom fields | [admin/pages-posts/CUSTOM-FIELDS.md](admin/pages-posts/CUSTOM-FIELDS.md) |
| Editor.js block "Video" | [admin/pages-posts/VIDEO.md](admin/pages-posts/VIDEO.md) |
| Editor.js block "Zeitleiste" (timeline) | [admin/pages-posts/TIMELINE.md](admin/pages-posts/TIMELINE.md) |
| Editor.js block "Vorfallsanzeige" (incident timeline: outages, vulnerabilities, CVE, maintenance) | [admin/pages-posts/INCIDENTS.md](admin/pages-posts/INCIDENTS.md) |
| Editorial calendar, expiry and review dates (4.0.0 / 4.1.0) | [admin/pages-posts/EDITORIAL-CALENDAR.md](admin/pages-posts/EDITORIAL-CALENDAR.md) |
| Outbound webhooks | [admin/system-settings/WEBHOOKS.md](admin/system-settings/WEBHOOKS.md) |
| Managed API and integrations | [admin/system-settings/API-INTEGRATIONS.md](admin/system-settings/API-INTEGRATIONS.md) |
| Online payments Stripe / Mollie | [admin/subscription/PAYMENTS.md](admin/subscription/PAYMENTS.md) |
| Membership: schedules, pause, trials, help for operators and members / Mitgliedschaft: Zeitangaben, Pause, Testphase, Hilfe für Betreiber und Mitglieder (4.6.2) | [admin/subscription/MEMBERSHIP.md](admin/subscription/MEMBERSHIP.md) |
| Invoices and credit notes | [admin/subscription/INVOICES.md](admin/subscription/INVOICES.md) |
| E-invoices (ZUGFeRD, XRechnung) / E-Rechnung: Einrichtung, Fristen, Grenzen | [admin/subscription/E-INVOICES.md](admin/subscription/E-INVOICES.md) |
| Roles and capabilities (RBAC) | [admin/users-groups/RBAC.md](admin/users-groups/RBAC.md) |
| Areas of a role and permission check (4.6.1) / Bereiche und „Rechte prüfen“ | [admin/users-groups/CONTENT-RULES.md](admin/users-groups/CONTENT-RULES.md) |
| Community (forum): structure, permissions, moderation, privacy / Community (Forum): Struktur, Rechte, Moderation, Datenschutz | [admin/community/README.md](admin/community/README.md) |
| Performance | [admin/performance/PERFORMANCE.md](admin/performance/PERFORMANCE.md) |
| System & maintenance | [admin/system-settings/README.md](admin/system-settings/README.md) |
| Toolbar: cache & maintenance mode | [admin/system-settings/TOOLBAR.md](admin/system-settings/TOOLBAR.md) |
| Trash (pages, posts, media, hub sites, downloads, forms, knowledge base) | [admin/pages-posts/TRASH.md](admin/pages-posts/TRASH.md) |
| Media tools (regenerate thumbnails, image credits) | [admin/media/MEDIA-TOOLS.md](admin/media/MEDIA-TOOLS.md) |
| Accessibility statement | [admin/legal/ACCESSIBILITY.md](admin/legal/ACCESSIBILITY.md) |
| Forms & submissions (builder, file uploads) | [admin/pages-posts/FORMS.md](admin/pages-posts/FORMS.md) |
| Retention periods (all deletion rules, dry run) | [admin/legal/DATA-RETENTION.md](admin/legal/DATA-RETENTION.md) |
| Recent changes (revision timeline of posts and pages) | [admin/pages-posts/CHANGES.md](admin/pages-posts/CHANGES.md) |
| Translation status | [admin/pages-posts/TRANSLATIONS.md](admin/pages-posts/TRANSLATIONS.md) |
| Content import/export (ZIP) | [admin/system-settings/CONTENT-EXCHANGE.md](admin/system-settings/CONTENT-EXCHANGE.md) |
| Search index & search terms | [admin/system-settings/SEARCH-INDEX.md](admin/system-settings/SEARCH-INDEX.md) |
| MultiSites (admin context per domain: accent, site switcher, plugin assignment, menu layout) | [admin/system-settings/MULTISITES.md](admin/system-settings/MULTISITES.md) |
| AI services (admin) | [admin/system-settings/AI-SERVICES.md](admin/system-settings/AI-SERVICES.md) |
| Mail & mail queue | [admin/system-settings/MAIL.md](admin/system-settings/MAIL.md) |
| Feeds (aggregator, RSS output) | [admin/system-settings/FEEDS.md](admin/system-settings/FEEDS.md) |
| Downloads | [admin/media/DOWNLOADS.md](admin/media/DOWNLOADS.md) |
| Downloads aus GitHub (4.5.3) | [admin/media/DOWNLOADS-GITHUB.md](admin/media/DOWNLOADS-GITHUB.md) |
| Upload page (`/upload`, access, invitations) | [admin/media/UPLOAD-PAGE.md](admin/media/UPLOAD-PAGE.md) |
| Received files (inbox of the upload page) | [admin/media/UPLOAD-INBOX.md](admin/media/UPLOAD-INBOX.md) |
| Newsletter (double opt-in, campaigns, RFC 8058 unsubscribe) | [admin/pages-posts/NEWSLETTER.md](admin/pages-posts/NEWSLETTER.md) |
| Knowledge base (glossary, automatic term linking) | [admin/pages-posts/KNOWLEDGEBASE.md](admin/pages-posts/KNOWLEDGEBASE.md) |
| Core modules | [admin/system-settings/MODULES.md](admin/system-settings/MODULES.md) |
| Backups / updates / monitoring | [admin/system-settings/BACKUP.md](admin/system-settings/BACKUP.md) · [UPDATES.md](admin/system-settings/UPDATES.md) · [MONITORING.md](admin/system-settings/MONITORING.md) |
| Diagnostics | [admin/diagnose/DIAGNOSE.md](admin/diagnose/DIAGNOSE.md) |
| System info | [admin/info/INFO.md](admin/info/INFO.md) |
| Landing pages | [admin/landing-page/LANDING-PAGE.md](admin/landing-page/LANDING-PAGE.md) |
| Subscriptions | [admin/subscription/SUBSCRIPTION-SYSTEM.md](admin/subscription/SUBSCRIPTION-SYSTEM.md) |
| Member dashboard (admin) | [admin/member/README.md](admin/member/README.md) |


The remaining admin sub-pages are listed under [Further admin documents](#further-admin-documents--weitere-admin-dokumente). / Die übrigen Admin-Unterseiten stehen unter [Weitere Admin-Dokumente](#further-admin-documents--weitere-admin-dokumente).

---

## AI | KI-Dienste

**English**

The canonical AI concept, including provider scope and Editor.js translation, is [ai/AI-SERVICES.md](ai/AI-SERVICES.md).

**Deutsch**

Das kanonische KI-Konzept mit Anbieter-Scope und Editor.js-Übersetzung steht in [ai/AI-SERVICES.md](ai/AI-SERVICES.md).

| Document / Dokument | Purpose / Zweck |
|---|---|
| [ai/AI-SERVICES.md](ai/AI-SERVICES.md) | AI services concept, providers, translation |
| [ai/AI-ASSETS.md](ai/AI-ASSETS.md) | AI libraries and assets |
| [admin/system-settings/AI-SERVICES.md](admin/system-settings/AI-SERVICES.md) | Admin settings for AI services |
| [admin/ai/AI-SERVICES.md](admin/ai/AI-SERVICES.md) | Admin pages of the AI services |

---

## Member | Mitgliederbereich

Runtime files are under [`CMS/member/`](../CMS/member/). / Die Runtime-Dateien liegen unter [`CMS/member/`](../CMS/member/).

| Document / Dokument | Purpose / Zweck |
|---|---|
| [member/README.md](member/README.md) | `/member` overview |
| [member/MEMBER-DASHBOARD.md](member/MEMBER-DASHBOARD.md) | Member dashboard |
| [member/COMMUNITY.md](member/COMMUNITY.md) | Community (forum) for members: writing, editor, drafts, subscriptions, profile / Community (Forum) für Mitglieder |
| [member/MEMBER-ROUTES.md](member/MEMBER-ROUTES.md) | Member routes |
| [member/MEMBER-SECURITY.md](member/MEMBER-SECURITY.md) | Member security |

---

## Themes | Theme-Entwicklung

**English**

The runtime loads themes only from `CMS/themes/` (shipped: `cms-default`). The separate repository `365CMS.DE-THEME` is a source tree, not a runtime path.

**Deutsch**

Die Runtime lädt Themes nur aus `CMS/themes/` (ausgeliefert: `cms-default`). Das separate Repository `365CMS.DE-THEME` ist ein Quellbaum, kein Runtime-Pfad.

| Document / Dokument | Purpose / Zweck |
|---|---|
| [theme/LEITFADEN.md](theme/LEITFADEN.md) | Theme development step by step (start here) |
| [theme/README.md](theme/README.md) | Theme system |
| [theme/THEME-DEVELOPMENT.md](theme/THEME-DEVELOPMENT.md) | Theme creation |
| [theme/DEVELOPMENT.md](theme/DEVELOPMENT.md) | Theme development notes |
| [theme/DESIGN-SYSTEM.md](theme/DESIGN-SYSTEM.md) | Design system |
| [theme/COMPONENTS.md](theme/COMPONENTS.md) | Components |
| [theme/JAVASCRIPT.md](theme/JAVASCRIPT.md) | Theme JavaScript |

---

## Plugins | Plugin-Entwicklung

**English**

The runtime loads plugins only from `CMS/plugins/` (shipped: `cms-importer`). The separate repository `365CMS.DE-PLUGINS` is a source tree, not a runtime path.

**Deutsch**

Die Runtime lädt Plugins nur aus `CMS/plugins/` (ausgeliefert: `cms-importer`). Das separate Repository `365CMS.DE-PLUGINS` ist ein Quellbaum, kein Runtime-Pfad.

| Document / Dokument | Purpose / Zweck |
|---|---|
| [plugins/LEITFADEN.md](plugins/LEITFADEN.md) | Plugin development step by step (start here) |
| [plugins/GUIDE.md](plugins/GUIDE.md) | Plugin quick start |
| [plugins/PLUGIN-DEVELOPMENT.md](plugins/PLUGIN-DEVELOPMENT.md) | Full plugin guide |
| [plugins/PLUGIN-MARKETPLACE.md](plugins/PLUGIN-MARKETPLACE.md) | Plugin marketplace (registry, packages) |

---

## Assets | Bibliotheken und eigene Assets

**English**

Asset documents live under [`assets/`](assets/). [assets/README.md](assets/README.md) lists every bundled library with its version; [assets/ASSET.md](assets/ASSET.md) describes paths, update rules and the CSS/JS architecture.

**Deutsch**

Die Asset-Dokumente liegen unter [`assets/`](assets/). [assets/README.md](assets/README.md) führt jede gebündelte Bibliothek mit Version; [assets/ASSET.md](assets/ASSET.md) beschreibt Pfade, Update-Regeln und den Aufbau von CSS und JavaScript.

| Document / Dokument | Purpose / Zweck |
|---|---|
| [assets/README.md](assets/README.md) | Library overview, upstream sources, version monitoring |
| [assets/ASSET.md](assets/ASSET.md) | Runtime bundles, synchronisation rules, CSS/JS architecture |
| [assets/css/README.md](assets/css/README.md) | Own stylesheets / eigene Stylesheets |
| [assets/js/README.md](assets/js/README.md) | Own scripts and ES modules / eigene Skripte und ES-Module |
| [assets/editorjs/README.md](assets/editorjs/README.md) | Editor.js: tools, core blocks (timeline, incidents), sanitizer contract |
| [assets/images/README.md](assets/images/README.md) | Own image assets / eigene Bilddateien |
| [assets/carbon/README.md](assets/carbon/README.md) | Carbon |
| [assets/commonmark/README.md](assets/commonmark/README.md) | league/commonmark (Community Markdown) |
| [assets/cron/README.md](assets/cron/README.md) | Cron library (poliander/cron) |
| [assets/dompurify/README.md](assets/dompurify/README.md) | DOMPurify |
| [assets/htmlpurifier/README.md](assets/htmlpurifier/README.md) | HTMLPurifier |
| [assets/ldaprecord/README.md](assets/ldaprecord/README.md) | LdapRecord |
| [assets/mailer/README.md](assets/mailer/README.md) | Symfony Mailer |
| [assets/melbahja-seo/README.md](assets/melbahja-seo/README.md) | melbahja-seo |
| [assets/mime/README.md](assets/mime/README.md) | Symfony Mime |
| [assets/photoswipe/README.md](assets/photoswipe/README.md) | PhotoSwipe |
| [assets/php-jwt/README.md](assets/php-jwt/README.md) | firebase/php-jwt |
| [assets/psr/README.md](assets/psr/README.md) | PSR interfaces |
| [assets/suneditor/README.md](assets/suneditor/README.md) | SunEditor |
| [assets/tabler/README.md](assets/tabler/README.md) | Tabler Core |
| [assets/tntsearch/README.md](assets/tntsearch/README.md) | TNTSearch |
| [assets/translation/README.md](assets/translation/README.md) | Symfony Translation |
| [assets/twofactorauth/README.md](assets/twofactorauth/README.md) | RobThree TwoFactorAuth |
| [assets/webauthn/README.md](assets/webauthn/README.md) | lbuchs/WebAuthn |

---

## Workflows | Abläufe

**English**

Step-by-step procedures that span several areas.

**Deutsch**

Abläufe Schritt für Schritt, die mehrere Bereiche berühren.

| Document / Dokument | Purpose / Zweck |
|---|---|
| [workflow/CONTENT-MANAGEMENT-WORKFLOW.md](workflow/CONTENT-MANAGEMENT-WORKFLOW.md) | Pages and posts from draft to publication / Seiten und Beiträge vom Entwurf bis zur Veröffentlichung |
| [workflow/MEDIA-UPLOAD-WORKFLOW.md](workflow/MEDIA-UPLOAD-WORKFLOW.md) | Upload paths, validation, delivery / Upload-Wege, Prüfung, Auslieferung |
| [workflow/API-INTEGRATION-WORKFLOW.md](workflow/API-INTEGRATION-WORKFLOW.md) | Using the JSON API and adding plugin routes / JSON-API nutzen und Plugin-Routen anlegen |
| [workflow/MARKETPLACE-WORKFLOW.md](workflow/MARKETPLACE-WORKFLOW.md) | Installing and publishing plugins and themes / Plugins und Themes installieren und veröffentlichen |
| [workflow/UPDATE-DEPLOYMENT-WORKFLOW.md](workflow/UPDATE-DEPLOYMENT-WORKFLOW.md) | Update, manual deployment, rollback / Update, manuelles Deployment, Rückfall |

---

## Status, releases and audits | Stand, Releases und Audits

**English**

Version `4.6.1` (2027-01-02) contains access rules for content and blocks, editorial areas per role, scheduled pages. Version `4.6.0` (2027-01-02) contained e-invoices as ZUGFeRD and XRechnung, business details at checkout, cancel and reissue. Version `4.5.4` (2027-01-02) contained saved list views, accessibility check in the editor and as a report, read-only view as user with a log. Version `4.5.3` (2027-01-01) contained images and screenshots for downloads, sync of download categories with public GitHub repositories. Version `4.5.2` (2027-01-01) contained public upload page with invitations and inbox, download page can be switched off, new page “Cookies and services”. Version `4.5.1` (2027-01-01) contained release packages, multi-stage approval and notes for teams, bulk actions in lists, newsletters from posts, updates keep your own files. Version `4.5.0` (2026-12-31) contained working drafts and approval for published content, command palette (Ctrl+K), defaults for the block editor. Version `4.4.6` (2026-12-30) contained the second large audit with 160 fixes, full backups including private files, colour in the admin area. Version `4.4.5` (2026-12-30) contained performance with large data sets, user groups with many members, privacy and accessibility. Version `4.4.4` (2026-12-30) contained audit fixes: settings, mail delivery, bulk actions, GDPR requests and English member pages. Version `4.4.3` (2026-12-30) added plugin crash protection with safe mode, file integrity check, known devices and leaked passwords, SBOM and AI assistance for more roles. Version `4.4.2` (2026-12-30) added consent mode, structured data from fields, internal link suggestions, translation glossary and XLIFF. Version `4.4.1` (2026-12-29) added focal point and cropping, file replacement with rebuilt sizes, chunked uploads and AI suggestions for alternative texts to the media library. Version `4.4.0` (2026-12-29) added custom fields and content types, further languages, live preview, managed API, backup schedule, broken link checker, form templates with a withdrawal and cancellation function, and table and video layouts; schema `v30` adds twelve tables and the column `custom_fields_json`. Version `4.3.11` (2026-12-29) repairs references to images replaced by the WebP conversion and writes repeated log warnings once per hour. Version `4.3.10` (2026-12-29) fixes data loss in tables, public forms, redirects and slow category archives, and hardens public pages against abuse. Version `4.3.9` (2026-12-28) reworked Settings → Performance → Database (revisions of posts and pages, optimising only where it pays) and no longer rates the server load. Version `4.3.8` (2026-12-28) added Website-Zustand → Webserver & .htaccess (checks and repairs `.htaccess` files, rules for nginx, IIS and Caddy, hosting tips) and removes a directive that made Apache with mod_brotli answer 500. Version `4.3.7` (2026-12-28) fixes the bulk WebP conversion under Settings → Performance → Media optimization (counter, automatic batches, references), without a schema change. Version `4.3.6` (2026-12-28) implements all 179 findings of the audit of the 4.3.x line (security, abuse protection, performance, privacy, backups and core updates, default theme `cms-default` 1.2.0); schema `v29` adds the tables `spam_blacklist` and `monitoring_trends`, the column `post_tag_rel.sort_at`, new indexes and one-time data migrations. Version `4.3.5` (2026-12-27) added link properties in the editor (URL, title, target, link relation) and the “Anzeige” label for sponsored posts and closed the gaps found in the review of 4.3.4, without a schema change. Version `4.3.4` (2026-12-27) fixed the remaining points of the audit of 4.2.0 and updated and trimmed the bundled libraries (all under `CMS/assets/`, no `CMS/vendor/` any more), without a schema change. Version `4.3.3` (2026-12-27) implements the remaining points of the audit of 4.3.0, version `4.3.2` (2026-12-22) fixed its low findings and notes, version `4.3.1` (2026-12-20) its medium findings, all without a schema change. Version `4.3.0` (2026-12-14) added the console `CMS/cli.php`, shared locks for background jobs and alerts by admin notice, mail and webhook; schema `v28` adds the table `alert_state`. Changes per release are in [../Changelog.md](../Changelog.md); release notes are in `RELEASE/README-<version>.md`, the packages of the current release in `RELEASE/PUBLIC/core/365cms/`.

**Deutsch**

Version `4.6.1` (02.01.2027) enthält Zugriffsregeln für Inhalte und Blöcke, Bereiche für Rollen in der Redaktion, Termine bei Seiten. Version `4.6.0` (02.01.2027) enthielt E-Rechnungen als ZUGFeRD und XRechnung, Angaben für Unternehmen in der Kasse, „Stornieren und neu ausstellen“. Version `4.5.4` (02.01.2027) enthielt gespeicherte Listenansichten, Prüfung auf Barrieren im Editor und als Bericht, „Als Benutzer ansehen“ mit Protokoll. Version `4.5.3` (01.01.2027) enthielt eigene Bilder und Screenshots für Downloads, Abgleich von Download-Kategorien mit öffentlichen Repositorys auf GitHub. Version `4.5.2` (01.01.2027) enthielt öffentliche Upload-Seite mit Einladungen und Eingang, Download-Seite abschaltbar, neue Seite „Cookies und Dienste“. Version `4.5.1` (01.01.2027) enthielt Release-Pakete, mehrstufige Freigabe und Notizen für Teams, Mehrfachauswahl in Listen, Newsletter aus Beiträgen, Updates lassen eigene Dateien stehen. Version `4.5.0` (31.12.2026) enthielt Arbeitsfassungen und Freigabe für veröffentlichte Inhalte, Befehlspalette mit Strg+K, Voreinstellungen für den Block-Editor. Version `4.4.6` (30.12.2026) enthielt das zweite große Audit mit 160 Korrekturen, die Vollsicherung mit privaten Dateien und Farbe im Adminbereich. Version `4.4.5` (30.12.2026) enthielt Leistung mit großen Datenmengen, Benutzergruppen mit vielen Mitgliedern, Datenschutz und Barrierefreiheit. Version `4.4.4` (30.12.2026) enthielt Korrekturen aus den Audit-Läufen: Einstellungen, Mailversand, Sammelaktionen, DSGVO-Anträge und englische Mitgliederseiten. Version `4.4.3` (30.12.2026) brachte Fehlerschutz für Plugins mit abgesichertem Modus, Dateiprüfung, bekannte Geräte und geleakte Passwörter, Stückliste und KI-Hilfe für weitere Rollen. Version `4.4.2` (30.12.2026) brachte Consent Mode, strukturierte Daten aus Feldern, interne Linkvorschläge, Fachglossar und XLIFF. Version `4.4.1` (29.12.2026) ergänzte die Mediathek um Fokuspunkt und Zuschnitt, Ersetzen mit neu erzeugten Bildgrößen, Upload in Teilstücken und Alternativtext-Vorschläge per KI. Version `4.4.0` (29.12.2026) brachte eigene Felder und Inhaltstypen, weitere Sprachen, Live-Vorschau, verwaltete API, Zeitplan für Sicherungen, Broken Link Checker, Formularvorlagen mit Widerruf und Kündigung sowie Vorlagen für Tabellen und Videos; Schema `v30` ergänzt zwölf Tabellen und die Spalte `custom_fields_json`. Version `4.3.11` (29.12.2026) repariert Verweise auf Bilder, die die WebP-Konvertierung ersetzt hat, und schreibt gleiche Warnungen nur einmal je Stunde ins Protokoll. Version `4.3.10` (29.12.2026) behebt Datenverlust in Tabellen, Fehler in Formularen und Weiterleitungen und langsame Kategorien und sichert öffentliche Seiten gegen Missbrauch ab. Version `4.3.9` (28.12.2026) überarbeitete Einstellungen → Performance → Datenbank (Revisionen von Beiträgen und Seiten, Optimieren nur bei Bedarf) und bewertet die Serverlast nicht mehr. Version `4.3.8` (28.12.2026) ergänzte Website-Zustand → Webserver & .htaccess (prüft und repariert `.htaccess`-Dateien, Regeln für nginx, IIS und Caddy, Hoster-Tipps) und entfernt eine Direktive, mit der Apache samt mod_brotli auf alles mit 500 antwortete. Version `4.3.7` (28.12.2026) korrigierte die WebP-Massenkonvertierung unter Einstellungen → Performance → Medien-Optimierung (Zähler, automatische Batches, Verweise), ohne Schemaänderung. Version `4.3.6` (28.12.2026) setzte alle 179 Befunde aus dem Audit der Linie 4.3.x um (Sicherheit, Missbrauchsschutz, Leistung, Datenschutz, Sicherungen und Core-Update, Standard-Theme `cms-default` 1.2.0); das Schema `v29` ergänzt die Tabellen `spam_blacklist` und `monitoring_trends`, die Spalte `post_tag_rel.sort_at`, neue Indizes und einmalige Datenübernahmen. Version `4.3.5` (27.12.2026) brachte Link-Eigenschaften im Editor (Adresse, Titel, Ziel, Linkbeziehung) und die Kennzeichnung „Anzeige“ für Beiträge und schloss die Lücken aus der Nachprüfung von 4.3.4, ohne Schemaänderung. Version `4.3.4` (27.12.2026) behob die Restpunkte aus dem Audit von 4.2.0 und aktualisierte und bereinigte die mitgelieferten Bibliotheken (alle unter `CMS/assets/`, kein `CMS/vendor/` mehr), ohne Schemaänderung. Version `4.3.3` (27.12.2026) setzt die restlichen Punkte aus dem Audit von 4.3.0 um, Version `4.3.2` (22.12.2026) behob dessen Befunde „niedrig“ und Hinweise, Version `4.3.1` (20.12.2026) die Befunde „mittel“, alle ohne Schemaänderung. Version `4.3.0` (14.12.2026) brachte die Konsole `CMS/cli.php`, gemeinsame Sperren für Hintergrundaufgaben und Alarme per Admin-Hinweis, Mail und Webhook; das Schema `v28` ergänzt die Tabelle `alert_state`. Änderungen je Release stehen in [../Changelog.md](../Changelog.md), Release-Hinweise unter `RELEASE/README-<Version>.md`, die Pakete des aktuellen Release unter `RELEASE/PUBLIC/core/365cms/`.

| Document / Dokument | Purpose / Zweck |
|---|---|
| [core/STATUS.md](core/STATUS.md) | Release state, open items / Release-Stand, offene Punkte |
| [../Changelog.md](../Changelog.md) | Changes per release / Änderungen je Release |
| [admin/community/README.md](admin/community/README.md) | Community module (4.2.0): administration, permissions, privacy, moderation |
| [admin/security/SECURITY-AUDIT.md](admin/security/SECURITY-AUDIT.md) | Runtime security check `/admin/security-audit` |

---

## Further admin documents | Weitere Admin-Dokumente

**English** / **Deutsch**

Admin pages not listed above; the area READMEs link them as well. / Admin-Seiten, die oben nicht einzeln stehen; die Bereichs-READMEs verlinken sie zusätzlich.

**`admin/ai/`**

- [admin/ai/AI-SERVICES.md](admin/ai/AI-SERVICES.md): Admin, KI-Dienste (AI Services)

**`admin/dashboard/`**

- [admin/dashboard/DASHBOARD.md](admin/dashboard/DASHBOARD.md): Admin, Dashboard

**`admin/diagnose/`**

- [admin/diagnose/README.md](admin/diagnose/README.md): Admin, Diagnose & Protokolle
- [admin/diagnose/WEBSERVER.md](admin/diagnose/WEBSERVER.md): Webserver & .htaccess prüfen und reparieren

**`admin/info/`**

- [admin/info/README.md](admin/info/README.md): Admin, Info

**`admin/landing-page/`**

- [admin/landing-page/README.md](admin/landing-page/README.md): Admin, Landingpage

**`admin/legal/`**

- [admin/legal/COOKIES.md](admin/legal/COOKIES.md): Admin, Cookie-Manager & Einwilligung
- [admin/legal/DELETION-REQUESTS.md](admin/legal/DELETION-REQUESTS.md): Admin, Löschanträge (Art. 17 DSGVO)
- [admin/legal/DSGVO.md](admin/legal/DSGVO.md): Admin, DSGVO-Anfragen (Auskunft & Löschung)
- [admin/legal/LEGAL.md](admin/legal/LEGAL.md): Admin, Rechtsseiten

**`admin/media/`**

- [admin/media/MEDIA.md](admin/media/MEDIA.md): Admin, Medienverwaltung

**`admin/pages-posts/`**

- [admin/pages-posts/COMMENTS.md](admin/pages-posts/COMMENTS.md): Admin, Kommentare
- [admin/pages-posts/HUBSITES.md](admin/pages-posts/HUBSITES.md): Admin, Hub-Sites
- [admin/pages-posts/PAGES.md](admin/pages-posts/PAGES.md): Admin, Seiten
- [admin/pages-posts/SETTINGS.md](admin/pages-posts/SETTINGS.md): Admin, Inhalts-Einstellungen
- [admin/pages-posts/TABLES.md](admin/pages-posts/TABLES.md): Admin, Tabellen (Site Tables)
- [admin/pages-posts/TOC.md](admin/pages-posts/TOC.md): Admin, Inhaltsverzeichnis (TOC)

**`admin/performance/`**

- [admin/performance/README.md](admin/performance/README.md): Admin, Performance

**`admin/plugins/`**

- [admin/plugins/MARKETPLACE.md](admin/plugins/MARKETPLACE.md): Admin, Plugin-Marketplace
- [admin/plugins/README.md](admin/plugins/README.md): Admin, Plugins
- [admin/plugins/UPDATES.md](admin/plugins/UPDATES.md): Admin, Plugin-Updates

**`admin/security/`**

- [admin/security/ANTISPAM.md](admin/security/ANTISPAM.md): Admin, Anti-Spam
- [admin/security/FIREWALL.md](admin/security/FIREWALL.md): Admin, Firewall

**`admin/seo/`**

- [admin/seo/ANALYTICS.md](admin/seo/ANALYTICS.md): Admin, Analysen & Tracking
- [admin/seo/README.md](admin/seo/README.md): Admin, SEO
- [admin/seo/REDIRECTS.md](admin/seo/REDIRECTS.md): Admin, Weiterleitungen & 404-Monitor

**`admin/subscription/`**

- [admin/subscription/ORDERS.md](admin/subscription/ORDERS.md): Admin, Bestellungen & Zuweisung
- [admin/subscription/MEMBERSHIP.md](admin/subscription/MEMBERSHIP.md): Admin, Mitgliedschaft, Zeitangaben und Testphase
- [admin/subscription/PACKAGES.md](admin/subscription/PACKAGES.md): Admin, Abo-Pakete
- [admin/subscription/README.md](admin/subscription/README.md): Admin, Aboverwaltung

**`admin/system-settings/`**

- [admin/system-settings/SYSTEM.md](admin/system-settings/SYSTEM.md): Admin, Allgemeine Einstellungen

**`admin/themes-design/`**

- [admin/themes-design/CUSTOMIZER.md](admin/themes-design/CUSTOMIZER.md): Admin, Theme-Customizer
- [admin/themes-design/DASHBOARD-WIDGETS.md](admin/themes-design/DASHBOARD-WIDGETS.md): Admin, Dashboard-Widgets
- [admin/themes-design/EDITOR.md](admin/themes-design/EDITOR.md): Admin, Theme-Explorer (Dateieditor)
- [admin/themes-design/FONTS.md](admin/themes-design/FONTS.md): Admin, Schriftverwaltung
- [admin/themes-design/MARKETPLACE.md](admin/themes-design/MARKETPLACE.md): Admin, Theme-Verwaltung & Theme-Marktplatz
- [admin/themes-design/MENUS.md](admin/themes-design/MENUS.md): Admin, Theme-Menüs

**`admin/users-groups/`**

- [admin/users-groups/CONTENT-RULES.md](admin/users-groups/CONTENT-RULES.md): Admin, Bereiche und „Rechte prüfen“
- [admin/users-groups/GROUPS.md](admin/users-groups/GROUPS.md): Admin, Gruppen
- [admin/users-groups/USERS.md](admin/users-groups/USERS.md): Admin, Benutzer
- [admin/users-groups/VIEW-AS.md](admin/users-groups/VIEW-AS.md): Admin, Als Benutzer ansehen

