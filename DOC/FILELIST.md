# 365CMS Projektdokumentation | FILELIST
> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable | **Schema:** v38

## Table of contents | Inhaltsverzeichnis

- [1. Repository picture](#1-repository-picture--gesamtbild-des-repositories)
- [2. Runtime under CMS/](#2-runtime-under-cms--produktive-kernstruktur-unter-cms)
- [3. Inventory vs this map](#3-inventory-vs-this-map--inventar-und-strukturkarte)
- [4. config](#4-cmsconfig--konfiguration)
- [5. core](#5-cmscore--technischer-kern)
- [6. admin](#6-cmsadmin--backend-struktur)
- [7. assets](#7-cmsassets--produktive-frontend-admin-assets)
- [8. member](#8-cmsmember--benutzerbereich)
- [9. plugins](#9-cmsplugins--produktiv-geladene-plugins)
- [10. themes](#10-cmsthemes--produktiv-geladene-themes)
- [11. Other CMS areas](#11-other-cms-areas--weitere-runtime-bereiche)
- [12. DOC](#12-doc--dokumentationsbaum)
- [13. Sibling repositories](#13-sibling-repositories--benachbarte-repositories)
- [14. Task orientation](#14-task-orientation--schnelle-orientierung-nach-aufgabenart)
- [15. Summary](#15-summary--kurzfazit)

---

## 1. Repository picture | Gesamtbild des Repositories

**English**

This file is the **readable structure map**. It answers: where does something live, what does the running CMS load, and which paths matter when you change code.

Product version in code: `4.6.1` (`CMS/core/Version.php`). PHP: 8.4.1+. Schema: `v38`.

**Deutsch**

Diese Datei ist die **lesbare Strukturkarte**. Sie beantwortet: wo liegt etwas, was lädt das laufende CMS, und welche Pfade zählen bei Änderungen.

Produktversion im Code: `4.6.1` (`CMS/core/Version.php`). PHP: 8.4.1+. Schema: `v38`.

### 1.1 Workspace context | Workspace-Kontext

**English**

Relevant repositories in the workspace:

- `365CMS.DE-MAIN`, this repository, **productive runtime base**
- `365CMS.DE-THEME`, separate theme source repository
- `365CMS.DE-PLUGINS`, separate plugin source repository

The CMS loads themes and plugins only from `CMS/themes/` and `CMS/plugins/`.

**Deutsch**

Relevante Repositories im Workspace:

- `365CMS.DE-MAIN`, dieses Repository, **produktive Laufzeitbasis**
- `365CMS.DE-THEME`, separates Theme-Quellrepository
- `365CMS.DE-PLUGINS`, separates Plugin-Quellrepository

Das CMS lädt Themes und Plugins nur aus `CMS/themes/` und `CMS/plugins/`.

### 1.2 Root of this repository | Wurzel dieses Repositories

| Path | Purpose / Zweck |
|---|---|
| `CMS/` | productive application runtime |
| `DOC/` | documentation |
| `RELEASE/` | `README-<version>.md` of the current release and `PUBLIC/`, the marketplace upload (core, public plugins and themes) with `SHA256SUMS`; since 4.3.4 the core packages are only in `PUBLIC/core/365cms/` (`365CMS-<version>-update.zip`, `-full.zip`, `update.json`), unsigned since 4.2.21. `tools/build-release.php` builds the core packages reproducibly from a commit (4.3.0; its output `365CMS-<version>-*` under `RELEASE/` is not committed), `tools/build-public.php` copies them into `PUBLIC/`, `tools/sign-update.php` signs and verifies packages (4.2.9) once signing is used again |
| `DOC_PLAN/` | internal planning and audit reports (not part of the public documentation) |
| `LICENSE` | licence (AGPL-3.0-or-later) |
| `SCREENSHOTS/` | screenshots |
| `CODE_OF_CONDUCT.md` | code of conduct |
| `README.md` | public README |
| `Changelog.md` | changelog |

`ASSETS/` and `tools/` are not part of this repository. The automated tests are versioned in the repository; the documentation does not list individual test suites. / `ASSETS/` und `tools/` gehören nicht zu diesem Repository. Die automatisierten Tests sind im Repository versioniert; die Dokumentation nennt keine einzelnen Test-Suiten.

Rule: **always know whether you are editing runtime, documentation, or source context.**

Regel: **immer klären, ob gerade Runtime, Doku oder Quellkontext bearbeitet wird.**

---

## 2. Runtime under CMS/ | Produktive Kernstruktur unter CMS/

**English**

`CMS/` is the application the web server should serve.

**Deutsch**

`CMS/` ist die Anwendung, die der Webserver ausliefern soll.

| Path | Purpose / Zweck |
|---|---|
| `.htaccess` | rewrite and protection rules |
| `index.php` | public entry |
| `config.php` | config stub, PHP 8.4.1+ gate |
| `config/` | real configuration |
| `install.php` / `install/` | installer |
| `cron.php` | cron entry |
| `cli.php` | console (4.3.0), CLI only; `.htaccess` and the nginx example block it ([core/CLI.md](core/CLI.md)) |
| `update-recover.php` | recovery after a core update aborted in the middle of the file swap (4.3.4), CLI only, without core/config/database; `.htaccess` and the nginx example block it ([admin/system-settings/UPDATES.md](admin/system-settings/UPDATES.md#abbruch-und-wiederherstellung)) |
| `update.php` / `update.json` | updates |
| `orders.php` | orders entry |
| `core/` | bootstrap, security, routing, services |
| `admin/` | backend |
| `member/` | member area |
| `themes/` | theme runtime |
| `plugins/` | plugin runtime |
| `assets/` | CSS, JS, bundled libraries |
| `includes/` | helpers |
| `lang/` | `de.yaml`, `en.yaml` |
| `views/` | extra views |
| `uploads/`, `logs/`, `backups/` | storage / ops; `cache/` and `private/` are created at runtime when needed |
| `licenses/`, `LICENSE`, `THIRD-PARTY-NOTICES.md` | licences |

Hotspots: `core/Bootstrap.php`, `core/Security.php`, `core/ThemeManager.php`, `core/PluginManager.php`, `admin/`, `assets/js/`, `member/includes/class-member-controller.php`.

---

## 3. Inventory vs this map | Inventar und Strukturkarte

**English**

Do not use the old 467-file / 28.03.2026 numbers. Current counts and file lists are in [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md). `DOC/_cms_inventory_current.txt` does not exist.

| Document | Role |
|---|---|
| [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md) | inventory |
| [FILELIST.md](FILELIST.md) | this readable map |
| [DEVLIST.md](DEVLIST.md) | architecture and contracts |
| [FILESTRUCTUR.md](FILESTRUCTUR.md) | repository layout |

**Deutsch**

Zählungen und Dateilisten stehen in [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md).

---

## 4. CMS/config/ | Konfiguration

**English** / **Deutsch**

| File | Purpose / Zweck |
|---|---|
| `config/.htaccess` | deny direct access |
| `config/app.php` | DB, keys, paths, SMTP, LDAP, JWT, HSTS, theme, encryption key ring, backup path |
| `config/media-meta.json` | media metadata |

`config/app.php` defines `ABSPATH`, `CMS_DEBUG`, `DB_*`, `AUTH_KEY`, `SECURE_AUTH_KEY`, `NONCE_KEY`, `SITE_NAME`, `SITE_URL` (no trailing slash, no subdirectory), `ADMIN_EMAIL`, `CMS_VERSION` from `Version::CURRENT`, path constants, `DEFAULT_THEME = cms-default`, login limits, optional LDAP/JWT/SMTP and, since 4.0.0, `CMS_ENCRYPTION_KEY` / `CMS_ENCRYPTION_KEYS_PREVIOUS` (key ring for encrypted secrets and backups) and `CMS_BACKUP_PATH` (backup directory); since 4.3.0 optionally `CMS_LOCK_PATH` (lock directory shared by web server and console).

Changes here affect bootstrap, HTTPS, sessions, mail, LDAP, JWT, and logging at once.

---

## 5. CMS/core/ | Technischer Kern

**English**

If you need to know **how** 365CMS works, start in `core/`. Suggested order: `Bootstrap.php` → router/manager → service → Auth/Security/Hooks → then views.

Bootstrap modes (`Bootstrap::detectMode()`):

| Mode | Trigger |
|---|---|
| `cli` | `PHP_SAPI === 'cli'` |
| `api` | path starts with `/api/` |
| `admin` | path is `/admin` or starts with `/admin/` |
| `web` | everything else |

**Deutsch**

Wer verstehen will, **wie** 365CMS arbeitet, beginnt in `core/`. Lesereihenfolge: `Bootstrap.php` → Router/Manager → Service → Auth/Security/Hooks → danach Views.

Bootstrap-Modi (`Bootstrap::detectMode()`):

| Modus | Auslöser |
|---|---|
| `cli` | `PHP_SAPI === 'cli'` |
| `api` | Pfad beginnt mit `/api/` |
| `admin` | Pfad ist `/admin` oder beginnt mit `/admin/` |
| `web` | alles andere |

Root classes, Auth, Routing, and the service list are inventoried in [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md). Service families:

| Family | Examples |
|---|---|
| Mail | `MailService`, `MailQueueService`, `MailLogService`, `AzureMailTokenProvider`, `GraphApiService` |
| SEO | `SEOService`, `SeoAnalysisService`, `RedirectService`, `SitemapService` |
| Media | `MediaService`, `MediaDeliveryService`, `FileUploadService`, `ImageService` |
| Editor | `EditorJsService`, `EditorJsRenderer`, `EditorService`, `PostPublishChecklistService`, `PostRevisionService`, `RevisionMaintenanceService` (4.3.9) |
| Admin UI | `AdminNavigationService`, `AdminListIcons`, `AdminUiPreferenceService`, `AdminSiteContextService`, `PluginSiteAssignmentService`, `AdminNoticeService` |
| Admin menu | `Services/AdminMenu/`: `CoreCatalog`, `ProfileLayouts`, `MenuRegistry`, `MenuBuilder`, `LayoutValidator`, `LayoutRepository`, `BadgeProvider`, `AdminMenuService` ([admin/ADMIN-MENU.md](admin/ADMIN-MENU.md)) |
| Content functions | `Forms/` (`FormService`, `FormSubmissionService`, `FormUploadService` …), `Downloads/`, `Knowledgebase/` (Repository, Linker, CSV-Pakete, Provider), `Newsletter/` (Repository, Mailer, Dispatcher, Frontend, DSGVO), `Trash/` + `TrashListActions`, `Exchange/` (`ContentExchangeService` + providers), `Search/` (`SearchIndexService`, `SearchTermStatsService`), `ContentChangesService`, `TranslationStatusService`, `Media/ThumbnailRegenerationService`, `Media/MediaLicenseService`, `Legal/AccessibilityStatementService` |
| System | `AdminToolbarService` (cache, maintenance), `LoginThrottleSettings`, `EnvironmentInfoService`, `DataRetentionService` + `Retention/` |
| Extension points | `FeatureHooks\Registry`, `BatchJobService`, `PrivateStorageService`, `IntegratedPluginService`, `PluginMigration\PluginMigrator`, `Retention\RetentionRule`, `EditorJs\EditorJsBlockRegistry`, `ContentTypes\ContentTypeRegistry` ([core/CONTENT-TYPE-PROVIDERS.md](core/CONTENT-TYPE-PROVIDERS.md)) |
| Identity & security | `Security/PasswordPolicyService`, `Security/MfaEnforcementService`, `Security/UpdateSignatureVerifier` + `Security/UpdateTrustAnchors` (signed core updates, 4.2.9), `Security/StoredSecretKeyReport` (key IDs of stored secrets for the security audit, 4.3.4), `PluginGuard`, `Security/{EmergencyAccessService,EmergencyAccessPage,FileIntegrityService,LeakedPasswordService,KnownDeviceService,SbomService}`, `AI/AiRoleAccess` (4.4.3), `Auth/SSO/` (Entra ID), `Routing/SsoRouter` |
| Media | `Media/AvifDerivativeService`, `Media/AvifRegenerationService`, `Media/ImageOrientation`, `Media/ImagePixelLimit`, `Media/ImageMetadataStripper`, `Media/UploadPathRepairService` (4.3.6), `Media/TemporaryUploads` (4.6.1), `Media/MediaReferenceRepairService` (4.3.11), `Media/MediaPresentation`, `Media/ChunkedUploadService`, `Media/LocalUploadSource`, `Media/AltTextSuggestionService` (4.4.1), `Links/InternalLinkAdvisor`, `Links/LinkSuggestionMatcher`, `SEO/EntrySchema`, `Content/Translation/{ContentTexts,TranslationGlossary,XliffDocument,XliffExchangeService}` (4.4.2), `Media/WebpConversionService`, `Media/MediaReferenceRewriter` (4.3.7), `Media/MediaUsageIndex`, `Media/MediaReferenceExtractor`, `Media/Usage/` |
| Editorial | `Content/ContentStatus`, `Content/ContentWorkflow`, `Content/ContentExpiryService`, `Content/CustomFields/` und `Content/Types/` (4.4.0), `Content/Translation/` (4.4.0), `Content/Drafts/` (working copies of published content) and `Content/Approval/PublishGate` (4.5.0), `Content/Approval/` (approval stages), `Content/Notes/` (notes and tasks) and `Content/Releases/` (release packages, 4.5.1), `Content/Access/` (areas of a role, 4.6.1), `ReusableBlocks/ReusableBlockService`, `Legal/LegalTextContent` (legal texts in Editor.js, 4.2.17) |
| Editor.js core blocks | `EditorJs/EditorJsBlockRegistry` with `Timeline/TimelineBlock` (4.2.21), `Incident/IncidentBlock` (4.2.23), `Video/VideoBlock` (4.4.0), download, form and template blocks; tool scripts in `assets/js/editor-blocks/` |
| Web server | `WebServer/WebServerConfigService`, `WebServer/WebServerDetector`, `WebServer/HtaccessInspector`, `WebServer/RewriteRuleSet`, `WebServer/HosterCatalog` (4.3.8) |
| Cookies and services | `Cookies/` (4.5.2): `CookieInventory`, `CookiePage`, `CookiePageController`, `CookiePageOutput`, `CookiePageView`, `CookieTexts`, `CoreCookies` |
| Public upload page | `PublicUpload/` (4.5.2): `InvitationLink`, `PublicUploadSettings`, `UploadAccess`, `UploadGrant`, `UploadInbox`, `UploadIntake`, `UploadInvitationMailer`, `UploadInvitationService`, `UploadLimits`, `UploadNotifier`, `UploadPage`, `UploadPageController`, `UploadRepository`, `UploadText`, `UploadTypePolicy` |
| Operations | `Backup/BackupScheduleService`, `Backup/OffsiteBackupService` (+ `S3Client`, `SigV4Signer`), `Backup/PrivateBackupAreas`, `Backup/RestoreJournal` (4.4.6), `Webhooks/WebhookService`, `PublicApi/` (managed API, 4.4.0), `Payments/PaymentService` (Stripe, Mollie), `Routing/PaymentRouter` |
| Landing | `LandingPageService` + `Services/Landing/` |
| AI | `Services/AI/` (admin area only) |
| Member | `AccountPrivacyExport` (Kern-Datei der Admin-Auskunft), `MemberService`, `MessageService`, `PrivacyExportFiles` (Datenschutz-Exportdateien: Löschen je Person, Tageslauf; 4.3.6), `UserDataEraser` (Aufräumen beim endgültigen Löschen eines Kontos, seit 4.3.6 samt Upload-Ordnern), `UserDataExporter` (Kern-Tabellen für Selbst- und Admin-Auskunft) |
| Ops | `BackupService`, `UpdateService`, `Update/OwnFileKeeper` (4.5.1), `StatusService`, `SystemService` |
| Operations core (4.3.0) | `core/Ops/`: `JobLock` (shared locks of cron, mail queue, backup, schema and other jobs), `Preflight` (checks for admin, console and cron), `RunResult`, `OpsContext`, `Redactor`, `OpcacheResetRequest` (4.3.2: OPcache reset marker and result) |
| Console (4.3.0) | `core/Cli/`: `Application`, `Input`, `Output`, `OutputCapture` (4.3.3, stray output), `PluginCommands` (filter `cms_cli_commands`), `Commands/` (one class per command) ([core/CLI.md](core/CLI.md)) |
| Schema (4.3.6) | `Services/Schema/SchemaV29` (indexes and one-time data steps of schema v29), `Services/VisitorKey` (visitor key instead of the session ID in statistics) ([core/DATABASE-SCHEMA.md](core/DATABASE-SCHEMA.md#schema-v29-436)) |
| Alerts (4.3.0) | `Services/Alerts/`: `AlertService`, `AlertSettings`, `AlertSchema`, `AlertTypes`, `AlertAdmin`, `Channels/` (admin notice, webhook `alert.raised`, mail), `Sources/` (event sources and hourly checks) ([admin/system-settings/MONITORING.md](admin/system-settings/MONITORING.md#alarmierung-seit-430)) |

---

## 6. CMS/admin/ | Backend-Struktur

**English**

The current admin tree contains HTTP entries, modules, views, shared partials, log UI and settings tabs:

- `CMS/admin/*.php`. HTTP entry points
- `CMS/admin/modules/<domain>/`, domain modules (`comments`, `community`, `content`, `content-types`, `custom-fields`, `dashboard`, `downloads`, `feeds`, `forms`, `hub`, `knowledgebase`, `landing`, `legal`, `media`, `member`, `menus`, `newsletter`, `pages`, `plugins`, `posts`, `reusable-blocks`, `security`, `seo`, `settings`, `subscriptions`, `system`, `tables`, `themes`, `toc`, `translations`, `trash`, `uploads`, `users`)
- `CMS/admin/views/`, templates
- `CMS/admin/partials/`, shared chrome (including sidebar)
- `CMS/admin/logs/`, log UI helpers
- `CMS/admin/settings-tabs/`, extension tabs of `/admin/settings` (`admin-menu.php`, `feeds.php`, `security.php`, `sso.php`)

Notable routes present as files: `/admin/cms-loginpage` (`cms-loginpage.php`), `/admin/cms-logs` (`cms-logs.php`), AI admin scripts (`ai-services.php`, `ai-content-creator.php`, `ai-seo-creator.php`, `ai-translation.php`, …), the JSON endpoints `admin-ui.php` (admin shell) and `post-editor-api.php` (post editor) plus `plugin-assignment.php`, `multisites.php` (MultiSites) and `configuration.php` (tile pages `/admin/configuration[?group=…]`). Content and tool pages added in 4.0.0: `forms.php`, `form-submissions.php`, `downloads.php`, `knowledgebase.php`, `newsletter.php`, `editorial-calendar.php`, `trash.php`, `content-changes.php`, `translations.php`, `search-index.php`, `content-exchange.php`, `data-retention.php`, `media-tools.php`, each long-running one with a JSON endpoint `*-api.php`.

**Deutsch**

Der aktuelle Admin-Baum enthält HTTP-Einstiege, Module, Views, gemeinsame Partials, Log-UI und Einstellungs-Tabs:

- `CMS/admin/*.php`. HTTP-Einstiege
- `CMS/admin/modules/<domain>/`. Fachmodule
- `CMS/admin/views/`. Templates
- `CMS/admin/partials/`, gemeinsame Oberfläche (inkl. Sidebar)
- `CMS/admin/logs/`. Log-UI
- `CMS/admin/settings-tabs/`. Erweiterungs-Tabs von `/admin/settings` (`admin-menu.php`, `feeds.php`, `security.php`, `sso.php`)

Besondere Dateien: `cms-loginpage.php`, `cms-logs.php`, AI-Admin-Skripte (`ai-services.php`, `ai-content-creator.php`, `ai-seo-creator.php`, `ai-translation.php`, …), die JSON-Endpunkte `admin-ui.php` (Admin-Shell) und `post-editor-api.php` (Beitragseditor) sowie `plugin-assignment.php`, `multisites.php` (MultiSites) und `configuration.php` (Kachelseiten `/admin/configuration[?group=…]`). Seit 4.0.0 außerdem die Inhalts- und Werkzeugseiten `forms.php`, `form-submissions.php`, `downloads.php`, `knowledgebase.php`, `newsletter.php`, `editorial-calendar.php`, `trash.php`, `content-changes.php`, `translations.php`, `search-index.php`, `content-exchange.php`, `data-retention.php`, `media-tools.php`, bei langen Aufgaben mit JSON-Endpunkt `*-api.php`.

---

## 7. CMS/assets/ | Produktive Frontend-/Admin-Assets

**English**

Runtime assets are under `CMS/assets/`, not in the former `ASSETS/` folder (no longer in the repository).

- `assets/css/`. Admin, content, media, member, public and Community stylesheets; use the directory inventory in [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md) rather than a copied total.
- `assets/js/`. Top-level scripts plus local ES modules in `admin-shell/`, `captcha/`, `community/`, `editor-blocks/`, `member/` and `post-editor/` (no build step)
- `assets/fonts/`. Inter, Source Serif 4, JetBrains Mono as local WOFF2 files
- bundled libraries, see [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md)

`cookieconsent`, `elfinder`, `filepond`, and `msgraph` directories are **not** present under `CMS/assets/` in this tree. `cookieconsent-init.js` still exists.

**Deutsch**

Runtime-Assets liegen unter `CMS/assets/`, nicht im früheren Ordner `ASSETS/` (nicht mehr im Repository).

- `assets/css/`. Stylesheets für Admin, Inhalte, Medien, Mitglieder, Öffentlichkeit und Community; statt kopierter Zahlen gilt das Inventar in [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md).
- `assets/js/`. Skripte auf oberster Ebene plus lokale ES-Module in `admin-shell/`, `captcha/`, `community/`, `editor-blocks/`, `member/` und `post-editor/` (ohne Build-Schritt)
- `assets/fonts/`. Inter, Source Serif 4, JetBrains Mono als lokale WOFF2-Dateien
- gebündelte Bibliotheken, siehe [CMSFILESTRUCTUR.md](CMSFILESTRUCTUR.md)

Die Ordner `cookieconsent`, `elfinder`, `filepond` und `msgraph` liegen in diesem Baum **nicht** unter `CMS/assets/`. `cookieconsent-init.js` existiert weiterhin.

---

## 8. CMS/member/ | Benutzerbereich

**English**

Current pages include dashboard, contents, favorites, invoices, media, messages, notifications, plugin-section, privacy, profile, security and subscription. The Community is loaded through the plugin-section registry, controller `member/includes/class-member-controller.php`, router `core/Routing/MemberRouter.php`, and Community services.

**Deutsch**

Aktuelle Seiten sind Dashboard, Deine Inhalte, Favoriten, Rechnungen, Medien, Nachrichten, Benachrichtigungen, Plugin-Bereich, Datenschutz, Profil, Sicherheit und Abo. Die Community wird über die Plugin-Section-Registry, `member/includes/class-member-controller.php`, `core/Routing/MemberRouter.php` und die Community-Dienste geladen.

---

## 9. CMS/plugins/ | Produktiv geladene Plugins

**English**

Loaded by `PluginManager` from `CMS/plugins/<slug>/`. Currently installed: **`cms-importer`** only. Sibling repo `365CMS.DE-PLUGINS` is not an automatic load path.

**Deutsch**

Geladen durch `PluginManager` aus `CMS/plugins/<slug>/`. Derzeit installiert: nur **`cms-importer`**. Das Nachbar-Repo `365CMS.DE-PLUGINS` ist kein automatischer Ladepfad.

---

## 10. CMS/themes/ | Produktiv geladene Themes

**English**

`ThemeManager` reads the active theme from settings and uses `themes/<slug>/`. Currently installed: **`cms-default`**. Fallback constant: `DEFAULT_THEME = cms-default`. Typical files: `style.css`, `functions.php`, `index.php`, `header.php`, `footer.php`, `page.php`, `home.php`, `404.php`, `search.php`, `theme.json`, `update.json`. Sibling repo `365CMS.DE-THEME` is not an automatic load path.

**Deutsch**

`ThemeManager` liest das aktive Theme aus den Settings und nutzt `themes/<slug>/`. Derzeit installiert: **`cms-default`**. Fallback: `DEFAULT_THEME = cms-default`. Das Nachbar-Repo `365CMS.DE-THEME` ist kein automatischer Ladepfad.

---

## 11. Other CMS areas | Weitere Runtime-Bereiche

**English** / **Deutsch**

| Path | Notes |
|---|---|
| `CMS/includes/` | 12 helper files, including `wordpress-compat.php` and `admin-menu-profiles.php` |
| `CMS/lang/` | `de.yaml`, `en.yaml` |
| `CMS/logs/` | `LOG_PATH`: not `var/logs/` (that directory does not exist here) |
| `CMS/uploads/` | public uploads; `.gitkeep` and `.htaccess` in git |
| `CMS/cache/` | runtime-created cache, when enabled |
| `CMS/install/` | 11 installer files (six steps, including "Admin layout"; since 4.3.6 also `views/reauth.php`, password prompt before a web reinstall) |
| `CMS/assets/dompdf/` | Dompdf: **no TCPDF** |
| `CMS/views/` | extra views: `auth/`, `community/`, `downloads/`, `feeds/`, `knowledgebase/`, `member/`, `newsletter/`, `partials/` |
| `CMS/private/` | private storage (`CMS_PRIVATE_PATH`), created at runtime |
| `CMS/licenses/` | licence texts of bundled components |
| `CMS/backups/` | local backups, protected |

---

## 12. DOC/ | Dokumentationsbaum

**English**

Canonical `DOC/` files: `README.md`, `INDEX.md`, `INSTALLATION.md`, `DEVLIST.md`, `FILELIST.md`, `FILESTRUCTUR.md`, `CMSFILESTRUCTUR.md`.

Subfolders: `admin/`, `ai/`, `assets/`, `core/`, `member/`, `plugins/`, `theme/`, `workflow/`.

Asset Markdown is under `DOC/assets/`. Open gaps are tracked in `core/STATUS.md`. [INDEX.md](INDEX.md) lists every document.

**Deutsch**

Kanonische `DOC/`-Dateien: `README.md`, `INDEX.md`, `INSTALLATION.md`, `DEVLIST.md`, `FILELIST.md`, `FILESTRUCTUR.md`, `CMSFILESTRUCTUR.md`.

Unterordner: `admin/`, `ai/`, `assets/`, `core/`, `member/`, `plugins/`, `theme/`, `workflow/`.

Asset-Markdown liegt unter `DOC/assets/`. Offene Lücken stehen in `core/STATUS.md`. [INDEX.md](INDEX.md) führt jedes Dokument.

---

## 13. Sibling repositories | Benachbarte Repositories

**English**

`365CMS.DE-THEME` and `365CMS.DE-PLUGINS` hold sources. Runtime effect requires files under `CMS/themes/` or `CMS/plugins/`.

**Deutsch**

`365CMS.DE-THEME` und `365CMS.DE-PLUGINS` enthalten Quellen. Runtime-Wirkung entsteht erst unter `CMS/themes/` bzw. `CMS/plugins/`.

---

## 14. Task orientation | Schnelle Orientierung nach Aufgabenart

| If you … / Wenn du … | start at / beginne bei |
|---|---|
| Bootstrap | `CMS/core/Bootstrap.php`, `CMS/config/app.php` |
| Auth / MFA / Passkeys | `CMS/core/Auth.php`, `CMS/core/Auth/`, `CMS/views/auth/` |
| Themes | `CMS/core/ThemeManager.php`, `CMS/themes/` |
| Plugins | `CMS/core/PluginManager.php`, `CMS/plugins/` |
| Redirects / 404 | `CMS/admin/modules/seo/`, `CMS/assets/js/admin-seo-redirects.js` |
| EditorJS | `CMS/assets/js/admin-content-editor.js`, `CMS/assets/js/editor-init.js`, `CMS/core/Services/EditorJs/`, `CMS/assets/editorjs/`, core blocks in `CMS/assets/js/editor-blocks/` |
| Member | `CMS/member/`, `CMS/core/Routing/MemberRouter.php` |
| Admin UI | `CMS/admin/modules/`, `CMS/admin/views/`, `CMS/assets/js/admin*.js` |
| Admin shell / sidebar | `CMS/admin/partials/`, `CMS/core/Services/AdminNavigationService.php`, `CMS/assets/css/admin-shell.css`, `CMS/assets/js/admin-shell/` |
| Admin menu (profiles, editor) | `CMS/core/Services/AdminMenu/`, `CMS/admin/settings-tabs/admin-menu.php`, `CMS/assets/js/admin-sidebar-editor.js`, [admin/ADMIN-MENU.md](admin/ADMIN-MENU.md) |
| Post editor (checklist, revisions) | `CMS/admin/views/posts/edit.php`, `CMS/admin/post-editor-api.php`, `CMS/core/Services/PostRevisionService.php`, `CMS/assets/js/post-editor/` |
| Assets | `CMS/assets/` |
| Security constants | `CMS/config/app.php`, `CMS/core/Security.php` |
| AI (admin only) | `CMS/admin/ai-*.php`, `CMS/core/Services/AI/` |
| Docs | `DOC/INDEX.md`, `DOC/DEVLIST.md`, `DOC/FILELIST.md` |

---

## 15. Summary | Kurzfazit

**English**

Read 365CMS along the runtime:

`config/` sets rules → `core/` is the foundation → `admin/` is the backend → `member/` is the member area → `assets/` is UI and libraries → `plugins/` and `themes/` are the real extension runtime → `DOC/` explains it.

**The path that is actually loaded under `CMS/` wins.** Sibling source repos and the former `ASSETS/` folder (no longer in the repository) are not runtime.

**Deutsch**

365CMS entlang der Runtime lesen:

`config/` setzt Regeln → `core/` ist das Fundament → `admin/` das Backend → `member/` der Benutzerbereich → `assets/` UI und Bibliotheken → `plugins/` und `themes/` die echte Erweiterungs-Runtime → `DOC/` erklärt das Ganze.

**Entscheidend ist der tatsächlich geladene Runtime-Pfad unter `CMS/`.** Nachbar-Quellrepos und der frühere Ordner `ASSETS/` (nicht mehr im Repository) sind keine Runtime.
